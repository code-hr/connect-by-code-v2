<?php
/**
 * One supplier file the shop pointed at: HTTPS, FTP or SFTP, as JSON, XML or CSV.
 * Nothing here knows a particular supplier. The column names come from the file.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Codes;
use ConnectByCode\Hub\Catalog\Field_Names;
use ConnectByCode\Hub\Catalog\Images;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Host_Keys;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Size;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Hub\Xml;
use ConnectByCode\Vendor\phpseclib3\Net\SFTP;

defined( 'ABSPATH' ) || exit;

class Custom_File {

	/** libcurl CURLE_USE_SSL_FAILED (PHP has no constant for it): the FTP server refused TLS. */
	private const TLS_REFUSED = 64;

	/** The catalog's http(s) address while a refresh builds products: relative picture paths resolve against it. */
	public static string $base = '';

	/** Source of the file being read, for the ids of its inner fields (Source_Fields): katalog or cjenik. */
	public static string $source = 'katalog';


	/** One file may not fill the disk. */

	public const CATALOG = 'custom-catalog.body';

	public const FRESH = 'custom-catalog.fresh';

	public const OFFERS = 'custom-offers.body';

	public const TIMEOUT = 900;

	/** Columns that can be the same article under a different name, such as ProductCode and WIC. */
	private const CODES = array( 'sku', 'id', 'code', 'sifra', 'article', 'itemid', 'mpn', 'productcode', 'artikl', 'wic', 'item', 'artno' );

	/** @var (callable(int, int): void)|null */
	private static $on_bytes = null;

	private static float $bytes_at = 0;

	/**
	 * A second file was given, and it is not the catalog itself.
	 *
	 * @param array<string, string> $credentials
	 */
	public static function has_offers( array $credentials ): bool {
		$mode = (string) ( $credentials['mode'] ?? 'link' );

		if ( 'ftp' === $mode ) {
			$path = trim( (string) ( $credentials['offers_path'] ?? '' ) );

			return '' !== $path && $path !== trim( (string) ( $credentials['catalog_path'] ?? '' ) );
		}

		$url = trim( (string) ( $credentials['offers_url'] ?? '' ) );

		return '' !== $url && $url !== trim( (string) ( $credentials['url'] ?? '' ) );
	}

	/**
	 * The key pair that joins a source to the catalog, found by values: the pair whose codes overlap most
	 * (2.1.8). A pair that only shares a name is no join. When another pair joins nearly as many records
	 * (90 %), the join is not clear and none is chosen: the shop picks it. Of pairs equally good, the one
	 * with the same name on both sides is chosen.
	 *
	 * @param list<string> $catalog
	 * @param list<string> $offers
	 * @param Codes        $codes Code values of both files.
	 * @return array{catalog: string, offers: string}
	 */
	public static function join_pair( array $catalog, array $offers, Codes $codes ): array {
		$none    = array(
			'catalog' => '',
			'offers'  => '',
		);
		$options = self::join_options( $codes );

		if ( array() === $options ) {
			return $none;
		}

		$best = $options[0]['hits'];
		$band = array_values( array_filter( $options, static fn ( array $option ): bool => $option['hits'] * 10 >= $best * 9 ) );

		if ( 1 === count( $band ) ) {
			return array_intersect_key( $band[0], $none );
		}

		$same = array_values( array_filter( $band, static fn ( array $option ): bool => $option['catalog'] === $option['offers'] ) );

		if ( 1 === count( $same ) && $same[0]['hits'] === $best ) {
			return array_intersect_key( $same[0], $none );
		}

		return $none;
	}

	/**
	 * Key pairs whose values overlap, the most first: each pair joins at least half of the smaller side's
	 * codes, or 20.
	 *
	 * @return list<array{catalog: string, offers: string, hits: int}>
	 */
	public static function join_options( Codes $codes ): array {
		$present = $codes->present();
		$counts  = $codes->hits();
		$sizes   = $codes->sizes();
		$options = array();

		foreach ( array_keys( $present[0] ) as $left ) {
			foreach ( array_keys( $present[1] ) as $right ) {
				$found = $counts[ $left ][ $right ] ?? 0;
				$least = min( $sizes[0][ $left ] ?? 0, $sizes[1][ $right ] ?? 0 );

				if ( $found <= 0 || $found < min( 20, max( 1, (int) ceil( $least / 2 ) ) ) ) {
					continue;
				}

				$options[] = array(
					'catalog' => (string) $left,
					'offers'  => (string) $right,
					'hits'    => $found,
				);
			}
		}

		usort(
			$options,
			static fn ( array $a, array $b ): int => array( $b['hits'], (int) ( $b['catalog'] === $b['offers'] ), $a['catalog'], $a['offers'] ) <=> array( $a['hits'], (int) ( $a['catalog'] === $a['offers'] ), $b['catalog'], $b['offers'] )
		);

		return array_slice( $options, 0, 10 );
	}

	/**
	 * A stored probe join: one shared name, or a catalog column plus the price-file column.
	 *
	 * @param mixed $join
	 * @return array{catalog: string, offers: string}
	 */
	public static function stored_join( mixed $join ): array {
		if ( is_string( $join ) && '' !== $join ) {
			$key = self::key( $join );

			return array(
				'catalog' => $key,
				'offers'  => $key,
			);
		}

		if ( ! is_array( $join ) ) {
			return array(
				'catalog' => '',
				'offers'  => '',
			);
		}

		return array(
			'catalog' => self::key( (string) ( $join['catalog'] ?? '' ) ),
			'offers'  => self::key( (string) ( $join['offers'] ?? '' ) ),
		);
	}

	/**
	 * Values of the code columns of one row that can join the two files.
	 *
	 * @param array<string, string> $row
	 * @return array<string, string>
	 */
	public static function codes( array $row ): array {
		$codes = array();

		foreach ( $row as $key => $value ) {
			$key = (string) $key;

			if ( ! is_scalar( $value ) || ! self::code_like( $key ) ) {
				continue;
			}

			// Text as it is: leading zeros and letters stay, so 0123 never joins 123.
			$value = trim( (string) $value );

			if ( '' !== $value && strlen( $value ) <= 64 ) {
				$codes[ $key ] = $value;
			}
		}

		return $codes;
	}

	/**
	 * Whether a column may hold a record's code: a known code name, or a name with id, code, sku, šifra,
	 * article, item, ref, EAN and the like (ProductID, ArticleID, ItemCode, Ref). Names and texts never.
	 */
	public static function code_like( string $key ): bool {
		if ( in_array( $key, self::CODES, true ) ) {
			return true;
		}

		if ( 1 === preg_match( '/(name|naziv|opis|desc|title|text|url|image|slika|price|cijena)/', $key ) ) {
			return false;
		}

		return 1 === preg_match( '/(^id|id$|_id_|^ref$|^ref_|referen|code|kod|sku|sifra|artikl|article|artno|partno|item|ean|gtin|barcode|mpn|upc|ident)/', $key );
	}

	/**
	 * One joined article: the first catalog row whose code is in the price file, plus that price row.
	 * Without a join, the first catalog row. Values are short text for the preview window.
	 *
	 * @param array{catalog: string, offers: string} $pair
	 * @param Codes                                  $offer_ids Codes of the price file's join column.
	 * @return list<array{key: string, value: string}>
	 */
	public static function joined_preview( string $catalog, string $offers, array $pair, Codes $offer_ids ): array {
		$catalog_key = (string) ( $pair['catalog'] ?? '' );
		$offers_key  = (string) ( $pair['offers'] ?? '' );
		$found       = null;
		$id          = '';
		$any         = $offer_ids->any();

		self::scan(
			$catalog,
			static function ( array $row ) use ( &$found, &$id, $catalog_key, $offer_ids, $any ): bool {
				if ( '' === $catalog_key || ! $any ) {
					$found = $row;

					return false;
				}

				$code = trim( (string) ( $row[ $catalog_key ] ?? '' ) );

				if ( '' !== $code && isset( $offer_ids[ $code ] ) ) {
					$found = $row;
					$id    = $code;

					return false;
				}

				return true;
			}
		);

		if ( ! is_array( $found ) ) {
			return array();
		}

		if ( '' !== $id && '' !== $offers && is_file( $offers ) ) {
			$extra = null;

			self::scan(
				$offers,
				static function ( array $row ) use ( &$extra, $id, $offers_key ): bool {
					if ( trim( (string) ( $row[ $offers_key ] ?? '' ) ) === $id ) {
						$extra = $row;

						return false;
					}

					return true;
				}
			);

			if ( is_array( $extra ) ) {
				$found = $found + $extra;
			}
		}

		return self::preview( $found );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<array{key: string, value: string}>
	 */
	public static function preview( array $row ): array {
		$out = array();

		foreach ( $row as $key => $value ) {
			$name = self::key( (string) $key );

			if ( '' === $name ) {
				continue;
			}

			$out[] = array(
				'key'   => $name,
				'value' => self::preview_text( $value ),
			);

			if ( count( $out ) >= 80 ) {
				break;
			}
		}

		return $out;
	}

	private static function preview_text( mixed $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();

			foreach ( $value as $part ) {
				if ( is_scalar( $part ) ) {
					$parts[] = (string) $part;
				}
			}

			$value = implode( ', ', $parts );
		}

		if ( is_bool( $value ) ) {
			$value = $value ? 'da' : 'ne';
		}

		$text = is_scalar( $value ) ? strip_tags( (string) $value ) : '';
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );

		return mb_strlen( $text ) > 300 ? mb_substr( $text, 0, 300 ) . '…' : $text;
	}

	/**
	 * The whole catalog or price file, on disk. A zip is unpacked in place.
	 *
	 * @param array<string, string>          $credentials
	 * @param string                         $kind catalog or offers.
	 * @param (callable(int, int): void)|null $on_bytes Downloaded bytes and the file size, when the server sends one.
	 */
	public static function pull( array $credentials, string $kind, string $dest, ?callable $on_bytes = null ): void {
		$part            = $dest . '.part';
		self::$on_bytes  = $on_bytes;
		self::$bytes_at  = 0;

		try {
			self::transfer( $credentials, $kind, $part );
			self::guard( $part );
			self::unpack( $part );

			if ( is_file( $dest ) ) {
				unlink( $dest );
			}

			rename( $part, $dest );
			chmod( $dest, 0600 );
		} catch ( \Throwable $error ) {
			if ( is_file( $part ) ) {
				unlink( $part );
			}

			throw $error;
		} finally {
			self::$on_bytes = null;
		}
	}

	/**
	 * Keys and row count, one product at a time. The callback sees each row and nothing is kept.
	 * Returning false from the callback stops the read.
	 *
	 * @param (callable(array<string, string>): bool)|null $on
	 * @return array{keys: list<string>, count: int}
	 */
	public static function scan( string $path, ?callable $on = null, string $pass = '' ): array {
		if ( ! is_file( $path ) ) {
			throw new Supplier_Error( 'empty', 'Katalog nije preuzet.' );
		}

		$keys  = array();
		$count = 0;

		if ( '' !== $pass ) {
			Run::keep( $pass . ':keys', $keys );
			Run::keep( $pass . ':count', $count );
		}
		$emit  = static function ( array $row ) use ( &$keys, &$count, $on ): void {
			if ( array() === $row ) {
				return;
			}

			++$count;

			foreach ( array_keys( $row ) as $key ) {
				$keys[ $key ] = true;
			}

			if ( null !== $on && false === $on( $row ) ) {
				throw new Scan_Stop();
			}

			if ( 0 === $count % 2000 ) {
				Worker::alive();
			}
		};

		$head  = ltrim( (string) file_get_contents( $path, false, null, 0, 64 ), "\xEF\xBB\xBF \t\r\n" );
		$first = '' === $head ? '' : $head[0];

		try {
			if ( '{' === $first || '[' === $first ) {
				self::json_each( $path, $emit, $pass );
			} elseif ( '<' === $first ) {
				self::xml_each( $path, $emit, $pass );
			} else {
				self::csv_each( $path, $emit, $pass );
			}
		} catch ( Scan_Stop $stopped ) {
			unset( $stopped );
		}

		if ( 0 === $count ) {
			throw new Supplier_Error( 'empty', 'U katalogu nema proizvoda. Provjeri adresu i oblik datoteke.' );
		}

		$list = array_keys( $keys );
		sort( $list );

		return array(
			'keys'  => $list,
			'count' => $count,
		);
	}

	/**
	 * One product at a time, with the raw node so a mapped key can be read as a table.
	 * JSON passes the decoded item, XML the product element, CSV the same row.
	 *
	 * @param callable(array<string, string>, mixed): void $on
	 */
	public static function visit( string $path, callable $on, string $pass = '' ): void {
		if ( ! is_file( $path ) ) {
			throw new Supplier_Error( 'empty', 'Katalog nije preuzet.' );
		}

		$head  = ltrim( (string) file_get_contents( $path, false, null, 0, 64 ), "\xEF\xBB\xBF \t\r\n" );
		$first = '' === $head ? '' : $head[0];

		if ( '{' === $first || '[' === $first ) {
			$count = 0;

			self::json_each(
				$path,
				static function ( array $row, mixed $raw = null ) use ( $on, &$count ): void {
					$on( $row, is_array( $raw ) ? $raw : $row );

					if ( 0 === ++$count % 2000 ) {
						Worker::alive();
					}
				},
				$pass
			);

			return;
		}

		if ( '<' === $first ) {
			self::xml_visit( $path, $on, $pass );

			return;
		}

		self::scan(
			$path,
			static function ( array $row ) use ( $on ): void {
				$on( $row, $row );
			},
			$pass
		);
	}

	/**
	 * Name and value pairs from one mapped key. Empty when the value is not a table.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function pairs_of( mixed $raw, string $key ): array {
		$key = self::key( $key );

		if ( '' === $key ) {
			return array();
		}

		if ( $raw instanceof \DOMElement ) {
			foreach ( $raw->childNodes as $child ) {
				if ( $child instanceof \DOMElement && self::key( $child->localName ) === $key ) {
					return self::element_pairs( $child );
				}
			}

			return array();
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		foreach ( $raw as $name => $value ) {
			if ( self::key( (string) $name ) === $key ) {
				return self::value_pairs( $value );
			}
		}

		return array();
	}

	/**
	 * Name and value pairs from rows of a source, one specification per row (name and value columns).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function record_pairs( array $rows ): array {
		return array() === $rows ? array() : self::value_pairs( array_values( $rows ) );
	}

	/**
	 * Rows of "naziv: vrijednost". A single line, or HTML, is not a table.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function text_pairs( string $text ): array {
		return self::line_pairs( $text );
	}

	/**
	 * @param list<string> $keys
	 * @return array{sku: string, name: string, price: string, category: string, brand: string, stock: string}
	 */
	public static function guess( array $keys, array $first = array() ): array {
		// Names in Croatian, English and Slovenian first (a clear best only); the older lists fill the rest.
		$named = Field_Names::roles( $keys, $first );
		$roles = array(
			'sku'      => array( 'sku', 'id', 'code', 'sifra', 'article', 'itemid', 'mpn', 'productcode', 'artikl', 'wic' ),
			'name'     => array( 'name', 'title', 'productname', 'naziv', 'label', 'opis' ),
			'price'    => array( 'price', 'cost', 'cijena', 'nabavna', 'wholesale', 'vpc' ),
			'category' => array( 'category', 'categories', 'producttype', 'grupa', 'kategorija', 'group', 'rubrika' ),
			'brand'    => array( 'brand', 'manufacturer', 'vendor', 'vendor_name', 'proizvodjac', 'marka' ),
			'stock'    => array( 'stock', 'quantity', 'qty', 'zaliha', 'inventory', 'available', 'avail' ),
		);
		$guess = array(
			'sku'      => '',
			'name'     => '',
			'price'    => '',
			'category' => '',
			'brand'    => '',
			'stock'    => '',
		);

		foreach ( $roles as $role => $names ) {
			$best = 99;

			if ( '' !== $named[ $role ] ) {
				$guess[ $role ] = $named[ $role ];
				continue;
			}

			foreach ( $keys as $key ) {
				$at = array_search( $key, $names, true );

				if ( false !== $at && $at < $best ) {
					$guess[ $role ] = $key;
					$best           = $at;
				}
			}
		}

		if ( '' === $guess['sku'] ) {
			foreach ( $keys as $key ) {
				if ( str_contains( $key, 'sku' ) || str_ends_with( $key, 'id' ) ) {
					$guess['sku'] = $key;
					break;
				}
			}
		}

		return $guess;
	}

	/**
	 * @param array<string, string> $row
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @return array{sku: string, name: string, brand: string, category: string, ean: string, price: ?float, retail_price: ?float, stock: ?int, availability: ?int, on_sale: bool, on_request: bool, content: array<string, mixed>}|null
	 */
	public static function product( array $row, array $map ): ?array {
		// One value of a mapped column. Joined rows that disagree give a list: never one of them picked,
		// the value is unknown (2.1.8).
		$own = is_string( $row['cbc_own'] ?? null ) ? $row['cbc_own'] : '';
		unset( $row['cbc_own'] );

		$one = static function ( string $key ) use ( $row ): string {
			$value = '' === $key ? '' : ( $row[ $key ] ?? '' );

			return is_array( $value ) ? '' : trim( (string) $value );
		};

		if ( '' !== $map['sku'] ) {
			$sku = $one( $map['sku'] );

			if ( '' === $sku ) {
				return null;
			}
		} else {
			$sku = '' !== $own ? $own : substr( hash( 'sha256', (string) json_encode( $row ) ), 0, 16 );
		}

		$name = $one( $map['name'] );

		if ( '' === $name ) {
			$name = $sku;
		}

		$price     = '' !== $map['price'] ? self::money( $one( $map['price'] ) ) : null;
		$has_stock = '' !== $map['stock'];
		$stock     = $has_stock
			? self::stock( $one( $map['stock'] ) )
			: array(
				'stock'        => null,
				'availability' => 1,
			);
		$brand = $one( $map['brand'] );
		$ean   = self::ean( $row );
		$text  = $has_stock ? self::availability_text( $one( $map['stock'] ) ) : array( 'on_request' => false );

		// Every column stays its own field: a picture comes only from the column the shop mapped (Images::urls()
		// splits lists), relative picture paths are made absolute against the catalog's own address.
		$content = '' === self::$base ? $row : array_map( static fn ( $value ) => is_string( $value ) ? Images::absolute( $value, self::$base ) : $value, $row );

		return array(
			'sku'          => $sku,
			'name'         => $name,
			'brand'        => $brand,
			'category'     => '',
			'ean'          => $ean,
			'price'        => $price,
			'retail_price' => null,
			'stock'        => $stock['stock'],
			'availability' => $stock['availability'],
			'on_sale'      => false,
			'on_request'   => $text['on_request'],
			'content'      => $content,
		);
	}

	/**
	 * Category id of the leaf, or '' when the value is empty.
	 *
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 */
	public static function leaf( string $raw, array &$tree ): string {
		$parts  = preg_split( '/\s*[>|\/]\s*/u', trim( $raw ) ) ?: array();
		$parts  = array_values( array_filter( array_map( 'trim', $parts ), static fn ( string $part ): bool => '' !== $part ) );
		$parent = '';
		$path   = array();

		foreach ( $parts as $part ) {
			$path[] = $part;
			$id     = substr( hash( 'sha256', implode( "\n", $path ) ), 0, 16 );

			$tree[ $id ] = array(
				'id'     => $id,
				'parent' => $parent,
				'name'   => mb_substr( $part, 0, 255 ),
			);
			$parent      = $id;
		}

		return $parent;
	}

	public static function key( string $name ): string {
		$name = strtolower( trim( $name ) );
		$name = (string) preg_replace( '/[^a-z0-9_\-]/', '', $name );

		return substr( $name, 0, 64 );
	}

	/**
	 * One source file through the call gate. The call is the file itself (address or server and path),
	 * so every connection reading it shares one limit; no interval is confirmed for an own supplier.
	 *
	 * @param array<string, string> $credentials
	 */
	private static function transfer( array $credentials, string $kind, string $dest ): void {
		$mode = (string) ( $credentials['mode'] ?? 'link' );

		if ( ! in_array( $mode, array( 'link', 'cert', 'ftp' ), true ) ) {
			$mode = 'link';
		}

		if ( 'ftp' === $mode ) {
			$path = 'offers' === $kind ? trim( (string) ( $credentials['offers_path'] ?? '' ) ) : '';

			if ( '' === $path ) {
				$path = trim( (string) ( $credentials['catalog_path'] ?? '' ) );
			}

			$host = strtolower( trim( (string) ( $credentials['host'] ?? '' ) ) );

			Calls::run(
				self::source_call( $credentials, $host, $host . ':' . (int) ( $credentials['port'] ?? 22 ) . '/' . ltrim( $path, '/' ) ),
				static fn () => self::remote( $credentials, $path, $dest )
			);

			return;
		}

		$which = 'offers' === $kind && '' !== trim( (string) ( $credentials['offers_url'] ?? '' ) ) ? 'offers_url' : 'url';
		$url   = trim( (string) ( $credentials[ $which ] ?? '' ) );
		$parts = (array) wp_parse_url( $url );

		Calls::run(
			self::source_call( $credentials, strtolower( (string) ( $parts['host'] ?? '' ) ), isset( $parts['scheme'], $parts['host'] ) ? self::without_user( $parts ) : $url ),
			static fn () => self::http( $credentials, $which, $dest )
		);
	}

	/**
	 * @param array<string, string> $credentials
	 * @return array<string, mixed>
	 */
	private static function source_call( array $credentials, string $host, string $location ): array {
		return Calls::call( 'custom', $credentials, 'source:' . substr( hash( 'sha256', $location ), 0, 40 ), 0, $host );
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function http( array $credentials, string $which, string $dest ): void {
		$url   = trim( (string) ( $credentials[ $which ] ?? '' ) );
		$parts = parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new Supplier_Error( 'url', 'Adresa kataloga nije ispravna.' );
		}

		$scheme = strtolower( (string) $parts['scheme'] );

		if ( 'sftp' === $scheme ) {
			self::sftp_file(
				(string) $parts['host'],
				isset( $parts['port'] ) ? (int) $parts['port'] : 22,
				'' !== (string) ( $credentials['user'] ?? '' ) ? (string) $credentials['user'] : rawurldecode( (string) ( $parts['user'] ?? '' ) ),
				'' !== (string) ( $credentials['password'] ?? '' ) ? (string) $credentials['password'] : rawurldecode( (string) ( $parts['pass'] ?? '' ) ),
				(string) ( $parts['path'] ?? '' ),
				$dest
			);

			return;
		}

		if ( ! in_array( $scheme, array( 'https', 'http', 'ftp', 'ftps' ), true ) ) {
			throw new Supplier_Error( 'url', 'Adresa mora biti HTTPS, FTP, FTPS ili SFTP.' );
		}

		$options = array();
		$files   = array();
		$auth    = (string) ( $credentials['auth'] ?? 'none' );
		$mode    = (string) ( $credentials['mode'] ?? 'link' );

		if ( 'cert' === $mode ) {
			$files   = Certificate::write(
				array(
					'cert' => (string) ( $credentials['cert'] ?? '' ),
					'key'  => (string) ( $credentials['key'] ?? '' ),
					'ca'   => (string) ( $credentials['ca'] ?? '' ),
				)
			);
			$options = array(
				CURLOPT_SSLCERTTYPE => 'PEM',
				CURLOPT_SSLCERT     => $files['cert'],
				CURLOPT_SSLKEY      => $files['key'],
			);

			if ( '' !== $files['ca'] ) {
				$options[ CURLOPT_CAINFO ] = $files['ca'];
			}
		}

		if ( 'basic' === $auth && '' !== (string) ( $credentials['user'] ?? '' ) ) {
			$options[ CURLOPT_USERPWD ] = $credentials['user'] . ':' . (string) ( $credentials['password'] ?? '' );
		} elseif ( '' !== (string) ( $parts['user'] ?? '' ) && in_array( $auth, array( 'embedded', 'none', '' ), true ) ) {
			$options[ CURLOPT_USERPWD ] = rawurldecode( (string) $parts['user'] ) . ':' . rawurldecode( (string) ( $parts['pass'] ?? '' ) );
		}

		if ( 'header' === $auth && '' !== (string) ( $credentials['header'] ?? '' ) ) {
			$options[ CURLOPT_HTTPHEADER ] = array( $credentials['header'] . ': ' . (string) ( $credentials['token'] ?? '' ) );
		}

		if ( 'ftp' === $scheme || 'ftps' === $scheme ) {
			$user     = (string) strstr( (string) ( $options[ CURLOPT_USERPWD ] ?? '' ) . ':', ':', true );
			$options += 'ftps' === $scheme ? self::ftp_tls( 'login' ) : self::ftp_tls( $user );
		}

		// A login, a header key, a client certificate or an address that carries its access (the query of
		// "Pristup je u linku") is never sent over plain HTTP without the source's own consent.
		$secret = 'cert' === $mode || isset( $options[ CURLOPT_USERPWD ] ) || isset( $options[ CURLOPT_HTTPHEADER ] ) || ( 'none' !== $auth && '' !== (string) ( $parts['query'] ?? '' ) );

		try {
			self::http_save( self::without_user( $parts ), $dest, $options, $secret, 'yes' === (string) ( $credentials['plain'] ?? '' ) );
		} finally {
			if ( array() !== $files ) {
				Certificate::delete( $files );
			}
		}
	}

	/**
	 * One source file into $dest. An http address is tried over HTTPS first (same host, path and query); plain
	 * HTTP only when the server has no HTTPS, and with a login only by the source's consent. Redirects are
	 * followed up to Net::MAX_REDIRECTS, each target checked like the address itself (Net::hop()): never from
	 * HTTPS back to HTTP, and a login never to another server. Only the final successful answer stays in
	 * $dest for the parser; a redirect's own body never does.
	 *
	 * @param array<int, mixed> $options
	 */
	private static function http_save( string $url, string $dest, array $options, bool $secret = false, bool $plain = false ): void {
		$options[ Net::progress() ] = static function ( $curl, $total, $now ): int {
			self::bytes( (int) $total, (int) $now );

			return 0;
		};

		if ( in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'ftp', 'ftps' ), true ) ) {
			self::answer( Net::ftp( $url, $dest, $options, self::TIMEOUT ) );

			return;
		}

		$secure = self::secure( $url );
		$known  = '' !== $secure ? (string) get_transient( self::https_key( $url ) ) : '';

		if ( '' !== $secure && 'no' !== $known ) {
			$answer = self::web( $secure, $dest, $options, $secret, true );

			if ( null !== $answer ) {
				set_transient( self::https_key( $url ), 'yes', 30 * DAY_IN_SECONDS );
				self::answer( $answer );

				return;
			}

			set_transient( self::https_key( $url ), 'no', DAY_IN_SECONDS );
		}

		if ( $secret && ! $plain && 'http' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			throw new Supplier_Error( 'insecure', 'Adresa nije dostupna preko HTTPS-a, a preko nešifriranog HTTP-a pristupni podaci se ne šalju bez dozvole. Ako dobavljač nudi samo HTTP, u izvoru za „Nešifrirani HTTP” odaberi „Dopusti” i ponovno testiraj vezu.' );
		}

		self::answer( (array) self::web( $url, $dest, $options, $secret, false ) );
	}

	/**
	 * The HTTPS twin of an http address on the scheme's own port: same host, path and query. '' for anything else.
	 */
	private static function secure( string $url ): string {
		$parts = (array) wp_parse_url( $url );

		if ( 'http' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) || ( isset( $parts['port'] ) && 80 !== (int) $parts['port'] ) ) {
			return '';
		}

		unset( $parts['port'] );
		$parts['scheme'] = 'https';

		return self::without_user( $parts );
	}

	/**
	 * Remembers per server whether its HTTPS answered, so an HTTP-only server is not tried on every refresh.
	 */
	private static function https_key( string $url ): string {
		return 'cbc_https_' . md5( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * Fetches with the checked redirects. On a trial of HTTPS ($trial) null means the server has no usable
	 * HTTPS for this address: no connection, a broken certificate, a redirect back to HTTP, or an answer that
	 * is neither the file nor a refused login.
	 *
	 * @param array<int, mixed> $options
	 * @return array<string, mixed>|null
	 */
	private static function web( string $url, string $dest, array $options, bool $secret, bool $trial ): ?array {
		for ( $hop = 0; ; $hop++ ) {
			$response = Net::download( $url, $dest, $options, self::TIMEOUT );
			$status   = (int) $response['status'];

			if ( 0 !== (int) $response['errno'] ) {
				return $trial ? null : $response;
			}

			if ( ! in_array( $status, Net::REDIRECTS, true ) ) {
				return ! $trial || ( $status >= 200 && $status < 300 ) || in_array( $status, array( 401, 403 ), true ) ? $response : null;
			}

			if ( $hop >= Net::MAX_REDIRECTS ) {
				throw new Supplier_Error( 'url', sprintf( 'Dobavljač preusmjerava ovu adresu više od %d puta. Upiši konačnu adresu kataloga.', Net::MAX_REDIRECTS ) );
			}

			$location = trim( (string) ( $response['location'] ?? '' ) );

			if ( '' === $location ) {
				if ( $trial ) {
					return null;
				}

				self::answer( $response );
			}

			$next     = Net::hop( $url, $location );
			$from     = (array) wp_parse_url( $url );
			$to       = (array) wp_parse_url( '' !== $next ? $next : (string) \WP_Http::make_absolute_url( $location, $url ) );
			$scheme   = strtolower( (string) ( $to['scheme'] ?? '' ) );
			$host     = strtolower( (string) ( $to['host'] ?? '' ) );

			if ( '' === $next ) {
				if ( 'http' === $scheme && 'https' === strtolower( (string) ( $from['scheme'] ?? '' ) ) ) {
					if ( $trial ) {
						return null;
					}

					throw new Supplier_Error( 'insecure', 'Dobavljač preusmjerava HTTPS adresu na nešifrirani HTTP. Connect se s HTTPS-a ne vraća na HTTP.' );
				}

				throw new Supplier_Error( 'url', 'Dobavljač preusmjerava ovu adresu na adresu koja nije dopuštena' . ( '' !== $host && in_array( $scheme, array( 'http', 'https' ), true ) ? ' (' . $scheme . '://' . $host . ')' : '' ) . '. Upiši konačnu adresu kataloga.' );
			}

			$same = strtolower( (string) ( $from['host'] ?? '' ) ) === $host;

			// The login was made for this server: another one never gets it (the target alone, scheme and host, is named).
			if ( ! $same && $secret ) {
				throw new Supplier_Error( 'url', 'Dobavljač preusmjerava ovu adresu na drugi poslužitelj (' . $scheme . '://' . $host . '). Pristupni podaci se ne šalju drugom poslužitelju; upiši konačnu adresu kataloga.' );
			}

			// The same file moved to HTTPS on the same server keeps its query (the access in the link) when the
			// server's redirect leaves it out.
			if ( $same && 'https' === $scheme && 'http' === strtolower( (string) ( $from['scheme'] ?? '' ) ) && (string) ( $to['path'] ?? '/' ) === (string) ( $from['path'] ?? '/' ) && empty( $to['query'] ) && ! empty( $from['query'] ) ) {
				$next .= '?' . $from['query'];
			}

			$url = $next;
		}
	}

	/**
	 * What the final answer means: the file, or the reason it is not one.
	 *
	 * @param array<string, mixed> $response
	 */
	private static function answer( array $response ): void {
		$errno  = (int) $response['errno'];
		$status = (int) $response['status'];

		if ( self::TLS_REFUSED === $errno ) {
			throw new Supplier_Error( 'insecure', 'FTP poslužitelj ne podržava šifriranu vezu (FTPS), pa se pristupni podaci ne šalju. Koristi FTPS ili SFTP.' );
		}

		if ( 0 !== $errno ) {
			throw new Supplier_Error( 'supplier_offline', 'Katalog se ne da preuzeti. Provjeri adresu i pristup.', true );
		}

		if ( in_array( $status, array( 401, 403 ), true ) ) {
			throw new Supplier_Error( 'rejected', 'Dobavljač je odbio pristup katalogu. Provjeri adresu i prijavu.' );
		}

		if ( $status >= 500 ) {
			throw new Supplier_Error( 'supplier_offline', 'Dobavljač javlja grešku na svom serveru.', true );
		}

		// A redirect without a target, or one that is not followed: its body is no catalog.
		if ( $status >= 300 && $status < 400 ) {
			throw new Supplier_Error( 'url', 'Dobavljač preusmjerava ovu adresu bez valjanog odredišta. Upiši konačnu adresu kataloga.' );
		}

		if ( $status >= 400 || ( $status > 0 && $status < 200 ) ) {
			throw new Supplier_Error( 'rejected', 'Dobavljač je odbio pristup katalogu (' . $status . '). Provjeri adresu i pristup.' );
		}
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function remote( array $credentials, string $path, string $dest ): void {
		$host = strtolower( trim( (string) ( $credentials['host'] ?? '' ) ) );
		$port = (int) ( $credentials['port'] ?? 22 );
		$user = (string) ( $credentials['user'] ?? '' );
		$pass = (string) ( $credentials['password'] ?? '' );

		if ( $port <= 0 ) {
			$port = 22;
		}

		if ( '' === $path ) {
			throw new Supplier_Error( 'url', 'Upiši putanju kataloga.' );
		}

		if ( 21 === $port || 990 === $port ) {
			self::http_save(
				( 990 === $port ? 'ftps://' : 'ftp://' ) . $host . ':' . $port . '/' . ltrim( $path, '/' ),
				$dest,
				array( CURLOPT_USERPWD => $user . ':' . $pass ) + self::ftp_tls( 990 === $port ? 'login' : $user )
			);

			return;
		}

		self::sftp_file( $host, $port, $user, $pass, $path, $dest );
	}

	private static function sftp_file( string $host, int $port, string $user, string $password, string $path, string $dest ): void {
		if ( '' === $path || '/' === $path ) {
			throw new Supplier_Error( 'url', 'Upiši putanju datoteke na poslužitelju.' );
		}

		$ip = Net::address( $host );

		if ( '' === $ip ) {
			throw new Supplier_Error( 'supplier_offline', 'Poslužitelj se ne javlja.', true );
		}

		require_once CBC_PATH . 'vendor/autoload.php';

		Calls::guard();

		try {
			$client  = new SFTP( $ip, $port, 30 );
			$offered = Net::fingerprint( (string) $client->getServerPublicHostKey() );
		} catch ( \Throwable $error ) {
			throw new Supplier_Error( 'supplier_offline', 'Poslužitelj se ne javlja.', true );
		}

		try {
			Host_Keys::check( $host, $port, $offered );
		} catch ( Supplier_Error $error ) {
			$client->disconnect();

			throw $error;
		}

		Calls::sent(); // The login goes to the server.

		try {
			$logged = $client->login( $user, $password );
		} catch ( \Throwable $error ) {
			throw new Supplier_Error( 'supplier_offline', 'Poslužitelj se ne javlja.', true );
		}

		if ( ! $logged ) {
			$client->disconnect();

			throw new Supplier_Error( 'rejected', 'Poslužitelj nije prihvatio korisničko ime ili lozinku.' );
		}

		try {
			$size  = $client->filesize( $path );
			$known = is_numeric( $size ) && (int) $size > 0 ? (int) $size : 0;
			$watch = Size::watch( $dest );

			Size::ensure( $dest, $known );

			// phpseclib cannot be told to stop, so the watch throws out of the transfer.
			$ok = $client->get(
				$path,
				$dest,
				0,
				Size::MAX + 1,
				static function ( $offset ) use ( $known, $watch ): void {
					self::bytes( $known, (int) $offset );

					$error = $watch( $known, (int) $offset );

					if ( null !== $error ) {
						throw $error;
					}
				}
			);
		} finally {
			$client->disconnect();
		}

		if ( ! $ok ) {
			if ( is_file( $dest ) ) {
				unlink( $dest );
			}

			throw new Supplier_Error( 'supplier_offline', 'Datoteka se ne da preuzeti. Provjeri putanju.', true );
		}

		chmod( $dest, 0600 );
	}

	/**
	 * Tells the check how many bytes have arrived, at most once a second until the file is complete.
	 */
	private static function bytes( int $total, int $now ): void {
		Worker::alive();

		if ( null === self::$on_bytes || $total <= 0 || $now <= 0 ) {
			return;
		}

		$time = microtime( true );

		if ( $now < $total && ( $time - self::$bytes_at ) < 1 ) {
			return;
		}

		self::$bytes_at = $time;
		( self::$on_bytes )( $total, $now );
	}

	private static function guard( string $path ): void {
		$size = is_file( $path ) ? filesize( $path ) : false;

		if ( false === $size || 0 === $size ) {
			throw new Supplier_Error( 'empty', 'Dobavljač je vratio prazan katalog.' );
		}

		if ( $size > Size::MAX ) {
			throw Size::big();
		}
	}

	/**
	 * Replaces a zip with the catalog file inside it.
	 */
	private static function unpack( string $path ): void {
		$head = (string) file_get_contents( $path, false, null, 0, 4 );

		if ( ! str_starts_with( $head, 'PK' ) ) {
			return;
		}

		if ( ! class_exists( \ZipArchive::class ) ) {
			throw new Supplier_Error( 'format', 'Zip katalog se ne da otvoriti.' );
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			throw new Supplier_Error( 'format', 'Zip katalog se ne da otvoriti.' );
		}

		$pick     = '';
		$fallback = '';

		for ( $index = 0; $index < $zip->numFiles; $index++ ) {
			$name = (string) $zip->getNameIndex( $index );

			if ( str_ends_with( $name, '/' ) ) {
				continue;
			}

			if ( '' === $fallback ) {
				$fallback = $name;
			}

			$lower = strtolower( $name );

			foreach ( array( '.xml', '.json', '.csv', '.txt' ) as $ext ) {
				if ( str_ends_with( $lower, $ext ) ) {
					$pick = $name;
					break 2;
				}
			}
		}

		if ( '' === $pick ) {
			$pick = $fallback;
		}

		if ( '' === $pick ) {
			$zip->close();

			throw new Supplier_Error( 'empty', 'U zip datoteci nema kataloga.' );
		}

		$stat   = $zip->statName( $pick );
		$source = $zip->getStream( $pick );
		$raw    = $path . '.raw';

		try {
			if ( false === $source ) {
				throw new Supplier_Error( 'format', 'Zip katalog se ne da otvoriti.' );
			}

			Size::ensure( $raw, is_array( $stat ) ? (int) ( $stat['size'] ?? 0 ) : 0 );
			Size::unpack( $source, $raw, (int) filesize( $path ) );
		} catch ( \Throwable $error ) {
			$zip->close();

			throw $error;
		}

		$zip->close();
		unlink( $path );
		rename( $raw, $path );
		chmod( $path, 0600 );
	}

	/**
	 * @param callable(array<string, string>): void $emit
	 */
	private static function json_each( string $path, callable $emit, string $pass = '' ): void {
		$cursor = '' === $pass ? null : Run::cursor( $pass );

		if ( true === $cursor ) {
			return;
		}

		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new Supplier_Error( 'format', 'JSON katalog se ne da pročitati.' );
		}

		// A later slice goes on right after the last item read: between items of the product array.
		if ( is_array( $cursor ) ) {
			fseek( $handle, (int) $cursor['offset'] );
		}

		$reader = self::json_reader( $handle, is_array( $cursor ) ? (int) $cursor['offset'] : 0 );

		try {
			if ( is_array( $cursor ) ) {
				self::json_array( $reader, $emit, $pass );

				return;
			}

			$reader['skip']();
			$char = $reader['peek']();

			if ( '[' === $char ) {
				$reader['read']();
				self::json_array( $reader, $emit, $pass );

				return;
			}

			if ( '{' !== $char ) {
				throw new Supplier_Error( 'format', 'JSON katalog se ne da pročitati.' );
			}

			$reader['read']();

			$depth   = 1;
			$in      = false;
			$escape  = false;
			$key     = '';
			$collect = false;
			$want    = array(
				'products' => true,
				'items'    => true,
				'data'     => true,
				'results'  => true,
				'catalog'  => true,
			);

			while ( null !== ( $char = $reader['read']() ) ) {
				if ( $in ) {
					if ( $escape ) {
						$escape = false;
						continue;
					}

					if ( '\\' === $char ) {
						$escape = true;
						continue;
					}

					if ( '"' === $char ) {
						$in = false;
						continue;
					}

					if ( $collect ) {
						$key .= $char;
					}

					continue;
				}

				if ( '"' === $char ) {
					$in      = true;
					$collect = 1 === $depth;
					$key     = '';
					continue;
				}

				if ( '{' === $char || '[' === $char ) {
					++$depth;
					continue;
				}

				if ( '}' === $char || ']' === $char ) {
					--$depth;

					if ( $depth <= 0 ) {
						break;
					}

					continue;
				}

				if ( 1 === $depth && ':' === $char && isset( $want[ strtolower( $key ) ] ) ) {
					$reader['skip']();

					if ( '[' === $reader['peek']() ) {
						$reader['read']();
						self::json_array( $reader, $emit, $pass );

						return;
					}
				}
			}
		} finally {
			fclose( $handle );
		}

		throw new Supplier_Error( 'empty', 'U katalogu nema proizvoda. Provjeri adresu i oblik datoteke.' );
	}

	/**
	 * @param array{peek: callable(): ?string, read: callable(): ?string, skip: callable(): void} $reader
	 * @param callable(array<string, string>): void                                               $emit
	 */
	private static function json_array( array $reader, callable $emit, string $pass = '' ): void {
		while ( true ) {
			if ( '' !== $pass ) {
				Run::boundary( $pass, static fn (): array => array( 'offset' => $reader['tell']() ) );
			}

			$reader['skip']();
			$char = $reader['peek']();

			// The file ends inside the product array: it was cut, and what came so far is not the catalog.
			if ( null === $char ) {
				throw new Supplier_Error( 'format', 'JSON katalog je nepotpun ili oštećen.' );
			}

			if ( ']' === $char ) {
				if ( '' !== $pass ) {
					Run::passed( $pass );
				}

				return;
			}

			if ( ',' === $char ) {
				$reader['read']();
				continue;
			}

			if ( '{' !== $char ) {
				self::json_skip_value( $reader );
				continue;
			}

			$item = json_decode( self::json_object( $reader ), true );

			if ( ! is_array( $item ) ) {
				throw new Supplier_Error( 'format', 'JSON katalog se ne da pročitati.' );
			}

			$emit( self::flatten( $item ) + Source_Fields::data( $item, self::$source, '', true ), $item );
		}
	}

	/**
	 * @param array{peek: callable(): ?string, read: callable(): ?string, skip: callable(): void} $reader
	 */
	private static function json_object( array $reader ): string {
		$reader['read']();

		$out    = '{';
		$depth  = 1;
		$in     = false;
		$escape = false;

		while ( null !== ( $char = $reader['read']() ) ) {
			$out .= $char;

			if ( $in ) {
				if ( $escape ) {
					$escape = false;
					continue;
				}

				if ( '\\' === $char ) {
					$escape = true;
					continue;
				}

				if ( '"' === $char ) {
					$in = false;
				}

				continue;
			}

			if ( '"' === $char ) {
				$in = true;
				continue;
			}

			if ( '{' === $char || '[' === $char ) {
				++$depth;
				continue;
			}

			if ( '}' === $char || ']' === $char ) {
				--$depth;

				if ( 0 === $depth && '}' === $char ) {
					return $out;
				}
			}
		}

		throw new Supplier_Error( 'format', 'JSON katalog se ne da pročitati.' );
	}

	/**
	 * @param array{peek: callable(): ?string, read: callable(): ?string, skip: callable(): void} $reader
	 */
	private static function json_skip_value( array $reader ): void {
		$reader['skip']();
		$char = $reader['peek']();

		if ( null === $char ) {
			return;
		}

		if ( '{' === $char ) {
			self::json_object( $reader );

			return;
		}

		if ( '"' === $char ) {
			$reader['read']();
			$escape = false;

			while ( null !== ( $next = $reader['read']() ) ) {
				if ( $escape ) {
					$escape = false;
					continue;
				}

				if ( '\\' === $next ) {
					$escape = true;
					continue;
				}

				if ( '"' === $next ) {
					return;
				}
			}

			return;
		}

		if ( '[' === $char ) {
			$reader['read']();
			$depth = 1;

			while ( null !== ( $next = $reader['read']() ) && $depth > 0 ) {
				if ( '[' === $next ) {
					++$depth;
				} elseif ( ']' === $next ) {
					--$depth;
				}
			}

			return;
		}

		while ( null !== ( $next = $reader['peek']() ) && ! str_contains( ",]} \t\r\n", $next ) ) {
			$reader['read']();
		}
	}

	/**
	 * @param resource $handle
	 * @return array{peek: callable(): ?string, read: callable(): ?string, skip: callable(): void}
	 */
	private static function json_reader( $handle, int $base = 0 ): array {
		$buffer = '';
		$at     = 0;
		$eof    = false;
		$pull   = static function () use ( $handle, &$buffer, &$at, &$eof, &$base ): void {
			if ( $eof || $at < strlen( $buffer ) ) {
				return;
			}

			$chunk = fread( $handle, 65536 );

			if ( false === $chunk || '' === $chunk ) {
				$eof = true;

				return;
			}

			if ( $at > 0 ) {
				$base  += $at;
				$buffer = substr( $buffer, $at ) . $chunk;
				$at     = 0;
			} else {
				$buffer .= $chunk;
			}
		};

		$pull();

		if ( 0 === $base && str_starts_with( $buffer, "\xEF\xBB\xBF" ) ) {
			$at = 3;
		}

		return array(
			'tell' => static function () use ( &$base, &$at ): int {
				return $base + $at;
			},
			'peek' => static function () use ( &$buffer, &$at, $pull ): ?string {
				$pull();

				return $at < strlen( $buffer ) ? $buffer[ $at ] : null;
			},
			'read' => static function () use ( &$buffer, &$at, $pull ): ?string {
				$pull();

				if ( $at >= strlen( $buffer ) ) {
					return null;
				}

				return $buffer[ $at++ ];
			},
			'skip' => static function () use ( &$buffer, &$at, $pull ): void {
				while ( true ) {
					$pull();

					if ( $at >= strlen( $buffer ) || ! str_contains( " \t\r\n", $buffer[ $at ] ) ) {
						return;
					}

					++$at;
				}
			},
		);
	}

	/**
	 * @param callable(array<string, string>): void $emit
	 */
	/**
	 * @param callable(array<string, string>, \DOMElement|array<string, string>): void $on
	 */
	private static function xml_visit( string $path, callable $on, string $pass = '' ): void {
		$tag = self::xml_tag( $path );

		if ( '' === $tag ) {
			throw new Supplier_Error( 'empty', 'U katalogu nema proizvoda. Provjeri adresu i oblik datoteke.' );
		}

		Xml::walk(
			$path,
			static fn ( string $local ): bool => self::key( $local ) === $tag,
			false,
			static function ( \XMLReader $reader ) use ( $on ): void {
				$outer = $reader->readOuterXml();
				$row   = self::xml_element( $outer );

				if ( array() === $row ) {
					return;
				}

				$doc  = new \DOMDocument();
				$node = $doc->loadXML( $outer, LIBXML_NONET | LIBXML_NOERROR ) ? $doc->documentElement : null;

				$on( $row, $node instanceof \DOMElement ? $node : $row );
			},
			$pass,
			'XML katalog se ne da pročitati.'
		);
	}

	private static function xml_each( string $path, callable $emit, string $pass = '' ): void {
		$tag = self::xml_tag( $path );

		if ( '' === $tag ) {
			throw new Supplier_Error( 'empty', 'U katalogu nema proizvoda. Provjeri adresu i oblik datoteke.' );
		}

		Xml::walk(
			$path,
			static fn ( string $local ): bool => self::key( $local ) === $tag,
			false,
			static function ( \XMLReader $reader ) use ( $emit ): void {
				$row = self::xml_element( $reader->readOuterXml() );

				if ( array() !== $row ) {
					$emit( $row );
				}
			},
			$pass,
			'XML katalog se ne da pročitati.'
		);
	}

	private static function xml_tag( string $path ): string {
		$reader = self::xml_open( $path );
		$counts = array();
		$depth  = array();
		$record = array();
		$stack  = array();
		$seen   = 0;
		$closed = false;
		$errors = libxml_use_internal_errors( true );

		libxml_clear_errors();

		try {
			while ( $reader->read() ) {
				$closed = $closed || Xml::root_closed( $reader );

				if ( \XMLReader::ELEMENT === $reader->nodeType ) {
					$name = self::key( $reader->localName );

					if ( '' === $name ) {
						if ( ! $reader->isEmptyElement ) {
							$stack[] = '';
						}

						continue;
					}

					$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;

					if ( ! isset( $depth[ $name ] ) || $reader->depth < $depth[ $name ] ) {
						$depth[ $name ] = $reader->depth;
					}

					if ( array() !== $stack ) {
						$parent = $stack[ count( $stack ) - 1 ];

						if ( '' !== $parent ) {
							$record[ $parent ] = true;
						}
					}

					if ( ! $reader->isEmptyElement ) {
						$stack[] = $name;
					}

					if ( 0 === ++$seen % 5000 ) {
						Worker::alive();
					}

					continue;
				}

				if ( \XMLReader::END_ELEMENT === $reader->nodeType && array() !== $stack ) {
					array_pop( $stack );
				}
			}
		} finally {
			$reader->close();
			$broken = Xml::fatal();
			libxml_use_internal_errors( $errors );
		}

		// A file that stops inside its root (cut or damaged) is no catalog; junk after a whole one is ignored.
		if ( $broken && ! $closed ) {
			throw new Supplier_Error( 'format', 'XML katalog je nepotpun ili oštećen.' );
		}

		foreach ( array( 'product', 'item', 'artikel', 'article', 'entry' ) as $name ) {
			if ( ( $counts[ $name ] ?? 0 ) >= 1 ) {
				return $name;
			}
		}

		$best  = '';
		$level = PHP_INT_MAX;

		foreach ( $counts as $name => $count ) {
			if ( $count < 2 || empty( $record[ $name ] ) ) {
				continue;
			}

			$here = $depth[ $name ] ?? PHP_INT_MAX;

			if ( $here < $level ) {
				$best  = (string) $name;
				$level = $here;
			}
		}

		if ( '' !== $best ) {
			return $best;
		}

		arsort( $counts );

		foreach ( $counts as $name => $count ) {
			if ( $count >= 2 ) {
				return (string) $name;
			}
		}

		return '';
	}

	private static function xml_open( string $path ): \XMLReader {
		\ConnectByCode\Hub\Xml::refuse_dtd( $path );

		$reader = new \XMLReader();

		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE ) ) {
			throw new Supplier_Error( 'format', 'XML katalog se ne da pročitati.' );
		}

		return $reader;
	}

	/**
	 * @return array<string, string>
	 */
	private static function xml_element( string $xml ): array {
		if ( '' === $xml ) {
			return array(); // A record the reader could not read whole: the walk reports the damaged file.
		}

		$previous = libxml_use_internal_errors( true );
		$doc      = new \DOMDocument();
		$ok       = $doc->loadXML( $xml );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $ok || null === $doc->documentElement ) {
			return array();
		}

		$element = $doc->documentElement;
		$row     = array();

		$primary = 'katalog' === self::$source;

		foreach ( $element->attributes ?? array() as $attribute ) {
			$key = self::key( $attribute->nodeName );

			if ( '' !== $key ) {
				$row[ $key ] = trim( (string) $attribute->nodeValue );
				Source_Fields::name( $key, self::$source, '@' . $attribute->nodeName, $primary );
			}
		}

		foreach ( $element->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$key = self::key( $child->localName );

			if ( '' === $key ) {
				continue;
			}

			$row[ $key ] = trim( $child->textContent );
			Source_Fields::name( $key, self::$source, $child->localName, $primary );
		}

		// Inner elements, their attributes and repeated elements as fields of their own; the first level stays as above.
		return $row + Source_Fields::xml( $element, self::$source, '', true );
	}

	/**
	 * @param callable(array<string, string>): void $emit
	 */
	private static function csv_each( string $path, callable $emit, string $pass = '' ): void {
		$cursor = '' === $pass ? null : Run::cursor( $pass );

		if ( true === $cursor ) {
			return;
		}

		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new Supplier_Error( 'format', 'CSV katalog se ne da pročitati.' );
		}

		try {
			$lead = fread( $handle, 3 );

			if ( "\xEF\xBB\xBF" !== $lead ) {
				rewind( $handle );
			}

			$line = fgets( $handle );

			if ( false === $line ) {
				return;
			}

			$comma     = substr_count( $line, ',' );
			$semicolon = substr_count( $line, ';' );
			$tab       = substr_count( $line, "\t" );
			$delimiter = ',';

			if ( $semicolon >= $comma && $semicolon >= $tab && $semicolon > 0 ) {
				$delimiter = ';';
			} elseif ( $tab > $comma && $tab > 0 ) {
				$delimiter = "\t";
			}

			rewind( $handle );

			if ( "\xEF\xBB\xBF" === $lead ) {
				fread( $handle, 3 );
			}

			$header = fgetcsv( $handle, null, $delimiter, '"', '\\' );

			if ( ! is_array( $header ) ) {
				return;
			}

			$keys = array();

			foreach ( $header as $name ) {
				$keys[] = self::key( (string) $name );
				Source_Fields::name( end( $keys ), self::$source, trim( (string) $name ), 'katalog' === self::$source );
			}

			// A later slice goes on after the last row read: fgetcsv() ends at a row boundary.
			if ( is_array( $cursor ) ) {
				fseek( $handle, (int) $cursor['offset'] );
			}

			while ( true ) {
				if ( '' !== $pass ) {
					Run::boundary( $pass, static fn (): array => array( 'offset' => (int) ftell( $handle ) ) );
				}

				$start = (int) ftell( $handle );
				$cells = fgetcsv( $handle, null, $delimiter, '"', '\\' );

				if ( ! is_array( $cells ) ) {
					break;
				}

				if ( feof( $handle ) && self::csv_cut( $handle, $start, count( $cells ) < count( $header ) ) ) {
					throw new Supplier_Error( 'format', 'CSV katalog je nepotpun ili oštećen.' );
				}

				$row = array();

				foreach ( $keys as $index => $key ) {
					if ( '' === $key ) {
						continue;
					}

					$row[ $key ] = trim( (string) ( $cells[ $index ] ?? '' ) );
				}

				if ( array() !== $row ) {
					$emit( $row );
				}
			}

			if ( '' !== $pass ) {
				Run::passed( $pass );
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Whether the last row of a CSV file was cut: the file does not end with a line break and the row stops
	 * inside a quoted cell or has fewer cells than the header. A complete file ends with a line break or a
	 * whole row, so rows with missing cells elsewhere stay as they are.
	 *
	 * @param resource $handle At the end of the file.
	 */
	private static function csv_cut( $handle, int $start, bool $short ): bool {
		$end = (int) ftell( $handle );

		if ( $end <= $start ) {
			return false;
		}

		fseek( $handle, $end - 1 );
		$last = (string) fread( $handle, 1 );

		if ( "\n" === $last || "\r" === $last ) {
			fseek( $handle, $end );

			return false;
		}

		fseek( $handle, $start );
		$raw = (string) fread( $handle, min( $end - $start, 1048576 ) );
		fseek( $handle, $end );

		return $short || 1 === substr_count( $raw, '"' ) % 2;
	}

	/**
	 * Whether a source of the connection is read over an unencrypted connection (public HTTP or anonymous FTP).
	 *
	 * @param array<string, string> $credentials
	 */
	public static function plain( array $credentials ): bool {
		// Every source of its own (2.1.8), each with its own address and login.
		if ( Custom_Sources::listed( $credentials ) ) {
			foreach ( Custom_Sources::of( $credentials ) as $source ) {
				if ( self::plain( Custom_Sources::flat( $credentials, $source ) ) ) {
					return true;
				}
			}

			return false;
		}

		if ( 'ftp' === (string) ( $credentials['mode'] ?? 'link' ) ) {
			return 21 === (int) ( $credentials['port'] ?? 0 ) && self::anonymous( (string) ( $credentials['user'] ?? '' ) );
		}

		foreach ( array( 'url', 'offers_url' ) as $which ) {
			$parts  = parse_url( trim( (string) ( $credentials[ $which ] ?? '' ) ) );
			$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';

			// An http address whose server answered over HTTPS is read over HTTPS (http_save()).
			if ( ( 'http' === $scheme && 'yes' !== get_transient( self::https_key( (string) $credentials[ $which ] ) ) ) || ( 'ftp' === $scheme && self::anonymous( rawurldecode( (string) ( $parts['user'] ?? '' ) ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** A login of a public FTP source: none, or the anonymous names every FTP server knows. */
	private static function anonymous( string $user ): bool {
		return in_array( strtolower( trim( $user ) ), array( '', 'anonymous', 'ftp' ), true );
	}

	/**
	 * cURL options of an FTP transfer: with a login TLS is required before USER and PASS (explicit FTPS,
	 * certificate checked against WordPress's bundle), so the login never goes unencrypted.
	 *
	 * @return array<int, mixed>
	 */
	private static function ftp_tls( string $user ): array {
		return self::anonymous( $user ) ? array() : array(
			CURLOPT_USE_SSL        => CURLUSESSL_ALL,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CAINFO         => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
		);
	}

	/**
	 * @param array<string, mixed> $parts
	 */
	private static function without_user( array $parts ): string {
		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = (string) $parts['host'];
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = (string) ( $parts['path'] ?? '/' );
		$query  = isset( $parts['query'] ) ? '?' . $parts['query'] : '';

		return $scheme . '://' . $host . $port . $path . $query;
	}

	/**
	 * @param array<string, mixed> $item
	 * @return array<string, string>
	 */
	private static function flatten( array $item ): array {
		$out     = array();
		$primary = 'katalog' === self::$source;

		foreach ( $item as $name => $value ) {
			$key = self::key( (string) $name );

			if ( '' === $key ) {
				continue;
			}

			Source_Fields::name( $key, self::$source, (string) $name, $primary );

			if ( is_array( $value ) ) {
				if ( isset( $value['name'] ) || isset( $value['title'] ) ) {
					$out[ $key ] = trim( (string) ( $value['name'] ?? $value['title'] ) );
					continue;
				}

				if ( array_is_list( $value ) ) {
					$texts = array();

					foreach ( $value as $part ) {
						if ( is_scalar( $part ) ) {
							$texts[] = trim( (string) $part );
						}
					}

					$out[ $key ] = array() === $texts ? '' : implode( ', ', $texts );
					continue;
				}

				$out[ $key ] = '';
				continue;
			}

			if ( is_bool( $value ) ) {
				$out[ $key ] = $value ? '1' : '0';
				continue;
			}

			if ( is_scalar( $value ) ) {
				$out[ $key ] = trim( (string) $value );
			}
		}

		return $out;
	}

	/**
	 * @param array<string, string> $row
	 */
	private static function ean( array $row ): string {
		foreach ( array( 'ean', 'gtin', 'barcode', 'upc' ) as $key ) {
			$ean = is_scalar( $row[ $key ] ?? null ) ? preg_replace( '/\D/', '', (string) $row[ $key ] ) ?? '' : '';

			if ( strlen( $ean ) >= 8 && strlen( $ean ) <= 14 ) {
				return $ean;
			}
		}

		return '';
	}

	public static function money( string $raw ): ?float {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		$raw = (string) preg_replace( '/[^\d,.\-]/', '', $raw );

		if ( str_contains( $raw, ',' ) && str_contains( $raw, '.' ) ) {
			if ( strrpos( $raw, ',' ) > strrpos( $raw, '.' ) ) {
				$raw = str_replace( '.', '', $raw );
				$raw = str_replace( ',', '.', $raw );
			} else {
				$raw = str_replace( ',', '', $raw );
			}
		} elseif ( str_contains( $raw, ',' ) ) {
			$raw = str_replace( ',', '.', $raw );
		}

		return is_numeric( $raw ) ? (float) $raw : null;
	}

	/**
	 * @return array{stock: ?int, availability: ?int}
	 */
	private static function stock( string $raw ): array {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return array(
				'stock'        => null,
				'availability' => null,
			);
		}

		if ( is_numeric( $raw ) ) {
			return array(
				'stock'        => (int) $raw,
				'availability' => null,
			);
		}

		$text = strtolower( $raw );

		if ( str_contains( $text, 'out' ) || str_contains( $text, 'nema' ) || '0' === $text ) {
			return array(
				'stock'        => 0,
				'availability' => 0,
			);
		}

		if ( str_contains( $text, 'in stock' ) || str_contains( $text, 'available' ) || str_contains( $text, 'ima' ) ) {
			return array(
				'stock'        => null,
				'availability' => 1,
			);
		}

		return array(
			'stock'        => null,
			'availability' => null,
		);
	}

	/**
	 * @return array{on_request: bool}
	 */
	private static function availability_text( string $raw ): array {
		$text = strtolower( $raw );

		return array(
			'on_request' => str_contains( $text, 'upit' ) || str_contains( $text, 'on request' ) || str_contains( $text, 'order only' ),
		);
	}

	private const SPEC_NAMES = array( 'name', 'naziv', 'key', 'label', 'title', 'attribute', 'property', 'attr', 'ime', 'field' );

	private const SPEC_VALUES = array( 'value', 'vrijednost', 'val', 'content', 'text', 'data' );

	/**
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function element_pairs( \DOMElement $element ): array {
		$children = array();

		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof \DOMElement ) {
				$children[] = $child;
			}
		}

		$pairs = self::attribute_pairs( $children );

		if ( array() !== $pairs ) {
			return $pairs;
		}

		$pairs = self::tag_pairs( $children );

		if ( array() !== $pairs ) {
			return $pairs;
		}

		return self::line_pairs( trim( $element->textContent ) );
	}

	/**
	 * @param list<\DOMElement> $children
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function attribute_pairs( array $children ): array {
		if ( array() === $children ) {
			return array();
		}

		$rows = array();
		$used = 0;

		foreach ( $children as $child ) {
			$attrs = array();

			if ( $child->hasAttributes() ) {
				foreach ( $child->attributes as $attr ) {
					$attrs[] = array( self::key( $attr->nodeName ), trim( (string) $attr->nodeValue ) );
				}
			}

			$pair = self::attribute_pair( $attrs );

			if ( null === $pair ) {
				continue;
			}

			++$used;
			$rows[] = $pair;
		}

		if ( 0 === $used || ( $used < count( $children ) && $used < 2 ) ) {
			return array();
		}

		return self::unique_pairs( $rows );
	}

	/**
	 * @param list<array{0: string, 1: string}> $attrs
	 * @return array{0: string, 1: string, 2: string, 3: bool}|null
	 */
	private static function attribute_pair( array $attrs ): ?array {
		$name  = '';
		$value = '';

		foreach ( $attrs as $attr ) {
			if ( '' === $name && in_array( $attr[0], self::SPEC_NAMES, true ) && '' !== $attr[1] ) {
				$name = $attr[1];
			}

			if ( '' === $value && in_array( $attr[0], self::SPEC_VALUES, true ) && '' !== $attr[1] ) {
				$value = $attr[1];
			}
		}

		if ( ( '' === $name || '' === $value ) && 2 === count( $attrs ) ) {
			$name  = $attrs[0][1];
			$value = $attrs[1][1];
		}

		return '' === $name || '' === $value ? null : self::spec_row( $name, $value );
	}

	/**
	 * Repeated child tags: the tag is the name, its text is the value.
	 *
	 * @param list<\DOMElement> $children
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function tag_pairs( array $children ): array {
		if ( count( $children ) < 2 ) {
			return array();
		}

		$names = array();
		$rows  = array();

		foreach ( $children as $child ) {
			if ( $child->getElementsByTagName( '*' )->length > 0 ) {
				return array();
			}

			$text = trim( $child->textContent );

			if ( '' === $text || strlen( $text ) > 300 || str_contains( $text, '<' ) ) {
				return array();
			}

			$names[ $child->localName ] = true;
			$row                         = self::spec_row( $child->localName, $text );

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return count( $names ) < 2 ? array() : self::unique_pairs( $rows );
	}

	/**
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function value_pairs( mixed $value ): array {
		if ( is_string( $value ) ) {
			return self::line_pairs( $value );
		}

		if ( ! is_array( $value ) || array() === $value ) {
			return array();
		}

		if ( array_is_list( $value ) ) {
			$rows = array();

			foreach ( $value as $item ) {
				if ( ! is_array( $item ) ) {
					return array();
				}

				$pair = self::record_pair( $item );

				if ( null === $pair ) {
					continue;
				}

				$rows[] = $pair;
			}

			return self::unique_pairs( $rows );
		}

		$rows = array();

		foreach ( $value as $name => $item ) {
			if ( ! is_scalar( $item ) ) {
				return array();
			}

			$text = trim( (string) $item );

			if ( '' === $text || str_contains( $text, '<' ) ) {
				continue;
			}

			$row = self::spec_row( (string) $name, $text );

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return self::unique_pairs( $rows );
	}

	/**
	 * @param array<mixed> $item
	 * @return array{0: string, 1: string, 2: string, 3: bool}|null
	 */
	private static function record_pair( array $item ): ?array {
		$name  = '';
		$value = '';

		foreach ( $item as $key => $part ) {
			if ( ! is_scalar( $part ) ) {
				continue;
			}

			$label = self::key( (string) $key );
			$text  = trim( (string) $part );

			if ( '' === $name && in_array( $label, self::SPEC_NAMES, true ) && '' !== $text ) {
				$name = $text;
			}

			if ( '' === $value && in_array( $label, self::SPEC_VALUES, true ) && '' !== $text ) {
				$value = $text;
			}
		}

		if ( ( '' === $name || '' === $value ) && 2 === count( $item ) ) {
			$scalars = array();

			foreach ( $item as $part ) {
				if ( is_scalar( $part ) ) {
					$scalars[] = trim( (string) $part );
				}
			}

			if ( 2 === count( $scalars ) && '' !== $scalars[0] && '' !== $scalars[1] ) {
				$name  = $scalars[0];
				$value = $scalars[1];
			}
		}

		return '' === $name || '' === $value ? null : self::spec_row( $name, $value );
	}

	/**
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function line_pairs( string $text ): array {
		$text = trim( $text );

		if ( '' === $text || str_contains( $text, '<' ) ) {
			return array();
		}

		$rows = array();

		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			if ( 1 !== preg_match( '/^(.{1,80}?)\s*[:=]\s*(\S.*)$/u', trim( $line ), $match ) ) {
				continue;
			}

			$row = self::spec_row( $match[1], $match[2] );

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return count( $rows ) >= 2 ? self::unique_pairs( $rows ) : array();
	}

	/**
	 * @return array{0: string, 1: string, 2: string, 3: bool}|null
	 */
	private static function spec_row( string $name, string $value ): ?array {
		$name  = trim( $name );
		$value = trim( $value );

		if ( '' === $name || '' === $value ) {
			return null;
		}

		return array( '', mb_substr( $name, 0, 200 ), mb_substr( $value, 0, 1000 ), false );
	}

	/**
	 * @param list<array{0: string, 1: string, 2: string, 3: bool}> $rows
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function unique_pairs( array $rows ): array {
		$seen = array();
		$out  = array();

		foreach ( $rows as $row ) {
			$id = $row[1] . "\0" . $row[2];

			if ( isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = true;
			$out[]       = $row;
		}

		return $out;
	}

	/**
	 * One article as it sits in the file, plus the keys inside each list of objects.
	 *
	 * @return array{source: string, nests: array<string, list<array{key: string, sample: string}>>}
	 */
	public static function outline( string $path ): array {
		$empty = array(
			'source' => '',
			'nests'  => array(),
		);

		if ( ! is_file( $path ) ) {
			return $empty;
		}

		try {
			$head  = ltrim( (string) file_get_contents( $path, false, null, 0, 64 ), "\xEF\xBB\xBF \t\r\n" );
			$first = '' === $head ? '' : $head[0];

			if ( '{' === $first || '[' === $first ) {
				return self::json_outline( $path );
			}

			if ( '<' === $first ) {
				return self::xml_outline( $path );
			}

			return self::csv_outline( $path );
		} catch ( \Throwable ) {
			return $empty;
		}
	}

	public static function clip_source( string $text ): string {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		if ( mb_strlen( $text ) <= 40000 ) {
			return $text;
		}

		return rtrim( mb_substr( $text, 0, 40000 ) ) . "\n…";
	}

	public static function join_source( string $catalog, string $offers ): string {
		$catalog = trim( $catalog );
		$offers  = trim( $offers );

		if ( '' === $catalog ) {
			return self::clip_source( $offers );
		}

		if ( '' === $offers ) {
			return self::clip_source( $catalog );
		}

		return self::clip_source( $catalog . "\n\n" . $offers );
	}

	/**
	 * Children of one article from the list the shop mapped. none: this article has no such list.
	 * plain: the list is there but is not a family. skip: the family has no parent code. family: write it.
	 *
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $shape
	 * @return array{status: string, attributes: list<array{name: string, options: list<string>, taxonomy?: string}>, children: list<array{sku: string, attrs: array<string, string>, fields: array<string, string>, money?: float, units?: string}>}
	 */
	public static function mapped_list( mixed $raw, array $shape, string $parent_sku ): array {
		$empty = array(
			'status'     => 'none',
			'attributes' => array(),
			'children'   => array(),
		);

		if ( '' === $shape['list'] || '' === $shape['sku'] ) {
			return $empty;
		}

		$records = self::find_list( $raw, $shape['list'] );

		if ( null === $records ) {
			return $empty;
		}

		$empty['status'] = 'plain';
		$family          = self::family_of( $records, $shape, $parent_sku, $shape['sku'] );

		if ( null === $family ) {
			return $empty;
		}

		if ( '' === $parent_sku ) {
			$empty['status'] = 'skip';

			return $empty;
		}

		$family['status'] = 'family';

		return $family;
	}

	/**
	 * Flat rows that share the mapped parent column (Hub's mapped_groups, in two steps so the rows can wait in a
	 * table): every row is indexed here in the file's order, by its parent code, and the first row of each code is
	 * the parent. Rows that do not group stay plain.
	 *
	 * @param array<string, list<int>> $buckets Row indexes by parent code.
	 * @param array<string, int>       $first   The first row index of each code.
	 * @param array<string, mixed>     $row
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $shape
	 */
	public static function group_row( array &$buckets, array &$first, int $index, array $row, array $shape, string $sku_key ): void {
		if ( '' === $shape['parent'] || '' === $sku_key || array() === $shape['attributes'] ) {
			return;
		}

		$code = trim( (string) ( $row[ $shape['parent'] ] ?? '' ) );

		if ( '' !== $code ) {
			$buckets[ $code ][] = $index;
		}

		$first[ trim( (string) ( $row[ $sku_key ] ?? '' ) ) ] ??= $index;
	}

	/**
	 * One family of a parent code, or null when its rows do not make one (they stay plain).
	 *
	 * @param list<int>                 $indexes Rows with this parent code.
	 * @param array<int, array<string, mixed>> $rows The rows of $indexes and of $parent.
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $shape
	 * @return array{parent: string, attributes: list<array{name: string, options: list<string>, taxonomy?: string}>, children: list<array{sku: string, attrs: array<string, string>, fields: array<string, mixed>}>, row: array<string, mixed>}|null
	 */
	public static function group_of( string $code, array $indexes, ?int $parent, array $rows, array $shape, string $sku_key, string $name_key ): ?array {
		if ( count( $indexes ) < 2 ) {
			return null;
		}

		$records = array();

		foreach ( $indexes as $index ) {
			if ( $index !== $parent ) {
				$records[] = $rows[ $index ];
			}
		}

		$family = self::family_of( $records, $shape, $code, $sku_key );

		if ( null === $family ) {
			return null;
		}

		$source = null !== $parent ? $rows[ $parent ] : $rows[ $indexes[0] ];

		if ( '' !== $name_key && '' === trim( (string) ( $source[ $name_key ] ?? '' ) ) && null === $parent ) {
			$source[ $name_key ] = trim( (string) ( $rows[ $indexes[0] ][ $name_key ] ?? '' ) );
		}

		return array(
			'parent'     => $code,
			'attributes' => $family['attributes'],
			'children'   => $family['children'],
			'row'        => $source,
		);
	}

	/**
	 * @return array{source: string, nests: array<string, list<array{key: string, sample: string}>>}
	 */
	private static function json_outline( string $path ): array {
		$raw   = null;
		$nests = array();
		$seen  = 0;

		try {
			self::json_each(
				$path,
				static function ( array $row, mixed $item = null ) use ( &$raw, &$nests, &$seen ): void {
					$item = is_array( $item ) ? $item : $row;

					if ( null === $raw ) {
						$raw = $item;
					}

					if ( array() === $nests ) {
						$found = self::nests_of( $item );

						if ( array() !== $found ) {
							$nests = $found;
						}
					}

					++$seen;

					if ( ( null !== $raw && array() !== $nests ) || $seen >= 200 ) {
						throw new Scan_Stop();
					}
				}
			);
		} catch ( Scan_Stop $stopped ) {
			unset( $stopped );
		}

		if ( ! is_array( $raw ) ) {
			return array(
				'source' => '',
				'nests'  => array(),
			);
		}

		$json = json_encode( $raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		return array(
			'source' => self::clip_source( is_string( $json ) ? $json : '' ),
			'nests'  => $nests,
		);
	}

	/**
	 * @return array{source: string, nests: array<string, list<array{key: string, sample: string}>>}
	 */
	private static function xml_outline( string $path ): array {
		$tag = self::xml_tag( $path );

		if ( '' === $tag ) {
			return array(
				'source' => '',
				'nests'  => array(),
			);
		}

		$reader = self::xml_open( $path );
		$outer  = '';
		$nests  = array();
		$seen   = 0;

		try {
			while ( $reader->read() ) {
				if ( \XMLReader::ELEMENT !== $reader->nodeType || self::key( $reader->localName ) !== $tag ) {
					continue;
				}

				$chunk = $reader->readOuterXml();

				if ( '' === $outer ) {
					$outer = $chunk;
				}

				if ( array() === $nests ) {
					$probe = new \DOMDocument();
					$node  = $probe->loadXML( $chunk, LIBXML_NONET | LIBXML_NOERROR ) ? $probe->documentElement : null;
					$found = $node instanceof \DOMElement ? self::nests_of( $node ) : array();

					if ( array() !== $found ) {
						$nests = $found;
					}
				}

				++$seen;

				if ( ( '' !== $outer && array() !== $nests ) || $seen >= 200 ) {
					break;
				}
			}
		} finally {
			$reader->close();
		}

		if ( '' === $outer ) {
			return array(
				'source' => '',
				'nests'  => array(),
			);
		}

		$doc    = new \DOMDocument();
		$node   = $doc->loadXML( $outer, LIBXML_NONET | LIBXML_NOERROR ) ? $doc->documentElement : null;
		$pretty = $outer;

		if ( $node instanceof \DOMElement ) {
			$format                     = new \DOMDocument( '1.0', 'UTF-8' );
			$format->preserveWhiteSpace = false;
			$format->formatOutput       = true;
			$copy                       = $format->importNode( $node, true );

			if ( $copy instanceof \DOMNode ) {
				$format->appendChild( $copy );
				$saved  = $format->saveXML( $format->documentElement );
				$pretty = is_string( $saved ) && '' !== $saved ? $saved : $outer;
			}
		}

		return array(
			'source' => self::clip_source( $pretty ),
			'nests'  => $nests,
		);
	}

	/**
	 * @return array{source: string, nests: array<string, list<array{key: string, sample: string}>>}
	 */
	private static function csv_outline( string $path ): array {
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return array(
				'source' => '',
				'nests'  => array(),
			);
		}

		$lead = fread( $handle, 3 );

		if ( "\xEF\xBB\xBF" !== $lead ) {
			rewind( $handle );
		}

		$header = fgets( $handle );
		$data   = fgets( $handle );
		fclose( $handle );

		$text = rtrim( (string) $header, "\r\n" );

		if ( is_string( $data ) && '' !== trim( $data ) ) {
			$text .= "\n" . rtrim( $data, "\r\n" );
		}

		return array(
			'source' => self::clip_source( $text ),
			'nests'  => array(),
		);
	}

	/**
	 * @return array<string, list<array{key: string, sample: string}>>
	 */
	private static function nests_of( mixed $raw ): array {
		if ( $raw instanceof \DOMElement ) {
			$nests = array();

			foreach ( $raw->childNodes as $child ) {
				if ( ! $child instanceof \DOMElement ) {
					continue;
				}

				$records = array();

				foreach ( $child->childNodes as $grand ) {
					if ( $grand instanceof \DOMElement ) {
						$records[] = $grand;
					}
				}

				if ( count( $records ) < 1 ) {
					continue;
				}

				$tag  = $records[0]->localName;
				$same = true;

				foreach ( $records as $node ) {
					if ( $node->localName !== $tag ) {
						$same = false;
						break;
					}
				}

				if ( ! $same ) {
					continue;
				}

				$rows = self::nest_rows( self::open_element( $records[0] ) );

				if ( array() !== $rows ) {
					$nests[ self::key( $child->localName ) ] = $rows;
				}
			}

			return $nests;
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$nests = array();

		foreach ( $raw as $name => $value ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) || ! isset( $value[0] ) || ! is_array( $value[0] ) || array_is_list( $value[0] ) ) {
				continue;
			}

			$rows = self::nest_rows( self::open_record( $value[0] ) );

			if ( array() !== $rows ) {
				$nests[ self::key( (string) $name ) ] = $rows;
			}
		}

		return $nests;
	}

	/**
	 * @param array<string, string> $fields
	 * @return list<array{key: string, sample: string}>
	 */
	private static function nest_rows( array $fields ): array {
		$out = array();

		foreach ( $fields as $key => $value ) {
			$out[] = array(
				'key'    => (string) $key,
				'sample' => self::preview_text( $value ),
			);

			if ( count( $out ) >= 40 ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * @return list<array<string, string>>|null Null when this article has no list under that key.
	 */
	private static function find_list( mixed $raw, string $key ): ?array {
		if ( '' === $key ) {
			return null;
		}

		if ( $raw instanceof \DOMElement ) {
			foreach ( $raw->childNodes as $child ) {
				if ( ! $child instanceof \DOMElement || self::key( $child->localName ) !== $key ) {
					continue;
				}

				$records = array();

				foreach ( $child->childNodes as $grand ) {
					if ( $grand instanceof \DOMElement ) {
						$records[] = self::open_element( $grand );
					}
				}

				return $records;
			}

			return null;
		}

		if ( ! is_array( $raw ) ) {
			return null;
		}

		foreach ( $raw as $name => $value ) {
			if ( self::key( (string) $name ) !== $key ) {
				continue;
			}

			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return array();
			}

			$records = array();

			foreach ( $value as $item ) {
				if ( is_array( $item ) && ! array_is_list( $item ) ) {
					$records[] = self::open_record( $item );
				}
			}

			return $records;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $item
	 * @return array<string, string>
	 */
	private static function open_record( array $item ): array {
		$row = array();

		foreach ( $item as $name => $value ) {
			$key = self::key( (string) $name );

			if ( '' === $key ) {
				continue;
			}

			if ( is_array( $value ) && ! array_is_list( $value ) ) {
				$inner  = array();
				$scalar = true;

				foreach ( $value as $inner_name => $inner_value ) {
					if ( is_array( $inner_value ) ) {
						$scalar = false;
						break;
					}

					$inner_key = self::key( (string) $inner_name );

					if ( '' !== $inner_key ) {
						$inner[ $inner_key ] = trim( (string) $inner_value );
					}
				}

				if ( $scalar ) {
					foreach ( $inner as $inner_key => $inner_value ) {
						if ( ! isset( $row[ $inner_key ] ) ) {
							$row[ $inner_key ] = $inner_value;
						}
					}
				}

				continue;
			}

			if ( is_scalar( $value ) || null === $value ) {
				$row[ $key ] = trim( (string) $value );
			}
		}

		return $row;
	}

	/**
	 * @return array<string, string>
	 */
	private static function open_element( \DOMElement $element ): array {
		$row = array();

		if ( $element->hasAttributes() ) {
			foreach ( $element->attributes as $attribute ) {
				$key = self::key( $attribute->localName );

				if ( '' !== $key ) {
					$row[ $key ] = trim( $attribute->value );
				}
			}
		}

		foreach ( $element->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$key = self::key( $child->localName );

			if ( '' === $key ) {
				continue;
			}

			$inner  = array();
			$object = true;

			foreach ( $child->childNodes as $node ) {
				if ( ! $node instanceof \DOMElement ) {
					continue;
				}

				if ( $node->getElementsByTagName( '*' )->length > 0 ) {
					$object = false;
					break;
				}

				$inner_key = self::key( $node->localName );

				if ( '' !== $inner_key ) {
					$inner[ $inner_key ] = trim( $node->textContent );
				}
			}

			if ( $object && array() !== $inner ) {
				foreach ( $inner as $inner_key => $inner_value ) {
					if ( ! isset( $row[ $inner_key ] ) ) {
						$row[ $inner_key ] = $inner_value;
					}
				}

				continue;
			}

			if ( 0 === $child->getElementsByTagName( '*' )->length ) {
				$row[ $key ] = trim( $child->textContent );
			}
		}

		return $row;
	}

	/**
	 * @param list<array<string, string>> $records
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $shape
	 * @return array{attributes: list<array{name: string, options: list<string>, taxonomy?: string}>, children: list<array{sku: string, attrs: array<string, string>, fields: array<string, string>, money?: float, units?: string}>}|null
	 */
	private static function family_of( array $records, array $shape, string $parent_sku, string $sku_key ): ?array {
		$coded = array();
		$seen  = array();

		foreach ( $records as $fields ) {
			$sku = trim( (string) ( $fields[ $sku_key ] ?? '' ) );

			if ( '' === $sku || mb_strlen( $sku ) > 64 || isset( $seen[ $sku ] ) || $sku === $parent_sku ) {
				continue;
			}

			$seen[ $sku ] = true;
			$coded[]      = array(
				'sku'    => $sku,
				'fields' => $fields,
			);
		}

		if ( count( $coded ) < 2 ) {
			return null;
		}

		$kept = array();

		foreach ( $shape['attributes'] as $name => $taxonomy ) {
			if ( $name === $shape['parent'] || $name === $sku_key ) {
				continue;
			}

			$distinct = array();

			foreach ( $coded as $child ) {
				$text = self::attr_text( (string) ( $child['fields'][ $name ] ?? '' ) );

				if ( null !== $text ) {
					$distinct[ $text ] = true;
				}
			}

			if ( count( $distinct ) >= 2 ) {
				$kept[ $name ] = self::taxonomy_name( (string) $taxonomy );
			}
		}

		if ( array() === $kept ) {
			return null;
		}

		$children = array();
		$options  = array();

		foreach ( $coded as $child ) {
			$attrs = array();

			foreach ( $kept as $name => $taxonomy ) {
				$text = self::attr_text( (string) ( $child['fields'][ $name ] ?? '' ) );

				if ( null === $text ) {
					continue;
				}

				$attrs[ $name ]            = $text;
				$options[ $name ][ $text ] = true;
				unset( $taxonomy );
			}

			if ( array() === $attrs ) {
				continue;
			}

			$one = array(
				'sku'    => $child['sku'],
				'attrs'  => $attrs,
				'fields' => $child['fields'],
			);

			if ( '' !== $shape['price'] ) {
				$money = self::money( (string) ( $child['fields'][ $shape['price'] ] ?? '' ) );

				if ( null !== $money ) {
					$one['money'] = $money;
				}
			}

			if ( '' !== $shape['stock'] ) {
				$units = trim( (string) ( $child['fields'][ $shape['stock'] ] ?? '' ) );

				if ( '' !== $units ) {
					$one['units'] = $units;
				}
			}

			$children[] = $one;
		}

		if ( count( $children ) < 2 ) {
			return null;
		}

		$attributes = array();

		foreach ( $kept as $name => $taxonomy ) {
			if ( empty( $options[ $name ] ) ) {
				continue;
			}

			$axis = array(
				'name'    => $name,
				'options' => array_keys( $options[ $name ] ),
			);

			if ( '' !== $taxonomy ) {
				$axis['taxonomy'] = $taxonomy;
			}

			$attributes[] = $axis;
		}

		return array() === $attributes ? null : array(
			'attributes' => $attributes,
			'children'   => $children,
		);
	}

	private static function attr_text( string $value ): ?string {
		$value = trim( $value );

		if ( '' === $value || mb_strlen( $value ) > 80 || str_contains( $value, '<' ) || 1 === preg_match( '#^https?://#i', $value ) ) {
			return null;
		}

		return $value;
	}

	private static function taxonomy_name( string $name ): string {
		$name = self::key( $name );

		return 1 === preg_match( '/^pa_[a-z0-9_-]{1,32}$/', $name ) ? $name : '';
	}
}

/**
 * Stops a catalog scan when the caller has the row it needs.
 */
final class Scan_Stop extends \RuntimeException {
}
