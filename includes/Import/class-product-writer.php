<?php
/**
 * The slow path, through WC_Product: new products and content changes. Products the plugin
 * created carry _cbc_supplier; only those ever get their content changed. Tags are product_tag
 * terms, made when missing; a shipping class only one the shop already has. A new product gets its
 * category here; later category changes go through Categories::assign(). Images come in step 9.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class Product_Writer {

	public const OWNER_META = '_cbc_supplier';

	/** EAN kept here when the shop has no GTIN field or another product already uses it. */
	public const EAN_META = '_cbc_ean';

	public function __construct( private Profile $profile ) {}

	/**
	 * @param array      $data  Staged row.
	 * @param float|null $price Regular price.
	 * @param int        $term  Shop category; 0 leaves the shop's default.
	 * @return int The new product id.
	 * @throws \Exception When WooCommerce refuses the product.
	 */
	public function create( array $data, ?float $price, int $term = 0 ): int {
		$product = new \WC_Product_Simple();

		$product->set_status( 'publish' );
		$product->set_sku( (string) $data['sku'] );
		$product->update_meta_data( self::OWNER_META, $this->profile->id );

		if ( null !== $price ) {
			$product->set_regular_price( (string) $price );
		}

		self::stock( $product, $data['stock'] ?? null, $data['in_stock'] ?? null );
		$this->content( $product, $data );

		if ( $term ) {
			$product->set_category_ids( array( $term ) );
		}

		// With usage tracking on, WooCommerce sends a "product published" pixel per product (about
		// 70 ms each). An import is not the merchant publishing; their own actions are still tracked.
		add_filter( 'pre_option_woocommerce_allow_tracking', array( self::class, 'no' ) );

		try {
			$id = $product->save();
		} finally {
			remove_filter( 'pre_option_woocommerce_allow_tracking', array( self::class, 'no' ) );
		}

		$this->brand( $id, (string) ( $data['brand'] ?? '' ) );

		return $id;
	}

	/**
	 * Content only: name, description, short description, EAN, brand, tags, attributes, weight,
	 * sizes and shipping class. Never price, stock or SKU.
	 */
	public function update_content( int $id, array $data ): bool {
		$product = wc_get_product( $id );

		if ( ! $product ) {
			return false;
		}

		$this->content( $product, $data );
		$product->save();
		$this->brand( $id, (string) ( $data['brand'] ?? '' ) );

		return true;
	}

	/**
	 * The shop product with this SKU and the supplier that created it ('' for one the shop made).
	 *
	 * @return array{0: int, 1: string} Product id (0: none) and creator.
	 */
	public function find_sku( string $sku ): array {
		$id = (int) wc_get_product_id_by_sku( $sku );

		return array( $id, $id ? self::creator( $id ) : '' );
	}

	/**
	 * A shop product with this EAN that is not one of ours (two skus of one supplier sharing an EAN
	 * stay two products).
	 *
	 * @return array{0: int, 1: string} Product id (0: none) and creator.
	 */
	public function find_ean( string $ean ): array {
		if ( '' === $ean ) {
			return array( 0, '' );
		}

		$id = function_exists( 'wc_get_product_id_by_global_unique_id' ) ? (int) wc_get_product_id_by_global_unique_id( $ean ) : 0;

		if ( ! $id ) {
			$ids = get_posts(
				array(
					'post_type'   => 'product',
					'post_status' => 'any',
					'meta_key'    => self::EAN_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'  => $ean, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'fields'      => 'ids',
					'numberposts' => 1,
				)
			);
			$id  = (int) ( $ids[0] ?? 0 );
		}

		return ( $id && ! $this->owned( $id ) ) ? array( $id, self::creator( $id ) ) : array( 0, '' );
	}

	public static function creator( int $id ): string {
		return (string) get_post_meta( $id, self::OWNER_META, true );
	}

	public static function no(): string {
		return 'no';
	}

	public function owned( int $id ): bool {
		return get_post_meta( $id, self::OWNER_META, true ) === $this->profile->id;
	}

	private function content( \WC_Product $product, array $data ): void {
		$product->set_name( (string) ( $data['name'] ?? '' ) );
		$product->set_description( self::html( (string) ( $data['description'] ?? '' ) ) );

		$this->ean( $product, (string) ( $data['ean'] ?? '' ) );

		$attributes = array();
		$position   = 0;

		foreach ( (array) ( $data['attributes'] ?? array() ) as $name => $value ) {
			$value = self::plain( (string) $value );
			$name  = self::plain( (string) $name );

			if ( '' === $name || '' === $value || '' === sanitize_title( $name ) ) {
				continue;
			}

			$attribute = new \WC_Product_Attribute();
			$attribute->set_name( $name );
			// WooCommerce separates values with |, so a | inside a value would split it.
			$attribute->set_options( array( str_replace( '|', '/', $value ) ) );
			$attribute->set_position( $position++ );
			$attribute->set_visible( true );
			$attribute->set_variation( false );

			$attributes[ sanitize_title( $name ) ] = $attribute;
		}

		$product->set_attributes( $attributes );

		// The fields below only when a source maps them now: one no longer mapped is left as it is.
		$mapped = array_merge( ...array_map( static fn( $s ) => array_keys( (array) $s['fields'] ), $this->profile->sources ) );
		$has    = static fn( string $field ) => in_array( $field, $mapped, true ) && array_key_exists( $field, $data );

		// Weight and sizes (Profile::targets()); one a feed leaves empty is emptied.
		foreach ( array_merge( Profile::fields( 'type', 'weight' ), Profile::fields( 'type', 'dimension' ) ) as $size ) {
			if ( $has( $size ) ) {
				$product->{'set_' . $size}( null === $data[ $size ] ? '' : wc_format_decimal( $data[ $size ] ) );
			}
		}

		if ( $has( 'short_description' ) ) {
			$product->set_short_description( self::html( (string) ( $data['short_description'] ?? '' ) ) );
		}

		// Tags as the feed lists them; a record without any never comes here (Normalizer).
		if ( $has( 'tags' ) && $data['tags'] ) {
			$product->set_tag_ids( self::tags( (array) $data['tags'] ) );
		}

		// A class the shop no longer has leaves the product's class as it is.
		if ( $has( 'shipping_class' ) ) {
			$class = null === $data['shipping_class'] ? null : get_term_by( 'slug', (string) $data['shipping_class'], 'product_shipping_class' );

			if ( null === $class || $class instanceof \WP_Term ) {
				$product->set_shipping_class_id( $class ? $class->term_id : 0 );
			}
		}
	}

	/**
	 * Ids of product tags by name: a tag the shop has (by slug or name) is used, a missing one made.
	 *
	 * @param string[] $names Tags.
	 * @return int[]
	 */
	private static function tags( array $names ): array {
		$ids = array();

		foreach ( $names as $name ) {
			$found = term_exists( (string) $name, 'product_tag' );
			$found = $found ? $found : wp_insert_term( (string) $name, 'product_tag' );

			// Made meanwhile by another request: WordPress says which one.
			if ( is_wp_error( $found ) ) {
				$found = array( 'term_id' => $found->get_error_data( 'term_exists' ) );
			}

			if ( ! empty( $found['term_id'] ) ) {
				$ids[] = (int) $found['term_id'];
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * GTIN field when it exists and the EAN is free; otherwise the plugin's own meta.
	 */
	private function ean( \WC_Product $product, string $ean ): void {
		if ( method_exists( $product, 'set_global_unique_id' ) ) {
			try {
				$product->set_global_unique_id( $ean );
				$product->delete_meta_data( self::EAN_META );

				return;
			} catch ( \WC_Data_Exception $e ) {
				// Another product has this GTIN: keep it on the side.
				$product->set_global_unique_id( '' );
			}
		}

		if ( '' === $ean ) {
			$product->delete_meta_data( self::EAN_META );
		} else {
			$product->update_meta_data( self::EAN_META, $ean );
		}
	}

	private function brand( int $id, string $brand ): void {
		if ( taxonomy_exists( 'product_brand' ) ) {
			wp_set_object_terms( $id, '' === $brand ? array() : array( $brand ), 'product_brand' );
		}
	}

	/**
	 * @param \WC_Product $product  Product.
	 * @param int|null    $stock    Quantity, or null when the supplier does not say.
	 * @param bool|null   $in_stock Status, derived from the quantity when null.
	 */
	private static function stock( \WC_Product $product, ?int $stock, ?bool $in_stock ): void {
		$product->set_manage_stock( null !== $stock );

		if ( null !== $stock ) {
			$product->set_stock_quantity( $stock );
		}

		$status = $in_stock ?? ( null !== $stock && $stock > 0 );

		$product->set_stock_status( $status ? 'instock' : 'outofstock' );
	}

	/**
	 * Supplier HTML without style and script blocks (ASBIS ships CSS in its descriptions), then
	 * what posts may contain.
	 */
	private static function html( string $html ): string {
		$html = preg_replace( '#<(style|script)\b[^>]*>.*?</\1>#is', '', $html ) ?? $html;

		return trim( wp_kses_post( $html ) );
	}

	private static function plain( string $value ): string {
		$value = preg_replace( '#<br\s*/?>#i', ', ', $value ) ?? $value;

		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
	}
}
