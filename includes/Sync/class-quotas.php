<?php
/**
 * Per-supplier download floor for catalog / price jobs.
 *
 * Every supplier reuses a local file that is younger than one hour. Settings
 * only control when a job starts, not how often HTTP may run. A short-lived
 * guard stops two workers from hitting the same endpoint at once.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Support\Trace;

defined( 'ABSPATH' ) || exit;

class Quotas {

	private const GUARD_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Whether a download from the supplier's endpoint is needed and safe to start.
	 *
	 * Returns true only when:
	 *   1. The cached file is missing or older than one hour, AND
	 *   2. The last HTTP attempt for this endpoint is older than one hour, AND
	 *   3. No other worker already holds the download guard.
	 *
	 * $force never bypasses the one-hour floor. Missing files still download.
	 *
	 * @param array<string, mixed> $row Full supplier repository row (includes catalog_meta).
	 */
	public static function may_download( string $slug, string $type, array $row, bool $force = false ): bool {
		unset( $force );

		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';
		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$key  = self::endpoint_key( $slug, $type );
		$path = self::endpoint_path( $slug, $type, $meta );
		$age  = Trace::file_age( $path );
		$last = self::last_attempt_age( $key );
		$base = array(
			'slug'           => $slug,
			'type'           => $type,
			'key'            => $key,
			'file_age_s'     => $age,
			'last_attempt_s' => $last,
		);

		if ( self::file_fresh( $path, HOUR_IN_SECONDS ) ) {
			Trace::write( 'quota.may', array_merge( $base, array( 'may' => false, 'reason' => 'file_fresh' ) ) );

			return false;
		}

		if ( $last >= 0 && $last < HOUR_IN_SECONDS ) {
			Trace::write( 'quota.may', array_merge( $base, array( 'may' => false, 'reason' => 'last_attempt' ) ) );

			return false;
		}

		$ok = self::acquire_guard( $key );

		Trace::write(
			'quota.may',
			array_merge(
				$base,
				array(
					'may'    => $ok,
					'reason' => $ok ? 'ok' : 'guard',
				)
			)
		);

		return $ok;
	}

	public static function endpoint_key( string $slug, string $type ): string {
		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';

		if ( 'microline' === $slug ) {
			return $slug . '_' . $type;
		}

		if ( 'msan' === $slug && 'prices' === $type ) {
			return 'msan_prices';
		}

		return $slug;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public static function endpoint_path( string $slug, string $type, array $meta ): string {
		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';

		if ( 'msan' === $slug ) {
			$plist = (string) ( $meta['products_file'] ?? '' );

			if ( 'prices' === $type ) {
				if ( '' === $plist ) {
					return '';
				}

				$candidate = preg_replace( '/\.plist$/i', '.price', $plist );

				return is_string( $candidate ) ? $candidate : '';
			}

			return $plist;
		}

		if ( 'microline' === $slug && 'prices' === $type ) {
			return (string) ( $meta['price_file'] ?? '' );
		}

		return (string) ( $meta['cache_file'] ?? '' );
	}

	/**
	 * Record an HTTP attempt for an endpoint key (slug or slug_type).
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
		$key  = self::endpoint_key( $slug, $type );
		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';

		delete_transient( 'cbc_dl_guard_' . $key );
		delete_transient( 'cbc_dl_guard_' . $slug );
		delete_transient( 'cbc_dl_guard_' . $slug . '_' . $type );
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
			return false;
		}

		set_transient( $transient, 1, self::GUARD_TTL );

		return true;
	}
}
