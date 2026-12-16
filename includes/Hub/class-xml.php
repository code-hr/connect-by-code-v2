<?php
/**
 * Streaming reader for large supplier XML files: one element at a time, never the whole document.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Catalog\Run;

defined( 'ABSPATH' ) || exit;

class Xml {

	/**
	 * Calls $each for every element with this local name, wherever it sits.
	 *
	 * @param callable(\DOMElement): void $each
	 * @param string                        $pass A reading pass of a refresh that goes on where it stopped (Run).
	 * @return int Elements read.
	 */
	public static function each( string $file, string $name, callable $each, string $pass = '' ): int {
		return self::walk(
			$file,
			static fn ( string $local ): bool => $name === $local,
			true,
			static function ( \XMLReader $reader ) use ( $each ): void {
				$node = $reader->expand();

				if ( $node instanceof \DOMElement ) {
					$each( $node );
				}
			},
			$pass
		);
	}

	/**
	 * Calls $on with the reader on the start tag of every record. With $outermost a record's own content is
	 * skipped, else records inside records count too.
	 *
	 * In a pass of a refresh (Run) every record start is a boundary: a snapshot saves the record number, its
	 * place in the file (Xml_Cursor) and a hash of the record. The next slice reads from that place and goes
	 * on only when the record found there has the same hash; otherwise it counts records from the start, as
	 * a refresh without places does.
	 *
	 * @param callable(string): bool         $match Whether an element with this local name is a record.
	 * @param callable(\XMLReader): void     $on
	 * @param string                         $error Message of the supplier error when the file cannot be opened.
	 * @return int Records read.
	 * @throws Suppliers\Supplier_Error When the document breaks off before its root element closes (a cut or
	 *                                   broken file): the records read so far are never taken for the whole file.
	 */
	public static function walk( string $file, callable $match, bool $outermost, callable $on, string $pass = '', string $error = '' ): int {
		$cursor = '' === $pass ? null : Run::cursor( $pass );

		if ( true === $cursor ) {
			return 0;
		}

		$skip   = is_array( $cursor ) ? (int) $cursor['ordinal'] : 0;
		$place  = is_array( $cursor ) && is_array( $cursor['place'] ?? null ) ? $cursor['place'] : null;
		$reader = null;
		$lexer  = null;
		$found  = false;

		if ( null !== $place ) {
			$uri = Xml_Cursor::open( $file, $place );

			if ( null !== $uri ) {
				$reader = self::reader( $uri, $error );
				$found  = self::first( $reader, $match, count( $place['stack'] ) );

				if ( $found && md5( $reader->readOuterXml() ) === (string) $cursor['hash'] ) {
					$lexer = new Xml_Cursor( $file, $match, $outermost, $place );
					$skip  = 0;
				} else {
					$reader->close();
					$reader = null;
				}
			}
		}

		$ordinal = is_array( $cursor ) ? (int) $cursor['ordinal'] - $skip : 0;

		if ( null === $reader ) {
			$reader = self::reader( $file, $error );
			$lexer  = '' === $pass ? null : new Xml_Cursor( $file, $match, $outermost );
			$found  = $reader->read();
		}

		$count    = 0;
		$closed   = false;
		$internal = libxml_use_internal_errors( true );

		libxml_clear_errors();

		try {
			while ( $found ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType || ! $match( $reader->localName ) ) {
					$closed = $closed || self::root_closed( $reader );
					$found  = $reader->read();
					continue;
				}

				if ( $skip > 0 ) {
					--$skip;
				} else {
					if ( '' !== $pass ) {
						Run::boundary(
							$pass,
							static fn (): array => array(
								'ordinal' => $ordinal,
								'place'   => $lexer?->find( $ordinal ),
								'hash'    => md5( $reader->readOuterXml() ),
							)
						);
					}

					$on( $reader );

					if ( 0 === ++$count % 2000 ) {
						Worker::alive();
					}
				}

				++$ordinal;
				$closed = $closed || self::root_closed( $reader );
				$found  = $outermost ? $reader->next() : $reader->read();
			}
		} finally {
			$reader->close();
			$broken = self::fatal();
			libxml_use_internal_errors( $internal );
		}

		// Junk after a complete document changes nothing; a document that stops inside its root does.
		if ( $broken && ! $closed ) {
			throw new Suppliers\Supplier_Error( 'format', '' !== $error ? $error : 'Datoteka dobavljača je nepotpuna ili oštećena. Zadržan je zadnji ispravan katalog.' );
		}

		if ( '' !== $pass ) {
			Run::passed( $pass );
		}

		return $count;
	}

	/** The root element ended (or was empty): the document is whole. */
	public static function root_closed( \XMLReader $reader ): bool {
		return 0 === $reader->depth && ( \XMLReader::END_ELEMENT === $reader->nodeType || ( \XMLReader::ELEMENT === $reader->nodeType && $reader->isEmptyElement ) );
	}

	/** Whether libxml stopped on a fatal error since the last clear; the errors are cleared. */
	public static function fatal(): bool {
		$fatal = false;

		foreach ( libxml_get_errors() as $issue ) {
			$fatal = $fatal || LIBXML_ERR_FATAL === $issue->level;
		}

		libxml_clear_errors();

		return $fatal;
	}

	/**
	 * Moves a reader that starts at a place to the record there: the first record as deep as the place's
	 * ancestors (an ancestor may itself be a record when records nest).
	 */
	private static function first( \XMLReader $reader, callable $match, int $depth ): bool {
		while ( $reader->read() ) {
			if ( \XMLReader::ELEMENT === $reader->nodeType && $reader->depth === $depth && $match( $reader->localName ) ) {
				return true;
			}

			if ( $reader->depth > $depth ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * Whether an XML head declares entities or an external DTD (XXE, "billion laughs"). A bare
	 * <!DOCTYPE root> is harmless and stays allowed; no supplier feed seen uses either (15. 12. 2026.).
	 */
	public static function dtd( string $head ): bool {
		$head = str_replace( "\0", '', substr( $head, 0, 65536 ) );
		$at   = stripos( $head, '<!DOCTYPE' );

		if ( false === $at ) {
			return false;
		}

		$doctype = substr( $head, $at, 4096 );

		return 1 === preg_match( '/^<!DOCTYPE\s+[^\s>\[]+\s*(SYSTEM|PUBLIC|\[)/i', $doctype ) || false !== stripos( $head, '<!ENTITY' );
	}

	/**
	 * @throws Suppliers\Supplier_Error When the file declares entities or an external DTD.
	 */
	public static function refuse_dtd( string $file ): void {
		$handle = is_readable( $file ) ? fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return;
		}

		$head = (string) fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( self::dtd( $head ) ) {
			throw new Suppliers\Supplier_Error( 'format', 'XML datoteka sadrži DTD s entitetima ili vanjskom definicijom. Takav XML se iz sigurnosnih razloga ne čita.' );
		}
	}

	private static function reader( string $file, string $error ): \XMLReader {
		self::refuse_dtd( $file );

		$reader = new \XMLReader();

		if ( ! $reader->open( $file, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE ) ) {
			if ( '' !== $error ) {
				throw new Suppliers\Supplier_Error( 'format', $error );
			}

			throw new \RuntimeException( 'Cannot open ' . basename( $file ) );
		}

		return $reader;
	}

	/**
	 * Counts elements with this local name without building them.
	 */
	public static function count( string $file, string $name ): int {
		self::refuse_dtd( $file );

		$reader = new \XMLReader();

		if ( ! $reader->open( $file, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE ) ) {
			throw new \RuntimeException( 'Cannot open ' . basename( $file ) );
		}

		$count = 0;
		$found = $reader->read();

		try {
			while ( $found ) {
				if ( \XMLReader::ELEMENT === $reader->nodeType && $name === $reader->localName ) {
					++$count;
					$found = $reader->next();
					continue;
				}

				$found = $reader->read();
			}
		} finally {
			$reader->close();
		}

		return $count;
	}

	/**
	 * Child elements as name => trimmed text. The first one wins when a name repeats.
	 *
	 * @return array<string, string>
	 */
	public static function fields( \DOMElement $element ): array {
		$fields = array();

		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof \DOMElement && ! isset( $fields[ $child->localName ] ) ) {
				$fields[ $child->localName ] = trim( $child->textContent );
			}
		}

		return $fields;
	}
}
