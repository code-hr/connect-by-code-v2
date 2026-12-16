<?php
/**
 * R11 helpers: the R08 and R10 helpers (feeds served in-process, queued jobs run in-process) in the isolated
 * WordPress of korak-r11.sh, plus a queue runner that runs Action Scheduler as a shop's cron would, and
 * moves of the hub's times into the past (simulated time: the plugin reads the clock as it is).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Settings\Settings;

define( 'CBC_SANDBOX_STEP', 'korak-r11' );

require __DIR__ . '/../r08/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => false, 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );

/** Started actions of this process, in order: hook, priority, scheduled and start time. */
$GLOBALS['r11_ran'] = array();

add_action(
	'action_scheduler_before_execute',
	static function ( $id ): void {
		$action = ActionScheduler::store()->fetch_action( (string) $id );
		$date   = $action->get_schedule()->get_date();

		$GLOBALS['r11_ran'][] = array(
			'busy'     => isset( $GLOBALS['r11_watch'] ) ? ConnectByCode\Import\Import::busy( (string) $GLOBALS['r11_watch'] ) : null,
			'id'       => (int) $id,
			'hook'     => (string) $action->get_hook(),
			'priority' => (int) $action->get_priority(),
			'due'      => null === $date ? 0 : $date->getTimestamp(),
			'start'    => microtime( true ),
		);
	}
);

/**
 * Action Scheduler's own runner, as WP-Cron would call it once a minute on a busy shop: $rounds times, each
 * with its own claim, batch size and time limit. Stops early when nothing ran.
 */
function r11_runner( int $rounds, ?callable $between = null ): int {
	$ran = 0;

	for ( $i = 0; $i < $rounds; $i++ ) {
		$done = ActionScheduler_QueueRunner::instance()->run( 'cbc-r11' );
		$ran += $done;

		if ( null !== $between ) {
			$between( $i );
		}

		if ( 0 === $done && null === $between ) {
			break;
		}
	}

	return $ran;
}

/**
 * Moves a connection's refresh times $seconds into the past, as if the shop had been away that long.
 *
 * @param list<string> $columns
 */
function r11_age( string $supplier, int $seconds, array $columns = array( 'refreshed_at', 'offers_at', 'catalog_queued_at', 'offers_queued_at', 'written_at' ) ): void {
	$sets = implode( ', ', array_map( static fn ( string $c ): string => $c . ' = IF(' . $c . ' IS NULL, NULL, ' . $c . ' - INTERVAL ' . (int) $seconds . ' SECOND)', $columns ) );

	Db::run( 'UPDATE {catalogs} SET ' . $sets . ' WHERE connection_id = ?', array( r10_id( $supplier ) ) );
}

/** Pending actions of a hook (all args), counted. */
function r11_pending( string $hook ): int {
	return count( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'ids' ) );
}

/** Every action of a hook in any status, counted (canceled and done included). */
function r11_all( string $hook ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} WHERE hook = %s", $hook ) );
}

/** Clears the plugin's waiting actions of these hooks (not the recurring check), so a scenario starts clean. */
function r11_clear( array $hooks ): void {
	foreach ( $hooks as $hook ) {
		as_unschedule_all_actions( $hook );
	}
}

/** Supplier products of a catalog of $n rows, every row in a chosen category. */
function r11_rows( string $prefix, int $n, float $add = 0.0 ): Generator {
	for ( $i = 1; $i <= $n; $i++ ) {
		yield array(
			'sifra'    => sprintf( '%s-%05d', $prefix, $i ),
			'naziv'    => 'Proizvod ' . $prefix . ' ' . $i,
			'grupa'    => 'Odabrano',
			'vpc'      => number_format( 10 + $i % 300 + $add, 2, '.', '' ),
			'kolicina' => (string) ( 5 + $i % 40 ),
		);
	}
}

/** Runs the queued actions of a hook, oldest first. */
function r11_hook( string $hook, int $guard = 400 ): int {
	$ran = 0;

	while ( $ran < $guard ) {
		$ids = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r11' );
		++$ran;
	}

	return $ran;
}
