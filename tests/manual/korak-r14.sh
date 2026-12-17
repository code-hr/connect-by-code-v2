#!/usr/bin/env bash
# R14: real statuses, counters and admin response. Run from Local "Site shell".
# Everything in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh); no supplier, no network.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r14
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }

OUT="$(sbx_wp eval-file "$DIR/r14/status.php" 2>&1)"
echo "$OUT" | grep -v '^SUMMARY '
OK=$(echo "$OUT" | grep -c '^OK')
FAIL=$(echo "$OUT" | grep -c '^FAIL')
echo "$OUT" | grep -q '^SUMMARY' || { echo "FAIL  status.php nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-400)"; FAIL=$((FAIL + 1)); }

# The distribution archive of the working tree (a temporary index, no commit): only the plugin's code.
TMPIDX="$SBX/index"
cp "$PLUGIN/.git/index" "$TMPIDX" 2>/dev/null
GIT_INDEX_FILE="$TMPIDX" git -C "$PLUGIN" add -A . >/dev/null 2>&1
TREE="$(GIT_INDEX_FILE="$TMPIDX" git -C "$PLUGIN" write-tree)"
git -C "$PLUGIN" archive --worktree-attributes --format=tar --prefix=connect-by-code/ "$TREE" | tar -t > "$SBX/zip.txt"
TOP="$(cut -d/ -f2 "$SBX/zip.txt" | sort -u | tr '\n' ' ')"
# vendor/README.md stays: the licenses of the bundled libraries (phpseclib, defuse; R18-FINAL keeps only the root README out).
BAD="$(grep -Ei '/(tests|central|docs|bin|profiles|\.claude|\.vscode)/|\.md$|\.p12$|\.pfx$|\.key$|\.env|wp-config|fixtures|\.sql$' "$SBX/zip.txt" | grep -v '^connect-by-code/vendor/README\.md$' | head -5 | tr '\n' ' ')"
if [ -z "$BAD" ] && [ "$TOP" = " assets connect-by-code.php includes templates uninstall.php vendor " ]; then
	echo "OK    distribucijski ZIP: samo kod plugina ($(wc -l < "$SBX/zip.txt" | tr -d ' ') datoteka; bez testova, centralnog koda, dokumentacije i tajni)"; OK=$((OK + 1))
else
	echo "FAIL  distribucijski ZIP: vrh '$TOP', nedopušteno '$BAD'"; FAIL=$((FAIL + 1))
fi

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
