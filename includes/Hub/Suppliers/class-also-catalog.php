<?php
/**
 * ALSO catalog. The XML holds every product the partner can buy with its purchase price and status;
 * its tree is three English levels without ids, so a category id is a short hash of its English path.
 * With sFTP, stock.txt adds pieces (10 means 10 or more), apoc-hr the Croatian category names and the
 * CNet files the gallery, marketing text and description. Specifications come per product from the
 * datasheets with the SCI number and are shared by all connections through supplier_items.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Details;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Gtin;
use ConnectByCode\Hub\Catalog\Lookup;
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

class Also_Catalog implements Catalog_Source, Specs_By_Choice {

	/**
	 * XML catalog: seconds a download stays fresh, seconds between calls, timeout.
	 * ALSO prepares it for about a minute and answers 5xx for about an hour after a download per customer number.
	 */
	private const CATALOG = array( Also::CATALOG_FRESH, Also::CATALOG_EVERY, Also::CATALOG_TIMEOUT );

	private const CATALOG_ENDPOINT = Also::CATALOG_ENDPOINT;

	/**
	 * sFTP files: key => remote name, seconds a download stays fresh. stock.txt changes hourly, the rest nightly.
	 *
	 * @var array<string, array{0: string, 1: int}>
	 */
	private const SFTP_FILES = array(
		'stock'    => array( 'stock.txt', 1800 ),
		'apoc-en'  => array( 'apoc-en.txt', 43200 ),
		'apoc-hr'  => array( 'apoc-hr.txt', 43200 ),
		'product'  => array( 'cnet-product-en.txt.zip', 43200 ),
		'text'     => array( 'cnet-text-en.txt.zip', 43200 ),
		'resource' => array( 'cnet-resource-en.txt.zip', 43200 ),
	);

	/** ALSO's maker names that carry a company or region suffix. */
	private const BRANDS = array(
		'HP INC.'        => 'HP',
		'TOSHIBA EUROPE' => 'TOSHIBA',
	);

	/** Gallery size per product, and the widest picture taken when ALSO offers several sizes. */
	private const GALLERY = 8;

	private const IMAGE_WIDTH = 1200;

	/** Garantni_rok value that means "no stated warranty". */
	private const NO_WARRANTY = 99;


	/** sFTP files whose columns the shop maps, with their path prefix (CNET) or none (stock). */
	private const SOURCE_FILES = array(
		'stock'    => '',
		'product'  => 'cnet-product-en',
		'text'     => 'cnet-text-en',
		'resource' => 'cnet-resource-en',
	);

	/** Rows of each sFTP file read for its columns before the first refresh. */
	private const SCAN_ROWS = 200;


	/** A specifications run hands the worker back after this many seconds and continues as the next run. */
	private const DETAILS_BUDGET = 120;

	private const DETAILS_TIMEOUT = 30;

	/** Pause between datasheet calls, in microseconds. */
	private const DETAILS_PAUSE = 250000;

	/** Datasheets that did not answer in a row before the run waits. */
	private const DETAILS_FAILURES = 3;

	/** Products described before the shop has chosen anything, for the wizard's sample. */
	private const SAMPLE_ITEMS = 3;

	private const REPORT_EVERY = 500;

	private Also $also;

	public function __construct() {
		$this->also = new Also();
	}

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$have = $this->have_catalog( $connection );

		$stage(
			'products',
			$have ? 20 : 3,
			$have ? 'Čitam preuzeti ALSO katalog…' : 'Preuzimam ALSO katalog. ALSO ga priprema oko minutu…'
		);
		$catalog = $this->catalog( $connection, $credentials );

		if ( Also::has_sftp( $credentials ) ) {
			$stage( 'files', 30, 'Preuzimam zalihu, kategorije, slike i opise sa sFTP-a…' );
		}

		$files = $this->files( $connection, $credentials, array_keys( self::SFTP_FILES ) );

		// Which CNET data this refresh really has. Without sFTP the account has none of it (empty, as always);
		// with sFTP a file that did not come is unknown, so its fields stay out of the content and the shop
		// keeps the photos and texts it has (2.1.4).
		$sftp  = Also::has_sftp( $credentials );
		$known = array(
			'short_description' => ! $sftp || isset( $files['product'] ),
			'description'       => ! $sftp || isset( $files['product'], $files['text'] ),
			'gallery'           => ! $sftp || isset( $files['resource'] ),
		);

		$stage( 'reading', 40, 'Čitam zalihu, kategorije, slike i opise…' );

		$seen_at = Run::seen_at( $connection );

		// The sFTP files (stock, CNET and APOC) whole, as the hub read them; a later slice of the refresh takes
		// the result as it is instead of reading them again.
		[ $stock, $names, $texts, $gallery, $total ] = Run::memo(
			$connection,
			'also-refresh',
			array_merge( array( $catalog ), array_values( $files ) ),
			static fn (): array => array(
				isset( $files['stock'] ) ? self::stock( $files['stock'] ) : array(),
				isset( $files['apoc-en'], $files['apoc-hr'] ) ? self::croatian( $files['apoc-en'], $files['apoc-hr'] ) : array(),
				isset( $files['product'] ) ? self::texts( $files['product'], $files['text'] ?? '' ) : array(),
				isset( $files['resource'] ) ? self::gallery( $files['resource'] ) : array(),
				self::total( $catalog ),
			)
		);

		// Every column of the sFTP files for the shop's own mapping: stock and CNET product and text rows as
		// their raw lines (read again by each slice, small), resource rows in a table (large).
		$rows      = self::source_rows( $files );
		$resources = isset( $files['resource'] ) ? self::resources( $connection, $files['resource'] ) : null;

		$writer     = new Product_Writer( $connection, $seen_at );
		$categories = array();

		// stock.txt carries the time of its export on every row: a new export alone is no change of a product.
		$writer->volatile( array( Source_Fields::id( 'zaliha', 'AvailabilityDate' ), Source_Fields::id( 'zaliha', 'AvailabilityTime' ) ) );
		$done       = 0;

		Run::keep( 'categories', $categories );
		Run::keep( 'done', $done );

		$stage( 'saving', 50, sprintf( 'Spremam artikle… 0 od %s', self::number_text( $total ) ) );

		Xml::each(
			$catalog,
			'viewCustomerDiscount',
			static function ( \DOMElement $element ) use ( $writer, $stock, $names, $texts, $gallery, $rows, $resources, $known, &$categories, &$done, $stage, $total ): void {
				$fields = Xml::fields( $element );
				$sku    = $fields['BrojArtikla'] ?? '';

				if ( '' === $sku ) {
					return;
				}

				$product             = self::product( $sku, $fields, $stock, $names, $texts[ $sku ] ?? null, $gallery[ $sku ] ?? array(), $categories, $element, $known );
				$product['content'] += self::source_fields( $rows[0], $rows[1][ $sku ] ?? array(), null !== $resources ? (array) $resources->offsetGet( $sku ) : array() );
				$writer->add( $product );

				if ( 0 === ++$done % self::REPORT_EVERY ) {
					$stage( 'saving', 50 + (int) ( 45 * $done / max( 1, $total ) ), sprintf( 'Spremam artikle… %s od %s', self::number_text( $done ), self::number_text( max( $total, $done ) ) ) );
				}
			},
			'products'
		);

		$writer->finish();

		$stage( 'finishing', 97, 'Slažem kategorije i brendove…' );
		Store::finish( $connection, $seen_at, array_values( $categories ) );

		// Every row now carries what this refresh read: only the files still missing stay unread.
		Gaps::unread( $connection, $sftp ? self::unread_sources( array_keys( array_diff_key( self::SFTP_FILES, $files ) ) ) : array() );
	}

	/**
	 * Datasheets for the chosen products that have none from the last week, then specs for every product
	 * ALSO describes. Long runs continue as the next run. Without the SCI number there are none.
	 */
	public function refresh_specs( int $connection, array $credentials ): bool {
		if ( '' === ( $credentials['sci'] ?? '' ) ) {
			return false;
		}

		$wanted   = self::wanted( $connection );
		$due      = self::due( $wanted );
		$started  = time();
		$fetched  = 0;
		$failures = 0;
		$wait     = 0;
		$stop     = null;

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
				$sheet    = $this->also->datasheet( $credentials, $sku, self::DETAILS_TIMEOUT );
				$failures = 0;

				self::remember( $sku, null === $sheet ? null : self::specs( $sheet ) );
			} catch ( Retry_Later $later ) {
				// The supplier's pause or a backoff: what was fetched is written, the rest goes on later.
				$wait = max( 5, $later->seconds );
				break;
			} catch ( Supplier_Error $error ) {
				// A refusal (SCI 403) stops the run; datasheets read so far are written, saved ones stay.
				if ( ! $error->retry ) {
					$stop = $error;
					break;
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

		self::write( $connection );

		if ( null !== $stop ) {
			throw $stop;
		}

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
	 * Purchase price and status from the XML, pieces from stock.txt when sFTP is set.
	 */
	public function refresh_offers( int $connection, array $credentials ): int {
		$catalog = $this->catalog( $connection, $credentials );
		$files   = $this->files( $connection, $credentials, array( 'stock' ) );
		$stock   = isset( $files['stock'] ) ? self::stock( $files['stock'] ) : array();
		$writer   = new Offer_Writer( $connection );
		$registry = new Field_Registry( $connection );

		Xml::each(
			$catalog,
			'viewCustomerDiscount',
			static function ( \DOMElement $element ) use ( $writer, $stock, $registry ): void {
				$fields = Xml::fields( $element );
				$sku    = $fields['BrojArtikla'] ?? '';

				if ( '' !== $sku ) {
					$raw = Source_Fields::xml( $element, 'katalog' );

					$writer->set( $sku, self::offer( $sku, $fields, $stock ), $raw );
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
			'name'              => 'Opis artikla',
			'price'             => 'Nabavna cijena bez PDV-a',
			'stock'             => 'Zaliha u komadima, 10 znači 10 i više (uz sFTP)',
			'ean'               => '',
			'brand'             => '',
			'image'             => 'Slika iz kataloga',
			'gallery'           => 'Galerija slika (CNET, uz sFTP)',
			'description'       => 'Marketinški opis na engleskom (uz sFTP)',
			'short_description' => 'Kratki opis na engleskom (uz sFTP)',
			'specs'             => 'Specifikacije (uz SCI broj)',
			'part_no'           => 'Kataloški broj proizvođača',
			'warranty'          => '',
		);
	}

	/**
	 * @return array<string, list<array{0: string, 1: string}>> See Microline_Catalog::origins().
	 */
	public function origins(): array {
		return array(
			'sku'         => array( array( 'katalog', 'BrojArtikla' ) ),
			'name'        => array( array( 'katalog', 'Opis' ), array( 'katalog', 'Naziv' ) ),
			'price'       => array( array( 'katalog', 'NetoPrice' ) ),
			// The pieces of stock.txt only (2.1.8). The catalog's Status is a field of its own (text), mapped
			// to the stock status on its own: two different data, never one field under the other's name.
			'stock'       => array( array( 'zaliha', 'AvailableQuantity' ) ),
			'ean'         => array( array( 'katalog', 'EAN_Code' ) ),
			'brand'       => array( array( 'katalog', 'Proizvodjac' ) ),
			'image'       => array( array( 'katalog', 'image' ) ),
			'gallery'           => array( array( 'cnet', 'cnet-resource-en/URI' ) ),
			'description'       => array( array( 'cnet', 'cnet-text-en/Text' ) ),
			'short_description' => array( array( 'cnet', 'cnet-product-en/Description' ) ),
			'specs'             => array( array( 'sci', 'tr.mspec' ) ),
			'part_no'     => array( array( 'katalog', 'Klasifikacija' ) ),
			'warranty'    => array( array( 'katalog', 'Garantni_rok' ) ),
		);
	}

	public function sources( array $credentials ): array {
		return array(
			'katalog' => array( 'Katalog', 'receiveXML_API' ),
		) + ( Also::has_sftp( $credentials ) ? array(
			'zaliha' => array( 'Zaliha', 'stock.txt' ),
			'cnet'   => array( 'CNET', 'cnet-*-en.txt.zip' ),
		) : array() ) + ( '' !== ( $credentials['sci'] ?? '' ) ? array( 'sci' => array( 'SCI', 'datasheet' ) ) : array() );
	}

	public function scan_fields( int $connection, Field_Registry $registry ): bool {
		if ( ! $registry->xml( Files::path( $connection, Also::CATALOG_FILE ), 'viewCustomerDiscount', static fn ( \DOMElement $item ): array => Source_Fields::xml( $item, 'katalog' ) ) ) {
			return false;
		}

		// The sFTP files already on disk: their columns, from the first rows of each.
		foreach ( self::SOURCE_FILES as $key => $base ) {
			$file = Files::path( $connection, 'also-' . $key . '.txt' );

			if ( ! is_file( $file ) ) {
				continue;
			}

			$seen = 0;

			foreach ( self::rows( $file ) as $row ) {
				$registry->see( 'stock' === $key ? Source_Fields::data( $row, 'zaliha' ) : Source_Fields::data( array( $base => array( $row ) ), 'cnet' ) );

				if ( ++$seen >= self::SCAN_ROWS ) {
					break;
				}
			}
		}

		$registry->save();

		return true;
	}

	/**
	 * Every column of stock.txt and of the CNET product and text files by product, as the files name them,
	 * so the shop can map any of them (Source_Fields). A row stays its raw line until its product is
	 * written; the derived fields above stay as they are.
	 *
	 * @param array<string, string> $files
	 * @return array{0: array<string, list<string>>, 1: array<string, array<string, string>>} Columns by
	 *         part, raw lines by product and part.
	 */
	private static function source_rows( array $files ): array {
		$heads = array();
		$lines = array();
		$texts = array();

		foreach ( array( 'stock' => 'zaliha', 'product' => 'cnet-product-en', 'text' => 'cnet-text-en' ) as $key => $name ) {
			foreach ( isset( $files[ $key ] ) ? self::rows( $files[ $key ] ) : array() as $row ) {
				$heads[ $name ] ??= array_keys( $row );
				$line              = implode( "\t", $row );

				if ( 'text' === $key ) {
					$texts[ trim( $row['ID'] ?? '' ) ] = $line;
					continue;
				}

				$sku = trim( $row['ProductID'] ?? '' );

				if ( '' !== $sku ) {
					$lines[ $sku ][ $name ] = $line;
				}
			}
		}

		// The product's marketing text by its MarketingTextID; one line serves every product that names it.
		$id = array_search( 'MarketingTextID', $heads['cnet-product-en'] ?? array(), true );

		if ( false !== $id && array() !== $texts ) {
			foreach ( $lines as $sku => $parts ) {
				$text = trim( explode( "\t", $parts['cnet-product-en'] ?? '' )[ $id ] ?? '' );

				if ( '' !== $text && isset( $texts[ $text ] ) ) {
					$lines[ $sku ]['cnet-text-en'] = $texts[ $text ];
				}
			}
		}

		return array( $heads, $lines );
	}

	/**
	 * CNET resource rows by product in a lookup table (the file keeps a product's rows together).
	 */
	private static function resources( int $connection, string $file ): Lookup {
		return Lookup::of(
			$connection,
			'also-resource',
			$file,
			static function ( Lookup $lookup ) use ( $file ): void {
				$sku  = '';
				$list = array();

				foreach ( self::rows( $file ) as $row ) {
					$code = trim( $row['ProductID'] ?? '' );

					if ( $code !== $sku && '' !== $sku ) {
						$lookup->put( $sku, $list );
						$list = array();
					}

					$sku    = $code;
					$list[] = $row;
				}

				if ( '' !== $sku ) {
					$lookup->put( $sku, $list );
				}
			}
		);
	}

	/**
	 * @param array<string, list<string>>       $heads     Columns of each part (source_rows()).
	 * @param array<string, string>             $lines     A product's raw stock, CNET product and text lines.
	 * @param list<array<string, string>>       $resources Its CNET resource rows.
	 * @return array<string, string|list<string>>
	 */
	private static function source_fields( array $heads, array $lines, array $resources ): array {
		$rows = array();

		foreach ( $lines as $name => $line ) {
			$cells         = explode( "\t", $line );
			$rows[ $name ] = array_combine( $heads[ $name ], array_slice( array_pad( $cells, count( $heads[ $name ] ), '' ), 0, count( $heads[ $name ] ) ) );
		}

		$cnet = array_intersect_key( $rows, array_flip( array( 'cnet-product-en', 'cnet-text-en' ) ) ) + ( array() !== $resources ? array( 'cnet-resource-en' => $resources ) : array() );

		return ( isset( $rows['zaliha'] ) ? Source_Fields::data( $rows['zaliha'], 'zaliha' ) : array() ) + ( array() !== $cnet ? Source_Fields::data( $cnet, 'cnet' ) : array() );
	}

	/**
	 * Pictures are public.
	 */
	public function private_image_hosts(): array {
		return array();
	}

	public function fetch_image( array $credentials, string $url, string $path ): void {
		throw new Supplier_Error( 'no_image', 'ALSO slike su javne.' );
	}

	private static function later_message( int $wait ): string {
		return sprintf( 'Novi dohvat s ALSO-a kreće za %d min. Nastavljam automatski.', max( 1, (int) ceil( $wait / 60 ) ) );
	}

	private function have_catalog( int $connection ): bool {
		[ $fresh ] = self::CATALOG;
		$path      = Files::path( $connection, Also::CATALOG_FILE );

		return Files::fresh( $path, $fresh );
	}

	/**
	 * Path of a fresh XML catalog: reused while it is recent, downloaded otherwise.
	 *
	 * @param array<string, string> $credentials
	 * @throws Retry_Later
	 * @throws Supplier_Error
	 */
	private function catalog( int $connection, array $credentials ): string {
		[ $fresh, , $timeout ] = self::CATALOG;

		$path = Files::path( $connection, Also::CATALOG_FILE );

		// Reused only while recent and of the same account (the mark the check writes); a file of another
		// customer number, or an unfinished .part, is never read as this account's catalog.
		if ( Files::fresh( $path, $fresh ) && Also::owns( $path, $credentials ) ) {
			return $path;
		}

		try {
			Calls::run( Also::catalog_call( $credentials ), fn (): int => $this->also->download_catalog( $credentials, $path, $timeout ) );
			file_put_contents( $path . '.customer', (string) ( $credentials['customer'] ?? '' ) );
		} catch ( Supplier_Error $error ) {
			if ( 'supplier_busy' === $error->reason ) {
				$again = max( Also::catalog_wait( $credentials ), 60 );

				throw new Retry_Later( $again, self::later_message( $again ) );
			}

			throw $error;
		} catch ( Retry_Later $later ) {
			throw new Retry_Later( $later->seconds, self::later_message( $later->seconds ) );
		}

		return $path;
	}

	/**
	 * sFTP files by key => local path. Stale ones arrive in one session; while sFTP is unreachable the
	 * earlier copies serve, and a file the account never had stays out together with its data.
	 *
	 * @param array<string, string> $credentials
	 * @param list<string>          $keys
	 * @return array<string, string>
	 * @throws Supplier_Error When sFTP refuses the login.
	 */
	private function files( int $connection, array $credentials, array $keys ): array {
		if ( ! Also::has_sftp( $credentials ) ) {
			// Without sFTP the account has none of these files: nothing is unread (CNET fields are empty, as in V1).
			if ( count( $keys ) === count( self::SFTP_FILES ) ) {
				Gaps::note( $connection, array() );
			}

			return array();
		}

		$paths = array();
		$stale = array();

		foreach ( $keys as $key ) {
			[ $remote, $fresh ] = self::SFTP_FILES[ $key ];

			$path          = Files::path( $connection, 'also-' . $key . '.txt' );
			$paths[ $key ] = $path;

			if ( ! Files::fresh( $path, $fresh ) ) {
				$stale[ $remote ] = $path;
			}
		}

		$missing = array();

		if ( array() !== $stale ) {
			try {
				// A file the account does not have stays out, unknown: its fields are left out of the content.
				$missing = $this->also->download_files( $credentials, $stale );
			} catch ( Supplier_Error $error ) {
				if ( ! $error->retry ) {
					throw $error;
				}

				// While sFTP is unreachable the earlier copies serve, as on the hub. With no earlier copy at all
				// (the first refresh, e.g. right after the move from the old hub) the catalog waits: without the
				// CNET gallery and stock.txt it would replace the shop's photos and quantities, so absence counts
				// only when the account surely has no such file.
				foreach ( $stale as $path ) {
					if ( ! is_file( $path ) ) {
						throw new Retry_Later( 900, 'ALSO sFTP trenutačno nije dostupan, a zaliha, slike i opisi još nisu preuzeti. Katalog se osvježava kad sFTP odgovori.' );
					}
				}
			}
		}

		$have = array_filter( $paths, 'is_file' );
		$gaps = array();

		// Files that are not here at all (an earlier copy serves while one does not come again).
		foreach ( array_diff_key( $paths, $have ) as $key => $path ) {
			$remote          = self::SFTP_FILES[ $key ][0];
			$gaps[ $remote ] = $missing[ $remote ] ?? 'unknown';
		}

		// Only the catalog refresh asks for every file; the price refresh (stock.txt alone) says nothing of the others.
		if ( count( $keys ) === count( self::SFTP_FILES ) ) {
			Gaps::note( $connection, $gaps );
			// A source that did not come is unread from now on; one that came again only after the whole catalog
			// is written with it (refresh()), so no row stripped earlier ever reads as "none".
			Gaps::unread( $connection, array_merge( Gaps::unread_of( $connection ), self::unread_sources( array_keys( array_diff_key( $paths, $have ) ) ) ) );
		}

		return $have;
	}

	/**
	 * Sources a missing sFTP file leaves unread: any CNET file makes CNET unknown, stock.txt the stock.
	 *
	 * @param list<string> $missing File keys.
	 * @return list<string>
	 */
	private static function unread_sources( array $missing ): array {
		$sources = array();

		if ( array() !== array_intersect( $missing, array( 'product', 'text', 'resource' ) ) ) {
			$sources[] = 'cnet';
		}

		if ( in_array( 'stock', $missing, true ) ) {
			$sources[] = 'zaliha';
		}

		return $sources;
	}

	/**
	 * Upgrade to 2.1.4: 2.1.3 stored the CNET fields of a file that did not come as empty, so the shop read
	 * "no photos" and removed them. Each ALSO connection's stored content loses those fields while their file
	 * is not here, so they are unknown until a refresh brings it (the shop keeps what it shows).
	 */
	public static function forget_unknown(): void {
		$fields = array(
			'resource' => array( 'gallery' ),
			'product'  => array( 'short_description', 'description' ),
			'text'     => array( 'description' ),
		);

		foreach ( Db::column( "SELECT id FROM {connections} WHERE supplier = 'also'" ) as $connection ) {
			$drop = array();

			foreach ( $fields as $key => $names ) {
				if ( ! is_file( Files::path( (int) $connection, 'also-' . $key . '.txt' ) ) ) {
					$drop = array_merge( $drop, $names );
				}
			}

			$drop = array_values( array_unique( $drop ) );

			if ( array() === $drop ) {
				continue;
			}

			// The fields left out are unknown until a refresh reads CNET whole, never "none".
			Gaps::unread( (int) $connection, array_merge( Gaps::unread_of( (int) $connection ), array( 'cnet' ) ) );

			// Valid JSON only: JSON_REMOVE gives NULL for anything else, and a row is never emptied.
			Db::run(
				'UPDATE {catalog_products} SET content = JSON_REMOVE(content, ' . implode( ', ', array_fill( 0, count( $drop ), '?' ) ) . ') WHERE connection_id = ? AND JSON_VALID(content)',
				array_merge( array_map( static fn ( string $name ): string => '$.' . $name, $drop ), array( (int) $connection ) )
			);
		}
	}

	/**
	 * Products in the catalog, from the root element.
	 */
	private static function total( string $file ): int {
		$head = (string) file_get_contents( $file, false, null, 0, 1024 );

		return 1 === preg_match( '#<RecroKatalog\b[^>]*\bItemsCollected="(\d+)"#', $head, $match ) ? (int) $match[1] : 0;
	}

	/**
	 * @param array<string, string>                                         $fields     XML row.
	 * @param array<string, int>                                            $stock      Pieces by product.
	 * @param array<string, string>                                         $names      Croatian name by English path key.
	 * @param array{0: string, 1: string}|null                              $text       Description and marketing text.
	 * @param list<string>                                                  $gallery
	 * @param array<string, array{id: string, parent: string, name: string}> $categories Tree so far, by id.
	 * @param array<string, bool>                                           $known      CNET fields this refresh has.
	 * @return array<string, mixed>
	 */
	private static function product( string $sku, array $fields, array $stock, array $names, ?array $text, array $gallery, array &$categories, \DOMElement $element, array $known = array() ): array {
		$codes    = self::codes( $fields['EAN_Code'] ?? '' );
		$name     = self::text( $fields['Opis'] ?? '' );
		$picture  = self::text( $fields['image'] ?? '' );
		$category = self::category( $fields, $names, $categories );

		return array(
			'sku'      => $sku,
			'name'     => '' !== $name ? $name : self::text( $fields['Naziv'] ?? '' ),
			'brand'    => self::brand( $fields['Proizvodjac'] ?? '' ),
			'category' => $category,
			'ean'      => Gtin::best( $codes ),
		) + self::offer( $sku, $fields, $stock ) + array(
			'content' => self::without(
				array(
					'part_no'           => self::text( $fields['Klasifikacija'] ?? '' ),
					'warranty'          => self::warranty( $fields['Garantni_rok'] ?? '' ),
					'description'       => null === $text || '' === $text[1] ? '' : '<p>' . htmlspecialchars( $text[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</p>',
					'short_description' => null === $text ? '' : $text[0],
					// The catalog picture and the CNET gallery are separate fields: only what the shop mapped is imported.
					'image'             => str_starts_with( $picture, 'http' ) ? array( $picture ) : array(),
					'gallery'           => $gallery,
					'type'              => '' === $category ? '' : $categories[ $category ]['name'],
					'barcodes'          => $codes,
				),
				array_keys( array_filter( $known, static fn ( bool $have ): bool => ! $have ) )
			) + Source_Fields::xml( $element, 'katalog' ),
		);
	}

	/**
	 * Content without the fields whose file did not come (unknown, never empty).
	 *
	 * @param array<string, mixed> $content
	 * @param list<string>         $unknown
	 * @return array<string, mixed>
	 */
	private static function without( array $content, array $unknown ): array {
		return array() === $unknown ? $content : array_diff_key( $content, array_flip( $unknown ) );
	}

	/**
	 * NetoPrice is the partner's price after the discount. Status is "Raspoloživo" or "Na upit";
	 * stock.txt, when present, gives pieces up to 10.
	 *
	 * @param array<string, string> $fields
	 * @param array<string, int>    $stock
	 * @return array{price: ?float, retail_price: null, stock: ?int, availability: int, on_sale: bool, on_request: bool}
	 */
	private static function offer( string $sku, array $fields, array $stock ): array {
		$cost     = self::decimal( $fields['NetoPrice'] ?? '' );
		$qty      = $stock[ $sku ] ?? null;
		$status   = mb_strtolower( self::text( $fields['Status'] ?? '' ) );
		$on_hand  = null !== $qty && $qty > 0;

		return array(
			'price'        => null !== $cost && $cost > 0 ? $cost : null,
			'retail_price' => null,
			'stock'        => $qty,
			'availability' => 'raspoloživo' === $status ? 1 : 0,
			'on_sale'      => false,
			'on_request'   => 'na upit' === $status && ! $on_hand,
		);
	}

	private static function brand( string $maker ): string {
		$brand = self::text( $maker );

		return self::BRANDS[ $brand ] ?? $brand;
	}

	/**
	 * Deepest category of the product. Each level's id is a hash of its English path, its name Croatian
	 * when apoc-hr has it.
	 *
	 * @param array<string, string>                                         $fields
	 * @param array<string, string>                                         $names
	 * @param array<string, array{id: string, parent: string, name: string}> $categories
	 */
	private static function category( array $fields, array $names, array &$categories ): string {
		$path   = array();
		$parent = '';

		foreach ( array( 'WEB_NadGrupa', 'WEB_Grupa', 'WEB_Podgrupa' ) as $level ) {
			$name = self::text( $fields[ $level ] ?? '' );

			if ( '' === $name ) {
				continue;
			}

			$path[] = $name;
			$key    = self::path_key( $path );
			$id     = substr( hash( 'sha1', $key ), 0, 12 );

			if ( ! isset( $categories[ $id ] ) ) {
				$categories[ $id ] = array(
					'id'     => $id,
					'parent' => $parent,
					'name'   => $names[ $key ] ?? $name,
				);
			}

			$parent = $id;
		}

		return $parent;
	}

	/**
	 * @param list<string> $path
	 */
	private static function path_key( array $path ): string {
		return mb_strtolower( implode( ' > ', $path ) );
	}

	/**
	 * Croatian category names by English path key. Both apoc files share the category numbers (IDN);
	 * level 0 is ALSO's root.
	 *
	 * @return array<string, string>
	 */
	private static function croatian( string $english, string $croatian ): array {
		$croatian_names = array();

		foreach ( self::rows( $croatian ) as $row ) {
			$croatian_names[ $row['CategoryIDN'] ?? '' ] = self::text( $row['CategoryText'] ?? '' );
		}

		$nodes = array();

		foreach ( self::rows( $english ) as $row ) {
			$nodes[ $row['CategoryIDN'] ?? '' ] = array( $row['ParentCategoryIDN'] ?? '', self::text( $row['CategoryText'] ?? '' ), (int) ( $row['CategoryLevel'] ?? 0 ) );
		}

		$names = array();

		foreach ( $nodes as $idn => $node ) {
			if ( $node[2] < 1 || '' === ( $croatian_names[ $idn ] ?? '' ) ) {
				continue;
			}

			$path = array();

			for ( $step = $idn; isset( $nodes[ $step ] ) && $nodes[ $step ][2] >= 1 && count( $path ) < 8; $step = $nodes[ $step ][0] ) {
				array_unshift( $path, $nodes[ $step ][1] );
			}

			$names[ self::path_key( $path ) ] = $croatian_names[ $idn ];
		}

		return $names;
	}

	/**
	 * Pieces by product; ALSO caps the number at 10.
	 *
	 * @return array<string, int>
	 */
	private static function stock( string $file ): array {
		$stock = array();

		foreach ( self::rows( $file ) as $row ) {
			$sku      = trim( $row['ProductID'] ?? '' );
			$quantity = filter_var( trim( $row['AvailableQuantity'] ?? '' ), FILTER_VALIDATE_INT );

			if ( '' !== $sku && false !== $quantity ) {
				$stock[ $sku ] = max( 0, $quantity );
			}
		}

		return $stock;
	}

	/**
	 * CNet description and marketing text by product.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function texts( string $products, string $texts ): array {
		$found = array();
		$wants = array();

		foreach ( self::rows( $products ) as $row ) {
			$sku = trim( $row['ProductID'] ?? '' );

			if ( '' === $sku ) {
				continue;
			}

			$text          = trim( $row['MarketingTextID'] ?? '' );
			$found[ $sku ] = array( self::text( $row['Description'] ?? '' ), $text );

			if ( '' !== $text ) {
				$wants[ $text ] = '';
			}
		}

		if ( '' !== $texts && array() !== $wants ) {
			foreach ( self::rows( $texts ) as $row ) {
				$id = trim( $row['ID'] ?? '' );

				if ( isset( $wants[ $id ] ) ) {
					$wants[ $id ] = self::text( $row['Text'] ?? '' );
				}
			}
		}

		foreach ( $found as $sku => $text ) {
			$found[ $sku ][1] = $wants[ $text[1] ] ?? '';
		}

		return $found;
	}

	/**
	 * Gallery by product: front shot first, then other shots, usage and package views. Each picture
	 * comes in several sizes; the widest up to IMAGE_WIDTH wins, or the smallest above it.
	 *
	 * @return array<string, list<string>>
	 */
	private static function gallery( string $file ): array {
		$best  = array();
		$order = 0;

		foreach ( self::rows( $file ) as $row ) {
			$url = trim( $row['URI'] ?? '' );

			if ( ! str_starts_with( strtolower( trim( $row['MimeType'] ?? '' ) ), 'image/' ) || ! str_starts_with( $url, 'https://' ) ) {
				continue;
			}

			$sku   = trim( $row['ProductID'] ?? '' );
			$image = trim( $row['ImageID'] ?? '' );
			$image = '' !== $image ? $image : trim( $row['ResourceID'] ?? '' );
			$width = (int) ( $row['Width'] ?? 0 );

			if ( '' === $sku || '' === $image ) {
				continue;
			}

			$current = $best[ $sku ][ $image ] ?? null;

			if ( null === $current ) {
				$best[ $sku ][ $image ] = array( self::shot( $row['Description'] ?? '' ), $order++, $width, $url );
			} elseif ( self::wider( $width, $current[2] ) ) {
				$best[ $sku ][ $image ][2] = $width;
				$best[ $sku ][ $image ][3] = $url;
			}
		}

		$gallery = array();

		foreach ( $best as $sku => $images ) {
			usort( $images, static fn ( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );

			$gallery[ (string) $sku ] = array_slice( array_column( $images, 3 ), 0, self::GALLERY );
		}

		return $gallery;
	}

	private static function wider( int $width, int $current ): bool {
		if ( $current > self::IMAGE_WIDTH ) {
			return $width < $current;
		}

		return $width > $current && $width <= self::IMAGE_WIDTH;
	}

	private static function shot( string $description ): int {
		$description = strtolower( self::text( $description ) );

		return match ( true ) {
			'product shot front' === $description          => 0,
			str_starts_with( $description, 'product shot' ) => 1,
			str_starts_with( $description, 'usage' )        => 2,
			str_starts_with( $description, 'package' )      => 3,
			default                                         => 4,
		};
	}

	/**
	 * Rows of an ALSO text file: tab separated, one record per line, the first line names the columns.
	 *
	 * @return \Generator<int, array<string, string>>
	 */
	private static function rows( string $file ): \Generator {
		$handle = fopen( $file, 'rb' );

		if ( false === $handle ) {
			return;
		}

		try {
			$header = null;
			$count  = 0;

			while ( false !== ( $line = fgets( $handle ) ) ) {
				$cells = explode( "\t", rtrim( $line, "\r\n" ) );

				if ( null === $header ) {
					$header = array_map( static fn ( string $name ): string => trim( $name, " \u{FEFF}" ), $cells );
					continue;
				}

				$cells = array_slice( array_pad( $cells, count( $header ), '' ), 0, count( $header ) );

				yield array_combine( $header, $cells );

				if ( 0 === ++$count % 5000 ) {
					Worker::alive();
				}
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Products whose datasheet the shop needs: its choice, or a few for the wizard's sample before it chose.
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
			$shop = Shop_Writer::content_skus( 'also' );
			$skus = array_values( array_filter( Db::column( "SELECT sku FROM {catalog_products} WHERE {$where} ORDER BY {$in} DESC, sku", $params ), static fn ( $sku ): bool => isset( $shop[ (string) $sku ] ) ) );
		}

		return array_map( 'strval', $skus );
	}

	/**
	 * The wanted products whose datasheet is due (Details::due(): never fetched first, the oldest between).
	 *
	 * @param list<string> $wanted
	 * @return list<string>
	 */
	private static function due( array $wanted ): array {
		$fetched = array();

		foreach ( array_chunk( $wanted, 1000 ) as $chunk ) {
			$rows = Db::lists(
				'SELECT sku, ' . sprintf( Db::UNIX, 'fetched_at' ) . ' FROM {supplier_items} WHERE supplier = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $chunk ), '?' ) ) . ')',
				array_merge( array( 'also' ), $chunk )
			);

			foreach ( $rows as [ $sku, $at ] ) {
				$fetched[ (string) $sku ] = (int) $at;
			}
		}

		return Details::due( 'also', $wanted, $fetched );
	}

	/**
	 * @param list<array{0: string, 1: string, 2: string, 3: bool}>|null $specs
	 */
	private static function remember( string $sku, ?array $specs ): void {
		Db::run(
			'INSERT INTO {supplier_items} (supplier, sku, specs, fetched_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
			ON DUPLICATE KEY UPDATE specs = COALESCE(VALUES(specs), specs), fetched_at = VALUES(fetched_at)',
			// An empty answer keeps the datasheet the item had: the shop never loses valid details to it.
			array( 'also', $sku, null === $specs || array() === $specs ? null : json_encode( $specs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) )
		);
	}

	/**
	 * A datasheet that did not answer keeps what it had and is tried again the next day.
	 */
	private static function postpone( string $sku ): void {
		Db::run(
			'INSERT INTO {supplier_items} (supplier, sku, specs, fetched_at) VALUES (?, ?, NULL, UTC_TIMESTAMP() - INTERVAL ? SECOND)
			ON DUPLICATE KEY UPDATE fetched_at = VALUES(fetched_at)',
			array( 'also', $sku, Details::postpone( 'also', $sku ) )
		);
	}

	/**
	 * Specs of every active product of the connection that ALSO describes.
	 */
	private static function write( int $connection ): void {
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
					'SELECT p.sku, i.specs FROM {catalog_products} p
					JOIN {supplier_items} i ON i.supplier = ? AND i.sku = p.sku
					WHERE p.connection_id = ? AND p.active = 1 AND i.specs IS NOT NULL AND p.sku > ?
					ORDER BY p.sku LIMIT 500',
					array( 'also', $connection, $after )
				);

				foreach ( $rows as [ $sku, $json ] ) {
					$after = (string) $sku;
					$specs = json_decode( (string) $json, true );

					if ( is_array( $specs ) && array() !== $specs ) {
						$writer->set( (string) $sku, $specs );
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
	 * The datasheet's "Product Properties" rows. The first row repeats the product name and stays out.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}> Group, name, value, used for filters.
	 */
	private static function specs( string $html ): array {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );

		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$class = static fn ( string $name ): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$name} ')";
		$xpath = new \DOMXPath( $document );
		$rows  = $xpath->query( '//tr[' . $class( 'mspec' ) . ' and not(' . $class( 'sectionHead' ) . ')]' );
		$specs = array();
		$seen  = array();

		foreach ( false === $rows ? array() : $rows as $row ) {
			$name  = $xpath->query( './td[' . $class( 'name' ) . ']', $row )->item( 0 );
			$value = $xpath->query( './td[' . $class( 'value' ) . ']', $row )->item( 0 );

			if ( ! $name instanceof \DOMElement || ! $value instanceof \DOMElement ) {
				continue;
			}

			foreach ( iterator_to_array( $value->getElementsByTagName( 'br' ) ) as $break ) {
				$break->parentNode?->replaceChild( $document->createTextNode( ', ' ), $break );
			}

			$label = self::text( $name->textContent );
			$text  = trim( self::text( $value->textContent ), ' ,' );
			$key   = $label . "\n" . $text;

			if ( '' === $label || '' === $text || 'product description' === strtolower( $label ) || isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$specs[]      = array( '', $label, $text, false );
		}

		return $specs;
	}

	/**
	 * Months; 99 and empty mean none stated.
	 */
	private static function warranty( string $value ): ?int {
		$months = filter_var( trim( $value ), FILTER_VALIDATE_INT );

		return false === $months || $months <= 0 || self::NO_WARRANTY === $months ? null : $months;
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
	 * ALSO writes a decimal point.
	 */
	private static function decimal( string $value ): ?float {
		$value = str_replace( array( ' ', "\u{00A0}" ), '', trim( $value ) );

		return is_numeric( $value ) ? (float) $value : null;
	}

	private static function number_text( int $number ): string {
		return number_format( $number, 0, ',', '.' );
	}
}
