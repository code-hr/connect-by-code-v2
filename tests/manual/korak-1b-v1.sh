#!/usr/bin/env bash
# Ručna provjera prijelaza licence V1 → V2 (2.0.1, pilot shop.code.hr):
#
#  1  stvarni kod V1 0.5.24 (License::connect() i Hub_Client, učitani u zasebnom imenskom prostoru) zapisuje
#     licencu u svom formatu: cbc_hub_site sa šifriranim {token, key}, host, licenca Huba, bez potpisa V2;
#     wp-config.php ima V1-ov CBC_HUB_URL na stari Hub (https://hub.code.hr), kao na pilotu;
#  2  V2 na mjestu V1 (ista opcija): prva automatska provjera (kao pri otvaranju stranice Licenca) kad
#     posrednik ili vatrozid vrati 404/409/403 bez odgovora licencnog API-ja (i 404 not_found kao Hub):
#     ključ ostaje, „nedostupno”, bez poruke „Licenca više ne vrijedi” (V2 2.0.0 je tu brisao ključ);
#  3  prva provjera prema lokalnoj kopiji stranice (stvarni zahtjev, potpis V2 razvojnim parom): isti ključ
#     bez ponovnog unosa, potpisan odgovor, aktivna licenca, V1 token ostaje uz ključ (R16), ključ nepromijenjen;
#  4  sigurnost ostaje: izričit odgovor stranice (nepostojeći ključ, stvarni zahtjev: 404 invalid) i dalje
#     uklanja ključ; krivi potpis se ne prihvaća;
#  5  samo V1-ov CBC_HUB_URL (bez CBC_LICENSE_URL), okruženje nije production: V2 pita https://connect.code.hr,
#     nikad Hub (zahtjev se presreće i ne odlazi na produkciju).
#
# Bez stvarnog Huba i dobavljača. Sve radi u izoliranom WordPressu (tests/lib/wp-sandbox.sh, adresa
# http://localhost kao trgovina); stvarni zahtjevi samo do http://localhost:10044 (vlastiti
# pre_http_request, svaki drugi host je FAIL). Lokalna kopija stranice pri provjeri bilježi samo vrijeme
# javljanja (kao svaka provjera); nijedna domena se ne veže i nijedna licenca ne mijenja. Licencna opcija
# sandboxa vraća se na zatečeno stanje; stvarna trgovina se samo čita (sbx_shop_digest).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-1b-v1.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
V1="${CBC_V1_PATH:-$(cd "$WP_ROOT/../../.." && pwd)/b2b-webshop/app/public/wp-content/plugins/connect-by-code}"
SITE_URL="http://localhost:10044"
SITE_ROOT="/Users/Robert/Local Sites/connect-by-code/app/public"
SITE_RUN="$HOME/Library/Application Support/Local/run/XNiJHtfaJ/conf"
SITE_PHP="$HOME/Library/Application Support/Local/lightning-services/php-8.5.3+1/bin/darwin-arm64/bin"
# The development pair of the local site (public half only).
SITE_PUBLIC_KEY="qDwVXKOjGzYqO3nltMOqiORo2nW7SHBXGuXvi2VapTA="

command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2; exit 2; }
grep -q "Version:           0.5.24" "$V1/connect-by-code.php" 2>/dev/null || { echo "FAIL  V1 0.5.24 nije pronađen (CBC_V1_PATH)" >&2; exit 2; }
curl -s -m 5 -o /dev/null "$SITE_URL/wp-json/cbc/v1/plugin" || { echo "FAIL  lokalna kopija stranice ($SITE_URL) ne odgovara" >&2; exit 2; }

STARTED=$(date +%s)
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-1b-v1
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
sbx_wp_home http://localhost || { echo "FAIL  adresa izoliranog WordPressa"; exit 1; }
WORK="$SBX"
site_wp() {
	( export MYSQL_HOME="$SITE_RUN/mysql" PHPRC="$SITE_RUN/php" PATH="$SITE_PHP:$PATH"; cd "$SITE_ROOT" && wp "$@" )
}

cd "$SBX" || exit 2
SNAP='echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ), "dropped" => get_transient( "cbc_license_dropped" ) ) );'
sbx_wp eval "$SNAP" > "$WORK/before.json"

# The real V1 0.5.24 license code, in its own namespace so it loads beside V2 (no other change).
mkdir -p "$WORK/v1"
for f in License/class-license.php Hub/class-hub-client.php Support/class-crypto.php; do
	sed 's/ConnectByCode\\/CbcV1\\/g' "$V1/includes/$f" > "$WORK/v1/$(basename "$f")"
done
# The existing license of this shop on the local site (bound to localhost), read only, never printed.
site_wp eval 'global $wpdb; echo (string) $wpdb->get_var( "SELECT license_key FROM " . cbc_license_table() . " WHERE dev_host = '"'"'localhost'"'"' AND status = '"'"'active'"'"' ORDER BY id LIMIT 1" );' > "$WORK/key" 2>/dev/null
# V1's wp-config.php line stays (the hub); CBC_LICENSE_URL is V2's own, for the local site copy only.
echo "<?php define( 'CBC_HUB_URL', 'https://hub.code.hr' ); define( 'CBC_LICENSE_URL', '$SITE_URL' ); define( 'CBC_LICENSE_PUBLIC_KEY', '$SITE_PUBLIC_KEY' );" > "$WORK/config.php"
echo "<?php define( 'CBC_HUB_URL', 'https://hub.code.hr' );" > "$WORK/config-v1.php"

cat > "$WORK/t.php" <<'PHP'
<?php
namespace CbcV1\Logs { class Log { public static function add( ...$a ): void {} } }
namespace CbcV1\Suppliers { class Slots { public static function update( ...$a ): void {} } class Sources {} }
namespace {
use ConnectByCode\License\License;
use ConnectByCode\Support\Crypto;

[ $work ] = $args;
require "{$work}/v1/class-crypto.php";
require "{$work}/v1/class-hub-client.php";
require "{$work}/v1/class-license.php";

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$key   = trim( (string) file_get_contents( "{$work}/key" ) );
$opt   = static fn() => get_option( 'cbc_hub_site' );
$plain = static fn() => json_decode( Crypto::decrypt( (string) ( get_option( 'cbc_hub_site' )['secret'] ?? '' ) ), true );
$host  = (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );

// Fake HTTP only where a test says so; everything else goes to the real local site.
$fake  = null;
$asked = array();
$GLOBALS['cbc_asked'] = &$asked;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$fake, &$asked ) {
		$asked[] = $url;
		if ( null === $fake || ! str_contains( $url, $fake[0] ) ) {
			return $pre;
		}
		return array( 'response' => array( 'code' => $fake[1], 'message' => '' ), 'body' => is_array( $fake[2] ) ? wp_json_encode( $fake[2] ) : $fake[2], 'headers' => array(), 'cookies' => array() );
	},
	10,
	3
);
// Anything not faked above may only reach the local copy of the site: never connect.code.hr, the hub or any other host.
$foreign = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$foreign ) {
		$to = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . ':' . (int) wp_parse_url( $url, PHP_URL_PORT );
		if ( false !== $pre || 'localhost:10044' === $to ) {
			return $pre;
		}
		$foreign[] = $to;
		return new \WP_Error( 'http_request_failed', 'CBC test 1b-v1: samo lokalna kopija stranice' );
	},
	20,
	3
);

// V1 0.5.24 connects through the hub (its answer as Hub Api\Site::connect() sends it).
$v1 = static function ( string $use ) use ( &$fake ): void {
	delete_option( 'cbc_hub_site' );
	delete_transient( 'cbc_license_dropped' );
	$fake = array(
		'/v1/sites/connect',
		200,
		array(
			'ok'      => true,
			'token'   => bin2hex( random_bytes( 32 ) ),
			'site'    => array( 'host' => 'localhost' ),
			'license' => array( 'plan' => 'business', 'suppliers' => 4, 'ean' => true, 'offers' => true, 'extended' => true, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active' ),
		),
	);
	\CbcV1\License\License::connect( $use );
	$fake = null;
	$GLOBALS['cbc_v1_asked'] = end( $GLOBALS['cbc_asked'] );
};

try {
	echo "== 1. Licenca koju zapisuje V1 0.5.24\n";
	$check( 'ključ ove trgovine na lokalnoj kopiji stranice pročitan (nije ispisan)', 'da', $yn( strlen( $key ) > 10 ) );
	$v1( strtolower( " {$key} " ) );
	$o = $opt();
	$check( 'opcija V1: secret, host, license, activated_at, checked_at; bez potpisa V2', 'da|da|da|da|da|ne', implode( '|', array_map( $yn, array( isset( $o['secret'] ), isset( $o['host'] ), isset( $o['license'] ), isset( $o['activated_at'] ), isset( $o['checked_at'] ), isset( $o['signed'] ) ) ) ) );
	$s = $plain();
	$check( 'secret V1 = {token, key}, ključ normaliziran kao V1 (velika slova, bez razmaka)', 'da|da', $yn( 64 === strlen( (string) ( $s['token'] ?? '' ) ) ) . '|' . $yn( hash_equals( strtoupper( $key ), (string) ( $s['key'] ?? '' ) ) ) );
	\CbcV1\License\License::save_paused( array( 'test-k1bv1' => 'manual' ) );
	$check( 'V1 aktivan (vlastita provjera V1)', 'da', $yn( \CbcV1\License\License::is_active() ) );
	$check( 'V1 se spaja na Hub iz CBC_HUB_URL (presretnuto, bez stvarnog Huba)', 'https://hub.code.hr/v1/sites/connect', $GLOBALS['cbc_v1_asked'] );
	$snapshot = $opt();
	file_put_contents( "{$work}/snapshot.json", wp_json_encode( $snapshot ) );

	echo "== 2. V2 na mjestu V1: adresa koja nije licencni API\n";
	foreach ( array(
		array( 404, array( 'ok' => false, 'error' => 'not_found' ), 'posrednik: 404 not_found (kao Hub)' ),
		array( 404, '<html>Not Found</html>', 'posrednik: 404 bez JSON-a' ),
		array( 409, array( 'error' => 'conflict' ), 'posrednik: 409 bez koda API-ja' ),
		array( 403, '<html>Forbidden</html>', 'vatrozid: 403 bez koda API-ja' ),
	) as [ $status, $body, $label ] ) {
		update_option( 'cbc_hub_site', $snapshot, false );
		delete_transient( 'cbc_license_dropped' );
		$fake = array( '/wp-json/cbc/v1/license/', $status, $body );
		$got  = License::refresh();
		$fake = null;
		$check( "{$label}: ključ ostaje, nedostupno, bez poruke o uklanjanju", 'offline|da|da|ne|', $got . '|' . $yn( License::has_license() ) . '|' . $yn( ( $opt()['secret'] ?? '' ) === $snapshot['secret'] ) . '|' . $yn( false !== get_transient( 'cbc_license_dropped' ) ) . '|' . License::view()['activate_alert'] );
	}
	$check( 'zadnji potvrđeni odgovor (V1) vrijedi unutar 7 dana tolerancije', 'da', $yn( License::is_active() ) );

	echo "== 3. Prva provjera prema stranici (stvarni zahtjev, lokalna kopija)\n";
	update_option( 'cbc_hub_site', $snapshot, false );
	$asked = array();
	$got   = License::refresh();
	$o     = $opt();
	$s     = $plain();
	$check( 'prva automatska provjera uz CBC_HUB_URL na Hub: bez greške, upit licencnoj stranici (CBC_LICENSE_URL), ne Hubu', '|da', $got . '|' . $yn( 1 === count( $asked ) && str_starts_with( $asked[0], CBC_LICENSE_URL . '/wp-json/cbc/v1/license/check' ) ) );
	// R16: the V1 token stays beside the key (License::legacy_token(), for the one-time V1_Hub transfer and
	// the way back to V1; dropped 30 days after the transfer); the license check never sends it.
	$v1token = (string) ( json_decode( Crypto::decrypt( (string) ( $snapshot['secret'] ?? '' ) ), true )['token'] ?? '' );
	$check( 'isti ključ bez ponovnog unosa; V1 token ostaje uz ključ (R16), samo za prijenos', 'da|da', $yn( hash_equals( strtoupper( $key ), (string) ( $s['key'] ?? '' ) ) ) . '|' . $yn( '' !== $v1token && hash_equals( $v1token, License::legacy_token() ) ) );
	$check( 'potpisan odgovor V2, potvrđen sada, licenca aktivna, plan iz potpisa', 'da|da|da|da', $yn( ! empty( $o['signed'] ) ) . '|' . $yn( abs( time() - (int) $o['verified_at'] ) < 60 ) . '|' . $yn( License::is_active() ) . '|' . $yn( '' !== License::plan() ) );
	$check( 'datum aktivacije V1 zadržan', 'da', $yn( (int) $o['activated_at'] === (int) $snapshot['activated_at'] ) );

	echo "== 4. Sigurnost ostaje\n";
	update_option( 'cbc_hub_site', $snapshot, false );
	$forge = static function ( $r, $a, $url ) { if ( str_contains( $url, '/license/check' ) ) { $b = json_decode( (string) $r['body'], true ); $b['signature_v2'] = base64_encode( str_repeat( "\0", 64 ) ); $r['body'] = wp_json_encode( $b ); } return $r; };
	add_filter( 'http_response', $forge, 10, 3 );
	$got = License::refresh();
	remove_filter( 'http_response', $forge, 10 );
	$check( 'krivi potpis stvarnog odgovora: ne prihvaća se (nedostupno), bez novih prava', 'offline|ne', $got . '|' . $yn( ! empty( $opt()['signed'] ) ) );
	$v1( 'CBC-TEST-K1BV1-NEPOSTOJECI' );
	$got = License::refresh();
	$check( 'nepostojeći ključ, izričit odgovor stranice (stvarni 404 invalid): ključ uklonjen, poruka', 'invalid|ne|dropped', $got . '|' . $yn( License::has_license() ) . '|' . ( License::view()['activate_alert'] === License::message( 'dropped' ) ? 'dropped' : License::view()['activate_alert'] ) );
	update_option( 'cbc_hub_site', $snapshot, false );
	delete_transient( 'cbc_license_dropped' );
	$fake = array( '/wp-json/cbc/v1/license/', 409, array( 'ok' => false, 'error' => 'site' ) );
	$got  = License::refresh();
	$fake = null;
	$check( 'druga domena (409 site od API-ja): ključ uklonjen', 'site|ne', $got . '|' . $yn( License::has_license() ) );
	$check( 'stvarni zahtjevi samo prema lokalnoj kopiji stranice (localhost:10044)', 'nijedan drugi', array() === $foreign ? 'nijedan drugi' : implode( ',', array_unique( $foreign ) ) );
} finally {
	$before = json_decode( (string) file_get_contents( "{$work}/before.json" ), true );
	empty( $before['had'] ) ? delete_option( 'cbc_hub_site' ) : update_option( 'cbc_hub_site', $before['value'], false );
	false === ( $before['dropped'] ?? false ) ? delete_transient( 'cbc_license_dropped' ) : set_transient( 'cbc_license_dropped', $before['dropped'], DAY_IN_SECONDS );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
}
PHP

OUT="$(sbx_wp eval-file "$WORK/t.php" "$WORK" --require="$WORK/config.php" 2>&1)"
CODE=$?
cat > "$WORK/t5.php" <<'PHP'
<?php
use ConnectByCode\License\License;
[ $work ] = $args;
$asked = array();
// Every request is caught here: nothing reaches connect.code.hr or the hub.
add_filter( 'pre_http_request', static function ( $pre, $a, $url ) use ( &$asked ) { $asked[] = $url; return array( 'response' => array( 'code' => 503, 'message' => '' ), 'body' => '', 'headers' => array(), 'cookies' => array() ); }, 10, 3 );
echo "== 5. Samo V1-ov CBC_HUB_URL, bez CBC_LICENSE_URL\n";
$ok = 0;
try {
	update_option( 'cbc_hub_site', json_decode( (string) file_get_contents( "{$work}/snapshot.json" ), true ), false );
	$got  = License::refresh();
	$want = 'local|https://hub.code.hr|ne|offline|https://connect.code.hr/wp-json/cbc/v1/license/check|da';
	$have = wp_get_environment_type() . '|' . CBC_HUB_URL . '|' . ( defined( 'CBC_LICENSE_URL' ) ? 'da' : 'ne' ) . '|' . $got . '|' . ( $asked[0] ?? '-' ) . '|' . ( License::has_license() ? 'da' : 'ne' );
	$ok   = $want === $have;
	printf( "%-5s okruženje, CBC_HUB_URL, CBC_LICENSE_URL, rezultat, odredište V2, ključ ostaje: očekivano %s, dobiveno %s\n", $ok ? 'OK' : 'FAIL', $want, $have );
} finally {
	delete_option( 'cbc_hub_site' );
}
exit( $ok ? 0 : 1 );
PHP
OUT="$OUT
$(sbx_wp eval-file "$WORK/t5.php" "$WORK" --require="$WORK/config-v1.php" 2>&1)"
CODE=$(( CODE + $? ))
# The option back as it was before both processes.
sbx_wp eval '$b = json_decode( (string) file_get_contents( $args[0] ), true ); empty( $b["had"] ) ? delete_option( "cbc_hub_site" ) : update_option( "cbc_hub_site", $b["value"], false );' "$WORK/before.json" >/dev/null 2>&1
if [ "$(sbx_wp eval "$SNAP")" = "$(cat "$WORK/before.json")" ]; then
	OUT="$OUT
OK    licencna opcija i poruka izoliranog WordPressa vraćene na zatečeno stanje (novi proces): očekivano isto, dobiveno isto"
else
	OUT="$OUT
FAIL  licencna opcija i poruka izoliranog WordPressa vraćene na zatečeno stanje (novi proces): očekivano isto, dobiveno drugačije"
	CODE=1
fi
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then OUT="$OUT
OK    debug.log bez upozorenja plugina: očekivano prazno, dobiveno prazno"; else OUT="$OUT
FAIL  debug.log bez upozorenja plugina: očekivano prazno, dobiveno $WARN"; fi
SHOP_AFTER="$(sbx_shop_digest)"
if [ -z "$SHOP_BEFORE" ]; then OUT="$OUT
INFO  baza trgovine nije čitljiva (MYSQL_HOME Site shella): usporedba trgovine preskočena (test je ionako ne otvara)"
elif [ "$SHOP_BEFORE" = "$SHOP_AFTER" ]; then OUT="$OUT
OK    stvarna trgovina netaknuta (licenca, postavke, ključevi; samo čitanje): očekivano isto, dobiveno isto"; else OUT="$OUT
FAIL  stvarna trgovina netaknuta (licenca, postavke, ključevi; samo čitanje): očekivano $SHOP_BEFORE, dobiveno $SHOP_AFTER"; fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
