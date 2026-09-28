<?php
/**
 * Shared helpers for supplier implementations.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

abstract class Abstract_Supplier implements Supplier_Interface {

	/**
	 * Most suppliers need no normalising beyond defaults.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function prepare_credentials( array $credentials ) {
		return $this->apply_defaults( $credentials );
	}

	/**
	 * Fill blank values from the field definitions.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>
	 */
	protected function apply_defaults( array $credentials ): array {
		foreach ( $this->credential_fields() as $field ) {
			$name = (string) ( $field['name'] ?? '' );

			if ( '' === $name || 'note' === ( $field['type'] ?? '' ) ) {
				continue;
			}

			$value = trim( (string) ( $credentials[ $name ] ?? '' ) );

			if ( '' === $value && isset( $field['default'] ) ) {
				$credentials[ $name ] = (string) $field['default'];
			}
		}

		return $credentials;
	}

	/**
	 * Trimmed credential value with a fallback.
	 *
	 * @param array<string, mixed> $credentials
	 */
	protected function value( array $credentials, string $key, string $fallback = '' ): string {
		$value = trim( (string) ( $credentials[ $key ] ?? '' ) );

		return '' !== $value ? $value : $fallback;
	}

	/**
	 * Fail fast when a required credential is empty.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<int, string>   $keys
	 * @return true|\WP_Error
	 */
	protected function require_values( array $credentials, array $keys ) {
		$missing = array();

		foreach ( $this->credential_fields() as $field ) {
			$name = (string) ( $field['name'] ?? '' );

			if ( ! in_array( $name, $keys, true ) ) {
				continue;
			}

			if ( '' === $this->value( $credentials, $name ) ) {
				$missing[] = (string) ( $field['label'] ?? $name );
			}
		}

		if ( empty( $missing ) ) {
			return true;
		}

		return new \WP_Error(
			'cbc_missing_credentials',
			sprintf(
				/* translators: %s: comma separated field labels */
				__( 'Nedostaju obavezna polja: %s.', 'connect-by-code' ),
				implode( ', ', $missing )
			)
		);
	}

	/**
	 * Decode a base64 upload coming from the wizard.
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error Binary contents, empty string when nothing was uploaded.
	 */
	protected function decode_upload( array $credentials, string $field ) {
		$raw = (string) ( $credentials[ $field ] ?? '' );

		if ( '' === $raw ) {
			return '';
		}

		$binary = base64_decode( $raw, true );

		if ( false === $binary || '' === $binary ) {
			return new \WP_Error(
				'cbc_upload_invalid',
				__( 'Učitana datoteka nije valjana.', 'connect-by-code' )
			);
		}

		return $binary;
	}

	/**
	 * Wizard overlay token — never persisted with credentials.
	 *
	 * @param array<string, mixed> $credentials
	 */
	protected function progress_token( array $credentials ): string {
		return \ConnectByCode\Support\Catalog_Progress::sanitize_token(
			(string) ( $credentials['_progress'] ?? '' )
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	protected function report_progress( array $credentials, string $phase, int $bytes = 0, int $total = 0 ): void {
		$token = $this->progress_token( $credentials );

		if ( '' !== $token ) {
			\ConnectByCode\Support\Catalog_Progress::set(
				$token,
				array(
					'phase' => $phase,
					'bytes' => $bytes,
					'total' => $total,
				)
			);
		}

		$this->note_sync_download( $credentials, $phase, $bytes, $total );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return callable(int, int): void|null
	 */
	protected function progress_callback( array $credentials, string $phase ) {
		$token   = $this->progress_token( $credentials );
		$sync_id = (int) ( $credentials['_sync_id'] ?? 0 );

		if ( '' === $token && $sync_id < 1 ) {
			return null;
		}

		return static function ( int $bytes, int $total ) use ( $credentials, $token, $phase ): void {
			if ( '' !== $token ) {
				\ConnectByCode\Support\Catalog_Progress::set(
					$token,
					array(
						'phase' => $phase,
						'bytes' => $bytes,
						'total' => $total,
					)
				);
			}

			self::sync_download_from( $credentials, $phase, $bytes, $total );
		};
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function note_sync_download( array $credentials, string $phase, int $bytes, int $total ): void {
		self::sync_download_from( $credentials, $phase, $bytes, $total );
	}

	/**
	 * Byte ticks from a running sync land on that job, not only the wizard overlay.
	 *
	 * @param array<string, mixed> $credentials
	 */
	private static function sync_download_from( array $credentials, string $phase, int $bytes, int $total ): void {
		$sync_id = (int) ( $credentials['_sync_id'] ?? 0 );

		if ( $sync_id < 1 || \ConnectByCode\Support\Catalog_Progress::PHASE_DOWNLOADING !== $phase ) {
			return;
		}

		\ConnectByCode\Sync\Runner::note_download(
			$sync_id,
			(string) ( $credentials['_sync_type'] ?? 'catalog' ),
			$bytes,
			$total
		);
	}

	/**
	 * @param string $scope categories | fields | all
	 */
	protected function catalog_scope( string $scope ): string {
		return in_array( $scope, array( 'categories', 'fields', 'all' ), true ) ? $scope : 'all';
	}

	protected function scope_includes( string $scope, string $part ): bool {
		$scope = $this->catalog_scope( $scope );

		return 'all' === $scope || $part === $scope;
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	protected function forget_catalog( array $credentials ): void {
		\ConnectByCode\Support\Catalog_Store::forget_index( $this->id(), $credentials );
	}

	protected function ping_temp_path(): string {
		$dir  = \ConnectByCode\Support\Catalog_Store::dir();
		$base = is_wp_error( $dir ) ? sys_get_temp_dir() : $dir;

		return rtrim( (string) $base, '/' ) . '/' . $this->id() . '-ping-' . wp_generate_password( 8, false, false ) . '.xml';
	}

	protected function delete_file( $path ): void {
		if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Stable catalog dest. Existing files stay on disk until a new download replaces them.
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	protected function catalog_dest( array $credentials, string $ext = 'xml', bool $fresh = false ) {
		$dest = \ConnectByCode\Support\Catalog_Store::path(
			$this->id(),
			\ConnectByCode\Support\Catalog_Store::fingerprint( $this->id(), $credentials ),
			$ext
		);

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		unset( $fresh );

		return $dest;
	}

	/**
	 * Persist a scoped index without wiping the other half of the cache.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	protected function remember_scoped( array $credentials, array $index, string $scope ): array {
		$scope = $this->catalog_scope( $scope );

		if ( 'all' === $scope ) {
			\ConnectByCode\Support\Catalog_Store::remember_index( $this->id(), $credentials, $index );

			return $index;
		}

		$prev = \ConnectByCode\Support\Catalog_Store::recall_index( $this->id(), $credentials );
		$prev = is_array( $prev ) ? $prev : array();

		if ( $this->scope_includes( $scope, 'categories' ) ) {
			$prev['categories'] = $index['categories'] ?? array();

			if ( isset( $index['cache_file'] ) ) {
				$prev['cache_file'] = $index['cache_file'];
			}

			if ( isset( $index['index_ver'] ) ) {
				$prev['index_ver'] = $index['index_ver'];
			}
		}

		if ( $this->scope_includes( $scope, 'fields' ) ) {
			foreach ( array( 'sample_fields', 'field_uniques', 'field_kinds', 'products_file', 'price_file', 'cnet_file', 'content_file', 'cache_file', 'sample_xml', 'index_ver' ) as $key ) {
				if ( array_key_exists( $key, $index ) ) {
					$prev[ $key ] = $index[ $key ];
				}
			}
		}

		\ConnectByCode\Support\Catalog_Store::remember_index( $this->id(), $credentials, $prev );

		return $prev;
	}
}
