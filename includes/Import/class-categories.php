<?php
/**
 * Supplier categories and shop categories (product_cat).
 *
 *   tree()     the supplier's real category tree from cbc_feed, with products per node
 *   resolve()  the shop category for a supplier path: mapped (or inherited), else mirror or skip
 *   assign()   writes a batch of category changes straight to term_relationships
 *
 * Only the category the plugin assigned is ever removed from a product, so categories added by
 * hand stay. Shop categories are matched by parent and folded name, so mirror never duplicates.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Categories {

	private const TAXONOMY = 'product_cat';

	/** Shop categories created in this run. */
	public int $created = 0;

	/** @var array<int, int>|null Parent by term id. */
	private ?array $parents = null;

	/** @var array<string, int> Term id by "parent|folded name". */
	private array $index = array();

	private bool $dirty = false;

	public function __construct( private Rules $rules ) {}

	/**
	 * @return array<string, array{path: string[], count: int, available: int}> Nodes by key, parents
	 *         before children; count and available (in stock) include the products of descendants.
	 */
	public static function tree( string $supplier ): array {
		global $wpdb;

		$table  = Schema::feed();
		$nodes  = array();
		$cursor = 0;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM {$table} WHERE supplier = %s AND id > %d ORDER BY id LIMIT 1000", $supplier, $cursor ), ARRAY_A );

			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$data   = (array) json_decode( (string) $row['data'], true );

				self::count( $nodes, (array) ( $data['category_path'] ?? array() ), self::available( $data ) );
			}
		} while ( $rows );

		ksort( $nodes );

		return $nodes;
	}

	/**
	 * Adds one product to its category and every parent.
	 *
	 * @param array    $nodes     Nodes by key (tree()).
	 * @param string[] $path      Supplier path.
	 * @param bool     $available In stock.
	 * @param int      $limit     Most nodes kept; a new one past it is left out.
	 */
	public static function count( array &$nodes, array $path, bool $available, int $limit = PHP_INT_MAX ): void {
		for ( $depth = 1; $depth <= count( $path ); $depth++ ) {
			$key = Rules::key( array_slice( $path, 0, $depth ) );

			if ( ! isset( $nodes[ $key ] ) && count( $nodes ) >= $limit ) {
				return;
			}

			$nodes[ $key ] ??= array(
				'path'      => array_slice( $path, 0, $depth ),
				'count'     => 0,
				'available' => 0,
			);
			++$nodes[ $key ]['count'];
			$nodes[ $key ]['available'] += $available ? 1 : 0;
		}
	}

	/** Whether a staged or normalized row is in stock. */
	public static function available( array $data ): bool {
		return true === ( $data['in_stock'] ?? null ) || ( null === ( $data['in_stock'] ?? null ) && (int) ( $data['stock'] ?? 0 ) > 0 );
	}

	/**
	 * @param string[] $path Supplier path.
	 * @return int Shop category, 0 for none.
	 */
	public function resolve( array $path ): int {
		if ( ! $path ) {
			return 0;
		}

		$term = $this->rules->category( $path )['term'];

		if ( $term && $this->exists( $term ) ) {
			return $term;
		}

		if ( 'mirror' !== $this->rules->data['unmapped'] ) {
			return 0;
		}

		$parent = 0;

		for ( $depth = 1; $depth <= count( $path ); $depth++ ) {
			$key = Rules::key( array_slice( $path, 0, $depth ) );
			$id  = $this->rules->mirrored( $key );

			if ( ! $id || ! $this->exists( $id ) ) {
				$id = $this->child( $parent, (string) $path[ $depth - 1 ], true );

				if ( ! $id ) {
					return 0;
				}

				$this->rules->remember_mirror( $key, $id );
				$this->dirty = true;
			}

			$parent = $id;
		}

		return $parent;
	}

	/**
	 * Shop categories the plugin made (mirror) for the levels above a path.
	 *
	 * @return int[]
	 */
	public function above( array $path ): array {
		$ids = array();

		for ( $depth = 1; $depth < count( $path ); $depth++ ) {
			$ids[] = $this->rules->mirrored( Rules::key( array_slice( $path, 0, $depth ) ) );
		}

		return array_values( array_filter( $ids ) );
	}

	/**
	 * A shop category by its path ("Računala > Laptopi").
	 *
	 * @param string[] $path   Levels.
	 * @param bool     $create Create the levels that are missing.
	 * @return int 0 when it does not exist (or cannot be created).
	 */
	public function find( array $path, bool $create ): int {
		$parent = 0;

		foreach ( $path as $name ) {
			$parent = $this->child( $parent, $name, $create );

			if ( ! $parent ) {
				return 0;
			}
		}

		return $parent;
	}

	/**
	 * Stores the mirror memory when this run added to it.
	 */
	public function save(): void {
		if ( $this->dirty ) {
			$this->rules->save();
			$this->dirty = false;
		}
	}

	/**
	 * Moves products from the category the plugin assigned before to the new one. The shop's default
	 * category goes when a product gets one of ours, and comes back when it is left with none.
	 *
	 * @param array<int, array{0: int[], 1: int}> $changes Old term ids and the new one by product id.
	 */
	public function assign( array $changes ): void {
		global $wpdb;

		if ( ! $changes ) {
			return;
		}

		$default = (int) get_option( 'default_product_cat' );
		$terms   = array_filter( array_unique( array_merge( array( $default ), ...array_map( static fn( $c ) => array_merge( $c[0], array( $c[1] ) ), array_values( $changes ) ) ) ) );
		$tt      = $this->taxonomy_ids( $terms );
		$delete  = array();
		$insert  = array();
		$emptied = array();

		foreach ( $changes as $id => [ $olds, $new ] ) {
			foreach ( $olds as $old ) {
				if ( $old && $old !== $new && isset( $tt[ $old ] ) ) {
					$delete[] = '(' . (int) $id . ',' . $tt[ $old ] . ')';
				}
			}

			if ( $new && isset( $tt[ $new ] ) ) {
				$insert[] = '(' . (int) $id . ',' . $tt[ $new ] . ')';

				if ( $default && $default !== $new && isset( $tt[ $default ] ) ) {
					$delete[] = '(' . (int) $id . ',' . $tt[ $default ] . ')';
				}
			} else {
				$emptied[] = (int) $id;
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers only.
		if ( $delete ) {
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE (object_id, term_taxonomy_id) IN (" . implode( ',', $delete ) . ')' );
		}

		if ( $insert ) {
			$wpdb->query( "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id) VALUES " . implode( ',', $insert ) );
		}

		if ( $emptied && isset( $tt[ $default ] ) ) {
			$list = implode( ',', $emptied );
			$has  = $wpdb->get_col( "SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'product_cat' AND tr.object_id IN ({$list})" );
			$none = array_diff( $emptied, array_map( 'intval', $has ) );

			if ( $none ) {
				$wpdb->query( "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id) VALUES " . implode( ',', array_map( static fn( $id ) => '(' . $id . ',' . $tt[ $default ] . ')', $none ) ) );
			}
		}
		// phpcs:enable

		$ids = array_keys( $changes );

		wp_update_term_count_now( array_values( $tt ), self::TAXONOMY );
		clean_object_term_cache( $ids, 'product' );

		foreach ( $ids as $id ) {
			wc_delete_product_transients( $id );
		}

		\WC_Cache_Helper::get_transient_version( 'product', true );
	}

	/**
	 * @param int[] $terms Term ids.
	 * @return array<int, int> term_taxonomy_id by term id.
	 */
	private function taxonomy_ids( array $terms ): array {
		global $wpdb;

		if ( ! $terms ) {
			return array();
		}

		$list = implode( ',', array_map( 'intval', $terms ) );
		$rows = $wpdb->get_results( "SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'product_cat' AND term_id IN ({$list})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- integers.

		return array_map( 'intval', array_column( (array) $rows, 'term_taxonomy_id', 'term_id' ) );
	}

	private function exists( int $term ): bool {
		$this->load();

		return isset( $this->parents[ $term ] );
	}

	/**
	 * The child of $parent with this name (folded), created when asked.
	 */
	private function child( int $parent, string $name, bool $create ): int {
		$this->load();

		$slot = $parent . '|' . Rules::fold( $name );

		if ( isset( $this->index[ $slot ] ) || ! $create ) {
			return $this->index[ $slot ] ?? 0;
		}

		$made = wp_insert_term( $name, self::TAXONOMY, array( 'parent' => $parent ) );

		if ( is_wp_error( $made ) ) {
			$id = (int) $made->get_error_data( 'term_exists' );

			if ( ! $id ) {
				/* translators: 1: category name, 2: error */
				Log::error( $this->rules->supplier, 'category_failed', sprintf( __( 'Kategorija "%1$s" nije kreirana: %2$s', 'connect-by-code' ), $name, $made->get_error_message() ) );

				return 0;
			}
		} else {
			$id = (int) $made['term_id'];
			++$this->created;
		}

		$this->parents[ $id ]   = $parent;
		$this->index[ $slot ] = $id;

		return $id;
	}

	private function load(): void {
		if ( null !== $this->parents ) {
			return;
		}

		$this->parents = array();

		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'all',
			)
		);

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$this->parents[ $term->term_id ] = (int) $term->parent;

			$this->index[ $term->parent . '|' . Rules::fold( $term->name ) ] ??= (int) $term->term_id;
		}
	}
}
