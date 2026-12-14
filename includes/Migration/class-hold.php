<?php
/**
 * SKUs that must not be linked or created on the first V2 sync: EAN joins and locked products.
 * A link written for a matching SKU is not affected. The list is the shop's, not a license bypass.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

defined( 'ABSPATH' ) || exit;

class Hold {

	public const OPTION = 'cbc_migration_hold';

	public static function blocks( string $supplier, string $sku ): bool {
		$list = get_option( self::OPTION, array() );
		$want = Identity::sku( $sku );

		if ( '' === $want || ! is_array( $list[ $supplier ] ?? null ) ) {
			return false;
		}

		foreach ( $list[ $supplier ] as $item ) {
			if ( Identity::sku( (string) $item ) === $want ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, string[]> $add supplier => skus. Merged with what is already held.
	 */
	public static function merge( array $add ): void {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		foreach ( $add as $supplier => $skus ) {
			$have = is_array( $all[ $supplier ] ?? null ) ? $all[ $supplier ] : array();

			foreach ( (array) $skus as $sku ) {
				$sku = (string) $sku;

				if ( '' !== $sku && ! in_array( $sku, $have, true ) ) {
					$have[] = $sku;
				}
			}

			$all[ $supplier ] = $have;
		}

		update_option( self::OPTION, $all, false );

		foreach ( array_keys( $add ) as $supplier ) {
			self::alert( (string) $supplier, $all[ $supplier ] );
		}
	}

	/**
	 * Lasting overview on the supplier list and Pregled: the held SKUs stay out of every sync.
	 *
	 * @param string[] $skus
	 */
	private static function alert( string $supplier, array $skus ): void {
		if ( ! $skus ) {
			\ConnectByCode\Support\Alerts::clear( $supplier, 'migration_hold' );

			return;
		}

		$shown = array_slice( $skus, 0, 50 );
		$more  = count( $skus ) - count( $shown );

		\ConnectByCode\Support\Alerts::set(
			$supplier,
			'migration_hold',
			/* translators: 1: number of SKUs, 2: list of SKUs */
			sprintf( __( 'Iz V1 zadržane šifre (%1$d) se ne povezuju i ne stvaraju: V1 ih je spojio po EAN-u ili su zaključane, varijabilne ili grupirane. Provjeri ih ručno u trgovini: %2$s', 'connect-by-code' ), count( $skus ), implode( ', ', $shown ) )
			/* translators: %d: number of SKUs not listed */
			. ( $more > 0 ? ' ' . sprintf( __( '(i još %d).', 'connect-by-code' ), $more ) : '.' )
		);
	}
}
