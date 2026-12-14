<?php
/**
 * The product rules applied to a supplier's existing products, from local data only (no fetch):
 * after a pause or resume (Lifecycle::withheld()) and when the shop confirms the effect on the tab
 * Postavke. Every linked product is decided again (Offers, then Lifecycle), then the supplier's
 * products nothing links to (Lifecycle::orphans(), unguarded: the shop confirmed). An Action Scheduler
 * job in batches under the supplier's lock; preview() counts the same without writing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Links;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

final class Sweep {

	public const HOOK = 'cbc_sweep';

	private const OPTION = 'cbc_sweep';

	private const PRODUCTS = 200;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
	}

	/** @return array<string, array{cursor: int, counts: array, begun: string}> Sweeps under way by supplier. */
	public static function pending(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? $all : array();
	}

	/** Queues the supplier's sweep; one already queued starts again from the first product. */
	public static function start( string $supplier ): void {
		self::save( $supplier, array( 'cursor' => 0, 'counts' => array(), 'begun' => uniqid( '', true ) ) );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $supplier ), Scheduler::GROUP );
			as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );
		}
	}

	/**
	 * What applying the rules now would change, nothing written.
	 *
	 * @return array{unavailable: int, draft: int, trash: int, restored: int, products: int, orphans: int, excluded: int, gone: int}
	 */
	public static function preview( string $supplier ): array {
		$profile = Profiles::get( $supplier );
		$offers  = new Offers( new Offer_Writer() );
		$cursor  = 0;
		$total   = 0;

		$offers->dry            = true;
		$offers->lifecycle->dry = true;

		do {
			$ids = self::products( $supplier, $cursor, 500 );

			array_map( array( $offers, 'touch' ), (array) $ids );
			$offers->settle();
			$total += count( (array) $ids );
		} while ( null !== $ids );

		$orphans = $profile ? $offers->lifecycle->orphans( $supplier, Rules::for( $profile ), false ) : array( 'found' => 0, 'excluded' => 0, 'gone' => 0 );

		return $offers->lifecycle->counts + array(
			'products' => $total,
			'orphans'  => $orphans['found'],
			'excluded' => $orphans['excluded'],
			'gone'     => $orphans['gone'],
		);
	}

	/**
	 * Action Scheduler hook: batches while the budget allows, then the next task; at the end the
	 * orphans and one log entry.
	 */
	public static function handle( string $supplier ): void {
		$job     = self::pending()[ $supplier ] ?? null;
		$profile = null === $job ? null : Profiles::get( $supplier );

		if ( ! $profile ) {
			self::save( $supplier, null );

			return;
		}

		// A migrated supplier writes nothing to products until the shop confirms the differences.
		if ( \ConnectByCode\Migration\Gate::of( $supplier ) ) {
			self::save( $supplier, null );
			Log::warning( $supplier, 'migration_gate', __( 'Pravila proizvoda nisu primijenjena: migracija čeka potvrdu razlika.', 'connect-by-code' ) );

			return;
		}

		$lock = new Lock( $supplier );

		// Never against half written staging: a read that died is undone, one under way is waited for.
		if ( ! $lock->acquire() || '' !== Cycle::enter( $profile, '' ) ) {
			$lock->release();
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, array( $supplier ), Scheduler::GROUP );

			return;
		}

		$budget       = new Budget();
		$budget->lock = $lock;
		$writer       = new Offer_Writer();
		$rules        = Rules::for( $profile );
		$offers       = new Offers( $writer, $rules );
		$cursor       = (int) $job['cursor'];

		try {
			do {
				$ids = self::products( $supplier, $cursor, self::PRODUCTS );

				array_map( array( $offers, 'touch' ), (array) $ids );
				$offers->settle();
				Links::applied( $supplier, $writer->flush()['prices'], array() );
			} while ( null !== $ids && ! $budget->over() );

			if ( null === $ids ) {
				$orphans = $offers->lifecycle->orphans( $supplier, $rules, false );
			}
		} finally {
			$lock->release();
		}

		$counts = array();

		foreach ( $offers->lifecycle->counts as $key => $count ) {
			$counts[ $key ] = $count + (int) ( $job['counts'][ $key ] ?? 0 );
		}

		// Started again meanwhile: that run goes from the first product.
		if ( ( self::pending()[ $supplier ]['begun'] ?? '' ) !== ( $job['begun'] ?? '' ) ) {
			as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );

			return;
		}

		if ( null !== $ids ) {
			self::save( $supplier, array( 'cursor' => $cursor, 'counts' => $counts, 'begun' => $job['begun'] ?? '' ) );
			as_enqueue_async_action( self::HOOK, array( $supplier ), Scheduler::GROUP );

			return;
		}

		self::save( $supplier, null );
		Alerts::clear( $supplier, 'lifecycle' );

		Log::info(
			$supplier,
			'lifecycle',
			/* translators: 1: out of stock, 2: drafts, 3: trashed, 4: restored, 5: products nothing links to */
			sprintf( __( 'Pravila proizvoda primijenjena na postojeće proizvode: nema na zalihi %1$d, skica %2$d, smeće %3$d, vraćeno %4$d; od toga bez aktivne ponude dobavljača %5$d.', 'connect-by-code' ), $counts['unavailable'], $counts['draft'], $counts['trash'], $counts['restored'], $orphans['excluded'] + $orphans['gone'] ),
			$counts
		);
	}

	/**
	 * Products of the supplier's links after the cursor (a link id), which moves on.
	 *
	 * @return int[]|null Null when no link is left.
	 */
	private static function products( string $supplier, int &$cursor, int $limit ): ?array {
		global $wpdb;

		$table = Schema::links();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, product_id FROM {$table} WHERE supplier = %s AND id > %d ORDER BY id LIMIT %d", $supplier, $cursor, $limit ), ARRAY_A );

		if ( ! $rows ) {
			return null;
		}

		$cursor = (int) end( $rows )['id'];

		return array_values( array_unique( array_filter( array_map( 'intval', array_column( $rows, 'product_id' ) ) ) ) );
	}

	private static function save( string $supplier, ?array $job ): void {
		$all = self::pending();

		if ( null === $job ) {
			unset( $all[ $supplier ] );
		} else {
			$all[ $supplier ] = $job;
		}

		update_option( self::OPTION, $all, false );
	}
}
