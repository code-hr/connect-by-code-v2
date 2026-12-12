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
