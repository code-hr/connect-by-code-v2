#!/usr/bin/env bash
# R12: the central trigger and the shop's wake point, end to end, without any real shop, license or
# supplier. An isolated WordPress + WooCommerce (wp-sandbox.sh) is served over HTTP on 127.0.0.1 with
# WP-Cron off and no visitors; the reference trigger (central/) runs on its own database in the same
# sandbox MySQL and its own PHP server on 127.0.0.1. Helper servers: slow, redirecting, counting; one
# port nobody listens on. Keys are made for this run only (license and trigger), never the real ones.
# R12_ONLY: one part (shop, guard, sim).
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }
PHPBIN="$(command -v php)"

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r12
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
		echo "FAIL  $(basename "$1") $2 nije završio: $(echo "$out" | tail -n 3 | cut -c1-400) $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-300)"
		FAIL=$((FAIL + 1))
	}
}
part() { [ -z "${R12_ONLY:-}" ] || [ "${R12_ONLY}" = "$1" ]; }
port() { "$PHPBIN" -r '$s = stream_socket_server( "tcp://127.0.0.1:0" ); echo explode( ":", stream_socket_get_name( $s, false ) )[1];'; }

# The trigger's database.
sbx_mysql -e "CREATE DATABASE central CHARACTER SET ascii" && sbx_mysql central < "$PLUGIN/central/schema.sql" || { echo "FAIL  baza okidača"; exit 1; }

# Keys of this run: a license key pair standing in for connect.code.hr's, and the trigger's own pair.
eval "$("$PHPBIN" -r '
$l = sodium_crypto_sign_keypair(); $w = sodium_crypto_sign_keypair();
printf( "export R12_LIC_PUBLIC=%s R12_LIC_SECRET=%s CBC_WAKE_KID=dev CBC_WAKE_SECRET=%s R12_WAKE_PUBLIC=%s\n",
	base64_encode( sodium_crypto_sign_publickey( $l ) ), base64_encode( sodium_crypto_sign_secretkey( $l ) ),
	base64_encode( sodium_crypto_sign_secretkey( $w ) ), base64_encode( sodium_crypto_sign_publickey( $w ) ) );')"

PS=$(port); PC=$(port); PSLOW=$(port); PRED=$(port); PCNT=$(port); PDEAD=$(port)
export R12_SHOP_PORT=$PS R12_CENTRAL_PORT=$PC R12_DEAD_PORT=$PDEAD R12_PLUGIN="$PLUGIN" R12_COUNT_LOG="$SBX/count.log"
export CBC_CENTRAL_SOCKET="$SBX_MYSQL_SOCK" CBC_CENTRAL_DB=central CBC_CENTRAL_TEST=1
MAP="{\"r12.cbc-sandbox.hr\":\"127.0.0.1:$PS\",\"slow.cbc-sandbox.hr\":\"127.0.0.1:$PSLOW\",\"redirect.cbc-sandbox.hr\":\"127.0.0.1:$PRED\",\"dead.cbc-sandbox.hr\":\"127.0.0.1:$PDEAD\""
for i in $(seq 1 40); do MAP="$MAP,\"c$i.cbc-sandbox.hr\":\"127.0.0.1:$PCNT\""; done
export CBC_CENTRAL_TEST_MAP="$MAP}"

# The shop's host: a public-looking name that is never resolved (the trigger's test map pins it).
sbx_wp option update home http://r12.cbc-sandbox.hr >/dev/null && sbx_wp option update siteurl http://r12.cbc-sandbox.hr >/dev/null
mkdir -p "$SBX_WP/wp-content/mu-plugins"
cat > "$SBX_WP/wp-content/mu-plugins/r12.php" <<PHP
<?php
// korak-r12 only: the trigger of this run (an option points it elsewhere to test an outage), its keys,
// and a test job of the plugin's group that counts its runs.
define( 'CBC_LICENSE_URL', get_option( 'r12_central' ) ?: 'http://localhost:$PC' );
define( 'CBC_LICENSE_PUBLIC_KEY', '$R12_LIC_PUBLIC' );
define( 'CBC_WAKE_PUBLIC_KEY', '$R12_WAKE_PUBLIC' );
add_filter( 'action_scheduler_queue_runner_time_limit', static fn( \$limit ) => (int) get_option( 'r12_limit', 0 ) ?: \$limit );
add_action(
	'r12_job',
	static function (): void {
		global \$wpdb;
		\$wpdb->query( "INSERT INTO {\$wpdb->options} (option_name, option_value, autoload) VALUES ('r12_runs', '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1" );
		update_option( 'r12_ran', (string) microtime( true ), false );
		sleep( (int) get_option( 'r12_sleep', 0 ) );
		update_option( 'r12_done', (string) microtime( true ), false );
	}
);
PHP

# Servers: the shop (4 workers, so a wake and a second request can overlap), the trigger, helpers.
( cd "$SBX" && PHP_CLI_SERVER_WORKERS=4 exec "$PHPBIN" -d memory_limit=256M -S "127.0.0.1:$PS" -t "$SBX_WP" >"$SBX/shop-server.log" 2>&1 ) &
sbx_track $! shop-server "127.0.0.1:$PS"
( cd "$SBX" && exec "$PHPBIN" -S "127.0.0.1:$PC" "$PLUGIN/central/public/index.php" >"$SBX/central-server.log" 2>&1 ) &
sbx_track $! central-server "127.0.0.1:$PC"
for m in slow:$PSLOW redirect:$PRED count:$PCNT; do
	( cd "$SBX" && R12_AUX_MODE="${m%%:*}" exec "$PHPBIN" -S "127.0.0.1:${m##*:}" "$DIR/r12/aux.php" >"$SBX/aux-${m%%:*}.log" 2>&1 ) &
	sbx_track $! "aux-${m%%:*}" "127.0.0.1:${m##*:}"
done
for p in $PS $PC $PSLOW $PRED $PCNT; do
	for _ in $(seq 1 50); do "$PHPBIN" -r "exit( @fsockopen( '127.0.0.1', $p ) ? 0 : 1 );" && break; sleep 0.1; done
done

if part shop; then
	for s in ${R12_STEPS:-setup register idle wake backlog r13 attacks rate cron outage-set outage outage-end outage-back interrupt clone}; do step "$DIR/r12/shop.php" "$s"; done
	# Two ticks of the trigger at the same moment, on 40 due installations: each is woken once.
	AT=$(( $(date +%s) + 3 ))
	step "$DIR/r12/shop.php" twin-prepare
	PIDS=""
	for p in a b; do
		sbx_wp eval-file "$DIR/r12/shop.php" twin-run "$AT" >"$SBX/twin-$p.log" 2>&1 &
		sbx_track $! "twin-$p" "shop.php"
		PIDS="$PIDS $!"
	done
	for p in $PIDS; do wait "$p"; done
	step "$DIR/r12/shop.php" twin-check
	# The system cron's command, once, end to end.
	OUT="$(cd "$SBX" && "$PHPBIN" "$PLUGIN/central/bin/tick.php" --once 2>&1)"
	if echo "$OUT" | grep -q '"claimed"'; then echo "OK    central/bin/tick.php radi ($OUT)"; OK=$((OK + 1)); else echo "FAIL  central/bin/tick.php: $OUT"; FAIL=$((FAIL + 1)); fi
fi

if part guard; then
	step "$DIR/r12/guard.php" run
fi

if part sim; then
	step "$DIR/r12/sim.php" run
fi

if grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' "$SBX/debug.log" 2>/dev/null | grep -v block_theme | grep -q 'connect-by-code'; then
	echo "FAIL  debug.log: $(grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' "$SBX/debug.log" | grep 'connect-by-code' | tail -n 3)"
	FAIL=$((FAIL + 1))
else
	echo "OK    debug.log bez upozorenja plugina"
	OK=$((OK + 1))
fi
if grep -E 'PHP (Fatal|Warning|Notice)' "$SBX"/central-server.log "$SBX"/shop-server.log 2>/dev/null | grep -q .; then
	echo "FAIL  poslužitelji: $(grep -E 'PHP (Fatal|Warning|Notice)' "$SBX"/central-server.log "$SBX"/shop-server.log | tail -n 3)"
	FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
