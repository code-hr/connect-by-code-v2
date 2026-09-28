<?php
/**
 * Per-SKU specification cache. Reused for an hour, same as the catalog file.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Support\Catalog_Store;

defined( 'ABSPATH' ) || exit;

class Spec_Store {

	public static function dir(): string {
		$base = Catalog_Store::dir();

		if ( is_wp_error( $base ) ) {
			return '';
		}

		$dir = $base . '/specs';

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		return is_dir( $dir ) ? $dir : '';
	}

	public static function path( string $slug, string $sku ): string {
		$dir = self::dir();
		$sku = trim( $sku );

		if ( '' === $dir || '' === $sku ) {
			return '';
		}

		return $dir . '/' . sanitize_key( $slug ) . '-' . md5( $sku ) . '.json';
	}

	public static function fresh( string $slug, string $sku ): bool {
		$path = self::path( $slug, $sku );

		return '' !== $path
			&& is_file( $path )
			&& ( time() - (int) filemtime( $path ) ) < HOUR_IN_SECONDS;
	}

	/**
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function read( string $slug, string $sku ): array {
		$path = self::path( $slug, $sku );

		if ( '' === $path || ! is_readable( $path ) ) {
			return array();
		}

		$raw = file_get_contents( $path );

		return is_string( $raw ) ? Indexer::pairs_from_json( $raw ) : array();
	}

	/**
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 */
	public static function write( string $slug, string $sku, array $pairs ): void {
		$path = self::path( $slug, $sku );

		if ( '' === $path ) {
			return;
		}

		file_put_contents( $path, (string) wp_json_encode( Indexer::clean_spec_pairs( $pairs ) ) );
	}

	/**
	 * Newest cached rows, for the mapping sample.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function richest( string $slug ): array {
		$dir = self::dir();

		if ( '' === $dir ) {
			return array();
		}

		$hits = glob( $dir . '/' . sanitize_key( $slug ) . '-*.json' ) ?: array();

		usort(
			$hits,
			static function ( $a, $b ): int {
				return (int) filemtime( (string) $b ) <=> (int) filemtime( (string) $a );
			}
		);

		$best = array();

		foreach ( array_slice( $hits, 0, 15 ) as $file ) {
			$raw = is_string( $file ) ? file_get_contents( $file ) : '';

			if ( ! is_string( $raw ) ) {
				continue;
			}

			$pairs = Indexer::pairs_from_json( $raw );

			if ( count( $pairs ) > count( $best ) ) {
				$best = $pairs;
			}
		}

		return $best;
	}
}
