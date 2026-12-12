<?php
/**
 * Streaming JSON: the file is read in blocks (Stream) and only one record is ever decoded, so a
 * feed of any size uses the memory of one record, like Xml and Csv. The path to the records is
 * walked key by key; each record is cut out whole (a balanced object or list, strings and escapes
 * respected) and decoded on its own with json_decode (big integers as text, so identifiers keep
 * every digit; strings keep leading zeros). Whatever lies around the records is checked for its
 * structure up to the end of the file, so a cut or broken file is an error, never a shorter feed.
 * A cursor (the byte after a record and the containers around the list) lets the next task go on
 * from there without reading the start again.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Json implements Reader_Interface {

	/** Values counted when looking for the records. */
	private const GUESS_LIMIT = 50000;

	private const STRING = '"(?:[^"\\\\]++|\\\\.)*+"';

	/** A whole object or list: strings are skipped as such, brackets balanced (possessive, no backtracking). */
	private const CONTAINER = '(?<v>\{(?:[^{}\[\]"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?&v))*+\}|\[(?:[^{}\[\]"]++|"(?:[^"\\\\]++|\\\\.)*+"|(?&v))*+\])';

	private const SCALAR = '-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null';

	public function records( string $file, array $options, array $from = array() ): \Generator {
		$encoding = (string) ( $options['encoding'] ?? '' );
		$record   = trim( (string) ( $options['record'] ?? '' ), '/' );
		$s        = new Stream( $file, (int) ( $from['offset'] ?? 0 ) );

		try {
			if ( $from ) {
				$stack = (string) $from['stack'];
				$first = false;
			} else {
				self::bom( $s );

				if ( '' === $record && '[' !== $s->peek() ) {
					$record = $this->guess_record( $file );
				}

				$stack = $this->enter( $s, '' === $record ? array() : explode( '/', $record ), $record );
				$first = true;
			}

			while ( true ) {
				$c = $s->peek();

				if ( ']' === $c ) {
					++$s->pos;
					break;
				}

				if ( ! $first ) {
					self::comma( $s, $c );
				}

				$first = false;
				$raw   = $this->value( $s );

				if ( '{' === $raw[0] || '[' === $raw[0] ) {
					yield array(
						'offset' => $s->offset(),
						'stack'  => $stack,
					) => new Array_Node( self::decode( $raw, $encoding ) );
				}
			}

			$this->finish( $s, substr( $stack, 0, -1 ) );
		} finally {
			$s->close();
		}
	}

	/**
	 * The longest list of objects, up to three levels down, as a path like data/items; '' when the
	 * top level is the list. Lists are counted up to GUESS_LIMIT values, so a large file is not
	 * read whole for this.
	 */
	public function guess_record( string $file ): string {
		$s = new Stream( $file );

		try {
			self::bom( $s );
			$c = $s->peek();

			if ( '[' === $c ) {
				return '';
			}

			if ( '{' !== $c ) {
				throw new \RuntimeException( __( 'JSON ne sadrži objekt ni popis.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$seen = 0;

			return $this->lists( $s, '', 0, $seen )[0];
		} finally {
			$s->close();
		}
	}

	/**
	 * @return array{0: string, 1: int} The best path in this object and its count.
	 */
	private function lists( Stream $s, string $prefix, int $level, int &$seen ): array {
		$best  = '';
		$count = 0;

		++$s->pos;

		for ( $n = 0; $seen < self::GUESS_LIMIT; $n++ ) {
			$c = $s->peek();

			if ( '}' === $c ) {
				++$s->pos;
				break;
			}

			if ( $n > 0 ) {
				self::comma( $s, $c );
			}

			$path = $prefix . $this->key( $s );
			$c    = $s->peek();
			$size = 0;
			$at   = $path;

			if ( '[' === $c ) {
				$size = $this->count( $s, $seen );
			} elseif ( '{' === $c && $level < 2 ) {
				[ $at, $size ] = $this->lists( $s, $path . '/', $level + 1, $seen );
			} else {
				$this->skip( $s );
			}

			if ( $size > $count ) {
				$best  = $at;
				$count = $size;
			}
		}

		return array( $best, $count );
	}

	/** Values in a list whose first value is an object or a list; 0 for any other list. */
	private function count( Stream $s, int &$seen ): int {
		$size    = 0;
		$objects = false;

		++$s->pos;

		for ( $n = 0; $seen < self::GUESS_LIMIT; $n++ ) {
			$c = $s->peek();

			if ( ']' === $c ) {
				++$s->pos;
				break;
			}

			if ( $n > 0 ) {
				self::comma( $s, $c );
				$c = $s->peek();
			}

			$objects = $objects || ( 0 === $n && ( '{' === $c || '[' === $c ) );

			$this->value( $s );
			++$size;
			++$seen;
		}

		return $objects ? $size : 0;
	}

	/**
	 * Walks the path from the top: object keys, or the index in a list.
	 *
	 * @return string The containers open around the list of records ({ or [ each), the list's own last.
	 * @throws \RuntimeException When the path leads to no list.
	 */
	private function enter( Stream $s, array $path, string $record ): string {
		$stack = '';

		foreach ( $path as $key ) {
			$c = $s->peek();

			if ( '{' === $c ) {
				++$s->pos;
				$stack .= '{';

				for ( $n = 0; ; $n++ ) {
					$c = $s->peek();

					if ( '}' === $c ) {
						self::missing( $record );
					}

					if ( $n > 0 ) {
						self::comma( $s, $c );
					}

					if ( $this->key( $s ) === $key ) {
						break;
					}

					$this->skip( $s );
				}
			} elseif ( '[' === $c && ctype_digit( $key ) ) {
				++$s->pos;
				$stack .= '[';

				for ( $n = 0; $n <= (int) $key; $n++ ) {
					$c = $s->peek();

					if ( ']' === $c ) {
						self::missing( $record );
					}

					if ( $n > 0 ) {
						self::comma( $s, $c );
					}

					if ( $n < (int) $key ) {
						$this->skip( $s );
					}
				}
			} else {
				self::missing( $record );
			}
		}

		if ( '[' !== $s->peek() ) {
			self::missing( $record );
		}

		++$s->pos;

		return $stack . '[';
	}

	/**
	 * After the list: the rest of the containers around it, and nothing after the top value.
	 *
	 * @throws \RuntimeException When the file is cut or broken.
	 */
	private function finish( Stream $s, string $stack ): void {
		while ( '' !== $stack ) {
			$c   = $s->peek();
			$top = substr( $stack, -1 );

			if ( ( '{' === $top ? '}' : ']' ) === $c ) {
				++$s->pos;
				$stack = substr( $stack, 0, -1 );
				continue;
			}

			self::comma( $s, $c );

			if ( '{' === $top ) {
				$this->key( $s );
			}

			$this->skip( $s );
		}

		if ( '' !== $s->peek() ) {
			self::broken( $s );
		}
	}

	/** One value, whole (a record). */
	private function value( Stream $s ): string {
		$c = $s->peek();
		$m = '' === $c ? null : $s->match( '/\G(?:' . ( '"' === $c ? self::STRING : ( '{' === $c || '[' === $c ? self::CONTAINER : self::SCALAR ) ) . ')/s' );

		if ( null === $m ) {
			self::broken( $s );
		}

		return $m[0];
	}

	/**
	 * Skips one value of any size (what is not on the way to the records): only one string is in
	 * memory at a time, brackets must pair up.
	 */
	private function skip( Stream $s ): void {
		$c = $s->peek();

		if ( '{' !== $c && '[' !== $c ) {
			$this->value( $s );

			return;
		}

		$open = '';

		do {
			$c = $s->buf[ $s->pos ];

			if ( '"' === $c ) {
				if ( null === $s->match( '/\G' . self::STRING . '/s' ) ) {
					self::broken( $s );
				}
			} elseif ( '{' === $c || '[' === $c ) {
				$open .= $c;
				++$s->pos;
			} else {
				if ( '' === $open || ( '}' === $c ) !== ( '{' === substr( $open, -1 ) ) ) {
					self::broken( $s );
				}

				$open = substr( $open, 0, -1 );
				++$s->pos;
			}

			while ( '' !== $open && ( $s->pos += strcspn( $s->buf, '{}[]"', $s->pos ) ) >= strlen( $s->buf ) ) {
				if ( ! $s->more() ) {
					self::broken( $s );
				}
			}
		} while ( '' !== $open );
	}

	/** An object's key and its colon. */
	private function key( Stream $s ): string {
		$m = '"' === $s->peek() ? $s->match( '/\G(' . self::STRING . ')\s*:/s' ) : null;

		if ( null === $m ) {
			self::broken( $s );
		}

		return (string) json_decode( $m[1], false, 2, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	private static function comma( Stream $s, string $c ): void {
		if ( ',' !== $c ) {
			self::broken( $s );
		}

		++$s->pos;
	}

	private static function bom( Stream $s ): void {
		$s->more();

		if ( str_starts_with( $s->buf, "\xEF\xBB\xBF" ) ) {
			$s->pos = 3;
		}
	}

	private static function decode( string $raw, string $encoding ): array {
		if ( ( '' !== $encoding && 'auto' !== $encoding && 'UTF-8' !== strtoupper( $encoding ) ) || ! preg_match( '//u', $raw ) ) {
			$raw = Csv::to_utf8( $raw, ( '' === $encoding || 'auto' === $encoding ) ? 'Windows-1250' : $encoding );
		}

		try {
			return (array) json_decode( $raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		} catch ( \JsonException $e ) {
			/* translators: %s: parser message */
			throw new \RuntimeException( sprintf( __( 'Neispravan JSON: %s', 'connect-by-code' ), $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}

	/**
	 * @throws \RuntimeException Always.
	 */
	private static function broken( Stream $s ): void {
		/* translators: %s: byte offset */
		throw new \RuntimeException( sprintf( __( 'Neispravan ili nepotpun JSON (oko bajta %s): datoteka je oštećena ili prekinuta.', 'connect-by-code' ), number_format_i18n( $s->offset() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}

	/**
	 * @throws \RuntimeException Always.
	 */
	private static function missing( string $record ): void {
		/* translators: %s: path in the JSON */
		throw new \RuntimeException( sprintf( __( 'Na putanji "%s" u JSON-u nema popisa zapisa.', 'connect-by-code' ), $record ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}
}
