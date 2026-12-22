<?php
/**
 * Downloads and normalizes a connection's catalog, then queues the specifications.
 * The wizard follows the stages through the catalog row. A long catalog goes on in slices (Run): the
 * row stays loading and shops keep reading from the start of the refresh until it is done.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Slice_Pause;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

class Catalog_Refresh {

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );

		if ( null === $connection || null === Catalogs::find( $id ) ) {
			return;
		}

		Worker::guard( $id );

		if ( Connections::CONNECTED !== $connection['status'] ) {
			self::failed( $id, 'Veza s dobavljačem nije aktivna. Poveži ga ponovo.', 'not_connected' );

			return;
		}

		$source = Registry::catalog( (string) $connection['supplier'] );

		if ( null === $source ) {
			self::failed( $id, 'Katalog ovog dobavljača još nije dostupan.', 'supplier' );

			return;
		}

		if ( Queue::running( 'catalog_offers', array( 'connection' => $id ) ) ) {
			throw new Retry_Later( 60, 'Cjenik se upravo osvježava.' );
		}

		// The first saved mapping is still renaming the catalog's rows (Custom_Identity): a refresh not yet
		// started waits; one already writing (a later slice) goes on, and the renaming waits for it.
		if ( null !== ( $connection['identity_at'] ?? null ) && null === ( Catalogs::find( $id )['writing_at'] ?? null ) ) {
			throw new Retry_Later( 30, 'Pripremam šifre proizvoda.' );
		}

		if ( null !== ( $connection['stock_at'] ?? null ) && null === ( Catalogs::find( $id )['writing_at'] ?? null ) ) {
			throw new Retry_Later( 30, 'Primjenjujem pravila zalihe.' );
		}

		$stage = static function ( string $stage, int $progress, string $message ) use ( $id ): void {
			Worker::guard( $id );
			Catalogs::mark( $id, Catalogs::LOADING, $stage, $progress, $message );
		};

		Catalogs::writing( $id, true );
		Run::open( $id, Run::CATALOG );

		$paused = false;

		try {
			$source->refresh( $id, Connections::credentials( $connection ), $stage );
		} catch ( Slice_Pause $pause ) {
			$paused = true;

			throw $pause;
		} catch ( Retry_Later $wait ) {
			$current = (array) Catalogs::find( $id );

			Catalogs::mark( $id, Catalogs::WAITING, (string) ( $current['stage'] ?? '' ), (int) ( $current['progress'] ?? 0 ), $wait->getMessage() );

			throw $wait;
		} catch ( Supplier_Error $error ) {
			if ( $error->retry && $attempt < Queue::MAX_ATTEMPTS ) {
				Catalogs::mark(
					$id,
					Catalogs::WAITING,
					'',
					0,
					Calls::explained( Calls::retrying( $error, Queue::retry_delay( $attempt ) ) ),
					$error->reason
				);

				throw $error;
			}

			self::failed( $id, $error->getMessage(), $error->reason );

			return;
		} catch ( \Throwable $error ) {
			if ( $attempt >= Queue::MAX_ATTEMPTS ) {
				self::failed( $id, 'Katalog nije preuzet zbog neočekivane greške u obradi na ovoj trgovini.', 'server_error' );
			}

			throw $error;
		} finally {
			Catalogs::writing( $id, false, ! $paused );
			Run::close();
		}

		Run::finish( $id, Run::CATALOG );

		// Fields of per item sources, from a representative item when none is stored, in a job of their own:
		// queued before the catalog is ready, so the wizard never sees a ready catalog without it.
		Catalog_Fields::queue_items( $id, $source );
		Catalogs::mark( $id, Catalogs::READY, '', 100 );

		// The whole catalog was read: fields no read met for a month leave the register, unless mapped.
		$settings = json_decode( (string) ( $connection['settings'] ?? '' ), true );
		Field_Registry::prune(
			$id,
			array_values( array_diff( array_map( 'strval', array_keys( $source->sources( Connections::credentials( $connection ) ) ) ), array( Source_Fields::PER_ITEM ) ) ),
			array_map( 'strval', array_keys( array_filter( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() ) ) )
		);

		$catalog = (array) Catalogs::find( $id );
		$counts  = array(
			'products'   => (int) ( $catalog['products'] ?? 0 ),
			'categories' => (int) ( $catalog['categories'] ?? 0 ),
		);

		// A held drop (Store::finish()) is a problem the merchant has to see; prices and stock still go on.
		if ( null !== ( $catalog['held_seen'] ?? null ) ) {
			Events::add( $id, 'catalog.error', Store::held_message( (int) $catalog['held_products'], (int) $catalog['held_gone'], $counts['products'] ), 'shrink' );
		} else {
			Events::add( $id, 'catalog.ok', '', '', $counts );
		}

		Catalogs::offers_recovered( $id );

		// Prices and stock the catalog carries go to the shop now, then the content it changed.
		Import::offers_soon( (string) $connection['supplier'] );
		Import::changes_soon( (string) $connection['supplier'] );

		self::queue_specs( $id );
		Catalogs::again( $id );
	}

	public static function failed( int $id, string $message, string $reason ): void {
		$message = Catalogs::kept( $id, $message, $reason );

		Catalogs::abandon( $id );
		Catalogs::mark( $id, Catalogs::FAILED, '', 0, $message, $reason );
		Events::add( $id, 'catalog.error', Calls::explained( $message ), $reason );
		Catalogs::again( $id );
	}

	private static function queue_specs( int $id ): void {
		$payload = array( 'connection' => $id );

		if ( Queue::pending( 'catalog_specs', $payload ) ) {
			return;
		}

		// A new catalog is read from the start; a specification read under way goes on.
		if ( ! Queue::running( 'catalog_specs', $payload ) ) {
			Run::finish( $id, Run::SPECS );
		}

		Queue::push( 'catalog_specs', $payload );
	}
}
