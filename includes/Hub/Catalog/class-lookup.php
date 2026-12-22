<?php
/**
 * A supplier's price list or price file by key, in a table instead of a PHP array, so a large file never
 * sits whole in memory. It behaves as the array the hub built: isset, read, unset for the rest of this
 * read, foreach in the file's order and count. Keys compare exactly, as PHP array keys do.
 *
 * The rows stay for the next slice of the same refresh: a file read once is not read again while it is
 * the same file (path, size and time). Catalogs drop them when their refresh ends.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

/**
 * @implements \ArrayAccess<string, mixed>
 * @implements \IteratorAggregate<string, mixed>
 */
final class Lookup implements \ArrayAccess, \Countable, \IteratorAggregate {

	private const BATCH = 500;

	private const BYTES = 4194304;

	private const OPTION = 'cbc_hub_lookup_';

	/** @var array<string, array{0: string, 1: string}> Rows waiting for the batch, by hash. */
	private array $rows = array();

	private int $bytes = 0;

	/** @var array<string, true> Keys taken out for the rest of this read (unset). */
	private array $gone = array();

	private function __construct( private int $connection, private string $name, private bool $last, private bool $lists = false ) {}

	/**
	 * The lookup filled from $file: read again only when the file changed. $fill puts the rows.
	 *
	 * @param callable(Lookup): void $fill
	 * @param bool                   $last  A repeated key keeps its last row (else the first), in the first one's place.
	 * @param bool                   $lists Every row of a repeated key, in the file's order: a read gives the list
	 *                                      of rows (2.1.8), never one of them.
	 */
	public static function of( int $connection, string $name, string $file, callable $fill, bool $last = false, bool $lists = false ): self {
		$lookup = new self( $connection, $name, $last, $lists );
		$print  = self::print( $file );

		if ( get_option( self::OPTION . $connection . '_' . $name ) === $print ) {
			return $lookup;
		}

		$lookup->clear();
		$fill( $lookup );
		$lookup->flush();
		update_option( self::OPTION . $connection . '_' . $name, $print, false );

		return $lookup;
	}

	/**
	 * Rows a refresh keeps in the table while it reads (rows waiting to be grouped), in the order put.
	 * Fresh empties it first; otherwise a later slice of the refresh goes on with what is there. Writes
	 * what it holds before every snapshot of the refresh (Run::writer()).
	 */
	public static function spool( int $connection, string $name, bool $fresh ): self {
		$spool = new self( $connection, $name, true );

		if ( $fresh ) {
			$spool->clear();
		}

		Run::writer( $spool );

		return $spool;
	}

	public function settle(): int {
		$this->flush();

		return 0;
	}

	/**
	 * Drops a connection's lookups, after its refresh or with the connection. Their file prints go through
	 * delete_option(), so no cached print (in this process or a persistent object cache) says a dropped
	 * table is still filled.
	 */
	public static function drop( int $connection ): void {
		Db::run( 'DELETE FROM {catalog_lookup} WHERE connection_id = ?', array( $connection ) );

		global $wpdb;

		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION . $connection . '_' ) . '%' ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			delete_option( (string) $name );
		}
	}

	/**
	 * What a refresh's snapshot keeps (Run::keep()): the rows already taken. The rows sit in the table.
	 *
	 * @return array{connection: int, name: string, last: bool, gone: array<string, true>}
	 */
	public function __serialize(): array {
		$this->flush();

		return array(
			'connection' => $this->connection,
			'name'       => $this->name,
			'last'       => $this->last,
			'lists'      => $this->lists,
			'gone'       => $this->gone,
		);
	}

	/**
	 * @param array{connection: int, name: string, last: bool, gone: array<string, true>} $data
	 */
	public function __unserialize( array $data ): void {
		$this->connection = (int) $data['connection'];
		$this->name       = (string) $data['name'];
		$this->last       = (bool) $data['last'];
		$this->lists      = ! empty( $data['lists'] );
		$this->gone       = is_array( $data['gone'] ) ? $data['gone'] : array();
	}

	public function put( string $key, mixed $row ): void {
		$hash = md5( $key );

		// Lists: each row is appended, length first, to what the key holds (here or in the table).
		if ( $this->lists ) {
			$value = serialize( $row ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			$value = pack( 'N', strlen( $value ) ) . $value;

			if ( isset( $this->rows[ $hash ] ) ) {
				$this->rows[ $hash ][1] .= $value;
			} else {
				$this->rows[ $hash ] = array( $key, $value );
			}

			$this->bytes += strlen( $value );

			if ( count( $this->rows ) >= self::BATCH || $this->bytes >= self::BYTES ) {
				$this->flush();
			}

			return;
		}

		if ( ! $this->last && isset( $this->rows[ $hash ] ) ) {
			return;
		}

		$value                = serialize( $row ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- exact bytes back, unlike JSON.
		$this->rows[ $hash ]  = array( $key, $value );
		$this->bytes         += strlen( $key ) + strlen( $value );

		if ( count( $this->rows ) >= self::BATCH || $this->bytes >= self::BYTES ) {
			$this->flush();
		}
	}

	public function offsetExists( mixed $offset ): bool {
		return null !== $this->find( (string) $offset );
	}

	public function offsetGet( mixed $offset ): mixed {
		$found = $this->find( (string) $offset );

		return null === $found ? null : $found[0];
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		$this->put( (string) $offset, $value );
	}

	public function offsetUnset( mixed $offset ): void {
		$this->gone[ (string) $offset ] = true;
	}

	public function count(): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup} WHERE connection_id = ? AND name = ?', array( $this->connection, $this->name ) ) - count( $this->gone );
	}

	/**
	 * Rows in the file's order, without the ones taken out.
	 */
	public function getIterator(): \Generator {
		$after = 0;

		do {
			$rows = Db::rows(
				'SELECT id, k, v FROM {catalog_lookup} WHERE connection_id = ? AND name = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
				array( $this->connection, $this->name, $after )
			);

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];

				if ( ! isset( $this->gone[ $row['k'] ] ) ) {
					yield (string) $row['k'] => $this->lists ? self::unpack_list( (string) $row['v'] ) : unserialize( (string) $row['v'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				}
			}
		} while ( self::BATCH === count( $rows ) );
	}

	/**
	 * Rows of a spool from row $index on, by their number. A spool is written in its keys' order, and writing a
	 * key again keeps its row (the id), so the id order is the row order. Rows in $skip (numbers as keys) are
	 * passed over without being read.
	 *
	 * @param array<int, mixed> $skip
	 * @return \Generator<int, mixed>
	 */
	public function from( int $index, array $skip = array() ): \Generator {
		$this->flush();

		$after = 0 === $index ? 0 : (int) Db::value(
			'SELECT id FROM {catalog_lookup} WHERE connection_id = ? AND name = ? AND hash = UNHEX(?)',
			array( $this->connection, $this->name, md5( self::number( $index ) ) )
		) - 1;

		if ( $after < 0 ) {
			return;
		}

		do {
			$rows = Db::rows(
				'SELECT id, k, v FROM {catalog_lookup} WHERE connection_id = ? AND name = ? AND id > ? ORDER BY id LIMIT ' . self::BATCH,
				array( $this->connection, $this->name, $after )
			);

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];

				if ( isset( $skip[ (int) $row['k'] ] ) ) {
					continue;
				}

				yield (int) $row['k'] => unserialize( (string) $row['v'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			}
		} while ( self::BATCH === count( $rows ) );
	}

	/**
	 * Rows of a spool by their numbers, in one query.
	 *
	 * @param list<int> $indexes
	 * @return array<int, mixed>
	 */
	public function many( array $indexes ): array {
		$this->flush();

		$out = array();

		foreach ( array_chunk( $indexes, 500 ) as $chunk ) {
			$rows = Db::rows(
				'SELECT k, v FROM {catalog_lookup} WHERE connection_id = ? AND name = ? AND hash IN (' . implode( ', ', array_fill( 0, count( $chunk ), 'UNHEX(?)' ) ) . ')',
				array_merge( array( $this->connection, $this->name ), array_map( static fn ( int $index ): string => md5( self::number( $index ) ), $chunk ) )
			);

			foreach ( $rows as $row ) {
				$out[ (int) $row['k'] ] = unserialize( (string) $row['v'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			}
		}

		return $out;
	}

	/**
	 * The key of row $index of a spool.
	 */
	public static function number( int $index ): string {
		return sprintf( '%012d', $index );
	}

	/**
	 * @return array{0: mixed}|null
	 */
	private function find( string $key ): ?array {
		if ( isset( $this->gone[ $key ] ) ) {
			return null;
		}

		$row = Db::row(
			'SELECT k, v FROM {catalog_lookup} WHERE connection_id = ? AND name = ? AND hash = UNHEX(?)',
			array( $this->connection, $this->name, md5( $key ) )
		);

		if ( null === $row || (string) $row['k'] !== $key ) {
			return null;
		}

		if ( $this->lists ) {
			return array( self::unpack_list( (string) $row['v'] ) );
		}

		return array( unserialize( (string) $row['v'], array( 'allowed_classes' => false ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	}

	private function clear(): void {
		Db::run( 'DELETE FROM {catalog_lookup} WHERE connection_id = ? AND name = ?', array( $this->connection, $this->name ) );
		delete_option( self::OPTION . $this->connection . '_' . $this->name );
	}

	private function flush(): void {
		if ( array() === $this->rows ) {
			return;
		}

		$params = array();

		foreach ( $this->rows as $hash => [ $key, $value ] ) {
			array_push( $params, $this->connection, $this->name, $hash, $key, $value );
		}

		Db::run(
			'INSERT ' . ( $this->last || $this->lists ? '' : 'IGNORE ' ) . 'INTO {catalog_lookup} (connection_id, name, hash, k, v) VALUES '
			. implode( ', ', array_fill( 0, count( $this->rows ), '(?, ?, UNHEX(?), _binary ?, _binary ?)' ) )
			. ( $this->lists ? ' ON DUPLICATE KEY UPDATE v = CONCAT(v, VALUES(v))' : ( $this->last ? ' ON DUPLICATE KEY UPDATE v = VALUES(v)' : '' ) ),
			$params
		);

		$this->rows  = array();
		$this->bytes = 0;
	}

	/**
	 * The rows of a key kept as a list.
	 *
	 * @return list<mixed>
	 */
	private static function unpack_list( string $bytes ): array {
		$out = array();
		$at  = 0;
		$end = strlen( $bytes );

		while ( $at + 4 <= $end ) {
			$size  = (int) unpack( 'N', substr( $bytes, $at, 4 ) )[1];
			$out[] = unserialize( substr( $bytes, $at + 4, $size ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$at   += 4 + $size;
		}

		return $out;
	}

	private static function print( string $file ): string {
		clearstatcache( true, $file );

		// The name, not the path: a refresh reads pinned copies of the same files (Files::pin()).
		return is_file( $file ) ? basename( $file ) . '|' . filesize( $file ) . '|' . filemtime( $file ) : '';
	}
}
