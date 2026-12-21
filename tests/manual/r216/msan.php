<?php
/**
 * 2.1.6 MSAN availability in the isolated WordPress of korak-r216-msan.sh, on copies of the MSAN lists a shop
 * already downloaded (as r15/msan.php; MSAN is never called). The Megabajt case: MSAN connected with
 * availability saved as "" (the old Hub's "Ne preuzimaj"), so no stock status ever followed MSAN. Then, while
 * MSAN is paused, the shop maps availability to Zaliha, resumes, and the price and stock pass writes:
 * 0 = out of stock, 1–4 = in stock, unknown / invalid / missing = the shop's stock stays. Levels are never
 * pieces; managed quantities (the shop's, another supplier's), locked products, drafts, content, photos,
 * categories and SKUs stay.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

const R216_API    = '/B2BService/HTTP/Product/';
const R216_CHOICE = array( '323', '1667199', '70109', '132' );

r15_route(
	static function ( string $host, string $path ): array {
		if ( 'b2b.msan.hr' !== $host || 1 !== preg_match( '#^' . preg_quote( R216_API, '#' ) . '(Get\w+)\.aspx$#', $path, $m ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:' . $m[1], is_file( R10_FEEDS . '/' . $m[1] . '.xml' ) ? R10_FEEDS . '/' . $m[1] . '.xml' : '' );
	},
	static fn( string $host, string $path ): bool => 'b2b.msan.hr' === $host && str_starts_with( $path, '/slike/' )
);

function r216_p12(): string {
	$key  = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	$cert = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'R216 SANDBOX' ), $key ), null, $key, 365 );
	openssl_pkcs12_export( $cert, $p12, $key, 'r216-pin' );

	return base64_encode( $p12 );
}

/** The price list as the test started, so each step edits from a known state. */
function r216_prices( array $levels, array $drop = array() ): void {
	$xml = (string) get_option( 'r216_pricelist' );

	foreach ( $drop as $code ) {
		$xml = (string) preg_replace( '#<Table>(?:(?!</Table>).)*?<ProductCode>' . preg_quote( $code, '#' ) . '</ProductCode>.*?</Table>#s', '', $xml, 1 );
	}

	foreach ( $levels as $code => $level ) {
		$xml = (string) preg_replace( '#(<ProductCode>' . preg_quote( (string) $code, '#' ) . '</ProductCode>(?:(?!</Table>).)*?<ProductAvailability>)[^<]*(</ProductAvailability>)#s', '${1}' . $level . '${2}', $xml, 1 );
	}

	file_put_contents( R10_FEEDS . '/GetProductsPriceList.xml', $xml );
}

/** The new price list through the regular price and stock pass only (no catalog refresh), then the shop's change run. */
function r216_offers(): void {
	r15_stale( 'msan' );
	Catalogs::queue_offers( r10_id( 'msan' ) );
	r10_jobs();
	r10_sync( 'msan' );
}

/** @return array<string, array<string, mixed>> SKU => what the shop shows. */
function r216_snap( array $links ): array {
	wp_cache_flush();
	$out = array();

	foreach ( $links as $sku => $id ) {
		$p           = wc_get_product( $id );
		$out[ $sku ] = array(
			'status'  => $p->get_status(),
			'stock'   => $p->get_stock_status(),
			'manage'  => $p->get_manage_stock(),
			'qty'     => $p->get_stock_quantity(),
			'name'    => $p->get_name(),
			'desc'    => md5( $p->get_description() . "\n" . $p->get_short_description() ),
			'sku'     => $p->get_sku(),
			'ean'     => $p->get_global_unique_id(),
			'price'   => $p->get_regular_price(),
			'image'   => (int) $p->get_image_id(),
			'gallery' => $p->get_gallery_image_ids(),
			'cats'    => $p->get_category_ids(),
			'weight'  => $p->get_weight(),
		);
	}

	return $out;
}

/** The wizard's "Spremi" (Wizard::save()), as the browser sends it; the JSON answer. */
function r216_wizard( array $fields ): array {
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', static fn () => static function (): void {
		throw new RuntimeException( 'r216-die' );
	} );

	if ( ! has_action( 'wp_ajax_cbc_save_supplier' ) ) {
		( new ConnectByCode\Admin\Wizard() )->register();
	}

	$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	wp_set_current_user( $admin ? (int) $admin[0]->ID : 0 );
	$_POST    = array(
		'action'       => 'cbc_save_supplier',
		'cbc_supplier' => 'msan',
		'nonce'        => wp_create_nonce( ConnectByCode\Admin\Wizard::NONCE ),
		'settings'     => wp_slash( (string) wp_json_encode( array( 'categories' => R216_CHOICE, 'woo' => array(), 'fields' => $fields, 'margins' => array() ) ) ),
	);
	$_REQUEST = $_POST;
	ob_start();

	try {
		do_action( 'wp_ajax_cbc_save_supplier' );
	} catch ( RuntimeException $done ) {
		unset( $done );
	}

	$_POST = $_REQUEST = array();

	return (array) json_decode( (string) ob_get_clean(), true );
}

/** @return array<string, mixed> The link row of an MSAN SKU. */
function r216_link( string $sku ): array {
	global $wpdb;

	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', 'msan', $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB
}

// --- 0. Shop rules for the test: every product of the choice is made, whatever its stock or photo. ---
$settings                  = (array) get_option( 'cbc_settings', array() );
$settings['skip_no_stock'] = false;
$settings['skip_no_image'] = false;
update_option( 'cbc_settings', $settings );

// --- 1. Connection, catalog, mapping with availability "" (Megabajt), first import. ---
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'msan', 'credentials' => array( 'cert_mode' => 'p12', 'p12' => r216_p12(), 'passphrase' => 'r216-pin' ) ) );
r10_jobs();
$view = r10_call( 'GET', '/v1/connections/msan/catalog' );

if ( 'ready' !== ( $view['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/msan/catalog' );
	r10_jobs();
	$view = r10_call( 'GET', '/v1/connections/msan/catalog' );
}

update_option( 'r216_pricelist', (string) file_get_contents( R10_FEEDS . '/GetProductsPriceList.xml' ), false );

// The third product of the choice was never in a price list (every product of the copy has a level): its
// catalog row has no level. A product that leaves a later list keeps its last level (the newer offer stays).
$choice = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND category_id IN (?, ?, ?, ?) ORDER BY sku', array_merge( array( r10_id( 'msan' ) ), R216_CHOICE ) );
Db::run( 'UPDATE {catalog_products} SET availability = NULL, available = 0, offer_fields = NULL, stock_state = NULL WHERE connection_id = ? AND sku = ?', array( r10_id( 'msan' ), (string) $choice[2] ) );
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r10_check( 'ready' === r10_catalog( 'msan' )['status'] && 'stock_status' === ( $suggest['availability'] ?? '' ), 'novo povezivanje: preporučeno Dostupnost → Status zalihe', wp_json_encode( array_intersect_key( $suggest, array( 'availability' => 1, 'price' => 1 ) ) ) );

$megabajt                 = $suggest;
$megabajt['availability'] = '';
$answer                   = r10_call( 'POST', '/v1/connections/msan/settings', array( 'categories' => R216_CHOICE, 'woo' => array(), 'fields' => $megabajt, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( 'msan', array( 'label' => 'MSAN', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R216_CHOICE ), 'catalog_categories' => 0, 'saved_at' => time(), 'import_quantity' => false ) );
Import::remember_content_fingerprint( 'msan', $megabajt, array() );
Import::start( 'msan' );
r10_imports();
$links = r15_links( 'msan' );
ksort( $links, SORT_STRING );
$skus = array_keys( $links );
r10_check( ! isset( $answer['error'] ) && count( $skus ) >= 12, 'Megabajt: MSAN s "Ne preuzimaj" za dostupnost, uvezen odabir', count( $skus ) . ' proizvoda ' . (string) ( $answer['error'] ?? '' ) );

[ $P0, $P1, $P2, $P3, $P4, $P5, $P6, $P7, $P8, $P9, $P10, $P11 ] = array_slice( $skus, 0, 12 );

// The shop over time: its own quantity, a lock, prices only, its own draft, another supplier with pieces.
$id = static fn( string $sku ): int => $links[ $sku ];
$p  = wc_get_product( $id( $P5 ) );
$p->set_manage_stock( true );
$p->set_stock_quantity( 5 );
$p->save();
update_post_meta( $id( $P6 ), Product_Writer::LOCKED, 'yes' );
update_post_meta( $id( $P7 ), Product_Writer::PRICES_ONLY, 'yes' );
wp_update_post( array( 'ID' => $id( $P10 ), 'post_status' => 'draft' ) );
$p = wc_get_product( $id( $P1 ) );
$p->set_description( 'TRGOVINA UREĐENO' );
$p->save();

global $wpdb;
// P2: the plugin hid it earlier for "Nema zalihe" (draft, reason stock). P4: published, the shop set it out of
// stock. P11: Connect wrote 4 pieces once for a supplier that no longer offers it (no other offer row).
wp_update_post( array( 'ID' => $id( $P2 ), 'post_status' => 'draft' ) );
$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::SOLD_OUT, 'hidden_status' => 'publish' ), array( 'supplier' => 'msan', 'sku' => $P2 ) ); // phpcs:ignore WordPress.DB
$p = wc_get_product( $id( $P4 ) );
$p->set_stock_status( 'outofstock' );
$p->save();
$p = wc_get_product( $id( $P11 ) );
$p->set_manage_stock( true );
$p->set_stock_quantity( 4 );
$p->update_meta_data( Product_Writer::STOCK_APPLIED, '4' );
$p->save();
Sources::save( 'test-q', array( 'label' => 'Q', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => 0, 'catalog_categories' => 0, 'saved_at' => time(), 'import_quantity' => true ) );

foreach ( array( array( $P8, 7, 99999.0 ), array( $P9, 3, 99999.0 ) ) as [ $sku, $qty, $cost ] ) {
	$wpdb->insert( Schema::products(), array( 'supplier' => 'test-q', 'sku' => 'Q-' . $sku, 'product_id' => $id( $sku ), 'hash' => 'x', 'offer_hash' => 'x', 'cost' => $cost, 'stock' => $qty, 'in_stock' => 1, 'on_request' => 0, 'owner' => 0, 'winner' => 0, 'category_path' => '' ) ); // phpcs:ignore WordPress.DB
	$p = wc_get_product( $id( $sku ) );
	$p->set_manage_stock( true );
	$p->set_stock_quantity( $qty );
	$p->update_meta_data( Product_Writer::STOCK_APPLIED, (string) $qty );
	$p->save();
}

// MSAN's levels from now on: 0, 2, gone from the list, 7, empty, 0 (managed 5), 0 locked, 0 prices only,
// 0 (another supplier has 7 pieces), 3 (another supplier, MSAN wins), 1 (shop's draft), 0.
r216_prices( array( $P0 => '0', $P1 => '2', $P3 => '7', $P4 => '', $P5 => '0', $P6 => '0', $P7 => '0', $P8 => '0', $P9 => '3', $P10 => '1', $P11 => '0' ), array( $P2 ) );
r15_stale( 'msan' );
r10_refresh( 'msan' );
r216_offers();
$before = r216_snap( $links );
$never  = count( array_filter( $skus, static fn( $s ) => null === r216_link( $s )['in_stock'] ) );
r10_check( count( $skus ) === $never && 'instock' === $before[ $P0 ]['stock'] && 'instock' === $before[ $P11 ]['stock'], 'Megabajt potvrđen: katalog i cjenik osvježeni, a nijedan status zalihe ne slijedi MSAN', "veza bez zalihe $never, $P0 {$before[ $P0 ]['stock']}" );

$cat = array_column( Db::rows( 'SELECT sku, availability, available FROM {catalog_products} WHERE connection_id = ? AND sku IN (?, ?, ?, ?)', array( r10_id( 'msan' ), $P2, $P3, $P4, $P9 ) ), null, 'sku' );
r10_check( null === $cat[ $P2 ]['availability'] && null === $cat[ $P3 ]['availability'] && null === $cat[ $P4 ]['availability'] && 3 === (int) $cat[ $P9 ]['availability'], 'katalog: bez retka cjenika, 7 i prazno = nepoznato (nije razina); 3 ostaje 3', wp_json_encode( $cat ) );

// --- 2. While MSAN is paused the shop maps availability to Zaliha through the wizard: nothing changes. ---
// As a migration leaves it: the mapping as the old Hub stored it (other key order, woo as {}), and a content
// fingerprint V1 computed from what its wizard sent, which is not the hub's stored form.
$hub    = ConnectByCode\Hub\Connections::find( 'msan' );
$prior  = (array) json_decode( (string) $hub['settings'], true );
$stored = $prior;
krsort( $stored['fields'] );
$stored['woo'] = new stdClass();
Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $stored ), r10_id( 'msan' ) ) );
update_option( 'cbc_content_fp_msan', md5( 'v1-wizard-form' ), false );

$paused = Slots::pause( 'msan', true );
$fixed  = $megabajt;
$fixed['availability'] = 'stock_status';
$answer = r216_wizard( $fixed );
r10_jobs(); // The status rules are recomputed locally (Stock_Recompute) while MSAN is paused.
$after  = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( 'msan' )['settings'], true );
r10_check( true === $paused && 'manual' === Slots::state( 'msan' ) && ! empty( $answer['success'] ) && 'stock_status' === ( $after['fields']['availability'] ?? '' ), 'pauza: Wizard::save() sprema mapiranje dostupnosti dok je MSAN pauziran (migrirana veza)', wp_json_encode( array( $answer['data']['message'] ?? '', $after['fields']['availability'] ?? null ) ) );
r10_check( 1 === (int) get_option( 'cbc_rewrite_offers_msan' ), 'promjena samo dostupnosti: posao cijena i zaliha, ne puni prepis sadržaja', (string) get_option( 'cbc_rewrite_offers_msan', '-' ) );

$other          = $after;
$other['fields']['model'] = 'name';
$moved          = $after;
$moved['woo']   = array( '1' => 5 );
r10_check( ! Import::stock_mapping_only( $prior, $other ) && ! Import::stock_mapping_only( $prior, $moved ) && ! Import::stock_mapping_only( $after, $after ), 'promjena drugog polja ili kategorija trgovine = cijelo prepisivanje; bez promjene zalihe nije posao zalihe' );

$hashes = $wpdb->get_col( $wpdb->prepare( 'SELECT hash FROM ' . Schema::products() . ' WHERE supplier = %s', 'msan' ) ); // phpcs:ignore WordPress.DB
r10_check( Import::needs_rewrite( 'msan' ) && ! in_array( '', $hashes, true ), 'prepisivanje samo cijena i zaliha: sadržaj veza ostaje (hash nije obrisan)' );
Import::start( 'msan' );
r10_imports();
r10_sync( 'msan' );
r10_check( r216_snap( $links ) === $before, 'pauza: uvoz ništa ne mijenja u trgovini' );

// --- 3. "Nastavi rad": the price and stock pass writes the statuses, nothing else. ---
[ $n0, $s0, $a0 ] = r15_counts();
Slots::pause( 'msan', false );
r10_imports();
r10_sync( 'msan' );
[ $n1, $s1, $a1 ] = r15_counts();
$after = r216_snap( $links );
$show  = static fn( string $s ): string => $s . ' ' . $after[ $s ]['status'] . '/' . $after[ $s ]['stock'] . ( $after[ $s ]['manage'] ? '/' . $after[ $s ]['qty'] : '' );
r15_info( 'nakon nastavka: ' . implode( ', ', array_map( $show, array_slice( $skus, 0, 12 ) ) ) . sprintf( '; novih %d, spremanja %d, privitaka %d', $n1 - $n0, $s1 - $s0, $a1 - $a0 ) );

r10_check( ! Import::needs_rewrite( 'msan' ), 'prepisivanje cijena i zaliha dovršeno' );
r10_check( 'outofstock' === $after[ $P0 ]['stock'] && ! $after[ $P0 ]['manage'], 'dostupnost 0 = nema na zalihi', $show( $P0 ) );
r10_check( $after[ $P11 ]['manage'] && 4 === $after[ $P11 ]['qty'] && 'instock' === $after[ $P11 ]['stock'] && 'publish' === $after[ $P11 ]['status'] && '4' === get_post_meta( $id( $P11 ), Product_Writer::STOCK_APPLIED, true ), 'zastarjela količina prethodnog dobavljača (4) ostaje: MSAN 0 je ne briše i ne skriva proizvod', $show( $P11 ) );
r10_check( 'draft' === $after[ $P0 ]['status'] && 'publish' === $before[ $P0 ]['status'], 'pravilo trgovine „Nema zalihe” (zadano: skica) vrijedi kao i prije', $show( $P0 ) );
r10_check( 'instock' === $after[ $P1 ]['stock'] && 'instock' === $after[ $P9 ]['stock'] && 'publish' === $after[ $P1 ]['status'], 'dostupnost 1–4 = na zalihi', $show( $P1 ) );
r10_check( $before[ $P2 ] === $after[ $P2 ] && $before[ $P3 ] === $after[ $P3 ] && $before[ $P4 ] === $after[ $P4 ] && null === r216_link( $P3 )['in_stock'], 'nepoznato (nema u cjeniku, 7, prazno): stanje trgovine ostaje', $show( $P2 ) . ', ' . $show( $P3 ) . ', ' . $show( $P4 ) );
r10_check( 'draft' === $after[ $P2 ]['status'] && Product_Writer::SOLD_OUT === r216_link( $P2 )['hidden'] && 'publish' === $after[ $P4 ]['status'] && 'outofstock' === $after[ $P4 ]['stock'], 'nepoznato: skriven zbog zalihe ostaje skriven (ne objavljuje se), objavljen bez zalihe ostaje objavljen (ne skriva se)', $show( $P2 ) . ', ' . $show( $P4 ) );
r10_check( $after[ $P5 ]['manage'] && 5 === $after[ $P5 ]['qty'] && 'instock' === $after[ $P5 ]['stock'] && 'publish' === $after[ $P5 ]['status'], 'količina trgovine (5) ostaje: razina nikad nije broj komada, status ne gazi količinu', $show( $P5 ) );
r10_check( $before[ $P6 ] === $after[ $P6 ], 'zaključan proizvod nepromijenjen', $show( $P6 ) );
r10_check( 'outofstock' === $after[ $P7 ]['stock'] && $before[ $P7 ]['desc'] === $after[ $P7 ]['desc'], '„samo cijene i zaliha”: zaliha upisana, sadržaj ne', $show( $P7 ) );
r10_check( $after[ $P8 ]['manage'] && 7 === $after[ $P8 ]['qty'] && 'instock' === $after[ $P8 ]['stock'] && 'publish' === $after[ $P8 ]['status'], 'više ponuda: MSAN 0, drugi dobavljač 7 kom. pobjeđuje, njegova količina ostaje', $show( $P8 ) );
r10_check( $after[ $P9 ]['manage'] && 3 === $after[ $P9 ]['qty'], 'više ponuda: MSAN (3) pobjeđuje, količina drugog dobavljača (3) ostaje', $show( $P9 ) . ', pobjednik ' . (int) r216_link( $P9 )['winner'] );
r10_check( 'draft' === $after[ $P10 ]['status'] && 'instock' === $after[ $P10 ]['stock'], 'skica trgovine ostaje skica', $show( $P10 ) );

// P9: before the mapping MSAN's stock was not known (not mapped), and no stock knowledge never wins over an
// offer with stock (2.1.7, every supplier), so the other supplier won; with level 3 MSAN wins on price.
r10_check( (string) $before[ $P9 ]['price'] !== (string) $after[ $P9 ]['price'] && 1 === (int) r216_link( $P9 )['winner'], 'više ponuda: bez mapirane zalihe MSAN nije pobjeđivao ponudu sa zalihom; s razinom 3 pobjeđuje i cijena slijedi njega', $before[ $P9 ]['price'] . ' → ' . $after[ $P9 ]['price'] );
$content = static fn( array $snap ): array => array_map( static fn( $r ) => array_diff_key( $r, array_flip( array( 'status', 'stock', 'manage', 'qty' ) ) ), array_diff_key( $snap, array( $P8 => 1, $P9 => 1 ) ) );
r10_check( $content( $before ) === $content( $after ) && 0 === $n1 - $n0 && 0 === $a1 - $a0, 'opisi (i ručno uređen), nazivi, SKU, EAN, cijene, fotografije, kategorije i težine nepromijenjeni; bez novih proizvoda i privitaka', wp_json_encode( array_keys( array_filter( $content( $after ), static fn( $r, $s ) => $content( $before )[ $s ] !== $r, ARRAY_FILTER_USE_BOTH ) ) ) );
r10_check( 'TRGOVINA UREĐENO' === wc_get_product( $id( $P1 ) )->get_description(), 'prepisivanje cijena i zaliha ne vraća opis dobavljača preko opisa trgovine' );

// --- 4. The regular price and stock pass, without a catalog refresh. ---
r216_prices( array( $P0 => 'x', $P1 => '0', $P3 => '4', $P4 => '1', $P5 => '2', $P6 => '0', $P7 => '0', $P8 => '0', $P9 => '3', $P10 => '1', $P11 => '' ), array( $P2 ) );
$refreshed = (string) Db::value( 'SELECT refreshed_at FROM {catalogs} WHERE connection_id = ?', array( r10_id( 'msan' ) ) );
r216_offers();
$now  = r216_snap( $links );
$show = static fn( string $s ): string => $s . ' ' . $now[ $s ]['status'] . '/' . $now[ $s ]['stock'] . ( $now[ $s ]['manage'] ? '/' . $now[ $s ]['qty'] : '' );
r10_check( (string) Db::value( 'SELECT refreshed_at FROM {catalogs} WHERE connection_id = ?', array( r10_id( 'msan' ) ) ) === $refreshed, 'samo cjenik (GetProductsPriceList), bez osvježavanja kataloga i bez GetProductsAvailability' );
r10_check( 'outofstock' === $now[ $P1 ]['stock'], 'raspored cijena i zaliha: 2 → 0 = nema na zalihi', $show( $P1 ) );
r10_check( 'instock' === $now[ $P3 ]['stock'] && 'instock' === $now[ $P4 ]['stock'] && 'instock' === $now[ $P2 ]['stock'], 'nepoznato → 4 i 1 = na zalihi; proizvod koji nije u cjeniku zadržava stanje', $show( $P3 ) . ', ' . $show( $P4 ) . ', ' . $show( $P2 ) );
r10_check( 'outofstock' === $now[ $P0 ]['stock'] && 0 === (int) r216_link( $P11 )['in_stock'], 'neispravno (x) i prazno nakon 0: ostaje zadnje poznato (nema na zalihi), ne pretpostavlja se', $show( $P0 ) . ', P11 veza ' . r216_link( $P11 )['in_stock'] );
r10_check( 4 === $now[ $P11 ]['qty'] && 'draft' === $now[ $P2 ]['status'], 'zastarjela količina i dalje ostaje; skriveni bez razine i dalje skriven', $show( $P11 ) . ', ' . $show( $P2 ) );
r10_check( 5 === $now[ $P5 ]['qty'] && $now[ $P5 ]['manage'], 'količina trgovine i dalje ostaje', $show( $P5 ) );
$req = r15_requests();
r10_check( ! isset( $req['api:GetProductsAvailability'] ) && 0 < ( $req['api:GetProductsPriceList'] ?? 0 ), 'nijedan poziv GetProductsAvailability; dostupnost dolazi iz cjenika', wp_json_encode( $req ) );

// --- 5. Same lists again: nothing saved. ---
$saved_ids = array();
add_action( 'woocommerce_update_product', static function ( $pid ) use ( &$saved_ids ) { $saved_ids[] = array_search( (int) $pid, $GLOBALS['r216_links'], true ); } );
$GLOBALS['r216_links'] = $links;
[ $n0, $s0 ] = r15_counts();
r15_stale( 'msan' );
r10_refresh( 'msan' );
r216_offers();
[ $n1, $s1 ] = r15_counts();
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && r216_snap( $links ) === $now, 'isti popisi ponovno: 0 spremanja', ( $s1 - $s0 ) . ' spremanja ' . wp_json_encode( $saved_ids ) );

// --- 6. Adapter and writer rules. ---
$offer = new ReflectionMethod( ConnectByCode\Hub\Suppliers\Msan_Catalog::class, 'offer' );
$offer->setAccessible( true );
$read  = array();

foreach ( array( '0', '4', ' 3 ', '5', '-1', '', 'x', '2.5' ) as $level ) {
	$read[ $level ] = $offer->invoke( null, array( 'ProductAvailability' => $level ) )['availability'];
}

r10_check( array( '0' => 0, '4' => 4, ' 3 ' => 3, '5' => null, '-1' => null, '' => null, 'x' => null, '2.5' => null ) === $read, 'MSAN razina samo 0–4 (specifikacija v1.90); izvan raspona nije razina', wp_json_encode( $read ) );

$known = new ReflectionMethod( Product_Writer::class, 'known' );
$known->setAccessible( true );
$new   = $known->invoke( null, array( 'quantity' => null, 'in_stock' => false, 'on_request' => false, 'unknown' => true ), null );
r10_check( array( 'quantity' => null, 'in_stock' => false, 'on_request' => false ) === $new, 'novi proizvod s nepoznatom razinom nije „na zalihi” (uz „preskoči bez zalihe” se ne stvara)', wp_json_encode( $new ) );

$pick = static fn( array $rows, string $rule ): string => (string) ConnectByCode\Import\Offers::pick( array_map( static fn( $r ) => (object) ( $r + array( 'sku' => 'S', 'stock' => null, 'on_request' => 0, 'winner' => 0 ) ), $rows ), $rule )->supplier;
$msan = array( 'supplier' => 'msan', 'cost' => 1.0, 'in_stock' => null );
$q    = array( 'supplier' => 'test-q', 'cost' => 99999.0, 'in_stock' => 1, 'stock' => 2 );
r10_check(
	'test-q' === $pick( array( $msan, $q ), ConnectByCode\Import\Offers::CHEAPEST ) && 'test-q' === $pick( array( $msan, $q ), ConnectByCode\Import\Offers::MOST_STOCK )
	&& 'msan' === $pick( array( array( 'in_stock' => 1 ) + $msan, $q ), ConnectByCode\Import\Offers::CHEAPEST )
	&& 'test-q' === $pick( array( array( 'supplier' => 'test-z' ) + $msan, $q ), ConnectByCode\Import\Offers::CHEAPEST ),
	'pobjednik: MSAN bez poznate razine nije potvrđena zaliha (pobjeđuje ponuda sa zalihom); s razinom 1–4 MSAN pobjeđuje cijenom; isto za svakog dobavljača bez poznate zalihe (2.1.7)'
);

$may    = new ReflectionMethod( Product_Writer::class, 'may_create' );
$may->setAccessible( true );
$writer = new Product_Writer( 'msan' );
$stock  = array( 'quantity' => null, 'in_stock' => true, 'on_request' => false );
r10_check(
	! $may->invoke( $writer, 'R216-NEW', array( 'fields' => array( 'name' => 'N' ), 'stock' => $stock ), true )
	&& ! $may->invoke( $writer, 'R216-NEW', array( 'fields' => array( 'name' => 'N', 'regular_price' => '0' ), 'stock' => $stock ), true )
	&& $may->invoke( $writer, 'R216-NEW', array( 'fields' => array( 'name' => 'N', 'regular_price' => '12.5' ), 'stock' => $stock ), true )
	&& ! $may->invoke( new Product_Writer( 'test-q' ), 'R216-NEW', array( 'fields' => array( 'name' => 'N' ), 'stock' => $stock ), true )
	&& ! $may->invoke( $writer, 'R216-NEW', array( 'fields' => array( 'regular_price' => '12.5' ), 'stock' => $stock ), true ),
	'novi proizvod bez valjane cijene (nema u cjeniku, 0) ili bez naziva se ne stvara, za svakog dobavljača (2.1.7); s cijenom i nazivom da'
);

r10_summary();
