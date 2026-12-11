<?php
/**
 * Step 5: one shop product, several suppliers. Every cbc_links row of a product is an offer; the
 * winner's price and stock go to the shop through the fast path (Offer_Writer), content stays with
 * the owner. Only products whose offers changed are decided again (touch, then settle).
 *
 * An offer takes part when its supplier may be applied now (Profiles::refuse), it has a cost and
 * its supplier has a margin for it. Order, the same inputs always giving the same winner:
 *   price     in stock first, then on backorder, lower cost, higher priority, supplier added earlier, sku
 *   priority  in stock first, then on backorder, higher priority, lower cost, supplier added earlier, sku
 * In stock is what the supplier says now: a quantity above 0 or the status "instock"; an unknown
 * value never is. The product takes the winner's quantity, or its status without one (Offer_Writer).
 * The rule is the owner's (without an owner, the earliest supplier's); priority needs
 * License::allows_offers(). The price is the winner's cost with the winner's margins.
 *
 * Each settled product gets its situation for Lifecycle: sold, out of stock, or, with no offer left,
 * why (failed fetch, paused, unticked category, gone from the catalog), by the rule supplier's offer.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Offers {

	/** Suppliers may share products (License::allows_ean()). */
	public bool $sharing;

	/** The shop may pick the winner rule (License::allows_offers()); otherwise always price. */
	public bool $choice;

	/** Products whose winner changed to another supplier. */
	public int $changed = 0;

	/** @var array<string, string[]> Keys two skus of one supplier share: the holder and the other. */
	public array $duplicates = array();

	/** @var array<int, true> */
	private array $touched = array();

	/** @var array<string, ?Rules> */
	private array $rules = array();

	/** @var array<string, string> Why a supplier's offers take no part now ('' when they do). */
	private array $valid = array();

	/** What happens to products no offer sells. */
	public Lifecycle $lifecycle;

	/** Counts only (Sweep's preview): winners and products are not written. */
	public bool $dry = false;

	/** @var array<string, int> Position of each supplier in the order they were added. */
	private array $order;

	public function __construct( private Offer_Writer $writer, ?Rules $own = null ) {
		$this->sharing = self::licensed( License::allows_ean() );
		$this->choice  = self::licensed( License::allows_offers() );
		$this->order   = array_flip( array_keys( Profiles::all() ) );
		$this->lifecycle = new Lifecycle( $writer );

		if ( $own ) {
			$this->rules[ $own->supplier ] = $own;
		}
	}

	/**
	 * A license feature, or any feature in a development copy (dev()).
	 */
	public static function licensed( bool $allowed ): bool {
		return $allowed || self::dev();
	}

	/**
	 * The plugin's git copy (tests/ is never in the distributed ZIP: .gitattributes) outside
	 * production while no license is active: every limit is open, to develop and test. The
	 * environment type alone opens nothing.
	 */
	public static function dev(): bool {
		return ! License::is_active() && 'production' !== wp_get_environment_type() && is_file( CBC_PATH . 'tests/run.php' );
	}

	public function touch( int $id ): void {
		$this->touched[ $id ] = true;
	}

	/**
	 * Decides every touched product and queues its offer; Offer_Writer writes only what differs.
	 */
	public function settle(): void {
		$links         = Links::for_products( array_keys( $this->touched ) );
		$this->touched = array();
		$winners       = array();

		foreach ( $links as $id => $offers ) {
			$ranked = $this->rank( $offers );
			$best   = $ranked[0];
			$by     = $this->ruler( $offers );
			$was    = current( array_filter( $offers, static fn( $l ) => (int) $l['winner'] ) );
			$last   = current( array_filter( array_column( $offers, 'price' ), static fn( $p ) => null !== $p ) );

			if ( '' === $best['_out'] ) {
				$this->writer->add( $id, $best['_price'], null === $best['stock'] ? null : (int) $best['stock'], $best['_status'], false === $last ? null : (float) $last );
				$this->lifecycle->plan( $id, $best['_stock'] || $best['_backorder'] ? 'ok' : ( $best['_unknown'] ? 'unknown' : 'out_of_stock' ), $by );
				$winners[ $id ] = (int) $best['id'];
			} else {
				// Nobody offers it any more: a failed fetch changes nothing, otherwise the rule supplier's reason.
				$why    = in_array( 'failed', array_column( $ranked, '_why' ), true ) ? 'failed' : (string) current( array_filter( $ranked, static fn( $o ) => $o['supplier'] === $by ) )['_why'];
				$action = $this->lifecycle->plan( $id, in_array( $why, array( 'failed', 'paused', 'excluded', 'gone' ), true ) ? $why : 'unavailable', $by );

				if ( 'keep' !== $action ) {
					// Out of stock, price left alone.
					$this->writer->add( $id, null, 0, null );
				}

				$winners[ $id ] = 0;
			}

			if ( count( $offers ) > 1 && $was && (int) $was['id'] !== $winners[ $id ] ) {
				++$this->changed;
			}
		}

		if ( ! $this->dry ) {
			Links::winners( $winners );
		}

		$this->lifecycle->run();
	}

	/**
	 * The row's match key; '' when another sku of this supplier holds it already (the first keeps it).
	 */
	public function key( Profile $profile, array $data ): string {
		$sku = (string) $data['sku'];
		$key = Links::key( $profile->match_key, $sku, (string) ( $data['ean'] ?? '' ) );

		if ( '' === $key ) {
			return '';
		}

		$holder = Links::holder( $profile->id, $key, $sku );

		if ( '' === $holder ) {
			return $key;
		}

		$this->duplicates[ $key ] = array( $holder, $sku );

		return '';
	}

	/**
	 * Where a new row goes: an existing product to link (id, owner, as: linked or shared), a skip
	 * reason (skip), or nothing found (empty: create it).
	 *
	 *   1. its own sku is ours from an interrupted run          → link as owner
	 *   2. another supplier's product has its key               → share it (other_supplier without the license)
	 *   3. its sku is another supplier's product                → sku_taken (other_supplier without the license)
	 *   4. a product of another supplier has its EAN, not shared → its own product (other_supplier without the license)
	 *   5. the shop's own product has its sku or EAN            → the rule adopt (Settings): skip,
	 *                                                              price and stock, or every mapped field
	 *
	 * A product of this supplier a rule put in the trash is found by its sku (1) and comes back.
	 */
	public function place( Profile $profile, array $data, Product_Writer $writer, string $key ): array {
		[ $id, $creator ] = $writer->find_sku( (string) $data['sku'] );

		if ( ! $id ) {
			$id      = Lifecycle::trashed( (string) $data['sku'], $profile->id );
			$creator = $id ? $profile->id : '';
		}

		if ( $id && $profile->id === $creator ) {
			return array( 'id' => $id, 'owner' => true, 'as' => 'linked' );
		}

		$shared = '' === $key ? 0 : Links::by_key( $key, $profile->id );

		if ( $shared ) {
			return $this->sharing ? array( 'id' => $shared, 'owner' => false, 'as' => 'shared' ) : array( 'skip' => 'other_supplier' );
		}

		if ( $id && '' !== $creator ) {
			return array( 'skip' => $this->sharing ? 'sku_taken' : 'other_supplier' );
		}

		if ( ! $id ) {
			[ $id, $creator ] = $writer->find_ean( (string) ( $data['ean'] ?? '' ) );

			if ( $id && '' !== $creator ) {
				return $this->sharing ? array() : array( 'skip' => 'other_supplier' );
			}
		}

		if ( ! $id ) {
			return array();
		}

		$adopt = Settings::for( $profile->id )['adopt'];

		return 'none' === $adopt ? array( 'skip' => 'exists' ) : array( 'id' => $id, 'owner' => 'full' === $adopt, 'as' => 'linked', 'adopted' => true );
	}

	/**
	 * A supplier that may not be applied now hands the products it wins to the next best offer.
	 */
	public function release( string $supplier ): int {
		$ids = Links::shared( $supplier, true );

		array_map( array( $this, 'touch' ), $ids );
		$this->settle();
		Links::applied( $supplier, $this->writer->flush()['prices'], array() );

		return count( $ids );
	}

	/**
	 * A removed supplier leaves a batch of its products: those another supplier offers are decided
	 * again among the rest; the others get the removal's action (Lifecycle: keep, unavailable, draft, trash).
	 *
	 * @return int Links taken out; 0 when none are left.
	 */
	public function withdraw( string $supplier, string $action, int $limit ): int {
		$ids    = Links::take( $supplier, $limit );
		$others = Links::for_products( array_filter( $ids ) );

		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			if ( isset( $others[ $id ] ) ) {
				$this->touch( $id );
			} elseif ( 'keep' !== $this->lifecycle->plan( $id, 'removed', $supplier, $action ) ) {
				$this->writer->add( $id, null, 0, null );
			}
		}

		$this->settle();
		Links::applied( $supplier, $this->writer->flush()['prices'], array() );

		return count( $ids );
	}

	/**
	 * After a release, the supplier's shared products are decided again with it back in.
	 */
	public function rejoin( string $supplier ): void {
		array_map( array( $this, 'touch' ), Links::shared( $supplier, false ) );
	}

	/**
	 * The offers of one product, best first, each with the reason it wins, loses or is out.
	 *
	 * @return array[] Link rows with _out, _price, _stock, _priority and _reason.
	 */
	public function explain( int $id ): array {
		$ranked = $this->rank( Links::for_products( array( $id ) )[ $id ] ?? array() );

		foreach ( $ranked as $i => &$offer ) {
			$offer['_reason'] = '' !== $offer['_out'] ? $offer['_out'] : ( 0 === $i ? $this->why( $offer, $ranked[1] ?? null ) : __( 'gubi', 'connect-by-code' ) );
		}

		return $ranked;
	}

	/**
	 * @param array[] $offers Links of one product.
	 * @return array[] Best first; an offer that may not win has a reason in _out.
	 */
	private function rank( array $offers ): array {
		$owner = current( array_filter( $offers, static fn( $l ) => (int) $l['owner'] ) );
		$rule  = 'price';

		if ( $this->choice && $offers ) {
			$rule = (string) ( $this->rules( $this->ruler( $offers ) )?->data['winner_rule'] ?? 'price' );
			$rule = in_array( $rule, Rules::WINNER_RULES, true ) ? $rule : 'price';
		}

		foreach ( $offers as &$offer ) {
			$rules               = $this->rules( $offer['supplier'] );
			$data                = (array) json_decode( (string) $offer['data'], true ) + array( 'sku' => $offer['sku'] );
			$cost                = null === $offer['cost'] ? null : (float) $offer['cost'];
			$offer['_price']     = $rules ? Pricing::price( $cost, $rules, $data ) : null;
			$offer['_stock']     = (bool) $offer['in_stock'] || (int) $offer['stock'] > 0;
			$offer['_status']    = Offer_Writer::status( null === $offer['in_stock'] ? null : (bool) $offer['in_stock'], $data['stock_status'] ?? null );
			$offer['_backorder'] = null === $offer['stock'] && 'onbackorder' === $offer['_status'];
			$offer['_unknown']   = 'unknown' === ( $data['stock_status'] ?? null );
			$offer['_priority']  = (int) ( $rules?->data['priority'] ?? 0 );
			$offer['_rule']      = $rule;
			$offer['_out']       = '';
			$offer['_why']       = $rules ? $this->valid( $offer['supplier'] ) : 'refused';

			if ( 'paused' === $offer['_why'] ) {
				$offer['_out'] = __( 'dobavljač je pauziran', 'connect-by-code' );
			} elseif ( '' !== $offer['_why'] ) {
				$offer['_out'] = __( 'dobavljač trenutačno nije valjan (blokiran, bez dohvata, licenca ili valuta)', 'connect-by-code' );
			} elseif ( ! $this->sharing && $owner && ! (int) $offer['owner'] ) {
				$offer['_out'] = __( 'plan licence ne dopušta dijeljenje proizvoda', 'connect-by-code' );
				$offer['_why'] = 'refused';
			} elseif ( null === $cost || $cost <= 0 ) {
				$offer['_why'] = $rules->excluded( (array) ( $data['category_path'] ?? array() ) ) ? 'excluded' : 'gone';
				$offer['_out'] = 'excluded' === $offer['_why'] ? __( 'kategorija je isključena iz uvoza', 'connect-by-code' ) : __( 'nema u feedu ili nema nabavne cijene', 'connect-by-code' );
			} elseif ( null === $offer['_price'] ) {
				$offer['_out'] = __( 'nema marže', 'connect-by-code' );
				$offer['_why'] = 'refused';
			}
		}

		unset( $offer );

		usort( $offers, fn( $a, $b ) => $this->sort_key( $a ) <=> $this->sort_key( $b ) );

		return $offers;
	}

	private function sort_key( array $o ): array {
		return array( '' !== $o['_out'], ! $o['_stock'], ! $o['_backorder'], 'priority' === $o['_rule'] ? -$o['_priority'] : 0, (float) $o['cost'], -$o['_priority'], $this->order[ $o['supplier'] ] ?? PHP_INT_MAX, (string) $o['sku'] );
	}

	/**
	 * Why the first offer beat the second.
	 */
	private function why( array $won, ?array $next ): string {
		if ( ! $next || '' !== $next['_out'] ) {
			return __( 'jedina valjana ponuda', 'connect-by-code' );
		}

		$steps = array(
			array( $won['_stock'] !== $next['_stock'], __( 'jedina uz zalihu', 'connect-by-code' ) ),
			array( $won['_backorder'] !== $next['_backorder'], __( 'jedina po narudžbi (nitko nema zalihu)', 'connect-by-code' ) ),
			array( 'priority' === $won['_rule'] && $won['_priority'] !== $next['_priority'], __( 'viši prioritet', 'connect-by-code' ) ),
			array( abs( (float) $won['cost'] - (float) $next['cost'] ) >= 0.00005, $won['_stock'] ? __( 'najniža cijena uz zalihu', 'connect-by-code' ) : __( 'najniža cijena (nitko nema zalihu)', 'connect-by-code' ) ),
			array( $won['_priority'] !== $next['_priority'], __( 'neodlučeno → viši prioritet', 'connect-by-code' ) ),
			array( $won['supplier'] !== $next['supplier'], __( 'neodlučeno → ranije dodan dobavljač', 'connect-by-code' ) ),
		);

		foreach ( $steps as [ $applies, $reason ] ) {
			if ( $applies ) {
				return $reason;
			}
		}

		return __( 'neodlučeno → šifra', 'connect-by-code' );
	}

	/** The supplier whose rules count for a product: the owner, else the one added first. */
	private function ruler( array $offers ): string {
		$owner = current( array_filter( $offers, static fn( $l ) => (int) $l['owner'] ) );

		return $owner ? (string) $owner['supplier'] : $this->earliest( $offers );
	}

	private function earliest( array $offers ): string {
		$suppliers = array_unique( array_column( $offers, 'supplier' ) );

		usort( $suppliers, fn( $a, $b ) => ( $this->order[ $a ] ?? PHP_INT_MAX ) <=> ( $this->order[ $b ] ?? PHP_INT_MAX ) );

		return $suppliers[0];
	}

	private function rules( string $supplier ): ?Rules {
		if ( ! array_key_exists( $supplier, $this->rules ) ) {
			$profile = $this->profile( $supplier );

			$this->rules[ $supplier ] = $profile ? Rules::for( $profile ) : null;
		}

		return $this->rules[ $supplier ];
	}

	/**
	 * Why the supplier's offers take no part now: '' (they do), failed (temporary: a blocked source,
	 * no catalog yet), paused (Lifecycle::withheld()) or refused (licence, currency, removed).
	 */
	private function valid( string $supplier ): string {
		if ( ! isset( $this->valid[ $supplier ] ) ) {
			$profile = $this->profile( $supplier );

			if ( ! $profile ) {
				$this->valid[ $supplier ] = 'refused';
			} elseif ( Profiles::blocked( $profile ) ) {
				$this->valid[ $supplier ] = 'failed';
			} elseif ( '' !== Profiles::refuse( $profile ) ) {
				$this->valid[ $supplier ] = 'refused';
			} else {
				$this->valid[ $supplier ] = in_array( $supplier, Lifecycle::withheld(), true ) ? 'paused' : '';
			}
		}

		return $this->valid[ $supplier ];
	}

	private function profile( string $supplier ): ?Profile {
		try {
			return Profiles::get( $supplier );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}
}
