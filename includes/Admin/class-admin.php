<?php
/**
 * Admin menu, assets and page rendering.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\License\License_Service;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Suppliers\Supplier_Registry;
use ConnectByCode\Suppliers\Supplier_Repository;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Sync\Runner;
use ConnectByCode\Sync\Scheduler;

defined( 'ABSPATH' ) || exit;

class Admin {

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
		add_action( 'admin_init', array( $this, 'lock_without_license' ) );
		add_action( 'admin_init', array( Plugin_Settings::class, 'sync_menu_cap' ) );
		add_action( 'admin_head', array( $this, 'hide_supplier_submenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_cbc_clear_logs', array( $this, 'clear_logs' ) );
		add_action( 'admin_post_cbc_save_plugin_settings', array( $this, 'save_plugin_settings' ) );
		add_action( 'admin_post_cbc_save_sync_schedules', array( $this, 'save_sync_schedules' ) );
		add_action( 'admin_post_cbc_clear_all_catalogs', array( $this, 'clear_all_catalogs' ) );
		add_action( 'admin_post_cbc_license_activate', array( $this, 'activate_license' ) );
		add_action( 'admin_post_cbc_license_renew', array( $this, 'renew_license' ) );
		add_action( 'admin_post_cbc_license_deactivate', array( $this, 'deactivate_license' ) );
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_hub_redirect' ) );
		add_filter( 'submenu_file', array( $this, 'highlight_suppliers_menu' ) );
		add_filter( 'parent_file', array( $this, 'highlight_suppliers_parent' ) );

		Product_List::register();

		( new Wizard_Controller( $this->registry, $this->repository ) )->register();
	}

	public function lock_without_license(): void {
		if ( License_Service::is_active() ) {
			return;
		}

		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		if ( ! str_starts_with( $action, 'cbc_' ) ) {
			return;
		}

		if ( in_array( $action, array( 'cbc_license_activate', 'cbc_license_renew', 'cbc_license_deactivate' ), true ) ) {
			return;
		}

		$message = License_Service::lock_message();

		if ( wp_doing_ajax() ) {
			wp_send_json_error( array( 'message' => $message ), 403 );
		}

		wp_safe_redirect( License_Service::page_url() );
		exit;
	}

	public function register_menu(): void {
		$cap = Plugin_Settings::capability();

		add_menu_page(
			'Connect by CODE',
			'Connect by CODE',
			$cap,
			'connect-by-code',
			array( $this, 'render_overview' ),
			'dashicons-update',
			57
		);

		$pages = array(
			'connect-by-code'              => array( 'Pregled', 'Pregled', 'render_overview' ),
			'connect-by-code-add-supplier' => array( 'Novi dobavljač', 'Novi dobavljač', 'render_add_supplier' ),
			'connect-by-code-suppliers'    => array( 'Dobavljači', 'Dobavljači', 'render_suppliers' ),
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
				$cap,
				$slug,
				array( $this, $page[2] )
			);

			if ( 'connect-by-code-add-supplier' === $slug && is_string( $hook ) ) {
				$this->wizard_hook = $hook;
			}
		}

		add_submenu_page(
			'connect-by-code',
			__( 'Dobavljač', 'connect-by-code' ),
			__( 'Dobavljač', 'connect-by-code' ),
			$cap,
			'connect-by-code-supplier',
			array( $this, 'render_supplier' )
		);
	}

	/**
	 * Hide the detail screen from the sidebar without remove_submenu_page —
	 * that unregisters the parent and WordPress then denies access.
	 */
	public function hide_supplier_submenu(): void {
		echo '<style>#toplevel_page_connect-by-code .wp-submenu a[href="admin.php?page=connect-by-code-supplier"]{display:none!important}</style>';
	}

	/**
	 * Keep Dobavljači highlighted while viewing a single supplier.
	 *
	 * @param string|null $submenu_file
	 * @return string|null
	 */
	public function highlight_suppliers_menu( $submenu_file ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'connect-by-code-supplier' === $page ) {
			return 'connect-by-code-suppliers';
		}

		return $submenu_file;
	}

	/**
	 * @param string $parent_file
	 */
	public function highlight_suppliers_parent( $parent_file ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'connect-by-code-supplier' === $page ) {
			return 'connect-by-code';
		}

		return $parent_file;
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'connect-by-code' ) ) {
			return;
		}

		wp_enqueue_style( 'cbc-admin', CBC_URL . 'assets/css/admin.css', array(), CBC_VERSION );
		wp_enqueue_script( 'cbc-admin', CBC_URL . 'assets/js/admin.js', array(), CBC_VERSION, true );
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

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		$localize = array(
			'ajaxUrl'               => admin_url( 'admin-ajax.php' ),
			'nonce'                 => wp_create_nonce( Wizard_Controller::NONCE ),
			'testing'               => __( 'Testiram vezu…', 'connect-by-code' ),
			'testLabel'             => __( 'Testiraj vezu', 'connect-by-code' ),
			'missingFields'         => __( 'Popunite sva obavezna polja.', 'connect-by-code' ),
			'missingRequiredFields' => __( 'Mapirajte obavezna polja: %s.', 'connect-by-code' ),
			'requiredWoo'           => array_keys( Wizard_Controller::required_woo_fields() ),
			'requiredWooLabels'     => Wizard_Controller::required_woo_fields(),
			'genericError'          => __( 'Test veze nije uspio. Pokušajte ponovno.', 'connect-by-code' ),
			'phases'        => array(
				'connecting'  => __( 'Provjeravam pristupne podatke…', 'connect-by-code' ),
				'downloading' => __( 'Preuzimam katalog s dobavljača…', 'connect-by-code' ),
				'reusing'     => __( 'Učitavam katalog…', 'connect-by-code' ),
				'indexing'    => __( 'Obrađujem katalog — kategorije i polja…', 'connect-by-code' ),
				'preparing'   => __( 'Pripremam proizvode za uvoz…', 'connect-by-code' ),
				'queued'      => __( 'Čekam red za sinkronizaciju…', 'connect-by-code' ),
				'running'     => __( 'Upisujem proizvode u trgovinu…', 'connect-by-code' ),
				'done'        => __( 'Katalog je spreman.', 'connect-by-code' ),
			),
		);

		if ( 'connect-by-code-supplier' === $page && 'connection' === $tab ) {
			wp_enqueue_script( 'cbc-connection', CBC_URL . 'assets/js/supplier-connection.js', array(), CBC_VERSION, true );
			wp_localize_script( 'cbc-connection', 'cbcConnection', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'categories' === $tab ) {
			wp_enqueue_script( 'cbc-categories', CBC_URL . 'assets/js/supplier-categories.js', array( 'cbc-admin' ), CBC_VERSION, true );
			wp_localize_script( 'cbc-categories', 'cbcCategories', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'fields' === $tab ) {
			wp_enqueue_script( 'cbc-fields', CBC_URL . 'assets/js/supplier-fields.js', array( 'cbc-admin' ), CBC_VERSION, true );
			$localize['msanQuota'] = __( 'Osvježiti uzorak proizvoda s MSAN-a?', 'connect-by-code' );
			wp_localize_script( 'cbc-fields', 'cbcFields', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'brands' === $tab ) {
			$localize['supplierId'] = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
			wp_enqueue_script( 'cbc-brands', CBC_URL . 'assets/js/supplier-brands.js', array(), CBC_VERSION, true );
			wp_localize_script( 'cbc-brands', 'cbcBrands', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'articles' === $tab ) {
			$localize['supplierId'] = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
			wp_enqueue_script( 'cbc-articles', CBC_URL . 'assets/js/supplier-articles.js', array(), CBC_VERSION, true );
			wp_localize_script( 'cbc-articles', 'cbcArticles', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'pricing' === $tab ) {
			wp_enqueue_script( 'cbc-pricing', CBC_URL . 'assets/js/supplier-pricing.js', array( 'cbc-admin' ), CBC_VERSION, true );
			return;
		}

		if ( in_array( $page, array( 'connect-by-code', 'connect-by-code-suppliers', 'connect-by-code-sync' ), true ) ) {
			$table_localize                 = $localize;
			$table_localize['genericError'] = __( 'Uvoz nije uspio.', 'connect-by-code' );
			$table_localize['hasAs']        = Scheduler::available();
			$table_localize['catalogBusy']  = __( 'Sinkronizacija kataloga je u tijeku.', 'connect-by-code' );
			$table_localize['pricesBusy']   = __( 'Sinkronizacija cijena je u tijeku.', 'connect-by-code' );
			$table_localize['catalogIdle']  = __( 'Sinkroniziraj katalog', 'connect-by-code' );
			$table_localize['pricesIdle']   = __( 'Sinkroniziraj cijene i zalihe', 'connect-by-code' );
			$table_localize['pricesNeedCatalog'] = Runner::catalog_first_message();
			$table_localize['noCategories']     = Runner::no_categories_message();
			wp_enqueue_script(
				'cbc-suppliers-table',
				CBC_URL . 'assets/js/suppliers-table.js',
				array( 'cbc-admin', 'cbc-confirm' ),
				CBC_VERSION,
				true
			);
			wp_localize_script( 'cbc-suppliers-table', 'cbcTableSync', $table_localize );
		}

		if ( 'connect-by-code-sync' === $page ) {
			$localize['genericError'] = __( 'Uvoz nije uspio.', 'connect-by-code' );
			wp_enqueue_script( 'cbc-sync', CBC_URL . 'assets/js/supplier-sync.js', array( 'cbc-admin' ), CBC_VERSION, true );
			wp_localize_script( 'cbc-sync', 'cbcSync', $localize );
			return;
		}

		if ( 'connect-by-code-supplier' === $page && 'settings' === $tab ) {
			wp_enqueue_script( 'cbc-settings', CBC_URL . 'assets/js/supplier-settings.js', array( 'cbc-admin' ), CBC_VERSION, true );
			return;
		}

		if ( 'connect-by-code-settings' === $page ) {
			wp_enqueue_script( 'cbc-plugin-settings', CBC_URL . 'assets/js/plugin-settings.js', array( 'cbc-admin' ), CBC_VERSION, true );
			return;
		}

		if ( 'connect-by-code-license' === $page ) {
			wp_enqueue_script( 'cbc-license', CBC_URL . 'assets/js/license.js', array( 'cbc-admin' ), CBC_VERSION, true );
			return;
		}

		if ( $this->wizard_hook !== $hook ) {
			return;
		}

		$localize['missingStep1'] = __( 'Odaberite jednog dobavljača prije nastavka.', 'connect-by-code' );
		$localize['alreadyAdded'] = __( 'Ovaj dobavljač je već dodan.', 'connect-by-code' );

		wp_enqueue_script( 'cbc-categories', CBC_URL . 'assets/js/supplier-categories.js', array( 'cbc-admin' ), CBC_VERSION, true );
		wp_localize_script( 'cbc-categories', 'cbcCategories', $localize );

		$field_localize             = $localize;
		$field_localize['msanQuota'] = __( 'Osvježiti uzorak proizvoda s MSAN-a?', 'connect-by-code' );
		wp_enqueue_script( 'cbc-fields', CBC_URL . 'assets/js/supplier-fields.js', array( 'cbc-admin' ), CBC_VERSION, true );
		wp_localize_script( 'cbc-fields', 'cbcFields', $field_localize );

		wp_enqueue_script( 'cbc-wizard', CBC_URL . 'assets/js/wizard.js', array( 'cbc-admin', 'cbc-categories', 'cbc-fields' ), CBC_VERSION, true );
		$preferred = isset( $_GET['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_GET['cbc_supplier'] ) ) : '';
		$resume    = ( new Wizard_Controller( $this->registry, $this->repository ) )->resume_for_script( $preferred );
		$wizard_localize               = $localize;
		$wizard_localize['draft']       = $resume['draft'];
		$wizard_localize['draftSteps']  = $resume['steps'];
		$wizard_localize['brandMargin'] = License_Service::allows_brand_margin() ? '1' : '0';
		wp_localize_script( 'cbc-wizard', 'cbcWizard', $wizard_localize );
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

	public function render_supplier(): void {
		$id  = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		$row = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $row ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';

		if ( 'sync' === $tab ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-sync' ) );
			exit;
		}

		if ( 'brands' === $tab && ! License_Service::allows_brand_margin() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $id ) );
			exit;
		}

		if ( 'articles' === $tab && ! License_Service::allows_article_margin() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $id ) );
			exit;
		}

		$tabs = array( 'overview', 'connection', 'categories', 'brands', 'articles', 'fields', 'pricing', 'settings' );
		$cbc_supplier_row = $row;
		$cbc_registry     = $this->registry;
		$cbc_supplier_tab = in_array( $tab, $tabs, true ) ? $tab : 'overview';
		$cbc_credentials  = array();

		if ( 'connection' === $cbc_supplier_tab ) {
			$cbc_credentials = $this->repository->credentials( (int) $row['id'] );
		}

		include CBC_PATH . 'templates/page-supplier.php';
	}

	public function render_sync(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( 'settings' === $tab ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings' ) );
			exit;
		}

		$cbc_repository = $this->repository;
		$cbc_registry   = $this->registry;

		include CBC_PATH . 'templates/page-sync.php';
	}

	public function render_add_supplier(): void {
		if ( ! License_Service::is_active() ) {
			wp_safe_redirect( License_Service::page_url() );
			exit;
		}

		$this->repository->delete_incomplete();

		if ( ! $this->repository->slot_open_for() ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'      => 'connect-by-code-suppliers',
						'cbc_error' => rawurlencode( License_Service::supplier_limit_message() ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$cbc_registry    = $this->registry;
		$cbc_taken_slugs = array();

		foreach ( $this->repository->all() as $cbc_row ) {
			$cbc_slug = (string) ( $cbc_row['slug'] ?? '' );

			if ( '' !== $cbc_slug ) {
				$cbc_taken_slugs[ $cbc_slug ] = true;
			}
		}

		include CBC_PATH . 'templates/page-add-supplier.php';
	}

	public function render_logs(): void {
		$cbc_repository = $this->repository;

		include CBC_PATH . 'templates/page-logs.php';
	}

	public function clear_logs(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		Log_Store::clear();

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-logs&cbc_cleared=1' ) );
		exit;
	}

	public function render_license(): void {
		$flash  = isset( $_GET['cbc_license'] ) ? sanitize_key( wp_unslash( $_GET['cbc_license'] ) ) : '';
		$errors = array( 'invalid', 'empty', 'expired', 'site', 'local', 'public', 'offline', 'renew' );
		$error  = in_array( $flash, $errors, true ) ? $flash : '';
		$posted = in_array( $error, array( 'invalid', 'empty', 'expired', 'site', 'local', 'public', 'offline' ), true ) ? License_Service::take_posted_key() : '';

		$cbc_license = License_Service::view(
			array(
				'force_new_key'   => isset( $_GET['cbc_new_key'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cbc_new_key'] ) ),
				'error'           => $error,
				'flash'           => 'activated' === $flash,
				'posted_key'      => $posted,
				'supplier_count'  => count( $this->repository->all() ),
			)
		);

		include CBC_PATH . 'templates/page-license.php';
	}

	public function activate_license(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		$key    = isset( $_POST['cbc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_license_key'] ) ) : '';
		$result = License_Service::activate( $key );

		if ( is_wp_error( $result ) ) {
			License_Service::remember_posted_key( $key );

		$codes = array(
			'cbc_license_empty'   => 'empty',
			'cbc_license_expired' => 'expired',
			'cbc_license_site'    => 'site',
			'cbc_license_local'   => 'local',
			'cbc_license_public'  => 'public',
			'cbc_license_offline' => 'offline',
		);

			$args = array(
				'cbc_license' => $codes[ $result->get_error_code() ] ?? 'invalid',
			);

			if ( License_Service::has_license() ) {
				$args['cbc_new_key'] = '1';
			}

			wp_safe_redirect( License_Service::page_url( $args ) );
			exit;
		}

		wp_safe_redirect( License_Service::page_url( array( 'cbc_license' => 'activated' ) ) );
		exit;
	}

	/**
	 * @param array<int, string> $hosts
	 * @return array<int, string>
	 */
	public function allow_hub_redirect( array $hosts ): array {
		$host = wp_parse_url( License_Service::hub_url( '/' ), PHP_URL_HOST );

		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}

		return $hosts;
	}

	public function renew_license(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		wp_safe_redirect( License_Service::account_url() );
		exit;
	}

	public function deactivate_license(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		License_Service::deactivate();

		wp_safe_redirect( License_Service::page_url() );
		exit;
	}

	public function render_settings(): void {
		include CBC_PATH . 'templates/page-settings.php';
	}

	public function save_plugin_settings(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		$tab = isset( $_POST['cbc_settings_tab'] ) ? sanitize_key( wp_unslash( $_POST['cbc_settings_tab'] ) ) : Plugin_Settings::TAB_GENERAL;

		if ( ! in_array( $tab, array( Plugin_Settings::TAB_GENERAL, Plugin_Settings::TAB_DEFAULTS, Plugin_Settings::TAB_SYNC ), true ) ) {
			$tab = Plugin_Settings::TAB_GENERAL;
		}

		Plugin_Settings::save_tab( $tab, wp_unslash( $_POST ) );

		if ( Plugin_Settings::TAB_SYNC === $tab || Plugin_Settings::TAB_DEFAULTS === $tab ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings&cbc_policy=1' ) );
			exit;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings&cbc_saved=1' ) );
		exit;
	}

	public function save_sync_schedules(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		$posted = isset( $_POST['cbc_interval'] ) && is_array( $_POST['cbc_interval'] )
			? wp_unslash( $_POST['cbc_interval'] )
			: array();

		foreach ( $this->repository->all() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id < 1 || ! isset( $posted[ $id ] ) || ! is_array( $posted[ $id ] ) ) {
				continue;
			}

			$chunk    = $posted[ $id ];
			$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();
			$settings['sync_catalog'] = Wizard_Controller::sanitize_sync_interval(
				(string) ( $chunk['catalog'] ?? ( $settings['sync_catalog'] ?? '1d' ) ),
				'catalog'
			);
			$settings['sync_prices'] = Wizard_Controller::sanitize_sync_interval(
				(string) ( $chunk['prices'] ?? ( $settings['sync_prices'] ?? '2h' ) ),
				'prices'
			);

			$saved = $this->repository->save(
				array(
					'id'           => $id,
					'slug'         => sanitize_key( (string) ( $row['slug'] ?? '' ) ),
					'name'         => (string) ( $row['name'] ?? '' ),
					'credentials'  => $this->repository->credentials( $id ),
					'status'       => (string) ( $row['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
					'last_error'   => (string) ( $row['last_error'] ?? '' ),
					'catalog_meta' => is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array(),
					'settings'     => $settings,
				)
			);

			if ( ! is_wp_error( $saved ) ) {
				Scheduler::sync_supplier( $id );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-sync&cbc_schedules=1' ) );
		exit;
	}

	public function clear_all_catalogs(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( Wizard_Controller::NONCE, 'cbc_nonce' );

		foreach ( $this->repository->all() as $row ) {
			$id   = (int) ( $row['id'] ?? 0 );
			$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
			$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();

			Catalog_Store::purge_slug( $slug, $meta );

			$this->repository->save(
				array(
					'id'           => $id,
					'slug'         => $slug,
					'name'         => (string) ( $row['name'] ?? $slug ),
					'credentials'  => $this->repository->credentials( $id ),
					'status'       => (string) ( $row['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
					'last_error'   => (string) ( $row['last_error'] ?? '' ),
					'catalog_meta' => array(
						'selections' => is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array(),
					),
					'settings'     => is_array( $row['settings'] ?? null ) ? $row['settings'] : array(),
				)
			);

			Log_Store::write(
				array(
					'supplier_id'   => $id,
					'supplier_slug' => $slug,
					'supplier_name' => (string) ( $row['name'] ?? $slug ),
					'event'         => 'catalog.cleared',
					'message'       => sprintf(
						/* translators: %s: supplier name */
						__( 'Preuzeti katalog za %s je obrisan.', 'connect-by-code' ),
						(string) ( $row['name'] ?? $slug )
					),
				)
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings&cbc_cleared=1' ) );
		exit;
	}
}
