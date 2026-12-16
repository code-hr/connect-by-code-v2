#!/usr/bin/env bash
# Ručna provjera 2.1.0, faza P2 (lokalni katalog, pohrana i promjene od zadnjeg čitanja umjesto Huba):
#
#  1  usporedba s originalnim Hubom (connect-hub a6c273c): privremena kopija, vlastiti MySQL samo na socketu,
#     Hub na 127.0.0.1; isti sintetički katalog i isti pozivi (catalog, brands, settings, products, skus,
#     changes, held, intake, items, schedule, pause, delete, site, keep) Hubu i lokalnom Hubu u trgovini;
#     odgovori moraju biti jednaki (maskirana su samo vremena i host);
#  2  lokalno: ponovni upis istog kataloga ne daje promjene; drugi pisac istog kataloga čeka (Retry_Later),
#     preuzima tek kad prvi proces nestane; prekinuti upis drži as_of na svom početku; događaji idu u V1 log
#     (Log::pull) i nastavljaju od zadnjeg id-a starog Huba; 20 000 proizvoda u memoriji ispod granice;
#     brisanje dobavljača briše sve njegove retke.
#
# Lokalni dio radi u izoliranom WordPressu (tests/lib/wp-sandbox.sh: vlastiti MySQL na socketu, u istoj
# instanci i baza kopije Huba), na zasebnim tablicama (wp_cbctest_cbc_hub_*), uz testnu licencu (lažirani
# HTTP). Baza, licenca, opcije, poslovi i proizvodi trgovine se nikad ne otvaraju; na kraju se trgovina samo
# čitanjem (MySQL SELECT) uspoređuje sa stanjem na početku. Bez mreže osim 127.0.0.1.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-2-1-p2.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
HUB_REPO="${CBC_HUB_PATH:-/Users/Robert/Local Sites/connect-hub}"
HUB_COMMIT=a6c273c
MYSQL_BIN="${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}"
P2="$PLUGIN/tests/manual/p2"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

STARTED=$(date +%s)
# Own processes (mysqld, php -S) and the temp folder only through the shared sandbox (tests/lib/sandbox.sh); WordPress
# is an isolated copy (wp-sandbox.sh), its MySQL also holds the hub copy's database.
export MYSQL_BIN
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-2-1-p2
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
TMP="$SBX"

OUT=""
line() { if [ "$2" = "$3" ]; then OUT="$OUT
OK    $1: očekivano $2, dobiveno $3"; else OUT="$OUT
FAIL  $1: očekivano $2, dobiveno $3"; fi; }

# 1. The original hub on a throwaway copy, its own MySQL on a socket, the API on 127.0.0.1.
OUT="== 1. Usporedba s originalnim Hubom ($HUB_COMMIT)"
mkdir -p "$TMP/hub"
git -C "$HUB_REPO" archive "$HUB_COMMIT" | tar -x -C "$TMP/hub"
mkdir -p "$TMP/hub/storage/logs"
sbx_mysql -e "CREATE DATABASE cbc_hub CHARACTER SET utf8mb4" || { echo "FAIL  baza za Hub nije stvorena"; exit 1; }
DSN="mysql:unix_socket=$SBX_MYSQL_SOCK;dbname=cbc_hub;charset=utf8mb4"
KEY=$(php -r 'echo base64_encode(random_bytes(32));')
cat > "$TMP/hub/config.php" <<CFG
<?php
return array('env'=>'local','db'=>array('dsn'=>'$DSN','user'=>'root','pass'=>''),'storage'=>'$TMP/hub/storage','secret_key'=>'$KEY','license_url'=>'https://license.invalid','license_public_key'=>'','openssl'=>'openssl','export'=>false);
CFG
(cd "$TMP" && php hub/bin/migrate.php >/dev/null) || { echo "FAIL  migracije Huba"; exit 1; }
PORT=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
php -S "127.0.0.1:$PORT" -t "$TMP/hub/public" "$TMP/hub/public/index.php" >"$TMP/server.log" 2>&1 &
sbx_track $! hub-server "127.0.0.1:$PORT"
for _ in $(seq 1 30); do curl -s "http://127.0.0.1:$PORT/v1/health" >/dev/null && break; sleep 0.2; done

php -d error_reporting=-1 "$P2/hub-side.php" "$TMP/hub" "$PORT" "$TMP/hub.json" 2>"$TMP/hub-side.err" || OUT="$OUT
FAIL  Hub scenarij: $(head -c 400 "$TMP/hub-side.err")"
sbx_wp eval-file "$P2/local-side.php" "$TMP/local.json" >"$TMP/local-side.out" 2>&1 || OUT="$OUT
FAIL  lokalni scenarij: $(head -c 600 "$TMP/local-side.out")"
OUT="$OUT
$(php "$P2/compare.php" "$TMP/hub.json" "$TMP/local.json")"

# 2. Local checks.
OUT="$OUT
== 2. Lokalno: idempotentnost, zaključavanje, prekid, događaji, memorija, brisanje"
CHECKS="$(sbx_wp eval-file "$P2/local-checks.php" 2>&1)" || CHECKS="$CHECKS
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
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
