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
		$exposed            = Custom_File::exposed( $base + self::fields( $input, $mode ) );

		if ( '' !== $exposed ) {
			throw new Supplier_Error( 'url', $exposed );
		}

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
	 * Downloads the whole catalog, then reads its keys from the file.
	 *
	 * @param array<string, string> $credentials
	 */
	public function check( array $credentials, int $connection = 0 ): void {
		if ( $connection <= 0 ) {
			throw new Supplier_Error( 'connection', 'Veza nije spremljena.' );
		}

		$offers = Custom_File::has_offers( $credentials );

		Connections::progress( $connection, 4, 'Provjeravam vezu s dobavljačem…' );

		$path        = Files::path( $connection, Custom_File::CATALOG );
		$catalog_to  = $offers ? 42 : 72;

		Connections::progress( $connection, 8, 'Preuzimam katalog…' );
		Custom_File::pull( $credentials, 'catalog', $path, self::during( $connection, 8, $catalog_to, 'Preuzimam katalog…' ) );
		file_put_contents( Files::path( $connection, Custom_File::FRESH ), '1' );
		chmod( Files::path( $connection, Custom_File::FRESH ), 0600 );

		Connections::progress( $connection, $offers ? 46 : 78, 'Čitam ključeve kataloga…' );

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
		$keys        = $parsed['keys'];
		$offer_path = '';
		$pair       = array(
			'catalog' => '',
			'offers'  => '',
		);

		if ( $offers ) {
			$offer_path = Files::path( $connection, Custom_File::OFFERS );

			Connections::progress( $connection, 52, 'Preuzimam cijene i zalihe…' );
			Custom_File::pull( $credentials, 'offers', $offer_path, self::during( $connection, 52, 84, 'Preuzimam cijene i zalihe…' ) );
			Connections::progress( $connection, 88, 'Čitam ključeve cijena…' );

			$price = Custom_File::scan(
				$offer_path,
				static function ( array $row ) use ( $codes ): void {
					$codes->add( 1, Custom_File::codes( $row ) );
				}
			);
			$keys = array_values( array_unique( array_merge( $keys, $price['keys'] ) ) );
			sort( $keys );
			$pair = Custom_File::join_pair( $parsed['keys'], $price['keys'], $codes );
		}

		$preview = '' === $pair['catalog']
			? Custom_File::preview( is_array( $first ) ? $first : array() )
			: Custom_File::joined_preview(
				$path,
				$offer_path,
				$pair,
				$codes->of( 1, $pair['offers'] )
			);
		$outline = Custom_File::outline( $path );
		$source  = $outline['source'];

		if ( '' !== $offer_path && is_file( $offer_path ) ) {
			$source = Custom_File::join_source( $source, Custom_File::outline( $offer_path )['source'] );
		}

		$codes->clear();

		Connections::progress( $connection, 96, 'Ključevi su spremni.' );

		$probe = (string) json_encode(
			array(
				'keys'    => $keys,
				'guess'   => Custom_File::guess( $keys, is_array( $first ) ? array_combine( array_map( array( Custom_File::class, 'key' ), array_map( 'strval', array_keys( $first ) ) ), array_map( static fn ( $v ): string => is_scalar( $v ) ? (string) $v : '', array_values( $first ) ) ) : array() ),
				'count'   => $parsed['count'],
				'join'     => '' !== $pair['catalog'] ? $pair : '',
				'preview'  => $preview,
				'source'   => $source,
				'nests'    => $outline['nests'],
				'all_keys' => true,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		Connections::merge_credentials( $connection, array( 'probe' => $probe ) );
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

	/**
	 * The login part of the input as exposed() reads it, before the certificate or login is checked.
	 *
	 * @param array<string, string> $input
	 * @return array<string, string>
	 */
	private static function fields( array $input, string $mode ): array {
		return 'cert' === $mode ? array() : array(
			'auth'   => (string) ( $input['auth'] ?? 'embedded' ),
			'user'   => trim( (string) ( $input['user'] ?? '' ) ),
			'header' => trim( (string) ( $input['header'] ?? '' ) ),
		);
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
