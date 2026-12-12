<?php
/**
 * FTP, FTPS (explicit TLS) and SFTP through cURL, straight into a temp file. The host is resolved once
 * and pinned, so no address in a private network is reached (outside production .local and localhost
 * are allowed). FTP data connections go to the same address, whatever PASV says. An SFTP server's key
 * is remembered on first contact and checked after that.
 *
 * A download that broke off goes on from its last byte (REST / SFTP offset) when its size and file
 * time were noted (Http::note()); before the first byte of the rest the server's file time and size
 * are checked against the note, and any change stops it: the next attempt is a whole download.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Ftp implements Source_Interface {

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
		$time   = (int) $source['timeout'];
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
		$into  = (string) ( $state['into'] ?? '' );
		$fetch = self::get( 'ftps' === $scheme ? 'ftp' . substr( $url, 4 ) : $url, $scheme, compact( 'host', 'port', 'ip', 'user', 'pass', 'time', 'known', 'into' ) + array( 'since' => (int) ( $state['modified'] ?? 0 ) ) );

		// First contact with an SFTP server: cURL names its key in the refusal; remember it and go on.
		if ( 'sftp' === $scheme && '' === $known && preg_match( self::KEY_IN_ERROR, $fetch->error, $m ) ) {
			$keys                       = get_option( self::KEYS, array() );
			$keys[ "{$host}:{$port}" ] = $m[1];
			update_option( self::KEYS, $keys, false );

			return self::get( $url, $scheme, compact( 'host', 'port', 'ip', 'user', 'pass', 'time', 'into' ) + array( 'known' => $m[1], 'since' => (int) ( $state['modified'] ?? 0 ) ) );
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
		$file = '' !== $o['into'] ? $o['into'] : wp_tempnam( 'cbc-feed' );
		$part = Http::part( $file, $url );
		$have = $part ? (int) filesize( $file ) : 0;

		if ( ! $part ) {
			Http::forget( $file );
		}

		$handle  = fopen( $file, $have ? 'ab' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$curl    = curl_init();
		$cut     = false;
		$changed = false;
		$started = false;

		Progress::from( $have, (int) ( $part['total'] ?? 0 ) );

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
				CURLOPT_CONNECTTIMEOUT   => min( 30, max( 5, $o['time'] ) ),
				CURLOPT_TIMEOUT          => Http::MAX_SECONDS,
				CURLOPT_LOW_SPEED_LIMIT  => 1,
				CURLOPT_LOW_SPEED_TIME   => max( 5, $o['time'] ),
				CURLOPT_FTP_SKIP_PASV_IP => true,
				CURLOPT_FILETIME         => true,
				CURLOPT_RESUME_FROM      => $have,
				CURLOPT_NOPROGRESS       => false,
				CURLOPT_XFERINFOFUNCTION => static function ( $c, $total, $done ) use ( $file, $url, $have, $part, &$cut, &$changed, &$started ): int {
					// A resumed transfer's size is the whole file's (or, by the server, only the rest's).
					$total = $have && (int) $total === (int) $part['total'] ? $total - $have : $total;

					// Before the first byte the server said the size and time: noted, or checked against the note.
					if ( ! $started && $total > 0 ) {
						$started = true;
						$stamp   = (int) curl_getinfo( $c, CURLINFO_FILETIME );

						if ( $have ) {
							$changed = $stamp !== (int) $part['stamp'] || $have + (int) $total !== (int) $part['total'];
						} else {
							Http::note( $file, $url, (int) $total, $stamp );
						}
					}

					Progress::bytes( $c, $total, $done );
					$cut = $have + $done > Http::MAX_BYTES;

					return $cut || $changed ? 1 : 0;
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

		if ( $o['since'] > 0 && ! $have ) {
			curl_setopt( $curl, CURLOPT_TIMECONDITION, CURL_TIMECOND_IFMODSINCE );
			curl_setopt( $curl, CURLOPT_TIMEVALUE, $o['since'] );
		}

		$ok      = curl_exec( $curl );
		$errno   = curl_errno( $curl );
		$error   = curl_error( $curl );
		$unmet   = defined( 'CURLINFO_CONDITION_UNMET' ) && curl_getinfo( $curl, CURLINFO_CONDITION_UNMET );
		$stamp   = (int) curl_getinfo( $curl, CURLINFO_FILETIME );
		curl_close( $curl );
		fclose( $handle );
		// phpcs:enable
		Progress::from( 0 );
		clearstatcache( true, $file );

		$size = (int) filesize( $file );
		$want = (int) ( $part['total'] ?? 0 );
		$note = Http::part( $file, $url );

		if ( $unmet ) {
			Http::forget( $file );

			return new Fetched( Fetched::NOT_MODIFIED );
		}

		if ( ! $ok || $cut || $changed || ! $size ) {
			$out        = Fetched::failed( Log::mask( $cut ? Http::too_big() : ( $changed ? __( 'Datoteka na poslužitelju promijenila se tijekom preuzimanja; preuzima se ponovno u cijelosti.', 'connect-by-code' ) : ( $ok ? __( 'Datoteka na poslužitelju je prazna.', 'connect-by-code' ) : self::reason( $errno, $error, '' !== $o['known'] ) ) ) ) );
			$out->retry = $changed || ( ! $ok && ! $cut && $size > $have );

			// What arrived is kept only with its note, to go on from.
			if ( $changed || $cut || ! $note ) {
				Http::forget( $file );
			}

			return $out;
		}

		wp_delete_file( $file . '.part' );

		if ( $want > 0 && $size !== $want ) {
			Http::forget( $file );

			$out        = Fetched::failed( __( 'Preuzimanje nije potpuno: veličina datoteke ne odgovara onoj koju je poslužitelj najavio.', 'connect-by-code' ) );
			$out->retry = true;

			return $out;
		}

		return new Fetched( Fetched::OK, $file, true, '', '', $stamp > 0 ? (string) $stamp : '' );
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
