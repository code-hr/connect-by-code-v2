<?php
/**
 * R11 the shop during an import: orders (cart total, order, payment, stock) and price display of the
 * supplier's products, in a process of their own while another process runs a large import through Action
 * Scheduler. Measured in PHP and the database, not as HTTP latency of a web server.
 * Steps: setup | import (the background runner) | measure LABEL | check
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Import\Import;

require __DIR__ . '/lib.php';

const R11_S = 'c00001121';
const R11_O = 30;

$step = (string) ( $args[0] ?? '' );

/** Product ids the orders buy: three of the supplier's products. */
function r11_basket(): array {
	return array_map( static fn ( string $sku ): int => (int) wc_get_product_id_by_sku( $sku ), array( 'O-00001', 'O-00002', 'O-00003' ) );
}

if ( 'setup' === $step ) {
	r10_csv( R11_S . '.csv', r11_rows( 'O', 20 ) );
	$answer = r10_connect( R11_S, 'R11 O', R11_S . '.csv' );
	r10_check( ! isset( $answer['error'] ) && 20 === r08_linked( R11_S ), 'povezan dobavljač za narudžbe' );

	// The catalog grows by 6000 products; the change run waits for the background runner.
	r11_clear( array( Import::HOOK ) );
	r10_csv( R11_S . '.csv', r11_rows( 'O', 6020 ) );
	Catalogs::queue( r10_id( R11_S ) );
	r10_jobs();
	r10_check( Import::busy( R11_S ), 'veliki uvoz u redu' );
	update_option( 'r11_stock', array_map( static fn ( int $id ): int => (int) wc_get_product( $id )->get_stock_quantity(), r11_basket() ), false );

	r10_summary();
	return;
}

if ( 'import' === $step ) {
	update_option( 'r11_import_started', time(), false );
	r11_runner( 400 );
	update_option( 'r11_import_ended', time(), false );
	echo 'INFO  pozadinski uvoz: ' . r08_linked( R11_S ) . " proizvoda\n";
	r10_summary();
	return;
}

if ( 'measure' === $step ) {
	$label = (string) ( $args[1] ?? '' );

	if ( 'uz-uvoz' === $label ) {
		// Wait until the other process writes products.
		for ( $i = 0; $i < 100 && r08_linked( R11_S ) < 400; $i++ ) {
			usleep( 200000 );
		}
	}

	$busy   = r08_linked( R11_S ) > 20 && r08_linked( R11_S ) < 6020;
	$orders = array();
	$prices = array();
	$failed = 0;

	for ( $i = 0; $i < R11_O; $i++ ) {
		$t = microtime( true );

		try {
			$order = wc_create_order();

			foreach ( r11_basket() as $id ) {
				$order->add_product( wc_get_product( $id ), 1 );
			}

			$order->calculate_totals();
			$order->payment_complete();
		} catch ( Throwable $error ) {
			++$failed;
		}

		$orders[] = microtime( true ) - $t;

		$t = microtime( true );
		wp_cache_flush_runtime();

		foreach ( r11_basket() as $id ) {
			wc_get_product( $id )->get_price_html();
		}

		$prices[] = microtime( true ) - $t;
	}

	sort( $orders );
	sort( $prices );
	$p = static fn ( array $l, float $q ): float => 1000 * $l[ (int) min( count( $l ) - 1, floor( $q * count( $l ) ) ) ];
	printf( "INFO  %-12s narudžba: medijan %.0f ms, p95 %.0f ms; prikaz 3 cijene: medijan %.1f ms, p95 %.1f ms%s\n", $label, $p( $orders, 0.5 ), $p( $orders, 0.95 ), $p( $prices, 0.5 ), $p( $prices, 0.95 ), $busy ? ' (uvoz je radio)' : '' );
	update_option( 'r11_measure_' . sanitize_key( $label ), array( 'order' => $p( $orders, 0.5 ), 'order95' => $p( $orders, 0.95 ), 'busy' => $busy ), false );

	r10_check( 0 === $failed, "{$label}: sve narudžbe uspjele", "{$failed} neuspjelih" );

	if ( 'uz-uvoz' === $label ) {
		r10_check( $busy, 'mjerenje je stvarno išlo za vrijeme uvoza' );
	}

	r10_summary();
	return;
}

if ( 'check' === $step ) {
	$before = (array) get_option( 'r11_stock' );
	$after  = array_map( static fn ( int $id ): int => (int) wc_get_product( $id )->get_stock_quantity(), r11_basket() );
	$want   = array_map( static fn ( int $q ): int => $q - 2 * R11_O, $before );

	r10_check( $want === $after, 'zaliha: svaka narudžba skinuta, uvoz je nije prepisao', wp_json_encode( $before ) . ' → ' . wp_json_encode( $after ) );
	r10_check( 6020 === r08_linked( R11_S ) && ! Import::busy( R11_S ), 'uvoz dovršen', (string) r08_linked( R11_S ) );

	$base = (array) get_option( 'r11_measure_bez-uvoza' );
	$load = (array) get_option( 'r11_measure_uz-uvoz' );
	echo 'INFO  narudžba uz uvoz / bez uvoza (medijan): ' . round( (float) ( $load['order'] ?? 0 ) ) . ' / ' . round( (float) ( $base['order'] ?? 0 ) ) . " ms\n";

	r10_summary();
	return;
}
