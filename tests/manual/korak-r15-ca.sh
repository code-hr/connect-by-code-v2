#!/usr/bin/env bash
# R15: a supplier's own CA reaches cURL through Net (local TLS server on 127.0.0.1, isolated WordPress).
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
export SBX_WP_ACCESSIBLE=b2b.msan.hr
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
for N in srv other; do
	openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=b2b.msan.hr -addext subjectAltName=DNS:b2b.msan.hr -keyout "$SBX/$N.key" -out "$SBX/$N.pem" -days 1 >/dev/null 2>&1
done
export R15_PORT=$(( 20000 + RANDOM % 20000 )) R15_CA="$SBX/srv.pem" R15_OTHER_CA="$SBX/other.pem"
openssl s_server -accept "127.0.0.1:$R15_PORT" -cert "$SBX/srv.pem" -key "$SBX/srv.key" -www >"$SBX/s_server.log" 2>&1 &
sbx_track $! s_server "s_server"
sleep 0.5
OUT="$(sbx_wp eval-file "$DIR/r15/net-ca.php" 2>&1)"
echo "$OUT" | grep -E '^(OK|FAIL|INFO)'
OK=$(echo "$OUT" | grep -c '^OK'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  net-ca.php nije završio"; FAIL=$((FAIL + 1)); }
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
