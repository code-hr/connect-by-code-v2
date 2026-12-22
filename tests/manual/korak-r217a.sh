#!/usr/bin/env bash
# 2.1.7 phases A–D: stock rules and destinations (r217/stock.php), one stock result everywhere (r217/unified.php), the rules editor's data and read-only preview (r217/editor.php); a new product published only after its main photo, while the import goes on (r217/photo.php); phase A: unlocked mappings, what a new product needs, the shop's SKU apart from the supplier's key
# (review and confirmation), an own supplier's fixed identity. Isolated WordPress + WooCommerce on copies of
# MICROLINE files (R15 data) and a generated CSV; no request leaves the sandbox.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
R15_FEEDS="$R15_DATA/feeds/microline"
[ -d "$R15_FEEDS" ] || { echo "FAIL  nema kopija datoteka dobavljača: $R15_FEEDS"; exit 1; }
unset R15_PHOTO_CACHE R15_PHOTOS R15_FAKE_PHOTOS

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15  # r10/lib.php accepts only its known sandboxes
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds" && cp "$R15_FEEDS"/* "$SBX/feeds/"

OK=0
FAIL=0
step() {
	local out
	out="$(cd "$SBX" && sbx_wp eval-file "$@" 2>&1)"
	echo "$out" | grep -v '^SUMMARY '
	OK=$((OK + $(echo "$out" | grep -c '^OK')))
	FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
	echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  $(basename "$1") nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-500)"; FAIL=$((FAIL + 1)); }
}

if [ -n "${R217_ONLY_MEASURE:-}" ]; then
	step "$DIR/r217/queue-measure.php"
elif [ -n "${R217_ONLY_PHOTO:-}" ]; then
	step "$DIR/r217/photo.php"
elif [ -n "${R217_ONLY_REMAP:-}" ]; then
	step "$DIR/r217/remap.php"
elif [ -n "${R217_ONLY_TWIN:-}" ]; then
	step "$DIR/r217/twin.php"
elif [ -n "${R217_ONLY_SOURCES:-}" ]; then
	step "$DIR/r217/sources.php"
elif [ -n "${R217_ONLY_JOINS:-}" ]; then
	step "$DIR/r217/joins.php"
elif [ -n "${R217_ONLY_PRICES:-}" ]; then
	step "$DIR/r217/prices.php"
elif [ -n "${R217_ONLY_ATTRIBUTES:-}" ]; then
	step "$DIR/r217/attributes.php"
elif [ -n "${R217_ONLY_OFFERS:-}" ]; then
	step "$DIR/r217/offers.php"
elif [ -n "${R217_ONLY_STOCK:-}" ]; then
	step "$DIR/r217/stock.php"
	step "$DIR/r217/unified.php"
	step "$DIR/r217/editor.php"
else
	[ -n "${R217_ONLY_CUSTOM:-}" ] || step "$DIR/r217/qc.php"
	[ -n "${R217_ONLY_QC:-}" ] || step "$DIR/r217/custom.php"
	if [ -z "${R217_ONLY_QC:-}${R217_ONLY_CUSTOM:-}" ]; then
		step "$DIR/r217/stock.php"
		step "$DIR/r217/unified.php"
		step "$DIR/r217/editor.php"
		step "$DIR/r217/remap.php"
		step "$DIR/r217/offers.php"
		step "$DIR/r217/photo.php"
	fi
fi

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
