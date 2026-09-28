<?php
/**
 * Microline — SOAP / ASMX.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Support\Catalog_Progress;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Support\Http;
use ConnectByCode\Sync\Spec_Fetch;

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
				'label'    => __( 'Korisnički ključ', 'connect-by-code' ),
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

		$this->report_progress( $credentials, Catalog_Progress::PHASE_CONNECTING );

		$client   = new Microline_Client( $credentials );
		$response = $client->call( 'arTermsList' );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$inner = $this->decode_result( $response );

		$has_result = (bool) preg_match( '/<result>([^<]*)<\/result>/i', $inner, $error );
		$has_terms  = false !== stripos( $inner, '<arTerms' ) || false !== stripos( $inner, '<term' );
		$result_txt = $has_result ? trim( html_entity_decode( $error[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) ) : '';

		if ( '' === $inner ) {
			return new \WP_Error( 'cbc_microline_unexpected', $this->auth_failed_message() );
		}

		// Microline vraća HTTP 200 i SOAP omotač i kad prijava padne;
		// greška je običan tekst u <result>, npr. "Wrong user data."
		if ( $has_result ) {
			return new \WP_Error( 'cbc_microline_auth', $this->auth_failed_message( $result_txt ) );
		}

		if ( $has_terms ) {
			return true;
		}

		return new \WP_Error( 'cbc_microline_unexpected', $this->auth_failed_message() );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function index_catalog( array $credentials, bool $fresh = false, string $scope = 'all' ) {
		$scope = $this->catalog_scope( $scope );

		if ( ! $fresh ) {
			$cached = Catalog_Store::recall_index( $this->id(), $credentials );

			if ( is_array( $cached ) && (int) ( $cached['index_ver'] ?? 0 ) >= 6 ) {
				$cats_ok   = ! $this->scope_includes( $scope, 'categories' ) || ! empty( $cached['categories'] );
				$fields_ok = ! $this->scope_includes( $scope, 'fields' ) || $this->index_has_stock( $cached ) || ! empty( $cached['sample_fields'] );

				if ( $cats_ok && $fields_ok ) {
					return $cached;
				}
			}
		} else {
			$this->forget_catalog( $credentials );
		}

		$this->report_progress( $credentials, Catalog_Progress::PHASE_DOWNLOADING );

		$client = new Microline_Client( $credentials );
		$index  = array(
			'categories'    => array(),
			'sample_fields' => array(),
			'index_ver'     => 6,
		);

		if ( $this->scope_includes( $scope, 'categories' ) ) {
			$types = $client->call( 'itemTypeList', array(), 60 );

			if ( is_wp_error( $types ) ) {
				return $types;
			}

			$types_xml = $this->soap_inner( $types, 'itemTypeList' );
			$subs_xml  = '';
			$subs      = $client->call( 'itemSubTypeList', array( 'onlyForItemTypeKey' => '' ), 60 );

			if ( ! is_wp_error( $subs ) ) {
				$subs_xml = $this->soap_inner( $subs, 'itemSubTypeList' );
			}

			$items_path = $this->item_list_path( $client, $credentials, $fresh );

			$this->report_progress( $credentials, Catalog_Progress::PHASE_INDEXING );

			$index = Indexer::microline(
				$types_xml,
				$subs_xml,
				is_wp_error( $items_path ) ? '' : $items_path
			);
			$index['index_ver'] = 6;

			if ( ! is_wp_error( $items_path ) && is_string( $items_path ) && is_readable( $items_path ) ) {
				$index['cache_file'] = $items_path;
			}

			if ( empty( $index['categories'] ) ) {
				return new \WP_Error(
					'cbc_microline_types',
					__( 'Microline nije vratio vrste artikala. Provjeri korisnički ključ i lozinku.', 'connect-by-code' )
				);
			}
		} elseif ( $this->scope_includes( $scope, 'fields' ) ) {
			$items_path = $this->item_list_path( $client, $credentials, $fresh );

			if ( ! is_wp_error( $items_path ) && is_string( $items_path ) && is_readable( $items_path ) ) {
				$from_items          = Indexer::microline( '', '', $items_path );
				$index['sample_fields'] = $from_items['sample_fields'] ?? array();
				$index['cache_file']    = $items_path;
			}
		}

		if ( $this->scope_includes( $scope, 'fields' ) ) {
			$index = $this->with_stock_sample( $credentials, $index, $client, $fresh );
			$index = $this->with_spec_sample( $credentials, $index );
		}

		return $this->remember_scoped( $credentials, $index, $scope );
	}

	/**
	 * Light item list for per-category product counts (not the full catalog).
	 *
	 * @param array<string, mixed> $credentials
	 * @return string|\WP_Error
	 */
	private function item_list_path( Microline_Client $client, array $credentials, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'xml', $fresh );

		if ( is_wp_error( $dest ) ) {
			$dest = '';
		} elseif ( ! $fresh && $this->is_item_list_file( $dest ) ) {
			return $dest;
		}

		return $client->call_to_file(
			'itemListFiltered',
			array(
				'tradeMarkKey' => '',
				'itemTypeKey'  => '',
				'extraInfo'    => 'true',
			),
			120,
			is_string( $dest ) ? $dest : '',
			$this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING )
		);
	}

	private function is_item_list_file( string $path ): bool {
		return is_file( $path )
			&& filesize( $path ) > 256
			&& ( Http::file_contains( $path, '<item' ) || Http::file_contains( $path, '<ITEM' ) );
	}

	/**
	 * @param array<string, mixed> $index
	 */
	private function index_has_stock( array $index ): bool {
		$file = (string) ( $index['price_file'] ?? $index['avail_file'] ?? '' );

		return '' !== $file && Indexer::is_microline_price_file( $file );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function with_stock_sample( array $credentials, array $index, ?Microline_Client $client = null, bool $fresh = false ): array {
		$client = $client ?? new Microline_Client( $credentials );
		$path   = $this->price_list_path( $client, $credentials, $fresh );

		if ( is_wp_error( $path ) || ! Indexer::is_microline_price_file( $path ) ) {
			$index['index_ver'] = 6;

			return $index;
		}

		$index['price_file']    = $path;
		$index['index_ver']     = 6;
		$index['sample_fields'] = Indexer::microline_brand_sample(
			Indexer::label_microline_fields(
				Indexer::merge_sample_fields(
					(array) ( $index['sample_fields'] ?? array() ),
					Indexer::microline_stock_fields( $path )
				)
			),
			$path
		);

		$uniques = array();
		Indexer::each_map(
			$path,
			array( 'item', 'ITEM', 'product' ),
			static function ( array $row ) use ( &$uniques ): void {
				Indexer::collect_field_uniques( $uniques, $row );
			}
		);
		$kinds = Indexer::field_kinds_from_uniques( $uniques );
		$index['field_uniques'] = Indexer::compact_field_uniques( $uniques, $kinds );
		$index['field_kinds']   = $kinds;

		return $index;
	}

	/**
	 * One itemData call so the Specifikacije row has a sample. The full crawl runs with the catalog import.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $index
	 * @return array<string, mixed>
	 */
	private function with_spec_sample( array $credentials, array $index ): array {
		$sku   = Indexer::covered_sku();
		$pairs = Spec_Fetch::microline_sample( $credentials, $sku );
		$index['sample_fields'] = Indexer::insert_spec_field(
			is_array( $index['sample_fields'] ?? null ) ? $index['sample_fields'] : array(),
			$pairs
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
	private function price_list_path( Microline_Client $client, array $credentials, bool $fresh = false ) {
		$dest = $this->catalog_dest( $credentials, 'price', $fresh );

		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( ! $fresh && Indexer::is_microline_price_file( $dest ) ) {
			return $dest;
		}

		return $client->call_to_file(
			'priceList',
			array(),
			120,
			$dest,
			$this->progress_callback( $credentials, Catalog_Progress::PHASE_DOWNLOADING )
		);
	}

	/**
	 * Inner XML from a SOAP *Result element, entity-decoded.
	 */
	private function soap_inner( string $soap, string $method ): string {
		$tag = preg_quote( $method . 'Result', '/' );

		if ( ! preg_match( '/' . $tag . '[^>]*>([\s\S]*?)<\/(?:[\w.]+:)?' . $tag . '>/i', $soap, $match ) ) {
			return $soap;
		}

		return html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Inner XML from arTermsListResult, entity-decoded.
	 *
	 * The SOAP wrapper is always named arTermsList*, so searching the raw
	 * envelope for "<arTerms" is a false positive.
	 */
	private function decode_result( string $soap ): string {
		if ( ! preg_match( '/arTermsListResult[^>]*>([\s\S]*?)<\/(?:[\w.]+:)?arTermsListResult>/i', $soap, $match ) ) {
			return '';
		}

		return html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/**
	 * Microline API errors are English; the rest of the plugin is Croatian.
	 */
	private function auth_failed_message( string $api_text = '' ): string {
		$key = strtolower( trim( $api_text, " \t\n\r\0\x0B." ) );

		if ( '' !== $key && ( false !== strpos( $key, 'too many tries' ) || false !== strpos( $key, 'locked for' ) ) ) {
			return __( 'Prijava na Microline nije uspjela. Previše pokušaja — račun je privremeno zaključan (do 1 sat). Pričekaj pa pokušaj ponovno.', 'connect-by-code' );
		}

		$known = array(
			'wrong user data'     => __( 'Korisnički ključ ili lozinka nisu ispravni.', 'connect-by-code' ),
			'wrong userdata'      => __( 'Korisnički ključ ili lozinka nisu ispravni.', 'connect-by-code' ),
			'invalid user'        => __( 'Korisnički ključ ili lozinka nisu ispravni.', 'connect-by-code' ),
			'invalid credentials' => __( 'Korisnički ključ ili lozinka nisu ispravni.', 'connect-by-code' ),
			'access denied'       => __( 'Pristup je odbijen. Provjeri korisnički ključ i lozinku.', 'connect-by-code' ),
		);

		if ( '' !== $key && isset( $known[ $key ] ) ) {
			return sprintf(
				/* translators: %s: Croatian explanation of the supplier error */
				__( 'Prijava na Microline nije uspjela. %s', 'connect-by-code' ),
				$known[ $key ]
			);
		}

		return __( 'Prijava na Microline nije uspjela. Provjeri korisnički ključ i lozinku.', 'connect-by-code' );
	}
}
