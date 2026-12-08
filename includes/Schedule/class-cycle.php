<?php
/**
 * One cycle of one supplier: fetch the cycle's sources into staging, then apply in the cycle's mode.
 * A cycle runs as a chain of tasks: each task works within its Budget, saves where it is (phase,
 * sources left, the Fetcher's resume point, the Applier's cursor) and queues the next task. A chain
 * broken by a crash goes on from the same place at the next scheduled run.
 *
 * Shared with WP-CLI (wp cbc run): the same steps under the same lock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Cycle {

	/**
	 * Action Scheduler hook.
	 */
	public static function handle( string $supplier, string $kind ): void {
		$result = self::step( $supplier, $kind, new Budget() );

		if ( 'continue' === $result['status'] ) {
			as_enqueue_async_action( Scheduler::HOOK, array( $supplier, $kind ), Scheduler::GROUP );
		} elseif ( 'busy' === $result['status'] ) {
			Scheduler::at( $supplier, $kind, time() + Scheduler::RETRY );
		} elseif ( 'skipped' === $result['status'] && $result['retry'] ) {
			// Configuration, license or currency: checked again at the next regular slot.
			$profile = Profiles::get( $supplier );
			Scheduler::at( $supplier, $kind, Scheduler::next( $supplier, Scheduler::settings( $profile )[ $kind ], time() ) );
		}
	}

	/**
	 * Does as much of the cycle as the budget allows.
	 *
	 * @param bool $manual WP-CLI: runs even when the schedule is off or paused.
	 * @return array{status: string, message: string, retry: bool, counts: array} status: continue, done, failed, busy, skipped.
	 */
	public static function step( string $supplier, string $kind, Budget $budget, bool $manual = false ): array {
		$out = array(
			'status'  => 'skipped',
			'message' => '',
			'retry'   => false,
			'counts'  => array(),
		);

		try {
			$profile = Profiles::get( $supplier );
		} catch ( \InvalidArgumentException $e ) {
			$profile = null;
		}

		if ( ! $profile || ! in_array( $kind, Scheduler::KINDS, true ) ) {
			Scheduler::forget( $supplier, false );

			return array_merge( $out, array( 'message' => __( 'Nepoznat dobavljač ili vrsta ciklusa.', 'connect-by-code' ) ) );
		}

		$state = Scheduler::state( $supplier );

		if ( ! $manual && ( ! Scheduler::settings( $profile )['enabled'] || $state[ $kind ]['paused'] ) ) {
			return array_merge( $out, array( 'message' => __( 'Raspored je isključen ili pauziran.', 'connect-by-code' ) ) );
		}

		$refused = self::refuse( $profile, $kind );

		if ( '' !== $refused ) {
			return array_merge( $out, array( 'message' => $refused, 'retry' => true ) );
		}

		// One cycle per supplier at a time; a manual run goes first and the other one continues later.
		$other = 'offer' === $kind ? 'content' : 'offer';
		$wait  = ! $manual && '' !== $state[ $other ]['phase'];
		$lock  = new Lock( $supplier, is_finite( $budget->seconds ) ? (int) max( 120, 2 * $budget->seconds ) : 120 );

		if ( $wait || ! $lock->acquire() ) {
			$message = $wait
				/* translators: %s: cycle kind */
				? sprintf( __( 'Ciklus %s je u tijeku.', 'connect-by-code' ), $other )
				: __( 'Dobavljač je zauzet drugim zadatkom (lock).', 'connect-by-code' );

			Log::info( $supplier, 'lock_busy', $message );

			return array_merge( $out, array( 'status' => 'busy', 'message' => $message ) );
		}

		if ( $lock->expired ) {
			$message = __( 'Prethodni zadatak prekinut je bez otpuštanja locka; posao se nastavlja.', 'connect-by-code' );

			Alerts::set( $supplier, 'lock_expired', $message );
			Log::warning( $supplier, 'lock_expired', $message );
		}

		$budget->lock = $lock;

		try {
			return array_merge( $out, self::work( $profile, $kind, $budget ) );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Why this cycle cannot run now, or ''. Sets or clears the matching alerts.
	 */
	private static function refuse( Profile $profile, string $kind ): string {
		$id     = $profile->id;
		$checks = array(
			/* translators: %s: variable names */
			'config'   => $profile->missing_vars() ? sprintf( __( 'Nedostaju vrijednosti profila: %s.', 'connect-by-code' ), implode( ', ', $profile->missing_vars() ) ) : '',
			'license'  => Profiles::licensed( $profile ),
			'currency' => Profiles::currency( $profile ),
		);

		if ( 'offer' === $kind ) {
			$data = Rules::for( $profile )->data;
			$any  = null !== Rules::for( $profile )->default_margin() || array_filter( array_column( $data['categories'], 'margin' ), 'is_numeric' ) || $data['brands'] || $data['skus'];

			$checks['no_margin'] = $any ? '' : __( 'Dobavljač nema nijednu maržu (wp cbc margin set).', 'connect-by-code' );
		}

		foreach ( $checks as $code => $message ) {
			if ( '' !== $message ) {
				Alerts::set( $id, $code, $message );
				Log::warning( $id, 'cycle_skipped', $message );

				return $message;
			}
		}

		Alerts::clear( $id, ...array_diff( array_keys( $checks ), array( 'no_margin' ) ) );

		return '';
	}

	/**
	 * The cycle from where it stopped: fetch phase source by source, then apply.
	 */
	private static function work( Profile $profile, string $kind, Budget $budget ): array {
		$id    = $profile->id;
		$state = Scheduler::state( $id );
		$cycle = &$state[ $kind ];

		if ( '' === $cycle['phase'] ) {
			$cycle = array_merge(
				$cycle,
				array(
					'phase'   => 'fetch',
					'sources' => array_column( Scheduler::sources( $profile, $kind ), 'id' ),
					'counts'  => array(),
				)
			);
		}

		while ( 'fetch' === $cycle['phase'] ) {
			$source = reset( $cycle['sources'] );

			if ( false === $source ) {
				$cycle['phase'] = 'apply';
				break;
			}

			$result = ( new Fetcher() )->run( $profile, $source, false, array(), $budget )[0] ?? array( 'status' => 'ok' );

			if ( 'failed' === $result['status'] ) {
				Scheduler::save_state( $id, $state );
				Scheduler::failed( $profile, $kind, (string) $result['message'] );

				return array( 'status' => 'failed', 'message' => (string) $result['message'] );
			}

			if ( 'partial' !== $result['status'] ) {
				array_shift( $cycle['sources'] );
			}

			if ( $budget->over() ) {
				Scheduler::save_state( $id, $state );

				return array( 'status' => 'continue' );
			}
		}

		Scheduler::save_state( $id, $state );

		$applier         = new Applier();
		$applier->mode   = $kind;
		$applier->budget = $budget;
		$result          = $applier->run( $profile );

		if ( '' !== $result['error'] ) {
			Scheduler::failed( $profile, $kind, $result['error'] );

			return array( 'status' => 'failed', 'message' => $result['error'] );
		}

		// Counts add up over the tasks of one cycle.
		$keys   = array( 'created', 'linked', 'offer', 'content', 'gone', 'failed', 'winner' );
		$counts = array();

		foreach ( $keys as $key ) {
			$counts[ $key ] = (int) ( $cycle['counts'][ $key ] ?? 0 ) + (int) $result[ $key ];
		}

		if ( ! $result['done'] ) {
			$cycle['counts'] = $counts;
			Scheduler::save_state( $id, $state );

			return array( 'status' => 'continue', 'counts' => $counts );
		}

		Scheduler::succeeded( $profile, $kind );

		Log::info(
			$id,
			'cycle_done',
			/* translators: 1: cycle kind, 2: created, 3: price/stock, 4: content */
			sprintf( __( 'Ciklus %1$s gotov: kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d.', 'connect-by-code' ), $kind, $counts['created'], $counts['offer'], $counts['content'] ),
			$counts
		);

		return array( 'status' => 'done', 'counts' => $counts );
	}
}
