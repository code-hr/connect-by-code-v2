<?php
/**
 * Writes supplier items from the server feed into WooCommerce products.
 *
 * The link between a supplier SKU and its product lives in the cbc_products table with one hash of the
 * item's content and one of its price and stock, so an item that did not change costs one query and no
 * save. The row keeps the purchase price, from which the selling price is worked out again when the price
 * rules change, and the reason the plugin hid the product, so it brings back only what it took out itself.
 *
 * An item whose EAN another product carries becomes an offer on that product (see Offers): the owner's
 * items fill the content, and the winning offer gives the purchase price and stock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\License\License;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Catalog;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Product_Writer {

	public const CREATED   = 'created';
	public const UPDATED   = 'updated';
	public const UNCHANGED = 'unchanged';
	public const SKIPPED   = 'skipped';
	public const FAILED    = 'failed';
	public const REMOVED   = 'removed';

	/** Price and stock for a product the shop does not have; the import asks for the whole item. */
	public const UNKNOWN = 'unknown';

	/** Why the plugin hid a product. */
	public const SOLD_OUT = 'stock';
	public const MISSING  = 'missing';
	public const EXCLUDED = 'excluded';
	public const PAUSED   = 'paused';

	private const DIMENSIONS = array( 'weight', 'length', 'width', 'height' );

	/** Product meta with the keys of the attributes the specification table added. */
	public const SPEC_KEYS = '_cbc_spec_keys';

	/** The shop asked that imports leave this product completely alone. */
	public const LOCKED = '_cbc_locked';

	/** Imports write the price and the stock, and still follow the hide rules. Content stays. */
	public const PRICES_ONLY = '_cbc_prices_only';

	private const SPEC_NAME_LENGTH = 200;

	private string $supplier;

	private Categories $categories;

	/** @var array<string, mixed> */
	private array $settings;

	/** This write hid or trashed the product. */
	private bool $hid = false;

	public function __construct( string $supplier ) {
		$this->supplier   = $supplier;
		$this->categories = new Categories( $supplier );
		$this->settings   = Settings::get();
	}

	/**
	 * A whole item: content, price, stock, images and category.
	 *
	 * @param array<string, mixed> $item {sku, fields, stock, images, brand, ean, category, specs?} as the server sends it.
	 * @return string One of the result constants.
	 */
	public function write( array $item ): string {
		$sku = self::sku( $item );

		if ( '' === $sku ) {
			return self::FAILED;
		}

		if ( is_array( $item['variation'] ?? null ) ) {
			$this->hid = false;

			return $this->remember( $sku, $this->guarded( '', fn (): string => $this->write_variation( $sku, $item ) ) );
		}

		$ean   = Offers::ean( $item['ean'] ?? '' );
		$merge = '' !== $ean && Offers::merging();

		$this->hid = false;

		return $this->remember( $sku, $this->guarded( $merge ? $ean : '', fn (): string => $this->put( $sku, $ean, $merge, $item ) ) );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function put( string $sku, string $ean, bool $merge, array $item ): string {
		$fields   = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();
		$stock    = is_array( $item['stock'] ?? null ) ? $item['stock'] : null;
		$cost     = self::cost( $fields );
		$path     = self::path( $item );
		$brand    = Margins::brand( $item['brand'] ?? '' );
		$offer    = self::hash( array( $cost, $stock ) );
		$link     = $this->link( $sku );
		$in_stock = $this->shown_stock( $stock, $link );
		$content  = $item;

		unset( $content['stock'], $content['ean'], $content['fields']['regular_price'] );

		$hash  = self::hash( $content );
		$terms = array(
			'cost'          => $cost,
			'stock'         => self::quantity( $stock ),
			'in_stock'      => $this->stored_stock( $stock, $link, $in_stock ),
			'on_request'    => null === $stock ? null : (int) self::on_request( $stock ),
			'ean'           => $ean,
			'category_path' => Margins::encode_path( $path ),
			'brand'         => $brand,
		);

		if (
			null !== $link
			&& $link->hash === $hash
			&& $link->offer_hash === $offer
			&& '' !== (string) $link->category_path
			&& (int) $link->offers <= 1
			&& $this->settled( $link, $in_stock )
		) {
			if ( (string) $link->ean !== $ean || ( null === $link->in_stock && null !== $stock ) ) {
				$this->save_link( $sku, true, $terms );
			}

			return self::UNCHANGED;
		}

		$product = $this->product( $link );
		$own     = null === $product ? 0 : $product->get_id();

		if ( null !== $product && self::user_trashed( $product, $link ) ) {
			return self::SKIPPED;
		}

		if ( null !== $product && self::is_locked( $product ) ) {
			return self::SKIPPED;
		}

		$prices_only = null !== $product && self::prices_only( $product );

		// What this SKU offers stays on its row, whichever product the row stands on.
		$home = $merge && ! $prices_only ? Offers::home( $ean, $own ) : 0;

		if ( $home > 0 && $home !== $own ) {
			return $this->join(
				$sku,
				null !== $link,
				$home,
				$terms + array(
					'hash'       => $hash,
					'offer_hash' => $offer,
				)
			);
		}

		$group = $own > 0 && ( $home === $own || (int) $link->offers > 1 );

		if ( $group && ! (int) $link->owner ) {
			$this->save_link(
				$sku,
				true,
				$terms + array(
					'hash'       => $hash,
					'offer_hash' => $offer,
					'synced_at'  => current_time( 'mysql', true ),
				)
			);

			return $this->settle( $own ) ? self::UPDATED : self::UNCHANGED;
		}

		if ( null !== $product && null !== $link ) {
			$content_same = $prices_only || $link->hash === $hash;

			if ( $content_same && $link->offer_hash === $offer && '' !== (string) $link->category_path && ( $group || $this->settled( $link, $in_stock ) ) ) {
				if ( (string) $link->ean !== $ean || ( null === $link->in_stock && null !== $stock ) ) {
					$this->save_link( $sku, true, $terms );
				}

				return $group && $this->settle( $own ) ? self::UPDATED : self::UNCHANGED;
			}
		} elseif ( null === $product ) {
			$claimed = $this->claim_prior( $sku, $ean, $terms, $hash, $offer );

			if ( is_string( $claimed ) ) {
				return $claimed;
			}

			if ( is_array( $claimed ) ) {
				$product     = $claimed['product'];
				$own         = $claimed['id'];
				$prices_only = $claimed['prices_only'];
			} elseif ( ! $this->may_create( $sku, $item, $in_stock ) ) {
				$existing_id = (int) wc_get_product_id_by_sku( $sku );
				$existing    = $existing_id > 0 ? wc_get_product( $existing_id ) : null;

				if ( ! $existing instanceof \WC_Product ) {
					return self::SKIPPED;
				}

				$product = $existing;
				$own     = $existing_id;
			}
		}

		$created = null === $product;
		$winner  = null;

		if ( $group ) {
			$this->save_link( $sku, true, $terms );
			$winner = $this->crowned( Offers::of( $own ) );
		}

		try {
			if ( $created ) {
				$product = is_array( $item['variable'] ?? null ) ? new \WC_Product_Variable() : new \WC_Product_Simple();
				$product->set_sku( $sku );
				$product->set_status( (string) $this->settings['product_status'] );
			} elseif ( is_array( $item['variable'] ?? null ) ) {
				$product = $this->as_variable( $product );
			}

			if ( ! $prices_only ) {
				$this->fields( $product, $fields );
			}

			if ( null === $winner ) {
				$this->price( $product, $cost, $path, $brand, $sku );
				$this->stock( $product, $stock );
			} else {
				$this->offer_on( $product, $winner );
			}

			if ( ! $prices_only ) {
				$this->attributes( $product, $fields );

				if ( $product instanceof \WC_Product_Variable && is_array( $item['variable'] ?? null ) ) {
					$this->set_variable_attributes( $product, $item['variable'] );
					$product->set_manage_stock( false );
				}

				if ( is_array( $item['specs'] ?? null ) ) {
					$this->specs( $product, $item['specs'] );
				}

				$term = $this->categories->term( is_array( $item['category'] ?? null ) ? $item['category'] : array() );

				if ( $term > 0 ) {
					$product->set_category_ids( array( $term ) );
				}
			}

			$shown = $this->visibility( $product, $created ? null : $link, null === $winner ? $in_stock : Offers::in_stock( $winner ), null === $winner ? self::on_request( $stock ) : Offers::on_request( $winner ), true );
			$this->saw_hide( $shown, null !== $link ? (string) $link->hidden : '' );
			$id    = (int) $product->save();

			if ( $id > 0 && $shown[2] ) {
				$product->delete( false );
			}
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		if ( $id < 1 ) {
			return self::FAILED;
		}

		if ( ! $prices_only ) {
			$this->terms( $id, $fields );
			$this->acf( $id, $fields );
		}

		$stored = $terms + array(
			'product_id'    => $id,
			'offer_hash'    => $offer,
			'hidden'        => $shown[0],
			'hidden_status' => $shown[1],
			'synced_at'     => current_time( 'mysql', true ),
		);

		if ( ! $prices_only ) {
			$stored['hash']   = $hash;
			$images           = $this->images_for( $item );
			$keep_featured    = $this->keeps_featured();

			if ( ! $keep_featured && (int) $product->get_image_id() > 0 && is_array( $images ) ) {
				$current = (string) get_post_meta( (int) $product->get_image_id(), Product_Media::SOURCE, true );
				$next    = '';

				foreach ( $images as $entry ) {
					$next = is_array( $entry ) ? (string) ( $entry['url'] ?? '' ) : '';
					break;
				}

				if ( '' !== $current && $current === $next ) {
					$keep_featured = true;
					$images        = array_values(
						array_filter(
							$images,
							static function ( $entry ) use ( $current ): bool {
								$url = is_array( $entry ) ? (string) ( $entry['url'] ?? '' ) : '';

								return $url !== $current;
							}
						)
					);
				}
			}

			$stored['images'] = $shown[2] ? null : Product_Media::queue( $product, $images, $this->keeps_gallery(), $keep_featured );

			if ( is_string( $stored['images'] ) ) {
				Media_Queue::poke();
			}
		}

		$this->save_link(
			$sku,
			null !== $link,
			$stored + ( $group ? array() : array(
				'owner'  => 1,
				'winner' => 1,
			) )
		);

		if ( $group ) {
			Offers::hide( $id, $shown[0], $shown[1] );
		}

		return $created ? self::CREATED : self::UPDATED;
	}

	/**
	 * This SKU as an offer on the product its EAN belongs on.
	 *
	 * @param array<string, mixed> $columns
	 */
	private function join( string $sku, bool $exists, int $home, array $columns ): string {
		$this->save_link(
			$sku,
			$exists,
			$columns + array(
				'product_id' => $home,
				'owner'      => 0,
				'winner'     => 0,
				'images'     => null,
				'synced_at'  => current_time( 'mysql', true ),
			)
		);

		return $this->settle( $home ) ? self::UPDATED : self::UNCHANGED;
	}

	/**
	 * Puts the winning offer's price and stock on a product that several SKUs offer, and hides or brings
	 * back the product by the winner's stock. A product with one offer stays as its own import writes it;
	 * the offer left alone takes over from the winner, or brings the paused rule when its supplier is paused.
	 *
	 * @return bool Whether the product changed.
	 */
	public function settle( int $product_id ): bool {
		$offers = Offers::of( $product_id );

		if ( count( $offers ) < 2 ) {
			if ( array() === $offers ) {
				return false;
			}

			$alone = $offers[0];

			Offers::alone( $alone );

			if ( ! Slots::active( (string) $alone->supplier ) ) {
				return self::REMOVED === ( new self( (string) $alone->supplier ) )->remove( (string) $alone->sku, self::PAUSED );
			}

			return ! (int) $alone->winner && $this->take_over( $product_id, $alone );
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || self::user_trashed( $product, $offers[0] ) || self::is_locked( $product ) ) {
			return false;
		}

		$winner = $this->crowned( $offers );

		if ( null === $winner ) {
			return false;
		}

		try {
			$this->offer_on( $product, $winner );

			if ( null === $winner->in_stock && null === $winner->stock && empty( $winner->on_request ) ) {
				$changed = array() !== $product->get_changes();

				if ( $changed ) {
					$product->save();
				}

				return $changed;
			}

			$shown   = $this->visibility( $product, $offers[0], Offers::in_stock( $winner ), Offers::on_request( $winner ), true );
			$changed = array() !== $product->get_changes();

			if ( $changed ) {
				$product->save();
			}

			if ( $shown[2] ) {
				$product->delete( false );
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		Offers::hide( $product_id, $shown[0], $shown[1] );

		return $changed || $shown[2];
	}

	/**
	 * The offer left alone after the winner went: its price and stock replace the winner's.
	 */
	private function take_over( int $product_id, object $offer ): bool {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || self::user_trashed( $product, $offer ) || self::is_locked( $product ) ) {
			return false;
		}

		try {
			$this->offer_on( $product, $offer );

			$shown   = $this->visibility( $product, $offer, Offers::in_stock( $offer ), Offers::on_request( $offer ), false );
			$changed = array() !== $product->get_changes();

			if ( $changed ) {
				$product->save();
			}

			if ( $shown[2] ) {
				$product->delete( false );
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		Offers::hide( $product_id, $shown[0], $shown[1] );

		return $changed || $shown[2];
	}

	/**
	 * The winner comes from suppliers that are working and have a positive purchase price.
	 * A paused supplier stays out. When nobody qualifies, the product's current price and stock stay.
	 *
	 * @param list<object> $offers
	 */
	private function crowned( array $offers ): ?object {
		$live   = array_values( array_filter( $offers, static fn ( object $offer ): bool => Slots::active( (string) $offer->supplier ) ) );
		$winner = Offers::pick( $live, Offers::rule() );

		if ( null === $winner ) {
			return null;
		}

		Offers::crown( $offers, $winner );

		return $winner;
	}

	/**
	 * One offer's purchase price, with the margins of its own supplier, and its stock.
	 */
	private function offer_on( \WC_Product $product, object $offer ): void {
		if ( is_numeric( $offer->cost ?? null ) && (float) $offer->cost > 0 ) {
			$price = Calculator::price( (float) $offer->cost, Margins::pricing( (string) $offer->supplier, Margins::decode_path( (string) $offer->category_path ), (string) $offer->brand, (string) $offer->sku ) );

			if ( $price > 0 ) {
				$product->set_regular_price( wc_format_decimal( $price ) );
			}
		}

		if ( null !== $offer->in_stock ) {
			$this->stock(
				$product,
				array(
					'quantity'   => null === $offer->stock ? null : (int) $offer->stock,
					'in_stock'   => (bool) (int) $offer->in_stock,
					'on_request' => Offers::on_request( $offer ),
				)
			);
		}
	}

	/**
	 * Runs the work while it holds the EAN; without an EAN there is nothing to share.
	 *
	 * @param callable(): string $work
	 */
	private function guarded( string $ean, callable $work ): string {
		if ( '' === $ean ) {
			return $work();
		}

		if ( ! Offers::lock( $ean ) ) {
			return self::FAILED;
		}

		try {
			return $work();
		} finally {
			Offers::unlock( $ean );
		}
	}

	/**
	 * Price and stock only, for a product whose content stayed the same.
	 *
	 * @param array<string, mixed> $item {sku, part: offer, fields, stock}; fields hold only what price and stock map to.
	 */
	public function offer( array $item ): string {
		$this->hid = false;
		$sku       = self::sku( $item );

		if ( '' === $sku ) {
			return self::FAILED;
		}

		$link    = $this->link( $sku );
		$product = $this->product( $link );

		if ( null === $product ) {
			return self::UNKNOWN;
		}

		if ( self::user_trashed( $product, $link ) || self::is_locked( $product ) ) {
			return self::SKIPPED;
		}

		$prices_only = self::prices_only( $product );
		$fields      = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();
		$stock    = is_array( $item['stock'] ?? null ) ? $item['stock'] : null;
		$cost     = array_key_exists( 'regular_price', $fields ) ? self::cost( $fields ) : ( null === $link->cost ? null : (float) $link->cost );
		$in_stock = $this->shown_stock( $stock, $link );
		$terms    = array(
			'offer_hash' => self::hash( array( $cost, $stock ) ),
			'cost'       => $cost,
			'stock'      => self::quantity( $stock ),
			'in_stock'   => $this->stored_stock( $stock, $link, $in_stock ),
			'on_request' => null === $stock ? null : (int) self::on_request( $stock ),
			'synced_at'  => current_time( 'mysql', true ),
		);

		if ( (int) $link->offers > 1 ) {
			return $this->guarded(
				(string) $link->ean,
				function () use ( $sku, $terms, $product ): string {
					$this->save_link( $sku, true, $terms );

					return $this->remember( $sku, $this->settle( $product->get_id() ) ? self::UPDATED : self::UNCHANGED );
				}
			);
		}

		try {
			if ( ! $prices_only ) {
				$this->fields( $product, $fields );
			}

			$this->price( $product, $cost, Margins::decode_path( (string) $link->category_path ), (string) $link->brand, $sku );
			$this->stock( $product, $stock );

			if ( ! $prices_only ) {
				$this->attributes( $product, $fields );
			}

			$shown   = $this->visibility( $product, $link, $in_stock, self::on_request( $stock ), false );
			$this->saw_hide( $shown, (string) $link->hidden );
			$changed = array() !== $product->get_changes();

			if ( $changed ) {
				$product->save();
			}

			if ( $shown[2] ) {
				$product->delete( false );
			}
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		$this->save_link(
			$sku,
			true,
			$terms + array(
				'hidden'        => $shown[0],
				'hidden_status' => $shown[1],
			)
		);

		return $this->remember( $sku, $changed || $shown[2] ? self::UPDATED : self::UNCHANGED );
	}

	/**
	 * A product the supplier dropped from a complete catalog, or one that left the shop's choice.
	 * Pausing never deletes the supplier link. "Leave as is" changes nothing. A chosen draft,
	 * trash or stock rule applies only when this supplier is the product's only offer.
	 *
	 * @param string $reason self::MISSING, self::EXCLUDED or self::PAUSED.
	 */
	public function remove( string $sku, string $reason ): string {
		$this->hid = false;
		$link      = $this->link( $sku );

		if ( null === $link ) {
			return self::UNCHANGED;
		}

		$product = $this->product( $link );

		if ( null !== $product && self::is_locked( $product ) ) {
			return self::UNCHANGED;
		}

		if ( self::PAUSED === $reason ) {
			$action = (string) ( $this->settings['paused'] ?? Settings::LEAVE );

			if ( Settings::LEAVE === $action || ( null !== $product && (int) $link->offers > 1 ) ) {
				return self::UNCHANGED;
			}
		} else {
			$action = (string) $this->settings[ self::MISSING === $reason ? $reason : 'excluded' ];

			if ( null !== $product && (int) $link->offers > 1 ) {
				return $this->remember(
					$sku,
					$this->guarded(
						(string) $link->ean,
						function () use ( $sku, $product ): string {
							$this->forget( $sku );

							return $this->settle( $product->get_id() ) ? self::UPDATED : self::UNCHANGED;
						}
					)
				);
			}
		}

		if ( null === $product ) {
			if ( self::PAUSED === $reason ) {
				return self::UNCHANGED;
			}

			$this->forget( $sku );
			return self::UNCHANGED;
		}

		if ( self::PAUSED === $reason && self::PAUSED === $link->hidden ) {
			return $this->remember( $sku, $this->repause( $product, $link, $action ) );
		}

		if ( Settings::LEAVE === $action || $reason === $link->hidden || self::user_trashed( $product, $link ) ) {
			return self::UNCHANGED;
		}

		try {
			if ( Settings::DELETE === $action ) {
				Product_Media::drop( $product );
				$product->delete( true );
				$this->forget( $sku );

				return $this->remember( $sku, self::REMOVED );
			}

			$back = '' !== $link->hidden ? (string) $link->hidden_status : $product->get_status();

			if ( Settings::TRASH === $action && 'trash' !== $product->get_status() ) {
				$product->delete( false );
			} elseif ( Settings::DRAFT === $action && ! in_array( $product->get_status(), array( 'draft', 'trash' ), true ) ) {
				$product->set_status( 'draft' );
				$product->save();
			} elseif ( Settings::OUT === $action ) {
				$this->stock(
					$product,
					array(
						'quantity' => $product->get_manage_stock() ? 0 : null,
						'in_stock' => false,
					)
				);
				$product->save();
			}
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		$this->save_link(
			$sku,
			true,
			array(
				'hidden'        => $reason,
				'hidden_status' => $back,
				'synced_at'     => current_time( 'mysql', true ),
			)
		);

		return $this->remember( $sku, self::REMOVED );
	}

	/**
	 * A product already set aside for a paused supplier follows the paused rule as it reads now, from the
	 * status it had before the pause.
	 */
	private function repause( \WC_Product $product, object $link, string $action ): string {
		$back   = '' !== (string) $link->hidden_status ? (string) $link->hidden_status : 'publish';
		$status = $product->get_status();
		$want   = array(
			Settings::TRASH => 'trash',
			Settings::DRAFT => 'draft',
		)[ $action ] ?? $back;
		$out    = Settings::OUT === $action && $product->is_in_stock();

		if ( $want === $status && ! $out ) {
			return self::UNCHANGED;
		}

		try {
			if ( 'trash' === $want ) {
				$product->delete( false );
				return self::REMOVED;
			}

			if ( 'trash' === $status ) {
				wp_untrash_post( $product->get_id() );
				$product = wc_get_product( $product->get_id() );

				if ( ! $product instanceof \WC_Product ) {
					return self::FAILED;
				}
			}

			$product->set_status( $want );

			if ( $out ) {
				$this->stock(
					$product,
					array(
						'quantity' => $product->get_manage_stock() ? 0 : null,
						'in_stock' => false,
					)
				);
			}

			$product->save();
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		return self::UPDATED;
	}

	/**
	 * The supplier leaves the shop: its offer leaves each product it shares, and a product only it offered
	 * stays as it is now or goes to the trash.
	 */
	public function drop( string $sku, bool $trash ): string {
		$link = $this->link( $sku );

		if ( null === $link ) {
			return self::UNCHANGED;
		}

		$product = $this->product( $link );

		if ( null !== $product && (int) $link->offers > 1 ) {
			return $this->guarded(
				(string) $link->ean,
				function () use ( $sku, $product ): string {
					$this->forget( $sku );

					return $this->settle( $product->get_id() ) ? self::UPDATED : self::UNCHANGED;
				}
			);
		}

		$this->forget( $sku );

		if ( null === $product || ! $trash || 'trash' === $product->get_status() ) {
			return self::UNCHANGED;
		}

		try {
			$product->delete( false );
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		return self::REMOVED;
	}

	/**
	 * The selling price again from the stored purchase price.
	 *
	 * @param array{margin: float, min_profit: float, vat: float, rounding: string} $pricing
	 * @return bool Whether the price changed.
	 */
	public static function reprice( int $product_id, float $cost, array $pricing ): bool {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product || self::is_locked( $product ) ) {
			return false;
		}

		$price = Calculator::price( $cost, $pricing );

		$product->set_regular_price( $price > 0 ? wc_format_decimal( $price ) : '' );

		if ( array() === $product->get_changes() ) {
			return false;
		}

		$product->save();

		return true;
	}

	/**
	 * Writes stock again from the numbers already on the link, after stock_mode or on_request_status changed.
	 */
	public function restock( object $row ): bool {
		if ( (int) $row->offers > 1 ) {
			return $this->settle( (int) $row->product_id );
		}

		$product = wc_get_product( (int) $row->product_id );

		if ( ! $product instanceof \WC_Product || self::user_trashed( $product, $row ) || self::is_locked( $product ) ) {
			return false;
		}

		if ( null === $row->in_stock ) {
			return false;
		}

		$stock   = array(
			'quantity'   => null === $row->stock ? null : (int) $row->stock,
			'in_stock'   => (bool) (int) $row->in_stock,
			'on_request' => ! empty( $row->on_request ),
		);
		$shown   = array( '', '', false );
		$changed = false;

		try {
			$this->stock( $product, $stock );

			$shown   = $this->visibility( $product, $row, (bool) (int) $row->in_stock, ! empty( $row->on_request ), false );
			$changed = array() !== $product->get_changes();

			if ( $changed ) {
				$product->save();
			}

			if ( $shown[2] ) {
				$product->delete( false );
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		if ( $shown[0] !== (string) $row->hidden || $shown[1] !== (string) ( $row->hidden_status ?? '' ) ) {
			$this->save_link(
				(string) $row->sku,
				true,
				array(
					'hidden'        => $shown[0],
					'hidden_status' => $shown[1],
				)
			);
		}

		return $changed || $shown[2];
	}

	/**
	 * Floats go into the hash in their shortest exact form. php-fpm and WP-CLI often run with different
	 * serialize_precision, and the same price would otherwise hash differently in each.
	 *
	 * @param mixed $value
	 */
	private static function hash( $value ): string {
		$precision = ini_get( 'serialize_precision' );

		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			return md5( (string) wp_json_encode( $value ) );
		} finally {
			ini_set( 'serialize_precision', (string) $precision ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private static function sku( array $item ): string {
		return is_string( $item['sku'] ?? null ) ? mb_substr( trim( $item['sku'] ), 0, 64 ) : '';
	}

	/**
	 * The purchase price: whatever the shop mapped to the regular price.
	 *
	 * @param array<string, mixed> $fields
	 */
	private static function cost( array $fields ): ?float {
		$value = is_scalar( $fields['regular_price'] ?? null ) ? wc_format_decimal( (string) $fields['regular_price'] ) : '';

		return is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * Pieces the supplier states; null when it gives only whether the product is available.
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function quantity( ?array $stock ): ?int {
		return null !== $stock && is_numeric( $stock['quantity'] ?? null ) ? max( 0, (int) $stock['quantity'] ) : null;
	}

	/**
	 * Without stock in the feed the product counts as available.
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function in_stock( ?array $stock ): bool {
		if ( null === $stock ) {
			return true;
		}

		return is_numeric( $stock['quantity'] ?? null ) ? (int) $stock['quantity'] > 0 : ! empty( $stock['in_stock'] );
	}

	/**
	 * Supplier lists the item without pieces (ALSO Na upit, Microline order-only).
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function on_request( ?array $stock ): bool {
		return null !== $stock && ! empty( $stock['on_request'] ) && ! self::in_stock( $stock );
	}

	private function imports_on_request( bool $on_request ): bool {
		return $on_request && ! empty( $this->settings['import_on_request'] );
	}

	/**
	 * Imports leave a locked product exactly as the shop saved it, including the hide rules.
	 */
	public static function is_locked( \WC_Product $product ): bool {
		return 'yes' === (string) $product->get_meta( self::LOCKED );
	}

	/**
	 * Price and stock still move. Name, text and images stay.
	 */
	public static function prices_only( \WC_Product $product ): bool {
		return ! self::is_locked( $product ) && 'yes' === (string) $product->get_meta( self::PRICES_ONLY );
	}

	/**
	 * A product the plugin imported, so the edit screen can offer the two choices.
	 */
	public static function linked( int $product_id ): bool {
		if ( $product_id < 1 ) {
			return false;
		}

		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM ' . Schema::products() . ' WHERE product_id = %d LIMIT 1', $product_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		return null !== $found;
	}

	/**
	 * The shop owner moved the product to the trash, so imports leave it there.
	 */
	private static function user_trashed( \WC_Product $product, object $link ): bool {
		return 'trash' === $product->get_status() && '' === (string) $link->hidden;
	}

	/**
	 * Whether the product already stands as the stock rule asks.
	 */
	private function settled( object $link, bool $in_stock ): bool {
		$hide = $this->hides_stock( $in_stock, ! empty( $link->on_request ) );

		switch ( (string) $link->hidden ) {
			case '':
				return ! $hide;
			case self::SOLD_OUT:
				return $hide;
		}

		return false;
	}

	/**
	 * A simple product the shop already had, matched by supplier SKU and then by its barcode.
	 * Leave skips it. Price and stock, or a full take-over, continues as an update of that product.
	 * A variable product, a variation or a group is skipped and does not get a second product.
	 *
	 * @param array<string, mixed> $terms
	 * @return string|array{product: \WC_Product, id: int, prices_only: bool}|null String is a finished result. Null means no match.
	 */
	private function claim_prior( string $sku, string $ean, array $terms, string $hash, string $offer ) {
		$found = $this->find_shop( $sku, $ean );

		if ( null === $found ) {
			return null;
		}

		if ( $found['blocked'] ) {
			return self::SKIPPED;
		}

		$product = $found['product'];
		$id      = $product->get_id();

		if ( self::linked( $id ) ) {
			if ( Offers::merging() && '' !== $ean ) {
				return $this->join(
					$sku,
					false,
					$id,
					$terms + array(
						'hash'       => $hash,
						'offer_hash' => $offer,
					)
				);
			}

			return self::SKIPPED;
		}

		$mode = (string) $this->settings['prior'];

		if ( Settings::PRIOR_PRICES !== $mode && Settings::PRIOR_ADOPT !== $mode ) {
			return self::SKIPPED;
		}

		$prices_only = Settings::PRIOR_PRICES === $mode;

		if ( $prices_only ) {
			update_post_meta( $id, self::PRICES_ONLY, '1' );
		} else {
			delete_post_meta( $id, self::PRICES_ONLY );
		}

		return array(
			'product'     => $product,
			'id'          => $id,
			'prices_only' => $prices_only,
		);
	}

	/**
	 * @return array{blocked: bool, product: \WC_Product|null}|null Null when the shop has no such product.
	 */
	private function find_shop( string $sku, string $ean ): ?array {
		$id = (int) wc_get_product_id_by_sku( $sku );

		if ( $id < 1 && '' !== $ean ) {
			$id = $this->id_by_gtin( $ean );
		}

		if ( $id < 1 ) {
			return null;
		}

		$product = wc_get_product( $id );

		if ( ! $product instanceof \WC_Product || 'trash' === $product->get_status() || 'simple' !== $product->get_type() ) {
			return array(
				'blocked' => true,
				'product' => null,
			);
		}

		return array(
			'blocked' => false,
			'product' => $product,
		);
	}

	private function id_by_gtin( string $ean ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '_global_unique_id' AND m.meta_value = %s AND p.post_type IN ('product', 'product_variation') AND p.post_status NOT IN ('trash', 'auto-draft') ORDER BY p.ID ASC LIMIT 1",
				$ean
			)
		);
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function may_create( string $sku, array $item, bool $in_stock ): bool {
		if ( empty( $this->settings['create_new'] ) ) {
			return false;
		}

		$on_request = self::on_request( is_array( $item['stock'] ?? null ) ? $item['stock'] : null );

		if ( ! $in_stock && ! $this->imports_on_request( $on_request ) && ( ! empty( $this->settings['skip_no_stock'] ) || Settings::TRASH === $this->settings['out_of_stock'] ) ) {
			return false;
		}

		if ( ! empty( $this->settings['skip_no_image'] ) && empty( $item['images'] ) ) {
			return false;
		}

		return 0 === (int) wc_get_product_id_by_sku( $sku );
	}

	/**
	 * Hides a product that ran out of stock as the settings ask, and brings back one the plugin hid itself
	 * once the reason is gone. The move to the trash waits until the product is saved.
	 *
	 * @param bool $listed The whole item came, so the supplier lists the product in the shop's choice.
	 * @return array{0: string, 1: string, 2: bool} Why it stays hidden, the status to return to, trash after saving.
	 */
	private function visibility( \WC_Product $product, ?object $link, bool $in_stock, bool $on_request, bool $listed ): array {
		$hidden = null === $link ? '' : (string) $link->hidden;
		$back   = null === $link ? '' : (string) $link->hidden_status;
		$action = (string) $this->settings['out_of_stock'];
		$hide   = $this->hides_stock( $in_stock, $on_request );

		if ( ( $listed && in_array( $hidden, array( self::MISSING, self::EXCLUDED, self::PAUSED ), true ) ) || ( self::SOLD_OUT === $hidden && ! $hide ) ) {
			if ( 'trash' === $product->get_status() ) {
				wp_untrash_post( $product->get_id() );
			}

			$product->set_status( in_array( $back, array( '', 'trash' ), true ) ? (string) $this->settings['product_status'] : $back );

			$hidden = '';
			$back   = '';
		}

		if ( '' !== $hidden || ! $hide ) {
			return array( $hidden, $back, false );
		}

		$back = $product->get_status();

		if ( Settings::DRAFT === $action ) {
			$product->set_status( 'draft' );
		}

		return array( self::SOLD_OUT, $back, Settings::TRASH === $action );
	}

	private function hides_stock( bool $in_stock, bool $on_request ): bool {
		if ( $in_stock || $this->imports_on_request( $on_request ) ) {
			return false;
		}

		return Settings::LEAVE !== $this->settings['out_of_stock'];
	}

	/**
	 * @param list<string> $path Supplier category ids from the top down.
	 */
	private function price( \WC_Product $product, ?float $cost, array $path, string $brand, string $sku ): void {
		if ( null === $cost || $cost <= 0 ) {
			return;
		}

		$price = Calculator::price( $cost, Margins::pricing( $this->supplier, $path, $brand, $sku ) );

		if ( $price > 0 ) {
			$product->set_regular_price( wc_format_decimal( $price ) );
		}
	}

	/**
	 * Category ids of the item from the top down; the margin follows the deepest one that has a margin.
	 *
	 * @param array<string, mixed> $item
	 * @return list<string>
	 */
	private static function path( array $item ): array {
		$path = array();

		foreach ( is_array( $item['category'] ?? null ) ? $item['category'] : array() as $node ) {
			$id = is_array( $node ) ? Catalog::category_id( $node[0] ?? '' ) : '';

			if ( '' !== $id ) {
				$path[] = $id;
			}
		}

		return $path;
	}

	/**
	 * The SKU's row, with the number of offers on its product.
	 */
	private function link( string $sku ): ?object {
		global $wpdb;

		$table = Schema::products();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT c.product_id, c.hash, c.offer_hash, c.cost, c.stock, c.in_stock, c.on_request, c.ean, c.owner, c.category_path, c.brand, c.hidden, c.hidden_status, ( SELECT COUNT(*) FROM {$table} o WHERE o.product_id = c.product_id ) AS offers FROM {$table} c WHERE c.supplier = %s AND c.sku = %s", $this->supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		return is_object( $row ) ? $row : null;
	}

	private function product( ?object $link ): ?\WC_Product {
		$product = null === $link ? null : wc_get_product( (int) $link->product_id );

		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Writes the given columns; NULL stays NULL. The run column belongs to the import.
	 *
	 * @param array<string, mixed> $columns
	 */
	/**
	 * Last-sync badge for Pregled. Unchanged and missing rows stay empty.
	 */
	private function remember( string $sku, string $result ): string {
		$last = '';

		if ( self::CREATED === $result ) {
			$last = 'created';
		} elseif ( self::REMOVED === $result || ( self::UPDATED === $result && $this->hid ) ) {
			$last = 'deleted';
		} elseif ( self::UPDATED === $result ) {
			$last = 'updated';
		}

		if ( '' === $last || '' === $sku ) {
			return $result;
		}

		$this->save_link( $sku, true, array( 'last' => $last ) );

		return $result;
	}

	/**
	 * @param array{0: string, 1: string, 2: bool} $shown
	 */
	private function saw_hide( array $shown, string $was ): void {
		if ( $shown[2] || ( '' !== $shown[0] && $shown[0] !== $was ) ) {
			$this->hid = true;
		}
	}

	private function save_link( string $sku, bool $exists, array $columns ): void {
		global $wpdb;

		if ( $exists ) {
			$wpdb->update(
				Schema::products(),
				$columns,
				array(
					'supplier' => $this->supplier,
					'sku'      => $sku,
				)
			);
			return;
		}

		$inserted = $wpdb->insert(
			Schema::products(),
			array(
				'supplier' => $this->supplier,
				'sku'      => $sku,
			) + $columns
		);

		if ( false !== $inserted ) {
			Held::keep( $this->supplier, $sku );
		}
	}

	private function forget( string $sku ): void {
		global $wpdb;

		$wpdb->delete(
			Schema::products(),
			array(
				'supplier' => $this->supplier,
				'sku'      => $sku,
			)
		);

		Held::drop( $this->supplier, $sku );
	}

	/**
	 * @param array<string, mixed> $fields Woo target => value. The regular price comes from price().
	 */
	private function fields( \WC_Product $product, array $fields ): void {
		foreach ( $fields as $target => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$value = (string) $value;

			if ( in_array( $target, self::DIMENSIONS, true ) ) {
				$product->{'set_' . $target}( wc_format_decimal( $value ) );
				continue;
			}

			switch ( $target ) {
				case 'name':
					if ( '' !== trim( $value ) ) {
						$product->set_name( wp_strip_all_tags( $value ) );
					}
					break;
				case 'description':
					if ( '' !== trim( wp_strip_all_tags( $value ) ) ) {
						$product->set_description( wp_kses_post( $value ) );
					}
					break;
				case 'short_description':
					if ( '' !== trim( wp_strip_all_tags( $value ) ) ) {
						$product->set_short_description( wp_kses_post( $value ) );
					}
					break;
				case 'warranty':
					$this->warranty( $product, $value );
					break;
				case 'global_unique_id':
					$this->gtin( $product, $value );
					break;
			}
		}
	}

	private function warranty( \WC_Product $product, string $value ): void {
		$value = trim( wp_strip_all_tags( $value ) );

		if ( '' === $value ) {
			return;
		}

		$attributes = $product->get_attributes();
		$attribute  = new \WC_Product_Attribute();
		$attribute->set_name( 'Garancija' );
		$attribute->set_options( array( $value ) );
		$attribute->set_visible( true );
		$attributes['garancija'] = $attribute;
		$product->set_attributes( $attributes );
	}

	private function gtin( \WC_Product $product, string $value ): void {
		if ( ! method_exists( $product, 'set_global_unique_id' ) ) {
			return;
		}

		try {
			$product->set_global_unique_id( preg_replace( '/\D+/', '', $value ) ?? '' );
		} catch ( \WC_Data_Exception $e ) {
			// A GTIN another product already holds stays with that product.
			return;
		}
	}

	/**
	 * @param array<string, mixed>|null $stock {quantity: int|null, in_stock: bool, on_request?: bool}.
	 */
	/**
	 * One sellable variation. The parent is created empty when this variation arrives first, and filled when its own item comes.
	 *
	 * @param array<string, mixed> $item
	 */
	private function write_variation( string $sku, array $item ): string {
		$variation = is_array( $item['variation'] ?? null ) ? $item['variation'] : array();
		$parent    = is_string( $variation['parent'] ?? null ) ? mb_substr( trim( $variation['parent'] ), 0, 64 ) : '';
		$attrs     = array();

		foreach ( is_array( $variation['attributes'] ?? null ) ? $variation['attributes'] : array() as $name => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$name  = trim( (string) $name );
			$value = trim( (string) $value );

			if ( '' !== $name && '' !== $value ) {
				$attrs[ $name ] = $value;
			}
		}

		if ( '' === $parent || array() === $attrs ) {
			return self::FAILED;
		}

		$taxonomy  = $this->variation_taxonomy( $variation );
		$parent_id = $this->ensure_parent( $parent, $attrs, $taxonomy );

		if ( $parent_id < 1 ) {
			return self::SKIPPED;
		}

		$fields   = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();
		$stock    = is_array( $item['stock'] ?? null ) ? $item['stock'] : null;
		$cost     = self::cost( $fields );
		$path     = self::path( $item );
		$brand    = Margins::brand( $item['brand'] ?? '' );
		$offer    = self::hash( array( $cost, $stock ) );
		$content  = $item;

		unset( $content['stock'], $content['ean'], $content['fields']['regular_price'] );

		$hash = self::hash( $content );
		$link = $this->link( $sku );

		if ( null !== $link && $link->hash === $hash && $link->offer_hash === $offer ) {
			return self::UNCHANGED;
		}

		$product = $this->product( $link );

		if ( null !== $product && ( self::user_trashed( $product, $link ) || self::is_locked( $product ) ) ) {
			return self::SKIPPED;
		}

		$created = null === $product;

		if ( $created && ! $this->may_create( $sku, $item, $this->shown_stock( $stock, $link ) ) ) {
			return self::SKIPPED;
		}

		try {
			if ( $created ) {
				$product = new \WC_Product_Variation();
				$product->set_sku( $sku );
			} elseif ( ! $product instanceof \WC_Product_Variation ) {
				wp_set_object_terms( $product->get_id(), 'variation', 'product_type' );
				wc_delete_product_transients( $product->get_id() );
				$loaded = wc_get_product( $product->get_id() );
				$product = $loaded instanceof \WC_Product_Variation ? $loaded : new \WC_Product_Variation( $product->get_id() );
			}

			$product->set_parent_id( $parent_id );
			$product->set_status( 'publish' );
			$this->fields( $product, $fields );
			$this->price( $product, $cost, $path, $brand, $sku );
			$this->stock( $product, $stock );
			$product->set_attributes( $this->variation_attributes( $attrs, $taxonomy ) );
			$id = (int) $product->save();
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		if ( $id < 1 ) {
			return self::FAILED;
		}

		\WC_Product_Variable::sync( $parent_id );
		$this->merge_parent_options( $parent_id, $attrs, $taxonomy );
		$this->parent_image( $parent_id, is_array( $item['images'] ?? null ) ? $item['images'] : array() );

		$columns = array(
			'product_id' => $id,
			'offer_hash' => $offer,
			'cost'       => $cost,
			'stock'      => self::quantity( $stock ),
			'in_stock'   => $this->stored_stock( $stock, $link, $this->shown_stock( $stock, $link ) ),
			'owner'      => 1,
			'winner'     => 1,
			'synced_at'  => current_time( 'mysql', true ),
			'hash'       => $hash,
			'images'     => Product_Media::queue( $product, $item['images'] ?? null ),
		);

		if ( is_string( $columns['images'] ) ) {
			Media_Queue::poke();
		}

		$this->save_link( $sku, null !== $link, $columns );

		return $created ? self::CREATED : self::UPDATED;
	}

	/**
	 * @param array<string, mixed> $variation
	 * @return array<string, string>
	 */
	private function variation_taxonomy( array $variation ): array {
		$map = array();

		foreach ( is_array( $variation['taxonomy'] ?? null ) ? $variation['taxonomy'] : array() as $name => $tax ) {
			$name = trim( (string) $name );
			$tax  = sanitize_key( (string) $tax );

			if ( '' !== $name && preg_match( '/^pa_[a-z0-9_-]{1,32}$/', $tax ) && taxonomy_exists( $tax ) ) {
				$map[ $name ] = $tax;
			}
		}

		return $map;
	}

	/**
	 * The variation list shows the parent's photo. The first child that has photos queues them
	 * when the parent still has none.
	 *
	 * @param list<array<string, mixed>> $entries
	 */
	private function parent_image( int $parent_id, array $entries ): void {
		if ( array() === $entries ) {
			return;
		}

		$parent = wc_get_product( $parent_id );
		$sku    = $parent instanceof \WC_Product ? (string) $parent->get_sku() : '';

		if ( ! $parent instanceof \WC_Product || '' === $sku || $parent->get_image_id() > 0 || array() !== $parent->get_gallery_image_ids() || '' !== $this->image_column( $sku ) ) {
			return;
		}

		$json = Product_Media::queue( $parent, $entries );

		if ( ! is_string( $json ) ) {
			return;
		}

		$this->save_link( $sku, true, array( 'images' => $json ) );
		Media_Queue::poke();
	}

	private function image_column( string $sku ): string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT images FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$this->supplier,
				$sku
			)
		);

		return is_string( $value ) ? $value : '';
	}

	private function ensure_parent( string $sku, array $attrs, array $taxonomy = array() ): int {
		$id = (int) wc_get_product_id_by_sku( $sku );

		if ( $id < 1 ) {
			try {
				$parent = new \WC_Product_Variable();
				$parent->set_sku( $sku );
				$parent->set_name( $sku );
				$parent->set_status( (string) $this->settings['product_status'] );
				$parent->set_manage_stock( false );
				$this->set_variable_attributes( $parent, $this->axes_from_values( $attrs, $taxonomy ) );
				$id = (int) $parent->save();
			} catch ( \Throwable $e ) {
				return 0;
			}
		}

		if ( $id < 1 ) {
			return 0;
		}

		if ( null === $this->link( $sku ) ) {
			$this->save_link(
				$sku,
				false,
				array(
					'product_id' => $id,
					'hash'       => '',
					'offer_hash' => '',
					'owner'      => 1,
					'winner'     => 1,
				)
			);
		}

		$this->merge_parent_options( $id, $attrs, $taxonomy );

		return $id;
	}

	private function as_variable( \WC_Product $product ): \WC_Product {
		if ( $product instanceof \WC_Product_Variable ) {
			return $product;
		}

		$id = $product->get_id();
		wp_set_object_terms( $id, 'variable', 'product_type' );
		wc_delete_product_transients( $id );
		$loaded = wc_get_product( $id );

		return $loaded instanceof \WC_Product ? $loaded : $product;
	}

	/**
	 * @param list<array<string, mixed>> $axes
	 */
	private function set_variable_attributes( \WC_Product $product, array $axes ): void {
		$attributes = array();

		foreach ( $axes as $axis ) {
			if ( ! is_array( $axis ) ) {
				continue;
			}

			$name    = trim( (string) ( $axis['name'] ?? '' ) );
			$options = array();

			foreach ( is_array( $axis['options'] ?? null ) ? $axis['options'] : array() as $option ) {
				$option = trim( (string) $option );

				if ( '' !== $option ) {
					$options[] = $option;
				}
			}

			if ( '' === $name || array() === $options ) {
				continue;
			}

			$tax    = sanitize_key( (string) ( $axis['taxonomy'] ?? '' ) );
			$global = '' !== $tax && str_starts_with( $tax, 'pa_' ) && taxonomy_exists( $tax );
			$attribute = new \WC_Product_Attribute();
			$attribute->set_position( count( $attributes ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );

			if ( $global ) {
				$ids = array();

				foreach ( $options as $option ) {
					$term = $this->term_id( $option, $tax );

					if ( $term > 0 ) {
						$ids[] = $term;
					}
				}

				$ids = array_values( array_unique( $ids ) );

				if ( array() === $ids ) {
					continue;
				}

				$attribute->set_id( wc_attribute_taxonomy_id_by_name( $tax ) );
				$attribute->set_name( $tax );
				$attribute->set_options( $ids );
				$attributes[ $tax ] = $attribute;
				continue;
			}

			$attribute->set_id( 0 );
			$attribute->set_name( $name );
			$attribute->set_options( array_values( array_unique( $options ) ) );
			$attributes[ sanitize_title( $name ) ] = $attribute;
		}

		if ( array() !== $attributes ) {
			$product->set_attributes( $attributes );
		}
	}

	/**
	 * @param array<string, string> $attrs
	 */
	/**
	 * @param array<string, string> $taxonomy
	 */
	private function merge_parent_options( int $parent_id, array $attrs, array $taxonomy = array() ): void {
		$parent = wc_get_product( $parent_id );

		if ( ! $parent instanceof \WC_Product_Variable ) {
			if ( ! $parent instanceof \WC_Product ) {
				return;
			}

			$parent = $this->as_variable( $parent );
		}

		if ( ! $parent instanceof \WC_Product_Variable ) {
			return;
		}

		$existing = array();

		foreach ( $parent->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$existing[ sanitize_title( $attribute->get_name() ) ] = $attribute;
			}
		}

		foreach ( $attrs as $name => $value ) {
			$tax    = $taxonomy[ $name ] ?? '';
			$global = '' !== $tax && taxonomy_exists( $tax );
			$key    = $global ? $tax : sanitize_title( $name );

			if ( '' === $key ) {
				continue;
			}

			$options = array();

			if ( isset( $existing[ $key ] ) ) {
				foreach ( $existing[ $key ]->get_options() as $option ) {
					if ( $global ) {
						$id = (int) $option;

						if ( $id > 0 ) {
							$options[] = $id;
						}

						continue;
					}

					$text = trim( (string) $option );

					if ( '' === $text ) {
						continue;
					}

					if ( str_contains( $text, '|' ) ) {
						foreach ( wc_get_text_attributes( $text ) as $part ) {
							$options[] = $part;
						}
					} else {
						$options[] = $text;
					}
				}
			}

			if ( $global ) {
				$term = $this->term_id( $value, $tax );

				if ( $term > 0 ) {
					$options[] = $term;
				}

				$options = array_values( array_unique( array_filter( $options ) ) );

				if ( array() === $options ) {
					continue;
				}
			} else {
				$options[] = $value;
				$options   = array_values( array_unique( array_filter( $options ) ) );
			}

			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( $global ? wc_attribute_taxonomy_id_by_name( $tax ) : 0 );
			$attribute->set_name( $global ? $tax : $name );
			$attribute->set_options( $options );
			$attribute->set_position( isset( $existing[ $key ] ) ? $existing[ $key ]->get_position() : count( $existing ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$existing[ $key ] = $attribute;
		}

		$parent->set_attributes( $existing );
		$parent->set_manage_stock( false );
		$parent->save();
	}

	/**
	 * @param array<string, string> $attrs
	 * @param array<string, string> $taxonomy
	 * @return array<string, string>
	 */
	private function variation_attributes( array $attrs, array $taxonomy = array() ): array {
		$map = array();

		foreach ( $attrs as $name => $value ) {
			$tax = $taxonomy[ $name ] ?? '';
			$key = '' !== $tax ? $tax : sanitize_title( $name );

			if ( '' !== $key ) {
				$map[ 'attribute_' . $key ] = '' !== $tax ? sanitize_title( $value ) : $value;
			}
		}

		return $map;
	}

	/**
	 * @param array<string, string> $attrs
	 * @return list<array{name: string, options: list<string>}>
	 */
	/**
	 * @param array<string, string> $taxonomy
	 * @return list<array{name: string, options: list<string>, taxonomy?: string}>
	 */
	private function axes_from_values( array $attrs, array $taxonomy = array() ): array {
		$axes = array();

		foreach ( $attrs as $name => $value ) {
			$axis = array(
				'name'    => $name,
				'options' => array( $value ),
			);

			if ( ! empty( $taxonomy[ $name ] ) ) {
				$axis['taxonomy'] = $taxonomy[ $name ];
			}

			$axes[] = $axis;
		}

		return $axes;
	}

	private function stock( \WC_Product $product, ?array $stock ): void {
		if ( $this->holds_manual_stock() ) {
			return;
		}

		$status = Availability::status( $stock, $this->availability_config() );

		if ( null !== $status && $this->imports_on_request( self::on_request( $stock ) ) && 'instock' === (string) ( $this->settings['on_request_status'] ?? '' ) ) {
			$status = Availability::IN;
		}

		$created = $product->get_id() < 1;

		if ( null === $status ) {
			$this->mark_availability( $product, 'unknown' );

			if ( $created ) {
				$product->set_manage_stock( false );
				$product->set_backorders( 'no' );
				$product->set_stock_status( Availability::OUT );
			}

			return;
		}

		$this->mark_availability( $product, '' );

		if ( $product->get_manage_stock() ) {
			$product->set_manage_stock( false );
		}

		if ( 'no' !== $product->get_backorders() ) {
			$product->set_backorders( 'no' );
		}

		if ( $product->get_stock_status() !== $status ) {
			$product->set_stock_status( $status );
		}
	}

	/**
	 * A supplier whose stock import was turned off keeps shop-managed stock until the merchant saves availability.
	 */
	private function holds_manual_stock(): bool {
		return $this->flag_saved( 'import_stock' )
			&& ! $this->source_flag( 'import_stock', true )
			&& ! $this->source_flag( 'availability_confirmed', false );
	}

	/**
	 * @return array{mode: string, minimum: int, rules: list<array{value: string, status: string}>}
	 */
	private function availability_config(): array {
		$source = Sources::get( $this->supplier );
		$saved  = is_array( $source ) && is_array( $source['availability'] ?? null ) ? $source['availability'] : array();

		return Availability::config( $saved );
	}

	/**
	 * Unknown availability keeps the last status already stored for this link.
	 */
	/**
	 * Unknown stays null so a missing value is not stored as out of stock.
	 */
	private function stored_stock( ?array $stock, ?object $link, bool $shown ): ?int {
		if ( null === Availability::status( $stock, $this->availability_config() ) ) {
			return null !== $link && null !== $link->in_stock ? (int) $link->in_stock : null;
		}

		return (int) $shown;
	}

	private function shown_stock( ?array $stock, ?object $link ): bool {
		$status = Availability::status( $stock, $this->availability_config() );

		if ( null === $status ) {
			return null !== $link && null !== $link->in_stock && (bool) (int) $link->in_stock;
		}

		if ( $this->imports_on_request( self::on_request( $stock ) ) && 'instock' === (string) ( $this->settings['on_request_status'] ?? '' ) ) {
			return true;
		}

		return Availability::IN === $status;
	}

	private function mark_availability( \WC_Product $product, string $problem ): void {
		$current = (string) $product->get_meta( '_cbc_availability' );

		if ( '' === $problem ) {
			if ( '' !== $current ) {
				$product->delete_meta_data( '_cbc_availability' );
			}

			return;
		}

		if ( $current !== $problem ) {
			$product->update_meta_data( '_cbc_availability', $problem );
		}
	}

	/**
	 * Per-supplier checkbox wins when it has been saved; otherwise the shop-wide stock_mode.
	 */
	/**
	 * Photos stay on the product when the supplier toggle is off. Gallery off keeps photos already attached.
	 *
	 * @param array<string, mixed> $item
	 * @return list<mixed>|null
	 */
	/**
	 * @param array<string, mixed> $item
	 * @return list<mixed>|null
	 */
	private function images_for( array $item ) {
		$flags  = self::photo_flags( Sources::get( $this->supplier ) ?? array() );
		$images = $item['images'] ?? null;

		if ( ( ! $flags['featured'] && ! $flags['gallery'] ) || ! is_array( $images ) || array() === $images ) {
			return null;
		}

		if ( $flags['featured'] && ! $flags['gallery'] ) {
			return array_slice( $images, 0, 1 );
		}

		return $images;
	}

	/**
	 * A missing gallery flag stays off when featured import was explicitly turned off.
	 *
	 * @param array<string, mixed> $source
	 * @return array{featured: bool, gallery: bool}
	 */
	public static function photo_flags( array $source ): array {
		$images_saved = array_key_exists( 'import_images', $source );
		$gallery_saved = array_key_exists( 'import_gallery', $source );
		$featured      = $images_saved ? ! empty( $source['import_images'] ) : true;

		if ( $gallery_saved ) {
			$gallery = ! empty( $source['import_gallery'] );
		} else {
			$gallery = ! ( $images_saved && empty( $source['import_images'] ) );
		}

		return array(
			'featured' => $featured,
			'gallery'  => $gallery,
		);
	}

	/**
	 * Gallery stays on the product. Only an explicit off switch stops new gallery jobs.
	 */
	private function keeps_gallery(): bool {
		return ! self::photo_flags( Sources::get( $this->supplier ) ?? array() )['gallery'];
	}

	/**
	 * Gallery-only import must not replace the current featured image.
	 */
	private function keeps_featured(): bool {
		$flags = self::photo_flags( Sources::get( $this->supplier ) ?? array() );

		return ! $flags['featured'] && $flags['gallery'];
	}

	private function flag_saved( string $flag ): bool {
		$source = Sources::get( $this->supplier );

		return is_array( $source ) && array_key_exists( $flag, $source );
	}

	/**
	 * A missing flag keeps the previous behaviour.
	 */
	private function source_flag( string $flag, bool $fallback ): bool {
		$source = Sources::get( $this->supplier );

		if ( is_array( $source ) && array_key_exists( $flag, $source ) ) {
			return (bool) $source[ $flag ];
		}

		return $fallback;
	}

	private function wants_quantity(): bool {
		$source = Sources::get( $this->supplier );

		if ( is_array( $source ) && array_key_exists( 'import_quantity', $source ) ) {
			return (bool) $source['import_quantity'];
		}

		return 'quantity' === ( $this->settings['stock_mode'] ?? 'status' );
	}

	/**
	 * Global attributes (pa_*) go on the product before saving; Woo assigns their terms on save.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function attributes( \WC_Product $product, array $fields ): void {
		$attributes = $product->get_attributes();
		$changed    = false;

		foreach ( $fields as $target => $value ) {
			if ( ! str_starts_with( (string) $target, 'pa_' ) || ! is_scalar( $value ) || ! taxonomy_exists( $target ) ) {
				continue;
			}

			$name = sanitize_text_field( (string) $value );
			$term = '' === $name ? 0 : $this->term_id( $name, $target );

			if ( 0 === $term ) {
				continue;
			}

			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( $target ) );
			$attribute->set_name( $target );
			$attribute->set_options( array( $term ) );
			$attribute->set_visible( true );

			$attributes[ $target ] = $attribute;
			$changed               = true;
		}

		if ( $changed ) {
			$product->set_attributes( $attributes );
		}
	}

	/**
	 * The specification table as the product's own attributes, shown under additional information. Each
	 * import replaces the attributes the table added before; one the shop set up under the same name
	 * stays as the shop keeps it.
	 *
	 * @param array<int, mixed> $specs [name, value] rows in the supplier's order.
	 */
	private function specs( \WC_Product $product, array $specs ): void {
		if ( array() === $specs ) {
			return;
		}

		$attributes = $product->get_attributes();
		$owned      = $product->get_meta( self::SPEC_KEYS, true );

		foreach ( is_array( $owned ) ? $owned : array() as $key ) {
			unset( $attributes[ $key ] );
		}

		$position = 0;

		foreach ( $attributes as $attribute ) {
			$position = max( $position, $attribute->get_position() + 1 );
		}

		$table = array();

		foreach ( $specs as $spec ) {
			$name  = is_array( $spec ) ? mb_substr( self::spec_text( $spec[0] ?? '' ), 0, self::SPEC_NAME_LENGTH ) : '';
			$value = is_array( $spec ) ? self::spec_text( $spec[1] ?? '' ) : '';
			$key   = sanitize_title( $name );

			if ( '' === $name || '' === $value || '' === $key || isset( $attributes[ $key ] ) ) {
				continue;
			}

			if ( ! isset( $table[ $key ] ) ) {
				$table[ $key ] = array( $name, array( $value ) );
			} elseif ( ! in_array( $value, $table[ $key ][1], true ) ) {
				$table[ $key ][1][] = $value;
			}
		}

		foreach ( $table as $key => [ $name, $values ] ) {
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( 0 );
			$attribute->set_name( $name );
			$attribute->set_options( array( implode( ', ', $values ) ) );
			$attribute->set_position( $position++ );
			$attribute->set_visible( true );
			$attribute->set_variation( false );

			$attributes[ $key ] = $attribute;
		}

		$product->set_attributes( $attributes );

		if ( array() === $table ) {
			$product->delete_meta_data( self::SPEC_KEYS );
		} else {
			$product->update_meta_data( self::SPEC_KEYS, array_map( 'strval', array_keys( $table ) ) );
		}
	}

	/**
	 * Plain text for a specification: tags out, spaces collapsed, and no Woo value separator, which would
	 * split one value into several. A value such as "<5 ms" stays as it is.
	 *
	 * @param mixed $text
	 */
	private static function spec_text( $text ): string {
		if ( ! is_scalar( $text ) ) {
			return '';
		}

		$text = preg_replace( '/<\/?[a-z][^>]*>/i', ' ', str_replace( WC_DELIMITER, '/', (string) $text ) );

		return trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
	}

	/**
	 * Brand, tags, and extra product taxonomies (tax_{taxonomy}) from other plugins.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function terms( int $id, array $fields ): void {
		$brand = is_scalar( $fields['brand'] ?? null ) ? sanitize_text_field( (string) $fields['brand'] ) : '';

		if ( '' !== $brand && taxonomy_exists( 'product_brand' ) ) {
			$term = $this->term_id( $brand, 'product_brand' );

			if ( $term > 0 ) {
				wp_set_object_terms( $id, array( $term ), 'product_brand' );
			}
		}

		$tags = is_scalar( $fields['tags'] ?? null ) ? array_filter( array_map( 'sanitize_text_field', explode( ',', (string) $fields['tags'] ) ) ) : array();

		if ( array() !== $tags ) {
			wp_set_object_terms( $id, array_values( $tags ), 'product_tag' );
		}

		if ( ! License::allows_plugin_taxonomies() ) {
			return;
		}

		$skip = array(
			'product_cat'            => true,
			'product_tag'            => true,
			'product_type'           => true,
			'product_shipping_class' => true,
			'product_visibility'     => true,
			'product_brand'          => true,
		);

		foreach ( $fields as $target => $value ) {
			if ( ! is_string( $target ) || ! str_starts_with( $target, 'tax_' ) || ! is_scalar( $value ) ) {
				continue;
			}

			$taxonomy = substr( $target, 4 );

			if ( '' === $taxonomy || isset( $skip[ $taxonomy ] ) || str_starts_with( $taxonomy, 'pa_' ) ) {
				continue;
			}

			if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/', $taxonomy ) || ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( 'product', $taxonomy ) ) {
				continue;
			}

			$names = array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', (string) $value ) ) ) );

			if ( array() === $names ) {
				continue;
			}

			$terms = array();

			foreach ( $names as $name ) {
				$term = $this->term_id( $name, $taxonomy );

				if ( $term > 0 ) {
					$terms[] = $term;
				}
			}

			if ( array() !== $terms ) {
				wp_set_object_terms( $id, $terms, $taxonomy );
			}
		}
	}

	/**
	 * Business-plan ACF product fields. The hub key is acf_{name}.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function acf( int $id, array $fields ): void {
		if ( ! License::allows_acf() || ! function_exists( 'update_field' ) ) {
			return;
		}

		foreach ( $fields as $target => $value ) {
			if ( ! is_string( $target ) || ! str_starts_with( $target, 'acf_' ) || ! is_scalar( $value ) ) {
				continue;
			}

			$name = substr( $target, 4 );

			if ( '' === $name || ! preg_match( '/^[a-z0-9_-]{1,60}$/', $name ) ) {
				continue;
			}

			update_field( $name, wp_kses_post( (string) $value ), $id );
		}
	}

	private function term_id( string $name, string $taxonomy ): int {
		$found = term_exists( $name, $taxonomy );

		if ( empty( $found ) ) {
			$found = wp_insert_term( $name, $taxonomy );

			if ( is_wp_error( $found ) ) {
				return (int) $found->get_error_data( 'term_exists' );
			}
		}

		return (int) ( is_array( $found ) ? $found['term_id'] : $found );
	}
}
