<?php
/**
 * Code values of a custom supplier's catalog (side 0) and price file (side 1) while the plugin looks for
 * the pair of columns that joins them, in a table instead of memory: a file of a million rows needs no more
 * memory than a small one. Values compare as the bytes they are (as PHP array keys did: "0123" is not "123").
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

final class Codes implements \ArrayAccess {

	private const BATCH = 1000;

	/** @var list<array{0: int, 1: string, 2: string}> */
	private array $rows = array();

	/** One side and column, for isset() of a value (Custom_File::joined_preview()). */
	private ?array $set = null;

	public function __construct( private int $connection ) {
		Db::run( 'DELETE FROM {catalog_codes} WHERE connection_id = ?', array( $connection ) );
	}

	/**
	 * @param array<string, string> $codes Column => value of one row (Custom_File::codes()).
	 */
	public function add( int $side, array $codes ): void {
		foreach ( $codes as $key => $value ) {
			$this->rows[] = array( $side, (string) $key, (string) $value );
		}

		if ( count( $this->rows ) >= self::BATCH ) {
			$this->flush();
		}
	}

	public function flush(): void {
		if ( array() === $this->rows ) {
			return;
		}

		$params = array();

		foreach ( $this->rows as [ $side, $key, $value ] ) {
			array_push( $params, $this->connection, $side, $key, $value );
		}

		Db::run(
			'INSERT IGNORE INTO {catalog_codes} (connection_id, side, k, v) VALUES ' . implode( ', ', array_fill( 0, count( $this->rows ), '(?, ?, ?, _binary ?)' ) ),
			$params
		);

		$this->rows = array();
	}

	/**
	 * Columns with at least one value, by side.
	 *
	 * @return array<int, array<string, true>>
	 */
	public function present(): array {
		$this->flush();

		$present = array(
			0 => array(),
			1 => array(),
		);

		foreach ( Db::lists( 'SELECT DISTINCT side, k FROM {catalog_codes} WHERE connection_id = ?', array( $this->connection ) ) as [ $side, $key ] ) {
			$present[ (int) $side ][ (string) $key ] = true;
		}

		return $present;
	}

	/**
	 * How many values a catalog column shares with a price file column.
	 *
	 * @return array<string, array<string, int>> Catalog column => price column => values in both.
	 */
	public function hits(): array {
		$this->flush();

		$hits = array();

		foreach ( Db::lists(
			'SELECT a.k, b.k, COUNT(*) FROM {catalog_codes} a
			JOIN {catalog_codes} b ON b.connection_id = a.connection_id AND b.side = 1 AND b.v = a.v
			WHERE a.connection_id = ? AND a.side = 0
			GROUP BY a.k, b.k',
			array( $this->connection )
		) as [ $left, $right, $count ] ) {
			$hits[ (string) $left ][ (string) $right ] = (int) $count;
		}

		return $hits;
	}

	/**
	 * The values of one column, for isset() only.
	 */
	/**
	 * Distinct codes of each column, by side.
	 *
	 * @return array{0: array<string, int>, 1: array<string, int>}
	 */
	public function sizes(): array {
		$this->flush();

		$sizes = array(
			0 => array(),
			1 => array(),
		);

		foreach ( Db::lists( 'SELECT side, k, COUNT(*) FROM {catalog_codes} WHERE connection_id = ? GROUP BY side, k', array( $this->connection ) ) as [ $side, $key, $count ] ) {
			$sizes[ (int) $side ][ (string) $key ] = (int) $count;
		}

		return $sizes;
	}

	public function of( int $side, string $key ): self {
		$this->flush();

		$copy      = clone $this;
		$copy->set = array( $side, $key );

		return $copy;
	}

	/**
	 * Whether the set has any value.
	 */
	public function any(): bool {
		return null !== $this->set && null !== Db::value( 'SELECT 1 FROM {catalog_codes} WHERE connection_id = ? AND side = ? AND k = ? LIMIT 1', array( $this->connection, $this->set[0], $this->set[1] ) );
	}

	/**
	 * Forgets one side's values, so the next file is compared with the same other side.
	 */
	public function clear_side( int $side ): void {
		$this->flush();
		Db::run( 'DELETE FROM {catalog_codes} WHERE connection_id = ? AND side = ?', array( $this->connection, $side ) );
	}

	public function clear(): void {
		$this->rows = array();
		Db::run( 'DELETE FROM {catalog_codes} WHERE connection_id = ?', array( $this->connection ) );
	}

	public function offsetExists( mixed $offset ): bool {
		return null !== $this->set && null !== Db::value(
			'SELECT 1 FROM {catalog_codes} WHERE connection_id = ? AND side = ? AND k = ? AND v = _binary ?',
			array( $this->connection, $this->set[0], $this->set[1], (string) $offset )
		);
	}

	public function offsetGet( mixed $offset ): mixed {
		return $this->offsetExists( $offset ) ? true : null;
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		throw new \LogicException( 'Read only.' );
	}

	public function offsetUnset( mixed $offset ): void {
		throw new \LogicException( 'Read only.' );
	}
}
