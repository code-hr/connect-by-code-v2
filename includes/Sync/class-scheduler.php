<?php
/**
 * Action Scheduler wiring for catalog / price jobs.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\License\License_Service;
use ConnectByCode\Plugin;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

class Scheduler {

	public const HOOK_START   = 'cbc_sync_start';
	public const HOOK_SPECS   = 'cbc_sync_specs';
	public const HOOK_PREPARE = 'cbc_sync_prepare';
	public const HOOK_BATCH   = 'cbc_sync_batch';
	public const GROUP        = 'connect-by-code';

	public static function register(): void {
		add_action( self::HOOK_START, array( self::class, 'handle_start' ), 10, 3 );
		add_action( self::HOOK_SPECS, array( self::class, 'handle_specs' ), 10, 2 );
		add_action( self::HOOK_PREPARE, array( self::class, 'handle_prepare' ), 10, 2 );
		add_action( self::HOOK_BATCH, array( self::class, 'handle_batch' ), 10, 2 );
		add_filter( 'action_scheduler_queue_runner_time_limit', array( self::class, 'time_limit' ) );
		add_action( 'init', array( self::class, 'ensure_schedules' ), 20 );
	}

	public static function available(): bool {
		return function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_recurring_action' );
	}

	/**
	 * @param mixed $seconds
	 * @return int
	 */
	public static function time_limit( $seconds ) {
		return max( (int) $seconds, 600 );
	}

	public static function handle_start( $supplier_id, $type = 'catalog', $force = false ): void {
		$supplier_id = (int) $supplier_id;
		$type        = 'prices' === $type ? 'prices' : 'catalog';
		$row         = Plugin::instance()->repository()->get( $supplier_id );

		if ( ! $row ) {
			return;
		}

		Runner::recover_stuck( $row, $type );
		$row = Plugin::instance()->repository()->get( $supplier_id ) ?: $row;

		$status = (string) ( Runner::state( $row, $type )['status'] ?? 'idle' );

		if ( in_array( $status, array( 'downloading', 'specs', 'preparing', 'running' ), true ) ) {
			return;
		}

		if ( Runner::prices_need_catalog_error( $row, $type ) ) {
			return;
		}

		if ( Runner::catalog_needs_categories_error( $row, $type ) ) {
			return;
		}

		$busy = Runner::sibling_busy_error( $row, $type );

		if ( $busy ) {
			self::schedule_retry( $supplier_id, $type, (bool) $force );

			return;
		}

		if ( ! self::has_lock( $supplier_id, $type ) && ! self::acquire_lock( $supplier_id, $type, $row ) ) {
			return;
		}

		$result = Runner::start( $supplier_id, $type, (bool) $force );

		if ( is_wp_error( $result ) ) {
			if ( in_array( $result->get_error_code(), array( 'cbc_license_none', 'cbc_license_expired' ), true ) ) {
				Runner::halt( $row, $type, $result->get_error_message() );
			}

			return;
		}

		if ( 'specs' === ( $result['status'] ?? '' ) ) {
			self::enqueue_specs( $supplier_id, $type );
		}

		if ( 'preparing' === ( $result['status'] ?? '' ) ) {
			self::enqueue_prepare( $supplier_id, $type );
		}

		if ( 'running' === ( $result['status'] ?? '' ) ) {
			self::enqueue_batch( $supplier_id, $type );
		}
	}

	public static function handle_specs( $supplier_id, $type = 'catalog' ): void {
		$supplier_id = (int) $supplier_id;
		$type        = 'prices' === $type ? 'prices' : 'catalog';
		$result      = Runner::fetch_specs( $supplier_id, $type );

		if ( is_wp_error( $result ) ) {
			return;
		}

		if ( 'specs' === ( $result['status'] ?? '' ) ) {
			self::enqueue_specs( $supplier_id, $type );
		}

		if ( 'preparing' === ( $result['status'] ?? '' ) ) {
			self::enqueue_prepare( $supplier_id, $type );
		}
	}

	public static function handle_prepare( $supplier_id, $type = 'catalog' ): void {
		$supplier_id = (int) $supplier_id;
		$type        = 'prices' === $type ? 'prices' : 'catalog';
		$result      = Runner::prepare( $supplier_id, $type );

		if ( is_wp_error( $result ) ) {
			return;
		}

		if ( 'running' === ( $result['status'] ?? '' ) ) {
			self::enqueue_batch( $supplier_id, $type );
		}
	}

	public static function handle_batch( $supplier_id, $type = 'catalog' ): void {
		$supplier_id = (int) $supplier_id;
		$type        = 'prices' === $type ? 'prices' : 'catalog';
		$result      = Runner::batch( $supplier_id, $type );

		if ( is_wp_error( $result ) ) {
			return;
		}

		if ( 'running' === ( $result['status'] ?? '' ) ) {
			self::enqueue_batch( $supplier_id, $type );
		}
	}

	/**
	 * Queue a manual or first-run job.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function enqueue( int $supplier_id, string $type, bool $force = false ) {
		$type = 'prices' === $type ? 'prices' : 'catalog';
		$row  = Plugin::instance()->repository()->get( $supplier_id );

		if ( ! $row ) {
			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		License_Service::refresh_for_sync();
		$block = License_Service::sync_block();

		if ( is_wp_error( $block ) ) {
			return $block;
		}

		Runner::recover_stuck( $row, $type );
		$row = Plugin::instance()->repository()->get( $supplier_id ) ?: $row;

		if ( ! $force && ! Wizard_Controller::is_enabled( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() ) ) {
			return new \WP_Error( 'cbc_sync_paused', __( 'Dobavljač je pauziran.', 'connect-by-code' ) );
		}

		if ( Runner::is_running( $row, $type ) ) {
			return new \WP_Error(
				'cbc_sync_busy',
				'prices' === $type
					? __( 'Cijene se već sinkroniziraju.', 'connect-by-code' )
					: __( 'Katalog se već sinkronizira.', 'connect-by-code' )
			);
		}

		$need_catalog = Runner::prices_need_catalog_error( $row, $type );

		if ( $need_catalog ) {
			return $need_catalog;
		}

		$need_categories = Runner::catalog_needs_categories_error( $row, $type );

		if ( $need_categories ) {
			return $need_categories;
		}

		$busy = Runner::sibling_busy_error( $row, $type );

		if ( $busy ) {
			return $busy;
		}

		if ( ! self::acquire_lock( $supplier_id, $type, $row ) ) {
			return new \WP_Error(
				'cbc_sync_busy',
				'prices' === $type
					? __( 'Cijene se već sinkroniziraju.', 'connect-by-code' )
					: __( 'Katalog se već sinkronizira.', 'connect-by-code' )
			);
		}

		self::cancel_job( $supplier_id, $type );

		Runner::mark_queued( $row, $type );

		if ( self::available() ) {
			as_enqueue_async_action(
				self::HOOK_START,
				array( $supplier_id, $type, $force ),
				self::GROUP
			);

			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}

			return Runner::public_state( Plugin::instance()->repository()->get( $supplier_id ) ?: $row, $type );
		}

		return Runner::start( $supplier_id, $type, $force );
	}

	public static function enqueue_specs( int $supplier_id, string $type ): void {
		if ( self::available() ) {
			as_enqueue_async_action(
				self::HOOK_SPECS,
				array( $supplier_id, $type ),
				self::GROUP
			);
		}
	}

	public static function enqueue_prepare( int $supplier_id, string $type ): void {
		if ( self::available() ) {
			as_enqueue_async_action(
				self::HOOK_PREPARE,
				array( $supplier_id, $type ),
				self::GROUP
			);
		}
	}

	public static function enqueue_batch( int $supplier_id, string $type ): void {
		if ( self::available() ) {
			as_enqueue_async_action(
				self::HOOK_BATCH,
				array( $supplier_id, $type ),
				self::GROUP
			);
		}
	}

	/**
	 * Recurring schedule after save_sync / boot.
	 */
	public static function sync_supplier( int $supplier_id ): void {
		$row = Plugin::instance()->repository()->get( $supplier_id );

		if ( ! $row ) {
			return;
		}

		$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
		$enabled  = Wizard_Controller::is_enabled( $settings );

		self::unschedule( $supplier_id );

		if ( ! $enabled || ! self::available() ) {
			return;
		}

		foreach ( array( 'catalog', 'prices' ) as $type ) {
			if ( 'prices' === $type && ! Runner::prices_ready( $row ) ) {
				continue;
			}

			self::schedule_type( $supplier_id, $type, $settings );
		}
	}

	/**
	 * After a successful job: next auto run is now + interval.
	 */
	public static function bump_schedule( int $supplier_id, string $type ): void {
		if ( ! self::available() ) {
			return;
		}

		$row = Plugin::instance()->repository()->get( $supplier_id );

		if ( ! $row ) {
			return;
		}

		$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );

		if ( ! Wizard_Controller::is_enabled( $settings ) ) {
			return;
		}

		$type = 'prices' === $type ? 'prices' : 'catalog';

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_START, array( $supplier_id, $type, false ), self::GROUP );
		}

		self::schedule_type( $supplier_id, $type, $settings );

		if ( 'catalog' === $type ) {
			$fresh = Plugin::instance()->repository()->get( $supplier_id ) ?: $row;

			if ( Runner::prices_ready( $fresh ) && self::next_scheduled( $supplier_id, 'prices' ) < 1 ) {
				self::schedule_type( $supplier_id, 'prices', $settings );
			}
		}
	}

	public static function unschedule( int $supplier_id ): void {
		if ( ! self::available() ) {
			return;
		}

		foreach ( array( 'catalog', 'prices' ) as $type ) {
			self::cancel_job( $supplier_id, $type );

			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_START, array( $supplier_id, $type, false ), self::GROUP );
				as_unschedule_all_actions( self::HOOK_START, array( $supplier_id, $type, true ), self::GROUP );
				as_unschedule_all_actions( self::HOOK_START, array( $supplier_id, $type ), self::GROUP );
			}
		}
	}

	/**
	 * Drop in-flight work only. Recurring HOOK_START (force=false) stays.
	 */
	public static function cancel_job( int $supplier_id, string $type ): void {
		if ( ! self::available() ) {
			return;
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_BATCH, array( $supplier_id, $type ), self::GROUP );
			as_unschedule_all_actions( self::HOOK_PREPARE, array( $supplier_id, $type ), self::GROUP );
			as_unschedule_all_actions( self::HOOK_SPECS, array( $supplier_id, $type ), self::GROUP );
			as_unschedule_all_actions( self::HOOK_START, array( $supplier_id, $type, true ), self::GROUP );
		}
	}

	public static function ensure_schedules(): void {
		if ( ! self::available() || ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) ) {
			return;
		}

		self::reschedule_hourly_prices();

		if ( get_transient( 'cbc_sync_schedules' ) ) {
			return;
		}

		set_transient( 'cbc_sync_schedules', 1, 5 * MINUTE_IN_SECONDS );

		foreach ( Plugin::instance()->repository()->all() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id < 1 || Wizard_Controller::is_wizard_incomplete( $row ) ) {
				continue;
			}

			$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );

			if ( ! Wizard_Controller::is_enabled( $settings ) ) {
				continue;
			}

			foreach ( array( 'catalog', 'prices' ) as $type ) {
				if ( 'prices' === $type && ! Runner::prices_ready( $row ) ) {
					continue;
				}

				if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( self::HOOK_START, array( $id, $type, false ), self::GROUP ) ) {
					continue;
				}

				self::schedule_type( $id, $type, $settings );
			}
		}
	}

	/**
	 * One-shot: rebuild recurring jobs so "svaki sat" becomes 70 minutes.
	 */
	private static function reschedule_hourly_prices(): void {
		if ( get_option( 'cbc_sync_interval_70' ) ) {
			return;
		}

		foreach ( Plugin::instance()->repository()->all() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id < 1 || Wizard_Controller::is_wizard_incomplete( $row ) ) {
				continue;
			}

			$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );

			if ( ! Wizard_Controller::is_enabled( $settings ) ) {
				continue;
			}

			foreach ( array( 'catalog', 'prices' ) as $type ) {
				if ( 'prices' === $type && ! Runner::prices_ready( $row ) ) {
					continue;
				}

				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( self::HOOK_START, array( $id, $type, false ), self::GROUP );
				}

				self::schedule_type( $id, $type, $settings );
			}
		}

		update_option( 'cbc_sync_interval_70', 1, false );
		delete_option( 'cbc_sync_quotas' );
	}

	public static function next_scheduled( int $supplier_id, string $type ): int {
		if ( $supplier_id < 1 || ! self::available() || ! function_exists( 'as_next_scheduled_action' ) ) {
			return 0;
		}

		$type = 'prices' === $type ? 'prices' : 'catalog';
		$ts   = as_next_scheduled_action( self::HOOK_START, array( $supplier_id, $type, false ), self::GROUP );

		return is_numeric( $ts ) && (int) $ts > 0 ? (int) $ts : 0;
	}

	public static function acquire_lock( int $supplier_id, string $type, ?array $row = null ): bool {
		$key = self::lock_key( $supplier_id, $type );

		if ( get_transient( $key ) ) {
			if ( is_array( $row ) && Runner::is_running( $row, $type ) ) {
				return false;
			}

			delete_transient( $key );
		}

		set_transient( $key, time(), 30 * MINUTE_IN_SECONDS );

		return true;
	}

	public static function has_lock( int $supplier_id, string $type ): bool {
		return (bool) get_transient( self::lock_key( $supplier_id, $type ) );
	}

	public static function refresh_lock( int $supplier_id, string $type ): void {
		set_transient( self::lock_key( $supplier_id, $type ), time(), 30 * MINUTE_IN_SECONDS );
	}

	public static function release_lock( int $supplier_id, string $type ): void {
		delete_transient( self::lock_key( $supplier_id, $type ) );
	}

	public static function interval_seconds( string $key, string $type ): int {
		$key = Wizard_Controller::sanitize_sync_interval( $key, $type );

		$map = array(
			'1h'   => HOUR_IN_SECONDS + 10 * MINUTE_IN_SECONDS,
			'2h'   => 2 * HOUR_IN_SECONDS,
			'4d'   => 6 * HOUR_IN_SECONDS,
			'1d'   => DAY_IN_SECONDS,
			'2d'   => 12 * HOUR_IN_SECONDS,
			'week' => WEEK_IN_SECONDS,
		);

		return $map[ $key ] ?? ( 'prices' === $type ? 2 * HOUR_IN_SECONDS : DAY_IN_SECONDS );
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private static function schedule_type( int $supplier_id, string $type, array $settings ): void {
		if ( ! self::available() ) {
			return;
		}

		$type = 'prices' === $type ? 'prices' : 'catalog';
		$key  = 'prices' === $type ? (string) ( $settings['sync_prices'] ?? '' ) : (string) ( $settings['sync_catalog'] ?? '' );
		$sec  = self::interval_seconds( $key, $type );

		as_schedule_recurring_action(
			time() + $sec,
			$sec,
			self::HOOK_START,
			array( $supplier_id, $type, false ),
			self::GROUP
		);
	}

	private static function schedule_retry( int $supplier_id, string $type, bool $force ): void {
		if ( ! self::available() || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$key = 'cbc_sync_retry_' . $supplier_id . '_' . $type;

		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, 6 * MINUTE_IN_SECONDS );

		as_schedule_single_action(
			time() + 5 * MINUTE_IN_SECONDS,
			self::HOOK_START,
			array( $supplier_id, $type, $force ),
			self::GROUP
		);
	}

	private static function lock_key( int $supplier_id, string $type ): string {
		return 'cbc_sync_lock_' . $supplier_id . '_' . $type;
	}
}
