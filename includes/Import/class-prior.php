<?php
/**
 * Products the shop had before the plugin. One confirmed action deletes them for good, in batches.
 *
 * A product with a row in cbc_products stays, including one the plugin itself moved to the trash.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Migration\Sync_Hold;

defined( 'ABSPATH' ) || exit;

class Prior {

	public const HOOK = 'cbc_prior_purge';

	private const BATCH = 40;

	private const BUDGET = 10;

	private const RUNNING = 'cbc_prior_purge';

	/** Statuses that count as still in the shop, plus the trash. */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'trash' );

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 1 );
	}

	public static function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( self::sql( 'COUNT(*)', 0, 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- assembled in sql().
	}

	public static function running(): bool {
		return '1' === (string) get_option( self::RUNNING, '' );
	}

	/**
	 * Starts a purge unless one is already going.
	 */
	public static function start(): void {
		if ( Sync_Hold::active() || self::running() ) {
			return;
		}

		update_option( self::RUNNING, '1', false );
		as_enqueue_async_action( self::HOOK, array( 'after' => 0 ), Import::GROUP );
	}

	/**
	 * One step. Action Scheduler passes the last product id positionally.
	 *
	 * @param mixed $after
	 */
	public static function run( $after ): void {
		if ( Sync_Hold::active() ) {
			return;
		}

		global $wpdb;

		$after   = max( 0, (int) $after );
		$started = time();
		$last    = $after;
		$more    = false;

		do {
			$more = false;
			$ids  = array_map( 'intval', (array) $wpdb->get_col( self::sql( 'p.ID', $last, self::BATCH ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- assembled in sql().

			if ( array() === $ids ) {
				break;
			}

			foreach ( $ids as $id ) {
				$last = $id;

				if ( Product_Writer::linked( $id ) ) {
					continue;
				}

				$product = wc_get_product( $id );

				if ( $product instanceof \WC_Product ) {
					$product->delete( true );
				}

				if ( time() - $started >= self::BUDGET ) {
					$more = true;
					break 2;
				}
			}

			if ( count( $ids ) === self::BATCH ) {
				$more = true;
			}

			if ( function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $more && time() - $started < self::BUDGET );

		if ( $more ) {
			as_enqueue_async_action( self::HOOK, array( 'after' => $last ), Import::GROUP );
			return;
		}

		delete_option( self::RUNNING );
	}

	/**
	 * Products with no plugin link. A limit of 0 counts them.
	 */
	private static function sql( string $select, int $after, int $limit ): string {
		global $wpdb;

		$table    = Schema::products();
		$statuses = "'" . implode( "','", self::STATUSES ) . "'";
		$sql      = "SELECT {$select} FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status IN ({$statuses}) AND p.ID > {$after} AND NOT EXISTS ( SELECT 1 FROM {$table} c WHERE c.product_id = p.ID )";

		if ( $limit > 0 ) {
			$sql .= ' ORDER BY p.ID ASC LIMIT ' . $limit;
		}

		return $sql;
	}
}
