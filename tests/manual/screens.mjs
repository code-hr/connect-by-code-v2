/**
 * Called by screens.sh: logs in as the temporary administrator and saves a full-page screenshot of
 * every admin screen in SCREENS (some after a click, e.g. an open dialog).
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
