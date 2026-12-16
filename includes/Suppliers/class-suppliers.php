<?php
/**
 * Supplier cards and credential fields, as the server describes them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Hub\Hub_Client;

defined( 'ABSPATH' ) || exit;

class Suppliers {

	private const CACHE = 'cbc_hub_suppliers';

	private const FIELD_TYPES = array( 'text', 'url', 'number', 'password', 'file', 'choice', 'note' );

	/**
	 * Cached for 10 minutes.
	 *
	 * @return list<array<string, mixed>>|\WP_Error
	 */
	public static function all() {
		$cached = get_transient( self::CACHE );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$body = Hub_Client::request( 'GET', '/v1/suppliers', null, 10 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$list = array();

		foreach ( (array) ( $body['suppliers'] ?? array() ) as $raw ) {
			$supplier = is_array( $raw ) ? self::clean( $raw ) : null;

			if ( null !== $supplier ) {
				$list[] = $supplier;
			}
		}

		set_transient( self::CACHE, $list, 10 * MINUTE_IN_SECONDS );

		return $list;
	}

	/**
	 * A supplier that can be connected now.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function ready( string $id ): ?array {
		$list = self::all();

		if ( is_wp_error( $list ) ) {
			return null;
		}

		foreach ( $list as $supplier ) {
			if ( $id === $supplier['id'] && $supplier['ready'] ) {
				return $supplier;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>|null
	 */
	private static function clean( array $raw ): ?array {
		$id = sanitize_key( (string) ( $raw['id'] ?? '' ) );

		if ( '' === $id ) {
			return null;
		}

		$fields = array();

		foreach ( (array) ( $raw['fields'] ?? array() ) as $field ) {
			$field = is_array( $field ) ? self::clean_field( $field ) : null;

			if ( null !== $field ) {
				$fields[] = $field;
			}
		}

		return array(
			'id'         => $id,
			'label'      => sanitize_text_field( (string) ( $raw['label'] ?? $id ) ),
			'logo'       => sanitize_file_name( (string) ( $raw['logo'] ?? '' ) ),
			'connection' => sanitize_text_field( (string) ( $raw['connection'] ?? '' ) ),
			'ready'      => ! empty( $raw['ready'] ),
			'features'   => self::clean_features( $raw['features'] ?? array() ),
			'steps'      => array_values( array_filter( array_map( 'sanitize_text_field', array_filter( (array) ( $raw['steps'] ?? array() ), 'is_string' ) ) ) ),
			'fields'     => $fields,
		);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>|null
	 */
	private static function clean_field( array $raw ): ?array {
		$name = sanitize_key( (string) ( $raw['name'] ?? '' ) );
		$type = (string) ( $raw['type'] ?? 'text' );

		if ( '' === $name || ! in_array( $type, self::FIELD_TYPES, true ) ) {
			return null;
		}

		$options = array();

		foreach ( (array) ( $raw['options'] ?? array() ) as $key => $option ) {
			$key = sanitize_key( (string) $key );

			if ( '' === $key || ! is_array( $option ) ) {
				continue;
			}

			$options[ $key ] = array(
				'label'    => sanitize_text_field( (string) ( $option['label'] ?? $key ) ),
				'type'     => sanitize_text_field( (string) ( $option['type'] ?? '' ) ),
				'icon'     => sanitize_html_class( (string) ( $option['icon'] ?? '' ) ),
				'features' => self::clean_features( $option['features'] ?? array() ),
			);
		}

		return array(
			'name'        => $name,
			'type'        => $type,
			'label'       => sanitize_text_field( (string) ( $raw['label'] ?? $name ) ),
			'description' => sanitize_text_field( (string) ( $raw['description'] ?? '' ) ),
			'default'     => sanitize_text_field( (string) ( $raw['default'] ?? '' ) ),
			'accept'      => sanitize_text_field( (string) ( $raw['accept'] ?? '' ) ),
			'show_when'   => sanitize_key( (string) ( $raw['show_when'] ?? '' ) ),
			'required'    => ! empty( $raw['required'] ),
			'options'     => $options,
		);
	}

	/**
	 * @param mixed $raw
	 * @return list<array{icon: string, text: string}>
	 */
	private static function clean_features( $raw ): array {
		$features = array();

		foreach ( (array) $raw as $feature ) {
			if ( ! is_array( $feature ) ) {
				continue;
			}

			$features[] = array(
				'icon' => sanitize_html_class( (string) ( $feature['icon'] ?? 'dashicons-yes' ) ),
				'text' => sanitize_text_field( (string) ( $feature['text'] ?? '' ) ),
			);
		}

		return $features;
	}
}
