<?php
/**
 * Dobavljač na WooCommerce popisu proizvoda.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Sync\Offer_Matcher;

defined( 'ABSPATH' ) || exit;

class Product_List {

	public static function register(): void {
		add_filter( 'manage_edit-product_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_edit-product_sortable_columns', array( self::class, 'sortable' ) );
		add_action( 'manage_product_posts_custom_column', array( self::class, 'cell' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'dropdown' ), 20, 2 );
		add_action( 'pre_get_posts', array( self::class, 'filter_query' ) );
		add_filter( 'posts_clauses', array( self::class, 'sort_clauses' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'skip_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_skip_field' ) );
	}

	public static function assets( string $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		wp_register_style( 'cbc-product-list', false, array(), CBC_VERSION );
		wp_enqueue_style( 'cbc-product-list' );
		wp_add_inline_style(
			'cbc-product-list',
			'body.post-type-product .wp-list-table .column-cbc_supplier{width:11%;white-space:nowrap;}'
			. 'body.post-type-product .tablenav .actions{margin-bottom:10px;}'
		);
	}

	public static function skip_field(): void {
		woocommerce_wp_checkbox(
			array(
				'id'          => Offer_Matcher::META_SKIP_SYNC,
				'label'       => __( 'Ne ažuriraj ovaj proizvod', 'connect-by-code' ),
				'description' => __( 'Plugin ne mijenja naziv, cijenu, zalihu ni slike.', 'connect-by-code' ),
				'value'       => get_post_meta( get_the_ID(), Offer_Matcher::META_SKIP_SYNC, true ),
			)
		);
	}

	/**
	 * @param \WC_Product $product
	 */
	public static function save_skip_field( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$product->update_meta_data(
			Offer_Matcher::META_SKIP_SYNC,
			isset( $_POST[ Offer_Matcher::META_SKIP_SYNC ] ) ? 'yes' : 'no'
		);
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$next  = array();
		$added = false;

		foreach ( $columns as $key => $label ) {
			$next[ $key ] = $label;

			if ( 'sku' === $key ) {
				$next['cbc_supplier'] = 'Dobavljač';
				$added                = true;
			}
		}

		if ( ! $added ) {
			$next['cbc_supplier'] = 'Dobavljač';
		}

		return $next;
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public static function sortable( array $columns ): array {
		$columns['cbc_supplier'] = 'cbc_supplier';

		return $columns;
	}

	/**
	 * @param string $post_type
	 * @param string $which
	 */
	public static function dropdown( string $post_type, string $which = 'top' ): void {
		if ( 'product' !== $post_type || 'top' !== $which ) {
			return;
		}

		$selected = isset( $_GET['cbc_supplier'] ) ? (int) $_GET['cbc_supplier'] : 0;

		echo '<select name="cbc_supplier">';
		echo '<option value="">' . esc_html__( 'Filtriraj po dobavljaču', 'connect-by-code' ) . '</option>';

		foreach ( self::names() as $id => $name ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $id,
				selected( $selected, (int) $id, false ),
				esc_html( $name )
			);
		}

		echo '</select>';
	}

	public static function filter_query( \WP_Query $query ): void {
		if ( ! self::is_product_list( $query ) ) {
			return;
		}

		$id = isset( $_GET['cbc_supplier'] ) ? (int) $_GET['cbc_supplier'] : 0;

		if ( $id < 1 ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' );

		if ( ! is_array( $meta_query ) ) {
			$meta_query = array();
		}

		$meta_query[] = array(
			'key'   => Offer_Matcher::META_WINNER,
			'value' => (string) $id,
		);

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * @param array<string, string> $clauses
	 * @return array<string, string>
	 */
	public static function sort_clauses( array $clauses, \WP_Query $query ): array {
		if ( ! self::is_product_list( $query ) || 'cbc_supplier' !== $query->get( 'orderby' ) ) {
			return $clauses;
		}

		global $wpdb;

		$winner    = esc_sql( Offer_Matcher::META_WINNER );
		$stored    = esc_sql( Offer_Matcher::META_WINNER_NAME );
		$suppliers = $wpdb->prefix . 'cbc_suppliers';
		$order     = 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC';
		$label     = "COALESCE(NULLIF(cbc_supplier_row.name, ''), NULLIF(cbc_winner_name.meta_value, ''))";

		$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} AS cbc_winner_meta ON ({$wpdb->posts}.ID = cbc_winner_meta.post_id AND cbc_winner_meta.meta_key = '{$winner}')";
		$clauses['join'] .= " LEFT JOIN {$suppliers} AS cbc_supplier_row ON (cbc_supplier_row.id = cbc_winner_meta.meta_value)";
		$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} AS cbc_winner_name ON ({$wpdb->posts}.ID = cbc_winner_name.post_id AND cbc_winner_name.meta_key = '{$stored}')";

		if ( '' === $clauses['groupby'] ) {
			$clauses['groupby'] = "{$wpdb->posts}.ID";
		}

		$clauses['orderby'] = "CASE WHEN MAX({$label}) IS NULL THEN 1 ELSE 0 END ASC, MAX({$label}) {$order}, {$wpdb->posts}.ID DESC";

		return $clauses;
	}

	private static function is_product_list( \WP_Query $query ): bool {
		return is_admin() && $query->is_main_query() && 'product' === $query->get( 'post_type' );
	}

	/**
	 * @param string $column
	 * @param int    $post_id
	 */
	public static function cell( $column, $post_id ): void {
		if ( 'cbc_supplier' !== $column ) {
			return;
		}

		$id   = (int) get_post_meta( (int) $post_id, Offer_Matcher::META_WINNER, true );
		$name = $id > 0 ? ( self::names()[ $id ] ?? '' ) : '';

		if ( '' === $name ) {
			$name = (string) get_post_meta( (int) $post_id, Offer_Matcher::META_WINNER_NAME, true );
		}

		if ( '' !== $name ) {
			echo esc_html( $name );
		}
	}

	/**
	 * @return array<int, string>
	 */
	private static function names(): array {
		static $names = null;

		if ( is_array( $names ) ) {
			return $names;
		}

		global $wpdb;

		$names = array();
		$rows  = $wpdb->get_results( 'SELECT id, name FROM ' . $wpdb->prefix . 'cbc_suppliers', ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return $names;
		}

		foreach ( $rows as $row ) {
			$names[ (int) $row['id'] ] = (string) $row['name'];
		}

		return $names;
	}
}
