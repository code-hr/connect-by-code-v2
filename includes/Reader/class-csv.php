<?php
/**
 * CSV, line by line. The first row is the header. Separator and encoding are detected on the first
 * lines unless the profile sets them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Csv implements Reader_Interface {

	private const DELIMITERS = array( ';', ',', "\t", '|' );

	/** Most likely legacy encoding for Croatian and Slovenian feeds. */
	private const FALLBACK = 'Windows-1250';

	public function records( string $file, array $options ): \Generator {
		[ $delimiter, $encoding ] = self::sniff( $file );

		if ( ! empty( $options['delimiter'] ) ) {
			$delimiter = '\t' === $options['delimiter'] ? "\t" : $options['delimiter'];
		}

		if ( ! empty( $options['encoding'] ) && 'auto' !== $options['encoding'] ) {
			$encoding = strtoupper( $options['encoding'] );
		}

		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming.

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'CSV datoteku nije moguće otvoriti.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		try {
			$header = null;

			while ( ( $row = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				if ( array( null ) === $row ) {
					continue;
				}

				if ( 'UTF-8' !== $encoding ) {
					$row = array_map( static fn( $v ) => self::to_utf8( (string) $v, $encoding ), $row );
				}

				if ( null === $header ) {
					$row[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $row[0] );
					$header = array_map( 'trim', $row );
					continue;
				}

				$row = array_pad( array_slice( $row, 0, count( $header ) ), count( $header ), '' );

				yield new Array_Node( array_combine( $header, $row ) );
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	public function guess_record( string $file ): string {
		return '';
	}

	/**
	 * @return array{0: string, 1: string} Delimiter and encoding.
	 */
	public static function sniff( string $file ): array {
		$sample = (string) file_get_contents( $file, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$lines  = array_slice( preg_split( '/\r\n|\n|\r/', $sample ), 0, 20 );

		// The last line of the sample may be cut in half.
		if ( count( $lines ) > 2 ) {
			array_pop( $lines );
		}

		$lines = array_filter( $lines, static fn( $l ) => '' !== trim( $l ) );
		$best  = ',';
		$score = 0;

		foreach ( self::DELIMITERS as $delimiter ) {
			$counts = array_map( static fn( $l ) => count( str_getcsv( $l, $delimiter, '"', '' ) ) - 1, $lines );
			$common = $counts ? max( array_count_values( $counts ) ) : 0;
			$fields = $counts ? (int) array_search( $common, array_count_values( $counts ), true ) : 0;

			// Lines that agree on the number of columns, then more columns.
			if ( $fields > 0 && $common * 1000 + $fields > $score ) {
				$score = $common * 1000 + $fields;
				$best  = $delimiter;
			}
		}

		$sample   = preg_replace( '/^\xEF\xBB\xBF/', '', $sample );
		$encoding = self::is_utf8( $sample ) ? 'UTF-8' : self::FALLBACK;

		return array( $best, $encoding );
	}

	/**
	 * Valid UTF-8, allowing a multibyte character cut at the end of the sample.
	 */
	private static function is_utf8( string $sample ): bool {
		for ( $cut = 0; $cut < 4; $cut++ ) {
			if ( preg_match( '//u', substr( $sample, 0, strlen( $sample ) - $cut ) ) ) {
				return true;
			}
		}

		return false;
	}

	public static function to_utf8( string $value, string $encoding ): string {
		// iconv knows Windows-1250; mbstring does not.
		if ( function_exists( 'iconv' ) ) {
			$converted = iconv( $encoding, 'UTF-8//IGNORE', $value );

			if ( false !== $converted ) {
				return $converted;
			}
		}

		return function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $value, 'UTF-8', $encoding ) : $value;
	}
}
