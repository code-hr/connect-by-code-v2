<?php
/**
 * Supplier catalog on the server: its state, category tree, brands and fields,
 * and the shop's choice of what to import.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Catalog {

	private const STATUSES = array( 'none', 'queued', 'loading', 'waiting', 'ready', 'failed' );

	/**
	 * State only until the first download finished, then also the tree, brands, fields and saved choice.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( string $supplier ) {
		$body = Hub_Client::request( 'GET', self::path( $supplier, 'catalog' ), null, 20 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$catalog = array( 'catalog' => self::state( $body['catalog'] ?? array() ) );

		if ( $catalog['catalog']['refreshed_at'] > 0 ) {
			$custom = Custom::is( $supplier );

			$catalog += array(
				'categories' => self::categories( $body['categories'] ?? array() ),
				'brands'     => self::brands_list( $body['brands'] ?? array() ),
				'fields'     => self::fields( $body['fields'] ?? array(), ! $custom ),
				'sources'    => self::sources( $body['sources'] ?? array() ),
				'settings'   => self::settings( $body['settings'] ?? null ),
				'source'     => mb_substr( wp_check_invalid_utf8( (string) ( $body['source'] ?? '' ) ), 0, 42000 ),
				'itemFields' => in_array( $body['item_fields'] ?? '', array( 'loading', 'missing' ), true ) ? (string) $body['item_fields'] : '',
				'identity'   => sanitize_key( (string) ( $body['identity'] ?? '' ) ),
				'stock'      => self::stock( is_array( $body['stock'] ?? null ) ? $body['stock'] : array() ),
				'priceSource' => sanitize_key( (string) ( $body['price_source'] ?? '' ) ),
				'split'       => self::split( is_array( $body['split'] ?? null ) ? $body['split'] : array() ),
				// The own supplier's field the categories come from (2.1.8, Kategorije tab).
				'categoryField' => sanitize_key( (string) ( $body['category_field'] ?? '' ) ),
			);

			if ( $custom && is_array( $body['needs'] ?? null ) ) {
				$targets = array();

				foreach ( is_array( $body['needs']['targets'] ?? null ) ? $body['needs']['targets'] : array() as $target ) {
					$target = sanitize_key( (string) $target );

					if ( '' !== $target ) {
						$targets[] = $target;
					}
				}

				$catalog['needs'] = array(
					'targets' => $targets,
					'stock'   => sanitize_key( (string) ( $body['needs']['stock'] ?? '' ) ),
				);
			}
		}

		return $catalog;
	}

	/**
	 * Fields of joined sources with different values for one product (2.1.8) and the list destinations.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{fields: list<array{key: string, count: int}>, lists: list<string>}
	 */
	private static function split( array $raw ): array {
		$fields = array();

		foreach ( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array() as $field ) {
			$key = is_array( $field ) ? sanitize_key( (string) ( $field['key'] ?? '' ) ) : '';

			if ( '' !== $key ) {
				$fields[] = array(
					'key'   => $key,
					'count' => max( 0, (int) ( $field['count'] ?? 0 ) ),
				);
			}
		}

		return array(
			'fields' => $fields,
			'lists'  => array_values( array_filter( array_map( static fn ( $id ): string => sanitize_key( (string) $id ), is_array( $raw['lists'] ?? null ) ? $raw['lists'] : array() ) ) ),
		);
	}

	/**
	 * Asks the server to download the catalog again.
	 *
	 * @return array<string, mixed>|\WP_Error The new state.
	 */
	public static function refresh( string $supplier ) {
		$body = Hub_Client::request( 'POST', self::path( $supplier, 'catalog' ), array(), 15 );

		return is_wp_error( $body ) ? $body : self::state( $body['catalog'] ?? array() );
	}

	/**
	 * Brands in the given categories, each with its counts per category.
	 *
	 * @param list<string> $categories
	 * @return list<array{0: string, 1: int, 2: int, 3: int, 4: list<array{0: string, 1: int, 2: int, 3: int}>}>|\WP_Error
	 */
	public static function brands( string $supplier, array $categories, ?string $field = null ) {
		$body = Hub_Client::request( 'POST', self::path( $supplier, 'brands' ), array( 'categories' => array_values( $categories ) ) + ( null === $field ? array() : array( 'brand_field' => $field ) ), 20 );

		return is_wp_error( $body ) ? $body : self::brands_list( $body['brands'] ?? array() );
	}

	/**
	 * @param array{categories: list<string>, woo: array<string, int>, fields: array<string, string>} $settings
	 * @return array{products: int, categories: int, catalog_categories: int, added: list<string>|null, removed: list<string>|null}|\WP_Error Products the choice covers. added and removed are null on a hub that does not send the difference.
	 */
	public static function save( string $supplier, array $settings ) {
		$settings['woo']    = (object) $settings['woo'];
		$settings['intake'] = Settings::intake();

		$body = Hub_Client::request( 'POST', self::path( $supplier, 'settings' ), $settings, 20 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return array(
			'products'           => max( 0, (int) ( $body['products'] ?? 0 ) ),
			'categories'         => max( 0, (int) ( $body['categories'] ?? count( $settings['categories'] ) ) ),
			'catalog_categories' => max( 0, (int) ( $body['catalog_categories'] ?? 0 ) ),
			'added'              => array_key_exists( 'added', $body ) ? self::id_list( $body['added'] ) : null,
			'removed'            => array_key_exists( 'removed', $body ) ? self::id_list( $body['removed'] ) : null,
		);
	}

	/**
	 * A supplier category id as the server sends it.
	 */
	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private static function id_list( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( array( self::class, 'category_id' ), $raw ) ) ) );
	}

	public static function category_id( $value ): string {
		$id = is_scalar( $value ) ? (string) $value : '';

		return preg_match( '/^[A-Za-z0-9_.-]{1,64}$/', $id ) ? $id : '';
	}

	private static function path( string $supplier, string $part ): string {
		return '/v1/connections/' . rawurlencode( $supplier ) . '/' . $part;
	}

	/**
	 * @param mixed $raw
	 * @return array{status: string, stage: string, progress: int, message: string, error: string, products: int, available: int, requested: int, categories: int, brands: int, refreshed_at: int, specs_at: int}
	 */
	private static function state( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$status = (string) ( $raw['status'] ?? '' );

		return array(
			'status'       => in_array( $status, self::STATUSES, true ) ? $status : 'none',
			'stage'        => sanitize_key( (string) ( $raw['stage'] ?? '' ) ),
			'progress'     => min( 100, max( 0, (int) ( $raw['progress'] ?? 0 ) ) ),
			'message'      => sanitize_text_field( (string) ( $raw['message'] ?? '' ) ),
			'error'        => sanitize_key( (string) ( $raw['error'] ?? '' ) ),
			'products'     => max( 0, (int) ( $raw['products'] ?? 0 ) ),
			'available'    => max( 0, (int) ( $raw['available'] ?? 0 ) ),
			'requested'    => max( 0, (int) ( $raw['requested'] ?? 0 ) ),
			'categories'   => max( 0, (int) ( $raw['categories'] ?? 0 ) ),
			'brands'       => max( 0, (int) ( $raw['brands'] ?? 0 ) ),
			'refreshed_at' => max( 0, (int) ( $raw['refreshed_at'] ?? 0 ) ),
			'specs_at'     => max( 0, (int) ( $raw['specs_at'] ?? 0 ) ),
		);
	}

	/**
	 * Rows: id, parent id, name, products directly in it, of those available, of those on request.
	 *
	 * @param mixed $raw
	 * @return list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int}>
	 */
	private static function categories( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			$id = is_array( $row ) ? self::category_id( $row[0] ?? '' ) : '';

			if ( '' === $id ) {
				continue;
			}

			$out[] = array(
				$id,
				self::category_id( $row[1] ?? '' ),
				sanitize_text_field( (string) ( $row[2] ?? '' ) ),
				max( 0, (int) ( $row[3] ?? 0 ) ),
				max( 0, (int) ( $row[4] ?? 0 ) ),
				max( 0, (int) ( $row[5] ?? 0 ) ),
			);
		}

		return $out;
	}

	/**
	 * Rows: brand ('' for products without one), products, available, on request, and the same per category.
	 *
	 * @param mixed $raw
	 * @return list<array{0: string, 1: int, 2: int, 3: int, 4: list<array{0: string, 1: int, 2: int, 3: int}>}>
	 */
	private static function brands_list( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( is_array( $row ) && is_scalar( $row[0] ?? null ) ) {
				$legacy = is_array( $row[3] ?? null );
				$split  = array();

				foreach ( $legacy ? $row[3] : ( is_array( $row[4] ?? null ) ? $row[4] : array() ) as $part ) {
					$id = is_array( $part ) ? self::category_id( $part[0] ?? '' ) : '';

					if ( '' !== $id ) {
						$split[] = array( $id, max( 0, (int) ( $part[1] ?? 0 ) ), max( 0, (int) ( $part[2] ?? 0 ) ), max( 0, (int) ( $part[3] ?? 0 ) ) );
					}
				}

				$out[] = array(
					sanitize_text_field( (string) $row[0] ),
					max( 0, (int) ( $row[1] ?? 0 ) ),
					max( 0, (int) ( $row[2] ?? 0 ) ),
					$legacy ? 0 : max( 0, (int) ( $row[3] ?? 0 ) ),
					$split,
				);
			}
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return list<array{key: string, label: string, source: string, link: bool, rule: list<array{source: string, path: string}>, target: string, sample: string}>
	 */
	private static function fields( $raw, bool $ensure_sku = true ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $field ) {
			$key = is_array( $field ) ? sanitize_key( (string) ( $field['key'] ?? '' ) ) : '';

			if ( '' === $key ) {
				continue;
			}

			$inside = array();

			foreach ( is_array( $field['inside'] ?? null ) ? $field['inside'] : array() as $row ) {
				$inner = is_array( $row ) ? sanitize_key( (string) ( $row['key'] ?? '' ) ) : '';

				if ( '' === $inner || count( $inside ) >= 40 ) {
					continue;
				}

				$inside[] = array(
					'key'    => $inner,
					'sample' => wp_check_invalid_utf8( wp_strip_all_tags( (string) ( $row['sample'] ?? '' ) ) ),
				);
			}

			$rule = array();

			foreach ( is_array( $field['rule'] ?? null ) ? $field['rule'] : array() as $place ) {
				if ( is_array( $place ) && isset( $place[0], $place[1] ) && count( $rule ) < 10 ) {
					$rule[] = array(
						'source' => sanitize_key( (string) $place[0] ),
						'path'   => sanitize_text_field( (string) $place[1] ),
					);
				}
			}

			$out[] = array(
				'key'     => $key,
				'label'   => sanitize_text_field( (string) ( $field['label'] ?? $key ) ),
				'source'  => sanitize_key( (string) ( $field['source'] ?? '' ) ),
				'link'    => ! empty( $field['link'] ),
				'rule'    => $rule,
				// A key saved from before 2.1.8 that reads several source fields: the shop maps one of them.
				'merged'  => ! empty( $field['merged'] ),
				// A suggestion is one destination or a list of them (a picture list: main photo and gallery).
				'target'  => is_array( $field['target'] ?? null ) ? array_values( array_filter( array_map( static fn ( $item ): string => sanitize_key( (string) $item ), $field['target'] ) ) ) : sanitize_key( (string) ( $field['target'] ?? '' ) ),
				'sample'  => wp_check_invalid_utf8( wp_strip_all_tags( (string) ( $field['sample'] ?? '' ) ) ),
				'inside'  => $inside,
			);

			if ( isset( $field['recommended'] ) ) {
				$out[ count( $out ) - 1 ]['recommended'] = sanitize_key( (string) $field['recommended'] );
			}
		}

		if ( ! $ensure_sku ) {
			return $out;
		}

		foreach ( $out as $field ) {
			if ( 'sku' === $field['key'] ) {
				return $out;
			}
		}

		array_unshift(
			$out,
			array(
				'key'     => 'sku',
				'label'   => 'sku',
				'source'  => '',
				'link'    => false,
				'rule'    => array(),
				'target'  => 'sku',
				'sample'  => '',
				'inside'  => array(),
			)
		);

		return $out;
	}

	/**
	 * Sources the mapping groups fields by: id, name and file name.
	 *
	 * @param mixed $raw
	 * @return list<array{id: string, name: string, file: string}>
	 */
	private static function sources( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $source ) {
			if ( is_array( $source ) ) {
				$out[] = array(
					'id'   => sanitize_key( (string) ( $source['id'] ?? '' ) ),
					'name' => sanitize_text_field( (string) ( $source['name'] ?? '' ) ),
					'file' => sanitize_text_field( (string) ( $source['file'] ?? '' ) ),
					// Read again by the price schedule (2.1.8): a price field of another source follows the catalog.
					'prices' => ! empty( $source['prices'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array{categories: list<string>, woo: array<string, int>, brands_excluded: list<string>, fields: array<string, string>}|null
	 */
	private static function settings( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$woo = array();

		foreach ( is_array( $raw['woo'] ?? null ) ? $raw['woo'] : array() as $category => $term ) {
			$id = self::category_id( $category );

			if ( '' !== $id && (int) $term > 0 ) {
				$woo[ $id ] = (int) $term;
			}
		}

		$fields = array();

		foreach ( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array() as $key => $target ) {
			$key  = sanitize_key( (string) $key );
			$list = array();

			foreach ( is_array( $target ) ? $target : array( $target ) as $item ) {
				$item = sanitize_key( is_scalar( $item ) ? (string) $item : '' );

				// The removed "Zaliha" (2.1.7) is never offered back: the field shows as not mapped (stock.remap says why).
				if ( '' !== $item && 'stock' !== $item && ! in_array( $item, $list, true ) ) {
					$list[] = $item;
				}
			}

			$fields[ $key ] = count( $list ) > 1 ? $list : ( $list[0] ?? '' );
		}

		return array(
			'categories'      => array_values( array_filter( array_map( array( self::class, 'category_id' ), is_array( $raw['categories'] ?? null ) ? $raw['categories'] : array() ) ) ),
			'woo'             => $woo,
			'brands_excluded' => array_values( array_map( static fn ( $brand ): string => sanitize_text_field( (string) $brand ), array_filter( is_array( $raw['brands_excluded'] ?? null ) ? $raw['brands_excluded'] : array(), 'is_scalar' ) ) ),
			'fields'          => $fields,
			'variations'      => self::variations( $raw['variations'] ?? null ),
			'sku_apply'       => sanitize_key( (string) ( $raw['sku_apply'] ?? '' ) ),
			'confirm_sources' => ! empty( $raw['confirm_sources'] ),
			'stock_rules'     => is_array( $raw['stock_rules'] ?? null ) ? self::rules( $raw['stock_rules'] ) : null,
			// VAT of the prices (2.1.8), completed with the defaults; not sent keeps the saved ones.
			'price_options'   => is_array( $raw['price_options'] ?? null ) ? \ConnectByCode\Pricing\Price_Way::options( $raw['price_options'] ) : null,
			// Names of the attributes "Atribut proizvoda" makes (2.1.8); not sent keeps the saved ones.
			'attribute_names' => self::attribute_names( $raw['attribute_names'] ?? null ),
		);
	}

	/**
	 * Supplier field => attribute name, as the shop typed it; null when not sent.
	 *
	 * @param mixed $raw
	 * @return array<string, string>|null
	 */
	public static function attribute_names( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$out = array();

		foreach ( $raw as $key => $name ) {
			if ( is_scalar( $name ) && preg_match( '/^[A-Za-z0-9_.-]{1,64}$/', (string) $key ) ) {
				$out[ (string) $key ] = mb_substr( sanitize_text_field( (string) $name ), 0, 200 );
			}
		}

		return $out;
	}

	/**
	 * The stock rule editor's data (2.1.7): fields a rule may read, the recommendation, a recompute running.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{fields: list<array{key: string, label: string, source: string, sample: string}>, recommended: array<string, mixed>|null, recompute: array{paused: bool}|null}
	 */
	private static function stock( array $raw ): array {
		$fields = array();

		foreach ( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array() as $field ) {
			$key = is_array( $field ) ? sanitize_key( (string) ( $field['key'] ?? '' ) ) : '';

			if ( '' !== $key ) {
				$fields[] = array(
					'key'    => $key,
					'label'  => sanitize_text_field( (string) ( $field['label'] ?? $key ) ),
					'source' => sanitize_key( (string) ( $field['source'] ?? '' ) ),
					'sample' => wp_check_invalid_utf8( wp_strip_all_tags( (string) ( $field['sample'] ?? '' ) ) ),
				);
			}
		}

		return array(
			'fields'      => $fields,
			'recommended' => is_array( $raw['recommended'] ?? null ) ? self::rules( $raw['recommended'] ) : null,
			'remap'       => sanitize_key( (string) ( $raw['remap'] ?? '' ) ),
			// Saved stock fields both files have (2.1.8): the shop picks the source (catalog or price list).
			'sources'     => array_values( array_filter( array_map( static fn ( $key ): string => sanitize_key( (string) $key ), is_array( $raw['sources'] ?? null ) ? $raw['sources'] : array() ) ) ),
			'paused'      => ! empty( $raw['paused'] ),
			'recompute'   => is_array( $raw['recompute'] ?? null ) ? array( 'paused' => ! empty( $raw['recompute']['paused'] ) ) : null,
		);
	}

	/**
	 * Stock rules for the editor: groups of [field, operator, value] with a result, and the default.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{groups: list<array{result: string, when: list<array{field: string, op: string, value: string|list<string>}>}>, default: string}
	 */
	private static function rules( array $raw ): array {
		// Operators are a fixed list ("<" would not survive text sanitizing); values are data, escaped where shown.
		$ops    = array_merge( \ConnectByCode\Hub\Catalog\Stock_Rules::NUMBER_OPS, \ConnectByCode\Hub\Catalog\Stock_Rules::TEXT_OPS );
		$text   = static fn ( $value ): string => mb_substr( trim( wp_check_invalid_utf8( is_scalar( $value ) ? (string) $value : '' ) ), 0, 200 );
		$groups = array();

		foreach ( is_array( $raw['groups'] ?? null ) ? $raw['groups'] : array() as $group ) {
			$when = array();

			foreach ( is_array( $group['when'] ?? null ) ? $group['when'] : array() as $condition ) {
				$when[] = array(
					'field' => sanitize_key( (string) ( $condition['field'] ?? '' ) ),
					'op'    => in_array( $condition['op'] ?? '', $ops, true ) ? (string) $condition['op'] : '',
					'value' => is_array( $condition['value'] ?? null ) ? array_values( array_map( $text, $condition['value'] ) ) : $text( $condition['value'] ?? '' ),
				);
			}

			$groups[] = array(
				'result' => sanitize_key( (string) ( $group['result'] ?? '' ) ),
				'when'   => $when,
			);
		}

		return array(
			'groups'  => $groups,
			'default' => sanitize_key( (string) ( $raw['default'] ?? 'keep' ) ),
		);
	}

	/**
	 * @param mixed $raw
	 * @return array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>}
	 */
	public static function variations( $raw ): array {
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
			$out[ $key ] = sanitize_key( (string) ( $raw[ $key ] ?? '' ) );
		}

		foreach ( is_array( $raw['attributes'] ?? null ) ? $raw['attributes'] : array() as $name => $taxonomy ) {
			$name = sanitize_key( (string) $name );

			if ( '' === $name ) {
				continue;
			}

			$taxonomy = sanitize_key( (string) $taxonomy );
			$out['attributes'][ $name ] = preg_match( '/^pa_[a-z0-9_-]{1,32}$/', $taxonomy ) ? $taxonomy : '';
		}

		return $out;
	}
}
