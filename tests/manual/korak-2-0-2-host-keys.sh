#!/usr/bin/env bash
# Ručna provjera zajedničkih SFTP otisaka (2.0.2, Host_Keys), bez mreže i bez stvarnog dobavljača:
#   1. registar predložaka: ALSO paco.also.com:22, svih pet SFTP izvora predloška ga očekuje bez potvrde
#   2. stariji profili (otisak po izvoru): isti otisci jednog poslužitelja i porta postaju zajednički,
#      različiti (i različit od otiska predloška) ostaju svaki svoj uz upozorenje; profili se ne mijenjaju
#   3. drugi port i drugi poslužitelj nikad ne dijele otisak
#   4. obrazac izvora: prikazani otisak pri spremanju ništa ne mijenja (ni kod različitih otisaka);
#      upisan drugi otisak vrijedi za sve izvore tog poslužitelja i uklanja upozorenje
#   5. potvrda u dijalogu (Host_Keys::confirm) i ažuriranje na jednom mjestu vrijede za sve izvore
# Samo testni dobavljači test-hk-* i poslužitelji *.invalid; cbc_host_keys i upozorenja host_key
# zapisuju se prije prve izmjene u datoteku i vraćaju na kraju (i kad provjera padne), provjereno iz baze.
# Pokretanje iz Site shell-a: bash wp-content/plugins/connect-by-code/tests/manual/korak-2-0-2-host-keys.sh
set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/cbc-hostkeys.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Host_Keys;
use ConnectByCode\Support\Alerts;

require_once CBC_PATH . 'tests/recent-guard.php';

$work = (string) getenv( 'CBC_WORK' );
$ok   = 0;
$fail = 0;
$check = static function ( string $what, string $want, string $got ) use ( &$ok, &$fail ): void {
	if ( $want === $got ) {
		++$ok;
		echo "OK   {$what}\n";
	} else {
		++$fail;
		echo "FAIL {$what}: očekivano [{$want}], dobiveno [{$got}]\n";
	}
};

$k1   = 'SHA256:' . str_repeat( 'A', 43 );
$k2   = 'SHA256:' . str_repeat( 'B', 43 );
$k3   = 'SHA256:' . str_repeat( 'C', 43 );
$k4   = 'SHA256:' . str_repeat( 'D', 43 );
$k5   = 'SHA256:' . str_repeat( 'E', 43 );
$also = 'SHA256:KcIXJY51yxvGq8hAN2oAeE494FhwqRbfZ2LZdcDNn0A';
$ids  = array( 'test-hk-a', 'test-hk-b', 'test-hk-c', 'test-hk-d', 'test-hk-e' );

$save = static function ( string $id, array $sources ): void {
	$list = array();
	foreach ( $sources as $n => [ $url, $key ] ) {
		$list[] = array( 'id' => 's' . $n, 'role' => 0 === $n ? 'catalog' : 'price_stock', 'transport' => 'sftp', 'url' => $url, 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'host_key' => $key, 'format' => 'csv', 'fields' => 0 === $n ? array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ) : array( 'sku' => 'sku', 'cost' => 'cost' ) );
	}
	Profiles::save( array( 'id' => $id, 'name' => 'CBC test ' . $id, 'vars' => array( 'user' => array(), 'pass' => array( 'secret' => true ) ), 'sources' => $list ), array( 'user' => 'u', 'pass' => 'tajna-hk' ) );
};

$clean = static function () use ( $ids ): void {
	foreach ( $ids as $id ) {
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		Alerts::forget( $id );
	}
};

global $wpdb;
$last = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cbc_test_host_keys_start( "{$work}/host-keys.backup" );
$back = 'nije vraćeno';

try {
	$clean();

	echo "== 1. Registar predložaka\n";
	$check( 'ALSO u registru predložaka', $also, Host_Keys::known()['paco.also.com:22'] ?? '-' );
	$t       = Wizard::templates()['also'];
	$vars    = array_map( static fn( $v ) => (string) ( $v['default'] ?? '' ), (array) $t['vars'] );
	$sources = (array) $t['sources'];
	foreach ( (array) $t['groups'] as $g ) {
		$sources = array_merge( $sources, (array) ( $g['sources'] ?? array() ) );
	}
	$sftp = array_filter( $sources, static fn( $s ) => 'sftp' === ( $s['transport'] ?? '' ) );
	$want = array_map( static fn( $s ) => Host_Keys::expected( Host_Keys::server( (string) preg_replace_callback( '/\{([a-z0-9_]+)\}/', static fn( $m ) => $vars[ $m[1] ] ?? '', (string) $s['url'] ) ), (string) ( $s['host_key'] ?? '' ) ), $sftp );
	$check( 'ALSO: svi SFTP izvori predloška (5 dodatnih podataka + stock.txt) očekuju poznati otisak, bez potvrde korisnika', '6/' . $also, count( $sftp ) . '/' . implode( ',', array_unique( $want ) ) );
	$check( 'nepoznat poslužitelj nema otisak (potvrda pri prvom povezivanju)', '', Host_Keys::expected( 'cbc-z.invalid:22' ) );

	echo "== 2. Stariji profili: usklađivanje (Host_Keys::settle)\n";
	$save( 'test-hk-a', array( array( 'sftp://cbc-a.invalid/a.csv', $k1 ), array( 'sftp://cbc-a.invalid:22/b.csv', $k1 ), array( 'sftp://cbc-a.invalid:2222/c.csv', $k2 ) ) );
	$save( 'test-hk-b', array( array( 'sftp://CBC-A.invalid/d.csv', $k1 ) ) );
	$save( 'test-hk-c', array( array( 'sftp://cbc-c.invalid/e.csv', $k1 ) ) );
	$save( 'test-hk-d', array( array( 'sftp://cbc-c.invalid/f.csv', $k3 ), array( 'sftp://cbc-c.invalid/g.csv', '' ) ) );
	// A real ALSO supplier of this shop on the same server would take part: then the template case is left out.
	$real = false;
	foreach ( Profiles::all() as $id => $p ) {
		$prof = str_starts_with( (string) $id, 'test-' ) ? null : Profiles::get( (string) $id );
		foreach ( $prof ? $prof->sources : array() as $src ) {
			$real = $real || ( 'sftp' === $src['transport'] && 'paco.also.com:22' === Host_Keys::server( $prof->expand( (string) $src['url'], true ) ) );
		}
	}
	$paco = ! $real && ! isset( Host_Keys::confirmed()['paco.also.com:22'] );
	if ( $paco ) {
		$save( 'test-hk-e', array( array( 'sftp://paco.also.com/cnet.zip', $k4 ), array( 'sftp://paco.also.com/text.zip', '' ) ) );
	} else {
		echo "INFO trgovina ima stvarni ALSO SFTP: slučaj otiska različitog od predloška preskočen (stvarni podaci se ne diraju)\n";
	}
	$before = wp_json_encode( array_intersect_key( Profiles::all(), array_flip( $ids ) ) );
	Host_Keys::settle();
	$c = Host_Keys::confirmed();
	$check( 'isti otisak kod više izvora i dobavljača: zajednički za poslužitelj i port', $k1 . '/' . $k2, ( $c['cbc-a.invalid:22'] ?? '-' ) . '/' . ( $c['cbc-a.invalid:2222'] ?? '-' ) );
	$check( 'različiti otisci istog poslužitelja: ne preuzimaju se', '-', $c['cbc-c.invalid:22'] ?? '-' );
	$al = Alerts::all();
	$check( 'upozorenje samo kod dobavljača s različitim otiscima (i različitim od predloška)', $paco ? 'ne/ne/da/da/da' : 'ne/ne/da/da/ne', implode( '/', array_map( static fn( $id ) => isset( $al[ $id ]['host_key'] ) ? 'da' : 'ne', $ids ) ) );
	$check( 'upozorenje navodi poslužitelj', 'da', str_contains( (string) ( $al['test-hk-c']['host_key']['message'] ?? '' ), 'cbc-c.invalid:22' ) ? 'da' : 'ne' );
	$check( 'dotad svaki izvor svoj otisak; izvor bez otiska nijedan (potvrda pri povezivanju)', "{$k1}/{$k3}/-", Host_Keys::expected( 'cbc-c.invalid:22', $k1 ) . '/' . Host_Keys::expected( 'cbc-c.invalid:22', $k3 ) . '/' . ( Host_Keys::expected( 'cbc-c.invalid:22', '' ) ?: '-' ) );
	if ( $paco ) {
		$check( 'otisak različit od predloška: izvor zadržava svoj, ostali izvori poslužitelja predložak', "-/{$k4}/{$also}", ( Host_Keys::confirmed()['paco.also.com:22'] ?? '-' ) . '/' . Host_Keys::expected( 'paco.also.com:22', $k4 ) . '/' . Host_Keys::expected( 'paco.also.com:22', '' ) );
	}
	$check( 'profili, pristupni podaci, putanje i mapiranja nepromijenjeni', 'da', wp_json_encode( array_intersect_key( Profiles::all(), array_flip( $ids ) ) ) === $before ? 'da' : 'ne' );
	Host_Keys::settle();
	$check( 'ponovno usklađivanje ništa ne mijenja', wp_json_encode( $c ), wp_json_encode( Host_Keys::confirmed() ) );

	echo "== 3. Poslužitelj i port\n";
	$check( 'drugi port ne dijeli otisak', $k2, Host_Keys::expected( 'cbc-a.invalid:2222', '' ) );
	$check( 'drugi poslužitelj ne dijeli otisak', '-', Host_Keys::expected( 'cbc-b.invalid:22', '' ) ?: '-' );
	$check( 'novi izvor istog poslužitelja odmah ima zajednički otisak', $k1, Host_Keys::expected( Host_Keys::server( 'sftp://cbc-a.invalid/novi.csv' ) ) );

	echo "== 4. Obrazac izvora\n";
	$data   = Profiles::all()['test-hk-d'];
	$values = Profiles::values( 'test-hk-d' );
	$check( 'obrazac prikazuje otisak koji izvor očekuje', $k3, Source_Edit::form( $data, $values, 's0' )['host_key'] ?? '-' );
	Source_Edit::build( $data, $values, 's0', array( 'transport' => 'sftp', 'url' => '', 'format' => 'csv', 'user' => 'u', 'host_key' => $k3 ) );
	$check( 'spremanje s prikazanim otiskom ne prepisuje različite otiske', '-/da', ( Host_Keys::confirmed()['cbc-c.invalid:22'] ?? '-' ) . '/' . ( isset( Alerts::all()['test-hk-c']['host_key'] ) ? 'da' : 'ne' ) );
	[ $built ] = Source_Edit::build( $data, $values, 's0', array( 'transport' => 'sftp', 'url' => '', 'format' => 'csv', 'user' => 'u', 'host_key' => $k5 ) );
	$al = Alerts::all();
	$check( 'upisan drugi otisak: vrijedi za sve izvore poslužitelja, upozorenja uklonjena', "{$k5}/{$k5}/{$k5}/ne/ne", Host_Keys::expected( 'cbc-c.invalid:22', $k1 ) . '/' . Host_Keys::expected( 'cbc-c.invalid:22', $k3 ) . '/' . Host_Keys::expected( 'cbc-c.invalid:22', '' ) . '/' . ( isset( $al['test-hk-c']['host_key'] ) ? 'da' : 'ne' ) . '/' . ( isset( $al['test-hk-d']['host_key'] ) ? 'da' : 'ne' ) );
	$check( 'drugi poslužitelj u obrascu ne nasljeđuje stari otisak izvora', '-', ( Source_Edit::build( $data, $values, 's0', array( 'transport' => 'sftp', 'url' => 'sftp://cbc-n.invalid/x.csv', 'format' => 'csv', 'user' => 'u' ) )[0]['sources'][0]['host_key'] ?? '' ) ?: '-' );

	echo "== 5. Potvrda i promjena na jednom mjestu\n";
	if ( $paco ) {
		Host_Keys::confirm( 'paco.also.com:22', $also );
		$al = Alerts::all();
		$check( 'potvrđen otisak vrijedi i za izvor s drugim starim otiskom; upozorenje uklonjeno', "{$also}/ne", Host_Keys::expected( 'paco.also.com:22', $k4 ) . '/' . ( isset( $al['test-hk-e']['host_key'] ) ? 'da' : 'ne' ) );
	}
	Host_Keys::confirm( 'cbc-a.invalid:22', $k4 );
	$check( 'novi otisak na jednom mjestu: svi izvori i dobavljači tog poslužitelja, drugi port ostaje', "{$k4}/{$k4}/{$k2}", Host_Keys::expected( 'cbc-a.invalid:22', $k1 ) . '/' . Host_Keys::expected( Host_Keys::server( 'sftp://CBC-A.invalid/d.csv' ), $k1 ) . '/' . Host_Keys::expected( 'cbc-a.invalid:2222', $k2 ) );
	Host_Keys::confirm( 'cbc-a.invalid:22', 'nije otisak' );
	$check( 'neispravan otisak se ne sprema', $k4, Host_Keys::confirmed()['cbc-a.invalid:22'] ?? '-' );
	$check( 'nadogradnja sheme 8 usklađuje otiske', '8/da', Schema::VERSION . '/' . ( method_exists( Schema::class, 'migrate_to_8' ) ? 'da' : 'ne' ) );
} catch ( \Throwable $e ) {
	$check( 'bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() );
} finally {
	$clean();
	// The log lines of this check's confirmations (test servers only).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_log WHERE id > %d AND supplier IN ('', 'test-hk-a', 'test-hk-b', 'test-hk-c', 'test-hk-d', 'test-hk-e') AND ( context LIKE %s OR context LIKE %s OR supplier <> '' )", $last, '%.invalid%', '%paco.also.com%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$back = cbc_test_host_keys_end( "{$work}/host-keys.backup" );
}

$check( 'cbc_host_keys i upozorenja host_key vraćeni kako su bili (iz baze)', 'ok', $back );
$check( 'testni dobavljači uklonjeni', '0', (string) count( array_intersect_key( Profiles::all(), array_flip( $ids ) ) ) );

echo "\nUkupno: {$ok} OK, {$fail} FAIL\n";
file_put_contents( "{$work}/result", (string) $fail );
PHP

cd "$WP_ROOT" || exit 1
CBC_WORK="$WORK" wp eval-file "$WORK/check.php"
[ "$(cat "$WORK/result" 2>/dev/null)" = "0" ]
