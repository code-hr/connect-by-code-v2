<?php
/**
 * Writes supplier events to cbc_log. Every message and context passes through mask(), so
 * passwords, tokens and URL credentials never reach the table, the CLI or an error notice.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Database\Schema;

defined( 'ABSPATH' ) || exit;

class Log {

	/** Query parameters whose values are always hidden, whatever the profile says. */
	private const SECRET_PARAMS = '/([?&](?:[^=&#]*(?:pass|pwd|token|auth|secret|key|pin|j_p)[^=&#]*)=)[^&#\s"\']*/i';

	/** @var string[] Values to hide, registered when a profile's variables are resolved. */
	private static array $secrets = array();

	public static function secret( string $value ): void {
		if ( strlen( $value ) >= 3 ) {
			self::$secrets[ $value ] = true;
			// The same value as it appears inside a URL.
			self::$secrets[ rawurlencode( $value ) ] = true;
		}
	}

	public static function mask( string $text ): string {
		if ( self::$secrets ) {
			$text = str_replace( array_keys( self::$secrets ), '***', $text );
		}

		$text = preg_replace( self::SECRET_PARAMS, '$1***', $text ) ?? $text;

		// user:password@host in URLs.
		return preg_replace( '#(//[^/\s:@]+):[^/\s@]+@#', '$1:***@', $text ) ?? $text;
	}

	public static function info( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'info', $event, $message, $context );
	}

	public static function warning( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'warning', $event, $message, $context );
	}

	public static function error( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'error', $event, $message, $context );
	}

	public const LEVELS = array( 'info', 'warning', 'error' );

	/**
	 * Newest entries first.
	 *
	 * @param array $args supplier, level, search (in the message), limit (default 50), offset.
	 * @return array[] supplier, level, event, message, created (site time).
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

		$table = Schema::log();
		$where = self::where( $args );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours, $where prepared.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT supplier, level, event, message, created FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", absint( $args['limit'] ?? 50 ), absint( $args['offset'] ?? 0 ) ), ARRAY_A );

		return array_map( static fn( $r ) => array( 'created' => get_date_from_gmt( $r['created'] ) ) + $r, $rows );
	}

	/** Entries matching the same filters as query(). */
	public static function count( array $args = array() ): int {
		global $wpdb;

		$table = Schema::log();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} " . self::where( $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name is ours, where() is prepared.
	}

	private static function where( array $args ): string {
		global $wpdb;

		$parts = array();

		if ( isset( $args['supplier'] ) && '' !== $args['supplier'] ) {
			$parts[] = $wpdb->prepare( 'supplier = %s', $args['supplier'] );
		}

		if ( in_array( $args['level'] ?? '', self::LEVELS, true ) ) {
			$parts[] = $wpdb->prepare( 'level = %s', $args['level'] );
		}

		if ( '' !== (string) ( $args['search'] ?? '' ) ) {
			$parts[] = $wpdb->prepare( 'message LIKE %s', '%' . $wpdb->esc_like( (string) $args['search'] ) . '%' );
		}

		return $parts ? 'WHERE ' . implode( ' AND ', $parts ) : '';
	}

	/**
	 * Retention: entries older than $days go, and of each supplier only the newest $keep stay.
	 * Deleted in chunks so a large table never locks for long.
	 *
	 * @param string $only One supplier (tests), or every one.
	 * @return int Entries deleted.
	 */
	public static function prune( int $days = 30, int $keep = 5000, string $only = '' ): int {
		global $wpdb;

		$table   = Schema::log();
		$deleted = 0;
		$before  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		do {
			$step     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s AND ( %s = '' OR supplier = %s ) LIMIT 1000", $before, $only, $only ) );
			$deleted += $step;
		} while ( 1000 === $step );

		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT supplier FROM {$table} WHERE %s = '' OR supplier = %s GROUP BY supplier HAVING COUNT(*) > %d", $only, $only, $keep ) ) as $supplier ) {
			$oldest = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE supplier = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $supplier, $keep - 1 ) );

			do {
				$step     = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s AND id < %d LIMIT 1000", $supplier, $oldest ) );
				$deleted += $step;
			} while ( 1000 === $step );
		}
		// phpcs:enable

		if ( $deleted ) {
			/* translators: %d: number of entries */
			self::info( $only, 'log_pruned', sprintf( __( 'Iz loga obrisano %d starih zapisa.', 'connect-by-code' ), $deleted ) );
		}

		return $deleted;
	}

	public static function write( string $supplier, string $level, string $event, string $message, array $context = array() ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::log(),
			array(
				'supplier' => $supplier,
				'level'    => $level,
				'event'    => $event,
				'message'  => self::mask( $message ),
				'context'  => $context ? self::mask( (string) wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) : null,
				'created'  => current_time( 'mysql', true ),
			)
		);
	}
}
