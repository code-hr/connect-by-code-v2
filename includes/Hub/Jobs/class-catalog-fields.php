<?php
/**
 * Learns a connection's source fields from the files it already downloaded: once after an update, so the
 * mapping lists every field without waiting for the next refresh. A long read goes on in the next slice,
 * after the records the last one read. Downloaded files are read locally; a per item source without a
 * stored answer is learned from one representative item (items(), also after every catalog refresh).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Suppliers\Catalog_Source;
use ConnectByCode\Hub\Suppliers\Per_Item_Source;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Supplier_Error;

defined( 'ABSPATH' ) || exit;

class Catalog_Fields {

	/** Seconds one slice may take; the next slice goes on after the records this one read. */
	private const SECONDS = 20;

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );
		$source     = null === $connection ? null : Registry::catalog( (string) $connection['supplier'] );

		if ( null === $source ) {
			return;
		}

		$registry = new Field_Registry( $id, (int) ( $payload['skip'] ?? 0 ) );
		$registry->until( microtime( true ) + self::SECONDS );

		if ( ! $source->scan_fields( $id, $registry ) ) {
			Queue::push(
				'catalog_fields',
				array(
					'connection' => $id,
					'skip'       => $registry->records(),
				)
			);

			return;
		}

		if ( Connections::CONNECTED === $connection['status'] ) {
			self::items( $id, $source, Connections::credentials( $connection ) );
		}
	}

	/**
	 * Fields of the connection's per item sources from one whole answer each (Per_Item_Source), whether
	 * or not the mapping uses them yet. At most one request per source, through the call regulator; a
	 * supplier that does not answer now leaves the registry as it is, and the next catalog refresh tries
	 * again. Regular processing adds what later answers carry.
	 *
	 * @param array<string, string> $credentials
	 */
	public static function items( int $id, Catalog_Source $source, array $credentials ): void {
		if ( ! $source instanceof Per_Item_Source ) {
			return;
		}

		try {
			$answers = $source->item_sample( $id, $credentials );
		} catch ( Supplier_Error | Retry_Later $error ) {
			return;
		}

		$registry = new Field_Registry( $id );

		foreach ( $answers as $source_id => $paths ) {
			$registry->see( Source_Fields::data( $paths, (string) $source_id ) );
		}

		$registry->save();
	}
}
