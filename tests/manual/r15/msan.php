<?php
/**
 * R15 MSAN in the isolated WordPress of korak-r15.sh: the whole path of a real MSAN connection on copies of
 * the five lists a shop already downloaded (GetCategoriesList, GetProductsCategory, GetProductsList,
 * GetProductsPriceList, GetProductsBarcodes in ./feeds, one refresh of 7. 12. 2026.). MSAN is never called:
 * the client certificate is a self-signed one made here with a made-up PIN, the real .p12 never enters the
 * sandbox. Photos (b2b.msan.hr/slike/, partner certificate) see r15/lib.php.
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

const R15_API = '/B2BService/HTTP/Product/';
// Presenters, electric cookers, DVD 25 pcs, desktop drives: 12 products, availability 0 to 3, all with a photo.
const R15_CHOICE = array( '323', '1667199', '70109', '132' );

r15_route(
	static function ( string $host, string $path ): array {
		if ( 'b2b.msan.hr' !== $host || 1 !== preg_match( '#^' . preg_quote( R15_API, '#' ) . '(Get\w+)\.aspx$#', $path, $m ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:' . $m[1], is_file( R10_FEEDS . '/' . $m[1] . '.xml' ) ? R10_FEEDS . '/' . $m[1] . '.xml' : '' );
	},
	static fn( string $host, string $path ): bool => 'b2b.msan.hr' === $host && str_starts_with( $path, '/slike/' )
);

function r15_edit( string $list, callable $edit ): void {
	$file = R10_FEEDS . '/' . $list . '.xml';
	file_put_contents( $file, $edit( (string) file_get_contents( $file ) ) );
}

/** A self-signed client certificate in a .p12 with a made-up PIN: the form's upload, base64. */
function r15_p12(): string {
	$key  = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	$cert = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'R15 SANDBOX' ), $key ), null, $key, 365 );
	openssl_pkcs12_export( $cert, $p12, $key, 'r15-pin' );

	return base64_encode( $p12 );
}

$t0 = microtime( true );

// --- 1. Connection (certificate), catalog, fields, categories. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'msan', 'credentials' => array( 'cert_mode' => 'p12', 'p12' => r15_p12(), 'passphrase' => 'r15-pin' ) ) );
$start = microtime( true );
$jobs  = r10_jobs();
$view  = r10_call( 'GET', '/v1/connections/msan/catalog' );

if ( 'ready' !== ( $view['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/msan/catalog' );
	$jobs = array_merge( $jobs, r10_jobs() );
	$view = r10_call( 'GET', '/v1/connections/msan/catalog' );
}

$refresh = microtime( true ) - $start;
$cat     = r10_catalog( 'msan' );
$conn    = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'msan' ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ), 'povezivanje: certifikat (.p12 i PIN) prihvaćen, provjera kategorija (odgovor iz testa)', wp_json_encode( $saved['error'] ?? $conn ) );
r10_check( 'ready' === $cat['status'] && (int) $cat['products'] > 8000, 'katalog iz spremljenih popisa obrađen', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija, ' . $cat['brands'] . ' brendova' );
r15_info( sprintf( 'obrada kataloga (5 popisa, 18 MB XML): %.1f s, vrh memorije %.0f MB; poslovi: %s', $refresh, memory_get_peak_usage() / 1048576, implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) ) );
$req = r15_requests( $mark );
// The check keeps GetCategoriesList, so the first refresh does not ask again: one request per list.
r10_check( 1 === ( $req['api:GetCategoriesList'] ?? 0 ) && 1 === ( $req['api:GetProductsCategory'] ?? 0 ) && 1 === ( $req['api:GetProductsList'] ?? 0 ) && 1 === ( $req['api:GetProductsPriceList'] ?? 0 ) && 1 === ( $req['api:GetProductsBarcodes'] ?? 0 ) && ! isset( $req['refused'] ), 'jedan zahtjev po popisu (provjera prijave dijeli popis kategorija)', wp_json_encode( $req ) );

$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( r10_id( 'msan' ) ) ), 'n', 'source' );
r10_check( (int) ( $fields['katalog'] ?? 0 ) >= 15 && (int) ( $fields['cjenik'] ?? 0 ) >= 8, 'otkrivena polja Kataloga i Cjenika', wp_json_encode( $fields ) );
r15_info( 'izvori polja: ' . wp_json_encode( $fields ) . ' (Barkodovi i Specifikacije su izvori samo za svoja polja proizvoda)' );

$tree = array_column( Db::rows( 'SELECT category_id, path, products FROM {catalog_categories} WHERE connection_id = ? AND category_id IN (?, ?, ?, ?)', array_merge( array( r10_id( 'msan' ) ), R15_CHOICE ) ), 'path', 'category_id' );
r10_check( 4 === count( $tree ) && 4 === count( array_filter( $tree, static fn( $p ) => str_contains( (string) $p, ' › ' ) ) ), 'kategorije s nadkategorijama (stablo iz GetCategoriesList)', wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) );

// --- 2. Recommended mapping. ---
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r15_info( 'preporučeno mapiranje: ' . wp_json_encode( $suggest ) );
r10_check( 'sku' === ( $suggest['sku'] ?? '' ) && 'name' === ( $suggest['name'] ?? '' ) && 'regular_price' === ( $suggest['price'] ?? '' ) && 'global_unique_id' === ( $suggest['ean'] ?? '' ) && 'stock_status' === ( $suggest['availability'] ?? '' ) && isset( $suggest['image'] ), 'preporučeno mapiranje: šifra, naziv, cijena, EAN iz Barkodova, Dostupnost → Status zalihe, fotografija', wp_json_encode( array_intersect_key( $suggest, array_flip( array( 'sku', 'name', 'price', 'ean', 'availability', 'image' ) ) ) ) );

$answer = r10_call( 'POST', '/v1/connections/msan/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $suggest, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( 'msan', array( 'label' => 'MSAN', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R15_CHOICE ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => false ) );
r10_check( ! isset( $answer['error'] ), 'spremanje preporučenog mapiranja i odabira', (string) ( $answer['error'] ?? '' ) );

// --- 3. First import. ---
$rows   = r15_catalog_rows( 'msan' );
$choice = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R15_CHOICE, true ) );
// V1 default: a new product without stock or without a mapped photo address is skipped.
$expect = array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() !== (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) );
$start  = microtime( true );
Import::start( 'msan' );
r10_imports();
$write  = microtime( true ) - $start;
$links  = r15_links( 'msan' );
$levels = array();

foreach ( $choice as $s => $r ) {
	$levels[ (string) ( json_decode( (string) $r['content'], true )['availability'] ?? '?' ) ][] = (int) $r['available'];
}

r15_info( sprintf( 'odabir %d proizvoda, dostupno %d; dostupnost → available %s; prvi uvoz %.1f s, novih %d', count( $choice ), count( $expect ), wp_json_encode( array_map( 'array_unique', $levels ) ), $write, r15_counts()[0] ) );
r10_check( count( $links ) === count( $expect ) && count( $links ) > 0 && array() === array_diff_key( $links, $expect ), 'uvezeni su dostupni proizvodi odabranih kategorija', count( $links ) . ' / ' . count( $expect ) );
r10_check( ! isset( $levels['0'] ) || array( 0 ) === array_values( array_unique( $levels['0'] ) ), 'dostupnost 0 = nije dostupno (1–3 dostupno; 4 nije potvrđen, nema ga u feedu)', wp_json_encode( array_map( 'array_unique', $levels ) ) );

$sku = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => '' !== (string) $rows[ $s ]['ean'], ARRAY_FILTER_USE_BOTH ) );
wp_cache_flush();
$p = wc_get_product( $links[ $sku ] );
$c = (array) json_decode( (string) $rows[ $sku ]['content'], true );
r15_info( 'primjer ' . $sku . ': ' . $p->get_name() . ' | ' . implode( ' › ', array_map( static fn( $t ) => $t->name, wp_get_post_terms( $p->get_id(), 'product_cat' ) ) ) );
r10_check( $p->get_sku() === $sku && '' !== $p->get_global_unique_id() && $p->get_global_unique_id() === (string) $rows[ $sku ]['ean'], 'SKU i EAN (GetProductsBarcodes)', $p->get_global_unique_id() . ' / ' . $rows[ $sku ]['ean'] );
r10_check( '' !== $p->get_name() && ( '' !== $p->get_description() || '' !== $p->get_short_description() ), 'naziv i opis (marketinški / tehnički)', strlen( $p->get_description() ) . ' / ' . strlen( $p->get_short_description() ) . ' znakova' );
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
	r10_check( count( $links ) === $main, 'glavna fotografija = ProductImageUrl, galerija prazna (MSAN daje jednu fotografiju)', $main . ' / ' . count( $links ) );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), array_values( $links ) ) ), false );
	update_option( 'r15_galleries', array_combine( array_values( $links ), array_map( static fn( $id ) => wc_get_product( $id )->get_gallery_image_ids(), array_values( $links ) ) ), false );
} else {
	r10_check( 0 === r15_counts()[2], 'bez odobrenja nijedna fotografija ne izlazi iz testa, nema privitaka' );
}

// --- 5. Statuses, counters, log. ---
Activity::forget();
$admin = array_values( array_filter( Imports::rows(), static fn( $r ) => 'msan' === $r['id'] ) )[0] ?? array();
r10_check( count( $links ) === $admin['products'] && (int) $cat['products'] === $admin['catalog']['products'] && count( $choice ) === $admin['catalog']['selected'], 'brojači: u trgovini / katalog / u odabiru', $admin['products'] . ' / ' . $admin['catalog']['products'] . ' / ' . $admin['catalog']['selected'] );
r15_info( 'oznaka: ' . $admin['status']['label'] . ' — ' . str_replace( "\n", ' | ', (string) $admin['status']['title'] ) );
$log = array_unique( array_column( r10_log( 'msan', 0 ), 'event' ) );
r10_check( in_array( 'connection.ok', $log, true ) && in_array( 'catalog.ok', $log, true ) && in_array( 'import.full', $log, true ), 'log: povezivanje, katalog, uvoz', implode( ', ', $log ) );

// --- 6. Same lists again: nothing saved, no photo asked for. ---
[ $n0, $s0, $a0 ] = r15_counts();
$mark  = r15_mark();
r15_stale( 'msan' );
$start = microtime( true );
r10_refresh( 'msan' );
Catalogs::queue_offers( r10_id( 'msan' ) );
r10_jobs();
r10_sync( 'msan' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
$req = r15_requests( $mark );
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0 && ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ), 'ponovna sinkronizacija: 0 spremanja, 0 privitaka, bez zahtjeva za fotografije', sprintf( '%d/%d/%d %.1f s %s', $n1 - $n0, $s1 - $s0, $a1 - $a0, microtime( true ) - $start, wp_json_encode( $req ) ) );

// --- 7. Controlled price list: two prices and one availability in the selection, one price outside it. ---
$pick    = array_slice( array_keys( $links ), 0, 3 );
$outside = (string) array_key_first( array_filter( $rows, static fn( $r ) => ! in_array( $r['category_id'], R15_CHOICE, true ) && (int) $r['available'] > 0 ) );
unset( $rows, $choice ); // ~9 000 catalog rows with content: the rest of the test (one process) needs the memory.
gc_collect_cycles();
gc_mem_caches();
r15_edit(
	'GetProductsPriceList',
	static function ( string $xml ) use ( $pick, $outside ): string {
		foreach ( array( $pick[0], $pick[1], $outside ) as $code ) {
			$xml = (string) preg_replace_callback( '#(<ProductCode>' . preg_quote( $code, '#' ) . '</ProductCode>.*?<ProductPartnerPrice>)([0-9.]+)(</ProductPartnerPrice>)#s', static fn( $m ) => $m[1] . number_format( (float) $m[2] + 1.11, 2, '.', '' ) . $m[3], $xml, 1 );
		}

		return (string) preg_replace( '#(<ProductCode>' . preg_quote( $pick[2], '#' ) . '</ProductCode>.*?<ProductAvailability>)\d+(</ProductAvailability>)#s', '${1}0${2}', $xml, 1 );
	}
);
$before = array_map( static fn( $s ) => wc_get_product( $links[ $s ] )->get_regular_price(), $pick );
[ $n0, $s0, $a0 ] = r15_counts();
$mark  = r15_mark();
r15_stale( 'msan' );
$start = microtime( true );
Catalogs::queue_offers( r10_id( 'msan' ) );
r10_jobs();
r10_sync( 'msan' );
r15_media();
$offers = microtime( true ) - $start;
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$after = array_map( static fn( $s ) => wc_get_product( $links[ $s ] ), $pick );
r10_check( $after[0]->get_regular_price() !== $before[0] && $after[1]->get_regular_price() !== $before[1] && 'outofstock' === $after[2]->get_stock_status(), 'promijenjene cijene upisane, dostupnost 0 = nema na zalihi', wp_json_encode( array( $before, array_map( static fn( $p ) => $p->get_regular_price() . ' ' . $p->get_stock_status(), $after ) ) ) );
r10_check( 0 === $n1 - $n0 && $s1 - $s0 <= 3 && 0 === $a1 - $a0, 'cjenik: spremljeni samo promijenjeni proizvodi odabira (proizvod izvan odabira ne)', sprintf( 'spremanja %d, %.1f s, zahtjevi %s', $s1 - $s0, $offers, wp_json_encode( r15_requests( $mark ) ) ) );

// --- 2.1.8: the purchase price from another real price list field than the recommended one. ---
$cost_of = static function ( string $sku ): ?float {
	global $wpdb;

	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT cost FROM ' . ConnectByCode\Import\Schema::products() . " WHERE supplier = 'msan' AND sku = %s", $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return null === $value ? null : (float) $value;
};
$list_key = '';

foreach ( (array) ( r10_call( 'GET', '/v1/connections/msan/catalog' )['fields'] ?? array() ) as $field ) {
	if ( 'cjenik' === ( $field['source'] ?? '' ) && in_array( (string) $field['label'], array( 'ProductListPrice', 'RecommendedRetailPrice' ), true ) && '' === $list_key ) {
		$list_key = (string) $field['key'];
	}
}

$hub_value = static function ( string $sku ) use ( $list_key ): ?float {
	$offer = json_decode( (string) Db::value( 'SELECT offer_fields FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( 'msan' ), $sku ) ), true );

	return ConnectByCode\Hub\Suppliers\Custom_File::money( (string) ( is_array( $offer ) ? ( $offer[ $list_key ] ?? '' ) : '' ) );
};
$remap = $suggest;
unset( $remap['price'] );
$remap[ $list_key ] = 'regular_price';
$answer = r10_call( 'POST', '/v1/connections/msan/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $remap, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Import::request_offers_rewrite( 'msan' );
r15_stale( 'msan' );
Catalogs::queue_offers( r10_id( 'msan' ) );
r10_jobs();
r10_sync( 'msan' );
$mapped = $hub_value( $pick[0] );
r10_check( '' !== $list_key && ! isset( $answer['error'] ) && null !== $mapped && $mapped > 0 && $mapped === $cost_of( $pick[0] ), '2.1.8: nabavna cijena iz drugog polja cjenika (preporuka nije nametnuta): trgovina čita točno mapirano polje', wp_json_encode( array( $list_key, $answer['error'] ?? null, null !== $mapped, $mapped === $cost_of( $pick[0] ) ) ) );
r15_edit(
	'GetProductsPriceList',
	static fn( string $xml ): string => (string) preg_replace_callback( '#(<ProductCode>' . preg_quote( $pick[0], '#' ) . '</ProductCode>.*?<ProductListPrice>)([0-9.]+)(</ProductListPrice>)#s', static fn( $m ) => $m[1] . number_format( (float) $m[2] + 2.22, 2, '.', '' ) . $m[3], $xml, 1 )
);
r15_stale( 'msan' );
Catalogs::queue_offers( r10_id( 'msan' ) );
r10_jobs();
r10_sync( 'msan' );
r10_check( null !== $mapped && abs( (float) $cost_of( $pick[0] ) - ( $mapped + 2.22 ) ) < 0.001, '2.1.8: prolaz cijena osvježava mapirano polje cjenika (nova vrijednost)', wp_json_encode( abs( (float) $cost_of( $pick[0] ) - ( (float) $mapped + 2.22 ) ) < 0.001 ) );
// Back to the recommendation: the price column again, as before.
r10_call( 'POST', '/v1/connections/msan/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $suggest, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Import::request_offers_rewrite( 'msan' );
r15_stale( 'msan' );
Catalogs::queue_offers( r10_id( 'msan' ) );
r10_jobs();
r10_sync( 'msan' );
$column = (float) Db::value( 'SELECT price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( 'msan' ), $pick[0] ) );
r10_check( abs( (float) $cost_of( $pick[0] ) - $column ) < 0.001, '2.1.8: preporučeno mapiranje (stupac cijene) radi kao prije', '' );

// --- 8. Controlled catalog: one name changes; the photo is not fetched again. ---
$renamed = $pick[0];
r15_edit( 'GetProductsList', static fn( string $xml ): string => (string) preg_replace( '#(<ProductCode>' . preg_quote( $renamed, '#' ) . '</ProductCode>\s*<ProductName>)#', '${1}R15 ', $xml, 1 ) );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'msan' );
r10_refresh( 'msan' );
r10_jobs();
r10_sync( 'msan' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$req = r15_requests( $mark );
r10_check( str_starts_with( wc_get_product( $links[ $renamed ] )->get_name(), 'R15 ' ) && $s1 - $s0 >= 1 && $s1 - $s0 <= 2, 'katalog: promijenjen naziv upisan, ostali nespremljeni', 'spremanja ' . ( $s1 - $s0 ) );
r10_check( ! isset( $req['photo-cache'] ) && ! isset( $req['photo-missing'] ) && 0 === $a1 - $a0, 'promjena sadržaja bez promjene fotografije ne preuzima fotografiju ponovno', wp_json_encode( $req ) );

// --- 9. 2.1.7: only the supplier's own 404 waits GONE; Connect's "not in the current catalog" drops the request. ---
global $wpdb;
$photo_of = static fn( string $s ): string => (string) ( ConnectByCode\Hub\Catalog\Images::of( r10_id( 'msan' ), $s )[0] ?? '' );
$put      = static function ( string $s, string $url, int $tries ) use ( $wpdb ): void {
	$wpdb->update( ConnectByCode\Import\Schema::products(), array( 'images' => wp_json_encode( array( 'stage' => 'featured', 'queued' => time(), 'ids' => array(), 'entries' => array( array( 'url' => $url, 'hub' => true, 'tries' => $tries ) ) ) ), 'images_at' => time() - 1 ), array( 'supplier' => 'msan', 'sku' => $s ) );
};
$state    = static function ( string $s ) use ( $wpdb, $links ): array {
	wp_cache_flush();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT images, images_at FROM ' . ConnectByCode\Import\Schema::products() . " WHERE supplier = 'msan' AND sku = %s", $s ), ARRAY_A );
	return array( 'images' => $row['images'], 'at' => $row['images_at'], 'lost' => (string) get_post_meta( $links[ $s ], ConnectByCode\Images\Media_Queue::LOST, true ), 'thumb' => (int) get_post_thumbnail_id( $links[ $s ] ) );
};
[ $sa, $sb, $sc ] = array_slice( array_keys( $links ), 0, 3 );
$thumbs = array( $sa => $state( $sa )['thumb'], $sb => $state( $sb )['thumb'] );
foreach ( array( $sa, $sb, $sc ) as $s ) {
	delete_post_meta( $links[ $s ], ConnectByCode\Images\Media_Queue::LOST );
	// The ordinary path first (a product that waits for its main photo is checked in 10).
	$wpdb->update( ConnectByCode\Import\Schema::products(), array( 'hidden' => '', 'hidden_status' => '' ), array( 'supplier' => 'msan', 'sku' => $s, 'hidden' => ConnectByCode\Import\Product_Writer::PHOTO ) );
}
// a) an address the catalog does not list for the product; b) the product left the catalog's selection;
// c) the supplier answers 404 for a listed address.
$put( $sa, 'https://b2b.msan.hr/slike/R15-nije-u-katalogu_big.jpg', 0 );
$put( $sb, $photo_of( $sb ), 0 );
Db::run( 'UPDATE {catalog_products} SET active = 0 WHERE connection_id = ? AND sku = ?', array( r10_id( 'msan' ), $sb ) );
$put( $sc, $photo_of( $sc ), 2 );
$missing_path = (string) wp_parse_url( $photo_of( $sc ), PHP_URL_PATH );
add_filter(
	'pre_http_request',
	static fn( $pre, $args, $url ) => (string) wp_parse_url( $url, PHP_URL_PATH ) === $missing_path ? array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 404, 'message' => 'Not Found' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null ) : $pre,
	5,
	3
);
$mark = r15_mark();
r15_media();
$req  = r15_requests( $mark );
Db::run( 'UPDATE {catalog_products} SET active = 1 WHERE connection_id = ? AND sku = ?', array( r10_id( 'msan' ), $sb ) );
[ $a, $b, $c ] = array( $state( $sa ), $state( $sb ), $state( $sc ) );
$retry = (array) json_decode( (string) $c['images'], true );
$entry = (array) ( $retry['entries'][0] ?? array() );
r10_check( null === $a['images'] && null === $a['at'] && '' === $a['lost'] && $thumbs[ $sa ] === $a['thumb'], '2.1.7: adresa koja nije u aktualnom katalogu: zahtjev se odbacuje odmah, bez 30 dana i oznake, fotografija ostaje', wp_json_encode( $a ) );
r10_check( null === $b['images'] && null === $b['at'] && '' === $b['lost'] && $thumbs[ $sb ] === $b['thumb'], '2.1.7: proizvod izvan aktualnog kataloga: zahtjev se odbacuje, bez 30 dana i oznake', wp_json_encode( $b ) );
r10_check( 'retry' === ( $retry['stage'] ?? '' ) && ! empty( $entry['gone'] ) && (int) $entry['after'] >= time() + 29 * DAY_IN_SECONDS && str_starts_with( $c['lost'], 'gone:' ) && 0 === array_sum( $req ), '2.1.7: stvarni 404 dobavljača: ponovno tek za 30 dana (gone); Connect ne šalje zahtjev dobavljaču za odbačene adrese', wp_json_encode( array( $c, $req ) ) );

// --- 10. 2.1.7: a missing photo is that photo's problem, never a wait for the host; a waiting product's main
// photo is asked again 1, 3 and 7 days after the first 404, then every 30 days. 503 still holds the host. ---
$media_call = ConnectByCode\Hub\Calls::media( 'msan', $photo_of( $sc ) );
$host_row   = static fn(): array => (array) Db::row( 'SELECT failures, allowed_at, status FROM {calls} WHERE method = ?', array( $media_call['method'] ) );
$wpdb->update( ConnectByCode\Import\Schema::products(), array( 'hidden' => ConnectByCode\Import\Product_Writer::PHOTO, 'hidden_status' => 'publish' ), array( 'supplier' => 'msan', 'sku' => $sc ) );
$waves = array();
$t404  = time();

for ( $round = 0; $round < 6; $round++ ) {
	if ( 0 === $round ) {
		$put( $sc, $photo_of( $sc ), 2 ); // The first 404: the fresh request's last short try.
	} else {
		// Its retry falls due (the test does not wait days): the same entry, due now.
		$images = (array) json_decode( (string) $state( $sc )['images'], true );
		$images['entries'][0]['after'] = 0;
		$wpdb->update( ConnectByCode\Import\Schema::products(), array( 'images' => wp_json_encode( $images ), 'images_at' => time() - 1 ), array( 'supplier' => 'msan', 'sku' => $sc ) );
	}

	ConnectByCode\Images\Media_Queue::run();
	$now_entry = (array) ( ( (array) json_decode( (string) $state( $sc )['images'], true ) )['entries'][0] ?? array() );
	$waves[]   = (int) round( ( (int) ( $now_entry['after'] ?? 0 ) - ( $round < 3 ? (int) ( $now_entry['since'] ?? $t404 ) : time() ) ) / DAY_IN_SECONDS );
}

$hold = $host_row();
r10_check( 0 === (int) ( $hold['failures'] ?? -1 ) && (int) ( $hold['allowed_at'] ?? 1 ) <= time() && 0 === ConnectByCode\Hub\Calls::wait( $media_call ), '2.1.7: šest stvarnih 404 iste fotografije ne zadržava host (bez neuspjeha i čekanja za ostale fotografije)', wp_json_encode( $hold ) );
r10_check( array_slice( $waves, 0, 3 ) === array( 1, 3, 7 ) && 30 === $waves[3] && 30 === $waves[4] && 30 === $waves[5], '2.1.7: glavna fotografija proizvoda koji čeka objavu: 1, 3 i 7 dana od prvog 404, zatim svakih 30 dana', wp_json_encode( $waves ) );
$wpdb->update( ConnectByCode\Import\Schema::products(), array( 'hidden' => '', 'hidden_status' => '' ), array( 'supplier' => 'msan', 'sku' => $sc ) );

// 503 from the same host: a host problem, the usual backoff holds every photo of the host.
add_filter(
	'pre_http_request',
	static fn( $pre, $args, $url ) => (string) wp_parse_url( $url, PHP_URL_PATH ) === $missing_path ? array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 503, 'message' => 'Busy' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null ) : $pre,
	6, // After the 404 answer of 9 (priority 5), so this one is what the host says now.
	3
);
$put( $sc, $photo_of( $sc ), 2 );
$mark = r15_mark();
ConnectByCode\Images\Media_Queue::run();
$hold = $host_row();
r10_check( (int) ( $hold['failures'] ?? 0 ) >= 1 && ConnectByCode\Hub\Calls::wait( $media_call ) > 0, '2.1.7: privremeni 503 i dalje zadržava host (regulator nepromijenjen)', wp_json_encode( $hold ) );

r15_info( sprintf( 'ukupno %.0f s; vrh memorije %.0f MB; zahtjevi: %s', microtime( true ) - $t0, memory_get_peak_usage() / 1048576, wp_json_encode( r15_requests() ) ) );
// No shop kept GetProductsSpecification: the test refuses it, so the specifications job fails (3 tries)
// without holding back the catalog, prices or photos.
r15_info( 'specifikacije: GetProductsSpecification nije spremljen ni u jednoj kopiji; posao specifikacija u testu ne uspijeva (odbijen zahtjev), katalog, cijene i fotografije ne čekaju' );
r15_no_missing();
r10_summary();
