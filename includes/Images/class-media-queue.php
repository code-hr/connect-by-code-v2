<?php
/**
 * Attaches queued supplier photos after the product write.
 *
 * One Action Scheduler run resizes at a time. Featured images go first, then galleries.
 * A tick downloads at most four files together, sideloads them, and chains another tick
 * while rows remain.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

class Media_Queue {

	public const HOOK = 'cbc_media';

	private const BUDGET = 20;

	private const BATCH = 4;

	private const TRIES = 3;

	private const LOCK = 'cbc_media_lock';

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'poke' ) );
	}

	/**
	 * Starts the queue when a row is waiting and a run is not already lined up.
	 */
	public static function poke(): void {
		if ( get_transient( self::LOCK ) || ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		if ( as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) || ! self::pending() ) {
			return;
		}

		as_enqueue_async_action( self::HOOK, array(), Import::GROUP );
	}

	public static function run(): void {
		if ( get_transient( self::LOCK ) || ! self::pending() ) {
			return;
		}

		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		$deadline = microtime( true ) + self::BUDGET;

		try {
			do {
				$featured = self::rows( 'featured' );

				if ( array() !== $featured ) {
					self::featured( $featured );
					continue;
				}

				$gallery = self::rows( 'gallery' );

				if ( array() === $gallery ) {
					break;
				}

				self::gallery( $gallery );
			} while ( microtime( true ) < $deadline && self::pending() );
		} finally {
			delete_transient( self::LOCK );
		}

		if ( self::pending() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), Import::GROUP );
		}
	}

	private static function pending(): bool {
		global $wpdb;

		$found = $wpdb->get_var(
			'SELECT 1 FROM ' . Schema::products() . " WHERE product_id > 0 AND images IS NOT NULL AND ( images LIKE '%\"stage\":\"featured\"%' OR images LIKE '%\"stage\":\"gallery\"%' ) LIMIT 1" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
		);

		return '1' === (string) $found;
	}

	/**
	 * Next batch for this stage. One newest row from each supplier, then a second round, until four.
	 * Rows without a queued time stay behind every row that has one.
	 *
	 * @return list<object>
	 */
	private static function rows( string $stage ): array {
		global $wpdb;

		$table = Schema::products();
		$like  = '%"stage":"' . $stage . '"%';

		$suppliers = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT supplier FROM {$table} WHERE product_id > 0 AND images LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$like
			)
		);

		$buckets = array();

		foreach ( is_array( $suppliers ) ? $suppliers : array() as $supplier ) {
			$picked = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT supplier, sku, product_id, images FROM {$table} WHERE supplier = %s AND product_id > 0 AND images LIKE %s ORDER BY CAST(JSON_UNQUOTE(JSON_EXTRACT(images, '$.queued')) AS UNSIGNED) DESC, sku DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
					$supplier,
					$like,
					self::BATCH
				)
			);

			if ( is_array( $picked ) && array() !== $picked ) {
				$buckets[] = $picked;
			}
		}

		usort(
			$buckets,
			static function ( array $a, array $b ): int {
				return self::queued_of( $b[0] ) <=> self::queued_of( $a[0] );
			}
		);

		$chosen = array();
		$round  = 0;

		while ( count( $chosen ) < self::BATCH ) {
			$took = false;

			foreach ( $buckets as $bucket ) {
				if ( ! isset( $bucket[ $round ] ) ) {
					continue;
				}

				$chosen[] = $bucket[ $round ];
				$took    = true;

				if ( count( $chosen ) >= self::BATCH ) {
					break 2;
				}
			}

			if ( ! $took ) {
				break;
			}

			++$round;
		}

		return $chosen;
	}

	private static function queued_of( object $row ): int {
		$decoded = json_decode( (string) $row->images, true );

		return is_array( $decoded ) ? (int) ( $decoded['queued'] ?? 0 ) : 0;
	}

	/**
	 * @param list<object> $rows
	 */
	private static function featured( array $rows ): void {
		$work = array();
		$jobs = array();

		foreach ( $rows as $row ) {
			$state = self::open( $row );

			if ( null === $state ) {
				continue;
			}

			if ( array() === $state['entries'] ) {
				self::finish( $state['product'], array(), true );
				self::store( $row, null );
				continue;
			}

			$entry = $state['entries'][0];
			$have  = Product_Media::locate( $entry['url'] );
			$key   = self::key( $row );

			$work[ $key ] = $state + array( 'have' => $have );

			if ( $have < 1 ) {
				$jobs[] = self::job( $key, $row, $entry );
			}
		}

		$files = Product_Media::fetch( $jobs );

		foreach ( $work as $key => $state ) {
			self::place_featured( $state, $files[ $key ] ?? '' );
		}
	}

	/**
	 * @param list<object> $rows
	 */
	private static function gallery( array $rows ): void {
		$work      = array();
		$jobs      = array();
		$downloads = 0;

		foreach ( $rows as $row ) {
			$state = self::open( $row );

			if ( null === $state ) {
				continue;
			}

			if ( array() === $state['entries'] ) {
				self::finish( $state['product'], $state['ids'], array() === $state['ids'] );
				self::store( $row, null );
				continue;
			}

			$key           = self::key( $row );
			$state['have'] = array();

			foreach ( $state['entries'] as $index => $entry ) {
				$found = Product_Media::locate( $entry['url'] );

				if ( $found > 0 ) {
					$state['have'][ $index ] = $found;
					continue;
				}

				if ( $downloads >= self::BATCH ) {
					break;
				}

				++$downloads;
				$state['have'][ $index ] = 0;
				$jobs[]                  = self::job( $key . '#' . $index, $row, $entry );
			}

			$work[ $key ] = $state;

			if ( $downloads >= self::BATCH ) {
				break;
			}
		}

		$files = Product_Media::fetch( $jobs );

		foreach ( $work as $key => $state ) {
			self::place_gallery( $key, $state, $files );
		}
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function place_featured( array $state, string $file ): void {
		$entries = $state['entries'];
		$entry   = $entries[0];
		$rest    = array_slice( $entries, 1 );
		$id      = (int) $state['have'];

		if ( $id < 1 && '' !== $file ) {
			$id = Product_Media::attach( $state['product'], (string) $state['row']->sku, $entry['url'], $file );
		}

		if ( $id < 1 ) {
			$tries = (int) $entry['tries'] + 1;

			if ( $tries >= self::TRIES ) {
				$entries = $rest;
			} else {
				$entry['tries'] = $tries;
				$entries        = array_merge( array( $entry ), $rest );
			}

			if ( array() === $entries ) {
				self::finish( $state['product'], array(), true );
				self::store( $state['row'], null );
				return;
			}

			self::store( $state['row'], self::encode( 'featured', array(), $entries, (int) $state['queued'] ) );
			return;
		}

		$state['product']->set_image_id( $id );

		if ( array() === $rest ) {
			self::finish( $state['product'], array(), false );
			self::store( $state['row'], null );
			return;
		}

		$state['product']->save();
		self::store( $state['row'], self::encode( 'gallery', array(), $rest, (int) $state['queued'] ) );
	}

	/**
	 * @param array<string, mixed>    $state
	 * @param array<string, string>   $files
	 */
	private static function place_gallery( string $key, array $state, array $files ): void {
		$left = array();
		$ids  = $state['ids'];

		foreach ( $state['entries'] as $index => $entry ) {
			if ( ! array_key_exists( $index, $state['have'] ) ) {
				$left[] = $entry;
				continue;
			}

			$id = (int) $state['have'][ $index ];

			if ( $id < 1 ) {
				$file = $files[ $key . '#' . $index ] ?? '';
				$id   = '' !== $file ? Product_Media::attach( $state['product'], (string) $state['row']->sku, $entry['url'], $file ) : 0;
			}

			if ( $id > 0 ) {
				$ids[] = $id;
				continue;
			}

			$tries = (int) $entry['tries'] + 1;

			if ( $tries < self::TRIES ) {
				$entry['tries'] = $tries;
				$left[]         = $entry;
			}
		}

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'gallery', $ids, $left, (int) $state['queued'] ) );
			return;
		}

		self::finish( $state['product'], $ids, array() === $ids && (int) $state['product']->get_image_id() < 1 );
		self::store( $state['row'], null );
	}

	/**
	 * @param list<int> $gallery_ids
	 */
	private static function finish( \WC_Product $product, array $gallery_ids, bool $empty ): void {
		if ( $empty ) {
			Product_Media::release_all( $product );
		} else {
			Product_Media::seal( $product, $gallery_ids );
		}

		$product->save();
	}

	/**
	 * @return array{row: object, product: \WC_Product, queued: int, ids: list<int>, entries: list<array{url: string, hub: bool, tries: int}>}|null
	 */
	private static function open( object $row ): ?array {
		$product = wc_get_product( (int) $row->product_id );

		if ( ! $product instanceof \WC_Product ) {
			self::store( $row, null );
			return null;
		}

		if ( Product_Media::merchant_owned( $product ) ) {
			self::store( $row, null );
			return null;
		}

		$decoded = json_decode( (string) $row->images, true );

		if ( ! is_array( $decoded ) ) {
			self::store( $row, null );
			return null;
		}

		$entries = array();

		foreach ( is_array( $decoded['entries'] ?? null ) ? $decoded['entries'] : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['url'] ?? null ) || '' === $entry['url'] ) {
				continue;
			}

			$entries[] = array(
				'url'   => $entry['url'],
				'hub'   => ! empty( $entry['hub'] ),
				'tries' => (int) ( $entry['tries'] ?? 0 ),
			);
		}

		return array(
			'row'     => $row,
			'product' => $product,
			'queued'  => (int) ( $decoded['queued'] ?? 0 ),
			'ids'     => array_values( array_filter( array_map( 'intval', is_array( $decoded['ids'] ?? null ) ? $decoded['ids'] : array() ) ) ),
			'entries' => $entries,
		);
	}

	/**
	 * @param array{url: string, hub: bool, tries: int} $entry
	 * @return array{id: string, url: string, hub: bool, supplier: string, sku: string}
	 */
	private static function job( string $id, object $row, array $entry ): array {
		return array(
			'id'       => $id,
			'url'      => $entry['url'],
			'hub'      => $entry['hub'],
			'supplier' => (string) $row->supplier,
			'sku'      => (string) $row->sku,
		);
	}

	/**
	 * @param list<int>                                       $ids
	 * @param list<array{url: string, hub: bool, tries: int}> $entries
	 */
	private static function encode( string $stage, array $ids, array $entries, int $queued ): string {
		return (string) wp_json_encode(
			array(
				'stage'   => $stage,
				'queued'  => $queued,
				'ids'     => array_values( array_map( 'intval', $ids ) ),
				'entries' => array_values( $entries ),
			)
		);
	}

	private static function store( object $row, ?string $images ): void {
		global $wpdb;

		$wpdb->update(
			Schema::products(),
			array( 'images' => $images ),
			array(
				'supplier' => (string) $row->supplier,
				'sku'      => (string) $row->sku,
			)
		);
	}

	private static function key( object $row ): string {
		return (string) $row->supplier . "\n" . (string) $row->sku;
	}
}
