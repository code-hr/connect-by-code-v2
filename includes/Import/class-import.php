<?php
/**
 * Imports a supplier's chosen products from the server feed in short background steps.
 *
 * A full import writes the whole choice, marks every product it saw and then asks the server about the
 * linked products it did not see, which the supplier dropped or the choice left out. After the first
 * finished import, start() is a change run. When the category choice changed, the run then imports
 * only the added categories and drops only the removed ones. An empty change feed otherwise ends the run.
 * Before the run is done it reads changes once more, from the moment of its first read, so a price list
 * the hub wrote during a long walk is applied here and the next check starts from that later moment.
 *
 * Every step holds a database lock, writes products until shortly before PHP's time limit, keeps the
 * cursor after each product and queues the next step through Action Scheduler. Four steps may run at
 * once, one per supplier.
 * An open admin page runs a step itself when the queue has not moved the import for a while, so an import
 * also finishes on sites with a lazy cron.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Import {

	public const HOOK = 'cbc_import';

	public const GROUP = 'connect-by-code';

	public const QUEUED  = 'queued';
	public const RUNNING = 'running';
	public const DONE    = 'done';
	public const FAILED  = 'failed';

	public const FULL    = 'full';
	public const CHANGES = 'changes';

	/** Price and stock of products already in the shop. Does not add or remove any. */
	public const OFFERS = 'offers';

	/** Seconds asked of PHP when the host allows a longer step than its default. */
	private const AIM = 120;

	/** Seconds kept after the last product, to save the cursor and queue the next step. */
	private const RESERVE = 10;

	/** Seconds without progress after which an open admin page runs a step itself. */
	public const STALLED = 30;

	private const FEED    = 'feed';
	private const HELD    = 'held';
	private const SKUS    = 'skus';
	private const SWEEP   = 'sweep';
	private const ADD     = 'choice_add';
	private const DROP    = 'choice_drop';
	private const REWRITE = 'rewrite';

	private const PAGE = 100;

	/** Shop asked to re-apply field/woo mapping on linked products only. */
	private const REWRITE_FLAG = 'cbc_rewrite_';

	/** Fingerprint of fields + woo + variations last saved for the supplier. */
	private const CONTENT_FP = 'cbc_content_fp_';

	/** Linked products asked about at once after the feed; the server takes up to 500. */
	private const SWEEP_PAGE = 200;

	private const RETRY = 60;

	/** Seconds until a step tries again when another request holds the import. */
	private const BUSY = 15;

	private const MAX_ERRORS = 10;

	private const COUNTS = array( Product_Writer::CREATED, Product_Writer::UPDATED, Product_Writer::UNCHANGED, Product_Writer::SKIPPED, Product_Writer::FAILED, Product_Writer::REMOVED );

	/** Last import and last product update written into the shop, per supplier. */
	private const STORY = 'cbc_sync_story_';

	/** Option that asks for a full import of every supplier, e.g. after the table gained columns. */
	public const RESCAN = 'cbc_rescan';

	/** Supplier ids whose first import waits for the price schedule. Values are unix times. */
	private const WAITING = 'cbc_import_waiting';

	/** Category difference still to apply, or 1 when an older hub could not name the difference. */
	private const CHOICE = 'cbc_choice_dirty_';

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
		add_action( 'action_scheduler_init', array( self::class, 'rescan' ) );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( self::class, 'runners' ) );
	}

	/**
	 * One runner per supplier, so four imports write at the same time instead of taking turns.
	 */
	public static function runners(): int {
		return 4;
	}

	/**
	 * How long this step may write. Asks PHP for two minutes when the host allows it, then stops
	 * ten seconds early so the cursor is saved. A host that refuses the longer limit keeps its own.
	 */
	public static function budget(): int {
		$ini  = (int) ini_get( 'max_execution_time' );
		$aim  = self::AIM;
		$open = function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' );

		if ( 0 === $ini || $ini >= $aim ) {
			$limit = $aim;
		} elseif ( $open && false !== set_time_limit( $aim ) ) {
			$limit = $aim;
		} else {
			$limit = $ini;
		}

		return max( 8, $limit - self::RESERVE );
	}

	/**
	 * Empty when PHP can run a long import. Otherwise a settings notice with the cPanel values to raise.
	 */
	public static function server_note(): string {
		$time = (int) ini_get( 'max_execution_time' );
		$slow = $time > 0 && $time < self::AIM;

		$memory = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : 0;
		$want   = 256 * MB_IN_BYTES;
		$tight  = $memory > 0 && $memory < $want;

		if ( ! $slow && ! $tight ) {
			return '';
		}

		if ( $slow && $tight ) {
			return sprintf(
				/* translators: 1: current max_execution_time, 2: current memory_limit */
				__( 'Uvoz ide brže uz dulji PHP limit i više memorije. U cPanelu, PHP Selector, stavi max_execution_time na %3$d (sada %1$d) i memory_limit na 256M (sada %2$s).', 'connect-by-code' ),
				$time,
				size_format( $memory ),
				self::AIM
			);
		}

		if ( $slow ) {
			return sprintf(
				/* translators: 1: current max_execution_time, 2: recommended seconds */
				__( 'Uvoz ide brže kad PHP smije dulje raditi. U cPanelu, PHP Selector, stavi max_execution_time na %2$d. Sada je %1$d.', 'connect-by-code' ),
				$time,
				self::AIM
			);
		}

		return sprintf(
			/* translators: %s: current memory_limit */
			__( 'Uvoz ide brže s više memorije. U cPanelu, PHP Selector, stavi memory_limit na 256M. Sada je %s.', 'connect-by-code' ),
			size_format( $memory )
		);
	}

	/**
	 * Starts the full imports a rescan asked for, once the license lets the shop read the server. A
	 * supplier that never finished an import gets its first one from the wizard.
	 */
	public static function rescan(): void {
		if ( ( ! is_admin() && ! wp_doing_cron() ) || ! get_option( self::RESCAN ) || ! License::is_active() ) {
			return;
		}

		delete_option( self::RESCAN );

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			if ( self::since( (string) $supplier ) > 0 ) {
				self::start( (string) $supplier );
			}
		}
	}

	/**
	 * Starts an import of the supplier's current choice; an import already under way starts over.
	 * After the first finished import a requested full run is a change run. Added and removed
	 * categories are applied afterwards, and only those. A hub that stores the shop's SKUs is
	 * asked for the narrow feed; an older hub keeps the wide one.
	 *
	 * @param string $kind  self::FULL, self::CHANGES or self::OFFERS.
	 * @param bool   $quiet Automatic check. The progress bar stays hidden until a row is added or updated.
	 */
	public static function start( string $supplier, string $kind = self::FULL, bool $quiet = false ): void {
		if ( ! Slots::active( $supplier ) ) {
			return;
		}

		self::release( $supplier );
		self::reset_last( $supplier );

		if ( ! in_array( $kind, array( self::CHANGES, self::OFFERS ), true ) ) {
			$kind = self::FULL;
		}

		$since = self::since( $supplier );

		if ( self::FULL === $kind && $since > 0 ) {
			$kind = self::CHANGES;
		}

		$delta     = self::delta( $supplier );
		$reconcile = self::CHANGES === $kind && $since > 0 && self::legacy_choice( $supplier );
		$fit       = Held::enabled( $supplier );
		$run       = wp_generate_uuid4();
		$rewrite   = self::OFFERS !== $kind && $since > 0 && self::needs_rewrite( $supplier );

		if ( $fit && self::FULL === $kind && Held::seeded( $supplier ) ) {
			Held::cover( $supplier, $run );
		}

		if ( $fit && ! Held::seeded( $supplier ) ) {
			$phase = self::HELD;
		} elseif ( $rewrite ) {
			$phase = self::REWRITE;
		} else {
			$phase = self::FEED;
		}

		$total = 0;

		if ( self::REWRITE === $phase ) {
			$total = self::linked_count( $supplier );
		}

		$state = array(
			'run'         => $run,
			'kind'        => $kind,
			'status'      => self::QUEUED,
			'phase'       => $phase,
			'fit'         => $fit ? 1 : 0,
			'after'       => '',
			'since'       => self::FULL === $kind ? 0 : $since,
			'fetch'       => array(),
			'reconcile'   => $reconcile,
			'choice'      => self::CHANGES === $kind && $since > 0 ? $delta : array( 'added' => array(), 'removed' => array() ),
			'choice_snap' => self::CHANGES === $kind && $since > 0 ? $delta : array( 'added' => array(), 'removed' => array() ),
			'total'       => $total,
			'done'        => 0,
			'as_of'       => 0,
			'catchup'     => 0,
			'phase_at'    => time(),
			'errors'      => 0,
			'message'     => '',
			'started_at'  => time(),
			'updated_at'  => time(),
			'finished_at' => 0,
			'quiet'       => $quiet ? 1 : 0,
			'visible_at'  => self::REWRITE === $phase && ! $quiet ? time() : 0,
		) + array_fill_keys( self::COUNTS, 0 );

		update_option( self::option( $supplier ), $state, false );

		self::schedule( $supplier, $state['run'], 0 );
	}

	/**
	 * Runs a step that was just queued, in this request, until $until.
	 * The async runner on a quiet shop only finishes the first supplier; the rest waited
	 * for the next cron and the log counted that wait as the update.
	 */
	public static function drive( string $supplier, float $until ): void {
		$state = self::stored( $supplier );

		if ( null === $state || self::QUEUED !== $state['status'] ) {
			return;
		}

		$left = (int) floor( $until - microtime( true ) );

		if ( $left < 8 ) {
			return;
		}

		$run = (string) $state['run'];

		as_unschedule_all_actions(
			self::HOOK,
			array(
				'supplier' => $supplier,
				'run'      => $run,
			),
			self::GROUP
		);

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( $left + self::RESERVE );
		}

		// #region agent log
		self::agent_log(
			'drive',
			array(
				'hypothesisId' => 'A',
				'supplier'     => $supplier,
				'left'         => $left,
			)
		);
		// #endregion

		$began = microtime( true );
		self::run( $supplier, $run, min( self::AIM - self::RESERVE, $left ) );

		// #region agent log
		$after = self::stored( $supplier );
		self::agent_log(
			'drive-done',
			array(
				'hypothesisId' => 'A',
				'supplier'     => $supplier,
				'status'       => is_array( $after ) ? (string) $after['status'] : '',
				'ms'           => (int) round( ( microtime( true ) - $began ) * 1000 ),
			)
		);
		// #endregion
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function agent_log( string $message, array $data ): void {
		// #region agent log
		$path = '/Users/Robert/Local Sites/connect-by-code/app/public/.cursor/debug-fcfce3.log';

		if ( ! is_dir( dirname( $path ) ) ) {
			return;
		}

		file_put_contents(
			$path,
			wp_json_encode(
				array(
					'sessionId'    => 'fcfce3',
					'timestamp'    => (int) round( microtime( true ) * 1000 ),
					'location'     => 'class-import.php',
					'message'      => $message,
					'data'         => $data,
					'hypothesisId' => (string) ( $data['hypothesisId'] ?? '' ),
				)
			) . "\n",
			FILE_APPEND
		);
		// #endregion
	}

	/**
	 * Picks up what the server changed since the last finished import. Before one finished there is
	 * nothing to compare with, so this waits for the first full import.
	 *
	 * @return bool Whether a run started.
	 */
	public static function changes( string $supplier ): bool {
		if ( self::busy( $supplier ) || 0 === self::since( $supplier ) ) {
			return false;
		}

		self::start( $supplier, self::CHANGES, true );

		return true;
	}

	/**
	 * Ends an import under way, e.g. when the supplier pauses. The next import starts from the beginning.
	 */
	public static function stop( string $supplier ): void {
		$state = self::stored( $supplier );

		if ( null === $state || ! in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) ) {
			return;
		}

		as_unschedule_all_actions(
			self::HOOK,
			array(
				'supplier' => $supplier,
				'run'      => (string) $state['run'],
			),
			self::GROUP
		);

		$state['status']      = self::FAILED;
		$state['message']     = __( 'Dobavljač je pauziran.', 'connect-by-code' );
		$state['updated_at']  = time();
		$state['finished_at'] = time();

		update_option( self::option( $supplier ), $state, false );
	}

	/**
	 * The import state of a removed supplier.
	 */
	public static function forget( string $supplier ): void {
		delete_option( self::option( $supplier ) );
		delete_option( 'cbc_since_' . $supplier );
		delete_option( self::STORY . $supplier );
		delete_option( self::CHOICE . $supplier );
		delete_option( self::REWRITE_FLAG . $supplier );
		delete_option( self::CONTENT_FP . $supplier );
		Held::forget( $supplier );
	}

	/**
	 * After field / woo / variation mapping changes: next sync rewrites linked products only.
	 */
	public static function request_rewrite( string $supplier ): void {
		global $wpdb;

		update_option( self::REWRITE_FLAG . $supplier, 1, false );

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::products() . ' SET hash = %s WHERE supplier = %s AND product_id > 0', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				'',
				$supplier
			)
		);
	}

	public static function needs_rewrite( string $supplier ): bool {
		return (bool) get_option( self::REWRITE_FLAG . $supplier, false );
	}

	public static function clear_rewrite( string $supplier ): void {
		delete_option( self::REWRITE_FLAG . $supplier );
	}

	/**
	 * Fingerprint of content mapping for the supplier. Empty string when nothing was saved yet.
	 */
	public static function content_fingerprint( string $supplier ): string {
		return (string) get_option( self::CONTENT_FP . $supplier, '' );
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, int>   $woo
	 * @param array<string, mixed> $variations
	 */
	public static function remember_content_fingerprint( string $supplier, array $fields, array $woo, array $variations = array() ): string {
		$fp = md5( (string) wp_json_encode( array( $fields, $woo, $variations ) ) );
		update_option( self::CONTENT_FP . $supplier, $fp, false );

		return $fp;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, int>   $woo
	 * @param array<string, mixed> $variations
	 */
	public static function content_mapping_changed( string $supplier, array $fields, array $woo, array $variations = array() ): bool {
		$previous = self::content_fingerprint( $supplier );
		$next     = md5( (string) wp_json_encode( array( $fields, $woo, $variations ) ) );

		return '' === $previous || ! hash_equals( $previous, $next );
	}

	/**
	 * A new connection has not imported or updated anything yet. A previous
	 * connection of the same supplier leaves its log behind.
	 */
	public static function reset_story( string $supplier ): void {
		update_option( self::STORY . $supplier, self::story_clean( array() ), false );
	}

	/**
	 * The shop changed this supplier's category choice and the hub could not name the difference.
	 * The next change run walks the whole SKU list once.
	 */
	public static function note_choice( string $supplier ): void {
		update_option( self::CHOICE . $supplier, 1, false );
	}

	/**
	 * Categories added to or removed from the choice since the last finished catalog run.
	 * A later save merges into what is still waiting.
	 *
	 * @param list<string> $added
	 * @param list<string> $removed
	 */
	public static function note_delta( string $supplier, array $added, array $removed ): void {
		$current = self::delta( $supplier );
		$added   = self::category_ids( $added );
		$removed = self::category_ids( $removed );
		$next    = array(
			'added'   => array_values( array_diff( array_unique( array_merge( $current['added'], $added ) ), $removed ) ),
			'removed' => array_values( array_diff( array_unique( array_merge( $current['removed'], $removed ) ), $added ) ),
		);

		if ( array() === $next['added'] && array() === $next['removed'] ) {
			delete_option( self::CHOICE . $supplier );
			return;
		}

		update_option( self::CHOICE . $supplier, $next, false );
	}

	/**
	 * Last time this shop wrote new products, and last time it updated existing ones.
	 *
	 * @return array{imported_at: int, imported: int, updated_at: int, updated: int}
	 */
	public static function story( string $supplier ): array {
		$stored = get_option( self::STORY . $supplier, null );

		if ( is_array( $stored ) && array_key_exists( 'imported_at', $stored ) ) {
			return self::story_clean( $stored );
		}

		$story = self::story_from_log( $supplier );

		update_option( self::STORY . $supplier, $story, false );

		return $story;
	}

	/**
	 * Server time of the last finished import; the next change run reads from here.
	 */
	public static function since( string $supplier ): int {
		return (int) get_option( 'cbc_since_' . $supplier, 0 );
	}

	/**
	 * @return array{added: list<string>, removed: list<string>}
	 */
	private static function delta( string $supplier ): array {
		$stored = get_option( self::CHOICE . $supplier, null );

		if ( ! is_array( $stored ) ) {
			return array(
				'added'   => array(),
				'removed' => array(),
			);
		}

		return array(
			'added'   => self::category_ids( $stored['added'] ?? array() ),
			'removed' => self::category_ids( $stored['removed'] ?? array() ),
		);
	}

	private static function legacy_choice( string $supplier ): bool {
		$stored = get_option( self::CHOICE . $supplier, null );

		return true === $stored || 1 === $stored || '1' === $stored;
	}

	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private static function category_ids( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();

		foreach ( $raw as $id ) {
			$id = is_scalar( $id ) ? (string) $id : '';

			if ( preg_match( '/^[A-Za-z0-9_.-]{1,64}$/', $id ) ) {
				$ids[ $id ] = true;
			}
		}

		return array_keys( $ids );
	}

	/**
	 * Drops the difference this run applied. A save during the run stays for the next one.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function settle_choice( string $supplier, array $state ): void {
		if ( ! empty( $state['reconcile'] ) ) {
			if ( self::legacy_choice( $supplier ) ) {
				delete_option( self::CHOICE . $supplier );
			}

			return;
		}

		$done = is_array( $state['choice_snap'] ?? null ) ? $state['choice_snap'] : array();
		$now  = self::delta( $supplier );
		$left = array(
			'added'   => array_values( array_diff( $now['added'], self::category_ids( $done['added'] ?? array() ) ) ),
			'removed' => array_values( array_diff( $now['removed'], self::category_ids( $done['removed'] ?? array() ) ) ),
		);

		if ( array() === $left['added'] && array() === $left['removed'] ) {
			if ( ! self::legacy_choice( $supplier ) ) {
				delete_option( self::CHOICE . $supplier );
			}

			return;
		}

		update_option( self::CHOICE . $supplier, $left, false );
	}

	/**
	 * The first import waits until this time. The wizard uses it when the merchant saves without importing.
	 */
	public static function wait( string $supplier, int $until ): void {
		$all               = self::waiting_all();
		$all[ $supplier ]  = max( time(), $until );
		update_option( self::WAITING, $all, false );
	}

	/**
	 * Unix time the held first import may start, or 0 when this supplier is not waiting.
	 */
	public static function waiting_until( string $supplier ): int {
		return (int) ( self::waiting_all()[ $supplier ] ?? 0 );
	}

	public static function release( string $supplier ): void {
		$all = self::waiting_all();

		if ( ! isset( $all[ $supplier ] ) ) {
			return;
		}

		unset( $all[ $supplier ] );
		update_option( self::WAITING, $all, false );
	}

	/**
	 * @return array<string, int>
	 */
	private static function waiting_all(): array {
		$all = get_option( self::WAITING, array() );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * One step. Action Scheduler passes the args positionally.
	 *
	 * @param mixed $supplier
	 * @param mixed $run
	 */
	public static function run( $supplier, $run, int $budget = 0 ): void {
		$supplier = sanitize_key( (string) $supplier );
		$run      = (string) $run;

		if ( ! self::active( self::stored( $supplier ), $run ) ) {
			return;
		}

		if ( ! self::lock( $supplier ) ) {
			self::schedule( $supplier, $run, self::BUSY );
			return;
		}

		$state = self::stored( $supplier );

		if ( ! self::active( $state, $run ) ) {
			self::unlock( $supplier );
			return;
		}

		$state['status'] = self::RUNNING;
		$started         = microtime( true );
		$budget          = $budget > 0 ? $budget : self::budget();

		self::hush();

		try {
			$state = self::step( $supplier, $state, $started + max( 1, $budget ) );
		} finally {
			self::listen();
		}

		$state['updated_at'] = time();

		if ( self::active( self::stored( $supplier ), $run ) ) {
			update_option( self::option( $supplier ), $state, false );

			if ( self::RUNNING === $state['status'] ) {
				self::schedule( $supplier, $run, $state['errors'] > 0 ? self::RETRY : 0 );
			}

			if ( self::DONE === $state['status'] && $state['as_of'] > 0 && self::OFFERS !== $state['kind'] ) {
				update_option( 'cbc_since_' . $supplier, (int) $state['as_of'], false );
				self::settle_choice( $supplier, $state );
			}

			if ( in_array( $state['status'], array( self::DONE, self::FAILED ), true ) && empty( $state['paused'] ) ) {
				self::report( $supplier, $state );
			}
		}

		self::unlock( $supplier );
		\ConnectByCode\Run\Pump::dispatch();

		if ( ! empty( $state['paused'] ) ) {
			License::refresh( true );
		}
	}

	/**
	 * Runs a step right here when the queue left the import without progress.
	 *
	 * @return bool Whether this request took a step.
	 */
	public static function nudge( string $supplier, int $budget ): bool {
		$state = self::get( $supplier );

		if ( null === $state || ! in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true ) ) {
			return false;
		}

		$due = $state['updated_at'] + ( $state['errors'] > 0 ? self::RETRY : 0 ) + self::STALLED;

		if ( time() < $due ) {
			return false;
		}

		self::run( $supplier, $state['run'], $budget );

		return true;
	}

	/**
	 * Whether an import of the supplier is queued or running.
	 */
	public static function busy( string $supplier ): bool {
		$state = self::stored( $supplier );

		return null !== $state && in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( string $supplier ): ?array {
		$state = get_option( self::option( $supplier ) );

		if ( ! is_array( $state ) || ! isset( $state['run'], $state['status'] ) ) {
			return null;
		}

		return $state + array(
			'kind'        => self::FULL,
			'phase'       => self::FEED,
			'since'       => 0,
			'fetch'       => array(),
			'reconcile'   => false,
			'choice'      => array( 'added' => array(), 'removed' => array() ),
			'choice_snap' => array( 'added' => array(), 'removed' => array() ),
			'removed'     => 0,
			'catchup'     => 0,
			'phase_at'    => 0,
			'fit'         => 0,
			'quiet'       => 0,
			'visible_at'  => 0,
		);
	}

	/**
	 * The state as another request may have just written it.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function stored( string $supplier ): ?array {
		wp_cache_delete( self::option( $supplier ), 'options' );

		return self::get( $supplier );
	}

	/**
	 * Progress for the admin screens, with the labels already in Croatian.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function view( string $supplier ): ?array {
		$state = self::get( $supplier );

		if ( null === $state ) {
			return null;
		}

		$status  = (string) $state['status'];
		$total   = (int) $state['total'];
		$done    = (int) $state['done'];
		$running = in_array( $status, array( self::QUEUED, self::RUNNING ), true );
		$busy    = $running && ( empty( $state['quiet'] ) || (int) $state['visible_at'] > 0 );
		$origin  = (int) $state['visible_at'] > 0 ? (int) $state['visible_at'] : (int) $state['started_at'];
		$end     = $running ? time() : (int) $state['finished_at'];
		$elapsed = max( 0, $end - $origin );
		$paced   = (int) $state['phase_at'] > 0 ? (int) $state['phase_at'] : (int) $state['started_at'];
		$left    = $running && $done > 0 && $total > $done ? (int) round( max( 0, $end - $paced ) / $done * ( $total - $done ) ) : 0;

		$soft = false;

		if ( self::DONE === $status ) {
			$percent = 100;
		} elseif ( $total > 0 ) {
			$percent = min( 100, (int) floor( $done * 100 / $total ) );
		} elseif ( $running ) {
			$soft    = true;
			$percent = 0;
		} else {
			$percent = 0;
		}

		$media = \ConnectByCode\Images\Media_Queue::snapshot( $supplier );
		$phase = self::phase( $state );

		if ( (int) $media['waiting'] > 0 || (int) $media['processed'] > 0 ) {
			$phase = trim( $phase . ' ' . self::media_line( $media ) );
		}

		return array(
			'status'      => $status,
			'kind'        => (string) $state['kind'],
			'label'       => self::label( (string) $state['kind'] ),
			'busy'        => $busy,
			'percent'     => $percent,
			'soft'        => $soft,
			'total'       => $total,
			'done'        => $done,
			'created'     => (int) $state['created'],
			'updated'     => (int) $state['updated'],
			'unchanged'   => (int) $state['unchanged'],
			'skipped'     => (int) $state['skipped'],
			'failed'      => (int) $state['failed'],
			'removed'     => (int) $state['removed'],
			'phase'       => $phase,
			'phase_key'   => (string) $state['phase'],
			'follow'      => (int) $media['waiting'] > 0,
			'media'       => $media,
			'elapsed'     => Format::duration( $elapsed ),
			'remaining'   => $left > 0 ? Format::duration( $left ) : '—',
			'finished_at' => (int) $state['finished_at'],
			'finished'    => Format::moment( (int) $state['finished_at'] ),
		);
	}

	/**
	 * Pages until the budget runs out or the server fails. Offers for products the shop does not have
	 * yet are fetched whole before the next page.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function step( string $supplier, array $state, float $deadline ): array {
		$writer = new Product_Writer( $supplier );

		while ( self::RUNNING === $state['status'] && microtime( true ) < $deadline ) {
			if ( array() !== $state['fetch'] ) {
				$state = self::fetch( $supplier, $state, $writer );
			} elseif ( self::REWRITE === $state['phase'] ) {
				$state = self::rewrite( $supplier, $state, $writer, $deadline );

				// One page per tick so the progress bar can advance between polls.
				if ( self::REWRITE === $state['phase'] ) {
					break;
				}
			} elseif ( self::SWEEP === $state['phase'] ) {
				$state = self::sweep( $supplier, $state, $writer, $deadline );
			} elseif ( self::SKUS === $state['phase'] ) {
				$state = self::skus( $supplier, $state );
			} elseif ( self::HELD === $state['phase'] ) {
				$state = self::seed_held( $supplier, $state, $deadline );

				if ( self::HELD === $state['phase'] || $state['errors'] > 0 ) {
					break;
				}

				if ( self::needs_rewrite( $supplier ) && self::OFFERS !== $state['kind'] && (int) $state['since'] > 0 ) {
					$state          = self::count_phase( $state, self::REWRITE );
					$state['total'] = self::linked_count( $supplier );
				}
			} elseif ( self::ADD === $state['phase'] ) {
				$state = self::choice_add( $supplier, $state, $writer, $deadline );
			} elseif ( self::DROP === $state['phase'] ) {
				$state = self::choice_drop( $supplier, $state, $writer );
			} else {
				$state = self::page( $supplier, $state, $writer, $deadline );
			}

			if ( $state['errors'] > 0 ) {
				break;
			}
		}

		return $state;
	}

	/**
	 * Sends the shop's SKUs before the first narrow feed, so the hub does not treat them as new.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function seed_held( string $supplier, array $state, float $deadline ): array {
		$result = Held::seed( $supplier, $deadline );

		if ( is_wp_error( $result ) ) {
			return self::trouble( $state, $result );
		}

		if ( 1 !== $result ) {
			return $state;
		}

		if ( self::FULL === $state['kind'] && empty( $state['catchup'] ) ) {
			Held::cover( $supplier, (string) $state['run'] );
		}

		$state['phase'] = self::FEED;
		$state['after'] = '';

		return $state;
	}

	/**
	 * fit=1 asks a current hub for the narrow feed. Offers never add products.
	 * An import started against an older hub leaves the query as it was.
	 *
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	private static function feed_query( array $state, array $query, bool $products ): array {
		if ( empty( $state['fit'] ) ) {
			return $query;
		}

		$query['fit'] = 1;

		if ( ! $products && self::OFFERS === $state['kind'] ) {
			$query['new'] = 0;
		}

		return $query;
	}

	/**
	 * One page of the feed: the whole choice, or the changes since the last import.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function page( string $supplier, array $state, Product_Writer $writer, float $deadline ): array {
		Held::flush();

		$full  = self::FULL === $state['kind'] && empty( $state['catchup'] );
		$query = array(
			'after' => $state['after'],
			'limit' => self::PAGE,
		);

		if ( ! $full ) {
			$query['since'] = $state['since'];
		}

		$query = self::feed_query( $state, $query, $full );

		$state['updated_at'] = time();
		update_option( self::option( $supplier ), $state, false );

		$page = Hub_Client::request( 'GET', self::path( $supplier, $full ? 'products' : 'changes' ) . '?' . http_build_query( $query ), null, 20 );

		if ( is_wp_error( $page ) ) {
			return self::trouble( $state, $page );
		}

		$state['errors']  = 0;
		$state['message'] = '';

		$items = is_array( $page['items'] ?? null ) ? $page['items'] : array();

		if ( isset( $page['total'] ) ) {
			$state['total'] = max( 0, (int) $page['total'] );
		}

		if ( 0 === $state['as_of'] ) {
			$state['as_of'] = (int) ( $page['as_of'] ?? 0 );
		}

		if ( (int) $state['total'] > 0 || array() !== $items ) {
			$state = self::reveal( $state );
		}

		$offers = self::OFFERS === $state['kind'];
		$create = ! $offers && ! empty( Settings::get()['create_new'] );
		$seen   = array();
		$cut    = false;

		foreach ( $items as $item ) {
			$sku = is_array( $item ) && is_string( $item['sku'] ?? null ) ? $item['sku'] : '';

			if ( $offers && ( ! is_array( $item ) || in_array( (string) ( $item['part'] ?? '' ), array( 'removed', 'excluded' ), true ) ) ) {
				++$state['done'];

				if ( '' !== $sku ) {
					$state['after'] = $sku;
				}

				if ( microtime( true ) >= $deadline ) {
					$cut = true;
					break;
				}

				continue;
			}

			$result = ! is_array( $item ) ? Product_Writer::FAILED : ( $offers ? $writer->offer( $item ) : self::apply( $writer, $item ) );

			if ( Product_Writer::UNKNOWN !== $result ) {
				++$state[ $result ];
			} elseif ( $create ) {
				$state['fetch'][] = $sku;
			} else {
				++$state[ Product_Writer::SKIPPED ];
			}

			++$state['done'];

			if ( '' !== $sku ) {
				$seen[]         = $sku;
				$state['after'] = $sku;
			}

			if ( microtime( true ) >= $deadline ) {
				$cut = true;
				break;
			}
		}

		if ( $full ) {
			self::mark( $supplier, $state['run'], $seen );
		}

		if ( $cut ) {
			return $state;
		}

		$next = is_string( $page['next'] ?? null ) ? $page['next'] : '';

		if ( '' !== $next ) {
			$state['after'] = $next;
			return $state;
		}

		if ( self::OFFERS === $state['kind'] ) {
			return self::finish( $state );
		}

		return self::after_feed( $state, $full );
	}

	/**
	 * Where a finished feed goes: the whole choice on a first import, the category difference
	 * when the shop changed it, otherwise the end.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function after_feed( array $state, bool $full ): array {
		if ( ! empty( $state['reconcile'] ) && empty( $state['catchup'] ) ) {
			$state['phase'] = self::SKUS;
			$state['after'] = '';

			return self::reveal( $state );
		}

		if ( $full && empty( $state['catchup'] ) ) {
			$state['phase'] = self::SWEEP;
			$state['after'] = '';

			return $state;
		}

		$choice = is_array( $state['choice'] ?? null ) ? $state['choice'] : array();

		if ( array() !== self::category_ids( $choice['added'] ?? array() ) ) {
			return self::count_phase( $state, self::ADD );
		}

		if ( array() !== self::category_ids( $choice['removed'] ?? array() ) ) {
			return self::count_phase( $state, self::DROP );
		}

		return self::finish_or_catchup( $state );
	}

	/**
	 * Starts a phase the progress bar counts on its own.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function count_phase( array $state, string $phase ): array {
		$state['phase']    = $phase;
		$state['after']    = '';
		$state['done']     = 0;
		$state['total']    = 0;
		$state['phase_at'] = time();

		return self::reveal( $state );
	}

	/**
	 * The automatic check stays off the screen until it has a row to write.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function reveal( array $state ): array {
		if ( ! empty( $state['quiet'] ) && (int) ( $state['visible_at'] ?? 0 ) < 1 ) {
			$state['visible_at'] = time();
		}

		return $state;
	}

	/**
	 * Ends the run, or first reads what the hub wrote after this run's first page.
	 * The catch-up keeps the same run, so a long category walk does not leave a second import
	 * to repeat that price list the moment this one finishes.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function finish_or_catchup( array $state ): array {
		if ( ! empty( $state['catchup'] ) || (int) $state['as_of'] < 1 || self::OFFERS === $state['kind'] ) {
			return self::finish( $state );
		}

		$state['catchup']  = 1;
		$state['since']    = (int) $state['as_of'];
		$state['as_of']    = 0;
		$state['after']    = '';
		$state['done']     = 0;
		$state['total']    = 0;
		$state['phase']    = self::FEED;
		$state['phase_at'] = time();

		return $state;
	}

	/**
	 * Full items of categories just added to the choice.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function choice_add( string $supplier, array $state, Product_Writer $writer, float $deadline ): array {
		Held::flush();

		$ids = self::category_ids( ( $state['choice']['added'] ?? array() ) );

		if ( array() === $ids ) {
			$state['choice']['added'] = array();

			return self::after_feed( $state, false );
		}

		$page = Hub_Client::request(
			'GET',
			self::path( $supplier, 'products' ) . '?' . http_build_query(
				self::feed_query(
					$state,
					array(
						'after' => $state['after'],
						'limit' => self::PAGE,
						'only'  => implode( ',', $ids ),
					),
					true
				)
			),
			null,
			20
		);

		if ( is_wp_error( $page ) ) {
			return self::trouble( $state, $page );
		}

		$state['errors']  = 0;
		$state['message'] = '';
		$cut              = false;

		if ( isset( $page['total'] ) ) {
			$state['total'] = max( 0, (int) $page['total'] );
		}

		foreach ( is_array( $page['items'] ?? null ) ? $page['items'] : array() as $item ) {
			$result = is_array( $item ) ? self::apply( $writer, $item ) : Product_Writer::FAILED;

			if ( Product_Writer::UNKNOWN !== $result ) {
				++$state[ $result ];
			}

			if ( is_array( $item ) && is_string( $item['sku'] ?? null ) && '' !== $item['sku'] ) {
				$state['after'] = $item['sku'];
			}

			++$state['done'];

			if ( microtime( true ) >= $deadline ) {
				$cut = true;
				break;
			}
		}

		if ( $cut ) {
			return $state;
		}

		$next = is_string( $page['next'] ?? null ) ? $page['next'] : '';

		if ( '' !== $next ) {
			$state['after'] = $next;

			return $state;
		}

		$state['choice']['added'] = array();
		$state['after']           = '';

		return self::after_feed( $state, false );
	}

	/**
	 * Products of categories just removed from the choice, as the shop already has them.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function choice_drop( string $supplier, array $state, Product_Writer $writer ): array {
		$ids = self::category_ids( $state['choice']['removed'] ?? array() );

		if ( array() === $ids ) {
			return self::finish_or_catchup( $state );
		}

		$page = Hub_Client::request(
			'GET',
			self::path( $supplier, 'skus' ) . '?' . http_build_query(
				array(
					'after'    => $state['after'],
					'limit'    => self::PAGE,
					'only'     => implode( ',', $ids ),
					'anywhere' => 1,
				)
			),
			null,
			20
		);

		if ( is_wp_error( $page ) ) {
			return self::trouble( $state, $page );
		}

		$state['errors']  = 0;
		$state['message'] = '';
		$skus             = array();

		foreach ( is_array( $page['skus'] ?? null ) ? $page['skus'] : array() as $sku ) {
			if ( is_string( $sku ) && '' !== $sku ) {
				$skus[] = $sku;
			}
		}

		$known = array();

		foreach ( self::have( $supplier, $skus ) as $sku ) {
			$known[ strtolower( (string) $sku ) ] = true;
		}

		foreach ( $skus as $sku ) {
			if ( ! isset( $known[ strtolower( $sku ) ] ) ) {
				continue;
			}

			$result = $writer->remove( $sku, Product_Writer::EXCLUDED );

			if ( ! in_array( $result, array( Product_Writer::UNCHANGED, Product_Writer::UNKNOWN ), true ) ) {
				++$state[ $result ];
			}
		}

		if ( array() !== $skus ) {
			$state['after'] = (string) end( $skus );
		}

		$next = is_string( $page['next'] ?? null ) ? $page['next'] : '';

		if ( '' !== $next ) {
			$state['after'] = $next;

			return $state;
		}

		$state['choice']['removed'] = array();

		return self::finish_or_catchup( $state );
	}

	/**
	 * SKUs now in the shop's choice: mark those the shop already has, fetch the ones it does not.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function skus( string $supplier, array $state ): array {
		$page = Hub_Client::request(
			'GET',
			self::path( $supplier, 'skus' ) . '?' . http_build_query(
				array(
					'after' => $state['after'],
					'limit' => self::PAGE,
				)
			),
			null,
			20
		);

		if ( is_wp_error( $page ) ) {
			return self::trouble( $state, $page );
		}

		$state['errors']  = 0;
		$state['message'] = '';

		$skus = array();

		foreach ( is_array( $page['skus'] ?? null ) ? $page['skus'] : array() as $sku ) {
			if ( is_string( $sku ) && '' !== $sku ) {
				$skus[] = $sku;
			}
		}

		$have    = self::have( $supplier, $skus );
		$known   = array();
		$missing = array();

		foreach ( $have as $sku ) {
			$known[ strtolower( (string) $sku ) ] = (string) $sku;
		}

		$seen = array();

		foreach ( $skus as $sku ) {
			$key = strtolower( $sku );

			if ( isset( $known[ $key ] ) ) {
				$seen[] = $known[ $key ];
			} else {
				$missing[] = $sku;
			}
		}

		self::mark( $supplier, $state['run'], $seen );

		$state['fetch'] = $missing;

		if ( array() !== $skus ) {
			$state['after'] = (string) end( $skus );
		}

		$next = is_string( $page['next'] ?? null ) ? $page['next'] : '';

		if ( '' !== $next ) {
			$state['after'] = $next;

			return $state;
		}

		$state['phase'] = self::SWEEP;
		$state['after'] = '';

		return $state;
	}

	/**
	 * Linked products already in the shop for this supplier.
	 */
	private static function linked_count( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND product_id > 0', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$supplier
			)
		);
	}

	/**
	 * Re-applies current field / woo mapping to products already in the shop. Uses hub /items for
	 * batches of linked SKUs only — does not walk the whole catalog choice. One page per call so the
	 * progress bar can move between Action Scheduler steps.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function rewrite( string $supplier, array $state, Product_Writer $writer, float $deadline ): array {
		global $wpdb;

		$table = Schema::products();

		if ( (int) $state['total'] < 1 ) {
			$state['total'] = self::linked_count( $supplier );
			$state          = self::reveal( $state );
		}

		if ( (int) $state['total'] < 1 ) {
			return self::after_rewrite( $supplier, $state );
		}

		$skus = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT sku FROM {$table} WHERE supplier = %s AND product_id > 0 AND sku > %s ORDER BY sku LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$supplier,
				(string) $state['after'],
				self::PAGE
			)
		);

		if ( array() === $skus ) {
			return self::after_rewrite( $supplier, $state );
		}

		$items = self::items( $supplier, $skus );

		if ( is_wp_error( $items ) ) {
			return self::trouble( $state, $items );
		}

		$state['errors']  = 0;
		$state['message'] = '';
		$tick             = 0;

		foreach ( $skus as $sku ) {
			$sku  = (string) $sku;
			$item = $items[ strtolower( $sku ) ] ?? null;

			if ( ! is_array( $item ) || in_array( (string) ( $item['part'] ?? '' ), array( 'removed', 'excluded' ), true ) ) {
				++$state[ Product_Writer::SKIPPED ];
			} else {
				$result = self::apply( $writer, $item );

				if ( Product_Writer::UNKNOWN !== $result ) {
					++$state[ $result ];
				} else {
					++$state[ Product_Writer::SKIPPED ];
				}
			}

			++$state['done'];
			++$tick;
			$state['after']      = $sku;
			$state['updated_at'] = time();

			// Poll every 2s; flush often enough for the bar to climb during a long page.
			if ( 0 === $tick % 5 ) {
				update_option( self::option( $supplier ), $state, false );
			}

			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		update_option( self::option( $supplier ), $state, false );

		return $state;
	}

	/**
	 * Mapping rewrite finished; continue with the normal change feed for this run.
	 * Resets done/total so the feed phase owns a fresh 0→100% bar.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function after_rewrite( string $supplier, array $state ): array {
		self::clear_rewrite( $supplier );

		$state['phase']      = self::FEED;
		$state['after']      = '';
		$state['done']       = 0;
		$state['total']      = 0;
		$state['phase_at']   = time();
		$state['updated_at'] = time();

		update_option( self::option( $supplier ), $state, false );

		return $state;
	}

	/**
	 * After a full feed or a SKU reconcile: linked products the choice did not list, as the server sees
	 * them now. A plain change run has nothing to sweep and ends here.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function sweep( string $supplier, array $state, Product_Writer $writer, float $deadline ): array {
		global $wpdb;

		if ( self::FULL !== $state['kind'] && empty( $state['reconcile'] ) ) {
			return self::finish_or_catchup( $state );
		}

		$skus = $wpdb->get_col( $wpdb->prepare( 'SELECT sku FROM ' . Schema::products() . ' WHERE supplier = %s AND run <> %s AND sku > %s ORDER BY sku LIMIT %d', $supplier, $state['run'], $state['after'], self::SWEEP_PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		if ( array() === $skus ) {
			return self::finish_or_catchup( $state );
		}

		$items = self::items( $supplier, $skus );

		if ( is_wp_error( $items ) ) {
			return self::trouble( $state, $items );
		}

		$state['errors']  = 0;
		$state['message'] = '';

		foreach ( $skus as $sku ) {
			$item   = $items[ strtolower( (string) $sku ) ] ?? array(
				'sku'  => (string) $sku,
				'part' => 'removed',
			);
			$result = self::apply( $writer, $item );

			if ( ! in_array( $result, array( Product_Writer::UNCHANGED, Product_Writer::UNKNOWN ), true ) ) {
				++$state[ $result ];
			}

			$state['after'] = (string) $sku;

			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		return $state;
	}

	/**
	 * Whole items for offers of products the shop does not have yet.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function fetch( string $supplier, array $state, Product_Writer $writer ): array {
		$asked = $state['fetch'];
		$items = self::items( $supplier, $asked );

		if ( is_wp_error( $items ) ) {
			return self::trouble( $state, $items );
		}

		$state['errors']  = 0;
		$state['message'] = '';

		foreach ( $items as $item ) {
			$result = self::apply( $writer, $item );

			if ( Product_Writer::UNKNOWN !== $result ) {
				++$state[ $result ];
			}
		}

		if ( ! empty( $state['reconcile'] ) ) {
			self::mark( $supplier, $state['run'], $asked );
		}

		$state['fetch'] = array();

		return $state;
	}

	/**
	 * @param array<string, mixed> $item A whole item, or one with part offer, removed or excluded.
	 */
	private static function apply( Product_Writer $writer, array $item ): string {
		$sku = is_string( $item['sku'] ?? null ) ? $item['sku'] : '';

		switch ( (string) ( $item['part'] ?? '' ) ) {
			case 'offer':
				return $writer->offer( $item );
			case 'removed':
				return $writer->remove( $sku, Product_Writer::MISSING );
			case 'excluded':
				return $writer->remove( $sku, Product_Writer::EXCLUDED );
		}

		return $writer->write( $item );
	}

	/**
	 * The given SKUs as the server sees them now.
	 *
	 * @param list<string> $skus
	 * @return array<string, array<string, mixed>>|\WP_Error Items by lowercase SKU.
	 */
	private static function items( string $supplier, array $skus ) {
		$body = Hub_Client::request( 'POST', self::path( $supplier, 'items' ), array( 'skus' => array_values( $skus ) ), 30 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$items = array();

		foreach ( is_array( $body['items'] ?? null ) ? $body['items'] : array() as $item ) {
			if ( is_array( $item ) && is_string( $item['sku'] ?? null ) ) {
				$items[ strtolower( $item['sku'] ) ] = $item;
			}
		}

		return $items;
	}

	/**
	 * Clears last-sync badges so only this run's created / updated / deleted stay.
	 */
	private static function reset_last( string $supplier ): void {
		global $wpdb;

		$table = Schema::products();

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last = '' WHERE supplier = %s", $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
	}

	/**
	 * Linked SKUs the shop already has, from a page of choice SKUs.
	 *
	 * @param list<string> $skus
	 * @return list<string>
	 */
	private static function have( string $supplier, array $skus ): array {
		global $wpdb;

		if ( array() === $skus ) {
			return array();
		}

		$table = Schema::products();
		$in    = implode( ', ', array_fill( 0, count( $skus ), '%s' ) );
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT sku FROM {$table} WHERE supplier = %s AND sku IN ({$in})", array_merge( array( $supplier ), $skus ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, placeholders built above.

		return is_array( $found ) ? $found : array();
	}

	/**
	 * Marks the linked products a full import or SKU reconcile saw, so the sweep leaves them alone.
	 *
	 * @param list<string> $skus
	 */
	private static function mark( string $supplier, string $run, array $skus ): void {
		global $wpdb;

		if ( array() === $skus ) {
			return;
		}

		$table = Schema::products();
		$in    = implode( ', ', array_fill( 0, count( $skus ), '%s' ) );

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET run = %s WHERE supplier = %s AND sku IN ({$in})", array_merge( array( $run, $supplier ), $skus ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, placeholders built above.
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function finish( array $state ): array {
		$state['status']      = self::DONE;
		$state['finished_at'] = time();

		return $state;
	}

	/**
	 * Logs how a run ended. A change run that found nothing stays out of the log.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function report( string $supplier, array $state ): void {
		$seconds = max( 0, (int) $state['finished_at'] - (int) $state['started_at'] );

		if ( self::FAILED === $state['status'] ) {
			Log::add( 'import.error', $supplier, (string) $state['message'], 0, 0, $seconds );
			return;
		}

		$created = (int) $state['created'];
		$updated = (int) $state['updated'];
		$removed = (int) $state['removed'];
		$failed  = (int) $state['failed'];
		$full   = self::FULL === $state['kind'];
		$offers = self::OFFERS === $state['kind'];

		if ( ( ! $full && 0 === $created + $updated + $removed + $failed ) || ( $offers && 0 === $updated + $failed ) ) {
			Alerts::clear( 'import', $supplier );
			return;
		}

		$parts = array();

		if ( $created > 0 ) {
			/* translators: %s: new products written into the shop */
			$parts[] = sprintf( __( 'Uvezeno %s novih proizvoda.', 'connect-by-code' ), number_format_i18n( $created ) );
		}

		if ( $updated > 0 ) {
			/* translators: %s: existing products rewritten or whose price or stock was written */
			$parts[] = sprintf( __( 'Ažurirano %s proizvoda.', 'connect-by-code' ), number_format_i18n( $updated ) );
		}

		if ( array() === $parts && $full ) {
			/* translators: %s: products read */
			$parts[] = sprintf( __( 'Prošlo %s proizvoda, bez novih i bez izmjena.', 'connect-by-code' ), number_format_i18n( self::walked( $state ) ) );
		}

		if ( $removed > 0 ) {
			/* translators: %s: products taken out of the shop */
			$parts[] = sprintf( __( 'Uklonjenih iz ponude: %s.', 'connect-by-code' ), number_format_i18n( $removed ) );
		}

		if ( $failed > 0 ) {
			/* translators: %s: products the import could not write */
			$parts[] = sprintf( __( 'Neupisanih: %s.', 'connect-by-code' ), number_format_i18n( $failed ) );
		}

		self::remember_story( $supplier, $offers ? 0 : $created, $updated, time() );
		Log::add( $full ? 'import.full' : 'import.changes', $supplier, implode( ' ', $parts ), 0, 0, $seconds );
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array{imported_at: int, imported: int, updated_at: int, updated: int}
	 */
	private static function story_clean( array $raw ): array {
		return array(
			'imported_at' => max( 0, (int) ( $raw['imported_at'] ?? 0 ) ),
			'imported'    => max( 0, (int) ( $raw['imported'] ?? 0 ) ),
			'updated_at'  => max( 0, (int) ( $raw['updated_at'] ?? 0 ) ),
			'updated'     => max( 0, (int) ( $raw['updated'] ?? 0 ) ),
		);
	}

	/**
	 * @return array{imported_at: int, imported: int, updated_at: int, updated: int}
	 */
	private static function story_from_log( string $supplier ): array {
		global $wpdb;

		$table = Schema::logs();
		$since = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE supplier = %s AND event = 'supplier.added' ORDER BY id DESC LIMIT 1",
				$supplier
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT created_at, message FROM {$table} WHERE supplier = %s AND event IN ('import.full', 'import.changes') AND id > %d ORDER BY id DESC LIMIT 40",
				$supplier,
				$since
			),
			ARRAY_A
		);
		$story = self::story_clean( array() );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$time    = (int) strtotime( (string) $row['created_at'] . ' UTC' );
			$message = (string) $row['message'];
			$created = max( self::logged_count( $message, 'Novih' ), self::logged_count( $message, 'Uvezeno' ) );
			$updated = max( self::logged_count( $message, 'izmijenjenih' ), self::logged_count( $message, 'Ažurirano' ) );

			if ( 0 === $story['imported_at'] && $created > 0 ) {
				$story['imported_at'] = $time;
				$story['imported']    = $created;
			}

			if ( 0 === $story['updated_at'] && $updated > 0 ) {
				$story['updated_at'] = $time;
				$story['updated']    = $updated;
			}

			if ( $story['imported_at'] > 0 && $story['updated_at'] > 0 ) {
				break;
			}
		}

		return $story;
	}

	private static function logged_count( string $message, string $word ): int {
		if ( ! preg_match( '/' . preg_quote( $word, '/' ) . '\s+([\d.\s\x{00A0}]+)/u', $message, $found ) ) {
			return 0;
		}

		return (int) preg_replace( '/\D/', '', $found[1] );
	}

	private static function remember_story( string $supplier, int $created, int $updated, int $time ): void {
		$story = self::story( $supplier );

		if ( $created > 0 ) {
			$story['imported_at'] = $time;
			$story['imported']    = $created;
		}

		if ( $updated > 0 ) {
			$story['updated_at'] = $time;
			$story['updated']    = $updated;
		}

		update_option( self::STORY . $supplier, $story, false );
	}

	/**
	 * A refusal from the server stops the import; anything else waits a minute and tries again.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	private static function trouble( array $state, \WP_Error $error ): array {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		// The server paused the supplier before the shop heard of it; the next license read pauses it here too.
		if ( 'paused' === $error->get_error_code() ) {
			$state['status']      = self::FAILED;
			$state['message']     = $error->get_error_message();
			$state['finished_at'] = time();
			$state['paused']      = true;

			return $state;
		}

		++$state['errors'];
		$state['message'] = $error->get_error_message();

		if ( ( $status >= 400 && $status < 500 && 429 !== $status ) || $state['errors'] >= self::MAX_ERRORS ) {
			$state['status']      = self::FAILED;
			$state['finished_at'] = time();
		}

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	/**
	 * @param array{waiting: int, downloaded: int, processed: int, linked: int, galleries: int, failed: int, rate: float, remaining: int} $media
	 */
	private static function media_line( array $media ): string {
		$line = sprintf(
			/* translators: 1: downloaded photos, 2: processed photos, 3: featured photos, 4: gallery photos, 5: photos still waiting, 6: failed photos */
			__( 'Fotografije: preuzeto %1$s, obrađeno %2$s, naslovnih %3$s, galerija %4$s, na čekanju %5$s, neuspjelo %6$s.', 'connect-by-code' ),
			number_format_i18n( (int) $media['downloaded'] ),
			number_format_i18n( (int) $media['processed'] ),
			number_format_i18n( (int) $media['linked'] ),
			number_format_i18n( (int) $media['galleries'] ),
			number_format_i18n( (int) $media['waiting'] ),
			number_format_i18n( (int) $media['failed'] )
		);

		$missed = (int) ( $media['missed'] ?? 0 );
		$format = (int) ( $media['format'] ?? 0 );
		$plugin = (int) ( $media['plugin'] ?? 0 );

		if ( $missed + $format + $plugin > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: 1: supplier files that were not available, 2: files that were not images, 3: failures inside the plugin */
				__( 'Nedostupno %1$s, neispravan format %2$s, greška plugina %3$s.', 'connect-by-code' ),
				number_format_i18n( $missed ),
				number_format_i18n( $format ),
				number_format_i18n( $plugin )
			);
		}

		if ( (float) ( $media['recent'] ?? 0 ) > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: %s: newly downloaded photos per minute */
				__( 'Novih %s/min.', 'connect-by-code' ),
				number_format_i18n( (float) $media['recent'] * 60, 1 )
			);
		}

		if ( (int) $media['remaining'] > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: %s: estimated time left for photos */
				__( 'Preostalo %s.', 'connect-by-code' ),
				Format::duration( (int) $media['remaining'] )
			);
		}

		if ( (float) ( $media['gap'] ?? 0 ) > 0 ) {
			$line .= ' ' . sprintf(
				/* translators: %s: average seconds between photo batches */
				__( 'Čekanje između batcheva %s s.', 'connect-by-code' ),
				number_format_i18n( (float) $media['gap'], 1 )
			);
		}

		return $line;
	}

	private static function phase( array $state ): string {
		$total   = (int) $state['total'];
		$done    = (int) $state['done'];
		$catchup = ! empty( $state['catchup'] );
		$full    = self::FULL === $state['kind'] && ! $catchup;

		switch ( $state['status'] ) {
			case self::DONE:
				if ( self::OFFERS === $state['kind'] ) {
					return self::summary_offers( $state );
				}

				return self::FULL === $state['kind'] ? self::summary_full( $state ) : self::summary_changes( $state );
			case self::FAILED:
				return sprintf(
					/* translators: %s: reason */
					self::FULL === $state['kind'] ? __( 'Uvoz je zaustavljen: %s', 'connect-by-code' ) : __( 'Sinkronizacija je zaustavljena: %s', 'connect-by-code' ),
					(string) $state['message']
				);
		}

		if ( (int) $state['errors'] > 0 ) {
			/* translators: %s: reason */
			return sprintf( __( '%s Nastavljam za minutu.', 'connect-by-code' ), (string) $state['message'] );
		}

		if ( self::HELD === $state['phase'] ) {
			return __( 'Šaljem šifre koje trgovina vodi.', 'connect-by-code' );
		}

		if ( self::REWRITE === $state['phase'] ) {
			if ( $total > 0 ) {
				return sprintf(
					/* translators: 1: rows rewritten, 2: linked products */
					__( 'Ponovno upisujem postojeće artikle: %1$s od %2$s.', 'connect-by-code' ),
					number_format_i18n( min( $done, $total ) ),
					number_format_i18n( $total )
				);
			}

			return __( 'Ponovno upisujem postojeće artikle zbog novog mapiranja.', 'connect-by-code' );
		}

		if ( self::SKUS === $state['phase'] ) {
			return __( 'Usklađujem odabir: tražim nove artikle i one koji su ispali.', 'connect-by-code' );
		}

		if ( self::ADD === $state['phase'] ) {
			if ( $total > 0 ) {
				return sprintf(
					/* translators: 1: rows walked, 2: rows in the new categories */
					__( 'Uvozim artikle iz novih kategorija: %1$s od %2$s.', 'connect-by-code' ),
					number_format_i18n( min( $done, $total ) ),
					number_format_i18n( $total )
				);
			}

			return __( 'Uvozim artikle iz novih kategorija.', 'connect-by-code' );
		}

		if ( self::DROP === $state['phase'] ) {
			return __( 'Mičem artikle iz kategorija koje više nisu u odabiru.', 'connect-by-code' );
		}

		if ( self::SWEEP === $state['phase'] ) {
			return __( 'Provjeravam proizvode koje dobavljač više ne nudi u odabiru.', 'connect-by-code' );
		}

		if ( 0 === $total ) {
			if ( $full ) {
				return __( 'Uvoz se pokreće.', 'connect-by-code' );
			}

			return self::OFFERS === $state['kind']
				? __( 'Tražim nove cijene i zalihe.', 'connect-by-code' )
				: __( 'Tražim izmjene na serveru.', 'connect-by-code' );
		}

		if ( self::OFFERS === $state['kind'] ) {
			$running = __( 'Upisujem cijene i zalihe: %1$s od %2$s.', 'connect-by-code' );
		} elseif ( $full ) {
			$running = __( 'Upisujem artikle: %1$s od %2$s.', 'connect-by-code' );
		} else {
			$running = __( 'Preuzimam izmjene: %1$s od %2$s.', 'connect-by-code' );
		}

		return sprintf(
			/* translators: 1: done, 2: total */
			$running,
			number_format_i18n( min( $done, $total ) ),
			number_format_i18n( $total )
		);
	}

	private static function label( string $kind ): string {
		if ( self::FULL === $kind ) {
			return __( 'Sinkronizacija svega u tijeku', 'connect-by-code' );
		}

		if ( self::OFFERS === $kind ) {
			return __( 'Cijene i zalihe u tijeku', 'connect-by-code' );
		}

		return __( 'Sinkronizacija u tijeku', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function summary_offers( array $state ): string {
		$updated = (int) $state['updated'];

		if ( 0 === $updated ) {
			return __( 'Cijene i zalihe su već jednake onima kod dobavljača.', 'connect-by-code' );
		}

		/* translators: %s: products whose price or stock was written */
		return sprintf( __( 'Ažurirano %s proizvoda, cijene i zalihe.', 'connect-by-code' ), number_format_i18n( $updated ) );
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function summary_full( array $state ): string {
		$text = sprintf(
			/* translators: 1: products, 2: new, 3: changed, 4: unchanged */
			__( 'Uvoz je završen: %1$s artikala, novih %2$s, izmijenjenih %3$s, bez promjene %4$s.', 'connect-by-code' ),
			number_format_i18n( self::walked( $state ) ),
			number_format_i18n( (int) $state['created'] ),
			number_format_i18n( (int) $state['updated'] ),
			number_format_i18n( (int) $state['unchanged'] )
		);

		if ( (int) $state['removed'] > 0 ) {
			/* translators: %s: products taken out of the shop */
			$text .= ' ' . sprintf( __( 'Uklonjenih iz ponude: %s.', 'connect-by-code' ), number_format_i18n( (int) $state['removed'] ) );
		}

		return $text;
	}

	/**
	 * Rows this run handled. After the closing change pass, done counts only that pass.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function walked( array $state ): int {
		if ( empty( $state['catchup'] ) ) {
			return (int) $state['done'];
		}

		return (int) $state['created'] + (int) $state['updated'] + (int) $state['unchanged'] + (int) $state['skipped'] + (int) $state['failed'];
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function summary_changes( array $state ): string {
		$created = (int) $state['created'];
		$updated = (int) $state['updated'];
		$removed = (int) $state['removed'];

		if ( 0 === $created + $updated + $removed ) {
			return __( 'Sinkronizacija je završena. Trgovina je usklađena sa serverom.', 'connect-by-code' );
		}

		return sprintf(
			/* translators: 1: new, 2: changed, 3: taken out of the shop */
			__( 'Sinkronizacija je završena: novih %1$s, izmijenjenih %2$s, uklonjenih iz ponude %3$s.', 'connect-by-code' ),
			number_format_i18n( $created ),
			number_format_i18n( $updated ),
			number_format_i18n( $removed )
		);
	}

	private static function path( string $supplier, string $part ): string {
		return '/v1/connections/' . rawurlencode( $supplier ) . '/' . $part;
	}

	/**
	 * Queues the step for this run, replacing a step of the same run that is still waiting.
	 */
	private static function schedule( string $supplier, string $run, int $delay ): void {
		$args = array(
			'supplier' => $supplier,
			'run'      => $run,
		);

		as_unschedule_all_actions( self::HOOK, $args, self::GROUP );

		if ( 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, $args, self::GROUP );
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
	}

	/**
	 * @param array<string, mixed>|null $state
	 */
	private static function active( ?array $state, string $run ): bool {
		return null !== $state && $state['run'] === $run && in_array( $state['status'], array( self::QUEUED, self::RUNNING ), true );
	}

	/**
	 * Drops the bookkeeping Woo repeats on every product. The product itself is still saved in full.
	 * Transients collected here are cleared once, when the step ends.
	 */
	private static function hush(): void {
		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );
		wp_suspend_cache_invalidation( true );

		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true );
		}

		$deferrer = self::transients();

		if ( null !== $deferrer ) {
			$deferrer->start_deferring();
		}
	}

	/**
	 * Writes the deferred term counts and product transients, then turns the caches back on.
	 */
	private static function listen(): void {
		$deferrer = self::transients();

		if ( null !== $deferrer ) {
			$deferrer->stop_deferring();
		}

		wp_suspend_cache_invalidation( false );
		wp_defer_comment_counting( false );
		wp_defer_term_counting( false );
	}

	private static function transients(): ?object {
		if ( ! function_exists( 'wc_get_container' ) ) {
			return null;
		}

		$class = \Automattic\WooCommerce\Internal\Caches\ProductTransientsDeferrer::class;

		if ( ! class_exists( $class ) ) {
			return null;
		}

		try {
			$deferrer = wc_get_container()->get( $class );
		} catch ( \Throwable ) {
			return null;
		}

		return is_object( $deferrer ) ? $deferrer : null;
	}

	/**
	 * Image copies and repricing take the same lock, so they never save a product the import is writing.
	 */
	public static function lock( string $supplier ): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $supplier ) ) );
	}

	public static function unlock( string $supplier ): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $supplier ) ) );
	}

	private static function lock_name( string $supplier ): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_import_' . $supplier;
	}

	private static function option( string $supplier ): string {
		return 'cbc_import_' . $supplier;
	}
}
