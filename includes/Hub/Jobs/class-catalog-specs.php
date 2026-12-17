<?php
/**
 * Technical specifications after the catalog. The wizard does not wait for them. They wait while the
 * catalog refreshes, which they read, and a long read goes on in slices (Run).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Slice_Pause;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Specs_By_Choice;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Catalog_Specs {

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );
		$catalog    = Catalogs::find( $id );

		if ( null === $connection || null === $catalog || Connections::CONNECTED !== $connection['status'] || null === $catalog['refreshed_at'] ) {
			return;
		}

		Worker::guard( $id );

		$source = Registry::catalog( (string) $connection['supplier'] );

		if ( null === $source ) {
			return;
		}

		// After the shop chose, only a mapping that takes specifications or details is worth a call or a
		// file read; before that, the wizard's sample wants them.
		$settings = json_decode( (string) ( $connection['settings'] ?? '' ), true );
		$settings = is_array( $settings ) ? $settings : array();

		if ( array() !== ( is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array() ) && ! Feed::wants_details( $settings ) ) {
			Store::specs_done( $id );

			return;
		}

		if ( Catalogs::busy( $id ) ) {
			throw new Retry_Later( 120, 'Katalog se upravo osvježava.' );
		}

		Catalogs::writing( $id, true );
		Run::open( $id, Run::SPECS );

		$paused = false;

		try {
			$source->refresh_specs( $id, Connections::credentials( $connection ) );
		} catch ( Slice_Pause $pause ) {
			$paused = true;

			throw $pause;
		} catch ( Supplier_Error $error ) {
			if ( $error->retry && $attempt < Queue::MAX_ATTEMPTS ) {
				throw $error;
			}
		} finally {
			Catalogs::writing( $id, false, ! $paused );
			Run::close();
		}

		Run::finish( $id, Run::SPECS );
	}

	/**
	 * An import created products of a supplier whose details come item by item: their details follow now,
	 * not with the next catalog. Only when the mapping takes them and no run is waiting already.
	 */
	public static function soon( string $supplier ): void {
		$connection = Connections::find( $supplier );

		if ( null === $connection || Connections::CONNECTED !== $connection['status'] || ! Registry::catalog( $supplier ) instanceof Specs_By_Choice ) {
			return;
		}

		$settings = json_decode( (string) ( $connection['settings'] ?? '' ), true );
		$payload  = array( 'connection' => (int) $connection['id'] );

		if ( ! is_array( $settings ) || ! Feed::wants_details( $settings ) || Queue::pending( 'catalog_specs', $payload ) ) {
			return;
		}

		Queue::push( 'catalog_specs', $payload );
	}
}
