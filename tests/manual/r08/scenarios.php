<?php
/**
 * R08 behaviour in the sandbox: a configuration saved in another request during an import (the rest is
 * written with it, nothing after it with the old one), the repricer, two suppliers sharing EANs, variations,
 * local orders, manual edits and field locks, photo deletion only when nothing else can show the photo,
 * and the shared call regulator on 502/503/504 without Retry-After (no request leaves the process).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Config;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => false, 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );

const R08_A = 'c00000802';
const R08_C = 'c00000803';
const R08_V = 'c00000804';
const R08_P = 'c00000805';

global $wpdb;

/** Runs the queued actions of a hook. */
function r08_hook( string $hook, int $guard = 200 ): int {
	$ran = 0;

	while ( $ran < $guard ) {
		$ids = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r08' );
		++$ran;
	}

	return $ran;
}

/** Price ÷ cost of each linked product of the supplier, by SKU. */
function r08_ratios( string $supplier ): array {
	global $wpdb;

	$out = array();

	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND product_id > 0 ORDER BY sku", $supplier ) ) as $row ) {
		$price             = (float) get_post_meta( (int) $row->product_id, '_regular_price', true );
		$out[ $row->sku ] = (float) $row->cost > 0 ? $price / (float) $row->cost : 0.0;
	}

	return $out;
}

// ------------------------------------------------- a configuration saved during the import

// Own SKUs and EANs: the measured supplier of the same sandbox has R08-… with r08_ean( 1 … 1000 ).
$a_items  = array();
$a_offers = array();

for ( $i = 1; $i <= 300; $i++ ) {
	$a_items[ $i ]  = array( 'sifra' => sprintf( 'A08-%05d', $i ), 'ean' => r08_ean( 10000 + $i ), 'slika' => '' ) + r08_item( $i );
	$a_offers[ $i ] = array( 'sifra' => sprintf( 'A08-%05d', $i ) ) + r08_offer( $i );
}

Margins::save( R08_A, array( 'pricing' => array( 'margin' => 10 ) ) );
r08_files( 'a.csv', 'a-cijene.csv', $a_items, $a_offers, 300 );
$made = 0;
$cut  = 0;
add_action(
	'woocommerce_new_product',
	static function () use ( &$made, &$cut ): void {
		global $wpdb;

		if ( 120 !== ++$made || $cut ) {
			return;
		}

		// Another request saves a margin of 80 % for this supplier: straight in the table, this process
		// keeps its cached copy (as a queue runner does).
		$cut = $made;
		$GLOBALS['r08_rev_cut'] = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Config::OPTION ) );
		$all = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_margins'" ) );
		$all[ R08_A ]['pricing']['margin'] = 80.0;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'cbc_margins'", maybe_serialize( $all ) ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", Config::OPTION ) );
	}
);
$answer = r10_connect( R08_A, 'R08 konfiguracija', 'a.csv', 'a-cijene.csv', null, array( 'opis' => 'description', 'ean' => 'global_unique_id' ) );
$ratios = r08_ratios( R08_A );
$low    = min( $ratios );
$high   = max( $ratios );
$old    = count( array_filter( $ratios, static fn ( $r ) => $r < ( $low + $high ) / 2 ) );
$state  = Import::get( R08_A );
r10_check( ! isset( $answer['error'] ) && 300 === count( $ratios ) && 'done' === ( $state['status'] ?? '' ), 'konfiguracija: uvoz 300 proizvoda završen unatoč promjeni usred posla', ( $state['status'] ?? '?' ) . ', ' . count( $ratios ) );
// The 120th was being saved when the margin changed: it is written again with the new one (R08b).
r10_check( 120 === $cut && 119 === $old && $high / $low > 1.5, 'konfiguracija: nijedan proizvod u upisu ni nakon promjene nije upisan sa starom maržom', sprintf( 'prije promjene %d, sa starom maržom %d, omjer %.2f–%.2f', $cut, $old, $low, $high ) );
r10_check( Config::now() === (int) ( $GLOBALS['r08_rev_cut'] ?? -1 ) && 300 === r08_linked( R08_A ), 'konfiguracija: bez duplikata, uvoz sam ne pomiče reviziju', 'revizija ' . Config::now() . ', pri promjeni ' . ( $GLOBALS['r08_rev_cut'] ?? '-' ) );

// The margin save also starts the repricer (here by hand, as Margins::save + Repricer::start in admin).
Config::refresh();
Repricer::start();
r08_hook( Repricer::HOOK );
$ratios = r08_ratios( R08_A );
$spread = max( $ratios ) / max( 0.0001, min( $ratios ) );
r10_check( $spread < 1.1 && min( $ratios ) > 1.5, 'konfiguracija: cjenik marži nakon spremanja dovršava i ranije upisane', sprintf( 'omjer %.2f–%.2f', min( $ratios ), max( $ratios ) ) );

// A setting saved during the repricer: the rest follows it (Config::sync in its loop).
remove_all_actions( 'woocommerce_new_product' );
$rev = Config::now();
Margins::save( R08_A, array( 'pricing' => array( 'margin' => 20 ) ) );
r10_check( Config::now() === $rev + 1, 'konfiguracija: spremanje marži pomiče reviziju (update_option kuka)', (string) Config::now() );
$seen = 0;
add_action(
	'woocommerce_update_product',
	static function () use ( &$seen ): void {
		global $wpdb;

		if ( 50 === ++$seen ) {
			$all = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_margins'" ) );
			$all[ R08_A ]['pricing']['margin'] = 40.0;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'cbc_margins'", maybe_serialize( $all ) ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", Config::OPTION ) );
		}
	}
);
Repricer::start();
r08_hook( Repricer::HOOK );
remove_all_actions( 'woocommerce_update_product' );
$ratios = array_values( r08_ratios( R08_A ) );
$late   = array_slice( $ratios, 60 );
r10_check( $seen >= 50 && max( $late ) / max( 0.0001, min( $late ) ) < 1.1 && min( $late ) > 1.3, 'konfiguracija: cjenik marži nastavlja s novom maržom spremljenom usred posla', sprintf( 'spremanja %d, kasniji omjer %.2f–%.2f', $seen, min( $late ), max( $late ) ) );
Margins::save( R08_A, array( 'pricing' => array( 'margin' => 40 ) ) );
Config::refresh();

// ------------------------------------------------- two suppliers, the same EANs

$items  = array();
$offers = array();
$rows_c = array();

for ( $i = 1; $i <= 70; $i++ ) {
	$item          = r08_item( $i );
	$item['sifra'] = sprintf( 'C08-%05d', $i );
	$item['ean']   = r08_ean( $i <= 50 ? 10000 + $i : 12000 + $i ); // The first 50 are supplier A's.
	$item['slika'] = '';
	$rows_c[]      = $item;
	$offers[]      = array( 'sifra' => $item['sifra'], 'vpc' => number_format( 10 + $i, 2, '.', '' ), 'kolicina' => '9' );
}

r10_csv( 'c.csv', $rows_c );
r10_csv( 'c-cijene.csv', $offers );
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status <> 'trash'" );
$answer = r10_connect( R08_C, 'R08 isti EAN', 'c.csv', 'c-cijene.csv', null, array( 'ean' => 'global_unique_id' ) );
$after  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status <> 'trash'" );
$shared = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products c JOIN {$wpdb->prefix}cbc_products a ON a.product_id = c.product_id AND a.supplier = %s WHERE c.supplier = %s", R08_A, R08_C ) );
$p      = r08_product( R08_C, 'C08-00007' );
$link   = $wpdb->get_row( $wpdb->prepare( "SELECT cost, winner FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = 'C08-00007'", R08_C ) );
r10_check( ! isset( $answer['error'] ) && 20 === $after - $before && 50 === $shared, 'više dobavljača: 50 istih EAN-ova na postojećim proizvodima, 20 novih, bez duplikata', sprintf( 'novih %d, zajedničkih %d', $after - $before, $shared ) );
r10_check( null !== $p && 1 === (int) $link->winner && $p->get_regular_price() === (string) ConnectByCode\Pricing\Calculator::price( (float) $link->cost, Margins::pricing( R08_C, array(), '', 'C08-00007' ) ), 'više dobavljača: pobjednik je jeftinija ponuda, cijena po njegovim maržama', $p ? $p->get_regular_price() : '-' );

// ------------------------------------------------- variations

$rows = array();

for ( $g = 1; $g <= 20; $g++ ) {
	$rows[] = array( 'sifra' => "V08-{$g}", 'naziv' => "Majica {$g}", 'grupa' => 'Odjeća', 'vpc' => '20', 'kolicina' => '5', 'roditelj' => '', 'boja' => '' );

	foreach ( array( 'Crvena', 'Plava', 'Zelena' ) as $color ) {
		$rows[] = array( 'sifra' => "V08-{$g}-{$color}", 'naziv' => "Majica {$g} {$color}", 'grupa' => 'Odjeća', 'vpc' => (string) ( 20 + $g ), 'kolicina' => '3', 'roditelj' => "V08-{$g}", 'boja' => $color );
	}
}

r10_csv( 'v.csv', $rows );
$m      = r08_start();
$answer = r10_connect( R08_V, 'R08 varijacije', 'v.csv', '', null, array(), array( 'variations' => array( 'parent' => 'roditelj', 'attributes' => array( 'boja' => '' ) ) ) );
$first  = r08_stop( $m );
$v      = r08_product( R08_V, 'V08-3-Plava' );
r10_check( ! isset( $answer['error'] ) && null !== $v && 'variation' === $v->get_type(), 'varijacije: 20 roditelja × 3 varijacije', r08_text( $first ) );

$m = r08_start();
r10_refresh( R08_V );
r10_sync( R08_V );
$same = r08_stop( $m );
r10_check( 0 === $same['saves'], 'varijacije: sinkronizacija bez promjena ne sprema ništa', r08_text( $same ) );

$rows[ 10 ]['vpc'] = '99';
r10_csv( 'v.csv', $rows );
$m = r08_start();
r10_refresh( R08_V );
r10_sync( R08_V );
$one = r08_stop( $m );
r10_check( $one['saves'] >= 1 && $one['saves'] <= 3, 'varijacije: jedna promijenjena cijena varijacije, najviše 3 spremanja (varijacija i roditelj)', r08_text( $one ) );

// ------------------------------------------------- local orders, manual edits, locks, photos

/** A photo of its own content (never the same bytes as another test's photo). */
$photo = static function ( string $name, int $seed ): void {
	wp_mkdir_p( R10_DIR . '/photos/img-r08.cbc-r10.invalid' );
	$image = imagecreatetruecolor( 300, 300 );
	imagefilledrectangle( $image, 0, 0, 299, 299, imagecolorallocate( $image, ( 37 * $seed ) % 256, ( 91 * $seed ) % 256, ( 53 * $seed ) % 256 ) );
	imagestring( $image, 5, 20, 20, 'R08 ' . $name, imagecolorallocate( $image, 255, 255, 255 ) );
	imagejpeg( $image, R10_DIR . '/photos/img-r08.cbc-r10.invalid/' . $name, 85 );
	imagedestroy( $image );
};

for ( $i = 1; $i <= 6; $i++ ) {
	$photo( "q{$i}.jpg", 100 + $i );
	$photo( "novo{$i}.jpg", 200 + $i );
}
/** Supplier P's rows: own SKUs and EANs (not shared with the other suppliers of this test). */
$p_item  = static fn ( int $i, int $edit = 0 ): array => array( 'sifra' => sprintf( 'P08-%05d', $i ), 'ean' => r08_ean( 7000 + $i ), 'slika' => R08_IMG . "q{$i}.jpg" ) + r08_item( $i, $edit );
$p_offer = static fn ( int $i, float $add = 0.0, int $stock = -1 ): array => array( 'sifra' => sprintf( 'P08-%05d', $i ) ) + r08_offer( $i, $add, $stock );
$p_items  = array();
$p_offers = array();

for ( $i = 1; $i <= 6; $i++ ) {
	$p_items[ $i ]  = $p_item( $i );
	$p_offers[ $i ] = $p_offer( $i );
}

r08_files( 'p.csv', 'p-cijene.csv', $p_items, $p_offers, 6 );
$answer = r10_connect( R08_P, 'R08 zaštita', 'p.csv', 'p-cijene.csv', null, array( 'opis' => 'description', 'slika' => 'images' ) );
r08_media();
$order_p  = r08_product( R08_P, 'P08-00001' );
$manual_p = r08_product( R08_P, 'P08-00002' );
$lock_p   = r08_product( R08_P, 'P08-00003' );
$only_p   = r08_product( R08_P, 'P08-00004' );

// A local order of 2 pieces, a manual title, a locked product and a prices-only product.
$order = wc_create_order();
$order->add_product( $order_p, 2 );
$order->calculate_totals();
$order->update_status( 'processing' );
wc_reduce_stock_levels( $order->get_id() );
$stock_after_order = (int) r08_product( R08_P, 'P08-00001' )->get_stock_quantity();
$manual_p->set_name( 'Ručni naziv trgovca' );
$manual_p->save();
$lock_p->update_meta_data( Product_Writer::LOCKED, 'yes' );
$lock_p->save();
$only_p->update_meta_data( Product_Writer::PRICES_ONLY, 'yes' );
$only_p->save();
$lock_price = $lock_p->get_regular_price();

// A page shows photo 5's attachment; photo 6's is only on its product.
$photo5 = (int) r08_product( R08_P, 'P08-00005' )->get_image_id();
$photo6 = (int) r08_product( R08_P, 'P08-00006' )->get_image_id();
wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'R08 stranica', 'post_content' => '<img class="wp-image-' . $photo5 . '" src="' . wp_get_attachment_url( $photo5 ) . '">' ) );

// Unchanged supplier data: nothing of the shop's changes moves.
r10_refresh( R08_P );
r10_sync( R08_P );
r10_check( $stock_after_order === (int) r08_product( R08_P, 'P08-00001' )->get_stock_quantity() && $stock_after_order === (int) r08_offer( 1 )['kolicina'] - 2, 'lokalna narudžba: prodane količine ostaju dok dobavljač ne promijeni zalihu', 'zaliha ' . $stock_after_order );
r10_check( 'Ručni naziv trgovca' === r08_product( R08_P, 'P08-00002' )->get_name(), 'ručna izmjena: naziv trgovca ostaje dok se podaci dobavljača ne promijene' );

// The supplier changes names, prices and photos 3–6 (new photo files).
$items  = array();
$offers = array();

foreach ( array( 3, 4, 5, 6 ) as $i ) {
	$items[ $i ]          = $p_item( $i, 9 );
	$items[ $i ]['slika'] = R08_IMG . 'novo' . $i . '.jpg';
	$offers[ $i ]         = $p_offer( $i, 5 );
}

$offers[1] = $p_offer( 1, 0, 40 );
r08_files( 'p.csv', 'p-cijene.csv', $items + $p_items, $offers + $p_offers, 6 );
r10_refresh( R08_P );
r10_sync( R08_P );
r08_media();
$lock_now = r08_product( R08_P, 'P08-00003' );
$only_now = r08_product( R08_P, 'P08-00004' );
r10_check( 40 === (int) r08_product( R08_P, 'P08-00001' )->get_stock_quantity(), 'lokalna narudžba: nova zaliha dobavljača se upisuje' );
r10_check( $lock_price === $lock_now->get_regular_price() && str_contains( $lock_now->get_name(), 'R08 3' ) && ! str_contains( $lock_now->get_name(), 'v9' ), 'zaključan proizvod: ni naziv ni cijena se ne mijenjaju', $lock_now->get_name() . ' ' . $lock_now->get_regular_price() );
r10_check( ! str_contains( $only_now->get_name(), 'v9' ) && $only_now->get_regular_price() !== $only_p->get_regular_price(), 'samo cijena i zaliha: naziv ostaje, cijena se mijenja', $only_now->get_name() . ' ' . $only_now->get_regular_price() );
r10_check( null !== get_post( $photo5 ) && (int) r08_product( R08_P, 'P08-00005' )->get_image_id() !== $photo5, 'fotografije: zamijenjena fotografija koju prikazuje stranica ostaje u medijateci' );
r10_check( null === get_post( $photo6 ) && (int) r08_product( R08_P, 'P08-00006' )->get_image_id() > 0, 'fotografije: zamijenjena fotografija koju ništa drugo ne koristi se uklanja' );

// ------------------------------------------------- shared regulator: 502/503/504 without Retry-After

$call = Calls::call( 'r08test', array( 'url' => 'https://r08.invalid/' ), 'Item', 0 );
$hit  = static function ( int $status, string $after = '' ) use ( $call ) {
	try {
		return Calls::run(
			$call,
			static function () use ( $status, $after ): string {
				Calls::observe( $status, 0, $after );

				return 'answer';
			}
		);
	} catch ( Retry_Later $wait ) {
		return 'wait';
	}
};

$first = $hit( 503 );
$r     = Db::row( 'SELECT status, failures, allowed_at FROM {calls} WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
$wait  = (int) ( $r['allowed_at'] ?? 0 ) - time();
r10_check( 'answer' === $first && 'failed' === ( $r['status'] ?? '' ) && 1 === (int) ( $r['failures'] ?? 0 ) && $wait >= 29 && $wait <= 61, 'regulator: 503 bez Retry-After je privremena greška (backoff 30 s + slučajno do 30 s, R13)', wp_json_encode( $r ) . ' čekanje ' . $wait );
r10_check( 'wait' === $hit( 200 ), 'regulator: sljedeći poziv čeka backoff, bez zahtjeva' );
Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
$hit( 504 );
$r = Db::row( 'SELECT failures, allowed_at FROM {calls} WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
r10_check( 2 === (int) $r['failures'] && (int) $r['allowed_at'] - time() >= 45, 'regulator: druga privremena greška (504) udvostručuje čekanje', (string) ( (int) $r['allowed_at'] - time() ) );
Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
$hit( 503, '600' );
$r = Db::row( 'SELECT status, allowed_at FROM {calls} WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
r10_check( 'throttled' === $r['status'] && (int) $r['allowed_at'] - time() >= 590, 'regulator: 503 s Retry-After drži poziv koliko dobavljač traži', (string) ( (int) $r['allowed_at'] - time() ) );
Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
$hit( 200 );
$r = Db::row( 'SELECT status, failures FROM {calls} WHERE supplier = ? AND method = ?', array( 'r08test', 'Item' ) );
r10_check( 'ok' === $r['status'] && 0 === (int) $r['failures'], 'regulator: uspješan odgovor briše brojač grešaka' );
$every = Calls::call( 'r08test', array( 'url' => 'https://r08.invalid/' ), 'Slow', 900 );
$run   = static function ( int $status ) use ( $every ) {
	try {
		return Calls::run( $every, static function () use ( $status ): string { Calls::observe( $status ); return 'answer'; } );
	} catch ( Retry_Later $wait ) {
		return 'wait';
	}
};
$run( 503 );
Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE supplier = ? AND method = ?', array( 'r08test', 'Slow' ) );
r10_check( 'wait' === $run( 200 ), 'regulator: minimalni razmak dobavljača (15 min) vrijedi i nakon isteka backoffa' );
r10_summary();
