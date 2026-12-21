<?php
/**
 * R08b selective processing in the sandbox: an own supplier with a large catalog (R08B_N rows, default
 * 50 000, in 500 categories) of which the shop chose two categories with 5 products. Measured per phase:
 * rows read, items sent to the shop, products linked and changed, SQL, memory, WooCommerce loads and saves,
 * photo requests. Then the choice and catalog change (a category added and removed, products moving in and
 * out, a price on a chosen and on 1000 other products, a new mapping). Also the "Slike" destination: not
 * offered for a new mapping, a saved one still works, picture lists are suggested as main photo + gallery.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Targets;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => false, 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );

const R08B_S   = 'c00000815';
const R08B_PIC = 'https://img-r08b.cbc-r10.invalid/';

global $wpdb;

$n      = max( 1000, (int) ( getenv( 'R08B_N' ) ?: 50000 ) );
$chosen = array( 101 => 'Izbor A', 202 => 'Izbor A', 303 => 'Izbor A', 404 => 'Izbor B', 505 => 'Izbor B', 606 => 'Izbor C', 707 => 'Izbor C' );

/** Catalog row $i: chosen rows have their own category and real photos; others point at missing ones. */
$row = static function ( int $i, array $over = array() ) use ( $chosen ): array {
	// Same column order in every row (the CSV header is the first row's keys).
	return array_merge(
		array(
			'sifra'    => sprintf( 'S08-%06d', $i ),
			'naziv'    => 'Artikl ' . $i,
			'grupa'    => $chosen[ $i ] ?? 'Grupa ' . ( $i % 500 ),
			'vpc'      => number_format( 10 + $i % 300, 2, '.', '' ),
			'kolicina' => (string) ( 1 + $i % 20 ),
			'opis'     => 'Opis artikla ' . $i,
			'slika'    => R08B_PIC . 'g' . $i . '.jpg',
			'galerija' => R08B_PIC . 'g' . $i . 'b.jpg, ' . R08B_PIC . 'g' . $i . '.jpg',
		),
		$over
	);
};

/** @param array<int, array<string, string>> $over */
$write = static function ( array $over = array() ) use ( $n, $row ): void {
	r10_csv( 's.csv', ( static function () use ( $n, $row, $over ) { for ( $i = 1; $i <= $n; $i++ ) { yield $over[ $i ] ?? $row( $i ); } } )() );
};

// Photos exist only for the chosen products (and the ones moved in later).
wp_mkdir_p( R10_DIR . '/photos/img-r08b.cbc-r10.invalid' );

foreach ( array_merge( array_keys( $chosen ), array( 900 ) ) as $i ) {
	foreach ( array( '', 'b' ) as $part ) {
		$image = imagecreatetruecolor( 120, 120 );
		imagefilledrectangle( $image, 0, 0, 119, 119, imagecolorallocate( $image, ( 31 * $i ) % 256, ( 17 * $i + ( '' === $part ? 0 : 99 ) ) % 256, 77 ) );
		imagejpeg( $image, R10_DIR . "/photos/img-r08b.cbc-r10.invalid/g{$i}{$part}.jpg", 80 );
		imagedestroy( $image );
	}
}

/** Photo and per-item requests since the log's line $from. */
$requests = static function ( int $from ): array {
	$lines = file_exists( R10_DIR . '/requests.log' ) ? array_slice( file( R10_DIR . '/requests.log' ), $from ) : array();

	return array(
		'photos' => count( array_filter( $lines, static fn ( $line ) => str_contains( $line, 'img-r08b' ) ) ),
		'feeds'  => count( array_filter( $lines, static fn ( $line ) => str_contains( $line, R10_HOST ) ) ),
	);
};
$log_at = static fn (): int => file_exists( R10_DIR . '/requests.log' ) ? count( file( R10_DIR . '/requests.log' ) ) : 0;

/** Items the shop's last import got from the hub (created, updated, unchanged, skipped…). */
$walked = static function (): int {
	$state = (array) get_option( 'cbc_import_' . R08B_S, array() );

	return array_sum( array_map( static fn ( $key ) => (int) ( $state[ $key ] ?? 0 ), array( 'created', 'updated', 'unchanged', 'skipped', 'failed', 'removed' ) ) );
};

$report = static function ( string $label, array $m, array $req, int $items ) use ( $n ): string {
	return sprintf( '%s: redaka %d, stavki prema trgovini %d, %s, fotografija %d', $label, $n, $items, r08_text( $m ), $req['photos'] );
};

$linked = static fn (): int => r08_linked( R08B_S );
$status = static function ( int $i ): string {
	$product = r08_product( R08B_S, sprintf( 'S08-%06d', $i ) );

	return null === $product ? '-' : $product->get_status();
};

// ------------------------------------------------- first connection: catalog read, 5 products imported

$write();
$from = $log_at();
$m    = r08_start();
$answer = r10_connect( R08B_S, 'R08b odabir', 's.csv', '', array( 'Izbor A', 'Izbor B' ), array( 'slika' => 'image', 'galerija' => 'gallery' ) );
r08_media();
$first = r08_stop( $m );
$req   = $requests( $from );
$rows  = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ?', array( r10_id( R08B_S ) ) );
$photo = r08_product( R08B_S, 'S08-000101' );
$gal   = null === $photo ? array() : $photo->get_gallery_image_ids();
r10_check( ! isset( $answer['error'] ) && $rows === $n && 5 === $linked() && $first['saves'] <= 15 && 10 === $req['photos'] && null !== $photo && $photo->get_image_id() > 0 && 1 === count( $gal ), 'odabir: cijeli katalog u lokalnom indeksu, u trgovinu samo 5 odabranih (fotografije samo za njih)', $report( 'prvo povezivanje', $first, $req, $walked() ) . ", indeks {$rows}, galerija " . count( $gal ) );

// The change feed over the large catalog reads the chosen categories (or the shop's own SKUs) by index,
// never the whole table: the plan of the hub's two change queries, and their time.
$chosen_ids = array();

foreach ( (array) ( r10_call( 'GET', '/v1/connections/' . R08B_S . '/catalog' )['categories'] ?? array() ) as $node ) {
	if ( is_array( $node ) && in_array( (string) ( $node[2] ?? '' ), array( 'Izbor A', 'Izbor B' ), true ) ) {
		$chosen_ids[] = "'" . esc_sql( (string) $node[0] ) . "'";
	}
}

$cid   = r10_id( R08B_S );
$plans = array(
	'odabir'   => 'EXPLAIN SELECT sku FROM ' . Db::table( 'catalog_products' ) . " WHERE connection_id = {$cid} AND active IN (0, 1) AND category_id IN (" . implode( ',', $chosen_ids ) . ") AND sku > '' AND (content_changed_at >= '2000-01-01' OR offer_changed_at >= '2000-01-01') ORDER BY sku LIMIT 101",
	'trgovina' => 'EXPLAIN SELECT p.sku FROM ' . Db::table( 'connection_held' ) . ' AS shop_held JOIN ' . Db::table( 'catalog_products' ) . " AS p ON p.connection_id = shop_held.connection_id AND p.sku = shop_held.sku WHERE shop_held.connection_id = {$cid} AND shop_held.sku > '' AND (p.content_changed_at >= '2000-01-01' OR p.offer_changed_at >= '2000-01-01') ORDER BY shop_held.sku LIMIT 101",
);
$read  = array();

foreach ( $plans as $name => $sql ) {
	$read[ $name ] = array_sum( array_map( static fn ( $p ) => (int) ( $p['rows'] ?? 0 ), (array) $wpdb->get_results( $sql, ARRAY_A ) ) );
}

$t     = microtime( true );
$feed  = r10_call( 'GET', '/v1/connections/' . R08B_S . '/changes?' . http_build_query( array( 'since' => 1, 'limit' => 100 ) ) );
$ms    = 1000 * ( microtime( true ) - $t );
$state = (array) get_option( 'cbc_import_' . R08B_S, array() );
r10_check( max( $read ) < 100 && 5 === count( (array) ( $feed['items'] ?? array() ) ), 'odabir: upiti promjena čitaju samo odabrane kategorije i SKU-ove trgovine (indeks)', sprintf( 'procjena redaka %s, promjene %.0f ms za %d stavki, uži način %s', wp_json_encode( $read ), $ms, count( (array) ( $feed['items'] ?? array() ) ), empty( $state['fit'] ) ? 'ne' : 'da' ) );

// ------------------------------------------------- the same catalog again

$from = $log_at();
$m    = r08_start();
r10_refresh( R08B_S );
r10_sync( R08B_S );
r08_media();
$same = r08_stop( $m );
$req  = $requests( $from );
r10_check( 0 === $same['saves'] && 0 === $same['loads'] && 0 === $req['photos'], 'odabir: isti katalog, bez učitavanja i spremanja u WooCommerceu', $report( 'bez promjene', $same, $req, $walked() ) );

// ------------------------------------------------- 1000 unchosen products change, then one chosen

$over = array();

for ( $i = 1000; $i < 2000; $i++ ) {
	$over[ $i ] = $row( $i, array( 'vpc' => '999.00', 'naziv' => 'Promijenjeno ' . $i ) );
}

$write( $over );
$m = r08_start();
r10_refresh( R08B_S );
r10_sync( R08B_S );
$other = r08_stop( $m );
r10_check( 0 === $other['saves'] && 0 === $other['loads'] && 0 === $walked(), 'odabir: 1000 promijenjenih neodabranih, nijedna stavka prema trgovini', $report( 'tuđe promjene', $other, $requests( $log_at() ), $walked() ) );

$over[202] = $row( 202, array( 'vpc' => '77.00' ) );
$write( $over );
$m = r08_start();
r10_refresh( R08B_S );
r10_sync( R08B_S );
$one = r08_stop( $m );
r10_check( 1 === $one['saves'] && $walked() <= 5, 'odabir: jedna promijenjena cijena odabranog, jedno spremanje', $report( 'jedna promjena', $one, $requests( $log_at() ), $walked() ) );

// ------------------------------------------------- choice: a category added, one removed

$catalog = r10_call( 'GET', '/v1/connections/' . R08B_S . '/catalog' );
$ids     = array();

foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
	if ( is_array( $node ) ) {
		$ids[ (string) $node[2] ] = (string) $node[0];
	}
}

$choose = static function ( array $names, array $fields = array() ) use ( $ids ): array {
	$answer = r10_call(
		'POST',
		'/v1/connections/' . R08B_S . '/settings',
		array(
			'categories' => array_values( array_intersect_key( $ids, array_flip( $names ) ) ),
			'fields'     => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity', 'slika' => 'image', 'galerija' => 'gallery' ) + $fields,
			'intake'     => Settings::intake(),
		)
	);

	if ( is_array( $answer['added'] ?? null ) && is_array( $answer['removed'] ?? null ) && ( array() !== $answer['added'] || array() !== $answer['removed'] ) ) {
		Import::note_delta( R08B_S, $answer['added'], $answer['removed'] );
	}

	return $answer;
};

$choose( array( 'Izbor A', 'Izbor B', 'Izbor C' ) );
$m = r08_start();
r10_sync( R08B_S );
r08_media();
$added = r08_stop( $m );
r10_check( 7 === $linked() && $added['saves'] <= 6 && 'publish' === $status( 707 ) && 'publish' === $status( 606 ), 'odabir: dodana kategorija uvozi samo svoja 2 proizvoda', $report( 'dodana kategorija', $added, $requests( $log_at() ), $walked() ) );

$choose( array( 'Izbor A', 'Izbor C' ) );
$m = r08_start();
r10_sync( R08B_S );
$removed = r08_stop( $m );
r10_check( '-' === $status( 404 ) && '-' === $status( 505 ) && 'publish' === $status( 101 ) && 5 === $linked() && 0 === $removed['saves'], 'odabir: uklonjena kategorija mijenja samo svoja 2 proizvoda (V1 zadano „isključeno”: trajno obriši)', $report( 'uklonjena kategorija', $removed, $requests( $log_at() ), $walked() ) );

// ------------------------------------------------- products moving between categories

$over[900] = $row( 900, array( 'grupa' => 'Izbor A' ) );
$over[303] = $row( 303, array( 'grupa' => 'Grupa 1' ) );
$write( $over );
$m = r08_start();
r10_refresh( R08B_S );
r10_sync( R08B_S );
$moved = r08_stop( $m );
r10_check( 'publish' === $status( 900 ) && '-' === $status( 303 ) && 5 === $linked() && $moved['saves'] <= 3, 'odabir: proizvod ušao u odabranu kategoriju je uvezen, izašli ide po pravilu', $report( 'premještanje', $moved, $requests( $log_at() ), $walked() ) . sprintf( ', 900 %s, 303 %s, povezanih %d', $status( 900 ), $status( 303 ), $linked() ) );

// ------------------------------------------------- a new mapping rewrites only the shop's products

$choose( array( 'Izbor A', 'Izbor C' ), array( 'opis' => 'description' ) );
Import::request_rewrite( R08B_S );
$m = r08_start();
r10_sync( R08B_S );
$remap = r08_stop( $m );
$desc  = r08_product( R08B_S, 'S08-000101' );
r10_check( null !== $desc && 'Opis artikla 101' === $desc->get_description() && $remap['saves'] <= $linked() && $remap['loads'] <= 3 * $linked(), 'odabir: novo mapiranje ponovno upisuje samo povezane proizvode', $report( 'novo mapiranje', $remap, $requests( $log_at() ), $walked() ) . ', povezanih ' . $linked() );

// ------------------------------------------------- "Slike": legacy, kept for saved mappings only

$menu   = array();
$legacy = false;

foreach ( Targets::menu() as $entry ) {
	$menu[] = $entry[0];

	if ( 'images' === $entry[0] ) {
		$legacy = ! empty( $entry[4]['legacy'] );
	}
}

$gallery = array_values( array_filter( Targets::menu(), static fn ( $e ) => 'gallery' === $e[0] ) )[0] ?? array();
r10_check( $legacy && in_array( 'image', $menu, true ) && ! empty( $gallery[4]['multi'] ) && ! empty( $gallery[4]['copy'] ) && Targets::accepts( 'images', array( 'images' ) ), '„Slike”: nije ponuđeno za novo mapiranje, spremljeno ostaje; galerija prima više polja', 'images legacy ' . var_export( $legacy, true ) );

// Quick Connect suggestions (an own supplier gets none): a picture list is main photo + gallery.
$known   = ( new ReflectionClassConstant( ConnectByCode\Hub\Catalog\Fields::class, 'ALL' ) )->getValue();
$targets = array_merge( ...array_map( static fn ( $entry ) => (array) $entry[1], array_values( $known ) ) );
r10_check( ! in_array( 'images', $targets, true ) && array( 'image', 'gallery' ) === $known['image'][1], '„Slike”: nijedan prijedlog mapiranja predložaka ne nudi kombinirano odredište', (string) wp_json_encode( $known['image'] ) );

r10_summary();
