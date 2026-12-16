#!/usr/bin/env bash
# R13a: administrator-only license, access and erase. Run from Local "Site shell".
# No background processes, no network. Real license and settings are read from the database
# before and after in separate processes and must be byte-identical.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
SNAP='global $wpdb; echo md5( wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (\"cbc_hub_site\",\"cbc_settings\",\"cbc_settings_confirmed\") ORDER BY option_name", ARRAY_A ) ) ) . " logs=" . (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_logs" ) . " users=" . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE \"cbc-test-r13a-%\"" );'
BEFORE="$(wp eval "$SNAP" 2>/dev/null)"
OUT="$(wp eval-file "$DIR/r13a/caps.php" 2>&1)"
echo "$OUT"
AFTER="$(wp eval "$SNAP" 2>/dev/null)"
FAIL=0
echo "$OUT" | grep -q '^FAIL' && FAIL=1
echo "$OUT" | grep -q '^SUMMARY ok=[0-9]* fail=0$' || FAIL=1
if [ -n "$BEFORE" ] && [ "$BEFORE" = "$AFTER" ]; then echo "OK    licenca i postavke u bazi nepromijenjene, bez zaostalih korisnika ($AFTER)"; else echo "FAIL  stanje baze: prije '$BEFORE', poslije '$AFTER'"; FAIL=1; fi
exit $FAIL
