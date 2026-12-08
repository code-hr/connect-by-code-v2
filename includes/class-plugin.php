<?php
/**
 * Wires the plugin on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		Updater::register();
		License::register();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
