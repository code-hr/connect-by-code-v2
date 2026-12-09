<?php
/**
 * FTP, FTPS (explicit TLS) and SFTP through cURL, straight into a temp file. The host is resolved once
 * and pinned, so no address in a private network is reached (outside production .local and localhost
 * are allowed). FTP data connections go to the same address, whatever PASV says. An SFTP server's key
 * is remembered on first contact and checked after that.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Ftp implements Source_Interface {

	private const MAX_BYTES = 1024 * 1024 * 1024;

	private const KEYS = 'cbc_host_keys';

	/** cURL (libssh2) names the server's key when it refuses an unknown one. */
	public const KEY_IN_ERROR = '/Remote ([A-Za-z0-9+\/]{43}=?) is not equal/';

	/** Whether this host's cURL speaks SFTP and can pin the server's key. */
	public static function sftp_supported(): bool {
		return function_exists( 'curl_version' ) && defined( 'CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256' ) && in_array( 'sftp', (array) ( curl_version()['protocols'] ?? array() ), true );
	}

	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$url    = $profile->expand( $source['url'], true );
		$user   = $profile->expand( (string) ( $source['auth']['user'] ?? '' ) );
		$pass   = $profile->expand( (string) ( $source['auth']['pass'] ?? '' ) );
		$cap    = (int) ( $state['max_bytes'] ?? self::MAX_BYTES );
		$time   = (int) ( $state['timeout'] ?? $source['timeout'] );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ! in_array( $scheme, Profile::SCHEMES[ $source['transport'] ] ?? array(), true ) || '' === $host ) {
			return Fetched::refused( __( 'Adresa mora počinjati s ftp://, ftps:// ili sftp:// i imati poslužitelj.', 'connect-by-code' ) );
		}

		if ( 'sftp' === $scheme && ! self::sftp_supported() ) {
			return Fetched::refused( self::no_sftp() );
		}

		$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: ( 'sftp' === $scheme ? 22 : 21 ) );
		$ip   = self::address( $host );

		if ( '' === $ip ) {
			/* translators: %s: host name */
			return Fetched::refused( sprintf( __( 'Poslužitelj %s nije pronađen ili je u privatnoj mreži.', 'connect-by-code' ), $host ) );
		}

		Log::secret( $pass );

		$known = (string) ( get_option( self::KEYS, array() )[ "{$host}:{$port}" ] ?? '' );
		$fetch = self::get( 'ftps' === $scheme ? 'ftp' . substr( $url, 4 ) : $url, $scheme, compact( 'host', 'port', 'ip', 'user', 'pass', 'cap', 'time', 'known' ) + array( 'since' => (int) ( $state['modified'] ?? 0 ) ) );

		// First contact with an SFTP server: cURL names its key in the refusal; remember it and go on.
		if ( 'sftp' === $scheme && '' === $known && preg_match( self::KEY_IN_ERROR, $fetch->error, $m ) ) {
			$keys                       = get_option( self::KEYS, array() );
			$keys[ "{$host}:{$port}" ] = $m[1];
			update_option( self::KEYS, $keys, false );

			return self::get( $url, $scheme, compact( 'host', 'port', 'ip', 'user', 'pass', 'cap', 'time' ) + array( 'known' => $m[1], 'since' => (int) ( $state['modified'] ?? 0 ) ) );
		}

		return $fetch;
	}

	/** Forget the SFTP keys of these hosts, so new access data may meet a new server. */
	public static function forget_keys( array $hosts ): void {
		$keys = get_option( self::KEYS, array() );

		update_option( self::KEYS, array_diff_key( is_array( $keys ) ? $keys : array(), array_flip( $hosts ) ), false );
	}

	public static function no_sftp(): string {
		return __( 'SFTP nije dostupan na ovom hostingu: PHP cURL nema podršku za SFTP. Zamoli hosting da je uključi ili koristi FTP.', 'connect-by-code' );
	}

	private static function get( string $url, string $scheme, array $o ): Fetched {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file   = wp_tempnam( 'cbc-feed' );
		$handle = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$curl   = curl_init();
		$cut    = false;

		// phpcs:disable WordPress.WP.AlternativeFunctions -- the WP HTTP API speaks HTTP only.
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_URL              => $url,
				CURLOPT_RESOLVE          => array( "{$o['host']}:{$o['port']}:{$o['ip']}" ),
				CURLOPT_PROTOCOLS        => 'sftp' === $scheme ? CURLPROTO_SFTP : CURLPROTO_FTP,
				CURLOPT_FOLLOWLOCATION   => false,
				CURLOPT_USERPWD          => $o['user'] . ':' . $o['pass'],
				CURLOPT_FILE             => $handle,
				CURLOPT_CONNECTTIMEOUT   => 20,
				CURLOPT_TIMEOUT          => max( 5, $o['time'] ),
				CURLOPT_FTP_SKIP_PASV_IP => true,
				CURLOPT_FILETIME         => true,
				CURLOPT_NOPROGRESS       => false,
				CURLOPT_XFERINFOFUNCTION => static function ( $c, $total, $done ) use ( $o, &$cut ): int {
					Progress::bytes( $c, $total, $done );
					$cut = $done > $o['cap'];

					return $cut ? 1 : 0;
				},
			)
		);

		if ( 'ftps' === $scheme ) {
			curl_setopt( $curl, CURLOPT_USE_SSL, CURLUSESSL_ALL );
			curl_setopt( $curl, CURLOPT_CAINFO, Http::ca_bundle() );
		}

		if ( 'sftp' === $scheme ) {
			curl_setopt( $curl, CURLOPT_SSH_AUTH_TYPES, CURLSSH_AUTH_PASSWORD );
			// An unknown key makes cURL refuse and name the real one (see fetch()).
			curl_setopt( $curl, CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256, '' !== $o['known'] ? $o['known'] : str_repeat( 'A', 43 ) );
		}

		if ( $o['since'] > 0 ) {
			curl_setopt( $curl, CURLOPT_TIMECONDITION, CURL_TIMECOND_IFMODSINCE );
			curl_setopt( $curl, CURLOPT_TIMEVALUE, $o['since'] );
		}

		$ok      = curl_exec( $curl );
		$errno   = curl_errno( $curl );
		$error   = curl_error( $curl );
		$unmet   = defined( 'CURLINFO_CONDITION_UNMET' ) && curl_getinfo( $curl, CURLINFO_CONDITION_UNMET );
		$changed = (int) curl_getinfo( $curl, CURLINFO_FILETIME );
		curl_close( $curl );
		fclose( $handle );
		// phpcs:enable
		clearstatcache( true, $file );

		if ( $unmet ) {
			wp_delete_file( $file );

			return new Fetched( Fetched::NOT_MODIFIED );
		}

		if ( ( ! $ok && ! $cut ) || ! filesize( $file ) ) {
			wp_delete_file( $file );

			return Fetched::failed( Log::mask( $ok || $cut ? __( 'Datoteka na poslužitelju je prazna.', 'connect-by-code' ) : self::reason( $errno, $error, '' !== $o['known'] ) ) );
		}

		return new Fetched( Fetched::OK, $file, true, '', '', $changed > 0 ? (string) $changed : '' );
	}

	private static function reason( int $errno, string $error, bool $known ): string {
		$text = array(
			6  => __( 'Poslužitelj nije pronađen.', 'connect-by-code' ),
			7  => __( 'Spajanje na poslužitelj nije uspjelo (adresa ili port).', 'connect-by-code' ),
			9  => __( 'Pristup mapi ili datoteci je odbijen.', 'connect-by-code' ),
			28 => __( 'Poslužitelj ne odgovara (isteklo vrijeme).', 'connect-by-code' ),
			60 => __( 'TLS certifikat FTP poslužitelja nije valjan.', 'connect-by-code' ),
			64 => __( 'Poslužitelj ne podržava FTPS (TLS).', 'connect-by-code' ),
			67 => __( 'Prijava nije uspjela: provjeri korisničko ime i lozinku.', 'connect-by-code' ),
			78 => __( 'Datoteka ne postoji na poslužitelju.', 'connect-by-code' ),
		);

		if ( str_contains( $error, 'fingerprint' ) ) {
			// Unknown key: fetch() reads the server's key from the raw message.
			return $known ? __( 'Ključ SFTP poslužitelja se promijenio. Ako je dobavljač promijenio poslužitelj, ponovno spremi pristupne podatke na kartici Povezivanje.', 'connect-by-code' ) : $error;
		}

		return $text[ $errno ] ?? $error;
	}

	/** One public IPv4 address of the host, or '' (outside production: also .local and localhost). */
	private static function address( string $host ): string {
		$dev = Http::allow_dev_host( false, $host );
		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : (array) gethostbynamel( $host );

		foreach ( array_filter( $ips ) as $ip ) {
			if ( $dev || filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return $ip;
			}
		}

		return '';
	}
}
