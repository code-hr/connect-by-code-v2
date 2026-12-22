<?php
/**
 * Calls to suppliers, with the hub's answers: status 0 and a cURL error number when no HTTP answer came.
 *
 * Through the WordPress HTTP API (wp_safe_remote_request): no private or local addresses, no redirects,
 * a size limit, and the shop's CA bundle. cURL options the suppliers need (client certificate, CA chain)
 * are set on the handle right before it runs.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Net {

	/** Redirects a photo may follow (each one a request of its own). */
	public const MAX_REDIRECTS = 3;

	/** HTTP statuses that send a photo elsewhere. */
	public const REDIRECTS = array( 301, 302, 303, 307, 308 );

	/** Largest answer kept in memory. */
	private const MAX_BODY = 64 * 1024 * 1024;

	/** How long the last request took, in ms, for the call gate's record. */
	private static int $took = -1;

	/**
	 * GET with extra cURL options (client certificates). Errno 0 means an HTTP answer arrived.
	 *
	 * @param array<int, mixed> $options
	 * @return array{status: int, body: string, errno: int, error: string}
	 */
	public static function get( string $url, array $options = array(), int $timeout = 60 ): array {
		$response = self::call( $url, $options, $timeout, min( 10, $timeout ), array( 'limit_response_size' => self::MAX_BODY ) );

		if ( is_wp_error( $response ) ) {
			return array( 'body' => '' ) + self::failed( $response );
		}

		self::answered( $response );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
			'errno'  => 0,
			'error'  => '',
		);
	}

	/**
	 * GET straight into a file, so large supplier lists never sit in memory.
	 * The file holds whatever arrived, also error pages; the caller decides what it means.
	 *
	 * @param array<int, mixed> $options
	 * @return array{status: int, errno: int, error: string, bytes: int, etag?: string, modified?: string, location?: string}
	 */
	public static function download( string $url, string $path, array $options = array(), int $timeout = 600 ): array {
		[ $options, $stop ] = self::watched( $path, $options );

		$response = self::call(
			$url,
			$options + array(
				CURLOPT_LOW_SPEED_LIMIT => 1,
				CURLOPT_LOW_SPEED_TIME  => 180,
			),
			$timeout,
			20,
			array(
				'stream'              => true,
				'filename'            => $path,
				'limit_response_size' => Size::MAX + 1,
			)
		);

		if ( is_file( $path ) ) {
			chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}

		clearstatcache( true, $path );
		$bytes  = is_file( $path ) ? (int) filesize( $path ) : 0;
		$failed = is_wp_error( $response ) ? self::failed( $response ) : null;

		if ( null === $failed ) {
			self::answered( $response );
		}

		self::stopped( $stop, $bytes );

		if ( null !== $failed ) {
			return array( 'bytes' => $bytes ) + $failed;
		}

		return array(
			'status'   => (int) wp_remote_retrieve_response_code( $response ),
			'errno'    => 0,
			'error'    => '',
			'bytes'    => $bytes,
			'etag'     => (string) wp_remote_retrieve_header( $response, 'etag' ),
			'modified' => (string) wp_remote_retrieve_header( $response, 'last-modified' ),
			'location' => (string) wp_remote_retrieve_header( $response, 'location' ),
		);
	}

	/**
	 * cURL's transfer progress callback option. PHP names CURLOPT_XFERINFOFUNCTION only from 8.2; before it,
	 * CURLOPT_PROGRESSFUNCTION takes the same arguments (as floats). The plugin runs on PHP 8.0.
	 */
	public static function progress(): int {
		return defined( 'CURLOPT_XFERINFOFUNCTION' ) ? (int) constant( 'CURLOPT_XFERINFOFUNCTION' ) : CURLOPT_PROGRESSFUNCTION;
	}

	/**
	 * Adds the size and free-disk watch to a file transfer; the caller's own progress callback still runs.
	 *
	 * @param array<int, mixed> $options
	 * @return array{0: array<int, mixed>, 1: \ArrayObject<int, Suppliers\Supplier_Error>}
	 */
	private static function watched( string $path, array $options ): array {
		$inner = $options[ self::progress() ] ?? null;
		$watch = Size::watch( $path );
		$stop  = new \ArrayObject();

		$options[ self::progress() ] = static function ( $curl, $total, $now, $up_total = 0, $up = 0 ) use ( $inner, $watch, $stop ): int {
			Worker::alive();

			if ( is_callable( $inner ) && 0 !== (int) $inner( $curl, $total, $now, $up_total, $up ) ) {
				return 1;
			}

			$error = $watch( (int) $total, (int) $now );

			if ( null === $error ) {
				return 0;
			}

			$stop[0] = $error;

			return 1;
		};

		return array( $options, $stop );
	}

	/**
	 * Throws the watch's error, or the size error when the file grew past the limit anyway.
	 *
	 * @param \ArrayObject<int, Suppliers\Supplier_Error> $stop
	 * @throws Suppliers\Supplier_Error
	 */
	private static function stopped( \ArrayObject $stop, int $bytes ): void {
		if ( isset( $stop[0] ) ) {
			throw $stop[0];
		}

		if ( $bytes > Size::MAX ) {
			throw Size::big();
		}
	}

	/**
	 * An ftp:// file straight into a file. The HTTP API speaks only HTTP, so this is cURL with the same
	 * limits: a public address only, pinned for the whole transfer, and the data connection to it as well.
	 *
	 * @param array<int, mixed> $options
	 * @return array{status: int, errno: int, error: string, bytes: int}
	 */
	public static function ftp( string $url, string $path, array $options = array(), int $timeout = 600 ): array {
		Calls::guard();

		if ( isset( self::$seam['ftp'] ) ) {
			$out = ( self::$seam['ftp'] )( $url, $options );
			file_put_contents( $path, (string) ( $out['body'] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			unset( $out['body'] );

			return $out + array( 'bytes' => (int) filesize( $path ) );
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?: ( 'ftps' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ? 990 : 21 ) );
		$ip   = self::address( $host );

		if ( '' === $ip ) {
			return array(
				'status' => 0,
				'errno'  => CURLE_COULDNT_RESOLVE_HOST,
				'error'  => 'Host is unknown or private.',
				'bytes'  => 0,
			);
		}

		[ $options, $stop ] = self::watched( $path, $options );

		$handle = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			throw new \RuntimeException( 'Cannot write ' . basename( $path ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		// phpcs:disable WordPress.WP.AlternativeFunctions -- FTP is outside the HTTP API.
		$curl = curl_init( $url );

		curl_setopt_array(
			$curl,
			array(
				CURLOPT_FILE              => $handle,
				CURLOPT_PROTOCOLS         => CURLPROTO_FTP | CURLPROTO_FTPS,
				CURLOPT_RESOLVE           => array( $host . ':' . $port . ':' . $ip ),
				CURLOPT_FTP_SKIP_PASV_IP  => true,
				CURLOPT_FOLLOWLOCATION    => false,
				CURLOPT_CONNECTTIMEOUT    => 20,
				CURLOPT_TIMEOUT           => $timeout,
				CURLOPT_LOW_SPEED_LIMIT   => 1,
				CURLOPT_LOW_SPEED_TIME    => 180,
				// PHP names CURLOPT_MAXFILESIZE_LARGE only from 8.2; the limit fits the older option's long.
				( defined( 'CURLOPT_MAXFILESIZE_LARGE' ) ? (int) constant( 'CURLOPT_MAXFILESIZE_LARGE' ) : CURLOPT_MAXFILESIZE ) => Size::MAX,
				CURLOPT_NOPROGRESS        => false,
			) + $options
		);

		curl_exec( $curl );

		$errno = curl_errno( $curl );
		$bytes = (int) curl_getinfo( $curl, CURLINFO_SIZE_DOWNLOAD_T );
		$out   = array(
			'status' => 0 === $errno ? (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) : 0,
			'errno'  => $errno,
			'error'  => 0 === $errno ? '' : curl_error( $curl ),
			'bytes'  => $bytes,
		);

		fclose( $handle );
		// phpcs:enable

		Calls::observe( $out['status'], $errno, '', $out['error'], (int) round( (float) curl_getinfo( $curl, CURLINFO_TOTAL_TIME ) * 1000 ) );

		self::stopped( $stop, CURLE_FILESIZE_EXCEEDED === $errno ? Size::MAX + 1 : $bytes );

		return $out;
	}

	/**
	 * @param array<int, mixed>    $options cURL options; CURLOPT_NOBODY asks for headers only.
	 * @param array<string, mixed> $args    More arguments for the HTTP API.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function call( string $url, array $options, int $timeout, int $connect, array $args ) {
		Calls::guard();

		$nobody  = ! empty( $options[ CURLOPT_NOBODY ] );
		$headers = array();

		foreach ( (array) ( $options[ CURLOPT_HTTPHEADER ] ?? array() ) as $line ) {
			[ $name, $value ] = array_map( 'trim', explode( ':', (string) $line, 2 ) + array( '', '' ) );
			$headers[ $name ] = $value;
		}

		unset( $options[ CURLOPT_NOBODY ], $options[ CURLOPT_HTTPHEADER ] );

		$options += array(
			CURLOPT_CONNECTTIMEOUT   => $connect,
			CURLOPT_ENCODING         => '',
			CURLOPT_NOPROGRESS       => false,
			self::progress()         => static function (): int {
				Worker::alive();

				return 0;
			},
		);

		$set = static function ( $handle ) use ( $options, $url ): void {
			// The address cURL connects to is the public one checked here, right before the connection: no
			// second lookup that a rebinding DNS could answer with a private address. Otherwise no protocol.
			$pin = self::pin( $url );

			if ( false === $pin ) {
				$options[ CURLOPT_PROTOCOLS ] = 0;
			} elseif ( '' !== $pin ) {
				$options[ CURLOPT_RESOLVE ] = array( $pin );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- the HTTP API has no certificate, progress or speed options.
			curl_setopt_array( $handle, $options );
		};

		// Suppliers serve on any port; the address is still refused when it is private or local.
		$port = static function ( $ports ) use ( $url ) {
			$ports[] = (int) wp_parse_url( $url, PHP_URL_PORT );

			return $ports;
		};

		if ( isset( self::$seam['sent'] ) ) {
			( self::$seam['sent'] )( $url, $options + array( CURLOPT_HTTPHEADER => array_map( static fn ( $k, $v ) => $k . ': ' . $v, array_keys( $headers ), $headers ) ) );
		}

		add_action( 'http_api_curl', $set );
		add_filter( 'http_allowed_safe_ports', $port );
		add_filter( 'http_request_host_is_external', array( self::class, 'dev_host' ), 10, 2 );

		$start = microtime( true );

		try {
			return wp_safe_remote_request(
				$url,
				$args + array(
					'method'      => $nobody ? 'HEAD' : 'GET',
					'headers'     => $headers,
					'timeout'     => $timeout,
					'redirection' => 0,
					'decompress'  => false,
					'user-agent'  => 'ConnectByCode/' . CBC_VERSION,
				)
				// Requests sets CURLOPT_CAINFO from this after http_api_curl, so a supplier's own CA (MSAN,
				// own supplier with a certificate) goes here, or WordPress's bundle replaces it.
				+ ( isset( $options[ CURLOPT_CAINFO ] ) ? array( 'sslcertificates' => (string) $options[ CURLOPT_CAINFO ] ) : array() )
			);
		} finally {
			self::$took = (int) round( ( microtime( true ) - $start ) * 1000 );
			remove_action( 'http_api_curl', $set );
			remove_filter( 'http_allowed_safe_ports', $port );
			remove_filter( 'http_request_host_is_external', array( self::class, 'dev_host' ), 10 );
		}
	}

	/**
	 * CURLOPT_RESOLVE entry for an http(s) address: '' when nothing is pinned (an IP, the developer's own
	 * host), false when the host does not resolve to a public address.
	 *
	 * @return string|false
	 */
	private static function pin( string $url ) {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );

		if ( '' === $host || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) || self::dev_host( false, $host ) ) {
			return '';
		}

		$ip = (string) ( array_values( array_filter( self::ips( $host ), array( self::class, 'public_ip' ) ) )[0] ?? '' );

		if ( '' === $ip ) {
			return false;
		}

		$port = (int) ( $parts['port'] ?? ( 'http' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 80 : 443 ) );

		return $host . ':' . $port . ':' . ( str_contains( $ip, ':' ) ? '[' . $ip . ']' : $ip );
	}

	/**
	 * Where a photo's redirect leads, '' when it may not be followed: only https on port 443, no login in
	 * the address, and a host whose every IPv4 and IPv6 address is public (a name that also points inside
	 * is refused, so a rebinding answer cannot pick the private one). The connection is then pinned to
	 * the checked address (pin()). Nothing is sent here.
	 */
	public static function redirect( string $from, string $location ): string {
		$url   = self::absolute( $from, $location );
		$parts = (array) wp_parse_url( $url );

		if ( '' === $url || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return '';
		}

		return self::reachable( $url ) ? $url : '';
	}

	/**
	 * Where a source file's redirect leads, '' when it may not be followed: http or https but never from
	 * https back to http, the scheme's own port (or the same server's port), no login in the address, and a
	 * public host as for photos. Nothing is sent here.
	 */
	public static function hop( string $from, string $location ): string {
		$url  = self::absolute( $from, $location );
		$to   = (array) wp_parse_url( $url );
		$was  = (array) wp_parse_url( $from );
		$kind = strtolower( (string) ( $to['scheme'] ?? '' ) );

		if ( '' === $url || ! in_array( $kind, array( 'http', 'https' ), true ) || ( 'https' === strtolower( (string) ( $was['scheme'] ?? '' ) ) && 'http' === $kind ) ) {
			return '';
		}

		$same = strtolower( (string) ( $to['host'] ?? '' ) ) === strtolower( (string) ( $was['host'] ?? '' ) );

		if ( isset( $to['port'] ) && ( 'https' === $kind ? 443 : 80 ) !== (int) $to['port'] && ! ( $same && (int) $to['port'] === (int) ( $was['port'] ?? 0 ) ) ) {
			return '';
		}

		return self::reachable( $url ) ? $url : '';
	}

	/**
	 * A redirect's target as an absolute address without its fragment, '' when it is unusable: empty, too
	 * long, with control characters or a backslash, or with a login in it.
	 */
	private static function absolute( string $from, string $location ): string {
		$location = trim( $location );

		if ( '' === $location || strlen( $location ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $location ) ) {
			return '';
		}

		$url   = (string) preg_replace( '/#.*$/s', '', \WP_Http::make_absolute_url( $location, $from ) );
		$parts = wp_parse_url( $url );

		return is_array( $parts ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ? $url : '';
	}

	/**
	 * Whether an address's host may be reached: a plain name or address (numeric forms a resolver reads as
	 * an address, such as 2130706433, 0x7f000001 or 0177.1, only as dotted IPv4) whose every address is public.
	 */
	private static function reachable( string $url ): bool {
		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );

		if ( '' === $host || ! preg_match( '/^[a-z0-9.:-]+$/', $host ) || ( preg_match( '/^(0x[0-9a-f]*|\d+)(\.(0x[0-9a-f]*|\d+))*\.?$/', $host ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) ) {
			return false;
		}

		if ( self::dev_host( false, $host ) ) {
			return true;
		}

		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : self::ips( $host );

		return array() !== $ips && count( $ips ) === count( array_filter( $ips, array( self::class, 'public_ip' ) ) );
	}

	/**
	 * Same scheme, host and port: a redirect that stays with the server the credentials were made for.
	 */
	public static function same_origin( string $a, string $b ): bool {
		$origin = static function ( string $url ): string {
			$parts  = wp_parse_url( $url );
			$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

			return $scheme . '://' . strtolower( (string) ( $parts['host'] ?? '' ) ) . ':' . (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		};

		return $origin( $a ) === $origin( $b );
	}

	/**
	 * Test seams for tests without network, empty in use: 'resolve' (host => list of addresses instead of
	 * DNS), 'sent' (sees each request's URL and cURL options before the HTTP API runs it) and 'ftp' (answers
	 * an FTP transfer from its URL and cURL options: status, errno, error, body; nothing is sent).
	 *
	 * @var array{resolve?: callable, sent?: callable, ftp?: callable}
	 */
	public static $seam = array();

	/**
	 * Every IPv4 and IPv6 address of a host name.
	 *
	 * @return list<string>
	 */
	private static function ips( string $host ): array {
		if ( isset( self::$seam['resolve'] ) ) {
			return array_values( array_map( 'strval', (array) ( self::$seam['resolve'] )( $host ) ) );
		}

		$ips = (array) gethostbynamel( $host );

		foreach ( function_exists( 'dns_get_record' ) ? (array) @dns_get_record( $host, DNS_AAAA ) : array() as $record ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is no address.
			$ips[] = (string) ( $record['ipv6'] ?? '' );
		}

		return array_values( array_unique( array_filter( array_map( 'strval', $ips ) ) ) );
	}

	/**
	 * A public IPv4 or IPv6 address: not private, loopback, link-local, shared (CGNAT), multicast,
	 * documentation or reserved, and an IPv6 form of an IPv4 address (mapped, NAT64, 6to4) only when that
	 * IPv4 address is public.
	 */
	public static function public_ip( string $ip ): bool {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not an address is false.

		if ( false === $bin ) {
			return false;
		}

		$in = static function ( string $cidr ) use ( $bin ): bool {
			[ $net, $bits ] = explode( '/', $cidr );
			$net            = (string) inet_pton( $net );

			if ( strlen( $net ) !== strlen( $bin ) ) {
				return false;
			}

			$bytes = intdiv( (int) $bits, 8 );
			$rest  = (int) $bits % 8;

			return substr( $bin, 0, $bytes ) === substr( $net, 0, $bytes ) && ( 0 === $rest || ( ord( $bin[ $bytes ] ) >> ( 8 - $rest ) ) === ( ord( $net[ $bytes ] ) >> ( 8 - $rest ) ) );
		};

		if ( 4 === strlen( $bin ) ) {
			foreach ( array( '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3' ) as $cidr ) {
				if ( $in( $cidr ) ) {
					return false;
				}
			}

			return true;
		}

		foreach ( array( '::ffff:0:0/96' => 12, '64:ff9b::/96' => 12, '2002::/16' => 2 ) as $cidr => $at ) {
			if ( $in( $cidr ) ) {
				return self::public_ip( (string) inet_ntop( substr( $bin, $at, 4 ) ) );
			}
		}

		foreach ( array( '::/128', '::1/128', '::/96', '100::/64', '2001::/23', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8' ) as $cidr ) {
			if ( $in( $cidr ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The public address of a host for FTP and SFTP, '' when it is unknown or in a private network.
	 */
	public static function address( string $host ): string {
		$dev = self::dev_host( false, $host );
		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : (array) gethostbynamel( $host );

		foreach ( array_filter( $ips ) as $ip ) {
			if ( $dev || filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return $ip;
			}
		}

		return '';
	}

	/**
	 * The SHA256 fingerprint of an SSH server key ("ssh-ed25519 AAAA…"), as OpenSSH shows it; '' for none.
	 */
	public static function fingerprint( string $key ): string {
		$blob = base64_decode( (string) ( explode( ' ', $key )[1] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		return $blob ? 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $blob, true ) ), '=' ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * The developer's own .local sites: only on a local or development install (WP_ENVIRONMENT_TYPE), never
	 * on staging, which is often a real server next to internal services.
	 *
	 * @param bool   $external Whether WordPress considers the host external.
	 * @param string $host     Host name.
	 */
	public static function dev_host( $external, $host ) {
		return $external || ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) && preg_match( '/(^localhost|\.local)$/i', (string) $host ) );
	}

	/**
	 * A call without an HTTP answer, as cURL reported it.
	 *
	 * @return array{status: int, errno: int, error: string}
	 */
	private static function failed( \WP_Error $error ): array {
		$message = $error->get_error_message();
		$errno   = preg_match( '/cURL error (\d+)/', $message, $match ) ? (int) $match[1] : CURLE_COULDNT_CONNECT;

		Calls::observe( 0, $errno, '', $message, self::$took );

		return array(
			'status' => 0,
			'errno'  => $errno,
			'error'  => $message,
		);
	}

	/**
	 * Tells the call gate the status and any Retry-After of an HTTP answer.
	 *
	 * @param array<string, mixed> $response
	 */
	private static function answered( array $response ): void {
		Calls::observe( (int) wp_remote_retrieve_response_code( $response ), 0, (string) wp_remote_retrieve_header( $response, 'retry-after' ), '', self::$took );
	}
}
