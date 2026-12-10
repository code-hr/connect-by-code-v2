<?php
/**
 * Turns one record into the normalized fields a source maps:
 * sku, ean, name, description, brand, category_path[], cost, msrp, stock, in_stock, images[], attributes{},
 * weight, length, width, height (in the shop's units).
 * The fields and how each is read (its type) come from Profile::targets(); what a type means for
 * a field (VAT of msrp, stock levels, units) stays here.
 *
 * A field spec is a path, a list of specs, or an object:
 *   path | paths   where the value is
 *   first          lists only: take the first of the paths that has values (a fallback)
 *   map            {"value": result, "Dovoljno*": true, "*": false}; keys may use * and ?
 *   unknown        values that mean "not known" (stock: -1 and text are unknown anyway, other negatives are 0)
 *   prefix         literal or path (/items/@baseURLForPictures) put before relative URLs
 *   template       "https://x/{value}?sci={sci}" with profile variables
 *   split          separator for category levels, e.g. " - "
 *   vat_included   cost includes VAT; vat_rate is a number or a path (also per source)
 *
 * msrp follows the source's msrp_vat_included (true or false). Without it msrp is not stored.
 *   suffix         sku only: a spec whose value is appended, e.g. {"path": "@isKit", "map": {"true": "#kit", "*": ""}}
 *   name, value    attributes only: paths to the pair inside the repeated element
 *   unit           attributes {path, label, unit} and sizes {path, unit}: the path of the value's unit;
 *                  an attribute reads "2 year", a size is converted to the shop's unit (g, kg, lb, oz;
 *                  mm, cm, m, in, yd). An unknown unit leaves the number as it is (Normalizer::$units).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Node_Interface;

defined( 'ABSPATH' ) || exit;

class Normalizer {

	/** @var array<string, array{count: int, examples: string[]}> Ambiguous decimals by field. */
	public array $ambiguous = array();

	/** @var array<string, array<string, true>> Units a size could not be converted from, by field. */
	public array $units = array();

	/** Factors to a base unit (kg, m) of weights and of lengths. */
	private const UNITS = array(
		'weight'    => array(
			'g'   => 0.001,
			'kg'  => 1,
			'lb'  => 0.45359237,
			'lbs' => 0.45359237,
			'oz'  => 0.028349523125,
		),
		'dimension' => array(
			'mm' => 0.001,
			'cm' => 0.01,
			'm'  => 1,
			'in' => 0.0254,
			'yd' => 0.9144,
		),
	);

	/** Set when msrp is mapped but the source does not say whether it includes VAT. */
	public bool $msrp_vat_unknown = false;

	private array $fields;

	/** @var array<string, string> Type of each field (Profile::targets()). */
	private array $types;

	private string $decimal;
	private ?bool $msrp_vat;

	/** @var float|string VAT rate in percent, or a path to it. */
	private $vat_rate;

	public function __construct( array $source, private Profile $profile ) {
		$this->fields   = $source['fields'];
		$this->types    = array_map( static fn( $t ) => $t['type'], Profile::targets() );
		$this->decimal  = $source['decimal'];
		$this->msrp_vat = $source['msrp_vat'] ?? null;
		$this->vat_rate = $source['vat_rate'] ?? 25;
	}

	/**
	 * @return string[] Fields this source writes, so it never wipes what another source wrote.
	 */
	public function mapped(): array {
		$fields = array_keys( $this->fields );

		if ( in_array( 'stock', $fields, true ) && ! in_array( 'in_stock', $fields, true ) ) {
			$fields[] = 'in_stock';
		}

		return $fields;
	}

	/**
	 * @return array|null Null when the record has no sku.
	 */
	public function normalize( Node_Interface $node ): ?array {
		$sku = $this->text( $node, 'sku' );

		if ( '' === $sku ) {
			return null;
		}

		if ( isset( $this->fields['sku']['suffix'] ) ) {
			$sku .= (string) ( $this->raw( $node, $this->fields['sku']['suffix'] )[0] ?? '' );
		}

		$out = array( 'sku' => mb_substr( $sku, 0, 191 ) );

		foreach ( $this->fields as $field => $spec ) {
			switch ( $this->types[ $field ] ?? 'text' ) {
				case 'id':
					break;
				case 'gtin':
					$ean           = preg_replace( '/\D/', '', $this->text( $node, $field ) );
					$out[ $field ] = in_array( strlen( $ean ), array( 8, 12, 13, 14 ), true ) ? $ean : '';
					break;
				case 'html':
					$out[ $field ] = $this->text( $node, $field );
					break;
				case 'price':
					$out[ $field ] = $this->number( $node, $field );
					break;
				case 'quantity':
					$out[ $field ] = $this->stock( $node );
					break;
				case 'availability':
					$out[ $field ] = self::boolean( $this->raw( $node, $spec )[0] ?? null );
					break;
				case 'urls':
					$out[ $field ] = $this->images( $node );
					break;
				case 'levels':
					$out[ $field ] = array_values( array_filter( array_map( array( self::class, 'plain' ), $this->raw( $node, $spec, true ) ) ) );
					break;
				case 'pairs':
					$out[ $field ] = $this->attributes( $node, $spec );
					break;
				case 'weight':
				case 'dimension':
					$out[ $field ] = $this->size( $node, $field, $spec );
					break;
				default:
					$out[ $field ] = self::plain( $this->text( $node, $field ) );
			}
		}

		if ( in_array( 'stock', array_keys( $this->fields ), true ) && null === ( $out['in_stock'] ?? null ) ) {
			$out['in_stock'] = null === $out['stock'] ? null : $out['stock'] > 0;
		}

		return $out;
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
	 * Values of a spec after map, unknown, prefix, template and split.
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
			array_push( $values, ...$node->values( (string) $path ) );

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

			if ( isset( $spec['prefix'] ) && '' !== $value && ! preg_match( '#^https?://#i', $value ) ) {
				$prefix = (string) $spec['prefix'];
				$prefix = preg_match( '#^[/@]#', $prefix ) ? (string) ( $node->values( $prefix )[0] ?? '' ) : $prefix;
				$value  = '' === $prefix ? $value : rtrim( $prefix, '/' ) . '/' . ltrim( $value, '/' );
			}

			if ( isset( $spec['template'] ) ) {
				$value = $this->profile->expand( str_replace( '{value}', $value, (string) $spec['template'] ) );
			}

			if ( isset( $spec['split'] ) && '' !== (string) $spec['split'] ) {
				array_push( $out, ...array_map( 'trim', explode( (string) $spec['split'], $value ) ) );
				continue;
			}

			$out[] = $value;
		}

		return $out;
	}

	private function text( Node_Interface $node, string $field ): string {
		$value = $this->raw( $node, $this->fields[ $field ] ?? array() )[0] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	private function number( Node_Interface $node, string $field ): ?float {
		$spec  = $this->fields[ $field ];
		$value = $this->raw( $node, $spec )[0] ?? null;

		if ( null === $value ) {
			return null;
		}

		$number = is_string( $value ) ? $this->decimal( $value, $field ) : ( is_numeric( $value ) ? (float) $value : null );

		if ( 'msrp' === $field && null === $this->msrp_vat ) {
			$this->msrp_vat_unknown = true;

			return null;
		}

		$vat = 'msrp' === $field ? $this->msrp_vat : ( is_array( $spec ) && ! empty( $spec['vat_included'] ) );

		if ( null !== $number && $vat ) {
			$rate   = is_array( $spec ) && isset( $spec['vat_rate'] ) ? $spec['vat_rate'] : $this->vat_rate;
			$rate   = is_string( $rate ) && ! is_numeric( $rate ) ? $this->decimal( (string) ( $node->values( $rate )[0] ?? '' ), $field ) : (float) $rate;
			$number = $number / ( 1 + (float) $rate / 100 );
		}

		return null === $number ? null : round( $number, 4 );
	}

	/**
	 * A quantity, or null when the feed does not say how many: -1, text, unknown values. Other
	 * negative numbers are sold-out reservations (Microline -2…-500 "Nije na putu"), so 0.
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

	private function images( Node_Interface $node ): array {
		$urls = array();

		foreach ( $this->raw( $node, $this->fields['images'], true ) as $url ) {
			$url = str_replace( ' ', '%20', trim( (string) $url ) );

			if ( preg_match( '#^https?://[^\s]+$#i', $url ) ) {
				$urls[ $url ] = true;
			}
		}

		return array_keys( $urls );
	}

	/**
	 * @param mixed $spec {path, name, value}, {path, label} (one field under a fixed name), or a list of them.
	 */
	private function attributes( Node_Interface $node, $spec ): array {
		$specs = is_array( $spec ) && array_is_list( $spec ) ? $spec : array( $spec );
		$pairs = array();

		foreach ( $specs as $item ) {
			$item  = is_string( $item ) ? array( 'path' => $item ) : (array) $item;
			$value = trim( (string) ( $node->values( (string) ( $item['path'] ?? '' ) )[0] ?? '' ) );
			$unit  = '' !== $value && isset( $item['unit'] ) ? trim( (string) ( $node->values( (string) $item['unit'] )[0] ?? '' ) ) : '';
			$found = isset( $item['label'] )
				? array( (string) $item['label'] => trim( $value . ' ' . $unit ) )
				: $node->pairs( (string) ( $item['path'] ?? '' ), (string) ( $item['name'] ?? '@name' ), (string) ( $item['value'] ?? '.' ) );

			foreach ( $found as $name => $value ) {
				$name = self::plain( (string) $name );

				if ( '' !== $name && '' !== trim( $value ) ) {
					$pairs[ $name ] = trim( $value );
				}
			}
		}

		return $pairs;
	}

	/**
	 * A weight or length in the shop's unit (woocommerce_weight_unit, woocommerce_dimension_unit),
	 * converted from the unit beside it; without a unit the number is taken as it is.
	 *
	 * @param mixed $spec A path or {path, unit}.
	 */
	private function size( Node_Interface $node, string $field, $spec ): ?float {
		$value  = $this->raw( $node, $spec )[0] ?? null;
		$number = is_string( $value ) ? $this->decimal( $value, $field ) : ( is_numeric( $value ) ? (float) $value : null );

		if ( null === $number ) {
			return null;
		}

		$kind  = $this->types[ $field ];
		$table = self::UNITS[ $kind ];
		$shop  = strtolower( (string) get_option( 'weight' === $kind ? 'woocommerce_weight_unit' : 'woocommerce_dimension_unit', 'weight' === $kind ? 'kg' : 'cm' ) );
		$unit  = is_array( $spec ) && isset( $spec['unit'] ) ? strtolower( trim( (string) ( $node->values( (string) $spec['unit'] )[0] ?? '' ), " .\t" ) ) : '';

		if ( '' !== $unit && $unit !== $shop ) {
			if ( isset( $table[ $unit ], $table[ $shop ] ) ) {
				$number = $number * $table[ $unit ] / $table[ $shop ];
			} else {
				$this->units[ $field ][ $unit ] = true;
			}
		}

		return round( $number, 4 );
	}

	/**
	 * Reads a decimal with comma or dot. In auto mode 1,234 and 1.234 cannot be told apart: they are
	 * read as decimals and counted, so the profile can set decimal: comma or dot.
	 */
	public function decimal( string $value, string $field = '' ): ?float {
		$clean = preg_replace( '/[^\d,.\-]/', '', $value );

		if ( '' === $clean || ! preg_match( '/\d/', $clean ) ) {
			return null;
		}

		$comma = strrpos( $clean, ',' );
		$dot   = strrpos( $clean, '.' );
		$mode  = $this->decimal;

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
	private static function boolean( $value ): ?bool {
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

	private static function plain( $value ): string {
		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) );
	}
}
