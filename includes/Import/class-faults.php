<?php
/**
 * Sources that failed, and what of the supplier depends on them, from the mapping and the links
 * alone (never a source's name, format, transport or supplier):
 *
 *   identity    the main source, the sources of require_sources and the other catalog sources:
 *               they decide which products there are (Profile::creatable(), the listed run)
 *   own data    the fields a source maps (a linked source: what it gives, Resolver::fields())
 *   through it  the sources linked to it, at any depth: they keep their last valid records
 *
 * A failed read changes nothing (Staging undo set), so every source always has its last valid
 * rows. While an identity source fails the supplier is held (held()): no product is created,
 * nothing leaves the catalog, no orphan sweep; existing links still take the other sources'
 * prices, stock and content. One alert (blocked) says it all, until every source works again.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Faults {

	/** @return string[] Ids of the sources that decide which products there are. */
	public static function identity( Profile $profile ): array {
		return array_values( array_unique( array_merge( array( Profile::main( $profile->sources ) ), $profile->require_sources, $profile->catalog_sources() ) ) );
	}

	/** @return array<string, array> The state of the supplier's sources whose last read failed, by id. */
	public static function failed( Profile $profile ): array {
		$state = Profiles::state( $profile->id )['sources'];

		return array_intersect_key( array_filter( $state, static fn( $s ) => ! empty( $s['blocked'] ) ), array_column( $profile->sources, null, 'id' ) );
	}

	/** @return string[] Identity sources that failed: nothing is created or leaves the catalog while there is one. */
	public static function held( Profile $profile ): array {
		return array_values( array_intersect( self::identity( $profile ), array_keys( self::failed( $profile ) ) ) );
	}

	/**
	 * What a failed source leaves without new values: the names of the fields it maps (a tree: its
	 * paths) and of the sources linked to it, at any depth.
	 *
	 * @return array{0: string[], 1: string[]} Field names; names of the sources found through it.
	 */
	public static function affected( Profile $profile, string $id ): array {
		$by      = array_column( $profile->sources, null, 'id' );
		$source  = $by[ $id ];
		$fields  = array_unique( array_map( static fn( $f ) => Profile::base( (string) $f ), $source['link'] ? Resolver::fields( $source ) : array_diff( array_keys( Profile::own( $source ) ), array( 'sku' ) ) ) );
		$targets = Profile::targets( true );
		$names   = array_values( array_unique( array_map( static fn( $f ) => (string) ( $targets[ $f ]['label'] ?? $f ), array_filter( $fields, static fn( $f ) => ! Targets::is( (string) $f ) || isset( $targets[ $f ] ) ) ) ) );
		$through = array();

		if ( ! $names && $source['tree'] ) {
			$names[] = __( 'putanje kategorija (stablo)', 'connect-by-code' );
		}

		foreach ( $profile->sources as $other ) {
			for ( $up = $other, $depth = 0; $up['link'] && $depth <= Profile::MAX_DEPTH; $up = $by[ $up['link']['source'] ], ++$depth ) {
				if ( $up['link']['source'] === $id ) {
					$through[] = Progress::label( $other );
					break;
				}
			}
		}

		return array( $names, $through );
	}

	/** The source's state in a few words (tab Povezivanje), or '' when its last read was valid. */
	public static function short( Profile $profile, string $id ): string {
		$own = self::failed( $profile )[ $id ] ?? null;

		if ( ! $own ) {
			return '';
		}

		return empty( $own['good_count'] )
			/* translators: %s: since when */
			? sprintf( __( 'Nedostupan od %s; još nema valjanih podataka.', 'connect-by-code' ), Format::when( (int) $own['failed'] ) )
			/* translators: 1: since when, 2: when the kept data was downloaded */
			: sprintf( __( 'Nedostupan od %1$s; koriste se posljednji valjani podaci (%2$s).', 'connect-by-code' ), Format::when( (int) $own['failed'] ), Format::when( (int) ( $own['fetched'] ?? 0 ) ) );
	}

	/**
	 * The one detailed alert of the supplier's failed sources (blocked): each with its reason, what
	 * is not refreshed and since when the last valid data is; cleared when every source works.
	 */
	public static function alert( Profile $profile ): void {
		$failed = self::failed( $profile );

		if ( ! $failed ) {
			Alerts::clear( $profile->id, 'blocked' );

			return;
		}

		$by    = array_column( $profile->sources, null, 'id' );
		$parts = array();

		foreach ( $failed as $id => $own ) {
			[ $names, $through ] = self::affected( $profile, $id );

			/* translators: 1: source, 2: since when, 3: reason */
			$text = sprintf( __( 'Izvor „%1$s” nije dostupan od %2$s (%3$s).', 'connect-by-code' ), Progress::label( $by[ $id ] ), Format::when( (int) ( $own['failed'] ?? 0 ) ), rtrim( (string) ( $own['error'] ?? $own['blocked'] ), '.' ) );

			if ( $names ) {
				/* translators: %s: field names */
				$text .= ' ' . sprintf( __( 'Nisu osvježeni: %s.', 'connect-by-code' ), implode( ', ', $names ) );
			}

			$text .= ' ' . ( empty( $own['good_count'] )
				? __( 'Izvor još nema valjanih podataka, pa se njegove vrijednosti ne upisuju.', 'connect-by-code' )
				/* translators: %s: when the kept data was downloaded */
				: sprintf( __( 'Zadržani su posljednji valjani podaci (%s); postojeće vrijednosti se ne brišu.', 'connect-by-code' ), Format::when( (int) ( $own['fetched'] ?? 0 ) ) ) );

			if ( $through ) {
				/* translators: %s: names of sources */
				$text .= ' ' . sprintf( __( 'Povezani izvori (%s) koriste njegove posljednje valjane zapise.', 'connect-by-code' ), implode( ', ', $through ) );
			}

			$parts[] = $text;
		}

		if ( self::held( $profile ) ) {
			$parts[] = __( 'Dok izvor koji određuje proizvode nije dostupan, ne stvaraju se novi proizvodi i ništa se ne uklanja iz kataloga; postojeći povezani proizvodi i dalje dobivaju cijene, zalihe i sadržaj iz ostalih izvora.', 'connect-by-code' );
		}

		$next = array_filter( array_map( static fn( $kind ) => array_intersect( array_keys( $failed ), array_column( Scheduler::sources( $profile, $kind ), 'id' ) ) ? Scheduler::pending( $profile->id, $kind ) : 0, Scheduler::KINDS ) );

		/* translators: %s: when the next attempt is */
		$parts[] = __( 'Ostali izvori obrađuju se normalno.', 'connect-by-code' ) . ( $next ? ' ' . sprintf( __( 'Sljedeći pokušaj: %s.', 'connect-by-code' ), Format::when( (int) min( $next ) ) ) : '' );

		Alerts::set( $profile->id, 'blocked', implode( ' ', $parts ) );
	}
}
