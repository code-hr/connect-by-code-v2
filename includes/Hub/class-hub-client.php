<?php
/**
 * HTTP calls from the shop to the Connect by CODE. server.
 *
 * Shops talk to hub.code.hr; CBC_HUB_URL in wp-config.php points a development
 * shop at another server. Once the license is connected, every call carries
 * the shop token.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Hub_Client {

	public const URL = 'https://hub.code.hr';

	private const HEALTH_CACHE = 'cbc_hub_health';

	public static function base_url(): string {
		return untrailingslashit( defined( 'CBC_HUB_URL' ) ? (string) CBC_HUB_URL : self::URL );
	}

	/**
	 * Server status, cached for a minute when up and 15 s when down.
	 *
	 * @return array{ok: bool, version: string, worker: bool, error: string}
	 */
	public static function health( bool $fresh = false ): array {
		$cached = $fresh ? false : get_transient( self::HEALTH_CACHE );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$health = array(
			'ok'      => false,
			'version' => '',
			'worker'  => false,
			'error'   => '',
		);

		$body = self::request( 'GET', '/v1/health', null, 3 );

		if ( is_wp_error( $body ) ) {
			$health['error'] = $body->get_error_message();
		} else {
			$health['ok']      = ! empty( $body['ok'] );
			$health['version'] = sanitize_text_field( (string) ( $body['version'] ?? '' ) );
			$health['worker']  = ! empty( $body['worker']['alive'] );
		}

		set_transient( self::HEALTH_CACHE, $health, $health['ok'] ? MINUTE_IN_SECONDS : 15 );

		return $health;
	}

	/**
	 * Error codes: hub_url, hub_offline, hub_status, or the server's own code
	 * from the response body (e.g. invalid, expired, token). The server's
	 * Croatian message, when it sends one, becomes the error message.
	 *
	 * @param array<string, mixed>|null $data JSON body for POST and PUT.
	 * @return array<string, mixed>|\WP_Error Decoded JSON body.
	 */
	public static function request( string $method, string $path, ?array $data = null, int $timeout = 15, array $headers = array() ) {
		$base = self::base_url();

		if ( '' === $base ) {
			return new \WP_Error( 'hub_url', __( 'Adresa servera nije postavljena (CBC_HUB_URL).', 'connect-by-code' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => self::headers( 'application/json' ) + $headers,
		);

		if ( null !== $data ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $data );
		}

		$response = wp_remote_request( $base . $path, $args );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'hub_offline', __( 'Server se ne javlja.', 'connect-by-code' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 && is_array( $body ) ) {
			return $body;
		}

		return self::failure( $code, $body );
	}

	/**
	 * One binary block. The body is not JSON and is not written to the log.
	 *
	 * @param array<string, string> $headers
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function binary( string $path, string $body, array $headers ) {
		$base = self::base_url();

		if ( '' === $base ) {
			return new \WP_Error( 'hub_url', __( 'Adresa servera nije postavljena (CBC_HUB_URL).', 'connect-by-code' ) );
		}

		$response = wp_remote_request(
			$base . $path,
			array(
				'method'  => 'PUT',
				'timeout' => 60,
				'headers' => self::headers( 'application/json' ) + $headers,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'hub_offline', __( 'Server se ne javlja.', 'connect-by-code' ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 && is_array( $decoded ) ) {
			return $decoded;
		}

		return self::failure( $code, $decoded );
	}

	/**
	 * Parallel GETs whose answers go straight into files, for files such as product images. WordPress has
	 * no parallel HTTP call of its own, so this uses the Requests library it ships.
	 * A failed download leaves no file; its error carries the same codes as request().
	 *
	 * @param array<string, array{0: string, 1: string}> $downloads key => [server path, file].
	 * @return array<string, true|\WP_Error> By the same keys.
	 */
	public static function download_many( array $downloads, int $timeout, int $max_bytes ): array {
		$base = self::base_url();

		if ( '' === $base ) {
			return array_map( static fn (): \WP_Error => new \WP_Error( 'hub_url', __( 'Adresa servera nije postavljena (CBC_HUB_URL).', 'connect-by-code' ) ), $downloads );
		}

		$requests = array();

		foreach ( $downloads as $key => [ $path, $file ] ) {
			$requests[ $key ] = array(
				'url'     => $base . $path,
				'headers' => self::headers( '*/*' ),
				'options' => array( 'filename' => $file ),
			);
		}

		$responses = \WpOrg\Requests\Requests::request_multiple(
			$requests,
			array(
				'timeout'         => $timeout,
				'connect_timeout' => min( 10, $timeout ),
				'max_bytes'       => $max_bytes,
				'redirects'       => 0,
				'useragent'       => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url( '/' ),
			)
		);

		$results = array();

		foreach ( $downloads as $key => [ , $file ] ) {
			$response = $responses[ $key ] ?? null;

			if ( $response instanceof \WpOrg\Requests\Response && 200 === (int) $response->status_code ) {
				$results[ $key ] = true;
				continue;
			}

			$body = null;

			if ( $response instanceof \WpOrg\Requests\Response ) {
				if ( is_file( $file ) && filesize( $file ) > 0 ) {
					$body = json_decode( (string) file_get_contents( $file, false, null, 0, 4096 ), true );
				}

				if ( ! is_array( $body ) && is_string( $response->body ) && '' !== $response->body ) {
					$body = json_decode( $response->body, true );
				}
			}

			wp_delete_file( $file );

			$results[ $key ] = $response instanceof \WpOrg\Requests\Response
				? self::failure( (int) $response->status_code, $body )
				: new \WP_Error( 'hub_offline', __( 'Server se ne javlja.', 'connect-by-code' ) );
		}

		return $results;
	}

	/**
	 * @return array<string, string>
	 */
	private static function headers( string $accept ): array {
		$headers = array(
			'Accept'       => $accept,
			'User-Agent'   => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url( '/' ),
			'X-Cbc-Fetch'  => '1',
			'Cache-Control' => 'no-store',
		);

		$token = License::token();

		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return $headers;
	}

	/**
	 * @param mixed $body Decoded JSON body of an error answer.
	 */
	private static function failure( int $code, $body ): \WP_Error {
		$error   = is_array( $body ) ? sanitize_key( (string) ( $body['error'] ?? '' ) ) : '';
		$message = is_array( $body ) ? sanitize_text_field( (string) ( $body['message'] ?? '' ) ) : '';

		return new \WP_Error(
			'' !== $error ? $error : 'hub_status',
			'' !== $message ? $message : sprintf(
				/* translators: %d: HTTP status code */
				__( 'Server je vratio grešku %d.', 'connect-by-code' ),
				$code
			),
			array( 'status' => $code )
		);
	}
}
