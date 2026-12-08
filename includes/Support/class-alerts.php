<?php
/**
 * Open warnings per supplier, as state: set while the cause lasts, cleared by the code that sees it
 * gone. Option cbc_alerts: supplier → code → {since, message}. One admin notice sums them up.
 *
 * Codes: blocked, fetch_failed, paused, no_margin, config, license, currency, lock_expired, stale.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Admin\Admin;

defined( 'ABSPATH' ) || exit;

class Alerts {

	private const OPTION = 'cbc_alerts';

	/**
	 * @return array<string, array<string, array{since: int, message: string}>>
	 */
	public static function all(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? array_filter( $all ) : array();
	}

	public static function set( string $supplier, string $code, string $message ): void {
		$all     = self::all();
		$message = Log::mask( $message );

		if ( ( $all[ $supplier ][ $code ]['message'] ?? null ) === $message ) {
			return;
		}

		$all[ $supplier ][ $code ] = array(
			'since'   => (int) ( $all[ $supplier ][ $code ]['since'] ?? time() ),
			'message' => $message,
		);

		update_option( self::OPTION, $all, true );
	}

	public static function clear( string $supplier, string ...$codes ): void {
		$all = self::all();

		if ( ! array_intersect_key( $all[ $supplier ] ?? array(), array_flip( $codes ) ) ) {
			return;
		}

		$all[ $supplier ] = array_diff_key( $all[ $supplier ], array_flip( $codes ) );

		update_option( self::OPTION, array_filter( $all ), true );
	}

	public static function forget( string $supplier ): void {
		$all = self::all();

		if ( isset( $all[ $supplier ] ) ) {
			unset( $all[ $supplier ] );
			update_option( self::OPTION, $all, true );
		}
	}

	/**
	 * The one admin notice: how many warnings, for which suppliers.
	 */
	public static function notice(): void {
		$all = self::all();

		if ( ! $all || ! current_user_can( Admin::CAPABILITY ) ) {
			return;
		}

		// The supplier list shows the warnings itself.
		if ( 'toplevel_page_connect-by-code' === ( get_current_screen()->id ?? '' ) ) {
			return;
		}

		/* translators: 1: number of warnings, 2: supplier ids */
		$text = sprintf( __( 'Connect by CODE.: %1$d upozorenja (dobavljači: %2$s).', 'connect-by-code' ), array_sum( array_map( 'count', $all ) ), implode( ', ', array_keys( $all ) ) );

		printf( '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>', esc_html( $text ), esc_url( admin_url( 'admin.php?page=connect-by-code' ) ), esc_html__( 'Dobavljači', 'connect-by-code' ) );
	}
}
