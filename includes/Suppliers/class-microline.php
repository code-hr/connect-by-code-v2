<?php
/**
 * Microline — SOAP / ASMX.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

class Microline extends Abstract_Supplier {

	public function id(): string {
		return 'microline';
	}

	public function label(): string {
		return 'Microline';
	}

	public function connection_type(): string {
		return __( 'SOAP / WSDL', 'connect-by-code' );
	}

	public function logo(): string {
		return 'microline.svg';
	}

	public function credential_fields(): array {
		return array(
			array(
				'name'        => 'endpoint',
				'label'       => __( 'SOAP endpoint', 'connect-by-code' ),
				'type'        => 'url',
				'required'    => true,
				'default'     => Microline_Client::DEFAULT_ENDPOINT,
				'description' => __( 'Zadano: https://www.microline.hr/WebServices/MOL.asmx', 'connect-by-code' ),
			),
			array(
				'name'     => 'customer_key',
				'label'    => __( 'Customer key', 'connect-by-code' ),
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
				'name'        => 'asp_server',
				'label'       => __( 'aspServer', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'advanced'    => true,
				'default'     => 'micpg',
				'description' => __( 'Microline uvijek koristi vrijednost micpg.', 'connect-by-code' ),
			),
			array(
				'name'        => 'cookie',
				'label'       => __( 'Cookie', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => false,
				'advanced'    => true,
				'description' => __( 'Ostavi prazno — plugin generira i pamti isti cookie.', 'connect-by-code' ),
			),
		);
	}

	/**
	 * Persist the generated cookie so every later call reuses the same session.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function prepare_credentials( array $credentials ) {
		$credentials = $this->apply_defaults( $credentials );

		$client                = new Microline_Client( $credentials );
		$credentials['cookie'] = $client->cookie();

		return $credentials;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials ) {
		$required = $this->require_values( $credentials, array( 'endpoint', 'customer_key', 'password', 'asp_server' ) );

		if ( is_wp_error( $required ) ) {
			return $required;
		}

		$client   = new Microline_Client( $credentials );
		$response = $client->call( 'arTermsList' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// The payload arrives entity-encoded inside arTermsListResult.
		$markers = array( '<arTerms', '&lt;arTerms', '<term', '&lt;term' );

		foreach ( $markers as $marker ) {
			if ( false !== stripos( $response, $marker ) ) {
				return true;
			}
		}

		return new \WP_Error(
			'cbc_microline_unexpected',
			__( 'Prijava na Microline nije uspjela. Provjeri customer key i lozinku.', 'connect-by-code' )
		);
	}
}
