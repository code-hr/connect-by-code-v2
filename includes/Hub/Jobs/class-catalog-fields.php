<?php
/**
 * Learns a connection's source fields from the files it already downloaded: once after an update, so the
 * mapping lists every field without waiting for the next refresh. A long read goes on in the next slice,
 * after the records the last one read. Downloaded files are read locally.
 *
 * A per item source without a stored answer is learned from a representative item in a job of its own
 * (payload items, queued by every catalog refresh before the catalog is ready): the catalog never waits
 * for it, the wizard shows its state (state()) and asks again for the fields once it is done.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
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

	/** A wait of the call regulator up to this long (same call running, a busy lock) is waited out; a longer one leaves it to the next refresh. */
	private const WAIT = 60;

	/** Field states of the per item sources for the wizard. */
	public const LOADING = 'loading';
	public const MISSING = 'missing';

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );
		$source     = null === $connection ? null : Registry::catalog( (string) $connection['supplier'] );

		if ( null === $source ) {
			return;
		}

		if ( ! empty( $payload['items'] ) ) {
			if ( Connections::CONNECTED === $connection['status'] ) {
				self::items( $id, $source, Connections::credentials( $connection ) );
			}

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

		self::queue_items( $id, $source );
	}

	/**
	 * The job that learns the per item fields, once: never a second copy of one waiting or running.
	 */
	public static function queue_items( int $id, ?Catalog_Source $source ): void {
		$payload = self::items_payload( $id );

		if ( ! $source instanceof Per_Item_Source || Queue::pending( 'catalog_fields', $payload ) || Queue::running( 'catalog_fields', $payload ) ) {
			return;
		}

		Queue::push( 'catalog_fields', $payload );
	}

	/**
	 * State of the per item fields for the wizard: '' when learned or the supplier has none, LOADING while
	 * their job waits or runs, MISSING when no answer is known yet (the next catalog refresh tries again).
	 */
	public static function state( int $id, ?Catalog_Source $source ): string {
		if ( ! $source instanceof Per_Item_Source ) {
			return '';
		}

		if ( null !== Db::value( 'SELECT 1 FROM {catalog_fields} WHERE connection_id = ? AND source = ? LIMIT 1', array( $id, Source_Fields::PER_ITEM ) ) ) {
			return '';
		}

		$payload = self::items_payload( $id );

		return Queue::pending( 'catalog_fields', $payload ) || Queue::running( 'catalog_fields', $payload ) ? self::LOADING : self::MISSING;
	}

	/**
	 * @return array{connection: int, items: int}
	 */
	private static function items_payload( int $id ): array {
		return array(
			'connection' => $id,
			'items'      => 1,
		);
	}

	/**
	 * Fields of the connection's per item sources from one whole answer each (Per_Item_Source), whether
	 * or not the mapping uses them yet. A few requests at most (item_sample()), each through the call
	 * regulator. A short wait of the regulator is waited out by the job; a supplier that does not answer
	 * now, or a longer wait, leaves the registry as it is and the next catalog refresh tries again.
	 * Regular processing adds what later answers carry.
	 *
	 * @param array<string, string> $credentials
	 * @throws Retry_Later A short wait of the call regulator: the job goes on after it.
	 */
	public static function items( int $id, Catalog_Source $source, array $credentials ): void {
		if ( ! $source instanceof Per_Item_Source ) {
			return;
		}

		try {
			$answers = $source->item_sample( $id, $credentials );
		} catch ( Retry_Later $wait ) {
			if ( $wait->seconds <= self::WAIT ) {
				throw $wait;
			}

			return;
		} catch ( Supplier_Error $error ) {
			return;
		}

		$registry = new Field_Registry( $id );

		foreach ( $answers as $source_id => $paths ) {
			$registry->see( Source_Fields::data( $paths, (string) $source_id ) );
		}

		$registry->save();
	}
}
