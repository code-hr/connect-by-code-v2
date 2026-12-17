<?php
/**
 * R10 in the sandbox: an own supplier (CSV) with two photo columns; the shop maps the large one (main
 * photo, then the gallery), never the small one; a second supplier with variations. Photos are local test
 * images served in-process by two photo hosts. Checks: mapping, originals only, native attachments,
 * deduplication, re-sync without downloads, changed content on the same URL, failures, a held host,
 * SSRF and transport guards, the shop's own uploads and photos, WooCommerce display functions.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Net;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();

Settings::save(
	array(
		'stock_mode'    => 'quantity',
		'skip_no_image' => false,
		'skip_no_stock' => false,
	)
);

const R10_V   = 'c00000011';
const R10_IMG = 'https://img-a.cbc-r10.invalid/';
const R10_GAL = 'https://img-b.cbc-r10.invalid/';
const R10_C   = 'https://img-c.cbc-r10.invalid/';

wp_mkdir_p( R10_FEEDS );

/** A photo with noise, so it compresses like a real one. */
function r10_photo( string $url, int $width, int $height, int $seed ): void {
	$path = R10_DIR . '/photos/' . wp_parse_url( $url, PHP_URL_HOST ) . '/' . basename( $url );
	wp_mkdir_p( dirname( $path ) );
	mt_srand( $seed );

	$image = imagecreatetruecolor( $width, $height );

	for ( $y = 0; $y < $height; $y += 8 ) {
		for ( $x = 0; $x < $width; $x += 8 ) {
			imagefilledrectangle( $image, $x, $y, $x + 7, $y + 7, imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
		}
	}

	str_ends_with( $path, '.png' ) ? imagepng( $image, $path ) : imagejpeg( $image, $path, 85 );
	imagedestroy( $image );
}

function r10_path( string $url ): string {
	return R10_DIR . '/photos/' . wp_parse_url( $url, PHP_URL_HOST ) . '/' . basename( $url );
}

function r10_status_of( string $url, int $status, array $headers = array() ): void {
	$path = r10_path( $url );
	wp_mkdir_p( dirname( $path ) );

	if ( 0 === $status ) {
		@unlink( $path . '.status' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@unlink( $path . '.headers' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return;
	}

	file_put_contents( $path . '.status', (string) $status );
	file_put_contents( $path . '.headers', (string) wp_json_encode( $headers ) );
}

/** @return list<array{url: string, match: string}> */
function r10_requests( int $from = 0 ): array {
	$lines = is_file( R10_DIR . '/requests.log' ) ? file( R10_DIR . '/requests.log', FILE_IGNORE_NEW_LINES ) : array();

	return array_values( array_filter( array_map( static fn ( $line ) => json_decode( $line, true ), array_slice( (array) $lines, $from ) ), static fn ( $row ) => is_array( $row ) && str_contains( $row['url'], '://img-' ) ) );
}

function r10_mark(): int {
	return is_file( R10_DIR . '/requests.log' ) ? count( (array) file( R10_DIR . '/requests.log' ) ) : 0;
}

/** Photo queue runs until nothing is due (as Action Scheduler would run them back to back). */
function r10_media( int $guard = 200 ): int {
	global $wpdb;

	$runs = 0;

	while ( $runs < $guard && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND images_at <= %d LIMIT 1', time() ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		Media_Queue::run();
		++$runs;
	}

	return $runs;
}

/** @return list<int> */
function r10_ours(): array {
	global $wpdb;

	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id", Product_Media::SOURCE ) ) );
}

/** Image files in uploads (every size and copy counts). */
function r10_files(): array {
	$root  = wp_upload_dir()['basedir'];
	$files = array();

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $item ) {
		if ( preg_match( '/\.(jpe?g|png|gif|webp)$/i', $item->getFilename() ) ) {
			$files[] = $item->getPathname();
		}
	}

	sort( $files );

	return $files;
}

function r10_product( string $supplier, string $sku ): ?WC_Product {
	global $wpdb;

	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", $supplier, $sku ) );
	wp_cache_flush();

	return $id > 0 ? wc_get_product( $id ) : null;
}

function r10_sources( int $id ): array {
	return (array) get_post_meta( $id, Product_Media::SOURCE, false );
}

/** The catalog of supplier S: rows 1..$n, with overrides by number. */
function r10_feed( int $n, array $over = array() ): void {
	$rows = array();

	for ( $i = 1; $i <= $n; $i++ ) {
		$rows[] = array_merge(
			array(
				'sifra'      => sprintf( 'P%03d', $i ),
				'naziv'      => 'Proizvod ' . $i,
				'grupa'      => 'Foto',
				'vpc'        => (string) ( 10 + $i ),
				'kolicina'   => '5',
				'slika'      => R10_IMG . "p{$i}_600.jpg, " . R10_GAL . 'g' . ( $i % 5 ) . 'a.jpg, ' . R10_GAL . 'g' . ( $i % 5 ) . 'b.png',
				'slika_mala' => R10_IMG . "p{$i}_300.jpg",
			),
			$over[ $i ] ?? array()
		);
	}

	r10_csv( 's.csv', $rows );
}

/** The shop rewrites the supplier's products: a refresh of the catalog file, its change run, the photo queue. */
function r10_round( string $supplier = R10_S ): void {
	r10_refresh( $supplier );
	r10_sync( $supplier );
	r10_media();
}

// ---------------------------------------------------------------- photos and the first import

$start_list = r10_files();

for ( $i = 1; $i <= 30; $i++ ) {
	r10_photo( R10_IMG . "p{$i}_600.jpg", 600, 600, $i );
	r10_photo( R10_IMG . "p{$i}_300.jpg", 300, 300, 1000 + $i );
}

copy( r10_path( R10_IMG . 'p1_600.jpg' ), r10_path( R10_IMG . 'p2_600.jpg' ) ); // Same bytes, other URL.
r10_photo( R10_IMG . 'p3_600.jpg', 3000, 2000, 3 );                                // Above WordPress's 2560 threshold.

for ( $g = 0; $g < 5; $g++ ) {
	r10_photo( R10_GAL . "g{$g}a.jpg", 500, 400, 2000 + $g );
	r10_photo( R10_GAL . "g{$g}b.png", 400, 400, 3000 + $g );
}

r10_feed( 30 );

$mark  = r10_mark();
$t0    = microtime( true );
$saved = r10_connect( R10_S, 'R10 foto', 's.csv', '', null, array( 'slika' => 'images' ) );
$runs  = r10_media();
$took  = microtime( true ) - $t0;
$got   = r10_requests( $mark );
$p1    = r10_product( R10_S, 'P001' );

r10_check( ! isset( $saved['error'] ) && null !== $p1, 'S: povezan, uvoz i red fotografija završeni', ( $saved['error'] ?? '' ) . ' ' . $runs . ' prolaza, ' . round( $took, 2 ) . ' s' );

$main = (int) $p1->get_image_id();
// P001 and P002 share one attachment (same bytes, other URL, below): the queue takes rows with the same due time
// in any order, so the attachment's first source may be either; P001's own address must be one of them.
r10_check( $main > 0 && in_array( R10_IMG . 'p1_600.jpg', r10_sources( $main ), true ) && ! array_filter( r10_sources( $main ), static fn ( $url ) => str_contains( $url, '_300' ) ), 'Glavna fotografija = mapirana visoka rezolucija', wp_json_encode( r10_sources( $main ) ) );

$gallery = array_map( 'intval', $p1->get_gallery_image_ids() );
r10_check( 2 === count( $gallery ) && in_array( R10_GAL . 'g1a.jpg', r10_sources( $gallery[0] ), true ) && in_array( R10_GAL . 'g1b.png', r10_sources( $gallery[1] ), true ), 'Galerija = ostale fotografije mapiranog ključa, redoslijed izvora', wp_json_encode( array_map( 'r10_sources', $gallery ) ) );

$small = array_filter( $got, static fn ( $row ) => str_contains( $row['url'], '_300.' ) );
r10_check( array() === $small, 'Nemapirana mala fotografija nikad nije tražena', count( $small ) . ' zahtjeva' );

$unique = 30 - 1 + 10; // 30 main photos, one the same bytes as another, 10 gallery photos.
r10_check( $unique === count( r10_ours() ) && $unique + 1 === count( $got ), 'Jedan URL = jedan zahtjev, jedan sadržaj = jedan privitak (dedup po URL-u i SHA-256)', count( r10_ours() ) . ' privitaka, ' . count( $got ) . ' zahtjeva' );

$p2 = r10_product( R10_S, 'P002' );
r10_check( (int) $p2->get_image_id() === $main && in_array( R10_IMG . 'p2_600.jpg', r10_sources( $main ), true ), 'Isti sadržaj s drugog URL-a koristi isti privitak', (string) $p2->get_image_id() );

// Lookup index (schema 23): every URL and SHA-256 of the plugin's attachments; on upgrade built in the
// background in batches (lookups read postmeta until it is complete), repeatable after an interruption.
$index = static fn () => (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . ConnectByCode\Import\Schema::media() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$keys  = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(*) FROM (SELECT DISTINCT meta_key, meta_value, post_id FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key IN (%s, %s)) k", ConnectByCode\Images\Product_Media::SOURCE, ConnectByCode\Images\Product_Media::SHA ) );
$built = $index();
$GLOBALS['wpdb']->query( 'DELETE FROM ' . ConnectByCode\Import\Schema::media() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$lost = ConnectByCode\Images\Product_Media::locate( R10_IMG . 'p2_600.jpg' );
ConnectByCode\Images\Product_Media::rebuild();
$while = ConnectByCode\Images\Product_Media::locate( R10_IMG . 'p2_600.jpg' );
ConnectByCode\Images\Product_Media::reindex();
ConnectByCode\Images\Product_Media::rebuild(); // interrupted and started again: the same rows, no duplicate
ConnectByCode\Images\Product_Media::reindex();
$after = ConnectByCode\Images\Product_Media::locate( R10_IMG . 'p2_600.jpg' );
r10_check( $keys === $built && $keys === $index() && 0 === $lost && $main === $while && $main === $after && false === get_option( 'cbc_media_index', false ), 'Indeks fotografija (shema 23): pun pri upisu, obnova u pozadini ponovljiva, do kraja obnove pretraga kao prije', "{$built}/{$keys}, obnova {$index()}, bez indeksa {$lost}, tijekom obnove {$while}" );

$files = array_values( array_diff( r10_files(), $start_list ) );
$extra = count( $files );
$scaled = array_filter( $files, static fn ( $file ) => (bool) preg_match( '/-(scaled|rotated|\d+x\d+)\.\w+$/', $file ) );
r10_check( $unique === $extra && array() === $scaled, 'Nula dodatnih veličina, -scaled i drugih kopija', $extra . ' novih datoteka, ' . count( $scaled ) . ' kopija' );

$same = 0;
$meta = 0;

foreach ( r10_ours() as $id ) {
	$file   = get_attached_file( $id );
	$data   = wp_get_attachment_metadata( $id );
	$source = r10_path( r10_sources( $id )[0] );
	$same  += hash_file( 'sha256', $file ) === hash_file( 'sha256', $source ) ? 1 : 0;
	$size   = getimagesize( $file );
	$meta  += is_array( $data ) && array() === $data['sizes'] && (int) $data['width'] === $size[0] && (int) $data['height'] === $size[1] && (int) $data['filesize'] === filesize( $file ) && str_starts_with( get_post_mime_type( $id ), 'image/' ) && '' !== (string) get_post_meta( $id, '_wp_attached_file', true ) ? 1 : 0;
}

r10_check( $unique === $same, 'Originalni sadržaj (SHA-256 jednak izvoru)', $same . '/' . $unique );
r10_check( $unique === $meta, 'Ispravni metapodaci (width, height, file, filesize, MIME, bez veličina)', $meta . '/' . $unique );

$p3   = r10_product( R10_S, 'P003' );
$big  = wp_get_attachment_metadata( (int) $p3->get_image_id() );
r10_check( 3000 === (int) $big['width'] && ! str_contains( (string) $big['file'], '-scaled' ) && ! isset( $big['original_image'] ), 'Fotografija 3000 × 2000 ostaje original (bez -scaled)', (string) $big['file'] );

// WooCommerce and WordPress display: native ids, the original's URL, and no size made on the fly.
$before = count( r10_files() );
$src    = wp_get_attachment_image_src( $main, 'woocommerce_thumbnail' );
$single = wp_get_attachment_image_src( $main, 'woocommerce_single' );
$html   = $p1->get_image( 'woocommerce_thumbnail' );
$block  = wc_get_gallery_image_html( $gallery[0], true );
$url    = wp_get_attachment_url( $main );
r10_check( is_array( $src ) && $url === $src[0] && $url === $single[0] && str_contains( $html, $url ) && str_contains( $block, wp_get_attachment_url( $gallery[0] ) ) && count( r10_files() ) === $before, 'WooCommerce prikaz: nativni ID-evi, original, bez naknadnih veličina', wp_json_encode( array( $src[0] ?? '', count( r10_files() ) - $before ) ) );

require_once ABSPATH . 'wp-admin/includes/image.php';
$regen = wp_generate_attachment_metadata( (int) $p3->get_image_id(), get_attached_file( (int) $p3->get_image_id() ) );
r10_check( array() === ( $regen['sizes'] ?? array() ) && empty( $regen['original_image'] ) && count( r10_files() ) === $before, 'Regeneracija (WooCommerce, dodaci) ne stvara veličine ni -scaled za Connect fotografije', count( r10_files() ) - $before . ' novih' );

// An ordinary upload keeps WordPress's behaviour: sizes and -scaled.
r10_photo( 'https://upload.cbc-r10.invalid/obicna.jpg', 3000, 2000, 77 );
$tmp = wp_tempnam( 'obicna.jpg' );
copy( r10_path( 'https://upload.cbc-r10.invalid/obicna.jpg' ), $tmp );
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
$plain = media_handle_sideload(
	array(
		'name'     => 'obicna.jpg',
		'tmp_name' => $tmp,
	),
	0
);
$data  = is_wp_error( $plain ) ? array() : wp_get_attachment_metadata( $plain );
r10_check( ! is_wp_error( $plain ) && count( $data['sizes'] ?? array() ) > 0 && str_contains( (string) ( $data['file'] ?? '' ), '-scaled' ), 'Običan WordPress upload nepromijenjen (veličine i -scaled)', count( $data['sizes'] ?? array() ) . ' veličina, ' . ( $data['file'] ?? '' ) );

// ---------------------------------------------------------------- re-sync without photo downloads

$mark = r10_mark();
r10_sync( R10_S );
r10_media();
r10_feed( 30, array( 4 => array( 'naziv' => 'Proizvod 4 novi naziv' ) ) );
r10_round();
r10_check( array() === r10_requests( $mark ) && 'Proizvod 4 novi naziv' === r10_product( R10_S, 'P004' )->get_name(), 'Sinkronizacija i promjena sadržaja: nepromijenjene fotografije bez preuzimanja', count( r10_requests( $mark ) ) . ' zahtjeva' );

// ---------------------------------------------------------------- the same URL after REVALIDATE

$p5   = r10_product( R10_S, 'P005' );
$old5 = (int) $p5->get_image_id();
$p6   = r10_product( R10_S, 'P006' );
$old6 = (int) $p6->get_image_id();
update_post_meta( $old5, '_cbc_checked', time() - Product_Media::REVALIDATE - 60 );
update_post_meta( $old6, '_cbc_checked', time() - Product_Media::REVALIDATE - 60 );
r10_photo( R10_IMG . 'p5_600.jpg', 600, 600, 555 ); // New content, same URL.
r10_feed(
	30,
	array(
		4 => array( 'naziv' => 'Proizvod 4 novi naziv' ),
		5 => array( 'naziv' => 'Proizvod 5 v2' ),
		6 => array( 'naziv' => 'Proizvod 6 v2' ),
	)
);
$mark = r10_mark();
r10_round();
$asked = r10_requests( $mark );
$p5    = r10_product( R10_S, 'P005' );
$p6    = r10_product( R10_S, 'P006' );
$new5  = (int) $p5->get_image_id();
r10_check( 2 === count( $asked ) && '' !== $asked[0]['match'] && '' !== $asked[1]['match'], 'Rijetka provjera šalje uvjetni zahtjev (If-None-Match)', wp_json_encode( $asked ) );
r10_check( $new5 !== $old5 && hash_file( 'sha256', get_attached_file( $new5 ) ) === hash_file( 'sha256', r10_path( R10_IMG . 'p5_600.jpg' ) ) && null === get_post( $old5 ), 'Promijenjen sadržaj na istom URL-u: novi privitak, stari (nekorišten) uklonjen', $old5 . ' -> ' . $new5 );
r10_check( (int) $p6->get_image_id() === $old6 && (int) get_post_meta( $old6, '_cbc_checked', true ) > time() - 60, 'Nepromijenjen sadržaj (304): isti privitak, bez preuzimanja', (string) $p6->get_image_id() );

// ---------------------------------------------------------------- failures keep what the product has

$old7 = (int) r10_product( R10_S, 'P007' )->get_image_id();
r10_status_of( R10_C . 'p7_v2.jpg', 500 );
r10_feed(
	30,
	array(
		4 => array( 'naziv' => 'Proizvod 4 novi naziv' ),
		5 => array( 'naziv' => 'Proizvod 5 v2' ),
		6 => array( 'naziv' => 'Proizvod 6 v2' ),
		7 => array( 'slika' => R10_C . 'p7_v2.jpg' ),
		8 => array( 'slika' => R10_IMG . 'p8_nema.jpg' ),
	)
);
$old8 = (int) r10_product( R10_S, 'P008' )->get_image_id();
$mark = r10_mark();
r10_round();
global $wpdb;
$row7 = $wpdb->get_row( "SELECT images, images_at FROM {$wpdb->prefix}cbc_products WHERE supplier = '" . R10_S . "' AND sku = 'P007'" );
r10_check( (int) r10_product( R10_S, 'P007' )->get_image_id() === $old7 && null !== $row7->images && (int) $row7->images_at > time() + 300, 'HTTP 500: postojeća fotografija ostaje, novi pokušaj odgođen', 'images_at +' . ( (int) $row7->images_at - time() ) . ' s' );
r10_check( 0 === Calls::wait( Calls::media( R10_S, R10_IMG . 'x.jpg' ) ) && Calls::wait( Calls::media( R10_S, R10_C . 'x.jpg' ) ) > 0, 'HTTP 404 ne zadržava host; HTTP 500 zadržava samo svoj host', '' );

// Two more tries (time passes), then given up: the product still shows its photo.
r10_status_of( R10_C . 'p7_v2.jpg', 500 );
for ( $try = 0; $try < 3; $try++ ) {
	$wpdb->query( "UPDATE {$wpdb->prefix}cbc_products SET images_at = UNIX_TIMESTAMP() WHERE images IS NOT NULL" );
	$wpdb->query( "UPDATE {$wpdb->prefix}cbc_hub_calls SET allowed_at = 0, failures = 0" );
	r10_media();
}
$row7 = $wpdb->get_row( "SELECT images FROM {$wpdb->prefix}cbc_products WHERE supplier = '" . R10_S . "' AND sku = 'P007'" );
r10_check( str_contains( (string) $row7->images, '"stage":"retry"' ) && (int) r10_product( R10_S, 'P007' )->get_image_id() === $old7 && (int) r10_product( R10_S, 'P008' )->get_image_id() === $old8, 'Nakon 3 pokušaja (500, 404): proizvodi zadržavaju postojeće fotografije, nova čeka oporavak', wp_json_encode( array( r10_product( R10_S, 'P007' )->get_image_id(), $old7, r10_product( R10_S, 'P008' )->get_image_id(), $old8 ) ) );

// ---------------------------------------------------------------- a held host does not hold the others

r10_photo( R10_IMG . 'p31_600.jpg', 600, 600, 31 );
r10_photo( R10_IMG . 'p32_600.jpg', 600, 600, 32 );
r10_photo( R10_GAL . 'h31.jpg', 400, 400, 131 );
r10_status_of( R10_GAL . 'h31.jpg', 429, array( 'retry-after' => '600' ) );
r10_feed(
	32,
	array(
		4  => array( 'naziv' => 'Proizvod 4 novi naziv' ),
		5  => array( 'naziv' => 'Proizvod 5 v2' ),
		6  => array( 'naziv' => 'Proizvod 6 v2' ),
		7  => array( 'slika' => R10_C . 'p7_v2.jpg' ),
		8  => array( 'slika' => R10_IMG . 'p8_nema.jpg' ),
		31 => array( 'slika' => R10_IMG . 'p31_600.jpg, ' . R10_GAL . 'h31.jpg' ),
		32 => array( 'slika' => R10_IMG . 'p32_600.jpg' ),
	)
);
r10_round();
$p31  = r10_product( R10_S, 'P031' );
$p32  = r10_product( R10_S, 'P032' );
$row  = $wpdb->get_row( "SELECT images, images_at FROM {$wpdb->prefix}cbc_products WHERE supplier = '" . R10_S . "' AND sku = 'P031'" );
r10_check( (int) $p31->get_image_id() > 0 && null !== $row->images && (int) $row->images_at > time() + 300 && (int) $p32->get_image_id() > 0 && null === $wpdb->get_var( "SELECT images FROM {$wpdb->prefix}cbc_products WHERE supplier = '" . R10_S . "' AND sku = 'P032'" ), 'Zadržan host (429, Retry-After 600) čeka, ostali hostovi i proizvodi napreduju', 'P031 čeka +' . ( (int) $row->images_at - time() ) . ' s, P032 gotov' );
r10_check( Calls::wait( Calls::media( R10_S, R10_GAL . 'h31.jpg' ) ) > 300 && 0 === Calls::wait( Calls::media( R10_S, R10_IMG . 'p1_600.jpg' ) ), 'Zadržavanje je po hostu (regulator Calls)', '' );

// ---------------------------------------------------------------- transport and file guards

remove_all_filters( 'pre_http_request' );
$refused = array();

foreach ( array( 'https://127.0.0.1/a.jpg', 'https://10.20.30.40/a.jpg', 'https://169.254.169.254/latest', 'https://neresolvira.cbc-r10.invalid/a.jpg' ) as $address ) {
	$file = wp_tempnam( 'cbc-r10' );
	try {
		$answer = Calls::run( Calls::media( R10_S, $address ), static fn () => Net::download( $address, $file, array(), 5 ) );
	} catch ( Throwable $e ) {
		$answer = array( 'status' => -1 );
	}
	$refused[] = 0 === (int) $answer['status'] ? 1 : 0;
	@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}
r10_feeds();
r10_check( 4 === array_sum( $refused ), 'SSRF: lokalne, privatne, metadata i neriješene adrese odbijene prije veze', implode( ',', $refused ) );

$pin = new ReflectionMethod( Net::class, 'pin' );
$pin->setAccessible( true );
r10_check( false === $pin->invoke( null, 'https://neresolvira.cbc-r10.invalid/a.jpg' ) && '' === $pin->invoke( null, 'https://93.184.216.34/a.jpg' ), 'DNS: veza ide samo na provjerenu javnu adresu (CURLOPT_RESOLVE), inače bez protokola', '' );

// Redirect, a page instead of a photo, too many pixels, a file too large: not attached, nothing else asked.
r10_status_of( R10_IMG . 'preusmjeri.jpg', 302, array( 'location' => 'https://127.0.0.1/tajna.jpg' ) );
file_put_contents( r10_path( R10_IMG . 'stranica.jpg' ), '<html><body>Prijava</body></html>' . str_repeat( ' ', 200 ) );
$huge = imagecreate( 9000, 6000 );
imagecolorallocate( $huge, 200, 200, 200 );
imagepng( $huge, r10_path( R10_IMG . 'piksela.png' ) );
imagedestroy( $huge );
file_put_contents( r10_path( R10_IMG . 'velika.jpg' ), "\xFF\xD8\xFF" . str_repeat( 'x', 11 * 1024 * 1024 ) );

$temp_before = (array) glob( trailingslashit( get_temp_dir() ) . 'cbc-img-*' );
$mark        = r10_mark();
$out         = Product_Media::fetch(
	array_map(
		static fn ( string $name ): array => array(
			'id'       => $name,
			'url'      => R10_IMG . $name,
			'hub'      => false,
			'supplier' => R10_S,
			'sku'      => 'X',
			'have'     => 0,
		),
		array( 'preusmjeri.jpg', 'stranica.jpg', 'piksela.png', 'velika.jpg' )
	)
);
r10_check( array( 'failed', 'failed', 'failed', 'failed' ) === array_column( $out, 'result' ) && 4 === count( r10_requests( $mark ) ), 'Preusmjeravanje se ne slijedi; HTML, 54 MP i > 10 MB odbijeni', wp_json_encode( array_column( $out, 'result' ) ) );
$left = array_diff( (array) glob( trailingslashit( get_temp_dir() ) . 'cbc-img-*' ), $temp_before );
r10_check( array() === $left, 'Privremene datoteke odbijenih preuzimanja obrisane', (string) count( $left ) );

// ---------------------------------------------------------------- the shop's own photo stays

$p9     = r10_product( R10_S, 'P009' );
$own    = $plain;
$p9->set_image_id( $own );
$p9->save();
r10_feed(
	32,
	array(
		4  => array( 'naziv' => 'Proizvod 4 novi naziv' ),
		5  => array( 'naziv' => 'Proizvod 5 v2' ),
		6  => array( 'naziv' => 'Proizvod 6 v2' ),
		7  => array( 'slika' => R10_C . 'p7_v2.jpg' ),
		8  => array( 'slika' => R10_IMG . 'p8_nema.jpg' ),
		9  => array( 'slika' => R10_IMG . 'p10_600.jpg', 'naziv' => 'Proizvod 9 v2' ),
		31 => array( 'slika' => R10_IMG . 'p31_600.jpg, ' . R10_GAL . 'h31.jpg' ),
		32 => array( 'slika' => R10_IMG . 'p32_600.jpg' ),
	)
);
r10_round();
r10_check( (int) r10_product( R10_S, 'P009' )->get_image_id() === (int) $own, 'Ručno postavljena fotografija trgovca ostaje', (string) r10_product( R10_S, 'P009' )->get_image_id() );

// ---------------------------------------------------------------- variations

r10_photo( R10_IMG . 'v1.jpg', 600, 600, 901 );
r10_photo( R10_IMG . 'v1-r.jpg', 600, 600, 902 );
r10_photo( R10_IMG . 'v1-p.jpg', 600, 600, 903 );
r10_csv(
	'v.csv',
	array(
		array( 'sifra' => 'V-1', 'naziv' => 'Majica', 'grupa' => 'Odjeća', 'vpc' => '20', 'kolicina' => '5', 'slika' => R10_IMG . 'v1.jpg', 'roditelj' => '', 'boja' => '' ),
		array( 'sifra' => 'V-1-R', 'naziv' => 'Majica crvena', 'grupa' => 'Odjeća', 'vpc' => '20', 'kolicina' => '3', 'slika' => R10_IMG . 'v1-r.jpg', 'roditelj' => 'V-1', 'boja' => 'Crvena' ),
		array( 'sifra' => 'V-1-P', 'naziv' => 'Majica plava', 'grupa' => 'Odjeća', 'vpc' => '20', 'kolicina' => '2', 'slika' => R10_IMG . 'v1-p.jpg', 'roditelj' => 'V-1', 'boja' => 'Plava' ),
	)
);
$answer = r10_connect( R10_V, 'R10 varijacije', 'v.csv', '', null, array( 'slika' => 'images' ), array( 'variations' => array( 'parent' => 'roditelj', 'attributes' => array( 'boja' => '' ) ) ) );
r10_media();
$images = array();
$kinds  = array();

foreach ( array( 'V-1', 'V-1-R', 'V-1-P' ) as $sku ) {
	$product        = r10_product( R10_V, $sku );
	$kinds[ $sku ]  = null === $product ? 'nema' : $product->get_type();
	$images[ $sku ] = null === $product ? array() : r10_sources( (int) $product->get_image_id() );
}

r10_check( 'variation' === ( $kinds['V-1-R'] ?? '' ) && array( R10_IMG . 'v1-r.jpg' ) === $images['V-1-R'] && array( R10_IMG . 'v1-p.jpg' ) === $images['V-1-P'], 'Varijacije: nativni attachment ID po varijaciji', wp_json_encode( array( $answer['error'] ?? '', $kinds, $images ) ) );

file_put_contents( R10_DIR . '/main-attachment', (string) $main );
r10_summary();
