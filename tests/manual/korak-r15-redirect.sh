#!/usr/bin/env bash
# R15: safe photo redirects (at most 3, https, public IPv4/IPv6 only, each hop through the call gate) in an
# isolated WordPress + WooCommerce, with simulated answers and DNS only: nothing leaves the sandbox.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds"

OUT="$(cd "$SBX" && sbx_wp eval-file "$DIR/r15/redirect.php" 2>&1)"
echo "$OUT" | grep -v '^SUMMARY '
OK=$(echo "$OUT" | grep -c '^OK')
FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  redirect.php nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-500)"; FAIL=$((FAIL + 1)); }
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
