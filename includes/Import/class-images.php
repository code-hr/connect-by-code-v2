<?php
/**
 * Step 9: the product's photos in the WordPress media library, in the background.
 *
 * A content write (Product_Writer, only on products whose content the supplier writes) notes the
 * photos the feed maps now (want()): "Slika proizvoda" (image) and "Galerija proizvoda" (gallery) as
 * mapped; without a main photo the list's first is the main one (the first mapping, images, is read
 * the same way). The main photo is never in the gallery too (same URL), each URL once, in
 * the feed's order. No URL at all leaves the product's photos as they are. A product whose photos
 * are what was written last waits for nothing.
 *
 * One task (HOOK, Action Scheduler, below the priority of the supplier cycles) takes the products
 * waiting, a few at a time within its budget, so import, prices and stock never wait for photos:
 *   - a URL downloaded before (any product) is the same attachment (_cbc_source_url): never twice;
 *     a new URL whose photo the plugin already has (SHA-256 of the file) is that attachment too;
 *   - a new one through the WordPress HTTP API (wp_safe_remote_get: SSRF checks, redirects), at most
 *     MAX_BYTES, its real format read from the file (jpeg, png, gif, webp), then media_handle_sideload()
 *     (the file's type checked again, the image sizes made); a host of a certificate source of the
 *     supplier (MSAN) is asked with that source's certificate;
 *   - WC_Product::set_image_id() and set_gallery_image_ids(): the photos the plugin set before
 *     (_cbc_images) are replaced, the shop's own stay (a main photo set by hand stays; gallery
 *     photos added by hand stay after the supplier's); a photo the feed no longer gives leaves the
 *     gallery, its file stays in the library;
 *   - a failed download changes nothing it would take away: the photos there stay, and the product
 *     is tried again (1 h, 2 h), then logged; asked again when the feed's photos change.
 *
 * Products whose photos were never noted (imported before step 9, content unchanged since) are
 * noted from the staging by the next content run (Product_Writer::photos()).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Http;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Images {

	public const HOOK = 'cbc_images';

	/** The photos the feed maps now: image, gallery (URLs), supplier, hash. */
	public const WANT = '_cbc_images_want';

	/** When the product's photos are next due (a timestamp): the queue. */
	public const DUE = '_cbc_images_due';

	/** What the plugin set last: image and gallery (attachment ids), hash of what it was, tries. */
	public const STATE = '_cbc_images';

	/** The URLs an attachment was downloaded from: the same URL is never downloaded again. */
	public const SOURCE = '_cbc_source_url';

	/** SHA-256 of an attachment's file: the same photo from another URL is that attachment. */
	public const SHA = '_cbc_sha256';

	public const MAX_BYTES = 20 * 1024 * 1024;

	private const TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/** Tries of a product whose download fails, before it waits for its next content change. */
	private const TRIES = 3;

	/** Below the supplier cycles (Action Scheduler's default 10): they never wait for photos. */
	private const PRIORITY = 20;

	/** One task at a time (add_option is atomic); a dead one's mark expires. */
	private const MUTEX = 'cbc_images_running';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
	}

	/**
	 * Notes the photos a content write maps now; the task fetches them.
	 *
	 * @param array    $data   Staged row.
	 * @param string[] $mapped The fields some source maps now.
	 */
	public static function want( string $supplier, int $id, array $data, array $mapped ): void {
		$has   = static fn( string $f ) => in_array( $f, $mapped, true ) && array_key_exists( $f, $data );
		// A URL (http, https, a host); its address is checked when it is downloaded (wp_safe_remote_get).
		$urls  = static fn( $v ) => array_values( array_unique( array_filter( array_map( 'strval', (array) $v ), static fn( $u ) => in_array( wp_parse_url( $u, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) && wp_parse_url( $u, PHP_URL_HOST ) ) ) );
		$list  = array_merge( $has( 'images' ) ? $urls( $data['images'] ) : array(), $has( 'gallery' ) ? $urls( $data['gallery'] ) : array() );
		$image = $has( 'image' ) ? ( $urls( $data['image'] )[0] ?? '' ) : '';
		$image = '' === $image ? ( $list[0] ?? '' ) : $image;

		// No photo at all: the product keeps what it has (noted once, so the catch-up does not ask again).
		if ( '' === $image && ! $list ) {
			if ( ! metadata_exists( 'post', $id, self::WANT ) ) {
				update_post_meta( $id, self::WANT, array( 'image' => '', 'gallery' => array(), 'supplier' => $supplier, 'hash' => '' ) );
			}

			return;
		}

		$want = array(
			'image'   => $image,
			'gallery' => array_values( array_diff( array_unique( $list ), array( $image ) ) ),
		);
		$hash = md5( (string) wp_json_encode( $want ) );
		$was  = (array) get_post_meta( $id, self::WANT, true );

		if ( ( $was['hash'] ?? '' ) === $hash ) {
			return;
		}

		update_post_meta( $id, self::WANT, $want + array( 'supplier' => $supplier, 'hash' => $hash ) );
		update_post_meta( $id, self::DUE, time() );
		self::schedule( time() );
	}

	/** The task, once: now, or when the first product is due again. */
	private static function schedule( int $at ): void {
		if ( as_has_scheduled_action( self::HOOK, array(), Scheduler::GROUP ) ) {
			return;
		}

		if ( $at <= time() ) {
			as_enqueue_async_action( self::HOOK, array(), Scheduler::GROUP, false, self::PRIORITY );
		} else {
			as_schedule_single_action( $at, self::HOOK, array(), Scheduler::GROUP, false, self::PRIORITY );
		}
	}

	/** Action Scheduler hook: the products due, within the task's budget; then the next task. */
	public static function handle(): void {
		$until = (int) get_option( self::MUTEX, 0 );

		if ( $until > time() || ! ( add_option( self::MUTEX, time() + 300, '', false ) || ( $until && update_option( self::MUTEX, time() + 300, false ) ) ) ) {
			return;
		}

		try {
			self::run( new Budget() );
		} finally {
			delete_option( self::MUTEX );
		}

		$next = self::next();

		if ( null !== $next ) {
			self::schedule( $next );
		}
	}

	/** The products due now, until the budget ends. */
	public static function run( Budget $budget ): void {
		global $wpdb;

		do {
			$ids = array_map(
				'intval',
				$wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) <= %d ORDER BY CAST(meta_value AS UNSIGNED), post_id LIMIT 10", self::DUE, time() ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			);

			foreach ( $ids as $id ) {
				self::product( $id );

				if ( $budget->over() ) {
					return;
				}
			}
		} while ( $ids );
	}

	/** When the next product is due, or null with none waiting. */
	private static function next(): ?int {
		global $wpdb;

		$at = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::DUE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return null === $at ? null : (int) $at;
	}

	/** @return array{image: int, gallery: int[], hash: string, tries: int} */
	private static function state( int $id ): array {
		$state = get_post_meta( $id, self::STATE, true );

		return array_merge( array( 'image' => 0, 'gallery' => array(), 'hash' => '', 'tries' => 0 ), is_array( $state ) ? $state : array() );
	}

	/** One product: its photos as the feed maps them, the shop's own kept. */
	private static function product( int $id ): void {
		$want    = get_post_meta( $id, self::WANT, true );
		$product = wc_get_product( $id );

		if ( ! $product || ! is_array( $want ) || Product_Writer::locked( $id ) ) {
			delete_post_meta( $id, self::DUE );

			return;
		}

		$state  = self::state( $id );
		$failed = array();
		$got    = array();

		foreach ( array_filter( array_merge( array( $want['image'] ), $want['gallery'] ) ) as $url ) {
			$aid = self::attachment( $url, $id, (string) $want['supplier'] );

			if ( is_wp_error( $aid ) ) {
				$failed[ $url ] = $aid->get_error_message();
			} else {
				$got[ $url ] = $aid;
			}
		}

		// The main photo: the feed's, unless the shop set its own; a failed one leaves the one there.
		$main  = (int) $product->get_image_id();
		$image = isset( $got[ $want['image'] ] ) ? $got[ $want['image'] ] : 0;
		$ours  = $state['image'];

		if ( $image && ( ! $main || $main === $state['image'] || ! get_post( $main ) ) ) {
			$main = $image;
			$ours = $image;
		}

		// The gallery: the feed's in order; while a download failed, the plugin's earlier ones stay too;
		// the shop's own after them; never the main photo.
		$feed    = array_values( array_intersect_key( $got, array_flip( $want['gallery'] ) ) );
		$kept    = $failed ? array_diff( $state['gallery'], $feed ) : array();
		$own     = array_diff( array_map( 'intval', $product->get_gallery_image_ids() ), $state['gallery'], $feed );
		$gallery = array_values( array_diff( array_unique( array_merge( $feed, $kept, $own ) ), array( $main ) ) );

		if ( $main !== (int) $product->get_image_id() || array_map( 'intval', $product->get_gallery_image_ids() ) !== $gallery ) {
			$product->set_image_id( $main );
			$product->set_gallery_image_ids( $gallery );
			$product->save();
		}

		$state = array(
			'image'   => $ours,
			'gallery' => array_values( array_unique( array_merge( $feed, $kept ) ) ),
			'hash'    => $failed ? $state['hash'] : (string) $want['hash'],
			'tries'   => $failed ? $state['tries'] + 1 : 0,
		);
		update_post_meta( $id, self::STATE, $state );

		if ( ! $failed ) {
			delete_post_meta( $id, self::DUE );

			return;
		}

		if ( $state['tries'] < self::TRIES ) {
			update_post_meta( $id, self::DUE, time() + $state['tries'] * HOUR_IN_SECONDS );

			return;
		}

		// What was asked stays noted: asked again only when the feed's photos change.
		delete_post_meta( $id, self::DUE );
		/* translators: 1: product SKU, 2: number of photos, 3: first error */
		Log::warning( (string) $want['supplier'], 'images_failed', sprintf( __( 'Fotografije proizvoda %1$s nisu preuzete (%2$d) ni nakon ponovnih pokušaja; postojeće fotografije su zadržane. Prva greška: %3$s', 'connect-by-code' ), $product->get_sku(), count( $failed ), reset( $failed ) ), array( 'urls' => array_keys( $failed ) ) );
	}

	/**
	 * The attachment of a URL: the one downloaded before, or a new one.
	 *
	 * @return int|\WP_Error
	 */
	private static function attachment( string $url, int $product, string $supplier ) {
		global $wpdb;

		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key = %s AND m.meta_value = %s LIMIT 1", self::SOURCE, $url ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $found ) {
			return $found;
		}

		$file = self::download( $url, $supplier );

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$mime = (string) wp_get_image_mime( $file );

		if ( ! in_array( $mime, self::TYPES, true ) ) {
			wp_delete_file( $file );

			return new \WP_Error( 'cbc_image_type', __( 'Datoteka nije fotografija (JPEG, PNG, GIF ili WebP).', 'connect-by-code' ) );
		}

		// The same photo (its content) the plugin already has, from whatever URL: that attachment.
		$sha  = (string) hash_file( 'sha256', $file );
		$same = (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key = %s AND m.meta_value = %s LIMIT 1", self::SHA, $sha ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $same ) {
			wp_delete_file( $file );
			add_post_meta( $same, self::SOURCE, $url );

			return $same;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Its name from the URL, with the extension of what it really is.
		$name = sanitize_file_name( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
		$aid  = media_handle_sideload(
			array(
				'name'     => ( '' !== $name ? $name : 'cbc-image' ) . '.' . wp_get_default_extension_for_mime_type( $mime ),
				'tmp_name' => $file,
			),
			$product
		);

		if ( is_wp_error( $aid ) ) {
			wp_delete_file( $file );

			return $aid;
		}

		add_post_meta( $aid, self::SOURCE, $url );
		update_post_meta( $aid, self::SHA, $sha );

		return (int) $aid;
	}

	/**
	 * One photo into a temporary file, at most MAX_BYTES.
	 *
	 * @return string|\WP_Error The file.
	 */
	private static function download( string $url, string $supplier ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$file = wp_tempnam( 'cbc-image' );
		$cert = self::cert( $url, $supplier );
		$hook = static function ( $handle ) use ( $cert ): void {
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the WP HTTP API has no client certificate option.
			curl_setopt( $handle, CURLOPT_SSLCERT, $cert['file'] );
			curl_setopt( $handle, CURLOPT_SSLCERTTYPE, 'P12' );
			curl_setopt( $handle, CURLOPT_SSLCERTPASSWD, $cert['pass'] );
			// phpcs:enable
		};

		if ( $cert ) {
			add_action( 'http_api_curl', $hook );
		}

		add_filter( 'http_request_host_is_external', array( Http::class, 'allow_dev_host' ), 10, 2 );
		add_filter( 'http_allowed_safe_ports', array( Http::class, 'allow_dev_port' ), 10, 3 );

		try {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 30,
					'redirection'         => 3,
					'stream'              => true,
					'filename'            => $file,
					'limit_response_size' => self::MAX_BYTES + 1,
					'sslcertificates'     => '' !== ( $cert['ca'] ?? '' ) ? $cert['ca'] : Http::ca_bundle(),
					'user-agent'          => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url(),
				)
			);
		} finally {
			remove_filter( 'http_request_host_is_external', array( Http::class, 'allow_dev_host' ), 10 );
			remove_filter( 'http_allowed_safe_ports', array( Http::class, 'allow_dev_port' ), 10 );
			remove_action( 'http_api_curl', $hook );

			if ( $cert ) {
				wp_delete_file( $cert['file'] );
				'' !== $cert['ca'] && wp_delete_file( $cert['ca'] );
			}
		}

		clearstatcache( true, $file );
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		/* translators: %d: HTTP status code */
		$why = is_wp_error( $response ) ? $response->get_error_message() : ( 200 !== $code ? sprintf( __( 'Poslužitelj je vratio HTTP %d.', 'connect-by-code' ), $code ) : ( 0 === $size ? __( 'Prazan odgovor.', 'connect-by-code' ) : ( $size > self::MAX_BYTES ? __( 'Fotografija je veća od 20 MB.', 'connect-by-code' ) : '' ) ) );

		if ( '' !== $why ) {
			wp_delete_file( $file );

			return new \WP_Error( 'cbc_image_download', $why );
		}

		return $file;
	}

	/**
	 * The certificate of the supplier's source on the photo's host (https only), opened for this one
	 * request: file, pass, ca. Null for any other host.
	 */
	private static function cert( string $url, string $supplier ): ?array {
		$profile = Profiles::get( $supplier );
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( ! $profile || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return null;
		}

		foreach ( $profile->sources as $source ) {
			if ( 'cert' !== $source['transport'] || strtolower( (string) wp_parse_url( $profile->expand( $source['url'], true ), PHP_URL_HOST ) ) !== $host ) {
				continue;
			}

			$name = $profile->expand( (string) ( $source['cert']['file'] ?? '' ) );
			$pin  = $profile->expand( (string) ( $source['cert']['pin'] ?? '' ) );
			$file = Certs::open( $name );

			return '' === $file ? null : array(
				'file' => $file,
				'pass' => $pin,
				'ca'   => Certs::trust( $name, $pin ),
			);
		}

		return null;
	}
}
