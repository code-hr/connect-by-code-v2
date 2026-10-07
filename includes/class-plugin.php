<?php
/**
 * Wires the plugin on boot. The frontend gets only the image filters for supplier images.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Images\Image_Copies;
use ConnectByCode\Images\Product_Images;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Prior;
use ConnectByCode\Import\Restock;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Sync;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\License\License;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Update\Updater;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot(): void {
		Schema::install();
		Settings::register();
		Updater::register();
		Import::boot();
		Sync::boot();
		Offers::boot();
		Repricer::boot();
		Restock::boot();
		Image_Copies::boot();
		Withdrawal::boot();
		Prior::boot();
		Product_Images::register();
		License::register();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}
}
