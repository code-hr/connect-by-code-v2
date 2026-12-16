<?php
/**
 * korak-r12: where the trigger may send a wake (SSRF, DNS rebinding, addresses, paths), production guard
 * without the test map. No request leaves the process: the resolver is a stub.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Central\Guard;

require __DIR__ . '/lib.php';

$hosts = array( 'localhost', 'shop.local', 'x.internal', 'a.test', 'b.example', 'c.invalid', 'nas.lan', '127.0.0.1', '8.8.8.8', '[::1]', 'foo', '-bad.hr', 'shop.hr:8080', 'shop.hr/x', 'Shop.HR', 'user@shop.hr', str_repeat( 'a', 63 ) . '.' . str_repeat( 'b', 130 ) . '.hr' );
$bad   = array_filter( $hosts, static fn( string $h ): bool => Guard::host_ok( $h ) );
r12_check( array() === $bad, 'lokalni, posebni, IP i neispravni nazivi odbijeni (' . count( $hosts ) . ')', implode( ', ', $bad ) );
r12_check( Guard::host_ok( 'trgovina.hr' ) && Guard::host_ok( 'shop.code.hr' ), 'javna domena prihvaćena' );

$private = array( '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.1.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '198.18.0.1', '192.0.2.1', '::1', '::', 'fe80::1', 'fc00::1', 'fd12::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2001:db8::1', '2002:a00:1::1', '2001::1', 'ff02::1', 'not-an-ip' );
$open  = array_filter( $private, static fn( string $ip ): bool => Guard::public_ip( $ip ) );
r12_check( array() === $open, 'privatne, rezervirane, link-local, CGNAT, metadata, mapirane i multicast adrese odbijene (' . count( $private ) . ')', implode( ', ', $open ) );
r12_check( Guard::public_ip( '1.1.1.1' ) && Guard::public_ip( '2606:4700:4700::1111' ), 'javne IPv4 i IPv6 adrese prihvaćene' );

$paths = array( '/..', '/a/../b', '/./x', '/a?b', '/a#b', '/a@b', '/a b', 'a', '/a/b/c/d/e/f', '//x' );
$bad   = array_filter( $paths, static fn( string $p ): bool => Guard::path_ok( $p ) );
r12_check( array() === $bad, 'putanje s točkama, upitima, znakovima ili predugačke odbijene', implode( ', ', $bad ) );

$guard  = new Guard( static fn( string $h ): array => array( '8.8.8.8' ) );
$target = $guard->target( 'trgovina.hr', '/shop', 'pretty' );
r12_check( is_array( $target ) && 'https://trgovina.hr/shop/wp-json/cbc/v1/wake' === $target['url'] && 'trgovina.hr:443:8.8.8.8' === $target['pin'], 'samo HTTPS, port 443, fiksna ruta, veza vezana na provjerenu adresu', wp_json_encode( $target ) );
$plain = $guard->target( 'trgovina.hr', '', 'plain' );
r12_check( is_array( $plain ) && 'https://trgovina.hr/?rest_route=/cbc/v1/wake' === $plain['url'], 'bez lijepih poveznica: ista ruta kroz rest_route' );
$six = ( new Guard( static fn(): array => array( '2606:4700:4700::1111' ) ) )->target( 'trgovina.hr', '', 'pretty' );
r12_check( is_array( $six ) && 'trgovina.hr:443:[2606:4700:4700::1111]' === $six['pin'], 'IPv6 vezan ispravno' );

$rebind = ( new Guard( static fn(): array => array( '8.8.8.8', '10.0.0.1' ) ) )->target( 'trgovina.hr', '', 'pretty' );
r12_check( 'address' === $rebind, 'DNS s jednom privatnom adresom odbijen (rebinding)', is_string( $rebind ) ? $rebind : 'prihvaćen' );
r12_check( 'address' === ( new Guard( static fn(): array => array( '127.0.0.1' ) ) )->target( 'trgovina.hr', '', 'pretty' ), 'domena koja pokazuje na localhost odbijena' );
r12_check( 'dns' === ( new Guard( static fn(): array => array() ) )->target( 'trgovina.hr', '', 'pretty' ), 'domena bez adrese odbijena' );
r12_check( 'host' === $guard->target( 'localhost', '', 'pretty' ) && 'path' === $guard->target( 'trgovina.hr', '/..', 'pretty' ), 'neispravna domena ili putanja nikad ne dolaze do DNS-a' );

// The test map exists only when a test builds the guard with it; even then only 127.0.0.1.
$test = new Guard( static fn(): array => array(), array( 'a.cbc-sandbox.hr' => '10.0.0.1:80' ) );
r12_check( 'address' === $test->target( 'a.cbc-sandbox.hr', '', 'pretty' ), 'testna iznimka prihvaća samo 127.0.0.1' );

// Beats: an address the shop reports is checked the same way; a host with no license is refused.
[ $code ] = r12_trigger()->beat( (string) wp_json_encode( array( 'mac' => 'x' ) ), time() );
r12_check( 400 === $code, 'neispravna prijava odbijena (400)' );

r12_summary();
