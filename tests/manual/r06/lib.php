<?php
/**
 * R06 helpers. Runs only in the isolated WordPress of korak-r06.sh (tests/lib/wp-sandbox.sh), from its
 * sandbox folder: supplier files are served from ./feeds by a pre_http_request answer in this process, so no
 * request leaves it. Own suppliers (Custom) read CSV, JSON and XML through the same code as in a shop.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

if ( 'cbc-sandbox.invalid' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! str_contains( (string) getcwd(), '/cbc-sandbox/korak-r06.' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r06.' ) ) {
	echo "FAIL  R06 radi samo u izoliranom WordPressu (tests/lib/wp-sandbox.sh)\n";
	exit( 1 );
}

const R06_HOST = 'feeds.cbc-r06.invalid';
const R06_A    = 'c0000000a';
const R06_B    = 'c0000000b';
const R06_C    = 'c0000000c';
const R06_D    = 'c0000000d';
const R06_F    = 'c0000000f';

define( 'R06_FEEDS', getcwd() . '/feeds' );

add_filter( 'pre_wp_mail', '__return_false' );

/** Answers every HTTP request of this process: feeds from ./feeds, anything else refused. */
function r06_feeds(): void {
	remove_all_filters( 'pre_http_request' );
	add_filter( 'pre_http_request', 'r06_answer', 10, 3 );
}

/**
 * @param false|array|WP_Error $pre
 * @param array<string, mixed> $args
 * @return array<string, mixed>|WP_Error
 */
function r06_answer( $pre, $args, $url ) {
	if ( R06_HOST !== wp_parse_url( $url, PHP_URL_HOST ) ) {
		return new WP_Error( 'http_request_failed', 'R06: bez HTTP zahtjeva izvan testa' );
	}

	$file   = R06_FEEDS . '/' . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	$status = is_file( $file . '.status' ) ? (int) file_get_contents( $file . '.status' ) : ( is_file( $file ) ? 200 : 404 );

	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		if ( 200 === $status ) {
			copy( $file, $args['filename'] );
		} else {
			file_put_contents( $args['filename'], 'Greška ' . $status );
		}
	}

	return array(
		'headers'  => array(),
		'body'     => empty( $args['stream'] ) && 200 === $status ? (string) file_get_contents( $file ) : '',
		'response' => array(
			'code'    => $status,
			'message' => '',
		),
		'cookies'  => array(),
		'filename' => $args['filename'] ?? null,
	);
}

// The license was activated by setup (signed test key); later processes only read it.
r06_feeds();

$GLOBALS['r06_ok']   = 0;
$GLOBALS['r06_fail'] = 0;

function r06_check( bool $ok, string $label, string $detail = '' ): void {
	++$GLOBALS[ $ok ? 'r06_ok' : 'r06_fail' ];
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
}

function r06_summary(): void {
	echo 'SUMMARY ok=' . (int) $GLOBALS['r06_ok'] . ' fail=' . (int) $GLOBALS['r06_fail'] . "\n";
}

/** Product row of the test feeds: sifra, naziv, grupa, vpc, kolicina. */
function r06_row( string $prefix, int $i, float $add = 0.0 ): array {
	return array(
		'sifra'    => sprintf( '%s-%05d', $prefix, $i ),
		'naziv'    => 'Proizvod ' . $prefix . ' ' . $i,
		'grupa'    => $i <= 20 ? 'Odabrano' : 'Grupa ' . ( $i % 1500 ),
		'vpc'      => number_format( 10 + $i % 300 + $add, 2, '.', '' ),
		'kolicina' => (string) ( 5 + $i % 40 ),
	);
}

/** @param iterable<array<string, string>> $rows */
function r06_csv( string $name, iterable $rows ): void {
	$handle = fopen( R06_FEEDS . '/' . $name, 'wb' );
	$head   = true;

	foreach ( $rows as $row ) {
		if ( $head ) {
			fputcsv( $handle, array_keys( $row ), ',', '"', '\\' );
			$head = false;
		}

		fputcsv( $handle, array_values( $row ), ',', '"', '\\' );
	}

	fclose( $handle );
}

/** @param list<array<string, string>> $rows */
function r06_json( string $name, array $rows ): void {
	file_put_contents( R06_FEEDS . '/' . $name, (string) wp_json_encode( array( 'products' => $rows ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
}

/** @param list<array<string, string>> $rows */
function r06_xml( string $name, array $rows ): void {
	$out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<katalog>\n";

	foreach ( $rows as $row ) {
		$out .= "  <proizvod>\n";

		foreach ( $row as $key => $value ) {
			$out .= '    <' . $key . '>' . htmlspecialchars( $value, ENT_XML1 ) . '</' . $key . ">\n";
		}

		$out .= "  </proizvod>\n";
	}

	file_put_contents( R06_FEEDS . '/' . $name, $out . "</katalog>\n" );
}

/** The served answer of a feed: a status other than 200, or 0 to serve the file again. */
function r06_status( string $name, int $status ): void {
	$file = R06_FEEDS . '/' . $name . '.status';

	if ( 0 === $status ) {
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	} else {
		file_put_contents( $file, (string) $status );
	}
}

function r06_url( string $name ): string {
	return 'https://' . R06_HOST . '/' . $name;
}

/**
 * Every queued job of the local hub (not the schedule check), waits and retries included, as a queue runner
 * that never sleeps would run them.
 *
 * @return list<array{type: string, status: string}>
 */
function r06_jobs( int $guard = 60 ): array {
	global $wpdb;

	$ran = array();

	while ( $guard-- > 0 ) {
		$id = (int) $wpdb->get_var( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY scheduled_date_gmt, action_id LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $id ) {
			break;
		}

		$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
		$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $id ) ) );
		ActionScheduler_QueueRunner::instance()->process_action( $id, 'cbc-r06' );
		$monitor->detach();

		$ran[] = array(
			'type'   => substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), 8 ),
			'status' => (string) ActionScheduler::store()->get_status( (string) $id ),
		);
	}

	return $ran;
}

/** The shop's queued import steps, run until none is left. */
function r06_imports( int $guard = 300 ): int {
	$ran = 0;

	while ( $ran < $guard ) {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => 'cbc_import',
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			),
			'ids'
		);

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r06' );
		++$ran;
	}

	return $ran;
}

function r06_call( string $method, string $path, ?array $body = null ): array {
	$answer = Hub_Client::request( $method, $path, $body, 30 );

	return is_wp_error( $answer ) ? array( 'error' => $answer->get_error_message() ) : (array) $answer;
}

function r06_id( string $supplier ): int {
	return (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
}

/** @return array<string, mixed> */
function r06_catalog( string $supplier ): array {
	return (array) Db::row( 'SELECT * FROM {catalogs} WHERE connection_id = ?', array( r06_id( $supplier ) ) );
}

function r06_active( string $supplier ): int {
	return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r06_id( $supplier ) ) );
}

/**
 * Hub rows of a supplier as they stand (sku, active, price, stock, content hash), to compare.
 */
function r06_rows( string $supplier ): string {
	return md5( (string) wp_json_encode( Db::lists( 'SELECT sku, active, price, stock, content_hash FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r06_id( $supplier ) ) ) ) );
}

/**
 * The shop's products of the supplier by status, and a fingerprint of their price, stock and status.
 *
 * @return array{publish: int, draft: int, other: int, hash: string}
 */
function r06_shop( string $supplier ): array {
	global $wpdb;

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT l.sku, p.post_status, MAX(CASE WHEN m.meta_key = '_regular_price' THEN m.meta_value END) AS price, MAX(CASE WHEN m.meta_key = '_stock' THEN m.meta_value END) AS stock
			FROM {$wpdb->prefix}cbc_products l JOIN {$wpdb->posts} p ON p.ID = l.product_id LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_regular_price', '_stock')
			WHERE l.supplier = %s GROUP BY l.sku, p.post_status ORDER BY l.sku",
			$supplier
		),
		ARRAY_A
	);
	$out  = array(
		'publish' => 0,
		'draft'   => 0,
		'other'   => 0,
		'hash'    => md5( (string) wp_json_encode( $rows ) ),
	);

	foreach ( $rows as $row ) {
		$key = in_array( $row['post_status'], array( 'publish', 'draft' ), true ) ? $row['post_status'] : 'other';
		++$out[ $key ];
	}

	return $out;
}

function r06_shop_text( array $shop ): string {
	return 'objavljeno ' . $shop['publish'] . ', skica ' . $shop['draft'];
}

/**
 * A connected own supplier with a saved choice: the wizard's calls, then the shop's first import.
 *
 * @param list<string>|null $only Category names to choose; every category when null.
 */
function r06_connect( string $supplier, string $label, string $file, string $offers = '', ?array $only = null ): array {
	$credentials = array(
		'label' => $label,
		'mode'  => 'link',
		'url'   => r06_url( $file ),
	) + ( '' !== $offers ? array( 'offers_url' => r06_url( $offers ) ) : array() );

	$saved = r06_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => $credentials ) );
	r06_jobs();

	if ( isset( $saved['error'] ) ) {
		return $saved;
	}

	r06_call( 'POST', "/v1/connections/{$supplier}/keys", array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
	r06_jobs();

	$catalog    = r06_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$categories = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( is_array( $node ) && ( null === $only || in_array( (string) ( $node[2] ?? '' ), $only, true ) ) ) {
			$categories[] = (string) $node[0];
		}
	}

	$answer = r06_call(
		'POST',
		"/v1/connections/{$supplier}/settings",
		array(
			'categories' => $categories,
			'fields'     => array(
				'sifra'    => 'sku',
				'naziv'    => 'name',
				'vpc'      => 'regular_price',
				'kolicina' => 'stock_quantity',
			),
			'intake'     => Settings::intake(),
		)
	);
	r06_jobs(); // The first mapping names the rows in the background (Custom_Identity) before the import reads them.

	Sources::save(
		$supplier,
		array(
			'label'              => $label,
			'logo'               => '',
			'connection'         => 'connected',
			'products'           => 0,
			'categories'         => count( $categories ),
			'catalog_categories' => count( (array) ( $catalog['categories'] ?? array() ) ),
			'saved_at'           => time(),
			'import_quantity'    => true,
		)
	);

	Import::start( $supplier );
	r06_imports();

	return $answer;
}

/** A refresh of the supplier's catalog, as the schedule queues it; its jobs run to the end. */
function r06_refresh( string $supplier ): array {
	Catalogs::queue( r06_id( $supplier ) );

	return r06_jobs();
}

/**
 * The shop's change run of the supplier, as the quarter-hour check starts it once the price pass the
 * refresh queued (Import::offers_soon) has ended.
 */
function r06_sync( string $supplier ): bool {
	r06_imports();
	$started = Import::changes( $supplier );
	r06_imports();

	return $started;
}

/**
 * The shop's log rows of the supplier since $after (id), newest last.
 *
 * @return list<array{event: string, message: string}>
 */
function r06_log( string $supplier, int $after ): array {
	global $wpdb;

	ConnectByCode\Logs\Log::pull();

	return $wpdb->get_results( $wpdb->prepare( "SELECT event, message FROM {$wpdb->prefix}cbc_logs WHERE supplier = %s AND id > %d ORDER BY id", $supplier, $after ), ARRAY_A );
}

function r06_log_last(): int {
	global $wpdb;

	return (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}cbc_logs" );
}
