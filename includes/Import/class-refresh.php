<?php
/**
 * Asks the hub for one new supplier catalog, then starts the shop import only after that catalog is ready.
 *
 * The hub already queues the fetch, keeps the supplier rate limit and joins a download that is already
 * on its way. This class only waits for that result. A failed or missing download leaves the last catalog
 * and the shop products as they are.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Catalog;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Refresh {

	public const HOOK = 'cbc_catalog_refresh';

	private const WAIT = 20;

	/**
	 * @return void
	 */
	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'tick' ), 10, 1 );
	}

	/**
	 * Whether a refresh is still waiting for the new catalog.
	 */
	public static function running( string $supplier ): bool {
		$state = self::get( $supplier );

		return null !== $state && 'running' === $state['status'];
	}

	/**
	 * Drops the refresh card. A shop import that starts on its own must not stay behind it.
	 */
	public static function clear( string $supplier ): void {
		delete_option( self::option( $supplier ) );
	}

	/**
	 * Progress card while the new catalog is still on its way, or the failure that stopped it.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function card( string $supplier ): ?array {
		$state = self::get( $supplier );

		if ( null === $state || ! in_array( $state['status'], array( 'running', 'failed' ), true ) ) {
			return null;
		}

		$running = 'running' === $state['status'];
		$percent = $running ? (int) $state['percent'] : 0;
		$soft    = $running && $percent < 1;

		return array(
			'status'      => $running ? Import::RUNNING : Import::FAILED,
			'kind'        => Import::REFRESH,
			'label'       => __( 'Osvježi katalog i sinkroniziraj', 'connect-by-code' ),
			'busy'        => $running,
			'percent'     => $percent,
			'soft'        => $soft,
			'total'       => 0,
			'done'        => 0,
			'created'     => 0,
			'updated'     => 0,
			'unchanged'   => 0,
			'skipped'     => 0,
			'failed'      => 0,
			'removed'     => 0,
			'phase'       => (string) $state['message'],
			'phase_key'   => 'refresh',
			'follow'      => false,
			'media'       => array( 'waiting' => 0 ),
			'elapsed'     => Format::duration( max( 0, time() - (int) $state['started_at'] ) ),
			'remaining'   => '—',
			'finished_at' => (int) $state['finished_at'],
			'finished'    => Format::moment( (int) $state['finished_at'] ),
		);
	}

	/**
	 * Continues a refresh when the open page asks, if the background step has not just asked the hub.
	 */
	public static function nudge( string $supplier ): void {
		$state = self::get( $supplier );

		if ( null === $state || 'running' !== $state['status'] || time() < (int) $state['checked_at'] + 15 ) {
			return;
		}

		self::tick( $supplier );
	}

	/**
	 * join when this refresh is already waiting, busy when a shop import is, otherwise open.
	 */
	public static function hold( string $supplier ): string {
		if ( self::running( $supplier ) ) {
			return 'join';
		}

		if ( Import::busy( $supplier ) ) {
			return 'busy';
		}

		return 'open';
	}

	/**
	 * Queues one catalog refresh. A second click joins the one already waiting.
	 *
	 * @return true|\WP_Error
	 */
	public static function request( string $supplier ) {
		if ( ! License::is_active() ) {
			return new \WP_Error( 'license', __( 'Licenca nije aktivna.', 'connect-by-code' ) );
		}

		if ( ! Slots::active( $supplier ) ) {
			return new \WP_Error( 'paused', __( 'Dobavljač je pauziran. Nastavi ga u postavkama dobavljača.', 'connect-by-code' ) );
		}

		$hold = self::hold( $supplier );

		if ( 'join' === $hold ) {
			return true;
		}

		if ( 'busy' === $hold ) {
			return new \WP_Error( 'busy', __( 'Sinkronizacija je već u tijeku.', 'connect-by-code' ) );
		}

		$current = Catalog::get( $supplier );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$baseline = (int) ( $current['catalog']['refreshed_at'] ?? 0 );

		self::save(
			$supplier,
			array(
				'status'      => 'running',
				'baseline'    => $baseline,
				'started_at'  => time(),
				'checked_at'  => time(),
				'finished_at' => 0,
				'percent'     => 0,
				'message'     => __( 'Priprema sinkronizacije...', 'connect-by-code' ),
			)
		);

		$queued = Catalog::refresh( $supplier, array( 'manual' => true ) );

		if ( is_wp_error( $queued ) ) {
			self::fail( $supplier, $queued->get_error_message() );

			return $queued;
		}

		$token = is_array( $queued['refresh'] ?? null ) ? (string) $queued['refresh']['token'] : '';

		if ( '' === $token ) {
			self::fail( $supplier, __( 'Novi dohvat nije potvrđen. Postojeći podaci su sačuvani.', 'connect-by-code' ) );

			return new \WP_Error( 'refresh', __( 'Novi dohvat nije potvrđen. Postojeći podaci su sačuvani.', 'connect-by-code' ) );
		}

		$state          = self::get( $supplier );
		$state          = is_array( $state ) ? $state : array();
		$state['token'] = $token;
		self::save( $supplier, $state );
		self::schedule( $supplier, self::WAIT );

		return true;
	}

	/**
	 * One look at the hub catalog. The shop import starts only after this refresh is ready.
	 */
	public static function tick( string $supplier ): void {
		$state = self::get( $supplier );

		if ( null === $state || 'running' !== $state['status'] ) {
			return;
		}

		if ( ! License::is_active() ) {
			self::fail( $supplier, __( 'Licenca nije aktivna. Postojeći podaci su sačuvani.', 'connect-by-code' ) );

			return;
		}

		if ( ! Slots::active( $supplier ) ) {
			self::fail( $supplier, __( 'Dobavljač je pauziran. Postojeći podaci su sačuvani.', 'connect-by-code' ) );

			return;
		}

		$current = Catalog::get( $supplier );

		if ( is_wp_error( $current ) ) {
			if ( in_array( $current->get_error_code(), array( 'paused', 'license', 'not_connected' ), true ) ) {
				self::fail( $supplier, $current->get_error_message() );

				return;
			}

			$state['checked_at'] = time();
			self::save( $supplier, $state );
			self::schedule( $supplier, self::WAIT );

			return;
		}

		$catalog = is_array( $current['catalog'] ?? null ) ? $current['catalog'] : array();
		$step    = self::outcome( $catalog, (string) ( $state['token'] ?? '' ) );

		if ( 'sync' === $step ) {
			$state['status'] = 'handoff';
			self::save( $supplier, $state );
			self::clear( $supplier );
			Import::start( $supplier, Import::FULL );

			if ( ! Import::busy( $supplier ) ) {
				self::fail( $supplier, __( 'Sinkronizacija nije pokrenuta. Postojeći podaci su sačuvani.', 'connect-by-code' ) );
			}

			return;
		}

		if ( 'failed' === $step || 'unconfirmed' === $step ) {
			$message = 'failed' === $step ? trim( (string) ( $catalog['message'] ?? '' ) ) : '';

			self::fail(
				$supplier,
				'' !== $message ? $message : __( 'Novi katalog nije preuzet. Postojeći podaci su sačuvani.', 'connect-by-code' )
			);

			return;
		}

		$state['checked_at'] = time();
		$state['percent']    = self::percent( $catalog );
		$state['message']    = self::phrase( $catalog );
		self::save( $supplier, $state );
		self::schedule( $supplier, self::WAIT );
	}

	/**
	 * WooCommerce starts only after the hub confirms this request's supplier fetch.
	 * A moved catalog time, on its own, is not that confirmation. Waiting is not a failure.
	 *
	 * @param array<string, mixed> $catalog
	 */
	public static function outcome( array $catalog, string $token ): string {
		$refresh = $catalog['refresh'] ?? null;

		if ( ! is_array( $refresh ) || '' === $token || (string) ( $refresh['token'] ?? '' ) !== $token ) {
			return 'wait';
		}

		if ( ! empty( $refresh['fetched'] ) && 'ready' === (string) ( $refresh['status'] ?? '' ) ) {
			return 'sync';
		}

		if ( 'failed' === (string) ( $refresh['status'] ?? '' ) ) {
			return 'failed';
		}

		return 'wait';
	}

	/**
	 * @param array<string, mixed> $catalog
	 */
	public static function phrase( array $catalog ): string {
		$status = (string) ( $catalog['status'] ?? '' );

		if ( 'waiting' === $status ) {
			return __( 'Čekanje na dopušteni termin...', 'connect-by-code' );
		}

		if ( 'loading' === $status && (int) ( $catalog['progress'] ?? 0 ) >= 50 ) {
			return __( 'Obrada podataka o proizvodima...', 'connect-by-code' );
		}

		if ( 'loading' === $status ) {
			return __( 'Preuzimanje novih podataka od dobavljača...', 'connect-by-code' );
		}

		return __( 'Priprema sinkronizacije...', 'connect-by-code' );
	}

	/**
	 * @param array<string, mixed> $catalog
	 */
	public static function percent( array $catalog ): int {
		if ( 'loading' !== ( $catalog['status'] ?? '' ) ) {
			return 0;
		}

		return min( 99, max( 0, (int) ( $catalog['progress'] ?? 0 ) ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function get( string $supplier ): ?array {
		$state = get_option( self::option( $supplier ) );

		if ( ! is_array( $state ) || ! isset( $state['status'], $state['baseline'] ) ) {
			return null;
		}

		return $state + array(
			'started_at'  => 0,
			'checked_at'  => 0,
			'finished_at' => 0,
			'percent'     => 0,
			'message'     => '',
		);
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function save( string $supplier, array $state ): void {
		update_option( self::option( $supplier ), $state, false );
	}

	private static function fail( string $supplier, string $message ): void {
		$state = self::get( $supplier );

		self::save(
			$supplier,
			array(
				'status'      => 'failed',
				'baseline'    => null === $state ? 0 : (int) $state['baseline'],
				'started_at'  => null === $state ? time() : (int) $state['started_at'],
				'checked_at'  => time(),
				'finished_at' => time(),
				'percent'     => 0,
				'message'     => $message,
			)
		);
	}

	private static function schedule( string $supplier, int $delay ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$args = array( 'supplier' => $supplier );

		if ( function_exists( 'as_next_scheduled_action' ) && false !== as_next_scheduled_action( self::HOOK, $args, Import::GROUP ) ) {
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, Import::GROUP );
	}

	private static function option( string $supplier ): string {
		return 'cbc_catalog_refresh_' . $supplier;
	}
}
