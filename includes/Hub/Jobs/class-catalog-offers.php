<?php
/**
 * Price and stock between full refreshes, from the supplier's price list alone.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

class Catalog_Offers {

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );
		$catalog    = Catalogs::find( $id );

		if ( null === $connection || null === $catalog || Connections::CONNECTED !== $connection['status'] || null === $catalog['refreshed_at'] ) {
			return;
		}

		Worker::guard( $id );

		// A catalog under way does not hold the price list back: it reads pinned copies of its files
		// (Files::pin()), and its rows never replace a price read later (Product_Writer::OLDER). The list
		// writes between the catalog's slices (Catalogs::writing() is one writer at a time). Only on a host
		// without hard links it waits, since a new download would change the files the catalog reads.
		if ( Run::unpinned( $id ) ) {
			throw new Retry_Later( 60, 'Katalog se upravo osvježava.' );
		}

		$source = Registry::catalog( (string) $connection['supplier'] );

		if ( null === $source ) {
			return;
		}

		Catalogs::writing( $id, true );

		$changed = 0;

		try {
			$changed = $source->refresh_offers( $id, Connections::credentials( $connection ) );

			Db::run( 'UPDATE {catalogs} SET offers_at = UTC_TIMESTAMP() WHERE connection_id = ?', array( $id ) );
		} catch ( Supplier_Error $error ) {
			if ( $error->retry && $attempt < Queue::MAX_ATTEMPTS ) {
				throw $error;
			}

			Catalogs::offers_failed( $id, $error->reason, $error->getMessage() );

			return;
		} catch ( Retry_Later $wait ) {
			throw $wait;
		} catch ( \Throwable $error ) {
			if ( $attempt >= Queue::MAX_ATTEMPTS ) {
				Catalogs::offers_failed( $id, 'server_error', 'Cijene i zalihe nisu preuzete zbog neočekivane greške u obradi na ovoj trgovini.' );
			}

			throw $error;
		} finally {
			// A catalog under way keeps its mark: the shop reads its rows again until it ends.
			Catalogs::writing( $id, false, ! Run::running( $id ) );
		}

		Catalogs::offers_recovered( $id );

		// The shop writes the changed prices and stock now, not at its next quarter-hour check.
		if ( $changed > 0 ) {
			Import::offers_soon( (string) $connection['supplier'] );
		}
	}
}
