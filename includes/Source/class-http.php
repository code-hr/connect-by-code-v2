<?php
/**
 * HTTP(S) transport. Credentials go in the URL (query parameters, token) through profile variables,
 * or in a Basic auth header. The response streams straight into a temporary file.
 *
 * SSRF: wp_safe_remote_get() refuses private and reserved addresses and unusual ports, on every
 * redirect too. Only outside production may a .local or localhost host be reached.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Http implements Source_Interface {

	/** Hard limit for one response, so a broken server cannot fill the disk. */
	private const MAX_BYTES = 1024 * 1024 * 1024;

	/**
	 * @param array $state Validators of the last fetch; a probe may cap it with max_bytes and timeout.
	 */
	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$url = $profile->expand( $source['url'], true );

		return self::get(
			$url,
			array(
				'max_bytes' => (int) ( $state['max_bytes'] ?? self::MAX_BYTES ),
				'timeout'   => (int) ( $state['timeout'] ?? $source['timeout'] ),
				'auth'      => $this->auth( $source['auth'], $profile ),
				'etag'      => (string) ( $state['etag'] ?? '' ),
				'modified'  => (string) ( $state['modified'] ?? '' ),
			)
		);
	}

	/**
	 * @param string $url  Full URL, variables already expanded.
	 * @param array  $args timeout, auth (header value), etag, modified, max_bytes (a longer body is cut),
	 *                     cert (client certificate: file of a PKCS#12 bundle and its pass), ca (CA file
	 *                     to verify the server with, instead of the public set).
	 */
	public static function get( string $url, array $args = array() ): Fetched {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return Fetched::refused( __( 'URL mora počinjati s http:// ili https://.', 'connect-by-code' ) );
		}

		// A streamed body is written as received, so ask for it uncompressed.
		$headers = array( 'Accept-Encoding' => 'identity' );

		if ( ! empty( $args['auth'] ) ) {
			$headers['Authorization'] = $args['auth'];
		}

		if ( ! empty( $args['etag'] ) ) {
			$headers['If-None-Match'] = $args['etag'];
		}

		if ( ! empty( $args['modified'] ) ) {
			$headers['If-Modified-Since'] = $args['modified'];
		}

		// wp_tempnam() lives in wp-admin: a background task (WP-Cron, Action Scheduler) has not loaded it.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = wp_tempnam( 'cbc-feed' );

		$cert = static function ( $handle ) use ( $args ): void {
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the WP HTTP API has no client certificate option.
			curl_setopt( $handle, CURLOPT_SSLCERT, $args['cert']['file'] );
			curl_setopt( $handle, CURLOPT_SSLCERTTYPE, 'P12' );
			curl_setopt( $handle, CURLOPT_SSLCERTPASSWD, $args['cert']['pass'] );
			// phpcs:enable
		};

		if ( ! empty( $args['cert'] ) ) {
			add_action( 'http_api_curl', $cert );
		}

		add_action( 'http_api_curl', array( Progress::class, 'curl' ) );
		add_filter( 'http_request_host_is_external', array( self::class, 'allow_dev_host' ), 10, 2 );
		add_filter( 'http_allowed_safe_ports', array( self::class, 'allow_dev_port' ), 10, 3 );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => (int) ( $args['timeout'] ?? 120 ),
				'redirection'         => 3,
				'stream'              => true,
				'decompress'          => false,
				'filename'            => $file,
				'limit_response_size' => (int) ( $args['max_bytes'] ?? self::MAX_BYTES ),
				'headers'             => $headers,
				'sslcertificates'     => empty( $args['ca'] ) ? self::ca_bundle() : $args['ca'],
				'user-agent'          => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url(),
			)
		);

		remove_filter( 'http_request_host_is_external', array( self::class, 'allow_dev_host' ), 10 );
		remove_filter( 'http_allowed_safe_ports', array( self::class, 'allow_dev_port' ), 10 );
		remove_action( 'http_api_curl', $cert );
		remove_action( 'http_api_curl', array( Progress::class, 'curl' ) );

		$fail = static function ( string $error ) use ( $file ): Fetched {
			wp_delete_file( $file );

			return Fetched::failed( Log::mask( $error ) );
		};

		if ( is_wp_error( $response ) ) {
			return $fail( $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $code ) {
			wp_delete_file( $file );

			return new Fetched( Fetched::NOT_MODIFIED );
		}

		if ( $code < 200 || $code >= 300 ) {
			/* translators: %d: HTTP status code */
			return $fail( sprintf( __( 'Dobavljač je vratio HTTP %d.', 'connect-by-code' ), $code ) );
		}

		clearstatcache( true, $file );

		if ( ! is_file( $file ) || 0 === filesize( $file ) ) {
			return $fail( __( 'Dobavljač je vratio prazan odgovor.', 'connect-by-code' ) );
		}

		return new Fetched(
			Fetched::OK,
			$file,
			true,
			'',
			(string) wp_remote_retrieve_header( $response, 'etag' ),
			(string) wp_remote_retrieve_header( $response, 'last-modified' )
		);
	}

	/**
	 * Reaching the developer's own .local sites, never in production.
	 *
	 * @param bool   $external Whether WordPress considers the host external.
	 * @param string $host     Host name.
	 */
	public static function allow_dev_host( $external, $host ) {
		if ( 'production' !== wp_get_environment_type() && preg_match( '/(^localhost|\.local)$/i', (string) $host ) ) {
			return true;
		}

		return $external;
	}

	/**
	 * Any port of the developer's own .local sites, never in production (WordPress allows 80, 443 and 8080).
	 *
	 * @param int[]  $ports Allowed ports.
	 * @param string $host  Host name.
	 * @param string $url   The URL asked for.
	 */
	public static function allow_dev_port( $ports, $host, $url = '' ) {
		if ( self::allow_dev_host( false, $host ) ) {
			$ports[] = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		}

		return $ports;
	}

	/**
	 * Certificate authorities that sign the suppliers' servers: WordPress's bundle unless a site needs its own.
	 */
	public static function ca_bundle(): string {
		return (string) apply_filters( 'cbc_ca_bundle', ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
	}

	private function auth( array $auth, Profile $profile ): string {
		if ( 'basic' !== ( $auth['type'] ?? '' ) ) {
			return '';
		}

		$user = $profile->expand( (string) ( $auth['user'] ?? '' ) );
		$pass = $profile->expand( (string) ( $auth['pass'] ?? '' ) );

		$header = base64_encode( $user . ':' . $pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic auth.

		Log::secret( $header );

		return 'Basic ' . $header;
	}
}
