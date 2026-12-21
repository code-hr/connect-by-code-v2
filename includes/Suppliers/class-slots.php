<?php
/**
 * Which saved suppliers work on the shop's plan. The server decides; the shop keeps its last answer.
 *
 * A supplier pauses when the shop pauses it. When the shop has more suppliers than a smaller plan allows,
 * all of them pause until the shop picks the ones that work; the others stay paused by the shop.
 *
 * The shop's own pause (2.1.3) only stops writes into WooCommerce: its products, offers, prices, stock and
 * statuses stay exactly as they are, while its catalog keeps being prepared locally. A pause by the plan
 * also leaves its products as the settings ask. Once it works again, one import brings the supplier's data.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Import\Config;

use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Repricer;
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

	/**
	 * Whether the supplier writes into the shop: not paused, and its mapping does not wait for stock to be
	 * mapped again (Feed::remap(), 2.1.7). That wait stops writes as the shop's pause does and is no pause:
	 * its offers still count, nothing is hidden and the plan's slots stay as they are.
	 */
	public static function active( string $supplier ): bool {
		return '' === self::state( $supplier ) && ! Feed::remap( $supplier );
	}

	/**
	 * Saved suppliers that write nothing into the shop now (active() false).
	 *
	 * @return list<string>
	 */
	public static function halted(): array {
		return array_values( array_filter( array_map( 'strval', array_keys( Sources::all() ) ), static fn ( string $supplier ): bool => ! self::active( $supplier ) ) );
	}

	/**
	 * Whether the supplier's offers still count for its products: the shop's pause freezes them as they
	 * are (the winner does not change by the pause), only a plan pause takes them out.
	 */
	public static function counts( string $supplier ): bool {
		return self::PLAN !== self::state( $supplier );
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
		return License::suppliers_limit() ?? 0;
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
	 * Connections that are not a saved supplier in the shop: still connecting, failed (these take no plan
	 * slot, Hub\Slots::holds()) or connected and never configured. Shown to finish or remove them.
	 *
	 * @return list<array{id: string, label: string, added: int, state: string}>
	 */
	public static function loose(): array {
		$body = Hub_Client::request( 'GET', '/v1/site', null, 10 );

		if ( is_wp_error( $body ) || ! is_array( $body['connections'] ?? null ) ) {
			return array();
		}

		$saved = Sources::all();
		$rows  = array();

		foreach ( $body['connections'] as $connection ) {
			if ( ! is_array( $connection ) ) {
				continue;
			}

			$id = sanitize_key( (string) ( $connection['supplier'] ?? '' ) );

			if ( '' === $id || isset( $saved[ $id ] ) ) {
				continue;
			}

			$configured = (int) ( $connection['configured_at'] ?? 0 );
			$status     = (string) ( $connection['status'] ?? '' );
			$paused     = (string) ( $connection['paused'] ?? '' );

			if ( self::MANUAL === $paused || $configured > 0 ) {
				continue;
			}

			$label = trim( (string) ( $connection['label'] ?? '' ) );

			if ( '' === $label ) {
				$names = array(
					'also'      => 'ALSO',
					'msan'      => 'MSAN',
					'asbis'     => 'ASBIS',
					'microline' => 'Microline',
				);
				$label = $names[ $id ] ?? ( Custom::is( $id ) ? __( 'Prilagođeno povezivanje', 'connect-by-code' ) : $id );
			}

			$rows[] = array(
				'id'    => $id,
				'label' => $label,
				'added' => (int) ( $connection['created_at'] ?? 0 ),
				'state' => in_array( $status, array( 'checking', 'failed' ), true ) ? $status : 'connected',
			);
		}

		return $rows;
	}

	/**
	 * A failed connection that was never saved is checked again with the credentials it has. The check
	 * waits for the supplier's interval like any call (Calls::run()); refused secrets stay refused.
	 *
	 * @return true|\WP_Error
	 */
	public static function retry( string $supplier ) {
		if ( null !== Sources::get( $supplier ) ) {
			return new \WP_Error( 'supplier', __( 'Spremljenog dobavljača uređuješ u njegovim postavkama.', 'connect-by-code' ) );
		}

		if ( ! \ConnectByCode\Hub\Connections::retry( $supplier ) ) {
			return new \WP_Error( 'state', __( 'Veza se ne može ponovno provjeriti: nije neuspjela ili više ne postoji.', 'connect-by-code' ) );
		}

		return true;
	}

	/**
	 * Drops a connection that was never saved as a supplier. The plan slot frees at once.
	 *
	 * @return true|\WP_Error
	 */
	public static function release( string $supplier ) {
		if ( null !== Sources::get( $supplier ) ) {
			return new \WP_Error( 'supplier', __( 'Spremljenog dobavljača briše se u njegovim postavkama.', 'connect-by-code' ) );
		}

		$body = Hub_Client::request( 'DELETE', '/v1/connections/' . rawurlencode( $supplier ), null, 15 );

		if ( is_wp_error( $body ) && 'token' !== $body->get_error_code() ) {
			return $body;
		}

		if ( ! is_wp_error( $body ) ) {
			self::update( is_array( $body['connections'] ?? null ) ? $body['connections'] : array() );
		}

		Log::add( 'supplier.deleted', $supplier, __( 'Nedovršena veza je odvezana. Mjesto na planu je slobodno.', 'connect-by-code' ) );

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
		\ConnectByCode\Migration\First_Sync::drop( $supplier );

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

		// A job writing for a supplier that was just paused stops at its next product or photo (2.1.4), not
		// only at the end of its step: they check this revision before each write.
		Config::bump();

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
		Alerts::forget( $supplier );

		if ( self::MANUAL === $reason ) {
			Log::add( 'supplier.paused', $supplier, __( 'Pauziran ručno.', 'connect-by-code' ) . ' ' . self::products_note( $reason ) );

			return;
		}

		/* translators: 1: plan name, 2: supplier slots */
		$why = sprintf( __( 'Plan %1$s dopušta %2$s dobavljača, pa svi čekaju tvoj odabir.', 'connect-by-code' ), ucfirst( License::plan() ), number_format_i18n( self::limit() ) );

		Log::add( 'supplier.paused', $supplier, $why . ' ' . self::products_note( $reason ) );

		Withdrawal::start( $supplier, Withdrawal::PAUSE );
	}

	/**
	 * Resumed: one import brings what the local catalog prepared meanwhile. Until the catalog is ready the
	 * import waits for it with the real reason (Import::trouble()), never for nothing.
	 */
	private static function resumed( string $supplier ): void {
		Log::add( 'supplier.resumed', $supplier, __( 'Dobavljač opet radi. Uvoz upisuje pripremljeni katalog.', 'connect-by-code' ) );

		Import::start( $supplier );
		Repricer::resume( $supplier );
	}

	/**
	 * What happens to the products of a paused supplier: the shop's pause leaves them as they are, a plan
	 * pause as the settings ask.
	 */
	public static function products_note( string $reason = self::PLAN ): string {
		if ( self::MANUAL === $reason ) {
			return __( 'Proizvodi u trgovini ostaju kakvi jesu, a katalog dobavljača se i dalje priprema.', 'connect-by-code' );
		}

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
