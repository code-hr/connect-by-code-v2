<?php
/**
 * Format registry, detection of the format from the first bytes of a file, and what every format
 * shares: one safety limit for a single record and the fingerprint that binds a cursor to its file.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Readers {

	/** Largest single record (or token) of any format: a larger one is a broken feed, never cut. */
	public const MAX_RECORD = 64 * 1024 * 1024;

	private const MAP = array(
		'xml'  => Xml::class,
		'csv'  => Csv::class,
		'json' => Json::class,
	);

	/**
	 * @throws \InvalidArgumentException For an unknown format.
	 */
	public static function make( string $format ): Reader_Interface {
		$class = self::MAP[ $format ] ?? null;

		if ( null === $class ) {
			/* translators: %s: format name */
			throw new \InvalidArgumentException( sprintf( __( 'Nepoznat format "%s".', 'connect-by-code' ), $format ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return new $class();
	}

	public static function too_big(): string {
		/* translators: %d: megabytes */
		return sprintf( __( 'Jedan zapis u datoteci veći je od %d MB ili je datoteka oštećena (npr. nezatvoren zapis ili navodnik). Datoteka nije pročitana.', 'connect-by-code' ), self::MAX_RECORD / MB_IN_BYTES );
	}

	/**
	 * What a cursor of this file is bound to: its size and the bytes just before the cursor. A
	 * cursor is only ever applied to the same file it was taken from.
	 */
	public static function fingerprint( string $file, int $offset ): string {
		clearstatcache( true, $file );

		$before = $offset > 0 ? (string) file_get_contents( $file, false, null, max( 0, $offset - 4096 ), min( 4096, $offset ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		return md5( (int) @filesize( $file ) . '|' . $before ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file has no fingerprint.
	}

	/**
	 * Before a downloaded file is read as a feed: a supplier may answer with an HTML page or a short
	 * message instead (with any status and Content-Type), which is never a feed nor an empty catalog.
	 *
	 * @throws \RuntimeException When the file is such an answer: what it is, with its text (short, sanitized).
	 */
	public static function check( string $file, string $format ): void {
		$head = self::head( $file );

		if ( preg_match( '/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<(!doctype\s+html|html[\s>])/is', $head ) ) {
			throw new \RuntimeException( self::quote( __( 'Dobavljač je vratio HTML stranicu umjesto feeda.', 'connect-by-code' ), $head ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$markup = array(
			'xml'  => array( '<' ),
			'json' => array( '{', '[' ),
		);

		if ( isset( $markup[ $format ] ) && '' !== $head && ! in_array( $head[0], $markup[ $format ], true ) ) {
			/* translators: %s: format */
			throw new \RuntimeException( filesize( $file ) <= self::MESSAGE ? self::message( __( 'Dobavljač nije poslao feed nego poruku.', 'connect-by-code' ), $file ) : sprintf( __( 'Datoteka nije u formatu %s. Provjeri adresu i format izvora.', 'connect-by-code' ), strtoupper( $format ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}

	/**
	 * Why a file that check() let through gave no record where the source says: the records at
	 * another path (suggested, the source stays as it is), a short message of the supplier, or a
	 * valid source without records.
	 */
	public static function nothing( string $file, string $format, string $record ): string {
		if ( in_array( $format, array( 'xml', 'json' ), true ) ) {
			try {
				$found = self::make( $format )->guess_record( $file );
			} catch ( \RuntimeException $e ) {
				$found = null;
			}

			// '' is a list at the top of a JSON file, or no list at all.
			$top = '' === $found && 'json' === $format && str_starts_with( self::head( $file ), '[' );

			if ( null !== $found && trim( $found, '/' ) !== trim( $record, '/' ) && ( '' !== $found || $top ) ) {
				/* translators: 1: record path of the source, 2: record path found in the file */
				return sprintf( __( 'Putanja zapisa „%1$s” ne postoji u datoteci. U datoteci su pronađeni zapisi „%2$s”: provjeri putanju zapisa izvora.', 'connect-by-code' ), $record, '' !== $found ? $found : '/' );
			}

			// A short answer with text (of a JSON: its string values) is the supplier's message.
			$raw = filesize( $file ) <= self::MESSAGE ? self::head( $file ) : '';
			$raw = 'json' === $format && '' !== $raw ? implode( ' ', self::strings( json_decode( $raw, true ) ) ) : $raw;

			if ( '' !== self::text( $raw ) ) {
				return self::quote( __( 'Dobavljač nije poslao zapise nego poruku.', 'connect-by-code' ), $raw );
			}
		}

		return __( 'Izvor je prazan: datoteka je ispravna, ali nema nijedan zapis proizvoda.', 'connect-by-code' );
	}

	/** A sentence about a failed answer and, when the answer is short, the supplier's text in it. */
	public static function message( string $sentence, string $file ): string {
		return is_file( $file ) && filesize( $file ) <= self::MESSAGE ? self::quote( $sentence, self::head( $file ) ) : $sentence;
	}

	/** Largest answer still read as a message of the supplier rather than a feed. */
	private const MESSAGE = 8192;

	/** The first bytes of a file, without BOM and leading white space. */
	private static function head( string $file ): string {
		$head = (string) file_get_contents( $file, false, null, 0, self::MESSAGE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		return ltrim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $head ) );
	}

	/** @return string[] The string values of decoded JSON, at any depth. */
	private static function strings( $data ): array {
		return is_array( $data ) ? array_merge( array(), ...array_map( array( self::class, 'strings' ), array_values( $data ) ) ) : ( is_string( $data ) ? array( $data ) : array() );
	}

	/** A sentence and the supplier's text after it, if it has any. */
	private static function quote( string $sentence, string $raw ): string {
		$text = self::text( $raw );

		/* translators: 1: what was received, 2: its text */
		return '' === $text ? $sentence : sprintf( __( '%1$s Poruka: „%2$s”', 'connect-by-code' ), $sentence, $text );
	}

	/**
	 * Visible text of a page or message, short and safe to show: no markup, scripts, addresses'
	 * parameters or secrets.
	 */
	private static function text( string $raw ): string {
		$text = (string) preg_replace( '#<(script|style|head)\b.*?</\1>#is', ' ', $raw );
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '>', '> ', $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '#(\w+://[^\s?"\'<>]+)\?\S*#', '$1', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', \ConnectByCode\Support\Log::mask( $text ) ) );

		return mb_strlen( $text ) > 200 ? rtrim( mb_substr( $text, 0, 200 ) ) . '…' : $text;
	}

	public static function sniff( string $file ): string {
		$head = (string) file_get_contents( $file, false, null, 0, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$head = ltrim( preg_replace( '/^\xEF\xBB\xBF/', '', $head ) );

		if ( str_starts_with( $head, '<' ) ) {
			return 'xml';
		}

		if ( str_starts_with( $head, '{' ) || str_starts_with( $head, '[' ) ) {
			return 'json';
		}

		return 'csv';
	}
}
