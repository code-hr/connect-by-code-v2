#!/usr/bin/env bash
# Ručna provjera koraka 7 (sučelje) za ono što se može provjeriti bez preglednika: rukovatelji
# admin akcija (nonce, ovlasti, sanitizacija), pokretanje i napredak ciklusa, pauza, brisanje.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-7.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-7.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Bez mreže.
#
# Privremeni dobavljači test-ui-a (3 proizvoda) i test-ui-b (1 proizvod s istim SKU-om kao prvi od A, drugim EAN-om)
# čitaju JSON iz privremene mape (šifre CBC-TEST-UI-*, EAN iz GS1 raspona 2xx). Izvršavaju se samo
# njihovi zadaci Action Schedulera, nikad zadaci pravih dobavljača. Privremeni pretplatnik služi za
# provjeru odbijanja bez ovlasti. Na kraju (i pri prekidu) sve privremeno se uklanja, a proizvodi i
# veze pravih dobavljača uspoređuju se prije i poslije.
#
# 7a: cbc_progress, cbc_run (puni uvoz kroz Action Scheduler), pauza i nastavak, brisanje s opcijom
#     "nema na zalihi" (zajednički proizvod prelazi na B) i s opcijom "ostavi kakvi jesu".
# 7b: čarobnjak: cbc_wizard_start, _poll, _preview, _save s vlastitim izvorom test-ui-wizard. Proba
#     se izvodi bez mreže (izvor nacrta se preusmjeri na lokalnu datoteku) i ne puni staging; spremanje
#     stvara profil, marže i raspored i pokreće prvi uvoz. Predložak (test-ui-tpl, oblik Microline
#     cjenika) prolazi korak 3: polja prema predlošku, pretvorbe, pregled iz zadržanog uzorka bez
#     novog poziva, spremanje bez izmjena daje polja predloška.
# 7c: stranica dobavljača nad test-ui-wizard: tabovi, spremanje povezivanja (tajna se ne ispisuje),
#     rasporeda (min_interval), kategorija i marži (nove cijene nakon ciklusa), ponude, pauza.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
MODE="check"

for arg in "$@"; do
	case "$arg" in
		--reset) MODE="reset" ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak7)"
PHP_FILE="$WORK/korak7.php"
OUT="$WORK/out.txt"
STARTED=$(date +%s)
: > "$OUT"

cat > "$PHP_FILE" <<'PHP'
<?php
use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Rules;
use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Support\Log;

global $wpdb;

require_once $args[2] . '/tests/admin-harness.php';
require_once $args[2] . '/tests/private-dir.php';
// The shop's own product rules (Postavke → Proizvodi) never count: for this process the defaults (filter, nothing written).
add_filter( 'option_cbc_settings', static fn( $value ) => array_merge( is_array( $value ) ? $value : array(), ConnectByCode\Support\Settings::PRODUCT ) );
cbc_test_private_dir( $args[1] . '/private' );

$phase  = $args[0];
$work   = $args[1];
$ids    = array( 'test-ui-a', 'test-ui-b', 'test-ui-wizard', 'test-ui-tpl' );
$links  = $wpdb->prefix . 'cbc_links';
$feed   = $wpdb->prefix . 'cbc_feed';
$secret = 'CbcUiSecret-' . substr( md5( $work ), 0, 12 );

$check = static function ( string $label, $expected, $actual ): bool {
	$pass = (string) $expected === (string) $actual;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
// Brand names of a brands' tree (Probe::scan, Categories::brands): its top rows.
$roots = static fn( array $nodes ): array => array_values( array_map( static fn( $n ) => $n['path'][0], array_filter( $nodes, static fn( $n ) => 1 === count( $n['path'] ) ) ) );
$info  = static fn( string $text ) => print( "      {$text}\n" );
$ean   = static function ( string $base ): string {
	$full = str_pad( $base, 13, '0', STR_PAD_LEFT );
	for ( $i = 0, $sum = 0; $i < 13; $i++ ) {
		$sum += (int) $full[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
	}

	return $base . ( ( 10 - $sum % 10 ) % 10 );
};
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$sub   = (int) ( get_user_by( 'login', 'cbc-test-korak7' ) ?: null )?->ID;
$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$own  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-UI%'" );

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $own, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$product = static fn( string $sku ) => wc_get_product( wc_get_product_id_by_sku( $sku ) );
// Runs only the temporary suppliers' due actions, until none are left.
$run_ours = static function () use ( $ids ): int {
	$done = 0;
	for ( $round = 0; $round < 30; $round++ ) {
		$due = array();
		foreach ( array( Scheduler::HOOK, Withdrawal::HOOK ) as $hook ) {
			foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'date' => gmdate( 'Y-m-d H:i:s', time() + 1 ), 'date_compare' => '<=', 'per_page' => 50 ), 'ids' ) as $action ) {
				if ( in_array( ActionScheduler::store()->fetch_action( $action )->get_args()[0] ?? '', $ids, true ) ) {
					$due[] = $action;
				}
			}
		}
		if ( ! $due ) {
			break;
		}
		foreach ( $due as $action ) {
			ActionScheduler::runner()->process_action( $action, 'korak-7' );
			wp_cache_flush();
			++$done;
		}
	}

	return $done;
};
$remove = static function () use ( $wpdb, $ids ): int {
	$products = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-UI%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $products as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$token = substr( $name, strlen( '_transient_' . Probe::DRAFT ) );
		$draft = get_transient( Probe::DRAFT . $token );
		if ( is_array( $draft ) && str_starts_with( (string) ( $draft['profile']['id'] ?? '' ), 'test-ui-' ) ) {
			Probe::forget( $token, $draft );
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		}
	}
	$pending = get_option( 'cbc_withdraw', array() );
	foreach ( $ids as $id ) {
		cbc_test_forget_calls( $id );
		Profiles::delete( $id );
		unset( $pending[ $id ] );
		foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $id ) );
		}
		foreach ( array( Scheduler::HOOK, Withdrawal::HOOK ) as $hook ) {
			foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => '', 'per_page' => -1 ), 'ids' ) as $action ) {
				if ( ( ActionScheduler::store()->fetch_action( $action )->get_args()[0] ?? '' ) === $id ) {
					ActionScheduler::store()->delete_action( $action );
				}
			}
		}
	}
	update_option( 'cbc_withdraw', $pending, false );
	// The supplier page's samples of the test suppliers and the template file the tab Mapiranje test adds.
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_sample\\_%test-ui-%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_transient( substr( $name, strlen( '_transient_' ) ) );
	}
	if ( is_file( CBC_PATH . 'profiles/test-ui-tpl.json' ) ) {
		wp_delete_file( CBC_PATH . 'profiles/test-ui-tpl.json' );
	}
	$user = get_user_by( 'login', 'cbc-test-korak7' );
	if ( $user ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user->ID );
	}

	return count( $products );
};
$supplier = static function ( string $id, array $items ) use ( $work, $secret ): void {
	file_put_contents( "{$work}/{$id}.json", wp_json_encode( $items ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	Profiles::save(
		array(
			'id'      => $id,
			'name'    => 'Test UI ' . strtoupper( substr( $id, -1 ) ),
			'vars'    => array( 'token' => array( 'secret' => true, 'label' => 'Token' ) ),
			'sources' => array(
				array(
					'id'        => 'feed',
					'role'      => 'catalog',
					'transport' => 'file',
					'path'      => "{$work}/{$id}.json",
					'format'    => 'json',
					'fields'    => array( 'sku' => 'sku', 'ean' => 'ean', 'name' => 'name', 'cost' => 'cost', 'stock' => 'qty' ),
				),
			),
		),
		array( 'token' => $secret )
	);
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_default( 0.2 );
	$rules->save();
	Scheduler::save_settings( Profiles::get( $id ), array( 'enabled' => true ) );
};

switch ( $phase ) {
	case 'start':
		if ( array_intersect( $ids, array_keys( Profiles::all() ) ) || $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-ui-%'" ) > 0 || get_user_by( 'login', 'cbc-test-korak7' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( '1' !== $args[3] ) {
				$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
				exit( 1 );
			}
			$info( sprintf( 'reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)', $remove() ) );
		}

		file_put_contents( "{$work}/snapshot", $real() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// Shop categories the wizard's import mirrors (unmapped = mirror) are newer than this one.
		file_put_contents( "{$work}/terms", (string) (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$info( 'pravi dobavljači: ' . $real() );

		$supplier(
			'test-ui-a',
			array(
				array( 'sku' => 'CBC-TEST-UI-1', 'ean' => $ean( '200700000001' ), 'name' => 'CBC test UI 1', 'cost' => 10, 'qty' => 5 ),
				array( 'sku' => 'CBC-TEST-UI-2', 'ean' => $ean( '200700000002' ), 'name' => 'CBC test UI 2', 'cost' => 20, 'qty' => 3 ),
				array( 'sku' => 'CBC-TEST-UI-3', 'ean' => $ean( '200700000003' ), 'name' => 'CBC test UI 3', 'cost' => 30, 'qty' => 1 ),
			)
		);
		$supplier( 'test-ui-b', array( array( 'sku' => 'CBC-TEST-UI-1', 'ean' => $ean( '200700000009' ), 'name' => 'CBC test UI B 1', 'cost' => 12, 'qty' => 7 ) ) );
		wp_insert_user( array( 'user_login' => 'cbc-test-korak7', 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber', 'user_email' => 'cbc-test-korak7@example.invalid' ) );
		break;

	case 'handlers':
		$progress = array( Supplier_List::class, 'progress' );
		$run      = array( Supplier_List::class, 'run' );
		$pause    = array( Supplier_List::class, 'pause' );

		echo "== Zaštita: nonce i ovlasti\n";
		$check( 'cbc_progress bez prijave', 403, cbc_test_call( $progress, array( 'ids' => $ids ), 0 )['status'] );
		$check( 'cbc_progress pretplatnik s ispravnim nonceom', 403, cbc_test_call( $progress, array( 'ids' => $ids ), $sub, true )['status'] );
		$check( 'cbc_progress administrator bez noncea', 403, cbc_test_call( $progress, array( 'ids' => $ids ), $admin )['status'] );
		$check( 'cbc_progress administrator s pogrešnim nonceom', 403, cbc_test_call( $progress, array( 'ids' => $ids, 'nonce' => 'abc123' ), $admin )['status'] );
		$check( 'cbc_run pretplatnik', 403, cbc_test_call( $run, array( 'supplier' => 'test-ui-a', 'kind' => 'full' ), $sub, true )['status'] );
		$check( 'pauza pretplatnik', 403, cbc_test_call( $pause, array( 'cbc_suppliers' => $ids, 'cbc_paused' => '1' ), $sub, true )['status'] );
		$check( 'pauza administrator bez noncea', 403, cbc_test_call( $pause, array( 'cbc_suppliers' => $ids, 'cbc_paused' => '1' ), $admin )['status'] );
		$check( 'raspored nakon odbijenih pauza ostaje uključen', 'da', Scheduler::settings( Profiles::get( 'test-ui-a' ) )['enabled'] ? 'da' : 'ne' );
		$check( 'brisanje pretplatnik', 403, cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => $ids, 'cbc_products' => 'keep' ), $sub, true )['status'] );
		$check( 'dobavljači nakon odbijenog brisanja postoje', 2, count( array_intersect( $ids, array_keys( Profiles::all() ) ) ) );

		echo "== Sanitizacija\n";
		$r = cbc_test_call( $progress, array( 'ids' => array( 'test-ui-a', 'nepostoji', '<script>x</script>', '../../wp-config' ) ), $admin, true );
		$check( 'cbc_progress vraća samo postojeće dobavljače', 'test-ui-a', implode( ',', array_keys( (array) ( $r['json']['data'] ?? array() ) ) ) );
		$check( 'cbc_run nepostojeći dobavljač', 400, cbc_test_call( $run, array( 'supplier' => 'nepostoji', 'kind' => 'full' ), $admin, true )['status'] );
		$check( 'cbc_run nepoznata vrsta', 400, cbc_test_call( $run, array( 'supplier' => 'test-ui-a', 'kind' => 'drop' ), $admin, true )['status'] );

		echo "== Popis: tajne se ne ispisuju\n";
		wp_set_current_user( $admin );
		set_current_screen( 'toplevel_page_connect-by-code' );
		ob_start();
		Supplier_List::render();
		$html = (string) ob_get_clean();
		$check( 'popis prikazuje privremene dobavljače', 2, substr_count( $html, 'data-supplier-id="test-ui-' ) );
		$check( 'tajna vrijednost u HTML-u popisa', 'nema', str_contains( $html, $secret ) ? 'postoji' : 'nema' );
		$check( 'tajna vrijednost u opciji (šifrirano)', 'nema', str_contains( (string) wp_json_encode( get_option( 'cbc_profile_vars' ) ), $secret ) ? 'postoji' : 'nema' );

		echo "== Pauza i nastavak\n";
		$r = cbc_test_call( $pause, array( 'cbc_suppliers' => array( 'test-ui-a', 'nepostoji' ), 'cbc_paused' => '1' ), $admin, true );
		$check( 'pauza: preusmjerenje s brojem dobavljača', 'cbc_done=paused&cbc_count=1', (string) preg_replace( '/^.*\?page=connect-by-code&/', '', $r['redirect'] ) );
		$check( 'pauza: raspored isključen', 'ne', Scheduler::settings( Profiles::get( 'test-ui-a' ) )['enabled'] ? 'da' : 'ne' );
		$check( 'pauza: nema zakazanog ciklusa', 0, Scheduler::pending( 'test-ui-a', 'offer' ) + Scheduler::pending( 'test-ui-a', 'content' ) );
		$state                      = Scheduler::state( 'test-ui-a' );
		$state['offer']['paused']   = true;
		$state['offer']['failures'] = 5;
		Scheduler::save_state( 'test-ui-a', $state );
		$r = cbc_test_call( $pause, array( 'cbc_suppliers' => array( 'test-ui-a' ), 'cbc_paused' => '0' ), $admin, true );
		$check( 'nastavak: preusmjerenje', 'cbc_done=resumed&cbc_count=1', (string) preg_replace( '/^.*\?page=connect-by-code&/', '', $r['redirect'] ) );
		$check( 'nastavak: raspored uključen, pauza zbog grešaka skinuta', 'da/ne/0', ( Scheduler::settings( Profiles::get( 'test-ui-a' ) )['enabled'] ? 'da' : 'ne' ) . '/' . ( Scheduler::state( 'test-ui-a' )['offer']['paused'] ? 'da' : 'ne' ) . '/' . Scheduler::state( 'test-ui-a' )['offer']['failures'] );
		$check( 'nastavak: ciklusi ponovno zakazani', 'da', Scheduler::pending( 'test-ui-a', 'offer' ) > time() && Scheduler::pending( 'test-ui-a', 'content' ) > time() ? 'da' : 'ne' );

		echo "== Pokreni sada i napredak\n";
		$r = cbc_test_call( $run, array( 'supplier' => 'test-ui-a', 'kind' => 'full' ), $admin, true );
		$check( 'cbc_run puni uvoz A', 200, $r['status'] );
		$check( 'napredak odmah nakon pokretanja: Pokrećem…, neodređena traka', 'running/Pokrećem…/busy', ( ( $r['json']['data']['running'] ?? false ) ? 'running' : 'idle' ) . '/' . ( $r['json']['data']['phase'] ?? '' ) . '/' . ( ! empty( $r['json']['data']['busy'] ) ? 'busy' : '-' ) );
		$check( 'drugi klik dok uvoz čeka', 409, cbc_test_call( $run, array( 'supplier' => 'test-ui-a', 'kind' => 'full' ), $admin, true )['status'] );
		$info( sprintf( 'izvršeno zadataka Action Schedulera: %d', $run_ours() ) );
		$p = Supplier_List::progress_view( 'test-ui-a' );
		$check( 'uvoz A završen (napredak)', 'idle', $p['running'] ? 'running' : 'idle' );
		$check( 'poll ne nosi rezultat (prikazuje ga samo stranica)', 'nema', array_key_exists( 'result', $p ) ? 'postoji' : 'nema' );
		$list = static function () use ( $admin ): string {
			wp_set_current_user( $admin );
			set_current_screen( 'toplevel_page_connect-by-code' );
			ob_start();
			Supplier_List::render();

			return (string) ob_get_clean();
		};
		$done = 'Cijene i zalihe: gotovo. Kreirano 3';
		$check( 'rezultat ručnog uvoza A na stranici', 1, substr_count( $list(), $done ) );
		$check( 'rezultat se ne vraća nakon osvježavanja (prikazan jednom)', 0, substr_count( $list(), $done ) );
		$check( 'rezultat se ne vraća u pollu ni na stranici dobavljača', 'nema/0', ( array_key_exists( 'result', Supplier_List::progress_view( 'test-ui-a' ) ) ? 'postoji' : 'nema' ) . '/' . count( Supplier_List::result_alert( 'test-ui-a' ) ?? array() ) );
		$check( 'povijest ostaje u logu (cycle_done)', 'da', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = 'test-ui-a' AND event = 'cycle_done'" ) > 0 ? 'da' : 'ne' );
		$check( 'proizvodi A u trgovini', 3, count( array_filter( array( $product( 'CBC-TEST-UI-1' ), $product( 'CBC-TEST-UI-2' ), $product( 'CBC-TEST-UI-3' ) ) ) ) );
		$check( 'cbc_run cijene i zalihe B', 200, cbc_test_call( $run, array( 'supplier' => 'test-ui-b', 'kind' => 'offer' ), $admin, true )['status'] );
		$run_ours();
		$check( 'B se povezao s proizvodom A (isti SKU, drugi EAN)', (string) wc_get_product_id_by_sku( 'CBC-TEST-UI-1' ), (string) $wpdb->get_var( "SELECT product_id FROM {$links} WHERE supplier = 'test-ui-b'" ) );
		$check( 'cijena zajedničkog proizvoda (A jeftiniji: 10 × 1,2)', '12', (string) (float) $product( 'CBC-TEST-UI-1' )->get_regular_price() );
		break;

	case 'delete':
		echo "== Brisanje A: proizvode koje nitko drugi ne nudi označi kao nema na zalihi\n";
		$r = cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-ui-a' ), 'cbc_products' => 'unavailable' ), $admin, true );
		$check( 'preusmjerenje', 'cbc_done=deleted&cbc_count=1', (string) preg_replace( '/^.*\?page=connect-by-code&/', '', $r['redirect'] ) );
		$check( 'profil A uklonjen, uklanjanje na čekanju', 'ne/da', ( isset( Profiles::all()['test-ui-a'] ) ? 'da' : 'ne' ) . '/' . ( isset( Withdrawal::pending()['test-ui-a'] ) ? 'da' : 'ne' ) );
		$run_ours();
		$check( 'uklanjanje A gotovo', 'ne', isset( Withdrawal::pending()['test-ui-a'] ) ? 'da' : 'ne' );
		$check( 'veze i staging A obrisani', 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier = 'test-ui-a'" ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE supplier = 'test-ui-a'" ) );
		$check( 'zajednički proizvod prešao na B (12 × 1,2), na zalihi', '14.4/instock/7', (float) $product( 'CBC-TEST-UI-1' )->get_regular_price() . '/' . $product( 'CBC-TEST-UI-1' )->get_stock_status() . '/' . $product( 'CBC-TEST-UI-1' )->get_stock_quantity() );
		$check( 'B je pobjednik zajedničkog proizvoda', 1, (int) $wpdb->get_var( "SELECT winner FROM {$links} WHERE supplier = 'test-ui-b'" ) );
		$check( 'proizvodi samo od A: nema na zalihi', 'outofstock/outofstock', $product( 'CBC-TEST-UI-2' )->get_stock_status() . '/' . $product( 'CBC-TEST-UI-3' )->get_stock_status() );
		$check( 'proizvodi A ostaju u trgovini', 'publish/publish', get_post_status( $product( 'CBC-TEST-UI-2' )->get_id() ) . '/' . get_post_status( $product( 'CBC-TEST-UI-3' )->get_id() ) );

		echo "== Brisanje B: ostavi proizvode kakvi jesu\n";
		cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-ui-b' ), 'cbc_products' => 'keep' ), $admin, true );
		$run_ours();
		$check( 'veze B obrisane', 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier = 'test-ui-b'" ) );
		$check( 'proizvod B ostao kakav je bio', '14.4/instock/7', (float) $product( 'CBC-TEST-UI-1' )->get_regular_price() . '/' . $product( 'CBC-TEST-UI-1' )->get_stock_status() . '/' . $product( 'CBC-TEST-UI-1' )->get_stock_quantity() );
		$check( 'zapisi u logu ostaju (deleted, withdrawn)', 4, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier LIKE 'test-ui-%' AND event IN ('deleted','withdrawn')" ) );
		break;

	case 'wizard':
		$start   = array( Wizard::class, 'start' );
		$custom  = static fn( array $values ) => array( 'template' => 'custom', 'values' => $values + array( 'name' => 'Test UI Wizard' ) );
		$wurl    = "https://example.invalid/feed.json?token={$secret}";
		$records = array(
			array( 'sifra' => 'CBC-TEST-UI-W1', 'barkod' => $ean( '200700000011' ), 'naziv' => 'CBC test čarobnjak 1', 'nabavna_cijena' => '100,00', 'kolicina' => '4', 'kategorija' => 'Laptopi' ),
			array( 'sifra' => 'CBC-TEST-UI-W2', 'barkod' => $ean( '200700000012' ), 'naziv' => 'CBC test čarobnjak 2', 'nabavna_cijena' => '200,00', 'kolicina' => '0', 'kategorija' => 'Laptopi' ),
			array( 'sifra' => 'CBC-TEST-UI-W3', 'barkod' => $ean( '200700000013' ), 'naziv' => 'CBC test čarobnjak 3', 'nabavna_cijena' => '50,00', 'kolicina' => '9', 'kategorija' => 'Monitori' ),
			array( 'sifra' => 'CBC-TEST-UI-W4', 'barkod' => $ean( '200700000014' ), 'naziv' => 'CBC test čarobnjak 4', 'nabavna_cijena' => '80,00', 'kolicina' => '2', 'kategorija' => 'Monitori' ),
		);
		file_put_contents( "{$work}/wizard.json", wp_json_encode( $records ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		copy( "{$work}/wizard.json", "{$work}/probe.json" ); // The probe's sample file goes with the draft.

		echo "== Čarobnjak: zaštita i provjera ulaza\n";
		$check( 'start pretplatnik', 403, cbc_test_call( $start, $custom( array( 'url' => $wurl ) ), $sub, true )['status'] );
		$check( 'start administrator bez noncea', 403, cbc_test_call( $start, $custom( array( 'url' => $wurl ) ), $admin )['status'] );
		$check( 'start adresa file://', 400, cbc_test_call( $start, $custom( array( 'url' => "file://{$work}/wizard.json" ) ), $admin, true )['status'] );
		$check( 'start adresa ftp://', 400, cbc_test_call( $start, $custom( array( 'url' => 'ftp://example.invalid/feed.csv' ) ), $admin, true )['status'] );
		$check( 'start bez naziva', 400, cbc_test_call( $start, array( 'template' => 'custom', 'values' => array( 'url' => $wurl ) ), $admin, true )['status'] );
		$check( 'start nepoznat predložak', 400, cbc_test_call( $start, array( 'template' => 'nepostoji' ), $admin, true )['status'] );
		foreach ( array_intersect( array_keys( Wizard::templates() ), array_keys( Profiles::all() ) ) as $taken ) {
			$check( "start predložak {$taken} koji je već dodan", 409, cbc_test_call( $start, array( 'template' => $taken ), $admin, true )['status'] );
		}
		$check( 'poll s nepostojećim tokenom', 410, cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => 'nepostoji' ), $admin, true )['status'] );

		echo "== Čarobnjak: proba\n";
		$r     = cbc_test_call( $start, $custom( array( 'url' => $wurl, 'format' => 'json' ) ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		$check( 'start vlastiti izvor', '200/32', $r['status'] . '/' . strlen( $token ) );
		$check( 'proba je zadatak Action Schedulera', 1, count( as_get_scheduled_actions( array( 'hook' => Probe::HOOK, 'args' => array( $token ), 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ) );
		$check( 'adresa s tokenom u nacrtu samo šifrirano', 'nema', str_contains( (string) wp_json_encode( get_transient( Probe::DRAFT . $token ) ), $secret ) ? 'postoji' : 'nema' );
		$data = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		$check( 'poll prije probe: čeka, prikaz Uspostavljanje veze… bez postotka', 'queued/Uspostavljanje veze…/busy', ( $data['status'] ?? '' ) . '/' . ( $data['progress']['phase'] ?? '' ) . '/' . ( ! empty( $data['progress']['busy'] ) ? 'busy' : '-' ) );
		$check( 'poll pretplatnik', 403, cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $sub, true )['status'] );
		// No network: the draft's source reads the local file instead of the URL.
		$draft                          = get_transient( Probe::DRAFT . $token );
		$draft['profile']['sources'][0] = array_merge( $draft['profile']['sources'][0], array( 'transport' => 'file', 'path' => "{$work}/probe.json" ) );
		set_transient( Probe::DRAFT . $token, $draft, HOUR_IN_SECONDS );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
		$draft                                  = get_transient( Probe::DRAFT . $token );
		$draft['profile']['sources'][0]['path'] = "{$work}/wizard.json";
		set_transient( Probe::DRAFT . $token, $draft, HOUR_IN_SECONDS );
		$poll  = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true );
		$probe = $poll['json']['data'] ?? array();
		$found = $probe['sources']['feed'] ?? array();
		$check( 'proba gotova', 'done', ( $probe['status'] ?? '' ) . ( $probe['message'] ?? '' ) );
		$check( 'broj zapisa; uzorak proizvoda se ne prikazuje (nije u odgovoru)', '4/ne', ( $found['records'] ?? 0 ) . '/' . ( isset( $found['sample'] ) || isset( $probe['products'] ) ? 'da' : 'ne' ) );
		$check( 'izvor kategorija za korak Kategorije i marže: ključ iz prijedloga, svi ključevi izvora', 'feed/kategorija/6', ( $probe['category'][0]['id'] ?? '' ) . '/' . implode( ',', $probe['category'][0]['levels'] ?? array() ) . '/' . count( $probe['category'][0]['keys'] ?? array() ) );
		$check( 'prijedlog mapiranja', 'sifra/naziv/nabavna_cijena/kolicina', implode( '/', array( $found['suggestion']['sku'] ?? '-', $found['suggestion']['name'] ?? '-', $found['suggestion']['cost'] ?? '-', $found['suggestion']['stock'] ?? '-' ) ) );
		$check( 'kategorije uzorka (artikala/dostupno)', 'Laptopi:2/1/Monitori:2/2', implode( '/', array_map( static fn( $c ) => $c['path'][0] . ':' . $c['count'] . '/' . $c['available'], $found['categories'] ?? array() ) ) );
		$check( 'poll: za svaki izvor starost uzorka i vrijeme do novog dohvata', 'da', isset( $found['age'], $found['wait'] ) ? 'da' : 'ne' );
		$check( 'proba ne puni staging', 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE supplier LIKE 'test-ui-wizard%'" ) );
		$check( 'tajna u odgovoru poll', 'nema', str_contains( (string) $poll['body'] . wp_json_encode( $probe ), $secret ) ? 'postoji' : 'nema' );

		echo "== Čarobnjak: mapiranje\n";
		$map  = cbc_test_field_map( (string) ( $probe['map'] ?? '' ) );
		$keys = $map['feed']['keys'] ?? array();
		$by   = $map['feed']['by'] ?? array();
		$as   = static fn( string $label ) => $keys[ $by[ $label ] ?? -1 ]['as'] ?? '-';
		$check( 'korak 3: jedna tablica izvora, glavni, bez ključa spajanja i bez "prema predlošku"', 'feed/da/-/ne', implode( '/', array_keys( $map ) ) . '/' . ( ( $map['feed']['main'] ?? false ) ? 'da' : 'ne' ) . '/' . ( $map['feed']['join'] ?? '-' ) . '/' . ( str_contains( (string) ( $probe['map'] ?? '' ), 'value="keep:' ) ? 'da' : 'ne' ) );
		$check( 'svi ključevi feeda, svaki u svom retku, s primjerom', '6/CBC-TEST-UI-W1', count( $keys ) . '/' . ( $keys[ $by['sifra'] ?? -1 ]['example'] ?? '' ) );
		$check( 'prijedlog po nazivu i primjeru (barkod ostaje korisniku); kategorija nije izbor, bez napomene u retku', 'sku//name/cost/stock//0', implode( '/', array_map( $as, array( 'sifra', 'barkod', 'naziv', 'nabavna_cijena', 'kolicina', 'kategorija' ) ) ) . '/' . ( $keys[ $by['kategorija'] ?? -1 ]['extra'] ?? '-' ) );
		// 17 fixed choices, then those of this shop's plugins and settings (Targets), in their groups.
		$shop_choices = array_filter( \ConnectByCode\Admin\Field_Map::choices(), static fn( $c ) => 'core' !== $c['kind'] );
		$check( 'izbornik "Uvozi kao": Ne uvozi, 19 stalnih opcija (s preporučenom cijenom i valutom od 8.8.6; bez internih: razine kategorija, rezervni opis) i ' . count( $shop_choices ) . ' iz trgovine', ( 20 + count( $shop_choices ) ) . '/', count( $keys[0]['options'] ?? array() ) . '/' . ( $keys[0]['options'][0] ?? '-' ) );
		// Groups by WooCommerce's own names, in the admin's language.
		$check( 'izbornik iz registra ciljeva, po skupinama WooCommercea', implode( ',', array_unique( array_merge( array( __( 'Inventory', 'woocommerce' ), __( 'Product', 'woocommerce' ), 'Podaci ponude (Connect by CODE.)', __( 'Shipping', 'woocommerce' ), __( 'Images', 'woocommerce' ) . ' (uvoz u pripremi)', __( 'Attributes', 'woocommerce' ) ), array_column( $shop_choices, 'group' ) ) ) ), preg_match( '#<select data-fieldmap-as.*?</select>#s', (string) ( $probe['map'] ?? '' ), $m ) && preg_match_all( '#<optgroup label="([^"]+)"#', $m[0], $g ) ? implode( ',', $g[1] ) : '-' );
		$check( 'retci samo ključ, primjer i izbor (uz zupčanik postavki, 8.8.3): bez napomena; napredne postavke zatvorene (8.9.4)', '3/0/ne', implode( ',', array_unique( array_column( $keys, 'cells' ) ) ) . '/' . array_sum( array_column( $keys, 'extra' ) ) . '/' . ( preg_match( '#<details[^>]*\sopen#', (string) ( $probe['map'] ?? '' ) ) || str_contains( (string) ( $probe['map'] ?? '' ), 'data-fieldmap-opt' ) ? 'da' : 'ne' ) );
		$check( 'pretraga ključeva (uvijek od 8.9.4); broj zapisa uz izvor', 'da/da', ( ( $map['feed']['search'] ?? false ) ? 'da' : 'ne' ) . '/' . ( str_contains( (string) ( $map['feed']['count'] ?? '' ), '4 zapisa' ) ? 'da' : 'ne' ) );
		$pick    = static fn( array $change ) => cbc_test_field_map_post( $map, array( 'feed' => $change ) );
		$recent  = wp_json_encode( get_option( 'cbc_recent' ) );
		$r       = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $pick( array( 'nabavna_cijena' => '' ) ) ), $admin, true );
		$check( 'bez nabavne cijene: odbijeno, jedna rečenica', '400/Za nastavak odaberi još: nabavnu cijenu.', $r['status'] . '/' . ( $r['json']['data']['message'] ?? '' ) );
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $pick( array( 'sifra' => '', 'kolicina' => '' ) ) ), $admin, true );
		$check( 'bez šifre i zalihe: odbijeno, što fali', '400/Za nastavak odaberi još: šifru u glavnom izvoru, količinu.', $r['status'] . '/' . ( $r['json']['data']['message'] ?? '' ) );
		// The same key to one more field (a row added under the table): the name is the brand too.
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $pick( array( 'more' => array( array( 'key' => 'naziv', 'as' => 'brand' ) ) ) ) ), $admin, true );
		$check( 'drugačije mapiranje (naziv i kao brend) čita uzorak ponovno: brendovi uzorka', '4/CBC test čarobnjak 1', count( $roots( $r['json']['data']['sources']['feed']['brands'] ?? array() ) ) . '/' . ( current( $roots( $r['json']['data']['sources']['feed']['brands'] ?? array() ) ) ?: '' ) );
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $pick( array( 'category' => array( 'levels' => array( 'naziv' ), 'split' => '' ) ) ) ), $admin, true );
		$check( 'ispravak izvora kategorija čita uzorak ponovno: kategorije iz drugog ključa', '4/CBC test čarobnjak 1', count( $r['json']['data']['sources']['feed']['categories'] ?? array() ) . '/' . ( current( $r['json']['data']['sources']['feed']['categories'] ?? array() )['path'][0] ?? '' ) );
		$check( 'ponovno čitanje koristi zadržani uzorak (bez novog poziva)', 'isti', wp_json_encode( get_option( 'cbc_recent' ) ) === $recent ? 'isti' : 'promijenjen' );
		$check( 'ključ spajanja traži se samo sa šifrom glavnog izvora', 400, cbc_test_call( array( Wizard::class, 'join' ), array( 'token' => $token, 'key' => 99 ), $admin, true )['status'] );

		echo "== Čarobnjak: spremanje i prvi uvoz\n";
		// The last reading is the one saved (its categories and brands): back to the mapping the save sends.
		$check( 'zadnje čitanje uzorka pamti se za spremanje: kategorije opet iz ključa kategorije', '200/Laptopi', ( function () use ( $token, $pick, $admin ) {
			$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $pick( array( 'barkod' => 'ean' ) ) ), $admin, true );

			return $r['status'] . '/' . ( current( \ConnectByCode\Admin\Probe::load( $token )['probe']['sources']['feed']['categories'] ?? array() )['path'][0] ?? '' );
		} )() );
		$save = static fn( array $post, int $user = 0 ) => cbc_test_call( array( Wizard::class, 'save' ), $post + array( 'token' => $token, 'mapping' => $pick( array( 'barkod' => 'ean' ) ), 'unmapped' => 'mirror', 'run' => '1' ), $user ?: $admin, true );
		$cats = wp_json_encode( array( array( 'key' => Rules::key( array( 'Laptopi' ) ), 'term' => '', 'margin' => '30' ) ) );
		$check( 'spremanje pretplatnik', 403, $save( array( 'margin' => '25', 'categories' => $cats ), $sub )['status'] );
		$check( 'spremanje s neispravnom maržom', 400, $save( array( 'margin' => 'abc', 'categories' => $cats ) )['status'] );
		$check( 'spremanje s negativnom maržom kategorije', 400, $save( array( 'margin' => '25', 'categories' => wp_json_encode( array( array( 'key' => Rules::key( array( 'Laptopi' ) ), 'margin' => '-5' ) ) ) ) )['status'] );
		$check( 'odbijeno spremanje ne stvara dobavljača', 'ne', isset( Profiles::all()['test-ui-wizard'] ) ? 'da' : 'ne' );
		// The name as the brand too (a row added under the table): the sample's brands' tree, a margin on a brand and on it in its category.
		$named = $pick( array( 'barkod' => 'ean', 'more' => array( array( 'key' => 'naziv', 'as' => 'brand' ) ) ) );
		$tree  = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $named ), $admin, true )['json']['data']['sources']['feed']['brands'] ?? array();
		$brand = array_key_first( array_filter( $tree, static fn( $n ) => array( 'CBC test čarobnjak 2' ) === $n['path'] ) );
		$under = array_key_first( array_filter( $tree, static fn( $n ) => 'CBC test čarobnjak 2' === $n['path'][0] && count( $n['path'] ) > 1 ) );
		$check( 'stablo brendova uzorka: brend s kategorijom pod njim', 'da/da', ( null !== $brand ? 'da' : 'ne' ) . '/' . ( null !== $under ? 'da' : 'ne' ) );
		$r = $save( array( 'margin' => '25', 'categories' => $cats, 'excluded' => wp_json_encode( array( 'nepostoji' ) ), 'mapping' => $named, 'brands' => wp_json_encode( array( array( 'key' => $brand, 'margin' => '0' ), array( 'key' => (string) $under, 'margin' => '7' ), array( 'key' => 'nepostoji', 'margin' => '9' ) ) ) ) );
		$check( 'spremanje', '200/cbc_done=added&cbc_count=1', $r['status'] . '/' . preg_replace( '/^.*\?page=connect-by-code&/', '', (string) ( $r['json']['data']['redirect'] ?? '' ) ) );
		$profile = Profiles::get( 'test-ui-wizard' );
		$check( 'profil: mapiranje polja (s EAN-om koji je dodao korisnik)', 'sifra/barkod/naziv/nabavna_cijena/kolicina', $profile ? implode( '/', array( $profile->sources[0]['fields']['sku'], $profile->sources[0]['fields']['ean'] ?? '-', $profile->sources[0]['fields']['name'], $profile->sources[0]['fields']['cost'], $profile->sources[0]['fields']['stock'] ) ) : '-' );
		$check( 'adresa s tokenom u profilu samo šifrirano', 'nema', str_contains( (string) wp_json_encode( get_option( 'cbc_profile_vars' ) ) . wp_json_encode( get_option( 'cbc_profiles' ) ), $secret ) ? 'postoji' : 'nema' );
		$bm = $profile ? ( Rules::for( $profile )->data['brands'][ (string) $brand ] ?? array() ) : array();
		$check( 'marže stabla brendova iz čarobnjaka: brend 0 % (eksplicitno), brend u kategoriji 7 %, nepoznat redak ne', '0/0.07/1', wp_json_encode( $bm['margin'] ?? null ) . '/' . implode( ',', array_column( $bm['categories'] ?? array(), 'margin' ) ) . '/' . count( Rules::for( $profile )->data['brands'] ?? array() ) );
		$check( 'nepoznata isključena kategorija se ne sprema', 0, $profile ? count( Rules::for( $profile )->data['excluded'] ) : -1 );
		$check( 'raspored uključen', 'da', $profile && Scheduler::settings( $profile )['enabled'] ? 'da' : 'ne' );
		$check( 'nacrt obrisan; datoteka operatera ostaje (plugin briše samo svoje datoteke)', 'ne/da', ( false !== get_transient( Probe::DRAFT . $token ) ? 'da' : 'ne' ) . '/' . ( file_exists( "{$work}/probe.json" ) ? 'da' : 'ne' ) );
		$check( 'drugo spremanje istim tokenom', 410, $save( array( 'margin' => '25', 'categories' => $cats ) )['status'] );
		$info( sprintf( 'izvršeno zadataka Action Schedulera: %d', $run_ours() ) );
		$check( 'prvi uvoz: proizvodi u trgovini', 4, count( array_filter( array_map( $product, array( 'CBC-TEST-UI-W1', 'CBC-TEST-UI-W2', 'CBC-TEST-UI-W3', 'CBC-TEST-UI-W4' ) ) ) ) );
		$check( 'cijena: marža kategorije Laptopi 30 % (100 × 1,3)', '130', $product( 'CBC-TEST-UI-W1' ) ? (string) (float) $product( 'CBC-TEST-UI-W1' )->get_regular_price() : '-' );
		$check( 'cijena: zadana marža 25 % (50 × 1,25)', '62.5', $product( 'CBC-TEST-UI-W3' ) ? (string) (float) $product( 'CBC-TEST-UI-W3' )->get_regular_price() : '-' );
		$check( 'kategorija istog imena u trgovini', 'Monitori', $product( 'CBC-TEST-UI-W3' ) ? implode( ',', wp_get_post_terms( $product( 'CBC-TEST-UI-W3' )->get_id(), 'product_cat', array( 'fields' => 'names' ) ) ) : '-' );
		$check( 'zaliha', '0/outofstock', $product( 'CBC-TEST-UI-W2' ) ? $product( 'CBC-TEST-UI-W2' )->get_stock_quantity() . '/' . $product( 'CBC-TEST-UI-W2' )->get_stock_status() : '-' );

		echo "== Čarobnjak: predložak\n";
		// The shape of Microline's price list as the only source: a sku with a kit suffix, two category levels, the name.
		$tpl = current( array_filter( Wizard::templates()['microline']['sources'], static fn( $s ) => 'price_stock' === $s['role'] ) );
		$tpl = array_merge( $tpl, array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'url' => '', 'path' => "{$work}/tpl.xml", 'fields' => array_merge( $tpl['fields'], array( 'name' => 'name' ) ) ) );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			"{$work}/tpl.xml",
			'<priceList><item key="CBC-TEST-UI-T1" isKit="false" tradeMark="Acme" group="Računala" subType="Laptopi" sp="10.50" quantityAvailable="5" availability="Dovoljno (5 kom)"><name>CBC test predložak 1</name><mass uom="kg">9,1</mass><warranty uom="year">2</warranty></item>'
			. '<item key="CBC-TEST-UI-T2" isKit="true" tradeMark="Acme" group="Računala" subType="Monitori - LCD" sp="20.00" quantityAvailable="0" availability="Po narudžbi"><name>CBC test predložak 2</name><mass uom="kg">0,5</mass><warranty uom="year">1</warranty></item></priceList>'
		);
		$tt                = (string) ( cbc_test_call( $start, $custom( array( 'url' => $wurl ) ), $admin, true )['json']['data']['token'] ?? '' );
		$draft             = get_transient( Probe::DRAFT . $tt );
		$draft['custom']   = false;
		$draft['built']    = array();
		$draft['values']   = array();
		$draft['profile']  = array( 'id' => 'test-ui-tpl', 'name' => 'Test UI predložak', 'sources' => array( $tpl ) );
		set_transient( Probe::DRAFT . $tt, $draft, HOUR_IN_SECONDS );
		as_unschedule_all_actions( Probe::HOOK, array( $tt ) );
		Probe::handle( $tt );
		$probe = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $tt ), $admin, true )['json']['data'] ?? array();
		$map   = cbc_test_field_map( (string) ( $probe['map'] ?? '' ) );
		$keys  = $map['feed']['keys'] ?? array();
		$by    = $map['feed']['by'] ?? array();
		$key   = static fn( string $label ) => $keys[ $by[ $label ] ?? -1 ] ?? array();
		$check( 'predložak: proba gotova, korak 3 dobiva tablicu izvora', 'done/feed', ( $probe['status'] ?? '' ) . ( $probe['message'] ?? '' ) . '/' . implode( ',', array_keys( $map ) ) );
		$check( 'šifra sa sufiksom kompleta: samo naziv polja SKU na svom ključu, bez pravila u sučelju', 'sku/' . __( 'SKU', 'woocommerce' ) . '/0/', ( $key( '@key' )['as'] ?? '' ) . '/' . ( $key( '@key' )['text'] ?? '' ) . '/' . ( $key( '@key' )['extra'] ?? '-' ) . '/' . ( $map['feed']['rules'] ?? '-' ) );
		$check( 'kategorija: dvije razine na dva ključa, Ne uvozi bez napomene', '//0/0/@group,@subType', ( $key( '@group' )['as'] ?? '' ) . '/' . ( $key( '@subType' )['as'] ?? '' ) . '/' . ( $key( '@group' )['extra'] ?? '-' ) . '/' . ( $key( '@subType' )['extra'] ?? '-' ) . '/' . implode( ',', $probe['category'][0]['levels'] ?? array( '-' ) ) );
		$check( 'zaliha: obična Količina; dostupnost nije mapirana', 'stock/' . __( 'Quantity', 'woocommerce' ) . '/', ( $key( '@quantityAvailable' )['as'] ?? '' ) . '/' . ( $key( '@quantityAvailable' )['text'] ?? '' ) . '/' . ( $key( '@availability' )['as'] ?? '-' ) );
		// Since 8.9.4 one table in the feed's order: filters Svi / Mapirani / Nemapirani find the mapped keys.
		$check( 'filtri Svi / Mapirani / Nemapirani uz tablicu', 'all,mapped,unmapped', preg_match_all( '#data-fieldmap-filter="([a-z]+)"#', (string) ( $probe['map'] ?? '' ), $fm_m ) ? implode( ',', $fm_m[1] ) : '-' );
		$check( 'primjer vrijednosti uz ključ', 'CBC-TEST-UI-T1', $key( '@key' )['example'] ?? '' );
		$check( 'ključ se prikazuje bez "@", šalje se putanja', 'key/@key', ( $key( '@key' )['name'] ?? '' ) . '/' . ( $key( '@key' )['label'] ?? '' ) );
		$check( 'nijedan prikazani ključ ne počinje s "@"', 0, count( array_filter( $keys, static fn( $k ) => str_starts_with( $k['name'], '@' ) ) ) );
		$check( 'jedinica u retku roditelja, bez vlastitog retka', '9,1 kg/2 year/ne', ( $key( 'mass' )['example'] ?? '' ) . '/' . ( $key( 'warranty' )['example'] ?? '' ) . '/' . ( isset( $by['mass/@uom'] ) || isset( $by['warranty/@uom'] ) ? 'da' : 'ne' ) );
		$check( 'izbornik ima Težinu, Dužinu, Širinu i Visinu', 'da', ! array_diff( array( 'weight', 'length', 'width', 'height' ), $key( 'mass' )['options'] ?? array() ) ? 'da' : 'ne' );
		$check( 'nijedna posebna opcija predloška ("keep:") u izbornicima', 0, count( array_filter( $keys, static fn( $k ) => (bool) preg_grep( '/^keep:/', $k['options'] ) ) ) );
		$posted = static fn( array $change = array() ) => cbc_test_field_map_post( $map, array( 'feed' => $change ) );
		// The kept sample read again: per category its products and how many are in stock, the brands.
		$scan   = static fn( string $mapping ) => cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $tt, 'mapping' => $mapping ), $admin, true )['json']['data']['sources']['feed'] ?? array();
		$cats   = static fn( array $found ) => implode( '|', array_map( static fn( $c ) => implode( ' > ', $c['path'] ) . ':' . $c['count'] . '/' . $c['available'], array_filter( $found['categories'] ?? array(), static fn( $c ) => count( $c['path'] ) > 1 ) ) );
		$recent = wp_json_encode( get_option( 'cbc_recent' ) );
		$check( 'uzorak prema predlošku: dvije razine, monitor nije na zalihi', 'Računala > Laptopi:1/1|Računala > Monitori - LCD:1/0', $cats( $scan( $posted() ) ) );
		// 8.7.4: text as a quantity leaves values without a rule (refused); as a status the rules decide, a backorder is not "available".
		$text  = static fn( array $stock ) => $posted( array( '@quantityAvailable' => '', '@availability' => 'stock', 'stock' => $stock, 'category' => array( 'levels' => array( '@group', '@subType' ), 'split' => ' - ' ) ) );
		$r     = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $tt, 'mapping' => $text( array( 'mode' => 'quantity', 'rules' => array() ) ) ), $admin, true );
		$check( 'Količina na tekstu kao brojčana količina: vrijednosti bez pravila odbijene s popisom', '400/da', $r['status'] . '/' . ( str_contains( (string) ( $r['json']['data']['message'] ?? '' ), 'Dovoljno (5 kom) (1)' ) && str_contains( (string) ( $r['json']['data']['message'] ?? '' ), 'Po narudžbi (1)' ) ? 'da' : 'ne' ) );
		$found = $scan( $text( array( 'mode' => 'status', 'rules' => array( array( 'op' => '=', 'value' => 'Dovoljno (5 kom)', 'status' => 'instock' ), array( 'op' => '=', 'value' => 'Po narudžbi', 'status' => 'onbackorder' ) ) ) ) );
		$check( 'Količina na tekstu kao status: "Dovoljno (5 kom)" na zalihi, "Po narudžbi" po narudžbi (ne broji se kao dostupno); razine razdvojene s " - " (ispravak izvora kategorija)', 'Računala > Laptopi:1/1|Računala > Monitori:1/0|Računala > Monitori > LCD:1/0', $cats( $found ) );
		$found = $scan( $posted( array( '@tradeMark' => 'name', 'name' => 'brand' ) ) );
		$check( 'svaki ključ se može promijeniti: naziv iz brenda, brend iz naziva', 'CBC test predložak 1,CBC test predložak 2', implode( ',', $roots( $found['brands'] ?? array() ) ) );
		$check( 'ponovno čitanje ne zove dobavljača', 'isti', wp_json_encode( get_option( 'cbc_recent' ) ) === $recent ? 'isti' : 'promijenjen' );
		$r = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $tt, 'mapping' => $posted(), 'margin' => '10', 'unmapped' => 'skip', 'run' => '' ), $admin, true );
		$check( 'spremanje bez izmjena: polja kao u predlošku', '200/isti', $r['status'] . '/' . ( ( Profiles::all()['test-ui-tpl']['sources'][0]['fields'] ?? null ) === $tpl['fields'] ? 'isti' : 'različiti' ) );

		echo "== Čarobnjak: stranica\n";
		wp_set_current_user( $admin );
		set_current_screen( 'admin_page_connect-by-code-new' );
		ob_start();
		Wizard::render();
		$html = (string) ob_get_clean();
		$steps = \ConnectByCode\Import\Offers::licensed( \ConnectByCode\License\License::allows_brand_margin() ) ? 'source,connect,mapping,categories,brands,summary' : 'source,connect,mapping,categories,summary';
		$check( 'koraci iz zajedničke definicije (marže po brendu prema licenci), redom; numerirani bez zaslona povezivanja (dio koraka 1, pravilo 2n)', $steps . '/' . implode( ',', range( 1, substr_count( $steps, ',' ) ) ), ( preg_match_all( '#data-step="([a-z]+)" data-wizard-panel>#', $html, $m ) ? implode( ',', $m[1] ) : '-' ) . '/' . ( preg_match_all( '#wizard__step-num">(\d+)<#', $html, $m ) ? implode( ',', $m[1] ) : '-' ) );
		$check( 'korak 3: prazna komponenta mapiranja čeka probu (tablice stižu iz polla)', 'da/0/name,cost,stock', ( str_contains( $html, 'data-fieldmap>' ) ? 'da' : 'ne' ) . '/' . substr_count( $html, 'data-fieldmap-source=' ) . '/' . implode( ',', ( preg_match( '#<script type="application/json" data-fieldmap-data>(.*?)</script>#s', $html, $m ) ? json_decode( $m[1], true ) : array() )['required'] ?? array() ) );
		$wdata = preg_match( '#<script type="application/json" data-wizard-data>(.*?)</script>#s', $html, $m ) ? json_decode( $m[1], true ) : array();
		$check( 'povezivanje: bez prikaza uzorka (nema tablice proizvoda ni teksta uzorka)', 'ne/ne', ( isset( $wdata['text']['kept'] ) || isset( $wdata['text']['products'] ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html, 'data-wizard-result' ) ? 'da' : 'ne' ) );
		$check( 'korak 3 bez pregleda proizvoda i gumba Osvježi pregled', 'ne', str_contains( $html, 'data-wizard="preview"' ) || str_contains( $html, 'data-wizard-preview' ) ? 'da' : 'ne' );
		$check( 'korak 4: stablo kategorija otvoreno i za predloške (bez preklopnika)', 'da/ne', ( str_contains( $html, 'data-cattree>' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html, 'data-wizard-detail' ) ? 'da' : 'ne' ) );
		$item = static fn( string $name ): string => '#data-wizard-other>(?:<img[^>]*>|<span[^>]*>[^<]*</span>)' . preg_quote( $name, '#' );
		$check( 'predlošci MSAN i ALSO se mogu odabrati ili su već dodani', 2, count( array_filter( array( 'msan', 'also' ), static fn( $id ) => str_contains( $html, 'name="template" value="' . $id . '"' ) || isset( Profiles::all()[ $id ] ) ) ) );
		$check( 'vrste vlastitog izvora (SFTP uvijek, bez cURL-a)', 'http/ftp/sftp:da/cert', implode( '/', array_map( static fn( $t ) => 'sftp' === $t ? 'sftp:' . ( preg_match( '#<option value="sftp"(?! disabled)#', $html ) ? 'da' : 'ne' ) : ( str_contains( $html, '<option value="' . $t . '"' ) ? $t : '-' ), array( 'http', 'ftp', 'sftp', 'cert' ) ) ) );
		$added = array_intersect_key( Wizard::templates(), Profiles::all() );
		$check( 'dodani predlošci se ne mogu odabrati (u istom retku, onemogućeni, 8.7.7.8a)', count( $added ), count( array_filter( $added, static fn( $tpl, $id ) => (bool) preg_match( '#name="template" value="' . preg_quote( $id, '#' ) . '"[^>]*disabled#', $html ), ARRAY_FILTER_USE_BOTH ) ) );
		$check( 'tajna u HTML-u čarobnjaka', 'nema', str_contains( $html, $secret ) ? 'postoji' : 'nema' );
		break;

	case 'supplier':
		$id    = 'test-ui-wizard';
		$page  = array( Supplier_Page::class, 'save' );
		$saved = static fn( array $r ) => str_contains( (string) $r['redirect'], 'cbc_saved=' ) ? 'spremljeno' : ( $r['redirect'] ? 'odbijeno' : (string) $r['status'] );
		$form  = static fn( string $section, array $post, int $user = 0 ) => cbc_test_call( $page, array( 'cbc_supplier' => $id, 'cbc_section' => $section ) + $post, $user ?: $admin, true );
		$html  = static function ( string $tab ) use ( $admin, $id ): string {
			wp_set_current_user( $admin );
			set_current_screen( 'admin_page_connect-by-code-supplier' );
			$_GET = array( 'supplier' => $id, 'tab' => $tab );
			ob_start();
			Supplier_Page::render();
			$_GET = array();

			return (string) ob_get_clean();
		};

		echo "== Stranica dobavljača: zaštita\n";
		$check( 'spremanje pretplatnik', 403, $form( 'schedule', array( 'offer' => 1800, 'content' => 86400 ), $sub )['status'] );
		$check( 'spremanje administrator bez noncea', 403, cbc_test_call( $page, array( 'cbc_supplier' => $id, 'cbc_section' => 'schedule' ), $admin )['status'] );
		$check( 'nepostojeći dobavljač', 400, cbc_test_call( $page, array( 'cbc_supplier' => '../nepostoji', 'cbc_section' => 'schedule' ), $admin, true )['status'] );
		$check( 'nepoznat dio forme', 400, $form( 'license', array() )['status'] );

		echo "== Tabovi\n";
		foreach ( Supplier_Page::TABS as $tab ) {
			$out = $html( $tab );
			$check( "tab {$tab}", 'prikazan, bez tajne', ( str_contains( $out, 'data-supplier-tab="' . $tab . '" aria-current="page"' ) ? 'prikazan' : 'nije prikazan' ) . ', ' . ( str_contains( $out, $secret ) ? 's tajnom' : 'bez tajne' ) );
		}
		$check( 'pregled: zadnji događaji iz loga', 'da', str_contains( $html( 'summary' ), '<code>created</code>' ) ? 'da' : 'ne' );
		$tree = preg_match( '#<script type="application/json" data-cattree-data>(.*?)</script>#s', $html( 'categories' ), $m ) ? json_decode( $m[1], true ) : array();
		$check( 'kategorije: stablo iz uzorka (artikala/dostupno/za uvoz)', 'Laptopi:2/1/da,Monitori:2/2/da', implode( ',', array_map( static fn( $n ) => $n['path'][0] . ':' . $n['count'] . '/' . $n['available'] . '/' . ( $n['off'] ? 'ne' : 'da' ), $tree['nodes'] ?? array() ) ) );
		$check( 'kategorije: popis kategorija trgovine u stablu', 'da', ! empty( $tree['shop'] ) && isset( $tree['shop'][0][0], $tree['shop'][0][1], $tree['shop'][0][2] ) ? 'da' : 'ne' );

		echo "== Povezivanje\n";
		$before = Profiles::values( $id )['url'];
		$check( 'prazno polje zadržava tajnu', 'spremljeno/ista', $saved( $form( 'connection', array( 'values' => array( 'url' => '' ) ) ) ) . '/' . ( Profiles::values( $id )['url'] === $before ? 'ista' : 'promijenjena' ) );
		$check( 'adresa ftp:// odbijena', 'odbijeno/ista', $saved( $form( 'connection', array( 'values' => array( 'url' => 'ftp://example.invalid/x' ) ) ) ) . '/' . ( Profiles::values( $id )['url'] === $before ? 'ista' : 'promijenjena' ) );
		$check( 'poruka o grešci jednom', 'da/ne', ( str_contains( $html( 'connection' ), 'mora počinjati s http:// ili https://' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $html( 'connection' ), 'mora počinjati s http:// ili https://' ) ? 'da' : 'ne' ) );
		$check( 'nova adresa', 'spremljeno/nova', $saved( $form( 'connection', array( 'values' => array( 'url' => "https://example.invalid/novi.json?token={$secret}2" ) ) ) ) . '/' . ( str_ends_with( Profiles::values( $id )['url'], 'novi.json?token=' . $secret . '2' ) ? 'nova' : 'stara' ) );
		$check( 'nova tajna u HTML-u', 'nema', str_contains( $html( 'connection' ), $secret ) ? 'postoji' : 'nema' );
		$check( 'izvor bez predloška: "bez ograničenja" se nudi', 'da', str_contains( $html( 'connection' ), 'name="sources[feed][min_interval]"' ) && str_contains( $html( 'connection' ), '<option value="0"' ) ? 'da' : 'ne' );
		$state = Profiles::state( $id );
		$state['sources']['feed']['etag'] = 'W/"cbc-test"';
		Profiles::save_state( $id, $state );
		$src  = static fn() => Profiles::all()[ $id ]['sources'][0];
		$orig = $src();
		$r   = $form( 'connection', array( 'sources' => array( 'feed' => array( 'format' => $src()['format'], 'record' => $src()['record'], 'decimal' => 'dot', 'min_interval' => 0 ) ) ) );
		$check( 'decimalni separator: spremljen, sljedeći ciklus ponovno piše sadržaj (bez ETag-a, sadržaj za ponovno pisanje)', 'rewrite/dot/bez/da', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) ) . '/' . $src()['decimal'] . '/' . ( isset( Profiles::state( $id )['sources']['feed']['etag'] ) ? 's' : 'bez' ) . '/' . ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = %s AND content_applied = ''", $id ) ) > 0 ? 'da' : 'ne' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$check( 'nepoznat format odbijen', 'odbijeno/' . $orig['format'], $saved( $form( 'connection', array( 'sources' => array( 'feed' => array( 'format' => 'yaml', 'record' => '', 'decimal' => 'dot', 'min_interval' => 0 ) ) ) ) ) . '/' . $src()['format'] );
		$r = $form( 'connection', array( 'sources' => array( 'feed' => array( 'format' => $src()['format'], 'record' => $src()['record'], 'decimal' => 'dot', 'min_interval' => 0 ) ) ) );
		$check( 'spremanje bez izmjena izvora: samo spremljeno', 'saved', preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) );
		$form( 'connection', array( 'sources' => array( 'feed' => array( 'format' => $orig['format'], 'record' => $orig['record'], 'decimal' => $orig['decimal'] ?? 'auto', 'min_interval' => 0 ) ) ) );

		echo "== Mapiranje\n";
		$tab   = $html( 'mapping' );
		$tmap  = cbc_test_field_map( substr( $tab, (int) strpos( $tab, '<section class="fieldmap__source"' ) ) );
		$tkeys = $tmap['feed']['keys'] ?? array();
		$check( 'bez uzorka: samo spremljeni ključevi sa svojim izborima, bez pregleda', '6/sku/ne', count( $tkeys ) . '/' . ( $tkeys[ $tmap['feed']['by']['sifra'] ?? -1 ]['as'] ?? '' ) . '/' . ( str_contains( $tab, 'data-supplier-preview' ) ? 'da' : 'ne' ) );
		$check( 'retci bez napomena ispod izbornika', '0/ne', array_sum( array_column( $tkeys, 'extra' ) ) . '/' . ( str_contains( $tab, 'data-fieldmap-dropped' ) ? 'da' : 'ne' ) );
		$old   = Profiles::all()[ $id ];
		$mform = static fn( array $map, array $change = array(), array $extra = array() ) => $form( 'mapping', array( 'mapping' => cbc_test_field_map_post( $map, $change ), 'sample' => '' ) + $extra );
		$r     = $mform( $tmap );
		$check( 'spremanje bez izmjena: mapiranje isto', 'saved/isto', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) ) . '/' . ( Profiles::all()[ $id ]['sources'] === $old['sources'] ? 'isto' : 'promijenjeno' ) );
		$r = $mform( $tmap, array( 'feed' => array( 'barkod' => '' ) ) );
		$check( 'EAN više nije povezan: spremljeno, sljedeći ciklus ponovno piše sadržaj', 'rewrite/ne', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) ) . '/' . ( isset( Profiles::all()[ $id ]['sources'][0]['fields']['ean'] ) ? 'da' : 'ne' ) );
		$_GET = array( 'supplier' => $id, 'tab' => 'mapping', 'cbc_saved' => 'rewrite' );
		ob_start();
		Supplier_Page::render();
		$check( 'poruka: sljedeći ciklus ponovno piše sadržaj', 'da', str_contains( (string) ob_get_clean(), 'pri sljedećem uvozu sadržaja' ) ? 'da' : 'ne' );
		$_GET = array();
		$check( 'obrazac s ključevima koji su se u međuvremenu promijenili: odbijeno', 'odbijeno', $saved( $mform( $tmap ) ) );
		$tab  = $html( 'mapping' );
		$tmap = cbc_test_field_map( substr( $tab, (int) strpos( $tab, '<section class="fieldmap__source"' ) ) );
		$check( 'bez šifre odbijeno', 'odbijeno', $saved( $mform( $tmap, array( 'feed' => array( 'sifra' => '' ) ) ) ) );
		$check( 'Mapiranje više nema prekidač "samo na zalihi" (pravilo je na Postavkama)', 'ne', str_contains( $html( 'mapping' ), 'only_in_stock' ) ? 'da' : 'ne' );
		Profiles::save( $old );
		$check( 'bez predloška nema "Vrati na predložak"', 'ne', str_contains( $html( 'mapping' ), 'name="reset"' ) ? 'da' : 'ne' );

		// A supplier made from a template (a template file only for this test): sample, mapping, reset, limits.
		$tid = 'test-ui-tpl';
		$tpl = Profiles::all()[ $tid ];
		$tpl['sources'][0]['min_interval'] = 3600;
		$tpl['sources'][0]['path']         = "{$work}/tpl.xml";
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			"{$work}/tpl.xml",
			'<priceList><item key="CBC-TEST-UI-T1" isKit="false" tradeMark="Acme" group="Računala" subType="Laptopi" sp="10.50" quantityAvailable="5" availability="Dovoljno (5 kom)"><name>CBC test predložak 1</name></item>'
			. '<item key="CBC-TEST-UI-T2" isKit="true" tradeMark="Acme" group="Računala" subType="Monitori - LCD" sp="20.00" quantityAvailable="0" availability="Po narudžbi"><name>CBC test predložak 2</name></item></priceList>'
		);
		file_put_contents( CBC_PATH . 'profiles/test-ui-tpl.json', wp_json_encode( $tpl ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		Profiles::save( $tpl );
		$tform = static fn( string $section, array $post ) => cbc_test_call( $page, array( 'cbc_supplier' => $tid, 'cbc_section' => $section ) + $post, $admin, true );
		$thtml = static function ( string $tab ) use ( $admin, $tid ): string {
			wp_set_current_user( $admin );
			set_current_screen( 'admin_page_connect-by-code-supplier' );
			$_GET = array( 'supplier' => $tid, 'tab' => $tab );
			ob_start();
			Supplier_Page::render();
			$_GET = array();

			return (string) ob_get_clean();
		};
		$limit = static fn( int $every ) => $saved( $tform( 'connection', array( 'sources' => array( 'feed' => array( 'format' => $tpl['sources'][0]['format'], 'record' => $tpl['sources'][0]['record'], 'decimal' => $tpl['sources'][0]['decimal'] ?? 'auto', 'min_interval' => $every ) ) ) ) );
		$check( 'najčešće: ispod predloška (1 h) se ne nudi', 'ne/ne/da', ( str_contains( $thtml( 'connection' ), '<option value="0"' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $thtml( 'connection' ), '<option value="1800"' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $thtml( 'connection' ), '<option value="7200"' ) ? 'da' : 'ne' ) );
		$check( 'najčešće: 30 min odbijeno, 2 h prihvaćeno, natrag na 1 h prihvaćeno', 'odbijeno/spremljeno/7200/spremljeno/3600', $limit( 1800 ) . '/' . $limit( 7200 ) . '/' . Profiles::all()[ $tid ]['sources'][0]['min_interval'] . '/' . $limit( 3600 ) . '/' . Profiles::all()[ $tid ]['sources'][0]['min_interval'] );

		$r     = cbc_test_call( array( Supplier_Page::class, 'sample' ), array( 'supplier' => $tid ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		$check( 'Osvježi uzorak: proba zakazana', '200/da', $r['status'] . '/' . ( as_next_scheduled_action( Probe::HOOK, array( $token ) ) ? 'da' : 'ne' ) );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
		$poll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		$smap = cbc_test_field_map( (string) ( $poll['map'] ?? '' ) );
		$skey = static fn( string $label ) => $smap['feed']['keys'][ $smap['feed']['by'][ $label ] ?? -1 ] ?? array();
		$check( 'uzorak: tablica sa spremljenim mapiranjem i svim ključevima feeda', 'done/' . __( 'SKU', 'woocommerce' ) . '/da', ( $poll['status'] ?? '' ) . ( $poll['message'] ?? '' ) . '/' . ( $skey( '@key' )['text'] ?? '' ) . '/' . ( count( $smap['feed']['keys'] ?? array() ) > 6 ? 'da' : 'ne' ) );
		$check( 'tab nakon uzorka: ključevi iz feeda', 'da', str_contains( $thtml( 'mapping' ), 'value="sku" selected' ) && str_contains( $thtml( 'mapping' ), '>tradeMark<' ) && ! str_contains( $thtml( 'mapping' ), '>@tradeMark<' ) ? 'da' : 'ne' );
		$r = $tform( 'mapping', array( 'mapping' => cbc_test_field_map_post( $smap, array( 'feed' => array( 'name' => '', '@tradeMark' => 'name' ) ) ), 'sample' => $token ) );
		$check( 'novi ključ za naziv iz uzorka spremljen', 'rewrite/@tradeMark', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) ) . '/' . ( Profiles::all()[ $tid ]['sources'][0]['fields']['name'] ?? '' ) );
		$r = $tform( 'mapping', array( 'mapping' => cbc_test_field_map_post( $smap, array( 'feed' => array( 'name' => '', '@group' => 'name' ) ) ), 'sample' => 'drugi' ) );
		$check( 'ključ iz feeda bez važećeg uzorka se ne sprema', 'odbijeno', $saved( $r ) );
		$check( 'stranica nudi "Vrati na predložak" s potvrdom', 'da', preg_match( '#name="reset" value="1"\s+data-cbc-confirm-title#', $thtml( 'mapping' ) ) ? 'da' : 'ne' );
		$r = $tform( 'mapping', array( 'reset' => '1' ) );
		$check( 'Vrati na predložak: polja kao u predlošku', 'rewrite/isti', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : $saved( $r ) ) . '/' . ( Profiles::all()[ $tid ]['sources'][0]['fields'] === $tpl['sources'][0]['fields'] ? 'isti' : 'različiti' ) );
		wp_delete_file( CBC_PATH . 'profiles/test-ui-tpl.json' );

		echo "== Raspored\n";
		$check( 'interval koji nije na popisu', 'odbijeno', $saved( $form( 'schedule', array( 'enabled' => 1, 'offer' => 1234, 'content' => 86400 ) ) ) );
		$check( 'isključen, cijene svakih 30 min', 'spremljeno', $saved( $form( 'schedule', array( 'offer' => 1800, 'content' => 43200 ) ) ) );
		$set = Scheduler::settings( Profiles::get( $id ) );
		$check( 'raspored spremljen, bez zakazanih ciklusa', 'ne/1800/43200/0', ( $set['enabled'] ? 'da' : 'ne' ) . "/{$set['offer']}/{$set['content']}/" . ( Scheduler::pending( $id, 'offer' ) + Scheduler::pending( $id, 'content' ) ) );
		$data                               = Profiles::all()[ $id ];
		$data['sources'][0]['min_interval'] = 3600;
		Profiles::save( $data );
		$check( 'kraće od min_interval izvora (1 h)', 'odbijeno', $saved( $form( 'schedule', array( 'enabled' => 1, 'offer' => 1800, 'content' => 86400 ) ) ) );
		$check( 'tab ne nudi kraće od min_interval', 'ne', str_contains( $html( 'schedule' ), 'value="1800"' ) ? 'da' : 'ne' );
		$check( 'uključen, svakih 1 h', 'spremljeno/da', $saved( $form( 'schedule', array( 'enabled' => 1, 'offer' => 3600, 'content' => 86400 ) ) ) . '/' . ( Scheduler::pending( $id, 'offer' ) > 0 ? 'da' : 'ne' ) );

		echo "== Kategorije i marže\n";
		$laptopi  = Rules::key( array( 'Laptopi' ) );
		$monitori = Rules::key( array( 'Monitori' ) );
		$term     = (int) ( get_term_by( 'name', 'Monitori', 'product_cat' ) ?: null )?->term_id;
		$cats     = static fn( array $rows ) => wp_json_encode( $rows );
		$check( 'negativna marža kategorije', 'odbijeno/0.3', $saved( $form( 'categories', array( 'margin' => '40', 'unmapped' => 'mirror', 'categories' => $cats( array( array( 'key' => $monitori, 'term' => '', 'margin' => '-5' ) ) ) ) ) ) . '/' . Rules::for( Profiles::get( $id ) )->category( array( 'Laptopi' ) )['margin'] );
		// Starter only for this form, in memory (never stored, the server is never asked): a development copy without a license opens every limit (Offers::dev()).
		$as_starter = static function ( callable $fn ) {
			$secret = \ConnectByCode\Support\Crypto::encrypt( (string) wp_json_encode( array( 'token' => 'cbc-test-k7', 'key' => 'CBC-TEST-K7' ) ) );
			$filter = static fn() => array( 'secret' => $secret, 'host' => 'cbc-test-k7.local', 'license' => array( 'plan' => 'starter', 'suppliers' => 10, 'ean' => false, 'offers' => false, 'status' => 'active', 'expires_at' => 0 ), 'activated_at' => time(), 'checked_at' => time() );
			add_filter( 'pre_option_cbc_hub_site', $filter );
			try {
				return $fn();
			} finally {
				remove_filter( 'pre_option_cbc_hub_site', $filter );
			}
		};
		$r = $as_starter( static fn() => $form(
			'categories',
			array(
				'margin'     => '40',
				'unmapped'   => 'mirror',
				'categories' => $cats(
					array(
						array( 'key' => $laptopi, 'term' => (string) $term, 'margin' => '' ),
						array( 'key' => $monitori, 'term' => '', 'margin' => '10' ),
						array( 'key' => 'nepostoji', 'term' => '', 'margin' => '50' ),
					)
				),
				'brands'     => array( 'name' => array( 'Acme' ), 'margin' => array( '90' ) ),
			)
		) );
		$rules = Rules::for( Profiles::get( $id ) );
		$check( 'spremanje kategorija i marži', 'spremljeno', $saved( $r ) );
		$check( 'zadana 40 %, Laptopi → Monitori bez marže, Monitori 10 %', "0.4/{$term}/-/0.1", $rules->data['default_margin'] . '/' . $rules->category( array( 'Laptopi' ) )['term'] . '/' . ( $rules->data['categories'][ $laptopi ]['margin'] ?? '-' ) . '/' . $rules->category( array( 'Monitori' ) )['margin'] );
		$check( 'nepoznata kategorija i brend na Starteru (licenca u memoriji) se ne spremaju; marže brenda iz čarobnjaka ostaju', '2/0/1', count( $rules->data['categories'] ) . '/' . ( isset( $rules->data['brands']['acme'] ) ? 1 : 0 ) . '/' . count( $rules->data['brands'] ) );
		cbc_test_call( array( Supplier_List::class, 'run' ), array( 'supplier' => $id, 'kind' => 'offer' ), $admin, true );
		$info( sprintf( 'ciklus cijena i zaliha: izvršeno zadataka %d', $run_ours() ) );
		$check( 'nova cijena Laptopi: zadana 40 % (100 × 1,4)', '140', (string) (float) $product( 'CBC-TEST-UI-W1' )->get_regular_price() );
		$check( 'nova cijena Monitori: 10 % (50 × 1,1)', '55', (string) (float) $product( 'CBC-TEST-UI-W3' )->get_regular_price() );
		$check( 'proizvod iz Laptopa prebačen u Monitori', 'Monitori', implode( ',', wp_get_post_terms( $product( 'CBC-TEST-UI-W1' )->get_id(), 'product_cat', array( 'fields' => 'names' ) ) ) );
		$keep = array( 'margin' => '40', 'unmapped' => 'mirror', 'categories' => $cats( array( array( 'key' => $monitori, 'term' => '', 'margin' => '10' ) ) ) );
		$check( 'isključi Monitori (nepoznati ključ se odbacuje)', 'spremljeno/' . $monitori, $saved( $form( 'categories', $keep + array( 'excluded' => wp_json_encode( array( $monitori, 'nepostoji' ) ) ) ) ) . '/' . implode( ',', array_keys( Rules::for( Profiles::get( $id ) )->data['excluded'] ) ) );
		$check( 'spremanje bez polja excluded ne mijenja isključene', 1, $saved( $form( 'categories', $keep ) ) === 'spremljeno' ? count( Rules::for( Profiles::get( $id ) )->data['excluded'] ) : -1 );
		cbc_test_call( array( Supplier_List::class, 'run' ), array( 'supplier' => $id, 'kind' => 'offer' ), $admin, true );
		$info( sprintf( 'ciklus cijena i zaliha: izvršeno zadataka %d', $run_ours() ) );
		$check( 'isključena kategorija: proizvodi ostaju, nema na zalihi', '2/outofstock,outofstock/instock', count( array_filter( array( $product( 'CBC-TEST-UI-W3' ), $product( 'CBC-TEST-UI-W4' ) ) ) ) . '/' . $product( 'CBC-TEST-UI-W3' )->get_stock_status() . ',' . $product( 'CBC-TEST-UI-W4' )->get_stock_status() . '/' . $product( 'CBC-TEST-UI-W1' )->get_stock_status() );
		$check( 'ponovno označi sve', 'spremljeno/0', $saved( $form( 'categories', $keep + array( 'excluded' => '[]' ) ) ) . '/' . count( Rules::for( Profiles::get( $id ) )->data['excluded'] ) );
		cbc_test_call( array( Supplier_List::class, 'run' ), array( 'supplier' => $id, 'kind' => 'offer' ), $admin, true );
		$info( sprintf( 'ciklus cijena i zaliha: izvršeno zadataka %d', $run_ours() ) );
		$check( 'ponovno označena kategorija: zaliha vraćena', '9/instock', $product( 'CBC-TEST-UI-W3' )->get_stock_quantity() . '/' . $product( 'CBC-TEST-UI-W3' )->get_stock_status() );

		echo "== Ponuda i postavke\n";
		$check( 'prioritet na Starteru (licenca u memoriji) ostaje cijena', 'spremljeno/price/0', $saved( $as_starter( static fn() => $form( 'offer', array( 'winner_rule' => 'priority', 'priority' => '50' ) ) ) ) . '/' . Rules::for( Profiles::get( $id ) )->data['winner_rule'] . '/' . Rules::for( Profiles::get( $id ) )->data['priority'] );
		$r = cbc_test_call( array( Supplier_List::class, 'pause' ), array( 'cbc_suppliers' => array( $id ), 'cbc_paused' => '1', 'cbc_back' => $id ), $admin, true );
		$check( 'pauza sa stranice vraća na tab Raspored', 'da/ne', ( str_contains( (string) $r['redirect'], 'page=connect-by-code-supplier&supplier=test-ui-wizard&tab=schedule' ) && str_contains( (string) $r['redirect'], 'cbc_done=paused' ) ? 'da' : 'ne' ) . '/' . ( Scheduler::settings( Profiles::get( $id ) )['enabled'] ? 'da' : 'ne' ) );
		$check( 'zapisi o promjenama u logu', 14, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'settings'", $id ) ) );

		echo "== Logovi\n";
		$logs = static function ( array $get ) use ( $admin ): string {
			wp_set_current_user( $admin );
			set_current_screen( 'connect-by-code_page_connect-by-code-logs' );
			$_GET = $get;
			ob_start();
			( new Admin() )->render_logs();
			$_GET = array();

			return (string) ob_get_clean();
		};
		$rows = static fn( string $out ): int => (int) preg_match_all( '#<tr[^>]* data-log-supplier="#', $out );
		$check( 'pretplatnik nema pristup', 'odbijen', 200 === cbc_test_call( array( new Admin(), 'render_logs' ), array(), $sub )['status'] ? 'prikazano' : 'odbijen' );
		Log::error( $id, 'test_fetch', 'CBC-TEST dohvat nije uspio: https://example.invalid/feed?token=tajna123' );
		for ( $i = 1; $i <= 55; $i++ ) {
			Log::info( $id, 'test_page', "CBC-TEST stranica {$i}" );
		}
		$out = $logs( array( 'supplier' => $id, 'level' => 'error' ) );
		$check( 'greške dobavljača: jedan redak, tajna maskirana', '1/token=***/bez tajne', $rows( $out ) . '/' . ( str_contains( $out, 'token=***' ) ? 'token=***' : 'nema maske' ) . '/' . ( str_contains( $out, 'tajna123' ) ? 's tajnom' : 'bez tajne' ) );
		$out = $logs( array( 'supplier' => $id ) );
		$check( 'filtar dobavljača: svaki redak je njegov', $rows( $out ), preg_match_all( '#<tr[^>]* data-log-supplier="' . preg_quote( $id, '#' ) . '">\s*<td[^>]*>[^<]*</td>\s*<td[^>]*>\s*<a href="[^"]*supplier=' . preg_quote( $id, '#' ) . '(?![\\w-])#', $out ) );
		$out  = $logs( array( 'supplier' => $id, 's' => 'CBC-TEST stranica' ) );
		$last = $logs( array( 'supplier' => $id, 's' => 'CBC-TEST stranica', 'paged' => 2 ) );
		$check( 'pretraga i straničenje: 50 + 5 zapisa', '50/5/stranica 2', $rows( $out ) . '/' . $rows( $last ) . '/' . ( str_contains( $out, 'paged=2' ) ? 'stranica 2' : 'bez stranice 2' ) );
		$out = $logs( array( 'level' => 'x', 'supplier' => '../nepostoji' ) );
		$check( 'nepoznata razina i dobavljač se zanemaruju', number_format_i18n( Log::count() ), preg_match( '#od ([\d.,]+) zapisa#', $out, $m ) ? $m[1] : '?' );
		$check( 'pregled dobavljača vodi na njegove logove', 'da', str_contains( $html( 'summary' ), 'page=connect-by-code-logs&#038;supplier=' . $id ) ? 'da' : 'ne' );
		break;

	case 'cleanup':
		if ( ! is_readable( "{$work}/snapshot" ) ) {
			break;
		}
		echo "== Uklanjanje privremenih podataka\n";
		$info( sprintf( 'obrisano proizvoda %d', $remove() ) );
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'fields' => 'ids' ) );
		$newer = array_filter( is_array( $terms ) ? $terms : array(), static fn( $t ) => $t > (int) file_get_contents( "{$work}/terms" ) && 0 === (int) get_term( $t )->count ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		array_map( static fn( $t ) => wp_delete_term( $t, 'product_cat' ), $newer );
		$info( sprintf( 'obrisano praznih kategorija iz testa %d', count( $newer ) ) );
		echo "== Pravi dobavljači\n";
		$check( 'proizvodi i veze nepromijenjeni', (string) file_get_contents( "{$work}/snapshot" ), $real() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$check( 'privremeni dobavljači i pretplatnik uklonjeni', 0, count( array_intersect( $ids, array_keys( Profiles::all() ) ) ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-ui-%'" ) + ( get_user_by( 'login', 'cbc-test-korak7' ) ? 1 : 0 ) );
		break;
}
PHP

php_phase() {
	wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$PHP_FILE" "$1" "$WORK" "$PLUGIN" "${2:-0}" 2>&1 | tee -a "$OUT"
	return "${PIPESTATUS[0]}"
}

finish() {
	php_phase cleanup
	local ok fail
	ok=$(grep -c '^OK ' "$OUT")
	fail=$(grep -c '^FAIL' "$OUT")
	printf "\n%s: %d OK, %d FAIL (%d s)\n" "$([ "$fail" -eq 0 ] && echo 'SVE OK' || echo 'NEUSPJEŠNO')" "$ok" "$fail" "$(( $(date +%s) - STARTED ))"
	rm -rf "$WORK"
	[ "$fail" -eq 0 ]
}

# Whatever happens, the temporary data goes and the real suppliers are compared.
trap 'php_phase cleanup >/dev/null 2>&1; rm -rf "$WORK"' INT TERM

if ! php_phase start "$([ "$MODE" = reset ] && echo 1 || echo 0)"; then
	finish
	exit 1
fi

php_phase handlers
php_phase delete
php_phase wizard
php_phase supplier

trap - INT TERM
finish
