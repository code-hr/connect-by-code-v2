<?php
/**
 * Background schedule on Action Scheduler: per supplier an offer cycle (price, stock, new products;
 * often) and a content cycle (catalog content; rarely). Settings live in the supplier's rules.
 *
 * The next regular cycle counts from the cycle's last successful download from the supplier
 * (due()): each shop follows the time it connected and fetched, never shared fixed times. Local
 * work (a first import from kept files, a changed mapping, margins, categories, stock rules, a
 * manual run that did not call) moves nothing. The supplier's limits come first (Recent: its
 * min_interval after every call, failed ones too, its Retry-After, a running transfer); after a
 * stopped WP-Cron the cycle runs once, never to catch up. A failed cycle retries with backoff and
 * a little jitter; after MAX_FAILURES in a row the supplier is paused until a cycle succeeds again
 * (a manual wp cbc run).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Admin\Probe;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Scheduler {

	public const GROUP = 'connect-by-code';
	public const HOOK  = 'cbc_cycle';
	public const PRUNE = 'cbc_prune';

	/** Local reprocessing after a saved change (Cycle::refresh()). */
	public const LOCAL = 'cbc_local';
	public const KINDS = array( 'offer', 'content' );

	/** Intervals the shop may pick, in seconds. */
	public const INTERVALS = array( 600, 900, 1800, 3600, 7200, 21600, 43200, 86400, 604800 );

	/** Failures in a row before the supplier is paused. */
	public const MAX_FAILURES = 5;

	/** First retry after a failure, and the wait when the supplier is busy. */
	public const RETRY = 300;

	/** A regular cycle starting this long after its planned time ran after a gap (WP-Cron or the host stopped). */
	public const LATE = 300;

	/** At most this jitter for a late or overdue cycle, so shops on one host do not all call at once after it recovers. */
	public const RECOVERY = 300;

	/** Set on activation; the schedule is rebuilt once Action Scheduler is ready. */
	private const RESYNC = 'cbc_resync';

	/** Cycle state per supplier: kind → {failures, paused, last (done), fetched (its download), planned (at()), phase, sources, counts}. */
	private const STATE = 'cbc_cycle_';

	public static function register(): void {
		add_action( self::HOOK, array( Cycle::class, 'handle' ), 10, 4 );
		add_action( self::PRUNE, array( self::class, 'prune' ) );
		add_action( self::LOCAL, array( Cycle::class, 'local' ) );

		// A task that died: a fatal error (memory too), an exception, or a timeout (a killed process, a restart).
		foreach ( array( 'action_scheduler_unexpected_shutdown', 'action_scheduler_failed_execution', 'action_scheduler_failed_action' ) as $hook ) {
			add_action( $hook, array( Cycle::class, 'crashed' ) );
		}
		add_action(
			'action_scheduler_init',
			static function (): void {
				if ( get_option( self::RESYNC ) ) {
					delete_option( self::RESYNC );
					self::sync();
				}
			}
		);
	}

	public static function activate(): void {
		update_option( self::RESYNC, 1, false );
	}

	/**
	 * @return array{enabled: bool, offer: int, content: int} Intervals already raised to the sources' min_interval.
	 */
	public static function settings( Profile $profile ): array {
		$data = Rules::for( $profile )->data;

		return array(
			'enabled' => (bool) $data['enabled'],
			'offer'   => max( (int) $data['offer_interval'], self::minimum( $profile, 'offer' ) ),
			'content' => max( (int) $data['content_interval'], self::minimum( $profile, 'content' ) ),
		);
	}

	/**
	 * @param array $changes enabled, offer_interval, content_interval.
	 */
	public static function save_settings( Profile $profile, array $changes ): void {
		$rules       = Rules::for( $profile );
		$rules->data = array_merge( $rules->data, array_intersect_key( $changes, array_flip( array( 'enabled', 'offer_interval', 'content_interval' ) ) ) );
		$rules->save();

		self::forget( $profile->id, false );
		self::sync( $profile->id );
	}

	/**
	 * Turns the schedule on again and lifts the pause after MAX_FAILURES, so both cycles are planned.
	 */
	public static function resume( Profile $profile ): void {
		$state = self::state( $profile->id );

		foreach ( self::KINDS as $kind ) {
			$state[ $kind ]['paused']   = false;
			$state[ $kind ]['failures'] = 0;
		}

		self::save_state( $profile->id, $state );
		Alerts::clear( $profile->id, 'paused' );
		self::save_settings( $profile, array( 'enabled' => true ) );
	}

	/**
	 * Starts the queue now with Action Scheduler's own non-blocking request, instead of waiting for
	 * WP-Cron or for its once-a-minute dispatch at shutdown.
	 */
	public static function kick(): void {
		( new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler::store() ) )->maybe_dispatch();
	}

	/**
	 * Sources a cycle fetches: offer takes those that map cost, stock or in_stock; content the catalog
	 * and every other source that offer does not take (e.g. one of images only).
	 *
	 * @return array[]
	 */
	public static function sources( Profile $profile, string $kind ): array {
		$offer = static fn( $s ) => (bool) array_intersect_key( $s['fields'], array_flip( array( 'cost', 'stock', 'in_stock' ) ) );

		return array_values( array_filter( $profile->sources, static fn( $s ) => 'offer' === $kind ? $offer( $s ) : 'catalog' === $s['role'] || ! $offer( $s ) ) );
	}

	public static function minimum( Profile $profile, string $kind ): int {
		return (int) max( array_merge( array( 0 ), array_column( self::sources( $profile, $kind ), 'min_interval' ) ) );
	}

	/**
	 * The latest successful download from the supplier among the cycle's sources (Fetcher), or 0.
	 *
	 * @param string[] $except Sources left out (unless that leaves none).
	 */
	public static function fetched( Profile $profile, string $kind, array $except = array() ): int {
		$own     = (array) ( Profiles::state( $profile->id )['sources'] ?? array() );
		$sources = array_filter( self::sources( $profile, $kind ), static fn( $s ) => ! in_array( $s['id'], $except, true ) ) ?: self::sources( $profile, $kind );

		return (int) max( array_merge( array( 0 ), array_map( static fn( $s ) => (int) ( $own[ $s['id'] ]['fetched'] ?? 0 ), $sources ) ) );
	}

	/**
	 * Seconds until every source of the cycle may be called again (Recent: min_interval after the
	 * last call, failed ones too, a Retry-After, a running transfer); with $healthy only of the
	 * sources whose last read did not fail (a failed one's wait never holds the others back).
	 */
	public static function wait( Profile $profile, string $kind, bool $healthy = false ): int {
		$state   = (array) ( Profiles::state( $profile->id )['sources'] ?? array() );
		$sources = $healthy ? array_filter( self::sources( $profile, $kind ), static fn( $s ) => empty( $state[ $s['id'] ]['blocked'] ) ) : self::sources( $profile, $kind );

		return (int) max( array_merge( array( 0 ), array_map( static fn( $s ) => Recent::wait( Recent::key( $s, $profile ), (int) $s['min_interval'] ), $sources ) ) );
	}

	/**
	 * When the next regular cycle runs: exactly its interval after the download its last success was
	 * based on (else the sources' latest), never before the supplier allows a call of its healthy
	 * sources (a failed one has its own retry: partial(), failed()); overdue (no download yet, or
	 * WP-Cron stopped) it runs once soon, with a little jitter, without catching up.
	 */
	public static function due( Profile $profile, string $kind ): int {
		$now  = time();
		$last = (int) ( self::state( $profile->id )[ $kind ]['fetched'] ?? 0 ) ?: self::fetched( $profile, $kind );
		$next = $last + self::settings( $profile )[ $kind ];

		return max( $next > $now ? $next : $now + wp_rand( 0, self::RECOVERY ), $now + self::wait( $profile, $kind, true ) );
	}

	public static function state( string $supplier ): array {
		$state = get_option( self::STATE . $supplier, array() );
		$state = is_array( $state ) ? $state : array();

		foreach ( self::KINDS as $kind ) {
			$state[ $kind ] = array_merge(
				array(
					'failures' => 0,
					'paused'   => false,
					'last'     => 0,
					'fetched'  => 0,
					'planned'  => 0,
					'phase'    => '',
				),
				(array) ( $state[ $kind ] ?? array() )
			);
		}

		return $state;
	}

	public static function save_state( string $supplier, array $state ): void {
		Lock::check( true );
		update_option( self::STATE . $supplier, $state, false );
	}

	/**
	 * Schedules what is enabled and missing, unschedules what is disabled; daily pruning always.
	 */
	public static function sync( string $only = '' ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		if ( '' === $only && ! as_has_scheduled_action( self::PRUNE, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + wp_rand( HOUR_IN_SECONDS, DAY_IN_SECONDS ), DAY_IN_SECONDS, self::PRUNE, array(), self::GROUP );
		}

		foreach ( Profiles::all() as $id => $data ) {
			if ( '' !== $only && $id !== $only ) {
				continue;
			}

			$profile = Profiles::get( $id );

			if ( ! $profile ) {
				continue;
			}

			$settings = self::settings( $profile );
			$state    = self::state( $id );

			foreach ( self::KINDS as $kind ) {
				if ( ! $settings['enabled'] || $state[ $kind ]['paused'] ) {
					as_unschedule_all_actions( self::HOOK, array( $id, $kind ), self::GROUP );
				} elseif ( ! as_has_scheduled_action( self::HOOK, array( $id, $kind ), self::GROUP ) ) {
					self::at( $id, $kind, self::due( $profile, $kind ) );
				}
			}
		}
	}

	/**
	 * Puts the supplier's next cycle of this kind at $time, replacing a pending one; the planned time
	 * is kept (recover()).
	 */
	public static function at( string $supplier, string $kind, int $time ): void {
		as_unschedule_all_actions( self::HOOK, array( $supplier, $kind ), self::GROUP );
		as_schedule_single_action( $time, self::HOOK, array( $supplier, $kind ), self::GROUP );

		$state                     = self::state( $supplier );
		$state[ $kind ]['planned'] = $time;
		self::save_state( $supplier, $state );
	}

	/**
	 * A regular cycle starting long after its planned time (WP-Cron or the host stopped) does not call
	 * at once with every other shop of the host: it starts again a little later, once.
	 *
	 * @return bool Whether it was moved.
	 */
	public static function recover( string $supplier, string $kind ): bool {
		$cycle = self::state( $supplier )[ $kind ];

		if ( '' !== $cycle['phase'] || ! $cycle['planned'] || time() - (int) $cycle['planned'] <= self::LATE ) {
			return false;
		}

		$delay = wp_rand( 1, self::RECOVERY );

		/* translators: 1: cycle kind, 2: minutes late, 3: seconds */
		Log::info( $supplier, 'cycle_late', sprintf( __( 'Ciklus %1$s pokrenut je %2$d min nakon planiranog vremena (zastoj WP-Crona ili hostinga); kreće za %3$d s.', 'connect-by-code' ), $kind, ( time() - (int) $cycle['planned'] ) / 60, $delay ) );
		self::at( $supplier, $kind, time() + $delay );

		return true;
	}

	/**
	 * When the next cycle of this kind runs, or 0.
	 */
	public static function pending( string $supplier, string $kind ): int {
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( self::HOOK, array( $supplier, $kind ), self::GROUP ) : false;

		return is_int( $next ) ? $next : ( true === $next ? time() : 0 );
	}

	/**
	 * Deactivation: every job goes; settings stay.
	 */
	public static function stop(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	public static function forget( string $supplier, bool $state = true ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::KINDS as $kind ) {
				as_unschedule_all_actions( self::HOOK, array( $supplier, $kind ), self::GROUP );
			}

			as_unschedule_all_actions( self::LOCAL, array( $supplier ), self::GROUP );
		}

		if ( $state ) {
			delete_option( self::STATE . $supplier );
			Progress::finish( $supplier );
		}
	}

	/**
	 * A failed cycle: retry with backoff, or pause after MAX_FAILURES in a row ($pause: only when
	 * the supplier as such fails, not when only sources that decide no product do).
	 */
	public static function failed( Profile $profile, string $kind, string $message, bool $pause = true ): void {
		$state    = self::state( $profile->id );
		$settings = self::settings( $profile );
		$failures = ++$state[ $kind ]['failures'];
		$last     = (int) $state[ $kind ]['last'];

		$state[ $kind ]['phase'] = '';

		if ( $pause && $failures >= self::MAX_FAILURES ) {
			$state[ $kind ]['paused'] = true;

			/* translators: 1: cycle kind, 2: failures, 3: reason */
			$text = sprintf( __( 'Ciklus %1$s pauziran nakon %2$d uzastopnih grešaka (%3$s). Nastavlja se nakon uspješnog wp cbc run.', 'connect-by-code' ), $kind, $failures, $message );

			Alerts::set( $profile->id, 'paused', $text );
			Log::error( $profile->id, 'paused', $text );

			// Only this cycle: the other one keeps its own schedule.
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK, array( $profile->id, $kind ), self::GROUP );
			}
		} else {
			// A little jitter, so shops do not all call again together after the supplier's outage.
			$delay = self::retry_delay( self::minimum( $profile, $kind ), $failures, $settings[ $kind ] );
			$delay = max( $delay + wp_rand( 0, (int) min( MINUTE_IN_SECONDS, $delay / 5 ) ), self::wait( $profile, $kind ) );

			/* translators: 1: cycle kind, 2: failure number, 3: seconds, 4: reason */
			Log::warning( $profile->id, 'cycle_failed', sprintf( __( 'Ciklus %1$s nije uspio (%2$d. put zaredom), novi pokušaj za %3$d s: %4$s', 'connect-by-code' ), $kind, $failures, $delay, $message ) );
		}

		if ( $last > 0 && time() - $last > 3 * $settings[ $kind ] ) {
			/* translators: 1: cycle kind, 2: date */
			Alerts::set( $profile->id, 'stale', sprintf( __( 'Zadnji uspješan ciklus %1$s: %2$s.', 'connect-by-code' ), $kind, wp_date( 'Y-m-d H:i', $last ) ) );
		}

		self::save_state( $profile->id, $state );

		if ( isset( $delay ) && $settings['enabled'] && function_exists( 'as_schedule_single_action' ) ) {
			self::at( $profile->id, $kind, time() + $delay );
		}
	}

	/**
	 * min(max(min_interval, RETRY · 2^(failures − 1)), interval)
	 */
	public static function retry_delay( int $min_interval, int $failures, int $interval ): int {
		return (int) min( max( $min_interval, self::RETRY * 2 ** max( 0, $failures - 1 ) ), $interval );
	}

	/**
	 * A cycle that applied what its healthy sources brought while others failed (Cycle): as a
	 * success for the schedule of the healthy ones, and the failed sources are tried again with the
	 * backoff of failed cycles (never sooner than they may be called, never later than the regular
	 * cycle). The healthy sources are not called again before their own time (Cycle: fresh), and a
	 * retry never moves their time (succeeded(): the base leaves out the sources that had failed).
	 *
	 * @param string[] $failed Ids of the sources that failed.
	 */
	public static function partial( Profile $profile, string $kind, array $failed ): void {
		$tries = (int) ( self::state( $profile->id )[ $kind ]['partial']['tries'] ?? 0 ) + 1;

		self::succeeded( $profile, $kind, array( 'at' => time(), 'sources' => $failed, 'tries' => $tries ) );

		$settings = self::settings( $profile );
		$sources  = array_filter( self::sources( $profile, $kind ), static fn( $s ) => in_array( $s['id'], $failed, true ) );

		if ( ! $sources || ! $settings['enabled'] || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$delay = self::retry_delay( (int) max( array_column( $sources, 'min_interval' ) ), $tries, $settings[ $kind ] );
		$delay = $delay + wp_rand( 0, (int) min( MINUTE_IN_SECONDS, $delay / 5 ) );
		$wait  = (int) max( array_map( static fn( $s ) => Recent::wait( Recent::key( $s, $profile ), (int) $s['min_interval'] ), $sources ) );

		self::at( $profile->id, $kind, (int) min( self::due( $profile, $kind ), time() + max( $delay, $wait ) ) );
	}

	/**
	 * A cycle that succeeded, also a manual one: failures reset, pause lifted, next cycle scheduled
	 * from the download it is based on (a run that did not call keeps the schedule it had). A source
	 * that had failed (the last partial()) and is read again now does not move that base: the
	 * healthy sources keep their own time.
	 *
	 * @param array $partial Sources a partial cycle could not refresh (partial()); none: a full success.
	 */
	public static function succeeded( Profile $profile, string $kind, array $partial = array() ): void {
		$state  = self::state( $profile->id );
		$paused = $state[ $kind ]['paused'];

		$state[ $kind ] = array_merge(
			$state[ $kind ],
			array(
				'failures' => 0,
				'paused'   => false,
				'last'     => time(),
				'fetched'  => self::fetched( $profile, $kind, (array) ( $state[ $kind ]['partial']['sources'] ?? array() ) ),
				'phase'    => '',
				'partial'  => $partial,
			)
		);

		self::save_state( $profile->id, $state );

		if ( ! $state['offer']['paused'] && ! $state['content']['paused'] ) {
			Alerts::clear( $profile->id, 'paused' );
		}

		Alerts::clear( $profile->id, 'stale', 'lock_expired' );

		if ( $paused ) {
			/* translators: %s: cycle kind */
			Log::info( $profile->id, 'resumed', sprintf( __( 'Ciklus %s ponovno radi.', 'connect-by-code' ), $kind ) );
		}

		$settings = self::settings( $profile );

		if ( $settings['enabled'] && function_exists( 'as_schedule_single_action' ) ) {
			self::at( $profile->id, $kind, self::due( $profile, $kind ) );
		}
	}

	/**
	 * Daily: log retention, temp files of downloads that were never cleaned up, and certificates of
	 * wizards left halfway.
	 */
	public static function prune(): void {
		Log::prune();
		self::sweep();
		Certs::sweep( Profiles::certificates() );
	}

	/**
	 * Deletes the plugin's temp files older than a day that no job needs: a probe's files (its
	 * downloads, the part of one to go on from, its work) and a supplier's file read across tasks
	 * stay while their draft or cycle lives.
	 *
	 * @return int Files deleted.
	 */
	public static function sweep(): int {
		$deleted = 0;
		$used    = Probe::files();

		foreach ( array_keys( Profiles::all() ) as $id ) {
			$resume = (array) ( Profiles::state( (string) $id )['resume'] ?? array() );
			$used   = array_merge( $used, array_column( $resume, 'file' ), array_column( $resume, 'archive' ) );
		}

		$used = array_flip( $used );

		foreach ( array_merge( (array) glob( get_temp_dir() . 'cbc-feed*' ), (array) glob( get_temp_dir() . 'cbc-cert*' ) ) as $file ) {
			if ( is_file( $file ) && ! isset( $used[ $file ] ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
				++$deleted;
			}
		}

		return $deleted;
	}
}
