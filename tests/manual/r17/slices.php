<?php
/**
 * R17 (P4 finding): a host that ends PHP inside a hub transaction, and a slice that only passes records.
 * Runs only in the isolated WordPress of korak-r17.sh. Phases (argument):
 *  fatal [control]: a Db::transaction() writes, then the PHP time limit ends the process inside it; a shutdown
 *    callback at Action Scheduler's priority (10) writes what its fatal error monitor would (the action
 *    failed, the job queued again). "control" removes Db::abandon() first (the code before the fix).
 *  check [control]: the transaction's work is gone; the shutdown write stays (control: it was lost too).
 *  job [control]: the same inside a real job of the local hub, run as Action Scheduler's runner runs it (with
 *    its fatal error monitor), so Worker::lost() queues the next attempt.
 *  job-check [control]: the action failed and exactly one next attempt waits (control: the action stays in
 *    progress and nothing waits, the job is lost).
 *  handover: a refresh slice whose pass reaches record boundaries without writing anything hands over once
 *    the slice is used up (before the fix it went on until the host ended it).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Slice_Pause;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r17' );

require __DIR__ . '/../r10/lib.php';

global $wpdb;

$phase   = (string) ( $args[0] ?? '' );
$control = 'control' === ( $args[1] ?? '' );
$out     = static function ( string $label, $expected, $actual ): void {
	echo ( $expected === $actual ? 'OK    ' : 'FAIL  ' ) . $label . ': očekivano ' . wp_json_encode( $expected ) . ', dobiveno ' . wp_json_encode( $actual ) . "\n";
};

if ( 'fatal' === $phase ) {
	delete_option( 'cbc_r17_tx_work' );
	delete_option( 'cbc_r17_tx_shutdown' );
	add_action( 'shutdown', static fn () => update_option( 'cbc_r17_tx_shutdown', 'saved', false ), 10 );
	echo "SUMMARY\n";
	Db::transaction(
		static function () use ( $wpdb, $control ): void {
			Db::run( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('cbc_r17_tx_work', 'written', 'off')" );

			if ( $control ) {
				remove_action( 'shutdown', array( Db::class, 'abandon' ), 0 );
			}

			set_time_limit( 1 );

			for ( $i = 0; ; $i++ ) {
				$i = $i % 1000;
			}
		}
	);
}

if ( 'check' === $phase ) {
	wp_cache_flush();
	$out(
		$control ? 'kontrola bez Db::abandon(): upis na gašenju nestaje s transakcijom (stari kod)' : 'fatalna greška u transakciji: njezin rad poništen, upis na gašenju (Action Scheduler) ostaje',
		$control ? array( false, false ) : array( false, 'saved' ),
		array( get_option( 'cbc_r17_tx_work' ), get_option( 'cbc_r17_tx_shutdown' ) )
	);
	delete_option( 'cbc_r17_tx_work' );
	delete_option( 'cbc_r17_tx_shutdown' );
	echo "SUMMARY\n";
}

$job = array( 'connection' => 1999998 );

if ( 'job' === $phase ) {
	as_unschedule_all_actions( Queue::hook( 'catalog_offers' ), null, 'connect-by-code' );
	Queue::push( 'catalog_offers', $job );
	$action = (int) $wpdb->get_var( $wpdb->prepare( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook = %s AND status = 'pending' ORDER BY action_id DESC LIMIT 1", Queue::hook( 'catalog_offers' ) ) );
	update_option( 'cbc_r17_tx_action', $action, false );
	// Runs before the hub's own handler: the host ends PHP while the job is inside a transaction.
	add_action(
		Queue::hook( 'catalog_offers' ),
		static function () use ( $control ): void {
			Db::transaction(
				static function () use ( $control ): void {
					Db::run( 'SELECT 1' );

					if ( $control ) {
						remove_action( 'shutdown', array( Db::class, 'abandon' ), 0 );
					}

					set_time_limit( 1 );

					for ( $i = 0; ; $i++ ) {
						$i = $i % 1000;
					}
				}
			);
		},
		0
	);
	echo "SUMMARY\n";
	$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
	$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $action ) ) );
	ActionScheduler_QueueRunner::instance()->process_action( $action, 'r17' );
}

if ( 'job-check' === $phase ) {
	$action  = (int) get_option( 'cbc_r17_tx_action' );
	$status  = ActionScheduler::store()->get_status( (string) $action );
	$waiting = array();

	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT action_id, args FROM {$wpdb->actionscheduler_actions} WHERE hook = %s AND status = 'pending'", Queue::hook( 'catalog_offers' ) ), ARRAY_A ) as $row ) {
		$args      = json_decode( (string) $row['args'], true );
		$waiting[] = (int) ( $args[1] ?? 0 );
	}

	$out(
		$control ? 'kontrola bez Db::abandon(): akcija ostaje u tijeku, posao nestaje (stari kod)' : 'fatalna greška u transakciji posla: akcija neuspjela, točno jedan sljedeći pokušaj čeka (Worker::lost)',
		$control ? array( 'in-progress', array() ) : array( 'failed', array( 2 ) ),
		array( $status, $waiting )
	);
	as_unschedule_all_actions( Queue::hook( 'catalog_offers' ), null, 'connect-by-code' );
	delete_option( 'cbc_r17_tx_action' );
	echo "SUMMARY\n";
}

if ( 'handover' === $phase ) {
	$connection = 1999999;
	ini_set( 'max_execution_time', '10' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- the host's limit: slices of 5 s.
	update_option( 'cbc_hub_run_catalog_' . $connection, array( 'print' => 'r17', 'seen_at' => gmdate( 'Y-m-d H:i:s' ), 'id' => 'r17slices', 'done' => 0, 'from' => 0, 'slice' => 60, 'oldest' => time() ), false );
	Run::open( $connection, Run::CATALOG );
	Run::cursor( 'families' );
	$start  = microtime( true );
	$paused = false;
	$at     = 0;

	try {
		for ( $at = 0; microtime( true ) - $start < 20; $at++ ) {
			Run::boundary( 'families', static fn (): array => array( 'p', $at ) );
			usleep( 2000 );
		}
	} catch ( Slice_Pause $pause ) {
		$paused = true;
	}

	$seconds = microtime( true ) - $start;
	$state   = get_option( 'cbc_hub_run_catalog_' . $connection );
	$out( 'dio koji samo prolazi zapise (bez upisa) predaje nakon svog vremena, s napretkom', array( true, true, true ), array( $paused, $seconds < 7, (int) ( $state['done'] ?? 0 ) > (int) ( $state['from'] ?? 0 ) ) );
	echo sprintf( "INFO  predaja nakon %.1f s, %d zapisa\n", $seconds, $at );
	Run::close();
	Run::finish( $connection, Run::CATALOG );
	echo "SUMMARY\n";
}
