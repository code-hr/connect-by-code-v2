<?php
/**
 * The calls V1 made to the Connect by CODE. server, now answered in this shop (Local_Hub).
 *
 * Paths, answers and error codes stay as they were, so the screens and the import read them as
 * before; nothing leaves the shop and no token is needed.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Hub_Client {

	private const HEALTH_CACHE = 'cbc_hub_health';

	/**
	 * Background jobs' status, cached for a minute when they run and 15 s when they do not.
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

		$body = self::request( 'GET', '/v1/health' );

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
	 * @param array<string, mixed>|null $data    The request body.
	 * @param int                       $timeout Unused: the answer comes from this shop.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function request( string $method, string $path, ?array $data = null, int $timeout = 15 ) {
		unset( $timeout );

		return Local_Hub::handle( $method, $path, $data );
	}

	/**
	 * Files the hub served (images of a supplier that needs its own access). A failed one leaves no file.
	 *
	 * @param array<string, array{0: string, 1: string}> $downloads key => [path, file].
	 * @return array<string, true|\WP_Error> By the same keys.
	 */
	public static function download_many( array $downloads, int $timeout, int $max_bytes ): array {
		unset( $timeout, $max_bytes );

		$results = array();

		foreach ( $downloads as $key => [ $path, $file ] ) {
			$results[ $key ] = Local_Hub::download( $path, $file );
		}

		return $results;
	}
}
