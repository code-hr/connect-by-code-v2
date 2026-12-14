<?php
/**
 * Differences a migrated supplier must not sync past until the shop confirms them.
 * The schedule stays off as well. Turning it on does not start a cycle while a reason remains.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

defined( 'ABSPATH' ) || exit;

class Gate {

	public const OPTION = 'cbc_migration_blocks';

	/** @return string[] */
	public static function of( string $supplier ): array {
		$all = get_option( self::OPTION, array() );
		$row = is_array( $all ) ? ( $all[ $supplier ] ?? array() ) : array();

		return array_values( array_filter( array_map( 'strval', is_array( $row ) ? $row : array() ) ) );
	}

	/** @param string[] $reasons */
	public static function put( string $supplier, array $reasons ): void {
		$reasons = array_values( array_unique( array_filter( array_map( 'strval', $reasons ) ) ) );
		$all     = get_option( self::OPTION, array() );
		$all     = is_array( $all ) ? $all : array();

		if ( $reasons ) {
			$all[ $supplier ] = $reasons;
		} else {
			unset( $all[ $supplier ] );
		}

		update_option( self::OPTION, $all, false );

		// Short state on the supplier list and Pregled; the page header lists every reason.
		if ( $reasons ) {
			/* translators: %d: number of differences */
			\ConnectByCode\Support\Alerts::set( $supplier, 'migration', sprintf( __( 'Migracija iz V1 čeka potvrdu razlika (%d). Sinkronizacija ne radi, a proizvode s istim SKU-om ne mijenja ni drugi dobavljač.', 'connect-by-code' ), count( $reasons ) ) );
		} else {
			\ConnectByCode\Support\Alerts::clear( $supplier, 'migration' );
		}
	}

	public static function clear( string $supplier ): void {
		self::put( $supplier, array() );
	}

	/**
	 * Of these products, the ones a supplier with open differences links or holds by SKU.
	 * No other supplier writes them until the shop confirms: the shared SKU stays as V1 left it.
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public static function products( array $ids ): array {
		global $wpdb;

		$all  = get_option( self::OPTION, array() );
		$open = is_array( $all ) ? array_keys( array_filter( $all ) ) : array();
		$ids  = array_filter( array_map( 'intval', $ids ) );

		if ( ! $open || ! $ids ) {
			return array();
		}

		$list = implode( ',', $ids );
		$in   = implode( ',', array_fill( 0, count( $open ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name, integers and placeholders.
		$out  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT product_id FROM {$wpdb->prefix}cbc_links WHERE supplier IN ({$in}) AND product_id IN ({$list})", ...array_map( 'strval', $open ) ) );
		$held = get_option( Hold::OPTION, array() );
		$skus = array();

		foreach ( $open as $supplier ) {
			$skus = array_merge( $skus, array_map( 'strval', (array) ( is_array( $held ) ? ( $held[ $supplier ] ?? array() ) : array() ) ) );
		}

		$skus = array_values( array_unique( array_filter( $skus, 'strlen' ) ) );

		if ( $skus ) {
			$in  = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- integers and placeholders.
			$out = array_merge( $out, (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value IN ({$in}) AND post_id IN ({$list})", ...$skus ) ) );
		}

		return array_values( array_unique( array_map( 'intval', $out ) ) );
	}
}
