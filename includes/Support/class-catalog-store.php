<?php
/**
 * Disk cache for supplier catalog XML.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Catalog_Store {

	/**
	 * @return string|\WP_Error
	 */
	public static function dir() {
		$dir = Http::temp_dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$htaccess = $dir . '/.htaccess';

		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Deny from all\n" );
		}

		return $dir;
	}

	/**
	 * Stable path for one supplier catalog file.
	 *
	 * @return string|\WP_Error
	 */
	public static function path( string $slug, string $fingerprint, string $ext = 'xml' ) {
		$dir = self::dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$slug        = sanitize_key( $slug );
		$fingerprint = preg_replace( '/[^a-f0-9]/', '', strtolower( $fingerprint ) ) ?? '';
		$fingerprint = substr( $fingerprint, 0, 16 );
		$ext         = preg_replace( '/[^a-z0-9]/', '', strtolower( $ext ) ) ?? 'xml';

		if ( '' === $slug || '' === $fingerprint ) {
			return new \WP_Error( 'cbc_catalog_path', __( 'Put kataloga nije valjan.', 'connect-by-code' ) );
		}

		return $dir . '/' . $slug . '-' . $fingerprint . '.' . $ext;
	}

	/**
	 * Extract the first matching entry from a zip into $dest.
	 *
	 * @return string|\WP_Error
	 */
	public static function unzip_first( string $zip, string $dest, string $pattern = '/\.(txt|xml)$/i' ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'cbc_zip', __( 'ZipArchive nije dostupan na serveru.', 'connect-by-code' ) );
		}

		if ( ! is_file( $zip ) || filesize( $zip ) < 32 ) {
			return new \WP_Error( 'cbc_zip', __( 'Zip datoteka je prazna.', 'connect-by-code' ) );
		}

		$archive = new \ZipArchive();

		if ( true !== $archive->open( $zip ) ) {
			return new \WP_Error( 'cbc_zip', __( 'Zip datoteka se ne može otvoriti.', 'connect-by-code' ) );
		}

		$picked = '';

		for ( $i = 0; $i < $archive->numFiles; $i++ ) {
			$name = (string) $archive->getNameIndex( $i );

			if ( '' === $name || str_ends_with( $name, '/' ) ) {
				continue;
			}

			if ( preg_match( $pattern, $name ) ) {
				$picked = $name;
				break;
			}
		}

		if ( '' === $picked ) {
			$archive->close();

			return new \WP_Error( 'cbc_zip', __( 'U zipu nema očekivane datoteke.', 'connect-by-code' ) );
		}

		$stream = $archive->getStream( $picked );

		if ( ! $stream ) {
			$archive->close();

			return new \WP_Error( 'cbc_zip', __( 'Stavka iz zipa se ne može pročitati.', 'connect-by-code' ) );
		}

		$out = fopen( $dest, 'wb' );

		if ( ! $out ) {
			fclose( $stream );
			$archive->close();

			return new \WP_Error( 'cbc_zip', __( 'Lokalna datoteka nije stvorena.', 'connect-by-code' ) );
		}

		stream_copy_to_stream( $stream, $out );
		fclose( $stream );
		fclose( $out );
		$archive->close();

		return is_file( $dest ) && filesize( $dest ) > 0
			? $dest
			: new \WP_Error( 'cbc_zip', __( 'Raspackirana datoteka je prazna.', 'connect-by-code' ) );
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	public static function fingerprint( string $slug, array $credentials ): string {
		unset( $credentials['cookie'], $credentials['_progress'], $credentials['_sync_id'], $credentials['_sync_type'] );
		ksort( $credentials );

		foreach ( $credentials as $key => $value ) {
			if ( is_string( $value ) && strlen( $value ) > 128 ) {
				$credentials[ $key ] = hash( 'sha256', $value );
			}
		}

		return substr( hash( 'sha256', $slug . '|' . (string) wp_json_encode( $credentials ) ), 0, 16 );
	}

	/**
	 * @param array<string, mixed> $index
	 */
	public static function remember_index( string $slug, array $credentials, array $index ): void {
		set_transient(
			'cbc_idx_' . $slug . '_' . self::fingerprint( $slug, $credentials ),
			$index,
			2 * HOUR_IN_SECONDS
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|null
	 */
	public static function recall_index( string $slug, array $credentials ): ?array {
		$stored = get_transient( 'cbc_idx_' . $slug . '_' . self::fingerprint( $slug, $credentials ) );

		return is_array( $stored ) && isset( $stored['categories'] ) ? $stored : null;
	}

	/**
	 * Drop a remembered index so the next fetch is not served from cache.
	 *
	 * @param array<string, mixed> $credentials
	 */
	public static function forget_index( string $slug, array $credentials ): void {
		delete_transient( 'cbc_idx_' . $slug . '_' . self::fingerprint( $slug, $credentials ) );
	}

	/**
	 * Drop this slug's catalog files only once they are older than one hour.
	 * A supplier deleted inside that hour can be prepared again from disk.
	 *
	 * @return int Files still kept.
	 */
	public static function purge_expired_slug( string $slug ): int {
		$slug = sanitize_key( $slug );
		$dir  = self::dir();
		$kept = 0;

		if ( '' === $slug || is_wp_error( $dir ) || ! is_dir( $dir ) ) {
			return 0;
		}

		$matches = glob( trailingslashit( $dir ) . $slug . '-*' );

		foreach ( is_array( $matches ) ? $matches : array() as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				continue;
			}

			$mtime = filemtime( $file );

			if ( false !== $mtime && ( time() - (int) $mtime ) >= HOUR_IN_SECONDS ) {
				wp_delete_file( $file );
				continue;
			}

			++$kept;
		}

		return $kept;
	}

	/**
	 * Remove cached catalog files and index transients for one supplier slug.
	 *
	 * @param array<string, mixed> $catalog_meta
	 */
	public static function purge_slug( string $slug, array $catalog_meta = array() ): void {
		$slug = sanitize_key( $slug );

		if ( '' === $slug ) {
			return;
		}

		$dir = self::dir();

		if ( ! is_wp_error( $dir ) && is_dir( $dir ) ) {
			$matches = glob( trailingslashit( $dir ) . $slug . '-*' );

			foreach ( is_array( $matches ) ? $matches : array() as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}

		foreach ( array( 'cache_file', 'products_file', 'price_file', 'cnet_file', 'content_file', 'avail_file' ) as $key ) {
			$path = (string) ( $catalog_meta[ $key ] ?? '' );

			if ( '' !== $path && is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		global $wpdb;

		$like         = $wpdb->esc_like( '_transient_cbc_idx_' . $slug . '_' ) . '%';
		$timeout_like = $wpdb->esc_like( '_transient_timeout_cbc_idx_' . $slug . '_' ) . '%';

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$like,
				$timeout_like
			)
		);
	}

	/**
	 * Bytes used by cached catalog files (skips index.php / .htaccess).
	 */
	public static function usage_bytes(): int {
		$dir = self::dir();

		if ( is_wp_error( $dir ) || ! is_dir( $dir ) ) {
			return 0;
		}

		$bytes = 0;
		$skip  = array( 'index.php', '.htaccess' );
		$files = glob( trailingslashit( $dir ) . '*' );

		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( ! is_string( $file ) || ! is_file( $file ) ) {
				continue;
			}

			if ( in_array( basename( $file ), $skip, true ) ) {
				continue;
			}

			$size = filesize( $file );
			$bytes += false === $size ? 0 : (int) $size;
		}

		return $bytes;
	}
}
