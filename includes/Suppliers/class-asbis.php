<?php
/**
 * ASBIS — XML feeds over HTTP.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Support\Http;

defined( 'ABSPATH' ) || exit;

class Asbis extends Abstract_Supplier {

	public const HOST = 'https://services.it4profit.com';

	public function id(): string {
		return 'asbis';
	}

	public function label(): string {
		return 'ASBIS';
	}

	public function connection_type(): string {
		return __( 'XML / JSON feed', 'connect-by-code' );
	}

	public function logo(): string {
		return 'asbis.svg';
	}

	public function credential_fields(): array {
		return array(
			array(
				'name'     => 'username',
				'label'    => __( 'Korisničko ime', 'connect-by-code' ),
				'type'     => 'text',
				'required' => true,
			),
			array(
				'name'     => 'password',
				'label'    => __( 'Lozinka', 'connect-by-code' ),
				'type'     => 'password',
				'required' => true,
			),
			array(
				'name'        => 'company_code',
				'label'       => __( 'Company code', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'default'     => '709',
				'description' => __( 'Broj iz ASBIS URL-a, npr. 709.', 'connect-by-code' ),
			),
			array(
				'name'        => 'lang',
				'label'       => __( 'Jezik', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'default'     => 'hr',
				'description' => __( 'Jezik feeda, npr. hr.', 'connect-by-code' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials ) {
		$required = $this->require_values( $credentials, array( 'username', 'password' ) );

		if ( is_wp_error( $required ) ) {
			return $required;
		}

		$url = $this->feed_url( $credentials, 'PriceAvail.xml' );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$path = Http::download( $url, array( 'timeout' => 60 ) );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$valid = Http::file_contains( $path, '<PRICE' ) || Http::file_contains( $path, '<WIC' );

		wp_delete_file( $path );

		if ( ! $valid ) {
			return new \WP_Error(
				'cbc_asbis_unexpected',
				__( 'Prijava na ASBIS nije uspjela. Provjeri korisničko ime, lozinku i company code.', 'connect-by-code' )
			);
		}

		return true;
	}

	/**
	 * ASBIS authenticates through query args rather than headers.
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function feed_url( array $credentials, string $file ) {
		$username = $this->value( $credentials, 'username' );
		$password = (string) ( $credentials['password'] ?? '' );

		if ( '' === $username || '' === $password ) {
			return new \WP_Error( 'cbc_asbis_creds', __( 'Unesi korisničko ime i lozinku.', 'connect-by-code' ) );
		}

		return add_query_arg(
			array(
				'USERNAME' => $username,
				'PASSWORD' => $password,
			),
			sprintf(
				self::HOST . '/product/%s/%s/%s',
				rawurlencode( $this->lang( $credentials ) ),
				rawurlencode( $this->company_code( $credentials ) ),
				$file
			)
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function company_code( array $credentials ): string {
		$code = preg_replace( '/[^0-9]/', '', (string) ( $credentials['company_code'] ?? '' ) );

		return '' !== (string) $code ? (string) $code : '709';
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function lang( array $credentials ): string {
		$lang = strtolower( (string) preg_replace( '/[^a-z]/i', '', (string) ( $credentials['lang'] ?? '' ) ) );

		return '' !== $lang ? $lang : 'hr';
	}
}
