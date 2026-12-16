# An isolated WordPress + WooCommerce for destructive tests (orders, products, stock): its own MySQL
# (sandbox.sh, socket only), its own copy of the WordPress core, wp-config.php, uploads and private
# folders inside $SBX. WooCommerce and this plugin are symlinked from the shop, so the test runs the
# code as it is; the shop's database, options, license and products are never opened.
#
#   . "$PLUGIN/tests/lib/sandbox.sh"
#   . "$PLUGIN/tests/lib/wp-sandbox.sh"
#   sbx_init korak-x
#   sbx_wp_install || exit 1          # $SBX_WP: the site root; sbx_wp ARGS...: WP-CLI on it
#
# Every outgoing HTTP request is blocked (WP_HTTP_BLOCK_EXTERNAL; SBX_WP_ACCESSIBLE names hosts a test with
# the owner's approval may reach, still gated by its own pre_http_request); a test fakes the
# few answers it needs with pre_http_request. WP-Cron is off, so background jobs run only when the test
# runs them.

# sbx_wp ARGS...: WP-CLI on the sandbox site, never on the shop.
sbx_wp() {
	( cd "$SBX" && wp --path="$SBX_WP" "$@" )
}

sbx_wp_install() {
	local plugin shop
	plugin="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
	shop="$(cd "$plugin/../../.." && pwd)"
	SBX_WP="$SBX/wp"

	[ -f "$shop/wp-load.php" ] && [ -d "$shop/wp-content/plugins/woocommerce" ] || { sbx__say "no WordPress with WooCommerce at $shop"; return 1; }

	sbx_mysql_start "${CBC_SBX_WP_POOL:-128M}" && sbx_mysql -e "CREATE DATABASE wp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || return 1

	mkdir -p "$SBX_WP/wp-content/plugins" "$SBX_WP/wp-content/uploads" || return 1
	cp -R "$shop/wp-admin" "$shop/wp-includes" "$SBX_WP/" || return 1
	find "$shop" -maxdepth 1 -name '*.php' ! -name 'wp-config.php' -exec cp {} "$SBX_WP/" \; || return 1
	ln -s "$shop/wp-content/plugins/woocommerce" "$SBX_WP/wp-content/plugins/woocommerce" || return 1
	ln -s "$plugin" "$SBX_WP/wp-content/plugins/connect-by-code" || return 1

	cat > "$SBX_WP/wp-config.php" <<PHP
<?php
define( 'DB_NAME', 'wp' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost:$SBX_MYSQL_SOCK' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', '$(head -c 32 /dev/urandom | base64)' );
define( 'SECURE_AUTH_KEY', '$(head -c 32 /dev/urandom | base64)' );
define( 'LOGGED_IN_KEY', '$(head -c 32 /dev/urandom | base64)' );
define( 'NONCE_KEY', '$(head -c 32 /dev/urandom | base64)' );
define( 'AUTH_SALT', '$(head -c 32 /dev/urandom | base64)' );
define( 'SECURE_AUTH_SALT', '$(head -c 32 /dev/urandom | base64)' );
define( 'LOGGED_IN_SALT', '$(head -c 32 /dev/urandom | base64)' );
define( 'NONCE_SALT', '$(head -c 32 /dev/urandom | base64)' );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DISABLE_WP_CRON', true );
// Supplier calls in an isolated WordPress without any license (never on a shop with one, never in production).
define( 'CBC_TEST_CALLS', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$( [ -n "${SBX_WP_ACCESSIBLE:-}" ] && printf "define( 'WP_ACCESSIBLE_HOSTS', '%s' );" "$SBX_WP_ACCESSIBLE" )
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$SBX/debug.log' );
define( 'WP_DEBUG_DISPLAY', false );
\$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

	sbx_wp core install --url=http://cbc-sandbox.invalid --title=CBC-Sandbox --admin_user=cbc-sandbox \
		--admin_password="$(head -c 18 /dev/urandom | base64)" --admin_email=sandbox@cbc-sandbox.invalid --skip-email >"$SBX/wp-install.log" 2>&1 \
		&& sbx_wp plugin activate woocommerce connect-by-code >>"$SBX/wp-install.log" 2>&1 \
		|| { sbx__say "WordPress install failed: $(tail -c 600 "$SBX/wp-install.log")"; return 1; }
}

# sbx_wp_home URL: the sandbox site's address (the license host comes from it); only the sandbox's options.
sbx_wp_home() {
	sbx_wp option update home "$1" >/dev/null && sbx_wp option update siteurl "$1" >/dev/null
}

# sbx_wp_php [PHP flags...] -- ARGS...: WP-CLI through a chosen PHP command line (memory or time limits of a host)
# on the sandbox site, never on the shop.
sbx_wp_php() {
	local flags=()
	while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do flags+=( "$1" ); shift; done
	shift
	( cd "$SBX" && php "${flags[@]}" "$(command -v wp)" --path="$SBX_WP" "$@" )
}

# sbx_shop_digest: a read-only fingerprint of what tests must never change in the shop: the license option,
# the plugin's settings and known host keys, and no test tables or test placeholders. SELECT only, through the
# MySQL client of the Local site (MYSQL_HOME of the "Site shell"); WordPress of the shop is never loaded.
# Prints nothing when the shop's database cannot be read.
sbx_shop_digest() {
	local plugin config sock db user pass prefix
	plugin="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
	config="$(cd "$plugin/../../.." && pwd)/wp-config.php"
	sock="$(sed -n 's/^socket *= *//p' "${MYSQL_HOME:-/nonexistent}/my.cnf" 2>/dev/null | head -n 1)"
	[ -f "$config" ] && [ -S "$sock" ] || return 0
	db="$(php -r 'preg_match( "/define\(\s*.DB_NAME.\s*,\s*.([^\x27\"]*)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ?? "";' "$config")"
	user="$(php -r 'preg_match( "/define\(\s*.DB_USER.\s*,\s*.([^\x27\"]*)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ?? "";' "$config")"
	pass="$(php -r 'preg_match( "/define\(\s*.DB_PASSWORD.\s*,\s*.([^\x27\"]*)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ?? "";' "$config")"
	prefix="$(php -r 'preg_match( "/\\\$table_prefix\s*=\s*.([A-Za-z0-9_]*)/", file_get_contents( $argv[1] ), $m ); echo $m[1] ?? "wp_";' "$config")"
	MYSQL_PWD="$pass" "${MYSQL_BIN:-$HOME/Library/Application Support/Local/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin}/mysql" --no-defaults -u"$user" --socket="$sock" "$db" -N -B -e "
		SELECT CONCAT_WS( '|',
			( SELECT MD5( IFNULL( GROUP_CONCAT( option_name, '=', MD5( option_value ) ORDER BY option_name SEPARATOR ';' ), '' ) ) FROM ${prefix}options WHERE option_name IN ( 'cbc_hub_site', 'cbc_settings', 'cbc_host_keys', 'cbc_margins', 'cbc_sources' ) ),
			( SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '%cbctest%' ),
			( SELECT COUNT(*) FROM ${prefix}actionscheduler_actions WHERE hook IN ( 'cbc_p3_hold', 'cbc_p4_hold' ) ),
			( SELECT COUNT(*) FROM ${prefix}cbc_hub_connections WHERE id >= 1000000 OR supplier LIKE 'c0000%' ) )" 2>/dev/null
}
