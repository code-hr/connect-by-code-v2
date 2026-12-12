#!/usr/bin/env bash
# Izgled admin ekrana bez snimki zaslona: mjeri položaj i izračunate stilove onoga što se vidi
# i uspoređuje dva mjerenja (npr. prije i poslije restrukture HTML-a/SCSS-a).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/layout/layout.sh capture <ime> [ekran…]
#   bash wp-content/plugins/connect-by-code/tests/manual/layout/layout.sh compare <prije> <poslije>
#
# Ekrani: suppliers logs wizard supplier license (zadano: svi). Širine 1440, 1280, 900 i 390 px.
# Bilježi se:
#   - texts:    svaki vidljivi tekst (položaj, boja, font) – ključ je tekst i redni broj pojave;
#   - controls: input/select/textarea/button/img/svg (položaj, rub, pozadina);
#   - boxes:    sve obojene kutije (pozadina, rub, radijus, sjena) kao skup;
#   - icons:    Dashicons glifovi i maske (glif, boja, veličina) kao skup;
#   - chrome:   WP okvir (#wpcontent, #adminmenuwrap, #wpadminbar, #wpfooter); tekst izbornika i trake je u texts;
#   - overlaps: susjedni elementi koji se presijecaju ili izlaze iz roditelja (korak 1 čarobnjaka).
# Ništa se ne snima i ništa se ne sprema u bazu, osim privremenog administratora (briše se u trap-u)
# i probnog nacrta čarobnjaka (transijent, briše se). Izlaz: $TMPDIR/cbc-layout/<ime>.json.
# Pokreće se iz Local "Site shell"-a, samo kad je wp_get_environment_type() === 'local'.

set -euo pipefail

PLUGIN="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
OUT="${TMPDIR:-/tmp}/cbc-layout"
PW_DIR="${XDG_CACHE_HOME:-$HOME/.cache}/cbc-screens"
PW_VERSION="1.64.1"
mkdir -p "$OUT"

wpc() { wp --path="$WP_ROOT" "$@"; }

JS="$(mktemp "${TMPDIR:-/tmp}/cbc-layout-XXXXXX").mjs"
trap 'rm -f "$JS"' EXIT

cat > "$JS" <<'NODE'
import { createRequire } from 'node:module';
import path from 'node:path';
import fs from 'node:fs';

const [ mode, ...args ] = process.argv.slice( 2 );
const OUT = process.env.CBC_OUT;

/* ---------- compare ---------- */
if ( 'compare' === mode ) {
	const [ a, b ] = args.map( ( n ) => JSON.parse( fs.readFileSync( path.join( OUT, n + '.json' ), 'utf8' ) ) );
	const tol = 0.5;
	const near = ( x, y ) => Math.abs( x - y ) <= tol;
	const rectSame = ( r, s ) => r && s && near( r.x, s.x ) && near( r.y, s.y ) && near( r.w, s.w ) && near( r.h, s.h );
	const report = {};
	let total = 0;

	for ( const state of Object.keys( a ) ) {
		const issues = [];
		const x = a[ state ];
		const y = b[ state ];

		if ( ! y ) {
			report[ state ] = [ 'stanje nedostaje u drugom mjerenju' ];
			total++;
			continue;
		}
		for ( const kind of [ 'texts', 'controls' ] ) {
			const keys = new Set( [ ...Object.keys( x[ kind ] ), ...Object.keys( y[ kind ] ) ] );
			for ( const k of keys ) {
				const p = x[ kind ][ k ];
				const q = y[ kind ][ k ];
				if ( ! p || ! q ) {
					issues.push( `${ kind } ${ p ? 'nestalo' : 'novo' }: ${ k }` );
					continue;
				}
				if ( ! rectSame( p.r, q.r ) ) {
					issues.push( `${ kind } pomak: ${ k } ${ JSON.stringify( p.r ) } → ${ JSON.stringify( q.r ) }` );
				}
				for ( const prop of Object.keys( p.s ) ) {
					if ( p.s[ prop ] !== q.s[ prop ] ) {
						issues.push( `${ kind } stil ${ prop }: ${ k } "${ p.s[ prop ] }" → "${ q.s[ prop ] }"` );
					}
				}
			}
		}
		for ( const kind of [ 'boxes', 'icons' ] ) {
			const left = [ ...x[ kind ] ];
			const right = [ ...y[ kind ] ];
			const sig = ( o ) => JSON.stringify( o.s );
			for ( let i = left.length - 1; i >= 0; i-- ) {
				const j = right.findIndex( ( o ) => sig( o ) === sig( left[ i ] ) && ( ! left[ i ].r || rectSame( o.r, left[ i ].r ) ) );
				if ( j >= 0 ) {
					right.splice( j, 1 );
					left.splice( i, 1 );
				}
			}
			left.forEach( ( o ) => issues.push( `${ kind } nestalo: ${ JSON.stringify( o ) }` ) );
			right.forEach( ( o ) => issues.push( `${ kind } novo: ${ JSON.stringify( o ) }` ) );
		}
		for ( const k of Object.keys( x.chrome ) ) {
			if ( JSON.stringify( x.chrome[ k ] ) !== JSON.stringify( y.chrome[ k ] ) ) {
				issues.push( `chrome ${ k }: ${ JSON.stringify( x.chrome[ k ] ) } → ${ JSON.stringify( y.chrome[ k ] ) }` );
			}
		}
		y.overlaps.forEach( ( o ) => issues.push( `preklapanje: ${ o }` ) );
		if ( issues.length ) {
			report[ state ] = issues;
			total += issues.length;
		}
	}
	for ( const state of Object.keys( b ) ) {
		if ( ! a[ state ] ) {
			report[ state ] = [ 'novo stanje (nema ga u prvom mjerenju)' ];
		}
	}
	fs.writeFileSync( path.join( OUT, `compare-${ args[ 0 ] }-${ args[ 1 ] }.json` ), JSON.stringify( report, null, 1 ) );
	for ( const [ state, issues ] of Object.entries( report ) ) {
		console.log( `FAIL  ${ state }: ${ issues.length }` );
		issues.slice( 0, 8 ).forEach( ( i ) => console.log( '      ' + i.slice( 0, 240 ) ) );
	}
	console.log( total ? `\nODSTUPANJA: ${ total } (cijeli popis: ${ path.join( OUT, `compare-${ args[ 0 ] }-${ args[ 1 ] }.json` ) })` : '\nSVE OK: izgled isti u svim stanjima.' );
	process.exit( total ? 1 : 0 );
}

/* ---------- capture ---------- */
const { chromium } = createRequire( path.join( process.env.PW_DIR, 'noop.js' ) )( 'playwright' );
const [ name, ...screens ] = args;
const site = process.env.CBC_SITE.replace( /\/$/, '' );
const wanted = screens.length ? screens : [ 'suppliers', 'logs', 'wizard', 'supplier', 'license' ];
const WIDTHS = [ 1440, 1280, 900, 390 ];
const browser = await chromium.launch();
const page = await browser.newPage( { viewport: { width: 1440, height: 900 } } );
const errors = [];
page.on( 'pageerror', ( e ) => errors.push( e.message ) );
page.on( 'console', ( m ) => 'error' === m.type() && errors.push( m.text() ) );

await page.goto( site + '/wp-login.php' );
await page.fill( '#user_login', process.env.CBC_USER );
await page.fill( '#user_pass', process.env.CBC_PASS );
await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );

const admin = ( query ) => site + '/wp-admin/admin.php?' + query;
const first = async ( selectors ) => {
	for ( const s of selectors ) {
		if ( await page.locator( s ).count() ) {
			return page.locator( s ).first();
		}
	}
	throw new Error( 'nijedan selektor: ' + selectors.join( ' | ' ) );
};
const pick = ( sel ) => page.evaluate( ( s ) => {
	const input = document.querySelector( s );
	input.checked = true;
	input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
}, sel );

function measure() {
	return page.evaluate( () => {
		const root = document.querySelector( '#wpbody-content' );
		const R = ( r ) => ( { x: Math.round( r.left * 2 ) / 2, y: Math.round( ( r.top + window.scrollY ) * 2 ) / 2, w: Math.round( r.width * 2 ) / 2, h: Math.round( r.height * 2 ) / 2 } );
		const visible = ( el ) => el.getClientRects().length > 0 && 'hidden' !== getComputedStyle( el ).visibility;
		const out = { texts: {}, controls: {}, boxes: [], icons: [], chrome: {}, overlaps: [] };
		const seen = {};
		const key = ( k ) => {
			seen[ k ] = ( seen[ k ] || 0 ) + 1;
			return `${ k } #${ seen[ k ] }`;
		};
		const scope = [ root, ...document.querySelectorAll( '#adminmenuwrap, #wpadminbar, body > dialog[open]' ) ];
		const done = new Set();

		for ( const base of scope ) {
			const walker = document.createTreeWalker( base, NodeFilter.SHOW_TEXT );
			let n;
			while ( ( n = walker.nextNode() ) ) {
				const text = n.textContent.replace( /\s+/g, ' ' ).trim();
				const el = n.parentElement;
				if ( ! text || done.has( n ) || ! visible( el ) || el.closest( 'script, style, template, noscript' ) ) {
					continue;
				}
				done.add( n );
				const range = document.createRange();
				range.selectNodeContents( n );
				const rect = range.getBoundingClientRect();
				if ( ! rect.width ) {
					continue;
				}
				const cs = getComputedStyle( el );
				out.texts[ key( 't:' + text.slice( 0, 60 ) ) ] = { r: R( rect ), s: { color: cs.color, size: cs.fontSize, weight: cs.fontWeight, family: cs.fontFamily.split( ',' )[ 0 ], line: cs.lineHeight, transform: cs.textTransform, spacing: cs.letterSpacing, decoration: cs.textDecorationLine, style: cs.fontStyle } };
			}
			for ( const el of [ ...( base === root ? [] : [ base ] ), ...base.querySelectorAll( '*' ) ] ) {
				if ( ! visible( el ) ) {
					continue;
				}
				const cs = getComputedStyle( el );
				const rect = el.getBoundingClientRect();
				const tag = el.tagName.toLowerCase();
				if ( [ 'input', 'select', 'textarea', 'button', 'img', 'svg' ].includes( tag ) ) {
					const id = tag + ':' + ( el.getAttribute( 'type' ) || '' ) + ':' + ( el.getAttribute( 'name' ) || el.getAttribute( 'aria-label' ) || el.getAttribute( 'alt' ) || ( /gravatar|avatar/.test( el.getAttribute( 'src' ) || '' ) ? 'avatar' : el.getAttribute( 'src' )?.split( '/' ).pop()?.split( '?' )[ 0 ] ) || el.textContent.trim().slice( 0, 30 ) );
					out.controls[ key( 'c:' + id ) ] = { r: R( rect ), s: { bg: cs.backgroundColor, border: cs.borderTopWidth + ' ' + cs.borderTopStyle + ' ' + cs.borderTopColor, radius: cs.borderTopLeftRadius, color: cs.color, shadow: cs.boxShadow, opacity: cs.opacity, appearance: cs.appearance } };
				}
				const painted = 'rgba(0, 0, 0, 0)' !== cs.backgroundColor || 'none' !== cs.backgroundImage || [ 'Top', 'Right', 'Bottom', 'Left' ].some( ( s ) => parseFloat( cs[ 'border' + s + 'Width' ] ) > 0 && 'none' !== cs[ 'border' + s + 'Style' ] ) || 'none' !== cs.boxShadow;
				if ( painted && rect.width > 0 && rect.height > 0 ) {
					const side = ( s ) => parseFloat( cs[ 'border' + s + 'Width' ] ) > 0 && 'none' !== cs[ 'border' + s + 'Style' ] ? cs[ 'border' + s + 'Width' ] + ' ' + cs[ 'border' + s + 'Color' ] : '';
					out.boxes.push( { r: R( rect ), s: { bg: cs.backgroundColor, img: 'none' === cs.backgroundImage ? '' : cs.backgroundImage.slice( 0, 60 ), b: [ 'Top', 'Right', 'Bottom', 'Left' ].map( side ).join( '|' ), radius: [ cs.borderTopLeftRadius, cs.borderBottomRightRadius ].join( ' ' ), shadow: cs.boxShadow, opacity: cs.opacity } } );
				}
				for ( const pseudo of [ '::before', '::after' ] ) {
					const ps = getComputedStyle( el, pseudo );
					const glyph = 'none' !== ps.content && 'normal' !== ps.content && ( /dashicons/.test( ps.fontFamily ) || 'none' !== ps.maskImage || 'none' !== ps.webkitMaskImage );
					if ( glyph ) {
						out.icons.push( { s: { content: ps.content, mask: ( 'none' !== ps.maskImage ? ps.maskImage : ps.webkitMaskImage || '' ).split( '/' ).pop().slice( 0, 40 ), color: /dashicons/.test( ps.fontFamily ) ? ps.color : ps.backgroundColor, size: /dashicons/.test( ps.fontFamily ) ? ps.fontSize : ps.width + 'x' + ps.height } } );
					}
				}
			}
		}
		for ( const sel of [ '#wpcontent', '#adminmenuwrap', '#wpadminbar', '#wpfooter', '#wpbody-content' ] ) {
			const el = document.querySelector( sel );
			if ( el ) {
				const cs = getComputedStyle( el );
				out.chrome[ sel ] = { r: R( el.getBoundingClientRect() ), display: cs.display, padding: cs.padding, bg: cs.backgroundColor };
			}
		}
		out.chrome.body = { bg: getComputedStyle( document.body ).backgroundColor };

		// Wizard step 1: in-flow siblings must not intersect, children must stay inside their parent.
		const step1 = document.querySelector( 'form [data-step="source"].is-active' );
		if ( step1 ) {
			const flow = ( el ) => ! [ 'absolute', 'fixed' ].includes( getComputedStyle( el ).position );
			const label = ( el ) => el.tagName.toLowerCase() + '.' + String( el.className ).trim().split( /\s+/ ).join( '.' ) + ' "' + el.textContent.trim().replace( /\s+/g, ' ' ).slice( 0, 24 ) + '"';
			const cut = ( a, b ) => a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1;
			const walk = ( parent ) => {
				const kids = [ ...parent.children ].filter( visible );
				const pr = parent.getBoundingClientRect();
				kids.forEach( ( kid, i ) => {
					const r = kid.getBoundingClientRect();
					if ( flow( kid ) && r.width > 0 && ( r.left < pr.left - 1 || r.right > pr.right + 1 || r.top < pr.top - 1 || r.bottom > pr.bottom + 1 ) ) {
						out.overlaps.push( 'izlazi iz roditelja: ' + label( kid ) );
					}
					kids.slice( i + 1 ).forEach( ( o ) => flow( kid ) && flow( o ) && cut( r, o.getBoundingClientRect() ) && out.overlaps.push( 'presijeca: ' + label( kid ) + ' × ' + label( o ) ) );
					if ( ! kid.children.length && kid.textContent.trim() && 'visible' === getComputedStyle( kid ).overflow && kid.clientWidth > 0 && ( kid.scrollWidth > kid.clientWidth + 1 || kid.scrollHeight > kid.clientHeight + 1 ) ) {
						out.overlaps.push( 'tekst izlazi: ' + label( kid ) );
					}
					walk( kid );
				} );
			};
			walk( step1 );
		}
		return out;
	} );
}

const result = {};
async function state( label, url, act ) {
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		if ( url ) {
			await page.goto( url );
		}
		if ( act ) {
			await act( width );
		}
		await page.waitForTimeout( 200 );
		result[ `${ label } @${ width }` ] = await measure();
	}
}

const dropdown = [ '[data-cbc-dropdown] [data-cbc-dropdown-trigger]' ];

if ( wanted.includes( 'suppliers' ) ) {
	const url = admin( 'page=connect-by-code' );
	await state( 'suppliers', url );
	await state( 'suppliers filtar otvoren', url, async () => ( await first( dropdown ) ).click() );
	await state( 'suppliers bulk', url, async () => page.locator( '[data-supplier-check]' ).first().check() );
	await state( 'suppliers dijalog brisanja', url, async () => {
		await page.locator( '[data-supplier-check]' ).first().check();
		await page.click( '[data-supplier-dialog="cbc-bulk-delete"]' );
	} );
}

if ( wanted.includes( 'logs' ) ) {
	await state( 'logs', admin( 'page=connect-by-code-logs' ) );
	await state( 'logs greške', admin( 'page=connect-by-code-logs&level=error' ) );
	await state( 'logs prazan filtar', admin( 'page=connect-by-code-logs&s=nema-takve-poruke-xyz' ) );
	await state( 'logs dobavljač otvoren', admin( 'page=connect-by-code-logs' ), async () => ( await first( dropdown ) ).click() );
}

if ( wanted.includes( 'license' ) ) {
	await state( 'license', admin( 'page=connect-by-code-license' ) );
	await state( 'license greška', admin( 'page=connect-by-code-license&cbc_new_key=1&cbc_error=invalid' ) );
	// An active and an expired license, rendered from made-up data (license-views.php).
	for ( const view of [ 'active', 'expired' ] ) {
		const html = fs.readFileSync( path.join( OUT, `license-${ view }.html` ), 'utf8' );
		const inject = async () => page.evaluate( ( h ) => {
			document.querySelector( '[data-cbc-root]' ).outerHTML = h;
		}, html );
		await state( `license ${ view }`, admin( 'page=connect-by-code-license' ), inject );
		if ( 'active' === view ) {
			await state( 'license ključ prikazan', admin( 'page=connect-by-code-license' ), async () => {
				await inject();
				await page.click( 'label[for$="key-reveal"]' );
			} );
		}
	}
}

if ( wanted.includes( 'supplier' ) ) {
	const id = process.env.CBC_SUPPLIER;
	for ( const tab of process.env.CBC_TABS.split( ',' ) ) {
		const label = 'overview' === tab ? 'summary' : tab;
		await state( `supplier ${ label }`, admin( `page=connect-by-code-supplier&supplier=${ id }&tab=${ tab }` ) );
	}
	await state( 'supplier settings dijalog', admin( `page=connect-by-code-supplier&supplier=${ id }&tab=settings` ), async () => page.click( '[data-cbc-confirm-title]' ) );
	await state( 'supplier connection spremljeno', admin( `page=connect-by-code-supplier&supplier=${ id }&tab=connection&cbc_saved=1` ) );
	await state( 'supplier connection prikaz', admin( `page=connect-by-code-supplier&supplier=${ id }&tab=connection` ), async () => page.locator( '[data-supplier-reveal]' ).first().click() );
	await state( 'supplier categories prazna pretraga', admin( `page=connect-by-code-supplier&supplier=${ id }&tab=categories` ), async () => page.fill( 'input[type="search"]', 'zzzz-nema' ) );
	await state( 'supplier categories pretraga', admin( `page=connect-by-code-supplier&supplier=${ id }&tab=categories` ), async () => page.fill( 'input[type="search"]', 'mon' ) );
}

if ( wanted.includes( 'wizard' ) ) {
	const url = admin( 'page=connect-by-code-new' );
	const open = fs.readFileSync( path.join( OUT, 'wizard-open.html' ), 'utf8' );
	const withOpen = async () => page.evaluate( ( html ) => {
		document.querySelector( 'form [data-step="source"]' ).outerHTML = html;
	}, open );
	await state( 'wizard 1 ništa', url );
	await state( 'wizard 1 vlastiti', url, async () => pick( 'input[name="cbc_source_mode"][value="custom"]' ) );
	await state( 'wizard 1 dostupni ništa', url, withOpen );
	await state( 'wizard 1 dostupni panel', url, async () => {
		await withOpen();
		await pick( 'input[name="cbc_source_mode"][value="template"]' );
	} );
	await state( 'wizard 1 dostupni odabran', url, async () => {
		await withOpen();
		await pick( 'input[name="cbc_source_mode"][value="template"]' );
		await pick( 'input[name="template"][value="test-layout"]' );
	} );

	// Steps after the first: one probe of a public JSON feed, then only clicks (nothing is saved).
	await page.setViewportSize( { width: 1440, height: 900 } );
	await page.goto( url );
	await pick( 'input[name="cbc_source_mode"][value="custom"]' );
	await page.fill( '#cbc-custom-name', 'Test layout' );
	await page.fill( '#cbc-custom-url', 'https://fakestoreapi.com/products' );
	await page.click( '[data-wizard="start"]' );
	await page.waitForSelector( '[data-step="connect"].is-active' );
	await page.waitForFunction( () => document.querySelector( '[data-sources-list] tr' ) && ! document.querySelector( '[data-cbc-connecting]:not([hidden])' ), null, { timeout: 120000 } );
	// The steps after the connection, by name (Wizard::steps(): brands only with its licence).
	const steps = await page.evaluate( () => [ ...new Set( [ ...document.querySelectorAll( 'form [data-step]' ) ].map( ( el ) => el.dataset.step ) ) ].filter( ( name ) => 'source' !== name ) );
	const go = async ( step ) => page.evaluate( ( n ) => {
		// The wizard keeps its state in memory; showing a panel is what show() does.
		document.querySelectorAll( '[data-step]' ).forEach( ( el ) => el.classList.toggle( 'is-active', el.dataset.step === n ) );
	}, step );
	for ( const [ i, step ] of steps.entries() ) {
		if ( 'categories' === step ) {
			// fakestoreapi has no stock field: map rating/count to stock so the mapping lets the wizard on.
			await page.locator( '[data-fieldmap-key]', { hasText: 'count' } ).locator( 'select' ).selectOption( 'stock' );
		}
		if ( 0 < i ) {
			await page.click( `[data-step="${ steps[ i - 1 ] }"] [data-wizard="next"]` );
			await page.waitForSelector( `[data-step="${ step }"].is-active` );
		}
		if ( 'categories' === step ) {
			await page.fill( '#cbc-margin', '20' );
		}
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await go( step );
			await page.waitForTimeout( 200 );
			result[ `wizard ${ step } @${ width }` ] = await measure();
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
	}
}

result.__errors = { texts: {}, controls: {}, boxes: [], icons: [], chrome: { errors: errors }, overlaps: [] };
fs.writeFileSync( path.join( OUT, name + '.json' ), JSON.stringify( result ) );
console.log( `${ Object.keys( result ).length - 1 } stanja → ${ path.join( OUT, name + '.json' ) }` );
if ( errors.length ) {
	console.log( 'JS greške: ' + errors.join( ' | ' ) );
}
await browser.close();
NODE

MODE="${1:-}"
shift || true

if [ "$MODE" = "compare" ]; then
	CBC_OUT="$OUT" node "$JS" compare "$@"
	exit $?
fi

if [ "$MODE" != "capture" ] || [ -z "${1:-}" ]; then
	echo "Uporaba: layout.sh capture <ime> [ekran…] | layout.sh compare <prije> <poslije>" >&2
	exit 2
fi

if [ "$(wpc eval 'echo wp_get_environment_type();')" != "local" ]; then
	echo "FAIL  mjeri se samo kad je okruženje 'local'." >&2
	exit 2
fi

if [ ! -d "$PW_DIR/node_modules/playwright" ]; then
	npm install --prefix "$PW_DIR" --no-audit --no-fund --silent "playwright@$PW_VERSION" >/dev/null
fi
"$PW_DIR/node_modules/.bin/playwright" install chromium >/dev/null

# A fixed name: the admin bar shows it, and its width must be the same in every capture.
LOGIN="cbc-layout-user"
wpc user delete "$LOGIN" --yes >/dev/null 2>&1 || true
CBC_PASS="$(openssl rand -base64 36 | tr -d '/+=\n')"
export CBC_PASS

cleanup() {
	rm -f "$JS"
	wpc user delete "$LOGIN" --yes >/dev/null 2>&1 || true
	# The probe draft of the wizard states (custom source "Test layout"); nothing else is written.
	wpc eval '
		global $wpdb;
		foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"\\_transient\\_cbc\\_wizard\\_%\"" ) as $name ) {
			$token = substr( $name, strlen( "_transient_" . ConnectByCode\Admin\Probe::DRAFT ) );
			$draft = get_transient( ConnectByCode\Admin\Probe::DRAFT . $token );
			if ( is_array( $draft ) && str_starts_with( (string) ( $draft["profile"]["id"] ?? "" ), "test-layout" ) ) {
				ConnectByCode\Admin\Probe::forget( $token, $draft );
				as_unschedule_all_actions( ConnectByCode\Admin\Probe::HOOK, array( $token ) );
			}
		}
	' >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

# Step 1 with templates still to add: the real source step template rendered with one extra template in memory.
CBC_OUT="$OUT" wpc eval '
	$cbc_templates = ConnectByCode\Admin\Wizard::templates() + array( "test-layout" => array( "id" => "test-layout", "name" => "Test Layout", "vars" => array( "url" => array( "label" => "URL", "secret" => true ) ), "sources" => array( array( "format" => "xml" ), array( "format" => "csv" ) ) ) );
	$cbc_list_url  = "#";
	ob_start();
	include CBC_PATH . "templates/wizard/step-source.php";
	file_put_contents( getenv( "CBC_OUT" ) . "/wizard-open.html", ob_get_clean() );
'

CBC_OUT="$OUT" wpc eval-file "$PLUGIN/tests/manual/layout/license-views.php"

SUPPLIER="$(wpc eval '$all = ConnectByCode\Profile\Profiles::all(); echo isset( $all["microline"] ) ? "microline" : (string) array_key_first( $all );')"
TABS="$(wpc eval 'echo implode( ",", ConnectByCode\Admin\Supplier_Page::TABS );')"
USER_ID="$(wpc user create "$LOGIN" "$LOGIN@example.invalid" --role=administrator --porcelain)"
wpc eval "wp_set_password( getenv( 'CBC_PASS' ), $USER_ID );"

CBC_OUT="$OUT" CBC_USER="$LOGIN" CBC_SITE="$(wpc option get siteurl)" CBC_SUPPLIER="$SUPPLIER" CBC_TABS="$TABS" PW_DIR="$PW_DIR" node "$JS" capture "$@"
