<?php
/**
 * cbc_links: which shop product a supplier's sku feeds, with the last cost, stock, price and
 * category written, and owner (this supplier created the product). winner and hidden belong to
 * later steps and are left alone here.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;

defined( 'ABSPATH' ) || exit;

class Links {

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
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost, stock, price, term_id, owner FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $supplier, ...$skus ), ARRAY_A );
		$links = array();

		foreach ( (array) $rows as $row ) {
			$links[ $row['sku'] ] = $row;
		}

		return $links;
	}

	/**
	 * Creates or updates the link of one sku. owner is only ever set, never cleared.
	 */
	public static function save( string $supplier, string $sku, int $product_id, string $ean, ?float $cost, ?int $stock, bool $owner = false ): void {
		global $wpdb;

		$table = Schema::links();

		// NULL cannot go through %f/%d, so those two are added as literals.
		$cost  = null === $cost ? 'NULL' : (string) (float) $cost;
		$stock = null === $stock ? 'NULL' : (string) (int) $stock;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, numbers cast above.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (supplier, sku, product_id, ean, cost, stock, owner, last) VALUES (%s, %s, %d, %s, {$cost}, {$stock}, %d, %s) ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), ean = VALUES(ean), cost = VALUES(cost), stock = VALUES(stock), owner = GREATEST(owner, VALUES(owner)), last = VALUES(last)", $supplier, $sku, $product_id, $ean, (int) $owner, current_time( 'mysql', true ) ) );
	}

	/**
	 * Remembers what the plugin wrote to a batch of products.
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

			$ids = implode( ',', array_map( 'intval', array_keys( $values ) ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table and column ours, parts prepared above.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = CASE product_id " . implode( ' ', $cases ) . " END WHERE supplier = %s AND product_id IN ({$ids})", $supplier ) );
		}
	}
}
