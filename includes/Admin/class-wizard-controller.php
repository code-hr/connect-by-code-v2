<?php
/**
 * Connection testing and supplier saving.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Suppliers\Supplier_Registry;
use ConnectByCode\Suppliers\Supplier_Repository;

defined( 'ABSPATH' ) || exit;

class Wizard_Controller {

	public const NONCE     = 'cbc_wizard';
	public const CAPABILITY = 'manage_options';

	private Supplier_Registry $registry;

	private Supplier_Repository $repository;

	public function __construct( Supplier_Registry $registry, Supplier_Repository $repository ) {
		$this->registry   = $registry;
		$this->repository = $repository;
	}

	public function register(): void {
		add_action( 'wp_ajax_cbc_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'admin_post_cbc_save_supplier', array( $this, 'save_supplier' ) );
	}

	/**
	 * Test the credentials without storing anything.
	 */
	public function ajax_test_connection(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$slug     = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : '';
		$supplier = $this->registry->get( $slug );

		if ( ! $supplier ) {
			wp_send_json_error( array( 'message' => __( 'Odaberi dobavljača.', 'connect-by-code' ) ), 400 );
		}

		$credentials = $this->collect_credentials( $slug );
		$prepared    = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
		}

		$result = $supplier->test_connection( $prepared );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s: supplier name */
					__( 'Veza s %s je uspješno uspostavljena.', 'connect-by-code' ),
					$supplier->label()
				),
			)
		);
	}

	/**
	 * Validate, test and persist the supplier, then send the user to the list.
	 */
	public function save_supplier(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$slug     = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$supplier = $this->registry->get( $slug );

		if ( ! $supplier ) {
			$this->redirect_back( $slug, __( 'Odaberi dobavljača.', 'connect-by-code' ) );
		}

		$credentials = $this->collect_credentials( $slug );
		$prepared    = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->redirect_back( $slug, $prepared->get_error_message() );
		}

		// Re-test on save so a broken connection never reaches the database.
		$result = $supplier->test_connection( $prepared );

		if ( is_wp_error( $result ) ) {
			$this->redirect_back( $slug, $result->get_error_message() );
		}

		$existing = $this->repository->find_by_slug( $slug );

		$saved = $this->repository->save(
			array(
				'id'             => $existing['id'] ?? 0,
				'slug'           => $slug,
				'name'           => $supplier->label(),
				'credentials'    => $prepared,
				'status'         => Supplier_Repository::STATUS_CONNECTED,
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_back( $slug, $saved->get_error_message() );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => 'connect-by-code-suppliers',
					'cbc_saved' => $slug,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Read credentials for one supplier, turning uploads into base64 so they
	 * travel with the rest of the payload.
	 *
	 * @return array<string, mixed>
	 */
	private function collect_credentials( string $slug ): array {
		$raw = array();

		if ( isset( $_POST['credentials'][ $slug ] ) && is_array( $_POST['credentials'][ $slug ] ) ) {
			// Values are supplier secrets, so they keep their original characters.
			$raw = wp_unslash( $_POST['credentials'][ $slug ] );
		}

		$credentials = array();

		foreach ( $raw as $key => $value ) {
			if ( is_array( $value ) ) {
				continue;
			}

			$credentials[ sanitize_key( (string) $key ) ] = (string) $value;
		}

		foreach ( $this->uploaded_files( $slug ) as $field => $contents ) {
			$credentials[ $field ] = $contents;
		}

		return $credentials;
	}

	/**
	 * Base64 contents of any file inputs posted for this supplier.
	 *
	 * @return array<string, string>
	 */
	private function uploaded_files( string $slug ): array {
		if ( empty( $_FILES['credentials'] ) || ! isset( $_FILES['credentials']['name'][ $slug ] ) ) {
			return array();
		}

		$files = array();
		$names = (array) $_FILES['credentials']['name'][ $slug ];

		foreach ( array_keys( $names ) as $field ) {
			$field = sanitize_key( (string) $field );
			$error = (int) ( $_FILES['credentials']['error'][ $slug ][ $field ] ?? UPLOAD_ERR_NO_FILE );
			$tmp   = (string) ( $_FILES['credentials']['tmp_name'][ $slug ][ $field ] ?? '' );

			if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
				continue;
			}

			$contents = file_get_contents( $tmp );

			if ( false === $contents || '' === $contents ) {
				continue;
			}

			$files[ $field ] = base64_encode( $contents );
		}

		return $files;
	}

	/**
	 * Send the user back to the wizard with the error shown on step 2.
	 */
	private function redirect_back( string $slug, string $message ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'connect-by-code-add-supplier',
					'cbc_supplier' => $slug,
					'cbc_error'    => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
