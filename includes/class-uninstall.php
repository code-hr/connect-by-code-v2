<?php
/**
 * Deleting the plugin in Dodaci. When the shop asked for it in Postavke, everything the plugin kept goes
 * along: the shop on the server with its connections and catalogs, the plugin's tables, options and
 * background jobs, the image copies, and the image and specification marks on products. Products stay.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Tables;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Uninstall {

	public static function run(): void {
		if ( ! Settings::get()['erase'] ) {
			return;
		}

		global $wpdb;

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Import::GROUP );
		}

		foreach ( array_merge( array( Schema::products(), Schema::terms(), Schema::logs(), Schema::media() ), Tables::all() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table names from Schema.
		}

		Files::remove_all();
		Product_Media::erase();
		delete_post_meta_by_key( Product_Writer::SPEC_KEYS );
		delete_post_meta_by_key( Product_Writer::ORIGIN );
		delete_post_meta_by_key( Media_Queue::LOST );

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
