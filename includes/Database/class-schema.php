<?php
/**
 * The plugin's three tables and their schema version.
 *
 * Structure comes from dbDelta on every version change; data steps that dbDelta cannot do go into
 * migrate_to_{version}() and run once, in order.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Database;

use ConnectByCode\Admin\Access;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Schema {

	public const VERSION = 7;

	/** Separate from the legacy cbc_db_version, which went up to 10. */
	public const OPTION = 'cbc_schema_version';

	/** Tables of the old plugin, dropped on uninstall. */
	public const LEGACY = array( 'cbc_products', 'cbc_terms', 'cbc_logs' );

	public static function feed(): string {
		return self::table( 'cbc_feed' );
	}

	public static function links(): string {
		return self::table( 'cbc_links' );
	}

	public static function log(): string {
		return self::table( 'cbc_log' );
	}

	/**
	 * @return string[] Full names of the plugin's tables.
	 */
	public static function tables(): array {
		return array( self::feed(), self::links(), self::log() );
	}

	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . $name;
	}

	/**
	 * Cheap check on every load; the option is autoloaded.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		$installed = (int) get_option( self::OPTION, 0 );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( self::sql() );

		for ( $version = $installed + 1; $version <= self::VERSION; $version++ ) {
			$step = 'migrate_to_' . $version;

			if ( method_exists( self::class, $step ) ) {
				self::$step();
			}
		}

		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * dbDelta format: one column per line, two spaces after PRIMARY KEY, KEY instead of INDEX.
	 *
	 * @return string[]
	 */
	private static function sql(): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		$feed    = self::feed();
		$links   = self::links();
		$log     = self::log();

		return array(
			"CREATE TABLE {$feed} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				supplier varchar(64) NOT NULL,
				sku varchar(191) NOT NULL,
				ean varchar(32) NOT NULL DEFAULT '',
				content_hash char(32) NOT NULL DEFAULT '',
				offer_hash char(32) NOT NULL DEFAULT '',
				content_applied char(32) NOT NULL DEFAULT '',
				offer_applied char(32) NOT NULL DEFAULT '',
				data longtext NOT NULL,
				run bigint(20) unsigned NOT NULL DEFAULT 0,
				updated datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY supplier_sku (supplier,sku),
				KEY supplier_run (supplier,run),
				KEY ean (ean)
			) {$charset};",
			"CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				supplier varchar(64) NOT NULL,
				sku varchar(191) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				ean varchar(32) NOT NULL DEFAULT '',
				cost decimal(19,4) DEFAULT NULL,
				stock int(11) DEFAULT NULL,
				in_stock tinyint(1) DEFAULT NULL,
				price decimal(19,4) DEFAULT NULL,
				term_id bigint(20) unsigned NOT NULL DEFAULT 0,
				winner tinyint(1) NOT NULL DEFAULT 0,
				owner tinyint(1) NOT NULL DEFAULT 0,
				hidden tinyint(1) NOT NULL DEFAULT 0,
				last datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY supplier_sku (supplier,sku),
				KEY product_id (product_id),
				KEY ean (ean)
			) {$charset};",
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				supplier varchar(64) NOT NULL DEFAULT '',
				level varchar(10) NOT NULL DEFAULT 'info',
				event varchar(64) NOT NULL,
				message text NOT NULL,
				context longtext DEFAULT NULL,
				created datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY supplier_created (supplier,created),
				KEY created (created)
			) {$charset};",
		);
	}

	/**
	 * v1 (only from no version: a fresh install, or V2 over V1 with the same slug): the V1 plugin's
	 * settings share the option but not its meaning (its margin in percent, its lifecycle values such
	 * as delete), so V2 starts from its own defaults. The V1 values are kept apart in cbc_settings_v1
	 * (not autoloaded, never read); the license (cbc_hub_site) and every product stay as they are.
	 * The V1 plugin's queued tasks go: V2 has no handler for most of them, and the hooks both share
	 * (cbc_restock, cbc_withdraw, cbc_images) carry V1 arguments; V2 has queued none of them yet.
	 */
	private static function migrate_to_1(): void {
		$stored = get_option( Settings::OPTION );

		if ( self::v1_settings( $stored ) ) {
			update_option( Settings::OPTION . '_v1', $stored, false );
			delete_option( Settings::OPTION );
		}

		// Action Scheduler is ready from init (the upgrade itself may run at plugins_loaded).
		$drop = static function (): void {
			foreach ( function_exists( 'as_unschedule_all_actions' ) ? array( 'cbc_import', 'cbc_sync', 'cbc_offers', 'cbc_prior_purge', 'cbc_media', 'cbc_reprice', 'cbc_restock', 'cbc_withdraw', 'cbc_images' ) : array() as $hook ) {
				as_unschedule_all_actions( $hook );
			}
		};

		did_action( 'init' ) ? $drop() : add_action( 'init', $drop, 20 );
	}

	/**
	 * Whether stored settings are the V1 plugin's: keys only V1 has.
	 *
	 * @param mixed $stored The option's value.
	 */
	public static function v1_settings( $stored ): bool {
		return is_array( $stored ) && (bool) array_intersect_key( $stored, array_flip( array( 'create_new', 'product_status', 'skip_no_stock', 'ean_rule', 'catalog_every', 'offers_every' ) ) );
	}

	/**
	 * v2: one row hash split into content and offer (cost, stock, in_stock, msrp), so price and stock
	 * changes can take the fast path. dbDelta adds the new columns but never drops the old ones.
	 */
	private static function migrate_to_2(): void {
		global $wpdb;

		$feed = self::feed();

		foreach ( array( 'hash', 'applied' ) as $column ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed names.
			if ( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$feed}` LIKE %s", $column ) ) ) {
				$wpdb->query( "ALTER TABLE `{$feed}` DROP COLUMN `{$column}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed names.
			}
		}
	}

	/**
	 * v3: links remember the price and the category the plugin last wrote, and whether this supplier
	 * created the product. Prices step 3 wrote are taken as applied, so they are not seen as manual.
	 */
	public static function migrate_to_3(): void {
		global $wpdb;

		$links = self::links();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names are ours.
		$wpdb->query( "UPDATE {$links} l JOIN {$wpdb->postmeta} pm ON pm.post_id = l.product_id AND pm.meta_key = '_regular_price' AND pm.meta_value <> '' SET l.price = CAST(pm.meta_value AS DECIMAL(19,4)) WHERE l.price IS NULL" );
		$wpdb->query( "UPDATE {$links} l JOIN {$wpdb->postmeta} pm ON pm.post_id = l.product_id AND pm.meta_key = '_cbc_supplier' AND pm.meta_value = l.supplier SET l.owner = 1" );
		// phpcs:enable
	}

	/**
	 * v4 (step 5, several suppliers per product): links get the stock status the supplier last
	 * applied, so the winner is picked from applied offers. Every linked product had one supplier
	 * until now, so every link is its product's winner.
	 */
	public static function migrate_to_4(): void {
		global $wpdb;

		$links  = self::links();
		$feed   = self::feed();
		$cursor = 0;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are ours.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.id, f.data FROM {$links} l LEFT JOIN {$feed} f ON f.supplier = l.supplier AND f.sku = l.sku WHERE l.id > %d ORDER BY l.id LIMIT 1000", $cursor ), ARRAY_A );
			$in   = array();

			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$data   = (array) json_decode( (string) $row['data'], true );
				$in[]   = isset( $data['in_stock'] ) ? $wpdb->prepare( 'WHEN %d THEN %d', $cursor, (int) (bool) $data['in_stock'] ) : $wpdb->prepare( 'WHEN %d THEN NULL', $cursor );
			}

			if ( $rows ) {
				$ids = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- parts prepared above.
				$wpdb->query( "UPDATE {$links} SET in_stock = CASE id " . implode( ' ', $in ) . " END WHERE id IN ({$ids})" );
			}
		} while ( $rows );

		$wpdb->query( "UPDATE {$links} SET winner = 1 WHERE product_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
	}

	/**
	 * Drops the plugin's tables, old and new, and forgets the schema version.
	 */
	public static function drop(): void {
		global $wpdb;

		$legacy = array_map( array( self::class, 'table' ), self::LEGACY );

		foreach ( array_merge( self::tables(), $legacy ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table names.
		}

		delete_option( self::OPTION );
		delete_option( 'cbc_db_version' );
	}

	/**
	 * v5 (8.7.5, product rules in Settings): a profile's only_in_stock and adopt_existing become the
	 * supplier's own product rules, the global ones otherwise; the profile keeps neither. Run again,
	 * it changes nothing.
	 */
	public static function migrate_to_5(): void {
		$profiles = get_option( 'cbc_profiles', array() );

		if ( ! is_array( $profiles ) ) {
			return;
		}

		foreach ( $profiles as $id => $data ) {
			if ( ! array_key_exists( 'only_in_stock', (array) $data ) && ! array_key_exists( 'adopt_existing', (array) $data ) ) {
				continue;
			}

			if ( ! empty( $data['only_in_stock'] ) || ! empty( $data['adopt_existing'] ) ) {
				$values = array_merge( array_intersect_key( Settings::all(), Settings::PRODUCT ), Settings::custom( (string) $id )['values'] );

				$values['skip_out_of_stock'] = $values['skip_out_of_stock'] || ! empty( $data['only_in_stock'] );
				$values['adopt']             = ! empty( $data['adopt_existing'] ) && 'none' === $values['adopt'] ? 'offer' : $values['adopt'];

				Settings::save_custom( (string) $id, true, array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, $values ) );

				// The shop had turned linking on itself: confirmed.
				if ( ! empty( $data['adopt_existing'] ) ) {
					Settings::adopt( (string) $id, 'offer' );
				}
			}

			unset( $profiles[ $id ]['only_in_stock'], $profiles[ $id ]['adopt_existing'] );
		}

		update_option( 'cbc_profiles', $profiles, false );
	}

	/**
	 * Version 6: the plugin's own capability; the roles that could use it before keep access.
	 */
	public static function migrate_to_6(): void {
		Access::migrate();
	}

	/**
	 * v7: the mapped sku is the only identity of a product, so links no longer keep a match key (the
	 * EAN or the sku). Links an EAN joined across different skus stay until the shop applies
	 * Identity (wp cbc identity --apply), after it has seen what changes.
	 */
	public static function migrate_to_7(): void {
		global $wpdb;

		$links = self::links();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed names.
		if ( $wpdb->get_var( "SHOW INDEX FROM `{$links}` WHERE Key_name = 'match_key'" ) ) {
			$wpdb->query( "ALTER TABLE `{$links}` DROP INDEX `match_key`" );
		}

		if ( $wpdb->get_var( "SHOW COLUMNS FROM `{$links}` LIKE 'match_key'" ) ) {
			$wpdb->query( "ALTER TABLE `{$links}` DROP COLUMN `match_key`" );
		}
		// phpcs:enable
	}
}
