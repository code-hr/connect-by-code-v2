<?php
/**
 * Products of a supplier that stops: paused by the plan, it leaves them as the settings ask, again
 * whenever that rule changes (the shop's own pause never touches them); removed, it takes its offer off every product and leaves the ones only it offered in the shop
 * or puts them in the trash. Runs in steps in the background, like the import.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

class Withdrawal {

	public const HOOK = 'cbc_withdraw';

	public const PAUSE = 'pause';
	public const KEEP  = 'keep';
	public const TRASH = 'trash';

	private const BATCH = 50;

	private const BUDGET = 10;

	/** Seconds to wait while an import step or image copy holds the supplier. */
	private const BUSY = 30;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 3 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'rule_changed' ), 10, 2 );
	}

	/**
	 * @param mixed $before
	 * @param mixed $after
	 */
	public static function rule_changed( $before, $after ): void {
		$rule = static fn ( $settings ): string => (string) ( is_array( $settings ) ? $settings['paused'] ?? Settings::DRAFT : Settings::DRAFT );

		if ( $rule( $before ) === $rule( $after ) ) {
			return;
		}

		foreach ( Slots::paused( Slots::PLAN ) as $supplier ) {
			self::start( $supplier, self::PAUSE );
		}
	}

	public static function start( string $supplier, string $mode ): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		self::schedule( $supplier, $mode, '', 0 );
	}

	/**
	 * One step. Action Scheduler passes the args positionally.
	 *
	 * @param mixed $supplier
	 * @param mixed $mode
	 * @param mixed $after Last SKU done.
	 */
	public static function run( $supplier, $mode, $after ): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		global $wpdb;

		$supplier = sanitize_key( (string) $supplier );
		$mode     = (string) $mode;
		$after    = (string) $after;

		// Only a plan pause leaves the products by the rule: resumed meanwhile, or paused by the shop
		// (also a step queued by 2.1.2), nothing changes.
		if ( self::PAUSE === $mode && Slots::PLAN !== Slots::state( $supplier ) ) {
			return;
		}

		if ( ! Import::lock( $supplier ) ) {
			self::schedule( $supplier, $mode, $after, self::BUSY );
			return;
		}

		$deadline = microtime( true ) + self::BUDGET;
		$more     = true;
		$writer   = null;

		try {
			while ( $more && microtime( true ) < $deadline ) {
				$skus = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT sku FROM ' . Schema::products() . ' WHERE supplier = %s AND sku > %s ORDER BY sku LIMIT %d', $supplier, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
				$more = count( $skus ) === self::BATCH;

				foreach ( $skus as $sku ) {
					// A setting saved before or during the row: it is done again with a new writer.
					Product_Writer::steady(
						$supplier,
						$writer,
						static function ( Product_Writer $writer ) use ( $sku, $mode ): void {
							if ( self::PAUSE === $mode ) {
								$writer->remove( (string) $sku, Product_Writer::PAUSED );
							} else {
								$writer->drop( (string) $sku, self::TRASH === $mode );
							}
						}
					);

					$after = (string) $sku;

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
			self::schedule( $supplier, $mode, $after, 0 );
			return;
		}

		if ( self::PAUSE !== $mode ) {
			Slots::forget( $supplier );
		}
	}

	private static function schedule( string $supplier, string $mode, string $after, int $delay ): void {
		$args = array(
			'supplier' => $supplier,
			'mode'     => $mode,
			'after'    => $after,
		);

		if ( 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, $args, Import::GROUP );
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, Import::GROUP );
	}
}
