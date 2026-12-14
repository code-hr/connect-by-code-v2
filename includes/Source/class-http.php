<?php
/**
 * HTTP(S) transport. Credentials go in the URL (query parameters, token) through profile variables,
 * or in a Basic auth header. The response streams straight into a temporary file.
 *
 * A download that broke off goes on from its last byte when that is safe: as soon as its body
 * starts, its size (Content-Length) and Last-Modified are noted next to the file (part()); the next
 * attempt asks only for the rest (Range) and only of that very version (If-Range), and takes the
 * answer only as 206 with the Content-Range and total it expects. Anything else (a server without
 * ranges, a changed feed, no Last-Modified or size) is a whole new download, never two versions
 * joined. The rest of a 206 answer that breaks off again is kept as well.
 *
 * SSRF: wp_safe_remote_get() refuses private and reserved addresses and unusual ports, on every
 * redirect too. Only outside production may a .local or localhost host be reached.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Http implements Source_Interface {

	/** Hard limit for one response, so a broken server cannot fill the disk: a larger one fails. */
	public const MAX_BYTES = 1024 * 1024 * 1024;

	/** Hard limit for one transfer, however steadily data arrives. */
	public const MAX_SECONDS = 3600;

	/**
	 * @param array $state Validators of the last fetch; into: the file to download into (it may
	 *                     hold the part of an earlier attempt to go on from).
	 */
	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$url = $profile->expand( $source['url'], true );

		return self::get(
			$url,
			array(
				'timeout'  => (int) $source['timeout'],
				'auth'     => $this->auth( $source['auth'], $profile ),
				'headers'  => self::extra( (array) ( $source['auth'] ?? array() ), $profile ),
				'etag'     => (string) ( $state['etag'] ?? '' ),
				'modified' => (string) ( $state['modified'] ?? '' ),
				'into'     => (string) ( $state['into'] ?? '' ),
			)
		);
	}

	/**
	 * @param string $url  Full URL, variables already expanded.
	 * @param array  $args timeout (seconds without any data before the transfer fails: a whole feed
	 *                     may take long, a stalled one does not), auth (header value), etag, modified,
	 *                     cert (client certificate: file of a PKCS#12 bundle and its pass), ca (CA file
	 *                     to verify the server with, instead of the public set), into (the file).
	 */
	public static function get( string $url, array $args = array() ): Fetched {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return Fetched::refused( __( 'URL mora počinjati s http:// ili https://.', 'connect-by-code' ) );
		}

		// wp_tempnam() lives in wp-admin: a background task (WP-Cron, Action Scheduler) has not loaded it.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = '' !== (string) ( $args['into'] ?? '' ) ? (string) $args['into'] : wp_tempnam( 'cbc-feed' );
		$part = self::part( $file, $url );
		$have = $part ? (int) filesize( $file ) : 0;
		$into = $have ? $file . '.rest' : $file;

		if ( ! $part ) {
			self::forget( $file );
		}

		// A streamed body is written as received, so ask for it uncompressed.
		// Caller headers go first. Transport headers below replace them, so a profile cannot
		// set Host, Range or the validators that keep a resumed download on one file version.
		$headers = array_merge( is_array( $args['headers'] ?? null ) ? $args['headers'] : array(), array( 'Accept-Encoding' => 'identity' ) );

		if ( ! empty( $args['auth'] ) ) {
			$headers['Authorization'] = $args['auth'];
		}

		if ( $have ) {
			$headers['Range']    = 'bytes=' . $have . '-';
			$headers['If-Range'] = gmdate( 'D, d M Y H:i:s', (int) $part['stamp'] ) . ' GMT';
			Progress::from( $have, (int) $part['total'] );
		} else {
			if ( ! empty( $args['etag'] ) ) {
				$headers['If-None-Match'] = $args['etag'];
			}

			if ( ! empty( $args['modified'] ) ) {
				$headers['If-Modified-Since'] = $args['modified'];
			}
		}

		$cert = static function ( $handle ) use ( $args ): void {
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the WP HTTP API has no client certificate option.
			curl_setopt( $handle, CURLOPT_SSLCERT, $args['cert']['file'] );
			curl_setopt( $handle, CURLOPT_SSLCERTTYPE, 'P12' );
			curl_setopt( $handle, CURLOPT_SSLCERTPASSWD, $args['cert']['pass'] );
			// phpcs:enable
		};

		$code  = 0;
		$watch = static function ( $handle ) use ( $args, $file, $url, $have, &$code ): void {
			$seconds = max( 5, (int) ( $args['timeout'] ?? 120 ) );
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the WP HTTP API has only a total timeout and no progress.
			curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, min( 30, $seconds ) );
			curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 1 );
			curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, $seconds );
			curl_setopt( $handle, CURLOPT_FILETIME, true );
			curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
			curl_setopt(
				$handle,
				CURLOPT_XFERINFOFUNCTION,
				static function ( $c, $total, $done ) use ( $file, $url, $have, &$code ): int {
					// The body started: a whole download notes its size and version, to go on from if it breaks off.
					if ( ! $code && $done > 0 ) {
						$code = (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE );

						if ( 200 === $code && ! $have ) {
							self::note( $file, $url, (int) curl_getinfo( $c, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T ), (int) curl_getinfo( $c, CURLINFO_FILETIME ) );
						}

						// Asked for the rest, sent the whole file: the bar starts over.
						if ( $have && 206 !== $code ) {
							Progress::anew();
						}
					}

					return Progress::bytes( $c, $total, $done );
				}
			);
			// phpcs:enable
		};

		if ( ! empty( $args['cert'] ) ) {
			add_action( 'http_api_curl', $cert );
		}

		add_action( 'http_api_curl', $watch );
		add_filter( 'http_request_host_is_external', array( self::class, 'allow_dev_host' ), 10, 2 );
		add_filter( 'http_allowed_safe_ports', array( self::class, 'allow_dev_port' ), 10, 3 );

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::MAX_SECONDS,
				'redirection'         => 3,
				'stream'              => true,
				'decompress'          => false,
				'filename'            => $into,
				'limit_response_size' => self::MAX_BYTES + 1 - $have,
				'headers'             => $headers,
				'sslcertificates'     => empty( $args['ca'] ) ? self::ca_bundle() : $args['ca'],
				'user-agent'          => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url(),
			)
		);

		remove_filter( 'http_request_host_is_external', array( self::class, 'allow_dev_host' ), 10 );
		remove_filter( 'http_allowed_safe_ports', array( self::class, 'allow_dev_port' ), 10 );
		remove_action( 'http_api_curl', $cert );
		remove_action( 'http_api_curl', $watch );
		Progress::from( 0 );
		clearstatcache();

		$fail = static function ( string $error, bool $retry = false ) use ( $file, $into ): Fetched {
			if ( $into !== $file ) {
				wp_delete_file( $into );
			}

			// A part is kept only with what tells its version (part()).
			if ( ! $retry || ! is_file( $file . '.part' ) ) {
				self::forget( $file );
			}

			$out        = Fetched::failed( Log::mask( $error ) );
			$out->retry = $retry;

			return $out;
		};

		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();

			// The rest of the same version that arrived before the break goes onto the part.
			if ( 206 === $code && is_file( $into ) ) {
				self::append( $into, $file );
			}

			/* translators: %d: seconds */
			return $fail( str_contains( $error, 'cURL error 28' ) ? sprintf( __( 'Preuzimanje je prekinuto: poslužitelj dobavljača nije poslao podatke %d s, ili je prijenos trajao dulje od sat vremena.', 'connect-by-code' ), max( 5, (int) ( $args['timeout'] ?? 120 ) ) ) : $error, $code > 0 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $status && ! $have ) {
			self::forget( $file );

			return new Fetched( Fetched::NOT_MODIFIED );
		}

		if ( $have && 206 === $status ) {
			$range = (string) wp_remote_retrieve_header( $response, 'content-range' );

			if ( ! preg_match( '/^bytes (\d+)-\d+\/(\d+)$/', trim( $range ), $m ) || (int) $m[1] !== $have || (int) $m[2] !== (int) $part['total'] ) {
				self::forget( $file );

				return $fail( __( 'Feed dobavljača promijenio se tijekom preuzimanja; preuzima se ponovno u cijelosti.', 'connect-by-code' ), true );
			}

			self::append( $into, $file );
			$want = (int) $part['total'];
		} elseif ( $status < 200 || $status >= 300 || 206 === $status ) {
			// With the supplier's own words when its answer is short (an error page or message), sanitized.
			/* translators: %d: HTTP status code */
			$out   = $fail( Readers::message( sprintf( __( 'Dobavljač je vratio HTTP %d.', 'connect-by-code' ), $status ), $into ) );
			$after = trim( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
			// Seconds or an HTTP date (429, 503), as long as the supplier says: no call of this source before then (Recent::mark()).
			$out->after = max( 0, ctype_digit( $after ) ? (int) $after : (int) strtotime( $after ) - time() );

			return $out;
		} elseif ( $have ) {
			// A whole new answer (no ranges, or another version): it is the download.
			rename( $into, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$want = 0;
		} else {
			$want = (int) ( self::noted( $file, $url )['total'] ?? 0 );
		}

		clearstatcache( true, $file );
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;

		wp_delete_file( $file . '.part' );

		if ( 0 === $size ) {
			return $fail( __( 'Dobavljač je vratio prazan odgovor.', 'connect-by-code' ) );
		}

		if ( $size > self::MAX_BYTES ) {
			return $fail( self::too_big() );
		}

		if ( $want > 0 && $size !== $want ) {
			return $fail( __( 'Preuzimanje nije potpuno: veličina datoteke ne odgovara onoj koju je poslužitelj najavio.', 'connect-by-code' ), true );
		}

		return new Fetched(
			Fetched::OK,
			$file,
			true,
			'',
			(string) wp_remote_retrieve_header( $response, 'etag' ),
			(string) wp_remote_retrieve_header( $response, 'last-modified' )
		);
	}

	/**
	 * What an earlier attempt left in this file to go on from: its total and version (Last-Modified,
	 * or the FTP/SFTP file time), only for the same address, while it is a part and not the whole.
	 *
	 * @return array{total: int, stamp: int}|null
	 */
	public static function part( string $file, string $url ): ?array {
		$part = self::noted( $file, $url );
		$have = is_file( $file ) ? (int) filesize( $file ) : 0;

		return $part && $have > 0 && $have < (int) $part['total'] ? $part : null;
	}

	/** The note of this download (note()), for the same address. */
	private static function noted( string $file, string $url ): ?array {
		$part = is_file( $file . '.part' ) ? json_decode( (string) file_get_contents( $file . '.part' ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temp file.

		return is_array( $part ) && md5( $url ) === ( $part['url'] ?? '' ) ? $part : null;
	}

	/** Notes what tells a download's version, when the server said both its size and its time. */
	public static function note( string $file, string $url, int $total, int $stamp ): void {
		if ( $total > 0 && $stamp > 0 ) {
			file_put_contents( $file . '.part', wp_json_encode( array( 'url' => md5( $url ), 'total' => $total, 'stamp' => $stamp ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- our own temp file.
		}
	}

	/** An attempt that cannot be gone on from: its bytes and its note go. */
	public static function forget( string $file ): void {
		if ( '' === $file ) {
			return;
		}

		wp_delete_file( $file );
		wp_delete_file( $file . '.part' );
	}

	/** Moves the rest that arrived onto the part. */
	private static function append( string $rest, string $file ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streamed files.
		$in  = fopen( $rest, 'rb' );
		$out = fopen( $file, 'ab' );
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		// phpcs:enable
		wp_delete_file( $rest );
	}

	/** The size limit reached: never a part of the feed taken as the whole. */
	public static function too_big(): string {
		/* translators: %d: megabytes */
		return sprintf( __( 'Izvor je veći od sigurnosnog ograničenja od %d MB i nije preuzet. Zatraži od dobavljača manji feed ili feed podijeljen po stranicama.', 'connect-by-code' ), self::MAX_BYTES / MB_IN_BYTES );
	}

	/**
	 * Reaching the developer's own .local sites, never in production.
	 *
	 * @param bool   $external Whether WordPress considers the host external.
	 * @param string $host     Host name.
	 */
	public static function allow_dev_host( $external, $host ) {
		if ( 'production' !== wp_get_environment_type() && preg_match( '/(^localhost|\.local)$/i', (string) $host ) ) {
			return true;
		}

		return $external;
	}

	/**
	 * Any port of the developer's own .local sites, never in production (WordPress allows 80, 443 and 8080).
	 *
	 * @param int[]  $ports Allowed ports.
	 * @param string $host  Host name.
	 * @param string $url   The URL asked for.
	 */
	public static function allow_dev_port( $ports, $host, $url = '' ) {
		if ( self::allow_dev_host( false, $host ) ) {
			$ports[] = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		}

		return $ports;
	}

	/**
	 * Certificate authorities that sign the suppliers' servers: WordPress's bundle unless a site needs its own.
	 */
	public static function ca_bundle(): string {
		return (string) apply_filters( 'cbc_ca_bundle', ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
	}

	/** Header names a profile must not set. Transport and forwarding headers stay with this class. */
	private const FORBIDDEN_HEADERS = array(
		'accept-encoding',
		'connection',
		'content-length',
		'content-encoding',
		'cookie',
		'expect',
		'forwarded',
		'host',
		'if-modified-since',
		'if-none-match',
		'if-range',
		'keep-alive',
		'proxy-authorization',
		'proxy-connection',
		'range',
		'set-cookie',
		'te',
		'trailer',
		'transfer-encoding',
		'upgrade',
		'via',
		'x-forwarded-for',
		'x-forwarded-host',
		'x-forwarded-proto',
		'x-real-ip',
	);

	/** Whether a profile may send this header name. */
	public static function allowed_header( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9-]{1,64}$/', $name ) && ! in_array( strtolower( $name ), self::FORBIDDEN_HEADERS, true );
	}

	/**
	 * Headers configured on the source (Authorization, X-API-Key, or another allowed name).
	 * The value is secret: it is masked in logs and never written by this method.
	 *
	 * @return array<string, string>
	 */
	public static function extra( array $auth, Profile $profile ): array {
		if ( 'header' !== ( $auth['type'] ?? '' ) ) {
			return array();
		}

		$name  = trim( (string) ( $auth['name'] ?? '' ) );
		$value = $profile->expand( (string) ( $auth['value'] ?? '' ), true );

		if ( ! self::allowed_header( $name ) || '' === $value ) {
			return array();
		}

		Log::secret( $value );

		return array( $name => $value );
	}

	private function auth( array $auth, Profile $profile ): string {
		if ( 'basic' !== ( $auth['type'] ?? '' ) ) {
			return '';
		}

		$user = $profile->expand( (string) ( $auth['user'] ?? '' ) );
		$pass = $profile->expand( (string) ( $auth['pass'] ?? '' ) );

		$header = base64_encode( $user . ':' . $pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic auth.

		Log::secret( $header );

		return 'Basic ' . $header;
	}
}
