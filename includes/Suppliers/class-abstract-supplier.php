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
}
