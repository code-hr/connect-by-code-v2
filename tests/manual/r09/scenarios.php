<?php
/**
 * R09 scenarios in the sandbox after setup.php. Each price list is written as the hub's offers job writes
 * it (Offer_Writer) and announced as that job does (Import::offers_soon); the queued import steps run
 * here, so the counts are the WooCommerce work of exactly that pass.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Sync;

require __DIR__ . '/lib.php';

r09_count();

$ml   = r09_connection( 'microline' );
$asb  = r09_connection( 'asbis' );
$cost = static fn ( float $price ): float => round( $price * 1.15 * 1.25, 2 );
$near = static fn ( string $have, float $want ): bool => abs( (float) $have - $want ) < 0.011;
$now  = static fn (): int => (int) round( microtime( true ) * 1000000 );

/** The hub job's announcement of a new price list, $times over (a second job, a repeated step). */
$announce = static function ( string $supplier, int $times = 1 ): void {
	for ( $i = 0; $i < $times; $i++ ) {
		Import::offers_soon( $supplier );
	}
};

/** Every item of the supplier's catalog again (an overlapping page), from an earlier point than needed. */
$resend = static function ( string $supplier ): void {
	$since = Import::since( $supplier );
	update_option( 'cbc_since_' . $supplier, 1, false );
	delete_option( 'cbc_offers_since_' . $supplier );
	Import::start( $supplier, Import::OFFERS, true );
	update_option( 'cbc_since_' . $supplier, $since, false );
	r09_drain();
};

// --- 1. Price only, the trigger and the time to WooCommerce -------------------------------------------
$p2     = r09_product_id( 'microline', 'R09-002' );
$before = r09_state( $p2 );
r09_counted();

$written = r09_prices( $ml, array( 'R09-002' => array( 110.0, 12 ) ) );
$t0      = microtime( true );
$announce( 'microline', 3 );
$queued  = r09_pending( 'microline' );
$action  = 1 === count( $queued ) ? ActionScheduler::store()->fetch_action( (string) $queued[0] ) : null;

r09_check( 1 === $written && 1 === count( $queued ), 'cjenik odmah zakazuje jedan prolaz (3 obavijesti)', 'promijenjeno ' . $written . ', na čekanju ' . count( $queued ) );
r09_check( null !== $action && 5 === (int) $action->get_priority() && ( null === $action->get_schedule()->get_date() || $action->get_schedule()->get_date()->getTimestamp() <= time() ), 'prolaz cijena ima prioritet 5 i kreće odmah', null === $action ? '-' : 'prioritet ' . $action->get_priority() );

r09_drain();
$ms    = (int) round( ( microtime( true ) - $t0 ) * 1000 );
$after = r09_state( $p2 );
$n     = r09_counted();

r09_check( $near( $after['price'], $cost( 110.0 ) ) && $before['stock'] === $after['stock'], 'samo cijena: nova cijena, zaliha ista', $before['price'] . ' → ' . $after['price'] . ', zaliha ' . $after['stock'] );
r09_check( 1 === $n['save'] && 0 === $n['stock'], 'samo cijena: jedan upis proizvoda, bez upisa zalihe', r09_counts( $n ) );
r09_check( 'offers' === Import::get( 'microline' )['kind'] && 0 === Import::offers_due( 'microline' ), 'prolaz cijena završen, oznaka obrisana' );
echo 'TIME  od kraja upisa cjenika do WooCommercea: ' . $ms . " ms (red se izvodi odmah, bez čekanja pokretača)\n";

// --- 2. No change, with every item sent again -----------------------------------------------------------
r09_counted();
$resend( 'microline' );
$n = r09_counted();
r09_check( 0 === $n['load'] && 0 === $n['save'] && 0 === $n['stock'], 'bez promjena (svih 20 stavki ponovno): bez učitavanja i upisa', r09_counts( $n ) );
r09_check( 0 === r09_prices( $ml, array( 'R09-002' => array( 110.0, 12 ) ) ), 'isti cjenik ne mijenja katalog, pa ne zakazuje prolaz' );

// --- 3. Stock only ----------------------------------------------------------------------------------------
$p3     = r09_product_id( 'microline', 'R09-003' );
$before = r09_state( $p3 );
r09_counted();
r09_prices( $ml, array( 'R09-003' => array( 103.0, 7 ) ) );
$announce( 'microline' );
r09_drain();
$after = r09_state( $p3 );
$n     = r09_counted();
r09_check( '7' === $after['stock'] && $before['price'] === $after['price'], 'samo zaliha: 13 → 7, cijena ista', $before['stock'] . ' → ' . $after['stock'] );
r09_check( 1 === $n['save'] && 1 === $n['stock'], 'samo zaliha: jedan upis proizvoda', r09_counts( $n ) );

// --- 4. Older and newer price lists -----------------------------------------------------------------------
// 18:00 a catalog starts reading, 18:05 a price list arrives and is written, 18:15 the catalog's item
// reaches the shop with the 18:00 offer. The newer price stays.
$p4     = r09_product_id( 'microline', 'R09-004' );
$t1805  = $now();
$t1800  = $t1805 - 300 * 1000000;
r09_prices( $ml, array( 'R09-004' => array( 120.0, 30 ) ), $t1805 );
$announce( 'microline' );
r09_drain();
r09_check( $near( r09_state( $p4 )['price'], $cost( 120.0 ) ), 'noviji cjenik (18:05) upisan', r09_state( $p4 )['price'] );

r09_check( 0 === r09_prices( $ml, array( 'R09-004' => array( 130.0, 2 ) ), $t1800 ), 'katalog lokalnog Huba odbija stariji cjenik (18:00)' );

$writer = new Product_Writer( 'microline' );
$older  = $writer->offer(
	array(
		'sku'      => 'R09-004',
		'part'     => 'offer',
		'fields'   => array( 'regular_price' => 130.0 ),
		'stock'    => array( 'quantity' => 2, 'availability' => 1 ),
		'offer_at' => $t1800,
	)
);
r09_check( Product_Writer::UNCHANGED === $older && $near( r09_state( $p4 )['price'], $cost( 120.0 ) ) && '30' === r09_state( $p4 )['stock'], 'stariji prolaz cijena (18:00) ne prepisuje noviji u WooCommerceu', $older . ', ' . r09_state( $p4 )['price'] . ' / ' . r09_state( $p4 )['stock'] );

// The late catalog (files read at 18:00) is written by the hub first, with the item's new name: the shop
// gets the name the catalog has, and step 5 b) changes it back deterministically (no reliance on a change
// falling in the second of an earlier read).
$late = array();
for ( $i = 1; $i <= 20; $i++ ) {
	$late[] = r09_product( sprintf( 'R09-%03d', $i ), 100.0 + $i, 10 + $i, (string) ( 2000000000000 + $i ), 4 === $i ? 'R09 R09-004 novi naziv' : '' );
}
r09_catalog( $ml, $late, $t1800 );

$page = Hub_Client::request( 'GET', '/v1/connections/microline/products?limit=100', null, 20 );
$item = null;

foreach ( is_array( $page['items'] ?? null ) ? $page['items'] : array() as $candidate ) {
	if ( 'R09-004' === ( $candidate['sku'] ?? '' ) ) {
		$item = $candidate;
	}
}

if ( null === $item ) {
	r09_check( false, 'stavka kataloga R09-004 iz lokalnog Huba' );
} else {
	$item['fields']                  = (array) $item['fields'];
	$item['fields']['regular_price'] = 130.0;
	$item['stock']                   = array( 'quantity' => 2, 'availability' => 1 );
	$item['offer_at']                = $t1800;
	$writer->write( $item );
	$state = r09_state( $p4 );
	r09_check( 'R09 R09-004 novi naziv' === r09_title( $p4 ) && $near( $state['price'], $cost( 120.0 ) ) && '30' === $state['stock'], 'kasni katalog (18:15, ponuda 18:00): sadržaj upisan, cijena i zaliha od 18:05 ostaju', r09_title( $p4 ) . ', ' . $state['price'] . ' / ' . $state['stock'] );
}

$newer = $writer->offer(
	array(
		'sku'      => 'R09-004',
		'part'     => 'offer',
		'fields'   => array( 'regular_price' => 125.0 ),
		'stock'    => array( 'quantity' => 25, 'availability' => 1 ),
		'offer_at' => $now(),
	)
);
r09_check( Product_Writer::UPDATED === $newer && $near( r09_state( $p4 )['price'], $cost( 125.0 ) ), 'noviji prolaz (18:20) upisan', $newer . ', ' . r09_state( $p4 )['price'] );

// --- 5. Prices while a catalog is processed -----------------------------------------------------------
// a) The hub is writing a catalog of the supplier: the price list still reaches the shop.
$p5 = r09_product_id( 'microline', 'R09-005' );
Catalogs::writing( $ml, true );
r09_prices( $ml, array( 'R09-005' => array( 140.0, 15 ) ), 0, false );
$announce( 'microline' );
r09_drain();
Catalogs::writing( $ml, false );
r09_check( $near( r09_state( $p5 )['price'], $cost( 140.0 ) ), 'cijena se upisuje dok lokalni Hub piše katalog', r09_state( $p5 )['price'] );

// b) The shop's import of changes is queued (a long first import, a rewrite): a price list that arrives
//    goes first, inside that run, before its own pages; no second run is started.
$p1     = r09_product_id( 'microline', 'R09-001' );
$p19    = r09_product_id( 'microline', 'R09-019' );
$order  = array();
$record = static function ( $id ) use ( &$order ): void {
	$order[] = (int) $id;
};
add_action( 'woocommerce_update_product', $record );

$rows = array();
for ( $i = 1; $i <= 20; $i++ ) {
	$sku    = sprintf( 'R09-%03d', $i );
	$rows[] = r09_product( $sku, 100.0 + $i, 10 + $i, (string) ( 2000000000000 + $i ), 1 === $i ? 'R09 R09-001 katalog' : '' );
}

// The catalog's files were read an hour ago: every price written since stays, only the name is new.
sleep( 1 );
r09_catalog( $ml, $rows, $now() - 3600 * 1000000 );
Import::start( 'microline', Import::CHANGES, true );
$run = Import::get( 'microline' )['run'];
r09_prices( $ml, array( 'R09-019' => array( 90.0, 40 ) ) );
$announce( 'microline' );
$queued = r09_pending( 'microline' );
r09_counted();
r09_drain();
$state = Import::get( 'microline' );
remove_action( 'woocommerce_update_product', $record );
$at19 = array_search( $p19, $order, true );
$at1  = array_search( $p1, $order, true );
r09_check( 1 === count( $queued ) && $run === $state['run'] && 'changes' === $state['kind'] && 'done' === $state['status'], 'tijekom uvoza promjena cjenik ne stvara drugi posao', count( $queued ) . ' na čekanju, ' . $state['kind'] . ' ' . $state['status'] );
r09_check( false !== $at19 && false !== $at1 && $at19 < $at1, 'cijena R09-019 upisana prije stranice uvoza (R09-001)', wp_json_encode( $order ) );
$n = r09_counted();
// Three saves: R09-019's price, R09-001's new name, and R09-004's name back from the catalog (its late
// catalog of step 4 had another one), while R09-004 keeps its newer price.
r09_check( $near( r09_state( $p19 )['price'], $cost( 90.0 ) ) && 'R09 R09-001 katalog' === r09_title( $p1 ) && 'R09 R09-004' === r09_title( $p4 ) && $near( r09_state( $p4 )['price'], $cost( 125.0 ) ) && 3 === $n['save'], 'cijena i sadržaj upisani, ostali proizvodi netaknuti', r09_state( $p19 )['price'] . ', ' . r09_title( $p1 ) . ', ' . r09_counts( $n ) );
r09_check( 0 === Import::offers_due( 'microline' ) && array() === r09_pending(), 'bez zaostalih prolaza nakon uvoza' );

// --- 6. Two suppliers of the same product -------------------------------------------------------------
$p1    = r09_product_id( 'microline', 'R09-001' );
$price = r09_state( $p1 )['price'];
r09_counted();
r09_prices( $asb, array( 'R09-A01' => array( 160.0, 5 ) ) );
$announce( 'asbis' );
r09_drain();
$n = r09_counted();
r09_check( $price === r09_state( $p1 )['price'] && 0 === $n['save'], 'skuplji dobavljač promijeni cijenu: proizvod se ne upisuje', r09_counts( $n ) );

r09_prices( $asb, array( 'R09-A01' => array( 90.0, 5 ) ) );
$announce( 'asbis' );
r09_drain();
$n = r09_counted();
r09_check( $near( r09_state( $p1 )['price'], $cost( 90.0 ) ) && '5' === r09_state( $p1 )['stock'] && 1 === $n['save'], 'jeftiniji drugi dobavljač postaje pobjednik (cijena i zaliha)', r09_state( $p1 )['price'] . ' / ' . r09_state( $p1 )['stock'] . ', ' . r09_counts( $n ) );

r09_prices( $asb, array( 'R09-A01' => array( 150.0, 5 ) ) );
$announce( 'asbis' );
r09_drain();
r09_check( $near( r09_state( $p1 )['price'], $cost( 101.0 ) ) && '11' === r09_state( $p1 )['stock'], 'pobjednik se vraća na prvog dobavljača', r09_state( $p1 )['price'] . ' / ' . r09_state( $p1 )['stock'] );

// --- 7. Orders during sync --------------------------------------------------------------------------------
$p6    = r09_product_id( 'microline', 'R09-006' );
$order = wc_create_order();
$order->add_product( wc_get_product( $p6 ), 2 );
$order->calculate_totals();
$order->save();
wc_reduce_stock_levels( $order->get_id() );
r09_check( '14' === r09_state( $p6 )['stock'], 'narudžba smanjuje zalihu 16 → 14', r09_state( $p6 )['stock'] );

r09_counted();
$resend( 'microline' );
$n = r09_counted();
r09_check( '14' === r09_state( $p6 )['stock'] && 0 === $n['save'], 'isti broj dobavljača ponovno: lokalna prodaja ostaje', r09_state( $p6 )['stock'] . ', ' . r09_counts( $n ) );

// A sale while the price pass saves the product: WooCommerce writes stock with SQL during the save.
$sold = false;
$sale = static function ( $product ) use ( $p6, &$sold ): void {
	if ( ! $sold && $product->get_id() === $p6 ) {
		$sold = true;
		wc_update_product_stock( $p6, 1, 'decrease' );
	}
};
add_action( 'woocommerce_before_product_object_save', $sale );
r09_prices( $ml, array( 'R09-006' => array( 200.0, 16 ) ) );
$announce( 'microline' );
r09_drain();
remove_action( 'woocommerce_before_product_object_save', $sale );
r09_check( $sold && '13' === r09_state( $p6 )['stock'] && $near( r09_state( $p6 )['price'], $cost( 200.0 ) ), 'prodaja tijekom upisa cijene: zaliha 13 ostaje, cijena nova', r09_state( $p6 )['stock'] . ' / ' . r09_state( $p6 )['price'] );

r09_prices( $ml, array( 'R09-006' => array( 200.0, 20 ) ) );
$announce( 'microline' );
r09_drain();
r09_check( '20' === r09_state( $p6 )['stock'], 'novi broj dobavljača (20) se upisuje', r09_state( $p6 )['stock'] );

// --- 8. A lost trigger (the hub job died after writing): the quarter-hour check writes it -------------
$p7 = r09_product_id( 'microline', 'R09-007' );
r09_prices( $ml, array( 'R09-007' => array( 70.0, 17 ) ) );
update_option( 'cbc_offers_due_microline', $now(), false );
r09_check( array() === r09_pending( 'microline' ), 'izgubljena obavijest: nijedan prolaz na čekanju' );
Sync::run();
r09_drain();
r09_check( $near( r09_state( $p7 )['price'], $cost( 70.0 ) ) && 0 === Import::offers_due( 'microline' ), 'cbc_sync nadoknađuje izgubljeni prolaz', r09_state( $p7 )['price'] );

r09_summary();
