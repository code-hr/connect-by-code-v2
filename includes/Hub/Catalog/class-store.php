<?php
/**
 * Normalized catalog per connection: category tree, products, the counts the wizard shows.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Suppliers\Supplier_Error;

defined( 'ABSPATH' ) || exit;

class Store {

	/** Products whose supplier category is unknown. */
	public const NO_CATEGORY = 'none';

	/**
	 * A new product whose joined rows name different categories (2.1.8): in no category, not even "Bez
	 * kategorije", so no choice of categories takes it in.
	 */
	public const SPLIT_CATEGORY = '~split';

	private const PATH_GLUE = ' › ';

	/**
	 * Closes a full refresh in one transaction: unseen products go inactive, the tree is replaced with fresh counts.
	 *
	 * Before anything goes missing the new catalog is checked against the last good one. A catalog without a
	 * single product is refused (the refresh fails, the last catalog stays). A catalog that would take away
	 * more than half of the products the last one had (doubtful()) is kept on hold: its products are written,
	 * nothing goes missing, and the shop's log and alerts say so until the merchant confirms the drop
	 * (accept()) or a later catalog has the products again. The same drop arriving again is not a reason to
	 * apply it. Price lists and specifications never take products away.
	 *
	 * @param list<array{id: string, parent: string, name: string}> $categories
	 * @return array{products: int, available: int, requested: int, categories: int, brands: int}
	 * @throws Supplier_Error When the catalog has no product.
	 */
	public static function finish( int $connection, string $seen_at, array $categories ): array {
		$seen = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND seen_at >= ?', array( $connection, $seen_at ) );

		if ( 0 === $seen ) {
			throw new Supplier_Error( 'empty', 'Dobavljač je poslao katalog bez ijednog proizvoda.' );
		}

		$gone = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND seen_at < ?', array( $connection, $seen_at ) );
		$last = (int) Db::value( 'SELECT products FROM {catalogs} WHERE connection_id = ?', array( $connection ) );
		$hold = self::doubtful( $last, $gone );

		return self::close(
			$connection,
			$categories,
			true,
			static function () use ( $connection, $seen_at, $hold, $seen, $gone ): void {
				if ( $hold ) {
					Db::run( 'UPDATE {catalogs} SET held_seen = ?, held_products = ?, held_gone = ? WHERE connection_id = ?', array( $seen_at, $seen, $gone, $connection ) );

					return;
				}

				self::deactivate( $connection, $seen_at );
				Db::run( 'UPDATE {catalogs} SET held_seen = NULL, held_products = 0, held_gone = 0 WHERE connection_id = ?', array( $connection ) );
			}
		);
	}

	/**
	 * Whether a catalog would take away more than half of the products the last good one had: then the
	 * products stay until the merchant confirms. The rule of CLAUDE.md ("ako broj proizvoda u feedu naglo
	 * padne … uvoz staje s upozorenjem i ne briše katalog"); the first catalog takes nothing away.
	 */
	public static function doubtful( int $last, int $gone ): bool {
		return $last > 0 && $gone * 2 > $last;
	}

	/**
	 * The merchant confirmed the held drop: the products the held catalog did not have go inactive now, as a
	 * normal refresh would have done; the shop removes them by its own rules on the next sync.
	 *
	 * @return int|null Products taken away; null when nothing was held.
	 * @throws \ConnectByCode\Hub\Retry_Later While a refresh writes the catalog.
	 */
	public static function accept( int $connection ): ?int {
		Catalogs::writing( $connection, true );

		try {
			$held = Db::value( 'SELECT held_seen FROM {catalogs} WHERE connection_id = ?', array( $connection ) );

			if ( null === $held ) {
				return null;
			}

			$gone = 0;
			$tree = Db::lists( 'SELECT category_id, parent_id, name FROM {catalog_categories} WHERE connection_id = ? AND category_id <> ?', array( $connection, self::NO_CATEGORY ) );

			self::close(
				$connection,
				array_map( static fn ( array $row ): array => array( 'id' => (string) $row[0], 'parent' => (string) $row[1], 'name' => (string) $row[2] ), $tree ),
				false,
				static function () use ( $connection, $held, &$gone ): void {
					$gone = self::deactivate( $connection, (string) $held );
					Db::run( 'UPDATE {catalogs} SET held_seen = NULL, held_products = 0, held_gone = 0 WHERE connection_id = ?', array( $connection ) );
				}
			);

			return $gone;
		} finally {
			Catalogs::writing( $connection, false );
		}
	}

	/**
	 * The supplier's held drop, for its screen: products in the held catalog, products that would go, and
	 * products the last good catalog had. Null when nothing is held.
	 *
	 * @return array{connection: int, kept: int, gone: int, last: int}|null
	 */
	public static function held( string $supplier ): ?array {
		$row = Db::row(
			'SELECT c.connection_id, c.held_products, c.held_gone, c.products FROM {catalogs} c JOIN {connections} n ON n.id = c.connection_id
			WHERE n.supplier = ? AND c.held_seen IS NOT NULL',
			array( $supplier )
		);

		return null === $row ? null : array(
			'connection' => (int) $row['connection_id'],
			'kept'       => (int) $row['held_products'],
			'gone'       => (int) $row['held_gone'],
			'last'       => (int) $row['products'],
		);
	}

	/**
	 * What the shop's log and alerts say about a held drop.
	 */
	public static function held_message( int $kept, int $gone, int $last ): string {
		return sprintf(
			/* translators: 1: products in the new catalog, 2: products of the last good catalog, 3: products that would go */
			__( 'Dobavljač je poslao katalog s %1$s artikala, a dosad ih je imao %2$s. Nestanak %3$s artikala nije primijenjen: dok ne potvrdiš da je smanjenje stvarno, ti artikli ostaju sa zadnjim ispravnim podacima.', 'connect-by-code' ),
			number_format_i18n( $kept ),
			number_format_i18n( $last ),
			number_format_i18n( $gone )
		);
	}

	private static function deactivate( int $connection, string $seen_at ): int {
		return Db::run(
			'UPDATE {catalog_products} SET active = 0, content_changed_at = UTC_TIMESTAMP()
			WHERE connection_id = ? AND active = 1 AND seen_at < ?',
			array( $connection, $seen_at )
		);
	}

	/**
	 * Applies $missing and replaces the tree with fresh counts, in one transaction. $refreshed: a refresh
	 * closes (its time sets the next one); a confirmation keeps the refresh time.
	 *
	 * @param list<array{id: string, parent: string, name: string}> $categories
	 * @param callable(): void                                   $missing
	 * @return array{products: int, available: int, requested: int, categories: int, brands: int}
	 */
	private static function close( int $connection, array $categories, bool $refreshed, callable $missing ): array {
		[ $in, $requested ] = Stock_Rules::sql( Stock_Rules::of( $connection, true ) );

		[ $counts, $rows ] = Db::transaction(
			static function () use ( $connection, $categories, $missing, $in, $requested ): array {
				$missing();

				$counts = array();

				foreach ( Db::lists(
					"SELECT category_id, COUNT(*), SUM({$in}), SUM({$requested}) FROM {catalog_products} WHERE connection_id = ? AND active = 1 GROUP BY category_id",
					array( $connection )
				) as $row ) {
					$counts[ (string) $row[0] ] = array( (int) $row[1], (int) $row[2], (int) $row[3] );
				}

				if ( isset( $counts[ self::NO_CATEGORY ] ) ) {
					$categories[] = array(
						'id'     => self::NO_CATEGORY,
						'parent' => '',
						'name'   => 'Bez kategorije',
					);
				}

				Db::run( 'DELETE FROM {catalog_categories} WHERE connection_id = ?', array( $connection ) );

				$rows = array();

				foreach ( self::with_paths( $categories ) as $category ) {
					$rows[] = array(
						$connection,
						$category['id'],
						'' === $category['parent'] ? null : $category['parent'],
						$category['name'],
						$category['path'],
						$counts[ $category['id'] ][0] ?? 0,
						$counts[ $category['id'] ][1] ?? 0,
						$counts[ $category['id'] ][2] ?? 0,
					);
				}

				foreach ( array_chunk( $rows, 500 ) as $chunk ) {
					Db::run(
						'INSERT INTO {catalog_categories} (connection_id, category_id, parent_id, name, path, products, available, requested) VALUES '
						. implode( ', ', array_fill( 0, count( $chunk ), '(?, ?, ?, ?, ?, ?, ?, ?)' ) ),
						array_merge( ...$chunk )
					);
				}

				return array( $counts, $rows );
			}
		);

		[ $brand, $values ] = self::brand_sql( $connection );

		$totals = array(
			'products'   => array_sum( array_column( $counts, 0 ) ),
			'available'  => array_sum( array_column( $counts, 1 ) ),
			'requested'  => array_sum( array_column( $counts, 2 ) ),
			'categories' => count( array_filter( $rows, static fn ( array $row ): bool => $row[5] > 0 ) ),
			'brands'     => (int) Db::value(
				"SELECT COUNT(DISTINCT {$brand}) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND {$brand} <> ''",
				array_merge( $values, array( $connection ), $values )
			),
		);

		Db::run(
			'UPDATE {catalogs} SET products = ?, available = ?, requested = ?, categories = ?, brands = ?, sample = ?'
			. ( $refreshed ? ', refreshed_at = UTC_TIMESTAMP(), offers_at = UTC_TIMESTAMP()' : '' ) . ' WHERE connection_id = ?',
			array( $totals['products'], $totals['available'], $totals['requested'], $totals['categories'], $totals['brands'], self::sample( $connection ), $connection )
		);

		return $totals;
	}

	/**
	 * Available and on request counts again after the stock result changed without a catalog (a recompute
	 * of the rules, 2.1.7): the same expressions as close(), the tree and the other counts stay.
	 */
	public static function recount( int $connection ): void {
		[ $in, $requested ] = Stock_Rules::sql( Stock_Rules::of( $connection, true ) );

		Db::transaction(
			static function () use ( $connection, $in, $requested ): void {
				$available = 0;
				$asked     = 0;

				Db::run( 'UPDATE {catalog_categories} SET available = 0, requested = 0 WHERE connection_id = ?', array( $connection ) );

				foreach ( Db::lists(
					"SELECT category_id, SUM({$in}), SUM({$requested}) FROM {catalog_products} WHERE connection_id = ? AND active = 1 GROUP BY category_id",
					array( $connection )
				) as $row ) {
					$available += (int) $row[1];
					$asked     += (int) $row[2];

					Db::run(
						'UPDATE {catalog_categories} SET available = ?, requested = ? WHERE connection_id = ? AND category_id = ?',
						array( (int) $row[1], (int) $row[2], $connection, (string) $row[0] )
					);
				}

				Db::run(
					'UPDATE {catalogs} SET available = ?, requested = ?, sample = ? WHERE connection_id = ?',
					array( $available, $asked, self::sample( $connection ), $connection )
				);
			}
		);
	}

	public static function specs_done( int $connection ): void {
		Db::run(
			'UPDATE {catalogs} SET sample = ?, specs_at = UTC_TIMESTAMP() WHERE connection_id = ?',
			array( self::sample( $connection ), $connection )
		);
	}

	/**
	 * Category rows for the wizard: id, parent id, name, products directly in it, of those available, of those on request.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int}>
	 */
	public static function tree( int $connection ): array {
		$rows = Db::lists(
			'SELECT category_id, parent_id, name, products, available, requested FROM {catalog_categories} WHERE connection_id = ? ORDER BY path',
			array( $connection )
		);

		return array_map(
			static fn ( array $row ): array => array( (string) $row[0], (string) $row[1], (string) $row[2], (int) $row[3], (int) $row[4], (int) $row[5] ),
			$rows
		);
	}

	/**
	 * Known category ids, to validate what the shop saves.
	 *
	 * @return array<string, true>
	 */
	public static function category_ids( int $connection ): array {
		$ids = Db::column( 'SELECT category_id FROM {catalog_categories} WHERE connection_id = ?', array( $connection ) );

		return array_fill_keys( array_map( 'strval', $ids ), true );
	}

	/**
	 * Categories holding products of their own, among the given ids only when a list is passed.
	 * Parents that only group others stay out, as in the wizard's count.
	 *
	 * @param list<string>|null $categories
	 */
	public static function filled_categories( int $connection, ?array $categories = null ): int {
		if ( array() === $categories ) {
			return 0;
		}

		$sql    = 'SELECT COUNT(*) FROM {catalog_categories} WHERE connection_id = ? AND products > 0';
		$params = array( $connection );

		if ( null !== $categories ) {
			$sql   .= ' AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ')';
			$params = array_merge( $params, $categories );
		}

		return (int) Db::value( $sql, $params );
	}

	/**
	 * Brands with their product and available counts, in the given categories only when a list is passed.
	 *
	 * @param list<string>|null $categories
	 * @return list<array{0: string, 1: int, 2: int, 3: int}>
	 */
	public static function brands( int $connection, ?array $categories = null, ?string $field = null ): array {
		if ( array() === $categories ) {
			return array();
		}

		[ $where, $params ]  = self::in_categories( $connection, $categories );
		[ $in, $requested ] = Stock_Rules::sql( Stock_Rules::of( $connection ) );

		[ $brand, $values ] = self::brand_sql( $connection, $field );

		$rows = Db::lists(
			"SELECT {$brand} AS b, COUNT(*) AS n, SUM({$in}), SUM({$requested}) FROM {catalog_products} WHERE {$where} GROUP BY b ORDER BY n DESC, b",
			array_merge( $values, $params )
		);

		return array_map( static fn ( array $row ): array => array( (string) $row[0], (int) $row[1], (int) $row[2], (int) $row[3] ), $rows );
	}

	/**
	 * The brand of a catalog row as the import reads it (Feed::followed_brand(), 2.1.8): the field the
	 * shop mapped to the brand, else the brand column. [SQL expression, its parameters].
	 *
	 * @return array{0: string, 1: list<string>}
	 */
	private static function brand_sql( int $connection, ?string $field = null ): array {
		if ( null === $field ) {
			$settings = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $connection ) ), true );
			$key      = is_array( $settings ) && is_array( $settings['fields'] ?? null ) ? Feed::mapped_to( $settings['fields'], 'brand' ) : '';
		} else {
			// The wizard's choice on the Polja tab, not saved yet (2.1.8).
			$key = $field;
		}

		if ( '' === $key || 'brand' === $key ) {
			return array( 'brand', array() );
		}

		if ( in_array( $key, array( 'name', 'ean' ), true ) ) {
			return array( $key, array() );
		}

		$path = '$."' . addcslashes( $key, '"\\' ) . '"';

		// Joined rows that disagree on the brand (cbc_many, 2.1.8) give no brand, as the import reads it.
		return array( "(CASE WHEN JSON_CONTAINS(COALESCE(JSON_EXTRACT(content, '$.cbc_many'), JSON_ARRAY()), JSON_QUOTE(?)) THEN '' ELSE TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content, ?)), JSON_UNQUOTE(JSON_EXTRACT(details, ?)), '')) END)", array( $key, $path, $path ) );
	}

	/**
	 * Each brand's product and available counts per category, for margins of a brand in one category.
	 *
	 * @param list<string> $categories
	 * @return array<string, list<array{0: string, 1: int, 2: int, 3: int}>> Brand => [category id, products, available, requested].
	 */
	public static function brand_categories( int $connection, array $categories, ?string $field = null ): array {
		if ( array() === $categories ) {
			return array();
		}

		[ $where, $params ]  = self::in_categories( $connection, $categories );
		[ $in, $requested ] = Stock_Rules::sql( Stock_Rules::of( $connection ) );

		[ $brand, $values ] = self::brand_sql( $connection, $field );

		$rows = Db::lists(
			"SELECT {$brand} AS b, category_id, COUNT(*) AS n, SUM({$in}), SUM({$requested}) FROM {catalog_products} WHERE {$where} GROUP BY b, category_id ORDER BY b, n DESC",
			array_merge( $values, $params )
		);
		$out  = array();

		foreach ( $rows as $row ) {
			$out[ (string) $row[0] ][] = array( (string) $row[1], (int) $row[2], (int) $row[3], (int) $row[4] );
		}

		return $out;
	}

	/**
	 * Products the shop's choice covers.
	 *
	 * @param list<string> $categories
	 */
	public static function count( int $connection, array $categories ): int {
		if ( array() === $categories ) {
			return 0;
		}

		[ $where, $params ] = self::selection( $connection, $categories );

		return (int) Db::value( "SELECT COUNT(*) FROM {catalog_products} WHERE {$where}", $params );
	}

	/**
	 * WHERE clause for active products in the categories.
	 *
	 * @param list<string> $categories
	 * @return array{0: string, 1: list<mixed>}
	 */
	public static function selection( int $connection, array $categories ): array {
		return self::in_categories( $connection, $categories );
	}

	/**
	 * Path of every category from its root: category id => [[id, name], ...].
	 *
	 * @return array<string, list<array{0: string, 1: string}>>
	 */
	public static function paths( int $connection ): array {
		$nodes = array();

		foreach ( Db::lists( 'SELECT category_id, parent_id, name FROM {catalog_categories} WHERE connection_id = ?', array( $connection ) ) as $row ) {
			$nodes[ (string) $row[0] ] = array( (string) $row[1], (string) $row[2] );
		}

		$paths = array();

		foreach ( $nodes as $id => $node ) {
			$path = array();
			$seen = array();
			$at   = (string) $id;

			while ( '' !== $at && isset( $nodes[ $at ] ) && ! isset( $seen[ $at ] ) ) {
				$seen[ $at ] = true;
				array_unshift( $path, array( $at, $nodes[ $at ][1] ) );
				$at = $nodes[ $at ][0];
			}

			$paths[ (string) $id ] = $path;
		}

		return $paths;
	}

	/**
	 * Decoded sample product, or null before the first refresh.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function sample_of( int $connection ): ?array {
		$json   = Db::value( 'SELECT sample FROM {catalogs} WHERE connection_id = ?', array( $connection ) );
		$sample = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;

		if ( ! is_array( $sample ) ) {
			$json   = self::sample( $connection );
			$sample = is_string( $json ) ? json_decode( $json, true ) : null;
		}

		return is_array( $sample ) ? $sample : null;
	}

	/**
	 * Catalog keys of the sample article. Empty until a product is stored.
	 *
	 * @return array<string, mixed>
	 */
	public static function source( int $connection ): array {
		$sample = self::sample_of( $connection );
		$source = is_array( $sample ) ? ( $sample['source'] ?? null ) : null;

		return is_array( $source ) ? $source : array();
	}

	/**
	 * SQL of "available" for a connection's stock result (Stock_Rules::sql()), for ordering by it.
	 */
	public static function available( int $connection ): string {
		return Stock_Rules::sql( Stock_Rules::of( $connection ) )[0];
	}

	/**
	 * A well filled product: available, priced, with EAN and specs when there are any, the most text.
	 * A custom catalog has no price until the shop maps one, so the same article is taken without that filter.
	 */
	private static function sample( int $connection ): ?string {
		$row = self::sample_row( $connection, true );

		if ( null === $row ) {
			$row = self::sample_row( $connection, false );
		}

		if ( null === $row ) {
			return null;
		}

		$content = json_decode( (string) $row['content'], true );
		$specs   = null === $row['specs'] ? array() : json_decode( (string) $row['specs'], true );

		return (string) json_encode(
			array(
				'sku'          => (string) $row['sku'],
				'name'         => (string) $row['name'],
				'brand'        => (string) $row['brand'],
				'category'     => (string) $row['category_id'],
				'ean'          => (string) $row['ean'],
				'price'        => null === $row['price'] ? null : (float) $row['price'],
				'retail_price' => null === $row['retail_price'] ? null : (float) $row['retail_price'],
				'stock'        => null === $row['stock'] ? null : (int) $row['stock'],
				'availability' => null === $row['availability'] ? null : (int) $row['availability'],
				'on_sale'      => (bool) $row['on_sale'],
				'specs'        => is_array( $specs ) ? $specs : array(),
				'source'       => is_array( $content ) ? $content : array(),
			) + ( is_array( $content ) ? $content : array() ),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function sample_row( int $connection, bool $priced ): ?array {
		$price = $priced ? ' AND price IS NOT NULL' : '';
		$in    = self::available( $connection );

		return Db::row(
			"SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, on_sale, content, specs
			FROM {catalog_products}
			WHERE connection_id = ? AND active = 1{$price}
			ORDER BY {$in} DESC, ean <> '' DESC, specs IS NOT NULL DESC, LENGTH(content) DESC
			LIMIT 1",
			array( $connection )
		);
	}

	/**
	 * @param list<string>|null $categories
	 * @return array{0: string, 1: list<mixed>}
	 */
	private static function in_categories( int $connection, ?array $categories ): array {
		$where  = 'connection_id = ? AND active = 1';
		$params = array( $connection );

		if ( null !== $categories ) {
			$where .= ' AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ')';
			$params = array_merge( $params, array_values( $categories ) );
		}

		return array( $where, $params );
	}

	/**
	 * Adds the full path to each category. A parent the supplier does not list makes its child a root.
	 *
	 * @param list<array{id: string, parent: string, name: string}> $categories
	 * @return list<array{id: string, parent: string, name: string, path: string}>
	 */
	private static function with_paths( array $categories ): array {
		$by_id = array();

		foreach ( $categories as $category ) {
			$by_id[ $category['id'] ] = $category;
		}

		foreach ( $by_id as $id => $category ) {
			if ( '' !== $category['parent'] && ( ! isset( $by_id[ $category['parent'] ] ) || $category['parent'] === (string) $id ) ) {
				$by_id[ $id ]['parent'] = '';
			}
		}

		$out = array();

		foreach ( $by_id as $id => $category ) {
			$names = array();
			$seen  = array();
			$at    = (string) $id;

			while ( '' !== $at && isset( $by_id[ $at ] ) && ! isset( $seen[ $at ] ) ) {
				$seen[ $at ] = true;
				array_unshift( $names, $by_id[ $at ]['name'] );
				$at = $by_id[ $at ]['parent'];
			}

			if ( '' !== $at ) {
				$category['parent'] = '';
			}

			$category['path'] = mb_substr( implode( self::PATH_GLUE, $names ), 0, 1000 );
			$out[]            = $category;
		}

		return $out;
	}
}
