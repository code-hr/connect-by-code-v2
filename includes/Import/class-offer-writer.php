<?php
/**
 * The fast path for price and stock: a batch of products is written with a few SQL statements,
 * without loading or saving WC_Product. Postmeta, the product lookup table, the out-of-stock
 * visibility term and the caches WooCommerce reads are all kept in step.
 *
 * Stock as WooCommerce keeps it (WC_Product::validate_props()): a quantity manages stock, and its
 * status follows from it, the store's "out of stock" threshold (woocommerce_notify_no_stock_amount)
 * and the product's own backorders setting; without a quantity stock is not managed, the product
 * has no quantity and its status is the one given. The shop's settings are never changed.
 *
 * WooCommerce hooks (woocommerce_product_set_stock and the like) do not fire on this path.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Offer_Writer {

	/** Write prices that were changed in the shop since the plugin last wrote them. */
	public bool $force = false;

	/** The plugin's own sale price on a product (Pricing: our price below the recommended regular one); '' when none. */
	public const SALE = '_cbc_sale';

	/** @var array<int, array{price: ?float, stock: ?int, status: ?string, expected: ?float, keep_stock: bool, sale: ?float}> Queued by product id. */
	private array $queue = array();

	/**
	 * @param int        $product_id Shop product.
	 * @param float|null $price      Regular price; null leaves the price alone.
	 * @param int|null    $stock      Quantity, managed; null: none, stock is not managed.
	 * @param string|null $status     Without a quantity: instock, outofstock or onbackorder (status());
	 *                                null leaves the status as it is.
	 * @param float|null  $expected   The price the plugin wrote last; null when it never did.
	 * @param float|null  $sale       The plugin's sale price with the regular price; null: none (a sale
	 *                                the plugin set before is taken off, the shop's own stays).
	 */
	public function add( int $product_id, ?float $price, ?int $stock, ?string $status, ?float $expected = null, ?float $sale = null ): void {
		$this->queue[ $product_id ] = array(
			'price'      => $price,
			'stock'      => $stock,
			'status'     => $status,
			'expected'   => $expected,
			'keep_stock' => false,
			'sale'       => $sale,
		);
	}

	/**
	 * The status of a staged offer without a quantity: its stock_status (Stock), an unknown one out of
	 * stock (never sold unconfirmed); an older spec's availability (in_stock), or null.
	 *
	 * @param mixed       $in_stock Availability: true, false or null.
	 * @param string|null $state    stock_status of the staged row.
	 */
	public static function status( $in_stock, ?string $state ): ?string {
		if ( in_array( $state, array( 'instock', 'outofstock', 'onbackorder' ), true ) ) {
			return $state;
		}

		if ( 'unknown' === $state ) {
			return 'outofstock';
		}

		return null === $in_stock ? null : ( $in_stock ? 'instock' : 'outofstock' );
	}

	/**
	 * Price only; stock stays as it is.
	 */
	public function price( int $product_id, float $price, ?float $expected, ?float $sale = null ): void {
		$this->add( $product_id, $price, null, null, $expected, $sale );

		$this->queue[ $product_id ]['keep_stock'] = true;
	}

	/**
	 * A regular price in the shop that differs from the one the plugin wrote last was set by hand:
	 * it is kept (manual) unless force is on (overwritten). A price already equal is not written.
	 *
	 * Products whose values are all already in the shop are not touched at all.
	 *
	 * @return array{prices: array<int, float>, changed: int[], manual: int[], overwritten: int[], written: int[]}
	 *         prices: what each product's regular price now is, as the plugin decided it;
	 *         written: products that had at least one value written.
	 */
	public function flush(): array {
		global $wpdb;

		\ConnectByCode\Schedule\Lock::check();

		$result = array(
			'prices'      => array(),
			'changed'     => array(),
			'manual'      => array(),
			'overwritten' => array(),
			'written'     => array(),
		);

		if ( ! $this->queue ) {
			return $result;
		}

		// A product the shop locked is never written, whichever path queued it (one query per batch).
		$queued = implode( ',', array_map( 'intval', array_keys( $this->queue ) ) );
		$locked = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'yes' AND post_id IN ({$queued})", Product_Writer::LOCKED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.

		// Nor one a supplier with unconfirmed migration differences links or holds (shared SKU).
		foreach ( array_merge( $locked, \ConnectByCode\Migration\Gate::products( array_keys( $this->queue ) ) ) as $id ) {
			unset( $this->queue[ (int) $id ] );
		}

		if ( ! $this->queue ) {
			return $result;
		}

		$ids     = array_keys( $this->queue );
		$list    = implode( ',', array_map( 'intval', $ids ) );
		$current = $this->current( $list );
		$meta    = array();
		$lookup  = array();
		$out     = array();
		$back    = array();
		$notify  = abs( (float) get_option( 'woocommerce_notify_no_stock_amount', 0 ) );

		foreach ( $this->queue as $id => $offer ) {
			$was    = $current[ $id ] ?? array();
			$status = $offer['status'];

			// A quantity decides the status as WooCommerce does, with the product's backorders.
			if ( null !== $offer['stock'] ) {
				$status = $offer['stock'] > $notify ? 'instock' : ( 'no' !== ( $was['_backorders'] ?? 'no' ) ? 'onbackorder' : 'outofstock' );
			}

			if ( null !== $offer['price'] ) {
				$now = $was['_regular_price'] ?? '';

				if ( null !== $offer['expected'] && '' !== $now && ! self::same( $now, $offer['expected'] ) ) {
					if ( ! $this->force ) {
						$result['manual'][] = $id;
						$offer['price']     = null;
					} else {
						$result['overwritten'][] = $id;
					}
				}
			}

			$set = array();

			// The plugin's sale price: only where the shop has no sale of its own (an adopted product's,
			// a scheduled one); taken off again when the pricing no longer gives one.
			if ( null !== $offer['price'] ) {
				$ours = '' !== ( $was['_sale_price'] ?? '' ) && '' !== ( $was[ self::SALE ] ?? '' ) && self::same( $was['_sale_price'], $was[ self::SALE ] );
				$free = '' === ( $was['_sale_price'] ?? '' ) || $ours;

				if ( $free && null !== $offer['sale'] ) {
					$set['_sale_price'] = wc_format_decimal( $offer['sale'] );
					$set[ self::SALE ]  = $set['_sale_price'];
					$set['_price']      = $set['_sale_price'];
				} elseif ( $ours ) {
					$set['_sale_price'] = '';
					$set[ self::SALE ]  = '';
				}

				$result['prices'][ $id ] = $offer['price'];

				if ( '' !== ( $was['_regular_price'] ?? '' ) && self::same( $was['_regular_price'], $offer['price'] ) ) {
					$offer['price'] = null;
				} else {
					$result['changed'][] = $id;
				}
			}

			if ( null !== $offer['price'] ) {
				$price                  = wc_format_decimal( $offer['price'] );
				$set['_regular_price'] = $price;

				// A running sale (the shop's, or the plugin's) keeps its sale price as the price.
				if ( ! isset( $set['_price'] ) && ( isset( $set['_sale_price'] ) || ! self::on_sale( $was ) ) ) {
					$set['_price'] = $price;
				}
			} elseif ( isset( $set['_sale_price'] ) && '' === $set['_sale_price'] ) {
				$set['_price'] = wc_format_decimal( $was['_regular_price'] ?? '' );
			}

			if ( ! $offer['keep_stock'] ) {
				$set['_manage_stock'] = null === $offer['stock'] ? 'no' : 'yes';
				$managed              = 'yes' === ( $was['_manage_stock'] ?? '' );

				if ( null !== $offer['stock'] && ( ! $managed || ! isset( $was['_stock'] ) || '' === $was['_stock'] || (float) $was['_stock'] !== (float) $offer['stock'] ) ) {
					$set['_stock']                     = (string) $offer['stock'];
					$lookup['stock_quantity'][ $id ] = (string) $offer['stock'];
				}

				// Not managed: no quantity, none in the lookup table (as WooCommerce saves it).
				if ( null === $offer['stock'] && ( $managed || '' !== ( $was['_stock'] ?? '' ) ) ) {
					$set['_stock']                     = '';
					$lookup['stock_quantity'][ $id ] = null;
				}

				if ( null !== $status && ( $was['_stock_status'] ?? '' ) !== $status ) {
					$set['_stock_status']           = $status;
					$lookup['stock_status'][ $id ] = $status;

					if ( 'outofstock' === $status ) {
						$out[] = $id;
					} else {
						$back[] = $id;
					}
				}
			}

			// Values already in the shop are not written again.
			$set = array_filter( $set, static fn( $value, $key ) => ! array_key_exists( $key, $was ) || ( in_array( $key, array( '_price', '_sale_price', self::SALE ), true ) && '' !== $value && '' !== $was[ $key ] ? ! self::same( $was[ $key ], $value ) : $was[ $key ] !== $value ), ARRAY_FILTER_USE_BOTH );

			// The lookup table follows the price and the sale that change.
			if ( isset( $set['_price'] ) ) {
				$lookup['min_price'][ $id ] = $set['_price'];
				$lookup['max_price'][ $id ] = $set['_price'];
			}

			if ( isset( $set['_sale_price'] ) ) {
				$lookup['onsale'][ $id ] = '' === $set['_sale_price'] ? '0' : '1';
			}

			foreach ( $set as $key => $value ) {
				$meta[ $key ][ $id ] = $value;
			}

			if ( $set ) {
				$result['written'][] = $id;
			}
		}

		foreach ( array_filter( $meta ) as $key => $values ) {
			$this->write_meta( $key, $values, $current );
		}

		foreach ( $lookup as $column => $values ) {
			$this->write_lookup( $column, $values );
		}

		$this->visibility( $out, $back );

		foreach ( $result['written'] as $id ) {
			clean_post_cache( $id );
			wc_delete_product_transients( $id );
		}

		if ( $result['written'] ) {
			\WC_Cache_Helper::get_transient_version( 'product', true );
		}

		$this->queue = array();

		return $result;
	}

	private static function same( $a, $b ): bool {
		return abs( (float) $a - (float) $b ) < 0.005;
	}

	/**
	 * Present meta of the batch: which keys exist, and the values the sale check needs.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function current( string $list ): array {
		global $wpdb;

		$keys = "'_regular_price','_price','_sale_price','_sale_price_dates_from','_sale_price_dates_to','_stock','_stock_status','_manage_stock','_backorders','" . self::SALE . "'";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ids are integers.
		$rows    = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$list}) AND meta_key IN ({$keys})", ARRAY_A );
		$current = array();

		foreach ( (array) $rows as $row ) {
			$current[ (int) $row['post_id'] ][ $row['meta_key'] ] = (string) $row['meta_value'];
		}

		return $current;
	}

	private static function on_sale( array $meta ): bool {
		if ( '' === ( $meta['_sale_price'] ?? '' ) ) {
			return false;
		}

		$now  = time();
		$from = (int) ( $meta['_sale_price_dates_from'] ?? 0 );
		$to   = (int) ( $meta['_sale_price_dates_to'] ?? 0 );

		return ( ! $from || $from <= $now ) && ( ! $to || $to >= $now );
	}

	/**
	 * One UPDATE … CASE for the products that have the key, one INSERT for those that do not.
	 *
	 * @param string                $key     Meta key.
	 * @param array<int, string>    $values  New values by product id.
	 * @param array<int, array>     $current Present meta.
	 */
	private function write_meta( string $key, array $values, array $current ): void {
		global $wpdb;

		$update = array();
		$insert = array();

		foreach ( $values as $id => $value ) {
			if ( array_key_exists( $key, $current[ $id ] ?? array() ) ) {
				$update[] = $wpdb->prepare( 'WHEN %d THEN %s', $id, $value );
			} else {
				$insert[] = $wpdb->prepare( '(%d, %s, %s)', $id, $key, $value );
			}
		}

		if ( $update ) {
			$ids = implode( ',', array_map( 'intval', array_keys( array_filter( $values, static fn( $v, $id ) => array_key_exists( $key, $current[ $id ] ?? array() ), ARRAY_FILTER_USE_BOTH ) ) ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- parts prepared above.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = CASE post_id " . implode( ' ', $update ) . " END WHERE meta_key = %s AND post_id IN ({$ids})", $key ) );
		}

		if ( $insert ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- parts prepared above.
			$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $insert ) );
		}
	}

	/**
	 * @param string             $column Lookup table column.
	 * @param array<int, ?string> $values New values by product id; null is NULL.
	 */
	private function write_lookup( string $column, array $values ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_product_meta_lookup';
		$cases = array();

		foreach ( $values as $id => $value ) {
			$cases[] = null === $value ? $wpdb->prepare( 'WHEN %d THEN NULL', $id ) : $wpdb->prepare( 'WHEN %d THEN %s', $id, $value );
		}

		$ids = implode( ',', array_map( 'intval', array_keys( $values ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- column is one of ours, parts prepared above.
		$wpdb->query( "UPDATE {$table} SET `{$column}` = CASE product_id " . implode( ' ', $cases ) . " END WHERE product_id IN ({$ids})" );
	}

	/**
	 * The product_visibility term "outofstock" hides sold-out products from catalog queries.
	 *
	 * @param int[] $out  Products that went out of stock.
	 * @param int[] $back Products back in stock.
	 */
	private function visibility( array $out, array $back ): void {
		global $wpdb;

		if ( ! $out && ! $back ) {
			return;
		}

		$term = get_term_by( 'name', 'outofstock', 'product_visibility' );

		if ( ! $term ) {
			return;
		}

		$tt = (int) $term->term_taxonomy_id;

		if ( $out ) {
			$rows = implode( ',', array_map( static fn( $id ) => '(' . (int) $id . ',' . $tt . ')', $out ) );
			$wpdb->query( "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id) VALUES {$rows}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
		}

		if ( $back ) {
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = {$tt} AND object_id IN (" . implode( ',', array_map( 'intval', $back ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
		}

		foreach ( array_merge( $out, $back ) as $id ) {
			wp_cache_delete( $id, 'product_visibility_relationships' );
		}

		wp_update_term_count_now( array( $tt ), 'product_visibility' );
	}
}
