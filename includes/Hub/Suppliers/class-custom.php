<?php
/**
 * A shop's own supplier file. The id on the connection is c plus eight hex
 * characters, so one shop can keep several of these.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Codes;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Connections;

defined( 'ABSPATH' ) || exit;

class Custom implements Supplier {

	public static function is( string $id ): bool {
		return 1 === preg_match( '/^c[a-f0-9]{8}$/', $id );
	}

	public function id(): string {
		return 'custom';
	}

	public function describe(): array {
		return array(
			'id'         => 'custom',
			'label'      => 'Prilagođeno povezivanje',
			'logo'       => '',
			'connection' => 'Vlastiti izvor',
			'ready'      => true,
			'features'   => array(),
			'fields'     => array(),
		);
	}

	public function prepare( array $input ): array {
		$label = trim( (string) ( $input['label'] ?? '' ) );
		$mode  = (string) ( $input['mode'] ?? 'link' );

		if ( '' === $label || mb_strlen( $label ) > 80 ) {
			throw new Supplier_Error( 'label', 'Upiši naziv dobavljača, do 80 znakova.' );
		}

		if ( ! in_array( $mode, array( 'link', 'cert', 'ftp' ), true ) ) {
			throw new Supplier_Error( 'mode', 'Odaberi način veze.' );
		}

		$extra  = trim( (string) ( $input['extra_code'] ?? '' ) );
		$sheets = trim( (string) ( $input['sheets_path'] ?? '' ) );

		if ( mb_strlen( $extra ) > 80 ) {
			throw new Supplier_Error( 'extra_code', 'Dodatna šifra može imati najviše 80 znakova.' );
		}

		if ( mb_strlen( $sheets ) > 500 ) {
			throw new Supplier_Error( 'sheets_path', 'Putanja tehničkih listova je preduga.' );
		}

		// The list of sources (2.1.8): each with its own way of connecting and login.
		if ( '' !== trim( (string) ( $input['sources'] ?? '' ) ) ) {
			$prepared = self::prepare_sources( $label, (string) $input['sources'] );

			// Not in the form any more (no code reads them): a value saved before stays (Api\Connections).
			foreach ( array( 'extra_code' => $extra, 'sheets_path' => $sheets ) as $key => $value ) {
				if ( array_key_exists( $key, $input ) ) {
					$prepared['credentials'][ $key ] = $value;
				}
			}

			return $prepared;
		}

		$base = array(
			'label'       => $label,
			'mode'        => $mode,
			'extra_code'  => $extra,
			'sheets_path' => $sheets,
		);

		if ( 'ftp' === $mode ) {
			return array(
				'credentials' => $base + self::ftp( $input ),
				'expires_at'  => 0,
			);
		}

		$url    = trim( (string) ( $input['url'] ?? '' ) );
		$offers = trim( (string) ( $input['offers_url'] ?? '' ) );

		self::address( $url, 'Adresa kataloga', 'cert' === $mode );

		if ( '' !== $offers ) {
			self::address( $offers, 'Adresa cijena i zaliha', 'cert' === $mode );
		}

		$base['url']        = $url;
		$base['offers_url'] = $offers;
		$base['plain']      = 'yes' === (string) ( $input['plain'] ?? '' ) ? 'yes' : '';

		if ( 'cert' === $mode ) {
			$bundle  = self::certificate( $input );
			$expires = Certificate::expires_at( $bundle['cert'] );

			if ( $expires > 0 && $expires < time() ) {
				throw new Supplier_Error( 'cert_expired', sprintf( 'Certifikat je istekao %s', Certificate::day( $expires ) ) );
			}

			return array(
				'credentials' => $base + $bundle,
				'expires_at'  => $expires,
			);
		}

		return array(
			'credentials' => $base + self::login( $input ),
			'expires_at'  => 0,
		);
	}

	/**
	 * Every source checked as one connection was before 2.1.8; the main one also on the connection's own
	 * fields, so what reads the catalog's address and login reads it as before.
	 *
	 * @return array{credentials: array<string, string>, expires_at: int}
	 */
	private static function prepare_sources( string $label, string $raw ): array {
		$given = json_decode( $raw, true );

		if ( ! is_array( $given ) || array() === $given ) {
			throw new Supplier_Error( 'sources', 'Dodaj barem jedan izvor podataka.' );
		}

		$list    = array();
		$ids     = array();
		$expires = 0;

		foreach ( array_values( $given ) as $at => $input ) {
			if ( ! is_array( $input ) ) {
				throw new Supplier_Error( 'sources', 'Izvor podataka nije ispravan.' );
			}

			$input = array_map( static fn ( $value ): string => is_scalar( $value ) ? (string) $value : '', $input );
			$id    = (string) ( $input['id'] ?? '' );

			if ( 0 === $at ) {
				$id = Custom_Sources::MAIN;
			} elseif ( Custom_Sources::MAIN === $id || isset( $ids[ $id ] ) || ! Custom_Sources::valid_id( $id ) ) {
				$id = Custom_Sources::new_id();
			}

			$name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
			$name = '' === $name ? ( 0 === $at ? 'Katalog' : 'Izvor ' . ( $at + 1 ) ) : $name;

			if ( mb_strlen( $name ) > 80 ) {
				throw new Supplier_Error( 'source_name', 'Naziv izvora može imati najviše 80 znakova.' );
			}

			$same = (string) ( $input['same'] ?? '' );

			// "#2" names a source of this list by its place, for one added in the same save.
			if ( 1 === preg_match( '/^#(\d+)$/', $same, $place ) ) {
				$same = (string) ( array_keys( $ids )[ (int) $place[1] ] ?? '' );
			}

			// Only a source above with a login of its own: never itself, a later one, or one that borrows too
			// (no chains, no circles).
			if ( '' !== $same && ( ! isset( $ids[ $same ] ) || '' !== $list[ $ids[ $same ] ]['same'] ) ) {
				throw new Supplier_Error( 'same', sprintf( 'Izvor „%s” može koristiti samo pristupne podatke izvora iznad sebe koji ima vlastite pristupne podatke.', $name ) );
			}

			$source = array_fill_keys( Custom_Sources::KEYS, '' );

			$source['id']   = $id;
			$source['name'] = $name;
			$source['same'] = $same;
			$source['mode'] = '' !== $same ? $list[ $ids[ $same ] ]['mode'] : (string) ( $input['mode'] ?? 'link' );
			$source['url']  = trim( (string) ( $input['url'] ?? '' ) );
			$source['path'] = trim( (string) ( $input['path'] ?? '' ) );
			$source['plain'] = 'yes' === (string) ( $input['plain'] ?? '' ) ? 'yes' : '';
			$every          = (string) ( $input['every'] ?? '' );

			// The default stays unwritten, so a list saved as it was before 2.1.8 reads the same files the same way.
			if ( 0 < $at && in_array( $every, Custom_Sources::EVERY, true ) && Custom_Sources::every( array( 'id' => $id, 'every' => '' ) ) !== $every ) {
				$source['every'] = $every;
			}

			foreach ( array( 'join_main', 'join_own' ) as $key ) {
				$source[ $key ] = Custom_File::key( (string) ( $input[ $key ] ?? '' ) );
			}

			if ( ! in_array( $source['mode'], array( 'link', 'cert', 'ftp' ), true ) ) {
				throw new Supplier_Error( 'mode', sprintf( 'Odaberi način veze izvora „%s”.', $name ) );
			}

			try {
				$expires = self::source_login( $source, $input, $expires );
			} catch ( Supplier_Error $error ) {
				throw new Supplier_Error( $error->reason, sprintf( 'Izvor „%s”: %s', $name, $error->getMessage() ) );
			}

			$ids[ $id ] = count( $list );
			$list[]     = $source;
		}

		$credentials = array(
			'label'   => $label,
			'sources' => Custom_Sources::pack( $list ),
		);

		return array(
			'credentials' => $credentials + Custom_Sources::flat( $credentials, $list[0] ),
			'expires_at'  => $expires,
		);
	}

	/**
	 * A source's address and login, checked as the connection's were before 2.1.8.
	 *
	 * @param array<string, string> $source
	 * @param array<string, string> $input
	 * @return int The earliest certificate expiry so far.
	 */
	private static function source_login( array &$source, array $input, int $expires ): int {
		if ( 'ftp' === $source['mode'] ) {
			if ( '' === $source['path'] ) {
				throw new Supplier_Error( 'url', 'Upiši putanju datoteke.' );
			}

			if ( '' === $source['same'] ) {
				$ftp = self::ftp( $input + array( 'catalog_path' => $source['path'] ) );

				foreach ( array( 'host', 'port', 'user', 'password' ) as $key ) {
					$source[ $key ] = $ftp[ $key ];
				}
			}

			return $expires;
		}

		self::address( $source['url'], 'Adresa', 'cert' === $source['mode'] );

		if ( '' !== $source['same'] ) {
			return $expires;
		}

		if ( 'cert' === $source['mode'] ) {
			$bundle = self::certificate( $input );
			$until  = Certificate::expires_at( $bundle['cert'] );

			if ( $until > 0 && $until < time() ) {
				throw new Supplier_Error( 'cert_expired', sprintf( 'Certifikat je istekao %s', Certificate::day( $until ) ) );
			}

			foreach ( array( 'cert', 'key', 'ca' ) as $key ) {
				$source[ $key ] = $bundle[ $key ];
			}

			return $until > 0 && ( 0 === $expires || $until < $expires ) ? $until : $expires;
		}

		foreach ( self::login( $input ) as $key => $value ) {
			$source[ $key ] = $value;
		}

		return $expires;
	}

	/**
	 * Downloads the whole catalog, then reads its keys from the file.
	 *
	 * @param array<string, string> $credentials
	 */
	public function check( array $credentials, int $connection = 0 ): void {
		if ( $connection <= 0 ) {
			throw new Supplier_Error( 'connection', 'Veza nije spremljena.' );
		}

		$list  = Custom_Sources::of( $credentials );
		$count = count( $list );
		$step  = (int) floor( 80 / $count );

		Connections::progress( $connection, 4, 'Provjeravam vezu s dobavljačem…' );

		$path = Files::path( $connection, Custom_File::CATALOG );

		// The catalog is the supplier: without it the check fails. The other sources are read one after
		// another (no parallel calls); one that fails is noted with its reason and the connection works.
		Connections::progress( $connection, 8, 'Preuzimam katalog…' );
		Custom_File::pull( Custom_Sources::flat( $credentials, $list[0] ), 'catalog', $path, self::during( $connection, 8, 8 + (int) floor( $step * 0.8 ), 'Preuzimam katalog…' ) );
		file_put_contents( Files::path( $connection, Custom_File::FRESH ), '1' );
		chmod( Files::path( $connection, Custom_File::FRESH ), 0600 );

		Connections::progress( $connection, 8 + (int) floor( $step * 0.85 ), 'Čitam ključeve kataloga…' );

		$codes  = new Codes( $connection );
		$first  = null;
		$parsed = Custom_File::scan(
			$path,
			static function ( array $row ) use ( $codes, &$first ): void {
				$codes->add( 0, Custom_File::codes( $row ) );

				if ( null === $first ) {
					$first = $row;
				}
			}
		);
		$keys     = $parsed['keys'];
		$outline  = Custom_File::outline( $path );
		$source   = $outline['source'];
		$preview  = null;
		$pair     = array(
			'catalog' => '',
			'offers'  => '',
		);
		$joins    = array();
		$statuses = array(
			Custom_Sources::MAIN => array(
				'count'  => (int) $parsed['count'],
				'read'   => true,
				'keys'   => self::spelled_keys( $parsed['keys'], Custom_Sources::MAIN ),
			),
		);

		foreach ( array_slice( $list, 1 ) as $at => $extra ) {
			$id    = $extra['id'];
			$from  = 8 + $step * ( $at + 1 );
			$file  = Files::path( $connection, Custom_Sources::file( $id ) );
			$label = sprintf( 'Preuzimam izvor „%s”…', $extra['name'] );

			Connections::progress( $connection, $from, $label );

			try {
				Custom_File::pull( Custom_Sources::flat( $credentials, $extra ), 'catalog', $file, self::during( $connection, $from, $from + (int) floor( $step * 0.8 ), $label ) );
			} catch ( Supplier_Error $error ) {
				$statuses[ $id ] = array(
					'count' => 0,
					'read'  => false,
					'error' => $error->getMessage(),
				);
				continue;
			}

			Connections::progress( $connection, $from + (int) floor( $step * 0.85 ), sprintf( 'Čitam ključeve izvora „%s”…', $extra['name'] ) );

			$codes->clear_side( 1 );

			Custom_File::$source = $id;

			try {
				$read = Custom_File::scan(
					$file,
					static function ( array $row ) use ( $codes ): void {
						$codes->add( 1, Custom_File::codes( $row ) );
					}
				);
			} finally {
				Custom_File::$source = Custom_Sources::MAIN;
			}

			$keys            = array_merge( $keys, $read['keys'] );
			$statuses[ $id ] = self::source_state( $credentials, $extra, $parsed['keys'], $read, $codes );
			$found           = $statuses[ $id ]['join'];

			if ( '' === $found['catalog'] ) {
				continue;
			}

			$joins[ $id ] = $found;
			$source       = Custom_File::join_source( $source, Custom_File::outline( $file )['source'] );

			// The preview shows the catalog with the first source it joins.
			if ( null === $preview ) {
				$pair    = $found;
				$preview = Custom_File::joined_preview( $path, $file, $found, $codes->of( 1, $found['offers'] ) );
			}
		}

		$keys = array_values( array_unique( $keys ) );
		sort( $keys );

		if ( null === $preview ) {
			$preview = Custom_File::preview( is_array( $first ) ? $first : array() );
		}

		$codes->clear();

		Connections::progress( $connection, 96, 'Ključevi su spremni.' );

		$probe = array(
			'keys'     => $keys,
			'guess'    => Custom_File::guess( $keys, is_array( $first ) ? array_combine( array_map( array( Custom_File::class, 'key' ), array_map( 'strval', array_keys( $first ) ) ), array_map( static fn ( $v ): string => is_scalar( $v ) ? (string) $v : '', array_values( $first ) ) ) : array() ),
			'count'    => $parsed['count'],
			'join'     => isset( $joins[ Custom_Sources::PRICES ] ) ? $joins[ Custom_Sources::PRICES ] : '',
			'preview'  => $preview,
			'source'   => $source,
			'nests'    => $outline['nests'],
			'all_keys' => true,
			'sources'  => $statuses,
		);

		unset( $joins[ Custom_Sources::PRICES ] );

		if ( array() !== $joins ) {
			$probe['joins'] = $joins;
		}

		// A connection saved before 2.1.8 with one price list keeps the probe it had.
		if ( '' === $probe['join'] && ! Custom_Sources::listed( $credentials ) && '' !== $pair['catalog'] ) {
			$probe['join'] = $pair;
		}

		Connections::merge_credentials( $connection, array( 'probe' => (string) json_encode( $probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
	}

	/**
	 * What the check knows of a joined source: its records and keys (names as in the file), the pairs whose
	 * values join it to the catalog, and the pair used: the shop's, else the one found when it is clear.
	 * A source that joins several ways equally is not joined until the shop picks the keys (ambiguous).
	 *
	 * @param array<string, mixed>  $credentials
	 * @param array<string, string> $source
	 * @param list<string>          $main_keys
	 * @param array{keys: list<string>, count: int} $read
	 * @return array<string, mixed>
	 */
	public static function source_state( array $credentials, array $source, array $main_keys, array $read, Codes $codes ): array {
		$chosen   = Custom_Sources::join( $credentials, $source );
		$explicit = '' !== $source['join_main'] && '' !== $source['join_own'];
		$options  = Custom_File::join_options( $codes );
		$hits     = null;

		foreach ( $options as $option ) {
			if ( $option['catalog'] === $chosen['catalog'] && $option['offers'] === $chosen['offers'] ) {
				$hits = $option['hits'];
			}
		}

		// A pair found before stays while its values still join; the shop's pair always stays.
		if ( ! $explicit && null === $hits ) {
			$chosen = array(
				'catalog' => '',
				'offers'  => '',
			);
		}

		$found = '' !== $chosen['catalog'] && '' !== $chosen['offers'] ? $chosen : Custom_File::join_pair( $main_keys, $read['keys'], $codes );

		foreach ( $options as $option ) {
			if ( null === $hits && $option['catalog'] === $found['catalog'] && $option['offers'] === $found['offers'] ) {
				$hits = $option['hits'];
			}
		}

		return array(
			'count'     => (int) $read['count'],
			'read'      => true,
			'joined'    => '' !== $found['catalog'],
			'hits'      => $hits,
			'join'      => $found,
			'keys'      => self::spelled_keys( $read['keys'], $source['id'] ),
			'options'   => array_slice( $options, 0, 5 ),
			'ambiguous' => '' === $found['catalog'] && array() !== $options,
		);
	}

	/**
	 * Keys of a source with their names as in the file (what this process read of them).
	 *
	 * @param list<string> $keys
	 * @return array<string, string>
	 */
	private static function spelled_keys( array $keys, string $source ): array {
		$names = \ConnectByCode\Hub\Catalog\Source_Fields::names( $source );
		$out   = array();

		foreach ( $keys as $key ) {
			$key = (string) $key;

			if ( 1 !== preg_match( '/^f[0-9a-f]{12}$/', $key ) && ! str_contains( $key, '/' ) ) {
				$out[ $key ] = (string) ( $names[ $key ] ?? $key );
			}
		}

		return array_slice( $out, 0, 300, true );
	}

	/**
	 * Maps a download into one slice of the bar. Without a file size the slice stays at its start.
	 *
	 * @return callable(int, int): void
	 */
	private static function during( int $connection, int $from, int $to, string $message ): callable {
		return static function ( int $total, int $now ) use ( $connection, $from, $to, $message ): void {
			if ( $total <= 0 || $now <= 0 ) {
				return;
			}

			$pct = $from + (int) floor( ( $to - $from ) * min( 1, $now / $total ) );

			Connections::progress( $connection, min( $to, $pct ), $message );
		};
	}

	/**
	 * @param array<string, string> $input
	 * @return array<string, string>
	 */
	private static function login( array $input ): array {
		$auth = (string) ( $input['auth'] ?? 'embedded' );

		if ( ! in_array( $auth, array( 'embedded', 'none', 'basic', 'header' ), true ) ) {
			throw new Supplier_Error( 'auth', 'Odaberi način prijave.' );
		}

		if ( 'basic' === $auth && ( '' === trim( (string) ( $input['user'] ?? '' ) ) || '' === (string) ( $input['password'] ?? '' ) ) ) {
			throw new Supplier_Error( 'auth', 'Za prijavu korisnikom upiši ime i lozinku.' );
		}

		if ( 'header' === $auth && ( '' === trim( (string) ( $input['header'] ?? '' ) ) || '' === trim( (string) ( $input['token'] ?? '' ) ) ) ) {
			throw new Supplier_Error( 'auth', 'Za ključ u zaglavlju upiši ime zaglavlja i ključ.' );
		}

		return array(
			'auth'     => $auth,
			'user'     => trim( (string) ( $input['user'] ?? '' ) ),
			'password' => (string) ( $input['password'] ?? '' ),
			'header'   => trim( (string) ( $input['header'] ?? '' ) ),
			'token'    => trim( (string) ( $input['token'] ?? '' ) ),
		);
	}

	/**
	 * @param array<string, string> $input
	 * @return array<string, string>
	 */
	private static function ftp( array $input ): array {
		$host = strtolower( trim( (string) ( $input['host'] ?? '' ) ) );
		$port = trim( (string) ( $input['port'] ?? '' ) );
		$port = '' === $port ? 22 : (int) $port;
		$user = trim( (string) ( $input['user'] ?? '' ) );
		$path = trim( (string) ( $input['catalog_path'] ?? '' ) );

		if ( '' === $host || str_contains( $host, '/' ) || str_contains( $host, ' ' ) ) {
			throw new Supplier_Error( 'host', 'Upiši poslužitelj, bez adrese i putanje.' );
		}

		if ( $port < 1 || $port > 65535 ) {
			throw new Supplier_Error( 'port', 'Port nije ispravan.' );
		}

		if ( '' === $user || '' === (string) ( $input['password'] ?? '' ) ) {
			throw new Supplier_Error( 'auth', 'Za FTP upiši korisnika i lozinku.' );
		}

		if ( '' === $path ) {
			throw new Supplier_Error( 'url', 'Upiši putanju kataloga.' );
		}

		return array(
			'host'         => $host,
			'port'         => (string) $port,
			'user'         => $user,
			'password'     => (string) $input['password'],
			'catalog_path' => $path,
			'offers_path'  => trim( (string) ( $input['offers_path'] ?? '' ) ),
			'auth'         => '',
			'url'          => '',
			'offers_url'   => '',
		);
	}

	/**
	 * @param array<string, string> $input
	 * @return array{cert: string, key: string, ca: string, auth: string}
	 */
	private static function certificate( array $input ): array {
		if ( '' !== trim( (string) ( $input['cert'] ?? '' ) ) && '' !== trim( (string) ( $input['key'] ?? '' ) ) ) {
			return array(
				'cert' => (string) $input['cert'],
				'key'  => (string) $input['key'],
				'ca'   => (string) ( $input['ca'] ?? '' ),
				'auth' => '',
			);
		}

		$password = (string) ( $input['passphrase'] ?? '' );

		if ( 'pem' === (string) ( $input['cert_mode'] ?? '' ) ) {
			$client = self::file( $input, 'client_file' );
			$key    = self::file( $input, 'key_file' );
			$ca     = self::file( $input, 'ca_file' );

			if ( '' === $client || '' === $key ) {
				throw new Supplier_Error( 'cert_missing', 'Učitaj client.pem i key.pem.' );
			}

			$bundle = Certificate::from_pem( $client, $key, $ca, $password );
		} else {
			$p12 = self::file( $input, 'p12' );

			if ( '' === $p12 ) {
				throw new Supplier_Error( 'cert_missing', 'Učitaj .p12 certifikat i upiši lozinku paketa.' );
			}

			$bundle = Certificate::from_p12( $p12, $password );
		}

		$bundle['auth'] = '';

		return $bundle;
	}

	/**
	 * @param array<string, string> $input
	 */
	private static function file( array $input, string $name ): string {
		$raw = trim( (string) ( $input[ $name ] ?? '' ) );

		if ( '' === $raw ) {
			return '';
		}

		$binary = base64_decode( $raw, true );

		if ( false === $binary || '' === $binary || strlen( $binary ) > 65536 ) {
			throw new Supplier_Error( 'upload', 'Učitana datoteka nije valjana.' );
		}

		return $binary;
	}

	private static function address( string $url, string $label, bool $https ): void {
		$parts = parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new Supplier_Error( 'url', $label . ' nije ispravna.' );
		}

		$scheme  = strtolower( (string) $parts['scheme'] );
		// A client certificate only means something over TLS.
		$allowed = $https ? array( 'https' ) : array( 'https', 'http', 'ftp', 'ftps', 'sftp' );

		if ( ! in_array( $scheme, $allowed, true ) ) {
			throw new Supplier_Error( 'url', $https ? $label . ' mora biti HTTPS.' : $label . ' mora biti HTTPS, HTTP, FTP, FTPS ili SFTP.' );
		}
	}
}
