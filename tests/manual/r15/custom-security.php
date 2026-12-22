<?php
/**
 * R15 own supplier transport security, in the isolated WordPress of korak-r15-security.sh: a login (user and
 * password, header key, client certificate) only over HTTPS, FTPS or SFTP. An http address is read over HTTPS
 * when the server has it (2.1.8); a server with HTTP only gets no login without the source's consent. HTTP answers are served in this
 * process (r10/lib.php), FTP transfers by Net::$seam['ftp']: nothing leaves the sandbox.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require __DIR__ . '/../r10/lib.php';
require_once __DIR__ . '/../p2/local-env.php';
cbc_p2_license( 'business' );
r10_feeds();

r10_xml( 'sec.xml', array_map( static fn( $i ) => array( 'sifra' => 'S-' . $i, 'naziv' => 'Proizvod ' . $i, 'vpc' => (string) ( 10 + $i ), 'grupa' => 'A', 'kolicina' => '3' ), range( 1, 3 ) ) );
$xml = (string) file_get_contents( R10_FEEDS . '/sec.xml' );

// DNS of the test hosts: public, except the private one (SSRF case); no lookup leaves the sandbox.
Net::$seam['resolve'] = static fn( string $host ): array => '10.0.0.5' === $host ? array( '10.0.0.5' ) : array( '93.184.216.34' );

$GLOBALS['sent'] = array();
Net::$seam['sent'] = static function ( string $url, array $options ): void {
	$GLOBALS['sent'][] = array( 'url' => $url, 'auth' => isset( $options[ CURLOPT_USERPWD ] ) || array() !== array_filter( (array) ( $options[ CURLOPT_HTTPHEADER ] ?? array() ), static fn( $h ) => str_starts_with( strtolower( (string) $h ), 'x-key' ) ) );
};
$GLOBALS['ftp'] = array();
Net::$seam['ftp'] = static function ( string $url, array $options ) use ( $xml ): array {
	$GLOBALS['ftp'][] = array( 'url' => $url, 'tls' => CURLUSESSL_ALL === ( $options[ CURLOPT_USE_SSL ] ?? null ), 'login' => isset( $options[ CURLOPT_USERPWD ] ) );

	return ! empty( $GLOBALS['ftp_no_tls'] ) && CURLUSESSL_ALL === ( $options[ CURLOPT_USE_SSL ] ?? null )
		? array( 'status' => 0, 'errno' => 64, 'error' => 'TLS refused', 'body' => '' )
		: array( 'status' => 226, 'errno' => 0, 'error' => '', 'body' => $xml );
};

$http  = 'http://' . R10_HOST . '/sec.xml';
$https = r10_url( 'sec.xml' );
$only  = 'http://only.example.com/sec.xml';
$n     = 0;

// A server with HTTP only: no connection on 443, the file over http (after r10_answer, which answers every request).
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 'only.example.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $pre;
		}

		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME )
			? new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' )
			: r10_answer( false, $args, r10_url( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
	},
	11,
	3
);

// One file per case: a connection saved with an address another one has is that connection.
foreach ( array( 'sec-b', 'sec-h', 'sec-e', 'sec-o', 'only-b', 'only-h', 'only-e', 'sec-s', 'sec-p', 'open' ) as $copy ) {
	copy( R10_FEEDS . '/sec.xml', R10_FEEDS . '/' . $copy . '.xml' );
}

$at = static fn( string $name, string $host = R10_HOST, string $login = '' ): string => 'http://' . $login . $host . '/' . $name . '.xml';

/** Whether any request of the last check went over plain HTTP. */
function r15_plain_sent(): bool {
	return array() !== array_filter( $GLOBALS['sent'], static fn( $s ) => str_starts_with( $s['url'], 'http://' ) );
}

/** Saves a connection and runs its check; the answer, its status and what was sent. */
function r15_save( array $credentials ): array {
	static $n = 0;
	$id               = sprintf( 'c%08x', 0x41 + ( $n++ ) );
	$GLOBALS['sent']  = array();
	$GLOBALS['ftp']   = array();
	$saved            = r10_call( 'POST', '/v1/connections', array( 'supplier' => $id, 'credentials' => array( 'label' => 'Sigurnost' ) + $credentials ) );
	r10_jobs();
	$row = Db::row( 'SELECT id, status, error, message FROM {connections} WHERE supplier = ?', array( $id ) );

	return array( $id, $saved, $row );
}

// --- 1. A login with an http address: read over HTTPS when the server has it; never over plain HTTP. ---
foreach (
	array(
		'korisnik i lozinka (basic)' => array( 'mode' => 'link', 'url' => $at( 'sec-b' ), 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ),
		'ključ u zaglavlju'          => array( 'mode' => 'link', 'url' => $at( 'sec-h' ), 'auth' => 'header', 'header' => 'X-Key', 'token' => 't' ),
		'prijava u adresi'           => array( 'mode' => 'link', 'url' => $at( 'sec-e', R10_HOST, 'u:p@' ), 'auth' => 'embedded' ),
		'cjenik preko HTTP-a'        => array( 'mode' => 'link', 'url' => r10_url( 'sec-o.xml' ), 'offers_url' => $http, 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ),
	) as $label => $credentials
) {
	[ $id, $saved, $row ] = r15_save( $credentials );
	r10_check( 'connected' === ( $row['status'] ?? '' ) && array() !== $GLOBALS['sent'] && ! r15_plain_sent() && $GLOBALS['sent'][0]['auth'], 'HTTP adresa + ' . $label . ': preko HTTPS-a, prijava samo šifrirano', wp_json_encode( array( $row['status'] ?? '', $saved['error'] ?? '', $GLOBALS['sent'] ) ) );
}

foreach (
	array(
		'korisnik i lozinka (basic)' => array( 'mode' => 'link', 'url' => $at( 'only-b', 'only.example.com' ), 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ),
		'ključ u zaglavlju'          => array( 'mode' => 'link', 'url' => $at( 'only-h', 'only.example.com' ), 'auth' => 'header', 'header' => 'X-Key', 'token' => 't' ),
		'prijava u adresi'           => array( 'mode' => 'link', 'url' => $at( 'only-e', 'only.example.com', 'u:p@' ), 'auth' => 'embedded' ),
	) as $label => $credentials
) {
	[ $id, $saved, $row ] = r15_save( $credentials );
	r10_check( 'failed' === ( $row['status'] ?? '' ) && 'insecure' === ( $row['error'] ?? '' ) && str_contains( (string) ( $row['message'] ?? '' ), 'Nešifrirani HTTP' ) && ! r15_plain_sent(), 'poslužitelj samo HTTP + ' . $label . ': bez dozvole ništa preko HTTP-a, jasna poruka', wp_json_encode( array( $row, $GLOBALS['sent'] ), JSON_UNESCAPED_UNICODE ) );
}

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'cert', 'url' => $http, 'p12' => base64_encode( 'x' ), 'passphrase' => 'x' ) );
r10_check( isset( $saved['error'] ) && str_contains( (string) $saved['error'], 'mora biti HTTPS' ) && array() === $GLOBALS['sent'], 'certifikat samo preko HTTPS-a', (string) ( $saved['error'] ?? 'spremljeno' ) );

// --- 2. HTTPS with a login works; a public HTTP source works with a warning. ---
[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => r10_url( 'sec-s.xml' ), 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ) );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['sent'] ) && $GLOBALS['sent'][0]['auth'], 'HTTPS + korisnik i lozinka: povezano, prijava poslana', wp_json_encode( $GLOBALS['sent'] ) );
$secure = $id;
$log    = array_column( r10_log( $id, 0 ), 'event' );
r10_check( ! in_array( 'connection.plain', $log, true ), 'HTTPS bez upozorenja o nešifriranoj vezi', implode( ',', $log ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => $at( 'sec-p' ), 'auth' => 'none' ) );
$log = array_column( r10_log( $id, 0 ), 'event' );
r10_check( 'connected' === ( $row['status'] ?? '' ) && ! r15_plain_sent() && ! in_array( 'connection.plain', $log, true ), 'javni HTTP poslužitelja s HTTPS-om: čita se preko HTTPS-a, bez upozorenja', implode( ',', $log ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => 'http://only.example.com/open.xml', 'auth' => 'none' ) );
$log = array_column( r10_log( $id, 0 ), 'event' );
r10_check( 'connected' === ( $row['status'] ?? '' ) && r15_plain_sent() && ! $GLOBALS['sent'][ count( $GLOBALS['sent'] ) - 1 ]['auth'] && in_array( 'connection.plain', $log, true ), 'javni HTTP bez prijave (poslužitelj samo HTTP): povezano, u logu „Nešifrirana veza”', implode( ',', $log ) );

/** The supplier page as the shop sees it (V1 template), for the unencrypted-connection warning. */
function r15_page( string $supplier ): string {
	ConnectByCode\Suppliers\Sources::save( $supplier, array( 'label' => 'Sigurnost', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => 0, 'catalog_categories' => 0, 'saved_at' => time(), 'import_quantity' => false ) );
	wp_set_current_user( 1 );
	$_GET = array( 'page' => ConnectByCode\Admin\Supplier_Page::PAGE, 'supplier' => $supplier );
	ob_start();
	( new ConnectByCode\Admin\Admin() )->render();

	return (string) ob_get_clean();
}

$warning = 'preuzima se nešifriranom vezom';
$page    = r15_page( $id );
r10_check( str_contains( $page, $warning ) && str_contains( $page, 'cdc-notice--warning' ) && Connections::plain( $id ), 'stranica dobavljača: upozorenje o nešifriranoj vezi (V1 obavijest)', str_contains( $page, $warning ) ? 'prikazano' : 'nema' );
r10_check( ! str_contains( r15_page( $secure ), $warning ) && ! Connections::plain( $secure ), 'HTTPS dobavljač bez upozorenja na stranici', 'ok' );

// --- 3. A connection saved before the rule: nothing is sent, nothing is removed, the shop sees why. ---
$conn = Db::row( 'SELECT id FROM {connections} WHERE supplier = ?', array( $secure ) );
r10_call( 'POST', '/v1/connections/' . $secure . '/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
r10_jobs();
Connections::merge_credentials( (int) $conn['id'], array( 'url' => $only ) );
$GLOBALS['sent'] = array();
$mark            = r10_log_last();
r10_call( 'POST', '/v1/connections/' . $secure . '/catalog' );
r10_jobs();
$after = Db::row( 'SELECT status FROM {connections} WHERE supplier = ?', array( $secure ) );
$cat   = Db::row( 'SELECT status, error, message FROM {catalogs} WHERE connection_id = ?', array( (int) $conn['id'] ) );
$log   = r10_log( $secure, $mark );
$creds = Connections::credentials( Db::row( 'SELECT * FROM {connections} WHERE supplier = ?', array( $secure ) ) );
r10_check( ! r15_plain_sent(), 'spremljena veza s prijavom na poslužitelju samo HTTP: automatsko osvježavanje ništa ne šalje HTTP-om', wp_json_encode( $GLOBALS['sent'] ) );
r10_check( 'insecure' === ( $cat['error'] ?? '' ) && in_array( 'catalog.error', array_column( $log, 'event' ), true ), 'jasna greška kataloga u logu i upozorenju', wp_json_encode( array( $cat, array_column( $log, 'message' ) ), JSON_UNESCAPED_UNICODE ) );
r10_check( null !== $after && 'u' === ( $creds['user'] ?? '' ) && $only === ( $creds['url'] ?? '' ), 'veza i pristupni podaci ostaju (ništa se ne briše)', (string) ( $after['status'] ?? 'nema' ) );

// --- 4. FTP: a login only with TLS (explicit FTPS on 21, implicit on 990); anonymous plain with a warning. ---
[ $id, $saved, $row ] = r15_save( array( 'mode' => 'ftp', 'host' => 'ftp1.example.com', 'port' => '21', 'user' => 'kupac', 'password' => 'p', 'catalog_path' => '/sec.xml' ) );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['ftp'] ) && $GLOBALS['ftp'][0]['tls'] && str_starts_with( $GLOBALS['ftp'][0]['url'], 'ftp://' ), 'FTP s prijavom (port 21): TLS obavezan prije prijave (FTPS)', wp_json_encode( $GLOBALS['ftp'] ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'ftp', 'host' => 'ftp2.example.com', 'port' => '990', 'user' => 'kupac', 'password' => 'p', 'catalog_path' => '/sec.xml' ) );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['ftp'] ) && $GLOBALS['ftp'][0]['tls'] && str_starts_with( $GLOBALS['ftp'][0]['url'], 'ftps://' ), 'FTPS implicitno (port 990)', wp_json_encode( $GLOBALS['ftp'] ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => 'ftps://kupac:p@ftp3.example.com/sec.xml', 'auth' => 'embedded' ) );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['ftp'] ) && $GLOBALS['ftp'][0]['tls'] && $GLOBALS['ftp'][0]['login'], 'adresa ftps:// s prijavom', wp_json_encode( $GLOBALS['ftp'] ) );

$GLOBALS['ftp_no_tls'] = true;
[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => 'ftp://kupac:p@ftp4.example.com/sec.xml', 'auth' => 'embedded' ) );
r10_check( 'failed' === ( $row['status'] ?? '' ) && 'insecure' === ( $row['error'] ?? '' ) && 1 === count( $GLOBALS['ftp'] ) && $GLOBALS['ftp'][0]['tls'], 'FTP poslužitelj bez TLS-a: prijava se ne šalje, jasna poruka', (string) ( $row['message'] ?? '' ) );
$GLOBALS['ftp_no_tls'] = false;

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => 'ftp://ftp5.example.com/sec.xml', 'auth' => 'none' ) );
$log = array_column( r10_log( $id, 0 ), 'event' );
r10_check( 'connected' === ( $row['status'] ?? '' ) && ! $GLOBALS['ftp'][0]['tls'] && ! $GLOBALS['ftp'][0]['login'] && in_array( 'connection.plain', $log, true ), 'anonimni FTP: radi, uz upozorenje', implode( ',', $log ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'ftp', 'host' => 'ftp6.example.com', 'port' => '21', 'user' => 'anonymous', 'password' => 'trgovina@example.com', 'catalog_path' => '/sec.xml' ) );
$log = array_column( r10_log( $id, 0 ), 'event' );
r10_check( 'connected' === ( $row['status'] ?? '' ) && ! $GLOBALS['ftp'][0]['tls'] && in_array( 'connection.plain', $log, true ), 'FTP korisnik anonymous: javni izvor, uz upozorenje', implode( ',', $log ) );

// --- 5. SSRF stays: a private host is refused before any transfer. ---
[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => 'https://10.0.0.5/sec.xml', 'auth' => 'none' ) );
r10_check( 'connected' !== ( $row['status'] ?? '' ), 'privatna adresa i dalje odbijena (SSRF)', wp_json_encode( $row ) );

r10_summary();
