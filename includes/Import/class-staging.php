<?php
/**
 * Writes normalized records into cbc_feed in batches. A source only writes the fields it maps, so
 * a catalog and a price list of the same supplier merge into one row per sku. Each row keeps two
 * hashes: content and offer (cost, stock, in_stock, stock_status, stock_raw, msrp), so step 3 can update prices and stock
 * without touching content. Nothing is ever deleted or hidden here.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;

defined( 'ABSPATH' ) || exit;

class Staging {

	private const BATCH = 500;

	/** Bytes of one INSERT, well under the smallest usual max_allowed_packet. */
	private const MAX_SQL = 4 * 1024 * 1024;

	public array $counts = array(
		'new'       => 0,
		'content'   => 0,
		'offer'     => 0,
		'unchanged' => 0,
	);

	/** @var array<string, array> Records waiting for the next batch, by sku. */
	private array $buffer = array();

	/** @var array<string, true> Skus this source already wrote in this run. */
	private array $touched = array();

	/**
	 * @param string   $supplier Profile id.
	 * @param string   $source   Source id, kept in the row's _sources for require_sources.
	 * @param int      $run      The run this write belongs to.
	 * @param bool     $catalog  Catalog sources mark rows with the run; price sources do not.
	 * @param string[] $fields   Fields the source maps.
	 * @param string   $main     The main source, when this is another one: counts its skus the main source has (joined).
	 * @param string[] $all      Fields any source of the supplier maps: a field no source maps any more leaves the row.
	 */
	public function __construct( private string $supplier, private string $source, private int $run, private bool $catalog, private array $fields, private string $main = '', private array $all = array() ) {
		if ( '' !== $main ) {
			$this->counts['joined'] = 0;
		}
	}

	public function add( array $record ): void {
		$sku = $record['sku'];

		if ( isset( $this->buffer[ $sku ] ) ) {
			$record = self::collect( $this->buffer[ $sku ], $record );
		}

		$this->buffer[ $sku ] = $record;

		if ( count( $this->buffer ) >= self::BATCH ) {
			$this->flush();
		}
	}

	public function finish(): array {
		$this->flush();

		return $this->counts;
	}

	private function flush(): void {
		global $wpdb;

		if ( ! $this->buffer ) {
			return;
		}

		$table    = Schema::feed();
		$skus     = array_keys( $this->buffer );
		$holders  = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
		$existing = array();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders are ours.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data, content_hash, offer_hash, run FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $this->supplier, ...$skus ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$existing[ $row['sku'] ] = $row;
		}

		$write = array();
		$touch = array();

		foreach ( $this->buffer as $sku => $record ) {
			$sku  = (string) $sku;
			$old  = $existing[ $sku ] ?? null;
			$data = $old ? (array) json_decode( $old['data'], true ) : array();

			if ( '' !== $this->main && ! isset( $this->touched[ $sku ] ) && in_array( $this->main, (array) ( $data['_sources'] ?? array() ), true ) ) {
				++$this->counts['joined'];
			}

			if ( $this->all ) {
				$data = array_intersect_key( $data, array_flip( array_merge( $this->all, array( '_sources' ) ) ) );
			}

			// A sku seen again in this run (rows split across batches) adds to what it wrote before.
			$data = isset( $this->touched[ $sku ] ) ? self::collect( $data, $record ) : array_merge( $data, array_intersect_key( $record, array_flip( $this->fields ) ) );

			$data['sku'] = $sku;

			$known            = in_array( $this->source, (array) ( $data['_sources'] ?? array() ), true );
			$data['_sources'] = array_values( array_unique( array_merge( (array) ( $data['_sources'] ?? array() ), array( $this->source ) ) ) );

			sort( $data['_sources'] );
			ksort( $data );

			[ $content, $offer ] = self::hashes( $data );

			$first                 = ! isset( $this->touched[ $sku ] );
			$this->touched[ $sku ] = true;

			if ( ! $old ) {
				$this->counts['new'] += $first ? 1 : 0;
			} elseif ( $content !== $old['content_hash'] || $offer !== $old['offer_hash'] ) {
				if ( $first ) {
					$this->counts['content'] += $content !== $old['content_hash'] ? 1 : 0;
					$this->counts['offer']   += $content === $old['content_hash'] ? 1 : 0;
				}
			} else {
				$this->counts['unchanged'] += $first ? 1 : 0;

				// Same values, but this source had not been recorded yet: write it without counting a change.
				if ( $known ) {
					if ( $this->catalog && (int) $old['run'] !== $this->run ) {
						$touch[] = (int) $old['id'];
					}

					continue;
				}
			}

			$write[] = array( $sku, (string) ( $data['ean'] ?? '' ), $content, $offer, self::encode( $data ) );
		}

		$this->buffer = array();

		$this->upsert( $write );

		if ( $touch ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are integers.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET run = %d WHERE id IN (" . implode( ',', $touch ) . ')', $this->run ) );
		}
	}

	/**
	 * @param array $rows sku, ean, content hash, offer hash, data.
	 */
	private function upsert( array $rows ): void {
		global $wpdb;

		$table = Schema::feed();
		$now   = current_time( 'mysql', true );

		// Price sources leave the run alone: it tracks what the catalog still lists.
		$run = $this->catalog ? 'run = VALUES(run),' : '';
		$sql = array();
		$len = 0;

		foreach ( $rows as $i => $row ) {
			$value = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %d, %s)', $this->supplier, $row[0], $row[1], $row[2], $row[3], $row[4], $this->run, $now );
			$sql[] = $value;
			$len  += strlen( $value );

			if ( $len < self::MAX_SQL && array_key_last( $rows ) !== $i ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- values prepared above.
			$wpdb->query( "INSERT INTO {$table} (supplier, sku, ean, content_hash, offer_hash, data, run, updated) VALUES " . implode( ',', $sql ) . " ON DUPLICATE KEY UPDATE ean = VALUES(ean), content_hash = VALUES(content_hash), offer_hash = VALUES(offer_hash), data = VALUES(data), {$run} updated = VALUES(updated)" );

			$sql = array();
			$len = 0;
		}
	}

	/** Every staged row of the supplier goes through the next offer run again (its rules changed). */
	public static function reapply( string $supplier ): void {
		global $wpdb;

		$wpdb->update( Schema::feed(), array( 'offer_applied' => '' ), array( 'supplier' => $supplier ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A batch of the supplier's staged rows read again by a new stock spec (mode or rules) from the
	 * value each row keeps (stock_raw), without a fetch; a changed offer is applied by the next run.
	 * A row staged before it kept one (stock without stock_raw) stays until the next fetch (old).
	 *
	 * @param array $spec Stock::spec().
	 * @return array{cursor: int, rows: int, changed: int, old: int} rows: 0 when the end is reached.
	 */
	public static function restock( string $supplier, array $spec, string $decimal, int $cursor, int $limit ): array {
		global $wpdb;

		$table = Schema::feed();
		$out   = array( 'cursor' => $cursor, 'rows' => 0, 'changed' => 0, 'old' => 0 );
		$data  = array();
		$offer = array();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM {$table} WHERE supplier = %s AND id > %d ORDER BY id LIMIT %d", $supplier, $cursor, $limit ), ARRAY_A );

		foreach ( $rows as $row ) {
			$was           = (array) json_decode( (string) $row['data'], true );
			$out['cursor'] = (int) $row['id'];
			++$out['rows'];

			if ( ! array_key_exists( 'stock_raw', $was ) ) {
				$out['old'] += array_key_exists( 'stock', $was ) ? 1 : 0;
				continue;
			}

			$now = array_merge( $was, Stock::fields( $spec, null === $was['stock_raw'] ? null : (string) $was['stock_raw'], $decimal ) );

			if ( $now !== $was ) {
				$data[]  = $wpdb->prepare( 'WHEN %d THEN %s', $row['id'], self::encode( $now ) );
				$offer[] = $wpdb->prepare( 'WHEN %d THEN %s', $row['id'], self::hashes( $now )[1] );
				++$out['changed'];
			}
		}

		if ( $data ) {
			$ids = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- parts prepared above.
			$wpdb->query( "UPDATE {$table} SET data = CASE id " . implode( ' ', $data ) . ' ELSE data END, offer_hash = CASE id ' . implode( ' ', $offer ) . " ELSE offer_hash END WHERE id IN ({$ids})" );
		}

		return $out;
	}

	/** Every staged row of the supplier writes its content again (its mapping changed). */
	public static function rewrite( string $supplier ): void {
		global $wpdb;

		$wpdb->update( Schema::feed(), array( 'content_applied' => '' ), array( 'supplier' => $supplier ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rows apply still has to look at, from the cursor on: an offer or content not applied yet, or a
	 * catalog row older than the last good run (left the feed). The mode narrows it down.
	 *
	 * @param string $mode Applier::MODES.
	 */

	public static function candidates( string $supplier, int $cursor, int $good_run, string $mode, int $limit ): array {
		global $wpdb;

		$table = Schema::feed();
		$where = array(
			'all'     => 'offer_hash <> offer_applied OR content_hash <> content_applied OR run < %d',
			'offer'   => 'offer_hash <> offer_applied OR run < %d',
			'content' => 'content_hash <> content_applied AND %d > 0',
		)[ $mode ];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and conditions are ours.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data, content_hash, offer_hash, content_applied, offer_applied, run FROM {$table} WHERE supplier = %s AND id > %d AND ( {$where} ) ORDER BY id LIMIT %d", $supplier, $cursor, $good_run, $limit ), ARRAY_A );
	}

	/**
	 * Deletes up to $limit staged rows of a supplier that was removed.
	 *
	 * @return int Rows deleted.
	 */
	public static function forget( string $supplier, int $limit ): int {
		global $wpdb;

		$table = Schema::feed();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s LIMIT %d", $supplier, $limit ) );
	}

	/**
	 * Marks rows as applied (step 3) after their write, so a run that stops halfway goes on without
	 * writing them twice.
	 *
	 * @param array<int, array{0: string, 1: string}> $applied content_applied, offer_applied by row id.
	 */
	public static function applied( array $applied ): void {
		global $wpdb;

		if ( ! $applied ) {
			return;
		}

		$table   = Schema::feed();
		$content = array();
		$offer   = array();

		foreach ( $applied as $id => [ $c, $o ] ) {
			$content[] = $wpdb->prepare( 'WHEN %d THEN %s', $id, $c );
			$offer[]   = $wpdb->prepare( 'WHEN %d THEN %s', $id, $o );
		}

		$ids = implode( ',', array_map( 'intval', array_keys( $applied ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- parts prepared above.
		$wpdb->query( "UPDATE {$table} SET content_applied = CASE id " . implode( ' ', $content ) . ' END, offer_applied = CASE id ' . implode( ' ', $offer ) . " END WHERE id IN ({$ids})" );
	}

	/**
	 * Hashes of a row's content and offer. Canonical JSON, so the same data gives the same hash.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function hashes( array $data ): array {
		// Bookkeeping keys (_sources) are not data.
		$data    = array_filter( $data, static fn( $key ) => '_' !== $key[0], ARRAY_FILTER_USE_KEY );
		// The stock's status and its value as the feed has it are part of the offer (Stock).
		$offer   = array_intersect_key( $data, array_flip( array_merge( Profile::fields( 'part', 'offer' ), array( 'stock_status', 'stock_raw' ) ) ) );
		$content = array_diff_key( $data, $offer );

		ksort( $offer );
		ksort( $content );

		return array( md5( self::encode( $content ) ), md5( self::encode( $offer ) ) );
	}

	/**
	 * JSON with the shortest exact floats (271.2, not 271.19999999999999), whatever php.ini says,
	 * so the same data gives the same hash on every host.
	 */
	public static function encode( array $data ): string {
		$precision = ini_get( 'serialize_precision' );

		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$json = (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		ini_set( 'serialize_precision', (string) $precision ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		return $json;
	}

	/**
	 * Merges a later row of the same sku: lists are added to, other fields take the later value.
	 */
	private static function collect( array $into, array $record ): array {
		$gather = Profile::fields( 'gather' );

		foreach ( $record as $field => $value ) {
			// The shop's lists (attributes, taxonomies) gather too; its other targets are single values.
			if ( ( in_array( $field, $gather, true ) || Targets::is( (string) $field ) ) && is_array( $value ) ) {
				$merged         = array_merge( (array) ( $into[ $field ] ?? array() ), $value );
				$into[ $field ] = array_is_list( $merged ) ? array_values( array_unique( $merged ) ) : $merged;
			} elseif ( null !== $value && '' !== $value && array() !== $value ) {
				$into[ $field ] = $value;
			}
		}

		return $into;
	}
}
