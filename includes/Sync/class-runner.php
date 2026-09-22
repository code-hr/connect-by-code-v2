<?php
/**
 * Catalog / prices job: download (quota), JSONL, batched Woo writes, prune.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Plugin;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Suppliers\Msan;
use ConnectByCode\Suppliers\Supplier_Repository;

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
		$type = 'prices' === $type ? 'prices' : 'catalog';
		$row  = self::row( $supplier_id );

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

		$busy = self::sibling_busy_error( $row, $type );

		if ( $busy ) {
			return $busy;
		}

		if ( ! Scheduler::has_lock( $supplier_id, $type ) && ! Scheduler::acquire_lock( $supplier_id, $type, $row ) ) {
			return self::public_state( $row, $type );
		}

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
			)
		);

		$downloaded = self::maybe_download( $row, $type, $force_download );

		if ( is_wp_error( $downloaded ) ) {
			self::fail( $row, $type, $downloaded->get_error_message() );

			return $downloaded;
		}

		$row = self::row( $supplier_id );

		if ( ! $row ) {
			return new \WP_Error( 'cbc_sync_missing', __( 'Dobavljač nije pronađen.', 'connect-by-code' ) );
		}

		self::put_state( $row, $type, array( 'status' => 'preparing' ) );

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

		self::put_state( $row, $type, array( 'status' => 'preparing' ) );

		$jsonl = Feed::prepare( $row, $type );

		if ( is_wp_error( $jsonl ) ) {
			self::fail( $row, $type, $jsonl->get_error_message() );

			return $jsonl;
		}

		$total = Feed::line_count( $jsonl );
		$row   = self::row( $supplier_id ) ?: $row;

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
		// #region agent log
		file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-runner.php:batch', 'message' => 'batch entry', 'hypothesisId' => 'H-CAT', 'data' => [ 'supplier_id' => $supplier_id, 'type' => $type, 'status' => $status, 'total' => $total, 'cursor' => $cursor, 'file_readable' => is_readable( $file ), 'file_size' => ( '' !== $file && is_readable( $file ) ) ? filesize( $file ) : -1 ] ] ) . "\n", FILE_APPEND | LOCK_EX );
		// #endregion
		$limit  = 'prices' === $type ? self::BATCH_PRICES : self::BATCH_CATALOG;
		$stats  = is_array( $state['stats'] ?? null ) ? $state['stats'] : self::empty_stats();

		if ( 'idle' === $status ) {
			return self::public_state( $row, $type );
		}

		if ( in_array( $status, array( 'queued', 'downloading', 'preparing' ), true ) && ( '' === $file || ! is_readable( $file ) ) ) {
			return self::public_state( $row, $type );
		}

		if ( '' === $file || ! is_readable( $file ) ) {
			self::fail( $row, $type, __( 'Pripremljena datoteka nije pronađena.', 'connect-by-code' ) );

			return new \WP_Error( 'cbc_sync_file', __( 'Pripremljena datoteka nije pronađena.', 'connect-by-code' ) );
		}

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

		if ( $done && 'catalog' === $type ) {
			$policy = Plugin_Settings::import_policy();
			$prune  = Product_Writer::prune(
				$row,
				Feed::seen_skus( $supplier_id, $type ),
				(string) ( $policy['missing_action'] ?? 'leave' )
			);
			$stats['drafted']        = (int) ( $prune['drafted'] ?? 0 );
			$stats['trashed']        = (int) ( $prune['trashed'] ?? 0 ) + (int) ( $prune['deleted'] ?? 0 );
			$stats['offers_removed'] = (int) ( $prune['offers_removed'] ?? 0 );
		}

		if ( $done && 'prices' === $type ) {
			$absent = Product_Writer::mark_absent_from_prices(
				$row,
				Feed::seen_skus( $supplier_id, $type )
			);
			$stats['drafted'] = (int) ( $stats['drafted'] ?? 0 ) + (int) ( $absent['drafted'] ?? 0 );
			$stats['trashed'] = (int) ( $stats['trashed'] ?? 0 ) + (int) ( $absent['trashed'] ?? 0 );
		}

		$patch = array(
			'status'   => $done ? 'idle' : 'running',
			'cursor'   => $cursor,
			'total'    => $total,
			'stats'    => $stats,
			'last_run' => current_time( 'mysql' ),
			'error'    => '',
			'file'     => $file,
		);

		if ( $done && 'catalog' === $type ) {
			$patch['completed'] = current_time( 'mysql' );
		}

		self::put_state( $row, $type, $patch );

		if ( $done ) {
			Scheduler::bump_schedule( $supplier_id, $type );
			Scheduler::release_lock( $supplier_id, $type );
			self::log_done( $row, $type, $stats );
			$prices_follow = self::maybe_enqueue_first_prices( $supplier_id, $type );

			if ( ! $prices_follow ) {
				self::consume_prepared_catalog( $supplier_id );
			}
		}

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

		return array(
			'status'         => (string) ( $state['status'] ?? 'idle' ),
			'cursor'         => (int) ( $state['cursor'] ?? 0 ),
			'total'          => (int) ( $state['total'] ?? 0 ),
			'last_run'       => $last,
			'last_run_label' => self::format_when( $last ),
			'next_run'       => $next,
			'stats'          => is_array( $state['stats'] ?? null ) ? $state['stats'] : self::empty_stats(),
			'error'          => (string) ( $state['error'] ?? '' ),
			'pct'            => self::display_pct(
				(string) ( $state['status'] ?? 'idle' ),
				(int) ( $state['cursor'] ?? 0 ),
				(int) ( $state['total'] ?? 0 ),
				(int) ( $state['started_at'] ?? 0 )
			),
			'has_as'         => Scheduler::available(),
			'catalog_done'   => self::catalog_completed( $row ),
			'started_at'     => (int) ( $state['started_at'] ?? 0 ),
		);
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
	 * First successful catalog must finish before prices may run.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function catalog_completed( array $row ): bool {
		$done = (string) ( self::state( $row, 'catalog' )['completed'] ?? '' );

		if ( '' !== $done ) {
			return true;
		}

		$id = (int) ( $row['id'] ?? 0 );

		return $id > 0 && Product_Writer::count_for_supplier( $id ) > 0;
	}

	/**
	 * @return \WP_Error|null
	 */
	public static function prices_need_catalog_error( array $row, string $type ) {
		if ( 'prices' !== $type || self::catalog_completed( $row ) ) {
			return null;
		}

		return new \WP_Error( 'cbc_sync_catalog_first', self::catalog_first_message() );
	}

	public static function catalog_first_message(): string {
		return __( 'Prvo sinkronizirajte katalog.', 'connect-by-code' );
	}

	/**
	 * Active catalog/price jobs plus one combined progress payload.
	 *
	 * @return array{jobs: array<int, array<string, mixed>>, combined: array<string, mixed>}
	 */
	public static function board(): array {
		$jobs = array();

		foreach ( Plugin::instance()->repository()->all() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id < 1 ) {
				continue;
			}

			self::recover_stuck( $row, 'catalog' );
			$row = self::row( $id ) ?: $row;
			self::recover_stuck( $row, 'prices' );
			$row = self::row( $id ) ?: $row;

			foreach ( array( 'catalog', 'prices' ) as $type ) {
				if ( ! self::is_running( $row, $type ) ) {
					continue;
				}

				$state = self::state( $row, $type );
				$pub   = self::public_state( $row, $type );

				$jobs[] = array(
					'id'             => $id,
					'name'           => (string) ( $row['name'] ?? '' ),
					'type'           => $type,
					'status'         => (string) ( $pub['status'] ?? '' ),
					'pct'            => (int) ( $pub['pct'] ?? 0 ),
					'cursor'         => (int) ( $state['cursor'] ?? 0 ),
					'total'          => (int) ( $state['total'] ?? 0 ),
					'started_at'     => (int) ( $state['started_at'] ?? 0 ),
					'stats'          => is_array( $pub['stats'] ?? null ) ? $pub['stats'] : self::empty_stats(),
					'phase_label'    => self::job_label( $type, (string) ( $pub['status'] ?? '' ), is_array( $pub['stats'] ?? null ) ? $pub['stats'] : self::empty_stats() ),
					'catalog_done'   => ! empty( $pub['catalog_done'] ),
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
			? self::job_label(
				(string) ( $lead['type'] ?? 'catalog' ),
				(string) ( $lead['status'] ?? $phase ),
				is_array( $lead['stats'] ?? null ) ? $lead['stats'] : self::empty_stats()
			)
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
	private static function job_label( string $type, string $status, array $stats ): string {
		$type = 'prices' === $type ? 'prices' : 'catalog';

		if ( 'queued' === $status ) {
			return __( 'Pokrećem sinkronizaciju…', 'connect-by-code' );
		}

		if ( 'downloading' === $status ) {
			return 'prices' === $type
				? __( 'Preuzimam cijene i zalihe od dobavljača', 'connect-by-code' )
				: __( 'Preuzimam katalog od dobavljača', 'connect-by-code' );
		}

		if ( 'preparing' === $status ) {
			return __( 'Pripremam proizvode za uvoz u trgovinu', 'connect-by-code' );
		}

		if ( 'running' !== $status ) {
			return __( 'Sinkroniziram proizvode…', 'connect-by-code' );
		}

		$drafted = (int) ( $stats['drafted'] ?? 0 ) + (int) ( $stats['trashed'] ?? 0 );

		if ( 'prices' === $type ) {
			if ( $drafted > 0 ) {
				return __( 'Označavam proizvode kojih više nema na zalihi', 'connect-by-code' );
			}

			return __( 'Ažuriram cijene i zalihe u trgovini', 'connect-by-code' );
		}

		$created = (int) ( $stats['created'] ?? 0 );
		$updated = (int) ( $stats['updated'] ?? 0 );
		$skipped = (int) ( $stats['skipped'] ?? 0 );
		$errors  = (int) ( $stats['errors'] ?? 0 );

		if ( $drafted > 0 && $drafted >= $created && $drafted >= $updated ) {
			return __( 'Uklanjam proizvode kojih više nema u katalogu', 'connect-by-code' );
		}

		if ( $created > 0 && $created >= $updated ) {
			return __( 'Dodajem nove proizvode u trgovinu', 'connect-by-code' );
		}

		if ( $updated > 0 ) {
			return __( 'Ažuriram postojeće proizvode', 'connect-by-code' );
		}

		if ( $errors > 0 && $created < 1 && $updated < 1 ) {
			return __( 'Neki proizvodi nisu uspjeli — nastavljam s ostalima', 'connect-by-code' );
		}

		if ( $skipped > 0 ) {
			return __( 'Provjeravam proizvode — bez izmjena', 'connect-by-code' );
		}

		return __( 'Upisujem proizvode u trgovinu', 'connect-by-code' );
	}

	private static function maybe_enqueue_first_prices( int $supplier_id, string $type ): bool {
		if ( 'catalog' !== $type || $supplier_id < 1 ) {
			return false;
		}

		$row = self::row( $supplier_id );

		if ( ! $row || self::is_running( $row, 'prices' ) ) {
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
	private static function maybe_download( array $row, string $type, bool $force ): \WP_Error|true {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$plugin = Plugin::instance();
		$supplier = $plugin->registry()->get( $slug );

		if ( ! $supplier ) {
			return new \WP_Error( 'cbc_sync_slug', __( 'Dobavljač nije podržan.', 'connect-by-code' ) );
		}

		if ( self::prepared_files_ready( $slug, $meta ) ) {
			return true;
		}

		// Unchecking every category is a prune-only catalog: no supplier download needed.
		if ( 'catalog' === $type && array() === Feed::active_selection_ids( $row ) ) {
			// #region agent log
			file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-runner.php:maybe_download', 'message' => 'skip download prune-only', 'hypothesisId' => 'H-CAT', 'data' => [ 'slug' => $slug, 'type' => $type ] ] ) . "\n", FILE_APPEND | LOCK_EX );
			// #endregion

			return true;
		}

		// MSAN: if the products file already exists, skip the quota/guard check entirely
		// and just ensure offer sidecars are up-to-date. The guard must NOT be acquired
		// here because no HTTP download will happen.
		if ( 'msan' === $slug ) {
			$plist = (string) ( $meta['products_file'] ?? '' );
			$ready = '' !== $plist && is_readable( $plist ) && filesize( $plist ) > 256;

			if ( $ready ) {
				$credentials = $plugin->repository()->credentials( (int) ( $row['id'] ?? 0 ) );

				if ( $supplier instanceof Msan && is_array( $credentials ) ) {
					$sidecars = $supplier->ensure_offer_sidecars( $credentials );

					if ( is_wp_error( $sidecars ) ) {
						return $sidecars;
					}
				}

				return true;
			}
		}

		// #region agent log
		$_dbg_cache_file = (string) ( $meta['cache_file'] ?? '' );
		$_dbg_mtime      = ( '' !== $_dbg_cache_file && file_exists( $_dbg_cache_file ) ) ? filemtime( $_dbg_cache_file ) : 0;
		file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-runner.php:maybe_download', 'message' => 'maybe_download entry', 'hypothesisId' => 'H-A,H-B,H-C', 'data' => [ 'slug' => $slug, 'type' => $type, 'force' => $force, 'cache_file' => $_dbg_cache_file, 'cache_file_exists' => file_exists( $_dbg_cache_file ), 'cache_file_mtime' => $_dbg_mtime, 'age_seconds' => $_dbg_mtime > 0 ? ( time() - $_dbg_mtime ) : -1, 'meta_keys' => array_keys( $meta ) ] ] ) . "\n", FILE_APPEND | LOCK_EX );
		// #endregion

		$may = Quotas::may_download( $slug, $type, $row, $force );

		// #region agent log
		file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-runner.php:maybe_download', 'message' => 'after may_download', 'hypothesisId' => 'H-A,H-C,H-E', 'data' => [ 'slug' => $slug, 'type' => $type, 'force' => $force, 'may' => $may, 'guard_transient' => get_transient( 'cbc_dl_guard_' . $slug ) ] ] ) . "\n", FILE_APPEND | LOCK_EX );
		// #endregion

		if ( ! $may ) {
			$cache = (string) ( $meta['cache_file'] ?? $meta['products_file'] ?? '' );

			// #region agent log
			file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-runner.php:maybe_download', 'message' => 'skip download', 'hypothesisId' => 'H-B', 'data' => [ 'slug' => $slug, 'type' => $type, 'cache_readable' => is_readable( $cache ) ] ] ) . "\n", FILE_APPEND | LOCK_EX );
			// #endregion

			if ( '' !== $cache && is_readable( $cache ) ) {
				return true;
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

		$result = $supplier->index_catalog( $credentials, true, $scope );
		Quotas::release_guard( $slug, $type ); // Always release — success or failure.

		if ( is_wp_error( $result ) ) {
			$cache = (string) ( $meta['cache_file'] ?? $meta['products_file'] ?? '' );

			if ( '' !== $cache && is_readable( $cache ) ) {
				return true;
			}

			return $result;
		}

		Quotas::mark_download( $slug, $type );

		$merged = self::merge_download_meta( $meta, is_array( $result ) ? $result : array(), $scope );

		self::save_meta( $row, $merged );

		return true;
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
	 * @param array<string, mixed> $row
	 */
	private static function fail( array $row, string $type, string $message ): void {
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

		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => $errors > 0 ? 'import.error' : 'import.ok',
				'level'         => $errors > 0 ? Log_Store::LEVEL_ERROR : Log_Store::LEVEL_INFO,
				'message'       => sprintf(
					/* translators: 1: job label, 2: created, 3: updated, 4: skipped, 5: errors */
					__( '%1$s: kreirano %2$d, ažurirano %3$d, preskočeno %4$d, grešaka %5$d.', 'connect-by-code' ),
					$label,
					$created,
					$updated,
					$skipped,
					$errors
				),
				'context'       => $stats + array( 'type' => $type ),
			)
		);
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
