#!/usr/bin/env bash
# Provjera JavaScripta sučelja bez preglednika: stvarni HTML koji daje PHP (čarobnjak, tab Mapiranje,
# odgovori cbc_wizard_poll/_preview i cbc_supplier_sample) učita se u jsdom, izvrše se admin.js,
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
# Pokriva: čarobnjak od koraka 1 do spremanja (vlastiti izvor, proba, mapiranje s dva izvora,
# pregled, kategorije, sažetak), read() i grešku bez obaveznog polja, "Dodaj u…" iz nekorištenih
# polja, pretvorbe koje se pokažu tek uz odabrano polje, "Dodaj polje", tablicu proizvoda; tab
# Mapiranje: Osvježi uzorak, pregled, napomenu uz odspojeno polje, slanje forme.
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
// Two sources as a template has them: a catalog and a price list joined by sku; MPC and the
// description are in the feed but not mapped.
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
			'fields'    => array( 'sku' => 'sifra', 'name' => 'naziv', 'brand' => 'brend', 'category_path' => array( 'grupa', 'podgrupa' ) ),
		),
		array(
			'id'        => 'prices',
			'role'      => 'price_stock',
			'transport' => 'file',
			'path'      => "{$work}/prices.xml",
			'format'    => 'xml',
			'record'    => '/cjenik/stavka',
			'fields'    => array(
				'sku'      => '@sifra',
				'cost'     => '@cijena',
				'stock'    => '@kolicina',
				'in_stock' => array( 'path' => '@stanje', 'map' => array( 'Ima*' => true, 'Nema' => false, '*' => false ) ),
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
		foreach ( array( array( 1, 'Laptopi', '100.00', 5, 'Ima' ), array( 2, 'Monitori', '50.00', 0, 'Nema' ), array( 3, 'Laptopi', '75.50', 2, 'Ima malo' ) ) as [ $n, $sub, $cost, $qty, $state ] ) {
			$items .= "<item><sifra>CBC-TEST-JS-{$n}</sifra><naziv>CBC test JS {$n}</naziv><brend>Acme</brend><grupa>Računala</grupa><podgrupa>{$sub}</podgrupa><opis>Opis {$n}</opis></item>";
			$rows  .= "<stavka sifra=\"CBC-TEST-JS-{$n}\" cijena=\"{$cost}\" kolicina=\"{$qty}\" stanje=\"{$state}\" mpc=\"" . ( (float) $cost * 1.5 ) . '"/>';
			$feed  .= "<item><sifra>CBC-TEST-JS-{$n}</sifra><naziv>CBC test JS {$n}</naziv><brend>Acme</brend><cijena>{$cost}</cijena><kolicina>{$qty}</kolicina></item>";
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( "{$work}/catalog.xml", "<items>{$items}</items>" );
		file_put_contents( "{$work}/prices.xml", "<cjenik>{$rows}</cjenik>" );
		file_put_contents( "{$work}/sup.xml", "<items>{$feed}</items>" );

		// The wizard: a probe of the two sources, its poll and a preview with the mapping unchanged.
		wp_set_current_user( $admin );
		$token = Probe::start( $two, array(), false );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
		$poll    = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
		$preview = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( cbc_test_field_map( (string) ( $poll['map'] ?? '' ) ) ) ), $admin, true )['json']['data'] ?? array();
		$wizard  = $render( 'admin_page_connect-by-code-new', array( Wizard::class, 'render' ) );

		// The supplier page: the tab before a sample, then the sample's poll and preview.
		Profiles::save( $one );
		$page   = $render( 'admin_page_connect-by-code-supplier', array( Supplier_Page::class, 'render' ), array( 'supplier' => $sup, 'tab' => 'mapping' ) );
		$sample = (string) ( cbc_test_call( array( Supplier_Page::class, 'sample' ), array( 'supplier' => $sup ), $admin, true )['json']['data']['token'] ?? '' );
		as_unschedule_all_actions( Probe::HOOK, array( $sample ) );
		Probe::handle( $sample );
		$spoll    = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $sample ), $admin, true )['json']['data'] ?? array();
		$spreview = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $sample, 'mapping' => cbc_test_field_map_post( cbc_test_field_map( (string) ( $spoll['map'] ?? '' ) ) ) ), $admin, true )['json']['data'] ?? array();

		file_put_contents( "{$work}/tokens.json", wp_json_encode( array( 'wizard' => $token, 'sample' => $sample ) ) );
		file_put_contents(
			"{$work}/fixtures.json",
			wp_json_encode(
				array(
					'wizard'   => $wizard,
					'poll'     => $poll,
					'preview'  => $preview,
					'token'    => $token,
					'page'     => $page,
					'sample'   => $sample,
					'spoll'    => $spoll,
					'spreview' => $spreview,
				)
			)
		);
		// phpcs:enable
		$check( 'proba čarobnjaka i uzorak dobavljača gotovi, pregledi 3/3 proizvoda', 'done/done/3/3', ( $poll['status'] ?? '' ) . ( $poll['message'] ?? '' ) . '/' . ( $spoll['status'] ?? '' ) . ( $spoll['message'] ?? '' ) . '/' . count( $preview['products'] ?? array() ) . '/' . count( $spreview['products'] ?? array() ) );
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
		$check( 'read() bez izmjena: polja točno kao u profilu', 'isti', is_array( $same ) && array_column( $same, 'fields' ) === array_column( $two['sources'], 'fields' ) ? 'isti' : wp_json_encode( $same ) );
		$changed = $apply( (string) ( $sent['changed'] ?? '' ) );
		$check( 'izmijenjeno mapiranje: MPC iz "Dodaj u…", dvije razine kategorije i treća iz "Dodaj polje"', '@mpc/3', is_array( $changed ) ? ( $changed[1]['fields']['msrp'] ?? '-' ) . '/' . count( (array) ( $changed[0]['fields']['category_path'] ?? array() ) ) : (string) $changed );
		$check( 'spremanje čarobnjaka šalje isto mapiranje kao zadnji pregled', 'isto', ( $sent['saved'] ?? '' ) === ( $sent['changed'] ?? '-' ) ? 'isto' : 'različito' );
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => (string) ( $sent['changed'] ?? '' ) ), $admin, true );
		$check( 'server prihvaća izmijenjeno mapiranje (pregled)', '200/3', $r['status'] . '/' . count( $r['json']['data']['products'] ?? array() ) );

		$r = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $sup, 'cbc_section' => 'mapping', 'mapping' => (string) ( $sent['supplier'] ?? '' ), 'sample' => (string) ( $sent['sample'] ?? '' ) ), $admin, true );
		$check( 'tab Mapiranje: poslana forma spremljena s novim poljem za naziv', 'rewrite/brend', ( preg_match( '#cbc_saved=(\w+)#', (string) $r['redirect'], $m ) ? $m[1] : 'odbijeno' ) . '/' . ( Profiles::all()[ $sup ]['sources'][0]['fields']['name'] ?? '-' ) );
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
function page( html, scripts, respond ) {
	const console = new VirtualConsole();
	const errors = [];

	console.on( 'jsdomError', ( e ) => errors.push( e.message ) );
	console.on( 'error', ( e ) => errors.push( String( e ) ) );

	const dom = new JSDOM( '<!DOCTYPE html><html><body>' + html + '</body></html>', { runScripts: 'outside-only', url: 'http://shop.local/wp-admin/admin.php', virtualConsole: console, pretendToBeVisual: true } );
	const w = dom.window;
	const calls = [];

	w.cbcAdmin = { ajax: 'http://shop.local/wp-admin/admin-ajax.php', nonce: 'nonce', error: 'Zahtjev nije uspio.' };
	w.cbcConfirm = {};
	w.scrollTo = () => {};
	w.fetch = ( url, options ) => {
		const body = Object.fromEntries( new w.URLSearchParams( String( options.body ) ) );
		const data = respond( body.action, body );

		calls.push( body );

		return Promise.resolve( { json: () => Promise.resolve( undefined === data ? { success: false, data: { message: 'nepoznata akcija ' + body.action } } : { success: true, data: data } ) } );
	};

	scripts.forEach( ( file ) => w.eval( fs.readFileSync( path.join( PLUGIN, 'assets/js', file ), 'utf8' ) ) );

	return { w: w, d: w.document, calls: calls, errors: errors };
}

const settle = async () => {
	for ( let i = 0; i < 20; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};

( async () => {
	/* ---------- Čarobnjak ---------- */
	console.log( '== Čarobnjak (jsdom)' );

	const wiz = page( fx.wizard, [ 'admin.js', 'category-tree.js', 'field-map.js', 'wizard.js' ], ( action ) => ( {
		cbc_wizard_start: { token: fx.token },
		cbc_wizard_poll: fx.poll,
		cbc_wizard_preview: fx.preview,
		cbc_wizard_save: { redirect: 'http://shop.local/wp-admin/admin.php?page=connect-by-code&cbc_done=added' },
	} )[ action ] );
	const { d, w } = wiz;
	const fire = ( node, type ) => node.dispatchEvent( new w.Event( type, { bubbles: true } ) );
	const q = ( selector, root ) => ( root || d ).querySelector( selector );
	const qa = ( selector, root ) => [ ...( root || d ).querySelectorAll( selector ) ];
	const active = () => q( '[data-wizard-panel].is-active' )?.dataset.step;
	const error = () => ( q( '[data-wizard-error]' ).hidden ? '' : q( '[data-wizard-error] p' ).textContent );
	const actions = () => wiz.calls.map( ( c ) => c.action.replace( 'cbc_wizard_', '' ) ).join( ',' );

	check( 'skripte se učitaju bez greške', 0, wiz.errors.length + ( wiz.errors.length ? ' ' + wiz.errors[ 0 ] : '' ) );
	check( 'korak 1: test čeka odabir izvora', 'da', q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' );

	const mode = q( 'input[name="cbc_source_mode"][value="custom"]' );
	mode.checked = true;
	fire( mode, 'change' );
	q( '[data-wizard-form="custom"] [name="values[name]"]' ).value = 'Test JS';
	q( '[data-wizard-form="custom"] [name="values[url]"]' ).value = 'https://example.invalid/feed.xml';
	fire( q( '[data-wizard-form="custom"] [name="values[url]"]' ), 'input' );
	check( 'korak 1: vlastiti izvor s nazivom i adresom omogućuje test', 'ne', q( '[data-wizard="start"]' ).disabled ? 'da' : 'ne' );

	q( '[data-wizard="start"]' ).click();
	await settle();
	const result = q( '[data-wizard-result]' );
	check( 'korak 2: start i poll, broj zapisa po izvoru, jedna tablica proizvoda', '2/start,poll/2/3', active() + '/' + actions() + '/' + qa( '.sample__count', result ).length + '/' + qa( 'tbody tr', result ).length );
	check( 'korak 2: tablica samo sa stupcima koji imaju vrijednost', 'Šifra,Naziv,Brend,Nabavna cijena,Zaliha,Kategorija', qa( 'thead th', result ).map( ( th ) => th.textContent ).join( ',' ) );
	check( 'korak 2: spojeni proizvod (naziv iz kataloga, cijena i zaliha iz cjenika)', 'CBC-TEST-JS-2/CBC test JS 2/50/0', qa( 'tbody tr', result )[ 1 ]?.textContent && [ ...qa( 'tbody tr', result )[ 1 ].children ].map( ( td ) => td.textContent ).filter( ( t, i ) => [ 0, 1, 3, 4 ].includes( i ) ).join( '/' ) );

	q( '[data-step="2"] [data-wizard="next"]' ).click();
	await settle();
	const map = q( '[data-fieldmap]' );
	const section = ( id ) => q( '[data-fieldmap-source="' + id + '"]', map );
	const row = ( id, target ) => q( '[data-fieldmap-target="' + target + '"]', section( id ) );
	const picks = ( id, target ) => qa( '[data-fieldmap-pick]', row( id, target ) );
	const unused = ( id ) => qa( '[data-fieldmap-field]:not([hidden])', section( id ) ).map( ( li ) => q( 'strong', li ).textContent );
	check( 'korak 3: tablice obaju izvora iz polla', '3/catalog,prices', active() + '/' + qa( '[data-fieldmap-source]', map ).map( ( s ) => s.dataset.fieldmapSource ).join( ',' ) );
	check( 'korak 3: pregled proizvoda odmah uz mapiranje', 3, qa( '[data-wizard-preview] tbody tr' ).length );

	q( '[data-step="3"] [data-wizard="preview"]' ).click();
	await settle();
	sent.unchanged = wiz.calls.at( -1 ).mapping;
	check( 'Osvježi pregled šalje read() bez izmjena', 'preview', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) );

	// Without the sku of a source, read() refuses and nothing is sent.
	const before = wiz.calls.length;
	const sku = picks( 'catalog', 'sku' )[ 0 ];
	const skuValue = sku.value;
	sku.value = '';
	fire( sku, 'change' );
	q( '[data-step="3"] [data-wizard="preview"]' ).click();
	await settle();
	check( 'bez šifre: poruka o obaveznim poljima, bez zahtjeva', JSON.parse( q( '[data-fieldmap-data]' ).textContent ).error + '/0', error() + '/' + ( wiz.calls.length - before ) );
	sku.value = skuValue;
	fire( sku, 'change' );
	check( 'primjeri vrijednosti prate odabrano polje', 'CBC-TEST-JS-1', q( '[data-fieldmap-examples]', row( 'catalog', 'sku' ) ).textContent.split( ' · ' )[ 0 ] );

	// MPC: folded under "Dodatna polja", its conversion hidden until "Dodaj u…" gives it a field.
	const msrp = row( 'prices', 'msrp' );
	const more = msrp.closest( 'details' );
	const count = () => q( '[data-fieldmap-unused-count]', section( 'prices' ) ).textContent;
	check( 'MPC pod sklopljenim "Dodatna polja", pretvorba skrivena', 'zatvoreno/skriveno', ( more && ! more.open ? 'zatvoreno' : 'otvoreno' ) + '/' + ( q( '[data-fieldmap-convert]', msrp ).hidden ? 'skriveno' : 'vidljivo' ) );
	check( 'nekorištena polja cjenika', '@mpc/1', unused( 'prices' ).join( ',' ) + '/' + count() );
	const use = q( '[data-fieldmap-field]:not([hidden]) [data-fieldmap-use]', section( 'prices' ) );
	use.value = 'msrp';
	fire( use, 'change' );
	check( '"Dodaj u… MPC": polje u retku, "Dodatna polja" otvorena, PDV vidljiv, popis prazan', '@mpc/otvoreno/vidljivo/0', picks( 'prices', 'msrp' )[ 0 ].selectedOptions[ 0 ].textContent.replace( / \(\d+ %\)$/, '' ) + '/' + ( more.open ? 'otvoreno' : 'zatvoreno' ) + '/' + ( q( '[data-fieldmap-convert]', msrp ).hidden ? 'skriveno' : 'vidljivo' ) + '/' + count() );

	// Stock: the conversion goes with the field.
	const stock = picks( 'prices', 'stock' )[ 0 ];
	const stockValue = stock.value;
	stock.value = '';
	fire( stock, 'change' );
	const hidden = q( '[data-fieldmap-convert]', row( 'prices', 'stock' ) ).hidden;
	stock.value = stockValue;
	fire( stock, 'change' );
	check( 'Zaliha: pretvorba nestane bez polja i vrati se s poljem', 'skriveno/vidljivo', ( hidden ? 'skriveno' : 'vidljivo' ) + '/' + ( q( '[data-fieldmap-convert]', row( 'prices', 'stock' ) ).hidden ? 'skriveno' : 'vidljivo' ) );

	// "Dodaj polje": a third category level from the unused description field.
	q( '[data-fieldmap-add]', row( 'catalog', 'category_path' ) ).click();
	const third = picks( 'catalog', 'category_path' ).at( -1 );
	third.value = [ ...third.options ].find( ( o ) => o.textContent.startsWith( 'opis' ) ).value;
	fire( third, 'change' );
	check( '"Dodaj polje": treća razina kategorije, polje nestaje s popisa nekorištenih', '3/ne', picks( 'catalog', 'category_path' ).length + '/' + ( unused( 'catalog' ).includes( 'opis' ) ? 'da' : 'ne' ) );

	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	sent.changed = wiz.calls.at( -1 ).mapping;
	check( 'Nastavi: pregled s izmjenama, korak 4 sa stablom kategorija (korijen Računala)', 'preview/4/Računala', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + active() + '/' + qa( '[data-cattree] tr[data-key]' ).map( ( tr ) => ( tr.textContent.includes( 'Računala' ) ? 'Računala' : tr.textContent.trim() ) ).join( ',' ) );

	q( '[data-wizard-margin]' ).value = '';
	q( '[data-step="4"] [data-wizard="next"]' ).click();
	check( 'korak 4 bez marže: ostaje uz poruku', '4/da', active() + '/' + ( error() ? 'da' : 'ne' ) );
	q( '[data-wizard-margin]' ).value = '20';
	fire( q( '[data-wizard-margin]' ), 'input' );
	q( '[data-step="4"] [data-wizard="next"]' ).click();
	check( 'korak 5: sažetak', '5/6', active() + '/' + qa( '[data-wizard-summary] dt' ).length );

	q( '[data-wizard="save"][data-run="1"]' ).click();
	await settle();
	const save = wiz.calls.at( -1 );
	sent.saved = save.mapping;
	check( 'spremanje: marža, prvi uvoz, mapiranje', 'save/20/1/da', save.action.replace( 'cbc_wizard_', '' ) + '/' + save.margin + '/' + save.run + '/' + ( save.mapping ? 'da' : 'ne' ) );

	/* ---------- Tab Mapiranje ---------- */
	console.log( '== Tab Mapiranje (jsdom)' );

	const sup = page( fx.page, [ 'admin.js', 'category-tree.js', 'field-map.js', 'supplier.js' ], ( action ) => ( {
		cbc_supplier_sample: { token: fx.sample },
		cbc_wizard_poll: fx.spoll,
		cbc_wizard_preview: fx.spreview,
	} )[ action ] );
	const s = ( selector ) => sup.d.querySelector( selector );
	const sa = ( selector ) => [ ...sup.d.querySelectorAll( selector ) ];
	const form = s( '[data-supplier-mapping]' );
	const name = () => s( '[data-fieldmap-target="name"] [data-fieldmap-pick]' );

	check( 'skripte se učitaju bez greške', 0, sup.errors.length + ( sup.errors.length ? ' ' + sup.errors[ 0 ] : '' ) );
	check( 'bez uzorka: spremljeno mapiranje, pregled onemogućen', 'Spremljeno: naziv/da', name().selectedOptions[ 0 ].textContent.trim() + '/' + ( s( '[data-supplier-preview-run]' ).disabled ? 'da' : 'ne' ) );

	s( '[data-supplier-sample]' ).click();
	await settle();
	check( 'Osvježi uzorak: uzorak, poll, polja iz feeda, tablica proizvoda, pregled omogućen', 'cbc_supplier_sample,cbc_wizard_poll/da/3/ne', sup.calls.map( ( c ) => c.action ).join( ',' ) + '/' + ( [ ...name().options ].some( ( o ) => o.textContent.startsWith( 'brend' ) ) ? 'da' : 'ne' ) + '/' + sa( '[data-supplier-preview] tbody tr' ).length + '/' + ( s( '[data-supplier-preview-run]' ).disabled ? 'da' : 'ne' ) );
	check( 'status i token uzorka u formi', 'da/' + fx.sample, ( s( '[data-supplier-sample-status]' ).textContent.includes( 'Uzorak je učitan' ) ? 'da' : 'ne' ) + '/' + s( '[data-supplier-mapping-sample]' ).value );

	const dropped = s( '[data-fieldmap-target="name"] [data-fieldmap-dropped]' );
	const nameValue = name().value;
	name().value = '';
	name().dispatchEvent( new sup.w.Event( 'change', { bubbles: true } ) );
	check( 'odspojeno polje: napomena da proizvodi zadržavaju staru vrijednost', 'vidljivo', dropped && ! dropped.hidden ? 'vidljivo' : 'skriveno' );
	name().value = [ ...name().options ].find( ( o ) => o.textContent.startsWith( 'brend' ) ).value;
	name().dispatchEvent( new sup.w.Event( 'change', { bubbles: true } ) );
	check( 'novo polje: napomena nestaje', 'skriveno', dropped.hidden ? 'skriveno' : 'vidljivo' );

	s( '[data-supplier-preview-run]' ).click();
	await settle();
	check( 'Osvježi pregled šalje token uzorka i mapiranje', 'cbc_wizard_preview/' + fx.sample + '/da', sup.calls.at( -1 ).action + '/' + sup.calls.at( -1 ).token + '/' + ( JSON.parse( sup.calls.at( -1 ).mapping ).feed.fields.name ? 'da' : 'ne' ) );

	// Sending the form: the mapping goes as JSON; without a sku it stays on the page with the error.
	let submitted = null;
	form.addEventListener( 'submit', ( event ) => {
		submitted = event.defaultPrevented ? null : s( '[data-supplier-mapping-json]' ).value;
		event.preventDefault();
	} );
	const skuPick = s( '[data-fieldmap-target="sku"] [data-fieldmap-pick]' );
	const skuSaved = skuPick.value;
	skuPick.value = '';
	form.requestSubmit( s( '.supplier__foot [type="submit"]' ) );
	check( 'slanje bez šifre: zaustavljeno, poruka vidljiva', 'zaustavljeno/vidljiva', ( null === submitted ? 'zaustavljeno' : 'poslano' ) + '/' + ( s( '[data-supplier-mapping-error]' ).hidden ? 'skrivena' : 'vidljiva' ) );
	skuPick.value = skuSaved;
	form.requestSubmit( s( '.supplier__foot [type="submit"]' ) );
	sent.supplier = submitted;
	sent.sample = s( '[data-supplier-mapping-sample]' ).value;
	check( 'slanje: mapiranje kao JSON u formi', 'da', submitted && JSON.parse( submitted ).feed ? 'da' : 'ne' );
	check( 'bez grešaka u konzoli', 0, wiz.errors.filter( ( e ) => ! e.includes( 'navigation' ) ).length + sup.errors.length );

	fs.writeFileSync( path.join( WORK, 'sent.json' ), JSON.stringify( sent ) );
	// The pages' timers (progress refresh) would keep Node running.
	wiz.w.close();
	sup.w.close();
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
