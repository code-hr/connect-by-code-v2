<?php
/**
 * Attaches queued supplier photos after the product write.
 *
 * Featured images go first, then galleries. Downloads run in parallel up to what this
 * host can hold; resizing stays inside the process. A roomy host may run a few of these
 * at once. A tight host keeps one short run so the shop stays responsive.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Run\Pump;

defined( 'ABSPATH' ) || exit;

class Media_Queue {

	public const HOOK = 'cbc_media';

	private const TRIES = 3;

	private const STALE = 180;

	private static string $token = '';

	private static string $lock = '';

	/** @var array<string, int> */
	private static array $notes = array();

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'poke' ) );
	}

	/**
	 * Lines one run per available slot when photos are still waiting.
	 */
	/**
	 * Drop queued photo work without touching attachments already on the product.
	 */
	public static function settle( string $supplier, string $part ): void {
		global $wpdb;

		$table = Schema::products();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT sku, images FROM {$table} WHERE supplier = %s AND product_id > 0 AND images IS NOT NULL", $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row->supplier = $supplier;
			$decoded = json_decode( (string) $row->images, true );

			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$stage = (string) ( $decoded['stage'] ?? '' );

			if ( 'all' === $part || ( 'gallery' === $part && 'gallery' === $stage ) || ( 'featured' === $part && 'featured' === $stage && empty( $decoded['keep_featured'] ) ) ) {
				self::store( $row, null );
				continue;
			}

			if ( 'gallery' === $part && 'featured' === $stage && count( (array) ( $decoded['entries'] ?? array() ) ) > 1 ) {
				$decoded['entries']      = array_slice( (array) $decoded['entries'], 0, 1 );
				$decoded['keep_gallery'] = true;
				self::store( $row, (string) wp_json_encode( $decoded ) );
			}
		}
	}

	public static function poke(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_single_action' ) || ! self::pending() ) {
			return;
		}

		if ( false === as_next_scheduled_action( self::HOOK, array(), Import::GROUP ) ) {
			as_schedule_single_action( time() + 30, self::HOOK, array(), Import::GROUP );
		}
	}

	/**
	 * An open admin screen keeps photos moving when cron has not picked them up.
	 */
	public static function nudge( int $budget ): void {
		if ( $budget < 1 || ! self::pending() || '' !== self::$lock ) {
			return;
		}

		self::run( 0, $budget );
	}

	/**
	 * @param mixed $slot
	 */
	public static function run( $slot = 0, int $budget = 0 ): void {
		unset( $slot );

		if ( ! self::pending() || ! self::hold() ) {
			return;
		}

		self::$token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'cbc', true );
		$began       = microtime( true );
		$lock        = self::$lock;
		self::mark_gap( $began );
		$deadline    = $began + ( $budget > 0 ? $budget : Pace::budget() );

		try {
			do {
				if ( Pace::tight() && microtime( true ) + 2 > $deadline ) {
					break;
				}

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
			} while ( microtime( true ) < $deadline && self::pending() && ! Pace::tight() );
		} finally {
			self::release();
			self::$token = '';
		}

		self::mark_batch( microtime( true ) - $began, $lock );
		self::poke();
		Pump::dispatch( true );
	}

	public static function pending(): bool {
		global $wpdb;

		$found = $wpdb->get_var(
			'SELECT 1 FROM ' . Schema::products() . " WHERE product_id > 0 AND JSON_UNQUOTE(JSON_EXTRACT(images, '$.stage')) IN ('featured', 'gallery') LIMIT 1" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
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
		$want  = Pace::batch();

		$suppliers = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT supplier FROM {$table} WHERE product_id > 0 AND JSON_UNQUOTE(JSON_EXTRACT(images, '$.stage')) = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$stage
			)
		);

		$buckets = array();

		foreach ( is_array( $suppliers ) ? $suppliers : array() as $supplier ) {
			$picked = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT supplier, sku, product_id, images FROM {$table} WHERE supplier = %s AND product_id > 0 AND JSON_UNQUOTE(JSON_EXTRACT(images, '$.stage')) = %s AND (JSON_EXTRACT(images, '$.claim') IS NULL OR JSON_EXTRACT(images, '$.claim_at') < %d) ORDER BY CAST(JSON_UNQUOTE(JSON_EXTRACT(images, '$.queued')) AS UNSIGNED) DESC, sku DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
					$supplier,
					$stage,
					time() - self::STALE,
					$want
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

		while ( count( $chosen ) < $want ) {
			$took = false;

			foreach ( $buckets as $bucket ) {
				if ( ! isset( $bucket[ $round ] ) ) {
					continue;
				}

				if ( self::claim( $bucket[ $round ] ) ) {
					$chosen[] = $bucket[ $round ];
				}

				$took = true;

				if ( count( $chosen ) >= $want ) {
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
		$work  = array();
		$jobs  = array();
		$hosts = array();

		foreach ( $rows as $row ) {
			$state = self::open( $row );

			if ( null === $state ) {
				continue;
			}

			if ( array() === $state['entries'] ) {
				self::store( $row, null );
				continue;
			}

			$entry = $state['entries'][0];
			$have  = Product_Media::locate( $entry['url'] );
			$key   = self::key( $row );
			$wait  = (int) ( $entry['after'] ?? 0 ) > time();

			$work[ $key ] = $state + array(
				'have' => $have,
				'wait' => $wait,
			);

			if ( $have < 1 && ! $wait && self::room( $hosts, $entry ) ) {
				$jobs[] = self::job( $key, $row, $entry );
			}
		}

		$files = Product_Media::fetch( $jobs );

		foreach ( $work as $key => $state ) {
			self::place_featured( $key, $state, $files[ $key ] ?? '' );
		}
	}

	/**
	 * @param list<object> $rows
	 */
	private static function gallery( array $rows ): void {
		$work      = array();
		$jobs      = array();
		$hosts     = array();
		$downloads = 0;
		$limit     = Pace::batch();

		foreach ( $rows as $row ) {
			$state = self::open( $row );

			if ( null === $state ) {
				continue;
			}

			if ( array() === $state['entries'] ) {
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

				if ( $downloads >= $limit || (int) ( $entry['after'] ?? 0 ) > time() || ! self::room( $hosts, $entry ) ) {
					break;
				}

				++$downloads;
				$state['have'][ $index ] = 0;
				$jobs[]                  = self::job( $key . '#' . $index, $row, $entry );
			}

			$work[ $key ] = $state;

			if ( $downloads >= $limit ) {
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
	private static function place_featured( string $key, array $state, string $file ): void {
		$entries = $state['entries'];
		$entry   = $entries[0];
		$rest    = array_slice( $entries, 1 );
		$id      = (int) $state['have'];

		if ( $id < 1 && ! empty( $state['wait'] ) ) {
			self::store( $state['row'], self::encode( 'featured', array(), $entries, (int) $state['queued'], ! empty( $state['keep_gallery'] ), ! empty( $state['keep_featured'] ) ) );
			return;
		}

		if ( $id < 1 && '' !== $file ) {
			$id = Product_Media::attach( $state['product'], (string) $state['row']->sku, $entry['url'], $file );

			if ( $id > 0 ) {
				self::note( 'downloaded' );
				self::note( 'processed' );
			}
		} elseif ( $id > 0 ) {
			self::note( 'processed' );
		}

		if ( $id < 1 ) {
			if ( 'wait' === Product_Media::cause( $key ) ) {
				$entry['after'] = time() + 5;
				$entries        = array_merge( array( $entry ), $rest );
			} else {
				$tries = (int) $entry['tries'] + 1;

				if ( $tries >= self::TRIES ) {
					self::fail( $key );
					$entries = $rest;
				} else {
					$entry['tries'] = $tries;
					$entry['after'] = time() + min( 30, 2 ** $tries );
					$entries        = array_merge( array( $entry ), $rest );
				}
			}

			if ( array() === $entries ) {
				self::finish( $state['product'], array(), true );
				self::store( $state['row'], null );
				return;
			}

			self::store( $state['row'], self::encode( 'featured', array(), $entries, (int) $state['queued'], ! empty( $state['keep_gallery'] ), ! empty( $state['keep_featured'] ) ) );
			return;
		}

		$state['product']->set_image_id( $id );
		self::note( 'linked' );

		if ( array() === $rest ) {
			$gallery = ! empty( $state['keep_gallery'] ) ? $state['product']->get_gallery_image_ids() : array();
			self::finish( $state['product'], $gallery, false );
			self::store( $state['row'], null );
			return;
		}

		$state['product']->save();
		self::store( $state['row'], self::encode( 'gallery', array(), $rest, (int) $state['queued'], ! empty( $state['keep_gallery'] ), ! empty( $state['keep_featured'] ) ) );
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

				if ( isset( $files[ $key . '#' . $index ] ) ) {
					self::note( 'downloaded' );
				}

				self::note( 'processed' );
				self::note( 'gallery' );
				continue;
			}

			$tries = (int) $entry['tries'] + 1;

			if ( 'wait' === Product_Media::cause( $key . '#' . $index ) ) {
				$entry['after'] = time() + 5;
				$left[]         = $entry;
			} elseif ( $tries < self::TRIES ) {
				$entry['tries'] = $tries;
				$entry['after'] = time() + min( 30, 2 ** $tries );
				$left[]         = $entry;
			} else {
				self::fail( $key . '#' . $index );
			}
		}

		if ( array() !== $left ) {
			self::store( $state['row'], self::encode( 'gallery', $ids, $left, (int) $state['queued'], ! empty( $state['keep_gallery'] ), ! empty( $state['keep_featured'] ) ) );
			return;
		}

		self::finish( $state['product'], $ids, array() === $ids && (int) $state['product']->get_image_id() < 1 );
		self::store( $state['row'], null );
	}

	/**
	 * @param list<int> $gallery_ids
	 */
	private static function finish( \WC_Product $product, array $gallery_ids, bool $empty ): void {
		$featured    = (int) $product->get_image_id();
		$gallery_ids = array_values(
			array_filter(
				array_map( 'intval', $gallery_ids ),
				static function ( int $id ) use ( $featured ): bool {
					return $id > 0 && $id !== $featured;
				}
			)
		);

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

			$next = array(
				'url'   => $entry['url'],
				'hub'   => ! empty( $entry['hub'] ),
				'tries' => (int) ( $entry['tries'] ?? 0 ),
			);

			if ( isset( $entry['after'] ) ) {
				$next['after'] = (int) $entry['after'];
			}

			$entries[] = $next;
		}

		return array(
			'row'          => $row,
			'product'      => $product,
			'keep_gallery'  => ! empty( $decoded['keep_gallery'] ),
			'keep_featured' => ! empty( $decoded['keep_featured'] ),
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
	private static function encode( string $stage, array $ids, array $entries, int $queued, bool $keep_gallery = false, bool $keep_featured = false ): string {
		$payload = array(
			'stage'   => $stage,
			'queued'  => $queued,
			'ids'     => array_values( array_map( 'intval', $ids ) ),
			'entries' => array_values( $entries ),
		);

		if ( $keep_gallery ) {
			$payload['keep_gallery'] = true;
		}

		if ( $keep_featured ) {
			$payload['keep_featured'] = true;
		}

		return (string) wp_json_encode( $payload );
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

	/**
	 * One worker owns the row until it writes the next state, or for three minutes.
	 */
	private static function claim( object $row ): bool {
		global $wpdb;

		if ( '' === self::$token ) {
			return true;
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::products() . " SET images = JSON_SET(images, '$.claim', %s, '$.claim_at', %d) WHERE supplier = %s AND sku = %s AND (JSON_EXTRACT(images, '$.claim') IS NULL OR JSON_EXTRACT(images, '$.claim_at') < %d)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				self::$token,
				time(),
				(string) $row->supplier,
				(string) $row->sku,
				time() - self::STALE
			)
		);

		return 1 === (int) $updated;
	}

	/**
	 * @param array<string, int>                         $hosts
	 * @param array{url: string, hub: bool, tries: int} $entry
	 */
	private static function room( array &$hosts, array $entry ): bool {
		$host = strtolower( (string) wp_parse_url( $entry['url'], PHP_URL_HOST ) );
		$cap  = ! empty( $entry['hub'] ) ? Pace::hub_host() : Pace::public_host();

		if ( '' === $host || ( $hosts[ $host ] ?? 0 ) >= $cap ) {
			return false;
		}

		$hosts[ $host ] = ( $hosts[ $host ] ?? 0 ) + 1;

		return true;
	}

	private static function hold(): bool {
		global $wpdb;

		$slots = Pace::runners();

		for ( $i = 1; $i <= $slots; $i++ ) {
			$name = $wpdb->prefix . 'cbc_media_' . $i;
			$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );

			if ( '1' === (string) $got ) {
				self::$lock = $name;

				return true;
			}
		}

		return false;
	}

	private static function release(): void {
		global $wpdb;

		if ( '' === self::$lock ) {
			return;
		}

		self::flush_notes();
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::$lock ) );
		self::$lock = '';
	}

	/**
	 * New downloads per second over the newest samples that cover at least twenty seconds.
	 *
	 * @param mixed $samples
	 */
	private static function recent_downloads( $samples ): float {
		if ( ! is_array( $samples ) || count( $samples ) < 2 ) {
			return 0.0;
		}

		$last  = end( $samples );
		$first = null;

		foreach ( $samples as $sample ) {
			if ( ! is_array( $sample ) || ! isset( $sample[0], $sample[1] ) ) {
				continue;
			}

			if ( null === $first || ( (int) $last[0] - (int) $sample[0] ) >= 20 ) {
				$first = $sample;
			}
		}

		if ( ! is_array( $first ) || ! is_array( $last ) ) {
			return 0.0;
		}

		$span = (int) $last[0] - (int) $first[0];

		if ( $span < 20 ) {
			return 0.0;
		}

		return max( 0, (int) $last[1] - (int) $first[1] ) / $span;
	}

	/**
	 * @param mixed $values
	 */
	private static function average( $values ): float {
		$values = is_array( $values ) ? array_map( 'floatval', $values ) : array();

		if ( array() === $values ) {
			return 0.0;
		}

		return array_sum( $values ) / count( $values );
	}

	/**
	 * A photo is finished failing. The reason separates a missing supplier file, a file that is not an image, and a failure inside the plugin.
	 */
	private static function fail( string $id ): void {
		self::note( 'failed' );
		$cause = Product_Media::cause( $id );
		self::note( '' === $cause ? 'plugin' : $cause );
	}

	private static function note( string $key ): void {
		self::$notes[ $key ] = ( self::$notes[ $key ] ?? 0 ) + 1;
	}

	private static function flush_notes(): void {
		if ( array() === self::$notes ) {
			return;
		}

		self::write_totals(
			function ( array $all ): array {
				if ( empty( $all['started'] ) ) {
					$all['started'] = time();
				}

				foreach ( self::$notes as $key => $count ) {
					$all[ $key ] = (int) ( $all[ $key ] ?? 0 ) + $count;
				}

				$all['last'] = time();
				$samples     = is_array( $all['downloads'] ?? null ) ? $all['downloads'] : array();
				$samples[]   = array( time(), (int) ( $all['downloaded'] ?? 0 ) );
				$all['downloads'] = array_slice( $samples, -40 );
				self::$notes      = array();

				return $all;
			}
		);
	}

	public static function bytes( int $source, int $original, int $sizes ): void {
		self::$notes['bytes_source']   = ( self::$notes['bytes_source'] ?? 0 ) + max( 0, $source );
		self::$notes['bytes_original'] = ( self::$notes['bytes_original'] ?? 0 ) + max( 0, $original );
		self::$notes['bytes_sizes']    = ( self::$notes['bytes_sizes'] ?? 0 ) + max( 0, $sizes );
		self::$notes['files']          = ( self::$notes['files'] ?? 0 ) + 1;
	}

	public static function span( string $key, float $seconds ): void {
		self::$notes[ $key ] = ( self::$notes[ $key ] ?? 0 ) + (int) round( max( 0, $seconds ) * 1000 );
	}

	private static function mark_gap( float $began ): void {
		self::write_totals(
			function ( array $all ) use ( $began ): array {
				$last = (float) ( $all['batch_end'] ?? 0 );

				if ( $last > 0 ) {
					$gaps   = is_array( $all['gaps'] ?? null ) ? $all['gaps'] : array();
					$gaps[] = round( $began - $last, 2 );
					$all['gaps'] = array_slice( $gaps, -20 );
				}

				$all['batch_start'] = $began;
				$workers            = is_array( $all['workers'] ?? null ) ? $all['workers'] : array();
				$workers[ self::$lock ] = $began;
				$all['workers']     = self::fresh_workers( $workers, $began );

				return $all;
			}
		);
	}

	private static function mark_batch( float $seconds, string $lock ): void {
		$ended = microtime( true );

		self::write_totals(
			function ( array $all ) use ( $seconds, $ended, $lock ): array {
				$all['batch_end']    = $ended;
				$all['last_batch_s'] = round( $seconds, 2 );
				$runs                = is_array( $all['runs'] ?? null ) ? $all['runs'] : array();
				$runs[]              = round( $seconds, 2 );
				$all['runs']         = array_slice( $runs, -20 );
				$workers             = is_array( $all['workers'] ?? null ) ? $all['workers'] : array();

				if ( '' !== $lock ) {
					unset( $workers[ $lock ] );
				}

				$all['workers'] = self::fresh_workers( $workers, $ended );

				return $all;
			}
		);
	}

	/**
	 * @param array<string, float> $workers
	 * @return array<string, float>
	 */
	private static function fresh_workers( array $workers, float $now ): array {
		$live = array();

		foreach ( $workers as $name => $seen ) {
			if ( is_string( $name ) && is_numeric( $seen ) && ( $now - (float) $seen ) < 25 ) {
				$live[ $name ] = (float) $seen;
			}
		}

		return $live;
	}

	/**
	 * @param callable(array<string, mixed>): array<string, mixed> $change
	 */
	private static function write_totals( callable $change ): void {
		global $wpdb;

		$name = $wpdb->prefix . 'cbc_media_totals';
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $name ) );

		if ( '1' !== (string) $got ) {
			return;
		}

		$all = get_option( 'cbc_media_totals', array() );
		$all = is_array( $all ) ? $all : array();

		try {
			update_option( 'cbc_media_totals', $change( $all ), false );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Counts the photo work still queued for one supplier, plus the running totals.
	 *
	 * @return array{waiting: int, featured: int, gallery: int, downloaded: int, processed: int, linked: int, failed: int, rate: float, remaining: int}
	 */
	public static function snapshot( string $supplier ): array {
		global $wpdb;

		$table = Schema::products();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM(JSON_UNQUOTE(JSON_EXTRACT(images, '$.stage')) = 'featured') featured, SUM(JSON_UNQUOTE(JSON_EXTRACT(images, '$.stage')) = 'gallery') gallery FROM {$table} WHERE supplier = %s AND product_id > 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$supplier
			)
		);
		$all      = get_option( 'cbc_media_totals', array() );
		$all      = is_array( $all ) ? $all : array();
		$featured = (int) ( $row->featured ?? 0 );
		$gallery  = (int) ( $row->gallery ?? 0 );
		$waiting  = $featured + $gallery;
		$done     = (int) ( $all['processed'] ?? 0 );
		$elapsed  = max( 1, time() - (int) ( $all['started'] ?? time() ) );
		$rate     = $done > 9 ? $done / $elapsed : 0.0;
		$recent   = self::recent_downloads( $all['downloads'] ?? array() );
		$workers  = is_array( $all['workers'] ?? null ) ? $all['workers'] : array();

		return array(
			'waiting'    => $waiting,
			'featured'   => $featured,
			'gallery'    => $gallery,
			'downloaded' => (int) ( $all['downloaded'] ?? 0 ),
			'processed'  => $done,
			'linked'     => (int) ( $all['linked'] ?? 0 ),
			'galleries'  => (int) ( $all['gallery'] ?? 0 ),
			'failed'     => (int) ( $all['failed'] ?? 0 ),
			'missed'     => (int) ( $all['missed'] ?? 0 ),
			'format'     => (int) ( $all['format'] ?? 0 ),
			'plugin'     => (int) ( $all['plugin'] ?? 0 ),
			'rate'       => $rate,
			'recent'     => $recent,
			'workers'    => count( self::fresh_workers( $workers, microtime( true ) ) ),
			'remaining'  => $recent > 0 ? (int) round( $waiting / $recent ) : 0,
			'gap'        => self::average( $all['gaps'] ?? array() ),
			'batch'      => (float) ( $all['last_batch_s'] ?? 0 ),
			'source'     => (int) ( $all['bytes_source'] ?? 0 ),
			'original'   => (int) ( $all['bytes_original'] ?? 0 ),
			'sizes'      => (int) ( $all['bytes_sizes'] ?? 0 ),
			'download_s' => (int) ( $all['ms_download'] ?? 0 ),
			'attach_s'   => (int) ( $all['ms_attach'] ?? 0 ),
			'files'      => (int) ( $all['files'] ?? 0 ),
		);
	}
}
