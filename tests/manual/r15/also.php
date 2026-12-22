<?php
/**
 * R15 ALSO in the isolated WordPress of korak-r15.sh: the XML catalog (RecroKatalog) a shop already
 * downloaded (local hub, 7. 12. 2026.), without sFTP and SCI: those stay for the controlled final check
 * (the sFTP host key is not confirmed by ALSO). The ALSO API is never called; the login is made up.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Activity;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Db;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Import;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';

// Wired mice and keyboards, installation projectors, display warranties: Raspoloživo and Na upit mixed,
// one product without a photo address.
const R15_PATHS = array( 'Mouse & Keyboard - Wired', 'Installation Projectors', 'Display Warranty & Licences' );

r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'b2b.also.com' !== $host || '/invoke/ActDelivery_HTTP.Inbound/receiveXML_API' !== $path || 'all' !== ( $query['propertyId'] ?? '' ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:catalog', R10_FEEDS . '/also-catalog.xml' );
	},
	static fn( string $host ): bool => 'cdn.cs.1worldsync.com' === $host
);

function r15_edit( callable $edit ): void {
	$file = R10_FEEDS . '/also-catalog.xml';
	file_put_contents( $file, $edit( (string) file_get_contents( $file ) ) );
}

$t0 = microtime( true );

// --- 1. Connection (certificate), catalog, fields, categories. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'also', 'credentials' => array( 'access' => 'login', 'customer' => '100000', 'password' => 'sandbox-r15' ) ) );
$start = microtime( true );
$jobs  = r10_jobs();
$view  = r10_call( 'GET', '/v1/connections/also/catalog' );

if ( 'ready' !== ( $view['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/also/catalog' );
	$jobs = array_merge( $jobs, r10_jobs() );
	$view = r10_call( 'GET', '/v1/connections/also/catalog' );
}

$refresh = microtime( true ) - $start;
$cat     = r10_catalog( 'also' );
$conn    = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'also' ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ), 'povezivanje: prijava za XML prihvaćena (preuzimanje kataloga je provjera, odgovor iz testa)', wp_json_encode( $saved['error'] ?? $conn ) );
r10_check( 'ready' === $cat['status'] && (int) $cat['products'] > 11000, 'katalog iz spremljene datoteke obrađen', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija, ' . $cat['brands'] . ' brendova' );
r15_info( sprintf( 'obrada kataloga (10 MB XML): %.1f s, vrh memorije %.0f MB; poslovi: %s', $refresh, memory_get_peak_usage() / 1048576, implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) ) );
$req = r15_requests( $mark );
// The catalog download is the login check; the refresh takes the fresh file: one request.
r10_check( 1 === ( $req['api:catalog'] ?? 0 ) && ! isset( $req['refused'] ), 'jedan zahtjev za katalog (provjera prijave je isto preuzimanje)', wp_json_encode( $req ) );

$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( r10_id( 'also' ) ) ), 'n', 'source' );
r10_check( (int) ( $fields['katalog'] ?? 0 ) >= 15, 'otkrivena polja Kataloga (sva izvorna polja RecroKatalog)', wp_json_encode( $fields ) );

$tree = array();

foreach ( Db::rows( 'SELECT category_id, path FROM {catalog_categories} WHERE connection_id = ?', array( r10_id( 'also' ) ) ) as $node ) {
	foreach ( R15_PATHS as $name ) {
		if ( str_ends_with( (string) $node['path'], ' › ' . $name ) ) {
			$tree[ (string) $node['category_id'] ] = (string) $node['path'];
		}
	}
}

define( 'R15_CHOICE', array_map( 'strval', array_keys( $tree ) ) );
r10_check( 3 === count( $tree ) && 3 === count( array_filter( $tree, static fn( $p ) => 2 === substr_count( (string) $p, ' › ' ) ) ), 'kategorije u tri razine (WEB_NadGrupa › WEB_Grupa › WEB_Podgrupa, engleski nazivi bez sFTP-a)', wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) );

// --- 2. Recommended mapping. ---
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r15_info( 'preporučeno mapiranje: ' . wp_json_encode( $suggest ) );
r10_check( 'sku' === ( $suggest['sku'] ?? '' ) && 'name' === ( $suggest[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'Opis' ) ] ?? '' ) && ! isset( $suggest['name'] ) && 'regular_price' === ( $suggest['price'] ?? '' ) && 'global_unique_id' === ( $suggest['ean'] ?? '' ) && 'stock_status' === ( $suggest[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'Status' ) ] ?? '' ) && ! isset( $suggest['stock'] ) && ! isset( $suggest['availability'] ) && isset( $suggest['image'] ), 'preporučeno mapiranje: šifra, naziv, cijena, EAN, Status → Status zalihe, fotografija', wp_json_encode( array_intersect_key( $suggest, array_flip( array( 'sku', 'name', 'price', 'ean', 'stock', 'availability', 'image' ) ) ) ) );

$answer = r10_call( 'POST', '/v1/connections/also/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $suggest, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( 'also', array( 'label' => 'ALSO', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R15_CHOICE ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => false ) );
r10_check( ! isset( $answer['error'] ), 'spremanje preporučenog mapiranja i odabira', (string) ( $answer['error'] ?? '' ) );

// --- 3. First import. ---
$rows   = r15_catalog_rows( 'also' );
$choice = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R15_CHOICE, true ) );
// V1 default: a new product without stock or without a mapped photo address is skipped.
$expect = array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() !== (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) );
$start  = microtime( true );
Import::start( 'also' );
r10_imports();
$write  = microtime( true ) - $start;
$links  = r15_links( 'also' );
$levels = array();

foreach ( $choice as $s => $r ) {
	$levels[ (string) ( json_decode( (string) $r['content'], true )['availability'] ?? '?' ) ][] = (int) $r['available'];
}

r15_info( sprintf( 'odabir %d proizvoda, dostupno %d; dostupnost → available %s; prvi uvoz %.1f s, novih %d', count( $choice ), count( $expect ), wp_json_encode( array_map( 'array_unique', $levels ) ), $write, r15_counts()[0] ) );
r10_check( count( $links ) === count( $expect ) && count( $links ) > 0 && array() === array_diff_key( $links, $expect ), 'uvezeni su dostupni proizvodi odabranih kategorija', count( $links ) . ' / ' . count( $expect ) );
$statuses = array();

foreach ( $choice as $s => $r ) {
	$statuses[ (string) ( json_decode( (string) $r['content'], true )['f' . md5( "katalog\nStatus" )] ?? ( (int) $r['available'] ? 'Raspoloživo' : 'Na upit' ) ) ][] = (int) $r['available'];
}

r10_check( array( 1 ) === array_values( array_unique( $statuses['Raspoloživo'] ?? array( 1 ) ) ) && array( 0 ) === array_values( array_unique( $statuses['Na upit'] ?? array( 0 ) ) ), 'Raspoloživo = dostupno, Na upit = nije dostupno (uvoz „Na upit” isključen, V1 zadano)', wp_json_encode( array_map( 'array_unique', $statuses ), JSON_UNESCAPED_UNICODE ) );

$sku = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => '' !== (string) $rows[ $s ]['ean'], ARRAY_FILTER_USE_BOTH ) );
wp_cache_flush();
$p = wc_get_product( $links[ $sku ] );
$c = (array) json_decode( (string) $rows[ $sku ]['content'], true );
r15_info( 'primjer ' . $sku . ': ' . $p->get_name() . ' | ' . implode( ' › ', array_map( static fn( $t ) => $t->name, wp_get_post_terms( $p->get_id(), 'product_cat' ) ) ) );
r10_check( $p->get_sku() === $sku && '' !== $p->get_global_unique_id() && $p->get_global_unique_id() === (string) $rows[ $sku ]['ean'], 'SKU i EAN', $p->get_global_unique_id() . ' / ' . $rows[ $sku ]['ean'] );
$opis = (string) ( json_decode( (string) $rows[ $sku ]['content'], true )['f' . md5( "katalog\nOpis" )] ?? '' );
r10_check( '' !== $p->get_name() && ( '' === $opis || $p->get_name() === trim( $opis ) ) && '' === $p->get_description(), 'naziv iz Opis (inače Naziv), bez sFTP-a nema opisa (CNET Text), kao V1', $p->get_name() );
r10_check( (float) $p->get_regular_price() > (float) $rows[ $sku ]['price'] && 'instock' === $p->get_stock_status(), 'cijena kroz marže, na zalihi', $rows[ $sku ]['price'] . ' → ' . $p->get_regular_price() . ', ' . $p->get_stock_status() );
r10_check( count( wp_get_post_terms( $p->get_id(), 'product_cat' ) ) >= 1, 'kategorija u WooCommerceu', (string) count( wp_get_post_terms( $p->get_id(), 'product_cat' ) ) );
r15_info( sprintf( 'brend %s, težina %s, dimenzije %s×%s×%s', wp_json_encode( wp_get_post_terms( $p->get_id(), 'product_brand', array( 'fields' => 'names' ) ) ), $p->get_weight(), $p->get_length(), $p->get_width(), $p->get_height() ) );

// --- 4. Photos: one mapped picture per product, through the partner certificate. ---
$mark  = r15_mark();
$start = microtime( true );
r15_media();
$media = microtime( true ) - $start;
$req   = r15_requests( $mark );
$want  = array();

foreach ( $links as $s => $id ) {
	foreach ( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) as $url ) {
		$want[ $url ] = true;
	}
}

r15_info( sprintf( 'fotografije: %d jedinstvenih mapiranih adresa za %d proizvoda; zahtjevi %s; %.1f s', count( $want ), count( $links ), wp_json_encode( $req ), $media ) );
r10_check( ! ( R15_PHOTOS || R15_FAKE ) || count( $want ) === ( $req['photo-cache'] ?? 0 ) + ( $req['photo-missing'] ?? 0 ), 'jedan zahtjev po jedinstvenoj mapiranoj adresi', ( ( $req['photo-cache'] ?? 0 ) + ( $req['photo-missing'] ?? 0 ) ) . ' / ' . count( $want ) );

if ( R15_PHOTOS || R15_FAKE ) {
	$atts                      = r15_attachments();
	[ $sizes, $files, $extra ] = r15_originals( $atts );
	$shas                      = array_unique( array_map( static fn( $a ) => (string) get_post_meta( $a, Product_Media::SHA, true ), $atts ) );
	r10_check( count( $shas ) === count( $atts ) && count( $atts ) <= count( $want ), 'bez duplikata: jedan privitak po sadržaju', count( $atts ) . ' privitaka, ' . count( $want ) . ' adresa' );
	r10_check( 0 === $sizes && 0 === $extra && count( $atts ) === $files, 'samo originali: bez dodatnih veličina i -scaled kopija', "veličina $sizes, datoteka $files" );
	$main = count( array_filter( $links, static fn( $id, $s ) => in_array( (string) ( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) )[0] ?? '', get_post_meta( (int) get_post_thumbnail_id( $id ), Product_Media::SOURCE, false ), true ) && array() === wc_get_product( $id )->get_gallery_image_ids(), ARRAY_FILTER_USE_BOTH ) );
	r10_check( count( $links ) === $main, 'glavna fotografija = image, galerija prazna (katalog daje jednu fotografiju)', $main . ' / ' . count( $links ) );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), array_values( $links ) ) ), false );
	update_option( 'r15_galleries', array_combine( array_values( $links ), array_map( static fn( $id ) => wc_get_product( $id )->get_gallery_image_ids(), array_values( $links ) ) ), false );
} else {
	r10_check( 0 === r15_counts()[2], 'bez odobrenja nijedna fotografija ne izlazi iz testa, nema privitaka' );
}

// --- 5. Statuses, counters, log. ---
Activity::forget();
$admin = array_values( array_filter( Imports::rows(), static fn( $r ) => 'also' === $r['id'] ) )[0] ?? array();
r10_check( count( $links ) === $admin['products'] && (int) $cat['products'] === $admin['catalog']['products'] && count( $choice ) === $admin['catalog']['selected'], 'brojači: u trgovini / katalog / u odabiru', $admin['products'] . ' / ' . $admin['catalog']['products'] . ' / ' . $admin['catalog']['selected'] );
r15_info( 'oznaka: ' . $admin['status']['label'] . ' — ' . str_replace( "\n", ' | ', (string) $admin['status']['title'] ) );
$log = array_unique( array_column( r10_log( 'also', 0 ), 'event' ) );
r10_check( in_array( 'connection.ok', $log, true ) && in_array( 'catalog.ok', $log, true ) && in_array( 'import.full', $log, true ), 'log: povezivanje, katalog, uvoz', implode( ', ', $log ) );

// --- 6. Same lists again: nothing saved, no photo asked for. ---
[ $n0, $s0, $a0 ] = r15_counts();
$mark  = r15_mark();
r15_stale( 'also' );
$start = microtime( true );
r10_refresh( 'also' );
Catalogs::queue_offers( r10_id( 'also' ) );
r10_jobs();
r10_sync( 'also' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
$req = r15_requests( $mark );
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0 && ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ), 'ponovna sinkronizacija: 0 spremanja, 0 privitaka, bez zahtjeva za fotografije', sprintf( '%d/%d/%d %.1f s %s', $n1 - $n0, $s1 - $s0, $a1 - $a0, microtime( true ) - $start, wp_json_encode( $req ) ) );

// --- 7. Controlled catalog copy: two prices and one status in the selection, one price outside it. ---
$pick    = array_slice( array_keys( $links ), 0, 3 );
$outside = (string) array_key_first( array_filter( $rows, static fn( $r ) => ! in_array( $r['category_id'], R15_CHOICE, true ) && (int) $r['available'] > 0 ) );
r15_edit(
	static function ( string $xml ) use ( $pick, $outside ): string {
		foreach ( array( $pick[0], $pick[1], $outside ) as $code ) {
			$xml = (string) preg_replace_callback( '#(<BrojArtikla>' . preg_quote( $code, '#' ) . '</BrojArtikla>.*?<NetoPrice>)([0-9.]+)(</NetoPrice>)#s', static fn( $m ) => $m[1] . number_format( (float) $m[2] + 1.11, 2, '.', '' ) . $m[3], $xml, 1 );
		}

		return (string) preg_replace( '#(<BrojArtikla>' . preg_quote( $pick[2], '#' ) . '</BrojArtikla>.*?<Status>)[^<]*(</Status>)#s', '${1}Na upit${2}', $xml, 1 );
	}
);
$before = array_map( static fn( $s ) => wc_get_product( $links[ $s ] )->get_regular_price(), $pick );
[ $n0, $s0, $a0 ] = r15_counts();
$mark  = r15_mark();
r15_stale( 'also' );
$start = microtime( true );
r10_refresh( 'also' );
Catalogs::queue_offers( r10_id( 'also' ) );
r10_jobs();
r10_sync( 'also' );
r15_media();
$offers = microtime( true ) - $start;
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$after = array_map( static fn( $s ) => wc_get_product( $links[ $s ] ), $pick );
r10_check( $after[0]->get_regular_price() !== $before[0] && $after[1]->get_regular_price() !== $before[1] && 'instock' !== $after[2]->get_stock_status(), 'promijenjene cijene upisane, Na upit = nije na zalihi', wp_json_encode( array( $before, array_map( static fn( $p ) => $p->get_regular_price() . ' ' . $p->get_stock_status() . ' ' . $p->get_status(), $after ) ) ) );
r10_check( 0 === $n1 - $n0 && $s1 - $s0 <= 3 && 0 === $a1 - $a0, 'katalog s cijenama: spremljeni samo promijenjeni proizvodi odabira (proizvod izvan odabira ne)', sprintf( 'spremanja %d, %.1f s, zahtjevi %s', $s1 - $s0, $offers, wp_json_encode( r15_requests( $mark ) ) ) );

// --- 8. Controlled catalog: one name changes; the photo is not fetched again. ---
$renamed = $pick[0];
r15_edit( static fn( string $xml ): string => (string) preg_replace( '#(<BrojArtikla>' . preg_quote( $renamed, '#' ) . '</BrojArtikla>.*?<Opis><!\[CDATA\[)#s', '${1}R15 ', $xml, 1 ) );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'also' );
r10_refresh( 'also' );
r10_jobs();
r10_sync( 'also' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$req = r15_requests( $mark );
r10_check( str_starts_with( wc_get_product( $links[ $renamed ] )->get_name(), 'R15 ' ) && $s1 - $s0 >= 1 && $s1 - $s0 <= 2, 'katalog: promijenjen naziv upisan, ostali nespremljeni', 'spremanja ' . ( $s1 - $s0 ) );
r10_check( ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ) && 0 === $a1 - $a0, 'promjena sadržaja bez promjene fotografije ne preuzima fotografiju ponovno', wp_json_encode( $req ) );

r15_info( sprintf( 'ukupno %.0f s; vrh memorije %.0f MB; zahtjevi: %s', microtime( true ) - $t0, memory_get_peak_usage() / 1048576, wp_json_encode( r15_requests() ) ) );
r15_info( 'bez sFTP-a i SCI: zaliha u komadima, CNET opisi i galerija, hrvatski nazivi kategorija (APOC) i tablica specifikacija ostaju za završnu provjeru' );
r15_no_missing();
r10_summary();
