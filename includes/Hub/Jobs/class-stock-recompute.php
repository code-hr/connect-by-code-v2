<?php
/**
 * Saved stock rules (2.1.7) applied to the whole local catalog, from what is stored: the catalog content
 * and the price list's own values (offer_fields). Nothing is asked of the supplier.
 *
 * It runs in slices by SKU and goes on after an interruption from the SKU it reached. While it runs
 * (connections.stock_at) the shop's reads wait (Api\Catalog: preparing), so an import never mixes rows
 * of the old rules with rows of the new. Rules saved again during the run start it over. At the end
 * price and stock of the linked products are written again (Import::request_offers_rewrite()), never
 * their content.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Jobs;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

class Stock_Recompute {

	/** Seconds one slice may take. */
	private const SECONDS = 20;

	private const BATCH = 500;

	public function run( array $payload, int $attempt ): void {
		$id         = (int) ( $payload['connection'] ?? 0 );
		$connection = Connections::by_id( $id );

		if ( null === $connection || null === ( $connection['stock_at'] ?? null ) ) {
			return;
		}

		Worker::guard( $id );

		// A refresh that already writes finishes first (it writes the new rules from its next slice on).
		if ( ! Catalogs::claim( $id ) ) {
			throw new Retry_Later( 30, 'Katalog se upravo osvježava.' );
		}

		try {
			$settings = json_decode( (string) ( $connection['settings'] ?? '' ), true );
			$rules    = is_array( $settings ) ? Stock_Rules::from( $settings ) : null;
			$revision = self::revision( $rules );
			$after    = $revision === (string) ( $payload['revision'] ?? '' ) ? (string) ( $payload['after'] ?? '' ) : '';
			$next     = self::slice( $id, $rules, $after, microtime( true ) + self::SECONDS );
		} finally {
			Catalogs::unclaim( $id );
		}

		if ( null !== $next ) {
			Queue::push(
				'stock_rules',
				array(
					'connection' => $id,
					'revision'   => $revision,
					'after'      => $next,
				)
			);

			return;
		}

		// Done only for the rules it applied: rules saved meanwhile keep the mark and run again.
		$now = Connections::by_id( $id );
		$now = json_decode( (string) ( $now['settings'] ?? '' ), true );

		if ( self::revision( is_array( $now ) ? Stock_Rules::from( $now ) : null ) !== $revision ) {
			Queue::push( 'stock_rules', array( 'connection' => $id ) );

			return;
		}

		Store::recount( $id );
		Db::run( 'UPDATE {connections} SET stock_at = NULL WHERE id = ?', array( $id ) );
		Import::request_offers_rewrite( (string) $connection['supplier'] );
	}

	/**
	 * @param array<string, mixed>|null $rules
	 */
	public static function revision( ?array $rules ): string {
		return null === $rules ? 'none' : md5( (string) wp_json_encode( $rules ) );
	}

	/**
	 * One slice from the SKU after $after. Each row gets the rules' result (none without rules) and the offer
	 * hash that goes with it, so the next price list compares like for like.
	 *
	 * @param array<string, mixed>|null $rules
	 * @return string|null The SKU to go on after, null when the catalog is done.
	 */
	public static function slice( int $connection, ?array $rules, string $after, float $until = INF ): ?string {
		do {
			Worker::alive();

			$rows = Db::rows(
				'SELECT sku, price, retail_price, stock, availability, on_sale, on_request, stock_state, offer_fields, offer_hash, content
				FROM {catalog_products} WHERE connection_id = ? AND sku > ? ORDER BY sku LIMIT ' . self::BATCH,
				array( $connection, $after )
			);

			if ( array() === $rows ) {
				return null;
			}

			$updates = array();

			foreach ( $rows as $row ) {
				$after = (string) $row['sku'];
				$offer = array(
					'price'        => null === $row['price'] ? null : (float) $row['price'],
					'retail_price' => null === $row['retail_price'] ? null : (float) $row['retail_price'],
					'stock'        => null === $row['stock'] ? null : (int) $row['stock'],
					'availability' => null === $row['availability'] ? null : (int) $row['availability'],
					'on_sale'      => (bool) (int) $row['on_sale'],
					'on_request'   => (bool) (int) $row['on_request'],
				);
				$state = null;
				$kept  = null;

				if ( null !== $rules ) {
					$content = json_decode( (string) $row['content'], true );
					$kept    = json_decode( (string) ( $row['offer_fields'] ?? '' ), true );
					$kept    = is_array( $kept ) ? $kept : null;
					$state   = Stock_Rules::state( $rules, $offer, $kept, is_array( $content ) ? $content : array() );

					$offer['stock_state']  = $state;
					$offer['offer_fields'] = $kept;
					$offer['offer_used']   = Stock_Rules::keep( Stock_Rules::keys( $rules ), $kept ?? array() );
				}

				$hash = Product_Writer::offer_hash( $offer );
				$old  = null === $row['stock_state'] ? null : (int) $row['stock_state'];

				if ( $old !== $state || $hash !== (string) $row['offer_hash'] || ( null === $rules && null !== $row['offer_fields'] ) ) {
					$updates[] = array( $state, null === $kept ? null : (string) wp_json_encode( $kept ), $hash, $connection, $after );
				}
			}

			if ( array() !== $updates ) {
				Db::transaction(
					static function () use ( $updates ): void {
						foreach ( $updates as $update ) {
							Db::run( 'UPDATE {catalog_products} SET stock_state = ?, offer_fields = ?, offer_hash = ?, offer_changed_at = UTC_TIMESTAMP() WHERE connection_id = ? AND sku = ?', $update );
						}
					}
				);
			}
		} while ( microtime( true ) < $until );

		return $after;
	}
}
