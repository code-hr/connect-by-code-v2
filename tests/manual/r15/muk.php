<?php
/**
 * R15 MUK as an own supplier (Custom, link) in the isolated WordPress of korak-r15.sh: the XML catalog
 * (podjetje/izdelki/izdelek) a shop already downloaded (local hub, 7. 12. 2026.), over https only. MUK is
 * never called; the address is made up and carries no credentials. Photos (cdn.myshopamine.com): r15/lib.php.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Activity;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Images;
use ConnectByCode\Hub\Connections as Hub_Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Import;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';

const R15_S     = 'c00000031';
const R15_URL   = 'https://b2b.muk.com.hr/r15/katalog.xml';
const R15_PATHS = array( 'Keyboard and mouse', 'Monitors', 'Projectors' );

r15_route(
	static fn( string $host, string $path ): array => 'b2b.muk.com.hr' !== $host ? array( 'refused', '' ) : ( '/r15/katalog.xml' === $path ? array( 'api:katalog', R10_FEEDS . '/muk-katalog.xml' ) : ( '/r15/cjenik.xml' === $path ? array( 'api:cjenik', R10_FEEDS . '/muk-cjenik.xml' ) : array( 'refused', '' ) ) ),
	static fn( string $host ): bool => 'cdn.myshopamine.com' === $host
);

function r15_edit( callable $edit ): void {
	$file = R10_FEEDS . '/muk-katalog.xml';
	file_put_contents( $file, $edit( (string) file_get_contents( $file ) ) );
}

/** @return string[] Mapped photo addresses of a catalog row: main first, then the gallery. */
function r15_photos( array $row ): array {
	$c    = (array) json_decode( (string) $row['content'], true );
	$main = array_slice( Images::urls( $c['slikavelika'] ?? null ), 0, 1 );

	return array_values( array_unique( array_merge( $main, Images::urls( $c['dodatneslike'] ?? null ) ) ) );
}

$t0 = microtime( true );

// --- 1. Connection, structure, keys. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => R15_S, 'credentials' => array( 'label' => 'MUK', 'mode' => 'link', 'url' => R15_URL ) ) );
r10_jobs();
$probe = (array) ( r10_call( 'GET', '/v1/connections/' . R15_S )['connection']['probe'] ?? array() );
$conn  = Db::row( 'SELECT status FROM {connections} WHERE supplier = ?', array( R15_S ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ) && 643 === (int) ( $probe['count'] ?? 0 ), 'povezivanje (https, bez pristupnih podataka u adresi): struktura prepoznata, 643 zapisa', wp_json_encode( array( $conn, $probe['count'] ?? null ) ) );
$keys = (array) ( $probe['keys'] ?? array() );
r10_check( array() === array_diff( array( 'izdelekid', 'sku', 'bar', 'izdelekime', 'nabavnacena', 'kategorija', 'blagovnaznamka', 'zaloga', 'slikavelika', 'dodatneslike' ), $keys ), 'svi stupci MUK-a ponuđeni za ključeve', count( $keys ) . ' ključeva' );
$guess = (array) ( $probe['guess'] ?? array() );
r10_check( array( 'sku' => 'sku', 'name' => 'izdelekime', 'price' => 'nabavnacena', 'category' => 'kategorija', 'brand' => 'blagovnaznamka', 'stock' => 'zaloga' ) === $guess, 'prijedlog ključeva (zajedničko prepoznavanje naziva, slovenski)', wp_json_encode( $guess ) );

$keyed = r10_call( 'POST', '/v1/connections/' . R15_S . '/keys', $guess ); // The merchant accepts the suggestion.
$start = microtime( true );
$jobs  = r10_jobs();
$view  = r10_call( 'GET', '/v1/connections/' . R15_S . '/catalog' );
$cat   = r10_catalog( R15_S );
r10_check( ! isset( $keyed['error'] ) && 'ready' === $cat['status'] && (int) $cat['products'] > 600, 'katalog nakon ključeva obrađen iz preuzete datoteke', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija, ' . $cat['brands'] . ' brendova' );
r15_info( sprintf( 'obrada: %.1f s, vrh %.0f MB; poslovi %s', microtime( true ) - $start, memory_get_peak_usage() / 1048576, implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) ) );
$req = r15_requests( $mark );
r10_check( 1 === ( $req['api:katalog'] ?? 0 ) && ! isset( $req['refused'] ), 'jedan zahtjev: provjera i katalog dijele preuzimanje', wp_json_encode( $req ) );

$tree = array();

foreach ( Db::rows( 'SELECT category_id, path FROM {catalog_categories} WHERE connection_id = ?', array( r10_id( R15_S ) ) ) as $node ) {
	foreach ( R15_PATHS as $name ) {
		if ( (string) $node['path'] === $name || str_ends_with( (string) $node['path'], ' › ' . $name ) ) {
			$tree[ (string) $node['category_id'] ] = (string) $node['path'];
		}
	}
}

define( 'R15_CHOICE', array_map( 'strval', array_keys( $tree ) ) );
r10_check( 3 === count( $tree ), 'kategorije iz <kategorija>', wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) );

// --- 2. Mapping: the suggestion plus photos (slikaVelika → main, dodatneSlike → gallery). ---
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r15_info( 'preporučeno mapiranje: ' . wp_json_encode( $suggest ) );
$want = array(
	'sku'            => 'sku',
	'izdelekime'     => 'name',
	'nabavnacena'    => 'regular_price',
	'zaloga'         => 'stock_quantity',
	'blagovnaznamka' => 'brand',
	'bar'            => 'global_unique_id',
	'opis'           => 'description',
	'slikavelika'    => 'image',
	'dodatneslike'   => 'gallery',
);
r10_check( $want == array_intersect_key( $suggest, $want ) && array() === array_diff_key( $suggest, $want ), 'prijedlog mapiranja: ključevi, EAN (bar), opis, slikaVelika → Slika proizvoda, dodatneSlike → Galerija; bez slikaMala, PPC, izdelekID, numeriranih slika', wp_json_encode( $suggest ) );
r10_check( count( (array) $view['fields'] ) >= 40 && in_array( 'izdelekIme', array_column( (array) $view['fields'], 'label' ), true ), 'sva izvorna polja pod izvornim nazivima', count( (array) $view['fields'] ) . ' polja' );
$map = $suggest; // The merchant saves the suggestion.
$answer = r10_call( 'POST', '/v1/connections/' . R15_S . '/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $map, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( R15_S, array( 'label' => 'MUK', 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( R15_CHOICE ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => true ) );
r10_check( ! isset( $answer['error'] ), 'spremanje mapiranja (glavna + galerija) i odabira', (string) ( $answer['error'] ?? '' ) );
$again = r10_call( 'GET', '/v1/connections/' . R15_S . '/catalog' );
$after = array_filter( array_column( (array) ( $again['fields'] ?? array() ), 'target', 'key' ), static fn( $t ) => '' !== $t && array() !== $t );
r10_check( array() === $after && $map == (array) ( $again['settings']['fields'] ?? array() ), 'nakon spremanja nema prijedloga: spremljeno mapiranje se ne mijenja', wp_json_encode( $after ) );

// --- 3. First import. ---
$rows   = r15_catalog_rows( R15_S );
$choice = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R15_CHOICE, true ) );
$expect = array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() !== Images::urls( json_decode( (string) $r['content'], true )['slikavelika'] ?? null ) );
$start  = microtime( true );
Import::start( R15_S );
r10_imports();
$links = r15_links( R15_S );
r15_info( sprintf( 'odabir %d, na zalihi s fotografijom %d; prvi uvoz %.1f s', count( $choice ), count( $expect ), microtime( true ) - $start ) );
r10_check( count( $links ) === count( $expect ) && count( $links ) > 0 && array() === array_diff_key( $links, $expect ), 'uvezeni proizvodi odabira na zalihi (V1: bez zalihe se ne stvara)', count( $links ) . ' / ' . count( $expect ) );

$bar = static fn( string $s ): string => (string) ( json_decode( (string) $rows[ $s ]['content'], true )['bar'] ?? '' );
$sku = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => '' !== $bar( $s ), ARRAY_FILTER_USE_BOTH ) );
wp_cache_flush();
$p = wc_get_product( $links[ $sku ] );
r15_info( 'primjer ' . $sku . ': ' . $p->get_name() . ' | ' . implode( ', ', wp_get_post_terms( $p->get_id(), 'product_cat', array( 'fields' => 'names' ) ) ) . ' | brend ' . implode( ', ', wp_get_post_terms( $p->get_id(), 'product_brand', array( 'fields' => 'names' ) ) ) );
r10_check( $p->get_sku() === $sku && $p->get_global_unique_id() === $bar( $sku ), 'SKU (šifra sa „/”) i EAN (bar)', $p->get_sku() . ' / ' . $p->get_global_unique_id() );
r10_check( (float) $p->get_regular_price() > (float) $rows[ $sku ]['price'] && 'instock' === $p->get_stock_status() && (int) $p->get_stock_quantity() === (int) $rows[ $sku ]['stock'], 'cijena kroz marže, količina iz <zaloga>', $rows[ $sku ]['price'] . ' → ' . $p->get_regular_price() . ', ' . $p->get_stock_quantity() );
r10_check( 1 <= count( wp_get_post_terms( $p->get_id(), 'product_cat' ) ) && 1 <= count( wp_get_post_terms( $p->get_id(), 'product_brand' ) ), 'kategorija i brend u WooCommerceu', '' );

// --- 4. Photos: slikaVelika main, dodatneSlike gallery in order, originals only, no duplicates. ---
$mark  = r15_mark();
$start = microtime( true );
r15_media();
$req  = r15_requests( $mark );
$want = array();

foreach ( $links as $s => $id ) {
	foreach ( r15_photos( $rows[ $s ] ) as $url ) {
		$want[ $url ] = true;
	}
}

r15_info( sprintf( 'fotografije: %d jedinstvenih adresa za %d proizvoda; zahtjevi %s; %.1f s', count( $want ), count( $links ), wp_json_encode( $req ), microtime( true ) - $start ) );
r10_check( ! ( R15_PHOTOS || R15_FAKE ) || count( $want ) === ( $req['photo-cache'] ?? 0 ) + ( $req['photo-missing'] ?? 0 ), 'jedan zahtjev po jedinstvenoj adresi (adrese s ?fors3=yes)', ( ( $req['photo-cache'] ?? 0 ) + ( $req['photo-missing'] ?? 0 ) ) . ' / ' . count( $want ) );

if ( R15_PHOTOS || R15_FAKE ) {
	$atts                      = r15_attachments();
	[ $sizes, $files, $extra ] = r15_originals( $atts );
	$shas                      = array_unique( array_map( static fn( $a ) => (string) get_post_meta( $a, Product_Media::SHA, true ), $atts ) );
	r10_check( count( $shas ) === count( $atts ) && count( $atts ) <= count( $want ), 'bez duplikata: jedan privitak po sadržaju', count( $atts ) . ' privitaka, ' . count( $want ) . ' adresa' );
	r10_check( 0 === $sizes && 0 === $extra && count( $atts ) === $files, 'samo originali: bez dodatnih veličina i -scaled kopija', "veličina $sizes, datoteka $files" );
	$bad = array();

	foreach ( $links as $s => $id ) {
		$urls = r15_photos( $rows[ $s ] );
		$got  = array_merge( array( (int) get_post_thumbnail_id( $id ) ), wc_get_product( $id )->get_gallery_image_ids() );
		$src  = array_map( static fn( $a ) => (array) get_post_meta( (int) $a, Product_Media::SOURCE, false ), $got );

		foreach ( $urls as $i => $url ) {
			if ( ! in_array( $url, $src[ $i ] ?? array(), true ) ) {
				$bad[] = $s;
				break;
			}
		}

		if ( count( $got ) !== count( $urls ) ) {
			$bad[] = $s;
		}
	}

	$gallery = count( array_filter( $links, static fn( $id ) => array() !== wc_get_product( $id )->get_gallery_image_ids() ) );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), array_values( $links ) ) ), false );
	update_option( 'r15_galleries', array_combine( array_values( $links ), array_map( static fn( $id ) => wc_get_product( $id )->get_gallery_image_ids(), array_values( $links ) ) ), false );
	r10_check( array() === $bad && $gallery > 0, 'glavna = slikaVelika, galerija = dodatneSlike redom', count( $bad ) . ' odstupanja, ' . $gallery . ' proizvoda s galerijom: ' . wp_json_encode( array_slice( array_unique( $bad ), 0, 3 ) ) );
} else {
	r10_check( 0 === r15_counts()[2], 'bez odobrenja nijedna fotografija ne izlazi iz testa, nema privitaka' );
}

// --- 5. Statuses, counters, log. ---
Activity::forget();
$admin = array_values( array_filter( Imports::rows(), static fn( $r ) => R15_S === $r['id'] ) )[0] ?? array();
r10_check( count( $links ) === $admin['products'] && (int) $cat['products'] === $admin['catalog']['products'] && count( $choice ) === $admin['catalog']['selected'], 'brojači: u trgovini / katalog / u odabiru', $admin['products'] . ' / ' . $admin['catalog']['products'] . ' / ' . $admin['catalog']['selected'] );
r15_info( 'oznaka: ' . $admin['status']['label'] . ' — ' . str_replace( "\n", ' | ', (string) $admin['status']['title'] ) );
$log = array_unique( array_column( r10_log( R15_S, 0 ), 'event' ) );
r10_check( in_array( 'connection.ok', $log, true ) && in_array( 'catalog.ok', $log, true ) && in_array( 'import.full', $log, true ), 'log: povezivanje, katalog, uvoz', implode( ', ', $log ) );

// --- 6. Same catalog again: nothing saved, no photo asked for. ---
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( R15_S );
r10_refresh( R15_S );
r10_jobs();
r10_sync( R15_S );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
$req = r15_requests( $mark );
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0 && 1 === ( $req['api:katalog'] ?? 0 ) && ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ), 'ponovna sinkronizacija: 1 zahtjev za katalog, 0 spremanja, 0 privitaka, bez fotografija', sprintf( '%d/%d/%d %s', $n1 - $n0, $s1 - $s0, $a1 - $a0, wp_json_encode( $req ) ) );

// --- 7. Controlled copy: two prices and one stock in the selection, one price outside it. ---
$pick    = array_slice( array_keys( $links ), 0, 3 );
$outside = (string) array_key_first( array_filter( $rows, static fn( $r ) => ! in_array( $r['category_id'], R15_CHOICE, true ) && (int) $r['available'] > 0 ) );
$q       = static fn( string $code ): string => '<sku>' . preg_quote( $code, '#' ) . '</sku>';
r15_edit(
	static function ( string $xml ) use ( $pick, $outside, $q ): string {
		foreach ( array( $pick[0], $pick[1], $outside ) as $code ) {
			$xml = (string) preg_replace_callback( '#(' . $q( $code ) . '.*?<nabavnaCena>)([0-9.]+)(</nabavnaCena>)#s', static fn( $m ) => $m[1] . number_format( (float) $m[2] + 1.11, 2, '.', '' ) . $m[3], $xml, 1 );
		}

		return (string) preg_replace( '#(' . $q( $pick[2] ) . '.*?<zaloga>)[^<]*(</zaloga>)#s', '${1}0${2}', $xml, 1 );
	}
);
$before = array_map( static fn( $s ) => wc_get_product( $links[ $s ] )->get_regular_price(), $pick );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( R15_S );
r10_refresh( R15_S );
r10_jobs();
r10_sync( R15_S );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$after = array_map( static fn( $s ) => wc_get_product( $links[ $s ] ), $pick );
r10_check( $after[0]->get_regular_price() !== $before[0] && $after[1]->get_regular_price() !== $before[1] && 'instock' !== $after[2]->get_stock_status(), 'promijenjene cijene upisane, zaliha 0 = nije na zalihi', wp_json_encode( array( $before, array_map( static fn( $p ) => $p->get_regular_price() . ' ' . $p->get_stock_status() . ' ' . $p->get_status(), $after ) ) ) );
r10_check( 0 === $n1 - $n0 && $s1 - $s0 <= 3 && 0 === $a1 - $a0, 'spremljeni samo promijenjeni proizvodi odabira (proizvod izvan odabira ne)', 'spremanja ' . ( $s1 - $s0 ) . ', zahtjevi ' . wp_json_encode( r15_requests( $mark ) ) );

// --- 8. One name changes; photos are not fetched again. ---
$renamed = $pick[0];
r15_edit( static fn( string $xml ): string => (string) preg_replace( '#(' . $q( $renamed ) . '.*?<izdelekIme>)#s', '${1}R15 ', $xml, 1 ) );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( R15_S );
r10_refresh( R15_S );
r10_jobs();
r10_sync( R15_S );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$req = r15_requests( $mark );
r10_check( str_starts_with( wc_get_product( $links[ $renamed ] )->get_name(), 'R15 ' ) && $s1 - $s0 >= 1 && $s1 - $s0 <= 2, 'promijenjen naziv upisan, ostali nespremljeni', 'spremanja ' . ( $s1 - $s0 ) );
r10_check( ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ) && 0 === $a1 - $a0, 'promjena sadržaja bez promjene fotografija ne preuzima fotografije', wp_json_encode( $req ) );

// --- 8b. 2.1.4: a source read whole says "none", one not read whole says nothing. ---
// MUK's catalog is read whole: a record without dodatneSlike is a product with its main photo only (V1).
$solo = array_values( array_filter( array_keys( $links ), static fn( $s ) => ! array_key_exists( 'dodatneslike', (array) json_decode( (string) $rows[ $s ]['content'], true ) ) ) );
r10_check( array() !== $solo, '2.1.4: zapis bez dodatneSlike (izvor pročitan) stvoren s glavnom fotografijom', count( $solo ) . ' takvih proizvoda: ' . implode( ', ', array_slice( $solo, 0, 4 ) ) );
$none = array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() === r15_photos( $r ) );
r10_check( array() === array_intersect_key( $none, $links ), '2.1.4: proizvod stvarno bez ijedne fotografije se ne stvara (preskoči bez fotografije)', count( $none ) . ' bez fotografije, ' . count( array_intersect_key( $none, $links ) ) . ' stvoreno' );

$conn = r10_id( R15_S );
/** @return string[] Photo addresses the shop asks for a product (its request in cbc_products.images). */
$asked = static function ( string $sku ): array {
	global $wpdb;
	$raw  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT images FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R15_S, $sku ) );
	$urls = array();
	$json = (array) json_decode( $raw, true );
	array_walk_recursive( $json, static function ( $v, $k ) use ( &$urls ) { if ( 'url' === $k ) { $urls[] = (string) $v; } } );
	return array_values( array_unique( $urls ) );
};
$column = static function ( string $sku ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT(COALESCE(images, 'NULL'), '|', product_id) FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R15_S, $sku ) );
};
$g = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => count( r15_photos( $rows[ $s ] ) ) > 2, ARRAY_FILTER_USE_BOTH ) );
r10_check( '' !== $g && count( $asked( $g ) ) === count( r15_photos( $rows[ $g ] ) ), '2.1.4: proizvod s galerijom traži glavnu i galeriju', $g . ' ' . count( $asked( $g ) ) );

// A second file of the own supplier that cannot be joined to the catalog (no common code): read, unread.
file_put_contents( R10_FEEDS . '/muk-cjenik.xml', '<?xml version="1.0" encoding="UTF-8"?><cjenik>' . implode( '', array_map( static fn( $i ) => '<artikl><oznaka>ZZ-R15-' . $i . '</oznaka><iznos>' . ( 10 + $i ) . '.50</iznos></artikl>', range( 1, 40 ) ) ) . '</cjenik>' );
Hub_Connections::merge_credentials( $conn, array( 'offers_url' => 'https://b2b.muk.com.hr/r15/cjenik.xml' ) );
$log0 = r10_log_last();
$mark = r15_mark();
r15_stale( R15_S );
r10_refresh( R15_S );
$req = r15_requests( $mark );
r10_check( array( 'cjenik' ) === Gaps::unread_of( $conn ) && 1 === ( $req['api:cjenik'] ?? 0 ), '2.1.4: vlastiti dobavljač, cjenik bez zajedničke šifre = nepročitan izvor', wp_json_encode( array( Gaps::unread_of( $conn ), $req ) ) );
$events = array_column( r10_log( R15_S, $log0 ), 'event' );
r10_check( 1 === count( array_keys( $events, 'connection.partial', true ) ) && '' !== Gaps::unread_message( R15_S ), '2.1.4: jedan zapis u logu i upozorenje na stranici dobavljača', wp_json_encode( array( $events, Gaps::unread_message( R15_S ) ) ) );

// The gallery column as the price file's: its value, present or explicitly empty, is unknown now.
$gallery_key = 'dodatneslike';
$was_source  = (string) Db::value( 'SELECT source FROM {catalog_fields} WHERE connection_id = ? AND field_key = ?', array( $conn, $gallery_key ) );
r10_check( 'katalog' === $was_source, '2.1.4: registar zna izvor stupca galerije', $was_source );
Db::run( 'UPDATE {catalog_fields} SET source = ? WHERE connection_id = ? AND field_key = ?', array( 'cjenik', $conn, $gallery_key ) );
$item = Feed::items( $conn, (array) json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $conn ) ), true ), array( $g ) )[0] ?? array();
$main = array_slice( r15_photos( $rows[ $g ] ), 0, 1 );
r10_check( ! empty( $item['photos_unknown'] ) && $main === array_column( (array) ( $item['images'] ?? array() ), 'url' ), '2.1.4: polje iz nepročitanog izvora je nepoznato, poznati dio je glavna fotografija', wp_json_encode( array( $item['photos_unknown'] ?? null, $item['images'] ?? null ) ) );
Db::run( 'UPDATE {catalog_products} SET content = JSON_SET(content, ?, ?) WHERE connection_id = ? AND sku = ? AND JSON_VALID(content)', array( '$.' . $gallery_key, '', $conn, $g ) );
$item = Feed::items( $conn, (array) json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $conn ) ), true ), array( $g ) )[0] ?? array();
r10_check( ! empty( $item['photos_unknown'] ), '2.1.4: eksplicitno prazna vrijednost iz nepročitanog izvora nije potvrda „nema fotografija”', wp_json_encode( $item['photos_unknown'] ?? null ) );

// The whole choice written again: products keep their photo requests and photos; nothing is removed.
$before = array_combine( array_keys( $links ), array_map( $column, array_keys( $links ) ) );
$thumbs = array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), $links );
$galls  = array_map( static fn( $id ) => wc_get_product( $id )->get_gallery_image_ids(), $links );
$mark   = r15_mark();
Import::request_rewrite( R15_S );
r10_sync( R15_S );
Import::start( R15_S );
r10_imports();
r15_media();
wp_cache_flush();
$changed = array_keys( array_diff_assoc( array_combine( array_keys( $links ), array_map( $column, array_keys( $links ) ) ), $before ) );
$moved   = array_keys( array_filter( $links, static fn( $id, $s ) => (int) get_post_thumbnail_id( $id ) !== $thumbs[ $s ] || wc_get_product( $id )->get_gallery_image_ids() !== $galls[ $s ], ARRAY_FILTER_USE_BOTH ) );
r10_check( array() === $changed && array() === $moved && ! isset( r15_requests( $mark )['photo-refused'] ) && ! isset( r15_requests( $mark )['photo-cache'] ), '2.1.4: cijeli uvoz dok izvor nije pročitan: zahtjevi za fotografije i fotografije nepromijenjeni', wp_json_encode( array( $changed, $moved, r15_requests( $mark ) ) ) );

// A product made now (its WooCommerce product and link are gone): created with the known main photo only.
global $wpdb;
wp_delete_post( $links[ $g ], true );
$wpdb->delete( $wpdb->prefix . 'cbc_products', array( 'supplier' => R15_S, 'sku' => $g ) );
// As Product_Writer::forget() does: the local hub hears the shop no longer keeps it (else a full run with fit skips it).
ConnectByCode\Import\Held::drop( R15_S, $g );
ConnectByCode\Import\Held::flush();
delete_option( 'cbc_since_' . R15_S ); // A full import, as the first one: the whole choice, missing products made.
Import::start( R15_S );
r10_imports();
$made = r15_links( R15_S )[ $g ] ?? 0;
r10_check( $made > 0 && $main === $asked( $g ), '2.1.4: novi proizvod s poznatom glavnom fotografijom se stvara (bez nepoznate galerije)', $made . ' ' . wp_json_encode( $asked( $g ) ) );

// The price file joined again (here: gone) and the gallery back in the catalog: the next refresh reads
// every source whole, and the new product gets its gallery.
// 2.1.7: the source read again while the shop paused the supplier: the hub prepares, the shop is untouched.
$at    = static fn( string $sku ): string => (string) Db::value( 'SELECT content_changed_at FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $conn, $sku ) );
$free  = (string) Db::value( 'SELECT p.sku FROM {catalog_products} AS p WHERE p.connection_id = ? AND p.active = 1 AND NOT EXISTS (SELECT 1 FROM {connection_held} AS h WHERE h.connection_id = p.connection_id AND h.sku = p.sku) ORDER BY p.sku LIMIT 1', array( $conn ) );
$free0 = $at( $free );
Db::run( 'UPDATE {catalog_fields} SET source = ? WHERE connection_id = ? AND field_key = ?', array( 'katalog', $conn, $gallery_key ) );
Hub_Connections::merge_credentials( $conn, array( 'offers_url' => '' ) );
$paused = ConnectByCode\Suppliers\Slots::pause( R15_S, true );
sleep( 1 );
$start = gmdate( 'Y-m-d H:i:s' );
r15_stale( R15_S );
r10_refresh( R15_S );
r10_sync( R15_S );
r10_imports();
r15_media();
$paused_g = $asked( $g );
r10_check( true === $paused && array() === Gaps::unread_of( $conn ) && $main === $paused_g && $at( $g ) >= $start && $free0 === $at( $free ), '2.1.7: izvor ponovno pročitan dok je dobavljač pauziran: trgovina se ne mijenja; proizvodi trgovine označeni za ponovno slanje, ostali ne', wp_json_encode( array( $paused, $paused_g, $at( $g ), $start, $free, $free0 === $at( $free ) ) ) );
ConnectByCode\Suppliers\Slots::pause( R15_S, false );
r10_sync( R15_S );
r10_imports();
r15_media();
wp_cache_flush();
r10_check( array() === Gaps::unread_of( $conn ) && '' === Gaps::unread_message( R15_S ) && r15_photos( $rows[ $g ] ) === $asked( $g ), '2.1.4: izvor ponovno pročitan: upozorenje nestaje, novi proizvod traži i galeriju redom', wp_json_encode( array( Gaps::unread_of( $conn ), $asked( $g ) ) ) );

// 2.1.7: a source read again with the same data: the shop's products go out once, nothing is saved, no
// photo is asked again, and the next refresh sends nothing more.
$links = r15_links( R15_S );
$state = static function () use ( $links, $column ): array {
	wp_cache_flush();
	$out = array();
	foreach ( $links as $sku => $id ) {
		$out[ $sku ] = array( (string) get_post_field( 'post_modified_gmt', $id ), $column( $sku ) );
	}
	return $out;
};
$before = $state();
$all    = (array) get_option( 'cbc_source_unread', array() );
$all[ $conn ] = array( 'cjenik' );
update_option( 'cbc_source_unread', $all, false );
sleep( 1 );
$start = gmdate( 'Y-m-d H:i:s' );
$mark  = r15_mark();
r15_stale( R15_S );
r10_refresh( R15_S );
$held_bumped = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} AS p JOIN {connection_held} AS h ON h.connection_id = p.connection_id AND h.sku = p.sku WHERE p.connection_id = ? AND p.active = 1 AND p.content_changed_at >= ?', array( $conn, $start ) );
$held_all    = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} AS p JOIN {connection_held} AS h ON h.connection_id = p.connection_id AND h.sku = p.sku WHERE p.connection_id = ? AND p.active = 1', array( $conn ) );
$free_bumped = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} AS p WHERE p.connection_id = ? AND p.active = 1 AND p.content_changed_at >= ? AND NOT EXISTS (SELECT 1 FROM {connection_held} AS h WHERE h.connection_id = p.connection_id AND h.sku = p.sku)', array( $conn, $start ) );
r10_sync( R15_S );
r10_imports();
r15_media();
$photos = 0;
foreach ( array_slice( is_file( R10_DIR . '/requests.log' ) ? (array) file( R10_DIR . '/requests.log' ) : array(), $mark ) as $line ) {
	$photos += str_starts_with( (string) ( ( (array) json_decode( (string) $line, true ) )['kind'] ?? '' ), 'photo' ) ? 1 : 0;
}
$moved = array_keys( array_diff_assoc( array_map( 'wp_json_encode', $state() ), array_map( 'wp_json_encode', $before ) ) );
sleep( 1 );
$again = gmdate( 'Y-m-d H:i:s' );
r15_stale( R15_S );
r10_refresh( R15_S );
$rebumped = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND content_changed_at >= ?', array( $conn, $again ) );
r10_check( $held_all > 0 && $held_bumped === $held_all && 0 === $free_bumped && array() === $moved && 0 === $photos && 0 === $rebumped, '2.1.7: isti izvor ponovno pročitan: proizvodi trgovine jednom poslani, nijedan spremljen, nijedna fotografija ponovno, sljedeće osvježavanje ništa', wp_json_encode( array( $held_bumped, $held_all, $free_bumped, $moved, $photos, $rebumped ) ) );
$links = r15_links( R15_S );

// --- 9. Plain http (no credentials; answered by the test): accepted as in V1 and the Hub. Basic login over http is the owner's decision. ---
$mark  = r15_mark();
$plain = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'c00000032', 'credentials' => array( 'label' => 'MUK http', 'mode' => 'link', 'url' => 'http://b2b.muk.com.hr/r15/katalog.xml' ) ) );
r10_jobs();
$c2  = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'c00000032' ) );
$req = r15_requests( $mark );
r15_info( 'http adresa bez prijave (kao V1/Hub): ' . wp_json_encode( array( $plain['error'] ?? null, $c2 ) ) . ' zahtjevi ' . wp_json_encode( $req ) );

r15_info( sprintf( 'ukupno %.0f s; vrh memorije %.0f MB; zahtjevi: %s', microtime( true ) - $t0, memory_get_peak_usage() / 1048576, wp_json_encode( r15_requests() ) ) );
r15_no_missing();
r10_summary();
