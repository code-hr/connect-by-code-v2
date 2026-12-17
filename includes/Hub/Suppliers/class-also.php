<?php
/**
 * ALSO Croatia. The catalog with purchase prices is one XML link (receiveXML_API) with the customer number
 * and XML password in the query string; every answer is HTTP 200 and a refused login is an <error> element.
 * The sFTP account on paco.also.com adds hourly stock, the Croatian category names and CNet content.
 * The SCI number opens ALSO's datasheets, the source of specifications.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Events;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Size;
use ConnectByCode\Hub\Worker;
use ConnectByCode\Vendor\phpseclib3\Net\SFTP;

defined( 'ABSPATH' ) || exit;

class Also implements Supplier {

	private const XML = 'https://b2b.also.com/invoke/ActDelivery_HTTP.Inbound/receiveXML_API';

	private const XML_PATH = '/invoke/ActDelivery_HTTP.Inbound/receiveXML_API';

	/** Catalog version of ALSO Croatia. */
	private const VERSION = 'xmlhr';

	/** A property no product has: ALSO answers at once, and the answer tells whether the login works. */
	private const PROBE_PROPERTY = 'cbc-provjera-prijave';

	/** ALSO support: more than 5 minutes between two calls of the XML gateway. */
	private const PROBE_EVERY = 301;

	/** Same file and wait the catalog job reuses, so a connect does not call ALSO twice. */
	public const CATALOG_FILE = 'also-catalog.xml';

	public const CATALOG_ENDPOINT = 'receiveXML_API';

	public const CATALOG_TIMEOUT = 900;

	/** Seconds a saved catalog stays fresh. ALSO refuses another download for about an hour. */
	public const CATALOG_FRESH = 3000;

	/** Seconds ALSO keeps the XML gateway closed after a catalog call. */
	public const CATALOG_EVERY = 3600;

	private const SFTP_HOST = 'paco.also.com';

	private const SFTP_PORT = 22;

	private const SFTP_TIMEOUT = 30;

	/** The key paco.also.com:22 shows. Another key means another server: no login goes out. */
	private const SFTP_KEY = 'SHA256:KcIXJY51yxvGq8hAN2oAeE494FhwqRbfZ2LZdcDNn0A';

	/** A file every ALSO sFTP account holds. */
	private const SFTP_PROBE = 'stock.txt';

	private const SHEET = 'https://cby.also.com/cop/product/%s/%s/datasheet.do?language=en';

	/** A well formed product number no catalog has: the answer tells whether ALSO knows the SCI. */
	private const PROBE_PRODUCT = '1000000';

	public function id(): string {
		return 'also';
	}

	public function describe(): array {
		return array(
			'id'         => 'also',
			'label'      => 'ALSO',
			'logo'       => 'also.svg',
			'connection' => 'XML i sFTP',
			'ready'      => true,
			'features'   => array(
				array(
					'icon' => 'dashicons-upload',
					'text' => 'XML i sFTP',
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
				'Zalijepi link na ALSO XML katalog ili upiši broj kupca i lozinku.',
				'Za točnu zalihu, galeriju i opis upiši sFTP pristup, a za specifikacije SCI broj.',
				'Klikni „Poveži”. Server odmah provjerava svaki upisani pristup.',
				'Kad je veza uspostavljena, slijedi odabir kategorija.',
			),
			'fields'     => array(
				array(
					'name'        => 'access',
					'label'       => 'Način prijave',
					'type'        => 'choice',
					'default'     => 'link',
					'description' => 'ALSO šalje link na XML katalog koji nosi broj kupca i lozinku, pa je dovoljno zalijepiti njega.',
					'options'     => array(
						'link'  => array(
							'label'    => 'Link iz ALSO-a',
							'type'     => 'Jedan link',
							'icon'     => 'dashicons-admin-links',
							'features' => array(
								array(
									'icon' => 'dashicons-media-code',
									'text' => 'receiveXML_API',
								),
								array(
									'icon' => 'dashicons-update',
									'text' => 'Automatsko čitanje prijave',
								),
							),
						),
						'login' => array(
							'label'    => 'Broj kupca i lozinka',
							'type'     => 'Ručni unos',
							'icon'     => 'dashicons-admin-users',
							'features' => array(
								array(
									'icon' => 'dashicons-admin-users',
									'text' => 'Broj kupca',
								),
								array(
									'icon' => 'dashicons-admin-network',
									'text' => 'Lozinka za XML',
								),
							),
						),
					),
				),
				array(
					'name'        => 'link',
					'label'       => 'Link na ALSO XML',
					'type'        => 'password',
					'show_when'   => 'link',
					'required'    => true,
					'description' => 'Zalijepi cijeli link koji počinje s https://b2b.also.com/invoke/. Server ga čuva šifrirano.',
				),
				array(
					'name'        => 'customer',
					'label'       => 'Broj kupca',
					'type'        => 'text',
					'show_when'   => 'login',
					'required'    => true,
					'description' => 'Broj kupca u ALSO-u, u linku je to j_u.',
				),
				array(
					'name'        => 'password',
					'label'       => 'Lozinka za XML',
					'type'        => 'password',
					'show_when'   => 'login',
					'required'    => true,
					'description' => 'Lozinka za XML katalog, u linku je to j_p.',
				),
				array(
					'name'        => 'extras',
					'label'       => 'sFTP i tehnički listovi (neobavezno)',
					'type'        => 'note',
					'description' => 'sFTP donosi točnu zalihu, hrvatske nazive kategorija, galeriju slika i opis. SCI broj otvara specifikacije s ALSO tehničkih listova.',
				),
				array(
					'name'        => 'sftp_user',
					'label'       => 'sFTP korisničko ime',
					'type'        => 'text',
					'description' => 'Korisničko ime za paco.also.com.',
				),
				array(
					'name'        => 'sftp_password',
					'label'       => 'sFTP lozinka',
					'type'        => 'password',
					'description' => 'Lozinka za paco.also.com.',
				),
				array(
					'name'        => 'sci',
					'label'       => 'SCI broj',
					'type'        => 'text',
					'description' => 'SCI broj iz ALSO-a, 16 znamenki.',
				),
			),
		);
	}

	public function prepare( array $input ): array {
		$login = match ( (string) ( $input['access'] ?? '' ) ) {
			'link'  => self::from_link( (string) ( $input['link'] ?? '' ) ),
			'login' => array(
				'customer' => trim( (string) ( $input['customer'] ?? '' ) ),
				'password' => (string) ( $input['password'] ?? '' ),
				'version'  => self::VERSION,
			),
			default => throw new Supplier_Error( 'access', 'Odaberi način prijave: link iz ALSO-a ili broj kupca i lozinku.' ),
		};

		if ( '' === $login['customer'] || '' === $login['password'] ) {
			throw new Supplier_Error( 'login_missing', 'Upiši ALSO broj kupca i lozinku za XML.' );
		}

		if ( ! ctype_digit( $login['customer'] ) ) {
			throw new Supplier_Error( 'customer', 'Broj kupca u ALSO-u ima samo znamenke. Provjeri ga.' );
		}

		$sftp_user     = trim( (string) ( $input['sftp_user'] ?? '' ) );
		$sftp_password = (string) ( $input['sftp_password'] ?? '' );
		$sci           = (string) preg_replace( '/\s+/', '', (string) ( $input['sci'] ?? '' ) );

		if ( ( '' === $sftp_user ) !== ( '' === $sftp_password ) ) {
			throw new Supplier_Error( 'sftp_missing', 'Za sFTP upiši i korisničko ime i lozinku, ili ostavi oba polja prazna.' );
		}

		if ( '' !== $sci && ! ctype_digit( $sci ) ) {
			throw new Supplier_Error( 'sci', 'SCI broj ima samo znamenke. Provjeri ga.' );
		}

		return array(
			'credentials' => $login + array(
				'sftp_user'     => $sftp_user,
				'sftp_password' => $sftp_password,
				'sci'           => $sci,
			),
			'expires_at'  => 0,
		);
	}

	/**
	 * The catalog download is the XML login check. A separate probe would be a second call, and ALSO
	 * answers 5xx when two calls arrive in a row. sFTP and the SCI stay, on their own servers.
	 *
	 * @param array<string, string> $credentials
	 */
	public function check( array $credentials, int $connection = 0 ): void {
		if ( $connection > 0 ) {
			$path     = Files::path( $connection, self::CATALOG_FILE );
			$customer = (string) ( $credentials['customer'] ?? '' );
			$marked   = $path . '.customer';
			$saved    = is_file( $marked ) ? trim( (string) file_get_contents( $marked ) ) : '';
			$fresh    = '' !== $customer && $saved === $customer && is_file( $path ) && (int) filemtime( $path ) > time() - self::CATALOG_FRESH;

			if ( ! $fresh && '' !== $customer && '' === $saved && is_file( $path ) && (int) filemtime( $path ) > time() - self::CATALOG_FRESH ) {
				file_put_contents( $marked, $customer );
				$fresh = true;
			}

			// The account's hourly XML is the login check. While its interval runs, or the license, the move
			// from the old hub or a call under way holds it, the regulator's Retry_Later says which and when;
			// the queue starts the check on time without using an attempt.
			if ( ! $fresh ) {
				Calls::run( self::catalog_call( $credentials ), fn (): int => $this->download_catalog( $credentials, $path, self::CATALOG_TIMEOUT ) );

				file_put_contents( $marked, $customer );
			}
		} else {
			$response = Calls::run(
				Calls::call( 'also', $credentials, 'probe', self::PROBE_EVERY ),
				static fn (): array => Net::get( self::url( $credentials, self::PROBE_PROPERTY ), array(), 30 )
			);

			self::transport( $response['errno'] );
			self::status( $response['status'] );
			self::answer( $response['body'] );

			if ( ! str_contains( $response['body'], '<productSet' ) && ! str_contains( $response['body'], '<RecroKatalog' ) ) {
				throw new Supplier_Error( 'unexpected', 'ALSO je vratio neočekivan odgovor.', true );
			}
		}

		if ( self::has_sftp( $credentials ) ) {
			$found = Calls::run(
				self::sftp_call( $credentials ),
				function () use ( $credentials ): bool {
					$sftp  = $this->sftp( $credentials );
					$found = false !== $sftp->stat( self::SFTP_PROBE );

					$sftp->disconnect();

					return $found;
				}
			);

			if ( ! $found ) {
				throw new Supplier_Error( 'sftp_files', 'Na ALSO sFTP-u nema datoteke stock.txt. Zamoli ALSO da ti uključi izvoz zalihe i CNet podataka.' );
			}
		}

		if ( '' !== ( $credentials['sci'] ?? '' ) ) {
			$this->probe_sheets( $credentials, $connection );
		}
	}

	/**
	 * The SCI number only adds datasheets (specifications): its answer never fails the connection. The XML
	 * catalog, prices and stock work without it; a refusal or an outage is kept as a note and the
	 * specification job tries again within the regulator.
	 *
	 * @param array<string, string> $credentials
	 */
	private function probe_sheets( array $credentials, int $connection ): void {
		try {
			$this->datasheet( $credentials, self::PROBE_PRODUCT, 20 );
		} catch ( Retry_Later $later ) {
			return;
		} catch ( Supplier_Error $error ) {
			if ( $connection > 0 ) {
				Events::add( $connection, 'connection.partial', Calls::explained( 'Tehnički listovi (SCI): ' . $error->getMessage() . ' Katalog, cijene i zalihe rade; specifikacije čekaju.' ), $error->reason );
			}
		}
	}

	/**
	 * @param array<string, string> $credentials
	 */
	public static function has_sftp( array $credentials ): bool {
		return '' !== ( $credentials['sftp_user'] ?? '' ) && '' !== ( $credentials['sftp_password'] ?? '' );
	}

	/**
	 * The XML gateway's call: one catalog an hour per ALSO customer, whoever asks.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, mixed>
	 */
	public static function catalog_call( array $credentials ): array {
		return Calls::call( 'also', $credentials, self::CATALOG_ENDPOINT, self::CATALOG_EVERY );
	}

	/**
	 * Seconds until the XML gateway opens again. Zero when the next call may start.
	 *
	 * @param array<string, string> $credentials
	 */
	public static function catalog_wait( array $credentials ): int {
		return Calls::wait( self::catalog_call( $credentials ) );
	}

	/**
	 * One sFTP session of the account, on ALSO's own server; no interval is confirmed for it.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, mixed>
	 */
	public static function sftp_call( array $credentials ): array {
		return Calls::call( 'also', $credentials, 'sftp', 0, 'sftp:' . strtolower( trim( (string) ( $credentials['sftp_user'] ?? '' ) ) ) );
	}

	/**
	 * Whether the downloaded XML is this account's: its mark names the customer number. A file from before
	 * the marks (none) counts as the connection's own.
	 *
	 * @param array<string, string> $credentials
	 */
	public static function owns( string $path, array $credentials ): bool {
		$marked = $path . '.customer';

		return ! is_file( $marked ) || trim( (string) file_get_contents( $marked ) ) === (string) ( $credentials['customer'] ?? '' );
	}

	public static function busy_message( int $wait ): string {
		return sprintf(
			'ALSO prima jedan XML katalog na sat. Preuzimanje kreće automatski za %1$d min (u %2$s).',
			max( 1, (int) ceil( $wait / 60 ) ),
			wp_date( 'H:i', time() + max( 1, $wait ) )
		);
	}

	/**
	 * The whole XML catalog straight to disk. ALSO prepares it for about a minute before the first byte.
	 *
	 * @param array<string, string> $credentials
	 * @return int Bytes received.
	 * @throws Supplier_Error
	 */
	public function download_catalog( array $credentials, string $path, int $timeout = self::CATALOG_TIMEOUT ): int {
		$part = $path . '.part';

		try {
			$response = Net::download( self::url( $credentials, 'all' ), $part, array( CURLOPT_HTTPHEADER => array( 'Accept: application/xml, text/xml' ) ), $timeout );

			self::transport( $response['errno'] );
			self::status( $response['status'] );

			$head = (string) file_get_contents( $part, false, null, 0, 4096 );

			self::answer( $head );

			if ( ! str_contains( $head, '<RecroKatalog' ) ) {
				throw new Supplier_Error( 'unexpected', 'ALSO je vratio prazan ili neočekivan katalog.', true );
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
	 * sFTP files in one session. A .zip arrives unpacked, as its text file.
	 *
	 * @param array<string, string> $credentials
	 * @param array<string, string> $files Remote name => local path.
	 * @return array<string, string> Remote names that did not come => reason (missing, denied, unknown).
	 * @throws Supplier_Error
	 */
	public function download_files( array $credentials, array $files ): array {
		return Calls::run( self::sftp_call( $credentials ), fn (): array => $this->transfer( $credentials, $files ) );
	}

	/**
	 * @param array<string, string> $credentials
	 * @param array<string, string> $files
	 * @return array<string, string>
	 * @throws Supplier_Error
	 */
	private function transfer( array $credentials, array $files ): array {
		$sftp    = $this->sftp( $credentials );
		$missing = array();

		try {
			foreach ( $files as $remote => $path ) {
				$part = $path . '.part';

				try {
					$ok = self::fetch( $sftp, $remote, $part );
				} catch ( Supplier_Error $error ) {
					if ( is_file( $part ) ) {
						unlink( $part );
					}

					throw $error;
				}

				if ( ! $ok ) {
					if ( is_file( $part ) ) {
						unlink( $part );
					}

					if ( $sftp->isConnected() && false === $sftp->stat( $remote ) ) {
						$missing[ $remote ] = self::absence( (string) $sftp->getLastSFTPError() );
						continue;
					}

					throw new Supplier_Error( 'supplier_offline', 'ALSO sFTP je prekinuo prijenos.', true );
				}

				chmod( $part, 0600 );

				if ( str_ends_with( $remote, '.zip' ) ) {
					try {
						self::unzip( $part, $path . '.txt.part' );
					} finally {
						unlink( $part );
					}

					$part = $path . '.txt.part';
				}

				rename( $part, $path );
			}
		} finally {
			$sftp->disconnect();
		}

		return $missing;
	}

	/**
	 * Why the server gave no file, from its sFTP status only (never its message text).
	 */
	private static function absence( string $status ): string {
		if ( str_contains( $status, 'NO_SUCH_FILE' ) ) {
			return 'missing';
		}

		return str_contains( $status, 'PERMISSION_DENIED' ) ? 'denied' : 'unknown';
	}

	/**
	 * One sFTP file to disk within the size limit and the free disk. False when the transfer failed.
	 *
	 * @throws Supplier_Error When the file is too big or does not fit.
	 */
	private static function fetch( SFTP $sftp, string $remote, string $part ): bool {
		$size  = $sftp->filesize( $remote );
		$known = is_numeric( $size ) ? (int) $size : 0;
		$watch = Size::watch( $part );

		Size::ensure( $part, $known );

		// phpseclib cannot be told to stop, so the watch throws out of the transfer.
		$ok = $sftp->get(
			$remote,
			$part,
			0,
			Size::MAX + 1,
			static function ( $offset ) use ( $known, $watch ): void {
				Worker::alive();

				$error = $watch( $known, (int) $offset );

				if ( null !== $error ) {
					throw $error;
				}
			}
		);

		clearstatcache( true, $part );

		if ( $ok && is_file( $part ) && filesize( $part ) > Size::MAX ) {
			throw Size::big();
		}

		return (bool) $ok;
	}

	/**
	 * Datasheet page of one product, or null when ALSO has none.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 */
	public function datasheet( array $credentials, string $product, int $timeout ): ?string {
		$response = Calls::run(
			Calls::call( 'also', $credentials, 'datasheet', 0, 'sci:' . hash( 'sha256', (string) ( $credentials['sci'] ?? '' ) ) ),
			static fn (): array => Net::get( sprintf( self::SHEET, rawurlencode( $product ), rawurlencode( $credentials['sci'] ?? '' ) ), array( CURLOPT_HTTPHEADER => array( 'Accept: text/html' ) ), $timeout )
		);

		self::transport( $response['errno'] );

		// ALSO answers 403 both to an unknown SCI number and to a server it does not let in (its services
		// are limited by hosting), so it is no proof of a wrong number and never locks the secrets.
		if ( 403 === $response['status'] ) {
			throw new Supplier_Error( 'sci_denied', 'ALSO je odbio pristup tehničkim listovima (HTTP 403). Uzrok može biti SCI broj ili ograničenje pristupa s poslužitelja ove trgovine; provjeri ga s ALSO-om.' );
		}

		if ( in_array( $response['status'], array( 400, 404 ), true ) ) {
			return null;
		}

		if ( $response['status'] >= 500 ) {
			throw new Supplier_Error( 'supplier_offline', 'ALSO tehnički listovi javljaju grešku na svom serveru.', true );
		}

		if ( 200 !== $response['status'] ) {
			throw new Supplier_Error( 'unexpected', sprintf( 'ALSO tehnički list vratio je neočekivan odgovor (HTTP %d).', $response['status'] ), true );
		}

		return $response['body'];
	}

	/**
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 */
	private function sftp( array $credentials ): SFTP {
		[ $host, $port, $key ] = self::sftp_server();

		require_once CBC_PATH . 'vendor/autoload.php';

		Calls::guard();

		try {
			$sftp    = new SFTP( $host, $port, self::SFTP_TIMEOUT );
			$offered = Net::fingerprint( (string) $sftp->getServerPublicHostKey() );
		} catch ( \Throwable $error ) {
			throw new Supplier_Error( 'supplier_offline', 'ALSO sFTP se ne javlja.', true );
		}

		if ( '' === $offered ) {
			throw new Supplier_Error( 'supplier_offline', 'ALSO sFTP se ne javlja.', true );
		}

		// Checked before the login goes out: a changed key always stops the connection.
		if ( ! hash_equals( $key, $offered ) ) {
			$sftp->disconnect();

			throw new Supplier_Error( 'sftp_host_key', sprintf( 'ALSO sFTP se predstavio nepoznatim ključem (%s). Veza je prekinuta i pristupni podaci nisu poslani.', $offered ) );
		}

		Calls::sent(); // The login goes to ALSO's server.

		try {
			$logged_in = $sftp->login( $credentials['sftp_user'] ?? '', $credentials['sftp_password'] ?? '' );
		} catch ( \Throwable $error ) {
			throw new Supplier_Error( 'supplier_offline', 'ALSO sFTP se ne javlja.', true );
		}

		if ( ! $logged_in ) {
			if ( ! $sftp->isConnected() ) {
				throw new Supplier_Error( 'supplier_offline', 'ALSO sFTP je prekinuo vezu.', true );
			}

			$sftp->disconnect();

			throw new Supplier_Error( 'sftp_rejected', 'ALSO sFTP nije prihvatio korisničko ime ili lozinku. Provjeri ih.' );
		}

		return $sftp;
	}

	/**
	 * Host, port and key of ALSO's sFTP. Outside production CBC_ALSO_SFTP ("host:port SHA256:…") points
	 * a test at a local server.
	 *
	 * @return array{0: string, 1: int, 2: string}
	 */
	private static function sftp_server(): array {
		if ( defined( 'CBC_ALSO_SFTP' ) && 'production' !== wp_get_environment_type()
			&& preg_match( '/^([a-z0-9.-]+):(\d+) (SHA256:[A-Za-z0-9+\/]{43})$/i', (string) CBC_ALSO_SFTP, $test ) ) {
			return array( $test[1], (int) $test[2], $test[3] );
		}

		return array( self::SFTP_HOST, self::SFTP_PORT, self::SFTP_KEY );
	}

	/**
	 * The text file of an ALSO .zip, which holds exactly one.
	 *
	 * @throws Supplier_Error
	 */
	private static function unzip( string $zip, string $path ): void {
		$archive = new \ZipArchive();

		if ( true !== $archive->open( $zip, \ZipArchive::RDONLY ) ) {
			throw new Supplier_Error( 'unexpected', 'ALSO je poslao oštećenu .zip datoteku.', true );
		}

		try {
			$name = '';

			for ( $index = 0; $index < $archive->numFiles; $index++ ) {
				$entry = (string) $archive->getNameIndex( $index );

				if ( str_ends_with( strtolower( $entry ), '.txt' ) ) {
					$name = $entry;
					break;
				}
			}

			$source = '' === $name ? false : $archive->getStream( $name );

			if ( false === $source ) {
				throw new Supplier_Error( 'unexpected', 'U ALSO .zip datoteci nema tekstualne datoteke.', true );
			}

			$stat = $archive->statName( $name );

			Size::ensure( $path, is_array( $stat ) ? (int) ( $stat['size'] ?? 0 ) : 0 );
			Size::unpack( $source, $path, (int) filesize( $zip ) );
		} finally {
			$archive->close();
		}
	}

	/**
	 * Login from a receiveXML_API link.
	 *
	 * @return array{customer: string, password: string, version: string}
	 * @throws Supplier_Error
	 */
	private static function from_link( string $link ): array {
		$parts = parse_url( trim( $link ) );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';

		if ( 'b2b.also.com' !== $host || 0 !== strcasecmp( (string) ( $parts['path'] ?? '' ), self::XML_PATH ) ) {
			throw new Supplier_Error( 'link', 'Zalijepi link koji počinje s https://b2b.also.com/invoke/ i završava s receiveXML_API, uz j_u i j_p.' );
		}

		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		$customer = is_string( $query['j_u'] ?? null ) ? trim( $query['j_u'] ) : '';
		$password = is_string( $query['j_p'] ?? null ) ? $query['j_p'] : '';
		$version  = is_string( $query['o_ver'] ?? null ) ? strtolower( trim( $query['o_ver'] ) ) : '';

		if ( '' === $customer || '' === $password ) {
			throw new Supplier_Error( 'login_missing', 'U linku nedostaju j_u i j_p. Zalijepi cijeli link iz ALSO-a.' );
		}

		return array(
			'customer' => $customer,
			'password' => $password,
			'version'  => 1 === preg_match( '/^[a-z0-9]{1,16}$/', $version ) ? $version : self::VERSION,
		);
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function url( array $credentials, string $property ): string {
		return self::XML . '?' . http_build_query(
			array(
				'o_ver'      => $credentials['version'] ?? self::VERSION,
				'j_u'        => $credentials['customer'] ?? '',
				'j_p'        => $credentials['password'] ?? '',
				'propertyId' => $property,
			)
		);
	}

	/**
	 * An <error> answer: a refused login, or a property without products, which only the probe asks for.
	 *
	 * @throws Supplier_Error
	 */
	private static function answer( string $head ): void {
		if ( 1 !== preg_match( '#<error>(.*?)(?:</error>|$)#s', $head, $match ) ) {
			return;
		}

		$text = trim( html_entity_decode( strip_tags( $match[1] ), ENT_QUOTES | ENT_XML1, 'UTF-8' ) );

		if ( str_contains( strtolower( $text ), 'login error' ) ) {
			throw new Supplier_Error( 'rejected', 'ALSO nije prihvatio broj kupca ili lozinku za XML. Provjeri ih ili zalijepi novi link iz ALSO-a.' );
		}

		if ( str_contains( $text, self::PROBE_PROPERTY ) ) {
			return;
		}

		throw new Supplier_Error( 'unexpected', 'ALSO je javio grešku u katalogu: ' . mb_substr( $text, 0, 160 ), true );
	}

	/**
	 * @throws Supplier_Error When the call got no HTTP answer.
	 */
	private static function transport( int $errno ): void {
		if ( 0 === $errno ) {
			return;
		}

		if ( CURLE_OPERATION_TIMEDOUT === $errno ) {
			throw new Supplier_Error( 'supplier_offline', 'ALSO predugo šalje podatke.', true );
		}

		throw new Supplier_Error( 'supplier_offline', 'ALSO se ne javlja.', true );
	}

	/**
	 * @throws Supplier_Error For every status other than 200.
	 */
	private static function status( int $status ): void {
		if ( 404 === $status ) {
			throw new Supplier_Error( 'not_found', 'ALSO ne pronalazi ovu uslugu. Javi nam se, provjerit ćemo adresu.' );
		}

		if ( $status >= 500 ) {
			throw new Supplier_Error( 'supplier_busy', self::busy_message( self::CATALOG_EVERY ), true );
		}

		if ( 200 !== $status ) {
			throw new Supplier_Error( 'unexpected', sprintf( 'ALSO je vratio neočekivan odgovor (HTTP %d).', $status ) );
		}
	}
}
