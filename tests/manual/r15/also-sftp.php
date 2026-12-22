<?php
/**
 * R15 ALSO sFTP and SCI in the isolated WordPress of korak-r15-also-sftp.sh, without ALSO: the XML catalog
 * and the six sFTP files are copies a shop already downloaded (catalog 7. 12. 2026., sFTP files of the final
 * check folder; the CNET files zipped again as ALSO serves them), on a local SFTP server (asyncssh,
 * 127.0.0.1) with its own host key, which CBC_ALSO_SFTP names outside production. SCI datasheets are made
 * up here (no saved real datasheet): HTML in ALSO's tr.mspec layout. The logins are made up.
 * Argument "wrongkey": the server shows another key than the test names; nothing else runs.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';

const R15_PATHS = array( 'Mouse & Keyboard - Wired', 'Installation Projectors', 'Display Warranty & Licences' );
const R15_LOGIN = array( 'access' => 'login', 'customer' => '100000', 'password' => 'sandbox-r15', 'sftp_user' => 'cbc-p3', 'sftp_password' => 'Sftp-P3-tajna', 'sci' => '1234567890123456' );

$GLOBALS['sheets'] = array();
r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'b2b.also.com' !== $host || '/invoke/ActDelivery_HTTP.Inbound/receiveXML_API' !== $path || 'all' !== ( $query['propertyId'] ?? '' ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:catalog', R10_FEEDS . '/also-catalog.xml' );
	},
	static fn( string $host ): bool => 'cdn.cs.1worldsync.com' === $host || str_ends_with( $host, '.cnet.com' ) || str_ends_with( $host, '1worldsync.com' )
);
// Datasheets before the route: 404 for the probe product, a made-up table for the others.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 1 !== preg_match( '#^https://cby\.also\.com/cop/product/([^/]+)/([^/]+)/datasheet\.do#', $url, $m ) ) {
			return $pre;
		}

		$GLOBALS['sheets'][] = $m[1];
		r15_log( 'sci', $url );
		$found = '1000000' !== $m[1];
		$body  = $found ? '<html><body><table><tr class="mspec sectionHead"><td>Product Properties</td></tr>'
			. '<tr class="mspec"><td class="name">Colour</td><td class="value">Black<br>Grey</td></tr>'
			. '<tr class="mspec"><td class="name">Weight</td><td class="value">' . ( crc32( $m[1] ) % 7 + 1 ) . ' kg</td></tr></table></body></html>' : '';

		return array( 'headers' => array( 'content-type' => 'text/html; charset=utf-8' ), 'body' => $body, 'response' => array( 'code' => $found ? 200 : 404, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	9,
	3
);

/** @return list<array<string, mixed>> Connect and auth lines of the SFTP server. */
function r15_sftp_log(): array {
	$file = (string) getenv( 'R15_SFTP_LOG' );

	return is_file( $file ) ? array_map( static fn( $l ) => (array) json_decode( $l, true ), (array) file( $file, FILE_IGNORE_NEW_LINES ) ) : array();
}

if ( 'wrongkey' === ( $args[0] ?? '' ) ) {
	$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'also', 'credentials' => R15_LOGIN ) );
	r10_jobs();
	$conn = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'also' ) );
	$code = (string) ( $saved['error']['code'] ?? $saved['error'] ?? '' ) . ' ' . (string) ( $conn['error'] ?? '' );
	$auth = array_filter( r15_sftp_log(), static fn( $e ) => 'auth' === ( $e['event'] ?? '' ) );
	r10_check( str_contains( $code . wp_json_encode( $saved ), 'sftp_host_key' ) || str_contains( wp_json_encode( $saved ), 'nepoznatim ključem' ), 'drugi ključ poslužitelja: veza prekinuta (sftp_host_key)', wp_json_encode( $saved['error'] ?? $conn ) );
	r10_check( array() === $auth && count( r15_sftp_log() ) >= 1, 'prijava nije poslana (poslužitelj nije vidio korisničko ime ni lozinku)', count( r15_sftp_log() ) . ' veza, ' . count( $auth ) . ' prijava' );
	r10_summary();
	return;
}

$t0 = microtime( true );

// --- 1. Connection with XML login, sFTP and SCI; catalog with the sFTP files in one session. ---
$mark  = r15_mark();
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'also', 'credentials' => R15_LOGIN ) );
$jobs  = r10_jobs();
$peak  = memory_get_peak_usage();
$view  = r10_call( 'GET', '/v1/connections/also/catalog' );
$cat   = r10_catalog( 'also' );
$conn  = Db::row( 'SELECT status, error FROM {connections} WHERE supplier = ?', array( 'also' ) );
$id    = r10_id( 'also' );
$log   = r15_sftp_log();
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ), 'povezivanje: XML, sFTP (ključ provjeren prije prijave, stock.txt) i SCI (probni artikl 404 = SCI prihvaćen)', wp_json_encode( $saved['error'] ?? $conn ) );
r10_check( 'ready' === $cat['status'] && (int) $cat['products'] > 11000, 'katalog sa sFTP datotekama obrađen', $cat['products'] . ' proizvoda, ' . $cat['categories'] . ' kategorija' );
$size = Db::row( 'SELECT ROUND(SUM(LENGTH(content)) / 1048576, 1) mb, ROUND(MAX(LENGTH(content)) / 1024) kb FROM {catalog_products} WHERE connection_id = ?', array( r10_id( 'also' ) ) );
r10_check( $peak < 160 * 1048576, 'osvježavanje kataloga sa svim sFTP poljima unutar memorije (vrh procesa nakon osvježavanja)', sprintf( '%.0f MB; sadržaj kataloga %s MB, najveći redak %s KB', $peak / 1048576, $size['mb'], $size['kb'] ) );
r15_info( 'poslovi: ' . implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) . '; sFTP veze ' . count( array_filter( $log, static fn( $e ) => 'connect' === $e['event'] ) ) . ', prijave ' . wp_json_encode( array_column( array_filter( $log, static fn( $e ) => 'auth' === $e['event'] ), 'ok' ) ) . '; zahtjevi ' . wp_json_encode( r15_requests( $mark ) ) );
r15_info( 'odbijeni zahtjevi: ' . wp_json_encode( array_values( array_filter( array_map( static fn( $l ) => (array) json_decode( $l, true ), (array) @file( R10_DIR . '/requests.log' ) ), static fn( $e ) => 'refused' === ( $e['kind'] ?? '' ) ) ) ) . ' ' . wp_json_encode( Db::rows( 'SELECT event, message FROM {events} ORDER BY id DESC LIMIT 3' ), JSON_UNESCAPED_UNICODE ) );
r10_check( array() === array_filter( $log, static fn( $e ) => 'auth' === $e['event'] && ! $e['ok'] ), 'sve sFTP prijave uspješne (provjera veze + jedno preuzimanje)', (string) count( $log ) );
$files = array();

foreach ( array( 'stock', 'apoc-en', 'apoc-hr', 'product', 'text', 'resource' ) as $key ) {
	$files[ $key ] = count( glob( dirname( ConnectByCode\Hub\Catalog\Files::path( $id, 'x' ) ) . '/*' . $key . '*' ) ?: array() );
}

r15_info( 'datoteke veze: ' . wp_json_encode( $files ) );
$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( $id ) ), 'n', 'source' );
r15_info( 'izvorna polja po izvorima: ' . wp_json_encode( $fields ) );
$origins = ( new ConnectByCode\Hub\Suppliers\Also_Catalog() )->origins();
$groups  = array_keys( ( new ConnectByCode\Hub\Suppliers\Also_Catalog() )->sources( R15_LOGIN ) );
r10_check( (int) ( $fields['katalog'] ?? 0 ) >= 15 && array( 'katalog', 'zaliha', 'cnet', 'sci' ) === $groups && array( array( 'zaliha', 'AvailableQuantity' ) ) === $origins['stock'] && 'cnet' === $origins['description'][0][0], 'izvori Katalog, Zaliha, CNET i SCI; izvedena polja na svojim izvornim putanjama (Zaliha: AvailableQuantity, CNET: cnet-text-en/Text…)', wp_json_encode( $groups ) . ' ' . wp_json_encode( $fields ) );

// Every business column of the sFTP files, under its own source and original name.
$want = array(
	'zaliha' => array( 'ProductID', 'AvailableQuantity', 'AvailableNextDate', 'AvailableNextQuantity', 'AvailabilityDate', 'AvailabilityTime' ),
	'cnet'   => array( 'cnet-product-en/CategoryText1', 'cnet-product-en/Description', 'cnet-product-en/MarketingTextID', 'cnet-product-en/DatasheetUrl', 'cnet-product-en/StandardImage', 'cnet-text-en/ID', 'cnet-text-en/Text', 'cnet-resource-en/ResourceID', 'cnet-resource-en/Description', 'cnet-resource-en/URI', 'cnet-resource-en/MimeType', 'cnet-resource-en/ImageID', 'cnet-resource-en/Width', 'cnet-resource-en/Height' ),
);
$have = array();

foreach ( Db::rows( "SELECT source, path FROM {catalog_fields} WHERE connection_id = ? AND source IN ('zaliha', 'cnet')", array( $id ) ) as $f ) {
	$have[ $f['source'] ][] = $f['path'];
}

$missing = array();

foreach ( $want as $source => $paths ) {
	$missing = array_merge( $missing, array_map( static fn( $p ) => $source . ':' . $p, array_diff( $paths, $have[ $source ] ?? array() ) ) );
}

r10_check( array() === $missing, 'sva poslovna polja sFTP datoteka u registru, pod izvornim nazivom i po izvoru (Zaliha, CNET)', array() === $missing ? count( $have['zaliha'] ?? array() ) . ' Zaliha, ' . count( $have['cnet'] ?? array() ) . ' CNET' : implode( ', ', $missing ) );
$next_key = ConnectByCode\Hub\Catalog\Source_Fields::id( 'zaliha', 'AvailableNextDate' );
$listed   = array_column( (array) ( r10_call( 'GET', '/v1/connections/also/catalog' )['fields'] ?? array() ), null, 'key' );
r15_info( 'u tablici mapiranja: ' . wp_json_encode( array_intersect_key( $listed[ $next_key ] ?? array(), array_flip( array( 'key', 'label', 'source', 'path', 'sample' ) ) ), JSON_UNESCAPED_UNICODE ) );
r10_check( isset( $listed[ $next_key ] ) && isset( $listed[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'cnet', 'cnet-resource-en/Width' ) ] ) && isset( $listed[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'cnet', 'cnet-product-en/DatasheetUrl' ) ] ), 'polja su u zajedničkoj tablici mapiranja (AvailableNextDate, CNET Width, DatasheetUrl…)', (string) count( $listed ) );
$status_row = $listed[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'Status' ) ] ?? array();
$pieces_row = $listed['stock'] ?? array();
r15_info( 'Status / AvailableQuantity: ' . wp_json_encode( array( array_intersect_key( $status_row, array_flip( array( 'source', 'label', 'sample', 'target', 'rule' ) ) ), array_intersect_key( $pieces_row, array_flip( array( 'source', 'label', 'sample', 'target', 'rule' ) ) ) ), JSON_UNESCAPED_UNICODE ) );
r10_check( 'katalog' === ( $status_row['source'] ?? '' ) && 'Status' === ( $status_row['label'] ?? '' ) && '' !== (string) ( $status_row['sample'] ?? '' ) && ! is_numeric( $status_row['sample'] ) && 'stock_status' === ( $status_row['target'] ?? '' ), 'Status iz XML kataloga je zasebno polje s izvornim tekstom, preporučen za Status zalihe (2.1.8)', (string) ( $status_row['sample'] ?? '' ) );
r10_check( 'zaliha' === ( $pieces_row['source'] ?? '' ) && 'AvailableQuantity' === ( $pieces_row['label'] ?? '' ) && is_numeric( $pieces_row['sample'] ?? '' ) && array() === (array) ( $pieces_row['rule'] ?? array() ) && in_array( $pieces_row['target'] ?? '', array( '', array() ), true ), 'AvailableQuantity iz stock.txt je zasebno polje s brojem, bez pravila „Čita i” i bez automatskog mapiranja (2.1.8)', (string) ( $pieces_row['sample'] ?? '' ) );

$tree = array();

foreach ( Db::rows( 'SELECT category_id, path FROM {catalog_categories} WHERE connection_id = ?', array( $id ) ) as $node ) {
	$tree[ (string) $node['category_id'] ] = (string) $node['path'];
}

$hr = count( array_filter( $tree, static fn( $p ) => 1 === preg_match( '/Monitori|Pisači|Računala|Oprema|Miševi|Tipkovnice|sustavi/u', $p ) ) );
r10_check( $hr > 10, 'hrvatski nazivi kategorija iz apoc-hr', $hr . ' od ' . count( $tree ) . ', npr. ' . (string) ( array_values( array_filter( $tree, static fn( $p ) => 2 === substr_count( $p, ' › ' ) ) )[0] ?? '' ) );

// --- 2. Choice (by product of the offline ALSO test's categories), mapping with sFTP and SCI fields. ---
// The catalog is read page by page (its content is ~70 MB with sFTP and CNET): only SKU => category stays.
$rows  = array();
$probe = array();
$after = '';

do {
	$page = Db::rows( 'SELECT sku, category_id, available, content FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku > ? ORDER BY sku LIMIT 500', array( r10_id( 'also' ), $after ) );

	foreach ( $page as $r ) {
		$s          = (string) $r['sku'];
		$after      = $s;
		$rows[ $s ] = (string) $r['category_id'];
		$c          = (array) json_decode( (string) $r['content'], true );

		if ( (int) $r['available'] > 0 && array() !== (array) ( $c['image'] ?? array() ) && '' !== (string) ( $c['description'] ?? '' ) && array() !== (array) ( $c['gallery'] ?? array() ) ) {
			$probe[ (string) $r['category_id'] ][] = $s;
		}
	}
} while ( 500 === count( $page ) );

unset( $page, $c );
$content = static function ( string $sku ): array {
	static $seen = array();

	return $seen[ $sku ] ??= (array) json_decode( (string) Db::value( 'SELECT content FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( 'also' ), $sku ) ), true );
};

uasort( $probe, static fn( $a, $b ) => count( $a ) <=> count( $b ) );
$choice = array();

foreach ( $probe as $category => $skus ) {
	if ( count( $skus ) >= 2 && count( $choice ) < 2 && count( $skus ) <= 15 ) {
		$choice[] = (string) $category;
	}
}

$view    = r10_call( 'GET', '/v1/connections/also/catalog' );
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

r15_info( 'preporučeno mapiranje: ' . wp_json_encode( $suggest ) );
r10_check( 'description' === ( $suggest['description'] ?? '' ) && 'short_description' === ( $suggest['short_description'] ?? '' ) && 'stock_status' === ( $suggest[ ConnectByCode\Hub\Catalog\Source_Fields::id( 'katalog', 'Status' ) ] ?? '' ) && ! isset( $suggest['stock'] ) && 'specifications' === ( $suggest['specs'] ?? '' ) && ! isset( $suggest['gallery'] ), 'preporučeno: CNET opis i kratki opis, status zalihe, SCI specifikacije; CNET galerija samo kad je trgovina mapira (R10)', wp_json_encode( array_intersect_key( $suggest, array_flip( array( 'description', 'short_description', 'specs', 'stock', 'gallery' ) ) ) ) );
wc_create_attribute( array( 'name' => 'Dostupno od', 'slug' => 'dostupno-od' ) );
register_taxonomy( 'pa_dostupno-od', 'product' );
// The shop maps the CNET gallery, the next stock date and the pieces of stock.txt itself; the suggestion maps
// only the catalog status (stock.txt does not list every product).
$fields_map = array( 'gallery' => 'gallery', $next_key => 'pa_dostupno-od', 'stock' => 'stock_quantity' ) + $suggest;
$answer     = r10_call( 'POST', '/v1/connections/also/settings', array( 'categories' => $choice, 'woo' => array(), 'fields' => $fields_map, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
$sheets0    = count( $GLOBALS['sheets'] );
r10_jobs();
r10_check( ! isset( $answer['error'] ) && array() !== $choice, 'spremanje mapiranja (uz Specifikacije → Atributi) i odabira', wp_json_encode( $choice ) . ' ' . (string) ( $answer['error'] ?? '' ) );
$chosen = array_filter( $rows, static fn( $category ) => in_array( $category, $choice, true ) );
// Pilot-1: datasheets only for products the shop has with ALSO's content, so none before the first import.
r10_check( count( $GLOBALS['sheets'] ) === $sheets0, 'prije uvoza nijedan SCI tehnički list (detalji samo za proizvode u trgovini)', ( count( $GLOBALS['sheets'] ) - $sheets0 ) . ' listova' );

// --- 3. Import with quantities from stock.txt. ---
Sources::save( 'also', array( 'label' => 'ALSO', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( $choice ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => true ) );
Import::start( 'also' );
r10_imports();
$links = r15_links( 'also' );
// The import that created products queued one details job (Catalog_Specs::soon()); its datasheets reach the
// shop with the next change run, as on the shop.
r10_jobs();
$asked = array_unique( array_slice( $GLOBALS['sheets'], $sheets0 ) );
r10_check( array() !== $asked && array() === array_diff( $asked, array_map( 'strval', array_keys( $links ) ) ), 'SCI tehnički listovi samo za uvezene proizvode, kroz regulator', count( $asked ) . ' listova, u trgovini ' . count( $links ) . ', odabir ' . count( $chosen ) );
r10_sync( 'also' );
$stock = array();

foreach ( (array) file( (string) getenv( 'R15_SFTP_ROOT' ) . '/stock.txt', FILE_IGNORE_NEW_LINES ) as $line ) {
	$cols = explode( "\t", (string) $line );

	if ( isset( $cols[1] ) && ctype_digit( $cols[1] ) ) {
		$stock[ $cols[0] ] = (int) $cols[1];
	}
}

$report = array();

foreach ( $links as $sku => $pid ) {
	wp_cache_flush();
	$p              = wc_get_product( $pid );
	$attrs          = array_map( static fn( $a ) => wc_attribute_label( $a->get_name() ), array_values( array_filter( $p->get_attributes(), static fn( $a ) => $a->get_visible() ) ) );
	$report[ $sku ] = array(
		'qty'     => $p->get_stock_quantity(),
		'file'    => $stock[ $sku ] ?? null,
		'desc'    => strlen( wp_strip_all_tags( $p->get_description() ) ),
		'gallery' => count( (array) ( $content( (string) $sku )['gallery'] ?? array() ) ),
		'attrs'   => $attrs,
		'cats'    => implode( ' › ', wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'names' ) ) ),
		'next'    => implode( ',', wp_get_post_terms( $pid, 'pa_dostupno-od', array( 'fields' => 'names' ) ) ),
		'next_in' => (string) ( $content( (string) $sku )[ $next_key ] ?? '' ),
	);
}

r15_info( 'uvezeno ' . count( $links ) . ': ' . wp_json_encode( array_slice( $report, 0, 3, true ), JSON_UNESCAPED_UNICODE ) );
r15_info( 'galerija u WooCommerceu čeka red fotografija (bez mreže u ovom testu): ' . count( (array) ( $content( (string) array_key_first( $links ) )['gallery'] ?? array() ) ) . ' adresa' );
r10_check( count( $links ) > 0 && array() === array_filter( $report, static fn( $r ) => '' === $r['next_in'] || $r['next'] !== $r['next_in'] ), 'AvailableNextDate (Zaliha) mapiran na atribut „Dostupno od” upisan u WooCommerce', wp_json_encode( array_column( $report, 'next' ) ) );
r10_check( count( $links ) > 0 && array() === array_filter( $report, static fn( $r ) => null !== $r['file'] && $r['qty'] !== $r['file'] ), 'količina iz stock.txt u WooCommerceu', count( array_filter( $report, static fn( $r ) => null !== $r['file'] ) ) . ' / ' . count( $links ) );
// A product stock.txt does not list: its pieces are unknown (NULL), never 0 (2.1.8).
$config  = ConnectByCode\Hub\Catalog\Stock_Rules::of( $id, true ) ?? array();
$absent  = null;

foreach ( Db::rows( 'SELECT sku, stock, availability, content, offer_fields FROM {catalog_products} WHERE connection_id = ? AND active = 1 LIMIT 2000', array( $id ) ) as $row ) {
	if ( ! isset( $stock[ $row['sku'] ] ) ) {
		$absent = $row;
		break;
	}
}

$absent_pieces = null === $absent ? 'x' : ConnectByCode\Hub\Catalog\Stock_Rules::pieces( $config, $absent, null === $absent['offer_fields'] ? null : (array) json_decode( (string) $absent['offer_fields'], true ), (array) json_decode( (string) $absent['content'], true ) );
r10_check( null !== $absent && null === $absent['stock'] && null === $absent_pieces && array( 'stock' ) === array_values( array_intersect( (array) ( $config['quantity'] ?? array() ), array( 'stock' ) ) ), 'artikl kojeg nema u stock.txt: količina nepoznata (NULL), ne 0; Količina zalihe čita AvailableQuantity', null === $absent ? 'nema takvog artikla' : wp_json_encode( array( $absent['sku'], $absent['stock'], $absent_pieces, $config['quantity'] ?? null ) ) );
$texts = array_filter( $report, static fn( $r, $s ) => '' !== (string) ( $content( (string) $s )['description'] ?? '' ), ARRAY_FILTER_USE_BOTH );
r10_check( count( $texts ) > 0 && array() === array_filter( $texts, static fn( $r ) => 0 === $r['desc'] ), 'opis iz CNET Text u WooCommerceu (proizvodi koje CNET opisuje)', count( $texts ) . ' / ' . count( $links ) );
r10_check( count( $links ) > 0 && array() === array_filter( $report, static fn( $r ) => 0 === $r['gallery'] ), 'galerija iz CNET Resource (adrese za red fotografija)', wp_json_encode( array_column( $report, 'gallery' ) ) );
r10_check( count( $links ) > 0 && array() === array_filter( $report, static fn( $r ) => ! in_array( 'Colour', $r['attrs'], true ) || ! in_array( 'Weight', $r['attrs'], true ) ), 'specifikacije iz SCI tehničkih listova kao vidljivi atributi (simulirani listovi)', wp_json_encode( array_column( $report, 'attrs' ) ) );
// --- 4. A new stock.txt export: only the file's own time and one product's next date change. ---
$change = (string) array_key_first( array_filter( $report, static fn( $r ) => '' !== $r['next_in'] ) );
unset( $rows, $chosen, $probe, $view, $listed, $tree, $content );
gc_collect_cycles();
r15_info( sprintf( 'memorija testa prije novog osvježavanja %.0f MB', memory_get_usage() / 1048576 ) );
$file   = (string) getenv( 'R15_SFTP_ROOT' ) . '/stock.txt';
$lines  = (array) file( $file, FILE_IGNORE_NEW_LINES );

foreach ( $lines as $n => $line ) {
	$cols = explode( "\t", (string) $line );

	if ( $n > 0 && count( $cols ) >= 6 ) {
		$cols[4] = '20261208';
		$cols[5] = '091500';
		$cols[2] = $cols[0] === $change ? '20270301' : $cols[2];
		$lines[ $n ] = implode( "\t", $cols );
	}
}

file_put_contents( $file, implode( "\n", $lines ) . "\n" );
[ $n0, $s0 ] = r15_counts();
$also_id = (int) ConnectByCode\Hub\Connections::find( 'also' )['id'];
$t_ref   = gmdate( 'Y-m-d H:i:s' );
sleep( 1 );
r15_stale( 'also' );
$start = microtime( true );
r10_refresh( 'also' );
r10_sync( 'also' );
[ $n1, $s1 ] = r15_counts();
wp_cache_flush();
$after = implode( ',', wp_get_post_terms( $links[ $change ], 'pa_dostupno-od', array( 'fields' => 'names' ) ) );
$changed = (int) ConnectByCode\Hub\Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND content_changed_at > ?', array( $also_id, $t_ref ) );
$total   = (int) ConnectByCode\Hub\Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( $also_id ) );
$date    = ConnectByCode\Hub\Catalog\Source_Fields::id( 'zaliha', 'AvailabilityDate' );
$fresh   = (int) ConnectByCode\Hub\Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND content LIKE ?', array( $also_id, '%"' . $date . '":"20261208"%' ) );
r10_check( 1 === $changed, 'novi stock.txt: samo vrijeme izvoza ne označava artikl promijenjenim (katalog se ne obrađuje ponovno)', $changed . ' od ' . $total . ' promijenjeno' );
r10_check( $fresh > 1, 'vrijeme izvoza i dalje u sadržaju (popis polja i mapiranje)', $fresh . ' artikala s novim AvailabilityDate' );
r10_check( 0 === $n1 - $n0 && 1 === $s1 - $s0 && '20270301' === $after, 'novi stock.txt: vrijeme izvoza ne sprema proizvode, promijenjen AvailableNextDate upisan samo kod svog proizvoda', sprintf( 'novih %d, spremanja %d, %s; %.1f s', $n1 - $n0, $s1 - $s0, $after, microtime( true ) - $start ) );
// --- 5. The shop maps the export date: from then on it counts as a change and reaches the products. ---
$row                          = ConnectByCode\Hub\Connections::by_id( $also_id );
$settings                     = (array) json_decode( (string) $row['settings'], true );
$settings['fields'][ $date ] = 'meta:_r15_export_date';
ConnectByCode\Hub\Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( wp_json_encode( $settings ), $also_id ) );
$t_ref = gmdate( 'Y-m-d H:i:s' );
sleep( 1 );
r15_stale( 'also' );
r10_refresh( 'also' );
$changed = (int) ConnectByCode\Hub\Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND content_changed_at > ?', array( $also_id, $t_ref ) );
r10_check( $changed >= $fresh, 'mapirano vrijeme izvoza ponovno označava promjenu (vrijednost stiže do proizvoda)', $changed . ' od ' . $total );
r15_info( sprintf( 'ukupno %.0f s, vrh memorije %.0f MB', microtime( true ) - $t0, memory_get_peak_usage() / 1048576 ) );
r10_summary();
