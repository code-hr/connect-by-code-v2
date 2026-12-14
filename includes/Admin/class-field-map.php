<?php
/**
 * Field mapping of a profile's sources, shared by the wizard (step Mapiranje) and the supplier page:
 * every key of a source (the detected fields, and the paths its mapping uses that the sample lacks)
 * gets one row with a choice "Uvozi kao"; a key may go to more fields in rows added under the table
 * (more). The mapping is deliberately simple and the same for every supplier, a template's or one's
 * own: a key goes to a field, nothing more. What a value means is the normalization's (Normalizer:
 * numbers, units beside a key, text availability), never a setting of the mapping.
 *
 * A field of one value goes to one key of the whole supplier; only the lists (gallery, tags,
 * attributes, the shop's lists) take more. The main source (the first catalog) picks the sku; every
 * other source is joined to it by its product identifier, one of its keys (Probe::join() finds it).
 * The identifier is not the field sku. Its spec may carry an identity rule of the template (a suffix:
 * MICROLINE's #kit), which stays while the same key is chosen.
 *
 * "Količina" is the one field with more than a key: how its values are read (Stock: a quantity or
 * only a status, and rules for special values), shown under the table when a key is mapped to it,
 * with what the sample holds (Probe::scan() values). A saved stock spec of an older form (a value
 * map, availability words) is shown as rules to confirm; saving writes what the rules say. A value
 * of the sample that no rule covers is refused on save (it would be unknown, never sold).
 *
 * A spec that is more than a key (a value map, a fallback key, a template, the first photos…) is no
 * longer a mapping: view() names it (rules) and shows its field on its first key; it stays as saved
 * while that key keeps the field, and goes when the key changes (its rule never moves to another key). A field the shop no longer has or the licence does not include stays as saved
 * (keep:), named with its reason. The categories are not a choice: their keys are set with the
 * categories (category()), a mapping keeps them. Choices that did not change give back the spec
 * they came from, so a mapping saved without changes is the same JSON.
 *
 * Keys show without a leading "@" (an XML attribute); "(atribut)" only where an element of that
 * name is there too. A unit beside a value (mass/@uom next to mass) joins its row: the example
 * reads "9,1 kg" and a size is read with that unit.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Per_Item;

defined( 'ABSPATH' ) || exit;

class Field_Map {

	/** A key that is the unit of the element it belongs to: mass/@uom. */
	private const UNIT = '#^(.+)/@(?:uom|unit|units)$#i';

	private const NUMERIC = array( 'int', 'decimal' );

	private const SIZES = array( 'weight', 'length', 'width', 'height' );

	/**
	 * What a value may get in Postavke mapiranja (Normalizer), by the type of its field: spaces taken
	 * out, text replaced, text before and after, the decimal separator, the unit of the source, the
	 * base address of relative URLs, whether a price includes VAT (and its rate). A type without one (EAN, stock, categories, attributes, choices)
	 * has none: its value is read as it is.
	 */
	private const SHAPES = array(
		'id'        => array( 'spaces', 'replace' ),
		'text'      => array( 'spaces', 'replace', 'affix' ),
		'html'      => array( 'replace', 'affix' ),
		'tags'      => array( 'split', 'replace', 'affix' ),
		'price'     => array( 'decimal', 'tax', 'replace' ),
		'number'    => array( 'decimal', 'replace' ),
		'weight'    => array( 'decimal', 'unit', 'replace' ),
		'dimension' => array( 'decimal', 'unit', 'replace' ),
		'url'       => array( 'base', 'replace' ),
		'urls'      => array( 'base', 'replace' ),
	);

	/** The spec keys of each part of SHAPES (Normalizer). */
	private const PARTS = array(
		'spaces'  => array( 'spaces' ),
		'replace' => array( 'replace' ),
		'affix'   => array( 'before', 'after' ),
		'decimal' => array( 'decimal' ),
		'unit'    => array( 'source_unit', 'unit' ),
		'base'    => array( 'prefix' ),
		'tax'        => array( 'vat_included', 'vat_rate' ),
		'split'      => array( 'split' ),
		'taxonomies' => array( 'taxonomies' ),
		'specs'      => array( 'to', 'skip', 'global' ),
	);

	/**
	 * The choices of "Uvozi kao" from the fields' registry with the shop's targets (Profile::targets( true )),
	 * in menu order: id => label, group (an optgroup), kind (core, or attr, tax, acf, meta for the
	 * shop's), field, multi and write. A core choice fills a normalized field; the shop's choice is its
	 * target's id. write is the field's part: offer (the bulk price and stock write) or content.
	 * multi: more than one key may take it. A target the licence does not include is not offered
	 * (locked() shows it, disabled).
	 *
	 * @return array<string, array{label: string, group: string, kind: string, field: string, multi: bool, write: string}>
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
				);
			}
		}

		return $out;
	}

	/**
	 * Whether a choice takes a key of name–value pairs whole (a supplier's properties): the properties
	 * (Svojstva proizvoda), or a text the properties become (Normalizer: a table in an HTML field, lines in
	 * a text field of the shop's: ACF, meta). A single value (sku, price, quantity…) never does.
	 *
	 * @param string $as A choice, or a target the licence does not include (locked()).
	 */
	public static function takes_pairs( string $as ): bool {
		$field  = self::choices()[ $as ]['field'] ?? $as;
		$target = Profile::targets( true )[ $field ] ?? null;

		return null !== $target && ( 'attributes' === $field || 'html' === $target['type'] || ( 'text' === $target['type'] && in_array( strtok( $field, ':' ), array( 'acf', 'meta' ), true ) ) );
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

	/** @return string[] Fields some source must fill; the main source also fills sku, every other one is joined. */
	public static function required(): array {
		return array_keys( array_filter( Profile::targets(), static fn( $t ) => '' !== $t['required'] ) );
	}

	/**
	 * Fields a mapping is read for, in the order a new mapping writes them ("stock" also stands for
	 * in_stock): those offered, those no longer offered (a note), and a target of the shop a mapping
	 * has ($have) that it does not have now or the licence does not include.
	 *
	 * @param array $have A source's specs.
	 * @return string[]
	 */
	private static function fields( array $have = array() ): array {
		$fields = array_keys( array_filter( Profile::targets( true ), static fn( $t ) => $t['choices'] || '' !== $t['note'] ) );

		return array_merge( $fields, array_values( array_diff( array_filter( array_map( 'strval', array_keys( $have ) ), array( Targets::class, 'is' ) ), $fields ) ) );
	}

	/** Why a mapped target of the shop is not written now: '' when it is. */
	private static function unwritten( string $target ): string {
		if ( ! Targets::is( $target ) ) {
			return '';
		}

		$found = Profile::targets( true )[ $target ] ?? null;

		if ( null === $found ) {
			return __( 'trenutačno nije dostupno u trgovini; ne upisuje se dok se ne vrati', 'connect-by-code' );
		}

		return Targets::allowed( $found ) ? '' : __( 'nije uključeno u licencu (dostupno u višem paketu); ne upisuje se dok ga licenca ne uključi', 'connect-by-code' );
	}

	/**
	 * One source for the component.
	 *
	 * @param array $source Source as in the profile JSON.
	 * @param array $scan   Its probe: detected fields, records, join_check.
	 * @param bool  $main   The main source: it picks the sku; another one is joined by its identifier.
	 * @return array{id: string, label: string, note: string, format: string, records: int, main: bool, reference: bool, keys: array[], more: array[], join: ?int, rules: string[], mapped: string[], stock: array, values: array}
	 *         keys: label (the path, which the form sends back), name (shown), example, pairs, unit (a unit's row), with (its unit's label), as, keep (the label of a kept choice).
	 *         more: a key's further choices, each with i (the key) and what a key's row has.
	 *         rules: what the mapping has that is more than a key (field and its keys).
	 *         mapped: the fields of one value it fills.
	 *         stock: its stock (stock_view()); values: by key label what the sample holds and the
	 *         rules a status would start with (Stock::summary(), suggest()).
	 */
	public static function view( array $source, array $scan, bool $main, array $bases = array() ): array {
		$fields  = (array) $source['fields'];
		$keys    = self::keys( $fields, (array) ( $scan['fields'] ?? array() ), self::tree_keys( $source ) );
		$example = static fn( $k ) => (string) ( $k['examples'][0] ?? '' );
		$rows    = array_map(
			static fn( $k ) => array(
				'label'   => $k['label'],
				'name'    => $k['name'],
				'example' => trim( $example( $k ) . ( null === $k['unit'] || '' === $example( $k ) ? '' : ' ' . $example( $keys[ $k['unit'] ] ) ) ),
				'pairs'   => is_array( $k['path'] ),
				'unit'    => null !== $k['of'],
				'with'    => null === $k['unit'] ? '' : $keys[ $k['unit'] ]['label'],
				'as'      => '',
				'keep'    => '',
				'rules'   => array(),
				'value'   => array(),
				'chain'   => array(),
			),
			$keys
		);
		$join   = null;
		$rules  = array();
		$more   = array();
		// The first choice of a key is its row, any other one a row of its own under the table.
		$assign = static function ( ?int $i, string $as, string $keep = '', array $rules = array(), array $value = array(), array $chain = array() ) use ( &$rows, &$more ): void {
			if ( null === $i ) {
				return;
			}

			$set = array( 'as' => $as, 'keep' => $keep, 'rules' => $rules, 'value' => $value, 'chain' => $chain );

			if ( '' === $rows[ $i ]['as'] ) {
				$rows[ $i ] = array_merge( $rows[ $i ], $set );
			} else {
				$more[] = array_merge( $rows[ $i ], array( 'i' => $i ), $set );
			}
		};

		foreach ( self::groups( $fields, $keys ) as $target => $picks ) {
			$first = self::find( self::paths( self::specs( $fields, $target ) )[0] ?? '', $keys );

			if ( 'sku' === $target && ! $main ) {
				$join = $first;
				continue;
			}

			// Stock of an older form: its key keeps "Količina", its rules are confirmed under the table.
			if ( 'stock' === $target && null === $picks ) {
				$assign( $first, 'stock' );
				continue;
			}

			if ( '' !== self::unwritten( $target ) ) {
				$assign( $first, 'keep:' . $target, self::name( $target ) . ' (' . self::unwritten( $target ) . ')' );
				continue;
			}

			if ( null !== $picks ) {
				foreach ( $picks as [ $i, $choice ] ) {
					$assign( $i, $choice, '', self::rules_of( $fields[ $target ] ?? null ), self::value_of( $target, $fields[ $target ] ?? null, $keys[ $i ]['path'] ?? '', (string) ( $source['url_base'] ?? '' ) ), self::chain_of( (string) $target, $fields[ $target ] ?? null, (string) $source['id'], $bases ) );
				}
				continue;
			}

			// More than a key: named, and its field (if it is still a choice) shown on its first key.
			$rules[] = self::name( $target ) . ' (' . implode( ', ', array_map( array( self::class, 'bare' ), self::paths( self::specs( $fields, $target ) ) ) ) . ')';

			if ( Profile::targets( true )[ $target ]['choices'] ) {
				$assign( $first, (string) array_key_first( Profile::targets( true )[ $target ]['choices'] ) );
			}
		}

		if ( ! $main && null === $join && isset( $scan['join'] ) ) {
			$join = (int) $scan['join'];
		}

		// A unit shows in its element's row, unless a spec of its own uses it.
		$rows  = array_filter( $rows, static fn( $r ) => ! $r['unit'] || '' !== $r['as'] );
		$check = (array) ( $scan['join_check'] ?? array() );

		return array(
			'id'      => (string) $source['id'],
			'role'    => (string) ( $source['role'] ?? '' ),
			'label'   => Progress::label( $source ),
			// Why the identifier is asked for: the samples share too few values, or none (and the link the values suggest).
			// A source linked to another (a reference, a tree's full path) is not joined to the main sku: a check of
			// that from before its link (Probe::needs() makes none for it) says nothing about it.
			'note'    => empty( $source['link'] ) ? trim( ( $check && 'ok' !== $check['status'] ? Probe::join_text( $check ) : '' ) . ( isset( $scan['link_check'] ) ? ' ' . $scan['link_check']['text'] : '' ) ) : '',
			// Its link to another source (Profile::links()) and the probe's counts of every pair of keys.
			'link'    => array(
				'source' => (string) ( $source['link']['source'] ?? '' ),
				'to'     => $source['link']['to'] ?? '',
			),
			'tree'    => (array) ( $source['tree'] ?? array() ),
			'reference' => ! $main && self::reference( $source ),
			// Read one product at a time: joined by the sku asked for (Per_Item), never a key to choose; that key is no row.
			'auto'    => Per_Item::is( $source ) ? ( Per_Item::SKU[ $source['format'] ?? '' ] ?? Per_Item::SKU['xml'] ) : '',
			'path'    => Profile::PATH === ( $source['fields']['sku'] ?? null ),
			'pairs'   => (array) ( $scan['link_pairs'] ?? array() ),
			'format'  => (string) ( $source['format'] ?? '' ),
			'records' => (int) ( $scan['records'] ?? 0 ),
			'main'    => $main,
			'keys'    => $rows,
			'more'    => array_values( array_filter( $more, static fn( $m ) => isset( $rows[ $m['i'] ] ) ) ),
			'join'    => $join,
			'rules'   => $rules,
			'stock'   => self::stock_view( $fields, (array) ( $scan['values'] ?? array() ) ),
			'values'  => self::values( $keys, (array) ( $scan['values'] ?? array() ) ),
			'mapped'  => array_values( array_filter( array_map( 'strval', array_keys( $fields ) ), static fn( $f ) => ! in_array( $f, array( 'sku', 'category_path' ), true ) && empty( Profile::targets( true )[ $f ]['gather'] ) ) ),
		);
	}

	/**
	 * What the categories come from, in short (tab Kategorije i marže, the wizard's step): the
	 * source and its levels, and the sources of their hierarchy and display names (reference()).
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @return array{ok: bool, from: string, refs: string}
	 */
	public static function category_setup( array $sources ): array {
		$from = array();
		$refs = array();

		foreach ( $sources as $source ) {
			if ( isset( $source['fields']['category_path'] ) ) {
				$cat    = self::category( $source, array() );
				$from[] = Progress::label( $source ) . ' · ' . ( null === $cat['levels'] ? $cat['rule'] : implode( ' › ', array_map( array( self::class, 'bare' ), $cat['levels'] ) ) );
			}

			if ( self::reference( $source ) ) {
				/* translators: %s: source name */
				$refs[] = sprintf( empty( $source['tree']['label'] ) ? __( 'Hijerarhija: %s', 'connect-by-code' ) : __( 'Prikazni nazivi: %s', 'connect-by-code' ), Progress::label( $source ) );
			}
		}

		return array(
			'ok'   => (bool) $from,
			/* translators: %s: source and its levels */
			'from' => $from ? sprintf( __( 'Izvor: %s', 'connect-by-code' ), implode( '; ', $from ) ) : __( 'Kategorije još nisu mapirane: odaberi ključ kategorije u mapiranju.', 'connect-by-code' ),
			'refs' => $refs ? implode( ' · ', $refs ) : __( 'Bez zasebnih izvora hijerarhije i prikaznih naziva.', 'connect-by-code' ),
		);
	}

	/**
	 * A source only for the categories' hierarchy or display names: it has a tree and maps nothing
	 * of the products but its identifier. Told by its configuration only (never by name, supplier
	 * or format); a source that maps anything more is a mixed one.
	 *
	 * @param array $source Source as in the profile JSON.
	 */
	public static function reference( array $source ): bool {
		return ! empty( $source['tree'] ) && ! array_diff( array_keys( (array) ( $source['fields'] ?? array() ) ), array( 'sku' ) );
	}

	/**
	 * The sentence for a field of one value that more than one source fills (a mapping saved before
	 * the rule; field-map.js builds the same while the user corrects it).
	 *
	 * @param array[] $views view() of each source.
	 * @return string '' when none.
	 */
	/** A catalog status stored beside a source that supplies the quantity (Profile::settle()). */
	private static function stock_standby( array $a, array $b ): bool {
		return ( 'catalog' === ( $a['role'] ?? '' ) ) !== ( 'catalog' === ( $b['role'] ?? '' ) );
	}

	public static function dupes( array $views ): string {
		$by    = array();
		$stock = array();

		foreach ( $views as $view ) {
			foreach ( $view['mapped'] as $field ) {
				$by[ 'in_stock' === $field ? 'stock' : $field ][ $view['label'] ] = true;
			}

			if ( in_array( 'stock', $view['mapped'], true ) ) {
				$stock[ $view['label'] ] = (string) ( $view['role'] ?? '' );
			}
		}

		// A catalog's stored status next to a source that supplies the quantity is not a second stock.
		if ( in_array( 'catalog', $stock, true ) && count( $stock ) > 1 && count( array_unique( $stock ) ) > 1 ) {
			unset( $by['stock'] );
		}

		foreach ( $by as $field => $sources ) {
			if ( count( $sources ) > 1 ) {
				return sprintf( self::parts()['dupe'], self::name( $field ), implode( ', ', array_keys( $sources ) ) );
			}
		}

		return '';
	}

	/**
	 * The categories of a source for the step Kategorije i marže: its keys (path => name) and the
	 * keys and separator its categories come from, or null when its spec is more than that (kept as
	 * it is: rule says what it does).
	 *
	 * @return array{keys: array<string, string>, levels: string[]|null, split: string, rule: string}
	 */
	public static function category( array $source, array $scan ): array {
		$keys  = self::keys( (array) $source['fields'], (array) ( $scan['fields'] ?? array() ) );
		$spec  = $source['fields']['category_path'] ?? null;
		$items = null === $spec ? array() : ( is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec ) );
		$plain = array();
		$split = array();

		// Keys with one separator for all (or none): any other spec is the template's rule.
		foreach ( $items as $item ) {
			$path    = is_string( $item ) ? $item : ( is_array( $item ) && is_string( $item['path'] ?? null ) && ! array_diff_key( $item, array( 'path' => 1, 'split' => 1 ) ) ? $item['path'] : null );
			$plain[] = $path;
			$split[] = is_array( $item ) ? (string) ( $item['split'] ?? '' ) : '';
		}

		$plain = in_array( null, $plain, true ) || count( array_unique( $split ) ) > 1 ? null : $plain;

		return array(
			'keys'   => array_column( array_filter( $keys, static fn( $k ) => is_string( $k['path'] ) && null === $k['of'] ), 'name', 'label' ),
			'levels' => $plain,
			'split'  => null === $plain ? '' : (string) ( $split[0] ?? '' ),
			'rule'   => null === $plain ? implode( ' + ', array_map( array( self::class, 'bare' ), self::paths( $spec ) ) ) . ', ' . __( 's pretvorbom', 'connect-by-code' ) : '',
		);
	}

	/**
	 * The sources with the posted mapping.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $found   Detected fields by source id.
	 * @param array   $posted  By source id: keys (index → key, as), more (a key's further choices: i,
	 *                         key, as), join (the identifier's index), category (levels: the keys'
	 *                         paths in order, split; absent: kept as it is), stock (mode, rules).
	 * @param array[] $values  By source id the sample's values by path (Probe::scan()): a value no
	 *                         stock rule covers is refused.
	 * @return array[] The sources with their new fields.
	 * @throws \InvalidArgumentException When a required field or an identifier is missing, the keys are not the ones the form showed, a field goes to two sources, or the stock rules are not valid or leave values of the sample open.
	 */
	public static function apply( array $sources, array $found, array $posted, array $values = array() ): array {
		$main    = Profile::main( $sources );
		$names   = array_combine( array_map( 'strval', array_column( $sources, 'id' ) ), array_map( array( Progress::class, 'label' ), $sources ) );
		$by      = array_column( $sources, null, 'id' );
		$all     = array();
		$missing = array();
		$owner   = array();

		foreach ( $sources as &$source ) {
			$id     = (string) $source['id'];
			$old    = (array) $source['fields'];
			$keys   = self::keys( $old, $found[ $id ] ?? array() );
			$was    = self::groups( $old, $keys );
			$rules  = array();
			$shaped = array();
			$chains = array();
			$chosen = self::chosen( (array) ( $posted[ $id ] ?? array() ), $keys, $id === $main, $rules, $shaped, $chains );
			$fields = array();

			foreach ( self::fields( $old ) as $target ) {
				$picks = $chosen[ $target ] ?? array();

				// Stock as its rules under the table say (sent with the form), on the key chosen.
				if ( 'stock' === $target && is_array( $picks ) && isset( $posted[ $id ]['stock'] ) ) {
					$fields += self::stock( $keys[ $picks[0][0] ]['path'], (array) $posted[ $id ]['stock'] );
				} elseif ( 'keep' === $picks || ( $picks && $picks === ( $was[ $target ] ?? self::first( $old, $target, $keys ) ) ) ) {
					// Unchanged choices keep their spec as it is (a size's unit, the identifier's #kit, a rule).
					$fields += self::specs( $old, $target );
				} elseif ( $picks ) {
					$fields += self::build( $target, $picks, $keys );
				}
			}

			// Each mapping with the rules its row sent (Record_Rules), checked against the source's keys.
			foreach ( $fields as $target => $spec ) {
				if ( is_array( $chosen[ $target ] ?? null ) ) {
					$fields[ $target ] = self::with_rules( (string) $target, $spec, $rules[ $target ] ?? array(), $keys, $names[ $id ] );
				}
			}

			// And with the value's processing its rows sent (Postavke mapiranja); a row that sent none keeps the spec's.
			foreach ( $shaped as $target => $by_key ) {
				if ( isset( $fields[ $target ] ) ) {
					$fields[ $target ] = self::with_value( (string) $target, $fields[ $target ], $by_key, $keys, (string) ( $source['url_base'] ?? '' ) );
				}
			}

			// And with the values in its place its row sent, in order (Profile::chains() checks the rest).
			foreach ( $chains as $target => $chain ) {
				if ( isset( $fields[ $target ] ) ) {
					$fields[ $target ] = self::with_chain( (string) $target, $fields[ $target ], $chain, $by, $found, $names[ $id ], $id );
				}
			}

			// A value of the sample its stock does not cover would be unknown: refused (open()).
			if ( isset( $fields['stock'] ) ) {
				self::open( $fields['stock'], $values[ $id ] ?? array(), (string) ( $source['decimal'] ?? 'auto' ) );
			}

			// The categories come from the step Kategorije i marže, or stay as they are.
			$fields += self::categories( $old, $posted[ $id ]['category'] ?? null, $keys );

			// Fields the source had keep their place, so an unchanged mapping is the same JSON.
			$fields = array_replace( array_intersect_key( $old, $fields ), $fields );

			// A source read one product at a time is identified by the sku asked for (Profile sets it), never a key to choose.
			if ( Per_Item::is( $source ) ) {
				unset( $fields['sku'] );
			} elseif ( ! isset( $fields['sku'] ) ) {
				$missing[] = $id === $main ? 'sku' : 'join:' . $names[ $id ];
			}

			// A field of one value goes to one source: no source, a template's neither, has it twice.
			foreach ( array_diff( array_keys( $fields ), array( 'sku' ) ) as $field ) {
				$field = 'in_stock' === $field ? 'stock' : (string) $field;

				if ( ! empty( Profile::targets( true )[ $field ]['gather'] ) ) {
					continue;
				}

				if ( isset( $owner[ $field ] ) && $owner[ $field ] !== $id ) {
					// Both already map stock and one is the catalog: its status stays stored beside the
					// source that supplies the quantity (from_array drops it only while that source is on).
					// A new second stock is still refused.
					$other = $by[ $owner[ $field ] ] ?? array();

					if ( 'stock' === $field && isset( $old['stock'], $other['fields']['stock'] ) && self::stock_standby( $source, $other ) ) {
						if ( 'catalog' !== ( $source['role'] ?? '' ) ) {
							$owner[ $field ] = $id;
						}

						continue;
					}

					throw new \InvalidArgumentException( sprintf( self::parts()['taken'], self::name( $field ), $names[ $owner[ $field ] ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$owner[ $field ] = $id;
			}

			$source['fields'] = $fields;
			$all             += $fields + ( isset( $fields['in_stock'] ) ? array( 'stock' => 1 ) : array() );

			// The link as chosen (partials/source-link.php): another source and one of its keys (or, for a
			// tree's full path, several in order), or the main sku; a tree with its keys.
			if ( $id !== $main && isset( $posted[ $id ]['link'] ) ) {
				self::relink( $source, $sources, $found, (array) $posted[ $id ]['link'], $names[ $id ], $missing );
			}
		}
		unset( $source );

		self::cycles( $sources, $names );

		// The main sku first, then the fields no source fills, then the identifiers.
		$missing = array_merge( array_intersect( array( 'sku' ), $missing ), array_diff( self::required(), array_keys( $all ) ), array_diff( $missing, array( 'sku' ) ) );

		if ( $missing ) {
			throw new \InvalidArgumentException( self::missing( $missing ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $sources;
	}

	/**
	 * The categories' settings (partials/category-settings.php, one modal for the wizard and the tab
	 * Kategorije i marže) on the sources: only the category levels and the links and trees of the
	 * sources posted, checked as Field_Map::apply() checks them (categories(), link(), cycles());
	 * every other field stays as it is.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $found   Detected fields by source id (none: only the saved keys).
	 * @param array   $posted  By source id: category (levels, split; absent: kept), link (as apply()).
	 * @return array[] The sources with their new settings.
	 * @throws \InvalidArgumentException When a choice is not one the profile can have.
	 */
	public static function settle( array $sources, array $found, array $posted ): array {
		$main    = Profile::main( $sources );
		$names   = array_combine( array_map( 'strval', array_column( $sources, 'id' ) ), array_map( array( Progress::class, 'label' ), $sources ) );
		$missing = array();

		foreach ( $sources as &$source ) {
			$id   = (string) $source['id'];
			$old  = (array) $source['fields'];
			$keys = self::keys( $old, $found[ $id ] ?? array() );

			if ( isset( $posted[ $id ]['category'] ) ) {
				$new              = array_diff_key( $old, array( 'category_path' => 1 ) ) + self::categories( $old, $posted[ $id ]['category'], $keys );
				$source['fields'] = array_replace( array_intersect_key( $old, $new ), $new );
			}

			if ( $id !== $main && isset( $posted[ $id ]['link'] ) ) {
				$key = self::relink( $source, $sources, $found, (array) $posted[ $id ]['link'], $names[ $id ], $missing );

				// Its identifier as the link names it (a tree's record id); none left: it is asked for.
				if ( '' !== $key ) {
					$source['fields'] = array( 'sku' => $key ) + $source['fields'];
				} elseif ( ! isset( $source['fields']['sku'] ) ) {
					$missing[] = 'join:' . $names[ $id ];
				}
			}
		}
		unset( $source );

		self::cycles( $sources, $names );

		if ( $missing ) {
			throw new \InvalidArgumentException( self::missing( array_values( array_unique( $missing ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $sources;
	}

	/**
	 * One source's link as posted (link()) on the source: the other sources' keys are the parents',
	 * a tree's full path becomes its identifier.
	 *
	 * @param array    $source  The source, changed.
	 * @param array[]  $sources All sources.
	 * @param array[]  $found   Detected fields by source id.
	 * @param array    $posted  The link as the component sends it.
	 * @param string   $name    The source's name.
	 * @param string[] $missing What is missing, added to.
	 * @return string The identifier the link names ('' none).
	 */
	private static function relink( array &$source, array $sources, array $found, array $posted, string $name, array &$missing ): string {
		$parents = array();

		foreach ( $sources as $other ) {
			if ( $other['id'] !== $source['id'] ) {
				// The keys of the link as saved stay keys of its source without a sample, as in link_view().
				$saved                            = ( $source['link']['source'] ?? '' ) === $other['id'] ? array_filter( (array) ( $source['link']['to'] ?? array() ), 'is_string' ) : array();
				$parents[ (string) $other['id'] ] = array_column( self::keys( (array) $other['fields'], $found[ $other['id'] ] ?? array(), array_merge( self::tree_keys( $other ), $saved ) ), 'path' );
			}
		}

		$link = self::link( $posted, array_column( self::keys( (array) $source['fields'], $found[ $source['id'] ] ?? array(), self::tree_keys( $source ) ), 'path' ), $parents, $name );

		$was = $source;

		unset( $source['link'], $source['tree'] );

		// A tree's full path is no identifier of a source that is no tree any more.
		if ( Profile::PATH === ( $source['fields']['sku'] ?? null ) && empty( $link['tree'] ) ) {
			unset( $source['fields']['sku'] );
		}

		if ( null === $link ) {
			$missing[] = 'link:' . $name;

			return '';
		}

		// The keys keep their place, so the same link is the same JSON.
		$source = array_merge( $source, array_filter( array( 'link' => $link['link'], 'tree' => $link['tree'] ) ) );
		$source = array_replace( array_intersect_key( $was, $source ), $source );

		if ( Profile::PATH === $link['key'] ) {
			$source['fields'] = array( 'sku' => Profile::PATH ) + $source['fields'];
			$missing          = array_values( array_diff( $missing, array( 'join:' . $name ) ) );
		}

		return $link['key'];
	}

	/**
	 * Every chain of links ends at the main source, or one joined by its sku, within the bound.
	 *
	 * @param array[]               $sources Sources.
	 * @param array<string, string> $names   Their names by id.
	 * @throws \InvalidArgumentException When a chain is a cycle or too long.
	 */
	private static function cycles( array $sources, array $names ): void {
		$links = array_column( array_map( static fn( $s ) => array( 'id' => $s['id'], 'to' => $s['link']['source'] ?? '' ), $sources ), 'to', 'id' );

		foreach ( array_keys( $links ) as $id ) {
			for ( $at = $id, $steps = 0; '' !== ( $links[ $at ] ?? '' ); $at = $links[ $at ], ++$steps ) {
				if ( $steps >= Profile::MAX_DEPTH || $links[ $at ] === $id ) {
					throw new \InvalidArgumentException( sprintf( self::parts()['cycle'], $names[ $id ], Profile::MAX_DEPTH ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}
			}
		}
	}

	/**
	 * A link as the component sends it (partials/source-link.php, admin.js link()), checked: another
	 * source and one of its keys, or for a tree's full path (Profile::PATH) a list of its keys in
	 * order (a composite key); the source's hierarchy (tree: its record id, parent id and name keys,
	 * root, drop, label). Every key is a key of the downloads. The mapping, the source list and the
	 * example take it from here.
	 *
	 * @param array                   $posted  source, to (a key or a list), key (this source's identifier: a key or PATH), tree.
	 * @param string[]                $own     This source's keys.
	 * @param array<string, string[]> $parents The other sources' keys by id.
	 * @param string                  $name    The source's name, for the refusal.
	 * @return array{key: string, link: array, tree: array}|null Null: another source chosen without its key.
	 * @throws \InvalidArgumentException When the choice is not one the profile can have.
	 */
	public static function link( array $posted, array $own, array $parents, string $name ): ?array {
		$parent = sanitize_key( (string) ( $posted['source'] ?? '' ) );
		$key    = (string) ( $posted['key'] ?? '' );
		$to     = $posted['to'] ?? '';
		$to     = is_array( $to ) ? array_values( array_filter( array_map( 'strval', $to ), 'strlen' ) ) : (string) $to;
		$tree   = is_array( $posted['tree'] ?? null ) ? $posted['tree'] : array();
		$fail   = static function ( string $why ) use ( $name ): void {
			throw new \InvalidArgumentException( esc_html( $name . ': ' . $why ) );
		};

		if ( '' !== $key && Profile::PATH !== $key && ! in_array( $key, $own, true ) ) {
			$key = '';
		}

		if ( $tree ) {
			$tree = array(
				'id'     => (string) ( $tree['id'] ?? '' ),
				'parent' => (string) ( $tree['parent'] ?? '' ),
				'name'   => (string) ( $tree['name'] ?? '' ),
				'root'   => 'self' === ( $tree['root'] ?? '' ) ? 'self' : 'empty',
				'drop'   => ! empty( $tree['drop'] ),
				'label'  => ! empty( $tree['label'] ),
			);

			if ( array_diff( array( $tree['id'], $tree['parent'], $tree['name'] ), $own ) || count( array_unique( array( $tree['id'], $tree['parent'], $tree['name'] ) ) ) < 3 ) {
				$fail( __( 'stablo treba tri različita ključa ovog izvora: identifikator zapisa, identifikator roditelja i naziv.', 'connect-by-code' ) );
			}
		}

		if ( '' === $parent ) {
			if ( $tree || Profile::PATH === $key ) {
				$fail( __( 'stablo se povezuje s izvorom čiji ključ navodi njegove zapise; odaberi taj izvor.', 'connect-by-code' ) );
			}

			return array( 'key' => $key, 'link' => array(), 'tree' => array() );
		}

		if ( ! isset( $parents[ $parent ] ) || array() === $to || '' === $to || array_diff( (array) $to, $parents[ $parent ] ) || count( (array) $to ) > Profile::MAX_PARTS ) {
			return null;
		}

		if ( is_array( $to ) && 1 === count( $to ) && Profile::PATH !== $key ) {
			$to = $to[0];
		}

		if ( is_array( $to ) && Profile::PATH !== $key ) {
			$fail( __( 'složeni ključ (više ključeva povezanog izvora) povezuje se samo s punom putanjom stabla.', 'connect-by-code' ) );
		}

		if ( Profile::PATH === $key && ! $tree ) {
			$fail( __( 'puna putanja je ključ samo izvora koji je stablo; uključi „Izvor je stablo”.', 'connect-by-code' ) );
		}

		if ( $tree && '' !== $key && ! in_array( $key, array( Profile::PATH, $tree['id'] ), true ) ) {
			$fail( __( 'ključ izvora koji je stablo je identifikator zapisa ili puna putanja.', 'connect-by-code' ) );
		}

		return array(
			'key'  => $key,
			'link' => array(
				'source' => $parent,
				'to'     => $to,
			),
			'tree' => $tree,
		);
	}

	/**
	 * The one sentence that says what is missing (field-map.js builds the same from parts()).
	 *
	 * @param string[] $missing sku, name, cost, stock or join:<source name>.
	 */
	private static function missing( array $missing ): string {
		$parts = self::parts();
		$names = array_map( static fn( $m ) => preg_match( '/^(join|link):(.*)$/s', $m, $x ) ? str_replace( '%s', $x[2], $parts[ $x[1] ] ) : $parts[ $m ], $missing );

		return str_replace( '%s', implode( ', ', $names ), $parts['sentence'] );
	}

	/** @return array<string, string> The sentence, the names of what can be missing (required fields from the registry) and the refusals. */
	public static function parts(): array {
		return array(
			/* translators: %s: what is missing, comma-separated */
			'sentence' => __( 'Za nastavak odaberi još: %s.', 'connect-by-code' ),
			'sku'      => __( 'šifru u glavnom izvoru', 'connect-by-code' ),
			/* translators: %s: source name */
			'join'     => __( 'identifikator proizvoda izvora %s', 'connect-by-code' ),
			/* translators: %s: source name */
			'link'     => __( 'ključ povezanog izvora za izvor %s', 'connect-by-code' ),
			/* translators: 1: source name, 2: most links in a row */
			'cycle'    => __( 'Veze izvora %1$s čine krug ili su duže od %2$d razina. Poveži ga s glavnim izvorom ili izvorom koji je s njim povezan.', 'connect-by-code' ),
			/* translators: %s: a field of the shop */
			'locked'   => __( '„%s” nije uključeno u licencu. Dostupno u višem paketu licence.', 'connect-by-code' ),
			/* translators: 1: a field of the shop, 2: source name */
			'taken'    => __( '„%1$s” se već uvozi iz izvora %2$s. Svako polje proizvoda puni se iz jednog ključa.', 'connect-by-code' ),
			/* translators: 1: a field of the shop, 2, 3: keys of the feed */
			'twice'    => __( '„%1$s” je odabrano na dva ključa (%2$s i %3$s). Svako polje proizvoda puni se iz jednog ključa.', 'connect-by-code' ),
			/* translators: 1: field name, 2: feed key */
			'again'    => __( '„%1$s” je dvaput odabrano za ključ %2$s. Ključ se u isto polje upisuje samo jednom.', 'connect-by-code' ),
			/* translators: 1: a field of the shop, 2: source names, comma-separated */
			'dupe'     => __( '„%1$s” je odabrano u više izvora (%2$s). Svako polje proizvoda puni se iz jednog izvora: u ostalima odaberi „Ne uvozi”.', 'connect-by-code' ),
			/* translators: %s: fields and their keys, comma-separated */
			'rules'    => __( 'Spremljeno mapiranje ima pravila koja tablica ne prikazuje: %s. Pravilo ostaje dok je polju odabran isti ključ; drugi ključ ili „Ne uvozi” ga uklanjaju.', 'connect-by-code' ),
			'status'   => Stock::no_status(),
		) + array_map( static fn( $t ) => $t['required'], array_intersect_key( Profile::targets(), array_flip( self::required() ) ) );
	}

	/**
	 * The component's tables for these sources (partials/field-map-sources.php).
	 *
	 * @param array[] $views    Field_Map::view() of each source.
	 * @param array[] $examples The example products (Probe::examples()): one shown in every table.
	 */
	public static function html( array $views, array $examples = array(), string $sources = '' ): string {
		$cbc_map         = $views;
		$cbc_examples    = $examples;
		$cbc_map_sources = $sources;

		ob_start();
		include CBC_PATH . 'templates/partials/field-map-sources.php';

		return (string) ob_get_clean();
	}

	/**
	 * The link component's data for a source (partials/source-link.php): in Napredne postavke of the
	 * mapping and in the categories' settings (category_html()).
	 *
	 * @param array   $view  view() of the source.
	 * @param array[] $views view() of every source.
	 * @return array $cbc_link.
	 */
	public static function link_view( array $view, array $views ): array {
		$keys = static fn( array $of ) => array_map( static fn( $k ) => array( 'name' => $k['name'], 'path' => $k['label'] ), array_filter( $of, static fn( $k ) => ! $k['unit'] && ! $k['pairs'] ) );
		$link = array(
			'own'     => $keys( $view['keys'] ),
			'key'     => $view['join'],
			'attr'    => 'data-fieldmap-join-select',
			'parents' => array(),
			'id'      => $view['id'],
			'source'  => $view['link']['source'],
			'to'      => $view['link']['to'],
			'tree'    => $view['tree'],
			'path'    => $view['path'],
			'pairs'   => $view['pairs'],
		);

		foreach ( $views as $other ) {
			if ( $other['id'] !== $view['id'] ) {
				$link['parents'][ $other['id'] ] = array(
					'label' => $other['label'],
					'keys'  => $keys( $other['keys'] ),
				);
			}
		}

		// The linked keys as saved stay in the menus when the sample lacks them (an unchanged link is the same JSON).
		if ( isset( $link['parents'][ $link['source'] ] ) ) {
			$have = array_column( $link['parents'][ $link['source'] ]['keys'], 'path' );

			foreach ( array_diff( array_filter( (array) $link['to'], 'is_string' ), $have ) as $path ) {
				$link['parents'][ $link['source'] ]['keys'][] = array( 'name' => self::bare( $path ), 'path' => $path );
			}
		}

		return $link;
	}

	/**
	 * The categories' settings (partials/category-settings.php): one modal for the wizard's step
	 * Kategorije and the tab Kategorije i marže, from the same views and scans as the mapping.
	 *
	 * @param array[] $views   view() of each source.
	 * @param array[] $sources Sources as in the profile JSON.
	 * @param array[] $scans   The sample's scans by source id (none: only the saved keys).
	 * @param bool    $sample  The sample can be read (the hierarchy's preview).
	 */
	public static function category_html( array $views, array $sources, array $scans, bool $sample ): string {
		$cbc_catset = array(
			'cats'   => array_map( static fn( $s ) => array( 'id' => $s['id'], 'name' => Progress::label( $s ) ) + self::category( $s, $scans[ $s['id'] ] ?? array() ), $sources ),
			'links'  => array_map( static fn( $v ) => self::link_view( $v, $views ), array_filter( $views, static fn( $v ) => ! $v['main'] && '' === $v['auto'] ) ),
			'sample' => $sample,
		);

		ob_start();
		include CBC_PATH . 'templates/partials/category-settings.php';

		return (string) ob_get_clean();
	}

	/**
	 * The keys its saved tree uses (record id, parent id, name): keys of the source like the paths its
	 * specs use, so a saved link and tree read back the same without a sample.
	 *
	 * @param array $source Source as in the profile JSON.
	 * @return string[]
	 */
	private static function tree_keys( array $source ): array {
		$tree = (array) ( $source['tree'] ?? array() );

		return array_values( array_filter( array( $tree['id'] ?? null, $tree['parent'] ?? null, $tree['name'] ?? null ), static fn( $p ) => is_string( $p ) && '' !== $p ) );
	}

	/**
	 * The keys of a source: the detected fields, then the paths its specs (and its saved tree) use that
	 * the sample lacks.
	 *
	 * @param array    $fields The source's specs.
	 * @param array    $found  Detected fields.
	 * @param string[] $saved  Further keys of its saved configuration (tree_keys()).
	 * @return array[] path, label, name (shown), examples, kind, unit (index of its unit), of (index of the element it is the unit of).
	 */
	private static function keys( array $fields, array $found, array $saved = array() ): array {
		$keys = array_map( static fn( $f ) => array( 'path' => $f['path'], 'label' => self::label( $f['path'] ), 'examples' => (array) $f['examples'], 'kind' => (string) ( $f['kind'] ?? '' ) ), array_values( $found ) );

		// Pairs the sample lacks (properties, or a text they become) stay pairs, as detected ones are.
		$pairs = array();

		foreach ( $fields as $field => $spec ) {
			$items = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
			$pairs = array_merge( $pairs, array_map( static fn( $s ) => 'attributes' === $field ? array_diff_key( $s, array_flip( self::PARTS['specs'] ) ) : $s, array_filter( $items, static fn( $s ) => is_array( $s ) && isset( $s['name'] ) ) ) );

			// The keys its saved record rules use (filter, group, sort) are keys of the source too.
			foreach ( $items as $item ) {
				if ( is_array( $item ) && is_array( $item['records'] ?? null ) ) {
					$saved = array_merge( $saved, array_column( (array) ( $item['records']['filter']['when'] ?? array() ), 'key' ), \ConnectByCode\Import\Record_Rules::keys( $item['records'] ) );
				}
			}
		}

		$saved = array_values( array_unique( array_filter( $saved, static fn( $p ) => is_string( $p ) && '' !== $p ) ) );

		// A tree's full path (Profile::PATH) is no key of the feed: the link component offers it.
		foreach ( array_merge( $pairs, array_diff( self::paths( $fields ), array( Profile::PATH ) ), $saved ) as $path ) {
			if ( null === self::find( $path, $keys ) ) {
				$keys[] = array( 'path' => $path, 'label' => self::label( $path ), 'examples' => array(), 'kind' => '' );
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

	/**
	 * How a source's link reads (Mapiranje, Povezivanje): "own key = key of the linked source", the
	 * full path of a tree as "Puna putanja" and a composite key as its keys in order (A › B › C).
	 */
	public static function link_text( array $source ): string {
		$show = static fn( $key ): string => Profile::PATH === $key ? __( 'Puna putanja', 'connect-by-code' ) : self::bare( self::label( $key ) );

		return $show( $source['fields']['sku'] ?? '' ) . ' = ' . implode( ' › ', array_map( $show, (array) ( $source['link']['to'] ?? '' ) ) );
	}

	/** A path as shown: without the "@" of an attribute (@sp → sp, width/@uom → width/uom). */
	private static function bare( string $path ): string {
		return (string) preg_replace( '#(^|/)@#', '$1', $path );
	}

	/** @return string|null The path of a key's unit. */
	private static function unit( array $key, array $keys ): ?string {
		return null === $key['unit'] ? null : $keys[ $key['unit'] ]['path'];
	}

	/** Label of a normalized field; a target the shop no longer has shows its id. */
	private static function name( string $target ): string {
		return Profile::targets( true )[ $target ]['label'] ?? $target;
	}

	/**
	 * The source's mapped fields as choices on keys: per target its picks [key, choice] sorted, or
	 * null when the spec is more than keys (or the field is no longer a choice).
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
				$picks          = empty( Profile::targets( true )[ $target ]['choices'] ) ? null : self::picks( $target, $specs, $keys );
				$out[ $target ] = null === $picks ? null : self::sort( $picks );
			}
		}

		return $out;
	}

	/**
	 * @param array $specs The target's specs (stock: stock and in_stock).
	 * @return array|null Picks, or null when a spec is more than keys.
	 */
	private static function picks( string $target, array $specs, array $keys ): ?array {
		$found  = Profile::targets( true )[ $target ];
		$choice = (string) array_key_first( $found['choices'] );

		// "Količina": one key, read by its mode and rules (Stock); an older form is more than a key.
		if ( 'stock' === $target ) {
			$spec = 1 === count( $specs ) && isset( $specs['stock'] ) ? Stock::spec( $specs['stock'] ) : null;

			return null === $spec ? null : self::valid( array( array( self::find( $spec['path'], $keys ), $choice ) ) );
		}

		$spec  = reset( $specs );
		$items = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );

		if ( 'attributes' === $target ) {
			$picks = array();

			foreach ( $items as $item ) {
				if ( is_array( $item ) && isset( $item['name'] ) ) {
					// Where its properties go (specs) is the row's setting, not part of the key.
					$i       = array_search( array_diff_key( $item, array_flip( self::PARTS['specs'] ) ), array_column( $keys, 'path' ), true );
					$picks[] = array( false === $i ? null : $i, $choice );
				} elseif ( is_array( $item ) && isset( $item['path'], $item['label'] ) && ! array_diff_key( $item, array( 'path' => 1, 'label' => 1, 'unit' => 1, 'to' => 1, 'skip' => 1, 'global' => 1 ) ) ) {
					$i       = self::find( $item['path'], $keys );
					$named   = null !== $i && in_array( $item['label'], array( $keys[ $i ]['name'], $keys[ $i ]['label'] ), true );
					$unit    = ! isset( $item['unit'] ) || ( null !== $i && self::unit( $keys[ $i ], $keys ) === $item['unit'] );
					$picks[] = array( $named && $unit ? $i : null, $choice );
				} else {
					$picks[] = array( null );
				}
			}

			return self::valid( $picks );
		}

		// One key, besides the lists (a key each).
		if ( ! $found['gather'] && count( $items ) > 1 ) {
			return null;
		}

		return self::valid( array_map( static fn( $item ) => array( self::key_of( $target, $item, $keys ), $choice ), $items ) );
	}

	/**
	 * The key a spec reads with nothing more than the normalization: a path; a size with the unit
	 * beside its key; the brand to WooCommerce's brands; an identifier with its suffix (an identity
	 * rule: MICROLINE's #kit, so a kit is never taken for the article of the same key).
	 *
	 * @param mixed $spec One spec.
	 */
	private static function key_of( string $target, $spec, array $keys ): ?int {
		if ( is_string( $spec ) ) {
			return self::find( $spec, $keys );
		}

		if ( ! is_array( $spec ) || ! is_string( $spec['path'] ?? null ) ) {
			return null;
		}

		// A pairs key taken whole into a text (takes_pairs()): the key is the spec itself.
		if ( isset( $spec['name'] ) ) {
			$i = array_search( $spec, array_column( $keys, 'path' ), true );

			return false === $i ? null : (int) $i;
		}

		$i    = self::find( $spec['path'], $keys );
		// The mapping's rules, a value's text put in its place (replace) and the value's processing its field takes
		// (SHAPES: the dialog shows it) stay with the key: the table shows the key.
		$own  = array_fill_keys( array_merge( array( 'path', 'records', 'replace', 'prefer', 'fallback' ), self::spec_keys( $target ) ), 1 );
		$rest = array_diff_key( $spec, $own );

		if ( null === $i || ! $rest ) {
			return $i;
		}

		$plain = match ( true ) {
			'sku' === $target                          => array( 'suffix' ) === array_keys( $rest ),
			// WooCommerce's brands alone, while the shop has no other brand taxonomy (the dialog then has none).
			'brand' === $target                        => array( 'taxonomies' ) === array_keys( $rest ) && taxonomy_exists( 'product_brand' ) && array( 'product_brand' ) === $rest['taxonomies'],
			default                                    => false,
		};

		return $plain ? $i : null;
	}

	/**
	 * Picks from what was posted for one source: the keys' rows, then the rows added under the
	 * table (more: each names its key by index, i), then the identifier (join).
	 *
	 * @param array $posted keys (index → key, as, rules), more, join.
	 * @param array $rules  Gets the rules a row sent, by target (none: the row has none).
	 * @param array $values Gets the value's processing a row sent, by target and key index (none: not sent).
	 * @param array $chains Gets the values in a field's place a row sent (Postavke mapiranja), by target (none: not sent).
	 * @return array<string, array|string> Per target its picks sorted, or "keep".
	 * @throws \InvalidArgumentException When the keys changed, a choice is locked or a field is on two keys.
	 */
	private static function chosen( array $posted, array $keys, bool $main, array &$rules = array(), array &$values = array(), array &$chains = array() ): array {
		$out  = array();
		$used = array();
		$rows = array();

		foreach ( (array) ( $posted['keys'] ?? array() ) as $i => $choice ) {
			$rows[] = array( $i, (array) $choice );
		}

		foreach ( (array) ( $posted['more'] ?? array() ) as $choice ) {
			$rows[] = array( (int) ( $choice['i'] ?? -1 ), (array) $choice );
		}

		foreach ( $rows as [ $i, $choice ] ) {
			$as = (string) ( $choice['as'] ?? '' );

			// The form names each key, so a list of keys that changed since it was drawn is not misread.
			if ( ! isset( $keys[ $i ] ) || $keys[ $i ]['label'] !== (string) ( $choice['key'] ?? '' ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Ključevi izvora promijenili su se u međuvremenu. Učitaj mapiranje ponovno.', 'connect-by-code' ) );
			}

			if ( '' === $as ) {
				continue;
			}

			// A saved field the shop or the licence does not take now stays as it is.
			$target = str_starts_with( $as, 'keep:' ) ? substr( $as, 5 ) : null;

			if ( null !== $target ) {
				$out[ $target ] = 'keep';
				continue;
			}

			// One the licence does not include is refused, whatever the form sent.
			if ( isset( self::locked()[ $as ] ) ) {
				throw new \InvalidArgumentException( sprintf( self::parts()['locked'], self::name( $as ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$target = self::choices()[ $as ]['field'] ?? null;

			// A pairs key only where it is taken whole (takes_pairs()); the sku only in the main source.
			if ( null === $target || ( is_array( $keys[ $i ]['path'] ) && ! self::takes_pairs( $as ) ) || ( 'sku' === $as && ! $main ) ) {
				continue;
			}

			// One key per choice, besides the gallery, tags and attributes (multi), and one key into one choice
			// once (a list too: never written twice); refused, never dropped.
			$once = self::choices()[ $as ]['multi'] ? $as . '#' . $i : $as;

			if ( isset( $used[ $once ] ) ) {
				throw new \InvalidArgumentException( $once === $as ? sprintf( self::parts()['twice'], self::name( $target ), $used[ $once ], $choice['key'] ) : sprintf( self::parts()['again'], self::name( $target ), $choice['key'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$used[ $once ] = (string) $choice['key'];

			if ( 'keep' !== ( $out[ $target ] ?? null ) ) {
				$out[ $target ][] = array( (int) $i, $as );

				if ( ! empty( $choice['rules'] ) && is_array( $choice['rules'] ) ) {
					$rules[ $target ] = $choice['rules'];
				}

				if ( isset( $choice['value'] ) && is_array( $choice['value'] ) ) {
					$values[ $target ][ (int) $i ] = $choice['value'];
				}

				if ( isset( $choice['chain'] ) && is_array( $choice['chain'] ) ) {
					$chains[ $target ] = $choice['chain'];
				}
			}
		}

		if ( ! $main ) {
			$join = $posted['join'] ?? null;

			unset( $out['sku'] );

			if ( is_numeric( $join ) && is_string( $keys[ (int) $join ]['path'] ?? null ) ) {
				$out['sku'] = array( array( (int) $join, 'sku' ) );
			}
		}

		return array_map( static fn( $p ) => is_array( $p ) ? self::sort( $p ) : $p, $out );
	}

	/**
	 * The specs of a target from its picks: a path, or a size with the unit beside its key.
	 *
	 * @return array<string, mixed>
	 */
	private static function build( string $target, array $picks, array $keys ): array {
		$spec = static function ( array $pick ) use ( $target, $keys ) {
			$path = $keys[ $pick[0] ]['path'];
			$unit = in_array( $target, self::SIZES, true ) ? self::unit( $keys[ $pick[0] ], $keys ) : null;

			return null === $unit ? $path : array( 'path' => $path, 'unit' => $unit );
		};
		$one  = static fn( array $list ) => 1 === count( $list ) ? $list[0] : $list;

		if ( 'stock' === $target ) {
			return array( 'stock' => $keys[ $picks[0][0] ]['path'] );
		}

		if ( 'attributes' === $target ) {
			return array( $target => $one( array_map( static fn( $p ) => is_array( $keys[ $p[0] ]['path'] ) ? $keys[ $p[0] ]['path'] : array_filter( array( 'path' => $keys[ $p[0] ]['path'], 'label' => $keys[ $p[0] ]['name'], 'unit' => self::unit( $keys[ $p[0] ], $keys ) ) ), $picks ) ) );
		}

		return array( $target => Profile::targets( true )[ $target ]['gather'] ? $one( array_map( $spec, $picks ) ) : $spec( $picks[0] ) );
	}

	/**
	 * The categories of a source: as posted from the step Kategorije i marže (levels: the keys' paths
	 * in order, the separator of a level), or as they are. The same levels keep their JSON.
	 *
	 * @param mixed $posted levels and split, or null.
	 * @return array category_path, or nothing.
	 * @throws \InvalidArgumentException When a level is not a key of the source.
	 */
	private static function categories( array $old, $posted, array $keys ): array {
		$kept = self::specs( $old, 'category_path' );

		if ( ! is_array( $posted ) || ! isset( $posted['levels'] ) ) {
			return $kept;
		}

		$split = mb_substr( (string) preg_replace( '/[\x00-\x1F<>]/', '', (string) ( $posted['split'] ?? '' ) ), 0, 10 );
		$items = array();

		foreach ( array_values( array_unique( array_map( 'strval', (array) $posted['levels'] ) ) ) as $label ) {
			$i = self::find( $label, $keys );

			if ( '' === $label || null === $i || ! is_string( $keys[ $i ]['path'] ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Kategorije: odaberi ključeve ovog izvora.', 'connect-by-code' ) );
			}

			$items[] = '' === $split ? $keys[ $i ]['path'] : array( 'path' => $keys[ $i ]['path'], 'split' => $split );
		}

		if ( ! $items ) {
			return array();
		}

		$built = array( 'category_path' => 1 === count( $items ) ? $items[0] : $items );

		return self::canon( $built ) === self::canon( $kept ) ? $kept : $built;
	}

	/**
	 * "Količina" on one key as the form sent it: a quantity without rules is the key alone (the
	 * templates' JSON), anything else {path, mode, rules}.
	 *
	 * @param array $posted mode, rules.
	 * @return array stock.
	 * @throws \InvalidArgumentException When a rule is not valid, or a status has none.
	 */
	private static function stock( string $path, array $posted ): array {
		$mode  = 'status' === ( $posted['mode'] ?? '' ) ? 'status' : 'quantity';
		$rules = Stock::check( (array) ( $posted['rules'] ?? array() ) )['rules'];

		if ( 'status' === $mode && ! $rules ) {
			throw new \InvalidArgumentException( __( 'Zaliha: za „Samo status zalihe” dodaj pravilo za svaku vrijednost dobavljača. Bez pravila nijedan proizvod nije dostupan za kupnju.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return array( 'stock' => 'quantity' === $mode && ! $rules ? $path : array( 'path' => $path, 'mode' => $mode, 'rules' => $rules ) );
	}

	/**
	 * The values in a field's place, for the dialog: in order, the row's own key as { self: true }
	 * between those before it (prefer) and after it (fallback); each { source, path, value, records }:
	 * its processing as the dialog shows it (value_of(), with its source's base of relative URLs)
	 * and its rules, so the dialog edits each key as it edits a row's own.
	 *
	 * @param mixed                 $spec  The field's spec.
	 * @param string                $own   The row's source (a candidate without a source is its).
	 * @param array<string, string> $bases Base of relative URLs by source id.
	 */
	private static function chain_of( string $target, $spec, string $own, array $bases ): array {
		if ( ! is_array( $spec ) || array_is_list( $spec ) || ! array_intersect_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) ) {
			return array();
		}

		$named = static fn( array $list ) => array_map(
			static function ( $c ) use ( $target, $own, $bases ) {
				$from = (string) ( $c['source'] ?? $own );

				return array(
					'source'  => $from,
					'path'    => (string) ( $c['path'] ?? '' ),
					'value'   => (object) self::value_of( $target, array_diff_key( (array) $c, array( 'source' => 1, 'records' => 1 ) ), $c['path'] ?? '', $bases[ $from ] ?? '' ),
					'records' => (object) ( $c['records'] ?? array() ),
				);
			},
			array_values( $list )
		);

		return array_merge( $named( (array) ( $spec['prefer'] ?? array() ) ), array( array( 'self' => true ) ), $named( (array) ( $spec['fallback'] ?? array() ) ) );
	}

	/**
	 * A spec with the values in its place as the dialog sent them (chain_of()): each a key of a source
	 * of the profile (a source that is analysed: one of its keys); a candidate the spec had keeps its
	 * processing and rules. None: the plain mapping.
	 *
	 * @param mixed   $spec  The field's spec.
	 * @param array[] $by    The profile's sources by id.
	 * @param array[] $found Detected fields by source id.
	 * @return mixed The spec.
	 * @throws \InvalidArgumentException When the field takes no values in its place, or a candidate is not a key of its source.
	 */
	private static function with_chain( string $target, $spec, array $chain, array $by, array $found, string $source, string $own ) {
		$fail = static function ( string $why ) use ( $target, $source ): void {
			/* translators: 1: a field of the shop, 2: source name, 3: what is wrong */
			throw new \InvalidArgumentException( sprintf( __( 'Zamjenske vrijednosti za „%1$s” (izvor %2$s): %3$s.', 'connect-by-code' ), self::name( $target ), $source, $why ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		};
		$item = is_string( $spec ) ? array( 'path' => $spec ) : $spec;
		$had  = array();

		if ( ! is_array( $item ) || array_is_list( $item ) || ! is_string( $item['path'] ?? null ) ) {
			return $spec;
		}

		foreach ( array_merge( (array) ( $item['prefer'] ?? array() ), (array) ( $item['fallback'] ?? array() ) ) as $old ) {
			$old = array( 'source' => (string) ( $old['source'] ?? $own ) ) + (array) $old;
			$had[ $old['source'] . "\n" . ( $old['path'] ?? '' ) ] = $old;
		}

		unset( $item['prefer'], $item['fallback'] );

		$side = 'prefer';
		$seen = array();

		if ( array_filter( $chain, static fn( $c ) => empty( $c['self'] ) ) && ( in_array( $target, Profile::FIXED, true ) || 'attributes' === $target ) ) {
			$fail( __( 'ovo polje nema zamjenskih vrijednosti', 'connect-by-code' ) );
		}

		foreach ( $chain as $candidate ) {
			$candidate = (array) $candidate;

			if ( ! empty( $candidate['self'] ) ) {
				$side = 'fallback';
				continue;
			}

			$from = sanitize_key( (string) ( $candidate['source'] ?? '' ) );
			$path = $candidate['path'] ?? null;
			$id   = $from . "\n" . ( is_string( $path ) ? $path : '' );

			if ( ! is_string( $path ) || '' === $path || ( ! isset( $had[ $id ] ) && ( ! isset( $by[ $from ] ) || null === self::find( $path, self::keys( (array) $by[ $from ]['fields'], $found[ $from ] ?? array() ) ) ) ) ) {
				$fail( __( 'odaberi ključ analiziranog izvora', 'connect-by-code' ) );
			}

			if ( isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ]     = true;
			$item[ $side ][] = isset( $by[ $from ] ) ? self::candidate( $target, $had[ $id ] ?? array( 'source' => $from, 'path' => $path ), $candidate, (array) $by[ $from ], $found[ $from ] ?? array() ) : $had[ $id ];
			// A key of the row's own source is written without it, as a template has it.
			$item[ $side ][ array_key_last( $item[ $side ] ) ] = $own === $from ? array_diff_key( end( $item[ $side ] ), array( 'source' => 1 ) ) : end( $item[ $side ] );
		}

		return array( 'path' ) === array_keys( $item ) ? $item['path'] : $item;
	}

	/**
	 * One candidate of a chain with the processing and rules the dialog sent for it (with_value(),
	 * with_rules(), checked against its own source's keys); what it did not send it keeps.
	 *
	 * @param array $spec   The candidate as the profile has it ({ source, path, … }).
	 * @param array $posted The dialog's: value (processing), records (rules).
	 * @param array $source The candidate's source.
	 * @throws \InvalidArgumentException When its processing or rules are not valid.
	 */
	private static function candidate( string $target, array $spec, array $posted, array $source, array $found ): array {
		$keys = self::keys( (array) $source['fields'], $found );
		$from = $spec['source'];
		$item = array_diff_key( $spec, array( 'source' => 1 ) );

		if ( isset( $posted['value'] ) && is_array( $posted['value'] ) ) {
			$item = self::with_value( $target, $item, array( (int) self::find( $item['path'], $keys ) => $posted['value'] ), $keys, (string) ( $source['url_base'] ?? '' ) );
		}

		if ( array_key_exists( 'records', $posted ) ) {
			$item = self::with_rules( $target, $item, (array) $posted['records'], $keys, Progress::label( $source ) );
		}

		return array( 'source' => $from ) + ( is_array( $item ) ? $item : array( 'path' => $item ) );
	}

	/**
	 * A mapping's spec with the rules its row sent (Record_Rules::check() against the source's keys):
	 * none leaves the spec as it was without rules (a key alone is its path again, so a mapping
	 * without rules is the JSON it always was). Rules go only with a field that takes them, filled
	 * from one key of this source.
	 *
	 * @param mixed $spec  The built or kept spec.
	 * @param mixed $rules As posted.
	 * @return mixed The spec.
	 * @throws \InvalidArgumentException When the rules are not valid for this field and source.
	 */
	private static function with_rules( string $target, $spec, $rules, array $keys, string $source ) {
		$found = Profile::targets( true )[ $target ] ?? array();
		$fail  = static function ( string $why ) use ( $target, $source ): void {
			/* translators: 1: a field of the shop, 2: source name, 3: what is wrong */
			throw new \InvalidArgumentException( sprintf( __( 'Pravila obrade za „%1$s” (izvor %2$s): %3$s.', 'connect-by-code' ), self::name( $target ), $source, $why ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		};

		if ( is_array( $spec ) && ! array_is_list( $spec ) ) {
			unset( $spec['records'] );
			$spec = array( 'path' ) === array_keys( $spec ) ? $spec['path'] : $spec;
		}

		if ( empty( $rules ) ) {
			return $spec;
		}

		if ( in_array( $target, Record_Rules::NOT, true ) || ! $found ) {
			$fail( __( 'ovo polje nema pravila obrade', 'connect-by-code' ) );
		}

		if ( ! is_string( $spec ) && ! is_string( $spec['path'] ?? null ) ) {
			$fail( __( 'pravila vrijede za polje koje se iz ovog izvora puni iz jednog ključa', 'connect-by-code' ) );
		}

		try {
			$checked = Record_Rules::check( $rules, array_values( array_filter( array_column( $keys, 'path' ), 'is_string' ) ), Record_Rules::multi( $found ) );
		} catch ( \InvalidArgumentException $e ) {
			$fail( $e->getMessage() );
		}

		return $checked ? array_merge( is_string( $spec ) ? array( 'path' => $spec ) : $spec, array( 'records' => $checked ) ) : $spec;
	}

	/**
	 * The parts of SHAPES each choice's field takes, for the dialog: choice => parts. A choice without
	 * one is left out.
	 *
	 * @return array<string, string[]>
	 */
	public static function shapes(): array {
		$out = array();

		foreach ( self::choices() as $id => $choice ) {
			if ( self::shape( $choice['field'] ) ) {
				$out[ $id ] = self::shape( $choice['field'] );
			}
		}

		return $out;
	}

	/** @return string[] The parts of SHAPES a field takes (categories, attributes and stock have their own settings). */
	private static function shape( string $target ): array {
		// The supplier's properties: where they go, those left out and those of a global attribute.
		if ( 'attributes' === $target ) {
			return array( 'specs' );
		}

		$parts = in_array( $target, array( 'category_path', 'category_label', 'attributes', 'stock', 'in_stock' ), true ) ? array() : self::SHAPES[ Profile::targets( true )[ $target ]['type'] ?? '' ] ?? array();

		// The brand: the taxonomies it goes to (Product_Writer::shop()), when the shop has more than one.
		return 'brand' === $target && count( self::brand_taxonomies() ) > 1 ? array_merge( array( 'taxonomies' ), $parts ) : $parts;
	}

	/**
	 * The taxonomies a brand may go to: WooCommerce's brands and the product taxonomies other plugins
	 * register (Targets, as the licence allows them), name => label.
	 *
	 * @return array<string, string>
	 */
	public static function brand_taxonomies(): array {
		$out = taxonomy_exists( 'product_brand' ) ? array( 'product_brand' => (string) get_taxonomy( 'product_brand' )->labels->name ) : array();

		foreach ( Profile::targets( true ) as $id => $target ) {
			if ( str_starts_with( (string) $id, 'tax:' ) && Targets::allowed( $target ) ) {
				$taxonomy         = (string) $target['write']['taxonomy'];
				$out[ $taxonomy ] = (string) ( get_taxonomy( $taxonomy )->labels->name ?? $taxonomy );
			}
		}

		return $out;
	}

	/** @return string[] The spec keys of the parts a field takes. */
	private static function spec_keys( string $target ): array {
		return array_merge( array(), ...array_map( static fn( $part ) => self::PARTS[ $part ], self::shape( $target ) ) );
	}

	/** A literal base address of relative URLs: http(s), without spaces. */
	private static function base( $prefix ): bool {
		return is_string( $prefix ) && (bool) preg_match( '#^https?://[^\s{}]+$#i', $prefix );
	}

	/**
	 * The value's processing of one key's spec, as the dialog shows it: spaces, replace (pairs),
	 * before, after, decimal, unit (of values without one), unit_key (the key of the unit beside the
	 * value; always given for a size: "" is none), base_mode (full, manual, key) and base: the key's
	 * own base, else the source's url_base (MICROLINE: a key above the records). Only what the
	 * field takes.
	 *
	 * @param mixed $spec The field's spec (a list: the item of that key).
	 */
	public static function value_of( string $target, $spec, $path, string $url_base = '' ): array {
		$items = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
		$item  = current( array_filter( $items, static fn( $s ) => ( is_array( $s ) ? ( $s['path'] ?? null ) : $s ) === self::label( $path ) ) );
		$parts = self::shape( $target );

		if ( false === $item || ! $parts ) {
			return array();
		}

		$item = is_array( $item ) ? $item : array( 'path' => $item );
		$base = array_key_exists( 'prefix', $item ) ? (string) $item['prefix'] : $url_base;
		$out  = array_filter(
			array(
				'spaces'    => in_array( 'spaces', $parts, true ) && 'remove' === ( $item['spaces'] ?? '' ),
				'replace'   => in_array( 'replace', $parts, true ) && isset( $item['replace'] ) ? array_map( null, array_map( 'strval', array_keys( (array) $item['replace'] ) ), array_values( (array) $item['replace'] ) ) : array(),
				'before'    => in_array( 'affix', $parts, true ) ? (string) ( $item['before'] ?? '' ) : '',
				'after'     => in_array( 'affix', $parts, true ) ? (string) ( $item['after'] ?? '' ) : '',
				'decimal'   => in_array( 'decimal', $parts, true ) ? (string) ( $item['decimal'] ?? '' ) : '',
				'unit'      => in_array( 'unit', $parts, true ) ? strtolower( (string) ( $item['source_unit'] ?? '' ) ) : '',
				'base_mode' => in_array( 'base', $parts, true ) && '' !== $base ? ( self::base( $base ) ? 'manual' : 'key' ) : '',
				'base'      => in_array( 'base', $parts, true ) ? $base : '',
				'tax'       => in_array( 'tax', $parts, true ) && isset( $item['vat_included'] ) ? ( $item['vat_included'] ? 'gross' : 'net' ) : '',
				'vat_rate'  => in_array( 'tax', $parts, true ) && isset( $item['vat_rate'] ) ? (string) $item['vat_rate'] : '',
				'split'     => in_array( 'split', $parts, true ) ? (string) ( $item['split'] ?? '' ) : '',
				// Without its own: WooCommerce's brands (as Product_Writer).
				'taxonomies' => in_array( 'taxonomies', $parts, true ) && isset( $item['taxonomies'] ) ? array_values( (array) $item['taxonomies'] ) : array(),
				// Properties: to (attributes, the default, is not kept), skip, global as [name, attr:ID] pairs.
				'to'         => in_array( 'specs', $parts, true ) && 'attributes' !== ( $item['to'] ?? 'attributes' ) ? (string) $item['to'] : '',
				'skip'       => in_array( 'specs', $parts, true ) ? array_values( (array) ( $item['skip'] ?? array() ) ) : array(),
				'global'     => in_array( 'specs', $parts, true ) && isset( $item['global'] ) ? array_map( null, array_map( 'strval', array_keys( (array) $item['global'] ) ), array_values( (array) $item['global'] ) ) : array(),
			)
		);

		return in_array( 'unit', $parts, true ) ? $out + array( 'unit_key' => is_string( $item['unit'] ?? null ) ? $item['unit'] : '' ) : $out;
	}

	/**
	 * A spec with the value's processing its rows sent: only the parts its field takes, each checked;
	 * a part left empty is taken off, a spec of nothing but its path is the path again. In a list each
	 * key's item gets its row's; a key a row did not send keeps its own, and a size's unit key stays
	 * as it is when the row does not send one (unit_key).
	 *
	 * @param mixed  $spec     The field's spec.
	 * @param array  $by_key   The processing sent, by key index.
	 * @param string $url_base The source's base of relative URLs: a key's base the same as it is not kept.
	 * @return mixed The spec.
	 * @throws \InvalidArgumentException When a part is not valid.
	 */
	private static function with_value( string $target, $spec, array $by_key, array $keys, string $url_base = '' ) {
		$parts = self::shape( $target );

		if ( ! $parts ) {
			return $spec;
		}

		$one = static function ( $item ) use ( $target, $parts, $by_key, $keys, $url_base ) {
			$path  = is_array( $item ) ? ( $item['path'] ?? null ) : $item;
			$value = is_string( $path ) ? ( $by_key[ self::find( $path, $keys ) ?? -1 ] ?? null ) : null;

			if ( ! is_array( $value ) ) {
				return $item;
			}

			$strip = array_diff( self::spec_keys( $target ), array_key_exists( 'unit_key', $value ) ? array() : array( 'unit' ) );
			$item  = array_diff_key( is_array( $item ) ? $item : array( 'path' => $item ), array_flip( $strip ) );

			foreach ( self::value( $target, $parts, $value, $keys, $url_base ) as $key => $set ) {
				$item[ $key ] = $set;
			}

			return array( 'path' ) === array_keys( $item ) ? $item['path'] : $item;
		};

		return is_array( $spec ) && array_is_list( $spec ) ? array_map( $one, $spec ) : $one( $spec );
	}

	/**
	 * The spec keys of a row's processing (Normalizer), checked: what is not set is left out.
	 *
	 * @param string[] $parts The parts the field takes.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When a part is not valid.
	 */
	private static function value( string $target, array $parts, array $value, array $keys, string $url_base ): array {
		$out  = array();
		$fail = static function ( string $why ) use ( $target ): void {
			/* translators: 1: a field of the shop, 2: what is wrong */
			throw new \InvalidArgumentException( sprintf( __( 'Obrada vrijednosti za „%1$s”: %2$s', 'connect-by-code' ), self::name( $target ), $why ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		};
		// Text as typed, its spaces too (" cm"); no markup, no line breaks.
		$text  = static fn( $v ) => mb_substr( str_replace( array( '<', '>', "\r", "\n", "\t" ), '', wp_check_invalid_utf8( is_scalar( $v ) ? (string) $v : '' ) ), 0, 200 );
		$paths = array_values( array_filter( array_column( $keys, 'path' ), 'is_string' ) );

		if ( in_array( 'spaces', $parts, true ) && ! empty( $value['spaces'] ) ) {
			$out['spaces'] = 'remove';
		}

		if ( in_array( 'replace', $parts, true ) ) {
			$pairs = array();

			foreach ( array_slice( (array) ( $value['replace'] ?? array() ), 0, 20 ) as $pair ) {
				$from = $text( $pair[0] ?? '' );

				if ( '' !== $from ) {
					$pairs[ $from ] = $text( $pair[1] ?? '' );
				}
			}

			if ( $pairs ) {
				$out['replace'] = $pairs;
			}
		}

		if ( in_array( 'affix', $parts, true ) ) {
			$out += array_filter( array( 'before' => $text( $value['before'] ?? '' ), 'after' => $text( $value['after'] ?? '' ) ), 'strlen' );
		}

		$decimal = (string) ( $value['decimal'] ?? 'auto' );

		if ( in_array( 'decimal', $parts, true ) && 'auto' !== $decimal && '' !== $decimal ) {
			if ( ! in_array( $decimal, Profile::DECIMALS, true ) ) {
				$fail( __( 'decimalni separator nije poznat.', 'connect-by-code' ) );
			}

			$out['decimal'] = $decimal;
		}

		if ( in_array( 'unit', $parts, true ) ) {
			$unit = strtolower( (string) ( $value['unit'] ?? '' ) );
			$key  = (string) ( $value['unit_key'] ?? '' );

			if ( '' !== $unit ) {
				if ( 'value' !== $unit && ! isset( Normalizer::UNITS[ Profile::targets( true )[ $target ]['type'] ][ $unit ] ) ) {
					$fail( __( 'mjerna jedinica nije poznata.', 'connect-by-code' ) );
				}

				$out['source_unit'] = $unit;
			}

			if ( '' !== $key ) {
				if ( ! in_array( $key, $paths, true ) ) {
					$fail( __( 'ključ mjerne jedinice nije ključ ovog izvora.', 'connect-by-code' ) );
				}

				$out['unit'] = $key;
			}
		}

		// VAT of a price: said (with or without), or not (a cost is then without, a recommended price not stored).
		if ( in_array( 'tax', $parts, true ) ) {
			$tax  = (string) ( $value['tax'] ?? '' );
			$rate = str_replace( ',', '.', trim( (string) ( $value['vat_rate'] ?? '' ) ) );

			if ( ! in_array( $tax, array( '', 'net', 'gross' ), true ) ) {
				$fail( __( 'odaberi uključuje li cijena PDV.', 'connect-by-code' ) );
			}

			if ( '' !== $tax ) {
				$out['vat_included'] = 'gross' === $tax;
			}

			// The supplier's rate is never assumed (nor the shop's taken for it).
			if ( 'gross' === $tax && '' === $rate ) {
				$fail( __( 'upiši stopu PDV-a uključenog u cijenu izvora (postotak ili ključ izvora sa stopom).', 'connect-by-code' ) );
			}

			if ( 'gross' === $tax ) {
				if ( is_numeric( $rate ) ? (float) $rate < 0 || (float) $rate >= 100 : ! in_array( $rate, $paths, true ) ) {
					$fail( __( 'stopa PDV-a mora biti postotak (npr. 25) ili ključ izvora sa stopom.', 'connect-by-code' ) );
				}

				$out['vat_rate'] = is_numeric( $rate ) ? (float) $rate : $rate;
			}
		}

		if ( in_array( 'split', $parts, true ) ) {
			$split = mb_substr( (string) preg_replace( '/[\x00-\x1F<>]/', '', (string) ( $value['split'] ?? '' ) ), 0, 10 );

			if ( '' !== $split ) {
				$out['split'] = $split;
			}
		}

		// WooCommerce's brands alone is as without (nothing kept); none is not a choice.
		if ( in_array( 'taxonomies', $parts, true ) && isset( $value['taxonomies'] ) ) {
			$chosen = array_values( array_unique( array_map( 'strval', (array) $value['taxonomies'] ) ) );

			if ( ! $chosen || array_diff( $chosen, array_keys( self::brand_taxonomies() ) ) ) {
				$fail( __( 'odaberi barem jednu ponuđenu taksonomiju brenda.', 'connect-by-code' ) );
			}

			if ( array( 'product_brand' ) !== $chosen ) {
				$out['taxonomies'] = $chosen;
			}
		}

		// Properties: where they go, names left out, names of a global attribute the shop has (never made).
		if ( in_array( 'specs', $parts, true ) ) {
			$to      = (string) ( $value['to'] ?? 'attributes' );
			$name    = static fn( $n ) => mb_substr( Normalizer::plain( is_scalar( $n ) ? (string) $n : '' ), 0, 200 );
			$skip    = array_values( array_unique( array_filter( array_map( $name, (array) ( $value['skip'] ?? array() ) ), 'strlen' ) ) );
			$global  = array();
			$targets = array_filter( Profile::targets( true ), static fn( $t, $id ) => str_starts_with( (string) $id, 'attr:' ) && Targets::allowed( $t ), ARRAY_FILTER_USE_BOTH );

			if ( ! in_array( $to, Normalizer::SPECS_TO, true ) ) {
				$fail( __( 'odredište svojstava nije poznato.', 'connect-by-code' ) );
			}

			foreach ( (array) ( $value['global'] ?? array() ) as $pair ) {
				$property = $name( $pair[0] ?? '' );
				$attr     = (string) ( $pair[1] ?? '' );

				if ( '' === $property && '' === $attr ) {
					continue;
				}

				if ( '' === $property || ! isset( $targets[ $attr ] ) ) {
					$fail( __( 'za globalni atribut upiši naziv svojstva i odaberi postojeći globalni atribut trgovine.', 'connect-by-code' ) );
				}

				$global[ $property ] = $attr;
			}

			if ( 'attributes' !== $to ) {
				$out['to'] = $to;
			}

			if ( $skip ) {
				$out['skip'] = array_slice( $skip, 0, 500 );
			}

			if ( $global ) {
				$out['global'] = $global;
			}
		}

		if ( in_array( 'base', $parts, true ) ) {
			$mode = (string) ( $value['base_mode'] ?? ( empty( $value['base'] ) ? 'full' : 'manual' ) );
			$base = 'full' === $mode ? '' : trim( (string) ( $value['base'] ?? '' ) );

			if ( 'manual' === $mode && ! self::base( $base ) ) {
				$fail( __( 'osnovna adresa mora početi s http:// ili https:// i ne smije imati razmake.', 'connect-by-code' ) );
			}

			// A key of the record, or data of the whole feed above the records (/items/@baseURLForPictures).
			if ( 'key' === $mode && ! in_array( $base, $paths, true ) && ! preg_match( '#^/[^\s{}]+$#', $base ) ) {
				$fail( __( 'odaberi ključ feeda koji sadrži osnovnu adresu.', 'connect-by-code' ) );
			}

			if ( ! in_array( $mode, array( 'full', 'manual', 'key' ), true ) ) {
				$fail( __( 'način osnovne adrese nije poznat.', 'connect-by-code' ) );
			}

			// The source's base (url_base) stays the source's; another one, or none, is the key's own.
			if ( $base !== $url_base ) {
				$out['prefix'] = 'manual' === $mode ? esc_url_raw( $base ) : $base;
			}
		}

		return $out;
	}

	/**
	 * One key's spec with a row's processing, for the dialog's preview (Probe::value_preview()).
	 *
	 * @param array[] $keys The source's keys (path).
	 * @throws \InvalidArgumentException When a part is not valid.
	 */
	public static function processed( string $target, string $path, array $value, array $keys, string $url_base ) {
		$i = (int) self::find( $path, $keys );

		// A pairs key is its detected spec (the element, the name and the value), not its label.
		return self::with_value( $target, is_array( $keys[ $i ]['path'] ?? null ) ? $keys[ $i ]['path'] : $path, array( $i => $value ), $keys, $url_base );
	}

	/** The rules of a spec (Record_Rules), or none. */
	private static function rules_of( $spec ): array {
		return is_array( $spec ) && ! array_is_list( $spec ) ? (array) ( $spec['records'] ?? array() ) : array();
	}

	/**
	 * Refuses a stock spec that leaves values of the sample open (unknown: never sold). An older
	 * form is not checked: it is confirmed in the stock block. A status that already has rules
	 * may leave a sample value unnamed: it stays unknown and is never sold, so the user is not
	 * asked to invent a meaning for it (MSAN level 4). A quantity still needs every special value.
	 *
	 * @param mixed $spec   The stock spec.
	 * @param array $values The sample's values by path.
	 * @throws \InvalidArgumentException With the open values and their records.
	 */
	private static function open( $spec, array $values, string $decimal ): void {
		$spec = Stock::spec( $spec );

		if ( is_array( $spec ) && 'status' === $spec['mode'] && array() !== $spec['rules'] ) {
			return;
		}

		$open = null === $spec ? array() : Stock::open( $spec, $values[ $spec['path'] ] ?? null, $decimal );

		if ( $open ) {
			$list = array();

			foreach ( array_slice( $open, 0, 8, true ) as $value => $count ) {
				$list[] = ( '' === (string) $value ? __( '(prazno)', 'connect-by-code' ) : (string) $value ) . ' (' . number_format_i18n( $count ) . ')';
			}

			/* translators: 1: values with their counts, 2: how many more */
			throw new \InvalidArgumentException( sprintf( __( 'Zaliha: vrijednosti iz uzorka nemaju pravilo: %1$s%2$s. Bez pravila proizvod nije dostupan za kupnju; dodaj pravilo za svaku vrijednost ili odaberi drugi način.', 'connect-by-code' ), implode( ', ', $list ), count( $open ) > 8 ? ' ' . sprintf( __( 'i još %d', 'connect-by-code' ), count( $open ) - 8 ) : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

	}

	/**
	 * The stock block of a source: its mode and rules, and the older rule it replaces.
	 *
	 * @param array $fields The source's specs.
	 * @param array $values The sample's values by path.
	 * @return array{mode: string, rules: array[], old: string} old: the saved spec of an older form, as JSON.
	 */
	private static function stock_view( array $fields, array $values ): array {
		$specs = self::specs( $fields, 'stock' );
		$spec  = 1 === count( $specs ) && isset( $specs['stock'] ) ? Stock::spec( $specs['stock'] ) : null;

		// A status without rules (a template that cannot know what its codes mean) starts from its values.
		if ( null !== $spec ) {
			return array(
				'mode'  => $spec['mode'],
				'rules' => 'status' === $spec['mode'] && ! $spec['rules'] && isset( $values[ $spec['path'] ] ) ? Stock::suggest( $values[ $spec['path'] ] ) : array_map( static fn( $r ) => array_intersect_key( $r, array_flip( array( 'op', 'value', 'status' ) ) ), $spec['rules'] ),
				'old'   => '',
			);
		}

		if ( ! $specs ) {
			return array( 'mode' => 'quantity', 'rules' => array(), 'old' => '' );
		}

		// An older form: a status with the rules its values suggest, to be confirmed.
		$path = self::paths( $specs )[0] ?? '';

		return array(
			'mode'  => 'status',
			'rules' => isset( $values[ $path ] ) ? Stock::suggest( $values[ $path ] ) : array(),
			'old'   => (string) wp_json_encode( $specs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
		);
	}

	/**
	 * What the sample holds per key (by label) and the rules a status of it starts with.
	 *
	 * @return array<string, array{summary: array, suggest: array[]}>
	 */
	private static function values( array $keys, array $values ): array {
		$out = array();

		foreach ( $keys as $key ) {
			if ( is_string( $key['path'] ) && isset( $values[ $key['path'] ] ) ) {
				$out[ $key['label'] ] = array(
					'summary' => $values[ $key['path'] ],
					'suggest' => Stock::suggest( $values[ $key['path'] ] ),
				);
			}
		}

		return $out;
	}

	/**
	 * The pick view() shows for a spec that is more than a key: its field on its first key.
	 *
	 * @return array|null
	 */
	private static function first( array $old, string $target, array $keys ): ?array {
		$specs  = self::specs( $old, $target );
		$first  = $specs ? self::find( self::paths( $specs )[0] ?? '', $keys ) : null;
		$choice = array_key_first( Profile::targets( true )[ $target ]['choices'] ?? array() );

		return null === $first || null === $choice ? null : array( array( $first, (string) $choice ) );
	}

	/**
	 * @param array $picks [key, choice]; a key or choice of null: the spec is more than keys.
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
	 * Keys in any order, numbers as numbers: two category specs compare as equal.
	 *
	 * @param mixed $value A spec or part of one.
	 * @return mixed
	 */
	private static function canon( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array_map( array( self::class, 'canon' ), $value );

		if ( ! array_is_list( $out ) ) {
			ksort( $out );
		}

		return $out;
	}

	/**
	 * @param array $fields The source's specs.
	 * @return array The specs of a target: "stock" also gives in_stock.
	 */
	private static function specs( array $fields, string $target ): array {
		return array_intersect_key( $fields, array_flip( 'stock' === $target ? array( 'stock', 'in_stock' ) : array( $target ) ) );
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
