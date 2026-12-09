<?php
/**
 * Client certificates (MSAN): stored encrypted, outside the public web folder where the host allows
 * it, always as a PKCS#12 bundle. A profile variable of type "certificate" holds only the file name;
 * the bundle is decrypted into a private temp file for one request and deleted right after.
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
	 * Checks a .p12/.pfx or .pem (certificate and private key) with its PIN and stores it.
	 *
	 * @return string File name for the profile variable.
	 * @throws \InvalidArgumentException When it cannot be used.
	 */
	public static function store( string $raw, string $pin ): string {
		$p12 = self::bundle( $raw, $pin );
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
	 * @param array $raw    Uploaded file contents by variable name.
	 * @param array $stored Values stored before.
	 * @return array Values with each certificate variable set to its new file name.
	 * @throws \InvalidArgumentException When a certificate cannot be used.
	 */
	public static function accept( array $data, array $values, array $raw, array $stored = array() ): array {
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$file = trim( (string) ( $source['cert']['file'] ?? '' ), '{}' );
			$pin  = trim( (string) ( $source['cert']['pin'] ?? '' ), '{}' );

			if ( '' !== $file && isset( $raw[ $file ] ) && '' !== $raw[ $file ] && ! self::is_name( (string) ( $values[ $file ] ?? '' ) ) ) {
				$values[ $file ] = self::store( $raw[ $file ], (string) ( $values[ $pin ] ?? $stored[ $pin ] ?? '' ) );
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

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = wp_tempnam( 'cbc-cert' );
		chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		file_put_contents( $file, $p12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $file;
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

	/** A PKCS#12 bundle from either format, encrypted again with the PIN. */
	private static function bundle( string $raw, string $pin ): string {
		if ( ! function_exists( 'openssl_pkcs12_read' ) ) {
			self::fail( __( 'Hosting nema PHP ekstenziju OpenSSL, pa ne može koristiti certifikat.', 'connect-by-code' ) );
		}

		if ( '' === $raw || strlen( $raw ) > self::MAX_BYTES ) {
			self::fail( __( 'Odaberi datoteku certifikata (.p12, .pfx ili .pem, najviše 64 KB).', 'connect-by-code' ) );
		}

		$parts = array();

		if ( str_contains( $raw, '-----BEGIN' ) ) {
			$cert = openssl_x509_read( $raw );
			$key  = openssl_pkey_get_private( $raw, $pin );
			$ok   = $cert && $key;
			$ok   = $ok && openssl_x509_check_private_key( $cert, $key );
			$ok   = $ok && openssl_pkcs12_export( $cert, $p12, $key, $pin );

			if ( ! $ok ) {
				self::fail( __( 'PEM datoteka mora sadržavati certifikat i njegov privatni ključ, a PIN mora otvarati ključ.', 'connect-by-code' ) );
			}

			return $p12;
		}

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
					? __( 'Certifikat koristi zastarjelo šifriranje koje OpenSSL na ovom hostingu ne podržava. Dobavljač ga može izdati ponovno, ili ga pretvori naredbom openssl pkcs12 -legacy.', 'connect-by-code' )
					: __( 'Certifikat se ne može otvoriti: PIN ne odgovara ili datoteka nije .p12/.pfx/.pem.', 'connect-by-code' )
			);
		}

		// Exported again so cURL gets a bundle in today's encryption.
		if ( empty( $parts['cert'] ) || empty( $parts['pkey'] ) || ! openssl_pkcs12_export( $parts['cert'], $p12, $parts['pkey'], $pin, array( 'extracerts' => $parts['extracerts'] ?? array() ) ) ) {
			self::fail( __( 'Datoteka nema certifikat s privatnim ključem.', 'connect-by-code' ) );
		}

		return $p12;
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
