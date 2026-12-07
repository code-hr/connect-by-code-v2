<?php
/**
 * Claims one supplier transfer and moves the file from the shop's network to the hub.
 * The hub parses it. This class does not.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Fetch;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;

defined( 'ABSPATH' ) || exit;

class Agent {

	public const HOOK = 'cbc_fetch';

	public const NOW = 'cbc_fetch_now';

	public const CHUNK = 8388608;

	/** Space left for WordPress and WooCommerce while a supplier file is written. */
	private const RESERVE = 268435456;

	/** Same ceiling the hub accepts for one supplier file. */
	private const MAX_BYTES = 2000000000;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::NOW, array( self::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'ensure' ) );
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	public static function route(): void {
		register_rest_route(
			'connect-by-code/v1',
			'/fetch/wake',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'wake' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Schedules the fetch runner and returns. The transfer itself stays in the background hook.
	 */
	public static function wake( \WP_REST_Request $request ): \WP_REST_Response {
		ignore_user_abort( true );
		$time = (string) $request->get_header( 'x-cbc-wake-time' );
		$sign = strtolower( (string) $request->get_header( 'x-cbc-wake-sign' ) );

		if ( ! \ConnectByCode\License\License::wake_signature( $time, $sign ) || get_transient( 'cbc_wake_' . $sign ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 401 );
		}

		set_transient( 'cbc_wake_' . $sign, 1, 70 );

		$params = $request->get_json_params();
		$reason = is_array( $params ) ? (string) ( $params['reason'] ?? '' ) : '';

		$inline = function_exists( 'litespeed_finish_request' ) || function_exists( 'fastcgi_finish_request' );

		if ( $inline ) {
			add_action( 'shutdown', array( self::class, 'after_wake' ) );
		} elseif ( function_exists( 'as_schedule_single_action' ) && ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::NOW, array(), Import::GROUP ) ) ) {
			as_schedule_single_action( time(), self::NOW, array(), Import::GROUP );
		}

		if ( 'catalog' === $reason && function_exists( 'as_schedule_single_action' ) ) {
			$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, array( true ), Import::GROUP ) : false;

			if ( ! is_int( $next ) || $next > time() + 2 ) {
				as_schedule_single_action( time(), Sync::HOOK, array( true ), Import::GROUP );
			}
		}

		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * The hub's wake call returns immediately. The transfer continues in this request, so it does not wait for the next cron.
	 */
	public static function after_wake(): void {
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			return;
		}

		self::run();
	}

	public static function ensure(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) && function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 60, 60, self::HOOK, array(), Import::GROUP );
		}
	}

	public static function run(): void {
		$until = microtime( true ) + 45;
		$done  = false;
		$extra = 0;

		do {
			$again = self::one();

			if ( $again ) {
				$done  = true;
				$extra = 0;
				continue;
			}

			// The hub schedules the next file only after this upload returns. A few
			// one-second looks catch it without waiting for the minute cron.
			if ( ! $done || $extra >= 4 || microtime( true ) + 1 >= $until ) {
				break;
			}

			++$extra;
			sleep( 1 );
		} while ( microtime( true ) < $until );
	}

	/**
	 * One claimed transfer. True when a task was taken, so the next ready task can start without the cron gap.
	 */
	private static function one(): bool {
		if ( '' === Store::root() ) {
			return false;
		}

		Store::sweep();

		$claimed = Hub_Client::request( 'POST', '/v1/fetches/claim', array() );
		$task    = is_array( $claimed ) ? ( $claimed['task'] ?? null ) : null;

		if ( ! is_array( $task ) ) {
			return false;
		}

		$large = ! self::small( (string) $task['operation'] );
		$lock  = $large ? 'cbc_fetch_lock' : 'cbc_fetch_offers_lock';

		if ( get_transient( $lock ) ) {
			self::give_back( $task );

			return false;
		}

		set_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );

		try {
			self::transfer( $task );
		} finally {
			delete_transient( $lock );
		}

		return true;
	}

	private static function small( string $operation ): bool {
		return str_contains( $operation, 'offers' ) || str_contains( $operation, 'price' );
	}

	/**
	 * @param array<string, mixed> $task
	 */
	private static function transfer( array $task ): void {
		$file = Store::file( (int) $task['id'] );

		if ( '' === $file ) {
			return;
		}

		if ( ! is_file( $file ) && ! empty( $task['download'] ) ) {
			$free  = disk_free_space( dirname( $file ) );
			$quota = self::quota_remaining();

			if ( null !== $quota ) {
				$free = false === $free ? (float) $quota : min( (float) $free, (float) $quota );
			}

			if ( false !== $free && $free < self::RESERVE ) {
				self::fail( (int) $task['id'], (string) $task['lease'], (int) $task['generation'], 0, 'disk' );

				return;
			}

			$answer = Hub_Client::request(
				'POST',
				'/v1/fetches/authorize?fetch=' . (int) $task['id'],
				'' === self::egress() ? array() : array( 'egress' => self::egress() ),
				30,
				self::lease( $task )
			);

			if ( is_wp_error( $answer ) ) {
				if ( 'host_key' === $answer->get_error_code() ) {
					self::fail( (int) $task['id'], (string) $task['lease'], (int) $task['generation'], 0, 'host_key' );
				} else {
					self::give_back( $task );
				}

				return;
			}

			if ( ! is_array( $answer ) || empty( $answer['request'] ) || empty( $answer['download'] ) ) {
				self::give_back( $task, is_array( $answer ) ? (int) ( $answer['retry_in'] ?? 0 ) : 0 );

				return;
			}

			self::mark( 'download_start' );

			if ( ! self::download( (array) $answer['request'], (string) $task['operation'], $file, (int) $task['id'], (string) $task['lease'], (int) $task['generation'], 'continued' === (string) ( $answer['reason'] ?? '' ) ) ) {
				self::mark( 'download_end' );

				return;
			}

			self::mark( 'download_end' );
		}

		if ( ! is_file( $file ) ) {
			self::give_back( $task );

			return;
		}

		self::mark( 'hash_start' );
		$digest = hash_file( 'sha256', $file );
		self::mark( 'hash_end' );
		$match  = Hub_Client::request(
			'POST',
			'/v1/fetches/match',
			array(
				'connection' => (int) ( $task['connection'] ?? 0 ),
				'operation'  => (string) $task['operation'],
				'sha256'     => $digest,
			),
			60,
			self::lease( $task )
		);

		if ( is_array( $match ) && ! empty( $match['match'] ) ) {
			$reused = Hub_Client::request(
				'POST',
				'/v1/fetches/reuse?fetch=' . (int) $task['id'],
				array(
					'sha256'          => $digest,
					'credentials_rev' => (int) ( $task['credentials_rev'] ?? 0 ),
				),
				120,
				self::lease( $task )
			);

			if ( ! is_wp_error( $reused ) ) {
				Store::remove( (int) $task['id'] );

				return;
			}
		}

		self::mark( 'upload_start' );

		if ( self::upload( $file, $task ) ) {
			self::mark( 'upload_end' );
			Store::remove( (int) $task['id'] );
		}
	}

	/**
	 * @param array<string, mixed> $request
	 */
	private static function download( array $request, string $operation, string $file, int $fetch, string $lease, int $generation, bool $continued = false ): bool {
		if ( 'sftp' === ( $request['scheme'] ?? '' ) ) {
			if ( '1' === getenv( 'CBC_FETCH_TEST' ) && is_string( getenv( 'CBC_FETCH_SFTP' ) ) && '' !== getenv( 'CBC_FETCH_SFTP' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE ) {
				$target = explode( ':', (string) getenv( 'CBC_FETCH_SFTP' ), 2 );
				$request['host'] = $target[0];
				$request['port'] = isset( $target[1] ) ? (int) $target[1] : 22;
			}

			for ( $try = 0; $try < 2; $try++ ) {
				$gate = self::supplier_attempt( $fetch, $lease, $generation, $continued || $try > 0 );

				if ( true !== $gate ) {
					self::fail( $fetch, $lease, $generation, 0, false === $gate ? 'connection_failure' : 'supplier_wait', false === $gate ? 0 : $gate );

					return false;
				}

				try {
					Sftp::save(
						$request,
						$file . '.part',
						static function () use ( $fetch, $lease, $generation ): void {
							if ( ! self::beat( $fetch, $lease, $generation ) ) {
								throw new \RuntimeException( 'lease' );
							}
						}
					);
					rename( $file . '.part', $file );

					return true;
				} catch ( \RuntimeException $error ) {
					if ( in_array( $error->getMessage(), array( 'host_key', 'target', 'lease' ), true ) || $try > 0 ) {
						@unlink( $file . '.part' );
						self::fail( $fetch, $lease, $generation, 0, $error->getMessage() );

						return false;
					}
				}
			}

			return false;
		}

		$url  = (string) ( $request['url'] ?? '' );
		$host = (string) parse_url( $url, PHP_URL_HOST );

		$scheme = (string) parse_url( $url, PHP_URL_SCHEME );
		$secret = '' !== (string) ( $request['user'] ?? '' ) || '' !== (string) ( $request['password'] ?? '' ) || array() !== (array) ( $request['headers'] ?? array() );
		$plain  = 'http' === $scheme && str_starts_with( $operation, 'custom.' ) && ! $secret;

		if ( ( 'https' !== $scheme && ! $plain ) || ! Guard::allows( $operation, $host ) ) {
			self::fail( $fetch, $lease, $generation, 0, 'target' );

			return false;
		}

		try {
			$pinned = (string) ( $request['pinned_ip'] ?? '' );
			$host   = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
			$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
			$port   = (int) ( parse_url( $url, PHP_URL_PORT ) ?: ( 'https' === $scheme ? 443 : 80 ) );
			$chosen = Pin::resolve( $host, '' !== $pinned ? array( $pinned ) : null )[0];
			$bound  = array( $host . ':' . $port . ':' . $chosen );
		} catch ( \RuntimeException ) {
			self::fail( $fetch, $lease, $generation, 0, 'target' );

			return false;
		}

		$cert     = self::material( $request, $fetch );
		$part     = $file . '.part';
		$reason   = 'connection_failure';
		$retry    = 0;
		$status   = 0;
		$errno    = 0;
		$ok       = false;
		$landed   = '';
		$version  = '';
		$total    = 0;
		$seen     = array();
		$hops     = 0;
		$location = '';

		while ( $hops <= 3 ) {
			$offset   = is_file( $part ) ? (int) filesize( $part ) : 0;
			$location = '';

			if ( $offset > self::MAX_BYTES ) {
				$reason = 'too_big';
				break;
			}

			if ( 0 === $hops ) {
				$gate = self::supplier_attempt( $fetch, $lease, $generation, $offset > 0 );

				if ( true !== $gate ) {
					self::wipe( $cert );
					self::fail( $fetch, $lease, $generation, 0, false === $gate ? 'connection_failure' : 'supplier_wait', false === $gate ? 0 : $gate );

					return false;
				}
			}

			$out  = fopen( $part, $offset > 0 ? 'ab' : 'wb' );
			$curl = curl_init( $url );

			if ( false === $out || false === $curl ) {
				self::wipe( $cert );

				return false;
			}

			$headers     = (array) ( $request['headers'] ?? array() );
			$got_version = '';
			$got_total   = 0;

			if ( $offset > 0 && '' !== $version ) {
				$headers[] = 'If-Range: ' . $version;
			}

			curl_setopt_array(
				$curl,
				array(
					CURLOPT_FILE           => $out,
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_PROTOCOLS      => $plain ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
					CURLOPT_CONNECTTIMEOUT => 20,
					CURLOPT_TIMEOUT        => 900,
					CURLOPT_NOPROGRESS     => false,
					CURLOPT_HTTPHEADER     => $headers,
					CURLOPT_HEADERFUNCTION => static function ( $curl, string $header ) use ( &$retry, &$got_version, &$got_total, &$location, $offset ): int {
						unset( $curl );
						$line = strtolower( $header );

						if ( str_starts_with( $line, 'retry-after:' ) ) {
							$value = trim( substr( $header, 12 ) );
							$retry = ctype_digit( $value ) ? (int) $value : 60;
						} elseif ( str_starts_with( $line, 'etag:' ) ) {
							$got_version = trim( substr( $header, 5 ) );
						} elseif ( str_starts_with( $line, 'last-modified:' ) && '' === $got_version ) {
							$got_version = trim( substr( $header, 14 ) );
						} elseif ( str_starts_with( $line, 'content-length:' ) && 0 === $offset ) {
							$got_total = (int) trim( substr( $header, 15 ) );
						} elseif ( 1 === preg_match( '/^content-range:\s*bytes\s+\d+-\d+\/(\d+)/i', trim( $header ), $match ) ) {
							$got_total = (int) $match[1];
						} elseif ( str_starts_with( $line, 'location:' ) && '' === $location ) {
							$location = trim( substr( $header, 9 ) );
						}

						return strlen( $header );
					},
					CURLOPT_PROGRESSFUNCTION => static function ( $curl, $download_total, $downloaded, $upload_total, $uploaded ) use ( $fetch, $lease, $generation, $file, $offset, &$reason ): int {
						unset( $curl, $upload_total, $uploaded );
						$free  = disk_free_space( dirname( $file ) );
						$have  = $offset + (int) $downloaded;
						$left  = $download_total > 0 ? max( 0, (int) $download_total - (int) $downloaded ) : 0;
						$quota = self::quota_remaining();

						if ( null !== $quota ) {
							$free = false === $free ? (float) $quota : min( (float) $free, (float) $quota );
						}

						if ( $have > self::MAX_BYTES ) {
							$reason = 'too_big';

							return 1;
						}

						if ( false !== $free && $free < $left + self::RESERVE ) {
							$reason = 'disk';

							return 1;
						}

						if ( ! self::beat( $fetch, $lease, $generation ) ) {
							$reason = 'lease';

							return 1;
						}

						return 0;
					},
				)
			);

			if ( $offset > 0 ) {
				curl_setopt( $curl, CURLOPT_RESUME_FROM, $offset );
			}

			curl_setopt( $curl, CURLOPT_RESOLVE, $bound );
			curl_setopt( $curl, CURLOPT_SSL_VERIFYPEER, true );
			curl_setopt( $curl, CURLOPT_SSL_VERIFYHOST, 2 );

			if ( '' !== (string) ( $request['user'] ?? '' ) || '' !== (string) ( $request['password'] ?? '' ) ) {
				curl_setopt( $curl, CURLOPT_USERPWD, (string) ( $request['user'] ?? '' ) . ':' . (string) ( $request['password'] ?? '' ) );
			}

			if ( '1.1' === ( $request['http_version'] ?? '' ) ) {
				curl_setopt( $curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1 );
			}

			if ( array() !== $cert ) {
				curl_setopt( $curl, CURLOPT_SSLCERT, $cert['cert'] );
				curl_setopt( $curl, CURLOPT_SSLKEY, $cert['key'] );
				curl_setopt( $curl, CURLOPT_CAINFO, $cert['ca'] );
			}

			$connect = getenv( 'CBC_FETCH_CONNECT' );

			if ( is_string( $connect ) && '' !== $connect && '1' === getenv( 'CBC_FETCH_TEST' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE ) {
				curl_setopt( $curl, CURLOPT_CONNECT_TO, array_map( 'trim', explode( ',', $connect ) ) );

				if ( array() === $cert ) {
					curl_setopt( $curl, CURLOPT_SSL_VERIFYPEER, false );
					curl_setopt( $curl, CURLOPT_SSL_VERIFYHOST, 0 );
				}
			}

			$begun  = microtime( true );
			$ok     = curl_exec( $curl );
			$errno  = curl_errno( $curl );
			$info   = curl_getinfo( $curl );
			$status = (int) ( $info['http_code'] ?? 0 );
			$landed = (string) ( $info['primary_ip'] ?? '' );
			$tls    = self::tls_result( $curl );
			$spent  = (int) round( ( microtime( true ) - $begun ) * 1000 );
			$phase  = self::phase( is_array( $info ) ? $info : array(), $errno );
			$error  = self::safe_curl_error( $curl );
			curl_close( $curl );
			fclose( $out );
			self::note(
				$fetch,
				$lease,
				$generation,
				array(
					'http_status'      => $status,
					'curl_errno'       => $errno,
					'duration_ms'      => $spent,
					'bytes'            => is_file( $part ) ? (int) filesize( $part ) : 0,
					'tls'              => $tls,
					'phase'            => $phase,
					'primary_ip'       => $landed,
					'local_ip'         => (string) ( $info['local_ip'] ?? '' ),
					'namelookup_ms'    => self::millis( $info['namelookup_time'] ?? 0 ),
					'connect_ms'       => self::millis( $info['connect_time'] ?? 0 ),
					'appconnect_ms'    => self::millis( $info['appconnect_time'] ?? 0 ),
					'starttransfer_ms' => self::millis( $info['starttransfer_time'] ?? 0 ),
					'curl_error'       => $error,
				)
			);

			if ( 0 === $offset && '' !== $got_version ) {
				$version = $got_version;
			}

			if ( 0 === $offset && $got_total > 0 ) {
				$total = $got_total;
			}

			$changed = $offset > 0 && ( ( '' !== $version && '' !== $got_version && $version !== $got_version ) || ( $total > 0 && $got_total > 0 && $total !== $got_total ) );

			if ( $changed ) {
				@unlink( $part );
				$reason = 'http_error';
				$ok     = false;
				$status = 0;
				break;
			}

			if ( $offset > 0 && 33 === $errno ) {
				@unlink( $part );
				continue;
			}

			$transient = in_array( $errno, array( 7, 18, 28, 52, 56 ), true );

			if ( $transient && $status < 400 ) {
				$reason = 28 === $errno ? 'timeout' : 'connection_failure';
				break;
			}

			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				@unlink( $part );

				if ( $hops >= 3 || '' === $location ) {
					$reason = '' === $location ? 'redirect_missing' : 'redirect_loop';
					break;
				}

				$next = self::redirect_gate( $fetch, $lease, $generation, $url, $location, $status, $seen );

				if ( 'stop' === $next ) {
					self::wipe( $cert );

					return false;
				}

				if ( ! is_array( $next ) ) {
					$reason = is_string( $next ) ? $next : 'redirect_denied';
					break;
				}

				$next_url  = (string) ( $next['url'] ?? '' );
				$next_host = strtolower( (string) parse_url( $next_url, PHP_URL_HOST ) );
				$scheme    = strtolower( (string) parse_url( $next_url, PHP_URL_SCHEME ) );
				$port      = (int) ( parse_url( $next_url, PHP_URL_PORT ) ?: ( 'https' === $scheme ? 443 : 80 ) );

				try {
					$chosen = Pin::resolve( $next_host, array( (string) ( $next['pinned_ip'] ?? '' ) ) )[0];
				} catch ( \RuntimeException ) {
					$reason = 'redirect_private';
					break;
				}

				if ( empty( $next['forward'] ) ) {
					$request['user']     = '';
					$request['password'] = '';
					$request['headers']  = array();
					self::wipe( $cert );
					$cert = array();
				}

				$url    = $next_url;
				$bound  = array( $next_host . ':' . $port . ':' . $chosen );
				$plain  = 'http' === $scheme;
				$seen[] = (string) ( $next['identity'] ?? '' );
				++$hops;
				$status = 0;
				continue;
			}

			break;
		}

		self::wipe( $cert );

		if ( 429 === $status ) {
			@unlink( $part );
			self::fail( $fetch, $lease, $generation, 0, 'rate_limit', max( 1, $retry ) );

			return false;
		}

		$accepted = ( 200 === $status && 0 === $offset ) || ( 206 === $status && $offset > 0 );

		if ( true !== $ok || ! $accepted || ! self::destination_allowed( $landed ) ) {
			$keep = 0 === $status && 'lease' === $reason;

			if ( ! $keep ) {
				@unlink( $part );
				$category = $reason;

				if ( ! str_starts_with( $reason, 'redirect' ) ) {
					$category = ! self::destination_allowed( $landed ) && $accepted ? 'target' : ( $status >= 400 || ( $status > 0 && ! $accepted ) ? 'http_error' : $reason );
				}

				self::fail( $fetch, $lease, $generation, $errno, $category );
			}

			return false;
		}

		rename( $part, $file );

		return true;
	}

	/**
	 * The address curl actually connected to, after DNS. A name on the allowlist is not enough.
	 */
	private static function destination_allowed( string $ip ): bool {
		if ( '1' === getenv( 'CBC_FETCH_TEST' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE && in_array( $ip, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Remaining bytes of a hosting quota, when the system reports one.
	 */
	private static function quota_remaining(): ?int {
		static $cached = false;
		static $value  = null;

		if ( false !== $cached && time() - (int) $cached < 20 ) {
			return $value;
		}

		$cached   = time();
		$override = getenv( 'CBC_FETCH_QUOTA_BYTES' );

		if ( is_string( $override ) && ctype_digit( $override ) ) {
			$value = (int) $override;

			return $value;
		}

		$bin = '/usr/bin/quota';

		if ( ! is_executable( $bin ) ) {
			$value = null;

			return null;
		}

		$out = shell_exec( $bin . ' -Q 2>/dev/null' );

		if ( ! is_string( $out ) || 1 !== preg_match( '/\n\S+\s+(\d+)\s+(\d+)\s+/', $out, $match ) ) {
			$value = null;

			return null;
		}

		$blocks = (int) $match[1];
		$limit  = (int) $match[2];
		$value  = $limit < 1 ? null : max( 0, ( $limit - $blocks ) * 1024 );

		return $value;
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array<string, string>
	 */
	private static function material( array $request, int $fetch ): array {
		if ( '' === (string) ( $request['certificate'] ?? '' ) || '' === (string) ( $request['key'] ?? '' ) ) {
			return array();
		}

		$dir  = dirname( Store::file( $fetch ) );
		$cert = $dir . '/cert.pem';
		$key  = $dir . '/key.pem';
		$ca   = $dir . '/ca.pem';
		file_put_contents( $cert, (string) $request['certificate'] );
		file_put_contents( $key, (string) $request['key'] );
		file_put_contents( $ca, (string) ( $request['ca'] ?? '' ) );
		chmod( $dir, 0700 );
		chmod( $cert, 0600 );
		chmod( $key, 0600 );
		chmod( $ca, 0600 );
		Store::hold( $fetch );

		return array(
			'cert' => $cert,
			'key'  => $key,
			'ca'   => $ca,
		);
	}

	/**
	 * @param array<string, string> $cert
	 */
	private static function wipe( array $cert ): void {
		foreach ( $cert as $path ) {
			if ( is_file( $path ) ) {
				Store::release( (int) basename( dirname( $path ) ) );
				unlink( $path );
			}
		}
	}

	/**
	 * @param array<string, mixed> $task
	 */
	private static function upload( string $file, array $task ): bool {
		$handle = fopen( $file, 'rb' );

		if ( false === $handle ) {
			return false;
		}

		$index = 0;
		$have  = array_map( 'intval', (array) ( $task['chunks'] ?? array() ) );
		$hash  = hash_init( 'sha256' );
		$parts = 0;

		while ( ! feof( $handle ) ) {
			$block = fread( $handle, self::CHUNK );

			if ( ! is_string( $block ) || '' === $block ) {
				break;
			}

			hash_update( $hash, $block );
			$parts++;

			if ( in_array( $index, $have, true ) ) {
				++$index;
				continue;
			}

			$sent = Hub_Client::binary(
				'/v1/fetches/chunk?fetch=' . (int) $task['id'] . '&index=' . $index,
				$block,
				array(
					'X-Cbc-Lease'      => (string) $task['lease'],
					'X-Cbc-Generation' => (string) $task['generation'],
					'X-Cbc-Sha256'     => hash( 'sha256', $block ),
					'Content-Type'     => 'application/octet-stream',
				)
			);

			if ( is_wp_error( $sent ) ) {
				fclose( $handle );

				return false;
			}

			++$index;
		}

		fclose( $handle );

		$done = Hub_Client::request(
			'POST',
			'/v1/fetches/complete?fetch=' . (int) $task['id'],
			array(
				'parts'           => $parts,
				'sha256'          => hash_final( $hash ),
				'credentials_rev' => (int) ( $task['credentials_rev'] ?? 0 ),
			),
			300,
			self::lease( $task )
		);

		return ! is_wp_error( $done );
	}

	private static function egress(): string {
		$ip = getenv( 'CBC_FETCH_EGRESS' );

		if ( ! is_string( $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}

		return $ip;
	}

	private static function mark( string $name ): void {
		$file = getenv( 'CBC_FETCH_TIMING' );

		if ( ! is_string( $file ) || '' === $file || '1' !== getenv( 'CBC_FETCH_TEST' ) ) {
			return;
		}

		file_put_contents( $file, $name . ' ' . microtime( true ) . PHP_EOL, FILE_APPEND );
	}

	/**
	 * Asks the hub before a supplier connection. False means the hub could not be asked, so nothing is sent.
	 * An int is the wait, and the supplier is not contacted.
	 */
	/**
	 * @param list<string> $seen
	 * @return array<string, mixed>|string
	 */
	private static function redirect_gate( int $fetch, string $lease, int $generation, string $current, string $location, int $status, array $seen ): array|string {
		$answer = Hub_Client::request(
			'POST',
			'/v1/fetches/redirect?fetch=' . $fetch,
			array(
				'current'  => $current,
				'location' => $location,
				'status'   => $status,
				'seen'     => $seen,
			),
			15,
			array(
				'X-Cbc-Lease'      => $lease,
				'X-Cbc-Generation' => (string) $generation,
			)
		);

		if ( is_wp_error( $answer ) || ! is_array( $answer ) ) {
			return 'connection_failure';
		}

		if ( ! empty( $answer['download'] ) && '' !== (string) ( $answer['url'] ?? '' ) && '' !== (string) ( $answer['pinned_ip'] ?? '' ) ) {
			return $answer;
		}

		$reason = (string) ( $answer['reason'] ?? 'redirect_denied' );

		if ( 'rate_limit' === $reason ) {
			self::fail( $fetch, $lease, $generation, 0, 'supplier_wait', max( 1, (int) ( $answer['retry_in'] ?? 60 ) ) );

			return 'stop';
		}

		return '' !== $reason ? $reason : 'redirect_denied';
	}

	private static function supplier_attempt( int $fetch, string $lease, int $generation, bool $resume ): bool|int {
		$answer = Hub_Client::request(
			'POST',
			'/v1/fetches/attempt?fetch=' . $fetch,
			array( 'resume' => $resume ? 1 : 0 ),
			15,
			array(
				'X-Cbc-Lease'      => $lease,
				'X-Cbc-Generation' => (string) $generation,
			)
		);

		if ( is_wp_error( $answer ) || ! is_array( $answer ) ) {
			return false;
		}

		if ( ! empty( $answer['download'] ) ) {
			return true;
		}

		return max( 1, (int) ( $answer['retry_in'] ?? 60 ) );
	}

	private static function beat( int $fetch, string $lease, int $generation ): bool {
		static $last = 0;

		if ( time() - $last < 20 ) {
			return true;
		}

		$last   = time();
		Store::lease( $fetch );
		$answer = Hub_Client::request(
			'POST',
			'/v1/fetches/beat?fetch=' . $fetch,
			array(),
			15,
			array(
				'X-Cbc-Lease'      => $lease,
				'X-Cbc-Generation' => (string) $generation,
			)
		);

		return ! is_wp_error( $answer );
	}

	/**
	 * @param array<string, mixed> $task
	 */
	private static function give_back( array $task, int $delay = 0 ): void {
		Hub_Client::request(
			'POST',
			'/v1/fetches/release?fetch=' . (int) $task['id'],
			$delay > 0 ? array( 'delay' => $delay ) : array(),
			15,
			self::lease( $task )
		);
	}

	/**
	 * @param array<string, mixed> $task
	 * @return array<string, string>
	 */
	private static function lease( array $task ): array {
		return array(
			'X-Cbc-Lease'      => (string) $task['lease'],
			'X-Cbc-Generation' => (string) $task['generation'],
		);
	}

	/**
	 * TLS outcome only. Certificates, ciphers and the supplier URL stay out of the report.
	 *
	 * @param \CurlHandle|resource $curl
	 */
	private static function tls_result( $curl ): string {
		$handshake = (float) curl_getinfo( $curl, CURLINFO_APPCONNECT_TIME );
		$verify    = curl_getinfo( $curl, CURLINFO_SSL_VERIFYRESULT );

		if ( $handshake > 0 && 0 === (int) $verify ) {
			return 'verified';
		}

		if ( $handshake > 0 ) {
			return 'unverified';
		}

		$errno = curl_errno( $curl );

		return in_array( $errno, array( 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 ), true ) ? 'failed' : '';
	}

	/**
	 * @param array<string, int|string> $facts
	 */
	/**
	 * @param array<string, mixed> $info
	 */
	private static function phase( array $info, int $errno ): string {
		$dns = (float) ( $info['namelookup_time'] ?? 0 );
		$tcp = (float) ( $info['connect_time'] ?? 0 );
		$tls = (float) ( $info['appconnect_time'] ?? 0 );
		$body = (float) ( $info['starttransfer_time'] ?? 0 );

		if ( 6 === $errno || ( $dns <= 0 && $tcp <= 0 && 0 !== $errno ) ) {
			return 'dns';
		}

		if ( $tcp <= 0 ) {
			return 'tcp';
		}

		if ( $tls <= 0 ) {
			return 'tls';
		}

		if ( $body <= 0 ) {
			return 'response';
		}

		return 'download';
	}

	private static function millis( mixed $seconds ): int {
		return max( 0, (int) round( (float) $seconds * 1000 ) );
	}

	/**
	 * @param \CurlHandle|resource $curl
	 */
	private static function safe_curl_error( $curl ): string {
		$text = preg_replace( '#https?://\S+#', '', curl_error( $curl ) );
		$text = is_string( $text ) ? trim( $text ) : '';

		if ( '' === $text || 1 === preg_match( '/password|passwd|token|secret|BEGIN |private.?key/i', $text ) ) {
			return '';
		}

		return substr( $text, 0, 160 );
	}

	private static function note( int $fetch, string $lease, int $generation, array $facts ): void {
		Hub_Client::request(
			'POST',
			'/v1/fetches/result?fetch=' . $fetch,
			array(
				'http_status'      => (int) ( $facts['http_status'] ?? 0 ),
				'curl_errno'       => (int) ( $facts['curl_errno'] ?? 0 ),
				'duration_ms'      => (int) ( $facts['duration_ms'] ?? 0 ),
				'bytes'            => (int) ( $facts['bytes'] ?? 0 ),
				'tls'              => (string) ( $facts['tls'] ?? '' ),
				'phase'            => (string) ( $facts['phase'] ?? '' ),
				'primary_ip'       => (string) ( $facts['primary_ip'] ?? '' ),
				'local_ip'         => (string) ( $facts['local_ip'] ?? '' ),
				'namelookup_ms'    => (int) ( $facts['namelookup_ms'] ?? 0 ),
				'connect_ms'       => (int) ( $facts['connect_ms'] ?? 0 ),
				'appconnect_ms'    => (int) ( $facts['appconnect_ms'] ?? 0 ),
				'starttransfer_ms' => (int) ( $facts['starttransfer_ms'] ?? 0 ),
				'curl_error'       => (string) ( $facts['curl_error'] ?? '' ),
			),
			30,
			array(
				'X-Cbc-Lease'      => $lease,
				'X-Cbc-Generation' => (string) $generation,
			)
		);
	}

	private static function fail( int $fetch, string $lease, int $generation, int $errno, string $category, int $retry_after = 0 ): void {
		Hub_Client::request(
			'POST',
			'/v1/fetches/fail?fetch=' . $fetch,
			array(
				'errno'        => $errno,
				'category'     => $category,
				'retry_after'  => $retry_after,
			),
			30,
			array(
				'X-Cbc-Lease'      => $lease,
				'X-Cbc-Generation' => (string) $generation,
			)
		);
	}
}
