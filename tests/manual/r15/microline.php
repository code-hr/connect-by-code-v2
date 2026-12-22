<?php
/**
 * R15 MICROLINE in the isolated WordPress of korak-r15-microline.sh: the whole path of a real MICROLINE
 * connection on copies of the files the shop already downloaded (ItemListAndData, PriceList) and of its
 * stored item details (ItemData). The supplier's API is never called: every *.ashx request is answered from
 * ./feeds in this process. Sandbox credentials are made up; the shop's credentials never enter the sandbox.
 * Photos: refused, unless R15_PHOTOS=1 (owner's approval), then only GET of /UploadedFilesmicpg/Images/ on
 * www.microline.hr leaves the sandbox. Every request is written to ./requests.log.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Activity;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Import;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';

const R15_API   = '/Microline.Screen.Report_Microline.Screen.Report.';
const R15_PHOTO = '/UploadedFilesmicpg/Images/';

// The selection of the test (a part of the shop's real selection): 3 + 2 + 1 categories, one without photos.
define( 'R15_CHOICE', array( 'ad', 'ad.100', 'ad.657', '3dt', '3dt.1102', 'alat' ) );

file_put_contents( R10_FEEDS . '/probe.xml', '<?xml version="1.0" encoding="utf-8"?><warning>Artikl ne postoji.</warning>' );

r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'www.microline.hr' !== $host || ! str_starts_with( $path, R15_API ) ) {
			return array( 'refused', '' );
		}

		$report = substr( $path, strlen( R15_API ), -5 );

		if ( in_array( $report, array( 'ItemListAndData', 'PriceList' ), true ) ) {
			return array( 'api:' . $report, R10_FEEDS . '/microline-' . $report . '.xml' );
		}

		// The login check asks for an item no catalog has: Microline answers with a warning.
		if ( 'ItemData' === $report && 'cbc-provjera-prijave' === ( $query['itemKey'] ?? '' ) ) {
			return array( 'api:ItemData', R10_FEEDS . '/probe.xml' );
		}

		return array( 'api:' . $report . '(artikl)', '' );
	},
	static fn( string $host, string $path ): bool => 'www.microline.hr' === $host && str_starts_with( $path, R15_PHOTO )
);

function r15_edit( string $report, callable $edit ): void {
	$file = R10_FEEDS . '/microline-' . $report . '.xml';
	file_put_contents( $file, $edit( (string) file_get_contents( $file ) ) );
}



$t0 = microtime( true );

// --- The shop's MICROLINE as it is: source, margins, stored item details (copies, no credentials). ---
$source = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/source.json' ), true );
$real   = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
// The shop's mapping as it is mapped again after 2.1.7: MICROLINE's recommendation, pieces and the -1 rule.
$real['fields'] = r15_restock_fields( (array) $real['fields'], array( 'stock_quantity', 'stock_status' ) );
update_option( 'cbc_margins', array( 'microline' => (array) json_decode( (string) file_get_contents( R10_FEEDS . '/margins.json' ), true ) ) );

foreach ( (array) json_decode( (string) file_get_contents( R10_FEEDS . '/items.json' ), true ) as $item ) {
	Db::run( 'INSERT INTO {supplier_items} (supplier, sku, specs, fetched_at, content) VALUES (?, ?, ?, ?, ?)', array( $item['supplier'], $item['sku'], $item['specs'], $item['fetched_at'], $item['content'] ) );
}

// --- 1. Connection: the wizard's call with made-up sandbox credentials; the check and first refresh. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => array( 'access' => 'login', 'customer_key' => 'R15SANDBOX', 'password' => 'sandbox-r15' ) ) );
$start = microtime( true );
$jobs  = r10_jobs();
$view  = r10_call( 'GET', '/v1/connections/microline/catalog' );

if ( 'ready' !== ( $view['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/microline/catalog' );
	$jobs = array_merge( $jobs, r10_jobs() );
}

$refresh = microtime( true ) - $start;
Schedule::save( r10_id( 'microline' ), 43200, 7200 ); // The shop's schedule (12 h / 2 h).
$cat     = r10_catalog( 'microline' );
$conn    = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'microline' ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === $conn['status'], 'povezivanje: provjera prijave prihvaćena (odgovor dobavljača iz testa)', wp_json_encode( $conn ) );
r10_check( 'ready' === $cat['status'] && (int) $cat['products'] > 5000, 'katalog iz spremljenih datoteka obrađen', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija, ' . $cat['brands'] . ' brendova' );
r15_info( sprintf( 'obrada kataloga (čitanje XML-a, cjenik, upis u lokalni indeks, polja): %.1f s; poslovi: %s', $refresh, implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) ) );
$req = r15_requests( $mark );
// Before a choice the wizard's sample asks for the details of 3 products (as the shop did when it connected).
r10_check( 1 === ( $req['api:ItemListAndData'] ?? 0 ) && 1 === ( $req['api:PriceList'] ?? 0 ) && ( $req['api:ItemData(artikl)'] ?? 0 ) <= 3, 'jedan zahtjev po izvoru; prije odabira samo primjer detalja za najviše 3 artikla', wp_json_encode( $req ) );

// --- 2. Fields of every source. ---
$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( r10_id( 'microline' ) ) ), 'n', 'source' );
r10_check( (int) ( $fields['katalog'] ?? 0 ) >= 20 && (int) ( $fields['cjenik'] ?? 0 ) >= 15 && (int) ( $fields['detalji'] ?? 0 ) >= 30, 'otkrivena polja sva tri izvora (Katalog, Cjenik, Detalji artikla)', wp_json_encode( $fields ) );
// What the wizard draws (wizard.js fieldGroups(): one group per source, its fields by `source`): the answer of
// the admin's catalog call, not only the registry.
$wizard = ConnectByCode\Suppliers\Catalog::get( 'microline' );
$shown  = is_array( $wizard ) ? array_count_values( array_map( static fn( $f ) => (string) ( $f['source'] ?? '' ), (array) ( $wizard['fields'] ?? array() ) ) ) : array();
$groups = is_array( $wizard ) ? array_column( (array) ( $wizard['sources'] ?? array() ), 'name', 'id' ) : array();
r10_check( isset( $groups['detalji'] ) && (int) ( $shown['detalji'] ?? 0 ) >= 30 && '' === (string) ( $wizard['itemFields'] ?? 'x' ), 'čarobnjak prikazuje skupinu „' . ( $groups['detalji'] ?? 'Detalji artikla' ) . '” s naučenim poljima, bez oznake učitavanja', wp_json_encode( $shown ) . ' itemFields=' . (string) ( $wizard['itemFields'] ?? '' ) );

// --- 3. Categories: hierarchy as the supplier gives it. ---
$tree = Db::rows( 'SELECT category_id, path, products FROM {catalog_categories} WHERE connection_id = ? AND category_id IN (?, ?)', array( r10_id( 'microline' ), 'ad', 'ad.100' ) );
$tree = array_column( $tree, 'path', 'category_id' );
r10_check( 'Adapteri i kontroleri' === ( $tree['ad'] ?? '' ) && str_starts_with( (string) ( $tree['ad.100'] ?? '' ), 'Adapteri i kontroleri ›' ), 'kategorije i potkategorije s punom putanjom', wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) );

// --- 4. The shop's mapping and rules, a part of its categories; the first import. ---
$rows     = r15_catalog_rows( 'microline' );
$choice   = array_filter( $rows, static fn( $r ) => in_array( $r['category_id'], R15_CHOICE, true ) );
r10_stored_fields( 'microline', (array) ( $real['fields'] ?? array() ) ); // The shop's mapping as stored before 2.1.8.
$answer   = r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => R15_CHOICE ) + array_intersect_key( $real, array_flip( array( 'woo', 'fields', 'intake' ) ) ) );
r10_jobs();
Sources::save( 'microline', array( 'categories' => count( R15_CHOICE ), 'saved_at' => time(), 'logo' => '' ) + $source );
r10_check( ! isset( $answer['error'] ), 'spremanje mapiranja, pravila i odabira (stvarne postavke trgovine, uži odabir)', (string) ( $answer['error'] ?? '' ) );

$settings = ConnectByCode\Settings\Settings::get();
$expect   = array_filter( $choice, static function ( $r ) use ( $settings ) {
	$content = (array) json_decode( (string) $r['content'], true );

	return (int) $r['available'] > 0 && ( ! $settings['skip_no_image'] || array() !== (array) ( $content['image'] ?? array() ) );
} );
$no_photo = count( array_filter( $choice, static fn( $r ) => array() === (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) ) );
r15_info( sprintf( 'odabir: %d proizvoda u %d kategorija; dostupno %d; bez fotografije u feedu %d; pravila: bez zalihe %s, bez fotografije %s', count( $choice ), count( R15_CHOICE ), count( array_filter( $choice, fn( $r ) => (int) $r['available'] > 0 ) ), $no_photo, $settings['skip_no_stock'] ? 'preskoči' : 'uvezi', $settings['skip_no_image'] ? 'preskoči' : 'uvezi' ) );

$mark  = r15_mark();
$start = microtime( true );
$q0    = $GLOBALS['wpdb']->num_queries;
$specs_before = count( as_get_scheduled_actions( array( 'hook' => 'cbc_hub_catalog_specs', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' ) );
Import::start( 'microline' );
$steps  = r10_imports();
$specs_after = count( as_get_scheduled_actions( array( 'hook' => 'cbc_hub_catalog_specs', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' ) );
$write  = microtime( true ) - $start;
$links  = r15_links( 'microline' );
$state  = (array) get_option( 'cbc_import_microline' );
$view = Import::view( 'microline' );
r15_info( sprintf( 'prvi uvoz u WooCommerce: %.1f s, %d koraka, %d SQL upita WordPressa; novih proizvoda %d; prikaz: stvoreno %d, ažurirano %d, preskočeno %d', $write, $steps, $GLOBALS['wpdb']->num_queries - $q0, r15_counts()[0], (int) ( $view['created'] ?? 0 ), (int) ( $view['updated'] ?? 0 ), (int) ( $view['skipped'] ?? 0 ) ) . '; stanje ' . wp_json_encode( array_intersect_key( (array) get_option( 'cbc_import_microline' ), array_flip( array( 'status', 'kind', 'total', 'done', 'created', 'updated', 'unchanged', 'skipped' ) ) ) ) . '; priča ' . wp_json_encode( Import::story( 'microline' ) ) );
r10_check( count( $links ) === count( $expect ) && array() === array_diff_key( $links, $expect ), 'uvezeni su točno dostupni proizvodi odabranih kategorija (bez zalihe i bez fotografije preskočeni)', count( $links ) . ' / očekivano ' . count( $expect ) );
r10_check( array() === array_diff_key( $links, $choice ), 'nijedan proizvod izvan odabranih kategorija' );
r10_check( array() === array_diff_key( r15_requests( $mark ), array( 'photo' => 1, 'photo-refused' => 1 ) ), 'uvoz ne zove API dobavljača', wp_json_encode( r15_requests( $mark ) ) );
r10_check( 0 === $specs_before && 1 === $specs_after, 'uvoz s novim proizvodima odmah stavlja u red jedan posao detalja (bez čekanja sljedećeg kataloga)', $specs_before . ' → ' . $specs_after );

// --- 5. One product as the shop sees it. ---
$sku     = (string) array_key_first( array_filter( $links, static fn( $id, $s ) => '' !== (string) $rows[ $s ]['ean'] && '' !== (string) Db::value( 'SELECT specs FROM {supplier_items} WHERE sku = ?', array( $s ) ), ARRAY_FILTER_USE_BOTH ) );
$row     = $rows[ $sku ];
$content = (array) json_decode( (string) $row['content'], true );
wp_cache_flush();
$p       = wc_get_product( $links[ $sku ] );
$terms   = wp_get_post_terms( $p->get_id(), 'product_cat' );
$path    = array();

foreach ( array_reverse( get_ancestors( $terms[0]->term_id, 'product_cat' ) ) as $up ) {
	$path[] = get_term( $up )->name;
}

$path[]  = $terms[0]->name;
$brands  = taxonomy_exists( 'product_brand' ) ? wp_get_post_terms( $p->get_id(), 'product_brand', array( 'fields' => 'names' ) ) : array();
$item    = (array) json_decode( (string) Db::value( 'SELECT specs FROM {supplier_items} WHERE sku = ?', array( $sku ) ), true );
$attrs   = array_map( static fn( $a ) => $a->get_name(), $p->get_attributes() );
$text    = $p->get_description();
$specs   = array_filter( array_map( static fn( $s ) => is_array( $s ) ? (string) ( $s[1] ?? '' ) : '', $item ) );
$shown   = array_filter( $specs, static fn( $name ) => in_array( $name, $attrs, true ) || str_contains( $text, esc_html( $name ) ) || str_contains( $text, $name ) );

r15_info( 'primjer ' . $sku . ': ' . $p->get_name() );
r10_check( $p->get_sku() === $sku && $p->get_name() === $row['name'], 'SKU i naziv iz kataloga', $p->get_sku() );
r10_check( $p->get_global_unique_id() === (string) $row['ean'], 'EAN u WooCommerce GTIN', $p->get_global_unique_id() . ' / ' . $row['ean'] );
r10_check( $sku === get_post_meta( $p->get_id(), '_cbc_origin', true ) || str_ends_with( (string) get_post_meta( $p->get_id(), '_cbc_origin', true ), '|' . $sku ), 'oznaka podrijetla (dobavljač i šifra)', (string) get_post_meta( $p->get_id(), '_cbc_origin', true ) );
r10_check( implode( ' › ', $path ) === Db::value( 'SELECT path FROM {catalog_categories} WHERE connection_id = ? AND category_id = ?', array( r10_id( 'microline' ), $row['category_id'] ) ), 'kategorija i nadkategorija u WooCommerceu kao kod dobavljača', implode( ' › ', $path ) );
r10_check( ! taxonomy_exists( 'product_brand' ) || array( $row['brand'] ) === $brands, 'brend', wp_json_encode( $brands, JSON_UNESCAPED_UNICODE ) . ' / ' . $row['brand'] );
r10_check( (float) $p->get_weight() === (float) ( $content['weight'] ?? 0 ) && (float) $p->get_length() === (float) ( $content['length'] ?? 0 ) && (float) $p->get_height() === (float) ( $content['height'] ?? 0 ), 'težina i dimenzije', $p->get_weight() . ' kg, ' . $p->get_length() . '×' . $p->get_width() . '×' . $p->get_height() );
r10_check( array() !== $specs && count( $shown ) === count( $specs ), 'specifikacije iz Detalja artikla u proizvodu', count( $shown ) . ' / ' . count( $specs ) . ' (atributa ' . count( $attrs ) . ')' );
r10_check( (float) $p->get_regular_price() > (float) $row['price'] && 'instock' === $p->get_stock_status(), 'cijena iz nabavne kroz marže, zaliha', 'nabavna ' . $row['price'] . ' → ' . $p->get_regular_price() . ', ' . $p->get_stock_status() );

// --- 6. Photos: only the mapped one, original in the media library. ---
$mark  = r15_mark();
$start = microtime( true );
$mem0  = memory_get_usage();
$runs  = r15_media();
$media = microtime( true ) - $start;
$peak  = memory_get_peak_usage();
$req   = r15_requests( $mark );
$want  = array();

foreach ( $links as $s => $id ) {
	foreach ( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) as $url ) {
		$want[ $url ] = true;
	}
}

r15_info( sprintf( 'fotografije: %d mapiranih adresa (%d jedinstvenih) za %d proizvoda; zahtjevi %s; %.1f s, %d krugova reda', array_sum( array_map( fn( $s ) => count( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) ), array_keys( $links ) ) ), count( $want ), count( $links ), wp_json_encode( $req ), $media, $runs ) );
$small = array_filter( array_keys( $want ), static fn( $u ) => str_contains( $u, '_300.' ) || str_ends_with( $u, '.gif' ) );
r10_check( ! isset( $req['api:ItemListAndData'] ) && count( $small ) === 0, 'traži se samo mapirana fotografija (visoka rezolucija), ne mala', count( $small ) . ' malih' );

if ( R15_PHOTOS || R15_FAKE ) {
	global $wpdb;
	$atts  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Product_Media::SOURCE ) ) );
	$sizes = 0;
	$files = array();

	foreach ( $atts as $att ) {
		$meta   = wp_get_attachment_metadata( $att );
		$sizes += count( (array) ( $meta['sizes'] ?? array() ) );
		$files[] = get_attached_file( $att );
	}

	$disk   = r15_files();
	// Files of our attachments and anything derived from them (WooCommerce's own placeholder sizes are not ours).
	$stems  = array_map( static fn( $f ) => preg_replace( '/\.\w+$/', '', basename( (string) $f ) ), $files );
	$ours   = array_filter( $disk, static function ( $f ) use ( $stems ) {
		foreach ( $stems as $stem ) {
			if ( str_starts_with( basename( $f ), $stem ) ) {
				return true;
			}
		}

		return false;
	} );
	$scaled = array_filter( $ours, static fn( $f ) => str_contains( basename( $f ), '-scaled' ) || preg_match( '/-\d+x\d+\.\w+$/', $f ) );
	$thumbs = array_filter( $links, static fn( $id ) => (int) get_post_thumbnail_id( $id ) > 0 );
	$bytes  = array_sum( array_map( 'filesize', array_filter( $files, 'is_file' ) ) );
	$disk_all = 0;
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( wp_upload_dir()['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$disk_all += $f->getSize();
	}
	r15_info( sprintf( 'preuzeto %d fotografija (%s), %.2f MB, %.1f s (%.2f s po fotografiji); memorija procesa prije %.1f MB, vrh %.1f MB; uploads ukupno %.2f MB', count( $atts ), R15_FAKE ? 'generirane slike, bez mreže' : 'iz privatne kopije stvarnih fotografija', $bytes / 1048576, $media, $media / max( 1, count( $atts ) ), $mem0 / 1048576, $peak / 1048576, $disk_all / 1048576 ) );

	r10_check( count( $atts ) === count( $want ) && count( $thumbs ) === count( $links ), 'jedan privitak po jedinstvenoj adresi, glavna fotografija svakog proizvoda', count( $atts ) . ' privitaka, ' . count( $thumbs ) . ' / ' . count( $links ) . ' proizvoda' );
	r10_check( 0 === $sizes && array() === $scaled && count( $ours ) === count( $atts ), 'samo original: bez dodatnih veličina i -scaled kopija', 'veličina ' . $sizes . ', datoteka ' . count( $ours ) . ' za ' . count( $atts ) . ' privitaka' );
	$one = (int) get_post_thumbnail_id( reset( $links ) );
	r10_check( 'attachment' === get_post_type( $one ) && '' !== (string) get_post_meta( $one, Product_Media::SHA, true ) && wp_get_attachment_url( $one ), 'nativni WordPress privitak (ID u _thumbnail_id), SHA-256 i adresa', (string) $one );
	$GLOBALS['r15_atts_count'] = count( $atts );
	update_option( 'r15_thumbs', array_combine( array_values( $links ), array_map( 'get_post_thumbnail_id', array_values( $links ) ) ), false );
} else {
	r10_check( (int) ( $req['photo-refused'] ?? 0 ) >= 1, 'bez odobrenja nijedna fotografija ne izlazi iz testa (zahtjevi odbijeni u testu)', wp_json_encode( $req ) );
	r10_check( 0 === r15_counts()[2], 'neuspjelo preuzimanje ne stvara privitak' );
}

// --- 7. Statuses and counters as the admin shows them. ---
Activity::forget();
$admin = array_values( array_filter( Imports::rows(), static fn( $r ) => 'microline' === $r['id'] ) )[0] ?? array();
r10_check( count( $links ) === $admin['products'] && (int) $cat['products'] === $admin['catalog']['products'] && count( $choice ) === $admin['catalog']['selected'], 'brojači: u trgovini / katalog dobavljača / u odabiru', $admin['products'] . ' / ' . $admin['catalog']['products'] . ' / ' . $admin['catalog']['selected'] );
r15_info( 'oznaka: ' . $admin['status']['label'] . ' — ' . str_replace( "\n", ' | ', (string) $admin['status']['title'] ) . '; aktivnosti: ' . wp_json_encode( array_column( $admin['activity'], 'label' ), JSON_UNESCAPED_UNICODE ) );
$log = array_column( r10_log( 'microline', 0 ), 'event' );
r15_info( 'log: ' . implode( ', ', array_unique( $log ) ) );
r10_check( in_array( 'connection.ok', $log, true ) && in_array( 'catalog.ok', $log, true ), 'log: povezivanje i katalog' );

// --- 8. The same data again: nothing is saved, no photo is fetched. ---
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'microline' );
$start = microtime( true );
r10_refresh( 'microline' );
Catalogs::queue_offers( r10_id( 'microline' ) );
r10_jobs();
r10_sync( 'microline' );
r15_media();
$again = microtime( true ) - $start;
[ $n1, $s1, $a1 ] = r15_counts();
$req = r15_requests( $mark );
r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0, 'ponovna sinkronizacija istih datoteka: 0 novih, 0 spremanja, 0 privitaka', sprintf( '%d / %d / %d; %.1f s', $n1 - $n0, $s1 - $s0, $a1 - $a0, $again ) );
r10_check( ! isset( $req['photo'] ) && ! isset( $req['photo-cache'] ) && ! isset( $req['photo-refused'] ) && ! isset( $req['api:ItemData(artikl)'] ), 'bez zahtjeva za fotografije i detalje', wp_json_encode( $req ) );

// --- 9. Controlled copies: two prices and one stock change in the selection, one price outside it. ---
$pick    = array_slice( array_keys( $links ), 0, 3 );
$outside = (string) array_key_first( array_filter( $rows, static fn( $r ) => ! in_array( $r['category_id'], R15_CHOICE, true ) && (int) $r['available'] > 0 ) );
r15_edit(
	'PriceList',
	static function ( string $xml ) use ( $pick, $outside ): string {
		foreach ( array( $pick[0], $pick[1], $outside ) as $key ) {
			$xml = (string) preg_replace_callback( '/(<item [^>]*key="' . preg_quote( $key, '/' ) . '"[^>]* sp=")([0-9.]+)"/', static fn( $m ) => $m[1] . number_format( (float) $m[2] + 1.11, 2, '.', '' ) . '"', $xml, 1 );
		}

		return (string) preg_replace( '/(<item [^>]*key="' . preg_quote( $pick[2], '/' ) . '"[^>]* quantityAvailable=")(\d+)"/', '${1}1"', $xml, 1 );
	}
);
$before = array_map( static fn( $s ) => wc_get_product( $links[ $s ] )->get_regular_price(), $pick );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'microline' );
$start = microtime( true );
Catalogs::queue_offers( r10_id( 'microline' ) );
r10_jobs();
r10_sync( 'microline' );
r15_media();
$offers = microtime( true ) - $start;
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$after = array_map( static fn( $s ) => wc_get_product( $links[ $s ] )->get_regular_price(), $pick );
r10_check( $after[0] !== $before[0] && $after[1] !== $before[1] && $after[2] === $before[2], 'promijenjene cijene upisane', wp_json_encode( array( $before, $after ) ) );
r10_check( 0 === $n1 - $n0 && $s1 - $s0 <= 3 && 0 === $a1 - $a0, 'cjenik: spremljeni samo promijenjeni proizvodi odabira (proizvod izvan odabira ne)', sprintf( 'spremanja %d, %.1f s, zahtjevi %s', $s1 - $s0, $offers, wp_json_encode( r15_requests( $mark ) ) ) );

// --- 10. Controlled catalog copy: one name changes; the photo is not fetched again. ---
$renamed = $pick[0];
r15_edit( 'ItemListAndData', static fn( string $xml ): string => (string) preg_replace( '/(<key>' . preg_quote( $renamed, '/' ) . '<\/key><name><!\[CDATA\[)/', '${1}R15 ', $xml, 1 ) );
[ $n0, $s0, $a0 ] = r15_counts();
$mark = r15_mark();
r15_stale( 'microline' );
r10_refresh( 'microline' );
r10_jobs();
r10_sync( 'microline' );
r15_media();
[ $n1, $s1, $a1 ] = r15_counts();
wp_cache_flush();
$req = r15_requests( $mark );
r10_check( str_starts_with( wc_get_product( $links[ $renamed ] )->get_name(), 'R15 ' ) && $s1 - $s0 >= 1 && $s1 - $s0 <= 2, 'katalog: promijenjen naziv upisan, ostali nespremljeni', 'spremanja ' . ( $s1 - $s0 ) );
// Without approved photos the product still misses its photo, so a content write asks for it once more.
r10_check( ! isset( $req['photo'] ) && ! isset( $req['photo-cache'] ) && ( $req['photo-refused'] ?? 0 ) <= ( R15_PHOTOS || R15_FAKE ? 0 : 1 ), 'promjena sadržaja bez promjene fotografije ne preuzima fotografiju ponovno', wp_json_encode( $req ) );

// --- 11. Selection grows by one category: only its products are added. ---
$add     = 'ad.546';
$added   = array_filter( $rows, static fn( $r ) => $add === $r['category_id'] && (int) $r['available'] > 0 && array() !== (array) ( json_decode( (string) $r['content'], true )['image'] ?? array() ) );
$n_links = count( r15_links( 'microline' ) );
r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array_merge( R15_CHOICE, array( $add ) ) ) + array_intersect_key( $real, array_flip( array( 'woo', 'fields', 'intake' ) ) ) );
r10_jobs();
r10_sync( 'microline' );
r10_imports();
$grown = r15_links( 'microline' );
$mark  = r15_mark();
r15_media();
if ( R15_PHOTOS || R15_FAKE ) {
	$new_thumbs = array_filter( array_diff_key( $grown, $links ), static fn( $id ) => (int) get_post_thumbnail_id( $id ) > 0 );
	r10_check( count( $new_thumbs ) === count( $added ), 'dodana kategorija: fotografije samo njezinih proizvoda', wp_json_encode( r15_requests( $mark ) ) );
	update_option( 'r15_thumbs', array_combine( array_values( $grown ), array_map( 'get_post_thumbnail_id', array_values( $grown ) ) ), false );
	$total_atts = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = %s", Product_Media::SOURCE ) );
	$urls       = array();
	foreach ( $grown as $s => $id ) {
		foreach ( (array) ( json_decode( (string) $rows[ $s ]['content'], true )['image'] ?? array() ) as $u ) {
			$urls[ $u ] = true;
		}
	}
	r10_check( $total_atts === count( $urls ), 'bez duplikata: privitaka koliko jedinstvenih adresa', $total_atts . ' / ' . count( $urls ) );
}
r10_check( count( $grown ) - $n_links === count( $added ) && array() === array_diff_key( array_diff_key( $grown, $links ), $added ), 'dodana kategorija: uvezeni samo njezini dostupni proizvodi', ( count( $grown ) - $n_links ) . ' / ' . count( $added ) );

// --- 12. Automatic sync: the schedule's next runs on the installation's grid. ---
r10_jobs();
r10_imports();
$times = Schedule::view( Db::row( 'SELECT * FROM {connections} WHERE supplier = ?', array( 'microline' ) ) );
Schedule::run();
$next = (int) as_next_scheduled_action( 'cbc_hub_schedule', array(), Import::GROUP );
r15_info( sprintf( 'raspored: katalog svakih %d h, cijene svakih %d h; sljedeći katalog %s, sljedeće cijene %s; provjera rasporeda %s', $times['catalog_every'] / 3600, $times['offers_every'] / 3600, gmdate( 'H:i', (int) $times['next_catalog'] ), gmdate( 'H:i', (int) $times['next_offers'] ), $next ? gmdate( 'H:i', $next ) : '-' ) );
r10_check( $next > time() && abs( $next - min( (int) $times['next_catalog'], (int) $times['next_offers'] ) ) <= 120, 'automatika: sljedeća provjera zakazana na prvi rok (UTC)', gmdate( 'H:i:s', $next ) );

// --- 13. Item details only for what the shop shows with Microline's content. ---
$asked = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$asked ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), 'ItemData.ashx' ) && 'cbc-provjera-prijave' !== ( $query['itemKey'] ?? '' ) ) {
			$asked[] = (string) ( $query['itemKey'] ?? '' );
		}

		return $pre;
	},
	1,
	3
);
$linked   = r15_links( 'microline' );
$locked   = (string) array_keys( $linked )[0];
$priced   = (string) array_keys( $linked )[1];
$kept_sku = (string) array_key_first( array_filter( $linked, static fn( $id, $s ) => ! in_array( (string) $s, array( $locked, $priced ), true ) && '' !== (string) Db::value( 'SELECT specs FROM {supplier_items} WHERE supplier = ? AND sku = ?', array( 'microline', (string) $s ) ), ARRAY_FILTER_USE_BOTH ) );
$kept     = (string) Db::value( 'SELECT specs FROM {supplier_items} WHERE supplier = ? AND sku = ?', array( 'microline', $kept_sku ) );
update_post_meta( $linked[ $locked ], '_cbc_locked', 'yes' );
update_post_meta( $linked[ $priced ], '_cbc_prices_only', 'yes' );
$all_rows = r15_catalog_rows( 'microline' );
$unused   = array_keys( array_diff_key( array_filter( $all_rows, static fn( $r ) => in_array( $r['category_id'], array_merge( R15_CHOICE, array( $add ) ), true ) ), $linked ) );
Db::run( 'UPDATE {supplier_items} SET fetched_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE supplier = ?', array( 'microline' ) ); // Past 30 days and the spread.
Db::run( 'UPDATE {calls} SET allowed_at = 0, lease_until = 0, attempt_at = 0' );
ConnectByCode\Hub\Queue::push( 'catalog_specs', array( 'connection' => r10_id( 'microline' ) ) );
r10_jobs( 6 );
$allowed = array_diff( array_map( 'strval', array_keys( $linked ) ), array( $locked, $priced ) );
r15_info( sprintf( 'detalji: zatraženo %d artikala; u odabiru bez proizvoda u trgovini %d, zaključan 1, samo cijene 1', count( array_unique( $asked ) ), count( $unused ) ) );
r10_check( array() !== $asked && array() === array_diff( $asked, $allowed ), 'detalji samo za proizvode u trgovini s Microlineovim sadržajem', count( array_diff( $asked, $allowed ) ) . ' izvan' );
r10_check( ! in_array( $locked, $asked, true ) && ! in_array( $priced, $asked, true ) && array() === array_intersect( $asked, $unused ), 'bez detalja za zaključan proizvod, „samo cijene” i preskočene artikle odabira', '' );
r10_check( '' !== $kept && $kept === (string) Db::value( 'SELECT specs FROM {supplier_items} WHERE supplier = ? AND sku = ?', array( 'microline', $kept_sku ) ), 'neuspio zahtjev zadržava prije spremljene detalje', $kept_sku );

// Prices and stock, then a mapping without specifications or details: no item is asked.
$asked = array();
Catalogs::queue_offers( r10_id( 'microline' ) );
r10_jobs( 6 );
r10_check( array() === $asked, 'cjenik ne traži detalje', count( $asked ) . ' zahtjeva' );
$settings = (array) json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE supplier = ?', array( 'microline' ) ), true );
$settings['fields'] = array_filter( (array) $settings['fields'], static fn( $target, $key ) => 'specs' !== $key && 'specifications' !== $target, ARRAY_FILTER_USE_BOTH );
unset( $settings['details'] );
Db::run( 'UPDATE {connections} SET settings = ? WHERE supplier = ?', array( wp_json_encode( $settings ), 'microline' ) );
ConnectByCode\Hub\Queue::push( 'catalog_specs', array( 'connection' => r10_id( 'microline' ) ) );
r10_jobs( 6 );
r10_check( array() === $asked, 'bez mapiranih specifikacija i detalja posao detalja ne zove dobavljača', count( $asked ) . ' zahtjeva' );

// --- 14. Details are asked again after 30 days, spread over the next week; new items never starve the old. ---
$settings['fields']['specs'] = 'specifications';
Db::run( 'UPDATE {connections} SET settings = ? WHERE supplier = ?', array( wp_json_encode( $settings ), 'microline' ) );
$asked = array();
Db::run( 'UPDATE {supplier_items} SET fetched_at = UTC_TIMESTAMP() - INTERVAL 29 DAY WHERE supplier = ?', array( 'microline' ) );
Db::run( 'UPDATE {calls} SET allowed_at = 0, lease_until = 0, attempt_at = 0' );
ConnectByCode\Hub\Queue::push( 'catalog_specs', array( 'connection' => r10_id( 'microline' ) ) );
r10_jobs( 6 );
r10_check( array() === $asked, 'detalji stari 29 dana se ne traže ponovno', count( $asked ) . ' zahtjeva' );

$skus  = array_map( static fn( $i ) => 'T' . $i, range( 1, 2000 ) );
$ages  = array_map( static fn( $sku ) => ConnectByCode\Hub\Catalog\Details::age( 'microline', $sku ), $skus );
$days  = count( array_unique( array_map( static fn( $age ) => intdiv( $age, DAY_IN_SECONDS ), $ages ) ) );
r10_check( min( $ages ) >= 30 * DAY_IN_SECONDS && max( $ages ) < 37 * DAY_IN_SECONDS && 7 === $days && ConnectByCode\Hub\Catalog\Details::age( 'microline', 'T1' ) === ConnectByCode\Hub\Catalog\Details::age( 'microline', 'T1' ), 'rok detalja 30 dana, stabilno raspoređen po artiklu kroz sljedećih 7 dana', $days . ' dana, ' . intdiv( min( $ages ), DAY_IN_SECONDS ) . '–' . intdiv( max( $ages ), DAY_IN_SECONDS ) );

$fetched = array();
foreach ( $skus as $i => $sku ) {
	$fetched[ $sku ] = $i < 1000 ? 0 : time() - 40 * DAY_IN_SECONDS - $i; // 1000 new, 1000 stale (older first by index).
}
$fetched['T1999'] = time() - 20 * DAY_IN_SECONDS; // Fresh: never due.
$order = ConnectByCode\Hub\Catalog\Details::due( 'microline', $skus, $fetched );
$head  = array_slice( $order, 0, 100 );
$old   = array_values( array_filter( $head, static fn( $sku ) => $fetched[ $sku ] > 0 ) );
r10_check( 25 === count( $old ) && 0 === $fetched[ $order[0] ] && $fetched[ $order[3] ] > 0 && 'T2000' === $old[0], 'novi artikli prvi, svako 4. mjesto najstariji zastarjeli (bez izgladnjivanja)', count( $old ) . ' od 100, prvi stari ' . ( $old[0] ?? '-' ) );
r10_check( 1999 === count( $order ) && ! in_array( 'T1999', $order, true ), 'svježi artikl nije na redu', count( $order ) . ' na redu' );

$sku = 'T7';
$at  = time() - ConnectByCode\Hub\Catalog\Details::postpone( 'microline', $sku );
r10_check( array() === ConnectByCode\Hub\Catalog\Details::due( 'microline', array( $sku ), array( $sku => $at ) ) && array( $sku ) === ConnectByCode\Hub\Catalog\Details::due( 'microline', array( $sku ), array( $sku => $at - DAY_IN_SECONDS - 1 ) ), 'artikl bez odgovora ponovno za 1 dan', '' );

r15_info( sprintf( 'ukupno %.0f s; vrh memorije %.1f MB; zahtjevi u testu: %s', microtime( true ) - $t0, memory_get_peak_usage() / 1048576, wp_json_encode( r15_requests() ) ) );
r15_no_missing();
r10_summary();
