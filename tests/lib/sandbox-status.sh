#!/usr/bin/env bash
# State of test sandboxes (tests/lib/sandbox.sh), for people and sessions:
#  - reaps sandboxes whose main script is gone (only their recorded, verified processes are stopped);
#  - lists live sandboxes (another run or session: never touched) and the last reports;
#  - reports, without signalling anything, foreign mysqld processes outside Local's run folder (e.g. from
#    older scripts): pid, whether their my.cnf still exists and how much deleted-but-open data they hold.
#
#   bash wp-content/plugins/connect-by-code/tests/lib/sandbox-status.sh

set -uo pipefail
. "$(cd "$(dirname "$0")" && pwd)/sandbox.sh"

sbx_reap
echo "== Aktivni sandboxi ($SBX_ROOT)"
for dir in "$SBX_ROOT"/*.*; do
	[ -f "$dir/.owner" ] || continue
	IFS="$(printf '\t')" read -r owner start name < "$dir/.owner"
	echo "$(basename "$dir"): vlasnik $owner ($start), $(du -sh "$dir" 2>/dev/null | cut -f1), procesa $(grep -c . "$dir/.pids" 2>/dev/null)"
done
echo "== Zadnji izvještaji"
ls -1t "$SBX_ROOT/reports" 2>/dev/null | head -10
echo "== mysqld izvan Local WP-a (samo prikaz, ništa se ne gasi)"
sbx_scan
echo "== Procesi u mapi sandboxa koji više ne postoji (samo prikaz, ništa se ne gasi)"
root="$(cd "$SBX_ROOT" 2>/dev/null && pwd -P)"
for pid in $(ps -ax -o pid= 2>/dev/null); do
	where="$(lsof -a -p "$pid" -d cwd -Fn 2>/dev/null | sed -n 's/^n//p')"
	case "$where" in "$root"/*|"/private$root"/*) ;; *) continue ;; esac
	dir="$(echo "$where" | sed -E 's#^(/private)?'"$root"'/([^/]+).*#\2#')"
	[ -d "$SBX_ROOT/$dir" ] && continue
	echo "pid $pid ppid $(ps -o ppid= -p "$pid" | tr -d ' ') od $(sbx__lstart "$pid"), sandbox $dir (obrisan): $(ps -ww -o command= -p "$pid" | cut -c1-120)"
done
echo "== Slobodan prostor: $(sbx__free_mb "$SBX_ROOT") MB"
