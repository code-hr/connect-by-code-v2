<?php
/**
 * Network diagnostics of supplier calls (all suppliers): every settled call keeps the cURL code, a cleaned
 * cURL message, the HTTP status, the phase and the duration on its Calls row, and the shop's log and the
 * wizard get them as one technical line. The MSAN connection check (GetCategoriesList) fails here with
 * simulated answers (pre_http_request); nothing leaves the sandbox and TLS options are not touched.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Hub\Worker;

define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require dirname( __DIR__ ) . '/r10/lib.php';
require_once dirname( __DIR__ ) . '/p2/local-env.php';
cbc_p2_license( 'business' );

const DIAG_PIN = 'diag-pin-7319';

remove_all_filters( 'pre_http_request' );

$GLOBALS['diag_answer'] = null;
$GLOBALS['diag_urls']   = array();

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$GLOBALS['diag_urls'][] = (string) $url;

		return null === $GLOBALS['diag_answer'] ? new WP_Error( 'http_request_failed', 'diag: no answer set' ) : $GLOBALS['diag_answer'];
	},
	10,
	3
);

/** What a test sees of a call row. */
function diag_row( string $supplier, string $method ): array {
	return (array) Db::row( 'SELECT * FROM {calls} WHERE supplier = ? AND method = ? ORDER BY last_at DESC LIMIT 1', array( $supplier, $method ) );
}

/** Nothing a shop must never keep: secrets, the query, paths, bodies. */
function diag_clean( string $text ): bool {
	foreach ( array( DIAG_PIN, 'CategoryTypeID', '?', '/tmp/', 'key.pem', 'BEGIN', 'Basic', 'abc', 'SECRET-BODY' ) as $bad ) {
		if ( str_contains( $text, $bad ) ) {
			return false;
		}
	}

	return true;
}

function diag_p12(): string {
	$key  = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	$cert = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'DIAG SANDBOX' ), $key ), null, $key, 365 );
	openssl_pkcs12_export( $cert, $p12, $key, DIAG_PIN );

	return base64_encode( $p12 );
}

// --- 1. Cleaning a cURL message. ---
$raw   = "cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received https://b2b.msan.hr/B2BService/HTTP/Product/GetCategoriesList.aspx?CategoryTypeID=1&pin=" . DIAG_PIN . " cert /tmp/cbc-cert-x/key.pem\nAuthorization: Basic abc";
$clean = Calls::clean( $raw );
r10_check( diag_clean( $clean ) && str_contains( $clean, 'Operation timed out after 60001 milliseconds' ) && str_contains( $clean, 'https://b2b.msan.hr' ) && ! str_contains( $clean, 'cURL error' ), 'poruka cURL-a bez upita, putanje, datoteka i tajni', $clean );
$ssl = Calls::clean( 'cURL error 60: SSL certificate problem: unable to get local issuer certificate' );
r10_check( 'SSL certificate problem: unable to get local issuer certificate' === $ssl, 'poruka OpenSSL-a ostaje čitljiva', $ssl );
$pw = Calls::clean( 'login failed password=hunter2 token: abc user=shop' );
r10_check( ! str_contains( $pw, 'hunter2' ) && ! str_contains( $pw, 'abc' ) && ! str_contains( $pw, '=shop' ), 'oblik ključ=vrijednost se skriva', $pw );

// --- 2. Phase of each failure, through Net and Calls (an own test supplier, so MSAN's limit stays apart). ---
$cases = array(
	'dns'         => array( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: api.example.com' ), 6, 0 ),
	'connect'     => array( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to api.example.com port 443 after 2 ms: Could not connect to server' ), 7, 0 ),
	'timeout'     => array( new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 10001 milliseconds' ), 28, 0 ),
	'tls'         => array( new WP_Error( 'http_request_failed', 'cURL error 35: OpenSSL/3.5.10: error:0A000152:SSL routines::unsafe legacy renegotiation disabled' ), 35, 0 ),
	'certificate' => array( new WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem: unable to get local issuer certificate' ), 60, 0 ),
	'transfer'    => array( new WP_Error( 'http_request_failed', 'cURL error 52: Empty reply from server' ), 52, 0 ),
	'http'        => array( array( 'response' => array( 'code' => 503, 'message' => 'x' ), 'headers' => array(), 'body' => 'SECRET-BODY', 'cookies' => array() ), 0, 503 ),
	'response'    => array( array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(), 'body' => 'SECRET-BODY', 'cookies' => array() ), 0, 200 ),
);

foreach ( $cases as $phase => [ $answer, $errno, $status ] ) {
	$GLOBALS['diag_answer'] = $answer;
	Calls::fresh();

	try {
		Calls::run(
			Calls::call( 'diag', array( 'username' => 'diag' ), 'M-' . $phase ),
			static function () use ( $phase ) {
				$got = Net::get( 'https://api.example.com/list.xml?user=diag&password=' . DIAG_PIN );

				if ( 'response' === $phase ) {
					throw new Supplier_Error( 'unexpected', 'Odgovor nije popis.' ); // An adapter refusing what it read.
				}

				return $got;
			}
		);
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	$row = diag_row( 'diag', 'M-' . $phase );
	r10_check( $phase === $row['last_phase'] && $errno === (int) $row['last_errno'] && $status === (int) $row['last_http'] && (int) $row['last_at'] > 0 && diag_clean( (string) $row['last_error'] ), 'faza ' . $phase, wp_json_encode( array_intersect_key( $row, array_flip( array( 'status', 'last_phase', 'last_errno', 'last_http', 'last_error', 'last_ms' ) ) ) ) );
}

$fault = Calls::fault();
r10_check( str_starts_with( $fault, 'Tehnički podaci: M-response, faza: obrada odgovora, HTTP 200, trajanje ' ) && diag_clean( $fault ), 'tehnički redak greške obrade', $fault );

// A success clears the line and keeps the row without an error.
$GLOBALS['diag_answer'] = $cases['response'][0];
Calls::run( Calls::call( 'diag', array( 'username' => 'diag' ), 'M-ok' ), static fn () => Net::get( 'https://api.example.com/ok.xml' ) );
$ok = diag_row( 'diag', 'M-ok' );
r10_check( '' === Calls::fault() && 'ok' === $ok['status'] && '' === $ok['last_phase'] && 200 === (int) $ok['last_http'], 'uspješan poziv: bez tehničkog retka, status 200', wp_json_encode( $ok ) );

// --- 3. MSAN GetCategoriesList on connecting: a timeout. ---
$GLOBALS['diag_answer'] = new WP_Error( 'http_request_failed', $raw );
$GLOBALS['diag_urls']   = array();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'msan', 'credentials' => array( 'cert_mode' => 'p12', 'p12' => diag_p12(), 'passphrase' => DIAG_PIN ) ) );
r10_jobs( 1 );

$id   = r10_id( 'msan' );
$call = diag_row( 'msan', 'GetCategoriesList' );
$conn = (array) Db::row( 'SELECT status, error, message, check_token FROM {connections} WHERE id = ?', array( $id ) );
r10_check( ! isset( $saved['error'] ) && 1 === count( $GLOBALS['diag_urls'] ) && str_contains( $GLOBALS['diag_urls'][0], 'GetCategoriesList.aspx' ), 'provjera veze: jedan zahtjev GetCategoriesList (simuliran)', wp_json_encode( $saved['error'] ?? count( $GLOBALS['diag_urls'] ) ) );
r10_check( 'failed' === $call['status'] && 1 === (int) $call['failures'] && 28 === (int) $call['last_errno'] && 'timeout' === $call['last_phase'] && 0 === (int) $call['last_http'] && null === $call['auth_reason'], 'regulator: neuspjeh s cURL 28, faza istek vremena (kao pilot: failed, failures 1, bez auth)', wp_json_encode( array_intersect_key( $call, array_flip( array( 'status', 'failures', 'last_errno', 'last_phase', 'last_http', 'auth_reason' ) ) ) ) );
r10_check( str_contains( (string) $call['last_error'], 'Operation timed out after 60001 milliseconds' ) && diag_clean( (string) $call['last_error'] ), 'redak regulatora: očišćena poruka cURL-a', (string) $call['last_error'] );

$allowed = max( (int) Db::value( 'SELECT allowed_at FROM {calls} WHERE call_key = ?', array( $call['call_key'] ) ), (int) $call['attempt_at'] + \ConnectByCode\Hub\Suppliers\Msan_Catalog::every( 'GetCategoriesList' ) );
$minutes = (int) ceil( ( $allowed - time() ) / 60 );
$message = (string) $conn['message'];
r10_check( 'checking' === $conn['status'] && 'supplier_offline' === $conn['error'] && str_contains( $message, 'MSAN se ne javlja.' ), 'veza čeka novi pokušaj (supplier_offline)', $message );
r10_check( str_contains( $message, sprintf( 'Novi pokušaj za %d min (u %s).', $minutes, wp_date( 'H:i', $allowed ) ) ) && ! str_contains( $message, '30 s' ) && $minutes >= 9, 'čarobnjak: vrijeme sljedećeg pokušaja je vrijeme regulatora (interval GetCategoriesList + backoff), ne 30 s', $minutes . ' min; ' . $message );
r10_check( str_contains( $message, 'Tehnički podaci: GetCategoriesList, faza: istek vremena, cURL 28 (Operation timed out' ) && str_contains( $message, 'trajanje ' ) && diag_clean( $message ), 'čarobnjak: tehnički redak bez tajni i upita', $message );

$view = r10_call( 'GET', '/v1/connections/msan' );
// 2.1.2: the technical line goes apart (connection.detail, folded and copyable), the main text stays short.
$shown = trim( (string) ( $view['connection']['message'] ?? '' ) . ' ' . (string) ( $view['connection']['detail'] ?? '' ) );
r10_check( $message === $shown && ! str_contains( (string) ( $view['connection']['message'] ?? '' ), 'Tehnički podaci' ), 'ista poruka stiže u čarobnjak (connection.message + connection.detail)', $shown );

// The queue's retry (30 s later) waits for the regulator without a new request, and says the same moment.
$GLOBALS['diag_urls'] = array();
r10_jobs( 1 );
$next = as_get_scheduled_actions( array( 'hook' => 'cbc_hub_connection_check', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'objects' );
$at   = array() === $next ? 0 : reset( $next )->get_schedule()->get_date()->getTimestamp();
r10_check( array() === $GLOBALS['diag_urls'] && abs( $at - $allowed ) <= 5 && $message === (string) Db::value( 'SELECT message FROM {connections} WHERE id = ?', array( $id ) ), 'drugi pokušaj čeka regulator bez zahtjeva; poruka i stvarni termin se slažu', 'posao u ' . gmdate( 'H:i:s', $at ) . ', regulator ' . gmdate( 'H:i:s', $allowed ) );

// --- 4. The last attempt: the log gets the technical line. Time moves on in the sandbox (the call row's wait). ---
Db::run( 'UPDATE {calls} SET allowed_at = 0, attempt_at = 0 WHERE call_key = ?', array( $call['call_key'] ) );
$GLOBALS['diag_answer'] = array( 'response' => array( 'code' => 502, 'message' => 'Bad Gateway' ), 'headers' => array(), 'body' => 'SECRET-BODY', 'cookies' => array() );
Worker::handle( 'connection_check', array( 'connection' => $id, 'check' => (string) $conn['check_token'] ), Queue::MAX_ATTEMPTS );
$event = (array) Db::row( "SELECT reason, message FROM {events} WHERE connection_id = ? AND event = 'connection.error' ORDER BY id DESC LIMIT 1", array( $id ) );
r10_check( 'supplier_offline' === ( $event['reason'] ?? '' ) && str_contains( (string) $event['message'], 'MSAN javlja grešku na svom serveru. Tehnički podaci: GetCategoriesList, faza: HTTP, HTTP 502, trajanje ' ) && diag_clean( (string) $event['message'] ), 'događaj connection.error s tehničkim retkom (HTTP 502)', wp_json_encode( $event ) );
\ConnectByCode\Logs\Log::pull();
$log = (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT message FROM ' . \ConnectByCode\Import\Schema::logs() . " WHERE event = 'connection.error' AND supplier = %s ORDER BY id DESC LIMIT 1", 'msan' ) );
r10_check( str_contains( $log, 'Tehnički podaci: GetCategoriesList, faza: HTTP, HTTP 502' ) && diag_clean( $log ), 'V1 log prikazuje uzrok', $log );

// --- 5. A price list that keeps failing stays one log entry, with the technical line. ---
$before = (int) Db::value( "SELECT COUNT(*) FROM {events} WHERE connection_id = ? AND event = 'offers.error'", array( $id ) );
Db::run( 'INSERT IGNORE INTO {catalogs} (connection_id) VALUES (?)', array( $id ) );

foreach ( array( 1, 2 ) as $round ) {
	$GLOBALS['diag_answer'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after ' . ( 1000 * $round ) . ' milliseconds' );
	Calls::fresh();

	try {
		Calls::run( Calls::call( 'diag', array( 'username' => 'diag' ), 'P-' . $round ), static fn () => Net::get( 'https://api.example.com/p.xml' ) );
	} catch ( \Throwable $e ) {
		unset( $e );
	}

	Catalogs::offers_failed( $id, 'supplier_offline', 'Cjenik nije preuzet.' );
}

$offers = Db::rows( "SELECT message FROM {events} WHERE connection_id = ? AND event = 'offers.error' ORDER BY id", array( $id ) );
r10_check( $before + 1 === count( $offers ) && str_contains( (string) end( $offers )['message'], 'Cjenik nije preuzet. Tehnički podaci: P-1, faza: istek vremena, cURL 28' ), 'cjenik: ponovljena greška ostaje jedan zapis, s tehničkim retkom', wp_json_encode( $offers ) );

r10_summary();
