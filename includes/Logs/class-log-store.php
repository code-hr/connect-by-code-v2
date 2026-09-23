<?php
/**
 * Append-only activity log for connections, catalogs and supplier lifecycle.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Logs;

use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

class Log_Store {

	public const LEVEL_INFO  = 'info';
	public const LEVEL_ERROR = 'error';

	public const PER_PAGE = 50;
	public const MAX_ROWS = 2000;
	public const MAX_AGE  = 90;

	private const EVENTS = array(
		'connection.ok',
		'connection.error',
		'catalog.ok',
		'catalog.download',
		'catalog.reuse',
		'catalog.error',
		'catalog.cleared',
		'supplier.created',
		'supplier.paused',
		'supplier.resumed',
		'supplier.deleted',
		'import.ok',
		'import.error',
	);

	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_logs';
	}

	/**
	 * @param array{
	 *   supplier_id?: int,
	 *   supplier_slug?: string,
	 *   supplier_name?: string,
	 *   event: string,
	 *   message: string,
	 *   level?: string,
	 *   context?: array<string, mixed>
	 * } $entry
	 */
	public static function write( array $entry ): void {
		global $wpdb;

		$event = self::sanitize_event( (string) ( $entry['event'] ?? '' ) );

		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return;
		}

		$level = self::LEVEL_ERROR === ( $entry['level'] ?? '' ) ? self::LEVEL_ERROR : self::LEVEL_INFO;
		$message = trim( wp_strip_all_tags( (string) ( $entry['message'] ?? '' ) ) );

		if ( '' === $message ) {
			$message = self::title( $event );
		}

		$context = isset( $entry['context'] ) && is_array( $entry['context'] ) ? $entry['context'] : array();

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'created_at'    => current_time( 'mysql' ),
				'supplier_id'   => max( 0, (int) ( $entry['supplier_id'] ?? 0 ) ),
				'supplier_slug' => sanitize_key( (string) ( $entry['supplier_slug'] ?? '' ) ),
				'supplier_name' => sanitize_text_field( (string) ( $entry['supplier_name'] ?? '' ) ),
				'level'         => $level,
				'event'         => $event,
				'message'       => $message,
				'context'       => wp_json_encode( $context ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( $inserted ) {
			Notifier::maybe_send(
				array(
					'supplier_id'   => max( 0, (int) ( $entry['supplier_id'] ?? 0 ) ),
					'supplier_name' => sanitize_text_field( (string) ( $entry['supplier_name'] ?? '' ) ),
					'event'         => $event,
					'message'       => $message,
					'level'         => $level,
				)
			);
		}

		self::purge_old();
	}

	public static function clear(): void {
		global $wpdb;

		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * @param array{
	 *   type?: string,
	 *   supplier_id?: int,
	 *   s?: string,
	 *   page?: int,
	 *   per_page?: int
	 * } $args
	 * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, pages: int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : self::PER_PAGE;
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$clauses  = self::where_clauses( $args );

		$where = '' === $clauses['sql'] ? '' : ' WHERE ' . $clauses['sql'];
		$table = self::table();

		if ( array() === $clauses['values'] ) {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table}{$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$clauses['values']
				)
			);
		}

		$pages  = max( 1, (int) ceil( max( 0, $total ) / $per_page ) );
		$page   = min( $page, $pages );
		$offset = ( $page - 1 ) * $per_page;

		if ( array() === $clauses['values'] ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			$values = array_merge( $clauses['values'], array( $per_page, $offset ) );
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table}{$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$values
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		return array(
			'rows'  => array_map( array( self::class, 'hydrate' ), $rows ),
			'total' => $total,
			'page'  => $page,
			'pages' => $pages,
		);
	}

	/**
	 * Latest entries, optionally for one supplier.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $supplier_id = 0, int $limit = 5 ): array {
		global $wpdb;

		$limit = max( 1, $limit );
		$table = self::table();

		if ( $supplier_id > 0 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE supplier_id = %d ORDER BY created_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$supplier_id,
					$limit
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$limit
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( self::class, 'hydrate' ), $rows );
	}

	/**
	 * Compact rows for the Pregled activity card.
	 *
	 * @return array<int, array{title: string, subtitle: string, is_error: bool, time: string}>
	 */
	public static function card_items( int $supplier_id = 0, int $limit = 4 ): array {
		$items = array();

		foreach ( self::recent( $supplier_id, $limit ) as $entry ) {
			$name    = (string) ( $entry['supplier_name'] ?? '' );
			$message = (string) ( $entry['message'] ?? '' );
			$error   = ! empty( $entry['is_error'] );
			$sub     = $name;

			if ( $error && '' !== $message ) {
				$sub = ( '' !== $name ? $name . ' — ' : '' ) . $message;
			}

			if ( '' === $sub ) {
				$sub = $message;
			}

			$time = mysql2date( 'H:i', (string) ( $entry['created_at'] ?? '' ) );

			$items[] = array(
				'title'    => (string) ( $entry['title'] ?? '' ),
				'subtitle' => $sub,
				'is_error' => $error,
				'time'     => is_string( $time ) ? $time : '',
			);
		}

		return $items;
	}

	/**
	 * @return array{today: int, errors_7d: int, last_catalog: string, types: array<string, int>}
	 */
	public static function counts(): array {
		global $wpdb;

		$table       = self::table();
		$today_start = current_time( 'Y-m-d' ) . ' 00:00:00';
		$week_start  = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -7 days' ) );

		$today = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$today_start
			)
		);

		$errors_7d = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE level = %s AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::LEVEL_ERROR,
				$week_start
			)
		);

		$last_catalog = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT created_at FROM {$table} WHERE event IN (%s, %s, %s) ORDER BY created_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'catalog.ok',
				'catalog.download',
				'catalog.reuse'
			)
		);

		$types = array(
			'all'        => 0,
			'error'      => 0,
			'connection' => 0,
			'catalog'    => 0,
			'supplier'   => 0,
			'import'     => 0,
		);

		$rows = $wpdb->get_results(
			"SELECT event, level, COUNT(*) AS total FROM {$table} GROUP BY event, level", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$total = (int) ( $row['total'] ?? 0 );
			$event = (string) ( $row['event'] ?? '' );
			$level = (string) ( $row['level'] ?? '' );
			$type  = self::type( $event );

			$types['all'] += $total;

			if ( self::LEVEL_ERROR === $level ) {
				$types['error'] += $total;
			}

			if ( isset( $types[ $type ] ) ) {
				$types[ $type ] += $total;
			}
		}

		return array(
			'today'        => $today,
			'errors_7d'    => $errors_7d,
			'last_catalog' => $last_catalog,
			'types'        => $types,
		);
	}

	/**
	 * Count log rows from the last N days, optionally limited to events.
	 *
	 * @param array<int, string> $events
	 */
	public static function count_since( int $days, array $events = array() ): int {
		global $wpdb;

		$days  = max( 1, $days );
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -' . $days . ' days' ) );
		$events = array_values(
			array_filter(
				$events,
				static function ( $event ) {
					return in_array( $event, self::EVENTS, true );
				}
			)
		);

		if ( array() === $events ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$since
				)
			);
		}

		$placeholders = implode( ', ', array_fill( 0, count( $events ), '%s' ) );
		$values       = array_merge( array( $since ), $events );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND event IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$values
			)
		);
	}

	public static function sanitize_event( string $raw ): string {
		$event = strtolower( $raw );
		$event = preg_replace( '/[^a-z0-9_.\-]/', '', $event );

		return is_string( $event ) ? $event : '';
	}

	public static function title( string $event ): string {
		$titles = array(
			'connection.ok'    => __( 'Veza provjerena', 'connect-by-code' ),
			'connection.error' => __( 'Greška pri spajanju', 'connect-by-code' ),
			'catalog.ok'       => __( 'Katalog osvježen', 'connect-by-code' ),
			'catalog.download' => __( 'Novo preuzimanje', 'connect-by-code' ),
			'catalog.reuse'    => __( 'Postojeća datoteka', 'connect-by-code' ),
			'catalog.error'    => __( 'Greška kataloga', 'connect-by-code' ),
			'catalog.cleared'  => __( 'Predmemorija obrisana', 'connect-by-code' ),
			'supplier.created' => __( 'Dobavljač dodan', 'connect-by-code' ),
			'supplier.paused'  => __( 'Sinkronizacija pauzirana', 'connect-by-code' ),
			'supplier.resumed' => __( 'Sinkronizacija uključena', 'connect-by-code' ),
			'supplier.deleted' => __( 'Dobavljač obrisan', 'connect-by-code' ),
			'import.ok'        => __( 'Uvoz završen', 'connect-by-code' ),
			'import.error'     => __( 'Greška uvoza', 'connect-by-code' ),
		);

		return $titles[ $event ] ?? __( 'Događaj', 'connect-by-code' );
	}

	public static function type( string $event ): string {
		$dot = strpos( $event, '.' );

		return false === $dot ? $event : substr( $event, 0, $dot );
	}

	public static function type_label( string $type ): string {
		$labels = array(
			'connection' => __( 'Veza', 'connect-by-code' ),
			'catalog'    => __( 'Katalog', 'connect-by-code' ),
			'supplier'   => __( 'Dobavljač', 'connect-by-code' ),
			'import'     => __( 'Uvoz', 'connect-by-code' ),
		);

		return $labels[ $type ] ?? __( 'Događaj', 'connect-by-code' );
	}

	private static function purge_old(): void {
		global $wpdb;

		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -' . Plugin_Settings::log_days() . ' days' ) );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$max = Plugin_Settings::log_max();

		if ( $count <= $max ) {
			return;
		}

		$extra = $count - $max;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} ORDER BY created_at ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$extra
			)
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{sql: string, values: array<int, mixed>}
	 */
	private static function where_clauses( array $args ): array {
		global $wpdb;

		$parts  = array();
		$values = array();
		$type   = sanitize_key( (string) ( $args['type'] ?? '' ) );
		$sid    = (int) ( $args['supplier_id'] ?? 0 );
		$search = trim( (string) ( $args['s'] ?? '' ) );

		if ( 'error' === $type ) {
			$parts[]  = 'level = %s';
			$values[] = self::LEVEL_ERROR;
		} elseif ( in_array( $type, array( 'connection', 'catalog', 'supplier', 'import' ), true ) ) {
			$parts[]  = 'event LIKE %s';
			$values[] = $type . '.%';
		}

		if ( $sid > 0 ) {
			$parts[]  = 'supplier_id = %d';
			$values[] = $sid;
		}

		if ( '' !== $search ) {
			$parts[]  = '(message LIKE %s OR supplier_name LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$values[] = $like;
			$values[] = $like;
		}

		return array(
			'sql'    => implode( ' AND ', $parts ),
			'values' => $values,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$context = json_decode( (string) ( $row['context'] ?? '' ), true );
		$event   = (string) ( $row['event'] ?? '' );

		return array(
			'id'            => (int) ( $row['id'] ?? 0 ),
			'created_at'    => (string) ( $row['created_at'] ?? '' ),
			'supplier_id'   => (int) ( $row['supplier_id'] ?? 0 ),
			'supplier_slug' => (string) ( $row['supplier_slug'] ?? '' ),
			'supplier_name' => (string) ( $row['supplier_name'] ?? '' ),
			'level'         => (string) ( $row['level'] ?? self::LEVEL_INFO ),
			'event'         => $event,
			'message'       => (string) ( $row['message'] ?? '' ),
			'context'       => is_array( $context ) ? $context : array(),
			'title'         => self::title( $event ),
			'type'          => self::type( $event ),
			'type_label'    => self::type_label( self::type( $event ) ),
			'is_error'      => self::LEVEL_ERROR === ( $row['level'] ?? '' ),
		);
	}
}
