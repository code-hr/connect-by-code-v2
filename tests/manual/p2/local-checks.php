<?php
/**
 * P2 local checks on the test tables (wp_cbctest_): what the comparison with the hub cannot show.
 *
 *   wp eval-file local-checks.php
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Hub\Catalog\Spec_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Tables;
use ConnectByCode\Logs\Log;

require __DIR__ . '/scenario.php';
require __DIR__ . '/local-env.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn ( $v ) => $v ? 'da' : 'ne';

$categories = array(
	array( 'id' => '11', 'parent' => '', 'name' => 'Prijenosnici' ),
	array( 'id' => '21', 'parent' => '', 'name' => 'Miševi' ),
);
$write = static function ( int $id, iterable $products ) use ( $categories ): int {
	Catalogs::writing( $id, true );
	$seen   = gmdate( 'Y-m-d H:i:s' );
	$writer = new Product_Writer( $id, $seen );

	foreach ( $products as $product ) {
		$writer->add( $product );
	}

	$count = $writer->finish();
	Store::finish( $id, $seen, $categories );
	Catalogs::writing( $id, false );

	return $count;
};
$fields = array( 'name' => 'name', 'price' => 'regular_price', 'stock' => 'stock', 'description' => 'description', 'specs' => 'specifications' );

cbc_p2_license( 'business' );
update_option( 'cbc_log_after', 7000, false );
cbc_p2_tables( true );

try {
	global $wpdb;

	// 1. The same catalog again: nothing to read.
	$id       = cbc_p2_connect( 'asbis' );
	$products = array_map(
		static function ( array $p ): array {
			$p['category'] = in_array( $p['category'], array( '11', '21' ), true ) ? $p['category'] : '11';
			return $p;
		},
		cbc_p2_products( 1 )
	);

	$write( $id, $products );
	Hub_Client::request( 'POST', '/v1/connections/asbis/settings', array( 'categories' => array( '11', '21' ), 'fields' => $fields ) );
	sleep( 2 );
	$as_of = (int) Hub_Client::request( 'GET', '/v1/connections/asbis/products?limit=1' )['as_of'];
	sleep( 1 );
	$write( $id, $products );
	$same = Hub_Client::request( 'GET', '/v1/connections/asbis/changes?since=' . $as_of );
	$check( 'isti katalog ponovno: nijedna promjena za trgovinu', '0|0', ( $same['total'] ?? 'x' ) . '|' . count( $same['items'] ?? array( 1 ) ) );

	$offers = new Offer_Writer( $id );
	foreach ( $products as $p ) {
		$offers->set( $p['sku'], $p );
	}
	$unchanged = $offers->finish();
	$offers    = new Offer_Writer( $id );
	$offers->set( $products[1]['sku'], array( 'price' => 99.0 ) + $products[1] );
	$offers->set( $products[2]['sku'], $products[2] );
	$check( 'cjenik bez promjene ne piše ništa; promijenjena cijena jedan redak', '0|1', $unchanged . '|' . $offers->finish() );

	$specs = new Spec_Writer( $id );
	$specs->set( $products[0]['sku'], array( array( '', 'Boja', 'Crna', true ) ) );
	$specs->set( $products[3]['sku'], array( array( '', 'Boja', 'Bijela', true ) ) );
	$first = $specs->finish();
	$specs = new Spec_Writer( $id );
	$specs->set( $products[3]['sku'], array( array( '', 'Boja', 'Bijela', true ) ) );
	$second = $specs->finish();
	$check( 'specifikacije: opisani brojani, neopisani očišćeni bez popisa u memoriji', '2|1|1', $first . '|' . $second . '|' . (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND specs IS NOT NULL', array( $id ) ) );

	// 2. One writer per catalog; a writer that died frees it with its session.
	[ $host, $port, $socket ] = array_pad( (array) $wpdb->parse_db_host( DB_HOST ), 3, null );
	$other = mysqli_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : 3306, $socket ?: null );
	$lock  = 'cbc_hub_' . md5( DB_NAME . Db::table( 'catalogs' ) ) . '_' . $id;

	mysqli_query( $other, "SELECT GET_LOCK('" . mysqli_real_escape_string( $other, $lock ) . "', 0)" );
	mysqli_query( $other, 'UPDATE ' . Db::table( 'catalogs' ) . " SET writing_at = UTC_TIMESTAMP() - INTERVAL 30 SECOND WHERE connection_id = {$id}" );

	try {
		Catalogs::writing( $id, true );
		$busy = 'ne';
		Catalogs::writing( $id, false );
	} catch ( Retry_Later $later ) {
		$busy = 'da/' . $later->seconds;
	}

	$check( 'drugi pisac istog kataloga čeka (Retry_Later 60 s)', 'da/60', $busy );
	$check( 'dok prekinuti upis stoji, as_of ostaje na njegovom početku', 'da', $yn( abs( Catalogs::as_of( $id ) - ( time() - 30 ) ) <= 2 ) );
	mysqli_close( $other );

	// The server ends the closed session (and frees its lock) on its own thread, a moment after the client's
	// quit; the takeover is checked once the server has really ended it.
	for ( $wait = 0; $wait < 50 && 1 !== (int) Db::value( 'SELECT IS_FREE_LOCK(?)', array( $lock ) ); $wait++ ) {
		usleep( 100000 );
	}

	try {
		Catalogs::writing( $id, true );
		Catalogs::writing( $id, false );
		$took = 'da';
	} catch ( Retry_Later $later ) {
		$took = 'ne';
	}

	$check( 'nakon nestanka procesa novi pisac preuzima katalog, as_of opet sada', 'da|da', $took . '|' . $yn( abs( Catalogs::as_of( $id ) - time() ) <= 2 ) );

	// 3. Events reach the V1 log through Log::pull, after the last id of the old hub.
	$wpdb->query( "CREATE TABLE {$wpdb->prefix}cbc_logs LIKE " . substr( $wpdb->prefix, 0, -strlen( CBC_P2_PREFIX ) ) . 'cbc_logs' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table.
	Events::add( $id, 'catalog.ok', '', '', array( 'products' => 20, 'categories' => 2 ) );
	Events::add( $id, 'offers.error', 'Cjenik nije stigao.', 'offline' );
	$ids = Db::column( 'SELECT id FROM {events} ORDER BY id' );
	$check( 'id događaja nastavlja od zadnjeg pročitanog id-a starog Huba (cbc_log_after 7000)', '7001,7002', implode( ',', $ids ) );
	Log::pull();
	Log::pull();
	$rows = $wpdb->get_results( "SELECT supplier, event, hub_id FROM {$wpdb->prefix}cbc_logs ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table.
	$check( 'Log::pull upisuje događaje u V1 log jednom', 'asbis/catalog.ok/7001,asbis/offers.error/7002|7002', implode( ',', array_map( static fn ( $r ) => implode( '/', $r ), $rows ) ) . '|' . get_option( 'cbc_log_after' ) );

	// 4. Memory: 20 000 products, a price list and specifications, then every page of the import.
	$big = cbc_p2_connect( 'microline' );
	Db::run( 'UPDATE {connections} SET settings = ?, configured_at = UTC_TIMESTAMP() WHERE id = ?', array( wp_json_encode( array( 'categories' => array( '11', '21' ), 'woo' => (object) array(), 'fields' => $fields ) ), $big ) );
	$base = memory_get_usage();
	memory_reset_peak_usage();
	$many = static function () {
		for ( $i = 0; $i < 20000; $i++ ) {
			yield array(
				'sku'          => sprintf( 'M-%05d', $i ),
				'name'         => 'Proizvod ' . $i,
				'brand'        => 'B' . ( $i % 40 ),
				'category'     => 0 === $i % 2 ? '11' : '21',
				'ean'          => '',
				'price'        => 10 + $i / 100,
				'retail_price' => null,
				'stock'        => $i % 9,
				'availability' => null,
				'on_sale'      => false,
				'on_request'   => false,
				'content'      => array( 'description' => str_repeat( 'Opis proizvoda ' . $i . '. ', 60 ), 'image' => array( 'https://img.example.com/' . $i . '.jpg' ) ),
			);
		}
	};
	$written = $write( $big, $many() );
	$offers  = new Offer_Writer( $big );
	foreach ( $many() as $p ) {
		$offers->set( $p['sku'], array( 'stock' => $p['stock'] + 1 ) + $p );
	}
	$priced = $offers->finish();
	$specs  = new Spec_Writer( $big );
	foreach ( $many() as $p ) {
		$specs->set( $p['sku'], array( array( 'Osnovno', 'Šifra', $p['sku'], false ) ) );
	}
	$specs->finish();
	$after = '';
	$read  = 0;
	do {
		$page = Hub_Client::request( 'GET', '/v1/connections/microline/products?limit=500&after=' . rawurlencode( $after ) );

		if ( is_wp_error( $page ) ) {
			echo 'INFO  stranica: ' . $page->get_error_code() . ' ' . $page->get_error_message() . "\n";
			break;
		}

		$read  += count( $page['items'] );
		$after  = (string) ( $page['next'] ?? '' );
	} while ( '' !== $after );
	$peak = (int) round( ( memory_get_peak_usage() - $base ) / 1048576 );
	$check( '20 000 proizvoda: upis, cjenik, specifikacije i čitanje svih stranica (≈24 MB sadržaja)', '20000|20000|20000|da', $written . '|' . $priced . '|' . $read . '|' . $yn( $peak < 48 ) );
	echo "INFO  vršna dodatna memorija: {$peak} MB (granica provjere 48 MB, PHP 256 MB)\n";

	// 5. Removing a supplier takes all its rows.
	Connections::remove( $id );
	$left = 0;
	foreach ( array( 'catalogs', 'catalog_categories', 'catalog_products', 'connection_held', 'events' ) as $table ) {
		$left += (int) Db::value( 'SELECT COUNT(*) FROM {' . $table . '} WHERE connection_id = ?', array( $id ) );
	}
	$check( 'brisanje dobavljača briše sve njegove retke, drugi ostaje', '0|20000', $left . '|' . (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ?', array( $big ) ) );
} finally {
	cbc_p2_tables( false );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
