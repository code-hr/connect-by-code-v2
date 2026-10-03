<?php
/**
 * How often the server refreshes a supplier's catalog, and its prices and stock, for this shop.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class Schedule {

	/**
	 * The schedule with the connection and catalog state it depends on.
	 *
	 * @return array{connection: string, catalog: string, catalog_every: int, offers_every: int, catalog_at: int, offers_at: int, next_catalog: int, next_offers: int}|\WP_Error
	 */
	public static function get( string $supplier ) {
		$body = Hub_Client::request( 'GET', self::path( $supplier ), null, 10 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		return array(
			'connection' => sanitize_key( (string) ( $body['connection']['status'] ?? '' ) ),
			'catalog'    => sanitize_key( (string) ( $body['catalog']['status'] ?? '' ) ),
		) + self::clean( $body['schedule'] ?? array() );
	}

	/**
	 * @return array{catalog_every: int, offers_every: int, catalog_at: int, offers_at: int, next_catalog: int, next_offers: int}|\WP_Error
	 */
	public static function save( string $supplier, int $catalog_every, int $offers_every ) {
		$body = Hub_Client::request(
			'POST',
			self::path( $supplier ) . '/schedule',
			array(
				'catalog_every' => $catalog_every,
				'offers_every'  => $offers_every,
			),
			10
		);

		return is_wp_error( $body ) ? $body : self::clean( $body['schedule'] ?? array() );
	}

	/**
	 * @param mixed $raw
	 * @return array{catalog_every: int, offers_every: int, catalog_at: int, offers_at: int, next_catalog: int, next_offers: int}
	 */
	private static function clean( $raw ): array {
		$raw     = is_array( $raw ) ? $raw : array();
		$catalog = (int) ( $raw['catalog_every'] ?? 0 );
		$offers  = (int) ( $raw['offers_every'] ?? 0 );
		$out     = array(
			'catalog_every' => in_array( $catalog, Settings::CATALOG_EVERY, true ) ? $catalog : Settings::get()['catalog_every'],
			'offers_every'  => in_array( $offers, Settings::OFFERS_EVERY, true ) ? $offers : Settings::get()['offers_every'],
		);

		foreach ( array( 'catalog_at', 'offers_at', 'next_catalog', 'next_offers' ) as $key ) {
			$out[ $key ] = max( 0, (int) ( $raw[ $key ] ?? 0 ) );
		}

		return $out;
	}

	private static function path( string $supplier ): string {
		return '/v1/connections/' . rawurlencode( $supplier );
	}
}
