<?php
/**
 * Checks a supplier address before connect and pins cURL to that address.
 * A public name that points at a private network is refused, including in local tests.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Fetch;

defined( 'ABSPATH' ) || exit;

class Pin {

	/**
	 * @param list<string>|null $ips
	 * @return list<string>
	 */
	public static function resolve( string $host, ?array $ips = null ): array {
		$host = strtolower( trim( $host ) );
		$ips  = $ips ?? self::addresses( $host );
		self::vet( $host, $ips );

		return $ips;
	}

	/**
	 * @return list<string>
	 */
	public static function addresses( string $host ): array {
		$host = strtolower( trim( $host ) );

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		$mapped = self::mapped( $host );

		if ( null !== $mapped ) {
			return $mapped;
		}

		$found = array();
		$set   = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A + DNS_AAAA ) : false;

		foreach ( is_array( $set ) ? $set : array() as $row ) {
			$ip = (string) ( $row['ip'] ?? $row['ipv6'] ?? '' );

			if ( '' !== $ip ) {
				$found[] = $ip;
			}
		}

		if ( array() === $found ) {
			$one = gethostbyname( $host );

			if ( $one !== $host ) {
				$found[] = $one;
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * @param list<string> $ips
	 */
	public static function vet( string $host, array $ips ): void {
		if ( array() === $ips ) {
			throw new \RuntimeException( 'target' );
		}

		$literal = false !== filter_var( $host, FILTER_VALIDATE_IP );

		foreach ( $ips as $ip ) {
			if ( ! self::allowed( (string) $ip, $literal ) ) {
				throw new \RuntimeException( 'target' );
			}
		}
	}

	/**
	 * @return list<string>
	 */
	public static function curl( string $url ): array {
		$host   = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		$port   = (int) ( parse_url( $url, PHP_URL_PORT ) ?: ( 'https' === $scheme ? 443 : ( 'ftp' === $scheme ? 21 : 80 ) ) );
		$ips    = self::resolve( $host );

		return array( $host . ':' . $port . ':' . $ips[0] );
	}

	private static function allowed( string $ip, bool $literal ): bool {
		$test = '1' === getenv( 'CBC_FETCH_TEST' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE;

		if ( $test && in_array( $ip, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * @return list<string>|null
	 */
	private static function mapped( string $host ): ?array {
		$test = '1' === getenv( 'CBC_FETCH_TEST' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE;
		$raw  = getenv( 'CBC_FETCH_DNS' );

		if ( ! $test || ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		$map = json_decode( $raw, true );

		if ( ! is_array( $map ) || ! is_array( $map[ $host ] ?? null ) ) {
			return null;
		}

		return array_values( array_map( 'strval', $map[ $host ] ) );
	}
}
