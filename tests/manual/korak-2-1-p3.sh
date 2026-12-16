#!/usr/bin/env bash
# Ručna provjera 2.1.0, faza P3 (dobavljači koje je izvršavao Hub, lokalno):
#
#  1  usporedba s originalnim Hubom (connect-hub a6c273c): privremena kopija, vlastiti MySQL samo na socketu,
#     Hub na 127.0.0.1, poslovi Hubovim workerom; lokalno isti V1 tijek kroz Hub_Client i Action Scheduler.
#     Obje strane dobivaju iste lokalne feedove s poslužitelja fixturea na 127.0.0.1 (adrese dobavljača
#     preusmjerene) i isti SFTP poslužitelj (asyncssh, 127.0.0.1): ASBIS, MICROLINE, MSAN (legacy .p12,
#     slike preko huba), ALSO (XML, SFTP stock/APOC/CNET, SCI), vlastiti dobavljač (CSV, JSON, XML s dva
#     izvora, SFTP). Za svakog: krivi podaci, povezivanje, provjera, katalog, brendovi, postavke, poslovi,
#     products, changes, items, ponovno povezivanje istim podacima. Odgovori i redoslijed poslova moraju
#     biti jednaki (maskirana su samo vremena i host), kao i pozivi prema dobavljačima (popis zahtjeva).
#  2  lokalno: ALSO s drugim ključem SFTP poslužitelja ne šalje prijavu; vlastiti SFTP pamti ključ i odbija
#     promijenjeni; pauza zaustavlja posao; datoteke dobavljača brišu se s vezom.
#
# Bez mreže osim 127.0.0.1. Lokalni dio radi u izoliranom WordPressu (tests/lib/wp-sandbox.sh: vlastiti MySQL
# na socketu, u istoj instanci i baza kopije Huba), na zasebnim tablicama (wp_cbctest_cbc_hub_*), uz testnu
# licencu. Baza, licenca, opcije, ključevi, poslovi i proizvodi trgovine se nikad ne otvaraju; na kraju se
# trgovina samo čitanjem (MySQL SELECT) uspoređuje sa stanjem na početku.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-2-1-p3.sh [--also MAPA]
#
# MAPA: kopije stvarnih ALSO datoteka (catalog.xml, stock.txt, apoc-*.txt, cnet-*-en.txt[.zip]); bez nje mali
# katalog iz tests/fixtures. SFTP dio traži Python s asyncssh (CBC_SFTP_PYTHON, zadano cbc-release/test-env);
# bez njega test pada (pravilo 10: nedostupno okruženje je FAIL).

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
HUB_REPO="${CBC_HUB_PATH:-/Users/Robert/Local Sites/connect-hub}"
HUB_COMMIT=a6c273c
MYSQL_BIN="${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}"
P3="$PLUGIN/tests/manual/p3"
ALSO_DIR=""
[ "${1:-}" = "--also" ] && ALSO_DIR="${2:-}"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

STARTED=$(date +%s)
# Own processes (mysqld, php -S, SFTP) and the temp folder only through the shared sandbox (tests/lib/sandbox.sh);
# WordPress is an isolated copy (wp-sandbox.sh) that reaches only 127.0.0.1 (the fixture server, the hub copy).
# CBC_P3_KEEP=1 keeps the stopped folder (CBC_SBX_KEEP).
[ -n "${CBC_P3_KEEP:-}" ] && export CBC_SBX_KEEP=1
export MYSQL_BIN
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-2-1-p3
export SBX_WP_ACCESSIBLE=127.0.0.1
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
TMP="$SBX"

OUT=""
line() { if [ "$2" = "$3" ]; then OUT="$OUT
OK    $1: očekivano $2, dobiveno $3"; else OUT="$OUT
FAIL  $1: očekivano $2, dobiveno $3"; fi; }
free_port() { php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];'; }

# Fixtures (copies only), a legacy .p12 for MSAN, the sFTP server and the fixture server.
php "$P3/prepare.php" "$PLUGIN/tests/fixtures" "$TMP/fix" "$ALSO_DIR" >/dev/null || { echo "FAIL  priprema fixturea"; exit 1; }
PIN="P3-$(php -r 'echo bin2hex(random_bytes(4));')"
(
	cd "$TMP" &&
	openssl req -x509 -newkey rsa:2048 -nodes -keyout key.pem -out cert.pem -days 30 -subj "/CN=cbc-p3-msan" >/dev/null 2>&1 &&
	openssl pkcs12 -export -legacy -in cert.pem -inkey key.pem -out msan.p12 -passout "pass:$PIN" >/dev/null 2>&1
) || { echo "FAIL  testni certifikat"; exit 1; }

SFTP_PORT=0
SFTP_LINE=""
PY="${CBC_SFTP_PYTHON:-/Users/Robert/Local Sites/cbc-release/test-env/python/bin/python3}"
if "$PY" -c 'import asyncssh' 2>/dev/null; then
	SFTP_KEY=$("$PY" -W ignore "$P3/sftp.py" key "$TMP/sftp_host")
	SFTP_PORT=$(free_port)
	"$PY" -W ignore "$P3/sftp.py" serve "$SFTP_PORT" "$TMP/sftp_host" "$TMP/fix/sftp" "$TMP/sftp.log" 2>"$TMP/sftp.err" &
	sbx_track $! sftp-server "$TMP/sftp_host"
	for _ in $(seq 1 50); do [ -f "$TMP/sftp.log.ready" ] && break; sleep 0.2; done
	[ -f "$TMP/sftp.log.ready" ] || { echo "FAIL  SFTP poslužitelj se nije pokrenuo"; exit 1; }
	SFTP_LINE="127.0.0.1:$SFTP_PORT $SFTP_KEY"
fi

FIX=$(free_port)
CBC_P3_FIX="$TMP/fix" php -S "127.0.0.1:$FIX" "$P3/fixtures.php" >"$TMP/fix-server.log" 2>&1 &
sbx_track $! fixture-server "127.0.0.1:$FIX"
for _ in $(seq 1 30); do curl -s "http://127.0.0.1:$FIX/feeds/northwind.csv" >/dev/null && break; sleep 0.2; done

php -r 'require $argv[1]; echo json_encode( cbc_p3_inputs( array( "fix" => (int) $argv[2], "sftp" => (int) $argv[3], "p12" => base64_encode( file_get_contents( $argv[4] ) ), "pin" => $argv[5] ) ) );' "$P3/inputs.php" "$FIX" "$SFTP_PORT" "$TMP/msan.p12" "$PIN" > "$TMP/inputs.json"

# 1. The original hub on a throwaway copy: supplier addresses to the fixture server, ALSO sFTP to the test server.
OUT="== 1. Usporedba s originalnim Hubom ($HUB_COMMIT)"
[ "$SFTP_PORT" = "0" ] && OUT="$OUT
FAIL  SFTP (ALSO stock/APOC/CNET, vlastiti SFTP): nema Pythona s asyncssh (CBC_SFTP_PYTHON)"
[ -z "$ALSO_DIR" ] && OUT="$OUT
INFO  ALSO bez --also MAPA: mali katalog iz tests/fixtures, sintetički stock.txt, bez APOC i CNET"
mkdir -p "$TMP/hub"
git -C "$HUB_REPO" archive "$HUB_COMMIT" | tar -x -C "$TMP/hub"
mkdir -p "$TMP/hub/storage/logs"
php -r '
	$net = $argv[1] . "/src/Net.php";
	$s   = file_get_contents( $net );
	$s   = preg_replace( "~(public static function (?:get|download)\( string \\\$url[^{]*\{)~", "\$1\n\t\t\$url = (string) preg_replace( \"#^https://#\", \"http://127.0.0.1:" . $argv[2] . "/\", \$url );", $s, -1, $n );
	file_put_contents( $net, $s );
	$also = $argv[1] . "/src/Suppliers/Also.php";
	$a    = str_replace( array( "SFTP_HOST = '"'"'paco.also.com'"'"'", "SFTP_PORT = 22;" ), array( "SFTP_HOST = '"'"'127.0.0.1'"'"'", "SFTP_PORT = " . max( 1, (int) $argv[3] ) . ";" ), file_get_contents( $also ), $m );
	file_put_contents( $also, $a );
	exit( 2 === $n && 2 === $m ? 0 : 1 );
' "$TMP/hub" "$FIX" "$SFTP_PORT" || { echo "FAIL  preusmjeravanje u kopiji Huba"; exit 1; }
sbx_mysql -e "CREATE DATABASE cbc_hub CHARACTER SET utf8mb4" || { echo "FAIL  baza za Hub nije stvorena"; exit 1; }
DSN="mysql:unix_socket=$SBX_MYSQL_SOCK;dbname=cbc_hub;charset=utf8mb4"
KEY=$(php -r 'echo base64_encode(random_bytes(32));')
cat > "$TMP/hub/config.php" <<CFG
<?php
return array('env'=>'local','db'=>array('dsn'=>'$DSN','user'=>'root','pass'=>''),'storage'=>'$TMP/hub/storage','secret_key'=>'$KEY','license_url'=>'https://license.invalid','license_public_key'=>'','openssl'=>'$(command -v openssl)','export'=>false);
CFG
(cd "$TMP" && php hub/bin/migrate.php >/dev/null) || { echo "FAIL  migracije Huba"; exit 1; }
PORT=$(free_port)
php -S "127.0.0.1:$PORT" -t "$TMP/hub/public" "$TMP/hub/public/index.php" >"$TMP/server.log" 2>&1 &
sbx_track $! hub-server "127.0.0.1:$PORT"
for _ in $(seq 1 30); do curl -s "http://127.0.0.1:$PORT/v1/health" >/dev/null && break; sleep 0.2; done

: > "$TMP/fix/calls.log"
php -d error_reporting=-1 -d memory_limit=512M "$P3/hub-side.php" "$TMP/hub" "$PORT" "$TMP/hub.json" "$TMP/inputs.json" 2>"$TMP/hub-side.err" || OUT="$OUT
FAIL  Hub scenarij: $(head -c 600 "$TMP/hub-side.err")"
mv "$TMP/fix/calls.log" "$TMP/calls-hub.log"
: > "$TMP/fix/calls.log"
sbx_wp eval-file "$P3/local-side.php" "$TMP/local.json" "$TMP/inputs.json" "$FIX" "$SFTP_LINE" "$TMP/private" "$TMP/hub.json.settings.json" >"$TMP/local-side.out" 2>&1 || OUT="$OUT
FAIL  lokalni scenarij: $(head -c 800 "$TMP/local-side.out")"
mv "$TMP/fix/calls.log" "$TMP/calls-local.log"
OUT="$OUT
$(php "$P3/compare.php" "$TMP/hub.json" "$TMP/local.json")"
OUT="$OUT
$(php "$P3/calls.php" "$TMP/calls-hub.log" "$TMP/calls-local.log" "$TMP/local.json")"

# 2. Local checks.
OUT="$OUT
== 2. Lokalno: ključ SFTP poslužitelja, pauza, datoteke"
CHECKS="$(sbx_wp eval-file "$P3/local-checks.php" "$TMP/inputs.json" "$FIX" "$SFTP_LINE" "$TMP/private-checks" "$TMP/fix" "$TMP/sftp.log" 2>&1)" || CHECKS="$CHECKS
FAIL  lokalne provjere završile s greškom"
OUT="$OUT
$CHECKS"

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
line 'debug.log bez upozorenja plugina' '' "$WARN"
SHOP_AFTER="$(sbx_shop_digest)"
if [ -n "$SHOP_BEFORE" ]; then
	line 'trgovina netaknuta (licenca, postavke, ključevi, bez testnih tablica; samo čitanje)' "$SHOP_BEFORE" "$SHOP_AFTER"
else
	OUT="$OUT
INFO  baza trgovine nije čitljiva (MYSQL_HOME Site shella): usporedba trgovine preskočena (test je ionako ne otvara)"
fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT"
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
