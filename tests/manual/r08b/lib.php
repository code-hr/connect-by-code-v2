<?php
/**
 * R08b helpers: the R08 and R10 helpers in the isolated WordPress of korak-r08b.sh.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Config;

define( 'CBC_SANDBOX_STEP', 'korak-r08b' );

require __DIR__ . '/../r08/lib.php';

/**
 * Saves an option as another request would: straight in the table (this process keeps its cached copy, as
 * a queue runner does), then the configuration revision moves as Config::bump() moves it.
 *
 * @param callable(mixed): mixed $change The option's new value from its stored one.
 */
function r08b_save( string $option, callable $change ): void {
	global $wpdb;

	$value = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", maybe_serialize( $change( $value ) ), $option ) );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", Config::OPTION ) );
}

/** Runs the queued actions of a hook. */
function r08b_hook( string $hook, int $guard = 400 ): int {
	$ran = 0;

	while ( $ran < $guard ) {
		$ids = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r08b' );
		++$ran;
	}

	return $ran;
}

/** Price ÷ cost of each linked product of the supplier, by SKU, in SKU order. */
function r08b_ratios( string $supplier ): array {
	global $wpdb;

	$out = array();

	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND product_id > 0 ORDER BY sku", $supplier ) ) as $row ) {
		clean_post_cache( (int) $row->product_id );
		$price            = (float) get_post_meta( (int) $row->product_id, '_regular_price', true );
		$out[ $row->sku ] = (float) $row->cost > 0 ? round( $price / (float) $row->cost, 2 ) : 0.0;
	}

	return $out;
}

/** The hub's whole item of a SKU, as the shop gets it. */
function r08b_item( string $supplier, string $sku ): array {
	$answer = r10_call( 'POST', "/v1/connections/{$supplier}/items", array( 'skus' => array( $sku ) ) );

	return (array) ( $answer['items'][0] ?? array() );
}
