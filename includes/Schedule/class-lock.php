<?php
/**
 * One supplier, one job at a time. The lock is a row in wp_options (expiry:token, what the admin
 * shows) and a session lock of the database (GET_LOCK) held by the job's connection; the row is
 * written and read with plain SQL, never through get_option(), so a persistent object cache cannot
 * hand out a stale lock.
 *
 * Fenced at the level of every statement: the session lock is freed only when the holder's
 * connection ends (the process ended, crashed, was killed, the host restarted, the connection was
 * dropped) or the holder frees it, so while any statement of the holder runs on that connection, the
 * lock is still its own. While a lock is held, wpdb never opens a new connection (reconnect_retries
 * 0: a statement on a dropped connection fails and is not repeated) and every query that would run
 * on another connection than the one holding the session lock is refused (fence(), the query
 * filter, last). A holder whose connection ended therefore cannot write anything, including through
 * WooCommerce's CRUD, which goes through the same wpdb, and stops (Lock_Lost); the next job takes the lock over once the row
 * expired and the session lock is free, and undoes what a dead read left (Fetcher::recover()). A
 * holder that lost its lock otherwise (the supplier was deleted) stops at its next check (check(),
 * Budget::over(), every save of state) with Lock_Lost.
 *
 * Without what this needs (GET_LOCK able to hold several locks, one plain connection to the
 * database) nothing is processed: unsupported() says why, and the cycles show it as an alert.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

defined( 'ABSPATH' ) || exit;

class Lock {

	private const PREFIX = 'cbc_lock_';

	/** Renew (and verify) at most this often. */
	private const BEAT = 10;

	/** Locks this process holds now. @var Lock[] */
	private static array $held = array();

	/** wpdb's reconnect_retries while no lock is held. */
	private static int $retries = 5;

	/** Whether acquire() took over a lock whose holder stopped renewing it. */
	public bool $expired = false;

	private string $token = '';
	private int $beaten   = 0;
	private bool $lost    = false;

	/** The database connection holding the session lock. */
	private ?object $session = null;

	public function __construct( private string $supplier, private int $ttl = 120 ) {}

	public function acquire(): bool {
		global $wpdb;

		if ( '' !== self::unsupported() ) {
			return false;
		}

		$name  = self::PREFIX . $this->supplier;
		$named = $this->named();
		$mine  = array_filter( self::$held, fn( $l ) => $l->supplier === $this->supplier );

		// Held by this connection, but by no job of this process: left by an earlier request on a reused (persistent) connection.
		for ( $i = 0; ! $mine && $i < 100 && '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IF( IS_USED_LOCK( %s ) = CONNECTION_ID(), RELEASE_LOCK( %s ), 0 )', $named, $named ) ); $i++ ) {
			continue;
		}

		// A job of this process holds it (a nested job waits like any other); 0: a live holder elsewhere.
		if ( $mine || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $named ) ) ) {
			return false;
		}

		$token = wp_generate_password( 20, false );
		$value = ( time() + $this->ttl ) . ':' . $token;

		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );

		$this->expired = false;
		$taken         = 1 === (int) $wpdb->rows_affected;

		if ( ! $taken ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) < %d", $value, $name, time() ) );
			$taken         = 1 === (int) $wpdb->rows_affected;
			$this->expired = $taken;
		}

		if ( ! $taken ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $named ) );

			return false;
		}

		if ( ! self::$held ) {
			// From now on no statement is repeated on a new connection, and none runs on one (fence()).
			self::$retries = (int) $wpdb->reconnect_retries;
			$wpdb->reconnect_retries = 0; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a wpdb property, not a global.
			add_filter( 'query', array( self::class, 'fence' ), PHP_INT_MAX );
		}

		$this->token   = $token;
		$this->beaten  = time();
		$this->lost    = false;
		$this->session = $wpdb->dbh;

		self::$held[ spl_object_id( $this ) ] = $this;

		return true;
	}

	/**
	 * The query filter while a lock is held: a statement that would run on another connection than
	 * the one holding the session lock never runs; the job stops there (Lock_Lost), so nothing after
	 * it reads stale results or writes.
	 *
	 * @param string $query The statement.
	 * @throws Lock_Lost When the statement would run without the session lock.
	 */
	public static function fence( $query ) {
		global $wpdb;

		foreach ( self::$held as $lock ) {
			if ( $wpdb->dbh !== $lock->session ) {
				$lock->lost = true;

				throw new Lock_Lost( $lock->supplier );
			}
		}

		return $query;
	}

	/**
	 * Extends the lock while the job still runs and tells whether it is still this job's: the row
	 * carries its token and the connection that took it still holds the session lock.
	 */
	public function beat( bool $now = false ): bool {
		global $wpdb;

		if ( '' === $this->token || $this->lost ) {
			return false;
		}

		if ( $wpdb->dbh !== $this->session ) {
			$this->lost = true;

			return false;
		}

		if ( ! $now && time() - $this->beaten < self::BEAT ) {
			return true;
		}

		$name = self::PREFIX . $this->supplier;

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s", ( time() + $this->ttl ) . ':' . $this->token, $name, '%:' . $wpdb->esc_like( $this->token ) ) );

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, IS_USED_LOCK( %s ) = CONNECTION_ID() AS mine FROM {$wpdb->options} WHERE option_name = %s", $this->named(), $name ), ARRAY_A );

		$this->beaten = time();
		$this->lost   = $this->lost || ! $row || ! str_ends_with( (string) $row['option_value'], ':' . $this->token ) || '1' !== (string) $row['mine'];

		return ! $this->lost;
	}

	/**
	 * Before a write, a commit or an apply: stops (Lock_Lost) when a lock this process holds is no
	 * longer its own. Without a lock held (admin screens) nothing is checked.
	 *
	 * @param bool $now Verify against the database now (a commit point), not only every BEAT seconds.
	 * @throws Lock_Lost When the lock went to someone else.
	 */
	public static function check( bool $now = false ): void {
		foreach ( self::$held as $lock ) {
			if ( ! $lock->beat( $now ) ) {
				throw new Lock_Lost( $lock->supplier );
			}
		}
	}

	/**
	 * Frees the lock, only when it is still this job's; with the last one, wpdb works as before.
	 */
	public function release(): void {
		global $wpdb;

		if ( '' !== $this->token && $wpdb->dbh === $this->session && ! $this->lost ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", self::PREFIX . $this->supplier, '%:' . $wpdb->esc_like( $this->token ) ) );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->named() ) );
		}

		unset( self::$held[ spl_object_id( $this ) ] );
		$this->token   = '';
		$this->session = null;

		if ( ! self::$held && has_filter( 'query', array( self::class, 'fence' ) ) ) {
			remove_filter( 'query', array( self::class, 'fence' ), PHP_INT_MAX );
			$wpdb->reconnect_retries = self::$retries; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a wpdb property, not a global.
		}
	}

	/**
	 * Why this host cannot run the supplier jobs safely, or '': the database must hold several
	 * session locks at once (MySQL 5.7.5+, MariaDB) and wpdb must be one plain connection (not a
	 * drop-in with several connections, not a persistent connection kept after the process).
	 */
	public static function unsupported(): string {
		global $wpdb;
		static $why = null;

		if ( null !== $why ) {
			return $why;
		}

		$host = (string) $wpdb->dbhost;
		$info = (string) $wpdb->db_server_info();
		$how  = '';

		if ( ! $wpdb->dbh instanceof \mysqli || property_exists( $wpdb, 'dbhs' ) ) {
			$how = __( 'baza nije jedna standardna veza (dodatak s više veza baze)', 'connect-by-code' );
		} elseif ( str_starts_with( $host, 'p:' ) ) {
			$how = __( 'trajna veza s bazom (p: u DB_HOST)', 'connect-by-code' );
		} elseif ( ! str_contains( $info, 'MariaDB' ) && version_compare( (string) $wpdb->db_version(), '5.7.5', '<' ) ) {
			$how = __( 'MySQL stariji od 5.7.5', 'connect-by-code' );
		} else {
			$probe = 'cbc_' . md5( DB_NAME . '|' . $wpdb->options . '|probe' );
			$got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $probe ) );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $probe ) );
			$how = '1' === (string) $got ? '' : __( 'baza ne podržava GET_LOCK', 'connect-by-code' );
		}

		/* translators: %s: what the host lacks */
		$why = '' === $how ? '' : sprintf( __( 'Hosting ne podržava sigurno zaključavanje obrade dobavljača (%s); sinkronizacija je zaustavljena da se podaci ne bi istodobno mijenjali. Potrebni su MySQL 5.7.5+ ili MariaDB s GET_LOCK i jedna obična veza s bazom; obratite se hostingu.', 'connect-by-code' ), $how );

		return $why;
	}

	/**
	 * When the supplier's lock expires, or 0 when nobody holds it.
	 */
	public static function until( string $supplier ): int {
		global $wpdb;

		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $supplier ) );
		$until = (int) strtok( $value, ':' );

		return $until > time() ? $until : 0;
	}

	/**
	 * Whether someone holds the lock: held (renewed in time), expired (its holder stopped without
	 * freeing it: the process ended) or free (freed, or never taken).
	 */
	public static function state( string $supplier ): string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $supplier ) );

		if ( null === $value ) {
			return 'free';
		}

		return (int) strtok( (string) $value, ':' ) > time() ? 'held' : 'expired';
	}

	public static function forget( string $supplier ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => self::PREFIX . $supplier ) );
	}

	/** The session lock's name: one per site and supplier, as the database server is shared. */
	private function named(): string {
		global $wpdb;

		return 'cbc_' . md5( DB_NAME . '|' . $wpdb->options . '|' . $this->supplier );
	}
}
