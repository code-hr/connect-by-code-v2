<?php
/**
 * Which saved suppliers work on the shop's plan. The server decides; the shop keeps its last answer.
 *
 * A supplier pauses when the shop pauses it. When the shop has more suppliers than a smaller plan allows,
 * all of them pause until the shop picks the ones that work; the others stay paused by the shop. While a
 * supplier is paused nothing of it comes in and its products stand as the settings ask. Once it works
 * again, a full import brings them back.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Images\Image_Copies;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Slots {

	public const MANUAL = 'manual';
	public const PLAN   = 'plan';

	/** The over-limit state the shop last closed or saved the choice of suppliers for. */
	private const PROMPTED = 'cbc_slots_prompted';

	/**
	 * '' while the supplier works, otherwise who paused it.
	 */
	public static function state( string $supplier ): string {
		return License::paused()[ $supplier ] ?? '';
	}

	public static function active( string $supplier ): bool {
		return '' === self::state( $supplier );
	}

	/**
	 * Saved suppliers that are paused, by either reason or by one.
	 *
	 * @return list<string>
	 */
	public static function paused( string $reason = '' ): array {
		$paused = array();

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			$state = self::state( (string) $supplier );

			if ( '' !== $state && ( '' === $reason || $reason === $state ) ) {
				$paused[] = (string) $supplier;
			}
		}

		return $paused;
	}

	/**
	 * Slots the plan gives; 0 when it sets no limit.
	 */
	public static function limit(): int {
		return License::suppliers_limit();
	}

	/**
	 * Saved suppliers that work.
	 */
	public static function used(): int {
		return count( Sources::all() ) - count( self::paused() );
	}

	/**
	 * Whether one more supplier fits on the plan, beside every supplier the shop did not pause itself.
	 */
	public static function free(): bool {
		return 0 === self::limit() || count( Sources::all() ) - count( self::paused( self::MANUAL ) ) < self::limit();
	}

	/**
	 * Whether the suppliers wait for the shop to pick the ones that work on a smaller plan.
	 */
	public static function over(): bool {
		return array() !== self::paused( self::PLAN );
	}

	/**
	 * Whether the choice of suppliers opens on its own: until the shop closes or saves it for this over-limit state.
	 */
	public static function prompt(): bool {
		return self::over() && get_option( self::PROMPTED ) !== self::over_state();
	}

	/**
	 * The shop closed or saved the choice for the over-limit state it sees now.
	 */
	public static function seen(): void {
		update_option( self::PROMPTED, self::over_state(), false );
	}

	private static function over_state(): string {
		return self::limit() . ':' . implode( ',', self::paused( self::PLAN ) );
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function pause( string $supplier, bool $paused ) {
		$body = Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier ) . '/pause', array( 'paused' => $paused ), 15 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		self::update( is_array( $body['connections'] ?? null ) ? $body['connections'] : array() );

		return true;
	}

	/**
	 * The suppliers that work after a downgrade, none up to the plan's slots. The others stay paused.
	 *
	 * @param list<string> $suppliers
	 * @return true|\WP_Error
	 */
	public static function keep( array $suppliers ) {
		$body = Hub_Client::request( 'POST', '/v1/site/keep', array( 'suppliers' => array_values( $suppliers ) ), 15 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		self::update( is_array( $body['connections'] ?? null ) ? $body['connections'] : array() );

		return true;
	}

	/**
	 * Removes the supplier from the server and the shop. Its products stay as they are or go to the trash.
	 *
	 * @return true|\WP_Error
	 */
	public static function remove( string $supplier, bool $trash ) {
		$body = Hub_Client::request( 'DELETE', '/v1/connections/' . rawurlencode( $supplier ), null, 15 );

		// Without its token the server already forgot the shop and every connection of it.
		if ( is_wp_error( $body ) && 'token' !== $body->get_error_code() ) {
			return $body;
		}

		$products = Sources::imported( $supplier );

		Sources::retire( $supplier );
		Import::stop( $supplier );
		Image_Copies::cancel( $supplier );
		Alerts::forget( $supplier );

		Log::add(
			'supplier.deleted',
			$supplier,
			$trash
				/* translators: %s: number of products */
				? sprintf( __( 'Proizvoda dobavljača: %s. Proizvodi samo ovog dobavljača idu u smeće.', 'connect-by-code' ), number_format_i18n( $products ) )
				/* translators: %s: number of products */
				: sprintf( __( 'Proizvoda dobavljača: %s. Proizvodi ostaju u trgovini kakvi su sada.', 'connect-by-code' ), number_format_i18n( $products ) )
		);

		if ( ! is_wp_error( $body ) ) {
			self::update( is_array( $body['connections'] ?? null ) ? $body['connections'] : array() );
		}

		Withdrawal::start( $supplier, $trash ? Withdrawal::TRASH : Withdrawal::KEEP );

		return true;
	}

	/**
	 * Everything the shop kept for a removed supplier, once its products are handled.
	 */
	public static function forget( string $supplier ): void {
		global $wpdb;

		$wpdb->delete( Schema::products(), array( 'supplier' => $supplier ) );
		$wpdb->delete( Schema::terms(), array( 'supplier' => $supplier ) );

		Margins::forget( $supplier );
		Import::forget( $supplier );
		Sources::forget( $supplier );

		$paused = License::paused();

		if ( isset( $paused[ $supplier ] ) ) {
			unset( $paused[ $supplier ] );
			License::save_paused( $paused );
		}
	}

	/**
	 * Takes the states from the server's list of connections, and pauses or resumes the suppliers that changed.
	 *
	 * @param array<int, mixed> $connections
	 */
	public static function update( array $connections ): void {
		$after = array();

		foreach ( $connections as $connection ) {
			$state = is_array( $connection ) ? (string) ( $connection['paused'] ?? '' ) : '';

			if ( in_array( $state, array( self::MANUAL, self::PLAN ), true ) ) {
				$after[ sanitize_key( (string) $connection['supplier'] ) ] = $state;
			}
		}

		ksort( $after );

		$before = License::paused();

		if ( $before === $after ) {
			return;
		}

		License::save_paused( $after );

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			$supplier = (string) $supplier;
			$was      = $before[ $supplier ] ?? '';
			$now      = $after[ $supplier ] ?? '';

			if ( '' === $now && '' !== $was ) {
				self::resumed( $supplier );
			} elseif ( '' !== $now && '' === $was ) {
				self::stopped( $supplier, $now );
			}
		}
	}

	private static function stopped( string $supplier, string $reason ): void {
		Import::stop( $supplier );
		Image_Copies::cancel( $supplier );
		Alerts::forget( $supplier );

		$why = self::MANUAL === $reason
			? __( 'Pauziran ručno.', 'connect-by-code' )
			/* translators: 1: plan name, 2: supplier slots */
			: sprintf( __( 'Plan %1$s dopušta %2$s dobavljača, pa svi čekaju tvoj odabir.', 'connect-by-code' ), ucfirst( License::plan() ), number_format_i18n( self::limit() ) );

		Log::add( 'supplier.paused', $supplier, $why . ' ' . self::products_note() );

		Withdrawal::start( $supplier, Withdrawal::PAUSE );
	}

	private static function resumed( string $supplier ): void {
		Log::add( 'supplier.resumed', $supplier, __( 'Dobavljač opet radi. Puni uvoz vraća proizvode.', 'connect-by-code' ) );

		Import::start( $supplier );
	}

	/**
	 * What happens to the products of a paused supplier, by the settings.
	 */
	public static function products_note(): string {
		switch ( Settings::get()['paused'] ) {
			case Settings::LEAVE:
				return __( 'Proizvodi ostaju kakvi jesu.', 'connect-by-code' );
			case Settings::DRAFT:
				return __( 'Proizvodi prelaze u skice.', 'connect-by-code' );
			case Settings::TRASH:
				return __( 'Proizvodi idu u smeće.', 'connect-by-code' );
		}

		return __( 'Proizvodi se označavaju da nisu na stanju.', 'connect-by-code' );
	}
}
