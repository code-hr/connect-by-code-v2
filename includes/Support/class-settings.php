<?php
/**
 * The plugin's settings (page Postavke) and the one resolver of a supplier's product rules.
 *
 *   global rules        product rules (new products, existing products, the shop's own products):
 *                       every supplier that uses the global settings follows them as they are now
 *   custom rules        a supplier's own copy of the product rules (its tab Postavke); going back to
 *                       the global ones keeps the copy for later
 *   new supplier values default margin, winner rule, pricing (minimum profit, recommended price,
 *                       rounding: Pricing) and schedule: copied once when a supplier is added
 *                       (Wizard), never inherited afterwards
 *   plugin              uninstall erases the plugin's data or not
 *
 * Product rules say what happens to a product; the supplier's mapping says how its stock is read
 * (Stock). A rule is read once per job (for()), never per product.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Import\Pricing;
use ConnectByCode\Schedule\Scheduler;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'cbc_settings';

	/** Supplier rules are kept with its other rules (Rules), so removing the supplier removes them. */
	private const RULES = 'cbc_rules_';

	public const TABS = array( 'products', 'prices', 'sync', 'general', 'advanced' );

	/** Statuses a new product may get (WordPress post statuses WooCommerce shows). */
	public const STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	/** The shop's own products with the same SKU (the only identity; never the EAN): left alone, price and stock, or every mapped field. */
	public const ADOPT = array( 'none', 'offer', 'full' );

	/** What may happen to an existing product in each situation (Lifecycle). */
	public const SITUATIONS = array(
		'out_of_stock' => array( 'unavailable', 'draft', 'trash' ),
		'gone'         => array( 'unavailable', 'draft', 'trash' ),
		'excluded'     => array( 'unavailable', 'draft', 'trash' ),
		'paused'       => array( 'keep', 'unavailable', 'draft', 'trash' ),
		'removed'      => array( 'unavailable', 'draft', 'trash', 'keep' ),
	);

	/** Product rules: global, or a supplier's own. */
	public const PRODUCT = array(
		'create'            => true,
		'skip_out_of_stock' => false,
		'skip_no_image'     => false,
		'backorder'         => true,
		'status'            => 'publish',
		'adopt'             => 'none',
		'out_of_stock'      => 'unavailable',
		'gone'              => 'unavailable',
		'excluded'          => 'unavailable',
		'paused'            => 'keep',
		'removed'           => 'unavailable',
	);

	/** Values a new supplier starts with. */
	public const NEW_SUPPLIER = array(
		'margin'           => null,
		'winner_rule'      => 'price',
		'pricing'          => Pricing::NONE,
		'offer_interval'   => 3600,
		'content_interval' => 86400,
	);

	/**
	 * The markup of every supplier's prices while WooCommerce taxes are off (Pricing::tax()): global,
	 * for existing and new suppliers alike.
	 */
	public const TAX = array(
		'tax_markup'      => false,
		'tax_markup_rate' => null,
	);

	/** Which keys each tab saves; a tab never touches another's. */
	private const KEYS = array(
		'products' => array( 'create', 'skip_out_of_stock', 'skip_no_image', 'backorder', 'status', 'adopt', 'out_of_stock', 'gone', 'excluded', 'paused', 'removed' ),
		'prices'   => array( 'margin', 'winner_rule' ),
		'sync'     => array( 'offer_interval', 'content_interval' ),
		'advanced' => array( 'erase' ),
	);

	/** @var array<string, array> Product rules by supplier, for this request. */
	private static array $cache = array();

	/** @return array Every global setting, defaults filled in. */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::PRODUCT, self::NEW_SUPPLIER, self::TAX, array( 'erase' => false ), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Saves the keys of one tab, validated; the others stay as they are.
	 *
	 * @throws \InvalidArgumentException When a value is not allowed.
	 */
	public static function save( string $tab, array $posted ): void {
		$keys = self::KEYS[ $tab ] ?? array();
		$all  = self::all();

		foreach ( $keys as $key ) {
			$all[ $key ] = self::clean( $key, $posted[ $key ] ?? null );
		}

		if ( 'prices' === $tab ) {
			$all['pricing'] = Pricing::clean( $posted );

			// Not sent while WooCommerce calculates taxes (the fields are off): what was set stays.
			if ( isset( $posted['tax_markup_rate'] ) ) {
				$rate = str_replace( ',', '.', trim( (string) $posted['tax_markup_rate'] ) );
				$on   = ! empty( $posted['tax_markup'] );

				if ( ( $on || '' !== $rate ) && ( ! is_numeric( $rate ) || (float) $rate <= 0 || (float) $rate >= 100 ) ) {
					throw new Invalid_Field( __( 'Uvećanje cijene je postotak veći od 0 i manji od 100 (npr. 25).', 'connect-by-code' ), 'tax_markup_rate' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$all['tax_markup']      = $on;
				$all['tax_markup_rate'] = '' === $rate ? null : round( (float) $rate, 4 );
			}
		}

		update_option( self::OPTION, $all, false );
		self::$cache = array();
	}

	/**
	 * The product rules a supplier follows now: its own when it uses them, otherwise the global ones.
	 *
	 * @return array Settings::PRODUCT keys.
	 */
	public static function for( string $supplier ): array {
		if ( ! isset( self::$cache[ $supplier ] ) ) {
			$own                       = self::custom( $supplier );
			self::$cache[ $supplier ] = $own['custom'] ? array_merge( self::PRODUCT, array_intersect_key( self::all(), self::PRODUCT ), $own['values'] ) : array_intersect_key( self::all(), self::PRODUCT );
		}

		return self::$cache[ $supplier ];
	}

	/** @return array{custom: bool, values: array} The supplier's own product rules and whether it uses them. */
	public static function custom( string $supplier ): array {
		$rules = get_option( self::RULES . $supplier, array() );
		$own   = is_array( $rules['products'] ?? null ) ? $rules['products'] : array();

		return array(
			'custom' => ! empty( $own['custom'] ),
			'values' => array_intersect_key( (array) ( $own['values'] ?? array() ), self::PRODUCT ),
		);
	}

	/**
	 * The supplier's own product rules: on (with these values) or off (the values stay for later).
	 *
	 * @throws \InvalidArgumentException When a value is not allowed.
	 */
	public static function save_custom( string $supplier, bool $custom, ?array $posted = null ): void {
		$rules  = get_option( self::RULES . $supplier, array() );
		$rules  = is_array( $rules ) ? $rules : array();
		$values = self::custom( $supplier )['values'];

		if ( null !== $posted ) {
			$values = array();

			foreach ( self::KEYS['products'] as $key ) {
				$values[ $key ] = self::clean( $key, $posted[ $key ] ?? null );
			}
		} elseif ( $custom && ! $values ) {
			// First time on: the global rules as they are now.
			$values = array_intersect_key( self::all(), self::PRODUCT );
		}

		$rules['products'] = array(
			'custom' => $custom,
			'values' => $values,
		) + ( is_array( $rules['products'] ?? null ) ? $rules['products'] : array() );

		update_option( self::RULES . $supplier, $rules, false );
		self::$cache = array();
	}

	/** The rule (Settings::ADOPT) by which the shop confirmed linking its own products to the supplier, or ''. */
	public static function adopted( string $supplier ): string {
		$rules = get_option( self::RULES . $supplier, array() );

		return (string) ( $rules['products']['adopted'] ?? '' );
	}

	/** Confirms linking the shop's own products to the supplier by this rule. */
	public static function adopt( string $supplier, string $adopt ): void {
		$rules                        = get_option( self::RULES . $supplier, array() );
		$rules                        = is_array( $rules ) ? $rules : array();
		$rules['products']            = is_array( $rules['products'] ?? null ) ? $rules['products'] : array();
		$rules['products']['adopted'] = $adopt;

		update_option( self::RULES . $supplier, $rules, false );
	}

	/**
	 * A value as it is stored.
	 *
	 * @param mixed $value Posted value.
	 * @throws \InvalidArgumentException When it is not allowed.
	 */
	private static function clean( string $key, $value ) {
		$text = is_scalar( $value ) ? trim( (string) $value ) : '';

		switch ( $key ) {
			case 'create':
			case 'skip_out_of_stock':
			case 'skip_no_image':
			case 'backorder':
			case 'erase':
				return in_array( $text, array( '1', 'true', 'on', 'yes' ), true );
			case 'margin':
				if ( '' === $text ) {
					return null;
				}

				if ( ! is_numeric( $text ) || (float) $text < 0 || (float) $text >= 1000 ) {
					throw new Invalid_Field( __( 'Zadana marža mora biti postotak između 0 i 999.', 'connect-by-code' ), $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				return round( (float) $text / 100, 6 );
			case 'offer_interval':
			case 'content_interval':
				$allowed = Scheduler::INTERVALS;
				break;
			case 'status':
				$allowed = self::STATUSES;
				break;
			case 'adopt':
				$allowed = self::ADOPT;
				break;
			case 'winner_rule':
				$allowed = array( 'price', 'dearest', 'most_stock', 'priority' );
				break;
			default:
				$allowed = self::SITUATIONS[ $key ] ?? array();
		}

		$found = array_search( $text, array_map( 'strval', $allowed ), true );

		if ( false === $found ) {
			/* translators: %s: setting */
			throw new Invalid_Field( sprintf( __( 'Vrijednost postavke „%s” nije dopuštena.', 'connect-by-code' ), $key ), $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $allowed[ $found ];
	}
}
