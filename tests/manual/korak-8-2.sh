#!/usr/bin/env bash
# Ručna provjera koraka 8.2 (više izvora): čarobnjak i kartica Povezivanje s istim izvorima i istim
# akcijama (dodaj, uredi, preimenuj, postavi kao glavni, ukloni), spajanje izvora po stvarnim
# vrijednostima i sigurnost postojećih proizvoda.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-2.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-2.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog stvarnog
# dobavljača: feedove (XML, JSON, CSV, sa šiframa CBC-TEST-K82-*) poslužuje lokalni `php -S`, koji
# broji zahtjeve po datoteci. Dobavljači su test-k82-*; na kraju se uklanjaju zajedno s proizvodima,
# vezama, stagingom, logom, nacrtima i zapisima poziva, a proizvodi i veze pravih dobavljača
# uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak82)"
PORT=10482
STARTED=$(date +%s)
mkdir -p "$WORK/www"

cat > "$WORK/router.php" <<'ROUTER'
<?php
$path = basename( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
file_put_contents( __DIR__ . '/hits.log', $path . "\n", FILE_APPEND );
$file = __DIR__ . '/www/' . $path;
if ( ! is_file( $file ) ) {
	http_response_code( 404 );
	exit;
}
header( 'Content-Type: ' . array( 'xml' => 'application/xml', 'json' => 'application/json', 'csv' => 'text/csv' )[ pathinfo( $file, PATHINFO_EXTENSION ) ] );
readfile( $file );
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

cat > "$WORK/k82.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Import\Offers;
use ConnectByCode\License\License;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $work, $port, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';
require_once CBC_PATH . 'tests/private-dir.php';
cbc_test_private_dir();

$links = $wpdb->prefix . 'cbc_links';
$base  = "http://localhost:{$port}/";
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k82-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k82-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours, $admin ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k82-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	wp_set_current_user( $admin );
	foreach ( $ours() as $id ) {
		[ $token, $draft ] = Supplier_Page::sample_draft( $id );
		if ( $draft ) {
			Probe::forget( $token, $draft );
		}
		cbc_test_forget_calls( $id );
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k82-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	return count( $owned );
};

if ( $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$before = $real();

// The feeds: a catalog, a price list with another key name, stock as JSON with a misleading "code"
// (row numbers) beside product_code, images as CSV (three rows per product), an unrelated feed.
$n    = range( 1, 12 );
$put  = static fn( string $name, string $body ) => file_put_contents( "{$work}/www/{$name}", $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
$put( 'catalog.xml', '<items>' . implode( '', array_map( static fn( $i ) => "<item><code>CBC-TEST-K82-{$i}</code><name>CBC test K82 {$i}</name><kategorija>Računala</kategorija><cijena>{$i}.50</cijena><kolicina>5</kolicina></item>", $n ) ) . '</items>' );
$put( 'prices.xml', '<cjenik>' . implode( '', array_map( static fn( $i ) => "<row><artikl>CBC-TEST-K82-{$i}</artikl><vpc>" . ( 20 + $i ) . '.00</vpc><valuta>EUR</valuta></row>', $n ) ) . '</cjenik>' );
$put( 'prices2.xml', '<cjenik>' . implode( '', array_map( static fn( $i ) => "<row><artikl>CBC-TEST-K82-{$i}</artikl><vpc>" . ( 30 + $i ) . '.00</vpc><valuta>EUR</valuta></row>', $n ) ) . '</cjenik>' );
$put( 'stock.json', (string) wp_json_encode( array( 'items' => array_map( static fn( $i ) => array( 'code' => $i, 'product_code' => "CBC-TEST-K82-{$i}", 'stanje' => 7 ), $n ) ) ) );
$put( 'images.csv', "sku;slika;redoslijed\n" . implode( '', array_map( static fn( $i ) => implode( '', array_map( static fn( $k ) => "CBC-TEST-K82-{$i};https://example.invalid/{$i}-{$k}.jpg;{$k}\n", range( 1, 3 ) ) ), $n ) ) );
$put( 'other.xml', '<r>' . implode( '', array_map( static fn( $i ) => "<p><artikl>DRUGO-{$i}</artikl><vpc>1</vpc><valuta>EUR</valuta></p>", $n ) ) . '</r>' );

$hits  = static fn( string $file ) => count( array_filter( file( "{$work}/hits.log", FILE_IGNORE_NEW_LINES ) ?: array(), static fn( $l ) => $l === $file ) );
$all   = static fn() => count( file( "{$work}/hits.log" ) ?: array() );
$call  = static fn( string $action, array $post, int $user = 0 ) => cbc_test_call( array( '' === $action ? Wizard::class : Source_Edit::class, $action ), $post, $user ? $user : $admin, true );
$run   = static function ( string $token ): void {
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
};
$poll  = static fn( string $token ) => cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
$put_source = static function ( array $where, string $file, string $name = '', string $id = '' ) use ( $base, $admin ): array {
	return cbc_test_call( array( Source_Edit::class, 'put' ), $where + array( 'id' => $id, 'values' => array( 'name' => $name, 'transport' => 'http', 'url' => '' !== $file ? $base . $file : '', 'format' => '' ) ), $admin, true );
};
$edit  = static fn( array $where, string $id, array $values ) => cbc_test_call( array( Source_Edit::class, 'put' ), $where + array( 'id' => $id, 'values' => $values ), $admin, true );
$joins = static fn( array $draft ) => implode( ',', array_map( static fn( $id, $s ) => $id . '=' . ( $s['join_check']['status'] ?? '-' ) . ':' . ( $s['join_check']['path'] ?? '-' ), array_keys( $draft['probe']['sources'] ), $draft['probe']['sources'] ) );
$draft = static fn( string $token ) => (array) get_transient( Probe::DRAFT . $token );
$by    = static fn( array $sources ) => array_column( $sources, null, 'id' );

try {
	echo "== 1. Vlastiti dobavljač, jedan XML\n";
	$start = static fn( string $name, string $file ) => (string) ( cbc_test_call( array( Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => array( 'name' => $name, 'transport' => 'http', 'url' => $base . $file, 'format' => '' ) ), $admin, true )['json']['data']['token'] ?? '' );
	$token = $start( 'test-k82-jedan', 'catalog.xml' );
	$run( $token );
	$p     = $poll( $token );
	$check( 'proba: gotova, 12 zapisa, jedan izvor u popisu (glavni)', 'done/12/1/1', ( $p['status'] ?? '' ) . ( $p['message'] ?? '' ) . '/' . ( $p['sources']['feed']['records'] ?? 0 ) . '/' . substr_count( (string) ( $p['list'] ?? '' ), 'data-source-row=' ) . '/' . substr_count( (string) ( $p['list'] ?? '' ), '>Glavni<' ) );
	$map  = cbc_test_field_map( (string) $p['map'] );
	// Initial values of a new supplier (Postavke), only in this process: never written to the database.
	$in_db = static fn() => (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_settings'" );
	$was   = array( $in_db(), (string) $wpdb->get_var( "SELECT GROUP_CONCAT(MD5(option_value) ORDER BY option_name) FROM {$wpdb->options} WHERE option_name LIKE 'cbc\\_rules\\_%' AND option_name NOT LIKE 'cbc\\_rules\\_test-%'" ) );
	$quiet = cbc_test_isolate_settings();
	update_option( Settings::OPTION, array_merge( Settings::all(), array( 'winner_rule' => 'priority', 'offer_interval' => 7200, 'content_interval' => 43200 ) ), false );
	$save = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => cbc_test_field_map_post( $map ), 'run' => '' ), $admin, true );
	$quiet();
	$one  = Profiles::all()['test-k82-jedan'] ?? array();
	$new  = Profiles::get( 'test-k82-jedan' );
	$set  = $new ? Scheduler::settings( $new ) : array();
	$check( 'spremanje čarobnjaka: početni raspored i pravilo pobjednika iz Postavki (licenca dopušta prioritet)', ( Offers::licensed( License::allows_offers() ) ? 'priority' : 'price' ) . '/1/7200/43200', ( $new ? Rules::for( $new )->data['winner_rule'] : '-' ) . '/' . (int) ( $set['enabled'] ?? 0 ) . '/' . ( $set['offer'] ?? '-' ) . '/' . ( $set['content'] ?? '-' ) );
	$check( 'postojeći dobavljači i postavke u bazi nepromijenjeni', wp_json_encode( array_map( 'md5', $was ) ), wp_json_encode( array_map( 'md5', array( $in_db(), (string) $wpdb->get_var( "SELECT GROUP_CONCAT(MD5(option_value) ORDER BY option_name) FROM {$wpdb->options} WHERE option_name LIKE 'cbc\\_rules\\_%' AND option_name NOT LIKE 'cbc\\_rules\\_test-%'" ) ) ) ) );
	$check( 'spremljen: izvor feed s varijablom url, bez require_sources', '200/feed/{url}/ne', $save['status'] . '/' . implode( ',', array_column( $one['sources'] ?? array(), 'id' ) ) . '/' . ( $one['sources'][0]['url'] ?? '' ) . '/' . ( isset( $one['require_sources'] ) ? 'da' : 'ne' ) );

	echo "== 2.–5., 9., 10. Vlastiti dobavljač: XML + XML + JSON + CSV\n";
	$token = $start( 'test-k82-vise', 'catalog.xml' );
	$run( $token );
	$seen = $hits( 'catalog.xml' );
	$r    = $put_source( array( 'token' => $token ), 'prices.xml', 'Cjenik' );
	$run( $token );
	$d    = $draft( $token );
	$pid  = (string) ( $r['json']['data']['id'] ?? '' );
	$check( 'drugi izvor: stabilan id src_…, dohvaća se samo on (katalog iz uzorka)', 'da/1/0', ( str_starts_with( $pid, 'src_' ) ? 'da' : 'ne' ) . '/' . $hits( 'prices.xml' ) . '/' . ( $hits( 'catalog.xml' ) - $seen ) );
	$check( 'drugo ime ključa (artikl), iste vrijednosti: spojeno', 'ok:artikl', ( $d['probe']['sources'][ $pid ]['join_check']['status'] ?? '-' ) . ':' . ( $d['probe']['sources'][ $pid ]['join_check']['path'] ?? '-' ) );
	$sid = (string) ( $put_source( array( 'token' => $token ), 'stock.json', 'Zalihe' )['json']['data']['id'] ?? '' );
	$run( $token );
	$iid = (string) ( $put_source( array( 'token' => $token ), 'images.csv', 'Slike' )['json']['data']['id'] ?? '' );
	$run( $token );
	$oid = (string) ( $put_source( array( 'token' => $token ), 'other.xml', 'Drugi' )['json']['data']['id'] ?? '' );
	$run( $token );
	$d = $draft( $token );
	$f = static fn( string $id ) => ( $d['probe']['sources'][ $id ]['format'] ?? '-' ) . ' ' . ( $d['probe']['sources'][ $id ]['join_check']['status'] ?? '-' ) . ':' . ( $d['probe']['sources'][ $id ]['join_check']['path'] ?? '-' );
	$check( 'JSON: isto ime "code" s drugim vrijednostima (1, 2…) ne spaja; spaja product_code', 'json ok:product_code', $f( $sid ) );
	$check( 'CSV, tri retka po proizvodu: spojeno preko sku (12 od 12)', 'csv ok:sku/12', $f( $iid ) . '/' . ( $d['probe']['sources'][ $iid ]['join_check']['matches'] ?? 0 ) );
	$check( 'izvor drugih šifri: nema spajanja, nikad uspjeh po imenu', 'xml none:-', $f( $oid ) );
	$check( 'svaki izvor dohvaćen jednom (katalog samo prvi put)', '1/1/1/1/1', ( $hits( 'catalog.xml' ) - $seen + 1 ) . '/' . $hits( 'prices.xml' ) . '/' . $hits( 'stock.json' ) . '/' . $hits( 'images.csv' ) . '/' . $hits( 'other.xml' ) );
	$p    = $poll( $token );
	$list = (string) ( $p['list'] ?? '' );
	$check( 'popis: 5 izvora, glavni prvi, objašnjenje za nespojeni', '5/da/da', substr_count( $list, 'data-source-row=' ) . '/' . ( strpos( $list, 'data-source-row="feed"' ) < strpos( $list, 'data-source-row="' . $pid . '"' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $list, 'ne podudaraju' ) ? 'da' : 'ne' ) );
	$check( 'adrese izvora nisu u odgovoru ni u HTML-u', 'ne', str_contains( wp_json_encode( $p ), 'localhost:' . $port ) ? 'da' : 'ne' );
	$map = cbc_test_field_map( (string) $p['map'] );
	$check( 'mapiranje: tablica po izvoru, spojevi kako su pronađeni, nespojeni pita', 'feed,' . $pid . ',' . $sid . ',' . $iid . ',' . $oid . '/artikl/product_code/sku/pitanje', implode( ',', array_keys( $map ) ) . '/' . ( $map[ $pid ]['name'] ?? '-' ) . '/' . ( $map[ $sid ]['name'] ?? '-' ) . '/' . ( $map[ $iid ]['name'] ?? '-' ) . '/' . ( ( $map[ $oid ]['ask'] ?? false ) ? 'pitanje' : '-' ) );

	$seen = $all();
	$r    = $call( 'name', array( 'token' => $token, 'id' => $pid, 'name' => 'Veleprodajni cjenik' ) );
	$check( 'preimenovanje: bez novog dohvata i bez probe, id isti', '200/0/ne/Veleprodajni cjenik', $r['status'] . '/' . ( $all() - $seen ) . '/' . ( as_next_scheduled_action( Probe::HOOK, array( $token ) ) ? 'da' : 'ne' ) . '/' . ( $by( $draft( $token )['profile']['sources'] )[ $pid ]['name'] ?? '' ) );
	$r = $call( 'drop', array( 'token' => $token, 'id' => 'feed' ) );
	$check( 'glavni izvor se ne uklanja', '400', $r['status'] );
	$r = $call( 'drop', array( 'token' => $token, 'id' => $oid ) );
	$run( $token );
	$d = $draft( $token );
	$check( 'ukloni izvor: nestaju izvor, njegove varijable i uzorak; bez novog dohvata', '200/4/ne/ne/0', $r['status'] . '/' . count( $d['profile']['sources'] ) . '/' . ( isset( $d['profile']['vars'][ $oid . '_url' ] ) ? 'da' : 'ne' ) . '/' . ( isset( $d['files'][ $oid ] ) ? 'da' : 'ne' ) . '/' . ( $all() - $seen ) );
	$r = $call( 'main_source', array( 'token' => $token, 'id' => $pid ) );
	$run( $token );
	$d = $draft( $token );
	$check( 'postavi kao glavni: uloge zamijenjene, katalog se spaja s novim glavnim, bez dohvata', "200/{$pid}/ok:code/0", $r['status'] . '/' . Profile::main( $d['profile']['sources'] ) . '/' . ( $d['probe']['sources']['feed']['join_check']['status'] ?? '-' ) . ':' . ( $d['probe']['sources']['feed']['join_check']['path'] ?? '-' ) . '/' . ( $all() - $seen ) );
	$call( 'main_source', array( 'token' => $token, 'id' => 'feed' ) );
	$run( $token );
	$r = $put_source( array( 'token' => $token ), 'prices2.xml', 'Veleprodajni cjenik', $pid );
	$run( $token );
	$check( 'uredi izvor (nova adresa): dohvaća se samo on, isti id', '200/1/' . $pid . '/0', $r['status'] . '/' . $hits( 'prices2.xml' ) . '/' . ( $r['json']['data']['id'] ?? '' ) . '/' . ( $all() - $seen - 1 ) );
	$r = $put_source( array( 'token' => $token ), '', '', $pid );
	$run( $token );
	$check( 'uredi bez adrese: spremljena adresa ostaje', '200/2', $r['status'] . '/' . $hits( 'prices2.xml' ) );
	$r = $put_source( array( 'token' => $token ), 'prices.xml', '', 'feed-ne-postoji' );
	$check( 'uređivanje izvora koji ne postoji: odbijeno', '400', $r['status'] );

	$map  = cbc_test_field_map( (string) $poll( $token )['map'] );
	$save = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => cbc_test_field_map_post( $map ), 'run' => '' ), $admin, true );
	$more = Profiles::all()['test-k82-vise'] ?? array( 'sources' => array() );
	$s    = $by( $more['sources'] );
	$check( 'spremljeno: 4 izvora, glavni feed, require_sources [feed]', '200/4/feed/feed', $save['status'] . ( $save['json']['data']['message'] ?? '' ) . '/' . count( $s ) . '/' . Profile::main( $more['sources'] ) . '/' . implode( ',', (array) ( $more['require_sources'] ?? array() ) ) );
	$check( 'spremljeni ključevi spajanja: artikl, product_code, sku', 'artikl/product_code/sku', ( $s[ $pid ]['fields']['sku'] ?? '-' ) . '/' . ( $s[ $sid ]['fields']['sku'] ?? '-' ) . '/' . ( $s[ $iid ]['fields']['sku'] ?? '-' ) );
	$check( 'tajne su samo šifrirane (adresa nije u profilu ni u opciji varijabli)', 'ne', str_contains( wp_json_encode( get_option( 'cbc_profiles' ) ) . wp_json_encode( get_option( 'cbc_profile_vars' ) ), 'localhost' ) ? 'da' : 'ne' );

	echo "== 3. Predložak s dodanim izvorom\n";
	// A template's shape (its own sku rule and require_sources), on the local catalog.
	$token = $start( 'test-k82-tpl', 'catalog.xml' );
	$tpl   = array(
		'id'              => 'test-k82-tpl',
		'name'            => 'Test K82 predložak',
		'vars'            => array( 'base' => array( 'default' => $base ) ),
		'sources'         => array( array( 'id' => 'catalog', 'role' => 'catalog', 'transport' => 'http', 'url' => '{base}catalog.xml', 'format' => 'xml', 'record' => '/items/item', 'fields' => array( 'sku' => array( 'path' => 'code' ), 'name' => 'name', 'cost' => 'cijena', 'stock' => 'kolicina' ) ) ),
		'require_sources' => array( 'catalog' ),
	);
	$d            = $draft( $token );
	$d['custom']  = false;
	$d['built']   = array();
	$d['profile'] = $tpl;
	$d['values']  = array();
	set_transient( Probe::DRAFT . $token, $d, HOUR_IN_SECONDS );
	$run( $token );
	$r = $put_source( array( 'token' => $token ), 'prices.xml', 'Cjenik' );
	$x = (string) ( $r['json']['data']['id'] ?? '' );
	$run( $token );
	$d = $draft( $token );
	$check( 'predlošku dodan izvor: spojen, pravila predloška netaknuta, izvor predloška ima Uredi', "ok:artikl/da/da/ne", ( $d['probe']['sources'][ $x ]['join_check']['status'] ?? '-' ) . ':' . ( $d['probe']['sources'][ $x ]['join_check']['path'] ?? '-' ) . '/' . ( $by( $d['profile']['sources'] )['catalog'] === $tpl['sources'][0] + array( 'record' => '/items/item' ) ? 'da' : 'ne' ) . '/' . ( str_contains( (string) strstr( (string) strstr( Source_Edit::list_html( $d ), 'data-source-row="catalog"' ), '</tr>', true ), 'data-source-action="edit"' ) ? 'da' : 'ne' ) . '/' . ( isset( $d['probe']['sources']['catalog']['join_check'] ) ? 'da' : 'ne' ) );
	// Uredi on the template's source, saved as the form shows it: the source stays as it was.
	$d    = $draft( $token );
	$sort = static function ( $a ) use ( &$sort ) {
		if ( is_array( $a ) ) {
			ksort( $a );
			$a = array_map( $sort, $a );
		}
		return $a;
	};
	$r    = $edit( array( 'token' => $token ), 'catalog', array_diff_key( Source_Edit::form( $d['profile'], array(), 'catalog' ), array( 'shared' => 1 ) ) + array( 'url' => '' ) );
	$run( $token );
	$d    = $draft( $token );
	$check( 'predložak u čarobnjaku: Uredi bez izmjena čuva izvor (adresa {base}…, pravila, mapiranje), spajanje ostaje', '200/done/da/ok', $r['status'] . '/' . $d['probe']['status'] . '/' . ( $sort( $by( $d['profile']['sources'] )['catalog'] ) === $sort( $tpl['sources'][0] ) ? 'da' : 'ne' ) . '/' . ( $d['probe']['sources'][ $x ]['join_check']['status'] ?? '-' ) );
	$save = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => cbc_test_field_map_post( cbc_test_field_map( (string) $poll( $token )['map'] ) ), 'run' => '' ), $admin, true );
	$saved = Profiles::all()['test-k82-tpl'] ?? array( 'sources' => array() );
	// A spec with only its path is saved as the key itself (the same mapping).
	$check( 'spremljeno: šifra predloška ista, require_sources predloška, dodani izvor sa svojim ključem', '200/da/catalog/artikl', $save['status'] . ( $save['json']['data']['message'] ?? '' ) . '/' . ( in_array( $by( $saved['sources'] )['catalog']['fields']['sku'] ?? null, array( 'code', array( 'path' => 'code' ) ), true ) ? 'da' : 'ne' ) . '/' . implode( ',', (array) ( $saved['require_sources'] ?? array() ) ) . '/' . ( $by( $saved['sources'] )[ $x ]['fields']['sku'] ?? '-' ) );

	echo "== 7., 8., 11. Postojeći dobavljač s proizvodima: kartica Povezivanje\n";
	$id = 'test-k82-jedan';
	foreach ( array( 'content', 'offer' ) as $kind ) {
		Cycle::step( $id, $kind, Budget::unlimited(), true );
	}
	$products = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT product_id) FROM {$links} WHERE supplier = %s AND product_id > 0", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$costs    = static fn() => (string) md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost, stock FROM {$links} WHERE supplier = %s ORDER BY sku", $id ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$was      = array( $products(), $costs(), Profiles::all()[ $id ]['sources'][0]['fields'] );
	$check( 'uvoz: 12 proizvoda', 12, $was[0] );

	$r     = $put_source( array( 'supplier' => $id ), 'prices.xml', 'Cjenik' );
	$token = (string) ( $r['json']['data']['token'] ?? '' );
	$new   = (string) ( $r['json']['data']['id'] ?? '' );
	$run( $token );
	$p = $poll( $token );
	$check( 'dodaj izvor: proba u uzorku dobavljača, popis samo nespremljenih, spojeno', '200/done/1/ok', $r['status'] . '/' . ( $p['status'] ?? '' ) . ( $p['message'] ?? '' ) . '/' . substr_count( (string) $p['list'], 'data-source-row=' ) . '/' . ( $draft( $token )['probe']['sources'][ $new ]['join_check']['status'] ?? '-' ) );
	$check( 'profil još nepromijenjen (izvor čeka spremanje)', 1, count( Profiles::all()[ $id ]['sources'] ) );
	$lock = new Lock( $id, 60 );
	$lock->acquire();
	$r = $call( 'commit', array( 'supplier' => $id, 'id' => $new ) );
	$lock->release();
	$check( 'spremanje dok uvoz traje: odbijeno', '409/1', $r['status'] . '/' . count( Profiles::all()[ $id ]['sources'] ) );
	$r = $call( 'commit', array( 'supplier' => $id, 'id' => $new ) );
	$s = $by( Profiles::all()[ $id ]['sources'] );
	$check( 'spremi izvor: dodan sa samo ključem spajanja, glavni nepromijenjen, require_sources [feed]', 'rewrite/artikl/1/da/feed', ( str_contains( (string) ( $r['json']['data']['redirect'] ?? '' ), 'cbc_saved=rewrite' ) ? 'rewrite' : $r['status'] . ( $r['json']['data']['message'] ?? '' ) ) . '/' . ( $s[ $new ]['fields']['sku'] ?? '-' ) . '/' . count( $s[ $new ]['fields'] ?? array() ) . '/' . ( $s['feed']['fields'] === $was[2] ? 'da' : 'ne' ) . '/' . implode( ',', (array) ( Profiles::all()[ $id ]['require_sources'] ?? array() ) ) );

	$r = $put_source( array( 'supplier' => $id ), 'other.xml', 'Drugi' );
	$o = (string) ( $r['json']['data']['id'] ?? '' );
	$run( (string) $r['json']['data']['token'] );
	$r = $call( 'commit', array( 'supplier' => $id, 'id' => $o ) );
	$check( 'izvor koji se ne spaja: bez ručnog ključa se ne sprema', '400/2', $r['status'] . '/' . count( Profiles::all()[ $id ]['sources'] ) );
	$r = $call( 'drop', array( 'supplier' => $id, 'id' => $o ) );
	$run( (string) $r['json']['data']['token'] );
	[ $token, $sample ] = Supplier_Page::sample_draft( $id );
	$check( 'odbaci: nestaje iz uzorka, profil isti', '200/0/2', $r['status'] . '/' . substr_count( Source_Edit::list_html( $sample ), 'data-source-row=' ) . '/' . count( Profiles::all()[ $id ]['sources'] ) );

	$seen = $all();
	$r    = $put_source( array( 'supplier' => $id ), 'prices2.xml', 'Cjenik', $new );
	$run( (string) $r['json']['data']['token'] );
	$r = $call( 'commit', array( 'supplier' => $id, 'id' => $new ) );
	$check( 'uredi spremljeni izvor: dohvaća se samo on, spajanje ostaje', '1/artikl', ( $all() - $seen ) . '/' . ( $by( Profiles::all()[ $id ]['sources'] )[ $new ]['fields']['sku'] ?? '-' ) );

	foreach ( array( 'content', 'offer' ) as $kind ) {
		Cycle::step( $id, $kind, Budget::unlimited(), true );
	}
	$check( 'novi ciklus s dva izvora: isti proizvodi, cijene i zalihe nepromijenjene', '12/da', $products() . '/' . ( $costs() === $was[1] ? 'da' : 'ne' ) );

	$seen = $all();
	$form = static fn( array $post ) => cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => 'connection' ) + $post, $admin, true );
	$sources = static fn() => Profiles::all()[ $id ]['sources'];
	$form( array( 'sources' => array_map( static fn( $s ) => array( 'name' => 'feed' === $s['id'] ? 'Katalog A' : $s['name'] ?? '', 'format' => $s['format'], 'record' => $s['record'] ?? '', 'decimal' => $s['decimal'] ?? 'auto', 'min_interval' => $s['min_interval'] ?? 0 ), array_column( $sources(), null, 'id' ) ) ) );
	$check( 'kartica: naziv izvora spremljen, bez dohvata', 'Katalog A/0', ( $by( $sources() )['feed']['name'] ?? '' ) . '/' . ( $all() - $seen ) );
	$form( array( 'main' => $new ) );
	$check( 'postavi kao glavni kad dobavljač ima proizvode: odbijeno', 'feed', Profile::main( $sources() ) );
	$form( array( 'remove' => 'feed' ) );
	$check( 'ukloni glavni: odbijeno', 2, count( $sources() ) );
	$values = Profiles::values( $id );
	$r      = $form( array( 'remove' => $new ) );
	$s      = $by( $sources() );
	$check( 'ukloni dodatni: izvor, varijable i stanje nestaju; glavni i proizvodi ostaju', 'rewrite/1/ne/ne/da/12', ( str_contains( (string) $r['redirect'], 'cbc_saved=rewrite' ) ? 'rewrite' : '-' ) . '/' . count( $s ) . '/' . ( isset( Profiles::values( $id )[ $new . '_url' ] ) || isset( Profiles::all()[ $id ]['vars'][ $new . '_url' ] ) ? 'da' : 'ne' ) . '/' . ( isset( Profiles::state( $id )['sources'][ $new ] ) ? 'da' : 'ne' ) . '/' . ( $s['feed']['fields'] === $was[2] ? 'da' : 'ne' ) . '/' . $products() );
	$check( 'nema ostataka uklonjenog u require_sources', 'feed', implode( ',', (array) ( Profiles::all()[ $id ]['require_sources'] ?? array() ) ) );
	$check( 'potvrda uklanjanja navodi mapiranje izvora', 'da', str_contains( Source_Edit::mapped_text( array( 'fields' => array( 'sku' => 'a', 'cost' => 'b', 'stock' => 'c' ) ) ), 'Nabavna cijena, ' . __( 'Quantity', 'woocommerce' ) ) ? 'da' : 'ne' );

	// A source that alone gives the cost may not go; another main source is allowed while there are no products.
	Profiles::save(
		array(
			'id'      => 'test-k82-dva',
			'vars'    => array( 'url' => array( 'secret' => true ), 'src_cijene_url' => array( 'secret' => true ) ),
			'sources' => array(
				array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'http', 'url' => '{url}', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'stock' => 'kolicina' ) ),
				array( 'id' => 'src_cijene', 'role' => 'price_stock', 'transport' => 'http', 'url' => '{src_cijene_url}', 'format' => 'xml', 'fields' => array( 'sku' => 'artikl', 'cost' => 'vpc' ) ),
			),
			'require_sources' => array( 'feed' ),
		),
		array( 'url' => $base . 'catalog.xml', 'src_cijene_url' => $base . 'prices.xml' )
	);
	$id = 'test-k82-dva';
	cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => 'connection', 'remove' => 'src_cijene' ), $admin, true );
	$check( 'ukloni jedini izvor nabavne cijene: odbijeno', 2, count( Profiles::all()[ $id ]['sources'] ) );
	cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => 'connection', 'main' => 'src_cijene' ), $admin, true );
	$d2 = Profiles::all()[ $id ];
	$check( 'postavi kao glavni bez proizvoda: zamijenjeno, require_sources prati', 'src_cijene/src_cijene/price_stock', Profile::main( $d2['sources'] ) . '/' . implode( ',', (array) $d2['require_sources'] ) . '/' . $by( $d2['sources'] )['feed']['role'] );

	echo "== 8.2a XML izvori s dva polja (cjenik, zalihe, slike)\n";
	$put( 'x-cijene.xml', '<cjenik>' . implode( '', array_map( static fn( $i ) => "<stavka><sifra>CBC-TEST-K82-{$i}</sifra><cijena>{$i}.90</cijena></stavka>", $n ) ) . '</cjenik>' );
	$put( 'x-zalihe.xml', '<zalihe>' . implode( '', array_map( static fn( $i ) => "<z sku=\"CBC-TEST-K82-{$i}\" kolicina=\"3\"/>", $n ) ) . '</zalihe>' );
	$put( 'x-slike.xml', '<slike>' . implode( '', array_map( static fn( $i ) => "<slika><sifra>CBC-TEST-K82-{$i}</sifra><url>https://example.invalid/{$i}-1.jpg</url></slika><slika><sifra>CBC-TEST-K82-{$i}</sifra><url>https://example.invalid/{$i}-2.jpg</url></slika>", $n ) ) . '</slike>' );
	$put( 'x-jedno.xml', '<k>' . implode( '', array_map( static fn( $i ) => "<p><sku>CBC-TEST-K82-{$i}</sku></p>", $n ) ) . '</k>' );
	$token = $start( 'test-k82-xml', 'catalog.xml' );
	$run( $token );
	$ids = array();
	foreach ( array( 'x-cijene.xml' => 'Cjenik', 'x-zalihe.xml' => 'Zalihe', 'x-slike.xml' => 'Slike' ) as $file => $label ) {
		$ids[ $file ] = (string) ( $put_source( array( 'token' => $token ), $file, $label )['json']['data']['id'] ?? '' );
		$run( $token );
	}
	$rec = static function ( string $id ) use ( $draft, $token ): string {
		$d = $draft( $token );
		return ( $d['probe']['sources'][ $id ]['record'] ?? '-' ) . ' ' . ( $d['probe']['sources'][ $id ]['join_check']['status'] ?? '-' ) . ':' . ( $d['probe']['sources'][ $id ]['join_check']['path'] ?? '-' );
	};
	$d   = $draft( $token );
	$check( 'katalog s više polja', '/items/item/12', ( $d['probe']['sources']['feed']['record'] ?? '-' ) . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) );
	$check( 'cjenik (šifra + cijena): prepoznat i spojen', '/cjenik/stavka ok:sifra', $rec( $ids['x-cijene.xml'] ) );
	$check( 'zalihe (šifra + količina u atributima): prepoznate i spojene', '/zalihe/z ok:@sku', $rec( $ids['x-zalihe.xml'] ) );
	$check( 'slike (šifra + URL, dvije po proizvodu): prepoznate i spojene (12 proizvoda, 24 zapisa)', '/slike/slika ok:sifra/12/24', $rec( $ids['x-slike.xml'] ) . '/' . ( $d['probe']['sources'][ $ids['x-slike.xml'] ]['join_check']['matches'] ?? 0 ) . '/' . ( $d['probe']['sources'][ $ids['x-slike.xml'] ]['records'] ?? 0 ) );
	$map = cbc_test_field_map( (string) $poll( $token )['map'] );
	$as  = static fn( string $id, string $label ) => $map[ $id ]['keys'][ $map[ $id ]['by'][ $label ] ?? -1 ]['as'] ?? '-';
	$opt = static fn( string $id, string $label, string $field ) => in_array( $field, $map[ $id ]['keys'][ $map[ $id ]['by'][ $label ] ?? -1 ]['options'] ?? array(), true ) ? 'da' : 'ne';
	$check( 'Mapiranje: tablica za sva 4 izvora; cijena i količina iz kataloga se ne predlažu ponovno (svako polje iz jednog izvora), ali se mogu odabrati; URL slike se može mapirati kao Slika', '4///da/da/da', count( $map ) . '/' . $as( $ids['x-cijene.xml'], 'cijena' ) . '/' . $as( $ids['x-zalihe.xml'], '@kolicina' ) . '/' . $opt( $ids['x-cijene.xml'], 'cijena', 'cost' ) . '/' . $opt( $ids['x-zalihe.xml'], '@kolicina', 'stock' ) . '/' . $opt( $ids['x-slike.xml'], 'url', 'image' ) );

	// One field per record is not found on its own: the error says so, and the path typed by hand reads it.
	$r  = $put_source( array( 'token' => $token ), 'x-jedno.xml', 'Šifre' );
	$jd = (string) ( $r['json']['data']['id'] ?? '' );
	$run( $token );
	$d  = $draft( $token );
	$check( 'zapis s jednim poljem: jasna greška s uputom za putanju', 'failed/da', $d['probe']['status'] . '/' . ( str_contains( (string) ( $d['errors'][ $jd ] ?? '' ), 'Upiši putanju do zapisa' ) ? 'da' : 'ne' ) );
	$r = $edit( array( 'token' => $token ), $jd, array( 'transport' => 'http', 'url' => '', 'format' => 'xml', 'record' => '/k/p', 'name' => 'Šifre' ) );
	$run( $token );
	$d = $draft( $token );
	$check( 'ručno upisana putanja do zapisa: pročitan i spojen', '200/done//k/p ok:sku', $r['status'] . '/' . $d['probe']['status'] . '/' . $rec( $jd ) );
	$check( 'obrazac izvora nudi polje Putanja do zapisa', 'da', str_contains( (string) ( function () {
		ob_start();
		$cbc_source_form  = 'x';
		$cbc_source_field = 'values';
		$cbc_source_named = true;
		$cbc_source_block = 'sources';
		include CBC_PATH . 'templates/partials/source-form.php';
		return ob_get_clean();
	} )(), 'data-source-field="record"' ) ? 'da' : 'ne' );

	echo "== 8.2b Uređivanje izvora gotovih predložaka\n";
	$files = static fn() => md5( implode( '', array_map( 'md5_file', glob( CBC_PATH . 'profiles/*.json' ) ) ) );
	$was   = $files();
	$tpls  = Wizard::templates();
	$fake  = array( 'catalog_url' => 'https://b2b.example.invalid/a?USERNAME=u&PASSWORD=tajna1', 'price_url' => 'https://b2b.example.invalid/b?USERNAME=u&PASSWORD=tajna2', 'url' => 'https://b2b.example.invalid/c?_auth=tajna3', 'cert' => 'cbc-test-cert', 'cert_pin' => 'tajna4', 'sftp_host' => 'sftp.example.invalid', 'sftp_port' => '22', 'sftp_user' => 'kupac', 'sftp_pass' => 'tajna5', 'sci' => 'tajna6' );
	$same  = array();
	foreach ( $tpls as $tid => $tdata ) {
		$values = array_intersect_key( $fake, (array) $tdata['vars'] );
		foreach ( $tdata['sources'] as $src ) {
			[ $after, $kept ] = Source_Edit::build( $tdata, $values, $src['id'], array_diff_key( Source_Edit::form( $tdata, $values, $src['id'] ), array( 'shared' => 1 ) ) );
			$same[] = $sort( $after ) === $sort( $tdata ) && $kept === $values ? 'da' : "{$tid}/{$src['id']}";
		}
	}
	$check( 'svaki izvor svakog predloška: spremanje bez izmjena čuva cijelu konfiguraciju i vrijednosti', 'da', implode( ',', array_unique( $same ) ) );
	$msan = $tpls['msan'];
	$mv   = array_intersect_key( $fake, $msan['vars'] );
	$form = Source_Edit::form( $msan, $mv, 'catalog' );
	$check( 'MSAN: obrazac kaže da katalog dijeli pristupne podatke s cjenikom, bez tajni', 'da/ne', ( str_contains( $form['shared'], Progress::label( $msan['sources'][1] ) ) ? 'da' : 'ne' ) . '/' . ( str_contains( wp_json_encode( $form ), 'tajna' ) || str_contains( wp_json_encode( $form ), 'cbc-test-cert' ) ? 'da' : 'ne' ) );
	[ $m2, $v2 ] = Source_Edit::build( $msan, $mv, 'catalog', array( 'transport' => 'cert', 'url' => 'https://b2b.example.invalid/novi/Katalog.aspx', 'format' => 'xml', 'record' => '/NewDataSet/Table' ) );
	$m2s = $by( $m2['sources'] );
	$check( 'MSAN: nova adresa kataloga u vlastitoj varijabli; cjenik i dijeljeni certifikat netaknuti', '{catalog_url}/{price_url}/{cert}/{cert}/da/da/da', $m2s['catalog']['url'] . '/' . $m2s['prices']['url'] . '/' . $m2s['catalog']['cert']['file'] . '/' . $m2s['prices']['cert']['file'] . '/' . ( isset( $m2['vars']['catalog_url'], $m2['vars']['price_url'] ) ? 'da' : 'ne' ) . '/' . ( 'https://b2b.example.invalid/novi/Katalog.aspx' === $v2['catalog_url'] && 'cbc-test-cert' === $v2['cert'] ? 'da' : 'ne' ) . '/' . ( $sort( $m2s['catalog']['fields'] ) === $sort( $msan['sources'][0]['fields'] ) && $m2s['catalog']['min_interval'] === $msan['sources'][0]['min_interval'] ? 'da' : 'ne' ) );
	[ $m3, $v3 ] = Source_Edit::build( $msan, $mv, 'prices', array( 'transport' => 'cert', 'url' => '', 'format' => 'xml', 'record' => '/NewDataSet/Table', 'cert' => 'Tk9WSQ==', 'cert_pin' => '1234' ) );
	$m3s = $by( $m3['sources'] );
	$check( 'MSAN: novi certifikat samo za cjenik; katalog i dalje dijeli stari', '{prices_cert}/{cert}/{price_url}/cbc-test-cert/Tk9WSQ==', $m3s['prices']['cert']['file'] . '/' . $m3s['catalog']['cert']['file'] . '/' . $m3s['prices']['url'] . '/' . $v3['cert'] . '/' . $v3['prices_cert'] );
	[ $m4, $v4 ] = Source_Edit::build( $msan, $mv, 'catalog', array( 'transport' => 'http', 'url' => 'https://b2b.example.invalid/javni.xml', 'format' => 'xml', 'record' => '/NewDataSet/Table' ) );
	$check( 'MSAN: katalog prebačen na URL; certifikat ostaje jer ga koristi cjenik', 'ne/da/da', ( isset( $by( $m4['sources'] )['catalog']['cert'] ) ? 'da' : 'ne' ) . '/' . ( isset( $m4['vars']['cert'], $v4['cert'] ) ? 'da' : 'ne' ) . '/' . ( isset( $by( $m4['sources'] )['prices']['cert'] ) ? 'da' : 'ne' ) );
	$asbis       = $tpls['asbis'];
	[ $a2, $av ] = Source_Edit::build( $asbis, array_intersect_key( $fake, $asbis['vars'] ), 'catalog', array( 'transport' => 'http', 'url' => 'https://b2b.example.invalid/ProductList2.xml', 'format' => 'xml', 'record' => '/ProductCatalog/Product' ) );
	$check( 'ASBIS: nova adresa ide u varijablu predloška (isti opis), cjenik netaknut', '{catalog_url}/da/{price_url}/da', $by( $a2['sources'] )['catalog']['url'] . '/' . ( $a2['vars']['catalog_url'] === $asbis['vars']['catalog_url'] ? 'da' : 'ne' ) . '/' . $by( $a2['sources'] )['prices']['url'] . '/' . ( $av['price_url'] === $fake['price_url'] ? 'da' : 'ne' ) );
	$check( 'JSON predlošci u repozitoriju nepromijenjeni', 'da', $files() === $was ? 'da' : 'ne' );

	// The template-shaped supplier saved in 3. (address {base}catalog.xml, its own join rule) on its tab Povezivanje.
	$id    = 'test-k82-tpl';
	$tsrc  = $by( Profiles::all()[ $id ]['sources'] );
	$r     = $edit( array( 'supplier' => $id ), 'catalog', array_diff_key( Source_Edit::form( Profiles::all()[ $id ], Profiles::values( $id ), 'catalog' ), array( 'shared' => 1 ) ) + array( 'url' => $base . 'catalog.xml' ) );
	$run( (string) ( $r['json']['data']['token'] ?? '' ) );
	$r     = $call( 'commit', array( 'supplier' => $id, 'id' => 'catalog' ) );
	$after = Profiles::all()[ $id ];
	$asrc  = $by( $after['sources'] );
	$check( 'Povezivanje, izvor predloška: nova adresa u vlastitoj varijabli, nekorištena {base} uklonjena', 'rewrite/{catalog_url}/ne/da', ( str_contains( (string) ( $r['json']['data']['redirect'] ?? '' ), 'cbc_saved=rewrite' ) ? 'rewrite' : $r['status'] . ( $r['json']['data']['message'] ?? '' ) ) . '/' . $asrc['catalog']['url'] . '/' . ( isset( $after['vars']['base'] ) ? 'da' : 'ne' ) . '/' . ( ( Profiles::values( $id )['catalog_url'] ?? '' ) === $base . 'catalog.xml' ? 'da' : 'ne' ) );
	$check( 'Povezivanje, izvor predloška: pravilo šifre, mapiranje, require_sources i dodani izvor ostaju', 'da/catalog/da', ( $asrc['catalog']['fields'] === $tsrc['catalog']['fields'] ? 'da' : 'ne' ) . '/' . implode( ',', (array) ( $after['require_sources'] ?? array() ) ) . '/' . ( $asrc[ $x ] === $tsrc[ $x ] ? 'da' : 'ne' ) );
	$check( 'adresa nije u profilu, HTML-u ni obrascu', 'ne', str_contains( wp_json_encode( $after ) . wp_json_encode( Source_Edit::form( $after, Profiles::values( $id ), 'catalog' ) ) . Source_Edit::list_html( Supplier_Page::sample_draft( $id )[1] ?? array( 'probe' => array( 'status' => 'done', 'sources' => array() ), 'profile' => $after, 'values' => array(), 'supplier' => $id ) ), 'localhost:' . $port ) ? 'da' : 'ne' );

	echo "== 8.2c Uklonjeni izvor: ciklusi poslije uklanjanja\n";
	$m = range( 1, 12 );
	$put( 'u-katalog.xml', '<items>' . implode( '', array_map( static fn( $i ) => "<item><code>CBC-TEST-K82U-{$i}</code><name>CBC test K82U {$i}</name><cijena>{$i}.50</cijena></item>", $m ) ) . '</items>' );
	$put( 'u-opis.xml', '<r>' . implode( '', array_map( static fn( $i ) => "<p><artikl>CBC-TEST-K82U-{$i}</artikl><opis>Opis A {$i}</opis></p>", $m ) ) . '</r>' );
	$put( 'u-zalihe.json', (string) wp_json_encode( array_map( static fn( $i ) => array( 'sifra' => "CBC-TEST-K82U-{$i}", 'stanje' => 4 ), $m ) ) );
	$id = 'test-k82-ukl';
	Profiles::save(
		array(
			'id'              => $id,
			'name'            => 'Test K82 uklanjanje',
			'vars'            => array( 'url' => array( 'secret' => true ), 'src_opis_url' => array( 'secret' => true ), 'src_zal_url' => array( 'secret' => true ) ),
			'sources'         => array(
				array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'http', 'url' => '{url}', 'format' => 'xml', 'record' => '/items/item', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'cijena' ) ),
				array( 'id' => 'src_opis', 'role' => 'price_stock', 'transport' => 'http', 'url' => '{src_opis_url}', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'artikl', 'description' => 'opis' ) ),
				array( 'id' => 'src_zal', 'role' => 'price_stock', 'transport' => 'http', 'url' => '{src_zal_url}', 'format' => 'json', 'record' => '', 'fields' => array( 'sku' => 'sifra', 'stock' => 'stanje' ) ),
			),
			'require_sources' => array( 'feed' ),
		),
		array( 'url' => $base . 'u-katalog.xml', 'src_opis_url' => $base . 'u-opis.xml', 'src_zal_url' => $base . 'u-zalihe.json' )
	);
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_default( 0.2 );
	$rules->save();
	$cycle = static function () use ( $id ): void {
		foreach ( array( 'content', 'offer' ) as $kind ) {
			Cycle::step( $id, $kind, Budget::unlimited(), true );
		}
	};
	$state = static function () use ( $wpdb, $links, $id ): string {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id, cost, stock FROM {$links} WHERE supplier = %s ORDER BY sku", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array( count( $rows ), count( array_unique( array_column( $rows, 'product_id' ) ) ), count( array_filter( array_column( $rows, 'product_id' ) ) ) );
		$one  = wc_get_product( (int) ( array_column( $rows, 'product_id', 'sku' )['CBC-TEST-K82U-3'] ?? 0 ) );
		$skus = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_sku' AND m.meta_value LIKE 'CBC-TEST-K82U-%' AND p.post_type = 'product'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return implode( '/', $out ) . '/' . $skus . '/' . ( $one ? wp_strip_all_tags( $one->get_description() ) . '/' . $one->get_stock_quantity() : '-' ) . '/' . ( array_column( $rows, 'cost', 'sku' )['CBC-TEST-K82U-3'] ?? '-' );
	};
	$cycle();
	$check( 'tri izvora: 12 proizvoda, opis iz izvora opisa, zaliha iz izvora zaliha', '12/12/12/12/Opis A 3/4/3.5000', $state() );
	$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => 'connection', 'remove' => 'src_opis' ), $admin, true );
	$p = Profiles::all()[ $id ];
	$check( 'uklonjen: nema izvora, varijable, vrijednosti, stanja ni reference', 'ne/ne/ne/ne/feed', ( in_array( 'src_opis', array_column( $p['sources'], 'id' ), true ) ? 'da' : 'ne' ) . '/' . ( isset( $p['vars']['src_opis_url'] ) ? 'da' : 'ne' ) . '/' . ( isset( Profiles::values( $id )['src_opis_url'] ) ? 'da' : 'ne' ) . '/' . ( isset( Profiles::state( $id )['sources']['src_opis'] ) ? 'da' : 'ne' ) . '/' . implode( ',', (array) ( $p['require_sources'] ?? array() ) ) );
	// The removed feed now says something else; the others change too.
	$put( 'u-opis.xml', '<r>' . implode( '', array_map( static fn( $i ) => "<p><artikl>CBC-TEST-K82U-{$i}</artikl><opis>Opis B {$i}</opis></p>", $m ) ) . '</r>' );
	$put( 'u-zalihe.json', (string) wp_json_encode( array_map( static fn( $i ) => array( 'sifra' => "CBC-TEST-K82U-{$i}", 'stanje' => 9 ), $m ) ) );
	$put( 'u-katalog.xml', '<items>' . implode( '', array_map( static fn( $i ) => "<item><code>CBC-TEST-K82U-{$i}</code><name>CBC test K82U {$i}</name><cijena>{$i}.75</cijena></item>", $m ) ) . '</items>' );
	$seen = $hits( 'u-opis.xml' );
	$cycle();
	$cycle();
	$check( 'dva ciklusa poslije: uklonjeni se ne dohvaća, njegov novi sadržaj ne ulazi', '0/ne', ( $hits( 'u-opis.xml' ) - $seen ) . '/' . ( str_contains( (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(data) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ), 'Opis B' ) ? 'da' : 'ne' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'proizvodi: bez duplikata, opis ostaje (zadnja vrijednost), zaliha i cijena iz aktivnih izvora', '12/12/12/12/Opis A 3/9/3.7500', $state() );
	$check( 'staging: nijedan redak ne traži uklonjeni izvor', 'feed', implode( ',', (array) ( Profiles::all()[ $id ]['require_sources'] ?? array() ) ) );

	echo "== Sigurnost\n";
	$r   = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k82-jedan', 'values' => array( 'url' => $base . 'prices.xml' ) ), $admin, false );
	$check( 'bez noncea: odbijeno', 403, $r['status'] );
	// A temporary subscriber of its own, removed right after.
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$sub = wp_insert_user( array( 'user_login' => 'cbc-test-k82-' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 32 ), 'role' => 'subscriber', 'user_email' => 'cbc-test-k82@example.invalid' ) );
	try {
		$before_sub = wp_json_encode( Profiles::all()['test-k82-jedan'] );
		foreach ( array( 'put', 'commit', 'drop', 'name', 'main_source' ) as $action ) {
			$check( "pretplatnik: {$action} odbijen", 403, cbc_test_call( array( Source_Edit::class, $action ), array( 'supplier' => 'test-k82-jedan', 'id' => 'feed', 'values' => array( 'url' => $base . 'prices.xml' ) ), (int) $sub, true )['status'] );
		}
		$check( 'pretplatnik: profil nepromijenjen', 'da', wp_json_encode( Profiles::all()['test-k82-jedan'] ) === $before_sub ? 'da' : 'ne' );
	} finally {
		wp_delete_user( (int) $sub );
	}
	$check( 'privremeni pretplatnik uklonjen', 'ne', get_userdata( (int) $sub ) ? 'da' : 'ne' );
	$r = $put_source( array( 'supplier' => 'test-k82-jedan' ), 'x.xml' );
	$r = $put_source( array( 'supplier' => 'test-k82-jedan' ), 'y.xml' );
	$check( 'novi test dok proba traje: odbijeno', 409, $r['status'] );
	$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'token' => 'nepostojeci', 'values' => array( 'url' => $base . 'prices.xml' ) ), $admin, true );
	$check( 'tuđi ili istekli nacrt: odbijeno', 410, $r['status'] );
	$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k82-dva', 'values' => array( 'transport' => 'ftp', 'url' => $base . 'prices.xml' ) ), $admin, true );
	$check( 'adresa koja ne odgovara vrsti izvora: odbijeno', 400, $r['status'] );

	echo "== 12. Predlošci\n";
	foreach ( Wizard::templates() as $tid => $tpl ) {
		$ok = 'ok';
		try {
			$profile = Profile::from_array( $tpl );
			$ok      = $profile->sources[0]['id'] === Profile::main( $tpl['sources'] ) ? 'ok' : 'promijenjeno';
		} catch ( \InvalidArgumentException $e ) {
			$ok = $e->getMessage();
		}
		$check( "predložak {$tid}: valjan, glavni izvor isti", 'ok', $ok );
	}
} finally {
	$removed = $clean();
	printf( "      uklonjeno: dobavljači test-k82-*, %d proizvoda\n", $removed );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k82.php" "$WORK" "$PORT" "$RESET" 2>&1 | tee "$WORK/out.txt"
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
