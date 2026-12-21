<?php
/**
 * R15 helpers for a real supplier's data in the isolated WordPress of korak-r15-<supplier>.sh.
 * Supplier API requests are answered from copies in ./feeds; no request ever leaves the sandbox. Photos:
 * - refused by default;
 * - R15_PHOTOS=1: served only from R15_PHOTO_CACHE (the private copies tests/manual/r15-fetch-photos.php
 *   downloaded under the owner's approved budget); a photo missing there fails the test, it is never fetched;
 * - R15_FAKE_PHOTOS=1: generated images on the same addresses; the wanted addresses go to ./requests.log.
 * Every request is written to ./requests.log.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require_once __DIR__ . '/../r10/lib.php';
require_once __DIR__ . '/../p2/local-env.php';

define( 'R15_PHOTOS', '1' === getenv( 'R15_PHOTOS' ) );
define( 'R15_FAKE', '1' === getenv( 'R15_FAKE_PHOTOS' ) );
define( 'R15_CACHE', R15_FAKE ? (string) getcwd() . '/fake-photos' : (string) getenv( 'R15_PHOTO_CACHE' ) );

if ( R15_PHOTOS && '' === R15_CACHE ) {
	echo "FAIL  R15_PHOTOS=1 traži R15_PHOTO_CACHE\n";
	exit( 1 );
}

cbc_p2_license( 'business' );

/** Kept photo of an address: one file per host and path. */
function r15_kept( string $url ): string {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$ext  = preg_match( '/\.(jpe?g|png|gif|webp)$/i', $path, $m ) ? strtolower( $m[1] ) : 'img';

	return R15_CACHE . '/' . md5( (string) wp_parse_url( $url, PHP_URL_HOST ) . $path ) . '.' . $ext;
}

function r15_log( string $kind, string $url ): void {
	$line = array( 'kind' => $kind, 'path' => (string) wp_parse_url( $url, PHP_URL_PATH ) );

	if ( str_starts_with( $kind, 'photo' ) ) {
		$line['url'] = $url; // Photo addresses only: they hold no credentials.
	}

	file_put_contents( R10_DIR . '/requests.log', wp_json_encode( $line ) . "\n", FILE_APPEND );
}

/** A test with real photos fails when any of them is not in the private copies. */
function r15_no_missing(): void {
	$missing = r15_requests()['photo-missing'] ?? 0;

	r10_check( 0 === $missing, 'sve potrebne fotografije su u lokalnoj kopiji (test ih nikad ne preuzima)', $missing . ' nedostaje' );
}

/** @return array<string, mixed> A served answer of a local file. */
function r15_serve( string $file, array $args, array $headers = array() ): array {
	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		copy( $file, $args['filename'] );
	}

	return array(
		'headers'  => $headers,
		'body'     => empty( $args['stream'] ) && 'HEAD' !== ( $args['method'] ?? '' ) ? (string) file_get_contents( $file ) : '',
		'response' => array( 'code' => 200, 'message' => '' ),
		'cookies'  => array(),
		'filename' => $args['filename'] ?? null,
	);
}

/**
 * Every request of the process. $api( host, path, query ) gives [kind, file] of a supplier call ('' file:
 * refused); $photo( host, path ) says whether an address is a photo of the supplier.
 */
function r15_route( callable $api, callable $photo ): void {
	remove_all_filters( 'pre_http_request' );
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( $api, $photo ) {
			if ( false !== $pre ) {
				return $pre; // A test's own answer, added after the route at an earlier priority.
			}

			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

			if ( $photo( $host, $path ) ) {
				$kept = r15_kept( $url );

				if ( R15_FAKE && ! is_file( $kept ) ) {
					wp_mkdir_p( R15_CACHE );
					$img = imagecreatetruecolor( 800, 600 );
					imagefilledrectangle( $img, 0, 0, 799, 599, (int) hexdec( substr( md5( $url ), 0, 6 ) ) );
					imagejpeg( $img, $kept );
				}

				if ( ( R15_PHOTOS || R15_FAKE ) && is_file( $kept ) ) {
					r15_log( 'photo-cache', $url );

					return r15_serve( $kept, $args, array( 'content-type' => (string) wp_get_image_mime( $kept ), 'content-length' => (string) filesize( $kept ) ) );
				}

				r15_log( R15_PHOTOS ? 'photo-missing' : 'photo-refused', $url );

				return new WP_Error( 'http_request_failed', 'R15: fotografija nije u lokalnoj kopiji; test je ne preuzima' );
			}

			[ $kind, $file ] = $api( $host, $path, $query );
			r15_log( $kind, $url );

			return '' === $file ? new WP_Error( 'http_request_failed', 'R15: zahtjev nije dopušten u testu' ) : r15_serve( $file, $args );
		},
		10,
		3
	);
}

/** @return array<string, int> Requests by kind since line $from. */
function r15_requests( int $from = 0 ): array {
	$out = array();

	foreach ( array_slice( is_file( R10_DIR . '/requests.log' ) ? (array) file( R10_DIR . '/requests.log' ) : array(), $from ) as $line ) {
		$kind         = (string) ( json_decode( $line, true )['kind'] ?? '' );
		$out[ $kind ] = ( $out[ $kind ] ?? 0 ) + 1;
	}

	unset( $out[''] ); // The test license's own activation.

	return $out;
}

function r15_mark(): int {
	return is_file( R10_DIR . '/requests.log' ) ? count( (array) file( R10_DIR . '/requests.log' ) ) : 0;
}

function r15_info( string $text ): void {
	echo 'INFO  ' . $text . "\n";
}

/**
 * A copy of a shop's saved mapping without the removed "Zaliha (dosadašnje ponašanje)" (2.1.7): the field it
 * held goes to $to instead ('' leaves stock unmapped), as the shop maps it again.
 *
 * @param array<string, mixed>  $fields
 * @param string|list<string>   $to
 * @return array<string, mixed>
 */
function r15_restock_fields( array $fields, $to = '' ) {
	foreach ( $fields as $key => $target ) {
		$list = is_array( $target ) ? $target : array( $target );

		if ( in_array( 'stock', $list, true ) ) {
			$rest           = array_values( array_diff( $list, array( 'stock' ) ) );
			$new            = array_values( array_filter( array_merge( is_array( $to ) ? $to : array( $to ), $rest ), 'strlen' ) );
			$fields[ $key ] = count( $new ) > 1 ? $new : ( $new[0] ?? '' );
		}
	}

	return $fields;
}

$GLOBALS['r15_saves'] = 0;
$GLOBALS['r15_new']   = 0;
$GLOBALS['r15_atts']  = 0;
add_action( 'woocommerce_update_product', static function () { ++$GLOBALS['r15_saves']; } );
add_action( 'woocommerce_new_product', static function () { ++$GLOBALS['r15_new']; } );
add_action( 'add_attachment', static function () { ++$GLOBALS['r15_atts']; } );

/** @return array{0: int, 1: int, 2: int} New products, product saves, new attachments. */
function r15_counts(): array {
	return array( $GLOBALS['r15_new'], $GLOBALS['r15_saves'], $GLOBALS['r15_atts'] );
}

/** Photo queue runs until nothing is due. */
function r15_media(): int {
	global $wpdb;

	$runs = 0;

	while ( $runs < 400 && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND images_at <= %d LIMIT 1', time() ) ) ) { // phpcs:ignore
		ConnectByCode\Images\Media_Queue::run();
		++$runs;
	}

	return $runs;
}

/** Image files in uploads (every size and copy counts). */
function r15_files(): array {
	$files = array();

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( wp_upload_dir()['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $item ) {
		if ( preg_match( '/\.(jpe?g|png|gif|webp)$/i', $item->getFilename() ) ) {
			$files[] = $item->getPathname();
		}
	}

	return $files;
}

/** @return list<int> The plugin's attachments. */
function r15_attachments(): array {
	global $wpdb;

	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Product_Media::SOURCE ) ) );
}

/** @return array<string, array<string, mixed>> Catalog rows of a supplier by SKU. */
function r15_catalog_rows( string $supplier ): array {
	$out = array();

	foreach ( Db::rows( 'SELECT sku, name, brand, category_id, ean, price, stock, available, on_request, content FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r10_id( $supplier ) ) ) as $row ) {
		$out[ $row['sku'] ] = $row;
	}

	return $out;
}

/** @return array<string, int> Linked SKUs => WooCommerce ID. */
function r15_links( string $supplier ): array {
	global $wpdb;

	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND product_id > 0", $supplier ), ARRAY_A );

	return array_map( 'intval', array_column( $rows, 'product_id', 'sku' ) );
}

/** The connection's stored reports grow old and the supplier's intervals pass: the next refresh asks again. */
function r15_stale( string $supplier ): void {
	foreach ( glob( dirname( ConnectByCode\Hub\Catalog\Files::path( r10_id( $supplier ), 'x' ) ) . '/*' ) as $path ) {
		touch( $path, time() - 7200 );
	}

	Db::run( 'UPDATE {calls} SET allowed_at = 0, lease_until = 0, attempt_at = GREATEST(attempt_at, 7200) - 7200, previous_at = GREATEST(previous_at, 7200) - 7200' );
}

/**
 * Original files only: no sizes in the metadata, no derived file of our attachments.
 *
 * @return array{0: int, 1: int, 2: int} Sizes in metadata, our files on disk, derived files.
 */
function r15_originals( array $atts ): array {
	$sizes = 0;
	$stems = array();

	foreach ( $atts as $att ) {
		$sizes  += count( (array) ( wp_get_attachment_metadata( $att )['sizes'] ?? array() ) );
		$stems[] = (string) preg_replace( '/\.\w+$/', '', basename( (string) get_attached_file( $att ) ) );
	}

	$ours = array_filter(
		r15_files(),
		static function ( $f ) use ( $stems ) {
			foreach ( $stems as $stem ) {
				if ( str_starts_with( basename( $f ), $stem ) ) {
					return true;
				}
			}

			return false;
		}
	);

	return array( $sizes, count( $ours ), count( array_filter( $ours, static fn( $f ) => str_contains( basename( $f ), '-scaled' ) || preg_match( '/-\d+x\d+\.\w+$/', $f ) ) ) );
}
