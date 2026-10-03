<?php
/**
 * Shop copies of images that only the server can fetch from the supplier.
 *
 * Some suppliers serve images only with the shop's credentials, which live on the server. The importer
 * leaves such images in the product's cbc_products row; a background step then fetches them through the
 * server into uploads/cbc-images/{supplier}/ and puts the shop's own addresses on the product. Other
 * images keep the supplier's address.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

class Image_Copies {

	public const HOOK = 'cbc_images';

	private const DIR = 'cbc-images';

	/** Seconds one background step starts new downloads. */
	private const BUDGET = 20;

	/** Downloads at once, and products per round. */
	private const PARALLEL = 4;

	/** Seconds to wait while the import of the same supplier runs. */
	private const BUSY = 60;

	/** Seconds to wait after the server or the supplier did not deliver. */
	private const RETRY = 300;

	/** Seconds to wait while the license or the supplier connection refuses. */
	private const REFUSED = 900;

	/** Failed rounds after which a product goes on without the images that did not arrive. */
	private const MAX_TRIES = 3;

	/** Seconds an image the supplier does not have stays skipped before the next try. */
	private const GONE_FOR = WEEK_IN_SECONDS;

	private const TIMEOUT = 20;

	private const MAX_BYTES = 10485760;

	private const TYPES = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	private const COPIED = 'copied';
	private const GONE   = 'gone';
	private const LATER  = 'later';
	private const REFUSE = 'refuse';

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'recover' ) );
		add_action( 'action_scheduler_unexpected_shutdown', array( self::class, 'recover' ) );
	}

	/**
	 * A step that died queued no next step, so the copies would stop here; this queues one later.
	 *
	 * @param mixed $action_id
	 */
	public static function recover( $action_id ): void {
		$action = \ActionScheduler::store()->fetch_action( (string) $action_id );

		if ( self::HOOK === $action->get_hook() ) {
			self::schedule( sanitize_key( (string) ( $action->get_args()['supplier'] ?? '' ) ), self::RETRY );
		}
	}

	/**
	 * Feed entries as far as the shop can show them now. Server images count once a copy exists.
	 *
	 * @param mixed $entries list<{url: string, hub: bool}> from the feed.
	 * @return array{urls: list<string>, waiting: bool, entries: list<array{url: string, hub: bool}>}
	 */
	public static function resolve( string $supplier, string $sku, $entries ): array {
		$clean   = array();
		$urls    = array();
		$waiting = false;

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			$url = is_array( $entry ) && is_string( $entry['url'] ?? null ) ? $entry['url'] : '';

			if ( '' === $url ) {
				continue;
			}

			$hub     = ! empty( $entry['hub'] );
			$clean[] = array(
				'url' => $url,
				'hub' => $hub,
			);

			if ( ! $hub ) {
				$urls[] = $url;
				continue;
			}

			$copy = self::copy_of( $supplier, $sku, $url );

			if ( '' !== $copy['url'] && self::is_image( $copy['path'] ) ) {
				$urls[] = $copy['url'];
			} elseif ( ! self::gone( $copy['path'] ) ) {
				$waiting = true;
			}
		}

		return array(
			'urls'    => $urls,
			'waiting' => $waiting,
			'entries' => $clean,
		);
	}

	/**
	 * What the cbc_products row keeps for a product whose server images are still to be copied.
	 *
	 * @param list<array{url: string, hub: bool}> $entries
	 */
	public static function pending( array $entries, int $tries = 0 ): string {
		return (string) wp_json_encode(
			array(
				'entries' => $entries,
				'tries'   => $tries,
			)
		);
	}

	/**
	 * Removes earlier copies the product no longer shows.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 */
	public static function prune( string $supplier, array $before, array $after ): void {
		$folder = self::folder( $supplier );

		if ( null === $folder ) {
			return;
		}

		foreach ( array_diff( $before, $after ) as $url ) {
			if ( str_starts_with( $url, $folder['url'] . '/' ) ) {
				wp_delete_file( $folder['path'] . '/' . basename( $url ) );
			}
		}
	}

	/**
	 * Queues a step when products wait for copies. A step already waiting is replaced.
	 */
	public static function schedule( string $supplier, int $delay = 0 ): void {
		$args = array( 'supplier' => $supplier );

		as_unschedule_all_actions( self::HOOK, $args, Import::GROUP );

		if ( ! Slots::active( $supplier ) || 0 === self::waiting( $supplier ) ) {
			return;
		}

		if ( 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, $args, Import::GROUP );
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, Import::GROUP );
	}

	/**
	 * Stops the copies of a supplier that pauses or leaves. The full import after a resume starts them again.
	 */
	public static function cancel( string $supplier ): void {
		as_unschedule_all_actions( self::HOOK, array( 'supplier' => $supplier ), Import::GROUP );
	}

	/**
	 * Queues a step when products wait for copies and no step is queued, as after a step that died.
	 */
	public static function resume( string $supplier ): void {
		if ( ! as_has_scheduled_action( self::HOOK, array( 'supplier' => $supplier ), Import::GROUP ) ) {
			self::schedule( $supplier );
		}
	}

	/**
	 * Removes the copies of every supplier, when the plugin leaves with its data.
	 */
	public static function erase(): void {
		$uploads = wp_upload_dir( null, false );
		$root    = untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::DIR;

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
	 * Products of the supplier that still wait for image copies.
	 */
	public static function waiting( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND images IS NOT NULL', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * One step. Runs under the import lock, so the importer and this step never save the same product at once.
	 *
	 * @param mixed $supplier
	 */
	public static function run( $supplier ): void {
		global $wpdb;

		$supplier = sanitize_key( (string) $supplier );

		if ( ! Slots::active( $supplier ) ) {
			return;
		}

		if ( Import::busy( $supplier ) || ! Import::lock( $supplier ) ) {
			self::schedule( $supplier, self::BUSY );
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;
		$delay    = 0;

		wc_set_time_limit( self::BUDGET + self::TIMEOUT + 30 );

		try {
			while ( 0 === $delay && microtime( true ) < $deadline ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT sku, product_id, images FROM ' . Schema::products() . ' WHERE supplier = %s AND images IS NOT NULL ORDER BY sku LIMIT %d', $supplier, self::PARALLEL ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

				if ( array() === $rows ) {
					break;
				}

				$delay = self::round( $supplier, $rows );
			}
		} finally {
			Import::unlock( $supplier );
		}

		self::schedule( $supplier, $delay );
	}

	/**
	 * Fetches the missing server images of a few products at once, then puts each product's addresses on it.
	 *
	 * @param list<object> $rows
	 * @return int Seconds until the next round; 0 continues right away.
	 */
	private static function round( string $supplier, array $rows ): int {
		$products  = array();
		$downloads = array();

		foreach ( $rows as $row ) {
			$product = wc_get_product( (int) $row->product_id );

			if ( ! $product instanceof \WC_Product || 'trash' === $product->get_status() ) {
				self::settle( $supplier, $row );
				continue;
			}

			$pending = json_decode( (string) $row->images, true );
			$entries = is_array( $pending['entries'] ?? null ) ? $pending['entries'] : array();

			foreach ( $entries as $entry ) {
				$url  = is_array( $entry ) && ! empty( $entry['hub'] ) && is_string( $entry['url'] ?? null ) ? $entry['url'] : '';
				$copy = '' === $url ? null : self::copy_of( $supplier, (string) $row->sku, $url );

				if ( null !== $copy && '' !== $copy['path'] && ! self::is_image( $copy['path'] ) && ! self::gone( $copy['path'] ) ) {
					$downloads[ $copy['path'] ] = array( (string) $row->sku, $url );
				}
			}

			$products[] = array( $row, $product, $entries, (int) ( $pending['tries'] ?? 0 ) );
		}

		$results = array();

		foreach ( array_chunk( $downloads, self::PARALLEL, true ) as $chunk ) {
			$results += self::fetch( $supplier, $chunk );
		}

		if ( in_array( self::REFUSE, $results, true ) ) {
			return self::REFUSED;
		}

		$delay = 0;

		foreach ( $products as [ $row, $product, $entries, $tries ] ) {
			$delay = max( $delay, self::finish( $supplier, $row, $product, $entries, $tries, $results ) );
		}

		return $delay;
	}

	/**
	 * Puts the product's images on it once every server image is copied or known to be gone.
	 *
	 * @param list<mixed>           $entries
	 * @param array<string, string> $results Download result by copy path.
	 * @return int Seconds until the next round.
	 */
	private static function finish( string $supplier, object $row, \WC_Product $product, array $entries, int $tries, array $results ): int {
		$urls   = array();
		$missed = false;

		foreach ( $entries as $entry ) {
			$url = is_array( $entry ) && is_string( $entry['url'] ?? null ) ? $entry['url'] : '';

			if ( '' === $url ) {
				continue;
			}

			if ( empty( $entry['hub'] ) ) {
				$urls[] = $url;
				continue;
			}

			$copy = self::copy_of( $supplier, (string) $row->sku, $url );

			if ( '' !== $copy['path'] && self::is_image( $copy['path'] ) ) {
				$urls[] = $copy['url'];
			} elseif ( ! self::gone( $copy['path'] ) && self::GONE !== ( $results[ $copy['path'] ] ?? self::LATER ) ) {
				$missed = true;
			}
		}

		if ( $missed && $tries + 1 < self::MAX_TRIES ) {
			self::settle( $supplier, $row, self::pending( $entries, $tries + 1 ) );
			return self::RETRY;
		}

		$before = Product_Images::urls( $product );

		Product_Images::set( $product, $urls );
		$product->save();

		self::prune( $supplier, $before, Product_Images::urls( $product ) );
		self::settle( $supplier, $row );

		return $missed ? self::RETRY : 0;
	}

	/**
	 * Images through the server into the shop's folder, all at once.
	 *
	 * @param array<string, array{0: string, 1: string}> $downloads copy path => [sku, supplier address].
	 * @return array<string, string> Result by copy path.
	 */
	private static function fetch( string $supplier, array $downloads ): array {
		$requests = array();

		foreach ( $downloads as $path => [ $sku, $url ] ) {
			$requests[ $path ] = array(
				'/v1/connections/' . rawurlencode( $supplier ) . '/image?' . http_build_query(
					array(
						'sku' => $sku,
						'url' => $url,
					)
				),
				$path . '.part',
			);
		}

		$results = array();

		foreach ( Hub_Client::download_many( $requests, self::TIMEOUT, self::MAX_BYTES ) as $path => $result ) {
			$results[ $path ] = self::outcome( (string) $path, $result );
		}

		return $results;
	}

	/**
	 * @param true|\WP_Error $result
	 */
	private static function outcome( string $path, $result ): string {
		$part = $path . '.part';

		if ( true === $result ) {
			if ( self::is_image( $part ) && rename( $part, $path ) ) {
				return self::COPIED;
			}

			wp_delete_file( $part );
			touch( $path . '.gone' );

			return self::GONE;
		}

		$data   = $result->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		if ( 404 === $status || in_array( $result->get_error_code(), array( 'not_image', 'too_large', 'unexpected' ), true ) ) {
			touch( $path . '.gone' );

			return self::GONE;
		}

		if ( in_array( $status, array( 401, 403, 409 ), true ) ) {
			return self::REFUSE;
		}

		return self::LATER;
	}

	/**
	 * Clears or rewrites the row's waiting images, unless an import changed them meanwhile.
	 */
	private static function settle( string $supplier, object $row, ?string $images = null ): void {
		global $wpdb;

		$table = Schema::products();

		if ( null === $images ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET images = NULL WHERE supplier = %s AND sku = %s AND images = %s", $supplier, $row->sku, $row->images ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
			return;
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET images = %s WHERE supplier = %s AND sku = %s AND images = %s", $images, $supplier, $row->sku, $row->images ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
	}

	/**
	 * File and address of the copy. The name carries a short hash of the supplier address, so a new image
	 * at a new address never reuses an old copy.
	 *
	 * @return array{path: string, url: string} Both empty when the uploads folder cannot be written.
	 */
	private static function copy_of( string $supplier, string $sku, string $url ): array {
		$folder = self::folder( $supplier, true );

		if ( null === $folder ) {
			return array(
				'path' => '',
				'url'  => '',
			);
		}

		$ext  = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$ext  = in_array( $ext, self::TYPES, true ) ? $ext : 'jpg';
		$name = sanitize_file_name( $sku . '-' . substr( md5( $url ), 0, 8 ) . '.' . $ext );

		return array(
			'path' => $folder['path'] . '/' . $name,
			'url'  => $folder['url'] . '/' . rawurlencode( $name ),
		);
	}

	/**
	 * @return array{path: string, url: string}|null
	 */
	private static function folder( string $supplier, bool $create = false ): ?array {
		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$path = untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::DIR . '/' . sanitize_key( $supplier );

		if ( $create && ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
			return null;
		}

		return array(
			'path' => $path,
			'url'  => untrailingslashit( (string) $uploads['baseurl'] ) . '/' . self::DIR . '/' . sanitize_key( $supplier ),
		);
	}

	/**
	 * The supplier recently had no image at this address; a marker file next to the copy remembers it.
	 */
	private static function gone( string $path ): bool {
		$marker = $path . '.gone';

		return '' !== $path && is_file( $marker ) && filemtime( $marker ) > time() - self::GONE_FOR;
	}

	private static function is_image( string $path ): bool {
		if ( '' === $path || ! is_file( $path ) || filesize( $path ) < 200 ) {
			return false;
		}

		$head = (string) file_get_contents( $path, false, null, 0, 16 );

		return 1 === preg_match( '/^(?:\xFF\xD8\xFF|GIF8|\x89PNG|RIFF....WEBP)/s', $head );
	}
}
