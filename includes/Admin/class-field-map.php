<?php
/**
 * Field mapping of a profile's sources, shared by the wizard (step 3) and the supplier page: every
 * key of a source (the detected fields, and the paths its mapping uses that the sample lacks) gets
 * one choice "Uvozi kao". Within a source a choice goes to one key only, besides the gallery, tags and
 * attributes. A spec that is more than such choices and their settings (a suffix, two keys of one
 * category level, a map the form cannot write…) stays as it is and shows as one choice on its first key ("Zaliha: … · prema predlošku"). The main source (the first
 * catalog) picks the sku; every other source is joined to it by its own key, its sku spec, which
 * the probe finds (Probe::join()). A group of choices that did not change gives back the spec it
 * came from, so a template saved without changes stays the template.
 *
 * Keys show without a leading "@" (an XML attribute); "(atribut)" only where an element of that
 * name is there too. A unit beside a value (mass/@uom next to mass) joins its row: the example
 * reads "9,1 kg" and the value is mapped with its unit (an attribute "2 year", a weight converted).
 *
 * A choice carries the settings its field takes (OPTS): the category separator, what means "in
 * stock" and "not in stock", stock levels and unknown values, the cost's VAT, the unit of a size,
 * and the rules of the engine (Normalizer): a fallback key, a value map, a template, a URL prefix.
 * A spec is read back into a choice with settings only when they build the very same spec again;
 * anything more stays kept as it is.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Normalizer;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Progress;

defined( 'ABSPATH' ) || exit;

class Field_Map {

	/** A key that is the unit of the element it belongs to: mass/@uom. */
	private const UNIT = '#^(.+)/@(?:uom|unit|units)$#i';

	private const NUMERIC = array( 'int', 'decimal' );

	private const SIZES = array( 'weight', 'length', 'width', 'height' );

	/** The settings a choice takes: name => choices. Textareas: map, levels. */
	private const OPTS = array(
		'split'      => array( 'cat1', 'cat2', 'cat3', 'tag' ),
		'stock'      => array( 'stock' ),
		'out'        => array( 'stock' ),
		'levels'     => array( 'stock' ),
		'unknown'    => array( 'stock' ),
		'vat'        => array( 'cost' ),
		'rate'       => array( 'cost' ),
		'unit'       => self::SIZES,
		'fallback'   => array( 'sku', 'ean', 'name', 'short_description', 'brand', 'cost', 'weight', 'length', 'width', 'height', 'shipping_class', 'image', 'gallery' ),
		'map'        => array( 'sku', 'name', 'brand', 'tag', 'shipping_class' ),
		'template'   => array( 'sku', 'name', 'short_description', 'brand', 'image', 'gallery' ),
		'prefix'     => array( 'image', 'gallery' ),
		// The taxonomies the brand is written to, by name (brand_taxonomies() when not set).
		'taxonomies' => array( 'brand' ),
	);

	/** @return string[] The choices a setting is shown for (partials/field-map-sources.php). */
	public static function opt_for( string $opt ): array {
		// The shop's targets say which settings they take (Targets::found()).
		return array_merge( self::OPTS[ $opt ], array_keys( array_filter( self::choices(), static fn( $c ) => in_array( $opt, $c['opts'], true ) ) ) );
	}

	/**
	 * The choices of "Uvozi kao" from the fields' registry with the shop's targets (Profile::targets( true )),
	 * in menu order: id => label, group (an optgroup), kind (core, or attr, tax, acf, meta for the
	 * shop's), field, multi, write and opts. A core choice fills a normalized field; the shop's choice
	 * is its target's id. write is the field's part: offer (the bulk price and stock write) or content.
	 * multi: more than one key may take it. A target the licence does not include is not offered
	 * (locked() shows it, disabled).
	 *
	 * @return array<string, array{label: string, group: string, kind: string, field: string, multi: bool, write: string, opts: string[]}>
	 */
	public static function choices(): array {
		$out = array();

		foreach ( Profile::targets( true ) as $field => $target ) {
			if ( ! Targets::allowed( $target ) ) {
				continue;
			}

			foreach ( $target['choices'] as $id => [ $label, $multi ] ) {
				$out[ $id ] = array(
					'label' => $label,
					'group' => $target['group'],
					'kind'  => Targets::is( $field ) ? strtok( $field, ':' ) : 'core',
					'field' => $field,
					'multi' => $multi,
					'write' => $target['part'],
					'opts'  => $target['opts'],
				);
			}
		}

		return $out;
	}

	/**
	 * The shop's targets the licence does not include: id => label, group. The menu shows them
	 * disabled with the reason; apply() refuses them.
	 *
	 * @return array<string, array{label: string, group: string}>
	 */
	public static function locked(): array {
		$out = array();

		foreach ( Profile::targets( true ) as $field => $target ) {
			if ( ! Targets::allowed( $target ) ) {
				$out[ $field ] = array(
					'label' => $target['label'],
					'group' => $target['group'],
				);
			}
		}

		return $out;
	}

	/** @return array<string, string[]> Per field the fields a mapping may not have with it (Profile::targets() excludes, both ways). */
	public static function conflicts(): array {
		$out = array();

		foreach ( Profile::targets() as $field => $target ) {
			foreach ( $target['excludes'] as $other ) {
				$out[ $field ][] = $other;
				$out[ $other ][] = $field;
			}
		}

		return $out;
	}

	/**
	 * The sentence for two mapped fields that may not go together (field-map.js builds the same).
	 *
	 * @param string[] $fields Mapped fields.
	 * @return string '' when none clash.
	 */
	private static function clash( array $fields ): string {
		foreach ( $fields as $field ) {
			foreach ( self::conflicts()[ $field ] ?? array() as $other ) {
				if ( in_array( $other, $fields, true ) ) {
					return sprintf( self::parts()['clash'], self::name( $field ), self::name( $other ) );
				}
			}
		}

		return '';
	}

	/** @return string[] Taxonomies the brand goes to while its setting is not saved: WooCommerce's, as before. */
	public static function brand_taxonomies(): array {
		return taxonomy_exists( 'product_brand' ) ? array( 'product_brand' ) : array();
	}

	/**
	 * The sentence for a taxonomy both the brand's setting and its own mapping (tax:) write, in
	 * any source: one of them goes (field-map.js builds the same).
	 *
	 * @param array[] $fieldsets The fields of each source.
	 * @return string '' when none.
	 */
	public static function brand_clash( array $fieldsets ): string {
		$brand  = array();
		$mapped = array();

		foreach ( $fieldsets as $fields ) {
			$spec   = $fields['brand'] ?? null;
			$brand  = array_merge( $brand, is_array( $spec ) && isset( $spec['taxonomies'] ) ? array_map( static fn( $t ) => 'tax:' . $t, (array) $spec['taxonomies'] ) : array() );
			$mapped = array_merge( $mapped, array_keys( $fields ) );
		}

		$both = array_values( array_intersect( $brand, $mapped ) );

		return $both ? sprintf( self::parts()['brand'], self::name( $both[0] ) ) : '';
	}

	/** @return string[] Fields some source must fill; the main source also fills sku, every other one is joined. */
	public static function required(): array {
		return array_keys( array_filter( Profile::targets(), static fn( $t ) => '' !== $t['required'] ) );
	}

	/**
	 * Fields a choice fills, in the order a new mapping writes them ("stock" also stands for in_stock);
	 * a field no longer offered (a note) and a target of the shop it does not have now or the licence
	 * does not include, which a mapping has ($have), still show and stay as they are.
	 *
	 * @param array $have A source's specs.
	 * @return string[]
	 */
	private static function fields( array $have = array() ): array {
		$fields = array_keys( array_filter( Profile::targets( true ), static fn( $t ) => $t['choices'] || '' !== $t['note'] ) );

		return array_merge( $fields, array_values( array_diff( array_filter( array_map( 'strval', array_keys( $have ) ), array( Targets::class, 'is' ) ), $fields ) ) );
	}

	/** A note for a target of the shop that is mapped but not written now. */
	private static function unwritten( string $target ): string {
		$found = Profile::targets( true )[ $target ] ?? null;

		if ( null === $found ) {
			return __( 'trenutačno nije dostupno u trgovini; ne upisuje se dok se ne vrati', 'connect-by-code' );
		}

		return Targets::allowed( $found ) ? '' : __( 'nije uključeno u licencu (dostupno u višem paketu); ne upisuje se dok ga licenca ne uključi', 'connect-by-code' );
	}

	/**
	 * One source for the component.
	 *
	 * @param array  $source Source as in the profile JSON.
	 * @param array  $scan   Its probe: detected fields, records, cut, join.
	 * @param bool   $main   The main source: it picks the sku; another one is joined by a key.
	 * @param string $from   Where the mapping comes from: template, suggestion or saved.
	 * @return array{id: string, name: string, label: string, note: string, format: string, records: int, cut: bool, main: bool, saved: bool, from: string, vat: bool, keys: array[], join: int|string|null, keep: string, clash: string}
	 *         keys: label (the path, which the form sends back), name (shown), example, pairs, unit (a unit's row), measure (the name of its unit's key), as, keep, split, stock, opts (OPTS), levels.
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
				'measure' => null === $k['unit'] ? '' : $keys[ $k['unit'] ]['name'],
				'as'      => '',
				'keep'    => '',
				'split'   => '',
				'stock'   => '',
				'opts'    => array(),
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
				foreach ( $picks as [ $i, $choice, $opts ] ) {
					// A size without a unit setting says so, so the form does not offer the key's unit.
					$opts       = $opts + ( in_array( $choice, self::SIZES, true ) ? array( 'unit' => '' ) : array() );
					$rows[ $i ] = array_merge( $rows[ $i ], array( 'as' => $choice, 'opts' => $opts, 'split' => $opts['split'] ?? '', 'stock' => $opts['stock'] ?? '' ) );
				}
				continue;
			}

			$specs = self::specs( $fields, $target );
			$i     = (int) self::find( self::paths( $specs )[0] ?? '', $keys );

			$rows[ $i ] = array_merge(
				$rows[ $i ],
				array(
					'as'     => 'keep:' . $target,
					'keep'   => self::name( $target ) . ': ' . self::describe( 'stock' === $target ? array_values( $specs ) : reset( $specs ) ) . ( '' === self::note( $target ) ? '' : ' (' . self::note( $target ) . ')' ),
					'levels' => 'stock' === $target ? self::levels( $fields['stock'] ?? null ) : '',
				)
			);
		}

		if ( ! $main && null === $join && isset( $scan['join'] ) ) {
			$join = (int) $scan['join'];
		}

		// A unit shows in its element's row, unless a spec of its own uses it.
		$rows = array_filter( $rows, static fn( $r ) => ! $r['unit'] || '' !== $r['as'] );

		$check = (array) ( $scan['join_check'] ?? array() );

		return array(
			'id'      => (string) $source['id'],
			'name'    => (string) ( $source['name'] ?? '' ),
			'label'   => Progress::label( $source ),
			// Why the join is asked for: the samples share too few values, or none.
			'note'    => $check && 'ok' !== $check['status'] ? Probe::join_text( $check ) : '',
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
			// A mapping saved with fields that may not go together: shown, left to the user.
			'clash'   => self::clash( array_keys( $fields ) ),
			// Its saved fields, for what goes across sources (brand_clash()).
			'fields'  => $fields,
		);
	}

	/**
	 * The sources with the posted mapping.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $found   Detected fields by source id.
	 * @param array   $posted  By source id: keys (index → key, as and its settings, OPTS), vat, join (index or keep).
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

			foreach ( self::fields( $old ) as $target ) {
				$picks = $chosen[ $target ] ?? array();

				if ( 'keep' === $picks || ( $picks && array_key_exists( $target, $was ) && $picks === $was[ $target ] ) ) {
					$fields += self::specs( $old, $target );
				} elseif ( $picks ) {
					$built = self::build( $target, $picks, $keys );
					// Settings that build what is there already keep its JSON as it is.
					$fields += self::same( $built, self::specs( $old, $target ) ) ? self::specs( $old, $target ) : $built;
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

			// A taxonomy the brand newly goes to must be one the licence includes; a saved one stays.
			$taxes = static fn( array $f ) => is_array( $f['brand'] ?? null ) ? (array) ( $f['brand']['taxonomies'] ?? array() ) : array();

			foreach ( array_diff( $taxes( $fields ), $taxes( $old ) ) as $taxonomy ) {
				if ( isset( self::locked()[ 'tax:' . $taxonomy ] ) ) {
					throw new \InvalidArgumentException( sprintf( self::parts()['locked'], self::name( 'tax:' . $taxonomy ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}
			}

			$source['fields'] = $fields;
			$all             += $fields + ( isset( $fields['in_stock'] ) ? array( 'stock' => 1 ) : array() );
		}
		unset( $source );

		// The main sku first, then the fields no source fills, then the joins.
		$missing = array_merge( array_intersect( array( 'sku' ), $missing ), array_diff( self::required(), array_keys( $all ) ), array_diff( $missing, array( 'sku' ) ) );

		if ( $missing ) {
			throw new \InvalidArgumentException( self::missing( $missing ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		// Never saved together (the first photos and the new ones; a taxonomy written by the brand and
		// by its own mapping): the user picks one, nothing is dropped.
		$clash = self::clash( array_keys( $all ) ) ?: self::brand_clash( array_column( $sources, 'fields' ) );

		if ( '' !== $clash ) {
			throw new \InvalidArgumentException( $clash ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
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

	/** @return array<string, string> The sentence, the names of what can be missing (required fields from the registry) and the rules the form cannot read. */
	public static function parts(): array {
		return array(
			/* translators: %s: what is missing, comma-separated */
			'sentence' => __( 'Za nastavak odaberi još: %s.', 'connect-by-code' ),
			'sku'      => __( 'šifru u glavnom izvoru', 'connect-by-code' ),
			/* translators: %s: source id */
			'join'     => __( 'ključ spajanja izvora %s', 'connect-by-code' ),
			/* translators: %s: the line */
			'rule'     => __( 'Pravilo "%s" nije oblika vrijednost = rezultat (za zalihu rezultat je broj ili prazno).', 'connect-by-code' ),
			'rate'     => __( 'Stopa PDV-a: upiši broj ili naziv ključa iz feeda.', 'connect-by-code' ),
			/* translators: 1, 2: shop fields */
			'clash'    => __( '„%1$s” i „%2$s” ne mogu se uvoziti zajedno. Jedno od njih postavi na „Ne uvozi”.', 'connect-by-code' ),
			/* translators: %s: a field of the shop */
			'locked'   => __( '„%s” nije uključeno u licencu. Dostupno u višem paketu licence.', 'connect-by-code' ),
			/* translators: %s: a taxonomy of the shop */
			'brand'    => __( 'Taksonomija „%s” uključena je u postavkama Brenda i mapirana zasebno. Isključi je u postavkama Brenda ili zasebno mapiranje postavi na „Ne uvozi”.', 'connect-by-code' ),
		) + array_map( static fn( $t ) => $t['required'], array_intersect_key( Profile::targets(), array_flip( self::required() ) ) );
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

	/** Label of a normalized field, for a kept spec; a target the shop no longer has shows its id. */
	private static function name( string $target ): string {
		return Profile::targets( true )[ $target ]['label'] ?? $target;
	}

	/** Why a kept spec is shown as kept: the field's note, or why a target of the shop is not written. */
	private static function note( string $target ): string {
		return Targets::is( $target ) ? self::unwritten( $target ) : Profile::targets()[ $target ]['note'];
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

		foreach ( self::fields( $fields ) as $target ) {
			$specs = self::specs( $fields, $target );

			if ( $specs ) {
				// A spec is choices only for a target that is offered now.
				$offered        = '' === self::note( $target ) && Profile::targets( true )[ $target ]['choices'];
				$picks          = 'stock' === $target ? self::stock_picks( $specs, $keys ) : ( $offered ? self::picks( $target, reset( $specs ), $keys ) : null );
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
		$found = Profile::targets( true )[ $target ];

		// A list of keys (gallery, tags, a global attribute, a taxonomy): its one choice on each.
		if ( $found['gather'] && 'attributes' !== $target ) {
			return self::valid( array_map( static fn( $item ) => self::unspec( (string) array_key_first( $found['choices'] ), $item, $keys ), $items ) );
		}

		switch ( $target ) {
			case 'description':
				$items = is_array( $spec ) && array( 'paths' ) === array_keys( $spec ) ? (array) $spec['paths'] : $items;

				return count( $items ) <= 2 ? self::valid( array_map( static fn( $p, $n ) => array( $key( $p ), $n ? 'description2' : 'description', array() ), $items, array_keys( $items ) ) ) : null;

			case 'category_path':
				$picks = array();

				foreach ( $items as $n => $item ) {
					$plain   = is_string( $item ) || ( is_array( $item ) && isset( $item['path'] ) && ! array_diff_key( $item, array( 'path' => 1, 'split' => 1 ) ) );
					$split   = is_array( $item ) ? (string) ( $item['split'] ?? '' ) : '';
					$picks[] = $plain ? array( $key( is_array( $item ) ? $item['path'] : $item ), 'cat' . ( $n + 1 ), '' === $split ? array() : array( 'split' => $split ) ) : array( null );
				}

				return count( $items ) <= 3 ? self::valid( $picks ) : null;

			case 'attributes':
				$picks = array();

				foreach ( $items as $item ) {
					if ( is_array( $item ) && isset( $item['name'] ) ) {
						$i       = array_search( $item, array_column( $keys, 'path' ), true );
						$picks[] = array( false === $i ? null : $i, 'attribute', array() );
					} elseif ( is_array( $item ) && isset( $item['path'], $item['label'] ) && ! array_diff_key( $item, array( 'path' => 1, 'label' => 1, 'unit' => 1 ) ) ) {
						$i       = $key( $item['path'] );
						$named   = null !== $i && in_array( $item['label'], array( $keys[ $i ]['name'], $keys[ $i ]['label'] ), true );
						$unit    = ! isset( $item['unit'] ) || ( null !== $i && self::unit( $keys[ $i ], $keys ) === $item['unit'] );
						$picks[] = array( $i, $named && $unit ? 'attribute' : null, array() );
					} else {
						$picks[] = array( null );
					}
				}

				return self::valid( $picks );

			default:
				return self::valid( array( self::unspec( $target, $spec, $keys ) ) );
		}
	}

	/**
	 * One spec of a single key as a pick with its settings, when they build this very spec again.
	 *
	 * @param mixed $spec A path or {path|paths, map, template, prefix, unit, source_unit, vat_included, vat_rate, first}.
	 * @return array [key, choice, settings], or [null] when the spec is more than that.
	 */
	private static function unspec( string $choice, $spec, array $keys ): array {
		if ( is_string( $spec ) ) {
			return array( self::find( $spec, $keys ), $choice, array() );
		}

		if ( ! is_array( $spec ) || array_is_list( $spec ) ) {
			return array( null );
		}

		$paths = (array) ( $spec['paths'] ?? array( $spec['path'] ?? null ) );
		$i     = is_string( $paths[0] ?? null ) && count( $paths ) <= 2 ? self::find( $paths[0], $keys ) : null;

		if ( null === $i ) {
			return array( null );
		}

		$unit = (string) ( $spec['source_unit'] ?? '' );

		if ( isset( $spec['unit'] ) ) {
			$unit = self::unit( $keys[ $i ], $keys ) === $spec['unit'] ? 'key' : '?';
		}

		$opts = array(
			'fallback'   => is_string( $paths[1] ?? null ) ? $paths[1] : '',
			'map'        => isset( $spec['map'] ) ? (string) self::map_text( (array) $spec['map'] ) : '',
			'template'   => is_string( $spec['template'] ?? null ) ? $spec['template'] : '',
			'prefix'     => is_string( $spec['prefix'] ?? null ) ? $spec['prefix'] : '',
			'split'      => is_string( $spec['split'] ?? null ) ? $spec['split'] : '',
			'unit'       => $unit,
			'vat'        => empty( $spec['vat_included'] ) ? '' : '1',
			'rate'       => is_scalar( $spec['vat_rate'] ?? null ) ? (string) $spec['vat_rate'] : '',
			'taxonomies' => is_array( $spec['taxonomies'] ?? null ) ? ( implode( ',', $spec['taxonomies'] ) ?: ',' ) : '',
		);
		$pick = array( $i, $choice, self::opts( $choice, array_filter( $opts, 'strlen' ) ) );

		return self::same( self::spec( $pick, $keys ), $spec ) ? $pick : array( null );
	}

	/**
	 * The spec of one key with its settings: a plain path when there are none.
	 *
	 * @param array $pick [key, choice, settings].
	 * @return string|array
	 */
	private static function spec( array $pick, array $keys ) {
		[ $i, $choice, $o ] = $pick;

		$path = $keys[ $i ]['path'];
		$spec = isset( $o['fallback'] ) ? array( 'paths' => array( $path, $o['fallback'] ) ) + ( 'gallery' === $choice ? array( 'first' => true ) : array() ) : array( 'path' => $path );
		$unit = $o['unit'] ?? '';

		if ( isset( $o['map'] ) ) {
			$spec['map'] = self::text_map( $o['map'], Profile::targets( true )[ self::choices()[ $choice ]['field'] ]['type'] );
		}

		foreach ( array( 'prefix', 'template', 'split' ) as $name ) {
			if ( isset( $o[ $name ] ) ) {
				$spec[ $name ] = $o[ $name ];
			}
		}

		if ( isset( $o['taxonomies'] ) ) {
			$spec['taxonomies'] = array_values( array_filter( explode( ',', $o['taxonomies'] ) ) );
		}

		if ( 'key' === $unit && null !== self::unit( $keys[ $i ], $keys ) ) {
			$spec['unit'] = self::unit( $keys[ $i ], $keys );
		} elseif ( '' !== $unit && 'key' !== $unit ) {
			$spec['source_unit'] = $unit;
		}

		if ( isset( $o['vat'] ) ) {
			$spec['vat_included'] = true;

			if ( isset( $o['rate'] ) ) {
				$spec['vat_rate'] = is_numeric( $o['rate'] ) ? 0 + $o['rate'] : $o['rate'];
			}
		}

		return array( 'path' ) === array_keys( $spec ) ? $path : $spec;
	}

	/** The settings a choice takes, sorted, so two picks compare as equal. */
	private static function opts( string $choice, array $opts ): array {
		$opts = array_filter( $opts, static fn( $v, $name ) => isset( self::OPTS[ $name ] ) && in_array( $choice, self::opt_for( $name ), true ), ARRAY_FILTER_USE_BOTH );

		ksort( $opts );

		return $opts;
	}

	/**
	 * Two specs are the same: keys in any order, numbers as numbers; a value map keeps its order; the
	 * brand's taxonomies set to the default are the same as none set.
	 */
	private static function same( $a, $b ): bool {
		return self::canon( self::plain( $a ) ) === self::canon( self::plain( $b ) );
	}

	/**
	 * @param mixed $spec A spec, or specs by field.
	 * @return mixed
	 */
	private static function plain( $spec ) {
		if ( is_array( $spec ) && isset( $spec['brand'] ) ) {
			$spec['brand'] = self::plain( $spec['brand'] );
		} elseif ( is_array( $spec ) && isset( $spec['taxonomies'] ) && self::brand_taxonomies() === $spec['taxonomies'] ) {
			unset( $spec['taxonomies'] );
			$spec = array( 'path' ) === array_keys( $spec ) ? $spec['path'] : $spec;
		}

		return $spec;
	}

	/**
	 * @param mixed $value A spec or part of one.
	 * @return mixed
	 */
	private static function canon( $value, bool $sort = true ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array();

		foreach ( $value as $k => $v ) {
			$out[ $k ] = self::canon( $v, 'map' !== $k );
		}

		if ( $sort && ! array_is_list( $out ) ) {
			ksort( $out );
		}

		return $out;
	}

	/**
	 * A value map as the form shows it: "vrijednost = rezultat" per line, an empty result for null.
	 *
	 * @return string|null Null when a result is not text, a whole number or null.
	 */
	private static function map_text( array $map ): ?string {
		$lines = array();

		foreach ( $map as $from => $to ) {
			if ( ! ( null === $to || is_string( $to ) || is_int( $to ) ) || str_contains( (string) $from, '=' ) ) {
				return null;
			}

			$lines[] = rtrim( $from . ' = ' . $to );
		}

		return implode( "\n", $lines );
	}

	/**
	 * The value map of the form's lines; a quantity takes whole numbers.
	 *
	 * @throws \InvalidArgumentException When a line is not "vrijednost = rezultat".
	 */
	private static function text_map( string $text, string $type ): array {
		$map = array();

		foreach ( preg_split( '/\R/', $text ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}

			$parts = array_map( 'trim', explode( '=', $line, 2 ) );

			if ( 2 !== count( $parts ) || '' === $parts[0] || ( 'quantity' === $type && '' !== $parts[1] && ! preg_match( '/^\d+$/', $parts[1] ) ) ) {
				throw new \InvalidArgumentException( esc_html( str_replace( '%s', $line, self::parts()['rule'] ) ) );
			}

			$map[ $parts[0] ] = '' === $parts[1] ? null : ( 'quantity' === $type ? (int) $parts[1] : $parts[1] );
		}

		return $map;
	}

	/**
	 * "Zaliha": a quantity (stock), an availability (in_stock) or both from one key, with what means
	 * in stock and not, the levels a value stands for and the values that say nothing; read back
	 * only when these settings build the same specs again, anything else is kept.
	 *
	 * @param array $specs stock and in_stock.
	 */
	private static function stock_picks( array $specs, array $keys ): ?array {
		$stock = $specs['stock'] ?? null;
		$avail = $specs['in_stock'] ?? null;
		$path  = is_array( $stock ) ? ( $stock['path'] ?? null ) : $stock;
		$other = is_array( $avail ) ? ( $avail['path'] ?? null ) : $avail;
		$path ??= $other;
		$map   = is_array( $avail ) ? (array) ( $avail['map'] ?? array() ) : array();
		$text  = static fn( bool $as ) => implode( ', ', array_keys( array_filter( $map, static fn( $v, $k ) => $as === $v && '*' !== $k, ARRAY_FILTER_USE_BOTH ) ) );
		$i     = is_string( $path ) && ( null === $other || $other === $path ) ? self::find( $path, $keys ) : null;

		if ( null === $i ) {
			return null;
		}

		$unknown = is_array( $stock ) ? ( $stock['unknown'] ?? null ) : ( is_array( $avail ) ? ( $avail['unknown'] ?? null ) : null );
		$opts    = array(
			'stock'   => $text( true ),
			'out'     => $text( false ),
			'levels'  => is_array( $stock ) && isset( $stock['map'] ) ? (string) self::map_text( (array) $stock['map'] ) : '',
			'unknown' => is_array( $unknown ) ? implode( ', ', array_map( 'strval', $unknown ) ) : '',
		);
		$picks   = array( array( $i, 'stock', self::opts( 'stock', array_filter( $opts, 'strlen' ) ) ) );

		return self::same( self::build( 'stock', $picks, $keys ), $specs ) ? $picks : null;
	}

	/**
	 * Picks from what was posted for one source.
	 *
	 * @param array $posted keys (index → key, as and its settings), join.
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

			// One the licence does not include is refused, whatever the form sent; a saved one is kept (keep:).
			if ( isset( self::locked()[ $as ] ) ) {
				throw new \InvalidArgumentException( sprintf( self::parts()['locked'], self::name( $as ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$target = self::choices()[ $as ]['field'] ?? null;

			// One key per choice, besides the gallery, tags and attributes; a pairs field is only an attribute; the sku only in the main source.
			if ( null === $target || isset( $used[ $as ] ) || ( is_array( $keys[ $i ]['path'] ) && 'attribute' !== $as ) || ( 'sku' === $as && ! $main ) || 'keep' === ( $out[ $target ] ?? null ) ) {
				continue;
			}

			if ( ! self::choices()[ $as ]['multi'] ) {
				$used[ $as ] = true;
			}

			$out[ $target ][] = array( (int) $i, $as, self::posted_opts( $as, (array) $choice, $keys, (int) $i ) );
		}

		if ( ! $main ) {
			$join = $posted['join'] ?? null;

			unset( $out['sku'] );

			if ( 'keep' === $join ) {
				$out['sku'] = 'keep';
			} elseif ( is_numeric( $join ) && is_string( $keys[ (int) $join ]['path'] ?? null ) ) {
				$out['sku'] = array( array( (int) $join, 'sku', array() ) );
			}
		}

		return array_map( static fn( $p ) => is_array( $p ) ? self::sort( $p ) : $p, $out );
	}

	/**
	 * The settings posted with a choice, cleaned and checked; a fallback or a VAT rate's key goes by
	 * its path.
	 *
	 * @throws \InvalidArgumentException When a unit, a fallback or a VAT rate is not one the form offers.
	 */
	private static function posted_opts( string $as, array $choice, array $keys, int $i ): array {
		$opts  = array();
		$field = self::choices()[ $as ]['field'];
		$path  = static function ( string $label ) use ( $keys ): ?string {
			$k = array_search( $label, array_column( $keys, 'label' ), true );

			return false === $k || ! is_string( $keys[ $k ]['path'] ) ? null : $keys[ $k ]['path'];
		};

		foreach ( array_keys( self::OPTS ) as $name ) {
			if ( ! in_array( $as, self::opt_for( $name ), true ) || ! isset( $choice[ $name ] ) ) {
				continue;
			}

			$value = (string) $choice[ $name ];
			// A separator keeps its spaces (" - "): only tags and control characters go.
			$value = 'split' === $name ? mb_substr( (string) preg_replace( '/[\x00-\x1F<>]/', '', $value ), 0, 10 ) : ( in_array( $name, array( 'map', 'levels' ), true ) ? trim( sanitize_textarea_field( $value ) ) : trim( sanitize_text_field( $value ) ) );

			if ( '' !== $value ) {
				$opts[ $name ] = $value;
			}
		}

		// Taxonomy names, each once; one the shop no longer has stays as saved (Product_Writer skips it).
		// The default is not saved, so a profile keeps it as before; none at all is "," (an empty list).
		if ( isset( $opts['taxonomies'] ) ) {
			$list = array_values( array_unique( array_filter( array_map( 'sanitize_key', explode( ',', $opts['taxonomies'] ) ) ) ) );

			if ( self::brand_taxonomies() === $list ) {
				unset( $opts['taxonomies'] );
			} else {
				$opts['taxonomies'] = implode( ',', $list ) ?: ',';
			}
		}

		// A size whose unit the form did not send takes the unit beside its key, as before.
		if ( in_array( $as, self::SIZES, true ) && ! array_key_exists( 'unit', $choice ) && null !== $keys[ $i ]['unit'] ) {
			$opts['unit'] = 'key';
		}

		$units = array_merge( array_keys( Normalizer::UNITS[ Profile::targets( true )[ $field ]['type'] ] ?? array() ), array( 'value' ), null === $keys[ $i ]['unit'] ? array() : array( 'key' ) );

		if ( isset( $opts['unit'] ) && ! in_array( $opts['unit'], $units, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Odaberi jedinicu s popisa.', 'connect-by-code' ) );
		}

		if ( isset( $opts['fallback'] ) ) {
			$opts['fallback'] = $path( $opts['fallback'] ) ?? throw new \InvalidArgumentException( esc_html__( 'Rezervni ključ mora biti ključ ovog izvora.', 'connect-by-code' ) );
		}

		if ( isset( $opts['rate'] ) ) {
			$rate          = str_replace( ',', '.', $opts['rate'] );
			$opts['rate']  = is_numeric( $rate ) && (float) $rate >= 0 ? $rate : ( $path( $opts['rate'] ) ?? throw new \InvalidArgumentException( esc_html( self::parts()['rate'] ) ) );
		}

		return self::opts( $as, $opts );
	}

	/**
	 * The specs of a target from its picks.
	 *
	 * @return array<string, mixed>
	 */
	private static function build( string $target, array $picks, array $keys ): array {
		$path = static fn( $pick ) => $keys[ $pick[0] ]['path'];
		$one  = static fn( array $list ) => 1 === count( $list ) ? $list[0] : $list;

		if ( Profile::targets( true )[ $target ]['gather'] && 'attributes' !== $target ) {
			return array( $target => $one( array_map( static fn( $p ) => self::spec( $p, $keys ), $picks ) ) );
		}

		switch ( $target ) {
			case 'description':
				return array( $target => $one( array_map( $path, $picks ) ) );

			case 'category_path':
				return array( $target => $one( array_map( static fn( $p ) => isset( $p[2]['split'] ) ? array( 'path' => $path( $p ), 'split' => $p[2]['split'] ) : $path( $p ), $picks ) ) );

			case 'stock':
				return self::stock( $picks[0], $keys );

			case 'attributes':
				return array( $target => $one( array_map( static fn( $p ) => is_array( $path( $p ) ) ? $path( $p ) : array_filter( array( 'path' => $path( $p ), 'label' => $keys[ $p[0] ]['name'], 'unit' => self::unit( $keys[ $p[0] ], $keys ) ) ), $picks ) ) );

			default:
				return array( $target => self::spec( $picks[0], $keys ) );
		}
	}

	/**
	 * "Zaliha" on one key: a field of numbers (or one with levels) is the quantity, text the
	 * availability; what means in stock or not makes an availability map beside it.
	 *
	 * @param array $pick [key, "stock", settings].
	 * @return array stock and/or in_stock.
	 */
	private static function stock( array $pick, array $keys ): array {
		$o       = $pick[2];
		$path    = $keys[ $pick[0] ]['path'];
		$map     = self::stock_map( $o['stock'] ?? '', $o['out'] ?? '' );
		$unknown = isset( $o['unknown'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', $o['unknown'] ) ), 'strlen' ) ) : array();
		$count   = isset( $o['levels'] ) || in_array( $keys[ $pick[0] ]['kind'], self::NUMERIC, true );
		$out     = array();

		if ( $count ) {
			$spec         = array( 'path' => $path ) + ( isset( $o['levels'] ) ? array( 'map' => self::text_map( $o['levels'], 'quantity' ) ) : array() ) + ( $unknown ? array( 'unknown' => $unknown ) : array() );
			$out['stock'] = 1 === count( $spec ) ? $path : $spec;
		}

		if ( $map || ! $count ) {
			$spec            = array( 'path' => $path ) + ( $map ? array( 'map' => $map ) : array() ) + ( $unknown && ! $count ? array( 'unknown' => $unknown ) : array() );
			$out['in_stock'] = 1 === count( $spec ) ? $path : $spec;
		}

		return $out;
	}

	/**
	 * @param array $picks [key, choice, settings]; a key or choice of null: the spec is more than choices.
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

	/**
	 * "da, Dovoljno*" and "Po narudžbi*" → {"da": true, "Dovoljno*": true, "Po narudžbi*": false,
	 * "*": false}; with only values that mean "not in stock", the rest is in stock.
	 */
	private static function stock_map( string $in, string $out = '' ): array {
		$list = static fn( string $values ) => array_filter( array_map( 'trim', explode( ',', $values ) ), 'strlen' );
		$map  = array_fill_keys( $list( $in ), true ) + array_fill_keys( $list( $out ), false );

		return $map ? $map + array( '*' => ! $list( $in ) ) : array();
	}

	/**
	 * @param mixed $spec A field spec, a list of them, or a source's fields.
	 * @return string[] Every path in it, also suffix, fallback and VAT rate paths, once.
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

		// A VAT rate's key is a key of the source too.
		$rate = is_string( $spec['vat_rate'] ?? null ) && ! is_numeric( $spec['vat_rate'] ) ? array( $spec['vat_rate'] ) : array();

		return array_values( array_unique( array_merge( array_map( 'strval', (array) ( $spec['paths'] ?? $spec['path'] ) ), isset( $spec['suffix'] ) ? self::paths( $spec['suffix'] ) : array(), $rate ) ) );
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
