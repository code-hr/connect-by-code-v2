<?php
/**
 * Stock of a source: the one key mapped to "Količina", how it is read and what its values mean.
 *
 * Spec (field stock): a path (quantity, no rules) or {path, mode, rules}.
 *   mode quantity  a number of 0 or more is the quantity (">100", "100+" are 100, decimals are cut);
 *                  a rule gives a special value its meaning: outofstock is a quantity of 0, instock
 *                  and onbackorder are a status without a quantity (none is invented).
 *   mode status    only the rules: a value is instock, outofstock or onbackorder, never a quantity.
 *   rules          [{op, value, status}], op one of OPS. A value that is a number is compared as a
 *                  number (5 = 5,0 = 05; > and < only compare numbers, text never counts as 0); any
 *                  other value as text, without case and with spaces collapsed. "=" with an empty value
 *                  is an empty value or a record without the key. Rules may not give one value two
 *                  statuses (check()), so their order never matters.
 * A value no rule and no quantity covers is unknown: never available (the product is out of stock
 * until a valid value comes), counted in Normalizer::$skipped by why() for the log.
 * An older spec (a value map, fallback keys…) is not one of these: spec() is null and the
 * Normalizer reads it as before, until the mapping is confirmed in the table.
 *
 * Values of a sample (tally(), summary()) show what a key holds before it is mapped.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

final class Stock {

	public const OPS = array( '=', '!=', '>', '>=', '<', '<=' );

	/** Distinct values of a key a sample keeps (summary()). */
	private const DISTINCT = 300;

	/** @return array<string, string> WooCommerce's stock statuses with its own labels. */
	public static function statuses(): array {
		$labels = function_exists( 'wc_get_product_stock_status_options' ) ? wc_get_product_stock_status_options() : array();

		return array(
			'instock'     => (string) ( $labels['instock'] ?? 'instock' ),
			'outofstock'  => (string) ( $labels['outofstock'] ?? 'outofstock' ),
			'onbackorder' => (string) ( $labels['onbackorder'] ?? 'onbackorder' ),
		);
	}

	/**
	 * A stock spec as {path, mode, rules} with its rules prepared once (n: a rule's number, t: its
	 * text), or null when it is an older form.
	 *
	 * @param mixed $spec The field's spec.
	 */
	public static function spec( $spec ): ?array {
		if ( is_string( $spec ) ) {
			$spec = array( 'path' => $spec, 'mode' => 'quantity' );
		}

		if ( ! is_array( $spec ) || ! is_string( $spec['path'] ?? null ) || ! isset( $spec['mode'] ) || array_diff_key( $spec, array_flip( array( 'path', 'mode', 'rules' ) ) ) ) {
			return null;
		}

		$rules = array();

		foreach ( (array) ( $spec['rules'] ?? array() ) as $rule ) {
			$value   = trim( (string) ( $rule['value'] ?? '' ) );
			$rules[] = array(
				'op'     => (string) ( $rule['op'] ?? '=' ),
				'value'  => $value,
				'status' => (string) ( $rule['status'] ?? '' ),
				'n'      => self::number( $value ),
				't'      => self::text( $value ),
			);
		}

		return array(
			'path'  => $spec['path'],
			'mode'  => 'status' === $spec['mode'] ? 'status' : 'quantity',
			'rules' => $rules,
		);
	}

	/**
	 * What a value gives.
	 *
	 * @param array       $spec    spec().
	 * @param string|null $value   The key's value; null when it is empty or the record has no key.
	 * @param string      $decimal The source's decimal separator: auto, comma or dot.
	 * @return array{stock: ?int, status: string} status: instock, outofstock, onbackorder, unknown, or
	 *         '' for a quantity (the shop decides its status by it).
	 */
	public static function read( array $spec, ?string $value, string $decimal = 'auto' ): array {
		$number = null === $value ? null : self::number( $value, $decimal );

		foreach ( $spec['rules'] as $rule ) {
			if ( self::matches( $rule, $value, $number ) ) {
				return 'quantity' === $spec['mode'] && 'outofstock' === $rule['status'] ? array( 'stock' => 0, 'status' => '' ) : array( 'stock' => null, 'status' => $rule['status'] );
			}
		}

		if ( 'quantity' === $spec['mode'] && null !== $value ) {
			$quantity = self::number( (string) preg_replace( '/^\s*(?:>|&gt;|≥)\s*|\s*\+\s*$/u', '', $value ), $decimal );

			if ( null !== $quantity && $quantity >= 0 ) {
				return array( 'stock' => (int) floor( $quantity ), 'status' => '' );
			}
		}

		return array( 'stock' => null, 'status' => 'unknown' );
	}

	/**
	 * The staged stock fields a value gives (Normalizer, Staging::restock()).
	 *
	 * @return array{stock: ?int, in_stock: bool, stock_status: ?string} stock_status null for a quantity.
	 */
	public static function fields( array $spec, ?string $value, string $decimal = 'auto' ): array {
		$read  = self::read( $spec, $value, $decimal );
		$state = '' === $read['status'] ? null : $read['status'];

		return array(
			'stock'        => $read['stock'],
			'in_stock'     => null === $state ? $read['stock'] > 0 : 'instock' === $state,
			'stock_status' => $state,
		);
	}

	/**
	 * Why a value is unknown: missing (no key), empty, negative (a quantity below 0), number (a number
	 * no rule covers) or value (text no rule covers).
	 */
	public static function why( array $spec, ?string $value, bool $present, string $decimal = 'auto' ): string {
		if ( null === $value ) {
			return $present ? 'empty' : 'missing';
		}

		$number = self::number( $value, $decimal );

		if ( null === $number ) {
			return 'value';
		}

		return 'quantity' === $spec['mode'] ? 'negative' : 'number';
	}

	/**
	 * Rules as the form sent them, checked: each one complete, no value with two statuses.
	 *
	 * @param array $rules [{op, value, status}].
	 * @return array{rules: array[], warnings: string[]} The rules as stored, and rules that repeat
	 *         another one with the same status.
	 * @throws \InvalidArgumentException When a rule is incomplete or two rules give a value different statuses.
	 */
	public static function check( array $rules ): array {
		$clean    = array();
		$warnings = array();

		foreach ( array_values( $rules ) as $rule ) {
			$rule = array(
				'op'     => (string) ( $rule['op'] ?? '' ),
				'value'  => mb_substr( trim( (string) ( $rule['value'] ?? '' ) ), 0, 100 ),
				'status' => (string) ( $rule['status'] ?? '' ),
			);

			if ( ! in_array( $rule['op'], self::OPS, true ) ) {
				throw new \InvalidArgumentException( __( 'Zaliha: odaberi operator za svako pravilo.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( ! isset( self::statuses()[ $rule['status'] ] ) ) {
				throw new \InvalidArgumentException( sprintf( self::no_status(), self::rule_text( $rule ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( '' === $rule['value'] && '=' !== $rule['op'] ) {
				throw new \InvalidArgumentException( __( 'Zaliha: prazna vrijednost može se usporediti samo s „=”.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( ! in_array( $rule['op'], array( '=', '!=' ), true ) && null === self::number( $rule['value'] ) ) {
				/* translators: %s: a rule */
				throw new \InvalidArgumentException( sprintf( __( 'Zaliha: pravilo „%s” uspoređuje brojeve, a vrijednost nije broj.', 'connect-by-code' ), self::rule_text( $rule ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$clean[] = $rule;
		}

		$sets = array_map( array( self::class, 'set' ), $clean );

		foreach ( $sets as $i => $a ) {
			foreach ( array_slice( $sets, $i + 1, null, true ) as $j => $b ) {
				if ( ! self::overlap( $a, $b ) ) {
					continue;
				}

				if ( $clean[ $i ]['status'] !== $clean[ $j ]['status'] ) {
					/* translators: 1, 2: rules */
					throw new \InvalidArgumentException( sprintf( __( 'Zaliha: pravila „%1$s” i „%2$s” daju istoj vrijednosti različit status. Promijeni jedno od njih.', 'connect-by-code' ), self::rule_text( $clean[ $i ] ), self::rule_text( $clean[ $j ] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				/* translators: 1, 2: rules */
				$warnings[] = sprintf( __( 'Pravila „%1$s” i „%2$s” djelomično pokrivaju iste vrijednosti (isti status).', 'connect-by-code' ), self::rule_text( $clean[ $i ] ), self::rule_text( $clean[ $j ] ) );
			}
		}

		return array( 'rules' => $clean, 'warnings' => $warnings );
	}

	/**
	 * Values of the sample that the spec does not cover (they would be unknown).
	 *
	 * @param array      $spec    spec().
	 * @param array|null $summary summary() of its key; null when the sample did not count it.
	 * @return array<string, int> Value ('' for empty or missing) => records.
	 */
	public static function open( array $spec, ?array $summary, string $decimal = 'auto' ): array {
		$open = array();

		if ( null === $summary ) {
			return $open;
		}

		$values = 'quantity' === $spec['mode'] ? $summary['special'] : $summary['values'];

		foreach ( $values as $value => $count ) {
			if ( 'unknown' === self::read( $spec, (string) $value, $decimal )['status'] ) {
				$open[ (string) $value ] = $count;
			}
		}

		$empty = $summary['empty'] + $summary['missing'];

		if ( $empty && 'unknown' === self::read( $spec, null, $decimal )['status'] ) {
			$open[''] = $empty;
		}

		return $open;
	}

	/**
	 * What the source's records of a key give by the spec, as the sample counted them (summary()):
	 * records, instock, outofstock, onbackorder, unknown (a quantity above 0 is in stock, 0 out of
	 * stock, as WooCommerce has it). Exact while every value was counted one by one; values left out
	 * of the list count by their kind (zero, above zero) when no rule tells such numbers apart,
	 * otherwise the counts are not exact (exact false). Statistics of the source, not of the shop.
	 *
	 * @param array $spec    spec().
	 * @param array $summary summary() of its key.
	 * @return array{records: int, instock: int, outofstock: int, onbackorder: int, unknown: int, exact: bool}
	 */
	public static function outcome( array $spec, array $summary, string $decimal = 'auto' ): array {
		$out  = array( 'records' => (int) $summary['records'], 'instock' => 0, 'outofstock' => 0, 'onbackorder' => 0, 'unknown' => 0, 'exact' => true );
		$seen = array( 'zero' => 0, 'positive' => 0, 'negative' => 0 );
		$add  = static function ( ?string $value, int $count ) use ( &$out, $spec, $decimal ): void {
			$read = self::read( $spec, $value, $decimal );

			$out[ '' === $read['status'] ? ( $read['stock'] > 0 ? 'instock' : 'outofstock' ) : $read['status'] ] += $count;
		};

		$add( null, $summary['empty'] + $summary['missing'] );
		$rest = $summary['records'] - $summary['empty'] - $summary['missing'];
		$text = $rest - (int) $summary['numbers'];

		foreach ( $summary['values'] as $value => $count ) {
			$add( (string) $value, $count );
			$rest  -= $count;
			$number = self::number( (string) $value, $decimal );

			if ( null === $number ) {
				$text -= $count;
			} else {
				$seen[ $number > 0 ? 'positive' : ( $number < 0 ? 'negative' : 'zero' ) ] += $count;
			}
		}

		if ( $rest > 0 ) {
			// The numbers left out of the list (more than DISTINCT values) by sign; text left out cannot be counted.
			$zero     = isset( $summary['zero'] ) ? $summary['zero'] - $seen['zero'] : -1;
			$positive = isset( $summary['positive'] ) ? $summary['positive'] - $seen['positive'] : -1;
			$negative = (int) ( $summary['negative'] ?? 0 ) - $seen['negative'];
			// A rule on a number other than 0 tells the numbers of that sign apart: those left out cannot be counted.
			$apart = static fn( int $sign ) => (bool) array_filter( $spec['rules'], static fn( $r ) => null !== $r['n'] && 0.0 !== (float) $r['n'] && ( $r['n'] > 0 ) === ( $sign > 0 ) );

			if ( $zero < 0 || $positive < 0 || $negative < 0 || $text > 0 || $zero + $positive + $negative !== $rest || ( $positive && $apart( 1 ) ) || ( $negative && $apart( -1 ) ) ) {
				$out['exact'] = false;
			} else {
				$add( '0', $zero );
				$add( '1', $positive );
				$add( '-1', $negative );
			}
		}

		return $out;
	}

	/**
	 * Counts the values of a record's keys (Node_Interface::leaves()) into $tally.
	 *
	 * @param array $tally By path: records with the key, empty, numbers, min, max, negative, values
	 *                     (distinct, with counts, at most DISTINCT, none over 100 bytes), special
	 *                     (not a quantity: a negative number or text), more (values were left out),
	 *                     zero and positive (numbers 0 and above 0, every one: outcome()).
	 */
	public static function tally( array &$tally, array $leaves, string $decimal = 'auto' ): void {
		$seen = array();

		foreach ( $leaves as $leaf ) {
			$pairs = array( $leaf['path'] => $leaf['text'] );

			foreach ( $leaf['attrs'] as $name => $value ) {
				$pairs[ $leaf['path'] . '/@' . $name ] = $value;
			}

			foreach ( $pairs as $path => $value ) {
				// A key repeated in a record (a list) counts once, by its first value.
				if ( isset( $seen[ $path ] ) ) {
					continue;
				}

				$seen[ $path ] = true;
				$value         = trim( (string) $value );
				$t             = &$tally[ $path ];
				$t           ??= array( 'records' => 0, 'empty' => 0, 'numbers' => 0, 'min' => null, 'max' => null, 'negative' => 0, 'zero' => 0, 'positive' => 0, 'values' => array(), 'special' => array(), 'more' => false );

				++$t['records'];

				if ( '' === $value ) {
					++$t['empty'];
					unset( $t );
					continue;
				}

				$number = self::number( $value, $decimal );

				if ( null !== $number ) {
					++$t['numbers'];
					$t['min']       = null === $t['min'] ? $number : min( $t['min'], $number );
					$t['max']       = null === $t['max'] ? $number : max( $t['max'], $number );
					$t['negative'] += $number < 0 ? 1 : 0;
					$t['zero']     += 0.0 === $number ? 1 : 0;
					$t['positive'] += $number > 0 ? 1 : 0;
				}

				foreach ( null !== $number && $number >= 0 ? array( 'values' ) : array( 'values', 'special' ) as $list ) {
					if ( isset( $t[ $list ][ $value ] ) ) {
						++$t[ $list ][ $value ];
					} elseif ( count( $t[ $list ] ) < self::DISTINCT && strlen( $value ) <= 100 ) {
						$t[ $list ][ $value ] = 1;
					} else {
						$t['more'] = true;
					}
				}

				unset( $t );
			}
		}
	}

	/**
	 * A key's values for the form: what tally() counted, with the records without the key.
	 * A key of text with more distinct values than DISTINCT (a name, a description) keeps only
	 * its counts.
	 *
	 * @return array{records: int, empty: int, missing: int, numbers: int, min: ?float, max: ?float, negative: int, values: array<string, int>, special: array<string, int>, more: bool}
	 */
	public static function summary( array $tally, int $records ): array {
		arsort( $tally['values'] );
		arsort( $tally['special'] );

		if ( $tally['more'] && ! $tally['numbers'] ) {
			$tally['values']  = array();
			$tally['special'] = array();
		}

		return array_merge( $tally, array( 'missing' => max( 0, $records - $tally['records'] ), 'records' => $records ) );
	}

	/**
	 * The rules a status of a key starts with: one per value (at most 20), its status only for the
	 * usual words of availability (da, ne, in stock…; Normalizer::boolean()), never for a number or
	 * a code; a key of many numbers gets "> 0" and "<= 0". The user chooses what is left.
	 *
	 * @param array $summary summary().
	 * @return array[] op, value, status ('' to choose).
	 */
	public static function suggest( array $summary ): array {
		$values = $summary['values'];

		if ( count( $values ) > 20 || $summary['more'] ) {
			return $summary['numbers'] && ! $summary['special'] ? array( array( 'op' => '>', 'value' => '0', 'status' => '' ), array( 'op' => '<=', 'value' => '0', 'status' => '' ) ) : array();
		}

		$out = array();

		foreach ( array_keys( $values ) as $value ) {
			$word  = null === self::number( (string) $value ) ? Normalizer::boolean( (string) $value ) : null;
			$out[] = array( 'op' => '=', 'value' => (string) $value, 'status' => null === $word ? '' : ( $word ? 'instock' : 'outofstock' ) );
		}

		if ( $out && $summary['empty'] + $summary['missing'] ) {
			$out[] = array( 'op' => '=', 'value' => '', 'status' => '' );
		}

		return $out;
	}

	/**
	 * A number with comma or dot (a separator repeated, or both of them, group thousands); null for
	 * anything else, so text is never taken for a number.
	 */
	public static function number( string $value, string $decimal = 'auto' ): ?float {
		$value = str_replace( array( ' ', "\u{00A0}" ), '', trim( $value ) );

		if ( ! preg_match( '/^[+-]?\d[\d.,]*$/', $value ) || preg_match( '/[.,]$/', $value ) ) {
			return null;
		}

		$comma = strrpos( $value, ',' );
		$dot   = strrpos( $value, '.' );

		if ( false !== $comma && false !== $dot ) {
			$point = $comma > $dot ? ',' : '.';
		} elseif ( false !== $comma || false !== $dot ) {
			$sep   = false !== $comma ? ',' : '.';
			$point = substr_count( $value, $sep ) > 1 || ( 'comma' === $decimal && '.' === $sep ) || ( 'dot' === $decimal && ',' === $sep ) ? '' : $sep;
		} else {
			$point = '';
		}

		$value = str_replace( array( ',', '.' ), '', '' === $point ? $value : str_replace( $point, '#', str_replace( ',' === $point ? '.' : ',', '', $value ) ) );
		$value = str_replace( '#', '.', $value );

		return is_numeric( $value ) ? (float) $value : null;
	}

	/** A rule as the user reads it: "< 0 → Nema na zalihi"; an empty value is "(prazno)". */
	/** The sentence for a rule without a status (%s: rule_text()); the form says it before sending (field-map.js). */
	public static function no_status(): string {
		/* translators: %s: a rule */
		return __( 'Zaliha: odaberi WooCommerce status za pravilo „%s”.', 'connect-by-code' );
	}

	public static function rule_text( array $rule ): string {
		return trim( $rule['op'] . ' ' . ( '' === $rule['value'] ? __( '(prazno)', 'connect-by-code' ) : $rule['value'] ) ) . ' → ' . ( self::statuses()[ $rule['status'] ] ?? $rule['status'] );
	}

	private static function text( string $value ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $value ) ) );
	}

	/**
	 * @param array      $rule   A prepared rule.
	 * @param float|null $number The value as a number, when it is one.
	 */
	private static function matches( array $rule, ?string $value, ?float $number ): bool {
		if ( '' === $rule['value'] ) {
			return null === $value;
		}

		if ( null === $value ) {
			return false;
		}

		if ( '=' === $rule['op'] || '!=' === $rule['op'] ) {
			$same = null !== $rule['n'] && null !== $number ? $rule['n'] === $number : $rule['t'] === self::text( $value );

			return ( '=' === $rule['op'] ) === $same;
		}

		if ( null === $rule['n'] || null === $number ) {
			return false;
		}

		return match ( $rule['op'] ) {
			'>'     => $number > $rule['n'],
			'>='    => $number >= $rule['n'],
			'<'     => $number < $rule['n'],
			default => $number <= $rule['n'],
		};
	}

	/**
	 * The values a rule covers: empty; a number (point) or a text; every value but one (not); or
	 * numbers between lo and hi.
	 */
	private static function set( array $rule ): array {
		$n = self::number( $rule['value'] );

		if ( '' === $rule['value'] ) {
			return array( 'kind' => 'empty' );
		}

		if ( '!=' === $rule['op'] ) {
			return array( 'kind' => 'not', 'n' => $n, 't' => self::text( $rule['value'] ) );
		}

		if ( '=' === $rule['op'] ) {
			return null === $n ? array( 'kind' => 'text', 't' => self::text( $rule['value'] ) ) : array( 'kind' => 'range', 'lo' => $n, 'li' => true, 'hi' => $n, 'hi_in' => true );
		}

		return match ( $rule['op'] ) {
			'>'     => array( 'kind' => 'range', 'lo' => $n, 'li' => false, 'hi' => INF, 'hi_in' => false ),
			'>='    => array( 'kind' => 'range', 'lo' => $n, 'li' => true, 'hi' => INF, 'hi_in' => false ),
			'<'     => array( 'kind' => 'range', 'lo' => -INF, 'li' => false, 'hi' => $n, 'hi_in' => false ),
			default => array( 'kind' => 'range', 'lo' => -INF, 'li' => false, 'hi' => $n, 'hi_in' => true ),
		};
	}

	/** Whether some value is in both sets. */
	private static function overlap( array $a, array $b ): bool {
		if ( 'empty' === $a['kind'] || 'empty' === $b['kind'] ) {
			return $a['kind'] === $b['kind'];
		}

		if ( 'not' === $b['kind'] ) {
			[ $a, $b ] = array( $b, $a );
		}

		if ( 'not' === $a['kind'] ) {
			// Every value but one: apart from only that one value.
			if ( 'text' === $b['kind'] ) {
				return $b['t'] !== $a['t'];
			}

			return ! ( 'range' === $b['kind'] && null !== $a['n'] && $b['lo'] === $a['n'] && $b['hi'] === $a['n'] );
		}

		if ( 'text' === $a['kind'] || 'text' === $b['kind'] ) {
			return $a['kind'] === $b['kind'] && $a['t'] === $b['t'];
		}

		$lo = max( $a['lo'], $b['lo'] );
		$hi = min( $a['hi'], $b['hi'] );

		if ( $lo < $hi ) {
			return true;
		}

		// One point: both include it.
		$in = static fn( array $s, float $x ) => $x > $s['lo'] && $x < $s['hi'] || ( $x === $s['lo'] && $s['li'] ) || ( $x === $s['hi'] && $s['hi_in'] );

		return $lo === $hi && $in( $a, $lo ) && $in( $b, $lo );
	}
}
