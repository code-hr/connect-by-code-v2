<?php
/**
 * 2.1.7 phase B, in the isolated WordPress of korak-r217a.sh (R217_ONLY_STOCK=1 for this part alone):
 * - the Stock_Rules engine: number and text operators, ranges, lists, AND/OR groups, order, default,
 *   unknown (missing, empty, no number) apart from zero and from a known value that matches nothing;
 * - schema 27: columns added, nothing else changes;
 * - MICROLINE (copies of its files, the supplier is never called): the old "Zaliha" stays as 2.1.6; the
 *   status destination with rules; the recompute (local only, resumable, the shop's reads wait, rules
 *   saved during it start it over, saving works while paused); price and stock written again without
 *   content; unknown keeps the product's state; the quantity destination with local sales kept; both
 *   destinations with backorders and quantity management kept; the price list pass with the rules.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Jobs\Stock_Recompute;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';
require __DIR__ . '/lib-stock.php';

const R217_API = '/Microline.Screen.Report_Microline.Screen.Report.';
define( 'R217_CHOICE', array( 'ad', 'ad.100', 'ad.657', '3dt', '3dt.1102', 'alat' ) );

file_put_contents( R10_FEEDS . '/probe.xml', '<?xml version="1.0" encoding="utf-8"?><warning>Artikl ne postoji.</warning>' );

$r217_rules                      = (array) get_option( 'cbc_settings', array() );
$r217_rules['skip_no_image']     = false;
$r217_rules['import_on_request'] = true;
$r217_rules['on_request_status'] = 'onbackorder';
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

function r217_rules( array $groups, string $default ): array {
	$out = array();

	foreach ( $groups as [ $result, $when ] ) {
		$out[] = array(
			'result' => $result,
			'when'   => array_map( static fn( $c ) => array( 'field' => $c[0], 'keys' => array( $c[0] ), 'op' => $c[1], 'value' => $c[2] ), $when ),
		);
	}

	return array(
		'groups'  => $out,
		'default' => $default,
	);
}

function r217_save( array $fields, array $extra = array() ): array {
	return r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => R217_CHOICE, 'woo' => array(), 'fields' => $fields, 'intake' => array( 'create_new' => true, 'skip_no_stock' => true, 'import_on_request' => true ) ) + $extra );
}

function r217_settings(): array {
	return (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'], true );
}

/** @return array<string, array{0: string, 1: bool, 2: ?int, 3: string, 4: string, 5: string}> SKU => [status, manages, quantity, backorders, name, description]. */
function r217_state( array $links ): array {
	wp_cache_flush();
	$out = array();

	foreach ( $links as $sku => $id ) {
		$p           = wc_get_product( $id );
		$out[ $sku ] = array( $p->get_stock_status(), $p->get_manage_stock(), $p->get_stock_quantity(), $p->get_backorders(), $p->get_name(), $p->get_description() );
	}

	return $out;
}

/** Price and stock written again (what the recompute asks for), the import run to the end. */
function r217_offers_import(): void {
	Import::start( 'microline' );
	r10_imports();
}

/** @return array<string, ?int> SKU => stock_state. */
function r217_states(): array {
	$out = array();

	foreach ( Db::lists( 'SELECT sku, stock_state FROM {catalog_products} WHERE connection_id = ?', array( r10_id( 'microline' ) ) ) as $row ) {
		$out[ (string) $row[0] ] = null === $row[1] ? null : (int) $row[1];
	}

	return $out;
}

function r217_hashes(): array {
	global $wpdb;

	return $wpdb->get_results( $wpdb->prepare( 'SELECT sku, hash FROM ' . Schema::products() . ' WHERE supplier = %s ORDER BY sku', 'microline' ), ARRAY_N ); // phpcs:ignore WordPress.DB
}

// --- 1. The engine. ---
$c = static fn( $op, $value, $have ) => Stock_Rules::check( $op, $value, $have );
r10_check(
	true === $c( '>', '0', '1' ) && false === $c( '>', '0', '0' ) && true === $c( '=', '0', '0' ) && true === $c( '>=', '1', '1,5' )
	&& true === $c( '<', '0', '-1' ) && true === $c( '!=', '3', '4' ) && true === $c( '<=', '1.234,5', '1234' )
	&& true === $c( 'between', array( '1', '4' ), '4' ) && false === $c( 'between', array( '1', '4' ), '5' ) && true === $c( 'outside', array( '1', '4' ), '0' ),
	'brojčani operatori i rasponi (= != > >= < <=, između, izvan raspona; zarez i točka)'
);
r10_check(
	true === $c( 'eq', 'Raspoloživo', ' raspoloživo ' ) && true === $c( 'ne', 'Na upit', 'Raspoloživo' ) && true === $c( 'contains', 'upit', 'Na upit' )
	&& true === $c( 'not_contains', 'upit', 'Ima' ) && true === $c( 'starts', 'na', 'Na upit' ) && true === $c( 'ends', 'upit', 'Na upit' )
	&& true === $c( 'in', array( 'A', 'B' ), 'b' ) && true === $c( 'not_in', array( 'A', 'B' ), 'C' ) && false === $c( 'in', array( 'A' ), 'C' ),
	'tekstualni operatori (jednako, nije jednako, sadrži, ne sadrži, počinje, završava, u popisu, nije u popisu)'
);
r10_check(
	null === $c( 'ne', 'Na upit', '' ) && null === $c( 'ne', 'Na upit', null ) && null === $c( '!=', '0', 'x' ) && null === $c( '>', '0', '' ) && null === $c( 'not_in', array( 'A' ), '  ' ),
	'nepoznato (prazno, nedostaje, nije broj) ne zadovoljava nijedan uvjet, ni „nije jednako”'
);

$msan = r217_rules( array( array( 'instock', array( array( 'availability', '>=', '1' ), array( 'availability', '<=', '4' ) ) ), array( 'outofstock', array( array( 'availability', '=', '0' ) ) ) ), 'keep' );
$st   = static fn( $rules, $row, $offer = null, $content = array() ) => Stock_Rules::state( $rules, $row + array( 'stock' => null, 'availability' => null ), $offer, $content );
r10_check(
	1 === $st( $msan, array( 'availability' => 3 ) ) && 0 === $st( $msan, array( 'availability' => 0 ) ) && null === $st( $msan, array( 'availability' => null ) ) && null === $st( $msan, array( 'availability' => 7 ) ),
	'MSAN pravila: 1–4 na zalihi, 0 nema, nepoznato i izvan raspona bez promjene'
);

$order = r217_rules( array( array( 'instock', array( array( 'stock', '>', '5' ) ) ), array( 'onbackorder', array( array( 'stock', '>', '0' ) ) ) ), 'outofstock' );
r10_check(
	1 === $st( $order, array( 'stock' => 9 ) ) && 2 === $st( $order, array( 'stock' => 2 ) ) && 0 === $st( $order, array( 'stock' => 0 ) ) && null === $st( $order, array( 'stock' => null ) ),
	'redoslijed: prva ispunjena grupa pobjeđuje; poznata vrijednost bez pravila = zadano; nula ≠ nepoznato'
);

$also = r217_rules( array( array( 'instock', array( array( 'fstatus', 'eq', 'Raspoloživo' ) ) ), array( 'onbackorder', array( array( 'fstatus', 'eq', 'Na upit' ) ) ) ), 'outofstock' );
r10_check(
	1 === $st( $also, array(), null, array( 'fstatus' => 'Raspoloživo' ) ) && 2 === $st( $also, array(), null, array( 'fstatus' => 'Na upit' ) ) && 0 === $st( $also, array(), null, array( 'fstatus' => 'Rasprodano' ) ) && null === $st( $also, array(), null, array() ),
	'tekst izvornog polja (ALSO): Raspoloživo, Po narudžbi samo kad pravilo tako kaže, ostalo zadano, bez polja nepoznato'
);

$multi = r217_rules( array( array( 'instock', array( array( 'fqty', '>', '0' ), array( 'fflag', 'eq', 'Y' ) ) ), array( 'onbackorder', array( array( 'fflag', 'eq', 'R' ) ) ) ), 'outofstock' );
r10_check(
	1 === $st( $multi, array(), array( 'fqty' => '4' ), array( 'fqty' => '0', 'fflag' => 'Y' ) ) && 0 === $st( $multi, array(), array( 'fqty' => '0' ), array( 'fflag' => 'Y' ) ) && 2 === $st( $multi, array(), array( 'fqty' => '0' ), array( 'fflag' => 'R' ) ),
	'više izvora: I unutar grupe, ILI između grupa; noviji cjenik ima prednost pred katalogom'
);

try {
	Stock_Rules::clean( array( 'groups' => array( array( 'result' => 'instock', 'when' => array( array( 'field' => 'nepoznato', 'op' => '>', 'value' => '0' ) ) ) ), 'default' => 'keep' ), array( 'stock' => array( 'stock' ) ) );
	$refused = false;
} catch ( InvalidArgumentException $e ) {
	$refused = true;
}

r10_check( $refused, 'provjera pravila: polje koje dobavljač nema se odbija' );

// --- 2. Connection and import with the 2.1.6 mapping (old "Zaliha"). ---
$real = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
r10_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => array( 'access' => 'login', 'customer_key' => 'R217SANDBOX', 'password' => 'sandbox-r217' ) ) );
r10_jobs();

if ( 'ready' !== ( r10_call( 'GET', '/v1/connections/microline/catalog' )['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/microline/catalog' );
	r10_jobs();
}

Sources::save( 'microline', array( 'label' => 'MICROLINE', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R217_CHOICE ), 'catalog_categories' => 0, 'saved_at' => time(), 'import_quantity' => false ) );

$base = array_merge( r15_restock_fields( (array) $real['fields'] ), array( 'image' => '', 'specs' => '' ) );
r10_stored_fields( 'microline', $base ); // The shop's mapping as stored before 2.1.8.
r217_save( $base );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $base, array() );
Import::request_rewrite( 'microline' );
Import::start( 'microline' );
r10_imports();
$links  = r15_links( 'microline' );
$legacy = r217_state( $links );
$rows   = r15_catalog_rows( 'microline' );
$offers = Db::lists( 'SELECT sku, offer_hash, stock_state, offer_fields FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r10_id( 'microline' ) ) );
$fresh  = array_filter( $offers, static fn( $r ) => null !== $r[2] || null !== $r[3] );
r10_check( count( $links ) > 10 && array() === $fresh && ! isset( r217_settings()['stock_rules'] ), 'stara „Zaliha” bez pravila: uvoz kao 2.1.6, stupci pravila prazni', count( $links ) . ' proizvoda' );

// --- 3. Schema 27 on an existing shop: columns only. ---
global $wpdb;
$shop_before = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock', '_stock_status', '_manage_stock', '_backorders', '_sku', '_regular_price') ORDER BY post_id, meta_key", ARRAY_N ); // phpcs:ignore WordPress.DB
$hub_before  = Db::lists( 'SELECT sku, offer_hash, content_hash, available, on_request FROM {catalog_products} ORDER BY connection_id, sku' );
$set_before  = (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'];
$links_hash  = r217_hashes();
$rewrite     = get_option( 'cbc_rewrite_microline' );
Db::run( 'ALTER TABLE {catalog_products} DROP COLUMN stock_state, DROP COLUMN offer_fields' );
Db::run( 'ALTER TABLE {connections} DROP COLUMN stock_at' );
$wpdb->query( 'ALTER TABLE ' . Schema::products() . ' DROP COLUMN retail, DROP COLUMN sale' ); // phpcs:ignore WordPress.DB
update_option( 'cbc_db_version', 26 );
Schema::install();
$columns = array_column( Db::rows( 'SHOW COLUMNS FROM {catalog_products}' ), 'Field' );
r10_check(
	in_array( 'stock_state', $columns, true ) && in_array( 'offer_fields', $columns, true ) && array_key_exists( 'stock_at', ConnectByCode\Hub\Connections::find( 'microline' ) )
	&& 29 === (int) get_option( 'cbc_db_version' ) // Schemas 28 (2.1.7 photo ranks) and 29 (2.1.8 prices, empty columns) run on top.
	&& 2 === count( array_intersect( array( 'retail', 'sale' ), $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::products() ) ) ) // phpcs:ignore WordPress.DB
	&& $shop_before === $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock', '_stock_status', '_manage_stock', '_backorders', '_sku', '_regular_price') ORDER BY post_id, meta_key", ARRAY_N ) // phpcs:ignore WordPress.DB
	&& $hub_before === Db::lists( 'SELECT sku, offer_hash, content_hash, available, on_request FROM {catalog_products} ORDER BY connection_id, sku' )
	&& $set_before === (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'] && $links_hash === r217_hashes() && get_option( 'cbc_rewrite_microline' ) === $rewrite,
	'nadogradnja na shemu 27 (i dalje): novi stupci, proizvodi, mapiranja, hashevi i katalog nepromijenjeni, bez uvoza',
	wp_json_encode(
		array(
			'cols'    => in_array( 'stock_state', $columns, true ),
			'at'      => array_key_exists( 'stock_at', ConnectByCode\Hub\Connections::find( 'microline' ) ),
			'ver'     => get_option( 'cbc_db_version' ),
			'shop'    => $shop_before === $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock', '_stock_status', '_manage_stock', '_backorders', '_sku', '_regular_price') ORDER BY post_id, meta_key", ARRAY_N ), // phpcs:ignore WordPress.DB
			'hub'     => $hub_before === Db::lists( 'SELECT sku, offer_hash, content_hash, available, on_request FROM {catalog_products} ORDER BY connection_id, sku' ),
			'set'     => $set_before === (string) ConnectByCode\Hub\Connections::find( 'microline' )['settings'],
			'links'   => $links_hash === r217_hashes(),
			'rewrite' => array( $rewrite, get_option( 'cbc_rewrite_microline' ) ),
		)
	)
);

// --- 4. Status from rules: saved, recomputed locally, the reads wait, then price and stock only. ---
$status_map          = $base;
$status_map['stock'] = 'stock_status';
$rules               = array(
	'groups'  => array(
		array( 'result' => 'instock', 'when' => array( array( 'field' => 'stock', 'op' => '>=', 'value' => '5' ) ) ),
		array( 'result' => 'onbackorder', 'when' => array( array( 'field' => 'stock', 'op' => 'between', 'value' => array( '1', '4' ) ) ) ),
	),
	'default' => 'outofstock',
);
$wrong  = r217_save( array_merge( $status_map, array( 'price' => 'regular_price' ) ), array( 'stock_rules' => array( 'groups' => array(), 'default' => 'x' ) ) );
$both   = r217_save( array_merge( $base, array( 'stock' => 'stock', 'model' => 'stock_status' ) ), array( 'stock_rules' => $rules ) );
r10_check( str_contains( (string) ( $wrong['error'] ?? '' ), 'Pravila zalihe' ) && str_contains( (string) ( $both['error'] ?? '' ), 'uklonjeno' ), 'spremanje odbija neispravna pravila i uklonjenu „Zalihu (dosadašnje ponašanje)”', wp_json_encode( array( $wrong['error'] ?? null, $both['error'] ?? null ) ) );

delete_option( 'cbc_rewrite_microline' );
$log    = r10_log_last();
$answer = r217_save( $status_map, array( 'stock_rules' => $rules ) );
$saved  = r217_settings();
$conn   = ConnectByCode\Hub\Connections::find( 'microline' );
$read   = r10_call( 'GET', '/v1/connections/microline/products?limit=5' );
r10_check( ! isset( $answer['error'] ) && null !== $conn['stock_at'] && str_contains( (string) ( $read['error'] ?? '' ), 'pravila zalihe' ) && array( r217_raw_key(), 'stock' ) === $saved['stock_rules']['groups'][0]['when'][0]['keys'], 'pravila spremljena; dok traje preračun, čitanja trgovine čekaju (503)', wp_json_encode( array( $answer['error'] ?? null, $read['error'] ?? null ) ) );

// Interrupted: one slice of the job, then a new job goes on from its SKU without doing the first part again.
$id = r10_id( 'microline' );
as_unschedule_all_actions( Queue::hook( 'stock_rules' ) );
Db::run( 'UPDATE {catalog_products} SET stock_state = NULL WHERE connection_id = ?', array( $id ) );
$mid    = (string) Db::value( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? ORDER BY sku LIMIT 1 OFFSET 100', array( $id ) );
$cursor = Stock_Recompute::slice( $id, Stock_Rules::from( $saved ), '', 0.0 );
$first  = (string) Db::value( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? ORDER BY sku LIMIT 1', array( $id ) );
Db::run( 'UPDATE {catalog_products} SET stock_state = 9 WHERE connection_id = ? AND sku = ?', array( $id, $first ) );
Queue::push( 'stock_rules', array( 'connection' => $id, 'revision' => Stock_Recompute::revision( Stock_Rules::from( $saved ) ), 'after' => (string) $cursor ) );
r10_jobs();
$sentinel = r217_states()[ $first ] ?? null;
Stock_Recompute::slice( $id, Stock_Rules::from( $saved ), '' );
$states = r217_states();
$expect = array();

foreach ( $rows as $sku => $row ) {
	$n              = null === $row['stock'] ? null : (int) $row['stock'];
	$expect[ $sku ] = null === $n ? null : ( $n >= 5 ? 1 : ( $n >= 1 ? 2 : 0 ) );
}

$mismatch = array_diff_assoc( array_map( 'strval', array_intersect_key( $states, $expect ) ), array_map( 'strval', $expect ) );
r10_check( null !== $cursor && '' !== $mid && 9 === $sentinel && array() === $mismatch && null === ConnectByCode\Hub\Connections::find( 'microline' )['stock_at'], 'preračun u dijelovima: nastavak od zadnje šifre bez ponavljanja prvog dijela; rezultat = pravila', 'razlike ' . wp_json_encode( array_slice( $mismatch, 0, 3 ) ) . ' oznaka ' . wp_json_encode( $sentinel ) );

$hashes_before = r217_hashes();
r10_check( Import::needs_rewrite( 'microline' ) && (bool) get_option( 'cbc_rewrite_offers_microline' ), 'nakon preračuna: u red ide prepisivanje cijene i zalihe (ne sadržaja)', wp_json_encode( array( get_option( 'cbc_rewrite_microline' ), get_option( 'cbc_rewrite_offers_microline' ) ) ) );
r217_offers_import();
$now     = r217_state( $links );
$bad     = array();
$content = true;

foreach ( $links as $sku => $pid ) {
	$want = array( 1 => 'instock', 2 => 'onbackorder', 0 => 'outofstock' )[ $states[ $sku ] ?? -1 ] ?? $legacy[ $sku ][0];

	if ( $now[ $sku ][0] !== $want || $now[ $sku ][1] ) {
		$bad[ $sku ] = array( $now[ $sku ][0], $want );
	}

	$content = $content && $now[ $sku ][4] === $legacy[ $sku ][4] && $now[ $sku ][5] === $legacy[ $sku ][5];
}

r10_check( array() === $bad && $content && $hashes_before === r217_hashes(), 'status iz pravila na proizvodima (na zalihi, po narudžbi, nema); naziv, opis i hash sadržaja isti', wp_json_encode( array_slice( $bad, 0, 3 ) ) );

// Unknown: a product whose stock the supplier stops stating keeps its state.
$probe = (string) array_key_first( array_filter( $links, static fn( $pid, $sku ) => 'instock' === $now[ $sku ][0], ARRAY_FILTER_USE_BOTH ) );
r217_put_stock( $id, $probe, null );
Db::run( 'UPDATE {connections} SET stock_at = UTC_TIMESTAMP() WHERE id = ?', array( $id ) );
Queue::push( 'stock_rules', array( 'connection' => $id ) );
r10_jobs();
r217_offers_import();
$after = r217_state( $links );
r10_check( '' !== $probe && null === r217_states()[ $probe ] && 'instock' === $after[ $probe ][0], 'nepoznata vrijednost: proizvod zadržava status (nikad automatski „nema”)', $probe . ' → ' . ( $after[ $probe ][0] ?? '-' ) );

r10_check(
	! ConnectByCode\Import\Offers::in_stock( (object) array( 'in_stock' => null, 'supplier' => 'microline' ) ) && ! ConnectByCode\Import\Offers::in_stock( (object) array( 'in_stock' => null, 'supplier' => 'asbis' ) ) && ConnectByCode\Import\Offers::in_stock( (object) array( 'in_stock' => 1, 'supplier' => 'asbis' ) ),
	'ponuda bez poznatog stanja nije potvrđena zaliha pri izboru pobjednika, za sve dobavljače; potvrđena zaliha jest'
);

// Rules saved again during a run start it over; saving works while the supplier is paused.
Db::run( 'UPDATE {connections} SET paused = 1 WHERE id = ?', array( $id ) );
$rules2                                         = $rules;
$rules2['groups'][0]['when'][0]['value']        = '1';
$answer                                         = r217_save( $status_map, array( 'stock_rules' => $rules2 ) );
( new Stock_Recompute() )->run( array( 'connection' => $id, 'revision' => Stock_Recompute::revision( Stock_Rules::from( $saved ) ), 'after' => (string) array_key_last( $rows ) ), 1 );
$restart = r217_states();
r10_jobs();
$states2 = r217_states();
$ok2     = true;

foreach ( $rows as $sku => $row ) {
	if ( null !== $row['stock'] && $sku !== $probe ) {
		$ok2 = $ok2 && ( (int) $row['stock'] >= 1 ? 1 : 0 ) === $states2[ $sku ];
	}
}

r10_check( ! isset( $answer['error'] ) && $ok2 && null === ConnectByCode\Hub\Connections::find( 'microline' )['stock_at'], 'nova pravila tijekom preračuna kreću ispočetka; spremanje i preračun rade dok je dobavljač pauziran', wp_json_encode( $answer['error'] ?? null ) );
Db::run( 'UPDATE {connections} SET paused = 0 WHERE id = ?', array( $id ) );
r217_offers_import();

// --- 5. The price list pass with rules: result and the rule fields kept from the list. ---
Queue::push( 'catalog_offers', array( 'connection' => $id ) );
r15_stale( 'microline' );
r10_jobs();
$kept = Db::lists( 'SELECT sku, stock, stock_state, offer_fields FROM {catalog_products} WHERE connection_id = ? AND offer_fields IS NOT NULL LIMIT 50', array( $id ) );
$ok5  = array() !== $kept;

foreach ( $kept as [ $sku, $stock, $state ] ) {
	$ok5 = $ok5 && ( null === $stock ? null === $state : ( (int) $stock >= 1 ? 1 : 0 ) === ( null === $state ? null : (int) $state ) );
}

r10_check( $ok5, 'prolaz cjenika: rezultat pravila iz novog cjenika, izvorne vrijednosti pravila spremljene (offer_fields)', count( $kept ) . ' redaka' );

// --- 6. Quantity alone: WooCommerce manages the pieces; a local sale stays while the supplier states the same. ---
$qty_map          = $base;
$qty_map['stock'] = 'stock_quantity';
r217_save( $qty_map );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $qty_map, array() );
Import::request_offers_rewrite( 'microline' );
r217_offers_import();
$rows   = r15_catalog_rows( 'microline' );
$q      = r217_state( $links );
$counts = array();
$okq    = true;

foreach ( $links as $sku => $pid ) {
	$stock = $rows[ $sku ]['stock'] ?? null;

	if ( null === $stock ) {
		continue;
	}

	$okq = $okq && $q[ $sku ][1] && max( 0, (int) $stock ) === $q[ $sku ][2];
}

r10_check( null === ConnectByCode\Hub\Connections::find( 'microline' )['stock_at'] && $okq, 'samo „Količina zalihe”: WooCommerce vodi stvarnu količinu dobavljača', wp_json_encode( array_slice( $q, 0, 2 ) ) );

$sold = (string) array_key_first( array_filter( $links, static fn( $pid, $sku ) => (int) ( $q[ $sku ][2] ?? 0 ) > 2, ARRAY_FILTER_USE_BOTH ) );
wc_update_product_stock( $links[ $sold ], 1, 'decrease' );
Import::request_offers_rewrite( 'microline' );
r217_offers_import();
$q2 = r217_state( array( $sold => $links[ $sold ] ) );
r10_check( '' !== $sold && $q[ $sold ][2] - 1 === $q2[ $sold ][2], 'lokalna prodaja ostaje dok dobavljač javlja istu količinu', $sold . ': ' . $q[ $sold ][2] . ' → ' . $q2[ $sold ][2] );

// --- 7. Both: pieces decide; rules only allow orders without pieces; management stays on. ---
$both_map          = $qty_map;
$both_map['model'] = 'stock_status';
$order_rules       = array(
	'groups'  => array( array( 'result' => 'onbackorder', 'when' => array( array( 'field' => 'stock', 'op' => '<=', 'value' => '0' ) ) ) ),
	'default' => 'keep',
);
// Two products the supplier now lists without pieces (the copies have none at zero).
$empty = array_slice( array_keys( array_filter( $rows, static fn( $r, $sku ) => (int) $r['stock'] > 0 && isset( $links[ $sku ] ) && $sku !== $sold, ARRAY_FILTER_USE_BOTH ) ), 0, 2 );

foreach ( $empty as $sku ) {
	r217_put_stock( $id, $sku, 0, array( 'available' => 0 ) );
	$rows[ $sku ]['stock'] = 0;
}

r217_save( $both_map, array( 'stock_rules' => $order_rules ) );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $both_map, array() );
r217_offers_import();
$b   = r217_state( $links );
$okb = true;
$zero = 0;

foreach ( $links as $sku => $pid ) {
	$stock = $rows[ $sku ]['stock'] ?? null;

	if ( null === $stock || $sku === $sold ) {
		continue;
	}

	$okb = $okb && $b[ $sku ][1] && max( 0, (int) $stock ) === $b[ $sku ][2];

	if ( (int) $stock <= 0 ) {
		++$zero;
		$okb = $okb && 'notify' === $b[ $sku ][3] && '1' === get_post_meta( $pid, Product_Writer::BACKORDERS, true );
	} else {
		$okb = $okb && 'no' === $b[ $sku ][3];
	}
}

r10_check( $okb && $zero >= 2, 'oba odredišta: količina ostaje vođena; bez komada pravilo dopušta narudžbu (backorders), s komadima ne', "bez komada $zero" );

// Back to the quantity alone: only the backorders Connect allowed go back.
r217_save( $qty_map );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $qty_map, array() );
r217_offers_import();
$c2  = r217_state( $links );
$okc = true;

foreach ( $links as $sku => $pid ) {
	$okc = $okc && 'no' === $c2[ $sku ][3] && '' === get_post_meta( $pid, Product_Writer::BACKORDERS, true );
}

r10_check( $okc, 'bez pravila narudžbe: dopuštenje koje je dao Connect se vraća' );

// --- 8. Status rules on a product that manages its stock (the shop's own count): never turned off. ---
r217_save( $status_map, array( 'stock_rules' => $rules ) );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $status_map, array() );
r217_offers_import();
$s   = r217_state( array( $sold => $links[ $sold ] ) );
r10_check( $s[ $sold ][1] && $q2[ $sold ][2] === $s[ $sold ][2], 'samo status iz pravila: proizvod s vođenom količinom zadržava količinu i lokalne prodaje', wp_json_encode( $s[ $sold ] ) );

r10_summary();
