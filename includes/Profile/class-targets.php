<?php
/**
 * Targets the shop itself defines, found when a mapping or a write needs them (Profile::targets( true )):
 *
 *   attr:<attribute id>   a global WooCommerce attribute (its pa_ taxonomy), values as terms
 *   tax:<taxonomy>        a product taxonomy another plugin registers (a brand, a series…)
 *   acf:<field key>       an ACF field of a group shown on products (text, textarea, number, URL,
 *                         email, select, radio, true/false, WYSIWYG)
 *   meta:<meta key>       a product meta key a plugin registers for products (register_post_meta), or
 *                         one the filter cbc_meta_targets allows; never a protected (_) or our own key
 *
 * Taxonomies, ACF fields and meta keys are rights of the signed license (License::allows_plugin_taxonomies(),
 * allows_acf(), allows_meta()); attributes are on every plan. A target the license no longer allows
 * stays in the mapping and is not written (Product_Writer), until the license allows it again.
 *
 * Labels and groups are the shop's own: an attribute's label, a taxonomy's registered labels, an
 * ACF field's label, a meta key's description. A taxonomy is grouped under the plugin that
 * registered it, when that is known for sure: registered() notes the plugin whose file called
 * register_taxonomy() for products (WordPress keeps no owner of a taxonomy); any other one is in
 * "Dodatne taksonomije".
 *
 * The id is what the shop never renames: an attribute's id, a taxonomy's name, an ACF field key, a
 * meta key; the label is only shown. A mapped target the shop no longer has stays in the mapping
 * and is not written (Product_Writer), until it is back.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Profile;

use ConnectByCode\Import\Offers;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Targets {

	/** An id of a target found in the shop. */
	private const ID = '/^(attr|tax|acf|meta):[A-Za-z0-9_\-]+$/';

	/** ACF field types written, and how their values are read (Normalizer). */
	public const ACF = array(
		'text'       => 'text',
		'textarea'   => 'html',
		'number'     => 'number',
		'url'        => 'url',
		'email'      => 'email',
		'select'     => 'choice',
		'radio'      => 'choice',
		'true_false' => 'bool',
		'wysiwyg'    => 'html',
	);

	/** Product taxonomies with a field of their own, or only WooCommerce's to keep. */
	private const OWN = array( 'product_type', 'product_visibility', 'product_cat', 'product_tag', 'product_shipping_class', 'product_brand' );

	/** Meta keys never written: WooCommerce's unprotected one and ours. */
	private const NO_META = '/^(total_sales$|_|cbc)/';

	/** @var array|null Found once per request; reset() forgets it. */
	private static ?array $found = null;

	/** @var array<string, bool>|null What the licence allows, read once per request; reset() forgets it. */
	private static ?array $licence = null;

	/** @var array<string, string> Product taxonomy => the folder of the plugin that registered it. */
	private static array $owners = array();

	public static function is( string $id ): bool {
		return (bool) preg_match( self::ID, $id );
	}

	/**
	 * Whether the licence lets a target be written: '' is every plan; acf, taxonomies and meta are
	 * the extended targets (in a development copy too, as the other limits: Offers::dev()).
	 */
	public static function allowed( array $target ): bool {
		self::$licence ??= array(
			'acf'        => Offers::licensed( License::allows_acf() ),
			'taxonomies' => Offers::licensed( License::allows_plugin_taxonomies() ),
			'meta'       => Offers::licensed( License::allows_meta() ),
		);

		return self::$licence[ $target['license'] ] ?? true;
	}

	/**
	 * registered_taxonomy: the plugin whose file called register_taxonomy() for products, from the
	 * call stack (Plugin::boot() listens from plugins_loaded, before the plugins register theirs on
	 * init). A taxonomy of a theme or a must-use plugin has none.
	 *
	 * @param string       $taxonomy    Taxonomy name.
	 * @param array|string $object_type Its object types.
	 */
	public static function registered( string $taxonomy, $object_type ): void {
		if ( ! in_array( 'product', (array) $object_type, true ) ) {
			return;
		}

		$plugins = wp_normalize_path( WP_PLUGIN_DIR ) . '/';

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the only way to know a taxonomy's plugin.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );

			if ( str_starts_with( $file, $plugins ) ) {
				self::$owners[ $taxonomy ] = strtok( substr( $file, strlen( $plugins ) ), '/' );

				return;
			}
		}
	}

	/** The menu group of a taxonomy: its plugin's name, or "Dodatne taksonomije". */
	private static function group( string $taxonomy ): string {
		$folder = self::$owners[ $taxonomy ] ?? '';

		if ( '' !== $folder ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( get_plugins() as $file => $plugin ) {
				if ( str_starts_with( $file, $folder . '/' ) && '' !== (string) ( $plugin['Name'] ?? '' ) ) {
					return (string) $plugin['Name'];
				}
			}
		}

		return __( 'Dodatne taksonomije', 'connect-by-code' );
	}

	/** The label of a taxonomy for the brand's switches, with its plugin when known: "Brand (YITH …)". */
	public static function taxonomy_label( string $taxonomy ): string {
		$object = get_taxonomy( $taxonomy );
		$label  = $object ? (string) ( $object->labels->singular_name ?? $object->label ) : $taxonomy;
		$group  = self::group( $taxonomy );

		return __( 'Dodatne taksonomije', 'connect-by-code' ) === $group ? $label : $label . ' (' . $group . ')';
	}

	/** Found and licensed again on the next call (an attribute or a field was just added, another plan). */
	public static function reset(): void {
		self::$found   = null;
		self::$licence = null;
	}

	/**
	 * The shop's targets by id, in the shape of Profile::targets(), with: values (select and radio:
	 * value => label) and write (where it goes).
	 *
	 * @param callable $field Profile's target maker: label, group, type, choices, names, kinds, extra.
	 * @return array<string, array>
	 */
	public static function found( callable $field ): array {
		if ( null !== self::$found ) {
			return self::$found;
		}

		$out   = array();
		$lists = array( 'gather' => true );
		$pa    = array();

		foreach ( function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array() as $attribute ) {
			$taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );
			$pa[]     = $taxonomy;

			if ( taxonomy_exists( $taxonomy ) ) {
				$id         = 'attr:' . (int) $attribute->attribute_id;
				$out[ $id ] = $field( $attribute->attribute_label, __( 'Attributes', 'woocommerce' ), 'tags', array( $id => array( $attribute->attribute_label, true ) ), array(), array(), $lists + array( 'write' => array( 'taxonomy' => $taxonomy, 'attribute' => (int) $attribute->attribute_id ) ) );
			}
		}

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			// Internal ones (no screen of their own), those with a field of their own, attributes.
			if ( ! $taxonomy->show_ui || in_array( $taxonomy->name, self::OWN, true ) || in_array( $taxonomy->name, $pa, true ) ) {
				continue;
			}

			$id         = 'tax:' . $taxonomy->name;
			$label      = (string) ( $taxonomy->labels->singular_name ?? $taxonomy->label );
			$out[ $id ] = $field( $label, self::group( $taxonomy->name ), 'tags', array( $id => array( $label, true ) ), array(), array(), $lists + array( 'license' => 'taxonomies', 'write' => array( 'taxonomy' => $taxonomy->name ) ) );
		}

		$out += self::acf( $field );

		foreach ( self::meta() as $key => [ $label, $type ] ) {
			$id         = 'meta:' . $key;
			$out[ $id ] = $field( $label, __( 'Prilagođena polja', 'connect-by-code' ), $type, array( $id => array( $label, false ) ), array(), array(), array( 'license' => 'meta', 'write' => array( 'meta' => $key ) ) );
		}

		self::$found = $out;

		return $out;
	}

	/**
	 * Top-level fields of the supported types in ACF groups shown on products; a label two fields
	 * share gets its group's title.
	 */
	private static function acf( callable $field ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$fields = array();

		foreach ( acf_get_field_groups() as $group ) {
			if ( empty( $group['active'] ) || ! self::on_products( (array) ( $group['location'] ?? array() ) ) ) {
				continue;
			}

			foreach ( (array) acf_get_fields( $group ) as $acf ) {
				// One value per field: a select of several values is not offered.
				if ( isset( self::ACF[ $acf['type'] ?? '' ] ) && ! ( 'select' === $acf['type'] && ! empty( $acf['multiple'] ) ) && '' !== (string) ( $acf['key'] ?? '' ) ) {
					$fields[] = array( $acf, (string) $group['key'], (string) $group['title'] );
				}
			}
		}

		$labels = array_count_values( array_map( static fn( $f ) => (string) $f[0]['label'], $fields ) );
		$out    = array();

		foreach ( $fields as [ $acf, $group, $title ] ) {
			$id         = 'acf:' . $acf['key'];
			$label      = (string) $acf['label'] . ( $labels[ (string) $acf['label'] ] > 1 ? ' (' . $title . ')' : '' );
			$out[ $id ] = $field(
				$label,
				'ACF',
				self::ACF[ $acf['type'] ],
				array( $id => array( $label, false ) ),
				array(),
				array(),
				array(
					'license' => 'acf',
					'values'  => in_array( $acf['type'], array( 'select', 'radio' ), true ) ? array_map( 'strval', (array) ( $acf['choices'] ?? array() ) ) : array(),
					'write'   => array( 'acf' => $acf['key'], 'group' => $group, 'type' => $acf['type'] ),
				)
			);
		}

		return $out;
	}

	/**
	 * A group shown on products: one of its rule sets asks for the product post type, or for a term
	 * of a product taxonomy (only those products then: checked again for each product on write).
	 */
	private static function on_products( array $location ): bool {
		foreach ( $location as $rules ) {
			foreach ( (array) $rules as $rule ) {
				$value = (string) ( $rule['value'] ?? '' );

				if ( '==' === ( $rule['operator'] ?? '' ) && ( ( 'post_type' === ( $rule['param'] ?? '' ) && 'product' === $value ) || ( 'post_taxonomy' === ( $rule['param'] ?? '' ) && in_array( strtok( $value, ':' ), get_object_taxonomies( 'product' ), true ) ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Meta keys that may be mapped: registered for products with one scalar value, and those the
	 * filter cbc_meta_targets adds (key => label); never protected, WooCommerce's or ours.
	 *
	 * @return array<string, array{0: string, 1: string}> key => label, type.
	 */
	private static function meta(): array {
		$types = array( 'string' => 'text', 'number' => 'number', 'integer' => 'number', 'boolean' => 'bool' );
		$keys  = array();

		foreach ( get_registered_meta_keys( 'post', 'product' ) as $key => $meta ) {
			if ( ! empty( $meta['single'] ) && isset( $types[ $meta['type'] ?? '' ] ) ) {
				$keys[ $key ] = array( (string) ( ( $meta['description'] ?? '' ) ?: $key ), $types[ $meta['type'] ] );
			}
		}

		/**
		 * Product meta keys a supplier field may fill: key => label (text).
		 *
		 * @param array<string, string> $allowed Registered ones are already there.
		 */
		foreach ( (array) apply_filters( 'cbc_meta_targets', array() ) as $key => $label ) {
			$keys[ (string) $key ] ??= array( (string) $label, 'text' );
		}

		return array_filter( $keys, static fn( $key ) => is_string( $key ) && preg_match( '/^[A-Za-z0-9_\-]+$/', $key ) && ! preg_match( self::NO_META, $key ) && ! is_protected_meta( $key, 'post' ), ARRAY_FILTER_USE_KEY );
	}
}
