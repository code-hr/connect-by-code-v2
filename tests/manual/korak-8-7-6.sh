#!/usr/bin/env bash
# Ručna provjera koraka 8.7.6 (dohvat i obrada su neovisni): novo ili promijenjeno mapiranje
# primjenjuje se odmah iz posljednje valjane lokalne kopije izvora, bez poziva dobavljaču, i dok
# dobavljač još ne dopušta novi dohvat; gumbi Cijene i zalihe, Sadržaj kataloga i Puni uvoz rade
# ono što kažu; vrijeme posljednjeg stvarnog dohvata ostaje; bez lokalne kopije poruka kaže zašto
# se čeka dohvat; neuspješan ili sumnjiv dohvat ne prebrisuje posljednju valjanu kopiju; čuva se
# jedna kopija po izvoru, a kopije izvora kojih više nema brišu se nakon dana.
#
# Dobavljač test-k876-a ima dva HTTP izvora (katalog, cjenik) s ograničenjem 1x/h; "dobavljača"
# glumi filtar pre_http_request u ovom procesu (nijedan zahtjev ne izlazi iz trgovine) i broji
# pozive. Proizvodi su izolirani (SKU CBC-TEST-K876-*). Na kraju se dobavljač, proizvodi, staging,
# veze, log, zadaci i njegove lokalne kopije uklanjaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-6.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-6.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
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

WORK="$(mktemp -d -t cbc-korak876)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k876.php" <<'PHP'
<?php
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;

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
$id    = 'test-k876-a';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

// The "supplier": answers for k876.example.com only, counts the calls; everything else stays offline.
$calls = 0;
$serve = array( 'catalog' => '', 'prices' => '' );
$code  = 200;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$code ) {
		if ( 'k876.example.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K876: bez HTTP zahtjeva' );
		}
		++$calls;
		if ( 200 === $code && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $serve[ basename( (string) wp_parse_url( $url, PHP_URL_PATH ), '.xml' ) ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => 'X' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

$catalog = static fn( array $items ) => '<?xml version="1.0" encoding="UTF-8"?><items>' . implode( '', array_map( static fn( $i ) => "<item><key>CBC-TEST-K876-{$i}</key><name>CBC test K876 {$i}</name><name2>CBC test K876 {$i} novi naziv</name2><mass uom=\"g\">{$i}500</mass><opis>Opis {$i}</opis></item>", $items ) ) . '</items>';
$prices  = static fn( array $items, string $q = '5' ) => '<?xml version="1.0" encoding="UTF-8"?><list>' . implode( '', array_map( static fn( $i ) => "<item key=\"CBC-TEST-K876-{$i}\" sp=\"{$i}0.00\" q=\"{$q}\" mark=\"Marka {$i}\" grupa=\"cbc-test K876\"/>", $items ) ) . '</list>';
$items   = array( 1, 2, 3, 4 );

$ours  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K876-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys  = static fn() => array_map( static fn( $s ) => Recent::key( $s, Profiles::get( $id ) ), array_column( Profiles::get( $id )->sources, null, 'id' ) );
$kept  = static function ( string $source, int $age = Recent::TTL ) use ( $keys ): string {
	$k = Recent::kept( $keys()[ $source ], $age );
	if ( ! $k ) {
		return '-';
	}
	$md5 = md5_file( $k->file );
	$k->cleanup();

	return $md5;
};
$clean = static function () use ( $wpdb, $id, $keys ): int {
	$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K876-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $ids as $product ) {
		wp_delete_post( (int) $product, true );
	}
	if ( Profiles::get( $id ) ) {
		foreach ( $keys() as $key ) {
			wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
		}
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	Rules::delete( $id );
	Alerts::forget( $id );
	Scheduler::forget( $id );
	delete_option( 'cbc_state_' . $id );
	wp_delete_file( Certs::dir() . '/feed-k876orphan.bin' );
	foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'name' => 'cbc-test K876', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
		wp_delete_term( (int) $term, 'product_cat' );
	}

	return count( $ids );
};

if ( Profiles::get( $id ) || $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$profiles = get_option( 'cbc_profiles' );
require_once CBC_PATH . 'tests/recent-guard.php';
cbc_test_recent_start( "{$work}/recent.backup" ); // The call limits as they are: only this check's records go back.

// A button on the list of suppliers (AJAX), then the queued tasks as Action Scheduler runs them.
$press = static function ( string $kind ) use ( $id, $admin ): string {
	$r = cbc_test_call( array( Supplier_List::class, 'run' ), array( 'supplier' => $id, 'kind' => $kind ), $admin, true );
	for ( $i = 0; $i < 20; $i++ ) {
		$todo = array_filter( as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'status' => 'pending', 'per_page' => 50 ), 'ids' ), static fn( $a ) => ( ActionScheduler::store()->fetch_action( $a )->get_args()[0] ?? '' ) === $id && ! empty( ActionScheduler::store()->fetch_action( $a )->get_args()[2] ) );
		if ( ! $todo ) {
			break;
		}
		foreach ( $todo as $a ) {
			ActionScheduler::runner()->process_action( $a, 'k876' );
		}
	}
	wp_set_current_user( 0 );

	return (string) $r['status'];
};
$product = static function ( int $i ): array {
	$pid = (int) wc_get_product_id_by_sku( "CBC-TEST-K876-{$i}" );
	clean_post_cache( $pid );
	$p = $pid ? wc_get_product( $pid ) : null;

	return $p ? array( 'name' => $p->get_name(), 'weight' => $p->get_weight(), 'brand' => implode( ',', wp_get_post_terms( $pid, 'product_brand', array( 'fields' => 'names' ) ) ), 'price' => $p->get_regular_price(), 'desc' => $p->get_short_description() ) : array();
};
$map = static function ( callable $change ) use ( $id ): void {
	$data = Profiles::all()[ $id ];
	$change( $data['sources'] );
	Profiles::save( $data );
	// What Spremi on the tab Mapiranje does after a changed mapping.
	Supplier_Page::rewrite( $id );
};
$fetched = static fn() => wp_json_encode( array_map( static fn( $s ) => $s['fetched'] ?? 0, Profiles::state( $id )['sources'] ) );
$events  = static fn( string $event ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = %s", $id, $event ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$age     = static function ( int $seconds ) use ( $keys ): void {
	$mine = $keys();
	cbc_test_recent_edit(
		static function ( array $all ) use ( $mine, $seconds ): array {
			foreach ( $mine as $key ) {
				$all[ $key ]['at'] = time() - $seconds;
			}

			return $all;
		}
	);
};

try {
	echo "== 1. Prvi uvoz: dva poziva, lokalna kopija tek nakon valjanog staginga\n";
	Profiles::save(
		array(
			'id'              => $id,
			'name'            => 'CBC test K876',
			'require_sources' => array( 'catalog' ),
			'sources'         => array(
				array( 'id' => 'catalog', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://k876.example.com/catalog.xml', 'format' => 'xml', 'record' => '/items/item', 'min_interval' => 3600, 'fields' => array( 'sku' => 'key', 'name' => 'name' ) ),
				array( 'id' => 'prices', 'role' => 'price_stock', 'transport' => 'http', 'url' => 'https://k876.example.com/prices.xml', 'format' => 'xml', 'record' => '/list/item', 'min_interval' => 3600, 'fields' => array( 'sku' => '@key', 'cost' => '@sp', 'stock' => '@q', 'category_path' => '@grupa' ) ),
			),
		)
	);
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_default( 0.2 );
	$rules->save();
	$serve = array( 'catalog' => $catalog( $items ), 'prices' => $prices( $items ) );
	$check( 'Puni uvoz', 200, $press( 'full' ) );
	$check( 'pozivi dobavljaču; proizvodi; obje kopije spremljene', '2/4/da', $calls . '/' . $ours() . '/' . $yn( '-' !== $kept( 'catalog' ) && '-' !== $kept( 'prices' ) ) );
	$check( 'mapiranje izvora zapamćeno (nijedan izvor nije zastario)', '-', implode( ',', Fetcher::stale( Profiles::get( $id ) ) ) ?: '-' );
	$first = $fetched();
	$good  = array( 'catalog' => $kept( 'catalog' ), 'prices' => $kept( 'prices' ) );

	echo "== 2. Novo mapiranje dok dobavljač još ne dopušta dohvat: Puni uvoz\n";
	sleep( 1 );
	$map( static function ( array &$s ): void {
		$s[0]['fields']['weight']            = array( 'path' => 'mass', 'unit' => 'mass/@uom' );
		$s[0]['fields']['short_description'] = 'opis';
	} );
	$check( 'katalog zastario nakon spremanja mapiranja', 'catalog', implode( ',', Fetcher::stale( Profiles::get( $id ) ) ) );
	$check( 'Puni uvoz', 200, $press( 'full' ) );
	$check( 'bez novog poziva; težina (g → kg) i kratki opis upisani u WooCommerce', '2/1.5/Opis 1', $calls . '/' . $product( 1 )['weight'] . '/' . $product( 1 )['desc'] );
	$check( 'vrijeme posljednjeg stvarnog dohvata nepromijenjeno; zapis o lokalnoj obradi', $first . '/1', $fetched() . '/' . $events( 'read_kept' ) );
	$check( 'lokalna kopija ista (lokalna obrada je ne prepisuje)', $good['catalog'], $kept( 'catalog' ) );

	echo "== 3. Mapiranje drugog izvora: gumb Sadržaj kataloga čita i cjenik lokalno\n";
	$map( static function ( array &$s ): void {
		$s[1]['fields']['brand'] = '@mark';
	} );
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$check( 'bez poziva; brend s cjenika upisan', '2/Marka 2', $calls . '/' . $product( 2 )['brand'] );

	echo "== 4. Cijene i zalihe ne pišu sadržaj; Sadržaj kataloga ga piše\n";
	$map( static function ( array &$s ): void {
		$s[0]['fields']['name'] = 'name2';
	} );
	$price = $product( 3 )['price'];
	$serve['prices'] = $prices( $items );
	$check( 'Cijene i zalihe', 200, $press( 'offer' ) );
	$check( 'naziv u trgovini ostaje, staging već ima novi (pročitan lokalno), cijena ista, bez poziva', 'CBC test K876 3/CBC test K876 3 novi naziv/' . $price . '/2', $product( 3 )['name'] . '/' . ( json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, 'CBC-TEST-K876-3' ) ), true )['name'] ?? '-' ) . '/' . $product( 3 )['price'] . '/' . $calls );
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$check( 'novi naziv u trgovini', 'CBC test K876 3 novi naziv', $product( 3 )['name'] );

	echo "== 4b. Uklonjeno mapiranje: polje izlazi iz staginga, vrijednost u trgovini ostaje\n";
	$map( static function ( array &$s ): void {
		unset( $s[0]['fields']['weight'] );
	} );
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$row = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, 'CBC-TEST-K876-1' ) ), true );
	$check( 'bez poziva; staging bez težine; težina u trgovini ostaje (nemapirano se ne dira)', '2/ne/1.5', $calls . '/' . $yn( isset( $row['weight'] ) ) . '/' . $product( 1 )['weight'] );
	$map( static function ( array &$s ): void {
		$s[0]['fields']['weight'] = array( 'path' => 'mass', 'unit' => 'mass/@uom' );
	} );
	$check( 'Sadržaj kataloga (težina ponovno mapirana)', 200, $press( 'content' ) );
	echo "== 4c. wp cbc fetch --file: datoteka operatera nije dohvat od dobavljača\n";
	$given = wp_tempnam( 'k876' );
	file_put_contents( $given, str_replace( 'Opis 1<', 'Opis iz datoteke<', $catalog( $items ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$was    = $fetched();
	$limit  = wp_json_encode( array_map( static fn( $k ) => get_option( 'cbc_recent' )[ $k ]['at'] ?? 0, $keys() ) );
	$before_calls = $calls;
	( new Fetcher() )->run( Profiles::get( $id ), 'catalog', false, array( 'catalog' => $given ) );
	wp_delete_file( $given );
	$row = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, 'CBC-TEST-K876-1' ) ), true );
	$check( 'datoteka obrađena (staging); bez poziva; vrijeme dohvata i ograničenje poziva isti; zapis read_file', 'Opis iz datoteke/0/' . $was . '/' . $limit . '/1', ( $row['short_description'] ?? '-' ) . '/' . ( $calls - $before_calls ) . '/' . $fetched() . '/' . wp_json_encode( array_map( static fn( $k ) => get_option( 'cbc_recent' )[ $k ]['at'] ?? 0, $keys() ) ) . '/' . $events( 'read_file' ) );
	$check( 'staging opet ima težinu', 'da', $yn( isset( json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, 'CBC-TEST-K876-1' ) ), true )['weight'] ) ) );

	echo "== 5. Bez lokalne kopije: jasna poruka, ništa se ne mijenja\n";
	wp_delete_file( Certs::dir() . '/feed-' . $keys()['catalog'] . '.bin' );
	$map( static function ( array &$s ): void {
		$s[0]['fields']['name'] = 'name';
	} );
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$alert = (string) ( Alerts::all()[ $id ]['mapping']['message'] ?? '' );
	$check( 'upozorenje kaže zašto se čeka dohvat i kada; naziv ostaje; bez poziva', 'da/da/CBC test K876 3 novi naziv/2', $yn( str_contains( $alert, 'lokalna kopija' ) ) . '/' . $yn( str_contains( $alert, 'Novi dohvat moguć je oko' ) ) . '/' . $product( 3 )['name'] . '/' . $calls );

	echo "== 6. Dohvat nakon intervala: kopija se obnavlja, upozorenje nestaje\n";
	$age( 7200 );
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$check( 'jedan poziv (katalog); stari naziv vraćen; upozorenje uklonjeno; kopija kataloga postoji', '3/CBC test K876 3/ne/da', $calls . '/' . $product( 3 )['name'] . '/' . $yn( isset( Alerts::all()[ $id ]['mapping'] ) ) . '/' . $yn( '-' !== $kept( 'catalog' ) ) );
	$check( 'vrijeme dohvata kataloga osvježeno', 'da', $yn( json_decode( $fetched(), true )['catalog'] > json_decode( $first, true )['catalog'] ) );

	echo "== 7. \"Nije promijenjeno\" (304) uz novo mapiranje: obrada lokalne kopije\n";
	$map( static function ( array &$s ): void {
		$s[0]['fields']['name'] = 'name2';
	} );
	$age( 7200 );
	$code = 304;
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$code = 200;
	$check( 'poziv je otišao (304); novi naziv iz lokalne kopije', '4/CBC test K876 3 novi naziv', $calls . '/' . $product( 3 )['name'] );

	echo "== 8. Neuspješan ili sumnjiv dohvat ne prebrisuje posljednju valjanu kopiju\n";
	$valid = $kept( 'catalog' );
	$age( 7200 );
	$code = 500;
	$press( 'content' );
	$code = 200;
	$check( 'greška 500: kopija ista, naziv ostaje', $valid . '/CBC test K876 3 novi naziv', $kept( 'catalog' ) . '/' . $product( 3 )['name'] );
	$age( 7200 );
	$serve['catalog'] = substr( $catalog( $items ), 0, 300 );
	$press( 'content' );
	$check( 'prekinuta datoteka (oštećen XML, odgovor 200): kopija ista, naziv ostaje', $valid . '/CBC test K876 3 novi naziv', $kept( 'catalog' ) . '/' . $product( 3 )['name'] );
	$serve['catalog'] = $catalog( $items );
	$age( 7200 );
	$serve['catalog'] = $catalog( array( 1 ) );
	$press( 'content' );
	$check( 'pad broja zapisa (4 → 1): izvor blokiran, kopija ista, proizvodi ostaju', 'count_drop/' . $valid . '/4', ( Profiles::state( $id )['sources']['catalog']['blocked'] ?? '' ) . '/' . $kept( 'catalog' ) . '/' . count( array_filter( $items, static fn( $i ) => 'publish' === get_post_status( (int) wc_get_product_id_by_sku( "CBC-TEST-K876-{$i}" ) ) ) ) );
	$serve['catalog'] = $catalog( $items );

	echo "== 9. Jedna kopija po izvoru; kopije izvora kojih više nema brišu se nakon dana\n";
	$orphan = Certs::dir() . '/feed-k876orphan.bin';
	file_put_contents( $orphan, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	touch( $orphan, time() - 2 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	$mine = Certs::dir() . '/feed-' . $keys()['prices'] . '.bin';
	touch( $mine, time() - 2 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	$age( 7200 );
	// Content fetches the catalog only: its new kept download clears the folder, the price list's stays two days old.
	$check( 'Sadržaj kataloga', 200, $press( 'content' ) );
	$check( 'tuđa stara kopija obrisana; kopija cjenika stara dva dana ostaje; po izvoru jedna datoteka', 'ne/da/2', $yn( is_file( $orphan ) ) . '/' . $yn( is_file( $mine ) ) . '/' . count( array_filter( array_map( static fn( $k ) => is_file( Certs::dir() . "/feed-{$k}.bin" ), $keys() ) ) ) );
	$check( 'stara kopija: obrada je čita, proba (najviše dan) ne', 'da/ne', $yn( '-' !== $kept( 'prices', 0 ) ) . '/' . $yn( '-' !== $kept( 'prices' ) ) );

	echo "== 10. Spremljeno mapiranje: lokalna obrada odmah (Cycle::refresh), bez poziva\n";
	// The queue runs here, in this process; cbc_recent is read from the database, not a cache.
	add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
	$recent_db = static fn() => wp_json_encode( array_intersect_key( (array) maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_recent'" ) ), array_flip( $keys() ) ) );
	$plan      = static fn() => wp_json_encode( array( array_map( static fn( $k ) => array_intersect_key( Scheduler::state( $id )[ $k ], array_flip( array( 'fetched', 'planned', 'last', 'failures' ) ) ), Scheduler::KINDS ), array_map( static fn( $k ) => Scheduler::pending( $id, $k ), Scheduler::KINDS ) ) );
	// A regular cycle planned an hour ahead: its time and task must stay as they are.
	Scheduler::at( $id, 'offer', time() + HOUR_IN_SECONDS );
	$was       = array( $recent_db(), $fetched(), $plan(), $calls, $events( 'read_kept' ) );
	$data      = Profiles::all()[ $id ];
	$data['sources'][1]['fields']['ean'] = '@ean';
	Profiles::save( $data );
	Cycle::refresh( $id );
	$queued = as_has_scheduled_action( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
	as_unschedule_all_actions( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
	Cycle::local( $id );
	$check( 'zadatak u redu; cjenik obrađen iz lokalne kopije; više nije zastario', 'da/' . ( $was[4] + 1 ) . '/-', $yn( $queued ) . '/' . $events( 'read_kept' ) . '/' . ( implode( ',', Fetcher::stale( Profiles::get( $id ) ) ) ?: '-' ) );
	$check( 'bez poziva dobavljaču', $was[3], $calls );
	$check( 'zapisi cbc_recent izvora nepromijenjeni (iz baze)', $was[0], $recent_db() );
	$check( 'vrijeme posljednjeg stvarnog dohvata nepromijenjeno', $was[1], $fetched() );
	$check( 'raspored nepromijenjen (zadnji, planirani, zadaci)', $was[2], $plan() );
} finally {
	$removed = $clean();
	// The test's calls only, from what is in the database now: the real sources' records are not written.
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	printf( "      uklonjeno: dobavljač %s, %d proizvoda, staging, veze, log, zadaci, lokalne kopije\n", $id, $removed );
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_diff_key( (array) $profiles, array( $id => 1 ) ) ) ), md5( serialize( array_diff_key( (array) get_option( 'cbc_profiles' ), array( $id => 1 ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k876.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
