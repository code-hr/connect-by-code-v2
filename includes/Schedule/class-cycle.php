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
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Cycle {

	/**
	 * Action Scheduler hook. A manual run (admin "run now") carries $manual and may name the cycle
	 * that follows it ($then): a first import fetches the catalog (content) before prices (offer).
	 */
	public static function handle( string $supplier, string $kind, bool $manual = false, string $then = '' ): void {
		// A regular cycle late after a gap starts a little later (Scheduler::recover()).
		if ( ! $manual && Scheduler::recover( $supplier, $kind ) ) {
			return;
		}

		$result = self::step( $supplier, $kind, new Budget(), $manual );
		$args   = $manual ? array( $supplier, $kind, true, $then ) : array( $supplier, $kind );

		if ( 'continue' === $result['status'] ) {
			as_enqueue_async_action( Scheduler::HOOK, $args, Scheduler::GROUP );
		} elseif ( 'busy' === $result['status'] ) {
			$manual ? as_schedule_single_action( time() + MINUTE_IN_SECONDS, Scheduler::HOOK, $args, Scheduler::GROUP ) : Scheduler::at( $supplier, $kind, time() + Scheduler::RETRY );
		} elseif ( $manual ) {
			self::mark( $supplier, $kind, $result );

			if ( 'done' === $result['status'] && in_array( $then, Scheduler::KINDS, true ) ) {
				self::run_now( $supplier, $then );
			}
		} elseif ( 'skipped' === $result['status'] && $result['retry'] ) {
			// Configuration, license or currency: checked again an interval later (no call was made).
			Scheduler::at( $supplier, $kind, time() + Scheduler::settings( Profiles::get( $supplier ) )[ $kind ] );
		}
	}

	/**
	 * Queues a manual cycle now, unless one of this kind is already queued or under way.
	 *
	 * @param string $then Cycle kind to run after this one is done, or ''.
	 */
	public static function run_now( string $supplier, string $kind, string $then = '' ): bool {
		$cycle = Scheduler::state( $supplier )[ $kind ] ?? null;

		if ( null === $cycle || '' !== $cycle['phase'] || (int) ( $cycle['queued'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
			return false;
		}

		self::mark( $supplier, $kind, null );
		as_enqueue_async_action( Scheduler::HOOK, array( $supplier, $kind, true, $then ), Scheduler::GROUP );
		Scheduler::kick();

		return true;
	}

	/**
	 * After a saved change of configuration (admin): the supplier's sources it made stale are read
	 * again from their local copies and the links resolved, at once, without waiting for a fetch.
	 */
	public static function refresh( string $supplier ): void {
		$profile = Profiles::get( $supplier );

		if ( $profile && Fetcher::stale( $profile ) && ! as_has_scheduled_action( Scheduler::LOCAL, array( $supplier ), Scheduler::GROUP ) ) {
			as_enqueue_async_action( Scheduler::LOCAL, array( $supplier ), Scheduler::GROUP );
			Scheduler::kick();
		}
	}

	/**
	 * Action Scheduler hook of refresh(): never a call to the supplier, nothing applied to products,
	 * the times of fetches and the schedule stay. A cycle under way reads the stale sources itself.
	 */
	public static function local( string $supplier ): void {
		try {
			$profile = Profiles::get( $supplier );
		} catch ( \InvalidArgumentException $e ) {
			$profile = null;
		}

		if ( ! $profile ) {
			return;
		}

		$state = Scheduler::state( $supplier );

		$budget = new Budget();
		$lock   = new Lock( $supplier, (int) max( 120, 2 * $budget->seconds ) );

		if ( '' !== $state['offer']['phase'] || '' !== $state['content']['phase'] || ! $lock->acquire() ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, Scheduler::LOCAL, array( $supplier ), Scheduler::GROUP );

			return;
		}

		$budget->lock = $lock;

		try {
			$results = ( new Fetcher() )->run( $profile, '', false, array(), $budget, true );
			$more    = 'partial' === ( end( $results )['status'] ?? '' ) || ! Resolver::run( $profile, $budget );
		} finally {
			$lock->release();
		}

		if ( $more ) {
			as_enqueue_async_action( Scheduler::LOCAL, array( $supplier ), Scheduler::GROUP );
		}
	}

	/**
	 * The supplier's running or queued cycle (Progress tells how far it is).
	 *
	 * @return array{running: bool, kind: string}
	 */
	public static function progress( string $supplier ): array {
		$state = Scheduler::state( $supplier );

		foreach ( Scheduler::KINDS as $kind ) {
			if ( '' !== $state[ $kind ]['phase'] || (int) ( $state[ $kind ]['queued'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
				return array( 'running' => true, 'kind' => $kind );
			}
		}

		return array( 'running' => false, 'kind' => '' );
	}

	/**
	 * The result of the supplier's last manual run, removed so that it is shown only once.
	 *
	 * @return array{status: string, message: string, counts: array, kind: string}|array{}
	 */
	public static function take_result( string $supplier ): array {
		$state  = Scheduler::state( $supplier );
		$result = array();

		foreach ( Scheduler::KINDS as $kind ) {
			if ( ! empty( $state[ $kind ]['manual'] ) && $state[ $kind ]['manual']['at'] > ( $result['at'] ?? 0 ) ) {
				$result = $state[ $kind ]['manual'] + array( 'kind' => $kind );
			}

			unset( $state[ $kind ]['manual'] );
		}

		if ( $result ) {
			Scheduler::save_state( $supplier, $state );
		}

		return $result;
	}

	/**
	 * A manual run: queued (null) or its result, which the admin shows once (take_result).
	 */
	private static function mark( string $supplier, string $kind, ?array $result ): void {
		$state = Scheduler::state( $supplier );

		$state[ $kind ]['queued'] = null === $result ? time() : 0;

		if ( null !== $result ) {
			$state[ $kind ]['manual'] = array(
				'status'  => $result['status'],
				'message' => (string) $result['message'],
				'counts'  => (array) $result['counts'],
				'at'      => microtime( true ),
			);
		}

		Scheduler::save_state( $supplier, $state );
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
			return array_merge( $out, self::work( $profile, $kind, $budget, $manual ) );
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
	 * The cycle from where it stopped: fetch phase source by source, then apply. A regular cycle does
	 * not call a supplier's source downloaded successfully within its interval (one the other cycle
	 * shares, or a manual run just fetched): its staged rows are used, so one source is one call.
	 */
	private static function work( Profile $profile, string $kind, Budget $budget, bool $manual ): array {
		$id      = $profile->id;
		$state   = Scheduler::state( $id );
		$cycle   = &$state[ $kind ];
		$own     = array_column( Scheduler::sources( $profile, $kind ), 'id' );
		$sources = array_column( $profile->sources, null, 'id' );

		if ( '' === $cycle['phase'] ) {
			Progress::finish( $id );
			// A source of the other cycle whose mapping changed is read again too, locally (Fetcher).
			$local = array_values( array_diff( Fetcher::stale( $profile ), $own ) );
			$done  = (array) ( Profiles::state( $id )['sources'] ?? array() );
			$fresh = $manual ? array() : array_filter( $own, static fn( $s ) => 'file' !== $sources[ $s ]['transport'] && (int) ( $done[ $s ]['fetched'] ?? 0 ) > time() - 0.9 * Scheduler::settings( $profile )[ $kind ] );
			$own   = array_values( array_diff( $own, $fresh ) );
			$local = array_merge( $local, array_values( $fresh ) );
			$cycle = array_merge(
				$cycle,
				array(
					'phase'   => 'fetch',
					'sources' => array_merge( $own, $local ),
					'local'   => $local,
					'counts'  => array(),
				)
			);
		}

		Progress::start( $id, $kind, count( $cycle['sources'] ), $budget->lock );

		while ( 'fetch' === $cycle['phase'] ) {
			$source = reset( $cycle['sources'] );

			if ( false === $source ) {
				$cycle['phase'] = 'apply';
				break;
			}

			Progress::phase( 'download', 0, (int) array_search( $source, array_merge( $own, (array) ( $cycle['local'] ?? array() ) ), true ), Progress::label( $sources[ $source ] ) );

			$result = ( new Fetcher() )->run( $profile, $source, false, array(), $budget, in_array( $source, (array) ( $cycle['local'] ?? array() ), true ) )[0] ?? array( 'status' => 'ok' );

			if ( 'failed' === $result['status'] ) {
				Scheduler::save_state( $id, $state );
				Scheduler::failed( $profile, $kind, (string) $result['message'] );

				Progress::finish( $id );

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

		// The linked sources' values reach the products before they are written (Resolver).
		if ( ! Resolver::run( $profile, $budget ) ) {
			return array( 'status' => 'continue' );
		}

		$applier         = new Applier();
		$applier->mode   = $kind;
		$applier->budget = $budget;
		$result          = $applier->run( $profile );

		if ( '' !== $result['error'] ) {
			Scheduler::failed( $profile, $kind, $result['error'] );

			Progress::finish( $id );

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
		Progress::finish( $id );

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
