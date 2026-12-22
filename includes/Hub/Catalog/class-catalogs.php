<?php
/**
 * Catalog state per connection: queued -> loading (waiting) -> ready | failed.
 * A ready catalog stays usable while the next refresh runs.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Slots;

defined( 'ABSPATH' ) || exit;

class Catalogs {

	public const QUEUED = 'queued';

	public const LOADING = 'loading';

	public const WAITING = 'waiting';

	public const READY = 'ready';

	public const FAILED = 'failed';

	/** A repeated connect with the same credentials may reuse this catalog instead of calling the supplier. */
	public const REUSE = 3900;

	/**
	 * Queues a full refresh unless one is already on its way.
	 */
	public static function queue( int $connection ): void {
		// A refresh under way read the settings it started with: it finishes, then the catalog is read
		// again with the new ones (again()), never half and half.
		if ( self::busy( $connection ) && ! self::settle( $connection ) ) {
			Db::run( 'UPDATE {catalogs} SET again = 1 WHERE connection_id = ?', array( $connection ) );

			return;
		}

		Run::forget( $connection );

		Db::run(
			"INSERT INTO {catalogs} (connection_id, status, stage, progress, message, catalog_queued_at) VALUES (?, 'queued', NULL, 0, NULL, UTC_TIMESTAMP())
			ON DUPLICATE KEY UPDATE status = 'queued', stage = NULL, progress = 0, error = NULL, message = NULL, catalog_queued_at = UTC_TIMESTAMP()",
			array( $connection )
		);

		Queue::push( 'catalog_refresh', array( 'connection' => $connection ) );
	}

	/**
	 * What an import that waits for this supplier's catalog waits for (2.1.3), and the job that brings it:
	 * a check or a refresh no job would run is queued here, so the wait always has an end. 'stuck' means only
	 * the shop can end it (a refused login, a plan without room): the import stops waiting and says so.
	 *
	 * @return array{seconds: int, message: string, stuck: bool}
	 */
	public static function ensure( string $supplier ): array {
		Connections::heal();

		$connection = Connections::find( $supplier );
		$wait       = static fn ( int $seconds, string $message, bool $stuck = false ): array => array(
			'seconds' => max( 60, $seconds ),
			'message' => $message,
			'stuck'   => $stuck,
		);

		if ( null === $connection ) {
			return $wait( 0, 'Dobavljač više nije povezan.', true );
		}

		$id = (int) $connection['id'];

		if ( ! Slots::prepares( $connection ) ) {
			return $wait( 0, 'Plan licence trenutačno ne pokriva ovog dobavljača.', true );
		}

		if ( null !== ( $connection['identity_at'] ?? null ) ) {
			return $wait( 60, 'Pripremam šifre proizvoda. Uvoz se nastavlja automatski.' );
		}

		if ( null !== ( $connection['stock_at'] ?? null ) ) {
			return $wait( 60, 'Primjenjujem pravila zalihe na katalog. Uvoz se nastavlja automatski.' );
		}

		// A refused login or a wrong file needs the shop; the supplier's or the network's failure is checked
		// again within the hour (Connections::heal()).
		if ( Connections::FAILED === (string) $connection['status'] ) {
			$message = '' !== (string) ( $connection['message'] ?? '' ) ? (string) $connection['message'] : 'Provjera veze s dobavljačem nije uspjela.';

			return Connections::temporary( $connection )
				? $wait( HOUR_IN_SECONDS, $message . ' Nova provjera kreće automatski.' )
				: $wait( 0, $message, true );
		}

		if ( Connections::CHECKING === (string) $connection['status'] ) {
			$at = Queue::waiting( 'connection_check', array( 'connection' => $id, 'check' => (string) $connection['check_token'] ) );

			return $wait( $at - time(), (string) ( $connection['message'] ?? '' ) !== '' ? (string) $connection['message'] : 'Provjeravam vezu s dobavljačem. Uvoz se nastavlja kad katalog bude pročitan.' );
		}

		if ( self::busy( $id ) && ! self::settle( $id ) ) {
			$row = (array) self::find( $id );
			$at  = Queue::waiting( 'catalog_refresh', array( 'connection' => $id ) );

			return $wait( $at - time(), (string) ( $row['message'] ?? '' ) !== '' ? (string) $row['message'] : 'Katalog dobavljača se preuzima i čita. Uvoz se nastavlja automatski.' );
		}

		$row = self::find( $id );

		if ( null === $row || null === $row['refreshed_at'] ) {
			self::queue( $id );
			Events::add( $id, 'catalog.queued', 'Katalog dobavljača je zakazan za preuzimanje. Uvoz čeka da bude pročitan.' );

			return $wait( 60, 'Katalog dobavljača je zakazan za preuzimanje. Uvoz se nastavlja automatski.' );
		}

		return $wait( 60, 'Katalog dobavljača je spreman. Uvoz se nastavlja.' );
	}

	/**
	 * After a refresh ended (done or failed): the read asked for while it worked.
	 */
	public static function again( int $connection ): void {
		if ( 1 === Db::run( 'UPDATE {catalogs} SET again = 0 WHERE connection_id = ? AND again = 1', array( $connection ) ) ) {
			self::queue( $connection );
		}
	}

	/**
	 * Queues a price and stock refresh unless one is already on its way.
	 *
	 * @return bool Whether it queued one.
	 */
	public static function queue_offers( int $connection ): bool {
		$payload = array( 'connection' => $connection );

		if ( Queue::pending( 'catalog_offers', $payload ) ) {
			return false;
		}

		Db::run( 'UPDATE {catalogs} SET offers_queued_at = UTC_TIMESTAMP() WHERE connection_id = ?', array( $connection ) );

		Queue::push( 'catalog_offers', $payload );

		return true;
	}

	/**
	 * Marks a job that writes products. While it runs, shops read their changes from its start.
	 * One writer per connection at a time: the marker belongs to it, and the lock goes with its
	 * database session, also when the worker stops halfway.
	 *
	 * A refresh that continues in its next slice keeps its start ($done false), so shops read from there.
	 *
	 * @throws Retry_Later While another job writes the same catalog.
	 */
	public static function writing( int $connection, bool $writing, bool $done = true ): void {
		$lock = self::lock( $connection );

		if ( $writing && 1 !== (int) Db::value( 'SELECT GET_LOCK(?, 0)', array( $lock ) ) ) {
			throw new Retry_Later( 60, 'Katalog se upravo osvježava.' );
		}

		if ( $writing ) {
			Db::run( 'UPDATE {catalogs} SET writing_at = COALESCE(writing_at, UTC_TIMESTAMP()) WHERE connection_id = ?', array( $connection ) );
		} elseif ( $done ) {
			Db::run( 'UPDATE {catalogs} SET writing_at = NULL, written_at = UTC_TIMESTAMP() WHERE connection_id = ?', array( $connection ) );
		}

		if ( ! $writing ) {
			Db::value( 'SELECT RELEASE_LOCK(?)', array( $lock ) );
		}
	}

	/**
	 * The write lock alone, for a job that changes catalog rows outside a refresh (Custom_Identity):
	 * false while a refresh writes, or one started and paused between slices (writing_at).
	 */
	public static function claim( int $connection ): bool {
		if ( 1 !== (int) Db::value( 'SELECT GET_LOCK(?, 0)', array( self::lock( $connection ) ) ) ) {
			return false;
		}

		if ( null !== Db::value( 'SELECT writing_at FROM {catalogs} WHERE connection_id = ?', array( $connection ) ) ) {
			self::unclaim( $connection );

			return false;
		}

		return true;
	}

	public static function unclaim( int $connection ): void {
		Db::value( 'SELECT RELEASE_LOCK(?)', array( self::lock( $connection ) ) );
	}

	/**
	 * Name of the write lock. MySQL locks belong to the whole server, so the name carries this site's tables.
	 */
	private static function lock( int $connection ): string {
		return 'cbc_hub_' . md5( DB_NAME . Db::table( 'catalogs' ) ) . '_' . $connection;
	}

	/**
	 * The moment a shop's read stands for: now, or the start of a write still under way.
	 */
	public static function as_of( int $connection ): int {
		return (int) Db::value(
			'SELECT ' . sprintf( Db::UNIX, 'COALESCE(MIN(writing_at), UTC_TIMESTAMP())' ) . ' FROM {catalogs} WHERE connection_id = ?',
			array( $connection )
		);
	}

	/**
	 * Whether rows may have changed at or after this time. Without a write since, there is nothing to read.
	 */
	public static function changed_since( int $connection, int $since ): bool {
		$row = Db::row(
			'SELECT writing_at, ' . sprintf( Db::UNIX, 'written_at' ) . ' AS written FROM {catalogs} WHERE connection_id = ?',
			array( $connection )
		);

		return null === $row || null !== $row['writing_at'] || null === $row['written'] || (int) $row['written'] >= $since;
	}

	public static function mark( int $connection, string $status, string $stage = '', int $progress = 0, string $message = '', string $error = '' ): void {
		Db::run(
			'UPDATE {catalogs} SET status = ?, stage = ?, progress = ?, message = ?, error = ? WHERE connection_id = ?',
			array(
				$status,
				'' === $stage ? null : $stage,
				max( 0, min( 100, $progress ) ),
				'' === $message ? null : mb_substr( $message, 0, 500 ),
				'' === $error ? null : $error,
				$connection,
			)
		);
	}

	/**
	 * Keeps a failed price and stock refresh until one succeeds. The shop's log hears of it when the
	 * reason changes, so a refusal repeated every refresh stays one entry.
	 */
	public static function offers_failed( int $connection, string $reason, string $message ): void {
		$message = mb_substr( $message, 0, 500 );
		$current = Db::row( 'SELECT offers_error, offers_message FROM {catalogs} WHERE connection_id = ?', array( $connection ) );

		if ( null === $current || ( $current['offers_error'] === $reason && $current['offers_message'] === $message ) ) {
			return;
		}

		Db::run( 'UPDATE {catalogs} SET offers_error = ?, offers_message = ? WHERE connection_id = ?', array( $reason, $message, $connection ) );
		// The technical line only in the log: a repeated refusal stays one entry (compared without it).
		Events::add( $connection, 'offers.error', Calls::explained( $message ), $reason );
	}

	/**
	 * Price and stock arrived. After a failed refresh the shop's log hears they came back.
	 */
	public static function offers_recovered( int $connection ): void {
		if ( Db::run( 'UPDATE {catalogs} SET offers_error = NULL, offers_message = NULL WHERE connection_id = ? AND offers_error IS NOT NULL', array( $connection ) ) > 0 ) {
			Events::add( $connection, 'offers.ok' );
		}
	}

	/**
	 * A finished catalog young enough that another connect must not call the supplier again.
	 */
	public static function reusable( int $connection ): bool {
		$row = self::find( $connection );
		$at  = null === $row ? 0 : self::time( $row['refreshed_at'] ?? null );

		return null !== $row && self::READY === (string) $row['status'] && $at > time() - self::REUSE;
	}

	/**
	 * Ends a refresh that shows as under way while no job will finish it: its job was stopped by a pause
	 * or gave up without a word. The last good catalog stays; without one the refresh shows as failed.
	 *
	 * @return bool Whether it was such a refresh.
	 */
	public static function settle( int $connection ): bool {
		$payload = array( 'connection' => $connection );

		if ( Queue::pending( 'catalog_refresh', $payload ) || Queue::running( 'catalog_refresh', $payload ) ) {
			return false;
		}

		$row = self::find( $connection );

		if ( null === $row || ! in_array( (string) $row['status'], array( self::QUEUED, self::LOADING, self::WAITING ), true ) ) {
			return false;
		}

		self::abandon( $connection );
		self::interrupted( $row );

		return true;
	}

	/**
	 * The shop paused the supplier between two slices of a refresh or a specification read: the job that
	 * would go on stops here (Worker::handle()), so its mark goes now. Shops read from now again instead of
	 * from its start, the checkpoint goes, and the last good catalog stays with nothing missing.
	 */
	public static function halt( int $connection, string $pass ): void {
		Run::finish( $connection, $pass );

		try {
			self::writing( $connection, true );
			self::writing( $connection, false );
		} catch ( Retry_Later $busy ) {
			unset( $busy ); // A price list writes now; it clears the mark when it ends, the refresh no longer runs.
		}

		$row = self::find( $connection );

		if ( Run::CATALOG === $pass && null !== $row && in_array( (string) $row['status'], array( self::QUEUED, self::LOADING, self::WAITING ), true ) ) {
			self::interrupted( $row );
		}
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function interrupted( array $row ): void {
		if ( null !== $row['refreshed_at'] ) {
			self::mark( (int) $row['connection_id'], self::READY, '', 100 );
		} else {
			self::mark( (int) $row['connection_id'], self::FAILED, '', 0, 'Preuzimanje kataloga je prekinuto. Pokreni ga ponovo.', 'interrupted' );
		}
	}

	/**
	 * A refresh that will not go on (paused between slices, given up): shops read from now again, and its
	 * checkpoint and lookups go. What it wrote stays; nothing goes missing without a whole catalog.
	 */
	public static function abandon( int $connection ): void {
		Db::run( 'UPDATE {catalogs} SET writing_at = NULL, written_at = UTC_TIMESTAMP() WHERE connection_id = ? AND writing_at IS NOT NULL', array( $connection ) );
		Run::finish( $connection, Run::CATALOG );
	}

	/**
	 * A download already running for this connection.
	 */
	public static function busy( int $connection ): bool {
		$row = self::find( $connection );

		return null !== $row && in_array( (string) $row['status'], array( self::QUEUED, self::LOADING, self::WAITING ), true );
	}

	/**
	 * A refused file (damaged, cut, without products) says the last good catalog stays only when there is
	 * one: on a first connection nothing was kept.
	 */
	public static function kept( int $connection, string $message, string $reason ): string {
		if ( ! in_array( $reason, array( 'format', 'empty' ), true ) || null === ( self::find( $connection )['refreshed_at'] ?? null ) ) {
			return $message;
		}

		return rtrim( $message ) . ' Zadržan je zadnji ispravan katalog.';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( int $connection ): ?array {
		return Db::row( 'SELECT * FROM {catalogs} WHERE connection_id = ?', array( $connection ) );
	}

	/**
	 * Catalog as the plugin sees it.
	 *
	 * @return array{status: string, stage: string, progress: int, message: string, error: string, products: int, available: int, requested: int, categories: int, brands: int, refreshed_at: int, specs_at: int, offers_at: int}
	 */
	public static function view( int $connection ): array {
		$row = self::find( $connection ) ?? array();

		return array(
			'status'       => (string) ( $row['status'] ?? 'none' ),
			'stage'        => (string) ( $row['stage'] ?? '' ),
			'progress'     => (int) ( $row['progress'] ?? 0 ),
			'message'      => (string) ( $row['message'] ?? '' ),
			'error'        => (string) ( $row['error'] ?? '' ),
			'products'     => (int) ( $row['products'] ?? 0 ),
			'available'    => (int) ( $row['available'] ?? 0 ),
			'requested'    => (int) ( $row['requested'] ?? 0 ),
			'categories'   => (int) ( $row['categories'] ?? 0 ),
			'brands'       => (int) ( $row['brands'] ?? 0 ),
			'refreshed_at' => self::time( $row['refreshed_at'] ?? null ),
			'specs_at'     => self::time( $row['specs_at'] ?? null ),
			'offers_at'    => self::time( $row['offers_at'] ?? null ),
		);
	}

	public static function time( mixed $value ): int {
		return null === $value ? 0 : (int) strtotime( $value . ' UTC' );
	}
}
