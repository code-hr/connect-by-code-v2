<?php
/**
 * Sealed migration file. Same construction in the V1 exporter and the V2 importer.
 *
 * Layout: ASCII magic "CBC-MIG1" (8 bytes), then a libsodium secretbox (24-byte nonce, then
 * ciphertext and MAC). The key is sha256(auth salt, a fixed domain string, the format version):
 * it is the WordPress installation's own salt, so the file opens after a plugin upgrade on the
 * same site and nowhere else. The host is inside the authenticated plaintext; a copy opened
 * with the same salt on another domain is refused. There is no separate password.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

defined( 'ABSPATH' ) || exit;

class Bundle {

	public const FORMAT = 1;

	public const MAGIC = 'CBC-MIG1';

	public static function key( string $auth_salt ): string {
		return hash( 'sha256', $auth_salt . "\0cbc-v1-migration\0" . self::FORMAT, true );
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function seal( array $payload, string $key ): string {
		self::key_length( $key );
		$payload['format'] = self::FORMAT;
		$json               = json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $json ) ) {
			throw new \InvalidArgumentException( 'bundle' );
		}

		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return self::MAGIC . $nonce . sodium_crypto_secretbox( $json, $nonce, $key );
	}

	/**
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException format, integrity or host.
	 */
	public static function open( string $bytes, string $key, string $host ): array {
		self::key_length( $key );

		if ( strlen( $bytes ) < 8 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES || ! str_starts_with( $bytes, self::MAGIC ) ) {
			throw new \InvalidArgumentException( 'format' );
		}

		$nonce = substr( $bytes, 8, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $bytes, 8 + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, $key );

		if ( ! is_string( $plain ) ) {
			throw new \InvalidArgumentException( 'integrity' );
		}

		$data = json_decode( $plain, true );

		if ( ! is_array( $data ) || self::FORMAT !== (int) ( $data['format'] ?? 0 ) ) {
			throw new \InvalidArgumentException( 'format' );
		}

		if ( self::host( (string) ( $data['host'] ?? '' ) ) !== self::host( $host ) ) {
			throw new \InvalidArgumentException( 'host' );
		}

		foreach ( array( 'token', 'hub_token', 'secret' ) as $forbidden ) {
			if ( array_key_exists( $forbidden, $data ) ) {
				throw new \InvalidArgumentException( 'token' );
			}
		}

		return $data;
	}

	public static function host( string $value ): string {
		$host = (string) wp_parse_url( $value, PHP_URL_HOST );

		if ( '' === $host ) {
			$host = $value;
		}

		$host = strtolower( $host );

		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return rtrim( $host, '.' );
	}

	private static function key_length( string $key ): void {
		if ( SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== strlen( $key ) ) {
			throw new \InvalidArgumentException( 'key' );
		}
	}
}
