#!/usr/bin/env bash
# Ručna provjera administratorske nadzorne ploče stranice i provođenja prava u V2 pluginu, sa
# stvarnom lokalnom kopijom stranice (http://localhost:10044, razvojni par ključeva):
#
#  1  stranica: izdavanje lifetime licence bez Stripea uz individualna prava (Starter, 3 dobavljača,
#     marža po brendu i meta polja omogućeni, marža po proizvodu onemogućena) i razvojnu domenu;
#     odbijena izdavanja (prošli datum, blokirana domena, prava izvan raspona) ne ostavljaju ništa;
#     blokada domene ne zaobilazi se drugim pisanjem (velika slova, www., točka, port, adresa);
#     postojeće licence bez prilagodbi imaju ista prava i iste vrijednosti potpisa v1 kao prije;
#  2  plugin: aktivacija, potpisana prava i lifetime, stvarno provođenje (ograničenje dobavljača,
#     marže, ACF/meta/taksonomije), stranica Licenca („Ne istječe”), tehnički izvještaj na stranici;
#  3  vraćanje prava na paket → „Osvježi” odmah daje nova prava;
#  4  suspenzija → odmah neaktivna (nije nedostupnost), ključ ostaje; ponovna aktivacija;
#  5  blokada domene licence → neaktivna; deblokada;
#  5a istek → neaktivna; darovani rok → aktivna; blokada korisnika → neaktivna; deblokada; Stripe
#     kupac, pretplata, status i računi nepromijenjeni, nijedan poziv Stripeu;
#  6  novi ključ → stari ključ trajno odbijen (licenca uklonjena iz plugina), novi radi;
#  7  trajni opoziv → odbijen, ponovna aktivacija nemoguća; brisanje → ključ nikad više ne vrijedi;
#  8  povijest: radnje s razlogom, bez punih ključeva.
#
# Sve na stranici su testni podaci (račun cbc-test-1b-admin@example.invalid i njegove licence,
# testne blokade), stvoreni i uklonjeni u ovoj provjeri; obavijesti starom Hubu se u procesu provjere
# ne šalju. Stvarni korisnici, licence, domene i pretplate se ne mijenjaju. Plugin radi u izoliranom
# WordPressu (tests/lib/wp-sandbox.sh, adresa http://localhost kao trgovina) i smije samo do
# http://localhost:10044 (vlastiti pre_http_request, svaki drugi host je FAIL); stvarna trgovina se samo
# čita (sbx_shop_digest). Licencna opcija sandboxa vraća se na zatečeno stanje.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-1b-admin.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
SITE_URL="http://localhost:10044"
SITE_ROOT="/Users/Robert/Local Sites/connect-by-code/app/public"
SITE_RUN="$HOME/Library/Application Support/Local/run/XNiJHtfaJ/conf"
SITE_PHP="$HOME/Library/Application Support/Local/lightning-services/php-8.5.3+1/bin/darwin-arm64/bin"
SITE_PUBLIC_KEY="qDwVXKOjGzYqO3nltMOqiORo2nW7SHBXGuXvi2VapTA="

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi
if ! curl -s -m 5 -o /dev/null "$SITE_URL/wp-json/cbc/v1/plugin"; then
	echo "FAIL  lokalna kopija stranice ($SITE_URL) ne odgovara: pokreni je u Localu" >&2
	exit 2
fi

STARTED=$(date +%s)
. "$PLUGIN/tests/lib/sandbox.sh"
. "$PLUGIN/tests/lib/wp-sandbox.sh"
SHOP_BEFORE="$(sbx_shop_digest)"
sbx_init korak-1b-admin
sbx_wp_install || { echo "FAIL  izolirani WordPress nije instaliran"; exit 1; }
sbx_wp_home http://localhost || { echo "FAIL  adresa izoliranog WordPressa"; exit 1; }
WORK="$SBX"
OUT=""
site_wp() {
	( export MYSQL_HOME="$SITE_RUN/mysql" PHPRC="$SITE_RUN/php" PATH="$SITE_PHP:$PATH"; cd "$SITE_ROOT" && wp "$@" )
}

cd "$SBX" || exit 2
sbx_wp eval 'echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ) ) );' > "$WORK/before.json"
echo "<?php define( 'CBC_LICENSE_URL', '$SITE_URL' ); define( 'CBC_LICENSE_PUBLIC_KEY', '$SITE_PUBLIC_KEY' );" > "$WORK/live-config.php"

# ---- The site's side: one step per call (state in $WORK/state.json).
cat > "$WORK/site.php" <<'PHP'
<?php
[ $work, $step ] = $args;

const CBC_T_EMAIL = 'cbc-test-1b-admin@example.invalid';

// No notice to the old hub from this process.
add_filter( 'pre_http_request', static fn( $pre, $a, $url ) => defined( 'CBC_LICENSE_URL' ) && '' !== CBC_LICENSE_URL && str_starts_with( $url, CBC_LICENSE_URL ) ? new WP_Error( 'cbc_test', 'bez Huba u testu' ) : $pre, 1, 3 );
// Never Stripe from this process: every attempt is counted (an admin change must not make one).
add_filter(
	'pre_http_request',
	static function ( $pre, $a, $url ) use ( $args ) {
		if ( str_contains( (string) wp_parse_url( $url, PHP_URL_HOST ), 'stripe.com' ) ) {
			file_put_contents( $args[0] . '/stripe-calls', "x\n", FILE_APPEND );
			return new WP_Error( 'cbc_test', 'bez Stripea u testu' );
		}
		return $pre;
	},
	1,
	3
);

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$err   = static fn( $r ) => is_wp_error( $r ) ? 'greška' : 'ok';
$file  = $work . '/state.json';
$state = is_file( $file ) ? (array) json_decode( (string) file_get_contents( $file ), true ) : array();
$save  = static function () use ( &$state, $file ): void {
	file_put_contents( $file, wp_json_encode( $state ) );
};
$row   = static function () use ( &$state ) {
	return cbc_license_by_id( (int) ( $state['id'] ?? 0 ) );
};
$give  = static function ( string $key ) use ( $work ): void {
	file_put_contents( $work . '/key', $key );
};
global $wpdb;

switch ( $step ) {
	case 'issue':
		cbc_account_ensure( CBC_T_EMAIL );
		$base = array( 'plan' => '', 'suppliers' => '', 'shared' => '', 'offers' => '', 'brand_margin' => '', 'article_margin' => '', 'acf' => '', 'meta' => '', 'taxonomies' => '' );
		$custom = array_merge( $base, array( 'suppliers' => '3', 'brand_margin' => '1', 'meta' => '1', 'article_margin' => '0' ) );
		$count  = static fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_license_table() . ' WHERE email = %s', CBC_T_EMAIL ) );

		$check( 'izdavanje s prošlim datumom: odbijeno, ništa stvoreno', 'greška|0', $err( cbc_license_issue( CBC_T_EMAIL, 'starter', time() - 60, false, '', '', $base ) ) . '|' . $count() );
		foreach ( array( 'abc', '-1', '2.5' ) as $wrong ) {
			$check( "izdavanje s neispravnim brojem dobavljača „{$wrong}”: odbijeno, ništa stvoreno", 'greška|0', $err( cbc_license_issue( CBC_T_EMAIL, 'starter', 0, true, '', '', array_merge( $base, array( 'suppliers' => $wrong ) ) ) ) . '|' . $count() );
		}
		cbc_license_block( 'Blokirana-1b.example', 0, 'test' );
		$check( 'izdavanje uz globalno blokiranu domenu (drugo pisanje): odbijeno, ništa stvoreno', 'greška|0', $err( cbc_license_issue( CBC_T_EMAIL, 'starter', 0, true, 'https://WWW.blokirana-1b.example.:443/', '', $base ) ) . '|' . $count() );
		foreach ( array( 'BLOKIRANA-1B.EXAMPLE', 'www.blokirana-1b.example', 'blokirana-1b.example.', 'blokirana-1b.example:8080', 'https://blokirana-1b.example/put' ) as $spelling ) {
			$check( "globalna blokada vrijedi za „{$spelling}”", 'da', $yn( is_array( cbc_license_blocked( cbc_license_host( $spelling ), 0 ) ) ) );
		}
		$check( 'globalna blokada ne vrijedi za poddomenu drugog naziva', 'ne', $yn( is_array( cbc_license_blocked( 'neblokirana-1b.example', 0 ) ) ) );
		foreach ( cbc_license_blocks( 0 ) as $b ) {
			if ( 'blokirana-1b.example' === $b['host'] ) {
				cbc_license_unblock( (int) $b['id'] );
			}
		}
		$check( 'globalna blokada uklonjena', 'ne', $yn( is_array( cbc_license_blocked( 'blokirana-1b.example', 0 ) ) ) );

		$id = cbc_license_issue( CBC_T_EMAIL, 'starter', 0, true, 'localhost', 'Testna licenca 1b', $custom );
		$check( 'lifetime licenca izdana bez Stripea, razvojna domena vezana', 'ok', is_wp_error( $id ) ? $id->get_error_message() : 'ok' );
		$state['id'] = is_wp_error( $id ) ? 0 : (int) $id;
		$save();
		$r = $row();
		if ( ! is_array( $r ) ) {
			break;
		}
		$give( (string) $r['license_key'] );
		$rights = cbc_license_rights( $r );
		$check( 'lifetime: bez lažnog datuma (expires_at 0), istek 0', 'da|0|0', $yn( cbc_license_is_lifetime( $r ) ) . '|' . (int) $r['expires_at'] . '|' . cbc_license_effective_expires( $r ) );
		$check( 'prava licence: paket Starter + prilagodbe', 'suppliers=3;shared=0;offers=0;brand_margin=1;article_margin=0;acf=0;meta=1;taxonomies=0', cbc_license_rights_text( $rights ) );
		$check( 'prava paketa nepromijenjena (Starter)', 'suppliers=1;shared=0;offers=0;brand_margin=0;article_margin=0;acf=0;meta=0;taxonomies=0', cbc_license_rights_text( cbc_license_plan_rights( 'starter' ) ) );
		$check( 'prilagođena licenca označena', 'da', $yn( cbc_license_is_custom( $r ) ) );
		$check( 'razvojna domena', 'localhost|', $r['dev_host'] . '|' . $r['site_host'] );

		// Existing licenses without overrides: V1 and the hub get the same numbers as before (Business 4),
		// V2 Business has no limit, every other right as before.
		$v1old = array( 'starter' => 1, 'pro' => 2, 'business' => 4 );
		$plans = cbc_license_plans();
		$same  = 0;
		$diff  = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . cbc_license_table() . ' WHERE email <> \'' . esc_sql( CBC_T_EMAIL ) . '\'', ARRAY_A ) as $l ) {
			if ( '' !== (string) ( $l['rights'] ?? '' ) ) {
				continue;
			}
			$slug = isset( $plans[ $l['plan'] ] ) ? $l['plan'] : 'starter';
			$p    = $plans[ $slug ];
			$old  = array( max( $v1old[ $slug ], (int) ( $l['supplier_cap'] ?? 0 ) ), 'business' === $slug ? '∞' : max( $v1old[ $slug ], (int) ( $l['supplier_cap'] ?? 0 ) ), (bool) $p['ean'], (bool) $p['offers'], ! empty( $l['extended_mapping'] ) || 'business' === $l['plan'] );
			$got  = cbc_license_rights( $l );
			$now  = array( cbc_license_v1_suppliers( $l ), $got['suppliers'] ?? '∞', (bool) $got['shared'], (bool) $got['offers'], $got['acf'] && $got['taxonomies'] );
			$old === $now ? ++$same : $diff[] = (int) $l['id'];
		}
		$check( 'postojeće licence bez prilagodbi: V1/Hub isti broj (Business 4), V2 Business neograničeno, ostala prava ista', 'sve', $diff ? 'razlika: #' . implode( ', #', $diff ) : 'sve' );
		printf( "      (provjereno %d postojećih licenci, samo čitanje)\n", $same );
		$custom_rows = (array) $wpdb->get_results( 'SELECT * FROM ' . cbc_license_table() . ' WHERE rights <> \'\' AND email <> \'' . esc_sql( CBC_T_EMAIL ) . '\'', ARRAY_A );
		$kept        = 0;
		foreach ( $custom_rows as $l ) {
			$o = cbc_license_overrides( $l );
			if ( ! array_key_exists( 'suppliers', $o ) || $o['suppliers'] === cbc_license_rights( $l )['suppliers'] ) {
				++$kept;
			}
		}
		$check( 'postojeće licence s individualnim brojem dobavljača: broj sačuvan', count( $custom_rows ), $kept );

		// Business and individual supplier limits on throwaway rows (never stored).
		$t  = static fn( array $more ) => array_merge( array( 'id' => 0, 'plan' => 'business', 'supplier_cap' => 0, 'extended_mapping' => 0, 'rights' => '' ), $more );
		$vs = static fn( array $r ) => cbc_license_rights_text( cbc_license_rights( $r ) ) . ' | v1 ' . cbc_license_v1_suppliers( $r );
		$check( 'Business bez prilagodbe: V2 neograničeno, V1/Hub 4', 'suppliers=unlimited;shared=1;offers=1;brand_margin=1;article_margin=1;acf=1;meta=1;taxonomies=1 | v1 4', $vs( $t( array() ) ) );
		$check( 'Business sa starijim povećanjem 6: V2 neograničeno, V1/Hub 6', 'unlimited|6', explode( ';', substr( $vs( $t( array( 'supplier_cap' => 6 ) ) ), 10 ) )[0] . '|' . cbc_license_v1_suppliers( $t( array( 'supplier_cap' => 6 ) ) ) );
		$check( 'Business s individualnim 3: V2 i V1 3', 'suppliers=3|3', explode( ';', cbc_license_rights_text( cbc_license_rights( $t( array( 'rights' => '{"suppliers":3}' ) ) ) ) )[0] . '|' . cbc_license_v1_suppliers( $t( array( 'rights' => '{"suppliers":3}' ) ) ) );
		$check( 'Starter s individualnim 75 (više od nekadašnjih 50): V2 i V1 75', 'suppliers=75|75', explode( ';', cbc_license_rights_text( cbc_license_rights( $t( array( 'plan' => 'starter', 'rights' => '{"suppliers":75}' ) ) ) ) )[0] . '|' . cbc_license_v1_suppliers( $t( array( 'plan' => 'starter', 'rights' => '{"suppliers":75}' ) ) ) );
		$check( 'Starter s individualno neograničenim: V2 unlimited, V1/Hub 0 (njihovo bez ograničenja)', 'suppliers=unlimited|0', explode( ';', cbc_license_rights_text( cbc_license_rights( $t( array( 'plan' => 'starter', 'rights' => '{"suppliers":null}' ) ) ) ) )[0] . '|' . cbc_license_v1_suppliers( $t( array( 'plan' => 'starter', 'rights' => '{"suppliers":null}' ) ) ) );
		$in = static fn( string $v ) => wp_json_encode( cbc_license_rights_input( 'business', array( 'suppliers' => $v ) ) );
		$check( 'unos administratora: prazno / 120 / Neograničeno', '[]|{"suppliers":120}|{"suppliers":null}', $in( '' ) . '|' . $in( '120' ) . '|' . $in( CBC_LICENSE_UNLIMITED ) );
		$check( 'prava paketa: Starter 1, Pro 2, Business neograničeno', '1 dobavljač|2 dobavljača|Neograničeno', implode( '|', array_map( static fn( $p ) => cbc_license_suppliers_label( cbc_license_plan_rights( $p )['suppliers'] ), array( 'starter', 'pro', 'business' ) ) ) );

		// Keeping time of technical reports, inside a transaction that is rolled back (nothing stays).
		$wpdb->query( 'START TRANSACTION' );
		$mk = static function ( array $l ) use ( $wpdb ): int {
			static $n = 0;
			++$n;
			$wpdb->insert( cbc_license_table(), array_merge( array( 'license_key' => sprintf( 'CC-TEST-PRUN-%04d', $n ), 'stripe_subscription' => 'sub_cbc_test_prune_' . $n, 'plan' => 'starter', 'email' => CBC_T_EMAIL, 'status' => 'active', 'created_at' => current_time( 'mysql' ) ), $l ) );
			return (int) $wpdb->insert_id;
		};
		$rep = static function ( int $license, int $days ) use ( $wpdb ): int {
			$wpdb->insert( cbc_license_installs_table(), array( 'license_id' => $license, 'host' => 'prune-' . $license . '.example', 'reported_at' => time() - $days * DAY_IN_SECONDS ) );
			return (int) $wpdb->insert_id;
		};
		$cases = array(
			'aktivna, zadnji izvještaj prije 200 dana'      => array( $rep( $mk( array( 'expires_at' => time() + 30 * DAY_IN_SECONDS ) ), 200 ), 'ostaje' ),
			'lifetime, prije 400 dana'                      => array( $rep( $mk( array( 'lifetime' => 1 ) ), 400 ), 'ostaje' ),
			'istekla prije 100 dana, izvještaj prije 100'    => array( $rep( $mk( array( 'expires_at' => time() - 100 * DAY_IN_SECONDS ) ), 100 ), 'uklonjen' ),
			'istekla prije 10 dana, izvještaj prije 10'      => array( $rep( $mk( array( 'expires_at' => time() - 10 * DAY_IN_SECONDS ) ), 10 ), 'ostaje' ),
			'istekla, darovani rok još traje'                => array( $rep( $mk( array( 'expires_at' => time() - 100 * DAY_IN_SECONDS, 'courtesy_until' => time() + DAY_IN_SECONDS ) ), 100 ), 'ostaje' ),
			'opozvana, izvještaj prije 91 dan'               => array( $rep( $mk( array( 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'state' => 'revoked' ) ), 91 ), 'uklonjen' ),
			'opozvana, izvještaj prije 5 dana'               => array( $rep( $mk( array( 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'state' => 'revoked' ) ), 5 ), 'ostaje' ),
			'suspendirana, izvještaj prije 200 dana'         => array( $rep( $mk( array( 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'state' => 'suspended' ) ), 200 ), 'ostaje' ),
			'obrisana licenca, izvještaj od danas'           => array( $rep( 999999999, 0 ), 'uklonjen' ),
		);
		$licenses_before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbc_license_table() );
		cbc_license_prune_reports();
		foreach ( $cases as $label => [ $install, $want ] ) {
			$check( "izvještaj: {$label}", $want, $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . cbc_license_installs_table() . ' WHERE id = %d', $install ) ) ? 'ostaje' : 'uklonjen' );
		}
		$check( 'uklanjanje izvještaja ne dira licence', $licenses_before, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbc_license_table() ) );
		$erase = $mk( array( 'expires_at' => time() + 30 * DAY_IN_SECONDS ) );
		$gone  = $rep( $erase, 0 );
		cbc_admin_erase_license( cbc_license_by_id( $erase ) );
		$check( 'brisanje licence u administraciji odmah uklanja njezin izvještaj', 'uklonjen', $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . cbc_license_installs_table() . ' WHERE id = %d', $gone ) ) ? 'ostaje' : 'uklonjen' );
		$wpdb->query( 'ROLLBACK' );
		$check( 'dnevni zadatak uklanjanja izvještaja zakazan', 'da', $yn( (bool) wp_next_scheduled( 'cbc_license_prune_reports' ) ) );
		break;

	case 'installs':
		// The version of the plugin under test (was a fixed 2.0.2 before 2.1.0).
		$state['plugin'] = trim( (string) @file_get_contents( $work . '/plugin-version' ) );
		$i = cbc_license_installs( (int) $state['id'] );
		$i = $i[0] ?? array();
		$check( 'tehnički izvještaj spremljen uz provjeru (host, plugin, WP, WC, PHP)', 'localhost|' . $state['plugin'] . '|da|da|da', ( $i['host'] ?? '-' ) . '|' . ( $i['plugin'] ?? '-' ) . '|' . $yn( ! empty( $i['wp'] ) ) . '|' . $yn( ! empty( $i['wc'] ) ) . '|' . $yn( ! empty( $i['php'] ) ) );
		$check( 'izvještaj: broj dobavljača i proizvoda poznat (nije null)', 'da', $yn( isset( $i['suppliers'], $i['products'] ) ) );
		break;

	case 'reset':
		$r = cbc_license_set_rights( $row(), array() );
		$check( 'prava vraćena na paket', 'suppliers=1;shared=0;offers=0;brand_margin=0;article_margin=0;acf=0;meta=0;taxonomies=0', is_wp_error( $r ) ? 'greška' : cbc_license_rights_text( cbc_license_rights( $r ) ) );
		break;

	case 'suspend':
		$check( 'suspenzija bez razloga: odbijena', 'greška', $err( cbc_license_set_state( $row(), 'suspended', '' ) ) );
		$check( 'suspenzija s razlogom', 'ok|suspended', $err( cbc_license_set_state( $row(), 'suspended', 'Test 1b: suspenzija' ) ) . '|' . cbc_license_state( $row() ) );
		break;

	case 'reactivate':
		$check( 'ponovna aktivacija', 'ok|', $err( cbc_license_set_state( $row(), '', '' ) ) . '|' . cbc_license_state( $row() ) );
		break;

	case 'block':
		$check( 'blokada domene licence (drugo pisanje: WWW.LocalHost.)', 'ok', $err( cbc_license_block( 'WWW.LocalHost.', (int) $state['id'], 'Test 1b: blokada' ) ) );
		break;

	case 'unblock':
		foreach ( cbc_license_blocks( (int) $state['id'] ) as $b ) {
			cbc_license_unblock( (int) $b['id'] );
		}
		$check( 'blokada domene licence uklonjena', 0, count( cbc_license_blocks( (int) $state['id'] ) ) );
		break;

	case 'stripe_mark':
		// Test values only (this test license), so a write that touched Stripe columns would show.
		$wpdb->update( cbc_license_table(), array( 'stripe_customer' => 'cus_cbc_test_1b', 'stripe_subscription' => 'sub_cbc_test_1b', 'status' => 'active' ), array( 'id' => (int) $state['id'] ) );
		$state['invoices'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbc_parra_table() );
		$save();
		$check( 'testne Stripe oznake na testnoj licenci', 'cus_cbc_test_1b|sub_cbc_test_1b', $row()['stripe_customer'] . '|' . $row()['stripe_subscription'] );
		break;

	case 'expire':
		$r = cbc_license_set_lifetime( $row(), false );
		$r = is_wp_error( $r ) ? $r : cbc_license_admin_write( $r, array( 'expires_at' => time() - HOUR_IN_SECONDS ), 'test_expire' );
		$check( 'lifetime isključen, plaćeni rok istekao (sat ranije)', 'ok|ne', $err( $r ) . '|' . $yn( cbc_license_is_lifetime( $row() ) ) );
		break;

	case 'grant':
		// What the admin's „Daruj rok” writes (cbc_admin_grant): only courtesy_until.
		$until = time() + 30 * DAY_IN_SECONDS;
		$r     = cbc_license_admin_write( $row(), array( 'courtesy_until' => $until ), 'grant', array( 'from' => '', 'to' => wp_date( 'Y-m-d', $until ) ) );
		$check( 'darovani rok 30 dana: stvarni istek = darovani', 'ok|da', $err( $r ) . '|' . $yn( cbc_license_effective_expires( $row() ) === $until ) );
		break;

	case 'restore':
		$r = cbc_license_clear_gift( $row() );
		$r = is_wp_error( $r ) ? $r : cbc_license_set_lifetime( $r, true );
		$check( 'darovani rok uklonjen, lifetime vraćen', 'ok|da|0', $err( $r ) . '|' . $yn( cbc_license_is_lifetime( $row() ) ) . '|' . cbc_license_effective_expires( $row() ) );
		break;

	case 'account_block':
	case 'account_unblock':
		// What „Blokiraj korisnika” writes (admin_user_block): the account's mode.
		$mode = 'account_block' === $step ? 2 : 0;
		$wpdb->update( cbc_account_table(), array( 'blocked' => $mode ), array( 'email' => CBC_T_EMAIL ) );
		$check( 'account_block' === $step ? 'blokada korisnika (prijava i licence)' : 'korisnik odblokiran', $mode, cbc_license_account_block( CBC_T_EMAIL ) );
		break;

	case 'stripe_check':
		$r = $row();
		$check( 'administratorske promjene (prava, suspenzija, blokade, lifetime, rok): Stripe kupac, pretplata i status isti', 'cus_cbc_test_1b|sub_cbc_test_1b|active', $r['stripe_customer'] . '|' . $r['stripe_subscription'] . '|' . $r['status'] );
		$check( 'nijedan poziv Stripeu iz administratorskih promjena', 0, is_file( $work . '/stripe-calls' ) ? count( file( $work . '/stripe-calls' ) ) : 0 );
		$check( 'računi (Parra) nepromijenjeni', (int) ( $state['invoices'] ?? -1 ), (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbc_parra_table() ) );
		$wpdb->update( cbc_license_table(), array( 'stripe_customer' => '', 'stripe_subscription' => '' ), array( 'id' => (int) $state['id'] ) );
		break;

	case 'regenerate':
		$old = (string) $row()['license_key'];
		$r   = cbc_license_regenerate( $row() );
		$new = is_wp_error( $r ) ? '' : (string) $r['license_key'];
		$check( 'novi ključ izdan, stari povučen', 'da|da', $yn( '' !== $new && $new !== $old ) . '|' . $yn( cbc_license_is_retired( $old ) ) );
		$check( 'stari ključ se ne izdaje ponovno', 'ne', $yn( cbc_license_is_retired( cbc_license_fresh_key() ) ) );
		file_put_contents( $work . '/old', $old );
		$give( $new );
		break;

	case 'revoke':
		$check( 'trajni opoziv s razlogom', 'ok|revoked', $err( cbc_license_set_state( $row(), 'revoked', 'Test 1b: opoziv' ) ) . '|' . cbc_license_state( $row() ) );
		$check( 'opozvana licenca: ponovna aktivacija i novi ključ odbijeni', 'greška|greška', $err( cbc_license_set_state( $row(), '', '' ) ) . '|' . $err( cbc_license_regenerate( $row() ) ) );
		break;

	case 'delete':
		// A second test license, deleted as the admin does it (no Stripe for a free license).
		$id  = cbc_license_issue( CBC_T_EMAIL, 'pro', time() + 7 * DAY_IN_SECONDS, false, '', '', array() );
		$del = is_wp_error( $id ) ? null : cbc_license_by_id( (int) $id );
		$key = is_array( $del ) ? (string) $del['license_key'] : '';
		$ok  = is_array( $del ) && cbc_admin_end_subscription( $del ) && cbc_admin_erase_license( $del );
		$check( 'brisanje licence (7 dana, Pro): obrisana, ključ povučen', 'da|da', $yn( $ok && null === cbc_license_by_id( (int) $id ) ) . '|' . $yn( '' !== $key && cbc_license_is_retired( $key ) ) );
		$give( $key );
		break;

	case 'history':
		$log  = array_merge( cbc_admin_log_for( (int) $state['id'] ), cbc_admin_log_user( CBC_T_EMAIL ) );
		$acts = array_unique( array_map( static fn( $e ) => (string) $e['action'], $log ) );
		sort( $acts );
		$want = array( 'block', 'delete', 'grant', 'issue', 'reactivate', 'regenerate', 'revoke', 'rights_reset', 'suspend', 'unblock' );
		$check( 'povijest bilježi radnje', implode( ',', $want ), implode( ',', array_values( array_intersect( $acts, $want ) ) ) );
		$reasons = implode( '|', array_filter( array_map( static fn( $e ) => (string) ( json_decode( (string) $e['detail'], true )['reason'] ?? '' ), $log ) ) );
		$check( 'povijest: razlozi suspenzije, blokade i opoziva', 'da|da|da', $yn( str_contains( $reasons, 'Test 1b: suspenzija' ) ) . '|' . $yn( str_contains( $reasons, 'Test 1b: blokada' ) ) . '|' . $yn( str_contains( $reasons, 'Test 1b: opoziv' ) ) );
		$keys = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_license_table() . ' WHERE email = %s', CBC_T_EMAIL ) );
		$blob = wp_json_encode( $log );
		$full = false;
		foreach ( array( trim( (string) @file_get_contents( $work . '/old' ) ), (string) ( $row()['license_key'] ?? '' ) ) as $k ) {
			$full = $full || ( '' !== $k && str_contains( (string) $blob, $k ) );
		}
		$check( 'povijest bez punih ključeva', 'ne', $yn( $full ) );
		break;

	case 'cleanup':
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . cbc_license_table() . ' WHERE email = %s', CBC_T_EMAIL ) ) );
		$all = array_values( array_unique( array_filter( array_merge( $ids, array( (int) ( $state['id'] ?? 0 ) ), array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT license_id FROM ' . cbc_admin_log_table() . ' WHERE user_email = %s', CBC_T_EMAIL ) ) ) ) ) ) );
		foreach ( $all as $id ) {
			$wpdb->delete( cbc_license_table(), array( 'id' => $id ) );
			$wpdb->delete( cbc_license_retired_table(), array( 'license_id' => $id ) );
			$wpdb->delete( cbc_license_blocks_table(), array( 'license_id' => $id ) );
			$wpdb->delete( cbc_license_installs_table(), array( 'license_id' => $id ) );
			$wpdb->delete( cbc_admin_log_table(), array( 'license_id' => $id ) );
		}
		$wpdb->delete( cbc_admin_log_table(), array( 'user_email' => CBC_T_EMAIL ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cbc_admin_log_table() . " WHERE license_id = 0 AND action IN ('block_global','unblock_global') AND detail LIKE %s", '%blokirana-1b.example%' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cbc_license_blocks_table() . ' WHERE host = %s', 'blokirana-1b.example' ) );
		$wpdb->delete( cbc_account_table(), array( 'email' => CBC_T_EMAIL ) );
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_license_table() . ' WHERE email = %s', CBC_T_EMAIL ) ) + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_account_table() . ' WHERE email = %s', CBC_T_EMAIL ) ) + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_admin_log_table() . ' WHERE user_email = %s', CBC_T_EMAIL ) );
		$check( 'testni podaci uklonjeni sa stranice (račun, licence, povijest, blokade, izvještaji)', 0, $left );
		break;
}

exit( $fails ? 1 : 0 );
PHP

# ---- The shop's side: the V2 plugin against the local site.
cat > "$WORK/shop.php" <<'PHP'
<?php
use ConnectByCode\License\License;
use ConnectByCode\Import\Targets;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Suppliers\Slots;

[ $work, $step ] = $args;

// Only the local copy of the site: any other request (connect.code.hr, any production host) is refused and fails.
$foreign = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $a, $url ) use ( &$foreign ) {
		$to = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . ':' . (int) wp_parse_url( $url, PHP_URL_PORT );
		if ( 'localhost:10044' === $to ) {
			return $pre;
		}
		$foreign[] = $to;
		return new WP_Error( 'http_request_failed', 'CBC test 1b-admin: samo lokalna kopija stranice' );
	},
	1,
	3
);

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$code   = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$key    = trim( (string) file_get_contents( $work . '/key' ) );
$limits = static fn(): string => implode( '/', array( License::suppliers_limit(), $yn( License::allows_brand_margin() ), $yn( License::allows_article_margin() ), $yn( License::allows_ean() ), $yn( License::allows_offers() ), $yn( License::allows_acf() ), $yn( License::allows_meta() ), $yn( License::allows_plugin_taxonomies() ) ) );

switch ( $step ) {
	case 'connect':
		$check( 'aktivacija ključa (potpis V2 sa stranice)', 'ok|da', $code( License::connect( $key ) ) . '|' . $yn( License::is_active() ) );
		$check( 'prava iz potpisa: dobavljači / brend / proizvod / isti SKU / pobjednik / ACF / meta / taksonomije', '3/da/ne/ne/ne/ne/da/ne', $limits() );
		$view = License::view();
		// 2.1.0 shows V1's license page texts (plan 0.1): „Postavljanje marže po brendu / na pojedinačnom artiklu”.
		$check( 'lifetime: „Ne istječe”, plan Starter, prava u popisu', 'Ne istječe|Starter|da|da', $view['expires_label'] . '|' . $view['plan'] . '|' . $yn( in_array( 'Postavljanje marže po brendu', $view['includes'], true ) ) . '|' . $yn( ! in_array( 'Postavljanje marže na pojedinačnom artiklu', $view['includes'], true ) ) );
		// Real enforcement points in 2.1.0 (the V2 Rules/Profile/Targets engine is removed): Margins::save()
		// keeps brand/article margins outside the plan, Import\Targets offers ACF fields, registered meta and
		// plugin taxonomies only with the right (checked again at every write), Slots::limit() the slots.
		// Sandbox only: a test supplier's margins (removed again), one registered meta, one taxonomy and an
		// ACF field group defined in this process.
		Margins::save( 'test-1b-admin', array( 'brands' => array( 'TestBrand' => 12 ), 'articles' => array( 'SKU-1B' => 7 ) ) );
		Margins::reread();
		$m = Margins::get( 'test-1b-admin' );
		Margins::forget( 'test-1b-admin' );
		$check( 'marže (Margins::save): brend se sprema, proizvod ne; mjesta dobavljača (Slots::limit)', 'da/ne|3', $yn( array() !== $m['brands'] ) . '/' . $yn( array() !== $m['articles'] ) . '|' . Slots::limit() );
		register_post_meta( 'product', 'cbc_test_1b_meta', array( 'single' => true, 'type' => 'string', 'show_in_rest' => true ) );
		register_taxonomy( 'cbc_test_1b_tax', 'product', array( 'public' => true, 'label' => 'CBC test' ) );
		if ( ! function_exists( 'acf_get_field_groups' ) ) {
			eval( 'function acf_get_field_groups( $a = array() ) { return array( array( "title" => "CBC test", "key" => "group_cbc_1b" ) ); } function acf_get_fields( $g ) { return array( array( "name" => "cbc_test_1b_acf", "label" => "CBC test", "type" => "text", "key" => "field_cbc_1b" ) ); } function update_field( ...$a ) { return true; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a stand-in ACF in the test process only.
		}
		Targets::reset();
		$offered = static fn( string $id ) => $yn( null !== Targets::get( $id ) );
		$check( 'odredišta (Import\\Targets): ACF ne, meta da, taksonomije ne', 'ne/da/ne', $offered( 'acf_cbc_test_1b_acf' ) . '/' . $offered( 'meta_cbc_test_1b_meta' ) . '/' . $offered( 'tax_cbc_test_1b_tax' ) );
		break;

	case 'refresh':
		[ , , $want, $label ] = array_pad( $args, 4, '' );
		$got = License::refresh( true );
		$check( $label, $want, ( '' === $got ? 'aktivna' : $got ) . '|' . $limits() . '|' . $yn( License::has_license() ) );
		break;

	case 'connect-new':
		$check( 'novi ključ radi', 'ok|da', $code( License::connect( $key ) ) . '|' . $yn( License::is_active() ) );
		break;

	case 'connect-refused':
		[ , , $want, $label ] = array_pad( $args, 4, '' );
		$check( $label, $want, $code( License::connect( $key ) ) . '|' . $yn( License::has_license() ) );
		break;
}

if ( array() !== $foreign ) {
	$check( 'zahtjevi samo prema lokalnoj kopiji stranice (localhost:10044)', 'nijedan drugi', implode( ',', array_unique( $foreign ) ) );
}
exit( $fails ? 1 : 0 );
PHP

CODE=0
sbx_wp eval 'echo CBC_VERSION;' > "$WORK/plugin-version"
run_site() { local r c; r="$(site_wp eval-file "$WORK/site.php" "$WORK" "$@" 2>&1)"; c=$?; [ $c -ne 0 ] && r="$r
KOD stranica $1: $c"; CODE=$(( CODE + c )); OUT="$OUT
$r"; }
run_shop() { local r c; r="$(sbx_wp eval-file "$WORK/shop.php" "$WORK" "$@" --require="$WORK/live-config.php" 2>&1)"; c=$?; [ $c -ne 0 ] && r="$r
KOD plugin $1: $c"; CODE=$(( CODE + c )); OUT="$OUT
$r"; }
section() { OUT="$OUT
== $1"; }

section "1. Izdavanje, prava, blokade, postojeće licence"
run_site issue
if [ -s "$WORK/key" ]; then
	section "2. Plugin: aktivacija i provođenje prava"
	run_shop connect
	run_site installs
	section "3. Vraćanje prava na paket i Osvježi"
	run_site reset
	run_shop refresh 'aktivna|1/ne/ne/ne/ne/ne/ne/ne|da' 'Osvježi: odmah prava paketa Starter'
	section "4. Suspenzija"
	run_site suspend
	run_shop refresh 'suspended|0/ne/ne/ne/ne/ne/ne/ne|da' 'suspendirana: odmah neaktivna, bez prava, ključ ostaje'
	run_site reactivate
	run_shop refresh 'aktivna|1/ne/ne/ne/ne/ne/ne/ne|da' 'ponovno aktivna'
	section "5. Blokada domene"
	run_site block
	run_shop refresh 'blocked|0/ne/ne/ne/ne/ne/ne/ne|da' 'domena blokirana: neaktivna, ključ ostaje'
	run_site unblock
	run_shop refresh 'aktivna|1/ne/ne/ne/ne/ne/ne/ne|da' 'deblokirana: aktivna'
	section "5a. Istek, darovani rok, blokada korisnika, Stripe netaknut"
	run_site stripe_mark
	run_site expire
	run_shop refresh 'expired|0/ne/ne/ne/ne/ne/ne/ne|da' 'istekla: odmah neaktivna, ključ ostaje'
	run_site grant
	run_shop refresh 'aktivna|1/ne/ne/ne/ne/ne/ne/ne|da' 'darovani rok: ponovno aktivna'
	run_site restore
	run_site account_block
	run_shop refresh 'suspended|0/ne/ne/ne/ne/ne/ne/ne|da' 'blokiran korisnik: licenca neaktivna, ključ ostaje'
	run_site account_unblock
	run_shop refresh 'aktivna|1/ne/ne/ne/ne/ne/ne/ne|da' 'odblokiran korisnik: aktivna'
	run_site stripe_check
	section "6. Novi ključ"
	run_site regenerate
	cp "$WORK/key" "$WORK/new"
	cp "$WORK/old" "$WORK/key"
	run_shop refresh 'revoked|0/ne/ne/ne/ne/ne/ne/ne|ne' 'stari ključ: odbijen kao opozvan, licenca uklonjena iz plugina'
	run_shop connect-refused 'revoked|ne' 'stari ključ: ponovna aktivacija odbijena'
	cp "$WORK/new" "$WORK/key"
	run_shop connect-new
	section "7. Opoziv i brisanje"
	run_site revoke
	run_shop refresh 'revoked|0/ne/ne/ne/ne/ne/ne/ne|ne' 'opozvana: odbijena, licenca uklonjena'
	run_site delete
	run_shop connect-refused 'revoked|ne' 'ključ obrisane licence: odbijen'
	section "8. Povijest"
	run_site history
else
	OUT="$OUT
FAIL  testna licenca izdana i ključ predan pluginu: očekivano da, dobiveno ne"
	CODE=1
fi
section "Čišćenje"
run_site cleanup

AFTER="$(sbx_wp eval 'echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ) ) );')"
if [ "$AFTER" != "$(cat "$WORK/before.json")" ]; then
	# Restore from the copy taken before the check (outside any check process), then compare again.
	cp "$WORK/before.json" "$WORK/restore.json"
	( sbx_wp eval "\$b = json_decode( (string) file_get_contents( '${WORK}/restore.json' ), true ); empty( \$b['had'] ) ? delete_option( 'cbc_hub_site' ) : update_option( 'cbc_hub_site', \$b['value'], false ); delete_transient( 'cbc_license_dropped' );" )
	AFTER="$(sbx_wp eval 'echo wp_json_encode( array( "had" => false !== get_option( "cbc_hub_site" ), "value" => get_option( "cbc_hub_site" ) ) );')"
fi
if [ "$AFTER" = "$(cat "$WORK/before.json")" ]; then
	OUT="$OUT
OK    licencna opcija izoliranog WordPressa vraćena na zatečeno stanje: očekivano isto, dobiveno isto"
else
	OUT="$OUT
FAIL  licencna opcija izoliranog WordPressa vraćena na zatečeno stanje: očekivano isto, dobiveno drugačije"
	CODE=1
fi
sbx_wp eval 'delete_transient( "cbc_license_dropped" );'
WARN="$(grep -E 'PHP (Warning|Notice|Deprecated|Fatal)' "$SBX/debug.log" 2>/dev/null | grep 'connect-by-code' | head -3)"
if [ -z "$WARN" ]; then OUT="$OUT
OK    debug.log bez upozorenja plugina: očekivano prazno, dobiveno prazno"; else OUT="$OUT
FAIL  debug.log bez upozorenja plugina: očekivano prazno, dobiveno $WARN"; fi
SHOP_AFTER="$(sbx_shop_digest)"
if [ -z "$SHOP_BEFORE" ]; then OUT="$OUT
INFO  baza trgovine nije čitljiva (MYSQL_HOME Site shella): usporedba trgovine preskočena (test je ionako ne otvara)"
elif [ "$SHOP_BEFORE" = "$SHOP_AFTER" ]; then OUT="$OUT
OK    stvarna trgovina netaknuta (licenca, postavke, ključevi; samo čitanje): očekivano isto, dobiveno isto"; else OUT="$OUT
FAIL  stvarna trgovina netaknuta (licenca, postavke, ključevi; samo čitanje): očekivano $SHOP_BEFORE, dobiveno $SHOP_AFTER"; fi

OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | sed '1{/^$/d;}'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
