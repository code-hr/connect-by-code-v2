<?php
/**
 * Adds the values of a supplier's linked sources (Profile::links()) to its staged products. A
 * linked source is staged as an index of its own (Staging::index()); each product row names the
 * records of the sources linked to the one it came from (_link), and a record of a linked source
 * names those of the sources linked to it, so a chain of any depth (Profile::MAX_DEPTH) is followed
 * level by level: per batch of products one query per linked source, never one per product.
 *
 * Relations: one product to one record, many products to one record (a text several products
 * share) and one product to many records (rows of one identifier, or several values of the key).
 * Lists gather; a field of one value that the reached records give differently, or that conflicts
 * within one identifier (_conflict), is left out and counted: no value is chosen at random.
 *
 * What each linked source gave a row is kept in _resolved, so a new pass replaces it, a source that
 * no longer gives a value takes its value away and a removed link takes all of it; a source whose
 * read failed gives what its last valid read had (Staging undo set), by the keys named now. A
 * product's own sources always win over a linked one. Only rows whose
 * data changes are written (their hashes too, so step 3 writes what changed). The pass runs after
 * staging, whenever a source of a chain was staged (Fetcher) or the links changed, in batches with
 * a cursor in the supplier's state. Linked sources never create, link or withdraw a product.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Resolver {

	private const BATCH = 500;

	/**
	 * Goes on with the supplier's pass as far as the budget allows.
	 *
	 * @return bool Done (or nothing to do); false: it goes on in the next task.
	 */
	public static function run( Profile $profile, ?Budget $budget = null ): bool {
		global $wpdb;

		$budget = $budget ?? Budget::unlimited();
		$state  = Profiles::state( $profile->id );
		$sign   = self::signature( $profile );

		if ( ! isset( $state['resolve'] ) && ( $state['links']['sign'] ?? '' ) === $sign ) {
			return true;
		}

		$pass = (array) ( $state['resolve'] ?? array() ) + array(
			'cursor' => 0,
			'counts' => array(),
		);

		if ( 0 === (int) $pass['cursor'] ) {
			self::orphans( $profile );

			// Trees first: their paths (and path index) are what the products' composite keys find.
			foreach ( $profile->sources as $source ) {
				if ( $source['tree'] && empty( $state['sources'][ $source['id'] ]['blocked'] ) ) {
					Tree::stage( $profile, $source, $state );
				}
			}
		}

		$linked = array_values( array_filter( $profile->sources, static fn( $s ) => (bool) $s['link'] ) );
		$table  = Schema::feed();

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM {$table} WHERE supplier = %s AND id > %d ORDER BY id LIMIT %d", $profile->id, $pass['cursor'], self::BATCH ), ARRAY_A );

			if ( ! $rows ) {
				$state['links'] = array(
					'sign'   => $sign,
					'counts' => $pass['counts'],
					'at'     => time(),
				);
				unset( $state['resolve'] );
				Profiles::save_state( $profile->id, $state );
				self::report( $profile, $linked, $pass['counts'] );

				return true;
			}

			self::batch( $profile, $linked, $rows, $pass['counts'] );

			$pass['cursor'] = (int) end( $rows )['id'];
		} while ( ! $budget->over() );

		$state['resolve'] = $pass;
		Profiles::save_state( $profile->id, $state );

		return false;
	}

	/** Marks the supplier's products for a new pass (a source of a chain was staged). */
	public static function again( array &$state ): void {
		$state['resolve'] = array(
			'cursor' => 0,
			'counts' => array(),
		);
	}

	/** What the pass depends on besides the staged rows: the links, what each source maps and its tree. */
	private static function signature( Profile $profile ): string {
		// A tree only when there is one: the signature of a profile without trees is the one it had.
		return md5( (string) wp_json_encode( array_map( static fn( $s ) => array_merge( array( $s['id'], $s['link'], $s['capture'], $s['link'] ? array_keys( Profile::own( $s ) ) : array() ), $s['tree'] ? array( $s['tree'] ) : array() ), $profile->sources ) ) );
	}

	/**
	 * One batch of products: the records each linked source has for them, level by level, then the
	 * rows whose values change, written at once.
	 *
	 * @param array[] $linked The linked sources, parents first.
	 * @param array[] $rows   id, data.
	 */
	private static function batch( Profile $profile, array $linked, array $rows, array &$counts ): void {
		global $wpdb;

		$data    = array_map( static fn( $r ) => (array) json_decode( (string) $r['data'], true ), $rows );
		$reached = array();

		foreach ( $linked as $source ) {
			$id     = $source['id'];
			$parent = $source['link']['source'];
			$keys   = array();

			foreach ( $data as $i => $row ) {
				$named = isset( $reached[ $i ][ $parent ] ) ? array_merge( array(), ...array_map( static fn( $r ) => (array) ( $r['_link'][ $id ] ?? array() ), $reached[ $i ][ $parent ] ) ) : (array) ( $row['_link'][ $id ] ?? array() );
				$keys[ $i ] = Normalizer::keys( $named );
			}

			$found = Staging::lookup( self::index( $profile, $source ), array_merge( array(), ...array_values( $keys ) ) );

			foreach ( $keys as $i => $named ) {
				$records = array_values( array_filter( array_map( static fn( $k ) => $found[ mb_strtolower( rtrim( $k ) ) ] ?? null, $named ) ) );

				if ( $records ) {
					$reached[ $i ][ $id ] = $records;
				}

				$counts[ $id ]['named'] = (int) ( $counts[ $id ]['named'] ?? 0 ) + ( $named ? 1 : 0 );
				$counts[ $id ]['found'] = (int) ( $counts[ $id ]['found'] ?? 0 ) + ( $records ? 1 : 0 );
			}
		}

		// A failed source's index is its last valid read (Staging undo set): the values follow the keys
		// the products name now, so a changed key never keeps the value of the record it named before.
		$set    = array();
		$hash   = array();
		$offers = array();
		$ids    = array();
		$owned = array_column( $linked, null, 'id' );

		foreach ( $data as $i => $row ) {
			$was   = $row;
			$given = (array) ( $row['_resolved'] ?? array() );

			foreach ( $given as $id => $values ) {
				$row = self::take( $row, (array) $values );
				unset( $given[ $id ] );
			}

			foreach ( $owned as $id => $source ) {
				[ $values, $conflict ] = self::values( $source, (array) ( $reached[ $i ][ $id ] ?? array() ) );

				$counts[ $id ]['conflicts'] = (int) ( $counts[ $id ]['conflicts'] ?? 0 ) + ( $conflict ? 1 : 0 );
				[ $row, $applied ]          = self::give( $row, $values );

				if ( $applied ) {
					$given[ $id ] = $applied;
				}
			}

			unset( $row['_resolved'] );

			$row = Staging::fallback( $row );

			if ( $given ) {
				ksort( $given );
				$row['_resolved'] = $given;
			}

			ksort( $row );

			if ( Staging::encode( $row ) !== Staging::encode( $was ) ) {
				[ $content, $offer ] = Staging::hashes( $row );
				$id                  = (int) $rows[ $i ]['id'];
				$ids[]               = $id;
				$set[]               = $wpdb->prepare( 'WHEN %d THEN %s', $id, Staging::encode( $row ) );
				$hash[]              = $wpdb->prepare( 'WHEN %d THEN %s', $id, $content );
				$offers[]            = $wpdb->prepare( 'WHEN %d THEN %s', $id, $offer );
			}
		}

		if ( $ids ) {
			$table = Schema::feed();

			Lock::check();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- parts prepared above.
			$wpdb->query( "UPDATE {$table} SET data = CASE id " . implode( ' ', $set ) . ' END, content_hash = CASE id ' . implode( ' ', $hash ) . ' END, offer_hash = CASE id ' . implode( ' ', $offers ) . ' END WHERE id IN (' . implode( ',', $ids ) . ')' );
		}
	}

	/** Where a linked source's records are found: by its identifier, or a tree by its full path (Tree). */
	public static function index( Profile $profile, array $source ): string {
		return Staging::index( $profile->id, $source['id'] . ( Profile::PATH === $source['fields']['sku'] ? Profile::PATH : '' ) );
	}

	/** The fields a linked source gives: what it maps besides its identifier, and a tree's display names. */
	public static function fields( array $source ): array {
		$own = Profile::own( $source );
		// The properties: the fields they go to (Normalizer::outputs()).
		$out = isset( $own['attributes'] ) ? Normalizer::outputs( $own['attributes'] ) : array();

		return array_values( array_unique( array_merge( array_diff( array_map( 'strval', array_keys( $own ) ), array( 'sku', 'attributes' ) ), $out, ! empty( $source['tree']['label'] ) ? array( 'category_label' ) : array() ) ) );
	}

	/** Whether a field gathers values (a list), or has one value, even if that value is a list of levels. */
	public static function gathers( string $field ): bool {
		return in_array( $field, Profile::fields( 'gather' ), true ) || 'specs' === $field || str_contains( $field, ':' );
	}

	/**
	 * The values a linked source gives one product from the records reached: lists gather, a field
	 * of one value only when every record that has it agrees (and none marks it as conflicting).
	 * The example of the mapping (Probe) takes the same values.
	 *
	 * @param array[] $records Index rows of the source.
	 * @return array{0: array, 1: bool, 2: string[]} Values by field; whether a field was left out as conflicting; those fields.
	 */
	public static function values( array $source, array $records ): array {
		$out      = array();
		$conflict = false;
		$clashed  = array();

		foreach ( self::fields( $source ) as $field ) {
			$spec  = Profile::own( $source )[ $field ] ?? null;
			$rules = (array) ( is_array( $spec ) ? ( $spec['records'] ?? array() ) : array() );
			$base  = Profile::base( (string) $field );

			// A mapping with rules (Record_Rules): chosen from the candidates of every record the product reaches, as one set.
			if ( $rules ) {
				$cands             = array_merge( array(), ...array_map( static fn( $r ) => (array) ( $r['_rec'][ $source['id'] ][ $field ] ?? array() ), $records ) );
				[ $value, $clash ] = Record_Rules::result( $rules, Record_Rules::keep( $rules, $cands ), Record_Rules::multi( Profile::targets( Targets::is( $base ) )[ $base ] ?? array() ) );

				if ( $clash ) {
					$conflict  = true;
					$clashed[] = (string) $field;
				} elseif ( null !== $value ) {
					$out[ $field ] = $value;
				}
				continue;
			}

			$list   = self::gathers( $base );
			$seen   = array();
			$merged = array();
			$clash  = false;

			foreach ( $records as $record ) {
				$clash = $clash || in_array( $field, (array) ( $record['_conflict'] ?? array() ), true );
				$value = $record[ $field ] ?? null;

				if ( null === $value || '' === $value || array() === $value ) {
					continue;
				}

				if ( $list && is_array( $value ) ) {
					$merged = array_is_list( $value ) ? array_values( array_unique( array_merge( $merged, $value ), SORT_REGULAR ) ) : $merged + $value;
				} else {
					$seen[ Staging::encode( array( $value ) ) ] = $value;
				}
			}

			if ( $merged ) {
				$out[ $field ] = $merged;
			} elseif ( $clash || count( $seen ) > 1 ) {
				$conflict  = true;
				$clashed[] = (string) $field;
			} elseif ( $seen ) {
				$out[ $field ] = reset( $seen );
			}
		}

		// Stock comes with what is read of it (Stock): kept together.
		foreach ( array( 'in_stock', 'stock_status', 'stock_raw' ) as $part ) {
			if ( isset( $out['stock'] ) && 1 === count( $records ) && array_key_exists( $part, $records[0] ) ) {
				$out[ $part ] = $records[0][ $part ];
			}
		}

		return array( $out, $conflict, $clashed );
	}

	/**
	 * A row with a linked source's values added: a list adds to the product's own, another value only
	 * where the product's own sources gave none.
	 *
	 * @return array{0: array, 1: array} The row; what was added (to be taken away again).
	 */
	private static function give( array $row, array $values ): array {
		$applied = array();

		foreach ( $values as $field => $value ) {
			$own = $row[ $field ] ?? null;

			if ( self::gathers( Profile::base( (string) $field ) ) && is_array( $value ) && is_array( $own ) && $own ) {
				$add = array_is_list( $value ) ? array_values( array_filter( $value, static fn( $v ) => ! in_array( $v, $own, true ) ) ) : array_diff_key( $value, $own );

				if ( $add ) {
					$row[ $field ]     = array_is_list( $value ) ? array_merge( $own, $add ) : $own + $add;
					$applied[ $field ] = $add;
				}
			} elseif ( null === $own || '' === $own || array() === $own ) {
				$row[ $field ]     = $value;
				$applied[ $field ] = $value;
			}
		}

		return array( $row, $applied );
	}

	/** A row without what a linked source added before (give()). */
	private static function take( array $row, array $given ): array {
		foreach ( $given as $field => $value ) {
			$own = $row[ $field ] ?? null;

			if ( self::gathers( Profile::base( (string) $field ) ) && is_array( $value ) && is_array( $own ) && $value !== $own ) {
				$row[ $field ] = array_is_list( $own ) ? array_values( array_filter( $own, static fn( $v ) => ! in_array( $v, $value, true ) ) ) : array_diff_key( $own, $value );
			} elseif ( $own === $value ) {
				unset( $row[ $field ] );
			}
		}

		return $row;
	}

	/** Index rows of linked sources the supplier no longer has, deleted (in parts, by later passes). */
	private static function orphans( Profile $profile ): void {
		global $wpdb;

		$table = Schema::feed();
		$keep  = array();

		foreach ( array_filter( $profile->sources, static fn( $s ) => (bool) $s['link'] ) as $s ) {
			$keep[] = Staging::index( $profile->id, $s['id'] );
			$keep[] = Staging::index( $profile->id, $s['id'] . Profile::PATH );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT supplier FROM {$table} WHERE supplier LIKE %s", $wpdb->esc_like( Staging::index( $profile->id, '' ) ) . '%' ) ) as $index ) {
			if ( ! in_array( $index, $keep, true ) ) {
				Staging::prune( (string) $index, 0, 5000 );
			}
		}
	}

	/** One log line per linked source: how many products name a record of it, how many found one, conflicts. */
	private static function report( Profile $profile, array $linked, array $counts ): void {
		foreach ( $linked as $source ) {
			$c = (array) ( $counts[ $source['id'] ] ?? array() ) + array( 'named' => 0, 'found' => 0, 'conflicts' => 0 );

			Log::info(
				$profile->id,
				'linked',
				/* translators: 1: source name, 2: products found in it, 3: products that name a record of it, 4: products with conflicting values */
				sprintf( __( 'Povezani izvor %1$s: zapis je pronađen za %2$d od %3$d proizvoda koji ga navode; proturječne vrijednosti (nisu upisane): %4$d.', 'connect-by-code' ), $source['name'] ?: $source['id'], $c['found'], $c['named'], $c['conflicts'] ),
				$c
			);
		}
	}
}
