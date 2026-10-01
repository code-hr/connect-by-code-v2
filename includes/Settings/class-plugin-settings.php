<?php
/**
 * Plugin-wide settings stored in a single option.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Settings;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\License\License_Service;
use ConnectByCode\Pricing\Calculator;

defined( 'ABSPATH' ) || exit;

class Plugin_Settings {

	public const OPTION = 'cbc_plugin_settings';

	public const TAB_GENERAL  = 'general';
	public const TAB_DEFAULTS = 'defaults';
	public const TAB_SYNC     = 'sync';

	public const CAP_ADMIN = 'manage_options';
	public const CAP_SHOP  = 'manage_woocommerce';
	public const MENU_CAP  = 'cbc_manage_plugin';

	/**
	 * @return array<int, int>
	 */
	public static function log_day_choices(): array {
		return array( 30, 90, 180 );
	}

	/**
	 * @return array<int, int>
	 */
	public static function log_max_choices(): array {
		return array( 500, 2000, 5000 );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'notify_errors'  => false,
			'notify_email'   => '',
			'log_days'       => 90,
			'log_max'        => 2000,
			'capability'     => 'administrator',
			'margin'         => 0.0,
			'min_profit'     => 0.0,
			'vat_rate'       => 0.0,
			'rounding'       => Calculator::ROUND_NONE,
			'skip_no_image'  => false,
			'skip_no_stock'  => false,
			'create_new'     => true,
			'product_status'        => 'draft',
			'sku_prefix'            => '',
			'out_of_stock_action'     => 'leave',
			'missing_action'          => 'leave',
			'removed_category_action' => 'leave',
			'sync_catalog'   => '1d',
			'sync_prices'    => '2h',
			'match_strategy' => 'cheapest_in_stock',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Starting settings copied onto a newly created supplier row.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults_for_supplier(): array {
		$g = self::get();

		return array(
			'enabled'      => true,
			'sku_prefix'   => Wizard_Controller::sanitize_sku_prefix( (string) $g['sku_prefix'] ),
			'sync_catalog' => Wizard_Controller::sanitize_sync_interval( (string) $g['sync_catalog'], 'catalog' ),
			'sync_prices'  => Wizard_Controller::sanitize_sync_interval( (string) $g['sync_prices'], 'prices' ),
		);
	}

	/**
	 * Whether the supplier row itself overrides a plugin pricing key.
	 *
	 * Empty / legacy 0 without *_set means inherit from plugin settings.
	 */
	public static function supplier_pricing_overridden( array $settings, string $key ): bool {
		$flag = $key . '_set';

		if ( array_key_exists( $flag, $settings ) ) {
			return ! empty( $settings[ $flag ] );
		}

		if ( 'rounding' === $key ) {
			return false;
		}

		if ( ! array_key_exists( $key, $settings ) || null === $settings[ $key ] || '' === $settings[ $key ] ) {
			return false;
		}

		return ! is_numeric( $settings[ $key ] ) || (float) $settings[ $key ] != 0.0;
	}

	/**
	 * Value for a supplier pricing input: empty when inheriting.
	 */
	public static function supplier_pricing_input( array $settings, string $key ): string {
		if ( ! self::supplier_pricing_overridden( $settings, $key ) ) {
			return '';
		}

		if ( 'rounding' === $key ) {
			return Calculator::sanitize_rounding( (string) ( $settings['rounding'] ?? '' ) );
		}

		if ( ! is_numeric( $settings[ $key ] ?? null ) ) {
			return '';
		}

		return (string) (float) $settings[ $key ];
	}

	/**
	 * Shop-wide Woo import policy. Writer and prune read only this.
	 *
	 * @return array{skip_no_image: bool, skip_no_stock: bool, create_new: bool, product_status: string, out_of_stock_action: string, missing_action: string, removed_category_action: string}
	 */
	public static function import_policy(): array {
		$g = self::get();

		return array(
			'skip_no_image'           => ! empty( $g['skip_no_image'] ),
			'skip_no_stock'           => ! empty( $g['skip_no_stock'] ),
			'create_new'              => ! empty( $g['create_new'] ),
			'product_status'          => Wizard_Controller::sanitize_product_status( (string) $g['product_status'] ),
			'out_of_stock_action'     => Wizard_Controller::sanitize_missing_action( (string) ( $g['out_of_stock_action'] ?? 'leave' ) ),
			'missing_action'          => Wizard_Controller::sanitize_missing_action( (string) $g['missing_action'] ),
			'removed_category_action' => Wizard_Controller::sanitize_removed_category_action( (string) ( $g['removed_category_action'] ?? 'leave' ) ),
		);
	}

	/**
	 * What to do with products whose category was unchecked. Empty or inherit uses the plugin default.
	 *
	 * @param array<string, mixed> $supplier_settings Raw supplier settings, before plugin merge.
	 */
	public static function removed_category_action( array $supplier_settings ): string {
		$raw = sanitize_key( (string) ( $supplier_settings['removed_category_action'] ?? '' ) );

		if ( '' === $raw || 'inherit' === $raw ) {
			return Wizard_Controller::sanitize_removed_category_action(
				(string) ( self::import_policy()['removed_category_action'] ?? 'leave' )
			);
		}

		return Wizard_Controller::sanitize_removed_category_action( $raw );
	}

	/**
	 * Supplier row settings with plugin defaults for missing keys.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	public static function supplier_settings( array $settings ): array {
		$g   = self::get();
		$out = array_merge(
			array(
				'enabled'      => true,
				'sku_prefix'   => Wizard_Controller::sanitize_sku_prefix( (string) $g['sku_prefix'] ),
				'sync_catalog' => Wizard_Controller::sanitize_sync_interval( (string) $g['sync_catalog'], 'catalog' ),
				'sync_prices'  => Wizard_Controller::sanitize_sync_interval( (string) $g['sync_prices'], 'prices' ),
				'margin'       => (float) $g['margin'],
				'min_profit'   => (float) $g['min_profit'],
				'vat_rate'     => (float) $g['vat_rate'],
				'rounding'     => Calculator::sanitize_rounding( (string) $g['rounding'] ),
			),
			$settings
		);

		foreach ( array( 'margin', 'min_profit', 'vat_rate' ) as $key ) {
			$out[ $key ] = self::supplier_pricing_overridden( $settings, $key )
				? max( 0, (float) $settings[ $key ] )
				: (float) $g[ $key ];
		}

		$out['rounding'] = self::supplier_pricing_overridden( $settings, 'rounding' )
			? Calculator::sanitize_rounding( (string) ( $settings['rounding'] ?? '' ) )
			: Calculator::sanitize_rounding( (string) $g['rounding'] );

		return $out;
	}

	/**
	 * Selected catalog categories versus the full supplier catalog.
	 *
	 * @param array<string, mixed> $row
	 * @return array{selected: int, total: int, pct: int, label: string}
	 */
	public static function mapping_progress( array $row ): array {
		$catalog = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$items   = is_array( $catalog['categories'] ?? null ) ? $catalog['categories'] : array();
		$sels    = is_array( $catalog['selections'] ?? null ) ? $catalog['selections'] : array();
		$has_map = array() !== $sels;
		$cats_on = 0;
		$total   = 0;

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			++$total;

			$id     = (string) ( $item['id'] ?? $item['code'] ?? $item['label'] ?? '' );
			$sel    = is_array( $sels[ $id ] ?? null ) ? $sels[ $id ] : array();
			$on     = $has_map ? ! empty( $sel['enabled'] ) : false;
			$picked = $has_map
				? ( array_key_exists( 'selected', $sel ) ? ! empty( $sel['selected'] ) : $on )
				: false;

			if ( $picked ) {
				++$cats_on;
			}
		}

		$pct = $total > 0 ? (int) round( ( $cats_on / $total ) * 100 ) : 0;

		return array(
			'selected' => $cats_on,
			'total'    => $total,
			'pct'      => $pct,
			'label'    => $total > 0 ? $cats_on . '/' . $total : '',
		);
	}

	/**
	 * Role slug saved in settings (who besides administrators may open the plugin).
	 */
	public static function access_role(): string {
		return self::sanitize_role( (string) self::get()['capability'] );
	}

	/**
	 * @return array<string, string> Role slug => translated name.
	 */
	public static function role_choices(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array( 'administrator' => __( 'Administrator', 'connect-by-code' ) );
		}

		$out = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$out[ (string) $slug ] = translate_user_role( (string) $name );
		}

		return $out;
	}

	public static function sanitize_role( string $raw ): string {
		$raw = sanitize_key( $raw );

		if ( self::CAP_ADMIN === $raw ) {
			$raw = 'administrator';
		} elseif ( self::CAP_SHOP === $raw ) {
			$raw = get_role( 'shop_manager' ) ? 'shop_manager' : 'administrator';
		}

		$roles = self::role_choices();

		return isset( $roles[ $raw ] ) ? $raw : 'administrator';
	}

	/**
	 * Capability used by add_menu_page. Assigned to administrators and the selected role.
	 */
	public static function capability(): string {
		return self::MENU_CAP;
	}

	public static function user_can(): bool {
		return current_user_can( self::CAP_ADMIN ) || current_user_can( self::MENU_CAP );
	}

	public static function shop_cap_available(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Grant MENU_CAP to administrator and the selected role; strip it from others.
	 */
	public static function sync_menu_cap(): void {
		if ( ! function_exists( 'wp_roles' ) ) {
			return;
		}

		$want = self::access_role();

		foreach ( array_keys( wp_roles()->roles ) as $slug ) {
			$role = get_role( (string) $slug );

			if ( ! $role ) {
				continue;
			}

			if ( 'administrator' === $slug || $slug === $want ) {
				$role->add_cap( self::MENU_CAP );
			} else {
				$role->remove_cap( self::MENU_CAP );
			}
		}
	}

	public static function log_days(): int {
		$days = (int) self::get()['log_days'];

		return in_array( $days, self::log_day_choices(), true ) ? $days : 90;
	}

	public static function log_max(): int {
		$max = (int) self::get()['log_max'];

		return in_array( $max, self::log_max_choices(), true ) ? $max : 2000;
	}

	public static function notify_errors(): bool {
		return ! empty( self::get()['notify_errors'] );
	}

	/**
	 * @return array<int, string>
	 */
	public static function notify_emails(): array {
		$raw = trim( (string) self::get()['notify_email'] );

		if ( '' === $raw ) {
			$admin = sanitize_email( (string) get_option( 'admin_email' ) );

			return is_email( $admin ) ? array( $admin ) : array();
		}

		$parts = preg_split( '/[\s,;]+/', $raw ) ?: array();
		$out   = array();

		foreach ( $parts as $part ) {
			$email = sanitize_email( $part );

			if ( is_email( $email ) ) {
				$out[] = $email;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Merge one tab's posted fields into the stored option.
	 *
	 * @param array<string, mixed> $post
	 */
	public static function save_tab( string $tab, array $post ): void {
		$current = self::get();

		if ( self::TAB_DEFAULTS === $tab ) {
			$chunk = self::sanitize_defaults( $post );
		} elseif ( self::TAB_SYNC === $tab ) {
			$chunk = array_merge( self::sanitize_sync_policy( $post ), self::sanitize_defaults( $post ) );
		} else {
			$chunk = self::sanitize_general( $post );
		}

		update_option( self::OPTION, array_merge( $current, $chunk ), false );

		if ( self::TAB_GENERAL === $tab ) {
			self::sync_menu_cap();
		}
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	public static function sanitize_general( array $post ): array {
		$days = (int) ( $post['cbc_log_days'] ?? 90 );
		$max  = (int) ( $post['cbc_log_max'] ?? 2000 );
		$cap  = self::sanitize_role( (string) ( $post['cbc_capability'] ?? 'administrator' ) );

		if ( ! in_array( $days, self::log_day_choices(), true ) ) {
			$days = 90;
		}

		if ( ! in_array( $max, self::log_max_choices(), true ) ) {
			$max = 2000;
		}

		return array(
			'notify_errors' => ! empty( $post['cbc_notify_errors'] ),
			'notify_email'  => sanitize_textarea_field( (string) ( $post['cbc_notify_email'] ?? '' ) ),
			'log_days'      => $days,
			'log_max'       => $max,
			'capability'    => $cap,
		);
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	public static function sanitize_defaults( array $post ): array {
		return array(
			'margin'     => max( 0, (float) ( $post['cbc_margin'] ?? 0 ) ),
			'min_profit' => max( 0, (float) ( $post['cbc_min_profit'] ?? 0 ) ),
			'vat_rate'   => max( 0, (float) ( $post['cbc_vat_rate'] ?? 0 ) ),
			'rounding'   => Calculator::sanitize_rounding( (string) ( $post['cbc_rounding'] ?? Calculator::ROUND_NONE ) ),
		);
	}

	/**
	 * Shop import rules, match strategy and seed intervals for newly created suppliers.
	 *
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	public static function sanitize_sync_policy( array $post ): array {
		$stored   = self::get();
		$strategy = self::sanitize_match_strategy( (string) ( $post['cbc_match_strategy'] ?? 'cheapest_in_stock' ) );

		if ( ! License_Service::allows_offer_rule() ) {
			$strategy = self::sanitize_match_strategy( (string) ( $stored['match_strategy'] ?? 'cheapest_in_stock' ) );
		}

		return array(
			'skip_no_image'  => ! empty( $post['cbc_skip_no_image'] ),
			'skip_no_stock'  => ! empty( $post['cbc_skip_no_stock'] ),
			'create_new'     => ! empty( $post['cbc_create_new'] ),
			'product_status'      => Wizard_Controller::sanitize_product_status( (string) ( $post['cbc_product_status'] ?? 'draft' ) ),
			'out_of_stock_action'     => Wizard_Controller::sanitize_missing_action( (string) ( $post['cbc_out_of_stock_action'] ?? 'leave' ) ),
			'missing_action'          => Wizard_Controller::sanitize_missing_action( (string) ( $post['cbc_missing_action'] ?? 'leave' ) ),
			'removed_category_action' => Wizard_Controller::sanitize_removed_category_action( (string) ( $post['cbc_removed_category_action'] ?? 'leave' ) ),
			'sync_catalog'   => Wizard_Controller::sanitize_sync_interval( (string) ( $post['cbc_sync_catalog'] ?? '1d' ), 'catalog' ),
			'sync_prices'    => Wizard_Controller::sanitize_sync_interval( (string) ( $post['cbc_sync_prices'] ?? '2h' ), 'prices' ),
			'match_strategy' => $strategy,
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function match_strategy_labels(): array {
		return array(
			'cheapest_in_stock'  => __( 'Najmanja nabavna cijena sa zalihom', 'connect-by-code' ),
			'expensive_in_stock' => __( 'Najveća nabavna cijena sa zalihom', 'connect-by-code' ),
			'most_stock'        => __( 'Najveća zaliha', 'connect-by-code' ),
		);
	}

	public static function sanitize_match_strategy( string $raw ): string {
		$key = sanitize_key( $raw );
		$map = array(
			'cheapest_sell'  => 'cheapest_in_stock',
			'cheapest_cost'  => 'cheapest_in_stock',
			'most_expensive' => 'expensive_in_stock',
			'preferred'      => 'cheapest_in_stock',
		);

		if ( isset( $map[ $key ] ) ) {
			$key = $map[ $key ];
		}

		return isset( self::match_strategy_labels()[ $key ] ) ? $key : 'cheapest_in_stock';
	}
}
