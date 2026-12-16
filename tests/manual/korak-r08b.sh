#!/usr/bin/env bash
# R08b: variations (offer_at, resume), configuration saved during a write and during the restock, merge,
# withdrawal and repricer jobs, concurrent term creation, selective processing of a large catalog and the
# legacy "Slike" destination. Run from Local "Site shell" (needs wp and PHP of the shop).
# Everything runs in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh); the shop's database,
# license, products and jobs are never opened and no HTTP leaves the sandbox.
# R08B_N: rows of the large catalog (default 50000).
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r08b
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
		echo "FAIL  $(basename "$1") $2 nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | grep -v block_theme | tail -n 1 | cut -c1-400)"
		FAIL=$((FAIL + 1))
	}
}

[ -n "${R08B_ONLY_SELECT:-}" ] || step "$DIR/r08b/writes.php" all

# Two processes find-or-create the same 150 tags and 150 categories at the same moment.
if [ -z "${R08B_ONLY_SELECT:-}" ]; then
	AT=$(( $(date +%s) + 4 ))
	PIDS=""
	for p in a b; do
		sbx_wp eval-file "$DIR/r08b/terms.php" race "$AT" >"$SBX/terms-$p.log" 2>&1 &
		sbx_track $! "terms-$p" "terms.php"
		PIDS="$PIDS $!"
	done
	# Only these two: the sandbox's own watchdog is a background job too.
	for p in $PIDS; do wait "$p"; done
	step "$DIR/r08b/terms.php" check 0
fi

[ -n "${R08B_ONLY_WRITES:-}" ] || step "$DIR/r08b/select.php" all

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
