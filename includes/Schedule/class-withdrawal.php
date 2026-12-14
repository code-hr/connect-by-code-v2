<?php
/**
 * Removing a supplier. Its profile, rules, schedule and alerts go at once (Profiles::delete); its
 * links and staged rows go in the background, batch by batch, under the supplier's lock. Products
 * stay in the shop: one another supplier offers goes to that supplier (Offers), the others get the
 * removal's action (Lifecycle: unavailable, draft, trash or keep; the supplier's rule unless the shop
 * picked another). Log entries stay.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Import\Lifecycle;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;
use ConnectByCode\Support\Settings;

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
	 * @return array<string, array{action: string, links: int, label: string}> Removals under way by supplier.
	 */
	public static function pending(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * @param string $action What happens to products nobody else offers (Settings::SITUATIONS['removed']);
	 *                       '' takes the supplier's rule, read before its rules go.
	 */
	public static function start( string $supplier, string $action = '' ): void {
		$label  = Profiles::all()[ $supplier ]['name'] ?? $supplier;
		$action = in_array( $action, Settings::SITUATIONS['removed'], true ) ? $action : Settings::for( $supplier )['removed'];
		// Migrated and never confirmed: V2 has not written these products, so removing it leaves them as they are.
		$action = \ConnectByCode\Migration\Gate::of( $supplier ) ? 'keep' : $action;

		Profiles::delete( $supplier );
		Lifecycle::withhold( $supplier, false );

		$all              = self::pending();
		$all[ $supplier ] = array(
			'action' => $action,
			'links'  => 0,
			'label'  => (string) $label,
		);

		update_option( self::OPTION, $all, false );

		$texts = array(
			'unavailable' => __( 'Dobavljač je obrisan. Proizvode koje nitko drugi ne nudi označit će kao "nema na zalihi".', 'connect-by-code' ),
			'draft'       => __( 'Dobavljač je obrisan. Proizvode koje nitko drugi ne nudi postavit će kao skicu.', 'connect-by-code' ),
			'trash'       => __( 'Dobavljač je obrisan. Proizvode koje nitko drugi ne nudi premjestit će u smeće.', 'connect-by-code' ),
			'keep'        => __( 'Dobavljač je obrisan. Proizvodi ostaju kakvi jesu, bez aktualne cijene i zalihe ovog dobavljača.', 'connect-by-code' ),
		);

		Log::info( $supplier, 'deleted', $texts[ $action ] );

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
				$taken         = $offers->withdraw( $supplier, (string) ( $job['action'] ?? ( empty( $job['stock'] ) ? 'keep' : 'unavailable' ) ), self::LINKS );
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
