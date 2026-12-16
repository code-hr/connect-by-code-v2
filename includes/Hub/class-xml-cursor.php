<?php
/**
 * Where a record of a large XML file starts, so a refresh goes on there instead of reading the file again.
 *
 * A small lexer reads the file once alongside the parser, from the last place it knows: it skips text,
 * comments, CDATA and processing instructions, reads tags with their quoted attribute values and counts the
 * records the reader counts (same element names, same nesting rule). It never decides what the data is: the
 * place it gives is checked against the record itself before it is used (Xml::each() compares the record the
 * parser reads there with the hash it saved), and anything it does not follow exactly (a DOCTYPE, an encoding
 * that is not ASCII-compatible, a broken tag) gives no place at all, so the reader counts records from the
 * start as before.
 *
 * Reading from a place: the XML declaration and the start tags of the record's ancestors, as they are in the
 * file (namespaces, xml:lang), then the file from the record on (stream cbc-xml://).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

final class Xml_Cursor {

	private const CHUNK = 1048576;

	private const PROTOCOL = 'cbc-xml';

	/** @var array<string, array{file: string, offset: int, head: string}> Open slices of the stream wrapper. */
	private static array $slices = array();

	/** @var resource|null */
	private $handle = null;

	private string $buffer = '';

	/** File offset of $buffer[0]. */
	private int $base = 0;

	private int $at = 0;

	private bool $eof = false;

	/** @var list<string> Raw start tags of the open elements. */
	private array $stack = array();

	/** Depth of the record the lexer is in, when nested records do not count (0: none). */
	private int $inside = 0;

	/** Records seen so far, counted from the start of the file. */
	private int $ordinal = 0;

	private bool $broken = false;

	/**
	 * @param callable(string): bool $match     Whether an element with this local name is a record.
	 * @param bool                   $outermost Records inside a record do not count (Xml::each), or they do (Custom_File).
	 * @param array{offset: int, stack: list<string>, ordinal: int}|null $from A place this lexer gave before.
	 */
	public function __construct( private string $file, private $match, private bool $outermost, ?array $from = null ) {
		$head = self::head( $file );

		if ( null === $head ) {
			$this->broken = true;

			return;
		}

		$handle = fopen( $file, 'rb' );

		if ( false === $handle ) {
			$this->broken = true;

			return;
		}

		$this->handle = $handle;

		if ( null !== $from ) {
			fseek( $handle, $from['offset'] );
			$this->base    = $from['offset'];
			$this->stack   = $from['stack'];
			$this->ordinal = $from['ordinal'];
		}
	}

	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * The place of record number $ordinal (from 0, counted from the start of the file), or null when the
	 * lexer cannot tell it.
	 *
	 * @return array{offset: int, stack: list<string>, ordinal: int}|null
	 */
	public function find( int $ordinal ): ?array {
		while ( ! $this->broken ) {
			$found = $this->next_record();

			if ( null === $found ) {
				return null;
			}

			if ( $found['ordinal'] === $ordinal ) {
				return $found;
			}

			if ( $found['ordinal'] > $ordinal ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * A stream that reads like the whole file but starts at the record: declaration, ancestors, record on.
	 *
	 * @param array{offset: int, stack: list<string>, ordinal: int} $place
	 */
	public static function open( string $file, array $place ): ?string {
		$head = self::head( $file );

		if ( null === $head ) {
			return null;
		}

		if ( ! in_array( self::PROTOCOL, stream_get_wrappers(), true ) ) {
			stream_wrapper_register( self::PROTOCOL, Xml_Slice::class );
		}

		$id                  = bin2hex( random_bytes( 8 ) );
		self::$slices[ $id ] = array(
			'file'   => $file,
			'offset' => $place['offset'],
			'head'   => $head . implode( '', $place['stack'] ),
		);

		return self::PROTOCOL . '://' . $id;
	}

	/**
	 * @return array{file: string, offset: int, head: string}|null
	 */
	public static function slice( string $uri ): ?array {
		$id = substr( $uri, strlen( self::PROTOCOL ) + 3 );

		return self::$slices[ $id ] ?? null;
	}

	public static function release( string $uri ): void {
		unset( self::$slices[ substr( $uri, strlen( self::PROTOCOL ) + 3 ) ] );
	}

	/**
	 * The XML declaration as it is in the file (with a UTF-8 byte order mark), or null when the file is not
	 * one the lexer follows exactly: another byte order mark, an encoding that is not ASCII-compatible, a
	 * DOCTYPE (entities a slice would lose).
	 */
	private static function head( string $file ): ?string {
		$start = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bom   = str_starts_with( $start, "\xEF\xBB\xBF" ) ? "\xEF\xBB\xBF" : '';
		$rest  = substr( $start, strlen( $bom ) );

		if ( str_starts_with( $start, "\xFE\xFF" ) || str_starts_with( $start, "\xFF\xFE" ) || str_starts_with( $start, "\x00" ) || false !== stripos( $start, '<!DOCTYPE' ) ) {
			return null;
		}

		if ( ! str_starts_with( $rest, '<?xml' ) ) {
			return $bom;
		}

		$end = strpos( $rest, '?>' );

		if ( false === $end ) {
			return null;
		}

		$declaration = substr( $rest, 0, $end + 2 );

		if ( preg_match( '/encoding\s*=\s*["\']([^"\']+)["\']/i', $declaration, $match ) && ! preg_match( '/^(utf-8|us-ascii|ascii|iso-8859-\d+|latin-?\d|windows-125\d|cp125\d)$/i', $match[1] ) ) {
			return null;
		}

		return $bom . $declaration;
	}

	/**
	 * The next record start, with the ancestors open at it.
	 *
	 * @return array{offset: int, stack: list<string>, ordinal: int}|null
	 */
	private function next_record(): ?array {
		while ( true ) {
			$this->trim();

			$lt = $this->seek( '<', $this->at );

			if ( null === $lt ) {
				return null;
			}

			$this->at = $lt;

			$this->have( $lt + 9 );

			$next = $this->buffer[ $lt + 1 ] ?? '';

			if ( '!' === $next ) {
				if ( '<!--' === substr( $this->buffer, $lt, 4 ) ) {
					$end = $this->seek( '-->', $lt + 4 );
					$len = 3;
				} elseif ( '<![CDATA[' === substr( $this->buffer, $lt, 9 ) ) {
					$end = $this->seek( ']]>', $lt + 9 );
					$len = 3;
				} else {
					return $this->fail();
				}

				if ( null === $end ) {
					return $this->fail();
				}

				$this->at = $end + $len;
				continue;
			}

			if ( '?' === $next ) {
				$end = $this->seek( '?>', $lt + 2 );

				if ( null === $end ) {
					return $this->fail();
				}

				$this->at = $end + 2;
				continue;
			}

			$end = $this->tag_end( $lt );

			if ( null === $end ) {
				return $this->fail();
			}

			$this->at = $end + 1;

			if ( '/' === $next ) {
				if ( array() === $this->stack ) {
					return $this->fail();
				}

				array_pop( $this->stack );

				if ( $this->inside > count( $this->stack ) ) {
					$this->inside = 0;
				}

				continue;
			}

			$raw   = substr( $this->buffer, $lt, $end - $lt + 1 );
			$empty = '/' === $this->buffer[ $end - 1 ];
			$name  = (string) strtok( substr( $raw, 1 ), " \t\r\n/>" );
			$local = false === strpos( $name, ':' ) ? $name : substr( $name, strrpos( $name, ':' ) + 1 );
			$found = null;

			if ( '' === $name ) {
				return $this->fail();
			}

			if ( ( 0 === $this->inside || ! $this->outermost ) && ( $this->match )( $local ) ) {
				$found = array(
					'offset'  => $this->base + $lt,
					'stack'   => $this->stack,
					'ordinal' => $this->ordinal++,
				);

				if ( $this->outermost && ! $empty ) {
					$this->inside = count( $this->stack ) + 1;
				}
			}

			if ( ! $empty ) {
				$this->stack[] = $raw;
			}

			if ( null !== $found ) {
				return $found;
			}
		}
	}

	/**
	 * The '>' that ends the tag at $lt, past quoted attribute values.
	 */
	private function tag_end( int $lt ): ?int {
		$at = $lt + 1;

		while ( true ) {
			$len = strcspn( $this->buffer, '"\'>', $at );

			if ( $at + $len >= strlen( $this->buffer ) ) {
				if ( ! $this->more() ) {
					return null;
				}

				continue;
			}

			$at  += $len;
			$char = $this->buffer[ $at ];

			if ( '>' === $char ) {
				return $at;
			}

			$close = $this->seek( $char, $at + 1 );

			if ( null === $close ) {
				return null;
			}

			$at = $close + 1;
		}
	}

	/**
	 * Position of $needle at or after $from in the buffer, reading more as needed.
	 */
	private function seek( string $needle, int $from ): ?int {
		while ( true ) {
			$found = strpos( $this->buffer, $needle, min( $from, strlen( $this->buffer ) ) );

			if ( false !== $found ) {
				return $found;
			}

			if ( ! $this->more() ) {
				return null;
			}
		}
	}

	private function have( int $length ): void {
		while ( strlen( $this->buffer ) <= $length && $this->more() ) {
			continue;
		}
	}

	/**
	 * Appends the next chunk; positions in the buffer stay valid until the next trim().
	 */
	private function more(): bool {
		if ( $this->eof || ! is_resource( $this->handle ) ) {
			return false;
		}

		$chunk = fread( $this->handle, self::CHUNK );

		if ( false === $chunk || '' === $chunk ) {
			$this->eof = true;

			return false;
		}

		$this->buffer .= $chunk;

		return true;
	}

	private function fail(): ?array {
		$this->broken = true;

		return null;
	}

	/**
	 * Drops what the lexer has passed, so the buffer holds about one chunk.
	 */
	private function trim(): void {
		if ( $this->at > self::CHUNK ) {
			$this->buffer = substr( $this->buffer, $this->at );
			$this->base  += $this->at;
			$this->at     = 0;
		}
	}
}
