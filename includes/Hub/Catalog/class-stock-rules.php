<?php
/**
 * Stock rules (2.1.7): the shop's own reading of a supplier's stock fields, for every supplier the same.
 *
 * Groups are tried in order; the first whose conditions all hold gives its result (AND inside a group, OR
 * between groups). A condition reads a real source field of the row: the price list's newest values first
 * (offer_fields), then the catalog content, the hub's stock columns for the prepared stock keys.
 *
 * Three cases stay apart:
 * - a known value that matches a group: that group's result;
 * - known values that match no group: the default result;
 * - a value the rules need that is missing, empty or no number where a number is compared: unknown, and
 *   unknown keeps what the shop has (null), whatever the default. Unknown never satisfies a condition,
 *   "not equal" included.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Connections;

defined( 'ABSPATH' ) || exit;

class Stock_Rules {

	/** Results: stored in catalog_products.stock_state; null is unknown, the shop keeps its state. */
	public const OUT = 0;

	public const IN = 1;

	public const BACKORDER = 2;

	public const RESULTS = array(
		'outofstock'  => self::OUT,
		'instock'     => self::IN,
		'onbackorder' => self::BACKORDER,
	);

	/** Default when known values match no group; keep leaves the shop's state as it is. */
	public const DEFAULTS = array( 'outofstock', 'instock', 'onbackorder', 'keep' );

	public const NUMBER_OPS = array( '=', '!=', '>', '>=', '<', '<=', 'between', 'outside' );

	public const TEXT_OPS = array( 'eq', 'ne', 'contains', 'not_contains', 'starts', 'ends', 'in', 'not_in' );

	/** Hub columns that hold a prepared stock key's current value (the price list pass updates them). */
	private const COLUMNS = array( 'stock', 'availability' );

	private const MAX_GROUPS = 20;

	/** Longest price list value kept in offer_fields (raw()). */
	private const RAW_MAX = 200;

	private const MAX_CONDITIONS = 10;

	private const MAX_LIST = 100;

	/** @var array<int, array<string, mixed>|null> Rules per connection, read once per process. */
	private static array $cache = array();

	/**
	 * Rules of a connection as saved, or null when stock is not mapped.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function of( int $connection, bool $fresh = false ): ?array {
		if ( $fresh || ! array_key_exists( $connection, self::$cache ) ) {
			$row      = Connections::by_id( $connection );
			$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );

			self::$cache[ $connection ] = is_array( $settings ) ? self::from( $settings ) : null;
		}

		return self::$cache[ $connection ];
	}

	public static function forget(): void {
		self::$cache = array();
	}

	/**
	 * The stock configuration of saved settings (2.1.7): the status rules while the status destination is
	 * mapped, the keys of the quantity while the quantity destination is. Null with neither: stock is not
	 * mapped and never written; the catalog's counts read the adapter's columns (sql()).
	 *
	 * @param array<string, mixed> $settings
	 * @return array{groups: list<array<string, mixed>>, default: string, status: bool, quantity: list<string>}|null
	 */
	public static function from( array $settings ): ?array {
		$status   = self::maps( $settings, 'stock_status' );
		$quantity = self::field_of( $settings, 'stock_quantity' );

		if ( ! $status && '' === $quantity ) {
			return null;
		}

		$rules = $status && is_array( $settings['stock_rules'] ?? null ) && is_array( $settings['stock_rules']['groups'] ?? null ) ? $settings['stock_rules'] : array();
		$keys  = is_array( $settings['stock_quantity'] ?? null ) ? array_values( array_map( 'strval', $settings['stock_quantity'] ) ) : array();

		$config = array(
			'groups'   => $rules['groups'] ?? array(),
			'default'  => (string) ( $rules['default'] ?? 'keep' ),
			'status'   => $status,
			'quantity' => '' === $quantity ? array() : ( array() !== $keys && $keys[0] === $quantity ? $keys : array( $quantity ) ),
		);

		// Fields of the catalog (or another source than the price list) the rules read (2.1.8): read from the
		// catalog only, never from a price list column of the same name. Only when there are any, so the
		// configuration (and its revision) of every other shop stays as it was.
		$catalog = is_array( $settings['stock_catalog'] ?? null ) ? array_values( array_map( 'strval', $settings['stock_catalog'] ) ) : array();

		if ( array() !== $catalog ) {
			$config['catalog'] = $catalog;
		}

		return $config;
	}

	/**
	 * SQL of the available and the on request count for a connection's stock configuration: the rules'
	 * result with one, the adapter's columns without (2.1.6). Each is a 0/1 expression for SUM() and WHERE.
	 *
	 * @param array<string, mixed>|null $config
	 * @return array{0: string, 1: string}
	 */
	public static function sql( ?array $config ): array {
		return null === $config
			? array( 'available', 'on_request' )
			: array( '(stock_state <=> ' . self::IN . ')', '(stock_state <=> ' . self::BACKORDER . ')' );
	}

	/**
	 * Saved settings that still send a field to the removed "Zaliha (dosadašnje ponašanje)" (2.1.7). The
	 * mapping is never turned into the quantity or the status: the shop maps stock again (Feed::remap()).
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function stale( array $settings ): bool {
		return self::maps( $settings, 'stock' );
	}

	/**
	 * Whether a destination is mapped in saved settings.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function maps( array $settings, string $target ): bool {
		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $raw ) {
			if ( in_array( $target, array_map( 'strval', is_array( $raw ) ? $raw : array( $raw ) ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The field mapped to a destination, '' when none.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function field_of( array $settings, string $target ): string {
		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $raw ) {
			if ( in_array( $target, array_map( 'strval', is_array( $raw ) ? $raw : array( $raw ) ), true ) ) {
				return (string) $key;
			}
		}

		return '';
	}

	/**
	 * Checks and normalizes rules from the shop. Field keys become [key, its source field ids] so the value
	 * is found wherever the row holds it.
	 *
	 * @param mixed                     $raw
	 * @param array<string, list<string>> $keys Field key => keys holding its value (itself and its source ids).
	 * @return array{groups: list<array{result: string, when: list<array{field: string, keys: list<string>, op: string, value: string|list<string>}>}>, default: string}
	 * @throws \InvalidArgumentException With the message for the shop.
	 */
	public static function clean( $raw, array $keys ): array {
		if ( ! is_array( $raw ) || ! is_array( $raw['groups'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Pravila zalihe nisu ispravna.' );
		}

		$default = (string) ( $raw['default'] ?? '' );

		if ( ! in_array( $default, self::DEFAULTS, true ) ) {
			throw new \InvalidArgumentException( 'Pravila zalihe: odaberi rezultat kad nijedno pravilo ne vrijedi.' );
		}

		if ( array() === $raw['groups'] || count( $raw['groups'] ) > self::MAX_GROUPS ) {
			throw new \InvalidArgumentException( 'Pravila zalihe: dodaj barem jedno pravilo (najviše 20).' );
		}

		$groups = array();

		foreach ( $raw['groups'] as $number => $group ) {
			$place  = (int) $number + 1;
			$result = is_array( $group ) ? (string) ( $group['result'] ?? '' ) : '';
			$when   = is_array( $group ) && is_array( $group['when'] ?? null ) ? $group['when'] : array();

			if ( ! isset( self::RESULTS[ $result ] ) ) {
				/* translators: %d: rule number */
				throw new \InvalidArgumentException( sprintf( 'Pravilo %d: odaberi rezultat.', $place ) );
			}

			if ( array() === $when || count( $when ) > self::MAX_CONDITIONS ) {
				/* translators: %d: rule number */
				throw new \InvalidArgumentException( sprintf( 'Pravilo %d: dodaj barem jedan uvjet (najviše 10).', $place ) );
			}

			$conditions = array();

			foreach ( $when as $condition ) {
				$field = is_array( $condition ) ? (string) ( $condition['field'] ?? '' ) : '';
				$op    = is_array( $condition ) ? (string) ( $condition['op'] ?? '' ) : '';
				$value = is_array( $condition ) ? ( $condition['value'] ?? '' ) : '';

				if ( '' === $field || ! isset( $keys[ $field ] ) ) {
					/* translators: %d: rule number */
					throw new \InvalidArgumentException( sprintf( 'Pravilo %d: odaberi izvorno polje dobavljača.', $place ) );
				}

				$conditions[] = array(
					'field' => $field,
					'keys'  => array_values( array_unique( array_map( 'strval', $keys[ $field ] ) ) ),
					'op'    => $op,
					'value' => self::clean_value( $op, $value, $place ),
				);
			}

			$groups[] = array(
				'result' => $result,
				'when'   => $conditions,
			);
		}

		return array(
			'groups'  => $groups,
			'default' => $default,
		);
	}

	/**
	 * @param mixed $value
	 * @return string|list<string>
	 */
	private static function clean_value( string $op, $value, int $place ) {
		$list = is_array( $value ) ? array_values( array_map( static fn ( $part ): string => trim( is_scalar( $part ) ? (string) $part : '' ), $value ) ) : null;

		if ( in_array( $op, array( 'between', 'outside' ), true ) ) {
			if ( null === $list || 2 !== count( $list ) || null === self::number( $list[0] ) || null === self::number( $list[1] ) || self::number( $list[0] ) > self::number( $list[1] ) ) {
				/* translators: %d: rule number */
				throw new \InvalidArgumentException( sprintf( 'Pravilo %d: raspon traži dva broja, od manjeg prema većem.', $place ) );
			}

			return $list;
		}

		if ( in_array( $op, array( 'in', 'not_in' ), true ) ) {
			$list = array_values( array_unique( array_filter( null === $list ? array_map( 'trim', explode( "\n", is_scalar( $value ) ? (string) $value : '' ) ) : $list, 'strlen' ) ) );

			if ( array() === $list || count( $list ) > self::MAX_LIST ) {
				/* translators: %d: rule number */
				throw new \InvalidArgumentException( sprintf( 'Pravilo %d: popis traži barem jednu vrijednost (najviše 100).', $place ) );
			}

			return $list;
		}

		$text = trim( is_scalar( $value ) ? (string) $value : '' );

		if ( in_array( $op, self::NUMBER_OPS, true ) ) {
			if ( null === self::number( $text ) ) {
				/* translators: %d: rule number */
				throw new \InvalidArgumentException( sprintf( 'Pravilo %d: usporedba traži broj.', $place ) );
			}

			return $text;
		}

		if ( ! in_array( $op, self::TEXT_OPS, true ) ) {
			/* translators: %d: rule number */
			throw new \InvalidArgumentException( sprintf( 'Pravilo %d: odaberi usporedbu.', $place ) );
		}

		if ( '' === $text ) {
			/* translators: %d: rule number */
			throw new \InvalidArgumentException( sprintf( 'Pravilo %d: upiši vrijednost.', $place ) );
		}

		return $text;
	}

	/**
	 * Every key the rules read, for the price list pass to keep (offer_fields).
	 *
	 * @param array<string, mixed> $rules
	 * @return list<string>
	 */
	public static function keys( array $rules ): array {
		$out = array_fill_keys( $rules['quantity'] ?? array(), true );

		foreach ( $rules['groups'] as $group ) {
			foreach ( $group['when'] as $condition ) {
				foreach ( $condition['keys'] ?? array( $condition['field'] ) as $key ) {
					$out[ (string) $key ] = true;
				}
			}
		}

		// A catalog field is never kept from the price list (its own value is the catalog's).
		return array_values( array_diff( array_keys( $out ), $rules['catalog'] ?? array() ) );
	}

	/**
	 * The one stock result of a row for every decision (selection, counts, new products, skip without
	 * stock, on request, winner, hiding):
	 * - quantity mapped: a known number above zero is in stock, whatever the status rules say ("Bez
	 *   promjene" included); zero or less is out, or on order when the rules give that; a quantity that
	 *   is no number is unknown (never assumed to be stock);
	 * - status alone: the rules' result.
	 *
	 * @param array<string, mixed>      $config  Stock configuration (from()).
	 * @param array<string, mixed>      $row     Hub columns (stock, availability).
	 * @param array<string, mixed>|null $offer   Source values the newest price list read (offer_fields).
	 * @param array<string, mixed>      $content Catalog content.
	 * @return int|null One of OUT, IN, BACKORDER; null when unknown (or the rules keep).
	 */
	public static function state( array $config, array $row, ?array $offer, array $content ): ?int {
		$status = ! empty( $config['status'] ) || ! array_key_exists( 'status', $config ) ? self::rules( $config, $row, $offer, $content ) : null;

		if ( array() === ( $config['quantity'] ?? array() ) ) {
			return $status;
		}

		$pieces = self::pieces( $config, $row, $offer, $content );

		if ( null === $pieces ) {
			return null;
		}

		if ( $pieces > 0 ) {
			return self::IN;
		}

		return self::BACKORDER === $status ? self::BACKORDER : self::OUT;
	}

	/**
	 * The quantity a row states, null when it is no number (missing, empty, text).
	 *
	 * @param array<string, mixed>      $config
	 * @param array<string, mixed>      $row
	 * @param array<string, mixed>|null $offer
	 * @param array<string, mixed>      $content
	 */
	public static function pieces( array $config, array $row, ?array $offer, array $content ): ?int {
		$value = self::value( array( 'keys' => $config['quantity'] ?? array() ), $row, $offer, $content, $config['catalog'] ?? array() );
		$value = is_array( $value ) && 1 === count( $value ) ? reset( $value ) : $value;

		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return null;
		}

		$number = self::number( (string) $value );

		return null === $number ? null : (int) floor( $number );
	}

	/**
	 * The status rules' result: the first group whose conditions all hold, else the default; null when a
	 * value they need is unknown or the default keeps.
	 *
	 * @param array<string, mixed>      $rules
	 * @param array<string, mixed>      $row
	 * @param array<string, mixed>|null $offer
	 * @param array<string, mixed>      $content
	 */
	public static function status( array $rules, array $row, ?array $offer, array $content ): ?int {
		return self::rules( $rules, $row, $offer, $content );
	}

	/**
	 * @param array<string, mixed>      $rules
	 * @param array<string, mixed>      $row
	 * @param array<string, mixed>|null $offer
	 * @param array<string, mixed>      $content
	 */
	private static function rules( array $rules, array $row, ?array $offer, array $content ): ?int {
		if ( array() === ( $rules['groups'] ?? array() ) ) {
			return null;
		}

		$unknown = false;

		foreach ( $rules['groups'] as $group ) {
			$holds = true;

			foreach ( $group['when'] as $condition ) {
				$value = self::value( $condition, $row, $offer, $content, $rules['catalog'] ?? array() );
				$check = self::check( $condition['op'], $condition['value'], $value );

				if ( null === $check ) {
					$unknown = true;
				}

				if ( true !== $check ) {
					$holds = false;
					break;
				}
			}

			if ( $holds ) {
				return self::RESULTS[ $group['result'] ];
			}
		}

		if ( $unknown || 'keep' === $rules['default'] ) {
			return null;
		}

		return self::RESULTS[ $rules['default'] ] ?? null;
	}

	/**
	 * A condition's value in the row: null when the row does not hold it.
	 *
	 * @param array<string, mixed>      $condition
	 * @param array<string, mixed>      $row
	 * @param array<string, mixed>|null $offer
	 * @param array<string, mixed>      $content
	 * @param list<string>              $catalog Keys read from the catalog only (from()['catalog']).
	 * @return mixed
	 */
	public static function value( array $condition, array $row, ?array $offer, array $content, array $catalog = array() ) {
		$keys = $condition['keys'] ?? array( $condition['field'] ?? '' );
		$many = is_array( $content['cbc_many'] ?? null ) ? $content['cbc_many'] : array();

		// Joined rows that disagree (2.1.8) say nothing about stock: unknown, never one of them.
		foreach ( $keys as $key ) {
			if ( in_array( $key, $many, true ) && is_array( $content[ $key ] ?? null ) ) {
				return null;
			}
		}

		foreach ( $keys as $key ) {
			if ( in_array( $key, self::COLUMNS, true ) && array_key_exists( $key, $row ) ) {
				return $row[ $key ];
			}

			// A catalog field (2.1.8) is the catalog's value only: a price list column of the same name is
			// another field, and a missing catalog value never falls back to it.
			if ( in_array( $key, $catalog, true ) ) {
				if ( array_key_exists( $key, $content ) ) {
					return $content[ $key ];
				}

				continue;
			}

			if ( null !== $offer && array_key_exists( $key, $offer ) ) {
				return $offer[ $key ];
			}

			if ( array_key_exists( $key, $content ) ) {
				return $content[ $key ];
			}
		}

		return null;
	}

	/**
	 * One condition: true, false, or null when the value is unknown for it (missing, empty, no number).
	 *
	 * @param string|list<string> $expected
	 * @param mixed               $value
	 */
	public static function check( string $op, $expected, $value ): ?bool {
		if ( is_array( $value ) ) {
			$value = 1 === count( $value ) ? reset( $value ) : null;
		}

		if ( null === $value || ! is_scalar( $value ) ) {
			return null;
		}

		$text = trim( (string) $value );

		if ( '' === $text ) {
			return null;
		}

		if ( in_array( $op, self::NUMBER_OPS, true ) ) {
			$number = self::number( $text );

			if ( null === $number ) {
				return null;
			}

			if ( is_array( $expected ) ) {
				$inside = $number >= (float) self::number( $expected[0] ) && $number <= (float) self::number( $expected[1] );

				return 'between' === $op ? $inside : ! $inside;
			}

			$limit = (float) self::number( (string) $expected );

			switch ( $op ) {
				case '=':
					return abs( $number - $limit ) < 1e-9;
				case '!=':
					return abs( $number - $limit ) >= 1e-9;
				case '>':
					return $number > $limit;
				case '>=':
					return $number >= $limit;
				case '<':
					return $number < $limit;
				default:
					return $number <= $limit;
			}
		}

		$text = self::fold( $text );

		if ( is_array( $expected ) ) {
			$inside = in_array( $text, array_map( array( self::class, 'fold' ), $expected ), true );

			return 'in' === $op ? $inside : ! $inside;
		}

		$expected = self::fold( (string) $expected );

		switch ( $op ) {
			case 'eq':
				return $text === $expected;
			case 'ne':
				return $text !== $expected;
			case 'contains':
				return str_contains( $text, $expected );
			case 'not_contains':
				return ! str_contains( $text, $expected );
			case 'starts':
				return str_starts_with( $text, $expected );
			default:
				return str_ends_with( $text, $expected );
		}
	}

	/** Text as compared: trimmed, without case. */
	public static function fold( string $text ): string {
		return mb_strtolower( trim( $text ) );
	}

	/**
	 * A number from source text ("1.234,5", "1,5", "-1", "12"); null when it is none.
	 */
	public static function number( string $value ): ?float {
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
			$point = substr_count( $value, $sep ) > 1 ? '' : $sep;
		} else {
			$point = '';
		}

		$value = str_replace( array( ',', '.' ), '', '' === $point ? $value : str_replace( $point, '#', str_replace( ',' === $point ? '.' : ',', '', $value ) ) );
		$value = str_replace( '#', '.', $value );

		return is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * A price list row's own short values, for offer_fields: kept whole while the shop has a stock
	 * configuration, so rules changed later read this list's values, never an older catalog's. Long texts
	 * (descriptions) stay in the catalog content.
	 *
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>|null
	 */
	public static function raw( array $raw ): ?array {
		$out = array();

		foreach ( $raw as $key => $value ) {
			if ( null === $value || ( is_scalar( $value ) && mb_strlen( (string) $value ) <= self::RAW_MAX ) ) {
				$out[ (string) $key ] = $value;
			}
		}

		return array() === $out ? null : $out;
	}

	/**
	 * The recommended rules of a Quick Connect supplier for the status destination (Fields::suggested()), with
	 * the meaning its own reading had in 2.1.6; the shop may change them or take them back. Microline maps the
	 * same field to the quantity too: its pieces decide, -1 stays orderable (BACKORDER). Fields are the keys the Polja table shows; ALSO's catalog
	 * status is the source field itself (its prepared key reads the pieces).
	 *
	 * @return array{groups: list<array<string, mixed>>, default: string}|null
	 */
	public static function recommended( string $supplier ): ?array {
		$when = static fn ( string $field, string $op, $value ): array => array(
			'field' => $field,
			'op'    => $op,
			'value' => $value,
		);

		switch ( $supplier ) {
			case 'msan':
				return array(
					'groups'  => array(
						array(
							'result' => 'instock',
							'when'   => array( $when( 'availability', '>=', '1' ), $when( 'availability', '<=', '4' ) ),
						),
						array(
							'result' => 'outofstock',
							'when'   => array( $when( 'availability', '=', '0' ) ),
						),
					),
					'default' => 'keep',
				);
			case 'microline':
				return array(
					'groups'  => array(
						array(
							'result' => 'instock',
							'when'   => array( $when( 'stock', '>', '0' ) ),
						),
						array(
							'result' => 'onbackorder',
							'when'   => array( $when( 'stock', '=', '-1' ) ),
						),
					),
					'default' => 'outofstock',
				);
			case 'asbis':
				return array(
					'groups'  => array(
						array(
							'result' => 'instock',
							'when'   => array( $when( 'stock', '>', '0' ) ),
						),
					),
					'default' => 'outofstock',
				);
			case 'also':
				$status = Source_Fields::id( 'katalog', 'Status' );

				return array(
					'groups'  => array(
						array(
							'result' => 'instock',
							'when'   => array( $when( $status, 'eq', 'Raspoloživo' ) ),
						),
						array(
							'result' => 'onbackorder',
							'when'   => array( $when( $status, 'eq', 'Na upit' ) ),
						),
					),
					'default' => 'outofstock',
				);
		}

		return null;
	}

	/**
	 * Source values a price list row gives that the rules read: the part of offer_fields in the offer hash.
	 *
	 * @param list<string>         $keys
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>|null
	 */
	public static function keep( array $keys, array $raw ): ?array {
		if ( array() === $keys || array() === $raw ) {
			return null;
		}

		$out = array_intersect_key( $raw, array_flip( $keys ) );

		return array() === $out ? null : $out;
	}
}
