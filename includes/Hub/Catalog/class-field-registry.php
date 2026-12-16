<?php
/**
 * The connection's register of source fields: every field its files have had, with its source, its path
 * in the file and a first non-empty example. Fed by the catalog refresh, the price list refresh and a
 * local read of the files already downloaded; never by a request of its own.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Xml;

defined( 'ABSPATH' ) || exit;

final class Field_Registry {

	/** Rows written in one statement. */
	private const BATCH = 200;

	/** Days without a read meeting a field before the field leaves the register (unless it is mapped). */
	public const STALE = 30;

	/** Message of the exception that ends a local read when its time is up. */
	private const STOP = 'cbc-field-scan-stop';

	/** Time (microtime) a local read of stored files stops at; the next refresh learns the rest. */
	private float $until = INF;

	private int $connection;

	/** @var array<string, array{0: bool, 1: bool}>|null Key => [has an example, has a source]. */
	private ?array $known = null;

	/** @var array<string, array{0: string, 1: string, 2: string}> Rows to write: key => [source, path, example]. */
	private array $learned = array();

	/** Records of a local read an earlier slice already learned from, and records met so far in this read. */
	private int $skip = 0;

	private int $records = 0;

	/** @var array<string, true> Keys met in this read, for their last time seen (save()). */
	private array $met = array();

	public function __construct( int $connection, int $skip = 0 ) {
		$this->connection = $connection;
		$this->skip       = max( 0, $skip );
	}

	/**
	 * Counts one record of a local read. False for a record an earlier slice already read: it is skipped.
	 */
	public function record(): bool {
		return ++$this->records > $this->skip;
	}

	/**
	 * Records met so far: the next slice of the same local read skips them.
	 */
	public function records(): int {
		return $this->records;
	}

	/**
	 * Notes the fields of one record. Source and path come from Source_Fields::origin(): a field id's, or an
	 * own supplier's first level column read in this process. Others are the supplier's own keys.
	 *
	 * @param array<string, mixed> $values
	 */
	public function see( array $values ): void {
		if ( null === $this->known ) {
			$this->known = array();

			foreach ( Db::lists( "SELECT field_key, IF(sample IS NULL OR sample = '', 0, 1), IF(source = '', 0, 1) FROM {catalog_fields} WHERE connection_id = ?", array( $this->connection ) ) as [ $key, $has, $sourced ] ) {
				$this->known[ (string) $key ] = array( (bool) (int) $has, (bool) (int) $sourced );
			}
		}

		foreach ( $values as $key => $value ) {
			$key = (string) $key;

			if ( str_starts_with( $key, 'cbc_' ) ) {
				continue;
			}

			$this->met[ $key ] = true;

			$origin = Source_Fields::origin( $key ) ?? array( '', $key );
			$known  = $this->known[ $key ] ?? null;

			// Known with an example, and with its source when one is known now: nothing to add.
			if ( null !== $known && $known[0] && ( $known[1] || '' === $origin[0] ) ) {
				continue;
			}

			if ( Source_Fields::secret( $origin[1] ) ) {
				$this->known[ $key ] = array( true, true );
				continue;
			}

			$sample = Source_Fields::sample( $value );

			if ( null !== $known && '' === $sample && ( $known[1] || '' === $origin[0] ) ) {
				continue;
			}

			$this->known[ $key ]   = array( '' !== $sample, '' !== $origin[0] );
			$this->learned[ $key ] = array( $origin[0], mb_substr( $origin[1], 0, 500 ), $sample );

			if ( count( $this->learned ) >= self::BATCH ) {
				$this->save();
			}
		}
	}

	public function until( float $time ): void {
		$this->until = $time;
	}

	public function time_up(): bool {
		return microtime( true ) > $this->until;
	}

	/**
	 * Learns from every record of a file already on disk, until the time is up. No request is made.
	 *
	 * @param callable(\DOMElement): ?array<string, mixed> $fields A record's fields, null to skip it.
	 * @return bool Whether the whole file was read (a missing file has nothing to read).
	 */
	public function xml( string $file, string $tag, callable $fields ): bool {
		if ( ! is_file( $file ) ) {
			return true;
		}

		try {
			Xml::each(
				$file,
				$tag,
				function ( \DOMElement $element ) use ( $fields ): void {
					if ( ! $this->record() ) {
						return;
					}

					$values = $fields( $element );

					if ( null !== $values ) {
						$this->see( $values );
					}

					if ( $this->time_up() ) {
						throw new \OverflowException( self::STOP );
					}
				}
			);
		} catch ( \OverflowException $stop ) {
			if ( self::STOP !== $stop->getMessage() ) {
				throw $stop;
			}

			$this->save();

			return false;
		}

		$this->save();

		return true;
	}

	public function save(): void {
		$this->touch();

		if ( array() === $this->learned ) {
			return;
		}

		$params = array();

		foreach ( $this->learned as $key => [ $source, $path, $sample ] ) {
			array_push( $params, $this->connection, $key, $source, $path, $sample );
		}

		// A row learned without its source (before the source was known) takes it once it is.
		Db::run(
			'INSERT INTO {catalog_fields} (connection_id, field_key, source, path, sample, seen_at) VALUES '
				. implode( ', ', array_fill( 0, count( $this->learned ), '(?, ?, ?, ?, ?, UTC_TIMESTAMP())' ) )
				. " ON DUPLICATE KEY UPDATE path = IF(source = '' AND VALUES(source) <> '', VALUES(path), path), source = IF(source = '' AND VALUES(source) <> '', VALUES(source), source),"
				. " sample = IF(sample IS NULL OR sample = '', VALUES(sample), sample)",
			$params
		);

		$this->learned = array();
	}

	/**
	 * Marks the fields met since the last save as seen now, so a field the supplier stopped sending can
	 * be told from one that is only missing from some products (Field_Registry::prune()).
	 */
	private function touch(): void {
		if ( array() === $this->met ) {
			return;
		}

		foreach ( array_chunk( array_keys( $this->met ), 500 ) as $keys ) {
			Db::run(
				'UPDATE {catalog_fields} SET seen_at = UTC_TIMESTAMP() WHERE connection_id = ? AND field_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '?' ) ) . ') AND (seen_at IS NULL OR seen_at < UTC_TIMESTAMP() - INTERVAL 1 HOUR)',
				array_merge( array( $this->connection ), $keys )
			);
		}

		$this->met = array();
	}

	/**
	 * Drops fields of a source read whole since that no read has met for STALE days and that the mapping
	 * does not use. A field missing from some products, or from a source that was not read, stays.
	 *
	 * @param list<string> $read   Sources read whole now.
	 * @param list<string> $mapped Keys the saved mapping uses.
	 */
	public static function prune( int $connection, array $read, array $mapped ): int {
		if ( array() === $read ) {
			return 0;
		}

		return Db::run(
			'DELETE FROM {catalog_fields} WHERE connection_id = ? AND source IN (' . implode( ', ', array_fill( 0, count( $read ), '?' ) ) . ')
			AND seen_at < UTC_TIMESTAMP() - INTERVAL ' . self::STALE . ' DAY'
			. ( array() === $mapped ? '' : ' AND field_key NOT IN (' . implode( ', ', array_fill( 0, count( $mapped ), '?' ) ) . ')' ),
			array_merge( array( $connection ), $read, $mapped )
		);
	}
}
