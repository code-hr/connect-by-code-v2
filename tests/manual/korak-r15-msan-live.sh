#!/usr/bin/env bash
# R15 final MSAN check with the real partner certificate, in an isolated WordPress. Real requests only under
# the owner's budgets in $R15_DATA/ledger.json (msan_specs, msan); catalog lists from saved copies. The PIN is
# read from the shop (stored encrypted by V2 2.0), written into a private file of the sandbox that the test
# removes at once; it is never printed. The shop itself is only read.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
SHOP="$(cd "$PLUGIN/../../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
export R15_DATA="${R15_DATA:-/Users/Robert/Local Sites/cbc-release/test-data/r15}"
export R15_MSAN_P12="${R15_MSAN_P12:-/Users/Robert/CODE. d.o.o./01_DEV/01_PLUGINS/connect-by-code/API and CERTS/msan.p12}"
[ -f "$R15_MSAN_P12" ] || { echo "FAIL  nema .p12"; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r15
export SBX_WP_ACCESSIBLE=b2b.msan.hr
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
mkdir -p "$SBX/feeds" && cp "$R15_DATA/feeds/msan"/Get*.xml "$SBX/feeds/" && rm -f "$SBX/feeds/GetProductsSpecification.xml"

export R15_LIVE_PIN="$SBX/msan.pin"
( umask 077; cd "$SHOP" && R15_OUT="$R15_LIVE_PIN" wp eval '$v = get_option( "cbc_profile_vars" ); $v = is_string( $v ) ? json_decode( $v, true ) : $v; file_put_contents( getenv( "R15_OUT" ), ConnectByCode\Support\Crypto::decrypt( (string) ( $v["msan"]["cert_pin"] ?? "" ) ) );' >/dev/null 2>&1 )
[ -s "$R15_LIVE_PIN" ] || { echo "FAIL  PIN nije dostupan"; exit 1; }

OUT="$(cd "$SBX" && sbx_wp eval-file "$DIR/r15/msan-live.php" 2>&1)"
rm -f "$R15_LIVE_PIN"
echo "$OUT" | grep -v '^SUMMARY '
OK=$(echo "$OUT" | grep -c '^OK')
FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  msan-live.php nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-500)"; FAIL=$((FAIL + 1)); }
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
