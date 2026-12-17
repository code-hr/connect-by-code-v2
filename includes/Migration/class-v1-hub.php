<?php
/**
 * The one-time move of a V1 shop off the old hub. Everything local (links, products, settings,
 * margins, license) is already where 2.1.0 reads it; only what lived on the hub comes over: each
 * connection's credentials, form, mapping and category choice, schedule, pause and the times of its
 * last supplier calls (GET /v1/site/export, read with V1's own token).
 *
 * Order, so the old hub and this plugin never call a supplier at the same time:
 *   1. read the export (who was paused before);
 *   2. pause every connection on the hub (its jobs stop, its downloads abort at their next heartbeat);
 *   3. read the export again and write it into the local hub tables, nothing else;
 *   4. wait GUARD seconds (longer than any single step of a hub job) and read the export once more: only
 *      when nothing the hub keeps for these connections changed in that whole window (calls, status,
 *      catalog, credentials, settings) is its work surely over; a change is written and the wait starts
 *      again. A paused job's process may still run: a hub that reports it ('busy', connect-hub 030) also
 *      restarts the window while a worker is on the connection; the old hub does not, the window is the proof;
 *   5. the last quantity V1 put on each product becomes the stock mark (Product_Writer::STOCK_APPLIED),
 *      so the first sync keeps local sales; syncing (Sync_Hold) resumes.
 * Until it is done every sync of the shop waits (Sync_Hold::active()). Each step is kept in the
 * state, so a stop at any point resumes there; a second run changes nothing (a row this move did not
 * write is never overwritten). plan() is the same read without any change. undo() first stops this
 * plugin's work and waits until none of it runs and no supplier call is younger than GUARD, then removes
 * what the move wrote and resumes the hub connections it paused, for a return to V1. pass() is the
 * owner's fallback when the old hub is gone: nothing comes over, nothing local is changed.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Images\Legacy_Photos;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Log;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class V1_Hub {

	public const OPTION = 'cbc_v1_hub';

	public const HOOK = 'cbc_v1_hub';

	/** V1's hub, as V1 reads it. */
	private const URL = 'https://hub.code.hr';

	/** No supplier call before this long after the hub was paused: its longest request runs 900 s. */
	private const GUARD = 960;

	/** V1's token goes this long after the move, when a return to V1 is no longer expected. */
	private const KEEP_TOKEN = 30 * DAY_IN_SECONDS;

	/** Statuses that keep every sync of the shop waiting. */
	private const HOLDING = array( 'pending', 'pausing', 'imported', 'undoing', 'rolled_back' );

	/** Statuses with work for the background job. */
	private const WORKING = array( 'pending', 'pausing', 'imported', 'undoing' );

	/** Errors after which the owner may skip the move: the old hub does not answer for this shop. */
	private const GONE = array( 'offline', 'token', 'hub_url' );

	/** What the hub keeps per connection that a running job could still change. */
	private const QUIET = array( 'status', 'paused', 'configured_at', 'cert_expires_at', 'credentials', 'form', 'probe', 'map', 'settings', 'categories', 'calls', 'catalog_status' );

	/** @var array<string, mixed>|null */
	private static ?array $state = null;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'work' ) );
		add_action( 'action_scheduler_init', array( self::class, 'queue' ) );
	}

	/** Whether syncs wait for the move (or after a return to V1 was asked). */
	public static function holding(): bool {
		return in_array( self::state()['status'], self::HOLDING, true );
	}

	/** Seconds a supplier call still waits for the old hub to be surely quiet; 0 when it may go. */
	public static function wait(): int {
		$state = self::state();

		if ( self::holding() ) {
			return 300;
		}

		return max( 0, (int) ( $state['guard_until'] ?? 0 ) - time() );
	}

	/**
	 * @return array<string, mixed> status: none | pending | pausing | imported | done | undoing | rolled_back | skipped.
	 */
	public static function state(): array {
		if ( null !== self::$state ) {
			return self::$state;
		}

		$state = get_option( self::OPTION, null );

		if ( ! is_array( $state ) ) {
			// A V1 shop that worked with the hub has its token and no local connection yet.
			$state = array( 'status' => '' !== License::legacy_token() && array() === Connections::all() ? 'pending' : 'none' );
			update_option( self::OPTION, $state, false );
		}

		self::$state = $state;

		return $state;
	}

	public static function queue(): void {
		$state = self::state();

		if ( in_array( $state['status'], array( 'done', 'skipped' ), true ) && (int) ( $state['done_at'] ?? 0 ) < time() - self::KEEP_TOKEN ) {
			License::forget_legacy_token();
		}

		if ( ! in_array( $state['status'], self::WORKING, true ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		if ( false === as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) ) {
			as_schedule_single_action( max( time(), (int) ( $state['retry_at'] ?? 0 ) ), self::HOOK, array(), Import::GROUP, false, 5 );
		}
	}

	/** The background job: one attempt, a failure tries again later. */
	public static function work(): void {
		if ( 'undoing' === self::state()['status'] ) {
			self::undo();

			return;
		}

		$result = self::run();

		if ( 'settling' === ( $result['status'] ?? '' ) ) {
			$state             = self::state();
			$state['retry_at'] = (int) $state['quiet_at'] + self::GUARD;
			self::save( $state );
		} elseif ( isset( $result['error'] ) && 'busy' !== $result['error'] ) {
			$state             = self::state();
			$tries             = (int) ( $state['tries'] ?? 0 ) + 1;
			$state['tries']    = $tries;
			$state['retry_at'] = time() + min( 4 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * 2 ** min( 4, $tries - 1 ) );
			self::save( $state );
		}
	}

	/**
	 * The move without any change: counters and what would be skipped or needs a look.
	 *
	 * @return array<string, mixed>
	 */
	public static function plan(): array {
		$export = self::export();

		return is_array( $export ) ? self::report( $export ) : array( 'error' => $export );
	}

	/**
	 * Runs the move from where it stopped.
	 *
	 * @return array<string, mixed> The report, or error: a code.
	 */
	public static function run(): array {
		if ( ! self::lock() ) {
			return array( 'error' => 'busy' );
		}

		try {
			return self::steps();
		} catch ( \Throwable $e ) {
			// A database error while writing: the transaction is rolled back and the step stays to run again.
			return self::fail( self::state(), 'import' );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Back to before the move: the connections it wrote go, the hub connections it paused work again.
	 * Syncs here keep waiting; the shop goes back to V1 by installing it again.
	 *
	 * @return array{removed: int, resumed: list<string>, failed: list<string>}
	 */
	public static function undo(): array {
		if ( ! self::lock() ) {
			return array( 'removed' => 0, 'resumed' => array(), 'failed' => array( 'busy' ) );
		}

		try {
			self::$state = null;
			$state       = self::state();

			if ( ! in_array( $state['status'], array( 'pending', 'pausing', 'imported', 'done', 'undoing' ), true ) ) {
				return array( 'removed' => 0, 'resumed' => array(), 'failed' => array(), 'status' => $state['status'] );
			}

			// This plugin may have worked: from now on it stops (Sync_Hold, Calls::claim()), and the hub resumes
			// only when none of its jobs runs and its last supplier call is surely over.
			if ( in_array( $state['status'], array( 'imported', 'done', 'undoing' ), true ) ) {
				if ( 'undoing' !== $state['status'] ) {
					$state['status'] = 'undoing';
					self::save( $state );
				}

				$busy = self::busy();

				if ( $busy > 0 ) {
					$state['retry_at'] = time() + min( $busy, 300 );
					self::save( $state );

					return array( 'removed' => 0, 'resumed' => array(), 'failed' => array(), 'status' => 'undoing', 'wait' => $busy );
				}
			}

			$removed = 0;
			$resumed = array();
			$failed  = array();

			foreach ( (array) ( $state['made'] ?? array() ) as $supplier => $id ) {
				$row = Connections::find( (string) $supplier );

				if ( null !== $row && (int) $row['id'] === (int) $id ) {
					Connections::remove( (int) $id );
					++$removed;
				}
			}

			$state['made'] = array();

			foreach ( (array) ( $state['ours'] ?? array() ) as $supplier ) {
				$answer = self::hub( 'POST', '/v1/connections/' . rawurlencode( (string) $supplier ) . '/pause', array( 'paused' => false ) );

				if ( is_array( $answer ) ) {
					$resumed[] = (string) $supplier;
				} else {
					$failed[] = (string) $supplier;
				}
			}

			$state['ours']   = $failed;
			$state['status'] = 'rolled_back';
			unset( $state['retry_at'] );
			self::save( $state );
			Log::add( 'migration.ok', '', __( 'Prijenos sa starog poslužitelja je poništen. Za povratak na V1 ponovno instaliraj V1.', 'connect-by-code' ) );

			return array( 'removed' => $removed, 'resumed' => $resumed, 'failed' => $failed );
		} finally {
			self::unlock();
		}
	}

	/**
	 * Seconds until this plugin is surely quiet: no job of its group runs, no supplier call of the last
	 * GUARD seconds (a request runs at most 900 s). 0 when quiet.
	 */
	private static function busy(): int {
		global $wpdb;

		if ( isset( $wpdb->actionscheduler_actions ) ) {
			$running = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->actionscheduler_actions} a JOIN {$wpdb->actionscheduler_groups} g ON g.group_id = a.group_id WHERE g.slug = %s AND a.status = 'in-progress' AND a.hook <> %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Action Scheduler tables.
					Import::GROUP,
					self::HOOK
				)
			);

			if ( $running > 0 ) {
				return 60;
			}
		}

		return max( 0, (int) Db::value( 'SELECT MAX(attempt_at) FROM {calls}' ) + self::GUARD - time() );
	}

	/**
	 * The owner's fallback when the old hub no longer answers for this shop (shut down, shop unknown):
	 * nothing comes over and nothing local changes. Suppliers are connected again in the wizard; links,
	 * products and settings stay. No supplier call before GUARD, in case the hub was only away for a while.
	 *
	 * @return bool Whether it was skipped.
	 */
	public static function pass(): bool {
		if ( ! self::lock() ) {
			return false;
		}

		try {
			self::$state = null;
			$state       = self::state();

			if ( ! self::skippable( $state ) ) {
				return false;
			}

			$state['status']      = 'skipped';
			$state['guard_until'] = time() + self::GUARD;
			self::finish( $state );
			Log::add( 'migration.ok', '', __( 'Prijenos sa starog poslužitelja je preskočen. Dobavljače poveži ponovno; proizvodi, veze i postavke ostaju.', 'connect-by-code' ) );

			return true;
		} finally {
			self::unlock();
		}
	}

	/**
	 * Whether the owner may skip: the move has not written anything and the hub does not answer.
	 *
	 * @param array<string, mixed>|null $state
	 */
	public static function skippable( ?array $state = null ): bool {
		$state ??= self::state();

		return in_array( $state['status'], array( 'pending', 'pausing' ), true ) && array() === (array) ( $state['made'] ?? array() ) && in_array( (string) ( $state['error'] ?? '' ), self::GONE, true );
	}

	/**
	 * Until when the owner may still go back to V1 (0: not now): while the move is under way, and for
	 * KEEP_TOKEN after it was done, as long as V1's token is kept (V1 needs it, and so does resuming the hub).
	 *
	 * @param array<string, mixed>|null $state
	 */
	public static function undoable( ?array $state = null ): int {
		$state ??= self::state();

		if ( '' === License::legacy_token() ) {
			return 0;
		}

		if ( in_array( $state['status'], array( 'pending', 'pausing', 'imported' ), true ) ) {
			return time() + self::KEEP_TOKEN;
		}

		$until = (int) ( $state['done_at'] ?? 0 ) + self::KEEP_TOKEN;

		return 'done' === $state['status'] && $until > time() ? $until : 0;
	}

	/** After undo(), on the owner's word: the move starts again from the beginning. */
	public static function restart(): void {
		$state = self::state();

		if ( 'rolled_back' === $state['status'] ) {
			self::save( array( 'status' => 'pending' ) + array_intersect_key( $state, array( 'ours' => 1 ) ) );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function steps(): array {
		self::$state = null;
		$state       = self::state();

		if ( ! in_array( $state['status'], array( 'pending', 'pausing', 'imported' ), true ) ) {
			return array( 'status' => $state['status'] );
		}

		if ( 'pending' === $state['status'] ) {
			$export = self::export();

			if ( ! is_array( $export ) ) {
				return self::fail( $state, $export );
			}

			// Who was paused before: the hub's own pause, or V1's stop for the V2 export (Sync_Hold) and what it found.
			$prior = array();

			foreach ( $export['connections'] as $connection ) {
				$prior[ (string) $connection['supplier'] ] = (string) ( $connection['paused'] ?? '' );
			}

			if ( '1' === (string) get_option( Sync_Hold::OPTION, '' ) ) {
				foreach ( $prior as $supplier => $paused ) {
					$prior[ $supplier ] = Sync_Hold::prior()[ $supplier ] ?? '';
				}
			}

			$state = array(
				'status'      => 'pausing',
				'prior'       => $prior,
				'ours'        => (array) ( $state['ours'] ?? array() ),
				'made'        => array(),
				'guard_until' => time() + self::GUARD,
				'started_at'  => time(),
			);
			self::save( $state );
		}

		if ( 'pausing' === $state['status'] ) {
			foreach ( (array) $state['prior'] as $supplier => $paused ) {
				if ( 'manual' === $paused && ! in_array( $supplier, (array) $state['ours'], true ) ) {
					continue;
				}

				// Noted before the request: a stop right after the hub paused it still knows to resume it on undo().
				if ( ! in_array( $supplier, (array) $state['ours'], true ) ) {
					$state['ours'][] = (string) $supplier;
					self::save( $state );
				}

				if ( ! is_array( self::hub( 'POST', '/v1/connections/' . rawurlencode( (string) $supplier ) . '/pause', array( 'paused' => true ) ) ) ) {
					return self::fail( $state, 'pause' );
				}
			}

			// From the last pause on, the hub's running work ends; nothing here calls a supplier before GUARD has passed.
			$state['guard_until'] = time() + self::GUARD;
			$export               = self::export();

			if ( ! is_array( $export ) ) {
				return self::fail( $state, $export );
			}

			foreach ( $export['connections'] as $connection ) {
				if ( 'manual' !== (string) ( $connection['paused'] ?? '' ) ) {
					return self::fail( $state, 'pause' );
				}
			}

			$state['report']   = self::report( $export );
			$state['made']     = self::import( $export, $state );
			$state['quiet']    = self::quiet( $export );
			$state['quiet_at'] = time();
			$state['status']   = 'imported';
			self::save( $state );

			return array( 'status' => 'settling', 'wait' => self::GUARD );
		}

		// A whole GUARD after the last read the hub has to show the same: then no job of it still runs.
		if ( time() < (int) ( $state['quiet_at'] ?? 0 ) + self::GUARD ) {
			return array( 'status' => 'settling', 'wait' => (int) $state['quiet_at'] + self::GUARD - time() );
		}

		$export = self::export();

		if ( ! is_array( $export ) ) {
			return self::fail( $state, $export );
		}

		foreach ( $export['connections'] as $connection ) {
			if ( 'manual' !== (string) ( $connection['paused'] ?? '' ) ) {
				return self::fail( $state, 'pause' );
			}
		}

		// A hub that tells it (connect-hub 030, 'busy'): a worker still works on a paused connection, so the
		// window starts again from now, also when nothing it keeps has changed yet.
		$busy = array_filter( $export['connections'], static fn ( $connection ) => true === ( $connection['busy'] ?? null ) );

		if ( array() !== $busy || self::quiet( $export ) !== (string) ( $state['quiet'] ?? '' ) ) {
			// A hub job still worked after the last read: its result comes over and the window starts again.
			$state['busy']        = (int) ( $state['busy'] ?? 0 ) + ( array() !== $busy ? 1 : 0 );
			$state['made']        = self::import( $export, $state );
			$state['report']      = self::report( $export );
			$state['quiet']       = self::quiet( $export );
			$state['quiet_at']    = time();
			$state['guard_until'] = time() + self::GUARD;
			$state['settled']     = (int) ( $state['settled'] ?? 0 ) + 1;
			self::save( $state );

			return array( 'status' => 'settling', 'wait' => self::GUARD );
		}

		$state['status'] = 'done';
		self::finish( $state );

		$report = (array) ( $state['report'] ?? array() );

		Log::add(
			'migration.ok',
			'',
			sprintf(
				/* translators: 1: suppliers moved, 2: suppliers that need a look */
				__( 'Postavke dobavljača prenesene su sa starog poslužitelja (%1$d). Za pregled: %2$d.', 'connect-by-code' ),
				count( (array) $state['made'] ),
				count( (array) ( $report['skipped'] ?? array() ) )
			)
		);

		return $report + array( 'status' => 'done' );
	}

	/**
	 * The end of the move (done) or of pass(): what lived on the hub for the shop goes, the stock marks are
	 * set, remote V1 photos are queued, and syncing resumes.
	 *
	 * @param array<string, mixed> $state status done or skipped.
	 */
	private static function finish( array $state ): void {
		// The kept-SKU list lived on the old hub: the first change pass sends it to the local one. The shop's read
		// cursors stay; the local catalog is newer than them, so that pass reads every row once (same hash, no save).
		// A product the old hub had and the new local catalog never had is not in any change feed: the first run
		// also asks for every linked SKU (SKU reconcile), so it goes by the shop's rules, after First_Sync's check.
		foreach ( array_keys( (array) ( $state['made'] ?? array() ) ) as $supplier ) {
			delete_option( 'cbc_held_done_' . sanitize_key( (string) $supplier ) );
			Import::note_choice( (string) $supplier );
		}

		// The old hub's check status says nothing about this host: a connection it left checking or failed is
		// checked here, with the saved credentials, the regulator and the pause as they are (2.1.3). A
		// connected one gets its first local catalog from the schedule. Nothing is remapped or reconnected.
		foreach ( (array) ( $state['made'] ?? array() ) as $id ) {
			$row = Connections::by_id( (int) $id );

			if ( null !== $row && Connections::CONNECTED !== (string) $row['status'] ) {
				Connections::recheck( (int) $id );
			}
		}

		$stock = self::stock_marks();

		delete_option( 'cbc_hub_held' );
		delete_option( Sync_Hold::OPTION );
		delete_option( Sync_Hold::PRIOR );

		// The first syncs of each moved supplier only note what the new local catalog would take out of the shop.
		First_Sync::start( array_map( 'strval', array_keys( (array) ( $state['made'] ?? array() ) ) ) );

		$state['done_at'] = time();
		$state['photos']  = Legacy_Photos::requeue();
		$state['stock']   = $stock;
		unset( $state['error'], $state['retry_at'], $state['tries'], $state['quiet'] );
		self::save( $state );
		Schedule::soon();

		if ( $stock['unknown'] > 0 ) {
			Log::add(
				'migration.error',
				'',
				sprintf(
					/* translators: %d: products */
					__( 'Za %d proizvoda nije poznata količina koju je V1 zadnju upisao (više ponuda bez jednog pobjednika ili bez količine). Prva promjena ponude upisuje količinu dobavljača, kao u V1; provjeri lokalne prodaje tih proizvoda.', 'connect-by-code' ),
					$stock['unknown']
				)
			);
		}
	}

	/**
	 * V1 put the winning offer's quantity on the product and kept it on the link row: that quantity is the
	 * mark of what the supplier said last (Product_Writer::STOCK_APPLIED). The first sync then keeps orders,
	 * refunds and corrections made since, and a new supplier number replaces them, as from then on. Only
	 * where it is certain: one winning row, a quantity, stock managed, not locked. Products without a mark
	 * are counted, never guessed. A mark already there stays.
	 *
	 * @return array{marked: int, unknown: int}
	 */
	private static function stock_marks(): array {
		global $wpdb;

		$table   = Schema::products();
		$applied = \ConnectByCode\Import\Product_Writer::STOCK_APPLIED;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		$managed = "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_manage_stock' AND meta_value = 'yes'";
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.product_id, MAX(c.stock) AS stock FROM {$table} c
				WHERE c.product_id > 0 AND c.winner = 1 AND c.product_id IN ({$managed})
				AND c.product_id NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, '_cbc_locked') AND (meta_key = %s OR meta_value = 'yes'))
				GROUP BY c.product_id HAVING COUNT(*) = 1 AND COUNT(c.stock) = 1",
				$applied,
				$applied
			)
		);
		$linked  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT c.product_id) FROM {$table} c WHERE c.product_id > 0 AND c.product_id IN ({$managed})
				AND c.product_id NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, '_cbc_locked') AND (meta_key = %s OR meta_value = 'yes'))",
				$applied,
				$applied
			)
		);
		// phpcs:enable

		foreach ( $rows as $row ) {
			add_post_meta( (int) $row->product_id, $applied, (string) max( 0, (int) $row->stock ), true );
		}

		return array(
			'marked'  => count( $rows ),
			'unknown' => max( 0, $linked - count( $rows ) ),
		);
	}

	/**
	 * What a running hub job could still change, as one keyed fingerprint (no secret readable from it).
	 *
	 * @param array<string, mixed> $export
	 */
	private static function quiet( array $export ): string {
		$parts = array();

		foreach ( $export['connections'] as $connection ) {
			$parts[ (string) $connection['supplier'] ] = array_intersect_key( $connection, array_flip( self::QUIET ) ) + array(
				'schedule' => array_intersect_key( (array) ( $connection['schedule'] ?? array() ), array_flip( array( 'catalog_every', 'offers_every', 'catalog_at', 'offers_at' ) ) ),
			);
		}

		ksort( $parts );

		return hash_hmac( 'sha256', (string) wp_json_encode( $parts ), wp_salt( 'auth' ) );
	}

	/**
	 * Writes each connection into the local hub tables, in one transaction. A supplier that already has
	 * a local row this move did not write is left as it is.
	 *
	 * @param array<string, mixed> $export
	 * @param array<string, mixed> $state
	 * @return array<string, int> Supplier => local connection id written by this move.
	 */
	private static function import( array $export, array $state ): array {
		$made  = (array) ( $state['made'] ?? array() );
		$prior = (array) ( $state['prior'] ?? array() );

		Db::transaction(
			static function () use ( $export, $prior, &$made ): void {
				foreach ( $export['connections'] as $connection ) {
					$supplier = (string) $connection['supplier'];

					if ( '' !== self::skip( $connection, $made ) ) {
						continue;
					}

					$credentials = array_map( 'strval', array_filter( (array) $connection['credentials'], 'is_scalar' ) );

					foreach ( array( 'probe', 'map' ) as $key ) {
						if ( is_array( $connection[ $key ] ?? null ) ) {
							$credentials[ $key ] = (string) wp_json_encode( $connection[ $key ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
						}
					}

					if ( is_array( $connection['form'] ?? null ) && array() !== $connection['form'] ) {
						$credentials['_form'] = $connection['form'];
					}

					$schedule = (array) ( $connection['schedule'] ?? array() );
					$values   = array(
						Crypto::encrypt( (string) wp_json_encode( $credentials, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
						(int) ( $connection['cert_expires_at'] ?? 0 ),
						substr( (string) ( $connection['status'] ?? 'connected' ), 0, 16 ),
						self::paused( $supplier, $prior ) ? 1 : 0,
						self::settings( $supplier, $connection['settings'] ?? null ),
						(int) ( $connection['configured_at'] ?? 0 ) > 0 ? gmdate( 'Y-m-d H:i:s', (int) $connection['configured_at'] ) : null,
						max( 60, (int) ( $schedule['catalog_every'] ?? 86400 ) ),
						max( 60, (int) ( $schedule['offers_every'] ?? 7200 ) ),
					);

					if ( isset( $made[ $supplier ] ) ) {
						Db::run(
							'UPDATE {connections} SET credentials = ?, cert_expires_at = ?, status = ?, paused = ?, settings = ?, configured_at = ?, catalog_every = ?, offers_every = ? WHERE id = ?',
							array_merge( $values, array( (int) $made[ $supplier ] ) )
						);
					} else {
						Db::run(
							"INSERT INTO {connections} (credentials, cert_expires_at, status, paused, settings, configured_at, catalog_every, offers_every, supplier, check_token, checked_at, created_at)
							VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
							array_merge( $values, array( $supplier, bin2hex( random_bytes( 8 ) ) ) )
						);
						$made[ $supplier ] = (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
					}

					$row = (array) Connections::by_id( (int) $made[ $supplier ] );

					foreach ( (array) ( $connection['calls'] ?? array() ) as $endpoint => $at ) {
						Calls::seed( $row, (string) $endpoint, (int) $at );
					}
				}
			}
		);

		return $made;
	}

	/**
	 * Paused by the shop, on the hub or in V1's own record (License::paused()): either keeps it paused here.
	 *
	 * @param array<string, string> $prior
	 */
	private static function paused( string $supplier, array $prior ): bool {
		return 'manual' === (string) ( $prior[ $supplier ] ?? '' ) || 'manual' === (string) ( License::paused()[ $supplier ] ?? '' );
	}

	/**
	 * Why a connection does not come over, or ''.
	 *
	 * @param array<string, mixed> $connection
	 * @param array<string, int>   $made
	 */
	private static function skip( array $connection, array $made ): string {
		$supplier = (string) ( $connection['supplier'] ?? '' );

		if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/', $supplier ) || ( ! Custom::is( $supplier ) && null === Registry::get( $supplier ) ) ) {
			return 'unknown';
		}

		if ( ! is_array( $connection['credentials'] ?? null ) ) {
			return 'credentials';
		}

		$local = Connections::find( $supplier );

		if ( null !== $local && (int) $local['id'] !== (int) ( $made[ $supplier ] ?? 0 ) ) {
			return 'local';
		}

		return '';
	}

	/**
	 * Counters of the shop and the hub, and what needs a look. Nothing is changed.
	 *
	 * @param array<string, mixed> $export
	 * @return array<string, mixed>
	 */
	private static function report( array $export ): array {
		global $wpdb;

		$table   = Schema::products();
		$sources = array_map( 'strval', array_keys( (array) get_option( 'cbc_sources', array() ) ) );
		$made    = (array) ( self::state()['made'] ?? array() );
		$out     = array(
			'suppliers' => array(),
			'skipped'   => array(),
			'notes'     => array(),
			'links'     => array(),
		);
		$hub     = array();

		foreach ( $export['connections'] as $connection ) {
			$supplier = (string) $connection['supplier'];
			$settings = (array) ( $connection['settings'] ?? array() );
			$fields   = array_filter( (array) ( $settings['fields'] ?? array() ), static fn ( $target ): bool => is_string( $target ) && '' !== $target );
			$why      = self::skip( $connection, $made );
			$hub[]    = $supplier;

			$out['suppliers'][ $supplier ] = array(
				'status'     => (string) ( $connection['status'] ?? '' ),
				'paused'     => (string) ( $connection['paused'] ?? '' ),
				'secrets'    => is_array( $connection['credentials'] ?? null ) ? count( (array) $connection['credentials'] ) : 0,
				'form'       => count( (array) ( $connection['form'] ?? array() ) ),
				'categories' => count( (array) ( $settings['categories'] ?? array() ) ),
				'woo'        => count( (array) ( $settings['woo'] ?? array() ) ),
				'fields'     => count( $fields ),
				'calls'      => count( (array) ( $connection['calls'] ?? array() ) ),
				'schedule'   => array_intersect_key( (array) ( $connection['schedule'] ?? array() ), array_flip( array( 'catalog_every', 'offers_every' ) ) ),
				'certificate' => (int) ( $connection['cert_expires_at'] ?? 0 ),
			);

			if ( '' !== $why ) {
				$out['skipped'][ $supplier ] = $why;
			}

			if ( ( 'manual' === (string) ( $connection['paused'] ?? '' ) ) !== ( 'manual' === (string) ( License::paused()[ $supplier ] ?? '' ) ) ) {
				$out['notes'][] = array( $supplier, 'pause_differs' );
			}

			if ( ! in_array( $supplier, $sources, true ) ) {
				$out['notes'][] = array( $supplier, 'hub_only' );
			}

			// Saved choices stay as they are; these only tell what the newer suggestions would be (R15).
			if ( in_array( 'images', $fields, true ) ) {
				$out['notes'][] = array( $supplier, 'legacy_images' );
			}

			if ( 'asbis' === $supplier && in_array( (string) ( $settings['fields']['image'] ?? '' ), array( 'images', 'image', 'gallery' ), true ) ) {
				$out['notes'][] = array( $supplier, 'asbis_image' );
			}

			if ( 'msan' === $supplier && '' === (string) ( $settings['fields']['availability'] ?? '' ) && in_array( 'stock', $fields, true ) ) {
				$out['notes'][] = array( $supplier, 'msan_stock' );
			}
		}

		foreach ( array_diff( $sources, $hub ) as $supplier ) {
			$out['notes'][] = array( $supplier, 'local_only' );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		$out['links'] = array(
			'total'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ),
			'products' => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT product_id) FROM {$table} WHERE product_id > 0" ),
			'missing'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.product_id > 0 AND p.ID IS NULL" ),
			'shared'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT product_id FROM {$table} WHERE product_id > 0 GROUP BY product_id HAVING COUNT(*) > 1) s" ),
			'other_sku' => (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$table} c JOIN {$wpdb->postmeta} m ON m.post_id = c.product_id AND m.meta_key = '_sku'
				WHERE c.owner = 1 AND m.meta_value <> '' AND m.meta_value <> c.sku AND NOT EXISTS (SELECT 1 FROM {$table} o WHERE o.product_id = c.product_id AND o.sku = m.meta_value)"
			),
			'locked'   => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_locked' AND meta_value = 'yes'" ),
			'remote_photos' => Legacy_Photos::count(),
		);
		// phpcs:enable

		return $out;
	}

	/**
	 * @return array<string, mixed>|string The export with a list of connections, or an error code.
	 */
	private static function export() {
		$answer = self::hub( 'GET', '/v1/site/export' );

		if ( ! is_array( $answer ) ) {
			return $answer;
		}

		if ( 1 !== (int) ( $answer['format'] ?? 0 ) || ! is_array( $answer['connections'] ?? null ) ) {
			return 'format';
		}

		$answer['connections'] = array_values( array_filter( $answer['connections'], 'is_array' ) );

		// Never a half move: a connection without its credentials or a configured one without its mapping
		// and choice would sync with defaults (or take products out), so the whole move waits.
		return self::incomplete( $answer['connections'] ) ? 'incomplete' : $answer;
	}

	/**
	 * Whether the export misses something the shop needs: a supplier this plugin does not know, missing
	 * credentials, a configured connection without fields or categories, or a supplier V1 has that the hub
	 * did not send.
	 *
	 * @param list<array<string, mixed>> $connections
	 */
	private static function incomplete( array $connections ): bool {
		$sent = array();

		foreach ( $connections as $connection ) {
			$supplier = (string) ( $connection['supplier'] ?? '' );

			if ( in_array( self::skip( $connection, array( $supplier => (int) ( Connections::find( $supplier )['id'] ?? 0 ) ) ), array( 'unknown', 'credentials' ), true ) || array() === (array) $connection['credentials'] ) {
				return true;
			}

			$settings = $connection['settings'] ?? null;

			if ( (int) ( $connection['configured_at'] ?? 0 ) > 0 && ( ! is_array( $settings ) || ! is_array( $settings['fields'] ?? null ) || array() === $settings['fields'] || ! is_array( $settings['categories'] ?? null ) || array() === $settings['categories'] || ! is_array( $settings['woo'] ?? array() ) ) ) {
				return true;
			}

			$sent[] = $supplier;
		}

		return array() !== array_diff( array_map( 'strval', array_keys( (array) get_option( 'cbc_sources', array() ) ) ), $sent );
	}

	/**
	 * Settings as the hub kept them. ALSO's "image" was the CNET gallery, or the catalog picture when the
	 * product has none; locally they are two fields, so a moved mapping of "image" keeps the hub's meaning
	 * (Feed: v1_gallery) until the shop maps the gallery itself.
	 *
	 * @param mixed $settings
	 */
	private static function settings( string $supplier, $settings ): ?string {
		if ( ! is_array( $settings ) ) {
			return null;
		}

		if ( 'also' === $supplier && Feed::v1_gallery( $settings ) ) {
			$settings['v1_gallery'] = true;
		}

		return (string) wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * One request to the old hub with V1's token. Never redirected; the token never goes anywhere else.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>|string The decoded answer, or an error code (no secret in it).
	 */
	private static function hub( string $method, string $path, ?array $body = null ) {
		$token = License::legacy_token();
		$base  = untrailingslashit( defined( 'CBC_HUB_URL' ) ? (string) CBC_HUB_URL : self::URL );

		if ( '' === $token ) {
			return 'token';
		}

		$production = 'production' === wp_get_environment_type();

		if ( '' === $base || ( $production && ! str_starts_with( $base, 'https://' ) ) ) {
			return 'hub_url';
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 60,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		$response = $production ? wp_safe_remote_request( $base . $path, $args ) : wp_remote_request( $base . $path, $args );

		if ( is_wp_error( $response ) ) {
			return 'offline';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 === $code && is_array( $data ) && ! empty( $data['ok'] ) ) {
			return $data;
		}

		return array(
			401 => 'token',
			404 => '/v1/site/export' === $path ? 'export_off' : 'connection',
		)[ $code ] ?? 'hub_' . $code;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array{error: string}
	 */
	private static function fail( array $state, string $code ): array {
		$messages = array(
			'token'      => __( 'Stari poslužitelj ne prepoznaje ovu trgovinu.', 'connect-by-code' ),
			'export_off' => __( 'Stari poslužitelj još ne izdaje postavke za prijenos.', 'connect-by-code' ),
			'offline'    => __( 'Stari poslužitelj nije odgovorio.', 'connect-by-code' ),
			'pause'      => __( 'Stari poslužitelj nije zaustavio sve dobavljače.', 'connect-by-code' ),
			'hub_url'    => __( 'Adresa starog poslužitelja nije sigurna.', 'connect-by-code' ),
			'incomplete' => __( 'Stari poslužitelj nije poslao sve postavke dobavljača (pristupne podatke, polja ili kategorije).', 'connect-by-code' ),
			'format'     => __( 'Stari poslužitelj je poslao neispravne podatke.', 'connect-by-code' ),
		);

		if ( ( $state['error'] ?? '' ) !== $code ) {
			Log::add(
				'migration.error',
				'',
				( $messages[ $code ] ?? __( 'Prijenos sa starog poslužitelja nije uspio.', 'connect-by-code' ) ) . ' ' . __( 'Sinkronizacija čeka; prijenos se ponavlja sam.', 'connect-by-code' )
			);
		}

		$state['error'] = $code;
		self::save( $state );

		return array( 'error' => $code );
	}

	/** @param array<string, mixed> $state */
	private static function save( array $state ): void {
		self::$state = $state;
		update_option( self::OPTION, $state, false );
	}

	private static function lock(): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
	}

	private static function unlock(): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	private static function lock_name(): string {
		global $wpdb;

		return 'cbc_v1_hub_' . substr( md5( DB_NAME . '|' . $wpdb->options ), 0, 16 );
	}
}
