<?php
/**
 * A supplier's products in the shop, as the margin per article finds and lists them. Only the shop's
 * own tables: the server is never asked.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

use ConnectByCode\Images\Product_Images;
use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

class Articles {

	public const MIN_TERM = 2;

	private const LIMIT = 20;

	/**
	 * Products whose SKU or name holds the term; an exact SKU first.
	 *
	 * @return list<array{sku: string, name: string, image: string, url: string, brand: string, path: list<string>}>
	 */
	public static function search( string $supplier, string $term ): array {
		global $wpdb;

		$term = trim( $term );

		if ( mb_strlen( $term ) < self::MIN_TERM ) {
			return array();
		}

		$like = '%' . $wpdb->esc_like( $term ) . '%';

		return self::rows(
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT c.sku, c.product_id, c.category_path, c.brand, p.post_title FROM ' . Schema::products() . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.supplier = %s AND p.post_status <> 'trash' AND ( c.sku LIKE %s OR p.post_title LIKE %s ) ORDER BY c.sku = %s DESC, p.post_title LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
					$supplier,
					$like,
					$like,
					$term,
					self::LIMIT
				)
			)
		);
	}

	/**
	 * The products behind saved article margins. A SKU missing here is out of the shop for now.
	 *
	 * @param list<string> $skus
	 * @return list<array{sku: string, name: string, image: string, url: string, brand: string, path: list<string>}>
	 */
	public static function find( string $supplier, array $skus ): array {
		global $wpdb;

		if ( array() === $skus ) {
			return array();
		}

		$in = implode( ',', array_fill( 0, count( $skus ), '%s' ) );

		return self::rows(
			$wpdb->get_results(
				$wpdb->prepare(
					'SELECT c.sku, c.product_id, c.category_path, c.brand, p.post_title FROM ' . Schema::products() . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.supplier = %s AND p.post_status <> 'trash' AND c.sku IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from Schema, one placeholder per SKU.
					array_merge( array( $supplier ), $skus )
				)
			)
		);
	}

	/**
	 * @param array<object>|null $rows
	 * @return list<array{sku: string, name: string, image: string, url: string, brand: string, path: list<string>}>
	 */
	private static function rows( ?array $rows ): array {
		$rows = $rows ?? array();
		$ids  = array_map(
			static fn ( object $row ): int => (int) $row->product_id,
			$rows
		);

		if ( array() !== $ids ) {
			update_meta_cache( 'post', $ids );
		}

		$out = array();

		foreach ( $rows as $row ) {
			$id = (int) $row->product_id;

			$out[] = array(
				'sku'   => (string) $row->sku,
				'name'  => html_entity_decode( (string) $row->post_title, ENT_QUOTES, 'UTF-8' ),
				'image' => self::image( $id ),
				'url'   => (string) get_edit_post_link( $id, 'raw' ),
				'brand' => (string) $row->brand,
				'path'  => Margins::decode_path( (string) $row->category_path ),
			);
		}

		return $out;
	}

	/**
	 * The shop's own photo when it has one, otherwise the supplier's.
	 */
	private static function image( int $id ): string {
		$photo = (int) get_post_thumbnail_id( $id );
		$url   = $photo > 0 ? wp_get_attachment_image_url( $photo, 'thumbnail' ) : '';

		return is_string( $url ) && '' !== $url ? $url : Product_Images::sanitize_url( get_post_meta( $id, Product_Images::META_IMAGE, true ) );
	}
}
