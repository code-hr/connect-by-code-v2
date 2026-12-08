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
# Privremeni dobavljači test-ui-a (3 proizvoda) i test-ui-b (1 proizvod s istim EAN-om kao prvi od A)
# čitaju JSON iz privremene mape (šifre CBC-TEST-UI-*, EAN iz GS1 raspona 2xx). Izvršavaju se samo
# njihovi zadaci Action Schedulera, nikad zadaci pravih dobavljača. Privremeni pretplatnik služi za
# provjeru odbijanja bez ovlasti. Na kraju (i pri prekidu) sve privremeno se uklanja, a proizvodi i
# veze pravih dobavljača uspoređuju se prije i poslije.
#
# 7a: cbc_progress, cbc_run (puni uvoz kroz Action Scheduler), pauza i nastavak, brisanje s opcijom
#     "nema na zalihi" (zajednički proizvod prelazi na B) i s opcijom "ostavi kakvi jesu".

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
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;

global $wpdb;

require $args[2] . '/tests/admin-harness.php';

$phase  = $args[0];
$work   = $args[1];
$ids    = array( 'test-ui-a', 'test-ui-b' );
$links  = $wpdb->prefix . 'cbc_links';
$feed   = $wpdb->prefix . 'cbc_feed';
$secret = 'CbcUiSecret-' . substr( md5( $work ), 0, 12 );

$check = static function ( string $label, $expected, $actual ): bool {
	$pass = (string) $expected === (string) $actual;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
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
	$pending = get_option( 'cbc_withdraw', array() );
	foreach ( $ids as $id ) {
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
		$info( 'pravi dobavljači: ' . $real() );

		$supplier(
			'test-ui-a',
			array(
				array( 'sku' => 'CBC-TEST-UI-1', 'ean' => $ean( '200700000001' ), 'name' => 'CBC test UI 1', 'cost' => 10, 'qty' => 5 ),
				array( 'sku' => 'CBC-TEST-UI-2', 'ean' => $ean( '200700000002' ), 'name' => 'CBC test UI 2', 'cost' => 20, 'qty' => 3 ),
				array( 'sku' => 'CBC-TEST-UI-3', 'ean' => $ean( '200700000003' ), 'name' => 'CBC test UI 3', 'cost' => 30, 'qty' => 1 ),
			)
		);
		$supplier( 'test-ui-b', array( array( 'sku' => 'CBC-TEST-UIB-1', 'ean' => $ean( '200700000001' ), 'name' => 'CBC test UI B 1', 'cost' => 12, 'qty' => 7 ) ) );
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
		$check( 'napredak odmah nakon pokretanja', 'running', ( $r['json']['data']['running'] ?? false ) ? 'running' : 'idle' );
		$check( 'drugi klik dok uvoz čeka', 409, cbc_test_call( $run, array( 'supplier' => 'test-ui-a', 'kind' => 'full' ), $admin, true )['status'] );
		$info( sprintf( 'izvršeno zadataka Action Schedulera: %d', $run_ours() ) );
		$p = Supplier_List::progress_view( 'test-ui-a' );
		$check( 'uvoz A završen (napredak)', 'idle', $p['running'] ? 'running' : 'idle' );
		$check( 'rezultat ručnog uvoza A', 'Cijene i zalihe: gotovo. Kreirano 3', substr( $p['result'], 0, 35 ) );
		$check( 'proizvodi A u trgovini', 3, count( array_filter( array( $product( 'CBC-TEST-UI-1' ), $product( 'CBC-TEST-UI-2' ), $product( 'CBC-TEST-UI-3' ) ) ) ) );
		$check( 'cbc_run cijene i zalihe B', 200, cbc_test_call( $run, array( 'supplier' => 'test-ui-b', 'kind' => 'offer' ), $admin, true )['status'] );
		$run_ours();
		$check( 'B se povezao s proizvodom A (isti EAN)', (string) wc_get_product_id_by_sku( 'CBC-TEST-UI-1' ), (string) $wpdb->get_var( "SELECT product_id FROM {$links} WHERE supplier = 'test-ui-b'" ) );
		$check( 'cijena zajedničkog proizvoda (A jeftiniji: 10 × 1,2)', '12', (string) (float) $product( 'CBC-TEST-UI-1' )->get_regular_price() );
		break;

	case 'delete':
		echo "== Brisanje A: proizvode koje nitko drugi ne nudi označi kao nema na zalihi\n";
		$r = cbc_test_call( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-ui-a' ), 'cbc_products' => 'stock' ), $admin, true );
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

	case 'cleanup':
		if ( ! is_readable( "{$work}/snapshot" ) ) {
			break;
		}
		echo "== Uklanjanje privremenih podataka\n";
		$info( sprintf( 'obrisano proizvoda %d', $remove() ) );
		echo "== Pravi dobavljači\n";
		$check( 'proizvodi i veze nepromijenjeni', (string) file_get_contents( "{$work}/snapshot" ), $real() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$check( 'privremeni dobavljači i pretplatnik uklonjeni', 0, count( array_intersect( $ids, array_keys( Profiles::all() ) ) ) + (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-ui-%'" ) + ( get_user_by( 'login', 'cbc-test-korak7' ) ? 1 : 0 ) );
		break;
}
PHP

php_phase() {
	wp --path="$WP_ROOT" eval-file "$PHP_FILE" "$1" "$WORK" "$PLUGIN" "${2:-0}" 2>&1 | tee -a "$OUT"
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

trap - INT TERM
finish
