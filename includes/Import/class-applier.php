<?php
/**
 * Step 3: applies what changed in cbc_feed to the shop, in batches from a cursor.
 *
 *   offer_hash changed   → price and stock through the fast path (Offer_Writer, no save())
 *   content_hash changed → content through WC_Product, only for products this supplier created
 *   new row              → product created, or an existing one linked (adopt_existing)
 *   left the catalog     → stock 0 and out of stock; nothing is ever deleted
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
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Applier {

	private const BATCH = 200;

	/** Marks a row whose product was set out of stock because the row left the catalog. */
	public const GONE = 'gone';

	/** Share of memory_limit after which a run stops at the end of its batch. */
	private const MEMORY_SHARE = 0.7;

	private array $counts;

	/**
	 * @param Profile $profile The supplier.
	 * @param int     $seconds Time budget; 0 runs until done (WP-CLI).
	 * @return array Counts, skip reasons, done, error, seconds, memory.
	 */
	public function run( Profile $profile, int $seconds = 0 ): array {
		$started      = microtime( true );
		$this->counts = array(
			'created' => 0,
			'linked'  => 0,
			'offer'   => 0,
			'content' => 0,
			'gone'    => 0,
			'failed'  => 0,
			'skipped' => array(),
			'done'    => false,
			'error'   => '',
		);

		$error = $this->refuse( $profile );

		if ( '' !== $error ) {
			Log::error( $profile->id, 'apply_refused', $error );

			return array_merge( $this->counts, array( 'error' => $error ) );
		}

		$state   = Profiles::state( $profile->id );
		$cursor  = (int) ( $state['apply_cursor'] ?? 0 );
		$writer  = new Product_Writer( $profile );
		$offers  = new Offer_Writer();
		$catalog = $profile->catalog_sources();
		$limit   = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		wp_defer_term_counting( true );

		while ( true ) {
			$rows = $this->candidates( $profile->id, $cursor, (int) $state['good_run'] );

			if ( ! $rows ) {
				$this->counts['done'] = true;
				$cursor               = 0;
				break;
			}

			$links   = Links::for_skus( $profile->id, array_column( $rows, 'sku' ) );
			$applied = array();

			foreach ( $rows as $row ) {
				$applied[ (int) $row['id'] ] = $this->row( $profile, $row, $links[ $row['sku'] ] ?? null, $writer, $offers, $catalog, (int) $state['good_run'] );
				$cursor                      = (int) $row['id'];
			}

			// Content saves above come first, so their lookup table update cannot overwrite these prices.
			$offers->flush();
			$this->mark( array_filter( $applied ) );

			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$over_time   = $seconds > 0 && microtime( true ) - $started >= $seconds;
			$over_memory = $limit > 0 && memory_get_usage( true ) > $limit * self::MEMORY_SHARE;

			if ( $over_time || $over_memory ) {
				break;
			}
		}

		wp_defer_term_counting( false );

		$state                 = Profiles::state( $profile->id );
		$state['apply_cursor'] = $cursor;
		Profiles::save_state( $profile->id, $state );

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
	 * Why the supplier may not be applied now, or an empty string.
	 */
	private function refuse( Profile $profile ): string {
		$state = Profiles::state( $profile->id );

		foreach ( $state['sources'] as $id => $source ) {
			if ( ! empty( $source['blocked'] ) ) {
				/* translators: 1: source id, 2: reason */
				return sprintf( __( 'Izvor %1$s je blokiran (%2$s). Katalog se ne mijenja dok sljedeći dohvat ne uspije.', 'connect-by-code' ), $id, $source['blocked'] );
			}
		}

		if ( (int) $state['good_run'] < 1 && $profile->catalog_sources() ) {
			return __( 'Dobavljač još nema uspješan dohvat kataloga (wp cbc fetch).', 'connect-by-code' );
		}

		if ( ! License::is_active() ) {
			if ( 'production' === wp_get_environment_type() ) {
				return __( 'Licenca nije aktivna.', 'connect-by-code' );
			}

			Log::warning( $profile->id, 'no_license', __( 'Licenca nije aktivna; primjena je dopuštena samo izvan produkcije.', 'connect-by-code' ) );

			return '';
		}

		$position = array_search( $profile->id, array_keys( Profiles::all() ), true );

		if ( false === $position || $position >= License::suppliers_limit() ) {
			/* translators: %d: number of suppliers */
			return sprintf( __( 'Plan licence dopušta %d dobavljača; ovaj je izvan ograničenja.', 'connect-by-code' ), License::suppliers_limit() );
		}

		return '';
	}

	private function candidates( string $supplier, int $cursor, int $good_run ): array {
		global $wpdb;

		$table = Schema::feed();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data, content_hash, offer_hash, content_applied, offer_applied, run FROM {$table} WHERE supplier = %s AND id > %d AND ( offer_hash <> offer_applied OR content_hash <> content_applied OR run < %d ) ORDER BY id LIMIT %d", $supplier, $cursor, $good_run, self::BATCH ), ARRAY_A );
	}

	/**
	 * Decides and writes one row.
	 *
	 * @return array|null New content_applied and offer_applied, or null to leave the row for later.
	 */
	private function row( Profile $profile, array $row, ?array $link, Product_Writer $writer, Offer_Writer $offers, array $catalog, int $good_run ): ?array {
		$data   = (array) json_decode( (string) $row['data'], true );
		$sku    = (string) $row['sku'];
		$ean    = (string) ( $data['ean'] ?? '' );
		$cost   = isset( $data['cost'] ) ? (float) $data['cost'] : null;
		$stock  = isset( $data['stock'] ) ? (int) $data['stock'] : null;
		$listed = (int) $row['run'] >= $good_run || ! array_intersect( $catalog, (array) ( $data['_sources'] ?? array() ) );

		if ( ! $listed ) {
			if ( ! $link || self::GONE === $row['offer_applied'] ) {
				return null;
			}

			$offers->add( (int) $link['product_id'], null, 0, false );
			Links::save( $profile->id, $sku, (int) $link['product_id'], $ean, $cost, 0 );
			++$this->counts['gone'];

			return array( $row['content_applied'], self::GONE );
		}

		$done = array( $row['content_hash'], $row['offer_hash'] );

		if ( $link ) {
			$id = (int) $link['product_id'];

			if ( ! in_array( get_post_status( $id ), array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
				// Deleted or trashed in the shop: the shop's choice, it is not created again.
				$this->skip( 'deleted_in_shop' );

				return $done;
			}

			if ( $row['content_hash'] !== $row['content_applied'] && $writer->owned( $id ) ) {
				$writer->update_content( $id, $data );
				++$this->counts['content'];
			}

			if ( $row['offer_hash'] !== $row['offer_applied'] ) {
				$price = Pricing::price( $cost, $profile );

				if ( null === $price && null === $profile->default_margin ) {
					$this->skip( 'no_margin' );

					return array( $row['content_hash'], $row['offer_applied'] );
				}

				$offers->add( $id, $price, $stock, $data['in_stock'] ?? null );
				Links::save( $profile->id, $sku, $id, $ean, $cost, $stock );
				++$this->counts['offer'];
			}

			return $done;
		}

		$reason = $this->unfit( $profile, $data, $cost );

		if ( '' !== $reason ) {
			$this->skip( $reason );

			return null;
		}

		[ $id, $creator ] = $writer->find( $sku, $ean );

		// Another supplier's product: sharing one product between suppliers is step 5 (winner by EAN).
		if ( $id && '' !== $creator && $profile->id !== $creator ) {
			$this->skip( 'other_supplier' );

			return null;
		}

		if ( $id && '' === $creator && ! $profile->adopt_existing ) {
			$this->skip( 'exists' );

			return null;
		}

		$price = Pricing::price( $cost, $profile );

		if ( $id ) {
			// Ours from an interrupted run, or adopted: link it, write price and stock, keep content.
			$offers->add( $id, $price, $stock, $data['in_stock'] ?? null );
			Links::save( $profile->id, $sku, $id, $ean, $cost, $stock );
			++$this->counts['linked'];

			return $done;
		}

		try {
			$id = $writer->create( $data, $price );
		} catch ( \Exception $e ) {
			++$this->counts['failed'];
			/* translators: 1: sku, 2: error */
			Log::error( $profile->id, 'create_failed', sprintf( __( 'Proizvod %1$s nije kreiran: %2$s', 'connect-by-code' ), $sku, $e->getMessage() ) );

			return null;
		}

		Links::save( $profile->id, $sku, $id, $ean, $cost, $stock );
		++$this->counts['created'];

		return $done;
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

		if ( null === $profile->default_margin ) {
			return 'no_margin';
		}

		if ( $profile->only_in_stock && true !== ( $data['in_stock'] ?? null ) ) {
			return 'out_of_stock';
		}

		return '';
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $applied content_applied, offer_applied by row id.
	 */
	private function mark( array $applied ): void {
		global $wpdb;

		if ( ! $applied ) {
			return;
		}

		$table   = Schema::feed();
		$content = array();
		$offer   = array();

		foreach ( $applied as $id => [ $c, $o ] ) {
			$content[] = $wpdb->prepare( 'WHEN %d THEN %s', $id, $c );
			$offer[]   = $wpdb->prepare( 'WHEN %d THEN %s', $id, $o );
		}

		$ids = implode( ',', array_map( 'intval', array_keys( $applied ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- parts prepared above.
		$wpdb->query( "UPDATE {$table} SET content_applied = CASE id " . implode( ' ', $content ) . ' END, offer_applied = CASE id ' . implode( ' ', $offer ) . " END WHERE id IN ({$ids})" );
	}

	private function skip( string $reason ): void {
		$this->counts['skipped'][ $reason ] = ( $this->counts['skipped'][ $reason ] ?? 0 ) + 1;
	}

	private function summary( Profile $profile ): void {
		$c = $this->counts;

		if ( Pricing::$fallback_used && 'yes' === get_option( 'woocommerce_prices_include_tax' ) ) {
			/* translators: %s: VAT rate */
			Log::warning( $profile->id, 'vat_fallback', sprintf( __( 'Trgovina nema standardnu poreznu stopu; za cijene s PDV-om korišteno je %s %%.', 'connect-by-code' ), Pricing::FALLBACK_VAT ) );
		}

		if ( ! empty( $c['skipped']['no_margin'] ) ) {
			/* translators: %d: number of rows */
			Log::warning( $profile->id, 'no_margin', sprintf( __( 'Bez marže: %d zapisa preskočeno. Postavite default_margin u profilu.', 'connect-by-code' ), $c['skipped']['no_margin'] ) );
		}

		Log::info(
			$profile->id,
			'applied',
			/* translators: 1: created, 2: linked, 3: price/stock, 4: content, 5: left the feed, 6: skipped */
			sprintf( __( 'Kreirano %1$d, povezano %2$d, cijena/zaliha %3$d, sadržaj %4$d, nestalo iz feeda %5$d, preskočeno %6$d.', 'connect-by-code' ), $c['created'], $c['linked'], $c['offer'], $c['content'], $c['gone'], array_sum( $c['skipped'] ) ),
			array(
				'skipped' => $c['skipped'],
				'failed'  => $c['failed'],
				'done'    => $c['done'],
			)
		);
	}
}
