<?php
/**
 * FTP and FTPS (explicit TLS) through cURL, straight into a temp file (SFTP: Sftp). The host is
 * resolved once and pinned, so no address in a private network is reached (outside production .local
 * and localhost are allowed). FTP data connections go to the same address, whatever PASV says.
 *
 * A download that broke off goes on from its last byte (REST) when its size and file
 * time were noted (Http::note()); before the first byte of the rest the server's file time and size
 * are checked against the note, and any change stops it: the next attempt is a whole download.
 *
 * listing() reads one folder for Browse, read-only, with the same address checks and TLS.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Ftp implements Source_Interface {

	/** The most a folder's listing may bring (Browse). */
	private const LIST_BYTES = 8388608;

	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$url    = $profile->expand( $source['url'], true );
		$user   = $profile->expand( (string) ( $source['auth']['user'] ?? '' ) );
		$pass   = $profile->expand( (string) ( $source['auth']['pass'] ?? '' ) );
		$time   = (int) $source['timeout'];
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ! in_array( $scheme, Profile::SCHEMES[ $source['transport'] ] ?? array(), true ) || '' === $host ) {
			return Fetched::refused( __( 'Adresa mora počinjati s ftp:// ili ftps:// i imati poslužitelj.', 'connect-by-code' ) );
		}

		$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: 21 );
		$ip   = self::address( $host );

		if ( '' === $ip ) {
			/* translators: %s: host name */
			return Fetched::refused( sprintf( __( 'Poslužitelj %s nije pronađen ili je u privatnoj mreži.', 'connect-by-code' ), $host ) );
		}

		Log::secret( $pass );

		$into = (string) ( $state['into'] ?? '' );

		return self::get( 'ftps' === $scheme ? 'ftp' . substr( $url, 4 ) : $url, $scheme, compact( 'host', 'port', 'ip', 'user', 'pass', 'time', 'into' ) + array( 'since' => (int) ( $state['modified'] ?? 0 ) ) );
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
				CURLOPT_PROTOCOLS        => CURLPROTO_FTP,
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
			$out        = Fetched::failed( Log::mask( $cut ? Http::too_big() : ( $changed ? __( 'Datoteka na poslužitelju promijenila se tijekom preuzimanja; preuzima se ponovno u cijelosti.', 'connect-by-code' ) : ( $ok ? __( 'Datoteka na poslužitelju je prazna.', 'connect-by-code' ) : self::reason( $errno, $error ) ) ) ) );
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

	/**
	 * One folder of the server, read-only (Browse): '' or '/' is the folder the user signs in to,
	 * every path is under it (as the source's address reads it). MLSD first (exact sizes and UTC
	 * times); a server without it is asked LIST over the same connection. Symbolic links are listed
	 * as such and never followed.
	 *
	 * @return array{dir: string, entries: array[], more: bool}
	 * @throws \RuntimeException With the message; code Browse::DENIED for a failed sign-in, Browse::FORBIDDEN for a folder not to be listed.
	 */
	public static function listing( array $source, Profile $profile, string $dir ): array {
		$url    = $profile->expand( $source['url'], true );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port   = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: 21 );
		$time   = (int) $source['timeout'];

		if ( ! in_array( $scheme, Profile::SCHEMES['ftp'], true ) || '' === $host ) {
			throw new \RuntimeException( esc_html__( 'Adresa mora počinjati s ftp:// ili ftps:// i imati poslužitelj.', 'connect-by-code' ) );
		}

		$ip = self::address( $host );

		if ( '' === $ip ) {
			/* translators: %s: host name */
			throw new \RuntimeException( esc_html( sprintf( __( 'Poslužitelj %s nije pronađen ili je u privatnoj mreži.', 'connect-by-code' ), $host ) ) );
		}

		$pass = $profile->expand( (string) ( $source['auth']['pass'] ?? '' ) );
		$dir  = '' === $dir ? '/' : $dir;
		$body = '';
		$cut  = false;

		Log::secret( $pass );

		// phpcs:disable WordPress.WP.AlternativeFunctions -- the WP HTTP API speaks HTTP only.
		$curl = curl_init();
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_URL              => 'ftp://' . ( str_contains( $host, ':' ) ? "[{$host}]" : $host ) . ":{$port}" . ( '/' === $dir ? '' : implode( '/', array_map( 'rawurlencode', explode( '/', $dir ) ) ) ) . '/',
				CURLOPT_RESOLVE          => array( "{$host}:{$port}:{$ip}" ),
				CURLOPT_PROTOCOLS        => CURLPROTO_FTP,
				CURLOPT_FOLLOWLOCATION   => false,
				CURLOPT_USERPWD          => $profile->expand( (string) ( $source['auth']['user'] ?? '' ) ) . ':' . $pass,
				CURLOPT_CONNECTTIMEOUT   => min( 30, max( 5, $time ) ),
				CURLOPT_TIMEOUT          => 60,
				CURLOPT_FTP_SKIP_PASV_IP => true,
				CURLOPT_CUSTOMREQUEST    => 'MLSD',
				CURLOPT_WRITEFUNCTION    => static function ( $c, string $data ) use ( &$body, &$cut ): int {
					$body .= $data;
					$cut   = strlen( $body ) > self::LIST_BYTES;

					return $cut ? 0 : strlen( $data );
				},
			)
		);

		if ( 'ftps' === $scheme ) {
			curl_setopt( $curl, CURLOPT_USE_SSL, CURLUSESSL_ALL );
			curl_setopt( $curl, CURLOPT_CAINFO, Http::ca_bundle() );
		}

		$ok    = curl_exec( $curl );
		$errno = curl_errno( $curl );
		$mlsd  = true;

		// Not a sign-in, connection or TLS error: the server may not know MLSD; LIST over the same connection.
		if ( ! $ok && ! $cut && ! in_array( $errno, array( 6, 7, 9, 28, 35, 60, 64, 67 ), true ) ) {
			$body = '';
			$mlsd = false;
			curl_setopt( $curl, CURLOPT_CUSTOMREQUEST, null );
			$ok    = curl_exec( $curl );
			$errno = curl_errno( $curl );
		}

		$error = curl_error( $curl );
		curl_close( $curl );
		// phpcs:enable

		if ( ! $ok && ! $cut ) {
			$code = 67 === $errno ? Browse::DENIED : ( in_array( $errno, array( 9, 19, 78 ), true ) ? Browse::FORBIDDEN : 0 );

			throw new \RuntimeException( esc_html( Log::mask( Browse::FORBIDDEN === $code ? __( 'Poslužitelj ne dopušta pregled ove mape ili ona ne postoji. Ako znaš putanju do datoteke, upiši je u adresu izvora i testiraj izvor.', 'connect-by-code' ) : self::reason( $errno, $error ) ) ), $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped.
		}

		$out = array();

		foreach ( preg_split( '/\r?\n/', $body ) as $line ) {
			$entry = $mlsd ? self::mlsd( $line ) : self::list_line( $line );

			if ( $entry && ! in_array( $entry['name'], array( '.', '..' ), true ) ) {
				$out[] = $entry;
			}
		}

		return array( 'dir' => $dir, 'entries' => array_slice( $out, 0, Browse::MAX_ENTRIES ), 'more' => $cut || count( $out ) > Browse::MAX_ENTRIES );
	}

	/** An MLSD line ("type=file;size=12;modify=20261212101500; name"), or null. */
	private static function mlsd( string $line ): ?array {
		if ( ! preg_match( '/^(\S*?;?) (.+)$/', $line, $m ) ) {
			return null;
		}

		$facts = array();

		foreach ( explode( ';', strtolower( $m[1] ) ) as $fact ) {
			[ $key, $value ] = array_pad( explode( '=', $fact, 2 ), 2, '' );
			$facts[ $key ]   = $value;
		}

		$type = (string) ( $facts['type'] ?? '' );

		if ( in_array( $type, array( 'cdir', 'pdir' ), true ) ) {
			return null;
		}

		$stamp = preg_match( '/^(\d{14})/', (string) ( $facts['modify'] ?? '' ), $t ) ? strtotime( $t[1] . ' UTC' ) : false;

		return array(
			'name'  => $m[2],
			'type'  => 'file' === $type ? 'file' : ( 'dir' === $type ? 'dir' : ( str_contains( $type, 'link' ) ? 'link' : 'other' ) ),
			'size'  => isset( $facts['size'] ) ? (int) $facts['size'] : null,
			'mtime' => false === $stamp ? null : $stamp,
		);
	}

	/** A LIST line, Unix ("-rw-r--r-- 1 u g 12 Dec 12 10:15 name") or Windows ("12-12-26 10:15AM 12 name"), or null. */
	private static function list_line( string $line ): ?array {
		if ( preg_match( '/^([\-dl])\S{9}\S*\s+\d+\s+.+?\s+(\d+)\s+([A-Za-z]{3}\s+\d{1,2}\s+(?:\d{1,2}:\d{2}|\d{4}))\s(.+)$/', $line, $m ) ) {
			$stamp = strtotime( $m[3] . ' UTC' );

			// A time without a year is within the last year.
			if ( false !== $stamp && str_contains( $m[3], ':' ) && $stamp > time() + DAY_IN_SECONDS ) {
				$stamp = strtotime( '-1 year', $stamp );
			}

			return array(
				'name'  => 'l' === $m[1] ? (string) preg_replace( '/ -> .*$/', '', $m[4] ) : $m[4],
				'type'  => array( '-' => 'file', 'd' => 'dir', 'l' => 'link' )[ $m[1] ],
				'size'  => 'd' === $m[1] ? null : (int) $m[2],
				'mtime' => false === $stamp ? null : $stamp,
			);
		}

		if ( preg_match( '/^(\d{2}-\d{2}-\d{2,4})\s+(\d{1,2}:\d{2}[AP]M)\s+(<DIR>|\d+)\s+(.+)$/i', $line, $m ) ) {
			$date  = \DateTimeImmutable::createFromFormat( strlen( $m[1] ) > 8 ? 'm-d-Y h:iA' : 'm-d-y h:iA', $m[1] . ' ' . strtoupper( str_pad( $m[2], 7, '0', STR_PAD_LEFT ) ), new \DateTimeZone( 'UTC' ) );

			return array(
				'name'  => $m[4],
				'type'  => '<DIR>' === strtoupper( $m[3] ) ? 'dir' : 'file',
				'size'  => ctype_digit( $m[3] ) ? (int) $m[3] : null,
				'mtime' => $date ? $date->getTimestamp() : null,
			);
		}

		return null;
	}

	private static function reason( int $errno, string $error ): string {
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

		return $text[ $errno ] ?? $error;
	}

	/** One public IPv4 address of the host, or '' (outside production: also .local and localhost). */
	public static function address( string $host ): string {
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
