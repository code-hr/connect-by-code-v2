#!/usr/bin/env bash
# Provjera JavaScripta sučelja bez preglednika: stvarni HTML koji daje PHP (čarobnjak, tab Mapiranje,
# odgovori cbc_wizard_poll/_preview/_join i cbc_supplier_sample) učita se u jsdom, izvrše se admin.js,
# category-tree.js, field-map.js, wizard.js i supplier.js, a AJAX odgovara lažni fetch s tim
# odgovorima. Ono što JS pošalje (mapiranje, spremanje) na kraju provjerava PHP (Field_Map, preview,
# spremanje taba Mapiranje).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/js.sh
#
# Pokreće se iz Local "Site shell"-a (wp i node u PATH-u). jsdom je razvojna ovisnost izvan plugina:
# pri prvom pokretanju instalira se u ~/.cache/cbc-jsdom (treba mreža samo tada). Bez interakcije;
# svaka provjera ispisuje OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.
#
# Pokriva: čarobnjak od koraka 1 do spremanja (vlastiti izvor, proba i tablica proizvoda, mapiranje
# ključeva dvaju izvora, kategorije, sažetak); u mapiranju (od 8.7.3 jednostavna tablica, bez
# naprednih postavki): opcija zauzeta u jednom retku je onemogućena u ostalima (osim Galerije i
# Svojstva), pretraživanje, validaciju jednom rečenicom, identifikator dodatnog izvora (izbornik,
# pitanje kad nema poklapanja, novo traženje kad se promijeni šifra glavnog izvora), prikaz ključeva
# bez "@" i jedinicu u retku roditelja ("9,1 kg"), automatsko pomicanje do obrasca predloška;
# tab Mapiranje: Osvježi uzorak, slanje forme.
#
# Privremeni dobavljač test-js-sup i nacrti čarobnjaka (test-js-*) čitaju XML iz privremene mape i
# uklanjaju se na kraju (i pri prekidu). U trgovinu se ne piše ništa drugo.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
JSDOM_DIR="${XDG_CACHE_HOME:-$HOME/.cache}/cbc-jsdom"
JSDOM_VERSION="26.1.0"

for tool in wp node npm; do
	if ! command -v "$tool" >/dev/null 2>&1; then
		echo "FAIL  $tool nije u PATH-u: pokreni iz Local \"Site shell\"-a s instaliranim Node.js-om." >&2
		exit 2
	fi
done

if [ ! -d "$JSDOM_DIR/node_modules/jsdom" ]; then
	echo "      instaliram jsdom@$JSDOM_VERSION u $JSDOM_DIR (samo prvi put)"
	if ! npm install --prefix "$JSDOM_DIR" --no-audit --no-fund --silent "jsdom@$JSDOM_VERSION" >/dev/null; then
		echo "FAIL  jsdom se ne može instalirati u $JSDOM_DIR" >&2
		exit 2
	fi
fi

WORK="$(mktemp -d -t cbc-js)"
PHP_FILE="$WORK/js.php"
JS_FILE="$WORK/js.cjs"
OUT="$WORK/out.txt"
STARTED=$(date +%s)
: > "$OUT"

cat > "$PHP_FILE" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;

global $wpdb;

require $args[2] . '/tests/admin-harness.php';

[ $phase, $work ] = $args;

$check = static function ( string $label, $expected, $actual ): bool {
	$pass = (string) $expected === (string) $actual;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$sup   = 'test-js-sup';
// Two sources: a catalog and a price list joined by sku with an availability on "Zaliha"; MPC, the
// description and ten more keys are in the feed but not mapped.
$two = array(
	'id'      => 'test-js-two',
	'name'    => 'Test JS',
	'sources' => array(
		array(
			'id'        => 'catalog',
			'role'      => 'catalog',
			'transport' => 'file',
			'path'      => "{$work}/catalog.xml",
			'format'    => 'xml',
			'record'    => '/items/item',
			'fields'    => array( 'sku' => 'sifra', 'name' => 'naziv', 'brand' => 'brend', 'category_path' => array( 'grupa', 'podgrupa' ), 'image' => 'slika' ),
		),
		array(
			'id'        => 'prices',
			'role'      => 'price_stock',
			'transport' => 'file',
			'path'      => "{$work}/prices.xml",
			'format'    => 'xml',
			'record'    => '/cjenik/stavka',
			'fields'    => array(
				'sku'   => '@sifra',
				'cost'  => '@cijena',
				'stock' => array(
					'path'  => '@stanje',
					'mode'  => 'status',
					'rules' => array(
						array( 'op' => '=', 'value' => 'Da', 'status' => 'instock' ),
						array( 'op' => '=', 'value' => 'Nema', 'status' => 'outofstock' ),
						array( 'op' => '=', 'value' => 'Na zalihi', 'status' => 'instock' ),
					),
				),
			),
		),
	),
);
$one = array(
	'id'      => $sup,
	'name'    => 'Test JS dobavljač',
	'sources' => array(
		array(
			'id'        => 'feed',
			'role'      => 'catalog',
			'transport' => 'file',
			'path'      => "{$work}/sup.xml",
			'format'    => 'xml',
			'record'    => '/items/item',
			'fields'    => array( 'sku' => 'sifra', 'name' => 'naziv', 'cost' => 'cijena', 'stock' => 'kolicina' ),
		),
	),
);
$tokens = static fn() => is_file( "{$work}/tokens.json" ) ? (array) json_decode( (string) file_get_contents( "{$work}/tokens.json" ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$render = static function ( string $screen, callable $page, array $get = array() ) use ( $admin ): string {
	wp_set_current_user( $admin );
	set_current_screen( $screen );
	$_GET = $get;
	ob_start();
	$page();
	$_GET = array();

	return (string) ob_get_clean();
};

switch ( $phase ) {
	case 'prepare':
		echo "== Priprema (PHP)\n";
		if ( isset( Profiles::all()[ $sup ] ) ) {
			Profiles::delete( $sup );
		}
		$items = '';
		$rows  = '';
		$feed  = '';
		// Twelve records: a join is only taken on its own from ten shared values on (Probe::JOIN_MIN).
		$list = array( array( 1, 'Laptopi', '100.00', 5, 'Da' ), array( 2, 'Monitori', '50.00', 0, 'Nema' ), array( 3, 'Laptopi', '75.50', 2, 'Na zalihi' ) );
		for ( $n = 4; $n <= 12; $n++ ) {
			$list[] = array( $n, 'Laptopi', '20.00', 1, 'Da' );
		}
		foreach ( $list as [ $n, $sub, $cost, $qty, $state ] ) {
			$more   = implode( '', array_map( static fn( $k ) => 'masa' === $k ? "<masa uom=\"kg\">9,{$n}</masa>" : "<{$k}>{$k} {$n}</{$k}>", array( 'boja', 'model', 'serija', 'jamstvo', 'porijeklo', 'materijal', 'napon', 'snaga', 'masa', 'velicina' ) ) );
			$items .= "<item><sifra>CBC-TEST-JS-{$n}</sifra><naziv>CBC test JS {$n}</naziv><brend>Acme</brend><grupa>Računala</grupa><podgrupa>{$sub}</podgrupa><opis>Opis {$n}</opis><slika>s{$n}.jpg</slika>{$more}</item>";
			$rows  .= "<stavka sifra=\"CBC-TEST-JS-{$n}\" cijena=\"{$cost}\" kolicina=\"{$qty}\" stanje=\"{$state}\" mpc=\"" . ( (float) $cost * 1.5 ) . '"/>';
			$feed  .= "<item><sifra>CBC-TEST-JS-{$n}</sifra><naziv>CBC test JS {$n}</naziv><brend>Acme</brend><cijena>{$cost}</cijena><kolicina>{$qty}</kolicina></item>";
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( "{$work}/catalog.xml", "<items>{$items}</items>" );
		file_put_contents( "{$work}/prices.xml", "<cjenik>{$rows}</cjenik>" );
		file_put_contents( "{$work}/sup.xml", "<items>{$feed}</items>" );

		// The wizard: a probe of the two sources, its poll, a second read of the samples and the joins for two main skus.
		wp_set_current_user( $admin );
		$token = Probe::start( $two, array(), false );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
		$poll    = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		$map     = cbc_test_field_map( (string) ( $poll['map'] ?? '' ) );
		$preview = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $map ) ), $admin, true )['json']['data'] ?? array();
		// A join is checked in the probe's task (pending until it ran, as the wizard follows it), then answered.
		$join = static function ( string $label ) use ( $token, $map, $admin ): array {
			$call = static fn() => cbc_test_call( array( Wizard::class, 'join' ), array( 'token' => $token, 'key' => $map['catalog']['by'][ $label ] ?? -1 ), $admin, true )['json']['data'] ?? array();
			$out  = $call();
			if ( ! empty( $out['pending'] ) ) {
				as_unschedule_all_actions( Probe::HOOK, array( $token ) );
				Probe::handle( $token );
				$out = $call();
			}
			return $out;
		};
		// "Postavke kategorija": the samples read again with one level only (pending until the probe's task ran).
		$catcall = static fn( string $set ) => cbc_test_call( array( Wizard::class, 'categories' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $map ), 'categories' => $set ), $admin, true )['json'] ?? array();
		$catset  = $catcall( '{"catalog":{"category":{"levels":["grupa"],"split":""}}}' );
		if ( ! empty( $catset['data']['pending'] ) ) {
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
			Probe::handle( $token );
			$catset = $catcall( '{"catalog":{"category":{"levels":["grupa"],"split":""}}}' );
		}
		$catbad = $catcall( '{"catalog":{"category":{"levels":["nema"],"split":""}}}' );
		// The picker as in a shop without these suppliers (a connected one is shown disabled, no form).
		$alone   = cbc_test_isolate_suppliers();
		$wizard  = $render( 'admin_page_connect-by-code-new', array( Wizard::class, 'render' ) );
		$alone();

		// The connecting screen as a running probe shows it (Probe::view() of the same draft, its
		// state set in place): the catalog downloading with a known size, the price list waiting;
		// then the price list read with no count yet. The draft goes back as it was.
		$real    = Probe::load( $token );
		$key     = Probe::progress_key( $token );
		$running = array();
		// The probe's lock is held as by its running task, so the poll does not revive the queued draft (Probe::watch()).
		$held = new Lock( $key, 600 );
		$held->acquire();
		$stage   = static function ( array $draft, string $phase, int $source, string $role, int $done, int $total ) use ( $token, $key, $admin ): array {
			$draft['probe']['status'] = 'queued';
			Probe::store( $token, $draft );
			Progress::finish( $key );
			Progress::start( $key, 'probe', 2 );
			Progress::phase( $phase, 0, $source, '', $role );
			usleep( 1100000 ); // Progress saves a step at most once a second.
			Progress::step( $done, $total );

			return cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		};
		$waiting = $real;
		unset( $waiting['files']['prices'], $waiting['probe']['sources']['prices'] );
		$running[] = $stage( $waiting, 'download', 0, 'catalog', 136 * MB_IN_BYTES, 200 * MB_IN_BYTES );
		$running[] = $stage( $real, 'read', 1, 'price_stock', 1234, 0 );
		// The next task of the same analysis keeps how far it is; the same download started again
		// after some bytes says so and starts from nothing.
		$queued                    = $real;
		$queued['probe']['status'] = 'queued';
		Progress::finish( $key );
		Progress::start( $key, 'probe', 2 );
		Progress::phase( 'read', 500, 0, '', 'catalog' );
		usleep( 1100000 );
		Progress::step( 300, 500 );
		Progress::start( $key, 'probe', 2 );
		Progress::phase( 'read', 500, 0, '', 'catalog' );
		$on = Probe::view( $token, $queued );
		Progress::phase( 'download', 0, 1, '', 'price_stock' );
		usleep( 1100000 );
		Progress::step( 4 * MB_IN_BYTES, 0 );
		Progress::start( $key, 'probe', 2 );
		Progress::phase( 'download', 0, 1, '', 'price_stock' );
		// The new transfer's first callback (no Range answer): only then is it shown, as a new download.
		Progress::bytes( null, 0, 0 );
		$redo = Probe::view( $token, $queued );
		Progress::finish( $key );
		$held->release();
		Probe::store( $token, $real );
		$check( 'sljedeći zadatak iste analize nastavlja napredak (bez povratka na 0)', 'Analiza kataloga…/60/300 / 500 zapisa · 60 %', $on['phase'] . '/' . $on['percent'] . '/' . $on['detail'] );
		$check( 'ponovno preuzimanje cijele datoteke: jasno rečeno, od nule, bez izmišljenog napretka', 'Ponovno preuzimanje cjenika…/da//Cjenik:Ponovno preuzimanje…', $redo['phase'] . '/' . ( $redo['busy'] ? 'da' : 'ne' ) . '/' . $redo['detail'] . '/' . $redo['sources'][1]['label'] . ':' . $redo['sources'][1]['text'] );
		$check( 'bez tehničkih podataka u prikazu (zadatak, serija, Action Scheduler, Budget)', 0, preg_match( '/zadat|serij|batch|chunk|scheduler|budget|worker/i', wp_json_encode( array( $on, $redo, array_column( $running, 'progress' ) ) ) ) );
		$v = $running[0]['progress'] ?? array();
		$check( 'prikaz preuzimanja: faza, preuzeto / ukupno i postotak, izvori (preuzima se, čeka)', 'Preuzimanje kataloga…/' . size_format( 136 * MB_IN_BYTES, 1 ) . ' / ' . size_format( 200 * MB_IN_BYTES, 1 ) . ' · 68 %/ne/68/Katalog:download,Cjenik:wait', ( $v['phase'] ?? '' ) . '/' . ( $v['detail'] ?? '' ) . '/' . ( ! empty( $v['busy'] ) ? 'da' : 'ne' ) . '/' . ( $v['percent'] ?? '' ) . '/' . implode( ',', array_map( static fn( $s ) => $s['label'] . ':' . $s['state'], $v['sources'] ?? array() ) ) );
		$v = $running[1]['progress'] ?? array();
		$check( 'prikaz analize bez poznatog ukupnog broja: neodređena traka, broj zapisa, katalog završen', 'Analiza cjenika…/' . number_format_i18n( 1234 ) . ' zapisa/da/Katalog:done,Cjenik:read', ( $v['phase'] ?? '' ) . '/' . ( $v['detail'] ?? '' ) . '/' . ( ! empty( $v['busy'] ) ? 'da' : 'ne' ) . '/' . implode( ',', array_map( static fn( $s ) => $s['label'] . ':' . $s['state'], $v['sources'] ?? array() ) ) );

		// The supplier page: the tab before a sample, then the sample's poll.
		Profiles::save( $one );
		$page   = $render( 'admin_page_connect-by-code-supplier', array( Supplier_Page::class, 'render' ), array( 'supplier' => $sup, 'tab' => 'mapping' ) );
		$sample = (string) ( cbc_test_call( array( Supplier_Page::class, 'sample' ), array( 'supplier' => $sup ), $admin, true )['json']['data']['token'] ?? '' );
		as_unschedule_all_actions( Probe::HOOK, array( $sample ) );
		Probe::handle( $sample );
		$spoll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $sample ), $admin, true )['json']['data'] ?? array();

		file_put_contents( "{$work}/tokens.json", wp_json_encode( array( 'wizard' => $token, 'sample' => $sample ) ) );
		file_put_contents(
			"{$work}/fixtures.json",
			wp_json_encode(
				array(
					'wizard'  => $wizard,
					'poll'    => $poll,
					'preview' => $preview,
					'catset'  => $catset['data'] ?? array(),
					'catbad'  => $catbad['data']['message'] ?? '',
					'joins'   => array( (string) ( $map['catalog']['by']['sifra'] ?? '' ) => $join( 'sifra' ), (string) ( $map['catalog']['by']['opis'] ?? '' ) => $join( 'opis' ) ),
					'token'   => $token,
					'running' => $running,
					'page'    => $page,
					'sample'  => $sample,
					'spoll'   => $spoll,
					// WooCommerce's names in the admin's language, for what the menus show.
					'labels'  => array(
						'inventory'   => __( 'Inventory', 'woocommerce' ),
						'images'      => __( 'Images', 'woocommerce' ),
						'weight'      => __( 'Weight', 'woocommerce' ),
						'description' => __( 'Product description', 'woocommerce' ),
						'name'        => __( 'Product name', 'woocommerce' ),
						'image'       => \ConnectByCode\Profile\Profile::targets()['image']['label'],
						'instock'     => \ConnectByCode\Import\Stock::statuses()['instock'],
					),
				)
			)
		);
		// phpcs:enable
		$check( 'proba čarobnjaka i uzorak dobavljača gotovi, bez uzorka proizvoda u odgovoru; brend uzorka', 'done/done/ne/Acme', ( $poll['status'] ?? '' ) . ( $poll['message'] ?? '' ) . '/' . ( $spoll['status'] ?? '' ) . ( $spoll['message'] ?? '' ) . '/' . ( isset( $poll['products'] ) ? 'da' : 'ne' ) . '/' . implode( ',', array_map( static fn( $n ) => $n['path'][0], array_filter( $preview['sources']['catalog']['brands'] ?? array(), static fn( $n ) => 1 === count( $n['path'] ) ) ) ) );
		$check( 'spajanje za jsdom: šifra → @sifra, opis → pitanje', '@sifra/pitanje', ( $map['prices']['keys'][ $join( 'sifra' )['joins']['prices'] ?? -1 ]['label'] ?? '-' ) . '/' . ( array_key_exists( 'prices', $join( 'opis' )['joins'] ?? array() ) && null === $join( 'opis' )['joins']['prices'] ? 'pitanje' : '-' ) );
		$check( 'stranice za jsdom: čarobnjak i tab Mapiranje', 'da/da', ( str_contains( $wizard, 'data-wizard-form' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $page, 'data-supplier-mapping' ) ? 'da' : 'ne' ) );
		break;

	case 'verify':
		echo "== Što je JS poslao (PHP)\n";
		$sent  = (array) json_decode( (string) file_get_contents( "{$work}/sent.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$token = $tokens()['wizard'] ?? '';
		wp_set_current_user( $admin );
		$draft = Probe::load( $token );
		if ( ! $draft ) {
			$check( 'nacrt čarobnjaka postoji', 'da', 'ne' );
			break;
		}
		$found = array_map( static fn( $s ) => $s['fields'] ?? array(), $draft['probe']['sources'] );
		$apply = static function ( string $json ) use ( $two, $found ) {
			try {
				return Field_Map::apply( $two['sources'], $found, (array) json_decode( $json, true ) );
			} catch ( \InvalidArgumentException $e ) {
				return $e->getMessage();
			}
		};
		$same = $apply( (string) ( $sent['unchanged'] ?? '' ) );
		$check( 'read() bez izmjena: polja točno kao u profilu', 'isti', is_array( $same ) && $same === $two['sources'] ? 'isti' : wp_json_encode( $same ) );
		$changed = $apply( (string) ( $sent['changed'] ?? '' ) );
		$attrs   = is_array( $changed ) ? (array) ( $changed[0]['fields']['attributes'] ?? array() ) : array();
		$check( 'izmjene: opis; kategorije bez ispravka ostaju', 'opis/isto', is_array( $changed ) ? ( $changed[0]['fields']['description'] ?? '-' ) . '/' . ( ( $changed[0]['fields']['category_path'] ?? null ) === $two['sources'][0]['fields']['category_path'] ? 'isto' : 'različito' ) : (string) $changed );
		$check( 'izmjene: Težina u pravom polju s jedinicom, dva svojstva', 'masa/masa/@uom/boja:boja,model:model', ( $changed[0]['fields']['weight']['path'] ?? '-' ) . '/' . ( $changed[0]['fields']['weight']['unit'] ?? '-' ) . '/' . implode( ',', array_map( static fn( $a ) => ( $a['label'] ?? '' ) . ':' . ( $a['path'] ?? '' ), $attrs ) ) );
		$check( 'izmjene: Zaliha na količini (broj), dostupnost više ne, slika ostaje', '@kolicina/-/slika', is_array( $changed ) ? ( $changed[1]['fields']['stock'] ?? '-' ) . '/' . ( $changed[1]['fields']['in_stock'] ?? '-' ) . '/' . ( $changed[0]['fields']['image'] ?? '-' ) : '-' );
		$check( 'pravila obrade iz zupčanika spremljena uz polje i provjerena (Record_Rules)', 'brend/grupa:starts:Rač/naziv:text:desc/first', is_array( $changed ) ? ( $changed[0]['fields']['brand']['path'] ?? '-' ) . '/' . implode( ':', (array) ( $changed[0]['fields']['brand']['records']['filter']['when'][0] ?? array() ) ) . '/' . implode( ':', (array) ( $changed[0]['fields']['brand']['records']['sort'][0] ?? array() ) ) . '/' . ( $changed[0]['fields']['brand']['records']['select']['mode'] ?? '-' ) : (string) $changed );
		$check( 'isti ključ na još jedno polje (dodani redak): naziv i kao kratki opis, naziv ostaje naziv', 'naziv/naziv', is_array( $changed ) ? ( $changed[0]['fields']['short_description'] ?? '-' ) . '/' . ( $changed[0]['fields']['name'] ?? '-' ) : '-' );
		// 8.9.4: one key into more fields (its own and a list such as an attribute), never twice into the same one.
		$multi = (string) array_key_first( array_filter( Field_Map::choices(), static fn( $t ) => $t['multi'] ) );
		$base  = (array) json_decode( (string) ( $sent['unchanged'] ?? '' ), true );
		$sid   = (string) array_key_first( $base );
		$mapped = array_filter( (array) ( $base[ $sid ]['keys'] ?? array() ), static fn( $k ) => '' !== (string) ( $k['as'] ?? '' ) );
		$ki    = (int) array_key_first( $mapped );
		$kk    = (string) ( $mapped[ $ki ]['key'] ?? '' );
		$plus  = static function ( int $n ) use ( $base, $sid, $ki, $kk, $multi ) {
			$post = $base;
			for ( $j = 0; $j < $n; $j++ ) {
				$post[ $sid ]['more'][] = array( 'i' => $ki, 'key' => $kk, 'as' => $multi );
			}
			return (string) wp_json_encode( $post );
		};
		$both  = $apply( $plus( 1 ) );
		$again = $apply( $plus( 2 ) );
		$check( "isti ključ u svoje polje i u {$multi}: spremljeno; dvaput u isto polje: odbijeno s razlogom", 'spremljeno/odbijeno', ( is_array( $both ) ? 'spremljeno' : (string) $both ) . '/' . ( is_string( $again ) && str_contains( $again, 'dvaput' ) ? 'odbijeno' : wp_json_encode( $again ) ) );
		$saved = $apply( (string) ( $sent['saved'] ?? '' ) );
		$check( 'spremanje: mapiranje koraka Mapiranje i ispravljen izvor kategorija (jedna razina, razdvajač s razmacima)', 'isto/{"path":"grupa","split":" / "}', ( is_array( $saved ) && is_array( $changed ) && array_diff_key( $saved[0]['fields'], array( 'category_path' => 1 ) ) === array_diff_key( $changed[0]['fields'], array( 'category_path' => 1 ) ) && $saved[1] === $changed[1] ? 'isto' : 'različito' ) . '/' . wp_json_encode( is_array( $saved ) ? $saved[0]['fields']['category_path'] ?? null : $saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$check( 'spremanje: marže stabla brendova (cijeli brend 15, brend u kategoriji eksplicitno 0)', '[{"key":"acme","margin":"15"},{"key":"acme > racunala","margin":"0"}]', (string) ( $sent['brands'] ?? '' ) );
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => (string) ( $sent['saved'] ?? '' ) ), $admin, true );
		$check( 'server prihvaća izmijenjeno mapiranje (ponovno čitanje uzoraka): zapisi, kategorije iz ispravljenog izvora', '200/12/Računala', $r['status'] . '/' . ( $r['json']['data']['sources']['catalog']['records'] ?? 0 ) . '/' . ( current( $r['json']['data']['sources']['catalog']['categories'] ?? array() )['path'][0] ?? '' ) );

		$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $sup, 'cbc_section' => 'mapping', 'mapping' => (string) ( $sent['supplier'] ?? '' ), 'sample' => (string) ( $sent['sample'] ?? '' ) ), $admin, true );
		$check( 'tab Mapiranje: poslana forma spremljena (naziv iz brend, brend iz naziv)', 'rewrite/brend/naziv', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : 'odbijeno' ) . '/' . ( Profiles::all()[ $sup ]['sources'][0]['fields']['name'] ?? '-' ) . '/' . ( Profiles::all()[ $sup ]['sources'][0]['fields']['brand'] ?? '-' ) );
		break;

	case 'cleanup':
		wp_set_current_user( $admin );
		foreach ( $tokens() as $token ) {
			$draft = get_transient( Probe::DRAFT . $token );
			if ( is_array( $draft ) ) {
				Probe::forget( $token, $draft );
			}
			as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		}
		delete_transient( 'cbc_sample_' . $admin . '_' . $sup );
		if ( isset( Profiles::all()[ $sup ] ) ) {
			cbc_test_forget_calls( $sup );
			Profiles::delete( $sup );
		}
		foreach ( array( 'cbc_feed', 'cbc_log', 'cbc_links' ) as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $sup ) );
		}
		break;
}
PHP

cat > "$JS_FILE" <<'NODE'
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { JSDOM, VirtualConsole } = require( path.join( process.env.JSDOM_DIR, 'node_modules/jsdom' ) );

const PLUGIN = process.env.CBC_PLUGIN;
const WORK = process.env.CBC_WORK;
const fx = JSON.parse( fs.readFileSync( path.join( WORK, 'fixtures.json' ), 'utf8' ) );
const sent = {};

function check( label, expected, actual ) {
	const pass = String( expected ) === String( actual );

	console.log( ( pass ? 'OK' : 'FAIL' ).padEnd( 5 ) + ' ' + label + ': očekivano ' + expected + ', dobiveno ' + actual );
}

/* A page of the plugin with its scripts run; AJAX answers come from respond( action, body ). */
function page( html, scripts, respond, url ) {
	const console = new VirtualConsole();
	const errors = [];

	console.on( 'jsdomError', ( e ) => errors.push( e.message ) );
	console.on( 'error', ( e ) => errors.push( String( e ) ) );

	const dom = new JSDOM( '<!DOCTYPE html><html><body>' + html + '</body></html>', { runScripts: 'outside-only', url: url || 'http://shop.local/wp-admin/admin.php', virtualConsole: console, pretendToBeVisual: true } );
	const w = dom.window;
	const calls = [];
	// The stock statistics are asked in the background (field-map.js stats()): apart, so "the last call" stays the user's.
	const stock = [];

	w.cbcAdmin = { ajax: 'http://shop.local/wp-admin/admin-ajax.php', nonce: 'nonce', error: 'Zahtjev nije uspio.', removeText: 'Ukloni: %s' };
	w.cbcConfirm = {};
	w.scrolls = [];
	w.scrollTo = ( o ) => w.scrolls.push( o );
	w.matchMedia = () => ( { matches: false } );
	w.fetch = ( url, options ) => {
		const body = Object.fromEntries( new w.URLSearchParams( String( options.body ) ) );
		const data = respond( body.action, body );

		( 'cbc_wizard_stock' === body.action ? stock : calls ).push( body );

		return Promise.resolve( { json: () => Promise.resolve( undefined === data ? { success: false, data: { message: 'nepoznata akcija ' + body.action } } : { success: true, data: data } ) } );
	};

	scripts.forEach( ( file ) => w.eval( fs.readFileSync( path.join( PLUGIN, 'assets/js', file ), 'utf8' ) ) );

	return { w: w, d: w.document, calls: calls, stock: stock, errors: errors };
}

const settle = async () => {
	for ( let i = 0; i < 20; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};

( async () => {
	/* ---------- Čarobnjak ---------- */
	console.log( '== Čarobnjak (jsdom)' );

	// failPreview: the server refuses the next readings (a category source it does not take).
	let failPreview = false;
	const wiz = page( fx.wizard, [ 'admin.js', 'category-tree.js', 'category-settings.js', 'field-map.js', 'sources.js', 'wizard.js' ], ( action, body ) => ( {
		cbc_wizard_start: { token: fx.token },
		cbc_wizard_poll: fx.poll,
		cbc_wizard_preview: failPreview ? undefined : fx.preview,
		cbc_wizard_categories: fx.catset,
		cbc_wizard_join: fx.joins[ body.key ],
		cbc_wizard_rules: { lines: [ 'Pregled za primjer proizvoda (šifra CBC-TEST-JS-1): samo zapisi tog proizvoda u ovom izvoru, ne cijeli katalog.' ], values: [ 'Acme' ], warn: false },
		cbc_wizard_chain: { items: [ { label: 'Katalog · naziv', values: [], why: '' }, { label: 'Katalog · brend', values: [ 'Acme' ], why: '' } ], won: 1 },
		cbc_wizard_stock: { records: 12, instock: 10, outofstock: 1, onbackorder: 0, unknown: 1, exact: true },
		cbc_wizard_save: { redirect: 'http://shop.local/wp-admin/admin.php?page=connect-by-code&cbc_done=added' },
		cbc_source_put: { token: fx.token, id: 'src_test' },
		cbc_source_name: { sources: fx.poll.list },
	} )[ action ] );
	const { d, w } = wiz;
	const confirms = [];
	w.cbcConfirm.open = ( o ) => {
		confirms.push( o.message );
		o.onConfirm();
	};
	const fire = ( node, type ) => node.dispatchEvent( new w.Event( type, { bubbles: true } ) );
	const q = ( selector, root ) => ( root || d ).querySelector( selector );
	const qa = ( selector, root ) => [ ...( root || d ).querySelectorAll( selector ) ];
	const active = () => q( '[data-wizard-panel].is-active' )?.dataset.step;
	const error = () => ( q( '[data-wizard-error]' ).hidden ? '' : q( '[data-wizard-error] p' ).textContent );
	const actions = () => wiz.calls.map( ( c ) => c.action.replace( 'cbc_wizard_', '' ) ).join( ',' );

	check( 'skripte se učitaju bez greške', 0, wiz.errors.length + ( wiz.errors.length ? ' ' + wiz.errors[ 0 ] : '' ) );
	check( 'korak 1: test čeka odabir izvora', 'da', q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' );

	// A template's card: its access form drawn, then scrolled to (smoothly); nothing on load.
	await settle();
	const onLoad = w.scrolls.length;
	const card = q( 'input[name="template"]:not([value="custom"]):not(:disabled)' );
	card.checked = true;
	fire( card, 'change' );
	await new Promise( ( resolve ) => w.requestAnimationFrame( () => setTimeout( resolve, 0 ) ) );
	check( 'predložak: pomak do obrasca pristupnih podataka (glatko), ne pri učitavanju', '0/1/smooth/' + card.value, onLoad + '/' + w.scrolls.length + '/' + ( w.scrolls[ 0 ]?.behavior ?? '-' ) + '/' + ( q( '[data-wizard-form="' + card.value + '"]' ) ? card.value : '-' ) );

	const mode = q( 'input[name="template"][value="custom"]' );
	mode.checked = true;
	fire( mode, 'change' );
	q( '[data-wizard-form="custom"] [name="values[name]"]' ).value = 'Test JS';
	q( '[data-wizard-form="custom"] [name="values[url]"]' ).value = 'https://example.invalid/feed.xml';
	fire( q( '[data-wizard-form="custom"] [name="values[url]"]' ), 'input' );
	check( 'korak 1: vlastiti izvor s nazivom i adresom omogućuje test', 'ne', q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' );

	// Dodaj izvor before the test: an FTPS source, then one signing in with its access data (same), the first removed again.
	const addSource = () => {
		q( '[data-wizard-source-add]' ).click();
		return qa( '[data-wizard-source]' ).at( -1 );
	};
	const ftps = addSource();
	q( '[data-source-mode="ftps"]', ftps ).click();
	check( 'Dodaj izvor: drugi izvor (FTPS), test čeka adresu poslužitelja', 'Izvor 2/ftp/ftps/da', q( '[data-wizard-source-title]', ftps ).textContent + '/' + q( '[data-source-transport]', ftps ).value + '/' + q( '[data-source-part="tls"]', ftps ).value + '/' + ( q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' ) );
	q( '[data-source-field="name"]', ftps ).value = 'Cjenik';
	fire( q( '[data-source-field="name"]', ftps ), 'change' );
	q( '[data-source-part="host"]', ftps ).value = 'ftp.example.invalid';
	q( '[data-source-field="user"]', ftps ).value = 'kupac';
	q( '[data-source-part="manual"]', ftps ).checked = true;
	fire( q( '[data-source-part="manual"]', ftps ), 'change' );
	q( '[data-source-part="path"]', ftps ).value = '/izvoz/cjenik.csv';
	fire( q( '[data-source-part="path"]', ftps ), 'input' );
	const same = addSource();
	q( '[data-source-mode="ftp"]', same ).click();
	check( 'treći izvor iste vrste: prijava drugog izvora ponuđena po nazivu', 'Kao izvor: Cjenik', qa( '[data-source-same] option', same ).map( ( o ) => o.textContent ).filter( Boolean ).slice( 1 ).join( ',' ) );
	q( '[data-source-same]', same ).value = 'more2';
	fire( q( '[data-source-same]', same ), 'change' );
	q( '[data-source-part="manual"]', same ).checked = true;
	fire( q( '[data-source-part="manual"]', same ), 'change' );
	q( '[data-source-part="path"]', same ).value = '/izvoz/zaliha.csv';
	fire( q( '[data-source-part="path"]', same ), 'input' );
	const extra = addSource();
	q( '[data-wizard-source-drop]', extra ).click();
	check( 'isti pristupni podaci: korisnik se ne traži; uklonjen izvor nestaje; test omogućen', 'skriven/3/ne', ( q( '[data-source-field="user"]', same ).closest( '[hidden]' ) ? 'skriven' : 'vidljiv' ) + '/' + qa( '[data-wizard-source]' ).length + '/' + ( q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' ) );

	q( '[data-wizard="start"]' ).click();
	await settle();
	const sentMore = JSON.parse( wiz.calls.find( ( c ) => 'cbc_wizard_start' === c.action )?.more || '[]' );
	check( 'Testiraj vezu šalje sve izvore zajedno: dodatni s ključem, adresom poslužitelja, putanjom i prijavom (same)', 'more2:Cjenik:ftp:ftps://ftp.example.invalid:/izvoz/cjenik.csv:kupac:|more3::ftp::/izvoz/zaliha.csv:-:more2', sentMore.map( ( m ) => [ m.key, m.values.name || '', m.values.transport, m.values.url || '', m.values.path, m.values.user ?? '-', m.values.same || '' ].join( ':' ) ).join( '|' ) );
	check( 'Testiraj vezu: start i poll, nakon analize izravno na mapiranje, bez prikaza uzorka', 'mapping/start,poll/0/0', active() + '/' + actions().replace( /,preview$/, '' ) + '/' + qa( '[data-wizard-result], .sample__count' ).length + '/' + qa( '[data-step="connect"] .sample tbody tr' ).length );
	check( 'koraci po zajedničkoj definiciji, bez tehničkog koraka izvora, numerirani redom', 'source,mapping,categories,brands,summary/1,2,3,4,5', qa( '[data-wizard-step]' ).map( ( li ) => li.dataset.step ).join( ',' ) + '/' + qa( '.wizard__step-num' ).map( ( n ) => n.textContent ).join( ',' ) );
	q( '[data-step="mapping"] [data-wizard="sources"]' ).click();
	check( 'mapiranje: Izvori podataka otvara popis izvora', 'connect', active() );

	// Step 2: the sources (sources.js): the list from the poll, "Dodaj izvor" and its form.
	const sources = q( '[data-sources]' );
	const last = () => wiz.calls.at( -1 );
	check( 'korak 2: popis izvora iz polla, glavni prvi', 'catalog,prices/Glavni', qa( '[data-source-row]', sources ).map( ( row ) => row.dataset.sourceRow ).join( ',' ) + '/' + q( '[data-source-row] .sample__tag', sources ).textContent );
	q( '[data-source-add]', sources ).click();
	const sform = q( '[data-source-form]', sources );
	const field = ( key ) => q( '[data-source-field="' + key + '"]', sform );
	check( 'Dodaj izvor: obrazac otvoren, gumb skriven', 'otvoren/skriven', ( sform.hidden ? 'zatvoren' : 'otvoren' ) + '/' + ( q( '[data-source-add]', sources ).hidden ? 'skriven' : 'vidljiv' ) );
	field( 'transport' ).value = 'cert';
	fire( field( 'transport' ), 'change' );
	check( 'vrsta s certifikatom: certifikat i PIN, bez korisnika i lozinke', 'ne/ne/da/da', [ 'cert', 'cert_pin', 'user', 'pass' ].map( ( key ) => ( field( key ).closest( '[data-source-show]' ).hidden ? 'da' : 'ne' ) ).join( '/' ) );
	field( 'transport' ).value = 'http';
	fire( field( 'transport' ), 'change' );
	const calls = wiz.calls.length;
	field( 'url' ).value = 'ftp://example.invalid/x.xml';
	q( '[data-source-test]', sources ).click();
	await settle();
	check( 'adresa koja ne odgovara vrsti: poruka, bez poziva', 'da/0', ( q( '[data-sources-error]', sources ).hidden ? 'ne' : 'da' ) + '/' + ( wiz.calls.length - calls ) );
	field( 'name' ).value = 'Cjenik B';
	field( 'url' ).value = 'https://example.invalid/b.xml';
	check( 'URL: korisnik i lozinka tek uz prijavu korisničkim imenom', 'skriveni', field( 'user' ).closest( '[hidden]' ) ? 'skriveni' : 'vidljivi' );
	q( '[data-source-part="http_auth"]', sform ).value = 'pass';
	fire( q( '[data-source-part="http_auth"]', sform ), 'change' );
	field( 'user' ).value = 'kupac';
	q( '[data-source-test]', sources ).click();
	await settle();
	const put = wiz.calls.find( ( c ) => 'cbc_source_put' === c.action );
	check( 'Testiraj izvor: šalje izvor uz token, zatvara obrazac i ponovno prati probu', 'Cjenik B/http/kupac/' + fx.token + '/zatvoren/cbc_wizard_poll', [ put?.[ 'values[name]' ], put?.[ 'values[transport]' ], put?.[ 'values[user]' ], put?.token, sform.hidden ? 'zatvoren' : 'otvoren', last().action ].join( '/' ) );
	check( 'skriveni (certifikat) se ne šalju', 'ne', put && 'values[cert_pin]' in put ? 'da' : 'ne' );
	const name = q( '[data-source-row="prices"] [data-source-name]', sources );
	name.value = 'Veleprodaja';
	fire( name, 'change' );
	await settle();
	check( 'naziv izvora: sprema se bez probe', 'cbc_source_name/prices/Veleprodaja', [ last().action, last().id, last().name ].join( '/' ) );

	// Uredi on a source of the template: the form with its format and record path, never a secret;
	// a source sharing its access data says so.
	const prow = q( '[data-source-row="prices"]', sources );
	q( '[data-source-action="edit"]', prow ).click();
	check( 'Uredi izvor predloška: obrazac s formatom i putanjom zapisa, adresa prazna, bez napomene o dijeljenju', 'xml/' + JSON.parse( prow.dataset.sourceData ).record + '//skrivena', [ field( 'format' ).value, field( 'record' ).value, field( 'url' ).value, q( '[data-source-shared]', sform ).hidden ? 'skrivena' : 'vidljiva' ].join( '/' ) );
	prow.dataset.sourceData = JSON.stringify( Object.assign( JSON.parse( prow.dataset.sourceData ), { shared: 'Katalog' } ) );
	q( '[data-source-action="edit"]', prow ).click();
	check( 'izvor koji dijeli pristupne podatke: napomena s nazivom drugog izvora', 'vidljiva/da', ( q( '[data-source-shared]', sform ).hidden ? 'skrivena' : 'vidljiva' ) + '/' + ( q( '[data-source-shared]', sform ).textContent.includes( 'Katalog' ) ? 'da' : 'ne' ) );

	// Uredi an FTP source: its server, port and connection shown, secrets empty; unchanged they are not sent, so the stored ones stay.
	const keepData = prow.dataset.sourceData;
	prow.dataset.sourceData = JSON.stringify( { name: 'FTP izvor', label: 'FTP izvor', transport: 'ftp', format: 'csv', record: '', entry: '', user: 'kupac', host_key: '', host: 'ftp.example.invalid', port: '2121', tls: 'ftps', http_auth: 'pass', sftp_auth: 'pass', shared: '' } );
	q( '[data-source-action="edit"]', prow ).click();
	const ftpPart = ( key ) => q( '[data-source-part="' + key + '"]', sform );
	check( 'Uredi FTP izvor: poslužitelj, port i veza iz spremljenog, lozinka prazna uz napomenu, gumb Testiraj vidljiv', 'ftp.example.invalid/2121/ftps/kupac//' + JSON.parse( q( '[data-sources-text]', sources ).textContent ).keep + '/vidljiv', [ ftpPart( 'host' ).value, ftpPart( 'port' ).value, ftpPart( 'tls' ).value, field( 'user' ).value, field( 'pass' ).value, field( 'pass' ).placeholder, q( '[data-source-test]', sources ).hidden ? 'skriven' : 'vidljiv' ].join( '/' ) );
	const sentBefore = wiz.calls.length;
	q( '[data-source-test]', sources ).click();
	await settle();
	const kept = wiz.calls.slice( sentBefore ).find( ( c ) => 'cbc_source_put' === c.action );
	check( 'Uredi bez promjene poslužitelja i lozinke: adresa se ne šalje, lozinka prazna (spremljene ostaju)', 'ne/prazna/kupac/prices', [ kept && 'values[url]' in kept ? 'da' : 'ne', kept && '' === kept[ 'values[pass]' ] ? 'prazna' : 'upisana', kept?.[ 'values[user]' ], kept?.id ].join( '/' ) );
	prow.dataset.sourceData = keepData;
	q( '[data-source-add]', sources ).click();
	field( 'transport' ).value = 'sftp';
	fire( field( 'transport' ), 'change' );
	check( 'novi SFTP izvor: Poveži se umjesto Testiraj dok putanja nije upisana', 'skriven/vidljiv', ( q( '[data-source-test]', sources ).hidden ? 'skriven' : 'vidljiv' ) + '/' + ( q( '[data-source-browse]', sform ).closest( '[hidden]' ) ? 'skriven' : 'vidljiv' ) );
	q( '[data-source-cancel]', sources ).click();

	q( '[data-step="connect"] [data-wizard="next"]' ).click();
	await settle();
	const map = q( '[data-fieldmap]' );
	// A source's part of the mapping (8.9.4): its rows, rules and stock in the one table (data-fieldmap-of) and its block in Napredne postavke.
	const section = ( id ) => {
		const all = ( selector ) => [ ...new Set( [ ...map.querySelectorAll( '[data-fieldmap-of="' + id + '"], [data-fieldmap-source="' + id + '"]' ) ].flatMap( ( node ) => [ ...( node.matches( selector ) ? [ node ] : [] ), ...node.querySelectorAll( selector ) ] ) ) ];

		return { querySelectorAll: all, querySelector: ( selector ) => all( selector )[ 0 ] || null };
	};
	const tr = ( id, path ) => qa( '[data-fieldmap-key]', section( id ) ).find( ( row ) => row.dataset.fieldmapPath === path );
	const as = ( id, label ) => q( '[data-fieldmap-as]', tr( id, label ) );
	const pick = ( id, label, value ) => {
		as( id, label ).value = value;
		fire( as( id, label ), 'change' );
	};
	const off = ( id, label, value ) => q( 'option[value="' + value + '"]', as( id, label ) ).disabled;
	const join = () => section( 'prices' ).querySelector( '[data-fieldmap-join]' );
	const joinState = () => ( q( '[data-fieldmap-join-select]', join() ).selectedOptions[ 0 ]?.value ? q( '[data-fieldmap-join-select]', join() ).selectedOptions[ 0 ].textContent : '-' ) + '/' + ( q( '[data-fieldmap-join-ask]', join() ).hidden ? 'bez pitanja' : 'pitanje' );

	check( 'mapiranje: tablice obaju izvora iz polla, bez pregleda proizvoda', 'mapping/catalog,prices/0', active() + '/' + qa( '[data-fieldmap-source]', map ).map( ( s ) => s.dataset.fieldmapSource ).join( ',' ) + '/' + qa( '[data-wizard-preview]' ).length );
	// 8.8.3: a gear per row, shown only for a mapped field that takes rules (not the sku), its rules closed.
	check( 'svaki ključ kataloga ima redak (nemapirani skriveni), povezani na vrhu; tri stupca; zupčanik samo uz polje s pravilima ili obradom vrijednosti, zatvoren; napredne postavke s dva izvora zatvorene; bez napomena', '17/sifra/3/da/0/3/0', qa( '[data-fieldmap-key]', section( 'catalog' ) ).length + '/' + qa( '[data-fieldmap-key]', section( 'catalog' ) )[ 0 ].cells[ 0 ].firstElementChild.textContent.trim() + '/' + qa( '.fieldmap__table > thead th', map ).length + '/' + ( qa( '[data-fieldmap-key]', section( 'catalog' ) ).every( ( row ) => q( '[data-fieldmap-gear]', row ).hidden === ( ( ( v, d ) => ! v || ( ! d.ruled.includes( v ) && ! d.shaped[ v ] ) )( q( '[data-fieldmap-as]', row ).value, JSON.parse( q( '[data-fieldmap-data]', map ).textContent ) ) ) ) ? 'da' : 'ne' ) + '/' + qa( '[data-fieldmap-panel]:not([data-fieldmap-template])', map ).length + '/' + qa( '[data-fieldmap-advanced], [data-fieldmap-source]', map ).filter( ( d ) => ! d.open ).length + '/' + qa( '.fieldmap__note', map ).length );
	check( 'dodatni izvor: Identifikator proizvoda sifra, bez pitanja, bez opcije Šifra; bez „prema predlošku”', 'sifra/bez pitanja/0/ne', joinState() + '/' + qa( '[data-fieldmap-as] option[value="sku"]', section( 'prices' ) ).length + '/' + ( map.textContent.includes( 'prema predlošku' ) ? 'da' : 'ne' ) );
	{
		// The link component (partials/source-link.php, cbcAdmin.link): the main sku by default; another source shows only its keys and the probe's result.
		const link = q( '[data-link]', join() );
		const from = q( '[data-link-source]', link );
		const toBox = () => qa( '[data-link-to-box]', link ).filter( ( b ) => ! b.hidden ).map( ( b ) => b.dataset.linkToBox ).join( ',' );
		const before = from.value + '/' + ( toBox() || '-' ) + '/' + ( q( '[data-link-result]', link ).hidden ? 'bez rezultata' : 'rezultat' ) + '/' + JSON.stringify( link.cbcLink() );
		from.value = 'catalog';
		from.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const to = q( '[data-link-to="catalog"]', link );
		to.value = to.options[ 1 ].value;
		to.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const chosen = JSON.stringify( link.cbcLink() ) + '/' + toBox() + '/' + ( q( '[data-link-result]', link ).hidden ? '' : q( '[data-link-result]', link ).textContent.trim() !== '' ? 'rezultat' : '' );
		from.value = '';
		from.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		check( 'veza: zadano šifra glavnog izvora; drugi izvor pokazuje samo svoje ključeve i rezultat iz analize', '/-/bez rezultata/{"source":"","to":"","key":"@sifra","tree":null} | {"source":"catalog","to":"' + to.options[ 1 ].value + '","key":"@sifra","tree":null}/catalog/rezultat | -', before + ' | ' + chosen + ' | ' + ( toBox() || '-' ) );

		// 8.8.1: the tree and the composite key show only with another source; the full path is a key only of a tree.
		const own = q( '[data-link-key]', link );
		const full = q( '[data-link-full]', own );
		const ownBefore = own.value;
		const more = q( '[data-link-more]', link );
		const hiddenFirst = more.hidden + '/' + full.disabled;
		from.value = 'catalog';
		from.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const shown = more.hidden + '/' + q( '[data-link-tree]', link ).hidden;
		q( '[data-link-tree-on]', link ).checked = true;
		q( '[data-link-tree-on]', link ).dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const keys = qa( '[data-link-tree-key]', link );
		keys.forEach( ( one, i ) => {
			one.value = one.options[ i + 1 ].value;
			one.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		} );
		own.value = '#path';
		own.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const parts = q( '[data-link-parts="catalog"]', link );
		const partState = parts.hidden + '/' + q( '[data-link-to-box="catalog"]', link ).hidden;
		q( '[data-link-part-key]', parts ).value = q( '[data-link-part-key]', parts ).options[ 1 ].value;
		q( '[data-link-part-key]', parts ).dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		fire( q( '[data-link-part-add]', parts ), 'click' );
		const second = qa( '[data-link-part-key]', parts )[ 1 ];
		second.value = second.options[ 2 ].value;
		second.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		const got = link.cbcLink();
		let asked = null;
		map.addEventListener( 'cbc:link-preview', ( event ) => ( asked = JSON.parse( event.detail.link ) ), { once: true } );
		fire( q( '[data-link-preview-run]', link ), 'click' );
		check(
			'veza 8.8.1: stablo i složeni ključ samo uz drugi izvor; puna putanja tek uz stablo; razine redom; pregled šalje istu vezu',
			'true/true | false/true | false/true | #path/2/' + keys[ 0 ].options[ 1 ].value + '/da',
			hiddenFirst + ' | ' + shown + ' | ' + partState + ' | ' + got.key + '/' + got.to.length + '/' + ( got.tree ? got.tree.id : '-' ) + '/' + ( asked && JSON.stringify( asked ) === JSON.stringify( got ) ? 'da' : 'ne' )
		);
		q( '[data-link-tree-on]', link ).checked = false;
		q( '[data-link-tree-on]', link ).dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		check( 'veza 8.8.1: bez stabla puna putanja nije dostupna (ključ se poništava)', '/true', own.value + '/' + full.disabled );
		from.value = '';
		own.value = ownBefore;
		from.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
		own.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
	}
	check( 'ključevi bez "@" (stanje, cijena), šalje se putanja', 'stanje/cijena/@stanje/0', tr( 'prices', '@stanje' ).cells[ 0 ].firstElementChild.textContent.trim() + '/' + tr( 'prices', '@cijena' ).cells[ 0 ].firstElementChild.textContent.trim() + '/' + tr( 'prices', '@stanje' ).dataset.fieldmapPath + '/' + qa( '[data-fieldmap-key] th', map ).filter( ( th ) => th.textContent.trim().startsWith( '@' ) ).length );
	check( 'jedinica u retku roditelja: masa "9,1 kg", bez retka masa/@uom', '9,1 kg/ne', tr( 'catalog', 'masa' ).cells[ 1 ].textContent.trim() + '/' + ( tr( 'catalog', 'masa/@uom' ) ? 'da' : 'ne' ) );
	check( 'čisti nazivi izbora: Slika proizvoda bez tehničkog teksta', 'image/' + fx.labels.image, as( 'catalog', 'slika' ).value + '/' + as( 'catalog', 'slika' ).selectedOptions[ 0 ].textContent.trim() );

	// One key per choice: taken options are disabled in the other rows; Galerija and Svojstvo are not; "Ne uvozi" always is free.
	check( 'zauzeto: Naziv onemogućen u drugim retcima s razlogom, Ne uvozi slobodno; bez internih izbora (razine kategorija, rezervni opis)', 'da/ne/ne/' + fx.labels.name + '/Zauzeto/Već mapirano: naziv/0', [ off( 'catalog', 'opis', 'name' ), off( 'catalog', 'opis', '' ), off( 'catalog', 'naziv', 'name' ) ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) + '/' + q( 'option[value="name"]', as( 'catalog', 'opis' ) ).textContent + '/' + q( 'option[value="name"]', as( 'catalog', 'opis' ) ).dataset.cbcBadge + '/' + q( 'option[value="name"]', as( 'catalog', 'opis' ) ).title + '/' + qa( '[data-fieldmap-as] option[value^="cat"], [data-fieldmap-as] option[value="description2"]', map ).length );
	check( 'jedinstveno kroz izvore: Naziv iz kataloga onemogućen u cjeniku, razlog s izvorom', 'da/' + fx.labels.name + '/Već mapirano: naziv · ' + q( '[data-fieldmap-source="catalog"] h3' ).textContent.trim() + '/ne', ( off( 'prices', '@kolicina', 'name' ) ? 'da' : 'ne' ) + '/' + q( 'option[value="name"]', as( 'prices', '@kolicina' ) ).textContent + '/' + q( 'option[value="name"]', as( 'prices', '@kolicina' ) ).title + '/' + ( q( 'option[value="name"]', as( 'prices', '@kolicina' ) ).title.includes( 'catalog' ) ? 'da' : 'ne' ) );
	check( 'Slika proizvoda jednom ključu, Galerija slobodna', 'da/ne', ( off( 'catalog', 'opis', 'image' ) ? 'da' : 'ne' ) + '/' + ( off( 'catalog', 'opis', 'gallery' ) ? 'da' : 'ne' ) );
	pick( 'catalog', 'boja', 'attribute' );
	check( 'Svojstvo ostaje slobodno i kad ga jedan ključ ima', 'ne', off( 'catalog', 'model', 'attribute' ) ? 'da' : 'ne' );
	pick( 'catalog', 'naziv', '' );
	check( 'oslobođen Naziv opet se može odabrati drugdje', 'ne', off( 'catalog', 'opis', 'name' ) ? 'da' : 'ne' );
	pick( 'catalog', 'naziv', 'name' );
	pick( 'catalog', 'boja', '' );
	// The sku is one key of the main source too (it was left out of the check before).
	check( 'Šifra jednom ključu glavnog izvora: onemogućena u drugim retcima s razlogom, slobodna u svom', 'da/da/Već mapirano: sifra/ne', [ off( 'catalog', 'naziv', 'sku' ), off( 'catalog', 'grupa', 'sku' ) ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) + '/' + q( 'option[value="sku"]', as( 'catalog', 'naziv' ) ).title + '/' + ( off( 'catalog', 'sifra', 'sku' ) ? 'da' : 'ne' ) );
	// A choice on two keys (a saved mapping, or a form sent around the menu) is named over the tables and refused.
	pick( 'catalog', 'opis', 'name' );
	const twiceText = q( '[data-fieldmap-dupes] p', map ).textContent;
	pick( 'catalog', 'opis', '' );
	check( 'isti izbor na dva ključa: upozorenje nad tablicama, nestaje kad se jedan oslobodi', 'da/skriveno', ( twiceText.includes( 'odabrano na dva ključa' ) && twiceText.includes( 'naziv' ) && twiceText.includes( 'opis' ) ? 'da' : 'ne' ) + '/' + ( q( '[data-fieldmap-dupes]', map ).hidden ? 'skriveno' : 'vidljivo' ) );

	check( 'kategorije: ključevi bez izbora (postavljaju se u koraku Kategorije i marže)', '/', as( 'catalog', 'grupa' ).value + '/' + as( 'catalog', 'podgrupa' ).value );
	check( 'dostupnost (tekst) kao Zaliha; zauzeta Zaliha onemogućena na @kolicina', 'stock/da', as( 'prices', '@stanje' ).value + '/' + ( off( 'prices', '@kolicina', 'stock' ) ? 'da' : 'ne' ) );
	{
		const box = q( '[data-fieldmap-stock]', section( 'prices' ) );
		const shown = qa( '[data-fieldmap-values]:not([hidden]) [data-fieldmap-stock-for]:not([hidden])', box ).map( ( p ) => p.textContent.trim() ).join( '|' );
		check( 'blok zalihe samo uz Količinu: način, pravila, vrijednosti ključa s brojem zapisa', 'ne/da/status/3/Vrijednosti: Da (10), Nema (1), Na zalihi (1)', ( q( '[data-fieldmap-stock]', section( 'catalog' ) ).hidden ? 'ne' : 'da' ) + '/' + ( box.hidden ? 'ne' : 'da' ) + '/' + q( '[data-fieldmap-stock-mode]', box ).value + '/' + qa( '[data-fieldmap-rule]:not([data-fieldmap-template])', box ).length + '/' + shown );
		check( 'pravila: operator, vrijednost, WooCommerce status (oznake WooCommercea), radnja', 'Operator|Vrijednost dobavljača|WooCommerce status|Radnja/' + fx.labels.instock, qa( '.fieldmap__rules thead th', box ).map( ( th ) => th.textContent.trim() ).join( '|' ) + '/' + q( '[data-fieldmap-rule]:not([data-fieldmap-template]) [data-fieldmap-rule-status] option[value="instock"]', box ).textContent );
		q( '[data-fieldmap-rule-add]', box ).click();
		const added = qa( '[data-fieldmap-rule]:not([data-fieldmap-template])', box ).length;
		q( '[data-fieldmap-rule]:not([data-fieldmap-template]):nth-last-child(2) [data-fieldmap-rule-remove]', box ).click();
		check( 'Dodaj pravilo dodaje redak, ukloni ga uklanja', '4/3', added + '/' + qa( '[data-fieldmap-rule]:not([data-fieldmap-template])', box ).length );
		// The source's statistics by the rules on screen: a rule without a status is not sent; on backorder only when there is any.
		q( '[data-fieldmap-rule-add]', box ).click();
		await new Promise( ( r ) => setTimeout( r, 300 ) );
		await settle();
		const askedStock = wiz.stock.at( -1 ) || {};
		const stat = ( kind ) => q( '[data-fieldmap-stat="' + kind + '"]', box );
		check( 'statistika izvora: izvor, ključ, način i pravila sa statusom; ukupno, na zalihi, nema, nepoznato; na narudžbu skriveno; ključ u zaglavlju; analiza vrijednosti zatvorena', 'prices/@stanje/status/3/12,10,1,1/skriveno/stanje/zatvoreno', [ askedStock.id, askedStock.key, JSON.parse( askedStock.stock || '{}' ).mode, ( JSON.parse( askedStock.stock || '{}' ).rules || [] ).length, [ 'records', 'instock', 'outofstock', 'unknown' ].map( ( k ) => stat( k ).hidden ? '-' : q( 'strong', stat( k ) ).textContent ).join( ',' ), stat( 'onbackorder' ).hidden ? 'skriveno' : 'vidljivo', q( '[data-fieldmap-stock-key]', box ).textContent, q( '.fieldmap__detail', box ).open ? 'otvoreno' : 'zatvoreno' ].join( '/' ) );
		q( '[data-fieldmap-rule]:not([data-fieldmap-template]):nth-last-child(2) [data-fieldmap-rule-remove]', box ).click();
	}
	// 8.8.6: offered (used by the pricing rules on tab Ponuda); a saved mapping without it stays as it is.
	check( 'Preporučena prodajna cijena se nudi u svakom retku, spremljeno mapiranje bez nje ostaje', 'da/', ( qa( '[data-fieldmap-as] option[value="msrp"]', map ).length === qa( '[data-fieldmap-as]', map ).length ? 'da' : 'ne' ) + '/' + as( 'prices', '@mpc' ).value );

	// 8.9.4: one search over every key of every source: key, source, field.
	const search = q( '[data-fieldmap-search]', map );
	const liveRows = () => qa( '[data-fieldmap-key], [data-fieldmap-more]:not([data-fieldmap-template])', map );
	search.value = 'brend';
	fire( search, 'input' );
	const visible = qa( '[data-fieldmap-key]:not([hidden])', map ).map( ( row ) => row.cells[ 0 ].firstElementChild.textContent.trim() ).join( ',' );
	search.value = 'cjenik';
	fire( search, 'input' );
	const bySource = qa( '[data-fieldmap-key]:not([hidden])', map ).every( ( row ) => 'prices' === row.dataset.fieldmapOf ) && qa( '[data-fieldmap-key]:not([hidden])', map ).length > 0;
	search.value = '';
	fire( search, 'input' );
	check( 'jedna pretraga: ključ, izvor; bez pretrage svi ključevi svih izvora (i nemapirani)', 'brend/da/' + liveRows().length + '/da', visible + '/' + ( bySource ? 'da' : 'ne' ) + '/' + liveRows().filter( ( row ) => ! row.hidden ).length + '/' + ( liveRows().some( ( row ) => ! q( '[data-fieldmap-as]', row ).value && ! row.hidden ) ? 'da' : 'ne' ) );

	// 8.9.4: required fields, the filters with their counts, Ne uvozi, a required field from its chip, another source in an added row, one key into one field once.
	{
		const live = () => qa( '[data-fieldmap-key], [data-fieldmap-more]:not([data-fieldmap-template])', map );
		// The status: ready, or the missing required fields as buttons.
		const missingNow = () => qa( '[data-fieldmap-needs] [data-fieldmap-need]', map ).map( ( n ) => n.dataset.fieldmapNeed ).join( ',' );
		const ready = () => q( '[data-fieldmap-needs]', map ).classList.contains( 'is-ready' ) && q( '[data-fieldmap-status-title]', map ).textContent === 'Mapiranje je spremno';
		const counts = () => qa( '[data-fieldmap-filter]', map ).map( ( b ) => b.dataset.fieldmapFilter + ':' + q( '[data-fieldmap-filter-count]', b ).textContent ).join( ',' );
		const mappedNow = () => live().filter( ( row ) => q( '[data-fieldmap-as]', row ).value ).length;
		const shown = () => live().filter( ( row ) => ! row.hidden );
		const filterBy = ( mode ) => q( '[data-fieldmap-filter="' + mode + '"]', map ).click();
		const advanced = q( '[data-fieldmap-advanced]', map );
		const keyRows = qa( '[data-fieldmap-key]', map );
		check( 'status „Mapiranje je spremno” s brojem mapiranih ključeva, bez gumba obaveznih polja; filteri s brojem ključeva; bez kante na običnom retku; napredne postavke zatvorene', 'da/' + keyRows.filter( ( row ) => q( '[data-fieldmap-as]', row ).value ).length + ' od ' + keyRows.length + ' ključeva mapirano/0/all:' + live().length + ',mapped:' + mappedNow() + ',unmapped:' + ( live().length - mappedNow() ) + '/0/zatvoreno', ( ready() ? 'da' : 'ne' ) + '/' + q( '[data-fieldmap-status-count]', map ).textContent + '/' + qa( '[data-fieldmap-needs] [data-fieldmap-need]', map ).length + '/' + counts() + '/' + qa( '[data-fieldmap-key] .btn--trash', map ).length + '/' + ( advanced.open ? 'otvoreno' : 'zatvoreno' ) );
		const named = live().find( ( row ) => 'name' === q( '[data-fieldmap-as]', row ).value );
		const nameAs = q( '[data-fieldmap-as]', named );
		nameAs.value = '';
		fire( nameAs, 'change' );
		check( 'Ne uvozi: ključ ostaje u tablici, upozorenje „Nedostaju obavezna polja” s gumbom Naziv, brojevi se mijenjaju', 'vidljiv/is-missing/name/mapped:' + mappedNow(), ( named.hidden ? 'skriven' : 'vidljiv' ) + '/' + ( q( '[data-fieldmap-needs]', map ).classList.contains( 'is-missing' ) ? 'is-missing' : '-' ) + '/' + missingNow() + '/' + counts().split( ',' )[ 1 ] );
		filterBy( 'mapped' );
		const inMapped = named.hidden && shown().every( ( row ) => q( '[data-fieldmap-as]', row ).value );
		filterBy( 'unmapped' );
		const inUnmapped = ! named.hidden && shown().every( ( row ) => ! q( '[data-fieldmap-as]', row ).value );
		const fromFilter = q( '[data-fieldmap-filter-source]', map );
		fromFilter.value = 'prices';
		fire( fromFilter, 'change' );
		const onlyPrices = shown().length > 0 && shown().every( ( row ) => 'prices' === row.dataset.fieldmapOf );
		const searchBox = q( '[data-fieldmap-search]', map );
		searchBox.value = 'zzz-nema';
		fire( searchBox, 'input' );
		const nothing = 0 === shown().length && ! q( '[data-fieldmap-empty]', map ).hidden;
		searchBox.value = '';
		fire( searchBox, 'input' );
		fromFilter.value = '';
		fire( fromFilter, 'change' );
		filterBy( 'all' );
		check( 'filteri zajedno: Mapirani, Nemapirani, izvor, pretraga bez pogodaka (poruka); svi ponovno', 'da/da/da/da/' + live().length, [ inMapped, inUnmapped, onlyPrices, nothing ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) + '/' + shown().length );
		filterBy( 'mapped' );
		q( '[data-fieldmap-need="name"]', map ).click();
		const fresh = qa( '[data-fieldmap-more]:not([data-fieldmap-template])', map ).at( -1 );
		check( 'klik na obavezno polje: novi redak glavnog izvora s tim poljem, vidljiv (filteri ponovno Svi)', 'catalog/name/vidljiv/all', fresh.dataset.fieldmapOf + '/' + q( '[data-fieldmap-as]', fresh ).value + '/' + ( fresh.hidden ? 'skriven' : 'vidljiv' ) + '/' + q( '[data-fieldmap-filter][aria-pressed="true"]', map ).dataset.fieldmapFilter );
		const from = q( '[data-fieldmap-more-source]', fresh );
		from.value = 'prices';
		fire( from, 'change' );
		const moved = qa( '[data-fieldmap-more]:not([data-fieldmap-template])', map ).at( -1 );
		check( 'drugi izvor u retku: redak tog izvora na istom mjestu, ključevi tog izvora, polje ostaje', 'prices/da/name/1', moved.dataset.fieldmapOf + '/' + ( [ ...q( '[data-fieldmap-more-key]', moved ).options ].some( ( o ) => '@stanje' === o.dataset.fieldmapPath ) ? 'da' : 'ne' ) + '/' + q( '[data-fieldmap-as]', moved ).value + '/' + qa( '[data-fieldmap-more]:not([data-fieldmap-template])', map ).length );
		q( '[data-fieldmap-more-remove]', moved ).click();
		nameAs.value = 'name';
		fire( nameAs, 'change' );
		check( 'vraćeno: Naziv na svom ključu, mapiranje ponovno spremno', 'da', ready() && ! missingNow() ? 'da' : 'ne' );

		// A source only for the categories' hierarchy or names (Field_Map::reference(): the server marks it): out of the table, the counts and Svi izvori until its toggle asks.
		{
			const prices = q( '[data-fieldmap-source="prices"]', map );
			const toggle = map.ownerDocument.createElement( 'input' );
			const priceRows = live().filter( ( row ) => 'prices' === row.dataset.fieldmapOf );
			const option = q( '[data-fieldmap-filter-source] option[value="prices"]', map );
			const allBefore = live().length;
			toggle.type = 'checkbox';
			toggle.setAttribute( 'data-fieldmap-reference-show', '' );
			prices.setAttribute( 'data-fieldmap-reference', '' );
			q( '.fieldmap__source-body', prices ).append( toggle );
			fire( toggle, 'change' );
			const out = priceRows.every( ( row ) => row.hidden ) && option.hidden && counts().startsWith( 'all:' + ( allBefore - priceRows.length ) + ',' ) && q( '[data-fieldmap-status-count]', map ).textContent.endsWith( ' od ' + qa( '[data-fieldmap-key]', map ).filter( ( row ) => 'prices' !== row.dataset.fieldmapOf ).length + ' ključeva mapirano' );
			const sentStill = !! q( '[data-fieldmap-as]', priceRows[ 0 ] );
			toggle.checked = true;
			fire( toggle, 'change' );
			const back = priceRows.every( ( row ) => ! row.hidden ) && ! option.hidden && counts().startsWith( 'all:' + allBefore + ',' );
			toggle.remove();
			prices.removeAttribute( 'data-fieldmap-reference' );
			fire( q( '[data-fieldmap-filter-source]', map ), 'change' );
			check( 'referentni izvor kategorija: ključevi izvan tablice, brojača i filtra izvora; prekidač ih namjerno prikazuje', 'da/da/da', [ out, sentStill, back ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) );
		}

		// The same key into more fields (e.g. a brand into Brand and an attribute), never twice into the same one.
		const multi = JSON.parse( q( '[data-fieldmap-data]', map ).textContent ).multi.find( ( c ) => q( '[data-fieldmap-as] option[value="' + c + '"]', tr( 'catalog', 'brend' ) ) );
		const withKey = ( row, path ) => {
			const k = q( '[data-fieldmap-more-key]', row );
			k.value = [ ...k.options ].find( ( o ) => path === o.dataset.fieldmapPath ).value;
			fire( k, 'change' );
		};
		q( '[data-fieldmap-more-add]', map ).click();
		const first = qa( '[data-fieldmap-more]:not([data-fieldmap-template])', map ).at( -1 );
		withKey( first, 'brend' );
		q( '[data-fieldmap-as]', first ).value = multi;
		fire( q( '[data-fieldmap-as]', first ), 'change' );
		q( '[data-fieldmap-more-add]', map ).click();
		const second = qa( '[data-fieldmap-more]:not([data-fieldmap-template])', map ).at( -1 );
		withKey( second, 'brend' );
		const blocked = q( '[data-fieldmap-as] option[value="' + multi + '"]', second ).disabled;
		withKey( second, 'naziv' );
		const freeOther = ! q( '[data-fieldmap-as] option[value="' + multi + '"]', second ).disabled;
		check( 'isti ključ u još jedno polje (' + multi + '): dopušteno; drugi put u isto polje onemogućeno, drugi ključ smije', 'brand/' + multi + '/da/da', q( '[data-fieldmap-as]', tr( 'catalog', 'brend' ) ).value + '/' + q( '[data-fieldmap-as]', first ).value + '/' + ( blocked ? 'da' : 'ne' ) + '/' + ( freeOther ? 'da' : 'ne' ) );
		q( '[data-fieldmap-more-remove]', second ).click();
		q( '[data-fieldmap-more-remove]', first ).click();

		// An identifier still to choose: Nastavi says so and Napredne postavke open at that source.
		const pickJoin = q( '[data-fieldmap-join-select]', section( 'prices' ) );
		const had = pickJoin.value;
		const callsBefore = wiz.calls.length;
		pickJoin.value = '';
		fire( pickJoin, 'change' );
		q( '[data-step="mapping"] [data-wizard="next"]' ).click();
		await settle();
		check( 'nedostaje identifikator: bez slanja, napredne postavke i izvor Cjenik otvoreni', '0/otvoreno/otvoreno', ( wiz.calls.length - callsBefore ) + '/' + ( advanced.open ? 'otvoreno' : 'zatvoreno' ) + '/' + ( q( '[data-fieldmap-source="prices"]', map ).open ? 'otvoreno' : 'zatvoreno' ) );
		pickJoin.value = had;
		fire( pickJoin, 'change' );
		advanced.open = false;
		q( '[data-fieldmap-source="prices"]', map ).open = false;
	}

	// A target the licence does not include (data-fieldmap-locked, as the server renders it) stays disabled after any sync.
	const lockedOpt = q( '[data-fieldmap-as] option[value="brand"]', tr( 'catalog', 'model' ) );
	lockedOpt.setAttribute( 'data-fieldmap-locked', '' );
	pick( 'catalog', 'boja', 'attribute' );
	check( 'licenca: zaključana opcija ostaje onemogućena nakon promjene', 'da', lockedOpt.disabled ? 'da' : 'ne' );
	lockedOpt.removeAttribute( 'data-fieldmap-locked' );
	pick( 'catalog', 'boja', '' );

	// Nastavi without changes: the samples are read again with read(), the categories.
	q( '[data-step="mapping"] [data-wizard="next"]' ).click();
	await settle();
	sent.unchanged = wiz.calls.at( -1 ).mapping;
	check( 'Nastavi bez izmjena: read() i korak Kategorije i marže', 'preview/categories', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + active() );
	q( '[data-step="categories"] [data-wizard="back"]' ).click();

	// Validation: one red sentence of what is missing, no request.
	let before = wiz.calls.length;
	pick( 'catalog', 'naziv', '' );
	pick( 'prices', '@cijena', '' );
	q( '[data-step="mapping"] [data-wizard="next"]' ).click();
	await settle();
	check( 'bez naziva i nabavne cijene: jedna rečenica, bez zahtjeva', 'Za nastavak odaberi još: naziv proizvoda, nabavnu cijenu./0/mapping', error() + '/' + ( wiz.calls.length - before ) + '/' + active() );
	pick( 'catalog', 'naziv', 'name' );
	pick( 'prices', '@cijena', 'cost' );


	// A new main sku looks for the identifier again: none for "opis" (asked, with why), @sifra back for "sifra".
	pick( 'catalog', 'sifra', '' );
	pick( 'catalog', 'opis', 'sku' );
	await settle();
	check( 'nova šifra glavnog izvora: novo traženje, bez poklapanja prazan identifikator i pitanje', 'join/-/pitanje', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + joinState() );
	before = wiz.calls.length;
	q( '[data-step="mapping"] [data-wizard="next"]' ).click();
	await settle();
	check( 'Nastavi je blokiran dok nema identifikatora', 'Za nastavak odaberi još: identifikator proizvoda izvora ' + q( '[data-fieldmap-source="prices"] h3' ).textContent.trim() + './0', error() + '/' + ( wiz.calls.length - before ) );
	pick( 'catalog', 'opis', '' );
	pick( 'catalog', 'sifra', 'sku' );
	await settle();
	check( 'šifra natrag na sifra: identifikator sifra, bez pitanja', 'sifra/bez pitanja', joinState() );
	const joinSelect = q( '[data-fieldmap-join-select]', join() );
	const joinValue = joinSelect.value;
	joinSelect.value = [ ...joinSelect.options ].find( ( o ) => 'kolicina' === o.textContent ).value;
	fire( joinSelect, 'change' );
	check( 'identifikator se bira izravno u izborniku (kolicina), bez dodatnog gumba', 'kolicina/bez pitanja/0', joinState() + '/' + qa( '[data-fieldmap-join-change]', map ).length );
	joinSelect.value = joinValue;
	fire( joinSelect, 'change' );

	// Changes for the server: description, Težina and two attributes, Zaliha on the quantity.
	pick( 'catalog', 'opis', 'description' );
	pick( 'catalog', 'masa', 'weight' );
	pick( 'catalog', 'boja', 'attribute' );
	pick( 'catalog', 'model', 'attribute' );
	pick( 'prices', '@stanje', '' );
	pick( 'prices', '@kolicina', 'stock' );
	const stockMode = q( '[data-fieldmap-stock-mode]', section( 'prices' ) );
	const stockRules = () => qa( '[data-fieldmap-rule]:not([data-fieldmap-template])', section( 'prices' ) );
	check( 'zaliha na drugom ključu: pravila kreću iznova (status iz vrijednosti ključa, bez statusa za brojeve; najčešća prva)', 'status/4/=1:', stockMode.value + '/' + stockRules().length + '/' + q( '[data-fieldmap-rule-op]', stockRules()[ 0 ] ).value + q( '[data-fieldmap-rule-value]', stockRules()[ 0 ] ).value + ':' + q( '[data-fieldmap-rule-status]', stockRules()[ 0 ] ).value );
	stockMode.value = 'quantity';
	stockMode.dispatchEvent( new w.Event( 'change', { bubbles: true } ) );
	check( 'brojčana količina: bez pravila, prikazane vrijednosti koje nisu količina', '0/Sve vrijednosti su količine (0 ili više).', stockRules().length + '/' + qa( '[data-fieldmap-values]:not([hidden]) [data-fieldmap-stock-for]:not([hidden])', section( 'prices' ) ).map( ( p ) => p.textContent.trim() ).join( '|' ) );

	// The plugin's dropdown over each select: groups, taken options disabled, picked by click or keys.
	const box = as( 'catalog', 'opis' ).closest( '[data-cbc-select]' );
	const key = ( node, name ) => node.dispatchEvent( new w.KeyboardEvent( 'keydown', { key: name, bubbles: true } ) );
	pick( 'catalog', 'opis', '' );
	q( '.dropdown__trigger', box ).click();
	const menu = [ box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren', qa( '.dropdown__group', box )[ 0 ].textContent, q( '[role="option"][data-value="name"]', box ).getAttribute( 'aria-disabled' ), q( '.search input', box ) ? 'traži' : '-' ].join( '/' );
	q( 'body' ).click();
	check( 'dropdown: skupine (WooCommerce), zauzeto onemogućeno, pretraga, zatvara se klikom izvan', 'otvoren/' + fx.labels.inventory + '/true/traži/zatvoren', menu + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	q( '.dropdown__trigger', box ).click();
	q( '[role="option"][data-value="name"]', box ).click();
	const blocked = as( 'catalog', 'opis' ).value;
	q( '[role="option"][data-value="description"]', box ).click();
	check( 'dropdown: klik na zauzeto ne mijenja, klik na slobodno bira i mijenja oznaku', '/description/' + fx.labels.description + '/zatvoren', blocked + '/' + as( 'catalog', 'opis' ).value + '/' + q( '.dropdown__trigger span', box ).textContent + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	key( q( '.dropdown__trigger', box ), 'ArrowDown' );
	key( q( '.search input', box ), 'Home' );
	key( q( '.search input', box ), 'Enter' );
	check( 'dropdown tipkovnicom: strelica otvara, Home pa Enter bira prvu (Ne uvozi)', '/zatvoren', as( 'catalog', 'opis' ).value + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	pick( 'catalog', 'opis', 'description' );
	const searchBox = q( '.search input', box );
	q( '.dropdown__trigger', box ).click();
	// Without diacritics: the start of WooCommerce's name of the weight.
	searchBox.value = fx.labels.weight.toLowerCase().normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).slice( 0, 5 );
	fire( searchBox, 'input' );
	check( 'dropdown pretraga bez dijakritika: Težina, skupina bez pogodaka skrivena', 'weight/1', qa( '[role="option"]:not([hidden])', box ).map( ( li ) => li.dataset.value ).join( ',' ) + '/' + qa( '.dropdown__group:not([hidden])', box ).length );
	key( searchBox, 'Escape' );


	// "Dodaj još jedno polje": a row at the end of the source's table, any key (also a mapped one), its example, one more field.
	const rowsBefore = qa( 'tbody tr', section( 'catalog' ) ).filter( ( row ) => ! row.hidden ).length;
	q( '[data-fieldmap-more-add]', map ).click();
	q( '[data-fieldmap-more-add]', map ).click();
	const added = qa( '[data-fieldmap-more]:not([data-fieldmap-template])', section( 'catalog' ) );
	const moreKey = q( '[data-fieldmap-more-key]', added[ 0 ] );
	moreKey.value = [ ...moreKey.options ].find( ( o ) => 'naziv' === o.dataset.fieldmapPath ).value;
	fire( moreKey, 'change' );
	const moreAs = q( '[data-fieldmap-as]', added[ 0 ] );
	const takenName = q( 'option[value="name"]', moreAs ).disabled;
	moreAs.value = 'short_description';
	fire( moreAs, 'change' );
	check( 'Dodaj još jedno polje: redak na kraju tablice, ključ nikad onemogućen, primjer ključa, Naziv zauzet', ( rowsBefore + 2 ) + '/da/0/CBC test JS 1/da', qa( 'tbody tr', section( 'catalog' ) ).filter( ( row ) => ! row.hidden ).length + '/' + ( q( '[data-fieldmap-more][data-fieldmap-template]', section( 'catalog' ) ).previousElementSibling === added[ 1 ] ? 'da' : 'ne' ) + '/' + qa( 'option:disabled', moreKey ).length + '/' + q( '[data-fieldmap-more-example]', added[ 0 ] ).textContent.trim() + '/' + ( takenName ? 'da' : 'ne' ) );
	q( '[data-fieldmap-more-remove]', added[ 1 ] ).click();
	check( 'uklanjanje dodanog retka', '1', qa( '[data-fieldmap-more]:not([data-fieldmap-template])', section( 'catalog' ) ).length );

	// 8.8.3: a mapping's rules (Record_Rules) in the mapping's settings (the dialog the gear opens): read() and the preview send them.
	{
		const brand = tr( 'catalog', 'brend' );
		const gear = q( '[data-fieldmap-gear]', brand );
		const dialog = q( '[data-fieldmap-dialog]', map );
		const inDialog = () => q( '[data-fieldmap-dialog-slot] [data-fieldmap-panel]', map );
		gear.click();
		const panel = inDialog();
		check( 'zupčanik otvara modal: ključ → polje, primjer, standardni uvoz; napredna obrada zatvorena; bez praznih tablica; polja predložaka onemogućena; N skriven', 'otvoren/brend → ' + q( '[data-fieldmap-as]', brand ).selectedOptions[ 0 ].textContent + '/Acme/Koristi izvornu vrijednost/zatvoreno/0/0/skriven', ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + q( '[data-fieldmap-dialog-what]', map ).textContent + '/' + q( '[data-fieldmap-dialog-example]', map ).textContent + '/' + q( '[data-fieldmap-dialog-title]', map ).textContent + '/' + ( q( '[data-fieldmap-dialog-more]', map ).open ? 'otvoreno' : 'zatvoreno' ) + '/' + qa( 'table', panel ).filter( ( t ) => ! t.hidden ).length + '/' + qa( '[data-fieldmap-template] select:not(:disabled)', panel ).length + '/' + ( q( '[data-rules-n-box]', panel ).hidden ? 'skriven' : 'vidljiv' ) );
		q( '[data-rules-add="when"]', panel ).click();
		const cond = qa( '[data-rules-when]:not([data-fieldmap-template])', panel )[ 0 ];
		q( '[data-rules-key]', cond ).value = 'grupa';
		q( '[data-rules-op]', cond ).value = 'empty';
		fire( q( '[data-rules-op]', cond ), 'change' );
		const emptyHides = q( '[data-rules-value]', cond ).hidden && q( '[data-rules-value]', cond ).disabled;
		q( '[data-rules-op]', cond ).value = 'starts';
		fire( q( '[data-rules-op]', cond ), 'change' );
		q( '[data-rules-value]', cond ).value = 'Rač';
		fire( q( '[data-rules-value]', cond ), 'input' );
		const groupFirst = q( '[data-rules-mode] option[value="group_first"]', panel ).disabled;
		q( '[data-rules-mode]', panel ).value = 'first';
		fire( q( '[data-rules-mode]', panel ), 'change' );
		q( '[data-rules-preview]', panel ).click();
		await settle();
		const refused = q( '[data-rules-result] .alert--error', panel )?.textContent.trim() || '-';
		q( '[data-rules-add="sort"]', panel ).click();
		const sort = qa( '[data-rules-sort]:not([data-fieldmap-template])', panel )[ 0 ];
		q( '[data-rules-key]', sort ).value = 'naziv';
		q( '[data-rules-type]', sort ).value = 'product';
		fire( q( '[data-rules-type]', sort ), 'change' );
		const times = ! q( '[data-rules-times]', sort ).disabled;
		q( '[data-rules-type]', sort ).value = 'text';
		fire( q( '[data-rules-type]', sort ), 'change' );
		check( 'pravila: „prazno” skriva vrijednost; „prvi iz svake grupe” tek uz grupiranje; prvi bez sortiranja odbijen na polju; umnožak traži drugi ključ', 'da/da/Odabir prvog, posljednjeg ili prvih N zapisa treba barem jedan kriterij sortiranja./da/da', ( emptyHides ? 'da' : 'ne' ) + '/' + ( groupFirst ? 'da' : 'ne' ) + '/' + refused + '/' + ( times ? 'da' : 'ne' ) + '/' + ( q( '[data-rules-times]', sort ).disabled ? 'da' : 'ne' ) );
		const before = wiz.calls.length;
		q( '[data-rules-preview]', panel ).click();
		await settle();
		const asked = wiz.calls.slice( before ).find( ( c ) => 'cbc_wizard_rules' === c.action );
		const askedRules = JSON.parse( asked?.rules || '{}' );
		check( 'Pregledaj rezultat: šalje izvor, polje, ključ i pravila; prikazuje primjer i vrijednosti', 'catalog/brand/brend/starts:Rač/first/naziv:text:desc/Acme', [ asked?.id, asked?.target, asked?.key, ( askedRules.filter?.when?.[ 0 ]?.op || '-' ) + ':' + ( askedRules.filter?.when?.[ 0 ]?.value || '-' ), askedRules.select?.mode, ( askedRules.sort?.[ 0 ]?.key || '-' ) + ':' + ( askedRules.sort?.[ 0 ]?.type || '-' ) + ':' + ( askedRules.sort?.[ 0 ]?.dir || '-' ), qa( '[data-rules-result] .fieldmap__values li', panel ).map( ( li ) => li.textContent ).join( ',' ) ].join( '/' ) );
		const summary = () => qa( '[data-fieldmap-dialog-lines] li', map ).map( ( li ) => li.textContent );
		check( 'sažetak u modalu prati pravila: napredna obrada, uvjet, sortiranje, odabir', 'Napredna obrada zapisa/da/da/da', q( '[data-fieldmap-dialog-title]', map ).textContent + '/' + ( summary().some( ( l ) => l.startsWith( 'Koriste se zapisi u kojima je' ) && l.includes( 'Rač' ) ) ? 'da' : 'ne' ) + '/' + ( summary().some( ( l ) => l.startsWith( 'Sortiranje:' ) ) ? 'da' : 'ne' ) + '/' + ( summary().some( ( l ) => l.startsWith( 'Odabir:' ) ) ? 'da' : 'ne' ) );
		q( '[data-fieldmap-dialog-apply]', map ).click();
		const kept = JSON.parse( brand.dataset.fieldmapRecords || '{}' );
		check( 'Primijeni postavke: modal zatvoren, pravila u retku (nespremljeno stanje), zupčanik aktivan', 'zatvoren/da/first', ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + ( gear.classList.contains( 'is-active' ) ? 'da' : 'ne' ) + '/' + ( kept.select?.mode || '-' ) );
		gear.click();
		q( '[data-rules-add="when"]', inDialog() ).click();
		q( '[data-rules-mode]', inDialog() ).value = 'last';
		fire( q( '[data-rules-mode]', inDialog() ), 'change' );
		q( '[data-fieldmap-dialog-cancel]', map ).click();
		check( 'Odustani: modal zatvoren, pravila retka nepromijenjena', 'zatvoren/' + JSON.stringify( kept ), ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + ( brand.dataset.fieldmapRecords || '' ) );
		gear.click();
		check( 'ponovno otvaranje: uvjet i kriterij vraćeni', 'grupa:starts:Rač/naziv', qa( '[data-rules-when]:not([data-fieldmap-template])', inDialog() ).map( ( row ) => q( '[data-rules-key]', row ).value + ':' + q( '[data-rules-op]', row ).value + ':' + q( '[data-rules-value]', row ).value ).join( ',' ) + '/' + qa( '[data-rules-sort]:not([data-fieldmap-template])', inDialog() ).map( ( row ) => q( '[data-rules-key]', row ).value ).join( ',' ) );
		q( '[data-fieldmap-dialog-cancel]', map ).click();

		// Zamjenske vrijednosti: closed, the row's own key first; a candidate added, moved before it, kept by Primijeni.
		gear.click();
		const chainBox = q( '[data-chain-box]', map );
		const items = () => qa( '[data-chain-item]', chainBox );
		const startShown = ( chainBox.hidden ? 'skriveno' : 'vidljivo' ) + '/' + ( chainBox.open ? 'otvoreno' : 'zatvoreno' ) + '/' + items().length + ':' + ( items()[ 0 ]?.classList.contains( 'is-self' ) ? 'self' : '-' );
		q( '[data-chain-add]', chainBox ).click();
		const added = items()[ 1 ];
		q( '[data-chain-key]', added ).value = 'naziv';
		fire( q( '[data-chain-key]', added ), 'change' );
		q( '[data-chain-up]', added ).click();
		check( 'zamjenske vrijednosti: zatvoreno uz vlastiti ključ; dodani kandidat (izvor i ključ) pomaknut ispred; sažetak', 'vidljivo/zatvoreno/1:self/catalog:naziv,self/da', startShown + '/' + items().map( ( li ) => ( li.classList.contains( 'is-self' ) ? 'self' : q( '[data-chain-source]', li ).value + ':' + q( '[data-chain-key]', li ).value ) ).join( ',' ) + '/' + ( summary().some( ( l ) => l.startsWith( 'Zamjenske vrijednosti: 1' ) ) ? 'da' : 'ne' ) );
		const askedAt = wiz.calls.length;
		q( '[data-chain-preview]', chainBox ).click();
		await settle();
		const chainAsk = wiz.calls.slice( askedAt ).find( ( c ) => 'cbc_wizard_chain' === c.action );
		check( 'Pregledaj rezultat: šalje lanac redom (vlastiti ključ s obradom); prikazuje koja vrijednost se koristi', 'catalog/brand/naziv,brend:self/Koristi se', [ chainAsk?.id, chainAsk?.target, JSON.parse( chainAsk?.chain || '[]' ).map( ( c ) => ( c.self ? c.path + ':self' : c.path ) ).join( ',' ), q( '[data-chain-result] .is-won .fieldmap__chain-won', chainBox )?.textContent || '-' ].join( '/' ) );
		// The candidate's own gear: the same dialog for its key (processing, rules), back to the row.
		const prefix = () => qa( '[data-value-before]', map ).find( ( f ) => ! f.disabled );
		q( '[data-chain-gear]', items()[ 0 ] ).click();
		check( 'zupčanik zamjenskog ključa: isti modal za njegov ključ, bez vlastitog lanca', 'otvoren/da/skriveno/da', ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + ( q( '[data-fieldmap-dialog-what]', map ).textContent.startsWith( 'Zamjenska vrijednost: ključ naziv' ) ? 'da' : 'ne' ) + '/' + ( chainBox.hidden ? 'skriveno' : 'vidljivo' ) + '/' + ( prefix() ? 'da' : 'ne' ) );
		prefix().value = 'Z: ';
		fire( prefix(), 'input' );
		q( '[data-rules-add="sort"]', inDialog() ).click();
		q( '[data-rules-key]', qa( '[data-rules-sort]:not([data-fieldmap-template])', inDialog() )[ 0 ] ).value = 'naziv';
		q( '[data-rules-mode]', inDialog() ).value = 'last';
		fire( q( '[data-rules-mode]', inDialog() ), 'change' );
		q( '[data-fieldmap-dialog-apply]', map ).click();
		check( 'Primijeni na zamjensku vrijednost: natrag u modal retka, lanac otvoren, zupčanik kandidata aktivan, redak još nepromijenjen', 'otvoren/brend/vidljivo/da/' + JSON.stringify( kept ), ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + q( '[data-fieldmap-dialog-what]', map ).textContent.split( ' ' )[ 0 ] + '/' + ( chainBox.hidden ? 'skriveno' : 'vidljivo' ) + '/' + ( q( '[data-chain-gear]', items()[ 0 ] ).classList.contains( 'is-active' ) ? 'da' : 'ne' ) + '/' + ( brand.dataset.fieldmapRecords || '' ) );
		q( '[data-chain-gear]', items()[ 0 ] ).click();
		const reopened = prefix().value + '/' + q( '[data-rules-mode]', inDialog() ).value;
		prefix().value = 'drugo';
		fire( prefix(), 'input' );
		q( '[data-fieldmap-dialog-cancel]', map ).click();
		check( 'ponovno otvaranje kandidata vraća njegove postavke; Odustani ih ne mijenja i vraća u modal retka', 'Z: /last/otvoren/vidljivo', reopened + '/' + ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + ( chainBox.hidden ? 'skriveno' : 'vidljivo' ) );
		const candAt = wiz.calls.length;
		q( '[data-chain-preview]', chainBox ).click();
		await settle();
		const candAsk = JSON.parse( wiz.calls.slice( candAt ).find( ( c ) => 'cbc_wizard_chain' === c.action )?.chain || '[]' );
		check( 'Pregledaj rezultat: kandidat šalje vlastitu obradu i pravila, vlastiti ključ svoja', 'Z: /last/da', ( candAsk[ 0 ]?.value?.before || '-' ) + '/' + ( candAsk[ 0 ]?.records?.select?.mode || '-' ) + '/' + ( candAsk[ 1 ]?.self && candAsk[ 1 ]?.records ? 'da' : 'ne' ) );
		q( '[data-fieldmap-dialog-apply]', map ).click();
		const rowChain = JSON.parse( brand.dataset.fieldmapChain || '[]' );
		check( 'Primijeni postavke: lanac u retku s postavkama kandidata, zupčanik aktivan', 'catalog:naziv/Z: /last/self/da', rowChain[ 0 ]?.source + ':' + rowChain[ 0 ]?.path + '/' + ( rowChain[ 0 ]?.value?.before || '-' ) + '/' + ( rowChain[ 0 ]?.records?.select?.mode || '-' ) + '/' + ( rowChain[ 1 ]?.self ? 'self' : '-' ) + '/' + ( gear.classList.contains( 'is-active' ) ? 'da' : 'ne' ) );
		gear.click();
		q( '[data-chain-add]', chainBox ).click();
		q( '[data-fieldmap-dialog-apply]', map ).click();
		check( 'kandidat bez ključa: Primijeni odbijen uz poruku, modal otvoren', 'otvoren/Zamjenska vrijednost treba ključ.', ( dialog.open ? 'otvoren' : 'zatvoren' ) + '/' + ( q( '[data-chain-result]', chainBox ).textContent.trim() ) );
		q( '[data-chain-remove]', items().at( -1 ) ).click();
		q( '[data-chain-remove]', items()[ 0 ] ).click();
		q( '[data-fieldmap-dialog-apply]', map ).click();
		check( 'svi kandidati uklonjeni: redak bez lanca', '-', brand.dataset.fieldmapChain || '-' );
	}


	q( '[data-step="mapping"] [data-wizard="next"]' ).click();
	await settle();
	sent.changed = wiz.calls.at( -1 ).mapping;
	const read = JSON.parse( sent.changed || '{}' );
	check( 'poslano ključ, izbor, prazna obrada vrijednosti i lanac samo s vlastitim ključem po retku (bez postavki; cijena nema zamjenske vrijednosti)', 'key,as,value,chain:{}/key,as,value:{}', [ read.catalog.keys[ tr( 'catalog', 'masa' ).dataset.fieldmapKey ], read.prices.keys[ tr( 'prices', '@cijena' ).dataset.fieldmapKey ] ].map( ( row ) => Object.keys( row ).join( ',' ) + ':' + JSON.stringify( row.value ) ).join( '/' ) );
	check( 'poslan dodani redak: ključ po indeksu i putanji, novo polje', 'naziv/short_description', ( read.catalog.more[ 0 ]?.key || '-' ) + '/' + ( read.catalog.more[ 0 ]?.as || '-' ) );
	check( 'Nastavi: Kategorije i marže sa stablom kategorija (korijen Računala)', 'preview/categories/Računala', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + active() + '/' + qa( '[data-cattree] tr[data-key]' ).map( ( row ) => ( row.textContent.includes( 'Računala' ) ? 'Računala' : row.textContent.trim() ) ).join( ',' ) );

	// Display names (a tree source's translation) on a copy of the tree: the display name first, the path's own name under it only where they differ.
	{
		const copy = wiz.d.body.appendChild( q( '[data-step="categories"] [data-cattree]' ).cloneNode( true ) );
		const shown = wiz.w.cbcCategoryTree( copy, { margin: () => '', unmapped: () => 'mirror' } );
		shown.load( [
			{ key: 'a', path: [ 'Computers' ], label: [ 'Računala' ], count: 2, available: -1, term: '', margin: '', off: false },
			{ key: 'b', path: [ 'Computers', 'Tablets' ], label: [ 'Računala', 'Tablets ' ], count: 2, available: -1, term: '', margin: '', off: false },
		] );
		const names = ( key ) => q( 'tr[data-key="' + key + '"] .cattree__names', copy );
		q( 'tr[data-key="a"] [data-cattree-toggle]', copy )?.click();
		check( 'prikazni naziv gore, izvorni ispod; isti naziv samo jednom', 'Računala|Computers/-', ( names( 'a' ) ? names( 'a' ).firstChild.textContent + '|' + ( q( '.cattree__source', names( 'a' ) )?.textContent || '-' ) : 'nema' ) + '/' + ( names( 'b' ) ? ( q( '.cattree__source', names( 'b' ) )?.textContent || '-' ) : 'nema' ) );
		copy.remove();
	}

	// "Postavke kategorija": the modal (the tab's too), its source and levels; Odustani changes nothing, Primijeni reads the samples again.
	check( 'Postavke kategorija (server): jedna razina daje kategorije iz lokalnih datoteka; nepostojeći ključ odbijen', 'da/da/da', ( Object.keys( fx.catset.categories || {} ).length ? 'da' : 'ne' ) + '/' + ( Object.values( fx.catset.categories || {} ).every( ( c ) => 1 === c.path.length ) ? 'da' : 'ne' ) + '/' + ( fx.catbad.includes( 'Kategorije' ) ? 'da' : 'ne' ) );
	const catDialog = q( '[data-wizard-catset] [data-catset]' );
	const srcSelect = q( '[data-catset-source]', catDialog );
	const levelValues = () => qa( '[data-catset-level]', catDialog ).map( ( l ) => l.value ).join( ',' );
	const treeKeys = () => qa( '[data-step="categories"] [data-cattree] tr[data-key]' ).map( ( tr ) => tr.dataset.key ).join( ',' );
	const catError = () => q( '[data-catset-error]', catDialog ).textContent;
	const pickSource = ( id ) => {
		srcSelect.value = id;
		fire( srcSelect, 'change' );
	};
	check( 'Postavke na kartici Izvor kategorija: gumb, ne poveznica na Mapiranje; bez starog bloka', 'button/0/0', q( '[data-category-setup] [data-catset-open]' ).tagName.toLowerCase() + '/' + qa( '[data-category-setup] a' ).length + '/' + qa( '[data-wizard-catsource], [data-wizard-catrefs]' ).length );
	q( '[data-catset-open]' ).click();
	check( 'modal otvoren: izvori u izborniku plugina, odabran katalog s razinama prema mapiranju, korak ostaje', 'otvoren/catalog,prices/da/catalog/grupa,podgrupa/categories', [ catDialog.open ? 'otvoren' : 'zatvoren', [ ...srcSelect.options ].map( ( o ) => o.value ).join( ',' ), srcSelect.closest( '[data-cbc-select]' ) ? 'da' : 'ne', srcSelect.value, levelValues(), active() ].join( '/' ) );

	// Another source without a level: refused with a sentence, nothing sent.
	const keysBefore = treeKeys();
	pickSource( 'prices' );
	check( 'drugi izvor: jedna prazna razina i napomena da sada ne daje kategorije', '/vidljiva', levelValues() + '/' + ( q( '[data-catset-rule]', catDialog ).hidden ? 'skrivena' : 'vidljiva' ) );
	before = wiz.calls.length;
	q( '[data-catset-apply]', catDialog ).click();
	await settle();
	check( 'Primijeni bez ključa: poruka u modalu, bez zahtjeva, modal ostaje otvoren', 'da/0/otvoren', ( catError().includes( 'barem jedan ključ' ) ? 'da' : 'ne' ) + '/' + ( wiz.calls.length - before ) + '/' + ( catDialog.open ? 'otvoren' : 'zatvoren' ) );

	// Odustani: nothing sent, nothing changed; the next open starts from the configuration again.
	q( '[data-catset-cancel]', catDialog ).click();
	q( '[data-catset-open]' ).click();
	check( 'Odustani: zatvoreno, ponovno otvaranje vraća katalog i njegove razine', 'catalog/grupa,podgrupa/' + keysBefore, srcSelect.value + '/' + levelValues() + '/' + treeKeys() );

	// Pregledaj: the hierarchy from the local files (cbc_wizard_categories), nothing applied.
	q( '[data-catset-level-add]', catDialog ).click();
	const third = qa( '[data-catset-level]', catDialog );
	q( '[data-catset-level-remove]', third[ 2 ].closest( '.catset__level' ) ).click();
	q( '[data-catset-level-remove]', qa( '[data-catset-level]', catDialog )[ 1 ].closest( '.catset__level' ) ).click();
	before = wiz.calls.length;
	q( '[data-catset-preview-run]', catDialog ).click();
	await settle();
	const previewed = JSON.parse( wiz.calls.at( -1 ).categories || '{}' );
	check( 'Pregledaj: razina dodana i uklonjene dvije, šalje samo katalog s jednom razinom i mapiranje; prikazuje hijerarhiju', '3/1/categories/grupa/da/da/' + keysBefore, third.length + '/' + ( wiz.calls.length - before ) + '/' + wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + ( previewed.catalog?.category?.levels || [] ).join( ',' ) + '/' + ( wiz.calls.at( -1 ).mapping ? 'da' : 'ne' ) + '/' + ( qa( '[data-catset-paths] li', catDialog ).length ? 'da' : 'ne' ) + '/' + treeKeys() );

	// The server refuses: the reason in the modal, the tree and its choices as they were.
	const firstRow = qa( '[data-step="categories"] [data-cattree] tr[data-key]' )[ 0 ];
	q( '[data-cattree-margin]', firstRow ).value = '12';
	fire( q( '[data-cattree-margin]', firstRow ), 'input' );
	failPreview = true;
	q( '[data-catset-apply]', catDialog ).click();
	await settle();
	failPreview = false;
	check( 'odbijeno: poruka u modalu, otvoren, stablo i marža ostaju, bez potvrde brisanja odabira', 'da/otvoren/' + keysBefore + '/12/0', ( catError() ? 'da' : 'ne' ) + '/' + ( catDialog.open ? 'otvoren' : 'zatvoren' ) + '/' + treeKeys() + '/' + q( '[data-cattree-margin]', qa( '[data-step="categories"] [data-cattree] tr[data-key]' )[ 0 ] ).value + '/' + confirms.length );

	// Applied: the samples read again with the correction; the margin of a category that is still there stays.
	q( '[data-catset-split]', catDialog ).value = ' / ';
	before = wiz.calls.length;
	q( '[data-catset-apply]', catDialog ).click();
	await settle();
	const applied = JSON.parse( wiz.calls.at( -1 ).mapping || '{}' );
	check( 'Primijeni postavke: zatvoreno, uzorci ponovno pročitani s ispravkom, cjenik bez promjene', 'zatvoren/preview/grupa/ / /-', ( catDialog.open ? 'otvoren' : 'zatvoren' ) + '/' + wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + ( applied.catalog?.category?.levels || [] ).join( ',' ) + '/' + ( applied.catalog?.category?.split ?? '-' ) + '/' + ( applied.prices?.category ? 'poslan' : '-' ) );
	check( 'marža kategorije koja je i dalje u stablu ostaje', '12', q( '[data-cattree-margin]', qa( '[data-step="categories"] [data-cattree] tr[data-key]' )[ 0 ] ).value );
	q( '[data-cattree-margin]', qa( '[data-step="categories"] [data-cattree] tr[data-key]' )[ 0 ] ).value = '';
	fire( q( '[data-cattree-margin]', qa( '[data-step="categories"] [data-cattree] tr[data-key]' )[ 0 ] ), 'input' );

	q( '[data-wizard-margin]' ).value = '';
	q( '[data-step="categories"] [data-wizard="next"]' ).click();
	await settle();
	check( 'Kategorije i marže bez marže: ostaje uz poruku', 'categories/da', active() + '/' + ( error() ? 'da' : 'ne' ) );
	q( '[data-wizard-margin]' ).value = '20';
	fire( q( '[data-wizard-margin]' ), 'input' );
	q( '[data-step="categories"] [data-wizard="next"]' ).click();
	await settle();

	// Margins per brand: the sample's brands' tree (from the mapped brand): a brand on top, its
	// categories under it when it is opened, a margin on any row; an empty one shows what it follows.
	// By dataset: a key has " > " in it, which a selector would read as a combinator in jsdom.
	const brandRow = ( key ) => qa( '[data-wizard-brands] tr[data-key]' ).find( ( tr ) => tr.dataset.key === key );
	const brandKeys = () => qa( '[data-wizard-brands] [data-cattree-body] tr[data-key]' ).map( ( tr ) => tr.dataset.key ).join( ',' );
	check( 'Marže po brendu: stablo brendova zatvoreno, bez stupaca odabira i kategorije trgovine, bez obavijesti', 'brands/acme/3/0/skrivena', active() + '/' + brandKeys() + '/' + qa( '[data-wizard-brands] thead th' ).length + '/' + qa( '[data-wizard-brands] [data-cattree-check], [data-wizard-brands] [data-cattree-term]' ).length + '/' + ( q( '[data-wizard-brands-none]' ).hidden ? 'skrivena' : 'vidljiva' ) );
	q( '[data-cattree-toggle]', brandRow( 'acme' ) ).click();
	check( 'otvoren brend: njegove kategorije ispod, uvučene', 'acme,acme > racunala/1', brandKeys() + '/' + ( brandRow( 'acme > racunala' )?.style.getPropertyValue( '--cattree-depth' ) ?? '-' ) );
	q( '[data-cattree-margin]', brandRow( 'acme' ) ).value = '15';
	fire( q( '[data-cattree-margin]', brandRow( 'acme' ) ), 'input' );
	check( 'prazna marža kategorije brenda pokazuje maržu brenda', '15', q( '[data-cattree-margin]', brandRow( 'acme > racunala' ) ).placeholder );
	q( '[data-cattree-margin]', brandRow( 'acme > racunala' ) ).value = '0';
	fire( q( '[data-cattree-margin]', brandRow( 'acme > racunala' ) ), 'input' );
	q( '[data-cattree-toggle]', brandRow( 'acme' ) ).click();
	check( 'zatvaranje brenda ne briše marže njegovih kategorija', 'acme/15', brandKeys() + '/' + q( '[data-cattree-margin]', brandRow( 'acme' ) ).value );
	q( '[data-step="brands"] [data-wizard="back"]' ).click();
	q( '[data-step="categories"] [data-wizard="next"]' ).click();
	await settle();
	q( '[data-cattree-toggle]', brandRow( 'acme' ) ).click();
	check( 'natrag i naprijed: marže brenda i brenda u kategoriji ostaju (0 je marža)', '15/0', q( '[data-cattree-margin]', brandRow( 'acme' ) ).value + '/' + q( '[data-cattree-margin]', brandRow( 'acme > racunala' ) ).value );
	q( '[data-step="brands"] [data-wizard="next"]' ).click();
	await settle();
	check( 'sažetak (s maržama po brendu)', 'summary/7', active() + '/' + qa( '[data-wizard-summary] dt' ).length );

	q( '[data-wizard="save"][data-run="1"]' ).click();
	await settle();
	const save = wiz.calls.at( -1 );
	sent.saved = save.mapping;
	sent.brands = save.brands;
	check( 'spremanje: marža, prvi uvoz, mapiranje', 'save/20/1/da', save.action.replace( 'cbc_wizard_', '' ) + '/' + save.margin + '/' + save.run + '/' + ( save.mapping ? 'da' : 'ne' ) );

	/* ---------- Povezivanje: prikaz napretka, nastavak nakon osvježavanja ---------- */
	console.log( '== Povezivanje: napredak i nastavak (jsdom)' );
	{
		// Polls answer in turn: downloading, reading, done; the preview first asks to wait (pending).
		const polls = [ ...fx.running, fx.poll ];
		const previews = [ { pending: true }, fx.preview ];
		const next = ( list ) => ( list.length > 1 ? list.shift() : list[ 0 ] );
		const again = page( fx.wizard, [ 'admin.js', 'category-tree.js', 'category-settings.js', 'field-map.js', 'sources.js', 'wizard.js' ], ( action ) => ( {
			cbc_wizard_poll: () => next( polls ),
			cbc_wizard_preview: () => next( previews ),
		} )[ action ]?.(), 'http://shop.local/wp-admin/admin.php?page=connect-by-code-new&cbc_draft=' + fx.token );
		const ad = again.d;
		const card = ad.querySelector( '[data-cbc-connecting]' );
		const shown = () => [ card.hidden ? 'skriven' : 'vidljiv', ad.querySelector( '[data-sources-list]' ).hidden ? 'popis skriven' : 'popis vidljiv' ].join( '/' );
		const rows = () => [ ...card.querySelectorAll( '.connecting__source' ) ].map( ( li ) => li.querySelector( 'strong' ).textContent + ':' + li.className.replace( 'connecting__source is-', '' ) + ':' + li.querySelector( 'span' ).textContent ).join( ',' );
		const bar = () => card.querySelector( '[data-cbc-connecting-bar]' );
		const nextOff = () => ( ad.querySelector( '[data-step="connect"] [data-wizard="next"]' ).disabled ? 'Nastavi onemogućen' : 'Nastavi omogućen' );
		const dl = fx.running[ 0 ].progress;
		const rd = fx.running[ 1 ].progress;

		await settle();
		check( 'osvježena stranica s tokenom nacrta: korak Povezivanje i poll istog nacrta', 'connect/cbc_wizard_poll/' + fx.token, ad.querySelector( '[data-wizard-panel].is-active' )?.dataset.step + '/' + again.calls[ 0 ]?.action + '/' + again.calls[ 0 ]?.token );
		check( 'preuzimanje: kartica umjesto popisa izvora, faza, MB i postotak, traka 68 %', 'vidljiv/popis skriven/' + dl.phase + '/' + dl.detail + '/ne/68%/Nastavi onemogućen', shown() + '/' + card.querySelector( '[data-cbc-connecting-phase]' ).textContent + '/' + card.querySelector( '[data-cbc-connecting-detail]' ).textContent + '/' + ( bar().classList.contains( 'is-busy' ) ? 'da' : 'ne' ) + '/' + bar().firstElementChild.style.width + '/' + nextOff() );
		check( 'izvori: ikona i naziv lijevo, stanje desno', rd.sources.length ? 'Katalog:download:Preuzimanje…,Cjenik:wait:Čeka preuzimanje' : '-', rows() );
		const row = card.querySelector( '.connecting__source' );
		await new Promise( ( resolve ) => setTimeout( resolve, 1600 ) );
		await settle();
		check( 'osvježavanje mijenja retke izvora na mjestu (isti elementi, bez ponovnog iscrtavanja)', 'isti/2', ( card.querySelector( '.connecting__source' ) === row ? 'isti' : 'novi' ) + '/' + card.querySelectorAll( '.connecting__source' ).length );
		check( 'analiza bez poznatog broja: neodređena traka, broj zapisa, katalog završen', rd.detail + '/da/Katalog:done:Završeno,Cjenik:read:Analiza…', card.querySelector( '[data-cbc-connecting-detail]' ).textContent + '/' + ( bar().classList.contains( 'is-busy' ) ? 'da' : 'ne' ) + '/' + rows() );
		await new Promise( ( resolve ) => setTimeout( resolve, 1600 ) );
		await settle();
		check( 'završeno: kartica skrivena, tablica izvora vidljiva, Nastavi omogućen, nastavak na mapiranje', 'skriven/popis vidljiv/Nastavi omogućen/2/mapping', shown() + '/' + nextOff() + '/' + ad.querySelectorAll( '[data-source-row]' ).length + '/' + ad.querySelector( '[data-wizard-panel].is-active' )?.dataset.step );
		check( 'adresa i dalje nosi token nacrta (ponovno osvježavanje nastavlja)', fx.token, new again.w.URL( again.w.location.href ).searchParams.get( 'cbc_draft' ) );

		// Mapping → categories: the server asks to wait (pending), the draft is followed, then asked again.
		ad.querySelector( '[data-step="connect"] [data-wizard="next"]' ).click();
		await settle();
		ad.querySelector( '[data-step="mapping"] [data-wizard="next"]' ).click();
		await settle();
		await new Promise( ( resolve ) => setTimeout( resolve, 1200 ) );
		await settle();
		check( 'pregled koji čeka probu: poll pa isti zahtjev ponovno, zatim Kategorije i marže', 'preview,poll,preview/categories', again.calls.slice( -3 ).map( ( c ) => c.action.replace( 'cbc_wizard_', '' ) ).join( ',' ) + '/' + ad.querySelector( '[data-wizard-panel].is-active' )?.dataset.step );
		check( 'bez JS grešaka', 0, again.errors.length + ( again.errors.length ? ' ' + again.errors[ 0 ] : '' ) );
	}

	/* ---------- Tab Mapiranje ---------- */
	console.log( '== Tab Mapiranje (jsdom)' );

	let spoll = fx.spoll;
	const sup = page( fx.page, [ 'admin.js', 'category-tree.js', 'category-settings.js', 'field-map.js', 'sources.js', 'supplier.js' ], ( action ) => ( {
		cbc_supplier_sample: { token: fx.sample },
		cbc_wizard_poll: spoll,
	} )[ action ] );
	const s = ( selector ) => sup.d.querySelector( selector );
	const sa = ( selector ) => [ ...sup.d.querySelectorAll( selector ) ];
	const form = s( '[data-supplier-mapping]' );
	const srow = ( path ) => sa( '[data-fieldmap-key]' ).find( ( row ) => row.dataset.fieldmapPath === path );
	const spick = ( label, value ) => {
		const select = srow( label ).querySelector( '[data-fieldmap-as]' );

		select.value = value;
		select.dispatchEvent( new sup.w.Event( 'change', { bubbles: true } ) );
	};

	check( 'skripte se učitaju bez greške', 0, sup.errors.length + ( sup.errors.length ? ' ' + sup.errors[ 0 ] : '' ) );
	check( 'bez uzorka: samo spremljeni ključevi, bez pregleda', '4/name/0', sa( '[data-fieldmap-key]' ).length + '/' + srow( 'naziv' ).querySelector( '[data-fieldmap-as]' ).value + '/' + sa( '[data-supplier-preview], [data-supplier-preview-run]' ).length );

	s( '[data-supplier-sample]' ).click();
	await settle();
	check( 'Osvježi uzorak: uzorak, poll, svi ključevi feeda', 'cbc_supplier_sample,cbc_wizard_poll/5/da', sup.calls.map( ( c ) => c.action ).join( ',' ) + '/' + sa( '[data-fieldmap-key]' ).length + '/' + ( srow( 'brend' ) ? 'da' : 'ne' ) );
	check( 'nakon osvježavanja: kompaktna potvrda, napredak skriven, gumb ponovno dostupan, token u formi', 'is-done/Uzorak uspješno osvježen/skriven/da/' + fx.sample, ( s( '[data-supplier-sample-box]' ).classList.contains( 'is-done' ) ? 'is-done' : s( '[data-supplier-sample-box]' ).className ) + '/' + s( '[data-supplier-sample-title]' ).textContent + '/' + ( s( '[data-cbc-connecting]' ).hidden ? 'skriven' : 'vidljiv' ) + '/' + ( s( '[data-supplier-sample]' ).disabled ? 'ne' : 'da' ) + '/' + s( '[data-supplier-mapping-sample]' ).value );

	// A refresh that fails: the progress while it runs, one request however often it is clicked, then a warning; the mapping and the last valid sample stay.
	spoll = { status: 'running', progress: { busy: true, phase: 'Preuzimanje…', sources: [ { label: 'Katalog', state: 'download', text: 'Preuzimanje…' } ] } };
	const asked = sup.calls.length;
	spick( 'naziv', 'short_description' );
	s( '[data-supplier-sample]' ).click();
	s( '[data-supplier-sample]' ).click();
	await settle();
	check( 'tijekom osvježavanja: zajednički napredak sa statusom izvora, redak skriven, gumb onemogućen, jedan zahtjev', 'vidljiv/Osvježavanje uzorka/Katalog/skriven/da/1', ( s( '[data-cbc-connecting]' ).hidden ? 'skriven' : 'vidljiv' ) + '/' + s( '[data-cbc-connecting] h2' ).textContent + '/' + sa( '[data-cbc-connecting-sources] li strong' ).map( ( n ) => n.textContent ).join( ',' ) + '/' + ( s( '[data-supplier-sample-box]' ).hidden ? 'skriven' : 'vidljiv' ) + '/' + ( s( '[data-supplier-sample]' ).disabled ? 'da' : 'ne' ) + '/' + sup.calls.slice( asked ).filter( ( c ) => 'cbc_supplier_sample' === c.action ).length );
	spoll = { status: 'failed', message: 'Veza nije uspjela.' };
	await new Promise( ( r ) => setTimeout( r, 1600 ) );
	await settle();
	check( 'neuspjelo osvježavanje: upozorenje s razlogom, nespremljeno mapiranje i zadnji valjani uzorak ostaju', 'is-warn/da/short_description/5/' + fx.sample, ( s( '[data-supplier-sample-box]' ).classList.contains( 'is-warn' ) ? 'is-warn' : s( '[data-supplier-sample-box]' ).className ) + '/' + ( s( '[data-supplier-sample-status]' ).textContent.includes( 'Veza nije uspjela.' ) && ! s( '[data-supplier-sample]' ).disabled && s( '[data-cbc-connecting]' ).hidden ? 'da' : 'ne' ) + '/' + srow( 'naziv' ).querySelector( '[data-fieldmap-as]' ).value + '/' + sa( '[data-fieldmap-key]' ).length + '/' + s( '[data-supplier-mapping-sample]' ).value );
	spick( 'naziv', 'name' );
	spoll = fx.spoll;

	spick( 'naziv', '' );
	spick( 'brend', 'name' );
	check( 'Naziv na brend: u retku naziv onemogućen, bez napomena ispod izbornika', 'da/0', ( srow( 'naziv' ).querySelector( 'option[value="name"]' ).disabled ? 'da' : 'ne' ) + '/' + sa( '.fieldmap__note, [data-fieldmap-dropped]' ).length );
	spick( 'naziv', 'brand' );

	// Sending the form: the mapping goes as JSON; without a sku it stays on the page with the error.
	let submitted = null;
	form.addEventListener( 'submit', ( event ) => {
		submitted = event.defaultPrevented ? null : s( '[data-supplier-mapping-json]' ).value;
		event.preventDefault();
	} );
	spick( 'sifra', '' );
	form.requestSubmit( s( '.supplier__foot [type="submit"]' ) );
	check( 'slanje bez šifre: zaustavljeno, rečenica što fali', 'zaustavljeno/Za nastavak odaberi još: šifru u glavnom izvoru.', ( null === submitted ? 'zaustavljeno' : 'poslano' ) + '/' + ( s( '[data-supplier-mapping-error]' ).hidden ? '' : s( '[data-supplier-mapping-error] p' ).textContent ) );
	spick( 'sifra', 'sku' );
	form.requestSubmit( s( '.supplier__foot [type="submit"]' ) );
	sent.supplier = submitted;
	sent.sample = s( '[data-supplier-mapping-sample]' ).value;
	check( 'slanje: mapiranje kao JSON u formi', 'da', submitted && JSON.parse( submitted ).feed ? 'da' : 'ne' );
	/* ---------- Višestruki odabir (Postavke → Općenito: uloge s pristupom) ---------- */
	console.log( '== Višestruki odabir (jsdom)' );
	const roles = page( '<form data-cbc-dirty><label for="r">Uloge s pristupom</label><select id="r" name="roles[]" multiple data-cbc-dropdown><option value="administrator" selected disabled>Administrator</option><option value="shop_manager" selected>Voditelj trgovine</option><option value="editor">Urednik</option></select><p data-cbc-dirty-note hidden></p></form><select id="locked" multiple disabled data-cbc-dropdown><option value="a" selected>A</option></select>', [ 'admin.js' ], () => undefined );
	const rq = ( sel ) => roles.d.querySelector( sel );
	const chips = () => [ ...roles.d.querySelectorAll( '#r ~ .dropdown__chips .dropdown__chip' ) ].map( ( c ) => c.textContent ).join( ',' );
	const chosen = () => [ ...rq( '#r' ).selectedOptions ].map( ( o ) => o.value ).join( ',' );
	const option = ( text ) => [ ...roles.d.querySelectorAll( '[role="option"]' ) ].find( ( li ) => li.textContent === text );
	check( 'odabrane uloge kao oznake u izborniku, oznaka iz labele, više odabira', 'Administrator,Voditelj trgovine/dropdown--multiple/Uloge s pristupom/true', chips() + '/' + ( rq( '.dropdown--multiple' ) ? 'dropdown--multiple' : '-' ) + '/' + rq( '.dropdown__trigger' ).getAttribute( 'aria-label' ) + '/' + rq( '[role="listbox"]' ).getAttribute( 'aria-multiselectable' ) );
	rq( '.dropdown__trigger' ).click();
	option( 'Urednik' ).click();
	option( 'Voditelj trgovine' ).click();
	check( 'klik dodaje i uklanja, izbornik ostaje otvoren', 'administrator,editor/Administrator,Urednik/otvoren', chosen() + '/' + chips() + '/' + ( rq( '[data-cbc-select]' ).classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	option( 'Administrator' ).click();
	check( 'administrator se ne može ukloniti', 'administrator,editor', chosen() );
	rq( '.dropdown__trigger' ).click();
	const removes = () => [ ...roles.d.querySelectorAll( '#r ~ .dropdown__chips .dropdown__remove' ) ];
	check( 'X samo uz uklonjive vrijednosti, s nazivom; onemogućeni izbornik bez X', 'Ukloni: Urednik/0', removes().map( ( x ) => x.getAttribute( 'aria-label' ) ).join( ',' ) + '/' + roles.d.querySelectorAll( '#locked ~ .dropdown__chips .dropdown__remove' ).length );
	check( 'X je izvan okidača (gumb u gumbu ne postoji)', 0, roles.d.querySelectorAll( '.dropdown__trigger button' ).length );
	check( 'izbor u izborniku je nespremljena promjena; prije X izbornik zatvoren', 'prikazano/zatvoren', ( rq( '[data-cbc-dirty-note]' ).hidden ? 'skriveno' : 'prikazano' ) + '/' + ( rq( '[data-cbc-select]' ).classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	rq( '[data-cbc-dirty-note]' ).hidden = true;
	removes()[ 0 ].click();
	check( 'klik na X: vrijednost uklonjena, izbornik se ne otvara, nespremljene promjene, fokus na polju', 'administrator/Administrator/zatvoren/prikazano/da', chosen() + '/' + chips() + '/' + ( rq( '[data-cbc-select]' ).classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) + '/' + ( rq( '[data-cbc-dirty-note]' ).hidden ? 'skriveno' : 'prikazano' ) + '/' + ( roles.d.activeElement === rq( '.dropdown__trigger' ) ? 'da' : 'ne' ) );
	rq( '.dropdown__trigger' ).click();
	option( 'Voditelj trgovine' ).click();
	removes()[ 0 ].click();
	rq( '[data-cbc-select]' ).cbcClose( false );
	rq( '#r ~ .dropdown__chips .dropdown__chip span' ).click();
	check( 'klik na oznaku (ne na X) otvara izbornik kao klik na polje', 'otvoren', rq( '[data-cbc-select]' ).classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' );
	check( 'X uz otvoren izbornik: opcija u izborniku odmah nije odabrana', 'administrator/false', chosen() + '/' + option( 'Voditelj trgovine' ).getAttribute( 'aria-selected' ) );
	check( 'bez grešaka u konzoli', 0, wiz.errors.filter( ( e ) => ! e.includes( 'navigation' ) ).length + sup.errors.length + roles.errors.length );

	fs.writeFileSync( path.join( WORK, 'sent.json' ), JSON.stringify( sent ) );
	// The pages' timers (progress refresh) would keep Node running.
	wiz.w.close();
	sup.w.close();
	roles.w.close();
} )().catch( ( e ) => {
	console.log( 'FAIL  skripta: ' + e.stack );
	fs.writeFileSync( path.join( WORK, 'sent.json' ), JSON.stringify( sent ) );
} ).finally( () => process.exit( 0 ) );
NODE

php_phase() {
	wp --path="$WP_ROOT" eval-file "$PHP_FILE" "$1" "$WORK" "$PLUGIN" 2>&1 | tee -a "$OUT"
}

finish() {
	php_phase cleanup >/dev/null
	local ok fail
	ok=$(grep -c '^OK ' "$OUT")
	fail=$(grep -c '^FAIL' "$OUT")
	printf "\n%s: %d OK, %d FAIL (%d s)\n" "$([ "$fail" -eq 0 ] && echo 'SVE OK' || echo 'NEUSPJEŠNO')" "$ok" "$fail" "$(( $(date +%s) - STARTED ))"
	rm -rf "$WORK"
	[ "$fail" -eq 0 ]
}

trap 'php_phase cleanup >/dev/null 2>&1; rm -rf "$WORK"' INT TERM

php_phase prepare
if [ -f "$WORK/fixtures.json" ]; then
	JSDOM_DIR="$JSDOM_DIR" CBC_PLUGIN="$PLUGIN" CBC_WORK="$WORK" node "$JS_FILE" 2>&1 | tee -a "$OUT"
	php_phase verify
fi

trap - INT TERM
finish
