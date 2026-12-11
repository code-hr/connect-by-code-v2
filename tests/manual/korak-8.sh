#!/usr/bin/env bash
# Ručna provjera koraka 8 (izvori): klijentski certifikat (.p12/.pem) preko HTTPS-a, FTP i FTPS,
# SFTP, čarobnjak i kartica Povezivanje.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog stvarnog
# dobavljača.
#
# Certifikati (testni CA, poslužitelj localhost, klijenti) nastaju u privremenoj mapi pri svakom
# pokretanju i brišu se na kraju. Testni CA nije u javnom skupu: HTTPS poslužitelj s certifikatom je
# pouzdan samo preko CA lanca iz klijentskih datoteka (.p12 ili ca.pem), kao kod MSAN-a. HTTPS s klijentskim certifikatom poslužuje `openssl s_server`
# (traži certifikat) iz te mape: sintetički MSAN uzorci iz tests/fixtures pod imenima MSAN servisa.
# FTP, FTPS i SFTP poslužitelji su Docker kontejneri, samo ako je Docker već instaliran i pokrenut;
# inače se te provjere preskaču uz poruku. Dobavljači su test-k8-*, ništa se ne primjenjuje u
# trgovinu (samo staging), a na kraju se uklanjaju profili, staging, certifikati, zapamćeni SFTP
# ključevi i zapisi poziva iz testa te se proizvodi i veze pravih dobavljača uspoređuju prije i poslije.
#
# Limit dobavljača (min_interval): lokalni HTTP poslužitelj (php -S), s_server i FTP poslužitelj broje
# zahtjeve; proba + prvi uvoz = jedan zahtjev po izvoru, ponovna proba unutar intervala = nijedan,
# promjena postavki = novi zahtjev, greška se ne ponavlja prije isteka intervala.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
MODE="check"

for arg in "$@"; do
	case "$arg" in
		--reset) MODE="reset" ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak8)"
PHP_FILE="$WORK/korak8.php"
OUT="$WORK/out.txt"
STARTED=$(date +%s)
CERT_PORT=10443
FTP_PORT=2121
FTPS_PORT=2990
SFTP_PORT=2222
HTTP_PORT=10480
HTTP_PID=""
SERVER_PID=""
DOCKER=0
: > "$OUT"
mkdir -p "$WORK/certs" "$WORK/www"

cat > "$PHP_FILE" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Cert;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Source\Http;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Crypto;

global $wpdb;

require $args[2] . '/tests/admin-harness.php';

// Only the test suppliers count (the MSAN template, the supplier limit): independent of the shop's real suppliers.
cbc_test_isolate_suppliers();
require $args[2] . '/tests/private-dir.php';
// Certificates and kept downloads of the test live in its own folder: the shop's are out of reach.
$shop_dir = cbc_test_private_dir( $args[1] . '/private' );

[ $phase, $work, $plugin ] = $args;
$ports  = array_map( 'intval', explode( ',', $args[3] ?? '0,0,0,0,0' ) );
$docker = '1' === ( $args[4] ?? '0' );
$certs  = "{$work}/certs/";
$pin    = 'Pin-K8-7319';
$base   = "https://localhost:{$ports[0]}";
$feed   = Schema::feed();
$fx     = $plugin . '/tests/fixtures/';

$check = static function ( string $label, $expected, $actual ): bool {
	$pass = (string) $expected === (string) $actual;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
$info  = static fn( string $text ) => print( "      {$text}\n" );
$skip  = static fn( string $text ) => print( "SKIP  {$text}\n" );
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$real  = static function () use ( $wpdb ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ), count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k8-' ) ) );
$files = static fn() => array_map( 'basename', (array) glob( Certs::dir() . '/cert-*.bin' ) );
$temps = static fn() => count( (array) glob( get_temp_dir() . 'cbc-cert*' ) );
// The test CA signs the local servers; only this process trusts it (FTPS; HTTPS with a client
// certificate gets it from the client files).
$trust = static fn() => add_filter( 'cbc_ca_bundle', static fn() => "{$work}/certs/ca.pem" );
$raw   = static fn( string $name ) => (string) file_get_contents( $certs . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$store = static function ( $files, string $pin ): string {
	try {
		return Certs::store( (array) $files, $pin );
	} catch ( \InvalidArgumentException $e ) {
		return 'odbijeno: ' . $e->getMessage();
	}
};
$msan  = static function ( string $id, array $values ) use ( $plugin ): Profile {
	$data       = json_decode( (string) file_get_contents( $plugin . '/profiles/msan.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$data['id'] = $id;

	return Profiles::save( $data, $values );
};
$ftp   = static function ( string $url, string $user = 'cbc', string $pass = 'Ftp-K8-tajna', string $transport = 'ftp' ): Profile {
	return Profile::from_array(
		array(
			'id'      => 'test-k8-ftp',
			'vars'    => array( 'url' => array( 'secret' => true ), 'user' => array(), 'pass' => array( 'secret' => true ) ),
			'sources' => array( array( 'id' => 'feed', 'transport' => $transport, 'url' => '{url}', 'record' => '/NewDataSet/Table', 'format' => 'xml', 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'fields' => array( 'sku' => 'ProductCode', 'name' => 'ProductName' ) ) ),
		),
		array( 'url' => $url, 'user' => $user, 'pass' => $pass )
	);
};
$fetch = static function ( Profile $p, array $state = array() ) {
	$source = Ftp::class;
	$f      = ( new $source() )->fetch( $p->sources[0], $p, $state );
	$size   = $f->ok() ? (int) filesize( $f->file ) : 0;
	$f->cleanup();

	return array( $f, $size );
};
$clean = static function () use ( $wpdb, $feed, $ours ): void {
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	$wpdb->query( "DELETE FROM {$feed} WHERE supplier LIKE 'test-k8-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	Alerts::forget( 'test-k8-msan' );
};

// Each phase starts without the test's records of calls and kept downloads; the real ones stay.
$fresh = static function () use ( $work ): void {
	$start = json_decode( (string) @file_get_contents( "{$work}/recent" ), true ) ?: array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	update_option( 'cbc_recent', $start, false );
	foreach ( (array) glob( Certs::dir() . '/feed-*.bin' ) as $kept ) {
		// Only downloads this run kept: the shop's own (a wizard probe's sample) were listed at the start.
		if ( ! in_array( basename( $kept ), explode( "\n", (string) file_get_contents( "{$work}/feeds" ) ), true ) ) {
			wp_delete_file( $kept );
		}
	}
};
// Requests the local servers saw: s_server logs FILE:<name>, php -S logs the path, vsftpd OK DOWNLOAD.
$hits = static function ( string $what ) use ( $work ): int {
	return match ( $what ) {
		'https' => substr_count( (string) @file_get_contents( "{$work}/s_server.log" ), 'FILE:' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		'http'  => count( file( "{$work}/http/hits.log" ) ?: array() ),
		'ftp'   => substr_count( (string) shell_exec( 'docker logs cbc-k8-ftp 2>&1' ), 'OK DOWNLOAD' ),
	};
};
$probe_of = static function ( array $data, array $values ) use ( $admin ): array {
	wp_set_current_user( $admin );
	$token = Probe::start( $data, $values, false );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
	$draft = (array) get_transient( Probe::DRAFT . $token );
	delete_transient( Probe::DRAFT . $token );

	return (array) ( $draft['probe'] ?? array() );
};
$fresh_phase = in_array( $phase, array( 'cert', 'ftp', 'sftp', 'wizard', 'supplier', 'limit' ), true );
if ( $fresh_phase && is_readable( "{$work}/feeds" ) ) {
	$fresh();
}

switch ( $phase ) {
	case 'start':
		if ( '1' === ( $args[5] ?? '0' ) || $ours() ) {
			echo "== Ostaci prethodnog pokretanja\n";
			$clean();
			$info( 'uklonjeni profili i staging test-k8-*' );
		}
		file_put_contents( "{$work}/snapshot", $real() );
		file_put_contents( "{$work}/files", implode( "\n", $files() ) );
		file_put_contents( "{$work}/shopdir", cbc_test_private_state( $shop_dir ) );
		file_put_contents( "{$work}/feeds", implode( "\n", array_map( 'basename', (array) glob( Certs::dir() . '/feed-*.bin' ) ) ) );
		file_put_contents( "{$work}/keys", wp_json_encode( get_option( 'cbc_host_keys', array() ) ) );
		file_put_contents( "{$work}/recent", wp_json_encode( get_option( 'cbc_recent', array() ) ) );
		file_put_contents( "{$work}/temps", (string) $temps() );

		// Test certificates, made by PHP's own OpenSSL: CA, server localhost, clients.
		$cnf = "{$work}/openssl.cnf";
		file_put_contents( $cnf, "[req]\ndistinguished_name=dn\n[dn]\n[srv]\nsubjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n[cli]\nbasicConstraints=CA:FALSE\nextendedKeyUsage=clientAuth\n" );
		$opt  = static fn( string $ext ) => array( 'config' => $cnf, 'x509_extensions' => $ext, 'digest_alg' => 'sha256' );
		$key  = static fn() => openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		$make = static function ( string $cn, $signer, $signer_key, int $days, string $ext ) use ( $key, $opt ) {
			$k   = $key();
			$csr = openssl_csr_new( array( 'commonName' => $cn ), $k, $opt( $ext ) );

			return array( openssl_csr_sign( $csr, $signer, $signer_key ?? $k, $days, $opt( $ext ), random_int( 1, PHP_INT_MAX ) ), $k );
		};
		[ $ca, $ca_key ]       = $make( 'CBC Test CA', null, null, 400, 'ca' );
		[ $other, $other_key ] = $make( 'Drugi CA', null, null, 400, 'ca' );
		[ $srv, $srv_key ]     = $make( 'localhost', $ca, $ca_key, 400, 'srv' );
		// A client .p12 carries the CA chain (as MSAN's does); -noca.p12 does not.
		$out = static function ( string $name, $x509, $k = null, ?string $p12_pin = null, array $chain = array() ) use ( $certs ): void {
			openssl_x509_export_to_file( $x509, "{$certs}{$name}.pem" );
			if ( $k ) {
				openssl_pkey_export_to_file( $k, "{$certs}{$name}.key" );
			}
			if ( null !== $p12_pin ) {
				openssl_pkcs12_export_to_file( $x509, "{$certs}{$name}.p12", $k, $p12_pin, array( 'extracerts' => $chain ) );
				openssl_pkcs12_export_to_file( $x509, "{$certs}{$name}-noca.p12", $k, $p12_pin );
			}
		};
		$out( 'ca', $ca );
		$out( 'server', $srv, $srv_key );
		foreach ( array( 'client' => array( $ca, $ca_key, 400 ), 'foreign' => array( $other, $other_key, 400 ), 'soon' => array( $ca, $ca_key, 10 ), 'expired' => array( $ca, $ca_key, 0 ) ) as $name => [ $by, $by_key, $days ] ) {
			[ $x, $k ] = $make( "cbc-k8-{$name}", $by, $by_key, $days, 'cli' );
			$out( $name, $x, $k, $pin, array( $ca ) );
		}
		openssl_pkey_export_to_file( openssl_pkey_get_private( (string) file_get_contents( "{$certs}client.key" ) ), "{$certs}client-enc.key", $pin );

		// The MSAN services as the local HTTPS server serves them.
		foreach ( array( 'GetProductsList.aspx' => 'msan-products.xml', 'GetProductsPriceList.aspx' => 'msan-prices.xml' ) as $to => $from ) {
			if ( is_file( $fx . $from ) ) {
				copy( $fx . $from, "{$work}/www/{$to}" );
			}
		}
		echo is_file( "{$work}/www/GetProductsList.aspx" ) ? '' : "SKIP  sintetički MSAN uzorci nisu u tests/fixtures/\n";
		break;

	case 'cert':
		echo "== Certifikat: spremanje\n";
		$before = $files();
		$name   = $store( $raw( 'client.p12' ), $pin );
		$path   = Certs::dir() . '/' . $name;
		$check( '.p12 s ispravnim PIN-om', 'spremljeno', Certs::is_name( $name ) ? 'spremljeno' : $name );
		$check( 'mapa shopa izvan javnog weba (ili zaštićena)', 'da', ( ! str_starts_with( $shop_dir, untrailingslashit( ABSPATH ) ) || is_file( $shop_dir . '/.htaccess' ) ) ? 'da' : 'ne' );
		$info( 'mapa certifikata shopa: ' . $shop_dir . '; test koristi zasebnu: ' . Certs::dir() );
		$check( 'datoteka šifrirana i samo za vlasnika', 'šifrirano/0600', ( '' === Crypto::decrypt( 'x' . file_get_contents( $path ) ) && false === strpos( (string) file_get_contents( $path ), "\x30\x82" ) ? 'šifrirano' : 'čitljivo' ) . '/' . substr( sprintf( '%o', fileperms( $path ) ), -4 ) );
		$check( 'rok valjanosti pročitan', gmdate( 'Y-m-d', time() + 400 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', Certs::expiry( $name, $pin ) ) );
		$check( 'pogrešan PIN', 'odbijeno: PIN ne odgovara', str_contains( $store( $raw( 'client.p12' ), 'krivi' ), 'PIN ne odgovara' ) ? 'odbijeno: PIN ne odgovara' : 'spremljeno' );
		$says = static fn( string $got, string $want ) => str_contains( $got, $want ) ? $want : $got;
		$forms = array(
			'tri PEM datoteke i zaporka'       => array( array( $raw( 'ca.pem' ), $raw( 'client.pem' ), $raw( 'client-enc.key' ) ), $pin ),
			'jedna spojena PEM datoteka'       => array( array( $raw( 'client-enc.key' ) . $raw( 'client.pem' ) . $raw( 'ca.pem' ) ), $pin ),
			'PEM s nešifriranim ključem, bez zaporke' => array( array( $raw( 'ca.pem' ), $raw( 'client.pem' ), $raw( 'client.key' ) ), '' ),
		);
		$stored = array( '.p12 i PIN' => array( $name, $pin ) );
		foreach ( $forms as $label => [ $upload, $pass ] ) {
			$got = $store( $upload, $pass );
			$check( "{$label}: spremljeno, rok pročitan", 'spremljeno/' . gmdate( 'Y-m-d', time() + 400 * DAY_IN_SECONDS ), ( Certs::is_name( $got ) ? 'spremljeno' : $got ) . '/' . gmdate( 'Y-m-d', Certs::is_name( $got ) ? Certs::expiry( $got, $pass ) : 0 ) );
			$stored[ $label ] = array( $got, $pass );
		}
		$check( 'PEM: pogrešna zaporka ključa', 'Zaporka privatnog ključa ne odgovara', $says( $store( $forms['tri PEM datoteke i zaporka'][0], 'krivi' ), 'Zaporka privatnog ključa ne odgovara' ) );
		$check( 'PEM: šifriran ključ bez zaporke', 'šifriran: upiši njegovu zaporku', $says( $store( $forms['tri PEM datoteke i zaporka'][0], '' ), 'šifriran: upiši njegovu zaporku' ) );
		$check( 'PEM: ključ ne odgovara certifikatu', 'Nijedan učitani certifikat ne odgovara', $says( $store( array( $raw( 'ca.pem' ), $raw( 'client.pem' ), $raw( 'foreign.key' ) ), '' ), 'Nijedan učitani certifikat ne odgovara' ) );
		$check( 'PEM: nedostaje ključ', 'Nedostaje privatni ključ', $says( $store( array( $raw( 'ca.pem' ), $raw( 'client.pem' ) ), '' ), 'Nedostaje privatni ključ' ) );
		$check( 'PEM: nedostaje certifikat', 'Nedostaje klijentski certifikat', $says( $store( array( $raw( 'client.key' ) ), '' ), 'Nedostaje klijentski certifikat' ) );
		$check( 'PEM: dva ključa', 'više privatnih ključeva', $says( $store( array( $raw( 'client.pem' ), $raw( 'client.key' ), $raw( 'foreign.key' ) ), '' ), 'više privatnih ključeva' ) );
		$check( 'dvije .p12 datoteke', 'samo jednu .p12', $says( $store( array( $raw( 'client.p12' ), $raw( 'foreign.p12' ) ), $pin ), 'samo jednu .p12' ) );
		$check( 'datoteka koja nije certifikat', 'odbijeno', str_starts_with( $store( 'nije certifikat', $pin ), 'odbijeno' ) ? 'odbijeno' : 'spremljeno' );
		$check( 'datoteka veća od 64 KB', 'odbijeno', str_starts_with( $store( str_repeat( 'x', Certs::MAX_BYTES + 1 ), $pin ), 'odbijeno' ) ? 'odbijeno' : 'spremljeno' );
		sleep( 1 );
		$check( 'istekao certifikat', 'odbijeno: istekao', str_contains( $store( $raw( 'expired.p12' ), $pin ), 'istekao' ) ? 'odbijeno: istekao' : 'spremljeno' );
		if ( is_file( $certs . 'legacy.p12' ) ) {
			$legacy = $store( $raw( 'legacy.p12' ), $pin );
			$check( 'stari .p12 (RC2): jasna poruka ili prihvaćen', 'da', ( str_contains( $legacy, 'zastarjelo' ) || Certs::is_name( $legacy ) ) ? 'da' : $legacy );
			$info( Certs::is_name( $legacy ) ? 'OpenSSL ovog PHP-a čita i stari .p12' : 'OpenSSL ovog PHP-a ne čita stari .p12; poruka upućuje na pretvorbu' );
			Certs::is_name( $legacy ) && Certs::delete( $legacy );
		} else {
			$skip( 'stari .p12: openssl naredba ga ne zna napraviti' );
		}

		if ( ! is_file( "{$work}/www/GetProductsList.aspx" ) || ! $ports[0] ) {
			$skip( 'HTTPS s certifikatom: nema uzoraka ili lokalnog poslužitelja' );
			break;
		}

		echo "== Certifikat: dohvat (MSAN predložak, lokalni HTTPS koji traži certifikat, CA samo u klijentskoj datoteci)\n";
		$profile = $msan( 'test-k8-msan', array( 'base_url' => $base, 'cert' => $name, 'cert_pin' => $pin ) );
		$result  = ( new Fetcher() )->run( $profile, '', true );
		$check( 'katalog i cjenik: status i broj zapisa', 'ok:30/ok:30', implode( '/', array_map( static fn( $r ) => $r['status'] . ':' . ( $r['records'] ?? 0 ), $result ) ) );
		$row = (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", 'test-k8-msan', 'TST-0001' ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( 'mapiranje po specifikaciji: naziv, brend, kategorija u dvije razine, PartNo, slika proizvoda', 'Lenovo testni proizvod 1/Lenovo/Računalo > Prijenosnik/PN-LEN-001/da', implode( '/', array( $row['name'] ?? '', $row['brand'] ?? '', implode( ' > ', (array) ( $row['category_path'] ?? array() ) ), $row['attributes']['PartNo'] ?? '', '' !== ( $row['image'] ?? '' ) ? 'da' : 'ne' ) ) );
		$row3 = (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", 'test-k8-msan', 'TST-0003' ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( 'opis iz jednog ključa (marketinški; prazan ostaje prazan, bez rezervnog tehničkog); kategorija bez " - " ostaje jedna razina', 'Marketinški opis 1.//Miš', ( $row['description'] ?? '' ) . '/' . ( $row3['description'] ?? '' ) . '/' . implode( ' > ', (array) ( $row3['category_path'] ?? array() ) ) );
		// 8.7.4: the template does not know what MSAN's levels mean: without the user's rules a level is unknown (never sold).
		$check( 'nabavna = ProductPartnerPrice; razina 1 bez pravila nepoznata (nije dostupna), vrijednost dobavljača sačuvana', '291.53//ne/unknown/1', ( $row['cost'] ?? '' ) . '/' . ( $row['stock'] ?? '' ) . '/' . ( ! empty( $row['in_stock'] ) ? 'da' : 'ne' ) . '/' . ( $row['stock_status'] ?? '' ) . '/' . ( $row['stock_raw'] ?? '' ) );
		$check( 'privremene datoteke certifikata obrisane', (int) file_get_contents( "{$work}/temps" ), $temps() );
		foreach ( $stored as $label => [ $file, $pass ] ) {
			$p = $msan( 'test-k8-msan', array( 'cert' => $file, 'cert_pin' => $pass ) );
			$r = ( new Cert() )->fetch( $p->sources[0], $p, array() );
			$check( "dohvat: {$label}", 'ok', $r->status . $r->error );
			$r->cleanup();
		}
		$check( 'privremene datoteke (certifikat i CA) obrisane', (int) file_get_contents( "{$work}/temps" ), $temps() );
		$r = Http::get( $base . '/GetProductsList.aspx' );
		$check( 'isti URL bez certifikata', 'failed', $r->status );
		$foreign = $store( $raw( 'foreign.p12' ), $pin );
		$p       = $msan( 'test-k8-msan', array( 'cert' => $foreign, 'cert_pin' => $pin ) );
		$r       = ( new Cert() )->fetch( $p->sources[0], $p, array() );
		$check( 'certifikat drugog izdavatelja', 'failed: odbio vezu', $r->status . ( str_contains( $r->error, 'odbio vezu' ) ? ': odbio vezu' : ': ' . $r->error ) );
		$check( 'PIN se ne pojavljuje u greškama ni logu', 'ne', ( str_contains( $r->error . wp_json_encode( $result ), $pin ) || (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::log() . ' WHERE supplier = %s AND ( message LIKE %s OR context LIKE %s )', 'test-k8-msan', '%' . $pin . '%', '%' . $pin . '%' ) ) ) ? 'da' : 'ne' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$noca = $store( $raw( 'client-noca.p12' ), $pin );
		$p    = $msan( 'test-k8-msan', array( 'cert' => $noca, 'cert_pin' => $pin ) );
		$r    = ( new Cert() )->fetch( $p->sources[0], $p, array() );
		$check( 'nedostaje CA (ni u .p12 ni ca.pem)', 'failed: CA koji javni skup ne poznaje', $r->status . ': ' . $says( $r->error, 'CA koji javni skup ne poznaje' ) );
		$noca = $store( array( $raw( 'client-noca.p12' ), $raw( 'ca.pem' ) ), $pin );
		$p    = $msan( 'test-k8-msan', array( 'cert' => $noca, 'cert_pin' => $pin ) );
		$r    = ( new Cert() )->fetch( $p->sources[0], $p, array() );
		$check( '.p12 bez CA uz ca.pem', 'ok', $r->status . $r->error );
		$r->cleanup();
		$check( 'CA iz certifikata ne vrijedi za druge zahtjeve', 'failed', Http::get( $base . '/GetProductsList.aspx' )->status );

		echo "== Certifikat: upozorenje o isteku i brisanje\n";
		$soon = $store( $raw( 'soon.p12' ), $pin );
		$p    = $msan( 'test-k8-msan', array( 'cert' => $soon, 'cert_pin' => $pin ) );
		( new Cert() )->fetch( $p->sources[0], $p, array() )->cleanup();
		$check( 'certifikat ističe za 10 dana: upozorenje', 'da', isset( Alerts::all()['test-k8-msan']['cert_expiry'] ) ? 'da' : 'ne' );
		$p = $msan( 'test-k8-msan', array( 'cert' => $name, 'cert_pin' => $pin ) );
		( new Cert() )->fetch( $p->sources[0], $p, array() )->cleanup();
		$check( 'novi certifikat: upozorenje uklonjeno', 'ne', isset( Alerts::all()['test-k8-msan']['cert_expiry'] ) ? 'da' : 'ne' );
		Profiles::delete( 'test-k8-msan' );
		$check( 'brisanje dobavljača briše njegov certifikat', 'ne', is_file( $path ) ? 'da' : 'ne' );
		array_map( array( Certs::class, 'delete' ), array_diff( $files(), $before ) );
		$check( 'dev iznimka za port samo za localhost', '80/80,8443', implode( ',', Http::allow_dev_port( array( 80 ), 'example.com', 'https://example.com:8443/' ) ) . '/' . implode( ',', Http::allow_dev_port( array( 80 ), 'localhost', 'https://localhost:8443/' ) ) );
		break;

	case 'ftp':
		echo "== FTP i FTPS\n";
		if ( ! $docker ) {
			$skip( 'FTP/FTPS: Docker nije instaliran ili nije pokrenut' );
			break;
		}
		$url = "ftp://localhost:{$ports[1]}/msan-products.xml";
		[ $f, $size ] = $fetch( $ftp( $url ) );
		$check( 'FTP dohvat', 'ok/' . filesize( $fx . 'msan-products.xml' ), $f->status . '/' . $size . $f->error );
		[ $g ] = $fetch( $ftp( $url ), array( 'modified' => $f->modified ) );
		$check( 'isti datum izmjene: ne preuzima ponovno', 'not_modified', $g->status );
		[ $g ] = $fetch( $ftp( $url, 'cbc', 'kriva' ) );
		$check( 'pogrešna lozinka', 'Prijava nije uspjela', str_contains( $g->error, 'Prijava nije uspjela' ) ? 'Prijava nije uspjela' : $g->error );
		$check( 'lozinka se ne pojavljuje u grešci', 'ne', str_contains( $g->error, 'kriva' ) || str_contains( $g->error, 'Ftp-K8-tajna' ) ? 'da' : 'ne' );
		[ $g ] = $fetch( $ftp( "ftp://localhost:{$ports[1]}/nema.xml" ) );
		$check( 'datoteka ne postoji', 'Datoteka ne postoji', str_contains( $g->error, 'ne postoji' ) ? 'Datoteka ne postoji' : $g->error );
		if ( is_file( $fx . 'microline-price-full.xml' ) ) {
			[ $g, $cut ] = $fetch( $ftp( "ftp://localhost:{$ports[1]}/big.xml" ), array( 'max_bytes' => 200000 ) );
			$check( 'proba reže veliku datoteku', 'ok/kraće', $g->status . '/' . ( $cut > 0 && $cut < filesize( $fx . 'microline-price-full.xml' ) ? 'kraće' : $cut ) );
		}
		foreach ( array( '127.0.0.1', '10.1.2.3', '169.254.169.254' ) as $ip ) {
			[ $g ] = $fetch( $ftp( "ftp://{$ip}:{$ports[1]}/msan-products.xml" ) );
			$check( "adresa {$ip} (privatna mreža)", 'odbijeno', str_contains( $g->error, 'privatnoj mreži' ) ? 'odbijeno' : $g->status . ' ' . $g->error );
		}
		try {
			$ftp( 'https://localhost/x.xml' );
			$check( 'FTP izvor s https adresom', 'odbijeno', 'prihvaćeno' );
		} catch ( \InvalidArgumentException $e ) {
			$check( 'FTP izvor s https adresom', 'odbijeno', 'odbijeno' );
		}
		[ $g ] = $fetch( $ftp( "ftps://localhost:{$ports[1]}/msan-products.xml" ) );
		$check( 'FTPS prema poslužitelju bez TLS-a', 'failed', $g->status );
		$trust();
		[ $g, $size ] = $fetch( $ftp( "ftps://localhost:{$ports[2]}/msan-products.xml" ) );
		$check( 'FTPS dohvat (TLS)', 'ok', $g->status . $g->error );
		remove_all_filters( 'cbc_ca_bundle' );
		[ $g ] = $fetch( $ftp( "ftps://localhost:{$ports[2]}/msan-products.xml" ) );
		$check( 'FTPS s nepoznatim CA', 'TLS certifikat FTP poslužitelja', str_contains( $g->error, 'TLS certifikat' ) ? 'TLS certifikat FTP poslužitelja' : $g->status . ' ' . $g->error );

		echo "== FTP: uvoz u staging\n";
		$data = array(
			'id'      => 'test-k8-ftp',
			'name'    => 'Test FTP',
			'vars'    => array( 'url' => array( 'secret' => true ), 'user' => array(), 'pass' => array( 'secret' => true ) ),
			'sources' => array( array( 'id' => 'feed', 'transport' => 'ftp', 'url' => '{url}', 'format' => 'xml', 'record' => '/NewDataSet/Table', 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'fields' => array( 'sku' => 'ProductCode', 'name' => 'ProductName' ) ) ),
		);
		$profile = Profiles::save( $data, array( 'url' => $url, 'user' => 'cbc', 'pass' => 'Ftp-K8-tajna' ) );
		$first   = ( new Fetcher() )->run( $profile )[0];
		$again   = ( new Fetcher() )->run( $profile )[0];
		$check( 'prvi dohvat i ponovni bez promjene', 'ok:30/not_modified', $first['status'] . ':' . ( $first['records'] ?? 0 ) . '/' . $again['status'] );
		$check( 'zapisa u stagingu', 30, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s", 'test-k8-ftp' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		break;

	case 'sftp':
		echo "== SFTP\n";
		$has = in_array( 'sftp', (array) ( curl_version()['protocols'] ?? array() ), true ) && defined( 'CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256' );
		$check( 'prepoznaje podršku za SFTP u cURL-u', $has ? 'da' : 'ne', Ftp::sftp_supported() ? 'da' : 'ne' );
		$info( Ftp::sftp_supported() ? 'cURL ovog PHP-a ima SFTP' : 'cURL ovog PHP-a nema SFTP: SFTP je u sučelju onemogućen' );
		$msg = is_readable( "{$work}/sftp-msg" ) ? (string) file_get_contents( "{$work}/sftp-msg" ) : '';
		if ( '' !== $msg ) {
			$check( 'ključ poslužitelja iz poruke cURL-a (libssh2)', 'pronađen', preg_match( Ftp::KEY_IN_ERROR, $msg, $m ) ? 'pronađen' : trim( $msg ) );
		} else {
			$skip( 'poruka cURL-a sa SFTP poslužitelja: Docker nije dostupan' );
		}
		if ( ! Ftp::sftp_supported() ) {
			[ $g ] = $fetch( $ftp( "sftp://localhost:{$ports[3]}/upload/msan-products.xml", 'cbc', 'Ftp-K8-tajna', 'sftp' ) );
			$check( 'SFTP dohvat bez podrške: jasna poruka', 'SFTP nije dostupan', str_contains( $g->error, 'SFTP nije dostupan' ) ? 'SFTP nije dostupan' : $g->error );
			break;
		}
		if ( ! $docker ) {
			$skip( 'SFTP dohvat: Docker nije dostupan' );
			break;
		}
		$p     = $ftp( "sftp://localhost:{$ports[3]}/upload/msan-products.xml", 'cbc', 'Ftp-K8-tajna', 'sftp' );
		[ $g ] = $fetch( $p );
		$check( 'SFTP prvi dohvat: ključ zapamćen', 'ok/da', $g->status . $g->error . '/' . ( isset( get_option( 'cbc_host_keys', array() )[ "localhost:{$ports[3]}" ] ) ? 'da' : 'ne' ) );
		update_option( 'cbc_host_keys', array( "localhost:{$ports[3]}" => str_repeat( 'B', 43 ) ) + get_option( 'cbc_host_keys', array() ), false );
		[ $g ] = $fetch( $p );
		$check( 'promijenjen ključ poslužitelja', 'Ključ SFTP poslužitelja se promijenio', str_contains( $g->error, 'promijenio' ) ? 'Ključ SFTP poslužitelja se promijenio' : $g->error );
		Ftp::forget_keys( array( "localhost:{$ports[3]}" ) );
		[ $g ] = $fetch( $p );
		$check( 'nakon novih pristupnih podataka ponovno radi', 'ok', $g->status . $g->error );
		break;

	case 'wizard':
		echo "== Čarobnjak\n";
		$sub   = wp_insert_user( array( 'user_login' => 'cbc-test-korak8', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		$start = static fn( array $post, int $user ) => cbc_test_call( array( Wizard::class, 'start' ), $post, $user, true );
		$b64   = base64_encode( $raw( 'client.p12' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$probe = static function ( array $r ) use ( $admin ): array {
			$token = (string) ( $r['json']['data']['token'] ?? '' );
			if ( '' === $token ) {
				return array( '', array() );
			}
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
			Probe::handle( $token );
			$poll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true );

			return array( $token, (array) ( $poll['json']['data'] ?? array() ) );
		};
		$done  = static function ( string $token ): void {
			$draft = get_transient( Probe::DRAFT . $token );
			if ( is_array( $draft ) ) {
				array_map( array( Certs::class, 'delete' ), array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
				Probe::forget( $token, $draft );
			}
		};
		$before = $files();
		$check( 'predložak MSAN: pretplatnik', 403, $start( array( 'template' => 'msan', 'values' => array( 'base_url' => $base, 'cert' => $b64, 'cert_pin' => $pin ) ), (int) $sub )['status'] );
		$r = $start( array( 'template' => 'msan', 'values' => array( 'base_url' => $base, 'cert' => $b64, 'cert_pin' => 'krivi' ) ), $admin );
		$check( 'predložak MSAN: pogrešan PIN', '400/PIN ne odgovara', $r['status'] . '/' . ( str_contains( (string) ( $r['json']['data']['message'] ?? '' ), 'PIN ne odgovara' ) ? 'PIN ne odgovara' : ( $r['json']['data']['message'] ?? '' ) ) );
		$check( 'predložak MSAN: bez certifikata', 400, $start( array( 'template' => 'msan', 'values' => array( 'base_url' => $base, 'cert_pin' => $pin ) ), $admin )['status'] );
		$check( 'odbijeni pokušaji ne ostavljaju certifikat', 0, count( array_diff( $files(), $before ) ) );

		// The template's own address: never called from here. Every request to it is refused and counted.
		$default = 'https://b2b.msan.hr/B2BService/HTTP/Product';
		$blocked = 0;
		$guard   = static function ( $pre, $args, $url ) use ( &$blocked ) {
			if ( str_contains( (string) $url, 'b2b.msan.hr' ) ) {
				++$blocked;
				return new \WP_Error( 'cbc_test', 'blocked' );
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $guard, 1, 3 );
		$tpl  = Wizard::templates()['msan'];
		$urls = static function ( array $values ) use ( $tpl ): string {
			$p = Profile::from_array( $tpl, $values + array( 'cert' => 'x', 'cert_pin' => 'x' ) );
			return implode( ' ', array_map( static fn( $s ) => $p->expand( $s['url'], true ), $p->sources ) );
		};
		$check( 'MSAN: bez upisane adrese vrijedi zadana (katalog i cjenik)', "{$default}/GetProductsList.aspx {$default}/GetProductsPriceList.aspx", $urls( array() ) );
		$check( 'MSAN: završni / u adresi se ne udvostručuje', $urls( array() ), $urls( array( 'base_url' => $default . '/' ) ) );
		set_current_screen( 'admin_page_connect-by-code-new' );
		wp_set_current_user( $admin );
		ob_start();
		Wizard::render();
		$html = (string) ob_get_clean();
		preg_match( '#data-wizard-form="msan".*?</fieldset>#s', $html, $form );
		$form = $form[0] ?? '';
		$check( 'čarobnjak MSAN: certifikat (više datoteka), PIN/zaporka nije obavezna, adresa pod Napredno', 'cert/pin/napredno/zadana', implode( '/', array(
			preg_match( '#name="values\[cert\]" type="file"[^>]* multiple[^>]* required#', $form ) ? 'cert' : '-',
			preg_match( '#name="values\[cert_pin\]"(?![^>]*required)#', $form ) ? 'pin' : '-',
			preg_match( '#<details class="wizard__advanced">\s*<summary>[^<]*</summary>.*name="values\[base_url\]"(?![^>]*required)#s', $form ) ? 'napredno' : '-',
			str_contains( $form, 'placeholder="' . $default . '"' ) ? 'zadana' : '-',
		) ) );
		$check( 'predložak MSAN: "Treba" bez adrese servisa', 'da', str_contains( $html, 'Treba: klijentski certifikat (.p12 ili PEM) i PIN ili zaporku' ) ? 'da' : 'ne' );
		if ( isset( Profiles::all()['msan'] ) ) {
			$skip( 'MSAN bez adrese u čarobnjaku: MSAN je već dodan u ovaj shop' );
		} else {
			$r     = $start( array( 'template' => 'msan', 'values' => array( 'cert' => $b64, 'cert_pin' => $pin ) ), $admin );
			$token = (string) ( $r['json']['data']['token'] ?? '' );
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
			$draft = (array) get_transient( Probe::DRAFT . $token );
			$check( 'čarobnjak MSAN samo s certifikatom i PIN-om: prihvaćeno, zadana adresa', '200/zadana', $r['status'] . '/' . ( '' === Crypto::decrypt( (string) ( $draft['values']['base_url'] ?? '' ) ) && $token ? 'zadana' : '-' ) );
			$done( $token );
		}
		remove_filter( 'pre_http_request', $guard, 1 );
		$check( 'nijedan poziv prema MSAN-u', 0, $blocked );
		if ( $ports[0] && is_file( "{$work}/www/GetProductsList.aspx" ) ) {
			[ $token, $data ] = $probe( $start( array( 'template' => 'msan', 'values' => array( 'base_url' => $base, 'cert' => $b64, 'cert_pin' => $pin ) ), $admin ) );
			$check( 'predložak MSAN (.p12): proba katalog i cjenik', 'done 30/30', ( $data['status'] ?? '' ) . ( $data['message'] ?? '' ) . ' ' . implode( '/', array_map( static fn( $s ) => $s['records'] ?? 0, (array) ( $data['sources'] ?? array() ) ) ) );
			// Step 3 of the template: both sources as tables of their keys with the template's choices; the samples are read again without a call.
			$map = cbc_test_field_map( (string) ( $data['map'] ?? '' ) );
			$key = static fn( string $id, string $label ) => $map[ $id ]['keys'][ $map[ $id ]['by'][ $label ] ?? -1 ] ?? array();
			$check( 'MSAN korak 3: tablice obaju izvora, katalog je glavni', 'catalog,prices/da/ne', implode( ',', array_keys( $map ) ) . '/' . ( ( $map['catalog']['main'] ?? false ) ? 'da' : 'ne' ) . '/' . ( ( $map['prices']['main'] ?? true ) ? 'da' : 'ne' ) );
			$cat = current( array_filter( (array) ( $data['category'] ?? array() ), static fn( $c ) => 'catalog' === $c['id'] ) ) ?: array();
			$check( 'MSAN korak 3: izbori predloška (šifra, nabavna, zaliha); kategorija s " - " za korak Kategorije i marže, bez napomene u retku', 'sku/cost/stock//0/ProductType/ - ', implode( '/', array( $key( 'catalog', 'ProductCode' )['as'] ?? '-', $key( 'prices', 'ProductPartnerPrice' )['as'] ?? '-', $key( 'prices', 'ProductAvailability' )['as'] ?? '-', $key( 'catalog', 'ProductType' )['as'] ?? '-', $key( 'catalog', 'ProductType' )['extra'] ?? '-', implode( ',', $cat['levels'] ?? array( '-' ) ), $cat['split'] ?? '-' ) ) );
			$check( 'MSAN korak 3: cjenik spojen preko identifikatora ProductCode (jedan izbornik, bez pitanja), bez opcije Šifra', 'ProductCode/Identifikator proizvoda/ne/0', ( $map['prices']['name'] ?? '' ) . '/' . ( $map['prices']['label'] ?? '' ) . '/' . ( ( $map['prices']['ask'] ?? true ) ? 'da' : 'ne' ) . '/' . count( array_filter( $map['prices']['keys'] ?? array(), static fn( $k ) => in_array( 'sku', $k['options'], true ) ) ) );
			$check( 'MSAN korak 3: zaliha je Količina, samo status; pravilo za svaku razinu iz uzorka, bez pretpostavljenog statusa', __( 'Quantity', 'woocommerce' ) . '/status/0,1,2,3,4/' . '/ne', ( $key( 'prices', 'ProductAvailability' )['text'] ?? '' ) . '/' . ( $map['prices']['stock']['mode'] ?? '' ) . '/' . implode( ',', ( static function ( array $v ) { sort( $v ); return $v; } )( array_column( $map['prices']['stock']['rules'] ?? array(), 'value' ) ) ) . '/' . implode( '', array_column( $map['prices']['stock']['rules'] ?? array(), 'status' ) ) . '/' . ( '' !== ( $map['prices']['rules'] ?? '' ) ? 'da' : 'ne' ) );
			$check( 'MSAN korak 3: nepovezani ključevi cjenika ispod povezanih', 'ProductListPrice,RecommendedRetailPrice', implode( ',', array_map( static fn( $i ) => $map['prices']['keys'][ $i ]['label'], array_slice( $map['prices']['order'] ?? array(), -2 ) ) ) );
			$seen = $hits( 'https' );
			$prev = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $map ) ), $admin, true );
			$check( 'MSAN: razine bez odabranog statusa ne prolaze (korisnik ih mora potvrditi)', '400/da', $prev['status'] . '/' . ( str_contains( (string) ( $prev['json']['data']['message'] ?? '' ), 'odaberi WooCommerce status' ) ? 'da' : 'ne' ) );
			// The user's decision (the plugin never guesses it): 0 not available, 1 to 4 in stock.
			$levels = array( array( 'op' => '=', 'value' => '0', 'status' => 'outofstock' ), array( 'op' => '>=', 'value' => '1', 'status' => 'instock' ) );
			$prev   = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $map, array( 'prices' => array( 'stock' => array( 'mode' => 'status', 'rules' => $levels ) ) ) ) ), $admin, true );
			$check( 'MSAN ponovno čitanje zadržanih uzoraka: oba izvora, bez novog poziva', '200/30/30/0', $prev['status'] . '/' . ( $prev['json']['data']['sources']['catalog']['records'] ?? 0 ) . '/' . ( $prev['json']['data']['sources']['prices']['records'] ?? 0 ) . '/' . ( $hits( 'https' ) - $seen ) );
			$cats = (array) ( $prev['json']['data']['sources']['catalog']['categories'] ?? array() );
			$check( 'MSAN: kategorije iz kataloga, dostupnost iz cjenika; uzorak proizvoda se ne šalje', 'da/da/ne', ( $cats ? 'da' : 'ne' ) . '/' . ( array_sum( array_column( $cats, 'available' ) ) > 0 ? 'da' : 'ne' ) . '/' . ( isset( $data['products'] ) ? 'da' : 'ne' ) );
			$join = static fn( string $label ) => cbc_test_call( array( Wizard::class, 'join' ), array( 'token' => $token, 'key' => $map['catalog']['by'][ $label ] ?? -1 ), $admin, true )['json']['data']['joins'] ?? array();
			$out  = $join( 'ProductCode' );
			$check( 'promjena šifre glavnog izvora ponovno traži spajanje: ProductCode', 'ProductCode/0', ( $map['prices']['keys'][ $out['prices'] ?? -1 ]['label'] ?? 'pitanje' ) . '/' . ( $hits( 'https' ) - $seen ) );
			$out = $join( 'PartNo' );
			$check( 'šifra glavnog izvora PartNo: cjenik nema takav ključ, pitanje', 'pitanje', array_key_exists( 'prices', $out ) && null === $out['prices'] ? 'pitanje' : wp_json_encode( $out ) );
			$draft = (array) get_transient( Probe::DRAFT . $token );
			$check( 'u nacrtu samo ime datoteke certifikata, šifrirano', 'da', Certs::is_name( Crypto::decrypt( (string) ( $draft['values']['cert'] ?? '' ) ) ) && ! str_contains( wp_json_encode( $draft ), $pin ) ? 'da' : 'ne' );
			$done( $token );
			$pems = implode( ',', array_map( static fn( $f ) => base64_encode( $raw( $f ) ), array( 'ca.pem', 'client.pem', 'client.key' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			[ $token, $data ] = $probe( $start( array( 'template' => 'msan', 'values' => array( 'base_url' => $base, 'cert' => $pems ) ), $admin ) );
			$check( 'predložak MSAN (tri PEM, bez zaporke): proba', 'done 30/30', ( $data['status'] ?? '' ) . ( $data['message'] ?? '' ) . ' ' . implode( '/', array_map( static fn( $s ) => $s['records'] ?? 0, (array) ( $data['sources'] ?? array() ) ) ) );
			$done( $token );
			[ $token, $data ] = $probe( $start( array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8-wizard', 'transport' => 'cert', 'url' => $base . '/GetProductsList.aspx', 'cert' => $b64, 'cert_pin' => $pin ) ), $admin ) );
			$check( 'vlastiti izvor s certifikatom: proba', 'done 30', ( $data['status'] ?? '' ) . ( $data['message'] ?? '' ) . ' ' . ( $data['sources']['feed']['records'] ?? 0 ) );
			$done( $token );
		} else {
			$skip( 'proba s certifikatom: nema lokalnog HTTPS poslužitelja' );
		}
		if ( $docker ) {
			[ $token, $data ] = $probe( $start( array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8-wizard', 'transport' => 'ftp', 'url' => "ftp://localhost:{$ports[1]}/msan-products.xml", 'user' => 'cbc', 'pass' => 'Ftp-K8-tajna' ) ), $admin ) );
			$check( 'vlastiti FTP izvor: proba', 'done 30', ( $data['status'] ?? '' ) . ( $data['message'] ?? '' ) . ' ' . ( $data['sources']['feed']['records'] ?? 0 ) );
			$done( $token );
		}
		$r = $start( array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8-wizard', 'transport' => 'http', 'url' => 'ftp://localhost/x.xml' ) ), $admin );
		$check( 'URL izvor s ftp:// adresom', 400, $r['status'] );
		$r = $start( array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8-wizard', 'transport' => 'sftp', 'url' => 'sftp://localhost/x.xml' ) ), $admin );
		$check( 'SFTP izvor', Ftp::sftp_supported() ? '200' : '400/SFTP nije dostupan', $r['status'] . ( Ftp::sftp_supported() ? '' : '/' . ( str_contains( (string) ( $r['json']['data']['message'] ?? '' ), 'SFTP nije dostupan' ) ? 'SFTP nije dostupan' : '' ) ) );
		$done( (string) ( $r['json']['data']['token'] ?? '' ) );
		$check( 'čarobnjak ne ostavlja certifikate', 0, count( array_diff( $files(), $before ) ) );
		wp_delete_user( (int) $sub );
		break;

	case 'supplier':
		echo "== Kartica Povezivanje\n";
		$name    = Certs::store( array( $raw( 'client.p12' ) ), $pin );
		$profile = $msan( 'test-k8-msan', array( 'base_url' => $base, 'cert' => $name, 'cert_pin' => $pin ) );
		wp_set_current_user( $admin );
		set_current_screen( 'admin_page_connect-by-code-supplier' );
		$_GET = array( 'supplier' => 'test-k8-msan', 'tab' => 'connection' );
		ob_start();
		Supplier_Page::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$check( 'forma šalje datoteke, polje za certifikat', 'da/da', ( str_contains( $html, 'enctype="multipart/form-data"' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html, 'name="cbc_cert[cert][]" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple' ) ? 'da' : 'ne' ) );
		$check( 'prikazan rok certifikata, bez PIN-a i imena datoteke', 'da/ne/ne', ( str_contains( $html, 'vrijedi do' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html, $pin ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html, $name ) ? 'da' : 'ne' ) );
		$check( 'prijenos u tablici izvora', 'da', str_contains( $html, 'HTTPS + certifikat' ) ? 'da' : 'ne' );
		$form  = static fn( array $values ) => cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k8-msan', 'cbc_section' => 'connection', 'values' => $values ), $admin, true );
		$error = static fn() => (string) get_transient( 'cbc_supplier_error_' . $admin );
		$form( array( 'cert_pin' => 'Novi-PIN-1' ) );
		$check( 'novi PIN bez novog certifikata', 'Uz novi PIN', str_contains( $error(), 'Uz novi PIN' ) ? 'Uz novi PIN' : $error() );
		delete_transient( 'cbc_supplier_error_' . $admin );
		$form( array( 'base_url' => 'ftp://localhost' ) );
		$check( 'adresa s pogrešnim protokolom', 'mora počinjati s https://', str_contains( $error(), 'https://' ) ? 'mora počinjati s https://' : $error() );
		delete_transient( 'cbc_supplier_error_' . $admin );
		$r      = $form( array( 'base_url' => $base . '/' ) );
		$values = Profiles::values( 'test-k8-msan' );
		$check( 'adresa sa završnim /: izvori bez //', 'da', ! str_contains( Profiles::get( 'test-k8-msan' )->expand( '{base_url}/GetProductsList.aspx', true ), '//Get' ) ? 'da' : 'ne' );
		$check( 'ispravna adresa spremljena, certifikat i PIN ostaju', 'spremljeno/' . $name . '/da', ( str_contains( (string) $r['redirect'], 'cbc_saved=' ) ? 'spremljeno' : $error() ) . '/' . ( $values['cert'] ?? '' ) . '/' . ( $pin === ( $values['cert_pin'] ?? '' ) ? 'da' : 'ne' ) );
		$form( array( 'base_url' => '' ) );
		$check( 'prazna adresa vraća zadanu iz predloška', 'https://b2b.msan.hr/B2BService/HTTP/Product/GetProductsList.aspx', Profiles::get( 'test-k8-msan' )->expand( '{base_url}/GetProductsList.aspx', true ) );
		if ( ! Ftp::sftp_supported() ) {
			Profiles::save( array( 'id' => 'test-k8-sftp', 'name' => 'Test SFTP', 'vars' => array(), 'sources' => array( array( 'id' => 'feed', 'transport' => 'sftp', 'url' => 'sftp://localhost/x.xml', 'fields' => array( 'sku' => 'a' ) ) ) ) );
			$_GET = array( 'supplier' => 'test-k8-sftp', 'tab' => 'summary' );
			ob_start();
			Supplier_Page::render();
			$out  = (string) ob_get_clean();
			$_GET = array();
			$check( 'SFTP dobavljač bez podrške: upozorenje na stranici', 'da', str_contains( $out, 'SFTP nije dostupan' ) ? 'da' : 'ne' );
		}
		break;

	case 'limit':
		echo "== Limit dobavljača: proba, ponovna proba, prvi uvoz\n";
		$http = array(
			'id'      => 'test-k8-limit',
			'name'    => 'Test limit',
			'vars'    => array( 'url' => array( 'secret' => true ) ),
			'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'http', 'url' => '{url}', 'format' => 'xml', 'record' => '/NewDataSet/Table', 'min_interval' => 600, 'fields' => array( 'sku' => 'ProductCode', 'name' => 'ProductName', 'cost' => 'Warranty' ) ) ),
		);
		$url    = "http://localhost:{$ports[4]}/feed.xml";
		$before = $hits( 'http' );
		$p      = $probe_of( $http, array( 'url' => $url ) );
		$check( 'HTTP: proba', 'done 30 / 1 zahtjev', ( $p['status'] ?? '' ) . ( $p['message'] ?? '' ) . ' ' . ( $p['sources']['feed']['records'] ?? 0 ) . ' / ' . ( $hits( 'http' ) - $before ) . ' zahtjev' );
		$p      = $probe_of( $http, array( 'url' => $url ) );
		$kept_p = static fn( array $p ) => ( $p['status'] ?? '' ) . ' ' . ( $p['sources']['feed']['records'] ?? 0 ) . ( ( $p['sources']['feed']['age'] ?? 0 ) > 0 ? ', uzorak od prije' : '' ) . ( ( $p['sources']['feed']['wait'] ?? 0 ) > 0 ? ', novi dohvat za' : '' );
		$check( 'HTTP: ponovna proba unutar intervala koristi preuzeto', 'done 30, uzorak od prije, novi dohvat za / 0 novih', $kept_p( $p ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novih' );
		$profile = Profiles::save( $http, array( 'url' => $url ) );
		$first   = ( new Fetcher() )->run( $profile )[0];
		$again   = ( new Fetcher() )->run( $profile )[0];
		$check( 'HTTP: prvi uvoz bez novog poziva, sljedeći čeka interval', 'ok:30/skipped / ukupno 1 zahtjev', $first['status'] . ':' . ( $first['records'] ?? 0 ) . '/' . $again['status'] . ' / ukupno ' . ( $hits( 'http' ) - $before ) . ' zahtjev' );
		$p = $probe_of( $http, array( 'url' => $url ) );
		$check( 'HTTP: nakon uvoza proba unutar intervala koristi preuzeto (uzorak ostaje)', 'done 30, uzorak od prije, novi dohvat za / 0 novih', $kept_p( $p ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novih' );
		// The supplier page's "Osvježi uzorak" is the same probe: under the limit it reads the kept download.
		$r     = cbc_test_call( array( Supplier_Page::class, 'sample' ), array( 'supplier' => 'test-k8-limit' ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
		$p = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		$check( 'HTTP: Osvježi uzorak na stranici dobavljača unutar intervala koristi preuzeto', 'done 30, uzorak od prije, novi dohvat za / 0 novih / mapiranje', $kept_p( $p ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novih / ' . ( str_contains( (string) ( $p['map'] ?? '' ), 'Spremljeno: ' ) || str_contains( (string) ( $p['map'] ?? '' ), 'data-fieldmap-source="feed"' ) ? 'mapiranje' : '-' ) );
		Probe::forget( $token, (array) get_transient( Probe::DRAFT . $token ) );
		delete_transient( 'cbc_sample_' . $admin . '_test-k8-limit' );
		Profiles::delete( 'test-k8-limit' );
		$p = $probe_of( $http, array( 'url' => $url ) );
		$check( 'HTTP: uzorak preživljava brisanje dobavljača', 'done 30, uzorak od prije, novi dohvat za / 0 novih', $kept_p( $p ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novih' );
		$key  = \ConnectByCode\Source\Recent::key( Profile::from_array( $http, array( 'url' => $url ) )->sources[0], Profile::from_array( $http, array( 'url' => $url ) ) );
		$file = Certs::dir() . "/feed-{$key}.bin";
		touch( $file, time() - DAY_IN_SECONDS - HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		$p = $probe_of( $http, array( 'url' => $url ) );
		$check( 'HTTP: uzorak stariji od 24 h se ne koristi, poruka s okvirnim vremenom, bez poziva', 'failed: oko HH:MM / 0 novih', ( $p['status'] ?? '' ) . ( preg_match( '/Novi dohvat moguć je oko \d{2}:\d{2} \(za \d+ min\)/', (string) ( $p['message'] ?? '' ) ) ? ': oko HH:MM' : ': ' . ( $p['message'] ?? '' ) ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novih' );
		$recent         = get_option( 'cbc_recent' );
		$recent[ $key ]['at'] = time() - 700;
		update_option( 'cbc_recent', $recent, false );
		$p = $probe_of( $http, array( 'url' => $url ) );
		$check( 'HTTP: kad limit istekne, proba dohvaća novo', 'done 30 / 1 novi', ( $p['status'] ?? '' ) . ' ' . ( $p['sources']['feed']['records'] ?? 0 ) . ( ( $p['sources']['feed']['age'] ?? 0 ) > 0 ? ', uzorak od prije' : '' ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novi' );
		$before = $hits( 'http' ) - 1;
		$p = $probe_of( $http, array( 'url' => $url . '?v=2' ) );
		$check( 'HTTP: promijenjene postavke izvora = novi zahtjev', 'done / 1 novi', ( $p['status'] ?? '' ) . ' / ' . ( $hits( 'http' ) - $before - 1 ) . ' novi' );
		$fail  = $hits( 'http' );
		$p     = $probe_of( $http, array( 'url' => "http://localhost:{$ports[4]}/fail" ) );
		$p2    = $probe_of( $http, array( 'url' => "http://localhost:{$ports[4]}/fail" ) );
		$check( 'HTTP: greška se ne ponavlja unutar intervala', 'failed/failed: Novi dohvat moguć je oko / 1 zahtjev', ( $p['status'] ?? '' ) . '/' . ( $p2['status'] ?? '' ) . ( str_contains( (string) ( $p2['message'] ?? '' ), 'Novi dohvat moguć je oko' ) ? ': Novi dohvat moguć je oko' : ': ' . ( $p2['message'] ?? '' ) ) . ' / ' . ( $hits( 'http' ) - $fail ) . ' zahtjev' );

		if ( $ports[0] && is_file( "{$work}/www/GetProductsList.aspx" ) ) {
			$data       = json_decode( (string) file_get_contents( $plugin . '/profiles/msan.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data['id'] = 'test-k8-limit';
			$values     = array( 'base_url' => $base, 'cert' => Certs::store( array( $raw( 'client.p12' ) ), $pin ), 'cert_pin' => $pin );
			$before     = $hits( 'https' );
			$kept       = static fn() => count( (array) glob( Certs::dir() . '/feed-*.bin' ) );
			$kept0      = $kept();
			$p          = $probe_of( $data, $values );
			$kept1      = $kept();
			$check( 'MSAN (certifikat): proba katalog i cjenik', 'done / 2 zahtjeva', ( $p['status'] ?? '' ) . ( $p['message'] ?? '' ) . ' / ' . ( $hits( 'https' ) - $before ) . ' zahtjeva' );
			$probe_of( $data, $values );
			$profile = Profiles::save( $data, $values );
			$first   = ( new Fetcher() )->run( $profile );
			$check( 'MSAN: ponovna proba i prvi uvoz bez novih poziva', 'ok:30/ok:30 / ukupno 2 zahtjeva', implode( '/', array_map( static fn( $r ) => $r['status'] . ':' . ( $r['records'] ?? 0 ), $first ) ) . ' / ukupno ' . ( $hits( 'https' ) - $before ) . ' zahtjeva' );
			$row = (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", 'test-k8-limit', 'TST-0001' ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$check( 'MSAN: uvoz iz preuzetog ima cijenu i razinu zalihe dobavljača (status čeka pravila)', 'da/da/unknown', ( isset( $row['cost'] ) ? 'da' : 'ne' ) . '/' . ( isset( $row['stock_raw'] ) ? 'da' : 'ne' ) . '/' . ( $row['stock_status'] ?? '' ) );
			$check( 'preuzeto se čuva šifrirano (2) i ostaje nakon prvog uvoza (2)', '2/2', ( $kept1 - $kept0 ) . '/' . ( $kept() - $kept0 ) );
			Profiles::delete( 'test-k8-limit' );
		} else {
			$skip( 'MSAN limit: nema lokalnog HTTPS poslužitelja' );
		}

		if ( $docker ) {
			$ftp_data = array(
				'id'      => 'test-k8-limit',
				'name'    => 'Test limit FTP',
				'vars'    => array( 'url' => array( 'secret' => true ), 'user' => array(), 'pass' => array( 'secret' => true ) ),
				'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'ftp', 'url' => '{url}', 'format' => 'xml', 'record' => '/NewDataSet/Table', 'min_interval' => 600, 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'fields' => array( 'sku' => 'ProductCode', 'name' => 'ProductName' ) ) ),
			);
			$values   = array( 'url' => "ftp://localhost:{$ports[1]}/msan-products.xml", 'user' => 'cbc', 'pass' => 'Ftp-K8-tajna' );
			$before   = $hits( 'ftp' );
			$probe_of( $ftp_data, $values );
			$probe_of( $ftp_data, $values );
			$first = ( new Fetcher() )->run( Profiles::save( $ftp_data, $values ) )[0];
			$check( 'FTP: dvije probe i prvi uvoz', 'ok:30 / 1 preuzimanje', $first['status'] . ':' . ( $first['records'] ?? 0 ) . ' / ' . ( $hits( 'ftp' ) - $before ) . ' preuzimanje' );
			Profiles::delete( 'test-k8-limit' );
		}
		break;

	case 'cleanup':
		if ( ! is_readable( "{$work}/snapshot" ) ) {
			break;
		}
		echo "== Uklanjanje privremenih podataka\n";
		$clean();
		$left = array_diff( $files(), array_filter( explode( "\n", (string) file_get_contents( "{$work}/files" ) ) ) );
		array_map( array( Certs::class, 'delete' ), $left );
		$info( sprintf( 'obrisano certifikata iz testa %d', count( $left ) ) );
		update_option( 'cbc_host_keys', json_decode( (string) file_get_contents( "{$work}/keys" ), true ) ?: array(), false );
		$fresh();
		echo "== Pravi dobavljači\n";
		$check( 'proizvodi i veze nepromijenjeni', (string) file_get_contents( "{$work}/snapshot" ), $real() );
		$check( 'privatna mapa shopa (certifikati i sačuvani uzorci pravih dobavljača) netaknuta', 'da', (string) file_get_contents( "{$work}/shopdir" ) === cbc_test_private_state( $shop_dir ) ? 'da' : 'ne' );
		$check( 'privremeni dobavljači, certifikati i pretplatnik uklonjeni', 0, count( $ours() ) + count( array_diff( $files(), array_filter( explode( "\n", (string) file_get_contents( "{$work}/files" ) ) ) ) ) + ( get_user_by( 'login', 'cbc-test-korak8' ) ? 1 : 0 ) );
		break;
}
PHP

php_phase() {
	wp --path="$WP_ROOT" eval-file "$PHP_FILE" "$1" "$WORK" "$PLUGIN" "$CERT_PORT,$FTP_PORT,$FTPS_PORT,$SFTP_PORT,$HTTP_PORT" "$DOCKER" "${2:-0}" 2>&1 | tee -a "$OUT"
	local status="${PIPESTATUS[0]}"
	# A phase that dies (PHP error) has checks that never ran: that is a failure too.
	[ "$status" -ne 0 ] && echo "FAIL  faza $1 nije dovršena (izlazni kod $status)" | tee -a "$OUT"
	return "$status"
}

port_busy() { (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }

servers_down() {
	[ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null
	[ -n "$HTTP_PID" ] && kill "$HTTP_PID" 2>/dev/null
	if [ "$DOCKER" = 1 ]; then
		docker rm -f cbc-k8-ftp cbc-k8-ftps cbc-k8-sftp >/dev/null 2>&1
		docker network rm cbc-k8-net >/dev/null 2>&1
	fi
}

finish() {
	php_phase cleanup
	servers_down
	local ok fail
	ok=$(grep -c '^OK ' "$OUT")
	fail=$(grep -c '^FAIL' "$OUT")
	printf "\n%s: %d OK, %d FAIL, %d preskočeno (%d s)\n" "$([ "$fail" -eq 0 ] && echo 'SVE OK' || echo 'NEUSPJEŠNO')" "$ok" "$fail" "$(grep -c '^SKIP' "$OUT")" "$(( $(date +%s) - STARTED ))"
	rm -rf "$WORK"
	[ "$fail" -eq 0 ]
}

# Whatever happens, the servers stop, the temporary data goes and the real suppliers are compared.
trap 'php_phase cleanup >/dev/null 2>&1; servers_down; rm -rf "$WORK"' INT TERM

if ! php_phase start "$([ "$MODE" = reset ] && echo 1 || echo 0)"; then
	finish
	exit 1
fi

# Local HTTPS that demands a client certificate signed by the test CA.
if command -v openssl >/dev/null 2>&1 && ! port_busy "$CERT_PORT" && [ -f "$WORK/www/GetProductsList.aspx" ]; then
	(cd "$WORK/www" && exec openssl s_server -accept "$CERT_PORT" -cert ../certs/server.pem -key ../certs/server.key -CAfile ../certs/ca.pem -Verify 1 -verify_return_error -WWW > ../s_server.log 2>&1) &
	SERVER_PID=$!
	disown "$SERVER_PID" 2>/dev/null
	sleep 1
	# An old (RC2) .p12, for the message about converting it.
	if openssl version | grep -q '^OpenSSL 3'; then
		openssl pkcs12 -export -legacy -in "$WORK/certs/client.pem" -inkey "$WORK/certs/client.key" -out "$WORK/certs/legacy.p12" -passout "pass:Pin-K8-7319" 2>/dev/null
	elif openssl version | grep -q '^LibreSSL'; then
		openssl pkcs12 -export -in "$WORK/certs/client.pem" -inkey "$WORK/certs/client.key" -out "$WORK/certs/legacy.p12" -passout "pass:Pin-K8-7319" 2>/dev/null
	fi
else
	CERT_PORT=0
fi

# Local HTTP that counts requests (php -S): the feed, and /fail with HTTP 500.
mkdir -p "$WORK/http"
cp "$PLUGIN/tests/fixtures/msan-products.xml" "$WORK/http/feed.xml" 2>/dev/null
cat > "$WORK/http/router.php" <<'ROUTER'
<?php
$path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
file_put_contents( __DIR__ . '/hits.log', $path . "\n", FILE_APPEND );
if ( '/fail' === $path ) {
	http_response_code( 500 );
	echo 'error';
} else {
	header( 'Content-Type: application/xml' );
	readfile( __DIR__ . '/feed.xml' );
}
ROUTER
: > "$WORK/http/hits.log"
if ! port_busy "$HTTP_PORT" && [ -f "$WORK/http/feed.xml" ]; then
	php -S "localhost:$HTTP_PORT" "$WORK/http/router.php" >/dev/null 2>&1 &
	HTTP_PID=$!
	disown "$HTTP_PID" 2>/dev/null
	sleep 1
fi

# FTP, FTPS and SFTP in Docker, only when Docker is already there and running. The FTPS server does not
# demand TLS session reuse on the data connection: cURL with OpenSSL (Linux hosting) reuses it, the
# macOS cURL of Local does not.
if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1 && ! port_busy "$FTP_PORT" && ! port_busy "$FTPS_PORT" && ! port_busy "$SFTP_PORT"; then
	DOCKER=1
	for image in delfer/alpine-ftp-server atmoz/sftp curlimages/curl; do
		docker image inspect "$image" >/dev/null 2>&1 || docker pull -q "$image" >/dev/null 2>&1 || DOCKER=0
	done
fi

if [ "$DOCKER" = 1 ]; then
	docker network create cbc-k8-net >/dev/null 2>&1
	docker create --name cbc-k8-ftp -p "$FTP_PORT:21" -p 21000-21005:21000-21005 -e USERS="cbc|Ftp-K8-tajna|/home/cbc" -e ADDRESS=127.0.0.1 -e MIN_PORT=21000 -e MAX_PORT=21005 delfer/alpine-ftp-server >/dev/null
	docker create --name cbc-k8-ftps -p "$FTPS_PORT:21" -p 21010-21015:21010-21015 -e USERS="cbc|Ftp-K8-tajna|/home/cbc" -e ADDRESS=127.0.0.1 -e MIN_PORT=21010 -e MAX_PORT=21015 -e TLS_CERT=/etc/cbc/server.pem -e TLS_KEY=/etc/cbc/server.key -e CONF_require_ssl_reuse=NO delfer/alpine-ftp-server >/dev/null
	docker create --name cbc-k8-sftp --network cbc-k8-net -p "$SFTP_PORT:22" atmoz/sftp "cbc:Ftp-K8-tajna:::upload" >/dev/null 2>&1
	docker cp "$WORK/certs/." cbc-k8-ftps:/etc/cbc >/dev/null
	docker start cbc-k8-ftp cbc-k8-ftps cbc-k8-sftp >/dev/null
	sleep 3
	for box in cbc-k8-ftp cbc-k8-ftps; do
		docker cp "$PLUGIN/tests/fixtures/msan-products.xml" "$box:/home/cbc/msan-products.xml" >/dev/null 2>&1
		[ -f "$PLUGIN/tests/fixtures/microline-price-full.xml" ] && docker cp "$PLUGIN/tests/fixtures/microline-price-full.xml" "$box:/home/cbc/big.xml" >/dev/null 2>&1
		docker exec "$box" sh -c 'chown cbc /home/cbc/*' >/dev/null 2>&1
	done
	docker cp "$PLUGIN/tests/fixtures/msan-products.xml" cbc-k8-sftp:/home/cbc/upload/msan-products.xml >/dev/null 2>&1
	docker exec cbc-k8-sftp sh -c 'chown cbc /home/cbc/upload/*' >/dev/null 2>&1
	# How cURL with libssh2 refuses an unknown server key: the message the plugin learns the key from.
	docker run --rm --network cbc-k8-net curlimages/curl -sS --max-time 15 -u "cbc:Ftp-K8-tajna" --hostpubsha256 AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA sftp://cbc-k8-sftp/upload/ > "$WORK/sftp-msg" 2>&1
fi

php_phase cert
php_phase ftp
php_phase sftp
php_phase wizard
php_phase supplier
php_phase limit

trap - INT TERM
finish
