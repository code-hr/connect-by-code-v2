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
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Registry;

defined( 'ABSPATH' ) || exit;

class Feed {

	public const MAX_LIMIT = 500;

	/** Item parts in a change feed. A full item carries no part. */
	public const OFFER    = 'offer';
	public const REMOVED  = 'removed';
	public const EXCLUDED = 'excluded';

	/** Targets an item carries outside its fields: the specification table comes as its own list. */
	private const LATER = array( 'specifications' );

	/** Columns read directly; every other field comes from the content JSON. */
	private const COLUMNS = array( 'name', 'brand', 'ean', 'price', 'retail_price' );

	/** Fields that come from price and stock, the part a price list refresh changes. */
	private const OFFER_KEYS = array( 'price', 'retail_price', 'availability', 'stock' );

	private const SELECT = 'SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, available, on_request, offer_at, active, content, specs, details FROM {catalog_products}';

	/**
	 * Suppliers that state availability as a level without pieces (MSAN 0–4 in GetProductsPriceList). A
	 * level that is missing, empty or out of range is unknown: the shop keeps the stock it shows (2.1.6).
	 */
	public const LEVELS = array( 'msan' );

	/** Custom connections use EAN only from the key mapped to it. Named suppliers keep the column. */
	private static bool $mapped_ean = false;

	/** This read's supplier states levels (LEVELS). */
	private static bool $levels = false;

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
			'SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, available, on_request, offer_at, active, content, specs, details,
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

		foreach ( $rows as $row ) {
			$found[ (string) $row['sku'] ] = true;

			if ( ! (bool) $row['active'] ) {
				$items[] = self::marker( $row, self::REMOVED );
			} elseif ( ! self::chosen( $row, $choice ) ) {
				$items[] = self::marker( $row, self::EXCLUDED );
			} else {
				$paths   = array() === $paths ? Store::paths( $connection ) : $paths;
				$items[] = self::item( $row, $settings, $paths, $private_hosts );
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
		self::$levels     = in_array( $supplier, self::LEVELS, true );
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

			$digits = preg_replace( '/\D/', '', (string) ( $content[ $key ] ?? '' ) ) ?? '';

			return strlen( $digits ) >= 8 && strlen( $digits ) <= 14 ? $digits : '';
		}

		return '';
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

		[ $fields, $stock ] = self::fields( $row, $content, $settings['fields'], false );

		$woo  = (array) $settings['woo'];
		$item = array(
			'sku'      => (string) $row['sku'],
			'fields'   => (object) $fields,
			'stock'    => $stock,
			'offer_at' => (int) ( $row['offer_at'] ?? 0 ),
			'images'   => $images,
			'brand'    => (string) ( $row['brand'] ?? '' ),
			'ean'      => self::$mapped_ean ? self::mapped_ean_value( $content, $settings['fields'] ) : (string) ( $row['ean'] ?? '' ),
			'category' => array_map(
				static fn ( array $node ): array => array( $node[0], $node[1], (int) ( $woo[ $node[0] ] ?? 0 ) ),
				$paths[ (string) $row['category_id'] ] ?? array()
			),
		);

		// Only when unknown, so the items (and hashes) of every other product stay as they were.
		if ( $unknown ) {
			$item['photos_unknown'] = true;
		}

		if ( self::takes_specs( $settings ) ) {
			$item['specs'] = self::specs( $row['specs'] ?? null );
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

	private static function spec_text( mixed $text ): string {
		return is_scalar( $text ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) ) : '';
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
		[ $fields, $stock ] = self::fields( $row, array(), $settings['fields'], true );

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
	 * @return array{0: array<string, mixed>, 1: array{quantity: int|null, in_stock: bool, on_request: bool}|null}
	 */
	private static function fields( array $row, array $content, array $map, bool $offer_only ): array {
		$fields = array();
		$stock  = null;

		foreach ( $map as $key => $raw ) {
			foreach ( self::target_list( $raw ) as $target ) {
			if ( '' === $target || in_array( $target, array( 'image', 'images', 'gallery' ), true ) || in_array( $target, self::LATER, true ) ) {
				continue;
			}

			if ( $offer_only && ! in_array( $key, self::OFFER_KEYS, true ) && 'regular_price' !== $target && 'stock' !== $target ) {
				continue;
			}

			// A level supplier without a level for this product says nothing about its stock: never "none".
			if ( 'stock' === $target && self::$levels && null === $row['stock'] && null === ( $row['availability'] ?? null ) ) {
				$stock = array(
					'quantity'   => null,
					'in_stock'   => false,
					'on_request' => false,
					'unknown'    => true,
				);

				continue;
			}

			if ( 'stock' === $target ) {
				$stock = array(
					'quantity'   => null === $row['stock'] ? null : (int) $row['stock'],
					'in_stock'   => (bool) $row['available'],
					'on_request' => (bool) $row['on_request'],
				);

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

		return array( $fields, $stock );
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
			'SELECT p.sku, p.name, p.brand, p.category_id, p.ean, p.price, p.retail_price, p.stock, p.availability, p.available, p.on_request, p.offer_at, p.active, p.content, p.specs, p.details,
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

		if ( $intake['skip_no_stock'] && $intake['import_on_request'] ) {
			return '(available = 1 OR on_request = 1 OR ' . $parent . ')';
		}

		if ( $intake['skip_no_stock'] ) {
			return '((available = 1 AND on_request = 0) OR ' . $parent . ')';
		}

		if ( ! $intake['import_on_request'] ) {
			return 'on_request = 0';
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
