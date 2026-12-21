<?php
/**
 * ASBIS catalog: PriceAvail decides which products the partner can buy, ProductList adds their content.
 * Tree: ProductCategory › price list group (GROUP_ID). ASBIS publishes no access limits.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Gtin;
use ConnectByCode\Hub\Catalog\Lookup;
use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Hub\Catalog\Spec_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Xml;

defined( 'ABSPATH' ) || exit;

class Asbis_Catalog implements Catalog_Source {

	/**
	 * File => seconds a download stays fresh, seconds between calls, timeout.
	 * The catalog is 35 MB as XML, so specifications read the copy the refresh just downloaded.
	 *
	 * @var array<string, array{0: int, 1: int, 2: int}>
	 */
	private const FILES = array(
		'ProductList.xml' => array( 3600, 300, 900 ),
		'PriceAvail.xml'  => array( 600, 120, 300 ),
	);

	/** WARRANTYTERM at or above this means lifetime or unknown. */
	private const WARRANTY_UNKNOWN = 9999;

	/** A title shorter than this says too little; the full description is used instead. */
	private const SHORT_TITLE = 15;

	private const REPORT_EVERY = 500;

	private Asbis $asbis;

	public function __construct() {
		$this->asbis = new Asbis();
	}

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$stage( 'products', 3, 'Preuzimam ASBIS katalog…' );
		$products_file = $this->fetch( $connection, $credentials, 'ProductList.xml' );

		$stage( 'prices', 35, 'Preuzimam cjenik i zalihu…' );
		$prices_file = $this->fetch( $connection, $credentials, 'PriceAvail.xml' );

		$stage( 'reading', 45, 'Čitam cjenik…' );

		$prices     = self::prices( $connection, $prices_file );
		$total      = count( $prices );
		$seen_at    = Run::seen_at( $connection );
		$writer     = new Product_Writer( $connection, $seen_at );
		$categories = array();
		$done       = 0;

		Run::keep( 'prices', $prices );
		Run::keep( 'categories', $categories );
		Run::keep( 'done', $done );

		$stage( 'saving', 50, sprintf( 'Spremam artikle… 0 od %s', self::number_text( $total ) ) );

		$report = static function () use ( $stage, $total, &$done ): void {
			if ( 0 === ++$done % self::REPORT_EVERY ) {
				$stage( 'saving', 50 + (int) ( 45 * $done / max( 1, $total ) ), sprintf( 'Spremam artikle… %s od %s', self::number_text( $done ), self::number_text( $total ) ) );
			}
		};

		Xml::each(
			$products_file,
			'Product',
			static function ( \DOMElement $element ) use ( $writer, &$prices, &$categories, $report ): void {
				$fields = Xml::fields( $element );
				$sku    = $fields['ProductCode'] ?? '';

				if ( '' === $sku || ! isset( $prices[ $sku ] ) ) {
					return;
				}

				$writer->add( self::product( $sku, $prices[ $sku ], $fields, $element, $categories ) );
				unset( $prices[ $sku ] );
				$report();
			},
			'products'
		);

		foreach ( $prices as $sku => $price ) {
			$writer->add( self::product( (string) $sku, $price, array(), null, $categories ) );
			$report();
		}

		$writer->finish();

		$stage( 'finishing', 97, 'Slažem kategorije i brendove…' );
		Store::finish( $connection, $seen_at, array_values( $categories ) );
	}

	/**
	 * Attribute lists from the catalog file of the refresh that queued this job.
	 */
	public function refresh_specs( int $connection, array $credentials ): bool {
		$file   = $this->fetch( $connection, $credentials, 'ProductList.xml' );
		$writer = new Spec_Writer( $connection, true );
		$seen   = array();

		Run::keep( 'seen', $seen );

		try {
			Xml::each(
				$file,
				'Product',
				static function ( \DOMElement $element ) use ( $writer, &$seen ): void {
					$sku = trim( (string) self::child( $element, 'ProductCode' )?->textContent );

					if ( '' === $sku || isset( $seen[ $sku ] ) ) {
						return;
					}

					$seen[ $sku ] = true;
					$specs        = self::specs( $element );

					if ( array() !== $specs ) {
						$writer->set( $sku, $specs );
					}
				},
				'specs'
			);

			$writer->finish();
		} catch ( \Throwable $error ) {
			$writer->abort();

			throw $error;
		}

		Store::specs_done( $connection );

		return true;
	}

	/**
	 * The price list alone: purchase price, recommended retail price and stock in pieces.
	 */
	public function refresh_offers( int $connection, array $credentials ): int {
		$file     = $this->fetch( $connection, $credentials, 'PriceAvail.xml' );
		$writer   = new Offer_Writer( $connection );
		$registry = new Field_Registry( $connection );

		Xml::each(
			$file,
			'PRICE',
			static function ( \DOMElement $row ) use ( $writer, $registry ): void {
				$fields = Xml::fields( $row );

				if ( '' !== ( $fields['WIC'] ?? '' ) ) {
					$raw = Source_Fields::xml( $row, 'cjenik' );

					$writer->set( $fields['WIC'], self::offer( $fields ), $raw );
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
			'price'             => 'Nabavna cijena bez PDV-a',
			'stock'             => 'Zaliha (komada)',
			'ean'               => '',
			'brand'             => '',
			'description'       => 'Marketinški opis',
			'short_description' => 'Puni opis artikla',
			'image'             => 'Galerija slika',
			'image_main'        => 'Glavna slika',
			'image_small'       => 'Mala slika iz cjenika',
			'specs'             => '',
			'weight'            => 'Bruto težina (kg)',
			'warranty'          => '',
			'retail_price'      => 'Preporučena MPC s PDV-om',
		);
	}

	/**
	 * @return array<string, list<array{0: string, 1: string}>> See Microline_Catalog::origins().
	 */
	public function origins(): array {
		return array(
			'sku'               => array( array( 'katalog', 'ProductCode' ), array( 'cjenik', 'WIC' ) ),
			'name'              => array( array( 'cjenik', 'DESCRIPTION' ), array( 'katalog', 'ProductDescription' ) ),
			'price'             => array( array( 'cjenik', 'MY_PRICE' ) ),
			'stock'             => array( array( 'cjenik', 'AVAIL' ) ),
			'ean'               => array( array( 'cjenik', 'EAN' ), array( 'katalog', 'AttrList/element[@Name="EAN kod"]/@Value' ) ),
			'brand'             => array( array( 'katalog', 'Vendor' ), array( 'cjenik', 'VENDOR_NAME' ) ),
			'description'       => array( array( 'katalog', 'MarketingInfo/element' ) ),
			'short_description' => array( array( 'cjenik', 'DESCRIPTION' ), array( 'katalog', 'ProductDescription' ) ),
			'image'             => array( array( 'katalog', 'Images/Image' ) ),
			'image_main'        => array( array( 'katalog', 'Image' ) ),
			'image_small'       => array( array( 'cjenik', 'SMALL_IMAGE' ) ),
			'retail_price'      => array( array( 'cjenik', 'RETAIL_PRICE' ) ),
			'warranty'          => array( array( 'cjenik', 'WARRANTYTERM' ), array( 'katalog', 'AttrList/element[@Name="Jamstveni rok (mjeseci)"]/@Value' ) ),
			// One attribute of the list, and the list as name and value rows (without the EAN).
			'weight'            => array( array( 'katalog', 'AttrList/element[@Name="Bruto težina (kg)"]/@Value' ) ),
			'specs'             => array( array( 'katalog', 'AttrList/element' ) ),
		);
	}

	public function sources( array $credentials ): array {
		return array(
			'katalog' => array( 'Katalog', 'ProductList.xml' ),
			'cjenik'  => array( 'Cjenik', 'PriceAvail.xml' ),
		);
	}

	public function scan_fields( int $connection, Field_Registry $registry ): bool {
		return $registry->xml( Files::path( $connection, 'asbis-ProductList.xml' ), 'Product', static fn ( \DOMElement $item ): array => Source_Fields::xml( $item, 'katalog' ) )
			&& $registry->xml( Files::path( $connection, 'asbis-PriceAvail.xml' ), 'PRICE', static fn ( \DOMElement $row ): array => Source_Fields::xml( $row, 'cjenik' ) );
	}

	/**
	 * Gallery and fallback images are public.
	 */
	public function private_image_hosts(): array {
		return array();
	}

	public function fetch_image( array $credentials, string $url, string $path ): void {
		throw new Supplier_Error( 'no_image', 'ASBIS slike su javne.' );
	}

	/**
	 * Path of a fresh file: reused while it is recent, downloaded otherwise.
	 *
	 * @param array<string, string> $credentials
	 * @throws Retry_Later
	 * @throws Supplier_Error
	 */
	private function fetch( int $connection, array $credentials, string $file ): string {
		[ $fresh, $every, $timeout ] = self::FILES[ $file ];

		$path = Files::path( $connection, 'asbis-' . $file );

		if ( Files::fresh( $path, $fresh ) ) {
			return $path;
		}

		Calls::run( Calls::call( 'asbis', $credentials, $file, $every ), fn (): int => $this->asbis->download( $credentials, $file, $path, $timeout ) );

		return $path;
	}

	/**
	 * WIC => PriceAvail row.
	 *
	 * @return Lookup Price rows by code, in the file's order; the first row of a repeated code counts.
	 */
	private static function prices( int $connection, string $file ): Lookup {
		return Lookup::of(
			$connection,
			'asbis-prices-2',
			$file,
			static function ( Lookup $prices ) use ( $file ): void {
				Xml::each(
					$file,
					'PRICE',
					static function ( \DOMElement $row ) use ( $prices ): void {
						$fields = Xml::fields( $row );

						if ( '' !== ( $fields['WIC'] ?? '' ) ) {
							$prices->put( $fields['WIC'], $fields + array( 'cbc_paths' => Source_Fields::paths( $row ) ) );
						}
					}
				);
			}
		);
	}

	/**
	 * @param array<string, string>                                         $price      PriceAvail row.
	 * @param array<string, string>                                         $fields     ProductList fields; empty for a price list only product.
	 * @param array<string, array{id: string, parent: string, name: string}> $categories Tree so far, by id.
	 * @return array<string, mixed>
	 */
	private static function product( string $sku, array $price, array $fields, ?\DOMElement $element, array &$categories ): array {
		$attributes  = null === $element ? array() : self::attributes( $element );
		$description = self::text( $price['DESCRIPTION'] ?? '' );
		$description = '' !== $description ? $description : self::text( $fields['ProductDescription'] ?? '' );
		$codes       = array_values( array_unique( array_filter( array_merge( self::codes( $price['EAN'] ?? '' ), self::codes( $attributes['EAN kod'] ?? '' ) ) ) ) );
		$images      = null === $element ? array() : self::images( $element );
		$main        = trim( (string) ( $fields['Image'] ?? '' ) );
		$small       = trim( (string) ( $price['SMALL_IMAGE'] ?? '' ) );

		return array(
			'sku'      => $sku,
			'name'     => self::title( $description ),
			'brand'    => self::text( '' !== ( $fields['Vendor'] ?? '' ) ? $fields['Vendor'] : ( $price['VENDOR_NAME'] ?? '' ) ),
			'category' => self::category( $price, $fields, $categories ),
			'ean'      => Gtin::best( $codes ),
		) + self::offer( $price ) + array(
			'content' => array(
				'warranty'          => self::warranty( $price['WARRANTYTERM'] ?? '' ) ?? self::warranty( $attributes['Jamstveni rok (mjeseci)'] ?? '' ),
				'weight'            => self::positive( $attributes['Bruto težina (kg)'] ?? '' ),
				'description'       => null === $element ? '' : self::marketing( $element ),
				'short_description' => $description,
				// Each picture field of ASBIS is its own field: only what the shop mapped is imported, never a stand-in.
				'image'             => $images,
				'image_main'        => '' !== $main ? array( $main ) : array(),
				'image_small'       => '' !== $small ? array( $small ) : array(),
				'type'              => self::text( $fields['ProductType'] ?? ( $price['GROUP_NAME'] ?? '' ) ),
				'barcodes'          => $codes,
			) + ( null === $element ? array() : Source_Fields::xml( $element, 'katalog' ) ) + Source_Fields::data( is_array( $price['cbc_paths'] ?? null ) ? $price['cbc_paths'] : $price, 'cjenik' ),
		);
	}

	/**
	 * Price list columns the hub keeps per product. AVAIL is the stock in pieces.
	 *
	 * @param array<string, string> $price PriceAvail row.
	 * @return array{price: ?float, retail_price: ?float, stock: ?int, availability: null, on_sale: bool, on_request: bool}
	 */
	private static function offer( array $price ): array {
		$cost   = self::number( $price['MY_PRICE'] ?? '' );
		$retail = self::number( $price['RETAIL_PRICE'] ?? '' );
		$stock  = self::number( $price['AVAIL'] ?? '' );

		return array(
			'price'        => null !== $cost && $cost > 0 ? $cost : null,
			'retail_price' => null !== $retail && $retail > 0 ? $retail : null,
			'stock'        => null === $stock ? null : max( 0, (int) $stock ),
			'availability' => null,
			'on_sale'      => false,
			'on_request'   => false,
		);
	}

	/**
	 * Group id of the product. The group is filed under its ProductCategory the first time it shows up there.
	 *
	 * @param array<string, string>                                         $price
	 * @param array<string, string>                                         $fields
	 * @param array<string, array{id: string, parent: string, name: string}> $categories
	 */
	private static function category( array $price, array $fields, array &$categories ): string {
		$group  = $price['GROUP_ID'] ?? '';
		$parent = self::text( $fields['ProductCategory'] ?? '' );

		if ( '' === $group ) {
			return '';
		}

		$parent_id = '' === $parent ? '' : 'c' . substr( md5( mb_strtolower( $parent ) ), 0, 12 );

		if ( '' !== $parent_id && ! isset( $categories[ $parent_id ] ) ) {
			$categories[ $parent_id ] = array(
				'id'     => $parent_id,
				'parent' => '',
				'name'   => $parent,
			);
		}

		if ( ! isset( $categories[ $group ] ) ) {
			$categories[ $group ] = array(
				'id'     => $group,
				'parent' => $parent_id,
				'name'   => self::text( '' !== ( $price['GROUP_NAME'] ?? '' ) ? $price['GROUP_NAME'] : ( $fields['ProductType'] ?? '' ) ),
			);
		} elseif ( '' === $categories[ $group ]['parent'] && '' !== $parent_id ) {
			$categories[ $group ]['parent'] = $parent_id;
		}

		return $group;
	}

	/**
	 * Head of the description up to the first comma outside brackets, as ASBIS writes names first.
	 */
	private static function title( string $description ): string {
		$depth = 0;
		$title = $description;

		foreach ( mb_str_split( $description ) as $i => $char ) {
			if ( '(' === $char || '[' === $char ) {
				++$depth;
			} elseif ( ( ')' === $char || ']' === $char ) && $depth > 0 ) {
				--$depth;
			} elseif ( ',' === $char && 0 === $depth ) {
				$head  = trim( mb_substr( $description, 0, $i ) );
				$title = mb_strlen( $head ) >= self::SHORT_TITLE ? $head : $description;
				break;
			}
		}

		return rtrim( $title, " \t/,;-" );
	}

	/**
	 * AttrList as name => first value, for the fields taken from it.
	 *
	 * @return array<string, string>
	 */
	private static function attributes( \DOMElement $element ): array {
		$out = array();

		foreach ( self::children( self::child( $element, 'AttrList' ), 'element' ) as $attribute ) {
			$name = self::text( $attribute->getAttribute( 'Name' ) );

			if ( '' !== $name && ! isset( $out[ $name ] ) ) {
				$out[ $name ] = self::spec_value( $attribute->getAttribute( 'Value' ) );
			}
		}

		return $out;
	}

	/**
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}> Group, name, value, used for filters.
	 */
	private static function specs( \DOMElement $element ): array {
		$specs = array();
		$seen  = array();

		foreach ( self::children( self::child( $element, 'AttrList' ), 'element' ) as $attribute ) {
			$name  = self::text( $attribute->getAttribute( 'Name' ) );
			$value = self::spec_value( $attribute->getAttribute( 'Value' ) );
			$key   = $name . "\n" . $value;

			if ( '' === $name || '' === $value || 'EAN kod' === $name || isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$specs[]      = array( '', $name, $value, false );
		}

		return $specs;
	}

	/**
	 * Gallery addresses in ASBIS order.
	 *
	 * @return list<string>
	 */
	private static function images( \DOMElement $element ): array {
		$urls = array();

		foreach ( self::children( self::child( $element, 'Images' ), 'Image' ) as $image ) {
			$url = trim( $image->textContent );

			if ( '' !== $url && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * MarketingInfo blocks are vendor landing-page HTML. The shop's kses drops tags but keeps
	 * the text inside them, so style/script bodies have to go here, together with blocks
	 * that have nothing visible left.
	 */
	private static function marketing( \DOMElement $element ): string {
		$blocks = array();

		foreach ( self::children( self::child( $element, 'MarketingInfo' ), 'element' ) as $block ) {
			$html = trim(
				preg_replace(
					array(
						'#<!--.*?-->#s',
						'#<(style|script|noscript|template)\b[^>]*>.*?</\1\s*>#is',
						'#<(?:link|meta|base)\b[^>]*>#i',
					),
					'',
					$block->textContent
				) ?? ''
			);

			$visible = preg_replace( '/[\s\x{00A0}]+/u', '', html_entity_decode( strip_tags( $html, '<img>' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ?? '';

			if ( '' !== $visible ) {
				$blocks[] = $html;
			}
		}

		return implode( "\n", $blocks );
	}

	private static function child( \DOMElement $element, string $name ): ?\DOMElement {
		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $name === $child->localName ) {
				return $child;
			}
		}

		return null;
	}

	/**
	 * @return list<\DOMElement>
	 */
	private static function children( ?\DOMElement $element, string $name ): array {
		$out = array();

		foreach ( null === $element ? array() : $element->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $name === $child->localName ) {
				$out[] = $child;
			}
		}

		return $out;
	}

	/**
	 * Attribute values carry <br/> between list items.
	 */
	private static function spec_value( string $value ): string {
		$value = (string) preg_replace( '~<br\s*/?>~i', ', ', $value );

		return trim( self::text( html_entity_decode( strip_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), ' ,' );
	}

	/**
	 * @return list<string>
	 */
	private static function codes( string $value ): array {
		return array_values( array_filter( preg_split( '/[\s,;\/]+/', $value ) ?: array() ) );
	}

	private static function warranty( string $value ): ?int {
		$value = trim( $value );

		return ctype_digit( $value ) && (int) $value > 0 && (int) $value < self::WARRANTY_UNKNOWN ? (int) $value : null;
	}

	private static function text( string $value ): string {
		$clean = preg_replace( '/\s+/u', ' ', $value );

		return trim( null === $clean ? $value : $clean );
	}

	private static function number( string $value ): ?float {
		$value = trim( $value );

		return is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * Attribute number with a unit after it, as "6.64 kg".
	 */
	private static function positive( string $value ): ?float {
		$number = 1 === preg_match( '/^\s*(\d+(?:[.,]\d+)?)/', $value, $match ) ? (float) str_replace( ',', '.', $match[1] ) : null;

		return null !== $number && $number > 0 ? $number : null;
	}

	private static function number_text( int $number ): string {
		return number_format( $number, 0, ',', '.' );
	}
}
