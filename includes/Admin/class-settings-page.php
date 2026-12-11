<?php
/**
 * Postavke: the plugin's global settings in five tabs (Settings). A form saves only its own tab;
 * saving starts nothing, the rules apply in the next cycle. Općenito saves who has access (Access)
 * and, like the uninstall switch on Napredno, only for an administrator. Napredno also cleans the
 * temp files.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Log;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Settings_Page {

	private const ERROR = 'cbc_settings_error_';

	/** Tabs only an administrator saves: Općenito (access), Napredno (uninstall). */
	private const ADMIN_TABS = array( 'general', 'advanced' );

	public static function register(): void {
		add_action( 'admin_post_cbc_settings_save', array( self::class, 'save' ) );
		add_action( 'admin_post_cbc_settings_clean', array( self::class, 'clean' ) );
	}

	public static function url( string $tab = 'products', array $args = array() ): string {
		return Admin::url( Admin::SETTINGS_PAGE, array( 'tab' => $tab ) + $args );
	}

	/** @return array<string, string> Tab => label. */
	public static function tabs(): array {
		return array_combine(
			Settings::TABS,
			array(
				__( 'Proizvodi', 'connect-by-code' ),
				__( 'Cijene', 'connect-by-code' ),
				__( 'Sinkronizacija', 'connect-by-code' ),
				__( 'Općenito', 'connect-by-code' ),
				__( 'Napredno', 'connect-by-code' ),
			)
		);
	}

	public static function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after a redirect.
		$cbc_settings_tab = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$cbc_saved        = sanitize_key( wp_unslash( $_GET['cbc_saved'] ?? '' ) );
		$cbc_cleaned      = isset( $_GET['cbc_cleaned'] ) ? absint( $_GET['cbc_cleaned'] ) : null;
		// phpcs:enable
		$cbc_settings_tab = in_array( $cbc_settings_tab, Settings::TABS, true ) ? $cbc_settings_tab : 'products';
		$cbc_error        = (string) get_transient( self::ERROR . get_current_user_id() );
		$cbc_settings     = Settings::all();

		delete_transient( self::ERROR . get_current_user_id() );

		include CBC_PATH . 'templates/settings.php';
	}

	/**
	 * admin-post: one tab's settings.
	 */
	public static function save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$tab = sanitize_key( wp_unslash( $_POST['cbc_tab'] ?? '' ) );

		// Who has access and what uninstall erases: administrators only.
		Admin::guard( in_array( $tab, self::ADMIN_TABS, true ) ? Admin::ADMIN : Admin::CAPABILITY );

		$post = wp_unslash( $_POST );
		// phpcs:enable

		if ( ! in_array( $tab, Settings::TABS, true ) ) {
			wp_die( esc_html__( 'Nepoznata kartica postavki.', 'connect-by-code' ), 400 );
		}

		try {
			if ( 'general' === $tab ) {
				Access::save( array_map( 'sanitize_key', array_filter( (array) ( $post['roles'] ?? array() ), 'is_string' ) ) );
			} else {
				Settings::save( $tab, $post );
			}

			Log::info( '', 'settings', __( 'Globalne postavke su promijenjene u sučelju.', 'connect-by-code' ), array( 'tab' => $tab ) );
		} catch ( \InvalidArgumentException $e ) {
			set_transient( self::ERROR . get_current_user_id(), $e->getMessage(), MINUTE_IN_SECONDS );
			wp_safe_redirect( self::url( $tab ) );
			exit;
		}

		wp_safe_redirect( self::url( $tab, array( 'cbc_saved' => '1' ) ) );
		exit;
	}

	/**
	 * admin-post: what the daily cleanup does (old temp downloads, unused certificates), now.
	 */
	public static function clean(): void {
		Admin::guard();

		$deleted = Scheduler::sweep() + Certs::sweep( Profiles::certificates() );

		wp_safe_redirect( self::url( 'advanced', array( 'cbc_cleaned' => $deleted ) ) );
		exit;
	}
}
