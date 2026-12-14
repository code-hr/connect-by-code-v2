<?php
/**
 * Client certificates (MSAN): a .p12/.pfx or PEM files (key, client certificate, CA chain) are told
 * apart by content and stored the same way: encrypted, outside the public web folder where the host
 * allows it, as one PKCS#12 bundle whose extra certificates are the CA chain. A profile variable of
 * type "certificate" holds only the file name; the bundle is decrypted into a private temp file for
 * one request and deleted right after.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Certs {

	public const MAX_BYTES = 64 * 1024;

	/** Warn this long before the certificate expires. */
	public const WARN = 30 * DAY_IN_SECONDS;

	private const NAME = '/^cert-[a-z0-9]{24}\.bin$/';

	/**
	 * CBC_PRIVATE_DIR, else a folder next to the WordPress folder, else one in uploads that the web
	 * server is told to refuse (the bundle is encrypted either way). Made only when a certificate is stored.
	 */
	public static function dir( bool $create = false ): string {
		if ( defined( 'CBC_PRIVATE_DIR' ) ) {
			$dir = untrailingslashit( (string) CBC_PRIVATE_DIR );
		} elseif ( wp_is_writable( dirname( ABSPATH ) ) || is_dir( dirname( ABSPATH ) . '/cbc-private' ) ) {
			$dir = dirname( ABSPATH ) . '/cbc-private';
		} else {
			$dir = wp_upload_dir( null, false )['basedir'] . '/cbc-private';
		}

		if ( $create && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
			// phpcs:enable
		}

		return $dir;
	}

	/**
	 * Checks uploaded files (one .p12/.pfx, or PEM files in any split) with the PIN or key password
	 * and stores them as one bundle.
	 *
	 * @param string[] $files Contents of the uploaded files.
	 * @return string File name for the profile variable.
	 * @throws \InvalidArgumentException When it cannot be used.
	 */
	public static function store( array $files, string $pin ): string {
		$p12 = self::bundle( $files, $pin );
		$end = self::expires( $p12, $pin );

		if ( $end < time() ) {
			/* translators: %s: date */
			self::fail( sprintf( __( 'Certifikat je istekao %s.', 'connect-by-code' ), wp_date( 'j.n.Y.', $end ) ) );
		}

		$name = 'cert-' . strtolower( wp_generate_password( 24, false ) ) . '.bin';
		$file = self::dir( true ) . '/' . $name;

		if ( false === file_put_contents( $file, Crypto::encrypt( $p12 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::fail( __( 'Certifikat se ne može spremiti: mapa za certifikate nije zapisiva.', 'connect-by-code' ) );
		}

		chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		return $name;
	}

	/**
	 * Stores uploaded certificates of a profile and puts their file names in place of the uploads.
	 *
	 * @param array $data   Profile JSON, decoded.
	 * @param array $values Variable values (the PIN among them; a missing one is read from $stored).
	 * @param array $raw    Uploaded file contents by variable name, a list for each.
	 * @param array $stored Values stored before.
	 * @return array Values with each certificate variable set to its new file name.
	 * @throws \InvalidArgumentException When a certificate cannot be used.
	 */
	public static function accept( array $data, array $values, array $raw, array $stored = array() ): array {
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$file = trim( (string) ( $source['cert']['file'] ?? '' ), '{}' );
			$pin  = trim( (string) ( $source['cert']['pin'] ?? '' ), '{}' );

			if ( '' !== $file && array_filter( (array) ( $raw[ $file ] ?? array() ), 'strlen' ) && ! self::is_name( (string) ( $values[ $file ] ?? '' ) ) ) {
				$values[ $file ] = self::store( (array) $raw[ $file ], (string) ( $values[ $pin ] ?? $stored[ $pin ] ?? '' ) );
			}
		}

		return $values;
	}

	/**
	 * The bundle decrypted into a temp file only this process reads; the caller deletes it.
	 *
	 * @return string Path, or '' when the certificate is missing or cannot be decrypted.
	 */
	public static function open( string $name ): string {
		$p12 = self::read( $name );

		if ( '' === $p12 ) {
			return '';
		}

		return self::temp( $p12 );
	}

	/**
	 * The CA chain stored with the certificate, added to the public CA set, in a temp file the caller
	 * deletes: the supplier's own CA (MSAN) is trusted only for its requests.
	 *
	 * @return string Path, or '' when there is no chain.
	 */
	public static function trust( string $name, string $pin ): string {
		$parts = array();

		if ( ! openssl_pkcs12_read( self::read( $name ), $parts, $pin ) || empty( $parts['extracerts'] ) ) {
			return '';
		}

		return self::temp( (string) file_get_contents( Http::ca_bundle() ) . "\n" . implode( "\n", $parts['extracerts'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/** Expiry as a timestamp; 0 when the certificate cannot be read. */
	public static function expiry( string $name, string $pin ): int {
		$p12 = self::read( $name );

		return '' === $p12 ? 0 : self::expires( $p12, $pin );
	}

	public static function delete( string $name ): void {
		if ( preg_match( self::NAME, $name ) ) {
			wp_delete_file( self::dir() . '/' . $name );
		}
	}

	public static function is_name( string $value ): bool {
		return 1 === preg_match( self::NAME, $value );
	}

	/**
	 * Deletes certificates older than a day that no profile uses (a wizard left halfway).
	 *
	 * @param string[] $used File names the profiles hold.
	 */
	public static function sweep( array $used ): int {
		$deleted = 0;

		foreach ( (array) glob( self::dir() . '/cert-*.bin' ) as $file ) {
			if ( ! in_array( basename( $file ), $used, true ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
				++$deleted;
			}
		}

		return $deleted;
	}

	private static function read( string $name ): string {
		$file = self::dir() . '/' . $name;

		if ( ! preg_match( self::NAME, $name ) || ! is_readable( $file ) ) {
			return '';
		}

		return Crypto::decrypt( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/** Decrypted contents in a temp file only this process reads. */
	private static function temp( string $contents ): string {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = wp_tempnam( 'cbc-cert' );
		chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $file;
	}

	/**
	 * One PKCS#12 bundle, encrypted with the PIN, from a .p12/.pfx or from PEM blocks: the private key,
	 * the certificate that matches it, and every other certificate as the CA chain.
	 */
	private static function bundle( array $files, string $pin ): string {
		if ( ! function_exists( 'openssl_pkcs12_read' ) ) {
			self::fail( __( 'Hosting nema PHP ekstenziju OpenSSL, pa ne može koristiti certifikat.', 'connect-by-code' ) );
		}

		$files = array_filter( array_map( 'strval', $files ), 'strlen' );

		if ( ! $files || max( array_map( 'strlen', $files ) ) > self::MAX_BYTES ) {
			self::fail( __( 'Odaberi datoteku certifikata (.p12, .pfx ili .pem, najviše 64 KB po datoteci).', 'connect-by-code' ) );
		}

		$pem = implode( "\n", array_filter( $files, static fn( $f ) => str_contains( $f, '-----BEGIN' ) ) );
		$p12 = array_values( array_filter( $files, static fn( $f ) => ! str_contains( $f, '-----BEGIN' ) ) );

		preg_match_all( '/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $certs );
		preg_match_all( '/-----BEGIN ((?:ENCRYPTED |RSA |EC |DSA )?PRIVATE KEY)-----.+?-----END \1-----/s', $pem, $keys );
		$certs = $certs[0];

		if ( count( $p12 ) > 1 ) {
			self::fail( __( 'Učitaj samo jednu .p12/.pfx datoteku.', 'connect-by-code' ) );
		}

		if ( $p12 ) {
			[ $cert, $key, $chain ] = self::p12( $p12[0], $pin );
			$chain                  = array_merge( $chain, $certs );
		} else {
			[ $cert, $key ] = self::pair( $keys[0], $certs, $pin );
			$chain          = $certs;
		}

		// The CA chain: every other certificate, each once.
		$own   = openssl_x509_fingerprint( $cert, 'sha256' );
		$extra = array();

		foreach ( $chain as $ca ) {
			$print = openssl_x509_read( $ca ) ? openssl_x509_fingerprint( $ca, 'sha256' ) : '';

			if ( '' !== $print && $own !== $print ) {
				$extra[ $print ] = $ca;
			}
		}

		if ( ! openssl_pkcs12_export( $cert, $out, $key, $pin, array( 'extracerts' => array_values( $extra ) ) ) ) {
			self::fail( __( 'Certifikat se ne može pripremiti za spremanje.', 'connect-by-code' ) );
		}

		return $out;
	}

	/**
	 * @return array Certificate, private key and CA chain of a .p12/.pfx.
	 */
	private static function p12( string $raw, string $pin ): array {
		$parts = array();

		while ( openssl_error_string() ) {
			// Errors of earlier calls stay queued; only this read's count.
		}

		if ( ! openssl_pkcs12_read( $raw, $parts, $pin ) ) {
			$why = '';

			while ( $error = openssl_error_string() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$why .= $error;
			}

			self::fail(
				str_contains( strtolower( $why ), 'unsupported' )
					? __( 'Certifikat koristi zastarjelo šifriranje koje OpenSSL na ovom hostingu ne podržava. Pretvori ga u PEM (openssl pkcs12 -legacy -in certifikat.p12 -out certifikat.pem) ili učitaj već raspakirane PEM datoteke (ca.pem, client.pem, key.pem).', 'connect-by-code' )
					: __( 'Certifikat se ne može otvoriti: PIN ne odgovara ili datoteka nije .p12/.pfx/.pem.', 'connect-by-code' )
			);
		}

		if ( empty( $parts['cert'] ) || empty( $parts['pkey'] ) ) {
			self::fail( __( 'Datoteka nema certifikat s privatnim ključem.', 'connect-by-code' ) );
		}

		return array( $parts['cert'], $parts['pkey'], (array) ( $parts['extracerts'] ?? array() ) );
	}

	/**
	 * @param string[] $keys  PEM private key blocks.
	 * @param string[] $certs PEM certificate blocks.
	 * @return array The client certificate and its private key.
	 */
	private static function pair( array $keys, array $certs, string $pin ): array {
		if ( ! $keys ) {
			self::fail( __( 'Nedostaje privatni ključ (npr. key.pem).', 'connect-by-code' ) );
		}

		if ( count( $keys ) > 1 ) {
			self::fail( __( 'Učitano je više privatnih ključeva: učitaj samo ključ ovog certifikata.', 'connect-by-code' ) );
		}

		$key = openssl_pkey_get_private( $keys[0], $pin );

		if ( ! $key ) {
			$locked = preg_match( '/ENCRYPTED/', $keys[0] );
			self::fail(
				! $locked ? __( 'Privatni ključ se ne može pročitati.', 'connect-by-code' )
					: ( '' === $pin ? __( 'Privatni ključ je šifriran: upiši njegovu zaporku.', 'connect-by-code' ) : __( 'Zaporka privatnog ključa ne odgovara.', 'connect-by-code' ) )
			);
		}

		if ( ! $certs ) {
			self::fail( __( 'Nedostaje klijentski certifikat (npr. client.pem).', 'connect-by-code' ) );
		}

		foreach ( $certs as $cert ) {
			if ( openssl_x509_check_private_key( $cert, $key ) ) {
				return array( $cert, $key );
			}
		}

		self::fail( __( 'Nijedan učitani certifikat ne odgovara privatnom ključu: client.pem i key.pem moraju biti iz istog para.', 'connect-by-code' ) );

		return array();
	}

	private static function expires( string $p12, string $pin ): int {
		$parts = array();

		if ( ! openssl_pkcs12_read( $p12, $parts, $pin ) ) {
			return 0;
		}

		return (int) ( openssl_x509_parse( $parts['cert'] )['validTo_time_t'] ?? 0 );
	}

	/**
	 * @throws \InvalidArgumentException Always.
	 */
	private static function fail( string $message ): void {
		throw new \InvalidArgumentException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}
}
