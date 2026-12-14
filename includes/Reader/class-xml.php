<?php
/**
 * Streaming XML. The file is read in blocks (Stream) and cut into records by their bytes: only the
 * elements on the way to the records are followed tag by tag, a record or any other element is
 * passed whole up to its own end tag (comments, CDATA and nested elements of the same name
 * respected). About a megabyte of records at a time is then parsed by XMLReader as a small document
 * of its own: the file's prolog (declaration, encoding, DOCTYPE), the start tags of the elements
 * around the records (namespaces, attributes) and the records' bytes as they are. So a feed of any
 * size uses the memory of one batch, and a cursor (the byte after a record, the open elements, the
 * attributes above) lets the next task go on from there without reading the start again. A feed
 * that claims UTF-8 (or nothing) but has invalid bytes is read with those bytes as Windows-1250,
 * batch by batch, without a copy of the file. A cut or broken file is an error, never a shorter feed.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Xml implements Reader_Interface {

	/** Elements read when looking for the records. */
	private const GUESS_LIMIT = 50000;

	/** Bytes from the start of a file read when looking for the records. */
	private const GUESS_BYTES = 8 * 1024 * 1024;

	/** Bytes of records parsed together. */
	private const BATCH = 1048576;

	private const FLAGS = LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE | LIBXML_NOCDATA;

	/** A start tag: its name, its attributes (a quoted value may hold ">"), and "/" when empty. */
	private const TAG = '/\G<([^\s\/>]+)(?:\s+[^\s=\/>]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s*(\/?)>/';

	/** Set when the file claimed UTF-8 but was not, and its invalid bytes were read as Windows-1250. */
	public bool $converted = false;

	public function records( string $file, array $options, array $from = array() ): \Generator {
		$record = trim( (string) ( $options['record'] ?? '' ), '/' );

		if ( '' === $record ) {
			$record = trim( $this->guess_record( $file ), '/' );
		}

		$target   = explode( '/', $record );
		$depth    = count( $target ) - 1;
		$encoding = (string) ( $options['encoding'] ?? '' );
		$encoding = '' === $encoding || 'auto' === $encoding ? null : $encoding;
		$s        = new Stream( $file, (int) ( $from['offset'] ?? 0 ) );
		$open     = (array) ( $from['open'] ?? array() );
		$above    = (array) ( $from['above'] ?? array() );
		$dom      = new \DOMDocument();

		try {
			$prolog = $from ? (string) $from['prolog'] : $this->prolog( $s );
			$fix    = null === $encoding && ! preg_match( '/<\?xml[^>]*encoding=["\'](?!utf-?8["\'])/i', $prolog );

			while ( true ) {
				$start   = $s->offset();
				$s->hold = $start;
				$before  = $open;
				$ends    = array();

				while ( $s->offset() - $start < self::BATCH && $this->next( $s, $open, $target, $depth ) ) {
					$ends[] = array( $s->offset(), $open );
				}

				if ( ! $ends ) {
					break;
				}

				$doc = $prolog . implode( '', array_column( $before, 1 ) ) . substr( $s->buf, $start - $s->base, $s->offset() - $start ) . implode( '', array_map( static fn( $o ) => '</' . $o[0] . '>', array_reverse( $open ) ) );

				$s->hold = -1;

				if ( $fix && ! preg_match( '//u', $doc ) ) {
					$doc             = self::fix_bytes( $doc );
					$this->converted = true;
				}

				$i = 0;

				foreach ( $this->batch( $doc, $encoding, $target, $depth, $dom, $above, $start ) as $node ) {
					if ( ! isset( $ends[ $i ] ) ) {
						self::broken( $start );
					}

					if ( $node ) {
						yield array(
							'offset' => $ends[ $i ][0],
							'open'   => $ends[ $i ][1],
							'above'  => $above,
							'prolog' => $prolog,
						) => $node;
					}

					++$i;
				}

				if ( count( $ends ) !== $i ) {
					self::broken( $start );
				}
			}
		} finally {
			$s->close();
			libxml_clear_errors();
		}
	}

	/**
	 * The records of one batch, parsed by XMLReader, in order; null for a record it could not
	 * expand (its error follows). The attributes of the elements above the records go to $above.
	 *
	 * @return \Generator<int, Xml_Node|null>
	 */
	private function batch( string $doc, ?string $encoding, array $target, int $depth, \DOMDocument $dom, array &$above, int $start ): \Generator {
		libxml_use_internal_errors( true );
		libxml_clear_errors();

		$reader = new \XMLReader();

		if ( ! $reader->XML( $doc, $encoding, self::FLAGS ) ) {
			throw new \RuntimeException( __( 'XML datoteku nije moguće otvoriti.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$stack = array();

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
					$element = @$reader->expand( $dom ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

					yield $element instanceof \DOMElement ? new Xml_Node( $element, $above ) : null;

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

			$this->check_errors( false, $start );
		} finally {
			$reader->close();
		}
	}

	/**
	 * Everything before the top element (declaration, comments, DOCTYPE), as it is.
	 *
	 * @throws \RuntimeException When there is no top element or the file is not 8-bit text.
	 */
	private function prolog( Stream $s ): string {
		$s->hold = 0;
		$s->more();
		self::eight_bit( $s->buf );

		while ( true ) {
			if ( ! $s->past( '<' ) ) {
				self::broken( 0 );
			}

			--$s->pos;

			if ( strlen( $s->buf ) - $s->pos < 9 ) {
				$s->more();
			}

			$head = substr( $s->buf, $s->pos, 9 );

			if ( str_starts_with( $head, '<?' ) ) {
				$ok = $s->past( '?>' );
			} elseif ( str_starts_with( $head, '<!--' ) ) {
				$ok = $s->past( '-->' );
			} elseif ( str_starts_with( $head, '<!' ) ) {
				// DOCTYPE, with an internal subset in [ ] that may hold ">".
				$ok = $s->match( '/\G<!DOCTYPE(?:[^\[>"\']++|"[^"]*"|\'[^\']*\')*+(?:\[(?:[^\]"\']++|"[^"]*"|\'[^\']*\')*+\])?\s*>/i' );
			} else {
				$prolog  = substr( $s->buf, 0, $s->pos );
				$s->hold = -1;

				return $prolog;
			}

			if ( ! $ok ) {
				self::broken( 0 );
			}
		}
	}

	/**
	 * Follows the tags up to the end of the next record (true), or to the end of the file (false).
	 * Only elements on the way to the records stay open; any other element is passed whole.
	 *
	 * @param array $open The open elements on the way: name, start tag, local name.
	 * @throws \RuntimeException When the file is cut or broken.
	 */
	private function next( Stream $s, array &$open, array $target, int $depth ): bool {
		while ( true ) {
			if ( ! $s->past( '<' ) ) {
				if ( $open ) {
					self::broken( $s->offset() );
				}

				return false;
			}

			--$s->pos;

			if ( strlen( $s->buf ) - $s->pos < 9 ) {
				$s->more();
			}

			$head = substr( $s->buf, $s->pos, 9 );

			if ( str_starts_with( $head, '<!--' ) || str_starts_with( $head, '<![CDATA[' ) || str_starts_with( $head, '<?' ) ) {
				if ( ! $s->past( str_starts_with( $head, '<!--' ) ? '-->' : ( '<?' === substr( $head, 0, 2 ) ? '?>' : ']]>' ) ) ) {
					self::broken( $s->offset() );
				}

				continue;
			}

			if ( str_starts_with( $head, '</' ) ) {
				$end = $s->match( '/\G<\/([^\s>]+)\s*>/' );
				$top = array_pop( $open );

				if ( null === $end || null === $top || $top[0] !== $end[1] ) {
					self::broken( $s->offset() );
				}

				continue;
			}

			$tag = $s->match( self::TAG );

			if ( null === $tag ) {
				self::broken( $s->offset() );
			}

			$name  = $tag[1];
			$local = false === strpos( $name, ':' ) ? $name : substr( $name, strpos( $name, ':' ) + 1 );
			$level = count( $open );
			$on    = $level <= $depth && $target[ $level ] === $local;

			if ( $on && $level < $depth && '/' !== $tag[2] ) {
				$open[] = array( $name, $tag[0], $local );
				continue;
			}

			if ( '/' !== $tag[2] ) {
				$this->close( $s, $name );
			}

			if ( $on && $level === $depth ) {
				return true;
			}
		}
	}

	/**
	 * Moves past the end tag of the element whose start tag was just read.
	 *
	 * @throws \RuntimeException When the file ends first.
	 */
	private function close( Stream $s, string $name ): void {
		$q     = preg_quote( $name, '/' );
		$find  = '/<(?:(\/)' . $q . '\s*>|' . $q . '[\s\/>]|!\[CDATA\[|!--|\?)/';
		$level = 1;

		while ( true ) {
			if ( ! preg_match( $find, $s->buf, $m, PREG_OFFSET_CAPTURE, $s->pos ) ) {
				$s->pos = max( $s->pos, strlen( $s->buf ) - strlen( $name ) - 12 );

				if ( ! $s->more() ) {
					self::broken( $s->offset() );
				}

				continue;
			}

			$s->pos = $m[0][1];
			$token  = $m[0][0];

			if ( '<![CDATA[' === $token || '<!--' === $token || '<?' === $token ) {
				if ( ! $s->past( '<?' === $token ? '?>' : ( '<!--' === $token ? '-->' : ']]>' ) ) ) {
					self::broken( $s->offset() );
				}
			} elseif ( isset( $m[1] ) && '/' === $m[1][0] ) {
				$s->pos += strlen( $token );

				if ( 0 === --$level ) {
					return;
				}
			} else {
				$tag = $s->match( self::TAG );

				if ( null === $tag ) {
					self::broken( $s->offset() );
				}

				$level += '/' === $tag[2] ? 0 : 1;
			}
		}
	}

	/**
	 * @throws \RuntimeException For a file in UTF-16 or UTF-32: records are cut by their bytes.
	 */
	private static function eight_bit( string $head ): void {
		if ( preg_match( '/^(?:\xFF\xFE|\xFE\xFF|\x00)|^.\x00/s', $head ) ) {
			throw new \RuntimeException( __( 'XML je u kodiranju UTF-16 ili UTF-32, koje nije podržano. Zatraži od dobavljača feed u UTF-8 (ili drugom 8-bitnom kodiranju).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}

	/**
	 * @throws \RuntimeException Always.
	 */
	private static function broken( int $offset ): void {
		/* translators: %s: byte offset */
		throw new \RuntimeException( sprintf( __( 'Neispravan ili nepotpun XML (oko bajta %s): datoteka je oštećena ili prekinuta.', 'connect-by-code' ), number_format_i18n( $offset ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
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
		$head = (string) file_get_contents( $file, false, null, 0, self::GUESS_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, its start only.
		$cut  = strlen( $head ) >= self::GUESS_BYTES;

		self::eight_bit( $head );

		if ( ! preg_match( '//u', $head ) && ! preg_match( '/^[^>]*<\?xml[^>]*encoding=["\'](?!utf-?8["\'])/i', $head ) ) {
			$head = self::fix_bytes( $head );
		}

		libxml_use_internal_errors( true );
		libxml_clear_errors();

		$reader = new \XMLReader();

		if ( ! $reader->XML( $head, null, self::FLAGS ) ) {
			throw new \RuntimeException( __( 'XML datoteku nije moguće otvoriti.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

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

			$this->check_errors( $cut || $seen >= self::GUESS_LIMIT );
		} finally {
			$reader->close();
			libxml_clear_errors();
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

	/**
	 * @param bool     $partial The file was not read to the end, so a missing end tag is not an error.
	 * @param int|null $offset  The batch's first byte in the file (records()); null: the start (guess_record()).
	 * @throws \RuntimeException On the first parse error.
	 */
	private function check_errors( bool $partial = false, ?int $offset = null ): void {
		foreach ( libxml_get_errors() as $error ) {
			if ( LIBXML_ERR_WARNING === $error->level || $partial ) {
				continue;
			}

			if ( null !== $offset ) {
				/* translators: 1: byte offset, 2: parser message */
				throw new \RuntimeException( sprintf( __( 'Neispravan XML u zapisima od bajta %1$s: %2$s', 'connect-by-code' ), number_format_i18n( $offset ), trim( $error->message ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			/* translators: 1: line number, 2: parser message */
			throw new \RuntimeException( sprintf( __( 'Neispravan XML u retku %1$d: %2$s', 'connect-by-code' ), $error->line, trim( $error->message ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}
}
