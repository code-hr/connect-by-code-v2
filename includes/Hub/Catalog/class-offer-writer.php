<?php
/**
 * Price and stock of known products from a price list alone, between full refreshes.
 * Only rows whose offer hash changed are written, and their offer change time is the time of the write.
 *
 * The hub read every active hash into memory first; here each batch reads only its own SKUs, so a
 * price list of any size stays within the batch's memory.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Offer_Writer {

	private const BATCH = 500;

	/** @var array<string, array<string, mixed>> sku => offer waiting for the batch. */
	private array $offers = array();

	/** @var array<string, mixed>|null The connection's stock rules (Stock_Rules). */
	private ?array $rules;

	/** @var list<string> Source keys the rules read, kept from each price list row (offer_fields). */
	private array $keys = array();

	private int $changed = 0;

	private int $connection;

	public function __construct( int $connection ) {
		$this->connection = $connection;
		$this->offer_at   = (int) round( microtime( true ) * 1000000 );
		$this->rules      = Stock_Rules::of( $connection, true );
		$this->keys       = null === $this->rules ? array() : Stock_Rules::keys( $this->rules );
	}

	/**
	 * @param array{price: float|null, retail_price: float|null, stock: int|null, availability: int|null, on_sale: bool, on_request?: bool} $offer
	 * @param array<string, mixed> $raw The row's source fields (Source_Fields ids, an own file's columns), for the stock rules.
	 */
	public function set( string $sku, array $offer, array $raw = array() ): void {
		if ( null !== $this->rules ) {
			$offer['offer_fields'] = Stock_Rules::raw( $raw + array_intersect_key( $offer, array( 'stock' => 1, 'availability' => 1 ) ) );
			$offer['offer_used']   = Stock_Rules::keep( $this->keys, $offer['offer_fields'] ?? array() );
		}

		$this->offers[ $sku ] = $offer;

		if ( count( $this->offers ) >= self::BATCH ) {
			$this->flush();
		}
	}

	/**
	 * @return int Rows whose price or stock changed.
	 */
	public function finish(): int {
		$this->flush();

		// With a stock configuration the price list decides availability, so the counts follow it
		// (2.1.7; without one they stay as in 2.1.6, from the catalog).
		if ( null !== $this->rules && $this->changed > 0 ) {
			Store::recount( $this->connection );
		}

		return $this->changed;
	}

	/** When this price list was read, microseconds (Product_Writer::OLDER). */
	private int $offer_at;

	private function flush(): void {
		Worker::alive();

		if ( array() === $this->offers ) {
			return;
		}

		$skus   = array_map( 'strval', array_keys( $this->offers ) );
		$hashes  = array();
		$content = array();

		foreach ( Db::lists(
			'SELECT sku, offer_hash' . ( null === $this->rules ? '' : ', content' ) . ' FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku IN (' . implode( ', ', array_fill( 0, count( $skus ), '?' ) ) . ')',
			array_merge( array( $this->connection ), $skus )
		) as $row ) {
			$hashes[ (string) $row[0] ] = (string) $row[1];

			if ( null !== $this->rules ) {
				$decoded                    = json_decode( (string) $row[2], true );
				$content[ (string) $row[0] ] = is_array( $decoded ) ? $decoded : array();
			}
		}

		$rows = array();
		$same = array();

		foreach ( $this->offers as $sku => $offer ) {
			$sku = (string) $sku;

			if ( ! isset( $hashes[ $sku ] ) ) {
				continue;
			}

			// The rules read this list's values first, the catalog's own fields for the rest.
			if ( null !== $this->rules ) {
				$offer['stock_state'] = Stock_Rules::state( $this->rules, $offer, $offer['offer_fields'], $content[ $sku ] ?? array() );
			}

			$hash = Product_Writer::offer_hash( $offer );

			if ( $hashes[ $sku ] === $hash ) {
				$same[] = $sku;
				continue;
			}

			$rows[] = array(
				$offer['price'],
				$offer['retail_price'],
				$offer['stock'],
				$offer['availability'],
				$offer['on_sale'] ? 1 : 0,
				Product_Writer::available( $offer ) ? 1 : 0,
				Product_Writer::on_request( $offer ) ? 1 : 0,
				$offer['stock_state'] ?? null,
				null === ( $offer['offer_fields'] ?? null ) ? null : (string) json_encode( $offer['offer_fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ),
				$hash,
				$this->offer_at,
				$this->connection,
				$sku,
				$this->offer_at,
			);
		}

		$this->offers = array();

		// Unchanged prices are as new as this list: an older catalog row must not replace them either.
		if ( array() !== $same ) {
			Db::run(
				'UPDATE {catalog_products} SET offer_at = ? WHERE connection_id = ? AND active = 1 AND (offer_at IS NULL OR offer_at < ?) AND sku IN (' . implode( ', ', array_fill( 0, count( $same ), '?' ) ) . ')',
				array_merge( array( $this->offer_at, $this->connection, $this->offer_at ), $same )
			);
		}

		if ( array() === $rows ) {
			return;
		}

		// Only rows this list really changed count: a row holding a newer price is no change for the shop.
		$this->changed += Db::transaction(
			static function () use ( $rows ): int {
				$changed = 0;

				foreach ( $rows as $row ) {
					$changed += Db::run(
						'UPDATE {catalog_products}
						SET price = ?, retail_price = ?, stock = ?, availability = ?, on_sale = ?, available = ?, on_request = ?, stock_state = ?, offer_fields = ?, offer_hash = ?, offer_at = ?, offer_changed_at = UTC_TIMESTAMP()
						WHERE connection_id = ? AND sku = ? AND active = 1 AND (offer_at IS NULL OR offer_at <= ?)',
						$row
					) > 0 ? 1 : 0;
				}

				return $changed;
			}
		);
	}
}
