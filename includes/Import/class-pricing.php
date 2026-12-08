<?php
/**
 * The shop price from the supplier's cost. One small function on purpose: step 4 replaces the
 * profile's default_margin with margins per category, brand and article.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class Pricing {

	/** VAT used when prices include tax but the shop has no standard rate. */
	public const FALLBACK_VAT = 25.0;

	/** Set when FALLBACK_VAT was used, so the caller can log it once. */
	public static bool $fallback_used = false;

	/**
	 * cost × (1 + margin), × (1 + VAT) when the shop enters prices with tax, rounded to cents.
	 *
	 * @param float|null $cost    Cost without VAT.
	 * @param Profile    $profile For the margin.
	 * @return float|null Null without a cost or a margin: then no price is written.
	 */
	public static function price( ?float $cost, Profile $profile ): ?float {
		if ( null === $cost || $cost <= 0 || null === $profile->default_margin ) {
			return null;
		}

		$price = $cost * ( 1 + $profile->default_margin );

		if ( 'yes' === get_option( 'woocommerce_prices_include_tax' ) ) {
			$price *= 1 + self::vat() / 100;
		}

		return round( $price, 2 );
	}

	/**
	 * The shop's standard rate for its base country, in percent.
	 */
	public static function vat(): float {
		static $rate = null;

		if ( null === $rate ) {
			$rates = class_exists( 'WC_Tax' ) ? \WC_Tax::get_base_tax_rates( '' ) : array();
			$rate  = $rates ? (float) array_sum( array_column( $rates, 'rate' ) ) : null;

			if ( null === $rate ) {
				$rate                = self::FALLBACK_VAT;
				self::$fallback_used = true;
			}
		}

		return $rate;
	}
}
