<?php
/**
 * Remote featured + gallery URLs without the media library.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Plugin;
use ConnectByCode\Suppliers\Msan;

defined( 'ABSPATH' ) || exit;

class Images {

	public const META_IMAGE   = '_cbc_image_url';
	public const META_GALLERY = '_cbc_gallery_urls';

	public static function register(): void {
		add_filter( 'woocommerce_product_get_image', array( self::class, 'product_image' ), 10, 5 );
		add_filter( 'woocommerce_single_product_image_thumbnail_html', array( self::class, 'single_featured_html' ), 10, 2 );
		add_action( 'woocommerce_product_thumbnails', array( self::class, 'gallery_thumbnails' ), 20 );
		add_filter( 'woocommerce_placeholder_img_src', array( self::class, 'placeholder_src' ) );
		add_filter( 'render_block_woocommerce/product-image', array( self::class, 'product_image_block' ), 10, 3 );
		add_filter( 'admin_post_thumbnail_html', array( self::class, 'admin_featured_html' ), 10, 3 );
		add_action( 'admin_footer-post.php', array( self::class, 'admin_editor_gallery' ) );
		add_action( 'admin_footer-post-new.php', array( self::class, 'admin_editor_gallery' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'front_styles' ) );
	}

	/**
	 * Hide the FlexSlider thumbnail strip when the product has only one photo.
	 */
	public static function front_styles(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		wp_register_style( 'cbc-product-images', false, array(), CBC_VERSION );
		wp_enqueue_style( 'cbc-product-images' );
		wp_add_inline_style(
			'cbc-product-images',
			'.woocommerce-product-gallery .flex-control-thumbs:has(> li:only-child){display:none}'
		);
	}

	/**
	 * Show the imported featured URL inside Woo's product image metabox.
	 *
	 * @param string $content
	 * @param int    $post_id
	 * @param int    $thumbnail_id
	 */
	public static function admin_featured_html( $content, $post_id, $thumbnail_id ) {
		if ( $thumbnail_id || ! function_exists( 'get_current_screen' ) ) {
			return $content;
		}

		$screen = get_current_screen();

		if ( ! $screen || 'product' !== $screen->post_type ) {
			return $content;
		}

		$product = wc_get_product( (int) $post_id );

		if ( ! $product instanceof \WC_Product || self::has_own_photos( $product ) ) {
			return $content;
		}

		$url = self::featured_url( $product );

		if ( '' === $url ) {
			return $content;
		}

		$preview = sprintf(
			'<p class="cbc-admin-image hide-if-no-js"><img src="%1$s" alt="" /><span class="cbc-admin-image__note">%2$s</span></p>',
			esc_url( $url ),
			esc_html__( 'Uvezena slika (Connect)', 'connect-by-code' )
		);

		return $preview . $content;
	}

	public static function admin_editor_gallery(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		$product = wc_get_product( (int) get_the_ID() );

		if ( ! $product instanceof \WC_Product || self::has_own_photos( $product ) ) {
			return;
		}

		$extra = self::gallery_urls( $product );

		if ( array() === $extra ) {
			return;
		}

		$items = '';

		foreach ( $extra as $url ) {
			$items .= sprintf(
				'<li class="image cbc-admin-gallery-item"><img src="%1$s" alt="" /><span class="cbc-admin-image__note">%2$s</span></li>',
				esc_url( $url ),
				esc_html__( 'Connect', 'connect-by-code' )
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
		<script>
		(function () {
			var list = document.querySelector('#product_images_container ul.product_images');
			if (!list) { return; }
			list.insertAdjacentHTML('afterbegin', <?php echo wp_json_encode( $items ); ?>);
		})();
		</script>
		<?php
	}

	/**
	 * @param string       $image
	 * @param \WC_Product  $product
	 * @param string|array $size
	 * @param array        $attr
	 * @param bool         $placeholder
	 */
	public static function product_image( $image, $product, $size, $attr, $placeholder ) {
		if ( ! $product instanceof \WC_Product ) {
			return $image;
		}

		$url = self::fallback_image_url( $product );

		if ( '' === $url ) {
			return $image;
		}

		$alt = $product->get_name();
		$attr = is_array( $attr ) ? $attr : array();
		$class = isset( $attr['class'] ) ? (string) $attr['class'] : 'attachment-woocommerce_thumbnail size-woocommerce_thumbnail';

		return sprintf(
			'<img src="%s" alt="%s" class="%s" loading="lazy" />',
			esc_url( $url ),
			esc_attr( $alt ),
			esc_attr( $class )
		);
	}

	/**
	 * @param string $html
	 * @param int    $attachment_id
	 */
	public static function single_featured_html( $html, $attachment_id ) {
		if ( $attachment_id || ! function_exists( 'is_product' ) || ! is_product() ) {
			return $html;
		}

		$product = wc_get_product( get_the_ID() );

		if ( ! $product instanceof \WC_Product || self::has_own_photos( $product ) ) {
			return $html;
		}

		$url = self::featured_url( $product );

		if ( '' === $url ) {
			return $html;
		}

		return self::gallery_item_html( $url, $product->get_name(), true );
	}

	public static function gallery_thumbnails(): void {
		$product = wc_get_product( get_the_ID() );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		if ( self::has_own_photos( $product ) ) {
			return;
		}

		foreach ( self::gallery_urls( $product ) as $url ) {
			echo self::gallery_item_html( $url, $product->get_name(), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * @param string $src
	 */
	public static function placeholder_src( $src ) {
		if ( ! is_singular( 'product' ) ) {
			return $src;
		}

		$product = wc_get_product( get_the_ID() );

		if ( ! $product instanceof \WC_Product || (int) $product->get_image_id() > 0 ) {
			return $src;
		}

		$url = self::fallback_image_url( $product );

		return '' !== $url ? $url : $src;
	}

	/**
	 * Shop/archive Product Image blocks skip get_image() when there is no attachment.
	 *
	 * @param string         $html
	 * @param array          $parsed
	 * @param \WP_Block|null $block
	 */
	public static function product_image_block( $html, $parsed, $block = null ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}

		$post_id = 0;

		if ( is_object( $block ) && isset( $block->context['postId'] ) ) {
			$post_id = (int) $block->context['postId'];
		}

		$product = $post_id > 0 ? wc_get_product( $post_id ) : null;
		$url     = $product instanceof \WC_Product ? self::fallback_image_url( $product ) : '';
		$had     = false !== strpos( $html, 'woocommerce-placeholder' );

		if ( ! $product instanceof \WC_Product || '' === $url || ! $had ) {
			return $html;
		}

		$html = preg_replace( '/\s+srcset="[^"]*"/i', '', $html ) ?? $html;
		$html = preg_replace( "/\s+srcset='[^']*'/i", '', $html ) ?? $html;
		$html = preg_replace( '/\s+sizes="[^"]*"/i', '', $html ) ?? $html;
		$html = preg_replace( "/\s+sizes='[^']*'/i", '', $html ) ?? $html;
		$html = preg_replace( '/(<img\b[^>]*\bsrc=["\'])[^"\']+/i', '$1' . esc_url( $url ), $html, 1 ) ?? $html;
		$html = str_replace( 'woocommerce-placeholder ', '', $html );
		$html = str_replace( 'woocommerce-placeholder', '', $html );
		$html = preg_replace( '/\salt=["\'][^"\']*["\']/', ' alt="' . esc_attr( $product->get_name() ) . '"', $html, 1 ) ?? $html;

		return $html;
	}

	/**
	 * Markup WooCommerce PhotoSwipe expects: anchor + data-large_image.
	 */
	private static function gallery_item_html( string $url, string $alt, bool $main ): string {
		$url   = esc_url( $url );
		$alt   = esc_attr( $alt );
		$class = $main ? 'wp-post-image' : '';

		return sprintf(
			'<div data-thumb="%1$s" data-thumb-alt="%2$s" class="woocommerce-product-gallery__image"><a href="%1$s"><img src="%1$s" alt="%2$s" class="%3$s" data-src="%1$s" data-large_image="%1$s" data-large_image_width="1200" data-large_image_height="1200" /></a></div>',
			$url,
			$alt,
			esc_attr( $class )
		);
	}

	/**
	 * The shopper uploaded a featured image or at least one gallery photo.
	 */
	private static function has_own_photos( \WC_Product $product ): bool {
		return (int) $product->get_image_id() > 0 || array() !== $product->get_gallery_image_ids();
	}

	/**
	 * First gallery attachment, used as the large image when featured is empty.
	 */
	private static function own_gallery_url( \WC_Product $product ): string {
		$ids = $product->get_gallery_image_ids();
		$id  = (int) ( $ids[0] ?? 0 );

		if ( $id < 1 ) {
			return '';
		}

		$url = wp_get_attachment_image_url( $id, 'full' );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Image to show when Woo has no featured attachment.
	 * An own gallery wins. The supplier URL is used only when both slots are empty.
	 */
	private static function fallback_image_url( \WC_Product $product ): string {
		if ( (int) $product->get_image_id() > 0 ) {
			return '';
		}

		if ( self::has_own_photos( $product ) ) {
			return self::own_gallery_url( $product );
		}

		return self::featured_url( $product );
	}

	public static function featured_url( \WC_Product $product ): string {
		$urls = self::display_urls( $product );

		return $urls[0] ?? '';
	}

	/**
	 * @return array<int, string>
	 */
	public static function gallery_urls( \WC_Product $product ): array {
		$urls = self::display_urls( $product );

		return array_values( array_slice( $urls, 1 ) );
	}

	/**
	 * @return array<int, string>
	 */
	private static function display_urls( \WC_Product $product ): array {
		$raw = $product->get_meta( self::META_GALLERY, true );

		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : preg_split( '/\s+/', $raw );
		}

		$urls = is_array( $raw ) ? $raw : array();
		$feat = (string) $product->get_meta( self::META_IMAGE, true );

		if ( '' !== $feat ) {
			array_unshift( $urls, $feat );
		}

		return self::prefer_quality( $urls );
	}

	/**
	 * Collect every usable image URL from a joined feed row.
	 *
	 * @param array<string, string> $row
	 * @param string                $slug
	 * @return array<int, string>
	 */
	public static function from_row( array $row, string $slug, string $base = '' ): array {
		$urls = array();

		if ( 'also' === $slug ) {
			$urls = array( $row['image'] ?? '', $row['StandardImage'] ?? '' );
		} elseif ( 'asbis' === $slug ) {
			$large = '';

			if ( ! empty( $row['SMALL_IMAGE'] ) ) {
				$large = \ConnectByCode\Catalog\Indexer::asbis_larger_image( (string) $row['SMALL_IMAGE'] );
			}

			$urls = array_merge(
				array( $row['LARGE_IMAGE'] ?? '', $large ),
				preg_split( '/\s+/', (string) ( $row['_gallery'] ?? '' ) ) ?: array(),
				array( $row['Image'] ?? '' )
			);
		} elseif ( 'microline' === $slug ) {
			$urls = array(
				self::microline_url( (string) ( $row['pictureURLHighResolution'] ?? '' ), $base ),
				self::microline_url( (string) ( $row['pictureURL'] ?? '' ), $base ),
			);
		} elseif ( 'msan' === $slug ) {
			$urls = array( $row['ProductImageUrl'] ?? '' );
		}

		return self::prefer_quality( $urls );
	}

	/**
	 * Keep one URL per photo at the best available size. Drop catalog thumbs
	 * (IT4Profit wic, ALSO actebis) when an HD source exists.
	 *
	 * @param array<int, mixed> $urls
	 * @return array<int, string>
	 */
	private static function prefer_quality( array $urls ): array {
		$picked = array();

		foreach ( $urls as $url ) {
			$url = self::sanitize_url( (string) $url );

			if ( '' === $url ) {
				continue;
			}

			$url = \ConnectByCode\Catalog\Indexer::asbis_larger_image( $url );

			if ( preg_match( '#/resize/60x60x#i', $url ) ) {
				continue;
			}

			$key   = self::image_asset_key( $url );
			$score = self::image_quality_score( $url );

			if ( ! isset( $picked[ $key ] ) || $score > (int) $picked[ $key ]['score'] ) {
				$picked[ $key ] = array(
					'url'   => $url,
					'score' => $score,
				);
			}
		}

		$has_hd = false;

		foreach ( $picked as $row ) {
			if ( self::is_hd_image( (string) $row['url'] ) ) {
				$has_hd = true;
				break;
			}
		}

		if ( $has_hd ) {
			$picked = array_filter(
				$picked,
				static function ( array $row ): bool {
					return ! self::is_low_quality_image( (string) $row['url'] );
				}
			);
		}

		uasort(
			$picked,
			static function ( array $a, array $b ): int {
				return (int) $b['score'] <=> (int) $a['score'];
			}
		);

		return array_values(
			array_map(
				static function ( array $row ): string {
					return (string) $row['url'];
				},
				$picked
			)
		);
	}

	private static function image_asset_key( string $url ): string {
		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '' );
		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?? '' ) );

		if ( preg_match( '#/pimg/.+/([^/]+)$#i', $path, $match ) ) {
			return 'pimg:' . strtolower( (string) pathinfo( $match[1], PATHINFO_FILENAME ) );
		}

		if ( preg_match( '#/catalogimg/wic/\d+/([^/]+)$#i', $path, $match ) ) {
			return 'wic:' . strtolower( $match[1] );
		}

		$stem = strtolower( (string) pathinfo( $path, PATHINFO_FILENAME ) );
		$dir  = strtolower( (string) dirname( $path ) );

		if ( '' !== $host && '' !== $stem && '.' !== $stem ) {
			return $host . $dir . '/' . $stem;
		}

		return strtolower( $url );
	}

	private static function image_quality_score( string $url ): int {
		if ( preg_match( '#/resize/(\d+)x(\d+)x#i', $url, $match ) ) {
			return max( 1, (int) $match[1] * (int) $match[2] );
		}

		if ( self::is_low_quality_image( $url ) ) {
			return 1;
		}

		if ( self::is_hd_image( $url ) ) {
			return 500000;
		}

		$path = strtolower( (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '' ) );

		if ( str_ends_with( $path, '.gif' ) ) {
			return 50000;
		}

		return 100000;
	}

	private static function is_hd_image( string $url ): bool {
		if ( preg_match( '#/pimg/#i', $url ) ) {
			return true;
		}

		if ( preg_match( '#/resize/(\d+)x(\d+)x#i', $url, $match ) ) {
			return (int) $match[1] >= 400 && (int) $match[2] >= 400;
		}

		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?? '' ) );

		return str_contains( $host, '1worldsync.com' )
			|| str_contains( $host, 'icecat' );
	}

	private static function is_low_quality_image( string $url ): bool {
		if ( preg_match( '#/catalogimg/wic/#i', $url ) ) {
			return true;
		}

		$host = strtolower( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?? '' ) );

		return str_contains( $host, 'actebis-images.com' );
	}

	public static function microline_url( string $path, string $base ): string {
		$path = trim( $path );

		if ( '' === $path ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $path ) ) {
			return $path;
		}

		$base = rtrim( $base, '/' ) . '/';

		return '' !== $base ? $base . ltrim( $path, '/' ) : $path;
	}

	/**
	 * Copy MSAN B2B images (client-cert host) into a public uploads folder.
	 *
	 * @param array<int, string> $urls
	 * @return array<int, string>
	 */
	public static function localize( array $urls, string $slug, string $sku, int $supplier_id ): array {
		if ( 'msan' !== $slug || array() === $urls || $supplier_id < 1 || '' === $sku ) {
			return $urls;
		}

		$plugin   = Plugin::instance();
		$supplier = $plugin->registry()->get( 'msan' );

		if ( ! $supplier instanceof Msan ) {
			return $urls;
		}

		$credentials = $plugin->repository()->credentials( $supplier_id );

		if ( ! is_array( $credentials ) ) {
			return $urls;
		}

		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return $urls;
		}

		$dir = trailingslashit( (string) $uploads['basedir'] ) . 'cbc-images/msan';

		if ( ! wp_mkdir_p( $dir ) ) {
			return $urls;
		}

		$out = array();

		foreach ( array_values( $urls ) as $i => $raw ) {
			$url = self::sanitize_url( (string) $raw );

			if ( '' === $url ) {
				continue;
			}

			$base = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );

			if ( '' !== $base && str_starts_with( $url, $base ) ) {
				$out[] = $url;
				continue;
			}

			$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '' );
			$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
			$ext  = in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ? $ext : 'jpg';
			$name = sanitize_file_name( $sku . ( $i > 0 ? '-' . $i : '' ) . '.' . $ext );
			$dest = $dir . '/' . $name;
			$pub  = trailingslashit( (string) $uploads['baseurl'] ) . 'cbc-images/msan/' . $name;

			if ( is_file( $dest ) && filesize( $dest ) > 200 && self::looks_like_image( $dest ) ) {
				$out[] = $pub;
				continue;
			}

			$got = $supplier->download_authenticated( $url, $dest, $credentials );

			if ( is_wp_error( $got ) || ! is_file( (string) $got ) || ! self::looks_like_image( (string) $got ) ) {
				if ( is_string( $got ) && is_file( $got ) ) {
					wp_delete_file( $got );
				}

				continue;
			}

			$out[] = $pub;
		}

		return $out;
	}

	private static function looks_like_image( string $path ): bool {
		if ( ! is_file( $path ) || filesize( $path ) < 200 ) {
			return false;
		}

		$head = (string) file_get_contents( $path, false, null, 0, 16 );

		return (bool) preg_match( '/^(?:\xFF\xD8\xFF|GIF8|\x89PNG|RIFF)/', $head );
	}

	public static function sanitize_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : array();
		$base    = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );

		if ( '' !== $base && str_starts_with( $url, $base ) ) {
			return esc_url_raw( $url );
		}

		if ( str_starts_with( $url, 'http://' ) ) {
			$url = 'https://' . substr( $url, 7 );
		}

		if ( ! preg_match( '#^https://#i', $url ) ) {
			return '';
		}

		return esc_url_raw( $url );
	}
}
