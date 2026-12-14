#!/usr/bin/env bash
# Ručna provjera koraka 8.7.5 (globalne postavke i životni ciklus proizvoda): stranica Postavke
# (tabovi, spremanje samo svog taba, provjera vrijednosti i ovlasti, spremanje ništa ne pokreće),
# jedan resolver pravila (globalna, prilagođena po dobavljaču, povratak na globalna čuva kopiju),
# novi proizvodi (stvaranje, bez zalihe kasnije, po narudžbi, status), postojeći proizvodi (nema
# zalihe, nestao iz kataloga, isključena kategorija, pauza, uklanjanje: nedostupan, skica, smeće,
# zadrži; vraćanje bez duplikata, ručni status ostaje, neuspješan dohvat ništa ne mijenja), više
# dobavljača (pravilo vrijedi tek kad nitko ne nudi, redoslijed obrade ne odlučuje), proizvodi
# trgovine (Ne mijenjaj / cijena i zaliha / potpuno, samo uz potvrdu, šifra se ne mijenja) i
# proizvodi dobavljača bez veze (slučaj MICROLINE: zaštita od masovne promjene, pregled, primjena) i
# obavijesti (upozorenje jednom, u obavijesti plugina; Status kratak; bez admin_notices) i raspored
# taba Postavke dobavljača (četiri reda, upozorenje uz Postojeće proizvode dobavljača).
#
# Dobavljači su test-k875-* i čitaju lokalne datoteke prijenosom „file”: nema mreže ni poziva
# dobavljaču. Proizvodi su izolirani (SKU CBC-TEST-K875-*, EAN iz GS1 raspona 200–299). Globalne
# postavke plugina mijenjaju se samo za vrijeme provjere i vraćaju se točno kakve su bile. Na kraju
# se testni dobavljači, njihovi proizvodi (i iz smeća), staging, veze, log i zadaci uklanjaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-5.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-5.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak875)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k875.php" <<'PHP'
<?php
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Lifecycle;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Sweep;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $work, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$links = $wpdb->prefix . 'cbc_links';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$sub   = (int) ( get_users( array( 'role' => 'subscriber', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test K875: bez HTTP zahtjeva' ) );

$real = static function () use ( $wpdb, $links ): string {
	$rows  = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, in_stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$state = $wpdb->get_results( "SELECT p.ID, p.post_status, s.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_stock_status' LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = '_sku' WHERE p.post_type = 'product' AND ( k.meta_value IS NULL OR k.meta_value NOT LIKE 'CBC-TEST-K875-%' ) ORDER BY p.ID", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', count( $state ), count( $rows ), md5( serialize( array( $rows, $state ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k875-' ) ) );
$clean = static function () use ( $wpdb, $ours ): int {
	// Every product of the test: by its SKU (also the shop's own and the trashed ones).
	$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K875-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $ids as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k875-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( array( 'cbc_sweep', 'cbc_withdraw' ) as $option ) {
		$left = get_option( $option, array() );
		if ( is_array( $left ) ) {
			update_option( $option, array_filter( $left, static fn( $k ) => ! str_starts_with( (string) $k, 'test-k875-' ), ARRAY_FILTER_USE_KEY ), false );
		}
	}
	update_option( 'cbc_withheld', array_values( array_filter( Lifecycle::withheld(), static fn( $s ) => ! str_starts_with( $s, 'test-k875-' ) ) ), false );
	foreach ( array( 'test-k875-a', 'test-k875-b', 'test-k875-g', 'test-k875-n', 'test-k875-l', 'test-k875-o', 'test-k875-p' ) as $id ) {
		delete_transient( Supplier_Page::PREVIEW . $id );
		delete_option( 'cbc_rules_' . $id );
		Alerts::forget( $id );
		foreach ( array( Sweep::HOOK, Withdrawal::HOOK ) as $hook ) {
			as_unschedule_all_actions( $hook, array( $id ) );
		}
	}

	return count( $ids );
};

if ( $ours() || $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K875-%'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$before   = $real();
$stored   = static fn() => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) );
$in_db    = $stored();
$log_from = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_log" );

// The global settings this test saves live only in this process: never in the database, so a real
// supplier's sync running meanwhile is not affected, and a fatal error leaves nothing to restore.
cbc_test_isolate_settings();
$global  = get_option( Settings::OPTION );
$restore = static fn() => update_option( Settings::OPTION, $global, false );
$jobs     = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status = 'pending' AND hook LIKE 'cbc\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

$n    = 0;
$file = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$ean   = static function ( string $base ): string {
	$full = str_pad( $base, 12, '0', STR_PAD_LEFT );
	for ( $i = 0, $sum = 0; $i < 12; $i++ ) {
		$sum += (int) $full[ $i ] * ( 0 === $i % 2 ? 1 : 3 );
	}

	return $full . ( ( 10 - $sum % 10 ) % 10 );
};
$rules = array( array( 'op' => '=', 'value' => 'Da', 'status' => 'instock' ), array( 'op' => '=', 'value' => 'Ne', 'status' => 'outofstock' ), array( 'op' => '=', 'value' => 'Narudzba', 'status' => 'onbackorder' ) );
$save  = static function ( string $id, array $extra = array() ) use ( $rules ): Profile {
	$profile = Profiles::save( array_merge( array( 'id' => $id, 'name' => 'CBC test ' . $id, 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'ean' => 'ean', 'cost' => 'price', 'stock' => array( 'path' => 'q', 'mode' => 'status', 'rules' => $rules ), 'category_path' => 'kat' ) ) ) ), $extra ) );
	$set     = Rules::for( $profile );
	$set->set_default( 0.2 );
	$set->save();

	return $profile;
};
// One product: sku suffix, stock (Da, Ne, Narudzba), category, cost, EAN base.
$item  = static fn( string $sku, string $q = 'Da', string $kat = 'cbc-test K875', string $price = '10', string $code = '' ) => "<p><code>CBC-TEST-K875-{$sku}</code><name>CBC test K875 {$sku}</name>" . ( '' !== $code ? "<ean>{$code}</ean>" : '' ) . "<price>{$price}</price><q>{$q}</q><kat>{$kat}</kat></p>";
$fetch = static fn( string $id, string $xml ) => ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $xml ) ) )[0] ?? array();
$apply = static fn( string $id ) => ( new Applier() )->run( Profiles::get( $id ) );
$run   = static function ( string $id, string $xml ) use ( $fetch, $apply ): array {
	$fetch( $id, $xml );

	return $apply( $id );
};
$pid   = static fn( string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s ORDER BY post_id LIMIT 1", 'CBC-TEST-K875-' . $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$count = static fn( string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s", 'CBC-TEST-K875-' . $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$state = static function ( string $sku ) use ( $pid ): string {
	$id = $pid( $sku );
	clean_post_cache( $id );
	$p = $id ? wc_get_product( $id ) : null;

	return $p ? get_post_status( $id ) . '/' . $p->get_stock_status() : '-';
};
$own   = static function ( string $id, array $values ): void {
	Settings::save_custom( $id, true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), $values ) );
};
$sweep = static function ( string $id ): void {
	for ( $i = 0; $i < 20 && isset( Sweep::pending()[ $id ] ); $i++ ) {
		Sweep::handle( $id );
	}
	as_unschedule_all_actions( Sweep::HOOK, array( $id ) );
};
$saved = static fn( array $r ) => preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : ( (string) get_transient( 'cbc_supplier_error_' . get_current_user_id() ) ?: (string) get_transient( 'cbc_settings_error_' . get_current_user_id() ) ?: '-' );

try {
	echo "== 1. Stranica Postavke: tabovi, spremanje, ovlasti\n";
	$page = static function ( string $tab ) use ( $admin ): string {
		wp_set_current_user( $admin );
		$_GET = array( 'tab' => $tab );
		ob_start();
		Settings_Page::render();
		$_GET = array();

		return (string) ob_get_clean();
	};
	$html = $page( 'products' );
	$check( 'pet tabova kao na stranici dobavljača, aktivni označen', '5/products', substr_count( $html, 'data-settings-tab=' ) . '/' . ( preg_match( '#data-settings-tab="(\w+)" aria-current="page"#', $html, $m ) ? $m[1] : '-' ) );
	$check( 'Proizvodi: novi proizvodi, pet situacija, proizvodi trgovine, preskoči bez fotografije', 'da/5/3/da', $yn( str_contains( $html, 'name="create"' ) && str_contains( $html, 'name="skip_out_of_stock"' ) && str_contains( $html, 'name="backorder"' ) && str_contains( $html, 'name="status"' ) ) . '/' . preg_match_all( '#name="(out_of_stock|gone|excluded|paused|removed)"#', $html ) . '/' . substr_count( $html, 'name="adopt"' ) . '/' . $yn( str_contains( $html, 'name="skip_no_image"' ) ) );
	$check( 'statusi novih proizvoda (WordPress)', 'publish,draft,pending,private', implode( ',', preg_match( '#name="status"[^>]*>(.*?)</select>#s', $html, $m ) && preg_match_all( '#value="(\w+)"#', $m[1], $v ) ? $v[1] : array() ) );
	$check( 'zadano: smeće nije odabrano nijednom pravilu, zadrži samo kod pauze', 'unavailable/unavailable/unavailable/keep/unavailable', implode( '/', array_map( static fn( $k ) => Settings::PRODUCT[ $k ], array( 'out_of_stock', 'gone', 'excluded', 'paused', 'removed' ) ) ) );
	$prices = $page( 'prices' );
	$check( 'Cijene: stvarna valuta trgovine, zadana marža i pravilo kao početne vrijednosti novih dobavljača', 'da/da/da', $yn( str_contains( $prices, get_woocommerce_currency() ) ) . '/' . $yn( str_contains( $prices, 'name="margin"' ) && str_contains( $prices, 'name="winner_rule"' ) ) . '/' . $yn( str_contains( $prices, 'Početne vrijednosti novih dobavljača' ) ) );
	$check( 'Sinkronizacija: raspored novih dobavljača; Općenito: odabir uloga s pristupom, bez lažne e-pošte', 'da/da/da', $yn( str_contains( $page( 'sync' ), 'name="offer_interval"' ) ) . '/' . $yn( str_contains( $page( 'general' ), 'name="roles[]"' ) ) . '/' . $yn( str_contains( $page( 'general' ), 'ne šalje e-poštu' ) ) );
	$adv = $page( 'advanced' );
	$check( 'Napredno: brisanje pri deinstalaciji zadano isključeno, navodi što ostaje (proizvodi i narudžbe)', 'ne/da', $yn( preg_match( '#name="erase" value="1"\s+checked#', $adv ) ) . '/' . $yn( str_contains( $adv, 'narudžbe uvijek ostaju' ) ) );

	update_option( Settings::OPTION, array_merge( Settings::all(), array( 'margin' => 0.15 ) ), false );
	$jobs_before = $jobs();
	$r           = cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'products', 'create' => '1', 'backorder' => '1', 'status' => 'draft', 'adopt' => 'none', 'out_of_stock' => 'unavailable', 'gone' => 'draft', 'excluded' => 'unavailable', 'paused' => 'keep', 'removed' => 'unavailable' ), $admin, true );
	$check( 'spremanje Proizvoda: preusmjerenje s porukom; marža iz Cijena ostaje', 'da/draft/draft/0.15', $yn( str_contains( $r['redirect'], 'cbc_saved=1' ) ) . '/' . Settings::all()['status'] . '/' . Settings::all()['gone'] . '/' . Settings::all()['margin'] );
	$check( 'spremanje prolazi stvarni kod, a postavke u bazi za vrijeme testa ostaju netaknute', md5( (string) $in_db ), md5( (string) $stored() ) );
	$check( 'spremanje ništa ne pokreće: nema novih zadataka, proizvodi i veze nepromijenjeni', '0/' . $before, ( $jobs() - $jobs_before ) . '/' . $real() );
	$r = cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'products', 'status' => 'nepostoji', 'gone' => 'delete' ), $admin, true );
	$check( 'nedopuštena vrijednost odbijena, ništa se ne sprema', 'da/draft', $yn( str_contains( (string) get_transient( 'cbc_settings_error_' . $admin ), 'nije dopuštena' ) ) . '/' . Settings::all()['status'] );
	delete_transient( 'cbc_settings_error_' . $admin );
	$check( 'nepoznat tab 400; bez nonce-a ili ovlasti odbijeno', '400/403/403', cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'x' ), $admin, true )['status'] . '/' . cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'products' ), $admin, false )['status'] . '/' . cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'products' ), $sub, true )['status'] );
	$r = cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'prices', 'margin' => '25', 'winner_rule' => 'price' ), $admin, true );
	$check( 'Cijene: marža 25 % (udio), Proizvodi ostaju', '0.25/draft', Settings::all()['margin'] . '/' . Settings::all()['status'] );
	$r = cbc_test_call( array( Settings_Page::class, 'save' ), array( 'cbc_tab' => 'sync', 'offer_interval' => '7', 'content_interval' => '86400' ), $admin, true );
	$check( 'raspored izvan popisa intervala odbijen', '3600', Settings::all()['offer_interval'] );
	$_GET     = array();
	$cbc_hint = static fn( string $text ): string => '';
	ob_start();
	include CBC_PATH . 'templates/wizard/step-categories.php';
	$check( 'čarobnjak: zadana marža predpopunjena iz Postavki (25)', '25', preg_match( '#name="margin"[^>]*value="([^"]*)"#', (string) ob_get_clean(), $m ) ? $m[1] : '-' );
	$r = cbc_test_call( array( Settings_Page::class, 'clean' ), array(), $admin, true );
	$check( 'Napredno: čišćenje privremenih datoteka javlja broj', 'da', $yn( str_contains( $r['redirect'], 'cbc_cleaned=' ) ) );

	echo "== 2. Jedan resolver: globalno, prilagođeno, povratak\n";
	update_option( Settings::OPTION, array_merge( $global, array( 'status' => 'publish', 'gone' => 'unavailable' ) ), false );
	$save( 'test-k875-n' );
	$check( 'dobavljač bez vlastitih pravila slijedi globalna (i njihovu promjenu)', 'publish/private', Settings::for( 'test-k875-n' )['status'] . '/' . ( function () {
		Settings::save( 'products', array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), array( 'status' => 'private' ) ) );

		return Settings::for( 'test-k875-n' )['status'];
	} )() );
	$tab = static function ( string $id ) use ( $admin ): string {
		wp_set_current_user( $admin );
		$_GET = array( 'supplier' => $id, 'tab' => 'settings' );
		ob_start();
		Supplier_Page::render();
		$_GET = array();

		return (string) ob_get_clean();
	};
	$t = $tab( 'test-k875-n' );
	$check( 'tab Postavke dobavljača: zadano „Koristi globalne postavke”, polja zatvorena', 'global/da', ( preg_match( '#name="rules" value="(\w+)"\s+checked#', $t, $m ) ? $m[1] : '-' ) . '/' . $yn( str_contains( $t, 'data-supplier-rules-fields hidden disabled' ) ) );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-n', 'cbc_section' => 'products', 'rules' => 'custom' ), $admin, true );
	$check( 'prvo uključivanje prilagođenih bez polja: kopija globalnih', 'rules/1/private', $saved( $r ) . '/' . (int) Settings::custom( 'test-k875-n' )['custom'] . '/' . Settings::for( 'test-k875-n' )['status'] );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array_merge( array( 'cbc_supplier' => 'test-k875-n', 'cbc_section' => 'products', 'rules' => 'custom' ), array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), array( 'status' => 'pending', 'gone' => 'trash' ) ), $admin, true );
	$check( 'prilagođena pravila spremljena; globalna se ne mijenjaju', 'pending/trash/private', Settings::for( 'test-k875-n' )['status'] . '/' . Settings::for( 'test-k875-n' )['gone'] . '/' . Settings::all()['status'] );
	cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-n', 'cbc_section' => 'products', 'rules' => 'global' ), $admin, true );
	$check( 'povratak na globalna: vrijede globalna, prilagođena kopija ostaje za kasnije', 'private/pending', Settings::for( 'test-k875-n' )['status'] . '/' . ( Settings::custom( 'test-k875-n' )['values']['status'] ?? '-' ) );
	$check( 'prilagođena nedopuštena vrijednost odbijena', 'da', $yn( str_contains( $saved( cbc_test_call( array( Supplier_Page::class, 'save' ), array_merge( array( 'cbc_supplier' => 'test-k875-n', 'cbc_section' => 'products', 'rules' => 'custom' ), array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), array( 'removed' => 'delete' ) ), $admin, true ) ), 'nije dopuštena' ) ) );
	delete_transient( 'cbc_supplier_error_' . $admin );
	$check( 'pretplatnik ne sprema pravila dobavljača', 403, cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-n', 'cbc_section' => 'products', 'rules' => 'custom' ), $sub, true )['status'] );
	$restore();

	echo "== 3. Novi proizvodi\n";
	$feed3 = $item( 'N1', 'Da' ) . $item( 'N2', 'Ne' ) . $item( 'N3', 'Narudzba' );
	$own( 'test-k875-n', array( 'create' => '' ) );
	$r = $run( 'test-k875-n', $feed3 );
	$check( 'stvaranje isključeno: ništa novo, razlog create_off', '0/3', $r['created'] . '/' . ( $r['skipped']['create_off'] ?? 0 ) );
	$own( 'test-k875-n', array( 'skip_out_of_stock' => '1', 'backorder' => '', 'status' => 'draft' ) );
	$r = $apply( 'test-k875-n' );
	$check( 'bez zalihe preskočen, po narudžbi isključen, na zalihi stvoren kao skica', '1/1/1/draft/instock', $r['created'] . '/' . ( $r['skipped']['out_of_stock'] ?? 0 ) . '/' . ( $r['skipped']['backorder'] ?? 0 ) . '/' . $state( 'N1' ) );
	$own( 'test-k875-n', array( 'skip_out_of_stock' => '1', 'backorder' => '1', 'status' => 'private' ) );
	$r = $run( 'test-k875-n', $item( 'N1', 'Da' ) . $item( 'N2', 'Da' ) . $item( 'N3', 'Narudzba' ) );
	$check( 'kasnije: N2 na zalihi stvoren, po narudžbi stvoren; status samo novima (N1 ostaje skica)', '2/private/onbackorder/draft', $r['created'] . '/' . get_post_status( $pid( 'N2' ) ) . '/' . wc_get_product( $pid( 'N3' ) )->get_stock_status() . '/' . get_post_status( $pid( 'N1' ) ) );

	echo "== 4. Postojeći proizvodi: nestao, nema zalihe, isključena kategorija, neuspješan dohvat\n";
	$save( 'test-k875-l' );
	$all = static fn( array $over = array() ) => implode( '', array_map( static fn( $s ) => $over[ $s ] ?? $item( $s ), array( 'L1', 'L2', 'L3', 'L4', 'L5' ) ) );
	$run( 'test-k875-l', $all() );
	$l1 = $pid( 'L1' );
	$check( 'pet proizvoda stvoreno, objavljeno, na zalihi', 'publish/instock', $state( 'L1' ) );
	$own( 'test-k875-l', array( 'gone' => 'draft' ) );
	$run( 'test-k875-l', implode( '', array( $item( 'L2' ), $item( 'L3' ), $item( 'L4' ), $item( 'L5' ) ) ) );
	$auto = get_post_meta( $l1, Lifecycle::META, true );
	$check( 'nestao iz kataloga (pravilo skica): skica, nema na zalihi, zapisano prijašnje stanje i razlog', 'draft/outofstock/publish/gone', $state( 'L1' ) . '/' . ( $auto['status'] ?? '-' ) . '/' . ( $auto['reason'] ?? '-' ) );
	$run( 'test-k875-l', $all() );
	$check( 'vratio se: objavljen, na zalihi, isti proizvod, oznaka uklonjena', 'publish/instock/1/1/ne', $state( 'L1' ) . '/' . $count( 'L1' ) . '/' . (int) ( $pid( 'L1' ) === $l1 ) . '/' . $yn( get_post_meta( $l1, Lifecycle::META, true ) ) );
	$own( 'test-k875-l', array( 'gone' => 'trash' ) );
	$run( 'test-k875-l', implode( '', array( $item( 'L2' ), $item( 'L3' ), $item( 'L4' ), $item( 'L5' ) ) ) );
	$check( 'nestao (pravilo smeće): u smeću, ne briše se trajno', 'trash', get_post_status( $l1 ) );
	$run( 'test-k875-l', $all() );
	$check( 'vratio se iz smeća: isti proizvod, objavljen, bez duplikata', 'publish/instock/1/1', $state( 'L1' ) . '/' . $count( 'L1' ) . '/' . (int) ( $pid( 'L1' ) === $l1 ) );
	$own( 'test-k875-l', array( 'gone' => 'draft' ) );
	$run( 'test-k875-l', implode( '', array( $item( 'L2' ), $item( 'L3' ), $item( 'L4' ), $item( 'L5' ) ) ) );
	wp_update_post( array( 'ID' => $l1, 'post_status' => 'pending' ) );
	$run( 'test-k875-l', $all() );
	$check( 'status koji je trgovina ručno promijenila ostaje (ne objavljuje se sam)', 'pending', get_post_status( $l1 ) );
	wp_update_post( array( 'ID' => $l1, 'post_status' => 'publish' ) );
	$own( 'test-k875-l', array( 'out_of_stock' => 'draft' ) );
	$run( 'test-k875-l', $all( array( 'L2' => $item( 'L2', 'Ne' ) ) ) );
	$check( 'nema zalihe (pravilo skica): skica; vratila se zaliha: objavljen', 'draft/outofstock|publish/instock', $state( 'L2' ) . '|' . ( function () use ( $run, $all, $state ) {
		$run( 'test-k875-l', $all() );

		return $state( 'L2' );
	} )() );
	$own( 'test-k875-l', array( 'excluded' => 'draft' ) );
	$set = Rules::for( Profiles::get( 'test-k875-l' ) );
	$set->set_excluded( array( array( 'cbc-test K875 Isključena' ) ) );
	$set->save();
	$run( 'test-k875-l', $all( array( 'L3' => $item( 'L3', 'Da', 'cbc-test K875 Isključena' ) ) ) );
	$check( 'kategorija isključena (pravilo skica): skica', 'draft/outofstock', $state( 'L3' ) );
	$set = Rules::for( Profiles::get( 'test-k875-l' ) );
	$set->set_excluded( array() );
	$set->save();
	$run( 'test-k875-l', $all( array( 'L3' => $item( 'L3', 'Da', 'cbc-test K875 Isključena' ) ) ) );
	$check( 'kategorija ponovno uključena: objavljen, na zalihi', 'publish/instock', $state( 'L3' ) );
	$own( 'test-k875-l', array( 'gone' => 'trash' ) );
	$snap = implode( ',', array_map( $state, array( 'L1', 'L2', 'L3', 'L4', 'L5' ) ) );
	// Since 8.8.2 a blocked source does not stop the apply: the read is refused (count_drop) and its rows stay.
	$f = $fetch( 'test-k875-l', $item( 'L5' ) );
	$r = $apply( 'test-k875-l' );
	$check( 'neuspješan/nepotpun dohvat (pad 5 → 1): izvor blokiran, ništa ne nestaje ni u smeće', 'da/' . $snap, $yn( 'failed' === ( $f['status'] ?? '' ) && str_contains( (string) ( $f['message'] ?? '' ), '5' ) ) . '/' . implode( ',', array_map( $state, array( 'L1', 'L2', 'L3', 'L4', 'L5' ) ) ) );

	echo "== 5. Pauza i uklanjanje dobavljača\n";
	$save( 'test-k875-p' );
	$run( 'test-k875-p', $item( 'P1' ) . $item( 'P2' ) );
	$own( 'test-k875-p', array( 'paused' => 'keep' ) );
	$pause = static fn( string $id, bool $on ) => cbc_test_call( array( Supplier_List::class, 'pause' ), array( 'cbc_suppliers' => array( $id ), 'cbc_paused' => $on ? '1' : '0', 'cbc_back' => $id ), $admin, true );
	$pause( 'test-k875-p', true );
	$check( 'pauza uz „Zadrži stanje”: ništa se ne mijenja', 'ne/publish/instock', $yn( in_array( 'test-k875-p', Lifecycle::withheld(), true ) || isset( Sweep::pending()['test-k875-p'] ) ) . '/' . $state( 'P1' ) );
	$pause( 'test-k875-p', false );
	$own( 'test-k875-p', array( 'paused' => 'draft' ) );
	$pause( 'test-k875-p', true );
	$sweep( 'test-k875-p' );
	$check( 'pauza uz „Skica”: proizvodi u skici u pozadini (Sweep)', 'draft/outofstock', $state( 'P1' ) );
	$pause( 'test-k875-p', false );
	$sweep( 'test-k875-p' );
	$check( 'nastavak rada: proizvodi se vraćaju', 'publish/instock', $state( 'P1' ) );
	$own( 'test-k875-p', array( 'removed' => 'trash' ) );
	$p1 = $pid( 'P1' );
	cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-k875-p' ), 'cbc_products' => '' ), $admin, true );
	for ( $i = 0; $i < 20 && isset( Withdrawal::pending()['test-k875-p'] ); $i++ ) {
		Withdrawal::handle( 'test-k875-p' );
	}
	$check( 'uklonjen prema pravilu dobavljača (smeće): u smeću, ništa trajno obrisano', 'trash/1', get_post_status( $p1 ) . '/' . $count( 'P1' ) );
	$save( 'test-k875-p' );
	$run( 'test-k875-p', $item( 'P1' ) . $item( 'P2' ) );
	$check( 'ponovno dodan: isti proizvod iz smeća, objavljen, bez duplikata', 'publish/instock/1/1', $state( 'P1' ) . '/' . $count( 'P1' ) . '/' . (int) ( $pid( 'P1' ) === $p1 ) );
	cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-k875-p' ), 'cbc_products' => 'keep' ), $admin, true );
	for ( $i = 0; $i < 20 && isset( Withdrawal::pending()['test-k875-p'] ); $i++ ) {
		Withdrawal::handle( 'test-k875-p' );
	}
	$check( 'uklonjen uz izričito „Ostavi kakvi jesu”: proizvodi ostaju u prodaji', 'publish/instock', $state( 'P1' ) );

	echo "== 6. Više dobavljača i proizvodi trgovine\n";
	$save( 'test-k875-a' );
	$save( 'test-k875-b' );
	$m1 = $ean( '208750000001' );
	$run( 'test-k875-a', $item( 'M1', 'Da', 'cbc-test K875', '10', $m1 ) . $item( 'MA', 'Da' ) );
	$run( 'test-k875-b', $item( 'M1', 'Da', 'cbc-test K875', '12', $ean( '208750000002' ) ) . $item( 'MB', 'Da' ) );
	$shared = $pid( 'M1' );
	$check( 'isti SKU (drugi EAN): jedan proizvod, dva dobavljača', '2', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$links} WHERE product_id = %d", $shared ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$own( 'test-k875-a', array( 'gone' => 'draft' ) );
	$own( 'test-k875-b', array( 'gone' => 'trash' ) );
	$run( 'test-k875-a', $item( 'MA', 'Da' ) );
	$check( 'A ga više nema, B ga nudi: ostaje objavljen s cijenom B (pravilo se ne primjenjuje)', 'publish/instock/14.4', $state( 'M1' ) . '/' . (float) wc_get_product( $shared )->get_regular_price() );
	$run( 'test-k875-b', $item( 'MB', 'Da' ) );
	$order1 = get_post_status( $shared );
	$check( 'nitko ga ne nudi: pravilo vlasnika (A: skica), ne zadnjeg obrađenog (B: smeće)', 'draft', $order1 );
	$run( 'test-k875-b', $item( 'M1', 'Da', 'cbc-test K875', '12', $ean( '208750000002' ) ) . $item( 'MB', 'Da' ) );
	$check( 'B ga ponovno nudi: vraćen, objavljen', 'publish/instock', $state( 'M1' ) );
	$run( 'test-k875-b', $item( 'MB', 'Da' ) );
	$run( 'test-k875-a', $item( 'MA', 'Da' ) );
	$check( 'drugi redoslijed obrade (B pa A): isti ishod', $order1, get_post_status( $shared ) );

	$shop = new WC_Product_Simple();
	$shop->set_name( 'CBC test K875 proizvod trgovine' );
	$shop->set_sku( 'CBC-TEST-K875-S1' );
	$shop->set_regular_price( '5' );
	$shop_id = $shop->save();
	$save( 'test-k875-o' );
	$run( 'test-k875-o', $item( 'O1' ) );
	$own( 'test-k875-o', array( 'adopt' => 'none' ) );
	$r = $run( 'test-k875-o', $item( 'O1' ) . $item( 'S1', 'Da', 'cbc-test K875', '20' ) );
	$check( 'Ne mijenjaj: proizvod trgovine preskočen i netaknut', '1/5', ( $r['skipped']['exists'] ?? 0 ) . '/' . (float) wc_get_product( $shop_id )->get_regular_price() );
	$own( 'test-k875-o', array( 'adopt' => 'offer' ) );
	$r = $apply( 'test-k875-o' );
	$check( 'Poveži cijenu i zalihu bez potvrde: čeka, upozorenje s brojem, proizvod netaknut', '1/da/5', ( $r['skipped']['adopt_pending'] ?? 0 ) . '/' . $yn( str_contains( (string) ( Alerts::all()['test-k875-o']['adopt']['message'] ?? '' ), ': 1' ) ) . '/' . (float) wc_get_product( $shop_id )->get_regular_price() );
	$check( 'tab Postavke nudi potvrdu povezivanja', 'da', $yn( str_contains( $tab( 'test-k875-o' ), 'Potvrdi povezivanje' ) ) );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'adopt' ), $admin, true );
	$a = $apply( 'test-k875-o' );
	$check( 'potvrđeno: povezan, cijena 20 × 1,2, naziv i šifra ostaju, upozorenje uklonjeno', 'adopt/1/24/CBC test K875 proizvod trgovine/CBC-TEST-K875-S1/ne', $saved( $r ) . '/' . $a['linked'] . '/' . (float) wc_get_product( $shop_id )->get_regular_price() . '/' . wc_get_product( $shop_id )->get_name() . '/' . wc_get_product( $shop_id )->get_sku() . '/' . $yn( isset( Alerts::all()['test-k875-o']['adopt'] ) ) );
	$own( 'test-k875-o', array( 'adopt' => 'full', 'gone' => 'trash' ) );
	$check( 'promjena u „Potpuno poveži” traži novu potvrdu', 'da', $yn( str_contains( $tab( 'test-k875-o' ), 'Potvrdi povezivanje' ) ) );
	$run( 'test-k875-o', $item( 'O1' ) );
	$check( 'proizvod trgovine bez ponude uz pravilo smeće: samo nedostupan, nikad u smeće', 'publish/outofstock', get_post_status( $shop_id ) . '/' . wc_get_product( $shop_id )->get_stock_status() );

	echo "== 7. Proizvodi dobavljača bez veze (slučaj MICROLINE)\n";
	$orph = array();
	for ( $i = 1; $i <= 60; $i++ ) {
		$p = new WC_Product_Simple();
		$p->set_name( "CBC test K875 bez veze {$i}" );
		$p->set_sku( sprintf( 'CBC-TEST-K875-X%02d', $i ) );
		$p->set_regular_price( '9' );
		$p->set_stock_status( $i > 50 ? 'outofstock' : 'instock' );
		$orph[ $i ] = $p->save();
		update_post_meta( $orph[ $i ], '_cbc_supplier', 'test-k875-o' );
	}
	$alien = new WC_Product_Simple();
	$alien->set_name( 'CBC test K875 X01 kopija bez oznake' );
	$alien->set_sku( 'CBC-TEST-K875-XA' );
	$alien->set_regular_price( '9' );
	$alien_id = $alien->save();
	$set = Rules::for( Profiles::get( 'test-k875-o' ) );
	$set->set_excluded( array( array( 'cbc-test K875 Isključena' ) ) );
	$set->save();
	$own( 'test-k875-o', array( 'adopt' => 'full' ) );
	$xfeed = $item( 'O1' ) . implode( '', array_map( static fn( $i ) => $item( sprintf( 'X%02d', $i ), 'Da', 'cbc-test K875 Isključena' ), range( 1, 40 ) ) );
	$r     = $run( 'test-k875-o', $xfeed );
	$check( 'više od granice (60 > 50) bez potvrde: ništa se ne mijenja (50 na zalihi, bez oznake), upozorenje s brojem', '50/0/da', count( array_filter( $orph, static fn( $id ) => 'instock' === wc_get_product( $id )->get_stock_status() ) ) . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_lifecycle' AND post_id IN (" . implode( ',', $orph ) . ')' ) . '/' . $yn( str_contains( (string) ( Alerts::all()['test-k875-o']['lifecycle']['message'] ?? '' ), '60 proizvoda' ) ) );
	// The warning once per screen, in the plugin's own alert (its count in bold, then why); the status only counts; no WordPress admin notice.
	[ $head, $warn ] = isset( Alerts::all()['test-k875-o']['lifecycle'] ) ? \ConnectByCode\Import\Lifecycle::notice( 60 ) : array( '-', '-' );
	wp_set_current_user( $admin );
	$_GET = array( 'supplier' => 'test-k875-o', 'tab' => 'summary' );
	ob_start();
	Supplier_Page::render();
	$_GET  = array();
	$page  = (string) ob_get_clean();
	$alert = preg_match( '#<div class="alert alert--warning"[^>]*>\s*<span class="alert__icon"[^>]*></span>\s*<p>\s*<strong>' . preg_quote( esc_html( $head ), '#' ) . '</strong>\s*' . preg_quote( esc_html( $warn ), '#' ) . '\s*(<a [^>]*>[^<]*</a>\s*)?</p>\s*<button[^>]*data-cbc-alert-close#', $page );
	$status = preg_match( '#<span>Status</span>\s*<strong>([^<]+)</strong>\s*</div>\s*</div>\s*<p class="stats__foot is-muted">([^<]*)</p>#', $page, $m ) ? $m[1] . ': ' . $m[2] : '-';
	$check( 'Pregled: tekst upozorenja točno jednom, u obavijesti plugina sa zatvaranjem; Status kratak', '1/1/da', substr_count( $page, esc_html( $warn ) ) . '/' . $alert . '/' . $yn( in_array( $status, array( 'Upozorenje: Upozorenja: ' . count( Alerts::all()['test-k875-o'] ), 'Pauziran: Raspored je isključen; uvoz se pokreće samo ručno.' ), true ) ) );
	$notices = array_filter( array_merge( ...array_values( $GLOBALS['wp_filter']['admin_notices']->callbacks ?? array() ) ), static fn( $cb ) => str_contains( is_array( $cb['function'] ) ? ( is_object( $cb['function'][0] ) ? get_class( $cb['function'][0] ) : (string) $cb['function'][0] ) : ( is_string( $cb['function'] ) ? $cb['function'] : '' ), 'ConnectByCode' ) );
	$check( 'plugin ne dodaje klasične obavijesti WordPressa (admin_notices); stranica ih nema', '0/0', count( $notices ) . '/' . preg_match_all( '#class="notice[ "]#', $page ) );
	$check( 'zatvaranje obavijesti ne rješava problem: upozorenje ostaje dok traje uzrok', 'da', $yn( isset( Alerts::all()['test-k875-o']['lifecycle'] ) ) );

	$prev = Sweep::preview( 'test-k875-o' );
	$check( 'pregled: 60 bez veze (40 u isključenoj kategoriji, 20 nema u feedu), 50 bi postalo nedostupno, ništa zapisano', '60/40/20/50/instock', $prev['orphans'] . '/' . $prev['excluded'] . '/' . $prev['gone'] . '/' . $prev['unavailable'] . '/' . wc_get_product( $orph[1] )->get_stock_status() );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'apply' ), $admin, true );
	$check( 'primjena bez pregleda odbijena', 'da', $yn( str_contains( $saved( $r ), 'Ponovno pregledaj' ) ) );
	delete_transient( 'cbc_supplier_error_' . $admin );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'preview' ), $admin, true );
	$t = $tab( 'test-k875-o' );
	$check( 'tab Postavke: pregled s brojevima i gumbom Primijeni (s potvrdom)', 'preview/50/da', $saved( $r ) . '/' . ( preg_match( '#data-supplier-preview-count="unavailable">([\d.]+)<#', $t, $m ) ? $m[1] : '-' ) . '/' . $yn( str_contains( $t, 'Primijeniti pravila na postojeće proizvode?' ) ) );
	// The tab's rows: the supplier's products beside linking the shop's, rules (save inside the card), danger zone; pause is on Raspored.
	$pos  = array_map( static fn( $c ) => (int) strpos( $t, $c ), array( 'class="supplier__pair"', 'class="panel panel--generic supplier__rules"', 'class="supplier__danger"' ) );
	$form = substr( $t, $pos[1], (int) strpos( $t, '</form>', $pos[1] ) - $pos[1] );
	$lc   = esc_html( $warn );
	$at   = (int) strpos( $t, $lc );
	$check( 'tab Postavke: redovi par kartica → Pravila → Opasna zona, bez pauze (tab Raspored); Spremi pravila u kartici', 'da/da/ne', $yn( $pos[0] > 0 && $pos[0] < $pos[1] && $pos[1] < $pos[2] ) . '/' . $yn( str_contains( $form, 'btn--saved' ) ) . '/' . $yn( str_contains( $t, 'supplier__run-state' ) ) );
	$check( 'upozorenje o proizvodima bez ponude jednom, u kartici Postojeći proizvodi dobavljača; broj bez ponude', '1/da/60', substr_count( $t, $lc ) . '/' . $yn( '' !== $lc && $at > (int) strpos( $t, 'supplier__effect' ) && $at < (int) strpos( $t, 'supplier__adopt' ) ) . '/' . ( preg_match( '#data-supplier-preview-count="orphans">([\d.]+)<#', $t, $m ) ? $m[1] : '-' ) );
	$check( 'povezivanje proizvoda trgovine: kartica uvijek vidljiva s dinamičkim statusom i brojem povezanih', 'da/1', $yn( (bool) preg_match( '#supplier__adopt.*?supplier__state is-(active|paused|error)#s', $t ) ) . '/' . ( preg_match( '#data-supplier-adopted>([\d.]+)<#', $t, $m ) ? $m[1] : '-' ) );
	$own( 'test-k875-o', array( 'adopt' => 'full', 'excluded' => 'draft' ) );
	$check( 'pravila promijenjena nakon pregleda: primjena odbijena', 'da', $yn( str_contains( $saved( cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'apply' ), $admin, true ) ), 'Ponovno pregledaj' ) ) );
	delete_transient( 'cbc_supplier_error_' . $admin );
	$own( 'test-k875-o', array( 'adopt' => 'full' ) );
	cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'preview' ), $admin, true );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-k875-o', 'cbc_section' => 'apply' ), $admin, true );
	$check( 'Primijeni: zadatak u pozadini, ne u zahtjevu', 'apply/da/instock', $saved( $r ) . '/' . $yn( isset( Sweep::pending()['test-k875-o'] ) ) . '/' . wc_get_product( $orph[1] )->get_stock_status() );
	$sweep( 'test-k875-o' );
	$check( 'nakon primjene: svih 60 nema na zalihi, objavljeni (ništa obrisano), upozorenje uklonjeno', '60/0/ne', count( array_filter( $orph, static fn( $id ) => 'outofstock' === wc_get_product( $id )->get_stock_status() ) ) . '/' . count( array_filter( $orph, static fn( $id ) => 'publish' !== get_post_status( $id ) ) ) . '/' . $yn( isset( Alerts::all()['test-k875-o']['lifecycle'] ) ) );
	$check( 'vlasništvo samo po oznaci plugina: proizvod sličnog naziva i šifre bez oznake netaknut', 'publish/instock', get_post_status( $alien_id ) . '/' . wc_get_product( $alien_id )->get_stock_status() );
	$r = $run( 'test-k875-o', $xfeed );
	$check( 'sljedeći ciklus: obrađeni se ne broje ponovno, nema upozorenja', '0/ne', (int) $r['gone'] . '/' . $yn( isset( Alerts::all()['test-k875-o']['lifecycle'] ) ) );
	for ( $i = 1; $i <= 3; $i++ ) {
		$p = new WC_Product_Simple();
		$p->set_name( "CBC test K875 mali broj {$i}" );
		$p->set_sku( "CBC-TEST-K875-Y{$i}" );
		$p->set_regular_price( '9' );
		update_post_meta( $p->save(), '_cbc_supplier', 'test-k875-o' );
	}
	$r = $run( 'test-k875-o', $xfeed );
	$check( 'ispod granice (3): pravilo se primjenjuje samo u ciklusu', '3/outofstock', (int) $r['gone'] . '/' . wc_get_product( $pid( 'Y1' ) )->get_stock_status() );

	echo "== 8. Granica od 50 ne ograničava normalnu sinkronizaciju\n";
	$save( 'test-k875-g' );
	$own( 'test-k875-g', array( 'out_of_stock' => 'draft', 'gone' => 'draft' ) );
	$g200 = static fn( callable $q ) => implode( '', array_filter( array_map( static fn( $i ) => $q( $i ), range( 1, 200 ) ) ) );
	$r    = $run( 'test-k875-g', $g200( static fn( $i ) => $item( sprintf( 'G%03d', $i ) ) ) );
	$check( '200 proizvoda stvoreno', 200, $r['created'] );
	// Complete, valid catalog: 70 gone (200 → 130, not a suspicious drop), 100 of the rest without stock.
	$r     = $run( 'test-k875-g', $g200( static fn( $i ) => $i > 130 ? '' : $item( sprintf( 'G%03d', $i ), $i <= 100 ? 'Ne' : 'Da' ) ) );
	$drafts = array_count_values( array_map( static fn( $i ) => (string) get_post_status( $pid( sprintf( 'G%03d', $i ) ) ), range( 1, 200 ) ) );
	$check( 'uspješan potpun dohvat: 100 bez zalihe i 70 nestalih odmah prema pravilu (skica), 30 ostaje', '170/30/ne', ( $drafts['draft'] ?? 0 ) . '/' . ( $drafts['publish'] ?? 0 ) . '/' . $yn( isset( Alerts::all()['test-k875-g']['lifecycle'] ) ) );
	$r = $run( 'test-k875-g', $g200( static fn( $i ) => $item( sprintf( 'G%03d', $i ) ) ) );
	$check( 'sve se vratilo: 200 objavljeno, na zalihi', 200, count( array_filter( range( 1, 200 ), static fn( $i ) => 'publish/instock' === $state( sprintf( 'G%03d', $i ) ) ) ) );
	$f = $fetch( 'test-k875-g', $g200( static fn( $i ) => $i > 60 ? '' : $item( sprintf( 'G%03d', $i ) ) ) );
	$r = $apply( 'test-k875-g' );
	$check( 'sumnjiv dohvat (pad 200 → 60): izvor blokiran, ništa se ne mijenja', 'da/200', $yn( 'failed' === ( $f['status'] ?? '' ) && str_contains( (string) ( $f['message'] ?? '' ), '200' ) ) . '/' . count( array_filter( range( 1, 200 ), static fn( $i ) => 'publish/instock' === $state( sprintf( 'G%03d', $i ) ) ) ) );

	echo "== 9. Bez novih ograničenja licence\n";
	$check( 'pravila proizvoda ne ovise o paketu (nema novog allows_*)', 'ne', $yn( preg_grep( '/allows_(lifecycle|settings|adopt)/', get_class_methods( ConnectByCode\License\License::class ) ) ) );
} finally {
	$removed = $clean();
	// The global saves of this test logged without a supplier: only those rows go.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_log WHERE supplier = '' AND event = 'settings' AND id > %d", $log_from ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	printf( "      uklonjeno: dobavljači test-k875-*, %d proizvoda, staging, veze, log, zadaci\n", $removed );
	$check( 'globalne postavke u bazi nijednom nisu upisane (kakve su bile)', md5( (string) $in_db ), md5( (string) $stored() ) );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k875.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
