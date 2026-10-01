<?php
/**
 * ALSO — XML catalog over HTTP plus CNET sidecars over SFTP.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Support\Catalog_Progress;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Support\Http;
use ConnectByCode\Support\Sftp_Client;
use ConnectByCode\Sync\Quotas;
use ConnectByCode\Sync\Spec_Fetch;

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
				'name'        => 'catalog_url',
				'label'       => __( 'Katalog URL', 'connect-by-code' ),
				'type'        => 'url',
				'required'    => true,
				'description' => __( 'Zalijepi cijeli ALSO receiveXML_API link. Plugin iz URL-a čita o_ver, j_u, j_p i propertyId.', 'connect-by-code' ),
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
	 * Pull j_u / j_p / o_ver / propertyId out of the pasted catalog URL.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function prepare_credentials( array $credentials ) {
		return $this->hydrate_from_catalog_url( $this->apply_defaults( $credentials ) );
	}

	/**
	 * ALSO needs both channels working, so the ping covers HTTP login and SFTP.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials ) {
		$required = $this->require_values(
			$credentials,
			array( 'catalog_url', 'sftp_host', 'sftp_username', 'sftp_password', 'sci_id' )
		);

		if ( is_wp_error( $required ) ) {
			return $required;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		$credentials = $this->hydrate_from_catalog_url( $credentials );

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$sftp = $this->test_sftp( $credentials );

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		return $this->ping_http( $credentials );
	}

	/**
	 * One HTTP catalog download (ALSO ~1x/hour). Reuses the file when credentials match.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function index_catalog( array $credentials, bool $fresh = false, string $scope = 'all' ) {
		$credentials = $this->hydrate_from_catalog_url( $credentials );

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$scope = $this->catalog_scope( $scope );

		if ( ! $fresh ) {
			$cached = Catalog_Store::recall_index( $this->id(), $credentials );

			if ( is_array( $cached ) ) {
				$cats_ok   = ! $this->scope_includes( $scope, 'categories' ) || ! empty( $cached['categories'] );
				$fields_ok = ! $this->scope_includes( $scope, 'fields' ) || $this->index_has_cnet( $cached ) || ! empty( $cached['sample_fields'] );

				if ( $cats_ok && $fields_ok ) {
					return $cached;
				}
			}
		} else {
			$this->forget_catalog( $credentials );
		}

		$path = $this->ensure_catalog_file( $credentials, $fresh );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( Http::over_budget() ) {
			return new \WP_Error( 'cbc_work_paused', '', array( 'phase' => 'indexing' ) );
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_INDEXING );

		$index = Indexer::also( $path );

		if ( is_wp_error( $index ) ) {
			return $index;
		}

		if ( ! empty( $index['partial'] ) ) {
			return new \WP_Error( 'cbc_work_paused', '', array( 'phase' => 'indexing' ) );
		}

		$index['cache_file'] = $path;

		if ( $this->scope_includes( $scope, 'fields' ) ) {
			$index = $this->with_cnet_sample( $credentials, $index, $path, $fresh );
		}

		return $this->remember_scoped( $credentials, $index, $scope );
	}

	/**
	 * Abort as soon as ALSO confirms the feed, without storing a truncated catalog.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	private function ping_http( array $credentials ) {
		$url = $this->http_url( $credentials );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$dest = $this->ping_temp_path();
		$path = Http::download(
			$url,
			array(
				'timeout'    => 45,
				'dest'       => $dest,
				'headers'    => array( 'Accept' => 'application/xml, text/xml, */*' ),
				'fail_when'  => array( 'Login error' ),
				'abort_when' => array( '<viewCustomerDiscount', '<RecroKatalog' ),
				'progress'   => $this->progress_callback( $credentials, Catalog_Progress::PHASE_CONNECTING ),
			)
		);

		$this->delete_file( $dest );
		if ( is_string( $path ) ) {
			$this->delete_file( $path );
		}

		if ( is_wp_error( $path ) ) {
			if ( 'cbc_http_status' === $path->get_error_code() ) {
				$data   = $path->get_error_data();
				$status = (int) ( is_array( $data ) ? ( $data['status'] ?? 0 ) : 0 );

				if ( $status >= 500 ) {
					return new \WP_Error(
						'cbc_also_busy',
						__( 'ALSO trenutno ne prima nove zahtjeve — često nakon preuzimanja kataloga ili više pokušaja zaredom. Pričekaj par minuta pa testiraj samo jednom.', 'connect-by-code' )
					);
				}
			}

			if ( 'cbc_http_rejected' === $path->get_error_code() ) {
				return new \WP_Error(
					'cbc_also_auth',
					__( 'Prijava na ALSO HTTP katalog nije uspjela. Provjeri katalog URL.', 'connect-by-code' )
				);
			}

			return $path;
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function ensure_catalog_file( array $credentials, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'xml', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && is_file( $dest ) && filesize( $dest ) > 1024 && Http::file_contains( $dest, '<viewCustomerDiscount' ) ) {
			return $dest;
		}

		return $this->download_catalog( $credentials, $dest );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function download_catalog( array $credentials, string $dest ) {
		$url = $this->http_url( $credentials );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		Quotas::mark_attempt( 'also' );

		$path = Http::download(
			$url,
			array(
				'timeout'  => 300,
				'dest'     => $dest,
				'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
				'fail_when' => array( 'Login error' ),
				'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
			)
		);

		if ( is_wp_error( $path ) ) {
			if ( 'cbc_http_status' === $path->get_error_code() ) {
				$data   = $path->get_error_data();
				$status = (int) ( is_array( $data ) ? ( $data['status'] ?? 0 ) : 0 );

				if ( $status >= 500 ) {
					return new \WP_Error(
						'cbc_also_busy',
						__( 'ALSO trenutno ne prima nove zahtjeve — često nakon preuzimanja kataloga ili više pokušaja zaredom. Pričekaj par minuta pa testiraj samo jednom.', 'connect-by-code' )
					);
				}
			}

			if ( 'cbc_http_rejected' === $path->get_error_code() ) {
				return new \WP_Error(
					'cbc_also_auth',
					__( 'Prijava na ALSO HTTP katalog nije uspjela. Provjeri katalog URL.', 'connect-by-code' )
				);
			}

			return $path;
		}

		if ( Http::file_contains( $path, 'Login error' ) ) {
			wp_delete_file( $path );

			return new \WP_Error(
				'cbc_also_auth',
				__( 'Prijava na ALSO HTTP katalog nije uspjela. Provjeri katalog URL.', 'connect-by-code' )
			);
		}

		$valid = Http::file_contains( $path, '<viewCustomerDiscount' ) || Http::file_contains( $path, '<RecroKatalog' );

		if ( ! $valid ) {
			wp_delete_file( $path );

			return new \WP_Error(
				'cbc_also_unexpected',
				__( 'Prijava na ALSO HTTP katalog nije uspjela. Provjeri katalog URL.', 'connect-by-code' )
			);
		}

		return Http::publish( $path, $dest );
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
		$credentials = $this->hydrate_from_catalog_url( $credentials );

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$user = $this->value( $credentials, 'j_u' );
		$pass = (string) ( $credentials['j_p'] ?? '' );

		if ( '' === $user || '' === $pass ) {
			return new \WP_Error( 'cbc_also_creds', __( 'Katalog URL mora sadržavati j_u i j_p.', 'connect-by-code' ) );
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
	 * @return array<string, mixed>|\WP_Error
	 */
	private function hydrate_from_catalog_url( array $credentials ) {
		$raw = html_entity_decode( trim( (string) ( $credentials['catalog_url'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$raw = preg_replace( '/\s+/', '', $raw ) ?? $raw;

		if ( '' === $raw ) {
			return new \WP_Error( 'cbc_also_url', __( 'Zalijepi ALSO katalog URL (receiveXML_API).', 'connect-by-code' ) );
		}

		$parts = wp_parse_url( $raw );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new \WP_Error( 'cbc_also_url', __( 'Katalog URL nije ispravan.', 'connect-by-code' ) );
		}

		$query = array();
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );

		$user = trim( (string) ( $query['j_u'] ?? $credentials['j_u'] ?? '' ) );
		$pass = (string) ( $query['j_p'] ?? $credentials['j_p'] ?? '' );

		if ( '' === $user || '' === $pass ) {
			return new \WP_Error( 'cbc_also_creds', __( 'Katalog URL mora sadržavati j_u i j_p.', 'connect-by-code' ) );
		}

		$credentials['j_u']          = $user;
		$credentials['j_p']          = $pass;
		$credentials['o_ver']        = (string) ( $query['o_ver'] ?? $credentials['o_ver'] ?? 'xmlhr' );
		$credentials['property_id']  = (string) ( $query['propertyId'] ?? $query['property_id'] ?? $credentials['property_id'] ?? 'all' );
		$credentials['catalog_url']  = $raw;

		return $credentials;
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

	/**
	 * @param array<string, mixed> $index
	 */
	private function index_has_cnet( array $index ): bool {
		$file = (string) ( $index['cnet_file'] ?? '' );

		return '' !== $file && is_readable( $file ) && filesize( $file ) > 256;
	}

	/**
	 * CNET is large — reuse the sidecar, never fail HTTP index if sFTP stalls.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function with_cnet_sample( array $credentials, array $index, string $catalog, bool $fresh = false ): array {
		$cnet = $this->ensure_cnet_file( $credentials, $fresh );

		if ( is_wp_error( $cnet ) || ! is_readable( $cnet ) ) {
			$index['sample_fields'] = Indexer::insert_spec_field( (array) ( $index['sample_fields'] ?? array() ), array() );

			return $index;
		}

		$sku = Indexer::also_first_article( $catalog );
		$sci = trim( (string) ( $credentials['sci_id'] ?? '' ) );

		$index['cnet_file'] = $cnet;
		$fields             = Indexer::label_also_fields(
			Indexer::merge_sample_fields(
				(array) ( $index['sample_fields'] ?? array() ),
				Indexer::also_cnet_fields( $cnet, $sku, $sci )
			)
		);
		$sheet = Indexer::also_sheet_target();
		$pairs = array();

		if ( '' !== $sci && '' !== $sheet['id'] && '' !== $sheet['url'] ) {
			$pairs = Spec_Fetch::also_sample( $credentials, $sheet['id'], $sheet['url'] );
		}

		$index['sample_fields'] = Indexer::insert_spec_field( $fields, $pairs );

		return $index;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function ensure_cnet_file( array $credentials, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'cnet', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && $this->is_cnet_file( $dest ) ) {
			return $dest;
		}

		$host = $this->value( $credentials, 'sftp_host', 'paco.also.com' );
		$port = $this->sftp_port( $credentials );
		$user = $this->value( $credentials, 'sftp_username' );
		$pass = (string) ( $credentials['sftp_password'] ?? '' );
		$base = 'cnet-product-' . $this->cnet_lang( $credentials ) . '.txt';

		$this->report_progress( $credentials, Catalog_Progress::PHASE_DOWNLOADING );

		$zip_tmp = $dest . '.zip';
		$got     = Sftp_Client::download( $host, $port, $user, $pass, $base . '.zip', $zip_tmp );

		if ( ! is_wp_error( $got ) ) {
			$txt = Catalog_Store::unzip_first( $got, $dest, '/\.txt$/i' );
			wp_delete_file( $got );

			if ( ! is_wp_error( $txt ) && $this->is_cnet_file( $txt ) ) {
				return $txt;
			}
		} elseif ( is_file( $zip_tmp ) ) {
			wp_delete_file( $zip_tmp );
		}

		$got = Sftp_Client::download( $host, $port, $user, $pass, $base, $dest );

		if ( is_wp_error( $got ) ) {
			return $got;
		}

		return $this->is_cnet_file( $got )
			? $got
			: new \WP_Error( 'cbc_also_cnet', __( 'ALSO CNET datoteka nije u očekivanom formatu.', 'connect-by-code' ) );
	}

	private function is_cnet_file( string $path ): bool {
		if ( ! is_file( $path ) || filesize( $path ) < 256 ) {
			return false;
		}

		return Http::file_contains( $path, 'ProductID' )
			|| Http::file_contains( $path, 'GrossMass' )
			|| Http::file_contains( $path, 'PackageLength' );
	}
}
