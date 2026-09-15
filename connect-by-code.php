<?php
/**
 * Plugin Name: Connect by CODE
 * Description: WooCommerce connector za dobavljače — sinkronizacija, mapiranja i upravljanje katalogom.
 * Version: 0.1.0
 * Author: CODE. d.o.o.
 * Text Domain: connect-by-code
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

define( 'CBC_VERSION', '1.0.0' );
define( 'CBC_FILE', __FILE__ );
define( 'CBC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CBC_URL', plugin_dir_url( __FILE__ ) );

/**
 * Registrira admin menu i podmenije.
 */
function cbc_register_menu(): void {
	add_menu_page(
		'Connect by CODE',
		'Connect by CODE',
		'manage_options',
		'connect-by-code',
		'cbc_page_overview',
		'dashicons-update',
		57
	);

	add_submenu_page( 'connect-by-code', 'Pregled',          'Pregled',          'manage_options', 'connect-by-code',              'cbc_page_overview' );
	add_submenu_page( 'connect-by-code', 'Novi dobavljač',   'Novi dobavljač',   'manage_options', 'connect-by-code-add-supplier', 'cbc_page_add_supplier' );
	add_submenu_page( 'connect-by-code', 'Dobavljači',       'Dobavljači',       'manage_options', 'connect-by-code-suppliers',    'cbc_page_suppliers' );
	add_submenu_page( 'connect-by-code', 'Mapiranja',        'Mapiranja',        'manage_options', 'connect-by-code-mappings',     'cbc_page_mappings' );
	add_submenu_page( 'connect-by-code', 'Cijene i pravila', 'Cijene i pravila', 'manage_options', 'connect-by-code-pricing',      'cbc_page_pricing' );
	add_submenu_page( 'connect-by-code', 'Sinkronizacija',   'Sinkronizacija',   'manage_options', 'connect-by-code-sync',         'cbc_page_sync' );
	add_submenu_page( 'connect-by-code', 'Logovi',           'Logovi',           'manage_options', 'connect-by-code-logs',         'cbc_page_logs' );
	add_submenu_page( 'connect-by-code', 'Licenca',          'Licenca',          'manage_options', 'connect-by-code-license',      'cbc_page_license' );
	add_submenu_page( 'connect-by-code', 'Postavke',         'Postavke',         'manage_options', 'connect-by-code-settings',     'cbc_page_settings' );
}
add_action( 'admin_menu', 'cbc_register_menu' );

/**
 * Ucitava admin CSS samo na CBC stranicama.
 */
function cbc_enqueue_assets( string $hook ): void {
	$cbc_pages = array(
		'toplevel_page_connect-by-code',
		'connect-by-code_page_connect-by-code-suppliers',
		'connect-by-code_page_connect-by-code-mappings',
		'connect-by-code_page_connect-by-code-pricing',
		'connect-by-code_page_connect-by-code-sync',
		'connect-by-code_page_connect-by-code-logs',
		'connect-by-code_page_connect-by-code-license',
		'connect-by-code_page_connect-by-code-settings',
		'connect-by-code_page_connect-by-code-add-supplier',
	);

	if ( ! in_array( $hook, $cbc_pages, true ) ) {
		return;
	}

	wp_enqueue_style(
		'cbc-admin',
		CBC_URL . 'assets/css/admin.css',
		array(),
		CBC_VERSION
	);

	// Wizard JS — samo na add-supplier stranici
	if ( 'connect-by-code_page_connect-by-code-add-supplier' === $hook ) {
		wp_enqueue_script(
			'cbc-wizard',
			CBC_URL . 'assets/js/wizard.js',
			array(),
			CBC_VERSION,
			true
		);
	}
}
add_action( 'admin_enqueue_scripts', 'cbc_enqueue_assets' );

// ---------------------------------------------------------------------------
// Page callbacks — svaka ucitava odgovarajuci template file
// ---------------------------------------------------------------------------

function cbc_page_overview(): void {
	include CBC_PATH . 'templates/page-overview.php';
}

function cbc_page_suppliers(): void {
	include CBC_PATH . 'templates/page-suppliers.php';
}

function cbc_page_mappings(): void {
	include CBC_PATH . 'templates/page-mappings.php';
}

function cbc_page_pricing(): void {
	include CBC_PATH . 'templates/page-pricing.php';
}

function cbc_page_sync(): void {
	include CBC_PATH . 'templates/page-sync.php';
}

function cbc_page_logs(): void {
	include CBC_PATH . 'templates/page-logs.php';
}

function cbc_page_license(): void {
	include CBC_PATH . 'templates/page-license.php';
}

function cbc_page_settings(): void {
	include CBC_PATH . 'templates/page-settings.php';
}

function cbc_page_add_supplier(): void {
	include CBC_PATH . 'templates/page-add-supplier.php';
}