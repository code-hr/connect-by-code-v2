<?php
/**
 * R11 turns between jobs, with Action Scheduler's own queue runner (as WP-Cron runs it):
 * - a price job that becomes due while a large import works starts after the import's current page, not
 *   after its whole step; the import goes on afterwards;
 * - photos (and any lower job) that waited longer than a minute run between the import's steps;
 * - a step killed with SIGKILL goes on from its cursor at once with half the time; steps that die again
 *   and again without progress fail the run instead of trying forever.
 * Steps: setup | prices | photos | kill (dies) | resume | lost
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Import\Import;

require __DIR__ . '/lib.php';

const R11_L = 'c00001111';
const R11_P = 'c00001112';
const R11_K = 'c00001113';

$step = (string) ( $args[0] ?? '' );

/** The supplier's catalog grows to $n rows; the hub reads it, the shop's change run waits in the queue. */
function r11_grow( string $supplier, string $prefix, int $n ): void {
	r10_csv( $supplier . '.csv', r11_rows( $prefix, $n ) );
	Catalogs::queue( r10_id( $supplier ) );
	r10_jobs();
}

/** Starts of actions by hook in this process. */
function r11_started( string $hook ): array {
	return array_values( array_filter( $GLOBALS['r11_ran'], static fn ( array $a ): bool => $a['hook'] === $hook ) );
}

if ( 'setup' === $step ) {
	foreach ( array( R11_L => 'L', R11_P => 'P', R11_K => 'K' ) as $supplier => $prefix ) {
		r10_csv( $supplier . '.csv', r11_rows( $prefix, 10 ) );
		$answer = r10_connect( $supplier, 'R11 ' . $prefix, $supplier . '.csv' );
		r10_check( ! isset( $answer['error'] ) && 10 === r08_linked( $supplier ), "povezan {$supplier}", (string) ( $answer['error'] ?? r08_linked( $supplier ) ) );
	}

	r10_summary();
	return;
}

if ( 'prices' === $step ) {
	r11_clear( array( Import::HOOK, 'cbc_media', 'cbc_hub_schedule' ) );
	r11_grow( R11_L, 'L', 3000 );
	r10_check( Import::busy( R11_L ), 'veliki prolaz čeka u redu (2990 novih proizvoda)' );

	// The supplier's prices change while the import writes: the price job becomes due after 200 products.
	r10_csv( R11_P . '.csv', r11_rows( 'P', 10, 5.0 ) );
	$created = 0;
	$due     = 0.0;
	add_action(
		'woocommerce_new_product',
		static function () use ( &$created, &$due ): void {
			if ( 200 === ++$created ) {
				Catalogs::queue_offers( r10_id( R11_P ) );
				$due = microtime( true );
			}

		}
	);

	$GLOBALS['r11_watch'] = R11_L;
	$t0                   = microtime( true );
	r11_runner( 3 );
	$offers = r11_started( Queue::hook( 'catalog_offers' ) );
	$steps  = r11_started( Import::HOOK );
	$wait   = array() !== $offers && $due > 0 ? $offers[0]['start'] - $due : -1;

	r10_check( $wait >= 0 && $wait < 15, 'posao cijena počinje unutar sekundi, ne nakon cijelog koraka uvoza', sprintf( '%.1f s od dospijeća, korak uvoza imao je %d s', $wait, Import::budget() ) );
	r10_check( array() !== $offers && true === $offers[0]['busy'], 'posao cijena radi usred velikog uvoza, uvoz nastavlja poslije' );
	r11_runner( 400 );
	r10_check( 3000 === r08_linked( R11_L ) && ! Import::busy( R11_L ), 'veliki uvoz dovršen', r08_linked( R11_L ) . ' proizvoda, ' . count( r11_started( Import::HOOK ) ) . ' koraka, ' . round( microtime( true ) - $t0 ) . ' s' );
	$product = r08_product( R11_P, 'P-00001' );
	r10_check( null !== $product && abs( (float) $product->get_regular_price() - 1.15 * 1.25 * 16 ) < 0.5, 'nova cijena dobavljača P upisana za vrijeme uvoza', null === $product ? '-' : $product->get_regular_price() );
	echo 'INFO  redoslijed: ' . implode( ' ', array_map( static fn ( array $a ): string => substr( $a['hook'], 4 ) . '/' . $a['priority'], array_slice( $GLOBALS['r11_ran'], 0, 8 ) ) ) . "\n";

	r10_summary();
	return;
}

if ( 'photos' === $step ) {
	r11_clear( array( Import::HOOK, 'cbc_media', 'cbc_hub_schedule' ) );
	r11_grow( R11_L, 'L', 4500 );

	// A host whose queue runner works 5 s per run (simulated): each import step outlasts its batch, so without
	// turns the import's next step (priority 10) always goes before photos (15) until the import ends.
	add_filter( 'action_scheduler_queue_runner_time_limit', static fn (): int => 5 );

	// A photo round waits: due two minutes ago (simulated), behind an import that queues its next step at once.
	global $wpdb;

	$media = as_enqueue_async_action( 'cbc_media', array(), Import::GROUP, false, 15 );
	$then  = gmdate( 'Y-m-d H:i:s', time() - 120 );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->actionscheduler_actions} SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE action_id = %d", $then, $then, $media ) );

	$GLOBALS['r11_watch'] = R11_L;
	r11_runner( 400 );
	$photos = r11_started( 'cbc_media' );
	$busy   = array() === $photos ? null : $photos[0]['busy'];
	$steps  = r11_started( Import::HOOK );
	$before = array() === $photos ? 0 : count( array_filter( $steps, static fn ( array $a ): bool => $a['start'] < $photos[0]['start'] ) );

	r10_check( array() !== $photos && true === $busy, 'fotografije rade između koraka uvoza (ne čekaju kraj uvoza)', count( $photos ) . ' krugova, prvi nakon ' . $before . ' od ' . count( $steps ) . ' koraka' );
	r10_check( 4500 === r08_linked( R11_L ) && ! Import::busy( R11_L ), 'uvoz dovršen i uz fotografije', (string) r08_linked( R11_L ) );
	$lower = array_filter( $steps, static fn ( array $a ): bool => $a['priority'] > 10 );
	echo 'INFO  koraci uvoza iza zakašnjelog posla (prioritet > 10): ' . count( $lower ) . "\n";

	r10_summary();
	return;
}

if ( 'kill' === $step ) {
	r11_clear( array( Import::HOOK, 'cbc_media', 'cbc_hub_schedule' ) );
	r11_grow( R11_K, 'K', 2000 );
	update_option( 'r11_kill_action', 0, false );

	$created = 0;
	add_action(
		'woocommerce_new_product',
		static function () use ( &$created ): void {
			if ( 700 === ++$created ) {
				$running = end( $GLOBALS['r11_ran'] );
				update_option( 'r11_kill_action', (int) $running['id'], false );
				echo "killed after 700 products\n";
				posix_kill( getmypid(), 9 );
			}
		}
	);

	r11_runner( 50 );
	echo "not killed\n";
	return;
}

if ( 'resume' === $step ) {
	$id     = (int) get_option( 'r11_kill_action' );
	$status = $id > 0 ? ActionScheduler::store()->get_status( (string) $id ) : '';
	$linked = r08_linked( R11_K );
	r10_check( $id > 0 && ActionScheduler_Store::STATUS_RUNNING === $status && Import::busy( R11_K ), 'proces ubijen usred koraka (akcija ostaje u tijeku)', "{$status}, {$linked} povezano" );

	// The dead claim holds Action Scheduler's one batch: nothing runs until it gives the action up.
	r10_check( 0 === r11_runner( 1 ), 'dok AS ne odustane od mrtve akcije, red stoji (AS-ovo ograničenje, 5 min)' );

	// Five minutes later (simulated) Action Scheduler's own cleaner gives it up; the step goes on from its cursor.
	global $wpdb;
	$then = gmdate( 'Y-m-d H:i:s', time() - 400 );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->actionscheduler_actions} SET last_attempt_gmt = %s, last_attempt_local = %s WHERE action_id = %d", $then, $then, $id ) );
	( new ActionScheduler_QueueCleaner( ActionScheduler::store() ) )->mark_failures( 300 );
	do_action( 'action_scheduler_failed_action', $id, 300 ); // The same death reported again.
	$state = Import::get( R11_K );
	r10_check( 1 === r11_pending( Import::HOOK ) && 1 === (int) $state['lost'] && (int) $state['budget'] < Import::budget(), 'izgubljeni korak odmah ponovno u redu, upola kraći, prijavljen jednom', 'proračun ' . $state['budget'] . ' s' );

	r11_runner( 400 );
	$posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'K-%'" );
	r10_check( 2000 === r08_linked( R11_K ) && 2000 === $posts && Import::DONE === Import::get( R11_K )['status'], 'nastavak bez duplikata do kraja', r08_linked( R11_K ) . ' veza, ' . $posts . ' SKU-ova' );

	r10_summary();
	return;
}

if ( 'lost' === $step ) {
	// A step that dies at the same place again and again: after three deaths without progress the run fails.
	r11_clear( array( Import::HOOK ) );
	r10_csv( R11_K . '.csv', r11_rows( 'K', 2000, 1.0 ) );
	Catalogs::queue( r10_id( R11_K ) );
	r10_jobs();
	r10_check( Import::busy( R11_K ), 'novi prolaz u redu' );

	for ( $i = 0; $i < 3; $i++ ) {
		$ids = as_get_scheduled_actions( array( 'hook' => Import::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'ids' );
		do_action( 'action_scheduler_failed_action', (int) reset( $ids ), 300 );
	}

	$state = Import::get( R11_K );
	r10_check( Import::FAILED === $state['status'] && 0 === r11_pending( Import::HOOK ), 'tri prekida bez napretka: uvoz staje s porukom, bez beskonačnog ponavljanja', (string) $state['message'] );
	$logs = r10_log( R11_K, 0 );
	r10_check( in_array( 'import.error', array_column( $logs, 'event' ), true ), 'greška zapisana u log' );

	r10_summary();
	return;
}
