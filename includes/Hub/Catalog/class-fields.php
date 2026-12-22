<?php
/**
 * Normalized product fields the wizard maps to WooCommerce. Every supplier fills a subset.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

class Fields {

	/**
	 * key => label, suggested WooCommerce target ('' = not imported). A picture list is suggested as the
	 * main photo and the gallery (its first address, then the rest), never as the legacy "Slike".
	 * Pieces go to the quantity, a level without pieces (MSAN 0–4) to the status with the supplier's
	 * recommended rules (Stock_Rules::recommended()); suggestions() changes that where the supplier's data means
	 * more. Where pieces exist describe() leaves availability out. Recommendations only: the shop changes
	 * them, and stock may stay unmapped.
	 *
	 * @var array<string, array{0: string, 1: string|list<string>}>
	 */
	private const ALL = array(
		'sku'               => array( 'SKU', 'sku' ),
		'name'              => array( 'Naziv', 'name' ),
		'price'             => array( 'Nabavna cijena', 'regular_price' ),
		'availability'      => array( 'Dostupnost', 'stock_status' ),
		'stock'             => array( 'Zaliha', 'stock_quantity' ),
		'ean'               => array( 'EAN / GTIN', 'global_unique_id' ),
		'brand'             => array( 'Brend', 'brand' ),
		'description'       => array( 'Opis', 'description' ),
		'short_description' => array( 'Kratki opis', 'short_description' ),
		'image'             => array( 'Slika', array( 'image', 'gallery' ) ),
		'gallery'           => array( 'Galerija slika', '' ),
		'specs'             => array( 'Specifikacije', 'specifications' ),
		'weight'            => array( 'Težina (kg)', 'weight' ),
		'length'            => array( 'Duljina (cm)', 'length' ),
		'width'             => array( 'Širina (cm)', 'width' ),
		'height'            => array( 'Visina (cm)', 'height' ),
		'model'             => array( 'Model', '' ),
		'part_no'           => array( 'Kataloški broj', '' ),
		'warranty'          => array( 'Jamstvo (mjeseci)', '' ),
		'retail_price'      => array( 'Preporučena MPC', '' ),
	);

	/**
	 * Suggestions of a Quick Connect supplier where its data means more than ALL says, by field key (a
	 * prepared key or a source field id):
	 * - MICROLINE quantityAvailable is pieces and -1 "only to order": the quantity, and the status rules
	 *   for the -1 (both from the same field: the pieces decide, the rules allow the order);
	 * - ALSO: the catalog's Status (Raspoloživo, Na upit) to the status with its rules. The pieces of the
	 *   optional sFTP stock.txt (AvailableQuantity) do not list every product: never suggested, the shop
	 *   maps them to the quantity itself when its file is reliable.
	 *
	 * @return array<string, string|list<string>>
	 */
	private static function suggestions( string $supplier ): array {
		switch ( $supplier ) {
			case 'microline':
				return array( 'stock' => array( 'stock_quantity', 'stock_status' ) );
			case 'also':
				return array(
					'stock'                                  => '',
					Source_Fields::id( 'katalog', 'Status' ) => 'stock_status',
				);
		}

		return array();
	}

	private const SAMPLE_LENGTH = 300;

	/**
	 * The mapping table: the fields of each source the connection reads, under their names and paths as
	 * they stand in the files. A prepared field is shown in the source of its place in the files and keeps
	 * its key (so saved mappings and their results stay):
	 * - one place: that source field (its raw duplicate is hidden);
	 * - several places: the first one, with the others named as its rule (a fallback, a unit), so the table
	 *   shows what the plugin reads; the other places stay listed as fields of their own;
	 * - a part of a field (one attribute of a list) by its path with the selecting condition.
	 * A field whose source is not connected is listed only when the saved mapping uses it.
	 *
	 * @param array<string, string>                            $labels  Prepared fields in display order: key => own label.
	 * @param array<string, mixed>|null                        $sample  Sample product from Store::sample_of().
	 * @param bool                                             $file    An own supplier: no suggested target.
	 * @param array<string, list<array{0: string, 1: string}>> $origins Prepared field => its [source, path] in the files, first the one it reads first.
	 * @param array<string, array{0: string, 1: string}>       $sources Source id => [name, file name], in order.
	 * @param list<array{0: string, 1: string}>                $links   [source, path] of the keys that join the sources.
	 * @param list<string>                                     $mapped  Keys the saved mapping uses: shown even when a duplicate.
	 * @return array{sources: list<array{id: string, name: string, file: string}>, fields: list<array{key: string, label: string, source: string, link: bool, rule: list<array{0: string, 1: string}>, target: string, sample: string}>}
	 */
	public static function describe( array $labels, ?array $sample, bool $file, int $connection, array $origins, array $sources, array $links = array(), array $mapped = array() ): array {
		$registry = self::registry( $connection );
		$suggest  = $file ? array() : self::suggestions( (string) Db::value( 'SELECT supplier FROM {connections} WHERE id = ?', array( $connection ) ) );
		$joins    = array();
		$taken    = array();
		$groups   = array_fill_keys( array_keys( $sources ), array() );

		foreach ( $links as [ $source, $path ] ) {
			$joins[ $source . "\n" . $path ] = true;
		}

		$merged = array();

		foreach ( self::places( $labels, $origins, $sources, $registry, $file ) as $key => [ $source, $path, $rule ] ) {
			$known = self::ALL[ $key ] ?? null;

			// A key the plugin fills from several source fields (one, else another) is no field of the
			// supplier (2.1.8): each of those fields is a row of its own, the recommendation goes to the
			// first one. A mapping saved on the key still shows it, marked for the shop to map a field.
			if ( array() !== $rule && ! self::unit_of( $path, $rule ) ) {
				if ( ! $file && is_array( $known ) ) {
					$merged[ Source_Fields::id( $source, $path ) ][] = $suggest[ $key ] ?? $known[1];
				}

				if ( ! in_array( $key, $mapped, true ) ) {
					continue;
				}

				$groups[ $source ][] = array(
					'key'    => $key,
					'label'  => $path,
					'source' => $source,
					'link'   => false,
					'rule'   => $rule,
					'merged' => true,
					'target' => '',
					'sample' => self::own_sample( $sample, $key, $source, $path, $file, $registry ),
				);
				continue;
			}

			// A field of a source that is not connected has no data; a saved mapping still shows it.
			if ( '' === $source ) {
				if ( ! in_array( $key, $mapped, true ) ) {
					continue;
				}

				$source = (string) array_key_first( $sources );
				$path   = $key;
			}

			$taken[ $source . "\n" . $path ] = true;
			$groups[ $source ][]              = array(
				'key'    => $key,
				'label'  => $path,
				'source' => $source,
				'link'   => isset( $joins[ $source . "\n" . $path ] ),
				'rule'   => $rule,
				'target' => ! $file && is_array( $known ) ? ( $suggest[ $key ] ?? $known[1] ) : '',
				'sample' => self::own_sample( $sample, $key, $source, $path, $file, $registry ),
			);
		}

		foreach ( $registry as $key => [ $source, $path, $example ] ) {
			// The supplier's own keys are listed as prepared fields; a field already shown under a prepared
			// key (or an own column shown under its key) is not listed twice unless the mapping uses it.
			if ( isset( $labels[ $key ] ) || '' === $source || ! isset( $groups[ $source ] ) ) {
				continue;
			}

			if ( isset( $taken[ $source . "\n" . $path ] ) && ! in_array( $key, $mapped, true ) ) {
				continue;
			}

			$groups[ $source ][] = array(
				'key'    => $key,
				'label'  => $path,
				'source' => $source,
				'link'   => isset( $joins[ $source . "\n" . $path ] ),
				'rule'   => array(),
				'target' => $suggest[ $key ] ?? self::targets( $merged[ $key ] ?? array() ),
				'sample' => self::example( null === $sample ? '' : self::sample( $sample, $key, $file ), $example ),
			);
		}

		$out  = array();
		$list = array();

		foreach ( $sources as $id => [ $name, $file_name ] ) {
			// Paths in order keep a field and its attributes together ("mass", "mass/@uom").
			usort( $groups[ $id ], static fn ( array $a, array $b ): int => strnatcasecmp( $a['label'], $b['label'] ) );

			$list[] = array(
				'id'   => (string) $id,
				'name' => (string) $name,
				'file' => (string) $file_name,
			);
			$out    = array_merge( $out, $groups[ $id ] );
		}

		return array(
			'sources' => $list,
			'fields'  => $out,
		);
	}

	/**
	 * The other places are the field's own unit (Microline warranty and warranty/@uom): one field read with
	 * its unit, not two fields.
	 *
	 * @param list<array{0: string, 1: string}> $rule
	 */
	private static function unit_of( string $path, array $rule ): bool {
		foreach ( $rule as [ , $other ] ) {
			if ( ! str_starts_with( $other, $path . '/@' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Recommended targets of merged keys moved to their first source field, as one target or a list.
	 *
	 * @param list<string|list<string>> $lists
	 * @return string|list<string>
	 */
	private static function targets( array $lists ) {
		$all = array_values( array_unique( array_filter( array_merge( ...array_map( static fn ( $t ): array => (array) $t, $lists ?: array( array() ) ) ), 'strlen' ) ) );

		return 1 === count( $all ) ? $all[0] : ( array() === $all ? '' : $all );
	}

	/**
	 * Prepared keys the plugin fills from several source fields (one, else another): no field of the
	 * supplier (2.1.8). A mapping saved on one keeps working; no new destination goes to it.
	 *
	 * @param array<string, string>                            $labels
	 * @param array<string, list<array{0: string, 1: string}>> $origins
	 * @param array<string, array{0: string, 1: string}>       $sources
	 * @return list<string>
	 */
	public static function merged( array $labels, array $origins, array $sources ): array {
		$out = array();

		foreach ( self::places( $labels, $origins, $sources, array(), false ) as $key => [ , $path, $rule ] ) {
			if ( array() !== $rule && ! self::unit_of( $path, $rule ) ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * Source field ids shown under a prepared key that reads exactly that field and nothing else => that
	 * key. A mapping saved on such an id means the prepared key. A key with a rule (more places) is not
	 * the same as its first field, so a mapping on that field stays the field.
	 *
	 * @param array<string, string>                            $labels
	 * @param array<string, list<array{0: string, 1: string}>> $origins
	 * @param array<string, array{0: string, 1: string}>       $sources
	 * @return array<string, string>
	 */
	public static function aliases( array $labels, array $origins, array $sources ): array {
		$out = array();

		foreach ( self::places( $labels, $origins, $sources, array(), false ) as $key => [ $source, $path, $rule ] ) {
			if ( '' !== $source && array() === $rule && ! str_contains( $path, '[' ) ) {
				$out[ Source_Fields::id( $source, $path ) ] = $key;
			}
		}

		return $out;
	}

	/**
	 * Where each prepared field is shown: [source, path, rule] of its first place in a connected source,
	 * the rule being its other places; ['', key, []] when none of its places is connected. An own
	 * supplier's column is where the registry saw it, else in the first source.
	 *
	 * @param array<string, string>                            $labels
	 * @param array<string, list<array{0: string, 1: string}>> $origins
	 * @param array<string, array{0: string, 1: string}>       $sources
	 * @param array<string, array{0: string, 1: string, 2: string}> $registry
	 * @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string}>}>
	 */
	private static function places( array $labels, array $origins, array $sources, array $registry, bool $file ): array {
		$out = array();

		foreach ( $labels as $key => $label ) {
			$key = (string) $key;

			// A column that names a secret (an own file's api_token) is never product data.
			if ( Source_Fields::secret( $key ) ) {
				continue;
			}

			// Pieces already cover stock. Availability stays on the row as on_request, not a second map.
			if ( 'availability' === $key && isset( $labels['stock'] ) ) {
				continue;
			}

			if ( $file ) {
				$seen        = $registry[ $key ] ?? null;
				$out[ $key ] = null !== $seen && isset( $sources[ $seen[0] ] ) ? array( $seen[0], $seen[1], array() ) : array( (string) array_key_first( $sources ), $key, array() );
				continue;
			}

			$places = array_values( array_filter( $origins[ $key ] ?? array(), static fn ( array $place ): bool => isset( $sources[ $place[0] ] ) ) );

			if ( array() === $places ) {
				$out[ $key ] = array( '', $key, array() );
				continue;
			}

			// The key joins the sources: each of its places is the same code, not a rule.
			$out[ $key ] = array( $places[0][0], $places[0][1], 'sku' === $key ? array() : array_slice( $places, 1 ) );
		}

		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}> key => [source, path, example], sources first.
	 */
	private static function registry( int $connection ): array {
		$out = array();

		if ( $connection > 0 ) {
			foreach ( Db::lists( 'SELECT field_key, source, path, sample FROM {catalog_fields} WHERE connection_id = ? ORDER BY source <> \'\', source, path', array( $connection ) ) as [ $key, $source, $path, $example ] ) {
				$out[ (string) $key ] = array( (string) $source, (string) $path, (string) $example );
			}
		}

		return $out;
	}

	/**
	 * Every field key the connection can map: the prepared ones and the registry's.
	 *
	 * @param array<string, string> $labels
	 * @return array<string, string>
	 */
	public static function mappable( int $connection, array $labels ): array {
		foreach ( Db::lists( 'SELECT field_key FROM {catalog_fields} WHERE connection_id = ?', array( $connection ) ) as [ $key ] ) {
			$labels[ (string) $key ] = $labels[ (string) $key ] ?? (string) $key;
		}

		return $labels;
	}

	/**
	 * The sample product's value, else the registry's first non-empty value of the field.
	 */
	/**
	 * The example of a row shown under a source field: that field's own value as the supplier gives it
	 * (2.1.8, every supplier), never a value the plugin prepared from it or from another place (a fallback,
	 * a unit, pieces of another file). The prepared value only where the source field has none recorded.
	 *
	 * @param array<string, mixed>|null                             $sample
	 * @param array<string, array{0: string, 1: string, 2: string}> $registry
	 */
	private static function own_sample( ?array $sample, string $key, string $source, string $path, bool $file, array $registry ): string {
		$id = $file || '' === $source ? '' : Source_Fields::id( $source, $path );

		if ( '' !== $id && ( isset( $registry[ $id ] ) || ( null !== $sample && array_key_exists( $id, $sample ) ) ) ) {
			return self::example( null === $sample ? '' : self::sample( $sample, $id, false ), $registry[ $id ][2] ?? '' );
		}

		return self::example( null === $sample ? '' : self::sample( $sample, $key, $file ), $registry[ $key ][2] ?? '' );
	}

	private static function example( string $own, string $registry ): string {
		if ( '' !== $own ) {
			return Source_Fields::mask( $own );
		}

		$text = trim( preg_replace( '/[ \t]+/u', ' ', strip_tags( $registry ) ) ?? '' );

		return mb_strlen( $text ) > self::SAMPLE_LENGTH ? mb_substr( $text, 0, self::SAMPLE_LENGTH ) . '…' : $text;
	}

	public static function known( string $key ): bool {
		return isset( self::ALL[ $key ] );
	}

	/**
	 * Short "Naziv: vrijednost" list for the fields table and the catalog window.
	 */
	public static function spec_preview( mixed $specs ): string {
		if ( ! is_array( $specs ) || array() === $specs ) {
			return '';
		}

		$pairs = array();

		foreach ( $specs as $spec ) {
			if ( ! is_array( $spec ) || ! isset( $spec[1], $spec[2] ) ) {
				continue;
			}

			$name  = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $spec[1] ) ) ?? '' );
			$value = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $spec[2] ) ) ?? '' );

			if ( '' === $name || '' === $value ) {
				continue;
			}

			$pairs[] = $name . ': ' . $value;
		}

		if ( array() === $pairs ) {
			return '';
		}

		$shown = array_slice( $pairs, 0, 3 );
		$text  = implode( "\n", $shown );
		$rest  = count( $pairs ) - count( $shown );

		if ( $rest > 0 ) {
			$text .= sprintf( "\n(%d ostalih)", $rest );
		}

		return $text;
	}

	/**
	 * @param array<string, mixed> $sample
	 */
	private static function sample( array $sample, string $key, bool $file ): string {
		$source = $file && is_array( $sample['source'] ?? null ) ? $sample['source'] : null;
		$value  = is_array( $source ) && array_key_exists( $key, $source ) ? $source[ $key ] : ( $sample[ $key ] ?? null );

		if ( 'specs' === $key && is_array( $value ) ) {
			return self::spec_preview( $value );
		}

		if ( is_array( $value ) && 'specs' !== $key ) {
			$parts = array();

			foreach ( $value as $part ) {
				if ( is_scalar( $part ) ) {
					$parts[] = (string) $part;
				}
			}

			$value = implode( ', ', $parts );
		}

		if ( is_array( $value ) && array_values( $value ) === $value && isset( $value[0] ) && is_string( $value[0] ) ) {
			$value = $value[0] . ( count( $value ) > 1 ? sprintf( ' (+%d)', count( $value ) - 1 ) : '' );
		}

		if ( is_bool( $value ) ) {
			$value = $value ? 'da' : 'ne';
		}

		if ( is_float( $value ) ) {
			$value = rtrim( rtrim( number_format( $value, 4, ',', '' ), '0' ), ',' );
		}

		$text = is_scalar( $value ) ? strip_tags( (string) $value ) : '';
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );

		return mb_strlen( $text ) > self::SAMPLE_LENGTH ? mb_substr( $text, 0, self::SAMPLE_LENGTH ) . '…' : $text;
	}
}
