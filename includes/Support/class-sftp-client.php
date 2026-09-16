<?php
/**
 * SFTP login and file probing for the ALSO connection test.
 *
 * Prefers phpseclib, falls back to cURL's SFTP protocol and the ssh2 extension
 * so the test still works on hosts without the vendor directory.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Sftp_Client {

	/**
	 * Verify credentials by logging in and disconnecting.
	 *
	 * @return true|\WP_Error
	 */
	public static function test( string $host, int $port, string $user, string $pass ) {
		$client = self::connect( $host, $port, $user, $pass );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		self::disconnect( $client );

		return true;
	}

	/**
	 * Check that a remote file is present.
	 *
	 * @return true|\WP_Error
	 */
	public static function exists( string $host, int $port, string $user, string $pass, string $remote ) {
		$client = self::connect( $host, $port, $user, $pass );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$found = self::remote_exists( $client, $remote );
		self::disconnect( $client );

		if ( $found ) {
			return true;
		}

		return new \WP_Error(
			'cbc_sftp_missing',
			sprintf(
				/* translators: %s: remote file name */
				__( 'Datoteka %s nije pronađena na sFTP serveru.', 'connect-by-code' ),
				$remote
			)
		);
	}

	/**
	 * Download a remote file to a local path.
	 *
	 * @return string|\WP_Error Local path.
	 */
	public static function download( string $host, int $port, string $user, string $pass, string $remote, string $local ) {
		$client = self::connect( $host, $port, $user, $pass );

		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$result = self::get_file( $client, $remote, $local );
		self::disconnect( $client );

		return $result;
	}

	/**
	 * @return array{driver: string, handle: mixed}|\WP_Error
	 */
	private static function connect( string $host, int $port, string $user, string $pass ) {
		$host = trim( $host );
		$user = trim( $user );
		$port = $port > 0 ? $port : 22;

		if ( '' === $host || '' === $user ) {
			return new \WP_Error( 'cbc_sftp_fields', __( 'Unesi sFTP host i korisničko ime.', 'connect-by-code' ) );
		}

		if ( class_exists( '\phpseclib3\Net\SFTP' ) ) {
			try {
				$sftp = new \phpseclib3\Net\SFTP( $host, $port, 20 );

				if ( $sftp->login( $user, $pass ) ) {
					return array(
						'driver' => 'phpseclib',
						'handle' => $sftp,
					);
				}
			} catch ( \Throwable ) {
				return new \WP_Error( 'cbc_sftp_login', __( 'sFTP prijava nije uspjela.', 'connect-by-code' ) );
			}

			return new \WP_Error( 'cbc_sftp_login', __( 'sFTP prijava nije uspjela. Provjeri korisničko ime i lozinku.', 'connect-by-code' ) );
		}

		if ( function_exists( 'curl_init' ) && defined( 'CURLPROTO_SFTP' ) ) {
			$probe = self::curl_exists( $host, $port, $user, $pass, '.' );

			if ( ! is_wp_error( $probe ) ) {
				return array(
					'driver' => 'curl',
					'handle' => compact( 'host', 'port', 'user', 'pass' ),
				);
			}
		}

		if ( function_exists( 'ssh2_connect' ) && function_exists( 'ssh2_sftp' ) ) {
			$connection = @ssh2_connect( $host, $port );

			if ( ! $connection || ! @ssh2_auth_password( $connection, $user, $pass ) ) {
				return new \WP_Error( 'cbc_sftp_login', __( 'sFTP prijava nije uspjela.', 'connect-by-code' ) );
			}

			$sftp = @ssh2_sftp( $connection );

			if ( ! $sftp ) {
				return new \WP_Error( 'cbc_sftp_login', __( 'sFTP sesija nije stvorena.', 'connect-by-code' ) );
			}

			return array(
				'driver' => 'ssh2',
				'handle' => array(
					'connection' => $connection,
					'sftp'       => $sftp,
				),
			);
		}

		return new \WP_Error(
			'cbc_sftp_ext',
			__( 'sFTP nije dostupan na serveru. Potreban je phpseclib, PHP ssh2 ili cURL sa SFTP podrškom.', 'connect-by-code' )
		);
	}

	/**
	 * @param array{driver: string, handle: mixed} $client
	 */
	private static function disconnect( array $client ): void {
		if ( 'phpseclib' === $client['driver'] && is_object( $client['handle'] ) && method_exists( $client['handle'], 'disconnect' ) ) {
			$client['handle']->disconnect();
		}
	}

	/**
	 * @param array{driver: string, handle: mixed} $client
	 */
	private static function remote_exists( array $client, string $remote ): bool {
		$remote = ltrim( $remote, '/' );

		if ( 'phpseclib' === $client['driver'] ) {
			return (bool) $client['handle']->file_exists( $remote )
				|| (bool) $client['handle']->file_exists( '/' . $remote );
		}

		if ( 'ssh2' === $client['driver'] ) {
			return @is_file( 'ssh2.sftp://' . (int) $client['handle']['sftp'] . '/' . $remote );
		}

		return ! is_wp_error(
			self::curl_exists(
				(string) $client['handle']['host'],
				(int) $client['handle']['port'],
				(string) $client['handle']['user'],
				(string) $client['handle']['pass'],
				$remote
			)
		);
	}

	/**
	 * @param array{driver: string, handle: mixed} $client
	 * @return string|\WP_Error
	 */
	private static function get_file( array $client, string $remote, string $local ) {
		$remote = ltrim( $remote, '/' );
		$dir    = dirname( $local );

		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'cbc_sftp_temp', __( 'Lokalna sFTP mapa nije stvorena.', 'connect-by-code' ) );
		}

		if ( 'phpseclib' === $client['driver'] ) {
			$ok = $client['handle']->get( $remote, $local );

			if ( ! $ok ) {
				$ok = $client['handle']->get( '/' . $remote, $local );
			}

			if ( ! $ok || ! is_file( $local ) || filesize( $local ) < 1 ) {
				return new \WP_Error(
					'cbc_sftp_get',
					sprintf(
						/* translators: %s: remote file name */
						__( 'sFTP preuzimanje nije uspjelo: %s', 'connect-by-code' ),
						$remote
					)
				);
			}

			return $local;
		}

		if ( 'ssh2' === $client['driver'] ) {
			$src = @fopen( 'ssh2.sftp://' . (int) $client['handle']['sftp'] . '/' . $remote, 'rb' );

			if ( ! $src ) {
				return new \WP_Error( 'cbc_sftp_get', __( 'sFTP datoteka se ne može otvoriti.', 'connect-by-code' ) );
			}

			$out = fopen( $local, 'wb' );

			if ( ! $out ) {
				fclose( $src );

				return new \WP_Error( 'cbc_sftp_temp', __( 'Lokalna sFTP datoteka nije stvorena.', 'connect-by-code' ) );
			}

			stream_copy_to_stream( $src, $out );
			fclose( $src );
			fclose( $out );

			return is_file( $local ) ? $local : new \WP_Error( 'cbc_sftp_get', __( 'sFTP preuzimanje nije uspjelo.', 'connect-by-code' ) );
		}

		return self::curl_get(
			(string) $client['handle']['host'],
			(int) $client['handle']['port'],
			(string) $client['handle']['user'],
			(string) $client['handle']['pass'],
			$remote,
			$local
		);
	}

	/**
	 * @return true|\WP_Error
	 */
	private static function curl_exists( string $host, int $port, string $user, string $pass, string $remote ) {
		$curl = curl_init( 'sftp://' . $host . ':' . $port . '/' . ltrim( $remote, '/' ) );

		if ( false === $curl ) {
			return new \WP_Error( 'cbc_sftp_curl', __( 'cURL sFTP sesija nije stvorena.', 'connect-by-code' ) );
		}

		curl_setopt_array(
			$curl,
			array(
				CURLOPT_USERPWD        => $user . ':' . $pass,
				CURLOPT_NOBODY         => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 30,
				CURLOPT_CONNECTTIMEOUT => 20,
			)
		);

		$ok    = curl_exec( $curl );
		$error = curl_error( $curl );
		curl_close( $curl );

		if ( false === $ok ) {
			return new \WP_Error( 'cbc_sftp_curl', $error );
		}

		return true;
	}

	/**
	 * @return string|\WP_Error
	 */
	private static function curl_get( string $host, int $port, string $user, string $pass, string $remote, string $local ) {
		$out = fopen( $local, 'wb' );

		if ( ! $out ) {
			return new \WP_Error( 'cbc_sftp_temp', __( 'Lokalna sFTP datoteka nije stvorena.', 'connect-by-code' ) );
		}

		$curl = curl_init( 'sftp://' . $host . ':' . $port . '/' . ltrim( $remote, '/' ) );

		if ( false === $curl ) {
			fclose( $out );

			return new \WP_Error( 'cbc_sftp_curl', __( 'cURL sFTP sesija nije stvorena.', 'connect-by-code' ) );
		}

		$options = array(
			CURLOPT_USERPWD        => $user . ':' . $pass,
			CURLOPT_FILE           => $out,
			CURLOPT_TIMEOUT        => 180,
			CURLOPT_CONNECTTIMEOUT => 20,
		);

		if ( defined( 'CURLPROTO_SFTP' ) ) {
			$options[ CURLOPT_PROTOCOLS ] = CURLPROTO_SFTP;
		}

		curl_setopt_array( $curl, $options );

		$ok    = curl_exec( $curl );
		$error = curl_error( $curl );
		curl_close( $curl );
		fclose( $out );

		if ( false === $ok ) {
			wp_delete_file( $local );

			return new \WP_Error( 'cbc_sftp_get', '' !== $error ? $error : __( 'sFTP preuzimanje nije uspjelo.', 'connect-by-code' ) );
		}

		return $local;
	}
}
