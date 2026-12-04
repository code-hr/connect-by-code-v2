<?php
/**
 * One product for one EAN. Supplier SKUs with the same EAN are offers on the same product: the content
 * stays with the offer that brought the product, and one rule picks the offer whose purchase price and
 * stock the product shows. Without an EAN a SKU keeps its own product.
 *
 * Products that already stood twice for one EAN fold into the oldest one; the younger one goes to the
 * trash. The import folds them as it reads the supplier, and a background pass folds them all once the
 * plan starts keeping one product per EAN.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Offers {

	public const CHEAPEST   = 'cheapest';
	public const DEAREST    = 'dearest';
	public const MOST_STOCK = 'most_stock';

	public const HOOK = 'cbc_offers';

	/** Seconds one background step folds products. */
	private const BUDGET = 10;

	private const BATCH = 50;

	/** Seconds a request waits for another one that moves offers of the same EAN. */
	private const WAIT = 5;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 1 );
		add_action( 'cbc_plan_changed', array( self::class, 'start' ), 10, 0 );
	}

	/**
	 * @return array<string, string>
	 */
	public static function rules(): array {
		return array(
			self::CHEAPEST   => __( 'Najmanja nabavna cijena sa zalihom', 'connect-by-code' ),
			self::DEAREST    => __( 'Najveća nabavna cijena sa zalihom', 'connect-by-code' ),
			self::MOST_STOCK => __( 'Najveća zaliha', 'connect-by-code' ),
		);
	}

	/**
	 * Whether the plan keeps one product per EAN.
	 */
	public static function merging(): bool {
		return License::allows_ean();
	}

	/**
	 * The shop's rule on plans with the winner choice; the cheapest offer in stock otherwise.
	 */
	public static function rule(): string {
		return License::allows_offers() ? (string) Settings::get()['ean_rule'] : self::CHEAPEST;
	}

	/**
	 * Digits of an EAN-8, UPC-A, EAN-13 or GTIN-14. Other lengths and a code of zeros are no EAN.
	 *
	 * @param mixed $value
	 */
	public static function ean( $value ): string {
		$digits = is_scalar( $value ) ? (string) preg_replace( '/\D+/', '', (string) $value ) : '';

		if ( ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) || '' === trim( $digits, '0' ) ) {
			return '';
		}

		return $digits;
	}

	/**
	 * The offer whose price and stock go on the product. The price rules take an offer in stock before
	 * one without; the stock rule counts an offer in stock without a quantity as one piece. On a tie the
	 * current winner stays, so equal offers do not take turns.
	 *
	 * @param list<object> $offers Rows with supplier, sku, cost, stock, in_stock, on_request and winner.
	 */
	public static function pick( array $offers, string $rule ): ?object {
		$best  = null;
		$score = array();

		foreach ( $offers as $offer ) {
			if ( null === self::cost( $offer ) ) {
				continue;
			}

			$mine = self::score( $offer, $rule );

			if ( null === $best || $mine < $score || ( $mine === $score && strcmp( $offer->supplier . "\n" . $offer->sku, $best->supplier . "\n" . $best->sku ) < 0 ) ) {
				$best  = $offer;
				$score = $mine;
			}
		}

		return $best;
	}

	/**
	 * A positive purchase price. Null, zero, negative and non-numeric values cannot win.
	 */
	private static function cost( object $offer ): ?float {
		if ( ! isset( $offer->cost ) || ! is_numeric( $offer->cost ) ) {
			return null;
		}

		$cost = (float) $offer->cost;

		if ( ! is_finite( $cost ) || $cost <= 0 ) {
			return null;
		}

		return $cost;
	}

	/**
	 * Lower is better.
	 *
	 * @return list<float|int>
	 */
	private static function score( object $offer, string $rule ): array {
		$known    = self::availability( $offer );
		$in_stock = true === $known;
		$current  = (int) $offer->winner ? 0 : 1;
		$cost     = self::cost( $offer );

		if ( self::MOST_STOCK === $rule ) {
			if ( null === $offer->stock ) {
				$pieces = $in_stock ? 1 : 0;
			} else {
				$pieces = max( 0, (int) $offer->stock );
			}

			return array( -$pieces, null === $cost ? PHP_FLOAT_MAX : $cost, $current );
		}

		$value = self::DEAREST === $rule ? -$cost : $cost;
		$rank  = $in_stock ? 0 : ( self::on_request( $offer ) ? 1 : ( false === $known ? 2 : 3 ) );

		return array( $rank, $value, $current );
	}

	/**
	 * True when the supplier confirms stock, false for a confirmed sell-out, null when it says neither.
	 * A positive quantity confirms stock. An unknown quantity does not.
	 */
	private static function availability( object $offer ): ?bool {
		if ( null !== $offer->in_stock ) {
			return (bool) (int) $offer->in_stock;
		}

		if ( ! empty( $offer->on_request ) ) {
			return false;
		}

		if ( null === $offer->stock ) {
			return null;
		}

		return (int) $offer->stock > 0;
	}

	/**
	 * Confirmed stock only. An unknown flag is not availability.
	 */
	public static function in_stock( object $offer ): bool {
		return true === self::availability( $offer );
	}

	public static function on_request( object $offer ): bool {
		return ! self::in_stock( $offer ) && ! empty( $offer->on_request );
	}

	/**
	 * A supplier's SKUs on products another SKU offers too, and how many of them win.
	 *
	 * @return array{shared: int, winning: int}
	 */
	public static function counts( string $supplier ): array {
		global $wpdb;

		$table = Schema::products();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS shared, COALESCE(SUM(c.winner), 0) AS winning FROM {$table} c WHERE c.supplier = %s AND EXISTS ( SELECT 1 FROM {$table} o WHERE o.product_id = c.product_id AND ( o.supplier <> c.supplier OR o.sku <> c.sku ) )", $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		return array(
			'shared'  => is_object( $row ) ? (int) $row->shared : 0,
			'winning' => is_object( $row ) ? (int) $row->winning : 0,
		);
	}

	/**
	 * Every offer on a product.
	 *
	 * @return list<object>
	 */
	public static function of( int $product_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT supplier, sku, cost, stock, in_stock, on_request, ean, owner, winner, category_path, brand, hidden, hidden_status FROM ' . Schema::products() . ' WHERE product_id = %d ORDER BY owner DESC, supplier, sku', $product_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * Marks the winner, and the owner when the one who wrote the content left.
	 *
	 * @param list<object> $offers
	 */
	public static function crown( array $offers, object $winner ): void {
		global $wpdb;

		$table = Schema::products();
		$owned = false;

		foreach ( $offers as $offer ) {
			$owned = $owned || (bool) (int) $offer->owner;

			if ( (int) $offer->winner !== (int) ( $offer === $winner ) ) {
				$wpdb->update(
					$table,
					array( 'winner' => (int) ( $offer === $winner ) ),
					array(
						'supplier' => $offer->supplier,
						'sku'      => $offer->sku,
					)
				);
			}
		}

		if ( ! $owned ) {
			$wpdb->update(
				$table,
				array( 'owner' => 1 ),
				array(
					'supplier' => $winner->supplier,
					'sku'      => $winner->sku,
				)
			);
		}
	}

	/**
	 * A product left with one offer: that offer owns it and wins.
	 */
	public static function alone( object $offer ): void {
		global $wpdb;

		if ( (int) $offer->owner && (int) $offer->winner ) {
			return;
		}

		$wpdb->update(
			Schema::products(),
			array(
				'owner'  => 1,
				'winner' => 1,
			),
			array(
				'supplier' => $offer->supplier,
				'sku'      => $offer->sku,
			)
		);
	}

	/**
	 * Why the product stays hidden, the same on each of its offers.
	 */
	public static function hide( int $product_id, string $hidden, string $status ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET hidden = %s, hidden_status = %s WHERE product_id = %d', $hidden, $status, $product_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * The product an EAN belongs on: the oldest one that carries it. Younger products of the same EAN,
	 * the given one too, fold into it. A product the shop owner put in the trash stays out.
	 *
	 * @return int 0 when no other product carries the EAN.
	 */
	public static function home( string $ean, int $own ): int {
		global $wpdb;

		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT c.product_id FROM ' . Schema::products() . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.ean = %s AND c.product_id <> %d AND ( p.post_status <> 'trash' OR c.hidden <> '' ) ORDER BY c.product_id", $ean, $own ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		if ( array() === $ids ) {
			return 0;
		}

		if ( $own > 0 ) {
			$ids[] = $own;
		}

		$home = min( $ids );

		foreach ( $ids as $id ) {
			if ( $id !== $home ) {
				self::fold( $id, $home );
			}
		}

		return $home;
	}

	/**
	 * Moves every offer of one product onto another and puts the emptied product in the trash.
	 */
	private static function fold( int $from, int $into ): void {
		global $wpdb;

		$table = Schema::products();
		$state = $wpdb->get_row( $wpdb->prepare( "SELECT hidden, hidden_status FROM {$table} WHERE product_id = %d ORDER BY owner DESC LIMIT 1", $into ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET product_id = %d, owner = 0, winner = 0, images = NULL, hidden = %s, hidden_status = %s WHERE product_id = %d", $into, is_object( $state ) ? (string) $state->hidden : '', is_object( $state ) ? (string) $state->hidden_status : '', $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		if ( 'trash' !== get_post_status( $from ) ) {
			wp_trash_post( $from );
		}
	}

	/**
	 * Holds an EAN while one request moves its offers, so two imports never build two products for it.
	 */
	public static function lock( string $ean ): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $ean ), self::WAIT ) );
	}

	public static function unlock( string $ean ): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $ean ) ) );
	}

	private static function lock_name( string $ean ): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_ean_' . $ean;
	}

	/**
	 * Folds every EAN that stands on more than one product, once the plan keeps one product per EAN.
	 */
	public static function start(): void {
		as_unschedule_all_actions( self::HOOK );

		if ( self::merging() ) {
			self::schedule( '' );
		}
	}

	/**
	 * One step. Action Scheduler passes the args positionally.
	 *
	 * @param mixed $after Last EAN done.
	 */
	public static function run( $after ): void {
		global $wpdb;

		if ( ! self::merging() ) {
			return;
		}

		$after    = (string) $after;
		$deadline = microtime( true ) + self::BUDGET;
		$table    = Schema::products();

		do {
			$eans = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ean FROM {$table} WHERE ean > %s GROUP BY ean HAVING COUNT(DISTINCT product_id) > 1 ORDER BY ean LIMIT %d", $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

			foreach ( $eans as $ean ) {
				$after = (string) $ean;

				if ( ! self::lock( $after ) ) {
					continue;
				}

				try {
					$home = self::home( $after, 0 );

					if ( $home > 0 ) {
						$offers = self::of( $home );
						( new Product_Writer( (string) ( $offers[0]->supplier ?? '' ) ) )->settle( $home );
					}
				} finally {
					self::unlock( $after );
				}

				if ( microtime( true ) >= $deadline ) {
					self::schedule( $after );
					return;
				}
			}

			// Every product read stays in the runtime cache; many EANs would fill the memory.
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( count( $eans ) === self::BATCH );
	}

	private static function schedule( string $after ): void {
		as_enqueue_async_action( self::HOOK, array( 'after' => $after ), Import::GROUP );
	}
}
