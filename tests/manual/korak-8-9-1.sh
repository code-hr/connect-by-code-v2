#!/usr/bin/env bash
# Ručna provjera koraka 8.9.1 (engine predložaka, deklarativno): cjeline izvora (obavezna / opcionalna),
# zajednički pristupni podaci, poznate datoteke i ZIP datoteke iz predloška, veze, stabla, prijevodi,
# mapiranje i pravila obrade iz predloška, zamjena vrijednosti s varijablom (SCI), nastavak bez
# nedostupne opcionalne cjeline uz upozorenje, jedna potvrda ključa SFTP poslužitelja za isti poslužitelj.
#
#  1  cjeline: isključena opcionalna cjelina čeka u profilu, njezine varijable se ne traže, uključena se vraća ista;
#  2  odbijanje neispravne konfiguracije (cjelina, glavni izvor, veza na isključenu cjelinu, require_sources, replace);
#  3  predložak s uključenom cjelinom: jedan poziv po adresi (ZIP s tri datoteke), isti pristupni podaci,
#     veze, stabla, pravila i zamjena prolaze kroz čarobnjak u spremljeni profil; staging (SCI, opis, galerija, prijevod);
#  4  nedostupna opcionalna cjelina: proba gotova s upozorenjem, cjelina isključena, spremanje, zapis u logu, bez poziva poslije;
#  5  isključena cjelina od početka: bez poziva njezinim izvorima; 6 neuspio obavezni izvor: proba ne uspijeva;
#  7  potvrda ključa SFTP poslužitelja vrijedi za sve izvore istog poslužitelja (i isključene cjeline), ne za drugi;
#  8  zamjena ostaje dok mapiranje zadrži isti ključ, odlazi s drugim ključem.
#
# Predložak je sintetički (u ovom procesu, ne u profiles/); dobavljači test-k891-*, proizvodi
# CBC-TEST-K891-*. HTTP izvore glumi filtar pre_http_request (nijedan zahtjev ne izlazi iz trgovine),
# SFTP se ne poziva. Na kraju se sve uklanja; zapisi ograničenja poziva stvarnih izvora se ne pišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-1.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-1.sh --reset    # ukloni ostatke, pa provjera

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

while [ $# -gt 0 ]; do
	case "$1" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $1 (dopušteno: --reset)" >&2; exit 2 ;;
	esac
	shift
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak891)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k891.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;

global $wpdb;

[ $work, $reset ] = array_pad( $args, 2, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException | \RuntimeException $e ) {
		return $e->getMessage();
	}
	return '-';
};
$has  = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$feed = Schema::feed();
$ids  = array( 'test-k891-a', 'test-k891-b', 'test-k891-c', 'test-k891-d', 'test-k891-t' );

// The "supplier": k891.example.com/<file>; a file in $down is unreachable. Calls and the access sent are noted.
$calls = array();
$auth  = array();
$serve = array();
$down  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$auth, &$serve, &$down ) {
		if ( 'k891.example.com' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K891: bez HTTP zahtjeva' );
		}
		$sid           = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$calls[ $sid ] = ( $calls[ $sid ] ?? 0 ) + 1;
		$auth[ $sid ]  = (string) ( $args['headers']['Authorization'] ?? '' );
		if ( isset( $down[ $sid ] ) ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (CBC test K891)' );
		}
		if ( ! empty( $args['filename'] ) ) {
			copy( $serve[ $sid ], $args['filename'] );
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

$tokens = array();
$ours   = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K891%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$row    = static fn( string $sup, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $sup, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys   = static fn( string $sup ) => Profiles::get( $sup ) ? array_map( static fn( $s ) => Recent::key( $s, Profiles::get( $sup ) ), Profiles::get( $sup )->sources ) : array();
$clean  = static function () use ( $wpdb, $keys, $ids, &$tokens ): int {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	$posts = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K891%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $posts as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ids as $id ) {
		foreach ( $keys( $id ) as $key ) {
			wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
		}
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		while ( Staging::forget( $id, 5000 ) ) {
			continue;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_feed WHERE supplier LIKE %s", $wpdb->esc_like( Staging::index( $id, '' ) ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( array( 'cbc_links', 'cbc_log' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		as_unschedule_all_actions( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}

	return count( $posts );
};

if ( array_filter( $ids, static fn( $id ) => Profiles::get( $id ) ) || $ours() ) {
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
cbc_test_recent_start( "{$work}/recent.backup" );
$isolated = cbc_test_isolate_suppliers();
$admin    = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) )[0] ?? 0 );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

$poll = static fn( string $token ) => cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();

try {
	// The supplier's files: a catalog (XML), a ZIP of three tab files, two category trees (CSV).
	$k = static fn( int $n ) => 'CBC-TEST-K891-' . $n;
	file_put_contents( "{$work}/catalog.xml", '<?xml version="1.0"?><items>' . implode( '', array_map( static fn( $n ) => "<item><sku>{$k( $n )}</sku><name>CBC test K891 {$n}</name><cost>{$n}0.50</cost><qty>{$n}</qty><cat1>Computers</cat1><cat2>Laptops</cat2></item>", array( 1, 2 ) ) ) . '</items>' );
	$zip = new \ZipArchive();
	$zip->open( "{$work}/extras.zip", \ZipArchive::CREATE );
	$zip->addFromString( 'product.txt', "Sku\tTextID\tLink\tAlt\n{$k( 1 )}\tT1\thttps://img.k891.example.com/<SCI>/1.jpg\thttps://img.k891.example.com/alt/1.jpg\n{$k( 2 )}\tT2\thttps://img.k891.example.com/<SCI>/2.jpg\thttps://img.k891.example.com/alt/2.jpg\n" );
	$zip->addFromString( 'text.txt', "ID\tDesc\nT1\tOpis jedan\nT2\tOpis dva\n" );
	$zip->addFromString( 'res.txt', "Sku\tImg\tMime\tW\tURI\n{$k( 1 )}\tA\timage/jpeg\t100\thttps://img.k891.example.com/a-small.jpg\n{$k( 1 )}\tA\timage/jpeg\t900\thttps://img.k891.example.com/a-big.jpg\n{$k( 1 )}\tB\tapplication/pdf\t0\thttps://img.k891.example.com/b.pdf\n{$k( 2 )}\tC\timage/jpeg\t500\thttps://img.k891.example.com/c.jpg\n" );
	$zip->close();
	file_put_contents( "{$work}/apoc-en.csv", "id;parent;name\n1;;All\n2;1;Computers\n3;2;Laptops\n" );
	file_put_contents( "{$work}/apoc-hr.csv", "id;parent;name\n1;;Sve\n2;1;Računala\n3;2;Prijenosnici\n" );
	foreach ( array( 'catalog.xml', 'extras.zip', 'apoc-en.csv', 'apoc-hr.csv' ) as $file ) {
		$serve[ $file ] = "{$work}/{$file}";
	}

	// A template as profiles/*.json would have it: the access the shop gets, known files, links, trees, rules.
	$basic = array( 'type' => 'basic', 'user' => '{extra_user}', 'pass' => '{extra_pass}' );
	$extra = static fn( string $id, string $file, array $more ) => array_merge(
		array( 'id' => $id, 'name' => ucfirst( $id ), 'group' => 'extra', 'role' => 'price_stock', 'transport' => 'http', 'url' => 'https://{extra_host}/' . $file, 'auth' => $basic, 'min_interval' => 0 ),
		$more
	);
	$tpl   = array(
		'id'              => 'test-k891-a',
		'name'            => 'CBC test K891',
		'groups'          => array( 'extra' => array( 'label' => 'Dodatni podaci proizvoda', 'optional' => true, 'enabled' => false ) ),
		'vars'            => array(
			'catalog_url' => array( 'secret' => true, 'label' => 'URL kataloga' ),
			'extra_host'  => array( 'label' => 'Poslužitelj', 'group' => 'extra' ),
			'extra_user'  => array( 'label' => 'Korisničko ime', 'group' => 'extra' ),
			'extra_pass'  => array( 'label' => 'Lozinka', 'secret' => true, 'group' => 'extra' ),
			'sci'         => array( 'label' => 'SCI', 'group' => 'extra' ),
		),
		'require_sources' => array( 'catalog' ),
		'sources'         => array(
			array( 'id' => 'catalog', 'name' => 'Katalog', 'role' => 'catalog', 'transport' => 'http', 'url' => '{catalog_url}', 'format' => 'xml', 'record' => '/items/item', 'min_interval' => 0, 'fields' => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'qty', 'category_path' => array( 'cat1', 'cat2' ) ) ),
			$extra( 'product', 'extras.zip', array( 'entry' => 'product.txt', 'fields' => array( 'sku' => 'Sku', 'image' => array( 'path' => 'Link', 'replace' => array( '<SCI>' => '{sci}' ) ) ) ) ),
			$extra( 'text', 'extras.zip', array( 'entry' => 'text.txt', 'link' => array( 'source' => 'product', 'to' => 'TextID' ), 'fields' => array( 'sku' => 'ID', 'description' => 'Desc' ) ) ),
			$extra( 'res', 'extras.zip', array( 'entry' => 'res.txt', 'fields' => array( 'sku' => 'Sku', 'gallery' => array( 'path' => 'URI', 'records' => array( 'filter' => array( 'match' => 'all', 'when' => array( array( 'key' => 'Mime', 'op' => 'starts', 'value' => 'image/' ) ) ), 'group' => array( 'keys' => array( 'Img' ), 'empty' => 'keep' ), 'sort' => array( array( 'key' => 'W', 'type' => 'number', 'dir' => 'desc' ) ), 'select' => array( 'mode' => 'group_first' ) ) ) ) ) ),
			$extra( 'tree_en', 'apoc-en.csv', array( 'tree' => array( 'id' => 'id', 'parent' => 'parent', 'name' => 'name', 'root' => 'empty', 'drop' => true ), 'link' => array( 'source' => 'catalog', 'to' => array( 'cat1', 'cat2' ) ), 'fields' => array( 'sku' => '#path' ) ) ),
			$extra( 'tree_hr', 'apoc-hr.csv', array( 'tree' => array( 'id' => 'id', 'parent' => 'parent', 'name' => 'name', 'root' => 'empty', 'drop' => true, 'label' => true ), 'link' => array( 'source' => 'tree_en', 'to' => 'id' ), 'fields' => array( 'sku' => 'id' ) ) ),
		),
	);
	$values = array( 'catalog_url' => 'https://k891.example.com/catalog.xml', 'extra_host' => 'k891.example.com', 'extra_user' => 'k891-user', 'extra_pass' => 'k891-pass', 'sci' => 'SCI-K891' );
	$ids_of = static fn( array $list ) => implode( ',', array_column( $list, 'id' ) );
	// As field-map.js: every source but the main one sends its link component (here: as the template set it).
	// A row with rules sends them back as its panel has them (filled from data-fieldmap-records: the template's).
	$post_map = static function ( array $map, array $change = array() ) use ( $tpl ): string {
		foreach ( $tpl['sources'] as $s ) {
			foreach ( $s['fields'] as $target => $spec ) {
				if ( is_array( $spec ) && isset( $spec['records'] ) && ! isset( $change[ $s['id'] ][ $spec['path'] ] ) ) {
					$change[ $s['id'] ][ $spec['path'] ] = array( 'as' => $target, 'rules' => $spec['records'] );
				}
			}
		}
		$out = (array) json_decode( cbc_test_field_map_post( $map, $change ), true );
		foreach ( array_slice( $tpl['sources'], 1 ) as $s ) {
			if ( isset( $out[ $s['id'] ] ) ) {
				$out[ $s['id'] ]['link'] = array( 'source' => $s['link']['source'] ?? '', 'to' => $s['link']['to'] ?? '', 'key' => $s['fields']['sku'], 'tree' => $s['tree'] ?? array() );
			}
		}
		return (string) wp_json_encode( $out );
	};

	echo "== 1. Cjeline izvora\n";
	$off = Profile::settle( $tpl );
	$on  = Profile::settle( $tpl, array( 'extra' => true ) );
	$check( 'isključena (zadano u predlošku): izvori čekaju u cjelini', 'catalog/product,text,res,tree_en,tree_hr', $ids_of( $off['sources'] ) . '/' . $ids_of( $off['groups']['extra']['sources'] ) );
	$check( 'varijable isključene cjeline se ne traže', '-', implode( ',', Profile::from_array( $off, array( 'catalog_url' => 'https://k891.example.com/c' ) )->missing_vars() ) ?: '-', );
	$check( 'varijable uključene cjeline se traže', 'extra_host,extra_user,extra_pass,sci', implode( ',', Profile::from_array( $on, array( 'catalog_url' => 'https://k891.example.com/c' ) )->missing_vars() ) );
	$back = Profile::settle( $off, array( 'extra' => true ) );
	$check( 'ponovno uključena: isti izvori, isti JSON; settle je idempotentan', 'da/da', $yn( wp_json_encode( $back['sources'] ) === wp_json_encode( $on['sources'] ) ) . '/' . $yn( Profile::settle( $off ) === $off ) );
	$must = $tpl;
	$must['groups']['extra']['optional'] = false;
	$check( 'obavezna cjelina je uvijek uključena', '6', count( Profile::settle( $must, array( 'extra' => false ) )['sources'] ) );
	$check( 'profil bez cjelina isti kao prije', 'da', $yn( Profile::settle( array( 'sources' => $tpl['sources'] ) ) === array( 'sources' => $tpl['sources'] ) ) );

	echo "== 2. Odbijanje neispravne konfiguracije\n";
	$bad = static function ( callable $change ) use ( $tpl, $values, $throws ): string {
		$d = $tpl;
		$change( $d );
		return $throws( static fn() => Profile::from_array( $d, $values ) );
	};
	$check( 'nepostojeća cjelina izvora / varijable', 'da/da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['group'] = 'nema';
	} ), 'nepostojeću cjelinu' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['vars']['sci']['group'] = 'nema';
	} ), 'nepostojeću cjelinu' ) );
	$check( 'glavni izvor u opcionalnoj cjelini', 'da', $has( $bad( static function ( &$d ) {
		$d['sources'][0]['group']           = 'extra';
		$d['groups']['extra']['enabled']    = true;
	} ), 'Glavni izvor' ) );
	$check( 'uključeni izvor povezan s izvorom isključene cjeline', 'da', $has( $bad( static function ( &$d ) {
		unset( $d['sources'][2]['group'] );
	} ), 'isključene cjeline' ) );
	$check( 'require_sources s izvorom opcionalne cjeline', 'da', $has( $bad( static function ( &$d ) {
		$d['groups']['extra']['enabled'] = true;
		$d['require_sources'][]          = 'product';
	} ), 'opcionalne cjeline' ) );
	$check( 'zamjena: popis umjesto parova / prazan ključ / nepoznata varijabla', 'da/da/da', $has( $bad( static function ( &$d ) {
		$d['sources'][0]['fields']['name'] = array( 'path' => 'name', 'replace' => array( 'a', 'b' ) );
	} ), 'replace' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['sources'][0]['fields']['name'] = array( 'path' => 'name', 'replace' => array( '' => 'b' ) );
	} ), 'replace' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['sources'][0]['fields']['name'] = array( 'path' => 'name', 'replace' => array( '<X>' => '{nema}' ) );
	} ), '{nema}' ) );

	echo "== 3. Predložak s uključenom cjelinom: čarobnjak, spremanje, staging\n";
	wp_set_current_user( $admin );
	$token    = Probe::start( $on, $values, false );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr = (array) get_transient( Probe::DRAFT . $token );
	$check( 'proba gotova, bez upozorenja, šest izvora', 'done/0/6', ( $dr['probe']['status'] ?? '-' ) . '/' . count( (array) ( $dr['probe']['skipped'] ?? array() ) ) . '/' . count( $dr['probe']['sources'] ?? array() ) );
	$check( 'pozivi: katalog, ZIP (jedan za tri datoteke), dva stabla', 'catalog.xml=1,extras.zip=1,apoc-en.csv=1,apoc-hr.csv=1', implode( ',', array_map( static fn( $f, $n ) => "{$f}={$n}", array_keys( $calls ), $calls ) ) );
	$want = 'Basic ' . base64_encode( 'k891-user:k891-pass' );
	$check( 'isti pristupni podaci za sve izvore cjeline; katalog bez njih', 'da/da', $yn( $auth['extras.zip'] === $want && $auth['apoc-en.csv'] === $want && $auth['apoc-hr.csv'] === $want ) . '/' . $yn( '' === $auth['catalog.xml'] ) );
	$p    = $poll( $token );
	$map  = cbc_test_field_map( (string) ( $p['map'] ?? '' ) );
	$check( 'mapiranje spremno, bez upozorenja; pravila predloška u retku (zupčanik)', 'da/0/da', $yn( count( $map ) >= 4 ) . '/' . count( (array) ( $p['skipped'] ?? array( 1 ) ) ) . '/' . $yn( str_contains( html_entity_decode( (string) ( $p['map'] ?? '' ) ), '"mode":"group_first"' ) ) );
	$save = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => $post_map( $map ), 'run' => '' ), $admin, true );
	$saved = (array) ( Profiles::all()['test-k891-a'] ?? array() );
	$by    = array_column( (array) ( $saved['sources'] ?? array() ), null, 'id' );
	$check( 'spremljeno', '200/6', $save['status'] . '/' . count( $by ) . ( 200 === $save['status'] ? '' : ' ' . wp_json_encode( $save['json'] ) ) );
	$check( 'spremljeno iz predloška: ZIP datoteka, veza, stablo s prijevodom, pravila, zamjena, cjelina', 'text.txt/product:TextID/da/da/da/{sci}/da', ( $by['text']['entry'] ?? '-' ) . '/' . ( $by['text']['link']['source'] ?? '-' ) . ':' . ( $by['text']['link']['to'] ?? '-' ) . '/' . $yn( ! empty( $by['tree_hr']['tree']['label'] ) && array( 'cat1', 'cat2' ) === ( $by['tree_en']['link']['to'] ?? null ) ) . '/' . $yn( 'group_first' === ( $by['res']['fields']['gallery']['records']['select']['mode'] ?? '' ) ) . '/' . $yn( 'Link' === ( $by['product']['fields']['image']['path'] ?? '' ) ) . '/' . ( $by['product']['fields']['image']['replace']['<SCI>'] ?? '-' ) . '/' . $yn( ! empty( $saved['groups']['extra']['enabled'] ) && 'extra' === ( $by['product']['group'] ?? '' ) ) );
	do {
		$r = Cycle::step( 'test-k891-a', 'content', Budget::unlimited(), true );
	} while ( 'continue' === $r['status'] );
	$one = $row( 'test-k891-a', $k( 1 ) );
	$check( 'staging: SCI u slici, opis kroz vezu, galerija po pravilima, prijevod kategorije', '1.jpg+SCI-K891/Opis jedan/a-big.jpg/Računala>Prijenosnici', ( str_contains( (string) ( $one['image'] ?? '' ), '/SCI-K891/1.jpg' ) ? '1.jpg+SCI-K891' : (string) ( $one['image'] ?? '-' ) ) . '/' . ( $one['description'] ?? '-' ) . '/' . implode( ',', array_map( 'basename', (array) ( $one['gallery'] ?? array() ) ) ) . '/' . implode( '>', (array) ( $one['category_label'] ?? array() ) ) );

	echo "== 4. Nedostupna opcionalna cjelina\n";
	$b       = array_merge( $on, array( 'id' => 'test-k891-b' ) );
	$calls   = array();
	$down    = array( 'extras.zip' => true );
	$token   = Probe::start( $b, $values, false );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr = (array) get_transient( Probe::DRAFT . $token );
	$check( 'proba gotova uz upozorenje; cjelina isključena, izvori čekaju u njoj', 'done/extra/catalog/0/5', ( $dr['probe']['status'] ?? '-' ) . '/' . implode( ',', array_keys( (array) ( $dr['probe']['skipped'] ?? array() ) ) ) . '/' . $ids_of( $dr['profile']['sources'] ) . '/' . (int) ! empty( $dr['profile']['groups']['extra']['enabled'] ) . '/' . count( (array) ( $dr['profile']['groups']['extra']['sources'] ?? array() ) ) );
	$p = $poll( $token );
	$check( 'upozorenje u čarobnjaku: cjelina, izvor, razlog, može se uključiti kasnije', 'da/da/da/da', $has( (string) ( $p['skipped'][0] ?? '' ), 'Dodatni podaci proizvoda nisu povezani' ) . '/' . $has( (string) ( $p['skipped'][0] ?? '' ), 'Product' ) . '/' . $has( (string) ( $p['skipped'][0] ?? '' ), 'Failed to connect' ) . '/' . $has( (string) ( $p['skipped'][0] ?? '' ), 'uključiti kasnije' ) );
	$check( 'bez lozinke u upozorenju', 'ne', $yn( str_contains( wp_json_encode( $p ), 'k891-pass' ) ) );
	$save = cbc_test_call( array( Wizard::class, 'save' ), array( 'token' => $token, 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'excluded' => '[]', 'mapping' => $post_map( cbc_test_field_map( (string) ( $p['map'] ?? '' ) ) ), 'run' => '' ), $admin, true );
	$saved = (array) ( Profiles::all()['test-k891-b'] ?? array() );
	$warn  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND level = 'warning' AND message LIKE %s", 'test-k891-b', '%nisu povezani%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'spremljeno: katalog, cjelina isključena s 5 izvora za kasnije, upozorenje u logu', '200/catalog/5/1', $save['status'] . '/' . $ids_of( (array) ( $saved['sources'] ?? array() ) ) . '/' . count( (array) ( $saved['groups']['extra']['sources'] ?? array() ) ) . '/' . $warn );
	$calls = array();
	$down  = array();
	do {
		$r = Cycle::step( 'test-k891-b', 'content', Budget::unlimited(), true );
	} while ( 'continue' === $r['status'] );
	$check( 'sinkronizacija uspješna, bez poziva isključenoj cjelini', 'done/0', $r['status'] . '/' . ( ( $calls['extras.zip'] ?? 0 ) + ( $calls['apoc-en.csv'] ?? 0 ) + ( $calls['apoc-hr.csv'] ?? 0 ) ) );

	echo "== 5. Isključena cjelina od početka; 6. neuspio obavezni izvor\n";
	$calls    = array();
	$token    = Probe::start( array_merge( $off, array( 'id' => 'test-k891-c' ) ), array( 'catalog_url' => $values['catalog_url'] ), false );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr = (array) get_transient( Probe::DRAFT . $token );
	$check( 'proba gotova, samo katalog, bez upozorenja', 'done/catalog.xml=1/0', ( $dr['probe']['status'] ?? '-' ) . '/' . implode( ',', array_map( static fn( $f, $n ) => "{$f}={$n}", array_keys( $calls ), $calls ) ) . '/' . count( (array) ( $dr['probe']['skipped'] ?? array() ) ) );
	$down     = array( 'catalog.xml' => true );
	$token    = Probe::start( array_merge( $on, array( 'id' => 'test-k891-d' ) ), $values, false );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr   = (array) get_transient( Probe::DRAFT . $token );
	$down = array();
	$check( 'neuspio glavni izvor: proba nije uspjela, ništa se ne preskače', 'failed/0', ( $dr['probe']['status'] ?? '-' ) . '/' . count( (array) ( $dr['probe']['skipped'] ?? array() ) ) );

	echo "== 7. Ključ SFTP poslužitelja: jedna potvrda za isti poslužitelj\n";
	$sftp     = static fn( string $id, string $url, string $group ) => array( 'id' => $id, 'group' => $group, 'role' => 'price_stock', 'transport' => 'sftp', 'url' => $url, 'auth' => array( 'type' => 'basic', 'user' => '{u}', 'pass' => '{p}' ), 'fields' => array( 'sku' => 'Sku' ) );
	$t        = array(
		'id'      => 'test-k891-t',
		'name'    => 'CBC test K891 T',
		'groups'  => array( 'one' => array( 'optional' => true, 'enabled' => true ), 'two' => array( 'optional' => true, 'enabled' => false ) ),
		'vars'    => array( 'catalog_url' => array(), 'host' => array(), 'u' => array(), 'p' => array( 'secret' => true ) ),
		'sources' => array( $tpl['sources'][0], $sftp( 's1', 'sftp://{host}:22/a.txt.zip', 'one' ), $sftp( 's2', 'sftp://{host}/b.txt', 'one' ), $sftp( 's3', 'sftp://other.k891.invalid/c.txt', 'one' ), $sftp( 's4', 'sftp://{host}/d.txt', 'two' ) ),
	);
	$print    = 'SHA256:' . rtrim( base64_encode( hash( 'sha256', 'k891', true ) ), '=' );
	$token    = Probe::start( Profile::settle( $t ), array( 'catalog_url' => 'https://k891.example.com/catalog.xml', 'host' => 'sftp.k891.invalid', 'u' => 'x', 'p' => 'y' ), false );
	$tokens[] = $token;
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$dr                         = (array) get_transient( Probe::DRAFT . $token );
	$dr['host_keys']['s1']      = $print;
	$dr['probe']['status']      = 'failed';
	Probe::store( $token, $dr );
	$r = cbc_test_call( array( Source_Edit::class, 'trust' ), array( 'token' => $token, 'id' => 's1' ), $admin, true );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$dr  = (array) get_transient( Probe::DRAFT . $token );
	$hk  = array_column( array_merge( $dr['profile']['sources'], (array) ( $dr['profile']['groups']['two']['sources'] ?? array() ) ), 'host_key', 'id' );
	$got = implode( ',', array_map( static fn( $id ) => $id . '=' . ( $print === ( $hk[ $id ] ?? '' ) ? 'da' : 'ne' ), array( 's1', 's2', 's3', 's4' ) ) );
	$check( 'potvrđen s1: s2 i s4 (isti poslužitelj, i isključena cjelina) da, s3 (drugi poslužitelj) ne', '200/s1=da,s2=da,s3=ne,s4=da', $r['status'] . '/' . $got );

	echo "== 8. Zamjena vrijednosti i mapiranje\n";
	$fm    = array_column( (array) ( Profiles::all()['test-k891-a']['sources'] ?? array() ), null, 'id' )['product']['fields']['image'] ?? array();
	$check( 'nepromijenjeno mapiranje zadržava zamjenu (spremljeno u 3.)', '{sci}', $fm['replace']['<SCI>'] ?? '-' );
	$token    = Probe::start( $on, $values, false );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr    = (array) get_transient( Probe::DRAFT . $token );
	$map   = cbc_test_field_map( (string) ( $poll( $token )['map'] ?? '' ) );
	$found = Probe::scans( $dr );
	$moved = Field_Map::apply( $dr['profile']['sources'], array_map( static fn( $s ) => $s['fields'] ?? array(), $found ), (array) json_decode( $post_map( $map, array( 'product' => array( 'Link' => '', 'Alt' => 'image' ) ) ), true ), array_map( static fn( $s ) => $s['values'] ?? array(), $found ) );
	$check( 'drugi ključ: zamjena odlazi s pravilom starog ključa', 'Alt', wp_json_encode( array_column( $moved, null, 'id' )['product']['fields']['image'] ?? null ) === '"Alt"' ? 'Alt' : wp_json_encode( array_column( $moved, null, 'id' )['product']['fields']['image'] ?? null ) );
} catch ( \Throwable $e ) {
	$check( 'provjera bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	$clean();
	$isolated();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$check( 'nijedan proizvod i dobavljač ove provjere nije ostao', '0/0', $ours() . '/' . count( array_filter( $ids, static fn( $id ) => isset( Profiles::all()[ $id ] ) ) ) );
	$check( 'veze pravih dobavljača iste', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k891.php" "$WORK" "$RESET" 2>&1)"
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
