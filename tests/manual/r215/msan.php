<?php
/**
 * 2.1.5 MSAN transport in the isolated WordPress of korak-r215-msan.sh: the real adapter, Net, WordPress
 * Requests and cURL against a local TLS server in MSAN's place (msan-server.php, 127.0.0.1, client certificate
 * required). b2b.msan.hr is pinned to it; nothing leaves the machine and MSAN is never called.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Suppliers\Msan;
use ConnectByCode\Hub\Suppliers\Supplier_Error;

require dirname( __DIR__ ) . '/r15/lib.php';

remove_all_filters( 'pre_http_request' );
add_action(
	'http_api_curl',
	static function ( $h ) {
		curl_setopt( $h, CURLOPT_RESOLVE, array( 'b2b.msan.hr:443:127.0.0.1' ) );
		curl_setopt( $h, CURLOPT_CONNECT_TO, array( 'b2b.msan.hr:443:127.0.0.1:' . getenv( 'R215_PORT' ) ) );
		curl_setopt( $h, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS ); // Net::pin() may not resolve b2b.msan.hr offline.
	},
	99
);

$log      = (string) getenv( 'R215_LOG' );
$requests = static fn (): array => array_map( static fn ( $l ) => (array) json_decode( $l, true ), array_values( array_filter( explode( "\n", is_file( $log ) ? (string) file_get_contents( $log ) : '' ) ) ) );
$last     = static fn (): array => (array) ( array_slice( $requests(), -1 )[0] ?? array() );
$mode     = static fn ( string $m ) => file_put_contents( (string) getenv( 'R215_MODE' ), $m );
$msan     = new Msan();
$creds    = array(
	'cert' => (string) file_get_contents( (string) getenv( 'R215_CLIENT_CERT' ) ),
	'key'  => (string) file_get_contents( (string) getenv( 'R215_CLIENT_KEY' ) ),
	'ca'   => (string) file_get_contents( (string) getenv( 'R215_SERVER_CERT' ) ),
);
$reason   = static function ( callable $run ): string {
	try {
		$run();
		return 'ok';
	} catch ( Retry_Later $e ) {
		return 'retry_later';
	} catch ( Supplier_Error $e ) {
		return $e->reason . ( $e->retry ? '+retry' : '' );
	}
};
$row      = static fn ( string $method ): array => (array) Db::row( "SELECT * FROM {calls} WHERE supplier = 'msan' AND method = ?", array( $method ) );

// --- 1. A connection saved as a shop does (P12 with MSAN's chain), checked by its job: Net::get, Requests, cURL. ---
$p12 = static function () use ( $creds ): string {
	openssl_pkcs12_export( $creds['cert'], $out, $creds['key'], 'r215-pin', array( 'extracerts' => array( $creds['ca'] ) ) );
	return base64_encode( $out );
};
$mode( 'ok' );
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'msan', 'credentials' => array( 'cert_mode' => 'p12', 'p12' => $p12(), 'passphrase' => 'r215-pin' ) ) );
r10_jobs();
$conn = (array) Connections::find( 'msan' );
$sent = (array) ( array_values( array_filter( $requests(), static fn ( $r ) => str_ends_with( (string) ( $r['path'] ?? '' ), '/GetCategoriesList.aspx' ) ) )[0] ?? array() );
r10_check( 'connected' === ( $conn['status'] ?? '' ), 'provjera spremljene veze prolazi kroz stvarni Net::get', ( $conn['status'] ?? '-' ) . ' ' . ( $conn['message'] ?? '' ) . ' ' . wp_json_encode( $saved ) );
r10_check( '/B2BService/HTTP/Product/GetCategoriesList.aspx' === ( $sent['path'] ?? '' ), 'provjera zove GetCategoriesList', (string) ( $sent['path'] ?? '-' ) );
r10_check( ! isset( $sent['headers']['connection'] ), 'poslano bez zaglavlja Connection (WordPress ne dodaje Connection: close)', wp_json_encode( $sent['headers'] ?? array() ) );
r10_check( 'HTTP/1.1' === ( $sent['version'] ?? '' ), 'HTTP/1.1', (string) ( $sent['version'] ?? '-' ) );
r10_check( 'TLSv1.2' === ( $sent['protocol'] ?? '' ), 'TLS 1.2 i kad poslužitelj nudi 1.3', (string) ( $sent['protocol'] ?? '-' ) );
r10_check( 'R215 CLIENT' === ( $sent['client'] ?? '' ), 'klijentski certifikat iz spremljenih podataka je poslan i provjeren', (string) ( $sent['client'] ?? '-' ) );
r10_check( str_contains( (string) ( $sent['headers']['accept-encoding'] ?? '' ), 'gzip' ) && str_contains( (string) ( $sent['headers']['accept'] ?? '' ), 'xml' ), 'kompresija (Accept-Encoding) i Accept XML ostaju', ( $sent['headers']['accept-encoding'] ?? '-' ) . ' | ' . ( $sent['headers']['accept'] ?? '-' ) );
r10_check( ! isset( $sent['headers']['expect'] ), 'prazan Expect se ne šalje (isti mehanizam koji koristi Requests)' );

// --- 2. The 2.1.4 request (with Connection: close) on the same server: cURL 56, as on Megabajt. ---
$curl = new ReflectionMethod( Msan::class, 'curl' );
$curl->setAccessible( true );
$old = static function () use ( $curl, $creds ): array {
	$files = \ConnectByCode\Hub\Suppliers\Certificate::write( array( 'ca' => $creds['ca'] ) + $creds );
	try {
		$options = $curl->invoke( null, $files );
		$options[ CURLOPT_HTTPHEADER ] = array( 'Accept: application/xml, text/xml' ); // 2.1.4: Requests adds Connection: close.
		return Calls::run( Calls::call( 'msan', $creds, 'R215-old', 0 ), static fn () => Net::get( 'https://b2b.msan.hr/B2BService/HTTP/Product/GetProductsList.aspx', $options, 20 ) );
	} finally {
		\ConnectByCode\Hub\Suppliers\Certificate::delete( $files );
	}
};
$before = count( $requests() );
$got    = $old();
r10_check( 'close' === strtolower( (string) ( $last()['headers']['connection'] ?? '' ) ) && count( $requests() ) === $before + 1, 'zahtjev 2.1.4 i dalje šalje Connection: close (WordPress Requests), pa dobiva odgovor bez duljine koji završava prekidom veze' );
echo 'INFO  lokalni libcurl ' . curl_version()['version'] . ' ' . curl_version()['ssl_version'] . ' na taj prekid daje cURL ' . $got['errno'] . ' (Megabajt, libcurl 8.17.0 + OpenSSL 1.1.1w: cURL 56)' . "\n";

// A real cURL 56 on every TLS library: bytes outside TLS after the headers.
$mode( 'garble' );
$files = \ConnectByCode\Hub\Suppliers\Certificate::write( array( 'ca' => $creds['ca'] ) + $creds );
$got   = Calls::run( Calls::call( 'msan', $creds, 'R215-garble', 0 ), static fn () => Net::get( 'https://b2b.msan.hr/B2BService/HTTP/Product/GetProductsList.aspx', $curl->invoke( null, $files ), 20 ) );
\ConnectByCode\Hub\Suppliers\Certificate::delete( $files );
r10_check( 56 === $got['errno'], 'pokvaren TLS zapis nakon zaglavlja daje stvarni cURL 56', $got['errno'] . ' ' . Calls::clean( $got['error'] ) );
$mode( 'ok' );

// --- 3. cURL 56 in the adapter: a transfer error with a retry, never a refused certificate. ---
$transport = new ReflectionMethod( Msan::class, 'transport' );
$transport->setAccessible( true );
$as        = static fn ( int $errno, string $error ): string => $reason( static fn () => $transport->invoke( null, $errno, $error ) );
r10_check( 'supplier_offline+retry' === $as( 56, $got['error'] ), 'cURL 56 bez TLS upozorenja je privremena greška prijenosa', $as( 56, $got['error'] ) );
r10_check( 'supplier_offline+retry' === $as( 56, 'OpenSSL SSL_read: Connection closed abruptly, errno 0' ), 'poruka s Megabajta je privremena greška prijenosa' );
r10_check( 'rejected' === $as( 56, 'OpenSSL SSL_read: error:14094412:SSL routines:ssl3_read_bytes:sslv3 alert bad certificate, errno 0' ), 'cURL 56 s TLS upozorenjem o certifikatu ostaje odbijen certifikat' );
r10_check( 'rejected' === $as( 56, 'OpenSSL SSL_read: error:0A00045C:SSL routines::tlsv13 alert certificate required, errno 0' ), 'TLS upozorenje „certificate required” je odbijen certifikat' );
r10_check( 'rejected' === $as( 35, 'OpenSSL SSL_connect: SSL_ERROR_SYSCALL' ), 'cURL 35 (rukovanje) nepromijenjen: odbijen certifikat' );
r10_check( 'supplier_offline+retry' === $as( 18, 'transfer closed with 50000 bytes remaining to read' ), 'cURL 18 nepromijenjen: privremena greška' );

// --- 4. A list cut by a reset or shorter than announced is never kept. ---
$folder = trailingslashit( get_temp_dir() ) . 'r215-' . wp_generate_password( 6, false );
wp_mkdir_p( $folder );
$list = static fn ( string $method ) => $reason( static fn () => Calls::run( Calls::call( 'msan', $creds, $method, 0 ), static fn () => $msan->download( $creds, 'GetProductsList.aspx', array(), $folder . '/' . $method . '.xml', 20 ) ) );
foreach ( array( 'reset' => 'R215-reset', 'cut' => 'R215-cut' ) as $m => $method ) {
	$mode( $m );
	$result = $list( $method );
	$calls  = $row( $method );
	r10_check( 'supplier_offline+retry' === $result && ! is_file( $folder . '/' . $method . '.xml' ) && ! is_file( $folder . '/' . $method . '.xml.part' ), 'popis prekinut (' . $m . ') nije prihvaćen: nema datoteke ni ostatka, novi pokušaj kasnije', $result );
	r10_check( 'failed' === $calls['status'] && null === $calls['auth'] && 1 === (int) $calls['failures'] && (int) $calls['allowed_at'] > time(), 'regulator (' . $m . '): neuspjeh s čekanjem, bez oznake odbijenih podataka', wp_json_encode( array_intersect_key( $calls, array_flip( array( 'status', 'auth', 'failures', 'last_errno', 'last_phase' ) ) ) ) );
}
$mode( 'ok' );
$result = $list( 'R215-ok' );
$file   = $folder . '/R215-ok.xml';
r10_check( 'ok' === $result && is_file( $file ) && 400 === substr_count( (string) file_get_contents( $file ), '<CategoryID>' ), 'cijeli popis (u dijelovima, chunked) je spremljen', $result );
r10_check( ! isset( $last()['headers']['connection'] ) && 'R215 CLIENT' === ( $last()['client'] ?? '' ), 'popis (Net::download) također bez Connection: close, s certifikatom' );

// --- 5. cURL 56 in the check: a failure with a wait, no lock, no request until the regulator allows it. ---
$open = static fn () => Db::run( "UPDATE {calls} SET allowed_at = 0, attempt_at = 0, previous_at = 0, lease = NULL, lease_until = 0 WHERE supplier = 'msan' AND method = 'GetCategoriesList'" );
$open();
$mode( 'garble' );
$first  = $reason( static fn () => $msan->check( $creds ) );
$calls  = $row( 'GetCategoriesList' );
$before = count( $requests() );
$second = $reason( static fn () => $msan->check( $creds ) );
r10_check( 'supplier_offline+retry' === $first && 'failed' === $calls['status'] && null === $calls['auth'] && 56 === (int) $calls['last_errno'] && (int) $calls['allowed_at'] > time(), 'provjera s cURL 56: privremena greška, neuspjeh s čekanjem, bez oznake odbijenih podataka', $first . ' ' . $calls['status'] . ' cURL ' . $calls['last_errno'] );
r10_check( 'retry_later' === $second && count( $requests() ) === $before, 'odmah ponovljena provjera čeka regulator i ne šalje zahtjev', $second );

// --- 6. Photos: HTTP/1.1, without Connection: close, with the certificate on MSAN's own host. ---
$mode( 'ok' );
$photo = $folder . '/photo.jpg';
$got   = $reason( static fn () => $msan->image( $creds, 'https://b2b.msan.hr/slike/r215.jpg', $photo, 20, 1048576 ) );
$sent  = $last();
r10_check( 'ok' === $got && is_file( $photo ) && false !== getimagesize( $photo ), 'fotografija preuzeta', $got );
r10_check( '/slike/r215.jpg' === ( $sent['path'] ?? '' ) && ! isset( $sent['headers']['connection'] ) && 'HTTP/1.1' === ( $sent['version'] ?? '' ) && 'R215 CLIENT' === ( $sent['client'] ?? '' ), 'fotografija: HTTP/1.1, bez Connection: close, s certifikatom', wp_json_encode( $sent ) );

// --- 7. Recovery of a connection 2.1.4 locked for cURL 56; the manual pause stays. ---
$id     = (int) $conn['id'];
$cat    = $row( 'GetCategoriesList' );
$hold   = time() + 900;
Db::run( "UPDATE {connections} SET status = 'failed', error = 'rejected', message = 'MSAN je odbio certifikat.', paused = 1 WHERE id = ?", array( $id ) );
Db::run( "UPDATE {calls} SET status = 'auth', auth = 'r215-secret', auth_reason = 'rejected', auth_message = 'MSAN je odbio certifikat.', last_errno = 56, last_http = 0, allowed_at = ? WHERE call_key = ?", array( $hold, $cat['call_key'] ) );
Db::run( "UPDATE {calls} SET status = 'auth', auth = 'r215-secret', auth_reason = 'rejected', last_errno = 0, last_http = 403 WHERE supplier = 'msan' AND method = 'R215-ok'" );
$jobs = static fn (): int => count( as_get_scheduled_actions( array( 'hook' => 'cbc_hub_connection_check', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 10 ), 'ids' ) );
Connections::heal();
$cat2 = $row( 'GetCategoriesList' );
$conn = (array) Connections::find( 'msan' );
r10_check( null === $cat2['auth'] && (int) $cat2['allowed_at'] === $hold, 'oznaka odbijenih podataka zbog cURL 56 je uklonjena, vremena regulatora ostaju', wp_json_encode( array( $cat2['auth'], (int) $cat2['allowed_at'] - $hold ) ) );
r10_check( 'checking' === $conn['status'] && 1 === (int) $conn['paused'] && 1 === $jobs(), 'veza se ponovno provjerava, ručna pauza ostaje', $conn['status'] . ' pauza ' . $conn['paused'] . ' poslova ' . $jobs() );
r10_check( null !== $row( 'R215-ok' )['auth'], 'stvarno odbijanje (HTTP 403) ostaje zaključano' );
Connections::heal();
r10_check( 1 === $jobs() && 'checking' === ( (array) Connections::find( 'msan' ) )['status'], 'ponovljen heal ne dodaje drugu provjeru' );
$open();
r10_jobs();
$conn = (array) Connections::find( 'msan' );
r10_check( 'connected' === $conn['status'] && 1 === (int) $conn['paused'] && 'ok' === $row( 'GetCategoriesList' )['status'], 'oporavljena veza je povezana i dalje pauzirana', $conn['status'] . ' pauza ' . $conn['paused'] );
Connections::heal();
r10_check( 0 === $jobs() && 'connected' === ( (array) Connections::find( 'msan' ) )['status'], 'nakon oporavka heal više ništa ne radi' );

r10_summary();
