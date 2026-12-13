<?php
/**
 * ZIP archives, one layer between every transport and the readers: a download is an archive by its
 * first bytes (never by its name or Content-Type), and then one data file of it (XML, JSON, CSV or
 * TXT) is unpacked, as a stream, into a temp file the readers take like any other download.
 *
 * The download itself stays the archive: that is what is kept (Recent) and what the sources of one
 * address share, each with its own file of it (the source's entry). An archive with one data file
 * needs no choice; with more, the source's entry says which, and without one (or one no longer in
 * the archive) the source fails with the list of files to choose from, nothing older replaced.
 *
 * Nothing in an archive is trusted: the whole archive is checked before a byte is unpacked (its
 * consistency, the number of files, names that would leave a folder, links, encryption, the sizes it
 * declares, a ratio deflate cannot reach) and the file unpacked is counted as it comes, against
 * the size it declared and its CRC. A name of the archive is never a path here: the file goes to a
 * temp file of ours. Archives in the archive are never unpacked. Uses PHP's zip extension.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Schedule\Progress;

defined( 'ABSPATH' ) || exit;

class Archive {

	/** Code of the exception when the user has to choose the source's file of the archive. */
	public const CHOOSE = 2;

	/** Most bytes the files of one archive may declare in all (the download itself is capped by Http::MAX_BYTES). */
	public const MAX_BYTES = 4 * 1024 * 1024 * 1024;

	/** Most entries of one archive (folders included). */
	public const MAX_FILES = 1000;

	/** Free disk space left after unpacking, at least. */
	private const RESERVE = 128 * 1024 * 1024;

	/** Deflate cannot pack more than about 1032 bytes into one: a file declaring more is a lie or a bomb. */
	private const RATIO = 1100;

	private const DATA = array( 'xml', 'json', 'csv', 'txt', 'tsv' );

	private const NESTED = array( 'zip', 'gz', 'tgz', 'bz2', 'xz', 'zst', '7z', 'rar', 'tar' );

	/** A ZIP by its first bytes: a local file header, or an empty archive. */
	public static function is( string $file ): bool {
		$head = is_file( $file ) ? (string) file_get_contents( $file, false, null, 0, 4 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		return in_array( $head, array( "PK\x03\x04", "PK\x05\x06" ), true );
	}

	/**
	 * The data files of an archive by name, with their sizes; the whole archive is checked first.
	 *
	 * @return int[]
	 * @throws \RuntimeException When the archive is broken, unsafe, encrypted or has no data file.
	 */
	public static function files( string $file ): array {
		$zip    = self::zip( $file );
		$files  = array();
		$nested = array();
		$total  = 0;

		try {
			if ( $zip->numFiles > self::MAX_FILES ) {
				/* translators: 1: entries in the archive, 2: most allowed */
				throw new \RuntimeException( sprintf( __( 'ZIP arhiva ima %1$d datoteka, a dopušteno je najviše %2$d. Arhiva nije raspakirana.', 'connect-by-code' ), $zip->numFiles, self::MAX_FILES ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$stat = $zip->statIndex( $i );

				if ( ! is_array( $stat ) ) {
					throw new \RuntimeException( self::broken() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$name = (string) $stat['name'];
				$os   = 0;
				$attr = 0;

				$zip->getExternalAttributesIndex( $i, $os, $attr );

				// A name that would leave a folder, a link: never from an honest supplier, so the whole archive goes.
				if ( str_contains( $name, "\0" ) || preg_match( '#^([/\\\\]|[a-z]:)#i', $name ) || in_array( '..', preg_split( '#[/\\\\]#', $name ), true ) ) {
					throw new \RuntimeException( __( 'ZIP arhiva sadrži nesigurnu putanju datoteke (apsolutnu ili izvan mape arhive). Arhiva nije raspakirana.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				if ( \ZipArchive::OPSYS_UNIX === $os && 0120000 === ( ( $attr >> 16 ) & 0170000 ) ) {
					throw new \RuntimeException( __( 'ZIP arhiva sadrži simboličku poveznicu. Arhiva nije raspakirana.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				if ( str_ends_with( $name, '/' ) ) {
					continue;
				}

				if ( \ZipArchive::EM_NONE !== (int) $stat['encryption_method'] ) {
					throw new \RuntimeException( __( 'ZIP arhiva je šifrirana (zaštićena lozinkom); takve arhive nisu podržane. Zamoli dobavljača arhivu bez lozinke.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$total += (int) $stat['size'];

				if ( $total > self::MAX_BYTES ) {
					throw new \RuntimeException( self::too_big() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				if ( \ZipArchive::CM_DEFLATE === (int) $stat['comp_method'] && (int) $stat['size'] > self::RATIO * (int) $stat['comp_size'] + MB_IN_BYTES ) {
					throw new \RuntimeException( __( 'ZIP arhiva najavljuje više raspakiranih podataka nego što sažimanje može dati (moguća ZIP bomba). Arhiva nije raspakirana.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$base = wp_basename( $name );
				$type = strtolower( pathinfo( $base, PATHINFO_EXTENSION ) );

				// Files of the system that packed it (macOS) are no data.
				if ( str_starts_with( $name, '__MACOSX/' ) || str_starts_with( $base, '.' ) ) {
					continue;
				}

				if ( in_array( $type, self::DATA, true ) ) {
					$files[ $name ] = (int) $stat['size'];
				} elseif ( in_array( $type, self::NESTED, true ) ) {
					$nested[] = $name;
				}
			}
		} finally {
			$zip->close();
		}

		if ( ! $files ) {
			throw new \RuntimeException( // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				$nested
					/* translators: %s: names of the archives in the archive */
					? sprintf( __( 'ZIP arhiva sadrži samo druge arhive (%s); ugniježđene arhive se ne raspakiravaju.', 'connect-by-code' ), self::names( $nested ) )
					: __( 'ZIP arhiva nema podatkovnu datoteku (XML, JSON, CSV ili TXT).', 'connect-by-code' )
			);
		}

		return $files;
	}

	/**
	 * The source's file of the archive: its entry, or the only data file there is.
	 *
	 * @param int[] $files From files().
	 * @throws \RuntimeException With the code CHOOSE when the user has to choose it.
	 */
	public static function pick( array $files, string $entry ): string {
		if ( '' !== $entry ) {
			if ( isset( $files[ $entry ] ) ) {
				return $entry;
			}

			/* translators: 1: file chosen for the source, 2: files in the archive */
			throw new \RuntimeException( sprintf( __( 'Datoteka „%1$s” više nije u ZIP arhivi izvora (u arhivi: %2$s). Odaberi datoteku izvora; dotad ostaju zadnji valjani podaci.', 'connect-by-code' ), $entry, self::names( array_keys( $files ) ) ), self::CHOOSE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( 1 === count( $files ) ) {
			return (string) array_key_first( $files );
		}

		/* translators: %s: files in the archive */
		throw new \RuntimeException( sprintf( __( 'ZIP arhiva sadrži više podatkovnih datoteka (%s). Odaberi koju datoteku izvor čita.', 'connect-by-code' ), self::names( array_keys( $files ) ) ), self::CHOOSE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}

	/**
	 * Unpacks one file of a checked archive into $into as a stream: never more than it declared,
	 * with its CRC checked, when the disk has room for it. A failure leaves no part behind.
	 *
	 * @throws \RuntimeException When it cannot be unpacked whole and intact.
	 */
	public static function unpack( string $file, string $name, string $into ): void {
		$zip  = self::zip( $file );
		$stat = $zip->statName( $name );
		$in   = null;
		$out  = null;

		try {
			if ( ! is_array( $stat ) ) {
				throw new \RuntimeException( self::broken() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$size = (int) $stat['size'];
			// Hosts may disable it, and libzip before 1.7 cannot say which methods it has.
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( dirname( $into ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( method_exists( \ZipArchive::class, 'isCompressionMethodSupported' ) && ! \ZipArchive::isCompressionMethodSupported( (int) $stat['comp_method'], false ) ) {
				throw new \RuntimeException( __( 'ZIP arhiva koristi način sažimanja koji PHP na ovom hostingu ne podržava. Zamoli dobavljača uobičajeni ZIP (deflate).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( false !== $free && $free < $size + self::RESERVE ) {
				/* translators: %s: size of the unpacked file */
				throw new \RuntimeException( sprintf( __( 'Na hostingu nema dovoljno prostora za raspakiranu datoteku (%s). Oslobodi prostor ili zamoli hosting za više prostora.', 'connect-by-code' ), size_format( $size, 1 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$in  = $zip->getStream( $name );
			$out = fopen( $into, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( ! $in || ! $out ) {
				throw new \RuntimeException( self::broken() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$crc  = hash_init( 'crc32b' );
			$done = 0;

			Progress::phase( 'unpack', $size );

			while ( ! feof( $in ) ) {
				$chunk = @fread( $in, MB_IN_BYTES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- a broken archive is told in words, not warnings.

				if ( false === $chunk ) {
					throw new \RuntimeException( self::broken() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				if ( '' === $chunk ) {
					break;
				}

				$done += strlen( $chunk );

				if ( $done > $size ) {
					throw new \RuntimeException( __( 'Datoteka u ZIP arhivi veća je od veličine koju arhiva najavljuje (oštećena arhiva ili ZIP bomba). Arhiva nije raspakirana.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				if ( fwrite( $out, $chunk ) !== strlen( $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					throw new \RuntimeException( __( 'Raspakirana datoteka ne može se zapisati (disk hostinga je pun ili nedostupan).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				hash_update( $crc, $chunk );
				Progress::step( $done, $size );
			}

			if ( $done !== $size || hash_final( $crc ) !== sprintf( '%08x', (int) $stat['crc'] ) ) {
				throw new \RuntimeException( __( 'Raspakirana datoteka nije cijela ili ne odgovara kontrolnom zbroju arhive (oštećena ili nepotpuna arhiva).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}
		} catch ( \RuntimeException $e ) {
			$out && fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$out = null;
			wp_delete_file( $into );

			throw $e;
		} finally {
			$in && fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$out && fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$zip->close();
		}
	}

	/**
	 * What a source reads of a download: the download itself, or for an archive its file unpacked
	 * (the archive goes along, to be kept and cleaned up with it). A failure cleans up both.
	 */
	public static function open( Fetched $fetched, array $source ): Fetched {
		if ( ! $fetched->ok() || ! self::is( $fetched->file ) ) {
			return $fetched;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$into = wp_tempnam( 'cbc-feed' );

		try {
			self::unpack( $fetched->file, self::pick( self::files( $fetched->file ), (string) ( $source['entry'] ?? '' ) ), $into );
		} catch ( \RuntimeException $e ) {
			wp_delete_file( $into );
			$fetched->cleanup();

			return Fetched::failed( $e->getMessage() );
		}

		$out          = new Fetched( Fetched::OK, $into, true, '', $fetched->etag, $fetched->modified );
		$out->age     = $fetched->age;
		$out->wait    = $fetched->wait;
		$out->archive = $fetched;

		return $out;
	}

	/**
	 * @throws \RuntimeException When it is no readable ZIP (or PHP has no zip extension).
	 */
	private static function zip( string $file ): \ZipArchive {
		if ( ! class_exists( \ZipArchive::class ) ) {
			throw new \RuntimeException( __( 'Izvor je ZIP arhiva, a PHP na ovom hostingu nema ekstenziju zip. Zamoli hosting da je uključi.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $file, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS ) ) {
			throw new \RuntimeException( self::broken() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $zip;
	}

	private static function broken(): string {
		return __( 'ZIP arhiva je oštećena ili nepotpuna. Zadnji valjani podaci ostaju.', 'connect-by-code' );
	}

	private static function too_big(): string {
		/* translators: %d: gigabytes */
		return sprintf( __( 'Datoteke u ZIP arhivi zajedno su veće od sigurnosnog ograničenja od %d GB. Arhiva nije raspakirana.', 'connect-by-code' ), self::MAX_BYTES / GB_IN_BYTES );
	}

	/** A few names for a message. */
	private static function names( array $names ): string {
		return implode( ', ', array_slice( $names, 0, 10 ) ) . ( count( $names ) > 10 ? ', …' : '' );
	}
}
