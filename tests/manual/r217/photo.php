<?php
/**
 * 2.1.7 "Preskoči nove proizvode bez fotografije": a new product is published only once its main photo is in
 * the media library, while the import goes on. Isolated WordPress of korak-r217a.sh, an own supplier (CSV)
 * with generated photos served in-process (r10/lib.php); no request leaves the sandbox.
 *
 * Checks: the import and the photo queue take turns in Action Scheduler's order (first products published
 * before the import ends), one missing photo blocks only its product, no product that needs a photo is
 * published without one, stock loss, a category taken out, a manual pause and a mapping change while it
 * waits, no duplicates after a repeated or broken run, the shop's published products and manual drafts
 * unchanged, the rule off, the gallery never blocks, the progress counts and the queue ranks.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Activity;
use ConnectByCode\Hub\Db;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';
global $wpdb;

r10_feeds();

const R217_P   = 'c00002175';
const R217_IMG = 'https://img-p.cbc-r10.invalid/';
const R217_N   = 6000;
const R217_Q   = 'https://img-q.cbc-r10.invalid/'; // Host of the photos that fail for a while (a 503 holds its host).

Settings::save(
	array(
		'stock_mode'     => 'quantity',
		'skip_no_image'  => true,
		'skip_no_stock'  => false,
		'product_status' => 'publish',
		'out_of_stock'   => Settings::DRAFT,
	)
);

wp_mkdir_p( R10_FEEDS );

/** A small distinct JPEG per product (dedup by SHA-256 must not merge them). */
function r217_photo( string $name, int $seed, string $host = 'img-p' ): void {
	$path = R10_DIR . '/photos/' . $host . '.cbc-r10.invalid/' . $name;
	wp_mkdir_p( dirname( $path ) );
	$image = imagecreatetruecolor( 32, 32 );
	imagefilledrectangle( $image, 0, 0, 31, 31, imagecolorallocate( $image, $seed % 256, intdiv( $seed, 256 ) % 256, 77 ) );
	imagesetpixel( $image, $seed % 32, intdiv( $seed, 32 ) % 32, imagecolorallocate( $image, 255, 255, 255 ) );
	imagejpeg( $image, $path, 90 );
	imagedestroy( $image );
}

function r217_status( string $name, int $status, string $host = 'img-p' ): void {
	$path = R10_DIR . '/photos/' . $host . '.cbc-r10.invalid/' . $name . '.status';
	0 === $status ? @unlink( $path ) : file_put_contents( $path, (string) $status ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

/** @var array<int, array<string, string>> Row overrides by number; r217_extra: more rows after them. */
$GLOBALS['r217_over']  = array();
$GLOBALS['r217_extra'] = array();

function r217_feed(): void {
	$rows = array();

	for ( $i = 1; $i <= R217_N; $i++ ) {
		$rows[] = array_merge(
			array(
				'sifra'    => sprintf( 'F%05d', $i ),
				'naziv'    => 'Foto proizvod ' . $i,
				'grupa'    => 0 === $i % 10 ? 'Druga' : 'Prva',
				'vpc'      => (string) ( 10 + $i % 50 ),
				'kolicina' => '5',
				'slika'    => R217_IMG . "f{$i}.jpg",
				'opis'     => 'Opis ' . $i,
			),
			$GLOBALS['r217_over'][ $i ] ?? array()
		);
	}

	r10_csv( 'p.csv', array_merge( $rows, $GLOBALS['r217_extra'] ) );
}

/** The wizard's calls of r10_connect(), without the first import (the test runs it in turns). */
function r217_connect(): array {
	r10_call( 'POST', '/v1/connections', array( 'supplier' => R217_P, 'credentials' => array( 'label' => 'R217 foto', 'mode' => 'link', 'url' => r10_url( 'p.csv' ) ) ) );
	r10_jobs();
	r10_call( 'POST', '/v1/connections/' . R217_P . '/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
	r10_jobs();

	$catalog = r10_call( 'GET', '/v1/connections/' . R217_P . '/catalog' );
	$cats    = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		$cats[ (string) ( $node[2] ?? '' ) ] = (string) $node[0];
	}

	r217_settings( array_values( $cats ) );
	Sources::save( R217_P, array( 'label' => 'R217 foto', 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( $cats ), 'catalog_categories' => count( $cats ), 'saved_at' => time(), 'import_quantity' => true ) );

	return $cats;
}

function r217_settings( array $categories, array $more = array() ): void {
	$answer = r10_call(
		'POST',
		'/v1/connections/' . R217_P . '/settings',
		array(
			'categories' => $categories,
			'fields'     => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity', 'slika' => 'images' ) + $more,
			'intake'     => Settings::intake(),
		)
	);

	// As the wizard does: categories added to or taken out of the choice go to the next import.
	if ( array() !== (array) ( $answer['added'] ?? array() ) || array() !== (array) ( $answer['removed'] ?? array() ) ) {
		Import::note_delta( R217_P, (array) $answer['added'], (array) $answer['removed'] );
	}

	r10_jobs();
}

/** The next pending job of the plugin (import step, photo run, hub job), in Action Scheduler's claim order (priority, date, id). */
function r217_next(): ?object {
	global $wpdb;

	return $wpdb->get_row( "SELECT action_id, hook FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_%' AND status = 'pending' AND scheduled_date_gmt <= UTC_TIMESTAMP() ORDER BY priority, scheduled_date_gmt, action_id LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Runs import steps and photo runs as one Action Scheduler runner would, until none is due. Notes the
 * shop's state after every action.
 *
 * @return list<array{hook: string, import_left: bool, published: int, waiting: int, links: int}>
 */
function r217_turns( int $guard = 400 ): array {
	$log = array();

	while ( $guard-- > 0 && null !== ( $next = r217_next() ) ) {
		r10_process( (int) $next->action_id, 'cbc-r217' );
		r10_clear_caches();
		$count = r217_counts();
		$log[] = array(
			'hook'        => (string) $next->hook,
			'import_left' => null !== as_next_scheduled_action( Import::HOOK ),
		) + $count;
	}

	return $log;
}

/** @return array{links: int, published: int, waiting: int, naked: int} */
function r217_counts(): array {
	global $wpdb;

	$table = Schema::products();
	$row   = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS links, COALESCE(SUM(p.post_status = 'publish'), 0) AS published, COALESCE(SUM(l.hidden = %s), 0) AS waiting,
			COALESCE(SUM(p.post_status = 'publish' AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_thumbnail_id' AND m.meta_value > 0)), 0) AS naked
			FROM {$table} l JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.supplier = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Product_Writer::PHOTO,
			R217_P
		),
		ARRAY_A
	);

	return array_map( 'intval', (array) $row );
}

function r217_link( string $sku ): array {
	global $wpdb;

	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT product_id, hidden, hidden_status, images_rank, images_at FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', R217_P, $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

function r217_status_of( string $sku ): string {
	clean_post_cache( (int) ( r217_link( $sku )['product_id'] ?? 0 ) );

	return (string) get_post_status( (int) ( r217_link( $sku )['product_id'] ?? 0 ) );
}

function r217_state( string $sku ): string {
	$link = r217_link( $sku );

	return r217_status_of( $sku ) . '/' . ( $link['hidden'] ?? '-' ) . '/' . ( $link['hidden_status'] ?? '-' );
}

/** The photo queue until nothing of a working supplier is due now (later retries wait). */
function r217_media(): void {
	global $wpdb;

	for ( $i = 0; $i < 200; $i++ ) {
		if ( array() !== Slots::paused() || null === $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_at <= %d AND product_id > 0 LIMIT 1', time() ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			break;
		}

		Media_Queue::run();
		r10_clear_caches();
	}

	if ( array() !== Slots::paused() ) {
		Media_Queue::run(); // One run: a paused supplier's rows are left out.
	}
}

/** Makes a waiting row due now, and its failing host free again (a retry the test does not wait for). */
function r217_due( string $sku ): void {
	global $wpdb;

	Db::run( "UPDATE {calls} SET allowed_at = 0, failures = 0, status = '' WHERE method = 'image:img-q.cbc-r10.invalid'" );

	$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . " SET images_at = %d, images = REPLACE(images, '\"after\":', '\"was\":') WHERE supplier = %s AND sku = %s", time() - 1, R217_P, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

function r217_sync(): void {
	r10_refresh( R217_P );
	r10_sync( R217_P );
}

// ------------------------------------------------------------------ ranks

r10_check(
	0 === Media_Queue::rank( '{"stage":"featured","entries":[]}', Product_Writer::PHOTO ) && 1 === Media_Queue::rank( '{"stage":"featured","entries":[]}', '' ) && 2 === Media_Queue::rank( '{"stage":"gallery","entries":[]}', Product_Writer::PHOTO ) && 2 === Media_Queue::rank( null, Product_Writer::PHOTO ),
	'rang reda: glavna fotografija proizvoda koji čeka objavu 0, ostale glavne 1, galerije i ponovni pokušaji 2'
);

// ------------------------------------------------------------------ progressive import

for ( $i = 1; $i <= R217_N; $i++ ) {
	r217_photo( "f{$i}.jpg", $i );
}

foreach ( array( 7, 8, 9 ) as $i ) {
	r217_status( "f{$i}.jpg", 404 );                                 // Missing at the supplier.
}

foreach ( array( 11, 12, 13, 14 ) as $i ) {                         // Stock loss, category, pause, mapping cases.
	r217_photo( "f{$i}.jpg", $i, 'img-q' );
	r217_status( "f{$i}.jpg", 503, 'img-q' );
	$GLOBALS['r217_over'][ $i ] = array( 'slika' => R217_Q . "f{$i}.jpg" );
}

$GLOBALS['r217_over'][12]['grupa'] = 'Treća';                       // Its own category, taken out of the choice later.
$GLOBALS['r217_over'][15] = array( 'slika' => R217_IMG . 'f15.jpg, ' . R217_IMG . 'nema-galerija.jpg' ); // Gallery 404.
$GLOBALS['r217_over'][16] = array( 'slika' => '' );                 // No mapped photo: never made.
r217_feed();

$cats  = r217_connect();
$t0    = microtime( true );
Import::start( R217_P );
$turns = r217_turns();
$took  = microtime( true ) - $t0;

$imports = array_values( array_filter( $turns, static fn( $t ) => 'cbc_import' === $t['hook'] ) );
$media   = array_values( array_filter( $turns, static fn( $t ) => 'cbc_media' === $t['hook'] ) );
$early   = array_values( array_filter( $turns, static fn( $t ) => 'cbc_media' === $t['hook'] && $t['import_left'] && $t['published'] > 0 ) );
$end     = r217_counts();
$naked   = max( array_column( $turns, 'naked' ) ?: array( 0 ) );

r10_check( count( $imports ) > 1 && count( $media ) > 0, 'uvoz i red fotografija se izmjenjuju (koraci uvoza ustupaju red fotografijama)', count( $imports ) . ' koraka uvoza, ' . count( $media ) . ' prolaza fotografija, ' . round( $took, 1 ) . ' s' );
r10_check( array() !== $early, 'prvi proizvodi objavljeni prije kraja uvoza', array() !== $early ? 'nakon ' . $early[0]['links'] . ' od ' . ( R217_N - 1 ) . ' pripremljenih: ' . $early[0]['published'] . ' objavljeno' : wp_json_encode( array_slice( $turns, 0, 6 ) ) );
r10_check( 0 === $naked && 0 === $end['naked'], 'nijedan novi proizvod nije objavljen bez glavne fotografije (ni usred uvoza)', 'najviše ' . $naked );
r10_check( R217_N - 1 === $end['links'] && R217_N - 1 - 7 === $end['published'] && 7 === $end['waiting'], 'kraj: objavljeni svi s fotografijom, 3 bez fotografije (404) i 4 s privremenom greškom čekaju, bez mapirane fotografije nije stvoren', wp_json_encode( $end ) );
r10_check( 'draft/photo/publish' === r217_state( 'F00007' ) && 'publish' === r217_status_of( 'F00010' ), 'fotografija koja ne postoji (404) blokira samo svoj proizvod', r217_state( 'F00007' ) );
r10_check( 'publish' === r217_status_of( 'F00015' ), 'neuspjela galerija ne blokira objavu (glavna je spremljena)', r217_state( 'F00015' ) );
r10_check( array() === r217_link( 'F00016' ), 'novi proizvod bez mapirane fotografije se ne stvara' );

$counts = Activity::counts( R217_P, true );
r10_check( (string) number_format_i18n( R217_N - 1 ) === $counts['prepared'] && '7' === $counts['waiting'] && (string) number_format_i18n( R217_N - 8 ) === $counts['published'], 'brojači napretka: pripremljeno, čeka fotografiju, objavljeno', wp_json_encode( $counts ) );

// ------------------------------------------------------------------ while it waits

$GLOBALS['r217_over'][11]['kolicina'] = '0';
r217_feed();
r217_sync();
r217_status( 'f11.jpg', 0, 'img-q' );
r217_due( 'F00011' );
r217_media();
$stock = r217_state( 'F00011' );
r10_check( 'draft/stock/publish' === $stock, 'nestala zaliha dok čeka: fotografija stigne, proizvod ostaje skica i čeka zalihu', $stock );
$GLOBALS['r217_over'][11]['kolicina'] = '5';
r217_feed();
r217_sync();
r10_check( 'publish' === r217_status_of( 'F00011' ), 'zaliha se vrati: proizvod s fotografijom objavljen', r217_state( 'F00011' ) );

// Its category taken out of the shop's choice while it waits: the photo arrives, it is not published; chosen
// again, it is published with the photo it has.
r217_settings( array_values( array_diff_key( $cats, array( 'Treća' => true ) ) ) );
r10_sync( R217_P );
$out = r217_state( 'F00012' );
r217_status( 'f12.jpg', 0, 'img-q' );
r217_due( 'F00012' );
r217_media();
$live = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sku' AND m.meta_value = %s WHERE p.post_type = 'product' AND p.post_status = 'publish'", 'F00012' ) );
r10_check( 0 === $live && 'publish' !== r217_status_of( 'F00012' ), 'kategorija izvan odabira dok čeka: fotografija stigne, proizvod se ne objavljuje', $out . ' → ' . r217_state( 'F00012' ) . ' (pravilo trgovine za isključene)' );
r217_settings( array_values( $cats ) );
r10_sync( R217_P );
r217_media();
r10_check( 'publish' === r217_status_of( 'F00012' ), 'kategorija ponovno odabrana: objavljen s fotografijom koju ima', r217_state( 'F00012' ) );

// Manual pause: nothing is downloaded or published; resume publishes it.
Slots::pause( R217_P, true );
r217_status( 'f13.jpg', 0, 'img-q' );
r217_due( 'F00013' );
r217_media();
r10_check( 'draft/photo/publish' === r217_state( 'F00013' ), 'ručna pauza dok čeka: ništa se ne preuzima ni objavljuje', r217_state( 'F00013' ) );
Slots::pause( R217_P, false );
r217_media();
r10_check( 'publish' === r217_status_of( 'F00013' ), 'nastavak rada: fotografija preuzeta i proizvod objavljen', r217_state( 'F00013' ) );

// Mapping change while it waits (name from another column): rewritten, still waits; then published by its photo.
$GLOBALS['r217_over'][14]['naziv'] = 'Foto proizvod 14 novo';
r217_feed();
r217_settings( array_values( $cats ), array( 'opis' => 'description' ) );
r217_sync();
r10_check( 'draft/photo/publish' === r217_state( 'F00014' ), 'promjena sadržaja i mapiranja dok čeka: ostaje skica koja čeka fotografiju', r217_state( 'F00014' ) );
r217_status( 'f14.jpg', 0, 'img-q' );
r217_due( 'F00014' );
r217_media();
r10_check( 'publish' === r217_status_of( 'F00014' ), 'fotografija stigne nakon promjene: objavljen', r217_state( 'F00014' ) );

// ------------------------------------------------------------------ repeats, the shop's own decisions

global $wpdb;

$posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" );
$atts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );

// A manual draft (shop's decision) and a published product that lost its photo request: both stay.
$manual = wc_get_product( (int) r217_link( 'F00020' )['product_id'] );
$manual->set_status( 'draft' );
$manual->save();
r217_sync();
Import::start( R217_P );
r217_turns();
r217_media();
r10_check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) === $posts && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) === $atts, 'ponovljeni puni uvoz i sinkronizacija: bez novih proizvoda i privitaka', $posts . ' proizvoda, ' . $atts . ' privitaka' );
r10_check( 'draft' === r217_status_of( 'F00020' ), 'ručna skica ostaje skica', r217_state( 'F00020' ) );

// A broken photo run (killed after the photo was placed, before the row settled): repeated, no duplicate.
$GLOBALS['r217_over'][7] = array( 'slika' => R217_IMG . 'f7b.jpg' );
r217_photo( 'f7b.jpg', 99007 );
r217_feed();
r217_sync();
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
$kill   = static function ( $value, $object_id, $meta_key ) {
	if ( '_thumbnail_id' === $meta_key ) {
		throw new RuntimeException( 'R217: prekid nakon spremanja fotografije' );
	}

	return $value;
};
add_filter( 'update_post_metadata', $kill, 99, 3 );
add_filter( 'add_post_metadata', $kill, 99, 3 );

try {
	Media_Queue::run();
} catch ( Throwable $e ) {
	unset( $e );
}

remove_filter( 'update_post_metadata', $kill, 99 );
remove_filter( 'add_post_metadata', $kill, 99 );
r10_check( 'draft' === r217_status_of( 'F00007' ), 'prekinut prolaz fotografija: proizvod nije objavljen', r217_state( 'F00007' ) );
r217_due( 'F00007' );
r217_media();
r10_check( 'publish' === r217_status_of( 'F00007' ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) === $before + 1, 'ponovljeni prolaz: objavljen, jedan privitak (bez duplikata)', r217_state( 'F00007' ) . ', +' . ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) - $before ) );

// ------------------------------------------------------------------ races: what reveal() reads and when

// A waiting product (its photo is missing: F00008) gets a photo from the library in each case below.
$race_id  = (int) r217_link( 'F00008' )['product_id'];
$race_img = (int) get_post_thumbnail_id( (int) r217_link( 'F00010' )['product_id'] );
$race_set = static function ( int $stock ) use ( $race_id, $wpdb ): void {
	clean_post_cache( $race_id );
	$p = wc_get_product( $race_id );
	$p->set_image_id( 0 );
	$p->set_status( 'draft' );
	$p->set_stock_quantity( $stock );
	$p->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
	$p->save();
	$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::PHOTO, 'hidden_status' => 'publish' ), array( 'supplier' => R217_P, 'sku' => 'F00008' ) );
	clean_post_cache( $race_id );
};

// a) The queue's product object is from before a write that took the stock away (the old code read it).
$race_set( 5 );
$stale = wc_get_product( $race_id );
$other = wc_get_product( $race_id );
$other->set_stock_quantity( 0 );
$other->set_stock_status( 'outofstock' );
$other->save();
$stale->set_image_id( $race_img );
Product_Writer::reveal( R217_P, 'F00008', $stale );
r10_check( 'draft/stock/publish' === r217_state( 'F00008' ), 'utrka: zaliha nestala nakon što je red učitao proizvod: odluka čita svježe stanje, nije objavljen', r217_state( 'F00008' ) );

// b) Another reason (excluded) is written between reveal()'s read and its move: the move does not happen.
$race_set( 5 );
$race = static function ( string $query ) use ( &$race, $wpdb ): string {
	if ( str_contains( $query, "AND hidden = 'photo'" ) && str_starts_with( ltrim( $query ), 'UPDATE' ) ) {
		remove_filter( 'query', $race );
		$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::EXCLUDED ), array( 'supplier' => R217_P, 'sku' => 'F00008' ) );
	}

	return $query;
};
add_filter( 'query', $race );
$p = wc_get_product( $race_id );
$p->set_image_id( $race_img );
Product_Writer::reveal( R217_P, 'F00008', $p );
remove_filter( 'query', $race );
r10_check( 'draft/excluded/publish' === r217_state( 'F00008' ), 'utrka: drugi razlog upisan netom prije objave: proizvod ostaje skica s tim razlogom', r217_state( 'F00008' ) );

// c) A write of the product holds its lock (another process): reveal() does not decide, the photo is kept
// and the product is written again by the next run; the writer facing a held lock skips the product too.
$race_set( 5 );
$host  = explode( ':', (string) DB_HOST, 2 );
$other = new mysqli( 'localhost', DB_USER, DB_PASSWORD, DB_NAME, 0, $host[1] ?? '' );
$name  = substr( $wpdb->prefix, 0, 20 ) . 'cbc_ph_' . md5( DB_NAME . '|' . R217_P . '|F00008' );
$other->query( "SELECT GET_LOCK('" . $other->real_escape_string( $name ) . "', 0)" );
$p = wc_get_product( $race_id );
$p->set_image_id( $race_img );
$t0 = microtime( true );
Product_Writer::reveal( R217_P, 'F00008', $p );
$waited = microtime( true ) - $t0;
clean_post_cache( $race_id );
r10_check( 'draft/photo/publish' === r217_state( 'F00008' ) && $race_img === (int) get_post_thumbnail_id( $race_id ) && '' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT hash FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', R217_P, 'F00008' ) ), 'utrka: drugi proces drži proizvod: red ne odlučuje, fotografija spremljena, proizvod čeka novi upis', r217_state( 'F00008' ) . ', čekao ' . round( $waited, 1 ) . ' s' );
$other->query( "SELECT RELEASE_LOCK('" . $other->real_escape_string( $name ) . "')" );
$other->close();
r217_sync();
Import::start( R217_P );
r217_turns();
r10_check( 'publish' === r217_status_of( 'F00008' ), 'nakon oslobađanja: sljedeći upis objavljuje proizvod s fotografijom', r217_state( 'F00008' ) );

// d) Paused before reveal() reads: nothing is published, the photo stays for later.
$race_set( 5 );
Slots::pause( R217_P, true );
$p = wc_get_product( $race_id );
$p->set_image_id( $race_img );
Product_Writer::reveal( R217_P, 'F00008', $p );
Slots::pause( R217_P, false );
r10_check( 'draft/photo/publish' === r217_state( 'F00008' ), 'utrka: pauza prije odluke: nije objavljen', r217_state( 'F00008' ) );

// ------------------------------------------------------------------ before 2.1.7 closes: license, offers, a busy lock

$race_photo = static function () use ( $race_id, $race_img ): void {
	$p = wc_get_product( $race_id );
	$p->set_image_id( $race_img );
	Product_Writer::reveal( R217_P, 'F00008', $p );
};
$race_hash = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT hash FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', R217_P, 'F00008' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

/** The quarter-hour check (cbc_sync) once the last import is older than its quarter hour, then its jobs. */
$cron = static function (): void {
	$state = get_option( 'cbc_import_' . R217_P );

	if ( is_array( $state ) && isset( $state['finished_at'] ) && (int) $state['finished_at'] > 0 ) {
		$state['finished_at'] = time() - ConnectByCode\Import\Sync::EVERY - 1;
		update_option( 'cbc_import_' . R217_P, $state, false );
	}

	ConnectByCode\Import\Sync::run();
	r217_turns();
};
$lines   = static fn(): int => count( (array) file( R10_DIR . '/requests.log' ) );
$license = get_option( 'cbc_hub_site' );
$relic   = static function () use ( $license ): void {
	update_option( 'cbc_hub_site', $license, false );
	wp_cache_delete( 'cbc_hub_site', 'options' );
};

// 1. License expired while a new product waits: the queue publishes nothing (Calls::claim() asks only that the
// license belongs to this domain, so its photo may come); a product that already has its photo is not
// published either. Back: both published by the next quarter-hour check, the feed unchanged.
$GLOBALS['r217_extra'][] = array( 'sifra' => 'F09001', 'naziv' => 'Licenca', 'grupa' => 'Prva', 'vpc' => '15', 'kolicina' => '5', 'slika' => R217_Q . 'f9001.jpg', 'opis' => 'Opis' );
r217_feed();
r217_photo( 'f9001.jpg', 9001, 'img-q' );
r217_status( 'f9001.jpg', 503, 'img-q' );
r217_sync();
$race_set( 5 );
$expired                             = $license;
$expired['license']['expires_at']    = time() - 10;
update_option( 'cbc_hub_site', $expired, false );
r217_status( 'f9001.jpg', 0, 'img-q' );
r217_due( 'F09001' );
$asked = $lines();
r217_media();
$race_photo();
$cron();
r10_check(
	! ConnectByCode\License\License::is_active() && 'draft/photo/publish' === r217_state( 'F09001' ) && 'draft/photo/publish' === r217_state( 'F00008' ) && $race_img === (int) get_post_thumbnail_id( $race_id ) && '' === $race_hash(),
	'licenca istekla dok čeka: red ne objavljuje (fotografija smije stići), proizvod s fotografijom ostaje skica i čeka novi upis; 15-minutna provjera ne radi',
	r217_state( 'F09001' ) . ', ' . r217_state( 'F00008' ) . ', preuzimanja fotografija ' . ( $lines() - $asked )
);
$relic();
r217_media();
$asked = $lines();
$cron();
r10_check( 'publish' === r217_status_of( 'F09001' ) && 'publish' === r217_status_of( 'F00008' ) && $lines() === $asked, 'licenca ponovno vrijedi: oba objavljena sama (red fotografija i 15-minutna provjera), feed nepromijenjen, bez novih preuzimanja fotografija', r217_state( 'F09001' ) . ', ' . r217_state( 'F00008' ) );

// The license removed from the shop (deactivated) while it waits: the same.
$race_set( 5 );
ConnectByCode\License\License::disconnect();
$race_photo();
$cron();
r10_check( 'draft/photo/publish' === r217_state( 'F00008' ) && '' === $race_hash(), 'licenca uklonjena (deaktivirana) dok čeka: fotografija spremljena, proizvod nije objavljen', r217_state( 'F00008' ) );
$relic();
$asked = $lines();
$cron();
r10_check( 'publish' === r217_status_of( 'F00008' ), 'licenca ponovno aktivirana: objavljen sam pri sljedećoj 15-minutnoj provjeri, feed nepromijenjen', r217_state( 'F00008' ) . ', preuzimanja ' . ( $lines() - $asked ) . ' (mapirana fotografija umjesto zamjenske iz testa)' );

// 2. Offers of two suppliers on a waiting product (Product_Writer::settle(), the multi-offer path): the winner,
// its stock and the content owner change while the photo queue decides in another process. The other
// process is a second database connection that does what reveal() does, only when the product's lock is
// free at that moment (the lock reveal() takes); otherwise reveal() runs after settle() is done.
$race_set( 5 );
$wpdb->update( Schema::products(), array( 'owner' => 0, 'in_stock' => 0, 'stock' => 0, 'cost' => 30, 'winner' => 1 ), array( 'supplier' => R217_P, 'sku' => 'F00008' ) );
// The second supplier states its pieces (Količina zalihe): a connection row with its mapping only (never set up).
ConnectByCode\Hub\Db::run( "INSERT INTO {connections} (supplier, credentials, status, settings, created_at) VALUES ('r217-b', '', 'failed', ?, UTC_TIMESTAMP())", array( (string) wp_json_encode( array( 'fields' => array( 'kolicina' => 'stock_quantity' ) ) ) ) );
ConnectByCode\Hub\Catalog\Feed::forget_keeps();
$wpdb->insert( Schema::products(), array( 'supplier' => 'r217-b', 'sku' => 'B00008', 'product_id' => $race_id, 'cost' => 20, 'stock' => 0, 'in_stock' => 0, 'owner' => 0, 'winner' => 0, 'hidden' => Product_Writer::PHOTO, 'hidden_status' => 'publish' ) );
$lock_of = static fn( string $supplier, string $sku ): string => substr( $wpdb->prefix, 0, 20 ) . 'cbc_ph_' . md5( DB_NAME . '|' . $supplier . '|' . $sku );
$link2   = new mysqli( 'localhost', DB_USER, DB_PASSWORD, DB_NAME, 0, $host[1] ?? '' );
$seen    = '';
$midway  = static function ( $product ) use ( &$midway, &$seen, $race_id, $race_img, $link2, $lock_of, $wpdb ): void {
	if ( $race_id !== $product->get_id() ) {
		return;
	}

	remove_action( 'woocommerce_before_product_object_save', $midway );
	$name = $link2->real_escape_string( $lock_of( R217_P, 'F00008' ) );

	if ( '1' !== (string) $link2->query( "SELECT GET_LOCK('{$name}', 0)" )->fetch_row()[0] ) {
		$seen = 'busy';

		return;
	}

	// reveal() of the other process, between settle()'s read and its save: the old stock was still in stock.
	$link2->query( 'UPDATE ' . Schema::products() . " SET hidden = '', hidden_status = '' WHERE supplier = '" . R217_P . "' AND sku = 'F00008' AND hidden = 'photo'" );
	$link2->query( "UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE ID = {$race_id}" );
	$link2->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES ({$race_id}, '_thumbnail_id', '{$race_img}')" );
	$link2->query( "SELECT RELEASE_LOCK('{$name}')" );
	$seen = 'revealed';
};
add_action( 'woocommerce_before_product_object_save', $midway );
( new Product_Writer( R217_P ) )->settle( $race_id );
remove_action( 'woocommerce_before_product_object_save', $midway );

if ( 'busy' === $seen ) {
	$race_photo(); // The queue's reveal() once settle() let the lock go.
}

clean_post_cache( $race_id );
$owner = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT supplier FROM ' . Schema::products() . ' WHERE product_id = %d AND owner = 1', $race_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
r10_check(
	'busy' === $seen && 'draft' === r217_status_of( 'F00008' ) && 'outofstock' === wc_get_product( $race_id )->get_stock_status() && 'r217-b' === $owner,
	'više ponuda: pobjednik, zaliha i vlasnik sadržaja mijenjaju se dok red odlučuje: settle() drži bravu proizvoda, objava čeka i čita novo stanje (nema zalihe: skica)',
	$seen . ', ' . r217_state( 'F00008' ) . ', ' . wc_get_product( $race_id )->get_stock_status() . ', vlasnik ' . $owner
);

// The same offers, the winner back in stock: settle() under the lock, then the queue publishes it.
$race_set( 5 );
$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::PHOTO, 'hidden_status' => 'publish', 'in_stock' => 1, 'stock' => 4 ), array( 'supplier' => 'r217-b', 'sku' => 'B00008' ) );
( new Product_Writer( R217_P ) )->settle( $race_id );
$race_photo();
r10_check( 'publish' === r217_status_of( 'F00008' ) && 'instock' === wc_get_product( $race_id )->get_stock_status(), 'više ponuda, pobjednik ima zalihu: objavljen nakon fotografije', r217_state( 'F00008' ) );
$link2->close();
$wpdb->delete( Schema::products(), array( 'supplier' => 'r217-b' ) );
ConnectByCode\Hub\Db::run( "DELETE FROM {connections} WHERE supplier = 'r217-b'" );
ConnectByCode\Hub\Catalog\Feed::forget_keeps();
$wpdb->update( Schema::products(), array( 'owner' => 1, 'winner' => 0, 'in_stock' => 1, 'stock' => 5 ), array( 'supplier' => R217_P, 'sku' => 'F00008' ) );

// 3. A busy lock, and nothing changes at the supplier afterwards: the photo is kept and the next quarter-hour
// check (cbc_sync, no catalog refresh, no request) publishes the product.
$race_set( 5 );
$other = new mysqli( 'localhost', DB_USER, DB_PASSWORD, DB_NAME, 0, $host[1] ?? '' );
$other->query( "SELECT GET_LOCK('" . $other->real_escape_string( $name ) . "', 0)" );
$race_photo();
$other->query( "SELECT RELEASE_LOCK('" . $other->real_escape_string( $name ) . "')" );
$other->close();
$busy  = r217_state( 'F00008' );
$asked = $lines();
$cron();
r10_check( 'draft/photo/publish' === $busy && 'publish' === r217_status_of( 'F00008' ) && $race_img === (int) get_post_thumbnail_id( $race_id ) && $lines() === $asked, 'zauzeta brava, podaci dobavljača se ne mijenjaju: 15-minutna provjera sama objavljuje proizvod s fotografijom', $busy . ' → ' . r217_state( 'F00008' ) );

// ------------------------------------------------------------------ rule off; existing products

// The rule off: a new product is published at once, before its photo (as before 2.1.7).
Settings::save( array( 'skip_no_image' => false ) + Settings::get() );
$GLOBALS['r217_extra'][] = array( 'sifra' => 'F09999', 'naziv' => 'Novi bez pravila', 'grupa' => 'Prva', 'vpc' => '15', 'kolicina' => '5', 'slika' => R217_Q . 'f9999.jpg', 'opis' => 'Opis' );
r217_feed();
r217_photo( 'f9999.jpg', 9999, 'img-q' );
r217_status( 'f9999.jpg', 503, 'img-q' );
r217_sync();
r10_check( 'publish' === r217_status_of( 'F09999' ) && '' === ( r217_link( 'F09999' )['hidden'] ?? '-' ), 'pravilo isključeno: novi proizvod objavljen odmah, prije fotografije (kao prije)', r217_state( 'F09999' ) );

Settings::save( array( 'skip_no_image' => true ) + Settings::get() );
r217_sync();
r217_media();
r10_check( 'publish' === r217_status_of( 'F09999' ), 'pravilo ponovno uključeno: objavljen proizvod bez fotografije se ne skriva', r217_state( 'F09999' ) );

// ------------------------------------------------------------------ schema 28 on this shop

$snap = static function () use ( $wpdb ): array {
	return array(
		'posts'   => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT ID, post_status, post_modified_gmt FROM {$wpdb->posts} WHERE post_type IN ('product', 'attachment') ORDER BY ID", ARRAY_N ) ) ),
		'meta'    => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_thumbnail_id', '_stock', '_stock_status', '_price', '_product_image_gallery') ORDER BY post_id, meta_key", ARRAY_N ) ) ),
		'links'   => md5( (string) wp_json_encode( $wpdb->get_results( 'SELECT sku, hash, offer_hash, hidden, hidden_status, images, images_at FROM ' . Schema::products() . ' ORDER BY supplier, sku', ARRAY_N ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		'actions' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} WHERE status = 'pending' AND hook LIKE 'cbc\\_%'" ),
		'rewrite' => get_option( 'cbc_rewrite_' . R217_P ),
		'calls'   => count( (array) file( R10_DIR . '/requests.log' ) ),
	);
};
$before = $snap();
$wpdb->query( 'ALTER TABLE ' . Schema::products() . ' DROP INDEX images_due, DROP COLUMN images_rank' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
update_option( 'cbc_db_version', 27 );
$t0 = microtime( true );
Schema::install();
$took  = microtime( true ) - $t0;
$after = $snap();
$wrong = 0;

foreach ( $wpdb->get_results( 'SELECT images, hidden, images_rank FROM ' . Schema::products() ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wrong += (int) ( Media_Queue::rank( $row->images, (string) $row->hidden ) !== (int) $row->images_rank );
}
r10_check(
	28 === (int) get_option( 'cbc_db_version' ) && $before === $after && 0 === $wrong,
	'nadogradnja 27 → 28: samo rang reda; proizvodi, fotografije, veze, hashevi, poslovi i zahtjevi nepromijenjeni',
	wp_json_encode( array( 'ver' => get_option( 'cbc_db_version' ), 's' => round( $took, 2 ), 'wrong_rank' => $wrong, 'diff' => array_keys( array_diff_assoc( array_map( 'strval', $before ), array_map( 'strval', $after ) ) ) ) )
);

r10_summary();
