<?php
/**
 * The supplier on the WooCommerce products list: a column and a filter, both by the winning offer.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Schema;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Product_List {

	private const COLUMN = 'cbc_supplier';

	private const PARAM = 'cbc_supplier';

	private const BRAND_COLUMN = 'taxonomy-product_brand';

	/** @var array<int, string> Product ID => winning supplier, empty for products the plugin did not write. */
	private array $winners = array();

	private bool $loaded = false;

	public function register(): void {
		add_filter( 'manage_edit-product_columns', array( $this, 'columns' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_filter( 'woocommerce_products_admin_list_table_filters', array( $this, 'filters' ), 20 );
		add_filter( 'posts_where', array( $this, 'where' ), 10, 2 );
		add_action( 'admin_head-edit.php', array( $this, 'style' ) );
	}

	/**
	 * After Marke proizvoda, or before the featured star when the shop has no brands column.
	 *
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public function columns( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$label = __( 'Dobavljač', 'connect-by-code' );
		$after = isset( $columns[ self::BRAND_COLUMN ] ) ? self::BRAND_COLUMN : '';
		$out   = array();

		foreach ( $columns as $key => $title ) {
			if ( '' === $after && 'featured' === $key ) {
				$out[ self::COLUMN ] = $label;
			}

			$out[ $key ] = $title;

			if ( $after === $key ) {
				$out[ self::COLUMN ] = $label;
			}
		}

		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = $label;
		}

		return $out;
	}

	public function column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$supplier = $this->winner( (int) $post_id );

		if ( '' === $supplier ) {
			echo '<span class="na">&ndash;</span>';
			return;
		}

		printf(
			'<a href="%1$s">%2$s</a>',
			esc_url( self::filter_url( $supplier ) ),
			esc_html( self::label( $supplier ) )
		);
	}

	/**
	 * @param array<string, callable> $filters
	 * @return array<string, callable>
	 */
	public function filters( $filters ) {
		if ( is_array( $filters ) ) {
			$filters[ self::PARAM ] = array( $this, 'dropdown' );
		}

		return $filters;
	}

	public function dropdown(): void {
		$current   = self::current();
		$suppliers = self::suppliers();

		if ( '' !== $current && ! isset( $suppliers[ $current ] ) ) {
			$suppliers[ $current ] = self::label( $current );
		}

		if ( ! $suppliers ) {
			return;
		}

		$text = __( 'Filtriraj po dobavljaču', 'connect-by-code' );

		echo '<label for="cbc-supplier-filter" class="screen-reader-text">' . esc_html( $text ) . '</label>';
		echo '<select name="' . esc_attr( self::PARAM ) . '" id="cbc-supplier-filter">';
		echo '<option value="">' . esc_html( $text ) . '</option>';

		foreach ( $suppliers as $id => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $id ),
				selected( $current, $id, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	/**
	 * Only the products whose winning offer comes from the chosen supplier.
	 *
	 * @param string    $where
	 * @param \WP_Query $query
	 * @return string
	 */
	public function where( $where, $query ) {
		global $pagenow, $wpdb;

		if ( 'edit.php' !== $pagenow || ! $query instanceof \WP_Query || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) ) {
			return $where;
		}

		$supplier = self::current();

		if ( '' === $supplier ) {
			return $where;
		}

		return $where . $wpdb->prepare( ' AND EXISTS ( SELECT 1 FROM ' . Schema::products() . " cbc WHERE cbc.product_id = {$wpdb->posts}.ID AND cbc.winner = 1 AND cbc.supplier = %s )", $supplier ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Schema and $wpdb.
	}

	public function style(): void {
		global $typenow;

		if ( 'product' === $typenow ) {
			echo '<style>.wp-list-table .column-cbc_supplier{width:9%}</style>';
		}
	}

	private function winner( int $product_id ): string {
		if ( ! $this->loaded ) {
			global $wp_query;

			$this->loaded = true;

			if ( $wp_query instanceof \WP_Query ) {
				$this->load( array_map( static fn ( $post ): int => (int) ( is_object( $post ) ? $post->ID : $post ), (array) $wp_query->posts ) );
			}
		}

		if ( ! array_key_exists( $product_id, $this->winners ) ) {
			$this->load( array( $product_id ) );
		}

		return $this->winners[ $product_id ] ?? '';
	}

	/**
	 * @param list<int> $ids
	 */
	private function load( array $ids ): void {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( $ids ) ) );

		if ( ! $ids ) {
			return;
		}

		foreach ( $ids as $id ) {
			$this->winners[ $id ] = '';
		}

		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, supplier FROM ' . Schema::products() . " WHERE winner = 1 AND product_id IN ({$in})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, placeholders built above.

		foreach ( (array) $rows as $row ) {
			$this->winners[ (int) $row->product_id ] = (string) $row->supplier;
		}
	}

	/**
	 * Suppliers that win at least one product, by name.
	 *
	 * @return array<string, string>
	 */
	private static function suppliers(): array {
		global $wpdb;

		$list = array();

		// One short lookup per saved supplier on the primary key (supplier, sku), instead of a DISTINCT over
		// every link on each product list page.
		foreach ( array_keys( Sources::all() ) as $id ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE supplier = %s AND winner = 1 LIMIT 1', (string) $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$list[ (string) $id ] = self::label( (string) $id );
			}
		}

		natcasesort( $list );

		return $list;
	}

	private static function label( string $supplier ): string {
		$label = (string) ( Sources::get( $supplier )['label'] ?? '' );

		return '' !== $label ? $label : ucfirst( $supplier );
	}

	private static function filter_url( string $supplier ): string {
		return add_query_arg(
			array(
				'post_type' => 'product',
				self::PARAM => $supplier,
			),
			admin_url( 'edit.php' )
		);
	}

	private static function current(): string {
		return isset( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only narrows the list.
	}
}
