<?php
/**
 * Supplier connections on the server: send credentials, read the check result.
 *
 * Credentials stay on the server. The shop keeps nothing but the answer.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Hub\Hub_Client;

defined( 'ABSPATH' ) || exit;

class Connections {

	private const STATUSES = array( 'checking', 'connected', 'failed' );

	/**
	 * The server answers at once with status checking and runs the check in its worker.
	 *
	 * @param array<string, string> $credentials
	 * @return array{supplier: string, status: string, error: string, message: string, cert_expires_at: int}|\WP_Error
	 */
	public static function connect( string $supplier, array $credentials ) {
		$body = Hub_Client::request(
			'POST',
			'/v1/connections',
			array(
				'supplier'    => $supplier,
				'credentials' => $credentials,
			),
			30
		);

		return is_wp_error( $body ) ? $body : self::clean( $body['connection'] ?? array() );
	}

	/**
	 * @return array{supplier: string, status: string, error: string, message: string, cert_expires_at: int}|\WP_Error
	 */
	public static function status( string $supplier ) {
		$body = Hub_Client::request( 'GET', '/v1/connections/' . rawurlencode( $supplier ), null, 10 );

		return is_wp_error( $body ) ? $body : self::clean( $body['connection'] ?? array() );
	}

	/**
	 * @param mixed $raw
	 * @return array{supplier: string, status: string, error: string, message: string, cert_expires_at: int, retry_at: int}
	 */
	private static function clean( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$status = (string) ( $raw['status'] ?? '' );

		return array(
			'supplier'        => sanitize_key( (string) ( $raw['supplier'] ?? '' ) ),
			'status'          => in_array( $status, self::STATUSES, true ) ? $status : 'failed',
			'error'           => sanitize_key( (string) ( $raw['error'] ?? '' ) ),
			'message'         => sanitize_text_field( (string) ( $raw['message'] ?? '' ) ),
			'cert_expires_at' => max( 0, (int) ( $raw['cert_expires_at'] ?? 0 ) ),
			'retry_at'        => max( 0, (int) ( $raw['retry_at'] ?? 0 ) ),
		);
	}
}
