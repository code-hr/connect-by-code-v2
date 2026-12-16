#!/usr/bin/env bash
# Ručna provjera učitavanja datoteke izvoza iz V1 (Postavke → Napredno → Uvezi konfiguraciju iz V1, 2.0.2)
# kroz stvarni HTTP zahtjev na admin-post.php, isti obrazac kao preglednik (multipart, cbc_v1_file, cbc_keep):
#   1. bez datoteke → „Odaberi datoteku izvoza iz V1.”
#   2. datoteka koja nije izvoz → poruka formata (datoteka je stigla do provjere)
#   3. izvoz ove instalacije za drugu domenu → „Datoteka nije za ovu domenu.”
#   4. ispravan izvoz ove domene → pregled (preusmjeravanje cbc_v1=preview), zatim „Odustani” briše pregled
#   5. datoteka veća od upload_max_filesize (zaseban PHP poslužitelj samo na 127.0.0.1 s 1 KB) → poruka s granicom i kodom 1
#   6. obrazac: multipart, ime polja, granica veličine u opisu
# Testni administrator (cbc-test-upload) i njegov pregled uklanjaju se na kraju; ništa se ne uvozi i ne sinkronizira.
# Pokretanje iz Site shell-a: bash wp-content/plugins/connect-by-code/tests/manual/korak-migracija-upload.sh
set -u

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/cbc-upload.XXXXXX")"
PORT=18673
SERVER=""
OK=0
FAIL=0

cleanup() {
	[ -n "$SERVER" ] && { kill "$SERVER"; wait "$SERVER"; } 2>/dev/null
	( cd "$WP_ROOT" && wp eval '
		$u = get_user_by( "login", "cbc-test-upload" );
		if ( $u ) {
			delete_transient( "cbc_v1_import_" . $u->ID );
			delete_transient( "cbc_settings_error_" . $u->ID );
			require_once ABSPATH . "wp-admin/includes/user.php";
			wp_delete_user( $u->ID );
		}' >/dev/null 2>&1 )
	rm -rf "$WORK"
}
trap cleanup EXIT

check() {
	if [ "$2" = "$3" ]; then
		OK=$((OK + 1)); echo "OK   $1"
	else
		FAIL=$((FAIL + 1)); echo "FAIL $1: očekivano [$2], dobiveno [$3]"
	fi
}

cd "$WP_ROOT" || exit 1
export CBC_WORK="$WORK"

# Test administrator, a session, its cookies and the plugin nonce of that session; sealed test files.
wp eval '
	use ConnectByCode\Migration\Bundle;
	$w  = getenv( "CBC_WORK" );
	$id = username_exists( "cbc-test-upload" ) ?: wp_insert_user( array( "user_login" => "cbc-test-upload", "user_pass" => wp_generate_password( 32 ), "user_email" => "cbc-test-upload@example.invalid", "role" => "administrator" ) );
	$exp   = time() + HOUR_IN_SECONDS;
	$token = WP_Session_Tokens::get_instance( $id )->create( $exp );
	$auth  = wp_generate_auth_cookie( $id, $exp, "auth", $token );
	$in    = wp_generate_auth_cookie( $id, $exp, "logged_in", $token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $in;
	wp_set_current_user( $id );
	file_put_contents( "$w/cookie", AUTH_COOKIE . "=" . rawurlencode( $auth ) . "; " . LOGGED_IN_COOKIE . "=" . rawurlencode( $in ) );
	file_put_contents( "$w/nonce", wp_create_nonce( "cbc_admin" ) );
	file_put_contents( "$w/url", admin_url( "admin-post.php" ) );
	file_put_contents( "$w/limit", size_format( 1024 ) );
	$key  = Bundle::key( wp_salt( "auth" ) );
	$host = (string) wp_parse_url( home_url( "/" ), PHP_URL_HOST );
	file_put_contents( "$w/good.cbc", Bundle::seal( array( "host" => $host ), $key ) );
	file_put_contents( "$w/other.cbc", Bundle::seal( array( "host" => "drugi.example" ), $key ) );
	file_put_contents( "$w/big.cbc", Bundle::seal( array( "host" => $host, "pad" => str_repeat( "x", 4096 ) ), $key ) );
	file_put_contents( "$w/plain.cbc", "nije izvoz" );
' 2>&1 | grep -v "^$" && { echo "FAIL priprema"; exit 1; }

COOKIE="$(cat "$WORK/cookie")"
NONCE="$(cat "$WORK/nonce")"
URL="$(cat "$WORK/url")"

# One preview request as admin.js sends it (FormData + cbc_keep); prints "<status> <message or redirect>".
send() {
	local url="$1"; shift
	curl -s -o "$WORK/out" -w '%{http_code}' -H "Cookie: $COOKIE" \
		--form-string action=cbc_v1_preview --form-string cbc_nonce="$NONCE" --form-string cbc_keep=1 "$@" "$url" > "$WORK/code"
	php -r '$j = json_decode( (string) file_get_contents( $argv[1] ), true ); echo trim( file_get_contents( $argv[2] ) ), " ", is_array( $j ) ? ( $j["data"]["message"] ?? $j["data"]["redirect"] ?? "-" ) : "nije JSON";' "$WORK/out" "$WORK/code"
}

r="$(send "$URL")"
check 'bez datoteke: 400 i poruka o odabiru' '400 Odaberi datoteku izvoza iz V1.' "$r"

r="$(send "$URL" -F "cbc_v1_file=@$WORK/plain.cbc;type=application/octet-stream")"
check 'datoteka koja nije izvoz stiže do provjere formata' '400 Datoteka nije izvoz za V2 ili je starijeg oblika.' "$r"

r="$(send "$URL" -F "cbc_v1_file=@$WORK/other.cbc;type=application/octet-stream")"
check 'izvoz za drugu domenu: provjera domene' '400 Datoteka nije za ovu domenu.' "$r"

r="$(send "$URL" -F "cbc_v1_file=@$WORK/good.cbc;filename=cbc-v2-shop.code.hr.cbc;type=application/octet-stream")"
preview=ne; [[ "$r" == *cbc_v1=preview* ]] && preview=da
check 'ispravan izvoz: 200 i pregled (cbc_v1=preview)' '200 da' "${r%% *} $preview"
stored="$(wp eval 'echo get_transient( "cbc_v1_import_" . get_user_by( "login", "cbc-test-upload" )->ID ) ? "da" : "ne";' 2>/dev/null)"
check 'pregled spremljen samo za testnog korisnika' 'da' "$stored"
curl -s -o /dev/null -H "Cookie: $COOKIE" --form-string action=cbc_v1_cancel --form-string cbc_nonce="$NONCE" --form-string cbc_keep=1 "$URL"
stored="$(wp eval 'echo get_transient( "cbc_v1_import_" . get_user_by( "login", "cbc-test-upload" )->ID ) ? "da" : "ne";' 2>/dev/null)"
check '„Odustani” briše pregled' 'ne' "$stored"

# Hosting with a small upload_max_filesize: the same WordPress through PHP's own server on 127.0.0.1.
php -d upload_max_filesize=1K -d post_max_size=8M -S "127.0.0.1:$PORT" -t "$WP_ROOT" > "$WORK/server.log" 2>&1 &
SERVER=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null "http://127.0.0.1:$PORT/wp-admin/admin-post.php" && break; sleep 0.5; done
r="$(send "http://127.0.0.1:$PORT/wp-admin/admin-post.php" -F "cbc_v1_file=@$WORK/big.cbc;type=application/octet-stream")"
check 'veća od upload_max_filesize: granica hostinga i PHP kod 1' "400 Datoteka je veća od najveće veličine prijenosa na ovom hostingu ($(cat "$WORK/limit")). Povećaj upload_max_filesize i post_max_size u PHP postavkama hostinga i učitaj je ponovno. (PHP greška prijenosa 1)" "$r"

# The form as the browser gets it.
form="$(wp eval '
	wp_set_current_user( get_user_by( "login", "cbc-test-upload" )->ID );
	$cbc_admin = true;
	ob_start(); include CBC_PATH . "templates/partials/v1-import.php"; $h = ob_get_clean();
	echo ( str_contains( $h, "enctype=\"multipart/form-data\"" ) ? "multipart" : "-" ), "|",
		( str_contains( $h, "type=\"file\" name=\"cbc_v1_file\"" ) ? "cbc_v1_file" : "-" ), "|",
		( str_contains( $h, "value=\"cbc_v1_preview\" data-cbc-keep" ) ? "keep" : "-" ), "|",
		( str_contains( $h, esc_html( size_format( wp_max_upload_size() ) ) ) ? "granica" : "-" );
' 2>/dev/null)"
check 'obrazac: multipart, polje cbc_v1_file, cbc_keep, granica veličine' 'multipart|cbc_v1_file|keep|granica' "$form"

echo
echo "Ukupno: $OK OK, $FAIL FAIL"
[ "$FAIL" -eq 0 ]
