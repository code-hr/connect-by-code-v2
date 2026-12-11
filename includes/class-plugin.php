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
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Restock;
use ConnectByCode\Schedule\Sweep;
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
		Restock::register();
		Sweep::register();
		Probe::register(); // Action Scheduler may run it from WP Cron, outside wp-admin.

		// Which plugin registers a product taxonomy, for the mapping's groups (admin and WP-CLI only).
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'registered_taxonomy', array( Targets::class, 'registered' ), 10, 2 );
		}

		add_action( 'admin_notices', array( Alerts::class, 'notice' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli\Command::register();
		}

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
