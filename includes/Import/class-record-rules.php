<?php
/**
 * Rules of one mapping (a field spec's "records"; a stock spec's "rules" are Stock's): which of a product's records give the field's value.
 * The same for every supplier, format and transport, a template's or one's own; no code of the user
 * is ever run (no expressions, only the choices below).
 *
 *   filter  {match: all|any, when: [{key, op, value}]}: a record passes when all (any) conditions hold
 *   group   {keys: [...], empty: keep|skip}: records with the same values of the keys (exact text, in
 *           order) form a group; a record without a value of a key is its own group (keep) or left out (skip)
 *   sort    [{key, type: text|number|product, by, dir: asc|desc}]: product sorts by key × by
 *   select  {mode: all|first|last|first_n|group_first|group_first_n, n}
 *   unique  a list keeps each value once, in the selected order
 *
 * The order (docs/SUPPLIERS.md, Pravila obrade zapisa): the product's records (the main sku, or the
 * records a link reaches) → filter → group → sort → select → values → the field's normalization →
 * unique. A filter only decides which records give this mapping; another mapping of the same key, the
 * identity, links and the other fields read every record as before.
 *
 * A record's value of a key is its first value (Node values(), trimmed); missing (no such key) and
 * empty are told apart: a comparison never holds for a missing key, not even a negated one (empty
 * and not_empty are for that); an empty value is text like any other. Text compares without case
 * (as skus), never as a number: 007 stays 007. A number is read strictly (12, -3, 4.5, 4,5; no units,
 * no thousands): one that is not a number fails every numeric condition and sorts after every valid
 * number, as a missing or empty one does, in either direction. Ties end on the whole candidate's
 * JSON, so the result is the same whatever the order of the records.
 *
 * A candidate is [value, values of the group and sort keys...] (Normalizer): the field's value of
 * that record as the normalization reads it (null: none), then what grouping and sorting need.
 * keep() gives the selected candidates in order; it is the same for any split of the candidates
 * (keep( A + B ) = keep( keep( A ) + keep( B ) )), so rows of one product read in different batches
 * or tasks, and records several linked keys reach, keep only what can still be selected.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Record_Rules {

	public const TEXT    = array( 'eq', 'ne', 'contains', 'not_contains', 'starts', 'ends' );
	public const NUMBER  = array( 'gt', 'gte', 'lt', 'lte', 'num_eq', 'num_ne' );
	public const PRESENT = array( 'empty', 'not_empty' );
	public const LIST    = array( 'in', 'not_in' );
	public const MODES   = array( 'all', 'first', 'last', 'first_n', 'group_first', 'group_first_n' );
	public const SORTS   = array( 'text', 'number', 'product' );

	/**
	 * Fields whose mapping takes no rules: the identity (the sku is never filtered), the stock (its
	 * own block), the categories (their step), attribute pairs and fields no longer offered.
	 */
	public const NOT = array( 'sku', 'stock', 'in_stock', 'category_path', 'category_label', 'attributes', 'images', 'msrp', 'currency' );

	/** Bounds of a mapping's rules (a safety limit, not a design one). */
	public const MAX_CONDITIONS = 20;
	public const MAX_KEYS       = 10;
	public const MAX_N          = 1000;

	/**
	 * Rules as the profile keeps them, checked: only what they can be, unknown parts refused; an
	 * empty part goes, so no rules at all is array().
	 *
	 * @param mixed    $rules The spec's rules.
	 * @param string[] $keys  The source's keys, or none: any key (the profile without its downloads).
	 * @param bool     $multi The field takes more than one value: unique may be set.
	 * @throws \InvalidArgumentException With what is wrong.
	 */
	public static function check( $rules, array $keys = array(), bool $multi = true ): array {
		if ( ! is_array( $rules ) ) {
			self::fail( __( 'pravila obrade nisu ispravna', 'connect-by-code' ) );
		}

		$unknown = array_diff( array_keys( $rules ), array( 'filter', 'group', 'sort', 'select', 'unique' ) );

		if ( $unknown ) {
			/* translators: %s: names of parts */
			self::fail( sprintf( __( 'nepoznati dijelovi pravila obrade: %s', 'connect-by-code' ), implode( ', ', $unknown ) ) );
		}

		$key = static function ( $value ) use ( $keys ): string {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';

			if ( '' === $value || ( $keys && ! in_array( $value, $keys, true ) ) ) {
				/* translators: %s: a key */
				self::fail( sprintf( __( 'ključ „%s” ne postoji u izvoru', 'connect-by-code' ), '' === $value ? '—' : $value ) );
			}

			return $value;
		};
		$out = array();

		$filter = (array) ( $rules['filter'] ?? array() );
		$when   = array();

		foreach ( array_values( (array) ( $filter['when'] ?? array() ) ) as $c ) {
			$c  = (array) $c;
			$op = (string) ( $c['op'] ?? '' );

			if ( ! in_array( $op, array_merge( self::TEXT, self::NUMBER, self::PRESENT, self::LIST ), true ) ) {
				/* translators: %s: an operator */
				self::fail( sprintf( __( 'nepodržan operator filtriranja „%s”', 'connect-by-code' ), $op ) );
			}

			$one = array( 'key' => $key( $c['key'] ?? '' ), 'op' => $op );

			if ( in_array( $op, self::LIST, true ) ) {
				$list = array_values( array_unique( array_filter( array_map( static fn( $v ) => is_scalar( $v ) ? trim( (string) $v ) : '', (array) ( $c['value'] ?? array() ) ), 'strlen' ) ) );

				if ( ! $list ) {
					self::fail( __( 'uvjet „jedna od” ili „nijedna od” treba barem jednu vrijednost', 'connect-by-code' ) );
				}

				$one['value'] = $list;
			} elseif ( ! in_array( $op, self::PRESENT, true ) ) {
				$value = is_scalar( $c['value'] ?? null ) ? (string) $c['value'] : '';

				if ( in_array( $op, self::NUMBER, true ) && null === self::number( $value ) ) {
					/* translators: %s: the value */
					self::fail( sprintf( __( 'brojčani uvjet treba broj, a ne „%s”', 'connect-by-code' ), $value ) );
				}

				$one['value'] = $value;
			}

			$when[] = $one;
		}

		if ( count( $when ) > self::MAX_CONDITIONS ) {
			/* translators: %d: most conditions */
			self::fail( sprintf( __( 'najviše %d uvjeta filtriranja', 'connect-by-code' ), self::MAX_CONDITIONS ) );
		}

		if ( $when ) {
			$out['filter'] = array(
				'match' => 'any' === ( $filter['match'] ?? 'all' ) ? 'any' : 'all',
				'when'  => $when,
			);
		}

		$group = (array) ( $rules['group'] ?? array() );
		$by    = array_values( array_unique( array_map( $key, array_values( (array) ( $group['keys'] ?? array() ) ) ) ) );

		if ( count( $by ) > self::MAX_KEYS ) {
			/* translators: %d: most keys */
			self::fail( sprintf( __( 'najviše %d ključeva grupiranja', 'connect-by-code' ), self::MAX_KEYS ) );
		}

		if ( $by ) {
			$out['group'] = array(
				'keys'  => $by,
				'empty' => 'skip' === ( $group['empty'] ?? 'keep' ) ? 'skip' : 'keep',
			);
		}

		$sort = array();

		foreach ( array_values( (array) ( $rules['sort'] ?? array() ) ) as $s ) {
			$s    = (array) $s;
			$type = (string) ( $s['type'] ?? 'text' );

			if ( ! in_array( $type, self::SORTS, true ) ) {
				/* translators: %s: a kind of sorting */
				self::fail( sprintf( __( 'nepodržana vrsta sortiranja „%s”', 'connect-by-code' ), $type ) );
			}

			$one = array( 'key' => $key( $s['key'] ?? '' ), 'type' => $type );

			if ( 'product' === $type ) {
				$one['by'] = $key( $s['by'] ?? '' );
			}

			$one['dir'] = 'desc' === ( $s['dir'] ?? 'asc' ) ? 'desc' : 'asc';
			$sort[]     = $one;
		}

		if ( count( $sort ) > self::MAX_KEYS ) {
			/* translators: %d: most criteria */
			self::fail( sprintf( __( 'najviše %d kriterija sortiranja', 'connect-by-code' ), self::MAX_KEYS ) );
		}

		if ( $sort ) {
			$out['sort'] = $sort;
		}

		$select = (array) ( $rules['select'] ?? array() );
		$mode   = (string) ( $select['mode'] ?? 'all' );

		if ( ! in_array( $mode, self::MODES, true ) ) {
			/* translators: %s: a way of selecting */
			self::fail( sprintf( __( 'nepodržan odabir zapisa „%s”', 'connect-by-code' ), $mode ) );
		}

		if ( str_starts_with( $mode, 'group_' ) && ! $by ) {
			self::fail( __( 'odabir iz svake grupe treba grupiranje', 'connect-by-code' ) );
		}

		// "First" means something only in an order the user set: never one record at random.
		if ( 'all' !== $mode && ! $sort ) {
			self::fail( __( 'odabir prvog, posljednjeg ili prvih N zapisa treba barem jedan kriterij sortiranja', 'connect-by-code' ) );
		}

		if ( 'all' !== $mode ) {
			$out['select'] = array( 'mode' => $mode );

			if ( str_ends_with( $mode, '_n' ) ) {
				$n = $select['n'] ?? null;

				if ( ! is_numeric( $n ) || (int) $n != $n || (int) $n < 1 || (int) $n > self::MAX_N ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- a whole number, whatever its type.
					/* translators: %d: the largest N */
					self::fail( sprintf( __( 'broj zapisa N mora biti cijeli broj od 1 do %d', 'connect-by-code' ), self::MAX_N ) );
				}

				$out['select']['n'] = (int) $n;
			}
		}

		if ( isset( $rules['unique'] ) ) {
			if ( ! $multi && ! empty( $rules['unique'] ) ) {
				self::fail( __( 'uklanjanje duplikata vrijedi samo za polja s više vrijednosti', 'connect-by-code' ) );
			}

			if ( $multi ) {
				$out['unique'] = (bool) $rules['unique'];
			}
		}

		// Unique alone (lists keep each value once anyway) is no rule.
		return array( 'unique' => true ) === $out ? array() : $out;
	}

	/** Whether a field takes more than one value (a list: unique applies), from its target (Profile::targets()). */
	public static function multi( array $target ): bool {
		return ! empty( $target['gather'] ) || 'tags' === ( $target['type'] ?? '' );
	}

	/** @return string[] The keys a candidate keeps besides its value: grouping's, then sorting's, each once. */
	public static function keys( array $rules ): array {
		$keys = (array) ( $rules['group']['keys'] ?? array() );

		foreach ( (array) ( $rules['sort'] ?? array() ) as $s ) {
			$keys[] = $s['key'];

			if ( 'product' === $s['type'] ) {
				$keys[] = $s['by'];
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * A record's value of a key: its first value, '' when the key is there without one, null when
	 * the record has no such key.
	 *
	 * @param \ConnectByCode\Reader\Node_Interface $node The record.
	 */
	public static function value( $node, string $key ): ?string {
		$values = $node->values( $key );

		if ( $values ) {
			return (string) $values[0];
		}

		return $node->has( $key ) ? '' : null;
	}

	/**
	 * Whether a record gives this mapping (the filter).
	 *
	 * @param \ConnectByCode\Reader\Node_Interface $node The record.
	 */
	public static function passes( array $rules, $node ): bool {
		$when = (array) ( $rules['filter']['when'] ?? array() );

		if ( ! $when ) {
			return true;
		}

		$any = 'any' === $rules['filter']['match'];

		foreach ( $when as $c ) {
			$hit = self::holds( $c, self::value( $node, $c['key'] ) );

			if ( $hit === $any ) {
				return $any;
			}
		}

		return ! $any;
	}

	/** Whether one condition holds for a value (null: the key is missing). */
	public static function holds( array $c, ?string $value ): bool {
		$op = $c['op'];

		if ( 'empty' === $op || 'not_empty' === $op ) {
			return ( null === $value || '' === $value ) === ( 'empty' === $op );
		}

		if ( null === $value ) {
			return false;
		}

		if ( in_array( $op, self::NUMBER, true ) ) {
			$a = self::number( $value );
			$b = self::number( (string) $c['value'] );

			if ( null === $a || null === $b ) {
				return false;
			}

			return match ( $op ) {
				'gt'     => $a > $b,
				'gte'    => $a >= $b,
				'lt'     => $a < $b,
				'lte'    => $a <= $b,
				'num_eq' => $a == $b, // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- two floats.
				default  => $a != $b, // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- two floats.
			};
		}

		$text = mb_strtolower( $value );

		if ( in_array( $op, self::LIST, true ) ) {
			return in_array( $text, array_map( 'mb_strtolower', (array) $c['value'] ), true ) === ( 'in' === $op );
		}

		$want = mb_strtolower( (string) $c['value'] );

		return match ( $op ) {
			'eq'           => $text === $want,
			'ne'           => $text !== $want,
			'contains'     => str_contains( $text, $want ),
			'not_contains' => ! str_contains( $text, $want ),
			'starts'       => str_starts_with( $text, $want ),
			default        => str_ends_with( $text, $want ),
		};
	}

	/** A number read strictly: digits with one decimal point or comma, a sign; null for anything else. */
	public static function number( string $value ): ?float {
		$value = trim( $value );

		return preg_match( '/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/', $value ) ? (float) str_replace( ',', '.', $value ) : null;
	}

	/**
	 * The candidates selected, in their order.
	 *
	 * @param array[] $cands Candidates (see the class).
	 * @return array[]
	 */
	public static function keep( array $rules, array $cands ): array {
		return self::run( $rules, $cands )['kept'];
	}

	/**
	 * keep() with what it took: groups, records without a group value left out.
	 *
	 * @param array[] $cands Candidates.
	 * @return array{kept: array[], groups: int, skipped: int}
	 */
	public static function run( array $rules, array $cands ): array {
		$keys  = self::keys( $rules );
		$at    = array_flip( $keys );
		$group = (array) ( $rules['group']['keys'] ?? array() );
		$mode  = (string) ( $rules['select']['mode'] ?? 'all' );
		$n     = 'first' === $mode || 'last' === $mode || 'group_first' === $mode ? 1 : (int) ( $rules['select']['n'] ?? 0 );
		$items = array();
		$skip  = 0;

		foreach ( array_values( $cands ) as $i => $cand ) {
			$id = '';

			if ( $group ) {
				$parts = array_map( static fn( $k ) => $cand[ 1 + $at[ $k ] ] ?? null, $group );

				if ( in_array( null, $parts, true ) || in_array( '', $parts, true ) ) {
					if ( 'skip' === $rules['group']['empty'] ) {
						++$skip;
						continue;
					}

					// Without a value a record is a group of its own: empty values never join records.
					$id = "\x00" . $i;
				} else {
					$id = (string) wp_json_encode( $parts );
				}
			}

			$items[] = array(
				'cand' => $cand,
				'id'   => $id,
				'sort' => self::sort_values( $rules, $cand, $at ),
				'json' => Staging::encode( array( $cand ) ),
			);
		}

		// Last is the first of the order turned round; records without a value stay after the rest.
		usort( $items, static fn( $a, $b ) => self::compare( $rules, $a, $b, 'last' === $mode ) );

		$kept  = array();
		$count = array();

		foreach ( $items as $item ) {
			if ( str_starts_with( $mode, 'group_' ) ) {
				$count[ $item['id'] ] = ( $count[ $item['id'] ] ?? 0 ) + 1;

				if ( $count[ $item['id'] ] > $n ) {
					continue;
				}
			} elseif ( 'all' !== $mode && count( $kept ) >= $n ) {
				break;
			}

			$kept[] = $item['cand'];
		}

		return array(
			'kept'    => $kept,
			'groups'  => $group ? count( array_unique( array_column( $items, 'id' ) ) ) : 0,
			'skipped' => $skip,
		);
	}

	/** A candidate's values by the sort criteria: text, a number, or null (none: always last). */
	private static function sort_values( array $rules, array $cand, array $at ): array {
		$out = array();

		foreach ( (array) ( $rules['sort'] ?? array() ) as $s ) {
			$value = $cand[ 1 + $at[ $s['key'] ] ] ?? null;

			if ( 'text' === $s['type'] ) {
				$out[] = null === $value || '' === $value ? null : mb_strtolower( $value );
				continue;
			}

			$a = null === $value ? null : self::number( $value );

			if ( 'product' === $s['type'] && null !== $a ) {
				$by = $cand[ 1 + $at[ $s['by'] ] ] ?? null;
				$b  = null === $by ? null : self::number( $by );
				$a  = null === $b ? null : $a * $b;
			}

			$out[] = $a;
		}

		return $out;
	}

	/** By the criteria (a value before none, in either direction; turned round for last), then by the candidate itself. */
	private static function compare( array $rules, array $a, array $b, bool $back ): int {
		foreach ( (array) ( $rules['sort'] ?? array() ) as $i => $s ) {
			$x = $a['sort'][ $i ];
			$y = $b['sort'][ $i ];

			if ( null === $x || null === $y ) {
				if ( $x !== $y ) {
					return null === $x ? 1 : -1;
				}
				continue;
			}

			$order = is_string( $x ) ? strcmp( $x, $y ) : $x <=> $y;

			if ( 0 !== $order ) {
				return ( 'desc' === $s['dir'] ) !== $back ? -$order : $order;
			}
		}

		return $back ? strcmp( $b['json'], $a['json'] ) : strcmp( $a['json'], $b['json'] );
	}

	/**
	 * The field's value from the selected candidates: a list joins their values in order (unique:
	 * each once); a field of one value takes the one value they give, and none when they give more
	 * than one (conflict: no value is chosen at random).
	 *
	 * @param array[] $kept Selected candidates.
	 * @return array{0: mixed, 1: bool} Value (null: none), conflict.
	 */
	public static function result( array $rules, array $kept, bool $gather ): array {
		$values = array();

		foreach ( $kept as $cand ) {
			$value = $cand[0] ?? null;

			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}

			if ( $gather && is_array( $value ) && ! array_is_list( $value ) ) {
				$values = ( $values ?: array() ) + $value;
			} elseif ( $gather ) {
				array_push( $values, ...( is_array( $value ) ? $value : array( $value ) ) );
			} else {
				$values[ Staging::encode( array( $value ) ) ] = $value;
			}
		}

		if ( ! $gather ) {
			return array( 1 === count( $values ) ? reset( $values ) : null, count( $values ) > 1 );
		}

		if ( array_is_list( $values ) && ( $rules['unique'] ?? true ) ) {
			$seen = array();

			foreach ( $values as $value ) {
				$seen[ Staging::encode( array( $value ) ) ] ??= $value;
			}

			$values = array_values( $seen );
		}

		return array( $values ?: null, false );
	}

	/**
	 * @throws \InvalidArgumentException Always.
	 */
	private static function fail( string $message ): void {
		throw new \InvalidArgumentException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}
}
