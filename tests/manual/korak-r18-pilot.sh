#!/usr/bin/env bash
# R18 pilot protection (cbc_v2_hold) in an isolated WordPress + WooCommerce, on copies of MICROLINE files the
# shop already downloaded (R15_DATA, private, outside Git and the ZIP). No request leaves the sandbox.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
FEEDS="$R15_DATA/feeds/microline"
[ -d "$FEEDS" ] || { echo "FAIL  nema kopija datoteka dobavljača: $FEEDS"; exit 1; }
unset R15_PHOTO_CACHE R15_PHOTOS R15_FAKE_PHOTOS

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r18-pilot
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds" && cp "$FEEDS"/* "$SBX/feeds/"

OK=0
FAIL=0
out="$(cd "$SBX" && sbx_wp eval-file "$DIR/r18/pilot.php" 2>&1)"
echo "$out" | grep -v '^SUMMARY '
OK=$((OK + $(echo "$out" | grep -c '^OK')))
FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  pilot.php nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-500)"; FAIL=$((FAIL + 1)); }

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
