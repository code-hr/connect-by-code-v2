<?php
/**
 * A new mode or new rules of a source's stock (the same key), applied to the staged rows from the
 * value each one keeps (Staging::restock()), without a fetch: in the background, batch by batch,
 * under the supplier's lock. The next run writes the changed offers to the shop, never before the
 * whole run is done (Cycle::ready()). Rows staged before
 * the value was kept are read again by the next fetch (logged).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Staging;
use ConnectByCode\Import\Stock;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Restock {

	public const HOOK = 'cbc_restock';

	/** Where each supplier's run is: cursor (last row read), changed, old. */
	private const OPTION = 'cbc_restock';

	private const ROWS = 500;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
	}

	/** From the first row again; rules changed during a run start it over. */
	public static function start( string $supplier ): void {
		self::save( $supplier, array( 'cursor' => 0, 'changed' => 0, 'old' => 0 ) );

		if ( ! as_has_scheduled_action( self::HOOK, array( $supplier ), Scheduler::GROUP ) ) {
			as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );
		}
	}

	/**
	 * Action Scheduler hook: batches under the supplier's lock while the budget allows, then the
	 * next task from the cursor. A cycle that is about to apply finishes the run itself (ready()).
	 */
	public static function handle( string $supplier ): void {
		$lock = new Lock( $supplier );

		if ( ! $lock->acquire() ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, array( $supplier ), Scheduler::GROUP );

			return;
		}

		$budget       = new Budget();
		$budget->lock = $lock;

		try {
			$done = self::run( $supplier, $budget );
		} catch ( Lock_Lost $e ) {
			$done = false;
		} finally {
			$lock->release();
		}

		if ( ! $done && ! as_has_scheduled_action( self::HOOK, array( $supplier ), Scheduler::GROUP ) ) {
			as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );
		}
	}

	/**
	 * The supplier's run as far as the budget allows; the caller holds the supplier's lock. The run
	 * stays recorded (OPTION) until its last row, so a task that dies leaves it to be finished.
	 *
	 * @return bool Done (or nothing to do); false: it goes on in the next task.
	 */
	public static function run( string $supplier, Budget $budget ): bool {
		wp_cache_delete( self::OPTION, 'options' );

		$all  = get_option( self::OPTION, array() );
		$job  = is_array( $all ) ? $all[ $supplier ] ?? null : null;
		$spec = null;

		if ( null === $job ) {
			return true;
		}

		$begun = $job;

		foreach ( (array) ( Profiles::all()[ $supplier ]['sources'] ?? array() ) as $source ) {
			if ( isset( $source['fields']['stock'] ) ) {
				$spec    = Stock::spec( $source['fields']['stock'] );
				$decimal = (string) ( $source['decimal'] ?? 'auto' );
			}
		}

		if ( null === $spec ) {
			self::save( $supplier, null );

			return true;
		}

		do {
			$batch           = Staging::restock( $supplier, $spec, $decimal, $job['cursor'], self::ROWS );
			$job['cursor']   = $batch['cursor'];
			$job['changed'] += $batch['changed'];
			$job['old']     += $batch['old'];
		} while ( $batch['rows'] && ! $budget->over() );

		// Started again meanwhile (rules changed once more): from the first row.
		wp_cache_delete( self::OPTION, 'options' );
		$all = get_option( self::OPTION, array() );

		if ( ( $all[ $supplier ] ?? null ) !== $begun ) {
			return false;
		}

		if ( $batch['rows'] ) {
			self::save( $supplier, $job );

			return false;
		}

		self::save( $supplier, null );

		/* translators: 1: rows changed, 2: rows without a kept value */
		Log::info( $supplier, 'restocked', sprintf( __( 'Zaliha je ponovno izračunata prema novim pravilima iz spremljenih vrijednosti dobavljača, bez dohvata: promijenjenih zapisa %1$d. Zapisi bez spremljene vrijednosti (%2$d) primijenit će pravila nakon sljedećeg dohvata.', 'connect-by-code' ), $job['changed'], $job['old'] ), $job );

		return true;
	}

	/** @param array|null $job Null: the supplier's run is done. */
	private static function save( string $supplier, ?array $job ): void {
		Lock::check( true );
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		if ( null === $job ) {
			unset( $all[ $supplier ] );
		} else {
			$all[ $supplier ] = $job;
		}

		update_option( self::OPTION, $all, false );
	}
}
