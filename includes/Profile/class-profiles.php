<?php
/**
 * Stores profiles, their variable values (always encrypted) and each supplier's fetch state.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Profile;

use ConnectByCode\Import\Rules;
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

		$values = array();

		foreach ( self::stored_vars( $id ) as $name => $encrypted ) {
			$values[ $name ] = Crypto::decrypt( (string) $encrypted );
		}

		return Profile::from_array( $data, $values );
	}

	/**
	 * Validates and stores a profile. Variable values not given keep their stored value.
	 *
	 * @param array $data   Profile JSON, decoded.
	 * @param array $values Variable values by name.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 */
	public static function save( array $data, array $values = array() ): Profile {
		$stored = array();

		foreach ( self::stored_vars( (string) ( $data['id'] ?? '' ) ) as $name => $encrypted ) {
			$stored[ $name ] = Crypto::decrypt( (string) $encrypted );
		}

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

	public static function delete( string $id ): void {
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

	private static function stored_vars( string $id ): array {
		$vars = get_option( self::VARS, array() );

		return is_array( $vars[ $id ] ?? null ) ? $vars[ $id ] : array();
	}
}
