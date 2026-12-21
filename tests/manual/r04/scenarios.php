<?php
/**
 * R04 in the sandbox: every source field of a connection, as it stands in the file, is listed and mappable.
 * Own suppliers (JSON with nested objects and lists, XML with attributes and repeats, CSV with a separate
 * price list naming a column like the catalog) and MICROLINE from local copies of the fixtures. Checks:
 * registry and paths, fields only in later products, no secrets, two sources with one name, main photo
 * and gallery from two fields, normalization, the price list's price in WooCommerce (R09), a mapping
 * change without a supplier request, derived MICROLINE keys unchanged.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Schema;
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

const R04_J   = 'c00000041';
const R04_X   = 'c00000042';
const R04_C   = 'c00000043';
const R04_IMG = 'https://img.cbc-r04.invalid/';

wp_mkdir_p( R04_FEEDS );

$cost = static fn ( float $price ): float => round( $price * 1.15 * 1.25, 2 );
$near = static fn ( $a, float $b ): bool => abs( (float) $a - $b ) < 0.011;

function r04_photo( string $url, int $seed ): void {
	$path = R04_DIR . '/photos/' . wp_parse_url( $url, PHP_URL_HOST ) . '/' . basename( $url );
	wp_mkdir_p( dirname( $path ) );
	mt_srand( $seed );
	$image = imagecreatetruecolor( 64, 48 );
	imagefilledrectangle( $image, 0, 0, 63, 47, imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
	imagejpeg( $image, $path, 85 );
	imagedestroy( $image );
}

function r04_requests(): int {
	return is_file( R04_DIR . '/requests.log' ) ? count( (array) file( R04_DIR . '/requests.log' ) ) : 0;
}

/** @return array<string, array{source: string, path: string, sample: string}> */
function r04_registry( string $supplier ): array {
	$out = array();

	foreach ( Db::rows( 'SELECT field_key, source, path, sample FROM {catalog_fields} WHERE connection_id = ?', array( r04_id( $supplier ) ) ) as $row ) {
		$out[ (string) $row['field_key'] ] = array(
			'source' => (string) $row['source'],
			'path'   => (string) $row['path'],
			'sample' => (string) $row['sample'],
		);
	}

	return $out;
}

/** @return array<string, array<string, string>> Rows of the mapping table (GET …/catalog), by key. */
function r04_table( string $supplier ): array {
	$out = array();

	foreach ( (array) ( r04_call( 'GET', "/v1/connections/{$supplier}/catalog" )['fields'] ?? array() ) as $row ) {
		$out[ (string) $row['key'] ] = array_map( 'strval', (array) $row );
	}

	return $out;
}

function r04_media( int $guard = 50 ): void {
	global $wpdb;

	while ( $guard-- > 0 && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND images_at <= %d LIMIT 1', time() ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		Media_Queue::run();
	}
}

function r04_product( string $sku ): ?WC_Product {
	wp_cache_flush();
	$id = wc_get_product_id_by_sku( $sku );

	return $id > 0 ? wc_get_product( $id ) : null;
}

/** A source photo URL's attachment, by the source URL meta. */
function r04_attachment( string $url ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_source_url' AND meta_value = %s LIMIT 1", $url ) );
}

// ---------------------------------------------------------------- 1. Own supplier, nested JSON.

$json = array();

for ( $i = 1; $i <= 5; $i++ ) {
	$row = array(
		'sifra'     => sprintf( '%06d', 120 + $i ), // Leading zeros stay.
		'naziv'     => 'JSON proizvod ' . $i,
		'grupa'     => 'Grupa',
		'vpc'       => 1 === $i ? '12,50' : ( 2 === $i ? '0' : ( 3 === $i ? 'nije broj' : '20.00' ) ),
		'kolicina'  => 1 === $i ? '0' : '7',
		'link'      => 'https://b2b.cbc-r04.invalid/p?id=' . $i . '&token=TAJNA-' . $i,
		'api_token' => 'TAJNA-API',
		'slike'     => array(
			'glavna'   => R04_IMG . 'j' . $i . '-a.jpg',
			'galerija' => array( R04_IMG . 'j' . $i . '-b.jpg', R04_IMG . 'j' . $i . '-c.jpg' ),
		),
		'spec'      => array(
			array( 'naziv' => 'Boja', 'vrijednost' => 'Crna' ),
			array( 'naziv' => 'Masa', 'vrijednost' => '1,5 kg' ),
		),
		'dimenzije' => array( 'tezina' => '1,5' ),
	);

	if ( 5 === $i ) {
		$row['dodatno'] = array( 'jamstvo' => '24 mjeseca' ); // Only the last product has it.
	}

	$json[] = $row;

	foreach ( array( 'a', 'b', 'c' ) as $n => $letter ) {
		r04_photo( R04_IMG . 'j' . $i . '-' . $letter . '.jpg', $i * 10 + $n );
	}
}

r04_json( 'j.json', $json );

$main    = Source_Fields::id( 'katalog', 'slike/glavna' );
$gallery = Source_Fields::id( 'katalog', 'slike/galerija' );
$weight  = Source_Fields::id( 'katalog', 'dimenzije/tezina' );
$later   = Source_Fields::id( 'katalog', 'dodatno/jamstvo' );
$spec    = Source_Fields::id( 'katalog', 'spec/naziv' );

$saved = r04_connect( R04_J, 'R04 JSON', 'j.json', '', null, array( $main => 'images', $gallery => 'gallery', $weight => 'weight' ) );
r04_check( empty( $saved['error'] ), 'JSON: povezano, mapiranje s izvornim poljima spremljeno', (string) ( $saved['error'] ?? '' ) );

$registry = r04_registry( R04_J );
$paths    = array_column( $registry, 'path' );

foreach ( array( 'slike/glavna', 'slike/galerija', 'spec/naziv', 'spec/vrijednost', 'dimenzije/tezina' ) as $path ) {
	r04_check( in_array( $path, $paths, true ), 'JSON: ugniježđeno polje ' . $path . ' u registru' );
}

r04_check( isset( $registry[ $later ] ) && '24 mjeseca' === $registry[ $later ]['sample'], 'JSON: polje samo u zadnjem proizvodu (dodatno/jamstvo) s primjerom', (string) ( $registry[ $later ]['sample'] ?? 'nema' ) );
r04_check( isset( $registry[ $spec ] ) && str_contains( $registry[ $spec ]['sample'], 'Boja' ) && str_contains( $registry[ $spec ]['sample'], 'Masa' ), 'JSON: niz specifikacija je jedno polje s popisom vrijednosti', (string) ( $registry[ $spec ]['sample'] ?? '' ) );
r04_check( ! in_array( 'api_token', $paths, true ) && ! isset( $registry['api_token'] ), 'JSON: polje s tajnom (api_token) nije podatak proizvoda' );
r04_check( ! str_contains( (string) wp_json_encode( $registry ), 'TAJNA' ), 'JSON: tajna iz adrese nije u primjerima registra' );

$table = r04_table( R04_J );
r04_check( isset( $table[ $gallery ] ) && 'katalog' === $table[ $gallery ]['source'] && 'slike/galerija' === $table[ $gallery ]['label'], 'JSON: tablica mapiranja pokazuje izvorni naziv s punom putanjom', wp_json_encode( $table[ $gallery ] ?? array() ) );
r04_check( isset( $table['sifra'], $table['naziv'], $table['vpc'] ), 'JSON: stupci prve razine ostaju pod svojim ključem' );
r04_check( ! str_contains( (string) wp_json_encode( $table ), 'TAJNA' ), 'JSON: tablica mapiranja bez tajni' );

r04_media();
$p1 = r04_product( '000121' );
$p2 = r04_product( '000122' );
$p3 = r04_product( '000123' );

r04_check( null !== $p1, 'JSON: SKU s vodećim nulama (000121) ostaje tekst' );

if ( null !== $p1 ) {
	r04_check( $near( $p1->get_regular_price( 'edit' ), $cost( 12.5 ) ), 'JSON: decimalni zarez (12,50)', $p1->get_regular_price( 'edit' ) );
	r04_check( 0 === (int) $p1->get_stock_quantity() && 'outofstock' === $p1->get_stock_status(), 'JSON: stvarna nula zalihe', $p1->get_stock_quantity() . ' ' . $p1->get_stock_status() );
	r04_check( '1.5' === (string) $p1->get_weight( 'edit' ), 'JSON: težina 1,5 iz ugniježđenog polja', (string) $p1->get_weight( 'edit' ) );

	$featured = (int) $p1->get_image_id();
	$images   = array_map( 'intval', $p1->get_gallery_image_ids() );
	r04_check( $featured > 0 && r04_attachment( R04_IMG . 'j1-a.jpg' ) === $featured, 'JSON: glavna fotografija iz polja slike/glavna' );
	r04_check( array( r04_attachment( R04_IMG . 'j1-b.jpg' ), r04_attachment( R04_IMG . 'j1-c.jpg' ) ) === $images && ! in_array( 0, $images, true ), 'JSON: galerija iz drugog polja (slike/galerija), redom', wp_json_encode( $images ) );
}

echo 'INFO  cijena 0: ' . ( null === $p2 ? 'proizvod nije uvezen' : 'cijena "' . $p2->get_regular_price( 'edit' ) . '"' ) . "\n";
r04_check( null === $p3 || '' === (string) $p3->get_regular_price( 'edit' ), 'JSON: neispravna cijena ne upisuje broj', null === $p3 ? 'nije uvezen' : (string) $p3->get_regular_price( 'edit' ) );

// A mapping change: no supplier request, a background pass writes the new field; the same mapping again changes nothing.
$requests = r04_requests();
$fields   = array(
	'sifra'    => 'sku',
	'naziv'    => 'name',
	'vpc'      => 'regular_price',
	'kolicina' => 'stock_quantity',
	$main      => 'images',
	$gallery   => 'gallery',
	$weight    => 'weight',
);
r04_remap( R04_J, $fields ); // The wizard's first save remembers the fingerprint.
r04_jobs();
r04_sync( R04_J );

$started = microtime( true );
$remap   = r04_remap( R04_J, $fields + array( $later => 'short_description' ) );
$took    = microtime( true ) - $started;
r04_jobs();
r04_sync( R04_J );
$p5 = r04_product( '000125' );

r04_check( $remap && null !== $p5 && str_contains( $p5->get_short_description( 'edit' ), '24 mjeseca' ), 'promjena mapiranja: novo polje upisano u pozadini', null === $p5 ? 'nema' : $p5->get_short_description( 'edit' ) );
r04_check( r04_requests() === $requests, 'promjena mapiranja: bez zahtjeva dobavljaču', ( r04_requests() - $requests ) . ' zahtjeva' );
r04_check( ! r04_remap( R04_J, $fields + array( $later => 'short_description' ) ), 'isto mapiranje ne pokreće ponovni upis' );
echo 'INFO  spremanje mapiranja ' . round( $took * 1000 ) . " ms\n";

// ---------------------------------------------------------------- 2. Own supplier, XML with attributes and repeats.

$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<katalog>\n";

for ( $i = 1; $i <= 4; $i++ ) {
	$xml .= '<proizvod id="X' . $i . '"><sifra>X-' . $i . '</sifra><naziv>XML ' . $i . '</naziv><grupa>G</grupa><vpc>10.00</vpc><kolicina>3</kolicina>'
		. '<cijena valuta="EUR">10.00</cijena><slike><slika>' . R04_IMG . 'x' . $i . '-1.jpg</slika><slika>' . R04_IMG . 'x' . $i . '-2.jpg</slika></slike>'
		. ( 4 === $i ? '<napomena tip="interna">Samo ovdje</napomena>' : '' ) . "</proizvod>\n";
}

file_put_contents( R04_FEEDS . '/x.xml', $xml . "</katalog>\n" );
$saved = r04_connect( R04_X, 'R04 XML', 'x.xml' );
r04_jobs();
$registry = r04_registry( R04_X );
$paths    = array_column( $registry, 'path' );

r04_check( in_array( 'cijena/@valuta', $paths, true ), 'XML: atribut ugniježđenog elementa (cijena/@valuta)' );
r04_check( isset( $registry[ Source_Fields::id( 'katalog', 'slike/slika' ) ] ) && 2 === count( explode( "\n", $registry[ Source_Fields::id( 'katalog', 'slike/slika' ) ]['sample'] ) ), 'XML: ponovljeni element je jedno polje s popisom' );
r04_check( in_array( 'napomena/@tip', $paths, true ) && isset( $registry['napomena'] ), 'XML: polje i atribut samo u zadnjem zapisu' );
r04_check( isset( $registry['id'] ), 'XML: atribut zapisa (id) ostaje polje prve razine' );

// ---------------------------------------------------------------- 3. Own supplier, CSV catalog and a separate price list.

$catalog = array();
$prices  = array();

for ( $i = 1; $i <= 6; $i++ ) {
	$catalog[] = array(
		'sifra'    => sprintf( 'C-%03d', $i ),
		'naziv'    => 'CSV ' . $i,
		'grupa'    => 'G',
		'kolicina' => '99',
		'opis'     => 'Opis ' . $i,
	);
	$prices[]  = array(
		'sifra'    => sprintf( 'C-%03d', $i ),
		'cijena'   => number_format( 40 + $i, 2, '.', '' ),
		'kolicina' => (string) ( 10 + $i ),
	);
}

r04_csv( 'c.csv', $catalog );
r04_csv( 'c-cijene.csv', $prices );
$saved = r04_connect(
	R04_C,
	'R04 CSV i cjenik',
	'c.csv',
	'c-cijene.csv',
	null,
	array(),
	array(),
	array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'cijena', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ),
	array( 'sifra' => 'sku', 'naziv' => 'name', 'cijena' => 'regular_price', 'kolicina' => 'stock_quantity' )
);
r04_check( empty( $saved['error'] ), 'CSV + cjenik: povezano', (string) ( $saved['error'] ?? '' ) );

$registry = r04_registry( R04_C );
$own      = Source_Fields::id( 'cjenik', 'kolicina' );
r04_check( isset( $registry['kolicina'], $registry[ $own ] ) && 'cjenik' === $registry[ $own ]['source'], 'CSV + cjenik: isti naziv stupca u dva izvora su dva polja', wp_json_encode( array_keys( $registry ) ) );
$table = r04_table( R04_C );
r04_check( 'cjenik' === ( $table[ $own ]['source'] ?? '' ) && 'kolicina' === ( $table[ $own ]['label'] ?? '' ), 'CSV + cjenik: polje je u skupini svojeg izvora', wp_json_encode( $table[ $own ] ?? array() ) );

$c1 = r04_product( 'C-001' );
r04_check( null !== $c1 && $near( $c1->get_regular_price( 'edit' ), $cost( 41.0 ) ), 'CSV + cjenik: cijena iz cjenika u WooCommerceu', null === $c1 ? 'nema' : $c1->get_regular_price( 'edit' ) );

// A new price list alone (the offers job), then the shop's change run: the new price reaches WooCommerce (R09).
$prices[0]['cijena'] = '50.00';
r04_csv( 'c-cijene.csv', $prices );
Catalogs::queue_offers( r04_id( R04_C ) );
r04_jobs();
r04_sync( R04_C );
$c1 = r04_product( 'C-001' );
r04_check( null !== $c1 && $near( $c1->get_regular_price( 'edit' ), $cost( 50.0 ) ), 'CSV + cjenik: novi cjenik bez kataloga upisuje novu cijenu (R09)', null === $c1 ? 'nema' : $c1->get_regular_price( 'edit' ) );

// ---------------------------------------------------------------- 4. MICROLINE from local copies of the fixtures.

$fixtures = dirname( __DIR__, 2 ) . '/fixtures/';
copy( $fixtures . 'microline-catalog.xml', R04_FEEDS . '/microline-ItemListAndData.xml' );
copy( $fixtures . 'microline-price-full.xml', R04_FEEDS . '/microline-PriceList.xml' );

$answer = r04_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => array( 'access' => 'login', 'customer_key' => 'CBC-R04', 'password' => 'Test-R04' ) ) );
$ran = r04_jobs();
Db::run( 'DELETE FROM {calls}' ); // Sandbox only: the confirmed MICROLINE interval would hold the catalog in this one process.
$ran = array_merge( $ran, r04_refresh( 'microline' ) );

if ( r04_active( 'microline' ) < 100 ) {
	echo 'INFO  MICROLINE: ' . wp_json_encode( array( $answer['error'] ?? '', $ran, Db::row( 'SELECT status, error, message FROM {connections} WHERE supplier = ?', array( 'microline' ) ), r04_catalog( 'microline' )['error'] ?? null, array_slice( file( R04_DIR . '/requests.log' ), -4 ) ) ) . "\n";
}

$registry = r04_registry( 'microline' );
$table    = r04_table( 'microline' );
$paths    = array_map( static fn ( array $row ): string => $row['source'] . ':' . $row['path'], $registry );

r04_check( r04_active( 'microline' ) > 100, 'MICROLINE: katalog iz lokalnih kopija', (string) r04_active( 'microline' ) );

foreach ( array( 'katalog:basePrice', 'katalog:serialNumberOut', 'katalog:mass/@uom', 'cjenik:@availability', 'cjenik:@group' ) as $path ) {
	r04_check( in_array( $path, $paths, true ), 'MICROLINE: izvorno polje ' . $path . ' u registru' );
}

r04_check( 'pictureURLHighResolution' === ( $table['image']['label'] ?? '' ) && 'pictureURL' === ( $table['image_small']['label'] ?? '' ) && 'katalog' === ( $table['image']['source'] ?? '' ), 'MICROLINE: ključevi image / image_small prikazani kao izvorna polja kataloga', ( $table['image']['label'] ?? '' ) . ' | ' . ( $table['image_small']['label'] ?? '' ) );
r04_check( ! isset( $table[ Source_Fields::id( 'katalog', 'pictureURLHighResolution' ) ] ) && ! isset( $table[ Source_Fields::id( 'katalog', 'gtin' ) ] ), 'MICROLINE: izvorni duplikati izvedenih ključeva nisu u tablici' );
r04_check( isset( $table[ Source_Fields::id( 'katalog', 'basePrice' ) ] ) && 'basePrice' === $table[ Source_Fields::id( 'katalog', 'basePrice' ) ]['label'], 'MICROLINE: ostala polja u tablici pod izvornim nazivom' );
r04_check( isset( $table['sku'], $table['ean'], $table['brand'], $table['weight'] ), 'MICROLINE: postojeći ključevi (sku, ean, brand, weight) ostaju' );

// The derived keys give what they gave before R04: the large picture under image, the small one under image_small.
[ $sku, $category ] = Db::lists( "SELECT sku, category_id FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND JSON_LENGTH(JSON_EXTRACT(content, '$.image')) > 0 ORDER BY sku LIMIT 1", array( r04_id( 'microline' ) ) )[0] ?? array( '', '' );
$item = ConnectByCode\Hub\Catalog\Feed::items( r04_id( 'microline' ), array( 'categories' => array( (string) $category ), 'woo' => array(), 'fields' => array( 'sku' => 'sku', 'image' => 'images', 'weight' => 'weight', 'ean' => 'global_unique_id' ) ), array( $sku ) )[0] ?? array();
$doc  = new DOMDocument();
$doc->load( R04_FEEDS . '/microline-ItemListAndData.xml' );
$xp    = new DOMXPath( $doc );
$large = (string) $xp->evaluate( 'string(//item[key="' . $sku . '"]/pictureURLHighResolution)' );
$base  = (string) $doc->documentElement->getAttribute( 'baseURLForPictures' );
$urls  = array_column( (array) ( $item['images'] ?? array() ), 'url' );
// The adapter serves the feed's picture address over https, as before R04.
r04_check( '' !== $large && array( preg_replace( '#^http://#', 'https://', $base ) . rawurlencode( $large ) ) === $urls, 'MICROLINE: spremljeno mapiranje image → glavna fotografija daje isti URL', wp_json_encode( $urls ) );

r04_summary();
