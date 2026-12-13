<?php
/**
 * Writes normalized records into cbc_feed in batches. A source only writes the fields it maps, so
 * a catalog and a price list of the same supplier merge into one row per sku. Each row keeps two
 * hashes: content and offer (cost, stock, in_stock, stock_status, stock_raw, msrp), so step 3 can update prices and stock
 * without touching content. Nothing is ever deleted or hidden here.
 *
 * A linked source (Profile::links()) is no product: its records are staged as an index of its own
 * (index()), one row per value of its identifier, never as products of the supplier; Resolver adds
 * their values to the rows of the products that name them. Repeated records of one identifier that
 * give one field different values mark it as conflicting (_conflict): such a value is never chosen.
 *
 * A mapping with rules (Record_Rules) keeps its candidates in the row (_rec: by source and field):
 * repeated rows of one sku add theirs, only what can still be selected stays (keep() is the same for
 * any split of the rows), and the field's value is chosen from them; an index keeps the candidates of
 * each identifier, and Resolver chooses a product's value from those of every record it reaches.
 *
 * A read writes as it goes, so before a batch changes rows, what they were goes into the read's undo
 * set ($guard, undo()): rows of cbc_feed itself, written first and once per sku (INSERT IGNORE), so
 * they survive a fatal error, a killed process or a restart. A read that fails (broken, empty, a
 * suspicious drop) or dies is rolled back (rollback(): batch by batch, safe to repeat after it is
 * stopped itself), and the rows stay the last valid version of every source; a read that succeeds
 * is committed by the state that records it (Fetcher), and its undo set then goes (commit()).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Lock;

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

	/** Rows this read changes are first kept in its undo set (rollback()). */
	public bool $guard = false;

	/** Columns a row gets back from the undo set. */
	private const UNDO = array( 'ean', 'data', 'content_hash', 'offer_hash', 'content_applied', 'offer_applied', 'run' );

	/**
	 * @param string   $supplier Profile id.
	 * @param string   $source   Source id, kept in the row's _sources for require_sources.
	 * @param int      $run      The run this write belongs to.
	 * @param bool     $catalog  Catalog sources mark rows with the run; price sources do not.
	 * @param string[] $fields   Fields the source maps.
	 * @param string   $main     The main source, when this is another one: counts its skus the main source has (joined).
	 * @param string[] $all      Fields any source of the supplier maps: a field no source maps any more leaves the row.
	 * @param bool     $strict   A linked source's index: repeated records of one identifier mark different values as conflicting.
	 * @param array    $ruled    The source's mappings with rules (Normalizer::ruled()).
	 */
	public function __construct( private string $supplier, private string $source, private int $run, private bool $catalog, private array $fields, private string $main = '', private array $all = array(), private bool $strict = false, private array $ruled = array() ) {
		if ( $strict ) {
			$this->fields[] = '_conflict';
		}

		if ( '' !== $main ) {
			$this->counts['joined'] = 0;
		}

		// A chain's candidates (description~1) keep their field (Staging::fallback()).
		$this->all = array_values( array_unique( array_merge( $all, array_map( array( Profile::class, 'base' ), $all ) ) ) );
	}

	/**
	 * Each field of a chain (Profile::chains()) as its first valid candidate, in order: a value that is
	 * neither missing, empty text nor an empty list (0 and false are values). None valid: the field
	 * keeps what it had, so an empty or unreadable value never takes the place of a valid one.
	 */
	public static function fallback( array $data ): array {
		$chains = array();

		foreach ( array_keys( $data ) as $key ) {
			if ( preg_match( '/^(.+)' . Profile::CHAIN . '(\d+)$/', (string) $key, $m ) ) {
				$chains[ $m[1] ][ (int) $m[2] ] = $key;
			}
		}

		foreach ( $chains as $field => $keys ) {
			ksort( $keys );

			foreach ( $keys as $key ) {
				$value = $data[ $key ];

				if ( null !== $value && array() !== $value && ! ( is_string( $value ) && '' === trim( $value ) ) ) {
					$data[ $field ] = $value;
					break;
				}
			}
		}

		return $data;
	}

	public function add( array $record ): void {
		$sku = $record['sku'];

		if ( isset( $this->buffer[ $sku ] ) ) {
			$record = self::collect( $this->buffer[ $sku ], $record, $this->strict );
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
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, ean, data, content_hash, offer_hash, content_applied, offer_applied, run FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $this->supplier, ...$skus ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$existing[ $row['sku'] ] = $row;
		}

		// A read of a source with rules goes on in another task: skus its earlier tasks wrote are in
		// the read's undo set, so their candidates add up as in one task (keep() of the parts).
		if ( $this->ruled && $this->guard ) {
			$fresh = array_values( array_filter( array_map( 'strval', $skus ), fn( $sku ) => ! isset( $this->touched[ $sku ] ) ) );

			if ( $fresh ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders are ours.
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT sku FROM {$table} WHERE supplier = %s AND sku IN (" . implode( ',', array_fill( 0, count( $fresh ), '%s' ) ) . ')', self::undo( $this->supplier ), ...$fresh ) ) as $sku ) {
					$this->touched[ (string) $sku ] = true;
				}
			}
		}

		$write = array();
		$touch = array();
		$undo  = array();

		foreach ( $this->buffer as $sku => $record ) {
			$sku  = (string) $sku;
			$old  = $existing[ $sku ] ?? null;
			$data = $old ? (array) json_decode( $old['data'], true ) : array();
			$was  = $data;

			if ( '' !== $this->main && ! isset( $this->touched[ $sku ] ) && in_array( $this->main, (array) ( $data['_sources'] ?? array() ), true ) ) {
				++$this->counts['joined'];
			}

			if ( $this->all ) {
				$data = array_intersect_key( $data, array_flip( array_merge( $this->all, array( '_sources', '_resolved' ) ) ) );
			}

			$links = (array) ( $data['_link'] ?? array() );
			$recs  = (array) ( $data['_rec'] ?? array() );

			// A sku seen again in this run (rows split across batches) adds to what it wrote before.
			if ( isset( $this->touched[ $sku ] ) ) {
				$data = self::collect( $data, $record, $this->strict );
			} else {
				$data = array_merge( $this->strict ? array_intersect_key( $data, array( '_sources' => 1 ) ) : $data, array_intersect_key( $record, array_flip( $this->fields ) ) );

				// Each source names the records of its own linked sources: another source's stay.
				if ( isset( $record['_link'] ) ) {
					$data['_link'] = array_merge( $links, $record['_link'] );
				}

				// Each source's candidates are its own: this read's replace what it kept before.
				if ( ! $this->strict ) {
					unset( $recs[ $this->source ] );
					$recs += (array) ( $record['_rec'] ?? array() );
					$data['_rec'] = $recs;
				}
			}

			$data        = $this->choose( $data );
			$data        = $this->strict ? $data : self::fallback( $data );
			$data['sku'] = $sku;

			// Unchanged only with the same bookkeeping too: the records it names of linked sources, conflicts, a tree's parent and name, candidates (of rules and chains).
			$book             = array( '_link' => 1, '_conflict' => 1, '_tree' => 1, '_rec' => 1 ) + array_flip( array_filter( array_keys( $data + $was ), static fn( $k ) => str_contains( (string) $k, Profile::CHAIN ) ) );
			$known            = in_array( $this->source, (array) ( $was['_sources'] ?? array() ), true ) && array_intersect_key( $data, $book ) == array_intersect_key( $was, $book ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- the same lists, whatever the key order.
			$data['_sources'] = array_values( array_unique( array_merge( (array) ( $data['_sources'] ?? array() ), array( $this->source ) ) ) );

			sort( $data['_sources'] );
			ksort( $data );

			[ $content, $offer ] = self::hashes( $data );

			$first                 = ! isset( $this->touched[ $sku ] );
			$this->touched[ $sku ] = true;

			// What the row was before this read: new rows go away again (the undo set keeps the first, also across tasks).
			$undo[ $sku ] = $old ? array_intersect_key( $old, array_flip( self::UNDO ) ) : array( 'new' => true );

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

		if ( $this->guard ) {
			// With rules every sku read goes in (also an unchanged one): it is how a later task knows this read had it.
			$keep = $this->ruled ? $undo : array_intersect_key( $undo, array_flip( array_merge( array_column( $write, 0 ), array_column( array_filter( $existing, static fn( $r ) => in_array( (int) $r['id'], $touch, true ) ), 'sku' ) ) ) );
			$now  = current_time( 'mysql', true );

			// Before the rows change, and kept only if not kept yet: the undo set holds the rows as they were before this read.
			self::insert( 'INSERT IGNORE', array_map( fn( $sku, $was ) => $wpdb->prepare( '(%s, %s, %s, %d, %s)', self::undo( $this->supplier ), $sku, self::encode( $was ), $this->run, $now ), array_keys( $keep ), $keep ), '(supplier, sku, data, run, updated)', '' );
		}

		$this->upsert( $write );

		if ( $touch ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ids are integers.
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET run = %d WHERE id IN (" . implode( ',', $touch ) . ')', $this->run ) );
		}
	}

	/**
	 * A row's candidates of the source's mappings with rules cut to what can still be selected, and
	 * (a product's row) each field's value chosen from them: a list or the one value they give; none
	 * given is what a record without the key gives (Normalizer::ruled() blank); values that disagree
	 * leave the field out of the row, so the product keeps its own (never one chosen at random).
	 */
	private function choose( array $data ): array {
		foreach ( $this->ruled as $field => $r ) {
			$kept = Record_Rules::keep( $r['rules'], (array) ( $data['_rec'][ $this->source ][ $field ] ?? array() ) );

			$data['_rec'][ $this->source ][ $field ] = $kept;

			if ( $this->strict ) {
				continue;
			}

			[ $value, $conflict ] = Record_Rules::result( $r['rules'], $kept, $r['gather'] );

			// The value comes only from the candidates: what an earlier read gave goes first.
			unset( $data[ $field ] );

			if ( ! $conflict ) {
				$data = null === $value ? array_merge( $data, $r['blank'] ) : array_merge( $data, array( $field => $value ) );
			}
		}

		if ( array() === ( $data['_rec'] ?? null ) ) {
			unset( $data['_rec'] );
		}

		return $data;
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

		self::insert( 'INSERT', array_map( fn( $row ) => $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %d, %s)', $this->supplier, $row[0], $row[1], $row[2], $row[3], $row[4], $this->run, $now ), $rows ), '(supplier, sku, ean, content_hash, offer_hash, data, run, updated)', " ON DUPLICATE KEY UPDATE ean = VALUES(ean), content_hash = VALUES(content_hash), offer_hash = VALUES(offer_hash), data = VALUES(data), {$run} updated = VALUES(updated)" );
	}

	/**
	 * Prepared rows written in INSERTs of at most MAX_SQL bytes.
	 *
	 * @param string[] $values Prepared "( … )" rows.
	 */
	private static function insert( string $verb, array $values, string $columns, string $tail ): void {
		global $wpdb;

		// Only the job holding the supplier's lock writes (Lock): one that lost it stops here.
		Lock::check();

		$table = Schema::feed();
		$sql   = array();
		$len   = 0;

		foreach ( array_values( $values ) as $i => $value ) {
			$sql[] = $value;
			$len  += strlen( $value );

			if ( $len < self::MAX_SQL && count( $values ) - 1 !== $i ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- values prepared by the caller.
			if ( false === $wpdb->query( "{$verb} INTO {$table} {$columns} VALUES " . implode( ',', $sql ) . $tail ) ) {
				throw new \RuntimeException( esc_html( $wpdb->last_error ) );
			}

			$sql = array();
			$len = 0;
		}
	}

	/**
	 * The undo set of a read of $supplier (a profile id, or a linked source's index()): rows of its
	 * own in cbc_feed (no profile id or index starts with ~); every undo set of a supplier starts
	 * with undo( $supplier ).
	 */
	public static function undo( string $supplier ): string {
		return '~' . ( str_starts_with( $supplier, '#' ) ? substr( $supplier, 1 ) : substr( md5( $supplier ), 0, 16 ) );
	}

	/**
	 * Undoes a read that failed or died: the rows it changed (or a later run removed) get back what
	 * they had, the rows it added go. Batch by batch, each restored before its undo rows go, so it
	 * may stop anywhere and run again: what is restored stays restored, what is not is still kept.
	 */
	public static function rollback( string $supplier ): void {
		global $wpdb;

		$table = Schema::feed();
		$undo  = self::undo( $supplier );
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
		while ( $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data FROM {$table} WHERE supplier = %s ORDER BY id LIMIT %d", $undo, self::BATCH ), ARRAY_A ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			Lock::check();
			$back = array();
			$gone = array();

			foreach ( $rows as $row ) {
				$was = (array) json_decode( (string) $row['data'], true );

				if ( ! empty( $was['new'] ) ) {
					$gone[] = (string) $row['sku'];
				} else {
					$back[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s, %d, %s)', $supplier, (string) $row['sku'], (string) ( $was['ean'] ?? '' ), (string) ( $was['data'] ?? '' ), (string) ( $was['content_hash'] ?? '' ), (string) ( $was['offer_hash'] ?? '' ), (string) ( $was['content_applied'] ?? '' ), (string) ( $was['offer_applied'] ?? '' ), (int) ( $was['run'] ?? 0 ), $now );
				}
			}

			if ( $back ) {
				self::insert( 'INSERT', $back, '(supplier, sku, ean, data, content_hash, offer_hash, content_applied, offer_applied, run, updated)', ' ON DUPLICATE KEY UPDATE ean = VALUES(ean), data = VALUES(data), content_hash = VALUES(content_hash), offer_hash = VALUES(offer_hash), content_applied = VALUES(content_applied), offer_applied = VALUES(offer_applied), run = VALUES(run)' );
			}

			if ( $gone ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- table name and placeholders are ours.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s AND sku IN (" . implode( ',', array_fill( 0, count( $gone ), '%s' ) ) . ')', $supplier, ...$gone ) );
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ids are integers.
			$wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ')' );
		}
	}

	/** A read is recorded as done (Fetcher): its undo set goes, in parts. */
	public static function commit( string $supplier ): void {
		global $wpdb;

		Lock::check();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
		while ( 5000 <= (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::feed() . ' WHERE supplier = %s LIMIT 5000', self::undo( $supplier ) ) ) ) {
			continue;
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

		Lock::check();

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
	 * Deletes up to $limit staged rows of a supplier that was removed, its linked sources' too.
	 *
	 * @return int Rows deleted.
	 */
	public static function forget( string $supplier, int $limit ): int {
		global $wpdb;

		$table = Schema::feed();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$done = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s LIMIT %d", $supplier, $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$done += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier LIKE %s LIMIT %d", $wpdb->esc_like( self::index( $supplier, '' ) ) . '%', max( 0, $limit - $done ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		return $done + (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier LIKE %s LIMIT %d", $wpdb->esc_like( self::undo( $supplier ) ) . '%', max( 0, $limit - $done ) ) );
	}

	/**
	 * Where a linked source's records are staged: a supplier id of its own (no profile id has #), by
	 * hashes of the supplier and the source so it fits the column; index( $supplier, '' ) is the
	 * start every linked source of the supplier shares.
	 */
	public static function index( string $supplier, string $source ): string {
		return '#' . substr( md5( $supplier ), 0, 16 ) . ( '' === $source ? '' : substr( md5( $source ), 0, 16 ) );
	}

	/**
	 * Deletes up to $limit rows of an index ($supplier as index() gives it): those of another run than
	 * $run (records the source no longer has, after it was read in full), or with $run 0 all of them.
	 *
	 * @return int Rows deleted.
	 */
	public static function prune( string $supplier, int $run, int $limit ): int {
		global $wpdb;

		$table = Schema::feed();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s AND run <> %d LIMIT %d", $supplier, $run, $limit ) );
	}

	/**
	 * Index rows of a linked source by their identifiers (compared as the column compares them:
	 * case and trailing spaces aside), in chunks: one query per chunk, never one per product.
	 *
	 * @param string   $supplier The index (index()).
	 * @param string[] $keys     Identifiers.
	 * @return array<string, array> Row data by the identifier in lower case.
	 */
	public static function lookup( string $supplier, array $keys ): array {
		global $wpdb;

		$table = Schema::feed();
		$out   = array();

		foreach ( array_chunk( array_values( array_unique( $keys ) ), 1000 ) as $chunk ) {
			$holders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- table name and placeholders are ours.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT sku, data FROM {$table} WHERE supplier = %s AND sku IN ({$holders})", $supplier, ...$chunk ), ARRAY_A ) as $row ) {
				$out[ mb_strtolower( rtrim( (string) $row['sku'] ) ) ] = (array) json_decode( (string) $row['data'], true );
			}
		}

		return $out;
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
		// Bookkeeping keys (_sources) are not data, nor a chain's candidates: the field they give is.
		$data    = array_filter( $data, static fn( $key ) => '_' !== $key[0] && ! str_contains( $key, Profile::CHAIN ), ARRAY_FILTER_USE_KEY );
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
	 * Merges a later row of the same sku: lists are added to, other fields take the later value. With
	 * $strict (a linked source's index) a field of one value that the rows give differently is marked
	 * in _conflict, so no value of it is ever chosen (Resolver). The values linked sources are found
	 * by gather per source.
	 */
	private static function collect( array $into, array $record, bool $strict = false ): array {
		$gather = Profile::fields( 'gather' );

		foreach ( $record as $field => $value ) {
			// Candidates of mappings with rules add up; choose() keeps what can still be selected.
			if ( '_rec' === $field ) {
				foreach ( (array) $value as $source => $by ) {
					foreach ( (array) $by as $name => $cands ) {
						$into['_rec'][ $source ][ $name ] = array_merge( (array) ( $into['_rec'][ $source ][ $name ] ?? array() ), (array) $cands );
					}
				}
				continue;
			}

			if ( '_link' === $field ) {
				foreach ( (array) $value as $id => $keys ) {
					$into['_link'][ $id ] = Normalizer::keys( array_merge( (array) ( $into['_link'][ $id ] ?? array() ), (array) $keys ) );
				}
				continue;
			}

			// The shop's lists (attributes, taxonomies) gather too; its other targets are single values.
			$base = Profile::base( (string) $field );

			if ( ( in_array( $base, $gather, true ) || Targets::is( $base ) ) && is_array( $value ) ) {
				$merged         = array_merge( (array) ( $into[ $field ] ?? array() ), $value );
				$into[ $field ] = array_is_list( $merged ) ? array_values( array_unique( $merged ) ) : $merged;
			} elseif ( null !== $value && '' !== $value && array() !== $value ) {
				$was = $into[ $field ] ?? null;

				if ( $strict && 'sku' !== $field && null !== $was && '' !== $was && array() !== $was && self::encode( array( $was ) ) !== self::encode( array( $value ) ) ) {
					$into['_conflict'] = array_values( array_unique( array_merge( (array) ( $into['_conflict'] ?? array() ), array( $field ) ) ) );
				}

				$into[ $field ] = $value;
			}
		}

		return $into;
	}
}
