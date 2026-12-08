#!/usr/bin/env bash
# Snimke zaslona admin ekrana za pregled (korak 7).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/screens.sh [izlazna-mapa]
#
# Pokreće se iz Local "Site shell"-a i samo kad je wp_get_environment_type() === 'local'.
# Stvara privremenog administratora sa slučajnom jakom lozinkom (lozinka ide samo kroz varijablu
# okruženja, nikad u argumente naredbe) i briše ga u trap-u, i kad skripta padne ili se prekine.
# Playwright se instalira izvan repozitorija (~/.cache/cbc-screens), pa u pluginu nema package.json
# ni node_modules. Snimke idu u izlaznu mapu (zadano: $TMPDIR/cbc-screens).

set -euo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
OUT="${1:-${TMPDIR:-/tmp}/cbc-screens}"
PW_DIR="${XDG_CACHE_HOME:-$HOME/.cache}/cbc-screens"
PW_VERSION="1.64.1"

wpc() { wp --path="$WP_ROOT" "$@"; }

ENV_TYPE="$(wpc eval 'echo wp_get_environment_type();')"

if [ "$ENV_TYPE" != "local" ]; then
	echo "FAIL  okruženje je '$ENV_TYPE', snimke se rade samo kad je 'local'." >&2
	exit 2
fi

if [ ! -d "$PW_DIR/node_modules/playwright" ]; then
	echo "Instaliram Playwright $PW_VERSION u $PW_DIR ..."
	npm install --prefix "$PW_DIR" --no-audit --no-fund --silent "playwright@$PW_VERSION" >/dev/null
fi

"$PW_DIR/node_modules/.bin/playwright" install chromium >/dev/null

LOGIN="cbc-screens-$(openssl rand -hex 4)"
CBC_PASS="$(openssl rand -base64 36 | tr -d '/+=\n')"
export CBC_PASS

cleanup() {
	wpc user delete "$LOGIN" --yes >/dev/null 2>&1 || true
	# The wizard's supplier and any draft it left; it is saved without an import, so it has no products.
	wpc eval '
		global $wpdb;
		foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"\\_transient\\_cbc\\_wizard\\_%\"" ) as $name ) {
			$token = substr( $name, strlen( "_transient_" . ConnectByCode\Admin\Probe::DRAFT ) );
			$draft = get_transient( ConnectByCode\Admin\Probe::DRAFT . $token );
			if ( is_array( $draft ) && str_starts_with( (string) ( $draft["profile"]["id"] ?? "" ), "test-ui-snimka" ) ) {
				ConnectByCode\Admin\Probe::forget( $token, $draft );
				as_unschedule_all_actions( ConnectByCode\Admin\Probe::HOOK, array( $token ) );
			}
		}
		ConnectByCode\Profile\Profiles::delete( "test-ui-snimka" );
		$wpdb->delete( $wpdb->prefix . "cbc_log", array( "supplier" => "test-ui-snimka" ) );
	' >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

USER_ID="$(wpc user create "$LOGIN" "$LOGIN@example.invalid" --role=administrator --porcelain)"
wpc eval "wp_set_password( getenv( 'CBC_PASS' ), $USER_ID );"

mkdir -p "$OUT"
CBC_USER="$LOGIN" PW_DIR="$PW_DIR" node "$PLUGIN/tests/manual/screens.mjs" "$(wpc option get siteurl)" "$OUT"
