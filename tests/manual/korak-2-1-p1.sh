#!/usr/bin/env bash
# Ručna provjera 2.1.0, faza P1 (V1 0.5.24 kao baza, licenca i ažuriranja V2, lokalni Hub, start preko V2 2.0):
#
#  1  baza: verzija 2.1.0; templates i assets jednaki V1 0.5.24 osim popisanih datoteka koje su namjerno
#     mijenjali R04–R16 (6 tekstova P4 prisutno); adresa Huba samo u Migration/class-v1-hub.php (R16); nema
#     debug bloka agent_log; Updater i Crypto jednaki V2 2.0.2;
#  2  licenca (lažirani HTTP, testni par ključeva): potpisani odgovor daje V1 ograničenja iz prava (Starter,
#     Pro, Business neograničeno); krivi potpis i drugi host odbijeni; promjena prava zapisuje log V1 i
#     pokreće cbc_plan_changed samo kad se prava promijene; istek, nepostojeći ključ; pauzirani dobavljači
#     (Slots) ostaju nakon provjere; opcija V1 (ključ uz Hub token) prelazi i provjerava se odmah, V1 token ostaje uz ključ (R16);
#     prikaz stranice Licenca s V1 ključevima;
#  3  lokalni Hub: health, dobavljači, site, događaji; ostalo jasna greška; nijedan HTTP zahtjev osim licence;
#  4  sve administratorske stranice se iscrtavaju bez PHP upozorenja plugina;
#  5  start preko V2 2.0 (u transakciji baze, vraćeno): V1 postavke se vraćaju iz cbc_settings_v1, V2 postavke
#     i zadaci se čuvaju u cbc_v2_kept, V2 tablice i profili ostaju, samo jednom; V1 zadaci ostaju.
#
# Sve radi u izoliranom WordPressu (tests/lib/wp-sandbox.sh: vlastiti MySQL na socketu, kopija jezgre,
# WooCommerce i plugin povezani); baza, licenca, opcije, poslovi i proizvodi trgovine se nikad ne otvaraju.
# Na kraju se trgovina samo čitanjem (MySQL SELECT) uspoređuje sa stanjem na početku.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-2-1-p1.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
V1_REPO="${CBC_V1_PATH:-/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code}"
V1_COMMIT=97e4531
BACKUP="/Users/Robert/Local Sites/cbc-release/backup-v2-2.0.2-pre-2.1.0/plugin"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

STARTED=$(date +%s)
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-2-1-p1
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
WORK="$SBX"

OUT=""
line() { if [ "$2" = "$3" ]; then OUT="$OUT
OK    $1: očekivano $2, dobiveno $3"; else OUT="$OUT
FAIL  $1: očekivano $2, dobiveno $3"; fi; }

# A shop that ran V2 2.0 before (section 5): its V2 links table, profiles and V1 settings kept aside, in the sandbox only.
sbx_wp eval 'global $wpdb; $wpdb->query( "CREATE TABLE {$wpdb->prefix}cbc_links ( id bigint unsigned NOT NULL AUTO_INCREMENT, supplier varchar(64) NOT NULL, sku varchar(191) NOT NULL, product_id bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id) )" ); $wpdb->query( "INSERT INTO {$wpdb->prefix}cbc_links (supplier, sku, product_id) VALUES (\"test-p1\", \"P1-1\", 0), (\"test-p1\", \"P1-2\", 0)" ); update_option( "cbc_profiles", array( "test-p1" => array( "name" => "Test P1", "sources" => array() ) ), false );' >/dev/null || { echo "FAIL  priprema stanja V2 2.0 u sandboxu"; exit 1; }
SNAP='global $wpdb; echo wp_json_encode( array( "settings" => get_option( "cbc_settings" ), "v1" => get_option( "cbc_settings_v1" ), "kept" => get_option( "cbc_v2_kept" ), "schema" => get_option( "cbc_schema_version" ), "profiles" => md5( (string) wp_json_encode( get_option( "cbc_profiles" ) ) ), "links" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_links" ), "jobs" => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE \"cbc\\_%\" AND status = \"pending\"" ) ) );'
sbx_wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_logs" );' > "$WORK/log-id"

# 1. The base.
OUT="== 1. Baza"
line 'verzija' '2.1.0|2.1.0' "$(sed -n "s/^ \* Version: *//p" "$PLUGIN/connect-by-code.php")|$(sed -n "s/^define( 'CBC_VERSION', '\(.*\)' );/\1/p" "$PLUGIN/connect-by-code.php")"
if [ -d "$V1_REPO/.git" ]; then
	mkdir -p "$WORK/v1" && git -C "$V1_REPO" archive "$V1_COMMIT" templates assets | tar -x -C "$WORK/v1"
	# P4: texts that named the Hub's server, changed on purpose (exactly these; any other difference fails).
	php -r '
		$v1  = $argv[1] . "/templates/";
		$all = array(
			"page-overview.php"  => array(
				"Radnik na serveru stoji. Poslovi čekaju dok se ne pokrene." => "Pozadinski zadaci trgovine kasne. Poslovi čekaju dok se ne pokrenu.",
				">Server povezan<" => ">Sinkronizacija radi<",
			),
			"page-settings.php"  => array(
				"s vezama i katalozima na serveru," => "s vezama i preuzetim katalozima,",
				"odlaze trajno i trgovina se odspaja od servera." => "odlaze trajno i licenca se odspaja od ove trgovine.",
			),
			"wizard/step-2.php"  => array( "Pristupni podaci putuju šifriranom vezom na server Connect by CODE. Tamo se čuvaju šifrirani" => "Pristupni podaci ostaju u ovoj trgovini. Čuvaju se šifrirani" ),
			"wizard/step-5.php"  => array( "Ovo se sprema na server Connect by CODE." => "Ovo se sprema u ovu trgovinu." ),
		);
		foreach ( $all as $file => $pairs ) {
			$text = file_get_contents( $v1 . $file );
			foreach ( $pairs as $from => $to ) {
				if ( 1 !== substr_count( $text, $from ) ) {
					exit( 1 );
				}
				$text = str_replace( $from, $to, $text );
			}
			file_put_contents( $v1 . $file, $text );
		}
	' "$WORK/v1" || OUT="$OUT
FAIL  P4 tekstovi u V1 predlošcima nisu pronađeni"
	# Later steps changed these files on purpose (MASTER PLAN): R04b/R04d mapping by sources (wizard.js,
	# _wizard.scss, _tab-fields.scss, compiled CSS), R06 catalog notice (page-supplier), R11/R14 schedule and
	# status (sync/tab-schedule, partial-import-progress, import.js, page-overview, supplier/tab-overview),
	# R13a admin-only license, settings and logs (page-license, page-settings, page-logs, admin.js), R16 move card
	# (page-settings), R04e targets (step-5). Every other file must still be V1 0.5.24 byte for byte, and the six
	# P4 texts must still stand in the changed ones.
	CHANGED_OK="assets/css/_wizard.scss assets/css/admin.css assets/css/admin.css.map assets/css/supplier/_tab-fields.scss assets/js/admin.js assets/js/import.js assets/js/wizard.js templates/page-license.php templates/page-logs.php templates/page-overview.php templates/page-settings.php templates/page-supplier.php templates/partial-import-progress.php templates/supplier/tab-overview.php templates/sync/tab-schedule.php templates/wizard/step-5.php"
	CHANGED="$( { diff -rq "$WORK/v1/templates" "$PLUGIN/templates"; diff -rq "$WORK/v1/assets" "$PLUGIN/assets"; } 2>&1 | sed -n "s#^Files $WORK/v1/\([^ ]*\) and .* differ\$#\1#p; s#^Only in \(.*\): \(.*\)\$#only:\1/\2#p" | sed "s#$PLUGIN/##; s#$WORK/v1/##" | sort | tr '\n' ' ' | sed 's/ $//')"
	line 'templates i assets: jednaki V1 0.5.24 osim datoteka koje su namjerno mijenjali koraci R04–R16' "$CHANGED_OK" "$CHANGED"
	P4_TEXTS=0
	for t in "Pozadinski zadaci trgovine kasne. Poslovi čekaju dok se ne pokrenu.|page-overview.php" ">Sinkronizacija radi<|page-overview.php" "s vezama i preuzetim katalozima,|page-settings.php" "odlaze trajno i licenca se odspaja od ove trgovine.|page-settings.php" "Pristupni podaci ostaju u ovoj trgovini. Čuvaju se šifrirani|wizard/step-2.php" "Ovo se sprema u ovu trgovinu.|wizard/step-5.php"; do
		grep -qF -- "${t%|*}" "$PLUGIN/templates/${t##*|}" && P4_TEXTS=$((P4_TEXTS + 1))
	done
	line 'šest namjernih P4 tekstova (bez servera Huba) u predlošcima' '6' "$P4_TEXTS"
else
	OUT="$OUT
INFO  V1 repozitorij nije dostupan ($V1_REPO): usporedba templates/assets preskočena"
fi
# R16: only the one-time move from the old hub (Migration\V1_Hub: GET /v1/site/export with the V1 token) may name it.
line 'nema adrese Huba, CBC_HUB_URL ni tokena u kodu (osim jednokratnog prijenosa R16, Migration/class-v1-hub.php)' '0|3' "$(grep -rnE "defined\( 'CBC_HUB_URL'|'https://hub\.code\.hr'|Bearer|License::token" "$PLUGIN/includes" "$PLUGIN/templates" | grep -vc '/includes/Migration/class-v1-hub.php:')|$(grep -cE "defined\( 'CBC_HUB_URL'|'https://hub\.code\.hr'|Bearer" "$PLUGIN/includes/Migration/class-v1-hub.php")"
line 'nema debug bloka agent_log' '0' "$(grep -rn "agent_log\|debug-fcfce3" "$PLUGIN/includes" | wc -l | tr -d ' ')"
line 'Hub_Client ne šalje HTTP' '0' "$(grep -cE "wp_remote|Requests::" "$PLUGIN/includes/Hub/class-hub-client.php" "$PLUGIN/includes/Hub/class-local-hub.php" | awk -F: '{s+=$2} END {print s}')"
if [ -d "$BACKUP" ]; then
	line 'Updater i Crypto jednaki V2 2.0.2' 'isto' "$(cmp -s "$BACKUP/includes/Update/class-updater.php" "$PLUGIN/includes/Update/class-updater.php" && cmp -s "$BACKUP/includes/Support/class-crypto.php" "$PLUGIN/includes/Support/class-crypto.php" && echo isto || echo razlika)"
fi

cat > "$WORK/p1.php" <<'PHP'
<?php
use ConnectByCode\Admin\Admin;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Slots;

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn( $v ) => $v ? 'da' : 'ne';

$pair   = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
define( 'CBC_LICENSE_PUBLIC_KEY', sodium_bin2base64( sodium_crypto_sign_publickey( $pair ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
define( 'CBC_LICENSE_URL', 'https://lic.cbc-test.example' );

$host   = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
$plans  = array(
	'starter'  => array( 'suppliers' => 1, 'shared' => false, 'offers' => false, 'brand_margin' => false, 'article_margin' => false, 'acf' => false, 'meta' => false, 'taxonomies' => false ),
	'pro'      => array( 'suppliers' => 2, 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => false, 'acf' => false, 'meta' => false, 'taxonomies' => false ),
	'business' => array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true ),
);
$answer = null;
$sent   = array();
$other  = array();
$signed = static function ( string $key, string $plan, array $more = array() ) use ( $secret, $host, $plans ): array {
	$rights = array_merge( $plans[ $plan ], $more['rights'] ?? array() );
	$body   = array_merge( array( 'ok' => true, 'plan' => $plan, 'lifetime' => false, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active', 'issued_at' => time() ), $more, array( 'rights' => $rights ) );
	$text   = License::text( $key, $more['_host'] ?? $host, $plan, $rights, false, (int) $body['expires_at'], (int) $body['issued_at'] );
	$body['signature_v2'] = sodium_bin2base64( sodium_crypto_sign_detached( $text, $more['_secret'] ?? $secret ), SODIUM_BASE64_VARIANT_ORIGINAL );
	unset( $body['_host'], $body['_secret'] );
	return array( 200, $body );
};
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$answer, &$sent, &$other ) {
		if ( 'lic.cbc-test.example' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			$other[] = $url;
			return new \WP_Error( 'http_request_failed', 'CBC test P1: bez HTTP zahtjeva' );
		}
		$sent = $args['body'] ?? array();
		if ( null === $answer ) {
			return new \WP_Error( 'http_request_failed', 'nedostupan' );
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $answer[1] ), 'response' => array( 'code' => $answer[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
// Plan changes settle offers and prices in V1 (Offers, Repricer): counted here, nothing queued.
remove_all_actions( 'cbc_plan_changed' );
$changed = 0;
add_action( 'cbc_plan_changed', static function () use ( &$changed ) { ++$changed; } );
$code   = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$limits = static fn() => implode( '/', array( License::plan(), Slots::limit(), $yn( Slots::free() ), $yn( License::allows_brand_margin() ), $yn( License::allows_article_margin() ), $yn( License::allows_ean() ), $yn( License::allows_offers() ), $yn( License::allows_acf() ) . $yn( License::allows_plugin_taxonomies() ) ) );
$logged = static function ( string $event ) use ( $args ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_logs WHERE id > %d AND event = %s", (int) $args[0], $event ) );
};

echo "== 2. Licenca\n";
$key = 'CC-TEST-P100-0001';
foreach ( array( 'starter' => 'starter/1/da/ne/ne/ne/ne/nene', 'pro' => 'pro/2/da/da/ne/da/da/nene', 'business' => 'business/0/da/da/da/da/da/dada' ) as $plan => $want ) {
	$answer = $signed( $key, $plan );
	delete_option( 'cbc_hub_site' );
	$check( "{$plan}: aktivacija i V1 ograničenja (plan, Slots::limit 0 = neograničeno, slobodno mjesto, marža brenda/artikla, isti EAN, pobjednik, ACF/taksonomije)", "ok|{$want}", $code( License::connect( $key ) ) . '|' . $limits() );
}
$check( 'aktivacija zapisuje license.ok u V1 log', 'da', $yn( $logged( 'license.ok' ) >= 3 ) );
// R12: the report also says whether the shop asks to be woken (wake), operational data only.
$check( 'tehnički izvještaj: verzija 2.1.0, brojevi iz V1 tablica i buđenje (R12)', 'plugin,wp,wc,php,suppliers,products,sync_at,sync_result,wake|2.1.0', implode( ',', array_keys( (array) ( $sent['report'] ?? array() ) ) ) . '|' . ( $sent['report']['plugin'] ?? '-' ) );

$answer = $signed( $key, 'pro', array( '_secret' => sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ) );
$check( 'krivi potpis: odbijeno, licenca ostaje Business', 'offline|business', $code( License::connect( $key ) ) . '|' . License::plan() );
$answer = $signed( $key, 'pro', array( '_host' => 'drugi-shop.hr' ) );
$check( 'potpis za drugi host: odbijeno', 'offline|business', $code( License::connect( $key ) ) . '|' . License::plan() );

Slots::update( array( array( 'supplier' => 'test-p1-a', 'paused' => Slots::MANUAL ) ) );
$answer  = $signed( $key, 'business' );
$changed = 0;
License::refresh( true );
$check( 'provjera s istim pravima: bez cbc_plan_changed, pauzirani dobavljač ostaje', '0|manual', $changed . '|' . ( License::paused()['test-p1-a'] ?? '-' ) );
$answer = $signed( $key, 'pro' );
License::refresh( true );
$check( 'provjera s manjim pravima: license.plan u logu i jedan cbc_plan_changed', 'pro|1|da', License::plan() . '|' . $changed . '|' . $yn( $logged( 'license.plan' ) >= 1 ) );
$check( 'pauzirani dobavljač ostaje nakon nove potvrde', 'manual', License::paused()['test-p1-a'] ?? '-' );
$answer = array( 403, array( 'ok' => false, 'error' => 'expired' ) );
License::refresh( true );
$check( 'istek: licenca neaktivna, ključ ostaje, license.error u logu, bez novog cbc_plan_changed (i dalje 1)', 'ne|da|da|1', $yn( License::is_active() ) . '|' . $yn( License::has_license() ) . '|' . $yn( $logged( 'license.error' ) >= 1 ) . '|' . $changed );
$answer = array( 404, array( 'ok' => false, 'error' => 'invalid' ) );
License::refresh( true );
$check( 'nepostojeći ključ (izričit odgovor API-ja): licenca uklonjena', 'ne', $yn( License::has_license() ) );

// A V1 shop's option: the key beside the hub's token, the hub's last answer, no V2 signature.
update_option(
	'cbc_hub_site',
	array(
		'secret'       => \ConnectByCode\Support\Crypto::encrypt( (string) wp_json_encode( array( 'token' => str_repeat( 'a', 64 ), 'key' => $key ) ) ),
		'host'         => $host,
		'license'      => array( 'plan' => 'pro', 'suppliers' => 2, 'ean' => true, 'offers' => true, 'expires_at' => time() + DAY_IN_SECONDS, 'status' => 'active' ),
		'activated_at' => time() - 100 * DAY_IN_SECONDS,
		'checked_at'   => time() - 600,
		'paused'       => array( 'test-p1-b' => Slots::PLAN ),
	),
	false
);
$check( 'opcija V1: ključ pročitan, prava iz plana V1 do prve provjere', 'da|pro/2/da/da/ne/da/da/nene', $yn( License::has_license() ) . '|' . $limits() );
$sent   = array();
$answer = $signed( $key, 'pro' );
License::refresh();
$check( 'opcija V1: provjerava se odmah (bez potpisa V2), pauze V1 ostaju', 'da|plan', $yn( ! empty( $sent ) ) . '|' . ( License::paused()['test-p1-b'] ?? '-' ) );
$stored = get_option( 'cbc_hub_site' );
// R16: the V1 token stays beside the key (License::legacy_token(), for the one-time move from the hub) until
// forget_legacy_token() 30 days after the move; the key never changes.
$check( 'nakon potvrde V1 token ostaje uz ključ (R16, legacy_token) do prijenosa', 'da|da', $yn( str_repeat( 'a', 64 ) === License::legacy_token() ) . '|' . $yn( str_contains( \ConnectByCode\Support\Crypto::decrypt( (string) $stored['secret'] ), $key ) ) );
License::forget_legacy_token();
$check( 'forget_legacy_token: token uklonjen, ključ i licenca ostaju', '|da|da', License::legacy_token() . '|' . $yn( License::has_license() ) . '|' . $yn( License::is_active() ) );

$answer = $signed( $key, 'business' );
License::refresh( true );
$view = License::view();
$keys = array( 'has_license', 'is_active', 'is_expired', 'show_activate_form', 'new_key_url', 'renew_url', 'license_url', 'key', 'key_masked', 'plan', 'activated_label', 'expires_label', 'days_left', 'site_host', 'activate_state', 'activate_alert', 'activate_field', 'posted_key', 'license_flash', 'sku_used', 'sync_30d', 'suppliers_used', 'suppliers_limit', 'suppliers_note', 'suppliers_usage', 'includes' );
$check( 'prikaz Licenca: svi ključevi V1 predloška', '0', count( array_diff( $keys, array_keys( $view ) ) ) );
$check( 'prikaz Licenca (Business): tekstovi V1, neograničeno', 'da|da|Neograničeno', $yn( in_array( 'Isti barkod ostaje jedan artikl', $view['includes'], true ) ) . '|' . $yn( in_array( 'Postavljanje marže na pojedinačnom artiklu', $view['includes'], true ) ) . '|' . $view['suppliers_note'] );

echo "== 3. Lokalni Hub\n";
$health = Hub_Client::health( true );
$check( 'health: lokalno, verzija 2.1.0, pozadinski zadaci rade', 'da|2.1.0|da', $yn( $health['ok'] ) . '|' . $health['version'] . '|' . $yn( $health['worker'] ) );
$check( 'GET /v1/suppliers, /v1/site, /v1/site/events', 'array|array|ne', gettype( Hub_Client::request( 'GET', '/v1/suppliers' )['suppliers'] ?? null ) . '|' . gettype( Hub_Client::request( 'GET', '/v1/site' )['connections'] ?? null ) . '|' . $yn( Hub_Client::request( 'GET', '/v1/site/events?after=0' )['more'] ?? true ) );
$check( 'povezivanje bez pristupnih podataka (lokalno od P3): greška dobavljača kao na Hubu', 'access', $code( Hub_Client::request( 'POST', '/v1/connections', array( 'supplier' => 'asbis' ) ) ) );
$file = wp_tempnam( 'cbc-p1' );
wp_delete_file( $file );
$check( 'download_many: nepoznata putanja je greška, bez datoteke', 'not_found|ne', $code( Hub_Client::download_many( array( 'a' => array( '/v1/x', $file ) ), 5, 100 )['a'] ) . '|' . $yn( file_exists( $file ) ) );

echo "== 4. Stranice\n";
wp_set_current_user( 1 );
$notices = array();
set_error_handler(
	static function ( $no, $msg, $file, $line ) use ( &$notices ) {
		if ( str_contains( (string) $file, '/plugins/connect-by-code/' ) ) {
			$notices[] = basename( (string) $file ) . ':' . $line . ' ' . $msg;
		}
		return false;
	}
);
foreach ( array( 'connect-by-code', 'connect-by-code-add-supplier', 'connect-by-code-suppliers', 'connect-by-code-sync', 'connect-by-code-logs', 'connect-by-code-settings', 'connect-by-code-license' ) as $page ) {
	$_GET['page'] = $page;
	$before       = count( $notices );
	ob_start();
	try {
		( new Admin() )->render();
		$html = (string) ob_get_clean();
		$err  = '';
	} catch ( \Throwable $e ) {
		$html = (string) ob_get_clean();
		$err  = get_class( $e ) . ': ' . $e->getMessage();
	}
	$check( "stranica {$page}: iscrtana bez greške i upozorenja", 'da|0|', $yn( strlen( $html ) > 500 ) . '|' . ( count( $notices ) - $before ) . '|' . $err );
}
restore_error_handler();
foreach ( array_slice( $notices, 0, 5 ) as $n ) {
	echo "INFO  {$n}\n";
}
$check( 'nijedan HTTP zahtjev osim licence', '0', count( $other ) . ( $other ? ' ' . implode( ', ', array_slice( $other, 0, 3 ) ) : '' ) );

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cat > "$WORK/v2state.php" <<'PHP'
<?php
use ConnectByCode\Migration\V2_State;

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn( $v ) => $v ? 'da' : 'ne';
global $wpdb;

echo "== 5. Start preko V2 2.0 (transakcija, vraćeno)\n";
$wpdb->query( 'START TRANSACTION' );
try {
	$profiles = md5( (string) wp_json_encode( get_option( 'cbc_profiles' ) ) );
	$links    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_links" );
	$fresh    = static function ( $v2, $v1 ) {
		delete_option( V2_State::KEPT );
		update_option( 'cbc_schema_version', 8 );
		update_option( 'cbc_settings', $v2 );
		null === $v1 ? delete_option( 'cbc_settings_v1' ) : update_option( 'cbc_settings_v1', $v1, false );
	};
	$v2 = array( 'create' => true, 'winner_rule' => 'price', 'margin' => 17 );
	$v1 = array( 'create_new' => true, 'ean_rule' => 'dearest', 'margin' => 25 );

	$fresh( $v2, $v1 );
	V2_State::keep();
	$kept = get_option( V2_State::KEPT );
	$check( 'pilot (V1 → 2.0 → 2.1): V1 postavke vraćene, V2 postavke u cbc_v2_kept, cbc_settings_v1 ostaje', 'dearest|price|da', ( get_option( 'cbc_settings' )['ean_rule'] ?? '-' ) . '|' . ( $kept['settings']['winner_rule'] ?? '-' ) . '|' . $yn( is_array( get_option( 'cbc_settings_v1' ) ) ) );
	update_option( 'cbc_settings', array( 'margin' => 30 ) );
	V2_State::keep();
	$check( 'samo jednom: kasnije spremljene postavke ostaju', '30', get_option( 'cbc_settings' )['margin'] ?? '-' );
	$check( 'V2 profili i veze netaknuti', 'da|da', $yn( md5( (string) wp_json_encode( get_option( 'cbc_profiles' ) ) ) === $profiles ) . '|' . $yn( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_links" ) === $links ) );

	$fresh( $v2, null );
	V2_State::keep();
	$check( 'V2 bez V1 (nova trgovina na 2.0): V1 zadane postavke, V2 sačuvane', 'ne|17', $yn( get_option( 'cbc_settings' ) ) . '|' . ( get_option( V2_State::KEPT )['settings']['margin'] ?? '-' ) );

	delete_option( V2_State::KEPT );
	delete_option( 'cbc_schema_version' );
	update_option( 'cbc_settings', $v1 );
	V2_State::keep();
	$check( 'V1 trgovina (bez V2 2.0): ništa se ne mijenja', 'dearest|ne', ( get_option( 'cbc_settings' )['ean_rule'] ?? '-' ) . '|' . $yn( get_option( V2_State::KEPT ) ) );

	$fresh( $v2, $v1 );
	V2_State::keep();
	$ids = array(
		as_schedule_single_action( time() + 3600, 'cbc_cycle', array( 'offer', 'test-p1' ), 'connect-by-code' ),
		as_schedule_single_action( time() + 3600, 'cbc_restock', array( 'test-p1-v2' ), 'connect-by-code' ),
		as_schedule_single_action( time() + 3600, 'cbc_sync', array( 'test-p1' ), 'connect-by-code' ),
	);
	V2_State::unqueue();
	$status = static fn( $id ) => \ActionScheduler::store()->get_status( $id );
	$jobs   = (array) get_option( V2_State::KEPT )['jobs'];
	$check( 'V2 zadaci (i cbc_restock istog imena) maknuti iz reda i zapisani, V1 cbc_sync ostaje', 'canceled|canceled|pending|da', $status( $ids[0] ) . '|' . $status( $ids[1] ) . '|' . $status( $ids[2] ) . '|' . $yn( in_array( array( 'offer', 'test-p1' ), array_column( $jobs, 'args' ), true ) ) );
	$more = as_schedule_single_action( time() + 3600, 'cbc_cycle', array( 'offer', 'test-p1-2' ), 'connect-by-code' );
	V2_State::unqueue();
	$check( 'red se čisti samo jednom', 'pending', $status( $more ) );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}
echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

R="$(sbx_wp eval-file "$WORK/p1.php" "$(cat "$WORK/log-id")" 2>&1)"; C1=$?
# Section 5 runs in one transaction and rolls back: the state before and after it, each read by a new process.
sbx_wp eval "$SNAP" > "$WORK/before.json"
S="$(sbx_wp eval-file "$WORK/v2state.php" 2>&1)"; C2=$?
AFTER="$(sbx_wp eval "$SNAP")"

OUT="$OUT
$R
$S"
[ "$C1" -eq 0 ] || OUT="$OUT
FAIL  proces licence/stranica završio s kodom $C1"
[ "$C2" -eq 0 ] || OUT="$OUT
FAIL  proces starta preko V2 završio s kodom $C2"
line 'start preko V2 u transakciji: postavke, cbc_v2_kept, shema, profili, veze i zadaci vraćeni (novi proces)' 'isto' "$([ "$AFTER" = "$(cat "$WORK/before.json")" ] && echo isto || echo "drugačije: $AFTER")"
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
line 'debug.log bez upozorenja plugina' '' "$WARN"
SHOP_AFTER="$(sbx_shop_digest)"
if [ -n "$SHOP_BEFORE" ]; then
	line 'trgovina netaknuta (licenca, postavke, ključevi, bez testnih tablica; samo čitanje)' "$SHOP_BEFORE" "$SHOP_AFTER"
else
	OUT="$OUT
INFO  baza trgovine nije čitljiva (MYSQL_HOME Site shella): usporedba trgovine preskočena (test je ionako ne otvara)"
fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
