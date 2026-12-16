<?php
/**
 * Client certificates for suppliers: read .p12 bundles and PEM files, write short-lived files for cURL.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use ConnectByCode\Vendor\phpseclib3\Crypt\RC2;
use ConnectByCode\Vendor\phpseclib3\Crypt\RC4;
use ConnectByCode\Vendor\phpseclib3\Crypt\TripleDES;
use ConnectByCode\Vendor\phpseclib3\File\ASN1;

defined( 'ABSPATH' ) || exit;

class Certificate {

	private const ENCRYPTED = '1.2.840.113549.1.7.6';

	private const KEY_BAG = '1.2.840.113549.1.12.10.1.1';

	private const SHROUDED_BAG = '1.2.840.113549.1.12.10.1.2';

	private const CERT_BAG = '1.2.840.113549.1.12.10.1.3';

	/**
	 * Client certificate, its private key without a password, and the CA chain.
	 * PHP with OpenSSL 3 cannot open older bundles (RC2, 3DES); those are read in PHP (legacy_p12()).
	 *
	 * @return array{cert: string, key: string, ca: string}
	 * @throws Supplier_Error
	 */
	public static function from_p12( string $binary, string $password ): array {
		$parts = array();

		if ( openssl_pkcs12_read( $binary, $parts, $password ) ) {
			$certs = array_merge( array( (string) ( $parts['cert'] ?? '' ) ), array_map( 'strval', (array) ( $parts['extracerts'] ?? array() ) ) );

			return self::bundle( $certs, (string) ( $parts['pkey'] ?? '' ) );
		}

		self::clear_errors();

		$pem = self::legacy_p12( $binary, $password );

		if ( '' === $pem ) {
			throw new Supplier_Error( 'cert_p12', '.p12 paket se ne može otvoriti. Provjeri datoteku i lozinku paketa.' );
		}

		$keys = self::blocks( $pem, '[A-Z ]*PRIVATE KEY' );

		return self::bundle( self::blocks( $pem, 'CERTIFICATE' ), $keys[0] ?? '' );
	}

	/**
	 * Separate client.pem, key.pem and an optional ca.pem, as the supplier hands them out.
	 *
	 * @return array{cert: string, key: string, ca: string}
	 * @throws Supplier_Error
	 */
	public static function from_pem( string $client, string $key, string $ca, string $password ): array {
		$certs = self::blocks( $client, 'CERTIFICATE' );

		if ( array() === $certs ) {
			throw new Supplier_Error( 'cert_client', 'client.pem ne sadrži certifikat.' );
		}

		$plain = self::plain_key( $key, $password );

		if ( ! openssl_x509_check_private_key( $certs[0], $plain ) ) {
			self::clear_errors();

			throw new Supplier_Error( 'cert_pair', 'client.pem i key.pem ne pripadaju istom certifikatu.' );
		}

		$extra = self::blocks( $ca, 'CERTIFICATE' );

		if ( '' !== trim( $ca ) && array() === $extra ) {
			throw new Supplier_Error( 'cert_ca', 'ca.pem ne sadrži CA certifikat.' );
		}

		$chain = array_merge( array_slice( $certs, 1 ), $extra );

		return array(
			'cert' => $certs[0],
			'key'  => $plain,
			'ca'   => implode( '', $chain ),
		);
	}

	/**
	 * Unix time when the certificate stops working, 0 when it cannot be read.
	 */
	public static function expires_at( string $cert ): int {
		$parsed = openssl_x509_parse( $cert );

		return is_array( $parsed ) ? (int) ( $parsed['validTo_time_t'] ?? 0 ) : 0;
	}

	/**
	 * Date as shown to Croatian users, e.g. 5. 3. 2027.
	 */
	public static function day( int $time ): string {
		return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( new \DateTimeZone( 'Europe/Zagreb' ) )->format( 'j. n. Y.' );
	}

	/**
	 * Files readable only by this process. Delete them with delete() right after the call.
	 *
	 * @param array<string, string> $credentials cert, key, ca.
	 * @return array{cert: string, key: string, ca: string} Paths; ca is empty without a chain.
	 */
	public static function write( array $credentials ): array {
		return array(
			'cert' => self::temp( (string) ( $credentials['cert'] ?? '' ) ),
			'key'  => self::temp( (string) ( $credentials['key'] ?? '' ) ),
			'ca'   => '' !== (string) ( $credentials['ca'] ?? '' ) ? self::temp( (string) $credentials['ca'] ) : '',
		);
	}

	/**
	 * @param array<string, string> $files
	 */
	public static function delete( array $files ): void {
		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Picks the certificate that belongs to the key. The others form the CA chain.
	 *
	 * @param list<string> $certs
	 * @return array{cert: string, key: string, ca: string}
	 * @throws Supplier_Error
	 */
	private static function bundle( array $certs, string $key ): array {
		if ( array() === self::blocks( $key, '[A-Z ]*PRIVATE KEY' ) ) {
			throw new Supplier_Error( 'cert_p12', '.p12 paket ne sadrži privatni ključ.' );
		}

		$client = '';
		$chain  = array();

		foreach ( $certs as $cert ) {
			$cert = self::blocks( $cert, 'CERTIFICATE' )[0] ?? '';

			if ( '' === $cert ) {
				continue;
			}

			if ( '' === $client && openssl_x509_check_private_key( $cert, $key ) ) {
				$client = $cert;
				continue;
			}

			$chain[] = $cert;
		}

		self::clear_errors();

		if ( '' === $client ) {
			throw new Supplier_Error( 'cert_p12', '.p12 paket ne sadrži certifikat za svoj privatni ključ.' );
		}

		return array(
			'cert' => $client,
			'key'  => self::blocks( $key, '[A-Z ]*PRIVATE KEY' )[0],
			'ca'   => implode( '', $chain ),
		);
	}

	/**
	 * @throws Supplier_Error
	 */
	private static function plain_key( string $key, string $password ): string {
		if ( array() === self::blocks( $key, '[A-Z ]*PRIVATE KEY' ) ) {
			throw new Supplier_Error( 'cert_key', 'key.pem ne sadrži privatni ključ.' );
		}

		$encrypted = str_contains( $key, 'ENCRYPTED' );

		if ( $encrypted && '' === $password ) {
			throw new Supplier_Error( 'cert_pin', 'key.pem je zaključan. Upiši njegovu lozinku.' );
		}

		$pkey  = openssl_pkey_get_private( $key, $password );
		$plain = '';

		if ( false !== $pkey && openssl_pkey_export( $pkey, $plain ) ) {
			self::clear_errors();

			return $plain;
		}

		self::clear_errors();

		$plain = self::legacy_key( $key, $password );

		if ( '' === $plain ) {
			throw new Supplier_Error( 'cert_pin', $encrypted ? 'Lozinka za key.pem nije točna.' : 'key.pem se ne može pročitati.' );
		}

		return $plain;
	}

	/**
	 * A .p12 bundle with the older ciphers (pbeWithSHAAnd… : RC2, 3DES, RC4) as PEM: its certificates and
	 * its private key without a password. Read with the bundled phpseclib, so no OpenSSL legacy provider and
	 * no program is needed.
	 *
	 * @return string PEM, empty when it cannot be read (a wrong password too).
	 */
	private static function legacy_p12( string $binary, string $password ): string {
		require_once CBC_PATH . 'vendor/autoload.php';

		try {
			$pfx  = self::children( ASN1::decodeBER( $binary )[0] ?? array() );
			$safe = ASN1::decodeBER( self::octets( self::explicit( self::children( $pfx[1] ?? array() )[1] ?? array() ) ) );
			$pem  = '';

			foreach ( self::children( $safe[0] ?? array() ) as $info ) {
				$parts = self::children( $info );
				$inner = self::explicit( $parts[1] ?? array() );

				if ( self::ENCRYPTED === ( $parts[0]['content'] ?? '' ) ) {
					$encrypted = self::children( self::children( $inner )[1] ?? array() );
					$content   = self::decrypt( $encrypted[1] ?? array(), self::octets( $encrypted[2] ?? array() ), $password );
				} else {
					$content = self::octets( $inner );
				}

				$bags = ASN1::decodeBER( $content );

				foreach ( self::children( $bags[0] ?? array() ) as $bag ) {
					$pem .= self::bag( $bag, $content, $password );
				}
			}
		} catch ( \Throwable $error ) {
			return '';
		}

		return str_contains( $pem, 'PRIVATE KEY' ) ? $pem : '';
	}

	/**
	 * A private key OpenSSL cannot read (older PEM or PKCS#8 encryption) without its password.
	 *
	 * @return string PEM, empty when it cannot be read.
	 */
	private static function legacy_key( string $key, string $password ): string {
		require_once CBC_PATH . 'vendor/autoload.php';

		try {
			$loaded = PublicKeyLoader::loadPrivateKey( $key, '' !== $password ? $password : false );

			return (string) $loaded->withPassword()->toString( 'PKCS8' );
		} catch ( \Throwable $error ) {
			return '';
		}
	}

	/**
	 * One safe bag as PEM: a certificate, or the private key (plain or shrouded).
	 *
	 * @param array<string, mixed> $bag
	 */
	private static function bag( array $bag, string $encoded, string $password ): string {
		$parts = self::children( $bag );
		$value = self::explicit( $parts[1] ?? array() );

		switch ( $parts[0]['content'] ?? '' ) {
			case self::CERT_BAG:
				$der = self::octets( self::explicit( self::children( $value )[1] ?? array() ) );

				return "-----BEGIN CERTIFICATE-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END CERTIFICATE-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

			case self::KEY_BAG:
			case self::SHROUDED_BAG:
				$der = substr( $encoded, (int) $value['start'], (int) $value['length'] );
				$key = PublicKeyLoader::loadPrivateKey( $der, self::SHROUDED_BAG === $parts[0]['content'] ? $password : false );

				return (string) $key->withPassword()->toString( 'PKCS8' ) . "\n";
		}

		return '';
	}

	/**
	 * Decrypts encryptedData with a PKCS#12 password-based cipher.
	 *
	 * @param array<string, mixed> $algorithm AlgorithmIdentifier node.
	 */
	private static function decrypt( array $algorithm, string $data, string $password ): string {
		$parts  = self::children( $algorithm );
		$params = self::children( $parts[1] ?? array() );
		$cipher = self::cipher( (string) ( $parts[0]['content'] ?? '' ) );

		$cipher->setPassword( $password, 'pkcs12', 'sha1', self::octets( $params[0] ?? array() ), (int) $params[1]['content']->toString() );

		return $cipher->decrypt( $data );
	}

	/**
	 * @return \ConnectByCode\Vendor\phpseclib3\Crypt\Common\SymmetricKey
	 */
	private static function cipher( string $oid ) {
		$ciphers = array(
			'1.2.840.113549.1.12.1.1' => array( RC4::class, 128 ),
			'1.2.840.113549.1.12.1.2' => array( RC4::class, 40 ),
			'1.2.840.113549.1.12.1.3' => array( TripleDES::class, 0 ),
			'1.2.840.113549.1.12.1.4' => array( TripleDES::class, 128 ),
			'1.2.840.113549.1.12.1.5' => array( RC2::class, 128 ),
			'1.2.840.113549.1.12.1.6' => array( RC2::class, 40 ),
		);

		if ( ! isset( $ciphers[ $oid ] ) ) {
			throw new \RuntimeException( 'Unsupported cipher.' );
		}

		[ $class, $bits ] = $ciphers[ $oid ];
		$cipher           = RC4::class === $class ? new RC4() : new $class( 'cbc' );

		if ( $bits > 0 ) {
			$cipher->setKeyLength( $bits );
		}

		return $cipher;
	}

	/**
	 * @param array<string, mixed> $node
	 * @return list<array<string, mixed>>
	 */
	private static function children( array $node ): array {
		return is_array( $node['content'] ?? null ) ? $node['content'] : array();
	}

	/**
	 * The value inside an explicit [0] tag.
	 *
	 * @param array<string, mixed> $node
	 * @return array<string, mixed>
	 */
	private static function explicit( array $node ): array {
		return self::children( $node )[0] ?? array();
	}

	/**
	 * An octet string's bytes, also when it arrives in parts (BER).
	 *
	 * @param array<string, mixed> $node
	 */
	private static function octets( array $node ): string {
		$content = $node['content'] ?? '';

		if ( is_string( $content ) ) {
			return $content;
		}

		if ( ! is_array( $content ) ) {
			throw new \RuntimeException( 'Not an octet string.' );
		}

		return implode( '', array_map( array( self::class, 'octets' ), $content ) );
	}

	/**
	 * PEM blocks with this label, each ending in a newline.
	 *
	 * @return list<string>
	 */
	private static function blocks( string $pem, string $label ): array {
		$pem = str_replace( array( "\r\n", "\r" ), "\n", $pem );

		preg_match_all( '/-----BEGIN (' . $label . ')-----\n.+?\n-----END \1-----/s', $pem, $matches );

		return array_map( static fn ( string $block ): string => $block . "\n", $matches[0] );
	}

	private static function temp( string $contents ): string {
		$file = Files::temp( 'cbc-cert' );

		file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $file;
	}

	private static function clear_errors(): void {
		while ( false !== openssl_error_string() ) {
			// OpenSSL keeps old errors in a queue; later checks must start clean.
		}
	}
}
