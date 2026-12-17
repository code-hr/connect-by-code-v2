<?php
/**
 * Refreshes per connection on the shop's schedule: the full catalog, and price and stock in between.
 * Each refresh has fixed slots: its interval, shifted by a phase that belongs to this installation,
 * connection and kind of refresh (a random seed kept in the database), so shops that chose the same
 * interval do not ask a supplier at the same moment, and the slot stays where it was across restarts,
 * late runs and manual refreshes. The next slot is at least a quarter of an interval after the last
 * refresh, so missed slots (a shop without visits for hours) give one refresh, never one per slot, and a
 * manual refresh moves the next one by at most that quarter.
 * One Action Scheduler action waits for the next slot, and the shop's quarter-hour check (Sync) runs
 * the same check, so a lost action costs at most that. The supplier's own access limits (Calls) still
 * decide inside each job when it may ask; that wait is the job's next action, not a moved slot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Lookup;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Schedule {

	public const HOOK = 'cbc_hub_schedule';

	/** The check never runs more often than the hub's. */
	private const SOON = 60;

	/** Housekeeping once a day: old events, files of killed processes. */
	private const TIDY = 'cbc_hub_tidied';

	/** Random seed of this installation's phases, made once. */
	private const SEED = 'cbc_schedule_seed';

	/** The largest delay of a refresh behind its slot in the last day: unix time and seconds. */
	private const LATE = 'cbc_schedule_late';

	/** A refresh queued later than this after its slot counts as late. */
	private const LATE_AFTER = 120;

	/** The next slot is at least this part of an interval (1/GAP) after the last refresh. */
	private const GAP = 4;

	/** Seconds between full refreshes a shop may choose: twice a day, daily, weekly. */
	public const CATALOG = array( 43200, 86400, 604800 );

	/** Seconds between price and stock refreshes: hourly, every two hours, four times a day. */
	public const OFFERS = array( 3600, 7200, 21600 );

	/**
	 * Last and next refresh of a connection, as unix times, and what the next one waits for.
	 * next_* is the slot (0: none while the connection is not set up); a job that was queued and waits for
	 * the supplier's limit, a retry or a slice shows when it goes on (resume_*), with the job's own message.
	 *
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	public static function view( array $connection ): array {
		$id  = (int) $connection['id'];
		$row = Db::row(
			'SELECT status, message, ' . sprintf( Db::UNIX, 'refreshed_at' ) . ' AS refreshed, ' . sprintf( Db::UNIX, 'offers_at' ) . ' AS offers,
				' . sprintf( Db::UNIX, 'catalog_queued_at' ) . ' AS catalog_queued, ' . sprintf( Db::UNIX, 'offers_queued_at' ) . ' AS offers_queued
			FROM {catalogs} WHERE connection_id = ?',
			array( $id )
		) ?? array();

		$set   = null !== $connection['configured_at'];
		$times = self::times( $row, (int) $connection['catalog_every'], (int) $connection['offers_every'], $id );
		$job   = array( 'connection' => $id );

		return array(
			'catalog_every'  => (int) $connection['catalog_every'],
			'offers_every'   => (int) $connection['offers_every'],
			'catalog_at'     => (int) ( $row['refreshed'] ?? 0 ),
			'offers_at'      => max( (int) ( $row['offers'] ?? 0 ), (int) ( $row['refreshed'] ?? 0 ) ),
			'next_catalog'   => $set ? $times[0] : 0,
			'next_offers'    => $set ? $times[1] : 0,
			'resume_catalog' => Queue::waiting( 'catalog_refresh', $job ),
			'resume_offers'  => Queue::waiting( 'catalog_offers', $job ),
			'waits'          => self::waits( $connection, $row ),
		);
	}

	/**
	 * Why the connection's next refresh does not run on its slot: '' when nothing holds it.
	 *
	 * @param array<string, mixed> $connection
	 * @param array<string, mixed> $row
	 */
	private static function waits( array $connection, array $row ): string {
		if ( null === $connection['configured_at'] || 'connected' !== ( $connection['status'] ?? '' ) ) {
			return 'setup';
		}

		if ( ! License::is_active() ) {
			return 'license';
		}

		if ( ! Slots::prepares( $connection ) ) {
			return 1 === (int) ( $connection['paused'] ?? 0 ) ? 'paused' : 'plan';
		}

		return Catalogs::WAITING === ( $row['status'] ?? '' ) ? 'supplier' : '';
	}

	/**
	 * When any refresh of this shop is next due (0: none), and the largest delay behind a slot in the last day.
	 * What a trigger from outside needs to decide when to wake the shop (R12); nothing else leaves the shop.
	 *
	 * @return array{next: int, late: int}
	 */
	public static function due(): array {
		$late = get_option( self::LATE, array() );
		$next = as_next_scheduled_action( self::HOOK, array(), Import::GROUP );

		return array(
			'next' => is_int( $next ) ? $next : 0,
			'late' => is_array( $late ) && (int) ( $late['at'] ?? 0 ) > time() - DAY_IN_SECONDS ? (int) ( $late['seconds'] ?? 0 ) : 0,
		);
	}

	/**
	 * Runs what is due now, as a visit would: the check queues due refreshes, and Action Scheduler runs
	 * due actions within its own limits. The entry point a trigger from outside calls (R12); nothing calls
	 * it from outside yet.
	 *
	 * @return int Jobs queued.
	 */
	public static function wake(): int {
		$queued = self::run();

		if ( class_exists( '\ActionScheduler_QueueRunner' ) ) {
			\ActionScheduler_QueueRunner::instance()->run( 'Connect wake' );
		}

		return $queued;
	}

	public static function save( int $connection, int $catalog_every, int $offers_every ): void {
		Db::run(
			'UPDATE {connections} SET catalog_every = ?, offers_every = ? WHERE id = ?',
			array( $catalog_every, $offers_every, $connection )
		);

		self::soon();
	}

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( Sync::HOOK, array( self::class, 'run' ), 5 );
	}

	/**
	 * Queues the refreshes that are due, and waits for the next one. One process at a time does this.
	 *
	 * @return int Jobs queued.
	 */
	public static function run(): int {
		$lock = 'cbc_hub_schedule_' . md5( DB_NAME . Db::table( 'connections' ) );

		if ( 1 !== (int) Db::value( 'SELECT GET_LOCK(?, 0)', array( $lock ) ) ) {
			return 0;
		}

		try {
			$queued = 0;
			$next   = 0;

			if ( License::is_active() ) {
				Connections::heal();

				[ $queued, $next ] = self::queue_due();
			}

			self::plan( $next );
			self::tidy();

			return $queued;
		} finally {
			Db::value( 'SELECT RELEASE_LOCK(?)', array( $lock ) );
		}
	}

	/**
	 * Runs the check within a minute, after a change that may bring a refresh closer.
	 */
	public static function soon(): void {
		self::plan( time() );
	}

	/**
	 * Due refreshes of working connections, as the hub chose them: a full refresh first, else price and stock.
	 * A refresh shown as under way that no job will finish is ended first (Catalogs::settle()).
	 *
	 * @return array{0: int, 1: int} Jobs queued, and when the next refresh is due (0: none).
	 */
	private static function queue_due(): array {
		Slots::forget();

		// A connection without a catalog row yet (moved from the old hub, never refreshed here) is due now.
		$rows = Db::rows(
			"SELECT c.id, c.supplier, c.paused, c.configured_at, c.status AS connection_status, c.catalog_every, c.offers_every, k.status,
				" . sprintf( Db::UNIX, 'k.refreshed_at' ) . ' AS refreshed, ' . sprintf( Db::UNIX, 'k.offers_at' ) . ' AS offers,
				' . sprintf( Db::UNIX, 'k.catalog_queued_at' ) . ' AS catalog_queued, ' . sprintf( Db::UNIX, 'k.offers_queued_at' ) . " AS offers_queued
			FROM {connections} c
			LEFT JOIN {catalogs} k ON k.connection_id = c.id
			WHERE c.status = 'connected' AND c.configured_at IS NOT NULL"
		);

		$now    = time();
		$queued = 0;
		$next   = 0;

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			if ( in_array( $row['status'], array( Catalogs::QUEUED, Catalogs::LOADING, Catalogs::WAITING ), true ) && ! Catalogs::settle( $id ) ) {
				continue;
			}

			if ( ! Slots::prepares( array( 'status' => $row['connection_status'] ) + $row ) ) {
				continue;
			}

			[ $catalog, $offers ] = self::times( $row, (int) $row['catalog_every'], (int) $row['offers_every'], $id );

			if ( $catalog <= $now ) {
				self::late( $catalog, $now );
				Catalogs::queue( $id );
				++$queued;
				continue;
			}

			if ( $offers <= $now ) {
				self::late( $offers, $now );

				if ( Catalogs::queue_offers( $id ) ) {
					++$queued;
				}

				$offers = self::slot( $now + intdiv( (int) $row['offers_every'], self::GAP ), (int) $row['offers_every'], self::phase( $id, 'offers', (int) $row['offers_every'] ) );
			}

			$due  = min( $catalog, $offers );
			$next = 0 === $next ? $due : min( $next, $due );
		}

		return array( $queued, $next );
	}

	/**
	 * Keeps exactly one waiting check, at the next due refresh but not within a minute; none when nothing
	 * is due, since the quarter-hour check notices new work.
	 */
	private static function plan( int $at ): void {
		$waiting = as_next_scheduled_action( self::HOOK, array(), Import::GROUP );
		$at      = $at > 0 ? max( time() + self::SOON, $at ) : 0;

		if ( is_int( $waiting ) && $waiting > 0 && ( 0 === $at ? false : abs( $waiting - $at ) < self::SOON ) ) {
			return;
		}

		as_unschedule_all_actions( self::HOOK, array(), Import::GROUP );

		if ( $at > 0 ) {
			as_schedule_single_action( $at, self::HOOK, array(), Import::GROUP, false, 5 );
		}
	}

	/**
	 * Once a day: events the log has read or that waited 30 days, and files of processes that died.
	 */
	private static function tidy(): void {
		if ( (int) get_option( self::TIDY, 0 ) > time() - DAY_IN_SECONDS ) {
			return;
		}

		update_option( self::TIDY, time(), false );

		$connections = array_map( 'intval', Db::column( 'SELECT id FROM {connections}' ) );

		Events::purge( (int) get_option( 'cbc_log_after', 0 ) );
		Files::sweep( $connections );
		Calls::tidy();

		// Checkpoints and lookups of connections that are gone; those of a refresh under way stay.
		foreach ( array_diff( Run::connections(), $connections ) as $id ) {
			Run::forget( $id );
		}

		foreach ( array_diff( array_map( 'intval', Db::column( 'SELECT DISTINCT connection_id FROM {catalog_lookup}' ) ), $connections ) as $id ) {
			Lookup::drop( $id );
		}
	}

	/**
	 * Next full refresh and next price refresh: the first slot at least half an interval after the last one
	 * (a queued refresh counts as done, so a failing one waits for its next slot; a full refresh also counts
	 * as a price refresh). Never refreshed: due now.
	 *
	 * @param array<string, mixed> $row
	 * @return array{0: int, 1: int}
	 */
	public static function times( array $row, int $catalog_every, int $offers_every, int $connection ): array {
		$refreshed = (int) ( $row['refreshed'] ?? 0 );
		$catalog   = max( $refreshed, (int) ( $row['catalog_queued'] ?? 0 ) );
		$offers    = max( $refreshed, (int) ( $row['offers'] ?? 0 ), (int) ( $row['offers_queued'] ?? 0 ) );

		return array(
			$catalog > 0 ? self::slot( $catalog + intdiv( $catalog_every, self::GAP ), $catalog_every, self::phase( $connection, 'catalog', $catalog_every ) ) : $catalog_every,
			$offers > 0 ? self::slot( $offers + intdiv( $offers_every, self::GAP ), $offers_every, self::phase( $connection, 'offers', $offers_every ) ) : $offers_every,
		);
	}

	/**
	 * The first slot at or after $after: a time that is $phase seconds past a whole number of intervals.
	 */
	public static function slot( int $after, int $every, int $phase ): int {
		if ( $every <= 0 ) {
			return $after;
		}

		$base = $after - ( ( ( $after - $phase ) % $every ) + $every ) % $every;

		return $base < $after ? $base + $every : $base;
	}

	/**
	 * Seconds into each interval where this connection's refresh of one kind has its slot: the same on every
	 * run, different for each installation (a random seed made once), connection and kind.
	 */
	public static function phase( int $connection, string $kind, int $every ): int {
		if ( $every <= 0 ) {
			return 0;
		}

		$seed = (string) get_option( self::SEED, '' );

		if ( '' === $seed ) {
			add_option( self::SEED, bin2hex( random_bytes( 16 ) ), '', false );
			wp_cache_delete( self::SEED, 'options' );
			$seed = (string) get_option( self::SEED, '' );
		}

		// The host is part of it, so a copy of the database on another domain (staging) has its own times.
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		return (int) ( hexdec( substr( hash_hmac( 'sha256', $host . '|' . $connection . '|' . $kind . '|' . $every, $seed ), 0, 12 ) ) % $every );
	}

	/**
	 * Keeps the largest delay of the last day between a slot and its refresh being queued; written only
	 * for a late one, never on a regular check.
	 */
	private static function late( int $slot, int $now ): void {
		$late = $now - $slot;

		// Never refreshed: there was no slot to be late for.
		if ( $late < self::LATE_AFTER || $slot <= max( self::CATALOG ) ) {
			return;
		}

		$kept = get_option( self::LATE, array() );

		if ( is_array( $kept ) && (int) ( $kept['at'] ?? 0 ) > $now - DAY_IN_SECONDS && (int) ( $kept['seconds'] ?? 0 ) >= $late ) {
			return;
		}

		update_option(
			self::LATE,
			array(
				'at'      => $now,
				'seconds' => $late,
			),
			false
		);
	}
}
