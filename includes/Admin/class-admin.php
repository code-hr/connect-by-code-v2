<?php
/**
 * Admin menu, assets, page rendering and form actions.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Import\Held;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Prior;
use ConnectByCode\Import\Restock;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Migration\V1_Hub;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Custom;
use ConnectByCode\Suppliers\Schedule;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Suppliers\Suppliers;

defined( 'ABSPATH' ) || exit;

class Admin {

	public const CAPABILITY = Settings::CAPABILITY;

	/** License, plugin access and data erasure: WordPress administrators only, never the delegated role. */
	public const ADMIN = 'manage_options';

	/** Settings only ADMIN may change. A delegated user's form keeps the stored values. */
	private const ADMIN_SETTINGS = array( 'role', 'erase' );

	public const NONCE = 'cbc_admin';

	/** @var array<string, array{0: string, 1: string}> Slug => menu label, template. */
	private const PAGES = array(
		'connect-by-code'              => array( 'Pregled', 'page-overview' ),
		'connect-by-code-add-supplier' => array( 'Novi dobavljač', 'page-add-supplier' ),
		'connect-by-code-suppliers'    => array( 'Dobavljači', 'page-suppliers' ),
		'connect-by-code-sync'         => array( 'Sinkronizacija', 'page-sync' ),
		'connect-by-code-logs'         => array( 'Logovi', 'page-logs' ),
		'connect-by-code-settings'     => array( 'Postavke', 'page-settings' ),
		'connect-by-code-license'      => array( 'Licenca', 'page-license' ),
	);

	private const LICENSE_PAGE = 'connect-by-code-license';

	/** Error codes the license page can show after a redirect. */
	private const LICENSE_ERRORS = array( 'empty', 'invalid', 'expired', 'suspended', 'blocked', 'revoked', 'site', 'local', 'public', 'offline', 'admin' );

	/** Settings posted as cbc_{key}, by how they are read. */
	private const CHOICES = array( 'role', 'product_status', 'on_request_status', 'out_of_stock', 'missing', 'excluded', 'paused', 'rounding', 'ean_rule', 'prior' );
	private const TOGGLES = array( 'create_new', 'skip_no_stock', 'import_on_request', 'skip_no_image', 'notify', 'erase' );
	private const TEXTS   = array( 'notify_email' );
	private const AMOUNTS = array( 'margin', 'min_profit', 'vat' );
	private const PERIODS = array( 'catalog_every', 'offers_every' );

	/** Seconds a page waits for the server's latest events. */
	private const PULL_TIMEOUT = 5;

	/** Rules that decide which products the shop shows; a change syncs the current choice. */
	private const RULES = array( 'create_new', 'skip_no_stock', 'import_on_request', 'skip_no_image', 'out_of_stock', 'missing', 'excluded' );

	/** Rules that only rewrite stock on products already in the shop. */
	private const STOCK_RULES = array( 'on_request_status' );

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'route_license' ), 9 );
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'route_supplier' ) );
		add_action( 'admin_head', array( $this, 'hide_pages' ) );
		add_filter( 'parent_file', array( $this, 'supplier_parent' ) );
		add_filter( 'submenu_file', array( $this, 'supplier_submenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_cbc_license_activate', array( $this, 'activate_license' ) );
		add_action( 'admin_post_cbc_license_deactivate', array( $this, 'deactivate_license' ) );
		add_action( 'admin_post_cbc_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_cbc_purge_prior', array( $this, 'purge_prior' ) );
		add_action( 'admin_post_cbc_v1_pass', array( $this, 'pass_move' ) );
		add_action( 'admin_post_cbc_v1_undo', array( $this, 'undo_move' ) );
		add_action( 'admin_post_cbc_v1_restart', array( $this, 'restart_move' ) );
		add_action( 'admin_post_cbc_save_schedule', array( $this, 'save_schedule' ) );
		add_action( 'admin_post_cbc_test_mail', array( $this, 'test_mail' ) );
		add_action( 'admin_post_cbc_supplier_pause', array( $this, 'pause_supplier' ) );
		add_action( 'admin_post_cbc_supplier_delete', array( $this, 'delete_supplier' ) );
		add_action( 'admin_post_cbc_connection_release', array( $this, 'release_connection' ) );
		add_action( 'admin_post_cbc_connection_retry', array( $this, 'retry_connection' ) );
		add_action( 'admin_post_cbc_catalog_accept', array( $this, 'accept_catalog' ) );
		add_action( 'admin_post_cbc_first_sync_accept', array( $this, 'accept_first_sync' ) );
		add_action( 'admin_post_cbc_suppliers_pause', array( $this, 'pause_suppliers' ) );
		add_action( 'admin_post_cbc_suppliers_delete', array( $this, 'delete_suppliers' ) );
		add_action( 'admin_post_cbc_keep_suppliers', array( $this, 'keep_suppliers' ) );
		add_action( 'admin_post_cbc_clear_logs', array( $this, 'clear_logs' ) );
		add_action( 'wp_ajax_cbc_slots_seen', array( $this, 'slots_seen' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );

		( new Wizard() )->register();
		Product_Lock::register();
		( new Imports() )->register();
		( new Product_List() )->register();
	}

	public function register_menu(): void {
		add_menu_page(
			'Connect by CODE.',
			'Connect by CODE.',
			self::CAPABILITY,
			'connect-by-code',
			array( $this, 'render' ),
			'dashicons-update',
			57
		);

		$locked = ! License::has_license();

		foreach ( self::PAGES as $slug => $page ) {
			if ( $locked && self::LICENSE_PAGE !== $slug ) {
				continue;
			}

			add_submenu_page( 'connect-by-code', $page[0], $page[0], self::CAPABILITY, $slug, array( $this, 'render' ) );
		}

		if ( ! $locked ) {
			add_submenu_page( 'connect-by-code', 'Dobavljač', 'Dobavljač', self::CAPABILITY, Supplier_Page::PAGE, array( $this, 'render' ) );
		}
	}

	/**
	 * Without a license key only the license page opens. Runs before WordPress checks access to the page.
	 */
	public function route_license(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which page to show.

		if ( self::LICENSE_PAGE === $page || ( ! isset( self::PAGES[ $page ] ) && Supplier_Page::PAGE !== $page ) || License::has_license() ) {
			return;
		}

		wp_safe_redirect( License::page_url() );
		exit;
	}

	/**
	 * The wizard only adds suppliers: a saved one opens on its own page, and an unknown one goes back to the list.
	 */
	public function route_supplier(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only picks which page to show.
		$page     = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$supplier = isset( $_GET['supplier'] ) ? sanitize_key( wp_unslash( $_GET['supplier'] ) ) : '';
		// phpcs:enable

		if ( Wizard::PAGE === $page && '' !== $supplier && null !== Sources::get( $supplier ) ) {
			wp_safe_redirect( Supplier_Page::url( $supplier, 'categories' ) );
			exit;
		}

		if ( Supplier_Page::PAGE === $page && '' === Supplier_Page::supplier() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}
	}

	/**
	 * The supplier page stays registered so WordPress allows it; only its menu entry is hidden.
	 * Without a license WordPress still lists the top-level page first, and that entry only leads to Licenca.
	 */
	public function hide_pages(): void {
		$slug = License::has_license() ? Supplier_Page::PAGE : 'connect-by-code';

		echo '<style>#toplevel_page_connect-by-code .wp-submenu a[href="admin.php?page=' . esc_attr( $slug ) . '"]{display:none!important}</style>';
	}

	public function supplier_parent( $file ) {
		return $this->on_supplier_page() ? 'connect-by-code' : $file;
	}

	public function supplier_submenu( $file ) {
		return $this->on_supplier_page() ? 'connect-by-code-suppliers' : $file;
	}

	private function on_supplier_page(): bool {
		return isset( $_GET['page'] ) && Supplier_Page::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- menu highlight only.
	}

	/**
	 * The plugin version with the file's time: a newly compiled or changed asset is never served from the browser cache.
	 */
	private static function asset_version( string $file ): string {
		$path = CBC_PATH . $file;

		return CBC_VERSION . ( is_file( $path ) ? '.' . filemtime( $path ) : '' );
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'connect-by-code' ) ) {
			return;
		}

		wp_enqueue_style( 'cbc-admin', CBC_URL . 'assets/css/admin.css', array(), self::asset_version( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'cbc-admin', CBC_URL . 'assets/js/admin.js', array(), self::asset_version( 'assets/js/admin.js' ), true );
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

		$supplier_page = str_ends_with( $hook, Supplier_Page::PAGE );

		if ( str_ends_with( $hook, Wizard::PAGE ) || $supplier_page ) {
			$data = Wizard::script_data();

			if ( $supplier_page ) {
				$source       = Sources::get( Supplier_Page::supplier() );
				$data['tabs'] = array(
					'tab'   => Supplier_Page::tab(),
					'label' => null !== $source ? (string) $source['label'] : '',
				);
			}

			wp_enqueue_script( 'cbc-wizard', CBC_URL . 'assets/js/wizard.js', array( 'cbc-confirm' ), self::asset_version( 'assets/js/wizard.js' ), true );
			wp_localize_script( 'cbc-wizard', 'cbcWizard', $data );
		}

		if ( 'toplevel_page_connect-by-code' === $hook || str_ends_with( $hook, 'connect-by-code-suppliers' ) || str_ends_with( $hook, 'connect-by-code-sync' ) || $supplier_page ) {
			wp_enqueue_script( 'cbc-import', CBC_URL . 'assets/js/import.js', array(), CBC_VERSION, true );
			wp_localize_script( 'cbc-import', 'cbcImport', Imports::script_data() );
		}

		if ( str_ends_with( $hook, 'connect-by-code-settings' ) || str_ends_with( $hook, 'connect-by-code-sync' ) || str_ends_with( $hook, Wizard::PAGE ) || $supplier_page ) {
			wp_enqueue_script( 'cbc-settings', CBC_URL . 'assets/js/settings.js', array( 'cbc-admin' ), CBC_VERSION, true );
		}
	}

	public function render(): void {
		$page     = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$template = Supplier_Page::PAGE === $page ? 'page-supplier' : ( self::PAGES[ $page ][1] ?? self::PAGES['connect-by-code'][1] );

		if ( 'page-supplier' === $template ) {
			License::refresh();

			$cbc_supplier_id  = Supplier_Page::supplier();
			$cbc_supplier_tab = Supplier_Page::tab();
			$cbc_source       = (array) Sources::get( $cbc_supplier_id );
			$cbc_hub_supplier = License::is_active() ? Suppliers::ready( $cbc_supplier_id ) : null;

			if ( null === $cbc_hub_supplier && License::is_active() && Custom::is( $cbc_supplier_id ) && null !== Sources::get( $cbc_supplier_id ) ) {
				$cbc_hub_supplier = Custom::describe( $cbc_supplier_id );
				$cbc_hub_supplier['label'] = (string) $cbc_source['label'];
			}
			$cbc_suppliers    = null !== $cbc_hub_supplier ? array( $cbc_hub_supplier ) : array();
			$cbc_rows         = array_values(
				array_filter(
					Imports::rows(),
					static fn ( array $row ): bool => $row['id'] === $cbc_supplier_id
				)
			);

			foreach ( $cbc_rows as $cbc_index => $cbc_row ) {
				$cbc_rows[ $cbc_index ]['schedule'] = Schedule::get( $cbc_row['id'] );
			}
		}

		if ( 'page-overview' === $template ) {
			License::refresh();
			Log::pull( self::PULL_TIMEOUT );

			$cbc_hub     = Hub_Client::health();
			$cbc_license = License::view();
		}

		if ( 'page-logs' === $template ) {
			Log::pull( self::PULL_TIMEOUT );
		}

		if ( 'page-add-supplier' === $template ) {
			License::refresh();

			$cbc_suppliers = License::is_active() ? Suppliers::all() : array();
		}

		if ( 'page-license' === $template ) {
			License::refresh( true );

			$flash = isset( $_GET['cbc_license'] ) ? sanitize_key( wp_unslash( $_GET['cbc_license'] ) ) : '';
			$error = in_array( $flash, self::LICENSE_ERRORS, true ) ? $flash : '';

			$cbc_license = License::view(
				array(
					'error'         => $error,
					'posted_key'    => '' !== $error ? License::take_posted_key() : '',
					'force_new_key' => isset( $_GET['cbc_new_key'] ),
					'flash'         => 'activated' === $flash,
				)
			);
		}

		if ( 'page-sync' === $template ) {
			$cbc_rows = Imports::rows();

			foreach ( $cbc_rows as $cbc_index => $cbc_row ) {
				$cbc_rows[ $cbc_index ]['schedule'] = Schedule::get( $cbc_row['id'] );
			}
		}

		include CBC_PATH . 'templates/' . $template . '.php';
	}

	public function save_settings(): void {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$changes = array();

		foreach ( self::CHOICES as $key ) {
			if ( isset( $_POST[ 'cbc_' . $key ] ) ) {
				$changes[ $key ] = sanitize_text_field( wp_unslash( $_POST[ 'cbc_' . $key ] ) );
			}
		}

		foreach ( self::TOGGLES as $key ) {
			if ( isset( $_POST[ 'cbc_' . $key ] ) ) {
				$changes[ $key ] = '1' === $_POST[ 'cbc_' . $key ];
			}
		}

		foreach ( array_merge( self::AMOUNTS, self::TEXTS ) as $key ) {
			if ( isset( $_POST[ 'cbc_' . $key ] ) ) {
				$changes[ $key ] = sanitize_text_field( wp_unslash( $_POST[ 'cbc_' . $key ] ) );
			}
		}

		foreach ( self::PERIODS as $key ) {
			if ( isset( $_POST[ 'cbc_' . $key ] ) ) {
				$changes[ $key ] = absint( $_POST[ 'cbc_' . $key ] );
			}
		}
		// phpcs:enable

		if ( ! current_user_can( self::ADMIN ) ) {
			$changes = array_diff_key( $changes, array_flip( self::ADMIN_SETTINGS ) );
		}

		$before       = array_intersect_key( Settings::get(), array_flip( self::RULES ) );
		$stock_before = array_intersect_key( Settings::get(), array_flip( self::STOCK_RULES ) );
		$erase        = Settings::get()['erase'];
		$prior        = (string) Settings::get()['prior'];
		$prices       = Settings::save( $changes );
		Held::announce();
		$rules        = array_intersect_key( Settings::get(), array_flip( self::RULES ) ) !== $before;
		$stock        = array_intersect_key( Settings::get(), array_flip( self::STOCK_RULES ) ) !== $stock_before;
		$link         = $prior !== (string) Settings::get()['prior'] && in_array( Settings::get()['prior'], array( Settings::PRIOR_PRICES, Settings::PRIOR_ADOPT ), true );
		$args         = array( 'cbc_saved' => '1' );

		if ( Settings::get()['erase'] !== $erase ) {
			$args['cbc_erase'] = $erase ? 'off' : 'on';
		}

		if ( $prices ) {
			Repricer::start();
			$args['cbc_prices'] = '1';
		}

		if ( $stock && License::is_active() ) {
			Restock::start();
			$args['cbc_stock'] = '1';
		}

		if ( ( $rules || $link ) && License::is_active() ) {
			foreach ( array_keys( Sources::all() ) as $supplier ) {
				Import::start( (string) $supplier );
			}

			if ( $rules ) {
				$args['cbc_rules'] = '1';
			}

			if ( $link ) {
				$args['cbc_prior'] = '1';
			}
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=connect-by-code-settings' ) ) );
		exit;
	}

	/**
	 * POST cbc_prior_sure: permanently deletes products the plugin never imported.
	 */
	public function purge_prior(): void {
		$this->guard();
		$this->admin_only();

		$sure = isset( $_POST['cbc_prior_sure'] ) && '1' === (string) wp_unslash( $_POST['cbc_prior_sure'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().

		if ( $sure && Prior::count() > 0 ) {
			Prior::start();
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'cbc_purge' => $sure ? '1' : 'need',
				),
				admin_url( 'admin.php?page=connect-by-code-settings' )
			)
		);
		exit;
	}

	/**
	 * The owner's fallback when the old hub is gone: the move is skipped, nothing local changes.
	 */
	public function pass_move(): void {
		$this->guard();
		$this->admin_only();

		\ConnectByCode\Migration\V1_Hub::pass();

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings' ) );
		exit;
	}

	/**
	 * The way back to V1 (within V1_Hub::undoable()): this version stops, waits until its own jobs and
	 * supplier calls are surely over, removes what the move wrote and resumes the old hub (in the background
	 * when it has to wait). Products, links, orders and stock stay.
	 */
	public function undo_move(): void {
		$this->guard();
		$this->admin_only();

		if ( V1_Hub::undoable() > 0 ) {
			V1_Hub::undo();
			V1_Hub::queue();
		}

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings' ) );
		exit;
	}

	/** After a return to V1 was undone on this version: the move starts again from the beginning. */
	public function restart_move(): void {
		$this->guard();
		$this->admin_only();

		V1_Hub::restart();
		V1_Hub::queue();

		wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-settings' ) );
		exit;
	}

	/**
	 * Sends a test notice to the saved recipients.
	 */
	public function test_mail(): void {
		$this->guard();

		wp_safe_redirect( add_query_arg( 'cbc_mail', Alerts::test() ? 'sent' : 'failed', admin_url( 'admin.php?page=connect-by-code-settings' ) ) );
		exit;
	}

	/**
	 * On Dodaci, under the plugin, while deleting it takes its data along.
	 *
	 * @param array<int|string, string> $meta
	 * @param string                    $file
	 * @return array<int|string, string>
	 */
	public function row_meta( $meta, $file ): array {
		$meta = (array) $meta;

		if ( plugin_basename( CBC_FILE ) !== $file || ! Settings::get()['erase'] ) {
			return $meta;
		}

		$meta[] = '<a href="' . esc_url( admin_url( 'admin.php?page=connect-by-code-settings#cbc-danger' ) ) . '" style="color:#d63638;">'
			. esc_html__( 'Brisanje plugina briše i sve njegove podatke', 'connect-by-code' ) . '</a>';

		return $meta;
	}

	/**
	 * POST from Logovi: empties the log table.
	 */
	public function clear_logs(): void {
		$this->guard();
		$this->admin_only();

		Log::clear();

		wp_safe_redirect( add_query_arg( 'cbc_cleared', '1', admin_url( 'admin.php?page=connect-by-code-logs' ) ) );
		exit;
	}

	/**
	 * POST cbc_schedule[supplier][catalog|offers] in seconds, sent on to the server.
	 */
	public function save_schedule(): void {
		$this->guard();

		$posted = isset( $_POST['cbc_schedule'] ) && is_array( $_POST['cbc_schedule'] ) ? wp_unslash( $_POST['cbc_schedule'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value goes through absint below.
		$failed = array();

		foreach ( Sources::all() as $supplier => $source ) {
			$row = $posted[ $supplier ] ?? null;

			if ( ! is_array( $row ) ) {
				continue;
			}

			$saved = Schedule::save( (string) $supplier, absint( $row['catalog'] ?? 0 ), absint( $row['offers'] ?? 0 ) );

			if ( is_wp_error( $saved ) ) {
				$failed[] = (string) $source['label'];
			}
		}

		$args   = array() === $failed ? array( 'cbc_saved' => '1' ) : array( 'cbc_failed' => rawurlencode( implode( ', ', $failed ) ) );
		$return = isset( $_POST['cbc_return'] ) ? sanitize_key( wp_unslash( $_POST['cbc_return'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$base   = '' !== $return && null !== Sources::get( $return ) ? Supplier_Page::url( $return ) : admin_url( 'admin.php?page=connect-by-code-sync' );

		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/**
	 * POST cbc_supplier, cbc_paused 1 or 0: the shop pauses the supplier or lets it work again.
	 */
	public function pause_supplier(): void {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$paused   = isset( $_POST['cbc_paused'] ) && '1' === $_POST['cbc_paused'];
		// phpcs:enable

		if ( null === Sources::get( $supplier ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$result = Slots::pause( $supplier, $paused );

		if ( ! is_wp_error( $result ) ) {
			Slots::seen();
		}

		wp_safe_redirect( add_query_arg( self::slots_result( $result, $paused ? 'paused' : 'resumed' ), Supplier_Page::url( $supplier, 'settings' ) ) );
		exit;
	}

	/**
	 * POST cbc_suppliers[]: pauses every selected supplier that is still working.
	 */
	public function pause_suppliers(): void {
		$this->guard();

		$paused = 0;
		$error  = null;

		foreach ( self::posted_suppliers() as $supplier ) {
			if ( null === Sources::get( $supplier ) || '' !== Slots::state( $supplier ) ) {
				continue;
			}

			$result = Slots::pause( $supplier, true );

			if ( is_wp_error( $result ) ) {
				$error = $result;
				break;
			}

			++$paused;
		}

		if ( $paused > 0 ) {
			Slots::seen();
		}

		$args = is_wp_error( $error )
			? self::slots_result( $error, '' )
			: array(
				'cbc_slots' => $paused > 0 ? 'paused' : 'paused_none',
				'cbc_count' => (string) $paused,
			);

		$this->back( $args );
	}

	/**
	 * POST cbc_suppliers[], cbc_products keep or trash: removes every selected supplier.
	 */
	public function delete_suppliers(): void {
		$this->guard();

		$trash   = isset( $_POST['cbc_products'] ) && 'trash' === $_POST['cbc_products']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$deleted = 0;
		$error   = null;

		foreach ( self::posted_suppliers() as $supplier ) {
			if ( null === Sources::get( $supplier ) ) {
				continue;
			}

			$result = Slots::remove( $supplier, $trash );

			if ( is_wp_error( $result ) ) {
				$error = $result;
				break;
			}

			++$deleted;
		}

		if ( $deleted > 0 ) {
			Slots::seen();
		}

		$args = is_wp_error( $error )
			? self::slots_result( $error, '' )
			: array(
				'cbc_slots' => 'deleted',
				'cbc_count' => (string) $deleted,
			);

		$this->back( $args );
	}

	/**
	 * @return list<string>
	 */
	private static function posted_suppliers(): array {
		$posted = isset( $_POST['cbc_suppliers'] ) && is_array( $_POST['cbc_suppliers'] ) ? wp_unslash( $_POST['cbc_suppliers'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().

		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $posted ) ) ) );
	}

	/**
	 * @param array<string, string> $args
	 */
	private function back( array $args ): void {
		$back = (string) wp_get_referer();

		wp_safe_redirect( add_query_arg( $args, remove_query_arg( array( 'cbc_slots', 'cbc_slots_error', 'cbc_label', 'cbc_count' ), '' !== $back ? $back : admin_url( 'admin.php?page=connect-by-code' ) ) ) );
		exit;
	}

	/**
	 * POST cbc_keep[]: the suppliers that keep working when the plan has fewer slots than the shop has suppliers.
	 */
	public function keep_suppliers(): void {
		$this->guard();

		$posted = isset( $_POST['cbc_keep'] ) && is_array( $_POST['cbc_keep'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['cbc_keep'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$keep   = array_values( array_intersect( array_keys( Sources::all() ), $posted ) );
		$back   = (string) wp_get_referer();
		$result = Slots::keep( $keep );

		if ( ! is_wp_error( $result ) ) {
			Slots::seen();
		}

		wp_safe_redirect( add_query_arg( self::slots_result( $result, 'kept' ), remove_query_arg( array( 'cbc_slots', 'cbc_slots_error', 'cbc_label' ), '' !== $back ? $back : admin_url( 'admin.php?page=connect-by-code-suppliers' ) ) ) );
		exit;
	}

	/**
	 * AJAX: the choice of suppliers was closed, so it stops opening on its own until the state changes.
	 */
	public function slots_seen(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		Slots::seen();

		wp_send_json_success();
	}

	/**
	 * POST cbc_supplier: drops a connection that takes a slot but was never saved as a supplier.
	 */
	public function release_connection(): void {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$label    = isset( $_POST['cbc_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_label'] ) ) : '';
		// phpcs:enable

		if ( '' === $supplier ) {
			$this->back( array() );
		}

		$result = Slots::release( $supplier );

		if ( is_wp_error( $result ) ) {
			$this->back( self::slots_result( $result, '' ) );
		}

		$this->back(
			array(
				'cbc_slots' => 'released',
				'cbc_label' => rawurlencode( $label ),
			)
		);
	}

	/**
	 * POST cbc_supplier, cbc_label: a failed connection that was never saved is checked again.
	 */
	public function retry_connection(): void {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$label    = isset( $_POST['cbc_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_label'] ) ) : '';
		// phpcs:enable

		if ( '' === $supplier ) {
			$this->back( array() );
		}

		$result = Slots::retry( $supplier );

		if ( is_wp_error( $result ) ) {
			$this->back( self::slots_result( $result, '' ) );
		}

		$this->back(
			array(
				'cbc_slots' => 'retried',
				'cbc_label' => rawurlencode( $label ),
			)
		);
	}

	/**
	 * POST cbc_supplier: the administrator confirms a held catalog drop (Store::finish()). The products the
	 * supplier no longer has go out of the catalog now and leave the shop by its rules on the next sync.
	 */
	public function accept_catalog(): void {
		if ( ! current_user_can( self::ADMIN ) ) {
			wp_die( esc_html__( 'Smanjenje kataloga potvrđuje samo administrator.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$held     = null === Sources::get( $supplier ) ? null : Store::held( $supplier );

		if ( null === $held ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		try {
			$gone = Store::accept( $held['connection'] );
		} catch ( Retry_Later $busy ) {
			wp_safe_redirect( add_query_arg( 'cbc_catalog', 'busy', Supplier_Page::url( $supplier ) ) );
			exit;
		}

		if ( null !== $gone ) {
			Events::add(
				$held['connection'],
				'catalog.accepted',
				sprintf(
					/* translators: %s: number of products */
					__( 'Smanjenje kataloga potvrđeno: iz kataloga je izašlo %s artikala.', 'connect-by-code' ),
					number_format_i18n( $gone )
				)
			);
			Log::pull();
			Import::changes( $supplier );
		}

		wp_safe_redirect( add_query_arg( 'cbc_catalog', 'accepted', Supplier_Page::url( $supplier ) ) );
		exit;
	}

	/**
	 * POST cbc_supplier: the removals the first sync after the move from the old hub held go on (First_Sync).
	 */
	public function accept_first_sync(): void {
		if ( ! current_user_can( self::ADMIN ) ) {
			wp_die( esc_html__( 'Uklanjanje potvrđuje samo administrator.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$check    = null === Sources::get( $supplier ) ? null : First_Sync::of( $supplier );

		if ( null === $check ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		First_Sync::accept( $supplier );

		wp_safe_redirect( add_query_arg( 'cbc_catalog', 'removals', Supplier_Page::url( $supplier ) ) );
		exit;
	}

	/**
	 * POST cbc_supplier, cbc_products keep or trash: removes the supplier from the server and the shop.
	 */
	public function delete_supplier(): void {
		$this->guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$supplier = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$trash    = isset( $_POST['cbc_products'] ) && 'trash' === $_POST['cbc_products'];
		// phpcs:enable

		$source = Sources::get( $supplier );

		if ( null === $source ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$result = Slots::remove( $supplier, $trash );

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( self::slots_result( $result, '' ), Supplier_Page::url( $supplier, 'settings' ) ) );
			exit;
		}

		Slots::seen();

		wp_safe_redirect(
			add_query_arg(
				array(
					'cbc_slots' => 'deleted',
					'cbc_label' => rawurlencode( (string) $source['label'] ),
				),
				admin_url( 'admin.php?page=connect-by-code-suppliers' )
			)
		);
		exit;
	}

	/**
	 * Query args for the notice after a pause, resume, choice or removal.
	 *
	 * @param true|\WP_Error $result
	 * @return array<string, string>
	 */
	private static function slots_result( $result, string $done ): array {
		if ( ! is_wp_error( $result ) ) {
			return array( 'cbc_slots' => $done );
		}

		return array( 'cbc_slots_error' => in_array( $result->get_error_code(), array( 'limit', 'paused', 'supplier', 'state' ), true ) ? $result->get_error_code() : 'server' );
	}

	public function activate_license(): void {
		$this->guard();
		$this->admin_only();

		$key    = isset( $_POST['cbc_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_license_key'] ) ) : '';
		$result = License::connect( $key );

		if ( is_wp_error( $result ) ) {
			License::remember_posted_key( $key );

			$args = array( 'cbc_license' => in_array( $result->get_error_code(), self::LICENSE_ERRORS, true ) ? $result->get_error_code() : 'offline' );

			if ( License::has_license() ) {
				$args['cbc_new_key'] = '1';
			}

			wp_safe_redirect( License::page_url( $args ) );
			exit;
		}

		wp_safe_redirect( License::page_url( array( 'cbc_license' => 'activated' ) ) );
		exit;
	}

	public function deactivate_license(): void {
		$this->guard();
		$this->admin_only();

		License::disconnect();

		wp_safe_redirect( License::page_url() );
		exit;
	}

	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );
	}

	/**
	 * A license change by the delegated role goes back to the license page with a message.
	 */
	private function admin_only(): void {
		if ( ! current_user_can( self::ADMIN ) ) {
			wp_safe_redirect( License::page_url( array( 'cbc_license' => 'admin' ) ) );
			exit;
		}
	}
}
