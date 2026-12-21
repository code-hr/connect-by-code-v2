<?php
/**
 * The hub's job queue on Action Scheduler: one action per job, in the plugin's group. The payload is the
 * first argument; a retry carries its attempt as the second, as the hub's queue counted attempts.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

class Queue {

	public const MAX_ATTEMPTS = 3;

	private const RETRY_BASE = 30;

	/** Action Scheduler priority (lower runs first): a check and price and stock go before long catalog work. Turn lets waiting ones by. */
	private const PRIORITY = array(
		'connection_check' => 5,
		'catalog_offers'   => 5,
		'catalog_refresh'  => 10,
		'catalog_specs'    => 15,
		'catalog_fields'   => 20,
		'custom_identity'  => 5,
		'stock_rules'      => 5,
	);

	/** Job types that belong to one connection. */
	private const CONNECTION = array( 'connection_check', 'catalog_refresh', 'catalog_offers', 'catalog_specs', 'catalog_fields', 'custom_identity', 'stock_rules' );

	/** Hook of a job type. */
	public static function hook( string $type ): string {
		return 'cbc_hub_' . $type;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function push( string $type, array $payload = array(), int $delay = 0, int $attempt = 1 ): void {
		as_schedule_single_action( time() + max( 0, $delay ), self::hook( $type ), self::args( $payload, $attempt ), Import::GROUP, false, Turn::priority( self::PRIORITY[ $type ] ?? 10 ) );
		Turn::forget();
	}

	/**
	 * When the same job waits to run (also its next attempt), as a unix time; 0 when none waits.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function waiting( string $type, array $payload ): int {
		$next = 0;

		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$at = as_next_scheduled_action( self::hook( $type ), self::args( $payload, $attempt ), Import::GROUP );

			if ( is_int( $at ) && $at > 0 ) {
				$next = 0 === $next ? $at : min( $next, $at );
			}
		}

		return $next;
	}

	/**
	 * Whether the same job is waiting, also for its next attempt.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function pending( string $type, array $payload ): bool {
		return self::has( $type, $payload, \ActionScheduler_Store::STATUS_PENDING );
	}

	/**
	 * Whether the same job runs right now.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function running( string $type, array $payload ): bool {
		return self::has( $type, $payload, \ActionScheduler_Store::STATUS_RUNNING );
	}

	/**
	 * Seconds until the next try after this attempt failed: 30 s, then 60 s.
	 */
	public static function retry_delay( int $attempts ): int {
		return self::RETRY_BASE * ( 2 ** ( max( 1, $attempts ) - 1 ) );
	}

	/**
	 * Drops the waiting jobs of one type for a connection.
	 */
	public static function cancel( string $type, int $connection ): void {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::hook( $type ),
				'group'    => Import::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);

		foreach ( $ids as $id => $action ) {
			$args = $action->get_args();

			if ( (int) ( $args[0]['connection'] ?? 0 ) === $connection ) {
				\ActionScheduler::store()->cancel_action( (int) $id );
			}
		}
	}

	/**
	 * Drops the waiting jobs of a connection, e.g. when the shop pauses it.
	 */
	public static function stop_connection( int $connection ): void {
		foreach ( self::CONNECTION as $type ) {
			self::cancel( $type, $connection );
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return list<mixed>
	 */
	private static function args( array $payload, int $attempt ): array {
		return $attempt > 1 ? array( $payload, $attempt ) : array( $payload );
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function has( string $type, array $payload, string $status ): bool {
		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$found = as_get_scheduled_actions(
				array(
					'hook'     => self::hook( $type ),
					'args'     => self::args( $payload, $attempt ),
					'group'    => Import::GROUP,
					'status'   => $status,
					'per_page' => 1,
				),
				'ids'
			);

			if ( array() !== $found ) {
				return true;
			}
		}

		return false;
	}
}
