<?php
/**
 * 2.1.7 final: "Zaliha (dosadašnje ponašanje)" is removed. On an own supplier (generated CSV) in the isolated
 * WordPress of korak-r217a.sh: the quantity destination (above 0, 0, negative, unknown and invalid values),
 * the removed destination refused by the API, a mapping still saved with it (as after the upgrade) writes
 * nothing into the shop until stock is mapped again or left out, saving it works while the supplier is
 * paused and the writes wait for the resume.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Targets;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;

require dirname( __DIR__ ) . '/r15/lib.php';
global $wpdb;

r10_feeds();

$r217_rules                  = (array) get_option( 'cbc_settings', array() );
$r217_rules['skip_no_image'] = false;
$r217_rules['skip_no_stock'] = false;
update_option( 'cbc_settings', $r217_rules );

const R217_R = 'c00002179';

/** @var array<int, array<string, string>> Row overrides by number. */
$GLOBALS['r217_over'] = array();

function r217_feed(): void {
	$rows = array();

	for ( $i = 1; $i <= 20; $i++ ) {
		$rows[] = array_merge( r10_row( 'RM', $i ), $GLOBALS['r217_over'][ $i ] ?? array() );
	}

	r10_csv( 'rm.csv', $rows );
}

function r217_sku( int $i ): string {
	return sprintf( 'RM-%05d', $i );
}

/** @return array{0: string, 1: bool, 2: int|null, 3: string, 4: string} Stock status, managed, quantity, price, post status. */
function r217_item( int $i ): array {
	$links = r15_links( R217_R );
	wp_cache_flush();
	$p = wc_get_product( (int) ( $links[ r217_sku( $i ) ] ?? 0 ) );

	return $p ? array( $p->get_stock_status(), $p->get_manage_stock(), $p->get_stock_quantity(), (string) $p->get_regular_price(), $p->get_status() ) : array( '-', false, null, '', '-' );
}

/** Everything of the supplier's products a write could change, and their links. */
function r217_snapshot(): string {
	global $wpdb;

	return md5(
		(string) wp_json_encode(
			array(
				$wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_status, p.post_modified_gmt, m.meta_key, m.meta_value FROM {$wpdb->prefix}cbc_products l JOIN {$wpdb->posts} p ON p.ID = l.product_id JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_regular_price', '_price', '_stock', '_stock_status', '_manage_stock', '_backorders', '_thumbnail_id') WHERE l.supplier = %s ORDER BY p.ID, m.meta_key", R217_R ), ARRAY_N ),
				$wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, hidden, hidden_status, stock, in_stock FROM {$wpdb->prefix}cbc_products WHERE supplier = %s ORDER BY sku", R217_R ), ARRAY_N ),
			)
		)
	);
}

function r217_stored(): array {
	Feed::forget_keeps();

	return (array) json_decode( (string) Connections::find( R217_R )['settings'], true );
}

function r217_map( array $fields ): array {
	$stored = r217_stored();
	$answer = r10_call( 'POST', '/v1/connections/' . R217_R . '/settings', array( 'categories' => (array) $stored['categories'], 'fields' => $fields, 'intake' => Settings::intake() ) );
	Feed::forget_keeps();

	return $answer;
}

/** What a run of the shop does for the supplier after a catalog refresh: the change run, then a full one. */
function r217_runs(): void {
	r15_stale( R217_R );
	r10_refresh( R217_R );
	r10_sync( R217_R );
	Import::start( R217_R );
	r10_imports();
}

$base = array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price' );

// --- 1. The quantity destination: real pieces; zero or less is out of stock (never below 0). ---
$GLOBALS['r217_over'] = array(
	1 => array( 'kolicina' => '12' ),
	2 => array( 'kolicina' => '0' ),
	3 => array( 'kolicina' => '-3' ),
	4 => array( 'kolicina' => '6' ),
	5 => array( 'kolicina' => '6' ),
);
r217_feed();
$answer = r10_connect( R217_R, 'R217 zaliha', 'rm.csv', '', array( 'Odabrano' ) );
$one    = r217_item( 1 );
$zero   = r217_item( 2 );
$minus  = r217_item( 3 );
r10_check(
	! isset( $answer['error'] ) && 'pieces' === Feed::stock_kind( R217_R )
	&& array( 'instock', true, 12 ) === array_slice( $one, 0, 3 ) && array( 'outofstock', true, 0 ) === array_slice( $zero, 0, 3 ) && array( 'outofstock', true, 0 ) === array_slice( $minus, 0, 3 ),
	'Količina zalihe: 12 → na zalihi (12 kom), 0 → nema (0), −3 → nema (0, nikad negativno)',
	wp_json_encode( array( $one, $zero, $minus ) )
);

// Unknown (empty) and invalid (text) values: the product keeps what it has, never 0.
$GLOBALS['r217_over'][4]['kolicina'] = '';
$GLOBALS['r217_over'][5]['kolicina'] = 'nema podatka';
$GLOBALS['r217_over'][1]['kolicina'] = '7';
r217_feed();
r217_runs();
$empty   = r217_item( 4 );
$invalid = r217_item( 5 );
r10_check(
	array( 'instock', true, 6 ) === array_slice( $empty, 0, 3 ) && array( 'instock', true, 6 ) === array_slice( $invalid, 0, 3 ) && 7 === r217_item( 1 )[2],
	'nepoznata (prazna) i neispravna vrijednost ne postaje 0: proizvod zadržava 6 kom; poznata promjena (12 → 7) upisana',
	wp_json_encode( array( $empty, $invalid, r217_item( 1 ) ) )
);

// Local sales stay: the supplier still states 7, the shop sold 2.
$links = r15_links( R217_R );
wc_update_product_stock( (int) $links[ r217_sku( 1 ) ], 2, 'decrease' );
$GLOBALS['r217_over'][6] = array( 'vpc' => '99.00' );
r217_feed();
r217_runs();
r10_check( 5 === r217_item( 1 )[2] && (float) r217_item( 6 )[3] >= 99, 'lokalna prodaja ostaje dok dobavljač javlja istu količinu (7 − 2 = 5)', wp_json_encode( r217_item( 1 ) ) );

// --- 2. The removed destination: not in the menu, refused by the API, the saved mapping unchanged. ---
$menu   = array_column( Targets::menu(), 1, 0 );
$before = r217_stored()['fields'];
$denied = r217_map( $base + array( 'kolicina' => 'stock' ) );
r10_check(
	! isset( $menu['stock'] ) && isset( $menu['stock_quantity'], $menu['stock_status'] )
	&& isset( $denied['error'] ) && str_contains( (string) ( $denied['message'] ?? wp_json_encode( $denied ) ), 'uklonjeno' ) && $before === r217_stored()['fields'],
	'„Zaliha (dosadašnje ponašanje)”: nema je u izborniku, API je odbija, spremljeno mapiranje ostaje',
	wp_json_encode( array( $denied['error'] ?? null, $denied['message'] ?? null ) )
);

// --- 3. A mapping still saved with it (a shop upgraded from 2.1.6): nothing of the supplier is written. ---
$stored                     = r217_stored();
$stored['fields']['kolicina'] = 'stock';
unset( $stored['stock_quantity'] );
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored ), r10_id( R217_R ) ) );
Feed::forget_keeps();
Stock_Rules::forget();
$view = r10_call( 'GET', '/v1/connections/' . R217_R . '/catalog' );
r10_check(
	Feed::remap( R217_R ) && ! Slots::active( R217_R ) && '' === Slots::state( R217_R ) && ! in_array( R217_R, Slots::paused(), true ) && in_array( R217_R, Slots::halted(), true )
	&& 'kolicina' === ( $view['stock']['remap'] ?? '' ) && 'stock' === ( $view['settings']['fields']['kolicina'] ?? '' ),
	'staro spremljeno mapiranje: potrebno ponovno mapiranje (kartica Polja), dobavljač nije pauziran ni skriven paketom, ali ne upisuje',
	wp_json_encode( array( $view['stock']['remap'] ?? null, Slots::state( R217_R ), Slots::halted() ) )
);

$GLOBALS['r217_over'][7] = array( 'vpc' => '77.00', 'kolicina' => '0' );
$GLOBALS['r217_over'][1]['kolicina'] = '30';
r217_feed();
$snap = r217_snapshot();
r217_runs();
$started = Import::changes( R217_R );
r10_imports();
ConnectByCode\Images\Media_Queue::run();
r10_check(
	$snap === r217_snapshot() && ! $started,
	'dok čeka ponovno mapiranje: osvježavanje kataloga, sinkronizacija i puni uvoz ne mijenjaju proizvode, količine, cijene, statuse ni veze',
	$snap === r217_snapshot() ? 'nepromijenjeno' : 'promijenjeno'
);

// --- 4. Saved again while paused by the shop: the save works, the writes wait for "Nastavi rad". ---
Slots::pause( R217_R, true );
$saved = r217_map( $base + array( 'kolicina' => 'stock_quantity' ) );
r217_runs();
r10_check(
	! isset( $saved['error'] ) && ! Feed::remap( R217_R ) && 'manual' === Slots::state( R217_R ) && $snap === r217_snapshot(),
	'novo mapiranje spremljeno dok je dobavljač ručno pauziran; upisi i dalje čekaju nastavak rada',
	wp_json_encode( array( $saved['error'] ?? null, Slots::state( R217_R ) ) )
);
Slots::pause( R217_R, false );
Import::start( R217_R );
r10_imports();
$seven = r217_item( 7 );
r10_check(
	'outofstock' === $seven[0] && 0 === $seven[2] && 30 === r217_item( 1 )[2] && (float) $seven[3] >= 77,
	'nakon nastavka rada: dobavljač radi normalno (nova cijena, količina 0 → nema, 30 kom)',
	wp_json_encode( array( $seven, r217_item( 1 ) ) )
);

// --- 5. Stock left out on purpose: allowed; prices go on, the shop's stock stays as it is. ---
$stored                       = r217_stored();
$stored['fields']['kolicina'] = 'stock';
unset( $stored['stock_quantity'] );
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored ), r10_id( R217_R ) ) );
$none                                = r217_map( $base + array( 'kolicina' => '' ) );
$GLOBALS['r217_over'][1]['kolicina'] = '2';
$GLOBALS['r217_over'][8]             = array( 'vpc' => '88.00' );
r217_feed();
r217_runs();
r10_check(
	! isset( $none['error'] ) && ! Feed::remap( R217_R ) && '' === Feed::stock_kind( R217_R ) && 30 === r217_item( 1 )[2] && (float) r217_item( 8 )[3] >= 88,
	'zaliha namjerno nemapirana: dopušteno, cijene se upisuju, zaliha u trgovini ostaje (30 kom)',
	wp_json_encode( array( $none['error'] ?? null, r217_item( 1 ), r217_item( 8 ) ) )
);

r10_summary();
