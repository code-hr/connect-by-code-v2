<?php
/**
 * One catalog or specification refresh across several Action Scheduler actions, so a shared host that
 * ends long PHP requests still finishes it, and a killed or failed action goes on where it stopped.
 *
 * The job works for a limited time (a slice), then hands over to its next action (Slice_Pause). The files
 * it reads are pinned for the whole refresh (hard links, Files::pin()): a price list downloaded meanwhile
 * never changes what the refresh reads. Files that changed before they were pinned start it over with a new
 * time.
 *
 * Checkpoints (snapshots): at a record boundary of a reading pass (Run::boundary()), at most every few
 * seconds, the writers write what they hold and the snapshot is saved: where each pass stands in its file
 * (the reader's cursor: CSV and JSON byte offsets, XML the record number with its start found by Xml_Cursor
 * and checked against the record itself), the supplier's own state (Run::keep(): categories collected, price
 * rows used...) and the records written. The next slice restores that state and the reader goes on at the
 * cursor, so nothing before it is read again. What a slice did after its last snapshot is done again;
 * upserts by hash make that change nothing. Code without checkpoints keeps the earlier way: the next slice
 * reads the same files from the start and the writers skip the records already written.
 *
 * Products go missing only in Store::finish(), after the whole catalog is written.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Turn;

defined( 'ABSPATH' ) || exit;

final class Run {

	public const CATALOG = 'catalog';

	public const SPECS = 'specs';

	private const OPTION = 'cbc_hub_run_';

	/** Seconds one action works before it hands over. Halved after a slice died, down to MIN_SLICE. */
	private const SLICE = 60;

	private const MIN_SLICE = 15;

	/** Seconds between snapshots: what a killed slice loses at most. */
	private const SNAPSHOT_EVERY = 5;

	/** Seconds a slice works before it gives way to a waiting price job, so a catalog still moves on. */
	private const YIELD_AFTER = 5;

	private static int $connection = 0;

	private static string $kind = '';

	/** @var array<string, mixed>|null print, seen_at, id, done, from, slice, oldest. */
	private static ?array $state = null;

	/** @var array{id: string, written: int, vars: array<string, mixed>, cursors: array<string, mixed>}|null */
	private static ?array $resumed = null;

	/** @var array<string, mixed> References to the supplier's state. */
	private static array $kept = array();

	/** @var array<string, mixed> Cursors of passes, as of the last boundary. */
	private static array $cursors = array();

	/** @var list<object> Writers that write what they hold before a snapshot (settle()). */
	private static array $writers = array();

	private static float $since = 0.0;

	private static float $saved = 0.0;

	private static bool $wrote = false;

	/** Record boundaries this slice reached: from the second one on, it passed a record. */
	private static int $reached = 0;

	private static string $pin = '';

	/**
	 * The job's slice begins. A saved checkpoint pins the files it read and brings back its snapshot.
	 */
	public static function open( int $connection, string $kind ): void {
		$state = get_option( self::key( $connection, $kind ) );

		self::reset();

		self::$connection = $connection;
		self::$kind       = $kind;
		self::$state      = is_array( $state ) && isset( $state['print'], $state['seen_at'], $state['id'], $state['done'] ) ? $state : null;
		self::$since      = microtime( true );
		self::$saved      = self::$since;

		if ( null === self::$state ) {
			return;
		}

		self::$state['from'] = (int) self::$state['done'];
		self::save();

		if ( is_dir( Files::own( $connection, self::folder() ) ) ) {
			self::$pin = self::folder();
		}

		$snapshot = self::read_snapshot();

		if ( null !== $snapshot && $snapshot['id'] === self::$state['id'] ) {
			self::$resumed = $snapshot;
			self::$cursors = $snapshot['cursors'];
		}
	}

	public static function close(): void {
		self::reset();
	}

	/**
	 * Whether this slice continues a refresh, so the files already downloaded serve as they are.
	 */
	public static function pinned(): bool {
		return null !== self::$state;
	}

	/**
	 * The folder of pinned copies of this connection's refresh, or '' to read the connection's own files.
	 */
	public static function pin( int $connection ): string {
		return $connection === self::$connection ? self::$pin : '';
	}

	/**
	 * Whether a refresh of the connection is under way (any kind).
	 */
	public static function running( int $connection ): bool {
		return false !== get_option( self::key( $connection, self::CATALOG ) ) || false !== get_option( self::key( $connection, self::SPECS ) );
	}

	/**
	 * Whether a refresh of the connection is under way whose files are not pinned, so a new download would
	 * change what it reads (a host without hard links).
	 */
	public static function unpinned( int $connection ): bool {
		foreach ( array( self::CATALOG, self::SPECS ) as $kind ) {
			if ( false !== get_option( self::key( $connection, $kind ) ) && ! is_dir( Files::own( $connection, '.pin-' . $kind ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The writer starts: the time and id of this refresh, the records to skip (refreshes without
	 * snapshots) and the records written before (with a snapshot). Without an open run (a check, the
	 * wizard) a refresh is one piece, as on the hub.
	 *
	 * @return array{seen_at: string, id: string, skip: int, count: int}
	 */
	public static function start( int $connection ): array {
		if ( $connection !== self::$connection || '' === self::$kind ) {
			return array(
				'seen_at' => gmdate( 'Y-m-d H:i:s' ),
				'id'      => bin2hex( random_bytes( 8 ) ),
				'skip'    => 0,
				'count'   => 0,
			);
		}

		$print = Files::print( $connection );

		if ( null === self::$state || self::$state['print'] !== $print ) {
			wp_delete_file( Files::own( $connection, '.state-' . self::$kind ) );
			Files::unpin( $connection, self::folder() );

			self::$pin     = '';
			self::$resumed = null;
			self::$cursors = array_fill_keys( array_keys( self::$cursors ), null );
			self::$state   = array(
				'print'   => $print,
				'seen_at' => gmdate( 'Y-m-d H:i:s' ),
				'id'      => bin2hex( random_bytes( 8 ) ),
				'done'    => 0,
				'from'    => 0,
				'slice'   => (int) ( self::$state['slice'] ?? self::SLICE ),
				'oldest'  => Files::oldest( $connection ),
			);

			if ( Files::pin( $connection, self::folder() ) ) {
				self::$pin = self::folder();
			}

			self::save();
		}

		return array(
			'seen_at' => self::$state['seen_at'],
			'id'      => self::$state['id'],
			'skip'    => null === self::$resumed && ! self::snapshots() ? (int) self::$state['done'] : 0,
			'count'   => null === self::$resumed ? 0 : (int) self::$resumed['written'],
		);
	}

	/**
	 * Time of this catalog refresh, for the product writer and Store::finish().
	 */
	public static function seen_at( int $connection ): string {
		return self::start( $connection )['seen_at'];
	}

	/**
	 * When the price data this refresh writes was downloaded at the latest (the oldest of its files), so it
	 * never overwrites a price list read later. Outside a refresh: now.
	 */
	public static function data_time( int $connection ): float {
		if ( $connection !== self::$connection || null === self::$state ) {
			return microtime( true );
		}

		return (float) ( self::$state['oldest'] ?? 0 );
	}

	/**
	 * Supplier state that must survive a slice: restored from the snapshot this slice resumed from, and
	 * saved by reference at every snapshot. Without an open run it does nothing.
	 */
	public static function keep( string $name, mixed &$value ): void {
		if ( '' === self::$kind ) {
			return;
		}

		if ( null !== self::$resumed && array_key_exists( $name, self::$resumed['vars'] ) ) {
			$value = self::$resumed['vars'][ $name ];
		}

		self::$kept[ $name ] = &$value;
	}

	/**
	 * Where a reading pass stopped in the snapshot this slice resumed from: null to read it from the start,
	 * true when it had ended. The pass takes part in snapshots from now on.
	 */
	public static function cursor( string $pass ): mixed {
		if ( '' === self::$kind ) {
			return null;
		}

		if ( ! array_key_exists( $pass, self::$cursors ) ) {
			self::$cursors[ $pass ] = null;
		}

		return self::$cursors[ $pass ];
	}

	/**
	 * A reading pass ended: a later slice does not read it again.
	 */
	public static function passed( string $pass ): void {
		if ( '' !== self::$kind ) {
			self::$cursors[ $pass ] = true;
		}
	}

	/**
	 * A pass that runs again in a later attempt of the same refresh (specifications fetched per product are
	 * written after every round): it starts from the beginning next time.
	 */
	public static function restart( string $pass ): void {
		if ( '' === self::$kind || null === self::$state ) {
			return;
		}

		self::$cursors[ $pass ] = null;
		self::snapshot();
	}

	/**
	 * A writer that holds rows until its batch is full: settle() writes them before every snapshot and
	 * returns how many records it has written in all.
	 */
	public static function writer( object $writer ): void {
		if ( '' !== self::$kind ) {
			self::$writers[] = $writer;
		}
	}

	/**
	 * Whether this refresh keeps snapshots, so writers do not skip records and do not hand over mid-record.
	 */
	public static function snapshots(): bool {
		return '' !== self::$kind && ( array() !== self::$kept || array() !== self::$cursors );
	}

	/**
	 * A record boundary of a reading pass: every record before it is done, nothing of the next one. Saves a
	 * snapshot every few seconds and hands over once the slice is used up.
	 *
	 * @param callable(): mixed $cursor Where the pass would go on; called only when a snapshot is saved.
	 * @throws Slice_Pause
	 */
	public static function boundary( string $pass, callable $cursor ): void {
		if ( '' === self::$kind || null === self::$state ) {
			return;
		}

		// A slice hands over once it moved on: it wrote, or it passed a record (a pass that only skips
		// records, as the plain rows after the families of variations, would otherwise never hand over).
		$now = microtime( true );
		$due = ( self::$wrote || ++self::$reached > 1 ) && self::spent( $now );

		if ( ! $due && $now - self::$saved < self::SNAPSHOT_EVERY ) {
			return;
		}

		self::$cursors[ $pass ] = $cursor();
		self::snapshot();

		if ( $due ) {
			throw new Slice_Pause();
		}
	}

	/**
	 * A batch is written: $done records in all, counted from the start of the refresh.
	 */
	public static function advance( int $connection, int $done ): void {
		if ( $connection !== self::$connection || null === self::$state ) {
			return;
		}

		self::$wrote = true;

		if ( ! self::snapshots() ) {
			self::$state['done'] = $done;
			self::save();
		}
	}

	/**
	 * Hands over to the next action once the slice is used up and this one wrote something new. Only for
	 * refreshes without snapshots; the others hand over at a boundary.
	 *
	 * @throws Slice_Pause
	 */
	public static function yield( int $connection ): void {
		if ( $connection === self::$connection && null !== self::$state && ! self::snapshots() && self::$wrote && self::spent( microtime( true ) ) ) {
			throw new Slice_Pause();
		}
	}

	/**
	 * Seconds a slice may work, for loops that stop on their own (specifications fetched per product).
	 */
	public static function budget(): int {
		return '' === self::$kind ? self::SLICE : self::slice();
	}

	/**
	 * A result built from whole files (a map of the supplier's side files) kept for the rest of the refresh,
	 * so a later slice reads it instead of the files. Rebuilt when one of the files changed.
	 *
	 * @param list<string>      $files
	 * @param callable(): mixed $build
	 */
	public static function memo( int $connection, string $name, array $files, callable $build ): mixed {
		if ( $connection !== self::$connection || null === self::$state ) {
			return $build();
		}

		$prints = array();

		foreach ( $files as $file ) {
			clearstatcache( true, $file );
			$prints[] = is_file( $file ) ? basename( $file ) . '|' . filesize( $file ) . '|' . filemtime( $file ) : '';
		}

		$path = Files::own( $connection, '.memo-' . self::$kind . '-' . md5( $name ) );
		$head = md5( self::$state['id'] . "\n" . implode( "\n", $prints ) );
		$data = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( is_string( $data ) && str_starts_with( $data, $head . "\n" ) ) {
			$value = unserialize( substr( $data, 33 ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			unset( $data );

			if ( false !== $value ) {
				return $value;
			}
		}

		unset( $data );
		$value = $build();
		self::write_file( $path, $head . "\n" . serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

		return $value;
	}

	/**
	 * The refresh ended, done or given up: its checkpoint, snapshot, side results, pinned files and lookups go.
	 */
	public static function finish( int $connection, string $kind ): void {
		delete_option( self::key( $connection, $kind ) );

		foreach ( glob( Files::own( $connection, '.memo-' . $kind . '-*' ) ) ?: array() as $file ) {
			wp_delete_file( $file );
		}

		wp_delete_file( Files::own( $connection, '.state-' . $kind ) );
		Files::unpin( $connection, '.pin-' . $kind );

		if ( self::CATALOG === $kind ) {
			Lookup::drop( $connection );
		}

		if ( $connection === self::$connection && $kind === self::$kind ) {
			self::$state   = null;
			self::$resumed = null;
			self::$kept    = array();
			self::$cursors = array();
			self::$pin     = '';
		}
	}

	/**
	 * Every refresh of a connection, when it is removed or a new full refresh starts.
	 */
	public static function forget( int $connection ): void {
		self::finish( $connection, self::CATALOG );
		self::finish( $connection, self::SPECS );
	}

	/**
	 * A slice died. True when it still moved the refresh on: the next attempt is no new attempt, and the
	 * slices get shorter, since the host evidently ends requests sooner.
	 */
	public static function progressed( int $connection, string $kind ): bool {
		$state = get_option( self::key( $connection, $kind ) );

		if ( ! is_array( $state ) || (int) ( $state['done'] ?? 0 ) <= (int) ( $state['from'] ?? 0 ) ) {
			return false;
		}

		$state['from']  = (int) $state['done'];
		$state['slice'] = max( self::MIN_SLICE, intdiv( (int) ( $state['slice'] ?? self::SLICE ), 2 ) );
		update_option( self::key( $connection, $kind ), $state, false );

		return true;
	}

	/**
	 * Ids of connections with a refresh under way, for housekeeping.
	 *
	 * @return list<int>
	 */
	public static function connections(): array {
		global $wpdb;

		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return array_values( array_unique( array_map( static fn ( string $name ): int => (int) substr( $name, strrpos( $name, '_' ) + 1 ), $names ) ) );
	}

	/**
	 * Writers write what they hold, then the snapshot file is saved, then the count that marks progress for
	 * a slice that dies (progressed()).
	 */
	private static function snapshot(): void {
		$written = 0;

		foreach ( self::$writers as $writer ) {
			$written = max( $written, (int) $writer->settle() );
		}

		$vars = array();

		foreach ( self::$kept as $name => $value ) {
			$vars[ $name ] = $value;
		}

		self::write_file(
			Files::own( self::$connection, '.state-' . self::$kind ),
			serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				array(
					'id'      => self::$state['id'],
					'written' => $written,
					'vars'    => $vars,
					'cursors' => self::$cursors,
				)
			)
		);

		self::$saved         = microtime( true );
		self::$state['done'] = max( (int) self::$state['done'] + 1, $written );
		self::save();
	}

	/**
	 * @return array{id: string, written: int, vars: array<string, mixed>, cursors: array<string, mixed>}|null
	 */
	private static function read_snapshot(): ?array {
		$path = Files::own( self::$connection, '.state-' . self::$kind );
		$data = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_string( $data ) ) {
			return null;
		}

		$snapshot = unserialize( $data, array( 'allowed_classes' => array( Lookup::class ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		return is_array( $snapshot ) && isset( $snapshot['id'], $snapshot['written'], $snapshot['vars'], $snapshot['cursors'] ) ? $snapshot : null;
	}

	/**
	 * Whole or not at all: a process killed while writing leaves the earlier file.
	 */
	private static function write_file( string $path, string $data ): void {
		$part = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.part';

		if ( false === file_put_contents( $part, $data ) || ! rename( $part, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $part );

			throw new \RuntimeException( 'Cannot save the refresh checkpoint.' );
		}

		chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	}

	/**
	 * Whether this slice should hand over: its time is used up, memory runs low, or a price job of the plugin
	 * waits after this slice worked a few seconds (Turn). The next action goes on from the checkpoint.
	 */
	private static function spent( float $now ): bool {
		$elapsed = $now - self::$since;

		return $elapsed >= self::slice() || Turn::spent() || ( $elapsed >= self::YIELD_AFTER && Turn::urgent( self::SPECS === self::$kind ? 15 : 10 ) );
	}

	/**
	 * Seconds of this slice: the saved length, at most what Action Scheduler gives one batch of its runner
	 * (so the shop's other jobs are not held back) and at most half of a PHP time limit the host keeps.
	 */
	private static function slice(): int {
		$slice  = (int) ( self::$state['slice'] ?? self::SLICE );
		$limit  = (int) ini_get( 'max_execution_time' );
		$runner = (int) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter.

		if ( $runner > 0 ) {
			$slice = min( $slice, max( self::MIN_SLICE, $runner ) );
		}

		return $limit > 0 ? max( 5, min( $slice, intdiv( $limit, 2 ) ) ) : $slice;
	}

	private static function reset(): void {
		self::$connection = 0;
		self::$kind       = '';
		self::$state      = null;
		self::$resumed    = null;
		self::$kept       = array();
		self::$cursors    = array();
		self::$writers    = array();
		self::$wrote      = false;
		self::$reached    = 0;
		self::$pin        = '';
	}

	private static function folder(): string {
		return '.pin-' . self::$kind;
	}

	private static function save(): void {
		update_option( self::key( self::$connection, self::$kind ), self::$state, false );
	}

	private static function key( int $connection, string $kind ): string {
		return self::OPTION . $kind . '_' . $connection;
	}
}
