<?php
/**
 * Configuration revision: one counter every saved setting that shapes a product write moves (the
 * supplier's mapping, category choice, variations and WooCommerce categories on the local hub, the shop's
 * settings and rules, margins, the supplier list). A background job reads it fresh from the table before
 * each product it writes; when it moved, the job stops before that write, drops what it holds in memory
 * and reads its page again, so an older job never writes over a newer configuration.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Slots;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

final class Config {

	public const OPTION = 'cbc_config_rev';

	/** Options that shape a product write. */
	private const WATCHED = array( Settings::OPTION, 'cbc_margins', 'cbc_sources' );

	public static function boot(): void {
		foreach ( self::WATCHED as $option ) {
			add_action( "add_option_{$option}", array( self::class, 'bump' ), 10, 0 );
			add_action( "update_option_{$option}", array( self::class, 'bump' ), 10, 0 );
			add_action( "delete_option_{$option}", array( self::class, 'bump' ), 10, 0 );
		}
	}

	/**
	 * Moves the revision in the table, atomically (two saves in two requests are two revisions).
	 */
	public static function bump(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", self::OPTION ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The revision as it stands in the table, never from this process's cache.
	 */
	public static function now(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table name.
	}

	/** The revision this process's cached settings belong to. */
	private static ?int $known = null;

	/**
	 * The current revision; settings this process holds are read again at its first job and whenever the
	 * revision moved since. A queue runner runs many jobs in one process, and the admin saves in another.
	 */
	public static function sync(): int {
		$now = self::now();

		if ( $now !== self::$known ) {
			self::refresh();
		}

		self::$known = $now;

		return $now;
	}

	/**
	 * Drops every setting this process holds, so the next read comes from the table.
	 */
	public static function refresh(): void {
		// cbc_hub_site holds the suppliers' pauses (License::paused()).
		foreach ( array_merge( self::WATCHED, array( 'alloptions', 'notoptions', self::OPTION, 'cbc_hub_site' ) ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}

		Settings::reread();
		Margins::reread();
		Slots::forget();
		Targets::reset();
	}
}
