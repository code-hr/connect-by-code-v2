<?php
/**
 * Where the trigger may send a wake: only the registered host of an installation, only HTTPS on port 443,
 * only the fixed wake route, only to a public address that the connection is pinned to (no second DNS
 * lookup between the check and the request, so DNS rebinding cannot point it elsewhere). Loopback, private,
 * reserved, link-local, CGNAT, multicast, metadata and IPv4-mapped addresses are refused, as are IP literals,
 * local names and redirects (never followed). A test map (host => 127.0.0.1:port) exists only when the
 * caller builds the guard for an isolated test.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

final class Guard {

	/** @var callable(string): list<string> */
	private $resolve;

	/**
	 * @param callable(string): list<string>|null $resolve Host to addresses; default: the system resolver.
	 * @param array<string, string>                $test    Only in an isolated test: host => "127.0.0.1:port" (plain HTTP).
	 */
	public function __construct( ?callable $resolve = null, private array $test = array() ) {
		$this->resolve = $resolve ?? array( self::class, 'lookup' );
	}

	/**
	 * The request target for an installation, or a reason it may not be called.
	 *
	 * @return array{url: string, pin: string}|string
	 */
	public function target( string $host, string $path, string $route ): array|string {
		if ( ! self::host_ok( $host ) ) {
			return 'host';
		}

		if ( ! self::path_ok( $path ) ) {
			return 'path';
		}

		$tail = 'plain' === $route ? '/?rest_route=/cbc/v1/wake' : '/wp-json/cbc/v1/wake';

		if ( isset( $this->test[ $host ] ) ) {
			[ $ip, $port ] = explode( ':', $this->test[ $host ] );

			return '127.0.0.1' === $ip ? array(
				'url' => 'http://' . $host . ':' . (int) $port . $path . $tail,
				'pin' => $host . ':' . (int) $port . ':127.0.0.1',
			) : 'address';
		}

		$addresses = ( $this->resolve )( $host );

		if ( array() === $addresses ) {
			return 'dns';
		}

		foreach ( $addresses as $ip ) {
			if ( ! self::public_ip( $ip ) ) {
				return 'address';
			}
		}

		$ip = $addresses[0];

		return array(
			'url' => 'https://' . $host . $path . $tail,
			'pin' => $host . ':443:' . ( str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip ),
		);
	}

	/** A WordPress folder under the host: up to five plain segments, no dot segments. */
	public static function path_ok( string $path ): bool {
		return '' === $path || ( (bool) preg_match( '#^(/[A-Za-z0-9._~-]{1,40}){1,5}$#', $path ) && ! preg_match( '#/\.\.?(/|$)#', $path ) );
	}

	/** A public DNS name: letters, digits and hyphens, at least two labels, not a local or special name, not an IP. */
	public static function host_ok( string $host ): bool {
		if ( strlen( $host ) > 190 || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		if ( ! preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $host ) ) {
			return false;
		}

		return ! preg_match( '/(^|\.)(localhost|local|localdomain|internal|intranet|lan|home|corp|test|example|invalid|onion|arpa)$/', $host );
	}

	/** Whether an address is publicly routable (IPv4 or IPv6). */
	public static function public_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$bin = (string) inet_pton( $ip );

		if ( 4 === strlen( $bin ) ) {
			$n = unpack( 'N', $bin )[1];

			foreach ( array( array( '0.0.0.0', 8 ), array( '100.64.0.0', 10 ), array( '127.0.0.0', 8 ), array( '169.254.0.0', 16 ), array( '192.0.0.0', 24 ), array( '192.0.2.0', 24 ), array( '198.18.0.0', 15 ), array( '198.51.100.0', 24 ), array( '203.0.113.0', 24 ), array( '224.0.0.0', 3 ) ) as [ $net, $bits ] ) {
				$mask = -1 << ( 32 - $bits ) & 0xFFFFFFFF;

				if ( ( $n & $mask ) === ( unpack( 'N', (string) inet_pton( $net ) )[1] & $mask ) ) {
					return false;
				}
			}

			return true;
		}

		// IPv6: only global unicast 2000::/3, without NAT64, documentation, 6to4 and Teredo prefixes.
		$first = ord( $bin[0] );

		if ( ( $first & 0xE0 ) !== 0x20 ) {
			return false;
		}

		foreach ( array( '2001:db8::', '2002::', '2001::', '64:ff9b::' ) as $net ) {
			$prefix = (string) inet_pton( $net );
			$len    = '2001::' === $net ? 4 : ( '2002::' === $net ? 2 : 4 );

			if ( substr( $bin, 0, $len ) === substr( $prefix, 0, $len ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return list<string>
	 */
	public static function lookup( string $host ): array {
		$found = array();

		foreach ( (array) @dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$found[] = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
		}

		return array_values( array_filter( $found ) );
	}
}
