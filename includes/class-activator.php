<?php
/**
 * Database schema creation and upgrades.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

defined( 'ABSPATH' ) || exit;

class Activator {

	/**
	 * Bumped whenever the schema changes so upgrades run on plugin update,
	 * not just on activation.
	 */
	public const DB_VERSION = '1.3.0';

	private const OPTION = 'cbc_db_version';

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		self::install();
	}

	/**
	 * Runs on every load; installs only when the stored version is behind.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) === self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * Create or update tables.
	 */
	private static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = $wpdb->prefix . 'cbc_suppliers';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(64) NOT NULL,
			name varchar(191) NOT NULL,
			credentials longtext NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'inactive',
			last_error text NULL,
			last_tested_at datetime DEFAULT NULL,
			catalog_meta longtext NULL,
			settings longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY slug (slug)
		) {$charset_collate};";

		dbDelta( $sql );

		$logs = $wpdb->prefix . 'cbc_logs';

		$logs_sql = "CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			supplier_id bigint(20) unsigned NOT NULL DEFAULT 0,
			supplier_slug varchar(64) NOT NULL DEFAULT '',
			supplier_name varchar(191) NOT NULL DEFAULT '',
			level varchar(20) NOT NULL DEFAULT 'info',
			event varchar(64) NOT NULL,
			message text NOT NULL,
			context longtext NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY supplier_id (supplier_id),
			KEY level (level),
			KEY event (event)
		) {$charset_collate};";

		dbDelta( $logs_sql );

		update_option( self::OPTION, self::DB_VERSION );
	}
}
