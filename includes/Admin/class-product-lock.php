<?php
/**
 * Two choices on a product the plugin imported: leave it alone, or keep its text and pictures
 * while price and stock still follow the supplier.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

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

		if ( ! Product_Writer::linked( $id ) ) {
			return;
		}

		$product = wc_get_product( $id );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		echo '<div class="options_group">';

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Writer::LOCKED,
				'label'       => __( 'Ne ažuriraj ovaj proizvod', 'connect-by-code' ),
				'description' => __( 'Uvoz ne dira ni cijenu, ni zalihu, ni naziv, ni slike. Ni pravila iz Postavki.', 'connect-by-code' ),
				'value'       => $product->get_meta( Product_Writer::LOCKED ),
				'cbvalue'     => 'yes',
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Writer::PRICES_ONLY,
				'label'       => __( 'Ažuriraj samo zalihe i cijenu', 'connect-by-code' ),
				'description' => __( 'Naziv, opis i slike ostaju. Cijena i zaliha stižu od dobavljača, a nestanak iz kataloga i dalje ide po Postavkama.', 'connect-by-code' ),
				'value'       => Product_Writer::prices_only( $product ) ? 'yes' : '',
				'cbvalue'     => 'yes',
			)
		);

		echo '</div>';

		$locked = esc_js( Product_Writer::LOCKED );
		$prices = esc_js( Product_Writer::PRICES_ONLY );

		echo '<script>jQuery(function($){var a="#' . $locked . '",b="#' . $prices . '";$(document).on("change",a,function(){if(this.checked){$(b).prop("checked",false);}});$(document).on("change",b,function(){if(this.checked){$(a).prop("checked",false);}});});</script>';
	}

	public static function save( int $id ): void {
		if ( ! Product_Writer::linked( $id ) ) {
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
}
