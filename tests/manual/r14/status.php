<?php
/**
 * korak-r14 in the sandbox: what the V1 status badge and progress card say for each real state of the
 * background work (several at once), the counters, the test-only call switch, and how long the admin
 * status takes with 1 000 / 10 000 / 100 000 linked products. No supplier, no network.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Activity;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Sources;

$ok   = 0;
$fail = 0;
$says = static function ( bool $pass, string $what, string $detail = '' ) use ( &$ok, &$fail ): void {
	$pass ? ++$ok : ++$fail;
	echo ( $pass ? 'OK    ' : 'FAIL  ' ) . $what . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
};
$info = static function ( string $text ): void {
	echo 'INFO  ' . $text . "\n";
};

global $wpdb;

$table = Schema::products();
$sup   = 'r14';

Sources::save( $sup, array( 'label' => 'R14 test', 'logo' => '', 'connection' => 'Vlastiti izvor', 'products' => 0, 'categories' => 2, 'catalog_categories' => 3, 'saved_at' => time() ) );
Db::run( 'DELETE FROM {connections} WHERE supplier = ?', array( $sup ) );
Db::run( "INSERT INTO {connections} (supplier, credentials, status, check_token, settings, checked_at, created_at, configured_at) VALUES (?, '', 'connected', 'r14r14r14r14r14r', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())", array( $sup, wp_json_encode( array( 'categories' => array( 'c1', 'c2' ) ) ) ) );
$conn = (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $sup ) );
Db::run( "INSERT INTO {catalogs} (connection_id, status, products) VALUES (?, 'ready', 1000)", array( $conn ) );

foreach ( array( 'c1' => 300, 'c2' => 200, 'c3' => 500 ) as $cat => $n ) {
	Db::run( 'INSERT INTO {catalog_categories} (connection_id, category_id, name, path, products, available, requested) VALUES (?, ?, ?, ?, ?, 0, 0)', array( $conn, $cat, $cat, $cat, $n ) );
}

// 250 linked, 10 rows without a WooCommerce product, 40 still waiting for photos.
$fill = static function ( int $linked, int $loose, int $photos ) use ( $wpdb, $table, $sup ): void {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s", $sup ) ); // phpcs:ignore
	$rows = array();

	for ( $i = 1; $i <= $linked + $loose; $i++ ) {
		$rows[] = $wpdb->prepare( '(%s, %s, %d, %s, %s, UTC_TIMESTAMP(), %s)', $sup, sprintf( 'R14-%06d', $i ), $i <= $linked ? $i : 0, '', '', $i <= $photos ? (string) time() : null );

		if ( count( $rows ) >= 2000 || $i === $linked + $loose ) {
			$wpdb->query( str_replace( "'NULL'", 'NULL', "INSERT INTO {$table} (supplier, sku, product_id, hash, run, synced_at, images_at) VALUES " . implode( ', ', $rows ) ) ); // phpcs:ignore
			$rows = array();
		}
	}
};
$fill( 250, 10, 40 );
Activity::forget();

$row  = Imports::rows()[0] ?? array();
$says( 'r14' === ( $row['id'] ?? '' ) && 250 === $row['products'], 'U trgovini: samo povezani proizvodi s WooCommerce proizvodom (250, ne 260)', (string) ( $row['products'] ?? '' ) );
$says( array( 'products' => 1000, 'selected' => 500 ) === $row['catalog'], 'katalog dobavljača 1000, u odabranim kategorijama 500 (odvojeno)', wp_json_encode( $row['catalog'] ) );
$says( array() === $row['activity'] && 'Aktivan' === $row['status']['label'], 'ništa ne radi: bez aktivnosti, oznaka „Aktivan”', wp_json_encode( $row['activity'] ) );

$state = static function ( ?array $import = null ) use ( $sup ): array {
	Activity::forget();

	return Activity::of( $sup, $import );
};
$keys = static fn( array $a ): string => implode( ',', array_column( $a, 'key' ) );

// Catalog: download first, then processing with a real count.
Db::run( "UPDATE {catalogs} SET status = 'loading', stage = 'products', progress = 3, message = 'Preuzimam katalog…' WHERE connection_id = ?", array( $conn ) );
$a = $state();
$says( 'download' === $keys( $a ) && null === $a[0]['percent'], 'preuzimanje izvora: bez izmišljenog postotka', wp_json_encode( $a ) );
Db::run( "UPDATE {catalogs} SET stage = 'saving', progress = 61, message = 'Spremam artikle… 1.200 od 4.800' WHERE connection_id = ?", array( $conn ) );
$a = $state();
$says( 'catalog' === $keys( $a ) && 25 === $a[0]['percent'], 'obrada kataloga: postotak iz stvarnog broja (1.200 od 4.800 = 25 %)', wp_json_encode( $a ) );

// At once: catalog processing, price list download, import writing prices, photos.
$offers = as_schedule_single_action( time(), Queue::hook( 'catalog_offers' ), array( array( 'connection' => $conn ) ), Import::GROUP );
$media  = as_schedule_single_action( time(), Media_Queue::HOOK, array(), Import::GROUP );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET status = 'in-progress' WHERE action_id = %d", $offers ) );
$import = array( 'busy' => true, 'kind' => Import::OFFERS, 'total' => 200, 'percent' => 40, 'phase' => 'Upisujem cijene i zalihe: 80 od 200.' );
$a      = $state( $import );
$says( 'offers,catalog,photos' === $keys( $a ) && 40 === $a[0]['percent'], 'istodobno: cijene i zalihe (40 %), obrada kataloga i fotografije, svaka zasebno', $keys( $a ) );
Activity::forget();
$row = Imports::rows()[0];
$says( 'Cijene i zalihe' === $row['status']['label'] && 3 === substr_count( $row['status']['title'], "\n" ) + 1, 'oznaka: najvažnija aktivnost, opis: sve tri', $row['status']['label'] . ' / ' . str_replace( "\n", ' | ', $row['status']['title'] ) );

// The import finishes: the catalog and photos still run, nothing says "done".
$a = $state( array( 'busy' => false ) + $import );
$says( 'offers,catalog,photos' === $keys( $a ), 'završen upis cijena ne označava ostalo završenim (cjenik dobavljača i dalje radi)', $keys( $a ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id IN (%d, %d)", $offers, $media ) );
Db::run( "UPDATE {catalogs} SET status = 'ready', stage = NULL, message = NULL WHERE connection_id = ?", array( $conn ) );
$a = $state();
$says( array() === $a, 'sve stvarno završeno: bez aktivnosti', $keys( $a ) );

// Waiting for the supplier's interval: the catalog job's own message and the call's allowed time.
$call = str_repeat( 'a', 64 );
Db::run( 'DELETE FROM {calls} WHERE call_key = ?', array( $call ) );
Db::run( "INSERT INTO {calls} (call_key, supplier, method, connection_id, allowed_at) VALUES (?, ?, 'GET r14', ?, ?)", array( $call, $sup, $conn, time() + 600 ) );
Db::run( "UPDATE {catalogs} SET status = 'waiting', message = 'Dobavljač dopušta jedan poziv u 5 min.' WHERE connection_id = ?", array( $conn ) );
$a = $state();
$says( 'waiting' === $keys( $a ) && str_contains( $a[0]['detail'], 'Sljedeći poziv dobavljaču dopušten je' ), 'čekanje intervala dobavljača: razlog i vrijeme sljedećeg poziva', $a[0]['detail'] ?? '' );
Db::run( "UPDATE {catalogs} SET status = 'ready', message = NULL WHERE connection_id = ?", array( $conn ) );
$later = as_schedule_single_action( time() + 600, Queue::hook( 'catalog_offers' ), array( array( 'connection' => $conn ) ), Import::GROUP );
$a     = $state();
$says( 'waiting' === $keys( $a ), 'cjenik čeka interval (posao zakazan iza dopuštenog trenutka)', $keys( $a ) );
Db::run( 'DELETE FROM {calls} WHERE call_key = ?', array( $call ) );
as_unschedule_all_actions( Queue::hook( 'catalog_offers' ), array( array( 'connection' => $conn ) ), Import::GROUP );

// Scheduled.
Db::run( "UPDATE {catalogs} SET status = 'queued' WHERE connection_id = ?", array( $conn ) );
$next = as_schedule_single_action( time() + 900, Queue::hook( 'catalog_refresh' ), array( array( 'connection' => $conn ) ), Import::GROUP );
$a    = $state();
$says( 'scheduled' === $keys( $a ), 'zakazano osvježavanje kataloga', $a[0]['detail'] ?? '' );
as_unschedule_all_actions( Queue::hook( 'catalog_refresh' ), array( array( 'connection' => $conn ) ), Import::GROUP );
Db::run( "UPDATE {catalogs} SET status = 'ready' WHERE connection_id = ?", array( $conn ) );

// The import's own percentage: a real count, or none (no climbing bar).
update_option( 'cbc_import_' . $sup, array( 'run' => 'r14', 'status' => Import::RUNNING, 'kind' => Import::FULL, 'phase' => 'feed', 'total' => 0, 'done' => 0, 'started_at' => time() - 120, 'phase_at' => time() - 120, 'finished_at' => 0, 'visible_at' => time() - 120, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0, 'removed' => 0, 'errors' => 0, 'message' => '', 'updated_at' => time() ), false );
$view = Import::view( $sup );
$a    = $state( $view );
$says( 0 === $view['percent'] && $view['soft'] && null === $a[0]['percent'], 'uvoz bez poznatog ukupnog broja: bez simuliranog postotka (prije do 90 %)', wp_json_encode( array( $view['percent'], $view['soft'] ) ) );
delete_option( 'cbc_import_' . $sup );

// The test-only switch never lets a shop with a license call a supplier without confirming its domain.
$says( License::confirm() === ( ! License::has_license() ), 'bez licence u izoliranom testu: CBC_TEST_CALLS dopušta pozive' );
update_option( 'cbc_hub_site', array( 'secret' => ConnectByCode\Support\Crypto::encrypt( (string) wp_json_encode( array( 'key' => 'CC-R14' ) ) ), 'license' => array( 'plan' => 'business', 'status' => 'active', 'expires_at' => time() + 86400, 'lifetime' => false, 'rights' => array() ), 'activated_at' => time(), 'checked_at' => time(), 'verified_at' => time(), 'signed' => true ), false );
set_transient( 'cbc_license_bind', 1, 60 );
$says( ! License::confirm(), 'licenca bez potvrđene domene: CBC_TEST_CALLS ne zaobilazi provjeru' );
delete_option( 'cbc_hub_site' );
delete_transient( 'cbc_license_bind' );

// Admin response: the status poll (all suppliers) and the product list filter, by number of links.
foreach ( array( 1000, 10000, 100000 ) as $n ) {
	$fill( $n, 0, (int) ( $n / 10 ) );
	Activity::forget();
	$before = $wpdb->num_queries;
	$start  = microtime( true );
	Imports::rows();
	$rows_ms = ( microtime( true ) - $start ) * 1000;
	$rows_q  = $wpdb->num_queries - $before;

	$list  = new ReflectionMethod( ConnectByCode\Admin\Product_List::class, 'suppliers' );
	$list->setAccessible( true );
	$start = microtime( true );
	$list->invoke( null );
	$list_ms = ( microtime( true ) - $start ) * 1000;
	$start   = microtime( true );
	$wpdb->get_col( "SELECT DISTINCT supplier FROM {$table} WHERE winner = 1" ); // phpcs:ignore
	$old_ms = ( microtime( true ) - $start ) * 1000;

	$info( sprintf( '%6d povezanih: stanje svih dobavljača %.1f ms (%d upita WordPressa); filtar popisa proizvoda %.1f ms (prije DISTINCT %.1f ms)', $n, $rows_ms, $rows_q, $list_ms, $old_ms ) );
	$says( $rows_ms < 500, $n . ' povezanih: stanje za polling ispod 0,5 s', sprintf( '%.1f ms', $rows_ms ) );
}

$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s", $sup ) ); // phpcs:ignore
echo "SUMMARY ok=$ok fail=$fail\n";
