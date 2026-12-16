<?php
/**
 * Encrypts values stored in options, and files chunk by chunk, with a key derived from the WordPress salts.
 *
 * Works on any host. Values: sodium's secretbox, from the sodium extension or, without it, from
 * WordPress's own sodium_compat (wp-includes/compat.php loads it), which reads and writes the same
 * bytes. Files: sodium's secretstream with the extension; without it, defuse/php-encryption
 * (vendor/README.md: AES-256-CTR and HMAC-SHA256 over OpenSSL, the whole file checked before any
 * of it is written out), because sodium_compat in plain PHP takes minutes for a feed of hundreds of
 * MB. Either file is read on any host (decrypt_file() knows them apart by their first bytes); a file
 * of the extension is read by sodium_compat where the extension is missing, slowly but the same.
 * Nothing is ever kept unencrypted and a damaged or cut file is never taken.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Vendor\Defuse\Crypto\Encoding;
use ConnectByCode\Vendor\Defuse\Crypto\Exception\CryptoException;
use ConnectByCode\Vendor\Defuse\Crypto\File;
use ConnectByCode\Vendor\Defuse\Crypto\Key;

defined( 'ABSPATH' ) || exit;

class Crypto {

	private const CHUNK = 65536;

	// libsodium's fixed sizes and tags, the same with the extension and with sodium_compat, which
	// leaves some of the constants out (SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE).
	private const NONCE       = 24; // secretbox nonce.
	private const HEADER      = 24; // secretstream header.
	private const ABYTES      = 17; // secretstream: added to each chunk.
	private const TAG_MESSAGE = 0;
	private const TAG_FINAL   = 3;

	/** How a file of defuse/php-encryption begins (its Core::CURRENT_VERSION). */
	private const DEFUSE = "\xDE\xF5\x02\x00";

	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( self::NONCE );

		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/**
	 * Empty string when the value is damaged or the salts changed.
	 */
	public static function decrypt( string $encoded ): string {
		$raw = base64_decode( $encoded, true );

		if ( false === $raw || strlen( $raw ) <= self::NONCE ) {
			return '';
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, self::NONCE ), substr( $raw, 0, self::NONCE ), self::key() );
		} catch ( \Throwable $e ) {
			$plain = false;
		}

		return false === $plain ? '' : $plain;
	}

	/**
	 * The files are encrypted by the sodium extension; false: by defuse/php-encryption (or sodium_compat
	 * without OpenSSL). The function itself must be the extension's: a host may load the extension and
	 * disable its functions (disable_functions), and then sodium_compat stands in for them.
	 */
	public static function native(): bool {
		static $native = null;

		if ( null === $native ) {
			$native = extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' )
				&& ( new \ReflectionFunction( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' ) )->isInternal();
		}

		return $native;
	}

	/** Encrypts a file of any size without holding it in memory. */
	public static function encrypt_file( string $from, string $to ): bool {
		if ( ! self::native() && extension_loaded( 'openssl' ) ) {
			return self::defuse( $from, $to, true );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed files.
		$in  = fopen( $from, 'rb' );
		$out = fopen( $to, 'wb' );

		[ $state, $header ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( self::key() );
		fwrite( $out, $header );

		do {
			$chunk = (string) fread( $in, self::CHUNK );
			$tag   = feof( $in ) ? self::TAG_FINAL : self::TAG_MESSAGE;
			fwrite( $out, sodium_crypto_secretstream_xchacha20poly1305_push( $state, $chunk, '', $tag ) );
		} while ( self::TAG_FINAL !== $tag );

		fclose( $in );

		return fclose( $out );
		// phpcs:enable
	}

	/** False when the file is damaged, cut or was encrypted with other salts. */
	public static function decrypt_file( string $from, string $to ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed files.
		$in     = fopen( $from, 'rb' );
		$header = (string) fread( $in, self::HEADER );

		// A random secretstream header begins like a defuse file once in 2^32: then it is tried as both.
		if ( str_starts_with( $header, self::DEFUSE ) && extension_loaded( 'openssl' ) && self::defuse( $from, $to, false ) ) {
			fclose( $in );

			return true;
		}

		$out = fopen( $to, 'wb' );

		// Shorter than the header: not one of ours (sodium would throw).
		if ( self::HEADER !== strlen( $header ) ) {
			fclose( $in );
			fclose( $out );
			wp_delete_file( $to );

			return false;
		}

		$tag = null;

		try {
			$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, self::key() );

			while ( self::TAG_FINAL !== $tag && ! feof( $in ) ) {
				$part = sodium_crypto_secretstream_xchacha20poly1305_pull( $state, (string) fread( $in, self::CHUNK + self::ABYTES ) );

				if ( false === $part ) {
					break;
				}

				[ $plain, $tag ] = $part;
				fwrite( $out, $plain );
			}
		} catch ( \Throwable $e ) {
			$tag = null;
		}

		fclose( $in );
		fclose( $out );

		// Nothing of a refused file stays behind (verified chunks before the damage, or defuse's empty file).
		if ( self::TAG_FINAL !== $tag ) {
			wp_delete_file( $to );

			return false;
		}

		return true;
		// phpcs:enable
	}

	/** A file through defuse/php-encryption with its own key (derived from ours, never the same bytes). */
	private static function defuse( string $from, string $to, bool $encrypt ): bool {
		require_once CBC_PATH . 'vendor/autoload.php';

		try {
			$key = Key::loadFromAsciiSafeString( Encoding::saveBytesToChecksummedAsciiSafeString( Key::KEY_CURRENT_VERSION, hash_hmac( 'sha256', 'connect-by-code|file|defuse', self::key(), true ) ) );

			if ( $encrypt ) {
				File::encryptFile( $from, $to, $key );
			} else {
				File::decryptFile( $from, $to, $key );
			}

			return true;
		} catch ( CryptoException $e ) {
			return false;
		}
	}

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}
}
