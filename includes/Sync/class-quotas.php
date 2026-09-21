<?php
/**
 * Per-supplier download limits for catalog / price jobs.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

defined( 'ABSPATH' ) || exit;

class Quotas {

	private const OPTION = 'cbc_sync_quotas';

	/**
	 * Whether a paid fetch is allowed for this job.
	 *
	 * @param array<string, mixed> $catalog_meta
	 */
	public static function may_download( string $slug, string $type, array $catalog_meta ): bool {
		$slug = sanitize_key( $slug );
		$type = 'prices' === $type ? 'prices' : 'catalog';

		if ( 'also' === $slug ) {
			$path = (string) ( $catalog_meta['cache_file'] ?? '' );

			return ! self::file_fresh( $path, HOUR_IN_SECONDS );
		}

		if ( 'msan' === $slug ) {
			return self::msan_remaining() > 0;
		}

		if ( 'microline' === $slug ) {
			if ( 'prices' === $type ) {
				$path = (string) ( $catalog_meta['price_file'] ?? '' );

				return ! self::file_fresh( $path, 15 * MINUTE_IN_SECONDS );
			}

			$path = (string) ( $catalog_meta['cache_file'] ?? '' );

			return ! self::file_fresh( $path, HOUR_IN_SECONDS );
		}

		if ( 'asbis' === $slug && 'prices' === $type ) {
			$path = (string) ( $catalog_meta['cache_file'] ?? '' );

			return ! self::file_fresh( $path, 15 * MINUTE_IN_SECONDS );
		}

		return true;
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
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}
}
