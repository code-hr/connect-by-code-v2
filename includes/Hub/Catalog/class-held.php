<?php
/**
 * SKUs a shop keeps for one connection. The narrow feed updates these and adds
 * only new products that pass the shop's intake rules.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

class Held {

	public static function count( int $connection ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM {connection_held} WHERE connection_id = ?', array( $connection ) );
	}

	/**
	 * @param list<string> $skus
	 */
	public static function add( int $connection, array $skus ): void {
		foreach ( array_chunk( $skus, 200 ) as $chunk ) {
			if ( array() === $chunk ) {
				continue;
			}

			$params = array();

			foreach ( $chunk as $sku ) {
				$params[] = $connection;
				$params[] = $sku;
			}

			Db::run(
				'INSERT IGNORE INTO {connection_held} (connection_id, sku) VALUES ' . implode( ', ', array_fill( 0, count( $chunk ), '(?, ?)' ) ),
				$params
			);
		}
	}

	/**
	 * @param list<string> $skus
	 */
	public static function remove( int $connection, array $skus ): void {
		foreach ( array_chunk( $skus, 200 ) as $chunk ) {
			if ( array() === $chunk ) {
				continue;
			}

			Db::run(
				'DELETE FROM {connection_held} WHERE connection_id = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $chunk ), '?' ) ) . ')',
				array_merge( array( $connection ), $chunk )
			);
		}
	}
}
