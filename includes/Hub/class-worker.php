<?php
/**
 * Runs the hub's jobs as Action Scheduler actions, with the hub's rules: three attempts (30 s, then 60 s
 * apart), a wait the job asks for does not use one up, and a connection paused beyond the plan's room stops its job at once.
 * A job that was cut off (PHP died, the action timed out) gets its next attempt, as the hub's recovery did;
 * after the last one its catalog or check shows the failure instead of waiting forever. A long job keeps
 * its action fresh, so Action Scheduler never takes it for a dead one while it still works.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Suppliers\Supplier_Error;

defined( 'ABSPATH' ) || exit;

class Worker {

	/** @var array<string, class-string> Job type => class with run( array $payload, int $attempt ). */
	private const JOBS = array(
		'connection_check' => Jobs\Connection_Check::class,
		'catalog_refresh'  => Jobs\Catalog_Refresh::class,
		'catalog_offers'   => Jobs\Catalog_Offers::class,
		'catalog_specs'    => Jobs\Catalog_Specs::class,
		'catalog_fields'   => Jobs\Catalog_Fields::class,
		'custom_identity'  => Jobs\Custom_Identity::class,
		'stock_rules'      => Jobs\Stock_Recompute::class,
	);

	/** Option set by the schema update: learn every connection's source fields from its stored files. */
	public const FIELDS_SCAN = 'cbc_hub_fields_scan';

	/** Connection of the running job. */
	private static int $connection = 0;

	/** Type of the running job, '' outside one. */
	private static string $type = '';

	/** When alive() last read the connection. */
	private static float $checked = 0.0;

	/** Action Scheduler action that runs now, and when it last told Action Scheduler it lives. */
	private static int $action = 0;

	private static float $beat = 0.0;

	/** Action Scheduler fails a running action whose last attempt is older than five minutes. */
	private const BEAT = 60;

	/** Jobs that read whole catalogs: one at a time on a site, whatever Action Scheduler runs in parallel. */
	private const HEAVY = array(
		'catalog_refresh' => Catalog\Run::CATALOG,
		'catalog_specs'   => Catalog\Run::SPECS,
	);

	public static function boot(): void {
		foreach ( array_keys( self::JOBS ) as $type ) {
			add_action(
				Queue::hook( $type ),
				static function ( $payload, $attempt = 1 ) use ( $type ): void {
					self::handle( $type, is_array( $payload ) ? $payload : array(), (int) $attempt );
				},
				10,
				2
			);
		}

		add_action( 'action_scheduler_failed_action', array( self::class, 'lost' ) );
		add_action( 'init', array( self::class, 'scan_fields' ), 20 );

		add_action( 'action_scheduler_unexpected_shutdown', array( self::class, 'lost' ) );
		add_action(
			'action_scheduler_before_execute',
			static function ( $action_id ): void {
				self::$action = (int) $action_id;
				self::$beat   = microtime( true );
			}
		);
		add_action(
			'action_scheduler_after_execute',
			static function (): void {
				self::$action = 0;
			}
		);
	}

	/**
	 * Once after an update: a local read of each connection's stored files for its source fields.
	 */
	public static function scan_fields(): void {
		if ( ! get_option( self::FIELDS_SCAN ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		delete_option( self::FIELDS_SCAN );

		foreach ( Db::lists( 'SELECT connection_id FROM {catalogs} WHERE refreshed_at IS NOT NULL' ) as [ $id ] ) {
			if ( ! Queue::pending( 'catalog_fields', array( 'connection' => (int) $id ) ) ) {
				Queue::push( 'catalog_fields', array( 'connection' => (int) $id ) );
			}
		}
	}

	/**
	 * Called during long work: stops the job when its connection may no longer call the supplier.
	 *
	 * @throws Permanent_Failure When paused beyond the plan's room.
	 */
	public static function alive(): void {
		self::beat();
		Calls::beat();

		if ( self::$connection <= 0 || microtime( true ) - self::$checked < 1 ) {
			return;
		}

		self::$checked = microtime( true );
		self::guard( self::$connection );
	}

	/**
	 * Connection of the running job, 0 outside one.
	 */
	public static function connection(): int {
		return self::$connection;
	}

	/**
	 * Type of the running job ('connection_check' is the merchant's own "Testiraj vezu"), '' outside one.
	 */
	public static function type(): string {
		return self::$type;
	}

	/**
	 * Moves the running action's last attempt to now, at most once a minute. Action Scheduler has no API for
	 * it; its own runner writes the same column when it starts the action.
	 */
	private static function beat(): void {
		global $wpdb;

		if ( self::$action <= 0 || microtime( true ) - self::$beat < self::BEAT || ! Turn::tables() ) {
			return;
		}

		self::$beat = microtime( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler's own table, one row.
		$wpdb->update(
			$wpdb->actionscheduler_actions,
			array(
				'last_attempt_gmt'   => gmdate( 'Y-m-d H:i:s' ),
				'last_attempt_local' => current_time( 'mysql' ),
			),
			array(
				'action_id' => self::$action,
				'status'    => \ActionScheduler_Store::STATUS_RUNNING,
			)
		);
	}

	/**
	 * @throws Permanent_Failure When the connection is paused beyond the plan's room (Slots::prepares()).
	 */
	public static function guard( int $connection ): void {
		$row = Connections::by_id( $connection );

		if ( self::stopped( $row ) ) {
			throw new Permanent_Failure( 'Paused.' );
		}
	}

	/**
	 * A paused connection's jobs go on (a pause only stops writes to the shop), unless the plan has no
	 * room for it: then nothing calls its supplier.
	 *
	 * @param array<string, mixed>|null $row
	 */
	private static function stopped( ?array $row ): bool {
		return null !== $row && 1 === (int) ( $row['paused'] ?? 0 ) && ! Slots::prepares( $row );
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function handle( string $type, array $payload, int $attempt ): void {
		$class = self::JOBS[ $type ];
		$id    = (int) ( $payload['connection'] ?? 0 );

		if ( $id > 0 ) {
			$row = Connections::by_id( $id );

			// Renaming rows and applying stock rules ask nothing of the supplier and hold the shop's reads: they go on regardless.
			if ( self::stopped( $row ) && ! in_array( $type, array( 'custom_identity', 'stock_rules' ), true ) ) {
				// A refresh between two slices does not go on: its mark must not hold the shop's reads.
				if ( isset( self::HEAVY[ $type ] ) ) {
					Catalog\Catalogs::halt( $id, self::HEAVY[ $type ] );
				}

				return;
			}
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some hosts forbid it; the job then runs within their limit.
		}

		$heavy = isset( self::HEAVY[ $type ] ) ? self::heavy_lock() : '';

		if ( '' !== $heavy && 1 !== (int) Db::value( 'SELECT GET_LOCK(?, 0)', array( $heavy ) ) ) {
			Queue::push( $type, $payload, 60, $attempt );

			return;
		}

		self::$connection = $id;
		self::$type       = $type;
		self::$checked    = 0.0;
		Catalog\Source_Fields::reset();

		Calls::fresh();

		try {
			( new $class() )->run( $payload, max( 1, $attempt ) );
		} catch ( Retry_Later $wait ) {
			Queue::push( $type, $payload, max( 1, $wait->seconds ), $attempt );
		} catch ( \Throwable $error ) {
			if ( ! $error instanceof Permanent_Failure && $attempt < Queue::MAX_ATTEMPTS ) {
				Queue::push( $type, $payload, Queue::retry_delay( $attempt ), $attempt + 1 );
			}

			if ( ! $error instanceof Permanent_Failure && ! $error instanceof Supplier_Error ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the hub logged failed jobs the same way.
				error_log( 'Connect by CODE. job ' . $type . ' (attempt ' . $attempt . '): ' . $error->getMessage() );
			}
		} finally {
			self::$connection = 0;
			self::$type       = '';

			if ( '' !== $heavy ) {
				Db::value( 'SELECT RELEASE_LOCK(?)', array( $heavy ) );
			}
		}
	}

	/**
	 * MySQL locks belong to the whole server, so the name carries this site's tables.
	 */
	private static function heavy_lock(): string {
		return 'cbc_hub_heavy_' . md5( DB_NAME . Db::table( 'catalogs' ) );
	}

	/**
	 * A job that never finished (Action Scheduler timed it out, or PHP died in it): the next attempt while
	 * there is one, else the failure its job would have written. Never a second copy of a waiting job.
	 *
	 * @param int $action_id Action id.
	 */
	public static function lost( $action_id ): void {
		$action = \ActionScheduler::store()->fetch_action( (int) $action_id );
		$type   = substr( (string) $action->get_hook(), strlen( Queue::hook( '' ) ) );
		$args   = $action->get_args();

		if ( ! str_starts_with( (string) $action->get_hook(), Queue::hook( '' ) ) || ! isset( self::JOBS[ $type ] ) || ! is_array( $args[0] ?? null ) ) {
			return;
		}

		$payload = $args[0];
		$attempt = (int) ( $args[1] ?? 1 );
		$id      = (int) ( $payload['connection'] ?? 0 );

		if ( Queue::pending( $type, $payload ) ) {
			return;
		}

		// A slice that wrote before it died moved the refresh on: it goes on, no attempt used.
		if ( isset( self::HEAVY[ $type ] ) && Catalog\Run::progressed( $id, self::HEAVY[ $type ] ) ) {
			Queue::push( $type, $payload, 1, $attempt );

			return;
		}

		if ( $attempt < Queue::MAX_ATTEMPTS ) {
			Queue::push( $type, $payload, Queue::retry_delay( $attempt ), $attempt + 1 );

			return;
		}

		if ( 'catalog_specs' === $type ) {
			Catalog\Run::finish( $id, Catalog\Run::SPECS );
		} elseif ( 'catalog_refresh' === $type ) {
			Jobs\Catalog_Refresh::failed( $id, 'Katalog nije preuzet zbog neočekivane greške u obradi na ovoj trgovini.', 'server_error' );
		} elseif ( 'catalog_offers' === $type ) {
			Catalog\Catalogs::offers_failed( $id, 'server_error', 'Cijene i zalihe nisu preuzete zbog neočekivane greške u obradi na ovoj trgovini.' );
		} elseif ( 'connection_check' === $type ) {
			Jobs\Connection_Check::failed( $id, (string) ( $payload['check'] ?? '' ), 'server_error', 'Provjera nije uspjela zbog neočekivane greške u obradi na ovoj trgovini.' );
		}
	}
}
