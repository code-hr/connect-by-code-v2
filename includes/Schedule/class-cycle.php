<?php
/**
 * One cycle of one supplier: fetch the cycle's sources into staging, then apply in the cycle's mode.
 * A cycle runs as a chain of tasks: each task works within its Budget, saves where it is (phase,
 * sources left, the Fetcher's resume point, the Applier's cursor) and queues the next task. A task
 * that dies (a fatal error, a killed process, a restart, a timeout) is queued again (crashed()), and
 * goes on from the same place; a read it left half written and nobody continues is undone first
 * (Fetcher::recover()). No cycle reads or applies while another read of the supplier is under way,
 * and nothing is applied before the local passes after a read are done (ready(): links, trees,
 * stock rules). A task that lost the lock (Lock_Lost) stops without writing; it is queued again.
 *
 * Every way in shares this (enter(), ready()): the scheduled and manual cycles, the local pass,
 * WP-CLI (wp cbc run, fetch, apply) and the review of products without an offer (Sweep).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Faults;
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

	/** Tasks of one cycle that died in a row before it counts as failed. */
	public const CRASHES = 3;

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

		if ( 'lost' === $result['status'] ) {
			// The job that took the lock goes on; this task saves nothing and only comes back once.
			if ( ! as_has_scheduled_action( Scheduler::HOOK, $args, Scheduler::GROUP ) ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, Scheduler::HOOK, $args, Scheduler::GROUP );
			}

			return;
		}

		self::survived( $supplier, $kind );

		if ( 'continue' === $result['status'] ) {
			as_enqueue_async_action( Scheduler::HOOK, $args, Scheduler::GROUP );
		} elseif ( 'busy' === $result['status'] ) {
			// Another task of the supplier is short: tried again in a minute, so a regular cycle keeps its time.
			$manual ? as_schedule_single_action( time() + MINUTE_IN_SECONDS, Scheduler::HOOK, $args, Scheduler::GROUP ) : Scheduler::at( $supplier, $kind, time() + MINUTE_IN_SECONDS );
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
	 * Action Scheduler: a task of ours died (a fatal error, a killed process or a restart: a timeout).
	 * It is queued again a little later and goes on from where it saved; after CRASHES in a row a
	 * cycle counts as failed (Scheduler::failed(): backoff, pause), and what it left half written
	 * is undone by the next task (Fetcher::recover()).
	 *
	 * @param int|string $action_id Action Scheduler's id.
	 */
	public static function crashed( $action_id ): void {
		$action = \ActionScheduler::store()->fetch_action( (string) $action_id );
		$hook   = $action->get_hook();

		if ( Scheduler::GROUP !== $action->get_group() || ! in_array( $hook, array( Scheduler::HOOK, Scheduler::LOCAL ), true ) ) {
			return;
		}

		$args     = $action->get_args();
		$supplier = (string) ( $args[0] ?? '' );
		$key      = Scheduler::HOOK === $hook ? (string) ( $args[1] ?? '' ) : 'local';
		$state    = Scheduler::state( $supplier );
		$tries    = (int) ( $state['crashes'][ $key ] ?? 0 ) + 1;

		$state['crashes'][ $key ] = $tries;
		Scheduler::save_state( $supplier, $state );

		if ( $tries <= self::CRASHES ) {
			if ( ! as_has_scheduled_action( $hook, $args, Scheduler::GROUP ) ) {
				as_schedule_single_action( time() + $tries * MINUTE_IN_SECONDS, $hook, $args, Scheduler::GROUP );
			}

			/* translators: 1: task, 2: number in a row */
			Log::warning( $supplier, 'task_crashed', sprintf( __( 'Zadatak %1$s prekinut je prije kraja (%2$d. put zaredom); nastavlja se za minutu od mjesta gdje je stao.', 'connect-by-code' ), $key, $tries ) );

			return;
		}

		self::survived( $supplier, $key );
		$profile = Profiles::get( $supplier );

		if ( $profile && in_array( $key, Scheduler::KINDS, true ) ) {
			/* translators: %d: tasks in a row */
			Scheduler::failed( $profile, $key, sprintf( __( 'Zadatak ciklusa prekinut je %d puta zaredom (greška PHP-a, memorija ili prekinut proces).', 'connect-by-code' ), self::CRASHES ) );
		}
	}

	/** A task of this kind ('local' too) ended normally: its count of tasks that died goes. */
	private static function survived( string $supplier, string $key ): void {
		$state = Scheduler::state( $supplier );

		if ( isset( $state['crashes'][ $key ] ) ) {
			unset( $state['crashes'][ $key ] );
			Scheduler::save_state( $supplier, $state );
		}
	}

	/**
	 * Sources whose read is under way and goes on, by who reads them: a cycle (its current source,
	 * with a cursor kept) or the queued local pass. Every other source still marked as being
	 * written died with its task (Fetcher::recover()).
	 *
	 * @return array<string, string> Cycle kind or 'local', by source id.
	 */
	private static function live( string $supplier ): array {
		$resume = (array) ( Profiles::state( $supplier )['resume'] ?? array() );
		$state  = Scheduler::state( $supplier );
		$live   = $resume && as_has_scheduled_action( Scheduler::LOCAL, array( $supplier ), Scheduler::GROUP ) ? array_fill_keys( array_keys( $resume ), 'local' ) : array();

		foreach ( Scheduler::KINDS as $kind ) {
			$current = 'fetch' === $state[ $kind ]['phase'] ? reset( $state[ $kind ]['sources'] ) : false;

			if ( false !== $current && isset( $resume[ $current ] ) ) {
				$live[ $current ] = $kind;
			}
		}

		return $live;
	}

	/**
	 * Every job that reads, applies or reviews a supplier calls this right after taking its lock:
	 * a read that died is undone first (Fetcher::recover()); while another read of the supplier goes
	 * on (a cycle's, between its tasks, or the local pass's), this job must wait: its rows are half
	 * written.
	 *
	 * @param string $who The cycle kind, 'local' (its own reads go on) or '' (WP-CLI, Sweep: waits for every read).
	 * @return string Why this job must wait, or ''.
	 */
	public static function enter( Profile $profile, string $who ): string {
		$live = self::live( $profile->id );

		if ( 'local' === $who ) {
			$live += array_fill_keys( array_keys( (array) ( Profiles::state( $profile->id )['resume'] ?? array() ) ), 'local' );
		}

		Fetcher::recover( $profile, array_keys( $live ) );
		$reading = array_keys( array_diff( $live, array( $who ) ) );

		/* translators: %s: source ids */
		return $reading ? sprintf( __( 'Izvor %s se upravo obrađuje; nastavlja se kad obrada završi.', 'connect-by-code' ), implode( ', ', $reading ) ) : '';
	}

	/**
	 * Before anything is applied to products: the local passes after a read are done (the linked
	 * sources' values and trees, Resolver; new stock rules, Restock), each marked in the database
	 * until it is done, so one a task left half way is finished from local data, never a call.
	 *
	 * @return bool Done; false: it goes on in the next task, and nothing may be applied yet.
	 */
	public static function ready( Profile $profile, Budget $budget ): bool {
		return Resolver::run( $profile, $budget ) && Restock::run( $profile->id, $budget );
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
			// Its own reads go on; one a task left half written without a cursor is undone.
			$more = '' !== self::enter( $profile, 'local' );

			if ( ! $more ) {
				$results = ( new Fetcher() )->run( $profile, '', false, array(), $budget, true );
				$more    = 'partial' === ( end( $results )['status'] ?? '' ) || ! Resolver::run( $profile, $budget );
			}
		} catch ( Lock_Lost $e ) {
			$more = true;
		} finally {
			$lock->release();
		}

		self::survived( $supplier, 'local' );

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
				'partial' => (array) ( $result['partial'] ?? array() ),
				'at'      => microtime( true ),
			);
		}

		Scheduler::save_state( $supplier, $state );
	}

	/**
	 * Does as much of the cycle as the budget allows.
	 *
	 * @param bool $manual WP-CLI: runs even when the schedule is off or paused.
	 * @return array{status: string, message: string, retry: bool, counts: array, partial?: string[]} status: continue, done, failed, busy, skipped, lost (another job took the lock: nothing saved); partial: sources not refreshed by a done cycle.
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

		$blocked = $profile ? \ConnectByCode\Migration\Gate::of( $profile->id ) : array();

		if ( $blocked ) {
			return array_merge( $out, array( 'message' => implode( ' ', $blocked ) ) );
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
			// A read that died is undone; while another read goes on (the other cycle's, the local pass), this one waits: its rows are half written.
			$reading = self::enter( $profile, $kind );

			if ( '' !== $reading ) {
				return array_merge( $out, array( 'status' => 'busy', 'message' => $reading ) );
			}

			return array_merge( $out, self::work( $profile, $kind, $budget, $manual ) );
		} catch ( Lock_Lost $e ) {
			Log::warning( $supplier, 'lock_lost', $e->getMessage() );

			return array_merge( $out, array( 'status' => 'lost', 'message' => $e->getMessage() ) );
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
			// Without a safe lock (Lock) nothing is processed: two jobs could write at once.
			'hosting'  => Lock::unsupported(),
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
	 *
	 * A source that fails does not stop the others: its last valid rows stay (Staging undo set) and
	 * the cycle applies what the others brought, as a partial cycle (Scheduler::partial(): the failed
	 * sources are tried again with backoff, the healthy ones are not called again before their time).
	 * Only when every source of the cycle failed is the cycle failed and nothing applied.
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
			// A source whose last read failed is not fresh: the retry calls it (its wait still applies).
			$fresh = $manual ? array() : array_filter( $own, static fn( $s ) => 'file' !== $sources[ $s ]['transport'] && empty( $done[ $s ]['blocked'] ) && (int) ( $done[ $s ]['fetched'] ?? 0 ) > time() - 0.9 * Scheduler::settings( $profile )[ $kind ] );
			$own   = array_values( array_diff( $own, $fresh ) );
			$local = array_merge( $local, array_values( $fresh ) );
			$cycle = array_merge(
				$cycle,
				array(
					'phase'   => 'fetch',
					'sources' => array_merge( $own, $local ),
					'local'   => $local,
					'counts'  => array(),
					'failed'  => array(),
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
				$cycle['failed'][ $source ] = (string) $result['message'];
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

		$failed = (array) ( $cycle['failed'] ?? array() );

		// A source not called now (its wait, a Retry-After) whose last read failed is still not refreshed.
		foreach ( array_intersect_key( Faults::failed( $profile ), array_flip( array_merge( $own, (array) ( $cycle['local'] ?? array() ) ) ) ) as $source => $last ) {
			$failed[ $source ] ??= (string) ( $last['error'] ?? $last['blocked'] );
		}

		// Nothing of the cycle could be read: nothing to apply, the cycle is tried again with backoff;
		// paused after MAX_FAILURES only when a source that decides the products is among them.
		if ( $failed && ! array_diff( array_merge( $own, (array) ( $cycle['local'] ?? array() ) ), array_keys( $failed ) ) ) {
			Scheduler::failed( $profile, $kind, implode( ' ', $failed ), (bool) array_intersect( Faults::identity( $profile ), array_keys( $failed ) ) );
			Faults::alert( $profile );
			Progress::finish( $id );

			return array( 'status' => 'failed', 'message' => implode( ' ', $failed ) );
		}

		// The linked sources' values and new stock rules reach the rows before they are written.
		if ( ! self::ready( $profile, $budget ) ) {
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

		Progress::finish( $id );

		if ( $failed ) {
			$names = implode( ', ', array_map( static fn( $s ) => Progress::label( $sources[ $s ] ), array_keys( $failed ) ) );

			Scheduler::partial( $profile, $kind, array_keys( $failed ) );
			// The alert names the next attempt, now that it is planned.
			Faults::alert( $profile );
			Log::warning(
				$id,
				'cycle_partial',
				/* translators: 1: cycle kind, 2: created, 3: price/stock, 4: content, 5: sources that failed */
				sprintf( __( 'Ciklus %1$s djelomično gotov: kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d. Nisu osvježeni izvori: %5$s (zadržani su njihovi posljednji valjani podaci).', 'connect-by-code' ), $kind, $counts['created'], $counts['offer'], $counts['content'], $names ),
				$counts + array( 'failed_sources' => array_keys( $failed ) )
			);

			/* translators: %s: sources that failed */
			return array( 'status' => 'done', 'counts' => $counts, 'partial' => array_keys( $failed ), 'message' => sprintf( __( 'Nisu osvježeni izvori: %s.', 'connect-by-code' ), $names ) );
		}

		Scheduler::succeeded( $profile, $kind );

		if ( $counts['failed'] ) {
			// Products that could not be written are no successful update: their rows are written again by the next cycle.
			/* translators: 1: cycle kind, 2: created, 3: price/stock, 4: content, 5: products not written */
			$message = sprintf( __( 'Ciklus %1$s gotov uz greške: kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d; %5$d proizvoda nije zapisano (razlog je u logu), pokušavaju se ponovno u sljedećem ciklusu.', 'connect-by-code' ), $kind, $counts['created'], $counts['offer'], $counts['content'], $counts['failed'] );

			Log::warning( $id, 'cycle_done', $message, $counts );

			return array( 'status' => 'done', 'counts' => $counts, 'message' => $message );
		}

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
