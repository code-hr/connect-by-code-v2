<?php
/**
 * What the merchant sees of a supplier's work, for the V1 status badge and progress card: only the import
 * of its products into the shop (the whole import or prices and stock), with the real count, percentage
 * and the import's own estimate. Catalog downloads, item details, photos, waits for the supplier's
 * interval and other background jobs are technical steps: they stay in the log, and a problem they cause
 * shows as a problem (Alerts). Whether any of them still runs only keeps the badge from saying "done".
 *
 * Read from what the jobs already write (catalogs, Action Scheduler, the plugin's link table) in a few
 * small queries for all suppliers, once per request. No progress is invented.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

final class Activity {

	/** @var array<string, mixed>|null */
	private static ?array $data = null;

	/**
	 * The supplier's import into the shop while it runs, as one entry (empty otherwise).
	 *
	 * @param array<string, mixed>|null $import Import::view() of the supplier.
	 * An import that waits for the supplier's catalog says why and when, without a bar: nothing is processed.
	 *
	 * @return list<array{key: string, label: string, detail: string, percent: ?int, waiting: bool}>
	 */
	public static function of( string $supplier, ?array $import ): array {
		if ( null === $import || ! $import['busy'] ) {
			return array();
		}

		$key     = Import::OFFERS === $import['kind'] ? 'offers' : 'import';
		$waiting = (string) ( $import['waiting'] ?? '' );

		return array(
			array(
				'key'     => $key,
				'label'   => self::label( $key ),
				'detail'  => '' !== $waiting ? $waiting : (string) $import['phase'],
				'percent' => '' === $waiting && $import['total'] > 0 ? max( 0, min( 100, (int) $import['percent'] ) ) : null,
				'waiting' => '' !== $waiting,
			),
		);
	}

	/**
	 * Background work of the supplier still runs (a catalog refresh, a job of its connection): the badge
	 * then does not call the last sync "done".
	 */
	public static function working( string $supplier ): bool {
		$data = self::data();
		$conn = (int) ( $data['connections'][ $supplier ] ?? 0 );

		return in_array( (string) ( $data['catalogs'][ $conn ]['status'] ?? '' ), array( 'loading', 'waiting' ), true ) || isset( $data['running'][ $conn ] );
	}

	/**
	 * Products of the supplier in the shop (linked, with a WooCommerce product).
	 */
	public static function linked( string $supplier ): int {
		return (int) ( self::data()['linked'][ $supplier ] ?? 0 );
	}

	/**
	 * The supplier's whole catalog and the part in its chosen categories (0 before the first catalog).
	 *
	 * @return array{products: int, selected: int}
	 */
	public static function catalog( string $supplier ): array {
		$data = self::data();
		$conn = (int) ( $data['connections'][ $supplier ] ?? 0 );

		return array(
			'products' => (int) ( $data['catalogs'][ $conn ]['products'] ?? 0 ),
			'selected' => (int) ( $data['selected'][ $conn ] ?? 0 ),
		);
	}

	/**
	 * Labels of the states, as the V1 status badge shows them.
	 */
	public static function label( string $key ): string {
		$labels = array(
			'import' => __( 'Uvoz proizvoda', 'connect-by-code' ),
			'offers' => __( 'Cijene i zalihe', 'connect-by-code' ),
		);

		return $labels[ $key ] ?? $key;
	}

	/** Forgets what this request read (after a change in the same request; tests). */
	public static function forget(): void {
		self::$data = null;
	}

	/**
	 * Everything for all suppliers in four small queries (connections, catalogs, chosen products, running
	 * jobs) and one over the plugin's link table.
	 *
	 * @return array<string, mixed>
	 */
	private static function data(): array {
		if ( null !== self::$data ) {
			return self::$data;
		}

		global $wpdb;

		$data = array(
			'connections' => array(),
			'catalogs'    => array(),
			'selected'    => array(),
			'running'     => array(),
			'linked'      => array(),
		);

		$settings = array();

		foreach ( Db::rows( 'SELECT id, supplier, settings FROM {connections}' ) as $row ) {
			$data['connections'][ (string) $row['supplier'] ] = (int) $row['id'];
			$chosen = json_decode( (string) $row['settings'], true );
			$settings[ (int) $row['id'] ] = is_array( $chosen['categories'] ?? null ) ? array_map( 'strval', $chosen['categories'] ) : array();
		}

		foreach ( Db::rows( 'SELECT connection_id, status, products FROM {catalogs}' ) as $row ) {
			$data['catalogs'][ (int) $row['connection_id'] ] = $row;
		}

		foreach ( $settings as $conn => $categories ) {
			if ( array() !== $categories ) {
				$data['selected'][ $conn ] = (int) Db::value(
					'SELECT COALESCE(SUM(products), 0) FROM {catalog_categories} WHERE connection_id = ? AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ')',
					array_merge( array( $conn ), $categories )
				);
			}
		}

		$group = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", Import::GROUP ) );

		if ( $group > 0 ) {
			$running = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT args FROM {$wpdb->prefix}actionscheduler_actions WHERE group_id = %d AND status = 'in-progress' AND hook LIKE %s LIMIT 100",
					$group,
					$wpdb->esc_like( Queue::hook( '' ) ) . '%'
				)
			);

			foreach ( (array) $running as $args ) {
				$args = json_decode( (string) $args, true );
				$data['running'][ (int) ( $args[0]['connection'] ?? 0 ) ] = true;
			}
		}

		$table = Schema::products();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		foreach ( (array) $wpdb->get_results( "SELECT supplier, COUNT(*) AS n FROM {$table} WHERE product_id > 0 GROUP BY supplier", ARRAY_A ) as $row ) {
			$data['linked'][ (string) $row['supplier'] ] = (int) $row['n'];
		}
		// phpcs:enable

		self::$data = $data;

		return $data;
	}
}
