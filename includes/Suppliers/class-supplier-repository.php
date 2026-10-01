<?php
/**
 * Read and write supplier rows.
 *
 * Credentials are encrypted at rest and only decrypted when a caller asks for
 * them explicitly, so listing suppliers never touches secrets.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\License\License_Service;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Supplier_Repository {

	public const STATUS_CONNECTED = 'connected';
	public const STATUS_ERROR     = 'error';
	public const STATUS_INACTIVE  = 'inactive';

	private function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'cbc_suppliers';
	}

	/**
	 * All suppliers, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			'SELECT * FROM ' . $this->table() . ' ORDER BY created_at DESC',
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( $this, 'hydrate' ), $rows );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . $this->table() . ' WHERE slug = %s LIMIT 1', $slug ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	public function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table() );
	}

	/**
	 * Broj dobavljača po statusu, uz ukupan zbroj.
	 *
	 * @return array{total: int, connected: int, error: int, inactive: int}
	 */
	public function status_counts(): array {
		global $wpdb;

		$counts = array(
			'total'     => 0,
			self::STATUS_CONNECTED => 0,
			self::STATUS_ERROR     => 0,
			self::STATUS_INACTIVE  => 0,
		);

		foreach ( $this->all() as $row ) {
			if ( \ConnectByCode\Admin\Wizard_Controller::is_wizard_incomplete( $row ) ) {
				continue;
			}

			$status = \ConnectByCode\Admin\Wizard_Controller::display_status( $row );
			++$counts['total'];

			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
		}

		return $counts;
	}

	/**
	 * A finished supplier already uses a slot. A new slug needs a free one.
	 */
	public function slot_open_for( string $slug = '' ): bool {
		$limit = License_Service::suppliers_limit();

		if ( $limit <= 0 ) {
			return false;
		}

		if ( '' !== $slug ) {
			$row = $this->find_by_slug( $slug );

			if ( is_array( $row ) && ! Wizard_Controller::is_wizard_incomplete( $row ) ) {
				return true;
			}
		}

		return (int) $this->status_counts()['total'] < $limit;
	}

	/**
	 * Zadnje provjere veze, najnovije prvo.
	 *
	 * Nema zasebne tablice logova — ovo su postojeći redci dobavljača kojima
	 * je veza barem jednom testirana.
	 *
	 * @return array<int, array{slug: string, name: string, status: string, message: string, tested_at: string}>
	 */
	public function recent_activity( int $limit = 4 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT slug, name, status, last_error, last_tested_at FROM ' . $this->table()
				. ' WHERE last_tested_at IS NOT NULL ORDER BY last_tested_at DESC LIMIT %d',
				max( 1, $limit )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'slug'      => (string) ( $row['slug'] ?? '' ),
					'name'      => (string) ( $row['name'] ?? '' ),
					'status'    => (string) ( $row['status'] ?? '' ),
					'message'   => (string) ( $row['last_error'] ?? '' ),
					'tested_at' => (string) ( $row['last_tested_at'] ?? '' ),
				);
			},
			$rows
		);
	}

	/**
	 * Vrijeme zadnje provjere veze bilo kojeg dobavljača.
	 */
	public function last_tested_at(): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			'SELECT MAX(last_tested_at) FROM ' . $this->table()
		);
	}

	/**
	 * Decrypted credentials for a stored supplier.
	 *
	 * @return array<string, mixed>
	 */
	public function credentials( int $id ): array {
		global $wpdb;

		$encrypted = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT credentials FROM ' . $this->table() . ' WHERE id = %d', $id )
		);

		return Crypto::decrypt_array( $encrypted );
	}

	/**
	 * Insert or update a supplier.
	 *
	 * @param array{id?: int, slug: string, name: string, credentials: array<string, mixed>, status?: string, last_error?: string} $data
	 * @return int|\WP_Error Saved row id.
	 */
	public function save( array $data ) {
		global $wpdb;

		$slug = sanitize_key( (string) ( $data['slug'] ?? '' ) );

		if ( '' === $slug ) {
			return new \WP_Error( 'cbc_repo_slug', __( 'Dobavljač nije određen.', 'connect-by-code' ) );
		}

		$now = current_time( 'mysql' );
		$id  = (int) ( $data['id'] ?? 0 );

		$row = array(
			'slug'        => $slug,
			'name'        => sanitize_text_field( (string) ( $data['name'] ?? $slug ) ),
			'credentials' => Crypto::encrypt_array( (array) ( $data['credentials'] ?? array() ) ),
			'status'      => sanitize_key( (string) ( $data['status'] ?? self::STATUS_INACTIVE ) ),
			'last_error'  => (string) ( $data['last_error'] ?? '' ),
			'updated_at'  => $now,
		);

		if ( isset( $data['last_tested_at'] ) ) {
			$row['last_tested_at'] = (string) $data['last_tested_at'];
		}

		if ( array_key_exists( 'catalog_meta', $data ) ) {
			$row['catalog_meta'] = wp_json_encode( (array) $data['catalog_meta'] );
		}

		if ( array_key_exists( 'settings', $data ) ) {
			$row['settings'] = wp_json_encode( (array) $data['settings'] );
		}

		if ( $id > 0 ) {
			$updated = $wpdb->update( $this->table(), $row, array( 'id' => $id ) );

			if ( false === $updated ) {
				return new \WP_Error( 'cbc_repo_update', __( 'Spremanje dobavljača nije uspjelo.', 'connect-by-code' ) );
			}

			return $id;
		}

		$row['created_at'] = $now;

		$inserted = $wpdb->insert( $this->table(), $row );

		if ( false === $inserted ) {
			return new \WP_Error( 'cbc_repo_insert', __( 'Spremanje dobavljača nije uspjelo.', 'connect-by-code' ) );
		}

		return (int) $wpdb->insert_id;
	}

	public function delete_incomplete(): void {
		foreach ( $this->all() as $row ) {
			if ( \ConnectByCode\Admin\Wizard_Controller::is_wizard_incomplete( $row ) ) {
				$this->delete( (int) ( $row['id'] ?? 0 ) );
			}
		}
	}

	public function delete( int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Record the outcome of a connection test.
	 */
	public function touch_connection( int $id, bool $ok, string $error = '', ?string $status = null ): void {
		global $wpdb;

		if ( null === $status ) {
			$status = $ok ? self::STATUS_CONNECTED : self::STATUS_ERROR;
		}

		$wpdb->update(
			$this->table(),
			array(
				'status'         => sanitize_key( $status ),
				'last_error'     => $ok ? '' : $error,
				'last_tested_at' => current_time( 'mysql' ),
				'updated_at'     => current_time( 'mysql' ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Normalise a raw DB row; credentials stay encrypted here on purpose.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		return array(
			'id'             => (int) ( $row['id'] ?? 0 ),
			'slug'           => (string) ( $row['slug'] ?? '' ),
			'name'           => (string) ( $row['name'] ?? '' ),
			'status'         => (string) ( $row['status'] ?? self::STATUS_INACTIVE ),
			'last_error'     => (string) ( $row['last_error'] ?? '' ),
			'last_tested_at' => $row['last_tested_at'] ?? null,
			'catalog_meta'   => self::decode_json( $row['catalog_meta'] ?? '' ),
			'settings'       => self::decode_json( $row['settings'] ?? '' ),
			'created_at'     => $row['created_at'] ?? null,
			'updated_at'     => $row['updated_at'] ?? null,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function decode_json( $raw ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}

		$raw = (string) $raw;

		if ( '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	}
}