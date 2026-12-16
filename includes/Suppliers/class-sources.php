<?php
/**
 * Suppliers this shop saved a choice for, as the suppliers table lists them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;

defined( 'ABSPATH' ) || exit;

class Sources {

	private const OPTION = 'cbc_sources';

	/**
	 * Without the suppliers being removed.
	 *
	 * @return array<string, array{label: string, logo: string, connection: string, products: int, categories: int, catalog_categories: int, saved_at: int, import_quantity?: bool}>
	 */
	public static function all(): array {
		return array_filter( self::stored(), static fn ( array $source ): bool => empty( $source['removing'] ) );
	}

	/**
	 * @return array{label: string, logo: string, connection: string, products: int, categories: int, catalog_categories: int, saved_at: int, import_quantity?: bool}|null
	 */
	public static function get( string $supplier ): ?array {
		return self::all()[ $supplier ] ?? null;
	}

	/**
	 * @param array{label: string, logo: string, connection: string, products: int, categories: int, catalog_categories: int, saved_at: int, import_quantity?: bool} $source
	 */
	public static function save( string $supplier, array $source ): void {
		$all              = self::stored();
		$all[ $supplier ] = $source;

		update_option( self::OPTION, $all, false );
	}

	/**
	 * The supplier leaves the lists at once; its row goes once its products are handled.
	 */
	public static function retire( string $supplier ): void {
		$all = self::stored();

		if ( isset( $all[ $supplier ] ) ) {
			$all[ $supplier ]['removing'] = time();

			update_option( self::OPTION, $all, false );
		}
	}

	public static function removing( string $supplier ): bool {
		return ! empty( self::stored()[ $supplier ]['removing'] );
	}

	public static function forget( string $supplier ): void {
		$all = self::stored();

		unset( $all[ $supplier ] );

		update_option( self::OPTION, $all, false );
		Import::release( $supplier );
		Custom::forget_logo( $supplier );
	}

	/**
	 * Built-in logos are files in the plugin. A custom logo is its own address.
	 */
	public static function logo_url( string $logo ): string {
		if ( '' === $logo ) {
			return '';
		}

		if ( str_contains( $logo, '://' ) ) {
			return $logo;
		}

		return CBC_URL . 'assets/img/suppliers/' . $logo;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function stored(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? array_filter( $all, 'is_array' ) : array();
	}

	/**
	 * Products in the shop linked to the supplier.
	 */
	public static function imported( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND product_id > 0', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}
}
