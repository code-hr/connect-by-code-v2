<?php
/**
 * Brings existing products in line with the supplier's rules after they change (margins, category
 * mapping, unmapped mode, plan or VAT): Rules::hash() differs from the one stored in the state, or
 * apply runs with --force. Walks cbc_links in batches from a cursor and writes only products whose
 * price or category differs from what the plugin wrote last.
 *
 * A product several suppliers share is decided again by Offers instead (the winner's price).
 *
 * Also ends every apply batch (commit): prices through Offer_Writer, categories through
 * Categories::assign(), and what was written back into cbc_links.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Progress;

defined( 'ABSPATH' ) || exit;

class Repricer {

	private const BATCH = 500;

	/** @var array{repriced: int, categorized: int, manual: int, overwritten: int} */
	public array $counts = array(
		'repriced'    => 0,
		'categorized' => 0,
		'manual'      => 0,
		'overwritten' => 0,
	);

	/** @var array<int, array{0: int[], 1: int}> Category changes of the batch: old ones, new by product. */
	private array $terms = array();

	public function __construct( private Profile $profile, private Rules $rules, private Categories $categories, private Offer_Writer $offers, private Offers $winners ) {}

	/**
	 * Whether a recalculation pass is due: rules changed, or a pass stopped halfway.
	 */
	public function due(): bool {
		$state = Profiles::state( $this->profile->id );

		return $this->offers->force || ( $state['rules_hash'] ?? '' ) !== $this->rules->hash() || ! empty( $state['reprice_cursor'] );
	}

	/**
	 * Queues the category a product of ours should have, when it differs from the one it has.
	 *
	 * @param int   $id   Product.
	 * @param array $link Its cbc_links row.
	 * @param array $data Staged row.
	 */
	public function category( int $id, array $link, array $data ): void {
		if ( empty( $link['owner'] ) ) {
			return;
		}

		$path = (array) ( $data['category_path'] ?? array() );
		$term = $this->categories->resolve( $path, Categories::label( $data ) );
		$old  = (int) $link['term_id'];

		// Parents the plugin made for this path are its own too: a product left in one (a link made
		// again after the supplier was deleted) leaves it. Categories added by hand elsewhere stay.
		$above = array_diff( $this->categories->above( $path ), array( $term, $old ) );
		$above = $above ? array_intersect( $above, array_map( 'intval', (array) wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'ids' ) ) ) ) : array();

		if ( $term !== $old || $above ) {
			$this->terms[ $id ] = array( array_merge( array( $old ), $above ), $term );
		}
	}

	/**
	 * Writes the batch: prices and stock, categories, and what was written into cbc_links.
	 *
	 * @return array Offer_Writer::flush() result.
	 */
	public function commit(): array {
		$written = $this->offers->flush();

		$this->categories->assign( $this->terms );
		$this->categories->save();

		Links::applied( $this->profile->id, $written['prices'], array_map( static fn( $t ) => $t[1], $this->terms ) );

		$this->counts['categorized'] += count( $this->terms );
		$this->counts['manual']      += count( $written['manual'] );
		$this->counts['overwritten'] += count( $written['overwritten'] );
		$this->terms                  = array();

		return $written;
	}

	/**
	 * The recalculation pass.
	 *
	 * @param callable $over Says when the time or memory budget is spent.
	 * @return bool Whether the pass finished.
	 */
	public function run( callable $over ): bool {
		$state  = Profiles::state( $this->profile->id );
		$cursor = (int) ( $state['reprice_cursor'] ?? 0 );
		$done   = false;

		Progress::phase( 'reprice' );
		Progress::rows( Schema::links(), $this->profile->id, $cursor );

		while ( true ) {
			$rows = $this->batch( $cursor );

			if ( ! $rows ) {
				$done = true;
				break;
			}

			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$id     = (int) $row['product_id'];
				$data   = (array) json_decode( (string) $row['data'], true ) + array( '_product' => $id );
				$last   = null === $row['price'] ? null : (float) $row['price'];
				$quote  = Pricing::quote( isset( $data['cost'] ) ? (float) $data['cost'] : null, $this->rules, $data );
				$price  = $quote['regular'];

				if ( (int) $row['shared'] > 1 ) {
					// Several suppliers: the winner's price, with the winner's margins.
					$this->winners->touch( $id );
				} elseif ( null !== $price ) {
					// Every price goes to the writer: a sale price may change or go while the regular
					// price stays, and the writer writes only what differs.
					$this->offers->price( $id, $price, $last, $quote['sale'] );
				}

				$this->category( $id, $row, $data );
			}

			$this->winners->settle();
			$this->counts['repriced'] += count( $this->commit()['changed'] );
			Progress::rows( Schema::links(), $this->profile->id, $cursor );

			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			if ( $over() ) {
				break;
			}
		}

		$state                   = Profiles::state( $this->profile->id );
		$state['reprice_cursor'] = $done ? 0 : $cursor;

		if ( $done ) {
			$state['rules_hash'] = $this->rules->hash();
			// The tax setup the prices now have: a later change is shown until it is applied (Pricing::tax_pending()).
			$state['tax_key'] = Pricing::tax_key();
		}

		Profiles::save_state( $this->profile->id, $state );

		return $done;
	}

	private function batch( int $cursor ): array {
		global $wpdb;

		$links = Schema::links();
		$feed  = Schema::feed();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.product_id, l.price, l.term_id, l.owner, f.data, ( SELECT COUNT(*) FROM {$links} o WHERE o.product_id = l.product_id ) AS shared FROM {$links} l JOIN {$feed} f ON f.supplier = l.supplier AND f.sku = l.sku JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_status IN ('publish','private','draft','pending','future') WHERE l.supplier = %s AND l.id > %d ORDER BY l.id LIMIT %d", $this->profile->id, $cursor, self::BATCH ), ARRAY_A );
	}
}
