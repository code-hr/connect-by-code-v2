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

	private int $changed = 0;

	private int $connection;

	public function __construct( int $connection ) {
		$this->connection = $connection;
		$this->offer_at   = (int) round( microtime( true ) * 1000000 );
	}

	/**
	 * @param array{price: float|null, retail_price: float|null, stock: int|null, availability: int|null, on_sale: bool, on_request?: bool} $offer
	 */
	public function set( string $sku, array $offer ): void {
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
		$hashes = array();

		foreach ( Db::lists(
			'SELECT sku, offer_hash FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku IN (' . implode( ', ', array_fill( 0, count( $skus ), '?' ) ) . ')',
			array_merge( array( $this->connection ), $skus )
		) as $row ) {
			$hashes[ (string) $row[0] ] = (string) $row[1];
		}

		$rows = array();
		$same = array();

		foreach ( $this->offers as $sku => $offer ) {
			$sku  = (string) $sku;
			$hash = Product_Writer::offer_hash( $offer );

			if ( ! isset( $hashes[ $sku ] ) ) {
				continue;
			}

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
						SET price = ?, retail_price = ?, stock = ?, availability = ?, on_sale = ?, available = ?, on_request = ?, offer_hash = ?, offer_at = ?, offer_changed_at = UTC_TIMESTAMP()
						WHERE connection_id = ? AND sku = ? AND active = 1 AND (offer_at IS NULL OR offer_at <= ?)',
						$row
					) > 0 ? 1 : 0;
				}

				return $changed;
			}
		);
	}
}
