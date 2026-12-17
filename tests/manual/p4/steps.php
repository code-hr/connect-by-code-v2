<?php
/**
 * P4 steps (korak-2-1-p4.sh), one process each: wp eval-file steps.php STEP SBX FIXPORT SFTPPORT [EXTRA]
 * Every step prints OK/FAIL/INFO lines; the shell counts them.
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Lookup;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Size;
use ConnectByCode\Hub\Slots;
use ConnectByCode\Hub\Suppliers\Supplier_Error;

require __DIR__ . '/env.php';

$step = (string) ( $args[0] ?? '' );

// The teardown restores the shop without a test license; every other step works in the test environment.
if ( 'teardown' === $step ) {
	require __DIR__ . '/teardown.php';

	return;
}

// Disk space as the test wants it (bytes free), for Size::room() only: a namespaced function takes
// precedence over PHP's own one for the unqualified call in ConnectByCode\Hub.
if ( 'disk' === $step ) {
	eval( 'namespace ConnectByCode\Hub; function disk_free_space( $dir ) { return (float) $GLOBALS["cbc_p4_free"]; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test double.
	$GLOBALS['cbc_p4_free'] = 100 * 1048576;
}

$env = cbc_p4_boot( array_merge( array( $step ), array_slice( $args, 1 ) ), 'slots' === $step ? 'pro' : 'business' );
$big = static fn (): int => cbc_p4_id( CBC_P4_BIG );
$n   = (int) ( $args[4] ?? 0 );

$age = static function ( int $id, array $set ): void {
	foreach ( $set as $column => $seconds ) {
		null === $seconds
			? Db::run( "UPDATE {catalogs} SET {$column} = NULL WHERE connection_id = ?", array( $id ) )
			: Db::run( "UPDATE {catalogs} SET {$column} = UTC_TIMESTAMP() - INTERVAL ? SECOND WHERE connection_id = ?", array( $seconds, $id ) );
	}
};
$clear = static function (): void {
	foreach ( cbc_p4_pending() as $job ) {
		ActionScheduler::store()->delete_action( (string) $job['id'] );
	}
};
$types = static fn (): array => array_count_values( array_column( cbc_p4_pending(), 'type' ) );
$waits = static function (): array {
	global $wpdb;

	return array_map( 'intval', $wpdb->get_col( "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), scheduled_date_gmt) FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY action_id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
};

switch ( $step ) {
	case 'setup':
		cbc_p4_install();
		echo "OK    testne tablice i zadržavanje reda: postavljeno\n";
		break;

	// 1, 2, 3, 4: intervals as on the Hub, when the schedule queues what, manual refresh, pause, license.
	case 'schedule':
		$hub = (string) file_get_contents( $env['sbx'] . '/hub-schedule.php' );
		preg_match_all( '/const (CATALOG|OFFERS) = array\(([^)]*)\)/', $hub, $m );
		$hub_times = preg_match( '/function times\(.*?\n\t}\n/s', $hub, $t ) ? preg_replace( '/\s+|private|public/', '', $t[0] ) : '';
		$mine      = (string) file_get_contents( WP_PLUGIN_DIR . '/connect-by-code/includes/Hub/class-schedule.php' );
		$my_times  = preg_match( '/function times\(.*?\n\t}\n/s', $mine, $t ) ? preg_replace( '/\s+|private|public/', '', $t[0] ) : '';

		cbc_p4_check( 'intervali kataloga i cijena jednaki Hubu (12 h / 24 h / 7 d; 1 h / 2 h / 6 h)', array( trim( $m[2][0] ?? '' ), trim( $m[2][1] ?? '' ) ), array( implode( ', ', Schedule::CATALOG ), implode( ', ', Schedule::OFFERS ) ) );
		// R11: no longer the Hub's "last + interval" (it drifted with each run): fixed slots with a phase per
		// installation; since R12 the first slot is at least a quarter of an interval after the last refresh
		// (Schedule::GAP 4), so it falls between ¼ and 1¼ intervals after it (was ½ to 1½ in R11).
		$slot = Schedule::times( array( 'refreshed' => 1765800000 ), 86400, 7200, 1 );
		cbc_p4_check( 'rokovi (R11/R12): termin na mreži, ¼ do 1¼ intervala nakon zadnjeg', true, '' !== $hub_times && $hub_times !== $my_times && $slot[0] >= 1765800000 + 21600 && $slot[0] < 1765800000 + 108000 && $slot[1] >= 1765800000 + 1800 && $slot[1] < 1765800000 + 9000 );

		cbc_p4_call( 'POST', '/v1/connections', array( 'supplier' => 'asbis', 'credentials' => array( 'access' => 'link', 'link' => 'https://services.it4profit.com/product/hr/709/PriceAvail.xml?USERNAME=cbc-test&PASSWORD=Test-P3' ) ) );
		cbc_p4_drain();
		cbc_p4_configure( 'asbis' );
		$id = cbc_p4_id( 'asbis' );
		cbc_p4_check( 'ASBIS povezan i postavljen, katalog spreman', array( 'connected', 'ready', true ), array( (string) Connections::by_id( $id )['status'], (string) cbc_p4_catalog( $id )['status'], null !== Connections::by_id( $id )['configured_at'] ) );

		// Just refreshed: nothing due; one waiting check at the next price refresh (2 h, the default).
		Db::run( 'UPDATE {catalogs} SET refreshed_at = UTC_TIMESTAMP(), offers_at = NULL, offers_queued_at = NULL, catalog_queued_at = NULL WHERE connection_id = ?', array( $id ) );
		$queued = Schedule::run();
		$next   = (int) as_next_scheduled_action( Schedule::HOOK, array(), 'connect-by-code' );
		cbc_p4_check( 'svježe osvježen: ništa nije na redu, provjera čeka termin sljedećih cijena (0,5–2,5 h, R11/R12: najmanje četvrtina intervala)', array( 0, true ), array( $queued, $next >= time() + 1790 && $next < time() + 9010 ) );

		$age( $id, array( 'refreshed_at' => 10860 ) );
		cbc_p4_check( 'cijene nakon 3 h: samo cijene i zalihe', array( 1, array( 'catalog_offers' => 1 ) ), array( Schedule::run(), $types() ) );
		cbc_p4_check( 'red cijena se ne ponavlja dok čeka (zakazano = obavljeno)', array( 0, array( 'catalog_offers' => 1 ) ), array( Schedule::run(), $types() ) );
		$clear();

		$age( $id, array( 'refreshed_at' => 130000, 'offers_queued_at' => null ) );
		cbc_p4_check( 'katalog nakon 36 h: puno osvježavanje (ne i cijene)', array( 1, array( 'catalog_refresh' => 1 ) ), array( Schedule::run(), $types() ) );
		cbc_p4_check( 'ponovna provjera: bez duplikata', array( 0, array( 'catalog_refresh' => 1 ) ), array( Schedule::run(), $types() ) );
		$clear();
		Catalogs::mark( $id, Catalogs::READY, '', 100 );
		$age( $id, array( 'refreshed_at' => 700000, 'catalog_queued_at' => null, 'offers_queued_at' => null ) );

		cbc_p4_call( 'POST', '/v1/connections/asbis/pause', array( 'paused' => true ) );
		cbc_p4_check( 'pauzirani dobavljač (ručna pauza): katalog se i dalje priprema (2.1.3)', array( 1, array( 'catalog_refresh' => 1 ) ), array( Schedule::run(), $types() ) );
		$clear();
		Catalogs::mark( $id, Catalogs::READY, '', 100 );
		$age( $id, array( 'refreshed_at' => 700000, 'catalog_queued_at' => null, 'offers_queued_at' => null ) );
		cbc_p4_call( 'POST', '/v1/connections/asbis/pause', array( 'paused' => false ) );
		$next = (int) as_next_scheduled_action( Schedule::HOOK, array(), 'connect-by-code' );
		cbc_p4_check( 'nastavak: provjera rasporeda unutar minute', true, $next > 0 && $next <= time() + 61 );
		cbc_p4_check( 'nakon nastavka katalog je na redu', array( 1, array( 'catalog_refresh' => 1 ) ), array( Schedule::run(), $types() ) );
		$clear();
		Catalogs::mark( $id, Catalogs::READY, '', 100 );
		$age( $id, array( 'catalog_queued_at' => null ) );

		Db::run( 'UPDATE {connections} SET configured_at = NULL WHERE id = ?', array( $id ) );
		cbc_p4_check( 'nepostavljeni dobavljač (čarobnjak nije završen) se ne osvježava', array( 0, array() ), array( Schedule::run(), $types() ) );
		Db::run( 'UPDATE {connections} SET configured_at = UTC_TIMESTAMP() WHERE id = ?', array( $id ) );

		$site                    = get_option( 'cbc_hub_site' );
		$stale                   = $site;
		$stale['verified_at']    = time() - 8 * DAY_IN_SECONDS;
		update_option( 'cbc_hub_site', $stale, false );
		cbc_p4_check( 'licenca nepotvrđena dulje od 7 dana: ništa se ne osvježava', array( false, 0, array() ), array( ConnectByCode\License\License::is_active(), Schedule::run(), $types() ) );
		update_option( 'cbc_hub_site', $site, false );

		// Manual refresh (V1 "Osvježi katalog"): one job, a second click adds nothing.
		cbc_p4_call( 'POST', '/v1/connections/asbis/catalog' );
		cbc_p4_call( 'POST', '/v1/connections/asbis/catalog' );
		cbc_p4_check( 'ručno osvježavanje: jedan posao i nakon drugog klika', array( 'catalog_refresh' => 1 ), $types() );
		$clear();

		// A refresh shown under way that no job will finish (paused between slices): back to the last catalog,
		// and shops read changes from now on again.
		Db::run( "UPDATE {catalogs} SET status = 'loading', writing_at = UTC_TIMESTAMP() - INTERVAL 3600 SECOND, refreshed_at = UTC_TIMESTAMP() WHERE connection_id = ?", array( $id ) );
		Schedule::run();
		$row = cbc_p4_catalog( $id );
		cbc_p4_check( 'osvježavanje bez posla: vraćeno na zadnji katalog, čitanje promjena od sada', array( 'ready', null ), array( (string) $row['status'], $row['writing_at'] ) );
		cbc_p4_check( 'as_of nakon napuštenog osvježavanja je sada', true, abs( Catalogs::as_of( $id ) - time() ) < 5 );
		break;

	// 4: Pro (2 suppliers): only two connections are refreshed.
	case 'slots':
		$ids = array( cbc_p4_id( 'asbis' ), $big() );
		Db::run( "INSERT INTO {connections} (supplier, credentials, status, check_token, configured_at, created_at) VALUES ('microline', '', 'connected', 'p4p4p4p4p4p4p4p4', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
		$third = cbc_p4_id( 'microline' );
		Db::run( "INSERT INTO {catalogs} (connection_id, status, refreshed_at) VALUES (?, 'ready', UTC_TIMESTAMP())", array( $third ) );

		foreach ( array_merge( $ids, array( $third ) ) as $id ) {
			$age( $id, array( 'refreshed_at' => 700000, 'catalog_queued_at' => null, 'offers_queued_at' => null ) );
		}

		// Over the plan (as after a downgrade) every supplier waits until the shop picks the ones that work.
		Slots::forget();
		cbc_p4_check( 'Pro (2) s tri dobavljača: nijedan ne radi dok trgovina ne odabere', array( array(), 0, array() ), array( Slots::active(), Schedule::run(), $types() ) );
		cbc_p4_call( 'POST', '/v1/site/keep', array( 'suppliers' => array( 'asbis', CBC_P4_BIG ) ) );
		Slots::forget();
		$active = array_map( 'intval', array_keys( Slots::active() ) );
		sort( $active );
		cbc_p4_check( 'Pro: odabrana dva rade, treći pauziran planom', array( $ids, 2, array( 'catalog_refresh' => 2 ) ), array( $active, Schedule::run(), $types() ) );
		$clear();
		Connections::remove( $third );

		foreach ( $ids as $id ) {
			Catalogs::mark( $id, Catalogs::READY, '', 100 );
			Db::run( 'UPDATE {catalogs} SET refreshed_at = UTC_TIMESTAMP(), catalog_queued_at = NULL WHERE connection_id = ?', array( $id ) );
		}
		break;

	// 9, 12: a large own supplier (catalog and price file) within 256 MB.
	case 'big':
		$GLOBALS['cbc_p4_trace'] = true;
		$start                   = microtime( true );
		cbc_p4_connect_custom( CBC_P4_BIG, array( 'label' => 'P4 veliki', 'mode' => 'link', 'url' => $env['feeds'] . 'big.csv', 'offers_url' => $env['feeds'] . 'big-cijene.csv' ) );
		$seconds = microtime( true ) - $start;
		$id      = $big();
		cbc_p4_info( sprintf( 'veliki vlastiti dobavljač (%d proizvoda, katalog + cjenik): povezivanje i katalog %.1f s, najveća dodatna memorija jednog zahtjeva ili posla %.1f MB, memory_limit %s', $n, $seconds, $GLOBALS['cbc_p4_peak'] / 1048576, ini_get( 'memory_limit' ) ) );
		cbc_p4_check( 'veliki katalog: svi proizvodi, bez duplikata', array( 'ready', $n, $n, $n ), array_merge( array( (string) cbc_p4_catalog( $id )['status'] ), array_values( cbc_p4_products( $id ) ) ) );
		cbc_p4_check( 'cijena iz zasebnog cjenika (spajanje izvora kroz lokalnu tablicu)', array( '11.00', '10.00' ), array( cbc_p4_price( $id, 'P4-000001' ), cbc_p4_price( $id, 'P4-000500' ) ) );
		cbc_p4_check( 'nakon kataloga: bez kontrolne točke i privremene tablice cijena', array( null, 0 ), array( cbc_p4_run_state( $id ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup}' ) ) );
		cbc_p4_check( 'svaki zahtjev i posao ispod 64 MB dodatne memorije', true, $GLOBALS['cbc_p4_peak'] < 64 * 1048576 );
		break;

	// 13: refresh v2 on a host that ends PHP after a few seconds (each slice its own process).
	case 'refresh':
		cbc_p4_publish( $env, (int) ( $args[5] ?? 2 ), (int) ( $args[5] ?? 2 ) );
		cbc_p4_call( 'POST', '/v1/connections/' . CBC_P4_BIG . '/catalog' );
		file_put_contents( $env['sbx'] . '/calls-before', (string) cbc_p4_calls( $env, 'big.csv' ) );
		file_put_contents( $env['sbx'] . '/active-before', (string) cbc_p4_products( $big() )['active'] );
		cbc_p4_check( 'ručno osvježavanje na redu', array( 'catalog_refresh' => 1 ), $types() );
		file_put_contents( $env['sbx'] . '/action-id', (string) cbc_p4_pending( 'catalog_refresh' )[0]['id'] );
		break;

	case 'one':
		$one = cbc_p4_one( '', isset( $args[5] ) ? cbc_p4_id( (string) $args[5] ) : 0 );
		echo 'RAN ' . wp_json_encode( null === $one ? null : $one + array( 'done' => (int) ( cbc_p4_run_state( $big() )['done'] ?? -1 ), 'limit' => ini_get( 'max_execution_time' ), 'peak' => round( memory_get_peak_usage() / 1048576, 1 ) ) ) . "\n";
		break;

	case 'after-v2':
		$id      = $big();
		$removed = intdiv( $n, 50 );
		cbc_p4_check( 'v2 u dijelovima: katalog spreman, novi dodani, nestali neaktivni', array( 'ready', $n + 200, $n - $removed + 200 ), array( (string) cbc_p4_catalog( $id )['status'], cbc_p4_products( $id )['all'], cbc_p4_products( $id )['active'] ) );
		cbc_p4_check( 'v2: nestali proizvod neaktivan, novi aktivan, cijena v2', array( 0, 1, '12.00' ), array( (int) Db::value( 'SELECT active FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, 'P4-000050' ) ), (int) Db::value( 'SELECT active FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, sprintf( 'P4-%06d', $n + 1 ) ) ), cbc_p4_price( $id, 'P4-000001' ) ) );
		cbc_p4_check( 'v2: katalog preuzet jednom za sve dijelove', 1, cbc_p4_calls( $env, 'big.csv' ) - (int) file_get_contents( $env['sbx'] . '/calls-before' ) );
		cbc_p4_check( 'v2: kontrolna točka, tablica cijena i oznaka pisanja uklonjeni', array( null, 0, null ), array( cbc_p4_run_state( $id ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup}' ), cbc_p4_catalog( $id )['writing_at'] ) );
		cbc_p4_drain();
		break;

	// 6, 7, 8: the process dies (SIGKILL, as a host ends a request) after two written batches.
	case 'kill':
	case 'fatal':
		$id = $big();
		add_action(
			'updated_option',
			static function ( $name, $old, $value ) use ( $id, $step ): void {
				static $fired = false;

				// Once: the recovery in the shutdown of the dying process saves the checkpoint again.
				if ( $fired || 'cbc_hub_run_catalog_' . $id !== $name || (int) ( $value['done'] ?? 0 ) < 1000 ) {
					return;
				}

				$fired = true;

				echo "INFO  proces prekinut nakon kontrolne točke ({$value['done']} zapisa)\n";

				if ( 'kill' === $step ) {
					posix_kill( getmypid(), SIGKILL );
				}

				// The host's time limit ends the request with a fatal error in the middle of the slice.
				set_time_limit( 1 );

				for ( $i = 0; ; $i++ ) {
					$i = $i % 1000;
				}
			},
			10,
			3
		);
		cbc_p4_one( 'catalog_refresh' );
		echo "FAIL  proces nije prekinut\n";
		break;

	case 'recover':
	case 'recover-fatal':
		global $wpdb;
		$id   = $big();
		$dead = $wpdb->get_row( $wpdb->prepare( "SELECT action_id, status FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d", (int) file_get_contents( $env['sbx'] . '/action-id' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 'recover' === $step ) {
			cbc_p4_check( 'ubijeni posao ostaje „u tijeku” dok ga Action Scheduler ne proglasi mrtvim', 'in-progress', (string) $dead['status'] );
			// Five minutes later, as Action Scheduler sees it: its own cleaner fails the action.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->actionscheduler_actions} SET last_attempt_gmt = %s WHERE action_id = %d", gmdate( 'Y-m-d H:i:s', time() - 600 ), $dead['action_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			( new ActionScheduler_QueueCleaner( ActionScheduler::store() ) )->mark_failures( 300 );
		}

		$state = (array) cbc_p4_run_state( $id );
		$next  = cbc_p4_pending( 'catalog_refresh' );
		cbc_p4_check( 'prekinut posao: neuspio, točno jedan nastavak, isti pokušaj', array( 'failed', 1, 1 ), array( (string) ActionScheduler::store()->get_status( (string) $dead['action_id'] ), count( $next ), (int) ( $next[0]['args'][1] ?? 1 ) ) );
		cbc_p4_check( 'kontrolna točka sačuvana, dijelovi kraći (60 → 30 s)', array( true, 30 ), array( (int) ( $state['done'] ?? 0 ) >= 1000, (int) ( $state['slice'] ?? 0 ) ) );
		$only = 'recover' === $step
			? (int) Db::value( "SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku > ?", array( $id, sprintf( 'P4-%06d', $n ) ) )
			: (int) Db::value( "SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku LIKE 'P4-%' AND CAST(SUBSTRING(sku, 4) AS UNSIGNED) % 50 = 0", array( $id ) );
		cbc_p4_check( 'katalog i dalje „u tijeku”, nijedan proizvod nije lažno nestao (aktivni ≥ prije; proizvodi kojih nema u novom feedu još aktivni)', array( 'loading', true, 'recover' === $step ? count( array_filter( range( $n + 1, $n + 200 ), static fn ( int $i ): bool => 0 !== $i % 97 ) ) : intdiv( $n, 50 ) - intdiv( $n, 50 * 97 ) ), array( (string) cbc_p4_catalog( $id )['status'], cbc_p4_products( $id )['active'] >= (int) file_get_contents( $env['sbx'] . '/active-before' ), $only ) );

		// A product the resumed catalog (v1) writes again only after the price list below.
		$late       = sprintf( 'P4-%06d', $n - 10 );
		$late_price = number_format( 10 + ( ( $n - 10 ) % 500 ) + 2, 2, '.', '' );

		if ( 'recover' === $step ) {
			// 10, 11: the newer price list (v3) runs while the catalog (v1) is under way, between its slices; the
			// catalog goes on with its pinned files and never overwrites the newer prices.
			cbc_p4_publish( $env, 0, 3 );
			Catalogs::queue_offers( $id );
			$offers = cbc_p4_one( 'catalog_offers' );
			cbc_p4_check( 'cijene za vrijeme kataloga: izvršene odmah (bez čekanja kataloga), noviji cjenik upisan', array( 'complete', 0, '13.00', $late_price, 'loading' ), array( $offers['status'] ?? '', count( cbc_p4_pending( 'catalog_offers' ) ), cbc_p4_price( $id, 'P4-000001' ), cbc_p4_price( $id, $late ), (string) cbc_p4_catalog( $id )['status'] ) );
		}

		$ran = array();

		while ( null !== ( $one = cbc_p4_one( 'catalog_refresh' ) ) && count( $ran ) < 50 ) {
			$ran[] = $one;
		}

		cbc_p4_check( 'nastavak od zadnje serije do kraja, isti pokušaj', array( 'ready', 1 ), array( (string) cbc_p4_catalog( $id )['status'], max( array_column( $ran, 'attempt' ) ?: array( 0 ) ) ) );

		if ( 'recover' === $step ) {
			cbc_p4_check( 'v1 ponovno: svi v1 aktivni, samo-v2 neaktivni; stariji katalog nije prepisao noviji cjenik (ni proizvod upisan nakon cjenika)', array( $n, $n + 200, '13.00', $late_price ), array( cbc_p4_products( $id )['active'], cbc_p4_products( $id )['all'], cbc_p4_price( $id, 'P4-000001' ), cbc_p4_price( $id, $late ) ) );
			cbc_p4_drain();
			cbc_p4_check( 'nakon kataloga cijene iz novijeg cjenika (v3), starije ne prepisuju novije', '13.00', cbc_p4_price( $id, 'P4-000001' ) );
			cbc_p4_check( 'katalog preuzet jednom kroz prekid i nastavak', 1, cbc_p4_calls( $env, 'big.csv' ) - (int) file_get_contents( $env['sbx'] . '/calls-before' ) );
		} else {
			cbc_p4_check( 'nakon fatalne greške: v2 dovršen bez duplikata', array( $n + 200, $n + 200, $n - intdiv( $n, 50 ) + 200 ), array( cbc_p4_products( $id )['all'], cbc_p4_products( $id )['skus'], cbc_p4_products( $id )['active'] ) );
			cbc_p4_drain();
		}

		cbc_p4_check( 'nema zaostalih poslova, kontrolne točke ni tablice cijena', array( array(), null, 0 ), array( $types(), cbc_p4_run_state( $id ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup}' ) ) );
		break;

	// 9, 10, 19: two suppliers due at once; one heavy job at a time; other jobs are not held up.
	case 'multi':
		foreach ( array( cbc_p4_id( 'asbis' ), $big() ) as $id ) {
			$age( $id, array( 'refreshed_at' => 700000, 'catalog_queued_at' => null, 'offers_queued_at' => null ) );
		}

		cbc_p4_check( 'dva dobavljača na redu istodobno', array( 2, array( 'catalog_refresh' => 2 ) ), array( Schedule::run(), $types() ) );
		break;

	case 'beside':
		// Another process runs one catalog now (it holds the heavy lock).
		for ( $i = 0; $i < 300 && 1 !== (int) Db::value( "SELECT COUNT(*) FROM {catalogs} WHERE status = 'loading'" ); $i++ ) {
			usleep( 100000 );
		}

		$other = cbc_p4_one( 'catalog_refresh' );
		cbc_p4_check( 'drugi katalog dok prvi radi: odmah vraćen u red (+60 s), pokušaj nije potrošen', array( 'complete', true, 1 ), array( $other['status'] ?? '', ( $other['seconds'] ?? 99 ) < 2, (int) ( cbc_p4_pending( 'catalog_refresh' )[0]['args'][1] ?? 1 ) ) );

		$t   = microtime( true );
		$ran = 0;
		add_action( 'cbc_p4_other', static function () use ( &$ran ): void { ++$ran; } );
		ActionScheduler_QueueRunner::instance()->process_action( (int) as_enqueue_async_action( 'cbc_p4_other', array(), 'cbc-p4' ), 'cbc-p4' );
		cbc_p4_check( 'drugi posao Action Schedulera (kao WooCommerceov) radi normalno dok katalog radi', array( 1, true ), array( $ran, microtime( true ) - $t < 2 ) );
		cbc_p4_info( sprintf( 'drugi katalog vraćen u red za %.2f s, drugi posao izvršen za %.2f s', $other['seconds'] ?? -1, microtime( true ) - $t ) );
		break;

	case 'multi-end':
		cbc_p4_drain();
		$asbis = cbc_p4_id( 'asbis' );
		cbc_p4_check( 'oba dobavljača osvježena, bez preostalih poslova', array( 'ready', 'ready', array() ), array( (string) cbc_p4_catalog( $asbis )['status'], (string) cbc_p4_catalog( $big() )['status'], $types() ) );
		cbc_p4_check( 'ASBIS i veliki vlastiti: broj proizvoda', array( true, $n - intdiv( $n, 50 ) + 200 ), array( cbc_p4_products( $asbis )['active'] > 5000, cbc_p4_products( $big() )['active'] ) );
		break;

	// 5, 14: disk full (simulated free space) is a retryable error: 3 attempts, 30 and 60 s apart; nothing lost.
	case 'disk':
		$id     = $big();
		$active = cbc_p4_products( $id )['active'];
		cbc_p4_call( 'POST', '/v1/connections/' . CBC_P4_BIG . '/catalog' );
		$attempts = array();
		$delays   = array();
		$holds    = array();

		// R03a: after a failed call the call itself waits too (Calls::backoff(): 30 s, 60 s … plus up to as much
		// at random), whoever starts the job. The test lets that time pass: it notes the wait and clears it.
		for ( $i = 0; $i < 5; $i++ ) {
			$hold = (int) Db::value( 'SELECT MAX(allowed_at) FROM {calls} WHERE connection_id = ?', array( $id ) ) - time();

			if ( $hold > 0 ) {
				$holds[] = array( $hold, (int) Db::value( 'SELECT MAX(failures) FROM {calls} WHERE connection_id = ?', array( $id ) ) );
				Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE connection_id = ?', array( $id ) );
			}

			$one = cbc_p4_one( 'catalog_refresh' );

			if ( null === $one ) {
				break;
			}

			$attempts[] = $one['attempt'];
			$delays[]   = $waits()[0] ?? null;
		}

		$row = cbc_p4_catalog( $id );
		cbc_p4_check( 'malo prostora na disku: tri pokušaja (30 s, 60 s), zatim greška kataloga', array( array( 1, 2, 3 ), true, 'failed', 'disk_full' ), array( $attempts, abs( (int) $delays[0] - 30 ) <= 2 && abs( (int) $delays[1] - 60 ) <= 2, (string) $row['status'], (string) $row['error'] ) );
		// The wait follows the call's own count of failures in a row (Calls::backoff(): 30 s · 2^(n-1) plus up to
		// as much again, at most 5 min of it); the count can start above 1 when earlier steps failed the same call.
		// One wait after each of the three failed attempts, the count of failures growing by one.
		$fits = 3 === count( $holds );
		foreach ( $holds as $n => [ $hold, $failures ] ) {
			$fits  = $fits && ( 0 === $n || $failures === $holds[ $n - 1 ][1] + 1 );
			$base  = min( 3600, 30 * ( 2 ** max( 0, $failures - 1 ) ) );
			$fits  = $fits && $failures > 0 && $hold >= $base - 2 && $hold <= $base + min( $base, 300 );
		}
		echo 'INFO  R03a čekanja poziva nakon neuspjeha (s/uzastopni neuspjesi): ' . implode( ', ', array_map( static fn( $h ) => $h[0] . '/' . $h[1], $holds ) ) . "\n";
		cbc_p4_check( 'R03a: poziv nakon neuspjeha čeka i sam (30 s · 2^(n−1) + slučajno, n raste za 1)', true, $fits );
		Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE connection_id = ?', array( $id ) );
		cbc_p4_check( 'neuspjelo preuzimanje: proizvodi i zadnji katalog ostaju, bez djelomičnih datoteka', array( $active, null, array() ), array( cbc_p4_products( $id )['active'], $row['writing_at'], glob( dirname( Files::path( $id, 'x' ) ) . '/*.part' ) ?: array() ) );

		$GLOBALS['cbc_p4_free'] = 1e12;
		cbc_p4_call( 'POST', '/v1/connections/' . CBC_P4_BIG . '/catalog' );
		cbc_p4_drain();
		cbc_p4_check( 'nakon oslobađanja prostora katalog ponovno spreman', array( 'ready', $active ), array( (string) cbc_p4_catalog( $id )['status'], cbc_p4_products( $id )['active'] ) );
		break;

	// 15: 2 GB on every path; archives that unpack far beyond their size.
	case 'limits':
		cbc_p4_check( 'granica 2 GB: preuzeto i najavljeno', array( 'too_big', 'too_big', null ), array( ( Size::watch( '/tmp/x' ) )( 0, Size::MAX + 1 )?->reason, ( Size::watch( '/tmp/x' ) )( Size::MAX + 1, 0 )?->reason, ( Size::watch( '/tmp/x' ) )( Size::MAX, 1 ) ) );

		$t = microtime( true );
		cbc_p4_call( 'POST', '/v1/connections', array( 'supplier' => CBC_P4_HUGE, 'credentials' => array( 'label' => 'P4 2 GB', 'mode' => 'link', 'url' => $env['feeds'] . 'huge.csv' ) ) );
		cbc_p4_drain();
		$view = (array) ( cbc_p4_call( 'GET', '/v1/connections/' . CBC_P4_HUGE )['connection'] ?? array() );
		cbc_p4_check( 'HTTP datoteka veća od 2 GB: odbijena prije preuzimanja', array( 'failed', 'Katalog prelazi 2 GB. Jedna datoteka ne može biti veća od toga.' ), array( (string) ( $view['status'] ?? '' ), (string) ( $view['message'] ?? '' ) ) );
		$left = 0;

		foreach ( glob( \ConnectByCode\Hub\Catalog\Files::own( cbc_p4_id( CBC_P4_HUGE ), '{,.}*' ), GLOB_BRACE ) ?: array() as $file ) {
			$left = max( $left, is_file( $file ) ? (int) filesize( $file ) : 0 );
		}

		cbc_p4_check( 'HTTP 2 GB: ništa veliko nije ostalo na disku (mapa te veze)', true, $left < 64 * 1048576 );
		cbc_p4_info( sprintf( 'HTTP 2 GB odbijen za %.1f s', microtime( true ) - $t ) );
		cbc_p4_call( 'DELETE', '/v1/connections/' . CBC_P4_HUGE );

		if ( $env['sftp'] > 0 ) {
			$t = microtime( true );
			$sftp = array( 'supplier' => CBC_P4_SFTP, 'credentials' => array( 'label' => 'P4 SFTP 2 GB', 'mode' => 'ftp', 'host' => 'localhost', 'port' => (string) $env['sftp'], 'user' => 'cbc-p3', 'password' => 'Sftp-P3-tajna', 'catalog_path' => '/huge.csv' ) );
			cbc_p4_call( 'POST', '/v1/connections', $sftp );
			cbc_p4_drain();
			// R13: the first key of an own SFTP server is remembered only by a repeated "Testiraj vezu" with the
			// same fingerprint within 15 min; until then no login is sent.
			$first = (array) ( cbc_p4_call( 'GET', '/v1/connections/' . CBC_P4_SFTP )['connection'] ?? array() );
			cbc_p4_check( 'SFTP prvo povezivanje: ključ poslužitelja na potvrdu, prijava nije poslana (R13)', array( 'failed', 'host_key', true ), array( (string) ( $first['status'] ?? '' ), (string) ( $first['error'] ?? '' ), str_contains( (string) ( $first['message'] ?? '' ), 'Pristupni podaci nisu poslani' ) ) );
			cbc_p4_call( 'POST', '/v1/connections', $sftp );
			cbc_p4_drain();
			$view = (array) ( cbc_p4_call( 'GET', '/v1/connections/' . CBC_P4_SFTP )['connection'] ?? array() );
			cbc_p4_check( 'SFTP datoteka veća od 2 GB: odbijena', array( 'failed', 'Katalog prelazi 2 GB. Jedna datoteka ne može biti veća od toga.' ), array( (string) ( $view['status'] ?? '' ), (string) ( $view['message'] ?? '' ) ) );
			cbc_p4_info( sprintf( 'SFTP 2 GB odbijen za %.1f s', microtime( true ) - $t ) );
			cbc_p4_call( 'DELETE', '/v1/connections/' . CBC_P4_SFTP );
		} else {
			echo "FAIL  SFTP poslužitelj nije dostupan (CBC_SFTP_PYTHON)\n";
		}

		$unpack = static function ( int $bytes, int $packed ) use ( $env ): string {
			$source = fopen( 'php://temp', 'w+b' );
			fwrite( $source, str_repeat( "\0", $bytes ) );
			rewind( $source );
			$target = $env['sbx'] . '/unpacked';

			try {
				Size::unpack( $source, $target, $packed );
			} catch ( Supplier_Error $error ) {
				return $error->reason . ( is_file( $target ) ? ' (datoteka ostala)' : '' );
			}

			$size = (int) filesize( $target );
			unlink( $target );

			return 'ok ' . $size;
		};
		cbc_p4_check( 'ZIP: omjer iznad 1100:1 odbijen i djelomična datoteka obrisana; stvaran omjer prolazi; mala arhiva bez provjere', array( 'format', 'ok 20971520', 'ok 8388608' ), array( $unpack( 20 * 1048576, 1000 ), $unpack( 20 * 1048576, 20 * 1048576 / 50 ), $unpack( 8 * 1048576, 10 ) ) );
		break;

	// 16, 17: daily housekeeping never touches a refresh under way.
	case 'tidy':
		global $wpdb;
		$id   = $big();
		$dir  = dirname( Files::path( $id, 'x' ) );
		$root = dirname( $dir );
		$old  = time() - 2 * DAY_IN_SECONDS;
		$put  = static function ( string $file, int $time ): string {
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, 'x' );
			touch( $file, $time );

			return $file;
		};
		$files = array(
			'stari .part'         => array( $put( "{$dir}/stari.xml.part", $old ), false ),
			'svjež .part'         => array( $put( "{$dir}/svjez.xml.part", time() ), true ),
			'stari .raw'          => array( $put( "{$dir}/stari.raw", $old ), false ),
			'preuzeti katalog'    => array( $put( "{$dir}/katalog-star.csv", $old ), true ),
			'privremena (2 h)'    => array( $put( "{$root}/tmp/cbcold", time() - 7200 ), false ),
			'privremena (sada)'   => array( $put( "{$root}/tmp/cbcnew", time() ), true ),
			'mapa obrisane veze'  => array( $put( "{$root}/999999/katalog.csv", time() ), false ),
		);

		update_option( 'cbc_hub_run_catalog_' . $id, array( 'print' => 'x', 'seen_at' => '', 'id' => 'x', 'done' => 5, 'from' => 0, 'slice' => 60 ), false );
		update_option( 'cbc_hub_run_catalog_999999', array( 'print' => 'x', 'seen_at' => '', 'id' => 'x', 'done' => 5, 'from' => 0, 'slice' => 60 ), false );
		Db::run( "INSERT INTO {catalog_lookup} (connection_id, name, hash, k, v) VALUES (999999, 't', UNHEX(MD5('a')), 'a', 'b'), (?, 't', UNHEX(MD5('a')), 'a', 'b')", array( $id ) );

		$event = static function ( int $days ) use ( $id ): int {
			Db::run( "INSERT INTO {events} (connection_id, event, created_at) VALUES (?, 'catalog.ok', UTC_TIMESTAMP() - INTERVAL ? DAY)", array( $id, $days ) );

			return (int) Db::value( 'SELECT MAX(id) FROM {events}' );
		};
		$e = array( 'pročitan, 2 dana' => $event( 2 ), 'pročitan, danas' => $event( 0 ), 'nepročitan, 31 dan' => $event( 31 ), 'nepročitan, 10 dana' => $event( 10 ), 'najnoviji (31 dan)' => $event( 31 ) );
		update_option( 'cbc_log_after', $e['pročitan, danas'], false );
		update_option( 'cbc_hub_tidied', 0, false );
		Schedule::run();

		$kept = array();

		foreach ( $files as $label => [ $file, $stays ] ) {
			$kept[ $label ] = is_file( $file ) === $stays;
		}

		cbc_p4_check( 'dnevno čišćenje datoteka (stari ostaci, mape obrisanih veza; aktivno ostaje)', array_fill_keys( array_keys( $files ), true ), $kept );
		cbc_p4_check( 'kontrolne točke i tablica cijena: obrisane samo za nepostojeću vezu', array( true, false, 1, 0 ), array( null !== cbc_p4_run_state( $id ), null !== cbc_p4_run_state( 999999 ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup} WHERE connection_id = ?', array( $id ) ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup} WHERE connection_id = 999999' ) ) );

		$left = array();

		foreach ( $e as $label => $event_id ) {
			$left[ $label ] = 1 === (int) Db::value( 'SELECT COUNT(*) FROM {events} WHERE id = ?', array( $event_id ) );
		}

		cbc_p4_check( 'događaji: pročitani nakon dana, nepročitani nakon 30 dana, najnoviji ostaje', array( 'pročitan, 2 dana' => false, 'pročitan, danas' => true, 'nepročitan, 31 dan' => false, 'nepročitan, 10 dana' => true, 'najnoviji (31 dan)' => true ), $left );
		cbc_p4_check( 'čišćenje jednom dnevno', true, (int) get_option( 'cbc_hub_tidied' ) > time() - 60 );

		Run::forget( $id );
		wp_delete_file( "{$dir}/svjez.xml.part" );
		wp_delete_file( "{$dir}/katalog-star.csv" );
		break;

	default:
		echo "FAIL  nepoznat korak {$step}\n";
}
