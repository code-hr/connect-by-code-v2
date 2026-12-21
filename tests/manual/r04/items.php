<?php
/**
 * R04g in the sandbox, after scenarios.php (the MICROLINE connection stays): fields of item details
 * (ItemData) at the first connection, apart from the catalog. The catalog is ready before its ItemData
 * job runs and the wizard is told (item_fields: loading), then every field; a slow answer never holds the
 * catalog; up to three candidates when items have no data; a timeout ends with a warning (missing) and the
 * regulator's hold; a short hold is waited out by the same job; no second job; a process killed during
 * the request goes on (modes kill-prep, kill-run, kill-check); js-prep writes the page and AJAX answers
 * of the wizard for items-js.mjs. ItemData answers come from the attached test XML, never from Microline.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Jobs\Catalog_Fields;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Suppliers\Catalog;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r04_feeds();

$mode   = (string) ( $args[0] ?? 'main' );
$answer = R04_FEEDS . '/microline-ItemData.xml';
$ml     = r04_id( 'microline' );
$base   = array( 'sku' => 'sku', 'name' => 'name', 'price' => 'regular_price', 'stock' => 'stock_quantity' );

/** ItemData item keys asked for so far (the login check's probe is not an item). */
function r04g_items(): array {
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

/** Fields of item details in the registry. */
function r04g_details( int $ml ): int {
	return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) );
}

/** Jobs of the item fields that wait or run (any attempt). */
function r04g_jobs(): array {
	$ids = array();

	foreach ( array( ActionScheduler_Store::STATUS_PENDING, ActionScheduler_Store::STATUS_RUNNING ) as $status ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => 'cbc_hub_catalog_fields', 'status' => $status, 'per_page' => -1 ) ) as $id => $action ) {
			if ( ! empty( $action->get_args()[0]['items'] ) ) {
				$ids[] = (int) $id;
			}
		}
	}

	return $ids;
}

/** Runs the waiting jobs of one kind only, as a queue runner would, until none waits (or $guard). */
function r04g_run( string $type, int $guard = 5 ): int {
	$ran = 0;

	while ( $guard-- > 0 ) {
		$ids = as_get_scheduled_actions( array( 'hook' => 'cbc_hub_' . $type, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler_QueueRunner::instance()->process_action( (int) $ids[0], 'cbc-r04g' );
		++$ran;
	}

	return $ran;
}

/** The answer the wizard reads (the local hub's catalog, then the shop's Catalog::get()). */
function r04g_state(): array {
	$hub  = r04_call( 'GET', '/v1/connections/microline/catalog' );
	$shop = Catalog::get( 'microline' );

	return array(
		'hub'   => (string) ( $hub['item_fields'] ?? '' ),
		'shop'  => is_wp_error( $shop ) ? 'error' : (string) ( $shop['itemFields'] ?? '' ),
		'ready' => (int) ( $hub['catalog']['refreshed_at'] ?? 0 ) > 0,
	);
}

/** Nothing of item details known; no ItemData call row; no item fields job; the test answers reset. */
function r04g_reset( int $ml, string $answer ): void {
	foreach ( r04g_jobs() as $id ) {
		ActionScheduler::store()->cancel_action( $id );
	}

	Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" );
	Db::run( 'DELETE FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) );
	Db::run( "DELETE FROM {calls} WHERE method = 'ItemData'" );

	foreach ( array( '.kill', '.timeout', '.delay', '.warnfirst', '.seen', '.status' ) as $suffix ) {
		@unlink( $answer . $suffix ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	copy( dirname( __DIR__, 2 ) . '/fixtures/microline-itemdata.xml', $answer );
}

/** A catalog refresh up to its ready mark, without the jobs it queued (prices, specs, item fields). */
function r04g_catalog( int $ml ): float {
	Db::run( "DELETE FROM {calls} WHERE method <> 'ItemData'" ); // Sandbox only: the confirmed catalog interval.
	Catalogs::queue( $ml );
	$started = microtime( true );
	r04g_run( 'catalog_refresh', 20 );

	return microtime( true ) - $started;
}

/** The wizard's AJAX answer (Wizard::catalog()), as the browser gets it. */
function r04g_ajax(): string {
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', static fn () => static function (): void {
		throw new RuntimeException( 'r04g-die' );
	} );

	if ( ! has_action( 'wp_ajax_cbc_catalog' ) ) {
		( new Wizard() )->register();
	}

	$_POST = array(
		'action'       => 'cbc_catalog',
		'cbc_supplier' => 'microline',
		'nonce'        => wp_create_nonce( Wizard::NONCE ),
	);
	$_REQUEST = $_POST;

	ob_start();

	try {
		do_action( 'wp_ajax_cbc_catalog' );
	} catch ( RuntimeException $done ) {
		unset( $done );
	}

	return (string) ob_get_clean();
}

$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin ? (int) $admin[0]->ID : 0 );

if ( 'kill-prep' === $mode ) {
	r04g_reset( $ml, $answer );
	file_put_contents( $answer . '.kill', '1' );
	file_put_contents( R04_DIR . '/r04g-before', (string) count( r04g_items() ) );
	Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
	r04_check( 1 === count( r04g_jobs() ), 'prekid: posao polja detalja u redu' );
	r04_summary();

	return;
}

if ( 'kill-run' === $mode ) {
	r04g_run( 'catalog_fields', 1 );
	echo "NOT KILLED\n";

	return;
}

if ( 'kill-check' === $mode ) {
	$before = (int) file_get_contents( R04_DIR . '/r04g-before' );
	$jobs   = r04g_jobs();
	r04_check( 1 === count( r04g_items() ) - $before && 1 === count( $jobs ) && ActionScheduler_Store::STATUS_RUNNING === ActionScheduler::store()->get_status( (string) $jobs[0] ), 'prekid: proces ubijen tijekom zahtjeva ItemData, posao ostao „u tijeku”', ( count( r04g_items() ) - $before ) . ' zahtjeva' );

	// What Action Scheduler does with an action that never finished (Worker::lost()); twice, as two runners may.
	$dead = $jobs[0];
	ActionScheduler::store()->mark_failure( (string) $dead );
	do_action( 'action_scheduler_failed_action', $dead, 300 );
	do_action( 'action_scheduler_failed_action', $dead, 300 );
	Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
	r04_check( 1 === count( r04g_jobs() ), 'prekid: nastavak je jedan posao (bez duplikata)', (string) count( r04g_jobs() ) );
	r04_check( 'loading' === r04g_state()['hub'], 'prekid: čarobnjak i dalje vidi učitavanje', r04g_state()['hub'] );

	// The dead request's lease still holds: the job waits it out, without a request.
	$asked = count( r04g_items() );
	r04g_run( 'catalog_fields', 1 );
	r04_check( count( r04g_items() ) === $asked && 1 === count( r04g_jobs() ) && 0 === r04g_details( $ml ), 'prekid: dok traje zakup prekinutog poziva nema novog zahtjeva, posao čeka', ( count( r04g_items() ) - $asked ) . ' zahtjeva' );

	Db::run( "UPDATE {calls} SET lease_until = 0 WHERE method = 'ItemData'" ); // Sandbox only: the five minutes of the lease.
	r04g_run( 'catalog_fields', 3 );
	r04_check( 1 === count( r04g_items() ) - $asked && r04g_details( $ml ) >= 10 && array() === r04g_jobs() && '' === r04g_state()['hub'], 'prekid: nakon zakupa jedan zahtjev, polja naučena, posao završen', ( count( r04g_items() ) - $asked ) . ' zahtjeva, ' . r04g_details( $ml ) . ' polja' );
	r04_summary();

	return;
}

if ( 'js-prep' === $mode ) {
	$out = R04_DIR . '/r04g-js';
	wp_mkdir_p( $out );
	r04g_reset( $ml, $answer );
	r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array_map( 'strval', (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['settings']['categories'] ?? array() ) ), 'fields' => $base ) );
	r04_jobs();
	r04g_reset( $ml, $answer );
	r04g_catalog( $ml );

	// The wizard of a first connection, opened again at the catalog (?supplier=microline).
	$_GET = array(
		'page'     => Wizard::PAGE,
		'supplier' => 'microline',
	);
	ob_start();
	( new Admin() )->render();
	file_put_contents( $out . '/page.html', (string) ob_get_clean() );
	file_put_contents( $out . '/data.json', (string) wp_json_encode( Wizard::script_data() ) );
	file_put_contents( $out . '/loading.json', r04g_ajax() );
	r04g_run( 'catalog_fields', 3 );
	file_put_contents( $out . '/done.json', r04g_ajax() );

	$loading = json_decode( (string) file_get_contents( $out . '/loading.json' ), true );
	$done    = json_decode( (string) file_get_contents( $out . '/done.json' ), true );
	r04_check( 'loading' === ( $loading['data']['itemFields'] ?? '' ) && '' === ( $done['data']['itemFields'] ?? 'x' ), 'čarobnjak (AJAX): itemFields loading prije posla, prazno nakon', ( $loading['data']['itemFields'] ?? '?' ) . ' / ' . ( $done['data']['itemFields'] ?? '?' ) );
	r04_check( str_contains( (string) file_get_contents( $out . '/page.html' ), 'id="cbc-field-status"' ), 'čarobnjak: korak Polja ima mjesto za status polja detalja' );
	r04_summary();

	return;
}

// The shop's mapping takes nothing of the item details yet.
r04_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array_map( 'strval', (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['settings']['categories'] ?? array() ) ), 'fields' => $base ) );
r04_jobs();
$saved = (array) ( r04_call( 'GET', '/v1/connections/microline/catalog' )['settings']['fields'] ?? array() );

// 1. A successful first connection: the catalog is ready first, its item fields job then, one request.
r04g_reset( $ml, $answer );
$before = count( r04g_items() );
r04g_catalog( $ml );
$state = r04g_state();
r04_check( $state['ready'] && 'loading' === $state['hub'] && 'loading' === $state['shop'] && 1 === count( r04g_jobs() ) && count( r04g_items() ) === $before, 'uspjeh: katalog spreman prije zahtjeva ItemData, čarobnjak vidi učitavanje, jedan posao u redu', wp_json_encode( $state ) . ' / ' . count( r04g_jobs() ) . ' poslova' );
Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
r04_check( 1 === count( r04g_jobs() ), 'uspjeh: drugo stavljanje u red ne dodaje posao', (string) count( r04g_jobs() ) );
r04g_run( 'catalog_fields', 3 );
$state = r04g_state();
r04_check( 1 === count( r04g_items() ) - $before && r04g_details( $ml ) >= 10 && '' === $state['hub'] && '' === $state['shop'], 'uspjeh: jedan zahtjev, sva polja Detalja artikla, stanje prazno (' . r04g_details( $ml ) . ' polja)', wp_json_encode( $state ) );
$view = r04_call( 'GET', '/v1/connections/microline/catalog' );
$rows = array_filter( (array) ( $view['fields'] ?? array() ), static fn ( $row ): bool => Source_Fields::PER_ITEM === ( $row['source'] ?? '' ) );
r04_check( count( $rows ) >= 10, 'uspjeh: tablica mapiranja ima skupinu Detalji artikla sa svim poljima', (string) count( $rows ) );
r04_check( (array) ( $view['settings']['fields'] ?? array() ) === $saved, 'mapiranje: spremljeno mapiranje nepromijenjeno nakon otkrivanja polja' );

// 2. The wizard opened again: local data only.
$before = count( r04g_items() );
r04g_state();
r04g_state();
r04_check( count( r04g_items() ) === $before && array() === r04g_jobs(), 'ponovno otvaranje: bez zahtjeva dobavljaču i bez novog posla' );

// 3. A slow answer: the catalog does not wait for it, the job waits for the answer.
r04g_reset( $ml, $answer );
file_put_contents( $answer . '.delay', '4' );
$catalog = r04g_catalog( $ml );
$started = microtime( true );
r04g_run( 'catalog_fields', 3 );
$slow = microtime( true ) - $started;
r04_check( r04g_state()['ready'] && $slow >= 4 && r04g_details( $ml ) >= 10, sprintf( 'spor odgovor: katalog spreman bez čekanja ItemData (%.1f s), posao detalja %.1f s, polja naučena', $catalog, $slow ) );
@unlink( $answer . '.delay' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

// 4. The first two candidates have no data (warning): the third gives the fields, three requests in all.
r04g_reset( $ml, $answer );
file_put_contents( $answer . '.warnfirst', '2' );
r04g_catalog( $ml );
$before = count( r04g_items() );
r04g_run( 'catalog_fields', 3 );
$asked = array_slice( r04g_items(), $before );
$none  = (int) Db::value( "SELECT COUNT(*) FROM {supplier_items} WHERE supplier = 'microline' AND content IS NULL AND specs IS NULL" );
r04_check( 3 === count( $asked ) && 3 === count( array_unique( $asked ) ) && r04g_details( $ml ) >= 10 && 2 === $none && '' === r04g_state()['hub'], 'warning: dva artikla bez podataka, treći daje polja (3 zahtjeva, različiti artikli)', wp_json_encode( $asked ) . ' / bez podataka ' . $none );

// 5. No candidate has data: three requests at most, a warning for the merchant, other items next time.
r04g_reset( $ml, $answer );
unlink( $answer );
r04g_catalog( $ml );
$before = count( r04g_items() );
r04g_run( 'catalog_fields', 3 );
$one   = array_slice( r04g_items(), $before );
$state = r04g_state();
r04_check( 3 === count( $one ) && 3 === count( array_unique( $one ) ) && 0 === r04g_details( $ml ) && 'missing' === $state['hub'] && 'missing' === $state['shop'], 'warning: nijedan kandidat nema podatke → najviše 3 zahtjeva, bez izmišljenih polja, upozorenje (missing)', wp_json_encode( $one ) . ' / ' . wp_json_encode( $state ) );
Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
r04g_run( 'catalog_fields', 3 );
$two = array_slice( r04g_items(), $before + 3 );
r04_check( 3 === count( $two ) && array() === array_intersect( $one, $two ), 'warning: sljedeće otkrivanje pita druge artikle, ne iste', wp_json_encode( $two ) );

// 6. A timeout: one request, the catalog stays ready, a warning; the regulator holds the next call.
r04g_reset( $ml, $answer );
file_put_contents( $answer . '.timeout', '1' );
r04g_catalog( $ml );
$before = count( r04g_items() );
r04g_run( 'catalog_fields', 3 );
$state   = r04g_state();
$allowed = (int) Db::value( "SELECT allowed_at FROM {calls} WHERE method = 'ItemData'" );
r04_check( 1 === count( r04g_items() ) - $before && $state['ready'] && 'missing' === $state['hub'] && array() === r04g_jobs() && $allowed > time(), 'timeout: jedan zahtjev, katalog ostaje spreman, upozorenje, regulator drži sljedeći poziv', ( count( r04g_items() ) - $before ) . ' / ' . wp_json_encode( $state ) . ' / za ' . ( $allowed - time() ) . ' s' );
Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
r04g_run( 'catalog_fields', 3 );
r04_check( 1 === count( r04g_items() ) - $before && count( r04g_jobs() ) <= 1, 'timeout: novo otkrivanje poštuje regulator (bez zahtjeva, bez gomilanja poslova)', ( count( r04g_items() ) - $before ) . ' zahtjeva, ' . count( r04g_jobs() ) . ' poslova' );

// 7. A short hold of the regulator (the same call running elsewhere): waited out by the same job.
r04g_reset( $ml, $answer );
r04g_catalog( $ml );
r04g_run( 'catalog_fields', 3 ); // The ItemData call row exists from here on.
Db::run( "DELETE FROM {supplier_items} WHERE supplier = 'microline'" );
Db::run( 'DELETE FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $ml, Source_Fields::PER_ITEM ) );
Db::run( "UPDATE {calls} SET lease = 'drugi', lease_until = ?, allowed_at = 0 WHERE method = 'ItemData'", array( time() + 30 ) );
Catalog_Fields::queue_items( $ml, Registry::catalog( 'microline' ) );
$before = count( r04g_items() );
r04g_run( 'catalog_fields', 1 );
r04_check( count( r04g_items() ) === $before && 1 === count( r04g_jobs() ) && 'loading' === r04g_state()['hub'], 'kratko čekanje regulatora: bez zahtjeva, isti posao čeka (stanje učitavanje)', ( count( r04g_items() ) - $before ) . ' / ' . count( r04g_jobs() ) );
Db::run( "UPDATE {calls} SET lease_until = 0 WHERE method = 'ItemData'" ); // Sandbox only: the other call ended.
r04g_run( 'catalog_fields', 3 );
r04_check( 1 === count( r04g_items() ) - $before && r04g_details( $ml ) >= 10 && array() === r04g_jobs(), 'kratko čekanje regulatora: nakon toga jedan zahtjev, polja naučena' );

r04_summary();
