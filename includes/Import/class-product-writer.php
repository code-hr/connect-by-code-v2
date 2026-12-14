<?php
/**
 * The slow path, through WC_Product: new products and content changes. Products the plugin
 * created carry _cbc_supplier; only those ever get their content changed. Tags are product_tag
 * terms, made when missing; a shipping class only one the shop already has. A new product gets its
 * category here; later category changes go through Categories::assign(). Photos: Images, in the background.
 *
 * The shop's targets (Targets), only those it has now and the licence includes (shop()):
 *   global attribute  its terms (found by name or slug, made when missing, never guessed when two
 *                     fit) as a taxonomy attribute; the product's other attributes stay, a variation
 *                     attribute stays one
 *   taxonomy          its terms set in that taxonomy only, the same way
 *   ACF field         update_field(), only when the field's group is shown on this product
 *   meta              update_meta_data() of that key
 * A value the feed does not give leaves the product's as it is.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Product_Writer {

	public const OWNER_META = '_cbc_supplier';

	/** The shop asked that imports leave this product completely alone (V1 meta, kept). */
	public const LOCKED = '_cbc_locked';

	/** Price and stock still move. Name, text and images stay. V1 wrote both yes and 1. */
	public const PRICES_ONLY = '_cbc_prices_only';

	/** The local attributes the supplier's properties wrote last (their keys): only those are replaced. */
	public const ATTRS_META = '_cbc_attributes';

	/** The table of properties in the description sits between these (written again, never twice). */
	public const SPECS_OPEN  = '<!-- cbc:specs -->';
	public const SPECS_CLOSE = '<!-- /cbc:specs -->';

	/** EAN kept here when the shop has no GTIN field or another product already uses it. */
	public const EAN_META = '_cbc_ean';

	/** @var array{write: array, brand: string[], skip: string[]}|null The shop's targets this profile maps (shop()). */
	private ?array $shop = null;

	/** @var string[]|null Fields some source of the profile maps now. */
	private ?array $mapped = null;

	/** Whether some source maps the supplier's properties (mapped()). */
	private bool $pairs = false;

	/** Status of a new product (the supplier's product rules). */
	private string $status;

	public function __construct( private Profile $profile ) {
		$this->status = Settings::for( $profile->id )['status'];
	}

	/**
	 * The shop's targets the profile maps: write (id => target) those the shop has and the licence
	 * includes; brand the taxonomies the brand goes to (its setting "taxonomies"; without it
	 * WooCommerce's brands, as before), the shop's the same way; skip the ids of the others, which
	 * are not written until they are back. A taxonomy also mapped on its own is left to that mapping
	 * until the user picks one (the mapping says so; nothing is written twice).
	 *
	 * @return array{write: array<string, array>, brand: string[], skip: string[]}
	 */
	public function shop(): array {
		if ( null === $this->shop ) {
			$ids   = array_values( array_filter( $this->mapped(), array( Targets::class, 'is' ) ) );
			$taxes = array();

			foreach ( $this->profile->sources as $source ) {
				$spec  = $source['fields']['brand'] ?? null;
				$taxes = array_merge( $taxes, null === $spec ? array() : ( is_array( $spec ) && isset( $spec['taxonomies'] ) ? (array) $spec['taxonomies'] : array( 'product_brand' ) ) );
			}

			$taxes      = array_diff( array_unique( array_map( static fn( $t ) => 'product_brand' === $t ? $t : 'tax:' . $t, $taxes ) ), $ids );
			$found      = $ids || $taxes ? Profile::targets( true ) : array();
			$ok         = static fn( string $id ) => 'product_brand' === $id ? taxonomy_exists( $id ) : isset( $found[ $id ] ) && Targets::allowed( $found[ $id ] );
			$write      = array_filter( array_intersect_key( $found, array_flip( $ids ) ), array( Targets::class, 'allowed' ) );
			$brand      = array_values( array_filter( $taxes, $ok ) );
			$this->shop = array(
				'write' => $write,
				'brand' => array_map( static fn( $id ) => 'product_brand' === $id ? $id : $found[ $id ]['write']['taxonomy'], $brand ),
				'skip'  => array_values( array_merge( array_diff( $ids, array_keys( $write ) ), array_diff( $taxes, $brand, array( 'product_brand' ) ) ) ),
			);
		}

		return $this->shop;
	}

	/**
	 * @param array      $data  Staged row.
	 * @param float|null $price Regular price.
	 * @param int        $term  Shop category; 0 leaves the shop's default.
	 * @param float|null $sale  The plugin's sale price (Pricing), or none.
	 * @return int The new product id.
	 * @throws \Exception When WooCommerce refuses the product.
	 */
	public function create( array $data, ?float $price, int $term = 0, ?float $sale = null ): int {
		$product = new \WC_Product_Simple();

		$product->set_status( $this->status );
		$product->set_sku( (string) $data['sku'] );
		$product->update_meta_data( self::OWNER_META, $this->profile->id );

		if ( null !== $price ) {
			$product->set_regular_price( (string) $price );
		}

		if ( null !== $price && null !== $sale ) {
			$product->set_sale_price( (string) $sale );
			$product->update_meta_data( Offer_Writer::SALE, wc_format_decimal( $sale ) );
		}

		self::stock( $product, $data['stock'] ?? null, Offer_Writer::status( $data['in_stock'] ?? null, $data['stock_status'] ?? null ) );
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

		$this->saved( $id, $data );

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
		$this->saved( $id, $data );

		return true;
	}

	/**
	 * Photos of the supplier's products whose photos were never noted (imported before step 9, or
	 * their content unchanged since): noted from the staging as a content write notes them (Images),
	 * only on products whose content the supplier writes (owner), a batch per run.
	 *
	 * @return int Products noted.
	 */
	public function photos( int $limit = 200 ): int {
		global $wpdb;

		if ( ! array_intersect( array( 'image', 'gallery', 'images' ), $this->mapped() ) ) {
			return 0;
		}

		$links = Schema::links();
		$feed  = Schema::feed();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id, f.data FROM {$links} l JOIN {$feed} f ON f.supplier = l.supplier AND f.sku = l.sku JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status IN ('publish', 'private', 'draft', 'pending', 'future') LEFT JOIN {$wpdb->postmeta} w ON w.post_id = l.product_id AND w.meta_key = %s WHERE l.supplier = %s AND l.owner = 1 AND w.post_id IS NULL LIMIT %d", Images::WANT, $this->profile->id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.

		foreach ( $rows as $row ) {
			Images::want( $this->profile->id, (int) $row['product_id'], (array) json_decode( (string) $row['data'], true ), $this->mapped() );
		}

		return count( $rows );
	}

	/**
	 * The shop product with this SKU and the supplier that created it ('' for one the shop made).
	 *
	 * @return array{0: int, 1: string} Product id (0: none) and creator.
	 */
	/** Imports must not change a product the shop locked. */
	public static function locked( int $id ): bool {
		return $id > 0 && 'yes' === (string) get_post_meta( $id, self::LOCKED, true );
	}

	/** Content stays; price and stock still follow the supplier. */
	public static function prices_only( int $id ): bool {
		if ( self::locked( $id ) ) {
			return false;
		}

		return in_array( (string) get_post_meta( $id, self::PRICES_ONLY, true ), array( 'yes', '1' ), true );
	}

	/**
	 * Why this product must not be written or duplicated, or ''.
	 * A variation, a variable parent and a grouped product are left as the shop saved them.
	 */
	public static function guarded( int $id ): string {
		if ( self::locked( $id ) ) {
			return 'locked';
		}

		if ( \ConnectByCode\Migration\Gate::products( array( $id ) ) ) {
			return 'migration';
		}

		$type = function_exists( 'get_post_type' ) ? (string) get_post_type( $id ) : '';

		if ( 'product_variation' === $type ) {
			return 'variation';
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );

			if ( $product instanceof \WC_Product && in_array( $product->get_type(), array( 'variable', 'variation', 'grouped' ), true ) ) {
				return 'variation';
			}
		}

		return '';
	}

	public function find_sku( string $sku ): array {
		$id = (int) wc_get_product_id_by_sku( $sku );

		return array( $id, $id ? self::creator( $id ) : '' );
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
		// Only fields a source maps now: one no longer mapped (or never, on a linked shop product) is left as it is.
		$has = fn( string $field ) => in_array( $field, $this->mapped(), true ) && array_key_exists( $field, $data );

		$product->set_name( (string) ( $data['name'] ?? '' ) );

		// The description as mapped (else the product's), with the table of properties in its place:
		// the old table is taken out first; while the properties go to the description no longer, so is it.
		if ( $has( 'description' ) || $has( 'specs' ) || ( $this->pairs && ! in_array( 'specs', $this->mapped(), true ) ) ) {
			$text = $has( 'description' ) ? self::html( (string) $data['description'] ) : $product->get_description();

			$product->set_description( self::with_specs( $text, $has( 'specs' ) ? (array) $data['specs'] : array() ) );
		}

		if ( $has( 'ean' ) ) {
			$this->ean( $product, (string) $data['ean'] );
		}

		$shop   = $this->shop()['write'];
		$global = array();

		// Global attributes the feed gives now, by taxonomy: their attribute id and terms.
		foreach ( $shop as $id => $target ) {
			$ids = isset( $target['write']['attribute'] ) && $has( $id ) ? self::terms( (array) $data[ $id ], $target['write']['taxonomy'] ) : array();

			if ( $ids ) {
				$global[ $target['write']['taxonomy'] ] = array( $target['write']['attribute'], $ids );
			}
		}

		// The product's attributes stay, besides the global ones written now and, when the
		// supplier's own attributes ("Svojstvo") are mapped, those it wrote last (ATTRS_META; a
		// product without the record: every local one, as before) and those of the same name.
		$attributes = array();
		$old        = $product->get_attributes();
		$local      = $has( 'attributes' ) ? array_filter( (array) $data['attributes'], static fn( $v, $n ) => '' !== sanitize_title( self::plain( (string) $n ) ), ARRAY_FILTER_USE_BOTH ) : array();
		$wrote      = $product->meta_exists( self::ATTRS_META ) ? (array) $product->get_meta( self::ATTRS_META ) : null;
		$names      = array_map( static fn( $n ) => sanitize_title( self::plain( (string) $n ) ), array_keys( $local ) );

		foreach ( $old as $key => $attribute ) {
			$ours = $has( 'attributes' ) && ( null === $wrote || in_array( $key, $wrote, true ) || in_array( $key, $names, true ) );

			if ( $attribute->is_taxonomy() ? ! isset( $global[ $attribute->get_name() ] ) : ! $ours ) {
				$attributes[ $key ] = $attribute;
			}
		}

		$position = count( $attributes );

		foreach ( $global as $taxonomy => [ $attribute_id, $ids ] ) {
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( $attribute_id );
			$attribute->set_name( $taxonomy );
			$attribute->set_options( $ids );
			$attribute->set_position( isset( $old[ $taxonomy ] ) ? $old[ $taxonomy ]->get_position() : $position++ );
			$attribute->set_visible( isset( $old[ $taxonomy ] ) ? $old[ $taxonomy ]->get_visible() : true );
			// A variation attribute stays one: the variations keep their attribute.
			$attribute->set_variation( isset( $old[ $taxonomy ] ) && $old[ $taxonomy ]->get_variation() );

			$attributes[ $taxonomy ] = $attribute;
		}

		$written = array();

		foreach ( $local as $name => $value ) {
			// WooCommerce separates values with |, so a | inside a value would split it; more values are more options.
			$value = array_values( array_filter( array_map( static fn( $v ) => str_replace( '|', '/', self::plain( (string) $v ) ), (array) $value ), 'strlen' ) );
			$name  = self::plain( (string) $name );

			if ( '' === $name || ! $value ) {
				continue;
			}

			$written[] = sanitize_title( $name );
			$attribute = new \WC_Product_Attribute();
			$attribute->set_name( $name );
			$attribute->set_options( $value );
			$attribute->set_position( $position++ );
			$attribute->set_visible( true );
			$attribute->set_variation( false );

			$attributes[ sanitize_title( $name ) ] = $attribute;
		}

		$product->set_attributes( $attributes );

		if ( $has( 'attributes' ) ) {
			$product->update_meta_data( self::ATTRS_META, $written );
		}

		foreach ( $shop as $id => $target ) {
			if ( isset( $target['write']['meta'] ) && $has( $id ) ) {
				$product->update_meta_data( $target['write']['meta'], 'text' === $target['type'] ? sanitize_text_field( (string) $data[ $id ] ) : $data[ $id ] );
			}
		}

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
			$product->set_tag_ids( self::terms( (array) $data['tags'], 'product_tag' ) );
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
	 * Fields some source of the profile maps now; the properties as the fields they go to
	 * (Normalizer::outputs()).
	 *
	 * @return string[]
	 */
	private function mapped(): array {
		if ( null === $this->mapped ) {
			$fields = array();

			foreach ( $this->profile->sources as $source ) {
				$spec = $source['fields']['attributes'] ?? null;

				array_push( $fields, ...array_map( 'strval', array_keys( (array) $source['fields'] ) ), ...( null === $spec ? array() : Normalizer::outputs( $spec ) ) );
				$this->pairs = $this->pairs || null !== $spec;
			}

			$this->mapped = array_values( array_diff( array_unique( $fields ), $this->pairs && ! in_array( 'attributes', self::outputs_of( $this->profile ), true ) ? array( 'attributes' ) : array() ) );
		}

		return $this->mapped;
	}

	/** @return string[] The fields the profile's properties go to. */
	private static function outputs_of( Profile $profile ): array {
		return array_merge( array(), ...array_map( static fn( $s ) => isset( $s['fields']['attributes'] ) ? Normalizer::outputs( $s['fields']['attributes'] ) : array(), $profile->sources ) );
	}

	/**
	 * A description with the table of properties at its end, in place of the one it had (SPECS_OPEN
	 * … SPECS_CLOSE); without properties, without the table. Names and values are text (markup of
	 * the feed is taken out and escaped); more values are joined.
	 *
	 * @param array<string, string|string[]> $specs Properties by name.
	 */
	public static function with_specs( string $text, array $specs ): string {
		$text  = trim( (string) preg_replace( '#\s*' . preg_quote( self::SPECS_OPEN, '#' ) . '.*?' . preg_quote( self::SPECS_CLOSE, '#' ) . '#s', '', $text ) );
		$table = self::specs_table( $specs );

		return '' === $table ? $text : trim( $text . "\n\n" . self::SPECS_OPEN . $table . self::SPECS_CLOSE );
	}

	/**
	 * The table of properties (with_specs(); a pairs key mapped whole to an HTML field, Normalizer), or
	 * "" without any.
	 *
	 * @param array<string, string|string[]> $specs Properties by name.
	 */
	public static function specs_table( array $specs ): string {
		$rows = '';

		foreach ( $specs as $name => $value ) {
			$name  = self::plain( (string) $name );
			$value = implode( ', ', array_filter( array_map( static fn( $v ) => self::plain( (string) $v ), (array) $value ), 'strlen' ) );

			if ( '' !== $name && '' !== $value ) {
				$rows .= '<tr><th>' . esc_html( $name ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
			}
		}

		return '' === $rows ? '' : '<table class="cbc-specs"><tbody>' . $rows . '</tbody></table>';
	}

	/**
	 * Ids of terms by name: the one term whose name or slug it is, or a new one at the top of the
	 * taxonomy; a name two terms have (under different parents) is left out, never guessed.
	 *
	 * @param string[] $names Values.
	 * @return int[]
	 */
	private static function terms( array $names, string $taxonomy ): array {
		$ids = array();

		foreach ( $names as $name ) {
			$name  = (string) $name;
			$found = array_unique(
				array_merge(
					get_terms( array( 'taxonomy' => $taxonomy, 'name' => $name, 'hide_empty' => false, 'fields' => 'ids' ) ),
					get_terms( array( 'taxonomy' => $taxonomy, 'slug' => sanitize_title( $name ), 'hide_empty' => false, 'fields' => 'ids' ) )
				)
			);

			if ( ! $found ) {
				$made  = wp_insert_term( $name, $taxonomy );
				// Made meanwhile by another request: WordPress says which one.
				$found = array( is_wp_error( $made ) ? (int) $made->get_error_data( 'term_exists' ) : (int) $made['term_id'] );
			}

			if ( 1 === count( $found ) && reset( $found ) ) {
				$ids[] = (int) reset( $found );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * GTIN field when it exists and the EAN is free; otherwise the plugin's own meta. WooCommerce keeps
	 * a GTIN unique, and different skus may share an EAN (different products): the second keeps it in
	 * _cbc_ean, never written past WooCommerce's check. The EAN is content only, never a match.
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

	/**
	 * What needs the product's id: its brand in the taxonomies chosen for it (an empty brand empties
	 * WooCommerce's, as before, and leaves the others), the shop's taxonomies and ACF fields. A
	 * taxonomy switched off is no longer written; its terms on products stay.
	 */
	private function saved( int $id, array $data ): void {
		// The photos the feed maps now: fetched in the background (Images), never waited for here.
		Images::want( $this->profile->id, $id, $data, $this->mapped() );

		$brand = (string) ( $data['brand'] ?? '' );

		foreach ( $this->shop()['brand'] as $taxonomy ) {
			if ( 'product_brand' === $taxonomy ) {
				wp_set_object_terms( $id, '' === $brand ? array() : array( $brand ), 'product_brand' );
				continue;
			}

			$ids = '' === $brand ? array() : self::terms( array( $brand ), $taxonomy );

			if ( $ids ) {
				wp_set_object_terms( $id, $ids, $taxonomy );
			}
		}

		$groups = null;

		foreach ( $this->shop()['write'] as $field => $target ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}

			if ( isset( $target['write']['taxonomy'] ) && ! isset( $target['write']['attribute'] ) ) {
				$ids = self::terms( (array) $data[ $field ], $target['write']['taxonomy'] );

				if ( $ids ) {
					wp_set_object_terms( $id, $ids, $target['write']['taxonomy'] );
				}
			} elseif ( isset( $target['write']['acf'] ) && function_exists( 'update_field' ) ) {
				// Only a field whose group this product shows (its category, its type…).
				$groups ??= array_column( (array) acf_get_field_groups( array( 'post_id' => $id ) ), 'key' );

				if ( in_array( $target['write']['group'], $groups, true ) ) {
					update_field( $target['write']['acf'], self::acf( $target['write']['type'], $data[ $field ] ), $id );
				}
			}
		}
	}

	/**
	 * A normalized value as its ACF field takes it.
	 *
	 * @param mixed $value Normalizer: text, a number, 1/0, a choice's value or ''.
	 * @return mixed
	 */
	private static function acf( string $type, $value ) {
		switch ( $type ) {
			case 'textarea':
				return sanitize_textarea_field( (string) $value );
			case 'wysiwyg':
				return self::html( (string) $value );
			case 'url':
				return esc_url_raw( (string) $value );
			case 'number':
			case 'true_false':
				return $value;
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * A quantity is managed and WooCommerce derives the status from it on save (validate_props());
	 * without one the status is the supplier's, and a product nobody says anything about is out of
	 * stock.
	 *
	 * @param \WC_Product $product Product.
	 * @param int|null    $stock   Quantity, or null when the supplier does not give one.
	 * @param string|null $status  Without a quantity: Offer_Writer::status().
	 */
	private static function stock( \WC_Product $product, ?int $stock, ?string $status ): void {
		$product->set_manage_stock( null !== $stock );

		if ( null !== $stock ) {
			$product->set_stock_quantity( $stock );
			return;
		}

		$product->set_stock_status( $status ?? 'outofstock' );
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

		return Normalizer::plain( $value );
	}
}
