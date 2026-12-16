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

	private const RHYTHM = 'cbc_supplier_rhythm';

	private const WARM = 'cbc_supplier_rhythm_warm';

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

		$schedule = self::clean( $body['schedule'] ?? array() );

		self::remember( $supplier, $schedule['catalog_every'], $schedule['offers_every'] );

		return array(
			'connection' => sanitize_key( (string) ( $body['connection']['status'] ?? '' ) ),
			'catalog'    => sanitize_key( (string) ( $body['catalog']['status'] ?? '' ) ),
		) + $schedule;
	}

	/**
	 * @return array{catalog_every: int, offers_every: int, catalog_at: int, offers_at: int, next_catalog: int, next_offers: int, resume_catalog: int, resume_offers: int, waits: string}|\WP_Error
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

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$schedule = self::clean( $body['schedule'] ?? array() );

		self::remember( $supplier, $schedule['catalog_every'], $schedule['offers_every'] );

		return $schedule;
	}

	/**
	 * @param mixed $raw
	 * @return array{catalog_every: int, offers_every: int, catalog_at: int, offers_at: int, next_catalog: int, next_offers: int, resume_catalog: int, resume_offers: int, waits: string}
	 */
	private static function clean( $raw ): array {
		$raw     = is_array( $raw ) ? $raw : array();
		$catalog = (int) ( $raw['catalog_every'] ?? 0 );
		$offers  = (int) ( $raw['offers_every'] ?? 0 );
		$out     = array(
			'catalog_every' => in_array( $catalog, Settings::CATALOG_EVERY, true ) ? $catalog : Settings::get()['catalog_every'],
			'offers_every'  => in_array( $offers, Settings::OFFERS_EVERY, true ) ? $offers : Settings::get()['offers_every'],
		);

		foreach ( array( 'catalog_at', 'offers_at', 'next_catalog', 'next_offers', 'resume_catalog', 'resume_offers' ) as $key ) {
			$out[ $key ] = max( 0, (int) ( $raw[ $key ] ?? 0 ) );
		}

		$out['waits'] = sanitize_key( (string) ( $raw['waits'] ?? '' ) );

		return $out;
	}

	/**
	 * Keeps the chosen rhythm in the shop, so lists can show it without asking the server again.
	 */
	public static function remember( string $supplier, int $catalog, int $offers ): void {
		$all              = get_option( self::RHYTHM, array() );
		$all              = is_array( $all ) ? $all : array();
		$all[ $supplier ] = array(
			'catalog' => $catalog,
			'offers'  => $offers,
		);

		update_option( self::RHYTHM, $all, false );
	}

	/**
	 * Refreshes stored rhythms from the server, at most once every ten minutes.
	 *
	 * @param list<string> $ids
	 */
	public static function warm( array $ids ): void {
		if ( array() === $ids || false !== get_transient( self::WARM ) ) {
			return;
		}

		set_transient( self::WARM, 1, 10 * MINUTE_IN_SECONDS );

		foreach ( $ids as $id ) {
			self::get( $id );
		}
	}

	/**
	 * E.g. Katalog 2× dnevno, cijene i zalihe svaki sat.
	 */
	public static function rhythm( string $supplier ): string {
		$parts = self::parts( $supplier );

		return sprintf(
			/* translators: 1: catalog rhythm, 2: price and stock rhythm */
			__( 'Katalog %1$s, cijene i zalihe %2$s', 'connect-by-code' ),
			$parts['catalog'],
			mb_strtolower( $parts['offers'] )
		);
	}

	/**
	 * Two lines for the suppliers table.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function lines( string $supplier ): array {
		$parts = self::parts( $supplier );

		return array(
			sprintf(
				/* translators: %s: catalog rhythm */
				__( 'Katalog %s', 'connect-by-code' ),
				$parts['catalog']
			),
			sprintf(
				/* translators: %s: price and stock rhythm */
				__( 'Cijene i zalihe %s', 'connect-by-code' ),
				mb_strtolower( $parts['offers'] )
			),
		);
	}

	/**
	 * @return array{catalog: string, offers: string}
	 */
	public static function parts( string $supplier ): array {
		$all     = get_option( self::RHYTHM, array() );
		$row     = is_array( $all ) && is_array( $all[ $supplier ] ?? null ) ? $all[ $supplier ] : array();
		$catalog = Settings::catalog_intervals();
		$offers  = Settings::offer_intervals();
		$every   = Settings::get();

		return array(
			'catalog' => $catalog[ (int) ( $row['catalog'] ?? 0 ) ] ?? $catalog[ $every['catalog_every'] ],
			'offers'  => $offers[ (int) ( $row['offers'] ?? 0 ) ] ?? $offers[ $every['offers_every'] ],
		);
	}

	private static function path( string $supplier ): string {
		return '/v1/connections/' . rawurlencode( $supplier );
	}
}
