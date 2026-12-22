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

use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Log;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Price_Way;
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

	/**
	 * A product made under "Preskoči nove proizvode bez fotografije" that waits for its main photo (2.1.7):
	 * a draft until the photo queue places a valid main photo (reveal()), then published if all else holds.
	 */
	public const PHOTO = 'photo';


	/** SKU whose photo lock this writer holds during its write (hold_photo()), '' when none. */
	private string $photo_held = '';

	/** Product meta with the keys of the attributes the specification table added. */
	public const SPEC_KEYS = '_cbc_spec_keys';

	/** Product meta: the keys of the attributes "Atribut proizvoda" added (2.1.8); only those are ever replaced. */
	public const ATTRIBUTE_KEYS = '_cbc_attribute_keys';

	/** The shop asked that imports leave this product completely alone. */
	public const LOCKED = '_cbc_locked';

	/** Imports write the price and the stock, and still follow the hide rules. Content stays. */
	public const PRICES_ONLY = '_cbc_prices_only';

	/**
	 * The supplier's quantity the plugin last put on the product. While the supplier still states the same
	 * number, the shop's own count stays (orders, refunds, manual corrections); a new number is the
	 * supplier's new snapshot and replaces it, as in V1.
	 */
	public const STOCK_APPLIED = '_cbc_stock_applied';

	/** Backorders this plugin allowed for a product without pieces (stock rules, 2.1.7); only these go back. */
	public const BACKORDERS = '_cbc_backorders';

	/**
	 * Supplier and SKU of a product this plugin created, saved with the product itself. A write that died
	 * after the product was saved and before its link row finds its own product by it (adopt()); a shop
	 * product never has it, so the rules for the shop's own products stay as they are.
	 */
	public const ORIGIN = '_cbc_origin';

	private const SPEC_NAME_LENGTH = 200;

	private string $supplier;

	private Categories $categories;

	/** @var array<string, mixed> */
	private array $settings;

	/** This write hid or trashed the product. */
	private bool $hid = false;

	/** The configuration revision this writer's settings belong to (Config). */
	private int $revision;

	public function __construct( string $supplier ) {
		$this->revision   = Config::sync();
		$this->supplier   = $supplier;
		$this->categories = new Categories( $supplier );
		$this->settings   = Settings::get();

		Price_Way::forget();
	}

	/**
	 * Stops a write that a newer configuration would make differently: checked against the table right
	 * before each product's write (after its EAN is held), not only when the job started.
	 *
	 * @throws Config_Changed When a setting was saved since this writer was made.
	 */
	private function current(): void {
		if ( Config::now() !== $this->revision ) {
			throw new Config_Changed();
		}
	}

	/**
	 * A whole item: content, price, stock, images and category.
	 *
	 * @param array<string, mixed> $item {sku, fields, stock, images, brand, ean, category, specs?} as the server sends it.
	 * @return string One of the result constants.
	 */
	public function write( array $item ): string {
		try {
			return $this->settled_write( self::sku( $item ), fn (): string => $this->write_now( $item ) );
		} finally {
			if ( '' !== $this->photo_held ) {
				self::photo_unlock( $this->supplier, $this->photo_held );
				$this->photo_held = '';
			}
		}
	}

	/**
	 * A setting saved while the product was written: the write may have read the old one, so the row
	 * forgets what was written and the caller writes the product again with a new writer.
	 *
	 * @throws Config_Changed When the configuration moved during the write.
	 */
	private function settled_write( string $sku, callable $work ): string {
		$result = $work();

		if ( '' !== $sku && Config::now() !== $this->revision ) {
			$this->save_link(
				$sku,
				true,
				array(
					'hash'       => '',
					'offer_hash' => '',
				)
			);

			throw new Config_Changed();
		}

		return $result;
	}

	/**
	 * The writer for one row of a background job, made again whenever a setting was saved before or
	 * during the row's work, which then runs again (bounded; a job that still sees changes stops and
	 * resumes with the next run).
	 *
	 * @template T
	 * @param callable(self): T $work
	 * @return T
	 * @throws Config_Changed When the configuration keeps moving.
	 */
	public static function steady( string $supplier, ?self &$writer, callable $work ) {
		for ( $try = 1; ; ++$try ) {
			if ( null === $writer || Config::now() !== $writer->revision ) {
				$writer = new self( $supplier );
			}

			try {
				$result = $work( $writer );

				if ( Config::now() === $writer->revision ) {
					return $result;
				}
			} catch ( Config_Changed $e ) {
				unset( $e );
			}

			if ( $try >= 5 ) {
				throw new Config_Changed();
			}
		}
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function write_now( array $item ): string {
		if ( Sync_Hold::active() ) {
			return self::SKIPPED;
		}

		$sku = self::sku( $item );

		if ( '' === $sku ) {
			return self::FAILED;
		}

		$this->current();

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
		$retail   = self::amount( $fields, Price_Way::SELLING );
		$sale     = self::amount( $fields, Price_Way::SALE );
		$path     = self::path( $item );
		$brand    = Margins::brand( $item['brand'] ?? '' );
		$woo      = self::woo_sku( $item, $sku );
		$link     = $this->link( $sku ) ?? $this->adopt( $sku, $woo );

		// Waiting for its main photo: the photo queue may be publishing it now (reveal()). Its lock first,
		// then the link as that left it.
		if ( null !== $link && self::PHOTO === (string) $link->hidden ) {
			if ( ! $this->hold_photo( $sku ) ) {
				Import::request_rewrite( $this->supplier, array( $sku ) ); // Written again by the next run.

				return self::SKIPPED;
			}

			$link = $this->link( $sku );
		}
		$stock    = self::known( $stock, $link );
		$at       = self::offer_at( $item );
		$stale    = self::older( $link, $at );
		$content  = $item;

		// A newer price list already stands on the row: the content goes on, its price and stock stay.
		if ( $stale ) {
			$cost   = null === $link->cost ? null : (float) $link->cost;
			$retail = null === $link->retail ? null : (float) $link->retail;
			$sale   = null === $link->sale ? null : (float) $link->sale;
			$stock  = self::link_stock( $link );
			$at     = (int) $link->offer_at;
		}

		$offer    = $stale ? (string) $link->offer_hash : self::hash( self::offer_parts( $cost, $stock, $retail, $sale ) );
		$in_stock = self::in_stock( $stock );
		$standing = self::standing( $link, $stock, $in_stock, $this->supplier );

		// The same supplier offer is not put on the product again: local sales and manual prices stay.
		$same_offer = null !== $link && (string) $link->offer_hash === $offer;

		unset( $content['stock'], $content['ean'], $content['fields']['regular_price'], $content['fields'][ Price_Way::SELLING ], $content['fields'][ Price_Way::SALE ], $content['offer_at'], $content['intake'] );

		$hash  = self::hash( $content );
		$terms = array(
			'cost'          => $cost,
			'retail'        => $retail,
			'sale'          => $sale,
			'stock'         => self::quantity( $stock ),
			'in_stock'      => null === $stock ? null : (int) $in_stock,
			'on_request'    => null === $stock ? null : (int) self::on_request( $stock ),
			'ean'           => $ean,
			'category_path' => Margins::encode_path( $path ),
			'brand'         => $brand,
		) + ( $at > 0 ? array( 'offer_at' => $at ) : array() );

		if (
			null !== $link
			&& $link->hash === $hash
			&& $link->offer_hash === $offer
			&& '' !== (string) $link->category_path
			&& (int) $link->offers <= 1
			&& $this->settled( $link, $standing )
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

			if ( $content_same && $link->offer_hash === $offer && '' !== (string) $link->category_path && ( $group || $this->settled( $link, $standing ) ) ) {
				if ( (string) $link->ean !== $ean || ( null === $link->in_stock && null !== $stock ) ) {
					$this->save_link( $sku, true, $terms );
				}

				return $group && $this->settle( $own ) ? self::UPDATED : self::UNCHANGED;
			}
		} elseif ( null === $product ) {
			$claimed = $this->claim_prior( $sku, $woo, $ean, $terms, $hash, $offer );

			if ( is_string( $claimed ) ) {
				return $claimed;
			}

			if ( is_array( $claimed ) ) {
				$product     = $claimed['product'];
				$own         = $claimed['id'];
				$prices_only = $claimed['prices_only'];
			} elseif ( ! $this->may_create( $woo, $item, self::in_stock( $stock ) ) ) {
				$existing_id = '' === $woo ? 0 : (int) wc_get_product_id_by_sku( $woo );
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
			$winner = $this->crowned( Offers::of( $own ), $product );
		}

		try {
			if ( $created ) {
				$product = is_array( $item['variable'] ?? null ) ? new \WC_Product_Variable() : new \WC_Product_Simple();
				$product->set_sku( $woo );
				$product->update_meta_data( self::ORIGIN, $this->supplier . '|' . $sku );
				$product->set_status( (string) $this->settings['product_status'] );
			} elseif ( is_array( $item['variable'] ?? null ) ) {
				$product = $this->as_variable( $product );
			}

			if ( ! $prices_only ) {
				Targets::props( $product, $fields );

				if ( ! $created ) {
					$this->confirmed_sku( $product, $item, $woo );
				}
			}

			if ( null === $winner ) {
				if ( $created || ! $same_offer ) {
					$this->price( $product, $cost, $path, $brand, $sku, $retail, $sale );
					$this->stock( $product, $stock );
				}
			} else {
				$this->offer_on( $product, $winner );
			}

			if ( ! $prices_only ) {
				if ( $product instanceof \WC_Product_Variable && is_array( $item['variable'] ?? null ) ) {
					$this->set_variable_attributes( $product, $item['variable'] );
					$product->set_manage_stock( false );
				}

				if ( is_array( $item['specs'] ?? null ) ) {
					$this->specs( $product, $item['specs'] );
				}

				if ( is_array( $item['attributes'] ?? null ) ) {
					$this->own_attributes( $product, $item['attributes'] );
				}

				$term = $this->categories->term( is_array( $item['category'] ?? null ) ? $item['category'] : array() );

				if ( $term > 0 ) {
					$product->set_category_ids( array( $term ) );
				}
			}

			$shown = $this->visibility( $product, $created ? null : $link, null === $winner ? self::shown( $product, $stock, $in_stock, $this->supplier, $created ? null : $link ) : self::shown( $product, self::link_stock( $winner ), Offers::in_stock( $winner ), (string) $winner->supplier, $link ), null === $winner ? self::on_request( $stock ) : Offers::on_request( $winner ), true );

			// "Preskoči bez fotografije": a product made now is published only once its main photo is in the
			// media library (2.1.7). Until then a draft that waits for it; the photo queue publishes it.
			if ( $created && '' === $shown[0] && 'publish' === $product->get_status() && $this->photo_less( $product ) && ! empty( $item['images'] ) ) {
				$product->set_status( 'draft' );
				$shown = array( self::PHOTO, 'publish', false );
			}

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
			Targets::after( $product, $fields );
		}

		$stored = $terms + array(
			'product_id'    => $id,
			'offer_hash'    => $offer,
			'hidden'        => $shown[0],
			'hidden_status' => $shown[1],
			'synced_at'     => current_time( 'mysql', true ),
		);

		if ( ! $prices_only ) {
			$stored['hash'] = $hash;

			// Photos the source could not say this time (a source of the supplier not read whole) leave the
			// product's photos and its photo request as they are; a new product gets the known ones (2.1.4).
			if ( self::takes_photos( $item, $created ) ) {
				$stored['images'] = $shown[2] ? null : Product_Media::queue( $product, $item['images'] ?? null );

				if ( is_string( $stored['images'] ) ) {
					Media_Queue::poke();
				}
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
	 * the offer left alone takes over from the winner, or brings the paused rule when the plan paused its
	 * supplier. An offer of a supplier the shop paused stays exactly as it is.
	 *
	 * @return bool Whether the product changed.
	 */
	public function settle( int $product_id ): bool {
		// Offers of a product that waits for its main photo: the product's lock of each first (reveal() may be
		// deciding about it), then everything is read again as it stands.
		$waits = array();

		foreach ( Offers::of( $product_id ) as $offer ) {
			if ( self::PHOTO === (string) $offer->hidden ) {
				$waits[ self::photo_lock_name( (string) $offer->supplier, (string) $offer->sku ) ] = array( (string) $offer->supplier, (string) $offer->sku );
			}
		}

		ksort( $waits );
		$held = array();

		foreach ( $waits as $wait ) {
			if ( ! self::photo_lock( $wait[0], $wait[1] ) ) {
				foreach ( $held as $done ) {
					self::photo_unlock( $done[0], $done[1] );
				}

				foreach ( $waits as $again ) {
					Import::request_rewrite( $again[0], array( $again[1] ) ); // Settled again by the next run.
				}

				return false;
			}

			$held[] = $wait;
		}

		try {
			if ( array() !== $held ) {
				clean_post_cache( $product_id );
			}

			return $this->settle_now( $product_id );
		} finally {
			foreach ( $held as $done ) {
				self::photo_unlock( $done[0], $done[1] );
			}
		}
	}

	private function settle_now( int $product_id ): bool {
		$offers = Offers::of( $product_id );

		if ( count( $offers ) < 2 ) {
			if ( array() === $offers ) {
				return false;
			}

			$alone = $offers[0];

			// Paused by the shop, or its stock waits to be mapped again: the offer stays exactly as it is.
			if ( Slots::MANUAL === Slots::state( (string) $alone->supplier ) || Feed::remap( (string) $alone->supplier ) ) {
				return false;
			}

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

		$winner = $this->crowned( $offers, $product );

		try {
			$this->offer_on( $product, $winner );

			$shown   = $this->visibility( $product, $offers[0], self::shown( $product, self::link_stock( $winner ), Offers::in_stock( $winner ), (string) $winner->supplier, $offers[0] ), Offers::on_request( $winner ), true );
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

			$shown   = $this->visibility( $product, $offer, self::shown( $product, self::link_stock( $offer ), Offers::in_stock( $offer ), (string) $offer->supplier, $offer ), Offers::on_request( $offer ), false );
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
	 * The winner comes from the offers that count: a supplier the shop paused keeps its last offer, so the
	 * pause alone changes no winner; an offer of a plan-paused one wins only when it stands alone.
	 *
	 * @param list<object> $offers
	 */
	private function crowned( array $offers, ?\WC_Product $product = null ): object {
		$live   = array_values( array_filter( $offers, static fn ( object $offer ): bool => Slots::counts( (string) $offer->supplier ) ) );
		$winner = Offers::pick( array() === $live ? $offers : $live, Offers::rule(), $product );

		Offers::crown( $offers, $winner );

		return $winner;
	}

	/**
	 * One offer's purchase price, with the margins of its own supplier, and its stock.
	 */
	private function offer_on( \WC_Product $product, object $offer ): void {
		self::put_price(
			$product,
			(string) $offer->supplier,
			(string) $offer->sku,
			null === $offer->cost ? null : (float) $offer->cost,
			isset( $offer->retail ) && null !== $offer->retail ? (float) $offer->retail : null,
			isset( $offer->sale ) && null !== $offer->sale ? (float) $offer->sale : null,
			Margins::decode_path( (string) $offer->category_path ),
			(string) $offer->brand
		);

		if ( null !== $offer->in_stock ) {
			$this->stock(
				$product,
				array(
					'quantity'   => null === $offer->stock ? null : (int) $offer->stock,
					'in_stock'   => (bool) (int) $offer->in_stock,
					'on_request' => Offers::on_request( $offer ),
				),
				(string) $offer->supplier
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
			$this->current(); // The EAN may have been waited for.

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
		try {
			return $this->settled_write( self::sku( $item ), fn (): string => $this->offer_now( $item ) );
		} finally {
			if ( '' !== $this->photo_held ) {
				self::photo_unlock( $this->supplier, $this->photo_held );
				$this->photo_held = '';
			}
		}
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function offer_now( array $item ): string {
		$this->hid = false;
		$sku       = self::sku( $item );

		if ( '' === $sku ) {
			return self::FAILED;
		}

		$this->current();

		$link = $this->link( $sku );

		// Waiting for its main photo: the product's lock first (reveal()), then the link as it stands.
		if ( null !== $link && self::PHOTO === (string) $link->hidden ) {
			if ( ! $this->hold_photo( $sku ) ) {
				Import::request_rewrite( $this->supplier, array( $sku ) ); // Written again by the next run.

				return self::SKIPPED;
			}

			$link = $this->link( $sku );
		}

		// The product row is gone (trashed for good, deleted): the import fetches the whole item.
		if ( null === $link || ! is_string( get_post_type( (int) $link->product_id ) ) ) {
			return self::UNKNOWN;
		}

		$at = self::offer_at( $item );

		// An older price list never replaces a newer one, whichever worker finishes last.
		if ( self::older( $link, $at ) ) {
			return self::UNCHANGED;
		}

		$fields   = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();
		$stock    = self::known( is_array( $item['stock'] ?? null ) ? $item['stock'] : null, $link );
		$cost     = array_key_exists( 'regular_price', $fields ) ? self::cost( $fields ) : ( null === $link->cost ? null : (float) $link->cost );
		$retail   = array_key_exists( Price_Way::SELLING, $fields ) ? self::amount( $fields, Price_Way::SELLING ) : ( null === $link->retail ? null : (float) $link->retail );
		$sale     = array_key_exists( Price_Way::SALE, $fields ) ? self::amount( $fields, Price_Way::SALE ) : ( null === $link->sale ? null : (float) $link->sale );
		$in_stock = self::in_stock( $stock );
		$standing = self::standing( $link, $stock, $in_stock, $this->supplier );
		$terms    = array(
			'offer_hash' => self::hash( self::offer_parts( $cost, $stock, $retail, $sale ) ),
			'cost'       => $cost,
			'retail'     => $retail,
			'sale'       => $sale,
			'stock'      => self::quantity( $stock ),
			'in_stock'   => null === $stock ? null : (int) $in_stock,
			'on_request' => null === $stock ? null : (int) self::on_request( $stock ),
			'synced_at'  => current_time( 'mysql', true ),
		) + ( $at > 0 ? array( 'offer_at' => $at ) : array() );
		$same     = (string) $link->offer_hash === $terms['offer_hash'];

		// The same offer again (an overlapping page, a repeated step): the product is not loaded or saved,
		// so a sale made since the last write is never undone. Other mapped fields still go on below.
		if ( $same && array() === array_diff( array_keys( $fields ), array( 'regular_price', Price_Way::SELLING, Price_Way::SALE ) ) && ( (int) $link->offers > 1 || $this->settled( $link, $standing ) ) ) {
			if ( $at > (int) $link->offer_at ) {
				$this->save_link( $sku, true, array( 'offer_at' => $at ) );
			}

			return self::UNCHANGED;
		}

		$product = $this->product( $link );

		if ( null === $product ) {
			return self::UNKNOWN;
		}

		if ( self::user_trashed( $product, $link ) || self::is_locked( $product ) ) {
			return self::SKIPPED;
		}

		$prices_only = self::prices_only( $product );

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
				Targets::props( $product, $fields );
			}

			if ( ! $same ) {
				$this->price( $product, $cost, Margins::decode_path( (string) $link->category_path ), (string) $link->brand, $sku, $retail, $sale );
				$this->stock( $product, $stock );
			}

			$shown   = $this->visibility( $product, $link, self::shown( $product, $stock, $in_stock, $this->supplier, $link ), self::on_request( $stock ), false );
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
	 * A product the supplier dropped, one that left the shop's choice, or one of a paused supplier, handled
	 * as the settings ask. When other offers stand on the product, only this offer leaves and the product stays.
	 *
	 * @param string $reason self::MISSING, self::EXCLUDED or self::PAUSED.
	 */
	public function remove( string $sku, string $reason ): string {
		$this->current();

		$this->hid = false;
		$link      = $this->link( $sku );

		if ( null === $link ) {
			return self::UNCHANGED;
		}

		$product = $this->product( $link );

		if ( null !== $product && self::is_locked( $product ) ) {
			return self::UNCHANGED;
		}

		$action = (string) $this->settings[ self::MISSING === $reason || self::PAUSED === $reason ? $reason : 'excluded' ];

		// The first syncs after the move from the old hub: an offer leaving a shared product waits too.
		if ( null !== $product && (int) $link->offers > 1 && self::PAUSED !== $reason && First_Sync::keeps( $this->supplier, $sku, 'offer', false ) ) {
			return self::UNCHANGED;
		}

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

		if ( null === $product ) {
			$this->forget( $sku );
			return self::UNCHANGED;
		}

		if ( self::PAUSED === $reason && self::PAUSED === $link->hidden ) {
			return $this->remember( $sku, $this->repause( $product, $link, $action ) );
		}

		if ( Settings::LEAVE === $action || $reason === $link->hidden || self::user_trashed( $product, $link ) ) {
			return self::UNCHANGED;
		}

		// The first syncs after the move from the old hub: the new local catalog only says what would go.
		if ( self::PAUSED !== $reason && First_Sync::keeps( $this->supplier, $sku, $reason, Settings::DELETE === $action ) ) {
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
		$this->current();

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
	 * The price again from the stored offer (purchase price with the margins now in force, or the supplier's
	 * selling and sale price with the price options now in force).
	 *
	 * @param object $row Link row: product_id, sku, cost, retail, sale, category_path, brand.
	 * @return bool Whether the price changed.
	 */
	public static function reprice( string $supplier, object $row ): bool {
		$product = wc_get_product( (int) $row->product_id );

		if ( ! $product instanceof \WC_Product || self::is_locked( $product ) ) {
			return false;
		}

		self::put_price(
			$product,
			$supplier,
			(string) $row->sku,
			null === $row->cost ? null : (float) $row->cost,
			null === $row->retail ? null : (float) $row->retail,
			null === $row->sale ? null : (float) $row->sale,
			Margins::decode_path( (string) $row->category_path ),
			(string) $row->brand
		);

		if ( array() === $product->get_changes() ) {
			return false;
		}

		$product->save();

		return true;
	}

	/**
	 * Writes stock again from the numbers already on the link, after on_request_status changed.
	 */
	public function restock( object $row ): bool {
		// Waiting for its main photo: under the product's lock, with the link as reveal() may have left it.
		if ( self::PHOTO === (string) $row->hidden ) {
			if ( ! $this->hold_photo( (string) $row->sku ) ) {
				return false;
			}

			try {
				$link = $this->link( (string) $row->sku );

				if ( null === $link ) {
					return false;
				}

				$row->hidden        = $link->hidden;
				$row->hidden_status = $link->hidden_status;

				return $this->restock_now( $row );
			} finally {
				self::photo_unlock( $this->supplier, $this->photo_held );
				$this->photo_held = '';
			}
		}

		return $this->restock_now( $row );
	}

	private function restock_now( object $row ): bool {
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

			$shown   = $this->visibility( $product, $row, self::shown( $product, $stock, (bool) (int) $row->in_stock, $this->supplier, $row ), ! empty( $row->on_request ), false );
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
	 * The shop's SKU: the product's key unless the mapping takes SKU from another field (2.1.7, Feed); ''
	 * when SKU is not taken, and then nothing new is made.
	 *
	 * @param array<string, mixed> $item
	 */
	private static function woo_sku( array $item, string $sku ): string {
		return array_key_exists( 'woo_sku', $item ) ? mb_substr( trim( (string) $item['woo_sku'] ), 0, 64 ) : $sku;
	}

	/**
	 * The SKU of a product the shop has moves to the newly mapped field only after the shop confirmed it
	 * (the review lists collisions). A SKU another product holds stays where it is: WooCommerce refuses it.
	 *
	 * @param array<string, mixed> $item
	 */
	private function confirmed_sku( \WC_Product $product, array $item, string $woo ): void {
		if ( empty( $item['sku_apply'] ) || '' === $woo || $product->get_sku( 'edit' ) === $woo ) {
			return;
		}

		try {
			$product->set_sku( $woo );
		} catch ( \WC_Data_Exception $e ) {
			Log::add( 'import.sku', $this->supplier, sprintf( 'SKU „%1$s” nije promijenjen u „%2$s”: drugi proizvod ga već ima.', $product->get_sku( 'edit' ), $woo ) );
		}
	}

	/**
	 * The version of the item's price and stock (µs of the supplier's data); 0 from a hub without it.
	 *
	 * @param array<string, mixed> $item
	 */
	private static function offer_at( array $item ): int {
		return max( 0, (int) ( $item['offer_at'] ?? 0 ) );
	}

	/**
	 * Whether the row already holds a newer offer than this one.
	 */
	private static function older( ?object $link, int $at ): bool {
		return null !== $link && $at > 0 && $at < (int) ( $link->offer_at ?? 0 );
	}

	/**
	 * The stock entry the row holds, as an item brings it.
	 *
	 * @return array{quantity: int|null, in_stock: bool, on_request: bool}|null
	 */
	private static function link_stock( object $link ): ?array {
		if ( null === $link->in_stock ) {
			return null;
		}

		return array(
			'quantity'   => null === $link->stock ? null : (int) $link->stock,
			'in_stock'   => (bool) (int) $link->in_stock,
			'on_request' => ! empty( $link->on_request ),
		);
	}

	/**
	 * A stock entry the supplier could not state (an MSAN level missing, empty or out of range): the row's
	 * last known stock stays, and with it the product's status. A product made now starts out of stock: an
	 * unknown level is never taken for available (2.1.6).
	 *
	 * @param array<string, mixed>|null $stock
	 * @return array<string, mixed>|null
	 */
	private static function known( ?array $stock, ?object $link ): ?array {
		if ( null === $stock || empty( $stock['unknown'] ) ) {
			return $stock;
		}

		// The stock destinations' kind (Feed::stock_entry()) stays, so unknown pieces never turn management off.
		$kind = array_intersect_key( $stock, array( 'status' => true, 'pieces' => true ) );

		if ( null === $link ) {
			return array(
				'quantity'   => null,
				'in_stock'   => false,
				'on_request' => false,
			) + $kind;
		}

		$linked = self::link_stock( $link );

		return null === $linked ? null : $linked + $kind;
	}

	/**
	 * A supplier entry with a status and no pieces: the stock status destination without the quantity
	 * (MSAN's levels, ALSO's catalog status).
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function status_only( ?array $stock, string $supplier ): bool {
		if ( null === $stock ) {
			return Feed::unknown_keeps( $supplier );
		}

		if ( ! empty( $stock['status'] ) ) {
			return true;
		}

		// An entry rebuilt from a link row (a winner, a restock) carries no flags: the supplier's kind decides.
		return empty( $stock['pieces'] ) && 'status' === Feed::stock_kind( $supplier );
	}

	/**
	 * A status without pieces: on a product that manages its stock (the shop's own quantity, another
	 * supplier's pieces) it never replaces the quantity, its local sales or the status WooCommerce derives
	 * from it (2.1.6).
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function keeps_pieces( \WC_Product $product, ?array $stock, string $supplier ): bool {
		return null !== $stock
			&& self::status_only( $stock, $supplier )
			&& ! is_numeric( $stock['quantity'] ?? null )
			&& $product->get_id() > 0
			&& $product->get_manage_stock();
	}

	/**
	 * Whether the product counts as in stock for the hide rules. A supplier that states nothing known for
	 * the product (unstated()) or leaves its quantity alone (keeps_pieces()) never hides it, publishes it
	 * again or moves it to the trash: the row keeps the visibility it has (2.1.6).
	 *
	 * @param array<string, mixed>|null $stock
	 * @param object|null               $row The row whose hidden state the hide rules read.
	 */
	private static function shown( \WC_Product $product, ?array $stock, bool $in_stock, string $supplier, ?object $row = null ): bool {
		if ( null !== $row && ( self::unstated( $stock, $supplier ) || self::keeps_pieces( $product, $stock, $supplier ) ) ) {
			return self::SOLD_OUT !== (string) $row->hidden;
		}

		// A new product whose winning offer states no stock: made as with stock not mapped, never hidden for it.
		if ( null === $row && null === $stock ) {
			return true;
		}

		return $in_stock;
	}

	/**
	 * In stock as the hide rules read it before the product is loaded (settled()): the same as shown(), with
	 * the product's own quantity read from its meta, so a product that stands as it should is not saved again.
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function standing( ?object $link, ?array $stock, bool $in_stock, string $supplier ): bool {
		if (
			null !== $link
			&& (
				self::unstated( $stock, $supplier )
				|| ( self::status_only( $stock, $supplier ) && ! is_numeric( $stock['quantity'] ?? null ) && 'yes' === get_post_meta( (int) $link->product_id, '_manage_stock', true ) )
			)
		) {
			return self::SOLD_OUT !== (string) $link->hidden;
		}

		return $in_stock;
	}

	/**
	 * No known stock for the product: the stock destinations without a known state, or stock not mapped at
	 * all (2.1.7, every supplier). The hide rules then leave the product's visibility as it is: a product
	 * hidden for no stock is not published again, a published one is not hidden.
	 *
	 * @param array<string, mixed>|null $stock
	 */
	private static function unstated( ?array $stock, string $supplier ): bool {
		unset( $supplier );

		return null === $stock;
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
	 * The supplier's selling or sale price as the hub sent it (2.1.8): null when not sent (unknown) or no
	 * number; a sale price of 0 is a confirmed end of the sale (Feed).
	 *
	 * @param array<string, mixed> $fields
	 */
	private static function amount( array $fields, string $target ): ?float {
		$value = is_scalar( $fields[ $target ] ?? null ) ? wc_format_decimal( (string) $fields[ $target ] ) : '';

		return is_numeric( $value ) && (float) $value >= 0 ? (float) $value : null;
	}

	/**
	 * Price and stock in the offer hash; the selling and sale price only when the supplier has them, so the
	 * hash of every other row stays as before.
	 *
	 * @param array<string, mixed>|null $stock
	 * @return list<mixed>
	 */
	private static function offer_parts( ?float $cost, ?array $stock, ?float $retail, ?float $sale ): array {
		return null === $retail && null === $sale ? array( $cost, $stock ) : array( $cost, $stock, $retail, $sale );
	}

	/**
	 * A valid price for a new product: the mapped selling price, or else the purchase price (2.1.7).
	 *
	 * @param array<string, mixed> $fields
	 */
	private function priced( array $fields ): bool {
		return Price_Way::of( $this->supplier )['direct'] ? self::amount( $fields, Price_Way::SELLING ) > 0 : self::cost( $fields ) > 0;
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
		// V1 0.5.24 marked a product taken over with "Poveži cijenu i zalihu" with '1', its edit screen with 'yes'.
		return ! self::is_locked( $product ) && in_array( (string) $product->get_meta( self::PRICES_ONLY ), array( 'yes', '1' ), true );
	}

	/**
	 * SKUs of the supplier whose content it writes in the shop now: linked to a product that is not in the
	 * trash, the content owner (not an offer on another supplier's product), neither locked nor prices
	 * only. Item by item details are fetched only for these: anything else would never reach the shop.
	 *
	 * @return array<string, true>
	 */
	public static function content_skus( string $supplier ): array {
		global $wpdb;

		$table = Schema::products();
		$skus  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.sku FROM {$table} c
				JOIN {$wpdb->posts} p ON p.ID = c.product_id AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = c.product_id AND m.meta_key IN (%s, %s) AND m.meta_value IN ('yes', '1')
				WHERE c.supplier = %s AND c.product_id > 0 AND c.owner = 1 AND m.meta_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				self::LOCKED,
				self::PRICES_ONLY,
				$supplier
			)
		);

		return array_fill_keys( array_map( 'strval', is_array( $skus ) ? $skus : array() ), true );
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
			case self::PHOTO:
				// A draft until its main photo (the photo queue publishes it, reveal()). One that has the photo
				// and still waits (it was out of the choice then) is written again, so visibility() decides.
				return ! ( (int) get_post_meta( (int) $link->product_id, '_thumbnail_id', true ) > 0 );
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
	private function claim_prior( string $sku, string $woo, string $ean, array $terms, string $hash, string $offer ) {
		$found = $this->find_shop( $woo, $ean );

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
			update_post_meta( $id, self::PRICES_ONLY, 'yes' );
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
		$id = '' === $sku ? 0 : (int) wc_get_product_id_by_sku( $sku );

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

	/**
	 * WooCommerce's indexed lookup table, not a postmeta scan (one scan per new product grew quadratically).
	 */
	private function id_by_gtin( string $ean ): int {
		return function_exists( 'wc_get_product_id_by_global_unique_id' ) ? (int) wc_get_product_id_by_global_unique_id( $ean ) : 0;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function may_create( string $sku, array $item, bool $in_stock, bool $variation = false ): bool {
		// The hub's intake left it out (Feed::items(): stock, on request, new products off).
		if ( empty( $this->settings['create_new'] ) || false === ( $item['intake'] ?? true ) ) {
			return false;
		}

		$fields = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();

		// A new product needs its SKU, name and a price (2.1.7): a mapping without them only updates the
		// products the shop has. A variation takes its name from its parent.
		if ( '' === $sku || ! $this->priced( $fields ) || ( ! $variation && '' === trim( is_scalar( $fields['name'] ?? null ) ? (string) $fields['name'] : '' ) ) ) {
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

		// Waiting for its main photo (2.1.7): no other reason publishes it. Once it shows a photo (or photos
		// are no longer required) it goes on as a product set aside for stock: back now, or when stock returns.
		if ( self::PHOTO === $hidden ) {
			if ( $this->photo_less( $product ) ) {
				return array( $hidden, $back, false );
			}

			$hidden = self::SOLD_OUT;
		}

		if ( ( $listed && in_array( $hidden, array( self::MISSING, self::EXCLUDED, self::PAUSED ), true ) ) || ( self::SOLD_OUT === $hidden && ! $hide ) ) {
			$to = in_array( $back, array( '', 'trash' ), true ) ? (string) $this->settings['product_status'] : $back;

			// "Preskoči bez slike": a product the plugin set aside comes back published only with a photo (2.1.4).
			// Its reason is gone, so it now waits for the photo (2.1.7): the photo queue publishes it. One in the
			// trash stays there with its reason. Published products are never touched.
			if ( 'publish' === $to && 'publish' !== $product->get_status() && $this->photo_less( $product ) ) {
				return 'trash' === $product->get_status() ? array( $hidden, $back, false ) : array( self::PHOTO, $to, false );
			}

			if ( 'trash' === $product->get_status() ) {
				wp_untrash_post( $product->get_id() );
			}

			$product->set_status( $to );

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

	/**
	 * The item's photos are unknown: a mapped picture field whose source did not arrive in this refresh
	 * (Feed). Unknown is never "no photo": nothing is removed or replaced, and no new product is made from it.
	 *
	 * @param array<string, mixed> $item
	 */
	public static function photos_unknown( array $item ): bool {
		return ! empty( $item['photos_unknown'] );
	}

	/**
	 * Whether this write sets the product's photos: always when they are known; when part of them is
	 * unknown only for a product made now, and only with the known photos (a later write adds the rest).
	 *
	 * @param array<string, mixed> $item
	 */
	private static function takes_photos( array $item, bool $created ): bool {
		return ! self::photos_unknown( $item ) || ( $created && ! empty( $item['images'] ) );
	}

	/**
	 * Under "Preskoči bez slike": the product shows no photo at all (neither its own, a gallery nor an old
	 * V1 photo address).
	 */
	private function photo_less( \WC_Product $product ): bool {
		return ! empty( $this->settings['skip_no_image'] )
			&& (int) $product->get_image_id() < 1
			&& array() === $product->get_gallery_image_ids()
			&& '' === (string) $product->get_meta( Product_Media::META_IMAGE );
	}

	/**
	 * The photo queue placed the main photo of a product that waits for it (PHOTO): the conditions are read
	 * again now, and only then the product gets the status it was made for. The caller saves the product.
	 * Paused supplier, no license, a product no longer in the chosen catalog, no price: it keeps waiting
	 * (the next write or photo decides again). Out of stock under a hiding rule: it waits for stock like any
	 * product set aside for it. Status changed by hand meanwhile: only the wait ends. The link row moves
	 * first and only from PHOTO, so a write that changed the reason meanwhile always wins.
	 */
	public static function reveal( string $supplier, string $sku, \WC_Product $product ): void {
		global $wpdb;

		$table = Schema::products();
		$read  = static fn() => $wpdb->get_row( $wpdb->prepare( "SELECT product_id, hidden, hidden_status FROM {$table} WHERE supplier = %s AND sku = %s", $supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		$link  = $read();

		if ( null === $link || self::PHOTO !== (string) $link->hidden || (int) $link->product_id !== $product->get_id() ) {
			return;
		}

		// The main photo is saved first: a run that breaks off later never leaves the product published
		// without it, and a product that still has to wait has its photo (the next write decides then).
		if ( array_key_exists( 'image_id', $product->get_changes() ) ) {
			$product->save();
		}

		// A write of this product (import, restock) holds the same lock (hold_photo()): the decision below
		// reads what that write left, never a state from before it.
		if ( ! self::photo_lock( $supplier, $sku ) ) {
			Import::request_rewrite( $supplier, array( $sku ) ); // Busy: its next write decides (settled()).

			return;
		}

		try {
			$link = $read();

			if ( null === $link || self::PHOTO !== (string) $link->hidden || (int) $link->product_id !== $product->get_id() ) {
				return;
			}

			clean_post_cache( $product->get_id() );
			$fresh = wc_get_product( $product->get_id() );

			if ( ! $fresh instanceof \WC_Product ) {
				return;
			}

			$move = static function ( string $hidden, string $back ) use ( $wpdb, $table, $supplier, $sku ): bool {
				return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET hidden = %s, hidden_status = %s WHERE supplier = %s AND sku = %s AND hidden = %s", $hidden, $back, $supplier, $sku, self::PHOTO ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
			};

			// Published or put away by hand meanwhile: only the wait ends.
			if ( 'draft' !== $fresh->get_status() ) {
				$move( '', '' );

				return;
			}

			$variable = $fresh instanceof \WC_Product_Variable;

			if ( (int) $fresh->get_image_id() < 1 ) {
				return;
			}

			// It has its photo, but may not be published now (no license, paused, held, no price, not chosen):
			// the next run writes it again by the rules that hold then (settled()), with no change at the supplier.
			if (
				! License::is_active()
				|| ! Slots::active( $supplier )
				|| Sync_Hold::active()
				|| ( ! $variable && ! ( (float) $fresh->get_price() > 0 ) )
				|| ! self::chosen( $supplier, $sku, $variable )
			) {
				Import::request_rewrite( $supplier, array( $sku ) );

				return;
			}

			$settings = Settings::get();
			$back     = (string) $link->hidden_status;
			$to       = in_array( $back, array( '', 'trash' ), true ) ? (string) $settings['product_status'] : $back;
			$status   = $fresh->get_stock_status();
			$hide     = ! $variable && 'instock' !== $status && ! ( 'onbackorder' === $status && ! empty( $settings['import_on_request'] ) ) && Settings::LEAVE !== (string) $settings['out_of_stock'];

			if ( $hide ) {
				$move( self::SOLD_OUT, $to );

				return;
			}

			if ( $move( '', '' ) ) {
				$fresh->set_status( $to );
				$fresh->save();
			}
		} finally {
			self::photo_unlock( $supplier, $sku );
		}
	}

	/**
	 * The lock of one waiting product (PHOTO) shared by its writes and the photo queue's reveal(). A
	 * session lock of the database: it goes with the connection when a process dies.
	 */
	private static function photo_lock( string $supplier, string $sku ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', self::photo_lock_name( $supplier, $sku ) ) );
	}

	private static function photo_unlock( string $supplier, string $sku ): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::photo_lock_name( $supplier, $sku ) ) );
	}

	private static function photo_lock_name( string $supplier, string $sku ): string {
		global $wpdb;

		return substr( $wpdb->prefix, 0, 20 ) . 'cbc_ph_' . md5( DB_NAME . '|' . $supplier . '|' . $sku );
	}

	/**
	 * A write of a product that waits for its photo takes the product's lock first (reveal() may be
	 * deciding about it), then reads its link again. False when the lock does not come in time.
	 */
	private function hold_photo( string $sku ): bool {
		if ( ! self::photo_lock( $this->supplier, $sku ) ) {
			return false;
		}

		$this->photo_held = $sku;

		return true;
	}

	/**
	 * The product is still in the supplier's current catalog and in the shop's chosen categories. A family
	 * parent made from variations has no catalog row of its own.
	 */
	private static function chosen( string $supplier, string $sku, bool $variable ): bool {
		$connection = \ConnectByCode\Hub\Connections::find( $supplier );

		if ( null === $connection ) {
			return false;
		}

		$row = \ConnectByCode\Hub\Db::row( 'SELECT active, category_id FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( (int) $connection['id'], $sku ) );

		if ( null === $row ) {
			return $variable;
		}

		$settings   = json_decode( (string) $connection['settings'], true );
		$categories = is_array( $settings['categories'] ?? null ) ? array_map( 'strval', $settings['categories'] ) : array();

		return 1 === (int) $row['active'] && in_array( (string) $row['category_id'], $categories, true );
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
	private function price( \WC_Product $product, ?float $cost, array $path, string $brand, string $sku, ?float $retail = null, ?float $sale = null ): void {
		self::put_price( $product, $this->supplier, $sku, $cost, $retail, $sale, $path, $brand );
	}

	/**
	 * The one place a price is put on a product (2.1.8): the supplier's mapped selling price as it is, or the
	 * purchase price with the margins (unchanged); then the mapped sale price. An unknown price changes
	 * nothing, and an unknown selling price never falls back to the purchase price.
	 *
	 * @param list<string> $path
	 */
	private static function put_price( \WC_Product $product, string $supplier, string $sku, ?float $cost, ?float $retail, ?float $sale, array $path, string $brand ): void {
		$way = Price_Way::of( $supplier );

		if ( ( $way['direct'] && null === $retail ) || ( ! $way['direct'] && null === $cost ) ) {
			$pricing = null; // Nothing known: the product keeps its price.
		} else {
			$pricing = Margins::pricing( $supplier, $path, $brand, $sku );
			$price   = Price_Way::regular( $product, $way, $cost, $retail, $pricing );

			if ( null !== $price ) {
				$product->set_regular_price( $price );
			}
		}

		if ( $way['sale'] && null !== $sale ) {
			$pricing = $pricing ?? Margins::pricing( $supplier, $path, $brand, $sku );

			Price_Way::sale( $product, $sale, $way[ Price_Way::SALE ], (float) $pricing['vat'] );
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
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT c.product_id, c.hash, c.offer_hash, c.offer_at, c.cost, c.retail, c.sale, c.stock, c.in_stock, c.on_request, c.ean, c.owner, c.category_path, c.brand, c.hidden, c.hidden_status, ( SELECT COUNT(*) FROM {$table} o WHERE o.product_id = c.product_id ) AS offers FROM {$table} c WHERE c.supplier = %s AND c.sku = %s", $this->supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		return is_object( $row ) ? $row : null;
	}

	/**
	 * The product this supplier's SKU created when the write stopped before its link row: linked again as
	 * the plugin's own (then written in full). Null for any other product with this SKU.
	 */
	private function adopt( string $sku, string $woo ): ?object {
		global $wpdb;

		$id = '' === $woo ? 0 : (int) wc_get_product_id_by_sku( $woo );

		if ( $id < 1 || $this->supplier . '|' . $sku !== (string) get_post_meta( $id, self::ORIGIN, true ) || 'trash' === get_post_status( $id ) ) {
			return null;
		}

		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE product_id = %d LIMIT 1', $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
			return null;
		}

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

		return $this->link( $sku );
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
		if ( $shown[2] || ( '' !== $shown[0] && self::PHOTO !== $shown[0] && $shown[0] !== $was ) ) {
			$this->hid = true;
		}
	}

	private function save_link( string $sku, bool $exists, array $columns ): void {
		global $wpdb;

		// Photos to fetch are due now for the photo queue; none, nothing is due.
		if ( array_key_exists( 'images', $columns ) ) {
			$columns['images_at'] = null === $columns['images'] ? null : time();
		}

		// The photo queue's order (Media_Queue::rank()): known here when both columns are written, else read again.
		$rank = array_key_exists( 'images', $columns ) || array_key_exists( 'hidden', $columns );

		if ( $rank && array_key_exists( 'images', $columns ) && array_key_exists( 'hidden', $columns ) ) {
			$columns['images_rank'] = Media_Queue::rank( $columns['images'], (string) $columns['hidden'] );
			$rank                   = false;
		}

		if ( $exists ) {
			$wpdb->update(
				Schema::products(),
				$columns,
				array(
					'supplier' => $this->supplier,
					'sku'      => $sku,
				)
			);

			if ( $rank ) {
				Media_Queue::rerank( $this->supplier, $sku );
			}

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

			if ( $rank ) {
				Media_Queue::rerank( $this->supplier, $sku );
			}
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

		$fields   = is_array( $item['fields'] ?? null ) ? $item['fields'] : array();
		$stock    = is_array( $item['stock'] ?? null ) ? $item['stock'] : null;
		$cost     = self::cost( $fields );
		$retail   = self::amount( $fields, Price_Way::SELLING );
		$sale     = self::amount( $fields, Price_Way::SALE );
		$path     = self::path( $item );
		$brand    = Margins::brand( $item['brand'] ?? '' );
		$link     = $this->link( $sku ) ?? $this->adopt( $sku, $sku );
		$stock    = self::known( $stock, $link );
		$at       = self::offer_at( $item );
		$content  = $item;

		$stale    = self::older( $link, $at );

		// A newer price list already stands on the row: the content goes on, its price and stock stay (as put()).
		if ( $stale ) {
			$cost   = null === $link->cost ? null : (float) $link->cost;
			$retail = null === $link->retail ? null : (float) $link->retail;
			$sale   = null === $link->sale ? null : (float) $link->sale;
			$stock  = self::link_stock( $link );
			$at     = (int) $link->offer_at;
		}

		$offer = $stale ? (string) $link->offer_hash : self::hash( self::offer_parts( $cost, $stock, $retail, $sale ) );

		// The data's time (offer_at) is no content: every catalog refresh moves it.
		unset( $content['stock'], $content['ean'], $content['fields']['regular_price'], $content['fields'][ Price_Way::SELLING ], $content['fields'][ Price_Way::SALE ], $content['offer_at'], $content['intake'] );

		$hash = self::hash( $content );

		// The same variation (its parent and attributes are in the hash) was written with its parent: nothing
		// is loaded or saved.
		if ( null !== $link && $link->hash === $hash && $link->offer_hash === $offer ) {
			return self::UNCHANGED;
		}

		// "Poveži cijenu i zalihu" on a linked variation: price and stock only, as for a simple product; its
		// parent, attributes, fields and photos stay the shop's (2.1.4).
		$linked = null === $link ? null : $this->product( $link );

		if ( null !== $linked && self::prices_only( $linked ) ) {
			if ( self::user_trashed( $linked, $link ) ) {
				return self::SKIPPED;
			}

			return $this->variation_offer( $sku, $linked, $link, array( $cost, $retail, $sale ), $stock, $offer, $at, $path, $brand );
		}

		$taxonomy  = $this->variation_taxonomy( $variation );
		$parent_id = $this->ensure_parent( $parent, $attrs, $taxonomy );

		if ( $parent_id < 1 ) {
			return self::SKIPPED;
		}

		$product = $this->product( $link );

		if ( null !== $product && ( self::user_trashed( $product, $link ) || self::is_locked( $product ) ) ) {
			return self::SKIPPED;
		}

		$created = null === $product;

		if ( $created && ! $this->may_create( $sku, $item, self::in_stock( $stock ), true ) ) {
			return self::SKIPPED;
		}

		try {
			if ( $created ) {
				$product = new \WC_Product_Variation();
				$product->set_sku( $sku );
				$product->update_meta_data( self::ORIGIN, $this->supplier . '|' . $sku );
			} elseif ( ! $product instanceof \WC_Product_Variation ) {
				wp_set_object_terms( $product->get_id(), 'variation', 'product_type' );
				wc_delete_product_transients( $product->get_id() );
				$loaded = wc_get_product( $product->get_id() );
				$product = $loaded instanceof \WC_Product_Variation ? $loaded : new \WC_Product_Variation( $product->get_id() );
			}

			$product->set_parent_id( $parent_id );
			$product->set_status( 'publish' );
			Targets::props( $product, $fields );
			$this->price( $product, $cost, $path, $brand, $sku, $retail, $sale );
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

		$unknown = ! self::takes_photos( $item, $created );

		if ( ! $unknown ) {
			$this->parent_image( $parent_id, is_array( $item['images'] ?? null ) ? $item['images'] : array() );
		}

		$columns = array(
			'product_id' => $id,
			'offer_hash' => $offer,
			'cost'       => $cost,
			'retail'     => $retail,
			'sale'       => $sale,
			'stock'      => self::quantity( $stock ),
			'in_stock'   => null === $stock ? null : (int) self::in_stock( $stock ),
			'owner'      => 1,
			'winner'     => 1,
			'synced_at'  => current_time( 'mysql', true ),
			'hash'       => $hash,
		) + ( $unknown ? array() : array( 'images' => Product_Media::queue( $product, $item['images'] ?? null ) ) ) + ( $at > 0 ? array( 'offer_at' => $at ) : array() );

		if ( is_string( $columns['images'] ?? null ) ) {
			Media_Queue::poke();
		}

		$this->save_link( $sku, null !== $link, $columns );

		return $created ? self::CREATED : self::UPDATED;
	}

	/**
	 * Price and stock of a linked variation the shop keeps as its own ("Poveži cijenu i zalihu"): nothing else
	 * of it, its parent or its photos is written.
	 *
	 * @param array{0: ?float, 1: ?float, 2: ?float} $prices Purchase, selling and sale price.
	 * @param list<string> $path
	 */
	private function variation_offer( string $sku, \WC_Product $product, object $link, array $prices, ?array $stock, string $offer, int $at, array $path, string $brand ): string {
		if ( $link->offer_hash === $offer ) {
			return self::UNCHANGED;
		}

		[ $cost, $retail, $sale ] = $prices;

		try {
			$this->price( $product, $cost, $path, $brand, $sku, $retail, $sale );
			$this->stock( $product, $stock );
			$id = (int) $product->save();
		} catch ( \Throwable $e ) {
			return self::FAILED;
		}

		if ( $id < 1 ) {
			return self::FAILED;
		}

		if ( $product->get_parent_id() > 0 ) {
			\WC_Product_Variable::sync( $product->get_parent_id() );
		}

		$this->save_link(
			$sku,
			true,
			array(
				'product_id' => $id,
				'offer_hash' => $offer,
				'cost'       => $cost,
				'retail'     => $retail,
				'sale'       => $sale,
				'stock'      => self::quantity( $stock ),
				'in_stock'   => null === $stock ? null : (int) self::in_stock( $stock ),
				'synced_at'  => current_time( 'mysql', true ),
			) + ( $at > 0 ? array( 'offer_at' => $at ) : array() )
		);

		return self::UPDATED;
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
		$id    = (int) wc_get_product_id_by_sku( $sku );
		$waits = false;

		if ( $id < 1 ) {
			try {
				$parent = new \WC_Product_Variable();
				$parent->set_sku( $sku );
				$parent->update_meta_data( self::ORIGIN, $this->supplier . '|' . $sku );
				$parent->set_name( $sku );
				$parent->set_status( (string) $this->settings['product_status'] );
				$parent->set_manage_stock( false );

				// The family's photo comes from its variations (parent_image()); until then it waits (2.1.7).
				if ( ! empty( $this->settings['skip_no_image'] ) && 'publish' === $parent->get_status() ) {
					$parent->set_status( 'draft' );
					$waits = true;
				}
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
				) + ( ! $waits ? array() : array(
					'hidden'        => self::PHOTO,
					'hidden_status' => 'publish',
				) )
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

	/**
	 * @param string $supplier Whose stock this is; the writer's own supplier when empty (an offer on a shared product names its own).
	 */
	private function stock( \WC_Product $product, ?array $stock, string $supplier = '' ): void {
		$supplier = '' === $supplier ? $this->supplier : $supplier;

		$kind = Feed::stock_kind( $supplier );

		// Stock not mapped (or waiting to be mapped again): a link row's old numbers are never written.
		if ( null === $stock || self::keeps_pieces( $product, $stock, $supplier ) || ( empty( $stock['pieces'] ) && empty( $stock['status'] ) && ! in_array( $kind, array( 'pieces', 'status' ), true ) ) ) {
			return;
		}

		// The quantity destination (2.1.7): real pieces, managed by WooCommerce; unknown pieces change nothing.
		if ( ! empty( $stock['pieces'] ) || ( empty( $stock['status'] ) && 'pieces' === $kind ) ) {
			if ( is_numeric( $stock['quantity'] ?? null ) ) {
				$this->pieces( $product, max( 0, (int) $stock['quantity'] ) );
				$this->backorders( $product, $this->imports_on_request( self::on_request( $stock ) ) );
			}

			return;
		}

		if ( $this->imports_on_request( self::on_request( $stock ) ) ) {
			$status = (string) $this->settings['on_request_status'];

			$product->set_manage_stock( false );
			$product->set_stock_status( in_array( $status, array( 'instock', 'onbackorder' ), true ) ? $status : 'instock' );
			return;
		}

		// The status destination: a status, never pieces made up from it.
		$product->set_manage_stock( false );
		$product->set_stock_status( empty( $stock['in_stock'] ) ? 'outofstock' : 'instock' );
	}

	/**
	 * The supplier's pieces on a product that manages its stock.
	 */
	private function pieces( \WC_Product $product, int $quantity ): void {
		$id      = $product->get_id();
		$applied = $id > 0 ? (string) get_post_meta( $id, self::STOCK_APPLIED, true ) : '';

		// The supplier still states what was put on the product last time: orders, refunds and the
		// shop's own corrections since then stay. A new number is a new snapshot and replaces it.
		if ( $id > 0 && $product->get_manage_stock() && '' !== $applied && (int) $applied === $quantity ) {
			return;
		}

		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );

		if ( $id > 0 ) {
			update_post_meta( $id, self::STOCK_APPLIED, (string) $quantity );
		} else {
			$product->update_meta_data( self::STOCK_APPLIED, (string) $quantity );
		}
	}

	/**
	 * With both stock destinations a product without pieces that the rules give as orderable (and the shop
	 * imports on request) takes orders while WooCommerce keeps managing its quantity. Connect takes back
	 * only the backorders it allowed (BACKORDERS); the shop's own setting stays.
	 */
	private function backorders( \WC_Product $product, bool $allow ): void {
		$id   = $product->get_id();
		$ours = $id > 0 ? '' !== (string) get_post_meta( $id, self::BACKORDERS, true ) : false;

		if ( $allow && 'no' === $product->get_backorders() ) {
			$product->set_backorders( 'notify' );

			if ( $id > 0 ) {
				update_post_meta( $id, self::BACKORDERS, '1' );
			} else {
				$product->update_meta_data( self::BACKORDERS, '1' );
			}

			return;
		}

		if ( ! $allow && $ours ) {
			if ( 'notify' === $product->get_backorders() ) {
				$product->set_backorders( 'no' );
			}

			delete_post_meta( $id, self::BACKORDERS );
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
	 * The fields mapped to "Atribut proizvoda" as the product's own attributes (2.1.8), one per field: each
	 * import replaces only the attributes these fields added before. An attribute the shop set up or the
	 * specification table added under the same name stays; nothing is merged into it.
	 *
	 * @param array<int, mixed> $rows [name, value] per mapped field.
	 */
	private function own_attributes( \WC_Product $product, array $rows ): void {
		$attributes = $product->get_attributes();
		$owned      = $product->get_meta( self::ATTRIBUTE_KEYS, true );

		foreach ( is_array( $owned ) ? $owned : array() as $key ) {
			unset( $attributes[ $key ] );
		}

		$position = 0;

		foreach ( $attributes as $attribute ) {
			$position = max( $position, $attribute->get_position() + 1 );
		}

		$added = array();

		foreach ( $rows as $row ) {
			$name  = is_array( $row ) ? mb_substr( self::spec_text( $row[0] ?? '' ), 0, self::SPEC_NAME_LENGTH ) : '';
			$value = is_array( $row ) ? self::spec_text( $row[1] ?? '' ) : '';
			$key   = sanitize_title( $name );

			if ( '' === $name || '' === $value || '' === $key || isset( $attributes[ $key ] ) ) {
				continue;
			}

			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( 0 );
			$attribute->set_name( $name );
			$attribute->set_options( array( $value ) );
			$attribute->set_position( $position++ );
			$attribute->set_visible( true );
			$attribute->set_variation( false );

			$attributes[ $key ] = $attribute;
			$added[]            = $key;
		}

		$product->set_attributes( $attributes );

		if ( array() === $added ) {
			$product->delete_meta_data( self::ATTRIBUTE_KEYS );
		} else {
			$product->update_meta_data( self::ATTRIBUTE_KEYS, $added );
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

	/** A term of a variation attribute, added when the shop has none of that name. */
	private function term_id( string $name, string $taxonomy ): int {
		return Targets::term( $name, $taxonomy );
	}
}
