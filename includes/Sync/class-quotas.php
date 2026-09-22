<?php
/**
 * Per-supplier download limits for catalog / price jobs.
 *
 * TTL is derived from the supplier's configured sync interval so the freshness
 * window always matches the schedule.  A short-lived guard transient prevents
 * two Action Scheduler workers (catalog + prices) from hitting the same HTTP
 * endpoint simultaneously when they happen to fire at the same wall-clock time.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Logs\Log_Store;

defined( 'ABSPATH' ) || exit;

class Quotas {

	private const OPTION    = 'cbc_sync_quotas';
	private const GUARD_TTL = 15 * MINUTE_IN_SECONDS; // Covers max expected download window.

	/**
	 * Whether a download from the supplier's endpoint is needed and safe to start.
	 *
	 * Returns true only when:
	 *   1. The cached file is stale (older than the configured sync interval), AND
	 *   2. No other worker already holds the download guard for this endpoint.
	 *
	 * Side-effect on true: sets the guard transient so concurrent callers are blocked.
	 * Call release_guard() once the download attempt finishes (success or failure).
	 *
	 * @param array<string, mixed> $row Full supplier repository row (includes catalog_meta + settings).
	 */
	public static function may_download( string $slug, string $type, array $row, bool $force = false ): bool {
		$slug     = sanitize_key( $slug );
		$type     = 'prices' === $type ? 'prices' : 'catalog';
		$meta     = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();

		if ( 'also' === $slug || 'asbis' === $slug ) {
			// Both catalog and prices share a single cache_file on the same HTTP endpoint.
			// TTL = minimum of both configured intervals so the faster-running type can
			// always get fresh data on its schedule without the slower one blocking it.
			$path          = (string) ( $meta['cache_file'] ?? '' );
			$ttl_catalog   = self::interval_seconds( 'catalog', $settings );
			$ttl_prices    = self::interval_seconds( 'prices', $settings );
			$ttl           = min( $ttl_catalog, $ttl_prices );
			$_dbg_mtime    = ( '' !== $path && file_exists( $path ) ) ? filemtime( $path ) : 0;
			$_dbg_fresh    = self::file_fresh( $path, $ttl );
			$_dbg_guard    = get_transient( 'cbc_dl_guard_' . $slug );
			$_dbg_last     = self::last_attempt_age( $slug );
			$_dbg_hard     = 'also' === $slug && $_dbg_last >= 0 && $_dbg_last < HOUR_IN_SECONDS;

			// #region agent log
			file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-quotas.php:may_download:also_asbis', 'message' => 'ALSO/ASBIS TTL check', 'hypothesisId' => 'H-B,H-C,H-D,H-E', 'data' => [ 'slug' => $slug, 'type' => $type, 'force' => $force, 'path' => $path, 'path_exists' => file_exists( $path ), 'file_mtime' => $_dbg_mtime, 'age_seconds' => $_dbg_mtime > 0 ? ( time() - $_dbg_mtime ) : -1, 'ttl_catalog_s' => $ttl_catalog, 'ttl_prices_s' => $ttl_prices, 'ttl_used_s' => $ttl, 'file_fresh' => $_dbg_fresh, 'last_attempt_age' => $_dbg_last, 'hard_floor' => $_dbg_hard, 'guard_active' => (bool) $_dbg_guard, 'sync_catalog_setting' => $settings['sync_catalog'] ?? null, 'sync_prices_setting' => $settings['sync_prices'] ?? null ] ] ) . "\n", FILE_APPEND | LOCK_EX );
			// #endregion

			if ( $_dbg_fresh && ! $force ) {
				return false;
			}

			// ALSO accepts one HTTP catalog per hour. Never retry inside that window.
			if ( $_dbg_hard ) {
				return false;
			}

			return self::acquire_guard( $slug );
		}

		if ( 'microline' === $slug ) {
			// Microline uses separate files for catalog (cache_file) and prices (price_file),
			// so each type has its own guard key and its own interval-based TTL.
			$path = 'prices' === $type
				? (string) ( $meta['price_file'] ?? '' )
				: (string) ( $meta['cache_file'] ?? '' );
			$ttl  = self::interval_seconds( $type, $settings );

			if ( self::file_fresh( $path, $ttl ) ) {
				return false;
			}

			return self::acquire_guard( $slug . '_' . $type );
		}

		if ( 'msan' === $slug ) {
			// MSAN limits total catalog downloads to 5 per day.
			// Runner::maybe_download returns early when products_file already exists,
			// so this check is only reached when a fresh full download is truly needed.
			$remaining = self::msan_remaining();

			if ( $remaining < 1 ) {
				return false;
			}

			if ( 1 === $remaining ) {
				Log_Store::write(
					array(
						'supplier_id'   => (int) ( $row['id'] ?? 0 ),
						'supplier_slug' => $slug,
						'supplier_name' => (string) ( $row['name'] ?? '' ),
						'event'         => 'import.warning',
						'level'         => Log_Store::LEVEL_WARNING,
						'message'       => __( 'MSAN: pokreće se zadnji dozvoljeni preuzimanje kataloga danas (1 od 5).', 'connect-by-code' ),
						'context'       => array( 'type' => $type ),
					)
				);
			}

			return self::acquire_guard( 'msan' );
		}

		return true;
	}

	/**
	 * Release the download guard after an attempt finishes (success or failure).
	 * Must be called for every slug/type pair that received true from may_download.
	 */
	public static function mark_attempt( string $slug ): void {
		$slug = sanitize_key( $slug );

		if ( '' === $slug ) {
			return;
		}

		set_transient( 'cbc_dl_last_' . $slug, time(), DAY_IN_SECONDS );
	}

	/**
	 * Seconds since the last HTTP download attempt, or -1 when none is recorded.
	 */
	public static function last_attempt_age( string $slug ): int {
		$stored = get_transient( 'cbc_dl_last_' . sanitize_key( $slug ) );

		if ( ! is_numeric( $stored ) ) {
			return -1;
		}

		return max( 0, time() - (int) $stored );
	}

	public static function release_guard( string $slug, string $type ): void {
		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';

		// Shared-endpoint guard (ALSO, ASBIS, MSAN).
		delete_transient( 'cbc_dl_guard_' . $slug );
		// Per-type guard (Microline).
		delete_transient( 'cbc_dl_guard_' . $slug . '_' . $type );
	}

	public static function mark_download( string $slug, string $type ): void {
		$slug = sanitize_key( $slug );

		if ( 'msan' !== $slug ) {
			return;
		}

		$stored = self::stored();
		$today  = wp_date( 'Y-m-d' );

		if ( ( $stored['msan']['day'] ?? '' ) !== $today ) {
			$stored['msan'] = array(
				'day'   => $today,
				'count' => 0,
			);
		}

		$stored['msan']['count'] = (int) ( $stored['msan']['count'] ?? 0 ) + 1;
		update_option( self::OPTION, $stored, false );
	}

	public static function msan_remaining(): int {
		$stored = self::stored();
		$today  = wp_date( 'Y-m-d' );

		if ( ( $stored['msan']['day'] ?? '' ) !== $today ) {
			return 5;
		}

		return max( 0, 5 - (int) ( $stored['msan']['count'] ?? 0 ) );
	}

	public static function file_fresh( string $path, int $ttl ): bool {
		if ( '' === $path || ! is_readable( $path ) ) {
			return false;
		}

		$mtime = filemtime( $path );

		return false !== $mtime && ( time() - $mtime ) < $ttl;
	}

	/**
	 * Check and atomically reserve the download guard for a given endpoint key.
	 * Returns true (and sets the transient) only when no other worker holds it.
	 */
	private static function acquire_guard( string $key ): bool {
		$transient = 'cbc_dl_guard_' . $key;

		if ( get_transient( $transient ) ) {
			return false; // Another worker is already downloading from this endpoint.
		}

		set_transient( $transient, 1, self::GUARD_TTL );

		return true;
	}

	/**
	 * Convert a configured sync interval key to seconds.
	 * Falls back to sensible defaults when the key is missing or unrecognised.
	 */
	private static function interval_seconds( string $type, array $settings ): int {
		$map = array(
			'1h'   => HOUR_IN_SECONDS,
			'2h'   => 2 * HOUR_IN_SECONDS,
			'4d'   => 6 * HOUR_IN_SECONDS,
			'1d'   => DAY_IN_SECONDS,
			'2d'   => 12 * HOUR_IN_SECONDS,
			'week' => WEEK_IN_SECONDS,
		);

		$key = 'prices' === $type
			? (string) ( $settings['sync_prices'] ?? '' )
			: (string) ( $settings['sync_catalog'] ?? '' );

		return $map[ $key ] ?? ( 'prices' === $type ? 2 * HOUR_IN_SECONDS : DAY_IN_SECONDS );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}
}
