<?php
/**
 * Turns a shop's own supplier file into the same catalog the named suppliers use.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Codes;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Field_Registry;
use ConnectByCode\Hub\Catalog\Lookup;
use ConnectByCode\Hub\Catalog\Run;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer;
use ConnectByCode\Hub\Catalog\Spec_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

class Custom_Catalog implements Catalog_Source {

	/** Option with the fields of joined sources that had different values for one product, by count. */
	public const SPLIT = 'cbc_source_split_';

	/** @var array<string, int> Fields with different values in several rows of one code, this build. */
	private static array $split = array();

	private static int $building = 0;

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$map   = self::with_saved_fields( $connection, self::map( $credentials ) );
		$path  = Files::path( $connection, Custom_File::CATALOG );
		$fresh = Files::path( $connection, Custom_File::FRESH );

		$main  = Custom_Sources::flat( $credentials, Custom_Sources::of( $credentials )[0] );
		$again = in_array( Custom_Sources::MAIN, Custom_Sources::again( $connection ), true );

		if ( ! is_file( $path ) || $again || ( ! is_file( $fresh ) && ! Run::pinned() ) ) {
			$stage( 'file', 20, 'Preuzimam katalog…' );

			try {
				Custom_File::pull( $main, 'catalog', $path );
			} catch ( Supplier_Error $error ) {
				if ( $again ) {
					self::note_source( $connection, Custom_Sources::MAIN, array( 'count' => 0, 'read' => false, 'error' => $error->getMessage() ) );
					Custom_Sources::asked( $connection, Custom_Sources::MAIN );
				}

				throw $error;
			}

			if ( $again ) {
				self::note_source( $connection, Custom_Sources::MAIN, array( 'count' => (int) Custom_File::scan( $path )['count'], 'read' => true ) );
				Custom_Sources::asked( $connection, Custom_Sources::MAIN );
			}
		}

		// A joined source that cannot be downloaded or joined to the catalog gives no column to a product: its
		// fields are unknown, never empty, until a refresh reads it again (2.1.4); the other sources work (2.1.8).
		$unread = array();
		$offers = self::joins( $connection, $credentials, is_file( $fresh ) || Run::pinned(), $unread );

		if ( is_file( $fresh ) ) {
			unlink( $fresh );
		}

		$link              = $main['url'];
		Custom_File::$base = 1 === preg_match( '#^https?://#i', $link ) ? $link : '';
		$names             = self::source_names( $credentials );

		// Unread from now on, read again only once every row is written with it.
		if ( array() !== $unread ) {
			Gaps::unread( $connection, array_merge( Gaps::unread_of( $connection ), $unread ), Gaps::source_message( $unread, $names ) );
		}

		try {
			$this->build( $connection, $credentials, $stage, $path, $map, $offers );
		} finally {
			Custom_File::$base = '';
		}

		Gaps::unread( $connection, $unread, Gaps::source_message( $unread, $names ) );
	}

	/**
	 * @param array<string, string> $credentials
	 * @return array<string, string> Source id => the shop's name of it.
	 */
	private static function source_names( array $credentials ): array {
		return array_column( Custom_Sources::of( $credentials ), 'name', 'id' );
	}

	/**
	 * @param array<string, string> $credentials
	 * @param array<string, string> $map
	 * @param list<array<string, mixed>> $offers
	 */
	private function build( int $connection, array $credentials, callable $stage, string $path, array $map, array $offers ): void {
		$seen   = Run::seen_at( $connection );
		$writer = new Product_Writer( $connection, $seen );
		$tree   = array();
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$total  = is_array( $probe ) ? max( 0, (int) ( $probe['count'] ?? 0 ) ) : 0;
		$done   = 0;
		$marked = 0.0;

		self::$split    = array();
		self::$building = $connection;

		Run::keep( 'tree', $tree );
		Run::keep( 'done', $done );
		Run::keep( 'split', self::$split );

		$stage( 'products', 60, self::built( 0, $total ) );

		$variations = self::variation_map( self::stored_settings( $connection )['variations'] ?? null );

		if ( self::variations_active( $variations ) ) {
			self::refresh_mapped( $connection, $path, $writer, $map, $tree, $offers, $variations, $stage, $total, $done, $marked );
		} else {
			Custom_File::scan(
				$path,
				static function ( array $row ) use ( $writer, $map, &$tree, $offers, $stage, $total, &$done, &$marked ): void {
					if ( ! self::write_row( $writer, $map, $tree, self::with_offer( $row, $offers ) ) ) {
						return;
					}

					++$done;

					$now = microtime( true );

					if ( ( $now - $marked ) < 1 ) {
						return;
					}

					$marked = $now;
					$stage( 'products', self::built_pct( $done, $total ), self::built( $done, $total ) );
				},
				'products'
			);
		}

		$writer->finish();
		$stage( 'products', self::built_pct( $done, $total ), self::built( $done, $total ) );
		Store::finish( $connection, $seen, array_values( $tree ) );

		if ( array() === self::$split ) {
			delete_option( self::SPLIT . $connection );
		} else {
			update_option( self::SPLIT . $connection, self::$split, false );
		}
		$stage( 'done', 100, 'Katalog je spreman.' );
	}

	public function refresh_specs( int $connection, array $credentials ): bool {
		$stored   = Connections::by_id( $connection );
		$settings = is_array( $stored ) && is_string( $stored['settings'] ?? null ) ? json_decode( $stored['settings'], true ) : null;
		$fields   = is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();
		$spec_keys = array();
		$sku_key   = '';

		foreach ( $fields as $key => $target ) {
			$key = Custom_File::key( (string) $key );

			if ( '' === $key ) {
				continue;
			}

			if ( 'specifications' === $target ) {
				$spec_keys[] = $key;
			}

			if ( 'sku' === $target && '' === $sku_key ) {
				$sku_key = $key;
			}
		}

		$spec_keys = array_values( array_unique( $spec_keys ) );

		if ( array() === $spec_keys || '' === $sku_key ) {
			return false;
		}

		$catalog = Files::path( $connection, Custom_File::CATALOG );

		if ( ! is_file( $catalog ) ) {
			return false;
		}

		$unread = array();
		$offers = self::joins( $connection, $credentials, true, $unread, false );
		$writer = new Spec_Writer( $connection, true );
		$parsed = 0;
		$seen   = array();

		Run::keep( 'parsed', $parsed );
		Run::keep( 'seen', $seen );

		$take = static function ( array $product, mixed $raw, bool $merge ) use ( &$parsed, &$seen, $writer, $offers, $spec_keys, $sku_key ): void {
			$joined = $merge ? self::joined_rows( $product, $offers ) : array();

			if ( $merge ) {
				$product = self::with_offer( $product, $offers );
			}

			$pairs = array();

			foreach ( $spec_keys as $key ) {
				$got = Custom_File::pairs_of( $raw, $key );

				// A field of a joined source with a row per specification: each row gives its name and value
				// (2.1.8), never only the last row.
				if ( array() === $got ) {
					$got = self::source_pairs( $joined, $key );
				}

				if ( array() === $got && is_scalar( $product[ $key ] ?? null ) ) {
					$got = Custom_File::text_pairs( (string) $product[ $key ] );
				}

				$pairs = array_merge( $pairs, $got );
			}

			if ( array() === $pairs ) {
				return;
			}

			++$parsed;
			$sku = mb_substr( trim( (string) ( $product[ $sku_key ] ?? '' ) ), 0, 64 );

			if ( '' === $sku || isset( $seen[ $sku ] ) ) {
				return;
			}

			$seen[ $sku ] = true;
			$writer->set( $sku, $pairs );
		};

		Custom_File::visit(
			$catalog,
			static function ( array $product, mixed $raw ) use ( $take ): void {
				$take( $product, $raw, true );
			},
			'specs'
		);

		// Specifications only in a joined source: read from its own file. The price list keeps its step name.
		foreach ( Custom_Sources::extra( $credentials ) as $source ) {
			$extra = Files::path( $connection, Custom_Sources::file( $source['id'] ) );

			if ( 0 !== $parsed || ! is_file( $extra ) ) {
				continue;
			}

			Custom_File::visit(
				$extra,
				static function ( array $product, mixed $raw ) use ( $take ): void {
					$take( $product, $raw, false );
				},
				Custom_Sources::PRICES === $source['id'] ? 'specs-offers' : 'specs-' . $source['id']
			);
		}

		$writer->finish();
		Store::specs_done( $connection );

		return true;
	}

	/**
	 * The joined sources' rows, each keyed by the code it shares with the catalog (2.1.8: any number of
	 * sources; a connection saved before has only its price list, read as before). Catalog columns stay
	 * when a source has them too.
	 *
	 * @param array<string, string> $credentials
	 * @param list<string>          $unread Ids of sources not downloaded or not joined.
	 * @param bool                  $pull   Download a source whose file is missing or not reused.
	 * @return list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, array<string, mixed>>}> Rows by code in a Lookup, so a large file stays out of memory.
	 */
	private static function joins( int $connection, array $credentials, bool $reuse, array &$unread, bool $pull = true ): array {
		$joins   = array();
		$catalog = Files::path( $connection, Custom_File::CATALOG );
		$again   = $pull ? Custom_Sources::again( $connection ) : array();

		foreach ( Custom_Sources::extra( $credentials ) as $source ) {
			$id    = $source['id'];
			$path  = Files::path( $connection, Custom_Sources::file( $id ) );
			$asked = in_array( $id, $again, true );

			// Reusing the files (a local rebuild) downloads only a source asked for again: a missing file
			// is an unread source, never a call to the supplier.
			if ( $pull && ( ! $reuse || $asked ) ) {
				try {
					Custom_File::pull( Custom_Sources::flat( $credentials, $source ), 'catalog', $path );
				} catch ( Supplier_Error $error ) {
					// The catalog and the other sources go on; this one's fields stay as they are (Gaps). Its
					// older copy goes: never read as current, and never the time of this refresh's data.
					wp_delete_file( $path );
					$unread[] = $id;

					if ( $asked ) {
						self::note_source( $connection, $id, array( 'count' => 0, 'read' => false, 'error' => $error->getMessage() ) );
						Custom_Sources::asked( $connection, $id );
					}

					continue;
				}

				if ( $asked ) {
					self::inspect( $connection, $credentials, $source, $catalog, $path );
					Custom_Sources::asked( $connection, $id );
					$credentials = Connections::credentials( (array) Connections::by_id( $connection ) );
				}
			}

			if ( ! is_file( $path ) ) {
				$unread[] = $id;
				continue;
			}

			$pair = self::pair( $connection, $credentials, $source, $catalog, $path );

			if ( '' === $pair['catalog'] || '' === $pair['offers'] ) {
				$unread[] = $id;
				continue;
			}

			// The keys the shop picked (or a pair found now) are what the Povezivanje tab shows.
			$probe = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
			$state = is_array( $probe['sources'][ $id ] ?? null ) ? $probe['sources'][ $id ] : array();

			if ( ( $state['join'] ?? null ) !== $pair && ! empty( $state['read'] ) ) {
				self::note_source( $connection, $id, array_merge( $state, array( 'joined' => true, 'join' => $pair, 'ambiguous' => false ) ) );
			}

			$key  = $pair['offers'];
			// Up to 32 characters (catalog_lookup.name). Every row of a code is kept (lists), never the last.
			$name = 'lst-' . $id . '-' . substr( md5( $key ), 0, 16 );
			$rows = Lookup::of(
				$connection,
				$name,
				$path,
				static function ( Lookup $rows ) use ( $path, $key, $id ): void {
					Custom_File::$source = $id;

					try {
						Custom_File::scan(
							$path,
							static function ( array $row ) use ( $rows, $key, $id ): void {
								$code = trim( (string) ( $row[ $key ] ?? '' ) );

								if ( '' !== $code ) {
									$rows->put( $code, $row + array( 'cbc_names' => self::spelled( $row, $id ) ) );
								}
							}
						);
					} finally {
						Custom_File::$source = 'katalog';
					}
				},
				false,
				true
			);

			$joins[] = array(
				'source'  => $id,
				'catalog' => $pair['catalog'],
				'offers'  => $pair['offers'],
				'rows'    => $rows,
			);
		}

		return $joins;
	}

	/**
	 * One or more sources of a connected own supplier downloaded again, alone (2.1.8): a check of one
	 * source, or a save that changed its address or login. The next refresh reuses every other file; the
	 * download goes through the call gate like every other.
	 *
	 * @param list<string> $ids
	 */
	public static function check_sources( int $connection, array $ids ): void {
		Custom_Sources::ask( $connection, $ids );

		foreach ( $ids as $id ) {
			self::note_source( $connection, $id, array( 'checking' => true ) );
		}

		self::reuse( $connection );
		\ConnectByCode\Hub\Catalog\Catalogs::queue( $connection );
	}

	/**
	 * What one source's check found (Custom::source_state()): records, keys, the pairs that join it; the
	 * pair found is stored for the refresh when the shop chose none.
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 */
	private static function inspect( int $connection, array $credentials, array $source, string $catalog_path, string $path ): void {
		$codes = new Codes( $connection );
		$main  = Custom_File::scan(
			$catalog_path,
			static function ( array $row ) use ( $codes ): void {
				$codes->add( 0, Custom_File::codes( $row ) );
			}
		);

		Custom_File::$source = $source['id'];

		try {
			$read = Custom_File::scan(
				$path,
				static function ( array $row ) use ( $codes ): void {
					$codes->add( 1, Custom_File::codes( $row ) );
				}
			);
		} finally {
			Custom_File::$source = Custom_Sources::MAIN;
		}

		$state = Custom::source_state( $credentials, $source, $main['keys'], $read, $codes );

		$codes->clear();
		self::note_source( $connection, $source['id'], $state, $state['joined'] && '' === $source['join_main'] ? $state['join'] : null );
	}

	/**
	 * Stores one source's state in the connection's probe (what the Povezivanje tab shows).
	 *
	 * @param array<string, mixed>                      $state
	 * @param array{catalog: string, offers: string}|null $join A pair found by values.
	 */
	private static function note_source( int $connection, string $id, array $state, ?array $join = null ): void {
		$stored = Connections::by_id( $connection );
		$probe  = json_decode( (string) ( null === $stored ? '' : ( Connections::credentials( $stored )['probe'] ?? '' ) ), true );
		$probe  = is_array( $probe ) ? $probe : array();

		$probe['sources']        = is_array( $probe['sources'] ?? null ) ? $probe['sources'] : array();
		$probe['sources'][ $id ] = $state;

		if ( null !== $join ) {
			if ( Custom_Sources::PRICES === $id ) {
				$probe['join'] = $join;
			} else {
				$probe['joins']        = is_array( $probe['joins'] ?? null ) ? $probe['joins'] : array();
				$probe['joins'][ $id ] = $join;
			}
		} elseif ( ! empty( $state['read'] ) && empty( $state['joined'] ) && Custom_Sources::PRICES !== $id ) {
			// A source that no longer joins clearly keeps no pair found before.
			unset( $probe['joins'][ $id ] );
		}

		Connections::merge_credentials( $connection, array( 'probe' => (string) wp_json_encode( $probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
	}

	/**
	 * The shop's pair, the stored one, or a pair found by comparing code values when the columns are named
	 * differently (stored for the next refresh).
	 *
	 * @param array<string, string> $credentials
	 * @param array<string, string> $source
	 * @return array{catalog: string, offers: string}
	 */
	private static function pair( int $connection, array $credentials, array $source, string $catalog_path, string $offers_path ): array {
		$stored = Custom_Sources::join( $credentials, $source );

		if ( '' !== $stored['catalog'] && '' !== $stored['offers'] ) {
			return $stored;
		}

		if ( ! is_file( $catalog_path ) || ! is_file( $offers_path ) ) {
			return array(
				'catalog' => '',
				'offers'  => '',
			);
		}

		$codes   = new Codes( $connection );
		$catalog = Custom_File::scan(
			$catalog_path,
			static function ( array $row ) use ( $codes ): void {
				$codes->add( 0, Custom_File::codes( $row ) );
			}
		);
		$offers  = Custom_File::scan(
			$offers_path,
			static function ( array $row ) use ( $codes ): void {
				$codes->add( 1, Custom_File::codes( $row ) );
			}
		);
		$pair    = Custom_File::join_pair( $catalog['keys'], $offers['keys'], $codes );

		$codes->clear();

		if ( '' === $pair['catalog'] || '' === $pair['offers'] ) {
			return $pair;
		}

		$stored = Connections::by_id( $connection );
		$probe  = json_decode( (string) ( null === $stored ? '' : ( Connections::credentials( $stored )['probe'] ?? '' ) ), true );
		$probe  = is_array( $probe ) ? $probe : array();

		if ( Custom_Sources::PRICES === $source['id'] ) {
			$probe['join'] = $pair;
		} else {
			$probe['joins']                  = is_array( $probe['joins'] ?? null ) ? $probe['joins'] : array();
			$probe['joins'][ $source['id'] ] = $pair;
		}

		Connections::merge_credentials(
			$connection,
			array(
				'probe' => (string) json_encode( $probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);

		return $pair;
	}

	private static function built( int $done, int $total ): string {
		$shown = number_format( $done, 0, ',', '.' );

		if ( $total <= 0 ) {
			return 'Slažem kategorije i proizvode… ' . $shown;
		}

		return 'Slažem kategorije i proizvode… ' . $shown . ' / ' . number_format( $total, 0, ',', '.' );
	}

	private static function built_pct( int $done, int $total ): int {
		if ( $total <= 0 ) {
			return 60;
		}

		return min( 95, 60 + (int) floor( 35 * min( 1, $done / $total ) ) );
	}

	public function refresh_offers( int $connection, array $credentials ): int {
		if ( ! Custom_Sources::classic_prices( $credentials ) ) {
			return self::refresh_sources( $connection, $credentials );
		}

		$map    = self::with_saved_fields( $connection, self::map( $credentials ) );
		$path   = Files::path( $connection, Custom_File::OFFERS );
		$writer = new Offer_Writer( $connection );

		// A price column the catalog and the price list both have, mapped as the catalog's (2.1.8): the price
		// stays the catalog's value of that field; the price list's column of the same name never replaces it.
		if ( '' !== $map['price'] && $map['price'] === (string) ( self::stored_settings( $connection )['price_catalog'] ?? '' ) ) {
			$writer->price_from_catalog( $map['price'] );
		}
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$pair   = Custom_File::stored_join( is_array( $probe ) ? ( $probe['join'] ?? '' ) : '' );

		$prices = Custom_Sources::find( $credentials, Custom_Sources::PRICES );

		// The price list with its own address and login; without one, the catalog file read as prices.
		if ( null !== $prices ) {
			Custom_File::pull( Custom_Sources::flat( $credentials, $prices ), 'catalog', $path );
		} else {
			Custom_File::pull( $credentials, 'offers', $path );
		}

		$registry            = new Field_Registry( $connection );
		Custom_File::$source = 'cjenik';
		$seen                = array();
		$clash               = array();

		try {
			Custom_File::scan(
				$path,
				static function ( array $row ) use ( $writer, $map, $pair, $registry, &$seen, &$clash ): void {
					$raw = self::offer_fields( $row );

					$registry->see( $raw );

					$code = '' === $pair['offers'] ? '' : trim( (string) ( $row[ $pair['offers'] ] ?? '' ) );

					if ( '' !== $map['sku'] && '' === trim( (string) ( $row[ $map['sku'] ] ?? '' ) ) && '' !== $code ) {
						$row[ $map['sku'] ] = $code;
					}

					$used = $map;

					if ( '' === $used['sku'] && '' !== $code ) {
						$row['sku'] = $code;
						$used['sku'] = 'sku';
					}

					// The price list's own fields (Source_Fields ids) too: a mapped price list column of a name the
					// catalog has as well is read under its id (2.1.8).
					$product = Custom_File::product( $row + $raw, $used );

					if ( null === $product ) {
						return;
					}

					// Several rows of one code that disagree on price or stock (2.1.8): neither is written, the
					// product's price and stock stay unknown (kept), never the last row's.
					$at   = substr( md5( $product['sku'], true ), 0, 8 );
					$sign = crc32( serialize( array( $product['price'], $product['stock'], $product['availability'], $product['on_request'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

					if ( isset( $clash[ $at ] ) ) {
						return;
					}

					if ( isset( $seen[ $at ] ) && $seen[ $at ] !== $sign ) {
						$clash[ $at ] = true;
						$writer->set(
							$product['sku'],
							array(
								'price'        => null,
								'retail_price' => null,
								'stock'        => null,
								'availability' => null,
								'on_sale'      => false,
								'on_request'   => false,
							)
						);

						return;
					}

					$seen[ $at ] = $sign;

					$writer->set(
						$product['sku'],
						array(
							'price'        => $product['price'],
							'retail_price' => null,
							'stock'        => $product['stock'],
							'availability' => $product['availability'],
							'on_sale'      => false,
							'on_request'   => $product['on_request'],
						),
						$row + $raw
					);
				}
			);
		} finally {
			Custom_File::$source = 'katalog';
		}

		$registry->save();

		return $writer->finish();
	}

	/**
	 * The price schedule of a supplier with sources of its own (2.1.8): each source refreshed with prices
	 * is downloaded again, and the catalog is rebuilt from the files on disk (no other download). Its rows
	 * carry the new prices and stock to the shop as any catalog change. A source that fails keeps its last
	 * file; its error is the run's error once the others are in.
	 *
	 * @param array<string, string> $credentials
	 */
	private static function refresh_sources( int $connection, array $credentials ): int {
		$failed = null;
		$got    = 0;

		foreach ( Custom_Sources::prices( $credentials ) as $source ) {
			try {
				Custom_File::pull( Custom_Sources::flat( $credentials, $source ), 'catalog', Files::path( $connection, Custom_Sources::file( $source['id'] ) ) );
				++$got;
			} catch ( Supplier_Error $error ) {
				// Its older copy goes, so the rebuild reads the source as unread (Gaps), never as current.
				wp_delete_file( Files::path( $connection, Custom_Sources::file( $source['id'] ) ) );
				$failed ??= $error;
			}
		}

		if ( $got > 0 ) {
			$fresh = Files::path( $connection, Custom_File::FRESH );

			file_put_contents( $fresh, '1' );
			chmod( $fresh, 0600 );
			\ConnectByCode\Hub\Catalog\Catalogs::queue( $connection );
		}

		if ( null !== $failed ) {
			throw $failed;
		}

		return 0;
	}

	/**
	 * A price list row's columns under their names as in the file (what this process read of them), for a
	 * Lookup row that a later slice reads without the file.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, string>
	 */
	private static function spelled( array $row, string $source = Custom_Sources::PRICES ): array {
		$names = array_intersect_key( Source_Fields::names( $source ), $row );

		return array_filter( $names, static fn ( string $name, string $key ): bool => $name !== $key, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * A price list row as fields of the price list: each column under its name as in the file, and the
	 * inner fields it already carries.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function offer_fields( array $row, string $source = Custom_Sources::PRICES ): array {
		$names  = Source_Fields::names( $source );
		$fields = array();
		$flat   = array();

		foreach ( $row as $key => $value ) {
			if ( 1 === preg_match( '/^f[0-9a-f]{12}$/', (string) $key ) ) {
				$fields[ $key ] = $value;
			} else {
				$flat[ $names[ $key ] ?? (string) $key ] = $value;
			}
		}

		return $fields + Source_Fields::data( $flat, $source );
	}

	public function fields(): array {
		$labels = array(
			'sku'         => '',
			'name'        => '',
			'price'       => '',
			'stock'       => '',
			'brand'       => '',
			'ean'         => '',
			'image'       => '',
			'description' => '',
		);

		return $labels;
	}

	/**
	 * An own supplier's columns are its fields; where each is comes from the registry.
	 */
	public function origins(): array {
		return array();
	}

	public function sources( array $credentials ): array {
		$sources = array();

		// A connection saved before 2.1.8 keeps the names its fields were shown under.
		$legacy = ! Custom_Sources::listed( $credentials );

		foreach ( Custom_Sources::of( $credentials ) as $source ) {
			$name = $source['name'];

			if ( $legacy ) {
				$name = Custom_Sources::MAIN === $source['id'] ? 'Katalog' : 'Cijene i zalihe';
			}

			$flat                      = Custom_Sources::flat( $credentials, $source );
			$sources[ $source['id'] ] = array( $name, self::file_name( 'ftp' === $flat['mode'] ? $flat['catalog_path'] : $flat['url'] ) );
		}

		return $sources;
	}

	/**
	 * The file's name from its address or server path, without a query; '' when it names a secret.
	 */
	private static function file_name( string $address ): string {
		$path = (string) wp_parse_url( trim( $address ), PHP_URL_PATH );
		$name = rawurldecode( basename( $path ) );

		return '' === $name || Source_Fields::secret( $name ) ? '' : mb_substr( $name, 0, 120 );
	}

	public function scan_fields( int $connection, Field_Registry $registry ): bool {
		$whole = true;

		$row         = Connections::by_id( $connection );
		$credentials = null === $row ? array() : Connections::credentials( $row );

		foreach ( array_column( Custom_Sources::of( $credentials ), 'id' ) as $source ) {
			$path = Files::path( $connection, Custom_Sources::file( $source ) );

			if ( ! $whole || ! is_file( $path ) ) {
				continue;
			}

			Custom_File::$source = $source;

			try {
				Custom_File::scan(
					$path,
					static function ( array $row ) use ( $registry, $source, &$whole ): bool {
						if ( ! $registry->record() ) {
							return true;
						}

						$registry->see( Custom_Sources::MAIN === $source ? $row : $row + self::offer_fields( $row, $source ) );

						if ( $registry->time_up() ) {
							$whole = false;
						}

						return $whole;
					}
				);
			} finally {
				Custom_File::$source = 'katalog';
			}
		}

		$registry->save();

		return $whole;
	}

	/**
	 * Field list for one connection: the standard columns plus every key the file had.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, string>
	 */
	/**
	 * One pass over the files already on disk, so a connection checked before empty keys were kept
	 * still lists every tag. Later reads use the stored probe.
	 */
	public static function remember_keys( int $connection ): void {
		$row = Connections::by_id( $connection );

		if ( null === $row ) {
			return;
		}

		$credentials = Connections::credentials( $row );
		$probe       = json_decode( (string) ( $credentials['probe'] ?? '' ), true );

		if ( ! is_array( $probe ) || ! empty( $probe['all_keys'] ) ) {
			return;
		}

		$catalog = Files::path( $connection, Custom_File::CATALOG );

		if ( ! is_file( $catalog ) ) {
			return;
		}

		try {
			$keys = Custom_File::scan( $catalog )['keys'];

			foreach ( Custom_Sources::extra( $credentials ) as $source ) {
				$extra = Files::path( $connection, Custom_Sources::file( $source['id'] ) );

				if ( is_file( $extra ) ) {
					$keys = array_merge( $keys, Custom_File::scan( $extra )['keys'] );
				}
			}

			$keys = array_values( array_unique( $keys ) );
			sort( $keys );
		} catch ( \Throwable ) {
			return;
		}

		$probe['keys']     = $keys;
		$probe['all_keys'] = true;

		Connections::merge_credentials(
			$connection,
			array(
				'probe' => (string) json_encode( $probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);
	}

	public static function fields_of( array $credentials ): array {
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$keys   = is_array( $probe ) && is_array( $probe['keys'] ?? null ) ? $probe['keys'] : array();
		$fields = array();

		foreach ( $keys as $key ) {
			$key = Custom_File::key( (string) $key );

			// Inner fields (Source_Fields ids) come with their source and path from the registry.
			if ( '' !== $key && ! isset( $fields[ $key ] ) && 1 !== preg_match( '/^f[0-9a-f]{12}$/', $key ) ) {
				$fields[ $key ] = $key;
			}
		}

		return $fields;
	}

	/**
	 * What the field step must map before the supplier can be saved.
	 *
	 * @param array<string, string> $credentials
	 * @return array{targets: list<string>, stock: string}
	 */
	public static function needs( array $credentials ): array {
		$map = self::role_map( $credentials );

		return array(
			'targets' => array( 'sku', 'name', 'regular_price' ),
			'stock'   => $map['stock'],
		);
	}

	/**
	 * @param array<string, string> $credentials
	 * @return array{sku: string, name: string, price: string, category: string, brand: string, stock: string}
	 */
	public static function role_map( array $credentials ): array {
		$map = json_decode( (string) ( $credentials['map'] ?? '' ), true );

		return array(
			'sku'      => Custom_File::key( (string) ( is_array( $map ) ? ( $map['sku'] ?? '' ) : '' ) ),
			'name'     => Custom_File::key( (string) ( is_array( $map ) ? ( $map['name'] ?? '' ) : '' ) ),
			'price'    => Custom_File::key( (string) ( is_array( $map ) ? ( $map['price'] ?? '' ) : '' ) ),
			'category' => Custom_File::key( (string) ( is_array( $map ) ? ( $map['category'] ?? '' ) : '' ) ),
			'brand'    => Custom_File::key( (string) ( is_array( $map ) ? ( $map['brand'] ?? '' ) : '' ) ),
			'stock'    => Custom_File::key( (string) ( is_array( $map ) ? ( $map['stock'] ?? '' ) : '' ) ),
		);
	}

	public function private_image_hosts(): array {
		return array();
	}

	public function fetch_image( array $credentials, string $url, string $path ): void {
		throw new Supplier_Error( 'no_image', 'Ovaj izvor nema zaštićene slike.' );
	}

	/**
	 * On the first save, copy the mapped šifra, naziv and cijena onto the catalog rows. Until then each row
	 * keeps a temporary id so categories and brands can be counted. Runs in slices (Jobs\Custom_Identity),
	 * a page at a time in key order, and each slice is safe to repeat:
	 * - mark: a row whose SKU changes moves aside ("~" + its id), every other row takes name and price;
	 * - place: each moved row, in the same order, takes its new SKU and name and price; a SKU a row already
	 *   holds stays with that row and the moved one keeps its id (never two rows with one SKU).
	 *
	 * @param array<string, mixed> $fields Saved mapping.
	 * @return array{0: string, 1: string}|null Phase and last key of the next slice; null when done.
	 */
	public static function apply_identity( int $connection, array $fields, string $phase = 'mark', string $after = '', float $until = INF, string $identity = '' ): ?array {
		$keys = array(
			'sku'           => $identity,
			'name'          => '',
			'regular_price' => '',
		);

		foreach ( $fields as $key => $target ) {
			if ( is_string( $target ) && isset( $keys[ $target ] ) && '' === $keys[ $target ] ) {
				$keys[ $target ] = (string) $key;
			}
		}

		if ( array() === array_filter( $keys ) ) {
			return null;
		}

		$aside = 'place' === $phase;
		$done  = 0;

		do {
			$rows = Db::rows(
				'SELECT sku, name, price, content FROM {catalog_products} WHERE connection_id = ? AND sku ' . ( $aside ? '' : 'NOT ' ) . "LIKE '~%' AND sku > ? ORDER BY sku LIMIT 500",
				array( $connection, $after )
			);

			foreach ( $rows as $row ) {
				// Each slice moves on by at least one row.
				if ( $done++ > 0 && microtime( true ) >= $until ) {
					return array( $aside ? 'place' : 'mark', $after );
				}

				$after   = (string) $row['sku'];
				$content = json_decode( (string) $row['content'], true );
				$content = is_array( $content ) ? $content : array();
				$old     = $aside ? substr( $after, 1 ) : $after;
				$sku     = '' !== $keys['sku'] ? mb_substr( trim( (string) ( $content[ $keys['sku'] ] ?? '' ) ), 0, 64 ) : '';
				$name    = '' !== $keys['name'] ? mb_substr( trim( (string) ( $content[ $keys['name'] ] ?? '' ) ), 0, 255 ) : '';
				$price   = '' !== $keys['regular_price'] ? Custom_File::money( (string) ( $content[ $keys['regular_price'] ] ?? '' ) ) : null;
				$new     = '' !== $sku ? $sku : $old;

				if ( ! $aside && $new !== $old ) {
					Db::run( 'UPDATE {catalog_products} SET sku = ? WHERE connection_id = ? AND sku = ?', array( '~' . $old, $connection, $old ) );
					continue;
				}

				if ( $aside ) {
					$held = static fn ( string $code ): bool => null !== Db::value( 'SELECT 1 FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $connection, $code ) );
					$new  = ! $held( $new ) ? $new : ( ! $held( $old ) ? $old : $after );
				}

				$sets   = array();
				$params = array();

				if ( $new !== $after ) {
					$sets[]   = 'sku = ?';
					$params[] = $new;
				}

				if ( '' !== $name && $name !== (string) $row['name'] ) {
					$sets[]   = 'name = ?';
					$params[] = $name;
				}

				if ( null !== $price && ( null === $row['price'] || round( $price, 4 ) !== round( (float) $row['price'], 4 ) ) ) {
					$sets[]   = 'price = ?';
					$params[] = $price;
				}

				if ( array() !== $sets ) {
					Db::run( 'UPDATE {catalog_products} SET ' . implode( ', ', $sets ) . ' WHERE connection_id = ? AND sku = ?', array_merge( $params, array( $connection, $after ) ) );
				}
			}
		} while ( 500 === count( $rows ) );

		return $aside ? null : self::apply_identity( $connection, $fields, 'place', '', $until, $identity );
	}

	/**
	 * The first catalog of a new own connection (2.1.8): without a saved column map, the categories come
	 * from the recommended field (the shop picks another on the Kategorije tab); SKU, name, price, brand
	 * and stock are mapped on the Polja tab, never here.
	 */
	public static function first_map( int $connection ): void {
		$row         = Connections::by_id( $connection );
		$credentials = null === $row ? array() : Connections::credentials( $row );

		if ( null === $row || '' !== (string) ( $credentials['map'] ?? '' ) ) {
			return;
		}

		$probe = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$guess = is_array( $probe ) && is_array( $probe['guess'] ?? null ) ? $probe['guess'] : array();
		$map   = array_fill_keys( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ), '' );

		$map['category'] = Custom_File::key( (string) ( $guess['category'] ?? '' ) );

		Connections::merge_credentials( $connection, array( 'map' => (string) wp_json_encode( $map ) ) );
	}

	/**
	 * Marks the catalog file already on disk as fresh, so the rebuild reads it instead of downloading again.
	 */
	public static function reuse( int $connection ): void {
		$path  = Files::path( $connection, Custom_File::CATALOG );
		$fresh = Files::path( $connection, Custom_File::FRESH );

		if ( ! is_file( $path ) || is_file( $fresh ) ) {
			return;
		}

		file_put_contents( $fresh, '1' );
		chmod( $fresh, 0600 );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function stored_settings( int $connection ): array {
		$stored   = Connections::by_id( $connection );
		$settings = is_array( $stored ) && is_string( $stored['settings'] ?? null ) ? json_decode( $stored['settings'], true ) : null;

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * The supplier field that identifies a product (its row in the catalog and its link). Fixed with the first
	 * saved mapping (2.1.7: settings "identity"); a mapping saved before has it on the field mapped to SKU.
	 * The shop's SKU is a mapping of its own and may come from another field.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function identity( array $settings ): string {
		if ( is_string( $settings['identity'] ?? null ) && '' !== $settings['identity'] ) {
			return $settings['identity'];
		}

		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $target ) {
			if ( in_array( 'sku', (array) $target, true ) ) {
				return (string) $key;
			}
		}

		return '';
	}

	/**
	 * @param mixed $raw
	 * @return array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>}
	 */
	public static function variation_map( mixed $raw ): array {
		$out = array(
			'list'       => '',
			'parent'     => '',
			'fallback'   => '',
			'sku'        => '',
			'price'      => '',
			'stock'      => '',
			'attributes' => array(),
		);

		if ( ! is_array( $raw ) ) {
			return $out;
		}

		foreach ( array( 'list', 'parent', 'fallback', 'sku', 'price', 'stock' ) as $key ) {
			$out[ $key ] = Custom_File::key( (string) ( $raw[ $key ] ?? '' ) );
		}

		foreach ( is_array( $raw['attributes'] ?? null ) ? $raw['attributes'] : array() as $name => $taxonomy ) {
			$name = Custom_File::key( (string) $name );

			if ( '' === $name ) {
				continue;
			}

			$taxonomy = Custom_File::key( (string) $taxonomy );
			$out['attributes'][ $name ] = 1 === preg_match( '/^pa_[a-z0-9_-]{1,32}$/', $taxonomy ) ? $taxonomy : '';
		}

		return $out;
	}

	/**
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $map
	 */
	public static function variations_active( array $map ): bool {
		return '' !== $map['list'] || '' !== $map['parent'];
	}

	/**
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $map
	 */
	public static function variation_error( array $map ): string {
		if ( '' !== $map['list'] && ( '' === $map['sku'] || array() === $map['attributes'] ) ) {
			return 'Za listu izvedbi odaberi šifru izvedbe i barem jedan atribut.';
		}

		if ( '' === $map['list'] && '' !== $map['parent'] && array() === $map['attributes'] ) {
			return 'Za šifru roditelja odaberi barem jedan atribut izvedbe.';
		}

		if ( '' === $map['list'] && '' === $map['parent'] && array() !== $map['attributes'] ) {
			return 'Atribut izvedbe treba listu izvedbi ili šifru roditelja.';
		}

		return '';
	}

	/**
	 * @param list<array<string, mixed>> $axes
	 * @return array<string, string>
	 */
	private static function taxonomy_map( array $axes ): array {
		$map = array();

		foreach ( $axes as $axis ) {
			$name = trim( (string) ( $axis['name'] ?? '' ) );
			$tax  = trim( (string) ( $axis['taxonomy'] ?? '' ) );

			if ( '' !== $name && '' !== $tax ) {
				$map[ $name ] = $tax;
			}
		}

		return $map;
	}

	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, array<string, mixed>>}> $offers
	 */
	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, array<string, mixed>>}> $offers
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $shape
	 */
	private static function refresh_mapped( int $connection, string $path, Product_Writer $writer, array $map, array &$tree, array $offers, array $shape, callable $stage, int $total, int &$done, float &$marked ): void {
		// Rows of variations wait in the lookup table, not in memory, so the read goes on in slices (Run);
		// they are grouped once the whole file is read, in the file's order, as before.
		$pending = Lookup::spool( $connection, 'custom-pending', null === Run::cursor( 'products' ) );
		$waiting = 0;
		$buckets = array();
		$first   = array();
		$failed  = array();

		Run::keep( 'pending', $waiting );
		Run::keep( 'buckets', $buckets );
		Run::keep( 'first', $first );
		Run::keep( 'failed', $failed );

		$tick = static function () use ( $stage, $total, &$done, &$marked ): void {
			$now = microtime( true );

			if ( ( $now - $marked ) < 1 ) {
				return;
			}

			$marked = $now;
			$stage( 'products', self::built_pct( $done, $total ), self::built( $done, $total ) );
		};

		Custom_File::visit(
			$path,
			static function ( array $row, mixed $raw ) use ( $writer, $map, &$tree, $offers, $shape, $pending, &$waiting, &$buckets, &$first, &$done, $tick ): void {
				$row = self::with_offer( $row, $offers );

				if ( '' !== $shape['list'] ) {
					$parent_sku = trim( (string) ( $row[ $map['sku'] ] ?? '' ) );

					if ( '' === $parent_sku && '' !== $shape['fallback'] ) {
						$parent_sku = trim( (string) ( $row[ $shape['fallback'] ] ?? '' ) );
					}

					$found = Custom_File::mapped_list( $raw, $shape, $parent_sku );

					if ( 'family' === $found['status'] ) {
						if ( '' !== $map['sku'] ) {
							$row[ $map['sku'] ] = $parent_sku;
						}

						$done += self::write_family( $writer, $map, $tree, $row, $found, $offers );
						$tick();

						return;
					}

					if ( 'skip' === $found['status'] ) {
						return;
					}

					if ( 'plain' === $found['status'] ) {
						if ( self::write_row( $writer, $map, $tree, $row ) ) {
							++$done;
							$tick();
						}

						return;
					}
				}

				if ( '' !== $shape['parent'] ) {
					$pending->put( Lookup::number( $waiting ), $row );
					Custom_File::group_row( $buckets, $first, $waiting++, $row, $shape, $map['sku'] );

					return;
				}

				if ( self::write_row( $writer, $map, $tree, $row ) ) {
					++$done;
					$tick();
				}
			},
			'products'
		);

		if ( '' === $shape['parent'] ) {
			return;
		}

		// Families first, in the order their codes first appear, then the plain rows in the file's order; both
		// go on from where the last slice stopped (the family position or the row).
		$from = Run::cursor( 'families' );
		$from = is_array( $from ) ? $from : array( 'g', 0 );
		$at   = -1;

		foreach ( 'g' === $from[0] ? $buckets : array() as $code => $indexes ) {
			if ( ++$at < $from[1] || count( $indexes ) < 2 ) {
				continue;
			}

			Run::boundary( 'families', static fn (): array => array( 'g', $at ) );

			$code   = (string) $code;
			$parent = $first[ $code ] ?? null;
			$rows   = $pending->many( null === $parent ? $indexes : array_merge( $indexes, array( $parent ) ) );
			$group  = Custom_File::group_of( $code, $indexes, $parent, $rows, $shape, $map['sku'], $map['name'] );

			if ( null === $group ) {
				$failed[ $code ] = true;
				continue;
			}

			$done += self::write_family( $writer, $map, $tree, $group['row'], $group, $offers );
			$tick();
		}

		$taken = array();

		foreach ( $buckets as $code => $indexes ) {
			if ( count( $indexes ) < 2 || isset( $failed[ (string) $code ] ) ) {
				continue;
			}

			foreach ( $indexes as $index ) {
				$taken[ $index ] = true;
			}

			if ( isset( $first[ (string) $code ] ) ) {
				$taken[ $first[ (string) $code ] ] = true;
			}
		}

		foreach ( $pending->from( 'p' === $from[0] ? (int) $from[1] : 0, $taken ) as $index => $row ) {
			Run::boundary( 'families', static fn (): array => array( 'p', $index ) );

			if ( self::write_row( $writer, $map, $tree, $row ) ) {
				++$done;
				$tick();
			}
		}
	}

	/**
	 * A catalog row with the rows of every joined source that share its code (2.1.8).
	 *
	 * Every column of a joined source is a field of its own under that source. One named like a column read
	 * before (the catalog, an earlier source) keeps the earlier value under the shared name. Several rows of
	 * one code make one value per column: the same value once, different values a list in the file's order
	 * (pictures, specifications, tags take it). Such a column is in cbc_many, so a destination of one value
	 * never takes one of them (Feed::fields(), Custom_File::product()).
	 *
	 * @param array<string, mixed>                                                                    $row
	 * @param list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, mixed>}> $offers
	 * @return array<string, mixed>
	 */
	private static function with_offer( array $row, array $offers ): array {
		// Before the first save a row is known by a hash of the main catalog's own columns: joined values
		// (a key picked later, a new price) never give it another code.
		$row['cbc_own'] ??= substr( hash( 'sha256', (string) json_encode( $row ) ), 0, 16 );
		$many            = array();

		foreach ( is_array( $row['cbc_many'] ?? null ) ? $row['cbc_many'] : array() as $key ) {
			$many[ (string) $key ] = true;
		}

		foreach ( $offers as $join ) {
			$id = $row[ $join['catalog'] ] ?? '';
			$id = is_scalar( $id ) ? trim( (string) $id ) : '';

			if ( '' === $id ) {
				continue;
			}

			$found = $join['rows'][ $id ] ?? null;

			if ( ! is_array( $found ) || array() === $found ) {
				continue;
			}

			[ $offer, $names, $split ] = self::merged( array_is_list( $found ) ? $found : array( $found ) );
			$source                    = $join['source'];

			foreach ( $offer as $name => $value ) {
				$name = (string) $name;

				if ( 1 === preg_match( '/^f[0-9a-f]{12}$/', $name ) ) {
					continue;
				}

				foreach ( Source_Fields::data( array( $names[ $name ] ?? $name => $value ), $source ) as $key => $data ) {
					if ( array_key_exists( $key, $row ) ) {
						continue;
					}

					$row[ $key ] = $data;

					if ( isset( $split[ $name ] ) ) {
						$many[ $key ] = true;
					}
				}

				if ( ! array_key_exists( $name, $row ) ) {
					Source_Fields::name( $name, $source, $names[ $name ] ?? $name, false );

					if ( isset( $split[ $name ] ) ) {
						$many[ $name ] = true;
					}
				}
			}

			$row += $offer;
		}

		if ( array() !== $many ) {
			$keys = array_keys( $many );
			sort( $keys );
			$row['cbc_many'] = $keys;

			foreach ( $keys as $key ) {
				self::$split[ $key ] = ( self::$split[ $key ] ?? 0 ) + 1;
			}
		}

		return $row;
	}

	/**
	 * The rows of one code as one row: a column with one value keeps it, a column with different values is
	 * the list of them in the file's order (each once). The column names as spelled in the file go with it.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, true>} Row, names, columns with different values.
	 */
	private static function merged( array $rows ): array {
		$names = array();
		$cols  = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$names += is_array( $row['cbc_names'] ?? null ) ? $row['cbc_names'] : array();
			unset( $row['cbc_names'] );

			foreach ( $row as $name => $value ) {
				$cols[ (string) $name ][] = $value;
			}
		}

		if ( 1 === count( $rows ) ) {
			return array( array_map( static fn ( array $values ) => $values[0], $cols ), $names, array() );
		}

		$out   = array();
		$split = array();

		foreach ( $cols as $name => $values ) {
			$flat   = array();
			$nested = false;

			foreach ( $values as $value ) {
				if ( is_array( $value ) ) {
					$nested = true;
					break;
				}

				$text = trim( (string) $value );

				if ( '' !== $text && ! in_array( $text, $flat, true ) ) {
					$flat[] = $text;
				}
			}

			// A nested value (a JSON object) stays whole: one when every row has the same, else the list.
			if ( $nested ) {
				$unique = array_values( array_unique( array_map( 'serialize', $values ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$out[ $name ] = 1 === count( $unique ) ? $values[0] : $values;

				if ( count( $unique ) > 1 ) {
					$split[ $name ] = true;
				}

				continue;
			}

			$out[ $name ] = match ( count( $flat ) ) {
				0       => '',
				1       => $flat[0],
				default => $flat,
			};

			if ( count( $flat ) > 1 ) {
				$split[ $name ] = true;
			}
		}

		return array( $out, $names, $split );
	}

	/**
	 * Specifications from the joined rows of the source a mapped field belongs to: rows with a name and a
	 * value column give one pair each; otherwise each row's text of the field ("Boja: crna").
	 *
	 * @param array<string, list<array<string, mixed>>> $joined Rows by source.
	 * @return list<array{0: string, 1: string, 2: string, 3: bool}>
	 */
	private static function source_pairs( array $joined, string $key ): array {
		foreach ( $joined as $source => $rows ) {
			$column = null;

			foreach ( $rows as $row ) {
				$names = is_array( $row['cbc_names'] ?? null ) ? $row['cbc_names'] : array();

				foreach ( array_keys( $row ) as $name ) {
					$name = (string) $name;

					if ( 'cbc_names' !== $name && ( $name === $key || Source_Fields::id( $source, $names[ $name ] ?? $name ) === $key ) ) {
						$column = $name;
						break 2;
					}
				}
			}

			if ( null === $column ) {
				continue;
			}

			$clean = array_map(
				static function ( array $row ): array {
					unset( $row['cbc_names'] );

					return $row;
				},
				$rows
			);
			$pairs = Custom_File::record_pairs( $clean );

			if ( array() !== $pairs ) {
				return $pairs;
			}

			$pairs = array();

			foreach ( $clean as $row ) {
				if ( is_scalar( $row[ $column ] ?? null ) ) {
					$pairs = array_merge( $pairs, Custom_File::text_pairs( (string) $row[ $column ] ) );
				}
			}

			return $pairs;
		}

		return array();
	}

	/**
	 * The rows of every joined source for a catalog row, as read from the file (one list per source).
	 *
	 * @param array<string, mixed> $row
	 * @param list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, mixed>}> $offers
	 * @return array<string, list<array<string, mixed>>>
	 */
	private static function joined_rows( array $row, array $offers ): array {
		$out = array();

		foreach ( $offers as $join ) {
			$id = $row[ $join['catalog'] ] ?? '';
			$id = is_scalar( $id ) ? trim( (string) $id ) : '';

			if ( '' === $id ) {
				continue;
			}

			$found = $join['rows'][ $id ] ?? null;

			if ( is_array( $found ) && array() !== $found ) {
				$out[ $join['source'] ] = array_is_list( $found ) ? $found : array( $found );
			}
		}

		return $out;
	}

	/**
	 * The product's category: from the mapped field, or, when joined rows give it different values, the
	 * category the product has (never one of them picked, never none).
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, string> $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 */
	private static function category( array $row, array $map, array &$tree, string $sku ): string {
		$value = $row[ $map['category'] ] ?? '';

		if ( ! is_array( $value ) ) {
			return Custom_File::leaf( (string) $value, $tree );
		}

		$kept = (string) Db::value( 'SELECT category_id FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( self::$building, $sku ) );

		if ( Store::NO_CATEGORY === $kept ) {
			return '';
		}

		// A new product: no category can be told, so the active category choice never takes it in.
		if ( '' === $kept || Store::SPLIT_CATEGORY === $kept ) {
			return Store::SPLIT_CATEGORY;
		}

		// The category and its parents stay in the tree this build writes.
		for ( $id = $kept, $depth = 0; '' !== $id && ! isset( $tree[ $id ] ) && $depth < 50; ++$depth ) {
			$known = Db::row( 'SELECT parent_id, name FROM {catalog_categories} WHERE connection_id = ? AND category_id = ?', array( self::$building, $id ) );

			if ( null === $known ) {
				break;
			}

			$tree[ $id ] = array(
				'id'     => $id,
				'parent' => (string) $known['parent_id'],
				'name'   => (string) $known['name'],
			);
			$id          = (string) $known['parent_id'];
		}

		return $kept;
	}

	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param array<string, mixed> $row
	 */
	private static function write_row( Product_Writer $writer, array $map, array &$tree, array $row ): bool {
		$product = Custom_File::product( $row, $map );

		if ( null === $product ) {
			return false;
		}

		$product['category'] = self::category( $row, $map, $tree, $product['sku'] );
		$writer->add( $product );

		return true;
	}

	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param array<string, mixed> $row
	 * @param array{attributes: list<array{name: string, options: list<string>}>, children: list<array{sku: string, attrs: array<string, string>, fields: array<string, mixed>}>, parent?: string} $found
	 * @param list<array{source: string, catalog: string, offers: string, rows: Lookup|array<string, array<string, mixed>>}> $offers
	 */
	private static function write_family( Product_Writer $writer, array $map, array &$tree, array $row, array $found, array $offers ): int {
		$source = $row;

		if ( isset( $found['parent'] ) && '' !== $found['parent'] ) {
			$source[ $map['sku'] ] = $found['parent'];

			if ( '' !== $map['price'] ) {
				unset( $source[ $map['price'] ] );
			}

			if ( '' !== $map['stock'] ) {
				unset( $source[ $map['stock'] ] );
			}
		}

		$parent = Custom_File::product( $source, $map );

		if ( null === $parent ) {
			return 0;
		}

		$parent['price']                   = null;
		$parent['retail_price']            = null;
		$parent['stock']                   = null;
		$parent['availability']            = null;
		$parent['on_request']              = false;
		$parent['category']                = self::category( $row, $map, $tree, $parent['sku'] );
		$parent['content']['cbc_variable'] = $found['attributes'];

		if ( '' !== $map['price'] ) {
			unset( $parent['content'][ $map['price'] ] );
		}

		$writer->add( $parent );

		$count      = 1;
		$parent_sku = $parent['sku'];
		$seen       = array( $parent_sku => true );

		foreach ( $found['children'] as $child ) {
			$sku = trim( (string) ( $child['sku'] ?? '' ) );

			if ( '' === $sku || isset( $seen[ $sku ] ) ) {
				continue;
			}

			$seen[ $sku ] = true;
			$child_row    = $row;

			foreach ( is_array( $child['fields'] ?? null ) ? $child['fields'] : array() as $name => $value ) {
				if ( is_scalar( $value ) ) {
					$child_row[ Custom_File::key( (string) $name ) ] = $value;
				}
			}

			$child_row[ $map['sku'] ] = $sku;

			if ( array_key_exists( 'money', $child ) && is_numeric( $child['money'] ) && '' !== $map['price'] ) {
				$child_row[ $map['price'] ] = $child['money'];
			} else {
				self::apply_child_price( $child_row, $map['price'], is_array( $child['fields'] ?? null ) ? $child['fields'] : array() );
			}

			if ( array_key_exists( 'units', $child ) && '' !== $map['stock'] ) {
				$child_row[ $map['stock'] ] = $child['units'];
			}

			if ( '' !== $map['name'] && '' === trim( (string) ( $child_row[ $map['name'] ] ?? '' ) ) ) {
				$child_row[ $map['name'] ] = (string) ( $row[ $map['name'] ] ?? $parent['name'] );
			}

			foreach ( array( $map['price'], $map['stock'] ) as $key ) {
				if ( '' !== $key && '' === trim( (string) ( $child_row[ $key ] ?? '' ) ) ) {
					unset( $child_row[ $key ] );
				}
			}

			$child_row = self::with_offer( $child_row, $offers );
			$product   = Custom_File::product( $child_row, $map );

			if ( null === $product ) {
				continue;
			}

			$product['sku']                   = mb_substr( $sku, 0, 64 );
			$product['category']              = $parent['category'];
			$product['content']['cbc_parent'] = $parent_sku;
			$product['content']['cbc_attrs']  = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
			$taxonomy                         = self::taxonomy_map( $found['attributes'] );

			if ( array() !== $taxonomy ) {
				$product['content']['cbc_taxonomy'] = $taxonomy;
			}

			$writer->add( $product );
			++$count;
		}

		return $count;
	}

	/**
	 * The variation's own price fills the mapped price column. The parent range stays on the parent row.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $fields
	 */
	private static function apply_child_price( array &$row, string $price_key, array $fields ): void {
		if ( '' === $price_key ) {
			return;
		}

		foreach ( array( 'price', 'regularprice', 'saleprice', 'myprice', 'cost' ) as $token ) {
			foreach ( $fields as $name => $value ) {
				if ( ! is_scalar( $value ) ) {
					continue;
				}

				$field = str_replace( array( '_', '-' ), '', Custom_File::key( (string) $name ) );

				if ( $field !== $token ) {
					continue;
				}

				$money = Custom_File::money( (string) $value );

				if ( null === $money ) {
					continue;
				}

				$row[ $price_key ] = $money;

				return;
			}
		}
	}

	/**
	 * Saved Woo fields win for šifra, naziv and cijena. Category, brand and stock stay on the connect step.
	 *
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @return array{sku: string, name: string, price: string, category: string, brand: string, stock: string}
	 */
	private static function with_saved_fields( int $connection, array $map ): array {
		$fields = self::stored_settings( $connection )['fields'] ?? null;

		if ( ! is_array( $fields ) ) {
			return $map;
		}

		// The product's identity is the key it was first saved with (2.1.7), never the shop's SKU mapping.
		$sku   = Custom_File::key( self::identity( self::stored_settings( $connection ) ) );
		$name  = '';
		$price = '';

		foreach ( $fields as $key => $target ) {
			$key = Custom_File::key( (string) $key );

			if ( '' === $key ) {
				continue;
			}

			if ( 'name' === $target && '' === $name ) {
				$name = $key;
			}

			if ( 'regular_price' === $target && '' === $price ) {
				$price = $key;
			}
		}

		if ( '' !== $sku ) {
			$map['sku'] = $sku;
		}

		if ( '' !== $name ) {
			$map['name'] = $name;
		}

		if ( '' !== $price ) {
			$map['price'] = $price;
		}

		return $map;
	}

	/**
	 * @param array<string, string> $credentials
	 * @return array{sku: string, name: string, price: string, category: string, brand: string, stock: string}
	 */
	private static function map( array $credentials ): array {
		$map = json_decode( (string) ( $credentials['map'] ?? '' ), true );

		if ( ! is_array( $map ) ) {
			throw new Supplier_Error( 'keys', 'Najprije potvrdi ključeve kataloga.' );
		}

		return array(
			'sku'      => Custom_File::key( (string) $map['sku'] ),
			'name'     => Custom_File::key( (string) $map['name'] ),
			'price'    => Custom_File::key( (string) $map['price'] ),
			'category' => Custom_File::key( (string) ( $map['category'] ?? '' ) ),
			'brand'    => Custom_File::key( (string) ( $map['brand'] ?? '' ) ),
			'stock'    => Custom_File::key( (string) ( $map['stock'] ?? '' ) ),
		);
	}

}
