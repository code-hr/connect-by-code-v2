#!/usr/bin/env bash
# Ručna provjera koraka 8.7.5, pristup pluginu (Postavke → Općenito): vlastita ovlast plugina na
# odabranim ulogama (i ulogama drugih pluginova), administrator uvijek ima pristup, korisnik bez
# pristupa ne vidi plugin i ne može pokrenuti njegove zahtjeve, pristup, licencu i brisanje podataka
# mijenja samo administrator, nijedna uloga ne dobiva WooCommerceove ovlasti, odabir se sprema i
# ponovno učitava, automatska sinkronizacija radi bez prijavljenog korisnika.
#
# Uloge se mijenjaju samo za vrijeme provjere i vraćaju točno kakve su bile (i nakon greške).
# Testni korisnici (cbc-test-k875-*), uloga cbc-test-k875-role, dobavljač test-k875-x i njegovi
# proizvodi (SKU CBC-TEST-K875X-*) na kraju se uklanjaju. Bez mreže i bez poziva dobavljaču.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-5-pristup.sh
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-pristup)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/access.php" <<'PHP'
<?php
use ConnectByCode\Admin\Access;
use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;

global $wpdb;

[ $work ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$role  = 'cbc-test-k875-role';

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test pristup: bez HTTP zahtjeva' ) );

// Every role's capabilities as they are now, to compare and to restore.
$caps     = static fn() => array_map( static fn( $r ) => $r->capabilities, array_filter( wp_roles()->role_objects, static fn( $id ) => $id !== $role, ARRAY_FILTER_USE_KEY ) );
$snapshot = $caps();
$restored = false;
$restore  = static function () use ( &$restored, $snapshot, $role, $wpdb ): void {
	if ( $restored ) {
		return;
	}
	$restored = true;
	foreach ( get_users( array( 'search' => 'cbc-test-k875-*', 'search_columns' => array( 'user_login' ), 'fields' => 'ID' ) ) as $user ) {
		wp_delete_user( (int) $user );
	}
	remove_role( $role );
	foreach ( $snapshot as $id => $had ) {
		$now = get_role( $id );
		if ( $now && ! empty( $had[ Admin::CAPABILITY ] ) !== $now->has_cap( Admin::CAPABILITY ) ) {
			empty( $had[ Admin::CAPABILITY ] ) ? $now->remove_cap( Admin::CAPABILITY ) : $now->add_cap( Admin::CAPABILITY );
		}
	}
	foreach ( $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K875X-%'" ) as $product ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_delete_post( (int) $product, true );
	}
	if ( Profiles::get( 'test-k875-x' ) ) {
		Profiles::delete( 'test-k875-x' );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = 'test-k875-x'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	delete_option( 'cbc_rules_test-k875-x' );
};
// A fatal error still restores the roles.
register_shutdown_function( $restore );

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$log_from = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_log" );

// Admin (and with it Access) is registered in wp-admin requests only: this test is one.
has_filter( 'user_has_cap', array( Access::class, 'administrator' ) ) || Access::register();

try {
	add_role( $role, 'CBC test uloga', array( 'read' => true ) );
	$user = static fn( string $login, string $as ) => (int) wp_insert_user( array( 'user_login' => 'cbc-test-k875-' . $login, 'user_pass' => wp_generate_password(), 'user_email' => 'cbc-test-k875-' . $login . '@example.invalid', 'role' => $as ) );
	$sm   = $user( 'sm', 'shop_manager' );
	$own  = $user( 'role', $role );
	$sub  = $user( 'sub', 'subscriber' );
	$can  = static fn( int $id ) => user_can( $id, Admin::CAPABILITY );
	$post = static fn( array $roles, int $as ) => cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'general', 'roles' => $roles ), $as, true );
	$page = static function ( int $as, string $tab ) {
		$_GET = array( 'tab' => $tab );
		$r    = cbc_test_call( array( Settings_Page::class, 'render' ), array(), $as );
		$_GET = array();

		return $r;
	};
	// The roles picked in the rendered dropdown (an administrator role is shown selected and fixed).
	$picked = static function () use ( $page, $admin ): string {
		$html = $page( $admin, 'general' )['body'];
		preg_match( '#name="roles\[\]"[^>]*>(.*?)</select>#s', $html, $m );
		preg_match_all( '#<option value="([^"]+)"\s+selected#', $m[1] ?? '', $v );

		return implode( ',', $v[1] );
	};

	echo "== 1. Prijelaz: dosadašnji pristup ostaje\n";
	$check( 'ovlast plugina na ulogama s manage_woocommerce (Administrator, Voditelj trgovine)', 'da/da', $yn( get_role( 'administrator' )->has_cap( Admin::CAPABILITY ) ) . '/' . $yn( ! get_role( 'shop_manager' ) || get_role( 'shop_manager' )->has_cap( Admin::CAPABILITY ) ) );
	$check( 'shema plugina je migrirana', \ConnectByCode\Database\Schema::VERSION, (int) get_option( 'cbc_schema_version' ) );

	echo "== 2. Popis uloga i spremanje\n";
	$roles = Access::roles();
	$check( 'popis sadrži sve registrirane uloge, i uloge drugih pluginova', count( wp_roles()->role_objects ) . '/da', count( $roles ) . '/' . $yn( isset( $roles[ $role ] ) ) );
	$check( 'administrator odabran i ne može se ukloniti; ostali se mogu', 'da/da/ne', $yn( $roles['administrator']['access'] ) . '/' . $yn( $roles['administrator']['fixed'] ) . '/' . $yn( $roles['shop_manager']['fixed'] ) );
	$html = $page( $admin, 'general' )['body'];
	$check( 'Općenito: višestruki padajući izbornik, administrator odabran i zaključan, gumb Spremi', 'da/da/da', $yn( preg_match( '#<select id="cbc-settings-roles" name="roles\[\]" multiple data-cbc-dropdown\s*>#', $html ) ) . '/' . $yn( preg_match( '#value="administrator"\s+selected=\'selected\'\s+disabled=\'disabled\'#', $html ) ) . '/' . $yn( str_contains( $html, 'btn--saved' ) && str_contains( $html, 'value="general"' ) ) );
	$check( 'tekst bez tehničkog naziva ovlasti', 'ne', $yn( str_contains( $html, 'manage_woocommerce' ) || str_contains( $html, 'manage_options' ) ) );

	$r = $post( array(), $admin );
	$check( 'administrator uklanja Voditelja trgovine; administrator ostaje bez obzira na odabir', '302/ne/da/da', $r['status'] . '/' . $yn( $can( $sm ) ) . '/' . $yn( $can( $admin ) ) . '/' . $yn( get_role( 'administrator' )->has_cap( Admin::CAPABILITY ) ) );
	$r = $post( array( 'shop_manager', $role ), $admin );
	$check( 'administrator uključuje Voditelja trgovine i vlastitu ulogu', '302/da/da/ne', $r['status'] . '/' . $yn( $can( $sm ) ) . '/' . $yn( $can( $own ) ) . '/' . $yn( $can( $sub ) ) );
	$check( 'odabir spremljen i ponovno učitan na stranici', implode( ',', array_keys( array_filter( Access::roles(), static fn( $r ) => $r['access'] ) ) ), $picked() );
	$check( 'nepoznata uloga i ne-tekst se zanemaruju', '302/' . count( wp_roles()->role_objects ), $post( array( 'nepostoji', array( 'x' ) , 'shop_manager', $role ), $admin )['status'] . '/' . count( wp_roles()->role_objects ) );
	$changed = array_keys( array_filter( $caps(), static fn( $now, $id ) => array_diff_key( $now, array( Admin::CAPABILITY => 1 ) ) != array_diff_key( $snapshot[ $id ] ?? array(), array( Admin::CAPABILITY => 1 ) ), ARRAY_FILTER_USE_BOTH ) );
	$check( 'nijedna uloga nije dobila ni izgubila drugu ovlast (WooCommerce, WordPress)', '-', implode( ',', $changed ) ?: '-' );
	$check( 'vlastita uloga nije dobila manage_woocommerce', 'ne', $yn( user_can( $own, 'manage_woocommerce' ) ) );

	echo "== 3. Korisnik s pristupom (vlastita uloga, bez WooCommerceovih ovlasti)\n";
	wp_set_current_user( $own );
	$check( 'WooCommerce ga ne izbacuje iz wp-admina', 'ne', $yn( apply_filters( 'woocommerce_prevent_admin_access', true ) ) );
	$check( 'otvara Postavke (tab Proizvodi)', '200/da', ( $r = $page( $own, 'products' ) )['status'] . '/' . $yn( str_contains( $r['body'], 'name="create"' ) ) );
	$check( 'AJAX pokretanje prolazi provjeru ovlasti (bez dobavljača: 400, ne 403)', 400, cbc_test_call( array( Supplier_List::class, 'run' ), array(), $own, true )['status'] );
	$gen = $page( $own, 'general' )['body'];
	$check( 'Općenito: vidi uloge, izbornik onemogućen, nema Spremi', 'da/ne', $yn( preg_match( '#name="roles\[\]" multiple data-cbc-dropdown\s+disabled#', $gen ) ) . '/' . $yn( str_contains( $gen, 'btn--saved' ) ) );
	$check( 'Napredno: nema opasne zone (brisanje podataka)', 'ne', $yn( str_contains( $page( $own, 'advanced' )['body'], 'name="erase"' ) ) );

	echo "== 4. Samo administrator mijenja pristup, licencu i brisanje podataka\n";
	$r = $post( array( 'shop_manager', $role, 'subscriber' ), $sm );
	$check( 'Voditelj trgovine ne može dodati ulogu (ni sebi ni drugima)', '403/ne', $r['status'] . '/' . $yn( $can( $sub ) ) );
	$r = $post( array(), $own );
	$check( 'korisnik s pristupom ne može ukloniti pristup drugima', '403/da', $r['status'] . '/' . $yn( $can( $sm ) ) );
	$check( 'Napredno (brisanje pri deinstalaciji) odbijeno', 403, cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'advanced', 'erase' => '1' ), $sm, true )['status'] );
	$check( 'licenca: aktivacija i odspajanje odbijeni, stranica nije dostupna', '403/403/ne', cbc_test_call( array( new Admin(), 'activate_license' ), array( 'cbc_license_key' => 'x' ), $sm, true )['status'] . '/' . cbc_test_call( array( new Admin(), 'deactivate_license' ), array(), $sm, true )['status'] . '/' . $yn( user_can( $sm, Admin::ADMIN ) ) );
	$check( 'ostali tabovi rade za korisnika s pristupom (Sinkronizacija: neispravan unos, ne 403)', 302, cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'sync', 'offer_interval' => '7' ), $sm, true )['status'] );
	delete_transient( 'cbc_settings_error_' . $sm );
	$check( 'korisnik bez prijave ne može ništa', '403/403', $post( array( $role ), 0 )['status'] . '/' . cbc_test_call( array( Supplier_List::class, 'run' ), array(), 0, true )['status'] );
	$check( 'administrator bez nonce-a odbijen', 403, cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'general' ), $admin )['status'] );

	echo "== 5. Korisnik bez pristupa\n";
	$r = $post( array( $role ), $admin );
	wp_set_current_user( $sm );
	$check( 'Voditelju trgovine uklonjen pristup: nema ovlasti plugina (izbornik se ne prikazuje)', 'ne/da', $yn( current_user_can( Admin::CAPABILITY ) ) . '/' . $yn( current_user_can( 'manage_woocommerce' ) ) );
	foreach ( array( 'Postavke' => array( Settings_Page::class, 'render' ), 'Dobavljači' => array( Supplier_List::class, 'render' ), 'Dobavljač' => array( Supplier_Page::class, 'render' ), 'Novi dobavljač' => array( Wizard::class, 'render' ) ) as $label => $render ) {
		$r = cbc_test_call( $render, array(), $sm );
		$check( "izravni URL: {$label} odbijeno", 'da', $yn( 200 !== $r['status'] && ! str_contains( $r['body'], 'data-cbc-root' ) ) );
	}
	$check( 'AJAX (pokretanje, napredak, uzorak) odbijen', '403/403/403', cbc_test_call( array( Supplier_List::class, 'run' ), array(), $sm, true )['status'] . '/' . cbc_test_call( array( Supplier_List::class, 'progress' ), array(), $sm, true )['status'] . '/' . cbc_test_call( array( Supplier_Page::class, 'sample' ), array(), $sm, true )['status'] );
	$check( 'admin-post (spremanje postavki, dobavljača, pauza, brisanje) odbijen', '403/403/403/403', cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'products' ), $sm, true )['status'] . '/' . cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'x' ), $sm, true )['status'] . '/' . cbc_test_call( array( Supplier_List::class, 'pause' ), array(), $sm, true )['status'] . '/' . cbc_test_call( array( Supplier_List::class, 'delete' ), array(), $sm, true )['status'] );
	$check( 'pretplatnik i dalje bez pristupa', 'ne/403', $yn( $can( $sub ) ) . '/' . cbc_test_call( array( Supplier_List::class, 'run' ), array(), $sub, true )['status'] );
	$check( 'vraćanje Voditelju trgovine', 'da', $yn( 302 === $post( array( 'shop_manager' ), $admin )['status'] && $can( $sm ) ) );

	echo "== 6. Automatska sinkronizacija ne ovisi o ulogama\n";
	$post( array(), $admin );
	wp_set_current_user( 0 );
	$feed = $work . '/x.xml';
	file_put_contents( $feed, '<?xml version="1.0" encoding="UTF-8"?><r><p><code>CBC-TEST-K875X-1</code><name>CBC test pristup 1</name><price>10</price><q>5</q></p></r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$profile = Profiles::save( array( 'id' => 'test-k875-x', 'name' => 'CBC test pristup', 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'q' ) ) ) ) );
	$margin  = Rules::for( $profile );
	$margin->set_default( 0.2 );
	$margin->save();
	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $feed ) );
	$r = ( new Applier() )->run( Profiles::get( 'test-k875-x' ) );
	$check( 'bez prijavljenog korisnika i bez ijedne uloge osim administratora: uvoz stvara proizvod', '1/0', (int) ( $r['created'] ?? 0 ) . '/' . (int) get_current_user_id() );
	$check( 'pozadinski kod ne provjerava ovlasti korisnika', 0, (int) shell_exec( 'grep -rl "current_user_can" ' . escapeshellarg( CBC_PATH . 'includes' ) . '/{Import,Schedule,Cli,Source,Reader,Profile} 2>/dev/null | wc -l' ) );
} finally {
	$restore();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_log WHERE supplier = '' AND event = 'settings' AND id > %d", $log_from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	wp_roles()->for_site();
	echo "      uklonjeno: testni korisnici, uloga, dobavljač test-k875-x i proizvod\n";
	$check( 'ovlasti svih uloga točno kakve su bile', md5( serialize( $snapshot ) ), md5( serialize( $caps() ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/access.php" "$WORK" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
