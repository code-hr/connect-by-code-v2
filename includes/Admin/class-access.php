<?php
/**
 * Who may use the plugin: its own capability (Admin::CAPABILITY) on the roles the shop picks in
 * Postavke → Općenito. Only that capability is ever added or removed; no role gets WooCommerce's
 * or any other capability from here. An administrator (manage_options) always has it, and only an
 * administrator changes the roles, the license and what uninstall erases (Admin::ADMIN).
 *
 * Background work (Action Scheduler, WP-Cron, WP-CLI) checks no capability and runs as before.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

defined( 'ABSPATH' ) || exit;

final class Access {

	public static function register(): void {
		add_filter( 'user_has_cap', array( self::class, 'administrator' ) );
		// WooCommerce keeps users without its own capabilities out of wp-admin; a role with access to
		// this plugin must be able to reach it.
		add_filter( 'woocommerce_prevent_admin_access', array( self::class, 'admit' ) );
	}

	/**
	 * An administrator always has access, whatever is stored on the roles.
	 *
	 * @param array $caps The user's capabilities.
	 */
	public static function administrator( array $caps ): array {
		if ( ! empty( $caps[ Admin::ADMIN ] ) ) {
			$caps[ Admin::CAPABILITY ] = true;
		}

		return $caps;
	}

	/** @param bool $prevent WooCommerce's decision. */
	public static function admit( $prevent ) {
		return $prevent && ! current_user_can( Admin::CAPABILITY );
	}

	/**
	 * @return array<string, array{name: string, access: bool, fixed: bool}> Every registered role (other
	 *         plugins' too) with its translated name, whether it has access and whether that is fixed.
	 */
	public static function roles(): array {
		$out = array();

		foreach ( wp_roles()->role_objects as $id => $role ) {
			$fixed      = $role->has_cap( Admin::ADMIN );
			$out[ $id ] = array(
				'name'   => translate_user_role( (string) ( wp_roles()->role_names[ $id ] ?? $id ) ),
				'access' => $fixed || $role->has_cap( Admin::CAPABILITY ),
				'fixed'  => $fixed,
			);
		}

		return $out;
	}

	/**
	 * Gives the plugin's capability to these roles and takes it from the others; administrator roles
	 * keep it. Unknown roles are ignored.
	 *
	 * @param string[] $picked Role ids.
	 */
	public static function save( array $picked ): void {
		foreach ( wp_roles()->role_objects as $id => $role ) {
			$on = $role->has_cap( Admin::ADMIN ) || in_array( (string) $id, $picked, true );

			if ( $on && ! $role->has_cap( Admin::CAPABILITY ) ) {
				$role->add_cap( Admin::CAPABILITY );
			} elseif ( ! $on && $role->has_cap( Admin::CAPABILITY ) ) {
				$role->remove_cap( Admin::CAPABILITY );
			}
		}
	}

	/**
	 * First install of the capability: every role that could use the plugin before (WooCommerce's
	 * manage_woocommerce, i.e. Administrator and Voditelj trgovine) keeps access.
	 */
	public static function migrate(): void {
		self::save( array_keys( array_filter( wp_roles()->role_objects, static fn( $role ) => $role->has_cap( 'manage_woocommerce' ) ) ) );
	}

	/** Uninstall with erase: the capability leaves every role. */
	public static function forget(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( Admin::CAPABILITY );
		}
	}
}
