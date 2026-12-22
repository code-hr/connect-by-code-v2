<?php
/**
 * Products of a shop's choice, already mapped to its WooCommerce fields, page by page in SKU order:
 * the whole choice for an import, or only what changed since the shop's last read.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Registry;

defined( 'ABSPATH' ) || exit;

class Feed {

	public const MAX_LIMIT = 500;

	/** Item parts in a change feed. A full item carries no part. */
	public const OFFER    = 'offer';
	public const REMOVED  = 'removed';
	public const EXCLUDED = 'excluded';

	/** Targets an item carries outside its fields: the specification table and the product's own attributes come as their own lists. */
	private const LATER = array( 'specifications', 'attribute' );

	/** Columns read directly; every other field comes from the content JSON. */
	private const COLUMNS = array( 'name', 'brand', 'ean', 'price', 'retail_price' );

	/** Fields that come from price and stock, the part a price list refresh changes. */
	private const OFFER_KEYS = array( 'price', 'retail_price', 'availability', 'stock' );

	/** The supplier's selling and sale price (2.1.8): read from exactly the mapped source field (price_of()). */
	public const PRICES = array( 'selling_price', 'sale_price' );

	private const SELECT = 'SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, available, on_request, stock_state, offer_fields, offer_at, active, content, specs, details FROM {catalog_products}';

	/** @var array<string, string> Supplier => how it states stock (stock_kind()). */
	private static array $keeps = array();

	/** Custom connections use EAN only from the key mapped to it. Named suppliers keep the column. */
	private static bool $mapped_ean = false;

	/** This read's connection, its unread sources and the adapter's field places (2.1.4). */
	private static int $connection = 0;

	/** @var list<string> */
	private static array $unread = array();

	/** @var array<string, list<array{0: string, 1: string}>> */
	private static array $origins = array();

	/** @var array<string, bool> Mapped field => whether a source it comes from was not read whole. */
	private static array $unknown = array();

	/**
	 * @param array{categories: list<string>, woo: array<string, int>, fields: array<string, string>} $settings
	 * @param list<string> $private_hosts Image hosts the shop reaches through the hub.
	 * @return array{items: list<array<string, mixed>>, next: string}
	 */
	public static function page( int $connection, array $settings, string $after, int $limit, array $private_hosts = array(), bool $fit = false ): array {
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$gate  = null;

		if ( $fit ) {
			$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();
			$gate       = self::gate( $settings );

			if ( array() === $categories || null === $gate ) {
				return array(
					'items' => array(),
					'next'  => '',
				);
			}

			$settings['categories'] = $categories;
		}

		[ $where, $params ] = Store::selection( $connection, $settings['categories'] );

		if ( is_string( $gate ) ) {
			$where .= ' AND ' . self::HELD_ABSENT . ' AND ' . $gate;
		}

		self::mapped_ean( $connection );

		$rows = Db::rows(
			self::SELECT . " WHERE {$where} AND sku > ? ORDER BY sku LIMIT " . ( $limit + 1 ),
			array_merge( $params, array( $after ) )
		);

		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$paths = array() === $rows ? array() : Store::paths( $connection );
		$items = array();

		foreach ( $rows as $row ) {
			$items[] = self::item( $row, $settings, $paths, $private_hosts );
		}

		return array(
			'items' => $items,
			'next'  => $more ? (string) end( $rows )['sku'] : '',
		);
	}

	/**
	 * SKUs in the shop's current choice, without product bodies.
	 *
	 * @param array{categories: list<string>, woo?: array<string, int>, fields?: array<string, string>} $settings
	 * @return array{skus: list<string>, next: string}
	 */
	public static function skus( int $connection, array $settings, string $after, int $limit ): array {
		$limit      = max( 1, min( self::MAX_LIMIT, $limit ) );
		$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();

		if ( array() === $categories ) {
			return array(
				'skus' => array(),
				'next' => '',
			);
		}

		[ $where, $params ] = Store::selection( $connection, $categories );

		$rows = Db::rows(
			"SELECT sku FROM {catalog_products} WHERE {$where} AND sku > ? ORDER BY sku LIMIT " . ( $limit + 1 ),
			array_merge( $params, array( $after ) )
		);

		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$skus = array();

		foreach ( $rows as $row ) {
			$skus[] = (string) $row['sku'];
		}

		return array(
			'skus' => $skus,
			'next' => $more ? (string) end( $rows )['sku'] : '',
		);
	}

	/**
	 * SKUs in the given categories, including ones the supplier dropped. Not limited to the saved choice.
	 *
	 * @param list<string> $categories
	 * @return array{skus: list<string>, next: string}
	 */
	public static function listed( int $connection, array $categories, string $after, int $limit ): array {
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );

		if ( array() === $categories ) {
			return array(
				'skus' => array(),
				'next' => '',
			);
		}

		$rows = Db::rows(
			'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ') AND sku > ? ORDER BY sku LIMIT ' . ( $limit + 1 ),
			array_merge( array( $connection ), array_values( $categories ), array( $after ) )
		);

		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$skus = array();

		foreach ( $rows as $row ) {
			$skus[] = (string) $row['sku'];
		}

		return array(
			'skus' => $skus,
			'next' => $more ? (string) end( $rows )['sku'] : '',
		);
	}

	/**
	 * Products in the shop's choice whose content, specifications or offer changed at or after $since,
	 * in SKU order. A full item when the content or the taken specifications changed, an offer item with
	 * price and stock otherwise, a removed item when the supplier dropped it. Products that left the
	 * choice are not in this feed; the shop drops them from its SKU list.
	 *
	 * With $fit, the page is SKUs the shop keeps that changed (including stock at zero and rows the
	 * supplier dropped, even after they leave the choice) plus products it does not keep yet when they
	 * are active in the choice and pass intake. $allow_new false is only the kept SKUs.
	 *
	 * @param array<string, mixed> $settings
	 * @param list<string>         $private_hosts
	 * @return array{items: list<array<string, mixed>>, scanned: int, next: string}
	 */
	public static function changes( int $connection, array $settings, int $since, string $after, int $limit, array $private_hosts = array(), bool $fit = false, bool $allow_new = true ): array {
		if ( $fit ) {
			return self::narrow( $connection, $settings, $since, $after, $limit, $private_hosts, $allow_new );
		}

		$limit      = max( 1, min( self::MAX_LIMIT, $limit ) );
		$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();

		if ( array() === $categories ) {
			return array(
				'items'   => array(),
				'scanned' => 0,
				'next'    => '',
			);
		}

		self::mapped_ean( $connection );

		$at    = gmdate( 'Y-m-d H:i:s', $since );
		$specs = self::takes_specs( $settings );
		[ $where, $params ] = self::choice_rows( $connection, $categories );

		$rows = Db::rows(
			'SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, available, on_request, stock_state, offer_fields, offer_at, active, content, specs, details,
				content_changed_at >= ? AS content_changed, specs_changed_at >= ? AS specs_changed
			FROM {catalog_products}
			WHERE ' . $where . ' AND sku > ? AND (' . self::changed( $specs ) . ')
			ORDER BY sku
			LIMIT ' . ( $limit + 1 ),
			array_merge( array( $at, $at ), $params, array( $after ), array_fill( 0, $specs ? 3 : 2, $at ) )
		);

		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$paths = array();
		$items = array();

		foreach ( $rows as $row ) {
			if ( ! (bool) $row['active'] ) {
				$items[] = self::marker( $row, self::REMOVED );
			} elseif ( (bool) $row['content_changed'] || ( $specs && (bool) $row['specs_changed'] ) ) {
				$paths   = array() === $paths ? Store::paths( $connection ) : $paths;
				$items[] = self::item( $row, $settings, $paths, $private_hosts );
			} else {
				$items[] = self::offer( $row, $settings );
			}
		}

		return array(
			'items'   => $items,
			'scanned' => count( $rows ),
			'next'    => $more ? (string) end( $rows )['sku'] : '',
		);
	}

	/**
	 * Rows in the shop's choice a change feed would look at, for the shop's progress.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function count_changes( int $connection, array $settings, int $since ): int {
		$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();

		if ( array() === $categories ) {
			return 0;
		}

		$at    = gmdate( 'Y-m-d H:i:s', $since );
		$specs = self::takes_specs( $settings );
		[ $where, $params ] = self::choice_rows( $connection, $categories );

		return (int) Db::value(
			'SELECT COUNT(*) FROM {catalog_products} WHERE ' . $where . ' AND (' . self::changed( $specs ) . ')',
			array_merge( $params, array_fill( 0, $specs ? 3 : 2, $at ) )
		);
	}

	/**
	 * Products in the chosen categories, including ones the supplier dropped, so a change feed can
	 * send removed. Store::selection is active-only and would hide those.
	 *
	 * @param list<string> $categories
	 * @return array{0: string, 1: list<mixed>}
	 */
	private static function choice_rows( int $connection, array $categories ): array {
		// Both states named, so the (connection, active, category) index reads only the chosen categories
		// instead of the connection's whole catalog in SKU order (R08b: 5 chosen of 50 000).
		return array(
			'connection_id = ? AND active IN (0, 1) AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ')',
			array_merge( array( $connection ), array_values( $categories ) ),
		);
	}

	/**
	 * Change condition of the feed, with the specifications when the shop takes them.
	 */
	private static function changed( bool $specs, string $table = '' ): string {
		return $table . 'content_changed_at >= ? OR ' . $table . 'offer_changed_at >= ?' . ( $specs ? ' OR ' . $table . 'specs_changed_at >= ?' : '' );
	}

	/**
	 * The mapping takes something of the specifications or of per item details: a field mapped to
	 * „Atributi iz specifikacija”, the adapter's specification key mapped anywhere, or a field of the details.
	 * Without that, no specification run asks a supplier or reads a specification file.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function wants_details( array $settings ): bool {
		$fields = is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();

		return self::takes_specs( $settings ) || ( '' !== ( $fields['specs'] ?? '' ) && array() !== ( $fields['specs'] ?? '' ) );
	}

	/**
	 * Whether the shop takes what per item details give: the specification table or other mapped fields
	 * of the answer (settings.details, Api\Catalog::save()).
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function takes_specs( array $settings ): bool {
		if ( ! empty( $settings['details'] ) ) {
			return true;
		}

		foreach ( $settings['fields'] ?? array() as $target ) {
			if ( 'specifications' === $target ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Given SKUs as they stand now: a full item for each one in the choice, removed or excluded for the rest.
	 *
	 * @param list<string> $skus
	 * @param array<string, mixed> $settings
	 * @param list<string> $private_hosts
	 * @return list<array<string, mixed>>
	 */
	public static function items( int $connection, array $settings, array $skus, array $private_hosts = array() ): array {
		if ( array() === $skus ) {
			return array();
		}

		self::mapped_ean( $connection );

		$rows = Db::rows(
			self::SELECT . ' WHERE connection_id = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $skus ), '?' ) ) . ') ORDER BY sku',
			array_merge( array( $connection ), $skus )
		);

		$choice = self::choice( $settings );
		$paths  = array();
		$found  = array();
		$items  = array();
		$gate   = self::gate( $settings );
		$intake = array();

		// The shop's intake (one stock result, as in page() and changes()) for a product it does not have
		// yet: the item says so, so a SKU walk never makes what intake leaves out, also with stock unmapped.
		if ( null !== $gate ) {
			foreach ( Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $skus ), '?' ) ) . ') AND ' . $gate, array_merge( array( $connection ), $skus ) ) as $sku ) {
				$intake[ (string) $sku ] = true;
			}
		}

		foreach ( $rows as $row ) {
			$found[ (string) $row['sku'] ] = true;

			if ( ! (bool) $row['active'] ) {
				$items[] = self::marker( $row, self::REMOVED );
			} elseif ( ! self::chosen( $row, $choice ) ) {
				$items[] = self::marker( $row, self::EXCLUDED );
			} else {
				$paths = array() === $paths ? Store::paths( $connection ) : $paths;
				$item  = self::item( $row, $settings, $paths, $private_hosts );

				if ( ! isset( $intake[ (string) $row['sku'] ] ) ) {
					$item['intake'] = false;
				}

				$items[] = $item;
			}
		}

		foreach ( $skus as $sku ) {
			if ( ! isset( $found[ $sku ] ) ) {
				$items[] = array(
					'sku'  => $sku,
					'part' => self::REMOVED,
				);
			}
		}

		return $items;
	}

	/**
	 * @param array<string, mixed>                                $row
	 * @param array<string, mixed>                                $settings
	 * @param array<string, list<array{0: string, 1: string}>>    $paths
	 * @param list<string>                                        $private_hosts
	 * @return array{sku: string, fields: object, stock: array{quantity: int|null, in_stock: bool}|null, images: list<array{url: string, hub: bool}>|null, brand: string, ean: string, category: list<array{0: string, 1: string, 2: int}>, specs?: list<array{0: string, 1: string}>}
	 */
	private static function mapped_ean( int $connection ): void {
		$supplier = (string) Db::value( 'SELECT supplier FROM {connections} WHERE id = ?', array( $connection ) );

		self::$mapped_ean = Custom::is( $supplier );
		self::$connection = $connection;
		self::$unread     = Gaps::unread_of( $connection );
		self::$unknown    = array();
		self::$origins    = array();

		if ( array() !== self::$unread ) {
			$source        = Registry::catalog( $supplier );
			self::$origins = null === $source ? array() : $source->origins();
		}
	}

	/**
	 * Whether a mapped field comes (also) from a source this refresh did not read whole: then its value,
	 * empty or not, says nothing (2.1.4). A source read whole says "none" with an empty or missing value.
	 */
	private static function unread_field( string $key ): bool {
		if ( array() === self::$unread ) {
			return false;
		}

		if ( ! isset( self::$unknown[ $key ] ) ) {
			self::$unknown[ $key ] = array() !== array_intersect( Gaps::sources_of( self::$connection, $key, self::$origins ), self::$unread );
		}

		return self::$unknown[ $key ];
	}

	/**
	 * @param array<string, mixed>  $content
	 * @param array<string, string> $map
	 */
	private static function mapped_ean_value( array $content, array $map ): string {
		foreach ( $map as $key => $target ) {
			if ( 'global_unique_id' !== $target ) {
				continue;
			}

			$digits = is_scalar( $content[ $key ] ?? null ) ? preg_replace( '/\D/', '', (string) $content[ $key ] ) ?? '' : '';

			return strlen( $digits ) >= 8 && strlen( $digits ) <= 14 ? $digits : '';
		}

		return '';
	}

	/**
	 * The one field key a mapping sends to a destination, '' when none (one field per destination).
	 *
	 * @param array<string, mixed> $map Saved field => target(s).
	 */
	public static function mapped_to( array $map, string $target ): string {
		foreach ( $map as $key => $raw ) {
			if ( in_array( $target, self::target_list( $raw ), true ) ) {
				return (string) $key;
			}
		}

		return '';
	}

	/**
	 * A field's value as text: a prepared column from the row, a source field from the content.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 */
	private static function text_of( array $row, array $content, string $key ): string {
		$value = in_array( $key, self::COLUMNS, true ) ? ( $row[ $key ] ?? null ) : ( $content[ $key ] ?? null );

		// Joined rows that disagree (2.1.8): no brand or EAN is picked from them.
		if ( is_array( $value ) && in_array( $key, is_array( $content['cbc_many'] ?? null ) ? $content['cbc_many'] : array(), true ) ) {
			return '';
		}

		$value = is_array( $value ) ? implode( ', ', array_filter( array_map( static fn ( $part ) => is_scalar( $part ) ? trim( (string) $part ) : '', $value ), 'strlen' ) ) : $value;

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * The brand margins and the brand list read (2.1.8): the field the shop mapped to the brand, so the
	 * margin follows what the product shows. Without such a mapping, or on the prepared key, the catalog's
	 * brand column as before.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $map
	 */
	private static function followed_brand( array $row, array $content, array $map ): string {
		$key = self::mapped_to( $map, 'brand' );

		return '' === $key || 'brand' === $key ? (string) ( $row['brand'] ?? '' ) : self::text_of( $row, $content, $key );
	}

	/**
	 * The EAN offers are joined by (2.1.8): the best valid code of the field the shop mapped to the GTIN.
	 * Without such a mapping, or on the prepared key, the catalog's EAN column as before.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $map
	 */
	private static function followed_ean( array $row, array $content, array $map ): string {
		$key = self::mapped_to( $map, 'global_unique_id' );

		if ( '' === $key || 'ean' === $key ) {
			return (string) ( $row['ean'] ?? '' );
		}

		return Gtin::best( preg_split( '/[\s,;\/]+/', self::text_of( $row, $content, $key ) ) ?: array() );
	}

	private static function item( array $row, array $settings, array $paths, array $private_hosts ): array {
		$content = json_decode( (string) $row['content'], true );
		$content = is_array( $content ) ? $content : array();
		$details = json_decode( (string) ( $row['details'] ?? '' ), true );
		// Per item fields have ids of their own source, so they never stand in for a catalog field.
		$content = is_array( $details ) ? $content + $details : $content;
		$images  = null;

		// Pictures only from the fields the shop mapped to them; a field that is not mapped is never used in
		// place of an empty one. "Slika proizvoda" (image) is the main photo (its first address), "Slike"
		// (images) is main photo and gallery in the mapping's order, as WooCommerce's own Images column.
		// "Galerija proizvoda" (gallery) adds its pictures after them, so the main photo and the gallery can
		// come from separate fields; when only the gallery is mapped, the product gets no main photo from it.
		$first   = array();
		$picked  = array();
		$gallery = array();
		$unknown = false;

		foreach ( $settings['fields'] as $key => $raw ) {
			foreach ( self::target_list( $raw ) as $target ) {
				if ( ! in_array( $target, array( 'image', 'images', 'gallery' ), true ) ) {
					continue;
				}

				$images = $images ?? array();

				// A field from a source that was not read whole is unknown, whatever it holds now: the photos
				// it would give are left out and the item says so (the known part still serves a new product).
				if ( ! self::pictures_known( $settings, (string) $key ) ) {
					$unknown = true;
					continue;
				}

				if ( 'image' === $target ) {
					$first = array_merge( $first, array_slice( self::pictures( $settings, $content, (string) $key ), 0, 1 ) );
				} elseif ( 'images' === $target ) {
					$picked = array_merge( $picked, self::pictures( $settings, $content, (string) $key ) );
				} else {
					$gallery = array_merge( $gallery, self::pictures( $settings, $content, (string) $key ) );
				}
			}
		}

		// Unknown photos never mean "none": a product in the shop keeps what it shows and its photo request,
		// and a new product gets only the photos that are known (main photo without the unknown gallery).
		if ( null !== $images ) {
			$picked  = array_merge( $first, $picked );
			$main    = Images::entries( array_values( array_unique( $picked ) ), $private_hosts );
			$rest    = Images::entries( array_values( array_diff( array_unique( $gallery ), $picked ) ), $private_hosts );
			$images  = array_merge( $main, array_map( static fn ( array $entry ): array => $entry + array( 'gallery' => true ), $rest ) );
		}

		[ $fields, $stock ] = self::fields( $row, $content, $settings['fields'], false, Stock_Rules::from( $settings ), self::prices_catalog( $settings ) );

		$woo  = (array) $settings['woo'];
		$item = array(
			'sku'      => (string) $row['sku'],
			'fields'   => (object) $fields,
			'stock'    => $stock,
			'offer_at' => (int) ( $row['offer_at'] ?? 0 ),
			'images'   => $images,
			'brand'    => self::followed_brand( $row, $content, $settings['fields'] ),
			'ean'      => self::$mapped_ean ? self::mapped_ean_value( $content, $settings['fields'] ) : self::followed_ean( $row, $content, $settings['fields'] ),
			'category' => array_map(
				static fn ( array $node ): array => array( $node[0], $node[1], (int) ( $woo[ $node[0] ] ?? 0 ) ),
				$paths[ (string) $row['category_id'] ] ?? array()
			),
		);

		// Only when unknown, so the items (and hashes) of every other product stay as they were.
		if ( $unknown ) {
			$item['photos_unknown'] = true;
		}

		// The shop's SKU from another field than the product's key (2.1.7); only then, so other items stay.
		$woo_sku = self::woo_sku( $row, $content, $settings, self::$mapped_ean );

		if ( $woo_sku !== (string) $row['sku'] ) {
			$item['woo_sku'] = $woo_sku;

			if ( '' !== $woo_sku && (string) ( $settings['sku_apply'] ?? '' ) === self::sku_key( $settings ) ) {
				$item['sku_apply'] = true;
			}
		}

		if ( self::takes_specs( $settings ) ) {
			$item['specs'] = self::specs( $row['specs'] ?? null );
		}

		// "Atribut proizvoda" (2.1.8): only for a supplier that maps or mapped one, so other items stay the same.
		if ( isset( $settings['attribute_names'] ) ) {
			$attributes = self::attributes( $row, $content, $settings );

			if ( null !== $attributes ) {
				$item['attributes'] = $attributes;
			}
		}

		$axes = self::axes( $content['cbc_variable'] ?? null );

		if ( array() !== $axes ) {
			$item['variable'] = $axes;
			$item['stock']    = null;
		}

		$parent = trim( (string) ( $content['cbc_parent'] ?? '' ) );
		$attrs  = self::axis_values( $content['cbc_attrs'] ?? null );

		if ( '' !== $parent && array() !== $attrs ) {
			$item['variation'] = array(
				'parent'     => $parent,
				'attributes' => $attrs,
			);
			$taxonomy = self::axis_values( $content['cbc_taxonomy'] ?? null );

			if ( array() !== $taxonomy ) {
				$item['variation']['taxonomy'] = $taxonomy;
			}
		}

		return $item;
	}

	/**
	 * @return list<array{name: string, options: list<string>}>
	 */
	private static function axes( mixed $raw ): array {
		$axes = array();

		foreach ( is_array( $raw ) ? $raw : array() as $axis ) {
			if ( ! is_array( $axis ) ) {
				continue;
			}

			$name    = trim( (string) ( $axis['name'] ?? '' ) );
			$options = array();

			foreach ( is_array( $axis['options'] ?? null ) ? $axis['options'] : array() as $option ) {
				if ( ! is_scalar( $option ) ) {
					continue;
				}

				$option = trim( (string) $option );

				if ( '' !== $option ) {
					$options[] = $option;
				}
			}

			if ( '' !== $name && array() !== $options ) {
				$taxonomy = trim( (string) ( $axis['taxonomy'] ?? '' ) );
				$built    = array(
					'name'    => $name,
					'options' => array_values( array_unique( $options ) ),
				);

				if ( '' !== $taxonomy ) {
					$built['taxonomy'] = $taxonomy;
				}

				$axes[] = $built;
			}
		}

		return $axes;
	}

	/**
	 * @return array<string, string>
	 */
	private static function axis_values( mixed $raw ): array {
		$values = array();

		foreach ( is_array( $raw ) ? $raw : array() as $name => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$name  = trim( (string) $name );
			$value = trim( (string) $value );

			if ( '' !== $name && '' !== $value ) {
				$values[ $name ] = $value;
			}
		}

		return $values;
	}

	/**
	 * The specification table as name and value rows, in the supplier's order. A name repeated across
	 * groups carries its group, e.g. "USB 3.1 (Stražnji panel)"; the other repeats join their values.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private static function specs( mixed $json ): array {
		$specs  = is_string( $json ) ? json_decode( $json, true ) : null;
		$rows   = array();
		$groups = array();

		foreach ( is_array( $specs ) ? $specs : array() as $spec ) {
			if ( ! is_array( $spec ) ) {
				continue;
			}

			$group = self::spec_text( $spec[0] ?? '' );
			$name  = self::spec_text( $spec[1] ?? '' );
			$value = self::spec_text( $spec[2] ?? '' );

			if ( '' === $name || '' === $value ) {
				continue;
			}

			$rows[] = array( $group, $name, $value );

			if ( '' !== $group ) {
				$groups[ mb_strtolower( $name ) ][ $group ] = true;
			}
		}

		$table = array();

		foreach ( $rows as [ $group, $name, $value ] ) {
			if ( '' !== $group && count( $groups[ mb_strtolower( $name ) ] ?? array() ) > 1 ) {
				$name .= ' (' . $group . ')';
			}

			$key = mb_strtolower( $name );

			if ( ! isset( $table[ $key ] ) ) {
				$table[ $key ] = array( $name, $value );
			} elseif ( ! in_array( $value, explode( ', ', $table[ $key ][1] ), true ) ) {
				$table[ $key ][1] .= ', ' . $value;
			}
		}

		return array_values( $table );
	}

	/**
	 * The product's own attributes from the fields mapped to "Atribut proizvoda" (2.1.8): one per field, named
	 * as saved (the source field's name unless the shop renamed it), the field's value as its value. Null when
	 * such a field comes from a source not read whole: the product keeps the attributes it has.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $settings
	 * @return list<array{0: string, 1: string}>|null
	 */
	private static function attributes( array $row, array $content, array $settings ): ?array {
		$names = is_array( $settings['attribute_names'] ) ? $settings['attribute_names'] : array();
		$out   = array();

		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $raw ) {
			if ( ! in_array( 'attribute', self::target_list( $raw ), true ) ) {
				continue;
			}

			if ( self::unread_field( (string) $key ) ) {
				return null;
			}

			$value = in_array( $key, self::COLUMNS, true ) ? ( $row[ $key ] ?? null ) : ( $content[ $key ] ?? null );
			$value = is_array( $value ) ? implode( ', ', array_filter( array_map( array( self::class, 'spec_text' ), $value ), 'strlen' ) ) : self::spec_text( $value );
			$name  = self::spec_text( $names[ $key ] ?? $key );

			if ( '' !== $name && '' !== $value ) {
				$out[] = array( $name, $value );
			}
		}

		return $out;
	}

	private static function spec_text( mixed $text ): string {
		return is_scalar( $text ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) ) : '';
	}

	/**
	 * The supplier field mapped to the shop's SKU ('' when none is).
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function sku_key( array $settings ): string {
		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $target ) {
			if ( in_array( 'sku', self::target_list( $target ), true ) ) {
				return (string) $key;
			}
		}

		return '';
	}

	/**
	 * The shop's SKU of a catalog row: the product's key when SKU is mapped from the identity field, else the
	 * value of the field mapped to SKU; '' when SKU is not taken or the field is empty (then nothing is made).
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $settings
	 */
	public static function woo_sku( array $row, array $content, array $settings, bool $custom ): string {
		$key = self::sku_key( $settings );

		// A mapping saved before 2.1.7 may leave the supplier's code out (the old hub took it as the SKU
		// without a row): it stays the SKU. Only "Ne preuzimaj" saved on the field itself takes none.
		if ( '' === $key ) {
			$fields = is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();

			return ! $custom && ! array_key_exists( 'sku', $fields ) ? (string) $row['sku'] : '';
		}

		$identity = $custom ? Custom_Catalog::identity( $settings ) : 'sku';

		if ( $key === $identity ) {
			return (string) $row['sku'];
		}

		$value = in_array( $key, self::COLUMNS, true ) ? ( $row[ $key ] ?? null ) : ( $content[ $key ] ?? null );

		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, 64 ) : '';
	}

	/**
	 * Price and stock alone, for a product whose content stayed the same.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $settings
	 * offer_at is the version of price and stock (µs of the supplier's data), so the shop never puts an
	 * older offer over a newer one.
	 *
	 * @return array{sku: string, part: string, fields: object, stock: array{quantity: int|null, in_stock: bool}|null, offer_at: int}
	 */
	private static function offer( array $row, array $settings ): array {
		[ $fields, $stock ] = self::fields( $row, array(), $settings['fields'], true, Stock_Rules::from( $settings ), self::prices_catalog( $settings ) );

		return array(
			'sku'      => (string) $row['sku'],
			'part'     => self::OFFER,
			'fields'   => (object) $fields,
			'stock'    => $stock,
			'offer_at' => (int) ( $row['offer_at'] ?? 0 ),
		);
	}

	/**
	 * Mapped field values and the stock entry.
	 *
	 * @param array<string, mixed>  $row
	 * @param array<string, mixed>  $content
	 * @param array<string, string|list<string>> $map Supplier field => Woo target, or several targets.
	 * @param list<string> $catalog Own catalog fields a joined source has under the same name (prices_catalog()).
	 * @return array{0: array<string, mixed>, 1: array{quantity: int|null, in_stock: bool, on_request: bool}|null}
	 */
	private static function fields( array $row, array $content, array $map, bool $offer_only, ?array $config = null, array $catalog = array() ): array {
		$fields = array();
		$stock  = null;
		$stored = null;

		foreach ( $map as $key => $raw ) {
			foreach ( self::target_list( $raw ) as $target ) {
			if ( '' === $target || in_array( $target, array( 'image', 'images', 'gallery' ), true ) || in_array( $target, self::LATER, true ) ) {
				continue;
			}

			if ( $offer_only && ! in_array( $key, self::OFFER_KEYS, true ) && ! in_array( $target, array( 'regular_price', 'stock_quantity', 'stock_status', 'selling_price', 'sale_price' ), true ) ) {
				continue;
			}

			// The supplier's selling and sale price: from exactly the mapped field, also in a price pass. A named
			// supplier's purchase price from a source field other than its price columns too (2.1.8).
			if ( in_array( $target, self::PRICES, true ) || ( 'regular_price' === $target && ! self::$mapped_ean && ! in_array( (string) $key, self::COLUMNS, true ) ) ) {
				if ( isset( $fields[ $target ] ) ) {
					continue;
				}

				// A price pass sends no content; the stored one serves only the price fields.
				if ( array() === $content && null === $stored ) {
					$stored = json_decode( (string) ( $row['content'] ?? '' ), true );
					$stored = is_array( $stored ) ? $stored : array();
				}

				$price = self::price_of( $row, array() === $content ? (array) $stored : $content, (string) $key, $target, $catalog );

				if ( null !== $price ) {
					$fields[ $target ] = $price;
				}

				continue;
			}

			// The two stock destinations make one entry together, after the loop (stock_entry()). The old
			// "Zaliha" (2.1.6) is gone: a mapping still saved with it waits for the shop (remap()).
			if ( 'stock_quantity' === $target || 'stock_status' === $target || 'stock' === $target ) {
				continue;
			}

			// An own supplier's price key is the hub's price column (Custom_Catalog::with_saved_fields()): a
			// price list refresh updates that column, never the catalog content, so it is read from there.
			if ( self::$mapped_ean && 'regular_price' === $raw ) {
				if ( null !== $row['price'] && ! isset( $fields[ $target ] ) ) {
					$fields[ $target ] = (float) $row['price'];
				}

				continue;
			}

			$value = in_array( $key, self::COLUMNS, true ) ? $row[ $key ] : ( $content[ $key ] ?? null );

			// Joined rows of an own supplier's source that disagree (2.1.8): a destination of one value takes
			// none of them; the shop keeps what it has.
			if ( is_array( $value ) && ! self::takes_list( $target ) && in_array( $key, is_array( $content['cbc_many'] ?? null ) ? $content['cbc_many'] : array(), true ) ) {
				continue;
			}

			// A repeated source field is a list: the shop's fields take text (attributes split it at commas).
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( static fn ( $part ) => is_scalar( $part ) ? trim( (string) $part ) : '', $value ), 'strlen' ) );
			}

			if ( null === $value || '' === $value || isset( $fields[ $target ] ) ) {
				continue;
			}

			if ( 'regular_price' === $target && ! in_array( $key, array( 'price', 'retail_price' ), true ) ) {
				$money = Custom_File::money( is_scalar( $value ) ? (string) $value : '' );

				if ( null === $money ) {
					continue;
				}

				$fields[ $target ] = $money;
				continue;
			}

			// Weight and dimensions from a source text ("1,5", "9,1 kg") as a number; the shop's decimal format
			// would read the comma as a thousands separator. A value that is no number is not written.
			if ( in_array( $target, array( 'weight', 'length', 'width', 'height' ), true ) && is_string( $value ) ) {
				$number = Custom_File::money( $value );

				if ( null === $number ) {
					continue;
				}

				$fields[ $target ] = $number;
				continue;
			}

			$fields[ $target ] = in_array( $key, array( 'price', 'retail_price' ), true ) ? (float) $value : $value;
			}
		}

		if ( null !== $config ) {
			$stock = self::stock_entry( $row, $content, $config );
		}

		return array( $fields, $stock );
	}

	/**
	 * Whether a supplier's missing stock is unknown, never "available": its stock goes to the quantity or
	 * status destination. Without a known state such a product keeps its stock and visibility, and its offer
	 * is never confirmed stock for the winner.
	 */
	public static function unknown_keeps( string $supplier ): bool {
		return '' !== self::stock_kind( $supplier );
	}

	/**
	 * How a supplier states stock: 'pieces' (the quantity destination), 'status' (the status destination
	 * alone), 'remap' (a mapping still saved with the removed "Zaliha", remap()) or '' (stock not mapped:
	 * never written). Entries rebuilt from a link row (a winner, a restock) carry no flags, so the writer
	 * asks this.
	 */
	public static function stock_kind( string $supplier ): string {
		if ( ! isset( self::$keeps[ $supplier ] ) ) {
			$row      = Db::row( 'SELECT settings FROM {connections} WHERE supplier = ?', array( $supplier ) );
			$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );
			$settings = is_array( $settings ) ? $settings : array();
			$config   = Stock_Rules::from( $settings );

			self::$keeps[ $supplier ] = Stock_Rules::stale( $settings ) ? 'remap' : ( null === $config ? '' : ( array() === $config['quantity'] ? 'status' : 'pieces' ) );
		}

		return self::$keeps[ $supplier ];
	}

	/**
	 * The supplier's saved mapping still sends stock to the removed "Zaliha (dosadašnje ponašanje)" (2.1.7):
	 * nothing of it is written into the shop (Slots::active()) until the shop maps stock again, or leaves it
	 * out, and saves. Its products, stock, prices, photos and statuses stay as they are.
	 */
	public static function remap( string $supplier ): bool {
		return 'remap' === self::stock_kind( $supplier );
	}

	public static function forget_keeps(): void {
		self::$keeps = array();
	}

	/**
	 * Own catalog fields mapped to a price that a joined source has under the same name (2.1.8): such a
	 * field is the catalog's value, never the price list row's of the same name (Api\Catalog::save()).
	 *
	 * @param array<string, mixed> $settings
	 * @return list<string>
	 */
	private static function prices_catalog( array $settings ): array {
		return is_array( $settings['prices_catalog'] ?? null ) ? array_map( 'strval', $settings['prices_catalog'] ) : array();
	}

	/**
	 * The mapped price field of one product (2.1.8): the latest price list row's value of this source field
	 * (offer_fields), else the catalog's. Null is unknown and changes nothing: a source not read whole, rows
	 * that disagree, a value that is no price, a negative one, a selling price of 0. A sale price that is
	 * empty or 0 in a source read whole is 0: the sale has ended.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content
	 * @param list<string>         $catalog
	 */
	private static function price_of( array $row, array $content, string $key, string $target, array $catalog ): ?float {
		if ( self::unread_field( $key ) ) {
			return null;
		}

		if ( in_array( $key, self::COLUMNS, true ) ) {
			$value = $row[ $key ] ?? null;
		} else {
			$offer = in_array( $key, $catalog, true ) ? null : json_decode( (string) ( $row['offer_fields'] ?? '' ), true );
			$value = is_array( $offer ) && array_key_exists( $key, $offer ) ? $offer[ $key ] : ( $content[ $key ] ?? null );
		}

		if ( is_array( $value ) ) {
			return null;
		}

		$money = Custom_File::money( is_scalar( $value ) ? (string) $value : '' );
		$sale  = 'sale_price' === $target;

		if ( null === $money ) {
			return $sale && ( null === $value || '' === trim( (string) $value ) ) ? 0.0 : null;
		}

		if ( $money < 0 ) {
			return null;
		}

		return $money > 0 || $sale ? $money : null;
	}

	/**
	 * Keys of the fields mapped to the selling or sale price (and a named supplier's purchase price) that a
	 * price list row may carry: kept in offer_fields so a price pass reads their newest value (Offer_Writer).
	 * Columns are read as columns; an own supplier's purchase price is its price column (Custom_Catalog).
	 *
	 * @param array<string, mixed> $settings
	 * @return list<string>
	 */
	public static function price_keys( array $settings, bool $named = false ): array {
		$out    = array();
		$prices = $named ? array_merge( self::PRICES, array( 'regular_price' ) ) : self::PRICES;

		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $raw ) {
			if ( array() !== array_intersect( $prices, self::target_list( $raw ) ) && ! in_array( (string) $key, self::COLUMNS, true ) ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * The stock entry of the two stock destinations (2.1.7), from the row's one stock result (stock_state,
	 * Stock_Rules::state()), the same the selection, the counts and the gate read:
	 * - with the quantity: the real pieces ('pieces'), in stock and on order as the result says;
	 * - status alone: the result without pieces ('status').
	 * An unknown result is 'unknown': the shop keeps its state.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $content Empty in a price pass: read from the row only when the quantity needs it.
	 * @param array<string, mixed> $config  Stock_Rules::from().
	 * @return array<string, mixed>
	 */
	private static function stock_entry( array $row, array $content, array $config ): array {
		$state = null === ( $row['stock_state'] ?? null ) ? null : (int) $row['stock_state'];
		$kind  = array() === $config['quantity'] ? array( 'status' => true ) : array( 'pieces' => true );

		if ( null === $state ) {
			return array(
				'quantity'   => null,
				'in_stock'   => false,
				'on_request' => false,
				'unknown'    => true,
			) + $kind;
		}

		$pieces = null;

		if ( isset( $kind['pieces'] ) ) {
			if ( array() === $content && array() !== array_diff( $config['quantity'], array( 'stock', 'availability' ) ) ) {
				$content = json_decode( (string) ( $row['content'] ?? '' ), true );
				$content = is_array( $content ) ? $content : array();
			}

			$offer  = json_decode( (string) ( $row['offer_fields'] ?? '' ), true );
			$pieces = Stock_Rules::pieces( $config, $row, is_array( $offer ) ? $offer : null, $content );
		}

		return array(
			'quantity'   => $pieces,
			'in_stock'   => Stock_Rules::IN === $state,
			'on_request' => Stock_Rules::BACKORDER === $state,
		) + $kind;
	}

	/**
	 * A saved destination is one string. Several destinations are a list. Empty means the field is skipped.
	 *
	 * @param mixed $target
	 * @return list<string>
	 */
	/**
	 * Whether the field's pictures are known this time: every source it comes from was read whole (2.1.4).
	 * ALSO's moved "image" (v1_gallery) is the CNET gallery or the catalog picture, so it needs both.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function pictures_known( array $settings, string $key ): bool {
		if ( self::unread_field( $key ) ) {
			return false;
		}

		return ! ( 'image' === $key && ! empty( $settings['v1_gallery'] ) && self::unread_field( 'gallery' ) );
	}

	/**
	 * Picture addresses of one mapped field. A mapping moved from the old hub with ALSO's "image"
	 * (v1_gallery) keeps the hub's meaning: the CNET gallery, or the catalog picture when the product has
	 * none, as one list in the same order, so the item (and its hash) stays as V1 wrote it.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $content
	 * @return list<string>
	 */
	public static function pictures( array $settings, array $content, string $key ): array {
		if ( 'image' === $key && ! empty( $settings['v1_gallery'] ) ) {
			$gallery = Images::urls( $content['gallery'] ?? null );

			if ( array() !== $gallery ) {
				return $gallery;
			}
		}

		return Images::urls( $content[ $key ] ?? null );
	}

	/**
	 * Whether ALSO settings still carry the old hub's "image" mapping: "image" goes to a picture target
	 * and no field is mapped to the gallery itself.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function v1_gallery( array $settings ): bool {
		$fields   = is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();
		$pictures = array( 'image', 'images', 'gallery' );

		if ( array() === array_intersect( $pictures, self::target_list( $fields['image'] ?? '' ) ) ) {
			return false;
		}

		return array() === array_intersect( $pictures, self::target_list( $fields['gallery'] ?? '' ) );
	}

	/**
	 * Whether a destination takes several values: pictures, tags, specifications, attributes, terms.
	 */
	public static function takes_list( string $target ): bool {
		if ( in_array( $target, array( 'image', 'images', 'gallery', 'tags', 'specifications' ), true ) ) {
			return true;
		}

		$entry = \ConnectByCode\Import\Targets::get( $target );

		return null !== $entry && in_array( (string) ( $entry['type'] ?? '' ), array( 'terms', 'specs', 'attribute', 'media' ), true );
	}

	private static function target_list( $target ): array {
		if ( is_string( $target ) ) {
			return '' === $target ? array() : array( $target );
		}

		if ( ! is_array( $target ) ) {
			return array();
		}

		$list = array();

		foreach ( $target as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$list[] = $item;
			}
		}

		return $list;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{sku: string, part: string}
	 */
	private static function marker( array $row, string $part ): array {
		return array(
			'sku'  => (string) $row['sku'],
			'part' => $part,
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array<string, true> Chosen categories.
	 */
	private static function choice( array $settings ): array {
		return array_fill_keys( array_map( 'strval', $settings['categories'] ), true );
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, true>  $choice
	 */
	private static function chosen( array $row, array $choice ): bool {
		return isset( $choice[ (string) $row['category_id'] ] );
	}

	private const HELD_ABSENT = 'NOT EXISTS (SELECT 1 FROM {connection_held} AS shop_held WHERE shop_held.connection_id = {catalog_products}.connection_id AND shop_held.sku = {catalog_products}.sku)';

	/**
	 * Active products in the choice the shop does not keep yet and that pass intake.
	 * The whole catalogue page and the "new" half of a narrow change feed.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function count_fit( int $connection, array $settings ): int {
		$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();
		$gate       = self::gate( $settings );

		if ( array() === $categories || null === $gate ) {
			return 0;
		}

		[ $where, $params ] = Store::selection( $connection, $categories );

		return (int) Db::value(
			"SELECT COUNT(*) FROM {catalog_products} WHERE {$where} AND " . self::HELD_ABSENT . " AND {$gate}",
			$params
		);
	}

	/**
	 * Kept SKUs that changed, plus new products intake allows when $allow_new is set.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function count_narrow( int $connection, array $settings, int $since, bool $allow_new ): int {
		$held = self::count_held( $connection, $settings, $since );

		return $allow_new ? $held + self::count_fit( $connection, $settings ) : $held;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param list<string>         $private_hosts
	 * @return array{items: list<array<string, mixed>>, scanned: int, next: string}
	 */
	private static function narrow( int $connection, array $settings, int $since, string $after, int $limit, array $private_hosts, bool $allow_new ): array {
		self::mapped_ean( $connection );

		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$held  = self::held_rows( $connection, $settings, $since, $after, $limit );
		$fresh = $allow_new ? self::fresh_rows( $connection, $settings, $after, $limit ) : array();

		foreach ( $fresh as $index => $row ) {
			$fresh[ $index ]['_fresh'] = true;
		}

		$rows  = self::merge_rows( $held, $fresh, $limit + 1 );
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$specs  = self::takes_specs( $settings );
		$choice = is_array( $settings['categories'] ?? null ) ? self::choice( $settings ) : array();
		$paths  = array();
		$items  = array();

		foreach ( $rows as $row ) {
			if ( ! empty( $row['_fresh'] ) ) {
				$paths   = array() === $paths ? Store::paths( $connection ) : $paths;
				$items[] = self::item( $row, $settings, $paths, $private_hosts );
				continue;
			}

			if ( ! (bool) $row['active'] ) {
				$items[] = self::marker( $row, self::REMOVED );
			} elseif ( array() !== $choice && ! self::chosen( $row, $choice ) ) {
				// The supplier moved a product the shop keeps out of the chosen categories: the same as a full
				// pass (items()) says of it, so the shop's rule for excluded products applies (R08b).
				$items[] = self::marker( $row, self::EXCLUDED );
			} elseif ( (bool) $row['content_changed'] || ( $specs && (bool) $row['specs_changed'] ) ) {
				$paths   = array() === $paths ? Store::paths( $connection ) : $paths;
				$items[] = self::item( $row, $settings, $paths, $private_hosts );
			} else {
				$items[] = self::offer( $row, $settings );
			}
		}

		return array(
			'items'   => $items,
			'scanned' => count( $rows ),
			'next'    => $more && array() !== $rows ? (string) $rows[ count( $rows ) - 1 ]['sku'] : '',
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return list<array<string, mixed>>
	 */
	private static function held_rows( int $connection, array $settings, int $since, string $after, int $limit ): array {
		$at    = gmdate( 'Y-m-d H:i:s', $since );
		$specs = self::takes_specs( $settings );

		// Walked from the shop's own SKUs (connection_held), not from the whole catalog: a shop that keeps
		// 5 of 50 000 products reads 5 rows (R08b). The same rows as the hub's EXISTS over the catalog.
		return Db::rows(
			'SELECT p.sku, p.name, p.brand, p.category_id, p.ean, p.price, p.retail_price, p.stock, p.availability, p.available, p.on_request, p.stock_state, p.offer_fields, p.offer_at, p.active, p.content, p.specs, p.details,
				p.content_changed_at >= ? AS content_changed, p.specs_changed_at >= ? AS specs_changed
			FROM {connection_held} AS shop_held
			JOIN {catalog_products} AS p ON p.connection_id = shop_held.connection_id AND p.sku = shop_held.sku
			WHERE shop_held.connection_id = ? AND shop_held.sku > ? AND (' . self::changed( $specs, 'p.' ) . ')
			ORDER BY shop_held.sku
			LIMIT ' . ( $limit + 1 ),
			array_merge( array( $at, $at, $connection, $after ), array_fill( 0, $specs ? 3 : 2, $at ) )
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return list<array<string, mixed>>
	 */
	private static function fresh_rows( int $connection, array $settings, string $after, int $limit ): array {
		$categories = is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array();
		$gate       = self::gate( $settings );

		if ( array() === $categories || null === $gate ) {
			return array();
		}

		return Db::rows(
			self::SELECT . ' WHERE connection_id = ? AND active = 1 AND category_id IN (' . implode( ', ', array_fill( 0, count( $categories ), '?' ) ) . ') AND ' . self::HELD_ABSENT . ' AND ' . $gate . ' AND sku > ? ORDER BY sku LIMIT ' . ( $limit + 1 ),
			array_merge( array( $connection ), array_values( $categories ), array( $after ) )
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private static function count_held( int $connection, array $settings, int $since ): int {
		$at    = gmdate( 'Y-m-d H:i:s', $since );
		$specs = self::takes_specs( $settings );

		return (int) Db::value(
			'SELECT COUNT(*) FROM {connection_held} AS shop_held JOIN {catalog_products} AS p ON p.connection_id = shop_held.connection_id AND p.sku = shop_held.sku WHERE shop_held.connection_id = ? AND (' . self::changed( $specs, 'p.' ) . ')',
			array_merge( array( $connection ), array_fill( 0, $specs ? 3 : 2, $at ) )
		);
	}

	/**
	 * New products the shop asked to receive. Null when it does not want any.
	 * Missing intake matches the shop defaults: create, skip zero stock, skip on request.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function gate( array $settings ): ?string {
		$raw    = is_array( $settings['intake'] ?? null ) ? $settings['intake'] : array();
		$stored = array() !== $raw;
		$intake = array(
			'create_new'        => $stored ? ! empty( $raw['create_new'] ) : true,
			'skip_no_stock'     => $stored ? ! empty( $raw['skip_no_stock'] ) : true,
			'import_on_request' => ! empty( $raw['import_on_request'] ),
		);

		if ( ! $intake['create_new'] ) {
			return null;
		}

		$parent = 'content LIKE \'%cbc_variable%\'';

		// One stock result for every decision: the adapter's columns as in 2.1.6, or the stock configuration's
		// result (Stock_Rules::sql()), where unknown is neither in stock nor on request.
		[ $available, $requested ] = Stock_Rules::sql( Stock_Rules::from( $settings ) );

		if ( $intake['skip_no_stock'] && $intake['import_on_request'] ) {
			return '(' . $available . ' = 1 OR ' . $requested . ' = 1 OR ' . $parent . ')';
		}

		if ( $intake['skip_no_stock'] ) {
			return '((' . $available . ' = 1 AND ' . $requested . ' = 0) OR ' . $parent . ')';
		}

		if ( ! $intake['import_on_request'] ) {
			return $requested . ' = 0';
		}

		return '1 = 1';
	}

	/**
	 * @param list<array<string, mixed>> $left
	 * @param list<array<string, mixed>> $right
	 * @return list<array<string, mixed>>
	 */
	private static function merge_rows( array $left, array $right, int $limit ): array {
		$out  = array();
		$i    = 0;
		$j    = 0;
		$last = null;
		$ln   = count( $left );
		$rn   = count( $right );

		while ( count( $out ) < $limit && ( $i < $ln || $j < $rn ) ) {
			$take_left = $j >= $rn || ( $i < $ln && strcmp( (string) $left[ $i ]['sku'], (string) $right[ $j ]['sku'] ) <= 0 );
			$row       = $take_left ? $left[ $i++ ] : $right[ $j++ ];
			$sku       = (string) $row['sku'];

			if ( $sku === $last ) {
				continue;
			}

			$last  = $sku;
			$out[] = $row;
		}

		return $out;
	}
}
