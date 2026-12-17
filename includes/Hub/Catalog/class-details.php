<?php
/**
 * When item details (one call per item: MICROLINE ItemData, ALSO datasheet) are asked again. Suppliers
 * give no reliable change marker for them, so a stored answer is refreshed after FRESH, each item on its
 * own day within the next SPREAD (stable per item), so details fetched together do not all come due on the
 * same day. New items go first, but every fourth place belongs to the oldest stale item, so a steady stream
 * of new products never starves the refresh.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

defined( 'ABSPATH' ) || exit;

class Details {

	/** Stored details are asked again after this many seconds… */
	public const FRESH = 30 * DAY_IN_SECONDS;

	/** …plus a stable share of this many, per item. */
	public const SPREAD = 7 * DAY_IN_SECONDS;

	/** An item that did not answer is tried again after this many seconds. */
	public const RETRY = DAY_IN_SECONDS;

	/** Every STALE-th place of the order is a stale item while there are any. */
	private const STALE = 4;

	/**
	 * Seconds after which the stored details of the item are due.
	 */
	public static function age( string $supplier, string $sku ): int {
		return self::FRESH + (int) ( crc32( $supplier . "\n" . $sku ) % self::SPREAD );
	}

	/**
	 * The wanted items that are due, in the order to ask them.
	 *
	 * @param list<string>       $wanted
	 * @param array<string, int> $fetched SKU => last fetch (Unix); missing or 0 = never.
	 * @return list<string>
	 */
	public static function due( string $supplier, array $wanted, array $fetched ): array {
		$now   = time();
		$new   = array();
		$stale = array();

		foreach ( $wanted as $sku ) {
			$at = (int) ( $fetched[ $sku ] ?? 0 );

			if ( $at < 1 ) {
				$new[] = $sku;
			} elseif ( $at < $now - self::age( $supplier, $sku ) ) {
				$stale[] = $sku;
			}
		}

		usort( $stale, static fn ( string $a, string $b ): int => $fetched[ $a ] <=> $fetched[ $b ] );

		$order = array();

		while ( array() !== $new || array() !== $stale ) {
			$order[] = array() !== $stale && ( array() === $new || 0 === ( count( $order ) + 1 ) % self::STALE ) ? array_shift( $stale ) : array_shift( $new );
		}

		return $order;
	}

	/**
	 * Seconds to put the fetch time of an item that did not answer back by, so it is due after RETRY.
	 */
	public static function postpone( string $supplier, string $sku ): int {
		return self::age( $supplier, $sku ) - self::RETRY;
	}
}
