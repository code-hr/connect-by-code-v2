#!/usr/bin/env bash
# Ručna provjera koraka 8.8.2b (završna zaštita paralelne obrade), dobavljač test-k882b (HTTP izvori
# koje glumi filtar pre_http_request u svakom procesu; nijedan zahtjev ne izlazi iz trgovine):
#
# 1. Istek zaključavanja dok prethodni proces još radi: drugi proces ne može preuzeti zaključavanje.
# 2. Proces A provjeri vlasništvo, stane neposredno prije upisa, sesija baze mu se prekine, B preuzme
#    zaključavanje, A nastavi bez nove provjere: nijedan zaštićeni upis (staging, proizvod kroz
#    WooCommerce CRUD, ponude, stanje), ni uz automatsko ponovno spajanje wpdb-a ni uz novu vezu.
#    Hosting bez GET_LOCK i trajna veza: obrada se ne pokreće, uz jasnu obavijest; ostatak brave na
#    ponovno korištenoj vezi se oslobađa.
# 3. WP-CLI i ciklus: wp cbc fetch / apply / run dok drugi zadatak drži zaključavanje i dok traje
#    čitanje ciklusa između zadataka: jasna poruka, ništa se ne mijenja.
# 4. Lokalna obrada i redovni ciklus: lokalna obrada čeka zaključavanje; ciklus čeka čitanje lokalne obrade.
# 5. SIGKILL usred razrješavanja veza: oznaka nedovršene obrade u bazi, oporavak u novom procesu,
#    bez primjene nepotpunih podataka, bez mrežnog dohvata, prethodni podaci sačuvani.
# 6. SIGKILL usred ponovnog izračuna zalihe: isto.
#
# Proizvodi su izolirani (SKU CBC-TEST-K882B-*); testni dobavljač ima vlastita pravila proizvoda.
# Na kraju se sve uklanja; zapisi ograničenja poziva stvarnih izvora se ne pišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2b.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2b.sh --reset    # ukloni ostatke, pa provjera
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

WORK="$(mktemp -d -t cbc-korak882b)"
STARTED=$(date +%s)
OUT="$WORK/out.txt"
: > "$OUT"
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k.php" <<'PHP'
<?php
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Lock_Lost;
use ConnectByCode\Schedule\Restock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $phase, $work, $reset ] = array_pad( $args, 3, '' );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info  = static fn( string $text ) => printf( "      %s\n", $text );
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$b     = 'test-k882b';
$feed  = $wpdb->prefix . 'cbc_feed';
$put   = static fn( string $name, string $text ) => file_put_contents( "{$work}/{$name}", $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
$get   = static fn( string $name ) => is_file( "{$work}/{$name}" ) ? trim( (string) file_get_contents( "{$work}/{$name}" ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$ours  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K882B-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys  = static fn() => Profiles::get( $b ) ? array_map( static fn( $x ) => Recent::key( $x, Profiles::get( $b ) ), Profiles::get( $b )->sources ) : array();
$stage = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT supplier, sku, data, content_hash, offer_hash, content_applied, offer_applied, run FROM {$feed} WHERE supplier = %s OR supplier LIKE %s ORDER BY supplier, sku", $b, '#' . $wpdb->esc_like( $b ) . '%' ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$state = static fn() => md5( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_state_' . $b ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$prod  = static function ( int $i ) {
	$id = (int) wc_get_product_id_by_sku( "CBC-TEST-K882B-{$i}" );
	clean_post_cache( $id );
	wc_delete_product_transients( $id );

	return $id ? wc_get_product( $id ) : null;
};
$text  = static fn( int $i ) => $prod( $i ) ? $prod( $i )->get_short_description() : '-';
$rows  = static fn( string $like ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s AND data LIKE %s", $b, '%' . $wpdb->esc_like( $like ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$expire = static function () use ( $wpdb, $b ): void {
	// The lock of the test supplier only, as if its time ran out (its holder is gone).
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CONCAT( %d, ':', SUBSTRING_INDEX( option_value, ':', -1 ) ) WHERE option_name = %s", time() - 5, 'cbc_lock_' . $b ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
$wait = static function ( string $name, int $seconds ) use ( $work ): bool {
	for ( $t = 0; $t < 10 * $seconds; ++$t ) {
		if ( is_file( "{$work}/{$name}" ) ) {
			return true;
		}
		usleep( 100000 );
	}

	return false;
};
$cycle = static function ( string $kind, bool $manual = true ) use ( $b ): array {
	do {
		$r = Cycle::step( $b, $kind, Budget::unlimited(), $manual );
	} while ( 'continue' === $r['status'] );

	return $r;
};
$restock = static function ( ?array $job ): void {
	// Only the test supplier's entry of the shared option; the others stay as they are.
	wp_cache_delete( 'cbc_restock', 'options' );
	$all = (array) get_option( 'cbc_restock', array() );
	if ( null === $job ) {
		unset( $all['test-k882b'] );
	} else {
		$all['test-k882b'] = $job;
	}
	update_option( 'cbc_restock', $all, false );
};
$clean = static function () use ( $wpdb, $keys, $b, $restock ): int {
	$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K882B-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $ids as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $keys() as $key ) {
		wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
	}
	foreach ( array( Scheduler::HOOK, Scheduler::LOCAL, Restock::HOOK ) as $hook ) {
		foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'group' => Scheduler::GROUP, 'status' => array( 'pending', 'in-progress' ), 'per_page' => 50 ), 'ids' ) as $action ) {
			if ( ( ActionScheduler::store()->fetch_action( (string) $action )->get_args()[0] ?? '' ) === $b ) {
				ActionScheduler::store()->cancel_action( (string) $action );
			}
		}
	}
	if ( Profiles::get( $b ) ) {
		Profiles::delete( $b );
	}
	while ( Staging::forget( $b, 5000 ) ) {
		continue;
	}
	foreach ( array( 'cbc_links', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $b ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$restock( null );
	Rules::delete( $b );
	Alerts::forget( $b );
	Scheduler::forget( $b );
	Lock::forget( $b );
	delete_option( 'cbc_state_' . $b );

	return count( $ids );
};
$real = static fn() => array_map(
	static fn( $part ) => md5( (string) wp_json_encode( $part ) ),
	array(
		'veze'     => $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		'profili'  => array_filter( (array) get_option( 'cbc_profiles' ), static fn( $k ) => ! str_starts_with( (string) $k, 'test-' ), ARRAY_FILTER_USE_KEY ),
		'postavke' => get_option( Settings::OPTION ),
		'zaliha'   => array_filter( (array) get_option( 'cbc_restock', array() ), static fn( $k ) => ! str_starts_with( (string) $k, 'test-' ), ARRAY_FILTER_USE_KEY ),
	)
);
$plans = static function () use ( $wpdb ): array {
	$out = array();
	foreach ( array_keys( (array) get_option( 'cbc_profiles' ) ) as $id ) {
		if ( ! str_starts_with( (string) $id, 'test-' ) ) {
			$out[ $id ] = md5( (string) wp_json_encode( array( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_cycle_' . $id ) ), array_map( static fn( $k ) => Scheduler::pending( (string) $id, $k ), Scheduler::KINDS ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
	return $out;
};

// No request leaves the shop: k882b.example.com answers from the files in the work folder.
$calls = 0;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, $work ) {
		if ( 'k882b.example.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K882b: bez HTTP zahtjeva' );
		}
		++$calls;
		if ( ! empty( $args['filename'] ) ) {
			copy( $work . '/' . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) . '.xml', $args['filename'] );
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
require_once CBC_PATH . 'tests/recent-guard.php';

$xml = static fn( string $item, array $rows ) => '<?xml version="1.0" encoding="UTF-8"?><list>' . implode( '', array_map( static fn( $r ) => '<' . $item . ' ' . implode( ' ', array_map( static fn( $k, $v ) => sprintf( '%s="%s"', $k, esc_attr( (string) $v ) ), array_keys( $r ), $r ) ) . '/>', $rows ) ) . '</list>';
$priced = array( 1, 2, 600, 1100, 1200 );

switch ( $phase ) {
	case 'start':
		if ( Profiles::get( $b ) || $ours() ) {
			if ( '1' !== $reset ) {
				$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
				exit( 1 );
			}
			$info( sprintf( 'reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)', $clean() ) );
		}
		$log = (string) ini_get( 'error_log' );
		$put( 'before.json', (string) wp_json_encode( array( 'real' => $real(), 'plans' => $plans(), 'at' => time() - 1, 'log' => $log, 'size' => $log && is_file( $log ) ? filesize( $log ) : 0 ) ) );
		cbc_test_recent_start( "{$work}/recent.backup" );

		$range = range( 1, 1200 );
		$put( 'catalog.xml', $xml( 'p', array_map( static fn( $i ) => array( 'key' => "CBC-TEST-K882B-{$i}", 'name' => "CBC test K882b {$i}", 'tid' => "T{$i}" ), $range ) ) );
		$put( 'text.xml', $xml( 't', array_map( static fn( $i ) => array( 'id' => "T{$i}", 'body' => "Tekst A {$i}" ), $range ) ) );
		$put( 'prices.xml', $xml( 'p', array_map( static fn( $i ) => array( 'key' => "CBC-TEST-K882B-{$i}", 'cost' => '10.00', 'qty' => '5' ), $priced ) ) );
		$src = static fn( string $sid, string $item, array $fields, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'prices' === $sid ? 'price_stock' : 'catalog', 'transport' => 'http', 'url' => "https://k882b.example.com/{$sid}", 'format' => 'xml', 'record' => "/list/{$item}", 'min_interval' => 0, 'fields' => $fields ), $more );
		Profiles::save(
			array(
				'id'      => $b,
				'name'    => 'CBC test K882b paralelna obrada',
				'sources' => array(
					$src( 'catalog', 'p', array( 'sku' => '@key', 'name' => '@name' ) ),
					$src( 'text', 't', array( 'sku' => '@id', 'short_description' => '@body' ), array( 'link' => array( 'source' => 'catalog', 'to' => '@tid' ) ) ),
					$src( 'prices', 'p', array( 'sku' => '@key', 'cost' => '@cost', 'stock' => '@qty' ) ),
				),
			)
		);
		Settings::save_custom( $b, true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), array( 'skip_out_of_stock' => '', 'status' => 'publish' ) ) );
		$rules = Rules::for( Profiles::get( $b ) );
		$rules->set_default( 0.2 );
		$rules->save();
		$r1 = $cycle( 'content' );
		$r2 = $cycle( 'offer' );
		$r3 = $cycle( 'content' );
		$check( 'polazno: 5 proizvoda, tekst iz povezanog izvora, zaliha 5', 'done/done/done/5/Tekst A 1/5', $r1['status'] . '/' . $r2['status'] . '/' . $r3['status'] . '/' . $ours() . '/' . $text( 1 ) . '/' . ( $prod( 600 ) ? $prod( 600 )->get_stock_quantity() : '-' ) );
		break;

	// 1. A holder that stops renewing past its expiry, but still lives.
	case 'hold-alive':
		$lock = new Lock( $b, 3 );
		$put( 'alive.ready', $lock->acquire() ? '1' : '0' );
		sleep( 7 );
		$put( 'alive.after', $lock->beat( true ) ? 'own' : 'lost' );
		$lock->release();
		$put( 'alive.done', '1' );
		break;

	case 'try-alive':
		$wait( 'alive.ready', 20 );
		sleep( 5 );
		echo "== 1. Istek zaključavanja dok prethodni proces još radi\n";
		$other = new Lock( $b );
		$check( 'redak zaključavanja istekao, a drugi proces ga ne može preuzeti (vlasnik živ)', '1/expired/ne', $get( 'alive.ready' ) . '/' . Lock::state( $b ) . '/' . $yn( $other->acquire() ) );
		$was = $stage();
		$r   = Cycle::step( $b, 'offer', Budget::unlimited(), true );
		$check( 'ciklus u tom trenutku: zauzeto, staging netaknut', 'busy/da', $r['status'] . '/' . $yn( $stage() === $was ) );
		$wait( 'alive.done', 20 );
		$check( 'prethodni vlasnik nastavlja kao vlasnik i otpušta', 'own/free', $get( 'alive.after' ) . '/' . Lock::state( $b ) );
		break;

	// 2. Process A checks it owns the lock, stops right before its writes, its database session ends,
	//    B takes the lock over, A goes on and writes without checking again ('dead': wpdb's own
	//    reconnect and repeat; 'new': a new connection is opened, as wpdb's repeat would).
	case 'race-a':
		[ , , , $v ] = array_pad( $args, 4, '' );
		set_time_limit( 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a hung test process ends on its own.
		$lock = new Lock( $b, 3 );
		$lock->acquire();
		$item = $prod( 1 );
		Lock::check( true );
		$done = static fn( string $what ) => file_put_contents( "{$work}/race-{$v}.after", ( is_file( "{$work}/race-{$v}.after" ) ? '/' : '' ) . $what, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$put( "race-{$v}.conn", (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
		$put( "race-{$v}.retries", (string) $wpdb->reconnect_retries );
		$put( "race-{$v}.checked", '1' );
		$wait( "race-{$v}.taken", 30 );
		if ( 'new' === $v ) {
			$wpdb->db_connect( false );
			$done( 'nova veza' );
		}
		// Each protected write without a check of its own; a write that runs is reported as written.
		$try = static function ( string $what, callable $write ) use ( $done ): void {
			try {
				$done( $what . ( $write() ? ' upisan' : ' nije upisan' ) );
			} catch ( Lock_Lost $e ) {
				$done( $what . ' odbijen' );
			}
		};
		$try( 'staging', static fn() => $wpdb->query( $wpdb->prepare( "UPDATE {$feed} SET data = %s WHERE supplier = %s AND sku = %s", '{"name":"Ukradeno"}', $b, 'CBC-TEST-K882B-1' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$try( 'proizvod', static fn() => $item->set_name( 'Ukradeno' ) || $item->save() );
		$try( 'ponude', static fn() => $wpdb->update( $wpdb->prefix . 'cbc_links', array( 'cost' => 1 ), array( 'supplier' => $b ) ) );
		$try( 'stanje', static fn() => Profiles::save_state( $b, Profiles::state( $b ) + array( 'k882b_stolen' => 1 ) ) || true );
		// As every job does in its finally: the lost lock goes and wpdb works as before (B's row stays).
		$lock->release();
		$done( 'otpušteno: ' . Lock::state( $b ) );
		break;

	case 'race-b':
		[ , , , $v ] = array_pad( $args, 4, '' );
		$wait( "race-{$v}.checked", 30 );
		echo 'new' === $v ? "== 2b. Isto, a proces A dobiva novu vezu s bazom (kao kad bi wpdb ponovio naredbu)\n" : "== 2a. Proces A provjeri vlasništvo, stane prije upisa, sesija mu se prekine, B preuzme, A nastavi\n";
		$links  = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}cbc_links WHERE supplier = %s ORDER BY id", $b ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$title  = static fn() => (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d", (int) wc_get_product_id_by_sku( 'CBC-TEST-K882B-1' ) ) );
		$was    = array( $stage(), $state(), $links(), $title() );
		$wpdb->query( 'KILL ' . (int) $get( "race-{$v}.conn" ) );
		sleep( 4 );
		$new = new Lock( $b );
		$got = $new->acquire();
		$check( 'A je provjerio vlasništvo; dok drži zaključavanje wpdb ne uspostavlja novu vezu', '1/0', $get( "race-{$v}.checked" ) . '/' . $get( "race-{$v}.retries" ) );
		$check( 'sesija A prekinuta, redak istekao: B preuzima zaključavanje', 'da/da', $yn( $got ) . '/' . $yn( $new->expired ) );
		$put( "race-{$v}.taken", '1' );
		$wait( "race-{$v}.after", 30 );
		$info( 'proces A: ' . $get( "race-{$v}.after" ) );
		// 'dead': the first statement fails on the ended session and wpdb does not reconnect (the process ends there).
		$check( 'A nastavlja bez nove provjere: nijedan zaštićeni upis', 'new' === $v ? 'nova veza/staging odbijen/proizvod odbijen/ponude odbijen/stanje odbijen/otpušteno: held' : 'nijedan', 'new' === $v ? $get( "race-{$v}.after" ) : ( preg_match( '/ upisan/', $get( "race-{$v}.after" ) ) ? $get( "race-{$v}.after" ) : 'nijedan' ) );
		$check( 'staging, stanje dobavljača, ponude i proizvod nepromijenjeni', 'da/da/da/da', implode( '/', array_map( static fn( $x, $y ) => $x === $y ? 'da' : 'ne', $was, array( $stage(), $state(), $links(), $title() ) ) ) );
		$check( 'zaključavanje je i dalje B-ovo', 'da/' . $title(), $yn( $new->beat( true ) ) . '/' . $title() );
		$new->release();
		$check( 'nakon otpuštanja: zaključavanje slobodno, wpdb opet ponovno spaja', 'free/5', Lock::state( $b ) . '/' . $wpdb->reconnect_retries );
		break;

	// Hosting without what the lock needs: nothing is processed, with a clear reason.
	case 'no-get-lock':
		echo "== 2c. Hosting bez GET_LOCK, trajna veza, ostatak brave na ponovno korištenoj vezi\n";
		add_filter( 'query', static fn( $q ) => str_replace( 'GET_LOCK(', 'GET_LOCK_CBC_TEST(', (string) $q ), 1 );
		$why = Lock::unsupported();
		$was = $stage();
		$r   = Cycle::step( $b, 'offer', Budget::unlimited(), true );
		$check( 'bez GET_LOCK: ciklus se ne izvršava, jasna obavijest (upozorenje dobavljača), staging netaknut, zaključavanje se ne uzima', 'da/skipped/da/da/ne', $yn( str_contains( $why, 'GET_LOCK' ) ) . '/' . $r['status'] . '/' . $yn( $why === ( Alerts::all()[ $b ]['hosting']['message'] ?? '' ) ) . '/' . $yn( $stage() === $was ) . '/' . $yn( ( new Lock( $b ) )->acquire() ) );
		Alerts::clear( $b, 'hosting' );
		break;

	case 'persistent':
		$wpdb->dbhost = 'p:' . $wpdb->dbhost; // As a persistent connection is named (this process only; WordPress itself does not open one).
		$check( 'trajna veza s bazom: obrada se ne pokreće, jasna obavijest', 'da/ne', $yn( str_contains( Lock::unsupported(), 'trajna veza' ) ) . '/' . $yn( ( new Lock( $b ) )->acquire() ) );
		break;

	case 'leftover':
		// A reused (persistent) connection still holding the session lock of an earlier request.
		$named = 'cbc_' . md5( DB_NAME . '|' . $wpdb->options . '|' . $b );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $named ) );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $named ) );
		$lock = new Lock( $b );
		$got  = $lock->acquire();
		$lock->release();
		$check( 'ostatak brave na istoj vezi (bez zadatka koji je drži) se oslobađa: zaključavanje uspijeva, nakon otpuštanja slobodno', 'da/da/free', $yn( $got ) . '/' . $yn( null === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK( %s )', $named ) ) ) . '/' . Lock::state( $b ) );
		break;

	// 3. WP-CLI while another job holds the lock, and while a cycle's read goes on between its tasks.
	case 'hold-busy':
		$lock = new Lock( $b );
		$lock->acquire();
		$put( 'busy.ready', '1' );
		$wait( 'busy.release', 60 );
		$lock->release();
		break;

	case 'cli':
		[ , , , $cmd ] = array_pad( $args, 4, '' );
		$put( "cli-{$cmd}.state", $stage() );
		register_shutdown_function( static fn() => file_put_contents( "{$work}/cli-{$cmd}.calls", (string) $calls ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		WP_CLI::run_command( array( 'cbc', $cmd, $b ), 'run' === $cmd ? array( 'kind' => 'offer' ) : array() );
		break;

	case 'cli-check':
		[ , , , $when ] = array_pad( $args, 4, '' );
		foreach ( array( 'fetch', 'apply', 'run' ) as $cmd ) {
			$said = $get( "cli-{$cmd}.out" );
			$why  = 'lock' === $when ? 'zauzet drugim zadatkom' : 'se upravo obrađuje';
			$check( "wp cbc {$cmd}: jasna poruka, izlaz 0, staging netaknut, bez poziva", 'da/0/da/0', $yn( str_contains( $said, $why ) ) . '/' . $get( "cli-{$cmd}.code" ) . '/' . $yn( $get( "cli-{$cmd}.state" ) === $stage() ) . '/' . $get( "cli-{$cmd}.calls" ) );
		}
		break;

	case 'cycle-reading':
		echo "== 3b. WP-CLI dok traje čitanje ciklusa (između njegovih zadataka)\n";
		$put( 'catalog.xml', str_replace( 'CBC test K882b ', 'CBC test K882b novi ', $get( 'catalog.xml' ) ) );
		$r = Cycle::step( $b, 'content', new Budget( 0.001 ), true );
		$check( 'ciklus sadržaja stao usred čitanja kataloga (nastavak, oznaka upisa)', 'continue/da', $r['status'] . '/' . $yn( (int) ( Profiles::state( $b )['sources']['catalog']['writing'] ?? 0 ) > 0 ) );
		break;

	case 'cycle-finish':
		$r = $cycle( 'content' );
		$check( 'ciklus sadržaja nakon toga normalno završava (novi nazivi)', 'done/CBC test K882b novi 1', $r['status'] . '/' . ( $prod( 1 ) ? $prod( 1 )->get_name() : '-' ) );
		break;

	// 4. The local pass and a regular cycle.
	case 'local':
		echo "== 4. Lokalna obrada i redovni ciklus\n";
		$wait( 'busy.ready', 20 );
		$was = $stage();
		Cycle::local( $b );
		$queued = as_get_scheduled_actions( array( 'hook' => Scheduler::LOCAL, 'args' => array( $b ), 'status' => 'pending', 'per_page' => 5 ), 'ids' );
		$check( 'lokalna obrada dok drugi zadatak drži zaključavanje: čeka (ponovno u redu za minutu), staging netaknut', '1/da', count( $queued ) . '/' . $yn( $stage() === $was ) );
		foreach ( $queued as $id ) {
			ActionScheduler::store()->cancel_action( (string) $id );
		}
		$put( 'busy.release', '1' );
		sleep( 1 );
		// A local pass that stopped in the middle of its read (mapping changed: the catalog is read again from its local copy).
		$profile = Profiles::all()[ $b ];
		$profile['sources'][0]['fields']['ean'] = '@nema';
		Profiles::save( $profile );
		foreach ( as_get_scheduled_actions( array( 'hook' => Scheduler::LOCAL, 'args' => array( $b ), 'status' => 'pending', 'per_page' => 5 ), 'ids' ) as $id ) {
			ActionScheduler::store()->cancel_action( (string) $id );
		}
		$lock   = new Lock( $b );
		$budget = new Budget( 0.001 );
		$lock->acquire();
		$budget->lock = $lock;
		$part         = ( new Fetcher() )->run( Profiles::get( $b ), '', false, array(), $budget, true );
		$lock->release();
		$local = as_schedule_single_action( time() + DAY_IN_SECONDS, Scheduler::LOCAL, array( $b ), Scheduler::GROUP );
		$was   = $stage();
		$r     = Cycle::step( $b, 'offer', Budget::unlimited(), true );
		$check( 'redovni ciklus dok lokalna obrada čita (nastavak, zadatak u redu): čeka, staging netaknut', 'partial/busy/da', ( end( $part )['status'] ?? '-' ) . '/' . $r['status'] . '/' . $yn( $stage() === $was ) );
		ActionScheduler::store()->cancel_action( (string) $local );
		$before = $calls;
		Cycle::local( $b );
		$check( 'lokalna obrada dovršava svoje čitanje iz lokalne kopije (bez poziva), bez oznake upisa', '0/0/0', ( $calls - $before ) . '/' . (int) ( Profiles::state( $b )['sources']['catalog']['writing'] ?? 0 ) . '/' . count( Fetcher::stale( Profiles::get( $b ) ) ) );
		foreach ( as_get_scheduled_actions( array( 'hook' => Scheduler::LOCAL, 'args' => array( $b ), 'status' => 'pending', 'per_page' => 5 ), 'ids' ) as $id ) {
			ActionScheduler::store()->cancel_action( (string) $id );
		}
		break;

	// 5. SIGKILL while the linked sources' values are resolved.
	case 'resolve-kill':
		$put( 'text.xml', str_replace( 'Tekst A ', 'Tekst B ', $get( 'text.xml' ) ) );
		$put( 'resolve.base', (string) $rows( 'CBC test K882b novi' ) );
		$n = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$n, $feed ) {
				if ( str_starts_with( $sql, "UPDATE {$feed} SET data = CASE id" ) && str_contains( $sql, 'END, content_hash = CASE id' ) && 2 === ++$n ) {
					echo "      proces prekinut (SIGKILL) usred razrješavanja veza\n";
					posix_kill( getmypid(), SIGKILL );
				}
				return $sql;
			}
		);
		Cycle::step( $b, 'content', Budget::unlimited(), true );
		echo "      FAIL: proces nije prekinut\n";
		break;

	case 'after-resolve':
		echo "== 5. Nakon SIGKILL-a usred razrješavanja veza (novi proces)\n";
		$check( 'oznaka nedovršenog razrješavanja u bazi; razriješen samo dio redova (500 od 1200)', 'da/500', $yn( isset( Profiles::state( $b )['resolve'] ) ) . '/' . $rows( 'Tekst B' ) );
		$check( 'proizvodi zadržavaju prethodne valjane vrijednosti', 'Tekst A 1', $text( 1 ) );
		$expire();
		$calls = 0;
		$r     = Cycle::step( $b, 'content', new Budget( 0.001 ), true );
		$check( 'sljedeći zadatak s malim budžetom: razrješavanje nije gotovo, ništa se ne primjenjuje', 'continue/Tekst A 1/Tekst A 1200', $r['status'] . '/' . $text( 1 ) . '/' . $text( 1200 ) );
		$r = $cycle( 'content' );
		$check( 'oporavak dovršava razrješavanje iz lokalnih podataka, zatim primjenjuje (bez oznake)', 'done/Tekst B 1/Tekst B 1200/1200/ne', $r['status'] . '/' . $text( 1 ) . '/' . $text( 1200 ) . '/' . $rows( 'Tekst B' ) . '/' . $yn( isset( Profiles::state( $b )['resolve'] ) ) );
		$check( 'bez mrežnog dohvata; podaci kataloga sačuvani', '0/' . $get( 'resolve.base' ), $calls . '/' . $rows( 'CBC test K882b novi' ) );
		break;

	// 6. SIGKILL while new stock rules are applied to the staged rows.
	case 'restock-kill':
		$profile = Profiles::all()[ $b ];
		$profile['sources'][2]['fields']['stock'] = array( 'path' => '@qty', 'mode' => 'quantity', 'rules' => array( array( 'op' => '<', 'value' => '10', 'status' => 'outofstock' ) ) );
		Profiles::save( $profile );
		foreach ( as_get_scheduled_actions( array( 'hook' => Scheduler::LOCAL, 'args' => array( $b ), 'status' => 'pending', 'per_page' => 5 ), 'ids' ) as $id ) {
			ActionScheduler::store()->cancel_action( (string) $id );
		}
		// As the admin does for rules on the same key: the rows are recalculated from their kept values (no re-read).
		$st                                   = Profiles::state( $b );
		$st['sources']['prices']['mapping']   = Fetcher::mapping( Profiles::get( $b )->sources[2] );
		Profiles::save_state( $b, $st );
		$restock( array( 'cursor' => 0, 'changed' => 0, 'old' => 0 ) );
		$n = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$n, $feed ) {
				if ( str_starts_with( $sql, "UPDATE {$feed} SET data = CASE id" ) && str_contains( $sql, 'ELSE data END' ) && 2 === ++$n ) {
					echo "      proces prekinut (SIGKILL) usred ponovnog izračuna zalihe\n";
					posix_kill( getmypid(), SIGKILL );
				}
				return $sql;
			}
		);
		Restock::handle( $b );
		echo "      FAIL: proces nije prekinut\n";
		break;

	case 'after-restock':
		echo "== 6. Nakon SIGKILL-a usred ponovnog izračuna zalihe (novi proces)\n";
		wp_cache_delete( 'cbc_restock', 'options' );
		$check( 'oznaka nedovršenog izračuna u bazi; proizvodi zadržavaju prethodnu zalihu', 'da/5/5', $yn( isset( get_option( 'cbc_restock', array() )[ $b ] ) ) . '/' . $prod( 1 )->get_stock_quantity() . '/' . $prod( 1200 )->get_stock_quantity() );
		$expire();
		$lock   = new Lock( $b );
		$budget = new Budget( 0.001 );
		$lock->acquire();
		$budget->lock = $lock;
		$ready        = Cycle::ready( Profiles::get( $b ), $budget );
		$lock->release();
		$check( 'prije primjene: lokalna obrada nije gotova (primjena ne smije krenuti)', 'ne/5', $yn( $ready ) . '/' . $prod( 1200 )->get_stock_quantity() );
		$calls = 0;
		WP_CLI::run_command( array( 'cbc', 'apply', $b ) );
		wp_cache_delete( 'cbc_restock', 'options' );
		$check( 'wp cbc apply: najprije dovršava izračun (lokalno, bez poziva), zatim primjenjuje novo pravilo', 'ne/outofstock/outofstock/0', $yn( isset( get_option( 'cbc_restock', array() )[ $b ] ) ) . '/' . $prod( 1 )->get_stock_status() . '/' . $prod( 1200 )->get_stock_status() . '/' . $calls );
		break;

	case 'end':
		$removed = $clean();
		$before  = json_decode( $get( 'before.json' ), true );
		$recent  = cbc_test_recent_end( "{$work}/recent.backup" );
		printf( "      uklonjeno: dobavljač test-k882b, %d proizvoda, staging, veze, log, zadaci, zaključavanje\n", $removed );
		$check( 'profili, veze pravih dobavljača, globalne postavke i njihova pravila zalihe nepromijenjeni', wp_json_encode( $before['real'] ), wp_json_encode( $real() ) );
		$moved = array();
		foreach ( (array) $before['plans'] as $id => $plan ) {
			if ( $plan !== ( $plans()[ $id ] ?? '' ) && ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND created >= %s AND event IN ('cycle_done','cycle_partial','cycle_failed','cycle_skipped','cycle_late','lock_busy')", $id, gmdate( 'Y-m-d H:i:s', (int) $before['at'] ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$moved[] = $id;
			} elseif ( $plan !== ( $plans()[ $id ] ?? '' ) ) {
				$info( "raspored {$id}: promijenio ga je njegov stvarni redovni ciklus (WP-Cron trgovine) za vrijeme provjere, ne ova provjera" );
			}
		}
		$check( 'rasporedi pravih dobavljača: test ih nije mijenjao', '-', implode( ',', $moved ) ?: '-' );
		$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent[1] );
		$log   = (string) $before['log'];
		$lines = $log && is_file( $log ) ? array_filter( explode( "\n", (string) file_get_contents( $log, false, null, (int) $before['size'] ) ) ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		// The connection ended on purpose (2.): the old holder's next query may be logged as a lost connection.
		$other = array_filter( $lines, static fn( $l ) => ! preg_match( '/server has gone away|Lost connection to MySQL|Commands out of sync|Error reading result set|GET_LOCK_CBC_TEST|Error reconnecting to the database/i', $l ) );
		$check( 'PHP log: bez novih zapisa osim namjerno prekinute veze s bazom i namjerno nedostupnog GET_LOCK', '0', count( $other ) );
		foreach ( array_slice( $other, 0, 5 ) as $line ) {
			$info( substr( $line, 0, 200 ) );
		}
		break;
}

exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
run() {
	wp eval-file "$WORK/k.php" "$@" 2>&1 | grep -v '^Error: Pojavila se kritična\|^PHP Fatal\|^Fatal error' >> "$OUT"
}
args() { echo "$WORK" "$RESET"; }
cli() { # $1 command: output and exit code of the WP-CLI command in its own process.
	wp eval-file "$WORK/k.php" cli "$WORK" "$RESET" "$1" > "$WORK/cli-$1.out" 2>&1
	echo $? > "$WORK/cli-$1.code"
}

run start "$WORK" "$RESET"
if ! grep -q '^FAIL' "$OUT"; then
	wp eval-file "$WORK/k.php" hold-alive "$WORK" "$RESET" >> "$OUT" 2>&1 &
	run try-alive "$WORK" "$RESET"
	wait

	for v in dead new; do
		wp eval-file "$WORK/k.php" race-a "$WORK" "$RESET" "$v" > "$WORK/race-$v.log" 2>&1 &
		run race-b "$WORK" "$RESET" "$v"
		wait
		grep -v '^\s*$' "$WORK/race-$v.log" | head -5 | sed 's/^/      ispis procesa A: /' >> "$OUT"
	done
	run no-get-lock "$WORK" "$RESET"
	run persistent "$WORK" "$RESET"
	run leftover "$WORK" "$RESET"

	echo "== 3a. WP-CLI dok drugi zadatak drži zaključavanje" >> "$OUT"
	wp eval-file "$WORK/k.php" hold-busy "$WORK" "$RESET" >> "$OUT" 2>&1 &
	until [ -f "$WORK/busy.ready" ]; do sleep 0.2; done
	cli fetch; cli apply; cli run
	run cli-check "$WORK" "$RESET" lock
	touch "$WORK/busy.release"
	wait
	rm -f "$WORK/busy.ready" "$WORK/busy.release"

	run cycle-reading "$WORK" "$RESET"
	cli fetch; cli apply; cli run
	run cli-check "$WORK" "$RESET" reading
	run cycle-finish "$WORK" "$RESET"

	wp eval-file "$WORK/k.php" hold-busy "$WORK" "$RESET" >> "$OUT" 2>&1 &
	run local "$WORK" "$RESET"
	wait

	run resolve-kill "$WORK" "$RESET"
	run after-resolve "$WORK" "$RESET"
	run restock-kill "$WORK" "$RESET"
	run after-restock "$WORK" "$RESET"
fi
run end "$WORK" "$RESET"

cat "$OUT"
OK=$(grep -c '^OK ' "$OUT")
FAIL=$(grep -c 'FAIL' "$OUT")
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
