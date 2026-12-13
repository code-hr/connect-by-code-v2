#!/usr/bin/env bash
# Ručna provjera koraka 8.8.1 (hijerarhijski referentni izvori i kategorije): stablo (identifikator
# zapisa, roditelja i naziv) gradi pune putanje iz neporedanih zapisa bilo koje dubine i prepoznaje
# kružne i nepostojeće roditelje, iste identifikatore s različitim podacima i iste pune putanje (takvi
# se zapisi nikad ne povezuju proizvoljno); složeni ključ (više ključeva redom) pronalazi zapis stabla
# po punoj putanji; drugo stablo (prijevod) povezuje se po identifikatoru i daje prikazne nazive
# kategorija, a prijevod koji nedostaje zadržava izvorni naziv; identitet kategorije ostaje putanja
# (marže, isključene kategorije, marže brenda u kategoriji, zrcaljene kategorije trgovine se ne
# preimenuju ni dupliciraju); primjer mapiranja i uvoz istim pravilom ne upisuju proturječne
# vrijednosti; pregled veze prije potvrde; lokalni podaci za analizu bez poziva dobavljaču.
#
# U trgovinu piše samo vlastite podatke: dobavljači test-k881*, SKU CBC-TEST-K881-* samo u stagingu
# (bez uvoza u WooCommerce), pravila tih dobavljača, nacrti ove provjere i kategorije trgovine
# "K881 …" koje sama napravi i na kraju ukloni. Nijedan HTTP zahtjev ne izlazi (filtar ih odbija i
# broji). Ograničenja poziva (cbc_recent): vraćaju se samo zapisi ove provjere. Globalne postavke,
# pravi dobavljači, njihovi proizvodi i kategorije te korisničke datoteke se ne diraju.
#
# Opcionalno --also MAPA: kopije stvarnih ALSO datoteka (catalog.xml, apoc-en.txt, apoc-hr.txt);
# provjera ih još jednom kopira u privremenu mapu i čita samo te kopije, na testnom dobavljaču s
# mapiranjem kataloga ALSO-a (samo čitanje profila). Bez mape taj dio se preskače.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-1.sh                  # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-1.sh --reset          # ukloni ostatke, pa provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-1.sh --also ~/kopije  # i stvarni podaci
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0
ALSO=""

while [ $# -gt 0 ]; do
	case "$1" in
		--reset) RESET=1 ;;
		--also) ALSO="$(cd "${2:?--also traži mapu}" && pwd)" || exit 2; shift ;;
		*) echo "Nepoznat argument: $1 (dopušteno: --reset, --also MAPA)" >&2; exit 2 ;;
	esac
	shift
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak881)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k881.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Import\Tree;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;

global $wpdb;

[ $work, $reset, $also ] = array_pad( $args, 3, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info  = static fn( string $text ) => printf( "INFO  %s\n", $text );
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$id    = 'test-k881';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$feed  = Schema::feed();

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$products = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$terms    = (int) wp_count_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );

// The call limits as they are: only this check's records go back (tests/recent-guard.php).
cbc_test_recent_start( "{$work}/recent.backup" );

// No request leaves the shop: every HTTP call is refused and counted.
$calls = 0;
add_filter(
	'pre_http_request',
	static function () use ( &$calls ) {
		++$calls;

		return new \WP_Error( 'http_request_failed', 'CBC test K881: bez HTTP zahtjeva' );
	},
	1
);

$tokens = array();
$made   = array();
$clean  = static function () use ( $wpdb, &$tokens, &$made ): void {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	foreach ( array_keys( Profiles::all() ) as $pid ) {
		if ( str_starts_with( (string) $pid, 'test-k881' ) ) {
			while ( Staging::forget( (string) $pid, 5000 ) ) {
				continue;
			}
			Rules::delete( (string) $pid );
			Profiles::delete( (string) $pid );
			as_unschedule_all_actions( Scheduler::LOCAL, array( (string) $pid ), Scheduler::GROUP );
		}
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k881%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	// Shop categories this check made (mirror), children first.
	foreach ( array_reverse( array_unique( $made ) ) as $term ) {
		wp_delete_term( (int) $term, 'product_cat' );
	}
	$made = array();
};

$write = static function ( string $name, array $rows, string $sep = ';' ) use ( $work ): string {
	$path = "{$work}/{$name}";
	file_put_contents( $path, implode( "\n", array_map( static fn( $r ) => implode( $sep, $r ), $rows ) ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$row    = static fn( string $sku, string $supplier = 'test-k881' ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $supplier, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}

	return '';
};
$has  = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$path = static fn( $levels ) => implode( ' > ', (array) $levels );

wp_set_current_user( $admin );

if ( '1' === $reset ) {
	$clean();
	echo "      --reset: uklonjeni ostaci ranijih pokretanja (dobavljači test-k881*)\n";
}

$profiles = get_option( 'cbc_profiles' );

try {
	echo "== 1. Rekonstrukcija stabla (Tree::build): neporedani zapisi, bilo koja dubina, greške\n";
	// Children before their parents, a name twice under different parents, a missing parent, a cycle, one id twice with different data.
	$nodes = array(
		'13' => array( '11', 'Gaming' ),
		'10' => array( '', 'ROOT' ),
		'11' => array( '1', 'Notebooks' ),
		'1'  => array( '10', 'Computers' ),
		'14' => array( '1', 'Desktops' ),
		'15' => array( '14', 'Gaming' ),
		'16' => array( '15', 'Level 4' ),
		'90' => array( '99', 'Orphan' ),
		'93' => array( '90', 'Under orphan' ),
		'91' => array( '92', 'Loop A' ),
		'92' => array( '91', 'Loop B' ),
		'94' => array( '91', 'Under loop' ),
		'95' => null,
	);
	$b = Tree::build( $nodes, array( 'root' => 'empty', 'drop' => false ) );
	$check( 'neporedani zapisi: dijete prije roditelja dobiva punu putanju', 'ROOT > Computers > Notebooks > Gaming', $path( $b['paths']['13'] ?? array() ) );
	$check( 'četvrta razina', 'ROOT > Computers > Desktops > Gaming > Level 4', $path( $b['paths']['16'] ?? array() ) );
	$check( 'isti naziv pod različitim roditeljima: različite putanje, prebrojano', 'da/1', $yn( $b['paths']['13'] !== $b['paths']['15'] ) . '/' . $b['stats']['same_name'] );
	$check( 'nepostojeći roditelj: missing, zapis ispod njega parent', 'missing/parent', ( $b['errors']['90'] ?? '-' ) . '/' . ( $b['errors']['93'] ?? '-' ) );
	$check( 'kružni roditelji: oba cycle, zapis ispod parent', 'cycle/cycle/parent', ( $b['errors']['91'] ?? '-' ) . '/' . ( $b['errors']['92'] ?? '-' ) . '/' . ( $b['errors']['94'] ?? '-' ) );
	$check( 'isti identifikator s različitim podacima: conflict', 'conflict', $b['errors']['95'] ?? '-' );
	$check( 'zapisi s greškom nemaju putanju (nikad proizvoljno)', '0', count( array_intersect_key( $b['paths'], array_flip( array( '90', '93', '91', '92', '94', '95' ) ) ) ) );
	$b = Tree::build( $nodes, array( 'root' => 'empty', 'drop' => true ) );
	$check( 'izostavljen korijen', 'Computers > Notebooks > Gaming / korijen bez putanje', $path( $b['paths']['13'] ) . ' / ' . ( array() === $b['paths']['10'] ? 'korijen bez putanje' : $path( $b['paths']['10'] ) ) );
	$self = Tree::build( array( 'A' => array( 'A', 'Top' ), 'B' => array( 'a', 'Child' ) ), array( 'root' => 'self' ) );
	$check( 'korijen koji je sam sebi roditelj; identifikatori bez razlike velikih i malih slova', 'Top > Child', $path( $self['paths']['B'] ?? array() ) );
	$deep = array( 'n0' => array( '', 'L0' ) );
	for ( $i = 1; $i <= Tree::MAX_LEVELS + 5; $i++ ) {
		$deep[ 'n' . $i ] = array( 'n' . ( $i - 1 ), 'L' . $i );
	}
	$d = Tree::build( $deep, array() );
	$check( 'dubina do ' . Tree::MAX_LEVELS . ' razina; dublje deep, ispod parent (sigurnosna granica)', Tree::MAX_LEVELS . '/deep/parent', count( $d['paths'][ 'n' . ( Tree::MAX_LEVELS - 1 ) ] ?? array() ) . '/' . ( $d['errors'][ 'n' . Tree::MAX_LEVELS ] ?? '-' ) . '/' . ( $d['errors'][ 'n' . ( Tree::MAX_LEVELS + 5 ) ] ?? '-' ) );
	$same = Tree::build( array( '1' => array( '', 'A' ), '2' => array( '1', 'B' ), '3' => array( '1', 'B' ) ), array() );
	$check( 'dva zapisa iste pune putanje: same (ne povezuje se nijedan)', '2/1', count( $same['same'] ) . '/' . $same['stats']['same_path'] );
	$fb = Tree::build( array( '1' => array( '', 'Računala' ), '2' => array( '1', '' ), '3' => array( '1', '' ) ), array(), array( '2' => 'Notebooks' ) );
	$check( 'prazan naziv: naziv iz povezanog stabla; bez njega unnamed (bez izmišljanja)', 'Računala > Notebooks/unnamed', $path( $fb['paths']['2'] ?? array() ) . '/' . ( $fb['errors']['3'] ?? '-' ) );

	echo "== 2. Profil: stablo, puna putanja i složeni ključ\n";
	$src = static fn( string $sid, array $fields, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => ucfirst( $sid ), 'transport' => 'http', 'url' => "https://k881.example.com/{$sid}", 'format' => 'csv', 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'fields' => $fields ), $more );
	$tree = array( 'id' => 'id', 'parent' => 'parent', 'name' => 'name', 'root' => 'empty', 'drop' => true );
	$cat  = $src( 'catalog', array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => array( 'grp', 'sub', 'leaf' ) ) );
	$base = array( 'id' => "{$id}-v", 'name' => 'v', 'require_sources' => array( 'catalog' ) );
	$check( 'stablo bez veze se odbija', 'da', $has( $throws( static fn() => Profile::from_array( $base + array( 'sources' => array( $cat, $src( 'en', array( 'sku' => 'id' ), array( 'tree' => $tree ) ) ) ) ) ), 'stablo' ) );
	$check( 'puna putanja bez stabla se odbija', 'da', $has( $throws( static fn() => Profile::from_array( $base + array( 'sources' => array( $cat, $src( 'en', array( 'sku' => '#path' ), array( 'link' => array( 'source' => 'catalog', 'to' => 'grp' ) ) ) ) ) ) ), 'puna putanja' ) );
	$check( 'složeni ključ bez pune putanje se odbija', 'da', $has( $throws( static fn() => Profile::from_array( $base + array( 'sources' => array( $cat, $src( 'en', array( 'sku' => 'id' ), array( 'link' => array( 'source' => 'catalog', 'to' => array( 'grp', 'sub' ) ) ) ) ) ) ) ), 'složeni ključ' ) );
	$check( 'stablo treba tri različita ključa', 'da', $has( $throws( static fn() => Profile::from_array( $base + array( 'sources' => array( $cat, $src( 'en', array( 'sku' => '#path' ), array( 'tree' => array( 'id' => 'id', 'parent' => 'id', 'name' => 'name' ), 'link' => array( 'source' => 'catalog', 'to' => array( 'grp', 'sub' ) ) ) ) ) ) ) ), 'tri različita' ) );
	$ok = Profile::from_array( $base + array( 'sources' => array( $cat, $src( 'en', array( 'sku' => '#path' ), array( 'tree' => $tree, 'link' => array( 'source' => 'catalog', 'to' => array( 'grp', 'sub', 'leaf' ) ) ) ) ) ) );
	$check( 'ispravno: glavni izvor čita putanju svojih ključeva redom (capture)', '{"en":{"path":["grp","sub","leaf"]}}', wp_json_encode( $ok->source_by_id( 'catalog' )['capture'] ) );
	$check( 'ključ putanje: razine kao kategorije (prazna razina izostavljena, bez razlike velikih slova)', 'da/da', $yn( Profile::path_key( array( 'A', '', 'B' ) ) === Profile::path_key( array( 'a', 'B ' ) ) ) . '/' . $yn( Profile::path_key( array( 'A B' ) ) !== Profile::path_key( array( 'A', 'B' ) ) ) );

	echo "== 3. Komponenta veze (Field_Map::link): jedan parser za mapiranje, popis izvora i primjer\n";
	$own = array( 'id', 'parent', 'name' );
	$par = array( 'catalog' => array( 'grp', 'sub', 'leaf', 'sku' ) );
	$l   = Field_Map::link( array( 'source' => 'catalog', 'key' => '#path', 'to' => array( 'grp', 'sub', 'leaf' ), 'tree' => $tree ), $own, $par, 'EN' );
	$check( 'stablo i složeni ključ', '#path/grp,sub,leaf/id', $l['key'] . '/' . implode( ',', (array) $l['link']['to'] ) . '/' . $l['tree']['id'] );
	$check( 'bez ključa povezanog izvora: nije dovršeno (null)', 'null', wp_json_encode( Field_Map::link( array( 'source' => 'catalog', 'key' => '#path', 'to' => array(), 'tree' => $tree ), $own, $par, 'EN' ) ) );
	$check( 'ključ koji izvor nema se ne prihvaća', 'null', wp_json_encode( Field_Map::link( array( 'source' => 'catalog', 'key' => '#path', 'to' => array( 'grp', 'nema' ), 'tree' => $tree ), $own, $par, 'EN' ) ) );
	$check( 'puna putanja bez stabla: jasna greška', 'da', $has( $throws( static fn() => Field_Map::link( array( 'source' => 'catalog', 'key' => '#path', 'to' => array( 'grp' ) ), $own, $par, 'EN' ) ), 'Izvor je stablo' ) );
	$check( 'stablo bez povezanog izvora: jasna greška', 'da', $has( $throws( static fn() => Field_Map::link( array( 'source' => '', 'key' => 'id', 'tree' => $tree ), $own, $par, 'EN' ) ), 'stablo se povezuje' ) );
	$check( 'jednostavno spajanje po šifri ostaje jednostavno', '{"key":"id","link":[],"tree":[]}', wp_json_encode( Field_Map::link( array( 'source' => '', 'key' => 'id' ), $own, $par, 'X' ) ) );

	echo "== 4. Testni dobavljač: katalog + EN stablo (složeni ključ) + HR stablo (prijevod po identifikatoru) + izvor s proturječnim zapisima\n";
	$catalog = $write(
		'catalog.csv',
		array(
			array( 'sku', 'name', 'cost', 'stock', 'grp', 'sub', 'leaf', 'txt', 'extra' ),
			array( 'CBC-TEST-K881-1', 'Prvi', '10', '5', 'K881 Computers', 'K881 Notebooks', 'K881 Gaming', 'T1', 'puno' ),
			array( 'CBC-TEST-K881-2', 'Drugi', '10', '5', 'K881 Computers', 'K881 Notebooks', 'K881 Business', 'T2', '' ),
			array( 'CBC-TEST-K881-3', 'Treći', '10', '5', 'K881 Computers', 'K881 Desktops', 'K881 Gaming', '', '' ),
			array( 'CBC-TEST-K881-4', 'Četvrti', '10', '5', 'K881 Audio', 'K881 Speakers', '', '', '' ),
			array( 'CBC-TEST-K881-5', 'Peti', '10', '5', 'K881 Audio', 'K881 Headphones', 'K881 Wireless', '', '' ),
			array( 'CBC-TEST-K881-6', 'Šesti', '10', '5', 'K881 Phones', 'K881 Smart', 'K881 X', '', '' ),
			array( 'CBC-TEST-K881-7', 'Sedmi', '10', '5', '', '', '', '', '' ),
		)
	);
	$en_rows = array(
		array( 'id', 'parent', 'name' ),
		array( '13', '11', 'K881 Gaming' ),
		array( '10', '', 'ROOT' ),
		array( '11', '1', 'K881 Notebooks' ),
		array( '1', '10', 'K881 Computers' ),
		array( '12', '11', 'K881 Business' ),
		array( '2', '10', 'K881 Audio' ),
		array( '21', '2', 'K881 Speakers' ),
		array( '22', '2', 'K881 Headphones' ),
		array( '23', '22', 'K881 Wireless' ),
		array( '14', '1', 'K881 Desktops' ),
		array( '15', '14', 'K881 Gaming' ),
		array( '4', '10', 'K881 Phones' ),
		array( '90', '99', 'K881 Orphan' ),
		array( '91', '92', 'K881 Loop A' ),
		array( '92', '91', 'K881 Loop B' ),
	);
	$hr_names = array( '10' => 'KORIJEN', '1' => 'K881 Računala', '11' => 'K881 Prijenosna', '13' => 'K881 Igraća', '2' => 'K881 Zvuk', '21' => 'K881 Zvučnici', '22' => '', '23' => 'K881 Bežične', '14' => 'K881 Stolna', '15' => 'K881 Igraća', '4' => 'K881 Telefoni' );
	$hr_file  = static function ( array $names, string $file ) use ( $en_rows, $write ): string {
		$rows = array( array( 'id', 'parent', 'name' ) );
		foreach ( array_slice( $en_rows, 1 ) as $r ) {
			// 12 (Business) has no record here: a missing translation.
			if ( isset( $names[ $r[0] ] ) ) {
				$rows[] = array( $r[0], $r[1], $names[ $r[0] ] );
			}
		}

		return $write( $file, $rows, "\t" );
	};
	$en   = $write( 'en.tsv', $en_rows, "\t" );
	$hr   = $hr_file( $hr_names, 'hr.tsv' );
	$inf  = $write( 'info.csv', array( array( 'id', 'brand' ), array( 'T1', 'Alpha' ), array( 'T1', 'Beta' ), array( 'T2', 'Gamma' ) ) );
	$file = static fn( string $sid, array $fields, string $f, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => strtoupper( $sid ), 'transport' => 'file', 'url' => '', 'path' => $f, 'format' => 'csv', 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'fields' => $fields ), $more );
	$sources = array(
		$file( 'catalog', array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => array( 'grp', 'sub', 'leaf' ) ), $catalog ),
		$file( 'info', array( 'sku' => 'id', 'brand' => 'brand' ), $inf, array( 'link' => array( 'source' => 'catalog', 'to' => 'txt' ) ) ),
		$file( 'en', array( 'sku' => '#path' ), $en, array( 'tree' => $tree, 'link' => array( 'source' => 'catalog', 'to' => array( 'grp', 'sub', 'leaf' ) ) ) ),
		$file( 'hr', array( 'sku' => 'id' ), $hr, array( 'tree' => $tree + array( 'label' => true ), 'link' => array( 'source' => 'en', 'to' => 'id' ) ) ),
	);
	Profiles::save( array( 'id' => $id, 'name' => 'CBC test K881', 'require_sources' => array( 'catalog' ), 'sources' => $sources ) );
	$res = ( new Fetcher() )->run( Profiles::get( $id ) );
	$ok  = Resolver::run( Profiles::get( $id ) );
	$check( 'svi izvori stageani i razriješeni, bez mreže', 'ok,ok,ok,ok/da/0', implode( ',', array_column( $res, 'status' ) ) . '/' . $yn( $ok ) . '/' . $calls );
	$state = Profiles::state( $id );
	$st    = (array) ( $state['trees']['en']['stats'] ?? array() );
	$check( 'EN stablo: zapisa, s putanjom (korijen izostavljen), greške (missing, cycle)', '15/11/{"missing":1,"cycle":2}', ( $st['nodes'] ?? '-' ) . '/' . ( $st['paths'] ?? '-' ) . '/' . wp_json_encode( $st['faults'] ?? null ) );
	$check( 'HR stablo: prazan naziv zadržava EN naziv (1)', '1', $state['trees']['hr']['stats']['fallback'] ?? '-' );
	$check( 'proizvod 1: HR prikazni nazivi (složeni ključ → EN putanja → HR po identifikatoru)', 'K881 Računala > K881 Prijenosna > K881 Igraća', $path( $row( 'CBC-TEST-K881-1' )['category_label'] ?? array() ) );
	$check( 'proizvod 3: isti naziv lista pod drugim roditeljem', 'K881 Računala > K881 Stolna > K881 Igraća', $path( $row( 'CBC-TEST-K881-3' )['category_label'] ?? array() ) );
	$check( 'proizvod 4: prazna razina izostavljena kao u kategorijama', 'K881 Zvuk > K881 Zvučnici', $path( $row( 'CBC-TEST-K881-4' )['category_label'] ?? array() ) );
	$check( 'proizvod 5: prijevod koji nedostaje zadržava EN naziv', 'K881 Zvuk > K881 Headphones > K881 Bežične', $path( $row( 'CBC-TEST-K881-5' )['category_label'] ?? array() ) );
	$check( 'proizvod 2: HR zapis ne postoji, bez prikaznih naziva (EN putanja ostaje)', '-/K881 Computers > K881 Notebooks > K881 Business', ( isset( $row( 'CBC-TEST-K881-2' )['category_label'] ) ? 'ima' : '-' ) . '/' . $path( $row( 'CBC-TEST-K881-2' )['category_path'] ?? array() ) );
	$check( 'proizvod 6: putanja koje nema u stablu, bez naziva', '-', isset( $row( 'CBC-TEST-K881-6' )['category_label'] ) ? 'ima' : '-' );
	$check( 'identitet kategorije ostaje EN putanja (category_path)', 'K881 Computers > K881 Notebooks > K881 Gaming', $path( $row( 'CBC-TEST-K881-1' )['category_path'] ?? array() ) );
	$cnt = (array) ( $state['links']['counts'] ?? array() );
	$check( 'brojevi veze: EN pronađen za 5 od 6 proizvoda s kategorijom, HR za 4', '5/6/4/5', ( $cnt['en']['found'] ?? '-' ) . '/' . ( $cnt['en']['named'] ?? '-' ) . '/' . ( $cnt['hr']['found'] ?? '-' ) . '/' . ( $cnt['hr']['named'] ?? '-' ) );
	$check( 'proturječni zapisi (T1: Alpha i Beta): brend se ne upisuje, prebrojano; T2 upisan', '-/1/Gamma', ( $row( 'CBC-TEST-K881-1' )['brand'] ?? '-' ) . '/' . ( $cnt['info']['conflicts'] ?? '-' ) . '/' . ( $row( 'CBC-TEST-K881-2' )['brand'] ?? '-' ) );
	$nodes = Categories::tree( $id );
	$key   = Rules::key( array( 'K881 Computers', 'K881 Notebooks', 'K881 Gaming' ) );
	$check( 'stablo kategorija dobavljača: HR naziv uz čvor, ključ EN putanja', 'K881 Računala > K881 Prijenosna > K881 Igraća', $path( $nodes[ $key ]['label'] ?? array() ) );

	echo "== 5. Stabilnost kategorija: promjena naziva ili jezika ne mijenja konfiguraciju\n";
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_category( array( 'K881 Computers', 'K881 Notebooks' ), array( 'term' => null, 'margin' => 0.2 ) );
	$rules->set_excluded( array( array( 'K881 Audio', 'K881 Headphones' ) ) );
	$rules->set_brand( 'Gamma', 0.3, array( 'K881 Computers', 'K881 Notebooks' ) );
	$rules->set_unmapped( 'mirror' );
	$rules->save();
	// The mirror makes shop categories with the display names; they are this check's own and go at the end.
	$cats = new Categories( Rules::for( Profiles::get( $id ) ) );
	$term = $cats->resolve( $row( 'CBC-TEST-K881-1' )['category_path'], Categories::label( $row( 'CBC-TEST-K881-1' ) ) );
	$cats->save();
	$made  = array_merge( $made, $cats->above( $row( 'CBC-TEST-K881-1' )['category_path'] ), array( $term ) );
	$names = array_map( static fn( $t ) => get_term( $t, 'product_cat' )->name, array_merge( $cats->above( $row( 'CBC-TEST-K881-1' )['category_path'] ), array( $term ) ) );
	$check( 'nova kategorija trgovine dobiva prikazni (HR) naziv', 'K881 Računala > K881 Prijenosna > K881 Igraća', implode( ' > ', $names ) );
	$hash_mirror = Rules::for( Profiles::get( $id ) )->hash();
	// Another language: the names change, the paths (identity) stay.
	$hr2 = $hr_file( array_replace( $hr_names, array( '1' => 'K881 Rechner', '11' => 'K881 Laptops', '13' => 'K881 Spiele' ) ), 'hr2.tsv' );
	$hrs = Profiles::all()[ $id ];
	$hrs['sources'][3]['path'] = $hr2;
	Profiles::save( $hrs );
	$res = ( new Fetcher() )->run( Profiles::get( $id ), 'hr' );
	Resolver::run( Profiles::get( $id ) );
	$check( 'novi nazivi stižu proizvodima (lokalno, bez mreže)', 'K881 Rechner > K881 Laptops > K881 Spiele/0', $path( $row( 'CBC-TEST-K881-1' )['category_label'] ?? array() ) . '/' . $calls );
	$after_nodes = Categories::tree( $id );
	$check( 'ključevi kategorija dobavljača nepromijenjeni', md5( wp_json_encode( array_keys( $nodes ) ) ), md5( wp_json_encode( array_keys( $after_nodes ) ) ) );
	$check( 'marže, isključene kategorije, marže brenda u kategoriji i memorija zrcaljenja nepromijenjene', $hash_mirror, Rules::for( Profiles::get( $id ) )->hash() );
	$r = Rules::for( Profiles::get( $id ) );
	$check( 'marža kategorije i brenda u kategoriji i dalje vrijede', '0.2/0.3/da', $r->margin( 'CBC-TEST-K881-1', '', $row( 'CBC-TEST-K881-1' )['category_path'] )['margin'] . '/' . $r->margin( 'CBC-TEST-K881-2', 'Gamma', $row( 'CBC-TEST-K881-2' )['category_path'] )['margin'] . '/' . $yn( $r->excluded( $row( 'CBC-TEST-K881-5' )['category_path'] ) ) );
	$cats2 = new Categories( Rules::for( Profiles::get( $id ) ) );
	$again = $cats2->resolve( $row( 'CBC-TEST-K881-1' )['category_path'], Categories::label( $row( 'CBC-TEST-K881-1' ) ) );
	$check( 'postojeća kategorija trgovine: ista, bez duplikata i bez preimenovanja', $term . '/K881 Igraća/0', $again . '/' . get_term( $again, 'product_cat' )->name . '/' . $cats2->created );
	$check( 'zrcaljenje pamti kategoriju po EN putanji (identitet), ne po nazivu', $term, Rules::for( Profiles::get( $id ) )->mirrored( Rules::key( $row( 'CBC-TEST-K881-1' )['category_path'] ) ) );

	echo "== 5b. Spremljena promjena referentnog izvora: lokalna obrada odmah (Cycle::refresh)\n";
	// The queue runs here, in this process (no async runner of its own).
	add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
	Cycle::refresh( $id );
	$check( 'bez zastarjelog izvora ništa se ne stavlja u red', 'ne', $yn( as_has_scheduled_action( Scheduler::LOCAL, array( $id ), Scheduler::GROUP ) ) );
	$hrs['sources'][3]['path'] = $hr_file( array_replace( $hr_names, array( '13' => 'K881 Igre' ) ), 'hr3.tsv' );
	Profiles::save( $hrs );
	$applied = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'applied'", $id ) );
	Cycle::refresh( $id );
	$queued = as_has_scheduled_action( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
	as_unschedule_all_actions( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
	Cycle::local( $id );
	$check( 'zadatak u redu; nazivi stižu bez dohvata i bez primjene na proizvode', 'da/K881 Računala > K881 Prijenosna > K881 Igre/0/0/ne', $yn( $queued ) . '/' . $path( $row( 'CBC-TEST-K881-1' )['category_label'] ?? array() ) . '/' . $calls . '/' . ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'applied'", $id ) ) - $applied ) . '/' . $yn( (bool) Fetcher::stale( Profiles::get( $id ) ) ) );
	$check( 'ključevi kategorija i pravila i dalje nepromijenjeni', md5( wp_json_encode( array_keys( $nodes ) ) ) . '/' . $hash_mirror, md5( wp_json_encode( array_keys( Categories::tree( $id ) ) ) ) . '/' . Rules::for( Profiles::get( $id ) )->hash() );

	echo "== 6. Proba: primjer prati složeni ključ i stablo, proturječje kao uvoz; pregled veze\n";
	$pd                       = array( 'id' => "{$id}-probe", 'name' => 'CBC test K881 proba', 'require_sources' => array( 'catalog' ), 'sources' => $sources );
	$pd['sources'][3]['path'] = $hr;
	$token                    = Probe::start( $pd, array(), true );
	$tokens[]                 = $token;
	cbc_test_probe( $token );
	$dr = get_transient( Probe::DRAFT . $token );
	$ex = (array) ( $dr['probe']['example']['pool'][0] ?? array() );
	$check( 'proba gotova', 'done', $dr['probe']['status'] ?? '-' );
	$check( 'primjer je proizvod 1 (najviše popunjenih vrijednosti)', 'CBC-TEST-K881-1', $ex['sku'] ?? '-' );
	$f = json_decode( (string) wp_json_encode( $ex['found'] ?? array() ), true );
	$check( 'primjer: EN zapis po punoj putanji (složeni ključ)', 'K881 Gaming/11', ( $f['en']['#path']['name'][0] ?? '-' ) . '/' . ( $f['en']['#path']['parent'][0] ?? '-' ) );
	$check( 'primjer: HR zapis istog proizvoda po identifikatoru', 'K881 Igraća', $f['hr']['id']['name'][0] ?? '-' );
	$check( 'primjer: proturječne vrijednosti označene, ne zadnja (kao uvoz: brend se ne upisuje)', 'Alpha,Beta/da/-', implode( ',', (array) ( $f['info']['id']['brand'] ?? array() ) ) . '/' . $yn( ! empty( $f['info']['id']['#conflict']['brand'] ) ) . '/' . ( $row( 'CBC-TEST-K881-1' )['brand'] ?? '-' ) );
	$view = Probe::preview_text( Probe::link_preview( $dr, $dr['profile']['sources'], 'en' ) );
	$pv   = Probe::link_preview( $dr, $dr['profile']['sources'], 'en' );
	$check( 'pregled EN: 5 od 6 proizvoda, putanja 5 od 6, jedna s praznom razinom', '5/6/5/6/1', $pv['match']['matched'] . '/' . $pv['match']['named'] . '/' . $pv['match']['found'] . '/' . $pv['match']['distinct'] . '/' . $pv['match']['gaps'] );
	$check( 'pregled EN: greške stabla s primjerima', 'missing,cycle', implode( ',', array_keys( (array) $pv['faults'] ) ) );
	$check( 'pregled EN: primjer putanje i nepronađena', 'K881 Computers > K881 Notebooks > K881 Gaming → K881 Computers > K881 Notebooks > K881 Gaming / K881 Phones > K881 Smart > K881 X', $pv['found'][0]['from'] . ' → ' . $pv['found'][0]['path'] . ' / ' . ( $pv['missing'][0]['from'] ?? '-' ) );
	$pv = Probe::link_preview( $dr, $dr['profile']['sources'], 'hr' );
	$check( 'pregled HR: EN zapisa s HR zapisom 11 od 15; primjer EN putanja → HR putanja', '11/15/K881 Computers > K881 Notebooks > K881 Gaming → K881 Računala > K881 Prijenosna > K881 Igraća', $pv['match']['matched'] . '/' . $pv['match']['named'] . '/' . ( $pv['found'][0]['from'] ?? '-' ) . ' → ' . ( $pv['found'][0]['path'] ?? '-' ) );
	$info( 'pregled EN (tekst): ' . implode( ' ', $view['lines'] ) );
	$check( 'proba i pregled bez mreže; ograničenje poziva netaknuto', '0', $calls );

	echo "== 7. Lokalni podaci za analizu: zadržana kopija bez poziva, učitana datoteka nije dohvat\n";
	$hp                            = $pd;
	$hp['id']                      = "{$id}-local";
	$hp['sources']                 = array( $src( 'catalog', $pd['sources'][0]['fields'] ) );
	$hp['sources'][0]['min_interval'] = 600;
	$token2                        = Probe::start( $hp, array(), true, array( 'local' => array( 'catalog' => 'kept' ) ) );
	$tokens[]                      = $token2;
	cbc_test_probe( $token2 );
	$d2 = get_transient( Probe::DRAFT . $token2 );
	$check( 'zadržane kopije nema: jasna greška, bez poziva', 'failed/da/0', ( $d2['probe']['status'] ?? '-' ) . '/' . $has( (string) ( $d2['errors']['catalog'] ?? '' ), 'nema zadržane lokalne kopije' ) . '/' . $calls );
	$copy = "{$work}/upload.csv";
	copy( $catalog, $copy );
	$token3   = Probe::start( $hp, array(), true, array( 'local' => array( 'catalog' => $copy ) ) );
	$tokens[] = $token3;
	cbc_test_probe( $token3 );
	$d3  = get_transient( Probe::DRAFT . $token3 );
	$key = \ConnectByCode\Source\Recent::key( Probe::profile( $d3 )->source_by_id( 'catalog' ), Probe::profile( $d3 ) );
	$check( 'učitana datoteka: analizirana (7 zapisa), oznaka file, nije zadržana kopija ni poziv', 'done/7/file/ne/0', ( $d3['probe']['status'] ?? '-' ) . '/' . ( $d3['probe']['sources']['catalog']['records'] ?? '-' ) . '/' . ( $d3['probe']['sources']['catalog']['local'] ?? '-' ) . '/' . $yn( null !== \ConnectByCode\Source\Recent::kept( $key ) ) . '/' . $calls );
	$check( 'učitana datoteka ne troši ograničenje poziva', '0', \ConnectByCode\Source\Recent::wait( $key, 600 ) );

	if ( '' !== $also ) {
		echo "== 8. Stvarni podaci ALSO (kopije datoteka u privremenoj mapi; bez mreže, bez uvoza)\n";
		$by_name = array_column( (array) ( $profiles['also']['sources'] ?? array() ), null, 'name' );
		$copies  = array();
		foreach ( array( 'catalog' => 'catalog.xml', 'en' => 'apoc-en.txt', 'hr' => 'apoc-hr.txt' ) as $k => $name ) {
			if ( is_readable( "{$also}/{$name}" ) ) {
				copy( "{$also}/{$name}", "{$work}/also-{$name}" );
				$copies[ $k ] = "{$work}/also-{$name}";
			}
		}
		if ( 3 !== count( $copies ) || ! isset( $by_name['Katalog'] ) ) {
			$info( 'PRESKOČENO: nema kopija ALSO datoteka ili profila ALSO' );
		} else {
			$acat  = array_intersect_key( $by_name['Katalog'], array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal', 'fields' ) ) );
			$atree = array( 'id' => 'CategoryIDN', 'parent' => 'ParentCategoryIDN', 'name' => 'CategoryText', 'root' => 'empty', 'drop' => true );
			$parts = array( 'WEB_NadGrupa', 'WEB_Grupa', 'WEB_Podgrupa' );
			$fake  = static fn( string $sid, array $spec, array $more = array() ) => array_merge( $spec, array( 'id' => $sid, 'name' => $sid, 'transport' => 'http', 'url' => "https://k881.example.com/{$sid}", 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock' ), $more );
			$asrc  = array(
				$fake( 'catalog', $acat ),
				$fake( 'en', array( 'format' => 'csv', 'fields' => array( 'sku' => '#path' ) ), array( 'tree' => $atree, 'link' => array( 'source' => 'catalog', 'to' => $parts ) ) ),
				$fake( 'hr', array( 'format' => 'csv', 'fields' => array( 'sku' => 'CategoryIDN' ) ), array( 'tree' => $atree + array( 'label' => true ), 'link' => array( 'source' => 'en', 'to' => 'CategoryIDN' ) ) ),
			);
			Profiles::save( array( 'id' => "{$id}-also", 'name' => 'CBC test K881 ALSO', 'require_sources' => array( 'catalog' ), 'sources' => $asrc ) );
			$t   = microtime( true );
			$res = ( new Fetcher() )->run( Profiles::get( "{$id}-also" ), '', false, $copies );
			$t1  = microtime( true );
			$ok  = Resolver::run( Profiles::get( "{$id}-also" ) );
			$info( sprintf( 'staging %s u %.1f s, razrješavanje (sa stablima) %.1f s, vršna memorija %d MB', implode( ',', array_map( static fn( $r ) => $r['source'] . ':' . $r['status'] . ':' . $r['records'], $res ) ), $t1 - $t, microtime( true ) - $t1, memory_get_peak_usage( true ) / 1048576 ) );
			$astate = Profiles::state( "{$id}-also" );
			$acnt   = (array) ( $astate['links']['counts'] ?? array() );
			$check( 'svi izvori ok, razriješeno, bez mreže', 'ok,ok,ok/da/0', implode( ',', array_column( $res, 'status' ) ) . '/' . $yn( $ok ) . '/' . $calls );
			$check( 'EN stablo: 806 zapisa, 805 putanja (korijen X-Class izostavljen), bez grešaka', '806/805/[]', ( $astate['trees']['en']['stats']['nodes'] ?? '-' ) . '/' . ( $astate['trees']['en']['stats']['paths'] ?? '-' ) . '/' . wp_json_encode( $astate['trees']['en']['stats']['faults'] ?? null ) );
			$check( 'proizvodi s kategorijom pronađeni u EN i HR stablu', '11477/11477/11477', ( $acnt['en']['named'] ?? '-' ) . '/' . ( $acnt['en']['found'] ?? '-' ) . '/' . ( $acnt['hr']['found'] ?? '-' ) );

			// 228 or 230: the catalog's paths with their empty levels kept, or left out as the categories leave them out.
			$built = Tree::build(
				( static function ( string $file ): array {
					$out = array();
					foreach ( Readers::make( 'csv' )->records( $file, array( 'format' => 'csv' ) ) as $n ) {
						$out[ (string) $n->values( 'CategoryIDN' )[0] ] = array( (string) ( $n->values( 'ParentCategoryIDN' )[0] ?? '' ), (string) ( $n->values( 'CategoryText' )[0] ?? '' ) );
					}

					return $out;
				} )( $copies['en'] ),
				$atree
			);
			$tree_keep = array();
			foreach ( $built['paths'] as $p ) {
				$tree_keep[ implode( "\x1F", $p ) ] = true;
			}
			$keep = array();
			$drop = array();
			$all  = array();
			foreach ( Readers::make( $acat['format'] )->records( $copies['catalog'], array_merge( $acat, array( 'format' => $acat['format'] ) ) ) as $n ) {
				$levels = array_map( static fn( $k ) => (string) ( $n->values( $k )[0] ?? '' ), $parts );
				$all[ implode( "\x1F", $levels ) ] = true;
				if ( array_filter( $levels, 'strlen' ) ) {
					$keep[ implode( "\x1F", $levels ) ] = $levels;
					$drop[ Profile::path_key( $levels ) ]               = true;
				}
			}
			$found_keep = count( array_intersect_key( $keep, $tree_keep ) );
			$gaps       = array_filter( $keep, static fn( $l ) => in_array( '', $l, true ) );
			$check( 'kombinacija ključeva kataloga 230 = 229 putanja + prazna (proizvodi bez kategorije); doslovno spajanje (prazna razina zadržana) 228; kao kategorije (prazna razina izostavljena) svih 229', '230/229/228/229', count( $all ) . '/' . count( $drop ) . '/' . $found_keep . '/' . count( array_intersect_key( $drop, array_flip( array_map( array( Profile::class, 'path_key' ), $built['paths'] ) ) ) ) );
			$info( 'putanja koju doslovno spajanje ne nađe (zato 228): ' . implode( ' | ', array_map( static fn( $l ) => implode( ' > ', array_map( static fn( $x ) => '' === $x ? '(prazno)' : $x, $l ) ), $gaps ) ) . '; kao kategorija je to „Components > Memory”, koja u stablu postoji' );

			$anodes = Categories::tree( "{$id}-also" );
			$counts = array( 'hr' => 0, 'same' => 0, 'en' => 0, 'none' => 0 );
			$hr_raw = array();
			foreach ( Readers::make( 'csv' )->records( $copies['hr'], array( 'format' => 'csv' ) ) as $n ) {
				$hr_raw[ trim( (string) $n->values( 'CategoryIDN' )[0] ) ] = trim( (string) ( $n->values( 'CategoryText' )[0] ?? '' ) );
			}
			$en_by_path = array();
			foreach ( $built['paths'] as $nid => $p ) {
				$en_by_path[ mb_strtolower( implode( "\x1F", $p ) ) ] = $nid;
			}
			$examples = array();
			foreach ( $anodes as $node ) {
				$nid = $en_by_path[ mb_strtolower( implode( "\x1F", $node['path'] ) ) ] ?? null;
				if ( ! isset( $node['label'] ) ) {
					++$counts['none'];
				} elseif ( '' === ( $hr_raw[ $nid ] ?? '' ) ) {
					++$counts['en'];
				} elseif ( end( $node['label'] ) === end( $node['path'] ) ) {
					++$counts['same'];
				} else {
					++$counts['hr'];
					if ( 3 === count( $node['path'] ) && count( $examples ) < 5 ) {
						$examples[] = implode( ' > ', $node['label'] ) . '  (EN: ' . implode( ' > ', $node['path'] ) . ')';
					}
				}
			}
			$check( 'kategorije ALSO kataloga (čvorovi): HR prijevod + isti naziv u HR + bez HR naziva (zadržan EN) + bez prikaznog naziva = ukupno', count( $anodes ), array_sum( $counts ) );
			$info( sprintf( 'kategorija %d: s HR prijevodom %d, HR naziv jednak EN %d, bez HR naziva (zadržan EN) %d, bez prikaznog naziva %d', count( $anodes ), $counts['hr'], $counts['same'], $counts['en'], $counts['none'] ) );
			foreach ( $examples as $e ) {
				$info( 'HR putanja: ' . $e );
			}
			$info( 'HR stablo: ' . wp_json_encode( $astate['trees']['hr']['stats'] ?? null ) );
		}
	}
} catch ( \Throwable $e ) {
	$check( 'bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	wp_set_current_user( 0 );
	$clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	echo "      uklonjeno: dobavljači test-k881*, staging i indeksi, pravila, log, nacrti, kategorije ove provjere\n";
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( (array) $profiles ) ), md5( serialize( (array) get_option( 'cbc_profiles' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'proizvodi trgovine nisu stvoreni ni obrisani', $products, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$check( 'kategorije trgovine: samo vlastite, uklonjene', $terms, (int) wp_count_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ) );
	$check( 'nijedan HTTP zahtjev', '0', $calls );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

file_put_contents( "{$work}/result", $fails ? '1' : '0' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k881.php" "$WORK" "$RESET" "$ALSO" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")

if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ] && [ "$(cat "$WORK/result" 2>/dev/null)" = "0" ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
