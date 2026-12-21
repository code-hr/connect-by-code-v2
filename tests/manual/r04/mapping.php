<?php
/**
 * R04b in the sandbox, after scenarios.php (its connections stay): the mapping table grouped by source,
 * original keys only, join keys marked, derived fields apart, saved mappings unchanged, one WooCommerce
 * field per mapping across all sources, every MICROLINE catalog and price list field (kits stay out),
 * the price list pass learning its fields, a local read of stored files filling the registry without a
 * request, and ASBIS, MSAN and ALSO from local copies of the fixtures.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r04_feeds();

Settings::save(
	array(
		'stock_mode'    => 'quantity',
		'skip_no_image' => false,
		'skip_no_stock' => false,
	)
);

const R04B_C = 'c00000045';

$fixtures = dirname( __DIR__, 2 ) . '/fixtures/';

function r04b_requests(): int {
	return is_file( R04_DIR . '/requests.log' ) ? count( (array) file( R04_DIR . '/requests.log' ) ) : 0;
}

/** @return array{sources: list<array<string, string>>, fields: array<string, array<string, mixed>>, settings: array<string, mixed>} */
function r04b_view( string $supplier ): array {
	$answer = r04_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$fields = array();

	foreach ( (array) ( $answer['fields'] ?? array() ) as $row ) {
		$fields[ (string) $row['key'] ] = (array) $row;
	}

	return array(
		'sources'  => (array) ( $answer['sources'] ?? array() ),
		'fields'   => $fields,
		'settings' => (array) ( $answer['settings'] ?? array() ),
	);
}

/** @return list<string> "source:path" of every field of the registry. */
function r04b_paths( int $id ): array {
	return array_map( static fn ( array $row ): string => $row[0] . ':' . $row[1], Db::lists( "SELECT source, path FROM {catalog_fields} WHERE connection_id = ? AND source <> ''", array( $id ) ) );
}

/**
 * Every path of the records of an XML file, as a reference read with DOM (not the plugin's code).
 *
 * @param callable(DOMElement): bool $keep
 * @return list<string>
 */
function r04b_reference( string $file, string $tag, string $source, callable $keep ): array {
	$doc = new DOMDocument();
	$doc->load( $file );
	$out = array();

	$walk = static function ( DOMElement $element, string $path ) use ( &$walk, &$out, $source ): void {
		foreach ( $element->attributes as $attribute ) {
			$out[ $source . ':' . ( '' === $path ? '' : $path . '/' ) . '@' . $attribute->nodeName ] = true;
		}

		$children = false;

		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				$children = true;
				$walk( $child, '' === $path ? $child->nodeName : $path . '/' . $child->nodeName );
			}
		}

		if ( ! $children && '' !== $path ) {
			$out[ $source . ':' . $path ] = true;
		}
	};

	foreach ( $doc->getElementsByTagName( $tag ) as $record ) {
		if ( $record->parentNode === $doc->documentElement && $keep( $record ) ) {
			$walk( $record, '' );
		}
	}

	$paths = array_keys( $out );
	sort( $paths );

	return $paths;
}

/** @param list<string> $a */
function r04b_same( array $a, array $b ): bool {
	sort( $a );
	sort( $b );

	return $a === $b;
}

// ---------------------------------------------------------------- 1. MICROLINE: groups, original keys, links, derived.

$ml   = r04_id( 'microline' );
$view = r04b_view( 'microline' );
$ids  = array_column( $view['sources'], 'id' );

r04_check( array( 'katalog', 'cjenik', 'detalji' ) === $ids, 'MICROLINE: skupine Katalog, Cjenik, Detalji artikla (bez „Izvedena polja”)', wp_json_encode( $view['sources'] ) );
r04_check( 'ItemListAndData.ashx' === ( $view['sources'][0]['file'] ?? '' ) && 'PriceList.ashx' === ( $view['sources'][1]['file'] ?? '' ), 'MICROLINE: naziv datoteke izvora bez pristupnih podataka', wp_json_encode( array_column( $view['sources'], 'file' ) ) );

$labels = array_column( array_values( $view['fields'] ), 'label' );
$joined = array_filter( $labels, static fn ( string $label ): bool => str_contains( $label, ': ' ) );
r04_check( array() === $joined && ! isset( array_values( $view['fields'] )[0]['path'] ), 'MICROLINE: samo izvorni ključevi, bez retka „Katalog: …, Cjenik: …”', wp_json_encode( array_values( $joined ) ) );

$by = array();

foreach ( $view['fields'] as $key => $row ) {
	$by[ $row['source'] . ':' . $row['label'] ] = $key;
}

r04_check( 'sku' === ( $by['katalog:key'] ?? '' ) && ! empty( $view['fields']['sku']['link'] ), 'MICROLINE: katalog key nosi SKU i označen je kao ključ povezivanja' );
r04_check( isset( $by['cjenik:@key'] ) && ! empty( $view['fields'][ $by['cjenik:@key'] ]['link'] ) && '' === (string) $view['fields'][ $by['cjenik:@key'] ]['target'], 'MICROLINE: cjenik @key je zasebno polje, ključ povezivanja, bez odredišta' );
r04_check( isset( $by['katalog:mass/@uom'], $by['katalog:length/@uom'], $by['katalog:warranty/@uom'] ), 'MICROLINE: puna putanja atributa (mass/@uom, length/@uom)' );
r04_check( isset( $by['katalog:name'], $by['cjenik:name'] ) && $by['katalog:name'] !== $by['cjenik:name'], 'MICROLINE: isti naziv (name) u dva izvora su dva polja' );
r04_check( 'image' === ( $by['katalog:pictureURLHighResolution'] ?? '' ) && 'price' === ( $by['cjenik:@sp'] ?? '' ) && 'stock' === ( $by['cjenik:@quantityAvailable'] ?? '' ), 'MICROLINE: postojeći ključevi prikazani na svojim izvornim poljima (image, price, stock)' );

$rules = array();

foreach ( $view['fields'] as $key => $row ) {
	if ( ! empty( $row['rule'] ) ) {
		$rules[ $key ] = $row['source'] . ':' . $row['label'] . ' + ' . implode( ', ', array_map( static fn ( array $at ): string => $at[0] . ':' . $at[1], (array) $row['rule'] ) );
	}
}

r04_check( array() === array_filter( $view['fields'], static fn ( array $row ): bool => '' === (string) $row['source'] || isset( $row['derived'] ) ), 'MICROLINE: nijedan redak izvan izvora ni „izvedeni” redak', wp_json_encode( array_keys( array_filter( $view['fields'], static fn ( array $row ): bool => '' === (string) $row['source'] ) ) ) );
r04_check(
	'katalog:name + cjenik:name' === ( $rules['name'] ?? '' ) && 'katalog:warranty + katalog:warranty/@uom' === ( $rules['warranty'] ?? '' ) && 2 === count( $rules ),
	'MICROLINE: složena pravila vidljivo označena na svom izvornom polju (name čita i cjenik, warranty i jedinicu)',
	wp_json_encode( $rules )
);
r04_check( 'specs' === ( $by['detalji:description'] ?? '' ), 'MICROLINE: tablica specifikacija je izvorno polje description u Detalji artikla', wp_json_encode( $view['fields']['specs'] ?? null ) );

// Every field of the files: the catalog's records, the price list's without kits (V1 does not import them).
$catalog_ref = r04b_reference( $fixtures . 'microline-catalog.xml', 'item', 'katalog', static fn (): bool => true );
$price_ref   = r04b_reference( $fixtures . 'microline-price-full.xml', 'item', 'cjenik', static fn ( DOMElement $row ): bool => 'true' !== strtolower( $row->getAttribute( 'isKit' ) ) );
$registry    = r04b_paths( $ml );
$missing     = array_values( array_diff( array_merge( $catalog_ref, $price_ref ), $registry ) );

r04_check( array() === $missing, 'MICROLINE: registar ima sva polja kataloga (' . count( $catalog_ref ) . ') i cjenika (' . count( $price_ref ) . ')', wp_json_encode( $missing ) );

foreach ( array( 'maxDiscount', 'maxDiscount/@uom', 'discounts', 'discountsValidInterval', 'commentForPL' ) as $path ) {
	r04_check( in_array( 'cjenik:' . $path, $registry, true ) && isset( $by[ 'cjenik:' . $path ] ), 'MICROLINE: polje cjenika ' . $path . ' u registru i tablici' );
}

r04_check( ! in_array( 'cjenik:@userConfigurableKit', $registry, true ) && ! in_array( 'cjenik:@everythingAvailable', $registry, true ), 'MICROLINE: polja samo kompleta nisu u registru (kompleti se ne uvoze)' );

// A mapping saved on the keys (as before R04b) comes back unchanged, and one saved on a source field a key
// shows is that key.
$categories = array_map( static fn ( $node ): string => (string) $node[0], (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['categories'] ?? array() ) );
$saved      = array( 'sku' => 'sku', 'name' => 'name', 'price' => 'regular_price', 'stock' => 'stock_quantity', 'ean' => 'global_unique_id', 'image' => 'images', 'weight' => 'weight', 'model' => '' );
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $categories, 'fields' => $saved ) );
$before = (array) ( r04b_view( 'microline' )['settings']['fields'] ?? array() );
r04_check( array_filter( $saved ) === array_filter( $before ), 'MICROLINE: spremljeno mapiranje (interni ključevi) nepromijenjeno', wp_json_encode( $before ) );

$alias      = $before;
unset( $alias['image'] );
$alias[ Source_Fields::id( 'katalog', 'pictureURLHighResolution' ) ] = 'images';
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $categories, 'fields' => $alias ) );
$after = (array) ( r04b_view( 'microline' )['settings']['fields'] ?? array() );
r04_check( 'images' === ( $after['image'] ?? '' ) && ! isset( $after[ Source_Fields::id( 'katalog', 'pictureURLHighResolution' ) ] ), 'MICROLINE: mapiranje na izvorno polje ključa sprema se pod postojećim ključem', wp_json_encode( $after ) );

// One WooCommerce field takes one field, across sources.
$twice = array_merge( $before, array( $by['cjenik:name'] => 'description', $by['katalog:basePrice'] => 'description' ) );
$error = r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $categories, 'fields' => $twice ) );
r04_check( str_starts_with( (string) ( $error['error'] ?? '' ), 'Isto odredište' ), 'zauzetost odredišta vrijedi kroz sve izvore (katalog + cjenik na isti opis odbijeno)', wp_json_encode( array( $error, $twice ) ) );

// ---------------------------------------------------------------- 2. Price list pass learns its fields.

Db::run( "DELETE FROM {catalog_fields} WHERE connection_id = ? AND source = 'cjenik'", array( $ml ) );
Db::run( 'DELETE FROM {calls}' ); // Sandbox only: the confirmed MICROLINE interval.
Catalogs::queue_offers( $ml );
r04_jobs();
$registry = r04b_paths( $ml );
r04_check( array() === array_values( array_diff( $price_ref, $registry ) ), 'prolaz cijena (cjenik) otkriva polja cjenika', wp_json_encode( array_values( array_diff( $price_ref, $registry ) ) ) );

// ---------------------------------------------------------------- 3. Local read of stored files after an update.

Db::run( 'DELETE FROM {catalog_fields}' );
$requests = r04b_requests();
update_option( Worker::FIELDS_SCAN, 1, false );
Worker::scan_fields();
r04_jobs();

$registry = r04b_paths( $ml );
r04_check( array() === array_values( array_diff( array_merge( $catalog_ref, $price_ref ), $registry ) ), 'lokalno popunjavanje: MICROLINE registar iz spremljenih datoteka', count( $registry ) . ' polja' );
// Downloaded files are read locally; only a per item source without a stored answer may ask for an item,
// the next one when an item has no data, three at most (R04f, R04g).
$asked = array_slice( is_file( R04_DIR . '/requests.log' ) ? (array) file( R04_DIR . '/requests.log' ) : array(), $requests );
$items = count( array_filter( $asked, static fn ( string $line ): bool => str_contains( $line, 'Report.ItemData.ashx' ) ) );
r04_check( count( $asked ) === $items && $items <= 3, 'lokalno popunjavanje: bez preuzimanja datoteka (najviše tri uzorka ItemData)', count( $asked ) . ' zahtjeva, ItemData ' . $items );
r04_check( count( r04b_paths( r04_id( 'c00000043' ) ) ) > 0 && false === get_option( Worker::FIELDS_SCAN ), 'lokalno popunjavanje: i vlastiti dobavljači, jednom' );

// ---------------------------------------------------------------- 4. Own supplier: two sources, names as in the files.

$catalog = array();
$prices  = array();

for ( $i = 1; $i <= 4; $i++ ) {
	$catalog[] = array(
		'Sifra'    => sprintf( 'B-%03d', $i ),
		'Naziv'    => 'Dva izvora ' . $i,
		'Grupa'    => 'G',
		'Kolicina' => '99',
	);
	$prices[]  = array(
		'Sifra'    => sprintf( 'B-%03d', $i ),
		'Cijena'   => number_format( 30 + $i, 2, '.', '' ),
		'Kolicina' => (string) ( 5 + $i ),
		'Akcija'   => 'Akcija ' . $i,
	);
}

r04_csv( 'b.csv', $catalog );
r04_csv( 'b-cijene.csv', $prices );
$saved = r04_connect(
	R04B_C,
	'R04b dva izvora',
	'b.csv',
	'b-cijene.csv',
	null,
	array(),
	array(),
	array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'cijena', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ),
	array( 'sifra' => 'sku', 'naziv' => 'name', 'cijena' => 'regular_price', 'kolicina' => 'stock_quantity' )
);
r04_check( empty( $saved['error'] ), 'dva izvora: povezano', (string) ( $saved['error'] ?? '' ) );

$view = r04b_view( R04B_C );
$by   = array();

foreach ( $view['fields'] as $key => $row ) {
	$by[ $row['source'] . ':' . $row['label'] ] = $key;
}

r04_check( array( 'katalog', 'cjenik' ) === array_column( $view['sources'], 'id' ) && 'Cijene i zalihe' === ( $view['sources'][1]['name'] ?? '' ), 'dva izvora: skupine po izvorima iz postavki povezivanja', wp_json_encode( $view['sources'] ) );
r04_check( 'b.csv' === ( $view['sources'][0]['file'] ?? '' ) && 'b-cijene.csv' === ( $view['sources'][1]['file'] ?? '' ), 'dva izvora: nazivi datoteka', wp_json_encode( array_column( $view['sources'], 'file' ) ) );
r04_check( 'sifra' === ( $by['katalog:Sifra'] ?? '' ) && 'kolicina' === ( $by['katalog:Kolicina'] ?? '' ), 'dva izvora: izvorna velika i mala slova, spremljeni ključ ostaje', wp_json_encode( $by ) );
r04_check( isset( $by['cjenik:Kolicina'], $by['cjenik:Sifra'] ) && 'kolicina' !== $by['cjenik:Kolicina'], 'dva izvora: istoimeni stupac cjenika je zasebno polje' );
r04_check( 'cijena' === ( $by['cjenik:Cijena'] ?? '' ) && isset( $by['cjenik:Akcija'] ), 'dva izvora: stupci samo iz cjenika u skupini cjenika' );
r04_check( ! empty( $view['fields'][ $by['katalog:Sifra'] ?? '' ]['link'] ) && ! empty( $view['fields'][ $by['cjenik:Sifra'] ?? '' ]['link'] ) && empty( $view['fields']['naziv']['link'] ), 'dva izvora: ključevi povezivanja označeni (Sifra ↔ Sifra)' );

$categories = array_map( 'strval', (array) ( $view['settings']['categories'] ?? array() ) );
$base       = array( 'sifra' => 'sku', 'naziv' => 'name', 'cijena' => 'regular_price', 'kolicina' => 'stock_quantity' );
$error      = r04_call( 'POST', '/v1/connections/' . R04B_C . '/settings', array( 'categories' => $categories, 'fields' => $base + array( $by['cjenik:Kolicina'] => 'stock_quantity' ) ) );
r04_check( str_starts_with( (string) ( $error['error'] ?? '' ), 'Isto odredište' ), 'dva izvora: isto odredište iz dva izvora odbijeno', wp_json_encode( $error ) );

$requests = r04b_requests();
r04_remap( R04B_C, $base + array( $by['cjenik:Akcija'] => 'short_description' ) );
r04_imports();
r04_sync( R04B_C );
wp_cache_flush();
$b1 = wc_get_product( wc_get_product_id_by_sku( 'B-001' ) );
r04_check( $b1 instanceof WC_Product && 'Akcija 1' === $b1->get_short_description( 'edit' ), 'dva izvora: polje cjenika mapirano u WooCommerce', $b1 instanceof WC_Product ? $b1->get_short_description( 'edit' ) : 'nema' );
r04_check( r04b_requests() === $requests, 'dva izvora: promjena mapiranja bez zahtjeva dobavljaču' );

// ---------------------------------------------------------------- 5. One source.

$view = r04b_view( 'c00000041' );
r04_check( array( 'katalog' ) === array_column( $view['sources'], 'id' ) && array() === array_filter( $view['fields'], static fn ( array $row ): bool => 'katalog' !== $row['source'] ), 'jedan izvor: jedna skupina sa svim poljima', wp_json_encode( $view['sources'] ) );

// ---------------------------------------------------------------- 6. ASBIS, MSAN and ALSO from local copies of the fixtures.

$quick = array(
	'asbis' => array(
		1000501,
		array( 'asbis-ProductList.xml' => 'asbis-itemList.xml', 'asbis-PriceAvail.xml' => 'asbis-PriceAvail.xml' ),
		array( array( 'asbis-itemList.xml', 'Product', 'katalog' ), array( 'asbis-PriceAvail.xml', 'PRICE', 'cjenik' ) ),
		array( 'price' => 'cjenik:MY_PRICE', 'image' => 'katalog:Images/Image', 'sku' => 'katalog:ProductCode' ),
		array( 'cjenik:WIC' ),
	),
	'msan'  => array(
		1000502,
		array( 'GetProductsList.xml' => 'msan-products.xml', 'GetProductsPriceList.xml' => 'msan-prices.xml' ),
		array( array( 'msan-products.xml', 'Table', 'katalog' ), array( 'msan-prices.xml', 'Table', 'cjenik' ) ),
		array( 'price' => 'cjenik:ProductPartnerPrice', 'description' => 'katalog:MarketingDescription', 'sku' => 'katalog:ProductCode' ),
		array( 'cjenik:ProductCode' ),
	),
	'also'  => array(
		1000503,
		array( 'also-catalog.xml' => 'also-catalog.xml' ),
		array( array( 'also-catalog.xml', 'viewCustomerDiscount', 'katalog' ) ),
		array( 'price' => 'katalog:NetoPrice', 'image' => 'katalog:image', 'sku' => 'katalog:BrojArtikla' ),
		array(),
	),
);

foreach ( $quick as $supplier => [ $id, $files, $refs, $shown, $links ] ) {
	$source = Registry::catalog( $supplier );

	foreach ( $files as $stored => $fixture ) {
		wp_mkdir_p( dirname( Files::path( $id, $stored ) ) );
		copy( $fixtures . $fixture, Files::path( $id, $stored ) );
	}

	$registry = new Field_Registry( $id );
	$registry->until( microtime( true ) + 20 );
	$whole = $source->scan_fields( $id, $registry );

	$reference = array();

	foreach ( $refs as [ $file, $tag, $at ] ) {
		$reference = array_merge( $reference, r04b_reference( $fixtures . $file, $tag, $at, static fn (): bool => true ) );
	}

	$missing = array_values( array_diff( $reference, r04b_paths( $id ) ) );
	r04_check( $whole && array() === $missing, strtoupper( $supplier ) . ': sva polja svih izvora u registru (' . count( $reference ) . ')', wp_json_encode( $missing ) );

	$origins = $source->origins();
	$table   = Fields::describe( $source->fields(), null, false, $id, $origins, $source->sources( array() ), count( $origins['sku'] ?? array() ) > 1 ? $origins['sku'] : array() );
	$rows    = array();

	foreach ( $table['fields'] as $row ) {
		$rows[ $row['key'] ] = $row;
	}

	$ok = true;

	foreach ( $shown as $key => $place ) {
		$ok = $ok && isset( $rows[ $key ] ) && $place === $rows[ $key ]['source'] . ':' . $rows[ $key ]['label'];
	}

	foreach ( $links as $place ) {
		[ $at, $path ] = explode( ':', $place, 2 );
		$ok            = $ok && ! empty( $rows[ Source_Fields::id( $at, $path ) ]['link'] ) && ! empty( $rows['sku']['link'] );
	}

	$recommended = array_filter( array_column( $table['fields'], 'target', 'key' ) );
	r04_check( $ok && 'regular_price' === ( $recommended['price'] ?? '' ), strtoupper( $supplier ) . ': isti sustav mapiranja (izvorna polja, ključevi povezivanja, preporučeno mapiranje)', wp_json_encode( array_slice( $table['fields'], 0, 3 ) ) );

	Files::remove( $id );
	Db::run( 'DELETE FROM {catalog_fields} WHERE connection_id = ?', array( $id ) );
}

r04_summary();
