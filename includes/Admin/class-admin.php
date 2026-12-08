<?php
/**
 * Admin menu, assets and the license page. Other screens are wired back one by one.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Admin {

	public const CAPABILITY = 'manage_woocommerce';

	public const NONCE = 'cbc_admin';

	private const PAGE = 'connect-by-code';

	private const LICENSE_PAGE = 'connect-by-code-license';

	/** Error codes the license page can show after a redirect. */
	private const LICENSE_ERRORS = array( 'empty', 'invalid', 'expired', 'site', 'local', 'public', 'offline', 'site_url', 'hub_offline', 'hub_url', 'hub_status' );

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_cbc_license_activate', array( $this, 'activate_license' ) );
		add_action( 'admin_post_cbc_license_deactivate', array( $this, 'deactivate_license' ) );
	}

	public function register_menu(): void {
		add_menu_page( 'Connect by CODE.', 'Connect by CODE.', self::CAPABILITY, self::PAGE, array( $this, 'render_license' ), 'dashicons-update', 57 );
		add_submenu_page( self::PAGE, __( 'Licenca', 'connect-by-code' ), __( 'Licenca', 'connect-by-code' ), self::CAPABILITY, self::LICENSE_PAGE, array( $this, 'render_license' ) );

		// Until the overview screen returns, the top-level page shows the license too; only its menu entry goes.
		remove_submenu_page( self::PAGE, self::PAGE );
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, self::PAGE ) ) {
			return;
		}

		wp_enqueue_style( 'cbc-admin', CBC_URL . 'assets/css/admin.css', array(), CBC_VERSION );
		wp_enqueue_script( 'cbc-confirm', CBC_URL . 'assets/js/confirm.js', array(), CBC_VERSION, true );
		wp_localize_script(
			'cbc-confirm',
			'cdcConfirm',
			array(
				'title'  => __( 'Potvrdi radnju', 'connect-by-code' ),
				'cancel' => __( 'Odustani', 'connect-by-code' ),
				'close'  => __( 'Zatvori', 'connect-by-code' ),
				'ok'     => __( 'Potvrdi', 'connect-by-code' ),
			)
		);
	}

	public function render_license(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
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
		);
		// phpcs:enable

		$cbc_license = License::view( $flags );

		include CBC_PATH . 'templates/page-license.php';
	}

	public function activate_license(): void {
		$this->guard();

		$key    = isset( $_POST['cbc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_license_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$result = License::connect( $key );

		if ( is_wp_error( $result ) ) {
			License::remember_posted_key( $key );
			wp_safe_redirect( License::page_url( array( 'cbc_error' => $result->get_error_code() ) ) );
			exit;
		}

		wp_safe_redirect( License::page_url( array( 'cbc_activated' => '1' ) ) );
		exit;
	}

	public function deactivate_license(): void {
		$this->guard();

		License::disconnect();

		wp_safe_redirect( License::page_url() );
		exit;
	}

	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );
	}
}
