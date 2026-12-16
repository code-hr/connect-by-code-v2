<?php
/**
 * R15 photo redirects, in the isolated WordPress of korak-r15-redirect.sh, with simulated answers only:
 * photos and redirects are served in this process (r10/lib.php, NAME.status + NAME.headers), DNS answers
 * come from Net::$seam['resolve'], so neither a request nor a DNS lookup leaves the sandbox.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Hub\Suppliers\Msan;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require __DIR__ . '/../r10/lib.php';
require_once __DIR__ . '/../p2/local-env.php';
cbc_p2_license( 'business' );
r10_feeds(); // local-env answers every request itself; from here on the R10 answers serve.

const R15_S = 'c00000021';

global $wpdb;

// --- DNS of the test hosts. ---
Net::$seam['resolve'] = static function ( string $host ): array {
	$name = str_replace( '.cbc-r10.invalid', '', $host );

	return array(
		'int'   => array( '10.1.2.3' ),
		'mixed' => array( '93.184.216.34', 'fd12::1' ),
		'v6'    => array( '2606:4700:4700::1111' ),
		'map'   => array( '::ffff:127.0.0.1' ),
		'none'  => array(),
	)[ $name ] ?? array( '93.184.216.34' );
};

// --- What each request carried: URL, headers, cookies, certificate options. ---
$GLOBALS['r15_sent'] = array();
Net::$seam['sent']   = static function ( string $url, array $options ): void {
	$GLOBALS['r15_sent'][] = array(
		'url'     => $url,
		'headers' => (array) ( $options[ CURLOPT_HTTPHEADER ] ?? array() ),
		'cert'    => isset( $options[ CURLOPT_SSLCERT ] ) || isset( $options[ CURLOPT_SSLKEY ] ),
	);
};
add_filter(
	'pre_http_request',
	static function ( $pre, $args ) {
		if ( array() !== (array) ( $args['cookies'] ?? array() ) ) {
			$GLOBALS['r15_cookies'] = true;
		}

		return $pre;
	},
	1,
	2
);

/** A photo on a test host: a JPEG of its own colour, or a redirect (status + Location), or text. */
function r15_photo( string $host, string $name, ?string $to = null, int $status = 302, string $body = '' ): string {
	$dir = R10_DIR . '/photos/' . $host . '.cbc-r10.invalid';
	wp_mkdir_p( $dir );

		$file = $dir . '/' . basename( $name );

	if ( null !== $to ) {
		file_put_contents( "$file.status", (string) $status );
		file_put_contents( "$file.headers", wp_json_encode( array( 'location' => $to ) ) );
	} elseif ( '' !== $body ) {
		file_put_contents( $file, $body );
	} else {
		$image = imagecreatetruecolor( 400, 300 );
		imagefilledrectangle( $image, 0, 0, 399, 299, (int) hexdec( substr( md5( $host . $name ), 0, 6 ) ) );
		imagejpeg( $image, $file, 85 );
	}

	return 'https://' . $host . '.cbc-r10.invalid/' . $name;
}

function r15_asked( string $url ): int {
	return count( array_filter( (array) file( R10_DIR . '/requests.log' ), static fn( $l ) => $url === ( json_decode( $l, true )['url'] ?? '' ) ) );
}

function r15_att( string $sku ): int {
	return (int) get_post_thumbnail_id( (int) wc_get_product_id_by_sku( $sku ) );
}

function r15_drain(): void {
	global $wpdb;

	for ( $i = 0; $i < 30 && null !== $wpdb->get_var( 'SELECT 1 FROM ' . Schema::products() . ' WHERE images_at IS NOT NULL AND images_at <= ' . time() . ' LIMIT 1' ); $i++ ) { // phpcs:ignore WordPress.DB.PreparedSQL
		Media_Queue::run();
	}
}

$b = 'https://img-b.cbc-r10.invalid/';
$p = array(
	// 1: one redirect to another host.
	'R-01' => r15_photo( 'img-a', 'r1.jpg', $b . 'real1.jpg' ),
	// 3: three redirects (the limit), then the photo.
	'R-03' => r15_photo( 'img-a', 'r3.jpg', r15_photo( 'img-c', 'r3b.jpg', r15_photo( 'img-d', 'r3c.jpg', $b . 'real3.jpg', 307 ), 301 ), 308 ),
	// 4: four redirects: one too many.
	'R-04' => r15_photo( 'img-a', 'r4.jpg', r15_photo( 'img-c', 'r4b.jpg', r15_photo( 'img-d', 'r4c.jpg', r15_photo( 'img-e', 'r4d.jpg', $b . 'real4.jpg' ) ) ) ),
	// 5: a loop.
	'R-05' => r15_photo( 'img-a', 'r5.jpg', 'https://img-c.cbc-r10.invalid/r5b.jpg' ),
	// 6: to http.
	'R-06' => r15_photo( 'img-a', 'r6.jpg', 'http://img-b.cbc-r10.invalid/real6.jpg' ),
	// 7: to a name that resolves inside.
	'R-07' => r15_photo( 'img-a', 'r7.jpg', 'https://int.cbc-r10.invalid/real7.jpg' ),
	// 8: to a name with a public and a private (IPv6) address.
	'R-08' => r15_photo( 'img-a', 'r8.jpg', 'https://mixed.cbc-r10.invalid/real8.jpg' ),
	// 9: with a login in the address.
	'R-09' => r15_photo( 'img-a', 'r9.jpg', 'https://u:p@img-b.cbc-r10.invalid/real9.jpg' ),
	// 10: to another port.
	'R-10' => r15_photo( 'img-a', 'r10.jpg', 'https://img-b.cbc-r10.invalid:8443/real10.jpg' ),
	// 11: relative, same host.
	'R-11' => r15_photo( 'img-a', 'r11.jpg', '/real11.jpg' ),
	// 12: to a host with IPv6 only (public).
	'R-12' => r15_photo( 'img-a', 'r12.jpg', 'https://v6.cbc-r10.invalid/real12.jpg' ),
	// 13: to an IPv4-mapped loopback literal; 14: to a private IPv4 literal; 15: to a name without address.
	'R-13' => r15_photo( 'img-a', 'r13.jpg', 'https://[::ffff:127.0.0.1]/real13.jpg' ),
	'R-14' => r15_photo( 'img-a', 'r14.jpg', 'https://192.168.1.10/real14.jpg' ),
	'R-15' => r15_photo( 'img-a', 'r15.jpg', 'https://none.cbc-r10.invalid/real15.jpg' ),
	// 16: the redirect leads to text, not a photo.
	'R-16' => r15_photo( 'img-a', 'r16.jpg', r15_photo( 'img-b', 'text16.jpg', null, 302, 'no image here' ) ),
	// 17: another address and redirect, the same bytes as photo 1: the same attachment.
	'R-17' => r15_photo( 'img-a', 'r17.jpg', $b . 'copy1.jpg' ),
	// 18: the next host is held by the call gate.
	'R-18' => r15_photo( 'img-a', 'r18.jpg', 'https://img-h.cbc-r10.invalid/real18.jpg' ),
);
r15_photo( 'img-b', 'real1.jpg' );
r15_photo( 'img-c', 'r5b.jpg', 'https://img-a.cbc-r10.invalid/r5.jpg' );
r15_photo( 'img-b', 'real3.jpg' );
r15_photo( 'img-b', 'real4.jpg' );
r15_photo( 'img-a', 'real11.jpg' );
r15_photo( 'v6', 'real12.jpg' );
r15_photo( 'img-h', 'real18.jpg' );
copy( R10_DIR . '/photos/img-b.cbc-r10.invalid/real1.jpg', R10_DIR . '/photos/img-b.cbc-r10.invalid/copy1.jpg' );
foreach ( array( 'real6.jpg', 'real9.jpg', 'real10.jpg' ) as $name ) {
	r15_photo( 'img-b', $name );
}
foreach ( array( 'int' => 'real7.jpg', 'mixed' => 'real8.jpg', 'none' => 'real15.jpg' ) as $host => $name ) {
	r15_photo( $host, $name );
}

Calls::hold( Calls::media( R15_S, 'https://img-h.cbc-r10.invalid/x' ), 600 );

$rows = array();
foreach ( $p as $sku => $url ) {
	$rows[] = array( 'sifra' => $sku, 'naziv' => 'Preusmjeravanje ' . $sku, 'grupa' => 'Foto', 'vpc' => '10', 'kolicina' => '5', 'slika' => $url );
}
r10_csv( 'r.csv', $rows );
// A new product without a photo address is skipped (V1), so a product whose photo fails stays; the shop
// default keeps all of them for this test.
update_option( 'cbc_settings', array_merge( (array) get_option( 'cbc_settings', array() ), array( 'skip_no_image' => false ) ) );
$saved = r10_connect( R15_S, 'R15 preusmjeravanja', 'r.csv', '', null, array( 'slika' => 'image' ) );
r10_check( empty( $saved['error'] ) && count( $p ) === count( array_filter( array_keys( $p ), static fn( $s ) => wc_get_product_id_by_sku( $s ) > 0 ) ), 'uvoz proizvoda s fotografijama na adresama koje preusmjeravaju', wp_json_encode( $saved['error'] ?? '' ) . ' ' . implode( ',', array_filter( array_keys( $p ), static fn( $s ) => 0 === wc_get_product_id_by_sku( $s ) ) ) );
r15_drain();

$src = static fn( int $id ): array => $id > 0 ? get_post_meta( $id, Product_Media::SOURCE, false ) : array();

r10_check( r15_att( 'R-01' ) > 0 && 1 === r15_asked( $p['R-01'] ) && 1 === r15_asked( $b . 'real1.jpg' ) && in_array( $b . 'real1.jpg', $src( r15_att( 'R-01' ) ), true ), 'jedno preusmjeravanje na drugi host: fotografija, po jedan zahtjev po adresi, privitak zna i konačnu adresu', wp_json_encode( $src( r15_att( 'R-01' ) ) ) );
r10_check( r15_att( 'R-03' ) > 0 && 1 === r15_asked( $b . 'real3.jpg' ), 'tri preusmjeravanja (granica, 301/307/308): fotografija' );
r10_check( 0 === r15_att( 'R-04' ) && 0 === r15_asked( $b . 'real4.jpg' ) && 1 === r15_asked( 'https://img-e.cbc-r10.invalid/r4d.jpg' ), 'četvrto preusmjeravanje se ne prati, nema privitka' );
r10_check( 0 === r15_att( 'R-05' ) && r15_asked( $p['R-05'] ) <= 3, 'petlja preusmjeravanja se prekida', r15_asked( $p['R-05'] ) . ' zahtjeva prve adrese (3 pokušaja reda)' );
foreach ( array( 'R-06' => array( 'http', 'http://img-b.cbc-r10.invalid/real6.jpg' ), 'R-07' => array( 'interna adresa (DNS 10.x)', 'https://int.cbc-r10.invalid/real7.jpg' ), 'R-08' => array( 'host s javnom i privatnom IPv6 adresom', 'https://mixed.cbc-r10.invalid/real8.jpg' ), 'R-09' => array( 'pristupni podaci u adresi', 'https://u:p@img-b.cbc-r10.invalid/real9.jpg' ), 'R-10' => array( 'port 8443', 'https://img-b.cbc-r10.invalid:8443/real10.jpg' ), 'R-13' => array( 'IPv4-mapirana loopback IPv6 adresa', 'https://[::ffff:127.0.0.1]/real13.jpg' ), 'R-14' => array( 'privatna IPv4 adresa', 'https://192.168.1.10/real14.jpg' ), 'R-15' => array( 'host bez adrese', 'https://none.cbc-r10.invalid/real15.jpg' ) ) as $sku => [ $why, $target ] ) {
	$hit = count( array_filter( $GLOBALS['r15_sent'], static fn( $s ) => str_contains( $s['url'], (string) wp_parse_url( $target, PHP_URL_PATH ) ) ) );
	r10_check( 0 === r15_att( $sku ) && 0 === $hit, 'odbijeno odredište: ' . $why . ' (bez zahtjeva prema njemu, bez privitka)', $hit . ' zahtjeva' );
}
r10_check( r15_att( 'R-11' ) > 0 && 1 === r15_asked( 'https://img-a.cbc-r10.invalid/real11.jpg' ), 'relativno preusmjeravanje na istom hostu: fotografija' );
r10_check( r15_att( 'R-12' ) > 0, 'odredište samo s javnom IPv6 adresom: fotografija' );
r10_check( 0 === r15_att( 'R-16' ), 'preusmjeravanje na tekst: stvarni format se provjerava, nema privitka' );
r10_check( r15_att( 'R-17' ) > 0 && r15_att( 'R-17' ) === r15_att( 'R-01' ), 'druga adresa i preusmjeravanje do iste fotografije: isti privitak (SHA-256)', r15_att( 'R-17' ) . ' / ' . r15_att( 'R-01' ) );
r10_check( 0 === r15_att( 'R-18' ) && 0 === r15_asked( 'https://img-h.cbc-r10.invalid/real18.jpg' ), 'zadržan host odredišta (regulator): bez zahtjeva prema njemu, fotografija čeka' );

// Every hop through the gate: each host has its own call row; only Accept and validators, no cookies.
$methods = array_column( Db::rows( 'SELECT method FROM {calls} WHERE supplier = ?', array( R15_S ) ), 'method' );
r10_check( array() === array_diff( array( 'image:img-a.cbc-r10.invalid', 'image:img-b.cbc-r10.invalid', 'image:img-c.cbc-r10.invalid', 'image:img-d.cbc-r10.invalid', 'image:img-e.cbc-r10.invalid', 'image:v6.cbc-r10.invalid' ), $methods ), 'svaki skok kroz regulator: zapis poziva po hostu odredišta', implode( ', ', $methods ) );
$headers = array_unique( array_merge( ...array_map( static fn( $s ) => array_map( static fn( $h ) => strtolower( strtok( $h, ':' ) ), $s['headers'] ), $GLOBALS['r15_sent'] ) ) );
r10_check( array() === array_diff( $headers, array( 'accept', 'if-none-match', 'if-modified-since' ) ) && empty( $GLOBALS['r15_cookies'] ) && array() === array_filter( array_column( $GLOBALS['r15_sent'], 'cert' ) ), 'bez autentikacije, kolačića i certifikata u zahtjevima fotografija', implode( ', ', $headers ) );

// The held host is released: the photo comes (the chain starts again at its address).
Db::run( 'UPDATE {calls} SET allowed_at = 0 WHERE method = ?', array( 'image:img-h.cbc-r10.invalid' ) );
$wpdb->query( 'UPDATE ' . Schema::products() . ' SET images_at = 1 WHERE images_at IS NOT NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL
r15_drain();
r10_check( r15_att( 'R-18' ) > 0 && 1 === r15_asked( 'https://img-h.cbc-r10.invalid/real18.jpg' ), 'nakon zadržavanja: fotografija, jedan zahtjev prema zadržanom hostu' );

// --- A product whose photo is the final address of photo 1: no download. ---
$atts   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
$mark   = count( (array) file( R10_DIR . '/requests.log' ) );
$rows[] = array( 'sifra' => 'R-19', 'naziv' => 'Konačna adresa', 'grupa' => 'Foto', 'vpc' => '10', 'kolicina' => '5', 'slika' => $b . 'real1.jpg' );
$rows[] = array( 'sifra' => 'R-20', 'naziv' => 'Preusmjeravanje na poznatu', 'grupa' => 'Foto', 'vpc' => '10', 'kolicina' => '5', 'slika' => r15_photo( 'img-a', 'r20.jpg', $b . 'real3.jpg' ) );
r10_csv( 'r.csv', $rows );
r10_refresh( R15_S );
r10_sync( R15_S );
r15_drain();
$photos = array_filter( array_slice( (array) file( R10_DIR . '/requests.log' ), $mark ), static fn( $l ) => ! str_contains( $l, R10_HOST ) );
r10_check( r15_att( 'R-19' ) === r15_att( 'R-01' ) && 0 === r15_asked( $b . 'real1.jpg' ) - 1, 'proizvod s konačnom adresom već preuzete fotografije: isti privitak, bez preuzimanja', wp_json_encode( array_values( $photos ) ) );
r10_check( r15_att( 'R-20' ) === r15_att( 'R-03' ) && 1 === r15_asked( $b . 'real3.jpg' ) && 1 === r15_asked( $p['R-01'] ) && 1 === count( $photos ), 'preusmjeravanje na poznatu fotografiju: samo zahtjev preusmjeravanja, bez ponovnog preuzimanja', count( $photos ) . ' zahtjeva za fotografije' );
r10_check( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) === $atts, 'bez novih privitaka (bez duplikata)' );
$atts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
$sizes = 0;
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => Product_Media::SOURCE ) ) as $att ) { // phpcs:ignore WordPress.DB.SlowDBQuery
	$sizes += count( (array) ( wp_get_attachment_metadata( $att )['sizes'] ?? array() ) );
}
r10_check( 0 === $sizes, 'originali bez dodatnih veličina', $atts . ' privitaka' );

// --- Unchanged resync: no photo request. ---
$mark = count( (array) file( R10_DIR . '/requests.log' ) );
r10_refresh( R15_S );
r10_sync( R15_S );
r15_drain();
$photos = array_filter( array_slice( (array) file( R10_DIR . '/requests.log' ), $mark ), static fn( $l ) => ! str_contains( $l, R10_HOST ) );
r10_check( array() === $photos, 'ponovna sinkronizacija: bez zahtjeva za fotografije (ni za adrese koje preusmjeravaju)', count( $photos ) . ' zahtjeva' );

// --- A protected photo (MSAN): the certificate goes only to its own server. ---
$key  = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
$cert = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'R15' ), $key ), null, $key, 30 );
openssl_x509_export( $cert, $cert_pem );
openssl_pkey_export( $key, $key_pem );
$creds = array( 'cert' => $cert_pem, 'key' => $key_pem );
$m1    = r15_photo( 'b2b', 'slike/m1.jpg', '/slike/m2.jpg' );
r15_photo( 'b2b', 'slike/m2.jpg', 'https://img-b.cbc-r10.invalid/m3.jpg' );
r15_photo( 'img-b', 'm3.jpg' );
$GLOBALS['r15_sent'] = array();
$file                = wp_tempnam( 'r15-msan' );
try {
	( new Msan() )->image( $creds, $m1, $file, 20, Product_Media::MAX_PIXELS );
	$error = '';
} catch ( Supplier_Error $e ) {
	$error = $e->getMessage();
}
$certs = array_map( static fn( $s ) => (string) wp_parse_url( $s['url'], PHP_URL_PATH ) . '=' . ( $s['cert'] ? 'cert' : '-' ), $GLOBALS['r15_sent'] );
r10_check( '' === $error && Product_Media::is_image( $file ) && array( '/slike/m1.jpg=cert', '/slike/m2.jpg=cert', '/m3.jpg=-' ) === $certs, 'zaštićena fotografija: certifikat samo na istom poslužitelju, na drugo odredište bez certifikata', $error . ' ' . implode( ', ', $certs ) );
wp_delete_file( $file );

// --- Net::redirect alone. ---
$cases = array(
	array( 'https://a.cbc-r10.invalid/x', 'https://img-b.cbc-r10.invalid/y.jpg', true ),
	array( 'https://a.cbc-r10.invalid/x', 'HTTPS://IMG-B.cbc-r10.invalid:443/y.jpg#frag', true ),
	array( 'https://a.cbc-r10.invalid/x', 'ftp://img-b.cbc-r10.invalid/y.jpg', false ),
	array( 'https://a.cbc-r10.invalid/x', '//int.cbc-r10.invalid/y.jpg', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://[fe80::1]/y.jpg', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://[fd00::1]/y.jpg', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://[2606:4700:4700::1111]/y.jpg', true ),
	array( 'https://a.cbc-r10.invalid/x', 'https://169.254.169.254/latest', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://100.64.0.1/y', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://0x7f000001/y', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://2130706433/y', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://0177.0.0.1/y', false ),
	array( 'https://a.cbc-r10.invalid/x', 'https://map.cbc-r10.invalid/y', false ),
	array( 'https://a.cbc-r10.invalid/x', "https://img-b.cbc-r10.invalid/a\r\nSet-Cookie: x", false ),
	array( 'https://a.cbc-r10.invalid/x', '', false ),
);
$bad = array();
foreach ( $cases as [ $from, $to, $ok ] ) {
	if ( ( '' !== Net::redirect( $from, $to ) ) !== $ok ) {
		$bad[] = $to;
	}
}
r10_check( array() === $bad, 'provjera odredišta: shema, port, IPv4/IPv6 privatne i posebne adrese, DNS, kontrolni znakovi (' . count( $cases ) . ' slučajeva)', implode( ' | ', $bad ) );

r10_summary();
