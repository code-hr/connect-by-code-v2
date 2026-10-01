<?php
/**
 * MSAN — HTTPS with mutual TLS, from a .p12 bundle or separate PEM files.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Support\Catalog_Progress;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Support\Http;
use ConnectByCode\Sync\Quotas;

defined( 'ABSPATH' ) || exit;

class Msan extends Abstract_Supplier {

	public const HOST = 'https://b2b.msan.hr/B2BService/HTTP/';

	/**
	 * MSAN serves the same endpoints from either folder depending on the account.
	 */
	private const FOLDERS = array( 'Product', 'Products' );

	/**
	 * Full specification list, parsed once per request.
	 *
	 * @var array<string, array<int, array{name: string, value: string}>>|null
	 */
	private static ?array $spec_index = null;

	private static string $spec_index_file = '';

	private static string $spec_list_path = '';

	private static bool $spec_list_failed = false;

	public function id(): string {
		return 'msan';
	}

	public function label(): string {
		return 'MSAN';
	}

	public function connection_type(): string {
		return __( 'PEM certifikat', 'connect-by-code' );
	}

	public function logo(): string {
		return 'msan.webp';
	}

	public function credential_fields(): array {
		return array(
			array(
				'name'        => 'cert_mode',
				'label'       => __( 'Način certifikata', 'connect-by-code' ),
				'type'        => 'choice',
				'toggle'      => 'cert_mode',
				'default'     => 'p12',
				'description' => __( 'Odaberi kako predaješ certifikat. Datoteke se spremaju šifrirano u bazu.', 'connect-by-code' ),
				'options'     => array(
					'p12' => array(
						'label'    => __( '.p12 paket', 'connect-by-code' ),
						'text'     => __( 'Jedna datoteka i lozinka paketa', 'connect-by-code' ),
						'icon'     => 'dashicons-lock',
						'type'     => __( 'Jedna datoteka', 'connect-by-code' ),
						'features' => array(
							array(
								'icon' => 'dashicons-media-archive',
								'text' => __( '.p12 / .pfx paket', 'connect-by-code' ),
							),
							array(
								'icon' => 'dashicons-admin-network',
								'text' => __( 'Lozinka paketa', 'connect-by-code' ),
							),
							array(
								'icon' => 'dashicons-update',
								'text' => __( 'Automatsko rastavljanje', 'connect-by-code' ),
							),
						),
					),
					'pem' => array(
						'label'    => __( 'PEM datoteke', 'connect-by-code' ),
						'text'     => __( 'client.pem, key.pem, ca.pem i PIN', 'connect-by-code' ),
						'icon'     => 'dashicons-media-text',
						'type'     => __( 'Odvojene datoteke', 'connect-by-code' ),
						'features' => array(
							array(
								'icon' => 'dashicons-media-document',
								'text' => __( 'client.pem', 'connect-by-code' ),
							),
							array(
								'icon' => 'dashicons-unlock',
								'text' => __( 'key.pem', 'connect-by-code' ),
							),
							array(
								'icon' => 'dashicons-shield',
								'text' => __( 'ca.pem + PIN', 'connect-by-code' ),
							),
						),
					),
				),
			),
			array(
				'name'        => 'p12',
				'label'       => __( 'Certifikat (.p12)', 'connect-by-code' ),
				'type'        => 'file',
				'required'    => false,
				'accept'      => '.p12,.pfx',
				'show_when'   => 'p12',
				'description' => __( 'Klijentski certifikat u .p12 / .pfx formatu.', 'connect-by-code' ),
			),
			array(
				'name'      => 'client_file',
				'label'     => __( 'client.pem', 'connect-by-code' ),
				'type'      => 'file',
				'required'  => false,
				'accept'    => '.pem,.crt',
				'show_when' => 'pem',
			),
			array(
				'name'      => 'key_file',
				'label'     => __( 'key.pem', 'connect-by-code' ),
				'type'      => 'file',
				'required'  => false,
				'accept'    => '.pem,.key',
				'show_when' => 'pem',
			),
			array(
				'name'      => 'ca_file',
				'label'     => __( 'ca.pem', 'connect-by-code' ),
				'type'      => 'file',
				'required'  => false,
				'accept'    => '.pem,.crt',
				'show_when' => 'pem',
			),
			array(
				'name'        => 'passphrase',
				'label'       => __( 'Lozinka certifikata', 'connect-by-code' ),
				'type'        => 'password',
				'required'    => false,
				'description' => __( 'Lozinka .p12 paketa ili PIN enkriptiranog key.pem.', 'connect-by-code' ),
			),
		);
	}

	/**
	 * Turn the uploaded bundle into PEM blocks so the stored credentials are
	 * ready for cURL without re-parsing on every call.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function prepare_credentials( array $credentials ) {
		$credentials = $this->apply_defaults( $credentials );
		$mode        = sanitize_key( (string) ( $credentials['cert_mode'] ?? '' ) );

		if ( ! in_array( $mode, array( 'p12', 'pem' ), true ) ) {
			if ( '' !== (string) ( $credentials['p12'] ?? '' ) ) {
				$mode = 'p12';
			} elseif ( '' !== (string) ( $credentials['client_file'] ?? '' ) || '' !== (string) ( $credentials['key_file'] ?? '' ) ) {
				$mode = 'pem';
			}
		}

		$credentials['cert_mode'] = $mode;

		if ( 'p12' === $mode ) {
			$credentials = $this->prepare_from_p12( $credentials );
		} elseif ( 'pem' === $mode ) {
			$credentials = $this->prepare_from_pem( $credentials );
		} else {
			return new \WP_Error(
				'cbc_msan_mode',
				__( 'Odaberi način certifikata: .p12 paket ili PEM datoteke.', 'connect-by-code' )
			);
		}

		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		// Raw uploads are not kept once converted.
		unset( $credentials['p12'], $credentials['client_file'], $credentials['key_file'], $credentials['ca_file'] );

		if ( '' === trim( (string) ( $credentials['cert_pem'] ?? '' ) ) || '' === trim( (string) ( $credentials['key_pem'] ?? '' ) ) ) {
			return new \WP_Error( 'cbc_msan_cert', $this->missing_cert_message( $credentials ) );
		}

		return $credentials;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	private function prepare_from_p12( array $credentials ) {
		$binary = $this->decode_upload( $credentials, 'p12' );

		if ( is_wp_error( $binary ) ) {
			return $binary;
		}

		if ( '' === $binary ) {
			// Nothing new uploaded — keep whatever was converted before.
			return $credentials;
		}

		$parsed = $this->read_p12( $binary, (string) ( $credentials['passphrase'] ?? '' ) );

		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$credentials['cert_pem'] = $parsed['cert'];
		$credentials['key_pem']  = $parsed['key'];

		if ( '' !== $parsed['ca'] ) {
			$credentials['ca_pem'] = $parsed['ca'];
		} else {
			unset( $credentials['ca_pem'] );
		}

		// The bundle password only protects the .p12; the extracted key is plain.
		unset( $credentials['passphrase'] );

		return $credentials;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	private function prepare_from_pem( array $credentials ) {
		foreach ( array( 'client_file' => 'cert_pem', 'key_file' => 'key_pem', 'ca_file' => 'ca_pem' ) as $upload => $target ) {
			$binary = $this->decode_upload( $credentials, $upload );

			if ( is_wp_error( $binary ) ) {
				return $binary;
			}

			if ( '' !== $binary ) {
				$credentials[ $target ] = $binary;
			}
		}

		if ( ! $this->pem_has_key( (string) ( $credentials['key_pem'] ?? '' ) ) ) {
			return new \WP_Error( 'cbc_msan_key', __( 'key.pem ne sadrži privatni ključ.', 'connect-by-code' ) );
		}

		if ( ! $this->key_is_encrypted( (string) ( $credentials['key_pem'] ?? '' ) ) ) {
			unset( $credentials['passphrase'] );
		} elseif ( '' === trim( (string) ( $credentials['passphrase'] ?? '' ) ) ) {
			return new \WP_Error( 'cbc_msan_pin', __( 'Unesi PIN enkriptiranog key.pem.', 'connect-by-code' ) );
		}

		if ( '' === trim( (string) ( $credentials['ca_pem'] ?? '' ) ) ) {
			return new \WP_Error( 'cbc_msan_ca', __( 'Učitaj i ca.pem (MSAN Root / Partner CA).', 'connect-by-code' ) );
		}

		return $credentials;
	}

	/**
	 * Cert + GetCategoriesList ping. Does not download product maps or GetProductsList.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials ) {
		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$result = $this->ping_categories( $credentials, $files );

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function index_catalog( array $credentials, bool $fresh = false, string $scope = 'all' ) {
		$scope = $this->catalog_scope( $scope );

		if ( ! $fresh ) {
			$cached = Catalog_Store::recall_index( $this->id(), $credentials );

			if ( is_array( $cached ) && (int) ( $cached['index_ver'] ?? 0 ) >= 4 ) {
				$cats_ok   = ! $this->scope_includes( $scope, 'categories' ) || ( $this->index_has_counts( $cached ) && ! empty( $cached['categories'] ) );
				$fields_ok = ! $this->scope_includes( $scope, 'fields' ) || ! empty( $cached['sample_fields'] );

				if ( $cats_ok && $fields_ok ) {
					return $cached;
				}
			}
		} else {
			$this->forget_catalog( $credentials );
		}

		$index = array(
			'categories'    => array(),
			'sample_fields' => array(),
			'index_ver'     => 4,
		);

		if ( $this->scope_includes( $scope, 'categories' ) ) {
			$expiry = $this->certificate_error( $credentials );

			if ( is_wp_error( $expiry ) ) {
				return $expiry;
			}

			$files = $this->write_pem_files( $credentials );

			if ( is_wp_error( $files ) ) {
				return $files;
			}

			$indexed = $this->index_with_files( $credentials, $files, $fresh );

			foreach ( $files as $file ) {
				if ( '' !== $file && is_file( $file ) ) {
					\wp_delete_file( $file );
				}
			}

			if ( is_wp_error( $indexed ) ) {
				return $indexed;
			}

			$index = $indexed;
		}

		if ( $this->scope_includes( $scope, 'fields' ) ) {
			$sample = $this->fetch_product_sample( $credentials, $fresh );

			if ( is_wp_error( $sample ) ) {
				if ( $this->scope_includes( $scope, 'categories' ) && ! empty( $index['categories'] ) ) {
					$this->remember_scoped( $credentials, $index, 'categories' );
				}

				return $sample;
			}

			$index['products_file'] = (string) ( $sample['products_file'] ?? ( $index['products_file'] ?? '' ) );
			$index['sample_fields'] = is_array( $sample['sample_fields'] ?? null ) ? $sample['sample_fields'] : array();
			$index['field_uniques'] = is_array( $sample['field_uniques'] ?? null ) ? $sample['field_uniques'] : array();
			$index['field_kinds']   = is_array( $sample['field_kinds'] ?? null ) ? $sample['field_kinds'] : array();
		}

		return $this->remember_scoped( $credentials, $index, $scope );
	}

	/**
	 * @param array<string, mixed>               $credentials
	 * @param array{cert: string, key: string, ca: string} $files
	 * @return true|\WP_Error
	 */
	private function ping_categories( array $credentials, array $files ) {
		$options = $this->ssl_curl_options( $files, $credentials );
		$dest    = $this->ping_temp_path();
		$last    = null;

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		foreach ( self::FOLDERS as $folder ) {
			$url = self::HOST . $folder . '/GetCategoriesList.aspx?CategoryTypeId=1';

			$path = Http::download(
				$url,
				array(
					'timeout'    => 30,
					'dest'       => $dest,
					'headers'    => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'       => $options,
					'abort_when' => array( 'Category', '<Table' ),
					'progress'   => $this->progress_callback( $credentials, Catalog_Progress::PHASE_CONNECTING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				if ( Http::is_paused( $path ) ) {
					return $path;
				}

				$last = $path;
				continue;
			}

			if ( Http::file_contains( $path, 'Category' ) || Http::file_contains( $path, '<Table' ) ) {
				$this->delete_file( $dest );
				$this->delete_file( $path );

				return true;
			}

			$last = new \WP_Error(
				'cbc_msan_unexpected',
				__( 'Prijava na MSAN nije uspjela. Provjeri certifikat i lozinku.', 'connect-by-code' )
			);
		}

		$this->delete_file( $dest );
		$this->delete_file( $dest . '.part' );

		return $last instanceof \WP_Error
			? $last
			: new \WP_Error( 'cbc_msan_unexpected', __( 'MSAN nije odgovorio očekivanim podacima.', 'connect-by-code' ) );
	}

	/**
	 * @param array{cert: string, key: string, ca: string} $files
	 * @param array<string, mixed>                         $credentials
	 * @return array<int, mixed>
	 */
	private function ssl_curl_options( array $files, array $credentials ): array {
		$options = array(
			CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSLCERT        => $files['cert'],
			CURLOPT_SSLKEY         => $files['key'],
			CURLOPT_SSLCERTTYPE    => 'PEM',
		);

		if ( '' !== $files['ca'] ) {
			$options[ CURLOPT_CAINFO ] = $files['ca'];
		}

		$pin = (string) ( $credentials['passphrase'] ?? '' );

		if ( '' !== $pin ) {
			$options[ CURLOPT_SSLKEYPASSWD ] = $pin;
		}

		return $options;
	}

	/**
	 * @param array<string, mixed>               $credentials
	 * @param array{cert: string, key: string, ca: string} $files
	 * @return array<string, mixed>|\WP_Error
	 */
	private function index_with_files( array $credentials, array $files, bool $fresh = false ) {
		$options = $this->ssl_curl_options( $files, $credentials );
		$path    = $this->download_categories( $credentials, $options, $fresh );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$map = $this->download_product_map( $credentials, $options, $fresh );

		$this->report_progress( $credentials, Catalog_Progress::PHASE_INDEXING );

		$index               = Indexer::msan( $path, is_wp_error( $map ) ? '' : $map );
		$index['cache_file'] = $path;
		$index['index_ver']  = 4;

		return $index;
	}

	/**
	 * One GetProductsList call when the local plist is missing or older than 1h.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fetch_product_sample( array $credentials, bool $force = false ) {
		$cached = Catalog_Store::recall_index( $this->id(), $credentials );
		$cached = is_array( $cached ) ? $cached : array();
		$plist  = $this->products_list_path( $credentials );
		$fresh  = ! is_wp_error( $plist ) && Quotas::file_fresh( (string) $plist, HOUR_IN_SECONDS );

		if ( ! $force || $fresh ) {
			$from_disk = $this->sample_from_cached_list( $credentials );

			if ( is_array( $from_disk ) && ( $fresh || ( $this->has_sidecars( $credentials ) && $this->has_spec( $credentials ) ) ) ) {
				$index = $this->with_cached_product_sample( $credentials, $cached );
				Catalog_Store::remember_index( $this->id(), $credentials, $index );

				return $from_disk;
			}
		}

		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$options = array(
			CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_SSLCERT        => $files['cert'],
			CURLOPT_SSLKEY         => $files['key'],
			CURLOPT_SSLCERTTYPE    => 'PEM',
		);

		if ( '' !== $files['ca'] ) {
			$options[ CURLOPT_CAINFO ] = $files['ca'];
		}

		$pin = (string) ( $credentials['passphrase'] ?? '' );

		if ( '' !== $pin ) {
			$options[ CURLOPT_SSLKEYPASSWD ] = $pin;
		}

		$path = $this->download_products_list( $credentials, $options, $force );

		if ( ! is_wp_error( $path ) ) {
			$this->ensure_sidecars( $credentials, $options, $path, $force );
		}

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_INDEXING );

		$packed = $this->pack_product_sample( $path, $credentials );

		if ( is_wp_error( $packed ) ) {
			return $packed;
		}

		$index = $this->with_cached_product_sample( $credentials, $cached );
		$index['products_file'] = $path;
		$index['sample_fields'] = $packed['sample_fields'];
		$index['field_uniques'] = $packed['field_uniques'] ?? array();
		$index['field_kinds']   = $packed['field_kinds'] ?? array();
		Catalog_Store::remember_index( $this->id(), $credentials, $index );

		return $packed;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 * @return string|\WP_Error
	 */
	private function download_categories( array $credentials, array $curl_options, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'xml', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && is_file( $dest ) && filesize( $dest ) > 64 && ( Http::file_contains( $dest, 'Category' ) || Http::file_contains( $dest, '<Table' ) ) ) {
			return $dest;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		$last = null;

		foreach ( self::FOLDERS as $folder ) {
			$url = self::HOST . $folder . '/GetCategoriesList.aspx?CategoryTypeId=1';

			$path = Http::download(
				$url,
				array(
					'timeout'  => 60,
					'dest'     => $dest,
					'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'     => $curl_options,
					'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				if ( Http::is_paused( $path ) ) {
					return $path;
				}

				$last = $path;
				continue;
			}

			if ( Http::file_contains( $path, 'Category' ) || Http::file_contains( $path, '<Table' ) ) {
				return Http::publish( $path, $dest );
			}

			\wp_delete_file( $path );

			$last = new \WP_Error(
				'cbc_msan_unexpected',
				__( 'Prijava na MSAN nije uspjela. Provjeri certifikat i lozinku.', 'connect-by-code' )
			);
		}

		return $last instanceof \WP_Error
			? $last
			: new \WP_Error( 'cbc_msan_unexpected', __( 'MSAN nije odgovorio očekivanim podacima.', 'connect-by-code' ) );
	}

	/**
	 * Product ↔ category pairs for per-node counts (not the full catalog).
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 * @return string|\WP_Error
	 */
	private function download_product_map( array $credentials, array $curl_options, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'pmap', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && $this->is_product_map_file( $dest ) ) {
			return $dest;
		}

		$last = null;

		foreach ( self::FOLDERS as $folder ) {
			$tmp = $dest . '.' . sanitize_key( $folder ) . '.part';
			$url = self::HOST . $folder . '/GetProductsCategory.aspx?CategoryTypeId=1';

			$path = Http::download(
				$url,
				array(
					'timeout'  => 180,
					'dest'     => $tmp,
					'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'     => $curl_options,
					'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				if ( Http::is_paused( $path ) ) {
					return $path;
				}

				$last = $path;
				continue;
			}

			if ( ! $this->is_product_map_file( $path ) ) {
				\wp_delete_file( $path );
				$last = new \WP_Error(
					'cbc_msan_map',
					__( 'MSAN nije vratio mapiranje proizvoda i kategorija.', 'connect-by-code' )
				);
				continue;
			}

			return Http::publish( $path, $dest );
		}

		return $last instanceof \WP_Error
			? $last
			: new \WP_Error( 'cbc_msan_map', __( 'MSAN nije vratio mapiranje proizvoda i kategorija.', 'connect-by-code' ) );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 * @return string|\WP_Error
	 */
	private function download_products_list( array $credentials, array $curl_options, bool $force = false ) {
		$dest = $this->products_list_path( $credentials );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $force && $this->is_products_list_file( $dest ) ) {
			return $dest;
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		$last = null;

		foreach ( self::FOLDERS as $folder ) {
			$tmp = $dest . '.' . sanitize_key( $folder ) . '.part';
			$url = self::HOST . $folder . '/GetProductsList.aspx?CategoryTypeId=1';

			$path = Http::download(
				$url,
				array(
					'timeout'  => 300,
					'dest'     => $tmp,
					'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'     => $curl_options,
					'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				if ( Http::is_paused( $path ) ) {
					return $path;
				}

				$last = $path;
				continue;
			}

			if ( ! $this->is_products_list_file( $path ) ) {
				\wp_delete_file( $path );
				$last = new \WP_Error(
					'cbc_msan_products',
					__( 'MSAN nije vratio katalog proizvoda.', 'connect-by-code' )
				);
				continue;
			}

			return Http::publish( $path, $dest );
		}

		return $last instanceof \WP_Error
			? $last
			: new \WP_Error( 'cbc_msan_products', __( 'MSAN nije vratio katalog proizvoda.', 'connect-by-code' ) );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function products_list_path( array $credentials ) {
		return Catalog_Store::path(
			$this->id(),
			Catalog_Store::fingerprint( $this->id(), $credentials ),
			'plist'
		);
	}

	private function is_products_list_file( string $path ): bool {
		if ( ! is_file( $path ) || filesize( $path ) < 256 || ! Http::file_contains( $path, '<ProductCode>' ) ) {
			return false;
		}

		foreach ( array( 'ProductName', 'ProductPartnerPrice', 'Brand', 'ProductType', 'ProductAvailability', 'B2CCategoryId', 'BarcodeValue' ) as $tag ) {
			if ( Http::file_contains( $path, '<' . $tag . '>' ) ) {
				return true;
			}
		}

		return array() !== Indexer::msan_sample_fields( $path );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function with_cached_product_sample( array $credentials, array $index ): array {
		$from_disk = $this->sample_from_cached_list( $credentials );

		if ( ! is_array( $from_disk ) ) {
			return $index;
		}

		$index['products_file'] = $from_disk['products_file'];
		$index['sample_fields'] = $from_disk['sample_fields'];
		$index['field_uniques'] = $from_disk['field_uniques'] ?? array();
		$index['field_kinds']   = $from_disk['field_kinds'] ?? array();

		return $index;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|null
	 */
	private function sample_from_cached_list( array $credentials ) {
		$path = $this->products_list_path( $credentials );

		if ( is_wp_error( $path ) || ! $this->is_products_list_file( $path ) ) {
			return null;
		}

		$packed = $this->pack_product_sample( $path, $credentials );

		return is_wp_error( $packed ) ? null : $packed;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	private function pack_product_sample( string $path, array $credentials = array() ) {
		$fields = Indexer::msan_sample_fields( $path );

		if ( array() === $fields ) {
			return new \WP_Error(
				'cbc_msan_sample',
				__( 'MSAN katalog nema redak proizvoda za uzorak polja.', 'connect-by-code' )
			);
		}

		$uniques = array();
		$xml     = Indexer::covered_xml();

		if ( '' === $xml ) {
			$xml = Indexer::msan_first_product_xml( $path );
		}

		foreach ( array( 'price', 'avail', 'ean' ) as $ext ) {
			$side = $this->sidecar_path( $credentials, $ext );

			if ( is_wp_error( $side ) || ! is_readable( $side ) ) {
				continue;
			}

			$extra  = Indexer::msan_sample_fields( $side );
			$fields = Indexer::merge_sample_fields( $fields, $extra );

			Indexer::each_map(
				$side,
				array( 'Table', 'Product', 'Table1' ),
				static function ( array $row ) use ( &$uniques ): void {
					Indexer::collect_field_uniques( $uniques, $row );
				}
			);
		}

		$spec  = $this->sidecar_path( $credentials, 'spec' );
		$pairs = ( ! is_wp_error( $spec ) && is_readable( $spec ) ) ? Indexer::msan_spec_pairs( $spec ) : array();
		$fields = Indexer::insert_spec_field( $fields, $pairs );

		$kinds = Indexer::field_kinds_from_uniques( $uniques );

		return array(
			'products_file' => $path,
			'sample_fields' => Indexer::drop_category_fields( $fields ),
			'sample_xml'    => $xml,
			'field_uniques' => Indexer::compact_field_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function has_sidecars( array $credentials ): bool {
		foreach ( array( 'price', 'ean' ) as $ext ) {
			$path = $this->sidecar_path( $credentials, $ext );

			if ( is_wp_error( $path ) || ! $this->is_full_sidecar( (string) $path ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Full price / stock / EAN lists, not the single-SKU sample from connect.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function ensure_offer_sidecars( array $credentials, bool $force = false ) {
		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$plist = $this->products_list_path( $credentials );

		if ( ! is_wp_error( $plist ) && $this->is_products_list_file( $plist ) ) {
			$this->ensure_sidecars( $credentials, $this->ssl_curl_options( $files, $credentials ), $plist, $force );
		}

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		return true;
	}

	/**
	 * Fresh GetProductsPriceList only. Price list already includes ProductAvailability.
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error Published sidecar path.
	 */
	public function refresh_price_list( array $credentials ) {
		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$result = $this->download_sidecar(
			$credentials,
			$this->ssl_curl_options( $files, $credentials ),
			'GetProductsPriceList.aspx',
			'price',
			'',
			true
		);

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		return $result;
	}

	/**
	 * Download a B2B URL with the supplier client certificate.
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	public function download_authenticated( string $url, string $dest, array $credentials ) {
		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$path = Http::download(
			$url,
			array(
				'timeout' => 45,
				'dest'    => $dest,
				'curl'    => $this->ssl_curl_options( $files, $credentials ),
			)
		);

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		return is_wp_error( $path ) ? $path : Http::publish( $path, $dest );
	}

	private function is_full_sidecar( string $path ): bool {
		return is_file( $path ) && filesize( $path ) > 8192;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 */
	private function ensure_sidecars( array $credentials, array $curl_options, string $plist, bool $force = false ): void {
		unset( $plist );

		foreach ( array(
			'price' => 'GetProductsPriceList.aspx',
			'ean'   => 'GetProductsBarcodes.aspx',
			'spec'  => 'GetProductsSpecification.aspx',
		) as $ext => $file ) {
			$this->download_sidecar( $credentials, $curl_options, $file, $ext, '', $force );
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function has_spec( array $credentials ): bool {
		$path = $this->sidecar_path( $credentials, 'spec' );

		return ! is_wp_error( $path )
			&& $this->is_full_sidecar( (string) $path )
			&& ! Http::looks_like_feed_error( (string) $path );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function sidecar_path( array $credentials, string $ext ) {
		return Catalog_Store::path(
			$this->id(),
			Catalog_Store::fingerprint( $this->id(), $credentials ),
			$ext
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 * @return string|\WP_Error
	 */
	private function download_sidecar( array $credentials, array $curl_options, string $file, string $ext, string $sku, bool $force = false ) {
		$dest = $this->sidecar_path( $credentials, $ext );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( is_file( $dest ) && Http::looks_like_feed_error( $dest ) ) {
			\wp_delete_file( $dest );
		}

		$full = '' === trim( $sku );

		if ( 'spec' === $ext ) {
			$usable = $this->is_full_sidecar( $dest ) && ! Http::looks_like_feed_error( $dest );
			$fresh  = $usable && Quotas::file_fresh( (string) $dest, HOUR_IN_SECONDS );

			if ( $fresh || ( $usable && self::spec_slot_closed() ) ) {
				return $dest;
			}

			if ( self::spec_slot_closed() ) {
				return new \WP_Error( 'cbc_msan_spec_rate', __( 'MSAN trenutno ne daje specifikacije. Sljedeći pokušaj ide kasnije.', 'connect-by-code' ) );
			}
		} elseif ( ! $force ) {
			if ( $full && $this->is_full_sidecar( $dest ) ) {
				return $dest;
			}

			if ( ! $full && is_file( $dest ) && filesize( $dest ) > 64 ) {
				return $dest;
			}
		}

		$last = null;

		foreach ( self::FOLDERS as $folder ) {
			$tmp = $dest . '.' . sanitize_key( $folder ) . '.part';
			$url = self::HOST . $folder . '/' . $file;

			if ( ! $full ) {
				$url .= '?ProductCode=' . rawurlencode( $sku );
			}

			$path = Http::download(
				$url,
				array(
					'timeout'  => $full ? 180 : 60,
					'dest'     => $tmp,
					'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'     => $curl_options,
					'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				if ( Http::is_paused( $path ) ) {
					return $path;
				}

				$last = $path;
				continue;
			}

			if ( 'spec' === $ext && self::body_is_rate_limit( $path ) ) {
				\wp_delete_file( $path );
				self::close_spec_slot();

				return new \WP_Error( 'cbc_msan_spec_rate', __( 'MSAN trenutno ne daje specifikacije. Sljedeći pokušaj ide kasnije.', 'connect-by-code' ) );
			}

			if ( filesize( $path ) < 64 || Http::looks_like_feed_error( $path ) ) {
				\wp_delete_file( $path );
				$last = new \WP_Error( 'cbc_msan_sidecar', __( 'MSAN nije vratio dodatni katalog.', 'connect-by-code' ) );
				continue;
			}

			if ( 'spec' === $ext ) {
				self::close_spec_slot();
			}

			return Http::publish( $path, $dest );
		}

		return $last instanceof \WP_Error
			? $last
			: new \WP_Error( 'cbc_msan_sidecar', __( 'MSAN nije vratio dodatni katalog.', 'connect-by-code' ) );
	}

	/**
	 * Real product rows, not just the XSD that also mentions ProductCode.
	 */
	private function is_product_map_file( string $path ): bool {
		return is_file( $path )
			&& filesize( $path ) > 256
			&& Http::file_contains( $path, '<ProductCode>' );
	}

	/**
	 * @param array<string, mixed> $index
	 */
	private function index_has_counts( array $index ): bool {
		foreach ( (array) ( $index['categories'] ?? array() ) as $item ) {
			if ( isset( $item['count'] ) && is_numeric( $item['count'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * cURL needs the certificate on disk, not in memory.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array{cert: string, key: string, ca: string}|\WP_Error
	 */
	private function write_pem_files( array $credentials ) {
		$cert_pem = $this->normalize_pem_block( (string) ( $credentials['cert_pem'] ?? '' ) );
		$key_pem  = $this->normalize_pem_block( (string) ( $credentials['key_pem'] ?? '' ) );

		if ( ! $this->pem_has_label( $cert_pem, 'CERTIFICATE' ) || ! $this->pem_has_key( $key_pem ) ) {
			return new \WP_Error( 'cbc_msan_cert', $this->missing_cert_message( $credentials ) );
		}

		$tmp  = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$cert = tempnam( $tmp, 'cbc-msan-c' );
		$key  = tempnam( $tmp, 'cbc-msan-k' );

		if ( ! $cert || ! $key ) {
			return new \WP_Error( 'cbc_msan_temp', __( 'Privremene PEM datoteke nisu stvorene.', 'connect-by-code' ) );
		}

		file_put_contents( $cert, $cert_pem );
		file_put_contents( $key, $key_pem );

		$ca      = '';
		$ca_body = $this->normalize_pem_block( (string) ( $credentials['ca_pem'] ?? '' ) );

		if ( $this->pem_has_label( $ca_body, 'CERTIFICATE' ) ) {
			$ca = tempnam( $tmp, 'cbc-msan-a' );

			if ( $ca ) {
				file_put_contents( $ca, $ca_body );
			} else {
				$ca = '';
			}
		}

		return array(
			'cert' => $cert,
			'key'  => $key,
			'ca'   => $ca,
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	private function certificate_error( array $credentials ) {
		$cert = trim( (string) ( $credentials['cert_pem'] ?? '' ) );

		if ( '' === $cert ) {
			return new \WP_Error( 'cbc_msan_cert', $this->missing_cert_message( $credentials ) );
		}

		$parsed = openssl_x509_parse( $cert );

		if ( ! is_array( $parsed ) || empty( $parsed['validTo_time_t'] ) ) {
			return true;
		}

		$until = (int) $parsed['validTo_time_t'];

		if ( $until >= time() ) {
			return true;
		}

		$hint = 'pem' === sanitize_key( (string) ( $credentials['cert_mode'] ?? '' ) )
			? __( 'Zatraži nove PEM datoteke (client.pem, key.pem) od MSAN-a.', 'connect-by-code' )
			: __( 'Zatraži novi .p12 od MSAN-a.', 'connect-by-code' );

		return new \WP_Error(
			'cbc_msan_expired',
			sprintf(
				/* translators: 1: expiry date, 2: how to renew */
				__( 'MSAN klijentski certifikat je istekao %1$s. %2$s', 'connect-by-code' ),
				date_i18n( get_option( 'date_format' ), $until ),
				$hint
			)
		);
	}

	/**
	 * @return array{cert: string, key: string, ca: string}|\WP_Error
	 */
	private function read_p12( string $binary, string $pass ) {
		while ( openssl_error_string() ) {
			// Drain leftover OpenSSL errors before a fresh PKCS#12 read.
		}

		$certs = array();

		if ( openssl_pkcs12_read( $binary, $certs, $pass ) ) {
			$parsed = $this->split_p12_certs( $certs );

			if ( ! is_wp_error( $parsed ) ) {
				return $parsed;
			}
		}

		return new \WP_Error(
			'cbc_msan_p12',
			__( 'MSAN .p12 se ne može otvoriti. Provjeri datoteku i lozinku certifikata.', 'connect-by-code' )
		);
	}

	/**
	 * @param array<string, mixed> $certs
	 * @return array{cert: string, key: string, ca: string}|\WP_Error
	 */
	private function split_p12_certs( array $certs ) {
		$key   = trim( (string) ( $certs['pkey'] ?? '' ) );
		$chain = array();

		if ( ! empty( $certs['cert'] ) ) {
			$chain[] = trim( (string) $certs['cert'] );
		}

		foreach ( (array) ( $certs['extracerts'] ?? array() ) as $extra ) {
			$extra = trim( (string) $extra );

			if ( '' !== $extra ) {
				$chain[] = $extra;
			}
		}

		return $this->match_client_cert( $chain, $key );
	}

	/**
	 * Pick the certificate that belongs to the private key; the rest is the CA chain.
	 *
	 * @param array<int, string> $certs
	 * @return array{cert: string, key: string, ca: string}|\WP_Error
	 */
	private function match_client_cert( array $certs, string $key ) {
		$key = $this->normalize_pem_block( $key );

		if ( '' === $key || ! $this->pem_has_key( $key ) ) {
			return new \WP_Error( 'cbc_msan_p12', __( 'MSAN certifikat ne sadrži privatni ključ.', 'connect-by-code' ) );
		}

		$client = '';
		$ca     = array();

		foreach ( $certs as $cert ) {
			$cert = $this->normalize_pem_block( (string) $cert );

			if ( '' === $cert ) {
				continue;
			}

			if ( '' === $client && openssl_x509_check_private_key( $cert, $key ) ) {
				$client = $cert;
				continue;
			}

			$ca[] = $cert;
		}

		if ( '' === $client ) {
			return new \WP_Error( 'cbc_msan_p12', __( 'MSAN certifikat ne sadrži PEM certifikat i ključ.', 'connect-by-code' ) );
		}

		return array(
			'cert' => $client,
			'key'  => $key,
			'ca'   => implode( "\n", $ca ),
		);
	}

	private function normalize_pem_block( string $pem ): string {
		$pem = trim( str_replace( array( "\r\n", "\r" ), "\n", $pem ) );

		if ( '' === $pem ) {
			return '';
		}

		if ( ! preg_match( '/-----BEGIN [^-]+-----/', $pem ) || ! preg_match( '/-----END [^-]+-----/', $pem ) ) {
			return '';
		}

		return $pem . "\n";
	}

	private function pem_has_label( string $pem, string $label ): bool {
		return false !== strpos( $pem, '-----BEGIN ' . $label . '-----' );
	}

	private function pem_has_key( string $pem ): bool {
		return (bool) preg_match( '/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $pem );
	}

	private function key_is_encrypted( string $key ): bool {
		return false !== stripos( $key, 'ENCRYPTED' );
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function missing_cert_message( array $credentials ): string {
		return 'pem' === sanitize_key( (string) ( $credentials['cert_mode'] ?? '' ) )
			? __( 'Učitaj client.pem, key.pem, ca.pem i PIN.', 'connect-by-code' )
			: __( 'Učitaj MSAN .p12 certifikat i lozinku paketa.', 'connect-by-code' );
	}

	/**
	 * Pairs for one article from the hourly full specification list.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array{ok: bool, pairs: array<int, array{name: string, value: string}>}
	 */
	public function specification_pairs( array $credentials, string $sku ): array {
		$sku = trim( $sku );

		if ( self::$spec_list_failed ) {
			return array(
				'ok'    => false,
				'pairs' => array(),
			);
		}

		if ( '' === self::$spec_list_path ) {
			$path = $this->ensure_spec_list( $credentials );

			if ( is_wp_error( $path ) ) {
				self::$spec_list_failed = true;

				return array(
					'ok'    => false,
					'pairs' => array(),
				);
			}

			self::$spec_list_path = (string) $path;
		}

		$index = self::load_spec_index( self::$spec_list_path );

		return array(
			'ok'    => true,
			'pairs' => $index[ $sku ] ?? array(),
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function ensure_spec_list( array $credentials ) {
		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$path = $this->download_sidecar(
			$credentials,
			$this->ssl_curl_options( $files, $credentials ),
			'GetProductsSpecification.aspx',
			'spec',
			'',
			false
		);

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				\wp_delete_file( $file );
			}
		}

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		if ( ! $this->is_full_sidecar( (string) $path ) ) {
			return new \WP_Error( 'cbc_msan_spec', __( 'MSAN nije vratio specifikaciju.', 'connect-by-code' ) );
		}

		return $path;
	}

	/**
	 * @return array<string, array<int, array{name: string, value: string}>>
	 */
	private static function load_spec_index( string $path ): array {
		if ( self::$spec_index_file === $path && is_array( self::$spec_index ) ) {
			return self::$spec_index;
		}

		self::$spec_index_file = $path;
		self::$spec_index      = Indexer::msan_spec_index( $path );

		return self::$spec_index;
	}

	/**
	 * GetProductsSpecification is allowed once per hour. A successful download and error 0010 both use that slot.
	 */
	private static function spec_slot_closed(): bool {
		return (int) get_transient( 'cbc_msan_spec_slot' ) > time();
	}

	private static function close_spec_slot(): void {
		set_transient( 'cbc_msan_spec_slot', time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS );
	}

	private static function body_is_rate_limit( string $path ): bool {
		return str_contains( strtolower( Http::peek( $path, 2048 ) ), 'too many request' );
	}
}
