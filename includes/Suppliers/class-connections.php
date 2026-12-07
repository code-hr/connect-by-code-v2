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
	public const SECRET_FIELDS = array( 'password', 'passphrase', 'token', 'sftp_password', 'link' );

	/**
	 * Saved fields for the page, without passwords, and the names of secrets that exist.
	 *
	 * @return array{fields: array<string, string>, saved: array<string, true>}
	 */
	public static function screen( string $supplier ): array {
		$body = Hub_Client::request( 'GET', '/v1/connections/' . rawurlencode( $supplier ), null, 10 );
		$form = array();
		$saved = array();

		if ( ! is_wp_error( $body ) && is_array( $body['form'] ?? null ) ) {
			foreach ( $body['form'] as $key => $value ) {
				$key = sanitize_key( (string) $key );

				if ( '' === $key || ! is_scalar( $value ) || in_array( $key, self::SECRET_FIELDS, true ) ) {
					continue;
				}

				$text = wp_check_invalid_utf8( (string) $value );

				if ( '' !== $text && strlen( $text ) <= 2000 && ! str_contains( $text, 'BEGIN ' ) ) {
					$form[ $key ] = $text;
				}
			}
		}

		$listed = ! is_wp_error( $body ) && is_array( $body['saved_secrets'] ?? null ) ? $body['saved_secrets'] : array();

		foreach ( $listed as $field ) {
			$field = sanitize_key( (string) $field );

			if ( in_array( $field, self::SECRET_FIELDS, true ) ) {
				$saved[ $field ] = true;
			}
		}

		return array(
			'fields' => $form,
			'saved'  => $saved,
		);
	}

	/**
	 * One saved secret. The caller has already checked the admin capability and nonce.
	 *
	 * @return string|\WP_Error
	 */
	public static function secret( string $supplier, string $field ) {
		if ( ! in_array( $field, self::SECRET_FIELDS, true ) ) {
			return new \WP_Error( 'secret', __( 'To polje nije lozinka.', 'connect-by-code' ) );
		}

		$body = Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier ) . '/secret', array( 'field' => $field ), 10 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$value = is_scalar( $body['value'] ?? null ) ? (string) $body['value'] : '';

		if ( '' === $value || str_contains( $value, 'BEGIN ' ) ) {
			return new \WP_Error( 'secret', __( 'Spremljena vrijednost nije dostupna.', 'connect-by-code' ) );
		}

		return $value;
	}

	public static function form( string $supplier ): array {
		return self::screen( $supplier )['fields'];
	}

	/**
	 * @param mixed $raw
	 * @return array{supplier: string, status: string, error: string, message: string, cert_expires_at: int, retry_at: int}
	 */
	private static function clean( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$status = (string) ( $raw['status'] ?? '' );

		$probe = is_array( $raw['probe'] ?? null ) ? $raw['probe'] : null;

		if ( is_array( $probe ) ) {
			$keys = array();

			foreach ( is_array( $probe['keys'] ?? null ) ? $probe['keys'] : array() as $key ) {
				$key = sanitize_key( (string) $key );

				if ( '' !== $key ) {
					$keys[] = $key;
				}
			}

			$guess = array();

			foreach ( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ) as $role ) {
				$guess[ $role ] = sanitize_key( (string) ( is_array( $probe['guess'] ?? null ) ? ( $probe['guess'][ $role ] ?? '' ) : '' ) );
			}

			$preview = array();

			foreach ( is_array( $probe['preview'] ?? null ) ? $probe['preview'] : array() as $item ) {
				if ( ! is_array( $item ) || count( $preview ) >= 80 ) {
					continue;
				}

				$key = sanitize_key( (string) ( $item['key'] ?? '' ) );

				if ( '' === $key ) {
					continue;
				}

				$preview[] = array(
					'key'   => $key,
					'value' => mb_substr( sanitize_text_field( (string) ( $item['value'] ?? '' ) ), 0, 320 ),
				);
			}

			$probe = array(
				'keys'    => $keys,
				'guess'   => $guess,
				'count'   => max( 0, (int) ( $probe['count'] ?? 0 ) ),
				'preview' => $preview,
				'source'  => mb_substr( wp_check_invalid_utf8( (string) ( $probe['source'] ?? '' ) ), 0, 42000 ),
			);
		}

		$map = array();

		foreach ( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ) as $role ) {
			$map[ $role ] = sanitize_key( (string) ( is_array( $raw['map'] ?? null ) ? ( $raw['map'][ $role ] ?? '' ) : '' ) );
		}

		return array(
			'supplier'        => sanitize_key( (string) ( $raw['supplier'] ?? '' ) ),
			'status'          => in_array( $status, self::STATUSES, true ) ? $status : 'failed',
			'error'           => sanitize_key( (string) ( $raw['error'] ?? '' ) ),
			'message'         => sanitize_text_field( (string) ( $raw['message'] ?? '' ) ),
			'progress'        => max( 0, min( 100, (int) ( $raw['progress'] ?? 0 ) ) ),
			'cert_expires_at' => max( 0, (int) ( $raw['cert_expires_at'] ?? 0 ) ),
			'retry_at'        => max( 0, (int) ( $raw['retry_at'] ?? 0 ) ),
			'sources_ready'   => ! empty( $raw['sources_ready'] ),
			'source_hold'     => sanitize_text_field( (string) ( $raw['source_hold'] ?? '' ) ),
			'mapped'          => ! empty( $raw['mapped'] ),
			'confirmed'       => is_array( $raw['map'] ?? null ),
			'label'           => sanitize_text_field( (string) ( $raw['label'] ?? '' ) ),
			'probe'           => $probe,
			'map'             => $map,
		);
	}
}
