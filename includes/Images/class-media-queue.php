<?php
/**
 * Attaches queued supplier photos while products are imported, not after the whole import.
 *
 * Each product row that waits for photos has a due time (cbc_products.images_at). One Action Scheduler
 * run at a time (below prices and catalogs) works through due rows for up to BUDGET seconds, main photos
 * first, newest products first and suppliers taking turns; then it queues itself again, or waits for the
 * next due row. A photo host that asked for a pause, and a photo that failed, only move their own row's due
 * time, so other products and hosts go on. A failed photo is tried again later (RETRY), a known one keeps
 * showing meanwhile, and after TRIES the product keeps the photos it has: nothing valid is dropped for a
 * download that did not work.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Import\Config;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Import\Schema;
use ConnectByCode\Hub\Turn;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

class Media_Queue {

	public const HOOK = 'cbc_media';

	private const BUDGET = 20;

	/** Photos one round asks hosts for; the run repeats rounds until its budget is used. */
	private const BATCH = 8;

	/** Due rows one round looks at, to let suppliers and hosts take turns. */
	private const CANDIDATES = 40;

	private const TRIES = 3;

	/** Seconds before the second and third try of a photo that failed. */
	private const RETRY = array( 600, 1800 );

	/**
	 * After TRIES a photo that failed for a passing reason (timeout, 5xx, a broken file) is asked again
	 * alone, one try per round: after 6 hours, a day, three days, then once a week until it arrives.
	 */
	private const RECOVER = array( 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, WEEK_IN_SECONDS );

	/** A photo the host said does not exist (404/410) is asked again only after this long. */
	private const GONE = 30 * DAY_IN_SECONDS;

	/**
	 * The main photo of a new product waiting to be published (Product_Writer::PHOTO) that the host does
	 * not have: asked again 1, 3 and 7 days after the first 404, then every GONE (2.1.7, owner's decision).
	 */
	private const GONE_WAITING = array( DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, 7 * DAY_IN_SECONDS );

	/** Action Scheduler priority: after prices (5), catalogs (10) and with specifications (15). */
	private const PRIORITY = 15;

	private const LOCK = 'cbc_media_lock';

	/**
	 * Order of the rows (cbc_products.images_rank, indexed with images_at): 0 the main photo of a new product
	 * that waits for it to be published (Product_Writer::PHOTO), 1 other main photos, 2 galleries and retries.
	 */
	private const RANKS = array( 0, 1, 2 );

	/** While main photos of products waiting to be published are due: as import steps, they take turns. */
	private const PUBLISH_PRIORITY = 10;

	/** After a run that broke off (a PHP error, not a photo that failed), the queue waits this long. */
	private const CRASHED = 300;

	/**
	 * Product meta of a photo given up after TRIES: why (gone = the host answered 404/410, the photo does not
	 * exist there; failed = no valid image arrived, e.g. timeouts or 5xx) and when. Absent once all photos
	 * of the product arrived. A product without a mapped photo has neither this nor a queue row.
	 */
	public const LOST = '_cbc_photo_lost';

	public static function boot(): void {
		Product_Media::boot();
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'poke' ) );
	}

	/**
	 * Starts the queue when a row is due and a run is not already lined up.
	 */
	public static function poke(): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) || self::locked() ) {
			return;
		}

		// A run lined up now (or running) takes the new rows; one scheduled for a later retry does not, so a row
		// due now gets its run (next() leaves the later one: it finds nothing and goes). A run that broke off
		// keeps its wait (CRASHED), so the queue is never retried on every request.
		$at = as_next_scheduled_action( self::HOOK, array(), Import::GROUP );

		if ( true === $at || ( is_int( $at ) && ( $at <= time() || null !== self::problem() ) ) ) {
			return;
		}

		self::next();
	}

	public static function run(): void {
		if ( Sync_Hold::active() || ! self::lock() ) {
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;

		// A run for products that wait for their main photo ends once they are done: galleries and retries
		// go after the import that waits (next() queues them at PRIORITY).
		$publishing = self::publishing();

		Import::hush();
		Product_Media::tools();

		$broke = null;

		try {
			do {
				$rows = self::rows();

				if ( array() === $rows ) {
					break;
				}

				self::work( $rows );
				Import::breathe();
			} while ( microtime( true ) < $deadline && ! Turn::pause( self::PRIORITY ) && ! ( $publishing && ! self::publishing() ) );
		} catch ( \Throwable $error ) {
			$broke = $error;
		} finally {
			Import::listen();
			self::unlock();
		}

		if ( null !== $broke ) {
			self::broke( $broke );

			throw $broke; // Action Scheduler keeps it as a failed run.
		}

		if ( null !== self::problem() ) {
			Log::add( 'images.ok' );
		}

		self::next();
	}

	/**
	 * A run broke off: the rows keep their due time (nothing was settled for the round), the next run comes
	 * after CRASHED, not on every request, and the problem shows once on the overview and in the log until a
	 * run goes through.
	 */
	private static function broke( \Throwable $error ): void {
		if ( function_exists( 'as_schedule_single_action' ) && ! self::pending() ) {
			as_schedule_single_action( time() + self::CRASHED, self::HOOK, array(), Import::GROUP, false, self::PRIORITY );
		}

		if ( null === self::problem() ) {
			Log::add(
				'images.error',
				'',
				sprintf(
					/* translators: %s: technical details */
					__( 'Preuzimanje fotografija je prekinuto, novi pokušaj za 5 min. Tehnički podaci: %s', 'connect-by-code' ),
					Calls::clean( get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ')' )
				)
			);
		}
	}

	/**
	 * A run waits in the queue for now (not for a later retry).
	 */
	private static function queued_now(): bool {
		$at = as_next_scheduled_action( self::HOOK, array(), Import::GROUP );

		return is_int( $at ) && $at <= time();
	}

	/**
	 * A run waits in the queue. The run that calls this is itself in progress and does not count (it would
	 * with as_has_scheduled_action()), so a run that ends always leaves the next one behind.
	 */
	private static function pending(): bool {
		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => Import::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
	}

	/**
	 * @return array<string, mixed>|null The open photo problem.
	 */
	private static function problem(): ?array {
		foreach ( Alerts::problems() as $problem ) {
			if ( 'images' === $problem['part'] ) {
				return $problem;
			}
		}

		return null;
	}

	/**
	 * Queues the next run: now when a row is due, else at the first due time.
	 */
	private static function next(): void {
		global $wpdb;

		$at = $wpdb->get_var( 'SELECT MIN(images_at) FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND product_id > 0' . self::working() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, suppliers prepared in working().

		if ( null === $at || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		if ( (int) $at <= time() ) {
			if ( self::queued_now() ) {
				return;
			}

			as_enqueue_async_action( self::HOOK, array(), Import::GROUP, false, Turn::priority( self::publishing() ? self::PUBLISH_PRIORITY : self::PRIORITY ) );
		} elseif ( ! self::pending() ) {
			as_schedule_single_action( (int) $at, self::HOOK, array(), Import::GROUP, false, self::PRIORITY );
		}

		Turn::forget();
	}

	/**
	 * Products whose photo 2.1.0 gave up on (the row no longer waits, the product carries LOST): their link
	 * forgets its hash and the next sync writes them again, which queues the missing photos once more. The
	 * photos they show stay until the new ones are placed.
	 */
	public static function revive(): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.supplier, p.sku FROM ' . Schema::products() . " p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.product_id AND m.meta_key = %s WHERE p.product_id > 0 AND p.images IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Schema and wpdb.
				self::LOST
			)
		);
		$skus = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$skus[ (string) $row->supplier ][] = (string) $row->sku;
		}

		foreach ( $skus as $supplier => $list ) {
			foreach ( array_chunk( $list, 500 ) as $chunk ) {
				Import::request_rewrite( (string) $supplier, $chunk );
			}
		}
	}

	/**
	 * SQL that leaves out paused suppliers (and those whose stock waits to be mapped again): they write nothing
	 * into the shop, photos included. Their rows keep their due time and go on once the supplier works again.
	 */
	private static function working(): string {
		global $wpdb;

		$paused = Slots::halted();

		if ( array() === $paused ) {
			return '';
		}

		return $wpdb->prepare( ' AND supplier NOT IN (' . implode( ', ', array_fill( 0, count( $paused ), '%s' ) ) . ')', $paused ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
	}

	/**
	 * The shop gave a new product that waited for its main photo a photo of its own: the queue leaves the
	 * product, so it is published now if all else holds (Product_Writer::reveal()).
	 */
	private static function merchant_photo( object $row, \WC_Product $product ): void {
		if ( ! self::live( (string) $row->supplier ) ) {
			return;
		}

		Product_Writer::reveal( (string) $row->supplier, (string) $row->sku, $product );
	}

	/**
	 * A main photo of a product waiting to be published is due (index read).
	 */
	public static function publishing(): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_rank = 0 AND images_at <= %d AND product_id > 0' . self::working() . ' LIMIT 1', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, suppliers prepared in working().
	}

	/**
	 * The row's place in the queue (RANKS) from its photo request and its hidden reason.
	 */
	public static function rank( ?string $images, string $hidden ): int {
		if ( null === $images ) {
			return 2;
		}

		$main = str_contains( $images, '"stage":"featured"' );

		if ( Product_Writer::PHOTO === $hidden && ( $main || str_contains( $images, '"main":true' ) ) ) {
			return 0;
		}

		return $main ? 1 : 2;
	}

	/**
	 * rank() in SQL, for an UPDATE that sets it from the row's own columns (wpdb::prepare() format: %% is %).
	 */
	public static function rank_sql(): string {
		return "images_rank = CASE WHEN images IS NULL THEN 2 WHEN hidden = '" . Product_Writer::PHOTO . "' AND (images LIKE '%%\"stage\":\"featured\"%%' OR images LIKE '%%\"main\":true%%') THEN 0 WHEN images LIKE '%%\"stage\":\"featured\"%%' THEN 1 ELSE 2 END";
	}

	/**
	 * Sets one row's rank again after a write that changed only its photos or only its hidden reason.
	 */
	public static function rerank( string $supplier, string $sku ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET ' . self::rank_sql() . ' WHERE supplier = %s AND sku = %s', $supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, rank SQL constant.
	}

	/**
	 * Due rows for one round: main photos of products waiting to be published, other main photos, then the rest;
	 * suppliers take turns.
	 *
	 * @return list<object>
	 */
	private static function rows(): array {
		global $wpdb;

		$table = Schema::products();
		$rows  = array();

		// By rank, the longest due first; each read is a range of the (images_rank, images_at) index.
		foreach ( self::RANKS as $rank ) {
			$need = self::CANDIDATES - count( $rows );

			if ( $need < 1 ) {
				break;
			}

			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT supplier, sku, product_id, images, hidden FROM {$table} WHERE images_rank = %d AND images_at <= %d AND product_id > 0" . self::working() . ' ORDER BY images_at LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
					$rank,
					time(),
					$need
				)
			);

			$rows = array_merge( $rows, is_array( $found ) ? $found : array() );
		}

		$buckets = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$buckets[ (string) $row->supplier ][] = $row;
		}

		$chosen = array();

		while ( count( $chosen ) < self::BATCH && array() !== $buckets ) {
			foreach ( $buckets as $supplier => $list ) {
				$chosen[] = array_shift( $list );

				if ( array() === $list ) {
					unset( $buckets[ $supplier ] );
				} else {
					$buckets[ $supplier ] = $list;
				}

				if ( count( $chosen ) >= self::BATCH ) {
					break;
				}
			}
		}

		return $chosen;
	}

	/**
	 * One round: what each row needs now, the downloads of all of them, then each row's result.
	 *
	 * @param list<object> $rows
	 */
	private static function work( array $rows ): void {
		$plans = array();
		$jobs  = array();
		$room  = self::BATCH;

		foreach ( $rows as $row ) {
			$state = self::open( $row );

			if ( null === $state ) {
				continue;
			}

			$key   = (string) $row->supplier . "\n" . (string) $row->sku;
			$take  = self::taken( $state );
			$plan  = array();

			foreach ( $take as $index => $entry ) {
				$have = Product_Media::locate( $entry['url'] );

				if ( $have > 0 && Product_Media::fresh( $have ) ) {
					$plan[ $index ] = array( 'have' => $have );
					continue;
				}

				if ( $room < 1 ) {
					break;
				}

				--$room;
				$plan[ $index ] = array(
					'have' => $have,
					'job'  => $key . '#' . $index,
				);
				$jobs[]         = array(
					'id'       => $key . '#' . $index,
					'url'      => $entry['url'],
					'hub'      => $entry['hub'],
					'supplier' => (string) $row->supplier,
					'sku'      => (string) $row->sku,
					'have'     => $have,
				);
			}

			$plans[] = array( $state, $plan );
		}

		$got = Product_Media::fetch( $jobs );

		foreach ( $plans as [ $state, $plan ] ) {
			self::settle( $state, $plan, $got );
		}
	}

	/**
	 * Applies a round's results to one row.
	 *
	 * @param array<string, mixed>                              $state
	 * @param array<int, array{have: int, job?: string}>        $plan
	 * @param array<string, array<string, mixed>>               $got
	 */
	private static function settle( array $state, array $plan, array $got ): void {
		// Paused while this round downloaded (2.1.4): nothing more goes into the shop. The row keeps its
		// request and due time and goes on after "Nastavi rad"; what was downloaded is found again by URL.
		if ( ! self::live( (string) $state['row']->supplier ) ) {
			return;
		}

		// A content write asked for other photos while this round downloaded: its request wins. What this
		// round placed stays in the media library and is found again by URL and content.
		if ( ! self::current( $state['row'] ) ) {
			return;
		}

		if ( 'retry' === $state['stage'] ) {
			self::recover( $state, $plan, $got );

			return;
		}

		$retry = array();

		$first   = 'featured' === $state['stage'];
		$product = $state['product'];
		$ids     = $state['ids'];
		$left    = array();
		$lost    = $state['lost'];
		$wait    = 0;

		foreach ( self::taken( $state ) as $index => $entry ) {
			if ( ! isset( $plan[ $index ] ) ) {
				$left[] = $entry; // No room this round: still due now.
				continue;
			}

			$have   = $plan[ $index ]['have'];
			$answer = isset( $plan[ $index ]['job'] ) ? ( $got[ $plan[ $index ]['job'] ] ?? array( 'result' => 'failed' ) ) : array( 'result' => 'known' );
			$id     = 0;

			switch ( $answer['result'] ) {
				case 'known':
					$id = $have;
					break;
				case 'same':
					Product_Media::confirm( $have, $answer );
					$id = $have;
					break;
				case 'alias':
					// A redirect led to a photo the library already has: this URL shows it too.
					$id = (int) $answer['id'];
					Product_Media::claim( $id, $entry['url'] );
					break;
				case 'file':
					$id = Product_Media::place( $product, (string) $state['row']->sku, $entry['url'], $have, $answer );

					// Reached through a redirect: the final address shows the same photo, asked for no more.
					if ( $id > 0 && isset( $answer['final'] ) ) {
						Product_Media::claim( $id, (string) $answer['final'] );
					}
					break;
				case 'held':
					$left[] = $entry;
					$wait   = max( $wait, (int) $answer['wait'] );
					continue 2;
				case 'stale':
					// No longer a photo of the product in the current catalog: the request for it goes, without a
					// wait or a lost mark; the photos the product shows stay (the gallery is not sealed).
					$state['stale'] = true;
					if ( $have < 1 ) {
						continue 2;
					}
					$id = $have;
					break;
			}

			// Failed or gone: a known photo keeps showing (asked again at a later write), a new one is tried again.
			$id = $id > 0 ? $id : $have;

			if ( $id > 0 ) {
				$ids[] = $id;
				continue;
			}

			$tries = (int) $entry['tries'] + 1;

			if ( $tries < self::TRIES ) {
				$entry['tries'] = $tries;
				$left[]         = $entry;
				$wait           = max( $wait, self::RETRY[ $tries - 1 ] );
			} else {
				// Given up for now: the product keeps the photos it has, and this one is asked again later.
				$gone    = 'gone' === $answer['result'];
				$lost    = 'failed' === $lost || ! $gone ? 'failed' : 'gone';
				$retry[] = self::later( $entry + array( 'main' => $first ), $gone, 0, self::waits( $state['row'] ) );
			}
		}

		$state['retry'] = array_merge( $state['retry'], $retry );

		if ( $first ) {
			self::featured( $state, $ids, $left, $lost, $wait );

			return;
		}

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'gallery', $ids, $left, (int) $state['queued'], $lost, $state['retry'] ), time() + $wait );

			return;
		}

		self::finish( $product, $ids, $lost, array() === $state['all'], ! empty( $state['stale'] ) );
		self::rest( array( 'lost' => $lost ) + $state );
	}

	/**
	 * The entries a round works on: the main photo alone first, then the gallery; in a recovery round
	 * only the photos whose time has come.
	 *
	 * @param array<string, mixed> $state
	 * @return array<int, array<string, mixed>>
	 */
	private static function taken( array $state ): array {
		if ( 'featured' === $state['stage'] ) {
			return array_slice( $state['entries'], 0, 1, true );
		}

		if ( 'retry' === $state['stage'] ) {
			return array_filter( $state['entries'], static fn( array $entry ): bool => (int) ( $entry['after'] ?? 0 ) <= time() );
		}

		return $state['entries'];
	}

	/**
	 * A photo given up for now, with the time of its next single try: a passing failure by RECOVER and
	 * its round, a photo the host does not have (404/410) after GONE.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<string, mixed>
	 */
	private static function later( array $entry, bool $gone, int $round, bool $waits = false ): array {
		$after = time() + ( $gone ? self::GONE : self::RECOVER[ min( $round, count( self::RECOVER ) - 1 ) ] );
		$extra = array();

		// A new product waits for this main photo: 1, 3 and 7 days after the first 404, then every GONE.
		if ( $gone && $waits && ! empty( $entry['main'] ) ) {
			$since = ! empty( $entry['gone'] ) && isset( $entry['since'] ) ? (int) $entry['since'] : time();
			$wave  = ! empty( $entry['gone'] ) ? (int) ( $entry['wave'] ?? 0 ) : 0;

			if ( $wave < count( self::GONE_WAITING ) ) {
				$after = max( time() + MINUTE_IN_SECONDS, $since + self::GONE_WAITING[ $wave ] );
			}

			$extra = array(
				'since' => $since,
				'wave'  => $wave + 1,
			);
		}

		return array(
			'url'   => (string) $entry['url'],
			'hub'   => ! empty( $entry['hub'] ),
			'tries' => self::TRIES - 1,
			'main'  => ! empty( $entry['main'] ),
			'gone'  => $gone,
			'round' => $round,
			'after' => $after,
		) + $extra;
	}

	/**
	 * The row's product is new and waits for its main photo to be published.
	 */
	private static function waits( object $row ): bool {
		return Product_Writer::PHOTO === (string) ( $row->hidden ?? '' );
	}

	/**
	 * The row after its photos were placed: done, or waiting for the photos given up for now.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function rest( array $state ): void {
		if ( array() === $state['retry'] ) {
			self::store( $state['row'], null, null );

			return;
		}

		self::store( $state['row'], self::encode( 'retry', array(), $state['retry'], (int) $state['queued'], $state['lost'] ?: 'failed' ), self::due_of( $state['retry'] ) );
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 */
	private static function due_of( array $entries ): int {
		return (int) min( array_map( static fn( array $entry ): int => (int) ( $entry['after'] ?? time() ), $entries ) );
	}

	/**
	 * A recovery round: a photo that arrives takes its place (the main photo replaces the one shown, a
	 * gallery photo is added), nothing the product shows goes before then. A photo that fails again
	 * waits longer; one the host now says it does not have waits GONE.
	 *
	 * @param array<string, mixed>                        $state
	 * @param array<int, array{have: int, job?: string}>  $plan
	 * @param array<string, array<string, mixed>>         $got
	 */
	private static function recover( array $state, array $plan, array $got ): void {
		// The shop set photos of its own while this one waited: they stay, the wait ends.
		if ( Product_Media::merchant_owned( $state['product'] ) ) {
			self::store( $state['row'], null, null );
			self::merchant_photo( $state['row'], $state['product'] );

			return;
		}

		if ( array() === $plan ) {
			self::rest( array( 'retry' => $state['entries'] ) + $state ); // Nothing due yet: only the row's time.

			return;
		}

		$product = $state['product'];
		$left    = array();
		$changed = false;

		foreach ( $state['entries'] as $index => $entry ) {
			if ( ! isset( $plan[ $index ] ) ) {
				$left[] = $entry; // Not yet its time, or no room this round.
				continue;
			}

			$have   = $plan[ $index ]['have'];
			$answer = isset( $plan[ $index ]['job'] ) ? ( $got[ $plan[ $index ]['job'] ] ?? array( 'result' => 'failed' ) ) : array( 'result' => 'known' );
			$id     = 0;

			switch ( $answer['result'] ) {
				case 'known':
					$id = $have;
					break;
				case 'same':
					Product_Media::confirm( $have, $answer );
					$id = $have;
					break;
				case 'alias':
					$id = (int) $answer['id'];
					Product_Media::claim( $id, $entry['url'] );
					break;
				case 'file':
					$id = Product_Media::place( $product, (string) $state['row']->sku, $entry['url'], $have, $answer );

					if ( $id > 0 && isset( $answer['final'] ) ) {
						Product_Media::claim( $id, (string) $answer['final'] );
					}
					break;
				case 'held':
					$entry['after'] = time() + max( 60, (int) $answer['wait'] );
					$left[]         = $entry;
					continue 2;
				case 'stale':
					// Not in the current catalog any more: the wait for it ends, the photos shown stay.
					continue 2;
			}

			$id = $id > 0 ? $id : $have;

			if ( $id < 1 ) {
				$gone   = 'gone' === $answer['result'];
				$left[] = self::later( $entry, $gone, $gone ? 0 : (int) ( $entry['round'] ?? 0 ) + 1, self::waits( $state['row'] ) );
				continue;
			}

			$changed = true;

			if ( ! empty( $entry['main'] ) ) {
				$old = (int) $product->get_image_id();
				$product->set_image_id( $id );
				Product_Media::retire( $product, $old );
				Product_Writer::reveal( (string) $state['row']->supplier, (string) $state['row']->sku, $product );
			} else {
				$product->set_gallery_image_ids( array_values( array_unique( array_merge( array_map( 'intval', $product->get_gallery_image_ids() ), array( $id ) ) ) ) );
			}
		}

		if ( array() === $left ) {
			$product->delete_meta_data( self::LOST );
			$changed = true;
		} else {
			$product->update_meta_data( self::LOST, ( array() === array_filter( $left, static fn( array $entry ): bool => empty( $entry['gone'] ) ) ? 'gone' : 'failed' ) . ':' . time() );
		}

		$product->save();

		self::rest( array( 'retry' => $left ) + $state );
	}

	/**
	 * The main photo's round: it shows at once, the gallery follows in the next rounds.
	 *
	 * @param array<string, mixed>                              $state
	 * @param list<int>                                         $ids
	 * @param list<array{url: string, hub: bool, tries: int}>   $left
	 * @param string                                            $lost '' or why a photo was given up.
	 */
	private static function featured( array $state, array $ids, array $left, string $lost, int $wait ): void {
		$product = $state['product'];
		$rest    = array_slice( $state['entries'], 1 );

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'featured', array(), array_merge( $left, $rest ), (int) $state['queued'], $lost, $state['retry'] ), time() + $wait );

			return;
		}

		if ( array() !== $ids ) {
			$old = (int) $product->get_image_id();
			$product->set_image_id( $ids[0] );
			Product_Media::retire( $product, $old );

			// A new product that waited for its main photo goes out now, if all else still holds (2.1.7).
			Product_Writer::reveal( (string) $state['row']->supplier, (string) $state['row']->sku, $product );
		}

		if ( array() === $rest ) {
			self::finish( $product, array(), $lost, array() === $state['all'], ! empty( $state['stale'] ) );
			self::rest( array( 'lost' => $lost ) + $state );

			return;
		}

		$product->save();
		self::store( $state['row'], self::encode( 'gallery', array(), $rest, (int) $state['queued'], $lost, $state['retry'] ), time() );
	}

	/**
	 * @param list<int> $gallery_ids
	 * @param string    $lost  '' or why a photo was given up: no photo the product has goes.
	 * @param bool      $empty The feed maps no photo at all.
	 * @param bool      $keep  A photo of the request was no longer in the catalog: the gallery is only added to.
	 */
	private static function finish( \WC_Product $product, array $gallery_ids, string $lost, bool $empty, bool $keep = false ): void {
		if ( '' === $lost ) {
			$product->delete_meta_data( self::LOST );
		} else {
			$product->update_meta_data( self::LOST, $lost . ':' . time() );
		}

		if ( $empty ) {
			Product_Media::release_all( $product );
		} elseif ( '' !== $lost || $keep ) {
			$product->set_gallery_image_ids( array_values( array_unique( array_merge( $gallery_ids, array_map( 'intval', $product->get_gallery_image_ids() ) ) ) ) );
		} else {
			Product_Media::seal( $product, $gallery_ids );
		}

		$product->save();
	}

	/**
	 * @return array{row: object, product: \WC_Product, stage: string, queued: int, lost: string, ids: list<int>, entries: list<array{url: string, hub: bool, tries: int}>, all: list<array<string, mixed>>}|null
	 */
	private static function open( object $row ): ?array {
		$product = wc_get_product( (int) $row->product_id );
		$decoded = json_decode( (string) $row->images, true );

		if ( ! $product instanceof \WC_Product || Product_Media::merchant_owned( $product ) || ! is_array( $decoded ) ) {
			self::store( $row, null, null );

			if ( $product instanceof \WC_Product ) {
				self::merchant_photo( $row, $product );
			}

			return null;
		}

		$entries = array();

		foreach ( is_array( $decoded['entries'] ?? null ) ? $decoded['entries'] : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['url'] ?? null ) && '' !== $entry['url'] ) {
				$entries[] = array(
					'url'   => $entry['url'],
					'hub'   => ! empty( $entry['hub'] ),
					'tries' => (int) ( $entry['tries'] ?? 0 ),
				) + array_intersect_key( $entry, array_flip( array( 'main', 'gone', 'round', 'after', 'since', 'wave' ) ) );
			}
		}

		$ids   = array_values( array_filter( array_map( 'intval', is_array( $decoded['ids'] ?? null ) ? $decoded['ids'] : array() ) ) );
		$stage = in_array( $decoded['stage'] ?? '', array( 'featured', 'retry' ), true ) ? (string) $decoded['stage'] : 'gallery';

		// A request to take every photo away holds only when the source confirmed it has none (2.1.4). One
		// without that (made before 2.1.4, when a file of the supplier that did not come looked the same as
		// "no photo") is dropped and the product keeps its photos.
		if ( 'retry' !== $stage && array() === $entries && array() === $ids && empty( $decoded['retry'] ) && empty( $decoded['confirmed'] ) ) {
			self::store( $row, null, null );

			return null;
		}

		return array(
			'row'     => $row,
			'product' => $product,
			'stage'   => $stage,
			'retry'   => array_values( array_filter( is_array( $decoded['retry'] ?? null ) ? $decoded['retry'] : array(), static fn( $entry ): bool => is_array( $entry ) && is_string( $entry['url'] ?? null ) ) ),
			'queued'  => (int) ( $decoded['queued'] ?? 0 ),
			'lost'    => empty( $decoded['lost'] ) ? '' : ( 'gone' === $decoded['lost'] ? 'gone' : 'failed' ),
			'ids'     => $ids,
			'entries' => $entries,
			'all'     => array_merge( $ids, $entries ),
		);
	}

	/**
	 * @param list<int>                                       $ids
	 * @param list<array{url: string, hub: bool, tries: int}> $entries
	 */
	private static function encode( string $stage, array $ids, array $entries, int $queued, string $lost, array $retry = array() ): string {
		return (string) wp_json_encode(
			array(
				'stage'   => $stage,
				'queued'  => $queued,
				'ids'     => array_values( array_map( 'intval', $ids ) ),
				'entries' => array_values( $entries ),
			) + ( '' !== $lost ? array( 'lost' => $lost ) : array() ) + ( array() !== $retry ? array( 'retry' => array_values( $retry ) ) : array() )
		);
	}

	/**
	 * Writes the row's next state only over the state it was read with (a newer request stays).
	 */
	private static function store( object $row, ?string $images, ?int $at ): void {
		global $wpdb;

		// prepare() turns null into '', so NULL is written and compared as SQL.
		$set = null === $images ? 'images = NULL, images_at = NULL, images_rank = 2' : $wpdb->prepare( 'images = %s, images_at = %d', $images, (int) $at ) . ', ' . str_replace( '%%', '%', self::rank_sql() );
		$was = null === $row->images ? 'images IS NULL' : $wpdb->prepare( 'images = %s', (string) $row->images );

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::products() . " SET {$set} WHERE supplier = %s AND sku = %s AND {$was}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, pieces prepared above.
				(string) $row->supplier,
				(string) $row->sku
			)
		);
	}

	/** The configuration revision this run last read its pauses with. */
	private static ?int $revision = null;

	/**
	 * Whether the supplier still works. A pause moves the configuration revision, so the pauses are read
	 * again from the table only when it moved (one query per row otherwise).
	 */
	private static function live( string $supplier ): bool {
		$now = Config::now();

		if ( $now !== self::$revision ) {
			Config::refresh();
			self::$revision = $now;
		}

		return Slots::active( $supplier );
	}

	/**
	 * Whether the row still asks for the photos it was read with, straight from the table.
	 */
	private static function current( object $row ): bool {
		global $wpdb;

		$was = null === $row->images ? 'images IS NULL' : $wpdb->prepare( 'images = %s', (string) $row->images );

		return '1' === (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ' . $was . ' FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, condition prepared above.
				(string) $row->supplier,
				(string) $row->sku
			)
		);
	}

	/**
	 * One run at a time: an option added only when absent, taken over after 5 minutes (a killed run).
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}

		if ( (int) get_option( self::LOCK ) > time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}

		delete_option( self::LOCK );

		return add_option( self::LOCK, time(), '', false );
	}

	private static function locked(): bool {
		return (int) get_option( self::LOCK ) > time() - 5 * MINUTE_IN_SECONDS;
	}

	private static function unlock(): void {
		delete_option( self::LOCK );
	}
}
