<?php
/**
 * A supplier's own settings, kept apart from its profile so importing a template again never
 * wipes them: category mapping, margins per category, brand and article, the default margin,
 * what happens to unmapped categories and which categories stay out of the shop. Option
 * cbc_rules_<supplier>.
 *
 * Paths are matched folded (lower case, no diacritics, single spaces), so "Računala" and
 * "racunala" are one category. A child takes its parent's mapping and margin unless it has its
 * own: the longest matching prefix wins, separately for the mapping and for the margin.
 *
 * A brand (by its folded name) has a margin of its own and/or margins within the supplier's
 * categories (by category key, so two categories of one name under other parents stay apart):
 * brands[fold] = { name, margin: ?float, categories: { key: { path, margin } } }.
 *
 * Pricing (Pricing): the minimum profit, what the recommended price does and the rounding
 * (pricing, Pricing::clean()), and the exchange rates the shop typed for the supplier's currencies
 * (rates: { "USD": 0.92 }: 1 unit of the supplier's currency in the shop's). None of them set: the
 * price as before.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class Rules {

	private const OPTION = 'cbc_rules_';

	public const UNMAPPED = array( 'skip', 'mirror' );

	/** Separator of path levels in CLI input and output. */
	public const SEPARATOR = ' > ';

	/** Rules for the offer that goes on a product several suppliers share (Offers). */
	public const WINNER_RULES = array( 'price', 'dearest', 'most_stock', 'priority' );

	/** @var array{unmapped: string, default_margin: ?float, categories: array, excluded: array, brands: array, skus: array, mirrored: array, winner_rule: string, priority: int, enabled: bool, offer_interval: int, content_interval: int, pricing: array, rates: array} */
	public array $data;

	/** The unticked categories changed: save() sends the staged rows through the next offer run. */
	private bool $reapply = false;

	/**
	 * @param string $currency The supplier's currency (Profile::$currency; '' is the shop's).
	 */
	private function __construct( public string $supplier, private ?float $fallback, public bool $brand_level, public bool $article_level, private string $currency = '' ) {
		$stored     = get_option( self::OPTION . $supplier, array() );
		$this->data = array_merge(
			array(
				'unmapped'       => 'skip',
				'default_margin' => null,
				'categories'     => array(),
				// Unticked categories by key (with their descendants): their products stay out of the shop.
				'excluded'       => array(),
				'brands'         => array(),
				'skus'           => array(),
				'mirrored'       => array(),
				'winner_rule'    => 'price',
				'priority'       => 0,
				// Schedule (step 6): off until the shop turns it on; intervals in seconds.
				'enabled'          => false,
				'offer_interval'   => 3600,
				'content_interval' => 86400,
				'pricing'          => array(),
				'rates'            => array(),
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * @param Profile   $profile The supplier; its default_margin is only the fallback.
	 * @param bool|null $brand   Brand margins count; null asks the license.
	 * @param bool|null $article Article margins count; null asks the license.
	 */
	public static function for( Profile $profile, ?bool $brand = null, ?bool $article = null ): self {
		return new self( $profile->id, $profile->default_margin, $brand ?? Offers::licensed( License::allows_brand_margin() ), $article ?? Offers::licensed( License::allows_article_margin() ), $profile->currency );
	}

	public static function shop_currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
	}

	/** The pricing rules, unset ones as before (Pricing::NONE). */
	public function pricing(): array {
		return array_merge( Pricing::NONE, array_intersect_key( (array) $this->data['pricing'], Pricing::NONE ) );
	}

	/** The currency of a staged row's prices: its own (a mapped currency), else the supplier's, else the shop's. */
	public function currency( array $item ): string {
		$own = strtoupper( (string) ( $item['currency'] ?? '' ) );

		return '' !== $own ? $own : ( '' !== $this->currency ? $this->currency : self::shop_currency() );
	}

	/** 1 unit of the currency in the shop's: 1 for the shop's own, the typed rate, or null (none: no price). */
	public function rate( string $currency ): ?float {
		if ( '' === $currency || $currency === self::shop_currency() ) {
			return 1.0;
		}

		$rate = $this->data['rates'][ $currency ] ?? null;

		return is_numeric( $rate ) && (float) $rate > 0 ? (float) $rate : null;
	}

	/**
	 * Sets or clears (null) the rate of a currency.
	 *
	 * @throws \ConnectByCode\Support\Invalid_Field When the code or the rate is not valid.
	 */
	public function set_rate( string $currency, ?float $rate, string $field = 'rate' ): void {
		if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) || ( null !== $rate && ( $rate <= 0 || $rate >= 100000 ) ) ) {
			throw new \ConnectByCode\Support\Invalid_Field( __( 'Tečaj mora biti broj veći od 0 (vrijednost 1 jedinice valute dobavljača u valuti trgovine).', 'connect-by-code' ), $field ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( null === $rate ) {
			unset( $this->data['rates'][ $currency ] );
		} else {
			$this->data['rates'][ $currency ] = round( $rate, 6 );
		}
	}

	public function save(): void {
		update_option( self::OPTION . $this->supplier, $this->data, false );

		if ( $this->reapply ) {
			Staging::reapply( $this->supplier );
			$this->reapply = false;
		}
	}

	public static function delete( string $supplier ): void {
		delete_option( self::OPTION . $supplier );
	}

	public static function fold( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		return remove_accents( mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ) ) );
	}

	/**
	 * @param string[] $path Levels.
	 */
	public static function key( array $path ): string {
		return implode( self::SEPARATOR, array_map( array( self::class, 'fold' ), $path ) );
	}

	/**
	 * @return string[] Levels of a path typed as "A > B".
	 */
	public static function split( string $path ): array {
		return array_values( array_filter( array_map( 'trim', explode( '>', $path ) ), 'strlen' ) );
	}

	/**
	 * A margin from user input, as a share.
	 *
	 * @throws \InvalidArgumentException When it is not a share between 0 and 10.
	 */
	public static function share( $value ): float {
		if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value >= 10 ) {
			throw new \InvalidArgumentException( __( 'Marža mora biti udio između 0 i 10 (npr. 0.2 za 20 %).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return (float) $value;
	}

	public function default_margin(): ?float {
		return $this->data['default_margin'] ?? $this->fallback;
	}

	/**
	 * Mapping and margin of a supplier path, each from the longest prefix that has one.
	 *
	 * @param string[] $path Levels.
	 * @return array{term: int, term_from: string, margin: ?float, margin_from: string} *_from: key of the node it came from.
	 */
	public function category( array $path ): array {
		$out = array(
			'term'        => 0,
			'term_from'   => '',
			'margin'      => null,
			'margin_from' => '',
		);

		for ( $depth = count( $path ); $depth > 0; $depth-- ) {
			$key  = self::key( array_slice( $path, 0, $depth ) );
			$rule = $this->data['categories'][ $key ] ?? null;

			if ( ! $rule ) {
				continue;
			}

			if ( '' === $out['term_from'] && ! empty( $rule['term'] ) ) {
				$out['term']      = (int) $rule['term'];
				$out['term_from'] = $key;
			}

			if ( '' === $out['margin_from'] && isset( $rule['margin'] ) ) {
				$out['margin']      = (float) $rule['margin'];
				$out['margin_from'] = $key;
			}
		}

		return $out;
	}

	/**
	 * Article > brand in the deepest category of the path that has one > brand > category >
	 * default; article and brand only when the plan allows them. 0 is a margin, null none.
	 *
	 * @param string[] $path Category levels.
	 * @return array{margin: ?float, level: string} level: sku, brand_category, brand, category, default or '' (none).
	 */
	public function margin( string $sku, string $brand, array $path ): array {
		if ( $this->article_level && isset( $this->data['skus'][ $sku ] ) ) {
			return array( 'margin' => (float) $this->data['skus'][ $sku ], 'level' => 'sku' );
		}

		$rule = $this->brand_level ? ( $this->data['brands'][ self::fold( $brand ) ] ?? null ) : null;

		if ( $rule ) {
			for ( $depth = count( $path ); $depth > 0 && ! empty( $rule['categories'] ); $depth-- ) {
				$own = $rule['categories'][ self::key( array_slice( $path, 0, $depth ) ) ]['margin'] ?? null;

				if ( null !== $own ) {
					return array( 'margin' => (float) $own, 'level' => 'brand_category' );
				}
			}

			if ( isset( $rule['margin'] ) ) {
				return array( 'margin' => (float) $rule['margin'], 'level' => 'brand' );
			}
		}

		$category = $this->category( $path )['margin'];

		if ( null !== $category ) {
			return array( 'margin' => $category, 'level' => 'category' );
		}

		$default = $this->default_margin();

		return array( 'margin' => $default, 'level' => null === $default ? '' : 'default' );
	}

	/**
	 * Sets or clears (null) a category's own mapping and margin; keys left out stay as they are.
	 *
	 * @param string[] $path    Levels.
	 * @param array    $changes term (int|null) and/or margin (float|null).
	 */
	public function set_category( array $path, array $changes ): void {
		$key  = self::key( $path );
		$rule = array_merge( array( 'term' => null, 'margin' => null ), $this->data['categories'][ $key ] ?? array(), $changes );

		$rule['path'] = implode( self::SEPARATOR, $path );

		if ( null === $rule['term'] && null === $rule['margin'] ) {
			unset( $this->data['categories'][ $key ] );
		} else {
			$this->data['categories'][ $key ] = $rule;
		}
	}

	/** Whether a supplier path stays out of the shop: it or one of its parents is unticked. */
	public function excluded( array $path ): bool {
		for ( $depth = count( $path ); $depth > 0; $depth-- ) {
			if ( isset( $this->data['excluded'][ self::key( array_slice( $path, 0, $depth ) ) ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Replaces the unticked categories. Rows are applied only when their hash changes, so a change
	 * here makes the next offer run go over every staged row once: an unticked category's offers go
	 * out of stock (never deleted) and a ticked one's come back.
	 *
	 * @param string[][] $paths Paths of the unticked categories.
	 */
	public function set_excluded( array $paths ): void {
		$set = array();

		foreach ( $paths as $path ) {
			$set[ self::key( $path ) ] = implode( self::SEPARATOR, $path );
		}

		ksort( $set );
		$this->reapply          = $this->reapply || array_keys( $set ) !== array_keys( (array) $this->data['excluded'] );
		$this->data['excluded'] = $set;
	}

	/**
	 * Sets or clears (null) a brand's margin, or its margin within a category; the other margins of
	 * the brand stay.
	 *
	 * @param string[] $path Category levels; none: the whole brand.
	 */
	public function set_brand( string $brand, ?float $margin, array $path = array() ): void {
		$fold = self::fold( $brand );
		$rule = $this->data['brands'][ $fold ] ?? array( 'name' => $brand, 'margin' => null );

		if ( ! $path ) {
			$rule['margin'] = $margin;
		} elseif ( null === $margin ) {
			unset( $rule['categories'][ self::key( $path ) ] );
		} else {
			$rule['categories'][ self::key( $path ) ] = array(
				'path'   => implode( self::SEPARATOR, $path ),
				'margin' => $margin,
			);
		}

		if ( empty( $rule['categories'] ) ) {
			unset( $rule['categories'] );
		}

		if ( '' === $fold || ( null === $rule['margin'] && empty( $rule['categories'] ) ) ) {
			unset( $this->data['brands'][ $fold ] );
		} else {
			$this->data['brands'][ $fold ] = $rule;
		}
	}

	public function set_sku( string $sku, ?float $margin ): void {
		if ( null === $margin ) {
			unset( $this->data['skus'][ $sku ] );
		} else {
			$this->data['skus'][ $sku ] = $margin;
		}
	}

	public function set_default( ?float $margin ): void {
		$this->data['default_margin'] = $margin;
	}

	public function set_unmapped( string $mode ): void {
		$this->data['unmapped'] = in_array( $mode, self::UNMAPPED, true ) ? $mode : 'skip';
	}

	public function mirrored( string $key ): int {
		return (int) ( $this->data['mirrored'][ $key ] ?? 0 );
	}

	public function remember_mirror( string $key, int $term ): void {
		$this->data['mirrored'][ $key ] = $term;
	}

	/**
	 * Fingerprint of everything that decides prices and categories. When it changes, apply runs a
	 * recalculation pass over the supplier's products. The mirror memory is derived, so left out.
	 */
	public function hash(): string {
		$categories = array_map( static fn( $r ) => array( $r['term'] ?? null, $r['margin'] ?? null ), $this->data['categories'] );
		// A brand with margins in categories adds them; one without keeps the hash it had.
		$brands = array_map(
			static function ( $b ) {
				$in = array_map( static fn( $c ) => $c['margin'], $b['categories'] ?? array() );
				ksort( $in );

				return $in ? array( $b['margin'], $in ) : $b['margin'];
			},
			$this->data['brands']
		);
		$skus       = $this->data['skus'];

		ksort( $categories );
		ksort( $brands );
		ksort( $skus );

		$parts = array(
			$this->data['unmapped'],
			$this->default_margin(),
			$categories,
			$this->brand_level ? $brands : null,
			$this->article_level ? $skus : null,
			Pricing::tax_key(),
		);

		// Only when set, so the hash of rules saved before step 5 stays the same.
		if ( 'price' !== $this->data['winner_rule'] || 0 !== (int) $this->data['priority'] ) {
			$parts[] = array( $this->data['winner_rule'], (int) $this->data['priority'] );
		}

		// Pricing and rates the same way: a supplier without them keeps its hash (no recalculation).
		$rates = (array) $this->data['rates'];
		ksort( $rates );

		$foreign = '' !== $this->currency && self::shop_currency() !== $this->currency ? $this->currency : '';

		if ( Pricing::NONE !== $this->pricing() || $rates || '' !== $foreign ) {
			$parts[] = array( $this->pricing(), $rates, $foreign );
		}

		return md5( (string) wp_json_encode( $parts ) );
	}
}
