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

	/** Failed name lookups stay quiet for an hour instead of calling the hub on every screen. */
	private const LABEL_WAIT = 'cbc_label_wait';

	/** @var array<string, string> */
	private static array $labels = array();

	/**
	 * Without the suppliers being removed.
	 *
	 * @return array<string, array{label: string, logo: string, connection: string, products: int, categories: int, catalog_categories: int, saved_at: int, import_quantity?: bool}>
	 */
	public static function all(): array {
		$all = array();

		foreach ( self::stored() as $id => $source ) {
			if ( empty( $source['removing'] ) ) {
				$all[ (string) $id ] = self::present( (string) $id, $source );
			}
		}

		return $all;
	}

	/**
	 * @return array{label: string, logo: string, connection: string, products: int, categories: int, catalog_categories: int, saved_at: int, import_quantity?: bool}|null
	 */
	public static function get( string $supplier ): ?array {
		return self::all()[ $supplier ] ?? null;
	}

	/**
	 * The merchant's name for this supplier. Empty when the shop has not saved one.
	 */
	public static function label( string $supplier ): string {
		$source = self::get( $supplier );

		return is_array( $source ) ? trim( (string) ( $source['label'] ?? '' ) ) : '';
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
	 * The row as screens show it: the saved connection name, and a logo the shop already stored.
	 *
	 * @param array<string, mixed> $source
	 * @return array<string, mixed>
	 */
	private static function present( string $id, array $source ): array {
		$source['label'] = self::resolve_label( $id, $source );

		if ( '' === (string) ( $source['logo'] ?? '' ) && Custom::is( $id ) ) {
			$logo = Custom::remembered( $id );

			if ( '' !== $logo ) {
				$source['logo'] = $logo;
			}
		}

		return $source;
	}

	/**
	 * A custom supplier saved under the connection-method title uses the name stored on the connection.
	 * That lookup happens once per supplier, then the shop keeps the name itself.
	 *
	 * @param array<string, mixed> $source
	 */
	private static function resolve_label( string $id, array $source ): string {
		$label = trim( (string) ( $source['label'] ?? '' ) );

		if ( ! Custom::is( $id ) || Custom::named( $label ) || wp_doing_cron() ) {
			return $label;
		}

		if ( array_key_exists( $id, self::$labels ) ) {
			return self::$labels[ $id ];
		}

		$remote = self::connection_label( $id );

		if ( ! Custom::named( $remote ) ) {
			self::$labels[ $id ] = $label;

			return $label;
		}

		self::store_label( $id, $remote );
		self::$labels[ $id ] = $remote;

		return $remote;
	}

	/**
	 * The name the connection already stored. No catalog download and no call per product.
	 */
	private static function connection_label( string $id ): string {
		$wait = get_transient( self::LABEL_WAIT );
		$wait = is_array( $wait ) ? $wait : array();

		if ( isset( $wait[ $id ] ) && (int) $wait[ $id ] > time() ) {
			return '';
		}

		$status = Connections::status( $id );
		$name   = is_wp_error( $status ) ? '' : trim( (string) ( $status['label'] ?? '' ) );

		if ( ! Custom::named( $name ) ) {
			$wait[ $id ] = time() + HOUR_IN_SECONDS;
			set_transient( self::LABEL_WAIT, $wait, HOUR_IN_SECONDS );

			return '';
		}

		unset( $wait[ $id ] );

		if ( array() === $wait ) {
			delete_transient( self::LABEL_WAIT );
		} else {
			set_transient( self::LABEL_WAIT, $wait, HOUR_IN_SECONDS );
		}

		return $name;
	}

	/**
	 * Replaces only a missing or generic name. A name the merchant already saved stays.
	 */
	private static function store_label( string $id, string $label ): void {
		$all     = self::stored();
		$current = trim( (string) ( $all[ $id ]['label'] ?? '' ) );

		if ( ! isset( $all[ $id ] ) || Custom::named( $current ) ) {
			return;
		}

		$all[ $id ]['label'] = $label;

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Products in the shop linked to the supplier.
	 */
	public static function imported( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}
}
