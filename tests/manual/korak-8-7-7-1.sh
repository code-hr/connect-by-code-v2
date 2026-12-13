#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.1 (potpuni dohvat i analiza izvora pri povezivanju): svaki izvor se
# preuzima i analizira u cijelosti u pozadini (Action Scheduler, nastavak po zadacima), bez rezanja
# na 50 MB i 60 s; točan broj zapisa, svi ključevi, kategorije, brendovi i vrijednosti zalihe, i kad
# se pojave tek u zadnjem zapisu; neuspješan, prekinut, zastao, prevelik ili neispravan dohvat je
# greška i ne mijenja zadržanu kopiju; cijeli feed postaje zadržana kopija (Recent) iz koje kreće prvi
# uvoz i lokalna ponovna obrada, bez novog poziva; stari djelomično pročitan nacrt nikad nije potpun.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-1.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-1.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog stvarnog
# dobavljača: feedove (šifre CBC-TEST-K8771-*) poslužuje lokalni `php -S` (velik XML od preko 50 MB,
# spori CSV od preko 60 s, prekinut, zastao, veći od 1 GB, neispravan), koji broji zahtjeve. Nacrti,
# dobavljači test-k8771-*, staging, log, zapisi poziva i zadržane kopije (u privremenoj mapi testa)
# uklanjaju se na kraju; proizvodi i veze pravih dobavljača i nacrti korisnika uspoređuju se prije i
# poslije, a postojeći nacrti se samo čitaju. Mjeri trajanje, veličinu datoteke i najveću memoriju.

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

WORK="$(mktemp -d -t cbc-korak8771)"
PORT=10487
STARTED=$(date +%s)
mkdir -p "$WORK/www"

# Feeds: files in www/, served whole with their length; a few names behave otherwise (see below).
cat > "$WORK/router.php" <<'ROUTER'
<?php
$name = basename( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
file_put_contents( __DIR__ . '/hits.log', $name . "\n", FILE_APPEND );
set_time_limit( 0 );
while ( ob_get_level() ) {
	ob_end_flush();
}

// Over 60 s: 70 parts a second apart, no length (the size is not known ahead).
if ( 'slow.csv' === $name ) {
	header( 'Content-Type: text/csv' );
	$lines = file( __DIR__ . '/www/slow.csv' );
	foreach ( array_chunk( $lines, (int) ceil( count( $lines ) / 70 ) ) as $i => $part ) {
		$i && sleep( 1 );
		echo implode( '', $part );
		flush();
	}
	exit;
}

// Paced: its length first, then five parts a second apart (the bar shows a real share).
if ( 'paced.xml' === $name ) {
	$body = file_get_contents( __DIR__ . '/www/mid.xml' );
	header( 'Content-Type: application/xml' );
	header( 'Content-Length: ' . strlen( $body ) );
	foreach ( str_split( $body, (int) ceil( strlen( $body ) / 5 ) ) as $i => $part ) {
		$i && sleep( 1 );
		echo $part;
		flush();
	}
	exit;
}

// Cut: the length of the whole file, then a third of it and the connection ends.
if ( 'cut.xml' === $name || ( 'swap.xml' === $name && is_file( __DIR__ . '/swap.cut' ) ) ) {
	$body = file_get_contents( __DIR__ . '/www/' . ( 'cut.xml' === $name ? 'cut.xml' : 'swap.xml' ) );
	header( 'Content-Type: application/xml' );
	header( 'Content-Length: ' . strlen( $body ) );
	echo substr( $body, 0, (int) ( strlen( $body ) / 3 ) );
	flush();
	exit;
}

// Stalls: a little, then nothing for 40 s.
if ( 'stall.xml' === $name ) {
	header( 'Content-Type: application/xml' );
	echo '<items><item><sifra>CBC-TEST-K8771-S1</sifra>';
	flush();
	sleep( 40 );
	exit;
}

// Over the 1 GB safety limit, no length.
if ( 'huge.xml' === $name ) {
	header( 'Content-Type: application/xml' );
	$chunk = str_repeat( ' ', 1024 * 1024 );
	echo '<items>';
	for ( $i = 0; $i < 1030; $i++ ) {
		echo $chunk;
		flush();
	}
	exit;
}

$file = __DIR__ . '/www/' . $name;
if ( ! is_file( $file ) ) {
	http_response_code( 404 );
	exit;
}
header( 'Content-Type: ' . ( array( 'xml' => 'application/xml', 'json' => 'application/json', 'csv' => 'text/csv' )[ pathinfo( $file, PATHINFO_EXTENSION ) ] ?? 'text/plain' ) );
header( 'Content-Length: ' . filesize( $file ) );
$in = fopen( $file, 'rb' );
while ( ! feof( $in ) ) {
	echo fread( $in, 1024 * 1024 );
	flush();
}
ROUTER
: > "$WORK/hits.log"

if lsof -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
	echo "FAIL  port $PORT je zauzet" >&2
	exit 2
fi
php -S "localhost:$PORT" "$WORK/router.php" >/dev/null 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null; wait $SERVER 2>/dev/null; rm -rf "$WORK"' EXIT
sleep 1

cat > "$WORK/k8771.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Crypto;

global $wpdb;

[ $work, $port, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';
require_once CBC_PATH . 'tests/private-dir.php';
cbc_test_private_dir( "{$work}/private" );

// A host's usual memory limit, so the task's memory budget (Budget, 70 %) holds as on a shop.
ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed

$links = $wpdb->prefix . 'cbc_links';
$base  = "http://localhost:{$port}/";
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$measure = static fn( string $what, array $m ) => printf( "      MJERENJE %s: %s\n", $what, implode( ', ', array_map( static fn( $k, $v ) => "{$k} {$v}", array_keys( $m ), $m ) ) );
$admin   = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$mb      = static fn( int $bytes ) => number_format( $bytes / MB_IN_BYTES, 1, ',', '.' ) . ' MB';
$hits    = static fn( string $file ) => count( array_filter( file( "{$work}/hits.log", FILE_IGNORE_NEW_LINES ) ?: array(), static fn( $l ) => $l === $file ) );
$yn      = static fn( $v ) => $v ? 'da' : 'ne';
$real    = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ), count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$drafts_of_users = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value NOT LIKE '%test-k8771%' ORDER BY option_name", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$ours    = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k8771-' ) ) );
$tokens  = array();
$keys    = array();

// A custom supplier of one source as the wizard builds it (Source_Edit through Wizard::start()).
$source = static fn( string $file, array $more = array() ) => array_merge(
	array(
		'id'           => 'feed',
		'name'         => '',
		'role'         => 'catalog',
		'transport'    => 'http',
		'url'          => $base . $file,
		'auth'         => array(),
		'min_interval' => 0,
		'timeout'      => 120,
		'format'       => '',
		'record'       => '',
	),
	$more
);
$profile = static fn( string $id, array $sources ) => array( 'id' => $id, 'name' => 'CBC test K8771 ' . $id, 'vars' => array(), 'sources' => $sources );
$start   = static function ( array $data ) use ( $admin, &$tokens, &$keys ): string {
	wp_set_current_user( $admin );
	$token    = Probe::start( $data, array(), true, array( 'built' => array_column( $data['sources'], 'id' ) ) );
	$tokens[] = $token;
	$p        = Profile::from_array( array_merge( $data, array( 'sources' => array_map( static fn( $s ) => $s + array( 'fields' => array( 'sku' => '-' ) ), $data['sources'] ) ) ) );

	foreach ( $p->sources as $s ) {
		$keys[] = Recent::key( $s, $p );
	}

	return $token;
};
// The probe's tasks one after another, as Action Scheduler runs them: tasks, seconds, peak memory of a task.
$run = static function ( string $token, int $slice = 0 ): array {
	$tasks = 0;
	$peak  = 0;
	$time  = microtime( true );

	while ( $tasks < 2000 && as_next_scheduled_action( Probe::HOOK, array( $token ) ) ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );

		// A host's max_execution_time: Budget gives a task half of it.
		set_time_limit( $slice ? 2 * $slice : 0 );
		function_exists( 'memory_reset_peak_usage' ) && memory_reset_peak_usage();
		Probe::handle( $token );
		$peak = max( $peak, memory_get_peak_usage() );
		++$tasks;
	}

	set_time_limit( 0 );

	return array(
		'tasks'   => $tasks,
		'seconds' => round( microtime( true ) - $time, 1 ),
		'peak'    => $peak,
	);
};
$draft = static fn( string $token ) => (array) get_transient( Probe::DRAFT . $token );
$kept  = static function ( string $key ): string {
	$copy = Recent::kept( $key, 0 );
	$md5  = $copy ? md5_file( $copy->file ) : '';
	$copy && $copy->cleanup();

	return $md5;
};
$clean = static function () use ( $wpdb, $ours, &$tokens, &$keys, $admin ): void {
	wp_set_current_user( $admin );
	foreach ( $tokens as $token ) {
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		delete_option( 'cbc_progress_probe_' . $token );
	}
	foreach ( $ours() as $id ) {
		cbc_test_forget_calls( $id );
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k8771-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	cbc_test_recent_forget( $keys );
	// Drafts of an interrupted run (tokens not known any more): only ours, by their profile.
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8771%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$token = substr( $name, strlen( '_transient_' . Probe::DRAFT ) );
		$d     = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	}
};

if ( $ours() || $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8771%'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen ostatak prethodnog pokretanja\n";
}

$before   = $real();
$users    = $drafts_of_users();
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;

// The feeds. Big: over 50 MB; a key (posljednji), a category, a brand and a stock value only on its last record.
$n   = 400000;
$out = fopen( "{$work}/www/big.xml", 'wb' );
fwrite( $out, '<?xml version="1.0" encoding="UTF-8"?><katalog><artikli>' );
$text = str_repeat( 'Opis proizvoda s dovoljno teksta da feed bude velik kao stvarni katalog. ', 9 );
for ( $i = 1; $i <= $n; $i++ ) {
	$last = $n === $i;
	fwrite( $out, '<artikl><sifra>CBC-TEST-K8771-' . $i . '</sifra><naziv>CBC test K8771 ' . $i . '</naziv><proizvodjac>' . ( $last ? 'ZadnjiBrend' : 'Brend ' . ( $i % 40 ) ) . '</proizvodjac><kategorija>' . ( $last ? 'Zadnja kategorija' : 'Kategorija ' . ( $i % 25 ) ) . '</kategorija><cijena>' . ( 10 + $i % 90 ) . '.50</cijena><kolicina>' . ( $last ? 'Na upit' : $i % 7 ) . '</kolicina><opis>' . $text . $i . '</opis>' . ( $last ? '<posljednji>samo ovdje</posljednji>' : '' ) . '</artikl>' );
}
fwrite( $out, '</artikli></katalog>' );
fclose( $out );
$big = filesize( "{$work}/www/big.xml" );

// Slow: a CSV of 700 rows sent over 70 s; its last row has a column of its own.
$csv = "sifra;naziv;cijena;kolicina;kategorija;proizvodjac;napomena\n";
for ( $i = 1; $i <= 700; $i++ ) {
	$csv .= 'CBC-TEST-K8771-C' . $i . ';CBC test K8771 C' . $i . ';' . ( 5 + $i % 9 ) . ',00;' . ( 700 === $i ? 'Uskoro' : $i % 4 ) . ';' . ( 700 === $i ? 'Zadnja CSV' : 'CSV ' . ( $i % 5 ) ) . ';' . ( 700 === $i ? 'ZadnjiCSV' : 'CSVBrend' ) . ';' . ( 700 === $i ? 'samo ovdje' : '' ) . "\n";
}
file_put_contents( "{$work}/www/slow.csv", $csv );

// JSON: a key only on the last record.
$items = array();
for ( $i = 1; $i <= 300; $i++ ) {
	$items[] = array( 'sku' => 'CBC-TEST-K8771-J' . $i, 'name' => 'CBC test K8771 J' . $i, 'price' => 3 + $i % 5, 'stock' => $i % 3 ) + ( 300 === $i ? array( 'posljednji' => 'samo ovdje' ) : array() );
}
file_put_contents( "{$work}/www/last.json", (string) wp_json_encode( array( 'products' => $items ) ) );

// Medium: the first import and the local reprocessing.
$mid = '<items>';
for ( $i = 1; $i <= 2000; $i++ ) {
	$mid .= '<item><sifra>CBC-TEST-K8771-M' . $i . '</sifra><naziv>CBC test K8771 M' . $i . '</naziv><cijena>' . ( 10 + $i % 50 ) . '.00</cijena><kolicina>' . ( $i % 5 ) . '</kolicina><kategorija>M ' . ( $i % 10 ) . '</kategorija></item>';
}
file_put_contents( "{$work}/www/mid.xml", $mid . '</items>' );
file_put_contents( "{$work}/www/cut.xml", $mid . '</items>' );
file_put_contents( "{$work}/www/swap.xml", $mid . '</items>' );
// Not a feed: a record cut off in the middle (a broken file), and a page with no records.
file_put_contents( "{$work}/www/broken.xml", substr( $mid, 0, 50000 ) );
file_put_contents( "{$work}/www/page.xml", '<html><body><p>Prijava</p></body></html>' );
file_put_contents( "{$work}/www/none.xml", '<?xml version="1.0"?><artikli></artikli>' );

$field = static fn( array $d, string $path ) => in_array( $path, array_column( (array) ( $d['probe']['sources']['feed']['fields'] ?? array() ), 'path' ), true );
$cat   = static fn( array $d, string $name ) => in_array( $name, array_map( static fn( $c ) => end( $c['path'] ), (array) ( $d['probe']['sources']['feed']['categories'] ?? array() ) ), true );
$brand = static fn( array $d, string $name ) => in_array( $name, array_map( static fn( $c ) => $c['path'][0], (array) ( $d['probe']['sources']['feed']['brands'] ?? array() ) ), true );
$value = static fn( array $d, string $key, string $v ) => (int) ( $d['probe']['sources']['feed']['values'][ $key ]['values'][ $v ] ?? $d['probe']['sources']['feed']['values'][ $key ]['special'][ $v ] ?? 0 );

try {
	echo "== 1. Feed veći od 50 MB: cijeli, u pozadini po zadacima\n";
	$token = $start( $profile( 'test-k8771-big', array( $source( 'big.xml' ) ) ) );
	$m = $run( $token, 10 );
	$d = $draft( $token );
	$measure( 'XML ' . $n . ' zapisa', array( 'datoteka' => $mb( $big ), 'trajanje' => $m['seconds'] . ' s', 'zadataka' => $m['tasks'], 'najviše memorije u zadatku' => $mb( $m['peak'] ) ) );
	$check( 'datoteka veća od 50 MB, proba gotova bez greške', 'da/done', $yn( $big > 50 * MB_IN_BYTES ) . '/' . $d['probe']['status'] . $d['probe']['message'] );
	$check( 'preuzeta cijela datoteka (veličina kao na poslužitelju), jednim pozivom', $big . '/1', filesize( (string) $d['files']['feed'] ) . '/' . $hits( 'big.xml' ) );
	$check( 'točan broj zapisa (ne „najmanje”), izvor potpuno pročitan', $n . '/da', ( $d['probe']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( ! empty( $d['probe']['sources']['feed']['complete'] ) ) );
	$check( 'analiza u više zadataka (nastavak po zadacima, ne jednim dugim)', 'da', $yn( $m['tasks'] > 1 ) );
	$check( 'ključ samo u zadnjem zapisu je među ključevima', 'da', $yn( $field( $d, 'posljednji' ) ) );
	$check( 'kategorija i brend samo u zadnjem zapisu su u popisima', 'da/da', $yn( $cat( $d, 'Zadnja kategorija' ) ) . '/' . $yn( $brand( $d, 'ZadnjiBrend' ) ) );
	$check( 'vrijednost zalihe samo u zadnjem zapisu („Na upit”: 1)', '1', $value( $d, 'kolicina', 'Na upit' ) );
	$check( 'sve kategorije i svi brendovi (26 / 41)', '26/41', count( array_filter( $d['probe']['sources']['feed']['categories'] ?? array(), static fn( $c ) => 1 === count( $c['path'] ) ) ) . '/' . count( array_filter( $d['probe']['sources']['feed']['brands'] ?? array(), static fn( $c ) => 1 === count( $c['path'] ) ) ) );
	$check( 'memorija zadatka ograničena (ispod 128 MB uz feed od ' . $mb( $big ) . ')', 'da', $yn( $m['peak'] < 128 * MB_IN_BYTES ) );
	$check( 'memorija ne raste s veličinom feeda (manje od četvrtine datoteke)', 'da', $yn( $m['peak'] < $big / 4 ) );
	$p     = Profile::from_array( array_merge( $d['profile'] ) );
	$check( 'cijeli feed je zadržana kopija (Recent) za prvi uvoz', md5_file( "{$work}/www/big.xml" ), $kept( Recent::key( $p->sources[0], $p ) ) );
	$poll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
	$check( 'popis izvora: točan broj zapisa, bez „najmanje”', 'da/ne', $yn( str_contains( (string) ( $poll['list'] ?? '' ), number_format_i18n( $n ) ) ) . '/' . $yn( str_contains( (string) ( $poll['list'] ?? '' ), 'najmanje' ) ) );
	// The whole feed has a stock value no rule covers (Na upit, on its last record only): the form asks for one.
	$form = cbc_test_field_map( (string) $poll['map'] );
	$bare = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $form ) ), $admin, true );
	$check( 'vrijednost zalihe iz zadnjeg zapisa traži pravilo prije nastavka', '400/da', $bare['status'] . '/' . $yn( str_contains( (string) ( $bare['json']['data']['message'] ?? '' ), 'Na upit' ) ) );
	$post = cbc_test_field_map_post( $form, array( 'feed' => array( 'stock' => array( 'mode' => 'quantity', 'rules' => array( array( 'op' => '=', 'value' => 'Na upit', 'status' => 'onbackorder' ) ) ) ) ) );
	$time = microtime( true );
	$r    = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $post ), $admin, true );
	$measure( 'Nastavi s pravilom zalihe (ponovno čitanje iz lokalne datoteke)', array( 'trajanje' => round( microtime( true ) - $time, 1 ) . ' s' ) );
	$check( 'Nastavi s pravilom zalihe: kategorije s dostupnošću iz lokalne datoteke, bez poziva', '200/' . $n . '/1', $r['status'] . ( $r['json']['data']['message'] ?? '' ) . '/' . ( $r['json']['data']['sources']['feed']['records'] ?? 0 ) . '/' . $hits( 'big.xml' ) );
	$time  = microtime( true );
	$again = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $post ), $admin, true, 3 );
	$check( 'isto mapiranje ponovno (Nazad pa Nastavi): odmah, bez čitanja', '200/' . $n . '/ne', $again['status'] . '/' . ( $again['json']['data']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( as_next_scheduled_action( Probe::HOOK, array( $token ) ) ) );
	$measure( 'isto mapiranje ponovno', array( 'trajanje' => round( microtime( true ) - $time, 2 ) . ' s' ) );
	$d = $draft( $token );
	$probe_files = array_merge( array_values( $d['files'] ), array_values( $d['sets'] ?? array() ) );
	Probe::forget( $token, $d );
	$check( 'odustajanje od nacrta briše njegove privremene datoteke', '0', count( array_filter( $probe_files, 'file_exists' ) ) );

	echo "== 2. Preuzimanje dulje od 60 s (CSV bez poznate veličine)\n";
	$token = $start( $profile( 'test-k8771-slow', array( $source( 'slow.csv' ) ) ) );
	$m     = $run( $token );
	$d     = $draft( $token );
	$measure( 'CSV 700 zapisa', array( 'datoteka' => $mb( strlen( $csv ) ), 'trajanje' => $m['seconds'] . ' s', 'zadataka' => $m['tasks'], 'najviše memorije u zadatku' => $mb( $m['peak'] ) ) );
	$check( 'trajalo dulje od 60 s i uspjelo (nije prekinuto na 60 s)', 'da/done', $yn( $m['seconds'] > 60 ) . '/' . $d['probe']['status'] . $d['probe']['message'] );
	$check( 'CSV: točan broj, ključ, kategorija, brend i vrijednost zalihe iz zadnjeg retka', '700/da/da/da/1', ( $d['probe']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( $field( $d, 'napomena' ) && 'samo ovdje' === ( current( array_filter( $d['probe']['sources']['feed']['fields'], static fn( $f ) => 'napomena' === $f['path'] ) )['examples'][0] ?? '' ) ) . '/' . $yn( $cat( $d, 'Zadnja CSV' ) ) . '/' . $yn( $brand( $d, 'ZadnjiCSV' ) ) . '/' . $value( $d, 'kolicina', 'Uskoro' ) );

	echo "== 2b. Napredak preuzimanja s poznatom veličinom\n";
	$token = $start( $profile( 'test-k8771-paced', array( $source( 'paced.xml' ) ) ) );
	$seen  = array();
	// What the bar is given while downloading (saved at most once a second): bytes of the known whole.
	$watch = static function ( $new ) use ( &$seen ) {
		if ( is_array( $new ) && 'download' === ( $new['phase'] ?? '' ) && $new['done'] > 0 ) {
			$seen[] = array( $new['done'], $new['total'] );
		}

		return $new;
	};
	add_filter( 'pre_update_option_cbc_progress_probe_' . $token, $watch );
	$run( $token );
	remove_filter( 'pre_update_option_cbc_progress_probe_' . $token, $watch );
	$size = strlen( (string) file_get_contents( "{$work}/www/mid.xml" ) );
	$check( 'napredak: preuzeti bajtovi rastu, ukupna veličina poznata (stvarni postotak, ne izmišljen)', 'da/da/' . $size, $yn( count( $seen ) > 1 ) . '/' . $yn( array_column( $seen, 0 ) === array_values( array_unique( array_column( $seen, 0 ) ) ) ) . '/' . ( $seen ? max( array_column( $seen, 1 ) ) : 0 ) );
	$measure( 'napredak preuzimanja', array( 'spremljenih koraka' => count( $seen ), 'postoci' => implode( ' ', array_map( static fn( $s ) => (int) floor( 100 * $s[0] / max( 1, $s[1] ) ) . ' %', $seen ) ) ) );

	echo "== 3. JSON: ključ samo u zadnjem zapisu\n";
	$token = $start( $profile( 'test-k8771-json', array( $source( 'last.json' ) ) ) );
	$run( $token );
	$d = $draft( $token );
	$check( 'JSON: točan broj zapisa, ključ iz zadnjeg zapisa', 'done/300/da', $d['probe']['status'] . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( $field( $d, 'posljednji' ) ) );

	echo "== 4. Neuspješni dohvati nisu uspjeh i ne mijenjaju zadržanu kopiju\n";
	$fail = static function ( string $file, array $more = array() ) use ( $start, $profile, $source, $run, $draft ): array {
		$token = $start( $profile( 'test-k8771-fail', array( $source( $file, $more ) ) ) );
		$m     = $run( $token );
		$d     = $draft( $token );

		return array( $d['probe']['status'], (string) $d['probe']['message'], (string) ( $d['errors']['feed'] ?? '' ), $m['seconds'], array_filter( (array) $d['files'], 'file_exists' ) );
	};
	[ $status, $message, $row ] = $fail( 'missing.xml' );
	$check( 'nepostojeća datoteka (HTTP 404): greška, nije uspjeh; razlog i u retku izvora', 'failed/da/da', $status . '/' . $yn( str_contains( $message, '404' ) ) . '/' . $yn( str_contains( $row, '404' ) ) );
	[ $status, $message, , , $files ] = $fail( 'cut.xml' );
	$check( 'prekinuto preuzimanje: greška, bez datoteke', 'failed/0', $status . '/' . count( $files ) );
	[ $status, $message, , $seconds ] = $fail( 'stall.xml', array( 'timeout' => 5 ) );
	$check( 'zastoj veze (5 s bez podataka): greška s razlogom, prije 40 s', 'failed/da/da', $status . '/' . $yn( str_contains( $message, 'nije poslao podatke' ) ) . '/' . $yn( $seconds < 30 ) );
	$measure( 'zastoj', array( 'trajanje do greške' => $seconds . ' s' ) );
	[ $status, $message, , $seconds, $files ] = $fail( 'huge.xml' );
	$check( 'veće od sigurnosnog ograničenja (1 GB): jasna greška, privremena datoteka obrisana', 'failed/da/0', $status . '/' . $yn( str_contains( $message, 'sigurnosnog ograničenja' ) ) . '/' . count( $files ) );
	$measure( 'iznad 1 GB', array( 'trajanje do greške' => $seconds . ' s' ) );
	[ $status, $message ] = $fail( 'broken.xml' );
	$check( 'neispravna datoteka (zapis odrezan u sredini): greška, nije uspjeh', 'failed/da', $status . '/' . $yn( '' !== $message ) );
	[ $status, $message ] = $fail( 'page.xml' );
	$check( 'HTML stranica umjesto feeda (npr. prijava): jasna greška', 'failed/da', $status . '/' . $yn( str_contains( $message, 'HTML stranicu' ) ) );
	[ $status, $message ] = $fail( 'none.xml' );
	$check( 'valjan XML bez zapisa proizvoda: jasna greška', 'failed/da', $status . '/' . $yn( str_contains( $message, 'zapis proizvoda' ) ) );

	// A valid download kept, then the same source cut: the kept copy stays.
	$token = $start( $profile( 'test-k8771-swap', array( $source( 'swap.xml' ) ) ) );
	$run( $token );
	$d    = $draft( $token );
	$p    = Profile::from_array( $d['profile'] );
	$key  = Recent::key( $p->sources[0], $p );
	$good = $kept( $key );
	touch( "{$work}/swap.cut" );
	$token = $start( $profile( 'test-k8771-swap', array( $source( 'swap.xml' ) ) ) );
	$run( $token );
	unlink( "{$work}/swap.cut" );
	$check( 'valjana kopija zadržana; prekinut novi dohvat istog izvora je ne mijenja', 'done/failed/isto', 'done' === $d['probe']['status'] && $good ? 'done/' . $draft( $token )['probe']['status'] . '/' . ( $kept( $key ) === $good ? 'isto' : 'promijenjeno' ) : 'nema kopije' );

	echo "== 5. Prvi uvoz i lokalna ponovna obrada bez novog poziva\n";
	$token = $start( $profile( 'test-k8771-mid', array( $source( 'mid.xml', array( 'min_interval' => 600 ) ) ) ) );
	$run( $token );
	$calls = $hits( 'mid.xml' );
	$poll  = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
	$map   = cbc_test_field_map( (string) $poll['map'] );
	$post  = cbc_test_field_map_post( $map );
	$r     = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '10', 'mapping' => $post, 'categories' => '[]', 'excluded' => '[]', 'brands' => '[]', 'run' => '' ), $admin, true );
	$check( 'spremanje dobavljača iz čarobnjaka', '200', $r['status'] );
	$time = microtime( true );
	$res  = ( new Fetcher() )->run( Profiles::get( 'test-k8771-mid' ) );
	$check( 'prvi uvoz (staging) iz zadržane kopije: svi zapisi, bez poziva dobavljaču', '2000/0', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k8771-mid'" ) . '/' . ( $hits( 'mid.xml' ) - $calls ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$measure( 'prvi uvoz 2000 zapisa (staging)', array( 'trajanje' => round( microtime( true ) - $time, 1 ) . ' s' ) );
	$data = Profiles::all()['test-k8771-mid'];
	unset( $data['sources'][0]['fields']['category_path'] );
	Profiles::save( $data );
	$stale = Fetcher::stale( Profiles::get( 'test-k8771-mid' ) );
	( new Fetcher() )->run( Profiles::get( 'test-k8771-mid' ), '', false, array(), null, true );
	$check( 'promjena mapiranja: lokalna ponovna obrada iz zadržane kopije, bez poziva', 'feed/0/0', implode( ',', $stale ) . '/' . ( $hits( 'mid.xml' ) - $calls ) . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k8771-mid' AND data LIKE '%category_path%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$token = $start( $profile( 'test-k8771-mid2', array( $source( 'mid.xml', array( 'min_interval' => 600 ) ) ) ) );
	$run( $token );
	$check( 'novi nacrt istog izvora unutar ograničenja poziva: iz zadržane kopije, bez poziva, točan broj', 'done/0/2000', $draft( $token )['probe']['status'] . '/' . ( $hits( 'mid.xml' ) - $calls ) . '/' . ( $draft( $token )['probe']['sources']['feed']['records'] ?? 0 ) );

	echo "== 6. Nacrt s odrezanim uzorkom (prije 8.7.7.1)\n";
	// As the probe left it: a sample cut at 50 MB, read in part ("cut"), the source limited and just called.
	$old   = $profile( 'test-k8771-old', array( $source( 'oldcut.xml', array( 'min_interval' => 3600 ) ) ) );
	$part  = "{$work}/old-sample.xml";
	file_put_contents( $part, substr( $mid, 0, 30000 ) );
	$token = $start( $old );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$d                     = $draft( $token );
	$d['files']['feed']    = $part;
	$d['probe']            = array( 'status' => 'done', 'message' => '', 'sources' => array( 'feed' => array( 'format' => 'xml', 'record' => 'items/item', 'records' => 120, 'cut' => true, 'fields' => array(), 'categories' => array(), 'brands' => array() ) ) );
	Probe::store( $token, $d );
	$p = Profile::from_array( array_merge( $old, array( 'sources' => array( $source( 'oldcut.xml', array( 'min_interval' => 3600, 'fields' => array( 'sku' => '-' ) ) ) ) ) ) );
	Recent::mark( Recent::key( $p->sources[0], $p ), new \ConnectByCode\Source\Fetched( 'ok' ), time() );
	try {
		Probe::scans( $d );
		$as = 'potpun';
	} catch ( \RuntimeException $e ) {
		$as = 'djelomičan';
	}
	$poll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
	$run( $token );
	$d = $draft( $token );
	$check( 'odrezani uzorak nije potpun; ponovni dohvat čeka ograničenje poziva: jasna greška, ne uspjeh', 'djelomičan/queued/failed/da/0', $as . '/' . ( $poll['status'] ?? '' ) . '/' . $d['probe']['status'] . '/' . $yn( str_contains( $d['probe']['message'], 'najviše svakih' ) ) . '/' . $hits( 'oldcut.xml' ) );
	$users_now = $drafts_of_users();
	$asbis     = 0;
	foreach ( $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value NOT LIKE '%test-k8771%'" ) as $raw ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ud = maybe_unserialize( $raw );
		// Only a draft read in part (before 8.7.7.1); a complete one read since then is the whole feed.
		if ( is_array( $ud ) && 'asbis' === ( $ud['profile']['id'] ?? '' ) && ! empty( $ud['probe']['sources'] ) && Probe::partial( $ud ) ) {
			try {
				Probe::scans( $ud );
			} catch ( \RuntimeException $e ) {
				++$asbis;
				continue;
			}
			$asbis = -100;
		}
	}
	echo '      postojećih djelomičnih ASBIS nacrata s uzorkom: ' . max( 0, $asbis ) . "\n";
	$check( 'postojeći ASBIS nacrt (samo čitanje): nije potpun, ne prolazi kao cijeli feed', 'da', $yn( $asbis >= 0 ) );
	$check( 'nacrti korisnika nepromijenjeni (samo čitani)', $users, $users_now );
} finally {
	$clean();
	echo "      uklonjeno: nacrti, dobavljači test-k8771-*, staging, log, zapisi poziva\n";
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
	$check( 'nacrti korisnika nepromijenjeni', $users, $drafts_of_users() );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k8771.php" "$WORK" "$PORT" "$RESET" 2>&1)"
CODE=$?
echo "$OUT"
FAILS=$(grep -c '^FAIL' <<<"$OUT")
OKS=$(grep -c '^OK' <<<"$OUT")
if [ "$CODE" -eq 0 ] && [ "$FAILS" -eq 0 ]; then
	echo "SVE OK: $OKS OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OKS OK, $FAILS FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
