<?php
/**
 * 2.1.7 tests: the MICROLINE copies' stock as the price list states it. Rules read the source field first
 * (cjenik @quantityAvailable, raw, so -1 stays -1), then the prepared column, so a test that changes a
 * row's stock changes both, as a real price list pass does.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Db;

/** The price list's own stock field. */
function r217_raw_key(): string {
	return Source_Fields::id( 'cjenik', '@quantityAvailable' );
}

/** The raw price list values for Offer_Writer::set(): null is a stock the supplier does not state. */
function r217_raw( ?int $stock ): array {
	return array( r217_raw_key() => null === $stock ? '' : (string) $stock );
}

/** One catalog row's stock, in the column and in the stored source values. */
function r217_put_stock( int $id, string $sku, ?int $stock, array $columns = array() ): void {
	$row  = Db::row( 'SELECT offer_fields, content FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $sku ) );
	$key  = r217_raw_key();
	$set  = array( 'stock = ?' );
	$args = array( $stock );

	foreach ( array( 'offer_fields', 'content' ) as $column ) {
		$data = json_decode( (string) ( $row[ $column ] ?? '' ), true );

		if ( is_array( $data ) && array_key_exists( $key, $data ) ) {
			$data[ $key ] = null === $stock ? '' : (string) $stock;
			$set[]        = $column . ' = ?';
			$args[]       = wp_json_encode( $data );
		}
	}

	foreach ( $columns as $column => $value ) {
		$set[]  = $column . ' = ?';
		$args[] = $value;
	}

	$args[] = $id;
	$args[] = $sku;
	Db::run( 'UPDATE {catalog_products} SET ' . implode( ', ', $set ) . ' WHERE connection_id = ? AND sku = ?', $args );
}
