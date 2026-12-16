<?php
/**
 * R15 final MSAN check with the real partner certificate, in the isolated WordPress of korak-r15-msan-live.sh.
 * The catalog lists come from the copies a shop already downloaded (no request). Real requests, only under
 * the owner's budgets in ledger.json (reserved before each request, also a failed one or a redirect hop):
 * GetProductsSpecification (msan_specs) and photos of b2b.msan.hr/slike/ (msan). Every request runs through
 * the plugin's call gate (Calls). Good answers are kept for good: the list in feeds/msan, photos in
 * photos/msan. A kept answer is never asked for again. PIN, key and certificate are never printed.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Net;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';

const R15_API    = '/B2BService/HTTP/Product/';
const R15_CHOICE = array( '323', '1667199', '70109', '132' );
define( 'R15_ROOT', (string) getenv( 'R15_DATA' ) );
define( 'R15_LEDGER', R15_ROOT . '/ledger.json' );

// The PIN file is read once and removed at once; the value only goes to the connection form.
$pin_file = (string) getenv( 'R15_LIVE_PIN' );
$pin      = is_file( $pin_file ) ? (string) file_get_contents( $pin_file ) : '';
@unlink( $pin_file ); // phpcs:ignore
$p12 = (string) file_get_contents( (string) getenv( 'R15_MSAN_P12' ) );

if ( '' === $pin || '' === $p12 ) {
	echo "FAIL  certifikat ili PIN nisu dostupni testu\nSUMMARY ok=0 fail=1\n";
	return;
}

/** Runs $work on the ledger under an exclusive lock and saves what it returns. */
function r15_ledger( callable $work ) {
	$handle = fopen( R15_LEDGER, 'c+' );
	flock( $handle, LOCK_EX );
	$data           = json_decode( (string) stream_get_contents( $handle ), true ) ?: array();
	[ $data, $out ] = $work( $data );
	ftruncate( $handle, 0 );
	rewind( $handle );
	fwrite( $handle, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	fflush( $handle );
	flock( $handle, LOCK_UN );
	fclose( $handle );

	return $out;
}

$GLOBALS['live']  = array();
$GLOBALS['certs'] = array();
Net::$seam['sent'] = static function ( string $url, array $options ): void {
	$GLOBALS['certs'][ $url ] = isset( $options[ CURLOPT_SSLCERT ], $options[ CURLOPT_SSLKEY ] );
};

remove_all_filters( 'pre_http_request' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( 'b2b.msan.hr' === $host && 1 === preg_match( '#^' . preg_quote( R15_API, '#' ) . '(Get\w+)\.aspx$#', $path, $m ) && 'GetProductsSpecification' !== $m[1] ) {
			r15_log( 'api:' . $m[1], $url );

			return is_file( R10_FEEDS . '/' . $m[1] . '.xml' ) ? r15_serve( R10_FEEDS . '/' . $m[1] . '.xml', $args ) : new WP_Error( 'http_request_failed', 'R15: popis nije u kopiji' );
		}

		// Everything else is a real request of one budget: the specification list, or a photo (and its hops).
		$budget = 'b2b.msan.hr' === $host && str_ends_with( $path, '/GetProductsSpecification.aspx' ) ? 'msan_specs' : 'msan';

		// A kept answer is served from its copy: a successful request is never sent again.
		$kept = json_decode( (string) file_get_contents( R15_LEDGER ), true )[ $budget ]['files'][ $url ]['file'] ?? '';
		$copy = R15_ROOT . ( 'msan_specs' === $budget ? '/feeds/msan/' : '/photos/msan/' ) . $kept;

		if ( '' !== $kept && is_file( $copy ) ) {
			r15_log( 'kept:' . $budget, $url );

			return r15_serve( $copy, $args, 'msan' === $budget ? array( 'content-type' => (string) wp_get_image_mime( $copy ), 'content-length' => (string) filesize( $copy ) ) : array() );
		}
		$spent  = r15_ledger(
			static function ( $d ) use ( $budget, $url ) {
				$row = $d[ $budget ] ?? array();

				if ( ! empty( $row['stopped'] ) || ( $row['used'] ?? 0 ) >= ( $row['approved'] ?? 0 ) || isset( $row['files'][ $url ] ) ) {
					return array( $d, false );
				}

				$d[ $budget ]['used'] = ( $row['used'] ?? 0 ) + 1;

				return array( $d, true );
			}
		);
		r15_log( $spent ? 'live:' . $budget : 'refused:' . $budget, $url );

		if ( ! $spent ) {
			return new WP_Error( 'http_request_failed', 'R15: odobreni stvarni zahtjevi su potrošeni' );
		}

		$GLOBALS['live'][] = array( 'budget' => $budget, 'url' => $url, 'at' => microtime( true ) );

		return $pre; // The real request, through the plugin's own path.
	},
	10,
	3
);
add_action(
	'http_api_debug',
	static function ( $response, $context, $class, $args, $url ) {
		$last = end( $GLOBALS['live'] );

		if ( ! $last || $last['url'] !== $url || isset( $last['status'] ) ) {
			return;
		}

		$status  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$file    = (string) ( $args['filename'] ?? '' );
		$bytes   = '' !== $file && is_file( $file ) ? filesize( $file ) : strlen( is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response ) );
		$where   = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'location' );
		$error   = is_wp_error( $response ) ? $response->get_error_code() : '';
		$seconds = round( microtime( true ) - $last['at'], 2 );
		$GLOBALS['live'][ array_key_last( $GLOBALS['live'] ) ] += array( 'status' => $status, 'bytes' => $bytes, 'seconds' => $seconds, 'location' => $where, 'error' => $error );
		r15_ledger(
			static function ( $d ) use ( $last, $status, $bytes, $seconds, $where, $error ) {
				$d[ $last['budget'] ]['attempts'][] = array( 'url' => $last['url'], 'status' => $status, 'bytes' => $bytes, 'seconds' => $seconds, 'at' => gmdate( 'c' ) ) + ( '' !== $where ? array( 'location' => $where ) : array() ) + ( '' !== $error ? array( 'error' => $error ) : array() );

				if ( in_array( $status, array( 429, 503 ), true ) ) {
					$d[ $last['budget'] ]['stopped'] = (string) $status;
				}

				return array( $d, null );
			}
		);
	},
	10,
	5
);

$t0 = microtime( true );

// --- 1. Connection with the real certificate (category list from the copy), catalog from the copies. ---
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'msan', 'credentials' => array( 'cert_mode' => 'p12', 'p12' => base64_encode( $p12 ), 'passphrase' => $pin ) ) );
$pin   = '';
$jobs  = r10_jobs();
$conn  = Db::row( 'SELECT id, status, error, cert_expires_at FROM {connections} WHERE supplier = ?', array( 'msan' ) );
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ), 'stvarni .p12 i PIN prihvaćeni u obrascu (provjera kategorija iz kopije)', wp_json_encode( $saved['error'] ?? array( $conn['status'] ?? '', $conn['error'] ?? '' ) ) );
r10_check( (int) ( $conn['cert_expires_at'] ?? 0 ) > time() + 365 * 86400, 'rok certifikata zapisan uz vezu', gmdate( 'Y-m-d', (int) ( $conn['cert_expires_at'] ?? 0 ) ) );
$id   = (int) $conn['id'];
$cat  = r10_catalog( 'msan' );
$spec = Files::path( $id, 'GetProductsSpecification.xml' );
r15_info( 'poslovi: ' . implode( ',', array_map( fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) . '; katalog ' . $cat['products'] . ' proizvoda' );

// --- 2. The specification list: one real request (the catalog's specs job), kept for good. ---
$specs_req = array_values( array_filter( $GLOBALS['live'], static fn( $l ) => 'msan_specs' === $l['budget'] ) );
r15_info( 'specifikacije: ' . wp_json_encode( array_map( static fn( $l ) => array_intersect_key( $l, array_flip( array( 'status', 'bytes', 'seconds', 'error' ) ) ), $specs_req ) ) . ', certifikat poslan: ' . wp_json_encode( array_values( array_intersect_key( $GLOBALS['certs'], array_flip( array_column( $specs_req, 'url' ) ) ) ) ) );
$replay = array() === $specs_req && is_file( $spec ) && str_contains( (string) @file_get_contents( R10_DIR . '/requests.log' ), 'kept:msan_specs' );
r10_check( ( $replay || ( 1 === count( $specs_req ) && 200 === ( $specs_req[0]['status'] ?? 0 ) ) ) && is_file( $spec ), $replay ? 'GetProductsSpecification iz trajne kopije, bez zahtjeva' : 'jedan stvarni zahtjev GetProductsSpecification uz certifikat, kroz regulator', wp_json_encode( Db::row( "SELECT method, status, failures FROM {calls} WHERE method = 'GetProductsSpecification'" ) ) );

if ( is_file( $spec ) && ! $replay ) {
	$keep = R15_ROOT . '/feeds/msan/GetProductsSpecification.xml';
	copy( $spec, $keep );
	chmod( $keep, 0600 );
	r15_ledger(
		static function ( $d ) use ( $specs_req, $keep ) {
			$d['msan_specs']['files'][ $specs_req[0]['url'] ] = array( 'file' => basename( $keep ), 'bytes' => filesize( $keep ), 'sha256' => hash_file( 'sha256', $keep ) );

			return array( $d, null );
		}
	);
	r15_info( sprintf( 'spremljeno trajno: feeds/msan/GetProductsSpecification.xml (%.1f MB)', filesize( $keep ) / 1048576 ) );
}

$specs_at = Db::rows( 'SELECT COUNT(*) n, SUM(specs IS NOT NULL AND specs <> \'\') s FROM {catalog_products} WHERE connection_id = ?', array( $id ) )[0] ?? array();
r10_check( (int) ( $specs_at['s'] ?? 0 ) > 1000, 'specifikacije upisane u lokalni katalog', wp_json_encode( $specs_at ) );
$fields = array_column( Db::rows( 'SELECT source, COUNT(*) n FROM {catalog_fields} WHERE connection_id = ? GROUP BY source', array( $id ) ), 'n', 'source' );
r15_info( 'izvorna polja po izvorima: ' . wp_json_encode( $fields ) );

// --- 3. Recommended mapping (specifications as attributes), selection, first import. ---
$view    = r10_call( 'GET', '/v1/connections/msan/catalog' );
$suggest = array();

foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
	if ( '' !== $field['target'] && array() !== $field['target'] ) {
		$suggest[ $field['key'] ] = $field['target'];
	}
}

$spec_row = array_values( array_filter( (array) ( $view['fields'] ?? array() ), static fn( $f ) => 'specs' === $f['key'] ) )[0] ?? array();
r15_info( 'polje u tablici mapiranja: ' . wp_json_encode( array_intersect_key( $spec_row, array_flip( array( 'key', 'label', 'source', 'path', 'sample' ) ) ), JSON_UNESCAPED_UNICODE ) );
r10_check( 'specifikacije' === ( $spec_row['source'] ?? '' ), 'Specifikacije su u tablici mapiranja pod izvorom Specifikacije (GetProductsSpecification)', (string) ( $spec_row['source'] ?? '' ) . ' ' . (string) ( $spec_row['path'] ?? '' ) );
r10_check( 'specifications' === ( $suggest['specs'] ?? '' ), 'preporučeno mapiranje: Specifikacije → Atributi iz specifikacija', wp_json_encode( array_intersect_key( $suggest, array_flip( array( 'specs', 'image', 'sku' ) ) ) ) );
r10_call( 'POST', '/v1/connections/msan/settings', array( 'categories' => R15_CHOICE, 'woo' => array(), 'fields' => $suggest, 'intake' => ConnectByCode\Settings\Settings::intake() ) );
r10_jobs();
Sources::save( 'msan', array( 'label' => 'MSAN', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( R15_CHOICE ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => false ) );
Import::start( 'msan' );
r10_imports();
$links = r15_links( 'msan' );
$rows  = r15_catalog_rows( 'msan' );
$with  = array();

foreach ( $links as $sku => $pid ) {
	$specs = Db::row( 'SELECT specs FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $sku ) );
	$list  = (array) json_decode( (string) ( $specs['specs'] ?? '' ), true );
	wp_cache_flush();
	$attrs        = array_filter( wc_get_product( $pid )->get_attributes(), static fn( $a ) => $a->get_visible() );
	$with[ $sku ] = array( count( $list ), count( $attrs ) );
}

r15_info( 'uvezeno ' . count( $links ) . ' proizvoda; specifikacije (redaka u katalogu, vidljivih atributa u WooCommerceu): ' . wp_json_encode( $with ) );
$good = array_filter( $with, static fn( $p ) => $p[0] > 0 && $p[1] > 0 );
$miss = array_filter( $with, static fn( $p ) => $p[0] > 0 && 0 === $p[1] );
r10_check( count( $links ) > 0 && count( $good ) > 0 && array() === $miss, 'proizvodi sa stvarnim specifikacijama imaju vidljive atribute u WooCommerceu', count( $good ) . ' / ' . count( $links ) );
$sample = (string) array_key_first( $good );

if ( '' !== $sample ) {
	$names = array_slice( array_map( static fn( $a ) => wc_attribute_label( $a->get_name() ) . ': ' . implode( ', ', $a->get_options() ), array_values( wc_get_product( $links[ $sample ] )->get_attributes() ) ), 0, 4 );
	r15_info( 'primjer ' . $sample . ': ' . implode( ' | ', $names ) );
}

// --- 4. Photos: three products, each photo one real request (redirect hops count), certificate only to MSAN. ---
$three = array_slice( array_keys( $links ), 0, 3 );
$keep  = array_diff( array_keys( $links ), $three );

foreach ( $keep as $sku ) {
	Db::run( 'UPDATE ' . Schema::products() . ' SET images_at = NULL WHERE supplier = ? AND sku = ?', array( 'msan', $sku ) ); // Sandbox only: the rest waits, no request.
}

$before = count( $GLOBALS['live'] );
r15_media();
$photos = array_slice( $GLOBALS['live'], $before );
r15_info( 'fotografije: ' . wp_json_encode( array_map( static fn( $l ) => array( basename( (string) wp_parse_url( $l['url'], PHP_URL_PATH ) ), $l['status'] ?? 0, $l['bytes'] ?? 0, $l['seconds'] ?? 0, $l['location'] ?? '' ), $photos ) ) );
r10_check( count( $photos ) <= 1, 'najviše 1 novi stvarni zahtjev za fotografiju (spremljene iz kopije)', count( $photos ) . ' zahtjeva' );
r10_check( array() === array_filter( $photos, static fn( $l ) => 'b2b.msan.hr' === wp_parse_url( $l['url'], PHP_URL_HOST ) && empty( $GLOBALS['certs'][ $l['url'] ] ) ), 'certifikat poslan samo na b2b.msan.hr', wp_json_encode( array_map( static fn( $l ) => array( wp_parse_url( $l['url'], PHP_URL_HOST ), $GLOBALS['certs'][ $l['url'] ] ?? null ), $photos ) ) );

$atts = array();

foreach ( $three as $sku ) {
	$att = (int) get_post_thumbnail_id( $links[ $sku ] );

	if ( $att > 0 ) {
		$atts[ $sku ] = $att;
	}
}

$native = array();

foreach ( $atts as $sku => $att ) {
	$file = (string) get_attached_file( $att );
	$meta = (array) wp_get_attachment_metadata( $att );
	$size = @getimagesize( $file ); // phpcs:ignore
	$url  = (string) get_post_meta( $att, Product_Media::SOURCE, true );
	$native[ $sku ] = array(
		'type'   => get_post_type( $att ),
		'mime'   => get_post_mime_type( $att ),
		'dims'   => $size ? $size[0] . 'x' . $size[1] : '',
		'meta'   => ( $meta['width'] ?? 0 ) . 'x' . ( $meta['height'] ?? 0 ),
		'sizes'  => count( (array) ( $meta['sizes'] ?? array() ) ),
		'sha'    => '' !== (string) get_post_meta( $att, Product_Media::SHA, true ),
		'source' => str_starts_with( $url, 'https://b2b.msan.hr/slike/' ),
		'bytes'  => is_file( $file ) ? filesize( $file ) : 0,
	);

	// Kept for good under the name r15/lib.php serves (R15_PHOTOS=1); never asked for again.
	$kept = R15_ROOT . '/photos/msan/' . basename( r15_kept( $url ) );
	wp_mkdir_p( dirname( $kept ) );
	copy( $file, $kept );
	chmod( $kept, 0600 );
	r15_ledger(
		static function ( $d ) use ( $url, $kept, $size ) {
			$d['msan']['files'][ $url ] = array( 'file' => basename( $kept ), 'bytes' => filesize( $kept ), 'sha256' => hash_file( 'sha256', $kept ), 'size' => $size ? $size[0] . 'x' . $size[1] : '', 'type' => $size['mime'] ?? '' );

			return array( $d, null );
		}
	);
}

r15_info( 'privitci: ' . wp_json_encode( $native ) );
$ok = array_filter( $native, static fn( $n ) => 'attachment' === $n['type'] && str_starts_with( (string) $n['mime'], 'image/' ) && '' !== $n['dims'] && $n['dims'] === $n['meta'] && 0 === $n['sizes'] && $n['sha'] && $n['source'] );
r10_check( 3 === count( $atts ) && count( $ok ) === count( $atts ), 'nativni privitci u medijateci: original (dimenzije = metapodaci), bez veličina, SHA-256, izvorna adresa', count( $ok ) . ' / ' . count( $atts ) );
[ $sizes, $files, $extra ] = r15_originals( r15_attachments() );
r10_check( 0 === $sizes && 0 === $extra && count( $atts ) === $files, 'bez dodatnih veličina i -scaled kopija', "veličina $sizes, datoteka $files, dodatnih $extra" );

r15_info( sprintf( 'ukupno %.0f s; stvarni zahtjevi: %d (specifikacije %d, fotografije %d)', microtime( true ) - $t0, count( $GLOBALS['live'] ), count( $specs_req ), count( $photos ) ) );
r10_summary();
