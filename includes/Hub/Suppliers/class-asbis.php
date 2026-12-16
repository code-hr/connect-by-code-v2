<?php
/**
 * ASBIS (IT4Profit) XML feed: ProductList and PriceAvail over HTTPS, login in the query string.
 * Wrong login: ProductList answers 403, PriceAvail answers 500 with a JSON body.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Size;

defined( 'ABSPATH' ) || exit;

class Asbis implements Supplier {

	private const HOST = 'services.it4profit.com';

	/** Croatian ASBIS company and texts, as in the links ASBIS sends to Croatian partners. */
	private const LANG = 'hr';

	private const COMPANY = '709';

	/**
	 * File => root element the answer must hold.
	 *
	 * @var array<string, string>
	 */
	private const ROOTS = array(
		'ProductList.xml' => '<ProductCatalog',
		'PriceAvail.xml'  => '<CONTENT',
	);

	public function id(): string {
		return 'asbis';
	}

	public function describe(): array {
		return array(
			'id'         => 'asbis',
			'label'      => 'ASBIS',
			'logo'       => 'asbis.svg',
			'connection' => 'XML feed',
			'ready'      => true,
			'features'   => array(
				array(
					'icon' => 'dashicons-upload',
					'text' => 'XML feed',
				),
				array(
					'icon' => 'dashicons-tag',
					'text' => 'Automatsko mapiranje',
				),
				array(
					'icon' => 'dashicons-update',
					'text' => 'Redovita ažuriranja',
				),
			),
			'steps'      => array(
				'Odaberi način prijave: link iz ASBIS-a ili korisničko ime i lozinka.',
				'Zalijepi cijeli link na ProductList.xml ili PriceAvail.xml, zajedno s USERNAME i PASSWORD.',
				'Klikni „Poveži”. Server odmah provjerava prijavu na ASBIS.',
				'Kad je veza uspostavljena, slijedi odabir kategorija.',
			),
			'fields'     => array(
				array(
					'name'        => 'access',
					'label'       => 'Način prijave',
					'type'        => 'choice',
					'default'     => 'link',
					'description' => 'ASBIS šalje dva linka, za katalog i za cjenik. Oba nose iste pristupne podatke, pa je dovoljan jedan.',
					'options'     => array(
						'link'  => array(
							'label'    => 'Link iz ASBIS-a',
							'type'     => 'Jedan link',
							'icon'     => 'dashicons-admin-links',
							'features' => array(
								array(
									'icon' => 'dashicons-media-code',
									'text' => 'ProductList ili PriceAvail',
								),
								array(
									'icon' => 'dashicons-update',
									'text' => 'Automatsko čitanje prijave',
								),
							),
						),
						'login' => array(
							'label'    => 'Korisničko ime i lozinka',
							'type'     => 'Ručni unos',
							'icon'     => 'dashicons-admin-users',
							'features' => array(
								array(
									'icon' => 'dashicons-admin-users',
									'text' => 'Korisničko ime',
								),
								array(
									'icon' => 'dashicons-admin-network',
									'text' => 'Lozinka',
								),
							),
						),
					),
				),
				array(
					'name'        => 'link',
					'label'       => 'Link na ASBIS XML',
					'type'        => 'password',
					'show_when'   => 'link',
					'required'    => true,
					'description' => 'Zalijepi cijeli link koji počinje s https://services.it4profit.com/product/. Server ga čuva šifrirano.',
				),
				array(
					'name'      => 'username',
					'label'     => 'Korisničko ime',
					'type'      => 'text',
					'show_when' => 'login',
					'required'  => true,
				),
				array(
					'name'        => 'password',
					'label'       => 'Lozinka',
					'type'        => 'password',
					'show_when'   => 'login',
					'required'    => true,
					'description' => 'Pristupni podaci za XML razmjenu iz ASBIS B2B portala.',
				),
			),
		);
	}

	public function prepare( array $input ): array {
		$credentials = match ( (string) ( $input['access'] ?? '' ) ) {
			'link'  => self::from_link( (string) ( $input['link'] ?? '' ) ),
			'login' => array(
				'username' => trim( (string) ( $input['username'] ?? '' ) ),
				'password' => (string) ( $input['password'] ?? '' ),
				'lang'     => self::LANG,
				'company'  => self::COMPANY,
			),
			default => throw new Supplier_Error( 'access', 'Odaberi način prijave: link iz ASBIS-a ili korisničko ime i lozinku.' ),
		};

		if ( '' === $credentials['username'] || '' === $credentials['password'] ) {
			throw new Supplier_Error( 'login_missing', 'Upiši ASBIS korisničko ime i lozinku.' );
		}

		return array(
			'credentials' => $credentials,
			'expires_at'  => 0,
		);
	}

	/**
	 * Headers of the zipped catalog: under a second, and a wrong login gets a clear 403.
	 */
	public function check( array $credentials ): void {
		$response = Calls::run(
			Calls::call( 'asbis', $credentials, 'check' ),
			static fn (): array => Net::get( self::url( $credentials, 'ProductList.xml.zip' ), array( CURLOPT_NOBODY => true ), 60 )
		);

		self::transport( $response['errno'] );
		self::status( $response['status'] );
	}

	/**
	 * One file straight to disk. The zipped catalog is unpacked; the file appears only when it holds the
	 * expected list.
	 *
	 * @param array<string, string> $credentials
	 * @return int Bytes received.
	 * @throws Supplier_Error
	 */
	public function download( array $credentials, string $file, string $path, int $timeout ): int {
		$zipped = 'ProductList.xml' === $file && class_exists( \ZipArchive::class );
		$part   = $path . '.part';
		$packed = $path . '.zip.part';

		try {
			$response = Net::download( self::url( $credentials, $file . ( $zipped ? '.zip' : '' ) ), $zipped ? $packed : $part, array(), $timeout );

			self::transport( $response['errno'] );
			self::status( $response['status'] );

			if ( $zipped ) {
				self::unzip( $packed, $part );
			}

			if ( ! str_contains( (string) file_get_contents( $part, false, null, 0, 4096 ), self::ROOTS[ $file ] ) ) {
				throw new Supplier_Error( 'unexpected', 'ASBIS je vratio prazan ili neočekivan popis.', true );
			}
		} catch ( Supplier_Error $error ) {
			foreach ( array( $part, $packed ) as $leftover ) {
				if ( is_file( $leftover ) ) {
					unlink( $leftover );
				}
			}

			throw $error;
		}

		if ( is_file( $packed ) ) {
			unlink( $packed );
		}

		rename( $part, $path );

		return $response['bytes'];
	}

	/**
	 * Login from a ProductList or PriceAvail link. Language and company code come with it.
	 *
	 * @return array{username: string, password: string, lang: string, company: string}
	 * @throws Supplier_Error
	 */
	private static function from_link( string $link ): array {
		$parts = parse_url( trim( $link ) );

		if ( ! is_array( $parts ) || self::HOST !== strtolower( (string) ( $parts['host'] ?? '' ) )
			|| 1 !== preg_match( '#^/product/([a-z]{2})/(\d+)/(?:ProductList|PriceAvail)\.xml(?:\.zip)?$#i', (string) ( $parts['path'] ?? '' ), $path ) ) {
			throw new Supplier_Error( 'link', 'Zalijepi link koji počinje s https://services.it4profit.com/product/ i završava s ProductList.xml ili PriceAvail.xml, uz korisničko ime i lozinku.' );
		}

		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		$query    = array_change_key_case( $query, CASE_UPPER );
		$username = is_string( $query['USERNAME'] ?? null ) ? trim( $query['USERNAME'] ) : '';
		$password = is_string( $query['PASSWORD'] ?? null ) ? $query['PASSWORD'] : '';

		if ( '' === $username || '' === $password ) {
			throw new Supplier_Error( 'login_missing', 'U linku nedostaju USERNAME i PASSWORD. Zalijepi cijeli link iz ASBIS-a.' );
		}

		return array(
			'username' => $username,
			'password' => $password,
			'lang'     => strtolower( $path[1] ),
			'company'  => $path[2],
		);
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function url( array $credentials, string $file ): string {
		return sprintf(
			'https://%s/product/%s/%s/%s?%s',
			self::HOST,
			rawurlencode( $credentials['lang'] ?? self::LANG ),
			rawurlencode( $credentials['company'] ?? self::COMPANY ),
			$file,
			http_build_query(
				array(
					'USERNAME' => $credentials['username'] ?? '',
					'PASSWORD' => $credentials['password'] ?? '',
				)
			)
		);
	}

	/**
	 * The XML member of the zipped catalog into $target.
	 *
	 * @throws Supplier_Error
	 */
	private static function unzip( string $zip_path, string $target ): void {
		$zip = new \ZipArchive();

		if ( true !== $zip->open( $zip_path ) ) {
			throw new Supplier_Error( 'unexpected', 'ASBIS je poslao oštećenu zip datoteku.', true );
		}

		try {
			$name = '';

			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$entry = (string) $zip->getNameIndex( $i );

				if ( str_ends_with( strtolower( $entry ), '.xml' ) ) {
					$name = $entry;
					break;
				}
			}

			$stream = '' === $name ? false : $zip->getStream( $name );

			if ( false === $stream ) {
				throw new Supplier_Error( 'unexpected', 'U ASBIS zip datoteci nema kataloga.', true );
			}

			$stat = $zip->statName( $name );

			Size::ensure( $target, is_array( $stat ) ? (int) ( $stat['size'] ?? 0 ) : 0 );
			Size::unpack( $stream, $target, (int) filesize( $zip_path ) );
		} finally {
			$zip->close();
		}
	}

	/**
	 * @throws Supplier_Error When the call got no HTTP answer.
	 */
	private static function transport( int $errno ): void {
		if ( 0 === $errno ) {
			return;
		}

		if ( CURLE_OPERATION_TIMEDOUT === $errno ) {
			throw new Supplier_Error( 'supplier_offline', 'ASBIS predugo šalje podatke.', true );
		}

		throw new Supplier_Error( 'supplier_offline', 'ASBIS se ne javlja.', true );
	}

	/**
	 * @throws Supplier_Error For every status other than 200.
	 */
	private static function status( int $status ): void {
		if ( 401 === $status || 403 === $status ) {
			throw new Supplier_Error( 'rejected', 'ASBIS nije prihvatio korisničko ime i lozinku. Provjeri ih ili zalijepi novi link iz ASBIS-a.' );
		}

		if ( 404 === $status ) {
			throw new Supplier_Error( 'not_found', 'ASBIS ne pronalazi popis za ovaj račun. Provjeri jezik i šifru tvrtke u linku.' );
		}

		if ( 500 === $status ) {
			throw new Supplier_Error( 'supplier_offline', 'ASBIS javlja grešku (HTTP 500). Isti odgovor dolazi i uz pogrešnu prijavu, pa provjeri korisničko ime i lozinku.', true );
		}

		if ( $status > 500 ) {
			throw new Supplier_Error( 'supplier_offline', 'ASBIS javlja grešku na svom serveru.', true );
		}

		if ( 200 !== $status ) {
			throw new Supplier_Error( 'unexpected', sprintf( 'ASBIS je vratio neočekivan odgovor (HTTP %d).', $status ) );
		}
	}
}
