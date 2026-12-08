<?php
/**
 * cbc_links: which shop product a supplier's sku feeds, with the offer it last applied (cost,
 * stock, in_stock), the key it matches other suppliers on, owner (this supplier created the
 * product, so its content comes from here) and winner (its offer is the one in the shop). Several
 * suppliers' links may point at one product; price is the last price written to that product.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;

defined( 'ABSPATH' ) || exit;

class Links {

	/** Post statuses of a product that still takes part. */
	public const LIVE = "'publish','private','draft','pending','future'";

	/**
	 * @param string   $supplier Profile id.
	 * @param string[] $skus     Skus of a batch.
	 * @return array<string, array> Link rows by sku.
	 */
	public static function for_skus( string $supplier, array $skus ): array {
		global $wpdb;

		if ( ! $skus ) {
			return array();
		}

		$table   = Schema::links();
		$holders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders are ours.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost, stock, price, term_id, owner, match_key FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $supplier, ...$skus ), ARRAY_A );
		$links = array();

		foreach ( (array) $rows as $row ) {
			$links[ $row['sku'] ] = $row;
		}

		return $links;
	}

	/**
	 * The key a row matches other suppliers on: its GTIN, or 'sku:' and the sku when the profile
	 * says the sku is the manufacturer's code. '' matches nothing.
	 *
	 * @param string $mode Profile match_key: ean or sku.
	 */
	public static function key( string $mode, string $sku, string $ean ): string {
		if ( 'sku' === $mode ) {
			$sku = strtoupper( trim( $sku ) );

			return '' === $sku ? '' : mb_substr( 'sku:' . $sku, 0, 191 );
		}

		return Normalizer::gtin( $ean );
	}

	/**
	 * A live product another supplier's link with this key points at, or 0.
	 */
	public static function by_key( string $key, string $supplier ): int {
		global $wpdb;

		$table = Schema::links();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and statuses are ours.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT l.product_id FROM {$table} l JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status IN (" . self::LIVE . ") WHERE l.match_key = %s AND l.supplier <> %s ORDER BY l.owner DESC, l.id LIMIT 1", $key, $supplier ) );
	}

	/**
	 * Another sku of the same supplier that already holds this key, or ''.
	 */
	public static function holder( string $supplier, string $key, string $sku ): string {
		global $wpdb;

		$table = Schema::links();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT sku FROM {$table} WHERE supplier = %s AND match_key = %s AND sku <> %s LIMIT 1", $supplier, $key, $sku ) );
	}

	/**
	 * Creates or updates the link of one sku. owner is only ever set, never cleared; a new link is
	 * its product's winner only when it created the product (otherwise Offers decides).
	 *
	 * @param array      $data Staged row: ean, stock, in_stock.
	 * @param float|null $cost Null when the row offers nothing (left the feed).
	 */
	public static function save( string $supplier, string $sku, int $product_id, array $data, ?float $cost, bool $owner = false, string $key = '' ): void {
		global $wpdb;

		$table = Schema::links();

		// NULL cannot go through %f/%d, so these are added as literals.
		$cost  = null === $cost ? 'NULL' : (string) (float) $cost;
		$stock = isset( $data['stock'] ) ? (string) (int) $data['stock'] : 'NULL';
		$in    = isset( $data['in_stock'] ) ? (string) (int) (bool) $data['in_stock'] : 'NULL';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, numbers cast above.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (supplier, sku, product_id, ean, match_key, cost, stock, in_stock, owner, winner, last) VALUES (%s, %s, %d, %s, %s, {$cost}, {$stock}, {$in}, %d, %d, %s) ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), ean = VALUES(ean), match_key = VALUES(match_key), cost = VALUES(cost), stock = VALUES(stock), in_stock = VALUES(in_stock), owner = GREATEST(owner, VALUES(owner)), last = VALUES(last)", $supplier, $sku, $product_id, (string) ( $data['ean'] ?? '' ), $key, (int) $owner, (int) $owner, current_time( 'mysql', true ) ) );
	}

	/**
	 * Every link of these products with its staged row (for the margin), in the order they were made.
	 *
	 * @param int[] $ids Products.
	 * @return array<int, array[]> Links by product id.
	 */
	public static function for_products( array $ids ): array {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}

		$links  = Schema::links();
		$feed   = Schema::feed();
		$list   = implode( ',', array_map( 'intval', $ids ) );
		$result = array();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names ours, ids are integers.
		foreach ( (array) $wpdb->get_results( "SELECT l.id, l.supplier, l.sku, l.product_id, l.cost, l.stock, l.in_stock, l.price, l.owner, l.winner, f.data FROM {$links} l LEFT JOIN {$feed} f ON f.supplier = l.supplier AND f.sku = l.sku WHERE l.product_id IN ({$list}) ORDER BY l.id", ARRAY_A ) as $row ) {
			$result[ (int) $row['product_id'] ][] = $row;
		}

		return $result;
	}

	/**
	 * @return array<string, int> Linked shop products by supplier.
	 */
	public static function counts(): array {
		global $wpdb;

		$table = Schema::links();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$rows = (array) $wpdb->get_results( "SELECT supplier, COUNT(DISTINCT product_id) AS n FROM {$table} WHERE product_id > 0 GROUP BY supplier", ARRAY_A );

		return array_map( 'intval', array_column( $rows, 'n', 'supplier' ) );
	}

	/**
	 * Takes up to $limit links of a removed supplier out of cbc_links.
	 *
	 * @return int[] Their products (0 for a link without one).
	 */
	public static function take( string $supplier, int $limit ): array {
		global $wpdb;

		$table = Schema::links();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, product_id FROM {$table} WHERE supplier = %s ORDER BY id LIMIT %d", $supplier, $limit ), ARRAY_A );

		if ( $rows ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, ids are integers.
			$wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ')' );
		}

		return array_map( 'intval', array_column( $rows, 'product_id' ) );
	}

	/**
	 * Products this supplier shares with others; only those it wins when $won.
	 *
	 * @return int[]
	 */
	public static function shared( string $supplier, bool $won ): array {
		global $wpdb;

		$table = Schema::links();
		$won   = $won ? ' AND l.winner = 1' : '';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and condition are ours.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT l.product_id FROM {$table} l JOIN {$table} o ON o.product_id = l.product_id AND o.id <> l.id WHERE l.supplier = %s AND l.product_id > 0{$won}", $supplier ) ) );
	}

	/**
	 * @param array<int, int> $winners Winning link id by product id (0: none).
	 */
	public static function winners( array $winners ): void {
		global $wpdb;

		if ( ! $winners ) {
			return;
		}

		$table = Schema::links();
		$ids   = implode( ',', array_map( 'intval', array_keys( $winners ) ) );
		$won   = implode( ',', array_map( 'intval', array_filter( $winners ) ) );
		$won   = '' === $won ? '0' : "id IN ({$won})";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, integers.
		$wpdb->query( "UPDATE {$table} SET winner = IF({$won}, 1, 0) WHERE product_id IN ({$ids})" );
	}

	/**
	 * Remembers what the plugin wrote: the price on every link of the product (so a new winner knows
	 * the price in the shop is the plugin's), the category on the supplier's own link.
	 *
	 * @param string             $supplier Profile id.
	 * @param array<int, float>  $prices   Regular price by product id.
	 * @param array<int, int>    $terms    Assigned category (0: none) by product id.
	 */
	public static function applied( string $supplier, array $prices, array $terms ): void {
		global $wpdb;

		$table = Schema::links();

		foreach ( array( 'price' => $prices, 'term_id' => $terms ) as $column => $values ) {
			if ( ! $values ) {
				continue;
			}

			$cases = array();

			foreach ( $values as $id => $value ) {
				$cases[] = 'price' === $column ? $wpdb->prepare( 'WHEN %d THEN %f', $id, $value ) : $wpdb->prepare( 'WHEN %d THEN %d', $id, $value );
			}

			$ids   = implode( ',', array_map( 'intval', array_keys( $values ) ) );
			$where = 'price' === $column ? '' : $wpdb->prepare( ' AND supplier = %s', $supplier );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table and column ours, parts prepared above.
			$wpdb->query( "UPDATE {$table} SET {$column} = CASE product_id " . implode( ' ', $cases ) . " END WHERE product_id IN ({$ids}){$where}" );
		}
	}
}
