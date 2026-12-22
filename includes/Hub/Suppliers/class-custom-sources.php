<?php
/**
 * The source files of an own supplier (2.1.8): any number, each with a lasting id, its own name, way of
 * connecting and login. The first is the main catalog; every other joins it by a key.
 *
 * A source's id never changes with its name. A connection saved before 2.1.8 has no list: its catalog and
 * price list are read from the old fields as "katalog" and "cjenik", with their files, fields, mappings and
 * rules as they were, and the next save of the connection writes the list.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

defined( 'ABSPATH' ) || exit;

final class Custom_Sources {

	public const MAIN = 'katalog';

	/** The price list of a connection saved before 2.1.8. */
	public const PRICES = 'cjenik';

	/** What one source keeps. Secrets stay inside the encrypted credentials. */
	public const KEYS = array( 'id', 'name', 'mode', 'url', 'host', 'port', 'path', 'auth', 'user', 'password', 'header', 'token', 'cert', 'key', 'ca', 'same', 'join_main', 'join_own', 'every', 'plain' );

	/** The login of a source; "same" takes these from the named source. */
	public const LOGIN = array( 'mode', 'host', 'port', 'auth', 'user', 'password', 'header', 'token', 'cert', 'key', 'ca' );

	/** When a source is downloaded again: with the catalog's schedule or with the price schedule. */
	public const EVERY = array( 'catalog', 'offers' );

	/** Never shown again to the browser. */
	public const SECRETS = array( 'password', 'token', 'cert', 'key', 'ca' );

	/** Option: sources the next catalog refresh downloads again although it reuses the other files. */
	private const AGAIN = 'cbc_custom_again_';

	/**
	 * Every source, the main one first.
	 *
	 * @param array<string, mixed> $credentials
	 * @return list<array<string, string>>
	 */
	public static function of( array $credentials ): array {
		$stored = json_decode( (string) ( $credentials['sources'] ?? '' ), true );

		if ( is_array( $stored ) && array() !== $stored ) {
			$list = array();

			foreach ( $stored as $source ) {
				if ( is_array( $source ) && self::valid_id( (string) ( $source['id'] ?? '' ) ) ) {
					$list[] = self::clean( $source );
				}
			}

			if ( array() !== $list && self::MAIN === $list[0]['id'] ) {
				return $list;
			}
		}

		return self::legacy( $credentials );
	}

	/**
	 * Whether the connection keeps its list of sources (saved by 2.1.8 or later).
	 *
	 * @param array<string, mixed> $credentials
	 */
	public static function listed( array $credentials ): bool {
		$stored = json_decode( (string) ( $credentials['sources'] ?? '' ), true );

		return is_array( $stored ) && is_array( $stored[0] ?? null ) && self::MAIN === (string) ( $stored[0]['id'] ?? '' );
	}

	/**
	 * When the source is downloaded again; a price list by default with prices, every other with the catalog.
	 *
	 * @param array<string, string> $source
	 */
	public static function every( array $source ): string {
		if ( in_array( $source['every'] ?? '', self::EVERY, true ) ) {
			return $source['every'];
		}

		return self::PRICES === $source['id'] ? 'offers' : 'catalog';
	}

	/**
	 * The sources the price schedule downloads: the joined ones refreshed with prices; without one, the
	 * catalog, as every own supplier with one file had it.
	 *
	 * @param array<string, mixed> $credentials
	 * @return list<array<string, string>>
	 */
	public static function prices( array $credentials ): array {
		$list   = self::of( $credentials );
		$prices = array_values( array_filter( array_slice( $list, 1 ), static fn ( array $source ): bool => 'offers' === self::every( $source ) ) );

		return array() === $prices ? array( $list[0] ) : $prices;
	}

	/**
	 * Whether the price schedule writes prices straight from one file, as before 2.1.8: a catalog alone, or a
	 * catalog with a price list refreshed with prices.
	 *
	 * @param array<string, mixed> $credentials
	 */
	public static function classic_prices( array $credentials ): bool {
		$list = self::of( $credentials );
		$ids  = array_column( $list, 'id' );

		if ( array( self::MAIN ) === $ids ) {
			return true;
		}

		return array( self::MAIN, self::PRICES ) === $ids && 'offers' === self::every( $list[1] );
	}

	/**
	 * The sources joined to the main catalog.
	 *
	 * @param array<string, mixed> $credentials
	 * @return list<array<string, string>>
	 */
	public static function extra( array $credentials ): array {
		return array_slice( self::of( $credentials ), 1 );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array<string, string>|null
	 */
	public static function find( array $credentials, string $id ): ?array {
		foreach ( self::of( $credentials ) as $source ) {
			if ( $source['id'] === $id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Whether the list is the shape every connection had before 2.1.8: a catalog, maybe a price list.
	 *
	 * @param array<string, mixed> $credentials
	 */
	public static function classic( array $credentials ): bool {
		$ids = array_column( self::of( $credentials ), 'id' );

		return array( self::MAIN ) === $ids || array( self::MAIN, self::PRICES ) === $ids;
	}

	/**
	 * One source as the file transport reads a connection: its own address and the login it uses.
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 * @return array<string, string>
	 */
	public static function flat( array $credentials, array $source ): array {
		$login = $source;

		if ( '' !== $source['same'] ) {
			$other = self::find( $credentials, $source['same'] );

			if ( null !== $other && '' === $other['same'] ) {
				foreach ( self::LOGIN as $key ) {
					$login[ $key ] = $other[ $key ];
				}
			}
		}

		$ftp = 'ftp' === $login['mode'];

		return array(
			'label'        => (string) ( $credentials['label'] ?? '' ),
			'mode'         => $login['mode'],
			'url'          => $ftp ? '' : $source['url'],
			'catalog_path' => $ftp ? $source['path'] : '',
			'host'         => $login['host'],
			'port'         => $login['port'],
			'auth'         => $login['auth'],
			'user'         => $login['user'],
			'password'     => $login['password'],
			'header'       => $login['header'],
			'token'        => $login['token'],
			'cert'         => $login['cert'],
			'key'          => $login['key'],
			'ca'           => $login['ca'],
			'plain'        => $source['plain'],
		);
	}

	/**
	 * The file a source is kept in. The catalog and the price list keep their names from before 2.1.8.
	 */
	public static function file( string $id ): string {
		if ( self::MAIN === $id ) {
			return Custom_File::CATALOG;
		}

		return self::PRICES === $id ? Custom_File::OFFERS : 'custom-' . $id . '.body';
	}

	/**
	 * The key pair that joins a source to the main catalog: the shop's choice, else the one found by values.
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 * @return array{catalog: string, offers: string}
	 */
	public static function join( array $credentials, array $source ): array {
		if ( '' !== $source['join_main'] && '' !== $source['join_own'] ) {
			return array(
				'catalog' => Custom_File::key( $source['join_main'] ),
				'offers'  => Custom_File::key( $source['join_own'] ),
			);
		}

		$probe = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$probe = is_array( $probe ) ? $probe : array();
		$found = self::PRICES === $source['id'] ? ( $probe['join'] ?? '' ) : ( $probe['joins'][ $source['id'] ] ?? '' );

		return Custom_File::stored_join( $found );
	}

	/**
	 * A new source id: s and eight hex characters.
	 */
	public static function new_id(): string {
		return 's' . bin2hex( random_bytes( 4 ) );
	}

	public static function valid_id( string $id ): bool {
		return self::MAIN === $id || self::PRICES === $id || 1 === preg_match( '/^s[0-9a-f]{8}$/', $id );
	}

	/**
	 * The list as stored: JSON in the encrypted credentials.
	 *
	 * @param list<array<string, string>> $sources
	 */
	public static function pack( array $sources ): string {
		return (string) wp_json_encode( array_map( array( self::class, 'clean' ), $sources ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * A source's address for the shop: the file name and the host, never a login, a query or a secret.
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 */
	public static function shown( array $credentials, array $source ): string {
		$flat = self::flat( $credentials, $source );

		if ( 'ftp' === $flat['mode'] ) {
			$host = $flat['host'];
			$path = $flat['catalog_path'];
		} else {
			$host = strtolower( (string) wp_parse_url( $flat['url'], PHP_URL_HOST ) );
			$path = (string) wp_parse_url( $flat['url'], PHP_URL_PATH );
		}

		$name = rawurldecode( basename( $path ) );

		if ( '' === $name || \ConnectByCode\Hub\Catalog\Source_Fields::secret( $name ) ) {
			$name = '';
		}

		return trim( mb_substr( $name, 0, 120 ) . ( '' !== $host ? ' · ' . $host : '' ), ' ·' );
	}

	/**
	 * The posted list with what the browser never gets back filled in from the saved sources of the same id:
	 * a password, key or certificate left empty, and an address shown only in part (2.1.8).
	 *
	 * @param array<string, mixed> $saved Stored credentials.
	 */
	public static function keep( string $posted, array $saved ): string {
		$given = json_decode( $posted, true );

		if ( ! is_array( $given ) ) {
			return $posted;
		}

		$old = array();

		foreach ( self::of( $saved ) as $source ) {
			$old[ $source['id'] ] = $source;
		}

		$posted = array();

		foreach ( $given as $at => $input ) {
			$posted[ 0 === $at ? self::MAIN : ( is_array( $input ) ? (string) ( $input['id'] ?? '' ) : '' ) ] = true;
		}

		foreach ( $given as $at => $input ) {
			$id = is_array( $input ) ? (string) ( $input['id'] ?? '' ) : '';

			if ( 0 === $at ) {
				$id = self::MAIN;
			}

			// A source using the login of a saved source that is removed in this save takes that login over
			// (the browser never had its secrets), so it keeps working on its own.
			$same = is_array( $input ) ? (string) ( $input['same'] ?? '' ) : '';

			if ( '' !== $same && ! isset( $posted[ $same ] ) && isset( $old[ $same ] ) && '' === $old[ $same ]['same'] ) {
				foreach ( self::LOGIN as $key ) {
					$input[ $key ] = $old[ $same ][ $key ];
				}

				$input['same'] = '';
				unset( $input['url_kept'] );
				$given[ $at ] = $input;
				continue;
			}

			if ( ! isset( $old[ $id ] ) ) {
				continue;
			}

			$was = $old[ $id ];

			if ( '' === trim( (string) ( $input['url'] ?? '' ) ) && ! empty( $input['url_kept'] ) ) {
				$input['url'] = $was['url'];
			}

			if ( (string) ( $input['mode'] ?? '' ) === $was['mode'] && '' === (string) ( $input['same'] ?? '' ) && '' === $was['same'] ) {
				foreach ( array( 'password', 'token' ) as $key ) {
					if ( '' === (string) ( $input[ $key ] ?? '' ) ) {
						$input[ $key ] = $was[ $key ];
					}
				}

				if ( 'cert' === $was['mode'] && '' === (string) ( $input['p12'] ?? '' ) && '' === (string) ( $input['client_file'] ?? '' ) && '' !== $was['cert'] ) {
					$input['cert'] = $was['cert'];
					$input['key']  = $was['key'];
					$input['ca']   = $was['ca'];
				}
			}

			unset( $input['url_kept'] );
			$given[ $at ] = $input;
		}

		return (string) wp_json_encode( $given, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * What a save changes of a connection's sources (2.1.8), when the main catalog stays the same file read
	 * the same way: the sources to download again (new, or another address or login) and whether the
	 * catalog is built again from the files it has (other keys joining a source, a source removed). Null
	 * when the main catalog changed: the connection is checked again whole.
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @return array{fetch: list<string>, rebuild: bool, removed: list<string>}|null
	 */
	public static function changes( array $before, array $after ): ?array {
		$old = array();

		foreach ( self::of( $before ) as $source ) {
			$old[ $source['id'] ] = $source;
		}

		$new = self::of( $after );

		if ( ! hash_equals( self::signature( $before, $old[ self::MAIN ] ), self::signature( $after, $new[0] ) ) ) {
			return null;
		}

		$fetch   = array();
		$rebuild = false;
		$seen    = array();

		foreach ( array_slice( $new, 1 ) as $source ) {
			$id          = $source['id'];
			$seen[ $id ] = true;

			if ( ! isset( $old[ $id ] ) || ! hash_equals( self::signature( $before, $old[ $id ] ), self::signature( $after, $source ) ) ) {
				$fetch[] = $id;
				continue;
			}

			if ( $old[ $id ]['join_main'] !== $source['join_main'] || $old[ $id ]['join_own'] !== $source['join_own'] ) {
				$rebuild = true;
			}
		}

		$removed = array_values( array_diff( array_keys( $old ), array_keys( $seen ), array( self::MAIN ) ) );

		return array(
			'fetch'   => $fetch,
			'rebuild' => $rebuild || array() !== $removed,
			'removed' => $removed,
		);
	}

	/**
	 * What a source downloads and how: its address and the login it uses, without names.
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 */
	private static function signature( array $credentials, array $source ): string {
		$flat = self::flat( $credentials, $source );
		unset( $flat['label'] );

		return md5( (string) wp_json_encode( $flat ) );
	}

	/**
	 * Sources the next catalog refresh downloads again (a check of one source, a changed address or login).
	 *
	 * @return list<string>
	 */
	public static function again( int $connection ): array {
		$ids = get_option( self::AGAIN . $connection, array() );

		return is_array( $ids ) ? array_values( array_filter( array_map( 'strval', $ids ), array( self::class, 'valid_id' ) ) ) : array();
	}

	/**
	 * @param list<string> $ids
	 */
	public static function ask( int $connection, array $ids ): void {
		$all = array_values( array_unique( array_merge( self::again( $connection ), $ids ) ) );

		update_option( self::AGAIN . $connection, $all, false );
	}

	public static function asked( int $connection, string $id ): void {
		$left = array_values( array_diff( self::again( $connection ), array( $id ) ) );

		if ( array() === $left ) {
			delete_option( self::AGAIN . $connection );
		} else {
			update_option( self::AGAIN . $connection, $left, false );
		}
	}

	/**
	 * Whether two credentials read the same files the same way: only names (of the supplier or its sources)
	 * differ. Renaming never asks the supplier again, and never changes a source's id or its fields.
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 */
	public static function same_files( array $before, array $after ): bool {
		$strip = static function ( array $credentials ): string {
			$list = self::of( $credentials );

			foreach ( $list as $at => $source ) {
				$list[ $at ]['name'] = '';
			}

			return (string) wp_json_encode( $list );
		};

		return hash_equals( $strip( $before ), $strip( $after ) );
	}

	/**
	 * The sources for the browser: no secret, and an address with a login or a query only as its file name.
	 *
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $probe Status of each source from the last check.
	 * @return list<array<string, mixed>>
	 */
	public static function view( array $credentials, array $probe ): array {
		$out    = array();
		$status = is_array( $probe['sources'] ?? null ) ? $probe['sources'] : array();

		foreach ( self::of( $credentials ) as $source ) {
			$parts = (array) wp_parse_url( $source['url'] );
			$open  = '' === $source['url'] || ( empty( $parts['user'] ) && empty( $parts['pass'] ) && empty( $parts['query'] ) && empty( $parts['fragment'] ) );
			$state = is_array( $status[ $source['id'] ] ?? null ) ? $status[ $source['id'] ] : array();
			$row   = array(
				'id'       => $source['id'],
				'name'     => $source['name'],
				'mode'     => $source['mode'],
				'url'      => $open ? $source['url'] : '',
				'url_kept' => ! $open,
				'host'     => $source['host'],
				'port'     => $source['port'],
				'path'     => $source['path'],
				'auth'     => $source['auth'],
				'user'     => $source['user'],
				'header'   => $source['header'],
				'same'     => $source['same'],
				'every'    => self::every( $source ),
				'plain'    => $source['plain'],
				'join_main' => $source['join_main'],
				'join_own' => $source['join_own'],
				'shown'    => self::shown( $credentials, $source ),
				'secret'   => '' !== $source['password'] || '' !== $source['token'],
				'cert'     => '' !== $source['cert'],
				'count'    => (int) ( $state['count'] ?? 0 ),
				'error'    => (string) ( $state['error'] ?? '' ),
				'read'     => ! empty( $state['read'] ),
				'checking' => ! empty( $state['checking'] ),
				'joined'   => ! empty( $state['joined'] ),
				'join'     => is_array( $state['join'] ?? null ) ? $state['join'] : null,
				'keys'     => is_array( $state['keys'] ?? null ) ? $state['keys'] : array(),
				'options'  => is_array( $state['options'] ?? null ) ? $state['options'] : array(),
				'ambiguous' => ! empty( $state['ambiguous'] ),
				'users'    => array(),
			);

			$out[] = $row;
		}

		// Which sources use each one's login ("Isti kao izvor"), so removing it can say so.
		foreach ( $out as $at => $row ) {
			foreach ( $out as $other ) {
				if ( $other['same'] === $row['id'] ) {
					$out[ $at ]['users'][] = $other['id'];
				}
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $source
	 * @return array<string, string>
	 */
	private static function clean( array $source ): array {
		$out = array();

		foreach ( self::KEYS as $key ) {
			$out[ $key ] = is_scalar( $source[ $key ] ?? null ) ? (string) $source[ $key ] : '';
		}

		if ( ! in_array( $out['mode'], array( 'link', 'cert', 'ftp' ), true ) ) {
			$out['mode'] = 'link';
		}

		if ( ! in_array( $out['every'], self::EVERY, true ) ) {
			$out['every'] = '';
		}

		return $out;
	}

	/**
	 * The catalog and the price list of a connection saved before 2.1.8, as sources.
	 *
	 * @param array<string, mixed> $credentials
	 * @return list<array<string, string>>
	 */
	private static function legacy( array $credentials ): array {
		$mode = (string) ( $credentials['mode'] ?? 'link' );
		$main = array(
			'id'   => self::MAIN,
			'name' => 'Katalog',
			'url'  => (string) ( $credentials['url'] ?? '' ),
			'path'  => (string) ( $credentials['catalog_path'] ?? '' ),
			'plain' => (string) ( $credentials['plain'] ?? '' ),
		);

		foreach ( self::LOGIN as $key ) {
			$main[ $key ] = (string) ( $credentials[ $key ] ?? '' );
		}

		$main['mode'] = $mode;
		$list         = array( self::clean( $main ) );

		if ( Custom_File::has_offers( $credentials ) ) {
			$list[] = self::clean(
				array(
					'id'   => self::PRICES,
					'name' => 'Cijene i zalihe',
					'mode' => $mode,
					'url'  => (string) ( $credentials['offers_url'] ?? '' ),
					'path' => (string) ( $credentials['offers_path'] ?? '' ),
					'same' => self::MAIN,
					'plain' => (string) ( $credentials['plain'] ?? '' ),
				)
			);
		}

		return $list;
	}
}
