<?php
/**
 * R09 interruption, in three processes: prepare (a price list for six products, the pass queued), kill
 * (the queue runs the pass and the process dies with SIGKILL after two product saves) and resume (the
 * quarter-hour check finds the stalled pass and finishes it).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;

require __DIR__ . '/lib.php';

$mode = (string) ( $args[0] ?? '' );
$ml   = r09_connection( 'microline' );
$skus = array( 'R09-010', 'R09-011', 'R09-012', 'R09-013', 'R09-014', 'R09-015' );
$want = static fn ( int $i ): float => round( ( 300.0 + $i ) * 1.15 * 1.25, 2 );

if ( 'prepare' === $mode ) {
	$offers = array();

	foreach ( $skus as $i => $sku ) {
		$offers[ $sku ] = array( 300.0 + $i, 50 + $i );
	}

	r09_prices( $ml, $offers );
	Import::offers_soon( 'microline' );
	r09_check( 1 === count( r09_pending( 'microline' ) ), 'prekid: prolaz za 6 proizvoda zakazan' );
	r09_summary();
}

if ( 'kill' === $mode ) {
	$saves = 0;

	add_action(
		'woocommerce_update_product',
		static function ( $id ) use ( &$saves ): void {
			echo 'saved ' . (int) $id . ' ' . get_post_meta( (int) $id, '_regular_price', true ) . "\n";

			if ( ++$saves >= 2 ) {
				echo "killed after 2 saves\n";
				posix_kill( getmypid(), 9 );
			}
		}
	);

	$ids = r09_pending( 'microline' );
	ActionScheduler::runner()->process_action( $ids[0], 'r09' );
	echo "not killed\n";
}

if ( 'resume' === $mode ) {
	$state  = Import::get( 'microline' );
	$before = 0;

	foreach ( $skus as $i => $sku ) {
		$before += abs( (float) r09_state( r09_product_id( 'microline', $sku ) )['price'] - $want( $i ) ) < 0.011 ? 1 : 0;
	}

	r09_check( 'running' === $state['status'] && 2 === $before, 'prekid: prolaz ostao u tijeku, 2 od 6 upisana', $state['status'] . ', upisano ' . $before );

	// The pass has not moved for longer than the import's stall limit; then the quarter-hour check runs.
	$state['updated_at'] = time() - Import::STALLED - 5;
	update_option( 'cbc_import_microline', $state, false );

	r09_count();
	Sync::run();
	r09_drain();
	$n     = r09_counted();
	$state = Import::get( 'microline' );
	$right = 0;

	foreach ( $skus as $i => $sku ) {
		$right += abs( (float) r09_state( r09_product_id( 'microline', $sku ) )['price'] - $want( $i ) ) < 0.011 ? 1 : 0;
	}

	r09_check( 'done' === $state['status'] && 6 === $right, 'nastavak: svih 6 cijena upisano, prolaz završen', $state['status'] . ', ' . $right . '/6' );
	r09_check( 4 === $n['save'], 'nastavak upisuje samo preostala 4 proizvoda', r09_counts( $n ) );
	r09_check( array() === r09_pending() && 0 === Import::offers_due( 'microline' ), 'bez dvostrukih ni zaostalih poslova' );
	r09_summary();
}
