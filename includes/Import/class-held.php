<?php
/**
 * Tells the server which supplier SKUs this shop keeps, and which intake rules
 * decide a new product. A server that does not know the list stays on the wide feed.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Held {

	private const CACHE = 'cbc_hub_held';

	private const PAGE = 500;

	/** @var bool|null Null until this request has asked the server. */
	private static $open = null;

	/** @var array<string, array<string, true>> */
	private static $keep = array();

	/** @var array<string, array<string, true>> */
	private static $drop = array();

	private static $armed = false;

	/**
	 * The hub can store held SKUs. Also sends the current intake rules.
	 * A hub count of zero means the list was never sent, or it was wiped, so the next seed starts over.
	 */
	public static function enabled( string $supplier ): bool {
		$body = Hub_Client::request( 'GET', self::path( $supplier, 'held' ), null, 15 );

		if ( is_wp_error( $body ) ) {
			if ( 'not_found' === $body->get_error_code() ) {
				self::wide();
			}

			return false;
		}

		self::narrow();

		$posted = Hub_Client::request( 'POST', self::path( $supplier, 'intake' ), Settings::intake(), 15 );

		if ( is_wp_error( $posted ) ) {
			return false;
		}

		if ( (int) ( $body['count'] ?? 0 ) < 1 ) {
			self::reset( $supplier );
		}

		return true;
	}

	/**
	 * The shop has already sent its SKUs for this supplier.
	 */
	public static function seeded( string $supplier ): bool {
		return '1' === (string) get_option( self::done( $supplier ), '' );
	}

	/**
	 * Sends the next pages of shop SKUs until the budget runs out.
	 *
	 * @return int|\WP_Error 1 when the list is complete, 0 when another step should continue.
	 */
	public static function seed( string $supplier, float $deadline ) {
		$supplier = sanitize_key( $supplier );

		if ( self::seeded( $supplier ) ) {
			return 1;
		}

		$cursor = (string) get_option( self::cursor( $supplier ), '' );

		while ( microtime( true ) < $deadline ) {
			$skus = self::local_page( $supplier, $cursor );

			if ( array() === $skus ) {
				update_option( self::done( $supplier ), '1', false );
				delete_option( self::cursor( $supplier ) );

				return 1;
			}

			$sent = self::send( $supplier, $skus, array() );

			if ( is_wp_error( $sent ) ) {
				return $sent;
			}

			$cursor = (string) end( $skus );
			update_option( self::cursor( $supplier ), $cursor, false );
		}

		return 0;
	}

	/**
	 * Products already in the shop count as seen by this full import, so the closing sweep
	 * leaves them. The narrow feed does not list them again.
	 */
	public static function cover( string $supplier, string $run ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET run = %s WHERE supplier = %s', $run, sanitize_key( $supplier ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * A product the shop just linked. Flushed once, at the end of the request.
	 */
	public static function keep( string $supplier, string $sku ): void {
		self::note( $supplier, $sku, true );
	}

	/**
	 * A product the shop just unlinked.
	 */
	public static function drop( string $supplier, string $sku ): void {
		self::note( $supplier, $sku, false );
	}

	/**
	 * Intake rules for every saved supplier, so the next price file follows the settings page.
	 */
	public static function announce(): void {
		if ( ! License::is_active() ) {
			return;
		}

		foreach ( array_keys( Sources::all() ) as $supplier ) {
			self::publish( (string) $supplier );
		}
	}

	/**
	 * Drops the seed cursor when the supplier itself is removed.
	 */
	public static function forget( string $supplier ): void {
		self::reset( $supplier );
	}

	public static function flush(): void {
		$suppliers = array_unique( array_merge( array_keys( self::$keep ), array_keys( self::$drop ) ) );

		foreach ( $suppliers as $supplier ) {
			if ( ! self::open( (string) $supplier ) ) {
				continue;
			}

			$add    = array_keys( self::$keep[ $supplier ] ?? array() );
			$remove = array_keys( self::$drop[ $supplier ] ?? array() );

			foreach ( array_chunk( $add, self::PAGE ) as $chunk ) {
				self::send( (string) $supplier, $chunk, array() );
			}

			foreach ( array_chunk( $remove, self::PAGE ) as $chunk ) {
				self::send( (string) $supplier, array(), $chunk );
			}
		}

		self::$keep = array();
		self::$drop = array();
	}

	private static function publish( string $supplier ): void {
		if ( ! self::open( $supplier ) ) {
			return;
		}

		Hub_Client::request( 'POST', self::path( $supplier, 'intake' ), Settings::intake(), 15 );
	}

	private static function note( string $supplier, string $sku, bool $keep ): void {
		$supplier = sanitize_key( $supplier );

		if ( '' === $supplier || '' === $sku || ! self::open( $supplier ) ) {
			return;
		}

		if ( $keep ) {
			self::$keep[ $supplier ][ $sku ] = true;
			unset( self::$drop[ $supplier ][ $sku ] );
		} else {
			self::$drop[ $supplier ][ $sku ] = true;
			unset( self::$keep[ $supplier ][ $sku ] );
		}

		if ( self::$armed ) {
			return;
		}

		self::$armed = true;
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	private static function open( string $supplier ): bool {
		if ( true === self::$open ) {
			return true;
		}

		if ( false === self::$open ) {
			return false;
		}

		$cached = get_transient( self::CACHE );

		if ( 'wide' === $cached ) {
			self::$open = false;

			return false;
		}

		if ( 'narrow' === $cached ) {
			self::$open = true;

			return true;
		}

		$body = Hub_Client::request( 'GET', self::path( $supplier, 'held' ), null, 15 );

		if ( is_wp_error( $body ) ) {
			if ( 'not_found' === $body->get_error_code() ) {
				self::wide();
			}

			return false;
		}

		self::narrow();

		return true;
	}

	/**
	 * @param list<string> $add
	 * @param list<string> $remove
	 * @return true|\WP_Error
	 */
	private static function send( string $supplier, array $add, array $remove ) {
		$body = Hub_Client::request(
			'POST',
			self::path( $supplier, 'held' ),
			array(
				'add'    => array_values( $add ),
				'remove' => array_values( $remove ),
			),
			30
		);

		if ( is_wp_error( $body ) ) {
			if ( 'not_found' === $body->get_error_code() ) {
				self::wide();
			}

			return $body;
		}

		return true;
	}

	/**
	 * @return list<string>
	 */
	private static function local_page( string $supplier, string $after ): array {
		global $wpdb;

		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT sku FROM ' . Schema::products() . ' WHERE supplier = %s AND sku > %s ORDER BY sku LIMIT %d', $supplier, $after, self::PAGE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.

		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	private static function wide(): void {
		self::$open = false;
		set_transient( self::CACHE, 'wide', 2 * MINUTE_IN_SECONDS );
	}

	private static function narrow(): void {
		self::$open = true;
		set_transient( self::CACHE, 'narrow', 10 * MINUTE_IN_SECONDS );
	}

	private static function reset( string $supplier ): void {
		delete_option( self::done( $supplier ) );
		delete_option( self::cursor( $supplier ) );
	}

	private static function done( string $supplier ): string {
		return 'cbc_held_done_' . sanitize_key( $supplier );
	}

	private static function cursor( string $supplier ): string {
		return 'cbc_held_cursor_' . sanitize_key( $supplier );
	}

	private static function path( string $supplier, string $part ): string {
		return '/v1/connections/' . rawurlencode( sanitize_key( $supplier ) ) . '/' . $part;
	}
}
