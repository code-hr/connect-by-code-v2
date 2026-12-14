<?php
/**
 * The shop's own tax entry never counts in the checks (wp --require=…/tests/shop-neutral.php): for
 * this process only, WooCommerce calculates taxes with a base rate of 25 % for the standard class
 * (prices entered without tax, so a selling price is net) and the plugin's markup (Postavke →
 * Cijene) is off. Filters only: no option, rate or setting is written. A check that wants another
 * entry adds its own filters after these. A due action runs in this process, never in a web request
 * that Action Scheduler would start (that one would not have these filters).
 *
 * @package ConnectByCode
 */

$cbc_neutral_hook = static function ( string $hook, callable $callback, int $args = 1 ): void {
	if ( function_exists( 'add_filter' ) ) {
		add_filter( $hook, $callback, 10, $args );
	} else {
		WP_CLI::add_wp_hook( $hook, $callback, 10, $args ); // Before WordPress loads (wp --require).
	}
};

$cbc_neutral_hook( 'pre_option_woocommerce_calc_taxes', static fn() => 'yes' );
$cbc_neutral_hook( 'pre_option_woocommerce_prices_include_tax', static fn() => 'no' );
$cbc_neutral_hook( 'option_cbc_settings', static fn( $value ) => array_merge( is_array( $value ) ? $value : array(), array( 'tax_markup' => false ) ) );
$cbc_neutral_hook(
	'woocommerce_find_rates',
	static fn( $rates, $args ) => in_array( (string) ( $args['tax_class'] ?? '' ), array( '', 'standard' ), true ) ? array( 990001 => array( 'rate' => 25, 'label' => 'CBC test', 'shipping' => 'yes', 'compound' => 'no' ) ) : $rates,
	2
);
$cbc_neutral_hook( 'action_scheduler_allow_async_request_runner', static fn() => false );
