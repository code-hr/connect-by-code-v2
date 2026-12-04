<?php
/**
 * Private files for one transfer. A directory inside the public web root is refused.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Fetch;

defined( 'ABSPATH' ) || exit;

class Store {

	public static function root(): string {
		$above = dirname( ABSPATH ) . '/cbc-private';
		$web   = realpath( ABSPATH );

		if ( false !== $web && str_starts_with( $above, $web ) ) {
			return '';
		}

		if ( ! is_dir( $above ) && ! wp_mkdir_p( $above ) ) {
			return '';
		}

		return $above;
	}

	public static function file( int $fetch ): string {
		$dir = self::root() . '/' . $fetch;

		if ( '' === self::root() ) {
			return '';
		}

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		file_put_contents( $dir . '/.open', '1' );

		return $dir . '/body';
	}

	public static function sweep(): void {
		$root = self::root();
		$cut  = time() - DAY_IN_SECONDS;

		if ( '' === $root ) {
			return;
		}

		foreach ( glob( $root . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			$open = $dir . '/.open';

			if ( is_file( $open ) && (int) filemtime( $open ) > time() - 7 * DAY_IN_SECONDS ) {
				continue;
			}

			$newest = (int) filemtime( $dir );
			$paths  = array_merge( glob( $dir . '/*' ) ?: array(), glob( $dir . '/.*' ) ?: array() );

			foreach ( $paths as $path ) {
				if ( is_file( $path ) ) {
					$newest = max( $newest, (int) filemtime( $path ) );
				}
			}

			if ( $newest > $cut ) {
				continue;
			}

			foreach ( $paths as $path ) {
				if ( is_file( $path ) ) {
					unlink( $path );
				}
			}

			rmdir( $dir );
		}
	}

	public static function remove( int $fetch ): void {
		$root = self::root();
		$dir  = $root . '/' . $fetch;

		if ( '' === $root || ! is_dir( $dir ) ) {
			return;
		}

		foreach ( array_merge( glob( $dir . '/*' ) ?: array(), glob( $dir . '/.*' ) ?: array() ) as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		rmdir( $dir );
	}
}
