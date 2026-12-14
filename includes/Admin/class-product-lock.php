<?php
/**
 * Per-product choices on the WooCommerce product screen: leave the product alone, or keep its
 * text and pictures while price and stock still follow the supplier. The meta keys are V1's.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Links;
use ConnectByCode\Import\Product_Writer;

defined( 'ABSPATH' ) || exit;

class Product_Lock {

	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'fields' ) );
		add_action( 'woocommerce_process_product_meta', array( self::class, 'save' ) );
	}

	public static function fields(): void {
		global $post;

		$id = $post instanceof \WP_Post ? (int) $post->ID : 0;

		if ( ! self::shown( $id ) ) {
			return;
		}

		echo '<div class="options_group">';

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Writer::LOCKED,
				'label'       => __( 'Ne ažuriraj ovaj proizvod', 'connect-by-code' ),
				'description' => __( 'Uvoz ne dira ni cijenu, ni zalihu, ni naziv, ni slike i ne stvara drugi proizvod s istom šifrom.', 'connect-by-code' ),
				'value'       => (string) get_post_meta( $id, Product_Writer::LOCKED, true ),
				'cbvalue'     => 'yes',
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Writer::PRICES_ONLY,
				'label'       => __( 'Ažuriraj samo zalihe i cijenu', 'connect-by-code' ),
				'description' => __( 'Naziv, opis i slike ostaju. Cijena i zaliha stižu od dobavljača.', 'connect-by-code' ),
				'value'       => in_array( (string) get_post_meta( $id, Product_Writer::PRICES_ONLY, true ), array( 'yes', '1' ), true ) ? 'yes' : '',
				'cbvalue'     => 'yes',
			)
		);

		echo '</div>';
	}

	public static function save( int $id ): void {
		if ( ! self::shown( $id ) && ! isset( $_POST[ Product_Writer::LOCKED ] ) && ! isset( $_POST[ Product_Writer::PRICES_ONLY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product nonce.
			return;
		}

		$locked = isset( $_POST[ Product_Writer::LOCKED ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product nonce.
		$prices = ! $locked && isset( $_POST[ Product_Writer::PRICES_ONLY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product nonce.

		if ( $locked ) {
			update_post_meta( $id, Product_Writer::LOCKED, 'yes' );
		} else {
			delete_post_meta( $id, Product_Writer::LOCKED );
		}

		if ( $prices ) {
			update_post_meta( $id, Product_Writer::PRICES_ONLY, 'yes' );
		} else {
			delete_post_meta( $id, Product_Writer::PRICES_ONLY );
		}
	}

	/** A product this plugin already touches, or one that already carries the V1 flags. */
	private static function shown( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}

		if ( 'yes' === (string) get_post_meta( $id, Product_Writer::LOCKED, true ) ) {
			return true;
		}

		if ( in_array( (string) get_post_meta( $id, Product_Writer::PRICES_ONLY, true ), array( 'yes', '1' ), true ) ) {
			return true;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'cbc_links';
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$table} WHERE product_id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.

		return (int) $found === $id;
	}
}
