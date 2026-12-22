<?php
/**
 * 2.1.8: an own supplier whose catalog and price list both have a column of the same name with different
 * values, in the isolated WordPress of korak-r217a.sh. Each is a field of its own (source, own sample); the
 * mapping, the stock rules, their preview, the full import and the price pass read only the chosen source.
 * A stored mapping from before (no stock_catalog) works as it did until the shop saves (stock.sources).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Api\Catalog as Api;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Settings\Settings;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

$r218_rules                  = (array) get_option( 'cbc_settings', array() );
$r218_rules['skip_no_image'] = false;
$r218_rules['skip_no_stock'] = false;
$r218_rules['ean_rule']      = Offers::CHEAPEST;
update_option( 'cbc_settings', $r218_rules );
Settings::reread();

const R218_S = 'c0000218b';

/** Catalog: kolicina 5..24; price list: the same codes, kolicina 100.. (+ $add), its own vpc. */
$r218_catalog = static function ( int $add = 0 ): void {
	r10_csv( 'twin-k.csv', ( static function () use ( $add ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			$row             = r10_row( 'TW', $i );
			$row['kolicina'] = (string) ( 4 + $i + $add );
			yield $row;
		}
	} )() );
};
$r218_list = static function ( int $add = 0 ): void {
	r10_csv( 'twin-c.csv', ( static function () use ( $add ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'sifra'    => sprintf( 'TW-%05d', $i ),
				'vpc'      => number_format( 200 + $i, 2, '.', '' ),
				'kolicina' => (string) ( 99 + $i + $add ),
			);
		}
	} )() );
};
$r218_catalog();
$r218_list();

$answer = r10_connect( R218_S, 'R218 istoimena polja', 'twin-k.csv', 'twin-c.csv', array( 'Odabrano' ) );
$id     = r10_id( R218_S );
$links  = r15_links( R218_S );
$twin   = Source_Fields::id( 'cjenik', 'kolicina' );

$settings = static fn(): array => (array) json_decode( (string) Connections::find( R218_S )['settings'], true );
$pieces   = static function () use ( &$links ): array {
	wp_cache_flush();
	$out = array();

	foreach ( $links as $sku => $pid ) {
		clean_post_cache( $pid );
		$p           = wc_get_product( $pid );
		$out[ $sku ] = $p && $p->get_manage_stock() ? (int) $p->get_stock_quantity() : null;
	}

	ksort( $out );

	return $out;
};
$expect   = static function ( int $base ) use ( &$links ): array {
	$out = array();

	foreach ( array_keys( $links ) as $sku ) {
		$out[ $sku ] = $base + (int) substr( (string) $sku, 3 );
	}

	ksort( $out );

	return $out;
};
$save     = static function ( array $fields ) use ( $settings ): array {
	return r10_call( 'POST', '/v1/connections/' . R218_S . '/settings', array( 'categories' => (array) ( $settings()['categories'] ?? array() ), 'fields' => $fields, 'intake' => Settings::intake() ) );
};
$offers   = static function () use ( $id ): void {
	Queue::push( 'catalog_offers', array( 'connection' => $id ) );
	r15_stale( R218_S );
	r10_jobs();
	r10_sync( R218_S );
};
$base     = array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price' );
$vtwin    = Source_Fields::id( 'cjenik', 'vpc' );
// Hub price per SKU and the shop's regular price of the first product.
$prices   = static function () use ( $id ): array {
	$out = array();

	foreach ( Db::lists( 'SELECT sku, price FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( $id ) ) as $row ) {
		$out[ (string) $row[0] ] = (float) $row[1];
	}

	return $out;
};
$priced   = static function ( int $base ) use ( &$links ): array {
	$out = array();

	foreach ( array_keys( $links ) as $sku ) {
		$out[ (string) $sku ] = (float) ( $base + (int) substr( (string) $sku, 3 ) );
	}

	ksort( $out );

	return $out;
};
$shop_price = static function () use ( &$links ): float {
	wp_cache_flush();

	return (float) wc_get_product( $links['TW-00001'] )->get_regular_price();
};

// --- 1. Two fields, each with its own sample. ---
$catalog = r10_call( 'GET', '/v1/connections/' . R218_S . '/catalog' );
$rows    = array();

foreach ( (array) ( $catalog['fields'] ?? array() ) as $row ) {
	$rows[ (string) ( $row['key'] ?? '' ) ][] = $row;
}

$own   = $rows['kolicina'][0] ?? array();
$other = $rows[ $twin ][0] ?? array();
r10_check(
	20 === count( $links ) && 1 === count( $rows['kolicina'] ?? array() ) && 1 === count( $rows[ $twin ] ?? array() )
	&& (int) ( $own['sample'] ?? 0 ) < 100 && (int) ( $other['sample'] ?? 0 ) >= 100
	&& 'kolicina' === (string) ( $own['label'] ?? '' ) && 'kolicina' === (string) ( $other['label'] ?? '' )
	&& (string) ( $own['source'] ?? '' ) !== (string) ( $other['source'] ?? '' ),
	'kartica Polja: kolicina iz kataloga i iz cjenika su dva retka, svaki s vlastitim izvorom i primjerom',
	wp_json_encode( array( count( $links ), $own['source'] ?? null, $own['sample'] ?? null, $other['source'] ?? null, $other['sample'] ?? null ) )
);
r10_check( array( 'kolicina' ) === (array) ( $settings()['stock_catalog'] ?? array() ) && array() === (array) ( $catalog['stock']['sources'] ?? array( 'x' ) ), 'mapiranje kataloškog polja sprema izvor (stock_catalog), potvrda nije potrebna', wp_json_encode( array( $settings()['stock_catalog'] ?? null, $catalog['stock']['sources'] ?? null ) ) );

// --- 2. Full import: the catalog's pieces. ---
r10_check( $expect( 4 ) === $pieces(), 'puni uvoz: količina iz kataloga (ne iz istoimenog stupca cjenika)', wp_json_encode( array_slice( $pieces(), 0, 3 ) ) );

// --- 3. Preview of the rules: the catalog's values. ---
$fields  = $base + array( 'kolicina' => 'stock_quantity' );
$preview = Api::stock_preview( R218_S, $fields, array(), array() );
$seen    = array_keys( array_column( (array) ( $preview['values']['kolicina']['list'] ?? array() ), 0, 0 ) );
r10_check( array() !== $seen && max( array_map( 'intval', $seen ) ) < 100, 'pregled pravila čita katalog (vrijednosti 5–24)', wp_json_encode( array_slice( $seen, 0, 5 ) ) );

// Stock status rule on the catalog field: preview and import read the same source.
$status_fields = $base + array( 'kolicina' => 'stock_status' );
$rules         = array(
	'groups'  => array(
		array(
			'result' => 'instock',
			'when'   => array( array( 'field' => 'kolicina', 'op' => '>=', 'value' => '15' ) ),
		),
	),
	'default' => 'outofstock',
);
$preview = Api::stock_preview( R218_S, $status_fields, $rules, array() );
r10_check( 10 === (int) ( $preview['totals']['instock'] ?? -1 ) && 10 === (int) ( $preview['totals']['outofstock'] ?? -1 ), 'pregled pravila zalihe (kolicina ≥ 15) nad katalogom: 10 na zalihi, 10 nema', wp_json_encode( $preview['totals'] ?? null ) );

// --- 4. Regular price and stock pass: the price list changes, the catalog's pieces stay. ---
$r218_list( 50 );
$offers();
r10_check( $expect( 4 ) === $pieces(), 'redovita sinkronizacija cijena i zaliha: promjena cjenika ne mijenja količinu iz kataloga', wp_json_encode( array_slice( $pieces(), 0, 3 ) ) );
r10_check( 'vpc' === ( $settings()['price_catalog'] ?? '' ) && $priced( 10 ) === $prices() && $shop_price() < 100, 'cijena mapirana na vpc kataloga: prolaz cjenika upisuje vpc kataloga, ne istoimeni vpc cjenika', wp_json_encode( array( $settings()['price_catalog'] ?? null, array_slice( $prices(), 0, 2 ), $shop_price() ) ) );

// The catalog changes: the catalog's new pieces.
$r218_catalog( 3 );
r15_stale( R218_S );
r10_refresh( R218_S );
r10_sync( R218_S );
r10_check( $expect( 7 ) === $pieces(), 'promjena kataloga mijenja količinu (novija vrijednost istog izvora i polja)', wp_json_encode( array_slice( $pieces(), 0, 3 ) ) );

// --- 5. The price list's field mapped: the price list's pieces, following the price list. ---
$base_c = array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => '', $vtwin => 'regular_price' );
$answer = $save( $base_c + array( 'kolicina' => '', $twin => 'stock_quantity' ) );
r10_jobs();
Import::start( R218_S );
r10_imports();
r10_check( ! isset( $answer['error'] ) && ! isset( $settings()['stock_catalog'] ) && $expect( 149 ) === $pieces(), 'mapiran redak iz cjenika: količina iz cjenika', wp_json_encode( array( $answer['error'] ?? null, $settings()['stock_catalog'] ?? null, array_slice( $pieces(), 0, 3 ) ) ) );
$preview = Api::stock_preview( R218_S, $base + array( $twin => 'stock_quantity' ), array(), array() );
$seen    = array_keys( array_column( (array) ( $preview['values'][ $twin ]['list'] ?? array() ), 0, 0 ) );
r10_check( array() !== $seen && min( array_map( 'intval', $seen ) ) >= 149, 'pregled pravila čita cjenik kad je mapiran redak cjenika', wp_json_encode( array_slice( $seen, 0, 5 ) ) );

$r218_list( 70 );
$offers();
r10_check( $expect( 169 ) === $pieces(), 'redovita sinkronizacija prati novi cjenik', wp_json_encode( array_slice( $pieces(), 0, 3 ) ) );
r10_check( ! isset( $settings()['price_catalog'] ) && $priced( 200 ) === $prices() && $shop_price() > 200, 'cijena mapirana na redak vpc iz cjenika: cijena iz cjenika', wp_json_encode( array( array_slice( $prices(), 0, 2 ), $shop_price() ) ) );

// The price list file unreadable: the catalog's same-named column is never used instead.
r10_status( 'twin-c.csv', 500 );
$offers();
r10_status( 'twin-c.csv', 0 );
r10_check( $expect( 169 ) === $pieces(), 'nedostupan cjenik: količina ostaje zadnja iz cjenika, katalog se ne koristi umjesto njega', wp_json_encode( array_slice( $pieces(), 0, 3 ) ) );

// --- 6. A mapping stored before 2.1.8 (no stock_catalog, no price_catalog): reads as it did, the card asks to confirm. ---
$stored                   = $settings();
$stored['fields']         = $base + array( 'kolicina' => 'stock_quantity' );
$stored['stock_quantity'] = array( 'kolicina' );
unset( $stored['stock_catalog'], $stored['price_catalog'] );
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored ), $id ) );
Feed::forget_keeps();
$before   = $pieces();
$catalog  = r10_call( 'GET', '/v1/connections/' . R218_S . '/catalog' );
r10_check( array( 'kolicina' ) === (array) ( $catalog['stock']['sources'] ?? array() ) && 'vpc' === ( $catalog['price_source'] ?? '' ) && $before === $pieces(), 'staro mapiranje: kartica traži potvrdu izvora zalihe i cijene, proizvodi nepromijenjeni', wp_json_encode( array( $catalog['stock']['sources'] ?? null, $catalog['price_source'] ?? null ) ) );
$preview = Api::stock_preview( R218_S, $base + array( 'kolicina' => 'stock_quantity' ), array(), array() );
$seen    = array_keys( array_column( (array) ( $preview['values']['kolicina']['list'] ?? array() ), 0, 0 ) );
r10_check( array() !== $seen && max( array_map( 'intval', $seen ) ) < 100 && $before === $pieces(), 'pregled pokazuje što bi spremanje čitalo (katalog), bez upisa', wp_json_encode( array_slice( $seen, 0, 5 ) ) );

// Until the shop saves, the price list's values are used as before 2.1.8 (no silent change).
$r218_list( 80 );
$offers();
r10_check( $expect( 179 ) === $pieces() && $priced( 200 ) === $prices(), 'do potvrde: redovita sinkronizacija radi kao prije 2.1.8 (vrijednosti iz cjenika)', wp_json_encode( array( array_slice( $pieces(), 0, 2 ), array_slice( $prices(), 0, 2 ) ) ) );

// Saving without the confirmation keeps the old source (2.1.8: an unrelated save never confirms it).
$answer = $save( $base + array( 'kolicina' => 'stock_quantity' ) );
r10_jobs();
$catalog = r10_call( 'GET', '/v1/connections/' . R218_S . '/catalog' );
r10_check( ! isset( $answer['error'] ) && ! isset( $settings()['stock_catalog'] ) && ! isset( $settings()['price_catalog'] ) && array( 'kolicina' ) === (array) ( $catalog['stock']['sources'] ?? array() ) && 'vpc' === ( $catalog['price_source'] ?? '' ), 'spremanje bez potvrde ne mijenja izvor; obavijest ostaje', wp_json_encode( array( $answer['error'] ?? null, $settings()['stock_catalog'] ?? null, $catalog['stock']['sources'] ?? null, $catalog['price_source'] ?? null ) ) );

$answer = r10_call( 'POST', '/v1/connections/' . R218_S . '/settings', array( 'categories' => (array) ( $settings()['categories'] ?? array() ), 'fields' => $base + array( 'kolicina' => 'stock_quantity' ), 'intake' => Settings::intake(), 'confirm_sources' => true ) );
r10_jobs();
Import::start( R218_S );
r10_imports();
$offers();
$catalog = r10_call( 'GET', '/v1/connections/' . R218_S . '/catalog' );
r10_check( ! isset( $answer['error'] ) && array( 'kolicina' ) === (array) ( $settings()['stock_catalog'] ?? array() ) && array() === (array) ( $catalog['stock']['sources'] ?? array( 'x' ) ) && '' === ( $catalog['price_source'] ?? 'x' ) && 'vpc' === ( $settings()['price_catalog'] ?? '' ) && $expect( 7 ) === $pieces() && $priced( 10 ) === $prices(), 'nakon potvrde i spremanja: izvori zapamćeni, količina i cijena iz kataloga', wp_json_encode( array( $answer['error'] ?? null, $catalog['stock']['sources'] ?? null, array_slice( $pieces(), 0, 3 ) ) ) );


r10_summary();
