<?php
/**
 * Supplier photos as normal WooCommerce attachments.
 *
 * The first image is the featured image, the rest the gallery. A photo the shop already attached
 * (no _cbc_source_url) is left alone. Hub images are fetched through the server, then sideloaded
 * the same way as a public URL, including the sizes the shop has registered.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Hub\Hub_Client;

defined( 'ABSPATH' ) || exit;

class Product_Media {

	/** Source URL on attachments this plugin created. */
	public const SOURCE = '_cbc_source_url';

	/** Legacy URL meta, removed once a product has real attachments. */
	public const META_IMAGE = '_cbc_image_url';

	public const META_GALLERY = '_cbc_gallery_urls';

	private const TIMEOUT = 20;

	private const MAX_BYTES = 10485760;

	private const TYPES = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	/**
	 * Featured + gallery from the feed. True when the product's images match the feed, or the shop owns them.
	 *
	 * @param mixed $entries list<{url: string, hub: bool}> from the feed.
	 */
	public static function apply( \WC_Product $product, string $supplier, string $sku, $entries ): bool {
		if ( self::merchant_owned( $product ) ) {
			return true;
		}

		$wanted = self::entries( $entries );
		$ids    = array();
		$ok     = true;

		foreach ( $wanted as $entry ) {
			$id = self::attachment( $product, $supplier, $sku, $entry['url'], $entry['hub'] );

			if ( $id < 1 ) {
				$ok = false;
				continue;
			}

			$ids[] = $id;
		}

		self::release( $product, $ids );

		$product->set_image_id( $ids[0] ?? 0 );
		$product->set_gallery_image_ids( array_slice( $ids, 1 ) );
		$product->delete_meta_data( self::META_IMAGE );
		$product->delete_meta_data( self::META_GALLERY );

		return $ok;
	}

	/**
	 * The shop attached at least one photo this plugin did not create.
	 */
	public static function merchant_owned( \WC_Product $product ): bool {
		foreach ( self::ids( $product ) as $id ) {
			if ( '' === (string) get_post_meta( $id, self::SOURCE, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * CBC attachments already show this feed, in order.
	 *
	 * @param mixed $entries
	 */
	public static function matches( \WC_Product $product, $entries ): bool {
		$have = array();

		foreach ( self::ids( $product ) as $id ) {
			$have[] = (string) get_post_meta( $id, self::SOURCE, true );
		}

		$want = array();

		foreach ( self::entries( $entries ) as $entry ) {
			$want[] = $entry['url'];
		}

		return $have === $want;
	}

	/**
	 * CBC photos on a product the plugin is deleting. Shop photos stay.
	 */
	public static function drop( \WC_Product $product ): void {
		self::release( $product, array() );
	}

	/**
	 * Plugin data leaving the shop: CBC attachments and leftover copy folders.
	 */
	public static function erase(): void {
		global $wpdb;

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::SOURCE ) );

		foreach ( array_map( 'intval', is_array( $ids ) ? $ids : array() ) as $id ) {
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
		}

		delete_post_meta_by_key( self::META_IMAGE );
		delete_post_meta_by_key( self::META_GALLERY );
		delete_post_meta_by_key( self::SOURCE );

		$uploads = wp_upload_dir( null, false );
		$root    = untrailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . '/cbc-images';

		if ( ! empty( $uploads['error'] ) || ! is_dir( $root ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- own folder in uploads.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- own folder in uploads.
	}

	/**
	 * @param mixed $entries
	 * @return list<array{url: string, hub: bool}>
	 */
	private static function entries( $entries ): array {
		$clean = array();
		$seen  = array();

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			$url = self::source( is_array( $entry ) ? ( $entry['url'] ?? '' ) : '' );

			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}

			$seen[ $url ] = true;
			$clean[]      = array(
				'url' => $url,
				'hub' => ! empty( $entry['hub'] ),
			);
		}

		return $clean;
	}

	/**
	 * @param mixed $url
	 */
	private static function source( $url ): string {
		$url = is_string( $url ) ? trim( $url ) : '';

		if ( str_starts_with( $url, 'http://' ) ) {
			$url = 'https://' . substr( $url, 7 );
		}

		return str_starts_with( $url, 'https://' ) ? (string) esc_url_raw( $url ) : '';
	}

	/**
	 * @return list<int>
	 */
	private static function ids( \WC_Product $product ): array {
		$ids = array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', $product->get_gallery_image_ids() ) );

		return array_values( array_filter( $ids ) );
	}

	private static function attachment( \WC_Product $product, string $supplier, string $sku, string $url, bool $hub ): int {
		$found = self::find( $url );

		if ( $found > 0 ) {
			return $found;
		}

		$file = $hub ? self::hub_file( $supplier, $sku, $url ) : self::public_file( $url );

		if ( '' === $file ) {
			return 0;
		}

		self::files();

		$id = media_handle_sideload(
			array(
				'name'     => self::filename( $sku, $url ),
				'tmp_name' => $file,
			),
			$product->get_id()
		);

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $file );

			return 0;
		}

		update_post_meta( (int) $id, self::SOURCE, $url );

		return (int) $id;
	}

	private static function find( string $url ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::SOURCE, $url ) );
	}

	private static function public_file( string $url ): string {
		self::files();

		$file = download_url( $url, self::TIMEOUT );

		if ( is_wp_error( $file ) || ! self::is_image( (string) $file ) ) {
			if ( is_string( $file ) ) {
				wp_delete_file( $file );
			}

			return '';
		}

		return (string) $file;
	}

	private static function hub_file( string $supplier, string $sku, string $url ): string {
		self::files();

		$file = wp_tempnam( self::filename( $sku, $url ) );

		if ( ! is_string( $file ) || '' === $file ) {
			return '';
		}

		$path = '/v1/connections/' . rawurlencode( $supplier ) . '/image?' . http_build_query(
			array(
				'sku' => $sku,
				'url' => $url,
			)
		);

		$result = Hub_Client::download_many( array( $file => array( $path, $file ) ), self::TIMEOUT, self::MAX_BYTES );
		$ok     = $result[ $file ] ?? null;

		if ( true !== $ok || ! self::is_image( $file ) ) {
			wp_delete_file( $file );

			return '';
		}

		return $file;
	}

	private static function filename( string $sku, string $url ): string {
		$ext  = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$ext  = in_array( $ext, self::TYPES, true ) ? $ext : 'jpg';
		$name = '' !== $sku ? $sku . '-' . substr( md5( $url ), 0, 8 ) : substr( md5( $url ), 0, 12 );

		return sanitize_file_name( $name . '.' . $ext );
	}

	/**
	 * @param list<int> $keep
	 */
	private static function release( \WC_Product $product, array $keep ): void {
		foreach ( self::ids( $product ) as $id ) {
			if ( in_array( $id, $keep, true ) || '' === (string) get_post_meta( $id, self::SOURCE, true ) ) {
				continue;
			}

			if ( self::used_elsewhere( $id, $product->get_id() ) ) {
				continue;
			}

			wp_delete_attachment( $id, true );
		}
	}

	private static function used_elsewhere( int $id, int $product_id ): bool {
		global $wpdb;

		$thumb = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s AND post_id <> %d LIMIT 1",
				(string) $id,
				$product_id
			)
		);

		if ( $thumb > 0 ) {
			return true;
		}

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery' AND post_id <> %d AND meta_value LIKE %s",
				$product_id,
				'%' . $wpdb->esc_like( (string) $id ) . '%'
			)
		);

		foreach ( is_array( $rows ) ? $rows : array() as $value ) {
			$ids = array_map( 'intval', explode( ',', (string) $value ) );

			if ( in_array( $id, $ids, true ) ) {
				return true;
			}
		}

		return false;
	}

	private static function is_image( string $path ): bool {
		if ( '' === $path || ! is_file( $path ) || filesize( $path ) < 32 ) {
			return false;
		}

		$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- local file just downloaded.

		return is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0;
	}

	private static function files(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}
}
