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

defined( 'ABSPATH' ) || exit;

class Msan extends Abstract_Supplier {

	public const HOST = 'https://b2b.msan.hr/B2BService/HTTP/';

	/**
	 * MSAN serves the same endpoints from either folder depending on the account.
	 */
	private const FOLDERS = array( 'Product', 'Products' );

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
		return 'msan.png';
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
						'label' => __( '.p12 paket', 'connect-by-code' ),
						'text'  => __( 'Jedna datoteka i lozinka paketa', 'connect-by-code' ),
					),
					'pem' => array(
						'label' => __( 'PEM datoteke', 'connect-by-code' ),
						'text'  => __( 'client.pem, key.pem, ca.pem i PIN', 'connect-by-code' ),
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

		$index = $this->index_with_files( $credentials, $files );

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}

		return is_wp_error( $index ) ? $index : true;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function index_catalog( array $credentials ) {
		$cached = Catalog_Store::recall_index( $this->id(), $credentials );

		if ( is_array( $cached ) && (int) ( $cached['index_ver'] ?? 0 ) >= 4 && $this->index_has_counts( $cached ) ) {
			return $cached;
		}

		$expiry = $this->certificate_error( $credentials );

		if ( is_wp_error( $expiry ) ) {
			return $expiry;
		}

		$files = $this->write_pem_files( $credentials );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$index = $this->index_with_files( $credentials, $files );

		foreach ( $files as $file ) {
			if ( '' !== $file && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}

		return $index;
	}

	/**
	 * @param array<string, mixed>               $credentials
	 * @param array{cert: string, key: string, ca: string} $files
	 * @return array<string, mixed>|\WP_Error
	 */
	private function index_with_files( array $credentials, array $files ) {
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

		$path = $this->download_categories( $credentials, $options );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$map = $this->download_product_map( $credentials, $options );

		$this->report_progress( $credentials, Catalog_Progress::PHASE_INDEXING );

		$index = Indexer::msan( $path, is_wp_error( $map ) ? '' : $map );
		$index['cache_file'] = $path;
		$index['index_ver']  = 4;
		$index               = $this->with_cached_product_sample( $credentials, $index );
		Catalog_Store::remember_index( $this->id(), $credentials, $index );

		return $index;
	}

	/**
	 * One GetProductsList call (5/day). Not part of Testiraj vezu.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fetch_product_sample( array $credentials, bool $force = false ) {
		$cached = Catalog_Store::recall_index( $this->id(), $credentials );
		$cached = is_array( $cached ) ? $cached : array();

		if ( ! $force ) {
			$from_disk = $this->sample_from_cached_list( $credentials );

			if ( is_array( $from_disk ) && $this->has_sidecars( $credentials ) && $this->has_spec( $credentials ) ) {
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
				wp_delete_file( $file );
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
	private function download_categories( array $credentials, array $curl_options ) {
		$dest = Catalog_Store::path( $this->id(), Catalog_Store::fingerprint( $this->id(), $credentials ) );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( is_file( $dest ) && filesize( $dest ) > 64 && ( Http::file_contains( $dest, 'Category' ) || Http::file_contains( $dest, '<Table' ) ) ) {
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
				$last = $path;
				continue;
			}

			if ( Http::file_contains( $path, 'Category' ) || Http::file_contains( $path, '<Table' ) ) {
				return $path;
			}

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
	private function download_product_map( array $credentials, array $curl_options ) {
		$dest = Catalog_Store::path(
			$this->id(),
			Catalog_Store::fingerprint( $this->id(), $credentials ),
			'pmap'
		);

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( $this->is_product_map_file( $dest ) ) {
			return $dest;
		}

		if ( is_file( $dest ) ) {
			wp_delete_file( $dest );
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
				$last = $path;
				continue;
			}

			if ( ! $this->is_product_map_file( $path ) ) {
				wp_delete_file( $path );
				$last = new \WP_Error(
					'cbc_msan_map',
					__( 'MSAN nije vratio mapiranje proizvoda i kategorija.', 'connect-by-code' )
				);
				continue;
			}

			if ( $path !== $dest ) {
				if ( is_file( $dest ) ) {
					wp_delete_file( $dest );
				}

				if ( ! @rename( $path, $dest ) ) {
					if ( ! @copy( $path, $dest ) ) {
						return $path;
					}

					wp_delete_file( $path );
				}
			}

			return $dest;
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
				$last = $path;
				continue;
			}

			if ( ! $this->is_products_list_file( $path ) ) {
				wp_delete_file( $path );
				$last = new \WP_Error(
					'cbc_msan_products',
					__( 'MSAN nije vratio katalog proizvoda. Kvota je 5 preuzimanja dnevno.', 'connect-by-code' )
				);
				continue;
			}

			if ( $path !== $dest ) {
				if ( is_file( $dest ) ) {
					wp_delete_file( $dest );
				}

				if ( ! @rename( $path, $dest ) ) {
					if ( ! @copy( $path, $dest ) ) {
						return $path;
					}

					wp_delete_file( $path );
				}
			}

			return $dest;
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
		$xml     = Indexer::msan_first_product_xml( $path );

		foreach ( array( 'price', 'avail', 'ean' ) as $ext ) {
			$side = $this->sidecar_path( $credentials, $ext );

			if ( is_wp_error( $side ) || ! is_readable( $side ) ) {
				continue;
			}

			$extra = Indexer::msan_sample_fields( $side );
			$fields = Indexer::merge_sample_fields( $fields, $extra, $ext );

			Indexer::each_map(
				$side,
				array( 'Table', 'Product', 'Table1' ),
				static function ( array $row ) use ( &$uniques ): void {
					Indexer::collect_field_uniques( $uniques, $row );
				}
			);
		}

		$spec = $this->sidecar_path( $credentials, 'spec' );

		if ( ! is_wp_error( $spec ) && is_readable( $spec ) ) {
			$fields = Indexer::merge_sample_fields( $fields, Indexer::msan_spec_fields( $spec ), 'spec' );
		}

		$kinds = Indexer::field_kinds_from_uniques( $uniques );

		return array(
			'products_file' => $path,
			'sample_fields' => $fields,
			'sample_xml'    => $xml,
			'field_uniques' => Indexer::compact_field_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function has_sidecars( array $credentials ): bool {
		foreach ( array( 'price', 'avail', 'ean' ) as $ext ) {
			$path = $this->sidecar_path( $credentials, $ext );

			if ( is_wp_error( $path ) || ! is_file( $path ) || filesize( $path ) < 64 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<int, mixed>    $curl_options
	 */
	private function ensure_sidecars( array $credentials, array $curl_options, string $plist, bool $force = false ): void {
		$sku = Indexer::msan_first_product_code( $plist );

		if ( '' === $sku ) {
			return;
		}

		foreach ( array(
			'price' => 'GetProductsPriceList.aspx',
			'avail' => 'GetProductsAvailability.aspx',
			'ean'   => 'GetProductsBarcodes.aspx',
			'spec'  => 'GetProductsSpecification.aspx',
		) as $ext => $file ) {
			$this->download_sidecar( $credentials, $curl_options, $file, $ext, $sku, $force );
		}
	}

	/**
	 * @param array<string, mixed> $credentials
	 */
	private function has_spec( array $credentials ): bool {
		$path = $this->sidecar_path( $credentials, 'spec' );

		return ! is_wp_error( $path ) && is_file( $path ) && filesize( $path ) >= 64;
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

		if ( ! $force && is_file( $dest ) && filesize( $dest ) > 64 ) {
			return $dest;
		}

		$last = null;

		foreach ( self::FOLDERS as $folder ) {
			$tmp = $dest . '.' . sanitize_key( $folder ) . '.part';
			$url = self::HOST . $folder . '/' . $file . '?ProductCode=' . rawurlencode( $sku );

			$path = Http::download(
				$url,
				array(
					'timeout'  => 60,
					'dest'     => $tmp,
					'headers'  => array( 'Accept' => 'application/xml, text/xml, */*' ),
					'curl'     => $curl_options,
					'progress' => $this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING ),
				)
			);

			if ( is_wp_error( $path ) ) {
				$last = $path;
				continue;
			}

			if ( filesize( $path ) < 64 ) {
				wp_delete_file( $path );
				continue;
			}

			if ( $path !== $dest ) {
				if ( is_file( $dest ) ) {
					wp_delete_file( $dest );
				}

				if ( ! @rename( $path, $dest ) ) {
					if ( ! @copy( $path, $dest ) ) {
						return $path;
					}

					wp_delete_file( $path );
				}
			}

			return $dest;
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

		$cert = wp_tempnam( 'cbc-msan-cert' );
		$key  = wp_tempnam( 'cbc-msan-key' );

		if ( ! $cert || ! $key ) {
			return new \WP_Error( 'cbc_msan_temp', __( 'Privremene PEM datoteke nisu stvorene.', 'connect-by-code' ) );
		}

		file_put_contents( $cert, $cert_pem );
		file_put_contents( $key, $key_pem );

		$ca      = '';
		$ca_body = $this->normalize_pem_block( (string) ( $credentials['ca_pem'] ?? '' ) );

		if ( $this->pem_has_label( $ca_body, 'CERTIFICATE' ) ) {
			$ca = wp_tempnam( 'cbc-msan-ca' );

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
}
