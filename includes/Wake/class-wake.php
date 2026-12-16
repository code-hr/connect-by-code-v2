<?php
/**
 * The wake point (R12): connect.code.hr may wake a shop that has no visits and no hosting cron, so the
 * plugin's due background jobs run. The request only wakes: it carries no command, no hook, no data of a
 * supplier, and it never passes the supplier's limits (Calls) or the plugin's schedule.
 *
 * A request is a token signed by the trigger's own Ed25519 key (never the license key), for this
 * installation (id, host and a hash of a secret only this installation and the trigger know), valid for at
 * most five minutes and once (nonce). The shop answers at once (202, accepted) and closes the connection;
 * only then it runs its due jobs within Action Scheduler's time limit: the schedule check, then due actions
 * of the plugin's group, then it reports when it is next due (Beat). Accepted is not done: what ran is in
 * the next report. At most one wake in 20 seconds; one at a time.
 *
 * Without a trigger key (production until the owner makes one) or without a license the route answers
 * "off" and does nothing. A shop that runs on visits or a hosting cron goes on exactly as before.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Wake;

use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Turn;
use ConnectByCode\Import\Import;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

final class Wake {

	public const PROTOCOL = 1;

	public const ROUTE = '/wake';

	/** Key ids this version never accepts, also when a signed set (Keys) or a constant names them. */
	private const REVOKED = array();

	/** Longest life of a token and the clock difference allowed, in seconds. */
	private const WINDOW = 300;

	/** Seconds between accepted wakes. */
	public const RATE = 20;

	/** Largest request body. */
	private const BODY = 2048;

	private const INSTALL = 'cbc_install_id';
	private const HOST    = 'cbc_install_host';
	private const REF     = 'cbc_wake_ref';
	private const LAST    = 'cbc_wake_last';
	private const NONCE   = 'cbc_wake_n_';
	public const STATE    = 'cbc_wake_state';

	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	public static function route(): void {
		register_rest_route(
			'cbc/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				// The signed token is the authentication; it is checked before anything else happens.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * This installation's id, made once. A copy of the database on another host (a clone, staging) gets its
	 * own id and secret, so it never answers for the original.
	 */
	public static function id(): string {
		$id   = (string) get_option( self::INSTALL, '' );
		$host = License::site_host();

		if ( '' === $id || (string) get_option( self::HOST, '' ) !== $host ) {
			$id = bin2hex( random_bytes( 16 ) );
			update_option( self::INSTALL, $id, false );
			update_option( self::HOST, $host, false );
			update_option( self::REF, bin2hex( random_bytes( 32 ) ), false );
			delete_option( Beat::OPTION );
		}

		return $id;
	}

	/** Hash of this installation's secret: the trigger puts it in each token, so a token fits one installation only. */
	public static function ref(): string {
		self::id();

		return hash( 'sha256', (string) get_option( self::REF, '' ) );
	}

	/** A new secret: tokens made for the old one no longer work. */
	public static function rotate(): void {
		update_option( self::REF, bin2hex( random_bytes( 32 ) ), false );
	}

	/**
	 * Trigger keys: the set connect.code.hr signed (Keys), outside production also a development key
	 * (CBC_WAKE_PUBLIC_KEY).
	 *
	 * @return array<string, string>
	 */
	public static function keys(): array {
		$keys = Keys::current();

		if ( 'production' !== wp_get_environment_type() && defined( 'CBC_WAKE_PUBLIC_KEY' ) ) {
			$keys['dev'] = trim( (string) CBC_WAKE_PUBLIC_KEY );
		}

		return array_diff_key( $keys, array_flip( self::REVOKED ) );
	}

	/**
	 * Whether the trigger may wake this shop: a trigger key, a license (also one not confirmed for a while: a
	 * wake is how a shop without visits checks it again) and, in production, a public host.
	 */
	public static function enabled(): bool {
		if ( array() === self::keys() || ! License::has_license() || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		$host = License::site_host();

		return 'production' !== wp_get_environment_type() || ( str_contains( $host, '.' ) && ! preg_match( '/(^localhost$|\.(local|test|localhost|invalid)$)/', $host ) && false === filter_var( $host, FILTER_VALIDATE_IP ) );
	}

	/**
	 * The signed text of a token, field by field as the trigger writes it.
	 *
	 * @param array<string, mixed> $token
	 */
	public static function text( array $token ): string {
		return implode(
			"\n",
			array(
				'cbc-wake-v' . self::PROTOCOL,
				(string) ( $token['kid'] ?? '' ),
				(string) ( $token['purpose'] ?? '' ),
				(string) ( $token['install'] ?? '' ),
				(string) ( $token['host'] ?? '' ),
				(string) ( $token['ref'] ?? '' ),
				(string) (int) ( $token['ts'] ?? 0 ),
				(string) (int) ( $token['exp'] ?? 0 ),
				(string) ( $token['nonce'] ?? '' ),
				(string) ( $token['challenge'] ?? '' ),
			)
		);
	}

	/**
	 * What a token proves: '' when it is a valid, fresh token for this installation, otherwise why not
	 * (only for tests and the code; the answer to the caller is the same for every refusal).
	 *
	 * @param array<string, mixed> $token
	 */
	public static function check( array $token, int $now ): string {
		$keys = self::keys();
		$kid  = is_string( $token['kid'] ?? null ) ? $token['kid'] : '';

		foreach ( array( 'kid', 'purpose', 'install', 'host', 'ref', 'nonce', 'sig' ) as $field ) {
			if ( ! is_string( $token[ $field ] ?? null ) ) {
				return 'format';
			}
		}

		if ( ! isset( $keys[ $kid ] ) ) {
			return 'key';
		}

		try {
			$public    = sodium_base642bin( $keys[ $kid ], SODIUM_BASE64_VARIANT_ORIGINAL );
			$signature = sodium_base642bin( (string) $token['sig'], SODIUM_BASE64_VARIANT_ORIGINAL );
			$valid     = SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $public ) && SODIUM_CRYPTO_SIGN_BYTES === strlen( $signature ) && sodium_crypto_sign_verify_detached( $signature, self::text( $token ), $public );
		} catch ( \SodiumException $e ) {
			$valid = false;
		}

		if ( ! $valid ) {
			return 'signature';
		}

		$ts  = (int) ( $token['ts'] ?? 0 );
		$exp = (int) ( $token['exp'] ?? 0 );

		if ( $exp < $now || $ts > $now + self::WINDOW || $exp <= $ts || $exp - $ts > self::WINDOW ) {
			return 'time';
		}

		if ( ! in_array( $token['purpose'], array( 'wake', 'verify' ), true ) || ( 'verify' === $token['purpose'] && ! preg_match( '/^[A-Za-z0-9_-]{22,64}$/', (string) ( $token['challenge'] ?? '' ) ) ) ) {
			return 'purpose';
		}

		if ( ! hash_equals( self::id(), $token['install'] ) || License::site_host() !== $token['host'] || ! hash_equals( self::ref(), $token['ref'] ) ) {
			return 'install';
		}

		return preg_match( '/^[A-Za-z0-9_-]{22}$/', $token['nonce'] ) ? '' : 'format';
	}

	/**
	 * POST /wp-json/cbc/v1/wake. Refusals: 403 denied (any token fault), 409 replay, 429 rate, 503 off.
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$deny = static fn( int $code, string $error, array $headers = array() ) => new \WP_REST_Response( array( 'ok' => false, 'error' => $error ), $code, $headers + array( 'Cache-Control' => 'no-store' ) );

		if ( ! self::enabled() ) {
			return $deny( 503, 'off' );
		}

		$body  = (string) $request->get_body();
		$token = strlen( $body ) <= self::BODY ? json_decode( $body, true ) : null;
		$now   = time();

		if ( ! is_array( $token ) || '' !== self::check( $token, $now ) ) {
			return $deny( 403, 'denied' );
		}

		// Once only: the nonce is kept until the token ends (a unique option name, written atomically).
		if ( ! add_option( self::NONCE . substr( hash( 'sha256', (string) $token['nonce'] ), 0, 32 ), (string) (int) $token['exp'], '', false ) ) {
			return $deny( 409, 'replay' );
		}

		if ( 'verify' === $token['purpose'] ) {
			// The trigger checks that this host is the installation that holds the license key.
			return new \WP_REST_Response(
				array(
					'ok'    => true,
					'proof' => License::mac( "cbc-verify-v1\n" . self::id() . "\n" . (string) $token['challenge'] ),
				),
				200,
				array( 'Cache-Control' => 'no-store' )
			);
		}

		if ( ! self::claim( $now ) ) {
			return $deny( 429, 'rate', array( 'Retry-After' => (string) self::RATE ) );
		}

		$due = Schedule::due();

		self::reply(
			array(
				'ok'       => true,
				'accepted' => true,
				'next'     => self::next(),
				'late'     => $due['late'],
			)
		);

		self::drain();

		exit;
	}

	/**
	 * When this shop next needs a runner for the plugin: the first waiting action of its group (not the
	 * quarter-hour check, which only catches what nothing else noticed); 0 when nothing waits.
	 */
	public static function next(): int {
		global $wpdb;

		if ( ! Turn::tables() ) {
			return Schedule::due()['next'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$at = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(a.scheduled_date_gmt) FROM {$wpdb->prefix}actionscheduler_actions a
				JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
				WHERE g.slug = %s AND a.status = %s AND a.hook <> %s",
				Import::GROUP,
				\ActionScheduler_Store::STATUS_PENDING,
				'cbc_sync'
			)
		);

		return is_string( $at ) && '' !== $at ? (int) strtotime( $at . ' UTC' ) : 0;
	}

	/**
	 * Runs what is due, as a visit would but only for the plugin: the license check when it is due, the
	 * schedule check, then due actions of the plugin's group through Action Scheduler (its own claims,
	 * failure handling and logs) within its time limit and the memory guard. One drain at a time; when
	 * Action Scheduler already runs its maximum of batches, that runner does the work.
	 *
	 * @return array{ran: int, busy: bool}
	 */
	public static function drain(): array {
		global $wpdb;

		$lock = 'cbc_wake_' . md5( DB_NAME . $wpdb->prefix );
		$ran  = 0;
		$busy = 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );

		if ( ! $busy ) {
			try {
				License::refresh();
				Schedule::run();
				self::tidy();

				$start = microtime( true );
				$limit = self::time_limit();

				while ( microtime( true ) - $start < $limit && ! Turn::spent() && class_exists( '\ActionScheduler' ) ) {
					$runner = \ActionScheduler::runner();

					if ( $runner->has_maximum_concurrent_batches() ) {
						$busy = true;
						break;
					}

					$store = self::store();

					try {
						$claim = $store->stake_claim( 5, as_get_datetime_object(), array(), Import::GROUP );
					} catch ( \Throwable $e ) {
						break;
					}

					$ids = $claim->get_actions();

					if ( array() === $ids ) {
						$store->release_claim( $claim );
						break;
					}

					$monitor = new \ActionScheduler_FatalErrorMonitor( $store );
					$monitor->attach( $claim );

					foreach ( $ids as $id ) {
						if ( microtime( true ) - $start >= $limit ) {
							break;
						}

						$runner->process_action( (int) $id, 'Connect wake' );
						++$ran;
						Turn::forget();
					}

					$monitor->detach();
					$store->release_claim( $claim );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		update_option(
			self::STATE,
			array(
				'woken_at' => time(),
				'ran'      => $ran,
				'busy'     => $busy,
			),
			false
		);

		Beat::maybe( true );

		return array(
			'ran'  => $ran,
			'busy' => $busy,
		);
	}

	/**
	 * Where the plugin's actions are claimed: Action Scheduler's database store; while it still migrates from
	 * the old posts store (hybrid), new actions are in its database tables, so those are claimed directly.
	 */
	private static function store(): \ActionScheduler_Store {
		$store = \ActionScheduler::store();

		return $store instanceof \ActionScheduler_HybridStore ? new \ActionScheduler_DBStore() : $store;
	}

	/** Action Scheduler's time limit for a batch (its filter, read only), at most half of a PHP limit the host keeps. */
	private static function time_limit(): float {
		$limit = (float) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter, read only.
		$php   = (int) ini_get( 'max_execution_time' );

		return max( 5.0, $php > 0 ? min( $limit, $php / 2 ) : $limit );
	}

	/**
	 * At most one accepted wake in RATE seconds, also between processes.
	 */
	private static function claim( int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$taken = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d", (string) $now, self::LAST, $now - self::RATE ) );
		wp_cache_delete( self::LAST, 'options' );

		return $taken > 0 || add_option( self::LAST, (string) $now, '', false );
	}

	/** Nonces of tokens that have ended. */
	private static function tidy(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( self::NONCE ) . '%', time() ) );
	}

	/**
	 * Sends the answer and closes the connection, so the caller never waits for the jobs.
	 *
	 * @param array<string, mixed> $body
	 */
	private static function reply( array $body ): void {
		$json = (string) wp_json_encode( $body );

		ignore_user_abort( true );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( ! headers_sent() ) {
			ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- the length below must be the real length.
			status_header( 202 );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			header( 'Connection: close' );
			header( 'Content-Length: ' . strlen( $json ) );
		}

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON.
		flush();

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}
}
