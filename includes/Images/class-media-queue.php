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

use ConnectByCode\Import\Import;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Import\Schema;
use ConnectByCode\Hub\Turn;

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

	/** Action Scheduler priority: after prices (5), catalogs (10) and with specifications (15). */
	private const PRIORITY = 15;

	private const LOCK = 'cbc_media_lock';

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

		if ( as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) ) {
			return;
		}

		self::next();
	}

	public static function run(): void {
		if ( Sync_Hold::active() || ! self::lock() ) {
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;

		Import::hush();

		try {
			do {
				$rows = self::rows();

				if ( array() === $rows ) {
					break;
				}

				self::work( $rows );
				Import::breathe();
			} while ( microtime( true ) < $deadline && ! Turn::pause( self::PRIORITY ) );
		} finally {
			Import::listen();
			self::unlock();
		}

		self::next();
	}

	/**
	 * Queues the next run: now when a row is due, else at the first due time.
	 */
	private static function next(): void {
		global $wpdb;

		$at = $wpdb->get_var( 'SELECT MIN(images_at) FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND product_id > 0' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		if ( null === $at || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		if ( (int) $at <= time() ) {
			as_enqueue_async_action( self::HOOK, array(), Import::GROUP, false, Turn::priority( self::PRIORITY ) );
		} elseif ( ! as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) ) {
			as_schedule_single_action( (int) $at, self::HOOK, array(), Import::GROUP, false, self::PRIORITY );
		}

		Turn::forget();
	}

	/**
	 * Due rows for one round: main photos first, then newest; suppliers take turns.
	 *
	 * @return list<object>
	 */
	private static function rows(): array {
		global $wpdb;

		$table = Schema::products();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT supplier, sku, product_id, images FROM {$table} WHERE images_at IS NOT NULL AND images_at <= %d AND product_id > 0 ORDER BY images LIKE '%%\"stage\":\"featured\"%%' DESC, images_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				time(),
				self::CANDIDATES
			)
		);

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
			$take  = 'featured' === $state['stage'] ? array_slice( $state['entries'], 0, 1, true ) : $state['entries'];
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
		// A content write asked for other photos while this round downloaded: its request wins. What this
		// round placed stays in the media library and is found again by URL and content.
		if ( ! self::current( $state['row'] ) ) {
			return;
		}

		$first   = 'featured' === $state['stage'];
		$product = $state['product'];
		$ids     = $state['ids'];
		$left    = array();
		$lost    = $state['lost'];
		$wait    = 0;

		foreach ( $first ? array_slice( $state['entries'], 0, 1, true ) : $state['entries'] as $index => $entry ) {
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
				$lost = true; // Given up: the product keeps the photos it has.
			}
		}

		if ( $first ) {
			self::featured( $state, $ids, $left, $lost, $wait );

			return;
		}

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'gallery', $ids, $left, (int) $state['queued'], $lost ), time() + $wait );

			return;
		}

		self::finish( $product, $ids, $lost, array() === $state['all'] );
		self::store( $state['row'], null, null );
	}

	/**
	 * The main photo's round: it shows at once, the gallery follows in the next rounds.
	 *
	 * @param array<string, mixed>                              $state
	 * @param list<int>                                         $ids
	 * @param list<array{url: string, hub: bool, tries: int}>   $left
	 */
	private static function featured( array $state, array $ids, array $left, bool $lost, int $wait ): void {
		$product = $state['product'];
		$rest    = array_slice( $state['entries'], 1 );

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'featured', array(), array_merge( $left, $rest ), (int) $state['queued'], $lost ), time() + $wait );

			return;
		}

		if ( array() !== $ids ) {
			$old = (int) $product->get_image_id();
			$product->set_image_id( $ids[0] );
			Product_Media::retire( $product, $old );
		}

		if ( array() === $rest ) {
			self::finish( $product, array(), $lost, array() === $state['all'] );
			self::store( $state['row'], null, null );

			return;
		}

		$product->save();
		self::store( $state['row'], self::encode( 'gallery', array(), $rest, (int) $state['queued'], $lost ), time() );
	}

	/**
	 * @param list<int> $gallery_ids
	 * @param bool      $lost  A photo could not be fetched: no photo the product has goes.
	 * @param bool      $empty The feed maps no photo at all.
	 */
	private static function finish( \WC_Product $product, array $gallery_ids, bool $lost, bool $empty ): void {
		if ( $empty ) {
			Product_Media::release_all( $product );
		} elseif ( $lost ) {
			$product->set_gallery_image_ids( array_values( array_unique( array_merge( $gallery_ids, array_map( 'intval', $product->get_gallery_image_ids() ) ) ) ) );
		} else {
			Product_Media::seal( $product, $gallery_ids );
		}

		$product->save();
	}

	/**
	 * @return array{row: object, product: \WC_Product, stage: string, queued: int, lost: bool, ids: list<int>, entries: list<array{url: string, hub: bool, tries: int}>, all: list<array<string, mixed>>}|null
	 */
	private static function open( object $row ): ?array {
		$product = wc_get_product( (int) $row->product_id );
		$decoded = json_decode( (string) $row->images, true );

		if ( ! $product instanceof \WC_Product || Product_Media::merchant_owned( $product ) || ! is_array( $decoded ) ) {
			self::store( $row, null, null );

			return null;
		}

		$entries = array();

		foreach ( is_array( $decoded['entries'] ?? null ) ? $decoded['entries'] : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['url'] ?? null ) && '' !== $entry['url'] ) {
				$entries[] = array(
					'url'   => $entry['url'],
					'hub'   => ! empty( $entry['hub'] ),
					'tries' => (int) ( $entry['tries'] ?? 0 ),
				);
			}
		}

		$ids = array_values( array_filter( array_map( 'intval', is_array( $decoded['ids'] ?? null ) ? $decoded['ids'] : array() ) ) );

		return array(
			'row'     => $row,
			'product' => $product,
			'stage'   => 'featured' === ( $decoded['stage'] ?? '' ) ? 'featured' : 'gallery',
			'queued'  => (int) ( $decoded['queued'] ?? 0 ),
			'lost'    => ! empty( $decoded['lost'] ),
			'ids'     => $ids,
			'entries' => $entries,
			'all'     => array_merge( $ids, $entries ),
		);
	}

	/**
	 * @param list<int>                                       $ids
	 * @param list<array{url: string, hub: bool, tries: int}> $entries
	 */
	private static function encode( string $stage, array $ids, array $entries, int $queued, bool $lost ): string {
		return (string) wp_json_encode(
			array(
				'stage'   => $stage,
				'queued'  => $queued,
				'ids'     => array_values( array_map( 'intval', $ids ) ),
				'entries' => array_values( $entries ),
			) + ( $lost ? array( 'lost' => true ) : array() )
		);
	}

	/**
	 * Writes the row's next state only over the state it was read with (a newer request stays).
	 */
	private static function store( object $row, ?string $images, ?int $at ): void {
		global $wpdb;

		// prepare() turns null into '', so NULL is written and compared as SQL.
		$set = null === $images ? 'images = NULL, images_at = NULL' : $wpdb->prepare( 'images = %s, images_at = %d', $images, (int) $at );
		$was = null === $row->images ? 'images IS NULL' : $wpdb->prepare( 'images = %s', (string) $row->images );

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::products() . " SET {$set} WHERE supplier = %s AND sku = %s AND {$was}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, pieces prepared above.
				(string) $row->supplier,
				(string) $row->sku
			)
		);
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
