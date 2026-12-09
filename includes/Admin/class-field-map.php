<?php
/**
 * Field mapping of a profile's sources, shared by the wizard (step 3) and the supplier page: the
 * view gives each normalized field its feed fields (indexes into the detected fields) or, when the
 * spec is more than a plain choice (a suffix, a prefix, a fallback list…), keeps it as it is with a
 * summary. A source shows the rows of its role (catalog or price list) and whatever it already maps;
 * one row "Zaliha" stands for stock and in_stock. Conversions are edited in the same place: the
 * values that mean "in stock", the separator of category levels and whether the recommended price
 * includes VAT. Unchanged rows give back the spec they came from, so a template saved without
 * changes stays the template.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;

defined( 'ABSPATH' ) || exit;

class Field_Map {

	/** Fields every profile needs (besides stock or in_stock), from any of its sources. */
	public const REQUIRED = array( 'sku', 'name', 'cost' );

	/** Fields that take several feed fields: category levels, images. */
	public const LISTS = array( 'category_path', 'images' );

	/** Rows of each role; a profile with one source shows them all. */
	public const ROLES = array(
		'catalog'     => array( 'sku', 'name', 'category_path', 'images', 'description', 'brand', 'ean', 'attributes' ),
		'price_stock' => array( 'sku', 'cost', 'stock', 'msrp' ),
	);

	/** Rows marked required, by role ('' is a profile with one source). */
	private const NEEDED = array(
		'catalog'     => array( 'sku', 'name' ),
		'price_stock' => array( 'sku', 'cost', 'stock' ),
		''            => array( 'sku', 'name', 'cost', 'stock' ),
	);

	/** Rows shown even when not mapped, besides the required ones; the rest folds under "Dodatna polja". */
	private const SHOWN = array( 'category_path', 'images' );

	private const NUMERIC = array( 'int', 'decimal' );

	/** @return array<string, string> The rows: normalized fields with their labels; "Zaliha" is stock and in_stock. */
	public static function labels(): array {
		return array(
			'sku'           => __( 'Šifra (SKU)', 'connect-by-code' ),
			'name'          => __( 'Naziv', 'connect-by-code' ),
			'category_path' => __( 'Kategorija', 'connect-by-code' ),
			'images'        => __( 'Slike', 'connect-by-code' ),
			'cost'          => __( 'Nabavna cijena', 'connect-by-code' ),
			'stock'         => __( 'Zaliha', 'connect-by-code' ),
			'description'   => __( 'Opis', 'connect-by-code' ),
			'brand'         => __( 'Brend', 'connect-by-code' ),
			'ean'           => __( 'EAN / barkod', 'connect-by-code' ),
			'msrp'          => __( 'Preporučena MPC', 'connect-by-code' ),
			'attributes'    => __( 'Svojstva', 'connect-by-code' ),
		);
	}

	/**
	 * One source for the component.
	 *
	 * @param array $source Source as in the profile JSON, with the fields to show.
	 * @param array $scan   Its probe: detected fields, records, cut.
	 * @param bool   $single The profile has only this source: every row is shown.
	 * @param string $from   Where the fields come from: template, suggestion or saved.
	 * @return array{id: string, label: string, format: string, records: int, cut: bool, keep: string, saved: bool, fields: array, rows: array, unused: int[], vat: bool}
	 */
	public static function view( array $source, array $scan, bool $single, string $from ): array {
		$found  = (array) ( $scan['fields'] ?? array() );
		$fields = (array) $source['fields'];
		$role   = $single ? '' : ( 'price_stock' === ( $source['role'] ?? '' ) ? 'price_stock' : 'catalog' );
		$mapped = array_map( static fn( $t ) => 'in_stock' === $t ? 'stock' : $t, array_keys( $fields ) );
		$rows   = array();

		foreach ( array_keys( self::labels() ) as $target ) {
			if ( '' !== $role && ! in_array( $target, self::ROLES[ $role ], true ) && ! in_array( $target, $mapped, true ) ) {
				continue;
			}

			$row      = 'stock' === $target ? self::stock_row( $fields, $found ) : self::row( $target, $fields[ $target ] ?? null, $found );
			$required = in_array( $target, self::NEEDED[ $role ], true );

			$rows[ $target ] = $row + array(
				'required' => $required,
				'open'     => $required || in_array( $target, self::SHOWN, true ) || in_array( $target, $mapped, true ),
			);
		}

		return array(
			'id'      => (string) $source['id'],
			'label'   => Progress::label( $source ),
			'format'  => (string) ( $source['format'] ?? '' ),
			'records' => (int) ( $scan['records'] ?? 0 ),
			'cut'     => ! empty( $scan['cut'] ),
			'keep'    => self::from( $from ),
			'saved'   => 'saved' === $from,
			'fields'  => array_map( static fn( $f ) => array( 'label' => self::label( $f['path'] ), 'examples' => $f['examples'], 'fill' => $f['fill'] ), $found ),
			'rows'    => $rows,
			'unused'  => array_values( array_diff( array_keys( $found ), ...array_values( array_column( $rows, 'uses' ) ) ) ),
			'vat'     => (bool) ( $source['msrp_vat_included'] ?? true ),
		);
	}

	/**
	 * The sources with the posted mapping.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $found   Detected fields by source id.
	 * @param array   $posted  By source id: fields (target → keep or paths, split, stock) and vat.
	 * @return array[] The sources with their new fields.
	 * @throws \InvalidArgumentException When a required field is missing.
	 */
	public static function apply( array $sources, array $found, array $posted ): array {
		$all = array();

		foreach ( $sources as &$source ) {
			$id     = (string) $source['id'];
			$fields = array();

			foreach ( array_intersect_key( (array) ( $posted[ $id ]['fields'] ?? array() ), self::labels() ) as $target => $choice ) {
				if ( 'stock' === $target ) {
					$fields += self::stock_specs( (array) $choice, (array) $source['fields'], $found[ $id ] ?? array() );
					continue;
				}

				$spec = self::spec( (string) $target, (array) $choice, $source['fields'][ $target ] ?? null, $found[ $id ] ?? array() );

				if ( null !== $spec ) {
					$fields[ $target ] = $spec;
				}
			}

			// Fields the source had keep their place, so an unchanged template is the same JSON.
			$fields = array_replace( array_intersect_key( (array) $source['fields'], $fields ), $fields );

			if ( ! isset( $fields['sku'] ) ) {
				/* translators: %s: source id */
				throw new \InvalidArgumentException( sprintf( __( 'Izvor %s: poveži šifru.', 'connect-by-code' ), $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( isset( $fields['msrp'] ) ) {
				$source['msrp_vat_included'] = ! empty( $posted[ $id ]['vat'] );
			}

			$source['fields'] = $fields;
			$all             += $fields;
		}

		if ( array_diff( self::REQUIRED, array_keys( $all ) ) || ! array_intersect( array( 'stock', 'in_stock' ), array_keys( $all ) ) ) {
			throw new \InvalidArgumentException( self::required() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $sources;
	}

	/**
	 * The component's tables for these sources (partials/field-map-sources.php).
	 *
	 * @param array[] $views Field_Map::view() of each source.
	 */
	public static function html( array $views ): string {
		$cbc_map = $views;

		ob_start();
		include CBC_PATH . 'templates/partials/field-map-sources.php';

		return (string) ob_get_clean();
	}

	/** "Prema predlošku: %s" and its kin: the label of a kept spec. */
	private static function from( string $from ): string {
		/* translators: %s: feed fields */
		return array( 'suggestion' => __( 'Prema prijedlogu: %s', 'connect-by-code' ), 'saved' => __( 'Spremljeno: %s', 'connect-by-code' ) )[ $from ] ?? __( 'Prema predlošku: %s', 'connect-by-code' );
	}

	public static function required(): string {
		return __( 'Poveži barem šifru, naziv, nabavnu cijenu i zalihu.', 'connect-by-code' );
	}

	/**
	 * @param mixed $spec The field's spec, or null when it is not mapped.
	 * @return array{paths: int[], keep: string, examples: string[], split: string, stock: string, levels: string, uses: int[]}
	 */
	private static function row( string $target, $spec, array $found ): array {
		$row = array( 'paths' => array(), 'keep' => '', 'examples' => array(), 'split' => '', 'stock' => '', 'levels' => '', 'uses' => array() );

		if ( null === $spec ) {
			return $row;
		}

		[ $plain, $split, $stock ] = self::plain( $target, $spec );

		$index = array_map( static fn( $p ) => self::find( $p, $found ), $plain ?? array( null ) );

		if ( null === $plain || in_array( null, $index, true ) ) {
			return self::kept( $spec, $found, array( 'split' => $split, 'stock' => $stock ) + $row );
		}

		return array_merge( $row, array( 'paths' => $index, 'split' => $split, 'stock' => $stock, 'uses' => $index ) );
	}

	/**
	 * A row that keeps its spec: its summary, the examples of its first field, the fields it uses.
	 *
	 * @param mixed $spec The field's spec.
	 */
	private static function kept( $spec, array $found, array $row ): array {
		$uses  = array_values( array_filter( array_map( static fn( $p ) => self::find( $p, $found, true ), array_unique( self::paths( $spec ) ) ), 'is_int' ) );
		$first = $uses[0] ?? null;

		return array_merge( $row, array( 'keep' => self::describe( $spec ), 'examples' => null === $first ? array() : $found[ $first ]['examples'], 'uses' => $uses ) );
	}

	/**
	 * The row "Zaliha": a quantity (stock), an availability (in_stock) or both, which a template keeps.
	 *
	 * @return array Like row(), with as: the field a plain choice fills (stock or in_stock).
	 */
	private static function stock_row( array $fields, array $found ): array {
		$stock = $fields['stock'] ?? null;
		$avail = $fields['in_stock'] ?? null;

		if ( null === $avail ) {
			$row = self::row( 'stock', $stock, $found );
		} elseif ( null === $stock ) {
			$row = self::row( 'in_stock', $avail, $found );
		} else {
			$row = self::kept( array( $stock, $avail ), $found, array_merge( self::row( 'stock', null, $found ), array( 'stock' => self::plain( 'in_stock', $avail )[2] ) ) );
		}

		if ( is_array( $stock ) && isset( $stock['map'] ) ) {
			$row['levels'] = implode( ', ', array_map( static fn( $k, $v ) => ( '*' === $k ? __( 'ostalo', 'connect-by-code' ) : $k ) . ' → ' . ( null === $v ? '—' : $v ), array_keys( $stock['map'] ), $stock['map'] ) );
		}

		return $row + array( 'as' => null === $stock ? 'in_stock' : 'stock' );
	}

	/**
	 * Stock and in_stock from the posted row "Zaliha". A new field fills stock when it holds numbers,
	 * in_stock otherwise; the values that mean "in stock" make an availability map.
	 *
	 * @param array $fields The source's specs.
	 * @return array{stock?: mixed, in_stock?: mixed}
	 */
	private static function stock_specs( array $choice, array $fields, array $found ): array {
		$values = sanitize_text_field( (string) ( $choice['stock'] ?? '' ) );
		$stock  = $fields['stock'] ?? null;
		$avail  = $fields['in_stock'] ?? null;
		$map    = static fn( $path ) => '' !== $values && is_string( $path ) ? array( 'path' => $path, 'map' => self::stock_map( $values ) ) : $path;

		if ( ! empty( $choice['keep'] ) && ( null !== $stock || null !== $avail ) ) {
			$out = null === $stock ? array() : array( 'stock' => $stock );

			if ( null !== $avail ) {
				$out['in_stock'] = self::spec( 'in_stock', array( 'keep' => 1, 'stock' => $values ), $avail, $found );
			} elseif ( '' !== $values && is_string( $stock ) ) {
				$out['in_stock'] = $map( $stock );
			}

			return $out;
		}

		$i = (array) ( $choice['paths'] ?? array() );
		$i = is_numeric( $i[0] ?? null ) ? (int) $i[0] : null;

		if ( null === $i || ! isset( $found[ $i ] ) ) {
			return array();
		}

		$path = $found[ $i ]['path'];
		$was  = self::stock_row( $fields, $found );
		$as   = array( $i ) === $was['paths'] ? $was['as'] : ( in_array( $found[ $i ]['kind'] ?? '', self::NUMERIC, true ) ? 'stock' : 'in_stock' );

		if ( 'in_stock' === $as ) {
			return array( 'in_stock' => $map( $path ) );
		}

		return array( 'stock' => $path ) + ( '' !== $values ? array( 'in_stock' => $map( $path ) ) : array() );
	}

	/**
	 * The spec as plain feed fields and its conversions; null fields when it is more than that.
	 *
	 * @param mixed $spec The field's spec.
	 * @return array{0: array|null, 1: string, 2: string} Paths, category separator, in-stock values.
	 */
	private static function plain( string $target, $spec ): array {
		$items   = self::items( $spec );
		$allowed = array( 'category_path' => array( 'path', 'split' ), 'in_stock' => array( 'path', 'map' ) )[ $target ] ?? null;
		$plain   = 1 === count( $items ) || in_array( $target, self::LISTS, true );
		$splits  = array();
		$stock   = '';
		$paths   = array();

		foreach ( $items as $item ) {
			$path = $item;

			if ( 'category_path' === $target ) {
				$splits[] = is_array( $item ) ? (string) ( $item['split'] ?? '' ) : '';
			}

			if ( 'in_stock' === $target && is_array( $item ) && isset( $item['map'] ) ) {
				$stock = implode( ', ', array_keys( array_filter( (array) $item['map'], static fn( $v, $k ) => true === $v && '*' !== $k, ARRAY_FILTER_USE_BOTH ) ) );
				$plain = $plain && self::stock_map( $stock ) === $item['map'];
			}

			if ( $allowed && is_array( $item ) && isset( $item['path'] ) && ! array_diff_key( $item, array_flip( $allowed ) ) ) {
				$path = $item['path'];
			}

			$paths[] = $path;
		}

		$plain = $plain && count( array_unique( $splits ) ) <= 1;

		return array( $plain ? $paths : null, (string) ( $splits[0] ?? '' ), $stock );
	}

	/**
	 * A row's spec from what was posted: the kept spec (with changed conversions) or the chosen fields.
	 *
	 * @param mixed $old The source's spec of this field, or null.
	 * @return mixed Null when the field is not mapped.
	 */
	private static function spec( string $target, array $choice, $old, array $found ) {
		// A separator keeps its spaces (" - "): only tags and control characters go.
		$split = mb_substr( (string) preg_replace( '/[\x00-\x1F<>]/', '', (string) ( $choice['split'] ?? '' ) ), 0, 10 );
		$stock = sanitize_text_field( (string) ( $choice['stock'] ?? '' ) );

		if ( ! empty( $choice['keep'] ) && null !== $old ) {
			[ , $old_split, $old_stock ] = self::plain( $target, $old );

			if ( 'category_path' === $target && $split !== $old_split ) {
				$old = self::each( $old, static fn( $item ) => '' === $split ? array_diff_key( $item, array( 'split' => 1 ) ) : array_merge( $item, array( 'split' => $split ) ) );
			}

			if ( 'in_stock' === $target && $stock !== $old_stock ) {
				$old = self::each( $old, static fn( $item ) => '' === $stock ? array_diff_key( $item, array( 'map' => 1 ) ) : array_merge( $item, array( 'map' => self::stock_map( $stock ) ) ) );
			}

			return $old;
		}

		$paths = array_values( array_filter( array_map( static fn( $i ) => is_numeric( $i ) ? ( $found[ (int) $i ]['path'] ?? null ) : null, (array) ( $choice['paths'] ?? array() ) ) ) );

		if ( ! $paths ) {
			return null;
		}

		if ( 'category_path' === $target ) {
			$paths = '' === $split ? $paths : array_map( static fn( $p ) => is_string( $p ) ? array( 'path' => $p, 'split' => $split ) : $p, $paths );
		}

		if ( ! in_array( $target, self::LISTS, true ) || 1 === count( $paths ) ) {
			$path = $paths[0];

			return 'in_stock' === $target && '' !== $stock && is_string( $path ) ? array( 'path' => $path, 'map' => self::stock_map( $stock ) ) : $path;
		}

		return $paths;
	}

	/** "da, Dovoljno*" → {"da": true, "Dovoljno*": true, "*": false}. */
	private static function stock_map( string $values ): array {
		$map = array_fill_keys( array_filter( array_map( 'trim', explode( ',', $values ) ), 'strlen' ), true );

		return $map ? $map + array( '*' => false ) : array();
	}

	/**
	 * Changes every item of a spec (a path becomes {path}).
	 *
	 * @param mixed $spec A field spec.
	 * @return mixed
	 */
	private static function each( $spec, callable $change ) {
		if ( is_array( $spec ) && array_is_list( $spec ) ) {
			return array_map( static fn( $item ) => self::each( $item, $change ), $spec );
		}

		return $change( is_string( $spec ) ? array( 'path' => $spec ) : (array) $spec );
	}

	/**
	 * @param mixed $spec A field spec.
	 * @return array Its items: the list, or the spec itself.
	 */
	private static function items( $spec ): array {
		return is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
	}

	/**
	 * @param mixed $spec A field spec.
	 * @return string[] Every path in it, also suffix and fallback paths.
	 */
	private static function paths( $spec ): array {
		if ( is_string( $spec ) ) {
			return array( $spec );
		}

		if ( ! is_array( $spec ) ) {
			return array();
		}

		if ( array_is_list( $spec ) ) {
			return array_merge( array(), ...array_map( array( self::class, 'paths' ), $spec ) );
		}

		return array_merge( array_map( 'strval', (array) ( $spec['paths'] ?? $spec['path'] ?? array() ) ), isset( $spec['suffix'] ) ? self::paths( $spec['suffix'] ) : array() );
	}

	/**
	 * @param mixed $spec A field spec.
	 */
	private static function describe( $spec ): string {
		$plain = is_string( $spec ) || ( is_array( $spec ) && array_is_list( $spec ) && array_filter( $spec, 'is_string' ) === $spec );

		return implode( ' + ', array_unique( self::paths( $spec ) ) ) . ( $plain ? '' : ' ' . __( '(s pretvorbom)', 'connect-by-code' ) );
	}

	/**
	 * Index of a path among the detected fields, or null.
	 *
	 * @param mixed $path    A path or a detected spec (pairs).
	 * @param bool  $by_name Compare only the path's text (a kept spec's first path).
	 */
	private static function find( $path, array $found, bool $by_name = false ): ?int {
		foreach ( $found as $i => $field ) {
			if ( $by_name ? self::label( $field['path'] ) === $path : $field['path'] === $path ) {
				return (int) $i;
			}
		}

		return null;
	}

	/**
	 * @param mixed $path A path or a detected spec.
	 */
	private static function label( $path ): string {
		return is_array( $path ) ? (string) ( $path['path'] ?? '' ) : (string) $path;
	}
}
