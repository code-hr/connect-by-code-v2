<?php
/**
 * Admin menu, assets and page rendering.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Suppliers\Supplier_Registry;
use ConnectByCode\Suppliers\Supplier_Repository;

defined( 'ABSPATH' ) || exit;

class Admin {

	private const CAPABILITY = 'manage_options';

	/**
	 * Hook suffix of the wizard screen, captured on registration rather than
	 * hardcoded, since WordPress derives it from the parent menu title.
	 */
	private string $wizard_hook = '';

	private Supplier_Registry $registry;

	private Supplier_Repository $repository;

	public function __construct( Supplier_Registry $registry, Supplier_Repository $repository ) {
		$this->registry   = $registry;
		$this->repository = $repository;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		( new Wizard_Controller( $this->registry, $this->repository ) )->register();
	}

	public function register_menu(): void {
		add_menu_page(
			'Connect by CODE',
			'Connect by CODE',
			self::CAPABILITY,
			'connect-by-code',
			array( $this, 'render_overview' ),
			'dashicons-update',
			57
		);

		$pages = array(
			'connect-by-code'              => array( 'Pregled', 'Pregled', 'render_overview' ),
			'connect-by-code-add-supplier' => array( 'Novi dobavljač', 'Novi dobavljač', 'render_add_supplier' ),
			'connect-by-code-suppliers'    => array( 'Dobavljači', 'Dobavljači', 'render_suppliers' ),
			'connect-by-code-mappings'     => array( 'Mapiranja', 'Mapiranja', 'render_mappings' ),
			'connect-by-code-pricing'      => array( 'Cijene i pravila', 'Cijene i pravila', 'render_pricing' ),
			'connect-by-code-sync'         => array( 'Sinkronizacija', 'Sinkronizacija', 'render_sync' ),
			'connect-by-code-logs'         => array( 'Logovi', 'Logovi', 'render_logs' ),
			'connect-by-code-license'      => array( 'Licenca', 'Licenca', 'render_license' ),
			'connect-by-code-settings'     => array( 'Postavke', 'Postavke', 'render_settings' ),
		);

		foreach ( $pages as $slug => $page ) {
			$hook = add_submenu_page(
				'connect-by-code',
				$page[0],
				$page[1],
				self::CAPABILITY,
				$slug,
				array( $this, $page[2] )
			);

			if ( 'connect-by-code-add-supplier' === $slug && is_string( $hook ) ) {
				$this->wizard_hook = $hook;
			}
		}
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'connect-by-code' ) ) {
			return;
		}

		wp_enqueue_style( 'cbc-admin', CBC_URL . 'assets/css/admin.css', array(), CBC_VERSION );

		if ( $this->wizard_hook !== $hook ) {
			return;
		}

		wp_enqueue_script( 'cbc-wizard', CBC_URL . 'assets/js/wizard.js', array(), CBC_VERSION, true );

		wp_localize_script(
			'cbc-wizard',
			'cbcWizard',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( Wizard_Controller::NONCE ),
				'testing'       => __( 'Testiram vezu…', 'connect-by-code' ),
				'testLabel'     => __( 'Testiraj vezu', 'connect-by-code' ),
				'missingStep1'  => __( 'Odaberite jednog dobavljača prije nastavka.', 'connect-by-code' ),
				'missingFields' => __( 'Popunite sva obavezna polja.', 'connect-by-code' ),
				'genericError'  => __( 'Test veze nije uspio. Pokušajte ponovno.', 'connect-by-code' ),
			)
		);
	}

	// -----------------------------------------------------------------------
	// Page callbacks
	// -----------------------------------------------------------------------

	public function render_overview(): void {
		$cbc_registry   = $this->registry;
		$cbc_repository = $this->repository;

		include CBC_PATH . 'templates/page-overview.php';
	}

	public function render_suppliers(): void {
		$cbc_registry   = $this->registry;
		$cbc_repository = $this->repository;

		include CBC_PATH . 'templates/page-suppliers.php';
	}

	public function render_add_supplier(): void {
		$cbc_registry = $this->registry;

		include CBC_PATH . 'templates/page-add-supplier.php';
	}

	public function render_mappings(): void {
		include CBC_PATH . 'templates/page-mappings.php';
	}

	public function render_pricing(): void {
		include CBC_PATH . 'templates/page-pricing.php';
	}

	public function render_sync(): void {
		include CBC_PATH . 'templates/page-sync.php';
	}

	public function render_logs(): void {
		include CBC_PATH . 'templates/page-logs.php';
	}

	public function render_license(): void {
		include CBC_PATH . 'templates/page-license.php';
	}

	public function render_settings(): void {
		include CBC_PATH . 'templates/page-settings.php';
	}
}
