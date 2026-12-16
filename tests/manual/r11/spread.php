<?php
/**
 * R11 simulation: request times of 200, 500 and 1000 installations that use one supplier with the same
 * rhythm (prices hourly, catalog daily), each with its own seed (random, as each shop makes its own once),
 * through the plugin's Schedule::phase() and Schedule::slot(). Counted per minute and per 10 seconds over a
 * day, against the same shops all asking at the same moment (a fixed time, e.g. the full hour). No shop and
 * no supplier is asked anything; this is how the slots spread, not what a supplier can take.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Schedule;

require __DIR__ . '/lib.php';

$start = (int) ( floor( time() / 86400 ) * 86400 );
$day   = 86400;

/**
 * Times in [$start, $start + $day) at which the installations' refreshes of one kind ask.
 *
 * @param list<array{seed: string, connection: int}> $shops
 * @return list<int>
 */
$times = static function ( array $shops, string $kind, int $every ) use ( $start, $day ): array {
	$out = array();

	foreach ( $shops as $shop ) {
		update_option( 'cbc_schedule_seed', $shop['seed'], false );
		$phase = Schedule::phase( $shop['connection'], $kind, $every );

		for ( $at = Schedule::slot( $start, $every, $phase ); $at < $start + $day; $at += $every ) {
			$out[] = $at;
		}
	}

	return $out;
};

/** Largest count in one bucket of $size seconds. */
$peak = static function ( array $times, int $size ): int {
	$buckets = array_count_values( array_map( static fn ( int $t ): int => intdiv( $t, $size ), $times ) );

	return array() === $buckets ? 0 : max( $buckets );
};

$own = get_option( 'cbc_schedule_seed' );

foreach ( array( 200, 500, 1000 ) as $n ) {
	$shops = array();

	for ( $i = 0; $i < $n; $i++ ) {
		$shops[] = array(
			'seed'       => bin2hex( random_bytes( 16 ) ),
			'connection' => random_int( 1, 6 ),
		);
	}

	foreach ( array( array( 'offers', 3600, 'cijene svaki sat' ), array( 'catalog', 86400, 'katalog dnevno' ) ) as [ $kind, $every, $label ] ) {
		$all     = $times( $shops, $kind, $every );
		$mean    = count( $all ) / ( $day / 60 );
		$minute  = $peak( $all, 60 );
		$ten     = $peak( $all, 10 );
		$per_run = intdiv( count( $all ), max( 1, intdiv( $day, $every ) ) );

		printf(
			"INFO  %4d trgovina, %-16s: %5d zahtjeva/dan, prosjek %.2f/min, najviše %d u minuti i %d u 10 s (isti trenutak za sve: %d odjednom)\n",
			$n,
			$label,
			count( $all ),
			$mean,
			$minute,
			$ten,
			$per_run
		);

		r10_check( $minute < $per_run / 5, "{$n} trgovina, {$label}: najveća koncentracija u minuti daleko ispod istog trenutka", "{$minute} prema {$per_run}" );
	}

	// The same shops again: every slot is where it was (no new draw on a restart).
	r10_check( $times( array_slice( $shops, 0, 20 ), 'offers', 3600 ) === $times( array_slice( $shops, 0, 20 ), 'offers', 3600 ), "{$n} trgovina: termini isti pri ponovnom izračunu" );
}

if ( false === $own ) {
	delete_option( 'cbc_schedule_seed' );
} else {
	update_option( 'cbc_schedule_seed', $own, false );
}

r10_summary();
