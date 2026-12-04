<?php
/**
 * Wires the plugin on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Fetch\Agent;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Refresh;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Prior;
use ConnectByCode\Import\Restock;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Sync;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\License\License;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Run\Pump;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		Schema::install();
		Schema::forget_image_copies();
		Media_Queue::boot();
		Pump::boot();
		Settings::register();
		Updater::register();
		Import::boot();
		Refresh::boot();
		Sync::boot();
		Agent::boot();
		Offers::boot();
		Repricer::boot();
		Restock::boot();
		Withdrawal::boot();
		Prior::boot();
		License::register();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
