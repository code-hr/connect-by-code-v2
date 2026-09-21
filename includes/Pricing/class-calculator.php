<?php
/**
 * Selling price from supplier cost: margin, min profit, VAT, rounding.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

defined( 'ABSPATH' ) || exit;

class Calculator {

	public const ROUND_NONE = 'none';
	public const ROUND_099  = '099';
	public const ROUND_EURO = 'round';

	/**
	 * @return array<string, string>
	 */
	public static function rounding_labels(): array {
		return array(
			self::ROUND_NONE => 'Bez zaokruživanja',
			self::ROUND_099  => 'Na .99 (npr. 999,99 €)',
			self::ROUND_EURO => 'Na pune eure',
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function rounding_labels_for_supplier(): array {
		return array( 'inherit' => 'Iz postavki dodatka' ) + self::rounding_labels();
	}

	public static function sanitize_rounding( string $raw ): string {
		$key = sanitize_key( $raw );

		return in_array( $key, array( self::ROUND_NONE, self::ROUND_099, self::ROUND_EURO ), true )
			? $key
			: self::ROUND_NONE;
	}

	public static function rounding_label( string $rounding ): string {
		$labels = self::rounding_labels();
		$key    = self::sanitize_rounding( $rounding );

		return $labels[ $key ] ?? $labels[ self::ROUND_NONE ];
	}

	public static function parse_amount( $raw ): float {
		$s = trim( (string) $raw );

		if ( '' === $s ) {
			return 0.0;
		}

		$s = str_replace( array( "\xc2\xa0", ' ', '€', '$' ), '', $s );

		$has_comma = str_contains( $s, ',' );
		$has_dot   = str_contains( $s, '.' );

		if ( $has_comma && $has_dot ) {
			$last_comma = strrpos( $s, ',' );
			$last_dot   = strrpos( $s, '.' );

			if ( false !== $last_comma && false !== $last_dot && $last_comma > $last_dot ) {
				$s = str_replace( '.', '', $s );
				$s = str_replace( ',', '.', $s );
			} else {
				$s = str_replace( ',', '', $s );
			}
		} elseif ( $has_comma ) {
			$s = str_replace( ',', '.', $s );
		}

		$s = preg_replace( '/[^0-9.\-]/', '', $s ) ?? '';

		return is_numeric( $s ) ? (float) $s : 0.0;
	}

	/**
	 * Empty / unset category margin uses the default; 0 is a real 0%.
	 *
	 * Legacy rows stored empty as 0.0 without margin_set — treat those as default.
	 *
	 * @param array<string, mixed> $selection
	 */
	public static function effective_margin( array $selection, float $default ): float {
		if ( ! empty( $selection['margin_set'] ) && is_numeric( $selection['margin'] ?? null ) ) {
			return (float) $selection['margin'];
		}

		if ( ! array_key_exists( 'margin_set', $selection )
			&& isset( $selection['margin'] )
			&& is_numeric( $selection['margin'] )
			&& (float) $selection['margin'] != 0.0 ) {
			return (float) $selection['margin'];
		}

		return $default;
	}

	/**
	 * Display value for a category margin input (empty string vs "0").
	 *
	 * @param array<string, mixed> $selection
	 */
	public static function margin_input_value( array $selection ): string {
		if ( empty( $selection['margin_set'] ) || ! is_numeric( $selection['margin'] ?? null ) ) {
			return '';
		}

		return (string) (float) $selection['margin'];
	}

	/**
	 * Nabavna from the mapped Woo Cijena field sample.
	 *
	 * @param array<string, array<string, mixed>> $field_map
	 * @param array<int, array<string, mixed>>    $sample_fields
	 * @return array{key: string, raw: string, amount: float}
	 */
	public static function sample_cost( array $field_map, array $sample_fields ): array {
		$samples = array();

		foreach ( $sample_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key = (string) ( $field['key'] ?? '' );

			if ( '' === $key ) {
				continue;
			}

			$samples[ $key ] = (string) ( $field['sample'] ?? '' );
		}

		foreach ( $field_map as $key => $row ) {
			if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
				continue;
			}

			if ( 'regular_price' !== (string) ( $row['woo'] ?? '' ) ) {
				continue;
			}

			$raw = $samples[ (string) $key ] ?? '';

			return array(
				'key'    => (string) $key,
				'raw'    => $raw,
				'amount' => self::parse_amount( $raw ),
			);
		}

		return array(
			'key'    => '',
			'raw'    => '',
			'amount' => 0.0,
		);
	}

	/**
	 * @return array{
	 *   cost: float,
	 *   margin: float,
	 *   margin_amount: float,
	 *   min_profit: float,
	 *   min_applied: bool,
	 *   net: float,
	 *   vat_rate: float,
	 *   vat_amount: float,
	 *   before_round: float,
	 *   rounding: string,
	 *   price: float
	 * }
	 */
	public static function breakdown( float $cost, float $margin, float $min_profit, float $vat_rate, string $rounding ): array {
		$cost       = max( 0, $cost );
		$margin     = max( 0, $margin );
		$min_profit = max( 0, $min_profit );
		$vat_rate   = max( 0, $vat_rate );
		$rounding   = self::sanitize_rounding( $rounding );

		$after_margin  = $cost * ( 1 + ( $margin / 100 ) );
		$margin_amount = $after_margin - $cost;
		$min_applied   = $min_profit > 0 && $margin_amount < $min_profit;
		$net           = $min_applied ? $cost + $min_profit : $after_margin;
		$vat_amount    = $vat_rate > 0 ? $net * ( $vat_rate / 100 ) : 0.0;
		$before_round  = $net + $vat_amount;
		$price         = self::apply_rounding( $before_round, $rounding );

		return array(
			'cost'          => $cost,
			'margin'        => $margin,
			'margin_amount' => $margin_amount,
			'min_profit'    => $min_profit,
			'min_applied'   => $min_applied,
			'net'           => $net,
			'vat_rate'      => $vat_rate,
			'vat_amount'    => $vat_amount,
			'before_round'  => $before_round,
			'rounding'      => $rounding,
			'price'         => $price,
		);
	}

	public static function selling_price( float $cost, float $margin, float $min_profit, float $vat_rate, string $rounding ): float {
		return self::breakdown( $cost, $margin, $min_profit, $vat_rate, $rounding )['price'];
	}

	public static function apply_rounding( float $price, string $rounding ): float {
		$rounding = self::sanitize_rounding( $rounding );

		if ( $price <= 0 ) {
			return 0.0;
		}

		if ( self::ROUND_099 === $rounding ) {
			return round( floor( $price ) + 0.99, 2 );
		}

		if ( self::ROUND_EURO === $rounding ) {
			return (float) round( $price, 0 );
		}

		return round( $price, 2 );
	}
}
