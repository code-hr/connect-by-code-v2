<?php
/**
 * R15 ASBIS in the isolated WordPress of korak-r15.sh: the whole path of a real ASBIS connection on copies
 * of files a shop already downloaded (ProductList.xml, PriceAvail.xml in ./feeds). The ASBIS API is never
 * called; credentials are made up. Photos (Image = main photo, Images/Image = gallery) see r15/lib.php.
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

// Bags (two without a gallery), NAS (gallery up to 6), blenders (galleries of 3).
const R15_CHOICE = array( '3', '135', '728' );

if ( ! is_file( R10_FEEDS . '/ProductList.xml.zip' ) ) {
	$zip = new ZipArchive();
	$zip->open( R10_FEEDS . '/ProductList.xml.zip', ZipArchive::CREATE );
	$zip->addFile( R10_FEEDS . '/ProductList.xml', 'ProductList.xml' );
	$zip->close();
}

r15_route(
	static function ( string $host, string $path ): array {
		if ( 'services.it4profit.com' !== $host || 1 !== preg_match( '#^/product/[a-z]{2}/\d+/((?:ProductList|PriceAvail)\.xml(?:\.zip)?)$#', $path, $m ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:' . $m[1], is_file( R10_FEEDS . '/' . $m[1] ) ? R10_FEEDS . '/' . $m[1] : '' );
	},
	static fn( string $host, string $path ): bool => ( 'www.it4profit.com' === $host && str_starts_with( $path, '/catalogimg/' ) ) || ( 'content.it4profit.com' === $host && str_starts_with( $path, '/pimg/' ) )
);


$t0 = microtime( true );

// --- 1. Connection, catalog, fields, categories. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'asbis', 'credentials' => array( 'access' => 'login', 'username' => 'R15SANDBOX', 'password' => 'sandbox-r15' ) ) );
$start = microtime( true );
$jobs  = r10_jobs();
$view  = r10_call( 'GET', '/v1/connections/asbis/catalog' );

if ( 'ready' !== ( $view['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/asbis/catalog' );
	$jobs = array_merge( $jobs, r10_jobs() );
	$view = r10_call( 'GET', '/v1/connections/asbis/catalog' );
}

$refresh = microtime( true ) - $start;
$cat     = r10_catalog( 'asbis' );
$conn    = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'asbis' ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === $conn['status'], 'povezivanje: provjera prijave prihvaćena (odgovor iz testa)', wp_json_encode( $conn ) );
r10_check( 'ready' === $cat['status'] && (int) $cat['products'] > 4000, 'katalog iz spremljenih datoteka obrađen', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija, ' . $cat['brands'] . ' brendova' );
r15_info( sprintf( 'obrada kataloga (49 MB XML + cjenik): %.1f s, vrh memorije %.0f MB; poslovi: %s', $refresh, memory_get_peak_usage() / 1048576, implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) ) );
$req = r15_requests( $mark );
// The login check reads the headers of the zipped catalog; then one download per file.
r10_check( 2 === ( $req['api:ProductList.xml.zip'] ?? 0 ) + ( $req['api:ProductList.xml'] ?? 0 ) && 1 === ( $req['api:PriceAvail.xml'] ?? 0 ), 'provjera prijave i jedan zahtjev po izvoru', wp_json_encode( $req ) );

$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( r10_id( 'asbis' ) ) ), 'n', 'source' );
r10_check( (int) ( $fields['katalog'] ?? 0 ) >= 10 && (int) ( $fields['cjenik'] ?? 0 ) >= 10, 'otkrivena polja Kataloga i Cjenika', wp_json_encode( $fields ) );

$tree = array_column( Db::rows( 'SELECT category_id, path FROM {catalog_categories} WHERE connection_id = ? AND category_id IN (?, ?, ?)', array_merge( array( r10_id( 'asbis' ) ), R15_CHOICE ) ), 'path', 'category_id' );
r10_check( 3 === count( $tree ) && count( array_filter( $tree, static fn( $p ) => str_contains( (string) $p, ' › ' ) ) ) === 3, 'kategorije s nadkategorijom (ProductCategory › grupa)', wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) );

// --- 2. Recommended mapping: Image as the main photo, Images/Image as the gallery. ---
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r10_check( array( 'image', 'gallery' ) === ( $suggest['image'] ?? null ) && ! isset( $suggest['image_main'] ) && ! isset( $suggest['image_small'] ), 'preporučeno mapiranje: Images/Image → Slika proizvoda (prva) i Galerija proizvoda (ostale); Image i mala slika se ne uvoze', wp_json_encode( array_intersect_key( $suggest, array_flip( array( 'image_main', 'image', 'image_small' ) ) ) ) );
r15_info( 'preporučeno mapiranje: ' . wp_json_encode( $suggest ) );

$answer = r10_call( 'POST', '/v1/connections/asbis/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $suggest, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( 'asbis', array( 'label' => 'ASBIS', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R15_CHOICE ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => false ) );
r10_check( ! isset( $answer['error'] ), 'spremanje preporučenog mapiranja i odabira', (string) ( $answer['error'] ?? '' ) );

// --- 3. First import. ---
$rows    = r15_catalog_rows( 'asbis' );
$choice  = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R15_CHOICE, true ) );
// V1 default: a new product without a mapped photo address is skipped.
$expect  = array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() !== (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) );
$start   = microtime( true );
Import::start( 'asbis' );
r10_imports();
$write   = microtime( true ) - $start;
$links   = r15_links( 'asbis' );
r15_info( sprintf( 'odabir %d proizvoda, dostupno s fotografijom %d; prvi uvoz %.1f s, novih %d', count( $choice ), count( $expect ), $write, r15_counts()[0] ) );
r10_check( count( $links ) === count( $expect ) && array() === array_diff_key( $links, $expect ), 'uvezeni su dostupni proizvodi odabranih kategorija', count( $links ) . ' / ' . count( $expect ) );

$sku = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => count( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) ) >= 3, ARRAY_FILTER_USE_BOTH ) );
wp_cache_flush();
$p = wc_get_product( $links[ $sku ] );
r15_info( 'primjer ' . $sku . ': ' . $p->get_name() );
r10_check( $p->get_sku() === $sku && $p->get_global_unique_id() === (string) $rows[ $sku ]['ean'], 'SKU i EAN', $p->get_global_unique_id() . ' / ' . $rows[ $sku ]['ean'] );
r10_check( count( $p->get_attributes() ) > 3 && '' !== $p->get_description(), 'specifikacije (AttrList) i opis', count( $p->get_attributes() ) . ' atributa' );
r10_check( (float) $p->get_regular_price() > (float) $rows[ $sku ]['price'], 'cijena kroz marže', $rows[ $sku ]['price'] . ' → ' . $p->get_regular_price() );

// --- 4. Photos: Image main, Images/Image gallery in order, originals only, no duplicates. ---
$mark  = r15_mark();
$start = microtime( true );
r15_media();
$media = microtime( true ) - $start;
$req   = r15_requests( $mark );
$want  = array();

foreach ( $links as $s => $id ) {
	$c = (array) json_decode( (string) $rows[ $s ]['content'], true );

	foreach ( (array) ( $c['image'] ?? array() ) as $url ) {
		$want[ $url ] = true;
	}
}

r15_info( sprintf( 'fotografije: %d jedinstvenih mapiranih adresa za %d proizvoda; zahtjevi %s; %.1f s', count( $want ), count( $links ), wp_json_encode( $req ), $media ) );
r10_check( ! ( R15_PHOTOS || R15_FAKE ) || count( $want ) === ( $req['photo'] ?? 0 ) + ( $req['photo-cache'] ?? 0 ) + ( $req['photo-refused'] ?? 0 ), 'jedan zahtjev po jedinstvenoj mapiranoj adresi, mala slika iz cjenika se ne traži', ( ( $req['photo'] ?? 0 ) + ( $req['photo-cache'] ?? 0 ) + ( $req['photo-refused'] ?? 0 ) ) . ' / ' . count( $want ) );

if ( R15_PHOTOS || R15_FAKE ) {
	$atts                     = r15_attachments();
	[ $sizes, $files, $extra ] = r15_originals( $atts );
	$bytes                    = array_sum( array_map( static fn( $a ) => (int) @filesize( (string) get_attached_file( $a ) ), $atts ) ); // phpcs:ignore
	$shas                     = array_unique( array_map( static fn( $a ) => (string) get_post_meta( $a, Product_Media::SHA, true ), $atts ) );
	r15_info( sprintf( 'privitaka %d (%d različitih sadržaja), %.2f MB; %.2f s po fotografiji; vrh memorije %.0f MB', count( $atts ), count( $shas ), $bytes / 1048576, $media / max( 1, count( $want ) ), memory_get_peak_usage() / 1048576 ) );
	r10_check( count( $shas ) === count( $atts ) && count( $atts ) <= count( $want ), 'bez duplikata: jedan privitak po sadržaju (isti sadržaj s druge adrese = isti privitak)', count( $atts ) . ' privitaka, ' . count( $want ) . ' adresa' );
	r10_check( 0 === $sizes && 0 === $extra && count( $atts ) === $files, 'samo originali: bez dodatnih veličina i -scaled kopija', "veličina $sizes, datoteka $files" );

	$order = 0;
	$main  = 0;
	$solo  = 0;

	foreach ( $links as $s => $id ) {
		$c       = (array) json_decode( (string) $rows[ $s ]['content'], true );
		$product = wc_get_product( $id );
		$thumb   = (int) $product->get_image_id();
		$gallery = array_map( 'intval', $product->get_gallery_image_ids() );
		$main   += in_array( (string) ( $c['image'][0] ?? '' ), get_post_meta( $thumb, Product_Media::SOURCE, false ), true ) ? 1 : 0;
		// The gallery keeps the feed's order; a picture that is the main photo is not repeated in it.
		$expected = array();

		foreach ( array_slice( (array) ( $c['image'] ?? array() ), 1 ) as $url ) {
			$att = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT post_id FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", Product_Media::SOURCE, $url ) );

			if ( $att > 0 && $att !== $thumb && ! in_array( $att, $expected, true ) ) {
				$expected[] = $att;
			}
		}

		$order += $gallery === $expected || ( array() === $expected && count( $gallery ) === count( array_unique( $gallery ) ) && ! in_array( $thumb, $gallery, true ) ) ? 1 : 0;
		$solo  += 1 === count( (array) ( $c['image'] ?? array() ) ) && array() === $gallery && $thumb > 0 ? 1 : 0;

		if ( count( (array) ( $c['image'] ?? array() ) ) >= 3 && ! isset( $shown ) ) {
			$shown = true;
			r15_info( sprintf( '%s: glavna %d, galerija %s (feed: %d adresa)', $s, $thumb, wp_json_encode( $gallery ), count( (array) $c['image'] ) ) );
		}
	}

	$no_gallery = count( array_filter( $links, static fn( $id, $s ) => 1 === count( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) ), ARRAY_FILTER_USE_BOTH ) );
	$skipped    = count( array_filter( $choice, static fn( $r ) => (int) $r['available'] > 0 && array() === (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) ) );
	r10_check( count( $links ) === $main, 'glavna fotografija = prva adresa iz Images/Image', $main . ' / ' . count( $links ) );
	r10_check( count( $links ) === $order, 'galerija = ostale adrese iz Images/Image redom iz feeda, bez glavne i bez ponavljanja', $order . ' / ' . count( $links ) );
	r10_check( $no_gallery === $solo, 'proizvod s jednom fotografijom: samo glavna, prazna galerija', $solo . ' / ' . $no_gallery );
	r15_info( 'dostupni proizvodi bez ijedne adrese u Images/Image (preskočeni pri stvaranju, V1 zadano): ' . $skipped );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), array_values( $links ) ) ), false );
	update_option( 'r15_galleries', array_combine( array_values( $links ), array_map( static fn( $id ) => wc_get_product( $id )->get_gallery_image_ids(), array_values( $links ) ) ), false );
} else {
	r10_check( 0 === r15_counts()[2], 'bez odobrenja nijedna fotografija ne izlazi iz testa, nema privitaka' );
}

// --- 5. Statuses, counters, log. ---
Activity::forget();
$admin = array_values( array_filter( Imports::rows(), static fn( $r ) => 'asbis' === $r['id'] ) )[0] ?? array();
r10_check( count( $links ) === $admin['products'] && (int) $cat['products'] === $admin['catalog']['products'] && count( $choice ) === $admin['catalog']['selected'], 'brojači: u trgovini / katalog / u odabiru', $admin['products'] . ' / ' . $admin['catalog']['products'] . ' / ' . $admin['catalog']['selected'] );
r15_info( 'oznaka: ' . $admin['status']['label'] . ' — ' . str_replace( "\n", ' | ', (string) $admin['status']['title'] ) );
$log = array_unique( array_column( r10_log( 'asbis', 0 ), 'event' ) );
r10_check( in_array( 'connection.ok', $log, true ) && in_array( 'catalog.ok', $log, true ) && in_array( 'import.full', $log, true ), 'log: povezivanje, katalog, uvoz', implode( ', ', $log ) );

// --- 6. Same files again: nothing saved, no photo asked for. ---
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'asbis' );
r10_refresh( 'asbis' );
Catalogs::queue_offers( r10_id( 'asbis' ) );
r10_jobs();
r10_sync( 'asbis' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
$req = r15_requests( $mark );
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0 && ! isset( $req['photo'] ) && ! isset( $req['photo-cache'] ), 'ponovna sinkronizacija: 0 spremanja, 0 privitaka, bez zahtjeva za fotografije', sprintf( '%d/%d/%d %s', $n1 - $n0, $s1 - $s0, $a1 - $a0, wp_json_encode( $req ) ) );

// --- 7. Controlled catalog copy: a product without a gallery takes another product's main photo URL. ---
if ( R15_PHOTOS || R15_FAKE ) {
	$solo_sku  = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => 1 === count( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) ), ARRAY_FILTER_USE_BOTH ) );
	$donor     = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => $s !== $solo_sku, ARRAY_FILTER_USE_BOTH ) );
	$donor_url = (string) ( json_decode( (string) $rows[ $donor ]['content'], true )['image'][0] ?? '' );
	$solo_url  = (string) ( json_decode( (string) $rows[ $solo_sku ]['content'], true )['image'][0] ?? '' );
	$shared    = array_filter( $links, static fn( $id, $s ) => $s !== $solo_sku && in_array( $solo_url, (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ), true ), ARRAY_FILTER_USE_BOTH );
	$xml       = (string) file_get_contents( R10_FEEDS . '/ProductList.xml' );
	$xml       = (string) preg_replace( '#(<ProductCode>' . preg_quote( $solo_sku, '#' ) . '</ProductCode>.*?<Images>\s*<Image>)[^<]*(</Image>)#s', '${1}' . $donor_url . '${2}', $xml, 1 );
	file_put_contents( R10_FEEDS . '/ProductList.xml', $xml );
	@unlink( R10_FEEDS . '/ProductList.xml.zip' ); // phpcs:ignore
	$zip = new ZipArchive();
	$zip->open( R10_FEEDS . '/ProductList.xml.zip', ZipArchive::CREATE );
	$zip->addFile( R10_FEEDS . '/ProductList.xml', 'ProductList.xml' );
	$zip->close();

	[ $n0, $s0, $a0 ] = r15_counts();
	$mark = r15_mark();
	r15_stale( 'asbis' );
	r10_refresh( 'asbis' );
	r10_jobs();
	r10_sync( 'asbis' );
	r15_media();
	[ $n1, $s1, $a1 ] = r15_counts();
	wp_cache_flush();
	$req = r15_requests( $mark );
	$old_gone = false === get_post_status( (int) ( get_option( 'r15_thumbs' )[ $links[ $solo_sku ] ] ?? 0 ) );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( static fn( $id ) => (int) get_post_thumbnail_id( $id ), array_values( $links ) ) ), false );
	r10_check( array() === $shared ? $old_gone : ! $old_gone, array() === $shared ? 'zamijenjena fotografija koju ništa drugo ne koristi je uklonjena (R10)' : 'zamijenjena fotografija koju koristi drugi proizvod ostaje (R10)', sprintf( '%s, dijeli %d', $solo_sku, count( $shared ) ) );
	r10_check( (int) get_post_thumbnail_id( $links[ $solo_sku ] ) === (int) get_post_thumbnail_id( $links[ $donor ] ) && 0 === $a1 - $a0 && ! isset( $req['photo'] ) && ! isset( $req['photo-cache'] ), 'ista adresa kod drugog proizvoda: isti privitak, bez preuzimanja', sprintf( 'privitak %d / %d, novih %d, %s', get_post_thumbnail_id( $links[ $solo_sku ] ), get_post_thumbnail_id( $links[ $donor ] ), $a1 - $a0, wp_json_encode( $req ) ) );
}

// --- 2.1.8: every row is a real source field; brand and EAN follow the mapped field. ---
$id218   = r10_id( 'asbis' );
$view218 = r10_call( 'GET', '/v1/connections/asbis/catalog' );
$rows218 = (array) ( $view218['fields'] ?? array() );
$by_key  = array_column( $rows218, null, 'key' );
$desc_id = ConnectByCode\Hub\Catalog\Source_Fields::id( 'cjenik', 'DESCRIPTION' );
$vend_id = ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'Vendor' );
$ean_id  = ConnectByCode\Hub\Catalog\Source_Fields::id( 'cjenik', 'EAN' );
$labels  = array_count_values( array_map( static fn( $f ) => $f['source'] . ':' . $f['label'], $rows218 ) );
r10_check(
	! isset( $by_key['name'] ) && ! isset( $by_key['short_description'] ) && ! isset( $by_key['brand'] ) && ! isset( $by_key['ean'] ) && ! isset( $by_key['warranty'] )
	&& 1 === ( $labels['cjenik:DESCRIPTION'] ?? 0 ) && isset( $by_key[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'ProductDescription' ) ], $by_key[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'cjenik', 'VENDOR_NAME' ) ], $by_key[ $vend_id ] )
	&& array() === array_filter( $labels, static fn( $n ) => $n > 1 ),
	'2.1.8: spojeni ključevi (naziv, kratki opis, brend, EAN, jamstvo) nisu redak; svako izvorno polje jednom, pod svojim izvorom',
	wp_json_encode( array_keys( array_filter( $labels, static fn( $n ) => $n > 1 ) ) )
);
$settings218 = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id218 ) ), true );
$sample218   = array_slice( array_keys( $links ), 0, 40 );
$items218    = ConnectByCode\Hub\Catalog\Feed::items( $id218, $settings218, array_map( 'strval', $sample218 ) );
$bad         = array();

foreach ( $items218 as $item ) {
	$content = (array) json_decode( (string) $rows[ $item['sku'] ]['content'], true );
	$brand   = trim( (string) ( $content[ $vend_id ] ?? '' ) );
	$ean     = ConnectByCode\Hub\Catalog\Gtin::best( preg_split( '/[\s,;\/]+/', trim( (string) ( $content[ $ean_id ] ?? '' ) ) ) ?: array() );

	if ( $item['brand'] !== $brand || $item['ean'] !== $ean || trim( (string) ( $content[ $desc_id ] ?? '' ) ) !== (string) ( $item['fields']->name ?? '' ) ) {
		$bad[] = $item['sku'];
	}
}

r10_check( count( $items218 ) > 0 && array() === $bad, '2.1.8: naziv, brend (marže) i EAN (spajanje ponuda) čitaju točno mapirano izvorno polje (DESCRIPTION, Vendor, EAN cjenika)', count( $items218 ) . ' artikala, razlika ' . count( $bad ) );
$want_brands = array();

foreach ( $rows as $row ) {
	if ( in_array( $row['category_id'], R15_CHOICE, true ) ) {
		$b                 = trim( (string) ( ( (array) json_decode( (string) $row['content'], true ) )[ $vend_id ] ?? '' ) );
		$want_brands[ $b ] = ( $want_brands[ $b ] ?? 0 ) + 1;
	}
}

$got_brands = array();

foreach ( ConnectByCode\Hub\Catalog\Store::brands( $id218, R15_CHOICE ) as [ $b, $n ] ) {
	$got_brands[ $b ] = $n;
}

ksort( $want_brands );
ksort( $got_brands );
r10_check( $want_brands === $got_brands, '2.1.8: popis brendova za marže iz istog mapiranog polja (Vendor)', count( $got_brands ) . ' brendova' );

// A mapping saved before 2.1.8 on a merged key (written as the older version stored it) keeps its meaning
// and is marked for the shop to check; it is only for the way to the source fields, never a new mapping.
$legacy = $settings218['fields'];
unset( $legacy[ $desc_id ] );
$legacy['name']     = 'name';
$legacy[ $desc_id ] = 'short_description';
$stored218          = $settings218;
$stored218['fields'] = $legacy;
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored218 ), $id218 ) );
ConnectByCode\Hub\Catalog\Feed::forget_keeps();
$after  = array_column( (array) ( r10_call( 'GET', '/v1/connections/asbis/catalog' )['fields'] ?? array() ), null, 'key' );
$item   = ConnectByCode\Hub\Catalog\Feed::items( $id218, $stored218, array( (string) $sample218[0] ) )[0] ?? array();
r10_check(
	! empty( $after['name']['merged'] ) && 'DESCRIPTION' === ( $after['name']['label'] ?? '' ) && '' === ( $after['name']['target'] ?? 'x' )
	&& (string) $rows[ $sample218[0] ]['name'] === (string) ( $item['fields']->name ?? '' ),
	'2.1.8: staro spojeno mapiranje (Naziv) radi kao prije, redak je označen za provjeru, bez preporuke',
	wp_json_encode( array( $after['name']['merged'] ?? null, $item['fields']->name ?? null ), JSON_UNESCAPED_UNICODE )
);

$post    = static fn( array $fields ): array => r10_call( 'POST', '/v1/connections/asbis/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $fields, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
$same    = $post( $legacy );
$kept    = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id218 ) ), true );
$rule    = array_column( (array) ( r10_call( 'GET', '/v1/connections/asbis/catalog' )['stock']['fields'] ?? array() ), null, 'key' );
r10_check(
	! isset( $same['error'] ) && 'name' === ( $kept['fields']['name'] ?? '' ) && ! isset( $rule['name'] ),
	'2.1.8: ponovno spremanje zadržava staro spojeno mapiranje; spojeni ključ nije ponuđen pravilima zalihe',
	wp_json_encode( array( $same['error'] ?? '', $kept['fields']['name'] ?? null, isset( $rule['name'] ) ), JSON_UNESCAPED_UNICODE )
);

// A new or another destination on the merged key is refused on the server, and nothing is saved.
$moved         = array_map( static fn( $target ) => 'description' === $target ? '' : $target, $legacy );
$moved['name'] = 'description';
$refused       = $post( $moved );
$kept          = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id218 ) ), true );
r10_check( str_contains( (string) ( $refused['error'] ?? '' ), 'Spojeno polje' ) && 'name' === ( $kept['fields']['name'] ?? '' ), '2.1.8: drugo odredište na spojenom ključu poslužitelj odbija (422), spremljeno ostaje', wp_json_encode( array( $refused['error'] ?? '', $kept['fields']['name'] ?? null ) ) );

$drop         = $legacy;
$drop['name'] = '';
$dropped      = $post( $drop );
$kept         = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id218 ) ), true );
$after        = array_column( (array) ( r10_call( 'GET', '/v1/connections/asbis/catalog' )['fields'] ?? array() ), null, 'key' );
r10_check( ! isset( $dropped['error'] ) && '' === (string) ( $kept['fields']['name'] ?? '' ) && ! isset( $after['name'] ), '2.1.8: „Ne uvozi” na spojenom retku uklanja ga (prijelaz na izvorna polja)', wp_json_encode( array( $dropped['error'] ?? '', $kept['fields']['name'] ?? null, isset( $after['name'] ) ) ) );

r15_info( sprintf( 'ukupno %.0f s; vrh memorije %.0f MB; zahtjevi: %s', microtime( true ) - $t0, memory_get_peak_usage() / 1048576, wp_json_encode( r15_requests() ) ) );
r15_no_missing();
r10_summary();
