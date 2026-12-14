<?php
/**
 * What happens to a shop product that no offer can sell, and back again: one mechanism for every
 * screen and supplier. Offers decides the situation of each product it settles (after the winner
 * among the offers still active and valid); Withdrawal and Sweep plan the others; run() acts.
 *
 *   ok            an offer sells it (in stock or on backorder): a status the plugin set goes back
 *   out_of_stock  the winning offer has no stock                     → rule out_of_stock
 *   unknown       the winning offer's stock is unknown (Stock)       → unavailable, nothing more
 *   gone          no longer in the supplier's catalog               → rule gone
 *   excluded      in a category the shop unticked                   → rule excluded
 *   paused        its supplier was paused with a rule other than keep → rule paused
 *   removed       its supplier was removed                          → rule removed (Withdrawal)
 *   failed        a fetch failed or a source is blocked             → nothing changes
 *   unavailable   no margin, licence, currency                      → unavailable, nothing more
 *
 * With several offers the rule is the one of the supplier whose winner rule counts (the owner, else
 * the supplier added first), so the order suppliers are applied in never decides. Unavailable is out
 * of stock (Offer_Writer, by the caller); draft and trash only for products the plugin created
 * (Product_Writer::OWNER_META), never for the shop's own. A status the plugin changes is kept in META
 * (the status before, why, which supplier); when the product can be sold again it goes back, unless
 * the shop changed the status since. Nothing is ever deleted.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Support\Format;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	public const META = '_cbc_lifecycle';

	/** Suppliers paused with a rule other than keep: their offers take no part (Offers). */
	private const WITHHELD = 'cbc_withheld';

	/** Statuses of a product the shop shows or will show. */
	private const LIVE = array( 'publish', 'private', 'pending', 'future' );

	/** Orphans checked per query. */
	private const BATCH = 500;

	/** @var array{unavailable: int, draft: int, trash: int, restored: int} What changed (or would, dry). */
	public array $counts = array(
		'unavailable' => 0,
		'draft'       => 0,
		'trash'       => 0,
		'restored'    => 0,
	);

	/** Counts only: nothing is written. */
	public bool $dry = false;

	/** @var array<int, array{0: string, 1: string, 2: string}> Product id => situation, supplier, action. */
	private array $plan = array();

	public function __construct( private Offer_Writer $writer ) {}

	/**
	 * The action for a situation: restore, keep, unavailable, draft or trash.
	 */
	public static function action( string $situation, string $supplier ): string {
		if ( isset( Settings::SITUATIONS[ $situation ] ) ) {
			return Settings::for( $supplier )[ $situation ];
		}

		return array(
			'ok'     => 'restore',
			'failed' => 'keep',
		)[ $situation ] ?? 'unavailable';
	}

	/**
	 * Plans a product; run() acts.
	 *
	 * @param string|null $action Null: the supplier's rule for the situation.
	 * @return string The action.
	 */
	public function plan( int $id, string $situation, string $supplier, ?string $action = null ): string {
		$action            = $action ?? self::action( $situation, $supplier );
		$this->plan[ $id ] = array( $situation, $supplier, $action );

		return $action;
	}

	/**
	 * Acts on every planned product: three queries for the batch, a save only where a status changes.
	 */
	public function run(): void {
		$plan       = $this->plan;
		$this->plan = array();

		if ( ! $plan ) {
			return;
		}

		$now  = self::read( array_keys( $plan ) );
		$gate = array_flip( \ConnectByCode\Migration\Gate::products( array_keys( $plan ) ) );

		foreach ( $plan as $id => [ $situation, $supplier, $action ] ) {
			if ( ! isset( $now[ $id ] ) || isset( $gate[ (int) $id ] ) || Product_Writer::locked( (int) $id ) ) {
				continue;
			}

			$product = $now[ $id ];
			$leaves  = in_array( $action, array( 'unavailable', 'draft', 'trash' ), true ) && ! in_array( $situation, array( 'ok', 'out_of_stock', 'unknown' ), true );

			if ( $leaves && 'outofstock' !== $product['stock'] ) {
				++$this->counts['unavailable'];
			}

			if ( in_array( $action, array( 'draft', 'trash' ), true ) && '' !== $product['creator'] ) {
				$this->move( $id, $action, $product, $situation, $supplier );
			} elseif ( $product['auto'] && ( 'restore' === $action || ( 'unavailable' === $action && ( $product['auto']['set'] ?? '' ) !== ( $product['auto']['status'] ?? '' ) ) ) ) {
				// Back, or now only unavailable after a draft or the trash; a mark of unavailable alone stays.
				$this->restore( $id, $product );
			}
		}
	}

	/**
	 * Products this supplier created that nothing links to any more (left from before it was removed
	 * and added again, or unlinked in the shop) and that no rule has handled yet: one in the feed in
	 * an unticked category is excluded, the others gone. Ownership is the plugin's mark only, never
	 * SKU, name, brand or category. With $guard, more than limit() of them change nothing and are
	 * only counted: the shop confirms first (Sweep).
	 *
	 * @return array{found: int, excluded: int, gone: int, pending: bool}
	 */
	public function orphans( string $supplier, Rules $rules, bool $guard ): array {
		$out = array(
			'found'    => self::orphan_count( $supplier ),
			'excluded' => 0,
			'gone'     => 0,
			'pending'  => false,
		);

		if ( ! $out['found'] || ( $guard && $out['found'] > self::limit( $supplier ) ) ) {
			$out['pending'] = $out['found'] > 0;

			return $out;
		}

		$cursor = 0;

		do {
			$rows = self::orphan_rows( $supplier, $cursor );

			foreach ( $rows as $row ) {
				$cursor    = (int) $row['ID'];
				$data      = null === $row['data'] ? array() : (array) json_decode( (string) $row['data'], true );
				$situation = $data && $rules->excluded( (array) ( $data['category_path'] ?? array() ) ) ? 'excluded' : 'gone';
				$action    = $this->plan( $cursor, $situation, $supplier );

				++$out[ $situation ];

				if ( 'unavailable' === $action && ! $this->dry ) {
					// Handled: the next pass leaves it alone until it is linked again.
					update_post_meta( $cursor, self::META, array( 'status' => $row['post_status'], 'set' => $row['post_status'], 'reason' => $situation, 'supplier' => $supplier, 'at' => time() ) );
				}

				if ( ! $this->dry ) {
					$this->writer->add( $cursor, null, 0, null );
				}
			}

			$this->run();

			if ( ! $this->dry ) {
				$this->writer->flush();
			}
		} while ( count( $rows ) === self::BATCH );

		return $out;
	}

	/**
	 * More orphans than this in one pass wait for the shop's confirmation: at least 50, else a fifth of
	 * the supplier's linked products.
	 */
	public static function limit( string $supplier ): int {
		return max( 50, (int) ( 0.2 * ( Links::counts()[ $supplier ] ?? 0 ) ) );
	}

	/**
	 * A product of this supplier in the trash because a rule put it there, by SKU: the product to
	 * link again instead of making a new one.
	 */
	public static function trashed( string $sku, string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} sk ON sk.post_id = p.ID AND sk.meta_key = '_sku' AND sk.meta_value = %s
				JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = %s
				JOIN {$wpdb->postmeta} lc ON lc.post_id = p.ID AND lc.meta_key = %s
				WHERE p.post_type = 'product' AND p.post_status = 'trash' LIMIT 1",
				$sku,
				Product_Writer::OWNER_META,
				$supplier,
				self::META
			)
		);
	}

	/** Whether a rule of the plugin put this product where it is now (the trash, a draft). */
	public static function auto( int $id ): bool {
		$auto = get_post_meta( $id, self::META, true );

		return is_array( $auto ) && get_post_status( $id ) === ( $auto['set'] ?? null );
	}

	/** @return string[] Suppliers paused with a rule other than keep. */
	public static function withheld(): array {
		return array_values( (array) get_option( self::WITHHELD, array() ) );
	}

	public static function withhold( string $supplier, bool $on ): void {
		$all = array_diff( self::withheld(), array( $supplier ) );

		update_option( self::WITHHELD, array_values( $on ? array_merge( $all, array( $supplier ) ) : $all ), false );
	}

	/**
	 * Draft or trash; the status before is kept the first time.
	 *
	 * @param array $product read().
	 */
	private function move( int $id, string $action, array $product, string $situation, string $supplier ): void {
		$to   = 'trash' === $action ? 'trash' : 'draft';
		$auto = $product['auto'];

		// Already there; a draft the shop made itself is the shop's.
		if ( $product['status'] === $to || ( ! $auto && ! in_array( $product['status'], array_merge( self::LIVE, array( 'draft' ) ), true ) ) ) {
			return;
		}

		++$this->counts[ $to ];

		if ( $this->dry ) {
			return;
		}

		if ( 'trash' === $product['status'] ) {
			wp_untrash_post( $id );
		}

		update_post_meta( $id, self::META, array( 'status' => $auto['status'] ?? $product['status'], 'set' => $to, 'reason' => $situation, 'supplier' => $supplier, 'at' => time() ) );

		$item = wc_get_product( $id );

		if ( ! $item ) {
			return;
		}

		if ( 'trash' === $to ) {
			$item->delete( false );
		} else {
			$item->set_status( 'draft' );
			$item->save();
		}
	}

	/**
	 * The status from before the plugin changed it; a status the shop changed since stays.
	 *
	 * @param array $product read().
	 */
	private function restore( int $id, array $product ): void {
		$auto = $product['auto'];

		if ( $product['status'] !== ( $auto['set'] ?? null ) ) {
			if ( ! $this->dry ) {
				delete_post_meta( $id, self::META );
			}

			return;
		}

		if ( $product['status'] !== $auto['status'] ) {
			++$this->counts['restored'];
		}

		if ( $this->dry ) {
			return;
		}

		if ( 'trash' === $product['status'] ) {
			wp_untrash_post( $id );
		}

		if ( $product['status'] !== $auto['status'] ) {
			$item = wc_get_product( $id );

			if ( $item ) {
				$item->set_status( in_array( $auto['status'], array_merge( self::LIVE, array( 'draft' ) ), true ) ? $auto['status'] : 'publish' );
				$item->save();
			}
		}

		delete_post_meta( $id, self::META );
	}

	/**
	 * Status, creator, stock status and what the plugin set, of a batch of products.
	 *
	 * @param int[] $ids Products.
	 * @return array<int, array{status: string, creator: string, stock: string, auto: ?array}>
	 */
	private static function read( array $ids ): array {
		global $wpdb;

		$list = implode( ',', array_map( 'intval', $ids ) );
		$out  = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ids are integers.
		foreach ( (array) $wpdb->get_results( "SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN ({$list})", ARRAY_A ) as $row ) {
			$out[ (int) $row['ID'] ] = array( 'status' => (string) $row['post_status'], 'creator' => '', 'stock' => '', 'auto' => null );
		}

		$keys = $wpdb->prepare( '%s, %s, %s', Product_Writer::OWNER_META, self::META, '_stock_status' );

		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$list}) AND meta_key IN ({$keys})", ARRAY_A ) as $row ) {
			$id = (int) $row['post_id'];

			if ( ! isset( $out[ $id ] ) ) {
				continue;
			}

			if ( self::META === $row['meta_key'] ) {
				$auto              = maybe_unserialize( $row['meta_value'] );
				$out[ $id ]['auto'] = is_array( $auto ) ? $auto : null;
			} else {
				$out[ $id ][ Product_Writer::OWNER_META === $row['meta_key'] ? 'creator' : 'stock' ] = (string) $row['meta_value'];
			}
		}
		// phpcs:enable

		return $out;
	}

	/** The orphans' common conditions (orphan_count(), orphan_rows()). */
	private static function orphan_sql( string $select, string $supplier ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and the select are ours.
		return $wpdb->prepare(
			"SELECT {$select} FROM {$wpdb->posts} p
			JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = %s
			LEFT JOIN {$wpdb->postmeta} lc ON lc.post_id = p.ID AND lc.meta_key = %s
			WHERE p.post_type = 'product' AND p.post_status IN ('publish', 'private', 'pending', 'future', 'draft')
			AND lc.meta_id IS NULL
			AND NOT EXISTS (SELECT 1 FROM " . Schema::links() . ' l WHERE l.product_id = p.ID)', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Product_Writer::OWNER_META,
			$supplier,
			self::META
		);
	}

	/**
	 * The warning about products waiting for the shop's confirmation: its title (the count) and text.
	 *
	 * @return string[] Title, text.
	 */
	public static function notice( int $count ): array {
		return array(
			/* translators: %s: number of products */
			sprintf( Format::plural( $count, __( '%s proizvod nema aktivnu ponudu.', 'connect-by-code' ), __( '%s proizvoda nemaju aktivnu ponudu.', 'connect-by-code' ), __( '%s proizvoda nema aktivnu ponudu.', 'connect-by-code' ) ), number_format_i18n( $count ) ),
			__( 'Proizvodi više nisu u katalogu dobavljača ili pripadaju isključenim kategorijama. Zbog velikog broja proizvoda potrebna je tvoja potvrda prije primjene pravila.', 'connect-by-code' ),
		);
	}

	/** Products this supplier made that nothing links to and no rule has handled yet (orphans()). */
	public static function orphan_count( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var( self::orphan_sql( 'COUNT(*)', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in orphan_sql().
	}

	/** @return array[] ID, post_status and the staged row of its SKU (data, or null). */
	private static function orphan_rows( string $supplier, int $cursor ): array {
		global $wpdb;

		$sql = self::orphan_sql( 'p.ID, p.post_status, ( SELECT f.data FROM ' . Schema::feed() . " f JOIN {$wpdb->postmeta} sk ON sk.post_id = p.ID AND sk.meta_key = '_sku' WHERE f.supplier = o.meta_value AND f.sku = sk.meta_value LIMIT 1 ) AS data", $supplier );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in orphan_sql(), integers.
		return (array) $wpdb->get_results( $sql . $wpdb->prepare( ' AND p.ID > %d ORDER BY p.ID LIMIT %d', $cursor, self::BATCH ), ARRAY_A );
	}
}
