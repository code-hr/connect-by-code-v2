<?php
/**
 * Supplier connections on the server: send credentials, read the check result.
 *
 * Certificate bytes stay on the server. The supplier page can show the saved fields again.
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
	 * Saved fields the supplier page can show again. Certificate bytes stay on the hub.
	 *
	 * @return array<string, string>
	 */
	public static function form( string $supplier ): array {
		$body = Hub_Client::request( 'GET', '/v1/connections/' . rawurlencode( $supplier ), null, 10 );

		if ( is_wp_error( $body ) || ! is_array( $body['form'] ?? null ) ) {
			return array();
		}

		$form = array();

		foreach ( $body['form'] as $key => $value ) {
			$key = sanitize_key( (string) $key );

			if ( '' === $key || ! is_scalar( $value ) ) {
				continue;
			}

			$text = wp_check_invalid_utf8( (string) $value );

			if ( '' !== $text && strlen( $text ) <= 2000 && ! str_contains( $text, 'BEGIN ' ) ) {
				$form[ $key ] = $text;
			}
		}

		return $form;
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
