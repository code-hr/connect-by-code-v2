#!/usr/bin/env bash
# Techmall regression (2.1.2) in an isolated WordPress, without ALSO and without the old hub: ALSO from saved
# copies (XML, sFTP stock/CNET on a local asyncssh server, made-up SCI), ACF and YITH Brands of the shop
# symlinked into the sandbox, the old hub's export answered by the test (tests/manual/techmall/run.php).
# Phases: the V1 state, the upgrade, a hub that does not answer or sends an incomplete or invalid export,
# an interrupted move, the move, a paused supplier whose catalog is prepared, sFTP down, the first sync
# with removals held, their confirmation, a second sync without changes; 2.1.3: SCI 403 and the 2.1.2
# recovery, a check without its job, the regulator's wait, repeated clicks, pause and resume; 2.1.4: CNET
# files missing on sFTP, stale removal requests, pause within a step and a photo round, drafts without a
# photo, the photo recovery tool (CBC_RECOVERY_TOOL).
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
PY="${CBC_SFTP_PYTHON:-/Users/Robert/Local Sites/cbc-release/test-env/python/bin/python3}"
"$PY" -c 'import asyncssh' 2>/dev/null || { echo "FAIL  nema Pythona s asyncssh (CBC_SFTP_PYTHON)"; exit 1; }
export R15_FAKE_PHOTOS=1

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds" "$SBX/sftp"
cp "$R15_DATA/feeds/also/also-catalog.xml" "$SBX/feeds/"
SRC="$R15_DATA/final/also-sftp"
cp "$SRC/also-stock.txt" "$SBX/sftp/stock.txt"
cp "$SRC/also-apoc-en.txt" "$SBX/sftp/apoc-en.txt"
cp "$SRC/also-apoc-hr.txt" "$SBX/sftp/apoc-hr.txt"
for N in product text resource; do
	cp "$SRC/also-$N.txt" "$SBX/cnet-$N-en.txt"
	( cd "$SBX" && zip -q -j "$SBX/sftp/cnet-$N-en.txt.zip" "cnet-$N-en.txt" && rm "cnet-$N-en.txt" )
done

KEY=$("$PY" -W ignore "$PLUGIN/tests/manual/p3/sftp.py" key "$SBX/sftp_host")
PORT=$(( 20000 + RANDOM % 20000 ))
"$PY" -W ignore "$PLUGIN/tests/manual/p3/sftp.py" serve "$PORT" "$SBX/sftp_host" "$SBX/sftp" "$SBX/sftp.log" 2>"$SBX/sftp.err" &
sbx_track $! sftp-server "$SBX/sftp_host"
for _ in $(seq 1 50); do [ -f "$SBX/sftp.log.ready" ] && break; sleep 0.2; done
[ -f "$SBX/sftp.log.ready" ] || { echo "FAIL  SFTP poslužitelj se nije pokrenuo"; exit 1; }

define_key() { # ALSO's sFTP of the test (outside production only); a port nobody listens on = sFTP down.
	sed -i '' '/CBC_ALSO_SFTP/d' "$SBX_WP/wp-config.php"
	sed -i '' "s|^require_once ABSPATH . 'wp-settings.php';|define( 'CBC_ALSO_SFTP', '127.0.0.1:$1 $KEY' );\nrequire_once ABSPATH . 'wp-settings.php';|" "$SBX_WP/wp-config.php"
}
sed -i '' "s|^require_once ABSPATH . 'wp-settings.php';|define( 'CBC_HUB_URL', 'http://hub.cbc-techmall.invalid' );\nrequire_once ABSPATH . 'wp-settings.php';|" "$SBX_WP/wp-config.php"
define_key "$PORT"

SHOP_CONTENT="$(cd "$PLUGIN/../.." && pwd)"
for p in advanced-custom-fields yith-woocommerce-brands-add-on; do
	ln -s "$SHOP_CONTENT/plugins/$p" "$SBX_WP/wp-content/plugins/$p"
done
mkdir -p "$SBX_WP/wp-content/mu-plugins"
cp "$DIR/techmall/mu.php" "$SBX_WP/wp-content/mu-plugins/cbc-techmall.php"
sbx_wp plugin activate advanced-custom-fields yith-woocommerce-brands-add-on >"$SBX/plugins.log" 2>&1 \
	|| { echo "FAIL  ACF i YITH Brands nisu uključeni: $(tail -c 300 "$SBX/plugins.log")"; exit 1; }

OK=0; FAIL=0
run() {
	local out; out="$(cd "$SBX" && sbx_wp eval-file "$DIR/techmall/run.php" "$@" 2>&1)"
	echo "$out" | grep -E '^(OK|FAIL|INFO)'
	OK=$((OK + $(echo "$out" | grep -c '^OK'))); FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  $1 nije završio: $(echo "$out" | tail -n 3 | cut -c1-300) $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-400)"; FAIL=$((FAIL + 1)); }
}

for PHASE in prepare upgrade hub-off interrupt transfer again; do
	echo "== $PHASE"; run "$PHASE"
	[ "$PHASE" != prepare ] || [ "$FAIL" -eq 0 ] || { echo "UKUPNO ok=$OK fail=$FAIL (V1 stanje nije pripremljeno)"; exit 1; }
done
# sFTP down while paused (2.1.3: the paused supplier's catalog is prepared) and after the resume.
define_key $(( PORT + 1 ))
for PHASE in paused cnet-down; do echo "== $PHASE"; run "$PHASE"; done
define_key "$PORT"
for PHASE in first-sync accept second-sync r213-heal r213-wait r213-pause; do echo "== $PHASE"; run "$PHASE"; done
# 2.1.4: the CNET files are not on the account's sFTP (Techmall, 17. 12. 2026.).
mkdir -p "$SBX/cnet-away"
mv "$SBX"/sftp/cnet-*.zip "$SBX/cnet-away/"
echo "== r214"; run r214
mv "$SBX"/cnet-away/cnet-*.zip "$SBX/sftp/"

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
