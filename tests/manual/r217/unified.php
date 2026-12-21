<?php
/**
 * 2.1.7 phase C, after r217/stock.php in the same isolated WordPress (korak-r217a.sh): one stock result
 * (catalog_products.stock_state) for every decision.
 * - without the new destinations the selection and the counts are the SQL of 2.1.6;
 * - quantity with status rules that keep: a new product with known positive pieces is created as the shop's
 *   settings say (status from the pieces), unknown pieces never, zero as the rules say (on order);
 * - category, brand and catalog counts = the rows the gate lets through = the products created;
 * - a newer price list is never overwritten by an older catalog (stale vs current);
 * - a price list that changes only a rule field (the adapter's columns as they were) changes the offer and
 *   reaches the shop through the regular changes;
 * - a rule change rewrites price and stock only;
 * - an offer rebuilt from a link row (a winner, a restock) keeps local sales; unknown offers never win;
 * - hide and publish again from the same result; unknown keeps the visibility.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;

require dirname( __DIR__ ) . '/r15/lib.php';
require __DIR__ . '/lib-stock.php';

const R217C_API = '/Microline.Screen.Report_Microline.Screen.Report.';
define( 'R217C_CHOICE', array( 'ad', 'ad.100', 'ad.657', '3dt', '3dt.1102', 'alat' ) );

r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'www.microline.hr' !== $host || ! str_starts_with( $path, R217C_API ) ) {
			return array( 'refused', '' );
		}

		$report = substr( $path, strlen( R217C_API ), -5 );

		if ( in_array( $report, array( 'ItemListAndData', 'PriceList' ), true ) ) {
			return array( 'api:' . $report, R10_FEEDS . '/microline-' . $report . '.xml' );
		}

		return array( 'api:' . $report . '(artikl)', '' );
	},
	static fn(): bool => false
);

$id = r10_id( 'microline' );

if ( $id <= 0 || null === Connections::find( 'microline' )['configured_at'] ) {
	echo "FAIL  r217/unified.php traži stanje nakon r217/stock.php\n";
	r10_summary();
	return;
}

function r217c_save( array $fields, array $categories, array $extra = array() ): array {
	return r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $categories, 'woo' => array(), 'fields' => $fields, 'intake' => array( 'create_new' => true, 'skip_no_stock' => true, 'import_on_request' => true ) ) + $extra );
}

function r217c_rule( string $result, string $field, string $op, $value ): array {
	return array(
		'result' => $result,
		'when'   => array( array( 'field' => $field, 'op' => $op, 'value' => $value ) ),
	);
}

/** @return array<string, ?int> SKU => stock_state. */
function r217c_states( int $id ): array {
	$out = array();

	foreach ( Db::lists( 'SELECT sku, stock_state FROM {catalog_products} WHERE connection_id = ?', array( $id ) ) as $row ) {
		$out[ (string) $row[0] ] = null === $row[1] ? null : (int) $row[1];
	}

	return $out;
}

function r217c_hashes(): array {
	global $wpdb;

	return $wpdb->get_results( $wpdb->prepare( 'SELECT sku, hash FROM ' . Schema::products() . ' WHERE supplier = %s ORDER BY sku', 'microline' ), ARRAY_N ); // phpcs:ignore WordPress.DB
}

/** The price list as the adapter gives it for one SKU, with the rule fields of $raw (Offer_Writer, the real path). */
function r217c_offer( int $id, string $sku, array $change = array(), array $raw = array() ): int {
	$row   = Db::row( 'SELECT price, retail_price, stock, availability, on_sale, on_request FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $sku ) );
	$offer = array(
		'price'        => null === $row['price'] ? null : (float) $row['price'],
		'retail_price' => null === $row['retail_price'] ? null : (float) $row['retail_price'],
		'stock'        => null === $row['stock'] ? null : (int) $row['stock'],
		'availability' => null === $row['availability'] ? null : (int) $row['availability'],
		'on_sale'      => (bool) $row['on_sale'],
		'on_request'   => (bool) $row['on_request'],
	);

	Catalogs::writing( $id, true );
	$writer = new Offer_Writer( $id );
	$writer->set( $sku, $change + $offer, $raw + r217_raw( ( $change + $offer )['stock'] ) );
	$changed = $writer->finish();
	Catalogs::writing( $id, false );

	return $changed;
}

function r217c_import( bool $offers = false ): void {
	if ( $offers ) {
		Import::request_offers_rewrite( 'microline' );
	}

	Import::start( 'microline' );
	r10_imports();
	wp_cache_flush();
}

$real = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
$base = array_merge( r15_restock_fields( (array) $real['fields'] ), array( 'image' => '', 'specs' => '' ) );
$gate = new ReflectionMethod( Feed::class, 'gate' );
$gate->setAccessible( true );

// --- 1. Without the new destinations: the SQL of 2.1.6, word for word. ---
$parent = 'content LIKE \'%cbc_variable%\'';
$sql    = static fn( bool $skip, bool $req ) => $gate->invoke( null, array( 'fields' => $base, 'intake' => array( 'create_new' => true, 'skip_no_stock' => $skip, 'import_on_request' => $req ) ) );
r10_check(
	array( 'available', 'on_request' ) === Stock_Rules::sql( null ) && null === Stock_Rules::from( array( 'fields' => $base ) )
	&& '(available = 1 OR on_request = 1 OR ' . $parent . ')' === $sql( true, true ) && '((available = 1 AND on_request = 0) OR ' . $parent . ')' === $sql( true, false )
	&& 'on_request = 0' === $sql( false, false ) && '1 = 1' === $sql( false, true ),
	'bez novih odredišta: odabir i brojači su SQL 2.1.6 (available, on_request)',
	wp_json_encode( array( $sql( true, true ), $sql( true, false ), $sql( false, false ) ) )
);

// --- 2. Quantity with status rules that keep: a new category. ---
$choice = array();

foreach ( Db::lists( 'SELECT category_id FROM {catalog_categories} WHERE connection_id = ? AND products BETWEEN 4 AND 60 ORDER BY products DESC', array( $id ) ) as [ $category ] ) {
	if ( in_array( (string) $category, R217C_CHOICE, true ) ) {
		continue;
	}

	$priced = Db::column( "SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id = ? AND price > 0 AND stock > 0 AND name <> '' ORDER BY sku", array( $id, (string) $category ) );

	if ( count( $priced ) >= 4 ) {
		$choice = array( (string) $category, array_map( 'strval', $priced ) );
		break;
	}
}

[ $category, $priced ] = $choice + array( '', array() );
$unknown               = (string) ( $priced[0] ?? '' );
$zero                  = (string) ( $priced[1] ?? '' );
$positive              = array_slice( $priced, 2 );
$categories            = array_merge( R217C_CHOICE, array( $category ) );
r217_put_stock( $id, $unknown, null );
r217_put_stock( $id, $zero, 0, array( 'available' => 0 ) );

$both          = $base;
$both['stock'] = 'stock_quantity';
$both['model'] = 'stock_status';
$keep          = array(
	'groups'  => array( r217c_rule( 'onbackorder', 'stock', '<=', '0' ) ),
	'default' => 'keep',
);
$answer        = r217c_save( $both, $categories, array( 'stock_rules' => $keep ) );
$saved         = (array) json_decode( (string) Connections::find( 'microline' )['settings'], true );
r10_jobs();
Import::remember_content_fingerprint( 'microline', $both, array() );
Import::request_rewrite( 'microline' );
r217c_import();
$links  = r15_links( 'microline' );
$states = r217c_states( $id );
$made   = array();

foreach ( $positive as $sku ) {
	$p            = isset( $links[ $sku ] ) ? wc_get_product( $links[ $sku ] ) : null;
	$made[ $sku ] = $p ? array( $p->get_stock_status(), $p->get_manage_stock(), $p->get_stock_quantity() ) : null;
}

$stocks = array_column( r15_catalog_rows( 'microline' ), 'stock', 'sku' );
$ok2    = '' !== $category && ! isset( $answer['error'] ) && array( r217_raw_key(), 'stock' ) === (array) ( $saved['stock_quantity'] ?? array() );

foreach ( $made as $sku => $state ) {
	$ok2 = $ok2 && 1 === $states[ $sku ] && null !== $state && 'instock' === $state[0] && $state[1] && (int) $stocks[ $sku ] === $state[2];
}

r10_check( $ok2, 'količina + pravilo „Bez promjene”: novi proizvod s poznatom pozitivnom količinom uvezen (status iz količine, vođena količina)', wp_json_encode( array( $answer['error'] ?? null, $category, array_slice( $made, 0, 2 ) ) ) );

$zp = isset( $links[ $zero ] ) ? wc_get_product( $links[ $zero ] ) : null;
r10_check(
	null === $states[ $unknown ] && ! isset( $links[ $unknown ] ) && 2 === $states[ $zero ] && $zp && 0 === $zp->get_stock_quantity() && 'notify' === $zp->get_backorders(),
	'nepoznata količina nije zaliha (preskoči bez zalihe: ne stvara se); nula po pravilu „Po narudžbi” uz uvoz artikala na upit',
	wp_json_encode( array( $states[ $unknown ] ?? 'x', isset( $links[ $unknown ] ), $states[ $zero ] ?? 'x', $zp ? $zp->get_backorders() : null ) )
);

// --- 3. Counts = the gate = the import. ---
$counts = Db::lists(
	'SELECT c.category_id, c.available, c.requested, SUM(p.stock_state <=> 1), SUM(p.stock_state <=> 2) FROM {catalog_categories} c
	JOIN {catalog_products} p ON p.connection_id = c.connection_id AND p.category_id = c.category_id AND p.active = 1
	WHERE c.connection_id = ? GROUP BY c.category_id, c.available, c.requested',
	array( $id )
);
$bad    = array_filter( $counts, static fn( $r ) => (int) $r[1] !== (int) $r[3] || (int) $r[2] !== (int) $r[4] );
$total  = Db::row( 'SELECT available, requested FROM {catalogs} WHERE connection_id = ?', array( $id ) );
$sum    = Db::row( 'SELECT SUM(stock_state <=> 1) AS a, SUM(stock_state <=> 2) AS r FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( $id ) );
$brands = Store::brands( $id, array( $category ) );
$per    = Db::row( 'SELECT SUM(stock_state <=> 1) AS a, SUM(stock_state <=> 2) AS r FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id = ?', array( $id, $category ) );
r10_check(
	array() === $bad && (int) $total['available'] === (int) $sum['a'] && (int) $total['requested'] === (int) $sum['r']
	&& array_sum( array_column( $brands, 2 ) ) === (int) $per['a'] && array_sum( array_column( $brands, 3 ) ) === (int) $per['r'],
	'brojači kategorija, marki i kataloga = rezultat pravila (preračun ih osvježava)',
	wp_json_encode( array( array_slice( $bad, 0, 2 ), $total, $sum ) )
);

$passing = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id = ? AND price > 0 AND (stock_state <=> 1 OR stock_state <=> 2) ORDER BY sku', array( $id, $category ) );
$created = array_values( array_filter( array_map( 'strval', Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id = ? ORDER BY sku', array( $id, $category ) ) ), static fn( $sku ) => isset( $links[ $sku ] ) ) );
r10_check( array_map( 'strval', $passing ) === $created && count( $created ) >= 3, 'novi proizvodi kategorije = ono što brojač i odabir broje (isti izračun)', count( $passing ) . ' / ' . count( $created ) );

// --- 4. A rule change: price and stock only. ---
$hashes  = r217c_hashes();
$content = get_option( 'cbc_rewrite_microline' );
$out     = $keep;
$out['groups'] = array( r217c_rule( 'outofstock', 'stock', '<=', '0' ) );
r217c_save( $both, $categories, array( 'stock_rules' => $out ) );
$waiting = null !== Connections::find( 'microline' )['stock_at'];
r10_jobs();
$offers = (bool) get_option( 'cbc_rewrite_offers_microline' );
r217c_import();
$zp = wc_get_product( $links[ $zero ] );
r10_check(
	$waiting && $offers && get_option( 'cbc_rewrite_microline' ) === $content && $hashes === r217c_hashes() && 0 === r217c_states( $id )[ $zero ] && 'no' === $zp->get_backorders(),
	'promjena pravila: preračun, zatim samo cijena i zaliha (sadržaj i hash isti); bez pravila narudžbe nema dopuštenja',
	wp_json_encode( array( $waiting, $offers, $zp->get_backorders() ) )
);

// --- 5. Winner and restock paths: an entry rebuilt from a link row keeps local sales; unknown never wins. ---
$sold = (string) array_key_first( array_filter( $links, static fn( $pid, $sku ) => in_array( $sku, $positive, true ) && (int) $stocks[ $sku ] > 2, ARRAY_FILTER_USE_BOTH ) );
wc_update_product_stock( $links[ $sold ], 1, 'decrease' );
wp_cache_flush();
$product = wc_get_product( $links[ $sold ] );
$writer  = new Product_Writer( 'microline' );
$stock   = new ReflectionMethod( Product_Writer::class, 'stock' );
$stock->setAccessible( true );
Feed::forget_keeps();
$stock->invoke(
	$writer,
	$product,
	array(
		'quantity'   => (int) $stocks[ $sold ],
		'in_stock'   => true,
		'on_request' => false,
	),
	'microline'
);
$product->save();
wp_cache_flush();
$after = wc_get_product( $links[ $sold ] );
r10_check(
	'pieces' === Feed::stock_kind( 'microline' ) && '' === Feed::stock_kind( 'asbis' ) && '' === Feed::stock_kind( 'msan' )
	&& $after->get_manage_stock() && (int) $stocks[ $sold ] - 1 === $after->get_stock_quantity(),
	'ponuda iz retka veze (pobjednik, povrat zalihe): količina ostaje vođena, lokalna prodaja ostaje',
	$sold . ': ' . wp_json_encode( array( $after->get_manage_stock(), $after->get_stock_quantity() ) )
);
r10_check(
	! Offers::in_stock( (object) array( 'in_stock' => null, 'supplier' => 'microline' ) ) && Offers::in_stock( (object) array( 'in_stock' => '1', 'supplier' => 'asbis' ) )
	&& ! Offers::in_stock( (object) array( 'in_stock' => '0', 'supplier' => 'asbis' ) ),
	'pobjednik: nepoznata ponuda dobavljača s pravilima nije potvrđena zaliha; poznata ponuda vrijedi kakva jest'
);

// --- 6. Stale vs current: an older catalog never overwrites a newer price list's rule values. ---
Queue::push( 'catalog_offers', array( 'connection' => $id ) );
r15_stale( 'microline' );
r10_jobs();
$listed = Db::lists( 'SELECT sku, offer_fields, stock_state FROM {catalog_products} WHERE connection_id = ? AND offer_fields IS NOT NULL ORDER BY sku', array( $id ) );
Db::run( 'UPDATE {catalogs} SET refreshed_at = NULL WHERE connection_id = ?', array( $id ) );
r15_stale( 'microline' );
Db::run( 'UPDATE {catalog_products} SET offer_at = ? WHERE connection_id = ?', array( (int) round( microtime( true ) * 1000000 ) + 3600000000, $id ) );
r10_call( 'POST', '/v1/connections/microline/catalog' );
r10_jobs();
$kept = Db::lists( 'SELECT sku, offer_fields, stock_state FROM {catalog_products} WHERE connection_id = ? AND offer_fields IS NOT NULL ORDER BY sku', array( $id ) );
r10_check( array() !== $listed && $listed === $kept, 'stariji katalog ne prepisuje vrijednosti pravila novijeg cjenika (zastarjelo ≠ aktualno)', count( $listed ) . ' / ' . count( $kept ) );
Db::run( 'UPDATE {catalog_products} SET offer_at = 0 WHERE connection_id = ?', array( $id ) );

// --- 7. A price list that changes only a rule field. ---
$field = (string) Db::value( "SELECT field_key FROM {catalog_fields} WHERE connection_id = ? AND source = 'cjenik' AND path LIKE '%bestSeller%' LIMIT 1", array( $id ) );
$flag  = array(
	'groups'  => array( r217c_rule( 'instock', $field, 'eq', 'DA' ) ),
	'default' => 'outofstock',
);
$status          = $base;
$status['stock'] = 'stock_status';
$answer          = r217c_save( $status, $categories, array( 'stock_rules' => $flag ) );
r10_jobs();
r217c_import( true );
$probe  = (string) ( $positive[1] ?? '' );
// A product without managed pieces: on one that manages them a status never replaces the quantity (2.1.6).
$plain = wc_get_product( $links[ $probe ] );
$plain->set_manage_stock( false );
$plain->save();
$first  = r217c_offer( $id, $probe, array(), array( $field => 'DA' ) );
$hash1  = (string) Db::value( 'SELECT offer_hash FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $probe ) );
r217c_import();
$was    = wc_get_product( $links[ $probe ] )->get_stock_status();
$second = r217c_offer( $id, $probe, array(), array( $field => 'NE' ) );
$hash2  = (string) Db::value( 'SELECT offer_hash FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $probe ) );
$before = r217c_hashes();
r217c_import();
$now    = wc_get_product( $links[ $probe ] )->get_stock_status();
global $wpdb;
$link   = $wpdb->get_var( $wpdb->prepare( 'SELECT in_stock FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', 'microline', $probe ) ); // phpcs:ignore WordPress.DB
r10_check(
	'' !== $field && ! isset( $answer['error'] ) && 1 === $first && 1 === $second && $hash1 !== $hash2 && 'instock' === $was && 'outofstock' === $now && '0' === (string) $link && $before === r217c_hashes(),
	'cjenik mijenja samo polje pravila (stupci adaptera isti): ponuda promijenjena, redovno osvježavanje upisuje status',
	wp_json_encode( array( $field, $answer['error'] ?? null, $first, $second, $was, $now, $link ) )
);

// --- 8. Hide and publish again from the same result; unknown keeps the visibility. ---
$settings                 = (array) get_option( 'cbc_settings', array() );
$hide                     = $settings;
$hide['out_of_stock']     = 'draft';
update_option( 'cbc_settings', $hide );
$qty          = $base;
$qty['stock'] = 'stock_quantity';
r217c_save( $qty, $categories );
r10_jobs();
r217c_import( true );
$probe = (string) ( $positive[0] ?? '' );
r217c_offer( $id, $probe, array( 'stock' => 0 ) );
r217c_import();
$hidden = get_post_status( $links[ $probe ] );
r217c_offer( $id, $probe, array( 'stock' => null ) );
r217c_import();
$unknown_kept = get_post_status( $links[ $probe ] );
r217c_offer( $id, $probe, array( 'stock' => 7 ) );
r217c_import();
wp_cache_flush();
$back = wc_get_product( $links[ $probe ] );
r10_check(
	'draft' === $hidden && 'draft' === $unknown_kept && 'publish' === $back->get_status() && 7 === $back->get_stock_quantity(),
	'bez komada: skriven (skica); nepoznato: ostaje kako je; komadi se vrate: ponovno objavljen',
	wp_json_encode( array( $hidden, $unknown_kept, $back->get_status(), $back->get_stock_quantity() ) )
);
update_option( 'cbc_settings', $settings );

r10_summary();
