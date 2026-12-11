<?php
/**
 * Streaming XML: XMLReader walks the file and only the current record is expanded into DOM, so a
 * feed of any size uses the memory of one record.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Xml implements Reader_Interface {

	/** Elements read when looking for the records. */
	private const GUESS_LIMIT = 50000;

	/** Pieces read when checking and repairing the encoding. */
	private const CHUNK = 1048576;

	/** Set when the file claimed UTF-8 but was not, and was read again after repair. */
	public bool $converted = false;

	public function records( string $file, array $options ): \Generator {
		$record = trim( (string) ( $options['record'] ?? '' ), '/' );

		if ( '' === $record ) {
			$record = trim( $this->guess_record( $file ), '/' );
		}

		$target = explode( '/', $record );
		$depth  = count( $target ) - 1;
		$repaired = $this->repair( $file, (string) ( $options['encoding'] ?? '' ) );
		$reader   = $this->open( $repaired ?? $file, (string) ( $options['encoding'] ?? '' ) );
		$doc      = new \DOMDocument();
		$stack  = array();
		$above  = array();

		try {
			$ok = $reader->read();

			while ( $ok ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
					$ok = $reader->read();
					continue;
				}

				$stack[ $reader->depth ] = $reader->localName;
				$stack                   = array_slice( $stack, 0, $reader->depth + 1 );

				if ( $reader->depth === $depth && $stack === $target ) {
					// A broken record is reported by check_errors() (libxml), not as a PHP warning.
					$element = @$reader->expand( $doc ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

					if ( $element instanceof \DOMElement ) {
						yield new Xml_Node( $element, $above );
					}

					$ok = $reader->next();
					continue;
				}

				if ( $reader->depth < $depth && $reader->hasAttributes && array_slice( $target, 0, $reader->depth + 1 ) === $stack ) {
					$base = '/' . implode( '/', $stack ) . '/@';

					while ( $reader->moveToNextAttribute() ) {
						$above[ $base . $reader->localName ] = $reader->value;
					}

					$reader->moveToElement();
				}

				$ok = $reader->read();
			}

			$this->check_errors();
		} finally {
			$reader->close();
			libxml_clear_errors();

			if ( null !== $repaired ) {
				wp_delete_file( $repaired );
			}
		}
	}

	/**
	 * The records: the most frequent element that repeats and has at least two fields (child
	 * elements, attributes, its own text), so a price list of sku and price is found as well as a
	 * catalog. Such an element inside another one is part of that record (its images, properties),
	 * unless it has child elements, repeats within it and the outer one has no more fields of its
	 * own than it: then the outer one only groups the records (a category around its products). When this guesses wrong, the source's record
	 * path is set by hand.
	 */
	public function guess_record( string $file ): string {
		$repaired = $this->repair( $file, '' );
		$reader   = $this->open( $repaired ?? $file, '' );
		$count  = array();
		$fields = array();
		$stack  = array();
		$seen   = 0;

		try {
			while ( $seen < self::GUESS_LIMIT && $reader->read() ) {
				if ( in_array( $reader->nodeType, array( \XMLReader::TEXT, \XMLReader::CDATA ), true ) && $reader->depth > 0 && '' !== trim( $reader->value ) ) {
					$fields[ '/' . implode( '/', array_slice( $stack, 0, $reader->depth ) ) ]['.'] = true;
					continue;
				}

				if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
					continue;
				}

				++$seen;

				$stack = array_slice( $stack, 0, $reader->depth );
				$path  = '/' . implode( '/', array_merge( $stack, array( $reader->localName ) ) );

				$stack[] = $reader->localName;

				$count[ $path ] = ( $count[ $path ] ?? 0 ) + 1;

				if ( $reader->depth > 0 ) {
					$fields[ dirname( $path ) ][ Path::generalize( $reader->localName ) ] = true;
				}

				if ( $reader->hasAttributes ) {
					while ( $reader->moveToNextAttribute() ) {
						$fields[ $path ][ '@' . $reader->localName ] = true;
					}

					$reader->moveToElement();
				}
			}

			$this->check_errors( $seen >= self::GUESS_LIMIT );
		} finally {
			$reader->close();
			libxml_clear_errors();

			if ( null !== $repaired ) {
				wp_delete_file( $repaired );
			}
		}

		$found = array_filter( $count, static fn( $n, $path ) => $n >= 2 && count( $fields[ $path ] ?? array() ) >= 2, ARRAY_FILTER_USE_BOTH );

		foreach ( array_keys( $found ) as $outer ) {
			foreach ( array_keys( $found ) as $inner ) {
				if ( ! str_starts_with( $inner, $outer . '/' ) || ! isset( $found[ $outer ], $found[ $inner ] ) ) {
					continue;
				}

				// The step towards the inner element is not a field of the outer one's own.
				$step = Path::generalize( explode( '/', substr( $inner, strlen( $outer ) + 1 ) )[0] );
				$own  = count( array_diff_key( $fields[ $outer ], array( $step => true ) ) );

				$leaf = ! array_filter( array_keys( $fields[ $inner ] ), static fn( $f ) => '.' !== $f && '@' !== $f[0] );

				unset( $found[ $leaf || $count[ $inner ] <= $count[ $outer ] || $own > count( $fields[ $inner ] ) ? $inner : $outer ] );
			}
		}

		$best = '';

		foreach ( $found as $path => $n ) {
			if ( '' === $best || $n > $count[ $best ] || ( $n === $count[ $best ] && substr_count( $path, '/' ) < substr_count( $best, '/' ) ) ) {
				$best = $path;
			}
		}

		if ( '' === $best ) {
			throw new \RuntimeException( __( 'U XML-u nije pronađen element koji se ponavlja (zapis proizvoda). Upiši putanju do zapisa u izvoru, npr. /artikli/artikl.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $best;
	}

	/**
	 * A feed that claims UTF-8 (or nothing) but contains invalid bytes would stop the parser midway.
	 * Such a file is copied with the invalid bytes read as Windows-1250, and parsed again from the
	 * copy. Valid UTF-8 stays as it is, so a mostly correct feed keeps its letters.
	 *
	 * @return string|null The repaired copy, or null when the file is fine as it is.
	 */
	private function repair( string $file, string $encoding ): ?string {
		if ( '' !== $encoding && 'auto' !== $encoding && 'UTF-8' !== strtoupper( $encoding ) ) {
			return null;
		}

		$head = (string) file_get_contents( $file, false, null, 0, 200 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		if ( preg_match( '/<\?xml[^>]*encoding=["\']([^"\']+)/i', $head, $m ) && ! in_array( strtoupper( $m[1] ), array( 'UTF-8', 'UTF8' ), true ) ) {
			return null;
		}

		$in = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming.

		if ( false === $in ) {
			return null;
		}

		$out   = null;
		$copy  = '';
		$carry = '';
		$done  = 0;

		try {
			while ( ! feof( $in ) ) {
				$piece = $carry . (string) fread( $in, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$carry = '';

				// A character cut at the end of the piece is finished by the next one.
				for ( $cut = 1; ! feof( $in ) && $cut <= 3 && ! preg_match( '//u', $piece ); $cut++ ) {
					if ( preg_match( '//u', substr( $piece, 0, -$cut ) ) ) {
						$carry = substr( $piece, -$cut );
						$piece = substr( $piece, 0, -$cut );
					}
				}

				if ( ! preg_match( '//u', $piece ) ) {
					if ( null === $out ) {
						// wp_tempnam() lives in wp-admin: a background task (WP-Cron, Action Scheduler) has not loaded it.
						require_once ABSPATH . 'wp-admin/includes/file.php';
						$copy = wp_tempnam( 'cbc-utf8' );
						$out  = fopen( $copy, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

						// Everything before this piece was valid: copy it unchanged.
						$src = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
						stream_copy_to_stream( $src, $out, $done, 0 );
						fclose( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}

					$piece = self::fix_bytes( $piece );
				}

				if ( null !== $out ) {
					fwrite( $out, $piece ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				}

				$done += strlen( $piece );
			}
		} finally {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( null !== $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		if ( null === $out ) {
			return null;
		}

		$this->converted = true;

		return $copy;
	}

	/**
	 * Keeps runs of valid UTF-8 and reads only the bytes outside them as Windows-1250, so a feed
	 * on one line (Microline) does not lose the letters that were right.
	 */
	private static function fix_bytes( string $piece ): string {
		$valid = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

		return (string) preg_replace_callback(
			"/((?:{$valid})+)|([\x80-\xFF]+)/s",
			static fn( $m ) => '' !== $m[1] ? $m[1] : Csv::to_utf8( $m[2], 'Windows-1250' ),
			$piece
		);
	}

	private function open( string $file, string $encoding ): \XMLReader {
		libxml_use_internal_errors( true );
		libxml_clear_errors();

		$reader = new \XMLReader();
		$flags  = LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOCDATA;

		if ( ! $reader->open( $file, ( '' === $encoding || 'auto' === $encoding ) ? null : $encoding, $flags ) ) {
			throw new \RuntimeException( __( 'XML datoteku nije moguće otvoriti.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $reader;
	}

	/**
	 * @param bool $partial The file was not read to the end, so a missing end tag is not an error.
	 * @throws \RuntimeException On the first parse error.
	 */
	private function check_errors( bool $partial = false ): void {
		foreach ( libxml_get_errors() as $error ) {
			if ( LIBXML_ERR_WARNING === $error->level || $partial ) {
				continue;
			}

			/* translators: 1: line number, 2: parser message */
			throw new \RuntimeException( sprintf( __( 'Neispravan XML u retku %1$d: %2$s', 'connect-by-code' ), $error->line, trim( $error->message ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}
}
