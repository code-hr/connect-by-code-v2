<?php
/**
 * Plugin Name: Connect by CODE.
 * Description: WooCommerce connector za dobavljače — sinkronizacija, mapiranja i upravljanje katalogom.
 * Version:           0.5.23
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

define( 'CBC_VERSION', '0.5.23' );
define( 'CBC_FILE', __FILE__ );
define( 'CBC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CBC_URL', plugin_dir_url( __FILE__ ) );

require_once CBC_PATH . 'includes/class-autoloader.php';

ConnectByCode\Autoloader::register();

register_activation_hook( __FILE__, array( ConnectByCode\Database\Schema::class, 'install' ) );
register_activation_hook( __FILE__, array( ConnectByCode\Schedule\Scheduler::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( ConnectByCode\Schedule\Scheduler::class, 'stop' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		load_plugin_textdomain( 'connect-by-code', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

		ConnectByCode\Plugin::boot();
	}
);