<?php
/**
 * 2.1.7 phase A on a Quick Connect supplier (MICROLINE, copies of the files a shop downloaded; the supplier is
 * never called), in the isolated WordPress of korak-r217a.sh:
 * - nothing is locked: a save without name, price or SKU is accepted; new products then wait, those in the
 *   shop are updated;
 * - the price comes only from a field the price list pass reads (no stale mapping is saved);
 * - the mapping of an existing connection gives the same items as before (no woo_sku, no rewrite);
 * - the shop's SKU from another field: new products take it, products in the shop keep theirs until an
 *   administrator confirms it after the review; collisions keep their SKU; links stay on the supplier's key.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Api\Catalog as Hub_Catalog;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Sku_Apply;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

const R217_API = '/Microline.Screen.Report_Microline.Screen.Report.';
define( 'R217_CHOICE', array( 'ad', 'ad.100', 'ad.657', '3dt', '3dt.1102', 'alat' ) );

file_put_contents( R10_FEEDS . '/probe.xml', '<?xml version="1.0" encoding="utf-8"?><warning>Artikl ne postoji.</warning>' );

// The shop's rules for the test: photos are not mapped here, so a product without one is still made.
$r217_rules                  = (array) get_option( 'cbc_settings', array() );
$r217_rules['skip_no_image'] = false;
update_option( 'cbc_settings', $r217_rules );

r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'www.microline.hr' !== $host || ! str_starts_with( $path, R217_API ) ) {
			return array( 'refused', '' );
		}

		$report = substr( $path, strlen( R217_API ), -5 );

		if ( in_array( $report, array( 'ItemListAndData', 'PriceList' ), true ) ) {
			return array( 'api:' . $report, R10_FEEDS . '/microline-' . $report . '.xml' );
		}

		if ( 'ItemData' === $report && 'cbc-provjera-prijave' === ( $query['itemKey'] ?? '' ) ) {
			return array( 'api:ItemData', R10_FEEDS . '/probe.xml' );
		}

		return array( 'api:' . $report . '(artikl)', '' );
	},
	static fn(): bool => false
);

/** The hub's settings call as the wizard sends it (through Suppliers\Catalog::save); the answer. */
function r217_save( array $fields, array $extra = array() ): array {
	return r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => R217_CHOICE, 'woo' => array(), 'fields' => $fields, 'intake' => array( 'create_new' => true, 'skip_no_stock' => true, 'import_on_request' => false ) ) + $extra );
}

/** Items the shop's import gets for the choice. */
function r217_items(): array {
	$out   = array();
	$after = '';

	do {
		$page  = r10_call( 'GET', '/v1/connections/microline/products?limit=500' . ( '' !== $after ? '&after=' . rawurlencode( $after ) : '' ) );
		$out   = array_merge( $out, (array) ( $page['items'] ?? array() ) );
		$after = (string) ( $page['next'] ?? '' );
	} while ( '' !== $after );

	return $out;
}

/** @return array<string, string> Link SKU => the product's SKU in the shop. */
function r217_skus( array $links ): array {
	wp_cache_flush();
	$out = array();

	foreach ( $links as $sku => $id ) {
		$p           = wc_get_product( $id );
		$out[ $sku ] = $p ? (string) $p->get_sku() : '';
	}

	return $out;
}

/** The wizard's "Spremi" (Wizard::save()) as $user sends it; the JSON answer. */
function r217_wizard( int $user, array $fields, bool $apply ): array {
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', static fn () => static function (): void {
		throw new RuntimeException( 'r217-die' );
	} );

	if ( ! has_action( 'wp_ajax_cbc_save_supplier' ) ) {
		( new ConnectByCode\Admin\Wizard() )->register();
	}

	wp_set_current_user( $user );
	$_POST    = array(
		'action'       => 'cbc_save_supplier',
		'cbc_supplier' => 'microline',
		'nonce'        => wp_create_nonce( ConnectByCode\Admin\Wizard::NONCE ),
		'settings'     => wp_slash( (string) wp_json_encode( array( 'categories' => R217_CHOICE, 'woo' => array(), 'fields' => $fields, 'margins' => array() ) + ( $apply ? array( 'sku_apply' => true ) : array() ) ) ),
	);
	$_REQUEST = $_POST;
	ob_start();

	try {
		do_action( 'wp_ajax_cbc_save_supplier' );
	} catch ( RuntimeException $done ) {
		unset( $done );
	}

	$_POST = $_REQUEST = array();

	return (array) json_decode( (string) ob_get_clean(), true );
}

/** The SKU job's steps (Import\Sku_Apply) as Action Scheduler would run them. */
function r217_sku_apply(): int {
	$steps = 0;

	for ( $i = 0; $i < 100; $i++ ) {
		$actions = as_get_scheduled_actions( array( 'hook' => Sku_Apply::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'ids' );

		if ( array() === $actions ) {
			break;
		}

		$action = ActionScheduler::store()->fetch_action( (int) $actions[0] );
		ActionScheduler::store()->mark_complete( (int) $actions[0] );
		Sku_Apply::run( ...array_values( $action->get_args() ) );
		++$steps;
	}

	return $steps;
}

function r217_full_import(): void {
	Import::request_rewrite( 'microline' );
	Import::start( 'microline' );
	r10_imports();
}

// --- 1. Connection and catalog from the copies; the shop's mapping without photos and details. ---
$real = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
r10_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => array( 'access' => 'login', 'customer_key' => 'R217SANDBOX', 'password' => 'sandbox-r217' ) ) );
r10_jobs();

if ( 'ready' !== ( r10_call( 'GET', '/v1/connections/microline/catalog' )['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/microline/catalog' );
	r10_jobs();
}

$view = r10_call( 'GET', '/v1/connections/microline/catalog' );
$base = array_merge( r15_restock_fields( (array) $real['fields'] ), array( 'image' => '', 'specs' => '' ) );
r10_stored_fields( 'microline', $base ); // The shop's mapping as stored before 2.1.8.
$rec  = array_column( (array) ( $view['fields'] ?? array() ), 'recommended', 'key' );
r10_check( 'ready' === r10_catalog( 'microline' )['status'] && 'sku' === ( $rec['sku'] ?? '' ) && 'regular_price' === ( $rec['price'] ?? '' ) && 'sku' === ( $view['identity'] ?? '' ) && array( 'price', 'retail_price' ) === ( $view['price_keys'] ?? null ), 'katalog: preporuka po polju (Vrati preporučeno), identitet i polja cijene u odgovoru čarobnjaka', wp_json_encode( array( $rec['sku'] ?? null, $rec['price'] ?? null, $view['identity'] ?? null, $view['price_keys'] ?? null ) ) );

Sources::save( 'microline', array( 'label' => 'MICROLINE', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R217_CHOICE ), 'catalog_categories' => 0, 'saved_at' => time(), 'import_quantity' => false ) );

// --- 2. Nothing locked: without name, price or SKU the save is accepted and nothing new is made. ---
foreach ( array( 'name' => 'naziv', 'price' => 'cijena', 'sku' => 'SKU' ) as $key => $what ) {
	$fields         = $base;
	$fields[ $key ] = '';
	r10_stored_fields( 'microline', $base ); // A merged key mapped again after "Ne uvozi" is a new mapping (2.1.8).
	$answer         = r217_save( $fields );
	r10_jobs();
	r217_full_import();
	r10_check( ! isset( $answer['error'] ) && 0 === count( r15_links( 'microline' ) ), "bez mapiranja: $what — spremljeno, novi proizvodi se ne stvaraju", (string) ( $answer['error'] ?? '' ) . ' veza s proizvodom: ' . count( r15_links( 'microline' ) ) );
}

r10_stored_fields( 'microline', $base );
$answer = r217_save( array_merge( $base, array( 'model' => 'regular_price', 'price' => '' ) ) );
r10_check( str_contains( (string) ( $answer['error'] ?? '' ), 'Nabavna cijena' ), 'cijena iz polja koje cjenik ne osvježava se ne sprema (2.1.8)', wp_json_encode( $answer ) );

// --- 3. The shop's mapping: import; the items are as before 2.1.7 (no woo_sku, so no hash changes). ---
r10_stored_fields( 'microline', $base );
$answer = r217_save( $base );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $base, array() );
r217_full_import();
$links = r15_links( 'microline' );
ksort( $links, SORT_STRING );
$items = r217_items();
$extra = array_filter( $items, static fn( $i ) => array_key_exists( 'woo_sku', (array) $i ) || array_key_exists( 'sku_apply', (array) $i ) );
$skus  = r217_skus( $links );
r10_check( ! isset( $answer['error'] ) && count( $links ) > 10 && array() === $extra && array_keys( $skus ) === array_values( $skus ), 'postojeće mapiranje: proizvodi stvoreni, SKU = šifra dobavljača, stavke bez novih ključeva (hash isti kao 2.1.6)', count( $links ) . ' proizvoda, stavki s woo_sku ' . count( $extra ) . ' razlike ' . wp_json_encode( array_slice( array_diff_assoc( $skus, array_combine( array_keys( $skus ), array_keys( $skus ) ) ), 0, 3 ) ) );

// Price 0 / missing: never made (a new product needs a valid price).
$rows    = r15_catalog_rows( 'microline' );
$no_cost = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R217_CHOICE, true ) && (int) $r['available'] > 0 && ! ( (float) $r['price'] > 0 ) );
r10_check( array() === array_intersect_key( $links, $no_cost ), 'dostupan proizvod bez valjane cijene se ne stvara', count( $no_cost ) . ' takvih u odabiru' );

// --- 4. SKU from part_no: review, then new products, products in the shop keep theirs. ---
$part = array();

foreach ( $rows as $sku => $row ) {
	$part[ $sku ] = trim( (string) ( json_decode( (string) $row['content'], true )['part_no'] ?? '' ) );
}

$ids     = array_values( $links );
$keys    = array_keys( $links );
$victim  = $keys[0];
$blocker = $keys[1];
// Another product of the shop holds the part number of $blocker: that one must keep its SKU.
$shop = new WC_Product_Simple();
$shop->set_name( 'Proizvod trgovine' );
$shop->set_sku( $part[ $blocker ] );
$shop->save();

$review = Hub_Catalog::sku_review( 'microline', 'part_no' );
$filled = count( array_filter( array_intersect_key( $part, $links ), 'strlen' ) );
r10_check( count( $links ) === $review['linked'] && $review['collide'] >= 1 && $review['change'] + $review['collide'] + $review['empty'] + $review['same'] + $review['missing'] === $review['linked'] && $review['complete'] && $filled === $review['change'] + $review['collide'] + $review['same'], 'pregled SKU-a (samo čitanje): broji promjene, sudare, prazne; zbroj = proizvodi u trgovini', wp_json_encode( array_diff_key( $review, array( 'examples' => 1 ) ) ) );

$sku_map           = $base;
$sku_map['sku']    = '';
$sku_map['part_no'] = 'sku';
$answer            = r217_save( $sku_map );
r10_jobs();
$stored = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );
Import::request_rewrite( 'microline' );
r217_full_import();
$now = r217_skus( $links );
r10_check( ! isset( $answer['error'] ) && ! isset( $stored['sku_apply'] ) && $now === $skus, 'SKU iz part_no bez potvrde: proizvodi u trgovini zadržavaju SKU nakon punog prepisivanja', wp_json_encode( array_slice( array_diff_assoc( $now, $skus ), 0, 3 ) ) );

// A product made now takes the new SKU; its link stays on the supplier's key.
wp_delete_post( $links[ $victim ], true );
$GLOBALS['wpdb']->delete( Schema::products(), array( 'supplier' => 'microline', 'sku' => $victim ) ); // phpcs:ignore WordPress.DB
Import::note_choice( 'microline' ); // The next change run walks the whole SKU list (as after a changed choice).
Import::start( 'microline' );
r10_imports();
$again = r15_links( 'microline' );
$made  = isset( $again[ $victim ] ) ? wc_get_product( $again[ $victim ] ) : null;
r10_check( null !== $made && $part[ $victim ] === $made->get_sku() && 'microline|' . $victim === (string) $made->get_meta( Product_Writer::ORIGIN ) && count( $again ) === count( $links ), 'novi proizvod: SKU iz part_no, veza i podrijetlo na šifri dobavljača, bez duplikata', ( $made ? $made->get_sku() . ' ' . $made->get_meta( Product_Writer::ORIGIN ) : '-' ) . ' / ' . $part[ $victim ] . ' veze ' . count( $again ) . '/' . count( $links ) );
$links = $again;

// --- 5. The administrator confirms: only SKUs move (Sku_Apply), collisions keep theirs and are logged. ---
$log    = r10_log_last();
$answer = r217_save( $sku_map, array( 'sku_apply' => true ) );
r10_jobs();
$stored = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );

// A collision that appears after the review and the confirmation: checked again when the SKU is written.
$late       = (string) current( array_filter( array_slice( $keys, 2 ), static fn( $sku ) => '' !== $part[ $sku ] && $part[ $sku ] !== $now[ $sku ] ) );
$late_owner = new WC_Product_Simple();
$late_owner->set_name( 'Proizvod trgovine nakon pregleda' );
$late_owner->set_sku( $part[ $late ] );
$late_owner->save();

// What the SKU job must not touch: content of every linked product, the rows' hashes, no rewrite.
$before = array();

foreach ( $links as $sku => $id ) {
	$product        = wc_get_product( $id );
	$before[ $sku ] = array( $product->get_name(), $product->get_description(), $product->get_short_description(), $product->get_image_id(), $product->get_gallery_image_ids(), $product->get_category_ids(), $product->get_regular_price(), $product->get_stock_status() );
}

$hashes = $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT sku, hash FROM ' . Schema::products() . ' WHERE supplier = %s', 'microline' ), OBJECT_K ); // phpcs:ignore WordPress.DB
delete_option( 'cbc_rewrite_microline' );
Sku_Apply::start( 'microline' );
$steps = r217_sku_apply();
$now   = r217_skus( $links );
$same  = true;

foreach ( $links as $sku => $id ) {
	wp_cache_delete( $id, 'posts' );
	$product = wc_get_product( $id );
	$same    = $same && array( $product->get_name(), $product->get_description(), $product->get_short_description(), $product->get_image_id(), $product->get_gallery_image_ids(), $product->get_category_ids(), $product->get_regular_price(), $product->get_stock_status() ) === $before[ $sku ];
}

$rehash = $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT sku, hash FROM ' . Schema::products() . ' WHERE supplier = %s', 'microline' ), OBJECT_K ); // phpcs:ignore WordPress.DB
r10_check( $steps > 0 && $same && wp_list_pluck( $rehash, 'hash' ) === wp_list_pluck( $hashes, 'hash' ) && ! Import::needs_rewrite( 'microline' ), 'potvrda SKU-a: mijenja se samo SKU (naziv, opisi, fotografije, kategorije, cijena, zaliha i hash isti; bez prepisivanja)', "koraka $steps, sadržaj isti " . wp_json_encode( $same ) );
r10_check( $late === $now[ $late ], 'sudar nastao nakon pregleda: provjeren pri upisu, SKU ostaje stari', $now[ $late ] );
unset( $now[ $late ] );
$moved = 0;
$wrong = array();

foreach ( $now as $sku => $value ) {
	if ( $sku === $blocker ) {
		continue;
	}

	if ( '' !== $part[ $sku ] && $value === $part[ $sku ] ) {
		++$moved;
	} elseif ( '' !== $part[ $sku ] ) {
		$wrong[ $sku ] = $value;
	}
}

$events = array_column( r10_log( 'microline', $log ), 'event' );
r10_check( 'part_no' === ( $stored['sku_apply'] ?? '' ) && $moved > 0 && $blocker === $now[ $blocker ] && in_array( 'import.sku', $events, true ), 'potvrđeno: SKU proizvoda u trgovini = part_no; zauzeti SKU ostaje stari i zapisan je u log', "premješteno $moved, {$blocker} → {$now[ $blocker ]}, neočekivano " . wp_json_encode( array_slice( $wrong, 0, 3 ) ) );
r10_check( count( r15_links( 'microline' ) ) === count( $links ) && array_values( r15_links( 'microline' ) ) === array_values( $links ), 'iste veze i isti WooCommerce ID-evi (identitet ostaje šifra dobavljača)' );

// Confirmation stays only while SKU comes from the confirmed field.
$back  = $base;
$answer = r217_save( $back );
$stored = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );
r10_check( ! isset( $stored['sku_apply'] ), 'povratak na šifru dobavljača briše potvrdu (nova promjena traži novu potvrdu)' );

// --- 6. The wizard: only an administrator confirms new SKUs; the confirmation queues the full write. ---
$manager = wp_insert_user( array( 'user_login' => 'r217-voditelj', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
( new WP_User( $manager ) )->add_cap( ConnectByCode\Admin\Admin::CAPABILITY );
$answer  = r217_wizard( $manager, $sku_map, true );
$stored  = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );
r10_check( ! empty( $answer['success'] ) && ! isset( $stored['sku_apply'] ), 'čarobnjak: korisnik bez manage_options sprema mapiranje, potvrdu SKU-a ne', wp_json_encode( array( $answer['data']['message'] ?? '', $stored['sku_apply'] ?? null ) ) );

delete_option( 'cbc_rewrite_microline' );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
$answer = r217_wizard( (int) $admins[0]->ID, $sku_map, true );
$stored = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );
$queued = as_has_scheduled_action( Sku_Apply::HOOK, null, Import::GROUP );
r10_check( ! empty( $answer['success'] ) && 'part_no' === ( $stored['sku_apply'] ?? '' ) && $queued && ! Import::needs_rewrite( 'microline' ), 'čarobnjak: administrator potvrđuje; u red ide posao samo SKU-a, bez punog prepisivanja', wp_json_encode( array( $stored['sku_apply'] ?? null, $queued, Import::needs_rewrite( 'microline' ) ) ) );

r10_summary();
