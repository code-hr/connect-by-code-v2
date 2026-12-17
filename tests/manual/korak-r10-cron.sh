#!/usr/bin/env bash
# R10: the photo queue outside wp-admin (WP-Cron, wake), a run that broke off and its recovery, given-up photos
# with their reason, their recovery (backoff, 404 after 30 days, old photo kept) and the upgrade of 2.1.0 rows. Isolated WordPress (tests/lib/wp-sandbox.sh); photos served in-process, nothing leaves it.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r10
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds"
OK=0
FAIL=0
count() {
	echo "$1" | grep -E '^(OK|FAIL|INFO)'
	OK=$((OK + $(echo "$1" | grep -c '^OK')))
	FAIL=$((FAIL + $(echo "$1" | grep -c '^FAIL')))
	echo "$1" | grep -q '^SUMMARY' || { echo "FAIL  $2 nije završio: $(echo "$1" | tail -n 3 | cut -c1-400) $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-400)"; FAIL=$((FAIL + 1)); }
}
count "$(sbx_wp eval-file "$DIR/r10/cron.php" prepare 2>&1)" prepare
for mode in crash cron again recover; do
	count "$(cd "$SBX" && php "$DIR/r10/cron-run.php" "$SBX_WP" "$mode" 2>&1)" "$mode"
done
count "$(sbx_wp eval-file "$DIR/r10/cron.php" revive 2>&1)" revive
# The plugin's own warnings; the crash mode's own error is the simulated one and stays out.
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | grep -v 'cron.php' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
