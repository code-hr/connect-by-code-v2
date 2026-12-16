#!/usr/bin/env bash
# R16: V1 → 2.1.0 on copies only. The V1 store's own database export (b2b-webshop app/sql/local.sql) and a
# read-only dump of the old hub's database (connect-dev socket, catalog rows left out) go into one
# throwaway MySQL (sandbox.sh); a copy of the hub's code answers on 127.0.0.1 (php -S); WordPress runs
# this plugin against the store copy with the store's own salts, so V1's token and secrets decrypt.
# Supplier APIs are served from the saved R15 copies, and only in the first-sync phase; any supplier
# request before that is logged and refused. Nothing here writes to the store, the hub or their files.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
V1_SITE="${R16_V1_SITE:-/Users/Robert/Local Sites/b2b-webshop}"
V1_SQL="$V1_SITE/app/sql/local.sql"
V1_CONFIG="$V1_SITE/app/public/wp-config.php"
V1_PLUGIN="$V1_SITE/app/public/wp-content/plugins/connect-by-code"
HUB_SRC="${R16_HUB:-/Users/Robert/Local Sites/connect-hub}"
HUB_SOCK="${R16_HUB_SOCK:-$HOME/Library/Application Support/Local/run/DldaEWZTZ/mysql/mysqld.sock}"
FEEDS="${R16_FEEDS:-/Users/Robert/Local Sites/cbc-release/test-data/r15/feeds}"
MYSQL_DIR="${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}"
PHP_BIN="$(command -v php)"
for f in "$V1_SQL" "$V1_CONFIG" "$V1_PLUGIN/connect-by-code.php" "$HUB_SRC/public/index.php" "$HUB_SRC/config.php"; do
	[ -f "$f" ] || { echo "FAIL  nema $f"; exit 1; }
done
[ -S "$HUB_SOCK" ] || { echo "FAIL  baza starog poslužitelja nije pokrenuta (connect-dev)"; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
sbx_init korak-r16
umask 077
# CBC_PHP_NO_SODIUM: WordPress (this plugin, WP-CLI) on a PHP built without the sodium extension
# (cbc-release/test-env/php-nosodium); the old hub and the test's keys stay on PHP_BIN.
if [ -n "${CBC_PHP_NO_SODIUM:-}" ]; then
	bash "$PLUGIN/tests/lib/php-bin.sh" "$SBX/nosodium" "$CBC_PHP_NO_SODIUM" >/dev/null || { echo "FAIL  PHP bez sodiuma ($CBC_PHP_NO_SODIUM)"; exit 1; }
	export PATH="$SBX/nosodium:$PATH"
	[ "$(php -r 'echo extension_loaded( "sodium" ) || function_exists( "sodium_crypto_secretbox" ) ? "ima" : "nema";')" = nema ] || { echo "FAIL  PHP za WordPress ima sodium"; exit 1; }
	echo "INFO  WordPress i plugin na PHP-u bez ekstenzije sodium: $(php -r 'echo PHP_VERSION;'); stari poslužitelj na $("$PHP_BIN" -r 'echo PHP_VERSION;')"
fi
sbx_mysql_start 256M || { echo "FAIL  MySQL sandbox"; exit 1; }

echo "== Kopije (samo čitanje izvora)"
sbx_mysql -e "CREATE DATABASE wp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE cbc_hub CHARACTER SET utf8mb4" || exit 1
sbx_mysql wp < "$V1_SQL" || { echo "FAIL  uvoz kopije V1 trgovine"; exit 1; }
# The hub: a consistent read (single transaction, no locks); catalog rows only as structure.
"$MYSQL_DIR/mysqldump" --no-defaults -S "$HUB_SOCK" -uroot -proot --single-transaction --skip-lock-tables --no-tablespaces --ignore-table=cbc_hub.catalog_products cbc_hub >"$SBX/hub.sql" 2>"$SBX/dump.err" \
	&& "$MYSQL_DIR/mysqldump" --no-defaults -S "$HUB_SOCK" -uroot -proot --single-transaction --skip-lock-tables --no-tablespaces --no-data cbc_hub catalog_products >>"$SBX/hub.sql" 2>>"$SBX/dump.err" \
	|| { echo "FAIL  kopija baze starog poslužitelja: $(grep -v Warning "$SBX/dump.err" | head -c 300)"; exit 1; }
sbx_mysql cbc_hub < "$SBX/hub.sql" && rm -f "$SBX/hub.sql" || { echo "FAIL  uvoz kopije starog poslužitelja"; exit 1; }
# In the copy only: three connections work on the hub (the move must pause them), two stay paused by the shop.
sbx_mysql cbc_hub -e "UPDATE connections SET paused = 0 WHERE site_id = 8 AND supplier IN ('asbis','microline','also')" || exit 1
echo "OK    kopija V1 trgovine i starog poslužitelja u izoliranoj bazi"

mkdir -p "$SBX/hub" "$SBX/feeds"
rsync -a --exclude /config.php --exclude '/storage/*' --exclude /tests --exclude /.git "$HUB_SRC/" "$SBX/hub/" || exit 1
mkdir -p "$SBX/hub/storage"
for s in asbis microline msan also muk; do cp -R "$FEEDS/$s" "$SBX/feeds/"; done
for f in ProductList PriceAvail; do ( cd "$SBX/feeds/asbis" && zip -q -j "$f.xml.zip" "$f.xml" ); done
PORT=$(( 20000 + RANDOM % 20000 ))

hub_config() { # $1: export true|false. The real secret key only in this private copy (decrypts the hub's credentials).
	"$PHP_BIN" -r '
		$c = include $argv[1];
		$c["db"] = array( "dsn" => "mysql:unix_socket=" . $argv[3] . ";dbname=cbc_hub;charset=utf8mb4", "user" => "root", "pass" => "" );
		$c["storage"] = $argv[4];
		$c["license_url"] = "http://127.0.0.1:9";
		$c["export"] = "true" === $argv[5];
		file_put_contents( $argv[2], "<?php\nreturn " . var_export( $c, true ) . ";\n" );
	' "$HUB_SRC/config.php" "$SBX/hub/config.php" "$SBX_MYSQL_SOCK" "$SBX/hub/storage" "$1"
}
hub_config false
# The hub's own migrations on the copy (030: which connection a worker works on, for 'busy' in the export).
( cd "$SBX/hub" && "$PHP_BIN" bin/migrate.php ) >"$SBX/hub-migrate.log" 2>&1 || { echo "FAIL  migracije kopije starog poslužitelja: $(tail -c 300 "$SBX/hub-migrate.log")"; exit 1; }
"$PHP_BIN" -d opcache.enable=0 -d opcache.enable_cli=0 -S "127.0.0.1:$PORT" -t "$SBX/hub/public" "$SBX/hub/public/index.php" >"$SBX/hub.log" 2>&1 &
sbx_track $! hub "$SBX/hub/public"
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/v1/health" && break; sleep 0.2; done

echo "== WordPress na kopiji V1 trgovine"
SHOP="$(cd "$PLUGIN/../../.." && pwd)"
WPD="$SBX/wp"
mkdir -p "$WPD/wp-content/plugins" "$WPD/wp-content/mu-plugins" "$WPD/wp-content/uploads"
cp -R "$SHOP/wp-admin" "$SHOP/wp-includes" "$WPD/" && find "$SHOP" -maxdepth 1 -name '*.php' ! -name 'wp-config.php' -exec cp {} "$WPD/" \;
ln -s "$SHOP/wp-content/plugins/woocommerce" "$WPD/wp-content/plugins/woocommerce"
ln -s "$PLUGIN" "$WPD/wp-content/plugins/connect-by-code"
ln -s "$DIR/r16/mu.php" "$WPD/wp-content/mu-plugins/cbc-r16.php"
[ -d "$V1_SITE/app/public/wp-content/uploads" ] && cp -R "$V1_SITE/app/public/wp-content/uploads/." "$WPD/wp-content/uploads/" 2>/dev/null
PUB=$("$PHP_BIN" -r '$p = sodium_crypto_sign_keypair(); file_put_contents( $argv[1], base64_encode( sodium_crypto_sign_secretkey( $p ) ) ); echo sodium_bin2base64( sodium_crypto_sign_publickey( $p ), SODIUM_BASE64_VARIANT_ORIGINAL );' "$SBX/license.key")
{
	echo "<?php"
	echo "define( 'DB_NAME', 'wp' ); define( 'DB_USER', 'root' ); define( 'DB_PASSWORD', '' ); define( 'DB_HOST', 'localhost:$SBX_MYSQL_SOCK' );"
	echo "define( 'DB_CHARSET', 'utf8mb4' ); define( 'DB_COLLATE', '' );"
	grep -E "^define\( *'(AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(KEY|SALT)'" "$V1_CONFIG"
	cat <<PHP
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '127.0.0.1' );
define( 'CBC_HUB_URL', 'http://127.0.0.1:$PORT' );
define( 'CBC_LICENSE_URL', 'https://lic.cbc-r16.invalid' );
define( 'CBC_LICENSE_PUBLIC_KEY', '$PUB' );
define( 'R16_DIR', '$SBX' );
define( 'R16_HUB_PORT', $PORT );
define( 'WP_DEBUG', true ); define( 'WP_DEBUG_LOG', '$SBX/debug.log' ); define( 'WP_DEBUG_DISPLAY', false );
\$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
PHP
} >"$WPD/wp-config.php"

OK=0; FAIL=0
run() { # PHASE [wp flags...]
	local phase="$1"; shift
	local out; out="$(cd "$SBX" && wp --path="$WPD" "$@" eval-file "$DIR/r16/v1.php" "$phase" 2>&1)"
	echo "$out" | grep -E '^(OK|FAIL|INFO)'
	OK=$((OK + $(echo "$out" | grep -c '^OK'))); FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || case "$phase" in crash-*) ;; *) echo "FAIL  faza $phase nije završila: $(echo "$out" | grep -E 'Error|Fatal' | head -n 2 | cut -c1-400)"; FAIL=$((FAIL + 1));; esac
}

echo "== 0. V1 prije nadogradnje"
run seed --skip-plugins=connect-by-code
echo "== 1. Prvo učitavanje 2.1.0"
run first-load
echo "== 2. Stari poslužitelj još ne izdaje izvoz"
run export-off
hub_config true
echo "== 3. Dry-run"
run reference
run dry
echo "== 4. Istodobno pokretanje"
( cd "$SBX" && wp --path="$WPD" eval-file "$DIR/r16/v1.php" lock >/dev/null 2>&1 ) &
LOCKER=$!
sbx_track "$LOCKER" locker "$DIR/r16/v1.php"
for _ in $(seq 1 100); do [ -f "$SBX/locked" ] && break; sleep 0.2; done
run busy
wait "$LOCKER" 2>/dev/null
echo "== 5. Prekid i nastavak"
run crash-pause
run after-crash-pause
run transit-orders
sbx_mysql --delimiter='//' wp -e "CREATE TRIGGER r16_fail BEFORE INSERT ON wp_cbc_hub_connections FOR EACH ROW BEGIN IF NEW.supplier = 'asbis' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'r16'; END IF; END//"
run fail-import
sbx_mysql wp -e "DROP TRIGGER r16_fail"
run after-crash-import
run resume
echo "== 6. Potvrda da je stari poslužitelj stvarno stao"
run settle-wait
run settle-change
run settle-busy
run settle-done
echo "== 7. Nakon prijenosa"
run done
run again
echo "== 8. Prva sinkronizacija nakon prijelaza"
run sync
echo "== 9. Povratak na V1"
run undo-wait
run undo
rm "$WPD/wp-content/plugins/connect-by-code" && ln -s "$V1_PLUGIN" "$WPD/wp-content/plugins/connect-by-code"
run v1-again
rm "$WPD/wp-content/plugins/connect-by-code" && ln -s "$PLUGIN" "$WPD/wp-content/plugins/connect-by-code"
echo "== 10. Rezervno: Preskoči prijenos (stari poslužitelj ugašen)"
run pass

REQ="$(grep -c '"kind":"supplier' "$SBX/requests.log" 2>/dev/null || echo 0)"
BLOCKED="$(grep -c '"kind":"\(supplier\|photo\)-blocked"' "$SBX/requests.log" 2>/dev/null || true)"
if [ "${BLOCKED:-0}" -eq 0 ]; then echo "OK    nijedan pokušaj zahtjeva dobavljaču tijekom prijelaza (prije faze 8)"; OK=$((OK + 1)); else echo "FAIL  zahtjevi dobavljaču tijekom prijelaza: $BLOCKED"; FAIL=$((FAIL + 1)); fi
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'plugins/connect-by-code/' | grep -v "$V1_PLUGIN" | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "INFO  zahtjeva dobavljačima (samo faza 8, iz kopija): $REQ"
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
