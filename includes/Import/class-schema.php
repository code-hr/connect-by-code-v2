<?php
/**
 * The plugin's own tables: which product belongs to which supplier SKU, with the purchase price, stock,
 * EAN and the category path and brand its margin follows, why the plugin hid it, the last import that saw
 * it and the images it still waits for; the categories the plugin created; and the log.
 *
 * Several SKUs with the same EAN share one product. Each row is then one offer: the owner wrote the
 * product's content, the winner gives its purchase price and stock.
 *
 * Log rows from the server keep its event id in hub_id, so a second read adds nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Schema {

	private const VERSION = 9;

	private const OPTION = 'cbc_db_version';

	public static function products(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_products';
	}

	public static function terms(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_terms';
	}

	public static function logs(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_logs';
	}

	public static function install(): void {
		$installed = (int) get_option( self::OPTION );

		if ( self::VERSION === $installed ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		// dbDelta needs two spaces after PRIMARY KEY and one column definition per line.
		dbDelta(
			'CREATE TABLE ' . self::products() . " (
  supplier varchar(32) NOT NULL,
  sku varchar(64) NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  hash char(32) NOT NULL DEFAULT '',
  offer_hash char(32) NOT NULL DEFAULT '',
  cost decimal(14,4) NULL,
  stock int(11) NULL,
  in_stock tinyint(1) NULL,
  on_request tinyint(1) NULL,
  ean varchar(14) NOT NULL DEFAULT '',
  owner tinyint(1) NOT NULL DEFAULT 1,
  winner tinyint(1) NOT NULL DEFAULT 1,
  category_path varchar(400) NOT NULL DEFAULT '',
  brand varchar(191) NOT NULL DEFAULT '',
  hidden varchar(16) NOT NULL DEFAULT '',
  hidden_status varchar(20) NOT NULL DEFAULT '',
  last varchar(16) NOT NULL DEFAULT '',
  run char(36) NOT NULL DEFAULT '',
  synced_at datetime NOT NULL,
  images text NULL,
  PRIMARY KEY  (supplier,sku),
  KEY product_id (product_id),
  KEY supplier_run (supplier,run),
  KEY ean (ean)
) {$charset};"
		);

		// Rows from before version 5 learn their EAN and stock from the next full import.
		if ( $installed > 0 && $installed < 5 ) {
			update_option( Import::RESCAN, 1, false );
		}

		dbDelta(
			'CREATE TABLE ' . self::terms() . " (
  supplier varchar(32) NOT NULL,
  category_id varchar(64) NOT NULL,
  term_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (supplier,category_id)
) {$charset};"
		);

		dbDelta(
			'CREATE TABLE ' . self::logs() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  supplier varchar(32) NOT NULL DEFAULT '',
  event varchar(32) NOT NULL,
  message varchar(500) NOT NULL DEFAULT '',
  hub_id bigint(20) unsigned NULL,
  seconds int(10) unsigned NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hub_id (hub_id),
  KEY created_at (created_at),
  KEY supplier (supplier,created_at)
) {$charset};"
		);

		update_option( self::OPTION, self::VERSION );
	}
}
