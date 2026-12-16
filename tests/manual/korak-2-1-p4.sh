#!/usr/bin/env bash
# Ručna provjera 2.1.0, faza P4 (raspored i pozadinski poslovi bez Huba, nastavak velikih kataloga):
#
#  raspored: intervali i izračun rokova jednaki Hubu (a6c273c), što je na redu kada, ručno osvježavanje bez
#  duplikata, pauza i nastavak, nepostavljen dobavljač, licenca nepotvrđena 7 dana, Slots (Pro, odabir trgovine),
#  napušteno osvježavanje; veliki vlastiti dobavljač (katalog + zasebni cjenik, N proizvoda) unutar 256 MB;
#  osvježavanje na hostingu koji gasi PHP nakon 12 s (svaki dio u svom procesu, set_time_limit isključen);
#  proces ubijen (SIGKILL) i fatalna greška usred obrade: nastavak od zadnje serije, isti pokušaj, bez duplikata
#  i bez lažno nestalih proizvoda, katalog preuzet jednom; cijene čekaju katalog, noviji cjenik pobjeđuje;
#  dva dobavljača istodobno (jedan teški posao, drugi posao Action Schedulera radi normalno, odziv trgovine);
#  pun disk (simuliran slobodni prostor) uz tri pokušaja; granica 2 GB za HTTP i SFTP (rijetke datoteke, bez
#  zauzimanja diska), omjer ZIP-a; dnevno čišćenje datoteka, kontrolnih točaka i događaja.
#
# Bez mreže osim 127.0.0.1. Sve radi u izoliranom WordPressu (tests/lib/wp-sandbox.sh: vlastiti MySQL na
# socketu, kopija jezgre, WooCommerce i plugin povezani; odziv se mjeri na njegovoj naslovnici, php -S na
# 127.0.0.1). Lokalni hub radi na zasebnim tablicama (wp_cbctest_cbc_hub_*), uz testnu licencu; teardown testa
# se i dalje provjerava (opcije, poslovi, kontrolne točke). Baza, licenca, opcije, poslovi i proizvodi trgovine
# se nikad ne otvaraju; na kraju se trgovina samo čitanjem (MySQL SELECT) uspoređuje sa stanjem na početku.
# Pošta je blokirana. Svi procesi kroz tests/lib/sandbox.sh.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-2-1-p4.sh
#
# CBC_P4_N: broj proizvoda velikog dobavljača (zadano 100000). SFTP traži Python s asyncssh (CBC_SFTP_PYTHON, zadano
# cbc-release/test-env); bez njega test pada (pravilo 10).

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
HUB_REPO="${CBC_HUB_PATH:-/Users/Robert/Local Sites/connect-hub}"
HUB_COMMIT=a6c273c
P3="$PLUGIN/tests/manual/p3"
P4="$PLUGIN/tests/manual/p4"
N="${CBC_P4_N:-100000}"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi
WPB="$(command -v wp)"

STARTED=$(date +%s)
free_port() { php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];'; }
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-2-1-p4
export SBX_WP_ACCESSIBLE=127.0.0.1
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
ERRLOG="$SBX/debug.log"
ERRSTART=0
# The sandbox site answers on 127.0.0.1 (its front page, for the response probes) with a default theme of the shop.
WEB=$(free_port)
sbx_wp_home "http://127.0.0.1:$WEB" || { echo "FAIL  adresa izoliranog WordPressa"; exit 1; }
THEME="$(ls -d "$WP_ROOT/wp-content/themes"/twentytwenty* 2>/dev/null | sort | tail -n 1)"
if [ -n "$THEME" ]; then
	mkdir -p "$SBX_WP/wp-content/themes" && ln -s "$THEME" "$SBX_WP/wp-content/themes/$(basename "$THEME")" && sbx_wp theme activate "$(basename "$THEME")" >/dev/null 2>&1
fi
php -S "127.0.0.1:$WEB" -t "$SBX_WP" >"$SBX/web.log" 2>&1 &
sbx_track $! sandbox-web "127.0.0.1:$WEB"
cd "$SBX" || exit 2

OUT=""
add() { OUT="$OUT
$1"; }
line() { if [ "$2" = "$3" ]; then add "OK    $1: očekivano $2, dobiveno $3"; else add "FAIL  $1: očekivano $2, dobiveno $3"; fi; }
step() { "$@" 2>>"$SBX/steps.err"; }
run() { php "$WPB" --path="$SBX_WP" eval-file "$P4/steps.php" "$1" "$SBX" "${FIX:-0}" "${SFTP_PORT:-0}" "$N" "${@:2}"; }

# What the test may change, and how the shop looked: a copy from its own process before the first step.
# Jobs are counted per connection: the test's connections are numbered from 1000000 (env.php), the shop's own
# jobs and connections may exist and must come out unchanged. "test" counts what only the test makes.
SNAP='global $wpdb; $o = array(); foreach ( array( "cbc_hub_site", "cbc_log_after", "cbc_problems", "cbc_host_keys", "cbc_hub_tidied" ) as $n ) { $o[ $n ] = get_option( $n ); } $jobs = array( 0, 0 ); foreach ( $wpdb->get_results( "SELECT hook, args FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE \"cbc\\_hub\\_%\" OR hook LIKE \"cbc\\_p4\\_%\"", ARRAY_A ) as $a ) { $c = (int) ( ( json_decode( $a["args"], true ) ?: array() )[0]["connection"] ?? 0 ); if ( str_starts_with( $a["hook"], "cbc_p4_" ) || $c >= 1000000 ) { ++$jobs[1]; } elseif ( $c > 0 ) { ++$jobs[0]; } } $runs = 0; foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"cbc\\_hub\\_run\\_%\" OR option_name LIKE \"cbc\\_hub\\_lookup\\_%\"" ) as $n ) { $runs += preg_match( "/_(\\d+)(?:_[a-z-]+)?$/", $n, $m ) && (int) $m[1] >= 1000000 ? 1 : 0; } echo wp_json_encode( array( "options" => $o, "log_id" => (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_logs" ), "logs" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_logs" ), "hub" => array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_connections" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_events" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_catalog_lookup" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_catalog_products" ) ), "jobs" => $jobs[0], "test" => $jobs[1] + $runs + (int) $wpdb->get_var( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE \"%cbctest%\"" ), "products" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN (\"product\", \"product_variation\")" ), "links" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products" ) ) );'
sbx_wp eval "$SNAP" > "$SBX/before.json" || { echo "FAIL  stanje trgovine nije pročitano"; exit 1; }
if ! php -r '$b = json_decode( file_get_contents( $argv[1] ), true ); exit( 0 === $b["test"] ? 0 : 1 );' "$SBX/before.json"; then
	echo "FAIL  trgovina već ima testne tablice, poslove ili kontrolne točke (veze od 1000000): ostatak drugog testa, prekidam."
	exit 1
fi
# The newest action now: actions without a connection queued later are the test's (teardown).
ACTION_ID=$(sbx_wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(action_id) FROM {$wpdb->actionscheduler_actions}" );')
php -r '$b = json_decode( file_get_contents( $argv[1] ), true ); $b["action_id"] = (int) $argv[2]; file_put_contents( $argv[1], json_encode( $b ) );' "$SBX/before.json" "$ACTION_ID"
[ "$ACTION_ID" -gt 0 ] || { echo "FAIL  zadnja akcija Action Schedulera nije pročitana"; exit 1; }
add "INFO  trgovina na početku: veze lokalnog huba $(php -r 'echo json_decode( file_get_contents( $argv[1] ), true )["hub"][0];' "$SBX/before.json"), njihovi poslovi $(php -r 'echo json_decode( file_get_contents( $argv[1] ), true )["jobs"];' "$SBX/before.json") (test ih ne dira)"

TORN=""
teardown() { [ -n "$TORN" ] && return; TORN=1; run teardown; }
sbx_on_exit_hook() { [ -n "$TORN" ] || teardown >/dev/null 2>&1; }

# Fixtures (copies), the original Hub's schedule, the sFTP server and the fixture server.
php "$P3/prepare.php" "$PLUGIN/tests/fixtures" "$SBX/fix" "" >/dev/null || { echo "FAIL  priprema P3 fixturea"; exit 1; }
php "$P4/prepare.php" "$SBX/fix" "$N" >/dev/null || { echo "FAIL  priprema P4 fixturea"; exit 1; }
git -C "$HUB_REPO" show "$HUB_COMMIT:src/Schedule.php" > "$SBX/hub-schedule.php" || { echo "FAIL  Hubov Schedule.php"; exit 1; }

SFTP_PORT=0
PY="${CBC_SFTP_PYTHON:-/Users/Robert/Local Sites/cbc-release/test-env/python/bin/python3}"
if "$PY" -c 'import asyncssh' 2>/dev/null; then
	"$PY" -W ignore "$P3/sftp.py" key "$SBX/sftp_host" >/dev/null
	SFTP_PORT=$(free_port)
	"$PY" -W ignore "$P3/sftp.py" serve "$SFTP_PORT" "$SBX/sftp_host" "$SBX/fix/sftp" "$SBX/sftp.log" 2>"$SBX/sftp.err" &
	sbx_track $! sftp-server "$SBX/sftp_host"
	for _ in $(seq 1 50); do [ -f "$SBX/sftp.log.ready" ] && break; sleep 0.2; done
	[ -f "$SBX/sftp.log.ready" ] || { echo "FAIL  SFTP poslužitelj se nije pokrenuo"; exit 1; }
else
	echo "FAIL  nema Pythona s asyncssh (CBC_SFTP_PYTHON): SFTP dio se ne smije preskočiti"; exit 1
fi

FIX=$(free_port)
CBC_P3_FIX="$SBX/fix" php -S "127.0.0.1:$FIX" "$P3/fixtures.php" >"$SBX/fix-server.log" 2>&1 &
sbx_track $! fixture-server "127.0.0.1:$FIX"
for _ in $(seq 1 30); do curl -s "http://127.0.0.1:$FIX/feeds/northwind.csv" >/dev/null && break; sleep 0.2; done

add "== Raspored, licenca, Slots"
add "$(step run setup)"
add "$(step run schedule)"
add "== Veliki katalog ($N proizvoda) unutar 256 MB"
add "$(step run big)"
add "$(step run slots)"

add "== Hosting koji gasi PHP nakon 12 s: svaki dio u svom procesu"
add "$(step run refresh 2)"
: > "$SBX/limited.log"
LIMITED_RC=0
for _ in $(seq 1 80); do
	R="$(php -d disable_functions=set_time_limit -d max_execution_time=12 "$WPB" --path="$SBX_WP" eval-file "$P4/steps.php" one "$SBX" "$FIX" "$SFTP_PORT" "$N" 2>>"$SBX/limited.err")"
	RC=$?
	echo "$R rc=$RC" >> "$SBX/limited.log"
	[ "$RC" -ne 0 ] && LIMITED_RC=$RC
	printf '%s' "$R" | grep -q '^RAN null' && break
done
SLICES=$(grep -c '"type":"catalog_refresh"' "$SBX/limited.log")
MAXS=$(php -r 'preg_match_all( "/\"seconds\":([0-9.]+)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ? max( $m[1] ) : 0;' "$SBX/limited.log")
PEAK=$(php -r 'preg_match_all( "/\"peak\":([0-9.]+)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ? max( $m[1] ) : 0;' "$SBX/limited.log")
line 'svaki proces završio bez prekida hostinga (max_execution_time 12 s)' '0' "$LIMITED_RC"
line 'osvježavanje u više dijelova (najmanje 2)' 'da' "$([ "$SLICES" -ge 2 ] && echo da || echo "ne ($SLICES)")"
line 'najdulji dio unutar granice hostinga' 'da' "$(php -r 'echo $argv[1] < 12 ? "da" : "ne (" . $argv[1] . " s)";' "$MAXS")"
add "INFO  dijelova kataloga: $SLICES, najdulji $MAXS s, vrh memorije procesa $PEAK MB; napredak: $(grep -o '"done":[0-9-]*' "$SBX/limited.log" | cut -d: -f2 | tr '\n' ' ')"
add "$(step run after-v2)"

add "== Proces ubijen usred obrade (SIGKILL) i nastavak"
add "$(step run refresh 1)"
R="$(run kill 2>>"$SBX/expected.err")"
KILL_RC=$?
add "$R"
line 'proces ubijen nakon kontrolne točke (SIGKILL)' '137' "$KILL_RC"
add "$(step run recover)"

add "== Fatalna greška usred obrade (vremensko ograničenje) i nastavak"
add "$(step run refresh 2)"
R="$(run fatal 2>>"$SBX/expected.err")"
FATAL_RC=$?
add "$(printf '%s\n' "$R" | grep -E '^(OK|FAIL|INFO) ')"
line 'proces završio fatalnom greškom' '255' "$FATAL_RC"
add "$(step run recover-fatal)"

add "== Dva dobavljača, izolacija i odziv trgovine"
HOME_URL="$(sbx_wp option get home)"
probe() { for _ in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null --max-time 30 -w '%{http_code} %{time_total}\n' "$HOME_URL/"; done; }
median() { awk '{ print $2 }' | sort -n | awk '{ a[NR] = $1 } END { print a[int((NR + 1) / 2)] }'; }
probe > "$SBX/probe-idle.txt"
add "$(step run multi)"
php "$WPB" --path="$SBX_WP" eval-file "$P4/steps.php" one "$SBX" "$FIX" "$SFTP_PORT" "$N" "c0000b4b4" > "$SBX/bg.out" 2>>"$SBX/steps.err" &
BG=$!
sbx_track "$BG" p4-worker "$P4/steps.php" 120
add "$(step run beside)"
probe > "$SBX/probe-busy.txt"
BUSY_ALIVE=$(ps -p "$BG" >/dev/null 2>&1 && echo da || echo ne)
wait "$BG"
add "INFO  pozadinski katalog: $(cat "$SBX/bg.out")"
IDLE=$(median < "$SBX/probe-idle.txt")
BUSY=$(median < "$SBX/probe-busy.txt")
add "INFO  odziv naslovnice trgovine (medijan 10 zahtjeva): bez obrade ${IDLE} s, za vrijeme kataloga ${BUSY} s (katalog još radio na kraju mjerenja: $BUSY_ALIVE)"
line 'odziv trgovine za vrijeme kataloga: svi zahtjevi 200 i ispod 5 s' '20' "$(cat "$SBX/probe-idle.txt" "$SBX/probe-busy.txt" | awk '$1 == 200 && $2 < 5' | wc -l | tr -d ' ')"
add "$(step run multi-end)"

add "== Stvarni nastavak: kontrolne točke po formatu, SIGKILL i fatalna greška, isti rezultat kao u jednom komadu"
EQ="${CBC_P4_EQ:-500000}"
BIGMB="${CBC_P4_BIGMB:-350}"
NEAR="${CBC_P4_NEAR:-0}"
BIGINFO="$(php "$P4/prepare-big.php" "$PLUGIN/tests/fixtures" "$SBX/fix" "$EQ" "$BIGMB" "$NEAR")" || add "FAIL  priprema velikih fixturea"
BIGN=$(printf '%s' "$BIGINFO" | php -r 'echo (int) ( json_decode( stream_get_contents( STDIN ), true )["big"] ?? 0 );')
add "INFO  veliki fixturei: $BIGINFO; eq $EQ proizvoda; $(cd "$SBX/fix" && ls -l asbis-big/* feeds/eq.* feeds/var.csv feeds/big.json feeds/bigc.csv feeds/near.csv 2>/dev/null | awk '{ printf "%s %.0f MB; ", $NF, $5 / 1e6 }')"
res() { php "$WPB" --path="$SBX_WP" eval-file "$P4/resume.php" "$1" "$SBX" "$FIX" "$SFTP_PORT" "$N" "${@:2}"; }
rstep() { res "$@" 2>>"$SBX/steps.err"; }
# One job of KEY per PHP process that the host ends after 12 s, until none is left (or the next is $2).
limited() {
	local key=$1 stop=${2:-} r rc
	for _ in $(seq 1 400); do
		if [ -n "$stop" ] && res next "$key" 2>>"$SBX/steps.err" | grep -q "^NEXT $stop\$"; then return 0; fi
		r="$(php -d disable_functions=set_time_limit -d max_execution_time=12 "$WPB" --path="$SBX_WP" eval-file "$P4/resume.php" one "$SBX" "$FIX" "$SFTP_PORT" "$N" "$key" 2>>"$SBX/limited.err")"
		rc=$?
		echo "$key $r rc=$rc" >> "$SBX/resume.log"
		[ "$rc" -ne 0 ] && echo "$key rc=$rc" >> "$SBX/resume.rc"
		printf '%s' "$r" | grep -q '^RAN null' && return 0
	done
	echo "$key: nije završio u 400 procesa" >> "$SBX/resume.rc"
}
slice() { local r; r="$(php -d disable_functions=set_time_limit -d max_execution_time=12 "$WPB" --path="$SBX_WP" eval-file "$P4/resume.php" one "$SBX" "$FIX" "$SFTP_PORT" "$N" "$1" 2>>"$SBX/limited.err")"; echo "$1 $r rc=$?" >> "$SBX/resume.log"; }
# The host cuts the process: SIGKILL (Action Scheduler's cleaner fails the action later) or a fatal error.
cut() {
	local how=$1 key=$2 kind=${3:-catalog} r rc
	r="$(res "$how" "$key" "$kind" 1 2>>"$SBX/expected.err")"
	rc=$?
	add "$(printf '%s\n' "$r" | grep -E '^(OK|FAIL|INFO) ' | sed "s/^INFO  /INFO  $key $how ($kind): /")"
	line "$key: $how ($kind) prekinuo proces" "$([ "$how" = kill ] && echo 137 || echo 255)" "$rc"
	[ "$how" = kill ] && add "$(rstep dead "$key")"
}
: > "$SBX/resume.log"; : > "$SBX/resume.rc"
for KEY in csv json xml var; do
	add "$(rstep connect "$KEY")"
	add "$(rstep reset "$KEY")"
	[ "$KEY" = var ] || slice "$KEY"
	cut kill "$KEY"
	limited "$KEY" "$( [ "$KEY" = xml ] && echo catalog_specs )"
	[ "$KEY" = xml ] && { cut kill "$KEY" specs; cut fatal "$KEY" specs; limited "$KEY"; }
	[ "$KEY" = var ] && { add "$(rstep reset "$KEY")"; cut fatal "$KEY"; limited "$KEY"; }
	add "$(rstep compare "$KEY")"
done
# The first limited slice is cut short on purpose (one process), so the kill lands in a resumed refresh.
add "INFO  dijelova po formatu (proces 12 s): $(for K in csv json xml var; do printf '%s %s; ' "$K" "$(grep -c "^$K RAN {" "$SBX/resume.log")"; done)"

add "== ASBIS ~${BIGMB} MB (Hubov format, ZIP), 256 MB: referenca, dijelovi, prekidi, cijene drugog dobavljača za vrijeme kataloga"
add "$(rstep connect asbis)"
add "$(rstep reset asbis)"
cut kill asbis
add "$(rstep other-offers)"
limited asbis catalog_specs
cut fatal asbis specs
limited asbis
add "$(rstep compare asbis)"
add "$(rstep asbis-small)"

add "== Veliki vlastiti JSON i CSV (~${BIGMB} MB, $BIGN proizvoda) samo u procesima od 12 s"
for KEY in bigj bigc $( [ "$NEAR" -gt 0 ] && echo near ); do
	add "$(rstep big "$KEY")"
	limited "$KEY"
	COUNT=$BIGN; [ "$KEY" = near ] && COUNT=$(( NEAR / 1700 ))
	add "$(rstep big-check "$KEY" "$COUNT")"
done

# Every slice of a catalog refresh moves on about as far as the first one (the resume reads nothing again).
add "$(php -r '
	$by = array();
	foreach ( file( $argv[1] ) as $l ) {
		if ( preg_match( "/^(\S+) RAN (\{.*\})/", $l, $m ) && ( $r = json_decode( $m[2], true ) ) && "catalog_refresh" === $r["type"] && $r["done"] > 0 && "pending" !== $r["status"] ) { $by[ $m[1] ][] = array( $r["done"], $r["seconds"], $r["peak"] ); }
	}
	foreach ( $by as $k => $rows ) {
		$steps = array(); $prev = 0;
		foreach ( $rows as $row ) { $steps[] = $row[0] - $prev; $prev = $row[0]; }
		$mid = array_slice( $steps, 1, -1 );
		$ok  = ! $mid || min( $mid ) >= 0.5 * max( $steps[0], 1 ) || min( $mid ) >= 0.5 * max( $mid );
		printf( "%s  %s: napredak po dijelu bez usporavanja (dijelova %d, zapisa po dijelu %s, najdulji %.1f s, vrh memorije %.0f MB)\n", $ok ? "OK  " : "FAIL", $k, count( $rows ), implode( " ", $steps ), max( array_column( $rows, 1 ) ), max( array_column( $rows, 2 ) ) );
	}
' "$SBX/resume.log")"
line 'svaki proces nastavka završio bez prekida hostinga' '' "$(head -3 "$SBX/resume.rc")"
line 'najdulji proces nastavka unutar 12 s' 'da' "$(php -r 'preg_match_all( "/\"seconds\":([0-9.]+)/", file_get_contents( $argv[1] ), $m ); echo ! $m[1] || max( $m[1] ) < 12 ? "da" : "ne (" . max( $m[1] ) . ")";' "$SBX/resume.log")"

add "== Disk, granica 2 GB, ZIP"
add "$(step run disk)"
add "$(step run limits)"

add "== Čišćenje"
add "$(step run tidy)"
add "$(teardown 2>>"$SBX/steps.err")"

AFTER="$(sbx_wp eval "$SNAP")"
# What the test changes must come back; the shop's own hub and log may change meanwhile (the shop's admin
# or its own jobs), so they are only reported, and the test must have left nothing of its own in them.
SAME="$(php -r '$b = json_decode( file_get_contents( $argv[1] ), true ); $a = json_decode( $argv[2], true ); $keep = array( "options", "jobs", "test", "products", "links" ); echo array_intersect_key( $a, array_flip( $keep ) ) === array_intersect_key( $b, array_flip( $keep ) ) ? "isto" : "drugačije: " . $argv[2];' "$SBX/before.json" "$AFTER")"
line 'licenca, opcije, poslovi i kontrolne točke testa, proizvodi i veze proizvoda vraćeni (novi proces)' 'isto' "$SAME"
LEFT="$(CBC_LOG_ID="$(php -r 'echo (int) json_decode( file_get_contents( $argv[1] ), true )["log_id"];' "$SBX/before.json")" sbx_wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_connections WHERE id >= 1000000 OR supplier LIKE \"c0000%\"" ) + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_logs WHERE id > %d AND ( supplier LIKE %s OR event LIKE %s )", (int) getenv( "CBC_LOG_ID" ), "c0000%", "license.%" ) );')"
line 'test nije ostavio ništa u stvarnim tablicama huba ni u logu trgovine' '0' "$LEFT"
add "INFO  stvarne tablice huba i log trgovine prije / poslije (promjene administracije trgovine za vrijeme testa, test ih ne dira): $(php -r '$b = json_decode( file_get_contents( $argv[1] ), true ); $a = json_decode( $argv[2], true ); echo json_encode( array( $b["hub"], $b["logs"], $b["log_id"] ) ), " / ", json_encode( array( $a["hub"], $a["logs"], $a["log_id"] ) );' "$SBX/before.json" "$AFTER")"
ERRS="$(cat "$SBX/steps.err" "$SBX/limited.err" 2>/dev/null | grep -v '^\s*$' | head -5)"
line 'bez PHP grešaka i upozorenja u koracima' '' "$ERRS"
# The PHP log of the shop: only the intended fatal error of the test may be new (and its Action Scheduler note).
NEWLOG="$( [ -f "$ERRLOG" ] && tail -c +$(( ERRSTART + 1 )) "$ERRLOG" | grep -E 'connect-by-code|Connect by CODE' | grep -v 'tests/manual/p4/steps.php' | head -5 )"
line 'bez novih PHP grešaka plugina u debug.log izoliranog WordPressa' '' "$NEWLOG"
SHOP_AFTER="$(sbx_shop_digest)"
if [ -n "$SHOP_BEFORE" ]; then
	line 'trgovina netaknuta (licenca, postavke, ključevi, bez testnih tablica; samo čitanje)' "$SHOP_BEFORE" "$SHOP_AFTER"
else
	add "INFO  baza trgovine nije čitljiva (MYSQL_HOME Site shella): usporedba trgovine preskočena (test je ionako ne otvara)"
fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^$'
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
