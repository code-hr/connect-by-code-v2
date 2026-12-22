<?php
/**
 * The hub's contract, answered inside this shop.
 *
 * V1 asked hub.code.hr for its suppliers, connections, catalogs and events. The plugin keeps the
 * same paths and answers (Hub_Client), and this class answers them here, from this shop's own
 * data: no other server, no token. A path not answered yet is an error the screens already show.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Api\Catalog;
use ConnectByCode\Hub\Api\Connections as Connection_Api;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Import\Import;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Slots as Shop_Slots;

defined( 'ABSPATH' ) || exit;

class Local_Hub {

	/** A queued job of the plugin this much past its time means the background jobs do not run. */
	private const LATE = 15 * MINUTE_IN_SECONDS;

	/** Catalog calls on /v1/connections/{supplier}/{action}: method and action => Api\Catalog method. */
	private const CATALOG = array(
		'GET catalog'   => 'show',
		'POST catalog'  => 'refresh',
		'POST brands'   => 'brands',
		'POST settings' => 'save',
		'GET products'  => 'products',
		'GET skus'      => 'skus',
		'GET changes'   => 'changes',
		'GET held'      => 'held_show',
		'POST held'     => 'held_save',
		'POST intake'   => 'intake',
		'POST items'    => 'items',
		'POST schedule' => 'schedule',
	);

	/**
	 * @param array<string, mixed>|null $data The request body.
	 * @return array<string, mixed>|\WP_Error The answer, as the hub gave it.
	 */
	public static function handle( string $method, string $path, ?array $data ) {
		$route = rtrim( (string) strtok( $path, '?' ), '/' );
		$query = array();

		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );

		// Each call stands for one request to the hub: the plan's slots are read again, also in a long job.
		Slots::forget();

		try {
			$answer = self::route( $method, $route, $query, $data ?? array() );
		} catch ( Http_Error $error ) {
			return self::failure( $error->status, $error->error, $error->getMessage() );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the hub logged its server errors the same way.
			error_log( 'Connect by CODE. local hub ' . $method . ' ' . $route . ': ' . $error->getMessage() );

			return self::failure( 500, 'server_error', '' );
		}

		if ( null === $answer ) {
			return new \WP_Error( 'local_pending', __( 'Ova radnja još nije dostupna.', 'connect-by-code' ) );
		}

		// The shop read the hub's JSON: objects become arrays, as they did there.
		$json = json_encode( $answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return false === $json ? self::failure( 500, 'server_error', '' ) : json_decode( $json, true );
	}

	/**
	 * A file the hub served (a supplier's private image) straight into $file.
	 *
	 * @return true|\WP_Error
	 */
	public static function download( string $path, string $file ) {
		$route = rtrim( (string) strtok( $path, '?' ), '/' );
		$query = array();

		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
		Slots::forget();

		try {
			if ( ! preg_match( '#^/v1/connections/([a-z0-9_-]+)/image$#', $route, $match ) ) {
				throw new Http_Error( 404, 'not_found', '' );
			}

			( new Catalog( $query, array() ) )->image( $match[1], $file );

			return true;
		} catch ( Http_Error $error ) {
			$out = self::failure( $error->status, $error->error, $error->getMessage() );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the hub logged its server errors the same way.
			error_log( 'Connect by CODE. local hub GET ' . $route . ': ' . $error->getMessage() );

			$out = self::failure( 500, 'server_error', '' );
		}

		wp_delete_file( $file );

		return $out;
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|null Null for a call answered from P3 on.
	 */
	private static function route( string $method, string $route, array $query, array $input ): ?array {
		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)/([a-z]+)$#', $route, $match ) && isset( self::CATALOG[ $method . ' ' . $match[2] ] ) ) {
			$action = self::CATALOG[ $method . ' ' . $match[2] ];

			return ( new Catalog( $query, $input ) )->$action( $match[1] );
		}

		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)/sources/([a-z0-9]+)/check$#', $route, $match ) && 'POST' === $method ) {
			return Connection_Api::check_source( $match[1], $match[2] );
		}

		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)/keys$#', $route, $match ) && 'POST' === $method ) {
			return Connection_Api::keys( $match[1], $input );
		}

		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)/pause$#', $route, $match ) && 'POST' === $method ) {
			return self::pause( $match[1], ! empty( $input['paused'] ) );
		}

		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)$#', $route, $match ) && 'DELETE' === $method ) {
			return self::delete( $match[1] );
		}

		if ( preg_match( '#^/v1/connections/([a-z0-9_-]+)$#', $route, $match ) && 'GET' === $method ) {
			return Connection_Api::show( $match[1] );
		}

		switch ( $method . ' ' . $route ) {
			case 'GET /v1/health':
				return array(
					'ok'      => true,
					'version' => CBC_VERSION,
					'worker'  => array( 'alive' => self::alive() ),
				);

			case 'GET /v1/suppliers':
				return array(
					'ok'        => true,
					'suppliers' => Registry::describe_all(),
				);

			case 'POST /v1/connections':
				return Connection_Api::save( $input );

			case 'GET /v1/site':
				self::site();

				return array(
					'ok'          => true,
					'site'        => array( 'host' => self::host() ),
					'connections' => Connections::views(),
				);

			case 'POST /v1/site/keep':
				return self::keep( $input );

			case 'GET /v1/site/events':
				self::site();

				$events = Events::after( max( 0, (int) ( $query['after'] ?? 0 ) ) );

				return array(
					'ok'     => true,
					'events' => $events,
					'more'   => count( $events ) === Events::PAGE,
				);
		}

		return null;
	}

	/**
	 * POST /v1/connections/{supplier}/pause {paused: bool}
	 * The shop pauses a supplier or lets it work again. A resume needs a free slot on the plan.
	 *
	 * @return array<string, mixed>
	 */
	private static function pause( string $supplier, bool $paused ): array {
		self::site();

		$connection = Connections::find( $supplier );

		if ( null === $connection ) {
			throw new Http_Error( 404, 'connection', 'Ovaj dobavljač još nije povezan.' );
		}

		if ( ! $paused && (int) $connection['paused'] && ! Slots::room( $supplier ) ) {
			throw new Http_Error( 403, 'limit', sprintf( 'Tvoj plan dopušta %d dobavljača. Za ovog pauziraj ili obriši jednog od ostalih.', Shop_Slots::limit() ) );
		}

		Connections::pause( (int) $connection['id'], $paused );

		return array(
			'ok'          => true,
			'connections' => Connections::views(),
		);
	}

	/**
	 * DELETE /v1/connections/{supplier}
	 * Removes the connection with its catalog and events.
	 *
	 * @return array<string, mixed>
	 */
	private static function delete( string $supplier ): array {
		self::site();

		$connection = Connections::find( $supplier );

		if ( null !== $connection ) {
			Connections::remove( (int) $connection['id'] );
		}

		return array(
			'ok'          => true,
			'connections' => Connections::views(),
		);
	}

	/**
	 * POST /v1/site/keep {suppliers: [id, ...]}
	 * The suppliers the shop keeps working when its plan allows fewer than it has. The others wait paused.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function keep( array $input ): array {
		self::site();

		$chosen = array_values( array_unique( array_map( 'strval', array_filter( is_array( $input['suppliers'] ?? null ) ? $input['suppliers'] : array(), 'is_scalar' ) ) ) );
		$limit  = Shop_Slots::limit();

		if ( $limit > 0 && count( $chosen ) > $limit ) {
			throw new Http_Error( 422, 'limit', sprintf( 'Tvoj plan dopušta %d dobavljača.', $limit ) );
		}

		$ids = array();

		foreach ( Connections::all() as $connection ) {
			if ( in_array( (string) $connection['supplier'], $chosen, true ) && Slots::holds( $connection ) ) {
				$ids[] = (int) $connection['id'];
			}
		}

		if ( count( $ids ) !== count( $chosen ) ) {
			throw new Http_Error( 422, 'supplier', 'Odabrani dobavljač nije povezan.' );
		}

		Connections::keep( $ids );

		return array(
			'ok'          => true,
			'connections' => Connections::views(),
		);
	}

	/**
	 * The hub answered only a shop it knew: one with a license key.
	 *
	 * @throws Http_Error Without a license.
	 */
	private static function site(): void {
		if ( ! License::has_license() ) {
			throw new Http_Error( 401, 'token' );
		}
	}

	private static function host(): string {
		return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	/**
	 * The error as Hub_Client made it from the hub's answer.
	 */
	private static function failure( int $status, string $error, string $message ): \WP_Error {
		return new \WP_Error(
			'' !== $error ? sanitize_key( $error ) : 'hub_status',
			'' !== $message ? sanitize_text_field( $message ) : sprintf(
				/* translators: %d: HTTP status code */
				__( 'Server je vratio grešku %d.', 'connect-by-code' ),
				$status
			),
			array( 'status' => $status )
		);
	}

	/**
	 * Whether WP-Cron and Action Scheduler run the plugin's jobs: none of them waits long past its time.
	 */
	private static function alive(): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$late = as_get_scheduled_actions(
			array(
				'group'    => Import::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'date'     => gmdate( 'Y-m-d H:i:s', time() - self::LATE ),
				'per_page' => 1,
			),
			'ids'
		);

		return array() === $late;
	}
}
