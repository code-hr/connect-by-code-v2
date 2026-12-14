<?php
/**
 * Admin menu, assets, the license page and the guard every admin action passes: nonce and
 * capability (Access). Screens: Dobavljači (Supplier_List), Novi dobavljač, Dobavljač, Postavke (Settings_Page),
 * Logovi, Licenca.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\License\License;
use ConnectByCode\Support\Invalid_Field;

defined( 'ABSPATH' ) || exit;

class Admin {

	/** The plugin's own capability: the roles picked in Postavke → Općenito (Access). */
	public const CAPABILITY = 'manage_connect_by_code';

	/** Administrators only: the license, who has access, what uninstall erases. */
	public const ADMIN = 'manage_options';

	public const NONCE = 'cbc_admin';

	public const PAGE = 'connect-by-code';

	public const NEW_PAGE = 'connect-by-code-new';

	public const SUPPLIER_PAGE = 'connect-by-code-supplier';

	public const SETTINGS_PAGE = 'connect-by-code-settings';

	public const LOGS_PAGE = 'connect-by-code-logs';

	private const LICENSE_PAGE = 'connect-by-code-license';

	/** Error codes the license page can show after a redirect. */
	private const LICENSE_ERRORS = array( 'empty', 'invalid', 'expired', 'suspended', 'blocked', 'revoked', 'site', 'local', 'public', 'offline', 'dropped' );

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_cbc_license_activate', array( $this, 'activate_license' ) );
		add_action( 'admin_post_cbc_license_deactivate', array( $this, 'deactivate_license' ) );
		add_action( 'admin_post_cbc_license_refresh', array( $this, 'refresh_license' ) );

		Supplier_List::register();
		Wizard::register();
		Source_Edit::register();
		Logo::register();
		Supplier_Page::register();
		Settings_Page::register();
		Access::register();
		Product_Lock::register();
	}

	public static function url( string $page = self::PAGE, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	public function register_menu(): void {
		$list = array( Supplier_List::class, 'render' );

		add_menu_page( 'Connect by CODE.', 'Connect by CODE.', self::CAPABILITY, self::PAGE, $list, 'dashicons-update', 57 );
		add_submenu_page( self::PAGE, __( 'Dobavljači', 'connect-by-code' ), __( 'Dobavljači', 'connect-by-code' ), self::CAPABILITY, self::PAGE, $list );
		add_submenu_page( self::PAGE, __( 'Postavke', 'connect-by-code' ), __( 'Postavke', 'connect-by-code' ), self::CAPABILITY, self::SETTINGS_PAGE, array( Settings_Page::class, 'render' ) );
		add_submenu_page( self::PAGE, __( 'Logovi', 'connect-by-code' ), __( 'Logovi', 'connect-by-code' ), self::CAPABILITY, self::LOGS_PAGE, array( $this, 'render_logs' ) );
		add_submenu_page( self::PAGE, __( 'Licenca', 'connect-by-code' ), __( 'Licenca', 'connect-by-code' ), self::ADMIN, self::LICENSE_PAGE, array( $this, 'render_license' ) );

		// Reached from the supplier list only.
		add_submenu_page( '', __( 'Novi dobavljač', 'connect-by-code' ), '', self::CAPABILITY, self::NEW_PAGE, array( Wizard::class, 'render' ) );
		add_submenu_page( '', __( 'Dobavljač', 'connect-by-code' ), '', self::CAPABILITY, self::SUPPLIER_PAGE, array( Supplier_Page::class, 'render' ) );
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, self::PAGE ) ) {
			return;
		}

		// The file's mtime in the version: a changed asset is never served from the browser cache.
		$ver = static fn( string $file ): string => CBC_VERSION . '.' . (int) filemtime( CBC_PATH . $file );
		$js  = static fn( string $handle, string $file, array $deps = array() ) => wp_enqueue_script( $handle, CBC_URL . $file, $deps, $ver( $file ), true );

		wp_enqueue_style( 'cbc-admin', CBC_URL . 'assets/css/admin.css', array(), $ver( 'assets/css/admin.css' ) );
		$js( 'cbc-confirm', 'assets/js/confirm.js' );
		$js( 'cbc-admin', 'assets/js/admin.js' );

		if ( str_contains( $hook, self::NEW_PAGE ) || str_contains( $hook, self::SUPPLIER_PAGE ) ) {
			$js( 'cbc-category-tree', 'assets/js/category-tree.js', array( 'cbc-admin' ) );
			$js( 'cbc-field-map', 'assets/js/field-map.js', array( 'cbc-admin' ) );
			$js( 'cbc-category-settings', 'assets/js/category-settings.js', array( 'cbc-admin' ) );
			$js( 'cbc-sources', 'assets/js/sources.js', array( 'cbc-admin', 'cbc-confirm' ) );
		}

		if ( str_contains( $hook, self::NEW_PAGE ) ) {
			$js( 'cbc-wizard', 'assets/js/wizard.js', array( 'cbc-admin', 'cbc-category-tree', 'cbc-category-settings', 'cbc-field-map', 'cbc-sources' ) );
		}

		if ( str_contains( $hook, self::SUPPLIER_PAGE ) ) {
			$js( 'cbc-supplier', 'assets/js/supplier.js', array( 'cbc-admin', 'cbc-category-tree', 'cbc-category-settings', 'cbc-field-map', 'cbc-sources' ) );
		}

		wp_localize_script(
			'cbc-confirm',
			'cbcConfirm',
			array(
				'title'  => __( 'Potvrdi radnju', 'connect-by-code' ),
				'cancel' => __( 'Odustani', 'connect-by-code' ),
				'close'  => __( 'Zatvori', 'connect-by-code' ),
				'ok'     => __( 'Potvrdi', 'connect-by-code' ),
			)
		);
		wp_localize_script(
			'cbc-admin',
			'cbcAdmin',
			array(
				'ajax'       => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'error'      => __( 'Zahtjev nije uspio. Osvježi stranicu i pokušaj ponovo.', 'connect-by-code' ),
				'searchText' => __( 'Pretraži…', 'connect-by-code' ),
				'closeText'  => __( 'Zatvori', 'connect-by-code' ),
				/* translators: %s: a chosen value of a dropdown */
				'removeText' => __( 'Ukloni: %s', 'connect-by-code' ),
				'linkMissing' => __( 'Nisu pronađeni, na primjer:', 'connect-by-code' ),
			)
		);
	}

	public function render_logs(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		include CBC_PATH . 'templates/logs.php';
	}

	public function render_license(): void {
		if ( ! current_user_can( self::ADMIN ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		License::refresh();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags after a redirect.
		$error = isset( $_GET['cbc_error'] ) ? sanitize_key( wp_unslash( $_GET['cbc_error'] ) ) : '';
		$flags = array(
			'error'         => in_array( $error, self::LICENSE_ERRORS, true ) ? $error : '',
			'posted_key'    => '' !== $error ? License::take_posted_key() : '',
			'force_new_key' => isset( $_GET['cbc_new_key'] ),
			'flash'         => isset( $_GET['cbc_activated'] ),
			'refreshed'     => isset( $_GET['cbc_refreshed'] ),
		);
		// phpcs:enable

		$cbc_license = License::view( $flags );

		include CBC_PATH . 'templates/license.php';
	}

	public function activate_license(): void {
		self::guard( self::ADMIN );

		$key    = isset( $_POST['cbc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_license_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$result = License::connect( $key );

		if ( is_wp_error( $result ) ) {
			// admin.js keeps the form as sent; without it the key comes back after the redirect.
			if ( self::kept() ) {
				self::refuse( new Invalid_Field( $result->get_error_message(), 'cbc_license_key' ), '', '' );
			}

			License::remember_posted_key( $key );
			wp_safe_redirect( License::page_url( array( 'cbc_error' => $result->get_error_code() ) + ( empty( $_POST['cbc_new_key'] ) ? array() : array( 'cbc_new_key' => '1' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			exit;
		}

		self::done( License::page_url( array( 'cbc_activated' => '1' ) ) );
	}

	/** "Osvježi": the site's answer now; new rights apply at once. */
	public function refresh_license(): void {
		self::guard( self::ADMIN );

		$code = License::refresh( true );

		wp_safe_redirect( License::page_url( '' === $code ? array( 'cbc_refreshed' => '1' ) : array( 'cbc_error' => $code ) ) );
		exit;
	}

	public function deactivate_license(): void {
		self::guard( self::ADMIN );

		License::disconnect();

		wp_safe_redirect( License::page_url() );
		exit;
	}

	/**
	 * admin-post actions: capability (the plugin's, or ADMIN for privileged ones), then the nonce of the form.
	 */
	public static function guard( string $capability = self::CAPABILITY ): void {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );
	}

	/**
	 * AJAX actions: a JSON error with status 403 without the nonce or the capability.
	 */
	public static function ajax_guard(): void {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! current_user_can( self::CAPABILITY ) ) {
			self::fail( __( 'Nemaš ovlasti za ovu radnju ili je stranica zastarjela. Osvježi je.', 'connect-by-code' ), 403 );
		}
	}

	/**
	 * After an admin-post save: on to $url. A form sent by admin.js (cbc_keep) gets it as JSON and goes there itself.
	 */
	public static function done( string $url ): void {
		if ( self::kept() ) {
			wp_send_json_success( array( 'redirect' => $url ) );
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * A refused admin-post save: nothing was stored. A form sent by admin.js stays on the page as it was
	 * sent, with the reason and its field (Invalid_Field); without admin.js the reason is shown once
	 * after the redirect (a transient deleted when read).
	 */
	public static function refuse( \InvalidArgumentException $e, string $transient, string $url ): void {
		if ( self::kept() ) {
			wp_send_json_error(
				array(
					'message' => $e->getMessage(),
					'field'   => $e instanceof Invalid_Field ? $e->field : '',
				),
				400
			);
		}

		set_transient( $transient, $e->getMessage(), MINUTE_IN_SECONDS );
		wp_safe_redirect( $url );
		exit;
	}

	private static function kept(): bool {
		return ! empty( $_POST['cbc_keep'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
	}

	/** The part of a request fail() is about (one of several sources sent at once, within()); '' for the whole. */
	private static string $within = '';

	public static function within( string $part ): void {
		self::$within = $part;
	}

	/**
	 * AJAX error: the message for the screen and the HTTP status, also in the body; with $field the
	 * form's field to correct (the source form marks it), and the part it is in (within()).
	 */
	public static function fail( string $message, int $status, string $field = '' ): void {
		wp_send_json_error(
			array(
				'message' => $message,
				'status'  => $status,
			) + ( '' !== $field ? array( 'field' => $field ) : array() ) + ( '' !== self::$within ? array( 'within' => self::$within ) : array() ),
			$status
		);
	}
}
