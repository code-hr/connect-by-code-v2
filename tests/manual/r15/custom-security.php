<?php
/**
 * R15 own supplier transport security, in the isolated WordPress of korak-r15-security.sh: a login (user and
 * password, header key, client certificate) only over HTTPS, FTPS or SFTP. HTTP answers are served in this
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
$n     = 0;

/** Saves a connection and runs its check; the answer, its status and what was sent. */
function r15_save( array $credentials ): array {
	global $n;
	$id               = sprintf( 'c%08x', 0x41 + ( $n++ ) );
	$GLOBALS['sent']  = array();
	$GLOBALS['ftp']   = array();
	$saved            = r10_call( 'POST', '/v1/connections', array( 'supplier' => $id, 'credentials' => array( 'label' => 'Sigurnost' ) + $credentials ) );
	r10_jobs();
	$row = Db::row( 'SELECT id, status, error, message FROM {connections} WHERE supplier = ?', array( $id ) );

	return array( $id, $saved, $row );
}

// --- 1. A login over plain HTTP is refused at saving, before any request. ---
foreach (
	array(
		'korisnik i lozinka (basic)' => array( 'mode' => 'link', 'url' => $http, 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ),
		'ključ u zaglavlju'          => array( 'mode' => 'link', 'url' => $http, 'auth' => 'header', 'header' => 'X-Key', 'token' => 't' ),
		'prijava u adresi'           => array( 'mode' => 'link', 'url' => 'http://u:p@' . R10_HOST . '/sec.xml', 'auth' => 'embedded' ),
		'cjenik preko HTTP-a'        => array( 'mode' => 'link', 'url' => $https, 'offers_url' => $http, 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ),
	) as $label => $credentials
) {
	[ $id, $saved, $row ] = r15_save( $credentials );
	r10_check( isset( $saved['error'] ) && str_contains( (string) $saved['error'], 'nešifrirani HTTP' ) && null === $row && array() === $GLOBALS['sent'], 'HTTP + ' . $label . ': odbijeno pri spremanju, bez zahtjeva', (string) ( $saved['error'] ?? 'spremljeno' ) );
}

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'cert', 'url' => $http, 'p12' => base64_encode( 'x' ), 'passphrase' => 'x' ) );
r10_check( isset( $saved['error'] ) && str_contains( (string) $saved['error'], 'mora biti HTTPS' ) && array() === $GLOBALS['sent'], 'certifikat samo preko HTTPS-a', (string) ( $saved['error'] ?? 'spremljeno' ) );

// --- 2. HTTPS with a login works; a public HTTP source works with a warning. ---
[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => $https, 'auth' => 'basic', 'user' => 'u', 'password' => 'p' ) );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['sent'] ) && $GLOBALS['sent'][0]['auth'], 'HTTPS + korisnik i lozinka: povezano, prijava poslana', wp_json_encode( $GLOBALS['sent'] ) );
$secure = $id;
$log    = array_column( r10_log( $id, 0 ), 'event' );
r10_check( ! in_array( 'connection.plain', $log, true ), 'HTTPS bez upozorenja o nešifriranoj vezi', implode( ',', $log ) );

[ $id, $saved, $row ] = r15_save( array( 'mode' => 'link', 'url' => $http, 'auth' => 'none' ) );
$log = array_column( r10_log( $id, 0 ), 'event' );
r10_check( 'connected' === ( $row['status'] ?? '' ) && 1 === count( $GLOBALS['sent'] ) && ! $GLOBALS['sent'][0]['auth'] && in_array( 'connection.plain', $log, true ), 'javni HTTP bez prijave: povezano, u logu „Nešifrirana veza”', implode( ',', $log ) );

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
Connections::merge_credentials( (int) $conn['id'], array( 'url' => $http ) );
$GLOBALS['sent'] = array();
$mark            = r10_log_last();
r10_call( 'POST', '/v1/connections/' . $secure . '/catalog' );
r10_jobs();
$after = Db::row( 'SELECT status FROM {connections} WHERE supplier = ?', array( $secure ) );
$cat   = Db::row( 'SELECT status, error, message FROM {catalogs} WHERE connection_id = ?', array( (int) $conn['id'] ) );
$log   = r10_log( $secure, $mark );
$creds = Connections::credentials( Db::row( 'SELECT * FROM {connections} WHERE supplier = ?', array( $secure ) ) );
r10_check( array() === $GLOBALS['sent'], 'spremljena nesigurna veza: automatsko osvježavanje ne šalje zahtjev', wp_json_encode( $GLOBALS['sent'] ) );
r10_check( 'insecure' === ( $cat['error'] ?? '' ) && in_array( 'catalog.error', array_column( $log, 'event' ), true ), 'jasna greška kataloga u logu i upozorenju', wp_json_encode( array( $cat, array_column( $log, 'message' ) ), JSON_UNESCAPED_UNICODE ) );
r10_check( null !== $after && 'u' === ( $creds['user'] ?? '' ) && $http === ( $creds['url'] ?? '' ), 'veza i pristupni podaci ostaju (ništa se ne briše)', (string) ( $after['status'] ?? 'nema' ) );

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
