<?php
/**
 * ASBIS — XML feeds over HTTP.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Support\Catalog_Progress;
use ConnectByCode\Support\Catalog_Store;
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
				'label'       => __( 'Kod lokalnog ASBIS distributora', 'connect-by-code' ),
				'type'        => 'text',
				'required'    => true,
				'default'     => '709',
				'description' => __( 'Kod lokalnog ASBIS distributora iz URL-a (/product/hr/709/…). Za Hrvatsku je 709 — to nije ID tvoje trgovine.', 'connect-by-code' ),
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

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		return $this->ping_http( $credentials );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function index_catalog( array $credentials, bool $fresh = false, string $scope = 'all' ) {
		$scope = $this->catalog_scope( $scope );

		if ( ! $fresh ) {
			$cached = Catalog_Store::recall_index( $this->id(), $credentials );

			if ( is_array( $cached ) ) {
				$cats_ok   = ! $this->scope_includes( $scope, 'categories' ) || ! empty( $cached['categories'] );
				$fields_ok = ! $this->scope_includes( $scope, 'fields' ) || $this->index_has_content( $cached ) || ! empty( $cached['sample_fields'] );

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

		$index = Indexer::asbis( $path );

		if ( is_wp_error( $index ) ) {
			return $index;
		}

		if ( ! empty( $index['partial'] ) ) {
			return new \WP_Error( 'cbc_work_paused', '', array( 'phase' => 'indexing' ) );
		}

		$index['cache_file'] = $path;

		if ( $this->scope_includes( $scope, 'fields' ) ) {
			$index = $this->with_content_sample( $credentials, $index, $path, $fresh );
		}

		return $this->remember_scoped( $credentials, $index, $scope );
	}

	/**
	 * Abort as soon as PriceAvail confirms login, without storing a truncated feed.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	private function ping_http( array $credentials ) {
		$url = $this->feed_url( $credentials, 'PriceAvail.xml' );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$dest = $this->ping_temp_path();
		$path = Http::download(
			$url,
			array(
				'timeout'    => 45,
				'dest'       => $dest,
				'abort_when' => array( '<PRICE', '<WIC' ),
				'progress'   => $this->progress_callback( $credentials, Catalog_Progress::PHASE_CONNECTING ),
			)
		);

		$this->delete_file( $dest );
		if ( is_string( $path ) ) {
			$this->delete_file( $path );
		}

		if ( is_wp_error( $path ) ) {
			if ( $this->is_auth_http_error( $path ) ) {
				return new \WP_Error(
					'cbc_asbis_auth',
					__( 'Prijava na ASBIS nije uspjela. Provjeri korisničko ime, lozinku i company code.', 'connect-by-code' )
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

		if ( ! $fresh && is_file( $dest ) && filesize( $dest ) > 256 && Http::file_contains( $dest, '<PRICE' ) ) {
			return $dest;
		}

		return $this->download_catalog( $credentials, $dest );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function download_catalog( array $credentials, string $dest ) {
		$url = $this->feed_url( $credentials, 'PriceAvail.xml' );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		$path = Http::download(
			$url,
			array(
				'timeout'  => 120,
				'dest'     => $dest,
				'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
			)
		);

		if ( is_wp_error( $path ) ) {
			if ( $this->is_auth_http_error( $path ) ) {
				return new \WP_Error(
					'cbc_asbis_auth',
					__( 'Prijava na ASBIS nije uspjela. Provjeri korisničko ime, lozinku i company code.', 'connect-by-code' )
				);
			}

			return $path;
		}

		$valid = Http::file_contains( $path, '<PRICE' ) || Http::file_contains( $path, '<WIC' );

		if ( ! $valid ) {
			wp_delete_file( $path );

			return new \WP_Error(
				'cbc_asbis_unexpected',
				__( 'Prijava na ASBIS nije uspjela. Provjeri korisničko ime, lozinku i company code.', 'connect-by-code' )
			);
		}

		return Http::publish( $path, $dest );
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
	 * IT4Profit answers HTTP 500 (not 401) when the login is wrong.
	 */
	private function is_auth_http_error( \WP_Error $error ): bool {
		if ( 'cbc_http_status' !== $error->get_error_code() ) {
			return false;
		}

		$status = $this->http_status( $error );

		return $status >= 500 || in_array( $status, array( 401, 403 ), true );
	}

	private function http_status( \WP_Error $error ): int {
		$data = $error->get_error_data( 'cbc_http_status' );

		if ( is_array( $data ) ) {
			return (int) ( $data['status'] ?? 0 );
		}

		return (int) $data;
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

	/**
	 * @param array<string, mixed> $index
	 */
	private function index_has_content( array $index ): bool {
		$file = (string) ( $index['content_file'] ?? '' );

		return '' !== $file && is_readable( $file ) && filesize( $file ) > 256;
	}

	/**
	 * ProductList is the content feed (HD image, long description). Cache it.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function with_content_sample( array $credentials, array $index, string $catalog, bool $fresh = false ): array {
		$content = $this->ensure_content_file( $credentials, $fresh );

		if ( is_wp_error( $content ) || ! is_readable( $content ) ) {
			return $index;
		}

		$index['content_file']  = $content;
		$index['sample_fields'] = Indexer::insert_spec_field(
			Indexer::asbis_with_name_field(
				Indexer::label_asbis_fields(
					Indexer::merge_sample_fields(
						(array) ( $index['sample_fields'] ?? array() ),
						Indexer::asbis_content_fields( $content, '' )
					)
				)
			),
			Indexer::spec_pairs()
		);

		$xml = Indexer::covered_xml();

		if ( '' !== $xml ) {
			$index['sample_xml'] = $xml;
		}

		return $index;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function ensure_content_file( array $credentials, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'plist', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && $this->is_content_file( $dest ) ) {
			return $dest;
		}

		$zip = $this->download_named( $credentials, 'ProductList.xml.zip', $dest . '.zip', 180 );

		if ( ! is_wp_error( $zip ) ) {
			$xml = Catalog_Store::unzip_first( $zip, $dest, '/\.xml$/i' );
			wp_delete_file( $zip );

			if ( ! is_wp_error( $xml ) && $this->is_content_file( $xml ) ) {
				return $xml;
			}
		} elseif ( is_file( $dest . '.zip' ) ) {
			wp_delete_file( $dest . '.zip' );
		}

		$xml = $this->download_named( $credentials, 'ProductList.xml', $dest, 180 );

		if ( is_wp_error( $xml ) ) {
			return $xml;
		}

		return $this->is_content_file( $xml )
			? $xml
			: new \WP_Error( 'cbc_asbis_content', __( 'ASBIS ProductList nije u očekivanom formatu.', 'connect-by-code' ) );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function download_named( array $credentials, string $file, string $dest, int $timeout ) {
		$url = $this->feed_url( $credentials, $file );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_DOWNLOADING );

		$path = Http::download(
			$url,
			array(
				'timeout'  => $timeout,
				'dest'     => $dest,
				'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
			)
		);

		if ( is_wp_error( $path ) ) {
			return $this->is_auth_http_error( $path )
				? new \WP_Error(
					'cbc_asbis_auth',
					__( 'Prijava na ASBIS nije uspjela. Provjeri korisničko ime, lozinku i company code.', 'connect-by-code' )
				)
				: $path;
		}

		return Http::publish( $path, $dest );
	}

	private function is_content_file( string $path ): bool {
		return is_file( $path )
			&& filesize( $path ) > 256
			&& ( Http::file_contains( $path, '<Product>' ) || Http::file_contains( $path, '<ProductCatalog' ) );
	}
}