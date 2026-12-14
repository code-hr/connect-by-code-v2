<?php
/**
 * Deleting the plugin in Dodaci. When the shop asked for it in Postavke, the plugin's options,
 * transients, background jobs, tables (new and legacy) and its capability on the roles go along.
 * Products stay.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Database\Schema;

defined( 'ABSPATH' ) || exit;

class Uninstall {

	public const GROUP = 'connect-by-code';

	public static function run(): void {
		$settings = get_option( 'cbc_settings' );

		if ( ! is_array( $settings ) || empty( $settings['erase'] ) ) {
			return;
		}

		global $wpdb;

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}

		wp_clear_scheduled_hook( License\License::HOOK );
		Schema::drop();
		Admin\Access::forget();

		// Client certificates and kept downloads: encrypted files outside the options table.
		array_map( 'wp_delete_file', (array) glob( Source\Certs::dir() . '/*.bin' ) );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'cbc_' ) . '%',
				$wpdb->esc_like( '_transient_cbc_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_cbc_' ) . '%'
			)
		);

		wp_cache_flush();
	}
}
