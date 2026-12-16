<?php
/**
 * Turns between the plugin's own background jobs on Action Scheduler. Action Scheduler always takes the
 * lowest priority first, and one long action may work past its batch: a job that queues its own next step
 * (an import, a catalog slice) would keep photos and specifications waiting until it ends, and a price job
 * would wait for a whole step. Here a long job ends its step at a checkpoint when a price job is due, and
 * its next step goes behind work of the plugin that waited longer than a minute. Only the plugin's group
 * is read; Action Scheduler's own settings (batches, time limits, parallel runners) stay as they are.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

final class Turn {

	/** Price and stock, and checks: they go first and never give way. */
	public const URGENT = 5;

	/** Seconds a due job of the plugin may wait behind the next step of a longer one. */
	private const AGE = 60;

	/** A step that gives way is queued at most this low, so a waiting one never sinks forever. */
	private const LOWEST = 30;

	/** Share of the PHP memory limit at which a step ends at its next checkpoint. */
	private const MEMORY = 0.75;

	/** @var array<int, int>|null Due waiting actions of the plugin: priority => oldest due time. */
	private static ?array $waiting = null;

	private static float $read = 0.0;

	/** PHP's memory limit in bytes, read once (WordPress raises it before jobs run). */
	private static ?int $limit = null;

	/**
	 * Whether a step at $own priority should end at this checkpoint: a price job is due, or memory runs low.
	 */
	public static function pause( int $own ): bool {
		return self::spent() || self::urgent( $own );
	}

	/**
	 * Whether a more urgent job of the plugin (price and stock, a check) is due and waits.
	 */
	public static function urgent( int $own ): bool {
		if ( $own <= self::URGENT ) {
			return false;
		}

		foreach ( array_keys( self::waiting() ) as $priority ) {
			if ( $priority <= self::URGENT ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Priority of a job's next step: its own, unless a job of the plugin that would run after it has been due
	 * for more than a minute; then right behind that one, so photos, specifications and fields go on.
	 */
	public static function priority( int $own ): int {
		if ( $own <= self::URGENT ) {
			return $own;
		}

		$now  = time();
		$turn = $own;

		foreach ( self::waiting() as $priority => $since ) {
			if ( $priority >= $own && $now - $since >= self::AGE ) {
				$turn = max( $turn, min( self::LOWEST, $priority + 1 ) );
			}
		}

		return $turn;
	}

	/**
	 * Whether this process used most of the memory PHP allows it. No limit: never.
	 */
	public static function spent(): bool {
		if ( null === self::$limit ) {
			self::$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		}

		return self::$limit > 0 && memory_get_usage( true ) >= self::$limit * self::MEMORY;
	}

	/**
	 * Forgets what was read, e.g. after this process queued a job.
	 */
	public static function forget(): void {
		self::$waiting = null;
		self::$limit   = null;
	}

	/**
	 * Due actions of the plugin that wait, by priority, read at most every two seconds.
	 *
	 * @return array<int, int>
	 */
	private static function waiting(): array {
		global $wpdb;

		if ( null !== self::$waiting && microtime( true ) - self::$read < 2 ) {
			return self::$waiting;
		}

		self::$read    = microtime( true );
		self::$waiting = array();

		if ( ! self::tables() ) {
			return self::$waiting;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler's own tables, read only; no API groups by priority.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.priority, MIN(a.scheduled_date_gmt) AS due FROM {$wpdb->actionscheduler_actions} a
				JOIN {$wpdb->actionscheduler_groups} g ON g.group_id = a.group_id
				WHERE g.slug = %s AND a.status = %s AND a.scheduled_date_gmt <= %s GROUP BY a.priority",
				Import::GROUP,
				\ActionScheduler_Store::STATUS_PENDING,
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		foreach ( (array) $rows as $row ) {
			self::$waiting[ (int) $row->priority ] = (int) strtotime( $row->due . ' UTC' );
		}

		return self::$waiting;
	}

	/**
	 * Whether Action Scheduler keeps its actions in its own tables: its database store, or the hybrid store
	 * of a site whose old actions are still being moved (new actions are in the same tables).
	 */
	public static function tables(): bool {
		if ( ! class_exists( '\ActionScheduler' ) ) {
			return false;
		}

		$store = \ActionScheduler::store();

		return $store instanceof \ActionScheduler_DBStore || $store instanceof \ActionScheduler_HybridStore;
	}
}
