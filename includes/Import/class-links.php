<?php
/**
 * cbc_links: which shop product a supplier's sku feeds, with the last cost and stock written.
 * winner, owner and hidden belong to later steps and are left alone here.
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
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost, stock FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $supplier, ...$skus ), ARRAY_A );
		$links = array();

		foreach ( (array) $rows as $row ) {
			$links[ $row['sku'] ] = $row;
		}

		return $links;
	}

	/**
	 * Creates or updates the link of one sku.
	 */
	public static function save( string $supplier, string $sku, int $product_id, string $ean, ?float $cost, ?int $stock ): void {
		global $wpdb;

		$table = Schema::links();

		// NULL cannot go through %f/%d, so those two are added as literals.
		$cost  = null === $cost ? 'NULL' : (string) (float) $cost;
		$stock = null === $stock ? 'NULL' : (string) (int) $stock;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, numbers cast above.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (supplier, sku, product_id, ean, cost, stock, last) VALUES (%s, %s, %d, %s, {$cost}, {$stock}, %s) ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), ean = VALUES(ean), cost = VALUES(cost), stock = VALUES(stock), last = VALUES(last)", $supplier, $sku, $product_id, $ean, current_time( 'mysql', true ) ) );
	}
}
