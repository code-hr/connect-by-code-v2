<?php
/**
 * Connection testing and supplier saving.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Catalog\Articles;
use ConnectByCode\Catalog\Brands;
use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Support\Catalog_Progress;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Support\Http;
use ConnectByCode\Suppliers\Supplier_Registry;
use ConnectByCode\Suppliers\Supplier_Repository;
use ConnectByCode\Sync\Offer_Matcher;
use ConnectByCode\Sync\Quotas;
use ConnectByCode\Sync\Runner;
use ConnectByCode\Sync\Scheduler;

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
		add_action( 'wp_ajax_cbc_save_wizard_draft', array( $this, 'ajax_save_wizard_draft' ) );
		add_action( 'wp_ajax_cbc_load_wizard_draft', array( $this, 'ajax_load_wizard_draft' ) );
		add_action( 'wp_ajax_cbc_test_progress', array( $this, 'ajax_test_progress' ) );
		add_action( 'wp_ajax_cbc_refresh_categories', array( $this, 'ajax_refresh_categories' ) );
		add_action( 'wp_ajax_cbc_refresh_fields', array( $this, 'ajax_refresh_fields' ) );
		add_action( 'wp_ajax_cbc_refresh_catalog', array( $this, 'ajax_refresh_catalog_all' ) );
		add_action( 'wp_ajax_cbc_msan_product_sample', array( $this, 'ajax_refresh_fields' ) );
		add_action( 'wp_ajax_cbc_start_sync', array( $this, 'ajax_start_sync' ) );
		add_action( 'wp_ajax_cbc_sync_status', array( $this, 'ajax_sync_status' ) );
		add_action( 'wp_ajax_cbc_sync_tick', array( $this, 'ajax_sync_tick' ) );
		add_action( 'wp_ajax_cbc_sync_board', array( $this, 'ajax_sync_board' ) );
		add_action( 'admin_post_cbc_save_supplier', array( $this, 'save_supplier' ) );
		add_action( 'admin_post_cbc_save_connection', array( $this, 'save_connection' ) );
		add_action( 'wp_ajax_cbc_brand_list', array( $this, 'ajax_brand_list' ) );
		add_action( 'wp_ajax_cbc_refresh_brands', array( $this, 'ajax_refresh_brands' ) );
		add_action( 'admin_post_cbc_save_categories', array( $this, 'save_categories' ) );
		add_action( 'wp_ajax_cbc_article_search', array( $this, 'ajax_article_search' ) );
		add_action( 'admin_post_cbc_save_brands', array( $this, 'save_brands' ) );
		add_action( 'admin_post_cbc_save_articles', array( $this, 'save_articles' ) );
		add_action( 'admin_post_cbc_save_fields', array( $this, 'save_fields' ) );
		add_action( 'admin_post_cbc_save_pricing', array( $this, 'save_pricing' ) );
		add_action( 'admin_post_cbc_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_cbc_clear_catalog', array( $this, 'clear_catalog' ) );
		add_action( 'admin_post_cbc_delete_supplier', array( $this, 'delete_supplier' ) );
	}

	/**
	 * Test the credentials, index the catalog once, and draft-save the supplier.
	 */
	public function ajax_test_connection(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );
		Http::begin_budget();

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

		$retest = is_array( $existing ) && ! self::is_wizard_incomplete( $existing );

		if ( $retest ) {
			$credentials = $this->merge_stored_credentials( (int) $existing['id'], $credentials );
		} else {
			$by_slug = $this->repository->find_by_slug( $slug );

			if ( is_array( $by_slug ) && ! self::is_wizard_incomplete( $by_slug ) ) {
				$this->fail_progress( $token );
				wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač je već dodan.', 'connect-by-code' ) ) );
			}

			if ( ! $this->repository->slot_open_for( $slug ) ) {
				$this->fail_progress( $token );
				wp_send_json_error( array( 'message' => \ConnectByCode\License\License_Service::supplier_limit_message() ) );
			}

			if ( is_array( $existing ) && (int) ( $existing['id'] ?? 0 ) > 0 ) {
				$credentials = $this->merge_stored_credentials( (int) $existing['id'], $credentials );
			} else {
				$credentials = $this->merge_draft_files( $slug, $credentials );
			}
		}

		$resuming = '' !== $token && false !== get_transient( 'cbc_go_' . $token );

		if ( '' !== $token ) {
			$credentials['_progress'] = $token;

			if ( ! $resuming ) {
				Catalog_Progress::set(
					$token,
					array(
						'phase' => Catalog_Progress::PHASE_CONNECTING,
						'bytes' => 0,
						'total' => 0,
					)
				);
			}
		}

		$prepared = $supplier->prepare_credentials( $credentials );
		$log_row  = $existing ?: array(
			'id'   => 0,
			'slug' => $slug,
			'name' => $supplier->label(),
		);

		if ( is_wp_error( $prepared ) ) {
			$this->fail_progress( $token );
			$this->log_event( $log_row, 'connection.error', $prepared->get_error_message(), 'error' );
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
		}

		if ( '' !== $token ) {
			$prepared['_progress'] = $token;
		}

		$context       = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : 'wizard';
		$is_connection = 'connection' === $context && $existing && (int) ( $existing['id'] ?? 0 ) > 0;
		$creds_changed = false;

		if ( $is_connection ) {
			$stored_fp     = $this->credentials_fingerprint( $slug, $this->repository->credentials( (int) $existing['id'] ) );
			$posted_fp     = $this->credentials_fingerprint( $slug, $credentials );
			$creds_changed = ! hash_equals( $stored_fp, $posted_fp );

			if ( ! $resuming ) {
				$result = $supplier->test_connection( $prepared );

				if ( is_wp_error( $result ) ) {
					$this->fail_progress( $token );
					$this->log_event( $log_row, 'connection.error', $result->get_error_message(), 'error' );
					wp_send_json_error( array( 'message' => $result->get_error_message() ) );
				}
			}
		}

		$index    = null;
		$download = false;

		if ( ! $is_connection || $creds_changed ) {
			if ( '' !== $token && ! $resuming ) {
				Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_INDEXING ) );
			}

			$prepared_index = $this->index_with_quota( $supplier, $slug, $prepared, $existing, 'all' );

			if ( is_wp_error( $prepared_index['index'] ) ) {
				if ( $this->paused_response( $prepared_index['index'], $token ) ) {
					return;
				}

				$this->fail_progress( $token );
				$this->log_event( $log_row, 'catalog.error', $prepared_index['index']->get_error_message(), 'error', array( 'scope' => 'all' ) );
				wp_send_json_error( array( 'message' => $prepared_index['index']->get_error_message() ) );
			}

			$index    = $prepared_index['index'];
			$download = $prepared_index['downloaded'];
		}

		unset( $prepared['_progress'] );

		if ( $existing && (int) ( $existing['id'] ?? 0 ) > 0 ) {
			$saved_id = is_array( $index )
				? $this->save_tested_row( $existing, $slug, $supplier->label(), $prepared, $index, 'all' )
				: $this->save_ping_row( $existing );
		} else {
			$by_slug = $this->repository->find_by_slug( $slug );

			if ( is_array( $by_slug ) && ! self::is_wizard_incomplete( $by_slug ) ) {
				$this->fail_progress( $token );
				wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač je već dodan.', 'connect-by-code' ) ) );
			}

			if ( is_array( $by_slug ) ) {
				$this->repository->delete( (int) ( $by_slug['id'] ?? 0 ) );
			}

			$mtime    = is_array( $index ) ? $this->fresh_catalog_mtime( $slug, $prepared, 'all' ) : null;
			$expires  = ( null !== $mtime ? $mtime : time() ) + HOUR_IN_SECONDS;
			$draft_ttl = max( 1, $expires - time() );
			$this->remember_wizard_catalog( $slug, is_array( $index ) ? $index : array(), $draft_ttl );
			$saved_id = 0;
		}

		if ( is_wp_error( $saved_id ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $saved_id->get_error_message() ) );
		}

		$draft_token = '';
		$kept_choices = array();
		$has_choices  = false;

		if ( 0 === (int) $saved_id && is_array( $index ) ) {
			$draft_token = $this->remember_wizard_draft( $slug, $credentials, $expires, $download );
			$kept        = $this->wizard_draft( $slug );

			if ( is_array( $kept ) && ! empty( $kept['has_choices'] ) && is_array( $kept['choices'] ?? null ) ) {
				$has_choices  = true;
				$kept_choices = $this->public_draft_choices( $kept['choices'] );
			}

			$this->remember_successful_test( $slug, $credentials, $draft_ttl );
		} else {
			$this->remember_successful_test( $slug, $credentials );
		}

		$saved_row = array(
			'id'   => (int) $saved_id,
			'slug' => $slug,
			'name' => $supplier->label(),
		);

		if ( is_array( $index ) ) {
			$this->log_event(
				$saved_row,
				'catalog.ok',
				sprintf(
					/* translators: %s: supplier name */
					__( 'Veza s %s je uspostavljena. Katalog je spreman.', 'connect-by-code' ),
					$supplier->label()
				),
				'info',
				array(
					'scope'      => 'all',
					'categories' => count( (array) ( $index['categories'] ?? array() ) ),
					'fields'     => count( (array) ( $index['sample_fields'] ?? array() ) ),
				)
			);
		} else {
			$this->log_event(
				$saved_row,
				'connection.ok',
				sprintf(
					/* translators: %s: supplier name */
					__( 'Veza s %s je uspješno uspostavljena.', 'connect-by-code' ),
					$supplier->label()
				)
			);
		}

		if ( '' !== $token ) {
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_DONE, 'bytes' => 1, 'total' => 1 ) );
			$this->clear_slice_run( $token );
		}

		$catalog = is_array( $index )
			? $index
			: ( is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array() );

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
				'catalog'        => $this->catalog_for_browser( $catalog ),
				'wc_categories'  => self::wc_categories(),
				'wc_fields'      => self::wc_fields(),
				'ping_only'      => $is_connection && ! $creds_changed,
				'draft_token'    => $draft_token,
				'has_choices'    => $has_choices,
				'choices'        => $kept_choices,
			)
		);
	}

	public function ajax_refresh_categories(): void {
		$this->ajax_refresh_catalog( 'categories' );
	}

	public function ajax_refresh_fields(): void {
		$this->ajax_refresh_catalog( 'fields' );
	}

	public function ajax_refresh_catalog_all(): void {
		$this->ajax_refresh_catalog( 'all' );
	}

	public function ajax_start_sync(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );

		$id     = (int) ( $_POST['supplier_id'] ?? 0 );
		$type   = 'prices' === sanitize_key( (string) ( $_POST['type'] ?? '' ) ) ? 'prices' : 'catalog';
		$result = Scheduler::enqueue( $id, $type, false );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	public function ajax_sync_status(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$id   = (int) ( $_POST['supplier_id'] ?? 0 );
		$type = 'prices' === sanitize_key( (string) ( $_POST['type'] ?? '' ) ) ? 'prices' : 'catalog';
		$row  = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač nije pronađen.', 'connect-by-code' ) ), 400 );
		}

		Runner::recover_stuck( $row, $type );
		$row = $this->repository->get( $id ) ?: $row;

		wp_send_json_success( Runner::public_state( $row, $type ) );
	}

	public function ajax_sync_tick(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 120 );
		ignore_user_abort( true );

		$id   = (int) ( $_POST['supplier_id'] ?? 0 );
		$type = 'prices' === sanitize_key( (string) ( $_POST['type'] ?? '' ) ) ? 'prices' : 'catalog';
		$row  = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač nije pronađen.', 'connect-by-code' ) ), 400 );
		}

		Runner::recover_stuck( $row, $type );
		$row    = $this->repository->get( $id ) ?: $row;
		$state  = Runner::state( $row, $type );
		$status = (string) ( $state['status'] ?? '' );
		$file   = (string) ( $state['file'] ?? '' );
		$cursor = (int) ( $state['cursor'] ?? 0 );

		if ( in_array( $status, array( 'queued', 'idle' ), true ) && $cursor < 1 && '' === $file ) {
			$result = Runner::start( $id, $type, ! empty( $_POST['force'] ) );
		} elseif ( 'downloading' === $status && '' === $file ) {
			$result = Runner::public_state( $row, $type );
		} elseif ( 'specs' === $status ) {
			$result = Runner::fetch_specs( $id, $type );
		} elseif ( 'preparing' === $status && '' === $file ) {
			$result = Runner::prepare( $id, $type );
		} else {
			$result = Runner::batch( $id, $type );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	public function ajax_sync_board(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		wp_send_json_success( Runner::board() );
	}

	/**
	 * Re-download categories or fields for a saved supplier.
	 */
	private function ajax_refresh_catalog( string $scope ): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );
		Http::begin_budget();

		$scope    = in_array( $scope, array( 'categories', 'fields' ), true ) ? $scope : 'all';
		$id       = (int) ( $_POST['supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;
		$slug     = is_array( $existing ) ? sanitize_key( (string) ( $existing['slug'] ?? '' ) ) : '';
		$supplier = '' !== $slug ? $this->registry->get( $slug ) : null;

		if ( ! $existing || ! $supplier ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač nije pronađen.', 'connect-by-code' ) ), 400 );
		}

		$token       = Catalog_Progress::sanitize_token( (string) wp_unslash( $_POST['progress'] ?? '' ) );
		$credentials = $this->repository->credentials( $id );
		$resuming    = '' !== $token && false !== get_transient( 'cbc_go_' . $token );

		if ( '' !== $token ) {
			$credentials['_progress'] = $token;

			if ( ! $resuming ) {
				Catalog_Progress::set(
					$token,
					array(
						'phase' => Catalog_Progress::PHASE_CONNECTING,
						'bytes' => 0,
						'total' => 0,
					)
				);
			}
		}

		$prepared = $supplier->prepare_credentials( $credentials );
		$log_row  = array(
			'id'   => $id,
			'slug' => $slug,
			'name' => (string) ( $existing['name'] ?? $supplier->label() ),
		);

		if ( is_wp_error( $prepared ) ) {
			$this->fail_progress( $token );
			$this->log_event( $log_row, 'catalog.error', $prepared->get_error_message(), 'error', array( 'scope' => $scope ) );
			wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
		}

		if ( '' !== $token && ! $resuming ) {
			$prepared['_progress'] = $token;
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_INDEXING ) );
		} elseif ( '' !== $token ) {
			$prepared['_progress'] = $token;
		}

		$prepared_index = $this->index_with_quota( $supplier, $slug, $prepared, $existing, $scope );
		$index          = $prepared_index['index'];

		if ( is_wp_error( $index ) ) {
			if ( $this->paused_response( $index, $token ) ) {
				return;
			}

			$this->fail_progress( $token );

			if ( 'all' === $scope ) {
				$this->repository->touch_connection(
					$id,
					false,
					$index->get_error_message(),
					$this->health_status( $existing, false )
				);
			}

			$this->log_event( $log_row, 'catalog.error', $index->get_error_message(), 'error', array( 'scope' => $scope ) );
			wp_send_json_error( array( 'message' => $index->get_error_message() ) );
		}

		$catalog_meta = $this->merge_catalog_index(
			is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array(),
			$index,
			$scope
		);

		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();

		if ( 'fields' === $scope || 'all' === $scope ) {
			$settings = $this->prune_field_map( $settings, $catalog_meta['sample_fields'] ?? array() );
		}

		$save = array(
			'id'           => $id,
			'slug'         => $slug,
			'name'         => (string) ( $existing['name'] ?? $supplier->label() ),
			'credentials'  => $this->repository->credentials( $id ),
			'status'       => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_CONNECTED ),
			'last_error'   => (string) ( $existing['last_error'] ?? '' ),
			'catalog_meta' => $catalog_meta,
			'settings'     => $settings,
		);

		if ( 'all' === $scope ) {
			$save['status']         = $this->health_status( $existing, true );
			$save['last_error']     = '';
			$save['last_tested_at'] = current_time( 'mysql' );
		}

		$saved = $this->repository->save( $save );

		if ( is_wp_error( $saved ) ) {
			$this->fail_progress( $token );
			wp_send_json_error( array( 'message' => $saved->get_error_message() ) );
		}

		if ( '' !== $token ) {
			Catalog_Progress::set( $token, array( 'phase' => Catalog_Progress::PHASE_DONE, 'bytes' => 1, 'total' => 1 ) );
			$this->clear_slice_run( $token );
		}

		if ( 'all' === $scope ) {
			$message = __( 'Katalog je osvježen.', 'connect-by-code' );
			$count   = count( (array) ( $catalog_meta['categories'] ?? array() ) );
		} elseif ( 'categories' === $scope ) {
			$message = __( 'Kategorije su osvježene.', 'connect-by-code' );
			$count   = count( (array) ( $catalog_meta['categories'] ?? array() ) );
		} elseif ( 'msan' === $slug ) {
			$message = __( 'Uzorak proizvoda je učitan.', 'connect-by-code' );
			$count   = count( (array) ( $catalog_meta['sample_fields'] ?? array() ) );
		} else {
			$message = __( 'Polja su osvježena.', 'connect-by-code' );
			$count   = count( (array) ( $catalog_meta['sample_fields'] ?? array() ) );
		}

		$this->log_event(
			$log_row,
			'catalog.ok',
			$message,
			'info',
			array(
				'scope'      => $scope,
				'categories' => count( (array) ( $catalog_meta['categories'] ?? array() ) ),
				'fields'     => count( (array) ( $catalog_meta['sample_fields'] ?? array() ) ),
			)
		);

		wp_send_json_success(
			array(
				'message' => $message,
				'count'   => $count,
			)
		);
	}

	/**
	 * Overlay poll — does not hit the supplier.
	 */
	public function ajax_test_progress(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$token = Catalog_Progress::sanitize_token( (string) wp_unslash( $_POST['progress'] ?? '' ) );

		wp_send_json_success( Catalog_Progress::get( $token ) );
	}

	private function fail_progress( string $token ): void {
		if ( '' !== $token ) {
			Catalog_Progress::clear( $token );
			$this->clear_slice_run( $token );
		}
	}

	private function clear_slice_run( string $token ): void {
		if ( '' === $token ) {
			return;
		}

		delete_transient( 'cbc_go_' . $token );
		delete_transient( 'cbc_idxphase_' . $token );
		delete_transient( 'cbc_dl_' . $token );
	}

	/**
	 * The catalog is still downloading or indexing. Ask the browser for another slice.
	 */
	private function paused_response( \WP_Error $error, string $token ): bool {
		if ( ! Http::is_paused( $error ) ) {
			return false;
		}

		if ( '' !== $token ) {
			set_transient( 'cbc_go_' . $token, '1', 2 * HOUR_IN_SECONDS );

			$data  = $error->get_error_data();
			$phase = is_array( $data ) ? (string) ( $data['phase'] ?? '' ) : '';

			if ( 'indexing' === $phase ) {
				set_transient( 'cbc_idxphase_' . $token, 'index', 2 * HOUR_IN_SECONDS );
				Catalog_Progress::set(
					$token,
					array(
						'phase'   => Catalog_Progress::PHASE_INDEXING,
						'message' => __( 'Indeksiram katalog…', 'connect-by-code' ),
					)
				);
			} else {
				Catalog_Progress::set(
					$token,
					array(
						'phase'   => Catalog_Progress::PHASE_DOWNLOADING,
						'message' => __( 'Preuzimam katalog…', 'connect-by-code' ),
						'bytes'   => is_array( $data ) ? (int) ( $data['bytes'] ?? 0 ) : 0,
						'total'   => is_array( $data ) ? (int) ( $data['total'] ?? 0 ) : 0,
					)
				);
			}
		}

		wp_send_json_success( array( 'continue' => true ) );

		return true;
	}

	/**
	 * @param array<string, mixed>|null $row
	 * @param array<string, mixed>      $context
	 */
	private function log_event( ?array $row, string $event, string $message, string $level = 'info', array $context = array() ): void {
		Log_Store::write(
			array(
				'supplier_id'   => (int) ( $row['id'] ?? 0 ),
				'supplier_slug' => (string) ( $row['slug'] ?? '' ),
				'supplier_name' => (string) ( $row['name'] ?? '' ),
				'event'         => $event,
				'message'       => $message,
				'level'         => $level,
				'context'       => $context,
			)
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return int|\WP_Error
	 */
	private function save_draft( string $slug, string $name, array $credentials, array $index ) {
		$existing = $this->repository->find_by_slug( $slug );
		$is_new   = ! $existing || (int) ( $existing['id'] ?? 0 ) === 0;

		$payload = array(
				'id'             => $existing['id'] ?? 0,
				'slug'           => $slug,
				'name'           => $name,
				'credentials'    => $credentials,
				'status'         => Supplier_Repository::STATUS_INACTIVE,
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
				'catalog_meta'   => $index,
			);

		if ( $is_new ) {
			$payload['settings'] = array_merge(
				Plugin_Settings::defaults_for_supplier(),
				array( 'wizard_incomplete' => true )
			);
		} elseif ( is_array( $existing ) && ( self::is_wizard_incomplete( $existing ) || empty( $existing['settings']['field_map'] ) ) ) {
			$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
			$settings['wizard_incomplete'] = true;
			$payload['settings'] = $settings;
		}

		$saved = $this->repository->save( $payload );

		if ( $is_new && ! is_wp_error( $saved ) ) {
			$this->log_event(
				array(
					'id'   => (int) $saved,
					'slug' => $slug,
					'name' => $name,
				),
				'supplier.created',
				sprintf(
					/* translators: %s: supplier name */
					__( 'Dobavljač %s je dodan.', 'connect-by-code' ),
					$name
				)
			);
		}

		return $saved;
	}

	/**
	 * Re-test on an existing supplier row: keep settings and category selections.
	 *
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return int|\WP_Error
	 */
	private function save_tested_row( array $existing, string $slug, string $fallback_name, array $credentials, array $index, string $scope = 'all' ) {
		$catalog_meta = $this->merge_catalog_index(
			is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array(),
			$index,
			$scope
		);
		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();

		if ( in_array( $scope, array( 'fields', 'all' ), true ) ) {
			$settings = $this->prune_field_map( $settings, $catalog_meta['sample_fields'] ?? array() );
		}

		return $this->repository->save(
			array(
				'id'             => (int) ( $existing['id'] ?? 0 ),
				'slug'           => $slug,
				'name'           => (string) ( $existing['name'] ?? $fallback_name ),
				'credentials'    => $credentials,
				'status'         => $this->health_status( $existing, true ),
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
				'catalog_meta'   => $catalog_meta,
				'settings'       => $settings,
			)
		);
	}

	/**
	 * Connection ping without catalog download — keep stored credentials and mappings.
	 *
	 * @param array<string, mixed> $existing
	 * @return int|\WP_Error
	 */
	private function save_ping_row( array $existing ) {
		$id = (int) ( $existing['id'] ?? 0 );

		return $this->repository->save(
			array(
				'id'             => $id,
				'slug'           => (string) ( $existing['slug'] ?? '' ),
				'name'           => (string) ( $existing['name'] ?? '' ),
				'credentials'    => $this->repository->credentials( $id ),
				'status'         => $this->health_status( $existing, true ),
				'last_error'     => '',
				'last_tested_at' => current_time( 'mysql' ),
				'catalog_meta'   => is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array(),
				'settings'       => is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array(),
			)
		);
	}

	/**
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function merge_catalog_index( array $existing, array $index, string $scope ): array {
		$scope = in_array( $scope, array( 'categories', 'fields', 'all' ), true ) ? $scope : 'all';

		if ( 'all' === $scope ) {
			$out               = $index;
			$out['selections'] = $this->prune_selections(
				$existing['selections'] ?? array(),
				$out['categories'] ?? array()
			);

			if ( empty( $out['sample_fields'] ) && ! empty( $existing['sample_fields'] ) ) {
				$out['sample_fields'] = $existing['sample_fields'];
			}

			if ( '' === (string) ( $out['products_file'] ?? '' ) && '' !== (string) ( $existing['products_file'] ?? '' ) ) {
				$out['products_file'] = $existing['products_file'];
			}

			return $out;
		}

		$out = $existing;

		if ( 'categories' === $scope ) {
			$out['categories'] = $index['categories'] ?? array();

			if ( isset( $index['cache_file'] ) ) {
				$out['cache_file'] = $index['cache_file'];
			}

			if ( isset( $index['index_ver'] ) ) {
				$out['index_ver'] = $index['index_ver'];
			}

			$out['selections'] = $this->prune_selections( $existing['selections'] ?? array(), $out['categories'] );
		}

		if ( 'fields' === $scope ) {
			foreach ( array( 'sample_fields', 'field_uniques', 'field_kinds', 'products_file', 'price_file', 'cnet_file', 'content_file', 'cache_file', 'sample_xml', 'index_ver' ) as $key ) {
				if ( array_key_exists( $key, $index ) ) {
					$out[ $key ] = $index[ $key ];
				}
			}
		}

		return $out;
	}

	/**
	 * @param mixed $selections
	 * @param mixed $categories
	 * @return array<string, mixed>
	 */
	private function prune_selections( $selections, $categories ): array {
		if ( ! is_array( $selections ) || array() === $selections ) {
			return is_array( $selections ) ? $selections : array();
		}

		$ids = array();

		foreach ( (array) $categories as $cat ) {
			if ( ! is_array( $cat ) ) {
				continue;
			}

			$id = (string) ( $cat['id'] ?? $cat['code'] ?? $cat['label'] ?? '' );

			if ( '' !== $id ) {
				$ids[ $id ] = true;
			}
		}

		$kept = array();

		foreach ( $selections as $id => $sel ) {
			if ( isset( $ids[ (string) $id ] ) ) {
				$kept[ $id ] = $sel;
			}
		}

		return $kept;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param mixed                $sample_fields
	 * @return array<string, mixed>
	 */
	private function prune_field_map( array $settings, $sample_fields ): array {
		$map = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();

		if ( array() === $map ) {
			return $settings;
		}

		$keys = array();

		foreach ( (array) $sample_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key = (string) ( $field['key'] ?? '' );

			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}

		$kept = array();

		foreach ( $map as $key => $row ) {
			if ( isset( $keys[ (string) $key ] ) ) {
				$kept[ $key ] = $row;
			}
		}

		$settings['field_map'] = $kept;

		return $settings;
	}

	/**
	 * Save edited credentials without hitting the supplier API.
	 */
	public function save_connection(): void {
		if ( ! Plugin_Settings::user_can() ) {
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
		if ( ! Plugin_Settings::user_can() ) {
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
	 * Brands in the categories checked on the current wizard step.
	 */
	public function ajax_brand_list(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$slug = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : '';
		$meta = $this->wizard_catalog( $slug );

		if ( ! is_array( $meta ) ) {
			wp_send_json_error( array( 'message' => __( 'Pripremite katalog prije marže po brendu.', 'connect-by-code' ) ), 400 );
		}

		$ids      = isset( $_POST['cat_id'] ) && is_array( $_POST['cat_id'] ) ? wp_unslash( $_POST['cat_id'] ) : array();
		$labels   = isset( $_POST['cat_label'] ) && is_array( $_POST['cat_label'] ) ? wp_unslash( $_POST['cat_label'] ) : array();
		$margins  = isset( $_POST['cat_margin'] ) && is_array( $_POST['cat_margin'] ) ? wp_unslash( $_POST['cat_margin'] ) : array();
		$selected = array();
		$choices  = array();

		foreach ( $ids as $index => $id ) {
			$id = sanitize_text_field( (string) $id );

			if ( '' === $id ) {
				continue;
			}

			$raw = isset( $margins[ $index ] ) && is_scalar( $margins[ $index ] ) ? trim( (string) $margins[ $index ] ) : '';
			$set = '' !== $raw && is_numeric( str_replace( ',', '.', $raw ) );

			$selected[ $id ] = true;
			$choices[ $id ]  = array(
				'label'      => sanitize_text_field( (string) ( $labels[ $index ] ?? '' ) ),
				'margin'     => $set ? (float) str_replace( ',', '.', $raw ) : null,
				'margin_set' => $set,
			);
		}

		$default = isset( $_POST['default_margin'] ) ? (float) str_replace( ',', '.', (string) wp_unslash( $_POST['default_margin'] ) ) : 0.0;

		wp_send_json_success(
			array(
				'brands' => Brands::list_for( $slug, $meta, $selected, $choices, $default ),
			)
		);
	}

	/**
	 * Re-read brands from the catalog file already on disk. Does not download.
	 */
	public function ajax_refresh_brands(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$id       = (int) ( $_POST['supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač nije pronađen.', 'connect-by-code' ) ), 404 );
		}

		$meta     = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();
		$choices  = is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array();
		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$priced   = Plugin_Settings::supplier_settings( $settings );

		wp_send_json_success(
			array(
				'brands' => Brands::list_for(
					sanitize_key( (string) ( $existing['slug'] ?? '' ) ),
					$meta,
					Brands::selected_ids( $choices ),
					$choices,
					(float) ( $priced['margin'] ?? 0 )
				),
			)
		);
	}

	/**
	 * Save brand margins without hitting the supplier API.
	 */
	public function save_brands(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		if ( ! \ConnectByCode\License\License_Service::allows_brand_margin() ) {
			$this->redirect_supplier_tab( $id, 'overview' );
		}

		$settings                   = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$settings['brand_margins'] = $this->collect_brand_margins();

		$saved = $this->repository->save(
			array(
				'id'          => $id,
				'slug'        => sanitize_key( (string) ( $existing['slug'] ?? '' ) ),
				'name'        => (string) ( $existing['name'] ?? '' ),
				'credentials' => $this->repository->credentials( $id ),
				'status'      => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'  => (string) ( $existing['last_error'] ?? '' ),
				'settings'    => $settings,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'brands', $saved->get_error_message() );
		}

		$this->redirect_supplier_tab( $id, 'brands', '', true );
	}

	/**
	 * @return array<string, array{label: string, margin: float, margin_set: bool}>
	 */
	private function collect_brand_margins(): array {
		$raw = isset( $_POST['cbc_brand'] ) && is_array( $_POST['cbc_brand'] ) ? wp_unslash( $_POST['cbc_brand'] ) : array();

		return Brands::from_post( $raw );
	}

	/**
	 * Catalog matches for one article-margin exception.
	 */
	public function ajax_article_search(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$id       = (int) ( $_POST['supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač nije pronađen.', 'connect-by-code' ) ), 404 );
		}

		$meta  = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();
		$query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';

		wp_send_json_success(
			array(
				'articles' => Articles::search( sanitize_key( (string) ( $existing['slug'] ?? '' ) ), $meta, $query ),
			)
		);
	}

	/**
	 * Save per-article margins without hitting the supplier API.
	 */
	public function save_articles(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		if ( ! \ConnectByCode\License\License_Service::allows_article_margin() ) {
			$this->redirect_supplier_tab( $id, 'overview' );
		}

		$settings                     = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$settings['article_margins'] = $this->collect_article_margins();

		$saved = $this->repository->save(
			array(
				'id'          => $id,
				'slug'        => sanitize_key( (string) ( $existing['slug'] ?? '' ) ),
				'name'        => (string) ( $existing['name'] ?? '' ),
				'credentials' => $this->repository->credentials( $id ),
				'status'      => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'  => (string) ( $existing['last_error'] ?? '' ),
				'settings'    => $settings,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'articles', $saved->get_error_message() );
		}

		$this->redirect_supplier_tab( $id, 'articles', '', true );
	}

	/**
	 * @return array<string, array{label: string, margin: float, margin_set: bool, image: string}>
	 */
	private function collect_article_margins(): array {
		$raw = isset( $_POST['cbc_article'] ) && is_array( $_POST['cbc_article'] ) ? wp_unslash( $_POST['cbc_article'] ) : array();

		return Articles::from_post( $raw );
	}

	/**
	 * Save field mapping without hitting the supplier API.
	 */
	public function save_fields(): void {
		if ( ! Plugin_Settings::user_can() ) {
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
	 * Save default margin, min profit, VAT and rounding.
	 */
	public function save_pricing(): void {
		if ( ! Plugin_Settings::user_can() ) {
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
		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$settings = array_merge( $settings, $this->collect_pricing_settings() );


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
			$this->redirect_supplier_tab( $id, 'pricing', $saved->get_error_message() );
		}

		$this->redirect_supplier_tab( $id, 'pricing', '', true );
	}

	/**
	 * Display name and enabled flag. Does not touch mappings or credentials.
	 */
	public function save_settings(): void {
		if ( ! Plugin_Settings::user_can() ) {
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
		$supplier = $this->registry->get( $slug );
		$fallback = $supplier ? $supplier->label() : $slug;
		$name     = sanitize_text_field( (string) wp_unslash( $_POST['cbc_supplier_name'] ?? '' ) );

		if ( '' === $name ) {
			$name = (string) ( $existing['name'] ?? $fallback );
		}

		$settings             = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();
		$was_enabled          = self::is_enabled( $settings );
		$settings['enabled']  = ! empty( $_POST['cbc_enabled'] );
		$settings['sku_prefix'] = self::sanitize_sku_prefix(
			(string) wp_unslash( $_POST['cbc_sku_prefix'] ?? ( $settings['sku_prefix'] ?? '' ) )
		);
		$settings['removed_category_action'] = self::sanitize_supplier_removed_category_action(
			(string) wp_unslash( $_POST['cbc_removed_category_action'] ?? 'inherit' )
		);
		$last_error           = (string) ( $existing['last_error'] ?? '' );

		$saved = $this->repository->save(
			array(
				'id'           => $id,
				'slug'         => $slug,
				'name'         => $name,
				'credentials'  => $this->repository->credentials( $id ),
				'status'       => $this->status_from_enabled( $settings['enabled'], $last_error ),
				'last_error'   => $last_error,
				'catalog_meta' => is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array(),
				'settings'     => $settings,
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'settings', $saved->get_error_message() );
		}

		if ( $was_enabled !== (bool) $settings['enabled'] ) {
			$log_row = array(
				'id'   => $id,
				'slug' => $slug,
				'name' => $name,
			);

			if ( $settings['enabled'] ) {
				$this->log_event(
					$log_row,
					'supplier.resumed',
					sprintf(
						/* translators: %s: supplier name */
						__( 'Sinkronizacija za %s je uključena.', 'connect-by-code' ),
						$name
					)
				);
			} else {
				$this->log_event(
					$log_row,
					'supplier.paused',
					sprintf(
						/* translators: %s: supplier name */
						__( 'Sinkronizacija za %s je pauzirana.', 'connect-by-code' ),
						$name
					)
				);
			}
		}

		Scheduler::sync_supplier( $id );

		$this->redirect_supplier_tab( $id, 'settings', '', true );
	}

	/**
	 * Drop local catalog files; keep category/field mappings.
	 */
	public function clear_catalog(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$id       = (int) ( $_POST['cbc_supplier_id'] ?? 0 );
		$existing = $id > 0 ? $this->repository->get( $id ) : null;

		if ( ! $existing ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect-by-code-suppliers' ) );
			exit;
		}

		$slug         = sanitize_key( (string) ( $existing['slug'] ?? '' ) );
		$catalog_meta = is_array( $existing['catalog_meta'] ?? null ) ? $existing['catalog_meta'] : array();

		Catalog_Store::purge_slug( $slug, $catalog_meta );

		$saved = $this->repository->save(
			array(
				'id'           => $id,
				'slug'         => $slug,
				'name'         => (string) ( $existing['name'] ?? $slug ),
				'credentials'  => $this->repository->credentials( $id ),
				'status'       => (string) ( $existing['status'] ?? Supplier_Repository::STATUS_INACTIVE ),
				'last_error'   => (string) ( $existing['last_error'] ?? '' ),
				'catalog_meta' => $this->strip_catalog_cache( $catalog_meta ),
				'settings'     => is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array(),
			)
		);

		if ( is_wp_error( $saved ) ) {
			$this->redirect_supplier_tab( $id, 'settings', $saved->get_error_message() );
		}

		$this->log_event(
			array(
				'id'   => $id,
				'slug' => $slug,
				'name' => (string) ( $existing['name'] ?? $slug ),
			),
			'catalog.cleared',
			sprintf(
				/* translators: %s: supplier name */
				__( 'Predmemorija kataloga za %s je obrisana.', 'connect-by-code' ),
				(string) ( $existing['name'] ?? $slug )
			)
		);

		$this->redirect_supplier_tab( $id, 'settings', '', false, array( 'cbc_cleared' => '1' ) );
	}

	/**
	 * Remove the supplier row and its local catalog cache.
	 */
	public function delete_supplier(): void {
		if ( ! Plugin_Settings::user_can() ) {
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
		$name = (string) ( $existing['name'] ?? $slug );

		$this->log_event(
			array(
				'id'   => $id,
				'slug' => $slug,
				'name' => $name,
			),
			'supplier.deleted',
			sprintf(
				/* translators: %s: supplier name */
				__( 'Dobavljač %s je obrisan.', 'connect-by-code' ),
				$name
			)
		);

		Scheduler::unschedule( $id );
		Offer_Matcher::remember_name( $id, $name );
		Offer_Matcher::retire( $slug, $id );
		$this->repository->delete( $id );
		Catalog_Store::purge_expired_slug( $slug );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'connect-by-code-suppliers',
					'cbc_deleted'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function is_enabled( array $settings ): bool {
		return ! array_key_exists( 'enabled', $settings ) || ! empty( $settings['enabled'] );
	}

	/**
	 * Badge on the suppliers table: pause flag and last_error, not a stale column.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function display_status( array $row ): string {
		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();

		if ( ! self::is_enabled( $settings ) ) {
			return Supplier_Repository::STATUS_INACTIVE;
		}

		return '' === trim( (string) ( $row['last_error'] ?? '' ) )
			? Supplier_Repository::STATUS_CONNECTED
			: Supplier_Repository::STATUS_ERROR;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{key: string, class: string, label: string}
	 */
	public static function display_status_view( array $row ): array {
		$key  = self::display_status( $row );
		$badges = array(
			Supplier_Repository::STATUS_CONNECTED => array(
				'key'   => Supplier_Repository::STATUS_CONNECTED,
				'class' => 'is-active',
				'label' => __( 'Aktivan', 'connect-by-code' ),
			),
			Supplier_Repository::STATUS_ERROR     => array(
				'key'   => Supplier_Repository::STATUS_ERROR,
				'class' => 'is-error',
				'label' => __( 'Greška', 'connect-by-code' ),
			),
			Supplier_Repository::STATUS_INACTIVE  => array(
				'key'   => Supplier_Repository::STATUS_INACTIVE,
				'class' => 'is-inactive',
				'label' => __( 'Neaktivan', 'connect-by-code' ),
			),
		);

		return $badges[ $key ] ?? $badges[ Supplier_Repository::STATUS_INACTIVE ];
	}

	/**
	 * Connection health without unpausing a disabled supplier.
	 *
	 * @param array<string, mixed> $existing
	 */
	private function health_status( array $existing, bool $ok ): string {
		$settings = is_array( $existing['settings'] ?? null ) ? $existing['settings'] : array();

		if ( ! self::is_enabled( $settings ) ) {
			return Supplier_Repository::STATUS_INACTIVE;
		}

		return $ok ? Supplier_Repository::STATUS_CONNECTED : Supplier_Repository::STATUS_ERROR;
	}

	private function status_from_enabled( bool $enabled, string $last_error ): string {
		if ( ! $enabled ) {
			return Supplier_Repository::STATUS_INACTIVE;
		}

		return '' === $last_error
			? Supplier_Repository::STATUS_CONNECTED
			: Supplier_Repository::STATUS_ERROR;
	}

	/**
	 * Keep user mappings; drop indexed catalog payload.
	 *
	 * @param array<string, mixed> $meta
	 * @return array<string, mixed>
	 */
	private function strip_catalog_cache( array $meta ): array {
		return array(
			'selections' => is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array(),
		);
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
	private function redirect_supplier_tab( int $id, string $tab, string $error = '', bool $saved = false, array $extra = array() ): void {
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

		foreach ( $extra as $key => $value ) {
			$args[ sanitize_key( (string) $key ) ] = $value;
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
	 * Woo targets that must be mapped for matching and product content.
	 *
	 * @return array<string, string> slug => label
	 */
	public static function required_woo_fields(): array {
		return array(
			'name'             => __( 'Naziv', 'connect-by-code' ),
			'regular_price'    => __( 'Cijena', 'connect-by-code' ),
			'global_unique_id' => __( 'EAN / GTIN', 'connect-by-code' ),
			'stock'            => __( 'Zaliha', 'connect-by-code' ),
		);
	}

	/**
	 * Draft created by Pripremi katalog before the wizard finishes mappings.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function is_wizard_incomplete( array $row ): bool {
		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();

		return ! empty( $settings['wizard_incomplete'] );
	}

	/**
	 * Core WooCommerce product fields for the mapping dropdown.
	 *
	 * @return array<int, array{slug: string, name: string, group: string, required: bool}>
	 */
	public static function wc_product_fields(): array {
		$named = array(
			'sku'               => __( 'Šifra (SKU)', 'connect-by-code' ),
			'name'              => __( 'Naziv', 'connect-by-code' ),
			'description'       => __( 'Opis', 'connect-by-code' ),
			'short_description' => __( 'Kratki opis', 'connect-by-code' ),
			'brand'             => __( 'Brend', 'connect-by-code' ),
			'tags'              => __( 'Oznake (tagovi)', 'connect-by-code' ),
			'global_unique_id'  => __( 'EAN / GTIN', 'connect-by-code' ),
			'regular_price'     => __( 'Cijena', 'connect-by-code' ),
			'sale_price'        => __( 'Akcijska cijena', 'connect-by-code' ),
			'stock'             => __( 'Zaliha', 'connect-by-code' ),
			'weight'            => __( 'Težina', 'connect-by-code' ),
			'length'            => __( 'Duljina (cm)', 'connect-by-code' ),
			'width'             => __( 'Širina (cm)', 'connect-by-code' ),
			'height'            => __( 'Visina (cm)', 'connect-by-code' ),
			'specifications'    => __( 'Tablica atributa', 'connect-by-code' ),
		);

		$required = self::required_woo_fields();
		$out      = array();

		foreach ( $named as $slug => $name ) {
			$out[] = array(
				'slug'     => $slug,
				'name'     => $name,
				'group'    => 'product',
				'required' => isset( $required[ $slug ] ),
			);
		}

		return $out;
	}

	/**
	 * Product fields first, then global WooCommerce attribute taxonomies.
	 *
	 * @return array<int, array{slug: string, name: string, group: string, required: bool}>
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
				'slug'     => $slug,
				'name'     => '' !== $name ? $name : $slug,
				'group'    => 'attribute',
				'required' => false,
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
		if ( ! Plugin_Settings::user_can() ) {
			wp_die( esc_html__( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ), 403 );
		}

		check_admin_referer( self::NONCE, 'cbc_nonce' );

		$slug     = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$supplier = $this->registry->get( $slug );

		if ( ! $supplier ) {
			$this->redirect_back( $slug, __( 'Odaberi dobavljača.', 'connect-by-code' ) );
		}

		$credentials = $this->merge_draft_files( $slug, $this->collect_credentials( $slug ) );
		$by_slug     = $this->repository->find_by_slug( $slug );

		if ( is_array( $by_slug ) && ! self::is_wizard_incomplete( $by_slug ) ) {
			$this->redirect_back( $slug, __( 'Ovaj dobavljač je već dodan.', 'connect-by-code' ) );
		}

		if ( ! $this->repository->slot_open_for( $slug ) ) {
			$this->redirect_supplier_limit();
		}

		if ( is_array( $by_slug ) ) {
			$this->repository->delete( (int) ( $by_slug['id'] ?? 0 ) );
		}

		$prepared = $supplier->prepare_credentials( $credentials );

		if ( is_wp_error( $prepared ) ) {
			$this->redirect_back( $slug, $prepared->get_error_message() );
		}

		if ( ! $this->recently_tested( $slug, $credentials ) ) {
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

		$mapping_error = $this->field_mapping_error();

		if ( '' !== $mapping_error ) {
			$this->redirect_back( $slug, $mapping_error );
		}

		$catalog_meta = $this->wizard_catalog( $slug );

		if ( ! is_array( $catalog_meta ) ) {
			$this->redirect_back( $slug, __( 'Pripremite katalog prije spremanja.', 'connect-by-code' ) );
		}

		$catalog_meta['selections']      = $this->collect_category_selections();
		$catalog_meta['prepared_unused'] = 1;

		$settings = $this->collect_settings();
		unset( $settings['wizard_incomplete'] );
		$is_new   = true;

		$saved = $this->repository->save(
			array(
				'id'             => 0,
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

		Offer_Matcher::adopt( $slug, (int) $saved );

		if ( $is_new ) {
			$this->log_event(
				array(
					'id'   => (int) $saved,
					'slug' => $slug,
					'name' => $supplier->label(),
				),
				'supplier.created',
				sprintf(
					/* translators: %s: supplier name */
					__( 'Dobavljač %s je dodan.', 'connect-by-code' ),
					$supplier->label()
				)
			);
		}

		$this->forget_wizard_progress( $slug );

		Scheduler::sync_supplier( (int) $saved );

		$after = sanitize_key( (string) ( $_POST['cbc_after_save'] ?? 'later' ) );

		if ( 'sync' === $after ) {
			Scheduler::enqueue( (int) $saved, 'catalog', false );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'     => 'connect-by-code',
						'cbc_sync' => (int) $saved,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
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
	 * Remember a passing test so Spremi does not call the supplier again.
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function remember_successful_test( string $slug, array $credentials, ?int $ttl = null ): void {
		set_transient(
			$this->tested_transient_key( $slug ),
			$this->credentials_fingerprint( $slug, $credentials ),
			$ttl ?? ( 2 * HOUR_IN_SECONDS )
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

	private function wizard_catalog_key( string $slug ): string {
		return 'cbc_wizcat_' . get_current_user_id() . '_' . $slug;
	}

	/**
	 * Catalog from Pripremi katalog, kept until the wizard finishes. Not a supplier row.
	 *
	 * @param array<string, mixed> $index
	 */
	private function remember_wizard_catalog( string $slug, array $index, int $ttl = HOUR_IN_SECONDS ): void {
		set_transient( $this->wizard_catalog_key( $slug ), $index, max( 1, $ttl ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function wizard_catalog( string $slug ): ?array {
		$stored = get_transient( $this->wizard_catalog_key( $slug ) );

		return is_array( $stored ) ? $stored : null;
	}

	/**
	 * First product for the wizard sidebar. Read from the file already on disk.
	 *
	 * @param array<string, mixed> $catalog
	 * @return array<string, mixed>
	 */
	private function catalog_for_browser( array $catalog ): array {
		$xml = (string) ( $catalog['sample_xml'] ?? '' );

		if ( '' === $xml ) {
			$products = (string) ( $catalog['products_file'] ?? '' );

			if ( '' !== $products && is_readable( $products ) ) {
				$xml = Indexer::msan_first_product_xml( $products );
			}
		}

		if ( '' === $xml ) {
			$cache = (string) ( $catalog['cache_file'] ?? '' );

			if ( '' !== $cache && is_readable( $cache ) ) {
				$xml = Indexer::first_element_xml( $cache );
			}
		}

		$fields = is_array( $catalog['sample_fields'] ?? null ) ? $catalog['sample_fields'] : array();
		$price  = (string) ( $catalog['price_file'] ?? '' );

		if ( '' === $price || ! Indexer::is_microline_price_file( $price ) ) {
			$cache = (string) ( $catalog['cache_file'] ?? '' );
			$maybe = '' !== $cache ? preg_replace( '/\.xml$/', '.price', $cache ) : '';
			$price = is_string( $maybe ) && Indexer::is_microline_price_file( $maybe ) ? $maybe : '';
		}

		if ( '' !== $price ) {
			$fields = Indexer::microline_brand_sample( $fields, $price );
		}

		$asbis = false;

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && 'WIC' === (string) ( $field['key'] ?? '' ) ) {
				$asbis = true;
				break;
			}
		}

		if ( $asbis ) {
			$fields = Indexer::asbis_with_name_field( Indexer::label_asbis_fields( $fields ) );
		}

		$out                  = $catalog;
		$out['sample_fields'] = Indexer::drop_category_fields( $fields );
		unset( $out['sample_xml'] );
		$out['sample_tree'] = Indexer::viewer_tree( $xml, $fields );

		return $out;
	}

	private function wizard_draft_key( string $slug ): string {
		return 'cbc_wizdraft_' . get_current_user_id() . '_' . $slug;
	}

	/**
	 * Wizard progress for one supplier. The hour starts at the last real download and does not slide.
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function remember_wizard_draft( string $slug, array $credentials, int $expires_at, bool $replaced ): string {
		$ttl = $expires_at - time();

		if ( $ttl < 1 ) {
			$expires_at = time() + 1;
			$ttl        = 1;
		}

		$stored   = $replaced ? null : get_transient( $this->wizard_draft_key( $slug ) );
		$existing = is_array( $stored ) && (int) ( $stored['expires_at'] ?? 0 ) > time() ? $stored : null;

		if ( is_array( $existing ) ) {
			$existing['credentials'] = $credentials;
			$existing['expires_at']  = $expires_at;
			$existing['updated_at']  = time();
			$this->store_wizard_draft( $slug, $existing, $ttl );

			return (string) ( $existing['token'] ?? '' );
		}

		$token = wp_generate_password( 16, false, false );

		$this->store_wizard_draft(
			$slug,
			array(
				'token'       => $token,
				'step'        => 3,
				'expires_at'  => $expires_at,
				'updated_at'  => time(),
				'has_choices' => false,
				'credentials' => $credentials,
				'choices'     => array(),
			),
			$ttl
		);

		return $token;
	}

	/**
	 * Same 1h floor as Runner: reuse disk when fresh or last attempt is inside the hour.
	 *
	 * @param array<string, mixed>      $credentials
	 * @param array<string, mixed>|null $existing
	 * @return array{index: array<string, mixed>|\WP_Error, downloaded: bool}
	 */
	private function index_with_quota( $supplier, string $slug, array $credentials, ?array $existing, string $scope ): array {
		$scope = in_array( $scope, array( 'categories', 'fields' ), true ) ? $scope : 'all';
		$row   = $this->quota_row( $existing, $slug );
		$token = Catalog_Progress::sanitize_token( (string) ( $credentials['_progress'] ?? '' ) );

		if ( '' !== $token && get_transient( 'cbc_go_' . $token ) ) {
			$indexing = 'index' === (string) get_transient( 'cbc_idxphase_' . $token );

			if ( ! $indexing ) {
				set_transient( 'cbc_dl_' . $token, '1', 2 * HOUR_IN_SECONDS );
			}

			Catalog_Progress::set(
				$token,
				array(
					'phase'   => $indexing ? Catalog_Progress::PHASE_INDEXING : Catalog_Progress::PHASE_DOWNLOADING,
					'message' => $indexing
						? __( 'Indeksiram katalog…', 'connect-by-code' )
						: __( 'Preuzimam katalog…', 'connect-by-code' ),
				)
			);

			$index = $supplier->index_catalog( $credentials, ! $indexing, $scope );

			return array(
				'index'      => $index,
				'downloaded' => ! is_wp_error( $index ) && ( ! $indexing || get_transient( 'cbc_dl_' . $token ) ),
			);
		}

		if ( '' !== $token ) {
			Catalog_Progress::set(
				$token,
				array(
					'phase'   => Catalog_Progress::PHASE_CONNECTING,
					'message' => __( 'Pripremam katalog…', 'connect-by-code' ),
				)
			);
		}

		if ( ! is_array( $existing ) ) {
			Catalog_Store::purge_expired_slug( $slug );
		}

		if ( null !== $this->fresh_catalog_mtime( $slug, $credentials, $scope ) ) {
			if ( '' !== $token ) {
				Catalog_Progress::set(
					$token,
					array(
						'phase'   => Catalog_Progress::PHASE_REUSING,
						'message' => __( 'Učitavam katalog…', 'connect-by-code' ),
					)
				);
			}

			Catalog_Store::forget_index( $slug, $credentials );

			return array(
				'index'      => $supplier->index_catalog( $credentials, false, $scope ),
				'downloaded' => false,
			);
		}

		$may = Quotas::may_download( $slug, 'catalog', $row );

		if ( ! $may ) {
			if ( $this->catalog_on_disk( $slug, $credentials, $scope ) ) {
				if ( '' !== $token ) {
					Catalog_Progress::set(
						$token,
						array(
							'phase'   => Catalog_Progress::PHASE_REUSING,
							'message' => __( 'Učitavam katalog…', 'connect-by-code' ),
						)
					);
				}

				Catalog_Store::forget_index( $slug, $credentials );

				return array(
					'index'      => $supplier->index_catalog( $credentials, false, $scope ),
					'downloaded' => false,
				);
			}

			return array(
				'index'      => new \WP_Error(
					'cbc_sync_quota',
					__( 'Katalog se trenutno ne može preuzeti. Pokušaj ponovno kasnije.', 'connect-by-code' )
				),
				'downloaded' => false,
			);
		}

		if ( '' !== $token ) {
			Catalog_Progress::set(
				$token,
				array(
					'phase'   => Catalog_Progress::PHASE_CONNECTING,
					'message' => __( 'Preuzimam katalog…', 'connect-by-code' ),
				)
			);
		}

		Quotas::mark_attempt( Quotas::endpoint_key( $slug, 'catalog' ) );

		if ( '' !== $token ) {
			set_transient( 'cbc_dl_' . $token, '1', 2 * HOUR_IN_SECONDS );
		}

		$index = $supplier->index_catalog( $credentials, true, $scope );
		Quotas::release_guard( $slug, 'catalog' );

		return array(
			'index'      => $index,
			'downloaded' => ! is_wp_error( $index ),
		);
	}

	/**
	 * @param array<string, mixed>|null $existing
	 * @return array<string, mixed>
	 */
	private function quota_row( ?array $existing, string $slug ): array {
		$meta = is_array( $existing ) && is_array( $existing['catalog_meta'] ?? null )
			? $existing['catalog_meta']
			: array();

		if ( array() === $meta ) {
			$draft = $this->wizard_catalog( $slug );
			$meta  = is_array( $draft ) ? $draft : array();
		}

		return array(
			'id'           => is_array( $existing ) ? (int) ( $existing['id'] ?? 0 ) : 0,
			'slug'         => $slug,
			'name'         => is_array( $existing ) ? (string) ( $existing['name'] ?? '' ) : '',
			'catalog_meta' => $meta,
			'settings'     => is_array( $existing ) && is_array( $existing['settings'] ?? null )
				? $existing['settings']
				: array(),
		);
	}

	/**
	 * Mtime of a real catalog younger than one hour for these credentials.
	 * Null means the next prepare or refresh should download again.
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function fresh_catalog_mtime( string $slug, array $credentials, string $scope ): ?int {
		return $this->catalog_file_mtime( $slug, $credentials, $scope, true );
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function catalog_on_disk( string $slug, array $credentials, string $scope ): bool {
		return null !== $this->catalog_file_mtime( $slug, $credentials, $scope, false );
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function catalog_file_mtime( string $slug, array $credentials, string $scope, bool $fresh_only ): ?int {
		$scope = in_array( $scope, array( 'categories', 'fields' ), true ) ? $scope : 'all';
		$file  = function ( string $ext ) use ( $slug, $credentials ): string {
			$path = Catalog_Store::path( $slug, Catalog_Store::fingerprint( $slug, $credentials ), $ext );

			return is_string( $path ) ? $path : '';
		};

		if ( 'asbis' === $slug ) {
			return $this->real_catalog_mtime( $file( 'xml' ), array( '<PRICE' ), 256, $fresh_only );
		}

		if ( 'also' === $slug ) {
			return $this->real_catalog_mtime( $file( 'xml' ), array( '<viewCustomerDiscount' ), 1024, $fresh_only );
		}

		if ( 'microline' === $slug ) {
			return $this->real_catalog_mtime( $file( 'xml' ), array( '<item', '<ITEM' ), 256, $fresh_only );
		}

		if ( 'msan' === $slug ) {
			$categories = $this->real_catalog_mtime( $file( 'xml' ), array( 'Category', '<Table' ), 64, $fresh_only );
			$products   = $this->real_catalog_mtime( $file( 'plist' ), array( '<ProductCode>' ), 256, $fresh_only );

			if ( 'categories' === $scope ) {
				return $categories;
			}

			if ( 'fields' === $scope ) {
				return $products;
			}

			if ( null === $categories || null === $products ) {
				return null;
			}

			return min( $categories, $products );
		}

		return null;
	}

	/**
	 * @param array<int, string> $markers
	 */
	private function real_catalog_mtime( string $path, array $markers, int $min_bytes, bool $fresh_only = true ): ?int {
		if ( '' === $path || ! is_file( $path ) || filesize( $path ) <= $min_bytes ) {
			return null;
		}

		$mtime = filemtime( $path );

		if ( false === $mtime || ( $fresh_only && ( time() - (int) $mtime ) >= HOUR_IN_SECONDS ) ) {
			return null;
		}

		if ( Http::looks_like_feed_error( $path ) ) {
			return null;
		}

		foreach ( $markers as $marker ) {
			if ( Http::file_contains( $path, $marker ) ) {
				return (int) $mtime;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $draft
	 */
	private function store_wizard_draft( string $slug, array $draft, int $ttl ): void {
		if ( $ttl < 1 ) {
			$this->forget_wizard_progress( $slug );
			return;
		}

		set_transient( $this->wizard_draft_key( $slug ), $draft, $ttl );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function wizard_draft( string $slug ): ?array {
		$stored = get_transient( $this->wizard_draft_key( $slug ) );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		$expires = (int) ( $stored['expires_at'] ?? 0 );

		if ( $expires > 0 && $expires <= time() ) {
			$this->forget_wizard_progress( $slug );
			return null;
		}

		$catalog = $this->wizard_catalog( $slug );

		if ( ! is_array( $catalog ) || array() === $catalog ) {
			$this->forget_wizard_progress( $slug );
			return null;
		}

		return $stored;
	}

	private function forget_wizard_progress( string $slug ): void {
		delete_transient( $this->wizard_draft_key( $slug ) );
		delete_transient( $this->wizard_catalog_key( $slug ) );
		delete_transient( $this->tested_transient_key( $slug ) );
	}

	/**
	 * @return array<int, string>
	 */
	private function file_credential_names( string $slug ): array {
		$supplier = $this->registry->get( $slug );
		$names    = array();

		if ( ! $supplier ) {
			return $names;
		}

		foreach ( $supplier->credential_fields() as $field ) {
			if ( 'file' !== (string) ( $field['type'] ?? '' ) ) {
				continue;
			}

			$name = sanitize_key( (string) ( $field['name'] ?? '' ) );

			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Keep a certificate that cannot be put back into a file input.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>
	 */
	private function merge_draft_files( string $slug, array $credentials ): array {
		$draft = $this->wizard_draft( $slug );

		if ( ! is_array( $draft ) ) {
			return $credentials;
		}

		$stored = is_array( $draft['credentials'] ?? null ) ? $draft['credentials'] : array();

		foreach ( $this->file_credential_names( $slug ) as $name ) {
			$current = (string) ( $credentials[ $name ] ?? '' );
			$kept    = (string) ( $stored[ $name ] ?? '' );

			if ( '' === $current && '' !== $kept ) {
				$credentials[ $name ] = $kept;
			}
		}

		return $credentials;
	}

	/**
	 * Draft the add-supplier screen should reopen, plus the step of every live draft.
	 *
	 * @return array{draft: array<string, mixed>|null, steps: array<string, int>}
	 */
	public function resume_for_script( string $preferred = '' ): array {
		$steps   = array();
		$best    = null;
		$best_at = -1;

		foreach ( $this->registry->all() as $supplier ) {
			$slug   = $supplier->id();
			$public = $this->public_wizard_draft( $slug );

			if ( ! is_array( $public ) ) {
				continue;
			}

			$steps[ $slug ] = (int) $public['step'];
			$raw            = $this->wizard_draft( $slug );
			$at             = is_array( $raw ) ? (int) ( $raw['updated_at'] ?? 0 ) : 0;

			if ( '' !== $preferred && $slug === $preferred ) {
				$best    = $public;
				$best_at = PHP_INT_MAX;
				continue;
			}

			if ( PHP_INT_MAX === $best_at || $at < $best_at ) {
				continue;
			}

			$best    = $public;
			$best_at = $at;
		}

		return array(
			'draft' => $best,
			'steps' => array() === $steps ? new \stdClass() : $steps,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function public_wizard_draft( string $slug ): ?array {
		$draft    = $this->wizard_draft( $slug );
		$catalog  = $this->wizard_catalog( $slug );
		$supplier = $this->registry->get( $slug );

		if ( ! is_array( $draft ) || ! is_array( $catalog ) || ! $supplier ) {
			return null;
		}

		$files         = $this->file_credential_names( $slug );
		$stored        = is_array( $draft['credentials'] ?? null ) ? $draft['credentials'] : array();
		$credentials   = array();
		$stored_files  = array();

		foreach ( $stored as $key => $value ) {
			$key = sanitize_key( (string) $key );

			if ( in_array( $key, $files, true ) ) {
				if ( '' !== (string) $value ) {
					$stored_files[] = $key;
				}
				continue;
			}

			$credentials[ $key ] = (string) $value;
		}

		$choices = is_array( $draft['choices'] ?? null ) ? $draft['choices'] : array();

		return array(
			'supplier'      => $slug,
			'supplier_id'   => 0,
			'label'         => $supplier->label(),
			'connection'    => $supplier->connection_type(),
			'logo'          => CBC_URL . 'assets/img/suppliers/' . $supplier->logo(),
			'step'          => max( 2, min( 4, (int) ( $draft['step'] ?? 3 ) ) ),
			'token'         => (string) ( $draft['token'] ?? '' ),
			'has_choices'   => ! empty( $draft['has_choices'] ),
			'catalog'       => $this->catalog_for_browser( $catalog ),
			'wc_categories' => self::wc_categories(),
			'wc_fields'     => self::wc_fields(),
			'credentials'   => $credentials,
			'stored_files'  => $stored_files,
			'choices'       => $this->public_draft_choices( $choices ),
		);
	}

	/**
	 * Lists, not maps, so numeric category ids survive JSON.
	 *
	 * @param array<string, mixed> $choices
	 * @return array<string, mixed>
	 */
	private function public_draft_choices( array $choices ): array {
		$categories = array();

		foreach ( (array) ( $choices['categories'] ?? array() ) as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$row['id']    = (string) $id;
			$categories[] = $row;
		}

		$fields = array();

		foreach ( (array) ( $choices['fields'] ?? array() ) as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$row['key'] = (string) $key;
			$fields[]   = $row;
		}

		$stock  = is_array( $choices['stock'] ?? null ) ? $choices['stock'] : array();
		$rows   = array();

		foreach ( (array) ( $stock['stock_values'] ?? array() ) as $value => $status ) {
			$rows[] = array(
				'value'  => (string) $value,
				'status' => (string) $status,
			);
		}

		$stock['stock_rows'] = $rows;

		return array(
			'categories' => $categories,
			'fields'     => $fields,
			'pricing'    => is_array( $choices['pricing'] ?? null ) ? $choices['pricing'] : array(),
			'sku_prefix' => (string) ( $choices['sku_prefix'] ?? '' ),
			'stock'      => $stock,
		);
	}

	public function ajax_save_wizard_draft(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$slug  = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';
		$token = isset( $_POST['cbc_draft_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cbc_draft_token'] ) ) : '';
		$draft = $this->wizard_draft( $slug );

		if ( ! is_array( $draft ) || '' === $token || ! hash_equals( (string) ( $draft['token'] ?? '' ), $token ) ) {
			wp_send_json_error( array( 'message' => __( 'Nacrt je istekao.', 'connect-by-code' ) ) );
		}

		$remaining = (int) ( $draft['expires_at'] ?? 0 ) - time();

		if ( $remaining < 1 ) {
			$this->forget_wizard_progress( $slug );
			wp_send_json_error( array( 'message' => __( 'Nacrt je istekao.', 'connect-by-code' ) ) );
		}

		$step = (int) ( $_POST['cbc_wizard_step'] ?? 0 );

		if ( $step < 2 || $step > 5 ) {
			$step = (int) ( $draft['step'] ?? 3 );
		}

		$draft['step']        = $step;
		$draft['updated_at']  = time();
		$draft['has_choices'] = true;
		$kept_brands = is_array( $draft['choices']['brands'] ?? null ) ? $draft['choices']['brands'] : array();
		$draft['choices']     = array(
			'categories' => $this->collect_category_selections(),
			'brands'     => \ConnectByCode\License\License_Service::allows_brand_margin() ? $this->collect_brand_margins() : $kept_brands,
			'fields'     => $this->collect_field_map(),
			'pricing'    => $this->collect_pricing_settings(),
			'sku_prefix' => $this->collect_sku_prefix()['sku_prefix'],
			'stock'      => $this->collect_stock_settings(),
		);

		$this->store_wizard_draft( $slug, $draft, $remaining );

		wp_send_json_success( array( 'step' => $step ) );
	}

	public function ajax_load_wizard_draft(): void {
		if ( ! Plugin_Settings::user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		$slug   = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : '';
		$public = $this->public_wizard_draft( $slug );

		if ( ! is_array( $public ) ) {
			wp_send_json_error( array( 'message' => __( 'Nacrt je istekao.', 'connect-by-code' ) ) );
		}

		wp_send_json_success( $public );
	}

	/**
	 * Stable hash of posted credentials (cookie is generated per request, so skip it).
	 *
	 * @param array<string, mixed> $credentials
	 */
	private function credentials_fingerprint( string $slug, array $credentials ): string {
		unset( $credentials['cookie'], $credentials['_progress'] );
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
	 * Selected field rows must have a WooCommerce target, including required product fields.
	 */
	private function field_mapping_error(): string {
		$raw    = isset( $_POST['cbc_field'] ) && is_array( $_POST['cbc_field'] ) ? wp_unslash( $_POST['cbc_field'] ) : array();
		$mapped = array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			if ( empty( $row['enabled'] ) ) {
				continue;
			}

			$woo = sanitize_key( (string) ( $row['woo'] ?? '' ) );

			if ( '' === $woo ) {
				return __( 'Odaberite WooCommerce polje za svako odabrano polje.', 'connect-by-code' );
			}

			$mapped[ $woo ] = true;
		}

		$missing = array();

		foreach ( self::required_woo_fields() as $slug => $label ) {
			if ( empty( $mapped[ $slug ] ) ) {
				$missing[] = $label;
			}
		}

		if ( array() !== $missing ) {
			return sprintf(
				/* translators: %s: comma-separated field labels */
				__( 'Mapirajte obavezna polja: %s.', 'connect-by-code' ),
				implode( ', ', $missing )
			);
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
			$raw_m    = $row['margin'] ?? '';
			$raw_m    = is_scalar( $raw_m ) ? trim( (string) $raw_m ) : '';
			$set      = '' !== $raw_m && is_numeric( $raw_m );

			$out[ $key ] = array(
				'selected'   => $selected,
				'enabled'    => $enabled,
				'term_id'    => (int) ( $row['term_id'] ?? 0 ),
				'margin'     => $set ? (float) $raw_m : null,
				'margin_set' => $set,
				'label'      => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * @return array<string, string>
	 */
	public static function catalog_sync_intervals(): array {
		return array(
			'1d'   => __( '1× dnevno', 'connect-by-code' ),
			'2d'   => __( '2× dnevno', 'connect-by-code' ),
			'week' => __( 'Tjedno', 'connect-by-code' ),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function price_sync_intervals(): array {
		return array(
			'2h' => __( 'svaka 2 sata', 'connect-by-code' ),
			'1h' => __( 'svaki sat', 'connect-by-code' ),
			'4d' => __( '4× dnevno', 'connect-by-code' ),
		);
	}

	public static function sanitize_sync_interval( string $raw, string $kind = 'catalog' ): string {
		$key      = sanitize_key( $raw );
		$allowed  = 'prices' === $kind ? self::price_sync_intervals() : self::catalog_sync_intervals();
		$plugin   = Plugin_Settings::get();
		$fallback = 'prices' === $kind ? (string) $plugin['sync_prices'] : (string) $plugin['sync_catalog'];

		if ( isset( $allowed[ $key ] ) ) {
			return $key;
		}

		return isset( $allowed[ $fallback ] ) ? $fallback : ( 'prices' === $kind ? '2h' : '1d' );
	}

	/**
	 * @return array<string, string>
	 */
	public static function product_status_labels(): array {
		return array(
			'draft'   => __( 'Skica', 'connect-by-code' ),
			'publish' => __( 'Objavljeno', 'connect-by-code' ),
		);
	}

	public static function sanitize_product_status( string $raw ): string {
		$key = sanitize_key( $raw );

		if ( isset( self::product_status_labels()[ $key ] ) ) {
			return $key;
		}

		$fallback = sanitize_key( (string) Plugin_Settings::get()['product_status'] );

		return isset( self::product_status_labels()[ $fallback ] ) ? $fallback : 'draft';
	}

	/**
	 * @return array<string, string>
	 */
	public static function missing_action_labels(): array {
		return array(
			'leave' => __( 'Ostavi kako je', 'connect-by-code' ),
			'draft' => __( 'Postavi kao skicu', 'connect-by-code' ),
			'trash' => __( 'Premjesti u smeće', 'connect-by-code' ),
		);
	}

	public static function sanitize_missing_action( string $raw ): string {
		$key = sanitize_key( $raw );

		return isset( self::missing_action_labels()[ $key ] ) ? $key : 'leave';
	}

	/**
	 * Products that belonged to a category the shop later unchecked.
	 *
	 * @return array<string, string>
	 */
	public static function removed_category_action_labels(): array {
		return array(
			'leave'  => __( 'Zadrži, bez ažuriranja', 'connect-by-code' ),
			'draft'  => __( 'Prebaci u skicu', 'connect-by-code' ),
			'delete' => __( 'Trajno obriši', 'connect-by-code' ),
		);
	}

	public static function sanitize_removed_category_action( string $raw ): string {
		$key = sanitize_key( $raw );

		return isset( self::removed_category_action_labels()[ $key ] ) ? $key : 'leave';
	}

	/**
	 * Supplier override. Empty and inherit both mean “use the plugin default”.
	 */
	public static function sanitize_supplier_removed_category_action( string $raw ): string {
		$key = sanitize_key( $raw );

		if ( '' === $key || 'inherit' === $key ) {
			return 'inherit';
		}

		return isset( self::removed_category_action_labels()[ $key ] ) ? $key : 'inherit';
	}

	public static function sanitize_sku_prefix( string $raw ): string {
		return substr( sanitize_text_field( $raw ), 0, 32 );
	}

	/**
	 * Default when the key was never saved: skip flags off, create new on.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function import_flag( array $settings, string $key, bool $default ): bool {
		if ( ! array_key_exists( $key, $settings ) ) {
			return $default;
		}

		return ! empty( $settings[ $key ] );
	}

	/**
	 * Connection, category and price-map checks for the shop sync table.
	 *
	 * @param array<string, mixed> $row
	 * @return array{paused: bool, connected: bool, selected: int, mapped: bool}
	 */
	public static function sync_readiness( array $row ): array {
		$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
		$catalog  = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$fields   = is_array( $catalog['sample_fields'] ?? null ) ? $catalog['sample_fields'] : array();
		$map      = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();
		$sample   = Calculator::sample_cost( $map, $fields );
		$paused   = ! self::is_enabled( $settings );
		$status   = sanitize_key( (string) ( $row['status'] ?? '' ) );
		$connected = $paused
			? ( '' === (string) ( $row['last_error'] ?? '' ) && '' !== (string) ( $row['last_tested_at'] ?? '' ) )
			: Supplier_Repository::STATUS_CONNECTED === $status;

		$items      = is_array( $catalog['categories'] ?? null ) ? $catalog['categories'] : array();
		$selections = is_array( $catalog['selections'] ?? null ) ? $catalog['selections'] : array();
		$has_map    = array() !== $selections;
		$selected   = 0;

		foreach ( $items as $item ) {
			$cat_id = (string) ( $item['id'] ?? $item['code'] ?? $item['label'] ?? '' );
			$sel    = is_array( $selections[ $cat_id ] ?? null ) ? $selections[ $cat_id ] : array();
			$on     = $has_map ? ! empty( $sel['enabled'] ) : false;
			$picked = $has_map
				? ( array_key_exists( 'selected', $sel ) ? ! empty( $sel['selected'] ) : $on )
				: false;

			if ( $picked ) {
				++$selected;
			}
		}

		return array(
			'paused'    => $paused,
			'connected' => $connected,
			'selected'  => $selected,
			'mapped'    => '' !== (string) ( $sample['key'] ?? '' ),
		);
	}

	/**
	 * Seed intervals from shop defaults. Live per-supplier schedule is edited on Sinkronizacija.
	 *
	 * @return array{sync_catalog: string, sync_prices: string}
	 */
	private function collect_sync_settings(): array {
		$plugin = Plugin_Settings::get();

		return array(
			'sync_catalog' => self::sanitize_sync_interval( (string) $plugin['sync_catalog'], 'catalog' ),
			'sync_prices'  => self::sanitize_sync_interval( (string) $plugin['sync_prices'], 'prices' ),
		);
	}

	/**
	 * @return array{sku_prefix: string}
	 */
	private function collect_sku_prefix(): array {
		return array(
			'sku_prefix' => self::sanitize_sku_prefix( (string) wp_unslash( $_POST['cbc_sku_prefix'] ?? '' ) ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_pricing_settings(): array {
		$out = array();

		foreach ( array(
			'margin'     => 'cbc_margin',
			'min_profit' => 'cbc_min_profit',
			'vat_rate'   => 'cbc_vat_rate',
		) as $key => $post_key ) {
			$raw = isset( $_POST[ $post_key ] ) ? trim( (string) wp_unslash( $_POST[ $post_key ] ) ) : '';
			$set = '' !== $raw && is_numeric( $raw );
			$out[ $key ]           = $set ? max( 0, (float) $raw ) : null;
			$out[ $key . '_set' ] = $set;
		}

		$round = isset( $_POST['cbc_rounding'] ) ? sanitize_key( (string) wp_unslash( $_POST['cbc_rounding'] ) ) : '';

		if ( '' === $round || 'inherit' === $round ) {
			$out['rounding']     = null;
			$out['rounding_set'] = false;
		} else {
			$out['rounding']     = Calculator::sanitize_rounding( $round );
			$out['rounding_set'] = true;
		}


		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function collect_settings(): array {
		return array_merge(
			$this->collect_pricing_settings(),
			$this->collect_sync_settings(),
			$this->collect_sku_prefix(),
			array(
				'field_map' => $this->collect_field_map(),
			),
			\ConnectByCode\License\License_Service::allows_brand_margin()
				? array( 'brand_margins' => $this->collect_brand_margins() )
				: array(),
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
		$used   = array();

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

			$enabled = ! empty( $row['enabled'] );

			if ( $enabled && '' !== $woo && self::is_product_field( $woo ) ) {
				if ( isset( $used[ $woo ] ) ) {
					$enabled = false;
					$woo     = '';
				} else {
					$used[ $woo ] = true;
				}
			}

			$map[ $field ] = array(
				'enabled' => $enabled,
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
	 * The plan has no free supplier slot. The wizard would only loop back here.
	 */
	private function redirect_supplier_limit(): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => 'connect-by-code-suppliers',
					'cbc_error' => rawurlencode( \ConnectByCode\License\License_Service::supplier_limit_message() ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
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
