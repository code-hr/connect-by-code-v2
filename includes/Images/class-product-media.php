<?php
/**
 * Supplier photos as normal WooCommerce attachments: the supplier's original file, nothing else.
 *
 * The writer only records which URLs a product still needs (only those the shop mapped). The media queue
 * downloads them and attach() stores each original as it came: no extra sizes, no -scaled, rotated or
 * converted copy, the file's own bytes and dimensions. The guards in boot() keep it so when WordPress,
 * WooCommerce or another plugin later regenerates metadata, only for this plugin's attachments; ordinary
 * uploads are untouched. The attachments are plain WordPress media and stay when the plugin is off.
 *
 * One photo is one attachment in the shop: the newest attachment with its URL (_cbc_source_url, also
 * several URLs per attachment) is reused, and a downloaded file whose SHA-256 another attachment already
 * has becomes that attachment. A photo the shop attached itself (no _cbc_source_url) is left alone.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Images;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

class Product_Media {

	/** Source URL on attachments this plugin created; one row per URL that showed this file. */
	public const SOURCE = '_cbc_source_url';

	/** SHA-256 of the original file. */
	public const SHA = '_cbc_sha256';

	public const INDEX_HOOK = 'cbc_media_index';

	/** Option: kind => last meta id while the index of older photos is being built; absent when complete. */
	private const INDEX = 'cbc_media_index';

	private const INDEX_BATCH = 2000;

	private const INDEX_SECONDS = 10;

	/** Kinds of the lookup index (Schema::media()). */
	private const KEYS = array(
		1 => self::SOURCE,
		2 => self::SHA,
	);

	/** The host's validators of the last answer, for a conditional request. */
	private const ETAG = '_cbc_etag';

	private const MODIFIED = '_cbc_modified';

	/** When the photo was last confirmed at its host (unix time). */
	private const CHECKED = '_cbc_checked';

	/** Legacy URL meta, removed once a product has real attachments. */
	public const META_IMAGE = '_cbc_image_url';

	public const META_GALLERY = '_cbc_gallery_urls';

	private const TIMEOUT = 20;

	/** Bytes of one photo, as the local hub serves protected ones (Images::MAX_BYTES). */
	private const MAX_BYTES = Images::MAX_BYTES;

	/** Pixels of one photo (e.g. 8660 × 5770): decoding a larger one would exhaust a host's memory. */
	public const MAX_PIXELS = 50000000;

	/** A known photo is asked again with its validators at most this often, and only when its product is written. */
	public const REVALIDATE = 30 * DAY_IN_SECONDS;

	/** Temporary downloads start with this name; leftovers older than an hour go. */
	private const TEMP = 'cbc-img-';

	private const EXTENSIONS = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);

	/** @var array<int, bool> Attachment id => created by this plugin. */
	private static array $ours = array();

	/** @var array<string, bool> Files of this plugin's attachments under metadata regeneration. */
	private static array $guarded = array();

	private static bool $marked = false;

	public static function boot(): void {
		add_filter( 'intermediate_image_sizes_advanced', array( self::class, 'no_sizes' ), PHP_INT_MAX, 3 );
		add_filter( 'big_image_size_threshold', array( self::class, 'no_scaling' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_image_maybe_exif_rotate', array( self::class, 'no_rotation' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_image_src', array( self::class, 'mark' ), 9, 2 );
		add_filter( 'woocommerce_resize_images', array( self::class, 'resize' ), PHP_INT_MAX );
		add_filter( 'wp_get_attachment_image_src', array( self::class, 'unmark' ), 11 );
		add_action( 'added_post_meta', array( self::class, 'index' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'index' ), 10, 4 );
		add_action( 'deleted_post', array( self::class, 'unindex' ) );
		add_action( self::INDEX_HOOK, array( self::class, 'reindex' ) );
		add_action( 'action_scheduler_init', array( self::class, 'index_soon' ) );
	}

	/**
	 * Keeps the lookup index of source URLs and SHA-256 (Schema::media()): WordPress has no index on meta
	 * values, so a lookup in postmeta read every photo of the shop for each new photo. The index may hold
	 * more than the meta (a moved URL); find() always checks the meta itself.
	 *
	 * @param mixed $value
	 */
	public static function index( $meta_id, $object_id, $key, $value ): void {
		$kind = array_search( $key, self::KEYS, true );

		if ( false === $kind || ! is_string( $value ) || '' === $value ) {
			return;
		}

		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Schema::media() . ' (kind, hash, attachment_id) VALUES (%d, %s, %d)', $kind, md5( $value ), (int) $object_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	public static function unindex( $post_id ): void {
		global $wpdb;

		$wpdb->delete( Schema::media(), array( 'attachment_id' => (int) $post_id ) );
	}

	/**
	 * Upgrade (Schema 23): the index of the photos stored before it is built in the background, in batches
	 * by meta id; until it is complete find() reads postmeta as before.
	 */
	public static function rebuild(): void {
		update_option( self::INDEX, array_fill_keys( array_keys( self::KEYS ), 0 ), false );
	}

	public static function index_soon(): void {
		if ( ! is_array( get_option( self::INDEX, false ) ) || ! function_exists( 'as_enqueue_async_action' ) || as_has_scheduled_action( self::INDEX_HOOK, array(), Import::GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::INDEX_HOOK, array(), Import::GROUP, false, 15 );
	}

	/**
	 * One run of the index build: batches of meta rows after the last meta id of each key, at most
	 * INDEX_SECONDS. A batch is one INSERT IGNORE, so a killed run or two runs at once repeat at most one
	 * batch and never make a wrong row.
	 */
	public static function reindex(): void {
		global $wpdb;

		$state = get_option( self::INDEX, false );

		if ( ! is_array( $state ) ) {
			return;
		}

		$deadline = microtime( true ) + self::INDEX_SECONDS;

		foreach ( self::KEYS as $kind => $key ) {
			while ( isset( $state[ $kind ] ) ) {
				$last = (int) $state[ $kind ];
				$top  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(meta_id) FROM (SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id LIMIT %d) b", $key, $last, self::INDEX_BATCH ) );

				if ( $top <= $last ) {
					unset( $state[ $kind ] );
					break;
				}

				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Schema::media() . " (kind, hash, attachment_id) SELECT %d, MD5(meta_value), post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d AND meta_id <= %d AND meta_value <> ''", $kind, $key, $last, $top ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$state[ $kind ] = $top;
				update_option( self::INDEX, $state, false );

				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
			}
		}

		if ( array() === $state ) {
			delete_option( self::INDEX );
			return;
		}

		update_option( self::INDEX, $state, false );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::INDEX_HOOK, array(), Import::GROUP, false, 15 );
		}
	}

	/**
	 * No intermediate sizes for this plugin's attachments (regeneration by WooCommerce or a plugin).
	 *
	 * @param mixed $sizes
	 * @param mixed $metadata
	 * @param mixed $attachment_id
	 * @return mixed
	 */
	public static function no_sizes( $sizes, $metadata = null, $attachment_id = 0 ) {
		return self::ours( (int) $attachment_id ) ? array() : $sizes;
	}

	/**
	 * No -scaled copy of this plugin's attachments; their file is remembered so it is not rotated either.
	 *
	 * @param mixed $threshold
	 * @param mixed $imagesize
	 * @param mixed $file
	 * @param mixed $attachment_id
	 * @return mixed
	 */
	public static function no_scaling( $threshold, $imagesize = null, $file = '', $attachment_id = 0 ) {
		if ( ! self::ours( (int) $attachment_id ) ) {
			return $threshold;
		}

		self::$guarded[ (string) $file ] = true;

		return false;
	}

	/**
	 * No -rotated copy of this plugin's attachments (EXIF orientation stays in the original).
	 *
	 * @param mixed $orientation
	 * @param mixed $file
	 * @return mixed
	 */
	public static function no_rotation( $orientation, $file = '' ) {
		return isset( self::$guarded[ (string) $file ] ) ? 1 : $orientation;
	}

	/**
	 * Before WooCommerce's on-the-fly resize: notes whether the image is this plugin's original.
	 *
	 * @param mixed $image
	 * @param mixed $attachment_id
	 * @return mixed
	 */
	public static function mark( $image, $attachment_id = 0 ) {
		self::$marked = self::ours( (int) $attachment_id );

		return $image;
	}

	/**
	 * WooCommerce makes a missing shop size of an image when it is shown; never for this plugin's originals.
	 *
	 * @param mixed $resize
	 * @return mixed
	 */
	public static function resize( $resize ) {
		return self::$marked ? false : $resize;
	}

	/**
	 * @param mixed $image
	 * @return mixed
	 */
	public static function unmark( $image ) {
		self::$marked = false;

		return $image;
	}

	private static function ours( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}

		if ( ! isset( self::$ours[ $id ] ) ) {
			self::$ours[ $id ] = '' !== (string) get_post_meta( $id, self::SOURCE, true );
		}

		return self::$ours[ $id ];
	}

	/**
	 * JSON for cbc_products.images, or null when the row should not wait for a photo.
	 *
	 * @param mixed $entries list<{url: string, hub: bool}> from the feed: only mapped photos.
	 */
	public static function queue( \WC_Product $product, $entries ): ?string {
		if ( self::merchant_owned( $product ) || ( self::matches( $product, $entries ) && ! self::due( $product ) ) ) {
			return null;
		}

		// Only "Galerija" mapped (or "Slike" empty): no main photo comes from the feed, so one this plugin set
		// before is retired, and the queue starts with the gallery.
		$gallery_only = is_array( $entries ) && ! empty( $entries[0]['gallery'] );

		if ( $gallery_only && (int) $product->get_image_id() > 0 && '' !== (string) get_post_meta( (int) $product->get_image_id(), self::SOURCE, true ) ) {
			$old = (int) $product->get_image_id();
			$product->set_image_id( 0 );
			self::retire( $product, $old );
		}

		$list = array();

		foreach ( self::entries( $entries ) as $entry ) {
			$list[] = array(
				'url'   => $entry['url'],
				'hub'   => $entry['hub'],
				'tries' => 0,
			);
		}

		// An empty list is the source's confirmed "no photo" (Feed: an unknown one never gets here): only such
		// a request takes the photos away (Media_Queue::open()).
		return (string) wp_json_encode(
			array(
				'stage'   => array() === $list || $gallery_only ? 'gallery' : 'featured',
				'queued'  => time(),
				'ids'     => array(),
				'entries' => $list,
			) + ( array() === $list ? array( 'confirmed' => true ) : array() )
		);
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
		$have = self::ids( $product );
		$want = self::entries( $entries );

		if ( count( $have ) !== count( $want ) ) {
			return false;
		}

		foreach ( $want as $index => $entry ) {
			if ( ! in_array( $entry['url'], (array) get_post_meta( $have[ $index ], self::SOURCE, false ), true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A photo of the product has not been confirmed at its host for REVALIDATE: its next write asks again.
	 */
	private static function due( \WC_Product $product ): bool {
		foreach ( self::ids( $product ) as $id ) {
			if ( ! self::fresh( $id ) ) {
				return true;
			}
		}

		return false;
	}

	public static function fresh( int $id ): bool {
		$checked = (int) get_post_meta( $id, self::CHECKED, true );
		$checked = $checked > 0 ? $checked : (int) get_post_time( 'U', true, $id );

		return $checked > time() - self::REVALIDATE;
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

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::SOURCE ) );

		foreach ( array_map( 'intval', is_array( $ids ) ? $ids : array() ) as $id ) {
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
		}

		foreach ( array( self::META_IMAGE, self::META_GALLERY, self::SOURCE, self::SHA, self::ETAG, self::MODIFIED, self::CHECKED ) as $key ) {
			delete_post_meta_by_key( $key );
		}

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

	/**
	 * The attachment that shows this URL now: the newest one it was linked to.
	 */
	public static function locate( string $url ): int {
		return self::find( self::SOURCE, $url );
	}

	private static function find( string $key, string $value ): int {
		global $wpdb;

		if ( is_array( get_option( self::INDEX, false ) ) ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment'
					WHERE m.meta_key = %s AND m.meta_value = %s ORDER BY m.meta_id DESC LIMIT 1",
					$key,
					$value
				)
			);
		}

		// Candidates from the index first, then their own meta: one query would let MySQL read postmeta by key.
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT k.attachment_id FROM ' . Schema::media() . " k JOIN {$wpdb->posts} p ON p.ID = k.attachment_id AND p.post_type = 'attachment' WHERE k.kind = %d AND k.hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
					(int) array_search( $key, self::KEYS, true ),
					md5( $value )
				)
			)
		);

		if ( array() === $ids ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key = %s AND meta_value = %s ORDER BY meta_id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...array_merge( $ids, array( $key, $value ) )
			)
		);
	}

	/**
	 * Downloads one by one, each through the photo host's call gate (Calls) and the safe HTTP path (Net:
	 * public address pinned for the connection, no redirects, size limit). A known photo is asked with its
	 * validators. Per job: file (a new or changed original), same (the host confirmed the known one), gone
	 * (404/410), held (the host asked for a pause: wait seconds) or failed.
	 *
	 * @param list<array{id: string, url: string, hub: bool, supplier: string, sku: string, have: int}> $jobs
	 * @return array<string, array{result: string, file?: string, etag?: string, modified?: string, wait?: int}>
	 */
	public static function fetch( array $jobs ): array {
		self::tools();
		self::sweep();

		$out = array();

		foreach ( $jobs as $job ) {
			$call = Calls::media( $job['supplier'], $job['url'] );
			$wait = Calls::wait( $call );

			if ( $wait > 0 ) {
				$out[ $job['id'] ] = array(
					'result' => 'held',
					'wait'   => $wait,
				);
				continue;
			}

			$file = wp_tempnam( self::TEMP . sanitize_file_name( $job['sku'] ) );

			if ( ! is_string( $file ) || '' === $file ) {
				$out[ $job['id'] ] = array( 'result' => 'failed' );
				continue;
			}

			$got = $job['hub'] ? self::fetch_hub( $job, $file ) : self::fetch_public( $job, $call, $file );

			if ( 'file' !== $got['result'] ) {
				wp_delete_file( $file );
			}

			$out[ $job['id'] ] = $got;
		}

		return $out;
	}

	/**
	 * One photo, following at most Net::MAX_REDIRECTS redirects. Each hop is its own request through its host's call
	 * gate and the safe HTTP path; the next address must pass Net::redirect() (https, port 443, no login,
	 * only public IPv4/IPv6, pinned). Only Accept and the photo's validators are sent, never credentials or
	 * cookies. The size and image checks apply to what finally arrives; the time limit covers all hops. A
	 * redirect to an address that already shows a fresh photo takes that attachment without downloading it.
	 *
	 * @param array{url: string, sku: string, have: int, supplier: string} $job
	 * @param array<string, mixed>                                          $call
	 * @return array{result: string, file?: string, etag?: string, modified?: string, wait?: int, id?: int, final?: string}
	 */
	private static function fetch_public( array $job, array $call, string $file ): array {
		$headers = array( 'Accept: image/jpeg, image/png, image/gif, image/webp' );

		if ( $job['have'] > 0 ) {
			$etag     = (string) get_post_meta( $job['have'], self::ETAG, true );
			$modified = (string) get_post_meta( $job['have'], self::MODIFIED, true );

			if ( '' !== $etag ) {
				$headers[] = 'If-None-Match: ' . $etag;
			}

			if ( '' !== $modified ) {
				$headers[] = 'If-Modified-Since: ' . $modified;
			}
		}

		$url   = $job['url'];
		$seen  = array( $url => true );
		$until = microtime( true ) + self::TIMEOUT;

		for ( $hop = 0; ; ++$hop ) {
			$got = self::fetch_hop( $job, $call, $url, $file, $headers, max( 1, (int) ceil( $until - microtime( true ) ) ) );

			if ( 'redirect' !== $got['result'] ) {
				return 'file' === $got['result'] && $url !== $job['url'] ? $got + array( 'final' => $url ) : $got;
			}

			$next = Net::redirect( $url, (string) $got['location'] );

			// Refused, a loop, too many hops or no time left: this photo fails, the host is not held.
			if ( '' === $next || isset( $seen[ $next ] ) || $hop >= Net::MAX_REDIRECTS || microtime( true ) >= $until ) {
				return array( 'result' => 'failed' );
			}

			$known = self::locate( $next );

			if ( $known > 0 && self::fresh( $known ) ) {
				return array(
					'result' => 'alias',
					'id'     => $known,
				);
			}

			$seen[ $next ] = true;
			$url           = $next;
			$call          = Calls::media( $job['supplier'], $url );
			$wait          = Calls::wait( $call );

			if ( $wait > 0 ) {
				return array(
					'result' => 'held',
					'wait'   => $wait,
				);
			}
		}
	}

	/**
	 * One request of a photo's chain.
	 *
	 * @param array{have: int}     $job
	 * @param array<string, mixed> $call
	 * @param list<string>         $headers
	 * @return array{result: string, file?: string, etag?: string, modified?: string, wait?: int, location?: string}
	 */
	private static function fetch_hop( array $job, array $call, string $url, string $file, array $headers, int $timeout ): array {
		$big = false;

		try {
			return Calls::run(
				$call,
				static function () use ( $job, $url, $file, $headers, $timeout, &$big ): array {
					$answer = Net::download(
						$url,
						$file,
						array(
							CURLOPT_HTTPHEADER       => $headers,
							Net::progress()          => static function ( $curl, $total, $now ) use ( &$big ): int {
								$big = $big || $total > self::MAX_BYTES || $now > self::MAX_BYTES;

								return $big ? 1 : 0;
							},
						),
						$timeout
					);
					$status = (int) $answer['status'];

					// A photo that is too large, missing or refused is that photo's problem, not the host's.
					if ( $big ) {
						return array( 'result' => 'failed' );
					}

					if ( 0 === $status || 429 === $status || $status >= 500 ) {
						throw new Supplier_Error( 'unavailable', 'Poslužitelj fotografija nije odgovorio.', true );
					}

					if ( 304 === $status && $job['have'] > 0 ) {
						return array( 'result' => 'same' ) + self::validators( $answer );
					}

					if ( in_array( $status, Net::REDIRECTS, true ) ) {
						return array(
							'result'   => 'redirect',
							'location' => (string) ( $answer['location'] ?? '' ),
						);
					}

					if ( 200 === $status && self::is_image( $file ) ) {
						return array(
							'result' => 'file',
							'file'   => $file,
						) + self::validators( $answer );
					}

					return array( 'result' => in_array( $status, array( 404, 410 ), true ) ? 'gone' : 'failed' );
				}
			);
		} catch ( Retry_Later $later ) {
			return array(
				'result' => 'held',
				'wait'   => max( 1, $later->seconds ),
			);
		} catch ( Supplier_Error $error ) {
			return array( 'result' => 'failed' );
		}
	}

	/**
	 * A photo the host serves only with the shop's credentials (MSAN), through the local hub, which checks
	 * the address against the catalog and calls the supplier through its own call gate.
	 *
	 * @param array{url: string, sku: string, supplier: string} $job
	 * @return array{result: string, file?: string}
	 */
	private static function fetch_hub( array $job, string $file ): array {
		$path   = '/v1/connections/' . rawurlencode( $job['supplier'] ) . '/image?' . http_build_query(
			array(
				'sku' => $job['sku'],
				'url' => $job['url'],
			)
		);
		$result = Hub_Client::download_many( array( 'one' => array( $path, $file ) ), self::TIMEOUT, self::MAX_BYTES )['one'] ?? null;

		if ( true === $result && self::is_image( $file ) ) {
			return array(
				'result' => 'file',
				'file'   => $file,
			);
		}

		$status = is_wp_error( $result ) ? (int) ( $result->get_error_data()['status'] ?? 0 ) : 0;
		$code   = is_wp_error( $result ) ? (string) $result->get_error_code() : '';

		// Only the supplier's own 404 is "gone" (asked again after GONE). Connect's answer that the address is
		// no longer in the current catalog is "stale" (the request goes); anything else (not connected, the
		// regulator, a transfer error) is a passing failure on the usual retry schedule.
		if ( 'photo_stale' === $code ) {
			return array( 'result' => 'stale' );
		}

		return array( 'result' => 404 === $status && 'no_image' === $code ? 'gone' : 'failed' );
	}

	/**
	 * @param array<string, mixed> $answer
	 * @return array{etag: string, modified: string}
	 */
	private static function validators( array $answer ): array {
		return array(
			'etag'     => substr( (string) ( $answer['etag'] ?? '' ), 0, 200 ),
			'modified' => substr( (string) ( $answer['modified'] ?? '' ), 0, 64 ),
		);
	}

	/**
	 * The attachment of a downloaded original: the known one when the file is the same, another attachment
	 * with the same SHA-256, or a new one. The URL then points to it; an attachment other products show is
	 * never overwritten, so a changed photo is a new attachment and the old one stays where it is used.
	 *
	 * @param array{file: string, etag?: string, modified?: string} $got
	 */
	public static function place( \WC_Product $product, string $sku, string $url, int $have, array $got ): int {
		$file = $got['file'];
		$sha  = (string) hash_file( 'sha256', $file );
		$id   = $have > 0 && $sha === (string) get_post_meta( $have, self::SHA, true ) ? $have : self::find( self::SHA, $sha );

		if ( $id > 0 ) {
			wp_delete_file( $file );
			self::claim( $id, $url );
			self::confirm( $id, $got );

			return $id;
		}

		return self::attach( $product, $sku, $url, $file, $sha, $got );
	}

	/**
	 * The host confirmed the known photo (304, or the same bytes).
	 *
	 * @param array{etag?: string, modified?: string} $got
	 */
	public static function confirm( int $id, array $got ): void {
		update_post_meta( $id, self::CHECKED, time() );

		foreach ( array( self::ETAG => 'etag', self::MODIFIED => 'modified' ) as $key => $field ) {
			if ( '' !== (string) ( $got[ $field ] ?? '' ) ) {
				update_post_meta( $id, $key, (string) $got[ $field ] );
			}
		}
	}

	public static function claim( int $id, string $url ): void {
		global $wpdb;

		// The URL moves to the attachment it shows now (newest row wins in locate()).
		$wpdb->delete(
			$wpdb->postmeta,
			array(
				'post_id'    => $id,
				'meta_key'   => self::SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
				'meta_value' => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
			)
		);
		add_post_meta( $id, self::SOURCE, $url );
	}

	/**
	 * Stores the original as a native attachment: the file moves into uploads unchanged, the attachment
	 * and its metadata (width, height, file, filesize, no sizes) are written in one insert. Nothing runs
	 * the image editor, so no size, -scaled, rotated or converted copy exists.
	 *
	 * @param array{etag?: string, modified?: string} $got
	 */
	private static function attach( \WC_Product $product, string $sku, string $url, string $file, string $sha, array $got ): int {
		self::tools();

		$type    = Images::type( $file );
		$size    = wp_getimagesize( $file );
		$uploads = wp_upload_dir();

		if ( '' === $type || ! is_array( $size ) || ! empty( $uploads['error'] ) ) {
			wp_delete_file( $file );

			return 0;
		}

		// WordPress compares a new name with every file of the folder, read and matched again for each upload;
		// with tens of thousands of originals in one month that grows with every photo. Only names that start
		// like ours can collide with it, so only those are handed over; its rules stay the same.
		$similar = static function ( $files, $dir, $filename ) use ( $uploads ) {
			if ( null !== $files || $dir !== $uploads['path'] ) {
				return $files;
			}

			$base  = (string) preg_replace( '/([*?\[\]\\\\])/', '\\\\$1', pathinfo( (string) $filename, PATHINFO_FILENAME ) );
			$found = glob( trailingslashit( $dir ) . $base . '*', GLOB_NOSORT );

			return is_array( $found ) ? array_map( 'basename', $found ) : null;
		};

		add_filter( 'pre_wp_unique_filename_file_list', $similar, 10, 3 );

		try {
			$name = wp_unique_filename( $uploads['path'], self::filename( $sku, $url, self::EXTENSIONS[ $type ] ) );
		} finally {
			remove_filter( 'pre_wp_unique_filename_file_list', $similar, 10 );
		}

		$target = trailingslashit( $uploads['path'] ) . $name;

		// The downloaded original moves as it is (a copy across file systems).
		if ( ! @rename( $file, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			$copied = copy( $file, $target );
			wp_delete_file( $file );

			if ( ! $copied ) {
				return 0;
			}
		}

		$stat = stat( dirname( $target ) );
		chmod( $target, ( is_array( $stat ) ? $stat['mode'] : 0755 ) & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as WordPress sets upload permissions.

		$meta = array(
			'width'      => (int) $size[0],
			'height'     => (int) $size[1],
			'file'       => _wp_relative_upload_path( $target ),
			'filesize'   => (int) filesize( $target ),
			'sizes'      => array(),
			'image_meta' => (array) wp_read_image_metadata( $target ),
		);

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $type,
				'post_title'     => sanitize_text_field( (string) pathinfo( $name, PATHINFO_FILENAME ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'guid'           => trailingslashit( $uploads['url'] ) . $name,
				'meta_input'     => array(
					self::SOURCE              => $url,
					self::SHA                 => $sha,
					self::CHECKED             => time(),
					self::ETAG                => (string) ( $got['etag'] ?? '' ),
					self::MODIFIED            => (string) ( $got['modified'] ?? '' ),
					'_wp_attachment_metadata' => $meta,
				),
			),
			$target,
			$product->get_id(),
			true
		);

		if ( is_wp_error( $id ) || (int) $id < 1 ) {
			wp_delete_file( $target );

			return 0;
		}

		self::$ours[ (int) $id ] = true;

		return (int) $id;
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

	private static function filename( string $sku, string $url, string $ext ): string {
		$name = '' !== $sku ? $sku . '-' . substr( md5( $url ), 0, 8 ) : substr( md5( $url ), 0, 12 );

		return sanitize_file_name( $name . '.' . $ext );
	}

	/**
	 * The featured photo was replaced (a changed photo is a new attachment): the old one goes when it is
	 * this plugin's and no product shows it any more.
	 */
	public static function retire( \WC_Product $product, int $id ): void {
		if ( $id > 0 && ! in_array( $id, self::ids( $product ), true ) ) {
			self::drop_unused( $id, $product->get_id() );
		}
	}

	/**
	 * @param list<int> $keep
	 */
	private static function release( \WC_Product $product, array $keep ): void {
		foreach ( self::ids( $product ) as $id ) {
			if ( ! in_array( $id, $keep, true ) ) {
				self::drop_unused( $id, $product->get_id() );
			}
		}
	}

	private static function drop_unused( int $id, int $product_id ): void {
		if ( '' !== (string) get_post_meta( $id, self::SOURCE, true ) && ! self::used_elsewhere( $id, $product_id ) ) {
			wp_delete_attachment( $id, true );
		}
	}

	/**
	 * Whether anything but this product may still show the attachment. A photo goes only when nothing can
	 * point to it: another product's photo or gallery, any post's content or excerpt, any other meta
	 * (fields of other plugins, page builders) or term meta (category images), user meta, options (site
	 * icon, logo, widgets), or a parent the shop attached it to. Every doubt keeps the file. WooCommerce
	 * product data that never holds an attachment (attributes, SKU, prices, stock, sizes: NO_MEDIA) is not a
	 * doubt: an attribute value "16" or a stock of 16 kept photo 16 forever (R15).
	 */
	private const NO_MEDIA = array( '_product_attributes', '_sku', '_global_unique_id', '_price', '_regular_price', '_sale_price', '_stock', 'total_sales', '_weight', '_length', '_width', '_height', '_wc_average_rating', '_wc_review_count', '_download_limit', '_download_expiry' );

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

		$parent = (int) wp_get_post_parent_id( $id );

		if ( $parent > 0 && $parent !== $product_id && ! in_array( get_post_type( $parent ), array( 'product', 'product_variation' ), true ) ) {
			return true;
		}

		$file = basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );

		if ( '' === $file ) {
			return true;
		}

		$name   = '%' . $wpdb->esc_like( $file ) . '%';
		$quoted = '%' . $wpdb->esc_like( '"' . $id . '"' ) . '%';
		$tag    = '%' . $wpdb->esc_like( 'wp-image-' . $id ) . '%';

		$checks = array(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table names.
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE ID <> %d AND post_type <> 'revision' AND ( post_content LIKE %s OR post_content LIKE %s OR post_excerpt LIKE %s ) LIMIT 1", $id, $tag, $name, $name ),
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE post_id <> %d AND meta_key NOT IN (" . implode( ', ', array_fill( 0, count( self::NO_MEDIA ), '%s' ) ) . ") AND NOT ( post_id = %d AND ( meta_key IN ('_thumbnail_id', '_product_image_gallery') OR meta_key LIKE %s ) ) AND ( meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s ) LIMIT 1", array_merge( array( $id ), self::NO_MEDIA, array( $product_id, $wpdb->esc_like( '_cbc_' ) . '%', (string) $id, $name, $quoted ) ) ),
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->termmeta} WHERE meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s LIMIT 1", (string) $id, $name, $quoted ),
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->usermeta} WHERE meta_value = %s OR meta_value LIKE %s LIMIT 1", (string) $id, $name ),
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_value LIKE %s OR ( option_name IN ('site_icon', 'site_logo') AND option_value = %s ) OR ( option_name LIKE %s AND option_value LIKE %s ) LIMIT 1", $name, (string) $id, $wpdb->esc_like( 'theme_mods_' ) . '%', '%' . $wpdb->esc_like( ';i:' . $id . ';' ) . '%' ),
			// phpcs:enable
		);

		foreach ( $checks as $sql ) {
			if ( null !== $wpdb->get_var( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
				return true;
			}
		}

		return false;
	}

	/**
	 * WordPress's file and image helpers (wp_tempnam(), wp_read_image_metadata()) live in wp-admin/includes,
	 * which only wp-admin and admin-ajax load. The queue also runs from WP-Cron, the wake route (REST) and
	 * Action Scheduler's own runners, so they are loaded here; nothing else of wp-admin is.
	 */
	public static function tools(): void {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! function_exists( 'wp_read_image_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
	}

	/**
	 * A real JPEG, PNG, GIF or WebP by its bytes, within the size and pixel limits.
	 */
	public static function is_image( string $path ): bool {
		clearstatcache( true, $path );

		if ( '' === $path || ! is_file( $path ) || filesize( $path ) < 32 || filesize( $path ) > self::MAX_BYTES ) {
			return false;
		}

		$type = Images::type( $path );
		$size = '' === $type ? false : wp_getimagesize( $path );

		return is_array( $size ) && (int) $size[0] > 0 && (int) $size[1] > 0 && (int) $size[0] * (int) $size[1] <= self::MAX_PIXELS && $type === ( $size['mime'] ?? '' );
	}

	/**
	 * Temporary downloads a killed process left behind, older than an hour.
	 */
	private static function sweep(): void {
		foreach ( (array) glob( trailingslashit( get_temp_dir() ) . self::TEMP . '*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) && filemtime( $file ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}
}
