<?php
/**
 * Stream a cached catalog XML into categories + sample field names.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Catalog;

defined( 'ABSPATH' ) || exit;

class Indexer {

	/** @var bool */
	private static $xml_errors_prev = false;

	/** @var string */
	private static $last_feed_problem = '';

	/** @var string */
	private static $fatal_feed_problem = '';

	/** @var array<string, string> */
	private static $cover_first = array();

	/** @var array<string, string> */
	private static $cover_row = array();

	/** @var int */
	private static $cover_n = -1;

	/** @var string */
	private static $covered_xml = '';

	/** @var string */
	private static $covered_sku = '';

	/** @var array<int, array{name: string, value: string}> */
	private static $spec_pairs = array();

	/** Byte to resume a budgeted scan, or -1 when the scan finished. */
	private static $next_offset = -1;

	private static $slice_failed = false;

	/** @var string */
	private static $also_sheet_id = '';

	/** @var string */
	private static $also_sheet_url = '';

	/** @var array<string, array<string, string>> */
	private static $also_templates = array();

	public static function last_feed_problem(): string {
		return self::$last_feed_problem;
	}

	/**
	 * Fatal XML error from the latest read. A warning on one article does not count.
	 */
	public static function fatal_feed_problem(): string {
		return self::$fatal_feed_problem;
	}

	public static function reset_feed_problem(): void {
		self::$last_feed_problem  = '';
		self::$fatal_feed_problem = '';
	}

	/**
	 * Friendly Croatian message when the cached catalog XML cannot be read.
	 * Suppresses libxml warnings so they never reach the admin HTML.
	 */
	public static function feed_problem( string $path ): string {
		if ( '' !== self::$last_feed_problem ) {
			return self::$last_feed_problem;
		}

		if ( '' === $path ) {
			return '';
		}

		if ( ! is_readable( $path ) ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
			return self::$last_feed_problem;
		}

		$size = (int) filesize( $path );

		if ( $size < 1 ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog je prazan.', 'connect-by-code' );
			return self::$last_feed_problem;
		}

		self::begin_xml_read();
		$reader = new \XMLReader();
		$opened = $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT );

		if ( $opened ) {
			while ( $reader->read() ) {
			}
			$reader->close();
		}

		self::end_xml_read();

		if ( '' === self::$last_feed_problem && ! $opened ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
		}

		return self::$last_feed_problem;
	}

	private static function begin_xml_read(): void {
		self::$xml_errors_prev    = libxml_use_internal_errors( true );
		self::$fatal_feed_problem = '';
		libxml_clear_errors();
	}

	private static function end_xml_read(): void {
		$errors = libxml_get_errors();

		if ( array() !== $errors ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
		}

		foreach ( $errors as $err ) {
			if ( $err instanceof \LibXMLError && LIBXML_ERR_FATAL === (int) $err->level ) {
				self::$fatal_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
				break;
			}
		}

		libxml_clear_errors();
		libxml_use_internal_errors( self::$xml_errors_prev );
	}

	private static function mark_unreadable_feed(): void {
		if ( '' === self::$fatal_feed_problem ) {
			self::$fatal_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
		}
	}

	/**
	 * ALSO receiveXML_API — unique WEB_* tree + first product fields.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}|array{partial: true}|\WP_Error
	 */
	public static function also( string $path ): array|\WP_Error {
		$groups  = array();
		$uniques = array();
		$slice   = self::open_slice( $path, $groups, $uniques );

		if ( is_wp_error( $slice ) ) {
			return $slice;
		}

		self::each_map(
			$path,
			array( 'viewCustomerDiscount' ),
			static function ( array $row, string $xml = '' ) use ( &$groups, &$uniques ): void {
				self::note_cover( $row, $xml );
				self::collect_uniques( $uniques, $row );
				self::also_category( $row, $groups );
			},
			$slice
		);

		if ( $slice >= 0 ) {
			$held = self::hold_slice( $path, $groups, $uniques );

			if ( null !== $held ) {
				return $held;
			}
		}

		$kinds = self::field_kinds_from_uniques( $uniques );

		return array(
			'categories'    => self::sort_tree( array_values( $groups ) ),
			'sample_fields' => self::drop_category_fields( self::label_also_fields( self::fields_from_cover() ) ),
			'sample_xml'    => self::covered_xml(),
			'field_uniques' => self::compact_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	/**
	 * ASBIS PriceAvail.xml — unique GROUP_ID/NAME + columns filled anywhere in the file.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}|array{partial: true}|\WP_Error
	 */
	public static function asbis( string $path ): array|\WP_Error {
		$groups  = array();
		$uniques = array();
		$slice   = self::open_slice( $path, $groups, $uniques );

		if ( is_wp_error( $slice ) ) {
			return $slice;
		}

		self::each_map(
			$path,
			array( 'PRICE' ),
			static function ( array $row, string $xml = '' ) use ( &$groups, &$uniques ): void {
				self::note_cover( $row, $xml );
				self::collect_uniques( $uniques, $row );

				$code  = trim( (string) ( $row['GROUP_ID'] ?? $row['group'] ?? '' ) );
				$label = trim( (string) ( $row['GROUP_NAME'] ?? $code ) );

				if ( '' === $code ) {
					return;
				}

				if ( ! isset( $groups[ $code ] ) ) {
					$groups[ $code ] = array(
						'id'     => 'type:' . $code,
						'code'   => $code,
						'label'  => '' !== $label ? $label : $code,
						'parent' => '',
						'count'  => 0,
					);
				}

				++$groups[ $code ]['count'];
			},
			$slice
		);

		if ( $slice >= 0 ) {
			$held = self::hold_slice( $path, $groups, $uniques );

			if ( null !== $held ) {
				return $held;
			}
		}

		$image = trim( (string) ( self::$cover_first['SMALL_IMAGE'] ?? '' ) );

		if ( '' !== $image ) {
			$large = self::asbis_larger_image( $image );

			if ( '' !== $large && $large !== $image ) {
				self::note_cover( array( 'LARGE_IMAGE' => $large ) );
			}
		}

		$kinds = self::field_kinds_from_uniques( $uniques );

		return array(
			'categories'    => self::sort_categories( array_values( $groups ) ),
			'sample_fields' => self::drop_category_fields(
				self::insert_spec_field(
					self::asbis_with_name_field( self::label_asbis_fields( self::fields_from_cover() ) ),
					array()
				)
			),
			'sample_xml'    => self::covered_xml(),
			'field_uniques' => self::compact_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	/**
	 * MSAN GetCategoriesList dataset rows, optional GetProductsCategory for counts.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}
	 */
	public static function msan( string $path, string $map_path = '' ): array {
		$groups = array();

		self::each_map(
			$path,
			array( 'Table', 'Category', 'Table1' ),
			static function ( array $row ) use ( &$groups ): void {
				$code  = self::first( $row, array( 'CategoryId', 'CategoryID', 'Id', 'ID', 'ProductTypeId', 'TypeId' ) );
				$label = self::first( $row, array( 'CategoryName', 'Name', 'ProductType', 'Category', 'Description' ) );
				$parent = self::first( $row, array( 'ParentCategoryID', 'ParentCategoryId', 'ParentId', 'ParentID' ) );

				if ( '' === $label && '' === $code ) {
					return;
				}

				if ( '' === $code ) {
					$code = $label;
				}

				if ( '' === $label ) {
					$label = $code;
				}

				$id = 'type:' . $code;

				if ( ! isset( $groups[ $id ] ) ) {
					$groups[ $id ] = array(
						'id'     => $id,
						'code'   => $code,
						'label'  => $label,
						'parent' => '' !== $parent ? 'type:' . $parent : '',
					);
				}
			}
		);

		if ( '' !== $map_path && is_readable( $map_path ) ) {
			$direct = self::msan_product_counts( $map_path );

			if ( array() !== $direct ) {
				self::msan_apply_counts( $groups, $direct );
			}
		}

		return array(
			'categories'    => self::sort_tree( array_values( $groups ) ),
			'sample_fields' => array(),
		);
	}

	/**
	 * Columns filled on any GetProductsList product, not only the first row.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function msan_sample_fields( string $path ): array {
		self::reset_cover();

		self::each_map(
			$path,
			array( 'Table', 'Product', 'Table1' ),
			static function ( array $row, string $xml = '' ): void {
				if ( ! self::msan_row_is_product( $row ) ) {
					return;
				}

				self::note_cover( $row, $xml );
			}
		);

		return self::drop_category_fields( self::label_msan_fields( self::fields_from_cover() ) );
	}

	public static function msan_first_product_code( string $path ): string {
		$code = '';

		self::each_map(
			$path,
			array( 'Table', 'Product', 'Table1' ),
			static function ( array $row ) use ( &$code ): void {
				if ( '' !== $code || ! self::msan_row_is_product( $row ) ) {
					return;
				}

				$code = self::first( $row, array( 'ProductCode', 'ProductId', 'ProductID', 'ItemCode' ) );
			}
		);

		return $code;
	}

	public static function also_first_article( string $path ): string {
		$row = self::map_from_xml( self::first_element_xml( $path, array( 'viewCustomerDiscount' ) ) );

		return self::first( $row, array( 'BrojArtikla', 'ProductID', 'ProductId' ) );
	}

	public static function asbis_first_wic( string $path ): string {
		$row = self::map_from_xml( self::first_element_xml( $path, array( 'PRICE' ) ) );

		return self::first( $row, array( 'WIC', 'ProductCode' ) );
	}

	public static function asbis_first_image( string $path ): string {
		$row = self::map_from_xml( self::first_element_xml( $path, array( 'PRICE' ) ) );

		return trim( (string) ( $row['SMALL_IMAGE'] ?? '' ) );
	}

	/**
	 * CNET product TSV — weight, package dims, longer copy, HD image.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function also_cnet_fields( string $path, string $product_id = '', string $sci = '' ): array {
		unset( $product_id );

		$first = array();
		$best  = array();
		$n     = -1;

		self::$also_sheet_id  = '';
		self::$also_sheet_url = '';

		self::tsv_each(
			$path,
			static function ( array $row ) use ( &$first, &$best, &$n ): void {
				$pick = self::also_cnet_pick( $row );

				if ( array() === $pick ) {
					return;
				}

				$filled = count( $pick );

				foreach ( $pick as $key => $value ) {
					if ( ! isset( $first[ $key ] ) ) {
						$first[ $key ] = $value;
					}
				}

				if ( $filled > $n ) {
					$n    = $filled;
					$best = $pick;
					$url  = trim( (string) ( $row['DatasheetUrl'] ?? '' ) );
					$id   = self::cell( $row, array( 'ProductID', 'ProductId' ) );

					if ( '' !== $url && '' !== $id ) {
						self::$also_sheet_id  = $id;
						self::$also_sheet_url = $url;
					}
				}
			}
		);

		$ordered = array();

		foreach ( $best as $key => $value ) {
			if ( isset( $first[ $key ] ) ) {
				$ordered[ $key ] = '' !== trim( (string) $value ) ? $value : $first[ $key ];
			}
		}

		foreach ( $first as $key => $value ) {
			if ( ! isset( $ordered[ $key ] ) ) {
				$ordered[ $key ] = $value;
			}
		}

		if ( isset( $ordered['DatasheetUrl'] ) ) {
			$ordered['DatasheetUrl'] = self::also_fill_sci( (string) $ordered['DatasheetUrl'], $sci );
		}

		return self::label_also_fields( self::fields_from_map( $ordered, 200 ) );
	}

	/**
	 * Richest CNET row that has a datasheet template. Set by also_cnet_fields().
	 *
	 * @return array{id: string, url: string}
	 */
	public static function also_sheet_target(): array {
		return array(
			'id'  => self::$also_sheet_id,
			'url' => self::$also_sheet_url,
		);
	}

	/**
	 * Put the customer SCI into ALSO's datasheet template.
	 * An empty SCI stays visible as the word SCI so the preview does not eat the marker.
	 */
	public static function also_fill_sci( string $url, string $sci ): string {
		$url = trim( $url );

		if ( '' === $url || false === stripos( $url, '<SCI>' ) ) {
			return $url;
		}

		$token = '' !== trim( $sci ) ? rawurlencode( trim( $sci ) ) : 'SCI';

		return str_ireplace( '<SCI>', $token, $url );
	}

	/**
	 * Name/value rows from one ALSO datasheet page.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function also_datasheet_pairs( string $html ): array {
		$pairs = array();

		if ( ! preg_match_all( '#<td[^>]*class="name"[^>]*>(.*?)</td>\s*<td[^>]*class="value"[^>]*>(.*?)</td>#si', $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		foreach ( $matches as $match ) {
			$pairs[] = array(
				'name'  => (string) ( $match[1] ?? '' ),
				'value' => (string) ( $match[2] ?? '' ),
			);
		}

		return self::clean_spec_pairs( $pairs );
	}

	/**
	 * Datasheet template for one CNET product.
	 */
	public static function also_datasheet_template( string $path, string $product_id ): string {
		$product_id = trim( $product_id );

		if ( '' === $product_id || '' === $path || ! is_readable( $path ) ) {
			return '';
		}

		if ( ! isset( self::$also_templates[ $path ] ) ) {
			$map = array();

			self::tsv_each(
				$path,
				static function ( array $row ) use ( &$map ): void {
					$id  = self::cell( $row, array( 'ProductID', 'ProductId' ) );
					$url = trim( (string) ( $row['DatasheetUrl'] ?? '' ) );

					if ( '' !== $id && '' !== $url ) {
						$map[ $id ] = $url;
					}
				}
			);

			self::$also_templates[ $path ] = $map;
		}

		return self::$also_templates[ $path ][ $product_id ] ?? '';
	}

	/**
	 * ASBIS ProductList.xml — HD image, longer description, weight/dims from AttrList.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function asbis_content_fields( string $path, string $wic = '' ): array {
		unset( $wic );

		self::each_product_node(
			$path,
			static function ( array $row, string $xml = '' ): void {
				$pairs = self::pairs_from_json( (string) ( $row['_specs'] ?? '' ) );
				unset( $row['_specs'] );
				self::note_spec_pairs( $pairs );
				self::note_cover( $row, $xml );
			}
		);

		return self::label_asbis_fields( self::fields_from_cover() );
	}

	/**
	 * Ask IT4Profit for the largest published derivative instead of a thumb.
	 */
	public static function asbis_larger_image( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$out = preg_replace( '#/resize/\d+x\d+x#i', '/resize/900x900x', $url );
		$out = is_string( $out ) ? $out : $url;
		$out = preg_replace( '/([?&])RESIZE=\d+x\d+x?/i', '$1RESIZE=900x900x', $out );

		return is_string( $out ) ? $out : $url;
	}

	/**
	 * Specification pairs grouped by product code. One pass over the full list.
	 *
	 * @return array<string, array<int, array{name: string, value: string}>>
	 */
	public static function msan_spec_index( string $path ): array {
		$grouped = array();

		self::each_map(
			$path,
			array( 'Table', 'Product', 'Table1' ),
			static function ( array $row ) use ( &$grouped ): void {
				$code = self::first( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );
				$name = trim( (string) ( $row['SpecificationItemName'] ?? $row['Name'] ?? '' ) );
				$val  = trim( (string) ( $row['SpecificationItemValues'] ?? $row['Value'] ?? '' ) );

				if ( '' === $code || '' === $name || isset( $grouped[ $code ][ $name ] ) ) {
					return;
				}

				if ( '' !== $val && str_starts_with( $val, '<' ) ) {
					$val = self::msan_spec_value( $val );
				}

				if ( '' === $val || self::spec_name_excluded( $name ) ) {
					return;
				}

				$grouped[ $code ][ $name ] = $val;
			}
		);

		$index = array();

		foreach ( $grouped as $code => $map ) {
			$pairs = array();

			foreach ( $map as $name => $value ) {
				$pairs[] = array(
					'name'  => (string) $name,
					'value' => (string) $value,
				);
			}

			$index[ $code ] = $pairs;
		}

		return $index;
	}

	/**
	 * Pairs for one article. An empty code uses the first article, for the field sample.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function msan_spec_pairs( string $path, string $sku = '' ): array {
		$index = self::msan_spec_index( $path );
		$sku   = trim( $sku );

		if ( '' !== $sku ) {
			return $index[ $sku ] ?? array();
		}

		$first = reset( $index );

		return is_array( $first ) ? $first : array();
	}

	/**
	 * One Specifikacije row from a single-SKU specification file.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function msan_spec_fields( string $path ): array {
		return array( self::spec_field_row( self::msan_spec_pairs( $path ) ) );
	}

	/**
	 * @param array<int, array<string, string>> ...$lists
	 * @return array<int, array<string, string>>
	 */
	public static function merge_sample_fields( array $base, array $extra, string $prefix = '' ): array {
		$have = array();

		foreach ( $base as $field ) {
			$have[ (string) ( $field['key'] ?? '' ) ] = true;
		}

		foreach ( $extra as $field ) {
			$key = (string) ( $field['key'] ?? '' );

			if ( '' === $key ) {
				continue;
			}

			if ( isset( $have[ $key ] ) ) {
				if ( '' === $prefix ) {
					continue;
				}

				$key           = $prefix . '.' . $key;
				$field['key']  = $key;
			}

			$have[ $key ] = true;
			$base[]       = $field;
		}

		return $base;
	}

	/**
	 * @param array<string, array<string, true>> $uniques
	 * @return array<string, string>
	 */
	public static function field_kinds_from_uniques( array $uniques ): array {
		$kinds = array();

		foreach ( $uniques as $key => $set ) {
			$kinds[ (string) $key ] = self::stock_kind_from_values( array_keys( $set ) );
		}

		return $kinds;
	}

	/**
	 * @param array<int|string, string> $values
	 */
	/**
	 * @return array{field_uniques: array<string, array<int, string>>, field_kinds: array<string, string>}
	 */
	public static function field_stats_from_file( string $path, array $element_names ): array {
		$uniques = array();

		self::each_map(
			$path,
			$element_names,
			static function ( array $row ) use ( &$uniques ): void {
				self::collect_uniques( $uniques, $row );
			}
		);

		$kinds = self::field_kinds_from_uniques( $uniques );

		return array(
			'field_uniques' => self::compact_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	public static function stock_kind_from_values( array $values ): string {
		$nums = array();

		foreach ( $values as $value ) {
			$value = trim( (string) $value );

			if ( '' === $value ) {
				continue;
			}

			if ( ! preg_match( '/^-?\d+(?:[.,]\d+)?$/', $value ) ) {
				return 'values';
			}

			$nums[] = (float) str_replace( ',', '.', $value );
		}

		if ( array() === $nums ) {
			return 'values';
		}

		return max( $nums ) > 4 ? 'quantity' : 'values';
	}

	/**
	 * @param array<int|string, string> $values
	 * @return array<string, string>
	 */
	public static function default_stock_map( array $values ): array {
		$map = array();

		foreach ( $values as $value ) {
			$key = trim( (string) $value );

			if ( '' === $key ) {
				continue;
			}

			$norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( $key, 'UTF-8' ) : strtolower( $key );

			if ( in_array( $norm, array( 'raspoloživo', 'raspolozivo', 'dostupno', 'available', 'in stock', 'na zalihi' ), true ) ) {
				$map[ $norm ] = 'instock';
				continue;
			}

			if ( in_array( $norm, array( 'na upit', 'po narudžbi', 'po narudzbi', 'on request', 'backorder' ), true ) ) {
				$map[ $norm ] = 'onbackorder';
				continue;
			}

			if ( in_array( $norm, array( 'nema', 'nema na zalihi', 'nedostupno', 'out of stock', '0' ), true ) ) {
				$map[ $norm ] = 'outofstock';
				continue;
			}

			$map[ $norm ] = '';
		}

		return $map;
	}

	public static function msan_first_product_xml( string $path ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}

		self::begin_xml_read();
		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			self::end_xml_read();
			return '';
		}

		$xml = '';

		try {
			while ( $reader->read() ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
					continue;
				}

				$name = strtolower( $reader->localName );

				if ( ! in_array( $name, array( 'table', 'product', 'table1' ), true ) ) {
					continue;
				}

				$outer = $reader->readOuterXml();

				if ( ! is_string( $outer ) || '' === $outer ) {
					continue;
				}

				if ( self::msan_row_is_product( self::map_from_xml( $outer ) ) ) {
					$xml = $outer;
					break;
				}
			}
		} finally {
			$reader->close();
			self::end_xml_read();
		}

		return $xml;
	}

	/**
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function label_msan_fields( array $fields ): array {
		return self::apply_labels(
			$fields,
			array(
				'ProductCode'              => 'Šifra',
				'ProductName'              => 'Naziv',
				'ProductPartnerPrice'      => 'Cijena',
				'PartnerPrice'             => 'Cijena',
				'Price'                    => 'Cijena',
				'ProductAvailability'      => 'Zaliha',
				'Availability'             => 'Zaliha',
				'Quantity'                 => 'Zaliha',
				'Brand'                    => 'Brend',
				'BarcodeValue'             => 'EAN / GTIN',
				'Barcode'                  => 'EAN / GTIN',
				'EAN'                      => 'EAN / GTIN',
				'ProductImageUrl'          => 'Slika',
				'ProductType'              => 'Kategorija',
				'B2CCategoryId'            => 'B2C kategorija',
				'ProductTypeId'            => 'ID kategorije',
				'PackageWeight'            => 'Težina',
				'PackageDimensionLength'   => 'Duljina',
				'PackageDimensionWidth'    => 'Širina',
				'PackageDimensionHeight'   => 'Visina',
				'TechnicalDescription'     => 'Opis',
				'MarketingDescription'     => 'Kratki opis',
				'specifications'           => 'Specifikacije',
			)
		);
	}

	/**
	 * @param array<int, array<string, string>> $fields
	 * @param array<string, string>             $labels
	 * @return array<int, array<string, string>>
	 */
	private static function apply_labels( array $fields, array $labels ): array {
		foreach ( $fields as &$field ) {
			$key = (string) ( $field['key'] ?? '' );

			if ( isset( $labels[ $key ] ) ) {
				$field['label'] = $labels[ $key ];
			}
		}

		unset( $field );

		return $fields;
	}

	/**
	 * @param array<string, array<string, true>> $uniques
	 * @param array<string, string>              $row
	 */
	/**
	 * @param array<string, array<string, true>> $uniques
	 * @param array<string, string>              $row
	 */
	public static function collect_field_uniques( array &$uniques, array $row ): void {
		self::collect_uniques( $uniques, $row );
	}

	/**
	 * @param array<string, array<string, true>> $uniques
	 * @param array<string, string>              $kinds
	 * @return array<string, array<int, string>>
	 */
	public static function compact_field_uniques( array $uniques, array $kinds ): array {
		return self::compact_uniques( $uniques, $kinds );
	}

	private static function collect_uniques( array &$uniques, array $row ): void {
		foreach ( $row as $key => $value ) {
			$value = trim( (string) $value );

			if ( '' === $value ) {
				continue;
			}

			$key = (string) $key;

			if ( ! isset( $uniques[ $key ] ) ) {
				$uniques[ $key ] = array();
			}

			if ( count( $uniques[ $key ] ) >= 80 ) {
				continue;
			}

			$uniques[ $key ][ $value ] = true;
		}
	}

	/**
	 * @param array<string, array<string, true>> $uniques
	 * @param array<string, string>              $kinds
	 * @return array<string, array<int, string>>
	 */
	private static function compact_uniques( array $uniques, array $kinds ): array {
		$out = array();

		foreach ( $uniques as $key => $set ) {
			$vals = array_keys( $set );

			if ( count( $vals ) > 40 && 'quantity' === ( $kinds[ $key ] ?? '' ) ) {
				continue;
			}

			if ( count( $vals ) <= 40 ) {
				$out[ (string) $key ] = array_values( $vals );
			}
		}

		return $out;
	}

	/**
	 * @param array<string, string> $row
	 */
	public static function msan_row_is_product( array $row ): bool {
		$sku = self::first( $row, array( 'ProductCode', 'ProductId', 'ProductID', 'ItemCode' ) );

		if ( '' === $sku ) {
			return false;
		}

		foreach ( $row as $key => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			$norm = strtolower( (string) $key );

			if ( in_array( $norm, array( 'productcode', 'productid', 'itemcode', 'categoryid', 'id' ), true ) ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * @return array<string, int>
	 */
	private static function msan_product_counts( string $path ): array {
		$counts = array();

		self::each_map(
			$path,
			array( 'Table', 'Category', 'Table1' ),
			static function ( array $row ) use ( &$counts ): void {
				$sku = self::first( $row, array( 'ProductCode', 'ProductId', 'ProductID', 'ItemCode' ) );

				if ( '' === $sku ) {
					return;
				}

				$code = self::first( $row, array( 'CategoryId', 'CategoryID', 'Id', 'ID' ) );

				if ( '' === $code ) {
					return;
				}

				$counts[ $code ] = ( $counts[ $code ] ?? 0 ) + 1;
			}
		);

		return $counts;
	}

	/**
	 * Direct counts plus subtree roll-up so parents show the total under them.
	 *
	 * @param array<string, array<string, mixed>> $groups
	 * @param array<string, int>                  $direct
	 */
	private static function msan_apply_counts( array &$groups, array $direct ): void {
		$by_parent = array();

		foreach ( $groups as $id => $item ) {
			$parent = (string) ( $item['parent'] ?? '' );

			if ( '' !== $parent && isset( $groups[ $parent ] ) ) {
				$by_parent[ $parent ][] = (string) $id;
			}
		}

		$memo = array();
		$sub  = static function ( string $id ) use ( &$sub, &$groups, &$by_parent, $direct, &$memo ): int {
			if ( isset( $memo[ $id ] ) ) {
				return $memo[ $id ];
			}

			$code = (string) ( $groups[ $id ]['code'] ?? '' );
			$n    = (int) ( $direct[ $code ] ?? 0 );

			foreach ( $by_parent[ $id ] ?? array() as $child ) {
				$n += $sub( (string) $child );
			}

			$groups[ $id ]['count'] = $n;

			return $memo[ $id ] = $n;
		};

		foreach ( array_keys( $groups ) as $id ) {
			$sub( (string) $id );
		}
	}

	/**
	 * Microline itemTypeList + itemSubTypeList, optional item list for counts.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}
	 */
	public static function microline( string $types_xml, string $subs_xml = '', string $items_path = '' ): array {
		$items = self::microline_types( $types_xml );

		if ( '' !== $subs_xml ) {
			$items = array_merge( $items, self::microline_subtypes( $subs_xml ) );
		}

		if ( '' !== $items_path && is_readable( $items_path ) ) {
			$counts = self::microline_item_counts( $items_path );

			if ( array() !== $counts['type'] || array() !== $counts['sub'] ) {
				foreach ( $items as &$item ) {
					$code = (string) ( $item['code'] ?? '' );

					if ( str_starts_with( (string) ( $item['id'] ?? '' ), 'sub:' ) ) {
						$item['count'] = (int) ( $counts['sub'][ $code ] ?? 0 );
					} else {
						$item['count'] = (int) ( $counts['type'][ $code ] ?? 0 );
					}
				}

				unset( $item );
			}
		}

		$fields = self::sample_fields_from_file( $items_path );

		if ( array() === $fields ) {
			$fields = self::microline_default_fields();
		}

		return array(
			'categories'    => self::sort_tree( $items ),
			'sample_fields' => self::drop_category_fields( self::label_microline_fields( $fields ) ),
			'sample_xml'    => self::covered_xml(),
		);
	}

	/**
	 * @return array{type: array<string, int>, sub: array<string, int>}
	 */
	private static function microline_item_counts( string $path ): array {
		$counts = array(
			'type' => array(),
			'sub'  => array(),
		);

		foreach ( array( 'item', 'product' ) as $name ) {
			$found = false;

			self::each_map(
				$path,
				array( $name ),
				static function ( array $row ) use ( &$counts, &$found ): void {
					$found = true;
					$group = self::first( $row, array( 'group', 'itemType', 'itemTypeKey', 'type' ) );
					$sub   = self::first( $row, array( 'subGroup', 'subType', 'itemSubType', 'subGroupKey' ) );

					if ( '' !== $group ) {
						$counts['type'][ $group ] = ( $counts['type'][ $group ] ?? 0 ) + 1;
					}

					if ( '' !== $sub ) {
						$counts['sub'][ $sub ] = ( $counts['sub'][ $sub ] ?? 0 ) + 1;
					}
				}
			);

			if ( $found ) {
				break;
			}
		}

		return $counts;
	}

	/**
	 * First product-like element from a cached catalog. Not the whole file.
	 */
	public static function first_element_xml( string $path, array $element_names = array() ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}

		if ( array() === $element_names ) {
			$element_names = array( 'viewCustomerDiscount', 'PRICE', 'product', 'Product', 'item', 'ITEM', 'Table', 'Table1' );
		}

		$reader = new \XMLReader();
		$use_internal = libxml_use_internal_errors( true );
		libxml_clear_errors();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
			libxml_clear_errors();
			libxml_use_internal_errors( $use_internal );
			return '';
		}

		$want = array();

		foreach ( $element_names as $name ) {
			$want[ strtolower( (string) $name ) ] = true;
		}

		$xml = '';

		while ( $reader->read() ) {
			if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}

			if ( ! isset( $want[ strtolower( $reader->localName ) ] ) ) {
				continue;
			}

			$outer = $reader->readOuterXml();
			$xml   = is_string( $outer ) ? $outer : '';
			break;
		}

		if ( false !== libxml_get_last_error() ) {
			self::$last_feed_problem = __( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' );
		}

		$reader->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $use_internal );

		return $xml;
	}

	/**
	 * One product, as a short tree for the wizard viewer. Siblings are ordered by tag name.
	 *
	 * @param array<int, array<string, mixed>> $fields Sample fields already shown in the mapping table.
	 * @return array<string, mixed>
	 */
	public static function viewer_tree( string $xml, array $fields = array() ): array {
		$tree = self::viewer_tree_from_xml( $xml );

		if ( array() === $tree ) {
			$tree = array(
				'name'     => 'product',
				'text'     => '',
				'children' => array(),
			);
		}

		$names = array();
		self::viewer_tree_names( $tree, $names );
		$extra = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key = (string) ( $field['key'] ?? '' );

			if ( '' === $key || isset( $names[ $key ] ) ) {
				continue;
			}

			$extra[] = array(
				'name'     => $key,
				'text'     => self::sample_preview( (string) ( $field['sample'] ?? '' ) ),
				'children' => array(),
			);
			$names[ $key ] = true;
		}

		if ( array() !== $extra ) {
			$tree['children'] = self::sort_viewer_children( array_merge( (array) $tree['children'], $extra ) );
		}

		if ( array() === $tree['children'] && '' === (string) $tree['text'] ) {
			return array();
		}

		return $tree;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function viewer_tree_from_xml( string $xml ): array {
		$xml = trim( $xml );

		if ( '' === $xml ) {
			return array();
		}

		$xml = preg_replace( '/\sxmlns(?::\w+)?="[^"]*"/i', '', $xml ) ?? $xml;
		libxml_use_internal_errors( true );
		$node = simplexml_load_string( $xml );
		libxml_clear_errors();

		if ( false === $node ) {
			return array();
		}

		return self::viewer_tree_node( $node, 0 );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function viewer_tree_node( \SimpleXMLElement $node, int $depth ): array {
		$children = array();

		foreach ( $node->attributes() as $name => $value ) {
			$children[] = array(
				'name'     => (string) $name,
				'text'     => self::sample_preview( (string) $value ),
				'children' => array(),
			);
		}

		if ( $depth < 5 ) {
			$shown = 0;

			foreach ( $node->children() as $child ) {
				if ( $shown >= 40 ) {
					$children[] = array(
						'name'     => '',
						'text'     => '…',
						'children' => array(),
						'more'     => true,
					);
					break;
				}

				$children[] = self::viewer_tree_node( $child, $depth + 1 );
				++$shown;
			}
		}

		$children = self::sort_viewer_children( $children );

		return array(
			'name'     => $node->getName(),
			'text'     => array() === $children ? self::sample_preview( (string) $node ) : '',
			'children' => $children,
		);
	}

	/**
	 * @param array<string, true> $names
	 * @param array<string, mixed> $node
	 */
	private static function viewer_tree_names( array $node, array &$names ): void {
		$name = (string) ( $node['name'] ?? '' );

		if ( '' !== $name ) {
			$names[ $name ] = true;
		}

		foreach ( (array) ( $node['children'] ?? array() ) as $child ) {
			if ( is_array( $child ) ) {
				self::viewer_tree_names( $child, $names );
			}
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $children
	 * @return array<int, array<string, mixed>>
	 */
	private static function sort_viewer_children( array $children ): array {
		$more = array();
		$rest = array();

		foreach ( $children as $child ) {
			if ( ! empty( $child['more'] ) ) {
				$more[] = $child;
				continue;
			}

			$rest[] = $child;
		}

		usort(
			$rest,
			static function ( $a, $b ) {
				return strcasecmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) );
			}
		);

		return array_merge( $rest, $more );
	}

	/**
	 * priceList keeps qty on the first <item> (often as freeOnStock attribute).
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function microline_stock_fields( string $path ): array {
		if ( ! self::is_microline_price_file( $path ) ) {
			return array();
		}

		$xml = self::first_element_xml( $path, array( 'item', 'ITEM', 'product' ) );

		if ( '' === $xml ) {
			return array();
		}

		$row  = self::map_from_xml( $xml );
		$pick = array();

		foreach ( array( 'freeOnStock', 'quantityAvailable', 'qty', 'quantity', 'stock' ) as $key ) {
			$value = trim( (string) ( $row[ $key ] ?? '' ) );

			if ( '' !== $value ) {
				$pick[ $key ] = $value;
			}
		}

		return self::label_microline_fields( self::fields_from_map( $pick ) );
	}

	/**
	 * Catalog tradeMark is a code. The price file has the name for the same item.
	 *
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function microline_brand_sample( array $fields, string $price_path ): array {
		$item = '';

		foreach ( $fields as $field ) {
			$key = (string) ( $field['key'] ?? '' );

			if ( ! in_array( $key, array( 'key', 'itemKey', 'itemkey' ), true ) ) {
				continue;
			}

			$item = trim( (string) ( $field['sample'] ?? '' ) );

			if ( '' !== $item ) {
				break;
			}
		}

		$name = self::microline_trade_mark_name( $price_path, $item );

		if ( '' === $name ) {
			return $fields;
		}

		foreach ( $fields as &$field ) {
			if ( 'tradeMark' === (string) ( $field['key'] ?? '' ) ) {
				$field['sample'] = self::sample_preview( $name );
			}
		}

		unset( $field );

		return $fields;
	}

	/**
	 * Display name from a price-list item. Empty when the file only has the code.
	 */
	public static function microline_trade_mark_name( string $path, string $item_key = '' ): string {
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}

		$xml = file_get_contents( $path );

		if ( ! is_string( $xml ) || ! preg_match_all( '/<item\b([^>]*)>/i', $xml, $matches ) ) {
			return '';
		}

		foreach ( $matches[1] as $attrs ) {
			if ( ! preg_match( '/\bkey="([^"]*)"/i', (string) $attrs, $key_match ) ) {
				continue;
			}

			if ( '' !== $item_key && trim( (string) $key_match[1] ) !== $item_key ) {
				continue;
			}

			if ( ! preg_match( '/\btradeMark="([^"]*)"/i', (string) $attrs, $name_match ) ) {
				continue;
			}

			if ( ! preg_match( '/\btradeMarkKey="([^"]*)"/i', (string) $attrs, $code_match ) ) {
				continue;
			}

			$name = trim( (string) $name_match[1] );
			$code = trim( (string) $code_match[1] );

			if ( '' === $name || '' === $code || 0 === strcasecmp( $name, $code ) ) {
				continue;
			}

			return $name;
		}

		return '';
	}

	public static function is_microline_price_file( string $path ): bool {
		if ( ! is_file( $path ) || filesize( $path ) < 64 ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return false;
		}

		$head = (string) fread( $handle, 8192 );
		fclose( $handle );

		return false !== stripos( $head, 'freeOnStock' )
			|| false !== stripos( $head, 'quantityAvailable' );
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	public static function sample_fields_from_file( string $path ): array {
		if ( '' === $path || ! is_readable( $path ) ) {
			return array();
		}

		self::reset_cover();
		self::each_map(
			$path,
			array( 'viewCustomerDiscount', 'PRICE', 'product', 'Product', 'item', 'ITEM', 'Table', 'Table1' ),
			static function ( array $row, string $xml = '' ): void {
				self::note_cover( $row, $xml );
			}
		);

		return self::fields_from_cover();
	}

	/**
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function label_microline_fields( array $fields ): array {
		return self::apply_labels(
			$fields,
			array(
				'key'                       => 'Šifra',
				'itemKey'                   => 'Šifra',
				'name'                      => 'Naziv',
				'gtin'                      => 'EAN / GTIN',
				'ean'                       => 'EAN',
				'tradeMark'                 => 'Brend',
				'type'                      => 'Vrsta',
				'subType'                   => 'Podvrsta',
				'basePrice'                 => 'Cijena',
				'price'                     => 'Cijena',
				'stock'                     => 'Zaliha',
				'qty'                       => 'Zaliha',
				'quantity'                  => 'Zaliha',
				'freeOnStock'               => 'Zaliha',
				'quantityAvailable'         => 'Zaliha',
				'availability'              => 'Zaliha',
				'warranty'                  => 'Jamstvo',
				'pictureURL'                => 'Slika',
				'pictureURLHighResolution'  => 'Slika (HD)',
				'length'                    => 'Duljina',
				'width'                     => 'Širina',
				'height'                    => 'Visina',
				'mass'                      => 'Masa',
				'serialNumberOut'           => 'Serijski broj',
				'manufacturersName'         => 'Naziv proizvođača',
				'manufacturersPartNumber'   => 'Kataloški broj',
				'manufacturer'              => 'Proizvođač',
				'model'                     => 'Model',
			)
		);
	}

	/**
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function label_also_fields( array $fields ): array {
		return self::apply_labels(
			$fields,
			array(
				'BrojArtikla'  => 'Šifra',
				'EAN_Code'     => 'EAN / GTIN',
				'Proizvodjac'  => 'Brend',
				'Naziv'        => 'Naziv',
				'Opis'         => 'Opis',
				'ListPrice'    => 'Cjenik',
				'NetoPrice'     => 'Cijena',
				'Status'        => 'Zaliha',
				'image'         => 'Slika',
				'StandardImage' => 'Slika (HD)',
				'Description'   => 'Dugi opis',
				'GrossMass'     => 'Težina',
				'PackageLength' => 'Duljina',
				'PackageWidth'  => 'Širina',
				'PackageHeight' => 'Visina',
				'Garantni_rok'  => 'Jamstvo',
			)
		);
	}

	/**
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function label_asbis_fields( array $fields ): array {
		return self::apply_labels(
			$fields,
			array(
				'WIC'          => 'Šifra',
				'NAME'         => 'Naziv',
				'DESCRIPTION'  => 'Kratki opis',
				'VENDOR_NAME'  => 'Brend',
				'AVAIL'        => 'Zaliha',
				'RETAIL_PRICE' => 'Maloprodajna cijena',
				'MY_PRICE'     => 'Cijena',
				'EAN'                => 'EAN / GTIN',
				'SMALL_IMAGE'        => 'Slika',
				'LARGE_IMAGE'        => 'Slika (HD)',
				'Image'              => 'Slika (HD)',
				'MarketingInfo'      => 'Opis',
				'Težina'             => 'Težina',
				'Duljina'            => 'Duljina',
				'Širina'             => 'Širina',
				'Visina'             => 'Visina',
				'WARRANTYTERM'       => 'Jamstvo',
			)
		);
	}

	/**
	 * Product title is DESCRIPTION up to the first comma outside parentheses.
	 */
	public static function asbis_title( string $description ): string {
		$description = trim( $description );

		if ( '' === $description ) {
			return '';
		}

		$length = strlen( $description );
		$depth  = 0;

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $description[ $i ];

			if ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && $depth > 0 ) {
				--$depth;
			} elseif ( ',' === $char && 0 === $depth ) {
				$head = trim( substr( $description, 0, $i ) );

				return '' !== $head ? $head : $description;
			}
		}

		return $description;
	}

	/**
	 * Synthetic NAME row, placed immediately before DESCRIPTION.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 * @return array<int, array<string, mixed>>
	 */
	public static function asbis_with_name_field( array $fields ): array {
		if ( array() === $fields ) {
			return array();
		}

		$sample = '';
		$clean  = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key = (string) ( $field['key'] ?? '' );

			if ( 'NAME' === $key ) {
				continue;
			}

			if ( 'DESCRIPTION' === $key && '' === $sample ) {
				$sample = (string) ( $field['sample'] ?? '' );
			}

			$clean[] = $field;
		}

		$row = array(
			'key'    => 'NAME',
			'label'  => 'Naziv',
			'sample' => self::sample_preview( self::asbis_title( $sample ) ),
		);

		$out    = array();
		$placed = false;

		foreach ( $clean as $field ) {
			if ( ! $placed && 'DESCRIPTION' === (string) ( $field['key'] ?? '' ) ) {
				$out[]  = $row;
				$placed = true;
			}

			$out[] = $field;
		}

		if ( ! $placed ) {
			array_unshift( $out, $row );
		}

		return $out;
	}

	/**
	 * Form defaults for ASBIS. Does not write the saved map.
	 *
	 * @param array<string, array<string, mixed>> $map
	 * @return array<string, array{enabled: bool, woo: string}>
	 */
	public static function asbis_field_overrides( array $map ): array {
		$has  = array() !== $map;
		$desc = is_array( $map['DESCRIPTION'] ?? null ) ? $map['DESCRIPTION'] : null;
		$name = is_array( $map['NAME'] ?? null ) ? $map['NAME'] : null;
		$info = is_array( $map['MarketingInfo'] ?? null ) ? $map['MarketingInfo'] : null;

		$woo_of = static function ( ?array $row ): string {
			if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
				return '';
			}

			return sanitize_key( (string) ( $row['woo'] ?? '' ) );
		};

		$out      = array();
		$name_woo = $woo_of( $name );
		$desc_woo = $woo_of( $desc );

		if ( '' === $name_woo && ( ! $has || null === $name || 'name' === $desc_woo ) ) {
			$out['NAME'] = array(
				'enabled' => true,
				'woo'     => 'name',
			);
		}

		if ( ! $has || 'name' === $desc_woo ) {
			$out['DESCRIPTION'] = array(
				'enabled' => true,
				'woo'     => 'short_description',
			);
		}

		if ( '' === $woo_of( $info ) && ( ! $has || null === $info ) ) {
			$out['MarketingInfo'] = array(
				'enabled' => true,
				'woo'     => 'description',
			);
		}

		return $out;
	}

	public static function next_offset(): int {
		return self::$next_offset;
	}

	public static function slice_failed(): bool {
		return self::$slice_failed;
	}

	/**
	 * Restore a budgeted scan, or clear it when this request is not sliced.
	 *
	 * @param array<string, array<string, mixed>>    $groups
	 * @param array<string, array<string, true>>     $uniques
	 * @return int|\WP_Error Offset, or -1 for a full XMLReader pass.
	 */
	private static function open_slice( string $path, array &$groups, array &$uniques ) {
		if ( ! \ConnectByCode\Support\Http::budgeting() ) {
			self::clear_slice( $path );
			self::reset_cover();

			return -1;
		}

		$saved = self::read_slice( $path );
		$size  = is_file( $path ) ? (int) filesize( $path ) : 0;

		if ( ! is_array( $saved ) ) {
			self::reset_cover();

			return 0;
		}

		$offset = max( 0, (int) ( $saved['offset'] ?? 0 ) );

		if ( $offset > $size ) {
			self::clear_slice( $path );
			self::reset_cover();
			$groups  = array();
			$uniques = array();

			return 0;
		}

		$groups  = is_array( $saved['groups'] ?? null ) ? $saved['groups'] : array();
		$uniques = is_array( $saved['uniques'] ?? null ) ? $saved['uniques'] : array();
		self::import_cover( is_array( $saved['cover'] ?? null ) ? $saved['cover'] : array() );

		return $offset;
	}

	/**
	 * Keep categories found so far when the request budget runs out.
	 *
	 * @param array<string, array<string, mixed>> $groups
	 * @param array<string, array<string, true>>  $uniques
	 * @return array{partial: true}|\WP_Error|null
	 */
	private static function hold_slice( string $path, array $groups, array $uniques ) {
		if ( self::slice_failed() ) {
			self::clear_slice( $path );

			return new \WP_Error(
				'cbc_index_slice',
				__( 'Indeks kataloga nije spremljen. Pokušaj ponovo.', 'connect-by-code' )
			);
		}

		$next = self::next_offset();

		if ( $next < 0 ) {
			self::clear_slice( $path );

			return null;
		}

		$saved = self::read_slice( $path );
		$stall = 0;

		if ( is_array( $saved ) && (int) ( $saved['offset'] ?? -1 ) === $next ) {
			$stall = (int) ( $saved['stall'] ?? 0 ) + 1;
		}

		if ( $stall >= 3 ) {
			self::clear_slice( $path );

			return new \WP_Error(
				'cbc_index_stalled',
				__( 'Indeksiranje kataloga nije napredovalo. Pokušaj ponovo.', 'connect-by-code' )
			);
		}

		self::write_slice(
			$path,
			array(
				'offset'  => $next,
				'stall'   => $stall,
				'groups'  => $groups,
				'uniques' => $uniques,
				'cover'   => self::export_cover(),
			)
		);

		if ( self::slice_failed() ) {
			self::clear_slice( $path );

			return new \WP_Error(
				'cbc_index_slice',
				__( 'Indeks kataloga nije spremljen. Pokušaj ponovo.', 'connect-by-code' )
			);
		}

		return array( 'partial' => true );
	}

	/**
	 * @param array<int, string> $element_names
	 */
	public static function each_map( string $path, array $element_names, callable $callback, int $offset = -1 ): void {
		self::$next_offset  = -1;
		self::$slice_failed = false;

		if ( $offset >= 0 ) {
			self::each_map_slice( $path, $element_names, $callback, $offset );

			return;
		}
		if ( ! is_readable( $path ) ) {
			self::mark_unreadable_feed();
			return;
		}

		self::begin_xml_read();
		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			self::end_xml_read();
			self::mark_unreadable_feed();
			return;
		}

		$want = array();

		foreach ( $element_names as $name ) {
			$want[ strtolower( (string) $name ) ] = true;
		}

		try {
			while ( $reader->read() ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
					continue;
				}

				if ( ! isset( $want[ strtolower( $reader->localName ) ] ) ) {
					continue;
				}

				$outer = $reader->readOuterXml();

				if ( ! is_string( $outer ) || '' === $outer ) {
					continue;
				}

				$map = self::map_from_xml( $outer );

				if ( array() !== $map ) {
					$callback( $map, $outer );
				}
			}
		} finally {
			$reader->close();
			self::end_xml_read();
		}
	}

	/**
	 * Scan from a byte offset and stop when the request budget runs out.
	 *
	 * @param array<int, string> $element_names
	 */
	private static function each_map_slice( string $path, array $element_names, callable $callback, int $offset ): void {
		if ( ! is_readable( $path ) ) {
			self::mark_unreadable_feed();
			self::$slice_failed = true;

			return;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			self::mark_unreadable_feed();
			self::$slice_failed = true;

			return;
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$want = array();

		foreach ( $element_names as $name ) {
			$want[ strtolower( (string) $name ) ] = true;
		}

		$buf  = '';
		$base = $offset;

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 );

			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}

			$buf  .= $chunk;
			$used  = self::consume_elements( $buf, $want, $callback );
			$base += $used;

			if ( \ConnectByCode\Support\Http::over_budget() ) {
				fclose( $handle );
				self::$next_offset = $base;

				return;
			}
		}

		self::consume_elements( $buf, $want, $callback );
		fclose( $handle );
		self::$next_offset = -1;
	}

	/**
	 * @param array<string, true> $want
	 */
	private static function consume_elements( string &$buf, array $want, callable $callback ): int {
		$removed = 0;

		while ( true ) {
			if ( \ConnectByCode\Support\Http::over_budget() && $removed > 0 ) {
				return $removed;
			}

			$open = self::find_wanted_open( $buf, $want );

			if ( null === $open ) {
				$keep = 80;

				if ( strlen( $buf ) > $keep ) {
					$drop     = strlen( $buf ) - $keep;
					$buf      = substr( $buf, $drop );
					$removed += $drop;
				}

				return $removed;
			}

			if ( $open[0] > 0 ) {
				$buf      = substr( $buf, $open[0] );
				$removed += $open[0];
			}

			$end = self::element_end( $buf, $open[1] );

			if ( null === $end ) {
				return $removed;
			}

			$xml = substr( $buf, 0, $end );
			$map = self::map_from_xml( $xml );

			if ( array() !== $map ) {
				$callback( $map, $xml );
			}

			$buf      = substr( $buf, $end );
			$removed += $end;
		}
	}

	/**
	 * @param array<string, true> $want
	 * @return array{0: int, 1: string}|null
	 */
	private static function find_wanted_open( string $buf, array $want ): ?array {
		$len = strlen( $buf );
		$i   = 0;

		while ( $i < $len ) {
			$lt = strpos( $buf, '<', $i );

			if ( false === $lt ) {
				return null;
			}

			if ( $lt + 1 >= $len ) {
				return null;
			}

			$mark = $buf[ $lt + 1 ];

			if ( '/' === $mark || '!' === $mark || '?' === $mark ) {
				$i = $lt + 1;
				continue;
			}

			$j = $lt + 1;

			while ( $j < $len && ( ctype_alnum( $buf[ $j ] ) || '_' === $buf[ $j ] || '-' === $buf[ $j ] || ':' === $buf[ $j ] ) ) {
				++$j;
			}

			if ( $j >= $len ) {
				return null;
			}

			$name  = substr( $buf, $lt + 1, $j - $lt - 1 );
			$local = strtolower( $name );
			$colon = strrpos( $local, ':' );

			if ( false !== $colon ) {
				$local = substr( $local, $colon + 1 );
			}

			$next = $buf[ $j ];

			if ( isset( $want[ $local ] ) && ( '>' === $next || '/' === $next || ctype_space( $next ) ) ) {
				return array( $lt, $name );
			}

			$i = $lt + 1;
		}

		return null;
	}

	private static function element_end( string $buf, string $name ): ?int {
		$len = strlen( $buf );
		$j   = 1 + strlen( $name );

		if ( $j >= $len ) {
			return null;
		}

		$gt = strpos( $buf, '>', $j );

		if ( false === $gt ) {
			return null;
		}

		if ( $gt > 0 && '/' === $buf[ $gt - 1 ] ) {
			return $gt + 1;
		}

		$local = strtolower( $name );
		$colon = strrpos( $local, ':' );

		if ( false !== $colon ) {
			$local = substr( $local, $colon + 1 );
		}

		$depth = 1;
		$pos   = $gt + 1;

		while ( $pos < $len ) {
			if ( 0 === substr_compare( $buf, '<![CDATA[', $pos, 9 ) ) {
				$end = strpos( $buf, ']]>', $pos + 9 );

				if ( false === $end ) {
					return null;
				}

				$pos = $end + 3;
				continue;
			}

			if ( 0 === substr_compare( $buf, '<!--', $pos, 4 ) ) {
				$end = strpos( $buf, '-->', $pos + 4 );

				if ( false === $end ) {
					return null;
				}

				$pos = $end + 3;
				continue;
			}

			if ( '<' !== $buf[ $pos ] ) {
				++$pos;
				continue;
			}

			$is_close = $pos + 1 < $len && '/' === $buf[ $pos + 1 ];
			$start    = $is_close ? $pos + 2 : $pos + 1;
			$k        = $start;

			while ( $k < $len && ( ctype_alnum( $buf[ $k ] ) || '_' === $buf[ $k ] || '-' === $buf[ $k ] || ':' === $buf[ $k ] ) ) {
				++$k;
			}

			if ( $k >= $len ) {
				return null;
			}

			$tag   = strtolower( substr( $buf, $start, $k - $start ) );
			$split = strrpos( $tag, ':' );

			if ( false !== $split ) {
				$tag = substr( $tag, $split + 1 );
			}

			if ( $tag !== $local ) {
				++$pos;
				continue;
			}

			$close_gt = strpos( $buf, '>', $k );

			if ( false === $close_gt ) {
				return null;
			}

			if ( $is_close ) {
				--$depth;

				if ( 0 === $depth ) {
					return $close_gt + 1;
				}
			} elseif ( ! ( $close_gt > $k && '/' === $buf[ $close_gt - 1 ] ) ) {
				++$depth;
			}

			$pos = $close_gt + 1;
		}

		return null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function read_slice( string $path ): ?array {
		$file = $path . '.cbcslice';

		if ( ! is_readable( $file ) ) {
			return null;
		}

		$decoded = json_decode( (string) file_get_contents( $file ), true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function write_slice( string $path, array $state ): void {
		$json = wp_json_encode( $state );

		if ( ! is_string( $json ) ) {
			self::$slice_failed = true;
			self::$next_offset  = -1;

			return;
		}

		file_put_contents( $path . '.cbcslice', $json );
	}

	private static function clear_slice( string $path ): void {
		$file = $path . '.cbcslice';

		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function export_cover(): array {
		return array(
			'first' => self::$cover_first,
			'row'   => self::$cover_row,
			'n'     => self::$cover_n,
			'xml'   => self::$covered_xml,
			'sku'   => self::$covered_sku,
			'spec'  => self::$spec_pairs,
		);
	}

	/**
	 * @param array<string, mixed> $cover
	 */
	private static function import_cover( array $cover ): void {
		self::$cover_first = is_array( $cover['first'] ?? null ) ? $cover['first'] : array();
		self::$cover_row   = is_array( $cover['row'] ?? null ) ? $cover['row'] : array();
		self::$cover_n     = (int) ( $cover['n'] ?? -1 );
		self::$covered_xml = (string) ( $cover['xml'] ?? '' );
		self::$covered_sku = (string) ( $cover['sku'] ?? '' );
		self::$spec_pairs  = is_array( $cover['spec'] ?? null ) ? $cover['spec'] : array();
	}

	/**
	 * @return array<string, string>
	 */
	private static function map_from_xml( string $xml ): array {
		$xml = preg_replace( '/\sxmlns(?::\w+)?="[^"]*"/i', '', $xml ) ?? $xml;

		libxml_use_internal_errors( true );
		$sx = simplexml_load_string( $xml );
		libxml_clear_errors();

		if ( false === $sx ) {
			return array();
		}

		$map = array();

		foreach ( $sx->attributes() as $name => $value ) {
			$map[ (string) $name ] = trim( (string) $value );
		}

		foreach ( $sx->children() as $child ) {
			$name  = $child->getName();
			$value = trim( (string) $child );

			if ( '' === $name ) {
				continue;
			}

			if ( ! isset( $map[ $name ] ) || '' === $map[ $name ] ) {
				$map[ $name ] = $value;
			}
		}

		return $map;
	}

	/**
	 * @param array<string, string> $row
	 * @param array<string, array<string, mixed>> $groups
	 */
	private static function also_category( array $row, array &$groups ): void {
		$l1 = trim( (string) ( $row['WEB_NadGrupa'] ?? $row['group'] ?? '' ) );
		$l2 = trim( (string) ( $row['WEB_Grupa'] ?? $row['subGroup'] ?? '' ) );
		$l3 = trim( (string) ( $row['WEB_Podgrupa'] ?? '' ) );

		if ( '' === $l1 && '' === $l2 ) {
			return;
		}

		if ( '' !== $l1 ) {
			$id = 'group:' . $l1;

			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = array(
					'id'     => $id,
					'code'   => $l1,
					'label'  => $l1,
					'parent' => '',
					'count'  => 0,
				);
			}

			++$groups[ $id ]['count'];
		}

		if ( '' !== $l2 ) {
			$code = ( '' !== $l1 && '' !== $l2 ) ? $l1 . '|' . $l2 : ( '' !== $l2 ? $l2 : $l1 );
			$id   = 'type:' . $code;

			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = array(
					'id'     => $id,
					'code'   => $code,
					'label'  => $l2,
					'parent' => '' !== $l1 ? 'group:' . $l1 : '',
					'count'  => 0,
				);
			}

			++$groups[ $id ]['count'];
		}

		if ( '' !== $l3 ) {
			$code = implode( '|', array_filter( array( $l1, $l2, $l3 ) ) );
			$id   = 'sub:' . $code;

			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = array(
					'id'     => $id,
					'code'   => $code,
					'label'  => $l3,
					'parent' => '' !== $l2 ? 'type:' . ( ( '' !== $l1 && '' !== $l2 ) ? $l1 . '|' . $l2 : $l2 ) : ( '' !== $l1 ? 'group:' . $l1 : '' ),
					'count'  => 0,
				);
			}

			++$groups[ $id ]['count'];
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function microline_types( string $xml ): array {
		$sx = self::simple_xml( $xml );

		if ( ! $sx ) {
			return array();
		}

		$items = array();

		foreach ( $sx->xpath( '//type' ) ?: array() as $type ) {
			$code  = trim( (string) $type->key );
			$label = trim( (string) $type->description );

			if ( '' === $code ) {
				continue;
			}

			$items[] = array(
				'id'     => 'type:' . $code,
				'code'   => $code,
				'label'  => '' !== $label ? $label : $code,
				'parent' => '',
			);
		}

		return self::sort_categories( $items );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function microline_subtypes( string $xml ): array {
		$sx = self::simple_xml( $xml );

		if ( ! $sx ) {
			return array();
		}

		$items = array();

		foreach ( $sx->xpath( '//subType' ) ?: array() as $subtype ) {
			$code  = trim( (string) $subtype->id );
			$label = trim( (string) $subtype->description );
			$only  = trim( (string) $subtype->description['onlyFor'] );

			if ( '' === $code || '' === $only ) {
				continue;
			}

			$items[] = array(
				'id'     => 'sub:' . $code,
				'code'   => $code,
				'label'  => '' !== $label ? $label : $code,
				'parent' => 'type:' . $only,
			);
		}

		return $items;
	}

	private static function simple_xml( string $xml ): ?\SimpleXMLElement {
		$xml = preg_replace( '/\sxmlns(?::\w+)?="[^"]*"/i', '', $xml ) ?? $xml;

		libxml_use_internal_errors( true );
		$sx = simplexml_load_string( $xml );
		libxml_clear_errors();

		return false === $sx ? null : $sx;
	}

	/**
	 * @param array<string, string> $row
	 * @param array<int, string>    $keys
	 */
	private static function first( array $row, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				return trim( (string) $row[ $key ] );
			}
		}

		return '';
	}

	/**
	 * @param callable(array<string, string>): (bool|null|void) $callback Return false to stop.
	 */
	public static function tsv_each( string $path, callable $callback ): void {
		if ( ! is_file( $path ) ) {
			return;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return;
		}

		$header = fgetcsv( $handle, 0, "\t" );

		if ( ! is_array( $header ) || array() === $header ) {
			fclose( $handle );

			return;
		}

		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] ) ?? (string) $header[0];
		$count     = count( $header );

		while ( ( $cols = fgetcsv( $handle, 0, "\t" ) ) !== false ) {
			if ( ! is_array( $cols ) || array() === $cols ) {
				continue;
			}

			if ( count( $cols ) < $count ) {
				$cols = array_pad( $cols, $count, '' );
			}

			$row = array();

			foreach ( $header as $i => $name ) {
				$row[ (string) $name ] = isset( $cols[ $i ] ) ? (string) $cols[ $i ] : '';
			}

			if ( false === $callback( $row ) ) {
				break;
			}
		}

		fclose( $handle );
	}

	/**
	 * Stream ASBIS <Product> nodes without loading AttrList/MarketingInfo as empty leaves.
	 *
	 * @param callable(array<string, string>): (bool|null|void) $callback
	 */
	public static function each_product_node( string $path, callable $callback ): void {
		if ( ! is_readable( $path ) ) {
			return;
		}

		self::begin_xml_read();
		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			self::end_xml_read();
			return;
		}

		try {
			while ( $reader->read() ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType || 'Product' !== $reader->localName ) {
					continue;
				}

				$outer = $reader->readOuterXml();

				if ( ! is_string( $outer ) || '' === $outer ) {
					continue;
				}

				$row = self::asbis_product_map( $outer );

				if ( array() === $row ) {
					continue;
				}

				if ( false === $callback( $row, $outer ) ) {
					break;
				}
			}
		} finally {
			$reader->close();
			self::end_xml_read();
		}
	}

	/**
	 * @return array<string, string>
	 */
	private static function asbis_product_map( string $xml ): array {
		$xml = preg_replace( '/\sxmlns(?::\w+)?="[^"]*"/i', '', $xml ) ?? $xml;

		libxml_use_internal_errors( true );
		$sx = simplexml_load_string( $xml );
		libxml_clear_errors();

		if ( false === $sx ) {
			return array();
		}

		$row = array();

		foreach ( $sx->children() as $child ) {
			$name = $child->getName();

			if ( in_array( $name, array( 'AttrList', 'MarketingInfo', 'Images' ), true ) ) {
				continue;
			}

			$value = trim( (string) $child );

			if ( '' !== $name && ( ! isset( $row[ $name ] ) || '' === $row[ $name ] ) ) {
				$row[ $name ] = $value;
			}
		}

		$gallery = array();

		foreach ( $sx->Images->Image ?? array() as $image ) {
			$url = trim( (string) $image );

			if ( '' !== $url ) {
				$gallery[] = $url;
			}
		}

		if ( array() !== $gallery ) {
			$row['_gallery'] = implode( "\n", array_values( array_unique( $gallery ) ) );

			if ( empty( $row['Image'] ) ) {
				$row['Image'] = $gallery[0];
			}
		}

		$marketing = array();

		foreach ( $sx->MarketingInfo->element ?? array() as $element ) {
			$text = trim( wp_strip_all_tags( html_entity_decode( (string) $element, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );

			if ( '' !== $text ) {
				$marketing[] = $text;
			}
		}

		if ( array() !== $marketing ) {
			$row['MarketingInfo'] = implode( "\n\n", $marketing );
		}

		$specs = array();

		foreach ( $sx->AttrList->element ?? array() as $element ) {
			$attr = $element->attributes();
			$name = trim( (string) ( $attr['Name'] ?? '' ) );
			$val  = trim( html_entity_decode( (string) ( $attr['Value'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$val  = trim( wp_strip_all_tags( $val ) );

			if ( '' === $name || '' === $val ) {
				continue;
			}

			$mapped = self::asbis_attr_key( $name );

			if ( '' !== $mapped && empty( $row[ $mapped ] ) ) {
				$row[ $mapped ] = $val;
			}

			if ( ! self::spec_name_excluded( $name ) ) {
				$specs[] = array(
					'name'  => $name,
					'value' => $val,
				);
			}
		}

		if ( array() !== $specs ) {
			$row['_specs'] = (string) wp_json_encode( self::clean_spec_pairs( $specs ) );
		}

		return $row;
	}

	private static function asbis_attr_key( string $name ): string {
		$norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );

		if ( in_array( $norm, array( 'težina', 'tezina', 'neto težina (kg)', 'neto tezina (kg)', 'bruto težina (kg)', 'bruto tezina (kg)', 'weight' ), true ) ) {
			return 'Težina';
		}

		if ( in_array( $norm, array( 'dužina (mm)', 'duzina (mm)', 'duljina', 'length' ), true ) ) {
			return 'Duljina';
		}

		if ( in_array( $norm, array( 'širina (mm)', 'sirina (mm)', 'širina', 'sirina', 'width' ), true ) ) {
			return 'Širina';
		}

		if ( in_array( $norm, array( 'visina (mm)', 'visina', 'height' ), true ) ) {
			return 'Visina';
		}

		return '';
	}

	/**
	 * @param array<string, string> $row
	 * @return array<string, string>
	 */
	private static function also_cnet_pick( array $row ): array {
		$pick = array();
		$want = array(
			'GrossMass',
			'PackageLength',
			'PackageWidth',
			'PackageHeight',
			'Description',
			'StandardImage',
			'DatasheetUrl',
		);

		foreach ( $want as $key ) {
			$value = trim( (string) ( $row[ $key ] ?? '' ) );

			if ( '' !== $value ) {
				$pick[ $key ] = $value;
			}
		}

		foreach ( $row as $key => $value ) {
			$value = trim( (string) $value );

			if ( '' === $value || isset( $pick[ $key ] ) ) {
				continue;
			}

			if ( false !== stripos( (string) $key, 'image' ) ) {
				$pick[ (string) $key ] = $value;
			}
		}

		return $pick;
	}

	/**
	 * Compact CNET columns used when joining the catalog XML.
	 *
	 * @param array<string, string> $row
	 * @return array<string, string>
	 */
	public static function also_cnet_compact( array $row ): array {
		return self::also_cnet_pick( $row );
	}

	/**
	 * First non-empty cell from a feed row.
	 *
	 * @param array<string, string> $row
	 * @param array<int, string>    $keys
	 */
	public static function cell( array $row, array $keys ): string {
		return self::first( $row, $keys );
	}

	public static function msan_spec_value( string $raw ): string {
		$clean = preg_replace( '/\s+xmlns(?::\w+)?="[^"]*"/', '', $raw );

		if ( ! is_string( $clean ) || '' === $clean ) {
			return trim( wp_strip_all_tags( $raw ) );
		}

		libxml_use_internal_errors( true );
		$sx = simplexml_load_string( $clean );
		libxml_clear_errors();

		if ( ! $sx instanceof \SimpleXMLElement ) {
			return trim( wp_strip_all_tags( $raw ) );
		}

		$parts = array();

		foreach ( $sx->Value as $value ) {
			$text = trim( (string) $value );

			if ( '' !== $text ) {
				$parts[] = $text;
			}
		}

		return array() !== $parts ? implode( ', ', $parts ) : trim( wp_strip_all_tags( $raw ) );
	}

	/**
	 * Category-tree keys belong on the Kategorije tab, not Mapiranje polja.
	 *
	 * @param array<int, array<string, string>> $fields
	 * @return array<int, array<string, string>>
	 */
	public static function drop_category_fields( array $fields ): array {
		$out = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$key = (string) ( $field['key'] ?? '' );

			if ( self::is_category_key( $key ) || self::is_image_key( $key ) ) {
				continue;
			}

			$out[] = $field;
		}

		return $out;
	}

	/**
	 * Photo columns are read straight from the feed. They are not mapping rows.
	 */
	public static function is_image_key( string $key ): bool {
		$key = strtolower( trim( $key ) );

		if ( '' === $key ) {
			return false;
		}

		foreach ( array( 'image', 'picture', 'photo', 'foto' ) as $needle ) {
			if ( false !== strpos( $key, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	public static function is_category_key( string $key ): bool {
		$key = strtolower( trim( $key ) );

		if ( '' === $key ) {
			return false;
		}

		static $keys = null;

		if ( null === $keys ) {
			$keys = array_fill_keys(
				array_map(
					'strtolower',
					array(
						'WEB_NadGrupa',
						'WEB_Grupa',
						'WEB_Podgrupa',
						'group',
						'subGroup',
						'GROUP_ID',
						'GROUP_NAME',
						'type',
						'subType',
						'itemType',
						'itemTypeKey',
						'itemSubType',
						'subGroupKey',
						'CategoryId',
						'CategoryID',
						'CategoryName',
						'ProductType',
						'ProductTypeId',
						'B2CCategoryId',
						'ParentCategoryId',
						'ParentCategoryID',
					)
				),
				true
			);
		}

		return isset( $keys[ $key ] );
	}

	public static function reset_cover(): void {
		self::$cover_first = array();
		self::$cover_row   = array();
		self::$cover_n     = -1;
		self::$covered_xml = '';
		self::$covered_sku = '';
		self::$spec_pairs  = array();
	}

	public static function covered_xml(): string {
		return self::$covered_xml;
	}

	public static function covered_sku(): string {
		return self::$covered_sku;
	}

	/**
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function spec_pairs(): array {
		return self::$spec_pairs;
	}

	/**
	 * @param array<string, string> $row
	 */
	public static function note_cover( array $row, string $xml = '' ): void {
		$filled = 0;

		foreach ( $row as $key => $value ) {
			$key = (string) $key;

			if ( '' === $key || str_starts_with( $key, '_' ) || str_starts_with( $key, '@' ) || self::is_category_key( $key ) ) {
				continue;
			}

			$value = trim( (string) $value );

			if ( '' === $value ) {
				continue;
			}

			++$filled;

			if ( ! isset( self::$cover_first[ $key ] ) ) {
				self::$cover_first[ $key ] = $value;
			}
		}

		if ( $filled > self::$cover_n ) {
			self::$cover_n   = $filled;
			self::$cover_row = $row;

			if ( '' !== $xml ) {
				self::$covered_xml = $xml;
			}

			$sku = self::cell( $row, array( 'WIC', 'ProductCode', 'key', 'itemKey', 'itemkey', 'BrojArtikla', 'ProductID' ) );

			if ( '' !== $sku ) {
				self::$covered_sku = $sku;
			}
		}
	}

	/**
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 */
	public static function note_spec_pairs( array $pairs ): void {
		$clean = self::clean_spec_pairs( $pairs );

		if ( count( $clean ) > count( self::$spec_pairs ) ) {
			self::$spec_pairs = $clean;
		}
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private static function fields_from_cover(): array {
		$ordered = array();

		foreach ( self::$cover_row as $key => $value ) {
			$key = (string) $key;

			if ( ! isset( self::$cover_first[ $key ] ) ) {
				continue;
			}

			$own             = trim( (string) $value );
			$ordered[ $key ] = '' !== $own ? $own : self::$cover_first[ $key ];
		}

		foreach ( self::$cover_first as $key => $value ) {
			if ( ! isset( $ordered[ $key ] ) ) {
				$ordered[ $key ] = $value;
			}
		}

		return self::fields_from_map( $ordered, 200 );
	}

	/**
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 * @return array<string, string>
	 */
	public static function spec_field_row( array $pairs ): array {
		$pairs = self::clean_spec_pairs( $pairs );
		$bits  = array();

		foreach ( $pairs as $pair ) {
			if ( count( $bits ) >= 3 ) {
				break;
			}

			$bits[] = $pair['name'] . ': ' . $pair['value'];
		}

		$sample = implode( ' · ', $bits );
		$more   = count( $pairs ) - count( $bits );

		if ( '' !== $sample && $more > 0 ) {
			$sample .= ' (+' . $more . ')';
		}

		return array(
			'key'    => 'Specifikacije',
			'label'  => 'Specifikacije',
			'sample' => $sample,
		);
	}

	/**
	 * @param array<int, array<string, string>>                 $fields
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 * @return array<int, array<string, string>>
	 */
	public static function insert_spec_field( array $fields, array $pairs ): array {
		$row    = self::spec_field_row( $pairs );
		$before = array( 'MarketingInfo', 'DESCRIPTION', 'Description', 'Opis', 'TechnicalDescription', 'MarketingDescription', 'description' );
		$out    = array();
		$placed = false;

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || 'Specifikacije' === (string) ( $field['key'] ?? '' ) ) {
				continue;
			}

			if ( ! $placed && in_array( (string) ( $field['key'] ?? '' ), $before, true ) ) {
				$out[]  = $row;
				$placed = true;
			}

			$out[] = $field;
		}

		if ( ! $placed ) {
			$out[] = $row;
		}

		return $out;
	}

	public static function spec_name_excluded( string $name ): bool {
		if ( '' !== self::asbis_attr_key( $name ) ) {
			return true;
		}

		$norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $name ), 'UTF-8' ) : strtolower( trim( $name ) );
		$bare = preg_replace( '/\s*\([^)]*\)\s*/', '', $norm );
		$bare = trim( is_string( $bare ) ? $bare : $norm );

		if ( in_array( $bare, array( 'dimensions', 'dimension', 'dimenzije' ), true ) ) {
			return true;
		}

		return in_array(
			$norm,
			array(
				'ean',
				'gtin',
				'ean13',
				'ean/gtin',
				'barcode',
				'barkod',
				'manufacturer',
				'manufacturer part no',
				'manufacturer part number',
				'proizvođač',
				'proizvodac',
				'proizvođačev broj',
				'proizvodacev broj',
				'product description',
				'marketing description',
				'težina',
				'tezina',
				'weight',
				'mass',
				'masa',
				'duljina',
				'dužina',
				'duzina',
				'širina',
				'sirina',
				'visina',
				'depth',
				'dubina',
				'length',
				'width',
				'height',
			),
			true
		);
	}

	/**
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function clean_spec_pairs( array $pairs ): array {
		$out  = array();
		$seen = array();

		foreach ( $pairs as $pair ) {
			if ( ! is_array( $pair ) ) {
				continue;
			}

			$name  = self::plain_spec_text( (string) ( $pair['name'] ?? '' ) );
			$value = self::plain_spec_text( (string) ( $pair['value'] ?? '' ) );

			if ( '' === $name || '' === $value || self::spec_name_excluded( $name ) ) {
				continue;
			}

			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$out[]        = array(
				'name'  => $name,
				'value' => $value,
			);
		}

		return $out;
	}

	private static function plain_spec_text( string $html ): string {
		$text = preg_replace( '/<!\[CDATA\[(.*?)\]\]>/s', '$1', $html );
		$text = is_string( $text ) ? $text : $html;
		$text = preg_replace( '/<br\s*\/?>/i', ' ', $text );
		$text = is_string( $text ) ? $text : $html;
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xc2\xa0", ' ', $text );
		$text = preg_replace( '/\s+/u', ' ', $text );

		return trim( is_string( $text ) ? $text : '' );
	}

	/**
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function pairs_from_json( string $json ): array {
		$json = trim( $json );

		if ( '' === $json ) {
			return array();
		}

		$decoded = json_decode( $json, true );

		return is_array( $decoded ) ? self::clean_spec_pairs( $decoded ) : array();
	}

	/**
	 * Microline itemData description/property rows.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function microline_property_pairs( string $xml ): array {
		$xml = html_entity_decode( $xml, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$out = array();

		if ( ! preg_match_all( '#<property\b[^>]*>\s*<name>(.*?)</name>\s*<value>(.*?)</value>\s*</property>#si', $xml, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		foreach ( $matches as $match ) {
			$out[] = array(
				'name'  => (string) ( $match[1] ?? '' ),
				'value' => (string) ( $match[2] ?? '' ),
			);
		}

		return self::clean_spec_pairs( $out );
	}

	/**
	 * @param array<string, string> $map
	 * @return array<int, array<string, string>>
	 */
	private static function fields_from_map( array $map, int $limit = 40 ): array {
		$fields = array();
		$limit  = max( 1, $limit );

		foreach ( $map as $key => $value ) {
			$key = (string) $key;

			if ( '' === $key || 0 === strcasecmp( $key, 'xmlns' ) || str_starts_with( $key, '@' ) || str_starts_with( $key, '_' ) ) {
				continue;
			}

			if ( strlen( $key ) > 80 || self::is_category_key( $key ) ) {
				continue;
			}

			$fields[] = array(
				'key'    => $key,
				'label'  => $key,
				'sample' => self::sample_preview( (string) $value ),
			);

			if ( count( $fields ) >= $limit ) {
				break;
			}
		}

		return $fields;
	}

	private static function sample_preview( string $value ): string {
		$value = trim( wp_strip_all_tags( $value ) );

		if ( strlen( $value ) > 80 ) {
			return substr( $value, 0, 77 ) . '…';
		}

		return $value;
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	private static function sort_categories( array $items ): array {
		usort(
			$items,
			static function ( $a, $b ) {
				return strcasecmp( (string) ( $a['label'] ?? '' ), (string) ( $b['label'] ?? '' ) );
			}
		);

		return $items;
	}

	/**
	 * Preorder DFS: roots then children, siblings by label. Sets depth (0 = root).
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	public static function tree_order( array $items ): array {
		return self::sort_tree( $items );
	}

	/**
	 * Preorder DFS: roots then children, siblings by label. Sets depth (0 = root).
	 *
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	private static function sort_tree( array $items ): array {
		$by_id    = array();
		$children = array();

		foreach ( $items as $item ) {
			$id = (string) ( $item['id'] ?? '' );

			if ( '' === $id ) {
				continue;
			}

			$by_id[ $id ] = $item;
		}

		foreach ( $by_id as $id => $item ) {
			$parent = (string) ( $item['parent'] ?? '' );

			if ( '' === $parent || ! isset( $by_id[ $parent ] ) ) {
				$children[''][] = $id;
			} else {
				$children[ $parent ][] = $id;
			}
		}

		$out  = array();
		$walk = static function ( string $parent_id, int $depth ) use ( &$walk, &$by_id, &$children, &$out ): void {
			$ids = $children[ $parent_id ] ?? array();

			usort(
				$ids,
				static function ( $a, $b ) use ( &$by_id ) {
					return strcasecmp(
						(string) ( $by_id[ $a ]['label'] ?? '' ),
						(string) ( $by_id[ $b ]['label'] ?? '' )
					);
				}
			);

			foreach ( $ids as $id ) {
				$item            = $by_id[ $id ];
				$item['depth']   = $depth;
				$out[]           = $item;
				$walk( $id, $depth + 1 );
			}
		};

		$walk( '', 0 );

		return $out;
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private static function msan_default_fields(): array {
		return self::named_fields(
			array(
				'ProductCode'         => 'Šifra',
				'ProductName'         => 'Naziv',
				'ProductPartnerPrice' => 'Nabavna cijena',
				'ProductAvailability' => 'Zaliha',
				'Brand'               => 'Brend',
				'BarcodeValue'        => 'Barkod',
				'ProductImageUrl'     => 'Slika',
				'ProductType'         => 'Kategorija',
			)
		);
	}

	/**
	 * @return array<int, array<string, string>>
	 */
	private static function microline_default_fields(): array {
		return self::named_fields(
			array(
				'itemKey'      => 'Šifra',
				'name'         => 'Naziv',
				'manufacturer' => 'Proizvođač',
				'model'        => 'Model',
				'ean'          => 'EAN',
				'price'        => 'Cijena',
				'stock'        => 'Zaliha',
			)
		);
	}

	/**
	 * @param array<string, string> $named
	 * @return array<int, array<string, string>>
	 */
	private static function named_fields( array $named ): array {
		$fields = array();

		foreach ( $named as $key => $label ) {
			$fields[] = array(
				'key'    => $key,
				'label'  => $label,
				'sample' => '',
			);
		}

		return $fields;
	}
}
