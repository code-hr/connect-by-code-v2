#!/usr/bin/env bash
# 2.1.2: first syncs after the move from the old hub with "Trajno obriši" switched on, in an isolated
# WordPress (R10 sandbox): no removal without the administrator's word, below any threshold, across syncs,
# restarts, retries and Action Scheduler; a changed rule asks again; each SKU is asked again before it goes.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r10
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds"

OK=0; FAIL=0
for PHASE in setup again rules confirm next; do
	echo "== $PHASE"
	out="$(cd "$SBX" && sbx_wp eval-file "$DIR/r16/first-sync.php" "$PHASE" 2>&1)"
	echo "$out" | grep -E '^(OK|FAIL|INFO)'
	OK=$((OK + $(echo "$out" | grep -c '^OK'))); FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  $PHASE nije završio: $(echo "$out" | tail -n 2 | cut -c1-300) $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-300)"; FAIL=$((FAIL + 1)); }
done

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
