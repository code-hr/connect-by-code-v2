<?php
/**
 * Supplier images on products without the media library.
 *
 * A product keeps its image addresses in two meta fields: the main image and the gallery. Woo's image
 * filters show them wherever the product has no photo of its own; a photo the shop adds always wins.
 * Markup mirrors wc_get_gallery_image_html so FlexSlider and PhotoSwipe work on any theme that uses
 * the standard WooCommerce product gallery.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

defined( 'ABSPATH' ) || exit;

class Product_Images {

	public const META_IMAGE   = '_cbc_image_url';
	public const META_GALLERY = '_cbc_gallery_urls';

	/** Fallback when a remote image cannot be measured. */
	private const FALLBACK_W = 1200;

	private const FALLBACK_H = 1200;

	public static function register(): void {
		add_filter( 'woocommerce_product_get_image', array( self::class, 'product_image' ), 10, 4 );
		add_filter( 'woocommerce_single_product_image_thumbnail_html', array( self::class, 'single_featured_html' ), 10, 2 );
		add_filter( 'woocommerce_single_product_image_gallery_classes', array( self::class, 'gallery_classes' ) );
		add_action( 'woocommerce_product_thumbnails', array( self::class, 'gallery_thumbnails' ), 20 );
		add_filter( 'render_block_woocommerce/product-image', array( self::class, 'product_image_block' ), 10, 3 );
		add_filter( 'admin_post_thumbnail_html', array( self::class, 'admin_featured_html' ), 10, 3 );
		add_action( 'admin_footer-post.php', array( self::class, 'admin_editor_gallery' ) );
		add_action( 'admin_footer-post-new.php', array( self::class, 'admin_editor_gallery' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'front_styles' ) );
	}

	/**
	 * @param list<string> $urls Main image first.
	 */
	public static function set( \WC_Product $product, array $urls ): void {
		$urls = array_values( array_filter( array_map( array( self::class, 'sanitize_url' ), $urls ) ) );

		if ( array() === $urls ) {
			$product->delete_meta_data( self::META_IMAGE );
			$product->delete_meta_data( self::META_GALLERY );
			return;
		}

		$product->update_meta_data( self::META_IMAGE, $urls[0] );
		$product->update_meta_data( self::META_GALLERY, array_slice( $urls, 1 ) );
	}

	/**
	 * Stored supplier images, main image first.
	 *
	 * @return list<string>
	 */
	public static function urls( \WC_Product $product ): array {
		$gallery = $product->get_meta( self::META_GALLERY, true );
		$urls    = array_merge( array( (string) $product->get_meta( self::META_IMAGE, true ) ), is_array( $gallery ) ? $gallery : array() );

		return array_values( array_unique( array_filter( array_map( array( self::class, 'sanitize_url' ), $urls ) ) ) );
	}

	/**
	 * Woo marks products without attachments as without-images; CBC URL galleries still need with-images
	 * so themes and FlexSlider treat the markup as a real gallery.
	 *
	 * @param list<string> $classes
	 * @return list<string>
	 */
	public static function gallery_classes( $classes ): array {
		$classes = is_array( $classes ) ? $classes : array();
		$product = self::current_product();

		if ( null === $product || self::has_own_photos( $product ) || array() === self::urls( $product ) ) {
			return $classes;
		}

		$classes   = array_values( array_filter( $classes, static fn ( $c ): bool => 'woocommerce-product-gallery--without-images' !== (string) $c ) );
		$classes[] = 'woocommerce-product-gallery--with-images';

		return array_values( array_unique( $classes ) );
	}

	/**
	 * FlexSlider / PhotoSwipe layout helpers for remote images (no attachment sizes).
	 */
	public static function front_styles(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$css = '.woocommerce-product-gallery .flex-control-thumbs:has(> li:only-child){display:none}'
			. '.woocommerce-product-gallery__image img{display:block;width:100%;height:auto;max-width:100%;object-fit:contain}'
			. '.woocommerce-product-gallery .flex-viewport{min-height:1px}';

		wp_register_style( 'cbc-product-images', false, array(), CBC_VERSION );
		wp_enqueue_style( 'cbc-product-images' );
		wp_add_inline_style( 'cbc-product-images', $css );
	}

	/**
	 * Lists, cart, emails and the admin product list.
	 *
	 * @param string            $image
	 * @param \WC_Product|mixed $product
	 * @param string|int[]      $size
	 * @param array|mixed       $attr
	 */
	public static function product_image( $image, $product, $size, $attr ) {
		if ( ! $product instanceof \WC_Product ) {
			return $image;
		}

		$url = self::fallback_url( $product );

		if ( '' === $url ) {
			return $image;
		}

		$attr  = is_array( $attr ) ? $attr : array();
		$class = isset( $attr['class'] ) ? (string) $attr['class'] : 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail';
		$dims  = self::dimensions( $url );

		return sprintf(
			'<img src="%1$s" alt="%2$s" class="%3$s" width="%4$d" height="%5$d" loading="lazy" decoding="async" />',
			esc_url( $url ),
			esc_attr( $product->get_name() ),
			esc_attr( $class ),
			$dims[0],
			$dims[1]
		);
	}

	/**
	 * The main photo on the product page, in the markup Woo's gallery, zoom and lightbox expect.
	 *
	 * @param string $html
	 * @param int    $attachment_id
	 */
	public static function single_featured_html( $html, $attachment_id ) {
		$product = self::current_product();

		if ( $attachment_id || null === $product || self::has_own_photos( $product ) ) {
			return $html;
		}

		$urls = self::urls( $product );

		return isset( $urls[0] ) ? self::gallery_item_html( $urls[0], $product->get_name(), true ) : $html;
	}

	public static function gallery_thumbnails(): void {
		$product = self::current_product();

		if ( null === $product || self::has_own_photos( $product ) ) {
			return;
		}

		foreach ( array_slice( self::urls( $product ), 1 ) as $url ) {
			echo self::gallery_item_html( $url, $product->get_name(), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in gallery_item_html().
		}
	}

	/**
	 * The Product Image block renders Woo's placeholder itself when the product has no attachment.
	 *
	 * @param string         $html
	 * @param array          $parsed
	 * @param \WP_Block|null $block
	 */
	public static function product_image_block( $html, $parsed, $block = null ) {
		if ( ! is_string( $html ) || ! str_contains( $html, 'woocommerce-placeholder' ) ) {
			return $html;
		}

		$id      = $block instanceof \WP_Block ? (int) ( $block->context['postId'] ?? 0 ) : 0;
		$product = $id > 0 ? wc_get_product( $id ) : null;
		$url     = $product instanceof \WC_Product ? self::fallback_url( $product ) : '';

		if ( '' === $url ) {
			return $html;
		}

		$alt  = esc_attr( $product->get_name() );
		$html = preg_replace( '/\s+(?:srcset|sizes)=("[^"]*"|\'[^\']*\')/i', '', $html ) ?? $html;
		$html = preg_replace_callback( '/(<img\b[^>]*\bsrc=)("[^"]*"|\'[^\']*\')/i', static fn ( array $m ): string => $m[1] . '"' . esc_url( $url ) . '"', $html, 1 ) ?? $html;
		$html = preg_replace_callback( '/(<img\b[^>]*\balt=)("[^"]*"|\'[^\']*\')/i', static fn ( array $m ): string => $m[1] . '"' . $alt . '"', $html, 1 ) ?? $html;

		return str_replace( array( 'woocommerce-placeholder ', 'woocommerce-placeholder' ), '', $html );
	}

	/**
	 * Preview in the product editor's image box while the product has no photo of its own.
	 *
	 * @param string   $content
	 * @param int      $post_id
	 * @param int|null $thumbnail_id
	 */
	public static function admin_featured_html( $content, $post_id, $thumbnail_id ) {
		if ( $thumbnail_id || 'product' !== get_post_type( (int) $post_id ) ) {
			return $content;
		}

		$product = wc_get_product( (int) $post_id );

		if ( ! $product instanceof \WC_Product || self::has_own_photos( $product ) ) {
			return $content;
		}

		$urls = self::urls( $product );

		if ( ! isset( $urls[0] ) ) {
			return $content;
		}

		return sprintf(
			'<p class="cbc-admin-image hide-if-no-js"><img src="%1$s" alt="" /><span class="cbc-admin-image__note">%2$s</span></p>',
			esc_url( $urls[0] ),
			esc_html__( 'Slika dobavljača (Connect by CODE.). Vlastita slika proizvoda ima prednost.', 'connect-by-code' )
		) . $content;
	}

	/**
	 * Gallery images next to Woo's own gallery box in the product editor.
	 */
	public static function admin_editor_gallery(): void {
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$product = $screen && 'product' === $screen->post_type ? wc_get_product( (int) get_the_ID() ) : null;

		if ( ! $product instanceof \WC_Product || self::has_own_photos( $product ) ) {
			return;
		}

		$items = '';

		foreach ( array_slice( self::urls( $product ), 1 ) as $url ) {
			$items .= sprintf(
				'<li class="image cbc-admin-gallery-item"><img src="%1$s" alt="" /><span class="cbc-admin-image__note">%2$s</span></li>',
				esc_url( $url ),
				esc_html__( 'Dobavljač', 'connect-by-code' )
			);
		}
		?>
		<style>
			.cbc-admin-image { margin: 0 0 12px; }
			.cbc-admin-image img { display: block; max-width: 100%; height: auto; border-radius: 2px; }
			.cbc-admin-image__note { display: block; margin-top: 6px; color: #646970; font-size: 12px; }
			.cbc-admin-gallery-item { pointer-events: none; }
			.cbc-admin-gallery-item img { display: block; width: 80px; height: 80px; object-fit: contain; background: #fff; border: 1px solid #dcdcde; border-radius: 2px; }
		</style>
		<?php
		if ( '' === $items ) {
			return;
		}
		?>
		<script>
		( function () {
			var list = document.querySelector( '#product_images_container ul.product_images' );
			if ( list ) {
				list.insertAdjacentHTML( 'afterbegin', <?php echo wp_json_encode( $items ); ?> );
			}
		} )();
		</script>
		<?php
	}

	/**
	 * Supplier addresses go out over https; copies in the shop's uploads keep the shop's own address.
	 *
	 * @param mixed $url
	 */
	public static function sanitize_url( $url ): string {
		$url = is_string( $url ) ? trim( $url ) : '';

		if ( '' === $url ) {
			return '';
		}

		$uploads = wp_upload_dir( null, false );
		$base    = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );

		if ( '' !== $base && str_starts_with( $url, $base . '/' ) ) {
			return esc_url_raw( $url );
		}

		if ( str_starts_with( $url, 'http://' ) ) {
			$url = 'https://' . substr( $url, 7 );
		}

		return str_starts_with( $url, 'https://' ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * Markup aligned with wc_get_gallery_image_html so Woo FlexSlider and PhotoSwipe can walk every slide.
	 */
	private static function gallery_item_html( string $url, string $alt, bool $main ): string {
		$dims  = self::dimensions( $url );
		$class = $main
			? 'wp-post-image attachment-woocommerce_single size-woocommerce_single'
			: 'attachment-woocommerce_single size-woocommerce_single';

		return sprintf(
			'<div data-thumb="%1$s" data-thumb-alt="%2$s" class="woocommerce-product-gallery__image"><a href="%1$s"><img width="%4$d" height="%5$d" src="%1$s" alt="%2$s" class="%3$s" data-src="%1$s" data-large_image="%1$s" data-large_image_width="%4$d" data-large_image_height="%5$d" decoding="async"%6$s /></a></div>',
			esc_url( $url ),
			esc_attr( $alt ),
			esc_attr( $class ),
			$dims[0],
			$dims[1],
			$main ? '' : ' loading="lazy"'
		);
	}

	/**
	 * Real pixel size for PhotoSwipe / layout. Cached per URL so existing products work after plugin update without a sync.
	 *
	 * @return array{0: int, 1: int}
	 */
	private static function dimensions( string $url ): array {
		$key    = 'cbc_img_dim_' . md5( $url );
		$cached = get_transient( $key );

		if ( is_array( $cached ) && (int) ( $cached[0] ?? 0 ) > 0 && (int) ( $cached[1] ?? 0 ) > 0 ) {
			return array( (int) $cached[0], (int) $cached[1] );
		}

		$size = self::probe_dimensions( $url );
		$w    = $size[0] > 0 ? $size[0] : self::FALLBACK_W;
		$h    = $size[1] > 0 ? $size[1] : self::FALLBACK_H;

		set_transient( $key, array( $w, $h ), MONTH_IN_SECONDS );

		return array( $w, $h );
	}

	/**
	 * @return array{0: int, 1: int}
	 */
	private static function probe_dimensions( string $url ): array {
		$local = self::local_path( $url );

		if ( '' !== $local && is_readable( $local ) ) {
			$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $local ) : @getimagesize( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- local probe.

			if ( is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0 ) {
				return array( (int) $size[0], (int) $size[1] );
			}
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 3,
				'limit_response_size' => 65536,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 0, 0 );
		}

		$body = wp_remote_retrieve_body( $response );

		if ( '' === $body || ! function_exists( 'getimagesizefromstring' ) ) {
			return array( 0, 0 );
		}

		$size = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- remote probe.

		if ( ! is_array( $size ) || (int) $size[0] < 1 || (int) $size[1] < 1 ) {
			return array( 0, 0 );
		}

		return array( (int) $size[0], (int) $size[1] );
	}

	/**
	 * Map an uploads URL back to a filesystem path when the shop already holds a CBC copy.
	 */
	private static function local_path( string $url ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );
		$dir     = rtrim( (string) ( $uploads['basedir'] ?? '' ), '/\\' );

		if ( '' === $base || '' === $dir || ! str_starts_with( $url, $base . '/' ) ) {
			return '';
		}

		$rel = substr( $url, strlen( $base ) );

		return $dir . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
	}

	private static function current_product(): ?\WC_Product {
		$product = wc_get_product( get_the_ID() );

		return $product instanceof \WC_Product ? $product : null;
	}

	private static function has_own_photos( \WC_Product $product ): bool {
		return (int) $product->get_image_id() > 0 || array() !== $product->get_gallery_image_ids();
	}

	/**
	 * The image for spots where Woo shows its placeholder: the shop's own gallery photo first, then the supplier's.
	 */
	private static function fallback_url( \WC_Product $product ): string {
		if ( (int) $product->get_image_id() > 0 ) {
			return '';
		}

		$gallery = $product->get_gallery_image_ids();

		if ( array() !== $gallery ) {
			$url = wp_get_attachment_image_url( (int) $gallery[0], 'woocommerce_thumbnail' );

			return is_string( $url ) ? $url : '';
		}

		return self::urls( $product )[0] ?? '';
	}
}
