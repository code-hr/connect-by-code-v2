<?php
/**
 * The shop price of an offer, in one place and always in this order:
 *
 *   cost          the supplier's cost without VAT (Normalizer takes VAT off a cost that includes it),
 *                 in the record's currency (its mapped currency, else the profile's, else the shop's)
 *   rate          a cost in another currency × the exchange rate the shop typed for it (Rules::rate());
 *                 without one there is no price (never a guessed rate)
 *   margin        cost × (1 + margin), the margin Rules picks (article > brand in its category >
 *                 brand > category > default)
 *   minimum       the price without VAT is at least cost + the minimum profit (when set)
 *   recommended   the recommended price (msrp, stored without VAT, same currency as the cost) caps
 *                 the price (cap) or is the regular price with ours as the sale price (regular);
 *                 0 or none: no recommended price. The minimum always wins over the cap.
 *   tax           once, by the shop's tax setup (tax()): WooCommerce calculates taxes and prices are
 *                 entered with tax: × (1 + the base rate of the product's tax class), nothing for a
 *                 product that is not taxable; prices entered without tax: nothing; WooCommerce
 *                 taxes off: the markup typed in Postavke → Cijene (in the price, not a tax of the
 *                 order), else nothing. The supplier's VAT (Normalizer) is never the shop's.
 *   rounding      the price the customer sees (with VAT when the shop enters it with VAT) to a step
 *                 and an ending, up, down or to the nearest; never below the minimum, a cap only
 *                 while the minimum allows it
 *
 * Profit is the price without VAT minus the cost in the shop's currency; VAT is never part of it.
 * A supplier without pricing rules gets what it always got: cost × (1 + margin) (+ VAT), to cents.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Pricing {

	/** What a recommended price does: nothing, caps the price, or is the regular price (ours the sale price). */
	public const MSRP = array( 'off', 'cap', 'regular' );

	/** Rounding directions. */
	public const DIRECTIONS = array( 'up', 'nearest', 'down' );

	/** Rounding steps offered (0: to cents only). */
	public const STEPS = array( 0, 0.1, 1, 5, 10, 50, 100 );

	/** Pricing rules of a supplier before any are set: the price as before. */
	public const NONE = array(
		'min_profit' => null,
		'msrp'       => 'off',
		'round'      => null,
	);

	/**
	 * The regular price, or null without a cost, a margin or an exchange rate: then no price is written.
	 *
	 * @param float|null $cost  Cost without VAT, in the record's currency.
	 * @param Rules      $rules The supplier's margins and pricing.
	 * @param array      $item  Staged row: sku, brand and category_path pick the margin; currency, msrp.
	 */
	public static function price( ?float $cost, Rules $rules, array $item ): ?float {
		return self::quote( $cost, $rules, $item )['regular'];
	}

	/**
	 * Every step of the price (the class comment), for the shop and for the example on tab Ponuda.
	 *
	 * @return array{regular: ?float, sale: ?float, why: string, currency: string, rate: ?float, cost: ?float, margin: ?float, level: string, net: ?float, minimum: ?float, raised: bool, msrp: ?float, capped: bool, vat: ?float, gross: ?float, rounded: bool, profit: ?float}
	 *         why: '' when there is a price, else cost, rate or margin.
	 */
	public static function quote( ?float $cost, Rules $rules, array $item ): array {
		$out = array(
			'regular'  => null,
			'sale'     => null,
			'why'      => 'cost',
			'currency' => $rules->currency( $item ),
			'rate'     => null,
			'cost'     => null,
			'margin'   => null,
			'level'    => '',
			'net'      => null,
			'minimum'  => null,
			'raised'   => false,
			'msrp'     => null,
			'capped'   => false,
			'vat'      => null,
			'tax'      => '',
			'gross'    => null,
			'rounded'  => false,
			'profit'   => null,
		);

		if ( null === $cost || $cost <= 0 ) {
			return $out;
		}

		$out['rate'] = $rules->rate( $out['currency'] );

		if ( null === $out['rate'] ) {
			$out['why'] = 'rate';

			return $out;
		}

		$margin       = $rules->margin( (string) ( $item['sku'] ?? '' ), (string) ( $item['brand'] ?? '' ), (array) ( $item['category_path'] ?? array() ) );
		$out['cost']  = $cost * $out['rate'];
		$out['level'] = $margin['level'];

		if ( null === $margin['margin'] ) {
			$out['why'] = 'margin';

			return $out;
		}

		$rule          = $rules->pricing();
		$out['why']    = '';
		$out['margin'] = $margin['margin'];
		$net           = $out['cost'] * ( 1 + $margin['margin'] );
		$msrp          = isset( $item['msrp'] ) && is_numeric( $item['msrp'] ) && (float) $item['msrp'] > 0 ? (float) $item['msrp'] * $out['rate'] : null;
		$out['msrp']   = 'off' === $rule['msrp'] ? null : $msrp;
		$out['net']    = $net;

		if ( null !== $rule['min_profit'] ) {
			$out['minimum'] = $out['cost'] + $rule['min_profit'];
		}

		if ( 'cap' === $rule['msrp'] && null !== $msrp && $net > $msrp ) {
			$net           = max( $msrp, $out['minimum'] ?? 0 );
			$out['capped'] = true;
		}

		if ( null !== $out['minimum'] && $net < $out['minimum'] ) {
			$net           = $out['minimum'];
			$out['raised'] = true;
		}

		$rate       = self::vat( $item );
		$taxed      = $rate > 0;
		$out['vat'] = $taxed ? $rate : null;
		$out['tax'] = self::tax()['mode'];
		$shown      = static fn( float $v ): float => $taxed ? $v * ( 1 + $rate / 100 ) : $v;
		$price      = $shown( $net );

		if ( null !== $rule['round'] ) {
			$floor          = null === $out['minimum'] ? null : $shown( $out['minimum'] );
			$cap            = 'cap' === $rule['msrp'] && null !== $msrp ? $shown( $msrp ) : null;
			$rounded        = self::round( $price, $rule['round'], $floor, $cap );
			$out['rounded'] = abs( $rounded - $price ) >= 0.005;
			$price          = $rounded;
		}

		$price         = round( $price, 2 );
		$out['gross']  = $price;
		$out['profit'] = round( ( $taxed ? $price / ( 1 + $rate / 100 ) : $price ) - $out['cost'], 2 );

		// The recommended price as the regular price: only when ours is below it (a sale), never above.
		if ( 'regular' === $rule['msrp'] && null !== $msrp && round( $shown( $msrp ), 2 ) - $price >= 0.005 ) {
			$out['regular'] = round( $shown( $msrp ), 2 );
			$out['sale']    = $price;
		} else {
			$out['regular'] = $price;
		}

		return $out;
	}

	/**
	 * The price of one real product of the supplier, from its staged rows (local data, nothing is
	 * fetched or written): the first by SKU that gets a price, one with a recommended price first
	 * when the pricing uses it.
	 *
	 * @return array|null quote() with sku and name; null without a staged row that gets a price.
	 */
	public static function example( string $supplier, Rules $rules ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT sku, data FROM ' . \ConnectByCode\Database\Schema::feed() . ' WHERE supplier = %s AND data LIKE %s ORDER BY sku LIMIT 500', $supplier, '%"cost":%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$best = null;

		foreach ( (array) $rows as $row ) {
			$data  = (array) json_decode( (string) $row['data'], true ) + array( 'sku' => $row['sku'] );
			$quote = self::quote( isset( $data['cost'] ) && is_numeric( $data['cost'] ) ? (float) $data['cost'] : null, $rules, $data );

			if ( '' !== $quote['why'] ) {
				continue;
			}

			$quote += array(
				'sku'    => (string) $row['sku'],
				'name'   => (string) ( $data['name'] ?? '' ),
				'source' => isset( $data['cost'] ) ? (float) $data['cost'] : null,
			);
			$best ??= $quote;

			if ( 'off' === $rules->pricing()['msrp'] || null !== $quote['msrp'] ) {
				return $quote;
			}
		}

		return $best;
	}

	/**
	 * The currencies other than the shop's that the supplier's prices are in: its own, the ones its
	 * staged rows say (a mapped currency) and those it has a rate for.
	 *
	 * @return string[]
	 */
	public static function currencies( string $supplier, string $own, Rules $rules ): array {
		global $wpdb;

		$seen = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT JSON_UNQUOTE( JSON_EXTRACT( data, '$.currency' ) ) FROM " . \ConnectByCode\Database\Schema::feed() . ' WHERE supplier = %s AND data LIKE %s', $supplier, '%"currency":%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$all  = array_unique( array_filter( array_merge( array( $own ), (array) $seen, array_keys( (array) $rules->data['rates'] ) ), static fn( $c ) => is_string( $c ) && preg_match( '/^[A-Z]{3}$/', $c ) && Rules::shop_currency() !== $c ) );

		sort( $all );

		return $all;
	}

	/**
	 * A cost in the shop's currency, to compare offers of suppliers in other currencies; null without a rate.
	 */
	public static function shop_cost( ?float $cost, Rules $rules, array $item ): ?float {
		$rate = $rules->rate( $rules->currency( $item ) );

		return null === $cost || null === $rate ? null : $cost * $rate;
	}

	/**
	 * A price to the step and ending: up, down or nearest; then at least the floor (a step up) and,
	 * when the floor allows it, at most the cap (a step down).
	 *
	 * @param array{step: float, end: float, dir: string} $round The rule.
	 */
	public static function round( float $price, array $round, ?float $floor = null, ?float $cap = null ): float {
		$step = (float) $round['step'];
		$end  = (float) $round['end'];

		if ( $step <= 0 ) {
			return round( $price, 2 );
		}

		$at  = ( $price - $end ) / $step;
		$k   = match ( $round['dir'] ) {
			'down'    => floor( $at + 1e-9 ),
			'nearest' => round( $at ),
			default   => ceil( $at - 1e-9 ),
		};
		$out = max( $end, $k * $step + $end );

		while ( null !== $floor && $out < $floor - 0.004 ) {
			$out += $step;
		}

		if ( null !== $cap && $out > $cap + 0.004 && ( null === $floor || $out - $step >= $floor - 0.004 ) && $out - $step > 0 ) {
			$out -= $step;
		}

		return round( $out, 2 );
	}

	/**
	 * Pricing rules from a form (the supplier's tab Ponuda, Postavke → Cijene), checked: minimum
	 * profit in the shop's currency without VAT, what the recommended price does, the rounding.
	 *
	 * @throws \ConnectByCode\Support\Invalid_Field With the field that is not valid.
	 */
	public static function clean( array $posted ): array {
		$fail   = static fn( string $why, string $field ) => throw new \ConnectByCode\Support\Invalid_Field( $why, $field ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		$number = static fn( $v ) => str_replace( array( ' ', ',' ), array( '', '.' ), trim( is_scalar( $v ) ? (string) $v : '' ) );
		$min    = $number( $posted['min_profit'] ?? '' );
		$msrp   = (string) ( $posted['msrp'] ?? 'off' );
		$step   = $number( $posted['round_step'] ?? '0' );
		$end    = $number( $posted['round_end'] ?? '' );
		$dir    = (string) ( $posted['round_dir'] ?? 'up' );

		if ( '' !== $min && ( ! is_numeric( $min ) || (float) $min < 0 || (float) $min >= 1000000 ) ) {
			$fail( __( 'Minimalna zarada mora biti iznos od 0 naviše.', 'connect-by-code' ), 'min_profit' );
		}

		if ( ! in_array( $msrp, self::MSRP, true ) ) {
			$fail( __( 'Način korištenja preporučene cijene nije poznat.', 'connect-by-code' ), 'msrp' );
		}

		if ( '' === $step || ! is_numeric( $step ) || ! in_array( (float) $step, array_map( 'floatval', self::STEPS ), true ) ) {
			$fail( __( 'Korak zaokruživanja nije ponuđen.', 'connect-by-code' ), 'round_step' );
		}

		if ( '' !== $end && ( ! is_numeric( $end ) || (float) $end < 0 || ( (float) $step > 0 && (float) $end >= (float) $step ) ) ) {
			$fail( __( 'Završetak cijene mora biti manji od koraka zaokruživanja (npr. 0,99 uz korak 1).', 'connect-by-code' ), 'round_end' );
		}

		if ( ! in_array( $dir, self::DIRECTIONS, true ) ) {
			$fail( __( 'Smjer zaokruživanja nije poznat.', 'connect-by-code' ), 'round_dir' );
		}

		return array(
			'min_profit' => '' === $min ? null : round( (float) $min, 2 ),
			'msrp'       => $msrp,
			'round'      => (float) $step > 0 ? array(
				'step' => (float) $step,
				'end'  => round( (float) $end, 2 ),
				'dir'  => $dir,
			) : null,
		);
	}

	/**
	 * How the shop's selling price gets its tax (WooCommerce settings, Postavke → Cijene):
	 * gross (WooCommerce calculates taxes, prices entered with tax), net (prices entered without
	 * tax, or taxes off without a markup), manual (taxes off, the markup typed in: part of the
	 * price, never a tax of the order).
	 *
	 * @return array{mode: string, markup: ?float}
	 */
	public static function tax(): array {
		if ( 'yes' === get_option( 'woocommerce_calc_taxes' ) ) {
			return array(
				'mode'   => 'yes' === get_option( 'woocommerce_prices_include_tax' ) ? 'gross' : 'net',
				'markup' => null,
			);
		}

		$all    = \ConnectByCode\Support\Settings::all();
		$markup = ! empty( $all['tax_markup'] ) && (float) $all['tax_markup_rate'] > 0 ? (float) $all['tax_markup_rate'] : null;

		return array(
			'mode'   => null === $markup ? 'net' : 'manual',
			'markup' => $markup,
		);
	}

	/**
	 * The tax in percent the selling price of a product gets (tax()): the base rate of its tax class
	 * when it is taxable (0 for zero rate, not taxable or shipping only), the markup, or 0.
	 *
	 * @param array $item _product: the shop's product (its tax status and class); none is a new one (taxable, standard).
	 */
	public static function vat( array $item = array() ): float {
		$setup = self::tax();

		if ( 'gross' !== $setup['mode'] ) {
			return (float) $setup['markup'];
		}

		$id = (int) ( $item['_product'] ?? 0 );

		if ( $id && 'taxable' !== ( get_post_meta( $id, '_tax_status', true ) ?: 'taxable' ) ) {
			return 0.0;
		}

		return self::rate( $id ? (string) get_post_meta( $id, '_tax_class', true ) : '' );
	}

	/** The base rate of a tax class ('' standard) in percent, the shop's base location (WC_Tax). */
	public static function rate( string $class ): float {
		static $rates = array();

		$rates[ $class ] ??= class_exists( 'WC_Tax' ) ? (float) array_sum( array_column( \WC_Tax::get_base_tax_rates( $class ), 'rate' ) ) : 0.0;

		return $rates[ $class ];
	}

	/**
	 * The tax setup in Rules::hash(): prices are calculated again when it changes. The same value
	 * as before 8.8.6 for a shop without a markup and without rates of other classes.
	 *
	 * @return float|array|null
	 */
	public static function tax_key() {
		$setup = self::tax();

		if ( 'manual' === $setup['mode'] ) {
			return array( 'manual', $setup['markup'] );
		}

		if ( 'gross' !== $setup['mode'] ) {
			return null;
		}

		$classes = array();

		foreach ( class_exists( 'WC_Tax' ) ? \WC_Tax::get_tax_class_slugs() : array() as $class ) {
			if ( self::rate( $class ) !== self::rate( '' ) ) {
				$classes[ $class ] = self::rate( $class );
			}
		}

		return $classes ? array( self::rate( '' ), $classes ) : self::rate( '' );
	}

	/**
	 * Suppliers whose prices were calculated with another tax setup than the shop has now: the
	 * next offer run calculates them again from the stored costs (Rules::hash()).
	 *
	 * @return string[] Their names.
	 */
	public static function tax_pending(): array {
		$now = wp_json_encode( self::tax_key() );
		$out = array();

		foreach ( \ConnectByCode\Profile\Profiles::all() as $id => $data ) {
			$state = \ConnectByCode\Profile\Profiles::state( (string) $id );

			if ( array_key_exists( 'tax_key', $state ) && wp_json_encode( $state['tax_key'] ) !== $now ) {
				$out[] = (string) ( $data['name'] ?? $id );
			}
		}

		return $out;
	}
}
