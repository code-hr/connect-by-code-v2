<?php
/**
 * Catalog / prices job: download (quota), JSONL, batched Woo writes, prune.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\License\License_Service;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Plugin;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Suppliers\Msan;
use ConnectByCode\Suppliers\Supplier_Repository;
use ConnectByCode\Support\Trace;

defined( 'ABSPATH' ) || exit;

class Runner {

	public const BATCH_CATALOG = 25;
	public const BATCH_PRICES  = 40;

	public const STUCK_QUEUED  = 5 * MINUTE_IN_SECONDS;
	public const STUCK_ACTIVE  = 20 * MINUTE_IN_SECONDS;

	/**
	 * Download only. JSONL prepare and Woo writes happen in later requests.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function start( int $supplier_id, string $type, bool $force_download = false ) {
		$type  = 'prices' === $type ? 'prices' : 'catalog';
		$block = License_Service::sync_block();

		if ( is_wp_error( $block ) ) {
			return $block;
		}

		$row = self::row( $supplier_id );

		if ( ! $row ) {
			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		self::recover_stuck( $row, $type );
		$row = self::row( $supplier_id ) ?: $row;

		$status = (string) ( self::state( $row, $type )['status'] ?? 'idle' );

		if ( in_array( $status, array( 'downloading', 'preparing', 'running' ), true ) ) {
			return self::public_state( $row, $type );
		}

		if ( ! Wizard_Controller::is_enabled( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() ) ) {
			return new \WP_Error( 'cbc_sync_paused', __( 'Dobavljač je pauziran.', 'connect-by-code' ) );
		}

		$need_catalog = self::prices_need_catalog_error( $row, $type );

		if ( $need_catalog ) {
			return $need_catalog;
		}

		$need_categories = self::catalog_needs_categories_error( $row, $type );

		if ( $need_categories ) {
			return $need_categories;
		}

		$busy = self::sibling_busy_error( $row, $type );

		if ( $busy ) {
			return $busy;
		}

		if ( ! Scheduler::has_lock( $supplier_id, $type ) && ! Scheduler::acquire_lock( $supplier_id, $type, $row ) ) {
			return self::public_state( $row, $type );
		}

		Trace::begin( $row, $type );
		self::put_state(
			$row,
			$type,
			array(
				'status'   => 'downloading',
				'cursor'   => 0,
				'total'    => 0,
				'file'     => '',
				'last_run' => current_time( 'mysql' ),
				'stats'    => self::empty_stats(),
				'error'    => '',
				'source'   => '',
			)
		);
		Trace::write( 'sync.start', array() );

		$source = self::maybe_download( $row, $type, $force_download );

		if ( is_wp_error( $source ) ) {
			self::fail( $row, $type, $source->get_error_message() );
			Trace::end();

			return $source;
		}

		$row = self::row( $supplier_id );

		if ( ! $row ) {
			Trace::end();

			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		self::log_feed_source( $row, $type, $source );
		Trace::write( 'download.source', array( 'source' => $source ) );
		self::put_state( $row, $type, array( 'status' => 'preparing', 'source' => $source ) );
		Trace::end();

		return self::public_state( self::row( $supplier_id ) ?: $row, $type );
	}

	/**
	 * Build JSONL. Does not write Woo products.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function prepare( int $supplier_id, string $type ) {
		$type = 'prices' === $type ? 'prices' : 'catalog';
		$row  = self::row( $supplier_id );

		if ( ! $row ) {
			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		self::recover_stuck( $row, $type );
		$row    = self::row( $supplier_id ) ?: $row;
		$state  = self::state( $row, $type );
		$status = (string) ( $state['status'] ?? 'idle' );
		$file   = (string) ( $state['file'] ?? '' );

		if ( 'running' === $status && '' !== $file && is_readable( $file ) ) {
			return self::public_state( $row, $type );
		}

		if ( 'idle' === $status ) {
			return self::public_state( $row, $type );
		}

		Trace::begin( $row, $type );
		self::put_state( $row, $type, array( 'status' => 'preparing' ) );
		Trace::write( 'sync.prepare', array( 'status' => $status ) );

		$jsonl = Feed::prepare( $row, $type );

		if ( is_wp_error( $jsonl ) ) {
			self::fail( $row, $type, $jsonl->get_error_message() );
			Trace::end();

			return $jsonl;
		}

		$total = Feed::line_count( $jsonl );
		$row   = self::row( $supplier_id ) ?: $row;
		$guard = self::feed_guard_message( $row, $type, $total );

		if ( '' !== $guard ) {
			self::fail( $row, $type, $guard );
			Trace::end();

			return new \WP_Error( 'cbc_sync_short', $guard );
		}

		self::put_state(
			$row,
			$type,
			array(
				'status' => 'running',
				'cursor' => 0,
				'total'  => $total,
				'file'   => $jsonl,
				'stats'  => self::empty_stats(),
				'error'  => '',
			)
		);
		Trace::end();

		return self::public_state( self::row( $supplier_id ) ?: $row, $type );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function batch( int $supplier_id, string $type ) {
		$type = 'prices' === $type ? 'prices' : 'catalog';
		$row  = self::row( $supplier_id );

		if ( ! $row ) {
			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		self::recover_stuck( $row, $type );
		$row = self::row( $supplier_id ) ?: $row;

		$state  = self::state( $row, $type );
		$status = (string) ( $state['status'] ?? 'idle' );
		$file   = (string) ( $state['file'] ?? '' );
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$total  = (int) ( $state['total'] ?? 0 );
		$limit  = 'prices' === $type ? self::BATCH_PRICES : self::BATCH_CATALOG;
		$stats  = is_array( $state['stats'] ?? null ) ? $state['stats'] : self::empty_stats();

		if ( 'idle' === $status ) {
			return self::public_state( $row, $type );
		}

		if ( in_array( $status, array( 'queued', 'downloading', 'preparing' ), true ) && ( '' === $file || ! is_readable( $file ) ) ) {
			return self::public_state( $row, $type );
		}

		if ( '' === $file || ! is_readable( $file ) ) {
			Trace::begin( $row, $type );
			self::fail( $row, $type, __( 'Pripremljena datoteka nije pronađena.', 'connect-by-code' ) );
			Trace::end();

			return new \WP_Error( 'cbc_sync_file', __( 'Pripremljena datoteka nije pronađena.', 'connect-by-code' ) );
		}

		Trace::begin( $row, $type );

		$items = Feed::read_batch( $file, $cursor, $limit );

		foreach ( $items as $item ) {
			try {
				$result = Product_Writer::write( $row, $item, $type );
				$action = (string) ( $result['action'] ?? 'skipped' );
				$stats[ $action ] = (int) ( $stats[ $action ] ?? 0 ) + 1;
			} catch ( \Throwable $e ) {
				$stats['errors'] = (int) ( $stats['errors'] ?? 0 ) + 1;
				$sku             = (string) ( $item['sku'] ?? '' );

				Log_Store::write(
					array(
						'supplier_id'   => (int) ( $row['id'] ?? 0 ),
						'supplier_slug' => (string) ( $row['slug'] ?? '' ),
						'supplier_name' => (string) ( $row['name'] ?? '' ),
						'event'         => 'import.error',
						'level'         => Log_Store::LEVEL_ERROR,
						'message'       => sprintf(
							'%s: %s',
							'' !== $sku ? $sku : __( '(bez SKU)', 'connect-by-code' ),
							$e->getMessage()
						),
						'context'       => array(
							'type' => $type,
							'sku'  => $sku,
						),
					)
				);
			}
		}

		$cursor += count( $items );
		$done    = $cursor >= $total || array() === $items;
		$guard   = '';
		$seen    = array();

		if ( $done ) {
			$seen  = Feed::seen_skus( $supplier_id, $type );
			$guard = self::feed_guard_message( $row, $type, count( $seen ) );
		}

		if ( $done && '' === $guard && 'catalog' === $type ) {
			$policy = Plugin_Settings::import_policy();
			$prune  = Product_Writer::prune(
				$row,
				$seen,
				(string) ( $policy['missing_action'] ?? 'leave' )
			);
			$stats['drafted']        = (int) ( $prune['drafted'] ?? 0 );
			$stats['trashed']        = (int) ( $prune['trashed'] ?? 0 ) + (int) ( $prune['deleted'] ?? 0 );
			$stats['offers_removed'] = (int) ( $prune['offers_removed'] ?? 0 );
		}

		if ( $done && '' === $guard && 'prices' === $type ) {
			$absent = Product_Writer::mark_absent_from_prices( $row, $seen );
			$stats['drafted'] = (int) ( $stats['drafted'] ?? 0 ) + (int) ( $absent['drafted'] ?? 0 );
			$stats['trashed'] = (int) ( $stats['trashed'] ?? 0 ) + (int) ( $absent['trashed'] ?? 0 );
		}

		$patch = array(
			'status'   => $done ? 'idle' : 'running',
			'cursor'   => $cursor,
			'total'    => $total,
			'stats'    => $stats,
			'last_run' => current_time( 'mysql' ),
			'error'    => $guard,
			'file'     => $file,
		);

		if ( $done && 'catalog' === $type ) {
			$patch['completed'] = current_time( 'mysql' );
		}

		if ( $done && '' === $guard ) {
			$patch['trusted_total']     = $total;
			$patch['trusted_selection'] = self::selection_signature( $row );
		}

		self::put_state( $row, $type, $patch );

		if ( $done ) {
			Trace::write(
				'sync.done',
				array(
					'source' => (string) ( $state['source'] ?? '' ),
					'cursor' => $cursor,
					'total'  => $total,
					'stats'  => $stats,
				)
			);
			Scheduler::bump_schedule( $supplier_id, $type );
			Scheduler::release_lock( $supplier_id, $type );

			if ( '' !== $guard ) {
				self::log_feed_guard( $row, $type, $guard );
			} else {
				self::log_done( $row, $type, $stats );
			}
			$prices_follow = self::maybe_enqueue_first_prices( $supplier_id, $type );

			if ( ! $prices_follow ) {
				self::consume_prepared_catalog( $supplier_id );
			}
		}

		Trace::end();

		return self::public_state( self::row( $supplier_id ) ?: $row, $type );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function public_state( array $row, string $type ): array {
		$state   = self::state( $row, $type );
		$last    = (string) ( $state['last_run'] ?? '' );
		$next_ts = Scheduler::next_scheduled( (int) ( $row['id'] ?? 0 ), $type );
		$next    = $next_ts > 0 ? wp_date( 'Y-m-d H:i:s', $next_ts ) : '';
		$badge   = Wizard_Controller::display_status_view( $row );
		$status  = (string) ( $state['status'] ?? 'idle' );
		$out     = array(
			'status'           => $status,
			'cursor'           => (int) ( $state['cursor'] ?? 0 ),
			'total'            => (int) ( $state['total'] ?? 0 ),
			'last_run'         => $last,
			'last_run_label'   => self::format_when( $last ),
			'next_run'         => $next,
			'next_run_label'   => self::format_when( $next ),
			'row_status'       => (string) $badge['key'],
			'row_status_class' => (string) $badge['class'],
			'row_status_label' => (string) $badge['label'],
			'row_status_error' => (string) ( $row['last_error'] ?? '' ),
			'stats'            => is_array( $state['stats'] ?? null ) ? $state['stats'] : self::empty_stats(),
			'error'            => (string) ( $state['error'] ?? '' ),
			'pct'              => self::display_pct(
				$status,
				(int) ( $state['cursor'] ?? 0 ),
				(int) ( $state['total'] ?? 0 ),
				(int) ( $state['started_at'] ?? 0 )
			),
			'has_as'           => Scheduler::available(),
			'catalog_done'     => self::catalog_completed( $row ),
			'product_count'    => self::product_count( $row ),
			'prices_ready'     => self::prices_ready( $row ),
			'started_at'       => (int) ( $state['started_at'] ?? 0 ),
		);

		if ( in_array( $status, array( 'idle', 'error' ), true ) ) {
			$out['recent_activity'] = Log_Store::card_items( 0, 4 );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function state( array $row, string $type ): array {
		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();
		$all      = is_array( $settings['sync_state'] ?? null ) ? $settings['sync_state'] : array();
		$slot     = is_array( $all[ $type ] ?? null ) ? $all[ $type ] : array();

		return array_merge(
			array(
				'status'     => 'idle',
				'cursor'     => 0,
				'total'      => 0,
				'last_run'   => '',
				'next_run'   => '',
				'heartbeat'  => 0,
				'completed'  => '',
				'started_at' => 0,
				'stats'      => self::empty_stats(),
				'error'      => '',
				'file'       => '',
			),
			$slot
		);
	}

	public static function is_running( array $row, string $type ): bool {
		return in_array( (string) ( self::state( $row, $type )['status'] ?? 'idle' ), array( 'queued', 'downloading', 'preparing', 'running' ), true );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function product_count( array $row ): int {
		$id = (int) ( $row['id'] ?? 0 );

		return $id > 0 ? Product_Writer::count_for_supplier( $id ) : 0;
	}

	/**
	 * Prices/stock may run only when this supplier already has imported products.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function prices_ready( array $row ): bool {
		return self::product_count( $row ) > 0;
	}

	/**
	 * First successful catalog must finish before prices may run.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function catalog_completed( array $row ): bool {
		$done = (string) ( self::state( $row, 'catalog' )['completed'] ?? '' );

		if ( '' !== $done ) {
			return true;
		}

		return self::prices_ready( $row );
	}

	/**
	 * @return \WP_Error|null
	 */
	public static function prices_need_catalog_error( array $row, string $type ) {
		if ( 'prices' !== $type || self::prices_ready( $row ) ) {
			return null;
		}

		return new \WP_Error( 'cbc_sync_catalog_first', self::catalog_first_message() );
	}

	public static function catalog_first_message(): string {
		return __( 'Prvo pokreni sinkronizaciju kataloga. Tek tada se mogu ažurirati cijene i zalihe.', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function selected_category_count( array $row ): int {
		return (int) ( Wizard_Controller::sync_readiness( $row )['selected'] ?? 0 );
	}

	/**
	 * Catalog with zero selections is a no-op unless imported products still need pruning.
	 *
	 * @return \WP_Error|null
	 */
	public static function catalog_needs_categories_error( array $row, string $type ) {
		if ( 'catalog' !== $type || self::selected_category_count( $row ) > 0 || self::prices_ready( $row ) ) {
			return null;
		}

		return new \WP_Error( 'cbc_sync_no_categories', self::no_categories_message() );
	}

	public static function no_categories_message(): string {
		return __( 'Nema odabranih kategorija za uvoz. Odaberite barem jednu kategoriju pa pokrenite katalog.', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function halt( array $row, string $type, string $message ): void {
		self::fail( $row, $type, $message );
	}

	/**
	 * Active catalog/price jobs plus one combined progress payload.
	 *
	 * @return array{jobs: array<int, array<string, mixed>>, combined: array<string, mixed>}
	 */
	public static function board(): array {
		$block = License_Service::sync_block();
		$jobs  = array();

		foreach ( Plugin::instance()->repository()->all() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id < 1 ) {
				continue;
			}

			self::recover_stuck( $row, 'catalog' );
			$row = self::row( $id ) ?: $row;
			self::recover_stuck( $row, 'prices' );
			$row = self::row( $id ) ?: $row;

			if ( is_wp_error( $block ) ) {
				foreach ( array( 'catalog', 'prices' ) as $type ) {
					if ( self::is_running( $row, $type ) ) {
						self::fail( $row, $type, $block->get_error_message() );
						$row = self::row( $id ) ?: $row;
					}
				}

				continue;
			}

			foreach ( array( 'catalog', 'prices' ) as $type ) {
				if ( ! self::is_running( $row, $type ) ) {
					continue;
				}

				$state  = self::state( $row, $type );
				$pub    = self::public_state( $row, $type );
				$stats  = is_array( $pub['stats'] ?? null ) ? $pub['stats'] : self::empty_stats();
				$status = (string) ( $pub['status'] ?? '' );
				$source = (string) ( $state['source'] ?? '' );
				$name   = (string) ( $row['name'] ?? '' );

				$jobs[] = array(
					'id'             => $id,
					'name'           => $name,
					'type'           => $type,
					'status'         => $status,
					'pct'            => (int) ( $pub['pct'] ?? 0 ),
					'cursor'         => (int) ( $state['cursor'] ?? 0 ),
					'total'          => (int) ( $state['total'] ?? 0 ),
					'started_at'     => (int) ( $state['started_at'] ?? 0 ),
					'stats'          => $stats,
					'source'         => $source,
					'phase_label'    => self::job_label(
						$type,
						$status,
						$stats,
						$source,
						$name,
						(int) ( $state['cursor'] ?? 0 ),
						(int) ( $state['total'] ?? 0 )
					),
					'catalog_done'   => ! empty( $pub['catalog_done'] ),
					'product_count'  => (int) ( $pub['product_count'] ?? 0 ),
					'prices_ready'   => ! empty( $pub['prices_ready'] ),
					'last_run_label' => (string) ( $pub['last_run_label'] ?? '' ),
				);
			}
		}

		return array(
			'jobs'     => $jobs,
			'combined' => self::combine_board( $jobs ),
		);
	}

	public static function format_duration( int $seconds ): string {
		$seconds = max( 0, $seconds );

		if ( $seconds < 1 ) {
			return '0 s';
		}

		$hours   = (int) floor( $seconds / HOUR_IN_SECONDS );
		$minutes = (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
		$secs    = $seconds % MINUTE_IN_SECONDS;
		$parts   = array();

		if ( $hours > 0 ) {
			$parts[] = $hours . ' h';
		}

		if ( $minutes > 0 ) {
			$parts[] = $minutes . ' min';
		}

		if ( $secs > 0 || array() === $parts ) {
			$parts[] = $secs . ' s';
		}

		return implode( ' ', $parts );
	}

	/**
	 * @param array<int, array<string, mixed>> $jobs
	 * @return array<string, mixed>
	 */
	private static function combine_board( array $jobs ): array {
		$rank    = array(
			'queued'      => 1,
			'downloading' => 2,
			'preparing'   => 3,
			'running'     => 4,
		);
		$phase   = 'queued';
		$best    = 0;
		$pct_sum = 0;
		$started = 0;
		$now     = time();
		$lead    = null;

		foreach ( $jobs as $job ) {
			$status = (string) ( $job['status'] ?? '' );
			$r      = (int) ( $rank[ $status ] ?? 0 );

			if ( $r >= $best ) {
				$best  = $r;
				$phase = $status;
				$lead  = $job;
			}

			$pct_sum += (int) ( $job['pct'] ?? 0 );
			$at       = (int) ( $job['started_at'] ?? 0 );

			if ( $at > 0 && ( $started < 1 || $at < $started ) ) {
				$started = $at;
			}
		}

		$count           = count( $jobs );
		$pct             = $count > 0 ? (int) round( $pct_sum / $count ) : 0;
		$elapsed         = $started > 0 ? max( 0, $now - $started ) : 0;
		$cursor          = 0;
		$total           = 0;

		foreach ( $jobs as $job ) {
			if ( 'running' !== (string) ( $job['status'] ?? '' ) ) {
				continue;
			}

			$cursor += (int) ( $job['cursor'] ?? 0 );
			$total  += (int) ( $job['total'] ?? 0 );
		}

		$label = is_array( $lead )
			? (string) ( $lead['phase_label'] ?? '' )
			: self::job_label( 'catalog', $phase, self::empty_stats() );

		return array(
			'active'          => $count > 0,
			'pct'             => $pct,
			'phase'           => $phase,
			'phase_label'     => $label,
			'elapsed'         => $elapsed,
			'elapsed_label'   => self::format_duration( $elapsed ),
			'cursor'          => $cursor,
			'total'           => $total,
			'remaining'       => 0,
			'remaining_label' => '—',
		);
	}

	/**
	 * @param array<string, mixed> $stats
	 */
	private static function job_label( string $type, string $status, array $stats, string $source = '', string $name = '', int $cursor = 0, int $total = 0 ): string {
		$type   = 'prices' === $type ? 'prices' : 'catalog';
		$who    = '' !== $name ? $name : __( 'dobavljača', 'connect-by-code' );
		$kind   = 'prices' === $type ? __( 'cijene i zalihe', 'connect-by-code' ) : __( 'katalog', 'connect-by-code' );

		if ( 'queued' === $status ) {
			return sprintf(
				/* translators: 1: supplier name, 2: catalog or prices */
				__( 'Čekam red za %1$s — %2$s…', 'connect-by-code' ),
				$who,
				$kind
			);
		}

		if ( 'downloading' === $status ) {
			if ( 'cache' === $source ) {
				return 'prices' === $type
					? sprintf( __( 'Čitam postojeće cijene i zalihe za %s…', 'connect-by-code' ), $who )
					: sprintf( __( 'Čitam postojeći katalog za %s…', 'connect-by-code' ), $who );
			}

			if ( 'fallback' === $source || 'failed' === $source ) {
				return 'prices' === $type
					? sprintf( __( 'Novi cjenik nije preuzet. Koristim stari za %s…', 'connect-by-code' ), $who )
					: sprintf( __( 'Novi katalog nije preuzet. Koristim stari za %s…', 'connect-by-code' ), $who );
			}

			if ( 'skip' === $source ) {
				return __( 'Nema odabranih kategorija — preskačem download…', 'connect-by-code' );
			}

			if ( 'download' === $source ) {
				return 'prices' === $type
					? sprintf( __( 'Preuzimam novi cjenik i zalihe od %s…', 'connect-by-code' ), $who )
					: sprintf( __( 'Preuzimam novi katalog od %s…', 'connect-by-code' ), $who );
			}

			return 'prices' === $type
				? sprintf( __( 'Provjeravam cijene za %s — preuzimam novo samo ako je starije od 1h…', 'connect-by-code' ), $who )
				: sprintf( __( 'Provjeravam katalog za %s — preuzimam novo samo ako je stariji od 1h…', 'connect-by-code' ), $who );
		}

		if ( 'preparing' === $status ) {
			if ( 'skip' === $source ) {
				return __( 'Nema odabranih kategorija — pripremam čišćenje proizvoda…', 'connect-by-code' );
			}

			if ( 'cache' === $source ) {
				return sprintf( __( 'Pripremam proizvode iz postojećeg kataloga (%s)…', 'connect-by-code' ), $who );
			}

			if ( 'fallback' === $source || 'failed' === $source ) {
				return sprintf( __( 'Pripremam proizvode iz starog kataloga (%s)…', 'connect-by-code' ), $who );
			}

			return sprintf( __( 'Pripremam proizvode iz novog kataloga (%s) za uvoz…', 'connect-by-code' ), $who );
		}

		if ( 'running' !== $status ) {
			return sprintf( __( 'Sinkroniziram %1$s za %2$s…', 'connect-by-code' ), $kind, $who );
		}

		$progress = $total > 0
			? sprintf(
				/* translators: 1: done count, 2: total */
				__( ' (%1$d / %2$d)', 'connect-by-code' ),
				$cursor,
				$total
			)
			: '';

		$drafted = (int) ( $stats['drafted'] ?? 0 ) + (int) ( $stats['trashed'] ?? 0 );

		if ( 'prices' === $type ) {
			if ( $drafted > 0 ) {
				return sprintf( __( '%1$s: označavam proizvode kojih više nema na zalihi%2$s', 'connect-by-code' ), $who, $progress );
			}

			return sprintf( __( '%1$s: ažuriram cijene i zalihe u trgovini%2$s', 'connect-by-code' ), $who, $progress );
		}

		$created = (int) ( $stats['created'] ?? 0 );
		$updated = (int) ( $stats['updated'] ?? 0 );
		$skipped = (int) ( $stats['skipped'] ?? 0 );
		$errors  = (int) ( $stats['errors'] ?? 0 );

		if ( $drafted > 0 && $drafted >= $created && $drafted >= $updated ) {
			return sprintf( __( '%1$s: uklanjam proizvode kojih više nema u katalogu%2$s', 'connect-by-code' ), $who, $progress );
		}

		if ( $created > 0 && $created >= $updated ) {
			return sprintf( __( '%1$s: dodajem nove proizvode u trgovinu%2$s', 'connect-by-code' ), $who, $progress );
		}

		if ( $updated > 0 ) {
			return sprintf( __( '%1$s: ažuriram postojeće proizvode%2$s', 'connect-by-code' ), $who, $progress );
		}

		if ( $errors > 0 && $created < 1 && $updated < 1 ) {
			return sprintf( __( '%1$s: neki proizvodi nisu uspjeli — nastavljam s ostalima%2$s', 'connect-by-code' ), $who, $progress );
		}

		if ( $skipped > 0 ) {
			return sprintf( __( '%1$s: provjeravam proizvode — bez izmjena%2$s', 'connect-by-code' ), $who, $progress );
		}

		return sprintf( __( '%1$s: upisujem proizvode u trgovinu%2$s', 'connect-by-code' ), $who, $progress );
	}

	private static function maybe_enqueue_first_prices( int $supplier_id, string $type ): bool {
		if ( 'catalog' !== $type || $supplier_id < 1 ) {
			return false;
		}

		$row = self::row( $supplier_id );

		if ( ! $row || ! self::prices_ready( $row ) || self::is_running( $row, 'prices' ) ) {
			return false;
		}

		$prices = self::state( $row, 'prices' );

		if ( '' !== (string) ( $prices['last_run'] ?? '' ) ) {
			return false;
		}

		$queued = Scheduler::enqueue( $supplier_id, 'prices', false );

		return ! is_wp_error( $queued );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function mark_queued( array $row, string $type ): void {
		self::put_state(
			$row,
			$type,
			array(
				'status' => 'queued',
				'error'  => '',
				'file'   => '',
				'cursor' => 0,
				'total'  => 0,
			)
		);
	}

	/**
	 * Fail a job whose heartbeat is older than the timeout. No schedule bump.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function recover_stuck( array $row, string $type ): bool {
		$state  = self::state( $row, $type );
		$status = (string) ( $state['status'] ?? 'idle' );

		if ( ! in_array( $status, array( 'queued', 'downloading', 'preparing', 'running' ), true ) ) {
			return false;
		}

		$hb = (int) ( $state['heartbeat'] ?? 0 );

		if ( $hb < 1 ) {
			$last = (string) ( $state['last_run'] ?? '' );
			$hb   = '' !== $last ? (int) strtotime( $last ) : 0;
		}

		if ( $hb < 1 ) {
			self::put_state( $row, $type, array() );

			return false;
		}

		$limit = 'queued' === $status ? self::STUCK_QUEUED : self::STUCK_ACTIVE;

		if ( ( time() - $hb ) <= $limit ) {
			return false;
		}

		Trace::write(
			'sync.recover_stuck',
			array(
				'id'              => (int) ( $row['id'] ?? 0 ),
				'slug'            => sanitize_key( (string) ( $row['slug'] ?? '' ) ),
				'type'            => $type,
				'status'          => $status,
				'heartbeat_age_s' => time() - $hb,
				'limit_s'         => $limit,
			)
		);

		self::fail( $row, $type, __( 'Sinkronizacija je prekinuta (timeout).', 'connect-by-code' ) );

		return true;
	}

	public static function sibling_type( string $type ): string {
		return 'prices' === $type ? 'catalog' : 'prices';
	}

	/**
	 * Catalog and prices must not run together for the same supplier.
	 *
	 * @return \WP_Error|null
	 */
	public static function sibling_busy_error( array $row, string $type ) {
		$other = self::sibling_type( $type );

		if ( ! self::is_running( $row, $other ) ) {
			return null;
		}

		return new \WP_Error(
			'cbc_sync_busy',
			'prices' === $type
				? __( 'Katalog se već sinkronizira. Pričekajte da završi pa pokrenite cijene.', 'connect-by-code' )
				: __( 'Cijene se već sinkroniziraju. Pričekajte da završe pa pokrenite katalog.', 'connect-by-code' )
		);
	}

	public static function format_when( string $mysql ): string {
		if ( '' === $mysql ) {
			return '';
		}

		$out = mysql2date( 'j.n.Y. H:i', $mysql );

		return is_string( $out ) ? $out : $mysql;
	}

	/**
	 * @return array<string, int>
	 */
	public static function empty_stats(): array {
		return array(
			'created'        => 0,
			'updated'        => 0,
			'skipped'        => 0,
			'errors'         => 0,
			'drafted'        => 0,
			'trashed'        => 0,
			'offers_removed' => 0,
		);
	}

	/**
	 * Wizard prepare already downloaded these files. The first catalog job, and the
	 * prices job it chains, import them. The flag drops after that cycle.
	 *
	 * @param array<string, mixed> $meta
	 */
	private static function prepared_files_ready( string $slug, array $meta ): bool {
		if ( empty( $meta['prepared_unused'] ) ) {
			return false;
		}

		$path = 'msan' === $slug
			? (string) ( $meta['products_file'] ?? '' )
			: (string) ( $meta['cache_file'] ?? '' );

		return '' !== $path && is_readable( $path ) && filesize( $path ) > 256;
	}

	/**
	 * Next sync may download a fresh catalog.
	 */
	private static function consume_prepared_catalog( int $supplier_id ): void {
		if ( $supplier_id < 1 ) {
			return;
		}

		$row = self::row( $supplier_id );

		if ( ! $row ) {
			return;
		}

		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();

		if ( empty( $meta['prepared_unused'] ) ) {
			return;
		}

		unset( $meta['prepared_unused'] );
		self::save_meta( $row, $meta );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	/**
	 * @return string|\WP_Error download|cache|fallback|failed|skip
	 */
	private static function maybe_download( array $row, string $type, bool $force ): \WP_Error|string {
		unset( $force );

		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$plugin = Plugin::instance();
		$supplier = $plugin->registry()->get( $slug );

		if ( ! $supplier ) {
			return new \WP_Error( 'cbc_sync_slug', __( 'Dobavljač nije podržan.', 'connect-by-code' ) );
		}

		if ( self::prepared_files_ready( $slug, $meta ) ) {
			return 'cache';
		}

		// No enabled categories: catalog prune-only / prices no-op — no supplier download.
		if ( array() === Feed::active_selection_ids( $row ) ) {
			return 'skip';
		}

		// MSAN prices use GetProductsPriceList, never GetProductsList, when the plist exists.
		if ( 'msan' === $slug && 'prices' === $type && $supplier instanceof Msan ) {
			return self::maybe_download_msan_prices( $row, $meta, $supplier );
		}

		$may = Quotas::may_download( $slug, $type, $row );

		if ( ! $may ) {
			$cache = self::readable_cache_path( $slug, $type, $meta );

			if ( '' !== $cache ) {
				return Quotas::file_fresh( $cache, HOUR_IN_SECONDS ) ? 'cache' : 'fallback';
			}

			return new \WP_Error(
				'cbc_sync_quota',
				__( 'Katalog još nije na disku, a novi download trenutno nije dozvoljen. Pričekaj sat vremena pa pokreni katalog još jednom.', 'connect-by-code' )
			);
		}

		$credentials = $plugin->repository()->credentials( (int) $row['id'] );
		$scope       = 'all';

		if ( 'asbis' === $slug && 'prices' === $type ) {
			$scope = 'categories';
		}

		if ( 'microline' === $slug && 'prices' === $type ) {
			$scope = 'fields';
		}

		Quotas::mark_attempt( Quotas::endpoint_key( $slug, $type ) );
		$result = $supplier->index_catalog( $credentials, true, $scope );
		Quotas::release_guard( $slug, $type );

		if ( is_wp_error( $result ) ) {
			$cache = self::readable_cache_path( $slug, $type, $meta );

			if ( '' !== $cache ) {
				return 'failed';
			}

			return $result;
		}

		$merged = self::merge_download_meta( $meta, is_array( $result ) ? $result : array(), $scope );

		self::save_meta( $row, $merged );

		return 'download';
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $meta
	 * @return string|\WP_Error download|cache|fallback
	 */
	private static function maybe_download_msan_prices( array $row, array $meta, Msan $supplier ): \WP_Error|string {
		$plist = (string) ( $meta['products_file'] ?? '' );
		$ready = '' !== $plist && is_readable( $plist ) && filesize( $plist ) > 256;

		if ( ! $ready ) {
			$need = self::prices_need_catalog_error( $row, 'prices' );

			return $need instanceof \WP_Error
				? $need
				: new \WP_Error( 'cbc_sync_catalog', self::catalog_first_message() );
		}

		$may = Quotas::may_download( 'msan', 'prices', $row );

		if ( ! $may ) {
			$price = Quotas::endpoint_path( 'msan', 'prices', $meta );

			return Quotas::file_fresh( $price, HOUR_IN_SECONDS ) ? 'cache' : 'fallback';
		}

		$credentials = Plugin::instance()->repository()->credentials( (int) ( $row['id'] ?? 0 ) );

		if ( ! is_array( $credentials ) ) {
			Quotas::release_guard( 'msan', 'prices' );

			return new \WP_Error( 'cbc_sync_creds', __( 'Podaci za prijavu nisu spremljeni.', 'connect-by-code' ) );
		}

		Quotas::mark_attempt( Quotas::endpoint_key( 'msan', 'prices' ) );
		$result = $supplier->refresh_price_list( $credentials );
		Quotas::release_guard( 'msan', 'prices' );

		if ( is_wp_error( $result ) ) {
			$price = Quotas::endpoint_path( 'msan', 'prices', $meta );

			if ( '' !== $price && is_readable( $price ) ) {
				return 'failed';
			}

			return $result;
		}

		return 'download';
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function readable_cache_path( string $slug, string $type, array $meta ): string {
		$cache = Quotas::endpoint_path( $slug, $type, $meta );

		if ( '' === $cache ) {
			$cache = (string) ( $meta['cache_file'] ?? $meta['products_file'] ?? '' );
		}

		return ( '' !== $cache && is_readable( $cache ) ) ? $cache : '';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function log_feed_source( array $row, string $type, string $source ): void {
		$event = 'download' === $source ? 'catalog.download' : 'catalog.reuse';

		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => $event,
				'message'       => self::feed_source_message( $row, $type, $source ),
				'context'       => array(
					'type'   => $type,
					'source' => $source,
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function feed_source_message( array $row, string $type, string $source ): string {
		$prices = 'prices' === $type;
		$age    = self::feed_age_label( $row, $type );

		if ( 'download' === $source ) {
			return $prices
				? __( 'Preuzet je novi cjenik i zalihe. Uvoz ide iz svježe datoteke.', 'connect-by-code' )
				: __( 'Preuzet je novi katalog. Uvoz ide iz svježe datoteke.', 'connect-by-code' );
		}

		if ( 'skip' === $source ) {
			return $prices
				? __( 'Cijene nisu preuzete — nijedna kategorija nije odabrana.', 'connect-by-code' )
				: __( 'Katalog nije preuzet — nijedna kategorija nije odabrana. Radi se samo čišćenje proizvoda.', 'connect-by-code' );
		}

		if ( 'failed' === $source ) {
			$who = (string) ( $row['name'] ?? '' );
			$who = '' !== $who ? $who : __( 'Dobavljač', 'connect-by-code' );

			if ( $prices ) {
				return '' !== $age
					? sprintf(
						/* translators: 1: supplier name, 2: relative age */
						__( '%1$s nije vratio cjenik. Uvoz ide iz stare datoteke (%2$s).', 'connect-by-code' ),
						$who,
						$age
					)
					: sprintf(
						/* translators: %s: supplier name */
						__( '%s nije vratio cjenik. Uvoz ide iz stare datoteke.', 'connect-by-code' ),
						$who
					);
			}

			return '' !== $age
				? sprintf(
					/* translators: 1: supplier name, 2: relative age */
					__( '%1$s nije vratio katalog. Uvoz ide iz starog XML-a (%2$s).', 'connect-by-code' ),
					$who,
					$age
				)
				: sprintf(
					/* translators: %s: supplier name */
					__( '%s nije vratio katalog. Uvoz ide iz starog XML-a.', 'connect-by-code' ),
					$who
				);
		}

		if ( 'fallback' === $source ) {
			if ( $prices ) {
				return '' !== $age
					? sprintf(
						/* translators: %s: relative age, e.g. "prije 2 h" */
						__( 'Novi cjenik nije preuzet (limit 1h). Uvoz ide iz starih cijena i zaliha (%s).', 'connect-by-code' ),
						$age
					)
					: __( 'Novi cjenik nije preuzet (limit 1h). Uvoz ide iz starih cijena i zaliha.', 'connect-by-code' );
			}

			return '' !== $age
				? sprintf(
					/* translators: %s: relative age */
					__( 'Novi katalog nije preuzet (limit 1h). Uvoz ide iz starog kataloga (%s).', 'connect-by-code' ),
					$age
				)
				: __( 'Novi katalog nije preuzet (limit 1h). Uvoz ide iz starog kataloga.', 'connect-by-code' );
		}

		if ( $prices ) {
			return '' !== $age
				? sprintf(
					/* translators: %s: relative age */
					__( 'Korištene su postojeće cijene i zalihe (%s). Nije bilo novog downloada.', 'connect-by-code' ),
					$age
				)
				: __( 'Korištene su postojeće cijene i zalihe. Nije bilo novog downloada.', 'connect-by-code' );
		}

		return '' !== $age
			? sprintf(
				/* translators: %s: relative age */
				__( 'Korišten je postojeći katalog (%s). Nije bilo novog downloada.', 'connect-by-code' ),
				$age
			)
			: __( 'Korišten je postojeći katalog. Nije bilo novog downloada.', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function feed_age_label( array $row, string $type ): string {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$path = self::readable_cache_path( $slug, $type, $meta );

		if ( '' === $path ) {
			return '';
		}

		$mtime = filemtime( $path );

		if ( false === $mtime ) {
			return '';
		}

		$sec = max( 0, time() - (int) $mtime );

		if ( $sec < 90 ) {
			return __( 'preuzet prije manje od minute', 'connect-by-code' );
		}

		if ( $sec < HOUR_IN_SECONDS ) {
			return sprintf(
				/* translators: %d: minutes */
				__( 'preuzet prije %d min', 'connect-by-code' ),
				(int) max( 1, (int) round( $sec / MINUTE_IN_SECONDS ) )
			);
		}

		return sprintf(
			/* translators: %d: hours */
			__( 'preuzet prije %d h', 'connect-by-code' ),
			(int) max( 1, (int) round( $sec / HOUR_IN_SECONDS ) )
		);
	}

	/**
	 * Keep category mappings when a scoped re-download only returns fields.
	 *
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private static function merge_download_meta( array $existing, array $index, string $scope ): array {
		$scope = in_array( $scope, array( 'categories', 'fields', 'all' ), true ) ? $scope : 'all';
		$out   = $existing;

		if ( 'all' === $scope ) {
			$out = $index;
		}

		if ( 'categories' === $scope || 'all' === $scope ) {
			if ( ! empty( $index['categories'] ) ) {
				$out['categories'] = $index['categories'];
			}

			foreach ( array( 'cache_file', 'index_ver' ) as $key ) {
				if ( array_key_exists( $key, $index ) ) {
					$out[ $key ] = $index[ $key ];
				}
			}
		}

		if ( 'fields' === $scope || 'all' === $scope ) {
			foreach ( array( 'sample_fields', 'field_uniques', 'field_kinds', 'products_file', 'price_file', 'cnet_file', 'content_file', 'avail_file', 'cache_file', 'index_ver' ) as $key ) {
				if ( ! array_key_exists( $key, $index ) ) {
					continue;
				}

				$value = $index[ $key ];

				if ( '' === $value || ( is_array( $value ) && array() === $value ) ) {
					continue;
				}

				$out[ $key ] = $value;
			}
		}

		if ( empty( $out['categories'] ) && ! empty( $existing['categories'] ) ) {
			$out['categories'] = $existing['categories'];
		}

		$out['selections'] = is_array( $existing['selections'] ?? null ) ? $existing['selections'] : array();

		return $out;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $patch
	 */
	private static function put_state( array $row, string $type, array $patch ): void {
		$id       = (int) ( $row['id'] ?? 0 );
		$fresh    = self::row( $id ) ?: $row;
		$settings = is_array( $fresh['settings'] ?? null ) ? $fresh['settings'] : array();
		$all      = is_array( $settings['sync_state'] ?? null ) ? $settings['sync_state'] : array();
		$current      = is_array( $all[ $type ] ?? null ) ? $all[ $type ] : array();
		$merged              = array_merge( $current, $patch );
		$merged['heartbeat'] = time();
		$status              = (string) ( $merged['status'] ?? '' );

		if ( in_array( $status, array( 'queued', 'downloading', 'preparing', 'running' ), true ) ) {
			if ( (int) ( $merged['started_at'] ?? 0 ) < 1 ) {
				$merged['started_at'] = time();
			}
		} else {
			$merged['started_at'] = 0;
		}

		$all[ $type ]           = $merged;
		$settings['sync_state'] = $all;

		$enabled    = Wizard_Controller::is_enabled( $settings );
		$job_status = (string) ( $merged['status'] ?? '' );
		$job_error  = (string) ( $merged['error'] ?? '' );

		if ( ! $enabled ) {
			$persist_status = Supplier_Repository::STATUS_INACTIVE;
			$persist_error  = (string) ( $fresh['last_error'] ?? '' );
		} elseif ( '' !== $job_error && 'idle' === $job_status ) {
			$persist_status = Supplier_Repository::STATUS_ERROR;
			$persist_error  = $job_error;
		} elseif ( 'idle' === $job_status && '' === $job_error ) {
			$persist_status = Supplier_Repository::STATUS_CONNECTED;
			$persist_error  = '';
		} else {
			$persist_status = (string) ( $fresh['status'] ?? Supplier_Repository::STATUS_INACTIVE );
			$persist_error  = (string) ( $fresh['last_error'] ?? '' );
		}

		Plugin::instance()->repository()->save(
			array(
				'id'           => $id,
				'slug'         => (string) ( $fresh['slug'] ?? '' ),
				'name'         => (string) ( $fresh['name'] ?? '' ),
				'credentials'  => Plugin::instance()->repository()->credentials( $id ),
				'status'       => $persist_status,
				'last_error'   => $persist_error,
				'catalog_meta' => is_array( $fresh['catalog_meta'] ?? null ) ? $fresh['catalog_meta'] : array(),
				'settings'     => $settings,
			)
		);

		if ( in_array( $status, array( 'queued', 'downloading', 'preparing', 'running' ), true ) ) {
			Scheduler::refresh_lock( $id, $type );
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $meta
	 */
	private static function save_meta( array $row, array $meta ): void {
		$id    = (int) ( $row['id'] ?? 0 );
		$fresh = self::row( $id ) ?: $row;

		Plugin::instance()->repository()->save(
			array(
				'id'           => $id,
				'slug'         => (string) ( $fresh['slug'] ?? '' ),
				'name'         => (string) ( $fresh['name'] ?? '' ),
				'credentials'  => Plugin::instance()->repository()->credentials( $id ),
				'status'       => (string) ( $fresh['status'] ?? '' ),
				'last_error'   => (string) ( $fresh['last_error'] ?? '' ),
				'catalog_meta' => $meta,
				'settings'     => is_array( $fresh['settings'] ?? null ) ? $fresh['settings'] : array(),
			)
		);
	}

	/**
	 * Stop a destructive pass when this feed is empty or far smaller than the last good one.
	 * An intentional category change is not blocked.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function feed_guard_message( array $row, string $type, int $count ): string {
		if ( $count < 1 && array() !== Feed::active_selection_ids( $row ) ) {
			return self::empty_feed_message( $type );
		}

		$state    = self::state( $row, $type );
		$trusted  = (int) ( $state['trusted_total'] ?? 0 );
		$saved    = (string) ( $state['trusted_selection'] ?? '' );
		$current  = self::selection_signature( $row );

		if ( $trusted < 10 || '' === $saved || $saved !== $current ) {
			return '';
		}

		if ( ( $count * 2 ) < $trusted ) {
			return self::short_feed_message( $type );
		}

		return '';
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function selection_signature( array $row ): string {
		$ids = array_keys( Feed::active_selection_ids( $row ) );
		sort( $ids, SORT_STRING );

		return hash( 'sha256', implode( "\n", $ids ) );
	}

	private static function short_feed_message( string $type ): string {
		if ( 'prices' === $type ) {
			return __( 'Cjenik je prekratak u odnosu na zadnji uspjeli uvoz. Postojeći proizvodi nisu dirani.', 'connect-by-code' );
		}

		return __( 'Katalog je prekratak u odnosu na zadnji uspjeli uvoz. Postojeći proizvodi nisu dirani.', 'connect-by-code' );
	}

	private static function empty_feed_message( string $type ): string {
		if ( 'prices' === $type ) {
			return __( 'Cjenik nema artikala. Postojeći proizvodi nisu dirani.', 'connect-by-code' );
		}

		return __( 'Katalog nema artikala. Postojeći proizvodi nisu dirani.', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function log_feed_guard( array $row, string $type, string $message ): void {
		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => 'import.error',
				'level'         => Log_Store::LEVEL_ERROR,
				'message'       => $message,
				'context'       => array( 'type' => $type ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function fail( array $row, string $type, string $message ): void {
		$prev = self::state( $row, $type );

		Trace::write(
			'sync.fail',
			array(
				'id'      => (int) ( $row['id'] ?? 0 ),
				'slug'    => sanitize_key( (string) ( $row['slug'] ?? '' ) ),
				'type'    => $type,
				'message' => $message,
				'status'  => (string) ( $prev['status'] ?? '' ),
				'cursor'  => (int) ( $prev['cursor'] ?? 0 ),
				'total'   => (int) ( $prev['total'] ?? 0 ),
				'source'  => (string) ( $prev['source'] ?? '' ),
			)
		);

		self::put_state(
			$row,
			$type,
			array(
				'status' => 'idle',
				'error'  => $message,
			)
		);

		Scheduler::release_lock( (int) ( $row['id'] ?? 0 ), $type );

		if ( 'prices' === $type ) {
			self::consume_prepared_catalog( (int) ( $row['id'] ?? 0 ) );
		}

		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => 'import.error',
				'level'         => Log_Store::LEVEL_ERROR,
				'message'       => $message,
				'context'       => array( 'type' => $type ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $stats
	 */
	private static function log_done( array $row, string $type, array $stats ): void {
		$created = (int) ( $stats['created'] ?? 0 );
		$updated = (int) ( $stats['updated'] ?? 0 );
		$skipped = (int) ( $stats['skipped'] ?? 0 );
		$errors  = (int) ( $stats['errors'] ?? 0 );
		$label   = 'prices' === $type
			? __( 'Cijene i zalihe', 'connect-by-code' )
			: __( 'Katalog', 'connect-by-code' );
		$source  = (string) ( self::state( $row, $type )['source'] ?? '' );
		$suffix  = self::source_import_suffix( $source );
		$summary = sprintf(
			/* translators: 1: job label, 2: created, 3: updated, 4: skipped, 5: errors */
			__( '%1$s: kreirano %2$d, ažurirano %3$d, preskočeno %4$d, grešaka %5$d.', 'connect-by-code' ),
			$label,
			$created,
			$updated,
			$skipped,
			$errors
		);

		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => $errors > 0 ? 'import.error' : 'import.ok',
				'level'         => $errors > 0 ? Log_Store::LEVEL_ERROR : Log_Store::LEVEL_INFO,
				'message'       => '' !== $suffix ? $summary . ' ' . $suffix : $summary,
				'context'       => $stats + array(
					'type'   => $type,
					'source' => $source,
				),
			)
		);
	}

	private static function source_import_suffix( string $source ): string {
		if ( 'download' === $source ) {
			return __( 'Novo preuzimanje.', 'connect-by-code' );
		}

		if ( 'fallback' === $source ) {
			return __( 'Stara datoteka (download preskočen).', 'connect-by-code' );
		}

		if ( 'failed' === $source ) {
			return __( 'Stara datoteka (download nije uspio).', 'connect-by-code' );
		}

		if ( 'skip' === $source ) {
			return __( 'Bez downloada.', 'connect-by-code' );
		}

		if ( 'cache' === $source ) {
			return __( 'Postojeća datoteka.', 'connect-by-code' );
		}

		return '';
	}

	private static function pct( int $cursor, int $total ): int {
		if ( $total < 1 ) {
			return 0;
		}

		return (int) min( 100, max( 0, round( ( $cursor / $total ) * 100 ) ) );
	}

	/**
	 * Bar fill before JSONL exists: queued/download/prepare have no cursor yet.
	 */
	private static function display_pct( string $status, int $cursor, int $total, int $started_at = 0 ): int {
		$work    = self::pct( $cursor, $total );
		$elapsed = $started_at > 0 ? max( 0, time() - $started_at ) : 0;

		switch ( $status ) {
			case 'queued':
				return (int) min( 8, 2 + (int) floor( $elapsed / 2 ) );
			case 'downloading':
				return (int) min( 22, max( 4, (int) round( 4 + 18 * ( 1 - exp( -$elapsed / 25 ) ) ) ) );
			case 'preparing':
				return (int) min( 32, max( 24, (int) round( 24 + 8 * ( 1 - exp( -$elapsed / 8 ) ) ) ) );
			case 'running':
				return (int) min( 99, 32 + (int) round( 0.67 * $work ) );
			default:
				return $work;
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function row( int $id ): ?array {
		return $id > 0 ? Plugin::instance()->repository()->get( $id ) : null;
	}
}
