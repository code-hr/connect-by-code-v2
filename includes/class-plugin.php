<?php
/**
 * Wires the plugin on boot.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Wake\Beat;
use ConnectByCode\Wake\Wake;
use ConnectByCode\Admin\Admin;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Images\Legacy_Photos;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Config;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Prior;
use ConnectByCode\Import\Restock;
use ConnectByCode\Import\Sku_Apply;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Sync;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\License\License;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Migration\V1_Hub;
use ConnectByCode\Migration\V2_State;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		V2_State::keep();
		V2_State::boot();
		Schema::install();
		Schema::forget_image_copies();
		Media_Queue::boot();
		Legacy_Photos::boot();
		V1_Hub::boot();
		First_Sync::boot();
		Settings::register();
		Updater::register();
		Import::boot();
		Config::boot();
		Worker::boot();
		Schedule::boot();
		Sync::boot();
		Offers::boot();
		Repricer::boot();
		Restock::boot();
		Sku_Apply::boot();
		Withdrawal::boot();
		Prior::boot();
		License::register();
		Wake::boot();
		Beat::boot();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
