<?php
/**
 * Wires the plugin on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Database\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		// Activation does not run when files are replaced by an update, so the version is checked on every load.
		Schema::maybe_upgrade();
		Updater::register();
		License::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli\Command::register();
		}

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
