#!/usr/bin/env bash
# R08: optimized WooCommerce engine. Run from Local "Site shell" (needs wp and PHP of the shop).
# Everything runs in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh): its own MySQL on a
# socket, its own wp-config and uploads; the shop's database, license, products and jobs are never opened.
# No HTTP leaves the sandbox: the license is signed by a test key, supplier files are served in-process.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r08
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

# R08_SLOW=SECONDS: the sandbox MySQL logs slower statements; the slowest shapes are printed at the end.
[ -z "${R08_SLOW:-}" ] || sbx_mysql -e "SET GLOBAL slow_query_log_file='$SBX/slow.log', GLOBAL long_query_time=${R08_SLOW}, GLOBAL slow_query_log=1"

[ -n "${R08_ONLY_SCENARIOS:-}" ] || step "$DIR/r08/measure.php"
[ -n "${R08_ONLY_MEASURE:-}" ] || {
	[ ! -f "$DIR/r08/scenarios.php" ] || step "$DIR/r08/scenarios.php"
	[ ! -f "$DIR/r08/interrupt.sh" ] || . "$DIR/r08/interrupt.sh"
}

[ -z "${R08_SLOW:-}" ] || [ ! -f "$SBX/slow.log" ] || php -r '
	$sum = array();
	foreach ( preg_split( "/^# Time: /m", (string) file_get_contents( $argv[1] ) ) as $entry ) {
		if ( ! preg_match( "/Query_time: ([0-9.]+)/", $entry, $t ) ) { continue; }
		$sql = trim( (string) preg_replace( "/^(#|SET timestamp|use ).*$/m", "", $entry ) );
		$key = substr( (string) preg_replace( array( "/\x27(?:[^\x27\\\\]|\\\\.)*\x27/", "/\\b\\d+\\b/", "/\\s+/" ), array( "?", "N", " " ), $sql ), 0, 220 );
		$sum[ $key ][0] = ( $sum[ $key ][0] ?? 0 ) + (float) $t[1];
		$sum[ $key ][1] = ( $sum[ $key ][1] ?? 0 ) + 1;
	}
	uasort( $sum, static fn ( $a, $b ) => $b[0] <=> $a[0] );
	foreach ( array_slice( $sum, 0, 15, true ) as $k => $v ) { printf( "SLOW %7.1f s %7d× %s\n", $v[0], $v[1], $k ); }
' "$SBX/slow.log"

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
