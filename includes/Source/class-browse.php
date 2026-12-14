<?php
/**
 * Read-only browsing of an FTP, FTPS or SFTP server's folders, to pick the files of sources (Ftp::listing(),
 * Sftp::listing()): one folder at a time, names, sizes and times only, nothing downloaded, never a
 * change on the server. It is not a fetch: no Recent, min_interval, last fetch or schedule changes. A
 * server is protected on its own terms: one listing at a time per server and account, no new
 * connection sooner than GAP seconds after the last, a failed sign-in waits longer each time (up to
 * MAX_WAIT), and a folder read is answered from a short cache unless the user refreshes it.
 *
 * Paths are cleaned of "." and ".." before they are used; the address (server, port, account) never
 * comes from the browser, only the folder or file under it (url()).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class Browse {

	/** An exception's code: the server refused the sign-in. */
	public const DENIED = 1;

	/** An exception's code: the folder may not be listed (a known file may still be downloaded). */
	public const FORBIDDEN = 2;

	/** Entries of one folder at most. */
	public const MAX_ENTRIES = 5000;

	/** Extensions of data files the plugin reads (in a ZIP too). */
	public const DATA = array( 'xml', 'json', 'csv', 'txt', 'tsv', 'zip' );

	/** Extensions of files that are never a feed the plugin reads; any other may be one. */
	private const OTHER = array( 'gz', 'tgz', 'bz2', 'xz', 'zst', '7z', 'rar', 'tar', 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'doc', 'docx', 'xls', 'xlsx', 'ods', 'odt', 'exe', 'dll', 'msi', 'sh', 'bat', 'mp3', 'mp4', 'mov', 'avi', 'iso' );

	/** Seconds a folder read is answered from the cache. */
	private const CACHE = 120;

	/** Seconds between two connections to the same server and account. */
	private const GAP = 2;

	/** Seconds the first failed sign-in waits; doubled with each one after it, up to MAX_WAIT. */
	private const WAIT = 15;

	private const MAX_WAIT = 300;

	/**
	 * One folder of the source's server ('' = where the source's address points, or the account's own folder).
	 *
	 * @return array{dir: string, entries: array[], more: bool}|array{host_key: string} Entries: name,
	 *         type (dir, file, link, other), size, mtime, data (a data file), pick (may be chosen),
	 *         why (why not). host_key: an SFTP server's fingerprint to confirm first.
	 * @throws \RuntimeException With the message for the user.
	 */
	public static function dir( array $source, Profile $profile, string $dir, bool $refresh ): array {
		if ( ! in_array( $source['transport'], array( 'ftp', 'sftp' ), true ) ) {
			throw new \RuntimeException( esc_html__( 'Pregled mapa postoji samo za FTP, FTPS i SFTP.', 'connect-by-code' ) );
		}

		$dir   = '' === $dir ? self::start( $source, $profile ) : self::path( $dir );
		$who   = self::who( $source, $profile, true );
		$cache = 'cbc_browse_' . md5( $who . '|' . $dir );
		$hit   = $refresh ? false : get_transient( $cache );

		if ( is_array( $hit ) ) {
			return $hit;
		}

		// The pause, the wait after a failed sign-in and the lock hold for the server and user, whatever password is tried.
		$gate = 'cbc_browse_gate_' . self::who( $source, $profile, false );
		$lock = 'cbc_browse_lock_' . self::who( $source, $profile, false );
		$was  = get_transient( $gate );
		$was  = is_array( $was ) ? $was : array( 'at' => 0, 'fails' => 0 );
		$wait = max( (int) $was['at'] + self::GAP, (int) ( $was['until'] ?? 0 ) ) - time();

		if ( $wait > 0 ) {
			/* translators: %d: seconds */
			throw new \RuntimeException( esc_html( sprintf( __( 'Poslužitelj je upravo bio pozvan. Ponovno pokušaj za %d s.', 'connect-by-code' ), $wait ) ) );
		}

		// One listing at a time per server and account; a lock left by a process that ended goes after a minute.
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < MINUTE_IN_SECONDS ) {
				throw new \RuntimeException( esc_html__( 'Pregled ovog poslužitelja već je u tijeku. Pričekaj da završi.', 'connect-by-code' ) );
			}

			update_option( $lock, time(), false );
		}

		try {
			$out = 'sftp' === $source['transport'] ? Sftp::listing( $source, $profile, $dir ) : Ftp::listing( $source, $profile, $dir );

			set_transient( $gate, array( 'at' => time(), 'fails' => 0 ), HOUR_IN_SECONDS );
		} catch ( \RuntimeException $e ) {
			$fails = self::DENIED === $e->getCode() ? (int) $was['fails'] + 1 : (int) $was['fails'];
			$until = $fails > (int) $was['fails'] ? time() + min( self::MAX_WAIT, self::WAIT * 2 ** ( $fails - 1 ) ) : 0;

			set_transient( $gate, array( 'at' => time(), 'fails' => $fails, 'until' => $until ), HOUR_IN_SECONDS );

			throw $e;
		} finally {
			delete_option( $lock );
		}

		if ( isset( $out['host_key'] ) ) {
			return $out;
		}

		$out = array(
			'dir'     => self::path( (string) $out['dir'] ),
			'entries' => self::shape( $out['entries'] ),
			'more'    => $out['more'],
		);

		set_transient( $cache, $out, self::CACHE );
		set_transient( 'cbc_browse_' . md5( $who . '|' . $out['dir'] ), $out, self::CACHE );

		return $out;
	}

	/**
	 * A path without ".", ".." and doubled slashes, from the root: '/a/b'.
	 *
	 * @throws \RuntimeException For a control character.
	 */
	public static function path( string $path ): string {
		if ( preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			throw new \RuntimeException( esc_html__( 'Putanja nije ispravna.', 'connect-by-code' ) );
		}

		$out = array();

		foreach ( explode( '/', $path ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $out );
			} elseif ( '' !== $part && '.' !== $part ) {
				$out[] = $part;
			}
		}

		return '/' . implode( '/', $out );
	}

	/**
	 * The address of the file $path on the server of $base: its scheme, account part, server and port, and the path.
	 *
	 * @throws \RuntimeException When there is no file in the path or no server in the address.
	 */
	public static function url( string $base, string $path ): string {
		$p    = (array) wp_parse_url( $base );
		$path = self::path( $path );

		if ( '/' === $path || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			throw new \RuntimeException( esc_html__( 'Odaberi datoteku na poslužitelju.', 'connect-by-code' ) );
		}

		$account = isset( $p['user'] ) ? $p['user'] . ( isset( $p['pass'] ) ? ':' . $p['pass'] : '' ) . '@' : '';

		return strtolower( $p['scheme'] ) . '://' . $account . $p['host'] . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' ) . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/** A readable name of a source from its file: without the extensions, words apart ("cnet-product-en.txt.zip" → "Cnet product en"). */
	public static function name( string $path ): string {
		$base = wp_basename( $path );
		$base = (string) preg_replace( '/(\.(?:' . implode( '|', array_merge( self::DATA, array( 'gz' ) ) ) . '))+$/i', '', $base );
		$base = trim( (string) preg_replace( '/[\s_\-]+/', ' ', '' !== $base ? $base : wp_basename( $path ) ) );

		return sanitize_text_field( mb_strtoupper( mb_substr( $base, 0, 1 ) ) . mb_substr( $base, 1 ) );
	}

	/** Where browsing starts: the folder of the source's file, or the account's own folder (''). */
	private static function start( array $source, Profile $profile ): string {
		$path = rawurldecode( (string) wp_parse_url( $profile->expand( $source['url'], true ), PHP_URL_PATH ) );

		if ( '' === trim( $path, '/' ) || str_starts_with( $path, '/~' ) ) {
			return '';
		}

		return self::path( str_ends_with( $path, '/' ) ? $path : dirname( $path ) );
	}

	/**
	 * Who is asked, hashed (no secret is kept): transport, server, port and user; with $secret also
	 * the password or key, so a folder read is never shown for other access data.
	 */
	private static function who( array $source, Profile $profile, bool $secret ): string {
		$url  = (array) wp_parse_url( $profile->expand( $source['url'], true ) );
		$auth = (array) ( $source['auth'] ?? array() );

		return md5( implode( '|', array( $source['transport'], strtolower( (string) ( $url['scheme'] ?? '' ) ), strtolower( (string) ( $url['host'] ?? '' ) ), (int) ( $url['port'] ?? 0 ), $profile->expand( (string) ( $auth['user'] ?? '' ) ), $secret ? $profile->expand( (string) wp_json_encode( $auth ) ) : '' ) ) );
	}

	/** Entries as shown: folders first, then by name; what may be chosen and why not. */
	private static function shape( array $entries ): array {
		$out = array();

		foreach ( $entries as $entry ) {
			$name = (string) $entry['name'];

			if ( '' === $name || str_contains( $name, '/' ) || preg_match( '/[\x00-\x1F\x7F]/', $name ) ) {
				continue;
			}

			$utf8 = mb_check_encoding( $name, 'UTF-8' );
			$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			$file = 'file' === $entry['type'];
			$size = null === $entry['size'] ? null : (int) $entry['size'];
			$why  = '';

			if ( ! $utf8 ) {
				$why = __( 'Naziv nije u UTF-8 kodiranju.', 'connect-by-code' );
			} elseif ( 'link' === $entry['type'] ) {
				$why = __( 'Simbolička poveznica se ne slijedi. Ako znaš kamo vodi, upiši tu putanju ručno.', 'connect-by-code' );
			} elseif ( $file && in_array( $ext, self::OTHER, true ) ) {
				$why = __( 'Plugin ne čita ovu vrstu datoteke.', 'connect-by-code' );
			} elseif ( $file && null !== $size && $size > Http::MAX_BYTES ) {
				$why = Http::too_big();
			}

			$out[] = array(
				'name'  => $utf8 ? $name : mb_scrub( $name, 'UTF-8' ),
				'type'  => in_array( $entry['type'], array( 'dir', 'file', 'link' ), true ) ? $entry['type'] : 'other',
				'size'  => $file ? $size : null,
				'mtime' => null === $entry['mtime'] ? null : (int) $entry['mtime'],
				'data'  => $file && in_array( $ext, self::DATA, true ),
				'pick'  => $file && '' === $why,
				'open'  => 'dir' === $entry['type'] && $utf8,
				'why'   => $why,
			);
		}

		usort( $out, static fn( $a, $b ) => ( 'dir' !== $a['type'] ) <=> ( 'dir' !== $b['type'] ) ?: strnatcasecmp( $a['name'], $b['name'] ) );

		return $out;
	}
}
