<?php
/**
 * WooCommerce category for a supplier category path.
 *
 * Walking from the root, a node the shop mapped uses that category. Every other node gets a category
 * of the same name under the previous one, created once and remembered by the supplier's category id.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Categories {

	private const TAXONOMY = 'product_cat';

	private string $supplier;

	/** @var array<string, int> Supplier category id => term id. */
	private array $known = array();

	/** @var array<int, bool> */
	private array $exists = array();

	public function __construct( string $supplier ) {
		global $wpdb;

		$this->supplier = $supplier;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT category_id, term_id FROM ' . Schema::terms() . ' WHERE supplier = %s', $supplier ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		foreach ( (array) $rows as $row ) {
			$this->known[ (string) $row[0] ] = (int) $row[1];
		}
	}

	/**
	 * Categories created or reused for this supplier during import, when they still exist in WooCommerce.
	 *
	 * @return array<string, int> Supplier category id => term id.
	 */
	public static function remembered( string $supplier ): array {
		$self = new self( $supplier );
		$out  = array();

		foreach ( $self->known as $id => $term ) {
			if ( $term > 0 && $self->exists( $term ) ) {
				$out[ $id ] = $term;
			}
		}

		return $out;
	}

	/**
	 * The deepest category the path reaches; 0 when not even the root works out.
	 *
	 * @param array<mixed> $path [[supplier id, name, mapped term id], ...] from the root.
	 */
	public function term( array $path ): int {
		$parent = 0;

		foreach ( $path as $node ) {
			if ( ! is_array( $node ) || ! isset( $node[0], $node[1] ) ) {
				break;
			}

			$mapped = (int) ( $node[2] ?? 0 );

			if ( $mapped > 0 && $this->exists( $mapped ) ) {
				$parent = $mapped;
				continue;
			}

			$term = $this->own( (string) $node[0], (string) $node[1], $parent );

			if ( 0 === $term ) {
				break;
			}

			$parent = $term;
		}

		return $parent;
	}

	private function own( string $id, string $name, int $parent ): int {
		$term = $this->known[ $id ] ?? 0;

		if ( $term > 0 ) {
			$current = get_term( $term, self::TAXONOMY );

			if ( $current instanceof \WP_Term && (int) $current->parent === $parent ) {
				return $term;
			}
		}

		$name = sanitize_text_field( $name );

		if ( '' === $name ) {
			return 0;
		}

		// Found or made under one lock per name and parent, so two imports never make the same category twice.
		$term = Targets::made(
			self::TAXONOMY,
			$parent,
			$name,
			static function () use ( $name, $parent ): int {
				$found = get_terms(
					array(
						'taxonomy'   => self::TAXONOMY,
						'name'       => $name,
						'parent'     => $parent,
						'hide_empty' => false,
						'number'     => 1,
						'fields'     => 'ids',
					)
				);

				return is_array( $found ) && array() !== $found ? (int) $found[0] : 0;
			}
		);

		if ( $term > 0 ) {
			$this->remember( $id, $term );
		}

		return $term;
	}

	private function exists( int $term ): bool {
		if ( ! isset( $this->exists[ $term ] ) ) {
			$this->exists[ $term ] = ! empty( term_exists( $term, self::TAXONOMY ) );
		}

		return $this->exists[ $term ];
	}

	private function remember( string $id, int $term ): void {
		global $wpdb;

		$this->known[ $id ]     = $term;
		$this->exists[ $term ] = true;

		$wpdb->replace(
			Schema::terms(),
			array(
				'supplier'    => $this->supplier,
				'category_id' => $id,
				'term_id'     => $term,
			),
			array( '%s', '%s', '%d' )
		);
	}
}
