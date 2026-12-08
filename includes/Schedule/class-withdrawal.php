<?php
/**
 * Removing a supplier. Its profile, rules, schedule and alerts go at once (Profiles::delete); its
 * links and staged rows go in the background, batch by batch, under the supplier's lock. Products
 * stay in the shop: one another supplier offers goes to that supplier (Offers), the others go out of
 * stock or stay as they are, as the shop chose. Log entries stay.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Withdrawal {

	public const HOOK = 'cbc_withdraw';

	private const OPTION = 'cbc_withdraw';

	private const LINKS = 200;

	private const ROWS = 2000;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
	}

	/**
	 * @return array<string, array{stock: bool, links: int, label: string}> Removals under way by supplier.
	 */
	public static function pending(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * @param bool $out_of_stock Products nobody else offers go out of stock; otherwise they stay as they are.
	 */
	public static function start( string $supplier, bool $out_of_stock ): void {
		$label = Profiles::all()[ $supplier ]['name'] ?? $supplier;

		Profiles::delete( $supplier );

		$all              = self::pending();
		$all[ $supplier ] = array(
			'stock' => $out_of_stock,
			'links' => 0,
			'label' => (string) $label,
		);

		update_option( self::OPTION, $all, false );

		Log::info(
			$supplier,
			'deleted',
			$out_of_stock
				? __( 'Dobavljač je obrisan. Proizvode koje nitko drugi ne nudi označit će kao "nema na zalihi".', 'connect-by-code' )
				: __( 'Dobavljač je obrisan. Proizvodi ostaju kakvi jesu.', 'connect-by-code' )
		);

		as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );
	}

	/**
	 * Action Scheduler hook: as many batches as the budget allows, then the next task.
	 */
	public static function handle( string $supplier ): void {
		$all = self::pending();
		$job = $all[ $supplier ] ?? null;

		if ( null === $job ) {
			return;
		}

		// Added again meanwhile: the links left are its own again.
		if ( isset( Profiles::all()[ $supplier ] ) ) {
			self::finish( $supplier );

			return;
		}

		$lock = new Lock( $supplier );

		if ( ! $lock->acquire() ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, array( $supplier ), Scheduler::GROUP );

			return;
		}

		$budget       = new Budget();
		$budget->lock = $lock;
		$offers       = new Offers( new Offer_Writer() );
		$done         = false;

		try {
			while ( ! $done && ! $budget->over() ) {
				$taken         = $offers->withdraw( $supplier, (bool) $job['stock'], self::LINKS );
				$job['links'] += $taken;
				$done          = 0 === $taken && 0 === Staging::forget( $supplier, self::ROWS );
			}
		} finally {
			$lock->release();
		}

		if ( $done ) {
			/* translators: %d: number of links */
			Log::info( $supplier, 'withdrawn', sprintf( __( 'Uklanjanje dobavljača je gotovo: obrađeno veza s proizvodima %d.', 'connect-by-code' ), $job['links'] ) );
			self::finish( $supplier );

			return;
		}

		$all              = self::pending();
		$all[ $supplier ] = $job;
		update_option( self::OPTION, $all, false );

		as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );
	}

	private static function finish( string $supplier ): void {
		$all = self::pending();

		unset( $all[ $supplier ] );
		update_option( self::OPTION, $all, false );
	}
}
