<?php
/**
 * The first saved mapping of an own supplier names its rows: the SKU, name and price columns it chose
 * are applied to the catalog in slices, outside the admin request. While it works the shop's reads wait
 * (Api\Catalog: preparing) and so does a catalog refresh not yet started; one already writing goes first.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Custom_Identity {

	/** Seconds one slice may take. */
	private const SECONDS = 20;

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );

		if ( null === $connection || null === ( $connection['identity_at'] ?? null ) ) {
			return;
		}

		Worker::guard( $id );

		// A refresh that already writes finishes first; a queued one waits for this (Catalog_Refresh).
		if ( ! Catalogs::claim( $id ) ) {
			throw new Retry_Later( 30, 'Katalog se upravo osvježava.' );
		}

		try {
			$settings = json_decode( (string) ( $connection['settings'] ?? '' ), true );
			$next     = Custom_Catalog::apply_identity(
				$id,
				is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array(),
				(string) ( $payload['phase'] ?? 'mark' ),
				(string) ( $payload['after'] ?? '' ),
				microtime( true ) + self::SECONDS,
				Custom_Catalog::identity( is_array( $settings ) ? $settings : array() )
			);
		} finally {
			Catalogs::unclaim( $id );
		}

		if ( null !== $next ) {
			Queue::push(
				'custom_identity',
				array(
					'connection' => $id,
					'phase'      => $next[0],
					'after'      => $next[1],
				)
			);

			return;
		}

		Db::run( 'UPDATE {connections} SET identity_at = NULL WHERE id = ?', array( $id ) );
	}
}
