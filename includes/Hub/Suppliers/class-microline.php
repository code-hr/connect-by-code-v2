<?php
/**
 * Microline MOL reports (ASHX) over HTTPS GET, customer code and web password in the query string.
 * Every answer is HTTP 200: <result> holds a refused login, <warning> an item Microline has no data for.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Net;

defined( 'ABSPATH' ) || exit;

class Microline implements Supplier {

	private const HOST = 'www.microline.hr';

	private const REPORT = '/Microline.Screen.Report_Microline.Screen.Report.%s.ashx';

	/** Microline refuses shorter passwords before it looks at the account. */
	private const MIN_PASSWORD = 5;

	/** An item key no catalog uses: the answer tells whether the login works, without product data. */
	private const PROBE_ITEM = 'cbc-provjera-prijave';

	/**
	 * Report => root element the answer must hold.
	 *
	 * @var array<string, string>
	 */
	private const ROOTS = array(
		'ItemListAndData' => '<items',
		'PriceList'       => '<priceList',
	);

	public function id(): string {
		return 'microline';
	}

	public function describe(): array {
		return array(
			'id'         => 'microline',
			'label'      => 'Microline',
			'logo'       => 'microline.svg',
			'connection' => 'XML web servis',
			'ready'      => true,
			'features'   => array(
				array(
					'icon' => 'dashicons-admin-network',
					'text' => 'XML web servis',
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
				'Odaberi način prijave: link iz Microlinea ili šifra kupca i lozinka.',
				'Zalijepi cijeli link na ItemListAndData ili PriceList, zajedno s customerKey i password.',
				'Klikni „Poveži”. Server odmah provjerava prijavu na Microline.',
				'Kad je veza uspostavljena, slijedi odabir kategorija.',
			),
			'fields'     => array(
				array(
					'name'        => 'access',
					'label'       => 'Način prijave',
					'type'        => 'choice',
					'default'     => 'link',
					'description' => 'Microline šalje dva linka, za katalog i za cjenik. Oba nose istu šifru kupca i lozinku, pa je dovoljan jedan.',
					'options'     => array(
						'link'  => array(
							'label'    => 'Link iz Microlinea',
							'type'     => 'Jedan link',
							'icon'     => 'dashicons-admin-links',
							'features' => array(
								array(
									'icon' => 'dashicons-media-code',
									'text' => 'ItemListAndData ili PriceList',
								),
								array(
									'icon' => 'dashicons-update',
									'text' => 'Automatsko čitanje prijave',
								),
							),
						),
						'login' => array(
							'label'    => 'Šifra kupca i lozinka',
							'type'     => 'Ručni unos',
							'icon'     => 'dashicons-admin-users',
							'features' => array(
								array(
									'icon' => 'dashicons-admin-users',
									'text' => 'Šifra kupca',
								),
								array(
									'icon' => 'dashicons-admin-network',
									'text' => 'Lozinka za microline.hr',
								),
							),
						),
					),
				),
				array(
					'name'        => 'link',
					'label'       => 'Link na Microline XML',
					'type'        => 'password',
					'show_when'   => 'link',
					'required'    => true,
					'description' => 'Zalijepi cijeli link koji počinje s https://www.microline.hr/Microline.Screen.Report. Server ga čuva šifrirano.',
				),
				array(
					'name'        => 'customer_key',
					'label'       => 'Šifra kupca',
					'type'        => 'text',
					'show_when'   => 'login',
					'required'    => true,
					'description' => 'Kratica kupca u Microlineu (customerKey).',
				),
				array(
					'name'        => 'password',
					'label'       => 'Lozinka',
					'type'        => 'password',
					'show_when'   => 'login',
					'required'    => true,
					'description' => 'Ista lozinka kojom se prijavljuješ na microline.hr.',
				),
			),
		);
	}

	public function prepare( array $input ): array {
		$credentials = match ( (string) ( $input['access'] ?? '' ) ) {
			'link'  => self::from_link( (string) ( $input['link'] ?? '' ) ),
			'login' => array(
				'customer_key' => trim( (string) ( $input['customer_key'] ?? '' ) ),
				'password'     => (string) ( $input['password'] ?? '' ),
			),
			default => throw new Supplier_Error( 'access', 'Odaberi način prijave: link iz Microlinea ili šifru kupca i lozinku.' ),
		};

		if ( '' === $credentials['customer_key'] || '' === $credentials['password'] ) {
			throw new Supplier_Error( 'login_missing', 'Upiši Microline šifru kupca i lozinku.' );
		}

		if ( mb_strlen( $credentials['password'] ) < self::MIN_PASSWORD ) {
			throw new Supplier_Error( 'password_short', 'Microline lozinka ima najmanje 5 znakova. Provjeri je.' );
		}

		return array(
			'credentials' => $credentials,
			'expires_at'  => 0,
		);
	}

	/**
	 * Item data for a key no catalog has: about 0.3 s, and the answer says whether the login works.
	 */
	public function check( array $credentials ): void {
		$response = Calls::run(
			Calls::call( 'microline', $credentials, 'ItemData' ),
			static fn (): array => Net::get( self::url( $credentials, 'ItemData', array( 'itemKey' => self::PROBE_ITEM ) ), array(), 60 )
		);

		self::transport( $response['errno'] );
		self::status( $response['status'] );
		self::answer( $response['body'] );

		if ( ! str_contains( $response['body'], '<warning' ) && ! str_contains( $response['body'], '<item' ) ) {
			throw new Supplier_Error( 'unexpected', 'Microline je vratio neočekivan odgovor.', true );
		}
	}

	/**
	 * One report straight to disk. The file appears only when it holds the expected list.
	 *
	 * @param array<string, string> $credentials
	 * @return int Bytes received.
	 * @throws Supplier_Error
	 */
	public function download( array $credentials, string $report, string $path, int $timeout ): int {
		$part = $path . '.part';

		try {
			$response = Net::download( self::url( $credentials, $report ), $part, array(), $timeout );

			self::transport( $response['errno'] );
			self::status( $response['status'] );

			$head = (string) file_get_contents( $part, false, null, 0, 4096 );

			self::answer( $head );

			if ( ! str_contains( $head, self::ROOTS[ $report ] ) ) {
				throw new Supplier_Error( 'unexpected', 'Microline je vratio prazan ili neočekivan popis.', true );
			}
		} catch ( Supplier_Error $error ) {
			if ( is_file( $part ) ) {
				unlink( $part );
			}

			throw $error;
		}

		rename( $part, $path );

		return $response['bytes'];
	}

	/**
	 * One item's details (ItemData): its specification rows as Microline writes them (name and HTML value)
	 * and every field of the answer by its path (Source_Fields::data() gives their ids under the per item
	 * source). The answer names no item key: the item is the one asked for.
	 *
	 * @param array<string, string> $credentials
	 * @return array{properties: list<array{0: string, 1: string}>, paths: array<string, string|list<string>>}|null Null when Microline has no data for the item.
	 * @throws Supplier_Error
	 */
	public function item_data( array $credentials, string $item, int $timeout ): ?array {
		$response = Calls::run(
			Calls::call( 'microline', $credentials, 'ItemData' ),
			static fn (): array => Net::get( self::url( $credentials, 'ItemData', array( 'itemKey' => $item, 'extraInfo' => 'true' ) ), array(), $timeout )
		);

		self::transport( $response['errno'] );
		self::status( $response['status'] );
		self::answer( $response['body'] );

		if ( str_contains( substr( $response['body'], 0, 200 ), '<warning' ) ) {
			return null;
		}

		$document = new \DOMDocument();

		if ( \ConnectByCode\Hub\Xml::dtd( $response['body'] ) || ! $document->loadXML( $response['body'], LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			throw new Supplier_Error( 'unexpected', 'Microline je vratio nečitljive podatke o artiklu.', true );
		}

		$properties = array();

		foreach ( $document->getElementsByTagName( 'property' ) as $property ) {
			$name  = '';
			$value = '';

			foreach ( $property->childNodes as $child ) {
				if ( $child instanceof \DOMElement && 'name' === $child->localName ) {
					$name = trim( $child->textContent );
				} elseif ( $child instanceof \DOMElement && 'value' === $child->localName ) {
					$value = trim( $child->textContent );
				}
			}

			$properties[] = array( $name, $value );
		}

		return array(
			'properties' => $properties,
			'paths'      => null === $document->documentElement ? array() : Source_Fields::paths( $document->documentElement ),
		);
	}

	/**
	 * Login from an ItemListAndData, PriceList or ItemData link.
	 *
	 * @return array{customer_key: string, password: string}
	 * @throws Supplier_Error
	 */
	private static function from_link( string $link ): array {
		$parts = parse_url( trim( $link ) );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';

		if ( ! in_array( $host, array( self::HOST, 'microline.hr' ), true )
			|| 1 !== preg_match( '#^/Microline\.Screen\.Report_Microline\.Screen\.Report\.(?:ItemListAndData|PriceList|ItemData)\.ashx$#i', (string) ( $parts['path'] ?? '' ) ) ) {
			throw new Supplier_Error( 'link', 'Zalijepi link koji počinje s https://www.microline.hr/Microline.Screen.Report i završava s ItemListAndData.ashx ili PriceList.ashx, uz šifru kupca i lozinku.' );
		}

		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		$query    = array_change_key_case( $query, CASE_LOWER );
		$key      = is_string( $query['customerkey'] ?? null ) ? trim( $query['customerkey'] ) : '';
		$password = is_string( $query['password'] ?? null ) ? $query['password'] : '';

		if ( '' === $key || '' === $password ) {
			throw new Supplier_Error( 'login_missing', 'U linku nedostaju customerKey i password. Zalijepi cijeli link iz Microlinea.' );
		}

		return array(
			'customer_key' => $key,
			'password'     => $password,
		);
	}

	/**
	 * @param array<string, string> $credentials
	 * @param array<string, string> $extra
	 */
	private static function url( array $credentials, string $report, array $extra = array() ): string {
		return 'https://' . self::HOST . sprintf( self::REPORT, $report ) . '?' . http_build_query(
			array(
				'customerKey' => $credentials['customer_key'] ?? '',
				'password'    => $credentials['password'] ?? '',
			) + $extra
		);
	}

	/**
	 * A <result> answer is a refused login. Its text names the customer code, so it is not passed on as is.
	 *
	 * @throws Supplier_Error
	 */
	private static function answer( string $head ): void {
		if ( 1 !== preg_match( '#^\s*(?:<\?xml[^>]*\?>\s*)?<result>(.*?)(?:</result>|$)#s', $head, $match ) ) {
			return;
		}

		$text  = trim( html_entity_decode( strip_tags( $match[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
		$lower = mb_strtolower( $text );

		if ( str_contains( $lower, 'pokušaj' ) || str_contains( $lower, 'zaključan' ) ) {
			throw new Supplier_Error( 'locked', 'Microline je privremeno zaključao prijavu nakon više pogrešnih pokušaja. Pričekaj sat vremena pa provjeri lozinku.' );
		}

		if ( str_contains( $lower, 'kupac' ) ) {
			throw new Supplier_Error( 'rejected', 'Microline ne pronalazi aktivnog kupca s tom šifrom. Provjeri šifru kupca ili zalijepi novi link iz Microlinea.' );
		}

		if ( str_contains( $lower, 'lozink' ) ) {
			throw new Supplier_Error( 'rejected', 'Microline nije prihvatio lozinku. Provjeri je ili zalijepi novi link iz Microlinea.' );
		}

		throw new Supplier_Error( 'rejected', trim( 'Microline je odbio prijavu. ' . preg_replace( "/'[^']*'/u", '', $text ) ) );
	}

	/**
	 * @throws Supplier_Error When the call got no HTTP answer.
	 */
	private static function transport( int $errno ): void {
		if ( 0 === $errno ) {
			return;
		}

		if ( CURLE_OPERATION_TIMEDOUT === $errno ) {
			throw new Supplier_Error( 'supplier_offline', 'Microline predugo šalje podatke.', true );
		}

		throw new Supplier_Error( 'supplier_offline', 'Microline se ne javlja.', true );
	}

	/**
	 * @throws Supplier_Error For every status other than 200.
	 */
	private static function status( int $status ): void {
		if ( 404 === $status ) {
			throw new Supplier_Error( 'not_found', 'Microline ne pronalazi ovu uslugu. Javi nam se, provjerit ćemo adresu.' );
		}

		if ( $status >= 500 ) {
			throw new Supplier_Error( 'supplier_offline', 'Microline javlja grešku na svom serveru.', true );
		}

		if ( 200 !== $status ) {
			throw new Supplier_Error( 'unexpected', sprintf( 'Microline je vratio neočekivan odgovor (HTTP %d).', $status ) );
		}
	}
}
