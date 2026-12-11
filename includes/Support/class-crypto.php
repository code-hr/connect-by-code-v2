<?php
/**
 * Encrypts values stored in options, and files chunk by chunk, with a key derived from the WordPress salts.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Crypto {

	private const CHUNK = 65536;

	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * Empty string when the value is damaged or the salts changed.
	 */
	public static function decrypt( string $encoded ): string {
		$raw = base64_decode( $encoded, true );

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}

		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);

		return false === $plain ? '' : $plain;
	}

	/** Encrypts a file of any size without holding it in memory. */
	public static function encrypt_file( string $from, string $to ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed files.
		$in  = fopen( $from, 'rb' );
		$out = fopen( $to, 'wb' );

		[ $state, $header ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( self::key() );
		fwrite( $out, $header );

		do {
			$chunk = (string) fread( $in, self::CHUNK );
			$tag   = feof( $in ) ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
			fwrite( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, $chunk, '', $tag ) );
		} while ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL !== $tag );

		fclose( $in );

		return fclose( $out );
		// phpcs:enable
	}

	/** False when the file is damaged, cut or was encrypted with other salts. */
	public static function decrypt_file( string $from, string $to ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed files.
		$in     = fopen( $from, 'rb' );
		$out    = fopen( $to, 'wb' );
		$header = (string) fread( $in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES );

		// Shorter than the header: not one of ours (sodium would throw).
		if ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES !== strlen( $header ) ) {
			fclose( $in );
			fclose( $out );

			return false;
		}

		$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, self::key() );
		$tag   = null;

		while ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL !== $tag && ! feof( $in ) ) {
			$part = sodium_crypto_secretstream_xchacha20poly1305_pull( $state, (string) fread( $in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ) );

			if ( false === $part ) {
				break;
			}

			[ $plain, $tag ] = $part;
			fwrite( $out, $plain );
		}

		fclose( $in );
		fclose( $out );

		return SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $tag;
		// phpcs:enable
	}

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}
}
