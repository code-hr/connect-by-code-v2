<?php
/**
 * Field mapping of a profile's sources, shared by the wizard (step 3) and the supplier page: every
 * key of a source (the detected fields, and the paths its mapping uses that the sample lacks) gets
 * one choice "Uvozi kao". Within a source a choice goes to one key only, besides images and
 * attributes. A spec that is more than such choices (a suffix, a fallback, a value map…) stays as it
 * is and shows as one choice on its first key ("Zaliha: … · prema predlošku"). The main source (the first
 * catalog) picks the sku; every other source is joined to it by its own key, its sku spec, which
 * the probe finds (Probe::join()). A group of choices that did not change gives back the spec it
 * came from, so a template saved without changes stays the template.
 *
 * Keys show without a leading "@" (an XML attribute); "(atribut)" only where an element of that
 * name is there too. A unit beside a value (mass/@uom next to mass) joins its row: the example
 * reads "9,1 kg" and the value is mapped with its unit (an attribute "2 year", a weight converted).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Progress;

defined( 'ABSPATH' ) || exit;

class Field_Map {

	/** Fields some source must fill; the main source also fills sku, every other one is joined. */
	public const REQUIRED = array( 'name', 'cost', 'stock' );

	/** Fields a choice fills, in the order a new mapping writes them ("stock" also stands for in_stock). */
	private const TARGETS = array( 'sku', 'ean', 'name', 'description', 'brand', 'category_path', 'images', 'cost', 'msrp', 'stock', 'weight', 'length', 'width', 'height', 'attributes' );

	/** A key that is the unit of the element it belongs to: mass/@uom. */
	private const UNIT = '#^(.+)/@(?:uom|unit|units)$#i';

	private const NUMERIC = array( 'int', 'decimal' );

	/**
	 * The targets of "Uvozi kao", in the order the menu shows them: id => label, group (an optgroup),
	 * kind, field, multi and write. Every target is "core" for now: it fills a normalized field
	 * (Normalizer). Taxonomies and meta fields of the product join this registry later as other
	 * kinds; their values go into one shared part of the normalized record and are written only on
	 * the content path (WC_Product::save). write says which path a target takes: offer (the bulk
	 * price and stock write) or content. multi: more than one key may take it.
	 *
	 * @return array<string, array{label: string, group: string, kind: string, field: string, multi: bool, write: string}>
	 */
	public static function targets(): array {
		$product = __( 'Proizvod', 'connect-by-code' );
		$tree    = __( 'Kategorija', 'connect-by-code' );
		$offer   = __( 'Cijena i zaliha', 'connect-by-code' );
		$size    = __( 'Težina i mjere', 'connect-by-code' );
		$more    = __( 'Slike i svojstva', 'connect-by-code' );
		$list    = array(
			'sku'          => array( __( 'Šifra', 'connect-by-code' ), $product, 'sku' ),
			'ean'          => array( __( 'EAN', 'connect-by-code' ), $product, 'ean' ),
			'name'         => array( __( 'Naziv', 'connect-by-code' ), $product, 'name' ),
			'description'  => array( __( 'Opis', 'connect-by-code' ), $product, 'description' ),
			'description2' => array( __( 'Opis (rezerva)', 'connect-by-code' ), $product, 'description' ),
			'brand'        => array( __( 'Brend', 'connect-by-code' ), $product, 'brand' ),
			'cat1'         => array( __( 'Kategorija – razina 1', 'connect-by-code' ), $tree, 'category_path' ),
			'cat2'         => array( __( 'Kategorija – razina 2', 'connect-by-code' ), $tree, 'category_path' ),
			'cat3'         => array( __( 'Kategorija – razina 3', 'connect-by-code' ), $tree, 'category_path' ),
			'cost'         => array( __( 'Nabavna cijena', 'connect-by-code' ), $offer, 'cost' ),
			'msrp'         => array( __( 'Preporučena cijena', 'connect-by-code' ), $offer, 'msrp' ),
			'stock'        => array( __( 'Zaliha', 'connect-by-code' ), $offer, 'stock' ),
			'weight'       => array( __( 'Težina', 'connect-by-code' ), $size, 'weight' ),
			'length'       => array( __( 'Dužina', 'connect-by-code' ), $size, 'length' ),
			'width'        => array( __( 'Širina', 'connect-by-code' ), $size, 'width' ),
			'height'       => array( __( 'Visina', 'connect-by-code' ), $size, 'height' ),
			'image'        => array( __( 'Slika', 'connect-by-code' ), $more, 'images', true ),
			'attribute'    => array( __( 'Svojstvo', 'connect-by-code' ), $more, 'attributes', true ),
		);

		return array_map(
			static fn( $t ) => array(
				'label' => $t[0],
				'group' => $t[1],
				'kind'  => 'core',
				'field' => $t[2],
				'multi' => ! empty( $t[3] ),
				'write' => in_array( $t[2], Profile::OFFER, true ) ? 'offer' : 'content',
			),
			$list
		);
	}

	/**
	 * One source for the component.
	 *
	 * @param array  $source Source as in the profile JSON.
	 * @param array  $scan   Its probe: detected fields, records, cut, join.
	 * @param bool   $main   The main source: it picks the sku; another one is joined by a key.
	 * @param string $from   Where the mapping comes from: template, suggestion or saved.
	 * @return array{id: string, label: string, format: string, records: int, cut: bool, main: bool, saved: bool, from: string, vat: bool, keys: array[], join: int|string|null, keep: string}
	 *         keys: label (the path, which the form sends back), name (shown), example, pairs, unit (a unit's row), as, keep, split, stock, levels.
	 */
	public static function view( array $source, array $scan, bool $main, string $from ): array {
		$fields  = (array) $source['fields'];
		$keys    = self::keys( $fields, (array) ( $scan['fields'] ?? array() ) );
		$example = static fn( $k ) => (string) ( $k['examples'][0] ?? '' );
		$rows    = array_map(
			static fn( $k ) => array(
				'label'   => $k['label'],
				'name'    => $k['name'],
				'example' => trim( $example( $k ) . ( null === $k['unit'] || '' === $example( $k ) ? '' : ' ' . $example( $keys[ $k['unit'] ] ) ) ),
				'pairs'   => is_array( $k['path'] ),
				'unit'    => null !== $k['of'],
				'as'      => '',
				'keep'    => '',
				'split'   => '',
				'stock'   => '',
				'levels'  => '',
			),
			$keys
		);
		$kept   = '';
		$join   = null;

		foreach ( self::groups( $fields, $keys ) as $target => $picks ) {
			if ( 'sku' === $target && ! $main ) {
				$join = null === $picks ? 'keep' : $picks[0][0];
				$kept = null === $picks ? self::describe( $fields['sku'] ) : '';
				continue;
			}

			if ( null !== $picks ) {
				foreach ( $picks as [ $i, $choice, $setting ] ) {
					$rows[ $i ] = array_merge( $rows[ $i ], array( 'as' => $choice ), 'stock' === $choice ? array( 'stock' => $setting ) : array( 'split' => $setting ) );
				}
				continue;
			}

			$specs = self::specs( $fields, $target );
			$i     = (int) self::find( self::paths( $specs )[0] ?? '', $keys );

			$rows[ $i ] = array_merge(
				$rows[ $i ],
				array(
					'as'     => 'keep:' . $target,
					'keep'   => self::name( $target ) . ': ' . self::describe( 'stock' === $target ? array_values( $specs ) : reset( $specs ) ),
					'levels' => 'stock' === $target ? self::levels( $fields['stock'] ?? null ) : '',
				)
			);
		}

		if ( ! $main && null === $join && isset( $scan['join'] ) ) {
			$join = (int) $scan['join'];
		}

		// A unit shows in its element's row, unless a spec of its own uses it.
		$rows = array_filter( $rows, static fn( $r ) => ! $r['unit'] || '' !== $r['as'] );

		return array(
			'id'      => (string) $source['id'],
			'label'   => Progress::label( $source ),
			'format'  => (string) ( $source['format'] ?? '' ),
			'records' => (int) ( $scan['records'] ?? 0 ),
			'cut'     => ! empty( $scan['cut'] ),
			'main'    => $main,
			'saved'   => 'saved' === $from,
			'from'    => self::from( $from ),
			'vat'     => (bool) ( $source['msrp_vat_included'] ?? true ),
			'keys'    => $rows,
			'join'    => $join,
			'keep'    => $kept,
		);
	}

	/**
	 * The sources with the posted mapping.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $found   Detected fields by source id.
	 * @param array   $posted  By source id: keys (index → key, as, split, stock), vat, join (index or keep).
	 * @return array[] The sources with their new fields.
	 * @throws \InvalidArgumentException When a required field or a join is missing, or the keys are not the ones the form showed.
	 */
	public static function apply( array $sources, array $found, array $posted ): array {
		$main    = Profile::main( $sources );
		$all     = array();
		$missing = array();

		foreach ( $sources as &$source ) {
			$id     = (string) $source['id'];
			$old    = (array) $source['fields'];
			$keys   = self::keys( $old, $found[ $id ] ?? array() );
			$was    = self::groups( $old, $keys );
			$chosen = self::chosen( (array) ( $posted[ $id ] ?? array() ), $keys, $id === $main );
			$fields = array();

			foreach ( self::TARGETS as $target ) {
				$picks = $chosen[ $target ] ?? array();

				if ( 'keep' === $picks || ( $picks && array_key_exists( $target, $was ) && $picks === $was[ $target ] ) ) {
					$fields += self::specs( $old, $target );
				} elseif ( $picks ) {
					$fields += self::build( $target, $picks, $keys );
				}
			}

			// Fields the source had keep their place, so an unchanged template is the same JSON.
			$fields = array_replace( array_intersect_key( $old, $fields ), $fields );

			if ( ! isset( $fields['sku'] ) ) {
				$missing[] = $id === $main ? 'sku' : 'join:' . $id;
			}

			if ( isset( $fields['msrp'] ) ) {
				$source['msrp_vat_included'] = ! empty( $posted[ $id ]['vat'] );
			}

			$source['fields'] = $fields;
			$all             += $fields + ( isset( $fields['in_stock'] ) ? array( 'stock' => 1 ) : array() );
		}
		unset( $source );

		// The main sku first, then the fields no source fills, then the joins.
		$missing = array_merge( array_intersect( array( 'sku' ), $missing ), array_diff( self::REQUIRED, array_keys( $all ) ), array_diff( $missing, array( 'sku' ) ) );

		if ( $missing ) {
			throw new \InvalidArgumentException( self::missing( $missing ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $sources;
	}

	/**
	 * The one sentence that says what is missing (field-map.js builds the same from parts()).
	 *
	 * @param string[] $missing sku, name, cost, stock or join:<source id>.
	 */
	private static function missing( array $missing ): string {
		$parts = self::parts();
		$names = array_map( static fn( $m ) => str_starts_with( $m, 'join:' ) ? str_replace( '%s', substr( $m, 5 ), $parts['join'] ) : $parts[ $m ], $missing );

		return str_replace( '%s', implode( ', ', $names ), $parts['sentence'] );
	}

	/** @return array<string, string> The sentence and the names of what can be missing. */
	public static function parts(): array {
		return array(
			/* translators: %s: what is missing, comma-separated */
			'sentence' => __( 'Za nastavak odaberi još: %s.', 'connect-by-code' ),
			'sku'      => __( 'šifru u glavnom izvoru', 'connect-by-code' ),
			'name'     => __( 'naziv', 'connect-by-code' ),
			'cost'     => __( 'nabavnu cijenu', 'connect-by-code' ),
			'stock'    => __( 'zalihu', 'connect-by-code' ),
			/* translators: %s: source id */
			'join'     => __( 'ključ spajanja izvora %s', 'connect-by-code' ),
		);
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

	/**
	 * The keys of a source: the detected fields, then the paths its specs use that the sample lacks.
	 *
	 * @param array $fields The source's specs.
	 * @param array $found  Detected fields.
	 * @return array[] path, label, name (shown), examples, kind, unit (index of its unit), of (index of the element it is the unit of).
	 */
	private static function keys( array $fields, array $found ): array {
		$keys = array_map( static fn( $f ) => array( 'path' => $f['path'], 'label' => self::label( $f['path'] ), 'examples' => (array) $f['examples'], 'kind' => (string) ( $f['kind'] ?? '' ) ), array_values( $found ) );

		foreach ( self::paths( $fields ) as $path ) {
			if ( null === self::find( $path, $keys ) ) {
				$keys[] = array( 'path' => $path, 'label' => $path, 'examples' => array(), 'kind' => '' );
			}
		}

		$labels = array_column( $keys, 'label' );
		$bare   = array_map( array( self::class, 'bare' ), $labels );
		$keys   = array_map( static fn( $k ) => $k + array( 'unit' => null, 'of' => null ), $keys );

		foreach ( $keys as $i => $key ) {
			$element = is_string( $key['path'] ) && preg_match( self::UNIT, $key['path'], $m ) ? array_search( $m[1], $labels, true ) : false;

			if ( false !== $element && is_string( $keys[ $element ]['path'] ) && null === $keys[ $element ]['unit'] ) {
				$keys[ $element ]['unit'] = $i;
				$keys[ $i ]['of']         = $element;
			}

			// "(atribut)" only where the bare name is also an element's.
			$keys[ $i ]['name'] = $bare[ $i ] . ( $bare[ $i ] !== $key['label'] && in_array( $bare[ $i ], $labels, true ) ? ' ' . __( '(atribut)', 'connect-by-code' ) : '' );
		}

		return $keys;
	}

	/** A path as shown: without the "@" of an attribute (@sp → sp, width/@uom → width/uom). */
	private static function bare( string $path ): string {
		return (string) preg_replace( '#(^|/)@#', '$1', $path );
	}

	/** @return string|null The path of a key's unit. */
	private static function unit( array $key, array $keys ): ?string {
		return null === $key['unit'] ? null : $keys[ $key['unit'] ]['path'];
	}

	/** "%s · prema predlošku" and its kin: the label of a kept spec. */
	private static function from( string $from ): string {
		/* translators: %s: shop field and feed fields */
		return array( 'suggestion' => __( '%s · prema prijedlogu', 'connect-by-code' ), 'saved' => __( '%s · spremljeno', 'connect-by-code' ) )[ $from ] ?? __( '%s · prema predlošku', 'connect-by-code' );
	}

	/** Label of a normalized field, for a kept spec. */
	private static function name( string $target ): string {
		$extra = array(
			'category_path' => __( 'Kategorija', 'connect-by-code' ),
			'images'        => __( 'Slike', 'connect-by-code' ),
			'attributes'    => __( 'Svojstva', 'connect-by-code' ),
		);

		return $extra[ $target ] ?? self::targets()[ $target ]['label'];
	}

	/**
	 * The source's mapped fields as choices on keys: per target its picks [key, choice, setting]
	 * sorted, or null when the spec is more than that (kept as it is).
	 *
	 * @param array   $fields The source's specs.
	 * @param array[] $keys   self::keys().
	 * @return array<string, array|null>
	 */
	private static function groups( array $fields, array $keys ): array {
		$out = array();

		foreach ( self::TARGETS as $target ) {
			$specs = self::specs( $fields, $target );

			if ( $specs ) {
				$picks          = 'stock' === $target ? self::stock_picks( $specs, $keys ) : self::picks( $target, reset( $specs ), $keys );
				$out[ $target ] = null === $picks ? null : self::sort( $picks );
			}
		}

		return $out;
	}

	/**
	 * @param mixed $spec The target's spec.
	 * @return array|null Picks, or null when the spec is more than choices on keys.
	 */
	private static function picks( string $target, $spec, array $keys ): ?array {
		$items = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
		$key   = static fn( $path ) => is_string( $path ) ? self::find( $path, $keys ) : null;

		switch ( $target ) {
			case 'description':
				$items = is_array( $spec ) && array( 'paths' ) === array_keys( $spec ) ? (array) $spec['paths'] : $items;

				return count( $items ) <= 2 ? self::valid( array_map( static fn( $p, $n ) => array( $key( $p ), $n ? 'description2' : 'description', '' ), $items, array_keys( $items ) ) ) : null;

			case 'category_path':
				$picks = array();

				foreach ( $items as $n => $item ) {
					$plain   = is_string( $item ) || ( is_array( $item ) && isset( $item['path'] ) && ! array_diff_key( $item, array( 'path' => 1, 'split' => 1 ) ) );
					$picks[] = $plain ? array( $key( is_array( $item ) ? $item['path'] : $item ), 'cat' . ( $n + 1 ), is_array( $item ) ? (string) ( $item['split'] ?? '' ) : '' ) : array( null );
				}

				return count( $items ) <= 3 ? self::valid( $picks ) : null;

			case 'images':
				return self::valid( array_map( static fn( $p ) => array( $key( $p ), 'image', '' ), $items ) );

			case 'attributes':
				$picks = array();

				foreach ( $items as $item ) {
					if ( is_array( $item ) && isset( $item['name'] ) ) {
						$i       = array_search( $item, array_column( $keys, 'path' ), true );
						$picks[] = array( false === $i ? null : $i, 'attribute', '' );
					} elseif ( is_array( $item ) && isset( $item['path'], $item['label'] ) && ! array_diff_key( $item, array( 'path' => 1, 'label' => 1, 'unit' => 1 ) ) ) {
						$i       = $key( $item['path'] );
						$named   = null !== $i && in_array( $item['label'], array( $keys[ $i ]['name'], $keys[ $i ]['label'] ), true );
						$unit    = ! isset( $item['unit'] ) || ( null !== $i && self::unit( $keys[ $i ], $keys ) === $item['unit'] );
						$picks[] = array( $i, $named && $unit ? 'attribute' : null, '' );
					} else {
						$picks[] = array( null );
					}
				}

				return self::valid( $picks );

			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				$plain = is_array( $spec ) && isset( $spec['path'] ) && ! array_diff_key( $spec, array( 'path' => 1, 'unit' => 1 ) );

				return self::valid( array( array( $key( $plain ? $spec['path'] : $spec ), $target, '' ) ) );

			default:
				return self::valid( array( array( $key( $spec ), $target, '' ) ) );
		}
	}

	/**
	 * "Zaliha": a quantity (stock), an availability (in_stock, plain or with values that mean "in
	 * stock") or a quantity with those values on one key; anything else is kept.
	 *
	 * @param array $specs stock and in_stock.
	 */
	private static function stock_picks( array $specs, array $keys ): ?array {
		$stock = $specs['stock'] ?? null;
		$avail = $specs['in_stock'] ?? null;
		$path  = is_array( $avail ) ? ( $avail['path'] ?? null ) : $avail;
		$map   = is_array( $avail ) ? (array) ( $avail['map'] ?? array() ) : array();
		$text  = implode( ', ', array_keys( array_filter( $map, static fn( $v, $k ) => true === $v && '*' !== $k, ARRAY_FILTER_USE_BOTH ) ) );

		if ( is_array( $avail ) && ( ! is_string( $path ) || array_diff_key( $avail, array( 'path' => 1, 'map' => 1 ) ) || self::stock_map( $text ) !== $map ) ) {
			return null;
		}

		if ( null !== $stock && ( ! is_string( $stock ) || ( null !== $avail && $stock !== $path ) ) ) {
			return null;
		}

		return self::valid( array( array( self::find( $stock ?? $path, $keys ), 'stock', $text ) ) );
	}

	/**
	 * Picks from what was posted for one source.
	 *
	 * @param array $posted keys (index → key, as, split, stock), join.
	 * @return array<string, array|string> Per target its picks sorted, or "keep".
	 */
	private static function chosen( array $posted, array $keys, bool $main ): array {
		$out  = array();
		$used = array();

		foreach ( (array) ( $posted['keys'] ?? array() ) as $i => $choice ) {
			$as = (string) ( $choice['as'] ?? '' );

			// The form names each key, so a list of keys that changed since it was drawn is not misread.
			if ( ! isset( $keys[ $i ] ) || $keys[ $i ]['label'] !== (string) ( $choice['key'] ?? '' ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Ključevi izvora promijenili su se u međuvremenu. Učitaj mapiranje ponovno.', 'connect-by-code' ) );
			}

			if ( '' === $as ) {
				continue;
			}

			if ( str_starts_with( $as, 'keep:' ) ) {
				$out[ substr( $as, 5 ) ] = 'keep';
				continue;
			}

			$target = self::targets()[ $as ]['field'] ?? null;

			// One key per choice, besides images and attributes; a pairs field is only an attribute; the sku only in the main source.
			if ( null === $target || isset( $used[ $as ] ) || ( is_array( $keys[ $i ]['path'] ) && 'attribute' !== $as ) || ( 'sku' === $as && ! $main ) || 'keep' === ( $out[ $target ] ?? null ) ) {
				continue;
			}

			if ( ! self::targets()[ $as ]['multi'] ) {
				$used[ $as ] = true;
			}

			// A separator keeps its spaces (" - "): only tags and control characters go.
			$setting = 'stock' === $as ? sanitize_text_field( (string) ( $choice['stock'] ?? '' ) ) : ( str_starts_with( $as, 'cat' ) ? mb_substr( (string) preg_replace( '/[\x00-\x1F<>]/', '', (string) ( $choice['split'] ?? '' ) ), 0, 10 ) : '' );

			$out[ $target ][] = array( (int) $i, $as, $setting );
		}

		if ( ! $main ) {
			$join = $posted['join'] ?? null;

			unset( $out['sku'] );

			if ( 'keep' === $join ) {
				$out['sku'] = 'keep';
			} elseif ( is_numeric( $join ) && is_string( $keys[ (int) $join ]['path'] ?? null ) ) {
				$out['sku'] = array( array( (int) $join, 'sku', '' ) );
			}
		}

		return array_map( static fn( $p ) => is_array( $p ) ? self::sort( $p ) : $p, $out );
	}

	/**
	 * The specs of a target from its picks.
	 *
	 * @return array<string, mixed>
	 */
	private static function build( string $target, array $picks, array $keys ): array {
		$path = static fn( $pick ) => $keys[ $pick[0] ]['path'];
		$one  = static fn( array $list ) => 1 === count( $list ) ? $list[0] : $list;

		switch ( $target ) {
			case 'description':
			case 'images':
				return array( $target => $one( array_map( $path, $picks ) ) );

			case 'category_path':
				return array( $target => $one( array_map( static fn( $p ) => '' === $p[2] ? $path( $p ) : array( 'path' => $path( $p ), 'split' => $p[2] ), $picks ) ) );

			case 'stock':
				$pick = $picks[0];
				$map  = '' === $pick[2] ? $path( $pick ) : array( 'path' => $path( $pick ), 'map' => self::stock_map( $pick[2] ) );

				// A field of numbers is the quantity; text is the availability.
				if ( in_array( $keys[ $pick[0] ]['kind'], self::NUMERIC, true ) ) {
					return array( 'stock' => $path( $pick ) ) + ( '' === $pick[2] ? array() : array( 'in_stock' => $map ) );
				}

				return array( 'in_stock' => $map );

			case 'attributes':
				return array( $target => $one( array_map( static fn( $p ) => is_array( $path( $p ) ) ? $path( $p ) : array_filter( array( 'path' => $path( $p ), 'label' => $keys[ $p[0] ]['name'], 'unit' => self::unit( $keys[ $p[0] ], $keys ) ) ), $picks ) ) );

			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				$unit = self::unit( $keys[ $picks[0][0] ], $keys );

				return array( $target => null === $unit ? $path( $picks[0] ) : array( 'path' => $path( $picks[0] ), 'unit' => $unit ) );

			default:
				return array( $target => $path( $picks[0] ) );
		}
	}

	/**
	 * @param array $picks [key, choice, setting]; a key or choice of null: the spec is more than choices.
	 */
	private static function valid( array $picks ): ?array {
		foreach ( $picks as $pick ) {
			if ( null === ( $pick[0] ?? null ) || null === ( $pick[1] ?? null ) ) {
				return null;
			}
		}

		return $picks;
	}

	private static function sort( array $picks ): array {
		usort( $picks, static fn( $a, $b ) => array( $a[1], $a[0] ) <=> array( $b[1], $b[0] ) );

		return $picks;
	}

	/**
	 * @param array $fields The source's specs.
	 * @return array The specs of a target: "stock" also gives in_stock.
	 */
	private static function specs( array $fields, string $target ): array {
		return array_intersect_key( $fields, array_flip( 'stock' === $target ? array( 'stock', 'in_stock' ) : array( $target ) ) );
	}

	/**
	 * "1 → 1, 4 → 50, ostalo → —": the quantity map of a kept stock spec.
	 *
	 * @param mixed $stock The stock spec.
	 */
	private static function levels( $stock ): string {
		if ( ! is_array( $stock ) || ! isset( $stock['map'] ) ) {
			return '';
		}

		return implode( ', ', array_map( static fn( $k, $v ) => ( '*' === $k ? __( 'ostalo', 'connect-by-code' ) : $k ) . ' → ' . ( null === $v ? '—' : $v ), array_keys( $stock['map'] ), $stock['map'] ) );
	}

	/** "da, Dovoljno*" → {"da": true, "Dovoljno*": true, "*": false}. */
	private static function stock_map( string $values ): array {
		$map = array_fill_keys( array_filter( array_map( 'trim', explode( ',', $values ) ), 'strlen' ), true );

		return $map ? $map + array( '*' => false ) : array();
	}

	/**
	 * @param mixed $spec A field spec, a list of them, or a source's fields.
	 * @return string[] Every path in it, also suffix and fallback paths, once.
	 */
	private static function paths( $spec ): array {
		if ( is_string( $spec ) ) {
			return array( $spec );
		}

		if ( ! is_array( $spec ) ) {
			return array();
		}

		if ( ! isset( $spec['path'] ) && ! isset( $spec['paths'] ) ) {
			return array_values( array_unique( array_merge( array(), ...array_values( array_map( array( self::class, 'paths' ), $spec ) ) ) ) );
		}

		return array_values( array_unique( array_merge( array_map( 'strval', (array) ( $spec['paths'] ?? $spec['path'] ) ), isset( $spec['suffix'] ) ? self::paths( $spec['suffix'] ) : array() ) ) );
	}

	/**
	 * What a kept spec reads: its keys, "key (kad je isKit = true, dodaje se #kit)" for a sku with a
	 * suffix, otherwise ", s pretvorbom" when the spec is more than keys.
	 *
	 * @param mixed $spec A field spec, or a list of them.
	 */
	private static function describe( $spec ): string {
		$suffix = is_array( $spec ) && is_string( $spec['path'] ?? null ) && array( 'path', 'suffix' ) === array_keys( $spec ) ? self::suffix( $spec['suffix'] ) : '';

		if ( '' !== $suffix ) {
			return self::bare( $spec['path'] ) . ' (' . $suffix . ')';
		}

		$plain = is_string( $spec ) || ( is_array( $spec ) && array_is_list( $spec ) && array_filter( $spec, 'is_string' ) === $spec );

		return implode( ' + ', array_map( array( self::class, 'bare' ), self::paths( $spec ) ) ) . ( $plain ? '' : ', ' . __( 's pretvorbom', 'connect-by-code' ) );
	}

	/**
	 * "kad je isKit = true, dodaje se #kit": a suffix a map adds for some values and no other value
	 * ("*" gives ""); '' for any other suffix.
	 *
	 * @param mixed $suffix The sku's suffix spec.
	 */
	private static function suffix( $suffix ): string {
		$map = is_array( $suffix ) && is_string( $suffix['path'] ?? null ) && array( 'path', 'map' ) === array_keys( $suffix ) && is_array( $suffix['map'] ) ? $suffix['map'] : array();

		if ( ! $map || '' !== ( $map['*'] ?? null ) ) {
			return '';
		}

		$parts = array();

		foreach ( $map as $value => $add ) {
			if ( ! is_string( $add ) ) {
				return '';
			}

			if ( '' !== $add ) {
				/* translators: 1: feed key, 2: its value, 3: what is appended to the sku */
				$parts[] = sprintf( __( 'kad je %1$s = %2$s, dodaje se %3$s', 'connect-by-code' ), self::bare( $suffix['path'] ), $value, $add );
			}
		}

		return implode( '; ', $parts );
	}

	/**
	 * Index of a key: the same path, or a detected field with that path's text (a pairs field).
	 *
	 * @param mixed $path A path or a detected spec (pairs).
	 */
	private static function find( $path, array $keys ): ?int {
		$i = array_search( $path, array_column( $keys, 'path' ), true );
		$i = false === $i ? array_search( self::label( $path ), array_column( $keys, 'label' ), true ) : $i;

		return false === $i ? null : (int) $i;
	}

	/**
	 * @param mixed $path A path or a detected spec.
	 */
	private static function label( $path ): string {
		return is_array( $path ) ? (string) ( $path['path'] ?? '' ) : (string) $path;
	}
}
