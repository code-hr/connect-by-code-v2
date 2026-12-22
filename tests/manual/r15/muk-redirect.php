<?php
/**
 * 2.1.8 own supplier over HTTP and HTTPS with redirects, in the isolated WordPress of korak-r15.sh
 * (korak-r15.sh muk-redirect). The case that started it: MUK entered as http with the key in the query,
 * the server redirecting to https. Before the fix the redirect's body was kept as the catalog ("XML katalog
 * je nepotpun ili oštećen. Zadržan je zadnji ispravan katalog." on a first connection).
 * Every server here is simulated in this process (pre_http_request, Net::$seam['resolve']); the catalog is
 * the real file a browser downloaded (feeds/muk-redirect/items.xml, 640 products), every key is made up and
 * nothing leaves the sandbox.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Suppliers\Supplier_Error;

require __DIR__ . '/lib.php';

const R15_HOST = 'b2b.muk.com.hr';
const R15_PATH = '/api/export/items';
const R15_KEY  = 'r15-made-up-key-7f3a';
const R15_FILE = R10_FEEDS . '/items.xml';

r15_route( static fn(): array => array( 'refused', '' ), static fn(): bool => false );

// DNS of the simulated servers: public, except the one that points inside (SSRF case).
Net::$seam['resolve'] = static fn( string $host ): array => 'inside.example.com' === $host ? array( '10.0.0.5' ) : array( '93.184.216.34' );

/**
 * The simulated servers: scheme://host => fn( path, query ) giving 'file', 'refused' (no connection),
 * [ status, location ] or a status alone.
 */
$GLOBALS['r15_servers'] = array(
	// MUK: http redirects to the same address over https, https serves the file for the key.
	'http://' . R15_HOST         => static fn() => array( 301, 'https://' . R15_HOST . R15_PATH . '?format=exportItems&__auth=' . R15_KEY ),
	'https://' . R15_HOST        => static fn( $path, $query ) => R15_PATH === $path && R15_KEY === ( $query['__auth'] ?? '' ) ? 'file' : 401,
	// HTTPS without the file, HTTP redirecting to HTTPS: the key would go over HTTP first.
	'https://q0.example.com'     => static fn() => 404,
	'http://q0.example.com'      => static fn() => array( 301, 'https://q0.example.com/feed.xml' ),
	// HTTPS that fails once, then a redirect from http that leaves the query out: the key must stay.
	'http://q.example.com'       => static fn() => array( 301, 'https://q.example.com/feed.xml' ),
	'https://q.example.com'      => static function ( $path, $query ) {
		static $calls = 0;

		return 1 === ++$calls ? 404 : ( 'k1' === ( $query['auth'] ?? '' ) ? 'file' : 401 );
	},
	// Servers with HTTP only.
	'http://plain.example.com'   => static fn() => 'file',
	'https://plain.example.com'  => static fn() => 'refused',
	'http://keyed.example.com'   => static fn( $path, $query ) => 'k2' === ( $query['auth'] ?? '' ) ? 'file' : 401,
	'https://keyed.example.com'  => static fn() => 'refused',
	// Redirects that are not followed.
	'https://down.example.com'   => static fn() => array( 302, 'http://down.example.com/feed.xml' ),
	'http://down.example.com'    => static fn() => 'file',
	'https://cross.example.com'  => static fn() => array( 302, 'https://other.example.com/feed.xml' ),
	'https://other.example.com'  => static fn() => 'file',
	'https://ssrf.example.com'   => static fn() => array( 302, 'https://inside.example.com/feed.xml' ),
	'https://inside.example.com' => static fn() => 'file',
	'https://loop.example.com'   => static fn( $path ) => array( 302, '/hop' . ( (int) substr( $path, 4 ) + 1 ) ),
	// A public file moved to another server: followed (no login to carry).
	'https://pub.example.com'    => static fn() => array( 302, 'https://cdn.example.com/feed.xml' ),
	'https://cdn.example.com'    => static fn() => 'file',
);

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$server = $GLOBALS['r15_servers'][ $scheme . '://' . $host ] ?? null;

		if ( null === $server ) {
			return $pre;
		}

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$answer = $server( (string) wp_parse_url( $url, PHP_URL_PATH ), $query );
		r15_log( $scheme . ':' . $host . ':' . ( is_array( $answer ) ? $answer[0] : $answer ), $url );

		if ( 'file' === $answer ) {
			return r15_serve( R15_FILE, $args, array( 'content-type' => 'application/xml' ) );
		}

		if ( 'refused' === $answer ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		}

		[ $status, $location ] = is_array( $answer ) ? $answer : array( $answer, '' );
		$body                  = '<html><head><title>' . $status . '</title></head><body>nginx</body></html>';

		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body );
		}

		return array(
			'headers'  => array( 'content-type' => 'text/html' ) + ( '' !== $location ? array( 'location' => $location ) : array() ),
			'body'     => empty( $args['stream'] ) ? $body : '',
			'response' => array( 'code' => $status, 'message' => '' ),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	},
	9,
	3
);

/** Saves an own supplier with these credentials and runs its check. */
function r15_connect( string $supplier, array $credentials ): array {
	$mark  = r15_mark();
	$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => array( 'label' => 'Izvor', 'mode' => 'link' ) + $credentials ) );
	r10_jobs();
	$conn = (array) Db::row( 'SELECT status, error, message FROM {connections} WHERE supplier = ?', array( $supplier ) );

	return array(
		'status'   => (string) ( $conn['status'] ?? ( isset( $saved['error'] ) ? 'refused' : '' ) ),
		'error'    => (string) ( $conn['error'] ?? '' ),
		'message'  => (string) ( $conn['message'] ?? ( $saved['error'] ?? '' ) ),
		'requests' => r15_requests( $mark ),
		'events'   => isset( $conn['status'] ) ? array_column( r10_log( $supplier, 0 ), 'event' ) : array(),
		'count'    => (int) ( r10_call( 'GET', '/v1/connections/' . $supplier )['connection']['probe']['count'] ?? 0 ),
	);
}

$show = static fn( array $got ): string => (string) wp_json_encode( array( $got['status'], $got['error'], $got['message'], $got['requests'] ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

// --- 1. The real file through Connect's own parser: whole, 640 products. ---
$file = new ReflectionClass( 'ConnectByCode\Hub\Suppliers\Custom_File' );
$tag  = $file->getMethod( 'xml_tag' );
$each = $file->getMethod( 'xml_each' );
$tag->setAccessible( true );
$each->setAccessible( true );
$count = 0;
$each->invoke( null, R15_FILE, static function () use ( &$count ): void {
	++$count;
} );
r10_check( 'izdelek' === $tag->invoke( null, R15_FILE ) && 640 === $count, 'stvarna datoteka iz preglednika: zapis izdelek, 640 proizvoda', $count . ' proizvoda' );

// --- 2. What the shop entered for MUK (http, key in the query): read over HTTPS, same path and key. ---
$got = r15_connect( 'c0000031a', array( 'auth' => 'embedded', 'url' => 'http://' . R15_HOST . R15_PATH . '?format=exportItems&__auth=' . R15_KEY ) );
r10_check( 'connected' === $got['status'] && 640 === $got['count'], 'MUK http adresa s ključem: povezano preko HTTPS-a, 640 proizvoda', $show( $got ) );
r10_check( array( 'https:' . R15_HOST . ':file' => 1 ) === $got['requests'], 'ključ samo šifrirano: jedan HTTPS zahtjev, HTTP se ne zove', $show( $got ) );
r10_check( ! in_array( 'connection.plain', $got['events'], true ) && ! Connections::plain( 'c0000031a' ), 'bez upozorenja o nešifriranoj vezi (veza je HTTPS)', implode( ',', $got['events'] ) );
r10_check( ! str_contains( (string) file_get_contents( R10_DIR . '/requests.log' ), R15_KEY ), 'ključ iz adrese nije u zapisu zahtjeva', '' );

// --- 3. Move to HTTPS on the same server by the server's redirect. Without consent the key never takes the
// HTTP step; with it the redirect is followed and the key stays even when the redirect leaves the query out. ---
$got = r15_connect( 'c0000031b', array( 'auth' => 'embedded', 'url' => 'http://q0.example.com/feed.xml?auth=k0' ) );
r10_check( 'failed' === $got['status'] && 'insecure' === $got['error'] && array( 'https:q0.example.com:404' => 1 ) === $got['requests'], 'HTTPS bez datoteke, ključ u adresi, bez dozvole: HTTP se ne zove', $show( $got ) );
$got = r15_connect( 'c0000031c', array( 'auth' => 'embedded', 'url' => 'http://q.example.com/feed.xml?auth=k1', 'plain' => 'yes' ) );
r10_check( 'connected' === $got['status'] && 640 === $got['count'], 'http → https na istom poslužitelju: povezano', $show( $got ) );
r10_check( array( 'https:q.example.com:404' => 1, 'http:q.example.com:301' => 1, 'https:q.example.com:file' => 1 ) === $got['requests'], 'HTTPS nije dao datoteku, HTTP 301, zatim HTTPS s istom putanjom i ključem', $show( $got ) );

// --- 4. A real HTTP-only source without a login: works, with the unencrypted-connection note. ---
$got = r15_connect( 'c0000031d', array( 'auth' => 'none', 'url' => 'http://plain.example.com/feed.xml' ) );
r10_check( 'connected' === $got['status'] && 640 === $got['count'] && array( 'https:plain.example.com:refused' => 1, 'http:plain.example.com:file' => 1 ) === $got['requests'], 'stvarni HTTP izvor bez prijave: HTTPS pokušan, zatim HTTP, povezano', $show( $got ) );
r10_check( in_array( 'connection.plain', $got['events'], true ) && Connections::plain( 'c0000031d' ), 'u logu i na stranici: nešifrirana veza', implode( ',', $got['events'] ) );
$got = r15_connect( 'c0000031e', array( 'auth' => 'none', 'url' => 'http://plain.example.com/other.xml' ) );
r10_check( 'connected' === $got['status'] && array( 'http:plain.example.com:file' => 1 ) === $got['requests'], 'poslužitelj bez HTTPS-a zapamćen: sljedeći put odmah HTTP', $show( $got ) );

// --- 5. HTTP-only with the key in the address: nothing over HTTP without the source's consent. ---
$got = r15_connect( 'c0000031f', array( 'auth' => 'embedded', 'url' => 'http://keyed.example.com/feed.xml?auth=k2' ) );
r10_check( 'failed' === $got['status'] && 'insecure' === $got['error'] && str_contains( $got['message'], 'Nešifrirani HTTP' ) && array( 'https:keyed.example.com:refused' => 1 ) === $got['requests'], 'samo HTTP + ključ bez dozvole: jasno upozorenje, ništa se ne šalje HTTP-om', $show( $got ) );
r10_check( ! str_contains( $got['message'], 'k2' ) && ! str_contains( $got['message'], '/feed.xml' ), 'upozorenje bez ključa i adrese', $got['message'] );
r10_check( 'X.' === Catalogs::kept( r10_id( 'c0000031f' ), 'X.', 'format' ), 'prvo povezivanje: poruka ne kaže da je katalog zadržan', '' );
$got = r15_connect( 'c00000320', array( 'auth' => 'embedded', 'url' => 'http://keyed.example.com/feed.xml?auth=k2', 'plain' => 'yes' ) );
r10_check( 'connected' === $got['status'] && 640 === $got['count'] && array( 'http:keyed.example.com:file' => 1 ) === $got['requests'] && in_array( 'connection.plain', $got['events'], true ), 'uz dozvolu „Dopusti”: povezano HTTP-om, u logu nešifrirana veza', $show( $got ) );
$got = r15_connect( 'c00000321', array( 'auth' => 'basic', 'user' => 'u', 'password' => 'p', 'url' => 'http://keyed.example.com/feed.xml' ) );
r10_check( 'failed' === $got['status'] && 'insecure' === $got['error'] && array() === $got['requests'], 'korisnik i lozinka, poslužitelj samo HTTP, bez dozvole: ne šalje se', $show( $got ) );

// --- 6. Unsafe redirects are refused before any request to the target. ---
$got = r15_connect( 'c00000322', array( 'auth' => 'none', 'url' => 'https://down.example.com/feed.xml' ) );
r10_check( 'failed' === $got['status'] && 'insecure' === $got['error'] && array( 'https:down.example.com:302' => 1 ) === $got['requests'], 'HTTPS → HTTP: odbijeno, HTTP se ne zove', $show( $got ) );
$got = r15_connect( 'c00000323', array( 'auth' => 'embedded', 'url' => 'https://cross.example.com/feed.xml?auth=k3' ) );
r10_check( 'failed' === $got['status'] && 'url' === $got['error'] && str_contains( $got['message'], 'https://other.example.com' ) && ! str_contains( $got['message'], 'k3' ) && array( 'https:cross.example.com:302' => 1 ) === $got['requests'], 'ključ se ne šalje drugom poslužitelju: odbijeno, drugi se ne zove', $show( $got ) );
$got = r15_connect( 'c00000324', array( 'auth' => 'none', 'url' => 'https://ssrf.example.com/feed.xml' ) );
r10_check( 'failed' === $got['status'] && 'url' === $got['error'] && array( 'https:ssrf.example.com:302' => 1 ) === $got['requests'], 'preusmjeravanje na unutarnju adresu (SSRF): odbijeno', $show( $got ) );
$got = r15_connect( 'c00000325', array( 'auth' => 'none', 'url' => 'https://loop.example.com/hop0' ) );
r10_check( 'failed' === $got['status'] && 'url' === $got['error'] && str_contains( $got['message'], 'više od ' . Net::MAX_REDIRECTS ) && array( 'https:loop.example.com:302' => 1 + Net::MAX_REDIRECTS ) === $got['requests'], 'najviše ' . Net::MAX_REDIRECTS . ' preusmjeravanja', $show( $got ) );
$got = r15_connect( 'c00000326', array( 'auth' => 'none', 'url' => 'https://pub.example.com/feed.xml' ) );
r10_check( 'connected' === $got['status'] && array( 'https:pub.example.com:302' => 1, 'https:cdn.example.com:file' => 1 ) === $got['requests'], 'javna datoteka bez prijave na drugom HTTPS poslužitelju: prati se', $show( $got ) );

// --- 7. The reported symptom and the "kept" note. ---
$body = R10_DIR . '/redirect-body.xml';
file_put_contents( $body, "<html>\r\n<head><title>301 Moved Permanently</title></head>\r\n<body>\r\n" );

try {
	$tag->invoke( null, $body );
	$symptom = '';
} catch ( Supplier_Error $error ) {
	$symptom = $error->reason . ': ' . $error->getMessage();
}

r10_check( 'format: XML katalog je nepotpun ili oštećen.' === $symptom, 'tijelo preusmjeravanja kao katalog bilo bi greška formata (prijavljeni simptom); parser ga više ne dobiva', $symptom );

$id = r10_id( 'c0000031a' );
Db::run( 'UPDATE {catalogs} SET refreshed_at = UTC_TIMESTAMP() WHERE connection_id = ? AND refreshed_at IS NULL', array( $id ) );
r10_check( str_ends_with( Catalogs::kept( $id, 'XML katalog je nepotpun ili oštećen.', 'format' ), 'Zadržan je zadnji ispravan katalog.' ) && 'Odbijeno.' === Catalogs::kept( $id, 'Odbijeno.', 'rejected' ), 'uz postojeći katalog oštećena datoteka kaže da je katalog zadržan (samo greška formata ili prazan katalog)', '' );

echo "SUMMARY\n";
