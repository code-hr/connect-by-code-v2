#!/usr/bin/env bash
# R15: a real supplier's data end to end in an isolated WordPress + WooCommerce. Usage: korak-r15.sh microline|asbis|msan|also|muk
# R15_DATA (private, outside Git and the ZIP): feeds/<supplier> = copies of files a shop already downloaded,
# photos/<supplier> = photos r15-fetch-photos.php downloaded under the owner's budget.
# Nothing leaves the sandbox. Photos: refused; R15_FAKE_PHOTOS=1 generated (and the wanted addresses are
# written to $R15_DATA/want-<supplier>.txt); R15_PHOTOS=1 only from photos/<supplier>, a missing one fails.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
SUP="${1:-}"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
[ -f "$DIR/r15/$SUP.php" ] || { echo "FAIL  dobavljač: korak-r15.sh asbis"; exit 1; }
R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
R15_FEEDS="${R15_FEEDS:-$R15_DATA/feeds/$SUP}"
[ -d "$R15_FEEDS" ] || { echo "FAIL  nema kopija datoteka dobavljača: $R15_FEEDS"; exit 1; }
if [ "${R15_PHOTOS:-}" = 1 ]; then export R15_PHOTO_CACHE="$R15_DATA/photos/$SUP"; else unset R15_PHOTO_CACHE; fi

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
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

step "$DIR/r15/$SUP.php"
if [ "${R15_FAKE_PHOTOS:-}" = 1 ] && [ -f "$SBX/requests.log" ]; then
	grep '"kind":"photo' "$SBX/requests.log" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | sed 's#\\/#/#g' | sort -u > "$R15_DATA/want-$SUP.txt"
	echo "INFO  potrebne fotografije: $(wc -l < "$R15_DATA/want-$SUP.txt" | tr -d ' ') adresa u $R15_DATA/want-$SUP.txt"
fi
if [ "${R15_PHOTOS:-}" = 1 ] || [ "${R15_FAKE_PHOTOS:-}" = 1 ]; then
	sbx_wp plugin deactivate connect-by-code >/dev/null 2>&1
	step "$DIR/r15/deactivated.php"
	sbx_wp plugin activate connect-by-code >/dev/null 2>&1
fi

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
