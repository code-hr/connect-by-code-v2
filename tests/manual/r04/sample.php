<?php
/**
 * R04f in the sandbox, after details.php (the MICROLINE connection stays): fields of a per item source
 * before anything of it is mapped. One representative ItemData request when no whole answer is stored,
 * the answer stored for the import, no request while one is stored, three candidates per run at most for
 * items without data, one request when the supplier does not answer, and the catalog refresh doing the same. ItemData
 * answers come from the attached test XML, never from the supplier.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r04_feeds();

$fixtures = dirname( __DIR__, 2 ) . '/fixtures/';
$answer   = R04_FEEDS . '/microline-ItemData.xml';
copy( $fixtures . 'microline-itemdata.xml', $answer );

/** ItemData item keys asked for so far (the login check's probe is not an item). */
function r04f_items(): array {
	$keys = array();

	foreach ( is_file( R04_DIR . '/requests.log' ) ? (array) file( R04_DIR . '/requests.log' ) : array() as $line ) {
		$url = (string) ( json_decode( (string) $line, true )['url'] ?? '' );

		if ( str_contains( $url, 'Report.ItemData.ashx' ) ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

			if ( 'cbc-provjera-prijave' !== ( $query['itemKey'] ?? '' ) ) {
				$keys[] = (string) ( $query['itemKey'] ?? '' );
			}
		}
	}

	return $keys;
}

function r04f_details( int $ml ): array {
	return array_map( static fn ( array $row ): string => $row[0], Db::lists( 'SELECT path FROM {catalog_fields} WHERE connection_id = ? AND source = ? ORDER BY path', array( $ml, Source_Fields::PER_ITEM ) ) );
}

function r04f_scan( int $ml ): void {
	Queue::push( 'catalog_fields', array( 'connection' => $ml ) );
	r04_jobs();
}

$ml   = r04_id( 'microline' );
$base = array( 'sku' => 'sku', 'name' => 'name', 'price' => 'regular_price', 'stock' => 'stock_quantity' );

// The shop's mapping takes nothing of the item details; none is stored and the registry has none.
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array_map( 'strval', (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['settings']['categories'] ?? array() ) ), 'fields' => $base ) );
r04_jobs();
Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" );
Db::run( 'DELETE FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) );
Db::run( "DELETE FROM {calls} WHERE method = 'ItemData'" );

$before = count( r04f_items() );
r04f_scan( $ml );
$asked  = array_slice( r04f_items(), $before );
$paths  = r04f_details( $ml );
$first  = (string) Db::value( "SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND price IS NOT NULL ORDER BY available DESC, ean <> '' DESC, LENGTH(content) DESC LIMIT 1", array( $ml ) );
r04_check( 1 === count( $asked ) && $first === $asked[0], 'otkrivanje: bez spremljenog odgovora točno jedan zahtjev ItemData, za reprezentativan artikl (prvi uzorka čarobnjaka)', wp_json_encode( $asked ) . ' / ' . $first );
r04_check( count( $paths ) >= 10 && array() === array_diff( array( 'name', 'warranty', 'description/property/name', 'description/property/value', 'availability', 'pictureURLHighResolution' ), $paths ), 'otkrivanje: sva polja odgovora u Detaljima artikla prije ijednog mapiranja (' . count( $paths ) . ')', wp_json_encode( $paths ) );
r04_check( 1 === (int) Db::value( "SELECT COUNT(*) FROM {supplier_items} WHERE supplier = 'microline' AND sku = ? AND content IS NOT NULL AND specs IS NOT NULL", array( $first ) ), 'otkrivanje: odgovor spremljen gdje ga uvoz čita (specifikacije i polja)' );

$view = r04_call( 'GET', '/v1/connections/microline/catalog' );
$rows = array_filter( (array) ( $view['fields'] ?? array() ), static fn ( $row ): bool => Source_Fields::PER_ITEM === ( $row['source'] ?? '' ) );
r04_check( count( $rows ) >= 10, 'otkrivanje: tablica mapiranja ima skupinu Detalji artikla sa svim poljima', (string) count( $rows ) );

// A stored answer: no request, from the scan or from a catalog refresh.
$before = count( r04f_items() );
r04f_scan( $ml );
Db::run( "DELETE FROM {calls} WHERE method <> 'ItemData'" ); // Sandbox only: the confirmed catalog interval.
$ran = r04_refresh( 'microline' );
r04_check( count( r04f_items() ) === $before, 'otkrivanje: spremljen odgovor se ponovno koristi (bez zahtjeva u skeniranju ni osvježavanju kataloga)', ( count( r04f_items() ) - $before ) . ' zahtjeva: ' . wp_json_encode( array_slice( r04f_items(), $before ) ) . ' / ' . wp_json_encode( array_column( $ran, 'type' ) ) );

// Mapping a field of the answer later: the sampled item is not asked again by the details run.
$detail = Source_Fields::id( Source_Fields::PER_ITEM, 'availability' );
$chosen = (string) Db::value( 'SELECT category_id FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $ml, $first ) );
$before = count( r04f_items() );
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array( $chosen ), 'fields' => $base + array( $detail => 'short_description' ) ) );
r04_jobs();
r04_check( ! in_array( $first, array_slice( r04f_items(), $before ), true ), 'otkrivanje: uzorak se pri uvozu ne preuzima ponovno', wp_json_encode( array_slice( r04f_items(), $before ) ) );
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array( $chosen ), 'fields' => $base ) );
r04_jobs();

// No whole answer stored, items have no data: three candidates per run at most, nothing invented, the next run other items.
Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" );
Db::run( 'DELETE FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) );
rename( $answer, $answer . '.off' );
$before = count( r04f_items() );
r04f_scan( $ml );
$one    = array_slice( r04f_items(), $before );
r04f_scan( $ml );
$two    = array_slice( r04f_items(), $before );
r04_check( 3 === count( $one ) && 6 === count( $two ) && 6 === count( array_unique( $two ) ) && array() === r04f_details( $ml ), 'otkrivanje: artikli bez podataka → najviše tri zahtjeva po prolazu, sljedeći prolaz drugi artikli, bez izmišljenih polja', wp_json_encode( $two ) );

// The supplier does not answer: the job ends without an error and the registry stays.
r04_status( 'microline-ItemData.xml', 503 );
$before = count( r04f_items() );
r04f_scan( $ml );
$failed = (int) Db::value( "SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ? AND source <> ''", array( $ml ) );
r04_check( count( r04f_items() ) - $before <= 1 && $failed > 0, 'otkrivanje: dobavljač ne odgovara → najviše jedan zahtjev, ostala polja ostaju', ( count( r04f_items() ) - $before ) . ' zahtjeva' );
r04_status( 'microline-ItemData.xml', 0 );
rename( $answer . '.off', $answer );

// The catalog refresh learns them too (a connection's first catalog).
Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" );
Db::run( 'DELETE FROM {calls}' ); // Sandbox only: the catalog interval.
$before = count( r04f_items() );
r04_refresh( 'microline' );
r04_check( 'ready' === Db::value( 'SELECT status FROM {catalogs} WHERE connection_id = ?', array( $ml ) ), 'katalog: osvježavanje odmah nakon osvježavanja istih datoteka nije prazno (Lookup::drop briše i predmemoriju opcija)', (string) Db::value( 'SELECT message FROM {catalogs} WHERE connection_id = ?', array( $ml ) ) );
r04_check( 1 === count( array_slice( r04f_items(), $before ) ) && count( r04f_details( $ml ) ) >= 10, 'otkrivanje: osvježavanje kataloga uči polja Detalja artikla jednim zahtjevom', wp_json_encode( array_slice( r04f_items(), $before ) ) );

r04_summary();
