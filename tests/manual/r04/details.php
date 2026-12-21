<?php
/**
 * R04d in the sandbox, after scenarios.php and mapping.php (their connections stay): MICROLINE's item
 * details (ItemData) as a real source, fetched only when the mapping takes them, one request per item,
 * stored once and reused; specs order and values; warranty in months; no ItemData in the price pass;
 * the V1 rewrite starting over for a newer mapping; a catalog read asked for during a refresh; the own
 * supplier's first mapping in background slices (resumable, same result); stale registry fields.
 * ItemData answers come from the attached test XML (tests/fixtures/microline-itemdata.xml), never from
 * the supplier; they are test values, not the connected supplier's data.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r04_feeds();

$fixtures = dirname( __DIR__, 2 ) . '/fixtures/';
copy( $fixtures . 'microline-itemdata.xml', R04_FEEDS . '/microline-ItemData.xml' );

/** ItemData requests of this test so far, by item key (the login check's probe is not an item). */
function r04d_items(): array {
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

function r04d_save( array $categories, array $fields ): array {
	return r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $categories, 'fields' => $fields ) );
}

$ml = r04_id( 'microline' );
Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" ); // Sandbox only: the wizard sample's answers of scenarios.php.
Db::run( "DELETE FROM {calls} WHERE method = 'ItemData'" );

// The smallest category with a few priced products: the shop's choice.
$counts = Db::lists( 'SELECT category_id, COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 GROUP BY category_id HAVING COUNT(*) BETWEEN 2 AND 6 ORDER BY COUNT(*), category_id LIMIT 1', array( $ml ) );
[ $category, $count ] = $counts[0] ?? array( '', 0 );
$wanted               = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id = ? ORDER BY sku', array( $ml, $category ) );
$base                 = array( 'sku' => 'sku', 'name' => 'name', 'price' => 'regular_price', 'stock' => 'stock_quantity' );
$detail               = Source_Fields::id( Source_Fields::PER_ITEM, 'availability' );

// ---------------------------------------------------------------- 1. Specs not mapped: no ItemData.

$before = count( r04d_items() );
r04d_save( array( (string) $category ), $base );
ConnectByCode\Hub\Queue::push( 'catalog_specs', array( 'connection' => $ml ) );
r04_jobs();
r04_check( count( r04d_items() ) === $before, 'detalji: bez mapiranog polja Detalja artikla nema zahtjeva ItemData', ( count( r04d_items() ) - $before ) . ' zahtjeva' );

// ---------------------------------------------------------------- 2. Specs mapped: one request per chosen product.

$before = count( r04d_items() );
r04d_save( array( (string) $category ), $base + array( 'specs' => 'specifications' ) );
r04_jobs();
$asked = array_slice( r04d_items(), $before );
sort( $asked );
r04_check( array_map( 'strval', $wanted ) === $asked && (int) $count === count( $asked ), 'detalji: specifikacije mapirane → jedan zahtjev po odabranom proizvodu (' . (int) $count . ')', wp_json_encode( $asked ) );

$specs = json_decode( (string) Db::value( 'SELECT specs FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $ml, (string) $wanted[0] ) ), true );
$names = array_column( (array) $specs, 1 );
r04_check(
	array( 'Kapacitet', 'Brzina vrtnje', 'MTBF', 'Izvedba', 'Dimenzije i masa', 'Potrošnja', 'Prosječno vrijeme pristupa' ) === $names && '101.6 x 25.4 x 146 mm, 0.43 kg' === ( $specs[4][2] ?? '' ) && 'Stand by: 0.012 W, Rad: 1.5 W' === ( $specs[5][2] ?? '' ),
	'detalji: tablica specifikacija iz description (redoslijed, parovi naziv/vrijednost, <br/> → „, ”)',
	wp_json_encode( $specs )
);

$registry = array_map( static fn ( array $row ): string => $row[0], Db::lists( 'SELECT path FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) ) );
r04_check( array() === array_diff( array( 'name', 'warranty', 'warranty/@uom', 'description/property/name', 'description/property/value', 'description/@type', 'availability', 'pictureURLHighResolution', 'mass/@uom', 'linkedItemsSlave' ), $registry ), 'detalji: registar ima izvorna polja odgovora (putanje i atributi)', wp_json_encode( $registry ) );
r04_check( 0 === (int) Db::value( "SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ? AND source = ? AND (path LIKE '%itemKey%' OR path = 'key' OR path = 'sku')", array( $ml, Source_Fields::PER_ITEM ) ), 'detalji: nijedno izmišljeno polje šifre (veza je itemKey zahtjeva)' );

$stored = (int) Db::value( "SELECT COUNT(*) FROM {supplier_items} WHERE supplier = 'microline' AND content IS NOT NULL AND specs IS NOT NULL" );
r04_check( (int) $count === $stored, 'detalji: jedan spremljeni odgovor po artiklu (specifikacije i sva polja)', (string) $stored );

$view = r04_call( 'GET', '/v1/connections/microline/catalog' );
$row  = array_values( array_filter( (array) ( $view['fields'] ?? array() ), static fn ( $row ): bool => $detail === ( $row['key'] ?? '' ) ) )[0] ?? array();
r04_check( 'detalji' === ( $row['source'] ?? '' ) && 'availability' === ( $row['label'] ?? '' ), 'detalji: polje odgovora u skupini Detalji artikla pod izvornim nazivom', wp_json_encode( $row ) );

// ---------------------------------------------------------------- 3. Another field of the answer: from the stored answers.

$before = count( r04d_items() );
r04d_save( array( (string) $category ), $base + array( 'specs' => 'specifications', $detail => 'short_description' ) );
r04_jobs();
$item = Feed::items( $ml, array( 'categories' => array( (string) $category ), 'woo' => array(), 'fields' => $base + array( $detail => 'short_description' ) ), array( (string) $wanted[0] ) )[0] ?? array();
r04_check( count( r04d_items() ) === $before, 'detalji: novo polje istog odgovora bez novih zahtjeva (spremljeni odgovori)', ( count( r04d_items() ) - $before ) . ' zahtjeva' );
r04_check( str_contains( (string) wp_json_encode( $item, JSON_UNESCAPED_UNICODE ), 'obično dolazi za 21 dana' ), 'detalji: vrijednost polja odgovora stiže u trgovinu', substr( (string) wp_json_encode( $item, JSON_UNESCAPED_UNICODE ), 0, 300 ) );

// An answer kept from before the fields were stored (table only) is due once a field of it is mapped.
Db::run( "UPDATE {supplier_items} SET content = NULL WHERE supplier = 'microline' AND sku = ?", array( (string) $wanted[0] ) );
$before = count( r04d_items() );
ConnectByCode\Hub\Queue::push( 'catalog_specs', array( 'connection' => $ml ) );
r04_jobs();
r04_check( array( (string) $wanted[0] ) === array_slice( r04d_items(), $before ), 'detalji: stari odgovor bez polja traži se ponovno samo za taj artikl', wp_json_encode( array_slice( r04d_items(), $before ) ) );

// ---------------------------------------------------------------- 4. Price pass: never ItemData.

$before = count( r04d_items() );
Db::run( "DELETE FROM {calls} WHERE method = 'PriceList'" );
Catalogs::queue_offers( $ml );
r04_jobs();
r04_check( count( r04d_items() ) === $before, 'detalji: prolaz cijena i zaliha ne zove ItemData' );

// ---------------------------------------------------------------- 5. Warranty in months; name from the catalog, then the price list.

$doc = new DOMDocument();
$doc->load( R04_FEEDS . '/microline-ItemListAndData.xml' );
$warranty = null;

foreach ( $doc->getElementsByTagName( 'warranty' ) as $node ) {
	$key = $node->parentNode->getElementsByTagName( 'key' )->item( 0 );

	if ( 'year' === $node->getAttribute( 'uom' ) && (int) $node->textContent > 0 && null !== $key ) {
		$warranty = array( trim( $key->textContent ), (int) $node->textContent );
		break;
	}
}

$content = null === $warranty ? array() : (array) json_decode( (string) Db::value( 'SELECT content FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $ml, $warranty[0] ) ), true );
r04_check( null !== $warranty && $warranty[1] * 12 === (int) ( $content['warranty'] ?? -1 ), 'warranty: godine iz kataloga (warranty/@uom) u mjesecima', wp_json_encode( array( $warranty, $content['warranty'] ?? null ) ) );

// ---------------------------------------------------------------- 6. V1 rewrite: a newer mapping during the rewrite starts it over.

$own   = 'c00000045';
$saves = 0;
$base4 = array( 'sifra' => 'sku', 'naziv' => 'name', 'cijena' => 'regular_price', 'kolicina' => 'stock_quantity' );
r04_remap( $own, $base4 ); // Rewrite due: short description off.
add_action(
	'woocommerce_update_product',
	static function () use ( &$saves, $own, $base4 ): void {
		if ( 1 === ++$saves ) {
			r04_remap( $own, $base4 + array( 'akcija' => 'description' ) ); // The admin saves a newer mapping while the rewrite works.
		}
	}
);
Import::start( $own );
r04_imports();
wp_cache_flush();
$texts = array();

foreach ( array( 'B-001', 'B-002', 'B-003', 'B-004' ) as $code ) {
	$product         = wc_get_product( wc_get_product_id_by_sku( $code ) );
	$texts[ $code ] = $product instanceof WC_Product ? $product->get_description( 'edit' ) : 'nema';
}

r04_check(
	array( 'B-001' => 'Akcija 1', 'B-002' => 'Akcija 2', 'B-003' => 'Akcija 3', 'B-004' => 'Akcija 4' ) === $texts && ! Import::needs_rewrite( $own ),
	'prepisivanje: novije mapiranje usred prepisivanja kreće ispočetka; svi proizvodi dobiju novije, oznaka očišćena tek za zadnje',
	wp_json_encode( array( $texts, $saves, Import::rewrite_revision( $own ) ) )
);

$revision = Import::rewrite_revision( $own );
Import::request_rewrite( $own );
r04_check( ! Import::clear_rewrite( $own, $revision ) && Import::needs_rewrite( $own ) && Import::clear_rewrite( $own, Import::rewrite_revision( $own ) ) && ! Import::needs_rewrite( $own ), 'prepisivanje: stariji posao ne briše oznaku novijeg mapiranja' );

// ---------------------------------------------------------------- 7. A catalog read asked for while a refresh works.

$c41 = r04_id( 'c00000041' );
Db::run( "UPDATE {catalogs} SET status = 'loading', again = 0 WHERE connection_id = ?", array( $c41 ) );
ConnectByCode\Hub\Queue::push( 'catalog_refresh', array( 'connection' => $c41 ) ); // The refresh under way.
Catalogs::queue( $c41 );
$again = (int) Db::value( 'SELECT again FROM {catalogs} WHERE connection_id = ?', array( $c41 ) );
$ran   = array_column( r04_jobs(), 'type' );
r04_check( 1 === $again && count( array_keys( $ran, 'catalog_refresh', true ) ) >= 2 && 0 === (int) Db::value( 'SELECT again FROM {catalogs} WHERE connection_id = ?', array( $c41 ) ), 'katalog: zahtjev tijekom osvježavanja čita katalog ponovno nakon njega (ne pola-pola)', wp_json_encode( array( $again, $ran ) ) );

// ---------------------------------------------------------------- 8. Own supplier's first mapping in slices.

$rows = array();

for ( $i = 1; $i <= 1200; $i++ ) {
	// Every tenth new SKU is another row's old one: the swap must keep both rows.
	$rows[ sprintf( 'T-%04d', $i ) ] = array(
		'nova' => 0 === $i % 10 ? sprintf( 'T-%04d', $i + 1 ) : sprintf( 'N-%04d', $i ),
		'naziv' => 'Artikl ' . $i,
		'vpc'   => (string) ( 10 + $i ),
	);
}

$seed = static function ( int $id ) use ( $rows ): void {
	Db::run( 'DELETE FROM {catalog_products} WHERE connection_id = ?', array( $id ) );

	foreach ( array_chunk( $rows, 200, true ) as $chunk ) {
		$values = array();
		$params = array();

		foreach ( $chunk as $sku => $content ) {
			$values[] = "(?, ?, '', ?, '', '', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())";
			array_push( $params, $id, $sku, wp_json_encode( $content ) );
		}

		Db::run( 'INSERT INTO {catalog_products} (connection_id, sku, name, content, content_hash, offer_hash, seen_at, content_changed_at, offer_changed_at) VALUES ' . implode( ', ', $values ), $params );
	}
};
$state = static fn ( int $id ): string => md5( (string) wp_json_encode( Db::lists( 'SELECT sku, name, price FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( $id ) ) ) );
$fields = array( 'nova' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price' );

$seed( 1000610 );
Custom_Catalog::apply_identity( 1000610, $fields );
$seed( 1000611 );
$next   = array( 'mark', '' );
$slices = 0;

while ( null !== $next && $slices < 5000 ) {
	$next = Custom_Catalog::apply_identity( 1000611, $fields, $next[0], $next[1], microtime( true ) - 1 ); // One row per slice.
	++$slices;
}

$skus = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = 1000611' );
r04_check( $state( 1000610 ) === $state( 1000611 ) && $slices > 1000, 'identitet: u dijelovima (' . $slices . ') isti rezultat kao u jednom komadu', $state( 1000610 ) . ' / ' . $state( 1000611 ) );
r04_check( 1200 === count( $skus ) && 1200 === count( array_unique( $skus ) ) && in_array( 'N-0001', $skus, true ) && 'Artikl 7' === Db::value( "SELECT name FROM {catalog_products} WHERE connection_id = 1000611 AND sku = 'N-0007'" ), 'identitet: svi retci, bez duplikata, nove šifre i nazivi', count( $skus ) . ' / ' . count( array_unique( $skus ) ) );

$again = $state( 1000611 );
Custom_Catalog::apply_identity( 1000611, $fields );
r04_check( $again === $state( 1000611 ), 'identitet: ponovljeni dio ne mijenja ništa (idempotentno)' );
Db::run( 'DELETE FROM {catalog_products} WHERE connection_id IN (1000610, 1000611)' );

// The first save of a new own supplier: the shop waits ("preparing") until the background slices end.
r04_csv(
	'd.csv',
	array_map(
		static fn ( int $i ): array => array( 'Sifra' => sprintf( 'D-%03d', $i ), 'Kod' => sprintf( 'DK-%03d', $i ), 'Naziv' => 'Prvo spremanje ' . $i, 'Grupa' => 'G', 'Kolicina' => '3', 'Vpc' => '9.90' ),
		range( 1, 5 )
	)
);
r04_call( 'POST', '/v1/connections', array( 'supplier' => 'c00000046', 'credentials' => array( 'label' => 'R04d prvo spremanje', 'mode' => 'link', 'url' => r04_url( 'd.csv' ) ) ) );
r04_jobs();
r04_call( 'POST', '/v1/connections/c00000046/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
r04_jobs();
$tree = (array) ( r04_call( 'GET', '/v1/connections/c00000046/catalog' )['categories'] ?? array() );
r04_call( 'POST', '/v1/connections/c00000046/settings', array( 'categories' => array_map( static fn ( $node ): string => (string) $node[0], $tree ), 'fields' => array( 'kod' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity' ), 'intake' => Settings::intake() ) );
$c46      = r04_id( 'c00000046' );
$waiting  = r04_call( 'GET', '/v1/connections/c00000046/products' );
$marked   = null !== Db::value( 'SELECT identity_at FROM {connections} WHERE id = ?', array( $c46 ) );
r04_jobs();
$codes = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( $c46 ) );
r04_check( $marked && str_contains( (string) ( $waiting['error'] ?? '' ), 'Pripremam šifre' ), 'identitet: prvo spremanje ne radi u zahtjevu; trgovina čeka (preparing)', wp_json_encode( $waiting ) );
r04_check( null === Db::value( 'SELECT identity_at FROM {connections} WHERE id = ?', array( $c46 ) ) && array( 'DK-001', 'DK-002', 'DK-003', 'DK-004', 'DK-005' ) === $codes, 'identitet: pozadinski posao primijenio mapiranu šifru i završio', wp_json_encode( $codes ) );

// ---------------------------------------------------------------- 9. Stale registry fields.

$ml_fields = (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['settings']['fields'] ?? array() );
$mapped    = Source_Fields::id( 'katalog', 'manufacturersPartNumber' );
r04d_save( array( (string) $category ), $ml_fields + array( $mapped => 'description' ) );
Db::run( "INSERT INTO {catalog_fields} (connection_id, field_key, source, path, seen_at) VALUES (?, 'fstaleunused1', 'katalog', 'Nestalo', UTC_TIMESTAMP() - INTERVAL 40 DAY), (?, 'fstalefresh01', 'katalog', 'Nedavno', UTC_TIMESTAMP() - INTERVAL 5 DAY)", array( $ml, $ml ) );
Db::run( 'UPDATE {catalog_fields} SET seen_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE connection_id = ? AND field_key = ?', array( $ml, $mapped ) );
Db::run( "UPDATE {catalog_fields} SET seen_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE connection_id = ? AND source = 'detalji'", array( $ml ) );
$gone = Field_Registry::prune( $ml, array( 'katalog', 'cjenik' ), array_keys( array_filter( $ml_fields + array( $mapped => 'description' ) ) ) );
$left = Db::column( "SELECT field_key FROM {catalog_fields} WHERE connection_id = ? AND field_key IN ('fstaleunused1', 'fstalefresh01', ?)", array( $ml, $mapped ) );
sort( $left );
$want = array( 'fstalefresh01', $mapped );
sort( $want );
r04_check( 1 === $gone && $want === $left && (int) Db::value( "SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ? AND source = 'detalji'", array( $ml ) ) > 0, 'zastarjela polja: nemapirano polje bez pojave 30 dana uklonjeno; nedavno, mapirano i polja Detalja ostaju', wp_json_encode( array( $gone, $left ) ) );

r04_summary();
