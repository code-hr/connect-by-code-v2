<?php
/**
 * Minimal cURL wrapper for connection tests.
 *
 * Downloads go to a temp file so large supplier feeds never sit in memory.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Http {

	public const DEFAULT_TIMEOUT = 60;

	/**
	 * Working directory inside uploads, protected from listing.
	 *
	 * @return string|\WP_Error
	 */
	public static function temp_dir() {
		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return new \WP_Error( 'cbc_http_uploads', (string) $uploads['error'] );
		}

		$dir = trailingslashit( $uploads['basedir'] ) . 'connect-by-code';

		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'cbc_http_uploads', __( 'Radna mapa nije stvorena.', 'connect-by-code' ) );
		}

		$index = $dir . '/index.php';

		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}

	/**
	 * Fetch a URL and return the body as a string.
	 *
	 * @param array<string, mixed> $args timeout, headers, body, curl.
	 * @return string|\WP_Error
	 */
	public static function get( string $url, array $args = array() ) {
		$path = self::download( $url, $args );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$body = (string) file_get_contents( $path );
		wp_delete_file( $path );

		return $body;
	}

	/**
	 * Fetch a URL straight into a temp file.
	 *
	 * @param array<string, mixed> $args timeout, headers, body, curl, accept.
	 * @return string|\WP_Error Path to the downloaded file.
	 */
	public static function download( string $url, array $args = array() ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return new \WP_Error( 'cbc_http_curl', __( 'PHP cURL ekstenzija nije dostupna.', 'connect-by-code' ) );
		}

		$dir = self::temp_dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$path   = $dir . '/cbc-dl-' . wp_generate_password( 12, false, false ) . '.tmp';
		$handle = fopen( $path, 'wb' );

		if ( ! $handle ) {
			return new \WP_Error( 'cbc_http_temp', __( 'Privremena datoteka nije stvorena.', 'connect-by-code' ) );
		}

		$curl = curl_init( $url );

		if ( false === $curl ) {
			fclose( $handle );
			wp_delete_file( $path );

			return new \WP_Error( 'cbc_http_curl', __( 'cURL sesija nije stvorena.', 'connect-by-code' ) );
		}

		$headers = array();

		foreach ( (array) ( $args['headers'] ?? array() ) as $name => $value ) {
			$headers[] = $name . ': ' . $value;
		}

		$status = 0;

		$options = array(
			CURLOPT_FILE           => $handle,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			CURLOPT_TIMEOUT        => max( 5, (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ) ),
			CURLOPT_CONNECTTIMEOUT => 20,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_HEADERFUNCTION => static function ( $ch, string $header ) use ( &$status ): int {
				if ( preg_match( '/^HTTP\/\d+(?:\.\d+)?\s+(\d+)/', $header, $m ) ) {
					$status = (int) $m[1];
				}

				return strlen( $header );
			},
		);

		$body = (string) ( $args['body'] ?? '' );

		if ( '' !== $body ) {
			$options[ CURLOPT_POST ]       = true;
			$options[ CURLOPT_POSTFIELDS ] = $body;
		}

		// Per-request SSL options (MSAN mTLS).
		foreach ( (array) ( $args['curl'] ?? array() ) as $option => $value ) {
			$options[ (int) $option ] = $value;
		}

		curl_setopt_array( $curl, $options );

		$ok    = curl_exec( $curl );
		$error = curl_error( $curl );
		$errno = curl_errno( $curl );

		curl_close( $curl );
		fclose( $handle );

		if ( false === $ok ) {
			wp_delete_file( $path );

			return new \WP_Error(
				'cbc_http_curl',
				sprintf(
					/* translators: 1: cURL error number, 2: cURL error message */
					__( 'Veza nije uspostavljena (cURL %1$d): %2$s', 'connect-by-code' ),
					$errno,
					$error
				)
			);
		}

		if ( $status >= 400 ) {
			wp_delete_file( $path );

			return new \WP_Error(
				'cbc_http_status',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Server je vratio HTTP %d.', 'connect-by-code' ),
					$status
				)
			);
		}

		if ( ! is_file( $path ) || filesize( $path ) === 0 ) {
			wp_delete_file( $path );

			return new \WP_Error( 'cbc_http_empty', __( 'Server je vratio prazan odgovor.', 'connect-by-code' ) );
		}

		return $path;
	}

	/**
	 * Case-insensitive search through a file without loading it whole.
	 */
	public static function file_contains( string $path, string $needle ): bool {
		if ( ! is_file( $path ) || '' === $needle ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return false;
		}

		$keep = max( 1, strlen( $needle ) - 1 );
		$tail = '';

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 );

			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}

			$hay = $tail . $chunk;

			if ( false !== stripos( $hay, $needle ) ) {
				fclose( $handle );

				return true;
			}

			$tail = substr( $hay, -$keep );
		}

		fclose( $handle );

		return false;
	}

	/**
	 * Read the first bytes of a file — enough to sniff a response shape.
	 */
	public static function peek( string $path, int $bytes = 8192 ): string {
		if ( ! is_file( $path ) ) {
			return '';
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return '';
		}

		$chunk = fread( $handle, max( 1, $bytes ) );
		fclose( $handle );

		return is_string( $chunk ) ? $chunk : '';
	}
}
