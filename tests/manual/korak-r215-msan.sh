#!/usr/bin/env bash
# 2.1.5: MSAN transport (no Connection: close, HTTP/1.1, TLS 1.2, cURL 56 a transfer error, recovery of 2.1.4
# locks) through the real adapter, Net, Requests and cURL against a local TLS server on 127.0.0.1 in MSAN's
# place, in an isolated WordPress. Nothing leaves the machine.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
export SBX_WP_ACCESSIBLE=b2b.msan.hr
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=b2b.msan.hr -addext subjectAltName=DNS:b2b.msan.hr -keyout "$SBX/srv.key" -out "$SBX/srv.pem" -days 1 >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -subj "/CN=R215 CLIENT" -keyout "$SBX/client.key" -out "$SBX/client.pem" -days 1 >/dev/null 2>&1
export R215_PORT=$(( 20000 + RANDOM % 20000 )) R215_LOG="$SBX/r215-requests.log" R215_MODE="$SBX/mode" \
	R215_SERVER_CERT="$SBX/srv.pem" R215_CLIENT_CERT="$SBX/client.pem" R215_CLIENT_KEY="$SBX/client.key"
php "$DIR/r215/msan-server.php" "$R215_PORT" "$SBX/srv.pem" "$SBX/srv.key" "$SBX/client.pem" "$R215_LOG" "$R215_MODE" >"$SBX/server.log" 2>&1 &
sbx_track $! msan-server "msan-server.php $R215_PORT"
sleep 0.5
OUT="$(sbx_wp eval-file "$DIR/r215/msan.php" 2>&1)"
echo "$OUT" | grep -E '^(OK|FAIL|INFO)'
OK=$(echo "$OUT" | grep -c '^OK'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  msan.php nije završio"; echo "$OUT" | tail -15; FAIL=$((FAIL + 1)); }
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
