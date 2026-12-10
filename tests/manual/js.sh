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
# ključeva dvaju izvora, kategorije, sažetak); u mapiranju: opcija zauzeta u jednom retku je
# onemogućena u ostalima (osim Slike i Svojstvo, "Prema predlošku" zauzima svoju opciju), pretvorbe
# ispod izbora samo uz izbor koji ih traži, pretraživanje, validaciju jednom rečenicom, ključ
# spajanja sporednog izvora (linija, "Promijeni", pitanje kad nema poklapanja, novo traženje kad se
# promijeni šifra glavnog izvora; izbornik ključa samo bez spajanja ili nakon "Promijeni"), prikaz
# ključeva bez "@" i jedinicu u retku roditelja ("9,1 kg"); tab Mapiranje: Osvježi uzorak, napomenu uz odspojeni ključ,
# slanje forme.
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
// Two sources as a template has them: a catalog (images with a prefix: "Prema predlošku") and a
// price list joined by sku with an availability as "Zaliha"; MPC, the description and ten more
// keys are in the feed but not mapped.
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
			'fields'    => array( 'sku' => 'sifra', 'name' => 'naziv', 'brand' => 'brend', 'category_path' => array( 'grupa', 'podgrupa' ), 'images' => array( 'path' => 'slika', 'prefix' => 'https://cdn.example.invalid/', 'split' => '|' ) ),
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
				'msrp'     => '@mpc',
				'in_stock' => array( 'path' => '@stanje', 'map' => array( 'Ima*' => true, '*' => false ) ),
			),
			'msrp_vat_included' => true,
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
		$list = array( array( 1, 'Laptopi', '100.00', 5, 'Ima' ), array( 2, 'Monitori', '50.00', 0, 'Nema' ), array( 3, 'Laptopi', '75.50', 2, 'Ima malo' ) );
		for ( $n = 4; $n <= 12; $n++ ) {
			$list[] = array( $n, 'Laptopi', '20.00', 1, 'Ima' );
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
		$join    = static fn( string $label ) => cbc_test_call( array( Wizard::class, 'join' ), array( 'token' => $token, 'key' => $map['catalog']['by'][ $label ] ?? -1 ), $admin, true )['json']['data'] ?? array();
		$wizard  = $render( 'admin_page_connect-by-code-new', array( Wizard::class, 'render' ) );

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
					'joins'   => array( (string) ( $map['catalog']['by']['sifra'] ?? '' ) => $join( 'sifra' ), (string) ( $map['catalog']['by']['opis'] ?? '' ) => $join( 'opis' ) ),
					'token'   => $token,
					'page'    => $page,
					'sample'  => $sample,
					'spoll'   => $spoll,
				)
			)
		);
		// phpcs:enable
		$check( 'proba čarobnjaka i uzorak dobavljača gotovi, 3 proizvoda u koraku 2', 'done/done/3', ( $poll['status'] ?? '' ) . ( $poll['message'] ?? '' ) . '/' . ( $spoll['status'] ?? '' ) . ( $spoll['message'] ?? '' ) . '/' . count( $poll['products'] ?? array() ) );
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
		$check( 'izmjene: opis, MPC bez PDV-a, razdvajač druge razine', 'opis/@mpc/bez/ / ', is_array( $changed ) ? ( $changed[0]['fields']['description'] ?? '-' ) . '/' . ( $changed[1]['fields']['msrp'] ?? '-' ) . '/' . ( empty( $changed[1]['msrp_vat_included'] ) ? 'bez' : 's' ) . '/' . ( $changed[0]['fields']['category_path'][1]['split'] ?? '-' ) : (string) $changed );
		$check( 'izmjene: Težina u pravom polju s jedinicom, dva svojstva', 'masa/masa/@uom/boja:boja,model:model', ( $changed[0]['fields']['weight']['path'] ?? '-' ) . '/' . ( $changed[0]['fields']['weight']['unit'] ?? '-' ) . '/' . implode( ',', array_map( static fn( $a ) => ( $a['label'] ?? '' ) . ':' . ( $a['path'] ?? '' ), $attrs ) ) );
		$check( 'izmjene: Zaliha na količini (broj), slike i dalje prema predlošku', '@kolicina/-/da', is_array( $changed ) ? ( $changed[1]['fields']['stock'] ?? '-' ) . '/' . ( $changed[1]['fields']['in_stock'] ?? '-' ) . '/' . ( ( $changed[0]['fields']['images'] ?? null ) === $two['sources'][0]['fields']['images'] ? 'da' : 'ne' ) : '-' );
		$check( 'spremanje čarobnjaka šalje isto mapiranje kao zadnji Nastavi u koraku 3', 'isto', ( $sent['saved'] ?? '' ) === ( $sent['changed'] ?? '-' ) ? 'isto' : 'različito' );
		$r = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => (string) ( $sent['changed'] ?? '' ) ), $admin, true );
		$check( 'server prihvaća izmijenjeno mapiranje (ponovno čitanje uzoraka)', '200/3', $r['status'] . '/' . count( $r['json']['data']['sources']['catalog']['sample'] ?? array() ) );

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

	const wiz = page( fx.wizard, [ 'admin.js', 'category-tree.js', 'field-map.js', 'sources.js', 'wizard.js' ], ( action, body ) => ( {
		cbc_wizard_start: { token: fx.token },
		cbc_wizard_poll: fx.poll,
		cbc_wizard_preview: fx.preview,
		cbc_wizard_join: fx.joins[ body.key ],
		cbc_wizard_save: { redirect: 'http://shop.local/wp-admin/admin.php?page=connect-by-code&cbc_done=added' },
		cbc_source_put: { token: fx.token, id: 'src_test' },
		cbc_source_name: { sources: fx.poll.list },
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
	check( 'korak 2: tablica samo sa stupcima koji imaju vrijednost', 'Šifra,Naziv,Brend,Nabavna cijena,Zaliha,Kategorija,Slika', qa( 'thead th', result ).map( ( th ) => th.textContent ).join( ',' ) );
	check( 'korak 2: spojeni proizvod (naziv iz kataloga, cijena i zaliha iz cjenika)', 'CBC-TEST-JS-2/CBC test JS 2/50/ne', [ ...( qa( 'tbody tr', result )[ 1 ]?.children || [] ) ].map( ( td ) => td.textContent ).filter( ( t, i ) => [ 0, 1, 3, 4 ].includes( i ) ).join( '/' ) );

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
	q( '[data-source-cancel]', sources ).click();

	q( '[data-step="2"] [data-wizard="next"]' ).click();
	await settle();
	const map = q( '[data-fieldmap]' );
	const section = ( id ) => q( '[data-fieldmap-source="' + id + '"]', map );
	const tr = ( id, path ) => qa( '[data-fieldmap-key]', section( id ) ).find( ( row ) => row.dataset.fieldmapPath === path );
	const as = ( id, label ) => q( '[data-fieldmap-as]', tr( id, label ) );
	const pick = ( id, label, value ) => {
		as( id, label ).value = value;
		fire( as( id, label ), 'change' );
	};
	const off = ( id, label, value ) => q( 'option[value="' + value + '"]', as( id, label ) ).disabled;
	const ex = ( id, path ) => tr( id, path ).nextElementSibling;
	const rules = [ 'fallback', 'map', 'template', 'prefix', 'out', 'levels', 'unknown' ].map( ( name ) => '[data-fieldmap-opt="' + name + '"]' ).join( ',' );
	// The choice's own settings, without the engine's rules.
	const shown = ( id, label ) => qa( '.fieldmap__settings > [data-fieldmap-setting]:not([hidden])', ex( id, label ) ).filter( ( n ) => ! n.querySelector( rules ) ).map( ( n ) => n.dataset.fieldmapSetting ).join( ',' );
	const join = () => section( 'prices' ).querySelector( '[data-fieldmap-join]' );
	const joinState = () => ( q( '[data-fieldmap-joined]', join() ).hidden ? '-' : q( '[data-fieldmap-join-name]', join() ).textContent ) + '/' + ( q( '[data-fieldmap-join-ask]', join() ).hidden ? 'bez pitanja' : 'pitanje' ) + '/' + ( q( '[data-fieldmap-join-pick]', join() ).hidden ? 'bez izbornika' : 'izbornik' );

	check( 'korak 3: tablice obaju izvora iz polla, bez pregleda proizvoda', '3/catalog,prices/0', active() + '/' + qa( '[data-fieldmap-source]', map ).map( ( s ) => s.dataset.fieldmapSource ).join( ',' ) + '/' + qa( '[data-wizard-preview]' ).length );
	check( 'svaki ključ kataloga u svom retku, povezani na vrhu', '17/sifra', qa( '[data-fieldmap-key]', section( 'catalog' ) ).length + '/' + qa( '[data-fieldmap-key]', section( 'catalog' ) )[ 0 ].cells[ 0 ].textContent.trim() );
	check( 'sporedni izvor: linija spajanja preko sifra, bez pitanja i izbornika, bez opcije Šifra', 'sifra/bez pitanja/bez izbornika/0', joinState() + '/' + qa( '[data-fieldmap-as] option[value="sku"]', section( 'prices' ) ).length );
	check( 'ključevi bez "@" (stanje, cijena), šalje se putanja', 'stanje/cijena/@stanje/0', tr( 'prices', '@stanje' ).cells[ 0 ].textContent.trim() + '/' + tr( 'prices', '@cijena' ).cells[ 0 ].textContent.trim() + '/' + tr( 'prices', '@stanje' ).dataset.fieldmapPath + '/' + qa( '[data-fieldmap-key] th', map ).filter( ( th ) => th.textContent.trim().startsWith( '@' ) ).length );
	check( 'jedinica u retku roditelja: masa "9,1 kg", bez retka masa/@uom', '9,1 kg/ne', tr( 'catalog', 'masa' ).cells[ 1 ].textContent.trim() + '/' + ( tr( 'catalog', 'masa/@uom' ) ? 'da' : 'ne' ) );
	check( 'Prema predlošku: slike s prefiksom na ključu slika', 'keep:images/Slike: slika, s pretvorbom (prvi oblik: prva je slika proizvoda, ostale galerija; uvoz fotografija dolazi kasnije) · prema predlošku', as( 'catalog', 'slika' ).value + '/' + as( 'catalog', 'slika' ).selectedOptions[ 0 ].textContent.trim() );

	// One key per choice: taken options are disabled in the other rows; Slika (when not kept) and Svojstvo are not; "Ne uvozi" always is free.
	check( 'zauzeto: Naziv i Kategorija 1 onemogućeni u drugim retcima, Ne uvozi slobodno', 'da/da/ne/ne', [ off( 'catalog', 'opis', 'name' ), off( 'catalog', 'opis', 'cat1' ), off( 'catalog', 'opis', '' ), off( 'catalog', 'naziv', 'name' ) ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) );
	check( 'stare Slike (prema predlošku) isključuju Sliku proizvoda i Galeriju', 'da/da', ( off( 'catalog', 'opis', 'image' ) ? 'da' : 'ne' ) + '/' + ( off( 'catalog', 'opis', 'gallery' ) ? 'da' : 'ne' ) );
	pick( 'catalog', 'slika', '' );
	pick( 'catalog', 'opis', 'image' );
	check( 'bez starih Slika: Slika proizvoda jednom ključu, Galerija slobodna', 'da/ne', ( off( 'catalog', 'model', 'image' ) ? 'da' : 'ne' ) + '/' + ( off( 'catalog', 'model', 'gallery' ) ? 'da' : 'ne' ) );
	pick( 'catalog', 'opis', '' );
	pick( 'catalog', 'slika', 'keep:images' );
	pick( 'catalog', 'boja', 'attribute' );
	check( 'Svojstvo ostaje slobodno i kad ga jedan ključ ima', 'ne', off( 'catalog', 'model', 'attribute' ) ? 'da' : 'ne' );
	pick( 'catalog', 'naziv', '' );
	check( 'oslobođen Naziv opet se može odabrati drugdje', 'ne', off( 'catalog', 'opis', 'name' ) ? 'da' : 'ne' );
	pick( 'catalog', 'naziv', 'name' );
	pick( 'catalog', 'boja', '' );

	// Settings under the select, only for a choice that needs them.
	check( 'postavke: razdvajač uz kategoriju, ništa uz naziv', 'cat1 cat2 cat3/', shown( 'catalog', 'podgrupa' ) + '/' + shown( 'catalog', 'naziv' ) );
	check( 'Zaliha na tekstu: "Na zalihi kad je" s vrijednostima predloška', 'stock/Ima*', shown( 'prices', '@stanje' ) + '/' + q( '[data-fieldmap-opt="stock"]', ex( 'prices', '@stanje' ) ).value );
	check( 'zauzeta Zaliha je onemogućena na @kolicina', 'da', off( 'prices', '@kolicina', 'stock' ) ? 'da' : 'ne' );
	check( 'Preporučena cijena se ne nudi; postojeća prema predlošku s napomenom i izborom PDV-a', '0/keep:msrp/da/msrp', qa( '[data-fieldmap-as] option[value="msrp"]', map ).length + '/' + as( 'prices', '@mpc' ).value + '/' + ( as( 'prices', '@mpc' ).selectedOptions[ 0 ].textContent.includes( 'ne utječe na prodajnu cijenu' ) ? 'da' : 'ne' ) + '/' + shown( 'prices', '@mpc' ) );

	// Search over 15 keys.
	const search = q( '[data-fieldmap-search]', section( 'catalog' ) );
	search.value = 'brend';
	fire( search, 'input' );
	const visible = qa( '[data-fieldmap-key]:not([hidden])', section( 'catalog' ) ).map( ( row ) => row.cells[ 0 ].textContent.trim() ).join( ',' );
	search.value = '';
	fire( search, 'input' );
	check( 'pretraživanje iznad tablice s više od 15 ključeva (cjenik ga nema)', 'brend/0/17', visible + '/' + qa( '[data-fieldmap-search]', section( 'prices' ) ).length + '/' + qa( '[data-fieldmap-key]:not([hidden])', section( 'catalog' ) ).length );

	// The brand's taxonomies (only when the shop has some): the switches send one setting and mark the
	// gear; WooCommerce's brands are on by default; a taxonomy mapped on its own is not switchable and
	// back, across sources.
	const brandWas = as( 'catalog', 'brend' ).value;
	pick( 'catalog', 'brend', 'brand' );
	const brandTax = q( '[data-fieldmap-setting="brand"]', ex( 'catalog', 'brend' ) );
	const freeRow = () => qa( '[data-fieldmap-key]', section( 'prices' ) ).find( ( row ) => '' === q( '[data-fieldmap-as]', row ).value );
	if ( brandTax ) {
		const boxes = qa( '[data-fieldmap-taxonomy]', brandTax );
		const hidden = q( '[data-fieldmap-opt="taxonomies"]', brandTax );
		const dflt = hidden.dataset.fieldmapDefault;
		const brandGear = () => ( q( '[data-fieldmap-gear]', tr( 'catalog', 'brend' ) ).classList.contains( 'is-active' ) ? 'da' : 'ne' );
		const on = () => boxes.filter( ( box ) => box.checked ).map( ( box ) => box.value ).join( ',' );
		const start = hidden.value + '/' + on() + '/' + brandGear();
		boxes.forEach( ( box ) => ( box.checked = false ) );
		fire( boxes[ 0 ], 'change' );
		const none = hidden.value + '/' + brandGear();
		boxes.forEach( ( box ) => ( box.checked = box.value === dflt ) );
		fire( boxes[ 0 ], 'change' );
		check( 'Brend: zadano WooCommerce brendovi, sve isključeno se šalje kao "," i označava zupčanik, vraćeno na zadano ne', dflt + '/' + dflt + '/ne|' + ( dflt ? ',/da' : '/ne' ) + '|' + dflt + '/ne', start + '|' + none + '|' + hidden.value + '/' + brandGear() );

		// A target the licence does not include (data-fieldmap-locked, as the server renders it) stays disabled after any sync.
		const lockedOpt = q( '[data-fieldmap-as] option[value^="tax:"]', tr( 'catalog', 'model' ) );
		const lockedBox = boxes.find( ( box ) => 'product_brand' !== box.value );
		if ( lockedOpt && lockedBox ) {
			lockedOpt.setAttribute( 'data-fieldmap-locked', '' );
			lockedBox.setAttribute( 'data-fieldmap-locked', '' );
			fire( boxes[ 0 ], 'change' );
			check( 'licenca: zaključana opcija i prekidač ostaju onemogućeni nakon promjene', 'da/da', ( lockedOpt.disabled ? 'da' : 'ne' ) + '/' + ( lockedBox.disabled ? 'da' : 'ne' ) );
			lockedOpt.removeAttribute( 'data-fieldmap-locked' );
			lockedBox.removeAttribute( 'data-fieldmap-locked' );
			fire( boxes[ 0 ], 'change' );
		}

		const other = boxes.find( ( box ) => 'product_brand' !== box.value );
		const row = freeRow();
		if ( other && row ) {
			const sel = q( '[data-fieldmap-as]', row );
			sel.value = 'tax:' + other.value;
			fire( sel, 'change' );
			const lockedBox = other.disabled;
			sel.value = '';
			fire( sel, 'change' );
			const freedBox = other.disabled;
			other.checked = true;
			fire( other, 'change' );
			const lockedOption = q( 'option[value="tax:' + other.value + '"]', sel ).disabled;
			const sent = hidden.value;
			other.checked = false;
			fire( other, 'change' );
			check( 'konflikt kroz izvore: zasebno mapirana taksonomija onemogućuje prekidač Brenda, uključen prekidač onemogućuje opciju u drugom izvoru', 'da/ne/da/' + [ dflt, other.value ].filter( Boolean ).join( ',' ) + '/ne', [ lockedBox, freedBox, lockedOption ].map( ( v ) => ( v ? 'da' : 'ne' ) ).join( '/' ) + '/' + sent + '/' + ( q( 'option[value="tax:' + other.value + '"]', sel ).disabled ? 'da' : 'ne' ) );
		}
	} else {
		console.log( '      preskočeno: trgovina nema taksonomija za Brend' );
	}
	pick( 'catalog', 'brend', brandWas );

	// Nastavi without changes: the samples are read again with read(), step 4.
	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	sent.unchanged = wiz.calls.at( -1 ).mapping;
	check( 'Nastavi bez izmjena: read() i korak 4', 'preview/4', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + active() );
	q( '[data-step="4"] [data-wizard="back"]' ).click();

	// Validation: one red sentence of what is missing, no request.
	let before = wiz.calls.length;
	pick( 'catalog', 'naziv', '' );
	pick( 'prices', '@cijena', '' );
	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	check( 'bez naziva i nabavne cijene: jedna rečenica, bez zahtjeva', 'Za nastavak odaberi još: naziv, nabavnu cijenu./0/3', error() + '/' + ( wiz.calls.length - before ) + '/' + active() );
	pick( 'catalog', 'naziv', 'name' );
	pick( 'prices', '@cijena', 'cost' );

	// A saved clash of the brand's taxonomy and its own mapping (forced here, the menus prevent it): one sentence, no request.
	const clashBox = q( '[data-fieldmap-setting="brand"] [data-fieldmap-taxonomy]:not([value="product_brand"])', ex( 'catalog', 'brend' ) );
	if ( clashBox && 'brand' === as( 'catalog', 'brend' ).value && freeRow() ) {
		const row = freeRow();
		const sel = q( '[data-fieldmap-as]', row );
		clashBox.checked = true;
		fire( clashBox, 'change' );
		sel.value = 'tax:' + clashBox.value;
		fire( sel, 'change' );
		before = wiz.calls.length;
		q( '[data-step="3"] [data-wizard="next"]' ).click();
		await settle();
		check( 'Brend i zasebno mapirana taksonomija: jedna rečenica, bez zahtjeva', 'da/0', ( error().includes( 'uključena je u postavkama Brenda i mapirana zasebno' ) ? 'da' : 'ne' ) + '/' + ( wiz.calls.length - before ) );
		sel.value = '';
		fire( sel, 'change' );
		clashBox.checked = false;
		fire( clashBox, 'change' );
	}

	// A new main sku looks for the join again: none for "opis" (the question), @sifra back for "sifra".
	pick( 'catalog', 'sifra', '' );
	pick( 'catalog', 'opis', 'sku' );
	await settle();
	check( 'nova šifra glavnog izvora: novo traženje, bez poklapanja pitanje i izbornik', 'join/-/pitanje/izbornik', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + joinState() );
	before = wiz.calls.length;
	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	check( 'Nastavi je blokiran dok nema ključa spajanja', 'Za nastavak odaberi još: ključ spajanja izvora prices./0', error() + '/' + ( wiz.calls.length - before ) );
	pick( 'catalog', 'opis', '' );
	pick( 'catalog', 'sifra', 'sku' );
	await settle();
	check( 'šifra natrag na sifra: spojeno preko sifra, izbornik skriven', 'sifra/bez pitanja/bez izbornika', joinState() );
	q( '[data-fieldmap-join-change]', join() ).click();
	check( '"Promijeni" otvara izbornik ključeva', 'sifra/bez pitanja/izbornik', joinState() );
	const joinSelect = q( '[data-fieldmap-join-select]', join() );
	const joinValue = joinSelect.value;
	joinSelect.value = [ ...joinSelect.options ].find( ( o ) => 'kolicina' === o.textContent ).value;
	fire( joinSelect, 'change' );
	check( '"Promijeni": novi ključ u liniji, izbornik se zatvara', 'kolicina/bez pitanja/bez izbornika', joinState() );
	joinSelect.value = joinValue;
	fire( joinSelect, 'change' );

	// Changes for the server: description, MPC without VAT, a separator, Težina and two attributes, Zaliha on the quantity.
	pick( 'catalog', 'opis', 'description' );
	pick( 'catalog', 'masa', 'weight' );
	pick( 'catalog', 'boja', 'attribute' );
	pick( 'catalog', 'model', 'attribute' );
	q( '[data-fieldmap-opt="split"]', ex( 'catalog', 'podgrupa' ) ).value = ' / ';
	q( '[data-fieldmap-vat]', ex( 'prices', '@mpc' ) ).value = '0';
	pick( 'prices', '@stanje', '' );
	pick( 'prices', '@kolicina', 'stock' );
	check( 'Zaliha prebačena: postavka uz novi ključ, ne uz stari', 'stock/', shown( 'prices', '@kolicina' ) + '/' + shown( 'prices', '@stanje' ) );
	const unit = qa( '[data-fieldmap-opt="unit"]', ex( 'catalog', 'masa' ) ).find( ( n ) => ! n.closest( '[data-fieldmap-setting][hidden]' ) );
	const gear = ( id, path ) => q( '[data-fieldmap-gear]', tr( id, path ) );
	const gearState = ( id, path ) => ( gear( id, path ).hidden ? 'bez' : 'zupčanik' ) + ( gear( id, path ).classList.contains( 'is-active' ) ? '+' : '' ) + '/' + ( ex( id, path ).hidden ? 'zatvoreno' : 'otvoreno' );
	check( 'Težina: jedinica iz ključa uom zadana, postavke zatvorene, zupčanik bez oznake', 'weight/key/zupčanik/zatvoreno', shown( 'catalog', 'masa' ) + '/' + ( unit ? unit.value : '-' ) + '/' + gearState( 'catalog', 'masa' ) );
	const vat = q( '[data-fieldmap-opt="vat"]', ex( 'prices', '@cijena' ) );
	vat.value = '1';
	fire( vat, 'change' );
	q( '[data-fieldmap-opt="rate"]', ex( 'prices', '@cijena' ) ).value = '13';
	check( 'Nabavna: PDV uključen otkriva stopu', 'cost,cost', shown( 'prices', '@cijena' ) );
	vat.value = '';
	fire( vat, 'change' );
	check( 'Nabavna bez PDV-a: stopa skrivena', 'cost', shown( 'prices', '@cijena' ) );

	// The plugin's dropdown over each select: groups, taken options disabled, picked by click or keys.
	const box = as( 'catalog', 'opis' ).closest( '[data-cbc-select]' );
	const key = ( node, name ) => node.dispatchEvent( new w.KeyboardEvent( 'keydown', { key: name, bubbles: true } ) );
	pick( 'catalog', 'opis', '' );
	q( '.dropdown__trigger', box ).click();
	const menu = [ box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren', qa( '.dropdown__group', box )[ 0 ].textContent, q( '[role="option"][data-value="name"]', box ).getAttribute( 'aria-disabled' ), q( '.search input', box ) ? 'traži' : '-' ].join( '/' );
	q( 'body' ).click();
	check( 'dropdown: skupine, zauzeto onemogućeno, pretraga, zatvara se klikom izvan', 'otvoren/Proizvod/true/traži/zatvoren', menu + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	q( '.dropdown__trigger', box ).click();
	q( '[role="option"][data-value="name"]', box ).click();
	const blocked = as( 'catalog', 'opis' ).value;
	q( '[role="option"][data-value="description"]', box ).click();
	check( 'dropdown: klik na zauzeto ne mijenja, klik na slobodno bira i mijenja oznaku', '/description/Opis/zatvoren', blocked + '/' + as( 'catalog', 'opis' ).value + '/' + q( '.dropdown__trigger span', box ).textContent + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	key( q( '.dropdown__trigger', box ), 'ArrowDown' );
	key( q( '.search input', box ), 'Home' );
	key( q( '.search input', box ), 'Enter' );
	check( 'dropdown tipkovnicom: strelica otvara, Home pa Enter bira prvu (Ne uvozi)', '/zatvoren', as( 'catalog', 'opis' ).value + '/' + ( box.classList.contains( 'is-open' ) ? 'otvoren' : 'zatvoren' ) );
	pick( 'catalog', 'opis', 'description' );
	const searchBox = q( '.search input', box );
	q( '.dropdown__trigger', box ).click();
	searchBox.value = 'tezin';
	fire( searchBox, 'input' );
	check( 'dropdown pretraga bez dijakritika: Težina, skupina bez pogodaka skrivena', 'weight/1', qa( '[role="option"]:not([hidden])', box ).map( ( li ) => li.dataset.value ).join( ',' ) + '/' + qa( '.dropdown__group:not([hidden])', box ).length );
	key( searchBox, 'Escape' );

	// The gear: only with settings, opens and closes them without changing them, marked when one is set.
	gear( 'catalog', 'masa' ).click();
	const opened = ex( 'catalog', 'masa' ).hidden ? 'zatvoreno' : 'otvoreno';
	unit.value = 'g';
	fire( unit, 'change' );
	gear( 'catalog', 'masa' ).click();
	check( 'zupčanik: otvara, zatvaranje čuva postavku, oznaka uz postavljeno; bez zupčanika uz opis', 'otvoreno/g/zupčanik+/zatvoreno/bez', opened + '/' + unit.value + '/' + gearState( 'catalog', 'masa' ) + '/' + ( gear( 'catalog', 'opis' ).hidden ? 'bez' : 'zupčanik' ) );
	unit.value = 'key';
	fire( unit, 'change' );

	// A rule that cannot be read: its closed row opens, the field is marked, nothing is sent.
	const rule = q( '[data-fieldmap-opt="map"]', ex( 'catalog', 'naziv' ) );
	before = wiz.calls.length;
	rule.value = 'bez jednakosti';
	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	check( 'neispravno pravilo u zatvorenim postavkama: red se otvara, polje označeno, bez zahtjeva', 'otvoreno/true/0/da', ( ex( 'catalog', 'naziv' ).hidden ? 'zatvoreno' : 'otvoreno' ) + '/' + rule.getAttribute( 'aria-invalid' ) + '/' + ( wiz.calls.length - before ) + '/' + ( error().includes( 'bez jednakosti' ) ? 'da' : 'ne' ) );
	rule.value = '';
	fire( rule, 'input' );
	gear( 'catalog', 'naziv' ).click();

	q( '[data-step="3"] [data-wizard="next"]' ).click();
	await settle();
	sent.changed = wiz.calls.at( -1 ).mapping;
	const read = JSON.parse( sent.changed || '{}' );
	check( 'poslane samo vidljive postavke: jedinica težine, PDV bez skrivene stope', 'key/-/', ( read.catalog.keys[ tr( 'catalog', 'masa' ).dataset.fieldmapKey ].unit || '-' ) + '/' + ( read.prices.keys[ tr( 'prices', '@cijena' ).dataset.fieldmapKey ].rate || '-' ) + '/' + read.prices.keys[ tr( 'prices', '@cijena' ).dataset.fieldmapKey ].vat );
	check( 'Nastavi: korak 4 sa stablom kategorija (korijen Računala)', 'preview/4/Računala', wiz.calls.at( -1 ).action.replace( 'cbc_wizard_', '' ) + '/' + active() + '/' + qa( '[data-cattree] tr[data-key]' ).map( ( row ) => ( row.textContent.includes( 'Računala' ) ? 'Računala' : row.textContent.trim() ) ).join( ',' ) );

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

	const sup = page( fx.page, [ 'admin.js', 'category-tree.js', 'field-map.js', 'sources.js', 'supplier.js' ], ( action ) => ( {
		cbc_supplier_sample: { token: fx.sample },
		cbc_wizard_poll: fx.spoll,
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
	check( 'status i token uzorka u formi', 'da/' + fx.sample, ( s( '[data-supplier-sample-status]' ).textContent.includes( 'Uzorak je učitan' ) ? 'da' : 'ne' ) + '/' + s( '[data-supplier-mapping-sample]' ).value );

	const dropped = srow( 'naziv' ).querySelector( '[data-fieldmap-dropped]' );
	spick( 'naziv', '' );
	check( 'odspojeni ključ: napomena da proizvodi zadržavaju staru vrijednost', 'vidljivo/' + 'Postojeći proizvodi zadržavaju staru vrijednost; polje se više ne ažurira.', ( dropped && ! dropped.hidden ? 'vidljivo' : 'skriveno' ) + '/' + dropped?.textContent.trim() );
	spick( 'brend', 'name' );
	check( 'Naziv na brend: u retku naziv onemogućen, napomena ostaje', 'da/vidljivo', ( srow( 'naziv' ).querySelector( 'option[value="name"]' ).disabled ? 'da' : 'ne' ) + '/' + ( dropped.hidden ? 'skriveno' : 'vidljivo' ) );
	spick( 'naziv', 'brand' );
	check( 'ponovno povezan ključ: napomena nestaje', 'skriveno', dropped.hidden ? 'skriveno' : 'vidljivo' );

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
