<?php
/**
 * The tab Povezivanje in units a shop understands (rule 2n): for a template, each of its sources
 * outside a group (the catalog, the prices and stock) and each of its groups of sources (optional
 * ones too, also one the saved profile does not have yet: the template declares it); for an own
 * supplier, and for sources added to a template, the sources by their connection (one server and
 * one login). Units that share access data (a certificate, a login) are one unit "Pristupni podaci"
 * whose fields are asked once, each of its parts keeping its own status. A group's known files the
 * profile already has as sources of its own (same transport, server, path, ZIP file and link:
 * adopted()) are shown in that group, their logins each on its own, and never added again; turning
 * the group on adds only the files it lacks. Each status comes from the state of the sources
 * (failed, fetched), never from their configuration alone.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Faults;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Units of a supplier's connection.
 */
final class Connection {

	/** States from the worst. */
	private const STATES = array( 'error', 'warn', 'wait', 'ok', 'off' );

	/**
	 * @return array[] key, name, text, ids (its sources), sections (title, ids, files: id and label,
	 *                 vars: Supplier_Page::variables() rows), add (a group's own sources: group,
	 *                 toggle, on, fixed, names, vars; or null), parts (name, state, status of each
	 *                 unit sharing the access data), state (ok, wait, warn, error, off), status.
	 */
	public static function units( Profile $profile ): array {
		$data    = Profiles::all()[ $profile->id ];
		$tpl     = (array) Supplier_Page::template( $profile->id );
		$known   = array_column( array_map( static fn( $s ) => array( (string) $s['id'], (string) ( $s['group'] ?? '' ) ), (array) ( $tpl['sources'] ?? array() ) ), 1, 0 );
		$groups  = (array) ( $data['groups'] ?? array() ) + (array) ( $tpl['groups'] ?? array() );
		$adopted = self::adopted( $profile, $data );
		$units   = array();
		$rest    = array();

		foreach ( $profile->sources as $source ) {
			if ( isset( $groups[ $source['group'] ] ) || in_array( $source['id'], $adopted, true ) ) {
				continue;
			}

			if ( '' === ( $known[ $source['id'] ] ?? null ) ) {
				$catalog = 'catalog' === $source['role'];
				$units[] = self::unit(
					$profile,
					'src-' . $source['id'],
					$catalog ? __( 'Katalog proizvoda', 'connect-by-code' ) : __( 'Cijene i zalihe', 'connect-by-code' ),
					$catalog ? __( 'Proizvodi, nazivi, opisi i kategorije.', 'connect-by-code' ) : __( 'Nabavne cijene i stanje zaliha.', 'connect-by-code' ),
					self::section( $profile, array( $source ), false )
				);
			} else {
				$rest[ self::via( $profile, $source ) ][] = $source;
			}
		}

		foreach ( $rest as $sources ) {
			$first   = $sources[0];
			$host    = (string) ( wp_parse_url( $profile->expand( (string) ( $first['url'] ?? '' ) ), PHP_URL_HOST ) ?: '' );
			$via     = Source_Edit::transports()[ $first['transport'] ] ?? $first['transport'];
			$many    = count( $sources ) > 1;
			$units[] = self::unit(
				$profile,
				'via-' . $first['id'],
				$many ? ( '' !== $host ? $host : $via ) : Progress::label( $first ),
				/* translators: %s: number of files */
				implode( ' · ', array_filter( array( $via, $many ? sprintf( _n( '%s datoteka', '%s datoteke', count( $sources ), 'connect-by-code' ), number_format_i18n( count( $sources ) ) ) : $host ) ) ),
				self::section( $profile, $sources, $many )
			);
		}

		$units = self::shared( $units );

		foreach ( $groups as $name => $group ) {
			$units[] = self::group( $profile, $data, $tpl, (string) $name, (array) $group, $adopted );
		}

		return $units;
	}

	/**
	 * A template's group: the files of it the profile has as sources of its own (one section per
	 * login, never joined), and the group's own sources behind its toggle (while the profile has no
	 * such group: the template's files it lacks, with the template's access data).
	 */
	private static function group( Profile $profile, array $data, array $tpl, string $name, array $group, array $adopted ): array {
		$saved  = isset( $data['groups'][ $name ] );
		$by     = array_column( $profile->sources, null, 'id' );
		$tsrc   = array_filter( (array) ( $tpl['sources'] ?? array() ), static fn( $s ) => ( $s['group'] ?? '' ) === $name );
		$mine   = array_intersect_key( $adopted, array_column( $tsrc, null, 'id' ) );
		$have   = array_values( array_filter( $profile->sources, static fn( $s ) => in_array( $s['id'], $mine, true ) ) );
		$logins = array();

		foreach ( $have as $source ) {
			$logins[ self::via( $profile, $source ) ][] = $source;
		}

		$sections = array_values( array_map( static fn( $sources ) => self::section( $profile, $sources, true ), $logins ) );

		if ( count( $sections ) > 1 ) {
			foreach ( $sections as $i => &$section ) {
				/* translators: %d: number of the login */
				$section['title'] = sprintf( __( 'Prijava %d', 'connect-by-code' ), $i + 1 );
			}
			unset( $section );
		}

		$own = $saved
			? array_merge( array_filter( $profile->sources, static fn( $s ) => $s['group'] === $name ), array_filter( (array) ( $data['groups'][ $name ]['sources'] ?? array() ), static fn( $s ) => ! isset( $by[ $s['id'] ] ) ) )
			: array_filter( $tsrc, static fn( $s ) => ! isset( $adopted[ $s['id'] ] ) && ! self::taken( $data, (string) $s['id'] ) );
		$ids = array_column( $have, 'id' );
		$add = null;

		if ( $own ) {
			$defs = $saved ? array_filter( $profile->vars, static fn( $v ) => $v['group'] === $name ) : array_filter( (array) ( $tpl['vars'] ?? array() ), static fn( $v ) => ( $v['group'] ?? '' ) === $name );
			$add  = array(
				'group'  => $name,
				'toggle' => $have && ! $saved ? __( 'Dodaj izvore koji nedostaju', 'connect-by-code' ) : (string) ( $group['toggle'] ?? $group['label'] ?? $name ),
				'on'     => ( $saved && Profile::on( (array) $data['groups'][ $name ] ) ) || empty( $group['optional'] ),
				'fixed'  => empty( $group['optional'] ),
				'names'  => array_values( array_map( static fn( $s ) => Progress::label( $s ), $own ) ),
				'vars'   => $saved ? self::vars( $profile, $own, false, array_keys( $defs ) ) : self::rows( $defs ),
			);
			$ids  = $add['on'] ? array_merge( $ids, array_column( array_filter( $own, static fn( $s ) => isset( $by[ $s['id'] ] ) ), 'id' ) ) : $ids;
		}

		$unit = array(
			'key'      => 'group-' . $name,
			'name'     => (string) ( $group['label'] ?? $name ),
			'text'     => (string) ( $group['hint'] ?? '' ),
			'ids'      => $ids,
			'sections' => $sections,
			'add'      => $add,
			'parts'    => array(),
		);
		$vars = array_merge( array(), ...array_column( $sections, 'vars' ) );
		$vars = $add && $add['on'] ? array_merge( $vars, $add['vars'] ) : $vars;

		[ $unit['state'], $unit['status'] ] = ! $have && ! ( $add && $add['on'] ) ? array( 'off', __( 'Nije uključeno', 'connect-by-code' ) ) : self::status( $profile, $ids, $vars );

		return $unit;
	}

	/** A unit of sources outside a group (one section), with its status. */
	private static function unit( Profile $profile, string $key, string $name, string $text, array $section ): array {
		$unit = array(
			'key'      => $key,
			'name'     => $name,
			'text'     => $text,
			'ids'      => $section['ids'],
			'sections' => array( $section ),
			'add'      => null,
			'parts'    => array(),
		);

		[ $unit['state'], $unit['status'] ] = self::status( $profile, $unit['ids'], $section['vars'] );

		return $unit;
	}

	/**
	 * Units that share access data, one unit "Pristupni podaci": its fields once (addresses first),
	 * each unit a part with its own status.
	 *
	 * @param array[] $units Units of sources outside a group.
	 */
	private static function shared( array $units ): array {
		$out  = array();
		$part = static fn( array $u ) => array( 'name' => $u['name'], 'state' => $u['state'], 'status' => $u['status'] );

		foreach ( $units as $unit ) {
			foreach ( $out as $i => $one ) {
				if ( ! array_intersect( array_column( $unit['sections'][0]['vars'], 'name' ), array_column( $one['sections'][0]['vars'], 'name' ) ) ) {
					continue;
				}

				$parts = array_merge( $one['parts'] ? $one['parts'] : array( $part( $one ) ), array( $part( $unit ) ) );
				$a     = $one['sections'][0];
				$b     = $unit['sections'][0];
				$vars  = array_values( array_column( array_merge( $a['vars'], $b['vars'] ), null, 'name' ) );

				usort( $vars, static fn( $x, $y ) => (int) ! str_ends_with( $x['name'], 'url' ) <=> (int) ! str_ends_with( $y['name'], 'url' ) );

				$out[ $i ] = array(
					'key'      => $one['key'],
					'name'     => __( 'Pristupni podaci', 'connect-by-code' ),
					'text'     => implode( ' · ', array_column( $parts, 'name' ) ),
					'ids'      => array_merge( $one['ids'], $unit['ids'] ),
					'sections' => array(
						array(
							'title' => '',
							'ids'   => array_merge( $a['ids'], $b['ids'] ),
							'files' => array_merge( $a['files'], $b['files'] ),
							'vars'  => $vars,
						),
					),
					'add'      => null,
					'parts'    => $parts,
					'state'    => self::STATES[ min( array_map( static fn( $p ) => (int) array_search( $p['state'], self::STATES, true ), $parts ) ) ],
					'status'   => '',
				);
				continue 2;
			}

			$out[] = $unit;
		}

		return $out;
	}

	/** Sources of one login: their ids, files (a connection's: each file's own Uredi) and access data. */
	private static function section( Profile $profile, array $sources, bool $files ): array {
		return array(
			'title' => '',
			'ids'   => array_column( $sources, 'id' ),
			'files' => $files ? array_map( static fn( $s ) => array( 'id' => $s['id'], 'label' => Progress::label( $s ) ), $sources ) : array(),
			'vars'  => self::vars( $profile, $sources, $files ),
		);
	}

	/**
	 * The access data of sources: the variables they use (with several files, not each file's own
	 * address: its Uredi changes it) and $more. A template's address the saved source builds otherwise
	 * (addresses(): an older profile) is asked as the template asks it, with the address the source has
	 * now; what only that address used is not asked.
	 *
	 * @param string[] $more Further variables (a group's).
	 */
	private static function vars( Profile $profile, array $sources, bool $files, array $more = array() ): array {
		$moved = array_intersect_key( self::addresses( $profile ), array_column( $sources, null, 'id' ) );
		$scan  = array_map( static fn( $s ) => array( isset( $moved[ $s['id'] ] ) || ( $files && str_starts_with( (string) ( $s['url'] ?? '' ), '{' ) ) ? '' : ( $s['url'] ?? '' ), $s['auth'] ?? array(), $s['cert'] ?? array() ), $sources );

		preg_match_all( '/\{([a-z0-9_-]+)\}/', (string) wp_json_encode( $scan ), $used );

		$names = array_unique( array_merge( $used[1], $more ) );
		$rows  = array_values( array_filter( Supplier_Page::variables( $profile ), static fn( $v ) => in_array( $v['name'], $names, true ) ) );

		foreach ( array_reverse( $moved ) as [ $var, $def, $now ] ) {
			array_unshift( $rows, array_merge( self::rows( array( $var => $def ) )[0], array( 'value' => $now, 'set' => true ) ) );
		}

		return $rows;
	}

	/** Rows of variables the profile does not have yet (a template's), for partials/var-field.php. */
	private static function rows( array $defs ): array {
		return array_values( array_map( static fn( $name, $def ) => array( 'name' => (string) $name, 'label' => (string) ( $def['label'] ?? $name ), 'hint' => (string) ( $def['hint'] ?? '' ), 'secret' => ! empty( $def['secret'] ), 'type' => (string) ( $def['type'] ?? '' ), 'value' => '', 'set' => false, 'default' => (string) ( $def['default'] ?? '' ), 'optional' => ! empty( $def['optional'] ) ), array_keys( $defs ), $defs ) );
	}

	/**
	 * A template's source whose address is one variable that the saved source builds otherwise (an
	 * older profile, e.g. a base address and a path): that variable, its definition and the address
	 * the source has now. Never a secret one (its value is not shown).
	 *
	 * @return array<string, array{0: string, 1: array, 2: string}> Source id => variable, definition, address.
	 */
	public static function addresses( Profile $profile ): array {
		$tpl = (array) Supplier_Page::template( $profile->id );
		$by  = array_column( $profile->sources, null, 'id' );
		$out = array();

		foreach ( (array) ( $tpl['sources'] ?? array() ) as $t ) {
			$var = preg_match( '/^\{([a-z0-9_-]+)\}$/', (string) ( $t['url'] ?? '' ), $m ) ? $m[1] : '';
			$def = (array) ( $tpl['vars'][ $var ] ?? array() );

			if ( '' !== $var && isset( $by[ $t['id'] ] ) && $by[ $t['id'] ]['url'] !== $t['url'] && ! isset( $profile->vars[ $var ] ) && empty( $def['secret'] ) ) {
				$out[ $t['id'] ] = array( $var, $def, $profile->expand( (string) $by[ $t['id'] ]['url'] ) );
			}
		}

		return $out;
	}

	/**
	 * A template address asked anew (addresses()) and changed: the source takes the template's
	 * variable; a variable no source uses any more goes. An unchanged or empty field changes nothing.
	 *
	 * @param array $data   Saved profile.
	 * @param array $posted The form's values.
	 */
	public static function readdress( Profile $profile, array $data, array $posted ): array {
		$before = self::used( $data );

		foreach ( self::addresses( $profile ) as $id => [ $var, $def, $now ] ) {
			$new = trim( (string) ( $posted[ $var ] ?? '' ) );

			if ( '' === $new || $new === $now ) {
				continue;
			}

			foreach ( $data['sources'] as &$source ) {
				$source['url'] = $source['id'] === $id ? '{' . $var . '}' : $source['url'];
			}
			unset( $source );

			$data['vars'][ $var ] = $def;
		}

		foreach ( array_diff( $before, self::used( $data ) ) as $gone ) {
			unset( $data['vars'][ $gone ] );
		}

		return $data;
	}

	/** Variables the sources' addresses, logins and certificates use. */
	private static function used( array $data ): array {
		preg_match_all( '/\{([a-z0-9_-]+)\}/', (string) wp_json_encode( array_map( static fn( $s ) => array( $s['url'] ?? '', $s['auth'] ?? array(), $s['cert'] ?? array() ), self::all( $data ) ) ), $m );

		return array_unique( $m[1] );
	}

	/** Every source of a saved profile, in its groups too. */
	private static function all( array $data ): array {
		return array_merge( (array) $data['sources'], ...array_map( static fn( $g ) => (array) ( $g['sources'] ?? array() ), array_values( (array) ( $data['groups'] ?? array() ) ) ) );
	}

	/** Whether the saved profile has a source of that id (in a group too). */
	private static function taken( array $data, string $id ): bool {
		return in_array( $id, array_column( self::all( $data ), 'id' ), true );
	}

	/**
	 * The template's files of a group the profile already has as sources of its own (added by hand):
	 * the same transport, server (when the template's is known), path, ZIP file (or none chosen: the
	 * only one) and link (to the same source, by the same keys; or none). Each source once.
	 *
	 * @param array $data The saved profile $profile is.
	 * @return array<string, string> Template source id => the profile's source id.
	 */
	public static function adopted( Profile $profile, array $data ): array {
		$tpl    = (array) Supplier_Page::template( $profile->id );
		$values = Profiles::values( $profile->id );
		$tids   = array_column( (array) ( $tpl['sources'] ?? array() ), 'id' );
		$free   = array_filter( $profile->sources, static fn( $s ) => '' === $s['group'] && ! in_array( $s['id'], $tids, true ) );
		$none   = 'cbc-unknown.invalid';
		$map    = array();

		foreach ( (array) ( $tpl['sources'] ?? array() ) as $t ) {
			if ( '' === (string) ( $t['group'] ?? '' ) || self::taken( $data, (string) $t['id'] ) ) {
				continue;
			}

			$want = (array) wp_parse_url( (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => (string) ( $values[ $m[1] ] ?? $tpl['vars'][ $m[1] ]['default'] ?? $none ), (string) $t['url'] ) );
			$link = (array) ( $t['link'] ?? array() );

			foreach ( $free as $s ) {
				$has = (array) wp_parse_url( $profile->expand( (string) ( $s['url'] ?? '' ) ) );

				if ( in_array( $s['id'], $map, true ) || $s['transport'] !== $t['transport'] || ( $has['path'] ?? '' ) !== ( $want['path'] ?? '' )
					|| ( $none !== ( $want['host'] ?? '' ) && strtolower( (string) ( $has['host'] ?? '' ) ) !== strtolower( (string) ( $want['host'] ?? '' ) ) )
					|| ( '' !== (string) ( $s['entry'] ?? '' ) && (string) $s['entry'] !== (string) ( $t['entry'] ?? '' ) )
					|| ( $s['link'] && ( ! $link || $s['link']['source'] !== ( $map[ $link['source'] ] ?? $link['source'] ) || wp_json_encode( $s['link']['to'] ) !== wp_json_encode( $link['to'] ) ) ) ) {
					continue;
				}

				$map[ $t['id'] ] = $s['id'];
				break;
			}
		}

		return $map;
	}

	/** One connection: the transport, server and port, and the login (its variables), of a source. */
	private static function via( Profile $profile, array $source ): string {
		$url = (array) wp_parse_url( $profile->expand( (string) ( $source['url'] ?? '' ) ) );

		return implode( '|', array( $source['transport'], $url['host'] ?? $source['id'], $url['port'] ?? '', wp_json_encode( array( $source['auth'] ?? null, $source['cert'] ?? null ) ) ) );
	}

	/**
	 * What sources really do: access data missing; a source that failed (its reason); all fetched
	 * (when the oldest of them was); none fetched yet.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function status( Profile $profile, array $ids, array $vars ): array {
		if ( array_intersect( $profile->missing_vars(), array_column( $vars, 'name' ) ) || array_filter( $vars, static fn( $v ) => ! $v['set'] && '' === $v['default'] && empty( $v['optional'] ) && ! isset( $profile->vars[ $v['name'] ] ) ) ) {
			return array( 'warn', __( 'Nedostaju pristupni podaci', 'connect-by-code' ) );
		}

		$failed = array_intersect_key( Faults::failed( $profile ), array_flip( $ids ) );

		if ( $failed ) {
			$by  = array_column( $profile->sources, null, 'id' );
			$id  = (string) array_key_first( $failed );
			$why = rtrim( (string) ( $failed[ $id ]['error'] ?? $failed[ $id ]['blocked'] ), '.' );

			/* translators: 1: source (when there are more), 2: reason */
			return array( 'error', count( $ids ) > 1 ? sprintf( __( 'Greška: %1$s (%2$s)', 'connect-by-code' ), Progress::label( $by[ $id ] ), $why ) : sprintf( __( 'Greška: %s', 'connect-by-code' ), $why ) );
		}

		$state   = Profiles::state( $profile->id )['sources'];
		$fetched = array_map( static fn( $id ) => (int) ( $state[ $id ]['fetched'] ?? 0 ), $ids );

		if ( $fetched && min( $fetched ) > 0 ) {
			/* translators: %s: when */
			return array( 'ok', sprintf( __( 'Povezano · dohvat %s', 'connect-by-code' ), Format::when( min( $fetched ) ) ) );
		}

		return array( 'wait', __( 'Čeka prvi dohvat', 'connect-by-code' ) );
	}

	/**
	 * A group of sources turned on or off on the tab (Profile::settle()): one the saved profile does
	 * not have yet comes from the template, only on the user's action and only with the files the
	 * profile lacks (adopted(): its own sources of those files stay as they are, ids, mapping, links
	 * and access data; a link to such a file goes to that source). Nothing to add: nothing changes.
	 * Turned on again: nothing is added twice. A field of the profile's other sources whose template
	 * mapping takes values from the group (prefer, fallback: Profile::chains()) gets them only while
	 * it is still the template's plain mapping (a field the user changed stays as it is). Nothing else
	 * of the profile changes.
	 *
	 * @param array                $data Saved profile.
	 * @param array<string, mixed> $on   Group => on.
	 */
	public static function switch( string $id, array $data, array $on ): array {
		$tpl     = Supplier_Page::template( $id );
		$adopted = self::adopted( Profile::from_array( $data, Profiles::values( $id ) ), $data );

		foreach ( array_keys( $on ) as $name ) {
			if ( empty( $on[ $name ] ) || isset( $data['groups'][ $name ] ) || ! isset( $tpl['groups'][ $name ] ) ) {
				continue;
			}

			$add = array();

			foreach ( (array) $tpl['sources'] as $s ) {
				if ( ( $s['group'] ?? '' ) !== $name || isset( $adopted[ $s['id'] ] ) || self::taken( $data, (string) $s['id'] ) ) {
					continue;
				}

				if ( isset( $s['link']['source'], $adopted[ $s['link']['source'] ] ) ) {
					$s['link']['source'] = $adopted[ $s['link']['source'] ];
				}

				$add[] = $s;
			}

			if ( $add ) {
				$data['groups'][ $name ] = array_merge( (array) $tpl['groups'][ $name ], array( 'enabled' => false, 'sources' => $add ) );
				$data['vars']            = (array) ( $data['vars'] ?? array() ) + array_filter( (array) ( $tpl['vars'] ?? array() ), static fn( $v ) => ( $v['group'] ?? '' ) === $name );
			}

			$data = self::chained( $data, $tpl, $name, $adopted );
		}

		return Profile::settle( $data, array_intersect_key( $on, (array) ( $data['groups'] ?? array() ) ) );
	}

	/**
	 * The template's values in a field's place that come from group $name, on the fields of the
	 * profile's sources that still have the template's plain mapping (switch()); a candidate of a
	 * file the profile already had (adopted()) names that source.
	 *
	 * @param array<string, string> $adopted Template source id => the profile's source of that file.
	 */
	private static function chained( array $data, array $tpl, string $name, array $adopted ): array {
		$group = array_column( array_filter( (array) $tpl['sources'], static fn( $s ) => ( $s['group'] ?? '' ) === $name ), 'id' );
		$plain = static fn( $spec ) => is_array( $spec ) && ! array_is_list( $spec ) && array( 'path' ) === array_keys( array_diff_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) ) ? $spec['path'] : ( is_array( $spec ) ? array_diff_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) : $spec );

		foreach ( (array) $tpl['sources'] as $t ) {
			if ( in_array( $t['id'], $group, true ) ) {
				continue;
			}

			foreach ( (array) ( $t['fields'] ?? array() ) as $field => $spec ) {
				$from = array_column( array_merge( (array) ( $spec['prefer'] ?? array() ), (array) ( $spec['fallback'] ?? array() ) ), 'source' );

				if ( ! is_array( $spec ) || ! array_intersect( $from, $group ) ) {
					continue;
				}

				foreach ( array( 'prefer', 'fallback' ) as $side ) {
					foreach ( (array) ( $spec[ $side ] ?? array() ) as $n => $c ) {
						$spec[ $side ][ $n ]['source'] = $adopted[ $c['source'] ?? '' ] ?? ( $c['source'] ?? $t['id'] );
					}
				}

				foreach ( $data['sources'] as &$source ) {
					if ( $source['id'] === $t['id'] && isset( $source['fields'][ $field ] ) && $plain( $source['fields'][ $field ] ) === $plain( $spec ) ) {
						$source['fields'][ $field ] = $spec;
					}
				}
				unset( $source );
			}
		}

		return $data;
	}
}
