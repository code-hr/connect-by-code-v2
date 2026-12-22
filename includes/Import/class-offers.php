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

use ConnectByCode\Pricing\Price_Way;

use ConnectByCode\License\License;
use ConnectByCode\Migration\Sync_Hold;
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
	public static function pick( array $offers, string $rule, ?\WC_Product $product = null ): ?object {
		$best  = null;
		$score = array();
		$mixed = false;

		// A supplier's own selling price among the offers (2.1.8): every offer is compared by the regular
		// price it gives the product, never one's purchase price with another's selling price. With purchase
		// prices only the rules stay as they were.
		foreach ( $offers as $offer ) {
			$mixed = $mixed || Price_Way::of( (string) $offer->supplier )['direct'];
		}

		foreach ( $offers as $offer ) {
			$mine = self::score( $offer, $rule, $mixed ? Price_Way::quote( $offer, $product ) : false );

			if ( null === $best || $mine < $score || ( $mine === $score && strcmp( $offer->supplier . "\n" . $offer->sku, $best->supplier . "\n" . $best->sku ) < 0 ) ) {
				$best  = $offer;
				$score = $mine;
			}
		}

		return $best;
	}

	/**
	 * Lower is better.
	 *
	 * @return list<float|int>
	 */
	private static function score( object $offer, string $rule, $quote = false ): array {
		$in_stock = self::in_stock( $offer );
		$current  = (int) $offer->winner ? 0 : 1;

		// Compared by the regular price each offer gives (pick()); an offer without one never wins on price.
		if ( false !== $quote ) {
			$cost   = $quote;
			$second = PHP_FLOAT_MAX;
		} else {
			$cost   = null === $offer->cost ? null : (float) $offer->cost;
			$retail = isset( $offer->retail ) && null !== $offer->retail ? (float) $offer->retail : null;
			$second = null === $retail ? PHP_FLOAT_MAX : ( self::DEAREST === $rule ? -$retail : $retail );
		}

		if ( self::MOST_STOCK === $rule ) {
			$pieces = null === $offer->stock ? (int) $in_stock : max( 0, (int) $offer->stock );

			return array( -$pieces, $cost ?? PHP_FLOAT_MAX, false !== $quote ? PHP_FLOAT_MAX : ( isset( $offer->retail ) && null !== $offer->retail ? (float) $offer->retail : PHP_FLOAT_MAX ), $current );
		}

		if ( null === $cost ) {
			$value = PHP_FLOAT_MAX;
		} else {
			$value = self::DEAREST === $rule ? -$cost : $cost;
		}

		return array( $in_stock ? 0 : ( self::on_request( $offer ) ? 1 : 2 ), $value, $second, $current );
	}

	/**
	 * Confirmed stock only (2.1.7, every supplier): an offer whose stock is not mapped or not known is never
	 * taken for available, so it never wins over an offer with stock. It does not hide or publish a product
	 * either: the hide rules read no known stock as "leave it" (Product_Writer::unstated()).
	 */
	public static function in_stock( object $offer ): bool {
		return null !== $offer->in_stock && (bool) (int) $offer->in_stock;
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

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT supplier, sku, cost, retail, sale, stock, in_stock, on_request, ean, owner, winner, category_path, brand, hidden, hidden_status FROM ' . Schema::products() . ' WHERE product_id = %d ORDER BY owner DESC, supplier, sku', $product_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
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
		if ( Sync_Hold::active() ) {
			return;
		}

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
				$prev  = $after;
				$after = (string) $ean;

				if ( ! self::lock( $after ) ) {
					continue;
				}

				try {
					$home = self::home( $after, 0 );

					if ( $home > 0 ) {
						$offers = self::of( $home );
						$writer = null;

						// A setting saved before or during the merge: it is settled again with a new writer.
						Product_Writer::steady( (string) ( $offers[0]->supplier ?? '' ), $writer, static fn ( Product_Writer $writer ): bool => $writer->settle( $home ) );
					}
				} catch ( Config_Changed ) {
					// The settings keep moving: this EAN again in a moment.
					self::schedule( (string) $prev );
					return;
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
