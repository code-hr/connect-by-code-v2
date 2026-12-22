<?php
/**
 * The WooCommerce destinations a supplier field can be mapped to. One registry serves the wizard, the
 * Polja page, the suggestions of Quick Connect and own suppliers (by id), the check of a saved mapping
 * and the background write.
 *
 * What WooCommerce and WordPress have is discovered through their public APIs: the product REST schema
 * (a property must exist and be writable), the CSV exporter's column names and the product data tab
 * names (WooCommerce's own translations), the product post type, attribute taxonomies, product
 * taxonomies, registered product meta and ACF field groups. A destination is offered only when this
 * class can check, normalize and write it; nothing is offered just because the product model has it.
 * Never offered: read-only and computed data (id, price, total_sales, ratings, product_version…) and
 * what Connect manages by the shop's rules (status, catalog visibility, categories, stock status and
 * management, the sale price's dates: those would bypass margins, the winner rule and the product
 * life cycle). The three prices are destinations of their own (2.1.8): "Nabavna cijena" (purchase price,
 * margins), "Prodajna cijena" (the supplier's selling price as it is) and "Akcijska cijena" (sale price);
 * the writer puts them on the product (Pricing\Price_Way), never props().
 *
 * Extensions follow the signed license: ACF (acf), registered meta (meta), taxonomies of other plugins
 * (taxonomies). Global attributes and WooCommerce's own taxonomies need no right. A saved mapping whose
 * destination is gone (plugin off, right withdrawn) stays saved, shows as unavailable and is not written.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Targets {

	/** Registry builds in this process (the registry is built once per request or job). */
	public static int $builds = 0;

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $all = null;

	/** @var array<string, int> Terms found or made in this process, by taxonomy, parent and name. */
	private static array $terms = array();

	/** Destinations several supplier fields may feed, in mapping order. */
	private const MULTI = array( 'images', 'gallery', 'attribute' );

	/**
	 * Destinations kept only for mappings saved with them, never offered for a new one: "Slike" (images,
	 * main photo and gallery from one list, as V1) is now "Slika proizvoda" and "Galerija proizvoda".
	 */
	private const LEGACY = array( 'images' );

	/**
	 * Standard destinations: id => [group, type, product types, REST property, may be a second target of a field].
	 * Product types: s simple, v variable, n variation.
	 */
	private const STANDARD = array(
		'name'              => array( 'product', 'text', 'svn', 'name', false ),
		'description'       => array( 'product', 'html', 'svn', 'description', true ),
		'short_description' => array( 'product', 'html', 'svn', 'short_description', true ),
		'brand'             => array( 'product', 'term', 'sv', 'brands', true ),
		'tags'              => array( 'product', 'terms', 'sv', 'tags', true ),
		'featured'          => array( 'product', 'bool', 'sv', 'featured', false ),
		'regular_price'     => array( 'general', 'cost', 'svn', 'regular_price', false ),
		'selling_price'     => array( 'general', 'price', 'svn', 'regular_price', false ),
		'sale_price'        => array( 'general', 'price', 'svn', 'sale_price', false ),
		'tax_status'        => array( 'general', 'choice', 'svn', 'tax_status', false ),
		'tax_class'         => array( 'general', 'choice', 'svn', 'tax_class', false ),
		'virtual'           => array( 'general', 'bool', 'sn', 'virtual', false ),
		'sku'               => array( 'inventory', 'identity', 'sv', 'sku', false ),
		'global_unique_id'  => array( 'inventory', 'gtin', 'svn', 'global_unique_id', true ),
		'stock_quantity'    => array( 'inventory', 'stock', 'svn', 'stock_quantity', false ),
		'stock_status'      => array( 'inventory', 'stock', 'svn', 'stock_status', true ),
		'backorders'        => array( 'inventory', 'choice', 'svn', 'backorders', false ),
		'low_stock_amount'  => array( 'inventory', 'count', 'svn', 'low_stock_amount', false ),
		'sold_individually' => array( 'inventory', 'bool', 'sv', 'sold_individually', false ),
		'weight'            => array( 'shipping', 'decimal', 'svn', 'weight', false ),
		'length'            => array( 'shipping', 'decimal', 'svn', 'dimensions', false ),
		'width'             => array( 'shipping', 'decimal', 'svn', 'dimensions', false ),
		'height'            => array( 'shipping', 'decimal', 'svn', 'dimensions', false ),
		'shipping_class'    => array( 'shipping', 'shipping', 'svn', 'shipping_class', false ),
		'image'             => array( 'media', 'media', 'sv', 'images', false ),
		'gallery'           => array( 'media', 'media', 'sv', 'images', true ),
		'images'            => array( 'media', 'media', 'sv', 'images', false ),
		'attribute'         => array( 'attributes', 'local', 'sv', 'attributes', true ),
		'specifications'    => array( 'attributes', 'specs', 'sv', 'attributes', false ),
		'purchase_note'     => array( 'advanced', 'html', 'sv', 'purchase_note', false ),
		'menu_order'        => array( 'advanced', 'integer', 'svn', 'menu_order', false ),
		'reviews_allowed'   => array( 'advanced', 'bool', 'sv', 'reviews_allowed', false ),
	);

	/** CSV export column of a destination whose name is WooCommerce's column name. */
	private const COLUMNS = array(
		'name'              => 'name',
		'description'       => 'description',
		'short_description' => 'short_description',
		'tags'              => 'tag_ids',
		'featured'          => 'featured',
		'tax_status'        => 'tax_status',
		'tax_class'         => 'tax_class',
		'sku'               => 'sku',
		'global_unique_id'  => 'global_unique_id',
		'backorders'        => 'backorders',
		'low_stock_amount'  => 'low_stock_amount',
		'sold_individually' => 'sold_individually',
		'weight'            => 'weight',
		'length'            => 'length',
		'width'             => 'width',
		'height'            => 'height',
		'shipping_class'    => 'shipping_class_id',
		'images'            => 'images',
		'purchase_note'     => 'purchase_note',
		'menu_order'        => 'menu_order',
		'reviews_allowed'   => 'reviews_allowed',
	);

	/** Product taxonomies that are WooCommerce's own or managed by Connect: never a "tax_" destination. */
	private const OWN_TAXONOMIES = array( 'product_cat', 'product_tag', 'product_type', 'product_shipping_class', 'product_visibility', 'product_brand', 'pos_product_visibility' );

	/**
	 * Plugins whose destinations are grouped under the plugin's own name: main files that may be active
	 * (the first active one names the group, from its header) and the name when none can be read.
	 */
	private const PLUGINS = array(
		'yith' => array( array( 'yith-woocommerce-brands-add-on-premium/init.php', 'yith-woocommerce-brands-add-on/init.php' ), 'YITH WooCommerce Brands' ),
		'acf'  => array( array( 'advanced-custom-fields-pro/acf.php', 'advanced-custom-fields/acf.php' ), 'ACF' ),
	);

	/** Taxonomies of a known plugin: taxonomy => PLUGINS key. */
	private const PLUGIN_TAXONOMIES = array( 'yith_product_brand' => 'yith' );

	/** ACF field types with a check and a write here (one value). */
	private const ACF_TYPES = array( 'text', 'textarea', 'wysiwyg', 'number', 'email', 'url', 'select', 'radio' );

	/**
	 * Every available destination in display order: id => {label, group, type, kinds, right, multi, copy}.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null === self::$all ) {
			++self::$builds;
			self::$all = self::build();
		}

		return self::$all;
	}

	/** Forgets the registry of this process (a test changes plugins or rights). */
	public static function reset(): void {
		self::$all   = null;
		self::$terms = array();
	}

	/** @return array<string, mixed>|null */
	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * For the wizard and the Polja page: [id, label, kind, group title, {multi, copy, legacy}] in display order.
	 * A legacy destination is listed only so a mapping saved with it keeps its name; the menus do not offer it.
	 * Global WooCommerce attributes are legacy too (2.1.8): a new field goes to "Atribut proizvoda", the
	 * product's own attribute named after the field; a saved mapping on a global one keeps working.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3: string, 4: array<string, bool>}>
	 */
	public static function menu(): array {
		$out = array();

		foreach ( self::all() as $id => $target ) {
			$out[] = array(
				$id,
				$target['label'],
				$target['kind'],
				$target['group'],
				array(
					'multi'  => self::multiple( (string) $id ),
					'copy'   => $target['copy'],
					'legacy' => in_array( $id, self::LEGACY, true ) || 'attribute' === $target['kind'],
				),
			);
		}

		return $out;
	}

	/** Whether several supplier fields may feed this destination. */
	public static function multiple( string $id ): bool {
		return in_array( $id, self::MULTI, true );
	}

	/**
	 * A destination a saved mapping may keep: available now, or saved before and of a known kind (its
	 * plugin or right is gone for now; it is kept and not written).
	 *
	 * @param list<string> $saved Destinations the supplier's mapping has now.
	 */
	public static function accepts( string $id, array $saved ): bool {
		if ( null !== self::get( $id ) ) {
			return true;
		}

		return in_array( $id, $saved, true ) && self::shaped( $id );
	}

	/** A destination id of a known kind (a standard one, an attribute, a taxonomy, an ACF field, a meta key). */
	public static function shaped( string $id ): bool {
		return isset( self::STANDARD[ $id ] ) || 1 === preg_match( '/^(?:pa_|tax_|acf_|meta_)[a-z0-9_-]{1,60}$/', $id );
	}

	/**
	 * Product data set before the product is saved (CRUD setters). Each value is checked and normalized
	 * for its destination; one that does not fit is not written, never as 0 or empty.
	 *
	 * @param array<string, mixed> $fields Destination => value as the feed sends it.
	 */
	public static function props( \WC_Product $product, array $fields ): void {
		$attributes = null;

		foreach ( $fields as $id => $value ) {
			$target = self::get( (string) $id );

			if ( null === $target || ! is_scalar( $value ) || ! self::fits( $target, $product ) ) {
				continue;
			}

			$value = trim( (string) $value );

			switch ( $target['type'] ) {
				case 'text':
					$product->{'set_' . $id}( wp_strip_all_tags( $value ) );
					break;
				case 'html':
					$product->{'set_' . $id}( wp_kses_post( $value ) );
					break;
				case 'gtin':
					self::gtin( $product, $value );
					break;
				case 'decimal':
					// An empty weight or size empties it, as in V1; a value that is no number is not written.
					$number = '' === $value ? '' : self::number( $value );

					if ( '' === $number ) {
						$product->{'set_' . $id}( '' );
					} elseif ( null !== $number && $number >= 0 ) {
						$product->{'set_' . $id}( wc_format_decimal( $number ) );
					}
					break;
				case 'count':
				case 'integer':
					$number = self::number( $value );

					if ( null !== $number && floor( $number ) === $number && ( 'integer' === $target['type'] || $number >= 0 ) ) {
						$product->{'set_' . $id}( (int) $number );
					}
					break;
				case 'bool':
					$flag = self::flag( $value );

					if ( null !== $flag ) {
						$product->{'set_' . $id}( $flag );
					}
					break;
				case 'choice':
					$choice = self::choice( $value, self::options( (string) $id ) );

					if ( null !== $choice ) {
						$product->{'set_' . $id}( $choice );
					}
					break;
				case 'shipping':
					$class = self::existing_term( $value, 'product_shipping_class' );

					if ( $class > 0 ) {
						$product->set_shipping_class_id( $class );
					}
					break;
				case 'attribute':
					$term = '' === $value ? 0 : self::term( sanitize_text_field( $value ), (string) $id );

					if ( $term > 0 ) {
						$attributes = $attributes ?? $product->get_attributes();
						$attribute  = new \WC_Product_Attribute();
						$attribute->set_id( wc_attribute_taxonomy_id_by_name( (string) $id ) );
						$attribute->set_name( (string) $id );
						$attribute->set_options( array( $term ) );
						$attribute->set_visible( true );

						$attributes[ (string) $id ] = $attribute;
					}
					break;
				case 'meta':
					$meta = self::meta_value( $target, $value );

					if ( null !== $meta ) {
						$product->update_meta_data( (string) $target['key'], $meta );
					}
					break;
			}
		}

		if ( null !== $attributes ) {
			$product->set_attributes( $attributes );
		}
	}

	/**
	 * Data written after the product is saved: brand, tags, other taxonomies and ACF fields.
	 *
	 * @param array<string, mixed> $fields
	 */
	public static function after( \WC_Product $product, array $fields ): void {
		$id = $product->get_id();

		foreach ( $fields as $key => $value ) {
			$target = self::get( (string) $key );

			if ( $id < 1 || null === $target || ! is_scalar( $value ) || ! self::fits( $target, $product ) ) {
				continue;
			}

			$value = (string) $value;

			switch ( $target['type'] ) {
				case 'term':
					$term = self::term( sanitize_text_field( $value ), (string) $target['taxonomy'] );

					if ( $term > 0 ) {
						wp_set_object_terms( $id, array( $term ), (string) $target['taxonomy'] );
					}
					break;
				case 'terms':
					$terms = array();

					foreach ( array_filter( array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $value ) ) ) ) as $name ) {
						$term = self::term( $name, (string) $target['taxonomy'] );

						if ( $term > 0 ) {
							$terms[] = $term;
						}
					}

					if ( array() !== $terms ) {
						wp_set_object_terms( $id, $terms, (string) $target['taxonomy'] );
					}
					break;
				case 'acf':
					$acf = self::acf_value( $target, $value );

					if ( null !== $acf ) {
						update_field( (string) $target['key'], $acf, $id );
					}
					break;
			}
		}
	}

	/** The term id of a name in a taxonomy, added when the shop has none of that name. */
	public static function term( string $name, string $taxonomy ): int {
		if ( '' === $name ) {
			return 0;
		}

		return self::made(
			$taxonomy,
			0,
			$name,
			static function () use ( $name, $taxonomy ): int {
				$found = term_exists( $name, $taxonomy );

				return (int) ( is_array( $found ) ? $found['term_id'] : $found );
			}
		);
	}

	/**
	 * Find-or-create of one term, safe between processes: two imports that both miss the same name wait
	 * on one database lock and the second finds the first one's term, so no "name-2" duplicate is made.
	 * A name found once in this process is not looked up again.
	 *
	 * @param callable(): int $find The term id the shop already has, or 0.
	 */
	public static function made( string $taxonomy, int $parent, string $name, callable $find ): int {
		global $wpdb;

		$key = $taxonomy . "\0" . $parent . "\0" . mb_strtolower( $name );

		if ( isset( self::$terms[ $key ] ) ) {
			return self::$terms[ $key ];
		}

		$term = $find();

		if ( $term < 1 ) {
			$lock = 'cbc_term_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $key );
			$held = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) );

			try {
				// Another process may have made it while this one waited: this process's cached term queries
				// and, for a category, its cached parent → children map (get_terms() by parent trusts it) do not
				// know that, so they are read again first.
				wp_cache_set_terms_last_changed();

				if ( is_taxonomy_hierarchical( $taxonomy ) ) {
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
					wp_cache_delete( $taxonomy . '_children', 'options' );
				}

				$term = $find();

				if ( $term < 1 ) {
					$made = wp_insert_term( $name, $taxonomy, $parent > 0 ? array( 'parent' => $parent ) : array() );
					$term = is_wp_error( $made ) ? (int) $made->get_error_data( 'term_exists' ) : (int) $made['term_id'];
				}
			} finally {
				if ( $held ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
				}
			}
		}

		if ( $term > 0 ) {
			self::$terms[ $key ] = $term;
		}

		return $term;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function build(): array {
		$schema  = self::schema();
		$columns = self::columns();
		// WooCommerce's own fields are one group; the attributes (global ones and those from specifications) another.
		$fields  = __( 'Polja proizvoda', 'connect-by-code' );
		$groups  = array(
			'product'    => $fields,
			'general'    => $fields,
			'inventory'  => $fields,
			'shipping'   => $fields,
			'media'      => $fields,
			'attributes' => __( 'Atributi', 'connect-by-code' ),
			'advanced'   => $fields,
		);
		$own     = array(
			'regular_price'  => __( 'Nabavna cijena', 'connect-by-code' ),
			'selling_price'  => __( 'Prodajna cijena', 'connect-by-code' ),
			'sale_price'     => __( 'Akcijska cijena', 'connect-by-code' ),
			'stock_quantity' => __( 'Količina zalihe', 'connect-by-code' ),
			'stock_status'   => __( 'Status zalihe', 'connect-by-code' ),
			'image'          => __( 'Product image', 'woocommerce' ),
			'gallery'        => __( 'Product gallery', 'woocommerce' ),
			'attribute'      => __( 'Atribut proizvoda', 'connect-by-code' ),
			'specifications' => __( 'Atributi iz specifikacija', 'connect-by-code' ),
			'virtual'        => __( 'Virtual', 'woocommerce' ),
			'brand'          => taxonomy_exists( 'product_brand' ) ? (string) get_taxonomy( 'product_brand' )->labels->singular_name : '',
		);
		$out     = array();

		foreach ( self::STANDARD as $id => [ $group, $type, $kinds, $property, $copy ] ) {
			// Only what this WooCommerce has and lets a client write.
			if ( null !== $schema && ( ! isset( $schema[ $property ] ) || ! empty( $schema[ $property ]['readonly'] ) ) ) {
				continue;
			}

			if ( ( 'brand' === $id && ! taxonomy_exists( 'product_brand' ) ) || ( 'global_unique_id' === $id && ! method_exists( 'WC_Product', 'set_global_unique_id' ) ) ) {
				continue;
			}

			$label = $own[ $id ] ?? ( $columns[ self::COLUMNS[ $id ] ?? '' ] ?? $id );

			$out[ $id ] = self::entry( $label, $groups[ $group ], $type, $kinds, '', $copy ) + array( 'kind' => 'product' ) + ( 'brand' === $id ? array( 'taxonomy' => 'product_brand' ) : array() ) + ( 'tags' === $id ? array( 'taxonomy' => 'product_tag' ) : array() );
		}

		// Global attributes: WooCommerce's own, no right needed.
		foreach ( function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array() as $attribute ) {
			$slug = 'pa_' . $attribute->attribute_name;

			if ( preg_match( '/^[a-z0-9_-]{1,64}$/', $slug ) && taxonomy_exists( $slug ) ) {
				$out[ $slug ] = self::entry( (string) $attribute->attribute_label, $groups['attributes'], 'attribute', 'sv', '', true ) + array( 'kind' => 'attribute' );
			}
		}

		if ( License::allows_plugin_taxonomies() ) {
			$out += self::taxonomies();
		}

		if ( License::allows_acf() ) {
			$out += self::acf();
		}

		if ( License::allows_meta() ) {
			$out += self::meta();
		}

		return self::grouped( $out );
	}

	/**
	 * The same destinations with each group's items together, groups in the order they first appear.
	 *
	 * @param array<string, array<string, mixed>> $targets
	 * @return array<string, array<string, mixed>>
	 */
	private static function grouped( array $targets ): array {
		$groups = array();

		foreach ( $targets as $id => $target ) {
			$groups[ (string) $target['group'] ][ $id ] = $target;
		}

		$out = array();

		foreach ( $groups as $items ) {
			$out += $items;
		}

		return $out;
	}

	/**
	 * Name of a known plugin from the header of its active main file (get_plugin_data()), else the fallback.
	 * Only the listed main files are read; no other plugin file or folder is looked at.
	 */
	private static function plugin_name( string $key ): string {
		[ $files, $fallback ] = self::PLUGINS[ $key ];

		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $files as $file ) {
			if ( ! in_array( $file, $active, true ) || ! is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
				continue;
			}

			if ( ! function_exists( 'get_plugin_data' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$name = trim( (string) ( get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false )['Name'] ?? '' ) );

			if ( '' !== $name ) {
				return $name;
			}
		}

		return $fallback;
	}

	/** @return array<string, mixed> */
	private static function entry( string $label, string $group, string $type, string $kinds, string $right, bool $copy ): array {
		return array(
			'label' => '' !== $label ? $label : $type,
			'group' => $group,
			'type'  => $type,
			'kinds' => $kinds,
			'right' => $right,
			'multi' => false,
			'copy'  => $copy,
		);
	}

	/**
	 * Product taxonomies of other plugins under their registered names: a known plugin's (YITH Brands) in
	 * its own group, the rest under "Taksonomije".
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function taxonomies(): array {
		$out   = array();
		$group = __( 'Taksonomije', 'connect-by-code' );

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			$name = (string) ( $taxonomy->name ?? '' );
			$id   = 'tax_' . $name;

			if ( in_array( $name, self::OWN_TAXONOMIES, true ) || str_starts_with( $name, 'pa_' ) || ! preg_match( '/^tax_[a-z0-9_-]{1,60}$/', $id ) || ( empty( $taxonomy->public ) && empty( $taxonomy->show_ui ) ) ) {
				continue;
			}

			$label = (string) ( $taxonomy->labels->singular_name ?? '' );
			$label = '' !== $label ? $label : (string) ( $taxonomy->labels->name ?? $name );

			$plugin     = self::PLUGIN_TAXONOMIES[ $name ] ?? '';
			$out[ $id ] = self::entry( $label, '' !== $plugin ? self::plugin_name( $plugin ) : $group, 'terms', 'sv', 'taxonomies', true ) + array(
				'kind'     => 'taxonomy',
				'taxonomy' => $name,
			);
		}

		return $out;
	}

	/**
	 * Single-value ACF fields of the product's field groups, under the ACF plugin's name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function acf(): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) || ! function_exists( 'update_field' ) ) {
			return array();
		}

		$out    = array();
		$plugin = self::plugin_name( 'acf' );

		foreach ( (array) acf_get_field_groups( array( 'post_type' => 'product' ) ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$type = (string) ( $field['type'] ?? '' );
				$name = sanitize_key( (string) ( $field['name'] ?? '' ) );
				$id   = 'acf_' . $name;

				if ( '' === $name || isset( $out[ $id ] ) || ! in_array( $type, self::ACF_TYPES, true ) || ! empty( $field['multiple'] ) || ! preg_match( '/^acf_[a-z0-9_-]{1,60}$/', $id ) ) {
					continue;
				}

				$out[ $id ] = self::entry( (string) ( $field['label'] ?? $name ), $plugin, 'acf', 'sv', 'acf', true ) + array(
					'kind'    => 'acf',
					'key'     => (string) ( $field['key'] ?? $name ),
					'field'   => $type,
					'choices' => is_array( $field['choices'] ?? null ) ? $field['choices'] : array(),
				);
			}
		}

		return $out;
	}

	/**
	 * Product meta a plugin registered for products (register_post_meta( 'product', … )): one scalar value, not protected (no "_" key,
	 * is_protected_meta()), written through the product and sanitize_meta().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function meta(): array {
		$out   = array();
		$group = __( 'Prilagođena polja', 'connect-by-code' );

		foreach ( get_registered_meta_keys( 'post', 'product' ) as $key => $args ) {
			$key  = (string) $key;
			$id   = 'meta_' . $key;
			$type = (string) ( $args['type'] ?? 'string' );

			if ( empty( $args['single'] ) || ! in_array( $type, array( 'string', 'number', 'integer', 'boolean' ), true ) || is_protected_meta( $key, 'post' ) || ! preg_match( '/^meta_[a-z0-9_-]{1,59}$/', $id ) ) {
				continue;
			}

			$label = (string) ( $args['label'] ?? '' );
			$label = '' !== $label ? $label : ( '' !== (string) ( $args['description'] ?? '' ) ? (string) $args['description'] : $key );

			$out[ $id ] = self::entry( $label, $group, 'meta', 'sv', 'meta', true ) + array(
				'kind' => 'meta',
				'key'  => $key,
				'meta' => $type,
			);
		}

		return $out;
	}

	/**
	 * Writable properties of the product REST schema; null when the controller is not there.
	 *
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function schema(): ?array {
		if ( ! class_exists( 'WC_REST_Products_Controller' ) ) {
			return null;
		}

		try {
			$schema = ( new \WC_REST_Products_Controller() )->get_item_schema();
		} catch ( \Throwable $e ) {
			return null;
		}

		return is_array( $schema['properties'] ?? null ) ? $schema['properties'] : null;
	}

	/**
	 * WooCommerce's CSV export column names (its translations, units included).
	 *
	 * @return array<string, string>
	 */
	private static function columns(): array {
		try {
			if ( ! class_exists( 'WC_Product_CSV_Exporter' ) && defined( 'WC_ABSPATH' ) ) {
				include_once WC_ABSPATH . 'includes/export/abstract-wc-csv-exporter.php';
				include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
			}

			$columns = ( new \WC_Product_CSV_Exporter() )->get_default_column_names();
		} catch ( \Throwable $e ) {
			return array();
		}

		return is_array( $columns ) ? array_map( 'strval', $columns ) : array();
	}

	/** @param array<string, mixed> $target */
	private static function fits( array $target, \WC_Product $product ): bool {
		$kind = array(
			'simple'    => 's',
			'variable'  => 'v',
			'variation' => 'n',
		)[ $product->get_type() ] ?? 's';

		return str_contains( (string) $target['kinds'], $kind ) && ( '' === $target['right'] || self::right( (string) $target['right'] ) );
	}

	private static function right( string $right ): bool {
		return match ( $right ) {
			'acf'        => License::allows_acf(),
			'meta'       => License::allows_meta(),
			'taxonomies' => License::allows_plugin_taxonomies(),
			default      => false,
		};
	}

	/** An empty GTIN empties it (as in V1); a value without digits is not written. */
	private static function gtin( \WC_Product $product, string $value ): void {
		$digits = (string) preg_replace( '/\D+/', '', $value );

		if ( '' === $digits && '' !== $value ) {
			return;
		}

		try {
			$product->set_global_unique_id( $digits );
		} catch ( \WC_Data_Exception $e ) {
			// A GTIN another product already holds stays with that product.
			return;
		}
	}

	/** A number as the supplier writes it ("1,5", "9,1 kg"); null when there is none. */
	private static function number( string $value ): ?float {
		return Custom_File::money( $value );
	}

	/** Yes or no as suppliers and WooCommerce's export write it; null for anything else. */
	private static function flag( string $value ): ?bool {
		$value = strtolower( trim( $value ) );

		if ( in_array( $value, array( '1', 'yes', 'true', 'y', 'da', 'd' ), true ) ) {
			return true;
		}

		return in_array( $value, array( '0', 'no', 'false', 'n', 'ne' ), true ) ? false : null;
	}

	/**
	 * Allowed values of a choice: WooCommerce's value => its name.
	 *
	 * @return array<string, string>
	 */
	private static function options( string $id ): array {
		switch ( $id ) {
			case 'tax_status':
				return array(
					'taxable'  => __( 'Taxable', 'woocommerce' ),
					'shipping' => __( 'Shipping only', 'woocommerce' ),
					'none'     => _x( 'None', 'Tax status', 'woocommerce' ),
				);
			case 'tax_class':
				// The standard class is '' in WooCommerce; suppliers write its name or "standard".
				return array( '' => __( 'Standard', 'woocommerce' ) ) + array_map( 'strval', wc_get_product_tax_class_options() );
			case 'backorders':
				return array_map( 'strval', wc_get_product_backorder_options() );
		}

		return array();
	}

	/**
	 * The option a value names, by its value or its name (any case); null when it names none.
	 *
	 * @param array<string, string> $options
	 */
	private static function choice( string $value, array $options ): ?string {
		$value = mb_strtolower( trim( $value ) );

		foreach ( $options as $key => $name ) {
			if ( ( '' !== (string) $key && mb_strtolower( (string) $key ) === $value ) || mb_strtolower( trim( $name ) ) === $value || ( '' === (string) $key && 'standard' === $value ) ) {
				return (string) $key;
			}
		}

		return null;
	}

	/** A term the shop already has (by slug or name), never a new one; 0 when there is none. */
	private static function existing_term( string $value, string $taxonomy ): int {
		foreach ( array( 'slug', 'name' ) as $by ) {
			$term = get_term_by( $by, $value, $taxonomy );

			if ( $term instanceof \WP_Term ) {
				return (int) $term->term_id;
			}
		}

		return 0;
	}

	/**
	 * @param array<string, mixed> $target
	 * @return string|int|float|bool|null
	 */
	private static function meta_value( array $target, string $value ) {
		switch ( $target['meta'] ) {
			case 'boolean':
				$value = self::flag( $value );
				break;
			case 'integer':
				$number = self::number( $value );
				$value  = null !== $number && floor( $number ) === $number ? (int) $number : null;
				break;
			case 'number':
				$value = self::number( $value );
				break;
			default:
				$value = sanitize_text_field( $value );
		}

		return null === $value ? null : sanitize_meta( (string) $target['key'], $value, 'post', 'product' );
	}

	/**
	 * @param array<string, mixed> $target
	 * @return string|float|null
	 */
	private static function acf_value( array $target, string $value ) {
		$value = trim( $value );

		switch ( $target['field'] ) {
			case 'number':
				return self::number( $value );
			case 'email':
				return is_email( $value ) ? $value : null;
			case 'url':
				$url = esc_url_raw( $value, array( 'http', 'https' ) );

				return '' !== $url ? $url : null;
			case 'select':
			case 'radio':
				$choice = self::choice( $value, array_map( 'strval', $target['choices'] ) );

				return null === $choice ? null : $choice;
		}

		// Text, text area and editor: as before R04e.
		return wp_kses_post( $value );
	}
}
