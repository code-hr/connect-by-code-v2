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

		chmod( $above, 0700 );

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
			self::certs( $dir );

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

			self::wipe( $dir );
		}
	}

	/**
	 * Drops certificate copies once the transfer is no longer beating.
	 * A fresh .lease means this process, or one that is still downloading, still needs them.
	 * The encrypted credentials in the hub are not files in this directory.
	 */
	public static function certs( string $dir ): void {
		$lease = $dir . '/.lease';
		$held  = self::busy( $lease );
		$fresh = is_file( $lease ) && ( time() - (int) filemtime( $lease ) ) < 150;

		if ( $held || $fresh ) {
			return;
		}

		foreach ( array( 'cert.pem', 'key.pem', 'ca.pem', '.lease' ) as $name ) {
			$path = $dir . '/' . $name;

			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}
	}

	/**
	 * True while the transfer process holds the lease file open.
	 * A blocked download keeps that lock, so sweep cannot remove its certificates.
	 */
	private static function busy( string $lease ): bool {
		if ( ! is_file( $lease ) ) {
			return false;
		}

		$handle = fopen( $lease, 'c' );

		if ( false === $handle ) {
			return true;
		}

		$locked = ! flock( $handle, LOCK_EX | LOCK_NB );
		flock( $handle, LOCK_UN );
		fclose( $handle );

		return $locked;
	}

	/** @var array<int, resource> */
	private static array $holds = array();

	/**
	 * Holds the lease for the whole transfer, including a download that is blocked in the network.
	 */
	public static function hold( int $fetch ): void {
		if ( isset( self::$holds[ $fetch ] ) ) {
			return;
		}

		self::lease( $fetch );
		$root = self::root();

		if ( '' === $root ) {
			return;
		}

		$handle = fopen( $root . '/' . $fetch . '/.lease', 'c' );

		if ( false !== $handle && flock( $handle, LOCK_EX ) ) {
			self::$holds[ $fetch ] = $handle;
		}
	}

	public static function release( int $fetch ): void {
		if ( ! isset( self::$holds[ $fetch ] ) ) {
			return;
		}

		flock( self::$holds[ $fetch ], LOCK_UN );
		fclose( self::$holds[ $fetch ] );
		unset( self::$holds[ $fetch ] );
	}

	public static function lease( int $fetch ): void {
		$root = self::root();

		if ( '' === $root || $fetch < 1 ) {
			return;
		}

		$dir = $root . '/' . $fetch;

		if ( ! is_dir( $dir ) ) {
			return;
		}

		touch( $dir . '/.lease' );
	}

	public static function remove( int $fetch ): void {
		$root = self::root();
		$dir  = $root . '/' . $fetch;

		if ( '' === $root || ! is_dir( $dir ) ) {
			return;
		}

		self::wipe( $dir );
	}

	/**
	 * Removes a transfer directory, including nested folders left by a chunked download.
	 */
	private static function wipe( string $dir ): void {
		$paths = array_merge( glob( $dir . '/*' ) ?: array(), glob( $dir . '/.*' ) ?: array() );

		foreach ( $paths as $path ) {
			$name = basename( $path );

			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::wipe( $path );
				continue;
			}

			if ( is_file( $path ) || is_link( $path ) ) {
				unlink( $path );
			}
		}

		rmdir( $dir );
	}
}
