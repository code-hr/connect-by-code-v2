#!/usr/bin/env bash
# Ručna provjera koraka 6 (raspored, lock, backoff i pauza, logovi, upozorenja).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-6.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-6.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.
#
# Radi sa stvarnim HTTP dohvatom javnog feeda https://fakestoreapi.com/products (20 proizvoda) kao
# privremeni dobavljač test-live-fakestore (šifre CBC-TEST-FS-n). Ako feed na početku nije dostupan,
# ispisuje SKIP s razlogom i izlazi s 0. Na kraju (i pri prekidu) privremeni dobavljač se uklanja
# (proizvodi, veze, staging, log, raspored), pa shop ostaje kakav je bio. Pravi dobavljači se ne diraju:
# njihovi proizvodi i veze uspoređuju se prije i poslije.
#
# Koraci: uključivanje rasporeda → jedan ciklus ponude kroz Action Scheduler → 20 kreiranih proizvoda →
# ponovni ciklus 0 promjena → zauzet lock → 5 neuspjeha (wp cbc run) do pauze → oporavak → čišćenje loga.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
MODE="check"
SUPPLIER="test-live-fakestore"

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

WORK="$(mktemp -d -t cbc-korak6)"
PHP_FILE="$WORK/korak6.php"
OUT="$WORK/out.txt"
STARTED=$(date +%s)
: > "$OUT"

cat > "$PHP_FILE" <<'PHP'
<?php
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

global $wpdb;

require_once CBC_PATH . 'tests/admin-harness.php';
require_once CBC_PATH . 'tests/private-dir.php';
cbc_test_private_dir();

$phase    = $args[0] ?? '';
$snapshot = $args[1] ?? '';
$id       = 'test-live-fakestore';
$url      = 'https://fakestoreapi.com/products';
$links    = $wpdb->prefix . 'cbc_links';
$log      = $wpdb->prefix . 'cbc_log';

$check = static function ( string $label, $expected, $actual ): bool {
	$pass = (string) $expected === (string) $actual;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
$info    = static fn( string $text ) => print( "      {$text}\n" );
$var     = static fn( string $sql ) => $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$profile = static function ( string $feed_url ) use ( $id ): void {
	cbc_test_forget_calls( $id ); // The address changes: its calls are the test's.
	Profiles::save(
		array(
			'id'      => $id,
			'name'    => 'Fake Store API (korak 6)',
			'sources' => array(
				array(
					'id'        => 'feed',
					'role'      => 'catalog',
					'transport' => 'http',
					'url'       => $feed_url,
					'format'    => 'json',
					'fields'    => array(
						'sku'         => array( 'path' => 'id', 'template' => 'CBC-TEST-FS-{value}' ),
						'name'        => 'title',
						'description' => 'description',
						'cost'        => 'price',
					),
				),
			),
		)
	);
};
$real = static function () use ( $wpdb, $links, $id ): string {
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier <> %s ORDER BY id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$own  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$links} WHERE supplier = %s AND owner = 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $own, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$remove = static function () use ( $wpdb, $links, $id ): int {
	$owned = $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND owner = 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	cbc_test_forget_calls( $id );
	Profiles::delete( $id );
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $id ) );
	}

	return count( $owned );
};

switch ( $phase ) {
	case 'start':
		if ( Profiles::get( $id ) || $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = '{$id}'" ) > 0 ) {
			if ( ! $args[2] ) {
				$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
				exit( 1 );
			}
			$info( sprintf( 'reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)', $remove() ) );
		}

		$response = wp_remote_get( $url, array( 'timeout' => 30 ) );
		$items    = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $items ) || ! $items ) {
			echo 'SKIP  feed ' . $url . ' nije dostupan: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) . "\n";
			exit( 3 );
		}

		file_put_contents( $snapshot, $real() . "\n" . count( $items ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$info( sprintf( 'feed dostupan: %d proizvoda; pravi dobavljači: %s', count( $items ), $real() ) );

		echo "== Uključivanje rasporeda\n";
		$profile( $url );
		$rules = Rules::for( Profiles::get( $id ) );
		$rules->set_default( 0.2 );
		$rules->save();
		// The feed has no stock: the test supplier follows the plugin's own product rules (new products
		// created, published), not the shop's global ones (e.g. "skip products out of stock"), which stay as they are.
		ConnectByCode\Support\Settings::save_custom( $id, true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ), array( 'skip_out_of_stock' => '', 'status' => 'publish', 'out_of_stock' => 'unavailable' ) ) );
		Scheduler::save_settings( Profiles::get( $id ), array( 'enabled' => true ) );
		$check( 'zakazan ciklus ponude', 'da', Scheduler::pending( $id, 'offer' ) >= time() - 1 ? 'da' : 'ne' );
		$check( 'zakazan ciklus sadržaja', 'da', Scheduler::pending( $id, 'content' ) >= time() - 1 ? 'da' : 'ne' );
		// Natural schedule (2h1): from the last successful download; without one, soon with a little jitter.
		$check( 'termin ponude od zadnjeg uspješnog dohvata', 'da', abs( Scheduler::pending( $id, 'offer' ) - Scheduler::due( Profiles::get( $id ), 'offer' ) ) <= Scheduler::RECOVERY ? 'da' : 'ne' );

		// The offer cycle becomes due only in the process that runs it next (a web request of the shop
		// would otherwise take it, without this check's filters); the content cycle stays where it is.
		break;

	case 'after-as':
		$expected = (int) explode( "\n", (string) file_get_contents( $snapshot ) )[1]; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$busy     = static fn() => as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'group' => Scheduler::GROUP, 'status' => ActionScheduler_Store::STATUS_RUNNING ), 'ids' );
		// The cycle may have been taken by WP-Cron (a web request) instead of the runner above: wait for it.
		for ( $waited = 0; $waited < 90 && ( $busy() || ( ! Scheduler::state( $id )['offer']['last'] && ! Scheduler::state( $id )['offer']['failures'] ) ); $waited += 2 ) {
			sleep( 2 );
			wp_cache_flush();
		}
		$state = Scheduler::state( $id );
		$done  = as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'args' => array( $id, 'offer' ), 'status' => array( 'complete', 'failed' ), 'orderby' => 'date', 'order' => 'DESC', 'per_page' => 1 ), 'ids' );
		echo "== Ciklus kroz Action Scheduler\n";
		foreach ( $done as $action ) {
			$info( sprintf( 'akcija %d (%s): %s', $action, ActionScheduler::store()->get_status( $action ), implode( '; ', array_map( static fn( $l ) => $l->get_message(), ActionScheduler::logger()->get_logs( $action ) ) ) ) );
		}
		// The content cycle is due soon too (no download yet, a little jitter) and may run meanwhile: only the offer cycle counts here.
		$info( 'cycle_done u logu: ' . implode( '; ', $wpdb->get_col( "SELECT message FROM {$log} WHERE supplier = '{$id}' AND event = 'cycle_done' ORDER BY id" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( 'ciklus ponude gotov (cycle_done u logu)', 1, $var( "SELECT COUNT(*) FROM {$log} WHERE supplier = '{$id}' AND event = 'cycle_done' AND message LIKE 'Ciklus offer %'" ) );
		$check( 'kreirano proizvoda', $expected, $var( "SELECT COUNT(*) FROM {$links} l JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.supplier = '{$id}' AND l.owner = 1 AND p.post_status = 'publish'" ) );
		$fs1 = (int) $var( "SELECT product_id FROM {$links} WHERE supplier = '{$id}' AND sku = 'CBC-TEST-FS-1'" );
		// A web request of the shop (Async Request, WP-Cron) may take the due cycle: it prices with the
		// shop's own tax entry, not this check's filters (tests/shop-neutral.php). Read here, nothing written.
		$web = (bool) array_filter( $done, static fn( $a ) => (bool) array_filter( ActionScheduler::logger()->get_logs( $a ), static fn( $l ) => str_contains( $l->get_message(), 'Async Request' ) || str_contains( $l->get_message(), 'WP Cron' ) ) );
		$tax = 1.0;
		if ( $web ) {
			foreach ( array( 'pre_option_woocommerce_calc_taxes', 'pre_option_woocommerce_prices_include_tax', 'option_cbc_settings', 'woocommerce_find_rates' ) as $hook ) {
				remove_all_filters( $hook );
			}
			wp_cache_flush();
			$tax = 1 + ConnectByCode\Import\Pricing::vat() / 100;
		}
		$info( 'ciklus izvršio ' . ( $web ? 'web zahtjev trgovine (porez trgovine ×' . $tax . ')' : 'proces provjere' ) );
		$check( 'cijena = nabavna × 1,2 (uz porez trgovine ako je ciklus izvršio web zahtjev) (CBC-TEST-FS-1)', 'da', $fs1 > 0 && (float) $var( "SELECT cost FROM {$links} WHERE supplier = '{$id}' AND sku = 'CBC-TEST-FS-1'" ) > 0 && abs( (float) get_post_meta( $fs1, '_regular_price', true ) - round( (float) $var( "SELECT cost FROM {$links} WHERE supplier = '{$id}' AND sku = 'CBC-TEST-FS-1'" ) * 1.2 * $tax, 2 ) ) < 0.011 ? 'da' : 'ne' );
		$check( 'zadnji ciklus ponude zapisan', 'da', $state['offer']['last'] > time() - 600 ? 'da' : 'ne' );
		$check( 'sljedeći ciklus ponude zakazan (oko 1 h)', 'da', Scheduler::pending( $id, 'offer' ) > time() + 60 ? 'da' : 'ne' );
		$check( 'lock otpušten', 0, Lock::until( $id ) );

		echo "== Ponovni ciklus\n";
		$r = Cycle::step( $id, 'offer', Budget::unlimited(), true );
		$check( 'ponovni ciklus ponude: status', 'done', $r['status'] );
		$check( 'ponovni ciklus ponude: promjena', 0, array_sum( $r['counts'] ) );
		$r = Cycle::step( $id, 'content', Budget::unlimited(), true );
		$check( 'ciklus sadržaja: promjena', 0, $r['status'] === 'done' ? array_sum( $r['counts'] ) : $r['status'] );

		echo "== Zauzet lock\n";
		$lock = new Lock( $id );
		$lock->acquire();
		$r = Cycle::step( $id, 'offer', Budget::unlimited(), true );
		$lock->release();
		$check( 'ciklus dok drugi zadatak drži lock', 'busy', $r['status'] );
		$check( 'zapis lock_busy u logu', 1, $var( "SELECT COUNT(*) FROM {$log} WHERE supplier = '{$id}' AND event = 'lock_busy'" ) );

		// From here on the feed fails: a path the server answers with 404.
		$profile( 'https://fakestoreapi.com/cbc-korak6-nepostoji' );
		break;

	case 'paused':
		$state = Scheduler::state( $id )['offer'];
		$delay = $wpdb->get_col( "SELECT message FROM {$log} WHERE supplier = '{$id}' AND event = 'cycle_failed' ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$delay = array_map( static fn( $m ) => preg_match( '/za (\d+) s/', $m, $x ) ? $x[1] : '?', $delay );
		echo "== Pauza\n";
		$check( 'uzastopnih grešaka', 5, $state['failures'] );
		// Backoff with a little jitter (up to 60 s), so shops do not call again together (2h1).
		$check( 'backoff (s) nakon 1.–4. greške (+ jitter do 60 s)', '300,600,1200,2400', implode( ',', array_map( static fn( $d, $base ) => is_numeric( $d ) && $d >= $base && $d <= $base + 60 ? $base : $d, $delay, array( 300, 600, 1200, 2400 ) ) ) );
		$check( 'ciklus pauziran', 'da', $state['paused'] ? 'da' : 'ne' );
		$check( 'nema zakazanog ciklusa ponude', 0, Scheduler::pending( $id, 'offer' ) );
		$check( 'upozorenje paused', 'da', isset( Alerts::all()[ $id ]['paused'] ) ? 'da' : 'ne' );
		$check( 'zakazani ciklus se preskače', 'skipped', Cycle::step( $id, 'offer', Budget::unlimited() )['status'] );
		$check( 'proizvodi ostaju u shopu', (int) explode( "\n", (string) file_get_contents( $snapshot ) )[1], $var( "SELECT COUNT(*) FROM {$links} l JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.supplier = '{$id}' AND p.post_status = 'publish'" ) );

		$profile( $url );
		break;

	case 'recovered':
		$state = Scheduler::state( $id )['offer'];
		echo "== Oporavak\n";
		$check( 'greške nakon uspješnog wp cbc run', 0, $state['failures'] );
		$check( 'pauza skinuta', 'ne', $state['paused'] ? 'da' : 'ne' );
		$check( 'upozorenja paused i blocked', 'nema', isset( Alerts::all()[ $id ]['paused'] ) || isset( Alerts::all()[ $id ]['blocked'] ) ? 'postoji' : 'nema' );
		$check( 'ciklus ponude ponovno zakazan', 'da', Scheduler::pending( $id, 'offer' ) > time() ? 'da' : 'ne' );

		echo "== Čišćenje loga\n";
		for ( $i = 0; $i < 30; $i++ ) {
			$wpdb->insert( $log, array( 'supplier' => $id, 'level' => 'info', 'event' => 'korak6_old', 'message' => 'star zapis', 'created' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) );
		}
		$before = (int) $var( "SELECT COUNT(*) FROM {$log} WHERE supplier = '{$id}'" );
		$pruned = Log::prune( 30, 5000, $id );
		$check( 'obrisano zapisa starijih od 30 dana', 30, $pruned );
		$check( 'noviji zapisi ostaju (+ log_pruned)', $before - 30 + 1, $var( "SELECT COUNT(*) FROM {$log} WHERE supplier = '{$id}'" ) );
		break;

	case 'cleanup':
		// Action Scheduler history of the temporary supplier goes too.
		foreach ( Scheduler::KINDS as $kind ) {
			foreach ( as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'args' => array( $id, $kind ), 'status' => '', 'per_page' => -1 ), 'ids' ) as $action ) {
				ActionScheduler::store()->delete_action( $action );
			}
		}
		// Only what this run created: without a snapshot the run stopped before creating anything.
		if ( ! is_readable( $snapshot ) ) {
			break;
		}
		if ( Profiles::get( $id ) || $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = '{$id}'" ) > 0 ) {
			echo "== Uklanjanje privremenog dobavljača\n";
			$info( sprintf( 'obrisano proizvoda %d', $remove() ) );
		}
		echo "== Pravi dobavljači\n";
		$check( 'proizvodi i veze nepromijenjeni', explode( "\n", (string) file_get_contents( $snapshot ) )[0], $real() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$check( 'privremeni dobavljač uklonjen', 0, $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = '{$id}'" ) + ( Profiles::get( $id ) ? 1 : 0 ) + Scheduler::pending( $id, 'offer' ) + Scheduler::pending( $id, 'content' ) );
		break;
}
PHP

php_phase() {
	wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$PHP_FILE" "$@" 2>&1 | tee -a "$OUT"
	return "${PIPESTATUS[0]}"
}

result() {
	printf "%-5s %s: očekivano %s, dobiveno %s\n" "$([ "$2" = "$3" ] && echo OK || echo FAIL)" "$1" "$2" "$3" | tee -a "$OUT"
}

finish() {
	php_phase cleanup "$WORK/snapshot"
	local ok fail
	ok=$(grep -c '^OK ' "$OUT")
	fail=$(grep -c '^FAIL' "$OUT")
	printf "\n%s: %d OK, %d FAIL (%d s)\n" "$([ "$fail" -eq 0 ] && echo 'SVE OK' || echo 'NEUSPJEŠNO')" "$ok" "$fail" "$(( $(date +%s) - STARTED ))"
	rm -rf "$WORK"
	[ "$fail" -eq 0 ]
}

# Whatever happens, the temporary supplier is removed and the real ones compared.
trap 'php_phase cleanup "$WORK/snapshot" >/dev/null 2>&1; rm -rf "$WORK"' INT TERM

php_phase start "$WORK/snapshot" "$([ "$MODE" = reset ] && echo 1 || echo 0)"
case $? in
	0) ;;
	3) rm -rf "$WORK"; exit 0 ;;   # SKIP: feed unavailable
	*) finish; exit 1 ;;
esac

# Only the temporary supplier's due cycle runs here: a real supplier's cycle due at this moment is left to its own schedule.
# WP-CLI 2.12 rejects a positional argument after wp eval, so the supplier id is part of the code.
wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval "ConnectByCode\\Schedule\\Scheduler::at( '${SUPPLIER}', 'offer', time() - 1 ); foreach ( as_get_scheduled_actions( array( 'hook' => 'cbc_cycle', 'args' => array( '${SUPPLIER}', 'offer' ), 'status' => ActionScheduler_Store::STATUS_PENDING, 'date' => gmdate( 'Y-m-d H:i:s' ), 'date_compare' => '<=' ), 'ids' ) as \$action ) { ActionScheduler::runner()->process_action( \$action, 'WP CLI' ); }" >/dev/null 2>&1
php_phase after-as "$WORK/snapshot"

for n in 1 2 3 4 5; do
	wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" cbc run "$SUPPLIER" >/dev/null 2>&1
	result "wp cbc run s neispravnim feedom ($n.) izlazni kod" 1 $?
done
php_phase paused "$WORK/snapshot"

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" cbc run "$SUPPLIER" >/dev/null 2>&1
result "wp cbc run s ispravnim feedom izlazni kod" 0 $?
php_phase recovered "$WORK/snapshot"

trap - INT TERM
finish
