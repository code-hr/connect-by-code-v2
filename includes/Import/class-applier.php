<?php
/**
 * Step 3: applies what changed in cbc_feed to the shop, in batches from a cursor.
 *
 *   offer_hash changed   → the link's offer is updated and Offers decides the product again: the
 *                          winner's price and stock go through the fast path (Offer_Writer, no save())
 *   content_hash changed → content through WC_Product, only for products this supplier created
 *   new row              → linked to another supplier's product with the same sku (the only identity;
 *                          the EAN never matches), linked to the shop's own (rule adopt), or created as
 *                          the product rules say (Settings: create, skip out of stock, backorder, status)
 *   left the catalog     → the offer leaves; with no offer left, the rule for it (Lifecycle). Nothing
 *                          is ever deleted
 *   rules changed        → Repricer pass over the supplier's products (prices, categories)
 *
 * While a source that decides which products there are failed (Faults::held()), only the links
 * there are take new values: no product is made or linked, nothing leaves the catalog, no orphans.
 *
 * Prices come from Rules (article > brand > category > default margin); a price changed in the
 * shop by hand is kept (manual) unless --force. Categories are set only on products we created.
 *
 * Every row is marked applied right after its write, so a run that stops halfway continues
 * without duplicates and a second run right after the first changes nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Database\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Lock_Lost;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Applier {

	/** Marks a row whose product was set out of stock because the row left the catalog. */
	public const GONE = 'gone';

	/** all: everything; offer: new products, price, stock, winner, left the feed; content: content of ours. */
	public const MODES = array( 'all', 'offer', 'content' );

	private array $counts;

	private Rules $rules;
	private Categories $categories;
	private Repricer $repricer;
	private Offers $offers;

	/** The supplier's product rules (Settings::for()), read once per run. */
	private array $settings;

	/** The shop's own products may be linked now (rule adopt, confirmed when the supplier has products). */
	private bool $adopt = false;

	/** An identity source failed (Faults::held()): existing links only. */
	private bool $hold = false;

	/** Suppliers may share products; null asks the license (tests set it). */
	public ?bool $sharing = null;

	/** One of MODES: the scheduler runs offer often and content rarely; WP-CLI apply runs all. */
	public string $mode = 'all';

	/** Time and memory of this task; null: $seconds of run(), or unlimited. */
	public ?Budget $budget = null;

	/**
	 * @param Profile    $profile The supplier.
	 * @param int        $seconds Time budget when no Budget is set; 0 runs until done (WP-CLI).
	 * @param bool       $force   Full recalculation pass; prices changed by hand are overwritten.
	 * @param Rules|null $rules   The supplier's rules (tests pass their own license levels).
	 * @return array Counts, skip reasons, done, error, seconds, memory.
	 */
	public function run( Profile $profile, int $seconds = 0, bool $force = false, ?Rules $rules = null ): array {
		$started      = microtime( true );
		$this->counts = array(
			'created'       => 0,
			'linked'        => 0,
			'offer'         => 0,
			'content'       => 0,
			'gone'          => 0,
			'failed'        => 0,
			'categorized'   => 0,
			'repriced'      => 0,
			'overwritten'   => 0,
			'terms_created' => 0,
			'shared'        => 0,
			'winner'        => 0,
			'written'       => 0,
			'skipped'       => array(),
			'done'          => false,
			'error'         => '',
		);

		$error   = Profiles::refuse( $profile );
		$offers  = new Offer_Writer();
		$state   = Profiles::state( $profile->id );
		$this->rules  = $rules ?? Rules::for( $profile );
		$this->offers = new Offers( $offers, $this->rules );

		$this->offers->sharing = $this->sharing ?? $this->offers->sharing;

		if ( '' !== $error ) {
			Log::error( $profile->id, 'apply_refused', $error );

			// Its offers leave the products it wins until it may be applied again.
			$state['released'] = $this->offers->release( $profile->id ) > 0 || ! empty( $state['released'] );
			Profiles::save_state( $profile->id, $state );

			return array_merge( $this->counts, array( 'error' => $error ) );
		}

		if ( ! License::is_active() ) {
			Log::warning( $profile->id, 'no_license', __( 'Licenca nije aktivna; primjena je dopuštena samo u razvojnoj kopiji plugina izvan produkcije.', 'connect-by-code' ) );
		}

		$cursor  = (int) ( $state['apply_cursor'] ?? 0 );
		$writer  = new Product_Writer( $profile );
		$catalog = $profile->catalog_sources();

		if ( 'offer' !== $this->mode && $this->targets( $profile, $writer ) ) {
			$cursor = 0;
		}
		$budget  = $this->budget ?? new Budget( $seconds > 0 ? $seconds : INF );
		$over    = array( $budget, 'over' );
		$rate    = $state['rate']['apply'] ?? null;

		$offers->force    = $force;
		$this->categories = new Categories( $this->rules );
		$this->repricer   = new Repricer( $profile, $this->rules, $this->categories, $offers, $this->offers );

		wp_defer_term_counting( true );

		$this->hold     = (bool) Faults::held( $profile );
		$first          = ! isset( Links::counts()[ $profile->id ] );
		$this->settings = Settings::for( $profile->id );
		$this->adopt    = 'none' !== $this->settings['adopt'] && ( $first || Settings::adopted( $profile->id ) === $this->settings['adopt'] );

		if ( $first ) {
			Progress::creating();
		}

		Progress::phase( 'apply' );
		Progress::rows( Schema::feed(), $profile->id, $cursor );

		while ( true ) {
			$rows = Staging::candidates( $profile->id, $cursor, (int) $state['good_run'], $this->mode, $budget->batch( $rate ) );
			$time = microtime( true );
			$used = memory_get_usage();

			if ( ! $rows ) {
				$this->counts['done'] = true;
				$cursor               = 0;
				break;
			}

			$links   = Links::for_skus( $profile->id, array_column( $rows, 'sku' ) );
			$applied = array();

			foreach ( $rows as $row ) {
				// A job that lost the supplier's lock writes no product more (Lock).
				Lock::check();
				$applied[ (int) $row['id'] ] = $this->row( $profile, $row, $links[ $row['sku'] ] ?? null, $writer, $catalog, (int) $state['good_run'] );
				$cursor                      = (int) $row['id'];
			}

			// Content saves above come first, so their lookup table update cannot overwrite these prices.
			$this->commit();
			Staging::applied( array_filter( $applied ) );
			Progress::rows( Schema::feed(), $profile->id, $cursor );

			$rate = Budget::learn( $rate, count( $rows ), microtime( true ) - $time, memory_get_usage() - $used );

			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			if ( $budget->over() ) {
				break;
			}
		}

		$state                  = Profiles::state( $profile->id );
		$state['apply_cursor']  = $cursor;
		$state['rate']['apply'] = $rate;

		if ( $this->counts['done'] && 'content' !== $this->mode && ! $this->hold ) {
			$this->orphans( $profile );
		}

		// Photos of products never noted (before step 9, content unchanged): into the photos' queue.
		if ( $this->counts['done'] && 'offer' !== $this->mode ) {
			$writer->photos();
		}

		if ( $this->counts['done'] && 'content' !== $this->mode && empty( $this->counts['skipped']['adopt_pending'] ) ) {
			Alerts::clear( $profile->id, 'adopt' );
		}

		if ( $this->counts['done'] && 'content' !== $this->mode && ! empty( $state['released'] ) ) {
			$this->offers->rejoin( $profile->id );
			$this->commit();
			$state['released'] = false;
		}

		Profiles::save_state( $profile->id, $state );

		if ( $this->counts['done'] && 'content' !== $this->mode && $this->repricer->due() ) {
			$this->counts['done'] = $this->repricer->run( $over );
		}

		wp_defer_term_counting( false );

		$this->counts                       = array_merge( $this->counts, $this->repricer->counts, array( 'terms_created' => $this->categories->created, 'winner' => $this->offers->changed ) );
		$this->counts['skipped']['manual'] = $this->counts['manual'];
		$this->counts['skipped']           = array_filter( $this->counts['skipped'] );
		unset( $this->counts['manual'] );

		$this->summary( $profile );

		return array_merge(
			$this->counts,
			array(
				'seconds' => round( microtime( true ) - $started, 2 ),
				'memory'  => memory_get_peak_usage( true ),
			)
		);
	}

	/**
	 * Products this supplier made that nothing links to any more (Lifecycle::orphans()); more than a
	 * few at once wait for the shop's confirmation on the tab Postavke.
	 */
	private function orphans( Profile $profile ): void {
		$found = $this->offers->lifecycle->orphans( $profile->id, $this->rules, true );

		$this->counts['gone'] += $found['excluded'] + $found['gone'];

		if ( $found['pending'] ) {
			Alerts::set( $profile->id, 'lifecycle', implode( ' ', Lifecycle::notice( $found['found'] ) ) );
		} else {
			Alerts::clear( $profile->id, 'lifecycle' );
		}
	}

	/**
	 * Ends a batch: winners of the touched products, then everything queued is written.
	 */
	private function commit(): void {
		$this->offers->settle();
		$this->counts['written'] += count( $this->repricer->commit()['written'] );
	}

	/**
	 * The shop's targets the profile maps, against the last run: one that is back (or the licence
	 * includes again) has its supplier's content written again, so products get what they missed;
	 * a change in those not written is logged.
	 *
	 * @return bool Content is written again from the start.
	 */
	private function targets( Profile $profile, Product_Writer $writer ): bool {
		$shop  = $writer->shop();
		$now   = array( 'write' => array_merge( array_keys( $shop['write'] ), array_map( static fn( $t ) => 'brand>' . $t, $shop['brand'] ) ), 'skip' => $shop['skip'] );
		$state = Profiles::state( $profile->id );
		// Before: WooCommerce's brands only (as always); a target or brand taxonomy mapped since is
		// written to every product.
		$had   = $state['targets'] ?? array( 'write' => array_intersect( $now['write'], array( 'brand>product_brand' ) ), 'skip' => array() );
		$back  = (bool) array_diff( $now['write'], $had['write'] );

		if ( $back ) {
			Staging::rewrite( $profile->id );
		}

		if ( $now['skip'] && $now['skip'] !== $had['skip'] ) {
			/* translators: %s: mapped fields */
			Log::warning( $profile->id, 'target_missing', sprintf( __( 'Mapirana polja trenutačno nisu dostupna u trgovini ili licenci i ne upisuju se dok se ne vrate: %s', 'connect-by-code' ), implode( ', ', $now['skip'] ) ) );
		}

		if ( $now !== $had || ! isset( $state['targets'] ) ) {
			$state['targets'] = $now;
			Profiles::save_state( $profile->id, $state );
		}

		return $back;
	}

	/**
	 * Decides and writes one row.
	 *
	 * @return array|null New content_applied and offer_applied, or null to leave the row for later.
	 */
	private function row( Profile $profile, array $row, ?array $link, Product_Writer $writer, array $catalog, int $good_run ): ?array {
		$data   = (array) json_decode( (string) $row['data'], true );
		$sku    = (string) $row['sku'];
		$cost   = isset( $data['cost'] ) ? (float) $data['cost'] : null;
		$listed = (int) $row['run'] >= $good_run || ! array_intersect( $catalog, (array) ( $data['_sources'] ?? array() ) );

		$content = 'offer' !== $this->mode;
		$offer   = 'content' !== $this->mode;

		// An unticked category is treated as gone from the feed: out of stock, never deleted.
		if ( $listed && $this->rules->excluded( (array) ( $data['category_path'] ?? array() ) ) ) {
			$listed = false;

			if ( ! $link && $offer ) {
				$this->skip( 'excluded' );
			}
		}

		if ( $link ) {
			$guard = Product_Writer::guarded( (int) $link['product_id'] );

			if ( '' !== $guard ) {
				$this->skip( $guard );

				return null;
			}
		}

		if ( ! $listed ) {
			if ( ! $offer || ! $link || self::GONE === $row['offer_applied'] ) {
				return null;
			}

			// Nothing leaves while the catalog cannot be read: the row waits for a valid one.
			if ( $this->hold ) {
				$this->skip( 'held' );

				return null;
			}

			// The offer leaves; with nobody else offering the product, it goes out of stock.
			Links::save( $profile->id, $sku, (int) $link['product_id'], array_merge( $data, array( 'stock' => 0, 'in_stock' => false ) ), null, false );
			$this->offers->touch( (int) $link['product_id'] );
			++$this->counts['gone'];

			return array( $row['content_applied'], self::GONE );
		}

		$done = array( $content ? $row['content_hash'] : $row['content_applied'], $offer ? $row['offer_hash'] : $row['offer_applied'] );

		if ( $link ) {
			$id = (int) $link['product_id'];

			if ( ! in_array( get_post_status( $id ), array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) && ! Lifecycle::auto( $id ) ) {
				// Deleted or trashed in the shop: the shop's choice, it is not created again. One a rule
				// put in the trash comes back (Lifecycle).
				$this->skip( 'deleted_in_shop' );

				return $done;
			}

			if ( $content && $row['content_hash'] !== $row['content_applied'] && (int) $link['owner'] && ! Product_Writer::prices_only( $id ) ) {
				$writer->update_content( $id, $data );
				++$this->counts['content'];
			}

			$this->repricer->category( $id, $link, $data );

			if ( $offer && $row['offer_hash'] !== $row['offer_applied'] ) {
				if ( null === Pricing::price( $cost, $this->rules, $data ) && null !== $cost && $cost > 0 ) {
					$this->skip( 'rate' === Pricing::quote( $cost, $this->rules, $data )['why'] ? 'no_rate' : 'no_margin' );

					return array( $done[0], $row['offer_applied'] );
				}

				$this->offers->touch( $id );
				++$this->counts['offer'];
			}

			if ( $offer ) {
				// A content run leaves the applied offer alone: the next offer run brings it in.
				Links::save( $profile->id, $sku, $id, $data, $cost );
			}

			return $done;
		}

		if ( ! $offer ) {
			// New products are made by offer runs.
			return null;
		}

		// No new product or link while a source that decides which products there are failed.
		if ( $this->hold ) {
			$this->skip( 'held' );

			return null;
		}

		if ( \ConnectByCode\Migration\Hold::blocks( $profile->id, $sku ) ) {
			$this->skip( 'migration_hold' );

			return null;
		}

		$reason = $this->unfit( $profile, $data, $cost );

		if ( '' !== $reason ) {
			$this->skip( $reason );

			return null;
		}

		$place = $this->offers->place( $profile, $data, $writer );

		if ( isset( $place['skip'] ) ) {
			$this->skip( $place['skip'] );

			return null;
		}

		if ( isset( $place['id'] ) && ! empty( $place['adopted'] ) && ! $this->adopt ) {
			// Linking the shop's own products waits for the shop's confirmation (tab Postavke).
			$this->skip( 'adopt_pending' );

			return null;
		}

		if ( isset( $place['id'] ) ) {
			$cost = isset( $data['cost'] ) ? (float) $data['cost'] : null;

			Links::save( $profile->id, $sku, $place['id'], $data, $cost, $place['owner'] );
			$this->repricer->category( $place['id'], array( 'owner' => $place['owner'], 'term_id' => 0 ), $data );
			$this->offers->touch( $place['id'] );
			++$this->counts[ $place['as'] ];

			// A product of ours linked again gets its content now, also in an offer run.
			if ( $place['owner'] && $row['content_hash'] !== $row['content_applied'] ) {
				$writer->update_content( $place['id'], $data );
				++$this->counts['content'];
				$done[0] = $row['content_hash'];
			}

			return $done;
		}

		$quote = Pricing::quote( $cost, $this->rules, $data );
		$price = $quote['regular'];
		$term  = $this->categories->resolve( (array) ( $data['category_path'] ?? array() ), Categories::label( $data ) );

		try {
			$id = $writer->create( $data, $price, $term, $quote['sale'] );
		} catch ( Lock_Lost $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			++$this->counts['failed'];
			/* translators: 1: sku, 2: error */
			Log::error( $profile->id, 'create_failed', sprintf( __( 'Proizvod %1$s nije kreiran: %2$s', 'connect-by-code' ), $sku, $e->getMessage() ) );

			return null;
		}

		Links::save( $profile->id, $sku, $id, $data, $cost, true );
		Links::applied( $profile->id, null === $price ? array() : array( $id => $price ), array( $id => $term ) );
		++$this->counts['created'];
		Progress::creating();

		// A new product gets its content now, also in an offer run.
		return array( $row['content_hash'], $row['offer_hash'] );
	}

	/**
	 * Why a new row may not become a product, or an empty string.
	 */
	private function unfit( Profile $profile, array $data, ?float $cost ): string {
		if ( '' === trim( (string) ( $data['name'] ?? '' ) ) ) {
			return 'no_name';
		}

		if ( ! $profile->creatable( $data ) ) {
			return 'require_sources';
		}

		if ( null === $cost || $cost <= 0 ) {
			return 'no_cost';
		}

		$why = Pricing::quote( $cost, $this->rules, $data )['why'];

		if ( '' !== $why ) {
			return 'rate' === $why ? 'no_rate' : 'no_margin';
		}

		$backorder = 'onbackorder' === ( $data['stock_status'] ?? null );

		if ( ! $this->settings['create'] ) {
			return 'create_off';
		}

		if ( $backorder && ! $this->settings['backorder'] ) {
			return 'backorder';
		}

		// Created later, when it is in stock.
		if ( $this->settings['skip_out_of_stock'] && true !== ( $data['in_stock'] ?? null ) && ! $backorder ) {
			return 'out_of_stock';
		}

		// A missing URL in the feed, not a download that failed later (Images keeps the product).
		if ( ! empty( $this->settings['skip_no_image'] ) && ! self::photo( $data ) ) {
			return 'no_image';
		}

		return '';
	}

	/** The feed names a photo. An empty value is not the same as a download that has not finished. */
	private static function photo( array $data ): bool {
		if ( is_string( $data['image'] ?? null ) && '' !== trim( $data['image'] ) ) {
			return true;
		}

		foreach ( array( 'gallery', 'images' ) as $key ) {
			if ( is_array( $data[ $key ] ?? null ) && array() !== $data[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	private function skip( string $reason ): void {
		$this->counts['skipped'][ $reason ] = ( $this->counts['skipped'][ $reason ] ?? 0 ) + 1;
	}

	private function summary( Profile $profile ): void {
		$c = $this->counts;

		if ( ! empty( $c['skipped']['adopt_pending'] ) ) {
			/* translators: %d: number of products */
			Alerts::set( $profile->id, 'adopt', sprintf( __( 'Postojećih proizvoda trgovine s istim SKU-om (šifrom proizvoda) koji čekaju povezivanje: %d. Povezuju se tek kad potvrdiš na tabu Postavke.', 'connect-by-code' ), $c['skipped']['adopt_pending'] ) );
		}

		if ( ! empty( $c['skipped']['no_margin'] ) ) {
			/* translators: %d: number of rows */
			$text = sprintf( __( 'Bez marže: %d zapisa preskočeno. Postavite maržu (wp cbc margin set).', 'connect-by-code' ), $c['skipped']['no_margin'] );
			Log::warning( $profile->id, 'no_margin', $text );
			Alerts::set( $profile->id, 'no_margin', $text );
		} elseif ( $c['done'] && 'content' !== $this->mode ) {
			Alerts::clear( $profile->id, 'no_margin' );
		}

		if ( ! empty( $c['skipped']['no_rate'] ) ) {
			/* translators: %d: number of rows */
			Log::warning( $profile->id, 'currency', sprintf( __( 'Cijena u valuti bez upisanog tečaja: %d zapisa preskočeno. Tečaj se upisuje na kartici Ponuda.', 'connect-by-code' ), $c['skipped']['no_rate'] ) );
		}

		Log::info(
			$profile->id,
			'applied',
			/* translators: 1: created, 2: linked, 3: linked to another supplier's product, 4: winner changed, 5: price/stock, 6: content, 7: left the feed, 8: categorized, 9: repriced, 10: new categories, 11: skipped */
			sprintf( __( 'Kreirano %1$d, povezano %2$d, povezano s drugim dobavljačem %3$d, promijenjen pobjednik %4$d, cijena/zaliha %5$d, sadržaj %6$d, nestalo iz feeda %7$d, kategorizirano %8$d, cijena preračunata %9$d, novih kategorija %10$d, preskočeno %11$d.', 'connect-by-code' ), $c['created'], $c['linked'], $c['shared'], $c['winner'], $c['offer'], $c['content'], $c['gone'], $c['categorized'], $c['repriced'], $c['terms_created'], array_sum( $c['skipped'] ) ),
			array(
				'skipped'     => $c['skipped'],
				'failed'      => $c['failed'],
				'overwritten' => $c['overwritten'],
				'written'     => $c['written'],
				'done'        => $c['done'],
			)
		);
	}
}
