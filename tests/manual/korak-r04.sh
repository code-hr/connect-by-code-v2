#!/usr/bin/env bash
# R04: every source field listed and mappable (registry, paths, normalization, price list). Run from Local "Site shell" (needs wp and PHP of the shop).
# Everything runs in an isolated WordPress + WooCommerce (tests/lib/wp-sandbox.sh): its own MySQL on a
# socket, its own wp-config and uploads; the shop's database, license, products and jobs are never opened.
# No HTTP leaves the sandbox: the license is signed by a test key, supplier files are served in-process.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r04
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

# R04g: fields of item details at the first connection (R04_ONLY_ITEMS=1: only what they need).
items() {
	local out jsdom="${XDG_CACHE_HOME:-$HOME/.cache}/cbc-jsdom"
	step "$DIR/r04/items.php"
	step "$DIR/r04/items.php" kill-prep
	# The queue runner dies with SIGKILL during the ItemData request (the process kills itself).
	out="$(sbx_wp eval-file "$DIR/r04/items.php" kill-run 2>&1)"
	if echo "$out" | grep -q 'NOT KILLED'; then echo "FAIL  prekid: proces nije ubijen"; FAIL=$((FAIL + 1)); else echo "OK    prekid: proces ubijen (SIGKILL) tijekom zahtjeva ItemData"; OK=$((OK + 1)); fi
	step "$DIR/r04/items.php" kill-check
	step "$DIR/r04/items.php" js-prep
	if [ -d "$jsdom/node_modules/jsdom" ] && command -v node >/dev/null 2>&1; then
		out="$(node "$DIR/r04/items-js.cjs" "$SBX/r04g-js" "$PLUGIN" "$jsdom" 2>&1)"
		echo "$out" | grep -v '^SUMMARY '
		OK=$((OK + $(echo "$out" | grep -c '^OK')))
		FAIL=$((FAIL + $(echo "$out" | grep -c '^FAIL')))
		echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  items-js.cjs nije završio"; FAIL=$((FAIL + 1)); }
	else
		echo "FAIL  jsdom nije u $jsdom (ili nema node): JS provjera čarobnjaka nije izvršena"; FAIL=$((FAIL + 1))
	fi
}

if [ -n "${R04_ONLY_ITEMS:-}" ]; then
	step "$DIR/r04/scenarios.php"
	items
elif [ -z "${R04_ONLY_TARGETS:-}" ]; then
	step "$DIR/r04/scenarios.php"
	step "$DIR/r04/mapping.php"
	step "$DIR/r04/details.php"
	step "$DIR/r04/sample.php"
	items
	[ -n "${R04_ONLY_SCENARIOS:-}" ] || step "$DIR/r04/measure.php"
fi

# R04e: the registry of WooCommerce destinations. The sandbox (never the shop) gets the shop's Croatian
# translations, ACF and YITH Brands (symlinked, activated only here) and a mu-plugin with an ACF field
# group, registered product meta and a hidden taxonomy; then the same checks with the Business rights,
# with the Pro rights (no ACF, meta, taxonomies) and with ACF switched off.
if [ -z "${R04_ONLY_SCENARIOS:-}" ] && [ -z "${R04_ONLY_ITEMS:-}" ]; then
	SHOP_CONTENT="$(cd "$PLUGIN/../.." && pwd)"
	ln -s "$SHOP_CONTENT/languages" "$SBX_WP/wp-content/languages"
	for p in advanced-custom-fields yith-woocommerce-brands-add-on; do
		ln -s "$SHOP_CONTENT/plugins/$p" "$SBX_WP/wp-content/plugins/$p"
	done
	mkdir -p "$SBX_WP/wp-content/mu-plugins"
	cp "$DIR/r04/targets-mu.php" "$SBX_WP/wp-content/mu-plugins/cbc-r04e.php"
	sbx_wp option update WPLANG hr >/dev/null 2>&1
	sbx_wp plugin activate advanced-custom-fields yith-woocommerce-brands-add-on >"$SBX/r04e-plugins.log" 2>&1 \
		|| { echo "FAIL  ACF i YITH Brands nisu uključeni u izoliranom WordPressu: $(tail -c 300 "$SBX/r04e-plugins.log")"; FAIL=$((FAIL + 1)); }
	step "$DIR/r04/targets.php" business
	step "$DIR/r04/targets.php" pro
	sbx_wp plugin deactivate advanced-custom-fields >>"$SBX/r04e-plugins.log" 2>&1
	step "$DIR/r04/targets.php" off
fi

# The plugin's own warnings in the sandbox log (WordPress core notices of the theme-less site are not ours).
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -5)"
if [ -z "$WARN" ]; then
	echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1))
else
	echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1))
fi

echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
