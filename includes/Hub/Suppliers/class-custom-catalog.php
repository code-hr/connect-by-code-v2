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

	public function refresh( int $connection, array $credentials, callable $stage ): void {
		$map   = self::with_saved_fields( $connection, self::map( $credentials ) );
		$path  = Files::path( $connection, Custom_File::CATALOG );
		$fresh = Files::path( $connection, Custom_File::FRESH );

		if ( ! is_file( $path ) || ( ! is_file( $fresh ) && ! Run::pinned() ) ) {
			$stage( 'file', 20, 'Preuzimam katalog…' );
			Custom_File::pull( $credentials, 'catalog', $path );
		}

		$offers = self::offer_rows( $connection, $credentials, is_file( $fresh ) || Run::pinned() );

		if ( is_file( $fresh ) ) {
			unlink( $fresh );
		}

		$link              = (string) ( $credentials['url'] ?? '' );
		Custom_File::$base = 1 === preg_match( '#^https?://#i', $link ) ? $link : '';

		// A price file that could not be joined to the catalog is read, but none of its columns reach a product:
		// its fields are unknown, never empty, until a refresh joins it again (2.1.4). Unread from now on, read
		// again only once every row is written with it.
		$unread = Custom_File::has_offers( $credentials ) && '' === $offers['catalog'] ? array( 'cjenik' ) : array();

		if ( array() !== $unread ) {
			Gaps::unread( $connection, array_merge( Gaps::unread_of( $connection ), $unread ), Gaps::source_message( $unread ) );
		}

		try {
			$this->build( $connection, $credentials, $stage, $path, $map, $offers );
		} finally {
			Custom_File::$base = '';
		}

		Gaps::unread( $connection, $unread, Gaps::source_message( $unread ) );
	}

	/**
	 * @param array<string, string> $credentials
	 * @param array<string, string> $map
	 * @param array<string, mixed>  $offers
	 */
	private function build( int $connection, array $credentials, callable $stage, string $path, array $map, array $offers ): void {
		$seen   = Run::seen_at( $connection );
		$writer = new Product_Writer( $connection, $seen );
		$tree   = array();
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$total  = is_array( $probe ) ? max( 0, (int) ( $probe['count'] ?? 0 ) ) : 0;
		$done   = 0;
		$marked = 0.0;

		Run::keep( 'tree', $tree );
		Run::keep( 'done', $done );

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

		$offers_path = Files::path( $connection, Custom_File::OFFERS );
		$offers      = is_file( $offers_path ) ? self::offer_rows( $connection, $credentials, true ) : array(
			'catalog' => '',
			'offers'  => '',
			'rows'    => array(),
		);
		$writer = new Spec_Writer( $connection, true );
		$parsed = 0;
		$seen   = array();

		Run::keep( 'parsed', $parsed );
		Run::keep( 'seen', $seen );

		$take = static function ( array $product, mixed $raw, bool $merge ) use ( &$parsed, &$seen, $writer, $offers, $spec_keys, $sku_key ): void {
			if ( $merge && '' !== $offers['catalog'] ) {
				$id = trim( (string) ( $product[ $offers['catalog'] ] ?? '' ) );

				if ( '' !== $id && isset( $offers['rows'][ $id ] ) ) {
					$product = $product + $offers['rows'][ $id ];
				}
			}

			$pairs = array();

			foreach ( $spec_keys as $key ) {
				$got = Custom_File::pairs_of( $raw, $key );

				if ( array() === $got ) {
					$got = Custom_File::text_pairs( (string) ( $product[ $key ] ?? '' ) );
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

		if ( 0 === $parsed && is_file( $offers_path ) ) {
			Custom_File::visit(
				$offers_path,
				static function ( array $product, mixed $raw ) use ( $take ): void {
					$take( $product, $raw, false );
				},
				'specs-offers'
			);
		}

		$writer->finish();
		Store::specs_done( $connection );

		return true;
	}

	/**
	 * Price-file rows keyed by the shared article code. Catalog columns stay when both files have them.
	 *
	 * @param array<string, string> $credentials
	 * @return array{catalog: string, offers: string, rows: Lookup|array<string, array<string, string>>} Rows by code in a Lookup, so a large price file stays out of memory.
	 */
	private static function offer_rows( int $connection, array $credentials, bool $reuse ): array {
		$empty = array(
			'catalog' => '',
			'offers'  => '',
			'rows'    => array(),
		);

		if ( ! Custom_File::has_offers( $credentials ) ) {
			return $empty;
		}

		$path = Files::path( $connection, Custom_File::OFFERS );

		if ( ! $reuse || ! is_file( $path ) ) {
			Custom_File::pull( $credentials, 'offers', $path );
		}

		$pair = self::pair( $connection, $credentials, Files::path( $connection, Custom_File::CATALOG ), $path );

		if ( '' === $pair['catalog'] || '' === $pair['offers'] ) {
			return $empty;
		}

		$key  = $pair['offers'];
		$rows = Lookup::of(
			$connection,
			'custom-offers-2-' . substr( md5( $key ), 0, 16 ),
			$path,
			static function ( Lookup $rows ) use ( $path, $key ): void {
				Custom_File::$source = 'cjenik';

				try {
					Custom_File::scan(
						$path,
						static function ( array $row ) use ( $rows, $key ): void {
							$id = trim( (string) ( $row[ $key ] ?? '' ) );

							if ( '' !== $id ) {
								$rows->put( $id, $row + array( 'cbc_names' => self::spelled( $row ) ) );
							}
						}
					);
				} finally {
					Custom_File::$source = 'katalog';
				}
			},
			true
		);

		return array(
			'catalog' => $pair['catalog'],
			'offers'  => $pair['offers'],
			'rows'    => $rows,
		);
	}

	/**
	 * The stored pair, or a pair found by comparing code values when the columns are named differently.
	 *
	 * @param array<string, string> $credentials
	 * @return array{catalog: string, offers: string}
	 */
	private static function pair( int $connection, array $credentials, string $catalog_path, string $offers_path ): array {
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$probe  = is_array( $probe ) ? $probe : array();
		$stored = Custom_File::stored_join( $probe['join'] ?? '' );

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

		$probe['join'] = $pair;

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
		$map    = self::with_saved_fields( $connection, self::map( $credentials ) );
		$path   = Files::path( $connection, Custom_File::OFFERS );
		$writer = new Offer_Writer( $connection );
		$probe  = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$pair   = Custom_File::stored_join( is_array( $probe ) ? ( $probe['join'] ?? '' ) : '' );

		Custom_File::pull( $credentials, 'offers', $path );

		$registry            = new Field_Registry( $connection );
		Custom_File::$source = 'cjenik';

		try {
			Custom_File::scan(
				$path,
				static function ( array $row ) use ( $writer, $map, $pair, $registry ): void {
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

					$product = Custom_File::product( $row, $used );

					if ( null === $product ) {
						return;
					}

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
	 * A price list row's columns under their names as in the file (what this process read of them), for a
	 * Lookup row that a later slice reads without the file.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, string>
	 */
	private static function spelled( array $row ): array {
		$names = array_intersect_key( Source_Fields::names( 'cjenik' ), $row );

		return array_filter( $names, static fn ( string $name, string $key ): bool => $name !== $key, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * A price list row as fields of the price list: each column under its name as in the file, and the
	 * inner fields it already carries.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function offer_fields( array $row ): array {
		$names  = Source_Fields::names( 'cjenik' );
		$fields = array();
		$flat   = array();

		foreach ( $row as $key => $value ) {
			if ( 1 === preg_match( '/^f[0-9a-f]{12}$/', (string) $key ) ) {
				$fields[ $key ] = $value;
			} else {
				$flat[ $names[ $key ] ?? (string) $key ] = $value;
			}
		}

		return $fields + Source_Fields::data( $flat, 'cjenik' );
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
		$ftp     = 'ftp' === (string) ( $credentials['mode'] ?? 'link' );
		$sources = array(
			'katalog' => array( 'Katalog', self::file_name( (string) ( $credentials[ $ftp ? 'catalog_path' : 'url' ] ?? '' ) ) ),
		);

		if ( Custom_File::has_offers( $credentials ) ) {
			$sources['cjenik'] = array( 'Cijene i zalihe', self::file_name( (string) ( $credentials[ $ftp ? 'offers_path' : 'offers_url' ] ?? '' ) ) );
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

		foreach ( array( 'katalog' => Custom_File::CATALOG, 'cjenik' => Custom_File::OFFERS ) as $source => $file ) {
			$path = Files::path( $connection, $file );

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

						$registry->see( 'cjenik' === $source ? $row + self::offer_fields( $row ) : $row );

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
			$keys   = Custom_File::scan( $catalog )['keys'];
			$offers = Files::path( $connection, Custom_File::OFFERS );

			if ( is_file( $offers ) ) {
				$keys = array_values( array_unique( array_merge( $keys, Custom_File::scan( $offers )['keys'] ) ) );
				sort( $keys );
			}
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
	 * @param array{catalog: string, offers: string, rows: array<string, array<string, string>>} $offers
	 */
	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param array{catalog: string, offers: string, rows: array<string, array<string, mixed>>} $offers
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
	 * @param array<string, mixed> $row
	 * @param array{catalog: string, offers: string, rows: array<string, array<string, mixed>>} $offers
	 * @return array<string, mixed>
	 */
	private static function with_offer( array $row, array $offers ): array {
		$id = '' === $offers['catalog'] ? '' : trim( (string) ( $row[ $offers['catalog'] ] ?? '' ) );

		if ( '' !== $id && isset( $offers['rows'][ $id ] ) ) {
			$offer = $offers['rows'][ $id ];
			$names = is_array( $offer['cbc_names'] ?? null ) ? $offer['cbc_names'] : array();

			unset( $offer['cbc_names'] );

			// Every price list column is a field of its own under the price list's source. One named like a
			// catalog column keeps the catalog's value under the shared key, as before.
			foreach ( $offer as $name => $value ) {
				$name = (string) $name;

				if ( 1 === preg_match( '/^f[0-9a-f]{12}$/', $name ) ) {
					continue;
				}

				$row += Source_Fields::data( array( $names[ $name ] ?? $name => $value ), 'cjenik' );

				if ( ! array_key_exists( $name, $row ) ) {
					Source_Fields::name( $name, 'cjenik', $names[ $name ] ?? $name, false );
				}
			}

			$row += $offer;
		}

		return $row;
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

		$product['category'] = Custom_File::leaf( (string) ( $row[ $map['category'] ] ?? '' ), $tree );
		$writer->add( $product );

		return true;
	}

	/**
	 * @param array{sku: string, name: string, price: string, category: string, brand: string, stock: string} $map
	 * @param array<string, array{id: string, parent: string, name: string}> $tree
	 * @param array<string, mixed> $row
	 * @param array{attributes: list<array{name: string, options: list<string>}>, children: list<array{sku: string, attrs: array<string, string>, fields: array<string, mixed>}>, parent?: string} $found
	 * @param array{catalog: string, offers: string, rows: array<string, array<string, mixed>>} $offers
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
		$parent['category']                = Custom_File::leaf( (string) ( $row[ $map['category'] ] ?? '' ), $tree );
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

			if ( isset( $offers['rows'][ $sku ] ) ) {
				$child_row += $offers['rows'][ $sku ];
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
