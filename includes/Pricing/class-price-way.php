<?php
/**
 * How a supplier's offer gives the product's price (2.1.8): from the purchase price ("Nabavna cijena") with
 * margins, minimum profit, VAT and rounding as before, or from the supplier's own selling price ("Prodajna
 * cijena") as it is. A mapped selling price decides the price; the purchase price stays a known value and is
 * never used instead, also while the selling price is unknown. "Akcijska cijena" is the customer's sale price
 * and is written only when it is mapped.
 *
 * VAT of a mapped selling or sale price follows its own setting (the source price includes VAT or not) and
 * the shop's taxes: with WooCommerce taxes on, the base rate of the product's tax class and whether the
 * shop's prices include tax; with taxes off the shop's prices are final and the VAT rate of the price rules
 * (Postavke → Cijene, per supplier) is the one added, as for the purchase price. Rounding applies to the
 * customer's price, only when chosen.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

use ConnectByCode\Hub\Connections;

defined( 'ABSPATH' ) || exit;

class Price_Way {

	public const COST    = 'regular_price';
	public const SELLING = 'selling_price';
	public const SALE    = 'sale_price';

	/** The source price includes VAT, or not. */
	public const WITH    = 'incl';
	public const WITHOUT = 'excl';

	/** The purchase price as before 2.1.8: the VAT of the price rules is added, whatever the shop's taxes. */
	public const LEGACY = 'legacy';

	/** Product meta: the sale price Connect wrote itself; only that one is ever taken away. */
	public const APPLIED = '_cbc_sale_applied';

	/** @var array<string, array<string, mixed>> */
	private static array $ways = array();

	public static function forget(): void {
		self::$ways = array();
	}

	/**
	 * @return array{direct: bool, sale: bool, regular_price: array{tax: string}, selling_price: array{tax: string, rounding: string}, sale_price: array{tax: string, rounding: string}}
	 */
	public static function of( string $supplier ): array {
		if ( isset( self::$ways[ $supplier ] ) ) {
			return self::$ways[ $supplier ];
		}

		$row      = Connections::find( $supplier );
		$settings = null === $row ? null : json_decode( (string) ( $row['settings'] ?? '' ), true );
		$settings = is_array( $settings ) ? $settings : array();
		$targets  = array();

		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $target ) {
			foreach ( is_array( $target ) ? $target : array( $target ) as $one ) {
				$targets[ (string) $one ] = true;
			}
		}

		$options = self::options( $settings['price_options'] ?? null );

		self::$ways[ $supplier ] = array(
			'direct' => isset( $targets[ self::SELLING ] ),
			'sale'   => isset( $targets[ self::SALE ] ),
		) + $options;

		return self::$ways[ $supplier ];
	}

	/**
	 * Saved options of the price destinations, completed: the purchase price as before (legacy), the selling
	 * and sale price include VAT, no rounding. The purchase price is rounded by the price rules.
	 *
	 * @param mixed $raw
	 * @return array{regular_price: array{tax: string}, selling_price: array{tax: string, rounding: string}, sale_price: array{tax: string, rounding: string}}
	 */
	public static function options( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$cost = (string) ( is_array( $raw[ self::COST ] ?? null ) ? ( $raw[ self::COST ]['tax'] ?? '' ) : '' );
		$out  = array( self::COST => array( 'tax' => in_array( $cost, array( self::WITH, self::WITHOUT ), true ) ? $cost : self::LEGACY ) );

		foreach ( array( self::SELLING, self::SALE ) as $target ) {
			$one            = is_array( $raw[ $target ] ?? null ) ? $raw[ $target ] : array();
			$tax            = (string) ( $one['tax'] ?? self::WITH );
			$rounding       = (string) ( $one['rounding'] ?? Calculator::NONE );
			$out[ $target ] = array(
				'tax'      => in_array( $tax, array( self::WITH, self::WITHOUT ), true ) ? $tax : self::WITH,
				'rounding' => array_key_exists( $rounding, array( Calculator::NONE => 1, Calculator::NINES => 1, Calculator::WHOLE => 1 ) ) ? $rounding : Calculator::NONE,
			);
		}

		return $out;
	}

	/**
	 * The price to store for a supplier's selling or sale price: VAT turned as the shop keeps its prices,
	 * rounded on the customer's price as chosen. Null for a value that is no price.
	 *
	 * @param array{tax: string, rounding: string} $option
	 */
	public static function stored( float $value, array $option, ?\WC_Product $product, float $vat ): ?float {
		if ( $value <= 0 ) {
			return null;
		}

		$taxes = function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();
		$rate  = $taxes ? self::rate( $product ) : max( 0.0, $vat );
		$gross = self::WITH === $option['tax'] ? $value : $value * ( 1 + $rate / 100 );

		if ( Calculator::NONE !== $option['rounding'] ) {
			$gross = Calculator::round( $gross, $option['rounding'] );
		}

		// Prices kept without tax: the customer's price less the product's rate, kept exact to 4 places.
		if ( $taxes && ! wc_prices_include_tax() && $rate > 0 ) {
			return round( $gross / ( 1 + $rate / 100 ), 4 );
		}

		return round( $gross, Calculator::NONE === $option['rounding'] && self::WITH !== $option['tax'] ? 4 : 2 );
	}

	/**
	 * The regular price of an offer as the shop stores it, or null when it gives none (the product keeps its
	 * price): the selling price when it is mapped, else the purchase price with the margins. A purchase price
	 * kept as before (legacy) gives '' for 0, as it always did.
	 *
	 * @param array<string, mixed>                                              $way     of().
	 * @param array{margin: float, min_profit: float, vat: float, rounding: string} $pricing Margins::pricing().
	 */
	public static function regular( ?\WC_Product $product, array $way, ?float $cost, ?float $retail, array $pricing ): ?string {
		if ( $way['direct'] ) {
			$price = null === $retail ? null : self::stored( $retail, $way[ self::SELLING ], $product, (float) $pricing['vat'] );

			return null === $price ? null : (string) wc_format_decimal( $price );
		}

		if ( null === $cost ) {
			return null;
		}

		$tax = (string) ( $way[ self::COST ]['tax'] ?? self::LEGACY );

		if ( self::LEGACY === $tax ) {
			$price = Calculator::price( $cost, $pricing );

			return $price > 0 ? (string) wc_format_decimal( $price ) : '';
		}

		if ( $cost <= 0 ) {
			return null;
		}

		// The purchase price without VAT, the margins on it, then VAT once as the shop keeps its prices.
		$taxes = function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();
		$rate  = $taxes ? self::rate( $product ) : max( 0.0, (float) $pricing['vat'] );
		$net   = self::WITH === $tax ? $cost / ( 1 + $rate / 100 ) : $cost;
		$price = self::stored(
			Calculator::net( $net, $pricing ),
			array(
				'tax'      => self::WITHOUT,
				'rounding' => (string) $pricing['rounding'],
			),
			$product,
			(float) $pricing['vat']
		);

		return null === $price ? null : (string) wc_format_decimal( $price );
	}

	/**
	 * The regular price an offer would give the product, for comparing offers of suppliers that price in
	 * different ways (Offers::pick()); null when it gives none.
	 */
	public static function quote( object $offer, ?\WC_Product $product ): ?float {
		$supplier = (string) $offer->supplier;
		$cost     = null === $offer->cost ? null : (float) $offer->cost;
		$retail   = isset( $offer->retail ) && null !== $offer->retail ? (float) $offer->retail : null;

		if ( null !== $cost && $cost <= 0 ) {
			$cost = null; // No price, never a price of 0.
		}

		$price = self::regular( $product, self::of( $supplier ), $cost, $retail, Margins::pricing( $supplier, Margins::decode_path( (string) $offer->category_path ), (string) $offer->brand, (string) $offer->sku ) );

		return null === $price || '' === $price || (float) $price <= 0 ? null : (float) $price;
	}

	/**
	 * The base tax rate of the product's class (percent; the standard class without a product); 0 for a
	 * product that is not taxed.
	 */
	private static function rate( ?\WC_Product $product ): float {
		if ( ( null !== $product && 'taxable' !== $product->get_tax_status( 'edit' ) ) || ! class_exists( 'WC_Tax' ) ) {
			return 0.0;
		}

		$rate = 0.0;

		foreach ( \WC_Tax::get_base_tax_rates( null === $product ? '' : $product->get_tax_class( 'edit' ) ) as $one ) {
			$rate += (float) ( $one['rate'] ?? 0 );
		}

		return max( 0.0, $rate );
	}

	/**
	 * The sale price after the supplier's mapped sale price: null unknown (nothing changes), 0 a confirmed end,
	 * above 0 a sale. Only a sale Connect wrote itself is changed or taken away; a sale the shop set (another
	 * value, its own dates) stays. A sale not below the regular price is no sale: it is not written, and one
	 * Connect wrote before that is no longer below it goes.
	 */
	public static function sale( \WC_Product $product, ?float $sale, array $option, float $vat ): void {
		if ( null === $sale ) {
			return;
		}

		$applied = (string) $product->get_meta( self::APPLIED, true );
		$current = (string) $product->get_sale_price( 'edit' );
		$regular = (string) $product->get_regular_price( 'edit' );
		$ours    = '' !== $applied && $current === $applied;

		// The shop changed or removed Connect's sale: from now on it is the shop's.
		if ( '' !== $applied && ! $ours ) {
			$product->delete_meta_data( self::APPLIED );

			// Only the mark changes, which the writer's check of changed properties does not see.
			if ( $product->get_id() > 0 ) {
				$product->save_meta_data();
			}

			return;
		}

		$price = $sale > 0 ? self::stored( $sale, $option, $product, $vat ) : null;
		$valid = null !== $price && '' !== $regular && $price < (float) $regular;

		if ( ! $valid ) {
			// A confirmed end, or Connect's sale no longer below the regular price: Connect's own sale goes.
			if ( $ours ) {
				$product->set_sale_price( '' );
				$product->delete_meta_data( self::APPLIED );
			}

			return;
		}

		// A sale of the shop's own (no mark of Connect's) is never replaced.
		if ( '' !== $current && ! $ours ) {
			return;
		}

		if ( ! $ours && ( null !== $product->get_date_on_sale_from( 'edit' ) || null !== $product->get_date_on_sale_to( 'edit' ) ) ) {
			return;
		}

		$value = wc_format_decimal( $price );

		$product->set_sale_price( $value );
		$product->update_meta_data( self::APPLIED, (string) $product->get_sale_price( 'edit' ) );
	}
}
