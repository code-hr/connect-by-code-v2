<?php
/**
 * Price rules per supplier: its own margin, minimum profit, VAT and rounding over the ones in Postavke,
 * a margin per supplier category, on Pro and Business a margin per brand, for the whole supplier or
 * for one category of it, and on Business a margin per article, by the supplier's SKU.
 *
 * Order for the margin: the article, then the brand in the deepest category of the product with such
 * a margin, then the brand for the whole supplier, then the deepest category with a margin, then the
 * supplier, then Postavke. A brand always wins over a category. An empty field passes to the next one;
 * 0 is a real 0 %. Margins the plan does not cover stay stored and count again once such a plan is
 * active.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Catalog;

defined( 'ABSPATH' ) || exit;

class Margins {

	private const OPTION = 'cbc_margins';

	private const AMOUNTS = array( 'margin', 'min_profit', 'vat' );

	private const MAX = 10000.0;

	private const BRAND_LENGTH = 191;

	/** Room for the SKU in cbc_products. */
	private const SKU_LENGTH = 64;

	/** Room for the category path in cbc_products. */
	private const PATH_LENGTH = 400;

	/** @var array<string, array<string, mixed>> Cleaned rules per supplier for this request. */
	private static array $rules = array();

	private static ?bool $brands = null;

	private static ?bool $articles = null;

	/**
	 * @return array{pricing: array{margin: float|null, min_profit: float|null, vat: float|null, rounding: string|null}, categories: array<string, float>, brands: array<string, float>, brand_categories: array<string, array<string, float>>, articles: array<string, float>}
	 */
	public static function get( string $supplier ): array {
		if ( ! isset( self::$rules[ $supplier ] ) ) {
			$all                      = self::all();
			self::$rules[ $supplier ] = self::clean( is_array( $all[ $supplier ] ?? null ) ? $all[ $supplier ] : array() );
		}

		return self::$rules[ $supplier ];
	}

	/**
	 * Read again on the next get() (a background job after margins changed in another request).
	 */
	public static function reread(): void {
		self::$rules    = array();
		self::$brands   = null;
		self::$articles = null;
	}

	/**
	 * Brand and article margins stay as they were while the plan does not cover them.
	 *
	 * @param array<string, mixed> $raw {pricing, categories, brands, brand_categories, articles} as the wizard sends them.
	 * @return bool Whether a price rule changed.
	 */
	public static function save( string $supplier, array $raw ): bool {
		$before = self::get( $supplier );
		$after  = self::clean( $raw );

		if ( ! License::allows_brand_margin() ) {
			$after['brands']           = $before['brands'];
			$after['brand_categories'] = $before['brand_categories'];
		}

		if ( ! License::allows_article_margin() ) {
			$after['articles'] = $before['articles'];
		}

		$all              = self::all();
		$all[ $supplier ] = $after;

		update_option( self::OPTION, $all, false );
		self::$rules[ $supplier ] = $after;

		return $before !== $after;
	}

	/**
	 * Price rules for one product.
	 *
	 * @param list<string> $path Supplier category ids from the top down to the product's own.
	 * @param string       $sku  The supplier's SKU, for a margin on this one article.
	 * @return array{margin: float, min_profit: float, vat: float, rounding: string}
	 */
	public static function pricing( string $supplier, array $path, string $brand, string $sku = '' ): array {
		$pricing = self::explain( $supplier, $path, $brand, $sku );

		unset( $pricing['source'] );

		return $pricing;
	}

	/**
	 * Same rules as pricing(), plus which margin won.
	 *
	 * @param list<string> $path
	 * @return array{margin: float, min_profit: float, vat: float, rounding: string, source: string}
	 */
	public static function explain( string $supplier, array $path, string $brand, string $sku = '' ): array {
		$rules   = self::get( $supplier );
		$pricing = Settings::pricing();
		$source  = 'settings';

		if ( null !== $rules['pricing']['margin'] ) {
			$source = 'supplier';
		}

		foreach ( $rules['pricing'] as $key => $value ) {
			if ( null !== $value ) {
				$pricing[ $key ] = $value;
			}
		}

		foreach ( $path as $category ) {
			if ( isset( $rules['categories'][ $category ] ) ) {
				$pricing['margin'] = $rules['categories'][ $category ];
				$source            = 'category';
			}
		}

		if ( self::brand_margins_on() ) {
			if ( isset( $rules['brands'][ $brand ] ) ) {
				$pricing['margin'] = $rules['brands'][ $brand ];
				$source            = 'brand';
			}

			foreach ( $path as $category ) {
				if ( isset( $rules['brand_categories'][ $brand ][ $category ] ) ) {
					$pricing['margin'] = $rules['brand_categories'][ $brand ][ $category ];
					$source            = 'brand';
				}
			}
		}

		if ( '' !== $sku && isset( $rules['articles'][ $sku ] ) && self::article_margins_on() ) {
			$pricing['margin'] = $rules['articles'][ $sku ];
			$source            = 'article';
		}

		$pricing['source'] = $source;

		return $pricing;
	}

	/**
	 * @param list<string> $path
	 */
	public static function encode_path( array $path ): string {
		$json = (string) wp_json_encode( array_values( $path ) );

		while ( strlen( $json ) > self::PATH_LENGTH && count( $path ) > 1 ) {
			array_shift( $path );
			$json = (string) wp_json_encode( array_values( $path ) );
		}

		return strlen( $json ) > self::PATH_LENGTH ? '[]' : $json;
	}

	/**
	 * @return list<string>
	 */
	public static function decode_path( string $json ): array {
		$path = '' === $json ? null : json_decode( $json, true );

		return is_array( $path ) ? array_values( array_filter( array_map( array( Catalog::class, 'category_id' ), $path ) ) ) : array();
	}

	/**
	 * A brand as the server names it, also with no brand at all.
	 *
	 * @param mixed $value
	 */
	public static function brand( $value ): string {
		return is_scalar( $value ) ? mb_substr( trim( wp_check_invalid_utf8( (string) $value ) ), 0, self::BRAND_LENGTH ) : '';
	}

	/**
	 * A SKU as cbc_products keeps it.
	 *
	 * @param mixed $value
	 */
	public static function sku( $value ): string {
		return is_scalar( $value ) ? mb_substr( trim( wp_check_invalid_utf8( (string) $value ) ), 0, self::SKU_LENGTH ) : '';
	}

	/**
	 * Every margin of a removed supplier, its article margins too.
	 */
	public static function forget( string $supplier ): void {
		$all = self::all();

		if ( isset( $all[ $supplier ] ) ) {
			unset( $all[ $supplier ] );
			update_option( self::OPTION, $all, false );
		}

		unset( self::$rules[ $supplier ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * The plan once per request: reading the license decrypts the stored connection.
	 */
	private static function brand_margins_on(): bool {
		if ( null === self::$brands ) {
			self::$brands = License::allows_brand_margin();
		}

		return self::$brands;
	}

	private static function article_margins_on(): bool {
		if ( null === self::$articles ) {
			self::$articles = License::allows_article_margin();
		}

		return self::$articles;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array{pricing: array{margin: float|null, min_profit: float|null, vat: float|null, rounding: string|null}, categories: array<string, float>, brands: array<string, float>, brand_categories: array<string, array<string, float>>, articles: array<string, float>}
	 */
	private static function clean( array $raw ): array {
		$pricing = is_array( $raw['pricing'] ?? null ) ? $raw['pricing'] : array();
		$out     = array(
			'pricing'          => array(),
			'categories'       => array(),
			'brands'           => array(),
			'brand_categories' => array(),
			'articles'         => array(),
		);

		foreach ( self::AMOUNTS as $key ) {
			$out['pricing'][ $key ] = self::amount( $pricing[ $key ] ?? null );
		}

		$rounding                   = $pricing['rounding'] ?? null;
		$out['pricing']['rounding'] = in_array( $rounding, array( Calculator::NONE, Calculator::NINES, Calculator::WHOLE ), true ) ? $rounding : null;

		foreach ( is_array( $raw['categories'] ?? null ) ? $raw['categories'] : array() as $category => $margin ) {
			$id     = Catalog::category_id( $category );
			$margin = self::amount( $margin );

			if ( '' !== $id && null !== $margin ) {
				$out['categories'][ $id ] = $margin;
			}
		}

		foreach ( is_array( $raw['brands'] ?? null ) ? $raw['brands'] : array() as $brand => $margin ) {
			$margin = self::amount( $margin );

			if ( null !== $margin ) {
				$out['brands'][ self::brand( $brand ) ] = $margin;
			}
		}

		foreach ( is_array( $raw['brand_categories'] ?? null ) ? $raw['brand_categories'] : array() as $brand => $categories ) {
			$margins = array();

			foreach ( is_array( $categories ) ? $categories : array() as $category => $margin ) {
				$id     = Catalog::category_id( $category );
				$margin = self::amount( $margin );

				if ( '' !== $id && null !== $margin ) {
					$margins[ $id ] = $margin;
				}
			}

			if ( array() !== $margins ) {
				ksort( $margins, SORT_STRING );
				$out['brand_categories'][ self::brand( $brand ) ] = $margins;
			}
		}

		foreach ( is_array( $raw['articles'] ?? null ) ? $raw['articles'] : array() as $sku => $margin ) {
			$sku    = self::sku( $sku );
			$margin = self::amount( $margin );

			if ( '' !== $sku && null !== $margin ) {
				$out['articles'][ $sku ] = $margin;
			}
		}

		ksort( $out['categories'], SORT_STRING );
		ksort( $out['brands'], SORT_STRING );
		ksort( $out['brand_categories'], SORT_STRING );
		ksort( $out['articles'], SORT_STRING );

		return $out;
	}

	/**
	 * A percentage or an amount; an empty field gives null.
	 *
	 * @param mixed $value
	 */
	private static function amount( $value ): ?float {
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = str_replace( ',', '.', trim( $value ) );

		return is_numeric( $value ) ? round( min( self::MAX, max( 0.0, (float) $value ) ), 4 ) : null;
	}
}
