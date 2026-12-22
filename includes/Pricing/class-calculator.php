<?php
/**
 * Selling price from the supplier's purchase price: margin, minimum profit, VAT and rounding.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

defined( 'ABSPATH' ) || exit;

class Calculator {

	public const NONE  = 'none';
	public const NINES = '099';
	public const WHOLE = 'round';

	/**
	 * @return array<string, string>
	 */
	public static function roundings(): array {
		return array(
			self::NONE  => __( 'Bez zaokruživanja', 'connect-by-code' ),
			self::NINES => __( 'Na .99 (npr. 999,99 €)', 'connect-by-code' ),
			self::WHOLE => __( 'Na pune eure', 'connect-by-code' ),
		);
	}

	/**
	 * A purchase price of zero gives no price, so the product cannot be bought for nothing.
	 *
	 * @param array{margin: float, min_profit: float, vat: float, rounding: string} $pricing
	 */
	public static function price( float $cost, array $pricing ): float {
		if ( $cost <= 0 ) {
			return 0.0;
		}

		$gross = self::net( $cost, $pricing ) * ( 1 + max( 0.0, $pricing['vat'] ) / 100 );

		return self::round( $gross, (string) $pricing['rounding'] );
	}

	/**
	 * The purchase price with the margin or the minimum profit, whichever is more, before VAT.
	 *
	 * @param array{margin: float, min_profit: float, vat: float, rounding: string} $pricing
	 */
	public static function net( float $cost, array $pricing ): float {
		return $cost + max( $cost * max( 0.0, $pricing['margin'] ) / 100, max( 0.0, $pricing['min_profit'] ) );
	}

	/**
	 * A price the customer pays, rounded as chosen.
	 */
	public static function round( float $gross, string $rounding ): float {
		switch ( $rounding ) {
			case self::NINES:
				return round( floor( $gross ) + 0.99, 2 );
			case self::WHOLE:
				return max( 1.0, round( $gross ) );
		}

		return round( $gross, 2 );
	}
}
