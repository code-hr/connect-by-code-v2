<?php
/**
 * Writes stock again on every linked product after stock_mode or on_request_status changed,
 * from the hub numbers already on the cbc_products row. Runs in background steps per supplier.
 * A product with several offers takes the winner again, with that offer's stock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Restock {

	public const HOOK = 'cbc_restock';

	/** Seconds one background step saves products. */
	private const BUDGET = 10;

	private const BATCH = 100;

	/** Seconds to wait while an import step or image copy holds the supplier. */
	private const BUSY = 30;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	/**
	 * Starts over for every supplier; a run still under way gives way to this one.
	 */
	public static function start(): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		as_unschedule_all_actions( self::HOOK );

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			if ( Slots::active( (string) $supplier ) ) {
				self::schedule( (string) $supplier, '', 0 );
			}
		}
	}

	/**
	 * One step. Action Scheduler passes the args positionally.
	 *
	 * @param mixed $supplier
	 * @param mixed $after Last SKU done.
	 */
	public static function run( $supplier, $after ): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		global $wpdb;

		$supplier = sanitize_key( (string) $supplier );
		$after    = (string) $after;

		if ( ! Import::lock( $supplier ) ) {
			self::schedule( $supplier, $after, self::BUSY );
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;
		$more     = true;
		$table    = Schema::products();
		$writer   = null;

		try {
			while ( $more && microtime( true ) < $deadline ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.sku, c.product_id, c.stock, c.in_stock, c.on_request, c.hidden, c.hidden_status, c.ean, ( SELECT COUNT(*) FROM {$table} o WHERE o.product_id = c.product_id ) AS offers FROM {$table} c WHERE c.supplier = %s AND c.winner = 1 AND c.sku > %s ORDER BY c.sku LIMIT %d", $supplier, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$more = count( $rows ) === self::BATCH;

				foreach ( $rows as $row ) {
					// A setting saved before or during the row: it is done again with a new writer.
					Product_Writer::steady(
						$supplier,
						$writer,
						static function ( Product_Writer $writer ) use ( $row ): void {
							if ( (int) $row->offers > 1 ) {
								self::settle( $writer, (int) $row->product_id, (string) $row->ean );
							} else {
								$writer->restock( $row );
							}
						}
					);

					$after = (string) $row->sku;

					if ( microtime( true ) >= $deadline ) {
						$more = true;
						break;
					}
				}

				if ( wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		} catch ( Config_Changed ) {
			// The settings keep moving: the job goes on from this row in a moment.
			$more = true;
		} finally {
			Import::unlock( $supplier );
		}

		if ( $more ) {
			self::schedule( $supplier, $after, 0 );
		}
	}

	private static function settle( Product_Writer $writer, int $product_id, string $ean ): void {
		if ( '' === $ean ) {
			$writer->settle( $product_id );
			return;
		}

		if ( ! Offers::lock( $ean ) ) {
			return;
		}

		try {
			$writer->settle( $product_id );
		} finally {
			Offers::unlock( $ean );
		}
	}

	private static function schedule( string $supplier, string $after, int $delay ): void {
		$args = array(
			'supplier' => $supplier,
			'after'    => $after,
		);

		if ( 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, $args, Import::GROUP );
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, Import::GROUP );
	}
}
