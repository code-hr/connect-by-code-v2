<?php
/**
 * R03a: the shared supplier call gate (Hub\Calls) and the paths that go through it.
 *
 * Runs in WP-CLI (wp eval-file). Only test calls: supplier "test-r03a", a random account and
 * hosts under .invalid. Every HTTP request is answered by a pre_http_request mock and counted, so
 * nothing leaves the process; photo downloads are tested only on held hosts (no request at all).
 * Its own rows in the calls table are removed at the end. With the argument "check <account>" it
 * only reads, for the cross-process persistence check of the shell runner.
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Suppliers\Also;
use ConnectByCode\Hub\Suppliers\Msan;
use ConnectByCode\Hub\Suppliers\Msan_Catalog;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Images\Product_Media;

defined( 'ABSPATH' ) || exit;

const CBC_R03A = 'test-r03a';

$cbc_args = isset( $args ) && is_array( $args ) ? $args : array();

// Second process: the interval written by the first one is still there.
if ( 'check' === ( $cbc_args[0] ?? '' ) ) {
	$wait = Calls::wait( Calls::call( CBC_R03A, array( 'k' => 'v' ), 'interval', 120, (string) ( $cbc_args[1] ?? '' ) ) );
	echo ( $wait > 0 && $wait <= 120 ? 'OK    ' : 'FAIL  ' ) . 'interval ostaje zapamćen u drugom procesu (čeka ' . $wait . " s)\n";
	exit( $wait > 0 && $wait <= 120 ? 0 : 1 );
}

$ok   = 0;
$fail = 0;
$says = static function ( bool $pass, string $what, string $detail = '' ) use ( &$ok, &$fail ): void {
	$pass ? ++$ok : ++$fail;
	echo ( $pass ? 'OK    ' : 'FAIL  ' ) . $what . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
};

$http = 0;
$next = null;

add_filter(
	'pre_http_request',
	static function ( $pre, $parsed, $url ) use ( &$http, &$next ) {
		++$http;

		if ( ! str_ends_with( (string) wp_parse_url( $url, PHP_URL_HOST ), '.invalid' ) || null === $next ) {
			return new \WP_Error( 'cbc_test', 'cURL error 7: blocked by test' );
		}

		return $next;
	},
	PHP_INT_MAX,
	3
);

$answer = static function ( int $code, array $headers = array(), string $body = 'ok' ): array {
	return array(
		'headers'  => array_change_key_case( $headers ),
		'body'     => $body,
		'response' => array(
			'code'    => $code,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

// An adapter as the suppliers have them: HTTP status to the supplier's reason.
$get = static function () {
	$response = Net::get( 'https://api.r03a.invalid/list', array(), 5 );

	if ( 0 !== $response['errno'] ) {
		throw new Supplier_Error( 'supplier_offline', 'test offline', true );
	}

	switch ( $response['status'] ) {
		case 200:
			return $response['body'];
		case 401:
			throw new Supplier_Error( 'rejected', 'test rejected' );
		case 404:
			throw new Supplier_Error( 'not_found', 'test missing' );
		default:
			throw new Supplier_Error( $response['status'] >= 500 ? 'supplier_offline' : 'unexpected', 'test ' . $response['status'], true );
	}
};

$account = 'acct-' . wp_generate_password( 10, false );
$creds   = array( 'k' => 'v' );
$call    = static fn ( string $method, int $every = 0, array $secrets = array( 'k' => 'v' ) ): array => Calls::call( CBC_R03A, $secrets, $method, $every, $account );
$row     = static fn ( array $c ): array => (array) Db::row( 'SELECT * FROM {calls} WHERE call_key = ?', array( hash( 'sha256', $c['kind'] . "\n" . $c['supplier'] . "\n" . $c['account'] . "\n" . $c['method'] ) ) );
$open    = static function ( array $c ) use ( $row ): void {
	Db::run( 'UPDATE {calls} SET allowed_at = 0, attempt_at = 0 WHERE call_key = ?', array( hash( 'sha256', $c['kind'] . "\n" . $c['supplier'] . "\n" . $c['account'] . "\n" . $c['method'] ) ) );
};
$try     = static function ( array $c, callable $request ) {
	try {
		return array( 'ok', Calls::run( $c, $request ) );
	} catch ( Retry_Later $later ) {
		return array( 'later', $later );
	} catch ( Supplier_Error $error ) {
		return array( 'error', $error );
	}
};
$near    = static fn ( int $value, int $target, int $slack = 3 ): bool => abs( $value - $target ) <= $slack;

Db::run( 'DELETE FROM {calls} WHERE supplier = ?', array( CBC_R03A ) );

try {
	// 1. Nothing reaches the network outside the gate.
	try {
		Calls::guard();
		$says( false, 'guard() izvan Calls::run() baca grešku' );
	} catch ( \LogicException $e ) {
		$says( true, 'guard() izvan Calls::run() baca grešku' );
	}

	$before = $http;
	try {
		Net::get( 'https://api.r03a.invalid/x' );
		$says( false, 'Net::get izvan Calls::run() je odbijen' );
	} catch ( \LogicException $e ) {
		$says( $http === $before, 'Net::get izvan Calls::run() je odbijen prije zahtjeva' );
	}

	// 2. Interval per method, written before the request.
	$next = $answer( 200 );
	$c    = $call( 'interval', 120 );
	[ $state ] = $try( $c, $get );
	$says( 'ok' === $state && 1 === $http - $before, 'prvi poziv prolazi i šalje točno jedan zahtjev' );

	$before = $http;
	[ $state, $later ] = $try( $c, $get );
	$says( 'later' === $state && $near( $later->seconds, 120 ) && $http === $before, 'drugi poziv unutar intervala čeka bez zahtjeva', 'later' === $state ? $later->seconds . ' s' : $state );

	// 3. Same account, other secrets (a new connection row): the limit is shared.
	[ $state ] = $try( $call( 'interval', 120, array( 'k' => 'other' ) ), $get );
	$says( 'later' === $state && $http === $before, 'isti račun s drugim podacima (nova veza) dijeli ograničenje' );

	// 4. Single flight: a second caller while the call runs waits.
	$c      = $call( 'flight' );
	$nested = null;
	$next   = $answer( 200 );
	$try(
		$c,
		static function () use ( $c, $try, $get, &$nested, &$http ) {
			$inner  = $http;
			$nested = $try( $c, $get );
			$nested[] = $http - $inner;
			return $get();
		}
	);
	$says( 'later' === $nested[0] && str_contains( $nested[1]->getMessage(), 'u tijeku' ) && 0 === $nested[2], 'istodobni isti poziv čeka (lease u bazi), bez zahtjeva' );
	$says( 0 === (int) $row( $c )['lease_until'], 'lease se otpušta nakon poziva' );

	// 5. HTTP 429 with seconds, 429 with a date, 503 with Retry-After.
	$c    = $call( 'r429' );
	$next = $answer( 429, array( 'Retry-After' => '900' ) );
	[ $state, $error ] = $try( $c, $get );
	$says( 'error' === $state && 'rate' === $error->reason && $error->retry && $near( Calls::wait( $c ), 900 ), 'HTTP 429 + Retry-After 900 drži poziv 900 s', 'error' === $state ? $error->reason . ', ' . Calls::wait( $c ) . ' s' : $state );

	$c    = $call( 'r429date' );
	$next = $answer( 429, array( 'Retry-After' => gmdate( 'D, d M Y H:i:s', time() + 600 ) . ' GMT' ) );
	$try( $c, $get );
	$says( $near( Calls::wait( $c ), 600 ), 'HTTP 429 + Retry-After kao datum', Calls::wait( $c ) . ' s' );

	$c    = $call( 'r503', 60 );
	$next = $answer( 503, array( 'Retry-After' => '240' ) );
	[ $state, $error ] = $try( $c, $get );
	$says( 'error' === $state && 'rate' === $error->reason && $near( Calls::wait( $c ), 240 ), 'HTTP 503 + Retry-After 240 drži poziv 240 s', Calls::wait( $c ) . ' s' );

	$c    = $call( 'r429short', 300 );
	$next = $answer( 429, array( 'Retry-After' => '5' ) );
	$try( $c, $get );
	$says( $near( Calls::wait( $c ), 300 ), 'kratki Retry-After ne skraćuje interval metode', Calls::wait( $c ) . ' s' );

	// 6. Backoff with jitter on other failures (R13): 30 s, then 60 s, each plus a random part up to the step (at most 5 min).
	$c    = $call( 'backoff' );
	$next = $answer( 500 );
	[ $state, $error ] = $try( $c, $get );
	$w1 = Calls::wait( $c );
	$says( 'error' === $state && 'supplier_offline' === $error->reason && $w1 >= 29 && $w1 <= 61, 'prva greška: backoff 30–60 s', $w1 . ' s' );
	$open( $c );
	$try( $c, $get );
	$w2 = Calls::wait( $c );
	$says( $w2 >= 59 && $w2 <= 121 && 2 === (int) $row( $c )['failures'], 'druga greška: backoff 60–120 s, failures 2', $w2 . ' s, failures ' . $row( $c )['failures'] );
	$open( $c );
	$next = $answer( 200 );
	$try( $c, $get );
	$says( 0 === (int) $row( $c )['failures'] && 0 === Calls::wait( $c ), 'uspjeh poništava niz grešaka' );

	$jitter = array();
	for ( $i = 0; $i < 40; $i++ ) {
		$m = new \ReflectionMethod( Calls::class, 'backoff' );
		$m->setAccessible( true );
		$jitter[] = $m->invoke( null, 1 );
	}
	$says( min( $jitter ) >= 29 && max( $jitter ) <= 61 && count( array_unique( $jitter ) ) > 1, 'jitter je raspršen od koraka do dvostrukog koraka', min( $jitter ) . '–' . max( $jitter ) . ' s' );

	// 7. MSAN error 0010 (and its text) is the access limit, whatever HTTP status carries it.
	$raise = new \ReflectionMethod( Msan::class, 'raise' );
	$raise->setAccessible( true );
	$msan  = static function ( int $status, string $body ) use ( $raise ): string {
		try {
			$raise->invoke( null, array( 'status' => $status, 'body' => $body, 'errno' => 0, 'error' => '' ) );
			return 'none';
		} catch ( Supplier_Error $e ) {
			return $e->reason;
		}
	};
	$says( 'rate' === $msan( 200, '<Error><Code>0010</Code><Description>Access denied</Description></Error>' ), 'MSAN 0010 u tijelu (HTTP 200) je ograničenje poziva' );
	$says( 'rate' === $msan( 500, '<Error><Code>0010</Code></Error>' ), 'MSAN 0010 uz HTTP 500 je ograničenje, ne kvar' );
	$says( 'rate' === $msan( 200, 'Error: Too many requests' ), 'MSAN tekst "Too many requests" je ograničenje' );
	$says( 'none' === $msan( 200, '<NewDataSet><Table><Code>00100</Code><Price>10010</Price></Table></NewDataSet>' ), 'podaci s brojevima 00100/10010 nisu greška' );
	$says( 'rejected' === $msan( 403, 'Forbidden' ), 'MSAN HTTP 403 ostaje odbijen certifikat' );

	$c = $call( 'GetProductsList', Msan_Catalog::every( 'GetProductsList' ) );
	$try(
		$c,
		static function () use ( $msan, $get ) {
			$get();
			throw new Supplier_Error( $msan( 200, '<Error><Code>0010</Code></Error>' ), 'test 0010', true );
		}
	);
	$says( 620 === Msan_Catalog::every( 'GetProductsList' ) && $near( Calls::wait( $c ), 620 ), 'MSAN 0010 drži popis 620 s (10 min + 20 s)', Calls::wait( $c ) . ' s' );

	// 8. Refused secrets: no automatic request again until the shop saves the connection.
	$c    = $call( 'auth', 300 );
	$next = $answer( 401 );
	$try( $c, $get );
	$before = $http;
	[ $state, $error ] = $try( $c, $get );
	$says( 'error' === $state && 'rejected' === $error->reason && $http === $before, 'odbijena prijava se ne ponavlja s istim podacima', $state );
	$says( 0 === (int) $row( $c )['attempt_at'], 'odbijena prijava ne troši interval' );

	$next = $answer( 200 );
	[ $state ] = $try( $call( 'auth', 300, array( 'k' => 'fixed' ) ), $get );
	$says( 'ok' === $state && 1 === $http - $before, 'ispravljeni podaci prolaze odmah' );

	$c2   = $call( 'auth2' );
	$next = $answer( 401 );
	$try( $c2, $get );
	Calls::forgive( CBC_R03A );
	$next = $answer( 200 );
	[ $state ] = $try( $c2, $get );
	$says( 'ok' === $state, 'spremanje veze (forgive) dopušta novi pokušaj' );

	$c = $call( 'locked' );
	$try( $c, static function () use ( $get ) { $get(); throw new Supplier_Error( 'locked', 'test locked' ); } );
	$says( $near( Calls::wait( $c ), 3600 ), 'zaključana prijava dobavljača drži sat', Calls::wait( $c ) . ' s' );

	// 9. A request that never left (refused connection) does not count; a timeout does.
	$c    = $call( 'unsent', 300 );
	$next = new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	$try( $c, $get );
	$says( 0 === Calls::wait( $c ) && 0 === (int) $row( $c )['attempt_at'], 'neposlan zahtjev (cURL 7) ne troši interval ni backoff' );

	$c    = $call( 'timeout', 300 );
	$next = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	$try( $c, $get );
	$says( Calls::wait( $c ) >= 290 && (int) $row( $c )['attempt_at'] > 0, 'istek vremena (cURL 28) troši interval', Calls::wait( $c ) . ' s' );

	// 10. Photos: their own holds per host, apart from catalog and price calls.
	$photo = Calls::media( CBC_R03A, 'https://img.r03a.invalid/a.jpg' );
	$says( true === Calls::asked( $photo, 429, '120' ) && $near( Calls::wait( $photo ), 120 ), 'fotografija: HTTP 429 drži host', Calls::wait( $photo ) . ' s' );
	$says( false === Calls::asked( $photo, 200, '' ) && false === Calls::asked( $photo, 503, '' ) && false === Calls::asked( $photo, 404, '' ), 'fotografija: 200, 404 i 503 bez Retry-After ne drže host' );
	$says( 0 === Calls::wait( Calls::media( CBC_R03A, 'https://cdn.r03a.invalid/a.jpg' ) ), 'drugi host fotografija nije zadržan' );
	$says( 0 === Calls::wait( Calls::call( CBC_R03A, $creds, 'image:img.r03a.invalid', 0, 'img.r03a.invalid' ) ), 'zadržan host fotografija ne drži podatkovni poziv istog imena' );

	$photos = Calls::media( CBC_R03A, 'https://img.r03a.invalid/b.jpg' );
	$says( Calls::wait( $photos ) > 0, 'zadržavanje vrijedi za cijeli host, ne jednu adresu' );

	$before = $http;
	$files  = Product_Media::fetch(
		array(
			array(
				'id'       => 'r03a-1',
				'url'      => 'https://img.r03a.invalid/c.jpg',
				'hub'      => false,
				'supplier' => CBC_R03A,
				'sku'      => 'CBC-TEST-R03A',
			),
		)
	);
	// Since R10 the queue gets "held" with the wait back (Media_Queue keeps the try for later).
	$says( 'held' === ( $files['r03a-1']['result'] ?? '' ) && (int) ( $files['r03a-1']['wait'] ?? 0 ) > 0 && $http === $before, 'red fotografija preskače zadržan host bez zahtjeva i bez trošenja pokušaja' );

	$c = $call( 'image-flight' );
	$says( Calls::MEDIA === $photo['kind'] && Calls::DATA === $c['kind'], 'fotografije i katalozi su odvojene vrste poziva' );

	// 11. Confirmed supplier rules are where the adapters read them.
	$also = Also::catalog_call( array( 'customer' => ' C123 ', 'password' => 'x' ) );
	$says( 'receiveXML_API' === $also['method'] && 3600 === $also['every'] && 'c123' === $also['account'], 'ALSO XML katalog: jedan poziv na sat po kupcu' );
	$says( 620 === Msan_Catalog::every( 'GetCategoriesList' ) && 3620 === Msan_Catalog::every( 'GetProductsSpecification' ), 'MSAN: popisi 10 min, specifikacije 1 h (+20 s)' );
	$says( Calls::account( 'asbis', array( 'username' => 'Shop', 'password' => 'a' ) ) === Calls::account( 'asbis', array( 'username' => 'shop ', 'password' => 'b' ) ), 'račun dobavljača ne ovisi o lozinci ni o retku veze' );

	// Persistence: the shell runner reads the interval call in a second process.
	echo 'ACCOUNT ' . $account . "\n";
} finally {
	$keep = 'interval';
	Db::run( 'DELETE FROM {calls} WHERE supplier = ? AND method <> ?', array( CBC_R03A, $keep ) );
}

echo "SUMMARY ok={$ok} fail={$fail}\n";
