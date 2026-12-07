<?php
/**
 * Supplier photos as normal WooCommerce attachments.
 *
 * The writer only records which URLs a product still needs. The media queue downloads them and
 * sideloads each file with the sizes the shop has registered. Identical sizes are generated once.
 * A photo the shop already attached (no _cbc_source_url) is left alone.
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

	/** @var array<string, string> */
	private static $causes = array();

	/** @var array<string, list<string>> Canonical size name => other names with the same geometry. */
	private static array $size_aliases = array();

	/**
	 * JSON for cbc_products.images, or null when the row should not wait for a photo.
	 *
	 * @param mixed $entries list<{url: string, hub: bool}> from the feed.
	 */
	public static function queue( \WC_Product $product, $entries, bool $keep_gallery = false, bool $keep_featured = false ): ?string {
		if ( self::merchant_owned( $product ) ) {
			return null;
		}

		if ( $keep_featured ) {
			if ( self::gallery_matches( $product, $entries ) ) {
				return null;
			}
		} elseif ( self::matches( $product, $entries ) ) {
			return null;
		}

		$wanted = self::entries( $entries );

		// An empty list means this source did not deliver photos. It is not a confirmed removal.
		if ( array() === $wanted ) {
			return null;
		}

		$list = array();

		foreach ( $wanted as $entry ) {
			$list[] = array(
				'url'   => $entry['url'],
				'hub'   => $entry['hub'],
				'tries' => 0,
			);
		}

		$payload = array(
			'stage'   => $keep_featured ? 'gallery' : 'featured',
			'queued'  => time(),
			'ids'     => array(),
			'entries' => $list,
		);

		if ( $keep_gallery ) {
			$payload['keep_gallery'] = true;
		}

		if ( $keep_featured ) {
			$payload['keep_featured'] = true;
		}

		return (string) wp_json_encode( $payload );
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
	 * Gallery-only work compares gallery attachments and leaves the featured image out.
	 *
	 * @param mixed $entries
	 */
	public static function gallery_matches( \WC_Product $product, $entries ): bool {
		$have = array();

		foreach ( $product->get_gallery_image_ids() as $id ) {
			$have[] = (string) get_post_meta( (int) $id, self::SOURCE, true );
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

	public static function locate( string $url ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::SOURCE, $url ) );
	}

	/**
	 * Parallel download. Keys in the result are the job ids that landed an image file.
	 *
	 * @param list<array{id: string, url: string, hub: bool, supplier: string, sku: string}> $jobs
	 * @return array<string, string>
	 */
	public static function fetch( array $jobs ): array {
		self::files();

		$hub    = array();
		$public = array();

		foreach ( $jobs as $job ) {
			$file = wp_tempnam( self::filename( $job['sku'], $job['url'] ) );

			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}

			if ( $job['hub'] ) {
				$hub[ $job['id'] ] = array(
					'/v1/connections/' . rawurlencode( $job['supplier'] ) . '/image?' . http_build_query(
						array(
							'sku' => $job['sku'],
							'url' => $job['url'],
						)
					),
					$file,
				);
			} else {
				$public[ $job['id'] ] = array( $job['url'], $file );
			}
		}

		$files = array();
		$began = microtime( true );

		if ( array() !== $hub ) {
			$result = Hub_Client::download_many( $hub, self::TIMEOUT, self::MAX_BYTES );

			foreach ( $hub as $id => $pair ) {
				$file  = $pair[1];
				$error = $result[ $id ] ?? null;

				if ( true === $error && self::is_image( $file ) ) {
					$files[ $id ] = $file;
				} else {
					self::$causes[ $id ] = $error instanceof \WP_Error && self::waiting( $error )
						? 'wait'
						: ( is_file( $file ) && filesize( $file ) > 32 ? 'format' : 'missed' );
					wp_delete_file( $file );
				}
			}
		}

		foreach ( self::fetch_public( $public ) as $id => $file ) {
			$files[ $id ] = $file;
		}

		if ( array() !== $hub || array() !== $public ) {
			Media_Queue::span( 'ms_download', microtime( true ) - $began );
		}

		return $files;
	}

	/**
	 * Sideload one downloaded file. Size filters last only for this call.
	 */
	public static function attach( \WC_Product $product, string $sku, string $url, string $file ): int {
		if ( '' === $file || ! self::is_image( $file ) ) {
			if ( '' !== $file ) {
				wp_delete_file( $file );
			}

			return 0;
		}

		$source = is_file( $file ) ? (int) filesize( $file ) : 0;
		self::files();
		self::compact( $file );
		self::$size_aliases = array();
		add_filter( 'intermediate_image_sizes_advanced', array( self::class, 'unique_sizes' ) );
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'alias_sizes' ) );
		$began = microtime( true );

		try {
			$id = media_handle_sideload(
				array(
					'name'     => self::filename( $sku, $url ),
					'tmp_name' => $file,
				),
				$product->get_id()
			);
		} finally {
			remove_filter( 'intermediate_image_sizes_advanced', array( self::class, 'unique_sizes' ) );
			remove_filter( 'wp_generate_attachment_metadata', array( self::class, 'alias_sizes' ) );
			self::$size_aliases = array();
		}

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $file );

			return 0;
		}

		update_post_meta( (int) $id, self::SOURCE, $url );
		Media_Queue::span( 'ms_attach', microtime( true ) - $began );
		self::account( (int) $id, $source );

		return (int) $id;
	}

	/**
	 * One registered size per width, height and crop. The others are filled in after generation.
	 *
	 * @param mixed $sizes
	 * @return mixed
	 */
	public static function unique_sizes( $sizes ) {
		if ( ! is_array( $sizes ) ) {
			return $sizes;
		}

		$keep    = array();
		$seen    = array();
		$aliases = array();

		foreach ( $sizes as $name => $data ) {
			if ( ! is_array( $data ) ) {
				$keep[ $name ] = $data;
				continue;
			}

			$crop = $data['crop'] ?? false;
			$key  = (int) ( $data['width'] ?? 0 ) . 'x' . (int) ( $data['height'] ?? 0 ) . ':' . ( is_array( $crop ) ? implode( ',', array_map( 'strval', $crop ) ) : ( $crop ? '1' : '0' ) );

			if ( isset( $seen[ $key ] ) ) {
				$aliases[ $seen[ $key ] ][] = (string) $name;
				continue;
			}

			$seen[ $key ]  = (string) $name;
			$keep[ $name ] = $data;
		}

		self::$size_aliases = $aliases;

		return $keep;
	}

	/**
	 * @param mixed $meta
	 * @return mixed
	 */
	public static function alias_sizes( $meta ) {
		if ( ! is_array( $meta ) || ! is_array( $meta['sizes'] ?? null ) ) {
			return $meta;
		}

		foreach ( self::$size_aliases as $canonical => $names ) {
			if ( empty( $meta['sizes'][ $canonical ] ) || ! is_array( $meta['sizes'][ $canonical ] ) ) {
				continue;
			}

			foreach ( $names as $name ) {
				$meta['sizes'][ $name ] = $meta['sizes'][ $canonical ];
			}
		}

		return $meta;
	}

	/**
	 * Gallery is complete: drop CBC attachments that left the feed and the old URL meta.
	 *
	 * @param list<int> $gallery_ids
	 */
	public static function seal( \WC_Product $product, array $gallery_ids ): void {
		$gallery_ids = array_values( array_filter( array_map( 'intval', $gallery_ids ) ) );
		$keep        = array_values( array_filter( array_merge( array( (int) $product->get_image_id() ), $gallery_ids ) ) );

		self::release( $product, $keep );
		$product->set_gallery_image_ids( $gallery_ids );
		$product->delete_meta_data( self::META_IMAGE );
		$product->delete_meta_data( self::META_GALLERY );
	}

	/**
	 * The feed no longer has a photo this plugin should show.
	 */
	public static function release_all( \WC_Product $product ): void {
		self::release( $product, array() );
		$product->set_image_id( 0 );
		$product->set_gallery_image_ids( array() );
		$product->delete_meta_data( self::META_IMAGE );
		$product->delete_meta_data( self::META_GALLERY );
	}

	/**
	 * @param array<string, array{0: string, 1: string}> $jobs id => [url, file]
	 * @return array<string, string>
	 */
	private static function fetch_public( array $jobs ): array {
		if ( array() === $jobs || ! class_exists( \WpOrg\Requests\Requests::class ) ) {
			foreach ( $jobs as $pair ) {
				wp_delete_file( $pair[1] );
			}

			return array();
		}

		$requests = array();

		foreach ( $jobs as $id => $pair ) {
			$requests[ $id ] = array(
				'url'     => $pair[0],
				'headers' => array( 'Accept' => 'image/*' ),
				'options' => array( 'filename' => $pair[1] ),
			);
		}

		try {
			$responses = \WpOrg\Requests\Requests::request_multiple(
				$requests,
				array(
					'timeout'         => self::TIMEOUT,
					'connect_timeout' => min( 10, self::TIMEOUT ),
					'max_bytes'       => self::MAX_BYTES,
					'redirects'       => 5,
					'useragent'       => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url( '/' ),
				)
			);
		} catch ( \Throwable $e ) {
			$responses = array();

			foreach ( $jobs as $id => $pair ) {
				self::$causes[ $id ] = 'plugin';
				wp_delete_file( $pair[1] );
			}

			return array();
		}

		$files = array();

		foreach ( $jobs as $id => $pair ) {
			$file     = $pair[1];
			$response = $responses[ $id ] ?? null;

			if ( $response instanceof \WpOrg\Requests\Response && 200 === (int) $response->status_code && self::is_image( $file ) ) {
				$files[ $id ] = $file;
				continue;
			}

			self::$causes[ $id ] = self::classify( $response );
			wp_delete_file( $file );
		}

		return $files;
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

	/**
	 * Why the last download of this job did not become a file.
	 * missed: the supplier did not return the file. format: the bytes are not a supported image. plugin: the download itself broke.
	 */
	public static function cause( string $id ): string {
		$cause = self::$causes[ $id ] ?? '';

		return in_array( $cause, array( 'missed', 'format', 'plugin', 'wait' ), true ) ? $cause : '';
	}

	/**
	 * A later attempt can still fetch this photo. A missing file and a rejected format are not in this set.
	 */
	private static function waiting( \WP_Error $error ): bool {
		if ( in_array( $error->get_error_code(), array( 'fetch_required', 'rate_limit', 'network', 'stalled', 'active', 'hub_offline' ), true ) ) {
			return true;
		}

		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		return in_array( $status, array( 403, 408, 409, 425, 429, 500, 502, 503, 504 ), true );
	}

	/**
	 * @param mixed $response
	 */
	private static function classify( $response ): string {
		$status = $response instanceof \WpOrg\Requests\Response ? (int) $response->status_code : 0;

		if ( in_array( $status, array( 406, 415 ), true ) || ( $status >= 200 && $status < 300 ) ) {
			return 'format';
		}

		return 'missed';
	}

	/**
	 * Re-encodes a JPEG at high quality only when the result is smaller and the pixel size is unchanged.
	 * The downloaded file is left as it is when the editor cannot beat it.
	 */
	private static function compact( string $file ): void {
		if ( ! is_file( $file ) ) {
			return;
		}

		$before = (int) filesize( $file );

		if ( $before < 8192 ) {
			return;
		}

		$head = (string) file_get_contents( $file, false, null, 0, 3 );

		if ( ! str_starts_with( $head, "\xFF\xD8\xFF" ) ) {
			return;
		}

		$editor = wp_get_image_editor( $file );

		if ( is_wp_error( $editor ) ) {
			return;
		}

		$size = $editor->get_size();
		$editor->set_quality( 90 );
		$saved = $editor->save( $file . '.cbc.jpg', 'image/jpeg' );

		if ( is_wp_error( $saved ) || ! is_array( $saved ) || ! is_file( (string) ( $saved['path'] ?? '' ) ) ) {
			return;
		}

		$after  = (int) filesize( (string) $saved['path'] );
		$width  = (int) ( $saved['width'] ?? 0 );
		$height = (int) ( $saved['height'] ?? 0 );
		$same   = $width > 0 && $width === (int) ( $size['width'] ?? 0 ) && $height === (int) ( $size['height'] ?? 0 );

		if ( $same && $after > 0 && $after < (int) ( $before * 0.9 ) ) {
			rename( (string) $saved['path'], $file );
			return;
		}

		wp_delete_file( (string) $saved['path'] );
	}

	private static function is_image( string $path ): bool {
		if ( '' === $path || ! is_file( $path ) || filesize( $path ) < 32 ) {
			return false;
		}

		$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- local file just downloaded.

		return is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0;
	}

	private static function account( int $id, int $source ): void {
		$path = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$original = is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0;
		$sizes    = 0;

		if ( is_array( $meta ) && isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) && is_string( $path ) ) {
			$dir  = dirname( $path );
			$seen = array();

			foreach ( $meta['sizes'] as $size ) {
				if ( ! is_array( $size ) || ! isset( $size['file'] ) ) {
					continue;
				}

				$name = (string) $size['file'];

				if ( isset( $seen[ $name ] ) || ! is_file( $dir . '/' . $name ) ) {
					continue;
				}

				$seen[ $name ] = true;
				$sizes        += (int) filesize( $dir . '/' . $name );
			}
		}

		Media_Queue::bytes( $source, $original, $sizes );
	}

	private static function files(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}
}
