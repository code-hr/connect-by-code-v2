#!/usr/bin/env bash
# R15 ALSO sFTP and SCI without ALSO: saved real sFTP files on a local SFTP server (asyncssh, 127.0.0.1),
# XML catalog from the saved copy, made-up SCI datasheets, isolated WordPress. First run: the server shows
# another key than the test names (no login may go out); second run: the whole path.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
PY="${CBC_SFTP_PYTHON:-/Users/Robert/Local Sites/cbc-release/test-env/python/bin/python3}"
"$PY" -c 'import asyncssh' 2>/dev/null || { echo "FAIL  nema Pythona s asyncssh (CBC_SFTP_PYTHON)"; exit 1; }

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
OTHER=$("$PY" -W ignore "$PLUGIN/tests/manual/p3/sftp.py" key "$SBX/other_host")
PORT=$(( 20000 + RANDOM % 20000 ))
"$PY" -W ignore "$PLUGIN/tests/manual/p3/sftp.py" serve "$PORT" "$SBX/sftp_host" "$SBX/sftp" "$SBX/sftp.log" 2>"$SBX/sftp.err" &
sbx_track $! sftp-server "$SBX/sftp_host"
for _ in $(seq 1 50); do [ -f "$SBX/sftp.log.ready" ] && break; sleep 0.2; done
[ -f "$SBX/sftp.log.ready" ] || { echo "FAIL  SFTP poslužitelj se nije pokrenuo"; exit 1; }
export R15_SFTP_LOG="$SBX/sftp.log" R15_SFTP_ROOT="$SBX/sftp"

define_key() { # The test's ALSO sFTP (outside production only).
	sed -i '' '/CBC_ALSO_SFTP/d' "$SBX_WP/wp-config.php"
	sed -i '' "s|^require_once ABSPATH . 'wp-settings.php';|define( 'CBC_ALSO_SFTP', '127.0.0.1:$PORT $1' );\nrequire_once ABSPATH . 'wp-settings.php';|" "$SBX_WP/wp-config.php"
}

OK=0; FAIL=0
run() {
	local out; out="$(cd "$SBX" && sbx_wp eval-file "$DIR/r15/also-sftp.php" "$@" 2>&1)"
	echo "$out" | grep -E '^(OK|FAIL|INFO)'
	OK=$((OK + $(echo "$out" | grep -c '^OK'))); FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  also-sftp.php nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-400)"; FAIL=$((FAIL + 1)); }
}

echo "== 1. Drugi ključ poslužitelja"
define_key "$OTHER"
run wrongkey
sbx_wp eval 'foreach ( ConnectByCode\Hub\Db::rows( "SELECT id FROM {connections}" ) as $c ) { ConnectByCode\Hub\Connections::remove( (int) $c["id"] ); } ConnectByCode\Hub\Db::run( "DELETE FROM {calls}" );' >/dev/null 2>&1
: > "$SBX/sftp.log"
echo "== 2. Ključ poslužitelja potvrđen: cijeli tijek"
define_key "$KEY"
run

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
