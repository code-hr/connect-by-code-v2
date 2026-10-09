<?php
/**
 * Plugin Name: Connect by CODE.
 * Description: WooCommerce connector za dobavljače — sinkronizacija, mapiranja i upravljanje katalogom.
 * Version:           0.2.100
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

define( 'CBC_VERSION', '0.2.100' );
define( 'CBC_FILE', __FILE__ );
define( 'CBC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CBC_URL', plugin_dir_url( __FILE__ ) );

require_once CBC_PATH . 'includes/class-autoloader.php';

ConnectByCode\Autoloader::register();

add_action(
	'plugins_loaded',
	static function (): void {
		load_plugin_textdomain( 'connect-by-code', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

		ConnectByCode\Plugin::boot();
	}
);