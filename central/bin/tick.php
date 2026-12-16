<?php
/**
 * The trigger, from the system cron each minute: a tick every 10 seconds for 50 seconds (--once: one
 * tick). A second run while one works does nothing (lock); a run killed half-way leaves its claims,
 * which expire after Trigger::CLAIM seconds.
 *
 * @package ConnectByCode
 */

require dirname( __DIR__ ) . '/src/bootstrap.php';

$trigger = ConnectByCode\Central\trigger();
$lock    = $trigger->all( "SELECT GET_LOCK('cbc_wake_tick', 0) AS l" )[0]['l'] ?? 0;

if ( 1 !== (int) $lock ) {
	echo json_encode( array( 'busy' => true ) ), "\n";
	exit( 0 );
}

$start = time();

do {
	echo json_encode( $trigger->tick( time() ) + array( 'queries' => $trigger->queries ) ), "\n";

	if ( in_array( '--once', $argv, true ) ) {
		break;
	}

	sleep( max( 0, 10 - ( ( time() - $start ) % 10 ) ) );
} while ( time() - $start < 50 );
