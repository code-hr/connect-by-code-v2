<?php
/**
 * Every field of a supplier's record as it stands in the source file: XML elements and attributes, JSON
 * keys, CSV columns, at any depth. A field's id is stable and tells its source and full path apart, so
 * two files with a field of the same name are two fields. Repeated elements and lists become a list of
 * values under one path. The ids pass WordPress's sanitize_key(), so the V1 mapping keeps them as they are.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

final class Source_Fields {

	/**
	 * Source id of a supplier's per item details (one answer per product, asked for by its key). Their
	 * fields reach a product through catalog_products.details, not its content.
	 */
	public const PER_ITEM = 'detalji';

	/**
	 * Keys of the connection's per item fields that the mapping uses.
	 *
	 * @param array<string, mixed> $fields Saved mapping: key => target(s).
	 * @return list<string>
	 */
	public static function per_item_mapped( int $connection, array $fields ): array {
		$used = array_keys( array_filter( $fields, static fn ( $target ): bool => '' !== $target && array() !== $target && null !== $target ) );

		if ( array() === $used ) {
			return array();
		}

		$keys = Db::column(
			'SELECT field_key FROM {catalog_fields} WHERE connection_id = ? AND source = ? AND field_key IN (' . implode( ', ', array_fill( 0, count( $used ), '?' ) ) . ')',
			array_merge( array( $connection, self::PER_ITEM ), array_map( 'strval', $used ) )
		);

		return array_values( array_map( 'strval', $keys ) );
	}

	/** Longest value kept per field, in bytes; a longer one is cut at a character. */
	private const MAX_VALUE = 65535;

	/** Values kept of one repeated field. */
	private const MAX_LIST = 200;

	/** Deepest path followed below the record. */
	private const MAX_DEPTH = 8;

	/** @var array<string, array{0: string, 1: string}> id => [source, path] of the fields read in this process. */
	private static array $origins = array();

	/** @var array<string, array<string, string>> source => an own supplier's column key => its name as in the file. */
	private static array $names = array();

	/** Forgets the fields read so far: each job reads its own connection's files (one process runs several jobs). */
	public static function reset(): void {
		self::$origins = array();
		self::$names   = array();
	}

	/**
	 * An own supplier's first level column: its key (Custom_File::key(), lowercase) and its name as in the
	 * file. The key stays the field's id, so saved mappings keep working; the catalog's column wins the
	 * key over a price list column of the same name, as the product row does (Custom_Catalog::with_offer()).
	 */
	public static function name( string $key, string $source, string $name, bool $primary ): void {
		if ( '' === $key ) {
			return;
		}

		self::$names[ $source ][ $key ] = $name;

		if ( ! isset( self::$origins[ $key ] ) || ( $primary && self::$origins[ $key ][0] !== $source ) ) {
			self::$origins[ $key ] = array( $source, $name );
		}
	}

	/**
	 * @return array<string, string> An own supplier's column keys of a source read in this process => names as in the file.
	 */
	public static function names( string $source ): array {
		return self::$names[ $source ] ?? array();
	}

	public static function id( string $source, string $path ): string {
		return 'f' . substr( md5( $source . "\n" . $path ), 0, 12 );
	}

	/**
	 * @return array{0: string, 1: string}|null Source and path of a field read in this process.
	 */
	public static function origin( string $id ): ?array {
		return self::$origins[ $id ] ?? null;
	}

	/**
	 * A short example of a value for the mapping table: the first values of a list, no secret in an address.
	 */
	public static function sample( mixed $value ): string {
		$parts = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $part ) {
			if ( is_bool( $part ) ) {
				$part = $part ? '1' : '0';
			}

			if ( is_scalar( $part ) && '' !== trim( (string) $part ) ) {
				$parts[] = trim( (string) $part );
			}

			if ( count( $parts ) >= 3 ) {
				break;
			}
		}

		return mb_substr( self::mask( implode( "\n", $parts ) ), 0, 300 );
	}

	/**
	 * A text without the secret values of the addresses in it (login, token, signature parameters).
	 */
	public static function mask( string $text ): string {
		return (string) preg_replace_callback(
			'/([?&])([^=&#\s]*(?:token|key|pass|pwd|secret|sig|auth|session)[^=&#\s]*)=[^&#\s]*/i',
			static fn ( array $match ): string => $match[1] . $match[2] . '=…',
			$text
		);
	}

	/**
	 * A field that names a secret is never listed as product data.
	 */
	public static function secret( string $path ): bool {
		return 1 === preg_match( '/(password|passwd|secret|token|api_?key|private_?key)/i', $path );
	}

	/**
	 * Fields of an XML record. Paths are relative to the record: "name", "Images/Image", "@id", "warranty/@uom".
	 *
	 * @param string $base   Address relative picture paths are resolved against ('' keeps them).
	 * @param bool   $nested Only fields below the first level and repeated ones (an own supplier keeps its first level as before).
	 * @return array<string, string|list<string>>
	 */
	public static function xml( \DOMElement $element, string $source, string $base = '', bool $nested = false ): array {
		$values = array();
		self::walk_xml( $element, '', $values, 0 );

		return self::pack( $values, $source, $base, $nested );
	}

	/**
	 * Every field of an XML record by its path, for a row kept until a product is written (a price list
	 * row in a Lookup): data() turns it into fields with the same ids as xml().
	 *
	 * @return array<string, string|list<string>>
	 */
	public static function paths( \DOMElement $element ): array {
		$values = array();
		self::walk_xml( $element, '', $values, 0 );

		return array_map( static fn ( array $list ) => 1 === count( $list ) ? $list[0] : $list, $values );
	}

	/**
	 * Fields of a decoded JSON object or a CSV/price row. Paths join keys with "/"; lists keep one path.
	 *
	 * @param array<string|int, mixed> $item
	 * @return array<string, string|list<string>>
	 */
	public static function data( array $item, string $source, string $base = '', bool $nested = false ): array {
		$values = array();
		self::walk_data( $item, '', $values, 0 );

		return self::pack( $values, $source, $base, $nested );
	}

	/**
	 * @param array<string, list<string>> $values
	 */
	private static function walk_xml( \DOMElement $element, string $path, array &$values, int $depth ): void {
		$prefix = '' === $path ? '' : $path . '/';

		foreach ( $element->attributes ?? array() as $attribute ) {
			self::put( $values, $prefix . '@' . $attribute->nodeName, (string) $attribute->nodeValue );
		}

		$children = false;

		foreach ( $element->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$children = true;

			if ( $depth < self::MAX_DEPTH ) {
				self::walk_xml( $child, $prefix . $child->nodeName, $values, $depth + 1 );
			}
		}

		if ( ! $children && '' !== $path ) {
			self::put( $values, $path, $element->textContent );
		}
	}

	/**
	 * @param array<string|int, mixed>   $item
	 * @param array<string, list<string>> $values
	 */
	private static function walk_data( array $item, string $path, array &$values, int $depth ): void {
		$list = array_is_list( $item );

		foreach ( $item as $name => $value ) {
			$at = $list ? $path : ( '' === $path ? (string) $name : $path . '/' . $name );

			if ( '' === $at ) {
				continue;
			}

			if ( is_array( $value ) ) {
				if ( $depth < self::MAX_DEPTH ) {
					self::walk_data( $value, $at, $values, $depth + 1 );
				}

				continue;
			}

			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}

			if ( is_scalar( $value ) || null === $value ) {
				self::put( $values, $at, (string) $value );
			}
		}
	}

	/**
	 * @param array<string, list<string>> $values
	 */
	private static function put( array &$values, string $path, string $value ): void {
		if ( count( $values[ $path ] ?? array() ) < self::MAX_LIST ) {
			$value             = trim( $value );
			$values[ $path ][] = strlen( $value ) > self::MAX_VALUE ? mb_strcut( $value, 0, self::MAX_VALUE, 'UTF-8' ) : $value;
		}
	}

	/**
	 * @param array<string, list<string>> $values
	 * @return array<string, string|list<string>>
	 */
	private static function pack( array $values, string $source, string $base, bool $nested ): array {
		$out = array();

		foreach ( $values as $path => $list ) {
			if ( $nested && ! str_contains( $path, '/' ) && 1 === count( $list ) ) {
				continue;
			}

			if ( '' !== $base ) {
				$list = array_map( static fn ( string $value ): string => Images::absolute( $value, $base ), $list );
			}

			$id                    = self::id( $source, $path );
			self::$origins[ $id ] = array( $source, $path );
			$out[ $id ]            = 1 === count( $list ) ? $list[0] : $list;
		}

		return $out;
	}
}
