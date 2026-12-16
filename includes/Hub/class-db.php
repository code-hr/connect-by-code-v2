<?php
/**
 * SQL for the local hub, on WordPress's own database connection.
 *
 * The hub's code is kept as it ran on hub.code.hr: `?` placeholders, rows as arrays, an exception on
 * any database error. Table names are written {name} and become this site's cbc_hub_ tables. Every
 * time is UTC: the SQL uses UTC_TIMESTAMP() and reads DATETIME columns with Db::UNIX, never the
 * session's time zone, which belongs to WordPress.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Db {

	/** Unix time of a UTC DATETIME, independent of the session time zone: sprintf( Db::UNIX, 'column' ). */
	public const UNIX = "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', %s)";

	/** Whether a transaction() is open on the connection. */
	private static bool $open = false;

	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_hub_' . $name;
	}

	/**
	 * Runs a statement and returns the rows it changed.
	 *
	 * @param array<int, mixed> $params
	 */
	public static function run( string $sql, array $params = array() ): int {
		self::query( $sql, $params );

		return (int) mysqli_affected_rows( self::link() );
	}

	/**
	 * @param array<int, mixed> $params
	 * @return list<array<string, mixed>>
	 */
	public static function rows( string $sql, array $params = array() ): array {
		$result = self::query( $sql, $params );
		$rows   = $result instanceof \mysqli_result ? $result->fetch_all( MYSQLI_ASSOC ) : array();

		if ( $result instanceof \mysqli_result ) {
			$result->free();
		}

		return $rows;
	}

	/**
	 * Rows as lists of values, in the column order of the query.
	 *
	 * @param array<int, mixed> $params
	 * @return list<list<mixed>>
	 */
	public static function lists( string $sql, array $params = array() ): array {
		$result = self::query( $sql, $params );
		$rows   = $result instanceof \mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array();

		if ( $result instanceof \mysqli_result ) {
			$result->free();
		}

		return $rows;
	}

	/**
	 * The first column of every row.
	 *
	 * @param array<int, mixed> $params
	 * @return list<mixed>
	 */
	public static function column( string $sql, array $params = array() ): array {
		return array_map( static fn ( array $row ) => $row[0], self::lists( $sql, $params ) );
	}

	/**
	 * @param array<int, mixed> $params
	 * @return array<string, mixed>|null
	 */
	public static function row( string $sql, array $params = array() ): ?array {
		return self::rows( $sql, $params )[0] ?? null;
	}

	/**
	 * @param array<int, mixed> $params
	 * @return mixed
	 */
	public static function value( string $sql, array $params = array() ) {
		return self::lists( $sql, $params )[0][0] ?? null;
	}

	/**
	 * Runs the work in one transaction: all of it or nothing.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public static function transaction( callable $work ) {
		self::query( 'START TRANSACTION' );
		self::$open = true;

		if ( ! has_action( 'shutdown', array( self::class, 'abandon' ) ) ) {
			add_action( 'shutdown', array( self::class, 'abandon' ), 0 );
		}

		try {
			$result = $work();
		} catch ( \Throwable $error ) {
			self::$open = false;
			self::query( 'ROLLBACK' );

			throw $error;
		}

		try {
			self::query( 'COMMIT' );
		} finally {
			self::$open = false;
		}

		return $result;
	}

	/**
	 * A process that ends inside a transaction (a fatal error, the host's time limit) leaves it open on
	 * WordPress's own connection: what shutdown writes next there (Action Scheduler marking the action failed,
	 * the job queued again by Worker::lost()) would go into it and vanish with the connection, leaving the
	 * action in progress and the job gone. Rolled back before Action Scheduler's fatal error monitor runs.
	 */
	public static function abandon(): void {
		global $wpdb;

		if ( ! self::$open ) {
			return;
		}

		self::$open = false;

		if ( $wpdb->dbh instanceof \mysqli ) {
			mysqli_query( $wpdb->dbh, 'ROLLBACK' );
		}
	}

	/**
	 * @param array<int, mixed> $params
	 * @return \mysqli_result|bool
	 * @throws \RuntimeException On a database error.
	 */
	private static function query( string $sql, array $params = array() ) {
		$link   = self::link();
		$sql    = (string) preg_replace_callback( '/\{([a-z_]+)\}/', static fn ( array $match ): string => self::table( $match[1] ), $sql );
		$sql    = self::bind( $link, $sql, $params );
		$result = mysqli_query( $link, $sql );

		if ( false === $result ) {
			throw new \RuntimeException( 'Database: ' . mysqli_error( $link ) );
		}

		return $result;
	}

	/**
	 * Puts each value in place of its `?`, quoted for this connection. A `?` inside a quoted literal stays.
	 *
	 * @param array<int, mixed> $params
	 */
	private static function bind( \mysqli $link, string $sql, array $params ): string {
		if ( array() === $params ) {
			return $sql;
		}

		$params = array_values( $params );
		$out    = '';
		$quote  = '';
		$index  = 0;
		$length = strlen( $sql );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '' !== $quote ) {
				$out .= $char;

				if ( '\\' === $char && $i + 1 < $length ) {
					$out .= $sql[ ++$i ];
				} elseif ( $char === $quote ) {
					$quote = '';
				}

				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
				$out  .= $char;
				continue;
			}

			if ( '?' !== $char ) {
				$out .= $char;
				continue;
			}

			if ( ! array_key_exists( $index, $params ) ) {
				throw new \RuntimeException( 'Database: missing parameter ' . $index );
			}

			$out .= self::literal( $link, $params[ $index++ ] );
		}

		if ( $index !== count( $params ) ) {
			throw new \RuntimeException( 'Database: unused parameters' );
		}

		return $out;
	}

	/**
	 * @param mixed $value
	 */
	private static function literal( \mysqli $link, $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		if ( is_int( $value ) ) {
			return (string) $value;
		}

		if ( is_float( $value ) ) {
			return is_finite( $value ) ? "'" . (string) $value . "'" : 'NULL';
		}

		return "'" . mysqli_real_escape_string( $link, (string) $value ) . "'";
	}

	private static function link(): \mysqli {
		global $wpdb;

		$link = $wpdb->dbh;

		if ( ! $link instanceof \mysqli ) {
			throw new \RuntimeException( 'Database: no connection' );
		}

		return $link;
	}
}
