<?php
/**
 * Stream a cached catalog XML into categories + sample field names.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Catalog;

defined( 'ABSPATH' ) || exit;

class Indexer {

	/**
	 * ALSO receiveXML_API — unique WEB_* tree + first product fields.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}
	 */
	public static function also( string $path ): array {
		$groups  = array();
		$sample  = array();
		$uniques = array();

		self::each_map(
			$path,
			array( 'viewCustomerDiscount' ),
			static function ( array $row ) use ( &$groups, &$sample, &$uniques ): void {
				if ( array() === $sample ) {
					$sample = $row;
				}

				self::collect_uniques( $uniques, $row );
				self::also_category( $row, $groups );
			}
		);

		$kinds = self::field_kinds_from_uniques( $uniques );

		return array(
			'categories'    => self::sort_tree( array_values( $groups ) ),
			'sample_fields' => self::label_also_fields( self::fields_from_map( $sample ) ),
			'field_uniques' => self::compact_uniques( $uniques, $kinds ),
			'field_kinds'   => $kinds,
		);
	}

	/**
	 * ASBIS PriceAvail.xml — unique GROUP_ID/NAME + first PRICE fields.
	 *
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>}
	 */
	public static function asbis( string $path ): array {
		$groups  = array();
		$sample  = array();
		$uniques = array();

		self::each_map(
			$path,
			array( 'PRICE' ),
			static function ( array $row ) use ( &$groups, &$sample, &$uniques ): void {
				if ( array() === $sample ) {
					$sample = $row;
				}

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
			}
		);

		if ( ! empty( $sample['SMALL_IMAGE'] ) ) {
			$large = self::asbis_larger_image( (string) $sample['SMALL_IMAGE'] );

			if ( '' !== $large && $large !== (string) $sample['SMALL_IMAGE'] ) {
				$sample['LARGE_IMAGE'] = $large;
			}
		}

		$kinds = self::field_kinds_from_uniques( $uniques );

		return array(
			'categories'    => self::sort_categories( array_values( $groups ) ),
			'sample_fields' => self::label_asbis_fields( self::fields_from_map( $sample ) ),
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
	 * First GetProductsList row that is a product, not a category/pmap pair.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function msan_sample_fields( string $path ): array {
		$sample = array();

		self::each_map(
			$path,
			array( 'Table', 'Product', 'Table1' ),
			static function ( array $row ) use ( &$sample ): void {
				if ( array() !== $sample || ! self::msan_row_is_product( $row ) ) {
					return;
				}

				$sample = $row;
			}
		);

		return self::label_msan_fields( self::fields_from_map( $sample ) );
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
	public static function also_cnet_fields( string $path, string $product_id = '' ): array {
		$match = array();
		$first = array();

		self::tsv_each(
			$path,
			static function ( array $row ) use ( $product_id, &$match, &$first ) {
				if ( array() === $first && self::also_cnet_has_content( $row ) ) {
					$first = $row;
				}

				if ( '' === $product_id ) {
					return array() !== $first ? false : null;
				}

				$id = trim( (string) ( $row['ProductID'] ?? $row['ProductId'] ?? '' ) );

				if ( $id === $product_id ) {
					$match = $row;

					return false;
				}

				return null;
			}
		);

		$row = array() !== $match ? $match : $first;

		return self::label_also_fields( self::fields_from_map( self::also_cnet_pick( $row ) ) );
	}

	/**
	 * ASBIS ProductList.xml — HD image, longer description, weight/dims from AttrList.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function asbis_content_fields( string $path, string $wic = '' ): array {
		$match = array();
		$first = array();

		self::each_product_node(
			$path,
			static function ( array $row ) use ( $wic, &$match, &$first ) {
				if ( array() === $first && '' !== trim( (string) ( $row['Image'] ?? $row['ProductDescription'] ?? '' ) ) ) {
					$first = $row;
				}

				$code = trim( (string) ( $row['ProductCode'] ?? $row['WIC'] ?? '' ) );

				if ( '' !== $wic && $code === $wic ) {
					$match = $row;

					return false;
				}

				return array() !== $first && '' === $wic ? false : null;
			}
		);

		$row = array() !== $match ? $match : $first;

		return self::label_asbis_fields( self::fields_from_map( $row ) );
	}

	/**
	 * Turn a 60px IT4Profit thumb into the largest published size.
	 */
	public static function asbis_larger_image( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$out = preg_replace( '#/resize/60x60x#i', '/resize/900x900x', $url );
		$out = is_string( $out ) ? $out : $url;
		$out = preg_replace( '/([?&])RESIZE=60x60x?/i', '$1RESIZE=900x900x', $out );

		return is_string( $out ) ? $out : $url;
	}

	/**
	 * GetProductsSpecification rows for one SKU — name/value attributes.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function msan_spec_fields( string $path ): array {
		$map   = array();
		$lines = array();

		self::each_map(
			$path,
			array( 'Table', 'Product', 'Table1' ),
			static function ( array $row ) use ( &$map, &$lines ): void {
				$name = trim( (string) ( $row['SpecificationItemName'] ?? $row['Name'] ?? '' ) );
				$val  = trim( (string) ( $row['SpecificationItemValues'] ?? $row['Value'] ?? '' ) );

				if ( '' === $name ) {
					return;
				}

				if ( '' !== $val && str_starts_with( $val, '<' ) ) {
					$val = self::msan_spec_value( $val );
				}

				if ( '' === $val ) {
					return;
				}

				if ( ! isset( $map[ $name ] ) ) {
					$map[ $name ] = $val;
					$lines[]      = $name . ': ' . $val;
				}
			}
		);

		$out = array();

		if ( array() !== $lines ) {
			$out['specifications'] = implode( "\n", $lines );
		}

		foreach ( $map as $name => $value ) {
			$out[ $name ] = $value;
		}

		return self::label_msan_fields( self::fields_from_map( $out, 80 ) );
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

		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			return '';
		}

		$xml = '';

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

		$reader->close();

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
	private static function msan_row_is_product( array $row ): bool {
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
			'sample_fields' => self::label_microline_fields( $fields ),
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

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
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

		$reader->close();

		return $xml;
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

		$xml = self::first_element_xml( $path );

		if ( '' === $xml ) {
			return array();
		}

		return self::fields_from_map( self::map_from_xml( $xml ) );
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
				'DESCRIPTION'  => 'Naziv',
				'VENDOR_NAME'  => 'Brend',
				'AVAIL'        => 'Zaliha',
				'RETAIL_PRICE' => 'Maloprodajna cijena',
				'MY_PRICE'     => 'Cijena',
				'EAN'                => 'EAN / GTIN',
				'SMALL_IMAGE'        => 'Slika',
				'LARGE_IMAGE'        => 'Slika (HD)',
				'Image'              => 'Slika (HD)',
				'ProductDescription' => 'Opis',
				'MarketingInfo'      => 'Dugi opis',
				'Težina'             => 'Težina',
				'Duljina'            => 'Duljina',
				'Širina'             => 'Širina',
				'Visina'             => 'Visina',
				'WARRANTYTERM'       => 'Jamstvo',
			)
		);
	}

	/**
	 * @param array<int, string> $element_names
	 */
	public static function each_map( string $path, array $element_names, callable $callback ): void {
		if ( ! is_readable( $path ) ) {
			return;
		}

		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			return;
		}

		$want = array();

		foreach ( $element_names as $name ) {
			$want[ strtolower( (string) $name ) ] = true;
		}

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
				$callback( $map );
			}
		}

		$reader->close();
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

		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			return;
		}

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

			if ( false === $callback( $row ) ) {
				break;
			}
		}

		$reader->close();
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
	 */
	private static function also_cnet_has_content( array $row ): bool {
		foreach ( array( 'GrossMass', 'PackageLength', 'StandardImage', 'Description' ) as $key ) {
			if ( '' !== trim( (string) ( $row[ $key ] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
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
	 * @param array<string, string> $map
	 * @return array<int, array<string, string>>
	 */
	private static function fields_from_map( array $map, int $limit = 40 ): array {
		$fields = array();
		$limit  = max( 1, $limit );

		foreach ( $map as $key => $value ) {
			$key = (string) $key;

			if ( '' === $key || 0 === strcasecmp( $key, 'xmlns' ) || str_starts_with( $key, '@' ) ) {
				continue;
			}

			if ( strlen( $key ) > 80 ) {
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
