#!/usr/bin/env bash
# R10: photo and gallery import (native attachments, originals only). Run from Local "Site shell" (needs wp and PHP of the shop).
# Everything runs in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh): its own MySQL on a
# socket, its own wp-config and uploads; the shop's database, license, products and jobs are never opened.
# No HTTP leaves the sandbox: the license is signed by a test key, supplier files are served in-process.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r10
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }

OK=0
FAIL=0
step() {
	local out
	out="$(sbx_wp eval-file "$@" 2>&1)"
	echo "$out" | grep -v '^SUMMARY '
	OK=$((OK + $(echo "$out" | grep -c '^OK')))
	FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || {
		echo "FAIL  $(basename "$1") nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | grep -v block_theme | tail -n 1 | cut -c1-400)"
		FAIL=$((FAIL + 1))
	}
}

step "$DIR/r10/scenarios.php"
[ -n "${R10_ONLY_SCENARIOS:-}" ] || {
	. "$DIR/r10/interrupt.sh"
	sbx_wp plugin deactivate connect-by-code >/dev/null 2>&1
	step "$DIR/r10/deactivated.php"
	sbx_wp plugin activate connect-by-code >/dev/null 2>&1
	step "$DIR/r10/measure.php"
}

# The plugin's own warnings in the sandbox log (WordPress core notices of the theme-less site are not ours).
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
