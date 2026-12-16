<?php
/**
 * The trigger keys this shop trusts (R12/R18), as connect.code.hr signs them with the license key beside
 * each license answer and each report answer (wake_keys). A key can so be added, rotated and revoked
 * without a plugin release, and nothing in the plugin names a production trigger key.
 *
 * A set is taken only when its signature holds (the license public key), it is for this host, it is fresh
 * (issued within License::FRESH) and it is not older than the one kept: a higher serial, or the same serial
 * issued later (a stale set replayed is refused). It counts for TTL after it was issued; without a newer
 * one the wake stops (503 off) and the shop runs on its own schedule. A bad set never touches the license.
 *
 * Signed text, fields in this order (cbc_wake_keys_message() of the site):
 *   cbc-wake-keys-v1 \n host \n issued_at \n serial \n kid:pk:nbf:naf;... (by kid) \n revoked kid,... (sorted)
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Wake;

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

final class Keys {

	public const OPTION = 'cbc_wake_keys';

	/** How long a set counts after it was issued: the license check is every 12 h, a report at least every 3 h. */
	public const TTL = 2 * DAY_IN_SECONDS;

	/** Most keys in one set. */
	private const MOST = 8;

	/**
	 * Takes a signed set from an answer of the site. Returns whether it was taken.
	 *
	 * @param mixed $raw
	 */
	public static function take( $raw, ?int $now = null ): bool {
		$now ??= time();
		$set   = self::parse( $raw );

		if ( null === $set || abs( $now - $set['issued_at'] ) > License::FRESH ) {
			return false;
		}

		$host = License::site_host();

		if ( ! License::signed( self::text( $host, $set ), $set['sig'] ) ) {
			return false;
		}

		$kept = self::kept();

		if ( null !== $kept && $kept['host'] === $host && ( $set['serial'] < $kept['serial'] || ( $set['serial'] === $kept['serial'] && $set['issued_at'] <= $kept['issued_at'] ) ) ) {
			return false;
		}

		unset( $set['sig'] );
		update_option( self::OPTION, array( 'host' => $host ) + $set, false );

		return true;
	}

	/**
	 * The keys that may sign a wake now: id => Ed25519 public key (base64).
	 *
	 * @return array<string, string>
	 */
	public static function current( ?int $now = null ): array {
		$now ??= time();
		$kept  = self::kept();

		if ( null === $kept || License::site_host() !== $kept['host'] || $now - $kept['issued_at'] > self::TTL || $kept['issued_at'] - $now > License::FRESH ) {
			return array();
		}

		$keys = array();

		foreach ( $kept['keys'] as $kid => $key ) {
			if ( ! in_array( $kid, $kept['revoked'], true ) && $key['nbf'] <= $now && ( 0 === $key['naf'] || $now < $key['naf'] ) ) {
				$keys[ $kid ] = $key['pk'];
			}
		}

		return $keys;
	}

	/** The serial of the kept set (0: none), for the technical report: how far a rotation reached. */
	public static function serial(): int {
		return null === self::kept() ? 0 : self::kept()['serial'];
	}

	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The signed text of a set for $host.
	 *
	 * @param array{issued_at: int, serial: int, keys: array<string, array{pk: string, nbf: int, naf: int}>, revoked: list<string>} $set
	 */
	public static function text( string $host, array $set ): string {
		$keys = $set['keys'];
		ksort( $keys, SORT_STRING );
		$revoked = $set['revoked'];
		sort( $revoked, SORT_STRING );
		$line = array();

		foreach ( $keys as $kid => $key ) {
			$line[] = $kid . ':' . $key['pk'] . ':' . $key['nbf'] . ':' . $key['naf'];
		}

		return implode( "\n", array( 'cbc-wake-keys-v1', $host, (string) $set['issued_at'], (string) $set['serial'], implode( ';', $line ), implode( ',', $revoked ) ) );
	}

	/**
	 * A set as the site sends it; null for anything else (an unknown version is ignored, the kept set stays).
	 *
	 * @param mixed $raw
	 * @return array{issued_at: int, serial: int, keys: array<string, array{pk: string, nbf: int, naf: int}>, revoked: list<string>, sig: string}|null
	 */
	private static function parse( $raw ): ?array {
		if ( ! is_array( $raw ) || 1 !== ( $raw['v'] ?? null ) || ! is_int( $raw['serial'] ?? null ) || ! is_int( $raw['issued_at'] ?? null ) || ! is_string( $raw['sig'] ?? null )
			|| ! is_array( $raw['keys'] ?? null ) || ! is_array( $raw['revoked'] ?? null ) || count( $raw['keys'] ) > self::MOST || $raw['serial'] < 1 ) {
			return null;
		}

		$keys = array();

		foreach ( $raw['keys'] as $key ) {
			$kid = is_array( $key ) ? ( $key['kid'] ?? null ) : null;
			$pk  = is_array( $key ) ? ( $key['pk'] ?? null ) : null;

			if ( ! is_string( $kid ) || ! preg_match( '/^[a-z0-9_-]{1,16}$/', $kid ) || isset( $keys[ $kid ] ) || ! is_string( $pk ) || 32 !== strlen( (string) base64_decode( $pk, true ) )
				|| ! is_int( $key['nbf'] ?? null ) || ! is_int( $key['naf'] ?? null ) || $key['nbf'] < 0 || $key['naf'] < 0 ) {
				return null;
			}

			$keys[ $kid ] = array(
				'pk'  => $pk,
				'nbf' => $key['nbf'],
				'naf' => $key['naf'],
			);
		}

		$revoked = array();

		foreach ( $raw['revoked'] as $kid ) {
			if ( ! is_string( $kid ) || ! preg_match( '/^[a-z0-9_-]{1,16}$/', $kid ) ) {
				return null;
			}

			$revoked[] = $kid;
		}

		return array(
			'issued_at' => $raw['issued_at'],
			'serial'    => $raw['serial'],
			'keys'      => $keys,
			'revoked'   => array_values( array_unique( $revoked ) ),
			'sig'       => $raw['sig'],
		);
	}

	/**
	 * @return array{host: string, issued_at: int, serial: int, keys: array<string, array{pk: string, nbf: int, naf: int}>, revoked: list<string>}|null
	 */
	private static function kept(): ?array {
		$kept = get_option( self::OPTION );

		return is_array( $kept ) && isset( $kept['host'], $kept['issued_at'], $kept['serial'], $kept['keys'], $kept['revoked'] ) ? $kept : null;
	}
}
