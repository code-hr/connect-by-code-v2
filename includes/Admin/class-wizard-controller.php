<?php
/**
 * Connection testing and supplier saving.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Support\Catalog_Progress;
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
		add_action( 'wp_ajax_cbc_test_progress', array( $this, 'ajax_test_progress' ) );
		add_action( 'wp_ajax_cbc_msan_product_sample', array( $this, 'ajax_msan_product_sample' ) );
		add_action( 'admin_post_cbc_save_supplier', array( $this, 'save_supplier' ) );
		add_action( 'admin_post_cbc_save_connection', array( $this, 'save_connection' ) );
		add_action( 'admin_post_cbc_save_categories', array( $this, 'save_categories' ) );
		add_action( 'admin_post_cbc_save_fields', array( $this, 'save_fields' ) );
	}

	/**
	 * Test the credentials, index the catalog once, and draft-save the supplier.
	 */
	public function ajax_test_connection(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );

		$slug     = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : '';
		$supplier = $this->registry->get( $slug );

		if ( ! $supplier ) {
			wp_send_json_error( array( 'message' => __( 'Odaberi dobavljača.', 'connect-by-code' ) ), 400 );
		}

		$token       = Catalog_Progress::sanitize_token( (string) wp_unslash( $_POST['progress'] ?? '' ) );
		$credentials = $this->collect_credentials( $slug );
		$posted_id   = (int) ( $_POST['supplier_id'] ?? 0 );
		$existing    = $posted_id > 0 ? $this->repository->get( $posted_id ) : null;

		if ( $existing && $slug !== (string) ( $existing['slug'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač ne odgovara spremljenom retku.', 'connect-by-code' ) ), 400 );
		}

		if ( $existing && (int) ( $existing['id'] ?? 0 ) > 0 ) {
			$credentials = $this->merge_stored_credentials( (int) $existing['id'], $credentials );
		}

		if ( '' !== $token ) {
			$credentials['_progress'] = $token;
			Catalog_Progress::set(
				$token,
				array(
					'phase' => Catalog_Progress::PHASE_CONNECTING,
					'bytes' => 0,
					'total' => 0,
				)
			);
		}

		$prepared = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
		}

		if ( '' !== $token ) {
			$prepared['_progress'] = $token;
		}

		$result = $supplier->test_connection( $prepared );

		if ( is_wp_error( $result ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		if ( '' !== $token ) {
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_INDEXING ) );
		}

		$index = $supplier->index_catalog( $prepared );

		if ( is_wp_error( $index ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $index->get_error_message() ) );
		}

		unset( $prepared['_progress'] );

		if ( $existing && (int) ( $existing['id'] ?? 0 ) > 0 ) {
			$saved_id = $this->save_tested_row( $existing, $slug, $supplier->label(), $prepared, $index );
		} else {
			$saved_id = $this->save_draft( $slug, $supplier->label(), $prepared, $index );
		}

		if ( is_wp_error( $saved_id ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $saved_id->get_error_message() ) );
		}

		$this->remember_successful_test( $slug, $credentials );

		if ( '' !== $token ) {
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_DONE, 'bytes' => 1, 'total' => 1 ) );
		}

		wp_send_json_success(
			array(
				'message'        => sprintf(
					/* translators: %s: supplier name */
					__( 'Veza s %s je uspješno uspostavljena.', 'connect-by-code' ),
					$supplier->label()
				),
				'supplier_id'    => (int) $saved_id,
				'supplier'       => $slug,
				'label'          => $supplier->label(),
				'connection'     => $supplier->connection_type(),
				'logo'           => CBC_URL . 'assets/img/suppliers/' . $supplier->logo(),
				'catalog'        => $index,
				'wc_categories'  => self::wc_categories(),
				'wc_fields'      => self::wc_fields(),
			)
		);
	}

	/**
	 * MSAN GetProductsList sample for the fields tab. Not Testiraj vezu.
	 */
	public function ajax_msan_product_sample(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );

		$id       = (int) ( $_POST['supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;
		$supplier = $this->registry->get( 'msan' );

		if ( ! $existing || ! $supplier || 'msan' !== (string) ( $existing['slug'] ?? '' ) ) {
			wp_send_json_error( array( 'message' => __( 'MSAN dobavljač nije pronađen.', 'connect-by-code' ) ), 400 );
		}

		$token       = Catalog_Progress::sanitize_token( (string) wp_unslash( $_POST['progress'] ?? '' ) );
		$force       = ! empty( $_POST['force'] );
		$credentials = $this->repository->credentials( $id );

		if ( '' !== $token ) {
			$credentials['_progress'] = $token;
			Catalog_Progress::set(
				$token,
				array(
					'phase' => Catalog_Progress::PHASE_CONNECTING,
					'bytes' => 0,
					'total' => 0,
				)
			);
		}

		$prepared = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
		}

		if ( '' !== $token ) {
			$prepared['_progress'] = $token;
		}

		if ( ! method_exists( $supplier, 'fetch_product_sample' ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => __( 'MSAN dobavljač nije pronađen.', 'connect-by-code' ) ), 400 );
		}

		$result = $supplier->fetch_product_sample( $prepared, $force );

		if ( is_wp_error( $result ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$catalog_meta = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();
		$catalog_meta['products_file'] = (string) ( $result['products_file'] ?? '' );
		$catalog_meta['sample_fields'] = is_array( $result['sample_fields'] ?? null ) ? $result['sample_fields'] : array();
		$catalog_meta['field_uniques'] = is_array( $result['field_uniques'] ?? null ) ? $result['field_uniques'] : array();
		$catalog_meta['field_kinds']   = is_array( $result['field_kinds'] ?? null ) ? $result['field_kinds'] : array();

		$saved = $this->repository->save(
			array(
				'id'           => $id,
				'slug'         => 'msan',
				'name'         => (string) ( $existing['name'] ?? $supplier->label() ),
				'credentials'  => $this->repository->credentials( $id ),
				'status'       => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_CONNECTED ),
				'last_error'   => (string) ( $existing['last_error'] ?? '' ),
				'catalog_meta' => $catalog_meta,
				'settings'     => is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array(),
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $saved->get_error_message() ) );
		}

		if ( '' !== $token ) {
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_DONE, 'bytes' => 1, 'total' => 1 ) );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Uzorak proizvoda je učitan. MSAN dopušta 5 preuzimanja kataloga dnevno.', 'connect-by-code' ),
				'count'   => count( (array) ( $result['sample_fields'] ?? array() ) ),
			)
		);
	}

	/**
	 * Overlay poll — does not hit the supplier.
	 */
	public function ajax_test_progress(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$token = Catalog_Progress::sanitize_token( (string) wp_unslash( $_POST['progress'] ?? '' ) );

		wp_send_json_success( Catalog_Progress::get( $token ) );
	}

	private function fail_progress( string $token ): void {
		if ( '' !== $token ) {
			Catalog_Progress::clear( $token );
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return int|\WP_Error
	 */
	private function save_draft( string $slug, string $name, array $credentials, array $index ) {
		$existing = $this->repository->find_by_slug( $slug );

		return $this->repository->save(
			array(
				'id'             => $existing['id'] ?? 0,
				'slug'           => $slug,
				'name'           => $name,
				'credentials'    => $credentials,
				'status'         => Supplier_Repository::STATUS_INACTIVE,
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
				'catalog_meta'   => $index,
			)
		);
	}

	/**
	 * Re-test on an existing supplier row: keep settings and category selections.
	 *
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return int|\WP_Error
	 */
	private function save_tested_row( array $existing, string $slug, string $fallback_name, array $credentials, array $index ) {
		$catalog_meta = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();
		$selections   = $catalog_meta['selections'] ?? array();
		$old_sample   = is_array( $catalog_meta['sample_fields'] ?? null ) ? $catalog_meta['sample_fields'] : array();
		$old_products = (string) ( $catalog_meta['products_file'] ?? '' );
		$catalog_meta = $index;

		if ( is_array( $selections ) && $selections ) {
			$catalog_meta['selections'] = $selections;
		}

		if ( empty( $catalog_meta['sample_fields'] ) && array() !== $old_sample ) {
			$catalog_meta['sample_fields'] = $old_sample;
		}

		if ( '' === (string) ( $catalog_meta['products_file'] ?? '' ) && '' !== $old_products ) {
			$catalog_meta['products_file'] = $old_products;
		}

		$data = array(
			'id'             => (int) ( $existing['id'] ?? 0 ),
			'slug'           => $slug,
			'name'           => (string) ( $existing['name'] ?? $fallback_name ),
			'credentials'    => $credentials,
			'status'         => Supplier_Repository::STATUS_CONNECTED,
			'last_error'     => '',
			'last_tested_at' => current_time( 'mysql' ),
			'catalog_meta'   => $catalog_meta,
		);

		if ( is_array( $existing['settings'] ?? null ) ) {
			$data['settings'] = $existing['settings'];
		}

		return $this->repository->save( $data );
	}

	/**
	 * Save edited credentials without hitting the supplier API.
	 */
	public function save_connection(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$slug     = sanitize_key( (string) ( $existing['slug'] ?? '' ) );
		$posted   = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$supplier = $this->registry->get( $slug );

		if ( ! $supplier || ( '' !== $posted && $posted !== $slug ) ) {
			$this->redirect_connection( $id, __( 'Dobavljač nije određen.', 'connect-by-code' ) );
		}

		$credentials = $this->merge_stored_credentials( $id, $this->collect_credentials( $slug ) );
		$prepared    = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->redirect_connection( $id, $prepared->get_error_message() );
		}

		$saved = $this->repository->save(
			array(
				'id'          => $id,
				'slug'        => $slug,
				'name'        => (string) ( $existing['name'] ?? $supplier->label() ),
				'credentials' => $prepared,
				'status'      => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'  => (string) ( $existing['last_error'] ?? '' ),
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_connection( $id, $saved->get_error_message() );
		}

		$this->redirect_connection( $id, '', true );
	}

	/**
	 * Save category mapping without hitting the supplier API.
	 */
	public function save_categories(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$slug = sanitize_key( (string) ( $existing['slug'] ?? '' ) );
		$mapping_error = $this->category_mapping_error();

		if ( '' !== $mapping_error ) {
			$this->redirect_supplier_tab( $id, 'categories', $mapping_error );
		}

		$catalog_meta = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();
		$catalog_meta['selections'] = $this->collect_category_selections();

		$saved = $this->repository->save(
			array(
				'id'           => $id,
				'slug'         => $slug,
				'name'         => (string) ( $existing['name'] ?? $slug ),
				'credentials'  => $this->repository->credentials( $id ),
				'status'       => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'   => (string) ( $existing['last_error'] ?? '' ),
				'catalog_meta' => $catalog_meta,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'categories', $saved->get_error_message() );
		}

		$this->redirect_supplier_tab( $id, 'categories', '', true );
	}

	/**
	 * Save field mapping without hitting the supplier API.
	 */
	public function save_fields(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$slug          = sanitize_key( (string) ( $existing['slug'] ?? '' ) );
		$mapping_error = $this->field_mapping_error();

		if ( '' !== $mapping_error ) {
			$this->redirect_supplier_tab( $id, 'fields', $mapping_error );
		}

		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$settings['field_map'] = $this->collect_field_map();
		$settings              = array_merge( $settings, $this->collect_stock_settings() );

		$saved = $this->repository->save(
			array(
				'id'           => $id,
				'slug'         => $slug,
				'name'         => (string) ( $existing['name'] ?? $slug ),
				'credentials'  => $this->repository->credentials( $id ),
				'status'       => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'   => (string) ( $existing['last_error'] ?? '' ),
				'catalog_meta' => is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array(),
				'settings'     => $settings,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'fields', $saved->get_error_message() );
		}

		$this->redirect_supplier_tab( $id, 'fields', '', true );
	}

	/**
	 * Fill empty posted fields from the encrypted row so file inputs stay optional.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>
	 */
	private function merge_stored_credentials( int $id, array $credentials ): array {
		$stored = $this->repository->credentials( $id );

		foreach ( $credentials as $key => $value ) {
			if ( '' !== $value || ! isset( $stored[ $key ] ) ) {
				$stored[ $key ] = $value;
			}
		}

		return $stored;
	}

	/**
	 * Back to a supplier tab.
	 */
	private function redirect_supplier_tab( int $id, string $tab, string $error = '', bool $saved = false ): void {
		$args = array(
			'page' => 'connect-by-code-supplier',
			'id'   => $id,
			'tab'  => $tab,
		);

		if ( '' !== $error ) {
			$args['cbc_error'] = rawurlencode( $error );
		}

		if ( $saved ) {
			$args['cbc_saved'] = '1';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Back to the supplier connection tab.
	 */
	private function redirect_connection( int $id, string $error = '', bool $saved = false ): void {
		$this->redirect_supplier_tab( $id, 'connection', $error, $saved );
	}

	/**
	 * @return array<int, array{id: int, name: string, parent: int, depth: int}>
	 */
	public static function wc_categories(): array {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}

		$by_parent = array();

		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}

		$out = array();
		self::walk_terms( $by_parent, 0, 0, $out );

		return $out;
	}

	/**
	 * @param array<int, array<int, \WP_Term>> $by_parent
	 * @param array<int, array{id: int, name: string, parent: int, depth: int}> $out
	 */
	private static function walk_terms( array $by_parent, int $parent, int $depth, array &$out ): void {
		foreach ( $by_parent[ $parent ] ?? array() as $term ) {
			$out[] = array(
				'id'     => (int) $term->term_id,
				'name'   => (string) $term->name,
				'parent' => (int) $term->parent,
				'depth'  => $depth,
			);

			self::walk_terms( $by_parent, (int) $term->term_id, $depth + 1, $out );
		}
	}

	/**
	 * Core WooCommerce product fields for the mapping dropdown.
	 *
	 * @return array<int, array{slug: string, name: string, group: string}>
	 */
	public static function wc_product_fields(): array {
		$named = array(
			'sku'                => __( 'Šifra (SKU)', 'connect-by-code' ),
			'name'               => __( 'Naziv', 'connect-by-code' ),
			'description'        => __( 'Opis', 'connect-by-code' ),
			'short_description'  => __( 'Kratki opis', 'connect-by-code' ),
			'brand'              => __( 'Brend', 'connect-by-code' ),
			'tags'               => __( 'Oznake (tagovi)', 'connect-by-code' ),
			'global_unique_id'   => __( 'EAN / GTIN', 'connect-by-code' ),
			'regular_price'      => __( 'Cijena', 'connect-by-code' ),
			'sale_price'         => __( 'Akcijska cijena', 'connect-by-code' ),
			'stock'              => __( 'Zaliha', 'connect-by-code' ),
			'image'              => __( 'Slika', 'connect-by-code' ),
			'gallery'            => __( 'Galerija', 'connect-by-code' ),
			'weight'             => __( 'Težina', 'connect-by-code' ),
			'length'             => __( 'Duljina (cm)', 'connect-by-code' ),
			'width'              => __( 'Širina (cm)', 'connect-by-code' ),
			'height'             => __( 'Visina (cm)', 'connect-by-code' ),
		);

		$out = array();

		foreach ( $named as $slug => $name ) {
			$out[] = array(
				'slug'  => $slug,
				'name'  => $name,
				'group' => 'product',
			);
		}

		return $out;
	}

	/**
	 * Product fields first, then global WooCommerce attribute taxonomies.
	 *
	 * @return array<int, array{slug: string, name: string, group: string}>
	 */
	public static function wc_fields(): array {
		$out = self::wc_product_fields();

		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return $out;
		}

		foreach ( (array) wc_get_attribute_taxonomies() as $attr ) {
			$slug = (string) ( $attr->attribute_name ?? '' );
			$name = (string) ( $attr->attribute_label ?? $slug );

			if ( '' === $slug ) {
				continue;
			}

			$out[] = array(
				'slug'  => $slug,
				'name'  => '' !== $name ? $name : $slug,
				'group' => 'other',
			);
		}

		return $out;
	}

	/**
	 * @return array<string, string>
	 */
	public static function stock_statuses(): array {
		return array(
			'instock'     => __( 'Na zalihi', 'connect-by-code' ),
			'outofstock'  => __( 'Nema na zalihi', 'connect-by-code' ),
			'onbackorder' => __( 'Po narudžbi', 'connect-by-code' ),
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function stock_mode( array $settings ): string {
		$mode = sanitize_key( (string) ( $settings['stock_mode'] ?? '' ) );

		if ( 'quantity' === $mode ) {
			$mode = 'qty';
		}

		return in_array( $mode, array( 'qty', 'status', 'values' ), true ) ? $mode : 'qty';
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function stock_kind( array $settings ): string {
		$kind = sanitize_key( (string) ( $settings['stock_kind'] ?? '' ) );

		return in_array( $kind, array( 'quantity', 'values' ), true ) ? $kind : '';
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array<string, string>
	 */
	public static function stock_values( array $settings ): array {
		$raw = is_array( $settings['stock_values'] ?? null ) ? $settings['stock_values'] : array();
		$out = array();

		foreach ( $raw as $value => $status ) {
			$key = self::normalize_stock_value( (string) $value );

			if ( '' === $key || ! is_string( $status ) ) {
				continue;
			}

			$out[ $key ] = self::sanitize_stock_status( $status );
		}

		return $out;
	}

	/**
	 * @param array<string, array{enabled?: bool, woo?: string, type?: string}> $field_map
	 */
	public static function field_map_has_stock( array $field_map ): bool {
		foreach ( $field_map as $row ) {
			if ( is_array( $row ) && 'stock' === (string) ( $row['woo'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	public static function is_product_field( string $slug ): bool {
		foreach ( self::wc_product_fields() as $field ) {
			if ( $slug === (string) ( $field['slug'] ?? '' ) ) {
				return true;
			}
		}

		return false;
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
		$posted_id   = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing    = $posted_id > 0 ? $this->repository->get( $posted_id ) : $this->repository->find_by_slug( $slug );

		if ( $existing && $slug !== (string) ( $existing['slug'] ?? '' ) ) {
			$existing = $this->repository->find_by_slug( $slug );
		}

		if ( $existing && (int) ( $existing['id'] ?? 0 ) > 0 ) {
			$credentials = $this->merge_stored_credentials( (int) $existing['id'], $credentials );
		}

		$prepared = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->redirect_back( $slug, $prepared->get_error_message() );
		}

		if ( ! $this->recently_tested( $slug, $credentials ) && ! $this->has_draft( $existing ) ) {
			$result = $supplier->test_connection( $prepared );

			if ( is_wp_error( $result ) ) {
				$this->redirect_back( $slug, $result->get_error_message() );
			}

			$this->remember_successful_test( $slug, $credentials );
		}

		$mapping_error = $this->category_mapping_error();

		if ( '' !== $mapping_error ) {
			$this->redirect_back( $slug, $mapping_error );
		}

		$catalog_meta = ( is_array( $existing ) && is_array( $existing['catalog_meta'] ?? null ) )
			? $existing['catalog_meta']
			: array();
		$catalog_meta['selections'] = $this->collect_category_selections();

		$settings = ( is_array( $existing ) && is_array( $existing['settings'] ?? null ) )
			? $existing['settings']
			: array();
		$settings = array_merge( $settings, $this->collect_settings() );

		$saved = $this->repository->save(
			array(
				'id'             => (int) ( is_array( $existing ) ? ( $existing['id'] ?? 0 ) : 0 ),
				'slug'           => $slug,
				'name'           => $supplier->label(),
				'credentials'    => $prepared,
				'status'         => Supplier_Repository::STATUS_CONNECTED,
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
				'catalog_meta'   => $catalog_meta,
				'settings'       => $settings,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_back( $slug, $saved->get_error_message() );
		}

		delete_transient( $this->tested_transient_key( $slug ) );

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
	 * Remember a passing test so Spremi does not call the supplier again.
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function remember_successful_test( string $slug, array $credentials ): void {
		set_transient(
			$this->tested_transient_key( $slug ),
			$this->credentials_fingerprint( $slug, $credentials ),
			2 * HOUR_IN_SECONDS
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function recently_tested( string $slug, array $credentials ): bool {
		$stored = get_transient( $this->tested_transient_key( $slug ) );

		return is_string( $stored ) && hash_equals( $stored, $this->credentials_fingerprint( $slug, $credentials ) );
	}

	private function tested_transient_key( string $slug ): string {
		return 'cbc_tested_' . get_current_user_id() . '_' . $slug;
	}

	/**
	 * Stable hash of posted credentials (cookie is generated per request, so skip it).
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function credentials_fingerprint( string $slug, array $credentials ): string {
		unset( $credentials['cookie'] );
		ksort( $credentials );

		foreach ( $credentials as $key => $value ) {
			if ( is_string( $value ) && strlen( $value ) > 128 ) {
				$credentials[ $key ] = hash( 'sha256', $value );
			}
		}

		return wp_hash( $slug . '|' . (string) wp_json_encode( $credentials ) );
	}

	/**
	 * @param array<string, mixed>|null $existing
	 */
	private function has_draft( ?array $existing ): bool {
		return is_array( $existing ) && (int) ( $existing['id'] ?? 0 ) > 0;
	}

	/**
	 * Selected catalog rows must have a WooCommerce category.
	 */
	private function category_mapping_error(): string {
		$raw = isset( $_POST['cbc_cat'] ) && is_array( $_POST['cbc_cat'] ) ? wp_unslash( $_POST['cbc_cat'] ) : array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$selected = ! empty( $row['selected'] ) || ! empty( $row['enabled'] );

			if ( ! $selected ) {
				continue;
			}

			if ( (int) ( $row['term_id'] ?? 0 ) <= 0 ) {
				return __( 'Odaberite WooCommerce kategoriju za svaku odabranu kategoriju.', 'connect-by-code' );
			}
		}

		return '';
	}

	/**
	 * Selected field rows must have a WooCommerce target.
	 */
	private function field_mapping_error(): string {
		$raw = isset( $_POST['cbc_field'] ) && is_array( $_POST['cbc_field'] ) ? wp_unslash( $_POST['cbc_field'] ) : array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( empty( $row['enabled'] ) ) {
				continue;
			}

			if ( '' === sanitize_key( (string) ( $row['woo'] ?? '' ) ) ) {
				return __( 'Odaberite WooCommerce polje za svako odabrano polje.', 'connect-by-code' );
			}
		}

		return '';
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function collect_category_selections(): array {
		$raw = isset( $_POST['cbc_cat'] ) && is_array( $_POST['cbc_cat'] ) ? wp_unslash( $_POST['cbc_cat'] ) : array();
		$out = array();

		foreach ( $raw as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$key = sanitize_text_field( (string) $id );

			if ( '' === $key ) {
				continue;
			}

			$enabled  = ! empty( $row['enabled'] );
			$selected = ! empty( $row['selected'] ) || $enabled;

			$out[ $key ] = array(
				'selected' => $selected,
				'enabled'  => $enabled,
				'term_id'  => (int) ( $row['term_id'] ?? 0 ),
				'margin'   => (float) ( $row['margin'] ?? 0 ),
				'label'    => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_settings(): array {
		return array_merge(
			array(
				'margin'       => (float) ( $_POST['cbc_margin'] ?? 15 ),
				'min_profit'   => (float) ( $_POST['cbc_min_profit'] ?? 0 ),
				'rounding'     => sanitize_key( (string) ( $_POST['cbc_rounding'] ?? 'none' ) ),
				'sync_catalog' => sanitize_key( (string) ( $_POST['cbc_sync_catalog'] ?? '1d' ) ),
				'sync_prices'  => sanitize_key( (string) ( $_POST['cbc_sync_prices'] ?? '2h' ) ),
				'field_map'    => $this->collect_field_map(),
			),
			$this->collect_stock_settings()
		);
	}

	/**
	 * @return array{stock_mode: string, stock_values: array<string, string>, stock_fallback: string}
	 */
	private function collect_stock_settings(): array {
		$mode = sanitize_key( (string) ( $_POST['cbc_stock_mode'] ?? 'qty' ) );
		$kind = sanitize_key( (string) ( $_POST['cbc_stock_kind'] ?? '' ) );

		if ( 'quantity' === $mode ) {
			$mode = 'qty';
		}

		if ( ! in_array( $mode, array( 'qty', 'status', 'values' ), true ) ) {
			$mode = 'qty';
		}

		if ( ! in_array( $kind, array( 'quantity', 'values' ), true ) ) {
			$kind = 'values' === $mode ? 'values' : 'quantity';
		}

		$values = array();
		$posted = isset( $_POST['cbc_stock_values'] ) && is_array( $_POST['cbc_stock_values'] )
			? wp_unslash( $_POST['cbc_stock_values'] )
			: array();

		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$key = self::normalize_stock_value( (string) ( $row['value'] ?? '' ) );

			if ( '' === $key ) {
				continue;
			}

			$values[ $key ] = self::sanitize_stock_status( (string) ( $row['status'] ?? 'outofstock' ) );
		}

		return array(
			'stock_kind'     => $kind,
			'stock_mode'     => $mode,
			'stock_values'   => $values,
			'stock_fallback' => self::sanitize_stock_status( (string) ( $_POST['cbc_stock_fallback'] ?? 'outofstock' ) ),
		);
	}

	private static function sanitize_stock_status( string $status ): string {
		$status = sanitize_key( $status );

		return isset( self::stock_statuses()[ $status ] ) ? $status : 'outofstock';
	}

	private static function normalize_stock_value( string $value ): string {
		$value = trim( sanitize_text_field( $value ) );

		if ( '' === $value ) {
			return '';
		}

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * @return array<string, array{enabled: bool, woo: string, type: string}>
	 */
	private function collect_field_map(): array {
		$fields = isset( $_POST['cbc_field'] ) && is_array( $_POST['cbc_field'] ) ? wp_unslash( $_POST['cbc_field'] ) : array();
		$map    = array();

		foreach ( $fields as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$field = sanitize_text_field( (string) $key );

			if ( '' === $field ) {
				continue;
			}

			$type = sanitize_key( (string) ( $row['type'] ?? 'text' ) );
			$woo  = sanitize_key( (string) ( $row['woo'] ?? '' ) );

			if ( ! in_array( $type, array( 'text', 'variation' ), true ) ) {
				$type = 'text';
			}

			if ( '' === $woo || self::is_product_field( $woo ) ) {
				$type = 'text';
			}

			$map[ $field ] = array(
				'enabled' => ! empty( $row['enabled'] ),
				'woo'     => $woo,
				'type'    => $type,
			);
		}

		return $map;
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
