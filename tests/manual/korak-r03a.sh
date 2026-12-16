#!/usr/bin/env bash
# R03a: shared supplier call gate. Run from Local "Site shell".
# No background processes and no network: every HTTP request is answered by a mock inside the
# test process. Only calls of the test supplier "test-r03a" are written, and removed at the end.
# The license, settings and real supplier calls are read before and after in separate processes.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
SNAP='global $wpdb; echo md5( wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (\"cbc_hub_site\",\"cbc_settings\") ORDER BY option_name", ARRAY_A ) ) ) . " real_calls=" . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_calls WHERE supplier <> \"test-r03a\"" ) . " test_calls=" . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_calls WHERE supplier = \"test-r03a\"" );'
BEFORE="$(wp eval "$SNAP" 2>/dev/null)"
OUT="$(wp eval-file "$DIR/r03a/calls.php" 2>&1)"
echo "$OUT" | grep -v '^ACCOUNT '
FAIL=0
echo "$OUT" | grep -q '^FAIL' && FAIL=1
echo "$OUT" | grep -q '^SUMMARY ok=[0-9]* fail=0$' || FAIL=1
ACCOUNT="$(echo "$OUT" | sed -n 's/^ACCOUNT //p')"
if [ -n "$ACCOUNT" ]; then
	wp eval-file "$DIR/r03a/calls.php" check "$ACCOUNT" 2>&1 || FAIL=1
else
	echo "FAIL  provjera u drugom procesu nije pokrenuta"; FAIL=1
fi
wp eval 'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}cbc_hub_calls WHERE supplier = \"test-r03a\"" );' 2>/dev/null
AFTER="$(wp eval "$SNAP" 2>/dev/null)"
if [ -n "$BEFORE" ] && [ "${BEFORE%% *}" = "${AFTER%% *}" ] && [ "${AFTER##* }" = "test_calls=0" ]; then
	echo "OK    licenca i postavke u bazi nepromijenjene, testni pozivi uklonjeni ($AFTER)"
else
	echo "FAIL  stanje baze: prije '$BEFORE', poslije '$AFTER'"; FAIL=1
fi
exit $FAIL
