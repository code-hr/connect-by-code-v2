<?php
/**
 * R11 schedule in the sandbox: three own suppliers with small catalogs. Slots and phases (stable, separate
 * per connection and kind, a late run or a manual refresh keeps the grid), several suppliers due at once,
 * hours without a visit (one refresh, never one per missed slot), the supplier's interval and a temporary
 * error (the job waits, the slot stays), no run and no action when nothing changed, a finished catalog read
 * at once (not at the next quarter-hour check), configuration changes that start only what they need, and
 * the state the schedule tab and an outside trigger (R12) read.
 * Steps: setup | phase | due | limits | quiet | config | dup-prepare | dup-run AT | dup-check
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Repricer;

require __DIR__ . '/lib.php';

const R11_A = 'c00001101';
const R11_B = 'c00001102';
const R11_C = 'c00001103';
const R11_N = 30;

$r11_all = array( R11_A, R11_B, R11_C );
$step    = (string) ( $args[0] ?? 'all' );

/** Hub jobs that are due now (not the ones waiting for later), run as the queue would run them. */
function r11_due_jobs( int $guard = 40 ): array {
	global $wpdb;

	$ran = array();

	while ( $guard-- > 0 ) {
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' AND scheduled_date_gmt <= %s ORDER BY priority, scheduled_date_gmt, action_id LIMIT 1", gmdate( 'Y-m-d H:i:s' ) ) );

		if ( 0 === $id ) {
			break;
		}

		ActionScheduler_QueueRunner::instance()->process_action( $id, 'cbc-r11' );
		$ran[] = substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), 8 );
	}

	return $ran;
}

function r11_view( string $supplier ): array {
	return Schedule::view( (array) Connections::by_id( r10_id( $supplier ) ) );
}

if ( 'setup' === $step ) {
	foreach ( $r11_all as $n => $supplier ) {
		r10_csv( $supplier . '.csv', r11_rows( 'R11' . $n, R11_N ) );
		$answer = r10_connect( $supplier, 'R11 ' . $n, $supplier . '.csv' );
		r10_check( ! isset( $answer['error'] ), "povezan {$supplier}", (string) ( $answer['error'] ?? '' ) );
		r10_check( R11_N === r08_linked( $supplier ), "prvi uvoz {$supplier}", r08_linked( $supplier ) . ' proizvoda' );
	}

	// Every connection on the default rhythm: catalog daily, prices hourly.
	foreach ( $r11_all as $supplier ) {
		Schedule::save( r10_id( $supplier ), 86400, 3600 );
	}

	r10_summary();
	return;
}

if ( 'phase' === $step ) {
	$ids    = array_map( 'r10_id', $r11_all );
	$phases = array();

	foreach ( $ids as $id ) {
		foreach ( array( array( 'offers', 3600 ), array( 'catalog', 86400 ) ) as [ $kind, $every ] ) {
			$phases[ $id . $kind ] = Schedule::phase( $id, $kind, $every );
		}
	}

	$kept = get_option( 'r11_phases' );

	if ( false === $kept ) {
		update_option( 'r11_phases', $phases, false );
	} else {
		r10_check( $kept === $phases, 'faze iste u novom procesu (nakon ponovnog pokretanja)', wp_json_encode( $phases ) );
	}

	r10_check( count( array_unique( $phases ) ) === count( $phases ), 'faze različite po vezi i vrsti', implode( ', ', $phases ) );
	r10_check( $phases === array_map( static fn () => 0, $phases ) ? false : true, 'faze nisu sve nula' );

	$every = 3600;
	$phase = Schedule::phase( $ids[0], 'offers', $every );
	$slot  = Schedule::slot( 1765800000, $every, $phase );
	r10_check( 0 === ( ( $slot - $phase ) % $every + $every ) % $every && $slot >= 1765800000 && $slot < 1765800000 + $every, 'termin je na mreži faze', "{$slot}, faza {$phase}" );

	$next = static fn ( int $last ): int => Schedule::times( array( 'offers' => $last ), 86400, $every, $ids[0] )[1];

	r10_check( $slot + $every === $next( $slot ), 'redovni termin: sljedeći za točno jedan interval' );
	r10_check( $slot + $every === $next( $slot + 900 ), 'kasni prolaz (15 min) ne pomiče mrežu' );
	// R12: the next slot is at least a quarter of an interval after the last refresh, so a manual refresh
	// moves the next one by at most that quarter (worst gap 1.25 intervals).
	r10_check( $slot + $every === $next( $slot + 2000 ), 'ručno osvježavanje 27 min prije termina ne pomiče termin' );
	r10_check( $slot + 2 * $every === $next( $slot + 3000 ), 'ručno osvježavanje 10 min prije termina: sljedeći termin nakon toga (bez dvostrukog poziva)' );

	$now   = time();
	$after = $next( $now - 5 * HOUR_IN_SECONDS );
	r10_check( $after <= $now, '5 sati bez posjeta: dospjelo jednom', ( $now - $after ) . ' s' );
	$again = $next( $now );
	r10_check( $again >= $now + $every / 4 && $again < $now + 1.25 * $every, 'nakon nadoknade sljedeći termin na mreži, ne odmah', ( $again - $now ) . ' s' );

	r10_summary();
	return;
}

if ( 'due' === $step ) {
	r11_clear( array( Queue::hook( 'catalog_offers' ), Queue::hook( 'catalog_refresh' ), Schedule::HOOK ) );
	delete_option( 'cbc_schedule_late' );

	// Five hours without a visit: three suppliers' prices are due at once, each once.
	foreach ( $r11_all as $supplier ) {
		r11_age( $supplier, 5 * HOUR_IN_SECONDS );
	}

	$queued = Schedule::run();
	r10_check( 3 === $queued && 3 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'tri dobavljača dospjela odjednom: po jedan posao cijena', "{$queued} zakazano, " . r11_pending( Queue::hook( 'catalog_offers' ) ) . ' čeka' );
	r10_check( 0 === r11_pending( Queue::hook( 'catalog_refresh' ) ), 'katalog (dnevni) nije dospio nakon 5 h' );

	$again = Schedule::run();
	r10_check( 0 === $again && 3 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'ponovna provjera ne dodaje duplikate', "{$again} zakazano" );
	r10_check( 1 === r11_pending( Schedule::HOOK ), 'jedna akcija rasporeda čeka', (string) r11_pending( Schedule::HOOK ) );

	$late = Schedule::due();
	r10_check( $late['late'] >= 3.5 * HOUR_IN_SECONDS - 60 && $late['next'] >= time() + 50, 'R12: najveće kašnjenje i sljedeći rok', wp_json_encode( $late ) );

	$view = r11_view( R11_A );
	$id   = r10_id( R11_A );
	r10_check( $view['next_offers'] >= time() + 900 - 5 && 0 === ( $view['next_offers'] - Schedule::phase( $id, 'offers', 3600 ) ) % 3600, 'sljedeći termin cijena na mreži faze', ( $view['next_offers'] - time() ) . ' s' );

	$ran = r11_due_jobs();
	r10_check( 3 === count( array_keys( $ran, 'catalog_offers', true ) ), 'poslovi cijena izvršeni', implode( ',', $ran ) );

	// Three days: the daily catalog is due once, not three times.
	foreach ( $r11_all as $supplier ) {
		r11_age( $supplier, 3 * DAY_IN_SECONDS );
	}

	Schedule::run();
	r10_check( 3 === r11_pending( Queue::hook( 'catalog_refresh' ) ) && 0 === r11_pending( Queue::hook( 'catalog_offers' ) ), '3 dana bez posjeta: po jedno osvježavanje kataloga (katalog vrijedi i kao cijene)', r11_pending( Queue::hook( 'catalog_refresh' ) ) . ' kataloga, ' . r11_pending( Queue::hook( 'catalog_offers' ) ) . ' cijena' );
	r11_due_jobs();
	r10_imports();

	r10_summary();
	return;
}

if ( 'limits' === $step ) {
	r11_clear( array( Queue::hook( 'catalog_offers' ) ) );
	$a     = r10_id( R11_A );
	$lines = static fn (): int => is_file( R10_DIR . '/requests.log' ) ? count( file( R10_DIR . '/requests.log' ) ) : 0;

	// The supplier allows its next call in 15 minutes: the job waits for it, the slot stays where it was.
	Db::run( "UPDATE {calls} SET allowed_at = ? WHERE connection_id = ? AND kind = 'data'", array( time() + 900, $a ) );
	r11_age( R11_A, 2 * HOUR_IN_SECONDS );
	Schedule::run();
	$before = $lines();
	r11_due_jobs();
	$view = r11_view( R11_A );

	r10_check( $lines() === $before, 'interval dobavljača: nijedan zahtjev prije dopuštenog vremena', ( $lines() - $before ) . ' zahtjeva' );
	r10_check( abs( $view['resume_offers'] - ( time() + 900 ) ) <= 10, 'posao čeka dopušteno vrijeme dobavljača (nastavak u pregledu)', ( $view['resume_offers'] - time() ) . ' s' );
	r10_check( 1 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'jedan posao čeka, bez duplikata' );
	r10_check( 0 === ( $view['next_offers'] - Schedule::phase( $a, 'offers', 3600 ) ) % 3600 && $view['next_offers'] > time(), 'termin ostaje na mreži (čekanje dobavljača ga ne pomiče)', ( $view['next_offers'] - time() ) . ' s' );
	Schedule::run();
	r10_check( 1 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'provjera rasporeda za vrijeme čekanja ne dodaje posao' );
	Db::run( "UPDATE {calls} SET allowed_at = 0 WHERE connection_id = ? AND kind = 'data'", array( $a ) );
	r11_clear( array( Queue::hook( 'catalog_offers' ) ) );

	// A temporary error (503): the next attempt after the backoff, one job, the slot stays.
	r11_age( R11_B, 2 * HOUR_IN_SECONDS );
	r10_status( R11_B . '.csv', 503 );
	Schedule::run();
	r11_due_jobs();
	$waiting = Queue::waiting( 'catalog_offers', array( 'connection' => r10_id( R11_B ) ) );
	$calls   = Db::row( "SELECT failures, allowed_at FROM {calls} WHERE connection_id = ? AND kind = 'data' ORDER BY failures DESC LIMIT 1", array( r10_id( R11_B ) ) );
	r10_check( $waiting >= time() + 20 && $waiting <= time() + 70 && 1 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'privremena greška: jedan novi pokušaj nakon odgode', ( $waiting - time() ) . ' s' );
	r10_check( (int) ( $calls['failures'] ?? 0 ) >= 1 && (int) $calls['allowed_at'] > time(), 'regulator broji neuspjeh i odgađa sljedeći poziv', wp_json_encode( $calls ) );
	Schedule::run();
	r10_check( 1 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'provjera rasporeda ne udvostručuje novi pokušaj' );

	// Time passes (simulated): the retry is due, the supplier answers again.
	r10_status( R11_B . '.csv', 0 );
	Db::run( "UPDATE {calls} SET allowed_at = 0, failures = 0 WHERE connection_id = ? AND kind = 'data'", array( r10_id( R11_B ) ) );
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->actionscheduler_actions} SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", gmdate( 'Y-m-d H:i:s', time() - 1 ), gmdate( 'Y-m-d H:i:s', time() - 1 ), Queue::hook( 'catalog_offers' ) ) );
	r11_due_jobs();
	$catalog = r10_catalog( R11_B );
	r10_check( null === $catalog['offers_error'] && 0 === r11_pending( Queue::hook( 'catalog_offers' ) ), 'drugi pokušaj uspio, greška uklonjena', (string) $catalog['offers_error'] );
	r10_imports();

	r10_summary();
	return;
}

if ( 'quiet' === $step ) {
	global $wpdb;

	r10_imports();
	ConnectByCode\Logs\Log::pull();

	// A change run read in the same second as the hub's last write reads once more (the test is "at or after").
	sleep( 1 );

	foreach ( $r11_all as $supplier ) {
		if ( ! Import::idle( $supplier ) ) {
			r10_sync( $supplier );
		}
	}

	// The last imports ended more than a quarter of an hour ago (simulated), so only "nothing new" holds runs back.
	foreach ( $r11_all as $supplier ) {
		$old                = get_option( 'cbc_import_' . $supplier );
		$old['finished_at'] = time() - 2 * Sync::EVERY;
		update_option( 'cbc_import_' . $supplier, $old, false );
	}

	$imports = r11_all( Import::HOOK );
	$state   = get_option( 'cbc_import_' . R11_A );
	$logs    = r10_log_last();
	$m       = r08_start();
	Sync::run();
	$m = r08_stop( $m );

	r10_check( $imports === r11_all( Import::HOOK ), 'bez promjena: provjera ne stvara posao uvoza (ni otkazanu akciju)', ( r11_all( Import::HOOK ) - $imports ) . ' akcija' );
	r10_check( $state === get_option( 'cbc_import_' . R11_A ) && $logs === r10_log_last(), 'bez promjena: stanje uvoza i log nepromijenjeni', ( $state === get_option( 'cbc_import_' . R11_A ) ? '' : 'stanje ' ) . ( r10_log_last() - $logs ) . ' redaka loga' );
	echo 'INFO  provjera bez promjena (3 dobavljača): ' . r08_text( $m ) . "\n";

	// The same check with one supplier's catalog written since: that one runs, the others do not.
	Db::run( 'UPDATE {catalogs} SET written_at = UTC_TIMESTAMP() + INTERVAL 5 SECOND WHERE connection_id = ?', array( r10_id( R11_C ) ) );
	Sync::run();
	r10_check( $imports + 1 === r11_all( Import::HOOK ) && ! Import::busy( R11_A ) && ! Import::busy( R11_B ), 'samo dobavljač s upisom u katalogu dobiva prolaz', ( r11_all( Import::HOOK ) - $imports ) . ' akcija' );
	r10_imports();

	// A finished catalog with a new price and name: the shop reads it now, not at the next quarter-hour check.
	r10_csv(
		R11_A . '.csv',
		( static function () {
			foreach ( r11_rows( 'R110', R11_N ) as $i => $row ) {
				yield 0 === $i ? array_merge( $row, array( 'naziv' => 'Novi naziv', 'vpc' => '999.00' ) ) : $row;
			}
		} )()
	);
	r10_refresh( R11_A );
	$busy = Import::busy( R11_A ) || Import::changes_due( R11_A );
	r10_imports();
	$product = r08_product( R11_A, 'R110-00001' );
	r10_check( $busy, 'gotov katalog odmah pokreće čitanje promjena (bez čekanja cbc_sync)' );
	$hub     = Db::row( 'SELECT price, offer_at FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( R11_A ), 'R110-00001' ) );
	r10_check( null !== $product && 'Novi naziv' === $product->get_name() && ! Import::changes_due( R11_A ), 'novi naziv upisan u istom krugu poslova', null === $product ? '-' : $product->get_name() );

	// The price list read before the catalog keeps its price (R09); the next price pass brings the new one.
	Catalogs::queue_offers( r10_id( R11_A ) );
	r11_due_jobs();
	r10_imports();
	$product = r08_product( R11_A, 'R110-00001' );
	r10_check( null !== $product && (float) $product->get_regular_price() > 999, 'nova cijena nakon sljedećeg prolaza cijena', null === $product ? '-' : $product->get_regular_price() . ' / hub ' . wp_json_encode( $hub ) );
	sleep( 1 );
	$extra = Import::idle( R11_A ) ? 0 : (int) r10_sync( R11_A );
	r10_check( Import::idle( R11_A ), 'nakon upisa nema čekajućih promjena (najviše jedan prazan prolaz za isti trenutak)', $extra . ' dodatnih, ' . wp_json_encode( Db::row( 'SELECT writing_at, written_at, UTC_TIMESTAMP() AS now FROM {catalogs} WHERE connection_id = ?', array( r10_id( R11_A ) ) ) ) . ' since ' . gmdate( 'H:i:s', Import::since( R11_A ) ) . ' rewrite ' . (int) Import::needs_rewrite( R11_A ) );

	r10_summary();
	return;
}

if ( 'config' === $step ) {
	// A margin changes prices only: the repricer, no import run.
	$margins = Margins::get( R11_A );
	$margins['pricing']['margin'] = (float) ( $margins['pricing']['margin'] ?? 0 ) + 3;
	Margins::save( R11_A, $margins );
	Repricer::start();
	r10_check( Import::idle( R11_A ) && r11_pending( Repricer::HOOK ) > 0, 'promjena marže: samo prolaz cijena, bez uvoza', r11_pending( Repricer::HOOK ) . ' koraka' );
	r11_hook( Repricer::HOOK );

	// A category added to the choice: a change run reads it.
	update_option( 'cbc_choice_dirty_' . R11_A, array( 'added' => array( '999' ), 'removed' => array() ), false );
	r10_check( ! Import::idle( R11_A ), 'promjena odabira kategorija pokreće prolaz promjena' );
	delete_option( 'cbc_choice_dirty_' . R11_A );

	// A new rhythm replans the one waiting check, no second one.
	Schedule::save( r10_id( R11_A ), 43200, 7200 );
	Schedule::run();
	r10_check( 1 === r11_pending( Schedule::HOOK ), 'novi raspored: i dalje jedna akcija rasporeda' );
	$view = r11_view( R11_A );
	r10_check( 0 === ( $view['next_offers'] - Schedule::phase( r10_id( R11_A ), 'offers', 7200 ) ) % 7200, 'novi interval ima svoj stabilni termin', ( $view['next_offers'] - time() ) . ' s' );
	Schedule::save( r10_id( R11_A ), 86400, 3600 );

	r10_summary();
	return;
}

if ( 'dup-prepare' === $step ) {
	r11_clear( array( Queue::hook( 'catalog_offers' ), Queue::hook( 'catalog_refresh' ), Schedule::HOOK ) );

	foreach ( $r11_all as $supplier ) {
		r11_age( $supplier, 2 * HOUR_IN_SECONDS );
	}

	r10_summary();
	return;
}

if ( 'dup-run' === $step ) {
	$at = (float) ( $args[1] ?? 0 );

	while ( microtime( true ) < $at ) {
		usleep( 1000 );
	}

	echo 'INFO  zakazano ' . Schedule::run() . "\n";
	r10_summary();
	return;
}

if ( 'dup-check' === $step ) {
	r10_check( 3 === r11_pending( Queue::hook( 'catalog_offers' ) ) && 1 === r11_pending( Schedule::HOOK ), 'dvije istodobne provjere rasporeda: po jedan posao i jedna akcija', r11_pending( Queue::hook( 'catalog_offers' ) ) . ' poslova, ' . r11_pending( Schedule::HOOK ) . ' akcija' );
	r11_due_jobs();
	r10_imports();

	r10_summary();
	return;
}
