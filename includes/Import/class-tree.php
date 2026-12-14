<?php
/**
 * Hierarchies: a source whose records name their parent (Profile tree: id, parent and name keys),
 * as category trees of suppliers are. The records come in any order; build() joins them into full
 * paths of names, top first, and finds what makes a record's path unknown: two different records of
 * one id (conflict), a parent that is not there (missing), a chain that comes back to itself (cycle),
 * a path of more than MAX_LEVELS levels (deep), an empty name with no name to stand in (unnamed); a record
 * under one of those has no path either (parent). Two records with one full path (same) are never
 * found by it. Names alike under different parents are fine: the full path tells them apart.
 *
 * A tree linked to another tree by the records' id (a translation: one tree per language) takes an
 * empty name from that tree's record of the same id: a missing translation keeps the original name,
 * none is made up.
 *
 * stage() does it for a staged tree (Staging::index()): each record gets its path (_path), why it has
 * none (_tree_error) and, for a tree of display names (tree.label), category_label; a tree whose
 * identifier is its full path (Profile::PATH) is staged again by path (path index), so a composite
 * key of another source finds it (Resolver). Nothing of the supplier's products changes here.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Lock;

defined( 'ABSPATH' ) || exit;

class Tree {

	/** At most this many records in one tree (a category tree has hundreds or thousands). */
	public const MAX_NODES = 200000;

	/** At most this many levels from a root to a record. */
	public const MAX_LEVELS = 50;

	/**
	 * Full paths of a tree's records.
	 *
	 * @param array<string, array{0: string, 1: string}|null> $nodes    By id: parent id and name; null for an id whose records differ.
	 * @param array                                         $tree     Profile tree: root (empty, self), drop.
	 * @param array<string, string>                         $fallback Names by id in lower case (a linked tree's), for empty names.
	 * @return array{paths: array<string, string[]>, errors: array<string, string>, stats: array, same: array<string, true>}
	 */
	public static function build( array $nodes, array $tree, array $fallback = array() ): array {
		$by    = array();
		$paths = array();
		$errs  = array();

		foreach ( $nodes as $id => $node ) {
			$by[ mb_strtolower( (string) $id ) ] = (string) $id;
		}

		$root = static function ( string $id, array $node ) use ( $tree ): bool {
			return 'self' === ( $tree['root'] ?? 'empty' ) ? mb_strtolower( $node[0] ) === mb_strtolower( $id ) : '' === $node[0];
		};

		foreach ( array_keys( $nodes ) as $start ) {
			$start = (string) $start;

			if ( isset( $paths[ $start ] ) || isset( $errs[ $start ] ) ) {
				continue;
			}

			// Up to a root, a record already known, or a fault; then down again, giving each its path or the fault.
			$chain = array();
			$seen  = array();
			$at    = $start;
			$fault = '';

			while ( true ) {
				if ( isset( $paths[ $at ] ) || isset( $errs[ $at ] ) ) {
					break;
				}

				if ( isset( $seen[ $at ] ) ) {
					$fault = 'cycle';
					break;
				}

				$seen[ $at ] = true;
				$chain[]     = $at;
				$node        = $nodes[ $at ];

				if ( null === $node ) {
					$fault = 'conflict';
					break;
				}

				if ( $root( $at, $node ) ) {
					break;
				}

				$parent = $by[ mb_strtolower( $node[0] ) ] ?? null;

				if ( null === $parent ) {
					$fault = 'missing';
					break;
				}

				$at = $parent;
			}

			// The record the walk stopped at decides for those under it.
			$above = null;

			if ( '' === $fault && isset( $paths[ $at ] ) && ! in_array( $at, $chain, true ) ) {
				$above = $paths[ $at ];
			} elseif ( '' === $fault && isset( $errs[ $at ] ) && ! in_array( $at, $chain, true ) ) {
				$fault = 'parent';
			}

			// In a cycle: the records from where it closes; those that only hang under it are under a fault.
			$loop = 'cycle' === $fault ? (int) array_search( $at, $chain, true ) : count( $chain ) - 1;

			for ( $i = count( $chain ) - 1; $i >= 0; $i-- ) {
				$id = $chain[ $i ];

				if ( '' !== $fault ) {
					// The record with the fault has its own reason; those under it have none of their own.
					$errs[ $id ] = $i >= $loop ? $fault : 'parent';
					continue;
				}

				$node = $nodes[ $id ];
				$name = '' !== $node[1] ? $node[1] : (string) ( $fallback[ mb_strtolower( $id ) ] ?? '' );

				if ( '' === $name ) {
					$errs[ $id ] = 'unnamed';
					$fault       = 'parent';
					continue;
				}

				$is_root = null === $above && count( $chain ) - 1 === $i;
				$own     = $is_root ? ( empty( $tree['drop'] ) ? array( $name ) : array() ) : array_merge( (array) $above, array( $name ) );

				if ( count( $own ) > self::MAX_LEVELS ) {
					$errs[ $id ] = 'deep';
					$fault       = 'parent';
					continue;
				}

				$paths[ $id ] = $own;
				$above        = $own;
			}
		}

		// A full path two records have finds neither (and a dropped root has none).
		$keys = array();

		foreach ( $paths as $id => $path ) {
			$key = Profile::path_key( $path );

			if ( '' !== $key ) {
				$keys[ $key ][] = $id;
			}
		}

		$same = array_filter( $keys, static fn( $ids ) => count( $ids ) > 1 );
		$twin = array_fill_keys( array_merge( array(), ...array_values( $same ) ), true );

		// Names alike under different parents (told apart by the path, so not a fault).
		$parents = array();

		foreach ( $nodes as $id => $node ) {
			if ( null !== $node && '' !== $node[1] ) {
				$parents[ mb_strtolower( $node[1] ) ][ mb_strtolower( $node[0] ) ] = true;
			}
		}

		$levels = $paths ? max( array_map( 'count', $paths ) ) : 0;

		return array(
			'paths'  => $paths,
			'errors' => $errs,
			'stats'  => array(
				'nodes'     => count( $nodes ),
				'paths'     => count( array_filter( $paths ) ),
				'roots'     => count( array_filter( $nodes, static fn( $n, $id ) => null !== $n && $root( (string) $id, $n ), ARRAY_FILTER_USE_BOTH ) ),
				'levels'    => $levels,
				'faults'    => array_count_values( $errs ),
				'same_name' => count( array_filter( $parents, static fn( $p ) => count( $p ) > 1 ) ),
				'same_path' => count( $same ),
				'fallback'  => count( array_filter( $nodes, static fn( $n, $id ) => null !== $n && '' === $n[1] && '' !== (string) ( $fallback[ mb_strtolower( (string) $id ) ] ?? '' ), ARRAY_FILTER_USE_BOTH ) ),
			),
			'same'   => $twin,
		);
	}

	/**
	 * A tree whose records name their id in another tree's id key (link by the record id): that
	 * tree's names, for this tree's empty ones.
	 *
	 * @return array|null That tree (source); null when the source is no such tree.
	 */
	public static function fallback_source( array $sources, array $source ): ?array {
		$link   = (array) ( $source['link'] ?? array() );
		$parent = $link ? ( array_column( $sources, null, 'id' )[ $link['source'] ] ?? null ) : null;

		if ( ! $parent || empty( $parent['tree'] ) || empty( $source['tree'] ) || ( $source['fields']['sku'] ?? '' ) !== $source['tree']['id'] || $link['to'] !== $parent['tree']['id'] ) {
			return null;
		}

		return $parent;
	}

	/**
	 * Builds a staged tree's paths into its records (and its path index), when the tree or what it
	 * depends on changed since the last build (state trees).
	 *
	 * @param array $state The supplier's state (trees: what each was built from, and its counts).
	 */
	public static function stage( Profile $profile, array $source, array &$state ): void {
		$fallback = self::fallback_source( $profile->sources, $source );
		$sign     = md5( (string) wp_json_encode( array( $source['tree'], $source['fields']['sku'], $state['sources'][ $source['id'] ]['index_run'] ?? 0, $fallback ? array( $fallback['id'], $fallback['tree'], $state['sources'][ $fallback['id'] ]['index_run'] ?? 0 ) : null ) ) );

		if ( ( $state['trees'][ $source['id'] ]['sign'] ?? '' ) === $sign ) {
			return;
		}

		$index = Staging::index( $profile->id, $source['id'] );
		$rows  = self::rows( $index );
		$nodes = array();

		foreach ( $rows as $sku => $data ) {
			$nodes[ $sku ] = in_array( '_tree', (array) ( $data['_conflict'] ?? array() ), true ) || ! isset( $data['_tree'] ) ? null : array( (string) $data['_tree'][0], (string) $data['_tree'][1] );
		}

		$stats = array( 'nodes' => count( $nodes ) );

		if ( count( $nodes ) > self::MAX_NODES ) {
			$stats['too_many'] = true;
			$built             = array(
				'paths'  => array(),
				'errors' => array_fill_keys( array_map( 'strval', array_keys( $nodes ) ), 'too_many' ),
				'same'   => array(),
			);
		} else {
			$names = array();

			foreach ( $fallback ? self::rows( Staging::index( $profile->id, $fallback['id'] ) ) : array() as $sku => $data ) {
				$names[ mb_strtolower( (string) $sku ) ] = (string) ( $data['_tree'][1] ?? '' );
			}

			$built = self::build( $nodes, $source['tree'], $names );
			$stats = $built['stats'];
		}

		self::write( $index, $rows, $built, ! empty( $source['tree']['label'] ) );

		if ( Profile::PATH === $source['fields']['sku'] ) {
			self::by_path( $profile, $source, $rows, $built, $state );
		}

		$state['trees'][ $source['id'] ] = array(
			'sign'  => $sign,
			'stats' => $stats,
			'at'    => time(),
		) + (array) ( $state['trees'][ $source['id'] ] ?? array() );
	}

	/** @return array<string, array> A staged index's rows: data by identifier. */
	private static function rows( string $index ): array {
		global $wpdb;

		$table  = Schema::feed();
		$out    = array();
		$cursor = 0;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is ours.
			$chunk = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data FROM {$table} WHERE supplier = %s AND id > %d ORDER BY id LIMIT 2000", $index, $cursor ), ARRAY_A );

			foreach ( $chunk as $row ) {
				$cursor                       = (int) $row['id'];
				$out[ (string) $row['sku'] ] = (array) json_decode( (string) $row['data'], true ) + array( '_row' => (int) $row['id'] );
			}
		} while ( count( $chunk ) === 2000 );

		return $out;
	}

	/** Each record's path, the reason it has none and (display names) category_label, written where they change. */
	private static function write( string $index, array $rows, array $built, bool $label ): void {
		global $wpdb;

		$table = Schema::feed();
		$set   = array();
		$ids   = array();

		foreach ( $rows as $sku => $data ) {
			$row = (int) $data['_row'];
			$was = $data;
			$sku = (string) $sku;

			unset( $data['_path'], $data['_tree_error'], $data['category_label'], $data['_row'], $was['_row'] );

			if ( isset( $built['paths'][ $sku ] ) ) {
				$data['_path'] = $built['paths'][ $sku ];

				// A display path two records have would make two categories one shop category: the original names stay.
				if ( $label && $built['paths'][ $sku ] && ! isset( $built['same'][ $sku ] ) ) {
					$data['category_label'] = $built['paths'][ $sku ];
				}
			}

			if ( isset( $built['errors'][ $sku ] ) ) {
				$data['_tree_error'] = $built['errors'][ $sku ];
			} elseif ( isset( $built['same'][ $sku ] ) ) {
				$data['_tree_error'] = 'same';
			}

			ksort( $data );
			ksort( $was );

			if ( Staging::encode( $data ) !== Staging::encode( $was ) ) {
				$ids[] = $row;
				$set[] = $wpdb->prepare( 'WHEN %d THEN %s', $row, Staging::encode( $data ) );
			}

			if ( count( $ids ) >= 500 ) {
				self::update( $table, $set, $ids );
				$set = array();
				$ids = array();
			}
		}

		if ( $ids ) {
			self::update( $table, $set, $ids );
		}
	}

	private static function update( string $table, array $set, array $ids ): void {
		global $wpdb;

		Lock::check();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- parts prepared by the caller.
		$wpdb->query( "UPDATE {$table} SET data = CASE id " . implode( ' ', $set ) . ' END WHERE id IN (' . implode( ',', $ids ) . ')' );
	}

	/** The tree staged again by full path (a path two records have is left out), the old rows gone. */
	private static function by_path( Profile $profile, array $source, array $rows, array $built, array &$state ): void {
		$index   = Staging::index( $profile->id, $source['id'] . Profile::PATH );
		$run     = (int) ( $state['trees'][ $source['id'] ]['run'] ?? 0 ) + 1;
		$fields  = array();
		$records = array();

		foreach ( $rows as $sku => $data ) {
			$sku  = (string) $sku;
			$path = $built['paths'][ $sku ] ?? array();
			$key  = Profile::path_key( $path );

			if ( '' === $key || isset( $built['same'][ $sku ] ) ) {
				continue;
			}

			unset( $data['_row'], $data['_conflict'], $data['_sources'] );
			$data = array_merge( $data, array( 'sku' => $key, '_id' => $sku, '_path' => $path ) );

			if ( ! empty( $source['tree']['label'] ) ) {
				$data['category_label'] = $path;
			}

			$fields    = array_merge( $fields, array_keys( $data ) );
			$records[] = $data;
		}

		$staging = new Staging( $index, $source['id'], $run, true, array_values( array_unique( $fields ) ), '', array(), true );

		foreach ( $records as $record ) {
			$staging->add( $record );
		}

		$staging->finish();

		while ( Staging::prune( $index, $run, 5000 ) ) {
			continue;
		}

		$state['trees'][ $source['id'] ]['run'] = $run;
	}
}
