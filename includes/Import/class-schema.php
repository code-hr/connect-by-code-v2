<?php
/**
 * The plugin's own tables: which product belongs to which supplier SKU, with the purchase price, stock,
 * EAN and the category path and brand its margin follows, why the plugin hid it, the last import that saw
 * it and the images it still waits for (images_at: when the photo queue may next work on them); the categories the plugin created; and the log.
 *
 * retail is the supplier's own selling price and sale its sale price (2.1.8, only when mapped): NULL unknown,
 * sale 0 a confirmed end of the sale.
 *
 * offer_at is the time of the supplier's data behind cost and stock (µs, as the local hub versions its
 * offers); synced_at is when the shop applied them. A write never replaces a newer offer with an older one.
 *
 * Several SKUs with the same EAN share one product. Each row is then one offer: the owner wrote the
 * product's content, the winner gives its purchase price and stock.
 *
 * Log rows from the server keep its event id in hub_id, so a second read adds nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Tables;

defined( 'ABSPATH' ) || exit;

class Schema {

	private const VERSION = 29;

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

	/** Photo lookup index (23): md5 of each source URL and SHA-256 of this plugin's attachments. */
	public static function media(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_media_keys';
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
  retail decimal(14,4) NULL,
  sale decimal(14,4) NULL,
  stock int(11) NULL,
  in_stock tinyint(1) NULL,
  on_request tinyint(1) NULL,
  offer_at bigint(20) unsigned NOT NULL DEFAULT 0,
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
  images_at int(10) unsigned NULL,
  images_rank tinyint(1) unsigned NOT NULL DEFAULT 2,
  PRIMARY KEY  (supplier,sku),
  KEY product_id (product_id),
  KEY supplier_run (supplier,run),
  KEY ean (ean),
  KEY images_at (images_at),
  KEY images_due (images_rank,images_at)
) {$charset};"
		);

		// Rows from before version 5 learn their EAN and stock from the next full import.
		if ( $installed > 0 && $installed < 5 ) {
			update_option( Import::RESCAN, 1, false );
		}

		// Photos move onto real attachments on the next content sync.
		if ( $installed > 0 && $installed < 10 ) {
			update_option( 'cbc_drop_image_queue', 1, false );
			self::queue_image_rewrite();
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

		dbDelta(
			'CREATE TABLE ' . self::media() . " (
  kind tinyint(1) unsigned NOT NULL,
  hash char(32) NOT NULL,
  attachment_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (kind,hash,attachment_id),
  KEY attachment_id (attachment_id)
) {$charset};"
		);

		// Photos stored before the index (23): built in the background (Product_Media::reindex()).
		if ( $installed > 0 && $installed < 23 ) {
			\ConnectByCode\Images\Product_Media::rebuild();
		}

		Tables::install();

		// Photos still waiting from before images_at (17): due now.
		if ( $installed > 0 && $installed < 17 ) {
			$wpdb->query( 'UPDATE ' . self::products() . ' SET images_at = UNIX_TIMESTAMP() WHERE images IS NOT NULL AND images_at IS NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
		}

		// Source fields of the files already downloaded, learned locally once Action Scheduler runs (Worker::scan_fields()).
		if ( $installed > 0 && $installed < 19 ) {
			update_option( \ConnectByCode\Hub\Worker::FIELDS_SCAN, 1, false );
		}

		// Fields of per item sources (22): the same local read once more, then one representative item of a
		// per item source that has no stored answer (Jobs\Catalog_Fields::items()).
		if ( $installed > 0 && $installed < 22 ) {
			update_option( \ConnectByCode\Hub\Worker::FIELDS_SCAN, 1, false );
		}

		// Registered fields from before seen_at (20, 21) start their month now; none goes on the upgrade.
		if ( $installed > 0 && $installed < 21 ) {
			\ConnectByCode\Hub\Db::run( 'UPDATE {catalog_fields} SET seen_at = UTC_TIMESTAMP() WHERE seen_at IS NULL' );
		}

		// Photos 2.1.0 gave up on (25): written again once, so they return to the queue and its recovery.
		if ( $installed > 0 && $installed < 25 ) {
			\ConnectByCode\Images\Media_Queue::revive();
		}

		// CNET fields 2.1.3 stored empty while their file did not come (26): unknown again, never "no photos".
		if ( $installed > 0 && $installed < 26 ) {
			\ConnectByCode\Hub\Suppliers\Also_Catalog::forget_unknown();
		}

		// Stock rules (27): catalog_products.stock_state and offer_fields, connections.stock_at, all empty. Nothing
		// is computed on the upgrade: products, mappings and hashes stay until the shop saves rules.

		// Selling and sale price columns (29): empty until a supplier maps them; nothing is written on the upgrade.

		// Photo queue order (28): only rows that still wait get their rank; nothing is queued or fetched.
		if ( $installed > 0 && $installed < 28 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::products() . ' SET ' . \ConnectByCode\Images\Media_Queue::rank_sql() . ' WHERE images IS NOT NULL AND %d = %d', 1, 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema, rank SQL constant.
		}

		update_option( self::OPTION, self::VERSION );
	}

	/**
	 * Stops the old background copy queue once Action Scheduler is up.
	 */
	public static function forget_image_copies(): void {
		if ( ! get_option( 'cbc_drop_image_queue' ) ) {
			return;
		}

		add_action( 'action_scheduler_init', array( self::class, 'drop_image_queue' ) );

		if ( did_action( 'action_scheduler_init' ) ) {
			self::drop_image_queue();
		}
	}

	public static function drop_image_queue(): void {
		if ( ! get_option( 'cbc_drop_image_queue' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( 'cbc_images' );
		delete_option( 'cbc_drop_image_queue' );
	}

	/**
	 * Existing shops attach photos the next time a content sync runs.
	 */
	private static function queue_image_rewrite(): void {
		foreach ( array_keys( \ConnectByCode\Suppliers\Sources::all() ) as $supplier ) {
			$supplier = (string) $supplier;

			if ( Import::since( $supplier ) > 0 ) {
				Import::request_rewrite( $supplier );
			}
		}
	}
}
