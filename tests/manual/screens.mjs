/**
 * Called by screens.sh: logs in as the temporary administrator and saves a full-page screenshot of
 * every admin screen in SCREENS (some after a click, e.g. an open dialog). A screen with `flow` clicks
 * through several steps and calls shot() for each; the wizard adds the supplier test-ui-snimka from a
 * public test feed without importing it, and screens.sh removes it again.
 *
 *   node screens.mjs <site-url> <output-dir>     (CBC_USER, CBC_PASS, PW_DIR from screens.sh)
 */
import { createRequire } from 'node:module';
import path from 'node:path';

const { chromium } = createRequire( path.join( process.env.PW_DIR, 'noop.js' ) )( 'playwright' );
const [ site, out ] = process.argv.slice( 2 );
const admin = site.replace( /\/$/, '' ) + '/wp-admin/';

const SCREENS = [
	{ name: '7a-dobavljaci', url: 'admin.php?page=connect-by-code' },
	{
		name: '7a-dobavljaci-brisanje',
		url: 'admin.php?page=connect-by-code',
		act: async ( page ) => {
			await page.locator( '[data-supplier-check]' ).first().check();
			await page.click( '[data-supplier-dialog="cbc-bulk-delete"]' );
		},
		viewport: true,
	},
	{
		name: '7b-carobnjak',
		url: 'admin.php?page=connect-by-code-new',
		flow: async ( page, shot ) => {
			await shot( '7b-1-izvor' );
			await page.check( 'input[name="template"][value="custom"]' );
			await page.fill( '#cbc-custom-name', 'Test UI snimka' );
			await page.fill( '#cbc-custom-url', 'https://fakestoreapi.com/products' );
			await shot( '7b-1-izvor-vlastiti' );
			await page.click( '[data-wizard="start"]' );
			await page.waitForSelector( '.step-2.is-active #cbc-probe-busy:not([hidden])' );
			await shot( '7b-2-proba-u-tijeku', true );
			await page.waitForSelector( '#cbc-probe-result .cbc-sample', { timeout: 120000 } );
			await shot( '7b-2-uzorak' );
			await page.click( '.step-2 [data-wizard="next"]' );
			await page.click( '.step-3 [data-wizard="next"]' );
			await page.waitForSelector( '#cbc-wizard-error:not([hidden])' );
			await shot( '7b-3-mapiranje-nedostaje-zaliha', true );
			const stock = page.locator( '#cbc-field-rows tr', { hasText: 'count' } ).locator( 'select' );
			await stock.selectOption( 'stock' );
			await page.click( '.step-3 [data-wizard="preview"]' );
			await page.waitForTimeout( 800 );
			await shot( '7b-3-mapiranje' );
			await page.click( '.step-3 [data-wizard="next"]' );
			await page.waitForSelector( '.step-4.is-active' );
			await page.fill( '#cbc-margin', '20' );
			await page.locator( '#cbc-category-rows select' ).first().selectOption( { index: 1 } );
			await page.locator( '#cbc-category-rows [data-margin]' ).nth( 1 ).fill( '35' );
			await shot( '7b-4-kategorije' );
			await page.click( '.step-4 [data-wizard="next"]' );
			await shot( '7b-5-sazetak' );
			await Promise.all( [ page.waitForURL( /page=connect-by-code(&|$)/ ), page.click( '[data-wizard="save"][data-run="0"]' ) ] );
			await page.waitForLoadState( 'networkidle' );
			await shot( '7b-6-dodan' );
		},
	},
];

const browser = await chromium.launch();
const page = await browser.newPage( { viewport: { width: 1440, height: 900 } } );
let failed = 0;

await page.goto( site.replace( /\/$/, '' ) + '/wp-login.php' );
await page.fill( '#user_login', process.env.CBC_USER );
await page.fill( '#user_pass', process.env.CBC_PASS );
await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );

page.on( 'pageerror', ( error ) => {
	failed++;
	console.log( `FAIL  JS greška: ${ error.message }` );
} );

for ( const screen of SCREENS ) {
	await page.goto( admin + screen.url, { waitUntil: 'networkidle' } );

	if ( screen.flow ) {
		await screen.flow( page, async ( name, viewport ) => {
			const file = path.join( out, name + '.png' );

			await page.waitForTimeout( 300 );
			await page.screenshot( { path: file, fullPage: ! viewport } );
			console.log( `OK    ${ file }` );
		} );
		continue;
	}

	if ( screen.act ) {
		await screen.act( page );
		await page.waitForTimeout( 300 );
	}

	const file = path.join( out, screen.name + '.png' );

	await page.screenshot( { path: file, fullPage: ! screen.viewport } );
	console.log( `OK    ${ file }` );
}

await browser.close();
process.exit( failed ? 1 : 0 );
