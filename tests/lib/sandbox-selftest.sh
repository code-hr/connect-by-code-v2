#!/usr/bin/env bash
# Self-test of tests/lib/sandbox.sh: success, failure, PHP error, INT/TERM, timeout, a process that ignores
# SIGTERM, runaway log, low disk (at start and during the run), two parallel instances with their own mysqld,
# a run killed with SIGKILL (watchdog cleans up) and a killed group (next run reaps). Small limits only, its
# own sandbox root, no WordPress, no network; the disk is never filled (the free-space limit is moved instead).
#
#   bash wp-content/plugins/connect-by-code/tests/lib/sandbox-selftest.sh

set -uo pipefail
LIB="$(cd "$(dirname "$0")" && pwd)/sandbox.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/cbc-sbxtest.XXXXXX")"
export CBC_SBX_ROOT="$WORK/root"
export CBC_SBX_INTERVAL=1
export CBC_SBX_MIN_FREE_MB=1024
PHP="${PHP:-$(command -v php || ls "$HOME/Library/Application Support/Local/lightning-services"/php-8*/bin/darwin-arm64/bin/php 2>/dev/null | tail -1)}"
OK=0
FAIL=0
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

check() { if [ "$2" = "$3" ]; then OK=$((OK + 1)); echo "OK    $1: očekivano $2, dobiveno $3"; else FAIL=$((FAIL + 1)); echo "FAIL  $1: očekivano $2, dobiveno $3"; fi; }

# A case script: sources the library, then BODY. It copies its registry to $WORK/<case>.pids for checks.
make_case() {
	cat > "$WORK/$1.sh" <<EOF
. "$LIB"
sbx_init $1
snap() { cp "\$SBX/.pids" "$WORK/$1.pids"; echo "\$SBX" > "$WORK/$1.dir"; }
$2
EOF
}
run_case() { bash "$WORK/$1.sh" >"$WORK/$1.out" 2>&1; echo $?; }

# Every recorded process of a case is gone (same pid and start time).
alive() {
	local n=0 pid start rest
	[ -f "$WORK/$1.pids" ] || { echo "no-registry"; return; }
	while IFS="$(printf '\t')" read -r pid start rest; do
		[ -n "$pid" ] || continue
		[ "$(ps -p "$pid" -o lstart= 2>/dev/null | sed 's/^ *//;s/ *$//')" = "$start" ] && n=$((n + 1))
	done < "$WORK/$1.pids"
	echo "$n"
}
gone() { [ -d "$(cat "$WORK/$1.dir" 2>/dev/null)" ] && echo kept || echo removed; }
reports() { ls "$CBC_SBX_ROOT/reports" 2>/dev/null | grep -c "^$1\." ; }
wait_for() { local i; for i in $(seq 1 "${2:-150}"); do [ -e "$1" ] && return 0; sleep 0.2; done; return 1; }

echo "== 1. Uspjeh: mysqld, servis, izlaz 0"
make_case ok '
sbx_mysql_start 32M || exit 9
sbx_mysql -N -e "CREATE DATABASE t; SELECT @@log_bin" > "'"$WORK"'/ok.logbin"
ls "$SBX/db" | grep -c "^binlog" > "'"$WORK"'/ok.binlogs"
sleep 300 & sbx_track $! sleeper
snap
exit 0'
check 'izlazni kod' 0 "$(run_case ok)"
check 'binary log isključen (@@log_bin)' 0 "$(tr -d ' \n' < "$WORK/ok.logbin")"
check 'binlog datoteke u datadiru' 0 "$(tr -d ' \n' < "$WORK/ok.binlogs")"
check 'zaostali procesi' 0 "$(alive ok)"
check 'privremena mapa' removed "$(gone ok)"
check 'izvještaj samo kod greške' 0 "$(reports ok)"

echo "== 2. Neuspjeh testa i PHP greška"
make_case fail 'sleep 300 & sbx_track $! sleeper
snap
exit 3'
check 'izlazni kod' 3 "$(run_case fail)"
check 'zaostali procesi' 0 "$(alive fail)"
check 'privremena mapa' removed "$(gone fail)"
check 'izvještaj s razlogom' 1 "$(grep -l 'exit 3' "$CBC_SBX_ROOT"/reports/fail.* 2>/dev/null | wc -l | tr -d ' ')"
make_case php 'sleep 300 & sbx_track $! sleeper
snap
"'"$PHP"'" -r "cbc_no_such_function();" >"$SBX/php.err" 2>&1
exit $?'
check 'izlazni kod PHP greške' 255 "$(run_case php)"
check 'zaostali procesi' 0 "$(alive php)"
check 'PHP greška sačuvana u izvještaju' 1 "$(grep -l 'cbc_no_such_function' "$CBC_SBX_ROOT"/reports/php.* 2>/dev/null | wc -l | tr -d ' ')"

echo "== 3. Prekid signalom (TERM, INT) usred testa, uz mysqld"
for sig in TERM INT; do
	make_case "sig$sig" 'sbx_mysql_start 32M || exit 9
snap
: > "'"$WORK"'/sig'"$sig"'.ready"
sleep 300 & wait $!'
	# Job control: a foreground run gets Ctrl-C; a plain background job would have SIGINT ignored by bash.
	set -m
	bash "$WORK/sig$sig.sh" >"$WORK/sig$sig.out" 2>&1 &
	P=$!
	set +m
	wait_for "$WORK/sig$sig.ready" 300
	kill -"$sig" "$P"
	wait "$P"
	RC=$?
	[ "$sig" = TERM ] && check 'izlazni kod (TERM)' 143 "$RC"
	[ "$sig" = INT ] && check 'izlazni kod (INT)' 130 "$RC"
	check "zaostali procesi ($sig, uključujući mysqld)" 0 "$(alive "sig$sig")"
	check "privremena mapa ($sig)" removed "$(gone "sig$sig")"
done

echo "== 4. Timeout (3 s) dok test čeka u prednjem procesu"
make_case slow 'snap
sleep 120'
S=$(date +%s)
check 'izlazni kod' 143 "$(CBC_SBX_TIMEOUT=3 run_case slow)"
check 'prekinut prije 30 s' yes "$([ $(( $(date +%s) - S )) -lt 30 ] && echo yes || echo no)"
check 'razlog u izvještaju' 1 "$(grep -l 'timeout: more than 3 s' "$CBC_SBX_ROOT"/reports/slow.* 2>/dev/null | wc -l | tr -d ' ')"
check 'privremena mapa' removed "$(gone slow)"

echo "== 5. Proces koji ignorira SIGTERM (grace 1 s)"
make_case stubborn 'perl -e "\$SIG{TERM} = q(IGNORE); sleep 300" & sbx_track $! stubborn perl 1
snap
exit 0'
check 'izlazni kod' 0 "$(run_case stubborn)"
check 'zaostali procesi (SIGKILL samo vlastitog)' 0 "$(alive stubborn)"
check 'SIGKILL zabilježen u izlazu' 1 "$(grep -c 'did not stop within 1 s' "$WORK/stubborn.out")"

echo "== 6. Nekontrolirani rast loga (granica 5 MB)"
make_case runaway '( while :; do echo "[ERROR] Unable to open ./#innodb_redo/#ib_redo126"; done ) > "$SBX/runaway.log" 2>/dev/null & sbx_track $! writer
snap
sleep 120'
check 'izlazni kod' 143 "$(CBC_SBX_MAX_LOG_MB=5 run_case runaway)"
check 'zaostali procesi' 0 "$(alive runaway)"
check 'razlog u izvještaju' 1 "$(grep -l 'log over 5 MB' "$CBC_SBX_ROOT"/reports/runaway.* 2>/dev/null | wc -l | tr -d ' ')"
check 'kraj loga sačuvan, najviše 64 KB' yes "$(R=$(ls "$CBC_SBX_ROOT"/reports/runaway.* | head -1); [ "$(stat -f %z "$R")" -lt 200000 ] && grep -q 'ib_redo126' "$R" && echo yes || echo no)"
check 'privremena mapa' removed "$(gone runaway)"

echo "== 7. Slobodan prostor"
make_case nodisk 'snap; exit 0'
check 'premalo prostora pri pokretanju: test se ne pokreće' 2 "$(CBC_SBX_MIN_FREE_MB=999999999 run_case nodisk)"
check 'nije stvorena mapa' 0 "$(ls -d "$CBC_SBX_ROOT"/nodisk.* 2>/dev/null | wc -l | tr -d ' ')"
FREE=$(df -Pk "$WORK" | awk 'NR==2 { printf "%d", $4 / 1024 }')
make_case lowdisk 'snap
sleep 3
dd if=/dev/zero of="$SBX/fill.bin" bs=1m count=64 2>/dev/null
sleep 60'
check 'prostor padne tijekom testa (prag = slobodno − 16 MB, upis 64 MB)' 143 "$(CBC_SBX_MIN_FREE_MB=$((FREE - 16)) run_case lowdisk)"
check 'razlog u izvještaju' 1 "$(grep -l 'free disk under' "$CBC_SBX_ROOT"/reports/lowdisk.* 2>/dev/null | wc -l | tr -d ' ')"
check 'privremena mapa' removed "$(gone lowdisk)"

echo "== 8. Dvije instance istodobno, svaka sa svojim mysqld"
for n in a b; do
	make_case "two$n" 'sbx_mysql_start 32M || exit 9
sbx_mysql -N -e "SELECT @@socket" > "'"$WORK"'/two'"$n"'.sock"
snap
: > "'"$WORK"'/two'"$n"'.ready"
for i in $(seq 1 300); do [ -e "'"$WORK"'/two.go" ] && break; sleep 0.2; done
sbx_mysql -N -e "SELECT 1" > "'"$WORK"'/two'"$n"'.after"
exit 0'
	bash "$WORK/two$n.sh" >"$WORK/two$n.out" 2>&1 &
	eval "P$n=\$!"
done
wait_for "$WORK/twoa.ready" 300
wait_for "$WORK/twob.ready" 300
check 'različiti socketi' yes "$([ "$(cat "$WORK/twoa.sock")" != "$(cat "$WORK/twob.sock")" ] && echo yes || echo no)"
: > "$WORK/two.go"
wait "$Pa"; RA=$?
wait "$Pb"; RB=$?
check 'izlazni kodovi' '0 0' "$RA $RB"
check 'obje baze radile do kraja' '1 1' "$(tr -d '\n' < "$WORK/twoa.after") $(tr -d '\n' < "$WORK/twob.after")"
check 'zaostali procesi' '0 0' "$(alive twoa) $(alive twob)"

echo "== 9. SIGKILL glavne skripte: watchdog čisti"
make_case killed 'sbx_mysql_start 32M || exit 9
snap
: > "'"$WORK"'/killed.ready"
sleep 300'
bash "$WORK/killed.sh" >"$WORK/killed.out" 2>&1 &
P=$!
wait_for "$WORK/killed.ready" 300
kill -KILL "$P"
for _ in $(seq 1 120); do [ "$(alive killed)" = 0 ] && [ "$(gone killed)" = removed ] && break; sleep 0.5; done
check 'zaostali procesi (mysqld i ostali)' 0 "$(alive killed)"
check 'privremena mapa' removed "$(gone killed)"
check 'izvještaj' 1 "$(grep -l 'owner killed' "$CBC_SBX_ROOT"/reports/killed.* 2>/dev/null | wc -l | tr -d ' ')"

echo "== 10. Ubijena cijela grupa (i watchdog): sljedeće pokretanje čisti ostatke"
make_case group 'sbx_mysql_start 32M || exit 9
snap
: > "'"$WORK"'/group.ready"
sleep 300'
bash "$WORK/group.sh" >"$WORK/group.out" 2>&1 &
P=$!
wait_for "$WORK/group.ready" 300
WD=$(awk -F '\t' '$4 == "watchdog" { print $1 }' "$WORK/group.pids")
SL=$(pgrep -P "$P" sleep)
kill -KILL "$WD" "$P" $SL
sleep 1
check 'mysqld ostao bez vlasnika (simulacija)' 1 "$(alive group)"
check 'mapa ostala' kept "$(gone group)"
make_case next 'snap; exit 0'
check 'novo pokretanje' 0 "$(run_case next)"
check 'stari mysqld ugašen' 0 "$(alive group)"
check 'stara mapa uklonjena' removed "$(gone group)"
check 'izvještaj o ostacima' 1 "$(grep -l 'stale: owner' "$CBC_SBX_ROOT"/reports/group.* 2>/dev/null | wc -l | tr -d ' ')"

echo "== 11. Tuđi živi sandbox se ne dira"
make_case live 'snap
: > "'"$WORK"'/live.ready"
for i in $(seq 1 300); do [ -e "'"$WORK"'/live.go" ] && break; sleep 0.2; done
exit 0'
bash "$WORK/live.sh" >"$WORK/live.out" 2>&1 &
P=$!
wait_for "$WORK/live.ready" 300
make_case other 'snap; exit 0'
run_case other >/dev/null
check 'živi sandbox ostaje' kept "$(gone live)"
: > "$WORK/live.go"
wait "$P"
check 'zatim se sam uredno čisti' removed "$(gone live)"

echo "== 12. Paralelno: jedna instanca prekorači granicu loga, druga (s mysqld) radi do kraja"
make_case par1 'sbx_mysql_start 32M || exit 9
snap
: > "'"$WORK"'/par1.ready"
for i in $(seq 1 600); do [ -e "'"$WORK"'/par.go" ] && break; sleep 0.2; done
sbx_mysql -N -e "SELECT 1" > "'"$WORK"'/par1.after"
exit 0'
make_case par2 'snap
( while :; do echo "[ERROR] redo"; done ) > "$SBX/runaway.log" 2>/dev/null & sbx_track $! writer
sleep 120'
bash "$WORK/par1.sh" >"$WORK/par1.out" 2>&1 &
P1=$!
wait_for "$WORK/par1.ready" 300
CBC_SBX_MAX_LOG_MB=5 bash "$WORK/par2.sh" >"$WORK/par2.out" 2>&1
R2=$?
check 'instanca s rastom loga prekinuta' 143 "$R2"
check 'njezini procesi ugašeni' 0 "$(alive par2)"
check 'druga instanca i njezin mysqld i dalje rade' 2 "$(alive par1)"
: > "$WORK/par.go"
wait "$P1"
check 'druga instanca uspješno završava' "0 1" "$? $(tr -d '\n' < "$WORK/par1.after")"
check 'zatim nema njezinih procesa' 0 "$(alive par1)"

echo "== 13. Proces koji preživi gašenje: test ne smije biti uspješan"
make_case survive 'perl -e "\$SIG{TERM} = q(IGNORE); sleep 300" & sbx_track $! stubborn perl 1
STUB=$!
snap
# Simulation: this one process reports itself alive even after SIGKILL (a process the kernel will not reap).
eval "sbx__is_real () $(declare -f sbx__is | tail -n +2)"
sbx__is() { [ "$1" = "$STUB" ] && return 0; sbx__is_real "$@"; }
echo "SVE OK: 1 OK, 0 FAIL"
exit 0'
RC=$(run_case survive)
check 'izlazni kod 1 unatoč „SVE OK” skripte' 1 "$RC"
check 'FAIL ispisan nakon sažetka' 1 "$(grep -c '^FAIL  sandbox survive: vlastiti procesi nisu ugašeni' "$WORK/survive.out")"
S_DIR=$(cat "$WORK/survive.dir")
PID_S=$(awk -F '\t' '$4 == "stubborn" { print $1 }' "$WORK/survive.pids")
kill -KILL "$PID_S" 2>/dev/null
rm -rf "$S_DIR"

echo "== 14. php -S s radnicima (PHP_CLI_SERVER_WORKERS): nijedan radnik ne ostaje (nalaz 16. 12.)"
for how in end master; do
	PORT_W=$((20000 + RANDOM % 20000))
	make_case "workers-$how" "( cd \"\$SBX\" && PHP_CLI_SERVER_WORKERS=4 exec php -S 127.0.0.1:$PORT_W -t \"\$SBX\" ) >\"\$SBX/s.log\" 2>&1 &
sbx_track \$! php-server 127.0.0.1:$PORT_W
snap
for i in \$(seq 1 50); do [ \"\$(pgrep -P \$! | wc -l | tr -d ' ')\" -ge 4 ] && break; sleep 0.1; done
pgrep -P \$! | wc -l | tr -d ' ' > \"$WORK/workers-$how.count\"
[ $how = master ] && kill -TERM \$! && sleep 1
exit 0"
	check "izlazni kod ($how)" 0 "$(run_case "workers-$how")"
	check "radnici pokrenuti ($how)" 4 "$(tr -d '\n' < "$WORK/workers-$how.count")"
	sleep 1
	check "nijedan php -S tog porta nakon kraja ($([ $how = end ] && echo 'uredno gašenje' || echo 'glavni proces umro prije gašenja'))" 0 "$(ps -axww -o command= | grep -F "127.0.0.1:$PORT_W" | grep -vc grep)"
done

LEFT=$(ps -axww -o command= | grep -F "$WORK" | grep -vc grep)
check 'nijedan proces ne spominje mapu samotesta' 0 "$LEFT"
check 'nijedna mapa sandboxa nije ostala' 0 "$(ls -d "$CBC_SBX_ROOT"/*.* 2>/dev/null | wc -l | tr -d ' ')"

if [ "$FAIL" -eq 0 ]; then echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"; exit 0; fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"; exit 1
