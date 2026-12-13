#!/usr/bin/env bash
# Ručna provjera koraka 8.8.2a (završne korekcije neovisnosti ciklusa):
#
# A. Raspored zdravih izvora ne ovisi o neuspjelom izvoru (dobavljač test-k882s, HTTP izvori koje glumi
#    filtar pre_http_request u procesu): cjenik svakih 10 min i dok dodatni opis (24 h) ne radi; ponovni
#    pokušaj zove samo neuspjeli izvor i ne pomiče termin zdravih; Retry-After neuspjelog izvora ne
#    odgađa redovni ciklus; neuspjeh samo dodatnog izvora ne pauzira, neuspjeh kataloga i dalje pauzira
#    samo svoj ciklus; zauzetost se ponovno pokušava za minutu; dok traje čitanje drugog ciklusa, ciklus
#    čeka; bez dupliciranih zadataka.
# B. Oporavak staginga nakon stvarnog prekida procesa (dobavljač test-k882c, lokalne CSV datoteke u
#    privremenoj mapi): (1) fatalna greška memorije usred upisa staginga u zadatku Action Schedulera,
#    (2) SIGKILL procesa usred vraćanja (između vraćanja redova i brisanja zapisa za vraćanje),
#    (3) istek zaključavanja; svaki korak u novom procesu. Provjerava da oznaka nedovršenog upisa i zapis
#    za vraćanje ostaju u bazi, da zadatak s neispravnim stanjem ponovno dolazi u red, da drugi zadatak
#    prije čitanja ili primjene vraća točno posljednje valjane redove (i nakon prekinutog vraćanja), da
#    se nepotpuni podaci nikad ne primijene na proizvode i da se sljedeće potpuno čitanje normalno primijeni.
#
# Proizvodi su izolirani (SKU CBC-TEST-K882S-*, CBC-TEST-K882C-*); testni dobavljači imaju vlastita
# pravila proizvoda (globalne postavke se ne mijenjaju). Na kraju se sve uklanja; zapisi ograničenja
# poziva stvarnih izvora se ne pišu. Namjerna fatalna greška memorije (B1) jedini je dopušteni novi
# zapis u PHP logu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2a.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2a.sh --reset    # ukloni ostatke, pa provjera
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

WORK="$(mktemp -d -t cbc-korak882a)"
STARTED=$(date +%s)
OUT="$WORK/out.txt"
: > "$OUT"

cat > "$WORK/k.php" <<'PHP'
<?php
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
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
$s     = 'test-k882s';
$c     = 'test-k882c';
$feed  = $wpdb->prefix . 'cbc_feed';
$ours  = static fn( string $prefix ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys  = static fn( string $sup ) => Profiles::get( $sup ) ? array_map( static fn( $x ) => Recent::key( $x, Profiles::get( $sup ) ), array_column( Profiles::get( $sup )->sources, null, 'id' ) ) : array();
$own   = static function ( string $sup ): void {
	// The test supplier follows the plugin's own product rules, never the shop's global ones (which stay as they are).
	Settings::save_custom( $sup, true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT ), array( 'skip_out_of_stock' => '', 'status' => 'publish' ) ) );
	$rules = Rules::for( Profiles::get( $sup ) );
	$rules->set_default( 0.2 );
	$rules->save();
};
$clean = static function () use ( $wpdb, $keys, $s, $c ): int {
	$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND ( meta_value LIKE 'CBC-TEST-K882S-%' OR meta_value LIKE 'CBC-TEST-K882C-%' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $ids as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( array( $s, $c ) as $id ) {
		foreach ( $keys( $id ) as $key ) {
			wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
		}
		foreach ( array( Scheduler::HOOK, Scheduler::LOCAL ) as $hook ) {
			foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'group' => Scheduler::GROUP, 'status' => array( 'pending', 'in-progress' ), 'per_page' => 50 ), 'ids' ) as $action ) {
				$args = ActionScheduler::store()->fetch_action( (string) $action )->get_args();
				if ( ( $args[0] ?? '' ) === $id ) {
					ActionScheduler::store()->cancel_action( (string) $action );
				}
			}
		}
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		while ( Staging::forget( $id, 5000 ) ) {
			continue;
		}
		foreach ( array( 'cbc_links', 'cbc_log' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		Lock::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}

	return count( $ids );
};
$real = static fn() => array_map(
	static fn( $part ) => md5( (string) wp_json_encode( $part ) ),
	array(
		'veze'      => $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		'profili'   => array_filter( (array) get_option( 'cbc_profiles' ), static fn( $k ) => ! str_starts_with( (string) $k, 'test-' ), ARRAY_FILTER_USE_KEY ),
		'rasporedi' => array_map( static fn( $id ) => array( get_option( 'cbc_cycle_' . $id ), array_map( static fn( $k ) => Scheduler::pending( $id, $k ), Scheduler::KINDS ) ), array_values( array_filter( array_keys( (array) get_option( 'cbc_profiles' ) ), static fn( $id ) => ! str_starts_with( (string) $id, 'test-' ) ) ) ),
		'postavke'  => get_option( Settings::OPTION ),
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
$cycle = static function ( string $sup, string $kind, bool $manual = true ): array {
	do {
		$r = Cycle::step( $sup, $kind, Budget::unlimited(), $manual );
	} while ( 'continue' === $r['status'] );

	return $r;
};
$stage = static fn( string $sup ) => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT sku, ean, data, content_hash, offer_hash, content_applied, offer_applied, run FROM {$feed} WHERE supplier = %s ORDER BY sku", $sup ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$undo  = static fn( string $sup ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s", Staging::undo( $sup ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$name  = static function ( string $sku ) use ( $wpdb ): string {
	$id = (int) wc_get_product_id_by_sku( $sku );
	clean_post_cache( $id );

	return $id ? (string) get_the_title( $id ) : '-';
};
$expire = static function ( string $sup ) use ( $wpdb ): void {
	// The lock of the test supplier only, as if its time ran out.
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = CONCAT( %d, ':', SUBSTRING_INDEX( option_value, ':', -1 ) ) WHERE option_name = %s", time() - 5, 'cbc_lock_' . $sup ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
$writing = static fn( string $sup, string $src ) => (int) ( Profiles::state( $sup )['sources'][ $src ]['writing'] ?? 0 );

// No request leaves the shop; k882s.example.com answers from $serve (a source in $down does not).
$calls = array();
$serve = array();
$down  = array();
$retry = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$down, &$retry ) {
		if ( 'k882s.example.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K882a: bez HTTP zahtjeva' );
		}
		$sid           = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$calls[ $sid ] = ( $calls[ $sid ] ?? 0 ) + 1;
		if ( isset( $down[ $sid ] ) ) {
			return isset( $retry[ $sid ] )
				? array( 'headers' => array( 'retry-after' => (string) $retry[ $sid ] ), 'body' => '', 'response' => array( 'code' => 503, 'message' => 'X' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null )
				: new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (CBC test K882a)' );
		}
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], (string) ( $serve[ $sid ] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
require_once CBC_PATH . 'tests/recent-guard.php';

switch ( $phase ) {
	case 'start':
		if ( Profiles::get( $s ) || Profiles::get( $c ) || $ours( 'CBC-TEST-K882S-' ) || $ours( 'CBC-TEST-K882C-' ) ) {
			if ( '1' !== $reset ) {
				$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
				exit( 1 );
			}
			$info( sprintf( 'reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)', $clean() ) );
		}
		$log = (string) ini_get( 'error_log' );
		file_put_contents( "{$work}/before.json", wp_json_encode( array( 'real' => $real(), 'plans' => $plans(), 'at' => time() - 1, 'log' => $log, 'size' => $log && is_file( $log ) ? filesize( $log ) : 0 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		cbc_test_recent_start( "{$work}/recent.backup" );
		break;

	case 'schedule':
		$xml = static fn( array $rows, string $attr ) => '<?xml version="1.0" encoding="UTF-8"?><list>' . implode( '', array_map( static fn( $i, $v ) => sprintf( '<item key="CBC-TEST-K882S-%d" v="%s"/>', $i, $v ), array_keys( $rows ), $rows ) ) . '</list>';
		$serve = array(
			'catalog' => $xml( array( 1 => 'Proizvod 1', 2 => 'Proizvod 2' ), 'v' ),
			'prices'  => str_replace( 'v=', 'q="5" v=', $xml( array( 1 => '10.00', 2 => '20.00' ), 'v' ) ),
			'desc'    => $xml( array( 1 => 'Opis 1', 2 => 'Opis 2' ), 'v' ),
		);
		$src = static fn( string $sid, array $fields ) => array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'transport' => 'http', 'url' => "https://k882s.example.com/{$sid}", 'format' => 'xml', 'record' => '/list/item', 'min_interval' => 0, 'fields' => array( 'sku' => '@key' ) + $fields );
		Profiles::save(
			array(
				'id'              => $s,
				'name'            => 'CBC test K882a raspored',
				'require_sources' => array( 'catalog' ),
				'sources'         => array( $src( 'catalog', array( 'name' => '@v' ) ), $src( 'prices', array( 'cost' => '@v', 'stock' => '@q' ) ), $src( 'desc', array( 'short_description' => '@v' ) ) ),
			)
		);
		$own( $s );
		Scheduler::save_settings( Profiles::get( $s ), array( 'enabled' => true, 'offer_interval' => 600, 'content_interval' => 86400 ) );
		$profile = static fn() => Profiles::get( $s );
		$fetched = static fn( string $src ) => (int) ( Profiles::state( $s )['sources'][ $src ]['fetched'] ?? 0 );
		$pending = static fn( string $kind ) => Scheduler::pending( $s, $kind );
		$count   = static fn( string $kind ) => count( as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'args' => array( $s, $kind ), 'status' => 'pending', 'per_page' => 20 ), 'ids' ) );
		$near    = static fn( int $a, int $b, int $slack = 3 ) => abs( $a - $b ) <= $slack;
		// The clock goes on $d seconds: every time of the test supplier (fetches, calls, schedule) moves back by $d.
		$travel = static function ( int $d ) use ( $s, $keys ): void {
			$state = Profiles::state( $s );
			foreach ( $state['sources'] as $id => $one ) {
				foreach ( array( 'fetched', 'failed' ) as $k ) {
					if ( ! empty( $one[ $k ] ) ) {
						$state['sources'][ $id ][ $k ] -= $d;
					}
				}
			}
			Profiles::save_state( $s, $state );
			$cycles = Scheduler::state( $s );
			foreach ( Scheduler::KINDS as $kind ) {
				foreach ( array( 'fetched', 'last', 'planned' ) as $k ) {
					$cycles[ $kind ][ $k ] = $cycles[ $kind ][ $k ] ? $cycles[ $kind ][ $k ] - $d : 0;
				}
				if ( ! empty( $cycles[ $kind ]['partial']['at'] ) ) {
					$cycles[ $kind ]['partial']['at'] -= $d;
				}
			}
			Scheduler::save_state( $s, $cycles );
			foreach ( Scheduler::KINDS as $kind ) {
				$at = Scheduler::pending( $s, $kind );
				if ( $at ) {
					Scheduler::at( $s, $kind, $at - $d );
				}
			}
			$mine = array_flip( $keys( $s ) );
			cbc_test_recent_edit(
				static function ( array $all ) use ( $mine, $d ): array {
					foreach ( array_intersect_key( $all, $mine ) as $key => $record ) {
						foreach ( array( 'at', 'busy' ) as $k ) {
							if ( ! empty( $record[ $k ] ) ) {
								$all[ $key ][ $k ] = $record[ $k ] - $d;
							}
						}
					}
					return $all;
				}
			);
		};

		echo "== A1. Početno stanje: cjenik svakih 10 min, sadržaj svaka 24 h\n";
		$r1 = $cycle( $s, 'content' );
		$r2 = $cycle( $s, 'offer' );
		$check( 'oba ciklusa gotova; termin ponude = dohvat cjenika + 10 min; sadržaja = dohvat kataloga + 24 h', 'done/done/da/da', $r1['status'] . '/' . $r2['status'] . '/' . $yn( $near( $pending( 'offer' ), $fetched( 'prices' ) + 600 ) ) . '/' . $yn( $near( $pending( 'content' ), $fetched( 'catalog' ) + 86400 ) ) );

		echo "== A2. Dodatni opis ne radi u redovnom ciklusu sadržaja; cjenik ostaje na svojih 10 min\n";
		$travel( 86400 + 5 );
		$down = array( 'desc' => true );
		$was  = $calls;
		$r1   = $cycle( $s, 'content', false );
		$t1   = $fetched( 'catalog' );
		$check( 'redovni ciklus sadržaja: katalog dohvaćen, opis nije; djelomično', '1/1/done/desc', ( $calls['catalog'] - $was['catalog'] ) . '/' . ( $calls['desc'] - $was['desc'] ) . '/' . $r1['status'] . '/' . implode( ',', (array) ( $r1['partial'] ?? array() ) ) );
		$check( 'ponovni pokušaj opisa za 5–6 min, nikad iza redovnog termina', 'da', $yn( $pending( 'content' ) >= time() + 299 && $pending( 'content' ) <= time() + 361 ) );
		$r2 = $cycle( $s, 'offer', false );
		$check( 'redovni ciklus ponude gotov; sljedeći točno 10 min nakon dohvata cjenika', 'done/da', $r2['status'] . '/' . $yn( $near( $pending( 'offer' ), $fetched( 'prices' ) + 600 ) ) );

		echo "== A3. Ponavljani neuspjesi opisa (6 pokušaja kroz sat): cjenik svakih 10 min, katalog se ne zove ponovno\n";
		$ok_offer = 0;
		$retries  = 0;
		$late     = 0;
		$was      = $calls;
		for ( $i = 1; $i <= 6; $i++ ) {
			$travel( 600 );
			if ( $pending( 'content' ) <= time() ) {
				++$retries;
				$cycle( $s, 'content', false );
			}
			$late += $pending( 'content' ) > $t1 + 86400 + 2 ? 1 : 0;
			$r2 = $cycle( $s, 'offer', false );
			$ok_offer += 'done' === $r2['status'] && $near( $pending( 'offer' ), $fetched( 'prices' ) + 600 ) && $fetched( 'prices' ) >= time() - 2 ? 1 : 0;
		}
		$check( 'ciklusi ponude gotovi i svaki sljedeći za točno 10 min (od 6)', 6, $ok_offer );
		$check( 'cjenik dohvaćen 6 puta, katalog nijednom, opis pri svakom ponovnom pokušaju', '6/0/' . $retries, ( $calls['prices'] - $was['prices'] ) . '/' . ( $calls['catalog'] - $was['catalog'] ) . '/' . ( $calls['desc'] - $was['desc'] ) );
		$check( 'ponovni pokušaji opisa s rastućim razmakom (više od 1, manje od 6) i nikad iza redovnog termina sadržaja', 'da/0', $yn( $retries > 1 && $retries < 6 ) . '/' . $late );
		$check( 'sadržaj nije pauziran; po jedan zakazan zadatak svake vrste', 'ne/1/1', $yn( Scheduler::state( $s )['content']['paused'] ) . '/' . $count( 'offer' ) . '/' . $count( 'content' ) );

		echo "== A4. Opis se oporavlja u ponovnom pokušaju: termin kataloga se ne pomiče\n";
		$down = array();
		$travel( max( 0, $pending( 'content' ) - time() ) + 1 );
		$was = $calls;
		$r1  = $cycle( $s, 'content', false );
		$check( 'ponovni pokušaj: zove samo opis; gotovo bez djelomičnih', '0/1/done/-', ( $calls['catalog'] - $was['catalog'] ) . '/' . ( $calls['desc'] - $was['desc'] ) . '/' . $r1['status'] . '/' . ( implode( ',', (array) ( $r1['partial'] ?? array() ) ) ?: '-' ) );
		$check( 'sljedeći ciklus sadržaja = dohvat kataloga + 24 h (ne vrijeme oporavka opisa + 24 h)', 'da', $yn( $near( $pending( 'content' ), $fetched( 'catalog' ) + 86400 ) && $fetched( 'desc' ) > $fetched( 'catalog' ) + 600 ) );

		echo "== A5. Retry-After neuspjelog izvora ne odgađa redovni termin zdravih\n";
		$down  = array( 'desc' => true );
		$retry = array( 'desc' => 3 * 86400 );
		$r1 = $cycle( $s, 'content' );
		$check( 'opis: HTTP 503 uz Retry-After 3 dana; ponovni pokušaj ne prije toga, ali najkasnije u redovnom terminu', 'desc/da', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . $yn( $near( $pending( 'content' ), $fetched( 'catalog' ) + 86400 ) ) );
		$check( 'redovni termin sadržaja ne čeka Retry-After opisa', 'da', $yn( $near( Scheduler::due( $profile(), 'content' ), $fetched( 'catalog' ) + 86400 ) ) );
		$travel( max( 0, $pending( 'content' ) - time() ) + 1 );
		$was = $calls;
		$r1  = $cycle( $s, 'content', false );
		$check( 'u redovnom terminu: katalog dohvaćen, opis se ne zove (Retry-After); djelomično', '1/0/desc', ( $calls['catalog'] - $was['catalog'] ) . '/' . ( $calls['desc'] - $was['desc'] ) . '/' . implode( ',', (array) ( $r1['partial'] ?? array() ) ) );
		$down  = array();
		$retry = array();
		cbc_test_recent_edit( static fn( array $all ): array => array_replace_recursive( $all, array( $keys( $s )['desc'] => array( 'gap' => 0 ) ) ) );

		echo "== A6. Samo dodatni izvor ciklusa ne radi: bez pauze; katalog ne radi: pauzira se samo njegov ciklus\n";
		$down = array( 'prices' => true );
		for ( $i = 1; $i <= 6; $i++ ) {
			$travel( max( 0, $pending( 'offer' ) - time() ) + 1 );
			$r2 = $cycle( $s, 'offer', false );
		}
		$cs = Scheduler::state( $s )['offer'];
		$check( 'ponuda (samo cjenik) 6 puta neuspješna: nije pauzirana, zakazan novi pokušaj', 'failed/6/ne/1', $r2['status'] . '/' . $cs['failures'] . '/' . $yn( $cs['paused'] ) . '/' . $count( 'offer' ) );
		$down = array();
		$travel( max( 0, $pending( 'offer' ) - time() ) + 1 );
		$cycle( $s, 'offer', false );
		$down    = array( 'catalog' => true, 'desc' => true );
		$offer_at = $pending( 'offer' );
		for ( $i = 1; $i <= 5; $i++ ) {
			$travel( max( 0, $pending( 'content' ) - time() ) + 1 );
			$cycle( $s, 'content', false );
		}
		$check( 'katalog i opis 5 puta: sadržaj pauziran; ponuda i dalje zakazana na svojem terminu', 'da/1/da', $yn( Scheduler::state( $s )['content']['paused'] ) . '/' . $count( 'offer' ) . '/' . $yn( $pending( 'offer' ) > 0 ) );
		$down = array();
		Scheduler::resume( $profile() );

		echo "== A7. Zauzet dobavljač: redovni ciklus ponovno za minutu (ne 5)\n";
		$lock = new Lock( $s );
		$lock->acquire();
		Cycle::handle( $s, 'offer' );
		$lock->release();
		$check( 'sljedeći pokušaj za oko 60 s', 'da', $yn( $near( $pending( 'offer' ), time() + 60, 5 ) ) );

		echo "== A8. Čitanje drugog ciklusa u tijeku: ciklus čeka (nepotpuni redovi se ne primjenjuju)\n";
		$serve['catalog'] = $xml( array_combine( range( 1, 1500 ), array_map( static fn( $i ) => "Proizvod {$i}", range( 1, 1500 ) ) ), 'v' );
		$r1 = Cycle::step( $s, 'content', new Budget( 0.001 ), true );
		$check( 'sadržaj: katalog se čita u više zadataka (nastavak, oznaka upisa)', 'continue/da', $r1['status'] . '/' . $yn( $writing( $s, 'catalog' ) > 0 ) );
		$r2 = Cycle::step( $s, 'offer', Budget::unlimited(), true );
		$check( 'ručni ciklus ponude čeka dok se katalog čita', 'busy/da', $r2['status'] . '/' . $yn( str_contains( (string) $r2['message'], 'catalog' ) ) );
		$r1 = $cycle( $s, 'content' );
		$r2 = $cycle( $s, 'offer' );
		$check( 'nakon čitanja kataloga oba ciklusa gotova; oznaka upisa i zapis za vraćanje uklonjeni', 'done/done/0/0', $r1['status'] . '/' . $r2['status'] . '/' . $writing( $s, 'catalog' ) . '/' . $undo( $s ) );
		break;

	case 'crash-setup':
		$csv = static function ( string $file, array $head, array $rows ): void {
			$h = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fputcsv( $h, $head, ';' );
			foreach ( $rows as $row ) {
				fputcsv( $h, $row, ';' );
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		};
		$range = range( 1, 1200 );
		$csv( "{$work}/catalog.csv", array( 'sku', 'naziv' ), array_map( static fn( $i ) => array( "CBC-TEST-K882C-{$i}", "Stari naziv {$i}" ), $range ) );
		$csv( "{$work}/catalog-v2.csv", array( 'sku', 'naziv' ), array_map( static fn( $i ) => array( "CBC-TEST-K882C-{$i}", "Novi naziv {$i}" ), $range ) );
		$csv( "{$work}/desc.csv", array( 'sku', 'opis' ), array_map( static fn( $i ) => array( "CBC-TEST-K882C-{$i}", "Opis {$i}" ), $range ) );
		$csv( "{$work}/prices.csv", array( 'sku', 'cijena', 'kolicina' ), array_map( static fn( $i ) => array( "CBC-TEST-K882C-{$i}", '10.00', '5' ), range( 1, 5 ) ) );
		$src = static fn( string $sid, array $fields ) => array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'transport' => 'file', 'path' => "{$work}/{$sid}.csv", 'format' => 'csv', 'fields' => $fields );
		Profiles::save(
			array(
				'id'      => $c,
				'name'    => 'CBC test K882a oporavak',
				'sources' => array( $src( 'catalog', array( 'sku' => 'sku', 'name' => 'naziv' ) ), $src( 'desc', array( 'sku' => 'sku', 'short_description' => 'opis' ) ), $src( 'prices', array( 'sku' => 'sku', 'cost' => 'cijena', 'stock' => 'kolicina' ) ) ),
			)
		);
		$own( $c );
		$r1 = $cycle( $c, 'content' );
		$r2 = $cycle( $c, 'offer' );
		$r1 = $cycle( $c, 'content' );
		$check( 'B0. početni uvoz: 5 proizvoda sa starim nazivom; staging 1200 redova', 'done/done/5/Stari naziv 1/1200', $r1['status'] . '/' . $r2['status'] . '/' . $ours( 'CBC-TEST-K882C-' ) . '/' . $name( 'CBC-TEST-K882C-1' ) . '/' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s", $c ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		file_put_contents( "{$work}/baseline.txt", $stage( $c ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		copy( "{$work}/catalog-v2.csv", "{$work}/catalog.csv" );
		// The next content cycle as Action Scheduler's task (far ahead, so no other runner takes it).
		file_put_contents( "{$work}/action.txt", (string) as_schedule_single_action( time() + DAY_IN_SECONDS, Scheduler::HOOK, array( $c, 'content', true, '' ), Scheduler::GROUP ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		break;

	case 'crash-fatal':
		// Runs the task as Action Scheduler does (its fatal error monitor; claim 0 releases nothing), and
		// runs out of memory after the second batch of catalog rows was written: a real PHP fatal error.
		$upserts = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$upserts, $feed, $c ) {
				if ( str_starts_with( $sql, "INSERT INTO {$feed} (supplier, sku, ean, content_hash, offer_hash, data, run, updated) VALUES ('{$c}'" ) && 2 === ++$upserts ) {
					echo "      proces se zaustavlja fatalnom greškom memorije usred upisa staginga\n";
					ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 16 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed
					$GLOBALS['cbc_k882_waste'] = str_repeat( 'x', 512 * MB_IN_BYTES );
				}
				return $sql;
			}
		);
		$action  = (int) file_get_contents( "{$work}/action.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
		$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $action ) ) );
		ActionScheduler::runner()->process_action( $action, 'CBC test K882a' );
		echo "      FAIL: proces nije prekinut\n";
		break;

	case 'after-fatal':
		$baseline = (string) file_get_contents( "{$work}/baseline.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$action   = (int) file_get_contents( "{$work}/action.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$new      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s AND data LIKE %s", $c, '%Novi naziv%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo "== B1. Nakon fatalne greške memorije (novi proces)\n";
		// WordPress's fatal error handler ends the process, so Action Scheduler's own monitor does not run;
		// the task stays in progress until the queue cleaner marks it failed after its timeout (5 min).
		// Those two steps of the cleaner (ActionScheduler_QueueCleaner::mark_failures()), for this task only:
		$info( 'zadatak nakon prekida: ' . ActionScheduler::store()->get_status( (string) $action ) . '; korak čistača reda nakon isteka (za ovaj zadatak)' );
		if ( 'in-progress' === ActionScheduler::store()->get_status( (string) $action ) ) {
			ActionScheduler::store()->mark_failure( (string) $action );
			do_action( 'action_scheduler_failed_action', $action, 300 );
		}
		$check( 'staging je napola upisan (500 novih naziva od 1200), nije posljednji valjani', '500/ne', $new . '/' . $yn( $stage( $c ) === $baseline ) );
		$check( 'oznaka nedovršenog upisa i zapis za vraćanje sačuvani u bazi (zapis i za seriju koja još nije upisana)', 'da/1000', $yn( $writing( $c, 'catalog' ) > 0 ) . '/' . $undo( $c ) );
		$requeued = as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'args' => array( $c, 'content', true, '' ), 'status' => 'pending', 'per_page' => 5 ), 'ids' );
		$check( 'Action Scheduler: zadatak neuspješan, isti ciklus ponovno u redu, zapisan prekid', 'failed/1/1/1', ActionScheduler::store()->get_status( (string) $action ) . '/' . count( $requeued ) . '/' . (int) ( Scheduler::state( $c )['crashes']['content'] ?? 0 ) . '/' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'task_crashed'", $c ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $requeued as $id ) {
			ActionScheduler::store()->cancel_action( (string) $id ); // The check runs the next tasks itself.
		}
		$check( 'proizvodi nepromijenjeni (stari naziv)', 'Stari naziv 1', $name( 'CBC-TEST-K882C-1' ) );
		$was = $stage( $c );
		$r   = Cycle::step( $c, 'offer', Budget::unlimited(), true );
		$check( 'drugi zadatak dok traje zaključavanje prekinutog: čeka (busy), staging ne dira', 'busy/da', $r['status'] . '/' . $yn( $stage( $c ) === $was ) );
		break;

	case 'crash-kill':
		// The lock ran out; the next task starts the undo and the process is killed (SIGKILL) after the
		// first batch was restored and before its undo rows go.
		$expire( $c );
		add_filter(
			'query',
			static function ( $sql ) use ( $feed ) {
				if ( str_starts_with( $sql, "DELETE FROM {$feed} WHERE id IN (" ) ) {
					echo "      proces prekinut (SIGKILL) usred vraćanja\n";
					posix_kill( getmypid(), SIGKILL );
				}
				return $sql;
			}
		);
		Cycle::step( $c, 'offer', Budget::unlimited(), true );
		echo "      FAIL: proces nije prekinut\n";
		break;

	case 'after-kill':
		$baseline = (string) file_get_contents( "{$work}/baseline.txt" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		echo "== B2. Nakon SIGKILL-a usred vraćanja (novi proces)\n";
		$check( 'oznaka upisa i zapis za vraćanje i dalje u bazi (vraćanje nije dovršeno)', 'da/1000', $yn( $writing( $c, 'catalog' ) > 0 ) . '/' . $undo( $c ) );
		// The catalog is now unavailable: the next content task applies its other source on what the undo gives back.
		rename( "{$work}/catalog.csv", "{$work}/catalog.off" );
		$expire( $c );
		$r = $cycle( $c, 'content' );
		$check( 'sljedeći ciklus sadržaja: vraćanje dovršeno, katalog ne radi, opis primijenjen (djelomično)', 'done/catalog/0/0', $r['status'] . '/' . implode( ',', (array) ( $r['partial'] ?? array() ) ) . '/' . $writing( $c, 'catalog' ) . '/' . $undo( $c ) );
		$check( 'staging točno posljednji valjani (svih 1200 redova, svi stupci)', $baseline, $stage( $c ) );
		$check( 'nepotpuni podaci nisu primijenjeni: naziv proizvoda 1–5 stari', '5', count( array_filter( range( 1, 5 ), static fn( $i ) => "Stari naziv {$i}" === $name( "CBC-TEST-K882C-{$i}" ) ) ) );
		$check( 'zapis read_undone u logu', 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'read_undone'", $c ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		rename( "{$work}/catalog.off", "{$work}/catalog.csv" );
		Cycle::handle( $c, 'content', true );
		$check( 'katalog ponovno dostupan (zadatak kao u Action Scheduleru): novi nazivi primijenjeni, bez oznake i zapisa za vraćanje', 'Novi naziv 1/0/0', $name( 'CBC-TEST-K882C-1' ) . '/' . $writing( $c, 'catalog' ) . '/' . $undo( $c ) );
		$check( 'brojač prekida nakon normalnog zadatka obrisan', 0, (int) ( Scheduler::state( $c )['crashes']['content'] ?? 0 ) );

		echo "== B3. Izgubljena privremena datoteka nastavka (npr. čišćenje /tmp ili restart): vraćanje iz baze\n";
		file_put_contents( "{$work}/baseline2.txt", $stage( $c ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$csv = static function ( string $file, array $rows ): void {
			$h = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fputcsv( $h, array( 'sku', 'naziv' ), ';' );
			foreach ( $rows as $row ) {
				fputcsv( $h, $row, ';' );
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		};
		$csv( "{$work}/catalog.csv", array_map( static fn( $i ) => array( "CBC-TEST-K882C-{$i}", "Treći naziv {$i}" ), range( 1, 1200 ) ) );
		$r = Cycle::step( $c, 'content', new Budget( 0.001 ), true );
		$check( 'čitanje stalo usred kataloga (nastavak)', 'continue/da', $r['status'] . '/' . $yn( $writing( $c, 'catalog' ) > 0 ) );
		rename( "{$work}/catalog.csv", "{$work}/catalog.lost" );
		$r = $cycle( $c, 'content' );
		$check( 'datoteka nastavka nestala: djelomično upisani redovi vraćeni, izvor neuspio, staging posljednji valjani', 'catalog/' . file_get_contents( "{$work}/baseline2.txt" ), implode( ',', (array) ( $r['partial'] ?? array() ) ) . '/' . $stage( $c ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		break;

	case 'end':
		$removed = $clean();
		$before  = json_decode( (string) file_get_contents( "{$work}/before.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$recent  = cbc_test_recent_end( "{$work}/recent.backup" );
		printf( "      uklonjeno: dobavljači test-k882s i test-k882c, %d proizvoda, staging, veze, log, zadaci, zaključavanja\n", $removed );
		$now = $real();
		$check( 'profili, veze pravih dobavljača i globalne postavke nepromijenjeni', wp_json_encode( array_diff_key( $before['real'], array( 'rasporedi' => 1 ) ) ), wp_json_encode( array_diff_key( $now, array( 'rasporedi' => 1 ) ) ) );
		// A real supplier's own scheduled cycle may run meanwhile (WP-Cron of the shop): then its log says so.
		$moved = array();
		foreach ( (array) $before['plans'] as $id => $plan ) {
			if ( $plan !== $plans()[ $id ] && ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND created >= %s AND event IN ('cycle_done','cycle_partial','cycle_failed','cycle_skipped','cycle_late','lock_busy')", $id, gmdate( 'Y-m-d H:i:s', (int) $before['at'] ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$moved[] = $id;
			} elseif ( $plan !== $plans()[ $id ] ) {
				$info( "raspored {$id}: promijenio ga je njegov stvarni redovni ciklus (WP-Cron trgovine) za vrijeme provjere, ne ova provjera" );
			}
		}
		$check( 'rasporedi pravih dobavljača: test ih nije mijenjao', '-', implode( ',', $moved ) ?: '-' );
		$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent[1] );
		$log   = (string) $before['log'];
		$lines = $log && is_file( $log ) ? array_filter( explode( "\n", (string) file_get_contents( $log, false, null, (int) $before['size'] ) ) ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$check( 'PHP log: samo namjerna fatalna greška memorije (B1)', '1/0', count( array_filter( $lines, static fn( $l ) => str_contains( $l, 'Allowed memory size' ) ) ) . '/' . count( array_filter( $lines, static fn( $l ) => ! str_contains( $l, 'Allowed memory size' ) && ! preg_match( '/PHP (Stack trace|\s+\d+\.)/', $l ) ) ) );
		break;
}

exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
run() {
	wp eval-file "$WORK/k.php" "$1" "$WORK" "$RESET" 2>&1 | grep -v '^Error: Pojavila se kritična\|^PHP Fatal\|^Fatal error' >> "$OUT"
}

run start
if ! grep -q '^FAIL' "$OUT"; then
	run schedule
	run crash-setup
	run crash-fatal
	run after-fatal
	run crash-kill
	run after-kill
fi
run end

cat "$OUT"
OK=$(grep -c '^OK ' "$OUT")
FAIL=$(grep -c 'FAIL' "$OUT")
if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
