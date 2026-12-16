# Shared sandbox for test scripts that start their own processes (MySQL, php -S, SFTP/FTP servers).
# Source it from bash (3.2+) in the main script, never in a subshell:
#
#   . "$PLUGIN/tests/lib/sandbox.sh"
#   sbx_init korak-x                 # $SBX: own temp folder; traps; watchdog; stale sandboxes reaped
#   sbx_mysql_start 128M             # own mysqld on a socket ($SBX_MYSQL_SOCK), no TCP, no binary log
#   php -S 127.0.0.1:$PORT ... & sbx_track $! php-server "127.0.0.1:$PORT"
#
# Guarantees (incident 14. 12. 2026.: mysqld kept running after its data folder was deleted and wrote
# "Unable to open ./#innodb_redo/..." into a deleted error.log at ~30 MB/s until the disk was full):
#  - every process the test starts is recorded (pid, start time, identifying text); only a process whose
#    pid, start time and command line still match is ever signalled, so a reused pid is never touched;
#  - shutdown: SIGTERM, wait until the process is really gone (not its socket), SIGKILL only for a
#    verified own process after the grace period; files are deleted only after every process is gone,
#    otherwise the folder stays and the run fails loudly;
#  - cleanup on success, failure, PHP error, exit, INT/TERM/HUP/QUIT, and from the watchdog when the main
#    script is killed with SIGKILL; leftovers of killed runs are reaped on the next sbx_init (any script);
#  - watchdog: total time, size of any log, size of the folder and free disk space; on a breach it stops
#    the services, the test's own child processes and the script, and the normal cleanup follows;
#  - diagnostics survive: on failure or abort the reason, the registry and the tail of every log go to
#    $CBC_SBX_ROOT/reports/ before the folder is removed (CBC_SBX_KEEP=1 keeps the stopped folder).
#
# Limits (environment, all optional): CBC_SBX_TIMEOUT seconds (7200), CBC_SBX_MAX_LOG_MB per log file (512),
# CBC_SBX_MAX_MB for the folder (30720), CBC_SBX_MIN_FREE_MB free disk (20480), CBC_SBX_FILE_MAX_MB hard
# size of any file a service writes (8192, ulimit), CBC_SBX_INTERVAL watchdog seconds (2),
# CBC_SBX_ROOT (${TMPDIR}/cbc-sandbox). No global kill: nothing outside the registry is ever signalled.

SBX=""
SBX_ROOT="${CBC_SBX_ROOT:-${TMPDIR:-/tmp}}"
case "${CBC_SBX_ROOT:-}" in '') SBX_ROOT="${SBX_ROOT%/}/cbc-sandbox" ;; esac
SBX_ROOT="${SBX_ROOT%/}"
SBX_NAME=""
SBX_OWNER=""
SBX_WATCHDOG=""
SBX_MYSQL_SOCK=""
SBX_DONE=""

sbx__say() { echo "SANDBOX $*" >&2; }
sbx__lstart() { ps -p "$1" -o lstart= 2>/dev/null | sed 's/^ *//;s/ *$//'; }
sbx__now() { date +%s; }
sbx__free_mb() { df -Pk "$1" 2>/dev/null | awk 'NR==2 { printf "%d", $4 / 1024 }'; }

# True only while the very process that was recorded is alive: same pid, same start time, and (when given)
# the identifying text still in its full command line.
sbx__is() {
	local pid="$1" start="$2" match="${3:-}" now
	now="$(sbx__lstart "$pid")"
	[ -n "$now" ] && [ "$now" = "$start" ] || return 1
	[ -z "$match" ] && return 0
	ps -ww -p "$pid" -o command= 2>/dev/null | grep -qF -- "$match"
}

# Record a process of this test: sbx_track PID LABEL [MATCH] [GRACE_SECONDS].
# MATCH is text that must stay in its command line (for mysqld the path of its my.cnf).
sbx_track() {
	local pid="$1" label="$2" match="${3:-}" grace="${4:-10}" start
	start="$(sbx__lstart "$pid")"
	if [ -z "$start" ]; then
		sbx__say "process $label ($pid) ended before it could be recorded"
		return 1
	fi
	printf '%s\t%s\t%s\t%s\t%s\n' "$pid" "$start" "$grace" "$label" "$match" >> "$SBX/.pids"
}

# Stop one recorded process and then its descendants (php -S with PHP_CLI_SERVER_WORKERS leaves its workers
# behind with parent 1 otherwise): each descendant is noted with its start time before the signal and stopped
# the same way only while that pid still has that start time. Returns 1 if any survives.
sbx__stop() {
	local pid="$1" start="$2" grace="$3" label="$4" match="$5" kids k rc=0
	if ! sbx__is "$pid" "$start" "$match"; then
		sbx__strays "$label" "$match" "$grace"
		return
	fi
	kids="$(for k in $(sbx__tree "$pid"); do printf '%s %s\n' "$k" "$(sbx__lstart "$k" | tr ' ' '_')"; done)"
	sbx__stop_one "$pid" "$start" "$grace" "$label" "$match" || rc=1
	while read -r k start; do
		[ -n "$k" ] && [ -n "$start" ] || continue
		sbx__stop_one "$k" "$(echo "$start" | tr '_' ' ')" "$grace" "$label (podproces)" "" || rc=1
	done <<KIDS
$kids
KIDS
	sbx__strays "$label" "$match" "$grace" || rc=1
	return $rc
}

# Children left with parent 1 when their process ended before the cleanup (php -S workers outlive their
# master): stopped only when the command still contains the recorded MATCH (its port) and the working
# folder is inside this sandbox's folder, so nothing outside the test is ever signalled.
sbx__strays() {
	local label="$1" match="$2" grace="$3" dir p cwd rc=0
	[ -n "$match" ] || return 0
	dir="$(cd "${SBX__CUR:-$SBX}" 2>/dev/null && pwd -P)" || return 0
	for p in $(ps -ax -o pid=,ppid= 2>/dev/null | awk '$2 == 1 { print $1 }'); do
		ps -ww -p "$p" -o command= 2>/dev/null | grep -qF -- "$match" || continue
		cwd="$(lsof -a -p "$p" -d cwd -Fn 2>/dev/null | sed -n 's/^n//p')"
		case "$cwd" in "$dir"|"$dir"/*) ;; *) continue ;; esac
		sbx__stop_one "$p" "$(sbx__lstart "$p")" "$grace" "$label (zaostali podproces)" "$match" || rc=1
	done
	return $rc
}

# Stop one process: SIGTERM, wait until gone, SIGKILL after GRACE. Returns 1 if it survives.
sbx__stop_one() {
	local pid="$1" start="$2" grace="$3" label="$4" match="$5" ticks
	sbx__is "$pid" "$start" "$match" || return 0
	kill -TERM "$pid" 2>/dev/null
	ticks=$(( grace * 5 ))
	while [ "$ticks" -gt 0 ] && sbx__is "$pid" "$start" "$match"; do sleep 0.2; ticks=$(( ticks - 1 )); done
	sbx__is "$pid" "$start" "$match" || return 0
	sbx__say "$label ($pid) did not stop within ${grace} s after SIGTERM: SIGKILL (own, verified process)"
	echo "SIGKILL $label $pid after ${grace} s" >> "${SBX__CUR:-$SBX}/sandbox.killed" 2>/dev/null
	kill -KILL "$pid" 2>/dev/null
	ticks=25
	while [ "$ticks" -gt 0 ] && sbx__is "$pid" "$start" "$match"; do sleep 0.2; ticks=$(( ticks - 1 )); done
	if sbx__is "$pid" "$start" "$match"; then
		sbx__say "$label ($pid) is still running after SIGKILL"
		return 1
	fi
	return 0
}

# Stop every recorded process of folder DIR, newest first, except pid SKIP. Returns 1 if any survives.
sbx__stop_all() {
	local dir="$1" skip="${2:-}" rc=0 pid start grace label match
	[ -f "$dir/.pids" ] || return 0
	SBX__CUR="$dir"
	while IFS="$(printf '\t')" read -r pid start grace label match; do
		[ -n "$pid" ] || continue
		[ "$pid" = "$skip" ] && continue
		sbx__stop "$pid" "$start" "$grace" "$label" "$match" || rc=1
	done <<EOF
$(awk '{ l[NR] = $0 } END { for ( i = NR; i > 0; i-- ) print l[i] }' "$dir/.pids")
EOF
	return $rc
}

# All descendants of a pid (children first walk), excluding the subtree of pid SKIP.
sbx__tree() {
	local child
	for child in $(pgrep -P "$1" 2>/dev/null); do
		[ "$child" = "${2:-}" ] && continue
		sbx__tree "$child" "${2:-}"
		echo "$child"
	done
}

# Keep diagnostics before a folder is removed: reason, registry, tail of every log (64 KB each).
sbx__report() {
	local dir="$1" why="$2" name report f
	name="$(basename "$dir")"
	mkdir -p "$SBX_ROOT/reports" 2>/dev/null || return 0
	report="$SBX_ROOT/reports/${name}-$(date +%Y%m%d-%H%M%S).txt"
	{
		echo "sandbox: $dir"
		echo "reason:  $why"
		echo "time:    $(date)"
		[ -f "$dir/.owner" ] && echo "owner:   $(cat "$dir/.owner")"
		[ -f "$dir/.abort" ] && echo "abort:   $(cat "$dir/.abort")"
		echo "== processes (pid, start, grace, label, match)"
		cat "$dir/.pids" 2>/dev/null
		find "$dir" -maxdepth 3 -type f \( -name '*.log' -o -name '*.err' -o -name '*.out' -o -name '*.killed' \) 2>/dev/null | while read -r f; do
			echo "== $f ($(stat -f %z "$f" 2>/dev/null) B), last 64 KB"
			tail -c 65536 "$f" 2>/dev/null
			echo
		done
	} > "$report" 2>/dev/null
	ls -1t "$SBX_ROOT/reports" 2>/dev/null | tail -n +101 | while read -r f; do rm -f "$SBX_ROOT/reports/$f"; done
	echo "$report"
}

# Remove a stopped folder; never while one of its processes is alive.
sbx__remove() {
	local dir="$1"
	if ! sbx__stop_all "$dir" "${2:-}"; then
		sbx__say "processes of $dir still run: folder kept, nothing deleted"
		return 1
	fi
	rm -rf "$dir"
}

# Leftovers of runs whose main script is gone (SIGKILL, closed terminal, crashed session): stop their
# recorded processes and remove the folder. A live owner (another run, another session) is never touched.
sbx_reap() {
	local dir owner start name report
	[ -d "$SBX_ROOT" ] || return 0
	for dir in "$SBX_ROOT"/*.*; do
		[ -d "$dir" ] && [ -f "$dir/.owner" ] || continue
		IFS="$(printf '\t')" read -r owner start name < "$dir/.owner"
		sbx__is "$owner" "$start" && continue
		# A cleanup that was itself killed leaves its mark: older than 10 minutes means nobody is on it.
		[ -n "$(find "$dir/.reaping" -maxdepth 0 -mmin +10 2>/dev/null)" ] && rmdir "$dir/.reaping" 2>/dev/null
		mkdir "$dir/.reaping" 2>/dev/null || continue
		report="$(sbx__report "$dir" "stale: owner $owner is gone")"
		if sbx__remove "$dir"; then
			sbx__say "reaped stale sandbox $dir (report: $report)"
		else
			rmdir "$dir/.reaping" 2>/dev/null
		fi
	done
}

# Report only: mysqld processes that are not Local's and whose my.cnf is gone or that hold deleted files.
# Never signalled from here (they are not in any registry); stop them by pid after checking them yourself.
sbx_scan() {
	local pid ppid cmd cnf deleted state
	ps -axww -o pid=,ppid=,command= 2>/dev/null | grep -E '[m]ysqld .*--defaults-file=' | while read -r pid ppid cmd; do
		case "$cmd" in *"/Local/run/"*) continue ;; esac
		cnf="$(echo "$cmd" | sed -E 's/.*--defaults-file=(.*my\.cnf).*/\1/')"
		deleted="$(lsof -a -p "$pid" +L1 2>/dev/null | awk 'NR > 1 { s += $7 } END { printf "%d", s / 1048576 }')"
		state="my.cnf present"
		[ -f "$cnf" ] || state="my.cnf MISSING"
		echo "pid $pid ppid $ppid, $state, deleted-open ${deleted:-0} MB: $cnf"
	done
}

sbx__abort() {
	local why="$1" p
	[ -f "$SBX/.abort" ] && return 0
	echo "$why" > "$SBX/.abort"
	sbx__say "ABORT $SBX_NAME: $why"
	sbx__stop_all "$SBX" "$SBX_WATCHDOG"
	for p in $(sbx__tree "$SBX_OWNER" "$SBX_WATCHDOG"); do kill -TERM "$p" 2>/dev/null; done
	kill -TERM "$SBX_OWNER" 2>/dev/null
}

sbx__watch() {
	local owner_start="$1" began interval limit_log limit_dir min_free timeout big used free i
	trap - EXIT INT TERM HUP QUIT
	# A background subshell of bash 3.2 has no own $BASHPID: take it from the registry the owner writes.
	for i in $(seq 1 50); do
		SBX_WATCHDOG="$(awk -F '\t' '$4 == "watchdog" { print $1 }' "$SBX/.pids" 2>/dev/null)"
		[ -n "$SBX_WATCHDOG" ] && break
		sleep 0.1
	done
	began="$(sbx__now)"
	interval="${CBC_SBX_INTERVAL:-2}"
	limit_log="${CBC_SBX_MAX_LOG_MB:-512}"
	limit_dir="${CBC_SBX_MAX_MB:-30720}"
	min_free="${CBC_SBX_MIN_FREE_MB:-20480}"
	timeout="${CBC_SBX_TIMEOUT:-7200}"
	while :; do
		sleep "$interval"
		[ -d "$SBX" ] || exit 0
		if ! sbx__is "$SBX_OWNER" "$owner_start"; then
			# The main script died without its cleanup (SIGKILL): clean up for it.
			[ -d "$SBX" ] || exit 0
			mkdir "$SBX/.reaping" 2>/dev/null || exit 0
			sbx__report "$SBX" "owner killed, cleaned by watchdog" >/dev/null
			sbx__remove "$SBX" "$SBX_WATCHDOG" || rmdir "$SBX/.reaping" 2>/dev/null
			exit 0
		fi
		[ -f "$SBX/.abort" ] && continue
		if [ $(( $(sbx__now) - began )) -gt "$timeout" ]; then
			sbx__abort "timeout: more than $timeout s"
			continue
		fi
		big="$(find "$SBX" -type f \( -name '*.log' -o -name '*.err' -o -name '*.out' \) -size +"${limit_log}"M 2>/dev/null | head -1)"
		if [ -n "$big" ]; then
			sbx__abort "log over $limit_log MB: $big"
			continue
		fi
		used="$(du -sk "$SBX" 2>/dev/null | awk '{ printf "%d", $1 / 1024 }')"
		if [ "${used:-0}" -gt "$limit_dir" ]; then
			sbx__abort "sandbox over $limit_dir MB: $used MB"
			continue
		fi
		free="$(sbx__free_mb "$SBX")"
		if [ -n "$free" ] && [ "$free" -lt "$min_free" ]; then
			sbx__abort "free disk under $min_free MB: $free MB"
		fi
	done
}

sbx__on_signal() {
	echo "signal $1" >> "$SBX/.signal" 2>/dev/null
	exit "$2"
}

sbx__on_exit() {
	local rc=$? report why
	[ -n "$SBX_DONE" ] && return
	SBX_DONE=1
	trap '' INT TERM HUP QUIT
	[ -d "$SBX" ] || exit "$rc"
	mkdir "$SBX/.reaping" 2>/dev/null
	if [ "$(type -t sbx_on_exit_hook)" = "function" ]; then sbx_on_exit_hook; fi
	why=""
	[ -f "$SBX/.abort" ] && why="aborted: $(cat "$SBX/.abort")"
	[ -f "$SBX/.signal" ] && why="${why:+$why; }$(tr '\n' ' ' < "$SBX/.signal")"
	[ "$rc" -ne 0 ] && why="${why:+$why; }exit $rc"
	# A run is never successful while one of its processes lives or its folder stays: FAIL on stdout too,
	# after the script's own summary, and exit 1.
	if ! sbx__stop_all "$SBX"; then
		report="$(sbx__report "$SBX" "${why:-exit 0}; processes survive")"
		echo "FAIL  sandbox $SBX_NAME: vlastiti procesi nisu ugašeni, mapa zadržana: $SBX (izvještaj: $report)"
		exit 1
	fi
	if [ -n "$why" ]; then
		report="$(sbx__report "$SBX" "$why")"
		sbx__say "$SBX_NAME ended with: $why (report: $report)"
		[ "$rc" -eq 0 ] && rc=1
	fi
	if [ -n "${CBC_SBX_KEEP:-}" ]; then
		rmdir "$SBX/.reaping" 2>/dev/null
		: > "$SBX/.kept"
		sbx__say "kept (all processes stopped): $SBX"
	else
		rm -rf "$SBX"
		if [ -e "$SBX" ]; then
			echo "FAIL  sandbox $SBX_NAME: privremena mapa nije obrisana: $SBX"
			rc=1
		fi
	fi
	exit "$rc"
}

# sbx_init NAME: reap leftovers, check disk, create $SBX, install traps, start the watchdog.
sbx_init() {
	local free
	SBX_NAME="$1"
	mkdir -p "$SBX_ROOT/reports" || { sbx__say "cannot create $SBX_ROOT"; exit 2; }
	sbx_reap
	free="$(sbx__free_mb "$SBX_ROOT")"
	if [ -n "$free" ] && [ "$free" -lt "${CBC_SBX_MIN_FREE_MB:-20480}" ]; then
		sbx__say "FAIL free disk $free MB is under ${CBC_SBX_MIN_FREE_MB:-20480} MB: test not started"
		exit 2
	fi
	SBX="$(mktemp -d "$SBX_ROOT/$SBX_NAME.XXXXXX")" || exit 2
	SBX_OWNER=$$
	printf '%s\t%s\t%s\n' "$SBX_OWNER" "$(sbx__lstart "$SBX_OWNER")" "$SBX_NAME" > "$SBX/.owner"
	: > "$SBX/.pids"
	trap sbx__on_exit EXIT
	trap 'sbx__on_signal INT 130' INT
	trap 'sbx__on_signal TERM 143' TERM
	trap 'sbx__on_signal HUP 129' HUP
	trap 'sbx__on_signal QUIT 131' QUIT
	# Own process group: survives a kill of the test's group and then cleans up for it.
	set -m
	sbx__watch "$(sbx__lstart "$SBX_OWNER")" </dev/null >/dev/null 2>>"$SBX/watchdog.err" &
	SBX_WATCHDOG=$!
	set +m
	sbx_track "$SBX_WATCHDOG" watchdog "" 2
}

# sbx_mysql_start [BUFFER_POOL]: throwaway mysqld in $SBX/db on a socket only, without a binary log.
sbx_mysql_start() {
	local bin="${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}"
	local pid i fsize
	SBX_MYSQL_SOCK="$SBX/mysql.sock"
	if [ "${#SBX_MYSQL_SOCK}" -gt 100 ]; then
		sbx__say "socket path too long (${#SBX_MYSQL_SOCK}): set CBC_SBX_ROOT to a shorter folder"
		return 1
	fi
	cat > "$SBX/my.cnf" <<CNF
[mysqld]
datadir=$SBX/db
skip-networking
socket=$SBX_MYSQL_SOCK
mysqlx=OFF
pid-file=$SBX/mysqld.pid
log-error=$SBX/mysql-error.log
skip-log-bin
innodb_buffer_pool_size=${1:-128M}
CNF
	fsize=$(( ${CBC_SBX_FILE_MAX_MB:-8192} * 1024 ))
	( ulimit -f "$fsize"; exec "$bin/mysqld" --defaults-file="$SBX/my.cnf" --initialize-insecure ) >"$SBX/mysql-init.out" 2>&1 || {
		sbx__say "mysqld --initialize failed: $(tail -c 400 "$SBX/mysql-error.log" 2>/dev/null)"
		return 1
	}
	( ulimit -f "$fsize"; exec "$bin/mysqld" --defaults-file="$SBX/my.cnf" ) >>"$SBX/mysql-init.out" 2>&1 &
	pid=$!
	sbx_track "$pid" mysqld "$SBX/my.cnf" 60 || return 1
	for i in $(seq 1 120); do
		[ -S "$SBX_MYSQL_SOCK" ] && sbx_mysql -e 'SELECT 1' >/dev/null 2>&1 && return 0
		kill -0 "$pid" 2>/dev/null || break
		sleep 0.5
	done
	sbx__say "mysqld did not start: $(tail -c 400 "$SBX/mysql-error.log" 2>/dev/null)"
	return 1
}

# sbx_mysql ARGS...: client for the sandbox server (root, no password, no user defaults).
sbx_mysql() {
	env -u MYSQL_PWD -u MYSQL_HOST "${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}/mysql" --no-defaults -uroot --socket="$SBX_MYSQL_SOCK" "$@"
}
