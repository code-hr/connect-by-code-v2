<?php
/**
 * MSAN B2B over HTTPS with the partner's client certificate.
 * Source: "M SAN Grupa B2B sustav, tehnička specifikacija v1.90".
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Retry_Later;

defined( 'ABSPATH' ) || exit;

class Msan implements Supplier {

	private const URL = 'https://b2b.msan.hr/B2BService/HTTP/Product/';

	/** MSAN signs b2b.msan.hr with its own CA, so public CAs cannot verify it. */
	private const CA_FILE = CBC_PATH . 'includes/Hub/Suppliers/msan-ca.pem';

	private const MAX_FILE = 65536;

	/**
	 * Appendix A error texts. MSAN answers them in the body instead of an HTTP error.
	 * Each maps to: reason, message, retry.
	 *
	 * @var array<string, array{0: string, 1: string, 2: bool}>
	 */
	private const ERRORS = array(
		'too many request'           => array( 'rate', 'MSAN trenutno ne dopušta novi poziv. Pokušavam ponovo kasnije.', true ),
		'request denied'             => array( 'denied', 'Certifikat nema pravo na ovaj dio MSAN B2B sustava. Javi se MSAN B2B podršci.', false ),
		'certificate is not present' => array( 'rejected', 'MSAN nije primio certifikat. Učitaj ga ponovo.', false ),
		'cannot read certificate'    => array( 'rejected', 'MSAN ne može pročitati certifikat. Zatraži novi od MSAN B2B podrške.', false ),
		'cannot load partner'        => array( 'partner', 'MSAN za ovaj certifikat ne pronalazi partnera. Javi se MSAN B2B podršci.', false ),
		'cannot load user'           => array( 'partner', 'MSAN za ovaj certifikat ne pronalazi korisnika. Javi se MSAN B2B podršci.', false ),
		'server error'               => array( 'supplier_offline', 'MSAN javlja grešku na svom serveru.', true ),
	);

	/** The error code of "too many requests" in an Appendix A answer. */
	private const RATE_CODE = '/(?<![0-9])0010(?![0-9])/';

	/**
	 * A header without a value: libcurl sends no Connection header at all, and WordPress Requests, which adds
	 * "Connection: close" only when the request has none, adds nothing (Requests sends "Expect:" the same way).
	 */
	private const KEEP_ALIVE = 'Connection:';

	/** OpenSSL's TLS alerts by which a server refuses a client certificate. */
	private const CERT_ALERT = '/alert (bad certificate|certificate (unknown|required|revoked|expired)|unsupported certificate|unknown ca|access denied|handshake failure)/i';

	public function id(): string {
		return 'msan';
	}

	public function describe(): array {
		return array(
			'id'         => 'msan',
			'label'      => 'MSAN',
			'logo'       => 'msan.webp',
			'connection' => 'PEM certifikat',
			'ready'      => true,
			'features'   => array(
				array(
					'icon' => 'dashicons-lock',
					'text' => 'PEM certifikat',
				),
				array(
					'icon' => 'dashicons-tag',
					'text' => 'Automatsko mapiranje',
				),
				array(
					'icon' => 'dashicons-update',
					'text' => 'Redovita ažuriranja',
				),
			),
			'steps'      => array(
				'Odaberi kako predaješ certifikat: jedan .p12 paket ili odvojene PEM datoteke.',
				'Učitaj datoteke i upiši lozinku certifikata.',
				'Klikni „Poveži”. Server odmah provjerava vezu s dobavljačem.',
				'Kad je veza uspostavljena, slijedi odabir kategorija.',
			),
			'fields'     => array(
				array(
					'name'        => 'cert_mode',
					'label'       => 'Način certifikata',
					'type'        => 'choice',
					'default'     => 'p12',
					'description' => 'Odaberi kako predaješ certifikat. Datoteke ostaju u ovoj trgovini i čuvaju se šifrirane.',
					'options'     => array(
						'p12' => array(
							'label'    => '.p12 paket',
							'type'     => 'Jedna datoteka',
							'icon'     => 'dashicons-lock',
							'features' => array(
								array(
									'icon' => 'dashicons-media-archive',
									'text' => '.p12 / .pfx paket',
								),
								array(
									'icon' => 'dashicons-admin-network',
									'text' => 'Lozinka paketa',
								),
								array(
									'icon' => 'dashicons-update',
									'text' => 'Automatsko rastavljanje',
								),
							),
						),
						'pem' => array(
							'label'    => 'PEM datoteke',
							'type'     => 'Odvojene datoteke',
							'icon'     => 'dashicons-media-text',
							'features' => array(
								array(
									'icon' => 'dashicons-media-document',
									'text' => 'client.pem',
								),
								array(
									'icon' => 'dashicons-unlock',
									'text' => 'key.pem',
								),
								array(
									'icon' => 'dashicons-shield',
									'text' => 'ca.pem + lozinka',
								),
							),
						),
					),
				),
				array(
					'name'        => 'p12',
					'label'       => 'Certifikat (.p12)',
					'type'        => 'file',
					'accept'      => '.p12,.pfx',
					'show_when'   => 'p12',
					'required'    => true,
					'description' => 'B2B certifikat koji ti je izdao MSAN, u .p12 ili .pfx obliku.',
				),
				array(
					'name'      => 'client_file',
					'label'     => 'client.pem',
					'type'      => 'file',
					'accept'    => '.pem,.crt',
					'show_when' => 'pem',
					'required'  => true,
				),
				array(
					'name'      => 'key_file',
					'label'     => 'key.pem',
					'type'      => 'file',
					'accept'    => '.pem,.key',
					'show_when' => 'pem',
					'required'  => true,
				),
				array(
					'name'        => 'ca_file',
					'label'       => 'ca.pem',
					'type'        => 'file',
					'accept'      => '.pem,.crt',
					'show_when'   => 'pem',
					'description' => 'Neobavezno. MSAN CA certifikati su već ugrađeni.',
				),
				array(
					'name'        => 'passphrase',
					'label'       => 'Lozinka certifikata',
					'type'        => 'password',
					'description' => 'PIN .p12 paketa, odnosno lozinka koju si zadao za key.pem.',
				),
			),
		);
	}

	public function prepare( array $input ): array {
		$password = (string) ( $input['passphrase'] ?? '' );

		switch ( (string) ( $input['cert_mode'] ?? '' ) ) {
			case 'p12':
				$p12 = self::file( $input, 'p12' );

				if ( '' === $p12 ) {
					throw new Supplier_Error( 'cert_missing', 'Učitaj MSAN .p12 certifikat i upiši lozinku paketa.' );
				}

				$bundle = Certificate::from_p12( $p12, $password );
				break;

			case 'pem':
				$client = self::file( $input, 'client_file' );
				$key    = self::file( $input, 'key_file' );
				$ca     = self::file( $input, 'ca_file' );

				if ( '' === $client || '' === $key ) {
					throw new Supplier_Error( 'cert_missing', 'Učitaj client.pem i key.pem.' );
				}

				$bundle = Certificate::from_pem( $client, $key, $ca, $password );
				break;

			default:
				throw new Supplier_Error( 'cert_mode', 'Odaberi način certifikata: .p12 paket ili PEM datoteke.' );
		}

		$expires = Certificate::expires_at( $bundle['cert'] );

		if ( $expires > 0 && $expires < time() ) {
			throw new Supplier_Error( 'cert_expired', sprintf( 'MSAN certifikat je istekao %s Zatraži novi od MSAN B2B podrške.', Certificate::day( $expires ) ) );
		}

		return array(
			'credentials' => $bundle,
			'expires_at'  => $expires,
		);
	}

	/**
	 * GetCategoriesList is small; the check shares the catalog's limit for it, and a connection keeps the
	 * answer, so the first catalog refresh does not ask again.
	 *
	 * @throws Retry_Later
	 */
	public function check( array $credentials, int $connection = 0 ): void {
		$body = Calls::run(
			Calls::call( 'msan', $credentials, 'GetCategoriesList', Msan_Catalog::every( 'GetCategoriesList' ) ),
			fn (): string => $this->get( $credentials, 'GetCategoriesList.aspx', array( 'CategoryTypeID' => 1 ), 60 )
		);

		if ( ! str_contains( $body, '<CategoryID>' ) ) {
			throw new Supplier_Error( 'unexpected', 'MSAN nije vratio kategorije. Provjeri da certifikat ima prava za B2B katalog.' );
		}

		if ( $connection > 0 && str_contains( $body, '<Table' ) ) {
			$path = Files::path( $connection, 'GetCategoriesList.xml' );

			if ( false !== file_put_contents( $path . '.part', $body ) ) {
				rename( $path . '.part', $path );
			}
		}
	}

	/**
	 * One list straight into a file. The file appears only when MSAN sent data rows.
	 *
	 * @param array<string, string>     $credentials
	 * @param array<string, string|int> $query
	 * @return int Bytes received.
	 * @throws Supplier_Error
	 */
	public function download( array $credentials, string $page, array $query, string $path, int $timeout ): int {
		$part  = $path . '.part';
		$files = self::certificate_files( $credentials );

		try {
			$response = Net::download( self::url( $page, $query ), $part, self::curl( $files ), $timeout );
		} catch ( Supplier_Error $error ) {
			if ( is_file( $part ) ) {
				unlink( $part );
			}

			throw $error;
		} finally {
			Certificate::delete( $files );
		}

		// A transport error leaves no file; raise() then names the error.
		$head = is_file( $part ) ? (string) file_get_contents( $part, false, null, 0, 16384 ) : '';

		try {
			self::raise( $response + array( 'body' => $head ) );

			if ( ! str_contains( $head, '<Table' ) ) {
				throw new Supplier_Error( 'unexpected', 'MSAN je vratio prazan ili neočekivan popis.', true );
			}
		} catch ( Supplier_Error $error ) {
			if ( is_file( $part ) ) {
				unlink( $part );
			}

			throw $error;
		}

		rename( $part, $path );

		return $response['bytes'];
	}

	/**
	 * A product image from b2b.msan.hr/slike/, which asks for the client certificate through a TLS
	 * renegotiation. HTTP/2 forbids renegotiation, so the call stays on HTTP/1.1. At most Net::MAX_REDIRECTS
	 * redirects, each a request of its own through the call gate and checked by Net::redirect(); the
	 * certificate goes only to the image's own server (same scheme, host and port), never elsewhere.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 */
	public function image( array $credentials, string $url, string $path, int $timeout, int $max_bytes ): void {
		$first = $url;
		$seen  = array( $url => true );
		$until = microtime( true ) + $timeout;

		for ( $hop = 0; ; ++$hop ) {
			$own      = Net::same_origin( $first, $url ) ? $credentials : array();
			$left     = max( 1, (int) ceil( $until - microtime( true ) ) );
			$location = Calls::run( Calls::media( 'msan', $url, $own ), fn () => $this->picture( $own, $url, $path, $left, $max_bytes ) );

			if ( null === $location ) {
				return;
			}

			$next = Net::redirect( $url, $location );

			if ( '' === $next || isset( $seen[ $next ] ) || $hop >= Net::MAX_REDIRECTS || microtime( true ) >= $until ) {
				throw new Supplier_Error( 'no_image', 'MSAN slika vodi na nedopuštenu adresu.' );
			}

			$seen[ $next ] = true;
			$url           = $next;
		}
	}

	/**
	 * One request: null when the image arrived, the Location of a redirect otherwise. Without credentials
	 * (another server) no certificate and MSAN's CA are used, only the shop's CA bundle.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 */
	private function picture( array $credentials, string $url, string $path, int $timeout, int $max_bytes ): ?string {
		$files = array() === $credentials ? array() : self::certificate_files( $credentials );

		try {
			$response = Net::download(
				$url,
				$path,
				array(
					CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
					CURLOPT_HTTPHEADER   => array( 'Accept: image/*', self::KEEP_ALIVE ),
					CURLOPT_MAXFILESIZE  => $max_bytes,
				) + ( array() === $files ? array() : self::curl( $files ) ),
				$timeout
			);
		} finally {
			Certificate::delete( $files );
		}

		if ( CURLE_FILESIZE_EXCEEDED === $response['errno'] ) {
			throw new Supplier_Error( 'too_large', 'MSAN slika je prevelika za preuzimanje.' );
		}

		self::transport( $response['errno'], (string) $response['error'] );

		if ( 404 === $response['status'] ) {
			throw new Supplier_Error( 'no_image', 'MSAN nema sliku na toj adresi.' );
		}

		if ( in_array( $response['status'], Net::REDIRECTS, true ) ) {
			return (string) ( $response['location'] ?? '' );
		}

		self::status( $response['status'] );

		return null;
	}

	/**
	 * One call with the client certificate. The server certificate is checked against MSAN's CA chain.
	 *
	 * @param array<string, string>     $credentials
	 * @param array<string, string|int> $query
	 * @throws Supplier_Error
	 */
	private function get( array $credentials, string $page, array $query, int $timeout ): string {
		$files = self::certificate_files( $credentials );

		try {
			$response = Net::get( self::url( $page, $query ), self::curl( $files ), $timeout );
		} finally {
			Certificate::delete( $files );
		}

		self::raise( $response );

		return $response['body'];
	}

	/**
	 * @param array<string, string> $credentials
	 * @return array<string, string> Temporary files: ca, cert, key.
	 */
	private static function certificate_files( array $credentials ): array {
		return Certificate::write( array( 'ca' => (string) file_get_contents( self::CA_FILE ) . ( $credentials['ca'] ?? '' ) ) + $credentials );
	}

	/**
	 * @param array<string, string|int> $query
	 */
	private static function url( string $page, array $query ): string {
		return self::URL . $page . ( array() !== $query ? '?' . http_build_query( $query ) : '' );
	}

	/**
	 * Every MSAN call. MSAN asks for the client certificate through a TLS renegotiation after the request,
	 * which exists only in TLS 1.2 and HTTP/1.1 (HTTP/2 forbids it), so both are fixed. KEEP_ALIVE drops the
	 * "Connection: close" that WordPress Requests adds to every request: with it MSAN sends the answer without
	 * a length and ends it by closing the connection without a TLS close_notify, which libcurl on OpenSSL
	 * 1.1.1 must report as cURL 56 (the end of such an answer cannot be told from a cut one). Without it MSAN
	 * sends the answer chunked and its end is known (Megabajt, 18. 12. 2026.).
	 *
	 * @param array<string, string> $files
	 * @return array<int, mixed>
	 */
	private static function curl( array $files ): array {
		return array(
			CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
			CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CAINFO         => $files['ca'],
			CURLOPT_SSLCERTTYPE    => 'PEM',
			CURLOPT_SSLCERT        => $files['cert'],
			CURLOPT_SSLKEY         => $files['key'],
			CURLOPT_HTTPHEADER     => array( 'Accept: application/xml, text/xml', self::KEEP_ALIVE ),
		);
	}

	/**
	 * @param array{status: int, body: string, errno: int, error: string} $response
	 * @throws Supplier_Error
	 */
	private static function raise( array $response ): void {
		self::transport( $response['errno'], (string) ( $response['error'] ?? '' ) );

		if ( ! str_contains( $response['body'], '<Table' ) ) {
			$head = strtolower( substr( $response['body'], 0, 4096 ) );

			// Appendix A code 0010 is the access limit, whatever HTTP status carries it.
			if ( preg_match( self::RATE_CODE, $head ) ) {
				throw new Supplier_Error( ...self::ERRORS['too many request'] );
			}

			foreach ( self::ERRORS as $needle => [ $reason, $message, $retry ] ) {
				if ( str_contains( $head, $needle ) ) {
					throw new Supplier_Error( $reason, $message, $retry );
				}
			}
		}

		self::status( $response['status'] );
	}

	/**
	 * @param string $error cURL's message: a TLS alert in it says what the server refused.
	 * @throws Supplier_Error When the call got no HTTP answer.
	 */
	private static function transport( int $errno, string $error = '' ): void {
		switch ( $errno ) {
			case 0:
				return;

			case CURLE_SSL_CACERT:
			case CURLE_SSL_CACERT_BADFILE:
				throw new Supplier_Error( 'server_cert', 'Certifikat MSAN servera se ne može provjeriti. Javi se podršci Connect by CODE.' );

			case CURLE_SSL_CERTPROBLEM:
				throw new Supplier_Error( 'cert_local', 'Certifikat se ne može upotrijebiti. Učitaj ga ponovo.' );

			case CURLE_SSL_CONNECT_ERROR:
				throw new Supplier_Error( 'rejected', 'MSAN je odbio certifikat. Provjeri da je to važeći MSAN B2B certifikat.' );

			case CURLE_RECV_ERROR:
				// A refused certificate during the renegotiation comes as a TLS alert. Without one the connection
				// broke during the transfer: nothing that arrived is used, and the regulator tries again later.
				if ( preg_match( self::CERT_ALERT, $error ) ) {
					throw new Supplier_Error( 'rejected', 'MSAN je odbio certifikat. Provjeri da je to važeći MSAN B2B certifikat.' );
				}

				throw new Supplier_Error( 'supplier_offline', 'Veza s MSAN-om prekinuta je tijekom prijenosa. Novi pokušaj slijedi automatski.', true );

			default:
				throw new Supplier_Error( 'supplier_offline', 'MSAN se ne javlja.', true );
		}
	}

	/**
	 * @throws Supplier_Error For every status other than 200.
	 */
	private static function status( int $status ): void {
		if ( 401 === $status || 403 === $status ) {
			throw new Supplier_Error( 'rejected', 'MSAN je odbio certifikat. Provjeri da je to važeći MSAN B2B certifikat.' );
		}

		if ( $status >= 500 ) {
			throw new Supplier_Error( 'supplier_offline', 'MSAN javlja grešku na svom serveru.', true );
		}

		if ( 200 !== $status ) {
			throw new Supplier_Error( 'unexpected', sprintf( 'MSAN je vratio neočekivan odgovor (HTTP %d).', $status ) );
		}
	}

	/**
	 * Uploaded file from the wizard, base64 in transit.
	 *
	 * @param array<string, string> $input
	 * @throws Supplier_Error
	 */
	private static function file( array $input, string $name ): string {
		$raw = trim( (string) ( $input[ $name ] ?? '' ) );

		if ( '' === $raw ) {
			return '';
		}

		$binary = base64_decode( $raw, true );

		if ( false === $binary || '' === $binary || strlen( $binary ) > self::MAX_FILE ) {
			throw new Supplier_Error( 'upload', 'Učitana datoteka nije valjana.' );
		}

		return $binary;
	}
}
