<?php
/**
 * Wires the plugin on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Database\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		// Activation does not run when files are replaced by an update, so the version is checked on every load.
		Schema::maybe_upgrade();
		Updater::register();
		License::register();
		Scheduler::register();
		Withdrawal::register();
		Probe::register(); // Action Scheduler may run it from WP Cron, outside wp-admin.

		add_action( 'admin_notices', array( Alerts::class, 'notice' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli\Command::register();
		}

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
