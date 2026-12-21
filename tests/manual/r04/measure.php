<?php
/**
 * R04 measurement in the sandbox: an own supplier with 20 000 nested JSON products. The mapping table
 * (GET …/catalog) and its save (POST …/settings) read only the hub's tables: no supplier request, no file
 * read, the same time as for a small catalog.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';

const R04_M = 'c00000044';
const R04_N = 20000;

wp_mkdir_p( R04_FEEDS );

$handle = fopen( R04_FEEDS . '/m.json', 'wb' );
fwrite( $handle, '{"products":[' );

for ( $i = 1; $i <= R04_N; $i++ ) {
	$row = array(
		'sifra'     => sprintf( 'M-%06d', $i ),
		'naziv'     => 'Proizvod ' . $i,
		'grupa'     => 'Grupa ' . ( $i % 50 ),
		'vpc'       => number_format( 10 + $i % 300, 2, ',', '' ),
		'kolicina'  => (string) ( $i % 40 ),
		'opis'      => str_repeat( 'Opis proizvoda ' . $i . '. ', 8 ),
		'slike'     => array( 'glavna' => 'https://img.cbc-r04.invalid/m' . $i . '.jpg', 'galerija' => array( 'https://img.cbc-r04.invalid/m' . $i . '-2.jpg' ) ),
		'spec'      => array( array( 'naziv' => 'Boja', 'vrijednost' => 'Crna' ), array( 'naziv' => 'Masa', 'vrijednost' => ( $i % 9 ) . ' kg' ) ),
		'dimenzije' => array( 'tezina' => ( $i % 9 ) . ',5', 'duzina' => '10' ),
	) + ( 0 === $i % 1000 ? array( 'rijetko' => array( 'polje' => 'samo svaki tisući' ) ) : array() );

	fwrite( $handle, ( 1 === $i ? '' : ',' ) . wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}

fwrite( $handle, ']}' );
fclose( $handle );

r04_call( 'POST', '/v1/connections', array( 'supplier' => R04_M, 'credentials' => array( 'label' => 'R04 mjerenje', 'mode' => 'link', 'url' => r04_url( 'm.json' ) ) ) );
r04_jobs();
r04_call( 'POST', '/v1/connections/' . R04_M . '/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
$started = microtime( true );
r04_jobs();
$refresh = microtime( true ) - $started;

$id     = r04_id( R04_M );
$fields = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ?', array( $id ) );
r04_check( R04_N === r04_active( R04_M ), 'mjerenje: katalog od ' . R04_N . ' proizvoda', (string) r04_active( R04_M ) );
r04_check( null !== Db::value( 'SELECT 1 FROM {catalog_fields} WHERE connection_id = ? AND path = ?', array( $id, 'rijetko/polje' ) ), 'mjerenje: rijetko polje (svaki tisući proizvod) u registru' );

$requests = r04_requests_count();
$memory   = memory_get_usage();
$times    = array();

for ( $round = 0; $round < 3; $round++ ) {
	$started = microtime( true );
	$catalog = r04_call( 'GET', '/v1/connections/' . R04_M . '/catalog' );
	$times[] = microtime( true ) - $started;
}

$open = min( $times );
r04_check( count( (array) ( $catalog['fields'] ?? array() ) ) >= $fields - 1 && $open < 1.0, 'mjerenje: otvaranje mapiranja', round( $open * 1000 ) . ' ms, ' . count( (array) ( $catalog['fields'] ?? array() ) ) . ' polja' );

$categories = array_map( static fn ( $node ): string => (string) $node[0], (array) ( $catalog['categories'] ?? array() ) );
$started    = microtime( true );
$saved      = r04_call(
	'POST',
	'/v1/connections/' . R04_M . '/settings',
	array(
		'categories' => $categories,
		'fields'     => array(
			'sifra'                                          => 'sku',
			'naziv'                                          => 'name',
			'vpc'                                            => 'regular_price',
			'kolicina'                                       => 'stock_quantity',
			Source_Fields::id( 'katalog', 'slike/glavna' )   => 'images',
			Source_Fields::id( 'katalog', 'slike/galerija' ) => 'gallery',
			Source_Fields::id( 'katalog', 'dimenzije/tezina' ) => 'weight',
		),
		'intake'     => Settings::intake(),
	)
);
$save       = microtime( true ) - $started;

r04_check( empty( $saved['error'] ) && $save < 2.0, 'mjerenje: spremanje mapiranja', round( $save * 1000 ) . ' ms' . ( isset( $saved['error'] ) ? ', ' . $saved['error'] : '' ) );
r04_check( r04_requests_count() === $requests, 'mjerenje: otvaranje i spremanje bez zahtjeva dobavljaču', ( r04_requests_count() - $requests ) . ' zahtjeva' );
r04_check( memory_get_usage() - $memory < 16 * MB_IN_BYTES, 'mjerenje: memorija otvaranja i spremanja', round( ( memory_get_usage() - $memory ) / MB_IN_BYTES, 1 ) . ' MB' );
echo 'INFO  osvježavanje kataloga ' . R04_N . ' proizvoda: ' . round( $refresh, 1 ) . ' s, polja u registru ' . $fields . ', vrh memorije ' . round( memory_get_peak_usage() / MB_IN_BYTES ) . " MB\n";

function r04_requests_count(): int {
	return is_file( R04_DIR . '/requests.log' ) ? count( (array) file( R04_DIR . '/requests.log' ) ) : 0;
}

r04_summary();
