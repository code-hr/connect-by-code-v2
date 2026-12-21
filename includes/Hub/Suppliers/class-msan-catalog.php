<?php
/**
 * MSAN catalog: six lists joined by ProductCode.
 * Access limits: "Dozvole i ograničenja" in the MSAN B2B specification v1.90.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Gtin;
use ConnectByCode\Hub\Catalog\Images;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Hub\Catalog\Spec_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Xml;

defined( 'ABSPATH' ) || exit;

class Msan_Catalog implements Catalog_Source {

	/**
	 * Endpoint => query, seconds between calls, timeout.
	 * Lists, prices and availability: once per 10 min. Specifications: once per hour.
	 * Categories and barcodes have no limit; the hub still asks for them at most every 10 min.
	 *
	 * @var array<string, array{0: array<string, int>, 1: int, 2: int}>
	 */
	private const LISTS = array(
		'GetCategoriesList'        => array( array( 'CategoryTypeID' => 1 ), 600, 180 ),
		'GetProductsCategory'      => array( array( 'CategoryTypeID' => 1 ), 600, 300 ),
		'GetProductsList'          => array( array(), 600, 900 ),
		'GetProductsPriceList'     => array( array(), 600, 600 ),
		'GetProductsBarcodes'      => array( array(), 600, 300 ),
		'GetProductsSpecification' => array( array(), 3600, 1800 ),
	);

	/** Seconds on top of a limit, for clock differences with MSAN. */
	private const MARGIN = 20;

	/**
	 * Seconds between two calls of a list, with the margin.
	 */
	public static function every( string $endpoint ): int {
		return self::LISTS[ $endpoint ][1] + self::MARGIN;
	}

	private const REPORT_EVERY = 500;

	private const IMAGE_TIMEOUT = 30;

	private Msan $msan;

	public function __construct() {
		$this->msan = new Msan();
	}

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$stage( 'categories', 3, 'Preuzimam kategorije…' );
		$categories_file = $this->fetch( $connection, $credentials, 'GetCategoriesList' );

		$stage( 'placement', 8, 'Preuzimam raspored artikala po kategorijama…' );
		$placement_file = $this->fetch( $connection, $credentials, 'GetProductsCategory' );

		$stage( 'products', 14, 'Preuzimam katalog artikala…' );
		$products_file = $this->fetch( $connection, $credentials, 'GetProductsList' );

		$stage( 'prices', 35, 'Preuzimam cjenik…' );
		$prices_file = $this->fetch( $connection, $credentials, 'GetProductsPriceList' );

		$stage( 'barcodes', 45, 'Preuzimam barkodove…' );
		$barcodes_file = $this->fetch( $connection, $credentials, 'GetProductsBarcodes' );

		$stage( 'reading', 50, 'Čitam cjenik, kategorije i barkodove…' );

		$seen_at = Run::seen_at( $connection );

		// The side files whole, as the hub read them; a later slice of the refresh takes the result as it is.
		[ $categories, $placement, $prices, $barcodes, $total ] = Run::memo(
			$connection,
			'msan-refresh',
			array( $categories_file, $placement_file, $prices_file, $barcodes_file, $products_file ),
			static fn (): array => array(
				self::categories( $categories_file ),
				self::pairs( $placement_file, 'CategoryID' ),
				self::prices( $prices_file ),
				self::barcodes( $barcodes_file ),
				Xml::count( $products_file, 'Table' ),
			)
		);

		$writer = new Product_Writer( $connection, $seen_at );
		$done   = 0;

		Run::keep( 'done', $done );

		$stage( 'saving', 55, sprintf( 'Spremam artikle… 0 od %s', self::number_text( $total ) ) );

		Xml::each(
			$products_file,
			'Table',
			static function ( \DOMElement $row ) use ( $writer, $placement, $prices, $barcodes, $stage, $total, &$done ): void {
				$fields = Xml::fields( $row );
				$sku    = $fields['ProductCode'] ?? '';

				if ( '' === $sku ) {
					return;
				}

				$writer->add( self::product( $fields, $placement[ $sku ] ?? '', $prices[ $sku ] ?? array(), $barcodes[ $sku ] ?? array(), $row ) );

				if ( 0 === ++$done % self::REPORT_EVERY ) {
					$stage( 'saving', 55 + (int) ( 40 * $done / max( 1, $total ) ), sprintf( 'Spremam artikle… %s od %s', self::number_text( $done ), self::number_text( $total ) ) );
				}
			},
			'products'
		);

		$writer->finish();

		$stage( 'finishing', 97, 'Slažem kategorije i brendove…' );
		Store::finish( $connection, $seen_at, $categories );
	}

	public function refresh_specs( int $connection, array $credentials ): bool {
		$file   = $this->fetch( $connection, $credentials, 'GetProductsSpecification' );
		$writer = new Spec_Writer( $connection, true );
		$sku    = '';
		$rows   = array();

		Run::keep( 'sku', $sku );
		Run::keep( 'rows', $rows );

		try {
			Xml::each(
				$file,
				'Table',
				static function ( \DOMElement $row ) use ( $writer, &$sku, &$rows ): void {
					$fields = Xml::fields( $row );
					$code   = $fields['ProductCode'] ?? '';

					if ( $code !== $sku ) {
						if ( '' !== $sku ) {
							$writer->set( $sku, self::specs( $rows ) );
						}

						$sku  = $code;
						$rows = array();
					}

					$value = self::spec_value( $fields['SpecificationItemValues'] ?? '' );

					if ( '' !== $code && '' !== $value ) {
						$rows[] = array(
							(int) ( $fields['SpecificationItemNo'] ?? 0 ),
							$fields['SpecificationGroup'] ?? '',
							$fields['SpecificationItemName'] ?? '',
							$value,
							'true' === strtolower( $fields['SpecificationForFilter'] ?? '' ),
						);
					}
				},
				'specs'
			);

			if ( '' !== $sku ) {
				$writer->set( $sku, self::specs( $rows ) );
			}

			$writer->finish();
		} catch ( \Throwable $error ) {
			$writer->abort();

			throw $error;
		}

		Store::specs_done( $connection );

		return true;
	}

	/**
	 * The price list alone: partner price, recommended retail price, availability level and promotion.
	 */
	public function refresh_offers( int $connection, array $credentials ): int {
		$file     = $this->fetch( $connection, $credentials, 'GetProductsPriceList' );
		$writer   = new Offer_Writer( $connection );
		$registry = new Field_Registry( $connection );

		Xml::each(
			$file,
			'Table',
			static function ( \DOMElement $row ) use ( $writer, $registry ): void {
				$fields = Xml::fields( $row );

				if ( '' !== ( $fields['ProductCode'] ?? '' ) ) {
					$raw = Source_Fields::xml( $row, 'cjenik' );

					$writer->set( $fields['ProductCode'], self::offer( $fields ), $raw );
					$registry->see( $raw );
				}
			}
		);

		$registry->save();

		return $writer->finish();
	}

	public function fields(): array {
		return array(
			'sku'               => '',
			'name'              => '',
			'price'             => 'Partnerska cijena bez PDV-a',
			'availability'      => 'Dostupnost (0 nema, 4 vrlo visoka)',
			'ean'               => '',
			'brand'             => '',
			'description'       => 'Marketinški opis',
			'short_description' => 'Tehnički opis',
			'image'             => '',
			'specs'             => '',
			'weight'            => 'Težina paketa (kg)',
			'length'            => 'Duljina paketa (cm)',
			'width'             => 'Širina paketa (cm)',
			'height'            => 'Visina paketa (cm)',
			'model'             => '',
			'part_no'           => '',
			'warranty'          => '',
			'retail_price'      => '',
		);
	}

	/**
	 * @return array<string, list<array{0: string, 1: string}>> See Microline_Catalog::origins().
	 */
	public function origins(): array {
		return array(
			'sku'               => array( array( 'katalog', 'ProductCode' ), array( 'cjenik', 'ProductCode' ) ),
			'name'              => array( array( 'katalog', 'ProductName' ) ),
			'price'             => array( array( 'cjenik', 'ProductPartnerPrice' ) ),
			'availability'      => array( array( 'cjenik', 'ProductAvailability' ) ),
			'brand'             => array( array( 'katalog', 'Brand' ) ),
			'description'       => array( array( 'katalog', 'MarketingDescription' ) ),
			'short_description' => array( array( 'katalog', 'TechnicalDescription' ) ),
			'image'             => array( array( 'katalog', 'ProductImageUrl' ) ),
			'weight'            => array( array( 'katalog', 'PackageWeight' ) ),
			'length'            => array( array( 'katalog', 'PackageDimensionLength' ) ),
			'width'             => array( array( 'katalog', 'PackageDimensionWidth' ) ),
			'height'            => array( array( 'katalog', 'PackageDimensionHeight' ) ),
			'model'             => array( array( 'katalog', 'Model' ) ),
			'part_no'           => array( array( 'katalog', 'PartNo' ) ),
			'warranty'          => array( array( 'katalog', 'Warranty' ) ),
			'retail_price'      => array( array( 'cjenik', 'RecommendedRetailPrice' ) ),
			'ean'               => array( array( 'barkodovi', 'BarcodeValue' ) ),
			'specs'             => array( array( 'specifikacije', 'SpecificationItemValues' ) ),
		);
	}

	public function sources( array $credentials ): array {
		return array(
			'katalog' => array( 'Katalog', 'GetProductsList' ),
			'cjenik'  => array( 'Cjenik', 'GetProductsPriceList' ),
			// Only their product fields: each code of a product, and its specification rows as one table.
			'barkodovi'     => array( 'Barkodovi', 'GetProductsBarcodes' ),
			'specifikacije' => array( 'Specifikacije', 'GetProductsSpecification' ),
		);
	}

	public function scan_fields( int $connection, Field_Registry $registry ): bool {
		return $registry->xml( Files::path( $connection, 'GetProductsList.xml' ), 'Table', static fn ( \DOMElement $item ): array => Source_Fields::xml( $item, 'katalog' ) )
			&& $registry->xml( Files::path( $connection, 'GetProductsPriceList.xml' ), 'Table', static fn ( \DOMElement $row ): array => Source_Fields::xml( $row, 'cjenik' ) );
	}

	/**
	 * b2b.msan.hr serves /slike/ only to a partner certificate, and MSAN's own CA is unknown to browsers.
	 */
	public function private_image_hosts(): array {
		return array( 'b2b.msan.hr' );
	}

	public function fetch_image( array $credentials, string $url, string $path ): void {
		$this->msan->image( $credentials, $url, $path, self::IMAGE_TIMEOUT, Images::MAX_BYTES );
	}

	/**
	 * Path of a fresh list: reused while MSAN would refuse a new call, downloaded otherwise.
	 *
	 * @param array<string, string> $credentials
	 * @throws Retry_Later
	 * @throws Supplier_Error
	 */
	private function fetch( int $connection, array $credentials, string $endpoint ): string {
		[ $query, $every, $timeout ] = self::LISTS[ $endpoint ];

		$path = Files::path( $connection, $endpoint . '.xml' );

		if ( Files::fresh( $path, $every ) ) {
			return $path;
		}

		try {
			Calls::run(
				Calls::call( 'msan', $credentials, $endpoint, self::every( $endpoint ) ),
				fn (): int => $this->msan->download( $credentials, $endpoint . '.aspx', $query, $path, $timeout )
			);
		} catch ( Supplier_Error $error ) {
			if ( 'rate' === $error->reason ) {
				throw new Retry_Later( self::every( $endpoint ), self::wait_message( self::every( $endpoint ) ) );
			}

			throw $error;
		}

		return $path;
	}

	/**
	 * @param array<string, string>       $fields   GetProductsList row.
	 * @param array<string, string>       $price    GetProductsPriceList row.
	 * @param list<string>                $codes    Barcodes.
	 * @return array<string, mixed>
	 */
	private static function product( array $fields, string $category, array $price, array $codes, \DOMElement $row ): array {
		return array(
			'sku'      => $fields['ProductCode'],
			'name'     => self::text( $fields['ProductName'] ?? '' ),
			'brand'    => self::text( $fields['Brand'] ?? '' ),
			'category' => $category,
			'ean'      => Gtin::best( $codes ),
		) + self::offer( $price ) + array(
			'content' => array(
				'model'             => self::text( $fields['Model'] ?? '' ),
				'part_no'           => self::text( $fields['PartNo'] ?? '' ),
				'warranty'          => ctype_digit( $fields['Warranty'] ?? '' ) ? (int) $fields['Warranty'] : null,
				'weight'            => self::positive( $fields['PackageWeight'] ?? '' ),
				'length'            => self::positive( $fields['PackageDimensionLength'] ?? '' ),
				'width'             => self::positive( $fields['PackageDimensionWidth'] ?? '' ),
				'height'            => self::positive( $fields['PackageDimensionHeight'] ?? '' ),
				'description'       => $fields['MarketingDescription'] ?? '',
				'short_description' => $fields['TechnicalDescription'] ?? '',
				'image'             => $fields['ProductImageUrl'] ?? '',
				'type'              => self::text( $fields['ProductType'] ?? '' ),
				'barcodes'          => $codes,
				'changed'           => $fields['ChangeDateTime'] ?? '',
			) + Source_Fields::xml( $row, 'katalog' ) + Source_Fields::data( is_array( $price['cbc_paths'] ?? null ) ? $price['cbc_paths'] : $price, 'cjenik' ),
		);
	}

	/**
	 * Price list columns the hub keeps per product. Content holds none of them, so a new price changes
	 * only the offer.
	 *
	 * @param array<string, string> $price GetProductsPriceList row.
	 * @return array{price: ?float, retail_price: ?float, stock: null, availability: ?int, on_sale: bool, on_request: bool}
	 */
	private static function offer( array $price ): array {
		$partner = self::number( $price['ProductPartnerPrice'] ?? '' );
		$retail  = self::number( $price['RecommendedRetailPrice'] ?? '' );
		$level   = trim( (string) ( $price['ProductAvailability'] ?? '' ) );

		return array(
			'price'        => null !== $partner && $partner > 0 ? $partner : null,
			'retail_price' => null !== $retail && $retail > 0 ? $retail : null,
			'stock'        => null,
			// MSAN states 0–4 (specification v1.90). Anything else is unknown, never a level (the status rules read it as unknown).
			'availability' => ctype_digit( $level ) && (int) $level <= 4 ? (int) $level : null,
			'on_sale'      => in_array( strtolower( $price['OnPromotion'] ?? '' ), array( '1', 'true' ), true ),
			'on_request'   => false,
		);
	}

	/**
	 * @return list<array{id: string, parent: string, name: string}>
	 */
	private static function categories( string $file ): array {
		$categories = array();

		Xml::each(
			$file,
			'Table',
			static function ( \DOMElement $row ) use ( &$categories ): void {
				$fields = Xml::fields( $row );

				if ( '' !== ( $fields['CategoryID'] ?? '' ) ) {
					$categories[] = array(
						'id'     => $fields['CategoryID'],
						'parent' => $fields['ParentCategoryID'] ?? '',
						'name'   => self::text( $fields['CategoryName'] ?? '' ),
					);
				}
			}
		);

		return $categories;
	}

	/**
	 * ProductCode => one column.
	 *
	 * @return array<string, string>
	 */
	private static function pairs( string $file, string $column ): array {
		$pairs = array();

		Xml::each(
			$file,
			'Table',
			static function ( \DOMElement $row ) use ( &$pairs, $column ): void {
				$fields = Xml::fields( $row );

				if ( '' !== ( $fields['ProductCode'] ?? '' ) && ! isset( $pairs[ $fields['ProductCode'] ] ) ) {
					$pairs[ $fields['ProductCode'] ] = $fields[ $column ] ?? '';
				}
			}
		);

		return $pairs;
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function prices( string $file ): array {
		$prices = array();

		Xml::each(
			$file,
			'Table',
			static function ( \DOMElement $row ) use ( &$prices ): void {
				$fields = Xml::fields( $row );

				if ( '' !== ( $fields['ProductCode'] ?? '' ) ) {
					$prices[ $fields['ProductCode'] ] = $fields + array( 'cbc_paths' => Source_Fields::paths( $row ) );
				}
			}
		);

		return $prices;
	}

	/**
	 * @return array<string, list<string>>
	 */
	private static function barcodes( string $file ): array {
		$barcodes = array();

		Xml::each(
			$file,
			'Table',
			static function ( \DOMElement $row ) use ( &$barcodes ): void {
				$fields = Xml::fields( $row );
				$sku    = $fields['ProductCode'] ?? '';
				$code   = preg_replace( '/\s+/', '', $fields['BarcodeValue'] ?? '' );

				if ( '' !== $sku && '' !== $code && ! in_array( $code, $barcodes[ $sku ] ?? array(), true ) ) {
					$barcodes[ $sku ][] = $code;
				}
			}
		);

		return $barcodes;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: string, 3: string, 4: bool}> $rows
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}> Group, name, value, used for filters.
	 */
	private static function specs( array $rows ): array {
		usort( $rows, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );

		return array_map( static fn ( array $row ): array => array( $row[1], $row[2], $row[3], $row[4] ), $rows );
	}

	/**
	 * SpecificationItemValues holds its own small XML: <Values><Value>…</Value></Values>.
	 */
	private static function spec_value( string $xml ): string {
		if ( ! str_contains( $xml, '<Value' ) ) {
			$values = array( $xml );
		} else {
			preg_match_all( '~<Value>(.*?)</Value>~s', $xml, $matches );
			$values = $matches[1];
		}

		$values = array_filter(
			array_map( static fn ( string $value ): string => self::text( html_entity_decode( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' ) ), $values ),
			static fn ( string $value ): bool => '' !== $value && 'n/a' !== strtolower( $value )
		);

		return implode( ', ', array_unique( $values ) );
	}

	private static function text( string $value ): string {
		$clean = preg_replace( '/\s+/u', ' ', $value );

		return trim( null === $clean ? $value : $clean );
	}

	private static function number( string $value ): ?float {
		$value = trim( $value );

		return is_numeric( $value ) ? (float) $value : null;
	}

	private static function positive( string $value ): ?float {
		$number = self::number( $value );

		return null !== $number && $number > 0 ? $number : null;
	}

	private static function number_text( int $number ): string {
		return number_format( $number, 0, ',', '.' );
	}

	private static function wait_message( int $seconds ): string {
		return sprintf( 'MSAN dopušta novi dohvat za %d min. Nastavljam automatski.', max( 1, (int) ceil( $seconds / 60 ) ) );
	}
}
