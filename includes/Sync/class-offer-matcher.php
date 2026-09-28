<?php
/**
 * Pick one Woo product when several suppliers carry the same EAN.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

class Offer_Matcher {

	public const META_EAN        = '_cbc_ean';
	public const META_OFFERS     = '_cbc_offers';
	public const META_WINNER      = '_cbc_winner_id';
	public const META_WINNER_NAME = '_cbc_winner_name';
	public const META_SKIP_SYNC   = '_cbc_skip_sync';
	public const META_SUPPLIER    = '_cbc_supplier_id';
	public const META_SOURCE_SKU = '_cbc_source_sku';
	public const META_COST       = '_cbc_cost';
	public const META_ACTION     = '_cbc_last_action';
	public const META_FP_CATALOG = '_cbc_fp_catalog';
	public const META_FP_PRICE   = '_cbc_fp_price';

	private const RETIRED_OPTION = 'cbc_retired_supplier_ids';

	public static function offer_meta_key( int $supplier_id ): string {
		return '_cbc_offer_' . max( 0, $supplier_id );
	}

	public static function catalog_meta_key( int $supplier_id ): string {
		return '_cbc_catalog_' . max( 0, $supplier_id );
	}

	public static function normalize_ean( string $raw ): string {
		$digits = preg_replace( '/\D+/', '', $raw ) ?? '';

		if ( ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) ) {
			return '';
		}

		return $digits;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function offers( \WC_Product $product ): array {
		$raw = $product->get_meta( self::META_OFFERS, true );

		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();

		foreach ( $raw as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$id = (int) ( $offer['supplier_id'] ?? 0 );

			if ( $id < 1 ) {
				continue;
			}

			$status = sanitize_key( (string) ( $offer['product_status'] ?? 'draft' ) );

			$out[ $id ] = array(
				'supplier_id'    => $id,
				'source_sku'     => (string) ( $offer['source_sku'] ?? '' ),
				'source_cat'     => (string) ( $offer['source_cat'] ?? '' ),
				'cost'           => (float) ( $offer['cost'] ?? 0 ),
				'sell'           => (float) ( $offer['sell'] ?? 0 ),
				'stock_qty'      => (int) ( $offer['stock_qty'] ?? 0 ),
				'stock_status'   => sanitize_key( (string) ( $offer['stock_status'] ?? 'outofstock' ) ),
				'manage'         => ! empty( $offer['manage'] ),
				'product_status' => in_array( $status, array( 'publish', 'draft' ), true ) ? $status : 'draft',
				'updated'        => (string) ( $offer['updated'] ?? '' ),
			);
		}

		return array_values( $out );
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 */
	public static function winner_id( array $offers ): int {
		if ( array() === $offers ) {
			return 0;
		}

		$plugin   = Plugin_Settings::get();
		$strategy = Plugin_Settings::sanitize_match_strategy( (string) ( $plugin['match_strategy'] ?? 'cheapest_in_stock' ) );
		$pool     = $offers;

		if ( 'cheapest_in_stock' === $strategy || 'expensive_in_stock' === $strategy ) {
			$in_stock = array();

			foreach ( $offers as $offer ) {
				if ( self::offer_in_stock( $offer ) ) {
					$in_stock[] = $offer;
				}
			}

			if ( array() !== $in_stock ) {
				$pool = $in_stock;
			}
		}

		$best    = null;
		$best_id = 0;

		foreach ( $pool as $offer ) {
			$id    = (int) $offer['supplier_id'];
			$score = self::score( $offer, $strategy );

			if ( null === $best || $score < $best || ( $score === $best && $id < $best_id ) ) {
				$best    = $score;
				$best_id = $id;
			}
		}

		return $best_id;
	}

	/**
	 * @param array<string, mixed> $offer
	 */
	public static function offer_in_stock( array $offer ): bool {
		$qty    = (int) ( $offer['stock_qty'] ?? 0 );
		$status = (string) ( $offer['stock_status'] ?? '' );

		return $qty > 0 || 'instock' === $status;
	}

	/**
	 * Lower is better. Price strategies use supplier cost, not Woo sell after margin.
	 *
	 * @param array<string, mixed> $offer
	 */
	private static function score( array $offer, string $strategy ): float {
		$cost = (float) ( $offer['cost'] ?? 0 );
		$qty  = (int) ( $offer['stock_qty'] ?? 0 );

		if ( $qty < 1 && 'instock' === (string) ( $offer['stock_status'] ?? '' ) ) {
			$qty = 1;
		}

		if ( 'expensive_in_stock' === $strategy ) {
			return $cost > 0 ? ( 0 - $cost ) : PHP_FLOAT_MAX;
		}

		if ( 'most_stock' === $strategy ) {
			return 0 - $qty;
		}

		return $cost > 0 ? $cost : PHP_FLOAT_MAX;
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 * @return array<string, mixed>|null
	 */
	public static function offer_for( array $offers, int $supplier_id ): ?array {
		foreach ( $offers as $offer ) {
			if ( (int) ( $offer['supplier_id'] ?? 0 ) === $supplier_id ) {
				return $offer;
			}
		}

		return null;
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 * @param array<string, mixed>             $incoming
	 * @return array<int, array<string, mixed>>
	 */
	public static function upsert( array $offers, array $incoming ): array {
		$id  = (int) ( $incoming['supplier_id'] ?? 0 );
		$out = array();

		foreach ( $offers as $offer ) {
			if ( (int) ( $offer['supplier_id'] ?? 0 ) !== $id ) {
				$out[] = $offer;
			}
		}

		if ( $id > 0 ) {
			$out[] = $incoming;
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 * @return array<int, array<string, mixed>>
	 */
	public static function remove( array $offers, int $supplier_id ): array {
		$out = array();

		foreach ( $offers as $offer ) {
			if ( (int) ( $offer['supplier_id'] ?? 0 ) !== $supplier_id ) {
				$out[] = $offer;
			}
		}

		return $out;
	}

	public static function find_id_by_ean( string $ean ): int {
		$ean = self::normalize_ean( $ean );

		if ( '' === $ean ) {
			return 0;
		}

		$id = self::find_product_id(
			array(
				'meta_key'   => self::META_EAN,
				'meta_value' => $ean,
			)
		);

		if ( $id > 0 ) {
			return $id;
		}

		$id = self::find_product_id(
			array(
				'meta_key'   => '_global_unique_id',
				'meta_value' => $ean,
			)
		);

		if ( $id > 0 ) {
			return $id;
		}

		if ( function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			return (int) wc_get_product_id_by_global_unique_id( $ean );
		}

		return 0;
	}

	public static function supplier_name( int $id ): string {
		if ( $id < 1 ) {
			return '';
		}

		$names = self::supplier_names();

		return $names[ $id ] ?? '';
	}

	/**
	 * Remember a deleted supplier id so a later row of the same slug can claim its products.
	 */
	public static function retire( string $slug, int $supplier_id ): void {
		$slug = sanitize_key( $slug );

		if ( '' === $slug || $supplier_id < 1 ) {
			return;
		}

		$all   = self::retired_map();
		$ids   = is_array( $all[ $slug ] ?? null ) ? $all[ $slug ] : array();
		$ids[] = $supplier_id;
		$all[ $slug ] = array_values( array_unique( array_map( 'intval', $ids ) ) );

		update_option( self::RETIRED_OPTION, $all, false );
	}

	/**
	 * Move offers from earlier rows of this slug onto the supplier that exists now.
	 */
	public static function adopt( string $slug, int $supplier_id ): void {
		self::reclaim( $slug, $supplier_id );
	}

	/**
	 * Fold deleted rows of the same supplier into the live one.
	 * A later catalog sync can then apply specs and the unchecked-category rule.
	 */
	public static function reclaim( string $slug, int $supplier_id ): void {
		$slug = sanitize_key( $slug );

		if ( '' === $slug || $supplier_id < 1 ) {
			return;
		}

		$live = self::live_supplier_names();
		$name = trim( (string) ( $live[ $supplier_id ] ?? '' ) );

		$ids  = array();
		$all  = self::retired_map();
		$olds = is_array( $all[ $slug ] ?? null ) ? $all[ $slug ] : array();

		foreach ( $olds as $old_id ) {
			$old_id = (int) $old_id;

			if ( $old_id > 0 && $old_id !== $supplier_id ) {
				$ids[ $old_id ] = true;
			}
		}

		foreach ( self::offer_supplier_ids() as $old_id ) {
			if ( isset( $live[ $old_id ] ) || isset( $ids[ $old_id ] ) || $old_id === $supplier_id ) {
				continue;
			}

			if ( '' !== $name && self::ghost_name( $old_id ) === $name ) {
				$ids[ $old_id ] = true;
			}
		}

		foreach ( array_keys( $ids ) as $old_id ) {
			self::rewire_offers( (int) $old_id, $supplier_id );
		}

		if ( isset( $all[ $slug ] ) ) {
			unset( $all[ $slug ] );
			update_option( self::RETIRED_OPTION, $all, false );
		}
	}

	/**
	 * @return array<string, array<int, int>>
	 */
	private static function retired_map(): array {
		$stored = get_option( self::RETIRED_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @return array<int, string>
	 */
	private static function live_supplier_names(): array {
		global $wpdb;

		$rows = $wpdb->get_results( 'SELECT id, name FROM ' . $wpdb->prefix . 'cbc_suppliers', ARRAY_A );
		$out  = array();

		if ( ! is_array( $rows ) ) {
			return $out;
		}

		foreach ( $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id > 0 ) {
				$out[ $id ] = trim( (string) ( $row['name'] ?? '' ) );
			}
		}

		return $out;
	}

	/**
	 * Supplier ids that still have an offer on a product.
	 *
	 * @return array<int, int>
	 */
	private static function offer_supplier_ids(): array {
		global $wpdb;

		$like = $wpdb->esc_like( '_cbc_offer_' ) . '%';
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$like
			)
		);

		if ( ! is_array( $keys ) ) {
			return array();
		}

		$ids = array();

		foreach ( $keys as $key ) {
			if ( preg_match( '/^_cbc_offer_(\d+)$/', (string) $key, $match ) ) {
				$ids[] = (int) $match[1];
			}
		}

		return $ids;
	}

	/**
	 * Name of the supplier this deleted id belonged to, from the products that still carry it.
	 */
	private static function ghost_name( int $supplier_id ): string {
		$from_winner = self::majority_name( self::META_WINNER, (string) $supplier_id );

		if ( '' !== $from_winner ) {
			return $from_winner;
		}

		return self::majority_name( self::offer_meta_key( $supplier_id ), '' );
	}

	/**
	 * Most common winner name on posts that have $meta_key = $meta_value.
	 * An empty $meta_value matches any value of that key.
	 */
	private static function majority_name( string $meta_key, string $meta_value ): string {
		global $wpdb;

		if ( '' === $meta_value ) {
			$sql = $wpdb->prepare(
				"SELECT n.meta_value AS name, COUNT(*) AS total
				FROM {$wpdb->postmeta} o
				INNER JOIN {$wpdb->postmeta} n ON n.post_id = o.post_id AND n.meta_key = %s
				WHERE o.meta_key = %s AND n.meta_value <> ''
				GROUP BY n.meta_value
				ORDER BY total DESC
				LIMIT 2",
				self::META_WINNER_NAME,
				$meta_key
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT n.meta_value AS name, COUNT(*) AS total
				FROM {$wpdb->postmeta} o
				INNER JOIN {$wpdb->postmeta} n ON n.post_id = o.post_id AND n.meta_key = %s
				WHERE o.meta_key = %s AND o.meta_value = %s AND n.meta_value <> ''
				GROUP BY n.meta_value
				ORDER BY total DESC
				LIMIT 2",
				self::META_WINNER_NAME,
				$meta_key,
				$meta_value
			);
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) || array() === $rows ) {
			return '';
		}

		$first = (int) ( $rows[0]['total'] ?? 0 );
		$second = isset( $rows[1] ) ? (int) ( $rows[1]['total'] ?? 0 ) : 0;

		if ( $first < 1 || $first === $second ) {
			return '';
		}

		return trim( (string) ( $rows[0]['name'] ?? '' ) );
	}

	private static function rewire_offers( int $old_id, int $new_id ): void {
		global $wpdb;

		$last_id = 0;
		$key     = self::offer_meta_key( $old_id );

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.meta_key = %s
					AND p.post_type IN ('product', 'product_variation')
					AND p.ID > %d
					ORDER BY p.ID ASC
					LIMIT 100",
					$key,
					$last_id
				)
			);

			if ( ! is_array( $ids ) || array() === $ids ) {
				break;
			}

			foreach ( $ids as $post_id ) {
				$post_id = (int) $post_id;
				$last_id = max( $last_id, $post_id );
				$product = wc_get_product( $post_id );

				if ( $product instanceof \WC_Product ) {
					self::rewire_product( $product, $old_id, $new_id );
				}
			}
		} while ( 100 === count( $ids ) );
	}

	private static function rewire_product( \WC_Product $product, int $old_id, int $new_id ): void {
		$offers  = self::offers( $product );
		$has_new = null !== self::offer_for( $offers, $new_id );
		$out     = array();

		foreach ( $offers as $offer ) {
			$id = (int) ( $offer['supplier_id'] ?? 0 );

			if ( $id === $old_id ) {
				if ( $has_new ) {
					continue;
				}

				$offer['supplier_id'] = $new_id;
				$has_new              = true;
			}

			$out[] = $offer;
		}

		$product->update_meta_data( self::META_OFFERS, $out );
		self::move_supplier_meta( $product, self::offer_meta_key( $old_id ), self::offer_meta_key( $new_id ) );
		self::move_supplier_meta( $product, self::catalog_meta_key( $old_id ), self::catalog_meta_key( $new_id ) );

		if ( (int) $product->get_meta( self::META_WINNER, true ) === $old_id ) {
			$product->update_meta_data( self::META_WINNER, $new_id );
		}

		if ( (int) $product->get_meta( self::META_SUPPLIER, true ) === $old_id ) {
			$product->update_meta_data( self::META_SUPPLIER, $new_id );
		}

		$product->save();
	}

	private static function move_supplier_meta( \WC_Product $product, string $old_key, string $new_key ): void {
		$current = $product->get_meta( $old_key, true );
		$kept    = $product->get_meta( $new_key, true );
		$empty   = '' === $kept || array() === $kept || null === $kept || false === $kept;

		if ( $empty && '' !== $current && array() !== $current && null !== $current && false !== $current ) {
			$product->update_meta_data( $new_key, $current );
		}

		$product->delete_meta_data( $old_key );
	}

	/**
	 * Keep the supplier label on products after the supplier row is removed.
	 */
	public static function remember_name( int $supplier_id, string $name ): void {
		global $wpdb;

		$name = trim( $name );

		if ( $supplier_id < 1 || '' === $name ) {
			return;
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
				self::META_WINNER,
				(string) $supplier_id
			)
		);

		if ( ! is_array( $ids ) ) {
			return;
		}

		foreach ( $ids as $post_id ) {
			update_post_meta( (int) $post_id, self::META_WINNER_NAME, $name );
		}
	}

	/**
	 * @return array<int, string>
	 */
	private static function supplier_names(): array {
		static $names = null;

		if ( is_array( $names ) ) {
			return $names;
		}

		global $wpdb;

		$names = array();
		$rows  = $wpdb->get_results( 'SELECT id, name FROM ' . $wpdb->prefix . 'cbc_suppliers', ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return $names;
		}

		foreach ( $rows as $row ) {
			$names[ (int) ( $row['id'] ?? 0 ) ] = (string) ( $row['name'] ?? '' );
		}

		return $names;
	}

	public static function find_id_by_source( int $supplier_id, string $source_sku ): int {
		if ( $supplier_id < 1 || '' === $source_sku ) {
			return 0;
		}

		return self::find_product_id(
			array(
				'meta_key'   => self::offer_meta_key( $supplier_id ),
				'meta_value' => $source_sku,
			)
		);
	}

	/**
	 * Includes draft and trash so one EAN never becomes two Woo products.
	 *
	 * @param array<string, mixed> $args
	 */
	private static function find_product_id( array $args ): int {
		$ids = get_posts(
			array_merge(
				array(
					'post_type'              => 'product',
					'post_status'            => array( 'publish', 'pending', 'draft', 'private', 'future', 'trash' ),
					'fields'                 => 'ids',
					'posts_per_page'         => 1,
					'suppress_filters'       => true,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				),
				$args
			)
		);

		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}
}
