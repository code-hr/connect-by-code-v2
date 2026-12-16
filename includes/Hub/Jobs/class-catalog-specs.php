<?php
/**
 * Technical specifications after the catalog. The wizard does not wait for them. They wait while the
 * catalog refreshes, which they read, and a long read goes on in slices (Run).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Slice_Pause;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Registry;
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
}
