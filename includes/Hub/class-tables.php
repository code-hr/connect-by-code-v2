<?php
/**
 * The local hub's tables: the same columns as on hub.code.hr, for this one site.
 *
 * The collation is fixed to utf8mb4_unicode_ci as on the hub, because the change feed pages by SKU
 * (ORDER BY sku, sku > ?) and the shop's position must mean the same in every read. Rows of a removed
 * connection are deleted by Connections::remove(); dbDelta keeps no foreign keys.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Tables {

	private const NAMES = array( 'connections', 'catalogs', 'catalog_categories', 'catalog_products', 'connection_held', 'calls', 'supplier_items', 'events', 'catalog_lookup', 'catalog_codes', 'catalog_fields' );

	/**
	 * @return list<string> Full table names.
	 */
	public static function all(): array {
		return array_map( array( Db::class, 'table' ), self::NAMES );
	}

	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

		// dbDelta needs two spaces after PRIMARY KEY and one column definition per line.
		dbDelta(
			'CREATE TABLE ' . Db::table( 'connections' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier varchar(32) NOT NULL,
  credentials mediumtext NOT NULL,
  cert_expires_at int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT 'checking',
  paused tinyint(1) NOT NULL DEFAULT 0,
  error varchar(32) NULL,
  message varchar(500) NULL,
  progress tinyint(3) unsigned NOT NULL DEFAULT 0,
  check_token char(16) NOT NULL,
  settings mediumtext NULL,
  configured_at datetime NULL,
  identity_at datetime NULL,
  stock_at datetime NULL,
  catalog_every int(10) unsigned NOT NULL DEFAULT 86400,
  offers_every int(10) unsigned NOT NULL DEFAULT 7200,
  checked_at datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY supplier (supplier)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalogs' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'queued',
  stage varchar(32) NULL,
  progress tinyint(3) unsigned NOT NULL DEFAULT 0,
  error varchar(32) NULL,
  message varchar(500) NULL,
  products int(10) unsigned NOT NULL DEFAULT 0,
  available int(10) unsigned NOT NULL DEFAULT 0,
  requested int(10) unsigned NOT NULL DEFAULT 0,
  categories int(10) unsigned NOT NULL DEFAULT 0,
  brands int(10) unsigned NOT NULL DEFAULT 0,
  sample mediumtext NULL,
  refreshed_at datetime NULL,
  specs_at datetime NULL,
  offers_at datetime NULL,
  offers_error varchar(32) NULL,
  offers_message varchar(500) NULL,
  catalog_queued_at datetime NULL,
  offers_queued_at datetime NULL,
  writing_at datetime NULL,
  written_at datetime NULL,
  held_seen datetime NULL,
  held_products int(10) unsigned NOT NULL DEFAULT 0,
  held_gone int(10) unsigned NOT NULL DEFAULT 0,
  again tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (connection_id)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalog_categories' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  category_id varchar(64) NOT NULL,
  parent_id varchar(64) NULL,
  name varchar(255) NOT NULL,
  path varchar(1000) NOT NULL,
  products int(10) unsigned NOT NULL DEFAULT 0,
  available int(10) unsigned NOT NULL DEFAULT 0,
  requested int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (connection_id,category_id)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalog_products' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  sku varchar(64) NOT NULL,
  name varchar(255) NOT NULL,
  brand varchar(190) NOT NULL DEFAULT '',
  category_id varchar(64) NOT NULL DEFAULT '',
  ean varchar(14) NOT NULL DEFAULT '',
  price decimal(12,4) NULL,
  retail_price decimal(12,4) NULL,
  stock int(11) NULL,
  availability tinyint(3) unsigned NULL,
  on_sale tinyint(1) NOT NULL DEFAULT 0,
  available tinyint(1) NOT NULL DEFAULT 0,
  on_request tinyint(1) NOT NULL DEFAULT 0,
  stock_state tinyint(3) unsigned NULL,
  offer_fields text NULL,
  content mediumtext NOT NULL,
  specs mediumtext NULL,
  details mediumtext NULL,
  content_hash char(32) NOT NULL,
  offer_hash char(32) NOT NULL,
  offer_at bigint(20) unsigned NULL,
  specs_hash char(32) NULL,
  specs_run char(16) NULL,
  active tinyint(1) NOT NULL DEFAULT 1,
  seen_at datetime NOT NULL,
  content_changed_at datetime NOT NULL,
  offer_changed_at datetime NOT NULL,
  specs_changed_at datetime NULL,
  PRIMARY KEY  (connection_id,sku),
  KEY connection_category (connection_id,active,category_id),
  KEY connection_brand (connection_id,active,brand)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'connection_held' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  sku varchar(64) NOT NULL,
  PRIMARY KEY  (connection_id,sku)
) {$options};"
		);

		// Supplier calls by supplier, account and method (Calls): attempts, holds, leases, refused logins, and
		// what the network said last time (schema 24): cURL code and cleaned message, HTTP status, phase, ms.
		dbDelta(
			'CREATE TABLE ' . Db::table( 'calls' ) . " (
  call_key char(64) NOT NULL,
  supplier varchar(32) NOT NULL,
  method varchar(64) NOT NULL,
  kind varchar(8) NOT NULL DEFAULT 'data',
  connection_id bigint(20) unsigned NOT NULL DEFAULT 0,
  attempt_at int(10) unsigned NOT NULL DEFAULT 0,
  previous_at int(10) unsigned NOT NULL DEFAULT 0,
  allowed_at int(10) unsigned NOT NULL DEFAULT 0,
  lease char(16) NULL,
  lease_until int(10) unsigned NOT NULL DEFAULT 0,
  failures smallint(5) unsigned NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT '',
  auth char(64) NULL,
  auth_reason varchar(32) NULL,
  auth_message varchar(500) NULL,
  last_errno smallint(5) unsigned NOT NULL DEFAULT 0,
  last_http smallint(5) unsigned NOT NULL DEFAULT 0,
  last_phase varchar(16) NOT NULL DEFAULT '',
  last_error varchar(255) NOT NULL DEFAULT '',
  last_ms int(10) unsigned NOT NULL DEFAULT 0,
  last_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (call_key),
  KEY supplier (supplier),
  KEY connection (connection_id)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'supplier_items' ) . " (
  supplier varchar(32) NOT NULL,
  sku varchar(64) NOT NULL,
  specs mediumtext NULL,
  content mediumtext NULL,
  fetched_at datetime NOT NULL,
  PRIMARY KEY  (supplier,sku),
  KEY supplier_fetched (supplier,fetched_at)
) {$options};"
		);

		dbDelta(
			'CREATE TABLE ' . Db::table( 'events' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  event varchar(32) NOT NULL,
  reason varchar(32) NULL,
  message varchar(500) NULL,
  data varchar(500) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY connection_event (connection_id,id),
  KEY created_at (created_at)
) {$options};"
		);

		// Price lists and price files of a refresh, by key, so they never sit whole in memory (Lookup).
		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalog_lookup' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  name varchar(32) NOT NULL,
  hash binary(16) NOT NULL,
  k mediumblob NOT NULL,
  v longblob NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY lookup (connection_id,name,hash)
) {$options};"
		);

		// Code values of a custom supplier's two files while the plugin looks for the pair of columns that
		// joins them (Custom_File::join_pair()), so they never sit whole in memory.
		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalog_codes' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  side tinyint(1) unsigned NOT NULL,
  k varchar(32) NOT NULL,
  v varbinary(64) NOT NULL,
  PRIMARY KEY  (connection_id,side,k,v),
  KEY joined (connection_id,v)
) {$options};"
		);

		// Every field the connection's files have had, with a non-empty example: the mapping table reads
		// it, so opening the fields step never reads the catalog. Filled while the catalog is written.
		dbDelta(
			'CREATE TABLE ' . Db::table( 'catalog_fields' ) . " (
  connection_id bigint(20) unsigned NOT NULL,
  field_key varchar(64) NOT NULL,
  source varchar(32) NOT NULL DEFAULT '',
  path varchar(500) NOT NULL DEFAULT '',
  sample text NULL,
  seen_at datetime NULL,
  PRIMARY KEY  (connection_id,field_key)
) {$options};"
		);

		self::continue_events();
		self::adopt_calls();
	}

	/**
	 * The hub's per-connection call times (until schema 14) move to Calls once, then the table goes.
	 */
	private static function adopt_calls(): void {
		global $wpdb;

		$legacy = Db::table( 'supplier_calls' );

		if ( $legacy !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) ) ) {
			return;
		}

		Calls::adopt( $legacy );
		Db::run( 'DROP TABLE ' . $legacy );
	}

	/**
	 * Local event ids go on from the last one the log read from hub.code.hr: Log::pull() skips ids it
	 * already has (cbc_log_after), and the log keeps each hub id once (hub_id).
	 */
	private static function continue_events(): void {
		global $wpdb;

		if ( null !== Db::value( 'SELECT id FROM {events} LIMIT 1' ) ) {
			return;
		}

		$logs = $wpdb->prefix . 'cbc_logs';
		$last = (int) get_option( 'cbc_log_after', 0 );

		if ( $logs === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs ) ) ) {
			$last = max( $last, (int) $wpdb->get_var( "SELECT MAX(hub_id) FROM {$logs}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table.
		}

		if ( $last > 0 ) {
			Db::run( 'ALTER TABLE {events} AUTO_INCREMENT = ' . ( $last + 1 ) );
		}
	}
}
