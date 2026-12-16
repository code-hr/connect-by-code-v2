#!/usr/bin/env bash
# R18 infrastructure: the central trigger with its keys in the license system, end to end on the LOCAL copy
# of connect.code.hr (http://localhost:10044, never production) and an isolated V2 shop (wp-sandbox.sh,
# served on 127.0.0.1 under a public-looking name the trigger's test map pins). No supplier, no real shop.
#
# On the site only this run's license (cbc-test-r18@example.invalid, a fresh key), its trigger rows and log
# entries are written; the trigger key set is copied first and put back exactly (checked in the database),
# also when the run fails or is stopped. Trigger keys are made for this run only, the secret in the run's
# private folder (0600), never on the site.
#
#   1. before any key: the license answer is exactly as before, the shop's wake point is off
#   2. key w1 added: the shop trusts it after its check; nobody is woken until w1 signs
#   3. w1 signs: report, domain proof, wake of a due job (once); signatures v1/v2 unchanged
#   4. tampered, foreign, stale and replayed sets refused; clone host; TTL; site away
#   5. rotation w1 → w2, revocation of w1 through the report answer, a wrong key file refused
#   6. kill switch: every shop off, local jobs still run by the shop's own runner; back on
#   7. monitoring, stored columns, the site's copy of the trigger equals central/src, load
#   8. removing the license removes the keys
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
SITE_URL="http://localhost:10044"
SITE_ROOT="/Users/Robert/Local Sites/connect-by-code/app/public"
SITE_THEME="${CBC_SITE_THEME:-$SITE_ROOT/wp-content/themes/connect-by-code}" # Another copy of the theme (the release to test).
SITE_RUN="$HOME/Library/Application Support/Local/run/XNiJHtfaJ/conf"
SITE_PHP="$HOME/Library/Application Support/Local/lightning-services/php-8.5.3+1/bin/darwin-arm64/bin"
SITE_PUBLIC_KEY="qDwVXKOjGzYqO3nltMOqiORo2nW7SHBXGuXvi2VapTA="
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
curl -s -m 5 -o /dev/null "$SITE_URL/wp-json/cbc/v1/plugin" || { echo "FAIL  lokalna kopija stranice ($SITE_URL) ne odgovara: pokreni je u Localu"; exit 1; }
PHPBIN="$(command -v php)"

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-r18-trigger
umask 077

site_wp() { ( export MYSQL_HOME="$SITE_RUN/mysql" PHPRC="$SITE_RUN/php" PATH="$SITE_PHP:$PATH"; cd "$SITE_ROOT" && wp "$@" ); }

OK=0
FAIL=0
tally() {
	echo "$1" | grep -v '^SUMMARY \|^KEY '
	OK=$((OK + $(echo "$1" | grep -c '^OK')))
	FAIL=$((FAIL + $(echo "$1" | grep -c '^FAIL')))
	echo "$1" | grep -q '^SUMMARY' || { echo "FAIL  korak nije završio: $(echo "$1" | tail -n 3 | cut -c1-400)"; FAIL=$((FAIL + 1)); }
}
site() { tally "$(site_wp eval-file "$DIR/r18/site.php" "$@" 2>&1)"; }
shop() { tally "$(sbx_wp eval-file "$DIR/r18/shop.php" "$@" 2>&1)"; }
port() { "$PHPBIN" -r '$s = stream_socket_server( "tcp://127.0.0.1:0" ); echo explode( ":", stream_socket_get_name( $s, false ) )[1];'; }

export R18_DIR="$SBX" R18_HOST=r18.cbc-sandbox.hr R18_PLUGIN="$PLUGIN"
# The site is restored even when the run fails or is stopped.
site_restore() { [ -f "$SBX/site-backup.json" ] && tally "$(site_wp eval-file "$DIR/r18/site.php" cleanup 2>&1)"; }
sbx_on_exit_hook site_restore

sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
PS=$(port); PDEAD=$(port)
export R18_SHOP_PORT=$PS
sbx_wp_home "http://$R18_HOST" || { echo "FAIL  adresa izoliranog WordPressa"; exit 1; }
mkdir -p "$SBX_WP/wp-content/mu-plugins"
cat > "$SBX_WP/wp-content/mu-plugins/r18.php" <<PHP
<?php
// korak-r18-trigger only: the license site is the local copy (an option points it at a dead port for an
// outage), its development public key, and a test job of the plugin's group that counts its runs.
define( 'CBC_LICENSE_URL', get_option( 'r18_site' ) ?: '$SITE_URL' );
define( 'CBC_LICENSE_PUBLIC_KEY', '$SITE_PUBLIC_KEY' );
add_action( 'r18_job', static function (): void { update_option( 'r18_runs', (int) get_option( 'r18_runs', 0 ) + 1, false ); } );
PHP
( cd "$SBX" && PHP_CLI_SERVER_WORKERS=4 exec "$PHPBIN" -d memory_limit=256M -S "127.0.0.1:$PS" -t "$SBX_WP" >"$SBX/shop-server.log" 2>&1 ) &
sbx_track $! shop-server "127.0.0.1:$PS"
for _ in $(seq 1 50); do "$PHPBIN" -r "exit( @fsockopen( '127.0.0.1', $PS ) ? 0 : 1 );" && break; sleep 0.1; done

# Trigger keys of this run: w1, w2 (public halves for the site, secrets here only).
"$PHPBIN" -r '
foreach ( array( "w1", "w2" ) as $kid ) {
	$p = sodium_crypto_sign_keypair();
	file_put_contents( getenv( "R18_DIR" ) . "/$kid.pub", base64_encode( sodium_crypto_sign_publickey( $p ) ) );
	file_put_contents( getenv( "R18_DIR" ) . "/$kid.key", base64_encode( sodium_crypto_sign_secretkey( $p ) ) );
}'
chmod 600 "$SBX"/w1.key "$SBX"/w2.key

echo "== 1. Prije ključeva okidača"
OUT="$(site_wp eval-file "$DIR/r18/site.php" setup 2>&1)"; tally "$OUT"
echo "$OUT" | sed -n 's/^KEY //p' > "$SBX/license.key"
[ -s "$SBX/license.key" ] || { echo "FAIL  testna licenca"; exit 1; }
shop connect
shop plain

echo "== 2. Ključ w1 dodan, još ne potpisuje"
site refuse add w1 "$SBX/w1.key" "tajni ključ umjesto javnog"
site keys add w1 "$SBX/w1.pub"
site refuse add w1 "$SBX/w2.pub" "ista oznaka"
shop refresh
shop keys w1 1
shop signatures
cp "$SBX/w1.key" "$SBX/w-signing.key"
site signer none "w1 je tek spreman"
shop beat 1 "registracija"
site tick key

echo "== 3. w1 potpisuje: potvrda domene i buđenje"
site keys sign w1
site signer w1
shop refresh
shop keys w1 2
site aged; shop beat 1 "nakon potpisivanja"
site row state verify "nova instalacija čeka potvrdu domene"
site tick woken
site row state active "domena potvrđena (verify, HMAC licence)"
shop job schedule
site aged; shop beat 1 "posao dospio"
site due
site tick woken
for _ in $(seq 1 30); do [ "$(sbx_wp option get r18_runs 2>/dev/null)" = "1" ] && break; sleep 0.5; done
shop job count 1 "okidač ga je pokrenuo"
site row last_code 202 "zadnje buđenje prihvaćeno (202)"

echo "== 4. Zaštita skupa ključeva"
shop forged
shop stale 1
shop host
shop ttl
sbx_wp option update r18_site "http://localhost:$PDEAD" >/dev/null
shop outage "$PDEAD"

echo "== 5. Rotacija i opoziv bez nadogradnje plugina"
site keys add w2 "$SBX/w2.pub"
site aged; shop beat 1 "nosi novi skup"
shop keys w1,w2 3 "u odgovoru prijave"
site keys sign w2
cp "$SBX/w2.key" "$SBX/w-signing.key"
site signer w2 "nakon rotacije"
site aged; shop beat 1
shop keys w1,w2 4 "w1 se povlači, vrijedi još 24 h"
shop wake w2 "$SBX/w2.key" 202 "novi ključ"
shop wake w1 "$SBX/w1.key" 202 "stari ključ dok se povlači"
site refuse revoke w1 krivo "pogrešna potvrda"
site keys revoke w1 w1
site aged; shop beat 1 "opoziv stiže prijavom"
shop keys w2 5
shop wake w1 "$SBX/w1.key" 403 "opozvan"
shop wake w2 "$SBX/w2.key" 202
shop stale 1
chmod 644 "$SBX/w-signing.key"
site signer none "datoteka tajnog ključa čitljiva drugima"
chmod 600 "$SBX/w-signing.key"
R18_KEY_FILE="$SITE_THEME/../../../wp-config.php" site signer none "datoteka u web direktoriju"
site refuse add w1 "$SBX/w1.pub" "opozvana oznaka se ne koristi ponovno"

echo "== 6. Prekidač: buđenje isključeno, lokalni poslovi rade"
site keys off
site tick key
site aged; shop beat 1 "zadnja prijava nosi prazan skup"
shop keys - 6 "isključeno"
shop beat 0 "bez ključeva nema prijave"
shop wake w2 "$SBX/w2.key" 503
shop job schedule
shop job run 1 "vlastiti Action Scheduler webshopa, bez okidača"
site keys on
shop refresh
shop keys w2 7 "ponovno uključeno"

echo "== 7. Nadzor, podaci i opterećenje"
shop refresh
site monitor 7
site stored
SAME=1
for f in Store Guard Signer Transport Trigger; do cmp -s "$PLUGIN/central/src/$f.php" "$SITE_THEME/inc/wake/$f.php" || SAME=0; done
if [ "$SAME" = 1 ]; then echo "OK    stranica koristi isti okidač kao testirana referenca (central/src, bajt po bajt)"; OK=$((OK + 1)); else echo "FAIL  inc/wake/ stranice razlikuje se od central/src"; FAIL=$((FAIL + 1)); fi
site load "${R18_LOAD:-1000}"
"$PHPBIN" -r '
$h = curl_init( "http://localhost:10044/wp-json/cbc/v1/wake/beat" ); $t = array();
for ( $i = 0; $i < 30; $i++ ) { curl_setopt_array( $h, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => "{}", CURLOPT_RETURNTRANSFER => true ) ); $s = microtime( true ); curl_exec( $h ); $t[] = ( microtime( true ) - $s ) * 1000; }
sort( $t ); printf( "INFO  ruta prijave na lokalnoj stranici (odbijeno tijelo, cijeli WordPress): p50 %d ms, p95 %d ms\n", $t[14], $t[28] );'

echo "== 8. Uklanjanje licence"
shop disconnect
site_restore

if grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' "$SBX/debug.log" 2>/dev/null | grep -q 'connect-by-code'; then
	echo "FAIL  debug.log: $(grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' "$SBX/debug.log" | grep 'connect-by-code' | tail -n 3)"; FAIL=$((FAIL + 1))
else
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
fi
SITE_LOG="$SITE_ROOT/wp-content/debug.log"
if [ -f "$SITE_LOG" ] && grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' "$SITE_LOG" | grep -E 'inc/wake|inc/license' | grep -q "$(date -u +%d-%b-%Y)"; then
	echo "FAIL  debug.log stranice: $(grep -E 'PHP (Fatal|Warning)' "$SITE_LOG" | grep -E 'inc/wake|inc/license' | tail -n 2)"; FAIL=$((FAIL + 1))
else
	echo "OK    debug.log stranice bez upozorenja okidača i licence"; OK=$((OK + 1))
fi
if [ "$(sbx_shop_digest)" = "$SHOP_BEFORE" ]; then echo "OK    stvarna trgovina nepromijenjena"; OK=$((OK + 1)); else echo "FAIL  stvarna trgovina se promijenila"; FAIL=$((FAIL + 1)); fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
