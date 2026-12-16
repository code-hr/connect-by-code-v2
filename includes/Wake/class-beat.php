<?php
/**
 * Tells the trigger on connect.code.hr when this shop next needs its background jobs (R12), so it wakes
 * the shop only when a due job did not start by itself. A report goes out when that time moves, when the
 * reported time passed, after a wake, and at least every three hours while the trigger may wake the shop
 * (its lease); never on each check. It carries only operational data: installation id, host, plugin
 * version, next due time, lateness, last activity, last successful refresh and a short error state.
 * Never products, prices, orders, customers, supplier addresses or credentials.
 *
 * The report is signed with the license key (HMAC, the key never leaves the shop). When the trigger does
 * not answer, the shop goes on as before; the report is tried again later (5 minutes, doubling to an hour).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Wake;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Import\Import;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

final class Beat {

	public const OPTION = 'cbc_wake_beat';

	/** A report at least this often while the trigger may wake the shop: half its lease. */
	private const LEASE = 3 * HOUR_IN_SECONDS;

	/** A next due time that moved less than this is not reported again. */
	private const MOVED = 60;

	private const TIMEOUT = 3;

	/** Set when an action of the plugin ran in this request. */
	private static bool $ran = false;

	public static function boot(): void {
		add_action(
			'action_scheduler_after_execute',
			static function ( $id, $action = null ): void {
				if ( $action instanceof \ActionScheduler_Action && Import::GROUP === $action->get_group() ) {
					self::$ran = true;
				}
			},
			10,
			2
		);

		// After the plugin's jobs ran (cron, a visit, a runner): the trigger learns the new time before it would wake.
		add_action(
			'shutdown',
			static function (): void {
				if ( self::$ran ) {
					self::$ran = false;
					self::maybe();
				}
			}
		);
	}

	/**
	 * Sends a report when it is needed ($force: after a wake). Returns whether one was sent and accepted.
	 */
	public static function maybe( bool $force = false ): bool {
		if ( ! Wake::enabled() ) {
			return false;
		}

		$state = self::state();
		$now   = time();
		$next  = Wake::next();

		if ( ! $force && $now < $state['retry_at'] ) {
			return false;
		}

		$moved  = abs( $next - $state['next'] ) >= self::MOVED;
		$passed = $state['next'] > 0 && $state['next'] <= $now && $next !== $state['next'];

		// After a wake the result always goes out: the trigger holds the shop at a recheck until it hears
		// what is due now (work left over from the wake, or the same time as before).
		if ( ! $force && ! $moved && ! $passed && $now - $state['sent_at'] < self::LEASE ) {
			return false;
		}

		return self::send( $next, $state );
	}

	/**
	 * For the license check's technical report: the installation and when it is next due.
	 *
	 * @return array<string, int|string>
	 */
	public static function summary(): array {
		if ( ! Wake::enabled() ) {
			return array();
		}

		$state = self::state();

		return array(
			'install' => Wake::id(),
			'next'    => $state['next'],
			'late'    => Schedule::due()['late'],
			'keys'    => Keys::serial(),
		);
	}

	/**
	 * The report, as the trigger reads it; mac is HMAC-SHA256 of "cbc-beat-v1\n" and the JSON of the rest.
	 *
	 * @return array<string, int|string|bool>
	 */
	public static function body( int $next ): array {
		$path  = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$state = (array) get_option( Wake::STATE, array() );

		return array(
			'v'          => Wake::PROTOCOL,
			'install'    => Wake::id(),
			'host'       => License::site_host(),
			'path'       => rtrim( $path, '/' ),
			'route'      => '' === (string) get_option( 'permalink_structure', '' ) ? 'plain' : 'pretty',
			'plugin'     => defined( 'CBC_VERSION' ) ? CBC_VERSION : '',
			'ref'        => Wake::ref(),
			'next'       => $next,
			'late'       => Schedule::due()['late'],
			'active_at'  => self::active_at(),
			'success_at' => self::success_at(),
			'woken_at'   => (int) ( $state['woken_at'] ?? 0 ),
			'ran'        => (int) ( $state['ran'] ?? 0 ),
			'error'      => self::error(),
			'ts'         => time(),
		);
	}

	/**
	 * @param array{next: int, sent_at: int, fails: int, retry_at: int} $state
	 */
	private static function send( int $next, array $state ): bool {
		$url  = License::endpoint( 'wake/beat' );
		$body = self::body( $next );
		$mac  = License::mac( "cbc-beat-v1\n" . wp_json_encode( $body ) );

		if ( '' === $url || '' === $mac ) {
			return false;
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => 'ConnectByCode/' . ( defined( 'CBC_VERSION' ) ? CBC_VERSION : '' ),
				),
				'body'        => (string) wp_json_encode( $body + array( 'mac' => $mac ) ),
			)
		);

		$code   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$answer = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$now    = time();

		if ( 200 === $code && is_array( $answer ) && ! empty( $answer['ok'] ) ) {
			// A newer set of trigger keys (a revocation reaches the shop here within the report's lease).
			Keys::take( $answer['wake_keys'] ?? null );

			if ( ! empty( $answer['rotate'] ) ) {
				// The trigger asks for a new secret: the next report carries it.
				Wake::rotate();
				$next = -1;
			}

			update_option(
				self::OPTION,
				array(
					'next'     => $next,
					'sent_at'  => $now,
					'fails'    => 0,
					'retry_at' => 0,
				),
				false
			);

			return true;
		}

		$fails = $state['fails'] + 1;
		$wait  = 429 === $code ? max( 60, min( HOUR_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) ) : min( HOUR_IN_SECONDS, 300 * 2 ** min( 4, $fails - 1 ) );

		update_option( self::OPTION, array_merge( $state, array( 'fails' => $fails, 'retry_at' => $now + $wait ) ), false );

		return false;
	}

	/**
	 * @return array{next: int, sent_at: int, fails: int, retry_at: int}
	 */
	private static function state(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'next'     => (int) ( $state['next'] ?? -1 ),
			'sent_at'  => (int) ( $state['sent_at'] ?? 0 ),
			'fails'    => (int) ( $state['fails'] ?? 0 ),
			'retry_at' => (int) ( $state['retry_at'] ?? 0 ),
		);
	}

	/** When an action of the plugin last ran (0: unknown). */
	private static function active_at(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$at = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(a.last_attempt_gmt) FROM {$wpdb->prefix}actionscheduler_actions a
				JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
				WHERE g.slug = %s AND a.status IN (%s, %s)",
				Import::GROUP,
				\ActionScheduler_Store::STATUS_COMPLETE,
				\ActionScheduler_Store::STATUS_FAILED
			)
		);

		return is_string( $at ) && '' !== $at && '0000-00-00 00:00:00' !== $at ? (int) strtotime( $at . ' UTC' ) : 0;
	}

	/** The last finished refresh of any connection: catalog or price and stock (0: none). */
	private static function success_at(): int {
		try {
			return (int) Db::value( 'SELECT MAX(GREATEST(COALESCE(' . sprintf( Db::UNIX, 'refreshed_at' ) . ', 0), COALESCE(' . sprintf( Db::UNIX, 'offers_at' ) . ', 0))) FROM {catalogs}' );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** A short error state: license, catalog (a refresh failed) or '' (none known). */
	private static function error(): string {
		if ( ! License::is_active() ) {
			return 'license';
		}

		try {
			return (int) Db::value( "SELECT COUNT(*) FROM {catalogs} WHERE status = 'failed'" ) > 0 ? 'catalog' : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
