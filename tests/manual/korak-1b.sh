#!/usr/bin/env bash
# Ručna provjera koraka 1b (licenca i ažuriranja izravno s connect.code.hr, bez Huba):
#
#  1  aktivacija: potpisani odgovor (Ed25519, testni par ključeva) za ovaj host; paketi Starter, Pro,
#     Business i individualna prava (dobavljači, ACF/meta/taksonomije) daju ograničenja plugina samo iz
#     potpisanih prava; lifetime bez datuma; tehnički izvještaj uz zahtjev (bez tajni);
#  2  odbijeno: krivi potpis, potpis za drugi host, star odgovor, samo potpis v1, nepotpisana prava,
#     bez prava; greške poslužitelja (404, 403 expired/suspended/blocked/revoked, 409);
#  3  provjera svakih 12 h: bez zahtjeva unutar 12 h; istekla, suspendirana i blokirana licenca odmah
#     neaktivna (ključ ostaje); nepoznat, opozvan ili zamijenjen ključ i druga domena uklanjaju licencu;
#     nedostupan poslužitelj zadržava zadnji valjani odgovor do njegova isteka i najviše 7 dana od zadnje
#     potvrde (zatim čeka stranicu, i za ključ iz V1); „Osvježi” odmah;
#  4  V1 trgovina (ista opcija, ključ bez potvrde V2): ključ ostaje, provjerava se odmah;
#  5  uklanjanje licence je lokalno (bez zahtjeva); neuspjela aktivacija (admin.js) zadržava ključ i
#     označava polje, bez admin.js ključ se vraća nakon preusmjeravanja;
#  6  ažuriranja: kanal 2, V1 verzija se nikad ne nudi, V2 da;
#  7  lokalna kopija stranice (http://localhost:10044, razvojni par ključeva): tekst potpisa kao
#     cbc_license_message_v2(); nepostojeći ključ → „invalid”; postojeći ključ ove trgovine (dev_host
#     localhost, pročitan iz baze stranice, nikad ispisan) aktivira se s potpisom V2 i potpisom v1 za
#     V1/Hub; ažuriranja: bez kanala V1, kanal 2 zaseban paket (privremeni testni ZIP s 2.0.2, uklonjen);
#     preuzimanje kupaca ostaje V1 dok CBC_PLUGIN_CHANNEL nije '2'.
#
# Lažirani HTTP (bez mreže) osim točke 7. Točka 7 ne veže nijednu domenu i ne mijenja licence (stranica
# pri provjeri bilježi samo vrijeme zadnjeg javljanja, seen_at, kao pri svakoj provjeri); privremeni ZIP
# i njegova predmemorija verzije se uklanjaju. Licencna opcija trgovine se vraća na zatečeno stanje.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-1b.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
SITE_URL="http://localhost:10044"
SITE_ROOT="/Users/Robert/Local Sites/connect-by-code/app/public"
SITE_THEME="$SITE_ROOT/wp-content/themes/connect-by-code"
SITE_RUN="$HOME/Library/Application Support/Local/run/XNiJHtfaJ/conf"
SITE_PHP="$HOME/Library/Application Support/Local/lightning-services/php-8.5.3+1/bin/darwin-arm64/bin"
# The development pair of the local site (public half only).
SITE_PUBLIC_KEY="qDwVXKOjGzYqO3nltMOqiORo2nW7SHBXGuXvi2VapTA="
V2_DIR="$SITE_ROOT/wp-content/uploads/cbc-license/v2"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak1b)"
STARTED=$(date +%s)
V2_HAD=$([ -e "$V2_DIR" ] && echo 1 || echo 0)
# wp on the local site (its own database and PHP settings).
site_wp() {
	( export MYSQL_HOME="$SITE_RUN/mysql" PHPRC="$SITE_RUN/php" PATH="$SITE_PHP:$PATH"; cd "$SITE_ROOT" && wp "$@" )
}
cleanup() {
	rm -rf "$WORK"
	if [ "$V2_HAD" = 0 ]; then
		rm -rf "$V2_DIR"
	fi
}
trap cleanup EXIT

# The license option as it is now, outside the check's process (restored and compared at the end).
cd "$WP_ROOT" || exit 2
wp eval 'echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ) ) );' > "$WORK/before.json"

cat > "$WORK/k1b.php" <<'PHP'
<?php
use ConnectByCode\License\License;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Update\Updater;

[ $work, $mode, $theme, $mode2 ] = array_pad( $args, 4, '' );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn( $v ) => $v ? 'da' : 'ne';

if ( 'live' === $mode ) {
	// 7. The local copy of the site (its development key pair).
	$code   = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
	$source = (string) file_get_contents( $theme . '/inc/license.php' );
	$site   = static function ( string $name, string $as ) use ( $source ): void {
		preg_match( '/function ' . $name . '\(.*?\n}\n/s', $source, $m );
		eval( str_replace( 'function ' . $name . '(', 'function ' . $as . '(', $m[0] ?? 'function ' . $as . '() { return ""; }' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the site's own function, read only, to compare the signed text.
	};
	$site( 'cbc_license_message_v2', 'cbc_test_1b_site_v2' );
	$site( 'cbc_license_message', 'cbc_test_1b_site_v1' );
	// The site's rights text and order, as the site defines them (license-rights.php).
	$rsrc = (string) file_get_contents( $theme . '/inc/license-rights.php' );
	preg_match( '/const CBC_LICENSE_RIGHTS = array\(.*?\);/s', $rsrc, $const );
	preg_match( '/const CBC_LICENSE_UNLIMITED = .*?;/s', $rsrc, $unlimited );
	preg_match( '/function cbc_license_rights_text\(.*?\n}\n/s', $rsrc, $fn );
	preg_match( '/function cbc_license_suppliers_wire\(.*?\n}\n/s', $rsrc, $wire );
	eval( ( $const[0] ?? '' ) . ( $unlimited[0] ?? '' ) . ( $fn[0] ?? '' ) . ( $wire[0] ?? '' ) ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the site's own code, read only, to compare the signed text.
	$rights2 = array( 'suppliers' => 3, 'shared' => true, 'offers' => false, 'brand_margin' => true, 'article_margin' => false, 'acf' => false, 'meta' => true, 'taxonomies' => false );
	foreach ( array( true, false ) as $life ) {
		foreach ( array( 3, null ) as $count ) {
			$args2 = array( 'CC-AAAA-BBBB-CCCC', 'trgovina.hr', 'pro', array_merge( $rights2, array( 'suppliers' => $count ) ), $life, $life ? 0 : 1893456000, 1765000000 );
			$check( 'tekst potpisa V2 jednak kao na stranici (cbc_license_message_v2, sva prava, ' . ( $life ? 'lifetime' : 's datumom' ) . ', ' . ( null === $count ? 'neograničeno' : $count . ' dobavljača' ) . ')', 'da', $yn( '' !== cbc_test_1b_site_v2( ...$args2 ) && cbc_test_1b_site_v2( ...$args2 ) === License::text( ...$args2 ) ) );
		}
	}
	$check( 'nepostojeći ključ → invalid', 'invalid|ne', $code( License::connect( 'CBC-TEST-1B-NEMA' ) ) . '|' . $yn( License::has_license() ) );

	$key = trim( (string) @file_get_contents( $work . '/key' ) );
	if ( '' === $key ) {
		$check( 'postojeći ključ ove trgovine na stranici (dev_host localhost)', 'pronađen', 'nema' );
	} else {
		// The site's raw answer: the V2 signature verifies here, the v1 one stays for V1 plugins and the hub.
		$raw  = wp_remote_post( CBC_LICENSE_URL . '/wp-json/cbc/v1/license/check', array( 'body' => array( 'key' => $key, 'site' => home_url( '/' ) ) ) );
		$body = json_decode( (string) wp_remote_retrieve_body( $raw ), true );
		$body = is_array( $body ) ? $body : array();
		$host = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
		$pub  = sodium_base642bin( CBC_LICENSE_PUBLIC_KEY, SODIUM_BASE64_VARIANT_ORIGINAL );
		$v1   = cbc_test_1b_site_v1( $key, $host, (string) ( $body['plan'] ?? '' ), (int) ( $body['suppliers'] ?? 0 ), ! empty( $body['ean'] ), ! empty( $body['offers'] ), (int) ( $body['expires_at'] ?? 0 ), (int) ( $body['issued_at'] ?? 0 ) );
		$sig1 = (string) ( $body['signature'] ?? '' );
		$check( 'postojeći ključ: potpis v1 i dalje valjan (V1 plugin i Hub)', 'da', $yn( '' !== $sig1 && sodium_crypto_sign_verify_detached( sodium_base642bin( $sig1, SODIUM_BASE64_VARIANT_ORIGINAL ), $v1, $pub ) ) );
		$check( 'postojeći ključ: odgovor ima potpis V2', 'da', $yn( '' !== (string) ( $body['signature_v2'] ?? '' ) ) );
		$r = (array) ( $body['rights'] ?? array() );
		$check( 'postojeći ključ: aktivacija u V2 (potpis V2 potvrđen), prava sa stranice', 'ok|' . $body['plan'] . '/' . ( 'unlimited' === ( $r['suppliers'] ?? null ) ? '∞' : (int) ( $r['suppliers'] ?? -1 ) ) . '/' . $yn( ! empty( $r['brand_margin'] ) ) . '/' . $yn( ! empty( $r['acf'] ) ) . '/' . $yn( ! empty( $r['meta'] ) ), $code( License::connect( $key ) ) . '|' . License::plan() . '/' . ( License::suppliers_limit() ?? '∞' ) . '/' . $yn( License::allows_brand_margin() ) . '/' . $yn( License::allows_acf() ) . '/' . $yn( License::allows_meta() ) );
		if ( 'business' === ( $body['plan'] ?? '' ) && 'unlimited' === ( $r['suppliers'] ?? null ) ) {
			$check( 'isti odgovor za V1 i Hub: Business neograničen samo u V2, V1 dobiva broj kao prije (najmanje 4)', 'da|unlimited', $yn( (int) ( $body['suppliers'] ?? -1 ) >= 4 ) . '|' . ( $r['suppliers'] ?? '-' ) );
		}
		$check( 'postojeći ključ: provjera (/check) potvrđena', 'da', ( static function () { License::refresh( true ); return License::is_active() && ! License::unverified() ? 'da' : 'ne'; } )() );
		License::disconnect();
	}

	$info = static fn( string $q ) => json_decode( (string) wp_remote_retrieve_body( wp_remote_get( CBC_LICENSE_URL . '/wp-json/cbc/v1/plugin' . $q ) ), true );
	$v1i  = $info( '?version=0.5.23' );
	$check( 'ažuriranja bez kanala (V1 trgovine): V1 paket', 'da', $yn( is_array( $v1i ) && '' !== (string) $v1i['version'] && version_compare( (string) $v1i['version'], '2.0.0', '<' ) && ! str_contains( (string) $v1i['download'], 'channel' ) ) );
	if ( '1' === $mode2 ) {
		$v2i = $info( '?version=2.0.0&channel=2' );
		$check( 'ažuriranja kanal 2: zaseban V2 paket i preuzimanje s kanalom', '2.0.2|da', ( $v2i['version'] ?? '-' ) . '|' . $yn( str_contains( (string) ( $v2i['download'] ?? '' ), 'channel=2' ) ) );
		$check( 'bez kanala nakon V2 paketa: i dalje V1', (string) $v1i['version'], (string) ( $info( '?version=0.5.23' )['version'] ?? '-' ) );
	} else {
		// A V2 package already in the site's v2 folder (bin/package-zip.sh): channel 2 offers it, never below 2.0.0.
		$v2i = $info( '?version=1.9.0&channel=2' );
		$check( 'ažuriranja kanal 2 s postojećim V2 paketom: V2 verzija i preuzimanje s kanalom', 'da|da', $yn( version_compare( (string) ( $v2i['version'] ?? '0' ), '2.0.0', '>=' ) ) . '|' . $yn( str_contains( (string) ( $v2i['download'] ?? '' ), 'channel=2' ) ) );
		$check( 'bez kanala uz postojeći V2 paket: i dalje V1', (string) $v1i['version'], (string) ( $info( '?version=0.5.23' )['version'] ?? '-' ) );
	}
	echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
	exit( $fails ? 1 : 0 );
}

// The test key pair stands in for the site's (outside production only).
$pair   = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey( $pair );
define( 'CBC_LICENSE_PUBLIC_KEY', sodium_bin2base64( sodium_crypto_sign_publickey( $pair ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
define( 'CBC_LICENSE_URL', 'https://lic.cbc-test.example' );

$host  = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
$plans = array(
	'starter'  => array( 'suppliers' => 1, 'shared' => false, 'offers' => false, 'brand_margin' => false, 'article_margin' => false, 'acf' => false, 'meta' => false, 'taxonomies' => false ),
	'pro'      => array( 'suppliers' => 2, 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => false, 'acf' => false, 'meta' => false, 'taxonomies' => false ),
	'business' => array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true ),
);
$calls  = array();
$answer = null;
// An answer of the site: the plan's rights (rights: individual changes), signed for _host, with _rights signed instead when given.
$signed = static function ( string $key, string $plan, array $more = array() ) use ( $secret, $host, $plans ): array {
	$rights = array_merge( $plans[ $plan ], $more['rights'] ?? array() );
	$body   = array_merge(
		array(
			'ok'         => true,
			'plan'       => $plan,
			'lifetime'   => false,
			'expires_at' => time() + 30 * DAY_IN_SECONDS,
			'status'     => 'active',
			'issued_at'  => time(),
		),
		$more,
		array( 'rights' => $rights )
	);
	$text                 = License::text( $key, $more['_host'] ?? $host, $body['plan'], array_merge( $rights, $more['_rights'] ?? array() ), (bool) $body['lifetime'], (int) $body['expires_at'], (int) $body['issued_at'] );
	$body['signature_v2'] = sodium_bin2base64( sodium_crypto_sign_detached( $text, $secret ), SODIUM_BASE64_VARIANT_ORIGINAL );
	unset( $body['_host'], $body['_rights'] );
	return array( 200, $body );
};
$sent = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$answer, &$sent ) {
		if ( false !== $pre ) {
			return $pre;
		}
		if ( 'lic.cbc-test.example' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test 1b: bez HTTP zahtjeva' );
		}
		$sent    = $args['body'] ?? array();
		$calls[] = wp_parse_url( $url, PHP_URL_PATH ) . ( wp_parse_url( $url, PHP_URL_QUERY ) ? '?' . wp_parse_url( $url, PHP_URL_QUERY ) : '' ) . ( isset( $args['body']['site'] ) ? ' site=' . $args['body']['site'] : '' );
		$got     = is_callable( $answer ) ? $answer( $url, $args ) : $answer;
		if ( null === $got ) {
			return new \WP_Error( 'http_request_failed', 'nedostupan' );
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $got[1] ), 'response' => array( 'code' => $got[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
$code   = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$limits = static fn() => implode( '/', array( License::plan(), License::suppliers_limit() ?? '∞', $yn( License::allows_brand_margin() ), $yn( License::allows_article_margin() ), $yn( License::allows_ean() ), $yn( License::allows_offers() ), $yn( License::allows_acf() ) . $yn( License::allows_meta() ) . $yn( License::allows_plugin_taxonomies() ) ) );
$age    = static function ( int $seconds, string $field = 'checked_at' ): void {
	$o           = get_option( 'cbc_hub_site' );
	$o[ $field ] = time() - $seconds;
	update_option( 'cbc_hub_site', $o, false );
};

try {
	echo "== 1. Aktivacija i paketi\n";
	$key = 'CC-TEST-1B00-0001';
	foreach ( array( 'starter' => 'starter/1/ne/ne/ne/ne/nenene', 'pro' => 'pro/2/da/ne/da/da/nenene', 'business' => 'business/∞/da/da/da/da/dadada' ) as $plan => $want ) {
		$answer = $signed( $key, $plan );
		$calls  = array();
		$check( "{$plan}: aktivacija, ograničenja (plan, dobavljači, marža brenda, marža artikla, isti SKU, pobjednik, ACF/meta/taksonomije)", "ok|{$want}", $code( License::connect( $key ) ) . '|' . $limits() );
	}
	$check( 'zahtjev: /license/activate s adresom webshopa', '/wp-json/cbc/v1/license/activate site=' . home_url( '/' ), $calls[0] ?? '-' );
	$report = (array) ( $sent['report'] ?? array() );
	$check( 'tehnički izvještaj uz zahtjev: samo verzije, brojevi i zadnja sinkronizacija', 'plugin,wp,wc,php,suppliers,products,sync_at,sync_result|' . CBC_VERSION, implode( ',', array_keys( $report ) ) . '|' . ( $report['plugin'] ?? '-' ) );
	$answer = $signed( $key, 'starter', array( 'rights' => array( 'suppliers' => 3, 'meta' => true, 'brand_margin' => true ) ) );
	$check( 'Starter s individualnim pravima (3 dobavljača, marža brenda, samo meta polja)', 'ok|starter/3/da/ne/ne/ne/nedane', $code( License::connect( $key ) ) . '|' . $limits() );
	$answer = $signed( $key, 'business', array( 'rights' => array( 'acf' => false, 'article_margin' => false, 'suppliers' => 2 ) ) );
	$check( 'Business s onemogućenim pravima: plan se ne pretpostavlja', 'ok|business/2/da/ne/da/da/nedada', $code( License::connect( $key ) ) . '|' . $limits() );

	// Supplier limits on many suppliers, without writing any: the profile list is replaced in this
	// process only (pre_option), every fake profile a copy of a template with a test id.
	$template = (array) json_decode( (string) file_get_contents( CBC_PATH . 'profiles/microline.json' ), true );
	$fake     = static function ( int $n ) use ( $template ): void {
		remove_all_filters( 'pre_option_cbc_profiles' );
		$list = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$list[ "test-lim-{$i}" ] = array_merge( $template, array( 'id' => "test-lim-{$i}", 'name' => "Test {$i}" ) );
		}
		add_filter( 'pre_option_cbc_profiles', static fn() => $list );
	};
	$room = static function ( int $n ) use ( $fake ): string {
		$fake( $n );
		$last = \ConnectByCode\Profile\Profiles::get( "test-lim-{$n}" );
		return ( '' === \ConnectByCode\Profile\Profiles::can_add() ? 'dodaje' : 'ne' ) . '/' . ( $last && '' === \ConnectByCode\Profile\Profiles::licensed( $last ) ? 'radi' : 'izvan' );
	};
	$answer = $signed( $key, 'business' );
	License::connect( $key );
	$check( 'Business bez individualnog ograničenja: neograničeno (potpis „suppliers=unlimited”)', 'business/∞|∞', $limits() === 'business/∞/da/da/da/da/dadada' ? 'business/∞|' . ( License::view()['suppliers_usage'] ? explode( ' / ', License::view()['suppliers_usage'] )[1] : '-' ) : $limits() );
	foreach ( array( 4, 5, 50, 51, 60, 250 ) as $n ) {
		$check( "Business neograničeno: {$n} dobavljača, može se dodati sljedeći i {$n}. radi", 'dodaje/radi', $room( $n ) );
	}
	$answer = $signed( $key, 'business', array( 'rights' => array( 'suppliers' => 60 ) ) );
	License::connect( $key );
	$check( 'Business s individualnim ograničenjem 60: 59 → dodaje, 60 → puno, 61. izvan', 'dodaje/radi|ne/radi|ne/izvan', $room( 59 ) . '|' . $room( 60 ) . '|' . $room( 61 ) );
	$answer = $signed( $key, 'business', array( 'rights' => array( 'suppliers' => 2 ) ) );
	License::connect( $key );
	$check( 'Business s individualnim ograničenjem 2: 3. dobavljač izvan', 'ne/radi|ne/izvan', $room( 2 ) . '|' . $room( 3 ) );
	$answer = $signed( $key, 'starter', array( 'rights' => array( 'suppliers' => 'unlimited' ) ) );
	License::connect( $key );
	$check( 'Starter s individualno neograničenim: 120 dobavljača radi', 'starter/∞|dodaje/radi', explode( '/', $limits() )[0] . '/' . explode( '/', $limits() )[1] . '|' . $room( 120 ) );
	$answer = $signed( $key, 'pro' );
	License::connect( $key );
	$check( 'Pro: 2 dobavljača, 3. izvan', 'ne/radi|ne/izvan', $room( 2 ) . '|' . $room( 3 ) );
	remove_all_filters( 'pre_option_cbc_profiles' );
	$bad                           = $signed( $key, 'pro' );
	$bad[1]['rights']['suppliers'] = 'unlimited';
	$answer                        = $bad;
	$check( 'Pro s „unlimited” izvan potpisa: odbijeno, ostaje prethodni odgovor (2)', 'offline|2', $code( License::connect( $key ) ) . '|' . License::suppliers_limit() );
	$bad                           = $signed( $key, 'business' );
	$bad[1]['rights']['suppliers'] = 4;
	$answer                        = $bad;
	$check( 'Business s brojem umjesto potpisanog „unlimited”: odbijeno (ostaje 2)', 'offline|2', $code( License::connect( $key ) ) . '|' . License::suppliers_limit() );
	$answer = $signed( $key, 'pro', array( 'expires_at' => 0, 'lifetime' => true ) );
	$check( 'lifetime (potpisan, bez datuma): aktivna, „Ne istječe”', 'ok|da|Ne istječe', $code( License::connect( $key ) ) . '|' . $yn( License::is_active() ) . '|' . License::view()['expires_label'] );
	$answer = $signed( $key, 'pro', array( 'expires_at' => 0 ) );
	$check( 'bez datuma i bez lifetime: neaktivna (nema neograničenog trajanja)', 'ok|ne', $code( License::connect( $key ) ) . '|' . $yn( License::is_active() ) );

	echo "== 2. Odbijeni odgovori\n";
	License::disconnect();
	$bad              = $signed( $key, 'business' );
	$bad[1]['plan']   = 'business';
	$bad[1]['rights']['suppliers'] = 50;
	$answer           = $bad;
	$check( 'promijenjen sadržaj (krivi potpis): odbijeno, ništa spremljeno', 'offline|ne', $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
	$answer = $signed( $key, 'business', array( '_host' => 'drugi-shop.hr' ) );
	$check( 'potpis za drugi host: odbijeno', 'offline|ne', $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
	$answer = $signed( $key, 'business', array( 'issued_at' => time() - 3 * DAY_IN_SECONDS ) );
	$check( 'star odgovor (3 dana): odbijeno', 'offline', $code( License::connect( $key ) ) );
	$only1 = $signed( $key, 'pro' );
	$only1[1]['signature'] = $only1[1]['signature_v2'];
	unset( $only1[1]['signature_v2'] );
	$answer = $only1;
	$check( 'samo potpis v1 (stranica bez V2): odbijeno', 'offline|ne', $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
	$answer = $signed( $key, 'pro', array( 'rights' => array( 'acf' => true, 'suppliers' => 9 ), '_rights' => array( 'acf' => false, 'suppliers' => 2 ) ) );
	$check( 'prava izvan potpisa (dodana u odgovor): odbijeno', 'offline|ne', $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
	$nor = $signed( $key, 'pro' );
	unset( $nor[1]['rights'] );
	$answer = $nor;
	$check( 'odgovor bez prava: odbijeno (bez zaključivanja iz plana)', 'offline|ne', $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
	foreach ( array( array( 404, 'invalid', 'invalid' ), array( 403, 'expired', 'expired' ), array( 403, 'suspended', 'suspended' ), array( 403, 'blocked', 'blocked' ), array( 403, 'revoked', 'revoked' ), array( 403, 'x', 'offline' ), array( 404, 'not_found', 'offline' ), array( 409, 'x', 'offline' ), array( 409, 'site', 'site' ), array( 409, 'local', 'local' ), array( 409, 'public', 'public' ), array( 500, 'x', 'offline' ) ) as [ $status, $said, $want ] ) {
		$answer = array( $status, array( 'ok' => false, 'error' => $said ) );
		$check( "HTTP {$status} {$said}", $want, $code( License::connect( $key ) ) );
	}

	echo "== 3. Provjera svakih 12 h\n";
	$answer = $signed( $key, 'pro' );
	License::connect( $key );
	$calls = array();
	License::refresh();
	$check( 'unutar 12 h: bez zahtjeva', 0, count( $calls ) );
	$age( 13 * HOUR_IN_SECONDS );
	$answer = $signed( $key, 'business' );
	License::refresh();
	$check( 'nakon 12 h: /license/check, novi paket', '/wp-json/cbc/v1/license/check site=' . home_url( '/' ) . '|business', ( $calls[0] ?? '-' ) . '|' . License::plan() );
	$check( 'provjera zakazana u WP-Cronu dvaput dnevno', 'twicedaily', (string) wp_get_schedule( License::HOOK ) );
	$age( 13 * HOUR_IN_SECONDS );
	$answer = null;
	License::refresh();
	$check( 'poslužitelj nedostupan: zadnji odgovor ostaje', 'business|da', License::plan() . '|' . $yn( License::is_active() ) );
	$age( 13 * HOUR_IN_SECONDS );
	$age( 6 * DAY_IN_SECONDS, 'verified_at' );
	License::refresh();
	$check( 'nedostupan 6 dana od zadnje potvrde: aktivna', 'da|ne', $yn( License::is_active() ) . '|' . $yn( License::unverified() ) );
	$age( 8 * DAY_IN_SECONDS, 'verified_at' );
	$calls = array();
	License::refresh();
	$check( 'nedostupan više od 7 dana: neaktivna, bez ograničenja, poruka na stranici licence', 'ne|0|da|da', $yn( License::is_active() ) . '|' . License::suppliers_limit() . '|' . $yn( License::unverified() ) . '|' . $yn( ! empty( License::view()['unverified'] ) && License::view()['is_expired'] ) );
	$check( 'nepotvrđena: pokušaj nije potvrda (vrijeme potvrde ostaje)', 'da', $yn( time() - (int) get_option( 'cbc_hub_site' )['verified_at'] > 7 * DAY_IN_SECONDS ) );
	$calls  = array();
	License::refresh();
	$check( 'nepotvrđena: pita stranicu i unutar 12 h', 1, count( $calls ) );
	$answer = $signed( $key, 'business' );
	License::refresh();
	$check( 'stranica opet odgovara: aktivna', 'da|business', $yn( License::is_active() ) . '|' . License::plan() );
	$answer = $signed( $key, 'business', array( 'expires_at' => time() + HOUR_IN_SECONDS ) );
	License::refresh( true );
	$o               = get_option( 'cbc_hub_site' );
	$o['license']['expires_at'] = time() - 60;
	update_option( 'cbc_hub_site', $o, false );
	$answer = null;
	License::refresh( true );
	$check( 'istek dok stranica ne odgovara: neaktivna (bez produljenja)', 'ne|da', $yn( License::is_active() ) . '|' . $yn( License::is_expired() ) );
	$answer = array( 403, array( 'ok' => false, 'error' => 'expired' ) );
	License::refresh( true );
	$check( 'istekla (403): licenca ostaje, neaktivna, bez ograničenja', 'da|ne|da|0', $yn( License::has_license() ) . '|' . $yn( License::is_active() ) . '|' . $yn( License::is_expired() ) . '|' . License::suppliers_limit() );
	foreach ( array( 'suspended', 'blocked' ) as $said ) {
		$answer = $signed( $key, 'business' );
		License::connect( $key );
		$answer = array( 403, array( 'ok' => false, 'error' => $said ) );
		$got    = License::refresh( true );
		$check( "provjera 403 {$said}: odmah neaktivna (nije nedostupnost), ključ ostaje, bez prava, poruka", "{$said}|da|ne|0|ne|{$said}|da", $got . '|' . $yn( License::has_license() ) . '|' . $yn( License::is_active() ) . '|' . License::suppliers_limit() . '|' . $yn( License::allows_acf() ) . '|' . License::view()['state'] . '|' . $yn( License::view()['is_expired'] ) );
		$answer = $signed( $key, 'business' );
		$check( "nakon {$said}: Osvježi odmah vraća licencu", '|da', License::refresh( true ) . '|' . $yn( License::is_active() ) );
	}
	foreach ( array( array( 404, 'invalid', 'dropped' ), array( 409, 'site', 'site' ), array( 403, 'revoked', 'revoked' ) ) as [ $status, $said, $shown ] ) {
		$answer = $signed( $key, 'pro' );
		License::connect( $key );
		$answer = array( $status, array( 'ok' => false, 'error' => $said ) );
		License::refresh( true );
		$check( "provjera {$status} {$said}: licenca uklonjena, poruka na stranici licence", "ne|{$shown}", $yn( License::has_license() ) . '|' . ( License::view()['activate_alert'] === License::message( $shown ) ? $shown : License::view()['activate_alert'] ) );
	}
	delete_transient( 'cbc_license_dropped' );
	$answer = $signed( $key, 'pro' );
	License::connect( $key );
	$answer = $signed( $key, 'business', array( 'rights' => array( 'suppliers' => 5 ) ) );
	$calls  = array();
	$check( 'Osvježi unutar 12 h: zahtjev odmah, nova prava odmah', '|1|business/5/da/da/da/da/dadada', License::refresh( true ) . '|' . count( $calls ) . '|' . $limits() );
	$answer = null;
	$check( 'Osvježi dok stranica ne odgovara: „offline”, zadnja prava ostaju', 'offline|da', License::refresh( true ) . '|' . $yn( License::is_active() ) );

	echo "== 4. Trgovina s V1\n";
	update_option( 'cbc_hub_site', array( 'secret' => Crypto::encrypt( (string) wp_json_encode( array( 'token' => str_repeat( 'a', 64 ), 'key' => $key ) ) ), 'host' => $host, 'license' => array( 'plan' => 'starter', 'suppliers' => 1, 'status' => 'active', 'expires_at' => 0 ), 'activated_at' => time() - DAY_IN_SECONDS, 'checked_at' => time() ), false );
	$check( 'ključ V1 prepoznat', 'da|starter', $yn( License::has_license() ) . '|' . License::plan() );
	$answer = $signed( $key, 'pro' );
	$calls  = array();
	License::refresh();
	$check( 'prva provjera odmah (odgovor V1 nije potvrđen), isti ključ na istoj domeni', '1|pro|' . substr( $key, 0, 8 ), count( $calls ) . '|' . License::plan() . '|' . substr( License::view()['key'], 0, 8 ) );
	update_option( 'cbc_hub_site', array( 'secret' => Crypto::encrypt( (string) wp_json_encode( array( 'token' => str_repeat( 'a', 64 ), 'key' => $key ) ) ), 'host' => $host, 'license' => array( 'plan' => 'starter', 'suppliers' => 1, 'status' => 'active', 'expires_at' => 0 ), 'activated_at' => time() - 30 * DAY_IN_SECONDS, 'checked_at' => time() - 8 * DAY_IN_SECONDS ), false );
	$answer = null;
	License::refresh();
	License::refresh();
	$check( 'V1 ključ bez provjere 8 dana, stranica ne odgovara: neaktivan i ostaje nepotvrđen', 'ne|da', $yn( License::is_active() ) . '|' . $yn( License::unverified() ) );

	echo "== 5. Uklanjanje licence\n";
	$calls = array();
	License::disconnect();
	$check( 'lokalno uklonjena, bez zahtjeva', 'ne|0', $yn( License::has_license() ) . '|' . count( $calls ) );

	echo "== 5a. Neuspjela aktivacija zadržava ključ\n";
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
	add_filter( 'wp_doing_ajax', '__return_true' );
	$die = static fn() => static function () { throw new \RuntimeException( 'cbc-test-die' ); };
	add_filter( 'wp_die_ajax_handler', $die );
	add_filter( 'wp_redirect', static function ( $to ) { throw new \RuntimeException( 'redirect:' . $to ); }, 1 );
	$post = static function ( bool $keep ) use ( $key ): string {
		$_POST = $_REQUEST = array( 'action' => 'cbc_license_activate', 'cbc_license_key' => $key, 'cbc_nonce' => wp_create_nonce( \ConnectByCode\Admin\Admin::NONCE ), 'cbc_new_key' => '1' ) + ( $keep ? array( 'cbc_keep' => '1' ) : array() );
		ob_start();
		try {
			( new \ConnectByCode\Admin\Admin() )->activate_license();
		} catch ( \RuntimeException $e ) {
			$out = (string) ob_get_clean();
			return str_starts_with( $e->getMessage(), 'redirect:' ) ? $e->getMessage() : $out;
		}
		return (string) ob_get_clean();
	};
	$answer = array( 404, array( 'ok' => false, 'error' => 'invalid' ) );
	$json   = json_decode( $post( true ), true );
	$check( 'admin.js: odbijeno na mjestu, poruka i označeno polje ključa, ništa spremljeno', 'ne|cbc_license_key|da|ne', $yn( ! empty( $json['success'] ) ) . '|' . ( $json['data']['field'] ?? '-' ) . '|' . $yn( License::message( 'invalid' ) === ( $json['data']['message'] ?? '' ) ) . '|' . $yn( License::has_license() ) );
	$to = $post( false );
	$check( 'bez admin.js: preusmjeravanje s greškom i obrascem novog ključa, ključ se vraća u polje', 'da|da|' . $key, $yn( str_contains( $to, 'cbc_error=invalid' ) ) . '|' . $yn( str_contains( $to, 'cbc_new_key=1' ) ) . '|' . License::take_posted_key() );
	$answer = $signed( $key, 'pro' );
	$json   = json_decode( $post( true ), true );
	$check( 'admin.js: uspjeh vodi na stranicu licence', 'da|da|pro', $yn( ! empty( $json['success'] ) ) . '|' . $yn( str_contains( (string) ( $json['data']['redirect'] ?? '' ), 'cbc_activated=1' ) ) . '|' . License::plan() );
	License::disconnect();
	remove_all_filters( 'wp_redirect' );
	remove_filter( 'wp_die_ajax_handler', $die );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	$_POST = $_REQUEST = array();
	wp_set_current_user( 0 );

	echo "== 6. Ažuriranja\n";
	$reset = static function (): void {
		foreach ( array( 'did_fetch' => false, 'fetched' => null ) as $prop => $value ) {
			$r = new \ReflectionProperty( Updater::class, $prop );
			$r->setAccessible( true );
			$r->setValue( null, $value );
		}
		delete_site_transient( 'cbc_plugin_update' );
	};
	$offer = static function ( string $version ) use ( $reset, &$answer ) {
		$reset();
		$answer = array( 200, array( 'version' => $version, 'download' => 'https://connect.code.hr/wp-json/cbc/v1/plugin/download?channel=2', 'tested' => '7.1', 'requires' => '6.5', 'requires_php' => '8.0', 'homepage' => 'https://connect.code.hr/' ) );
		$t      = Updater::inject( (object) array( 'response' => array() ) );
		return $t->response[ plugin_basename( CBC_FILE ) ]->new_version ?? '-';
	};
	add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => str_starts_with( $url, 'https://connect.code.hr/' ) ? apply_filters( 'pre_http_request', false, $args, str_replace( 'https://connect.code.hr/', 'https://lic.cbc-test.example/', $url ) ) : $pre, 5, 3 );
	$calls = array();
	$check( 'V1 paket (0.5.30) se ne nudi', '-', $offer( '0.5.30' ) );
	$check( 'zahtjev s kanalom 2', 'da', $yn( str_contains( (string) ( $calls[0] ?? '' ), 'channel=2' ) ) );
	$check( 'novija V2 verzija (2.0.2) se nudi', '2.0.2', $offer( '2.0.2' ) );
	$check( 'ista verzija se ne nudi', '-', $offer( CBC_VERSION ) );
	$reset();
} finally {
	// The option back as it was (read from the file written before the check, outside this process).
	$before = json_decode( (string) file_get_contents( "{$work}/before.json" ), true );
	if ( empty( $before['had'] ) ) {
		delete_option( 'cbc_hub_site' );
	} else {
		update_option( 'cbc_hub_site', $before['value'], false );
	}
	delete_transient( 'cbc_license_dropped' );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

OUT="$(wp eval-file "$WORK/k1b.php" "$WORK" mock 2>&1)"
CODE=$?
if curl -s -m 5 -o /dev/null "$SITE_URL/wp-json/cbc/v1/plugin"; then
	echo "<?php define( 'CBC_LICENSE_URL', '$SITE_URL' ); define( 'CBC_LICENSE_PUBLIC_KEY', '$SITE_PUBLIC_KEY' );" > "$WORK/live-config.php"
	# The key of this shop's existing license on the site (bound to localhost), read only, never printed.
	site_wp eval 'global $wpdb; echo (string) $wpdb->get_var( "SELECT license_key FROM " . cbc_license_table() . " WHERE dev_host = '"'"'localhost'"'"' AND status = '"'"'active'"'"' ORDER BY id LIMIT 1" );' > "$WORK/key" 2>/dev/null
	ZIP=0
	if [ "$V2_HAD" = 0 ]; then
		# A throwaway V2 package (only the plugin header) to see channel 2 served apart from V1.
		mkdir -p "$WORK/pkg/connect-by-code" "$V2_DIR"
		printf '<?php\n/**\n * Plugin Name: Connect by CODE.\n * Version: 2.0.2\n */\n' > "$WORK/pkg/connect-by-code/connect-by-code.php"
		( cd "$WORK/pkg" && zip -q -r "$V2_DIR/connect-by-code.zip" connect-by-code ) && ZIP=1
	fi
	CUSTOMER="$(site_wp eval 'echo cbc_plugin_customer_channel(), "|", basename( dirname( cbc_plugin_zip_path( cbc_plugin_customer_channel() ) ) ), "|", cbc_plugin_download_url( cbc_plugin_customer_channel() ) === rest_url( "cbc/v1/plugin/download" ) ? "v1" : "v2";' 2>&1)"
	echo "<?php define( 'CBC_PLUGIN_CHANNEL', '2' );" > "$WORK/site-v2.php"
	SWITCHED="$(site_wp eval 'echo cbc_plugin_customer_channel(), "|", basename( dirname( cbc_plugin_zip_path( cbc_plugin_customer_channel() ) ) ), "|", str_contains( cbc_plugin_download_url( cbc_plugin_customer_channel() ), "channel=2" ) ? "v2" : "v1";' --require="$WORK/site-v2.php" 2>&1)"
	LIVE="$(wp eval-file "$WORK/k1b.php" "$WORK" live "$SITE_THEME" "$ZIP" --require="$WORK/live-config.php" 2>&1)"
	CODE=$(( CODE + $? ))
	if [ "$ZIP" = 1 ]; then
		rm -rf "$V2_DIR"
		site_wp eval 'delete_option( "cbc_plugin_zip_meta_2" );' >/dev/null 2>&1
	fi
	line() { if [ "$2" = "$3" ]; then echo "OK    $1: očekivano $2, dobiveno $3"; else echo "FAIL  $1: očekivano $2, dobiveno $3"; CODE=1; fi; }
	OUT="$OUT
== 7. Lokalna kopija stranice
$LIVE
$(line 'preuzimanje kupaca (nakon kupnje i u računu) ostaje V1 bez odobrenja' '1|cbc-license|v1' "$CUSTOMER")
$(line 'uz CBC_PLUGIN_CHANNEL = 2 preuzimanje kupaca je V2 (zasebna mapa i kanal)' '2|v2|v2' "$SWITCHED")
$(line 'privremeni V2 paket uklonjen' 'ne' "$([ "$V2_HAD" = 0 ] && [ -e "$V2_DIR" ] && echo da || echo ne)")"
else
	OUT="$OUT
FAIL  lokalna kopija stranice ($SITE_URL) ne odgovara: pokreni je u Localu"
	CODE=1
fi

# The option compared with what it was before, read again in a new process.
AFTER="$(wp eval 'echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ) ) );')"
if [ "$AFTER" = "$(cat "$WORK/before.json")" ]; then
	OUT="$OUT
OK    licencna opcija trgovine vraćena na zatečeno stanje: očekivano isto, dobiveno isto"
else
	OUT="$OUT
FAIL  licencna opcija trgovine vraćena na zatečeno stanje: očekivano isto, dobiveno drugačije"
	CODE=1
fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
