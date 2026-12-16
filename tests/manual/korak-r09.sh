#!/usr/bin/env bash
# R09: timely price and stock writes. Run from Local "Site shell" (needs wp and PHP of the shop).
# Everything runs in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh): its own MySQL on a
# socket, its own wp-config and uploads; the shop's database, license, products and jobs are never opened.
# No HTTP leaves the sandbox: the license is signed by a test key, suppliers are local catalog rows.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r09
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

step "$DIR/r09/setup.php"
step "$DIR/r09/scenarios.php"

# Interruption: a pass killed after two product saves, then the queue's recovery in a new process.
step "$DIR/r09/interrupt.php" prepare
sbx_wp eval-file "$DIR/r09/interrupt.php" kill >"$SBX/kill.log" 2>&1
echo "INFO  prekinuti proces: izlaz $? ($(grep -v Killed "$SBX/kill.log" | tr "\n" " "))"
step "$DIR/r09/interrupt.php" resume

# The plugin's own warnings in the sandbox log (WordPress core notices of the theme-less site are not ours).
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
