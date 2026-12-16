<?php
/**
 * Photos of a V1 shop from before the media library (V1 0.4: only the supplier URL in product meta).
 * After the move from the old hub (Migration\V1_Hub) those products are written once more, so the
 * photo queue brings the mapped photos in as attachments (Product_Media::seal() then drops the URL
 * meta). Until then the old URL is still shown wherever WooCommerce shows the product image, so the
 * shop never loses a photo on the way. A product with its own image, or a locked one, is left alone.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

class Legacy_Photos {

	/** '1' while products still carry an old photo URL. */
	private const OPTION = 'cbc_legacy_photos';

	public static function boot(): void {
		if ( '1' !== (string) get_option( self::OPTION, '' ) ) {
			return;
		}

		// Once a day: the last old URL gone, the filters go too.
		if ( false === get_transient( self::OPTION ) ) {
			set_transient( self::OPTION, 1, DAY_IN_SECONDS );
			self::settle();
		}

		add_filter( 'woocommerce_product_get_image', array( self::class, 'image' ), 10, 2 );
		add_filter( 'woocommerce_single_product_image_thumbnail_html', array( self::class, 'single' ), 10, 2 );
	}

	public static function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", Product_Media::META_IMAGE ) );
	}

	/**
	 * Links of products that still show an old URL lose their content hash, so the next pass writes them
	 * once and queues their mapped photos. Locked products and products with their own image stay.
	 *
	 * @return int Products queued this way.
	 */
	public static function requeue(): int {
		global $wpdb;

		$table = Schema::products();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		$done = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} c
				JOIN {$wpdb->postmeta} u ON u.post_id = c.product_id AND u.meta_key = %s AND u.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = c.product_id AND t.meta_key = '_thumbnail_id' AND t.meta_value > 0
				LEFT JOIN {$wpdb->postmeta} l ON l.post_id = c.product_id AND l.meta_key = '_cbc_locked' AND l.meta_value = 'yes'
				SET c.hash = ''
				WHERE c.product_id > 0 AND t.post_id IS NULL AND l.post_id IS NULL",
				Product_Media::META_IMAGE
			)
		);

		self::settle();

		return $done;
	}

	/** Shows the old URLs while any product has one. */
	public static function settle(): void {
		if ( self::count() > 0 ) {
			update_option( self::OPTION, '1', true );
		} else {
			delete_option( self::OPTION );
		}
	}

	/**
	 * @param string      $html
	 * @param \WC_Product $product
	 */
	public static function image( $html, $product ) {
		$url = $product instanceof \WC_Product ? self::url( $product ) : '';

		return '' === $url ? $html : sprintf( '<img src="%s" alt="%s" class="attachment-woocommerce_thumbnail size-woocommerce_thumbnail" loading="lazy" decoding="async" />', esc_url( $url ), esc_attr( $product->get_name() ) );
	}

	/**
	 * The single product page's placeholder (no image id), only there.
	 *
	 * @param string $html
	 * @param int    $attachment_id
	 */
	public static function single( $html, $attachment_id ) {
		global $product;

		$url = (int) $attachment_id < 1 && $product instanceof \WC_Product ? self::url( $product ) : '';

		return '' === $url ? $html : sprintf( '<div class="woocommerce-product-gallery__image"><img src="%s" alt="%s" class="wp-post-image" decoding="async" /></div>', esc_url( $url ), esc_attr( $product->get_name() ) );
	}

	private static function url( \WC_Product $product ): string {
		if ( (int) $product->get_image_id() > 0 ) {
			return '';
		}

		$url = (string) $product->get_meta( Product_Media::META_IMAGE, true );

		return wp_http_validate_url( $url ) && preg_match( '#^https?://#i', $url ) ? $url : '';
	}
}
