<?php
/**
 * Microline SOAP client (ASMX).
 *
 * Microline's MOL service takes raw SOAP envelopes rather than a WSDL contract,
 * so requests are built by hand.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Support\Http;

defined( 'ABSPATH' ) || exit;

class Microline_Client {

	public const DEFAULT_ENDPOINT = 'https://www.microline.hr/WebServices/MOL.asmx';

	public const SOAP_NAMESPACE = 'http://microline.hr/WebServices';

	/**
	 * @var array<string, string>
	 */
	private array $credentials;

	/**
	 * @param array<string, mixed> $credentials
	 */
	public function __construct( array $credentials ) {
		$this->credentials = array(
			'endpoint'     => $this->string( $credentials, 'endpoint', self::DEFAULT_ENDPOINT ),
			'asp_server'   => $this->string( $credentials, 'asp_server', 'micpg' ),
			'customer_key' => $this->string( $credentials, 'customer_key' ),
			'password'     => $this->string( $credentials, 'password' ),
			'cookie'       => $this->string( $credentials, 'cookie' ),
		);

		if ( '' === $this->credentials['cookie'] ) {
			$this->credentials['cookie'] = $this->make_cookie();
		}

		$this->credentials['endpoint'] = preg_replace( '/\?wsdl$/i', '', $this->credentials['endpoint'] )
			?? $this->credentials['endpoint'];
	}

	/**
	 * Cookie used for this session, so it can be persisted with the credentials.
	 */
	public function cookie(): string {
		return $this->credentials['cookie'];
	}

	/**
	 * Call a MOL SOAP method and return the raw response body.
	 *
	 * @param array<string, string> $extra Extra XML elements besides the common args.
	 * @return string|\WP_Error
	 */
	public function call( string $method, array $extra = array(), int $timeout = 30 ) {
		if ( '' === $this->credentials['customer_key'] || '' === $this->credentials['password'] ) {
			return new \WP_Error( 'cbc_microline_creds', __( 'Unesi korisnički ključ i lozinku.', 'connect-by-code' ) );
		}

		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $method ) ) {
			return new \WP_Error( 'cbc_microline_method', __( 'Nepoznata Microline SOAP metoda.', 'connect-by-code' ) );
		}

		$response = Http::get(
			$this->credentials['endpoint'],
			array(
				'timeout' => max( 5, $timeout ),
				'headers' => array(
					'Content-Type' => 'text/xml; charset=utf-8',
					'SOAPAction'   => '"' . self::SOAP_NAMESPACE . '/' . $method . '"',
				),
				'body'    => $this->envelope( $method, $extra ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( false !== stripos( $response, 'faultstring' ) || false !== stripos( $response, '<soap:Fault' ) ) {
			return new \WP_Error(
				'cbc_microline_fault',
				__( 'Microline SOAP je vratio grešku. Provjeri korisnički ključ, lozinku i aspServer.', 'connect-by-code' )
			);
		}

		return $response;
	}

	/**
	 * Stream a SOAP call to disk and return the decoded *Result XML path.
	 *
	 * @param array<string, string> $extra
	 * @return string|\WP_Error
	 */
	public function call_to_file( string $method, array $extra = array(), int $timeout = 120, string $dest = '', $progress = null ) {
		if ( '' === $this->credentials['customer_key'] || '' === $this->credentials['password'] ) {
			return new \WP_Error( 'cbc_microline_creds', __( 'Unesi korisnički ključ i lozinku.', 'connect-by-code' ) );
		}

		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $method ) ) {
			return new \WP_Error( 'cbc_microline_method', __( 'Nepoznata Microline SOAP metoda.', 'connect-by-code' ) );
		}

		$dir = Http::temp_dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$soap_path = $dir . '/cbc-ml-' . wp_generate_password( 12, false, false ) . '.soap';
		$downloaded = Http::download(
			$this->credentials['endpoint'],
			array(
				'timeout'   => max( 5, $timeout ),
				'headers'   => array(
					'Content-Type' => 'text/xml; charset=utf-8',
					'SOAPAction'   => '"' . self::SOAP_NAMESPACE . '/' . $method . '"',
				),
				'body'      => $this->envelope( $method, $extra ),
				'dest'      => $soap_path,
				'fail_when' => array( 'faultstring', '<soap:Fault' ),
				'progress'  => is_callable( $progress ) ? $progress : null,
			)
		);

		if ( is_wp_error( $downloaded ) ) {
			return $downloaded;
		}

		if ( '' === $dest ) {
			$dest = $dir . '/cbc-ml-' . wp_generate_password( 12, false, false ) . '.xml';
		}

		$extracted = $this->extract_result( $downloaded, $method, $dest );
		wp_delete_file( $downloaded );

		return $extracted;
	}

	/**
	 * @return string|\WP_Error
	 */
	private function extract_result( string $soap_path, string $method, string $dest ) {
		$want   = strtolower( $method . 'Result' );
		$reader = new \XMLReader();

		if ( ! $reader->open( $soap_path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			return new \WP_Error( 'cbc_microline_result', __( 'Microline SOAP odgovor nije čitljiv.', 'connect-by-code' ) );
		}

		$inner = '';

		while ( $reader->read() ) {
			if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}

			if ( strtolower( $reader->localName ) !== $want ) {
				continue;
			}

			$inner = trim( (string) $reader->readString() );
			break;
		}

		$reader->close();

		if ( '' === $inner ) {
			return new \WP_Error( 'cbc_microline_result', __( 'Microline SOAP nije vratio listu artikala.', 'connect-by-code' ) );
		}

		$decoded = html_entity_decode( $inner, ENT_QUOTES | ENT_XML1, 'UTF-8' );

		$part = $dest . '.part';

		if ( false === file_put_contents( $part, $decoded ) ) {
			return new \WP_Error( 'cbc_microline_result', __( 'Lista artikala nije spremljena.', 'connect-by-code' ) );
		}

		$published = Http::publish( $part, $dest );

		return is_wp_error( $published ) ? $published : $dest;
	}

	/**
	 * @param array<string, string> $extra
	 */
	private function envelope( string $method, array $extra ): string {
		$inner  = '<aspServer>' . $this->xml( $this->credentials['asp_server'] ) . '</aspServer>';
		$inner .= '<customerKey>' . $this->xml( $this->credentials['customer_key'] ) . '</customerKey>';
		$inner .= '<password>' . $this->xml( $this->credentials['password'] ) . '</password>';
		$inner .= '<cookie>' . $this->xml( $this->credentials['cookie'] ) . '</cookie>';

		foreach ( $extra as $name => $value ) {
			$name = (string) $name;

			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $name ) ) {
				continue;
			}

			$inner .= '<' . $name . '>' . $this->xml( (string) $value ) . '</' . $name . '>';
		}

		return '<?xml version="1.0" encoding="utf-8"?>'
			. '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
			. ' xmlns:xsd="http://www.w3.org/2001/XMLSchema"'
			. ' xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
			. '<soap:Body>'
			. '<' . $method . ' xmlns="' . self::SOAP_NAMESPACE . '">'
			. $inner
			. '</' . $method . '>'
			. '</soap:Body>'
			. '</soap:Envelope>';
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function string( array $credentials, string $key, string $default = '' ): string {
		$value = isset( $credentials[ $key ] ) ? trim( (string) $credentials[ $key ] ) : '';

		return '' !== $value ? $value : $default;
	}

	private function xml( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	private function make_cookie(): string {
		$chars  = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$cookie = 'cbc';

		for ( $i = 0; $i < 12; $i++ ) {
			$cookie .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
		}

		return $cookie;
	}
}
