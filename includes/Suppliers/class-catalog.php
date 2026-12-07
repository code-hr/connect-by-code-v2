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
		$partial = ! empty( $body['partial'] ) || ( $catalog['catalog']['refreshed_at'] < 1 && is_array( $body['categories'] ?? null ) && array() !== $body['categories'] );

		if ( $catalog['catalog']['refreshed_at'] > 0 || $partial ) {
			$custom = Custom::is( $supplier );

			$catalog += array(
				'categories' => self::categories( $body['categories'] ?? array() ),
				'brands'     => self::brands_list( $body['brands'] ?? array() ),
				'fields'      => self::fields( $body['fields'] ?? array(), ! $custom ),
				'available'   => self::available( $body['available'] ?? array() ),
				'suggestions' => self::suggestions( $body['suggestions'] ?? array() ),
				'gaps'        => self::gaps( $body['gaps'] ?? array() ),
				'discovery'   => 'ready' === ( $body['discovery'] ?? '' ) ? 'ready' : 'kept',
				'settings'    => self::settings( $body['settings'] ?? null ),
				'source'     => mb_substr( wp_check_invalid_utf8( (string) ( $body['source'] ?? '' ) ), 0, 42000 ),
			);

			$catalog['partial'] = $catalog['catalog']['refreshed_at'] < 1;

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
	 * Category tree for one source field. The hub reads the saved catalog and does not call the supplier.
	 *
	 * @return array{categories: list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int}>, products: int, cached: bool}|\WP_Error
	 */
	public static function field_tree( string $supplier, string $field ) {
		$body = Hub_Client::request( 'GET', self::path( $supplier, 'categories' ) . '?field=' . rawurlencode( $field ), null, 120 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return array(
			'categories' => self::categories( $body['tree'] ?? array() ),
			'products'   => max( 0, (int) ( $body['products'] ?? 0 ) ),
			'cached'     => ! empty( $body['cached'] ),
			'empty'      => ! empty( $body['empty'] ),
		);
	}

	/**
	 * Asks the server to download the catalog again.
	 *
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>|\WP_Error The new state.
	 */
	public static function refresh( string $supplier, array $body = array() ) {
		$result = Hub_Client::request( 'POST', self::path( $supplier, 'catalog' ), $body, 15 );

		return is_wp_error( $result ) ? $result : self::state( $result['catalog'] ?? array() );
	}

	/**
	 * Brands in the given categories, each with its counts per category.
	 *
	 * @param list<string> $categories
	 * @return list<array{0: string, 1: int, 2: int, 3: int, 4: list<array{0: string, 1: int, 2: int, 3: int}>}>|\WP_Error
	 */
	public static function brands( string $supplier, array $categories ) {
		$body = Hub_Client::request( 'POST', self::path( $supplier, 'brands' ), array( 'categories' => array_values( $categories ) ), 20 );

		return is_wp_error( $body ) ? $body : self::brands_list( $body['brands'] ?? array() );
	}

	/**
	 * @param array{categories: list<string>, woo: array<string, int>, fields: array<string, string>} $settings
	 * @return array{products: int, categories: int, catalog_categories: int, added: list<string>|null, removed: list<string>|null}|\WP_Error Products the choice covers. added and removed are null on a hub that does not send the difference.
	 */
	public static function save( string $supplier, array $settings ) {
		if ( ! \ConnectByCode\License\License::allows_extended_targets() ) {
			foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $target ) {
				foreach ( is_array( $target ) ? $target : array( $target ) as $one ) {
					$one = (string) $one;

					if ( str_starts_with( $one, 'acf_' ) || str_starts_with( $one, 'tax_' ) ) {
						return new \WP_Error( 'license', __( 'Prošireno mapiranje nije uključeno u licencu.', 'connect-by-code' ) );
					}
				}
			}
		}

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

	/**
	 * Supplier field path. Slashes and nested names stay intact.
	 */
	public static function field_key( $value ): string {
		$key = is_scalar( $value ) ? trim( (string) $value ) : '';

		return 1 === preg_match( '/^[A-Za-z0-9_@=\[\]\/.-]{1,180}$/', $key ) ? $key : '';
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
			'refresh'      => self::refresh_state( $raw['refresh'] ?? null ),
		);
	}

	/**
	 * The hub's proof that this refresh called the supplier. Absent on a hub that does not send it.
	 *
	 * @param mixed $raw
	 * @return array{token: string, status: string, fetched: bool}|null
	 */
	private static function refresh_state( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$token  = strtolower( (string) ( $raw['token'] ?? '' ) );
		$status = (string) ( $raw['status'] ?? '' );

		if ( 1 !== preg_match( '/^[a-f0-9]{8,32}$/', $token ) || ! in_array( $status, self::STATUSES, true ) ) {
			return null;
		}

		return array(
			'token'   => $token,
			'status'  => $status,
			'fetched' => ! empty( $raw['fetched'] ),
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
	 * @return list<array{key: string, label: string, target: string, sample: string}>
	 */
	/**
	 * @param mixed $raw
	 * @return list<array{key: string, label: string, sample: string, source: string, many: bool}>
	 */
	private static function available( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$path   = (string) ( $field['path'] ?? '' );
			$legacy = sanitize_key( (string) ( $field['legacy'] ?? '' ) );
			$id     = sanitize_key( (string) ( $field['id'] ?? '' ) );
			$key    = '' !== $id ? $id : ( 1 === preg_match( '/^[A-Za-z0-9_@=\[\]\/.-]{1,180}$/', $path ) ? $path : $legacy );

			if ( '' === $key ) {
				continue;
			}

			$values = array();

			foreach ( array_slice( is_array( $field['values'] ?? null ) ? $field['values'] : array(), 0, 16 ) as $value ) {
				$value = sanitize_text_field( (string) $value );

				if ( '' !== $value ) {
					$values[] = $value;
				}
			}

			$pending = ! empty( $field['pending'] );

			$out[] = array(
				'id'      => $key,
				'key'     => $key,
				'path'    => sanitize_text_field( $path ),
				'legacy'  => $legacy,
				'label'   => sanitize_text_field( (string) ( $field['label'] ?? $path ) ),
				'photo'   => ! empty( $field['photo'] ),
				'sample'  => $pending ? '' : mb_substr( wp_strip_all_tags( (string) ( $field['sample'] ?? '' ) ), 0, 80 ),
				'source'  => sanitize_text_field( (string) ( $field['source'] ?? '' ) ),
				'many'    => ! empty( $field['many'] ),
				'values'  => $pending ? array() : $values,
				'pending'  => $pending,
				'prepared' => ! empty( $field['prepared'] ),
				'role'     => sanitize_key( (string) ( $field['role'] ?? '' ) ),
				'choice'   => sanitize_text_field( (string) ( $field['choice'] ?? $field['label'] ?? $path ) ),
				'fit'      => array_values( array_filter( array_map( 'sanitize_key', is_array( $field['fit'] ?? null ) ? $field['fit'] : array() ) ) ),
				'note'    => sanitize_text_field( (string) ( $field['note'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return list<array{target: string, field: string, status: string}>
	 */
	/**
	 * @param mixed $raw
	 * @return list<array{target: string, text: string}>
	 */
	private static function gaps( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || count( $out ) >= 12 ) {
				continue;
			}

			$target = sanitize_key( (string) ( $row['target'] ?? '' ) );
			$text   = sanitize_text_field( (string) ( $row['text'] ?? '' ) );

			if ( '' === $target || '' === $text ) {
				continue;
			}

			$out[] = array(
				'target' => $target,
				'text'   => $text,
			);
		}

		return $out;
	}

	private static function suggestions( $raw ): array {
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$target = sanitize_key( (string) ( $row['target'] ?? '' ) );
			$field  = (string) ( $row['field'] ?? '' );

			if ( '' === $target || 1 !== preg_match( '/^[A-Za-z0-9_@=\[\]\/.-]{1,180}$/', $field ) ) {
				continue;
			}

			$out[] = array(
				'target' => $target,
				'field'  => $field,
				'status' => 'needs_confirmation' === ( $row['status'] ?? '' ) ? 'needs_confirmation' : 'matched',
			);
		}

		return $out;
	}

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

			$out[] = array(
				'key'    => $key,
				'label'  => sanitize_text_field( (string) ( $field['label'] ?? $key ) ),
				'target' => sanitize_key( (string) ( $field['target'] ?? '' ) ),
				'sample' => wp_check_invalid_utf8( wp_strip_all_tags( (string) ( $field['sample'] ?? '' ) ) ),
				'inside' => $inside,
			);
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
				'key'    => 'sku',
				'label'  => 'SKU',
				'target' => 'sku',
				'sample' => '',
				'inside' => array(),
			)
		);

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
			$key = self::field_key( $key );

			if ( '' === $key ) {
				continue;
			}

			$list = array();

			foreach ( is_array( $target ) ? $target : array( $target ) as $item ) {
				$item = sanitize_key( is_scalar( $item ) ? (string) $item : '' );

				if ( '' !== $item && ! in_array( $item, $list, true ) ) {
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
