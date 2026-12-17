#!/usr/bin/env bash
# Network diagnostics of supplier calls (cURL code, cleaned message, HTTP status, phase, duration) and the
# wizard's retry time from the regulator. Isolated WordPress; every answer simulated, nothing leaves it.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds"
OUT="$(cd "$SBX" && sbx_wp eval-file "$DIR/r15/diag.php" 2>&1)"
echo "$OUT" | grep -E '^(OK|FAIL|INFO)'
OK=$(echo "$OUT" | grep -c '^OK'); FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  diag.php nije završio: $(echo "$OUT" | tail -n 5 | cut -c1-500) $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-500)"; FAIL=$((FAIL + 1)); }
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
