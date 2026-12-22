<?php
/**
 * One page of a supplier's products on Pregled: name, SKU, categories, prices and shop state.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Schema;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;

defined( 'ABSPATH' ) || exit;

class Supplier_Products {

	public const PER_PAGE = 6;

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
				'SELECT COUNT(*) FROM ' . $table . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, where built above.
				...$args
			)
		);

		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );

		$select = array_merge( $args, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		$found  = $total < 1
			? array()
			: $wpdb->get_results(
				$wpdb->prepare(
					'SELECT c.sku, c.ean, c.cost, c.in_stock, c.winner, c.category_path, c.brand, c.hidden, c.last, c.synced_at, c.product_id, p.post_title, p.post_status, p.post_type, p.post_parent FROM ' . $table . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE {$where} ORDER BY CASE c.last WHEN 'created' THEN 0 WHEN 'updated' THEN 1 WHEN 'deleted' THEN 2 ELSE 3 END, p.post_title ASC, c.sku ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, where built above.
					...$select
				)
			);

		$found = is_array( $found ) ? $found : array();
		$ids   = array();
		$raw   = array();

		foreach ( $found as $row ) {
			if ( ! is_object( $row ) ) {
				continue;
			}

			$path   = Margins::decode_path( (string) ( $row->category_path ?? '' ) );
			$leaf   = array() !== $path ? (string) $path[ array_key_last( $path ) ] : '';
			$ids[]  = (int) $row->product_id;
			$parent = (int) ( $row->post_parent ?? 0 );

			if ( 'product_variation' === (string) ( $row->post_type ?? '' ) && $parent > 0 ) {
				$ids[] = $parent;
			}
			$raw[] = array(
				'row'  => $row,
				'path' => $path,
				'leaf' => $leaf,
			);
		}

		if ( array() !== $ids ) {
			update_meta_cache( 'post', $ids );
		}

		$terms    = self::supplier_terms( $supplier, array_column( $raw, 'leaf' ) );
		$woo_cats = self::woo_categories( $ids );
		$rows     = array();

		foreach ( $raw as $item ) {
			$row       = $item['row'];
			$id        = (int) $row->product_id;
			$parent_id = (int) ( $row->post_parent ?? 0 );
			$variation = 'product_variation' === (string) ( $row->post_type ?? '' );
			$cost      = isset( $row->cost ) && null !== $row->cost && '' !== $row->cost ? (float) $row->cost : 0.0;
			$winner  = 1 === (int) ( $row->winner ?? 1 );
			$explain = Margins::explain( $supplier, $item['path'], (string) ( $row->brand ?? '' ), (string) $row->sku );
			$sale    = Calculator::price(
				$cost,
				array(
					'margin'     => (float) ( $explain['margin'] ?? 0 ),
					'min_profit' => (float) ( $explain['min_profit'] ?? 0 ),
					'vat'        => (float) ( $explain['vat'] ?? 0 ),
					'rounding'   => (string) ( $explain['rounding'] ?? Calculator::NONE ),
				)
			);
			$tip     = self::price_tip( $cost, $sale, $explain, $winner );

			// The supplier's own selling price (2.1.8): no margin, the product's price as written.
			if ( \ConnectByCode\Pricing\Price_Way::of( $supplier )['direct'] ) {
				$sale = (float) get_post_meta( $id, '_regular_price', true );
				$tip  = __( 'Prodajna cijena dobavljača, bez marže.', 'connect-by-code' );
			}

			$state   = self::state( (string) ( $row->last ?? '' ) );
			$leaf    = $item['leaf'];

			$rows[] = array(
				'sku'          => (string) $row->sku,
				'ean'          => (string) ( $row->ean ?? '' ),
				'name'         => html_entity_decode( (string) $row->post_title, ENT_QUOTES, 'UTF-8' ),
				'image'        => self::image( $variation && $parent_id > 0 ? $parent_id : $id ),
				'variation'    => $variation ? self::variation_label( $id ) : '',
				'url'          => (string) get_edit_post_link( $id, 'raw' ),
				'supplier_cat' => '' !== $leaf && isset( $terms[ $leaf ] ) ? $terms[ $leaf ] : '',
				'woo_cat'      => $woo_cats[ $id ] ?? '',
				'cost'         => $cost > 0 ? self::money( $cost ) : '',
				'price'        => $sale > 0 ? self::money( $sale ) : '',
				'tip'          => $tip,
				'when'         => self::when( (string) ( $row->synced_at ?? '' ) ),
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
	 * @param list<string> $category_ids Leaf supplier category ids on this page.
	 * @return array<string, string> Supplier category id => Woo term name.
	 */
	private static function supplier_terms( string $supplier, array $category_ids ): array {
		global $wpdb;

		$category_ids = array_values( array_unique( array_filter( $category_ids ) ) );

		if ( array() === $category_ids ) {
			return array();
		}

		$in    = implode( ',', array_fill( 0, count( $category_ids ), '%s' ) );
		$found = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.category_id, t.name FROM ' . Schema::terms() . " c INNER JOIN {$wpdb->terms} t ON t.term_id = c.term_id WHERE c.supplier = %s AND c.category_id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from Schema, one placeholder per id.
				$supplier,
				...$category_ids
			)
		);

		$out = array();

		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$out[ (string) $row->category_id ] = (string) $row->name;
		}

		return $out;
	}

	/**
	 * First product_cat name per product, from the tables. get_the_terms() clones the cache and fatals
	 * when Woo left term IDs there instead of WP_Term objects.
	 *
	 * @param list<int> $ids
	 * @return array<int, string>
	 */
	private static function woo_categories( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, t.name FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND tr.object_id IN ({$in}) ORDER BY tr.term_order ASC, t.name ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per id.
				'product_cat',
				...$ids
			)
		);

		$out = array();

		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$id = (int) $row->object_id;

			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = (string) $row->name;
			}
		}

		return $out;
	}

	/**
	 * @return array{label: string, class: string}
	 */
	private static function state( string $last ): array {
		if ( 'created' === $last ) {
			return array( 'label' => __( 'Dodan', 'connect-by-code' ), 'class' => 'is-created' );
		}

		if ( 'updated' === $last ) {
			return array( 'label' => __( 'Ažuriran', 'connect-by-code' ), 'class' => 'is-updated' );
		}

		if ( 'deleted' === $last ) {
			return array( 'label' => __( 'Obrisan', 'connect-by-code' ), 'class' => 'is-skipped' );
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

		$rounding_key = (string) ( $explain['rounding'] ?? Calculator::NONE );
		$rounding     = Calculator::roundings()[ $rounding_key ] ?? '';

		if ( Calculator::NONE !== $rounding_key && '' !== $rounding ) {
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

	private static function variation_label( int $id ): string {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		$summary = $product instanceof \WC_Product_Variation ? trim( wp_strip_all_tags( $product->get_attribute_summary() ) ) : '';

		if ( '' === $summary ) {
			return __( '- Varijacija', 'connect-by-code' );
		}

		return sprintf(
			/* translators: %s: variation attributes, for example "White" */
			__( '- Varijacija %s', 'connect-by-code' ),
			$summary
		);
	}

	private static function image( int $id ): string {
		$photo = (int) get_post_thumbnail_id( $id );
		$url   = $photo > 0 ? wp_get_attachment_image_url( $photo, 'thumbnail' ) : '';

		return is_string( $url ) && '' !== $url ? $url : '';
	}

	/**
	 * When the shop last wrote the product (synced_at, UTC), in the site's time zone.
	 */
	private static function when( string $utc ): string {
		$time = '' !== $utc && '0000-00-00 00:00:00' !== $utc ? strtotime( $utc . ' UTC' ) : false;

		return false === $time ? '' : (string) wp_date( 'j. n. Y. H:i', $time );
	}

	private static function money( float $value ): string {
		return number_format_i18n( $value, 2 ) . ' €';
	}

	private static function percent( float $value ): string {
		return rtrim( rtrim( number_format_i18n( $value, 2 ), '0' ), ',.' ) . ' %';
	}
}
