<?php
/**
 * Tries the stored credentials with one light supplier call and records the result.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Suppliers\Also;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Msan;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Connection_Check {

	public function run( array $payload, int $attempt ): void {
		$id = (int) ( $payload['connection'] ?? 0 );
		Worker::guard( $id );
		$check      = (string) ( $payload['check'] ?? '' );
		$connection = Connections::by_id( $id );

		if ( null === $connection || $check !== $connection['check_token'] ) {
			return;
		}

		$supplier = Registry::get( (string) $connection['supplier'] );

		if ( null === $supplier ) {
			self::failed( $id, $check, 'supplier', 'Ovaj dobavljač još nije dostupan.' );

			return;
		}

		try {
			if ( $supplier instanceof Also || $supplier instanceof Custom || $supplier instanceof Msan ) {
				$supplier->check( Connections::credentials( $connection ), $id );
			} else {
				$supplier->check( Connections::credentials( $connection ) );
			}
		} catch ( Supplier_Error $error ) {
			// The supplier asked for a pause (a busy server, 429): the check waits for the moment the
			// regulator keeps, without using an attempt, and the connection never reads as failed.
			if ( $error->retry && in_array( $error->reason, array( 'supplier_busy', 'rate' ), true ) ) {
				$wait = max( 60, Calls::next() );

				Connections::mark( $id, $check, Connections::CHECKING, null, Calls::explained( $error->getMessage() ) );

				throw new Retry_Later( $wait, $error->getMessage() );
			}

			if ( $error->retry && $attempt < Queue::MAX_ATTEMPTS ) {
				Connections::mark( $id, $check, Connections::CHECKING, $error->reason, Calls::explained( Calls::retrying( $error, Queue::retry_delay( $attempt ) ) ) );

				throw $error;
			}

			self::failed( $id, $check, $error->reason, Calls::explained( Catalogs::kept( $id, $error->getMessage(), $error->reason ) ) );

			return;
		} catch ( Retry_Later $later ) {
			// A wait (the supplier's interval, the license, the move from the old hub, a call under way): the
			// queue starts the check again on time without using an attempt. The check says why it waits,
			// unless it waits out the backoff of its own failure: that message (the real cause and the same
			// moment) stays.
			$now = Connections::by_id( $id );

			if ( null === $now || Connections::CHECKING !== (string) $now['status'] || '' === (string) $now['error'] ) {
				Connections::mark( $id, $check, Connections::CHECKING, null, $later->getMessage() );
			}

			throw $later;
		} catch ( \Throwable $error ) {
			if ( $attempt >= Queue::MAX_ATTEMPTS ) {
				self::failed( $id, $check, 'server_error', 'Provjera nije uspjela zbog neočekivane greške u obradi na ovoj trgovini.' );
			}

			throw $error;
		}

		if ( Connections::mark( $id, $check, Connections::CONNECTED ) ) {
			Events::add( $id, 'connection.ok' );

			if ( Custom::is( (string) $connection['supplier'] ) && Custom_File::plain( Connections::credentials( $connection ) ) ) {
				Events::add( $id, 'connection.plain', 'Izvor se preuzima nešifriranom vezom (HTTP ili anonimni FTP). Podaci se mogu pročitati ili izmijeniti na putu; koristi HTTPS, FTPS ili SFTP ako ga dobavljač nudi.' );
			}

			// An own supplier's catalog is built right away (2.1.8, no "Ključevi kataloga" step): the
			// categories from the recommended field until the shop picks another on the Kategorije tab;
			// brand, stock and prices come from the Polja mapping.
			if ( Custom::is( (string) $connection['supplier'] ) ) {
				Custom_Catalog::first_map( $id );
			}

			Catalogs::queue( $id );
		}
	}

	public static function failed( int $id, string $check, string $reason, string $message ): void {
		if ( Connections::mark( $id, $check, Connections::FAILED, $reason, $message ) ) {
			Events::add( $id, 'connection.error', $message, $reason );
		}
	}

	/**
	 * A failed custom connection that never finished the wizard is removed once the shop has read the error.
	 * Until then the row exists so the wizard can show why the login was refused.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function abandon( array $connection ): void {
		if ( ! Custom::is( (string) ( $connection['supplier'] ?? '' ) ) ) {
			return;
		}

		if ( Connections::FAILED !== (string) ( $connection['status'] ?? '' ) ) {
			return;
		}

		if ( null !== ( $connection['configured_at'] ?? null ) ) {
			return;
		}

		Connections::remove( (int) $connection['id'] );
	}
}
