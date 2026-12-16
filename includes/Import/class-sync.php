<?php
/**
 * Every quarter of an hour: reads the license and which suppliers work, the server's events into the log,
 * what the server changed for each working supplier since the last import, and wakes imports that stopped
 * on the way. A supplier that just finished waits out this same quarter of an hour
 * before it is asked again (a price list or catalog the local hub finished is written at once,
 * Import::offers_soon() and Import::changes_soon(), and this check is their recovery). A supplier with
 * nothing new starts no run (Import::idle()). The server
 * refreshes catalogs, prices and stock on its own schedule, so the shop only has to ask.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\License\License;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Logs\Log;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Sync {

	public const HOOK = 'cbc_sync';

	public const EVERY = 900;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'ensure' ) );
	}

	/**
	 * Keeps the recurring check queued. Admin requests and cron are enough to notice it went missing.
	 */
	public static function ensure(): void {
		if ( Sync_Hold::active() || ( ! is_admin() && ! wp_doing_cron() ) ) {
			return;
		}

		if ( ! as_has_scheduled_action( self::HOOK, array(), Import::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, self::EVERY, self::HOOK, array(), Import::GROUP, true );
		}
	}

	/**
	 * When the shop asks the server next.
	 */
	public static function next(): int {
		$next = as_next_scheduled_action( self::HOOK, array(), Import::GROUP );

		return is_int( $next ) ? $next : 0;
	}

	public static function run(): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		License::refresh();
		Log::pull();
		Log::purge();

		if ( ! License::is_active() ) {
			return;
		}

		// One check writes every supplier that is due. The queue otherwise keeps all but the
		// first until the next visit, so a few price changes sit there for a quarter of an hour.
		$until = microtime( true ) + 110;

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			$supplier = (string) $supplier;

			if ( ! Slots::active( $supplier ) ) {
				continue;
			}

			if ( Import::busy( $supplier ) ) {
				Import::nudge( $supplier, 0 );
				continue;
			}

			$waiting = Import::waiting_until( $supplier );

			if ( $waiting > 0 && Import::since( $supplier ) < 1 ) {
				if ( time() >= $waiting ) {
					Import::start( $supplier );
					Import::drive( $supplier, $until );
				}

				continue;
			}

			if ( $waiting > 0 ) {
				Import::release( $supplier );
			}

			$finished = Import::get( $supplier );

			// A price pass does not hold the changes back; a recent import does, while a price list it
			// did not write yet (a lost trigger) still goes now.
			if ( is_array( $finished ) && Import::OFFERS !== $finished['kind'] && (int) $finished['finished_at'] > 0 && time() < (int) $finished['finished_at'] + self::EVERY && ! Import::changes_due( $supplier ) ) {
				if ( Import::offers_due( $supplier ) > 0 ) {
					Import::offers_soon( $supplier );
					Import::drive( $supplier, $until );
				}

				continue;
			}

			// Nothing new on the hub and nothing the shop changed: no run, no action, no write.
			if ( Import::idle( $supplier ) ) {
				continue;
			}

			if ( Import::changes( $supplier ) ) {
				Import::drive( $supplier, $until );
			}
		}
	}
}
