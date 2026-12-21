<?php
/**
 * Microline catalog: PriceList decides which products the partner can buy, ItemListAndData adds their data.
 * Tree: group (itemTypeKey) › subtype. Subtype ids repeat across groups, so a subtype id carries its group.
 * Specifications exist only per item (ItemData), so they are fetched for the shop's choice and shared
 * by all connections through supplier_items. Microline publishes no access limits.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Details;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Gtin;
use ConnectByCode\Hub\Catalog\Lookup;
use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Import\Product_Writer as Shop_Writer;
use ConnectByCode\Hub\Catalog\Spec_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Hub\Xml;

defined( 'ABSPATH' ) || exit;

class Microline_Catalog implements Catalog_Source, Specs_By_Choice, Per_Item_Source {

	/**
	 * Report => seconds a download stays fresh, seconds between calls, timeout.
	 * PriceList takes about a minute before its first byte.
	 *
	 * @var array<string, array{0: int, 1: int, 2: int}>
	 */
	private const FILES = array(
		'ItemListAndData' => array( 3600, 300, 300 ),
		'PriceList'       => array( 600, 120, 600 ),
	);

	/** Used when the list names no picture folder. */
	private const IMAGES = 'https://www.microline.hr/UploadedFilesmicpg/Images/';

	/** Microline's sales lines after the maker's name, as in "Canon OPP" or "Philips monitori". */
	private const BRAND_LINES = '/\s+(?:B2B|IT|OPP|mobile|audio|TV|monitori|foto-video|Commercial|Consumer|Open System|dodatna oprema|Water Solutions)$/iu';



	/** A specifications run hands the worker back after this many seconds and continues as the next run. */
	private const DETAILS_BUDGET = 120;

	private const DETAILS_TIMEOUT = 40;

	/** Representative items asked at most in one round for the fields of item details. */
	private const SAMPLES = 3;

	/** Pause between item calls, in microseconds. */
	private const DETAILS_PAUSE = 100000;

	/** Items that did not answer in a row before the run waits. */
	private const DETAILS_FAILURES = 3;

	/** Items described before the shop has chosen anything, for the wizard's sample. */
	private const SAMPLE_ITEMS = 3;

	private const REPORT_EVERY = 500;

	private Microline $microline;

	public function __construct() {
		$this->microline = new Microline();
	}

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$stage( 'products', 3, 'Preuzimam Microline katalog…' );
		$items_file = $this->fetch( $connection, $credentials, 'ItemListAndData' );

		$stage( 'prices', 20, 'Preuzimam cjenik i zalihu. Microline ga priprema oko minutu…' );
		$prices_file = $this->fetch( $connection, $credentials, 'PriceList' );

		$stage( 'reading', 45, 'Čitam cjenik…' );

		$prices     = self::prices( $connection, $prices_file );
		$images     = self::images_base( $items_file );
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
			$items_file,
			'item',
			static function ( \DOMElement $element ) use ( $writer, &$prices, &$categories, $images, $report ): void {
				$fields = Xml::fields( $element );
				$sku    = $fields['key'] ?? '';

				if ( '' === $sku || ! isset( $prices[ $sku ] ) ) {
					return;
				}

				$writer->add( self::product( $sku, $prices[ $sku ], $fields, $element, $images, $categories ) );
				unset( $prices[ $sku ] );
				$report();
			},
			'products'
		);

		foreach ( $prices as $sku => $price ) {
			$writer->add( self::product( (string) $sku, $price, array(), null, $images, $categories ) );
			$report();
		}

		$writer->finish();

		$stage( 'finishing', 97, 'Slažem kategorije i brendove…' );
		Store::finish( $connection, $seen_at, array_values( $categories ) );
	}

	/**
	 * Item data for the chosen products that have none from the last week, then specs for every product
	 * Microline describes. Long runs continue as the next run.
	 */
	public function refresh_specs( int $connection, array $credentials ): bool {
		[ $specs, $fields ] = self::needs( $connection );

		// Item details cost a call per product: only for what the mapping takes from them.
		if ( ! $specs && array() === $fields ) {
			Store::specs_done( $connection );

			return true;
		}

		$raw      = array() !== $fields;
		$wanted   = self::wanted( $connection );
		$due      = self::due( $wanted, $raw );
		$registry = new Field_Registry( $connection );
		$started  = time();
		$fetched  = 0;
		$failures = 0;
		$wait     = 0;

		// A write interrupted in an earlier slice goes on first; the items it writes are already fetched.
		if ( is_string( Run::cursor( 'write' ) ) ) {
			$due = array();
		}

		foreach ( $due as $sku ) {
			if ( time() - $started >= min( self::DETAILS_BUDGET, Run::budget() ) ) {
				$wait = 5;
				break;
			}

			try {
				$item     = $this->microline->item_data( $credentials, $sku, self::DETAILS_TIMEOUT );
				$failures = 0;

				self::remember( $sku, null === $item ? null : self::specs( $item['properties'] ), null === $item ? null : $item['paths'] );

				if ( null !== $item ) {
					$registry->see( Source_Fields::data( $item['paths'], Source_Fields::PER_ITEM ) );
				}
			} catch ( Retry_Later $later ) {
				$wait = max( 5, $later->seconds );
				break;
			} catch ( Supplier_Error $error ) {
				if ( ! $error->retry ) {
					throw $error;
				}

				self::postpone( $sku );

				if ( ++$failures >= self::DETAILS_FAILURES ) {
					$wait = 300;
					break;
				}
			}

			++$fetched;
			Worker::alive();
			usleep( self::DETAILS_PAUSE );
		}

		$registry->save();
		self::write( $connection, $raw );
		Store::specs_done( $connection );

		if ( $wait > 0 ) {
			throw new Retry_Later(
				$wait,
				sprintf( 'Specifikacije: preuzeto %s od %s artikala, nastavljam automatski.', self::number_text( count( $wanted ) - count( $due ) + $fetched ), self::number_text( count( $wanted ) ) )
			);
		}

		return true;
	}

	/**
	 * The price list alone: purchase price and stock in pieces.
	 */
	public function refresh_offers( int $connection, array $credentials ): int {
		$file   = $this->fetch( $connection, $credentials, 'PriceList' );
		$writer = new Offer_Writer( $connection );
		$fields = new Field_Registry( $connection );

		Xml::each(
			$file,
			'item',
			static function ( \DOMElement $row ) use ( $writer, $fields ): void {
				$price = self::price_row( $row );

				if ( null !== $price ) {
					$raw = self::price_fields( $price );

					$writer->set( $price['key'], self::offer( $price ), $raw );
					$fields->see( $raw );
				}
			}
		);

		$fields->save();

		return $writer->finish();
	}

	public function fields(): array {
		return array(
			'sku'      => '',
			'name'     => '',
			'price'    => 'Nabavna cijena bez PDV-a',
			'stock'    => 'Zaliha (komada)',
			'ean'      => '',
			'brand'    => '',
			'image'       => 'Slika visoke rezolucije',
			'image_small' => 'Slika niske rezolucije',
			'specs'    => '',
			'weight'   => '',
			'length'   => '',
			'width'    => '',
			'height'   => '',
			'model'    => 'Naziv kod proizvođača',
			'part_no'  => 'Kataloški broj proizvođača',
			'warranty' => '',
		);
	}

	/**
	 * Where each field of fields() comes from in the files, as [source, path]. The same paths are not listed
	 * again among the supplier's raw fields.
	 *
	 * @return array<string, list<array{0: string, 1: string}>>
	 */
	public function origins(): array {
		return array(
			'sku'         => array( array( 'katalog', 'key' ), array( 'cjenik', '@key' ) ),
			'name'        => array( array( 'katalog', 'name' ), array( 'cjenik', 'name' ) ),
			'price'       => array( array( 'cjenik', '@sp' ) ),
			'stock'       => array( array( 'cjenik', '@quantityAvailable' ) ),
			'ean'         => array( array( 'katalog', 'gtin' ) ),
			'brand'       => array( array( 'cjenik', '@tradeMark' ) ),
			'image'       => array( array( 'katalog', 'pictureURLHighResolution' ) ),
			'image_small' => array( array( 'katalog', 'pictureURL' ) ),
			'weight'      => array( array( 'katalog', 'mass' ) ),
			'length'      => array( array( 'katalog', 'length' ) ),
			'width'       => array( array( 'katalog', 'width' ) ),
			'height'      => array( array( 'katalog', 'height' ) ),
			'model'       => array( array( 'katalog', 'manufacturersName' ) ),
			'part_no'     => array( array( 'katalog', 'manufacturersPartNumber' ) ),
			'warranty'    => array( array( 'katalog', 'warranty' ), array( 'katalog', 'warranty/@uom' ) ),
			'specs'       => array( array( 'detalji', 'description' ) ),
		);
	}

	public function sources( array $credentials ): array {
		return array(
			'katalog' => array( 'Katalog', 'ItemListAndData.ashx' ),
			'cjenik'  => array( 'Cjenik', 'PriceList.ashx' ),
			'detalji' => array( 'Detalji artikla', 'ItemData.ashx' ),
		);
	}

	public function scan_fields( int $connection, Field_Registry $registry ): bool {
		$catalog = Files::path( $connection, 'microline-ItemListAndData.xml' );
		$images  = is_file( $catalog ) ? self::images_base( $catalog ) : self::IMAGES;

		return $registry->xml( $catalog, 'item', static fn ( \DOMElement $item ): array => Source_Fields::xml( $item, 'katalog', $images ) )
			&& $registry->xml(
				Files::path( $connection, 'microline-PriceList.xml' ),
				'item',
				static function ( \DOMElement $row ): ?array {
					$price = self::price_row( $row );

					return null === $price ? null : self::price_fields( $price );
				}
			)
			&& self::scan_details( $registry );
	}

	/**
	 * Fields of the item details already stored (one answer per item), page by page.
	 */
	private static function scan_details( Field_Registry $registry ): bool {
		$after = '';

		do {
			$rows = Db::lists( 'SELECT sku, content FROM {supplier_items} WHERE supplier = ? AND content IS NOT NULL AND sku > ? ORDER BY sku LIMIT 200', array( 'microline', $after ) );

			foreach ( $rows as [ $sku, $content ] ) {
				$after = (string) $sku;
				$paths = json_decode( (string) $content, true );

				if ( ! $registry->record() ) {
					continue;
				}

				if ( is_array( $paths ) ) {
					$registry->see( Source_Fields::data( $paths, Source_Fields::PER_ITEM ) );
				}

				if ( $registry->time_up() ) {
					$registry->save();

					return false;
				}
			}
		} while ( 200 === count( $rows ) );

		$registry->save();

		return true;
	}

	/**
	 * Item details of one product, for the mapping: a stored whole answer of the connection's catalog, or
	 * a representative item (the first the wizard's sample asks for: available, with a GTIN, the richest
	 * record; an item known to have details first). An item Microline has no data for (a warning) is kept
	 * as such and never asked again, and the next candidate is asked, SAMPLES in all. A failed request
	 * (Supplier_Error, Retry_Later) ends the round: the regulator decides when the next one may go.
	 */
	public function item_sample( int $connection, array $credentials ): array {
		for ( $tried = 0; $tried < self::SAMPLES; $tried++ ) {
			$answer = $this->one_sample( $connection, $credentials );

			if ( null !== $answer ) {
				return $answer;
			}
		}

		return array();
	}

	/**
	 * One round of item_sample(): the stored answer or the answer of the next candidate; null when the
	 * candidate had no data, so the next one goes; an empty list when there is nobody left to ask.
	 *
	 * @return array<string, array<string, string|list<string>>>|null
	 */
	private function one_sample( int $connection, array $credentials ): ?array {
		$stored = Db::value(
			'SELECT i.content FROM {catalog_products} p JOIN {supplier_items} i ON i.supplier = ? AND i.sku = p.sku
			WHERE p.connection_id = ? AND p.active = 1 AND i.content IS NOT NULL LIMIT 1',
			array( 'microline', $connection )
		);
		$paths  = null === $stored ? null : json_decode( (string) $stored, true );

		if ( is_array( $paths ) && array() !== $paths ) {
			return array( Source_Fields::PER_ITEM => $paths );
		}

		$sku = Db::value(
			"SELECT p.sku FROM {catalog_products} p LEFT JOIN {supplier_items} i ON i.supplier = ? AND i.sku = p.sku
			WHERE p.connection_id = ? AND p.active = 1 AND p.price IS NOT NULL AND ( i.sku IS NULL OR ( i.content IS NULL AND i.specs IS NOT NULL ) )
			ORDER BY i.specs IS NOT NULL DESC, p.available DESC, p.ean <> '' DESC, LENGTH(p.content) DESC LIMIT 1",
			array( 'microline', $connection )
		);

		if ( null === $sku ) {
			return array();
		}

		$item = $this->microline->item_data( $credentials, (string) $sku, self::DETAILS_TIMEOUT );

		self::remember( (string) $sku, null === $item ? null : self::specs( $item['properties'] ), null === $item ? null : $item['paths'] );

		return null === $item || array() === $item['paths'] ? null : array( Source_Fields::PER_ITEM => $item['paths'] );
	}

	/**
	 * Pictures are public.
	 */
	public function private_image_hosts(): array {
		return array();
	}

	public function fetch_image( array $credentials, string $url, string $path ): void {
		throw new Supplier_Error( 'no_image', 'Microline slike su javne.' );
	}

	/**
	 * Path of a fresh report: reused while it is recent, downloaded otherwise.
	 *
	 * @param array<string, string> $credentials
	 * @throws Retry_Later
	 * @throws Supplier_Error
	 */
	private function fetch( int $connection, array $credentials, string $report ): string {
		[ $fresh, $every, $timeout ] = self::FILES[ $report ];

		$path = Files::path( $connection, 'microline-' . $report . '.xml' );

		if ( Files::fresh( $path, $fresh ) ) {
			return $path;
		}

		Calls::run( Calls::call( 'microline', $credentials, $report, $every ), fn (): int => $this->microline->download( $credentials, $report, $path, $timeout ) );

		return $path;
	}

	/**
	 * Item key => price list row. Kits have no item data and keys of their own, so they stay out.
	 *
	 * @return Lookup Price rows by code, in the file's order; the first row of a repeated code counts.
	 */
	private static function prices( int $connection, string $file ): Lookup {
		return Lookup::of(
			$connection,
			'microline-prices-2',
			$file,
			static function ( Lookup $prices ) use ( $file ): void {
				Xml::each(
					$file,
					'item',
					static function ( \DOMElement $row ) use ( $prices ): void {
						$price = self::price_row( $row );

						if ( null !== $price ) {
							$prices->put( (string) $price['key'], $price );
						}
					}
				);
			}
		);
	}

	/**
	 * Attributes of a price list item with its name and promotion text; null for kits.
	 *
	 * @return array<string, string>|null
	 */
	private static function price_row( \DOMElement $row ): ?array {
		if ( 'true' === strtolower( trim( $row->getAttribute( 'isKit' ) ) ) ) {
			return null;
		}

		$price = array();

		foreach ( $row->attributes as $attribute ) {
			$price[ $attribute->name ] = trim( $attribute->value );
		}

		if ( '' === ( $price['key'] ?? '' ) ) {
			return null;
		}

		$fields = Xml::fields( $row );

		// The whole row as it stands in the file, for the source fields: attributes and every element.
		return $price + array(
			'name'      => $fields['name'] ?? '',
			'action'    => $fields['action'] ?? '',
			'cbc_paths' => Source_Fields::paths( $row ),
		);
	}

	/**
	 * Picture folder from the item list's root element, over HTTPS.
	 */
	private static function images_base( string $file ): string {
		$head = (string) file_get_contents( $file, false, null, 0, 1024 );

		if ( 1 !== preg_match( '#<items\b[^>]*\bbaseURLForPictures="([^"]+)"#', $head, $match ) ) {
			return self::IMAGES;
		}

		$base = (string) preg_replace( '#^http://#i', 'https://', html_entity_decode( $match[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) );

		return str_ends_with( $base, '/' ) ? $base : $base . '/';
	}

	/**
	 * @param array<string, string>                                         $price      Price list row.
	 * @param array<string, string>                                         $fields     Item list fields; empty for a price list only product.
	 * @param array<string, array{id: string, parent: string, name: string}> $categories Tree so far, by id.
	 * @return array<string, mixed>
	 */
	private static function product( string $sku, array $price, array $fields, ?\DOMElement $element, string $images, array &$categories ): array {
		$codes   = self::codes( $fields['gtin'] ?? '' );
		$large   = $fields['pictureURLHighResolution'] ?? '';
		$small   = $fields['pictureURL'] ?? '';
		$name    = self::text( $fields['name'] ?? '' );

		return array(
			'sku'      => $sku,
			'name'     => '' !== $name ? $name : self::text( $price['name'] ?? '' ),
			'brand'    => self::brand( $price['tradeMark'] ?? '' ),
			'category' => self::category( $price, $fields, $categories ),
			'ean'      => Gtin::best( $codes ),
		) + self::offer( $price ) + array(
			'content' => array(
				'model'    => self::text( $fields['manufacturersName'] ?? '' ),
				'part_no'  => self::text( $fields['manufacturersPartNumber'] ?? '' ),
				'warranty' => null === $element ? null : self::warranty( $element ),
				'weight'   => self::decimal_positive( $fields['mass'] ?? '' ),
				'length'   => self::decimal_positive( $fields['length'] ?? '' ),
				'width'    => self::decimal_positive( $fields['width'] ?? '' ),
				'height'   => self::decimal_positive( $fields['height'] ?? '' ),
				// Each resolution is its own field: the shop imports only the one it mapped, never the other in its place.
				'image'       => '' === $large ? array() : array( $images . rawurlencode( $large ) ),
				'image_small' => '' === $small ? array() : array( $images . rawurlencode( $small ) ),
				'type'     => self::text( $price['group'] ?? '' ),
				'barcodes' => $codes,
			) + ( null === $element ? array() : Source_Fields::xml( $element, 'katalog', $images ) ) + self::price_fields( $price ),
		);
	}

	/**
	 * Fields of a price list row under the price list's source. A row kept from before (without its paths)
	 * gives its attributes and its name and action elements.
	 *
	 * @param array<string, mixed> $price
	 * @return array<string, string|list<string>>
	 */
	private static function price_fields( array $price ): array {
		if ( is_array( $price['cbc_paths'] ?? null ) ) {
			return Source_Fields::data( $price['cbc_paths'], 'cjenik' );
		}

		$out = array();

		foreach ( $price as $name => $value ) {
			$out[ in_array( $name, array( 'name', 'action' ), true ) ? $name : '@' . $name ] = $value;
		}

		return Source_Fields::data( $out, 'cjenik' );
	}

	/**
	 * Price list columns the hub keeps per product. sp is the current price, also during a promotion;
	 * quantityAvailable is pieces, -1 when the item can only be ordered.
	 *
	 * @param array<string, string> $price Price list row.
	 * @return array{price: ?float, retail_price: null, stock: ?int, availability: null, on_sale: bool, on_request: bool}
	 */
	private static function offer( array $price ): array {
		$cost  = self::decimal( $price['sp'] ?? '' );
		$stock = filter_var( $price['quantityAvailable'] ?? '', FILTER_VALIDATE_INT );

		return array(
			'price'        => null !== $cost && $cost > 0 ? $cost : null,
			'retail_price' => null,
			'stock'        => false === $stock ? null : max( 0, $stock ),
			'availability' => null,
			'on_sale'      => '' !== ( $price['action'] ?? '' ),
			'on_request'   => -1 === $stock,
		);
	}

	private static function brand( string $trade_mark ): string {
		$brand = self::text( $trade_mark );
		$maker = trim( (string) preg_replace( self::BRAND_LINES, '', $brand ) );

		return '' !== $maker ? $maker : $brand;
	}

	/**
	 * Subtype id of the product, "group.subtype". The group comes first as its parent.
	 *
	 * @param array<string, string>                                         $price
	 * @param array<string, string>                                         $fields
	 * @param array<string, array{id: string, parent: string, name: string}> $categories
	 */
	private static function category( array $price, array $fields, array &$categories ): string {
		$group   = self::text( $fields['type'] ?? '' );
		$group   = '' !== $group ? $group : self::text( $price['itemTypeKey'] ?? '' );
		$subtype = self::text( $fields['subType'] ?? '' );

		if ( '' === $group ) {
			return '';
		}

		if ( ! isset( $categories[ $group ] ) ) {
			$name                 = self::text( $price['group'] ?? '' );
			$categories[ $group ] = array(
				'id'     => $group,
				'parent' => '',
				'name'   => '' !== $name ? $name : $group,
			);
		}

		if ( '' === $subtype ) {
			return $group;
		}

		$id = $group . '.' . $subtype;

		if ( ! isset( $categories[ $id ] ) ) {
			$name              = self::text( $price['subType'] ?? '' );
			$categories[ $id ] = array(
				'id'     => $id,
				'parent' => $group,
				'name'   => '' !== $name ? $name : $subtype,
			);
		}

		return $id;
	}

	/**
	 * What the shop's mapping takes from item details: the specification table (description) and the
	 * keys of other fields of the answer. Before the shop chose, the wizard's sample wants the table.
	 *
	 * @return array{0: bool, 1: list<string>}
	 */
	private static function needs( int $connection ): array {
		$settings = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $connection ) ), true );
		$fields   = is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();

		if ( array() === ( is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array() ) ) {
			return array( true, array() );
		}

		$specs = '' !== ( $fields['specs'] ?? '' ) && array() !== ( $fields['specs'] ?? '' );

		return array( $specs, Source_Fields::per_item_mapped( $connection, $fields ) );
	}

	/**
	 * Products whose details the shop needs: its choice, or a few for the wizard's sample before it chose.
	 *
	 * @return list<string>
	 */
	private static function wanted( int $connection ): array {
		$in         = Store::available( $connection );
		$settings   = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $connection ) ), true );
		$categories = is_array( $settings['categories'] ?? null ) ? array_values( array_map( 'strval', $settings['categories'] ) ) : array();

		if ( array() === $categories ) {
			$skus = Db::column(
				"SELECT sku FROM {catalog_products}
				WHERE connection_id = ? AND active = 1 AND price IS NOT NULL
				ORDER BY {$in} DESC, ean <> '' DESC, LENGTH(content) DESC
				LIMIT " . self::SAMPLE_ITEMS,
				array( $connection )
			);
		} else {
			[ $where, $params ] = Store::selection( $connection, $categories );

			// Of the choice, only what the shop really shows with this supplier's content: products the
			// import skipped (stock, photo, an existing product left alone), offers on another supplier's
			// product, locked and prices only ones would never show the details. New products come first
			// (never fetched, see due()) as soon as the import created them.
			$shop = Shop_Writer::content_skus( 'microline' );
			$skus = array_values( array_filter( Db::column( "SELECT sku FROM {catalog_products} WHERE {$where} ORDER BY {$in} DESC, sku", $params ), static fn ( $sku ): bool => isset( $shop[ (string) $sku ] ) ) );
		}

		return array_map( 'strval', $skus );
	}

	/**
	 * The wanted products whose details are due (Details::due(): never fetched first, the oldest between). When
	 * the mapping takes fields of the answer besides the table, an item kept from before those were
	 * stored (table, no fields) is due too; an item Microline has no data for is not.
	 *
	 * @param list<string> $wanted
	 * @return list<string>
	 */
	private static function due( array $wanted, bool $raw = false ): array {
		$fetched = array();

		foreach ( array_chunk( $wanted, 1000 ) as $chunk ) {
			$rows = Db::lists(
				'SELECT sku, ' . sprintf( Db::UNIX, 'fetched_at' ) . ', content IS NULL AND specs IS NOT NULL FROM {supplier_items} WHERE supplier = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $chunk ), '?' ) ) . ')',
				array_merge( array( 'microline' ), $chunk )
			);

			foreach ( $rows as [ $sku, $at, $older ] ) {
				$fetched[ (string) $sku ] = $raw && (bool) $older ? 0 : (int) $at;
			}
		}

		return Details::due( 'microline', $wanted, $fetched );
	}

	/**
	 * One answer per item, shared by every connection: its table and all its fields by path, so a new
	 * mapping of another field of the same answer needs no call.
	 *
	 * @param list<array{0: string, 1: string, 2: string, 3: bool}>|null $specs
	 * @param array<string, string|list<string>>|null                    $fields Path => value.
	 */
	private static function remember( string $sku, ?array $specs, ?array $fields = null ): void {
		$json = static fn ( ?array $value ): ?string => null === $value || array() === $value ? null : (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

		Db::run(
			'INSERT INTO {supplier_items} (supplier, sku, specs, content, fetched_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
			ON DUPLICATE KEY UPDATE specs = IF(VALUES(specs) IS NULL AND VALUES(content) IS NULL, specs, VALUES(specs)),
				content = IF(VALUES(specs) IS NULL AND VALUES(content) IS NULL, content, VALUES(content)), fetched_at = VALUES(fetched_at)',
			array( 'microline', $sku, $json( $specs ), $json( $fields ) )
		);
	}

	/**
	 * An item that did not answer keeps what it had and is tried again the next day.
	 */
	private static function postpone( string $sku ): void {
		Db::run(
			'INSERT INTO {supplier_items} (supplier, sku, specs, fetched_at) VALUES (?, ?, NULL, UTC_TIMESTAMP() - INTERVAL ? SECOND)
			ON DUPLICATE KEY UPDATE fetched_at = VALUES(fetched_at)',
			array( 'microline', $sku, Details::postpone( 'microline', $sku ) )
		);
	}

	/**
	 * Specs of every active product of the connection that Microline describes, and the other fields of
	 * its answer when the mapping takes them ($raw).
	 */
	private static function write( int $connection, bool $raw = false ): void {
		$from   = Run::cursor( 'write' );
		$after  = is_string( $from ) ? $from : '';
		$writer = new Spec_Writer( $connection, true );

		try {
			// A page at a time: the specs of a whole catalog do not fit in memory together.
			do {
				Run::boundary(
					'write',
					static function () use ( &$after ): string {
						return $after;
					}
				);

				$rows = Db::lists(
					'SELECT p.sku, i.specs, ' . ( $raw ? 'i.content' : 'NULL' ) . ' FROM {catalog_products} p
					JOIN {supplier_items} i ON i.supplier = ? AND i.sku = p.sku
					WHERE p.connection_id = ? AND p.active = 1 AND (i.specs IS NOT NULL' . ( $raw ? ' OR i.content IS NOT NULL' : '' ) . ') AND p.sku > ?
					ORDER BY p.sku LIMIT 500',
					array( 'microline', $connection, $after )
				);

				foreach ( $rows as [ $sku, $json, $content ] ) {
					$after   = (string) $sku;
					$specs   = json_decode( (string) $json, true );
					$paths   = null === $content ? null : json_decode( (string) $content, true );
					$details = is_array( $paths ) && array() !== $paths ? Source_Fields::data( $paths, Source_Fields::PER_ITEM ) : null;

					if ( ( is_array( $specs ) && array() !== $specs ) || null !== $details ) {
						$writer->set( (string) $sku, is_array( $specs ) ? $specs : array(), $details );
					}
				}
			} while ( 500 === count( $rows ) );

			$writer->finish();
			Run::restart( 'write' );
		} catch ( \Throwable $error ) {
			$writer->abort();

			throw $error;
		}
	}

	/**
	 * Microline's rows as normalized specs. Values are HTML; notes that only link to more details are dropped.
	 *
	 * @param list<array{0: string, 1: string}> $properties
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}> Group, name, value, used for filters.
	 */
	private static function specs( array $properties ): array {
		$specs = array();
		$seen  = array();

		foreach ( $properties as [ $name, $value ] ) {
			$name  = self::text( $name );
			$value = trim( self::text( html_entity_decode( strip_tags( (string) preg_replace( '~<br\s*/?>~i', ', ', $value ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), ' ,' );
			$key   = $name . "\n" . $value;

			if ( '' === $name || '' === $value || isset( $seen[ $key ] ) || str_starts_with( mb_strtolower( $value ), 'više detalja o proizvodu' ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$specs[]      = array( '', $name, $value, false );
		}

		return $specs;
	}

	/**
	 * Warranty in months; the item list gives years.
	 */
	private static function warranty( \DOMElement $element ): ?int {
		foreach ( $element->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement || 'warranty' !== $child->localName ) {
				continue;
			}

			$value = self::decimal( $child->textContent );

			if ( null === $value || $value <= 0 ) {
				return null;
			}

			return (int) round( 'month' === strtolower( $child->getAttribute( 'uom' ) ) ? $value : $value * 12 );
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	private static function codes( string $value ): array {
		return array_values( array_unique( array_filter( preg_split( '/[\s,;\/]+/', $value ) ?: array() ) ) );
	}

	private static function text( string $value ): string {
		$clean = preg_replace( '/\s+/u', ' ', $value );

		return trim( null === $clean ? $value : $clean );
	}

	/**
	 * Microline writes both "398,66" and "223.48".
	 */
	private static function decimal( string $value ): ?float {
		$value = str_replace( array( ' ', "\u{00A0}" ), '', trim( $value ) );

		if ( str_contains( $value, ',' ) ) {
			$value = str_replace( array( '.', ',' ), array( '', '.' ), $value );
		}

		return is_numeric( $value ) ? (float) $value : null;
	}

	private static function decimal_positive( string $value ): ?float {
		$number = self::decimal( $value );

		return null !== $number && $number > 0 ? $number : null;
	}

	private static function number_text( int $number ): string {
		return number_format( $number, 0, ',', '.' );
	}
}
