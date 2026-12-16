#!/usr/bin/env bash
# R17 (preostalo za objavu), u izoliranom WordPressu (tests/lib/wp-sandbox.sh); trgovina se ne otvara.
#   A. Shema 23 na postojećoj velikoj trgovini (R17_PHOTOS fotografija Connecta, zadano 200 000): nadogradnja
#      u zahtjevu ne gradi indeks, izgradnja u pozadini po dijelovima (najviše 10 s po pokretanju), prekid
#      SIGKILL-om i nastavak, pretraga tijekom i nakon izgradnje, potpun indeks bez duplikata.
#   B. Odziv tijekom uvoza (R17_N proizvoda, zadano 10 000, pa fotografije): administracija (Postavke),
#      naslovnica, stranica proizvoda i kupovina (Store API, pouzeće) preko php -S (4 radnika) na 127.0.0.1;
#      p50/p95 prije i tijekom opterećenja. Cilj plana (R17): p95 frontenda i kupovine ≤ 20 % ili +100 ms iznad
#      osnovnog (veće od toga), Postavke p95 ≤ 500 ms bez opterećenja.
#   C. Bez nativnog sodiuma (tests/lib/nosodium-php.sh): unakrsno šifriranje vrijednosti i datoteka (nativno ↔
#      sodium_compat/defuse), aktivacija potpisane testne licence, odbijen krivotvoreni potpis, certifikat (.p12)
#      spremljen s vezom. CBC_PHP_NO_SODIUM=PHP izgrađen bez ekstenzije (inače aproksimacija isključenim funkcijama).
#   D. Fatalna greška hostinga usred Db::transaction(): rad transakcije poništen, upis Action Schedulera na
#      gašenju ostaje (uz kontrolu bez ispravka); dio kataloga koji samo prolazi zapise predaje nakon svog vremena.
# Pokretanje iz Local "Site shell": bash tests/manual/korak-r17.sh [A|B|C|D]
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$DIR/../.." && pwd)"
ONLY="${1:-}"
command -v wp >/dev/null 2>&1 || { echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a."; exit 1; }

. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
sbx_init korak-r17
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }

OK=0
FAIL=0
count() {
	echo "$1" | grep -v -E '^(SUMMARY|LOOKUP_MS|RUN|STATE|PRODUCT|PASSWORD)( |$)'
	OK=$((OK + $(echo "$1" | grep -c '^OK')))
	FAIL=$((FAIL + $(echo "$1" | grep -c '^FAIL')))
}
step() {
	local out
	out="$(cd "$SBX" && sbx_wp eval-file "$@" 2>&1)"
	count "$out"
	echo "$out" | grep -q '^SUMMARY' || { echo "FAIL  $(basename "$1") nije završio: $(grep -E 'PHP (Fatal|Warning)' "$SBX/debug.log" | tail -n 1 | cut -c1-300)"; FAIL=$((FAIL + 1)); }
	LAST="$out"
}
check() { if [ "$2" = yes ]; then echo "OK    $1 ($3)"; OK=$((OK + 1)); else echo "FAIL  $1 ($3)"; FAIL=$((FAIL + 1)); fi; }

if [ -z "$ONLY" ] || [ "$ONLY" = A ]; then
	echo "== A. Shema 23 na velikoj trgovini"
	step "$DIR/r17/index.php" seed "${R17_PHOTOS:-200000}"
	step "$DIR/r17/index.php" upgrade
	step "$DIR/r17/index.php" lookup
	BEFORE="$(echo "$LAST" | awk '/^LOOKUP_MS/ { print $2 }')"
	# Batches slowed to 0.2 s (R17_PAUSE, test only): one run killed after 3 s mid build, then runs until done.
	( cd "$SBX" && R17_PAUSE=1 exec wp --path="$SBX_WP" eval-file "$DIR/r17/index.php" run ) >"$SBX/killed.log" 2>&1 &
	KPID=$!
	sbx_track "$KPID" php "eval-file"
	sleep 3
	kill -9 "$KPID" 2>/dev/null
	wait "$KPID" 2>/dev/null
	STATE="$(cd "$SBX" && sbx_wp eval-file "$DIR/r17/index.php" state 2>&1 | grep '^STATE')"
	check 'SIGKILL usred izgradnje: indeks djelomičan, oznaka posla ostaje' "$(echo "$STATE" | grep -q 'nastavak [1-9]' && echo yes || echo no)" "$STATE"
	RUNS=0
	MAX=0
	while [ "$RUNS" -lt 200 ]; do
		out="$(cd "$SBX" && R17_PAUSE=1 sbx_wp eval-file "$DIR/r17/index.php" run 2>&1)"
		line="$(echo "$out" | grep '^RUN ')"
		[ -n "$line" ] || { echo "FAIL  pokretanje izgradnje: $(echo "$out" | tail -n 2)"; FAIL=$((FAIL + 1)); break; }
		RUNS=$((RUNS + 1))
		MAX="$(awk -v a="$MAX" -v b="$(echo "$line" | cut -d' ' -f2)" 'BEGIN { print ( b > a ) ? b : a }')"
		echo "$line" | grep -q gotovo && break
	done
	check 'nastavak u pozadinskim pokretanjima, svako najviše ~10 s' "$(awk -v m="$MAX" -v r="$RUNS" 'BEGIN { print ( m < 11 && r > 1 ) ? "yes" : "no" }')" "$RUNS pokretanja, najdulje $MAX s"
	step "$DIR/r17/index.php" lookup
	AFTER="$(echo "$LAST" | awk '/^LOOKUP_MS/ { print $2 }')"
	echo "INFO  pretraga fotografije: tijekom izgradnje $BEFORE ms, nakon $AFTER ms"
	step "$DIR/r17/index.php" check
	step "$DIR/r17/index.php" again
fi

if [ -z "$ONLY" ] || [ "$ONLY" = C ]; then
	# CBC_PHP_NO_SODIUM: a PHP CLI built without the extension (cbc-release/test-env/php-nosodium); without it
	# the approximation (every sodium_* function disabled, the extension still loaded).
	if [ -n "${CBC_PHP_NO_SODIUM:-}" ]; then
		echo "== C. PHP bez ekstenzije sodium ($CBC_PHP_NO_SODIUM)"
		PREP=(bash "$PLUGIN/tests/lib/php-bin.sh" "$SBX/nosodium" "$CBC_PHP_NO_SODIUM")
	else
		echo "== C. Bez nativnog sodiuma (aproksimacija: sve funkcije sodium_* isključene, sodium_compat u PHP-u)"
		PREP=(bash "$PLUGIN/tests/lib/nosodium-php.sh" "$SBX/nosodium")
	fi
	if "${PREP[@]}" >/dev/null; then
		step "$DIR/r17/nosodium.php" native
		PATH="$SBX/nosodium:$PATH" step "$DIR/r17/nosodium.php" compat
		step "$DIR/r17/nosodium.php" back
	else
		echo "FAIL  PHP bez sodiuma nije pripremljen"; FAIL=$((FAIL + 1))
	fi
fi

if [ -z "$ONLY" ] || [ "$ONLY" = D ]; then
	echo "== D. Prekid hostinga usred transakcije huba i dio koji samo prolazi zapise (nalaz P4)"
	for MODE in control ""; do
		( cd "$SBX" && sbx_wp eval-file "$DIR/r17/slices.php" fatal $MODE >/dev/null 2>&1 )
		step "$DIR/r17/slices.php" check $MODE
	done
	for MODE in control ""; do
		( cd "$SBX" && sbx_wp eval-file "$DIR/r17/slices.php" job $MODE >/dev/null 2>&1 )
		step "$DIR/r17/slices.php" job-check $MODE
	done
	step "$DIR/r17/slices.php" handover
fi

if [ -z "$ONLY" ] || [ "$ONLY" = B ]; then
	echo "== B. Odziv tijekom uvoza"
	mkdir -p "$SBX_WP/wp-content/themes"
	ln -s "$(cd "$PLUGIN/../../themes/twentytwentyfour" && pwd)" "$SBX_WP/wp-content/themes/twentytwentyfour" 2>/dev/null
	step "$DIR/r17/shop.php"
	PRODUCT="$(echo "$LAST" | awk '/^PRODUCT/ { print $2 }')"
	PASS="$(echo "$LAST" | awk '/^PASSWORD/ { print $2 }')"
	PORT=$((20000 + RANDOM % 20000))
	( cd "$SBX_WP" && PHP_CLI_SERVER_WORKERS=4 exec php -d memory_limit=256M -S "127.0.0.1:$PORT" ) >"$SBX/php-server.log" 2>&1 &
	sbx_track $! php "127.0.0.1:$PORT"
	sleep 2
	# The site's own address with the port (cookies and canonical URLs match it); curl resolves it to 127.0.0.1.
	sbx_wp_home "http://cbc-sandbox.invalid:$PORT"
	BASE="http://cbc-sandbox.invalid:$PORT"
	H=(-s --resolve "cbc-sandbox.invalid:$PORT:127.0.0.1")
	URL="$(cd "$SBX" && sbx_wp eval "echo get_permalink( $PRODUCT );" 2>&1)"
	check 'adresa trgovine za mjerenje' "$([[ "$URL" == "$BASE"/* ]] && echo yes || echo no)" "$(echo "$URL" | head -c 300)"
	JAR="$SBX/cookies"
	curl "${H[@]}" -c "$JAR" -o /dev/null "$BASE/wp-login.php"
	curl "${H[@]}" -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "log=cbc-sandbox" --data-urlencode "pwd=$PASS" -d "testcookie=1" "$BASE/wp-login.php"
	code="$(curl "${H[@]}" -b "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/wp-admin/admin.php?page=connect-by-code")"
	check 'prijava administratora u izolirani WordPress' "$([ "${code%% *}" = 200 ] && echo yes || echo no)" "HTTP $code"

	# One timed request of a target; prints seconds, or ERR.
	hit() {
		case "$1" in
			admin) curl "${H[@]}" -b "$JAR" -o /dev/null -w '%{http_code} %{time_total}' "$BASE/wp-admin/admin.php?page=connect-by-code-settings" ;;
			home) curl "${H[@]}" -o /dev/null -w '%{http_code} %{time_total} %{redirect_url}' "$BASE/" ;;
			product) curl "${H[@]}" -o /dev/null -w '%{http_code} %{time_total} %{redirect_url}' "$URL" ;;
			checkout)
				local hd nonce token
				hd="$(curl "${H[@]}" -D - -o /dev/null "$BASE/?rest_route=/wc/store/v1/cart")"
				nonce="$(echo "$hd" | awk -F': ' 'tolower($1) == "nonce" { print $2 }' | tr -d '\r')"
				token="$(echo "$hd" | awk -F': ' 'tolower($1) == "cart-token" { print $2 }' | tr -d '\r')"
				curl "${H[@]}" -o /dev/null -H "Nonce: $nonce" -H "Cart-Token: $token" -H 'Content-Type: application/json' -d "{\"id\":$PRODUCT,\"quantity\":1}" "$BASE/?rest_route=/wc/store/v1/cart/add-item"
				curl "${H[@]}" -o "$SBX/body" -w '%{http_code} %{time_total}' -H "Nonce: $nonce" -H "Cart-Token: $token" -H 'Content-Type: application/json' \
					-d '{"billing_address":{"first_name":"R","last_name":"Test","address_1":"Ulica 1","city":"Zagreb","postcode":"10000","state":"HR-21","country":"HR","email":"r17@cbc-sandbox.invalid","phone":"0911234567"},"payment_method":"cod"}' \
					"$BASE/?rest_route=/wc/store/v1/checkout" ;;
		esac
	}
	# measure LABEL ROUNDS [PHASEFILE PHASE]: per target the p50/p95 in ms; stops early when the phase is over.
	measure() {
		local label="$1" rounds="$2" t r out bad
		for t in admin home product checkout; do : > "$SBX/t-$label-$t"; done
		bad=0
		for r in $(seq 1 "$rounds"); do
			[ -n "${3:-}" ] && [ "$(cat "$SBX/phase" 2>/dev/null)" != "$3" ] && break
			for t in admin home product checkout; do
				rm -f "$SBX/body"; out="$(hit "$t")"
				case "$out" in 200\ *|201\ *) echo "$out" | cut -d' ' -f2 >> "$SBX/t-$label-$t" ;; *) bad=$((bad + 1)); [ "$bad" -le 3 ] && echo "INFO  $label $t: HTTP $out $(head -c 300 "$SBX/body" 2>/dev/null)" ;; esac
			done
		done
		for t in admin home product checkout; do
			sort -n "$SBX/t-$label-$t" | awk -v l="$label" -v t="$t" '{ a[NR] = $1 } END { if (NR == 0) { print "P", l, t, 0, 0, 0; exit } p50 = a[int((NR + 1) / 2)]; p95 = a[int(NR * 0.95 + 0.999)]; printf "P %s %s %d %.0f %.0f\n", l, t, NR, p50 * 1000, p95 * 1000 }'
		done > "$SBX/p-$label"
		awk '{ printf "INFO  odziv %-8s %-9s n=%-3d p50 %5d ms  p95 %5d ms\n", $2, $3, $4, $5, $6 }' "$SBX/p-$label"
		check "odziv $label bez grešaka (HTTP 200/201)" "$([ "$bad" -eq 0 ] && echo yes || echo no)" "$bad neuspjelih"
	}

	measure base "${R17_ROUNDS:-30}"
	( cd "$SBX" && R08_N="${R17_N:-10000}" exec wp --path="$SBX_WP" eval-file "$DIR/r17/load.php" ) >"$SBX/load.log" 2>&1 &
	LPID=$!
	sbx_track "$LPID" php "eval-file"
	while [ "$(cat "$SBX/phase" 2>/dev/null)" != import ]; do sleep 1; kill -0 "$LPID" 2>/dev/null || break; done
	measure import 400 import
	while [ "$(cat "$SBX/phase" 2>/dev/null)" = import ]; do sleep 1; done
	measure photos 400 photos
	wait "$LPID"
	count "$(cat "$SBX/load.log")"
	for phase in import photos; do
		for t in home product checkout; do
			read -r _ _ _ n _ b95 <<< "$(grep " $t " "$SBX/p-base")"
			read -r _ _ _ n2 _ l95 <<< "$(grep " $t " "$SBX/p-$phase")"
			limit="$(awk -v b="$b95" 'BEGIN { x = b * 1.2; y = b + 100; print ( x > y ) ? int(x) : int(y) }')"
			check "cilj plana: $t p95 tijekom $phase ≤ $limit ms" "$([ "$n2" -gt 0 ] && [ "$l95" -le "$limit" ] && echo yes || echo no)" "osnovno $b95 ms, tijekom $l95 ms, n=$n2"
		done
	done
	read -r _ _ _ an _ a95 <<< "$(grep ' admin ' "$SBX/p-base")"
	check 'cilj plana: Postavke p95 ≤ 500 ms bez opterećenja' "$([ "$an" -gt 0 ] && [ "$a95" -le 500 ] && echo yes || echo no)" "$a95 ms, n=$an"
	echo "INFO  narudžbe stvorene mjerenjem: $(sbx_wp wc shop_order list --user=1 --format=count 2>/dev/null || echo ?)"
fi

WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | grep -v 'tests/manual/r17/slices.php' | head -5)"
if [ -z "$WARN" ]; then echo "OK    debug.log bez upozorenja plugina"; OK=$((OK + 1)); else echo "FAIL  debug.log: $WARN"; FAIL=$((FAIL + 1)); fi
echo "UKUPNO ok=$OK fail=$FAIL"
[ "$FAIL" -eq 0 ]
