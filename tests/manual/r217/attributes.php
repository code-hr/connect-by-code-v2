<?php
/**
 * 2.1.8: "Atribut proizvoda", in the isolated WordPress of korak-r217a.sh (R217_ONLY_ATTRIBUTES). One own
 * supplier whose fields Color and Memory become product attributes named after the fields; a renamed one; two
 * fields of one name refused; the shop's own attribute kept; a saved mapping on a global attribute still
 * written and no longer offered for a new field; the mapping removed takes only its attributes away.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Targets;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

$r23_rules                  = (array) get_option( 'cbc_settings', array() );
$r23_rules['skip_no_image'] = false;
$r23_rules['skip_no_stock'] = false;
update_option( 'cbc_settings', $r23_rules );
Settings::reread();

const R23 = 'c0000223a';

$code    = static fn ( int $i ): string => sprintf( 'A%03d', $i );
$product = static function ( string $sku ) {
	wp_cache_flush();

	return wc_get_product( r15_links( R23 )[ $sku ] ?? 0 );
};
// Attribute name => [values, global] of the product.
$attrs   = static function ( string $sku ) use ( $product ): array {
	$out = array();
	$p   = $product( $sku );

	foreach ( $p ? $p->get_attributes() : array() as $attribute ) {
		$out[ $attribute->get_name() ] = array( $attribute->get_id() > 0 ? array_map( static fn ( $t ) => get_term( $t )->name, $attribute->get_options() ) : $attribute->get_options(), $attribute->get_id() > 0 );
	}

	ksort( $out );

	return $out;
};
$rewrite = static function (): void {
	Import::request_rewrite( R23 );
	r15_stale( R23 );
	r10_refresh( R23 );
	r10_sync( R23 );
};

r10_csv( 'a-k.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 5; $i++ ) {
		yield array(
			'ProductCode' => $code( $i ),
			'Naziv'       => 'Artikl ' . $i,
			'Grupa'       => 'Odabrano',
			'Cijena'      => '100.00',
			'Color'       => 'Black',
			'Memory'      => ( 8 * $i ) . ' GB',
			'Boja'        => 'Crna',
			'Mem'         => 'x',
		);
	}
} )() );

r10_call( 'POST', '/v1/connections', array( 'supplier' => R23, 'credentials' => array( 'label' => 'R23', 'mode' => 'link', 'sources' => (string) wp_json_encode( array( array( 'name' => 'Katalog', 'mode' => 'link', 'auth' => 'none', 'url' => r10_url( 'a-k.csv' ) ) ) ) ) ) );
r10_jobs();
r10_call( 'POST', '/v1/connections/' . R23 . '/keys', array( 'category' => 'grupa' ) );
r10_jobs();
$categories = array();

foreach ( (array) ( r10_call( 'GET', '/v1/connections/' . R23 . '/catalog' )['categories'] ?? array() ) as $node ) {
	if ( is_array( $node ) && 'Odabrano' === (string) ( $node[2] ?? '' ) ) {
		$categories[] = (string) $node[0];
	}
}

$save = static fn ( array $fields, ?array $names = null ): array => r10_call( 'POST', '/v1/connections/' . R23 . '/settings', array( 'categories' => $categories, 'fields' => $fields, 'intake' => Settings::intake() ) + ( null === $names ? array() : array( 'attribute_names' => $names ) ) );
$base = array( 'productcode' => 'sku', 'naziv' => 'name', 'cijena' => 'regular_price' );

// --- 1. The menu: "Atribut proizvoda" and "Atributi iz specifikacija"; global attributes only for saved mappings. ---
wc_create_attribute( array( 'name' => 'R23 Boja', 'slug' => 'r23-boja' ) );
register_taxonomy( 'pa_r23-boja', 'product' );
Targets::reset();
$menu    = array_column( Targets::menu(), 4, 0 );
$offered = array_keys( array_filter( $menu, static fn ( array $flags, string $id ): bool => empty( $flags['legacy'] ) && in_array( $id, array( 'attribute', 'specifications', 'pa_r23-boja' ), true ), ARRAY_FILTER_USE_BOTH ) );
sort( $offered );
r10_check( array( 'attribute', 'specifications' ) === $offered && ! empty( $menu['pa_r23-boja']['legacy'] ) && ! empty( $menu['attribute']['multi'] ) && 'Atribut proizvoda' === ( Targets::get( 'attribute' )['label'] ?? '' ), 'grupa Atributi nudi samo „Atribut proizvoda” (više polja) i „Atributi iz specifikacija”; globalni atribut samo za spremljeno mapiranje', wp_json_encode( array( $offered, $menu['pa_r23-boja'] ?? null ) ) );

// --- 2. Two fields, two attributes named after the fields; a saved global attribute mapping still written. ---
$answer = $save( $base + array( 'color' => 'attribute', 'memory' => 'attribute', 'boja' => 'pa_r23-boja' ) );
r10_jobs();
Sources::save( R23, array( 'label' => R23, 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( $categories ), 'catalog_categories' => count( $categories ), 'saved_at' => time() ) );
Import::start( R23 );
r10_imports();
$names = (array) ( json_decode( (string) Connections::find( R23 )['settings'], true )['attribute_names'] ?? array() );
r10_check( ! isset( $answer['error'] ) && array( 'color' => 'Color', 'memory' => 'Memory' ) === $names, 'naziv atributa = izvorni naziv polja (bez prijevoda)', wp_json_encode( array( $answer['error'] ?? null, $names ) ) );
r10_check(
	array( 'Color' => array( array( 'Black' ), false ), 'Memory' => array( array( '16 GB' ), false ), 'pa_r23-boja' => array( array( 'Crna' ), true ) ) === $attrs( $code( 2 ) ),
	'Color: Black i Memory: 16 GB su zasebni atributi proizvoda (bez globalne taksonomije); spremljeni globalni atribut i dalje radi',
	wp_json_encode( $attrs( $code( 2 ) ) )
);

// The shop adds its own attribute; the next import keeps it.
$p = $product( $code( 2 ) );
$own = new WC_Product_Attribute();
$own->set_id( 0 );
$own->set_name( 'Jamstvo' );
$own->set_options( array( '24 mj' ) );
$own->set_visible( true );
$list = $p->get_attributes();
$list['jamstvo'] = $own;
$p->set_attributes( $list );
$p->save();

// --- 3. Renamed through the gear: the attribute is renamed, the source key stays. ---
$answer = $save( $base + array( 'color' => 'attribute', 'memory' => 'attribute', 'boja' => 'pa_r23-boja' ), array( 'memory' => 'Memorija' ) );
r10_jobs();
$rewrite();
$a2 = $attrs( $code( 2 ) );
r10_check( ! isset( $answer['error'] ) && isset( $a2['Memorija'] ) && ! isset( $a2['Memory'] ) && array( array( '16 GB' ), false ) === $a2['Memorija'] && array( array( '24 mj' ), false ) === ( $a2['Jamstvo'] ?? null ) && 'attribute' === ( json_decode( (string) Connections::find( R23 )['settings'], true )['fields']['memory'] ?? '' ), 'promijenjen prikazni naziv (Memorija): stari atribut uklonjen, izvorni ključ isti; ručni atribut trgovine ostaje', wp_json_encode( array( $answer['error'] ?? null, $a2 ) ) );

// --- 4. Two fields of one name: refused, nothing saved, nothing merged. ---
$before = (string) Connections::find( R23 )['settings'];
$answer = $save( $base + array( 'color' => 'attribute', 'memory' => 'attribute', 'mem' => 'attribute', 'boja' => 'pa_r23-boja' ), array( 'memory' => 'Memorija', 'mem' => 'memorija' ) );
r10_check( str_contains( (string) ( $answer['error'] ?? '' ), 'isti naziv atributa' ) && $before === (string) Connections::find( R23 )['settings'], 'dva polja istog naziva atributa: spremanje odbijeno uz poruku, vrijednosti se ne spajaju', wp_json_encode( $answer ) );

// --- 5. The mapping removed: only its attributes go; the shop's and the global one stay. ---
$save( $base + array( 'boja' => 'pa_r23-boja' ) );
r10_jobs();
$rewrite();
$a3 = $attrs( $code( 2 ) );
r10_check( ! isset( $a3['Color'] ) && ! isset( $a3['Memorija'] ) && isset( $a3['Jamstvo'] ) && isset( $a3['pa_r23-boja'] ) && '' === (string) $product( $code( 2 ) )->get_meta( Product_Writer::ATTRIBUTE_KEYS, true ), 'uklonjeno mapiranje: uklonjeni samo Connectovi atributi; ručni i globalni ostaju', wp_json_encode( $a3 ) );

r10_summary();
