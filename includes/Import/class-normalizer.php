<?php
/**
 * Turns one record into the normalized fields a source maps:
 * sku, ean, name, description, short_description, brand, tags[], category_path[], cost, msrp, stock,
 * in_stock, image, gallery[], images[], attributes{}, weight, length, width, height (in the shop's units),
 * shipping_class.
 * Photos (stored, written to the shop in step 9): image is the first valid URL, gallery every valid
 * URL once in feed order; a record without one leaves the field out. images, the first mapping of
 * photos (one list), stays as it was.
 * Tags: every value of every key (split by a spec's split), plain text, once each; a record without
 * one leaves the field out, so a product keeps its tags. A shipping class is the slug of the shop's
 * one class whose slug or name the value is; none or more than one leave the field out (the
 * product keeps its class) and are counted in $skipped; an empty value means no class.
 * The shop's targets (Targets: attr:, tax:, acf:, meta:) are read by their type: tags (attributes
 * and taxonomies, as tags), text, html, url, number, email, choice (a select's value or label,
 * given as its value), bool (1 or 0). For number, email, choice and bool an empty value empties the
 * field and one that cannot be read is left out and counted; 0 is a number. A mapped target the shop
 * no longer has is not read: its staged value stays as it was.
 * The fields and how each is read (its type) come from Profile::targets(); what a type means for
 * a field (VAT of msrp, stock levels, units) stays here.
 *
 * A field spec is a path, a list of specs, or an object:
 *   path | paths   where the value is
 *   first          lists only: take the first of the paths that has values (a fallback)
 *   map            {"value": result, "Dovoljno*": true, "*": false}; keys may use * and ?
 *   unknown        values that mean "not known"
 *   prefix         a literal http(s) address or a key of the feed (of the record, or above it:
 *                  /items/@baseURLForPictures) put before relative URLs; the source's url_base does the
 *                  same for every photo key without its own prefix ("" is none: full addresses only)
 *   template       "https://x/{value}?sci={sci}": profile variables, then other keys of the record
 *                  ("{naziv} {boja}")
 *   replace        {"<SCI>": "{sci}"}: text inside the value put in its place, literal or the profile's
 *                  variables (a feed's own placeholder for the customer's code); a variable without a
 *                  value leaves the text as it is. The source's replace does the same for a key's
 *                  values ({"DatasheetUrl": {…}}) whatever field the key is mapped to.
 *   spaces         "remove": every space inside the value taken out ("1 234 567" → "1234567"); without
 *                  it text is trimmed as its type reads it
 *   before, after  literal text put before and after each value that is not empty (text fields)
 *   decimal        numbers: the field's decimal separator (auto, comma, dot) over the source's
 *   split          separator for category levels, e.g. " - "
 *   vat_included   cost or msrp includes VAT (true) or not (false); vat_rate is a number or a path (also
 *                  per source). The supplier's VAT is never assumed and never the shop's: without a
 *                  rate the value is left out (counted as vat_rate). Only here is VAT taken off a
 *                  price: staging keeps prices without VAT, Pricing adds the shop's tax once.
 *
 * stock is a path or {path, mode, rules} (Stock): stock, in_stock, stock_status (instock, outofstock,
 * onbackorder, unknown; null for a quantity) and stock_raw (the value as the feed has it, so a
 * change of the rules can be applied to the staged rows without a fetch). A value no rule and no
 * quantity covers is unknown (never available) and counted in $unknown by why. An older stock spec
 * (a value map) is read as before: -1 and text say nothing, another negative is 0.
 *
 * msrp follows its vat_included, else the source's msrp_vat_included (true or false). Without either
 * msrp is not stored (counted in $msrp_vat_unknown). currency is an ISO code (EUR); another value is
 * left out and counted, so the profile's currency counts (Rules::currency()).
 *   suffix         sku only: a spec whose value is appended, e.g. {"path": "@isKit", "map": {"true": "#kit", "*": ""}}
 *   name, value    attributes only: paths to the pair inside the repeated element
 *   unit           attributes {path, label, unit} and sizes {path, unit}: the key of the value's unit;
 *                  an attribute reads "2 year" (its text keeps the unit)
 *   source_unit    sizes: the unit of values that do not say one (g, kg…), or "value": every value
 *                  must say it ("9100 g"); without both the shop's unit
 *
 * A size is converted to the shop's unit (UNITS). A unit in the value itself ("9,1 kg", "450mm")
 * always counts. A value that is empty or missing empties the field; one that cannot be read (not a
 * number, an unknown unit, a unit expected and missing, a cost whose VAT rate cannot be read) is
 * left out of the record, so the staged row and the product keep their last value, and is counted
 * in Normalizer::$skipped for the log. 0 is a value like any other.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Reader\Array_Node;
use ConnectByCode\Reader\Node_Interface;

defined( 'ABSPATH' ) || exit;

class Normalizer {

	/** @var array<string, array{count: int, examples: string[]}> Ambiguous decimals by field. */
	public array $ambiguous = array();

	/** @var array<string, array<string, array{count: int, examples: string[]}>> Values left out, by field and reason (unit, no_unit, number, vat_rate). */
	public array $skipped = array();

	/** Factors to a base unit (kg, m) of weights and of lengths. */
	public const UNITS = array(
		'weight'    => array(
			'g'   => 0.001,
			'gr'  => 0.001,
			'dag' => 0.01,
			'dkg' => 0.01,
			'kg'  => 1,
			'lb'  => 0.45359237,
			'lbs' => 0.45359237,
			'oz'  => 0.028349523125,
		),
		'dimension' => array(
			'mm' => 0.001,
			'cm' => 0.01,
			'dm' => 0.1,
			'm'  => 1,
			'in' => 0.0254,
			'yd' => 0.9144,
		),
	);

	/** @var array<string, array{0: string, 1: string, 2: string}> The last size read, by field: its unit, where it came from (value, key, source, shop), the shop's unit. */
	public array $units = array();

	/** @var array<string, array{count: int, examples: string[]}> Unknown stock values by why (Stock::why()). */
	public array $unknown = array();

	/** Set when msrp is mapped but the source does not say whether it includes VAT. */
	public bool $msrp_vat_unknown = false;

	private array $fields;

	/** The stock spec (Stock::spec()), or null: none, or an older form. */
	private ?array $stock;

	/** @var array<string, string> Type of each field (Profile::targets()). */
	private array $types;

	/** @var array<string, array> The registry, with the shop's targets when the source maps one. */
	private array $targets;

	private string $decimal;
	private ?bool $msrp_vat;

	/** @var \WP_Term[]|null The shop's shipping classes, read once per source. */
	private ?array $classes = null;

	/** @var float|string|null VAT rate in percent, a path to it, or null: the shop's. */
	private $vat_rate;

	/** Where the feed's relative URLs start (url_base): literal, a path, or ''. */
	private string $url_base;

	/** @var array<string, string|array> Keys the sources linked to this one need of its records, by their id (Profile::links()): a key, or path => keys. */
	private array $capture;

	/** @var array A hierarchy (Profile tree): id, parent and name keys; empty for other sources. */
	private array $tree;

	/** The source's id: its candidates are kept under it (_rec). */
	private string $source;

	/** @var array<string, array> The rules of its mappings that have them (Record_Rules), by field. */
	private array $rules = array();

	/** @var array<string, array> Text put in place in a key's values (the source's replace), by key. */
	private array $replace = array();

	public function __construct( array $source, private Profile $profile ) {
		$this->fields   = Profile::own( $source );
		$this->targets  = Profile::targets( (bool) array_filter( array_map( static fn( $f ) => Profile::base( (string) $f ), array_keys( $this->fields ) ), array( Targets::class, 'is' ) ) );

		// A candidate of a chain (description~1) is read as its field.
		foreach ( array_keys( $this->fields ) as $field ) {
			if ( isset( $this->targets[ Profile::base( (string) $field ) ] ) ) {
				$this->targets[ $field ] ??= $this->targets[ Profile::base( (string) $field ) ];
			}
		}

		$this->types    = array_map( static fn( $t ) => $t['type'], $this->targets );
		$this->decimal  = $source['decimal'];
		$this->msrp_vat = $source['msrp_vat'] ?? null;
		$this->vat_rate = $source['vat_rate'] ?? null;
		$this->url_base = (string) ( $source['url_base'] ?? '' );
		$this->stock    = isset( $this->fields['stock'] ) ? Stock::spec( $this->fields['stock'] ) : null;
		$this->capture  = (array) ( $source['capture'] ?? array() );
		$this->tree     = (array) ( $source['tree'] ?? array() );
		$this->source   = (string) ( $source['id'] ?? '' );

		foreach ( (array) ( $source['replace'] ?? array() ) as $key => $map ) {
			$this->replace[ (string) $key ] = $this->pairs( (array) $map );
		}

		foreach ( $this->fields as $field => $spec ) {
			if ( is_array( $spec ) && ! empty( $spec['records'] ) ) {
				$this->rules[ (string) $field ] = (array) $spec['records'];
			}
		}
	}

	/**
	 * @return string[] Fields this source writes, so it never wipes what another source wrote.
	 */
	public function mapped(): array {
		$fields = array_keys( $this->fields );

		// The properties: the fields they go to (local attributes, the description's table, global attributes).
		if ( isset( $this->fields['attributes'] ) ) {
			$fields = array_merge( array_diff( $fields, array( 'attributes' ) ), self::outputs( $this->fields['attributes'] ) );
		}

		if ( in_array( 'stock', $fields, true ) && ! in_array( 'in_stock', $fields, true ) ) {
			$fields[] = 'in_stock';
		}

		return array_merge( $fields, null === $this->stock ? array() : array( 'stock_status', 'stock_raw' ), $this->capture ? array( '_link' ) : array(), $this->tree ? array( '_tree' ) : array(), $this->rules ? array( '_rec' ) : array() );
	}

	/**
	 * @return array|null Null when the record has no sku.
	 */
	public function normalize( Node_Interface $node ): ?array {
		// A tree whose identifier is its full path is staged by each record's own id (Tree builds the paths).
		$sku = Profile::PATH === ( $this->fields['sku'] ?? null ) ? self::plain( (string) ( $node->values( $this->tree['id'] )[0] ?? '' ) ) : $this->text( $node, 'sku' );

		if ( '' === $sku ) {
			return null;
		}

		if ( isset( $this->fields['sku']['suffix'] ) ) {
			$sku .= (string) ( $this->raw( $node, $this->fields['sku']['suffix'] )[0] ?? '' );
		}

		$out = array( 'sku' => mb_substr( $sku, 0, 191 ) );

		foreach ( $this->fields as $field => $spec ) {
			if ( ! isset( $this->types[ $field ] ) && Targets::is( Profile::base( (string) $field ) ) ) {
				continue;
			}

			// A mapping with rules (Record_Rules): this record is a candidate of the field, chosen with the product's others.
			if ( isset( $this->rules[ $field ] ) ) {
				$out['_rec'][ $this->source ][ $field ] = $this->candidate( $node, (string) $field, $spec );
				continue;
			}

			$out = $this->read( $node, (string) $field, $spec, $out );
		}

		if ( in_array( 'stock', array_keys( $this->fields ), true ) && null === ( $out['in_stock'] ?? null ) ) {
			$out['in_stock'] = null === $out['stock'] ? null : $out['stock'] > 0;
		}

		// The values a linked source's records are found by (Resolver), as text: the key's every value,
		// or for a tree's full path the path the keys' values make in order (as category_path reads levels).
		foreach ( $this->capture as $id => $path ) {
			$key                 = is_array( $path ) ? Profile::path_key( $this->raw( $node, (array) $path['path'], true ) ) : '';
			$out['_link'][ $id ] = is_array( $path ) ? ( '' === $key ? array() : array( $key ) ) : self::keys( $node->values( $path ) );
		}

		// A tree's record: its parent's id and its name, as read (Tree checks and joins them).
		if ( $this->tree ) {
			$out['_tree'] = array( self::plain( (string) ( $node->values( $this->tree['parent'] )[0] ?? '' ) ), self::plain( (string) ( $node->values( $this->tree['name'] )[0] ?? '' ) ) );
		}

		return $out;
	}

	/**
	 * One field of a record into $out, as its type reads it (a value that cannot be read stays out).
	 *
	 * @param mixed $spec The field's spec.
	 */
	private function read( Node_Interface $node, string $field, $spec, array $out ): array {
		$type = $this->types[ $field ] ?? 'text';

		// A pairs key taken whole into a text (Field_Map::takes_pairs()): its properties as the
		// properties read them, a table in an HTML field (Product_Writer), "name: value" parts in a line of text.
		if ( 'pairs' !== $type && is_array( $spec ) && isset( $spec['path'], $spec['name'] ) ) {
			$props = $this->attributes( $node, array_intersect_key( $spec, array_flip( array( 'path', 'name', 'value', 'skip' ) ) ) )['attributes'] ?? array();

			$out[ $field ] = 'html' === $type ? Product_Writer::specs_table( $props ) : implode( '; ', array_map( static fn( $n, $v ) => $n . ': ' . implode( ', ', (array) $v ), array_keys( $props ), $props ) );

			return $out;
		}

		switch ( $type ) {
			case 'id':
				break;
			case 'currency':
				$code = strtoupper( $this->text( $node, $field ) );

				if ( preg_match( '/^[A-Z]{3}$/', $code ) ) {
					$out[ $field ] = $code;
				} elseif ( '' !== $code ) {
					$this->skip( $field, 'currency', $code );
				}
				break;
			case 'gtin':
				$ean           = preg_replace( '/\D/', '', $this->text( $node, $field ) );
				$out[ $field ] = in_array( strlen( $ean ), array( 8, 12, 13, 14 ), true ) ? $ean : '';
				break;
			case 'html':
				$out[ $field ] = $this->text( $node, $field );
				break;
			case 'price':
			case 'weight':
			case 'dimension':
				$value = 'price' === $this->types[ $field ] ? $this->number( $node, $field ) : $this->size( $node, $field, $spec );

				// A value that cannot be read stays out: the row and the product keep the last one.
				if ( false !== $value ) {
					$out[ $field ] = $value;
				}
				break;
			case 'quantity':
				$out = null === $this->stock ? array_merge( $out, array( 'stock' => $this->stock( $node ) ) ) : array_merge( $out, $this->quantity( $node ) );
				break;
			case 'availability':
				$out[ $field ] = self::boolean( $this->raw( $node, $spec )[0] ?? null );
				break;
			case 'urls':
			case 'url':
				$urls = $this->images( $node, $spec );

				// The first mapping (images) stays as it was; the new photo fields leave out what has no URL.
				if ( 'images' === Profile::base( $field ) || $urls ) {
					$out[ $field ] = 'url' === $this->types[ $field ] ? $urls[0] : $urls;
				}
				break;
			case 'levels':
				$out[ $field ] = array_values( array_filter( array_map( array( self::class, 'plain' ), $this->raw( $node, $spec, true ) ) ) );
				break;
			case 'pairs':
				// Every field the spec writes is set, so a property gone from the feed is gone from the product.
				$out = array_merge( $out, array_fill_keys( self::outputs( $spec ), array() ), $this->attributes( $node, $spec ) );
				break;
			case 'tags':
				$tags = $this->tags( $node, $field );

				if ( $tags ) {
					$out[ $field ] = $tags;
				}
				break;
			case 'number':
			case 'email':
			case 'choice':
			case 'bool':
				$value = $this->typed( $node, $field, $this->types[ $field ] );

				if ( false !== $value ) {
					$out[ $field ] = $value;
				}
				break;
			case 'shipping':
				$value = $this->shipping( $node, $field );

				if ( false !== $value ) {
					$out[ $field ] = $value;
				}
				break;
			default:
				$out[ $field ] = self::plain( $this->text( $node, $field ) );
		}

		return $out;
	}

	/**
	 * A record as a candidate of a mapping with rules: [] when the filter leaves it out, otherwise
	 * one candidate: the field's value as read() reads it (null: none), then the values of the keys
	 * grouping and sorting need (Record_Rules::value()).
	 *
	 * @param mixed $spec The field's spec.
	 */
	private function candidate( Node_Interface $node, string $field, $spec ): array {
		$rules = $this->rules[ $field ];

		if ( ! Record_Rules::passes( $rules, $node ) ) {
			return array();
		}

		$read = $this->read( $node, $field, $spec, array() );

		return array( array_merge( array( $read[ $field ] ?? null ), array_map( static fn( $key ) => Record_Rules::value( $node, $key ), Record_Rules::keys( $rules ) ) ) );
	}

	/**
	 * The mappings with rules: per field its rules, whether it takes a list, and what a product
	 * whose records give none gets (read() of a record without the key: '' for text, nothing for a
	 * photo, so a valid empty result is what an empty value always was).
	 *
	 * @return array<string, array{rules: array, gather: bool, blank: array}>
	 */
	public function ruled(): array {
		$out   = array();
		$empty = new Array_Node( array() );

		foreach ( $this->rules as $field => $rules ) {
			$out[ $field ] = array(
				'rules'  => $rules,
				'gather' => Record_Rules::multi( $this->targets[ $field ] ?? array() ),
				'blank'  => $this->read( $empty, (string) $field, $this->fields[ $field ], array() ),
			);
		}

		return $out;
	}

	/**
	 * Values that find records of a linked source: trimmed text, none empty, each once, as long as a
	 * staged identifier may be.
	 *
	 * @param array $values Values of a key.
	 * @return string[]
	 */
	public static function keys( array $values ): array {
		$out = array();

		foreach ( $values as $value ) {
			$value = is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, 191 ) : '';

			if ( '' !== $value ) {
				$out[ mb_strtolower( $value ) ] = $value;
			}
		}

		return array_values( $out );
	}

	/**
	 * EAN/UPC/GTIN as a match key: 8/12/13/14 digits, not all zeros, valid check digit; '' otherwise.
	 * UPC-12, EAN-13 and GTIN-14 with a leading zero give one 13-digit key; a real GTIN-14 stays 14.
	 */
	public static function gtin( string $value ): string {
		$digits = (string) preg_replace( '/\D/', '', $value );

		if ( ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) || '' === trim( $digits, '0' ) ) {
			return '';
		}

		$full = str_pad( $digits, 14, '0', STR_PAD_LEFT );
		for ( $i = 0, $sum = 0; $i < 13; $i++ ) {
			$sum += (int) $full[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
		}

		if ( ( 10 - $sum % 10 ) % 10 !== (int) $full[13] ) {
			return '';
		}
		return '0' === $full[0] ? substr( $full, 1 ) : $full;
	}

	/**
	 * Values of a spec after map, unknown, replace, spaces, prefix, template, split, before and after.
	 *
	 * @param mixed $spec A field spec.
	 * @param bool  $all  Every value of every path (lists); otherwise the first path that has one.
	 */
	private function raw( Node_Interface $node, $spec, bool $all = false ): array {
		if ( is_string( $spec ) ) {
			$spec = array( 'path' => $spec );
		}

		if ( is_array( $spec ) && array_is_list( $spec ) ) {
			$values = array();

			foreach ( $spec as $item ) {
				$found = $this->raw( $node, $item, $all );

				if ( ! $all && $found ) {
					return $found;
				}

				array_push( $values, ...$found );
			}

			return $values;
		}

		$spec   = (array) $spec;
		$values = array();

		foreach ( (array) ( $spec['paths'] ?? $spec['path'] ?? array() ) as $path ) {
			$found = $node->values( (string) $path );

			if ( isset( $this->replace[ $path ] ) ) {
				$found = array_map( fn( $v ) => is_string( $v ) ? strtr( $v, $this->replace[ $path ] ) : $v, $found );
			}

			array_push( $values, ...$found );

			if ( ( ! $all || ! empty( $spec['first'] ) ) && $values ) {
				break;
			}
		}

		$out = array();

		foreach ( $values as $value ) {
			if ( isset( $spec['map'] ) ) {
				$value = self::map( $value, (array) $spec['map'] );
			}

			if ( null === $value || ( isset( $spec['unknown'] ) && in_array( (string) $value, array_map( 'strval', (array) $spec['unknown'] ), true ) ) ) {
				continue;
			}

			if ( ! is_string( $value ) ) {
				$out[] = $value;
				continue;
			}

			if ( isset( $spec['replace'] ) ) {
				$value = strtr( $value, $this->pairs( (array) $spec['replace'] ) );
			}

			if ( 'remove' === ( $spec['spaces'] ?? '' ) ) {
				$value = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $value );
			}

			if ( isset( $spec['prefix'] ) ) {
				$value = $this->absolute( $node, $value, (string) $spec['prefix'] );
			}

			if ( isset( $spec['template'] ) ) {
				$value = $this->profile->expand( str_replace( '{value}', $value, (string) $spec['template'] ) );
				$value = (string) preg_replace_callback( '/\{([^{}\s]+)\}/', static fn( $m ) => trim( (string) ( $node->values( $m[1] )[0] ?? '' ) ), $value );
			}

			$pieces = isset( $spec['split'] ) && '' !== (string) $spec['split'] ? array_map( 'trim', explode( (string) $spec['split'], $value ) ) : array( $value );

			// Text before and after a value: only a value there is (an empty one stays empty).
			foreach ( $pieces as $piece ) {
				$out[] = '' === trim( $piece ) ? $piece : ( $spec['before'] ?? '' ) . $piece . ( $spec['after'] ?? '' );
			}
		}

		return $out;
	}

	/** A replace map with the profile's variables put in; a pair whose variable has no value is left out. */
	private function pairs( array $map ): array {
		return array_map( fn( $to ) => $this->profile->expand( (string) $to ), array_filter( $map, fn( $to ) => $this->profile->filled( (string) $to ) ) );
	}

	private function text( Node_Interface $node, string $field ): string {
		$value = $this->raw( $node, $this->fields[ $field ] ?? array() )[0] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * @return float|null|false A price, null when there is none, false when it cannot be read (cost only).
	 */
	private function number( Node_Interface $node, string $field ) {
		$spec  = $this->fields[ $field ];
		$value = $this->raw( $node, $spec )[0] ?? null;

		if ( null === $value ) {
			return null;
		}

		$number = is_string( $value ) ? $this->decimal( $value, $field ) : ( is_numeric( $value ) ? (float) $value : null );

		if ( 'msrp' === $field ) {
			$vat = is_array( $spec ) && isset( $spec['vat_included'] ) ? (bool) $spec['vat_included'] : $this->msrp_vat;

			if ( null === $vat ) {
				$this->msrp_vat_unknown = true;

				return null;
			}

			if ( null === $number ) {
				return is_string( $value ) && '' !== trim( $value ) ? $this->skip( $field, 'number', $value ) : null;
			}

			$rate = $vat ? $this->rate( is_array( $spec ) && isset( $spec['vat_rate'] ) ? $spec['vat_rate'] : $this->vat_rate, $node ) : 0.0;

			return null === $rate ? $this->skip( $field, 'vat_rate', $value ) : round( $number / ( 1 + $rate / 100 ), 4 );
		}

		if ( null === $number ) {
			return is_string( $value ) && '' !== trim( $value ) ? $this->skip( $field, 'number', $value ) : null;
		}

		if ( is_array( $spec ) && ! empty( $spec['vat_included'] ) ) {
			$rate = $this->rate( $spec['vat_rate'] ?? $this->vat_rate, $node );

			if ( null === $rate ) {
				return $this->skip( $field, 'vat_rate', $value );
			}

			$number = $number / ( 1 + $rate / 100 );
		}

		return round( $number, 4 );
	}

	/**
	 * @param float|int|string|null $rate A rate in percent, or the path of one; none is not known (never the shop's).
	 * @return float|null Null when the rate is not known or the path gives no number.
	 */
	private function rate( $rate, Node_Interface $node ): ?float {
		return null === $rate ? null : ( is_string( $rate ) && ! is_numeric( $rate ) ? $this->decimal( (string) ( $node->values( $rate )[0] ?? '' ) ) : (float) $rate );
	}

	/** Counts a value left out of the record, for the log. */
	private function skip( string $field, string $why, $value ): bool {
		$s = &$this->skipped[ $field ][ $why ];
		$s ??= array( 'count' => 0, 'examples' => array() );

		++$s['count'];

		if ( count( $s['examples'] ) < 3 && ! in_array( (string) $value, $s['examples'], true ) ) {
			$s['examples'][] = mb_strimwidth( (string) $value, 0, 40, '…' );
		}

		return false;
	}

	/**
	 * Stock by the source's mode and rules (Stock::read()).
	 *
	 * @return array{stock: ?int, in_stock: bool, stock_status: ?string, stock_raw: ?string}
	 */
	private function quantity( Node_Interface $node ): array {
		$path = $this->stock['path'];
		$raw  = $node->values( $path )[0] ?? null;
		$out  = Stock::fields( $this->stock, $raw, $this->decimal );

		if ( 'unknown' === $out['stock_status'] ) {
			$u = &$this->unknown[ Stock::why( $this->stock, $raw, null === $raw && $node->has( $path ), $this->decimal ) ];
			$u ??= array( 'count' => 0, 'examples' => array() );

			++$u['count'];

			if ( null !== $raw && count( $u['examples'] ) < 5 && ! in_array( $raw, $u['examples'], true ) ) {
				$u['examples'][] = mb_strimwidth( $raw, 0, 40, '…' );
			}
		}

		return $out + array( 'stock_raw' => $raw );
	}

	/**
	 * An older stock spec (a value map): a quantity, or null when the feed does not say how many:
	 * -1, text, unknown values. Other negative numbers are 0.
	 */
	private function stock( Node_Interface $node ): ?int {
		$value = $this->raw( $node, $this->fields['stock'] )[0] ?? null;

		if ( is_string( $value ) ) {
			// ">100", "100+" are at least 100; "<5", "Na upit" and other text say nothing exact.
			$value = preg_replace( '/^\s*(?:>|&gt;|≥)\s*|\s*\+\s*$/u', '', $value );
			$value = preg_match( '/^[+-]?[\d.,\s]+$/', $value ) ? $this->decimal( $value, 'stock' ) : null;
		}

		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}

		if ( -1.0 === (float) $value ) {
			return null;
		}

		return max( 0, (int) floor( $value ) );
	}

	/**
	 * A value of a shop's target that must be read: number, email, choice or bool.
	 *
	 * @return float|int|string|false '' for an empty value, false when it cannot be read (counted).
	 */
	private function typed( Node_Interface $node, string $field, string $type ) {
		$value = self::plain( $this->text( $node, $field ) );

		if ( '' === $value ) {
			return '';
		}

		switch ( $type ) {
			case 'number':
				$number = $this->decimal( $value, $field );

				return null === $number ? $this->skip( $field, 'number', $value ) : $number;

			case 'email':
				return is_email( $value ) ? sanitize_email( $value ) : $this->skip( $field, 'email', $value );

			case 'choice':
				// The value as the field defines it, or its label; any case.
				foreach ( $this->targets[ $field ]['values'] as $key => $label ) {
					if ( 0 === strcasecmp( (string) $key, $value ) || 0 === strcasecmp( mb_strtolower( (string) $label ), mb_strtolower( $value ) ) ) {
						return (string) $key;
					}
				}

				return $this->skip( $field, 'choice', $value );

			default:
				$bool = self::boolean( $value );

				return null === $bool ? $this->skip( $field, 'bool', $value ) : (int) $bool;
		}
	}

	/** @return string[] Tags, each once (by its slug); one longer than a term name may be is skipped. */
	private function tags( Node_Interface $node, string $field ): array {
		$tags = array();

		foreach ( $this->raw( $node, $this->fields[ $field ], true ) as $value ) {
			$tag  = is_scalar( $value ) ? self::plain( $value ) : '';
			$slug = sanitize_title( $tag );

			if ( '' === $tag ) {
				continue;
			}

			if ( '' === $slug || mb_strlen( $tag ) > 200 ) {
				$this->skip( $field, 'tag', $tag );
				continue;
			}

			$tags[ $slug ] ??= $tag;
		}

		return array_values( $tags );
	}

	/**
	 * @return string|null|false The slug of the one class the value names, null for an empty value,
	 *                           false when no class or more than one fits.
	 */
	private function shipping( Node_Interface $node, string $field ) {
		$value = self::plain( $this->text( $node, $field ) );

		if ( '' === $value ) {
			return null;
		}

		$this->classes ??= (array) get_terms( array( 'taxonomy' => 'product_shipping_class', 'hide_empty' => false ) );

		$fits = array_filter( $this->classes, static fn( $t ) => $t instanceof \WP_Term && ( sanitize_title( $value ) === $t->slug || mb_strtolower( $value ) === mb_strtolower( $t->name ) ) );

		if ( 1 !== count( $fits ) ) {
			return $this->skip( $field, $fits ? 'ambiguous' : 'class', $value );
		}

		return reset( $fits )->slug;
	}

	/**
	 * A relative URL with its base put before it, others as they are. The base: a literal http(s)
	 * address, or a key of the feed (of the record, or above it: /items/@baseURLForPictures); an
	 * older literal the record has no key of stays literal.
	 */
	private function absolute( Node_Interface $node, string $value, string $base ): string {
		if ( '' === $value || '' === $base || preg_match( '#^https?://#i', $value ) ) {
			return $value;
		}

		if ( ! preg_match( '#^https?://#i', $base ) ) {
			$found = (string) ( $node->values( $base )[0] ?? '' );
			$base  = '' !== $found || preg_match( '#^[/@]#', $base ) ? $found : $base;
		}

		return '' === $base ? $value : rtrim( $base, '/' ) . '/' . ltrim( $value, '/' );
	}

	/**
	 * @return string[] The valid URLs of a spec, each once, in feed order: relative ones from the key's
	 *                  own base (prefix; "" none) or else the source's url_base.
	 */
	private function images( Node_Interface $node, $spec ): array {
		$urls = array();

		foreach ( is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec ) as $item ) {
			$base = is_array( $item ) && array_key_exists( 'prefix', $item ) ? '' : $this->url_base;

			foreach ( $this->raw( $node, $item, true ) as $url ) {
				$url = str_replace( ' ', '%20', $this->absolute( $node, trim( (string) $url ), $base ) );

				if ( preg_match( '#^https?://[^\s]+$#i', $url ) ) {
					$urls[ $url ] = true;
				}
			}
		}

		return array_keys( $urls );
	}

	/** Where the properties of an attributes spec go (to): local attributes, a table in the description, or both. */
	public const SPECS_TO = array( 'attributes', 'description', 'both' );

	/**
	 * The record's properties by where they go: attributes (the product's local attributes), specs
	 * (the table in its description, Product_Writer) and each global attribute some are mapped to
	 * (global: property name => attr:ID, its terms). skip leaves properties out by name. A name
	 * repeated or with more than one value keeps them all in order (one value stays text); an empty
	 * value or name is left out.
	 *
	 * @param mixed $spec {path, name, value}, {path, label} (one field under a fixed name), or a list
	 *                    of them; each may say to, skip and global.
	 * @return array<string, array> attributes, specs and the global ids.
	 */
	private function attributes( Node_Interface $node, $spec ): array {
		$specs = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
		$out   = array();

		foreach ( $specs as $item ) {
			$item  = is_string( $item ) ? array( 'path' => $item ) : (array) $item;
			$value = trim( (string) ( $node->values( (string) ( $item['path'] ?? '' ) )[0] ?? '' ) );
			$unit  = '' !== $value && isset( $item['unit'] ) ? trim( (string) ( $node->values( (string) $item['unit'] )[0] ?? '' ) ) : '';
			$found = isset( $item['label'] )
				? array( (string) $item['label'] => array( trim( $value . ' ' . $unit ) ) )
				: $node->pairs( (string) ( $item['path'] ?? '' ), (string) ( $item['name'] ?? '@name' ), (string) ( $item['value'] ?? '.' ) );
			$to    = self::specs_to( $item );
			$skip  = array_map( array( self::class, 'plain' ), (array) ( $item['skip'] ?? array() ) );
			$names = array_combine( array_map( array( self::class, 'plain' ), array_keys( (array) ( $item['global'] ?? array() ) ) ), array_values( (array) ( $item['global'] ?? array() ) ) );

			foreach ( $found as $name => $values ) {
				$name   = self::plain( (string) $name );
				$values = array_values( array_filter( array_map( 'trim', array_map( 'strval', (array) $values ) ), 'strlen' ) );

				if ( '' === $name || ! $values || in_array( $name, $skip, true ) ) {
					continue;
				}

				$into = isset( $names[ $name ] ) ? array( (string) $names[ $name ] ) : array_intersect_key( array( 'attributes' => 'attributes', 'description' => 'specs' ), array_flip( 'both' === $to ? array( 'attributes', 'description' ) : array( $to ) ) );

				foreach ( $into as $key ) {
					$out[ $key ][ $name ] = array_values( array_unique( array_merge( $out[ $key ][ $name ] ?? array(), $values ) ) );
				}
			}
		}

		// A global attribute's terms are the values of its properties; a property of one value stays text.
		foreach ( $out as $key => $pairs ) {
			$out[ $key ] = 'attributes' === $key || 'specs' === $key
				? array_map( static fn( $v ) => 1 === count( $v ) ? $v[0] : $v, $pairs )
				: array_values( array_unique( array_merge( ...array_values( $pairs ) ) ) );
		}

		return $out;
	}

	/** @param array $item An attributes spec item. */
	private static function specs_to( array $item ): string {
		return in_array( $item['to'] ?? '', self::SPECS_TO, true ) ? $item['to'] : 'attributes';
	}

	/**
	 * The fields an attributes spec writes (Normalizer::mapped(), Product_Writer): attributes and
	 * specs as its items' to say, and the global attributes its properties are mapped to.
	 *
	 * @param mixed $spec The attributes spec.
	 * @return string[]
	 */
	public static function outputs( $spec ): array {
		$out = array();

		foreach ( is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec ) as $item ) {
			$item = is_string( $item ) ? array( 'path' => $item ) : (array) $item;
			$to   = self::specs_to( $item );

			array_push( $out, ...( 'both' === $to ? array( 'attributes', 'specs' ) : array( 'description' === $to ? 'specs' : 'attributes' ) ), ...array_map( 'strval', array_values( (array) ( $item['global'] ?? array() ) ) ) );
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * A weight or length in the shop's unit (woocommerce_weight_unit, woocommerce_dimension_unit).
	 * Its unit: the one in the value ("9100 g"), else the one beside it (spec unit), else the
	 * source's (source_unit), else the shop's.
	 *
	 * @param mixed $spec A path or {path, unit, source_unit}.
	 * @return float|null|false Null when the feed gives none, false when it cannot be read.
	 */
	private function size( Node_Interface $node, string $field, $spec ) {
		$value = $this->raw( $node, $spec )[0] ?? null;

		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return null;
		}

		$kind  = $this->types[ $field ];
		$table = self::UNITS[ $kind ];
		$shop  = strtolower( (string) get_option( 'weight' === $kind ? 'woocommerce_weight_unit' : 'woocommerce_dimension_unit', 'weight' === $kind ? 'kg' : 'cm' ) );
		$given = is_array( $spec ) ? strtolower( (string) ( $spec['source_unit'] ?? '' ) ) : '';
		$unit  = '';
		$from  = 'value';
		$m     = array();

		if ( is_string( $value ) ) {
			if ( preg_match( '/^\s*([+-]?\d[\d.,\s]*?)\s*([^\d\s.,]+)\.?\s*$/u', $value, $m ) ) {
				$unit = mb_strtolower( $m[2] );
			} elseif ( ! preg_match( '/^\s*[+-]?\d[\d.,\s]*$/', $value ) ) {
				return $this->skip( $field, 'number', $value );
			}
		}

		if ( '' === $unit && is_array( $spec ) && isset( $spec['unit'] ) ) {
			$from = 'key';
			$unit = strtolower( trim( (string) ( $node->values( (string) $spec['unit'] )[0] ?? '' ), " .\t" ) );

			if ( '' === $unit ) {
				return $this->skip( $field, 'no_unit', $value );
			}
		}

		if ( '' === $unit ) {
			if ( 'value' === $given ) {
				return $this->skip( $field, 'no_unit', $value );
			}

			$unit = '' !== $given ? $given : $shop;
			$from = '' !== $given ? 'source' : 'shop';
		}

		$this->units[ $field ] = array( $unit, $from, $shop );

		$number = is_string( $value ) ? $this->decimal( '' === ( $m[1] ?? '' ) ? $value : $m[1], $field ) : ( is_numeric( $value ) ? (float) $value : null );

		if ( null === $number ) {
			return $this->skip( $field, 'number', $value );
		}

		if ( $unit !== $shop ) {
			if ( ! isset( $table[ $unit ], $table[ $shop ] ) ) {
				return $this->skip( $field, 'unit', $value . ( str_ends_with( (string) $value, $unit ) ? '' : ' ' . $unit ) );
			}

			$number = $number * $table[ $unit ] / $table[ $shop ];
		}

		return round( $number, 4 );
	}

	/**
	 * Reads a decimal with comma or dot (the field's decimal, else the source's). In auto mode 1,234 and
	 * 1.234 cannot be told apart: they are read as decimals and counted, so the profile can set decimal:
	 * comma or dot.
	 */
	public function decimal( string $value, string $field = '' ): ?float {
		$clean = preg_replace( '/[^\d,.\-]/', '', $value );

		if ( '' === $clean || ! preg_match( '/\d/', $clean ) ) {
			return null;
		}

		$comma = strrpos( $clean, ',' );
		$dot   = strrpos( $clean, '.' );
		$mode  = (string) ( is_array( $this->fields[ $field ] ?? null ) ? ( $this->fields[ $field ]['decimal'] ?? $this->decimal ) : $this->decimal );

		if ( 'auto' === $mode ) {
			if ( false !== $comma && false !== $dot ) {
				$mode = $comma > $dot ? 'comma' : 'dot';
			} elseif ( false !== $comma || false !== $dot ) {
				$sep  = false !== $comma ? ',' : '.';
				$mode = ',' === $sep ? 'comma' : 'dot';

				if ( substr_count( $clean, $sep ) > 1 ) {
					// 1.234.567: a repeated separator can only group thousands.
					$mode = 'comma' === $mode ? 'dot' : 'comma';
				} elseif ( preg_match( '/^-?\d{1,3}[.,]\d{3}$/', $clean ) ) {
					$this->ambiguous[ $field ]['count']      = ( $this->ambiguous[ $field ]['count'] ?? 0 ) + 1;
					$this->ambiguous[ $field ]['examples'][] = $value;
					$this->ambiguous[ $field ]['examples']   = array_slice( array_unique( $this->ambiguous[ $field ]['examples'] ), 0, 3 );
				}
			} else {
				$mode = 'dot';
			}
		}

		$clean = 'comma' === $mode ? str_replace( array( '.', ',' ), array( '', '.' ), $clean ) : str_replace( ',', '', $clean );

		return is_numeric( $clean ) ? (float) $clean : null;
	}

	/**
	 * @param string $value Value from the feed.
	 * @param array  $map   Exact keys first, then patterns, then *.
	 * @return mixed The mapped value, or the original when nothing matches.
	 */
	private static function map( string $value, array $map ) {
		if ( array_key_exists( $value, $map ) ) {
			return $map[ $value ];
		}

		foreach ( $map as $pattern => $result ) {
			if ( '*' !== $pattern && preg_match( '/[*?]/', (string) $pattern ) && fnmatch( (string) $pattern, $value, FNM_CASEFOLD ) ) {
				return $result;
			}
		}

		return array_key_exists( '*', $map ) ? $map['*'] : $value;
	}

	/**
	 * @param mixed $value From the feed or a map.
	 */
	public static function boolean( $value ): ?bool {
		if ( is_bool( $value ) || null === $value ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return $value > 0;
		}

		$value = strtolower( trim( (string) $value ) );

		if ( in_array( $value, array( '1', 'true', 'yes', 'da', 'y', 'in stock', 'instock', 'na zalihi', 'na zalogi' ), true ) ) {
			return true;
		}

		if ( in_array( $value, array( '0', 'false', 'no', 'ne', 'n', 'out of stock', 'outofstock', 'nema', 'ni na zalogi' ), true ) ) {
			return false;
		}

		return is_numeric( $value ) ? (float) $value > 0 : null;
	}

	/**
	 * Plain text: tags (with script and style content) go, the text stays. A < or > that starts no
	 * tag (USB <> USB, struja <8 A) is kept as an entity, so what is left can never be markup.
	 */
	public static function plain( $value ): string {
		$value = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $value ) ?? '';
		$value = preg_replace( '#</?[a-z!][^<>]*>#i', '', $value ) ?? '';

		return trim( preg_replace( '/\s+/u', ' ', str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $value ) ) );
	}
}
