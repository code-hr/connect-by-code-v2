<?php
/**
 * korak-r12: 200, 500 and 1000 installations with 5-10 suppliers each, in simulated time (10 s steps),
 * against the real trigger (its SQL on the sandbox MySQL, its Guard with a stub resolver) and the shops'
 * real R11 slots (Schedule::phase/slot with a seed per shop). HTTP is a stub that answers like a shop.
 * Shops: 50 % without visits or cron (only the trigger runs them), 35 % with a hosting cron every 5
 * minutes and 15 % every 15 minutes (70 % of crons on round minutes, as most hostings set them), 25 shops
 * per outgoing IP. The supplier pool has 12 suppliers; the most used one is used by about 70 % of shops.
 * A request time here is when a job starts, not a measured supplier capacity.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Central\Guard;
use ConnectByCode\Central\Signer;
use ConnectByCode\Central\Transport;
use ConnectByCode\Central\Trigger;
use ConnectByCode\Hub\Schedule;

require __DIR__ . '/lib.php';

const SIM_STEP  = 10;
const SIM_HOURS = 3;

/** Answers like shops: accepted, unless the shop's hosting is down. */
final class Sim_Transport extends Transport {
	/** @var array<string, bool> */
	public array $down = array();
	/** @var list<string> */
	public array $woken = array();

	public function send( array $requests ): array {
		$out = array();

		foreach ( array_keys( $requests ) as $install ) {
			if ( isset( $this->down[ $install ] ) ) {
				$out[ $install ] = array( 'code' => 0, 'body' => '', 'retry' => 0, 'error' => 'net', 'ms' => 5000 );
				continue;
			}

			$this->woken[]   = $install;
			$out[ $install ] = array( 'code' => 202, 'body' => '{"ok":true,"accepted":true}', 'retry' => 0, 'error' => '', 'ms' => 120 );
		}

		return $out;
	}
}

function sim_pct( array $values, float $p ): int {
	if ( array() === $values ) {
		return 0;
	}

	sort( $values );

	return (int) $values[ min( count( $values ) - 1, (int) floor( $p * ( count( $values ) - 1 ) ) ) ];
}

/** Largest count in one bucket of $size seconds. */
function sim_peak( array $times, int $size ): int {
	$buckets = array();

	foreach ( $times as $t ) {
		$key             = intdiv( $t, $size );
		$buckets[ $key ] = ( $buckets[ $key ] ?? 0 ) + 1;
	}

	return array() === $buckets ? 0 : max( $buckets );
}

/**
 * One simulation. $scenario: '' | 'supplier' (the most used supplier answers 503 for 15 min) | 'hosting'
 * (300 shops' hosting down 2 h, back at once) | 'central' (no trigger for 30 min).
 *
 * @return array<string, mixed>
 */
function sim_run( int $n, string $scenario = '', int $period = SIM_STEP ): array {
	mt_srand( 1200 + $n );
	r12_sql( 'DELETE FROM wake_sites' );

	$t0        = (int) ( ceil( time() / 3600 ) * 3600 ) + 7200;
	$end       = $t0 + SIM_HOURS * 3600;
	$shops     = array();
	$keys      = array();
	$own_seed  = get_option( 'cbc_schedule_seed' );
	$transport = new Sim_Transport();
	$licenses  = static function ( string $host ) use ( &$keys ): array {
		return isset( $keys[ $host ] ) ? array( $keys[ $host ] ) : array();
	};
	$trigger   = new Trigger( new ConnectByCode\Central\Pdo_Store( ConnectByCode\Central\db() ), $licenses, new Signer( 'dev', base64_decode( (string) getenv( 'CBC_WAKE_SECRET' ) ) ), new Guard( static fn(): array => array( '8.8.8.8' ) ), $transport );

	for ( $i = 0; $i < $n; $i++ ) {
		$install = substr( hash( 'sha256', "sim-$n-$i" ), 0, 32 );
		$host    = "s$i.sim-cbc.hr";
		$roll    = mt_rand( 0, 99 );
		$type    = $roll < 50 ? 'none' : ( $roll < 85 ? 300 : 900 );
		$cron    = 'none' === $type ? 0 : ( mt_rand( 0, 99 ) < 70 ? 0 : mt_rand( 0, intdiv( $type, SIM_STEP ) - 1 ) * SIM_STEP );
		$k       = mt_rand( 5, 10 );
		$pool    = range( 1, 11 );
		shuffle( $pool );
		$supply  = array_merge( mt_rand( 0, 99 ) < 70 ? array( 0 ) : array(), $pool );
		$conns   = array();

		update_option( 'cbc_schedule_seed', bin2hex( random_bytes( 16 ) ), false );

		for ( $c = 1; $c <= $k; $c++ ) {
			$conn = array( 'supplier' => $supply[ $c - 1 ], 'return' => Schedule::phase( $c, 'return', 300 ) );

			foreach ( array( 'offers' => 3600, 'catalog' => 86400 ) as $kind => $every ) {
				// Steady state: every connection's next slot is ahead (no backlog from before the simulation).
				$phase         = Schedule::phase( $c, $kind, $every );
				$conn[ $kind ] = array( 'every' => $every, 'phase' => $phase, 'next' => Schedule::slot( $t0, $every, $phase ) );
			}

			$conns[ $c ] = $conn;
		}

		$keys[ $host ]     = array( 'id' => $i + 1, 'key' => 'CC-SIM-' . str_pad( (string) $i, 8, '0', STR_PAD_LEFT ) );
		$shops[ $install ] = array( 'host' => $host, 'type' => $type, 'cron' => $cron, 'ip' => intdiv( $i, 25 ), 'conns' => $conns, 'sent' => -1, 'active' => 0, 'beat' => true, 'down' => false, 'retry' => array() );
		r12_sql( "INSERT INTO wake_sites (install_id, license_id, host, ref, state, wake_at, created_at, ok_at) VALUES (?, ?, ?, ?, 'active', ?, ?, ?)", array( $install, $i + 1, $host, str_repeat( 'a', 64 ), Trigger::NEVER, $t0, $t0 ) );
	}

	update_option( 'cbc_schedule_seed', $own_seed, false );

	// When the shop is next due: its first slot.
	$next = static function ( array $shop ): int {
		$at = PHP_INT_MAX;

		foreach ( $shop['conns'] as $conn ) {
			foreach ( array( 'offers', 'catalog' ) as $kind ) {
				$at = min( $at, $conn[ $kind ]['next'] );
			}
		}

		return $at;
	};

	$requests  = array();
	$delays    = array( 'none' => array(), 'cron' => array(), 'known' => array() );
	$wakes     = array();
	$wake_cron = 0;
	$beats     = 0;
	$tick_sql  = array();
	$tick_ms   = array();
	$beat_sql  = 0;
	$mem       = memory_get_usage();
	$returned  = $t0 + 9000;

	// One shop runs what is due at $t (a cron run or a wake): one request per due connection.
	$run = static function ( string $install, int $t ) use ( &$shops, &$requests, &$delays, $scenario, $t0 ): void {
		$shop = &$shops[ $install ];

		foreach ( $shop['conns'] as $c => &$conn ) {
			foreach ( array( 'offers', 'catalog' ) as $kind ) {
				$slot = &$conn[ $kind ];

				if ( $slot['next'] > $t ) {
					continue;
				}

				$due = $slot['next'];


				$fail = 'supplier' === $scenario && 0 === $conn['supplier'] && $t >= $t0 + 7200 && $t < $t0 + 8100;

				$requests[] = array( 't' => $t, 's' => $conn['supplier'], 'ip' => $shop['ip'] );

				if ( $fail ) {
					// Action Scheduler retries a failed job after 30 and 60 s, then the next slot.
					$attempt = ( $shop['retry'][ "$c$kind" ]['n'] ?? 0 ) + 1;

					if ( $attempt < 3 ) {
						$shop['retry'][ "$c$kind" ] = array( 'n' => $attempt, 'at' => $t + 30 * 2 ** ( $attempt - 1 ) );
						$slot['next']               = $t + 30 * 2 ** ( $attempt - 1 );
						continue;
					}
				}

				unset( $shop['retry'][ "$c$kind" ] );
				$delays[ 'none' === $shop['type'] ? 'none' : 'cron' ][] = $t - $due;

				if ( 'none' === $shop['type'] && $shop['active'] > 0 ) {
					$delays['known'][] = $t - $due;
				}

				$slot['next'] = Schedule::slot( $t + intdiv( $slot['every'], 4 ), $slot['every'], $slot['phase'] );
			}
		}

		$shop['active'] = $t;
		$shop['beat']   = true;
	};

	for ( $t = $t0; $t < $end; $t += SIM_STEP ) {
		$central_up = ! ( 'central' === $scenario && $t >= $t0 + 3600 && $t < $t0 + 5400 );

		foreach ( $shops as $install => $shop ) {
			$down = 'hosting' === $scenario && $shop['ip'] < 12 && $t >= $returned - 7200 && $t < $returned;

			if ( $down ) {
				$transport->down[ $install ] = true;
				continue;
			}

			unset( $transport->down[ $install ] );

			// The hosting cron runs Action Scheduler: everything due runs now.
			if ( 'none' !== $shop['type'] && 0 === ( $t - $shop['cron'] ) % $shop['type'] && $next( $shop ) <= $t ) {
				$run( $install, $t );
			}
		}

		if ( $central_up && 0 === ( $t - $t0 ) % $period ) {
			$transport->woken = array();
			$before           = $trigger->queries;
			$stats            = $trigger->tick( $t );
			$tick_sql[]       = $trigger->queries - $before;
			$tick_ms[]        = $stats['ms'];

			foreach ( $transport->woken as $install ) {
				$wakes[] = $t;
				$wake_cron += 'none' === $shops[ $install ]['type'] ? 0 : 1;
				$run( $install, $t );
				$shops[ $install ]['beat'] = true;
			}
		}

		// Reports: when the next due time moved (as Beat::maybe) or after a run.
		foreach ( $shops as $install => &$shop ) {
			if ( ! $shop['beat'] || isset( $transport->down[ $install ] ) ) {
				continue;
			}

			$due = $next( $shop );

			if ( abs( $due - $shop['sent'] ) < 60 && $shop['active'] !== $t ) {
				$shop['beat'] = false;
				continue;
			}

			if ( ! $central_up ) {
				continue;
			}

			$body = array( 'v' => 1, 'install' => $install, 'host' => $shop['host'], 'path' => '', 'route' => 'pretty', 'plugin' => '2.1.0', 'ref' => str_repeat( 'a', 64 ), 'next' => $due, 'late' => 0, 'active_at' => $shop['active'], 'success_at' => $shop['active'], 'woken_at' => 0, 'ran' => 0, 'error' => '', 'ts' => $t );
			$mac  = hash_hmac( 'sha256', "cbc-beat-v1\n" . wp_json_encode( $body ), $keys[ $shop['host'] ]['key'] );

			$before = $trigger->queries;
			[ $code ] = $trigger->beat( (string) wp_json_encode( $body + array( 'mac' => $mac ) ), $t );
			$beat_sql += $trigger->queries - $before;

			if ( 200 === $code ) {
				++$beats;
				$shop['sent'] = $due;
				$shop['beat'] = false;
			}
		}

		unset( $shop );
	}

	$all     = array_column( $requests, 't' );
	$popular = array_column( array_filter( $requests, static fn( $r ) => 0 === $r['s'] ), 't' );
	$per_ip  = array();

	foreach ( $requests as $r ) {
		$per_ip[ $r['ip'] ][] = $r['t'];
	}

	$scale = 24 / SIM_HOURS;
	$after = static fn( array $times, int $from, int $to ) => array_values( array_filter( $times, static fn( $t ) => $t >= $from && $t < $to ) );

	return array(
		'shops'         => $n,
		'connections'   => array_sum( array_map( static fn( $s ) => count( $s['conns'] ), $shops ) ),
		'users0'        => count( array_filter( $shops, static fn( $s ) => in_array( 0, array_column( $s['conns'], 'supplier' ), true ) ) ),
		'wakes_day'     => (int) round( count( $wakes ) * $scale ),
		'wakes_cron'    => (int) round( $wake_cron * $scale ),
		'wake_min'      => sim_peak( $wakes, 60 ),
		'wake_10s'      => sim_peak( $wakes, 10 ),
		'beats_day'     => (int) round( $beats * $scale ),
		'none_p50'      => sim_pct( $delays['none'], 0.5 ),
		'none_p95'      => sim_pct( $delays['none'], 0.95 ),
		'none_p99'      => sim_pct( $delays['none'], 0.99 ),
		'cron_p95'      => sim_pct( $delays['cron'], 0.95 ),
		'known_p95'     => sim_pct( $delays['known'], 0.95 ),
		'req_day'       => (int) round( count( $all ) * $scale ),
		'req_min'       => sim_peak( $all, 60 ),
		'req_10s'       => sim_peak( $all, 10 ),
		'pop_min'       => sim_peak( $popular, 60 ),
		'pop_10s'       => sim_peak( $popular, 10 ),
		'ip_min'        => array() === $per_ip ? 0 : max( array_map( static fn( $t ) => sim_peak( $t, 60 ), $per_ip ) ),
		'tick_sql_avg'  => round( array_sum( $tick_sql ) / max( 1, count( $tick_sql ) ), 1 ),
		'tick_sql_max'  => max( $tick_sql ?: array( 0 ) ),
		'tick_ms_max'   => max( $tick_ms ?: array( 0 ) ),
		'beat_sql'      => round( $beat_sql / max( 1, $beats ), 1 ),
		'mem_mb'        => round( ( memory_get_peak_usage() - $mem ) / 1048576, 1 ),
		'retry_pop'     => 'supplier' === $scenario ? count( $after( $popular, $t0 + 7200, $t0 + 8100 ) ) : 0,
		'pop_10s_back'  => 'supplier' === $scenario ? sim_peak( $after( $popular, $t0 + 8100, $t0 + 8700 ), 10 ) : ( 'hosting' === $scenario ? sim_peak( $after( $popular, $returned, $returned + 900 ), 10 ) : 0 ),
		'wake_min_back' => 'central' === $scenario ? sim_peak( $after( $wakes, $t0 + 5400, $t0 + 6000 ), 60 ) : 0,
		'wake_10s_back' => 'central' === $scenario ? sim_peak( $after( $wakes, $t0 + 5400, $t0 + 6000 ), 10 ) : 0,
	);
}

$out = array();

foreach ( array( 200, 500, 1000 ) as $n ) {
	$started = microtime( true );
	$r       = sim_run( $n );
	$out[]   = $r;
	r12_info( sprintf( '%4d trgovina, %d veza (%d trgovina s najčešćim dobavljačem): buđenja %d/dan (%d trgovinama s cronom), najviše %d/min i %d/10 s; prijave %d/dan', $n, $r['connections'], $r['users0'], $r['wakes_day'], $r['wakes_cron'], $r['wake_min'], $r['wake_10s'], $r['beats_day'] ) );
	r12_info( sprintf( '      kašnjenje početka bez crona: p50 %d s, p95 %d s, p99 %d s (uključuje prvo buđenje nove trgovine, prag %d s); poznata trgovina p95 %d s; s cronom p95 %d s', $r['none_p50'], $r['none_p95'], $r['none_p99'], Trigger::FIRST, $r['known_p95'], $r['cron_p95'] ) );
	r12_info( sprintf( '      početci poslova: %d/dan, najviše %d/min i %d/10 s; najčešći dobavljač %d/min i %d/10 s; ista IP adresa (25 trgovina) najviše %d/min', $r['req_day'], $r['req_min'], $r['req_10s'], $r['pop_min'], $r['pop_10s'], $r['ip_min'] ) );
	r12_info( sprintf( '      okidač: SQL po prolazu prosjek %s, najviše %d; najdulji prolaz %d ms; SQL po prijavi %s; memorija +%s MB; simulacija %.0f s', $r['tick_sql_avg'], $r['tick_sql_max'], $r['tick_ms_max'], $r['beat_sql'], $r['mem_mb'], microtime( true ) - $started ) );
	r12_check( $r['tick_sql_max'] <= 2 + 2 * Trigger::BATCH && $r['tick_ms_max'] < 2000, $n . ': prolaz okidača ograničen (indeksirani upit, najviše ' . Trigger::BATCH . ' po prolazu)' );
	r12_check( $r['none_p99'] <= Trigger::FIRST + Trigger::OFFSET + 2 * SIM_STEP, $n . ': trgovine bez crona kreću unutar roka + 6 min (p99)', $r['none_p99'] . ' s' );
	r12_check( $r['known_p95'] <= 120, $n . ': poznata trgovina bez crona kreće unutar 120 s (p95)', $r['known_p95'] . ' s' );
	r12_check( $r['wakes_cron'] < $r['wakes_day'] / 4, $n . ': trgovine s cronom rijetko trebaju buđenje', $r['wakes_cron'] . ' od ' . $r['wakes_day'] );
}

// A system cron once a minute without the 10 s loop in bin/tick.php (a host that stops long processes).
$minute = sim_run( 1000, '', 60 );
// Not enough: one pass takes 50 and 1000 shops need up to ~90 a minute, so the wakes queue up. The
// production cron starts bin/tick.php every minute and it runs a pass every 10 s.
r12_info( sprintf( 'samo jedan prolaz u minuti (1000, bez petlje od 10 s): poznata trgovina p95 %d s, buđenja najviše %d/min (granica %d po prolazu): nedovoljno, potrebna petlja od 10 s', $minute['known_p95'], $minute['wake_min'], Trigger::BATCH ) );

$supplier = sim_run( 1000, 'supplier' );
r12_info( sprintf( 'kvar najčešćeg dobavljača 15 min (1000): %d početaka za vrijeme kvara (s ponovnim pokušajima), nakon povratka najviše %d/10 s (inače %d/10 s)', $supplier['retry_pop'], $supplier['pop_10s_back'], $out[2]['pop_10s'] ) );
// Retries wait for the shop's next runner: with crons on round minutes they meet there. No avalanche: far
// below the shops that use the supplier, at most three times the usual peak.
r12_check( $supplier['pop_10s_back'] <= 3 * $out[2]['pop_10s'] && $supplier['pop_10s_back'] < $out[2]['users0'] / 5, 'povratak dobavljača bez lavine (najviše 3 × uobičajeni vrh)', $supplier['pop_10s_back'] . ' / ' . $out[2]['pop_10s'] );

$hosting = sim_run( 1000, 'hosting' );
r12_info( sprintf( 'povratak 300 trgovina (12 hostinga) nakon 2 h: najčešći dobavljač najviše %d/10 s (inače %d/10 s); propušteni termini spojeni u jedan posao po vezi', $hosting['pop_10s_back'], $out[2]['pop_10s'] ) );
r12_check( $hosting['pop_10s_back'] <= 300, 'povratak hostinga: najviše jedan posao po vezi, bez nadoknade propuštenih (najviše 300 trgovina)', (string) $hosting['pop_10s_back'] );

$central = sim_run( 1000, 'central' );
r12_info( sprintf( 'okidač nedostupan 30 min (1000): nakon povratka najviše %d buđenja/min i %d/10 s (granica %d po prolazu)', $central['wake_min_back'], $central['wake_10s_back'], Trigger::BATCH ) );
r12_check( $central['wake_10s_back'] <= Trigger::BATCH, 'povratak okidača bez lavine (najviše ' . Trigger::BATCH . ' po prolazu)' );

r12_sql( 'DELETE FROM wake_sites' );
r12_summary();
