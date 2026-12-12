<?php
/**
 * Links made before the mapped sku became a product's only identity: a link whose sku is not its
 * product's SKU was joined by the EAN (another supplier's product, or the shop's own one). plan()
 * says what changes, nothing written; apply() takes those links out, so the next offer run handles
 * each such row as new by its sku (Offers::place(): the product with that SKU, else a new one), and
 * decides the products they leave again (Offers). Run again, it finds nothing.
 *
 * A supplier's own link (it created the product) is never taken out: a SKU the shop changed by
 * hand is only reported. Nothing is deleted, merged or renamed in the shop.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Identity {

	/**
	 * @param string[] $only Only these suppliers' links (all when empty).
	 * @return array{detach: array[], kept: array[], products: int, winners: int, alone: int, create: int, join: int, orders: int}
	 *         detach: links taken out (id, supplier, sku, product_id, product_sku, creator, winner, others);
	 *         kept: own links whose product's SKU was changed in the shop; products: products they leave;
	 *         winners: those whose winning offer leaves; alone: those left without any offer (the shop's
	 *         own, untouched); create / join: rows the next run makes a product for / links to the
	 *         product with their SKU; orders: orders with the products they leave.
	 */
	public static function plan( array $only = array() ): array {
		global $wpdb;

		$links = Schema::links();
		$where = $only ? ' AND l.supplier IN (' . implode( ',', array_map( static fn( $s ) => $wpdb->prepare( '%s', $s ), $only ) ) . ')' : '';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		$rows = (array) $wpdb->get_results(
			"SELECT l.id, l.supplier, l.sku, l.product_id, l.owner, l.winner, COALESCE(sk.meta_value, '') AS product_sku, COALESCE(o.meta_value, '') AS creator,
				( SELECT COUNT(*) FROM {$links} x WHERE x.product_id = l.product_id AND x.id <> l.id ) AS others
			FROM {$links} l
			JOIN {$wpdb->posts} p ON p.ID = l.product_id
			LEFT JOIN {$wpdb->postmeta} sk ON sk.post_id = l.product_id AND sk.meta_key = '_sku'
			LEFT JOIN {$wpdb->postmeta} o ON o.post_id = l.product_id AND o.meta_key = '" . Product_Writer::OWNER_META . "'
			WHERE l.product_id > 0 AND ( sk.meta_value IS NULL OR sk.meta_value <> l.sku ){$where}
			ORDER BY l.id",
			ARRAY_A
		);

		$detach = array_values( array_filter( $rows, static fn( $r ) => ! (int) $r['owner'] ) );
		$ids    = array_values( array_unique( array_map( 'intval', array_column( $detach, 'product_id' ) ) ) );
		$create = 0;

		foreach ( $detach as $row ) {
			$create += wc_get_product_id_by_sku( $row['sku'] ) || Links::by_sku( $row['sku'], $row['supplier'] ) ? 0 : 1;
		}

		return array(
			'detach'   => $detach,
			'kept'     => array_values( array_filter( $rows, static fn( $r ) => (int) $r['owner'] ) ),
			'products' => count( $ids ),
			'winners'  => count( array_filter( $detach, static fn( $r ) => (int) $r['winner'] ) ),
			'alone'    => count( array_unique( array_column( array_filter( $detach, static fn( $r ) => ! (int) $r['others'] ), 'product_id' ) ) ),
			'create'   => $create,
			'join'     => count( $detach ) - $create,
			'orders'   => self::orders( $ids ),
		);
	}

	/**
	 * Takes plan()'s links out under the locks of every supplier they touch.
	 *
	 * @param string[] $only Only these suppliers' links (all when empty).
	 * @return array{detached: int, products: int}|null Null when a supplier is busy (a run holds its lock).
	 */
	public static function apply( array $only = array() ): ?array {
		global $wpdb;

		$plan = self::plan( $only );

		if ( ! $plan['detach'] ) {
			return array( 'detached' => 0, 'products' => 0 );
		}

		$ids   = array_values( array_unique( array_map( 'intval', array_column( $plan['detach'], 'product_id' ) ) ) );
		$links = Schema::links();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name ours, ids are integers.
		$who   = array_unique( (array) $wpdb->get_col( "SELECT DISTINCT supplier FROM {$links} WHERE product_id IN (" . implode( ',', $ids ) . ')' ) );
		$locks = array();

		foreach ( $who as $supplier ) {
			$lock = new Lock( (string) $supplier );

			if ( ! $lock->acquire() ) {
				array_map( static fn( $l ) => $l->release(), $locks );

				return null;
			}

			$locks[] = $lock;
		}

		try {
			$by = array();

			foreach ( $plan['detach'] as $row ) {
				$wpdb->delete( $links, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				// The row is new again for the next offer run (and its content then, as for any new product).
				$wpdb->update( Schema::feed(), array( 'offer_applied' => '', 'content_applied' => '' ), array( 'supplier' => $row['supplier'], 'sku' => $row['sku'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$by[ $row['supplier'] ][] = $row['sku'] . ' → ' . $row['product_sku'];
			}

			$writer = new Offer_Writer();
			$offers = new Offers( $writer );

			array_map( array( $offers, 'touch' ), $ids );
			$offers->settle();
			Links::applied( '', $writer->flush()['prices'], array() );

			foreach ( $by as $supplier => $list ) {
				/* translators: 1: number of links, 2: examples (supplier sku → product SKU) */
				Log::info( (string) $supplier, 'identity', sprintf( __( 'Veze prema EAN-u uklonjene (proizvod je samo isti SKU): %1$d. Sljedeći ciklus cijena i zaliha povezuje ih po SKU-u ili stvara proizvod. Npr. %2$s', 'connect-by-code' ), count( $list ), implode( '; ', array_slice( $list, 0, 5 ) ) ), array( 'skus' => $list ) );
			}
		} finally {
			array_map( static fn( $l ) => $l->release(), $locks );
		}

		return array( 'detached' => count( $plan['detach'] ), 'products' => count( $ids ) );
	}

	/** Orders with any of these products (order items, with or without HPOS). */
	private static function orders( array $ids ): int {
		global $wpdb;

		if ( ! $ids ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names ours, ids are integers.
		return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT i.order_id) FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id AND m.meta_key IN ('_product_id', '_variation_id') WHERE m.meta_value IN ('" . implode( "','", array_map( 'intval', $ids ) ) . "')" );
	}
}
