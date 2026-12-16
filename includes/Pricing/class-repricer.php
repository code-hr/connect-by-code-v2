<?php
/**
 * Works out the selling price of every linked product again after the price rules or the plan changed,
 * from the purchase price, category path, brand and SKU each product keeps in cbc_products. Runs in
 * background steps per supplier. A product with several offers takes the winner again, by the rule now
 * in force, with that offer's price and stock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Pricing;

use ConnectByCode\Import\Config_Changed;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Repricer {

	public const HOOK = 'cbc_reprice';

	/** Seconds one background step saves products. */
	private const BUDGET = 10;

	private const BATCH = 100;

	/** Seconds to wait while an import step or image copy holds the supplier. */
	private const BUSY = 30;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
		add_action( 'cbc_plan_changed', array( self::class, 'start' ), 10, 0 );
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
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.sku, c.product_id, c.cost, c.ean, c.category_path, c.brand, ( SELECT COUNT(*) FROM {$table} o WHERE o.product_id = c.product_id ) AS offers FROM {$table} c WHERE c.supplier = %s AND c.winner = 1 AND c.sku > %s ORDER BY c.sku LIMIT %d", $supplier, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$more = count( $rows ) === self::BATCH;

				foreach ( $rows as $row ) {
					// Margins or rules saved before or during the row: it is priced again with them.
					Product_Writer::steady(
						$supplier,
						$writer,
						static function ( Product_Writer $writer ) use ( $row, $supplier ): void {
							if ( (int) $row->offers > 1 ) {
								self::settle( $writer, (int) $row->product_id, (string) $row->ean );
							} elseif ( null !== $row->cost ) {
								Product_Writer::reprice( (int) $row->product_id, (float) $row->cost, Margins::pricing( $supplier, Margins::decode_path( (string) $row->category_path ), (string) $row->brand, (string) $row->sku ) );
							}
						}
					);

					$after = (string) $row->sku;

					if ( microtime( true ) >= $deadline ) {
						$more = true;
						break;
					}
				}

				// Every product read stays in the runtime cache; a large catalog would fill the memory.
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

	/**
	 * Whether prices are still being worked out for some supplier.
	 */
	public static function running(): bool {
		return false !== as_next_scheduled_action( self::HOOK, null, Import::GROUP );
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
