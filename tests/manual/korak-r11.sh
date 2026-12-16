#!/usr/bin/env bash
# R11: the local scheduler. Stable slots with a phase per installation, connection and kind; several
# suppliers due at once; hours without a visit; the supplier's interval and a temporary error; no run when
# nothing changed; a finished catalog read at once; configuration changes; two checks at the same moment;
# price jobs during a large import; photos alongside an import; a step killed (SIGKILL) and resumed;
# checkout during an import; and a simulation of 200, 500 and 1000 installations' request times.
# Run from Local "Site shell" (needs wp and PHP of the shop). Everything runs in an isolated WordPress +
# WooCommerce (tests/lib/wp-sandbox.sh); the shop's database, license, products and jobs are never opened
# and no HTTP leaves the sandbox. R11_ONLY: one part (schedule, turns, kill, shop, spread).
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r11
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
part() { [ -z "${R11_ONLY:-}" ] || [ "${R11_ONLY}" = "$1" ]; }

if part schedule; then
	for s in setup phase phase due limits quiet config dup-prepare; do step "$DIR/r11/schedule.php" "$s"; done
	# Two schedule checks at the same moment.
	AT=$(( $(date +%s) + 4 ))
	PIDS=""
	for p in a b; do
		sbx_wp eval-file "$DIR/r11/schedule.php" dup-run "$AT" >"$SBX/dup-$p.log" 2>&1 &
		sbx_track $! "dup-$p" "schedule.php"
		PIDS="$PIDS $!"
	done
	# Only these two: the sandbox's own watchdog is a background job too.
	for p in $PIDS; do wait "$p"; done
	step "$DIR/r11/schedule.php" dup-check
fi

if part turns; then
	for s in ${R11_TURNS:-setup prices photos kill}; do
		if [ "$s" = kill ]; then
			# The queue runner dies with SIGKILL in the middle of an import step (the process kills itself).
			OUT="$(sbx_wp eval-file "$DIR/r11/turns.php" kill 2>&1)"
			if echo "$OUT" | grep -q 'killed after 700'; then echo "OK    korak uvoza ubijen (SIGKILL)"; OK=$((OK + 1)); else echo "FAIL  korak nije ubijen: $(echo "$OUT" | tail -n 2)"; FAIL=$((FAIL + 1)); fi
		else
			step "$DIR/r11/turns.php" "$s"
		fi
	done
	[ -n "${R11_TURNS:-}" ] || { step "$DIR/r11/turns.php" resume; step "$DIR/r11/turns.php" lost; }
fi

if part shop; then
	step "$DIR/r11/shop.php" setup
	step "$DIR/r11/shop.php" measure bez-uvoza
	sbx_wp eval-file "$DIR/r11/shop.php" import >"$SBX/shop-import.log" 2>&1 &
	sbx_track $! shop-import "shop.php"
	IMPORT=$!
	step "$DIR/r11/shop.php" measure uz-uvoz
	wait "$IMPORT"
	grep '^INFO' "$SBX/shop-import.log"
	step "$DIR/r11/shop.php" check
fi

if part spread; then
	step "$DIR/r11/spread.php" all
fi

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
