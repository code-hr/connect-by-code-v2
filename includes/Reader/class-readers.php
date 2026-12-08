<?php
/**
 * Format registry and detection of the format from the first bytes of a file.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Readers {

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
