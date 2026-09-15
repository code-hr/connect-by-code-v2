<?php
/**
 * ALSO — XML catalog over HTTP plus CNET sidecars over SFTP.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Support\Http;
use ConnectByCode\Support\Sftp_Client;

defined( 'ABSPATH' ) || exit;

class Also extends Abstract_Supplier {

	public const HOST = 'https://b2b.also.com/invoke/ActDelivery_HTTP.Inbound/receiveXML_API';

	public function id(): string {
		return 'also';
	}

	public function label(): string {
		return 'ALSO';
	}

	public function connection_type(): string {
		return __( 'XML / JSON feed', 'connect-by-code' );
	}

	public function logo(): string {
		return 'also.svg';
	}

	public function credential_fields(): array {
		return array(
			array(
				'name'        => 'http_note',
				'label'       => __( 'HTTP katalog', 'connect-by-code' ),
				'type'        => 'note',
				'description' => __( 'URL se gradi automatski. Unesi ALSO korisnički broj (j_u) i lozinku (j_p).', 'connect-by-code' ),
			),
			array(
				'name'        => 'j_u',
				'label'       => __( 'HTTP korisnik (j_u)', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'description' => __( 'ALSO korisnički broj iz receiveXML_API linka.', 'connect-by-code' ),
			),
			array(
				'name'     => 'j_p',
				'label'    => __( 'HTTP lozinka (j_p)', 'connect-by-code' ),
				'type'     => 'password',
				'required' => true,
			),
			array(
				'name'        => 'o_ver',
				'label'       => __( 'XML verzija (o_ver)', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'advanced'    => true,
				'default'     => 'xmlhr',
				'description' => __( 'Zadano xmlhr za hrvatski katalog.', 'connect-by-code' ),
			),
			array(
				'name'     => 'property_id',
				'label'    => __( 'propertyId', 'connect-by-code' ),
				'type'     => 'text',
				'required' => true,
				'advanced' => true,
				'default'  => 'all',
			),
			array(
				'name'        => 'sftp_note',
				'label'       => __( 'sFTP CNET', 'connect-by-code' ),
				'type'        => 'note',
				'description' => __( 'Slike, dugi opisi i datasheet s ALSO sFTP servera.', 'connect-by-code' ),
			),
			array(
				'name'     => 'sftp_host',
				'label'    => __( 'sFTP host', 'connect-by-code' ),
				'type'     => 'text',
				'required' => true,
				'default'  => 'paco.also.com',
			),
			array(
				'name'     => 'sftp_port',
				'label'    => __( 'sFTP port', 'connect-by-code' ),
				'type'     => 'number',
				'required' => false,
				'advanced' => true,
				'default'  => '22',
			),
			array(
				'name'     => 'sftp_username',
				'label'    => __( 'sFTP korisničko ime', 'connect-by-code' ),
				'type'     => 'text',
				'required' => true,
			),
			array(
				'name'     => 'sftp_password',
				'label'    => __( 'sFTP lozinka', 'connect-by-code' ),
				'type'     => 'password',
				'required' => true,
			),
			array(
				'name'        => 'cnet_lang',
				'label'       => __( 'CNET jezik', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'advanced'    => true,
				'default'     => 'en',
				'description' => __( 'Datoteke cnet-*-{jezik}.txt, zadano en.', 'connect-by-code' ),
			),
			array(
				'name'        => 'sci_id',
				'label'       => __( 'SCI identifikator', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'description' => __( 'Zamjenjuje <SCI> u datasheet linku.', 'connect-by-code' ),
			),
		);
	}

	/**
	 * ALSO needs both channels working, so the test covers HTTP and SFTP.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials ) {
		$required = $this->require_values(
			$credentials,
			array( 'j_u', 'j_p', 'sftp_host', 'sftp_username', 'sftp_password', 'sci_id' )
		);

		if ( is_wp_error( $required ) ) {
			return $required;
		}

		$http = $this->test_http( $credentials );

		if ( is_wp_error( $http ) ) {
			return $http;
		}

		return $this->test_sftp( $credentials );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	private function test_http( array $credentials ) {
		$url = $this->http_url( $credentials );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$path = Http::download(
			$url,
			array(
				'timeout' => 180,
				'headers' => array( 'Accept' => 'application/xml, text/xml, */*' ),
			)
		);

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$valid = Http::file_contains( $path, '<viewCustomerDiscount' )
			|| Http::file_contains( $path, '<RecroKatalog' );

		wp_delete_file( $path );

		if ( ! $valid ) {
			return new \WP_Error(
				'cbc_also_unexpected',
				__( 'Prijava na ALSO HTTP katalog nije uspjela. Provjeri j_u i j_p.', 'connect-by-code' )
			);
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	private function test_sftp( array $credentials ) {
		$host = $this->value( $credentials, 'sftp_host', 'paco.also.com' );
		$port = $this->sftp_port( $credentials );
		$user = $this->value( $credentials, 'sftp_username' );
		$pass = (string) ( $credentials['sftp_password'] ?? '' );
		$file = 'cnet-product-' . $this->cnet_lang( $credentials ) . '.txt';

		$login = Sftp_Client::test( $host, $port, $user, $pass );

		if ( is_wp_error( $login ) ) {
			return $login;
		}

		$exists = Sftp_Client::exists( $host, $port, $user, $pass, $file );

		if ( ! is_wp_error( $exists ) ) {
			return true;
		}

		// Some ALSO accounts publish the CNET export zipped.
		$zipped = Sftp_Client::exists( $host, $port, $user, $pass, $file . '.zip' );

		return is_wp_error( $zipped ) ? $zipped : true;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function http_url( array $credentials ) {
		$user = $this->value( $credentials, 'j_u' );
		$pass = (string) ( $credentials['j_p'] ?? '' );

		if ( '' === $user || '' === $pass ) {
			return new \WP_Error( 'cbc_also_creds', __( 'Unesi ALSO HTTP korisnika i lozinku.', 'connect-by-code' ) );
		}

		return add_query_arg(
			array(
				'o_ver'      => $this->o_ver( $credentials ),
				'j_u'        => $user,
				'j_p'        => $pass,
				'propertyId' => $this->value( $credentials, 'property_id', 'all' ),
			),
			self::HOST
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function o_ver( array $credentials ): string {
		$ver = strtolower( (string) preg_replace( '/[^a-z0-9]/i', '', (string) ( $credentials['o_ver'] ?? '' ) ) );

		return '' !== $ver ? $ver : 'xmlhr';
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function cnet_lang( array $credentials ): string {
		$lang = strtolower( (string) preg_replace( '/[^a-z]/i', '', (string) ( $credentials['cnet_lang'] ?? '' ) ) );

		return '' !== $lang ? $lang : 'en';
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function sftp_port( array $credentials ): int {
		$port = (int) ( $credentials['sftp_port'] ?? 22 );

		return $port > 0 ? $port : 22;
	}
}
