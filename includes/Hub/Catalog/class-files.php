<?php
/**
 * Raw supplier downloads per connection. They hold purchase prices, so they stay in the plugin's private
 * folder: outside the public web folder where the host allows it, otherwise in uploads in a folder whose
 * name comes from the site's secret keys, refused to the web server.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

defined( 'ABSPATH' ) || exit;

class Files {

	/** Unfinished downloads and unpacked parts older than this were left by a process that died. */
	private const STALE_PART = DAY_IN_SECONDS;

	/** Certificate files live only for one call. */
	private const STALE_TEMP = HOUR_IN_SECONDS;

	public static function path( int $connection, string $name ): string {
		$pin = Run::pin( $connection );

		if ( '' !== $pin && is_file( self::own( $connection, $pin ) . '/' . basename( $name ) ) ) {
			return self::own( $connection, $pin ) . '/' . basename( $name );
		}

		return self::own( $connection, basename( $name ) );
	}

	/**
	 * A path in the connection's folder, never a pinned copy: for the refresh's own state.
	 */
	public static function own( int $connection, string $name ): string {
		$dir = self::dir( $connection );

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		return $dir . '/' . $name;
	}

	/**
	 * Keeps the files a refresh reads as they are now: hard links in a folder of the refresh, so a price
	 * list downloaded meanwhile replaces the connection's file and not the refresh's copy (downloads end in
	 * a rename). False when the host cannot link; then nothing may replace the files until the refresh ends.
	 */
	public static function pin( int $connection, string $folder ): bool {
		$pin = self::own( $connection, $folder );

		self::remove_dir( $pin );
		wp_mkdir_p( $pin );

		foreach ( self::finished( self::dir( $connection ) ) as $file ) {
			if ( ! @link( $file, $pin . '/' . basename( $file ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the result is checked.
				self::remove_dir( $pin );

				return false;
			}
		}

		return true;
	}

	public static function unpin( int $connection, string $folder ): void {
		self::remove_dir( self::own( $connection, $folder ) );
	}

	/**
	 * Whether a downloaded file still serves: younger than $age, or read by a refresh under way (Run).
	 */
	public static function fresh( string $path, int $age ): bool {
		return is_file( $path ) && ( Run::pinned() || (int) filemtime( $path ) > time() - $age );
	}

	/**
	 * What a refresh read: names, sizes and times of the connection's finished downloads.
	 */
	public static function print( int $connection ): string {
		$pin   = Run::pin( $connection );
		$files = array();

		foreach ( self::finished( '' === $pin ? self::dir( $connection ) : self::own( $connection, $pin ) ) as $file ) {
			$files[] = basename( $file ) . '|' . filesize( $file ) . '|' . filemtime( $file );
		}

		sort( $files );

		return md5( implode( "\n", $files ) );
	}

	/**
	 * Oldest modification time of the files a refresh reads: when its price data was downloaded at the
	 * latest. 0 without files.
	 */
	public static function oldest( int $connection ): int {
		$pin   = Run::pin( $connection );
		$times = array_map( 'filemtime', self::finished( '' === $pin ? self::dir( $connection ) : self::own( $connection, $pin ) ) );

		return array() === $times ? 0 : (int) min( $times );
	}

	/**
	 * Finished downloads in a folder.
	 *
	 * @return list<string>
	 */
	private static function finished( string $dir ): array {
		$files = array();

		foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
			clearstatcache( true, $file );

			if ( is_file( $file ) && ! str_ends_with( $file, '.part' ) && ! str_ends_with( $file, '.raw' ) ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	public static function remove( int $connection ): void {
		self::remove_dir( self::dir( $connection ) );
	}

	private static function remove_dir( string $dir ): void {
		foreach ( array_merge( glob( $dir . '/*' ) ?: array(), glob( $dir . '/.[!.]*' ) ?: array() ) as $file ) {
			if ( is_dir( $file ) && ! is_link( $file ) ) {
				self::remove_dir( $file );
			} else {
				wp_delete_file( $file );
			}
		}

		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * A private file for one call, such as a certificate for cURL. The caller removes it; a process that
	 * dies first leaves it to sweep().
	 */
	public static function temp( string $prefix ): string {
		$dir = self::root() . '/tmp';

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		$file = tempnam( $dir, $prefix );

		if ( false === $file ) {
			throw new \RuntimeException( 'Cannot write a temporary file.' );
		}

		chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		return $file;
	}

	/**
	 * Removes what killed processes left behind: folders of connections that no longer exist, unfinished
	 * downloads and unpacked parts older than a day, and temporary files older than an hour.
	 *
	 * @param list<int> $connections Ids that exist.
	 */
	public static function sweep( array $connections ): void {
		$root = self::root();
		$now  = time();

		foreach ( glob( $root . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			$name = basename( $dir );

			if ( ctype_digit( $name ) && ! in_array( (int) $name, $connections, true ) ) {
				self::remove( (int) $name );
				continue;
			}

			$stale = 'tmp' === $name ? self::STALE_TEMP : self::STALE_PART;

			foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
				$leftover = 'tmp' === $name || str_ends_with( $file, '.part' ) || str_ends_with( $file, '.raw' );

				if ( $leftover && is_file( $file ) && (int) filemtime( $file ) < $now - $stale ) {
					wp_delete_file( $file );
				}
			}
		}
	}

	/**
	 * Every connection's files, on uninstall.
	 */
	public static function remove_all(): void {
		$root = self::root();

		foreach ( glob( $root . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			if ( ctype_digit( basename( $dir ) ) || 'tmp' === basename( $dir ) ) {
				self::remove_dir( $dir );
			}
		}

		if ( is_dir( $root ) && array() === ( glob( $root . '/*' ) ?: array() ) ) {
			rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	private static function dir( int $connection ): string {
		return self::root() . '/' . $connection;
	}

	/**
	 * CBC_PRIVATE_DIR, else a folder next to the WordPress folder, else one in uploads.
	 */
	private static function root(): string {
		if ( defined( 'CBC_PRIVATE_DIR' ) ) {
			$base = untrailingslashit( (string) CBC_PRIVATE_DIR );
		} elseif ( wp_is_writable( dirname( ABSPATH ) ) || is_dir( dirname( ABSPATH ) . '/cbc-private' ) ) {
			$base = dirname( ABSPATH ) . '/cbc-private';
		} else {
			$base = wp_upload_dir( null, false )['basedir'] . '/cbc-private';
		}

		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
			chmod( $base, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $base . '/index.php', "<?php\n// Silence.\n" );
			file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" );
			// phpcs:enable
		}

		return $base . '/catalog-' . substr( hash_hmac( 'sha256', 'cbc-hub-catalog', wp_salt( 'auth' ) ), 0, 24 );
	}
}
