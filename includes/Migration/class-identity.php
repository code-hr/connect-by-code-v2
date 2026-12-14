<?php
/**
 * V1 link rows against the V2 rule that the mapped SKU is the only product identity.
 * An EAN join (the supplier SKU is not the WooCommerce SKU) is reported and is not migrated.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

defined( 'ABSPATH' ) || exit;

class Identity {

	/**
	 * @param array<string, mixed> $row supplier, sku, product_id, product_sku, post_type, owner,
	 *                                  offers, holder_linked, variable.
	 */
	public static function classify( array $row ): string {
		$type = (string) ( $row['post_type'] ?? '' );

		if ( (int) ( $row['product_id'] ?? 0 ) < 1 || ! in_array( $type, array( 'product', 'product_variation' ), true ) ) {
			return 'K0';
		}

		if ( 'product_variation' === $type || ! empty( $row['variable'] ) ) {
			return 'K1';
		}

		$sku  = self::sku( (string) ( $row['sku'] ?? '' ) );
		$shop = self::sku( (string) ( $row['product_sku'] ?? '' ) );

		if ( '' !== $shop && $shop === $sku ) {
			return 'K2';
		}

		if ( (int) ( $row['owner'] ?? 0 ) < 1 ) {
			return 'K3a';
		}

		if ( ! empty( $row['holder_linked'] ) ) {
			return 'K3b';
		}

		return 'K3c';
	}

	public static function transferable( string $class ): bool {
		return 'K2' === $class;
	}

	/** Held back: do not link and do not let the first sync create another product for this SKU. */
	public static function held( string $class ): bool {
		return in_array( $class, array( 'K1', 'K3a', 'K3b', 'K3c' ), true );
	}

	public static function sku( string $sku ): string {
		return strtolower( rtrim( $sku ) );
	}
}
