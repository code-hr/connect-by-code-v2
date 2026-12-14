#!/usr/bin/env bash
# Ručna provjera koraka 8.9.2 (ALSO Quick Connect predložak s cjelinom „Dodatni podaci proizvoda”).
#
#  1  predložak (profiles/also.json): obavezna cjelina = katalog, opcionalna = pet poznatih SFTP datoteka
#     (poslužitelj i port unaprijed, ista prijava, ZIP datoteke, veze, stabla, galerija, SCI), bez pristupnih podataka;
#  2  čarobnjak s pravim predloškom bez dodatnih podataka: samo katalog (lažni HTTP), bez SFTP-a;
#  3  čarobnjak s uključenom cjelinom i nedostupnim poslužiteljem (127.0.0.1, zatvoren port): katalog radi
#     sam, upozorenje; bez korisničkog imena i lozinke odbijeno, bez SCI-ja dopušteno;
#  4  kopije stvarnih ALSO datoteka (--also MAPA): proba, mapiranje bez ručnog odabira, spremanje, staging
#     (galerija, hrvatske kategorije), SCI samo u DatasheetUrl i samo kad je upisan, nigdje u stagingu.
#
# Dobavljači test-k892-*; ništa se ne uvozi u trgovinu (samo staging). HTTP glumi filtar pre_http_request,
# SFTP datoteke se u 4. čitaju kao lokalne kopije (prijenos file; SFTP prijenos provjerava 8.7.7.6).
# Pravi ALSO dobavljač i njegov profil se ne diraju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-2.sh --also ~/kopije   # catalog.xml, apoc-en.txt,
#        apoc-hr.txt, cnet-product-en.txt.zip, cnet-text-en.txt.zip, cnet-resource-en.txt.zip (ili cnet-*.zip)
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-2.sh                    # bez 4.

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

WORK="$(mktemp -d -t cbc-korak892)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

# Only copies are handed to the plugin.
if [ -n "$ALSO" ]; then
	mkdir -p "$WORK/also"
	for f in catalog.xml apoc-en.txt apoc-hr.txt; do cp "$ALSO/$f" "$WORK/also/$f" 2>/dev/null; done
	for n in product text resource; do
		cp "$ALSO/cnet-$n-en.txt.zip" "$WORK/also/cnet-$n-en.txt.zip" 2>/dev/null || cp "$ALSO/cnet-$n.zip" "$WORK/also/cnet-$n-en.txt.zip" 2>/dev/null
	done
fi

cat > "$WORK/k892.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Array_Node;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;

global $wpdb;

[ $work, $reset ] = array_pad( $args, 2, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info = static fn( string $text ) => printf( "      %s\n", $text );
$yn   = static fn( $v ) => $v ? 'da' : 'ne';
$has  = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$feed = Schema::feed();
$x    = 'test-k892-also';

$calls = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, $work ) {
		if ( 'k892.example.com' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K892: bez HTTP zahtjeva' );
		}
		$calls[] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], '<?xml version="1.0"?><RecroKatalog><viewCustomerDiscount><BrojArtikla>CBC-TEST-K892-1</BrojArtikla><Naziv>CBC test K892</Naziv><NetoPrice>10.50</NetoPrice><Status>Raspoloživo</Status><WEB_NadGrupa>A</WEB_NadGrupa><WEB_Grupa>B</WEB_Grupa><WEB_Podgrupa>C</WEB_Podgrupa></viewCustomerDiscount></RecroKatalog>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

$tokens = array();
$clean  = static function () use ( $wpdb, $x, &$tokens ): void {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	if ( Profiles::get( $x ) ) {
		Profiles::delete( $x );
	}
	while ( Staging::forget( $x, 5000 ) ) {
		continue;
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_feed WHERE supplier LIKE %s", $wpdb->esc_like( Staging::index( $x, '' ) ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( array( 'cbc_links', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $x ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	as_unschedule_all_actions( Scheduler::LOCAL, array( $x ), Scheduler::GROUP );
	Rules::delete( $x );
	Alerts::forget( $x );
	Scheduler::forget( $x );
	delete_option( 'cbc_state_' . $x );
};

if ( Profiles::get( $x ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
}

$log_file  = ini_get( 'error_log' );
$log_size  = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real_also = md5( (string) wp_json_encode( get_option( 'cbc_profiles' )['also'] ?? null ) );
$real      = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before    = $real();
cbc_test_recent_start( "{$work}/recent.backup" );
$isolated = cbc_test_isolate_suppliers();
$admin    = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) )[0] ?? 0 );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
$poll  = static fn( string $token ) => cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
$start = static function ( array $post ) use ( $admin, &$tokens ): array {
	$r = cbc_test_call( array( Wizard::class, 'start' ), $post + array( 'template' => 'also' ), $admin, true );
	if ( isset( $r['json']['data']['token'] ) ) {
		$tokens[] = $r['json']['data']['token'];
	}
	return $r;
};

try {
	echo "== 1. Predložak\n";
	$tpl = Wizard::templates()['also'];
	$off = Profile::from_array( Profile::settle( $tpl ), array( 'catalog_url' => 'https://k892.example.com/c' ) );
	$on  = Profile::from_array( Profile::settle( $tpl, array( 'extra' => true ) ), array( 'catalog_url' => 'https://k892.example.com/c' ) );
	$by  = array_column( $on->sources, null, 'id' );
	$check( 'zadano: samo katalog, ništa ne nedostaje', 'catalog/-', implode( ',', array_column( $off->sources, 'id' ) ) . '/' . ( implode( ',', $off->missing_vars() ) ?: '-' ) );
	$check( 'uključeno: šest izvora; traže se samo korisničko ime i lozinka (poslužitelj, port zadani; SCI opcionalan)', '6/sftp_user,sftp_pass', count( $on->sources ) . '/' . implode( ',', $on->missing_vars() ) );
	$urls = array_map( static fn( $s ) => $on->expand( $s['url'] ), array_slice( $on->sources, 1 ) );
	$check( 'poznate datoteke na paco.also.com:22', 'sftp://paco.also.com:22/cnet-product-en.txt.zip,sftp://paco.also.com:22/cnet-text-en.txt.zip,sftp://paco.also.com:22/cnet-resource-en.txt.zip,sftp://paco.also.com:22/apoc-en.txt,sftp://paco.also.com:22/apoc-hr.txt', implode( ',', array_map( static fn( $id ) => $on->expand( $by[ $id ]['url'] ), array( 'cnet_product', 'cnet_text', 'cnet_resource', 'apoc_en', 'apoc_hr' ) ) ) );
	// 8.9.4: a source only for the categories' hierarchy or names is told by its configuration (a tree, nothing of the products but its identifier).
	$refs = array_column( array_map( static fn( $src ) => array( $src['id'], Field_Map::reference( $src ) ? 'da' : 'ne' ), Profile::settle( $tpl, array( 'extra' => true ) )['sources'] ), 1, 0 );
	$mixed = array_merge( Profile::settle( $tpl, array( 'extra' => true ) )['sources'][5], array( 'id' => 'mix' ) );
	$mixed['fields']['name'] = 'CategoryText';
	$check( 'referentni izvori kategorija po konfiguraciji: samo APOC EN i HR; mješoviti izvor sa stablom i poljem proizvoda nije', 'catalog:ne,cnet_product:ne,cnet_text:ne,cnet_resource:ne,apoc_en:da,apoc_hr:da/ne', implode( ',', array_map( static fn( $k, $v ) => $k . ':' . $v, array_keys( $refs ), $refs ) ) . '/' . ( Field_Map::reference( $mixed ) ? 'da' : 'ne' ) );
	$setup = Field_Map::category_setup( Profile::settle( $tpl, array( 'extra' => true ) )['sources'] );
	$check( 'status kategorija: izvor i razine, hijerarhija i prikazni nazivi', 'da/Izvor: Katalog · WEB_NadGrupa › WEB_Grupa › WEB_Podgrupa/Hijerarhija: APOC kategorije (EN) · Prikazni nazivi: APOC kategorije (HR)', ( $setup['ok'] ? 'da' : 'ne' ) . '/' . $setup['from'] . '/' . $setup['refs'] );
	// "Postavke kategorija" (Field_Map::settle(), the saved keys only): levels change alone; the hierarchy kept or plainly joined.
	$srcs  = Profile::settle( $tpl, array( 'extra' => true ) )['sources'];
	$apoc  = array_map( static fn( $k ) => array( 'path' => $k, 'examples' => array() ), array( 'CategoryIDN', 'ParentCategoryIDN', 'CategoryText' ) );
	$found = array( 'apoc_en' => $apoc, 'apoc_hr' => $apoc );
	$fresh = Field_Map::settle( $srcs, $found, array( 'catalog' => array( 'category' => array( 'levels' => array( 'WEB_NadGrupa', 'WEB_Grupa' ), 'split' => '' ) ) ) );
	$same  = array_map( static fn( $s ) => $s['id'] === 'catalog' ? array_merge( $s, array( 'fields' => array_diff_key( $s['fields'], array( 'category_path' => 1 ) ) ) ) : $s, $fresh ) === array_map( static fn( $s ) => $s['id'] === 'catalog' ? array_merge( $s, array( 'fields' => array_diff_key( $s['fields'], array( 'category_path' => 1 ) ) ) ) : $s, $srcs );
	$check( 'postavke kategorija: nove razine, sve ostalo (stabla, veze, mapiranje) isto', 'WEB_NadGrupa,WEB_Grupa/da', implode( ',', (array) $fresh[0]['fields']['category_path'] ) . '/' . $yn( $same ) );
	$check( 'postavke kategorija: bez promjene isti JSON', 'da', $yn( Field_Map::settle( $srcs, $found, array( 'catalog' => array( 'category' => array( 'levels' => array( 'WEB_NadGrupa', 'WEB_Grupa', 'WEB_Podgrupa' ), 'split' => '' ) ), 'apoc_en' => array( 'link' => array( 'source' => 'catalog', 'to' => array( 'WEB_NadGrupa', 'WEB_Grupa', 'WEB_Podgrupa' ), 'key' => '#path', 'tree' => $srcs[4]['tree'] ) ) ) ) === $srcs ) );
	$refuse = static function ( array $posted ) use ( $srcs, $found ): string {
		try {
			Field_Map::settle( $srcs, $found, $posted );
			return 'prihvaćeno';
		} catch ( \InvalidArgumentException $e ) {
			return $e->getMessage();
		}
	};
	$check( 'postavke kategorija: hijerarhija bez izvora odbijena s razlogom, nepostojeći ključ razine odbijen', 'da/da', $yn( str_contains( $refuse( array( 'apoc_en' => array( 'link' => array( 'source' => '', 'to' => '', 'key' => '', 'tree' => null ) ) ) ), 'APOC kategorije (EN)' ) ) . '/' . $yn( str_contains( $refuse( array( 'catalog' => array( 'category' => array( 'levels' => array( 'Nema' ), 'split' => '' ) ) ) ), 'Kategorije' ) ) );
	$check( 'ista prijava za svih pet, bez ključa poslužitelja i bez pristupnih podataka u predlošku', '1/da/da', count( array_unique( array_map( static fn( $s ) => wp_json_encode( $s['auth'] ), array_slice( $on->sources, 1 ) ) ) ) . '/' . $yn( ! array_filter( array_column( $on->sources, 'host_key' ) ) ) . '/' . $yn( ! preg_match( '/j_u=|j_p=|@/', (string) wp_json_encode( $tpl ) ) && '' === ( $tpl['vars']['catalog_url']['default'] ?? '' ) ) );
	$gal = $by['cnet_resource']['fields']['gallery']['records'] ?? array();
	$check( 'ZIP datoteke, veza opisa, stabla s prijevodom', 'cnet-product-en.txt,cnet-text-en.txt,cnet-resource-en.txt/cnet_product:MarketingTextID/catalog:3/apoc_en:CategoryIDN:label', implode( ',', array( $by['cnet_product']['entry'], $by['cnet_text']['entry'], $by['cnet_resource']['entry'] ) ) . '/' . $by['cnet_text']['link']['source'] . ':' . $by['cnet_text']['link']['to'] . '/' . $by['apoc_en']['link']['source'] . ':' . count( (array) $by['apoc_en']['link']['to'] ) . '/' . $by['apoc_hr']['link']['source'] . ':' . $by['apoc_hr']['link']['to'] . ( empty( $by['apoc_hr']['tree']['label'] ) ? '' : ':label' ) );
	$check( 'galerija: image/, grupa ImageID (prazan zasebno), Width × Height silazno, prvi iz grupe, bez duplikata', 'starts:image//ImageID:keep/Width*Height:desc/group_first/1', ( $gal['filter']['when'][0]['op'] ?? '' ) . ':' . ( $gal['filter']['when'][0]['value'] ?? '' ) . '/' . implode( ',', (array) ( $gal['group']['keys'] ?? array() ) ) . ':' . ( $gal['group']['empty'] ?? '' ) . '/' . ( $gal['sort'][0]['key'] ?? '' ) . '*' . ( $gal['sort'][0]['by'] ?? '' ) . ':' . ( $gal['sort'][0]['dir'] ?? '' ) . '/' . ( $gal['select']['mode'] ?? '' ) . '/' . (int) ! empty( $gal['unique'] ) );
	$mapped = array_merge( ...array_map( static fn( $s ) => array_keys( $s['fields'] ), $on->sources ) );
	$check( 'SCI pripremljen za DatasheetUrl, ne mapira se; jedinstvena odredišta (opis samo iz kataloga)', '{sci}/ne/1', ( $by['cnet_product']['replace']['DatasheetUrl']['<SCI>'] ?? '-' ) . '/' . $yn( str_contains( wp_json_encode( $by['cnet_product']['fields'] ), 'DatasheetUrl' ) ) . '/' . count( array_keys( $mapped, 'description', true ) ) );

	echo "== 2. Čarobnjak bez dodatnih podataka\n";
	$r  = $start( array( 'values' => array( 'catalog_url' => 'https://k892.example.com/catalog.xml' ) ) );
	cbc_test_probe( (string) ( $r['json']['data']['token'] ?? '' ) );
	$p  = $poll( (string) ( $r['json']['data']['token'] ?? '' ) );
	$check( 'katalog sam: proba gotova, jedan HTTP poziv, mapiranje spremno, bez upozorenja', '200/done/catalog.xml/da/0', $r['status'] . '/' . ( $p['status'] ?? '-' ) . '/' . implode( ',', $calls ) . '/' . $yn( '' !== (string) ( $p['map'] ?? '' ) ) . '/' . count( (array) ( $p['skipped'] ?? array( 1 ) ) ) );

	echo "== 3. Uključena cjelina, poslužitelj nedostupan\n";
	$base = array( 'catalog_url' => 'https://k892.example.com/catalog.xml', 'sftp_host' => '127.0.0.1', 'sftp_port' => '9' );
	$r    = $start( array( 'values' => $base, 'groups' => array( 'extra' => '1' ) ) );
	$check( 'bez korisničkog imena i lozinke odbijeno', '400', $r['status'] );
	$calls = array();
	$r     = $start( array( 'values' => $base + array( 'sftp_user' => 'k892', 'sftp_pass' => 'k892-test' ), 'groups' => array( 'extra' => '1' ) ) );
	$token = (string) ( $r['json']['data']['token'] ?? '' );
	cbc_test_probe( $token );
	$p  = $poll( $token );
	$dr = (array) get_transient( Probe::DRAFT . $token );
	$check( 'bez SCI-ja prihvaćeno; katalog radi sam, cjelina isključena uz upozorenje', '200/done/catalog/5/da', $r['status'] . '/' . ( $p['status'] ?? '-' ) . '/' . implode( ',', array_column( $dr['profile']['sources'] ?? array(), 'id' ) ) . '/' . count( (array) ( $dr['profile']['groups']['extra']['sources'] ?? array() ) ) . '/' . $has( (string) ( $p['skipped'][0] ?? '' ), 'Dodatni podaci proizvoda nisu povezani' ) );

	echo "== 4. Kopije stvarnih ALSO datoteka\n";
	$dir   = "{$work}/also";
	$files = array( 'catalog' => 'catalog.xml', 'cnet_product' => 'cnet-product-en.txt.zip', 'cnet_text' => 'cnet-text-en.txt.zip', 'cnet_resource' => 'cnet-resource-en.txt.zip', 'apoc_en' => 'apoc-en.txt', 'apoc_hr' => 'apoc-hr.txt' );
	if ( array_filter( $files, static fn( $f ) => ! is_readable( "{$dir}/{$f}" ) ) ) {
		$info( 'SKIP: bez --also MAPA (ili nedostaje datoteka), stvarni podaci se ne provjeravaju' );
	} else {
		// The template as it is, only each source read from its local copy (transport file) instead of the network.
		$data       = Profile::settle( $tpl, array( 'extra' => true ) );
		$data['id'] = $x;
		foreach ( $data['sources'] as &$s ) {
			$s = array_merge( array_diff_key( $s, array( 'url' => 1, 'auth' => 1 ) ), array( 'transport' => 'file', 'path' => "{$dir}/{$files[ $s['id'] ]}" ) );
		}
		unset( $s );
		$values   = array( 'sci' => 'SCI-K892-TEST' );
		$t        = microtime( true );
		$token    = Probe::start( $data, $values, false );
		$tokens[] = $token;
		cbc_test_probe( $token );
		$dr = (array) get_transient( Probe::DRAFT . $token );
		$check( 'proba gotova: šest izvora, ZIP datoteke odabrane same', 'done/6/0', ( $dr['probe']['status'] ?? '-' ) . '/' . count( array_filter( (array) ( $dr['probe']['sources'] ?? array() ), static fn( $s ) => ! empty( $s['complete'] ) ) ) . '/' . count( (array) ( $dr['entries'] ?? array() ) ) . ( 'done' === ( $dr['probe']['status'] ?? '' ) ? '' : ' ' . ( $dr['probe']['message'] ?? '' ) ) );
		$info( sprintf( 'proba %.1f s; zapisa: %s', microtime( true ) - $t, implode( ', ', array_map( static fn( $id, $s ) => $id . ' ' . number_format( (int) ( $s['records'] ?? 0 ), 0, ',', '.' ), array_keys( (array) $dr['probe']['sources'] ), (array) $dr['probe']['sources'] ) ) ) );

		// As the wizard sends it without any choice of the user: the tables as shown, every link and row rule as the template set them.
		$p   = $poll( $token );
		$map = cbc_test_field_map( (string) ( $p['map'] ?? '' ) );
		// Linked sources and trees are joined to another source, not to the main sku: no warning about the main source's skus (8.9.4).
		// A check against the main skus from before the link (a sample drawn when the source was not linked yet) is not shown.
		$stale = Field_Map::view( array_column( $dr['profile']['sources'], null, 'id' )['apoc_en'], array_merge( (array) $dr['probe']['sources']['apoc_en'], array( 'join_check' => array( 'status' => 'none', 'key' => null ) ) ), false );
		$check( 'stablo s punom putanjom: zastarjela provjera spajanja s glavnim izvorom se ne prikazuje', 'ne/da', ( '' !== $stale['note'] ? 'da' : 'ne' ) . '/' . ( $stale['path'] ? 'da' : 'ne' ) );
		$check( 'povezani izvori i stabla: bez upozorenja o šiframa glavnog izvora', 'cnet_product:ne,cnet_text:ne,cnet_resource:ne,apoc_en:ne,apoc_hr:ne', implode( ',', array_map( static fn( $id ) => $id . ':' . ( ( $map[ $id ]['ask'] ?? true ) ? 'da' : 'ne' ), array( 'cnet_product', 'cnet_text', 'cnet_resource', 'apoc_en', 'apoc_hr' ) ) ) );
		// The one choice the template leaves to the user: the WooCommerce status of each stock value (its meaning is the shop's).
		$stock = array( 'mode' => 'status', 'rules' => array( array( 'op' => '=', 'value' => 'Raspoloživo', 'status' => 'instock' ), array( 'op' => '=', 'value' => 'Na upit', 'status' => 'outofstock' ) ) );
		$chg   = array( 'cnet_resource' => array( 'URI' => array( 'as' => 'gallery', 'rules' => $gal ) ), 'catalog' => array( 'stock' => $stock ) );
		$out = (array) json_decode( cbc_test_field_map_post( $map, $chg ), true );
		foreach ( array_slice( $data['sources'], 1 ) as $s ) {
			$out[ $s['id'] ]['link'] = array( 'source' => $s['link']['source'] ?? '', 'to' => $s['link']['to'] ?? '', 'key' => $s['fields']['sku'], 'tree' => $s['tree'] ?? array() );
		}
		$check( 'mapiranje predpopunjeno iz predloška (pravila galerije u retku)', 'da', $yn( str_contains( html_entity_decode( (string) ( $p['map'] ?? '' ) ), '"mode":"group_first"' ) ) );
		$save  = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => wp_json_encode( $out ), 'run' => '' ), $admin, true );
		$saved = (array) ( Profiles::all()[ $x ] ?? array() );
		$sb    = array_column( (array) ( $saved['sources'] ?? array() ), null, 'id' );
		$want  = array_column( $data['sources'], null, 'id' );
		$want['catalog']['fields']['stock']['rules'] = $stock['rules'];
		$same  = static fn( string $id, string $key ) => wp_json_encode( $sb[ $id ][ $key ] ?? null ) === wp_json_encode( $want[ $id ][ $key ] ?? null );
		foreach ( array( 'catalog' => 'fields', 'cnet_resource' => 'fields', 'cnet_text' => 'link', 'apoc_en' => 'link', 'apoc_hr' => 'tree', 'cnet_product' => 'replace', 'apoc_en ' => 'tree', 'cnet_product ' => 'entry' ) as $sid => $key ) {
			$sid = trim( $sid ); $same( $sid, $key ) || $info( "razlika {$sid}.{$key}: " . wp_json_encode( $sb[ $sid ][ $key ] ?? null ) . ' ≠ ' . wp_json_encode( $want[ $sid ][ $key ] ?? null ) );
		}
		$check( 'spremljeno uz odabir statusa zalihe, ostalo bez ručnog odabira: mapiranje, veze, stabla, ZIP datoteke i zamjena kao u predlošku', '200/da', $save['status'] . '/' . $yn( $same( 'catalog', 'fields' ) && $same( 'cnet_resource', 'fields' ) && $same( 'cnet_text', 'link' ) && $same( 'apoc_en', 'link' ) && $same( 'apoc_en', 'tree' ) && $same( 'apoc_hr', 'tree' ) && $same( 'cnet_product', 'entry' ) && $same( 'cnet_product', 'replace' ) ) . ( 200 === $save['status'] ? '' : ' ' . wp_json_encode( $save['json'] ) ) );

		// Staging only: nothing is applied to the shop.
		$t   = microtime( true );
		$res = ( new Fetcher() )->run( Profiles::get( $x ) );
		Resolver::run( Profiles::get( $x ) );
		$check( 'staging: svih šest izvora pročitano', 'ok,ok,ok,ok,ok,ok', implode( ',', array_column( $res, 'status' ) ) );
		$info( sprintf( 'staging i razrješavanje %.1f s', microtime( true ) - $t ) );
		$count = static fn( string $where ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s AND {$where}", $x ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// A row of the catalog has its name; the others are CNET products the catalog does not have (staged, never created).
		$cat = "data LIKE '%\"name\":\"%'";
		$check( 'proizvoda kataloga / s galerijom / s hrvatskim kategorijama; CNET šifri s galerijom ukupno', '11486/10941/11477/11602', $count( $cat ) . '/' . $count( "{$cat} AND data LIKE '%\"gallery\":[\"%'" ) . '/' . $count( "{$cat} AND data LIKE '%\"category_label\":[\"%'" ) . '/' . $count( "data LIKE '%\"gallery\":[\"%'" ) );
		$check( 'SCI nigdje u stagingu (DatasheetUrl nije mapiran)', '0', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier LIKE %s AND data LIKE %s", $wpdb->esc_like( $x ) . '%', '%SCI-K892%' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// DatasheetUrl as it reads when a user maps it: SCI put in when typed, the text left as it is when not.
		$row = array();
		$zip = new \ZipArchive();
		$zip->open( "{$dir}/cnet-product-en.txt.zip" );
		$h = $zip->getStream( 'cnet-product-en.txt' );
		$head = str_getcsv( rtrim( (string) fgets( $h ) ), "\t" );
		$row  = array_combine( $head, array_pad( str_getcsv( rtrim( (string) fgets( $h ) ), "\t" ), count( $head ), '' ) );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$zip->close();
		$src  = array_column( Profiles::get( $x )->sources, null, 'id' )['cnet_product'];
		$src['fields']['description'] = 'DatasheetUrl';
		$read = static fn( array $vals ) => (string) ( ( new Normalizer( $src, Profile::from_array( $saved, $vals ) ) )->normalize( new Array_Node( $row ) )['description'] ?? '' );
		$with = $read( array( 'sci' => 'SCI-K892-TEST' ) );
		$none = $read( array() );
		$check( 'DatasheetUrl mapiran: SCI upisan / bez SCI-ja oznaka ostaje', 'da/da', $yn( str_contains( $with, 'SCI-K892-TEST' ) && ! str_contains( $with, '<SCI>' ) ) . '/' . $yn( str_contains( $none, '<SCI>' ) ) );
	}
} catch ( \Throwable $e ) {
	$check( 'provjera bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	$clean();
	$isolated();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$check( 'pravi ALSO profil nepromijenjen; dobavljač provjere uklonjen', 'da/ne', $yn( md5( (string) wp_json_encode( get_option( 'cbc_profiles' )['also'] ?? null ) ) === $real_also ) . '/' . $yn( isset( Profiles::all()[ $x ] ) ) );
	$check( 'veze pravih dobavljača iste', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k892.php" "$WORK" "$RESET" 2>&1)"
CODE=$?
OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
