<?php
/**
 * Optional source files of a connection that did not come with its last catalog refresh (e.g. ALSO's
 * CNET files on sFTP), and the sources that were therefore not read whole (2.1.4). Every field of such a
 * source is unknown, also when the stored value is empty: the shop keeps the photos and texts it has. A
 * source read whole says "none" with an empty or missing value, as in V1. The shop sees which files and
 * why, in the log once per change and on the supplier's page while it lasts.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Custom_Sources;

defined( 'ABSPATH' ) || exit;

final class Gaps {

	private const OPTION = 'cbc_source_gaps';

	/** Connection => sources (ids as in the adapter's sources()) not read whole in the last refresh. */
	private const UNREAD = 'cbc_source_unread';

	/** Source names for the shop, where the adapter's own name is not at hand. */
	private const SOURCE_NAMES = array(
		'katalog' => 'Katalog',
		'cjenik'  => 'Cijene i zalihe',
		'zaliha'  => 'Zaliha',
		'cnet'    => 'CNET',
	);

	/** Reasons a file did not come, as the shop reads them. */
	private const REASONS = array(
		'missing' => 'nema je na poslužitelju',
		'denied'  => 'pristup je odbijen',
		'unknown' => 'nije preuzeta',
	);

	/**
	 * The files missing after this refresh (remote name => reason); logs only when the set changed.
	 *
	 * @param array<string, string> $gaps
	 */
	public static function note( int $connection, array $gaps ): void {
		ksort( $gaps );

		$all    = get_option( self::OPTION, array() );
		$all    = is_array( $all ) ? $all : array();
		$before = is_array( $all[ $connection ] ?? null ) ? $all[ $connection ] : array();

		if ( $before === $gaps ) {
			return;
		}

		if ( array() === $gaps ) {
			unset( $all[ $connection ] );
		} else {
			$all[ $connection ] = $gaps;
		}

		update_option( self::OPTION, $all, false );

		if ( array() !== $gaps ) {
			Events::add( $connection, 'connection.partial', self::message( $gaps ), 'files_missing' );
		}
	}

	/**
	 * Missing files of the supplier's connection.
	 *
	 * @return array<string, string>
	 */
	public static function of( string $supplier ): array {
		$connection = (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
		$all        = get_option( self::OPTION, array() );

		return $connection > 0 && is_array( $all ) && is_array( $all[ $connection ] ?? null ) ? $all[ $connection ] : array();
	}

	/**
	 * @param array<string, string> $gaps
	 */
	public static function message( array $gaps ): string {
		$files = array();

		foreach ( $gaps as $file => $reason ) {
			$files[] = sprintf( '%s (%s)', $file, self::REASONS[ $reason ] ?? self::REASONS['unknown'] );
		}

		return sprintf(
			/* translators: %s: file names with reasons */
			__( 'Nisu dostupne datoteke dobavljača: %s. Fotografije, opisi i ostali podaci iz njih ostaju u trgovini kakvi jesu dok datoteke ne stignu; katalog, cijene i zalihe rade.', 'connect-by-code' ),
			implode( ', ', $files )
		);
	}

	/**
	 * The sources this catalog refresh could not read whole; logs only when the set changed.
	 *
	 * @param list<string> $sources
	 */
	public static function unread( int $connection, array $sources, string $why = '' ): void {
		$sources = array_values( array_unique( array_filter( array_map( 'strval', $sources ) ) ) );
		sort( $sources );

		$all    = get_option( self::UNREAD, array() );
		$all    = is_array( $all ) ? $all : array();
		$before = is_array( $all[ $connection ] ?? null ) ? $all[ $connection ] : array();

		if ( $before === $sources ) {
			return;
		}

		if ( array() === $sources ) {
			unset( $all[ $connection ] );
		} else {
			$all[ $connection ] = $sources;
		}

		update_option( self::UNREAD, $all, false );

		// A source read whole again: what a product made meanwhile took as unknown (a gallery, a description)
		// is known now, also where the stored content is the same. The shop's own products go out once more
		// (others are offered as new on every run anyway); the shop saves only those whose mapped values
		// changed, and a pause, a lock or "prices only" keep applying there (2.1.7).
		if ( array() !== array_diff( $before, $sources ) ) {
			Db::run(
				'UPDATE {catalog_products} AS p JOIN {connection_held} AS h ON h.connection_id = p.connection_id AND h.sku = p.sku
				SET p.content_changed_at = UTC_TIMESTAMP() WHERE p.connection_id = ? AND p.active = 1',
				array( $connection )
			);
		}

		if ( array() !== $sources && '' !== $why ) {
			Events::add( $connection, 'connection.partial', $why, 'source_unread' );
		}
	}

	/**
	 * @return list<string> Sources of the connection not read whole in its last catalog refresh.
	 */
	public static function unread_of( int $connection ): array {
		$all = get_option( self::UNREAD, array() );

		return is_array( $all ) && is_array( $all[ $connection ] ?? null ) ? array_values( $all[ $connection ] ) : array();
	}

	/**
	 * The shop's message for an unread source other than a missing file (that one has message()), or ''.
	 */
	public static function unread_message( string $supplier ): string {
		$connection = (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
		$sources    = array_diff( self::unread_of( $connection ), array( 'cnet', 'zaliha' ) );

		if ( $connection < 1 || array() === $sources ) {
			return '';
		}

		$names = array();
		$row   = Connections::by_id( $connection );

		// An own supplier's sources have the names the shop gave them (2.1.8).
		if ( null !== $row && Custom::is( $supplier ) ) {
			$names = array_column( Custom_Sources::of( Connections::credentials( $row ) ), 'name', 'id' );
		}

		return self::source_message( $sources, $names );
	}

	/**
	 * @param list<string>          $sources
	 * @param array<string, string> $names The shop's names of the sources, where it gave them.
	 */
	public static function source_message( array $sources, array $names = array() ): string {
		$names = array_map( static fn ( string $source ): string => (string) ( $names[ $source ] ?? self::SOURCE_NAMES[ $source ] ?? $source ), $sources );

		return sprintf(
			/* translators: %s: source names */
			__( 'Izvor dobavljača nije pročitan u cijelosti: %s. Fotografije, opisi i ostali podaci iz njega ostaju u trgovini kakvi jesu dok se ne pročita; ostali podaci rade.', 'connect-by-code' ),
			implode( ', ', $names )
		);
	}

	/**
	 * The sources a mapped field comes from: the adapter's own places for its prepared fields, else where
	 * the registry saw the field, else the catalog (a refresh that cannot read the catalog fails whole).
	 *
	 * @param array<string, list<array{0: string, 1: string}>> $origins
	 * @return list<string>
	 */
	public static function sources_of( int $connection, string $key, array $origins ): array {
		if ( is_array( $origins[ $key ] ?? null ) && array() !== $origins[ $key ] ) {
			return array_values( array_unique( array_map( static fn ( array $place ): string => (string) $place[0], $origins[ $key ] ) ) );
		}

		$source = (string) Db::value( 'SELECT source FROM {catalog_fields} WHERE connection_id = ? AND field_key = ?', array( $connection, $key ) );

		return array( '' !== $source ? $source : 'katalog' );
	}
}
