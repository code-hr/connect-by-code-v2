<?php
/**
 * 2.1.7 phase A on an own supplier (generated CSV), in the isolated WordPress of korak-r217a.sh: the product's
 * identity is the field of the first mapping and stays when the shop takes its SKU from another field (before,
 * a catalog refresh renamed every row: all products "gone", new ones made); a mapping saved by 2.1.6 keeps its
 * identity; the first save needs a SKU field.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

$r217_rules                  = (array) get_option( 'cbc_settings', array() );
$r217_rules['skip_no_image'] = false;
update_option( 'cbc_settings', $r217_rules );

const R217_C = 'c00002171';

function r217_rows(): Generator {
	for ( $i = 1; $i <= 60; $i++ ) {
		yield r10_row( 'R217', $i ) + array( 'kod' => sprintf( 'K-%05d', $i ) );
	}
}

function r217_stored( string $supplier ): array {
	return (array) json_decode( (string) Connections::find( $supplier )['settings'], true );
}

function r217_settings( string $supplier, array $fields, array $categories ): array {
	return r10_call( 'POST', "/v1/connections/{$supplier}/settings", array( 'categories' => $categories, 'fields' => $fields, 'intake' => Settings::intake() ) );
}

/** @return array<string, string> Link SKU => the product's SKU in the shop. */
function r217_shop_skus( array $links ): array {
	wp_cache_flush();

	return array_map( static fn( $id ) => (string) wc_get_product( $id )->get_sku(), $links );
}

r10_csv( 'c.csv', r217_rows() );
$answer = r10_connect( R217_C, 'R217 vlastiti', 'c.csv', '', array( 'Odabrano' ) );
$links  = r15_links( R217_C );
ksort( $links, SORT_STRING );
$stored = r217_stored( R217_C );
$cats   = (array) $stored['categories'];
r10_check( ! isset( $answer['error'] ) && 20 === count( $links ) && 'sifra' === ( $stored['identity'] ?? '' ) && array_keys( $links ) === array_values( r217_shop_skus( $links ) ), 'prvo spremanje: identitet = polje SKU-a (sifra), proizvodi sa SKU-om dobavljača', count( $links ) . ' ' . (string) ( $stored['identity'] ?? '-' ) );

// --- A mapping saved by 2.1.6 has no "identity": the next save keeps the field it had on SKU. ---
unset( $stored['identity'] );
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored ), r10_id( R217_C ) ) );
$fields = array(
	'sifra'    => '',
	'kod'      => 'sku',
	'naziv'    => 'name',
	'vpc'      => 'regular_price',
	'kolicina' => 'stock_quantity',
);
$answer = r217_settings( R217_C, $fields, $cats );
r10_jobs();
$stored = r217_stored( R217_C );
r10_check( ! isset( $answer['error'] ) && 'sifra' === ( $stored['identity'] ?? '' ) && 'sku' === ( $stored['fields']['kod'] ?? '' ), 'mapiranje iz 2.1.6: SKU iz drugog polja (kod), identitet ostaje sifra', wp_json_encode( array( $stored['identity'] ?? null, $answer['error'] ?? null ) ) );

// --- The catalog refresh keeps the rows on sifra: nothing disappears, nothing is held. ---
$before = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 ORDER BY sku', array( r10_id( R217_C ) ) );
r15_stale( R217_C );
r10_refresh( R217_C );
$after = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 ORDER BY sku', array( r10_id( R217_C ) ) );
$held  = (int) Db::value( 'SELECT held_gone FROM {catalogs} WHERE connection_id = ?', array( r10_id( R217_C ) ) );
r10_check( 60 === count( $after ) && $before === $after && 0 === $held, 'osvježavanje kataloga: redovi ostaju na šifri (sifra), ništa nije nestalo ni zadržano', count( $after ) . ' redova, prvi ' . (string) ( $after[0] ?? '-' ) );

// --- Full write without confirmation: same products, same SKUs; the items carry the new SKU. ---
Import::request_rewrite( R217_C );
Import::start( R217_C );
r10_imports();
$now = r15_links( R217_C );
ksort( $now, SORT_STRING );
$page = r10_call( 'GET', '/v1/connections/' . R217_C . '/products?limit=500' );
$woo  = array_column( (array) ( $page['items'] ?? array() ), 'woo_sku', 'sku' );
r10_check( $now === $links && array_keys( $links ) === array_values( r217_shop_skus( $links ) ) && 'K-00001' === ( $woo['R217-00001'] ?? '' ), 'bez potvrde: isti proizvodi i isti SKU; nova vrijednost samo za nove proizvode', wp_json_encode( array_slice( $woo, 0, 2 ) ) );

// --- The first save of another own supplier needs a SKU field (its identity). ---
r10_csv( 'd.csv', r217_rows() );
r10_call( 'POST', '/v1/connections', array( 'supplier' => 'c00002172', 'credentials' => array( 'label' => 'R217 drugi', 'mode' => 'link', 'url' => r10_url( 'd.csv' ) ) ) );
r10_jobs();
r10_call( 'POST', '/v1/connections/c00002172/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
r10_jobs();
$nodes  = (array) ( r10_call( 'GET', '/v1/connections/c00002172/catalog' )['categories'] ?? array() );
$first  = array_map( static fn( $n ) => (string) $n[0], array_slice( $nodes, 0, 1 ) );
$answer = r217_settings( 'c00002172', array( 'naziv' => 'name', 'vpc' => 'regular_price' ), $first );
$ok     = r217_settings( 'c00002172', array( 'sifra' => 'sku' ), $first );
r10_check( str_contains( (string) ( $answer['error'] ?? '' ), 'SKU' ) && ! isset( $ok['error'] ) && 'sifra' === ( r217_stored( 'c00002172' )['identity'] ?? '' ), 'prvo spremanje vlastitog dobavljača traži SKU; naziv i cijena nisu obavezni', (string) ( $answer['error'] ?? '' ) . ' / ' . (string) ( $ok['error'] ?? 'ok' ) );

r10_summary();
