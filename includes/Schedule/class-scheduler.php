<?php
/**
 * Background schedule on Action Scheduler: per supplier an offer cycle (price, stock, new products;
 * often) and a content cycle (catalog content; rarely). Settings live in the supplier's rules.
 *
 * Every shop gets its own phase per supplier (crc32 of host and supplier), so shops of one supplier
 * do not all download at the same minute. A failed cycle retries with backoff; after MAX_FAILURES
 * in a row the supplier is paused until a cycle succeeds again (a manual wp cbc run).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Scheduler {

	public const GROUP = 'connect-by-code';
	public const HOOK  = 'cbc_cycle';
	public const PRUNE = 'cbc_prune';
	public const KINDS = array( 'offer', 'content' );

	/** Intervals the shop may pick, in seconds. */
	public const INTERVALS = array( 600, 900, 1800, 3600, 7200, 21600, 43200, 86400, 604800 );

	/** Failures in a row before the supplier is paused. */
	public const MAX_FAILURES = 5;

	/** First retry after a failure, and the wait when the supplier is busy. */
	public const RETRY = 300;

	/** Set on activation; the schedule is rebuilt once Action Scheduler is ready. */
	private const RESYNC = 'cbc_resync';

	/** Cycle state per supplier: kind → {failures, paused, last, phase, sources, counts}. */
	private const STATE = 'cbc_cycle_';

	public static function register(): void {
		add_action( self::HOOK, array( Cycle::class, 'handle' ), 10, 4 );
		add_action( self::PRUNE, array( self::class, 'prune' ) );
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
	 * The shop's stable phase for a supplier, in seconds within the interval (at most an hour).
	 */
	public static function jitter( string $host, string $supplier, int $interval ): int {
		return (int) ( crc32( $host . '|' . $supplier ) % max( 1, min( $interval, HOUR_IN_SECONDS ) ) );
	}

	/**
	 * The next slot after $now on the supplier's phase, plus up to a minute of noise.
	 */
	public static function next( string $supplier, int $interval, int $now ): int {
		$phase = self::jitter( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $supplier, $interval );
		$slot  = $now - ( ( $now - $phase ) % $interval ) + $interval;

		return $slot + wp_rand( 0, 60 );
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
					'phase'    => '',
				),
				(array) ( $state[ $kind ] ?? array() )
			);
		}

		return $state;
	}

	public static function save_state( string $supplier, array $state ): void {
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
			as_schedule_recurring_action( self::next( 'prune', DAY_IN_SECONDS, time() ), DAY_IN_SECONDS, self::PRUNE, array(), self::GROUP );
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
					self::at( $id, $kind, self::next( $id, $settings[ $kind ], time() ) );
				}
			}
		}
	}

	/**
	 * Puts the supplier's next cycle of this kind at $time, replacing a pending one.
	 */
	public static function at( string $supplier, string $kind, int $time ): void {
		as_unschedule_all_actions( self::HOOK, array( $supplier, $kind ), self::GROUP );
		as_schedule_single_action( $time, self::HOOK, array( $supplier, $kind ), self::GROUP );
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
		}

		if ( $state ) {
			delete_option( self::STATE . $supplier );
			Progress::finish( $supplier );
		}
	}

	/**
	 * A failed cycle: retry with backoff, or pause after MAX_FAILURES in a row.
	 */
	public static function failed( Profile $profile, string $kind, string $message ): void {
		$state    = self::state( $profile->id );
		$settings = self::settings( $profile );
		$failures = ++$state[ $kind ]['failures'];
		$last     = (int) $state[ $kind ]['last'];

		$state[ $kind ]['phase'] = '';

		if ( $failures >= self::MAX_FAILURES ) {
			$state[ $kind ]['paused'] = true;

			/* translators: 1: cycle kind, 2: failures, 3: reason */
			$text = sprintf( __( 'Ciklus %1$s pauziran nakon %2$d uzastopnih grešaka (%3$s). Nastavlja se nakon uspješnog wp cbc run.', 'connect-by-code' ), $kind, $failures, $message );

			Alerts::set( $profile->id, 'paused', $text );
			Log::error( $profile->id, 'paused', $text );
			self::forget( $profile->id, false );
		} else {
			$delay = self::retry_delay( self::minimum( $profile, $kind ), $failures, $settings[ $kind ] );

			/* translators: 1: cycle kind, 2: failure number, 3: seconds, 4: reason */
			Log::warning( $profile->id, 'cycle_failed', sprintf( __( 'Ciklus %1$s nije uspio (%2$d. put zaredom), novi pokušaj za %3$d s: %4$s', 'connect-by-code' ), $kind, $failures, $delay, $message ) );

			if ( $settings['enabled'] && function_exists( 'as_schedule_single_action' ) ) {
				self::at( $profile->id, $kind, time() + $delay );
			}
		}

		if ( $last > 0 && time() - $last > 3 * $settings[ $kind ] ) {
			/* translators: 1: cycle kind, 2: date */
			Alerts::set( $profile->id, 'stale', sprintf( __( 'Zadnji uspješan ciklus %1$s: %2$s.', 'connect-by-code' ), $kind, wp_date( 'Y-m-d H:i', $last ) ) );
		}

		self::save_state( $profile->id, $state );
	}

	/**
	 * min(max(min_interval, RETRY · 2^(failures − 1)), interval)
	 */
	public static function retry_delay( int $min_interval, int $failures, int $interval ): int {
		return (int) min( max( $min_interval, self::RETRY * 2 ** max( 0, $failures - 1 ) ), $interval );
	}

	/**
	 * A cycle that succeeded, also a manual one: failures reset, pause lifted, next cycle scheduled.
	 */
	public static function succeeded( Profile $profile, string $kind ): void {
		$state  = self::state( $profile->id );
		$paused = $state[ $kind ]['paused'];

		$state[ $kind ] = array_merge(
			$state[ $kind ],
			array(
				'failures' => 0,
				'paused'   => false,
				'last'     => time(),
				'phase'    => '',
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
			self::at( $profile->id, $kind, self::next( $profile->id, $settings[ $kind ], time() ) );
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
	 * Deletes the plugin's temp files older than a day.
	 *
	 * @return int Files deleted.
	 */
	public static function sweep(): int {
		$deleted = 0;

		foreach ( array_merge( (array) glob( get_temp_dir() . 'cbc-feed*' ), (array) glob( get_temp_dir() . 'cbc-utf8*' ), (array) glob( get_temp_dir() . 'cbc-cert*' ) ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $file );
				++$deleted;
			}
		}

		return $deleted;
	}
}
