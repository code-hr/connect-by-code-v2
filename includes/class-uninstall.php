<?php
/**
 * Deleting the plugin in Dodaci. When the shop asked for it in Postavke, everything the plugin kept goes
 * along: the shop on the server with its connections and catalogs, the plugin's tables, options and
 * background jobs, the image copies, and the image and specification marks on products. Products stay.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Images\Image_Copies;
use ConnectByCode\Images\Product_Images;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Uninstall {

	public static function run(): void {
		if ( ! Settings::get()['erase'] ) {
			return;
		}

		global $wpdb;

		// The shop's own data goes even when the server does not answer.
		if ( License::has_license() ) {
			Hub_Client::request( 'POST', '/v1/site/disconnect', array(), 10 );
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Import::GROUP );
		}

		foreach ( array( Schema::products(), Schema::terms(), Schema::logs() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table names from Schema.
		}

		foreach ( array( Product_Images::META_IMAGE, Product_Images::META_GALLERY, Product_Writer::SPEC_KEYS ) as $key ) {
			delete_post_meta_by_key( $key );
		}

		Image_Copies::erase();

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
