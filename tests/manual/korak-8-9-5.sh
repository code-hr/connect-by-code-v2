#!/usr/bin/env bash
# Ručna provjera koraka 8.9.5 (tab Povezivanje po cjelinama), samo ono što server daje; izgled
# provjerava korisnik u pregledniku.
#
#  1  cjeline stvarnih dobavljača (samo čitanje): ASBIS i MICROLINE Katalog proizvoda i Cijene i zalihe;
#     MSAN jedna cjelina „Pristupni podaci” (URL kataloga, URL cijena, certifikat i PIN jednom) sa
#     zasebnim statusima; ALSO postojeći ručni izvori prepoznati u „Dodatnim podacima proizvoda”, dvije
#     prijave odvojeno, ništa se ne nudi ponovno;
#  2  uključivanje grupe predloška u memoriji (kopija ALSO predloška bez grupe i izvora);
#  3  vlastiti dobavljač test-k895-own: jedna prijava po vezi, modal sprema samo svoja polja, neispravna
#     adresa odbijena s poljem, napredne postavke;
#  4  stvarno spremanje na izoliranom profilu test-k895 sa sintetičkim predloškom (privremena datoteka
#     profiles/test-k895.json, quick: false, briše se na kraju): stara osnovna adresa → URL-ovi predloška
#     bez gubitka, zajednička prijava jednom; grupa s dva postojeća izvora (dvije prijave) dodaje samo
#     nedostajući, veza na postojeći izvor; višestruko uključivanje ne duplicira; postojeći izvori,
#     mapiranja, veze, rasporedi i pristupni podaci ostaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-5.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d -t cbc-korak895)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

cat > "$WORK/k895.php" <<'PHP'
<?php
use ConnectByCode\Admin\Connection;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;

require_once CBC_PATH . 'tests/admin-harness.php';

global $wpdb;
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$names = static fn( array $units ) => implode( ',', array_map( static fn( $u ) => $u['name'] . '[' . $u['state'] . ']', $units ) );

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$raw      = static fn() => md5( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_profiles'" ) . (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_profile_vars'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $raw();
$admin    = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) )[0] ?? 0 );
$id       = 'test-k895-own';
$tid      = 'test-k895';
$tfile    = CBC_PATH . 'profiles/test-k895.json';

try {
	echo "== 1. Cjeline stvarnih dobavljača (samo čitanje)\n";
	foreach ( array( 'microline', 'asbis' ) as $real ) {
		if ( Profiles::get( $real ) ) {
			$units = Connection::units( Profiles::get( $real ) );
			// The optional group MICROLINE got in 8.8.7 is offered while the profile does not have it yet (8.9.5).
			$check( "{$real}: cjeline", 'Katalog proizvoda,Cijene i zalihe' . ( 'microline' === $real ? ',Dodatni podaci o proizvodima' : '' ), implode( ',', array_column( $units, 'name' ) ) );
		}
	}
	if ( Profiles::get( 'also' ) ) {
		$units = array_column( Connection::units( Profiles::get( 'also' ) ), null, 'key' );
		$extra = $units['group-extra'] ?? array();
		$check( 'also: ručni izvori prepoznati u dodatnim podacima', 5, count( $extra['ids'] ?? array() ) );
		$check( 'also: dvije prijave odvojeno', 'Prijava 1,Prijava 2', implode( ',', array_column( $extra['sections'] ?? array(), 'title' ) ) );
		$check( 'also: ništa se ne nudi ponovno', 'ne', empty( $extra['add'] ) ? 'ne' : 'da' );
		$check( 'also: nijedan izvor u dvije cjeline', count( Profiles::get( 'also' )->sources ), array_sum( array_map( static fn( $u ) => count( $u['ids'] ), $units ) ) );
	}
	if ( Profiles::get( 'msan' ) ) {
		$units = Connection::units( Profiles::get( 'msan' ) );
		$check( 'msan: pristupni podaci i neobavezne tehničke specifikacije', 'Pristupni podaci,Tehničke specifikacije', implode( ',', array_column( $units, 'name' ) ) );
		$check( 'msan: polja jednom', 'catalog_url,price_url,cert,cert_pin', implode( ',', array_column( $units[0]['sections'][0]['vars'], 'name' ) ) );
		$check( 'msan: zasebni statusi', 'Katalog proizvoda,Cijene i zalihe', implode( ',', array_column( $units[0]['parts'], 'name' ) ) );
	}

	echo "== 2. Naknadno uključivanje grupe predloška (u memoriji)\n";
	$tpl  = Supplier_Page::template( 'also' );
	$old  = array_merge( $tpl, array( 'sources' => array_values( array_filter( $tpl['sources'], static fn( $s ) => '' === (string) ( $s['group'] ?? '' ) ) ), 'vars' => array_filter( $tpl['vars'], static fn( $v ) => '' === (string) ( $v['group'] ?? '' ) ) ) );
	unset( $old['groups'] );
	$off = Connection::switch( 'also', $old, array( 'extra' => false ) );
	$on  = Connection::switch( 'also', $old, array( 'extra' => true ) );
	$check( 'isključeno: profil bez promjene', 'da', $off === Profile::settle( $old ) ? 'da' : 'ne' );
	$extra_ids = array_column( array_filter( $tpl['sources'], static fn( $s ) => in_array( (string) ( $s['group'] ?? '' ), array( '', 'extra' ), true ) ), 'id' );
	$check( 'uključeno: izvori predloška dodani iza postojećih', implode( ',', $extra_ids ), implode( ',', array_column( $on['sources'], 'id' ) ) );
	$check( 'uključeno: postojeći izvor isti', 'da', $on['sources'][0] === $old['sources'][0] ? 'da' : 'ne' );
	$check( 'uključeno: varijable grupe', 'da', ! array_diff( array_keys( $tpl['vars'] ), array_keys( $on['vars'] ) ) ? 'da' : 'ne' );
	$check( 'uključeno: grupa uključena', 'da', Profile::on( $on['groups']['extra'] ) ? 'da' : 'ne' );

	echo "== 3. Vlastiti dobavljač: jedna prijava po vezi, modal sprema samo svoja polja\n";
	$isolated = cbc_test_isolate_suppliers();
	$auth     = array( 'type' => 'password', 'user' => '{ftp_user}', 'pass' => '{ftp_pass}' );
	$data     = array(
		'id'      => $id,
		'name'    => 'CBC test K895',
		'vars'    => array(
			'feed_url' => array( 'label' => 'URL', 'secret' => true ),
			'ftp_user' => array( 'label' => 'Korisničko ime' ),
			'ftp_pass' => array( 'label' => 'Lozinka', 'secret' => true ),
			'ftp_port' => array( 'label' => 'Port', 'default' => '22' ),
		),
		'sources' => array(
			array( 'id' => 'feed', 'name' => 'Feed', 'role' => 'catalog', 'transport' => 'http', 'url' => '{feed_url}', 'min_interval' => 0, 'fields' => array( 'sku' => 'sku' ) ),
			array( 'id' => 'a', 'name' => 'A', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://k895.example.com:{ftp_port}/a.csv', 'auth' => $auth, 'min_interval' => 0, 'fields' => array( 'sku' => 'sku' ) ),
			array( 'id' => 'b', 'name' => 'B', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://k895.example.com:{ftp_port}/b.csv', 'auth' => $auth, 'min_interval' => 0, 'fields' => array( 'sku' => 'sku' ) ),
		),
	);
	Profiles::save( $data, array( 'feed_url' => 'https://k895.example.com/feed.xml', 'ftp_user' => 'u1', 'ftp_pass' => 'p1' ) );
	$units = Connection::units( Profiles::get( $id ) );
	$check( 'vlastiti: HTTP izvor i jedna SFTP veza', 'Feed[wait],k895.example.com[wait]', $names( $units ) );
	$check( 'SFTP veza: datoteke', 'a,b', implode( ',', array_column( $units[1]['sections'][0]['files'], 'id' ) ) );
	$check( 'SFTP veza: prijava jednom', 'ftp_user,ftp_pass,ftp_port', implode( ',', array_column( $units[1]['sections'][0]['vars'], 'name' ) ) );

	$save   = static fn( array $post ) => cbc_test_call( array( Supplier_Page::class, 'save' ), $post + array( 'cbc_supplier' => $id, 'cbc_section' => 'connection', 'cbc_keep' => '1' ), $admin, true );
	$stored = static fn() => Profiles::values( $id );
	$r      = $save( array( 'values' => array( 'ftp_user' => 'u2', 'ftp_pass' => '' ) ) );
	$v      = $stored();
	$check( 'modal: spremljeno', 'da', ! empty( $r['json']['success'] ) ? 'da' : 'ne' );
	$check( 'modal: korisnik promijenjen, prazna lozinka zadržana, ostalo isto', 'u2/p1/https://k895.example.com/feed.xml', ( $v['ftp_user'] ?? '' ) . '/' . ( $v['ftp_pass'] ?? '' ) . '/' . ( $v['feed_url'] ?? '' ) );
	$check( 'modal: izvori isti', wp_json_encode( $data['sources'] ), wp_json_encode( array_map( static fn( $s ) => array_intersect_key( $s, $data['sources'][0] + array( 'auth' => 1 ) ), Profiles::all()[ $id ]['sources'] ) ) );

	$r = $save( array( 'values' => array( 'feed_url' => 'ftp://k895.example.com/x' ) ) );
	$check( 'neispravna adresa: odbijeno s poljem', 'values[feed_url]', $r['json']['data']['field'] ?? '-' );
	$check( 'neispravna adresa: ništa spremljeno', 'https://k895.example.com/feed.xml', $stored()['feed_url'] ?? '' );

	$r   = $save( array( 'groups' => array( 'nema' => '1' ), 'values' => array() ) );
	$check( 'grupa koje nema u predlošku: profil isti', 'feed,a,b', implode( ',', array_column( Profiles::all()[ $id ]['sources'], 'id' ) ) );

	$r = $save( array( 'sources' => array( 'a' => array( 'name' => 'Cjenik', 'min_interval' => '0', 'format' => 'csv', 'record' => '', 'decimal' => 'comma' ) ) ) );
	$a = array_column( Profiles::all()[ $id ]['sources'], null, 'id' )['a'];
	$check( 'napredne postavke: izvor spremljen, pristupni podaci isti', 'Cjenik/csv/comma/u2/p1', $a['name'] . '/' . $a['format'] . '/' . $a['decimal'] . '/' . $stored()['ftp_user'] . '/' . $stored()['ftp_pass'] );

	echo "== 4. Stvarno spremanje: predložak test-k895 (stara adresa, postojeći izvori grupe, višestruko uključivanje)\n";
	$api  = array( 'type' => 'basic', 'user' => '{api_user}', 'pass' => '{api_pass}' );
	$sftp = static fn( string $u, string $p ) => array( 'type' => 'basic', 'user' => '{' . $u . '}', 'pass' => '{' . $p . '}' );
	$tpl  = array(
		'id'      => $tid,
		'name'    => 'CBC test K895',
		'quick'   => false,
		'groups'  => array( 'extra' => array( 'label' => 'Dodatni podaci', 'toggle' => 'Poveži dodatne podatke', 'optional' => true, 'enabled' => false ) ),
		'vars'    => array(
			'catalog_url' => array( 'label' => 'URL kataloga', 'default' => 'https://k895.example.com/cat.xml' ),
			'price_url'   => array( 'label' => 'URL cijena i zaliha', 'default' => 'https://k895.example.com/price.csv' ),
			'api_user'    => array( 'label' => 'Korisničko ime' ),
			'api_pass'    => array( 'label' => 'Lozinka', 'secret' => true ),
			'sftp_host'   => array( 'label' => 'Poslužitelj', 'default' => 'k895.example.com', 'group' => 'extra' ),
			'sftp_user'   => array( 'label' => 'Korisničko ime', 'group' => 'extra' ),
			'sftp_pass'   => array( 'label' => 'Lozinka', 'secret' => true, 'group' => 'extra' ),
		),
		'sources' => array(
			array( 'id' => 'catalog', 'name' => 'Katalog', 'role' => 'catalog', 'transport' => 'http', 'url' => '{catalog_url}', 'auth' => $api, 'min_interval' => 600, 'fields' => array( 'sku' => 'sku' ) ),
			array( 'id' => 'prices', 'name' => 'Cijene', 'role' => 'price_stock', 'transport' => 'http', 'url' => '{price_url}', 'auth' => $api, 'min_interval' => 600, 'fields' => array( 'sku' => 'sku' ) ),
			array( 'id' => 'e1', 'name' => 'E1', 'group' => 'extra', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://{sftp_host}/a.txt.zip', 'entry' => 'a.txt', 'auth' => $sftp( 'sftp_user', 'sftp_pass' ), 'min_interval' => 0, 'fields' => array( 'sku' => 'Sku' ) ),
			array( 'id' => 'e2', 'name' => 'E2', 'group' => 'extra', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://{sftp_host}/b.txt', 'link' => array( 'source' => 'e1', 'to' => 'K' ), 'auth' => $sftp( 'sftp_user', 'sftp_pass' ), 'min_interval' => 0, 'fields' => array( 'sku' => 'ID' ) ),
			array( 'id' => 'e3', 'name' => 'E3', 'group' => 'extra', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://{sftp_host}/c.txt', 'link' => array( 'source' => 'e1', 'to' => 'K' ), 'auth' => $sftp( 'sftp_user', 'sftp_pass' ), 'min_interval' => 0, 'fields' => array( 'sku' => 'ID' ) ),
		),
	);
	file_put_contents( $tfile, wp_json_encode( $tpl ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	// The saved profile: an older shape (a base address and paths) and two files of the group added by hand, two logins.
	$old = array(
		'id'      => $tid,
		'name'    => 'CBC test K895',
		'vars'    => array(
			'base_url' => array( 'label' => 'Adresa servisa', 'default' => 'https://k895.example.com' ),
			'api_user' => array( 'label' => 'Korisničko ime' ),
			'api_pass' => array( 'label' => 'Lozinka', 'secret' => true ),
			'u1'       => array( 'label' => 'Korisničko ime' ),
			'p1'       => array( 'label' => 'Lozinka', 'secret' => true ),
			'u2'       => array( 'label' => 'Korisničko ime' ),
			'p2'       => array( 'label' => 'Lozinka', 'secret' => true ),
		),
		'sources' => array(
			array( 'id' => 'catalog', 'name' => 'Katalog', 'role' => 'catalog', 'transport' => 'http', 'url' => '{base_url}/cat.xml', 'auth' => $api, 'min_interval' => 3600, 'fields' => array( 'sku' => 'sku', 'name' => 'title' ) ),
			array( 'id' => 'prices', 'name' => 'Cijene', 'role' => 'price_stock', 'transport' => 'http', 'url' => '{base_url}/price.csv', 'auth' => $api, 'min_interval' => 1800, 'fields' => array( 'sku' => 'sku' ) ),
			array( 'id' => 's1', 'name' => 'Moj A', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://k895.example.com/a.txt.zip', 'auth' => $sftp( 'u1', 'p1' ), 'min_interval' => 7200, 'fields' => array( 'sku' => 'Sku', 'gallery' => 'Img' ) ),
			array( 'id' => 's2', 'name' => 'Moj B', 'role' => 'price_stock', 'transport' => 'sftp', 'url' => 'sftp://k895.example.com/b.txt', 'link' => array( 'source' => 's1', 'to' => 'K' ), 'auth' => $sftp( 'u2', 'p2' ), 'min_interval' => 7200, 'fields' => array( 'sku' => 'ID', 'description' => 'Desc' ) ),
		),
	);
	Profiles::save( $old, array( 'api_user' => 'a1', 'api_pass' => 'ap', 'u1' => 'x1', 'p1' => 'y1', 'u2' => 'x2', 'p2' => 'y2' ) );
	$mine   = static fn() => array_column( Profiles::all()[ $tid ]['sources'], null, 'id' );
	$keep   = static fn() => wp_json_encode( array_intersect_key( $mine(), array_flip( array( 's1', 's2' ) ) ) );
	$kept   = $keep();
	$tsave  = static fn( array $post ) => cbc_test_call( array( Supplier_Page::class, 'save' ), $post + array( 'cbc_supplier' => $tid, 'cbc_section' => 'connection', 'cbc_keep' => '1' ), $admin, true );
	$units  = array_column( Connection::units( Profiles::get( $tid ) ), null, 'key' );
	$shared = $units['src-catalog'] ?? array();
	$group  = $units['group-extra'] ?? array();
	$check( 'zajednička prijava: jedna cjelina, polja jednom', 'Pristupni podaci:catalog_url,price_url,api_user,api_pass', ( $shared['name'] ?? '' ) . ':' . implode( ',', array_column( $shared['sections'][0]['vars'] ?? array(), 'name' ) ) );
	$check( 'stara adresa: URL kataloga je sadašnja adresa', 'https://k895.example.com/cat.xml', $shared['sections'][0]['vars'][0]['value'] ?? '' );
	$check( 'grupa: postojeći izvori, dvije prijave', 's1,s2/Prijava 1,Prijava 2', implode( ',', $group['ids'] ?? array() ) . '/' . implode( ',', array_column( $group['sections'] ?? array(), 'title' ) ) );
	$check( 'grupa: nudi samo nedostajući', 'E3', implode( ',', $group['add']['names'] ?? array() ) );

	$r = $tsave( array( 'values' => array( 'catalog_url' => 'https://k895.example.com/cat.xml', 'price_url' => 'https://k895.example.com/price2.csv', 'api_user' => 'a2', 'api_pass' => '' ) ) );
	$m = $mine();
	$v = Profiles::values( $tid );
	$check( 'zajednički modal: spremljeno', 'da', ! empty( $r['json']['success'] ) ? 'da' : 'ne' );
	$check( 'nepromijenjena adresa ostaje, promijenjena prelazi na varijablu predloška', '{base_url}/cat.xml|{price_url}|https://k895.example.com/price2.csv', $m['catalog']['url'] . '|' . $m['prices']['url'] . '|' . ( $v['price_url'] ?? '' ) );
	$check( 'osnovna adresa ostaje dok je katalog koristi; prijava jednom', 'da/a2/ap', ( isset( Profiles::all()[ $tid ]['vars']['base_url'] ) ? 'da' : 'ne' ) . '/' . ( $v['api_user'] ?? '' ) . '/' . ( $v['api_pass'] ?? '' ) );
	$r = $tsave( array( 'values' => array( 'catalog_url' => 'https://k895.example.com/cat2.xml' ) ) );
	$m = $mine();
	$check( 'obje adrese po predlošku, osnovna uklonjena, rasporedi i mapiranje isti', '{catalog_url}|ne|3600|1800|title', $m['catalog']['url'] . '|' . ( isset( Profiles::all()[ $tid ]['vars']['base_url'] ) ? 'da' : 'ne' ) . '|' . $m['catalog']['min_interval'] . '|' . $m['prices']['min_interval'] . '|' . ( $m['catalog']['fields']['name'] ?? '' ) );
	$check( 'dohvat iz istih adresa', 'https://k895.example.com/cat2.xml', Profiles::get( $tid )->expand( '{catalog_url}' ) );

	$r = $tsave( array( 'groups' => array( 'extra' => '1' ), 'values' => array( 'sftp_user' => '' ) ) );
	$check( 'uključivanje bez prijave: odbijeno s poljem', 'values[sftp_user]', $r['json']['data']['field'] ?? '-' );
	$check( 'uključivanje bez prijave: ništa spremljeno', 'ne', isset( Profiles::all()[ $tid ]['groups'] ) ? 'da' : 'ne' );
	$count = static fn() => implode( ',', array_column( $mine(), 'id' ) ) . '/' . implode( ',', array_column( (array) ( Profiles::all()[ $tid ]['groups']['extra']['sources'] ?? array() ), 'id' ) );
	foreach ( array( '1', '1', '0', '1' ) as $n => $flag ) {
		$tsave( array( 'groups' => array( 'extra' => $flag ), 'values' => array( 'sftp_user' => 'su', 'sftp_pass' => 'sp' ) ) );
		$check( 'uključivanje ' . ( $n + 1 ) . ' (' . ( '1' === $flag ? 'uključeno' : 'isključeno' ) . '): samo nedostajući, bez duplikata', '1' === $flag ? 'catalog,prices,s1,s2,e3/' : 'catalog,prices,s1,s2/e3', $count() );
	}
	$check( 'dodani izvor povezan s postojećim', 's1', $mine()['e3']['link']['source'] ?? '-' );
	$check( 'postojeći izvori grupe nepromijenjeni (id, mapiranje, veza, raspored, prijava)', $kept, $keep() );
	$v = Profiles::values( $tid );
	$check( 'odvojene prijave ostaju', 'x1/y1/x2/y2/su', ( $v['u1'] ?? '' ) . '/' . ( $v['p1'] ?? '' ) . '/' . ( $v['u2'] ?? '' ) . '/' . ( $v['p2'] ?? '' ) . '/' . ( $v['sftp_user'] ?? '' ) );
	$units = array_column( Connection::units( Profiles::get( $tid ) ), null, 'key' );
	$check( 'nakon uključivanja: cjelina sa svim izvorima, dodani pod prekidačem grupe', 's1,s2,e3/E3/Poveži dodatne podatke', implode( ',', $units['group-extra']['ids'] ) . '/' . implode( ',', $units['group-extra']['add']['names'] ?? array() ) . '/' . ( $units['group-extra']['add']['toggle'] ?? '' ) );
} catch ( \Throwable $e ) {
	$check( 'provjera bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	foreach ( array( $id, $tid ) as $one ) {
		if ( Profiles::get( $one ) ) {
			Profiles::delete( $one );
		}
	}
	wp_delete_file( $tfile );
	$check( 'privremeni predložak uklonjen', 'ne', file_exists( $tfile ) ? 'da' : 'ne' );
	isset( $isolated ) && $isolated();
	$check( 'stvarni profili i pristupni podaci nepromijenjeni', $before, $raw() );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k895.php" 2>&1)"
CODE=$?
OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
