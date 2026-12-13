<?php
/**
 * Stores profiles, their variable values (always encrypted) and each supplier's fetch state.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Profile;

use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\License\License;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Profiles {

	private const PROFILES = 'cbc_profiles';
	private const VARS     = 'cbc_profile_vars';
	private const STATE    = 'cbc_state_';

	/**
	 * @return array<string, array> Profile data by id.
	 */
	public static function all(): array {
		$profiles = get_option( self::PROFILES, array() );

		return is_array( $profiles ) ? $profiles : array();
	}

	public static function get( string $id ): ?Profile {
		$data = self::all()[ $id ] ?? null;

		if ( ! is_array( $data ) ) {
			return null;
		}

		return Profile::from_array( $data, self::values( $id ) );
	}

	/**
	 * Validates and stores a profile. Variable values not given keep their stored value.
	 *
	 * @param array $data   Profile JSON, decoded.
	 * @param array $values Variable values by name.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 */
	public static function save( array $data, array $values = array() ): Profile {
		$stored = self::values( (string) ( $data['id'] ?? '' ) );

		$profile = Profile::from_array( $data, array_merge( $stored, $values ) );
		$values  = array_intersect_key( array_merge( $stored, $values ), $profile->vars );

		$profiles                 = self::all();
		$profiles[ $profile->id ] = array_merge( $data, array( 'id' => $profile->id ) );

		$vars                 = get_option( self::VARS, array() );
		$vars                 = is_array( $vars ) ? $vars : array();
		$vars[ $profile->id ] = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );

		update_option( self::PROFILES, $profiles, false );
		update_option( self::VARS, $vars, false );

		return self::get( $profile->id ) ?? $profile;
	}

	/** The own supplier's logo (an attachment id; 0 removes it), alone: nothing else of the profile changes and nothing is fetched. */
	public static function logo( string $id, int $attachment ): void {
		$profiles = self::all();

		if ( ! isset( $profiles[ $id ] ) ) {
			return;
		}

		if ( $attachment ) {
			$profiles[ $id ]['logo'] = $attachment;
		} else {
			unset( $profiles[ $id ]['logo'] );
		}

		update_option( self::PROFILES, $profiles, false );
	}

	public static function delete( string $id ): void {
		array_map( array( Certs::class, 'delete' ), self::values( $id ) );

		$profiles = self::all();
		$vars     = get_option( self::VARS, array() );

		unset( $profiles[ $id ] );

		if ( is_array( $vars ) ) {
			unset( $vars[ $id ] );
			update_option( self::VARS, $vars, false );
		}

		update_option( self::PROFILES, $profiles, false );
		delete_option( self::STATE . $id );
		Rules::delete( $id );
		Scheduler::forget( $id );
		Lock::forget( $id );
		Alerts::forget( $id );
	}

	/**
	 * Supplier state: run counters and, per source, the last fetch, validators and record counts.
	 */
	public static function state( string $id ): array {
		$state = get_option( self::STATE . $id, array() );

		return array_merge(
			array(
				'run'      => 0,
				'good_run' => 0,
				'sources'  => array(),
			),
			is_array( $state ) ? $state : array()
		);
	}

	public static function save_state( string $id, array $state ): void {
		update_option( self::STATE . $id, $state, false );
	}

	/**
	 * Why the supplier may not be applied now, or an empty string. Applier and Offers ask it: a supplier
	 * that may not be applied takes no part in choosing the winner.
	 */
	public static function refuse( Profile $profile ): string {
		$state = self::state( $profile->id );

		foreach ( $state['sources'] as $id => $source ) {
			if ( ! empty( $source['blocked'] ) ) {
				/* translators: 1: source id, 2: reason */
				return sprintf( __( 'Izvor %1$s je blokiran (%2$s). Katalog se ne mijenja dok sljedeći dohvat ne uspije.', 'connect-by-code' ), $id, $source['blocked'] );
			}
		}

		if ( (int) $state['good_run'] < 1 && $profile->catalog_sources() ) {
			return __( 'Dobavljač još nema uspješan dohvat kataloga (wp cbc fetch).', 'connect-by-code' );
		}

		$license = self::licensed( $profile );

		return '' !== $license ? $license : self::currency( $profile );
	}

	/**
	 * A source is blocked or the catalog was never fetched: temporary, so its products stay as they are.
	 */
	public static function blocked( Profile $profile ): bool {
		$state = self::state( $profile->id );

		return (bool) array_filter( array_column( $state['sources'], 'blocked' ) ) || ( (int) $state['good_run'] < 1 && $profile->catalog_sources() );
	}

	/**
	 * Why the shop may not add a supplier now, or ''. A development copy needs no license (Offers::dev()).
	 */
	public static function can_add(): string {
		if ( ! License::is_active() ) {
			return Offers::dev() ? '' : __( 'Za dodavanje dobavljača aktiviraj licencu.', 'connect-by-code' );
		}

		if ( count( self::all() ) >= License::suppliers_limit() ) {
			/* translators: %d: number of suppliers */
			return sprintf( __( 'Plan licence dopušta %d dobavljača i svi su dodani. Za novog obriši jednog od postojećih ili prijeđi na veći plan.', 'connect-by-code' ), License::suppliers_limit() );
		}

		return '';
	}

	/**
	 * Why the license does not cover this supplier, or ''. A development copy needs no license
	 * (Offers::dev()); the plan's supplier limit counts in the order suppliers were added.
	 */
	public static function licensed( Profile $profile ): string {
		if ( ! License::is_active() ) {
			return Offers::dev() ? '' : __( 'Licenca nije aktivna.', 'connect-by-code' );
		}

		$position = array_search( $profile->id, array_keys( self::all() ), true );

		if ( false === $position || $position >= License::suppliers_limit() ) {
			/* translators: %d: number of suppliers */
			return sprintf( __( 'Plan licence dopušta %d dobavljača; ovaj je izvan ograničenja.', 'connect-by-code' ), License::suppliers_limit() );
		}

		return '';
	}

	/**
	 * Prices are never converted: a supplier in another currency than the shop's is not applied.
	 */
	public static function currency( Profile $profile ): string {
		$shop = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';

		if ( '' === $profile->currency || $profile->currency === $shop ) {
			return '';
		}

		/* translators: 1: supplier currency, 2: shop currency */
		return sprintf( __( 'Dobavljač ima cijene u valuti %1$s, a trgovina u %2$s. Cijene se ne preračunavaju.', 'connect-by-code' ), $profile->currency, $shop );
	}

	/** @return string[] Certificate files the profiles use. */
	public static function certificates(): array {
		$used = array();

		foreach ( array_keys( self::all() ) as $id ) {
			$used = array_merge( $used, array_filter( self::values( $id ), array( Certs::class, 'is_name' ) ) );
		}

		return array_values( $used );
	}

	/** @return array<string, string> The supplier's variable values, decrypted. Never print a secret one. */
	public static function values( string $id ): array {
		$vars = get_option( self::VARS, array() );

		return array_map( static fn( $v ) => Crypto::decrypt( (string) $v ), is_array( $vars[ $id ] ?? null ) ? $vars[ $id ] : array() );
	}
}
