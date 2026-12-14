#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7 (ALSO po stvarnom katalogu, neispravan odgovor umjesto feeda): za sve
# formate razlikuju se stvarno prazan izvor, pogrešna putanja zapisa (s predloženom pronađenom
# strukturom), neispravan format, HTML stranica, poruka dobavljača i nepotpun feed; poruke dobavljača
# su kratke i bez HTML-a, parametara adresa i tajni. Sinkronizacija s takvim odgovorom blokira izvor,
# ne povlači proizvode i ne mijenja zadržanu kopiju. Proba čarobnjaka kaže stvarni uzrok, a nacrt s
# ispravljenom putanjom čita već preuzetu datoteku bez novog poziva. Predložak ALSO odgovara strukturi
# stvarnog kataloga (sintetički uzorak u istoj strukturi, CLAUDE.md 2k).
#
# Dobavljač test-k8774 ima jedan HTTP izvor; "dobavljača" glumi filtar pre_http_request u ovom procesu
# (nijedan zahtjev ne izlazi iz trgovine) i broji pozive. Proizvodi su izolirani (SKU CBC-TEST-K8774-*).
# Na kraju se dobavljač, proizvodi, staging, veze, log, nacrti i lokalne kopije uklanjaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-4.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-4.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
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

WORK="$(mktemp -d -t cbc-korak8774)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k8774.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;

global $wpdb;

[ $work, $reset ] = $args;

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$id    = 'test-k8774';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

// The "supplier": answers for k8774.example.com only (its body also for an error status), counts the calls.
$calls = 0;
$body  = '';
$code  = 200;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$body, &$code ) {
		if ( 'k8774.example.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K8774: bez HTTP zahtjeva' );
		}
		++$calls;
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => array( 'content-type' => 'text/plain' ), 'body' => '', 'response' => array( 'code' => $code, 'message' => 'X' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

// Answers a supplier may give instead of its feed (an ALSO-like error page with credentials in a link).
$items   = static fn( array $n, string $tail = '</items>' ) => '<?xml version="1.0" encoding="UTF-8"?><items>' . implode( '', array_map( static fn( $i ) => "<item><key>CBC-TEST-K8774-{$i}</key><name>CBC test K8774 {$i}</name><cost>{$i}0.00</cost><q>5</q></item>", $n ) ) . $tail;
$page    = '<!DOCTYPE html><html><head><title>Error</title><style>p{color:red}</style><script>var x="j_p=tajna";</script></head><body><h1>Error type: com.wm.lang.flow.FlowException</h1><p>ErrorMessage: Critical Error occured, please contact b2b@example.com. For long running requests, please keep time interval between requests more than 5 min.</p><a href="https://b2b.example.com/invoke?j_u=korisnik&amp;j_p=tajna">ponovi</a></body></html>';
$also    = static fn( string $root = 'RecroKatalog' ) => '<?xml version="1.0" encoding="utf-8"?>' . "<{$root} ItemsCollected=\"3\">" . implode( '', array_map( static fn( $i ) => "<viewCustomerDiscount><BrojArtikla>10{$i}</BrojArtikla><Naziv><![CDATA[Artikl {$i}]]></Naziv><NetoPrice>1{$i}.50</NetoPrice><Status>Na upit</Status></viewCustomerDiscount>", array( 1, 2, 3 ) ) ) . "</{$root}>";
$answers = array(
	'html'   => array( 200, $page, 'HTML stranicu umjesto feeda. Poruka: „Error type: com.wm.lang.flow.FlowException ErrorMessage: Critical Error occured' ),
	'error'  => array( 200, '<?xml version="1.0"?><response><error>Neispravna prijava korisnika.</error></response>', 'nije poslao zapise nego poruku. Poruka: „Neispravna prijava korisnika.”' ),
	'empty'  => array( 200, '<?xml version="1.0"?><items generated="2026-12-12"/>', 'Izvor je prazan' ),
	'path'   => array( 200, $also(), 'Putanja zapisa „/items/item” ne postoji u datoteci. U datoteci su pronađeni zapisi „/RecroKatalog/viewCustomerDiscount”' ),
	'cut'    => array( 200, $items( array( 1, 2, 3 ), '' ), 'nepotpun XML' ),
	'status' => array( 500, $page, 'Dobavljač je vratio HTTP 500. Poruka: „Error type: com.wm.lang.flow.FlowException' ),
);

$file  = static function ( string $content ) use ( $work ): string {
	$path = $work . '/f' . md5( $content . wp_rand() );
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
// What reading a file as this source says: its records, or why there are none.
$why   = static function ( string $content, string $format, string $record ) use ( $file ): string {
	$path = $file( $content );
	try {
		Readers::check( $path, $format );
		$n = 0;
		foreach ( Readers::make( $format )->records( $path, array( 'format' => $format, 'record' => $record ) ) as $node ) {
			++$n;
		}

		return $n ? "zapisa {$n}" : Readers::nothing( $path, $format, $record );
	} catch ( \RuntimeException $e ) {
		return $e->getMessage();
	}
};
$has   = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : $text;
$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K8774-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$clean = static function () use ( $wpdb, $id, $ours ): int {
	$ids = $ours();
	foreach ( $ids as $product ) {
		wp_delete_post( $product, true );
	}
	if ( Profiles::get( $id ) ) {
		foreach ( Profiles::get( $id )->sources as $s ) {
			wp_delete_file( Certs::dir() . '/feed-' . Recent::key( $s, Profiles::get( $id ) ) . '.bin' );
		}
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	Rules::delete( $id );
	Alerts::forget( $id );
	Scheduler::forget( $id );
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8774%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$token = substr( $name, strlen( '_transient_cbc_wizard_' ) );
		$draft = get_transient( 'cbc_wizard_' . $token );
		if ( is_array( $draft ) ) {
			$p = Probe::profile( $draft );
			wp_delete_file( Certs::dir() . '/feed-' . Recent::key( $p->sources[0], $p ) . '.bin' );
			Probe::forget( $token, $draft );
		}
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

try {
	echo "== 1. Što datoteka jest (svi formati, bez dobavljača)\n";
	$check( 'XML s ispravnom putanjom (Content-Type nije važan)', 'zapisa 3', $why( $items( array( 1, 2, 3 ) ), 'xml', '/items/item' ) );
	$check( 'XML bez zapisa: stvarno prazan izvor', 'da', $has( $why( '<?xml version="1.0"?><Catalog generated="x"/>', 'xml', '/Catalog/Product' ), 'Izvor je prazan' ) );
	$check( 'XML s pogrešnom putanjom: zadana i pronađena putanja', 'da', $has( $why( $also(), 'xml', '/Catalog/Product' ), 'Putanja zapisa „/Catalog/Product” ne postoji u datoteci. U datoteci su pronađeni zapisi „/RecroKatalog/viewCustomerDiscount”' ) );
	$msg = $why( $page, 'xml', '/Catalog/Product' );
	$check( 'HTML stranica (i sa statusom 200): vrsta i tekst poruke', 'da', $has( $msg, 'HTML stranicu umjesto feeda. Poruka: „Error type: com.wm.lang.flow.FlowException' ) );
	$check( 'poruka bez HTML-a, skripti, stilova, parametara adrese i tajni; najviše 200 znakova', 'ne/ne/ne/ne/da', $yn( preg_match( '/[<>]/', $msg ) ) . '/' . $yn( str_contains( $msg, 'color:red' ) ) . '/' . $yn( str_contains( $msg, 'j_u' ) || str_contains( $msg, 'j_p' ) ) . '/' . $yn( str_contains( $msg, 'tajna' ) || str_contains( $msg, 'korisnik' ) ) . '/' . $yn( mb_strlen( (string) preg_replace( '/^.*Poruka: „|”$/u', '', $msg ) ) <= 201 ) );
	$check( 'XML s porukom dobavljača umjesto zapisa', 'da', $has( $why( $answers['error'][1], 'xml', '/Catalog/Product' ), 'nije poslao zapise nego poruku. Poruka: „Neispravna prijava korisnika.”' ) );
	$check( 'kratak tekst umjesto XML-a: poruka dobavljača', 'da', $has( $why( 'Critical Error occured, please contact support.', 'xml', '/Catalog/Product' ), 'nije poslao feed nego poruku. Poruka: „Critical Error occured' ) );
	$check( 'velika datoteka koja nije XML: neispravan format', 'da', $has( $why( str_repeat( "a;b;c\n", 3000 ), 'xml', '/Catalog/Product' ), 'Datoteka nije u formatu XML' ) );
	$check( 'nepotpun XML (završava usred zapisa)', 'da', $has( $why( $items( array( 1, 2, 3 ), '' ) . '<item><key>CBC', 'xml', '/items/item' ), 'nepotpun XML' ) );
	$check( 'XML čiji korijen samo počinje s „html” nije HTML stranica', 'zapisa 2', $why( '<html_products><p><a>1</a><b>2</b></p><p><a>3</a><b>4</b></p></html_products>', 'xml', '/html_products/p' ) );
	$check( 'JSON s praznim popisom: stvarno prazan izvor', 'da', $has( $why( '{"items":[]}', 'json', 'items' ), 'Izvor je prazan' ) );
	$check( 'JSON s porukom dobavljača', 'da', $has( $why( '{"status":401,"error":"Invalid API key"}', 'json', 'items' ), 'nije poslao zapise nego poruku. Poruka: „Invalid API key”' ) );
	$check( 'JSON sa zapisima na drugoj putanji', 'da', $has( $why( '{"data":[{"a":1,"b":2},{"a":3,"b":4}]}', 'json', 'items' ), 'pronađeni zapisi „data”' ) );
	$check( 'HTML umjesto JSON-a', 'da', $has( $why( $page, 'json', 'items' ), 'HTML stranicu' ) );
	$check( 'CSV samo sa zaglavljem: stvarno prazan izvor', 'da', $has( $why( "sku;name;cost\n", 'csv', '' ), 'Izvor je prazan' ) );
	$check( 'HTML umjesto CSV-a (nikad kao reci)', 'da', $has( $why( $page, 'csv', '' ), 'HTML stranicu' ) );

	echo "== 2. Sinkronizacija: neispravan odgovor blokira izvor, ništa se ne povlači, kopija ostaje\n";
	Profiles::save(
		array(
			'id'      => $id,
			'name'    => 'CBC test K8774',
			'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://k8774.example.com/feed.xml', 'format' => 'xml', 'record' => '/items/item', 'min_interval' => 0, 'fields' => array( 'sku' => 'key', 'name' => 'name', 'cost' => 'cost', 'stock' => 'q' ) ) ),
		)
	);
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_default( 0.2 );
	$rules->save();
	$key   = Recent::key( Profiles::get( $id )->sources[0], Profiles::get( $id ) );
	$kept  = static function () use ( $key ): string {
		$k = Recent::kept( $key, 0 );
		if ( ! $k ) {
			return '-';
		}
		$md5 = md5_file( $k->file );
		$k->cleanup();

		return $md5;
	};
	$state = static function () use ( $ours ): string {
		return implode( ',', array_map( static fn( $pid ) => ( clean_post_cache( $pid ) || true ) && wc_get_product( $pid ) ? get_post_status( $pid ) . ':' . wc_get_product( $pid )->get_stock_status() . ':' . (int) metadata_exists( 'post', $pid, '_cbc_lifecycle' ) : 'nema', $ours() ) );
	};
	$step  = static fn() => Cycle::step( $id, 'offer', Budget::unlimited(), true );
	$body  = $items( array( 1, 2, 3 ) );
	$r     = $step();
	$valid = $state();
	$copy  = $kept();
	$check( 'valjan feed: uvezena 3 proizvoda, na zalihi, lokalna kopija', 'done/publish:instock:0,publish:instock:0,publish:instock:0/' . md5( $body ), $r['status'] . '/' . $valid . '/' . $copy );
	foreach ( $answers as $name => [ $status, $answer, $expect ] ) {
		$code = $status;
		$body = $answer;
		$r    = $step();
		$check( "odgovor {$name}: izvor blokiran sa stvarnim uzrokom", 'failed/da', $r['status'] . '/' . $has( (string) $r['message'], $expect ) );
		$check( "odgovor {$name}: proizvodi, staging, veze i lokalna kopija nepromijenjeni, bez povlačenja", $valid . '/3/3/' . $copy, $state() . '/' . $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ) . '/' . $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_links WHERE supplier = %s", $id ) ) . '/' . $kept() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$code = 200;
	$body = $items( array( 1, 2, 3 ) );
	$r    = $step();
	$check( 'valjan feed nakon toga: izvor više nije blokiran', 'done/-', $r['status'] . '/' . ( ( Profiles::state( $id )['sources']['feed']['blocked'] ?? '' ) ?: '-' ) );

	echo "== 3. Čarobnjak: stvarni uzrok, pa ispravljena putanja iz već preuzete datoteke\n";
	wp_set_current_user( $admin );
	$code  = 200;
	$body  = $also();
	$calls = 0;
	$data  = array(
		'id'      => 'test-k8774-draft',
		'name'    => 'CBC test K8774 nacrt',
		'sources' => array( array( 'id' => 'catalog', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://k8774.example.com/also.xml', 'format' => 'xml', 'record' => '/Catalog/Product', 'decimal' => 'dot', 'min_interval' => 600, 'fields' => array( 'sku' => 'ProductID', 'name' => 'ShortDescription', 'cost' => 'NetPrice' ) ) ),
	);
	$token = Probe::start( $data, array(), false );
	$run   = static function () use ( $token ): array {
		for ( $i = 0; $i < 20 && 'queued' === ( Probe::load( $token )['probe']['status'] ?? '' ); $i++ ) {
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
			Probe::handle( $token );
		}
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );

		return Probe::load( $token );
	};
	$draft = $run();
	$check( 'pogrešna putanja predloška: proba kaže koju je strukturu našla, jedan poziv', 'failed/da/1', $draft['probe']['status'] . '/' . $has( (string) $draft['probe']['message'], 'Izvor katalog: Putanja zapisa „/Catalog/Product” ne postoji u datoteci. U datoteci su pronađeni zapisi „/RecroKatalog/viewCustomerDiscount”' ) . '/' . $calls );
	// The draft takes the corrected source (as the ALSO template now has it) and reads its download again.
	$draft['profile']['sources'][0] = array_merge( $draft['profile']['sources'][0], array( 'record' => '/RecroKatalog/viewCustomerDiscount', 'fields' => array( 'sku' => 'BrojArtikla', 'name' => 'Naziv', 'cost' => 'NetoPrice', 'stock' => array( 'path' => 'Status', 'mode' => 'status', 'rules' => array() ) ) ) );
	unset( $draft['layout']['catalog'], $draft['errors']['catalog'] );
	Probe::queue( $token, $draft );
	$draft = $run();
	$check( 'ispravljena putanja: potpuna analiza iz preuzete datoteke, bez novog poziva', 'done/3/1', $draft['probe']['status'] . '/' . ( $draft['probe']['sources']['catalog']['records'] ?? '-' ) . '/' . $calls );
	$check( 'zaliha: stvarne vrijednosti za pravila korisnika', 'Na upit:3', implode( ',', array_map( static fn( $v, $n ) => "{$v}:{$n}", array_keys( $draft['probe']['sources']['catalog']['values']['Status']['values'] ?? array() ), $draft['probe']['sources']['catalog']['values']['Status']['values'] ?? array() ) ) );
	$code  = 200;
	$body  = $page;
	$calls = 0;
	$html  = Probe::start( array_merge( $data, array( 'sources' => array( array_merge( $data['sources'][0], array( 'url' => 'https://k8774.example.com/html.xml' ) ) ) ) ), array(), false );
	for ( $i = 0; $i < 20 && 'queued' === ( Probe::load( $html )['probe']['status'] ?? '' ); $i++ ) {
		as_unschedule_all_actions( Probe::HOOK, array( $html ) );
		Probe::handle( $html );
	}
	as_unschedule_all_actions( Probe::HOOK, array( $html ) );
	$check( 'HTML stranica u čarobnjaku: jasna greška, ne prazan katalog', 'failed/da', Probe::load( $html )['probe']['status'] . '/' . $has( (string) Probe::load( $html )['probe']['message'], 'Dobavljač je vratio HTML stranicu umjesto feeda.' ) );

	echo "== 4. Predložak ALSO prema stvarnom katalogu\n";
	$tpl = Wizard::templates()['also']['sources'][0];
	// Since 8.8.5 the two statuses of the real catalog have a conservative default (the user changes it).
	$check( 'putanja, šifra, nabavna, zaliha (status: Raspoloživo na zalihi, Na upit nije), kategorije u tri razine, min_interval', '/RecroKatalog/viewCustomerDiscount/BrojArtikla/NetoPrice/Status:status:Raspoloživo=instock,Na upit=outofstock/WEB_NadGrupa>WEB_Grupa>WEB_Podgrupa/600', $tpl['record'] . '/' . $tpl['fields']['sku'] . '/' . $tpl['fields']['cost'] . '/' . $tpl['fields']['stock']['path'] . ':' . $tpl['fields']['stock']['mode'] . ':' . implode( ',', array_map( static fn( $r ) => $r['value'] . $r['op'] . $r['status'], $tpl['fields']['stock']['rules'] ) ) . '/' . implode( '>', $tpl['fields']['category_path'] ) . '/' . $tpl['min_interval'] );
	$check( 'bez polja nepotvrđenog značenja (Klasifikacija, ListPrice, Rabat, WebNarudzba, Garantni_rok)', '0', count( array_intersect( array( 'Klasifikacija', 'ListPrice', 'Rabat', 'WebNarudzba', 'Garantni_rok' ), array_merge( ...array_map( static fn( $v ) => (array) ( is_array( $v ) ? ( $v['path'] ?? $v ) : $v ), array_values( $tpl['fields'] ) ) ) ) ) );
	$p      = Profile::from_array( array( 'id' => 'test-k8774-also', 'sources' => array( array_merge( $tpl, array( 'transport' => 'file', 'url' => '', 'path' => $file( $also() ) ) ) ) ) );
	$sample = Probe::scan( $p->sources[0]['path'], $p, $p->sources[0] );
	$check( 'predložak čita strukturu ALSO kataloga', '3/Na upit', ( $sample['records'] ?? count( $sample['values']['BrojArtikla']['values'] ?? array() ) ) . '/' . implode( ',', array_keys( $sample['values']['Status']['values'] ?? array() ) ) );
} finally {
	wp_set_current_user( 0 );
	$removed = $clean();
	// The test's calls only, from what is in the database now: the real sources' records are not written.
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	printf( "      uklonjeno: dobavljač %s, %d proizvoda, staging, veze, log, nacrti, lokalne kopije\n", $id, $removed );
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_diff_key( (array) $profiles, array( $id => 1 ) ) ) ), md5( serialize( array_diff_key( (array) get_option( 'cbc_profiles' ), array( $id => 1 ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k8774.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
