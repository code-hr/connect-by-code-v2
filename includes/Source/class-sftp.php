<?php
/**
 * SFTP in pure PHP (phpseclib, vendor/README.md): no cURL with SFTP, extension, program or shell is
 * needed, so it works on any host. The host is resolved once and pinned (no address in a private
 * network; outside production .local and localhost are allowed).
 *
 * The server is known by its key's SHA256 fingerprint (as OpenSSH shows it: SHA256:…), the source's
 * host_key. It is checked right after the key exchange, before the user name, password or key go
 * out: without a confirmed fingerprint the server's own is offered (Fetched::$host_key) for the user
 * to confirm; a different one blocks the connection and is never taken over. Both end before any data
 * is asked for, so they do not spend the supplier's limit. A private key (OpenSSH, PEM or PuTTY, with
 * a passphrase or without) is read before connecting.
 *
 * The file is written as it arrives, under the transport limits (Http::MAX_BYTES, MAX_SECONDS, the
 * source's timeout without data). A download that broke off goes on from its last byte when the
 * server's size and time of the file are still those noted (Http::note()); otherwise it starts again
 * within the same call. A file not newer than the last fetch is not downloaded (not modified).
 *
 * listing() reads one folder for Browse, read-only, over the same checked and signed-in connection.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;
use ConnectByCode\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use ConnectByCode\Vendor\phpseclib3\Net\SFTP as Client;

defined( 'ABSPATH' ) || exit;

class Sftp implements Source_Interface {

	/** Code of an exception for a transfer that broke off after it began: worth another try, from the part kept. */
	private const BROKEN = 1;

	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$url    = $profile->expand( $source['url'], true );
		$path   = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$client = self::connect( $source, $profile, true );

		if ( $client instanceof Fetched ) {
			return $client;
		}

		// "/~/file" is in the user's home folder (as cURL reads it), any other path from the root.
		$remote = str_starts_with( $path, '/~/' ) ? substr( $path, 3 ) : $path;

		try {
			return self::download( $client, $remote, $url, $state );
		} catch ( \Throwable $e ) {
			$out        = Fetched::failed( self::reason( $e ) );
			$out->retry = self::BROKEN === $e->getCode();

			return $out;
		} finally {
			$client->disconnect();
		}
	}

	/**
	 * One folder of the server, read-only (Browse): '' is the user's home folder. Symbolic links are
	 * listed as such and never followed.
	 *
	 * @return array{dir: string, entries: array[], more: bool}|array{host_key: string}
	 * @throws \RuntimeException With the message; code Browse::DENIED for a failed sign-in, Browse::FORBIDDEN for a folder not to be listed.
	 */
	public static function listing( array $source, Profile $profile, string $dir ): array {
		$denied = false;
		$client = self::connect( $source, $profile, false, $denied );

		if ( $client instanceof Fetched ) {
			if ( '' !== $client->host_key ) {
				return array( 'host_key' => $client->host_key );
			}

			throw new \RuntimeException( $client->error, $denied ? Browse::DENIED : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		try {
			$dir  = '' === $dir ? (string) $client->realpath( '.' ) : $dir;
			$dir  = '' === $dir ? '/' : $dir;
			$list = $client->rawlist( $dir );

			if ( ! is_array( $list ) ) {
				throw new \RuntimeException( str_contains( (string) $client->getLastSFTPError(), 'NO_SUCH_FILE' ) ? __( 'Ta mapa ne postoji na poslužitelju.', 'connect-by-code' ) : __( 'Poslužitelj ne dopušta pregled ove mape. Ako znaš putanju do datoteke, upiši je u adresu izvora i testiraj izvor.', 'connect-by-code' ), Browse::FORBIDDEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$out  = array();
			$more = false;

			foreach ( $list as $name => $stat ) {
				if ( '.' === (string) $name || '..' === (string) $name ) {
					continue;
				}

				if ( count( $out ) >= Browse::MAX_ENTRIES ) {
					$more = true;
					break;
				}

				$type  = (int) ( $stat['type'] ?? 0 );
				$out[] = array(
					'name'  => (string) $name,
					'type'  => array( 1 => 'file', 2 => 'dir', 3 => 'link' )[ $type ] ?? 'other',
					'size'  => isset( $stat['size'] ) ? (int) $stat['size'] : null,
					'mtime' => isset( $stat['mtime'] ) ? (int) $stat['mtime'] : null,
				);
			}

			return array( 'dir' => $dir, 'entries' => $out, 'more' => $more );
		} catch ( \RuntimeException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			throw new \RuntimeException( self::reason( $e ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		} finally {
			$client->disconnect();
		}
	}

	/**
	 * A signed-in client: the address checked and pinned, the server's key checked before the user
	 * name, password or key go out. Otherwise why not (Fetched::$host_key: a key to confirm).
	 *
	 * @param bool $file   The address must name a file (a download), not only the server (browsing).
	 * @param bool $denied Set when the server refused the user's sign-in.
	 */
	private static function connect( array $source, Profile $profile, bool $file, bool &$denied = false ): Client|Fetched {
		$url    = $profile->expand( $source['url'], true );
		$parts  = (array) wp_parse_url( $url );
		$host   = (string) ( $parts['host'] ?? '' );
		$auth   = (array) $source['auth'];
		$user   = $profile->expand( (string) ( $auth['user'] ?? '' ) );
		$secret = $profile->expand( (string) ( $auth['pass'] ?? '' ) );
		$expect = self::expected( (string) ( $source['host_key'] ?? '' ) );

		if ( 'sftp' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || '' === $host || ( $file && '' === trim( rawurldecode( (string) ( $parts['path'] ?? '' ) ), '/' ) ) ) {
			return Fetched::refused( __( 'Adresa mora biti sftp://poslužitelj/putanja/do/datoteke.', 'connect-by-code' ) );
		}

		$ip = Ftp::address( $host );

		if ( '' === $ip ) {
			/* translators: %s: host name */
			return Fetched::refused( sprintf( __( 'Poslužitelj %s nije pronađen ili je u privatnoj mreži.', 'connect-by-code' ), $host ) );
		}

		Log::secret( $secret );
		require_once CBC_PATH . 'vendor/autoload.php';

		// A key that cannot be read stops here, before the supplier is reached.
		if ( 'key' === ( $auth['type'] ?? '' ) ) {
			try {
				$secret = self::key( $profile->expand( (string) ( $auth['key'] ?? '' ) ), $secret );
			} catch ( \InvalidArgumentException $e ) {
				return Fetched::refused( $e->getMessage() );
			}
		}

		$client = new Client( $ip, (int) ( $parts['port'] ?? 22 ), min( 30, max( 5, (int) $source['timeout'] ) ) );

		try {
			$offered = self::fingerprint( (string) $client->getServerPublicHostKey() );

			if ( '' === $offered ) {
				$out = Fetched::refused( __( 'SFTP poslužitelj nije dokazao svoj ključ. Veza je prekinuta.', 'connect-by-code' ) );
			} elseif ( '' === $expect ) {
				/* translators: %s: key fingerprint */
				$out           = Fetched::refused( sprintf( __( 'Ključ SFTP poslužitelja još nije potvrđen. Poslužitelj se predstavlja otiskom %s. Provjeri otisak s dobavljačem i potvrdi ga; dotad se ne šalju pristupni podaci.', 'connect-by-code' ), $offered ) );
				$out->host_key = $offered;
			} elseif ( ! hash_equals( $expect, $offered ) ) {
				/* translators: 1: expected fingerprint, 2: the server's fingerprint */
				$out = Fetched::refused( sprintf( __( 'Ključ SFTP poslužitelja se promijenio: očekivan je otisak %1$s, a poslužitelj se predstavlja otiskom %2$s. Veza je prekinuta i pristupni podaci nisu poslani. Ako je dobavljač stvarno promijenio poslužitelj, provjeri novi otisak s njim i upiši ga pod Uredi izvor.', 'connect-by-code' ), $expect, $offered ) );
			} elseif ( ! $client->login( $user, $secret ) ) {
				$denied = true;
				$out    = Fetched::failed( __( 'Prijava nije uspjela: provjeri korisničko ime, lozinku ili privatni ključ.', 'connect-by-code' ) );
			} else {
				$client->setTimeout( max( 5, (int) $source['timeout'] ) );

				return $client;
			}
		} catch ( \Throwable $e ) {
			$out = Fetched::failed( self::reason( $e ) );
		}

		$client->disconnect();

		return $out;
	}

	/**
	 * A private key with its passphrase, as phpseclib takes it.
	 *
	 * @return mixed The key.
	 * @throws \InvalidArgumentException When it cannot be read (a wrong passphrase too).
	 */
	public static function key( string $text, string $passphrase ) {
		require_once CBC_PATH . 'vendor/autoload.php';

		try {
			$key = PublicKeyLoader::load( $text, '' !== $passphrase ? $passphrase : false );
		} catch ( \Throwable $e ) {
			$key = null;
		}

		if ( ! $key instanceof \ConnectByCode\Vendor\phpseclib3\Crypt\Common\PrivateKey ) {
			throw new \InvalidArgumentException( esc_html__( 'Privatni ključ nije moguće pročitati: provjeri datoteku ključa i zaporku ključa.', 'connect-by-code' ) );
		}

		return $key;
	}

	/** The SHA256 fingerprint of a server key ("ssh-ed25519 AAAA…"), as OpenSSH shows it; '' for none. */
	public static function fingerprint( string $key ): string {
		$blob = base64_decode( (string) ( explode( ' ', $key )[1] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		return $blob ? 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $blob, true ) ), '=' ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** A fingerprint as typed (with or without SHA256:, the padding or spaces), as fingerprint() writes it; '' when it is not one. */
	public static function expected( string $typed ): string {
		$b64 = rtrim( (string) preg_replace( '/^SHA256:/i', '', (string) preg_replace( '/\s+/', '', $typed ) ), '=' );

		return preg_match( '#^[A-Za-z0-9+/]{43}$#', $b64 ) ? 'SHA256:' . $b64 : '';
	}

	/**
	 * The file into a temp file: the rest of a broken download when the file is still the same.
	 *
	 * @throws \RuntimeException With the code BROKEN when the transfer breaks off after data arrived.
	 */
	private static function download( Client $client, string $remote, string $url, array $state ): Fetched {
		$stat = $client->stat( $remote );

		if ( ! is_array( $stat ) || ! isset( $stat['size'] ) ) {
			return Fetched::failed( __( 'Datoteka ne postoji na poslužitelju ili joj korisnik nema pristup.', 'connect-by-code' ) );
		}

		$total = (int) $stat['size'];
		$stamp = (int) ( $stat['mtime'] ?? 0 );

		if ( $total > Http::MAX_BYTES ) {
			return Fetched::failed( Http::too_big() );
		}

		if ( ! $total ) {
			return Fetched::failed( __( 'Datoteka na poslužitelju je prazna.', 'connect-by-code' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = '' !== (string) ( $state['into'] ?? '' ) ? (string) $state['into'] : wp_tempnam( 'cbc-feed' );
		$part = Http::part( $file, $url );
		$have = $part ? (int) filesize( $file ) : 0;

		// Another version of the file than the part's: never joined, all of it again in this call.
		if ( $have && ( (int) $part['total'] !== $total || (int) $part['stamp'] !== $stamp ) ) {
			$have = 0;
			Progress::anew();
		}

		if ( ! $have ) {
			Http::forget( $file );

			if ( $stamp > 0 && $stamp <= (int) ( $state['modified'] ?? 0 ) ) {
				return new Fetched( Fetched::NOT_MODIFIED );
			}

			Http::note( $file, $url, $total, $stamp );
		}

		Progress::from( $have, $total );

		$handle = fopen( $file, $have ? 'ab' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$start  = time();
		$done   = 0;

		try {
			// With a callback the library returns '' on success, false on failure.
			$ok = false !== $client->get(
				$remote,
				static function ( string $data ) use ( $handle, $have, $total, $start, &$done ): void {
					fwrite( $handle, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					$done += strlen( $data );

					if ( $have + $done > Http::MAX_BYTES ) {
						throw new \LengthException( Http::too_big() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
					}

					if ( time() - $start > Http::MAX_SECONDS ) {
						throw new \RuntimeException( __( 'Prijenos je trajao dulje od sigurnosnog ograničenja.', 'connect-by-code' ), self::BROKEN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
					}

					Progress::bytes( null, $total - $have, $done );
				},
				$have
			);
		} catch ( \LengthException $e ) {
			Http::forget( $file );

			return Fetched::failed( $e->getMessage() );
		} catch ( \Throwable $e ) {
			// Broke off: what arrived stays with its note, to go on from.
			throw new \RuntimeException( self::reason( $e ), self::BROKEN, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			Progress::from( 0 );
			clearstatcache( true, $file );
		}

		$size = (int) filesize( $file );

		if ( ! $ok || $size !== $total ) {
			$out        = Fetched::failed( $ok ? __( 'Preuzimanje nije potpuno: veličina datoteke ne odgovara onoj koju je poslužitelj najavio.', 'connect-by-code' ) : self::sftp_error( $client ) );
			$out->retry = $size > $have && $size < $total;

			if ( ! $out->retry ) {
				Http::forget( $file );
			}

			return $out;
		}

		wp_delete_file( $file . '.part' );

		return new Fetched( Fetched::OK, $file, true, '', '', $stamp > 0 ? (string) $stamp : '' );
	}

	private static function sftp_error( Client $client ): string {
		return str_contains( (string) $client->getLastSFTPError(), 'PERMISSION_DENIED' )
			? __( 'Pristup datoteci je odbijen.', 'connect-by-code' )
			: __( 'Prijenos datoteke nije uspio.', 'connect-by-code' );
	}

	/** What a failed connection or transfer says, without the library's details. */
	private static function reason( \Throwable $e ): string {
		if ( self::BROKEN === $e->getCode() ) {
			return $e->getMessage();
		}

		$message = $e->getMessage();

		if ( $e instanceof \ConnectByCode\Vendor\phpseclib3\Exception\TimeoutException || str_contains( $message, 'timed out' ) || str_contains( $message, 'Timed out' ) ) {
			return __( 'Poslužitelj ne odgovara (isteklo vrijeme).', 'connect-by-code' );
		}

		if ( $e instanceof \ConnectByCode\Vendor\phpseclib3\Exception\UnableToConnectException || str_contains( $message, 'Cannot connect' ) ) {
			return __( 'Spajanje na poslužitelj nije uspjelo (adresa ili port).', 'connect-by-code' );
		}

		if ( $e instanceof \ConnectByCode\Vendor\phpseclib3\Exception\NoSupportedAlgorithmsException ) {
			return __( 'SFTP poslužitelj i plugin nemaju zajednički siguran algoritam veze.', 'connect-by-code' );
		}

		return __( 'Veza sa SFTP poslužiteljem je prekinuta.', 'connect-by-code' );
	}
}
