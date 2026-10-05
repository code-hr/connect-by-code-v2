<?php
/**
 * One page of a supplier's products on Pregled: name, SKU, categories, prices and shop state.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Pricing\Articles;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;

defined( 'ABSPATH' ) || exit;

class Supplier_Products {

	public const PER_PAGE = 25;

	/**
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, q: string}
	 */
	public static function page( string $supplier, int $page, string $q ): array {
		global $wpdb;

		$q     = trim( $q );
		$page  = max( 1, $page );
		$table = Schema::products();
		$where = 'c.supplier = %s';
		$args  = array( $supplier );

		if ( '' !== $q ) {
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$where .= ' AND ( c.sku LIKE %s OR c.ean LIKE %s OR p.post_title LIKE %s )';
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
		}

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, where built above.
				$args
			)
		);

		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );

		$select = array_merge( $args, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		$found  = $total < 1
			? array()
			: $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.sku, c.ean, c.cost, c.in_stock, c.winner, c.category_path, c.brand, c.hidden, c.product_id, p.post_title, p.post_status FROM {$table} c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE {$where} ORDER BY p.post_title ASC, c.sku ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, where built above.
					$select
				)
			);

		$ids = array_map(
			static fn ( object $row ): int => (int) $row->product_id,
			is_array( $found ) ? $found : array()
		);

		if ( array() !== $ids ) {
			update_meta_cache( 'post', $ids );
			update_object_term_cache( $ids, 'product' );
		}

		$terms = self::supplier_terms( $supplier );
		$rows  = array();

		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$id      = (int) $row->product_id;
			$path    = Margins::decode_path( (string) $row->category_path );
			$leaf    = array() !== $path ? (string) end( $path ) : '';
			$woo     = get_the_terms( $id, 'product_cat' );
			$cost    = null !== $row->cost && '' !== $row->cost ? (float) $row->cost : 0.0;
			$winner  = 1 === (int) $row->winner;
			$explain = Margins::explain( $supplier, $path, (string) $row->brand, (string) $row->sku );
			$sale    = Calculator::price( $cost, $explain );
			$state   = self::state( (string) $row->hidden, $row->in_stock, (string) $row->post_status, $winner );

			$rows[] = array(
				'sku'          => (string) $row->sku,
				'ean'          => (string) $row->ean,
				'name'         => html_entity_decode( (string) $row->post_title, ENT_QUOTES, 'UTF-8' ),
				'image'        => Articles::image( $id ),
				'url'          => (string) get_edit_post_link( $id, 'raw' ),
				'supplier_cat' => '' !== $leaf && isset( $terms[ $leaf ] ) ? $terms[ $leaf ] : '',
				'woo_cat'      => is_array( $woo ) && isset( $woo[0] ) ? (string) $woo[0]->name : '',
				'cost'         => $cost > 0 ? self::money( $cost ) : '',
				'price'        => $sale > 0 ? self::money( $sale ) : '',
				'tip'          => self::price_tip( $cost, $sale, $explain, $winner ),
				'state'        => $state['label'],
				'state_class'  => $state['class'],
			);
		}

		return array(
			'rows'  => $rows,
			'total' => $total,
			'page'  => $page,
			'pages' => $pages,
			'q'     => $q,
		);
	}

	public static function url( string $supplier, int $page = 1, string $q = '' ): string {
		$args = array(
			'page'     => Supplier_Page::PAGE,
			'supplier' => $supplier,
		);

		if ( $page > 1 ) {
			$args['cbc_p'] = $page;
		}

		if ( '' !== $q ) {
			$args['cbc_q'] = $q;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * @return array<string, string> Supplier category id => Woo term name.
	 */
	private static function supplier_terms( string $supplier ): array {
		global $wpdb;

		$found = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT category_id, term_id FROM ' . Schema::terms() . ' WHERE supplier = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$supplier
			)
		);

		$ids = array();

		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$ids[] = (int) $row->term_id;
		}

		if ( array() !== $ids ) {
			update_term_cache( $ids, 'product_cat' );
		}

		$out = array();

		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$term = get_term( (int) $row->term_id, 'product_cat' );

			if ( $term instanceof \WP_Term ) {
				$out[ (string) $row->category_id ] = $term->name;
			}
		}

		return $out;
	}

	/**
	 * @param mixed $stock
	 * @return array{label: string, class: string}
	 */
	private static function state( string $hidden, $stock, string $status, bool $winner ): array {
		if ( Product_Writer::MISSING === $hidden ) {
			return array( 'label' => __( 'Maknut iz kataloga', 'connect-by-code' ), 'class' => 'is-skipped' );
		}

		if ( Product_Writer::PAUSED === $hidden ) {
			return array( 'label' => __( 'Pauziran', 'connect-by-code' ), 'class' => 'is-skipped' );
		}

		if ( Product_Writer::EXCLUDED === $hidden ) {
			return array( 'label' => __( 'Maknut iz odabira', 'connect-by-code' ), 'class' => 'is-skipped' );
		}

		if ( Product_Writer::SOLD_OUT === $hidden || ( null !== $stock && '' !== $stock && ! (int) $stock ) ) {
			return array( 'label' => __( 'Nije na stanju', 'connect-by-code' ), 'class' => 'is-skipped' );
		}

		if ( 'trash' === $status ) {
			return array( 'label' => __( 'U smeću', 'connect-by-code' ), 'class' => 'is-skipped' );
		}

		if ( 'draft' === $status ) {
			return array( 'label' => __( 'Skica', 'connect-by-code' ), 'class' => 'is-updated' );
		}

		if ( ! $winner ) {
			return array( 'label' => __( 'Ponuda', 'connect-by-code' ), 'class' => 'is-updated' );
		}

		return array( 'label' => __( 'U trgovini', 'connect-by-code' ), 'class' => 'is-created' );
	}

	/**
	 * @param array{margin: float, min_profit: float, vat: float, rounding: string, source: string} $explain
	 */
	private static function price_tip( float $cost, float $sale, array $explain, bool $winner ): string {
		if ( $cost <= 0 ) {
			return __( 'Bez nabavne cijene.', 'connect-by-code' );
		}

		$sources = array(
			'settings' => __( 'Postavke', 'connect-by-code' ),
			'supplier' => __( 'dobavljač', 'connect-by-code' ),
			'category' => __( 'kategorija', 'connect-by-code' ),
			'brand'    => __( 'brend', 'connect-by-code' ),
			'article'  => __( 'artikl', 'connect-by-code' ),
		);

		$lines = array(
			sprintf(
				/* translators: %s: purchase price */
				__( 'Nabavna: %s', 'connect-by-code' ),
				self::money( $cost )
			),
			sprintf(
				/* translators: 1: where the margin comes from, 2: percentage */
				__( 'Marža (%1$s): %2$s', 'connect-by-code' ),
				$sources[ $explain['source'] ] ?? $sources['settings'],
				self::percent( (float) $explain['margin'] )
			),
		);

		$from_margin = $cost * max( 0.0, (float) $explain['margin'] ) / 100;
		$min_profit  = max( 0.0, (float) $explain['min_profit'] );

		if ( $min_profit > 0 && $min_profit > $from_margin ) {
			$lines[] = sprintf(
				/* translators: %s: minimum profit */
				__( 'Min. zarada: %s', 'connect-by-code' ),
				self::money( $min_profit )
			);
		}

		$lines[] = sprintf(
			/* translators: %s: VAT percentage */
			__( 'PDV: %s', 'connect-by-code' ),
			self::percent( (float) $explain['vat'] )
		);

		$rounding = Calculator::roundings()[ $explain['rounding'] ] ?? '';

		if ( Calculator::NONE !== $explain['rounding'] && '' !== $rounding ) {
			$lines[] = sprintf(
				/* translators: %s: rounding label */
				__( 'Zaokruživanje: %s', 'connect-by-code' ),
				$rounding
			);
		}

		$lines[] = sprintf(
			/* translators: %s: selling price */
			__( 'Prodajna: %s', 'connect-by-code' ),
			self::money( $sale )
		);

		if ( ! $winner ) {
			$lines[] = __( 'Na proizvod ide drugi dobavljač.', 'connect-by-code' );
		}

		return implode( "\n", $lines );
	}

	private static function money( float $value ): string {
		return number_format_i18n( $value, 2 ) . ' €';
	}

	private static function percent( float $value ): string {
		return rtrim( rtrim( number_format_i18n( $value, 2 ), '0' ), ',.' ) . ' %';
	}
}
