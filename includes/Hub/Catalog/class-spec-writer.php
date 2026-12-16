<?php
/**
 * Technical specifications per product. They come on their own, slower schedule.
 *
 * Each read marks the rows it describes (specs_run) instead of keeping every SKU in memory, so finish()
 * clears what this read did not describe with one statement, at any catalog size.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Spec_Writer {

	private const BATCH = 500;

	private const BYTES = 4194304;

	/** @var list<list<mixed>> Rows waiting for the batch. */
	private array $rows = array();

	private int $bytes = 0;

	private int $connection;

	/** Marks the rows of this read. */
	private string $run;

	/** Products given so far, and those an earlier slice of this read wrote (Run). */
	private int $count = 0;

	private int $skip = 0;

	private bool $resumable;

	/**
	 * @param bool $resumable The supplier gives the products from files in the same order every time, so a
	 *                        read may go on in slices (Run). Not for specs fetched per product.
	 */
	public function __construct( int $connection, bool $resumable = false ) {
		$this->connection = $connection;
		$this->resumable  = $resumable;

		if ( $resumable ) {
			$start       = Run::start( $connection );
			$this->run   = $start['id'];
			$this->skip  = $start['skip'];
			$this->count = $start['count'];

			Run::writer( $this );
		} else {
			$this->run = bin2hex( random_bytes( 8 ) );
		}
	}

	/**
	 * @param list<array{0: string, 1: string, 2: string, 3: bool}> $specs   Group, name, value, used for filters; in the supplier's order.
	 * @param array<string, mixed>|null                             $details The product's fields of a per item source (source field id => value).
	 */
	public function set( string $sku, array $specs, ?array $details = null ): void {
		++$this->count;

		if ( $this->skip > 0 ) {
			--$this->skip;

			return;
		}

		$json  = (string) json_encode( $specs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$extra = null === $details || array() === $details ? null : (string) json_encode( $details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		// Without details the hash is the one specs always had, so an update changes nothing by itself.
		$hash = md5( null === $extra ? $json : $json . "\n" . $extra );

		$this->rows[]  = array( $hash, $json, $extra, $hash, $this->run, $this->connection, $sku );
		$this->bytes  += strlen( $json ) + strlen( (string) $extra );

		if ( count( $this->rows ) >= self::BATCH || $this->bytes >= self::BYTES ) {
			$this->flush();
		}
	}

	/**
	 * Writes what it holds, before a snapshot of the refresh.
	 *
	 * @return int Products given in all.
	 */
	public function settle(): int {
		$this->flush( true );

		return $this->count;
	}

	/**
	 * Clears specs of products the supplier no longer describes.
	 *
	 * @return int Products the supplier describes.
	 */
	public function finish(): int {
		$this->flush( true );

		Db::run(
			'UPDATE {catalog_products} SET specs = NULL, details = NULL, specs_hash = NULL, specs_changed_at = UTC_TIMESTAMP()
			WHERE connection_id = ? AND (specs IS NOT NULL OR details IS NOT NULL) AND NOT (specs_run <=> ?)',
			array( $this->connection, $this->run )
		);

		return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND specs_run = ?', array( $this->connection, $this->run ) );
	}

	/**
	 * Drops the batch not written yet.
	 */
	public function abort(): void {
		$this->rows  = array();
		$this->bytes = 0;
	}

	private function flush( bool $last = false ): void {
		Worker::alive();

		$rows = $this->rows;

		$this->abort();

		if ( array() === $rows ) {
			return;
		}

		Db::transaction(
			static function () use ( $rows ): void {
				foreach ( $rows as $row ) {
					Db::run(
						'UPDATE {catalog_products}
						SET specs_changed_at = IF(specs_hash <=> ?, specs_changed_at, UTC_TIMESTAMP()), specs = ?, details = ?, specs_hash = ?, specs_run = ?
						WHERE connection_id = ? AND sku = ?',
						$row
					);
				}
			}
		);

		if ( $this->resumable ) {
			Run::advance( $this->connection, $this->count );

			if ( ! $last ) {
				Run::yield( $this->connection );
			}
		}
	}
}
