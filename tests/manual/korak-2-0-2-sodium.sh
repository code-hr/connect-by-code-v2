#!/usr/bin/env bash
# Ručna provjera šifriranja bez nativnog sodiuma (2.0.2): isti Crypto u PHP-u s ekstenzijom sodium
# (lokalni PHP) i u PHP-u bez nje (CBC_PHP_NO_SODIUM: PHP CLI ≥ 8.0 bez ekstenzije sodium, pokreće se s -n,
# uz WordPressov sodium_compat). Docker je uklonjen (14. 12. 2026.); svi PHP-ovi Local WP-a imaju sodium
# ugrađen statički, pa bez takvog PHP-a test pada (ne preskače se).
#   1. okruženja: nativno i bez sodiuma (sodium_compat), OpenSSL u oba
#   2. vrijednosti (pristupni podaci): šifrirano u jednom, pročitano u drugom, oba smjera
#   3. datoteke: nativni secretstream ↔ bez sodiuma (defuse/php-encryption), svaki čita oba oblika
#   4. secretstream iz sodium_compat (put bez OpenSSL-a) čita nativni i obrnuto (TAG_MESSAGE = 0)
#   5. oštećena, skraćena i tuđa (druga sol) datoteka nikad se ne prihvaća, prazna datoteka radi
#   6. performanse i memorija bez sodiuma: 100 MB i 400 MB (memory_limit 256M), streaming
# Bez WordPressa i baze: ispitna sol, ništa iz trgovine, bez mreže.
# Pokretanje: bash tests/manual/korak-2-0-2-sodium.sh [--bez-velikih]
set -u
BIG="${1:-}"

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/cbc-sodium.XXXXXX")"
REL="wp-content/plugins/$(basename "$PLUGIN")/tests/crypto-harness.php"
OK=0
FAIL=0
trap 'rm -rf "$WORK"' EXIT

check() {
	if [ "$2" = "$3" ]; then OK=$((OK + 1)); echo "OK   $1"; else FAIL=$((FAIL + 1)); echo "FAIL $1: očekivano [$2], dobiveno [$3]"; fi
}

NOSODIUM="${CBC_PHP_NO_SODIUM:-}"
OFF=()
# CBC_SODIUM_DISABLED=1: approximation without a PHP lacking the extension (R17): the same PHP with every
# sodium_* function disabled (disable_functions), so WordPress's sodium_compat and the plugin's defuse path
# run; the extension's constants stay defined. Not a substitute for a real PHP without sodium before release.
if [ "${CBC_SODIUM_DISABLED:-}" = 1 ]; then
	NOSODIUM="$(command -v php)"
	OFF=(-d "disable_functions=$(php -r 'echo implode(",", get_extension_funcs("sodium") ?: array());')" -d "auto_prepend_file=$PLUGIN/tests/nosodium-prepend.php")
	export CBC_WP_ROOT="$WP_ROOT"
	echo "INFO  aproksimacija: nativne sodium funkcije isključene (disable_functions), konstante ekstenzije ostaju"
fi
if [ -z "$NOSODIUM" ] || ! [ -x "$NOSODIUM" ]; then
	echo "FAIL  nema PHP-a bez ekstenzije sodium: postavi CBC_PHP_NO_SODIUM (provjera nije izvršena)"; exit 1
fi
if [ ${#OFF[@]} -eq 0 ] && [ "$("$NOSODIUM" -n -r 'echo extension_loaded("sodium") ? "da" : "ne";')" != ne ]; then
	echo "FAIL  $NOSODIUM ima ekstenziju sodium (i s -n): provjera bez sodiuma nije moguća"; exit 1
fi

# n: PHP with the sodium extension; c: PHP without it. Paths under the work dir are given as w/<name>.
n() { local s="$1"; shift; php "$WP_ROOT/$REL" "$WP_ROOT" "$WORK" "$s" "${@/#w\//$WORK/}"; }
c() {
	local s="$1"; shift
	CBC_TEST_SALT="${CBC_TEST_SALT:-}" "$NOSODIUM" -n ${OFF[@]+"${OFF[@]}"} -d memory_limit=256M "$WP_ROOT/$REL" "$WP_ROOT" "$WORK" "$s" "${@/#w\//$WORK/}"
}

check 'okruženje s ekstenzijom' 'native|openssl|secretbox' "$(n env)"
check 'okruženje bez ekstenzije (sodium_compat)' 'compat|openssl|secretbox' "$(c env)"

n value-write >/dev/null; c value-write >/dev/null
check 'vrijednost: nativno → bez sodiuma' 'lozinka ščćžđ native' "$(c value-read native)"
check 'vrijednost: bez sodiuma → nativno' 'lozinka ščćžđ compat' "$(n value-read compat)"

head -c 3145728 /dev/urandom > "$WORK/plain"
: > "$WORK/empty"
SUM="$(shasum -a 256 < "$WORK/plain")"
n file-write w/plain >/dev/null; c file-write w/plain >/dev/null
check 'bez sodiuma piše oblik defuse (DEF50200)' 'def50200' "$(head -c 4 "$WORK/plain.compat.enc" | xxd -p)"
check 'nativno: secretstream (nije defuse)' 'da' "$([ "$(head -c 4 "$WORK/plain.native.enc" | xxd -p)" != def50200 ] && echo da || echo ne)"
for pair in "n native" "n compat" "c native" "c compat"; do
	set -- $pair
	r="$($1 file-read "w/plain.$2.enc" w/out-$1-$2)"
	check "datoteka $2 → čita $( [ "$1" = n ] && echo nativno || echo 'bez sodiuma')" "ok $SUM" "$r $(shasum -a 256 < "$WORK/out-$1-$2")"
done

c stream-write >/dev/null; n stream-write >/dev/null
check 'secretstream sodium_compat → nativno' 'ok 65540' "$(n file-read w/stream-compat.enc w/s1) $(wc -c < "$WORK/s1" | tr -d ' ')"
check 'secretstream nativno → sodium_compat' 'ok 65540' "$(c file-read w/stream-native.enc w/s2) $(wc -c < "$WORK/s2" | tr -d ' ')"

for f in native compat; do
	cp "$WORK/plain.$f.enc" "$WORK/bad.$f.enc"
	printf '\x00' | dd of="$WORK/bad.$f.enc" bs=1 seek=1500000 conv=notrunc 2>/dev/null
	head -c 2000000 "$WORK/plain.$f.enc" > "$WORK/cut.$f.enc"
	check "oštećena datoteka ($f) odbijena u oba okruženja" 'fail fail' "$(n file-read "w/bad.$f.enc" w/x) $(c file-read "w/bad.$f.enc" w/x)"
	check "skraćena datoteka ($f) odbijena u oba okruženja" 'fail fail' "$(n file-read "w/cut.$f.enc" w/x) $(c file-read "w/cut.$f.enc" w/x)"
	check "druga sol ($f) odbijena" 'fail fail' "$(CBC_TEST_SALT=druga n file-read "w/plain.$f.enc" w/x) $(CBC_TEST_SALT=druga c file-read "w/plain.$f.enc" w/x)"
done
check 'oštećena datoteka nije ostavila otvoreni tekst izvan izlaza' 'da' "$([ ! -s "$WORK/x" ] || ! cmp -s "$WORK/x" "$WORK/plain" && echo da || echo ne)"

c file-write w/empty >/dev/null; n file-write w/empty >/dev/null
check 'prazna datoteka u oba oblika' 'ok 0 ok 0' "$(n file-read w/empty.compat.enc w/e1) $(wc -c < "$WORK/e1" | tr -d ' ') $(c file-read w/empty.native.enc w/e2) $(wc -c < "$WORK/e2" | tr -d ' ')"

if [ "$BIG" != "--bez-velikih" ]; then
	for mb in 100 400; do
		head -c $((mb * 1048576)) /dev/urandom > "$WORK/big"
		r="$(c bench w/big)"; echo "     $r"
		check "bez sodiuma $mb MB: isti sadržaj, vrh memorije ispod 32 MB" 'compat isto da' "$(echo "$r" | cut -d'|' -f1) $(echo "$r" | cut -d'|' -f6) $(awk -F'|' '{ split($5, a, " "); print ( a[3] + 0 < 32 ) ? "da" : "ne" }' <<< "$r")"
		r="$(n bench w/big)"; echo "     $r"
		rm -f "$WORK/big"
	done
fi

echo
echo "Ukupno: $OK OK, $FAIL FAIL"
[ "$FAIL" -eq 0 ]
