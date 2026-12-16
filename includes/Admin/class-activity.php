<?php
/**
 * What really runs for each supplier, for the V1 status badge and progress card: the catalog refresh
 * (download, then processing), price lists, product details, the WooCommerce import, photos, a wait for
 * the supplier's allowed interval, and what is scheduled. Several can run at once; each is its own entry.
 * Read from what the jobs already write (catalogs, calls, Action Scheduler, the import state, the photo
 * queue) in a few small queries for all suppliers, once per request. Nothing is fetched or read from a
 * catalog file, and no progress is invented: a percentage only where a real count stands behind it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

final class Activity {

	/** Order of importance for the badge: the first present entry names the supplier's state. */
	private const ORDER = array( 'import', 'offers', 'catalog', 'download', 'details', 'photos', 'waiting', 'scheduled' );

	/** @var array<string, mixed>|null */
	private static ?array $data = null;

	/**
	 * Running and waiting work of one supplier (empty when nothing runs or waits).
	 *
	 * @param array<string, mixed>|null $import Import::view() of the supplier.
	 * @return list<array{key: string, label: string, detail: string, percent: ?int}>
	 */
	public static function of( string $supplier, ?array $import ): array {
		$data = self::data();
		$now  = time();
		$out  = array();
		$conn = (int) ( $data['connections'][ $supplier ] ?? 0 );
		$cat  = $data['catalogs'][ $conn ] ?? null;
		$jobs = $data['jobs'][ $conn ] ?? array();
		$wait = (int) ( $data['waits'][ $conn ] ?? 0 );

		if ( null !== $import && $import['busy'] ) {
			$out[] = self::entry(
				Import::OFFERS === $import['kind'] ? 'offers' : 'import',
				(string) $import['phase'],
				$import['total'] > 0 ? (int) $import['percent'] : null
			);
		}

		$status = null !== $cat ? (string) $cat['status'] : '';

		if ( 'loading' === $status || isset( $jobs['running']['catalog_refresh'] ) ) {
			$message = null !== $cat ? (string) $cat['message'] : '';
			$counted = self::counted( $message );
			// Downloading until the adapter reports reading or saving the files it fetched.
			$reading = null !== $cat && in_array( (string) $cat['stage'], array( 'reading', 'saving', 'writing', 'parsing', 'specs', 'details' ), true );
			$out[]   = self::entry( $reading || null !== $counted ? 'catalog' : 'download', $message, $counted );
		} elseif ( 'waiting' === $status ) {
			$out[] = self::entry( 'waiting', self::until( (string) $cat['message'], max( $wait, (int) ( $jobs['next'] ?? 0 ) ), $now ), null );
		}

		if ( isset( $jobs['running']['catalog_offers'] ) && ! self::has( $out, 'offers' ) ) {
			$out[] = self::entry( 'offers', __( 'Preuzimam cjenik i zalihu dobavljača…', 'connect-by-code' ), null );
		}

		if ( isset( $jobs['running']['catalog_specs'] ) ) {
			$out[] = self::entry( 'details', '', null );
		} elseif ( isset( $jobs['running']['catalog_fields'] ) ) {
			$out[] = self::entry( 'details', __( 'Učitavam polja detalja artikla…', 'connect-by-code' ), null );
		}

		$photos = (int) ( $data['photos'][ $supplier ] ?? 0 );

		if ( $photos > 0 && $data['media'] ) {
			/* translators: %s: number of products */
			$out[] = self::entry( 'photos', sprintf( _n( 'Fotografije čekaju za %s proizvod.', 'Fotografije čekaju za %s proizvoda.', $photos, 'connect-by-code' ), number_format_i18n( $photos ) ), null );
		}

		// A job of this supplier waits for the moment its supplier allows the next call.
		if ( ! self::has( $out, 'waiting' ) && $wait > $now && (int) ( $jobs['next'] ?? 0 ) > $now ) {
			$out[] = self::entry( 'waiting', self::until( '', $wait, $now ), null );
		}

		if ( array() === $out && (int) ( $jobs['next'] ?? 0 ) > 0 && 'queued' === $status ) {
			/* translators: %s: time */
			$out[] = self::entry( 'scheduled', sprintf( __( 'Osvježavanje kataloga zakazano: %s.', 'connect-by-code' ), Format::when( (int) $jobs['next'] ) ), null );
		}

		usort( $out, static fn( array $a, array $b ): int => array_search( $a['key'], self::ORDER, true ) <=> array_search( $b['key'], self::ORDER, true ) );

		return $out;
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
			'scheduled' => __( 'Zakazano', 'connect-by-code' ),
			'download'  => __( 'Preuzimanje izvora', 'connect-by-code' ),
			'catalog'   => __( 'Obrada kataloga', 'connect-by-code' ),
			'import'    => __( 'Uvoz proizvoda', 'connect-by-code' ),
			'offers'    => __( 'Cijene i zalihe', 'connect-by-code' ),
			'details'   => __( 'Detalji proizvoda', 'connect-by-code' ),
			'photos'    => __( 'Preuzimanje fotografija', 'connect-by-code' ),
			'waiting'   => __( 'Čeka interval dobavljača', 'connect-by-code' ),
		);

		return $labels[ $key ] ?? $key;
	}

	/** Forgets what this request read (after a change in the same request; tests). */
	public static function forget(): void {
		self::$data = null;
	}

	/**
	 * @return array{key: string, label: string, detail: string, percent: ?int}
	 */
	private static function entry( string $key, string $detail, ?int $percent ): array {
		return array(
			'key'     => $key,
			'label'   => self::label( $key ),
			'detail'  => $detail,
			'percent' => null === $percent ? null : max( 0, min( 100, $percent ) ),
		);
	}

	/**
	 * @param list<array{key: string}> $entries
	 */
	private static function has( array $entries, string $key ): bool {
		return in_array( $key, array_column( $entries, 'key' ), true );
	}

	/**
	 * A real percentage from "… 1.234 od 5.678" in a job's own message, null without one.
	 */
	private static function counted( string $message ): ?int {
		if ( ! preg_match( '/([\d.,\s]+)\s+od\s+([\d.,\s]+)/u', $message, $m ) ) {
			return null;
		}

		$done  = (int) preg_replace( '/\D/', '', $m[1] );
		$total = (int) preg_replace( '/\D/', '', $m[2] );

		return $total > 0 ? (int) floor( $done * 100 / $total ) : null;
	}

	private static function until( string $message, int $at, int $now ): string {
		if ( $at > $now ) {
			/* translators: %s: time */
			$when = sprintf( __( 'Sljedeći poziv dobavljaču dopušten je %s.', 'connect-by-code' ), Format::when( $at ) );

			return '' === $message ? $when : $message . ' ' . $when;
		}

		return $message;
	}

	/**
	 * Everything for all suppliers in five small queries (connections, catalogs, chosen products, calls,
	 * Action Scheduler) and one over the plugin's link table.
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
			'waits'       => array(),
			'jobs'        => array(),
			'linked'      => array(),
			'photos'      => array(),
			'media'       => false,
		);

		$settings = array();

		foreach ( Db::rows( 'SELECT id, supplier, settings FROM {connections}' ) as $row ) {
			$data['connections'][ (string) $row['supplier'] ] = (int) $row['id'];
			$chosen = json_decode( (string) $row['settings'], true );
			$settings[ (int) $row['id'] ] = is_array( $chosen['categories'] ?? null ) ? array_map( 'strval', $chosen['categories'] ) : array();
		}

		foreach ( Db::rows( 'SELECT connection_id, status, stage, progress, message, products FROM {catalogs}' ) as $row ) {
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

		foreach ( Db::rows( 'SELECT connection_id, MAX(GREATEST(allowed_at, lease_until)) AS until FROM {calls} WHERE connection_id > 0 AND (allowed_at > ? OR lease_until > ?) GROUP BY connection_id', array( time(), time() ) ) as $row ) {
			$data['waits'][ (int) $row['connection_id'] ] = (int) $row['until'];
		}

		$group = (int) $wpdb->get_var( $wpdb->prepare( "SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s", Import::GROUP ) );

		if ( $group > 0 ) {
			$actions = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT hook, status, args, scheduled_date_gmt AS at
					FROM {$wpdb->prefix}actionscheduler_actions
					WHERE group_id = %d AND status IN ('pending', 'in-progress') AND (hook LIKE %s OR hook = %s) LIMIT 500",
					$group,
					$wpdb->esc_like( 'cbc_hub_' ) . '%',
					Media_Queue::HOOK
				),
				ARRAY_A
			);

			foreach ( (array) $actions as $action ) {
				if ( Media_Queue::HOOK === $action['hook'] ) {
					$data['media'] = true;
					continue;
				}

				$args = json_decode( (string) $action['args'], true );
				$conn = (int) ( $args[0]['connection'] ?? 0 );
				$type = substr( (string) $action['hook'], strlen( Queue::hook( '' ) ) );

				if ( 'in-progress' === $action['status'] ) {
					$data['jobs'][ $conn ]['running'][ $type ] = true;
				} else {
					$at                            = (int) strtotime( $action['at'] . ' UTC' );
					$data['jobs'][ $conn ]['next'] = min( $data['jobs'][ $conn ]['next'] ?? PHP_INT_MAX, $at );
				}
			}
		}

		$table = Schema::products();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		foreach ( (array) $wpdb->get_results( "SELECT supplier, COUNT(*) AS n FROM {$table} WHERE product_id > 0 GROUP BY supplier", ARRAY_A ) as $row ) {
			$data['linked'][ (string) $row['supplier'] ] = (int) $row['n'];
		}

		// Through the images_at index: only rows still waiting for photos.
		foreach ( (array) $wpdb->get_results( "SELECT supplier, COUNT(*) AS n FROM {$table} WHERE images_at IS NOT NULL AND product_id > 0 GROUP BY supplier", ARRAY_A ) as $row ) {
			$data['photos'][ (string) $row['supplier'] ] = (int) $row['n'];
		}
		// phpcs:enable

		self::$data = $data;

		return $data;
	}
}
