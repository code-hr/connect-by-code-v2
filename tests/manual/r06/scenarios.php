<?php
/**
 * R06 scenarios on the suppliers of setup.php: a legitimate removal, a drop from 30 000 to 12 (held,
 * repeated, refused to a non-admin, confirmed by the admin, then normal again), damaged XML, JSON and CSV,
 * an HTML page with HTTP 200, a failing price file of a two-file supplier, a newer price list during a
 * failed refresh, a pause between slices and an abandoned refresh. Every failure keeps the other suppliers.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Db;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';

$all = array( R06_A, R06_B, R06_C, R06_D );

/** Hub rows and shop products of every supplier, to show that a failure changed nothing. */
$state = static function () use ( $all ): array {
	$out = array();

	foreach ( $all as $supplier ) {
		$out[ $supplier ] = array( r06_rows( $supplier ), r06_shop( $supplier ) );
	}

	return $out;
};

$events = static fn ( array $log, string $event ): array => array_values( array_filter( $log, static fn ( array $row ): bool => $event === $row['event'] ) );

$price = static function ( string $supplier, string $sku ): string {
	global $wpdb;

	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", $supplier, $sku ) );

	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price'", $id ) );
};

$stock = static function ( string $supplier, string $sku ): int {
	global $wpdb;

	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", $supplier, $sku ) );

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $id ) );
};

$rows = static function ( string $prefix, iterable $numbers, float $add = 0.0 ): Generator {
	foreach ( $numbers as $i ) {
		yield r06_row( $prefix, $i, $add );
	}
};

/**
 * The admin-post handler of the notice's button as $user sends it: what it answered (redirect or die).
 */
$accept = static function ( int $user, string $supplier ): string {
	wp_set_current_user( $user );
	$_POST    = array(
		'action'       => 'cbc_catalog_accept',
		'cbc_supplier' => $supplier,
		'cbc_nonce'    => wp_create_nonce( Admin::NONCE ),
	);
	$_REQUEST = $_POST;

	$stop = static function ( $location ) {
		throw new RuntimeException( 'redirect ' . $location );
	};
	$die  = static fn () => static function ( $message, $title, $args ) {
		throw new RuntimeException( 'die ' . (int) ( $args['response'] ?? 0 ) );
	};

	add_filter( 'wp_redirect', $stop, 1 );
	add_filter( 'wp_die_handler', $die );

	try {
		do_action( 'admin_post_cbc_catalog_accept' );
		$answer = 'nothing';
	} catch ( RuntimeException $answer ) {
		$answer = $answer->getMessage();
	} finally {
		remove_filter( 'wp_redirect', $stop, 1 );
		remove_filter( 'wp_die_handler', $die );
		wp_set_current_user( 0 );
		$_POST    = array();
		$_REQUEST = array();
	}

	return $answer;
};

// The handler as admin-post.php has it (WP-CLI is no admin request, so Admin::register() did not run).
add_action( 'admin_post_cbc_catalog_accept', array( new Admin(), 'accept_catalog' ) );

$admin   = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$manager = wp_insert_user(
	array(
		'user_login' => 'r06-voditelj',
		'user_pass'  => wp_generate_password(),
		'role'       => 'shop_manager',
	)
);
( new WP_User( $manager ) )->add_cap( Settings::CAPABILITY );

/** The shop's price of a product at the supplier's cost $cost, by the margin and tax of B-00001 (cost 11). */
$ratio = (float) $price( R06_B, 'B-00001' ) / 11;
$near  = static fn ( string $shop, float $cost ): bool => abs( (float) $shop - $cost * $ratio ) < 0.02;

// 1. Legitimate removal: three products are gone, prices changed. Applied at once, by the V1 rule.
r06_csv( 'a.csv', $rows( 'A', array_diff( range( 1, 30000 ), array( 3, 4, 5 ) ), 1.0 ) );
$from = r06_log_last();
r06_refresh( R06_A );
r06_sync( R06_A );
$shop = r06_shop( R06_A );
r06_check( 29997 === r06_active( R06_A ) && null === Store::held( R06_A ), 'A: legitimno uklanjanje 3 od 30 000 primijenjeno u katalogu', (string) r06_active( R06_A ) );
r06_check( 17 === $shop['publish'] && 3 === $shop['draft'] && $near( $price( R06_A, 'A-00001' ), 12.0 ), 'A: trgovina uklanja nestale po V1 pravilu (skica), cijene osvježene', r06_shop_text( $shop ) . ', A-00001 ' . $price( R06_A, 'A-00001' ) );
r06_check( array() !== $events( r06_log( R06_A, $from ), 'catalog.ok' ) && null === Alerts::of( R06_A ), 'A: zapis catalog.ok, bez upozorenja' );

// 2. Drop from 29 997 to 12: held. Seen products are written (newer prices), nothing goes away.
$drop = array_merge( array( 1, 2 ), range( 6, 15 ) );
r06_csv( 'a.csv', $rows( 'A', $drop, 2.0 ) );
$from   = r06_log_last();
$others = $state();
r06_refresh( R06_A );
$held = Store::held( R06_A );
r06_check( null !== $held && 12 === $held['kept'] && 29985 === $held['gone'] && 29997 === $held['last'], 'A: pad s 29 997 na 12 je zadržan', wp_json_encode( $held ) );
r06_check( 29997 === r06_active( R06_A ) && 'ready' === r06_catalog( R06_A )['status'], 'A: zadnja valjana generacija ostaje aktivna', r06_active( R06_A ) . ' ' . r06_catalog( R06_A )['status'] );
$error = $events( r06_log( R06_A, $from ), 'catalog.error' );
$alert = Alerts::of( R06_A );
r06_check( 1 === count( $error ) && str_contains( $error[0]['message'], 'nije primijenjen' ) && null !== $alert && 'catalog' === $alert['part'], 'A: jasna evidencija u V1 logu i upozorenju', $error[0]['message'] ?? '' );
r06_sync( R06_A );
$shop = r06_shop( R06_A );
r06_check( 17 === $shop['publish'] && 3 === $shop['draft'] && $near( $price( R06_A, 'A-00001' ), 13.0 ), 'A: trgovina ništa ne uklanja, a viđeni proizvodi dobivaju nove cijene', r06_shop_text( $shop ) . ', A-00001 ' . $price( R06_A, 'A-00001' ) );
unset( $others[ R06_A ] );
$now = $state();
unset( $now[ R06_A ] );
r06_check( $others === $now, 'Ostali dobavljači nepromijenjeni' );

// 3. The same suspicious catalog again: still held, never accepted because it came twice.
$from = r06_log_last();
r06_refresh( R06_A );
r06_check( null !== Store::held( R06_A ) && 29997 === r06_active( R06_A ) && 1 === count( $events( r06_log( R06_A, $from ), 'catalog.error' ) ), 'A: isti sumnjivi katalog ponovno ostaje zadržan' );

// 4. The button: refused to a manager without manage_options, applied for the admin.
$answer = $accept( (int) $manager, R06_A );
r06_check( 'die 403' === $answer && null !== Store::held( R06_A ) && 29997 === r06_active( R06_A ), 'Potvrda: voditelj bez manage_options dobiva 403, ništa se ne mijenja', $answer );

$from   = r06_log_last();
$answer = $accept( $admin, R06_A );
r06_check( str_starts_with( $answer, 'redirect ' ) && str_contains( $answer, 'cbc_catalog=accepted' ) && null === Store::held( R06_A ) && 12 === r06_active( R06_A ), 'Potvrda: administrator primjenjuje smanjenje', $answer . ', aktivno ' . r06_active( R06_A ) );
r06_check( 1 === count( $events( r06_log( R06_A, $from ), 'catalog.accepted' ) ) && null === Alerts::of( R06_A ), 'Potvrda: zapis u logu, upozorenje zatvoreno' );
r06_sync( R06_A );
$shop = r06_shop( R06_A );
r06_check( 12 === $shop['publish'] && 8 === $shop['draft'], 'Potvrda: trgovina uklanja nestale odabrane po V1 pravilu (odmah ili sljedećom provjerom)', r06_shop_text( $shop ) );

// 5. The next catalog of the same 12 is normal.
$from = r06_log_last();
r06_refresh( R06_A );
r06_check( null === Store::held( R06_A ) && 12 === r06_active( R06_A ) && array() !== $events( r06_log( R06_A, $from ), 'catalog.ok' ), 'A: sljedeći katalog istih 12 je uobičajen' );

/**
 * A damaged answer of $file: the refresh fails with $reason, the hub rows and every shop stay as they were.
 */
$damaged = static function ( string $supplier, string $label, string $reason ) use ( $state ): void {
	$before = $state();
	$from   = r06_log_last();
	$ran    = r06_refresh( $supplier );
	r06_sync( $supplier );
	$catalog = r06_catalog( $supplier );
	$errors  = array_values( array_filter( r06_log( $supplier, $from ), static fn ( array $row ): bool => 'catalog.error' === $row['event'] ) );

	r06_check(
		$reason === $catalog['error'] && $before === $state() && 20 === r06_active( $supplier ) && array() !== $errors,
		$label,
		$catalog['status'] . ' / ' . $catalog['error'] . ' / ' . ( $errors[0]['message'] ?? '' ) . ' / ' . implode( ',', array_column( $ran, 'status' ) )
	);
};

// 6. Damaged files (new prices in the part that arrived): nothing applied, the last generation stays.
$xml = (string) file_get_contents( R06_FEEDS . '/c.xml' );
r06_xml( 'c.xml', iterator_to_array( $rows( 'C', range( 1, 20 ), 5.0 ), false ) );
$cut = (string) file_get_contents( R06_FEEDS . '/c.xml' );
file_put_contents( R06_FEEDS . '/c.xml', substr( $cut, 0, (int) ( strlen( $cut ) * 0.6 ) ) );
$damaged( R06_C, 'C: prekinut XML odbijen', 'format' );
file_put_contents( R06_FEEDS . '/c.xml', str_replace( '</proizvod>', '</proizvod', $cut ) );
$damaged( R06_C, 'C: oštećen XML odbijen', 'format' );
file_put_contents( R06_FEEDS . '/c.xml', "<!DOCTYPE html>\n<html><head><title>Prijava</title></head><body><p>Sesija je istekla.</p></body></html>\n" );
$damaged( R06_C, 'C: HTML stranica s HTTP 200 umjesto XML-a odbijena', 'empty' );
file_put_contents( R06_FEEDS . '/c.xml', $xml );

$json = (string) file_get_contents( R06_FEEDS . '/d.json' );
r06_json( 'd.json', iterator_to_array( $rows( 'D', range( 1, 20 ), 5.0 ), false ) );
$cut = (string) file_get_contents( R06_FEEDS . '/d.json' );
file_put_contents( R06_FEEDS . '/d.json', substr( $cut, 0, strpos( $cut, '},', (int) ( strlen( $cut ) * 0.6 ) ) + 2 ) );
$damaged( R06_D, 'D: JSON prekinut između proizvoda odbijen', 'format' );
file_put_contents( R06_FEEDS . '/d.json', "<html><body>502 Bad Gateway</body></html>" );
$damaged( R06_D, 'D: HTML stranica s HTTP 200 umjesto JSON-a odbijena', 'empty' );
file_put_contents( R06_FEEDS . '/d.json', '' );
$damaged( R06_D, 'D: prazan odgovor odbijen', 'empty' );
file_put_contents( R06_FEEDS . '/d.json', '{"products":[]}' );
$damaged( R06_D, 'D: katalog bez proizvoda odbijen', 'empty' );
file_put_contents( R06_FEEDS . '/d.json', $json );

$csv = (string) file_get_contents( R06_FEEDS . '/b.csv' );
file_put_contents( R06_FEEDS . '/b.csv', substr( $csv, 0, strrpos( rtrim( $csv ), ',' ) ) );
$damaged( R06_B, 'B: CSV prekinut usred zadnjeg retka odbijen', 'format' );
file_put_contents( R06_FEEDS . '/b.csv', rtrim( $csv ) . "\nB-00021,\"Proizvod B 21" );
$damaged( R06_B, 'B: CSV s otvorenim navodnikom na kraju odbijen', 'format' );
file_put_contents( R06_FEEDS . '/b.csv', strtok( $csv, "\n" ) . "\n" );
$damaged( R06_B, 'B: CSV samo sa zaglavljem odbijen', 'empty' );
file_put_contents( R06_FEEDS . '/b.csv', $csv );

/** Time passes for the supplier's calls: the backoff of Calls (R03a) after failed downloads is over. */
$later = static function ( string $supplier ): void {
	Db::run( 'UPDATE {calls} SET allowed_at = 0, failures = 0 WHERE connection_id = ?', array( r06_id( $supplier ) ) );
};

// 7. One of two files fails (the price file answers 500): Calls backs off and retries (R03a), the catalog
// keeps its last generation meanwhile, and so does the shop.
r06_status( 'b-cijene.csv', 500 );
$before = $state();
Catalogs::queue( r06_id( R06_B ) );
r06_jobs( 4 );
r06_sync( R06_B );
r06_check( 'waiting' === r06_catalog( R06_B )['status'] && $before === $state(), 'B: neuspjela datoteka cijena ne mijenja katalog ni trgovinu (novi pokušaj uz odgodu)', r06_catalog( R06_B )['status'] . ' / ' . r06_catalog( R06_B )['message'] );
r06_status( 'b-cijene.csv', 0 );
$later( R06_B );
r06_jobs();
r06_check( 'ready' === r06_catalog( R06_B )['status'] && 20 === r06_active( R06_B ), 'B: nakon oporavka datoteke osvježavanje uspijeva', r06_catalog( R06_B )['status'] );

// 8. A newer price list, then a refresh that fails: the newer price and stock stay, in the hub and the shop.
$id = r06_id( R06_B );
Catalogs::writing( $id, true );
$writer = new Offer_Writer( $id );
$writer->set(
	'B-00001',
	array(
		'price'        => 99.5,
		'retail_price' => null,
		'stock'        => 77,
		'availability' => 1,
		'on_sale'      => false,
		'on_request'   => false,
	)
);
$writer->finish();
Catalogs::writing( $id, false );
ConnectByCode\Import\Import::offers_soon( R06_B ); // As the price list job announces it (R09).
r06_imports();
$shown = $stock( R06_B, 'B-00001' );
r06_status( 'b.csv', 503 );
Catalogs::queue( $id );
r06_jobs( 4 );
r06_sync( R06_B );
$row = Db::row( 'SELECT price, stock FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, 'B-00001' ) );
r06_check( 'waiting' === r06_catalog( R06_B )['status'] && 99.5 === (float) $row['price'] && 77 === (int) $row['stock'] && 77 === $shown && 77 === $stock( R06_B, 'B-00001' ), 'B: noviji cjenik ostaje i dok osvježavanje kataloga ne uspijeva', wp_json_encode( $row ) . ', zaliha u trgovini ' . $shown . ' / ' . $stock( R06_B, 'B-00001' ) );
r06_status( 'b.csv', 0 );
$later( R06_B );
r06_jobs();
r06_check( 'ready' === r06_catalog( R06_B )['status'] && 20 === r06_active( R06_B ), 'B: sljedeće osvježavanje uspijeva', r06_catalog( R06_B )['status'] );

// 9. A pause between two slices: the refresh stops, shops read from now, the last generation stays.
$id     = r06_id( R06_D );
$before = r06_rows( R06_D );
Catalogs::writing( $id, true );
Catalogs::mark( $id, Catalogs::LOADING, 'products', 40 );
Catalogs::writing( $id, false, false );
ConnectByCode\Hub\Queue::push( 'catalog_refresh', array( 'connection' => $id ) );
Db::run( 'UPDATE {connections} SET paused = 1 WHERE id = ?', array( $id ) );
r06_jobs();
$catalog = r06_catalog( R06_D );
Db::run( 'UPDATE {connections} SET paused = 0 WHERE id = ?', array( $id ) );
r06_check( null === $catalog['writing_at'] && 'ready' === $catalog['status'] && $before === r06_rows( R06_D ) && 20 === r06_active( R06_D ), 'D: pauza između dijelova zatvara osvježavanje bez gubitka', wp_json_encode( array( $catalog['writing_at'], $catalog['status'] ) ) );

// 10. An abandoned refresh (no job left to finish it): settled the same way.
Catalogs::writing( $id, true );
Catalogs::mark( $id, Catalogs::LOADING, 'products', 40 );
Catalogs::writing( $id, false, false );
$settled = Catalogs::settle( $id );
$catalog = r06_catalog( R06_D );
r06_check( $settled && null === $catalog['writing_at'] && 'ready' === $catalog['status'] && 20 === r06_active( R06_D ), 'D: napušteno osvježavanje zatvoreno bez gubitka', wp_json_encode( array( $catalog['writing_at'], $catalog['status'] ) ) );

wp_delete_user( (int) $manager );
r06_summary();
