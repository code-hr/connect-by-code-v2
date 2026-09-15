<?php
/**
 * Encrypt and decrypt supplier secrets.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Crypto {

	private const CIPHER = 'aes-256-cbc';

	/**
	 * Encrypt a string for storage.
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}

		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv );

		if ( false === $cipher ) {
			return '';
		}

		return base64_encode( $iv . $cipher );
	}

	/**
	 * Decrypt a stored string.
	 */
	public static function decrypt( string $encoded ): string {
		if ( '' === $encoded ) {
			return '';
		}

		$raw = base64_decode( $encoded, true );

		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}

		$iv      = substr( $raw, 0, 16 );
		$cipher  = substr( $raw, 16 );
		$decoded = openssl_decrypt( $cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv );

		return false === $decoded ? '' : $decoded;
	}

	/**
	 * Encode an array as encrypted JSON.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function encrypt_array( array $data ): string {
		return self::encrypt( (string) wp_json_encode( $data ) );
	}

	/**
	 * Decode encrypted JSON back into an array.
	 *
	 * @return array<string, mixed>
	 */
	public static function decrypt_array( string $encoded ): array {
		$json = self::decrypt( $encoded );

		if ( '' === $json ) {
			return array();
		}

		$data = json_decode( $json, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Derive a key from WordPress salts.
	 */
	private static function key(): string {
		$auth_key  = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$auth_salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : '';

		return hash( 'sha256', $auth_key . $auth_salt, true );
	}
}
