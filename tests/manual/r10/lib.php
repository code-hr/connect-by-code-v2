<?php
/**
 * R10 helpers. Runs only in the isolated WordPress of korak-r10.sh (tests/lib/wp-sandbox.sh), from its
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

// R08, R08b and R11 reuse these helpers in their own sandboxes (korak-r08.sh, korak-r08b.sh, korak-r11.sh), isolated the same way.
$r10_step = defined( 'CBC_SANDBOX_STEP' ) ? CBC_SANDBOX_STEP : 'korak-r10';

if ( ! in_array( $r10_step, array( 'korak-r10', 'korak-r08', 'korak-r08b', 'korak-r11', 'korak-r15', 'korak-r17', 'korak-r18-pilot' ), true ) || 'cbc-sandbox.invalid' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! str_contains( (string) getcwd(), '/cbc-sandbox/' . $r10_step . '.' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/' . $r10_step . '.' ) ) {
	echo "FAIL  R10 radi samo u izoliranom WordPressu (tests/lib/wp-sandbox.sh)\n";
	exit( 1 );
}

// PHP 8.0/8.1 (compatibility runs): no peak reset, so memory peaks there are cumulative (information only).
if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
	function memory_reset_peak_usage(): void {} // phpcs:ignore
}

const R10_HOST = 'feeds.cbc-r10.invalid';
const R10_S    = 'c00000010';

define( 'R10_DIR', (string) getcwd() );
define( 'R10_FEEDS', R10_DIR . '/feeds' );

add_filter( 'pre_wp_mail', '__return_false' );

/** Answers every HTTP request of this process: feeds from ./feeds, anything else refused. */
function r10_feeds(): void {
	remove_all_filters( 'pre_http_request' );
	add_filter( 'pre_http_request', 'r10_answer', 10, 3 );
}

/**
 * Supplier files and photos of the test hosts. Photos live in ./photos/<host>/<name>; NAME.status serves
 * another status (with NAME.headers as JSON), and a request with the photo's ETag gets 304. Every request
 * is written to ./requests.log (one JSON line), so later processes can count them.
 *
 * @param false|array|WP_Error $pre
 * @param array<string, mixed> $args
 * @return array<string, mixed>|WP_Error
 */
function r10_answer( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	$name = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	$sent = array_change_key_case( (array) ( $args['headers'] ?? array() ) );

	file_put_contents( R10_DIR . '/requests.log', wp_json_encode( array( 'url' => $url, 'match' => (string) ( $sent['if-none-match'] ?? '' ) ) ) . "\n", FILE_APPEND );

	if ( R10_HOST === $host ) {
		$file = R10_FEEDS . '/' . $name;
	} elseif ( str_ends_with( $host, '.cbc-r10.invalid' ) ) {
		$file = R10_DIR . '/photos/' . $host . '/' . $name;
	} else {
		return new WP_Error( 'http_request_failed', 'R10: bez HTTP zahtjeva izvan testa' );
	}

	$status  = is_file( $file . '.status' ) ? (int) file_get_contents( $file . '.status' ) : ( is_file( $file ) ? 200 : 404 );
	$headers = is_file( $file . '.headers' ) ? (array) json_decode( (string) file_get_contents( $file . '.headers' ), true ) : array();
	$etag    = 200 === $status ? '"' . md5_file( $file ) . '"' : '';

	if ( '' !== $etag ) {
		$headers['etag'] = $etag;

		if ( $etag === (string) ( $sent['if-none-match'] ?? '' ) ) {
			$status = 304;
		}
	}

	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		if ( 200 === $status ) {
			copy( $file, $args['filename'] );
		} else {
			file_put_contents( $args['filename'], 304 === $status ? '' : '<html>Greška ' . $status . '</html>' );
		}
	}

	return array(
		'headers'  => $headers,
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
r10_feeds();

$GLOBALS['r10_ok']   = 0;
$GLOBALS['r10_fail'] = 0;

function r10_check( bool $ok, string $label, string $detail = '' ): void {
	++$GLOBALS[ $ok ? 'r10_ok' : 'r10_fail' ];
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
}

function r10_summary(): void {
	echo 'SUMMARY ok=' . (int) $GLOBALS['r10_ok'] . ' fail=' . (int) $GLOBALS['r10_fail'] . "\n";
}

/** Product row of the test feeds: sifra, naziv, grupa, vpc, kolicina. */
function r10_row( string $prefix, int $i, float $add = 0.0 ): array {
	return array(
		'sifra'    => sprintf( '%s-%05d', $prefix, $i ),
		'naziv'    => 'Proizvod ' . $prefix . ' ' . $i,
		'grupa'    => $i <= 20 ? 'Odabrano' : 'Grupa ' . ( $i % 1500 ),
		'vpc'      => number_format( 10 + $i % 300 + $add, 2, '.', '' ),
		'kolicina' => (string) ( 5 + $i % 40 ),
	);
}

/** @param iterable<array<string, string>> $rows */
function r10_csv( string $name, iterable $rows ): void {
	$handle = fopen( R10_FEEDS . '/' . $name, 'wb' );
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
function r10_json( string $name, array $rows ): void {
	file_put_contents( R10_FEEDS . '/' . $name, (string) wp_json_encode( array( 'products' => $rows ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
}

/** @param list<array<string, string>> $rows */
function r10_xml( string $name, array $rows ): void {
	$out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<katalog>\n";

	foreach ( $rows as $row ) {
		$out .= "  <proizvod>\n";

		foreach ( $row as $key => $value ) {
			$out .= '    <' . $key . '>' . htmlspecialchars( $value, ENT_XML1 ) . '</' . $key . ">\n";
		}

		$out .= "  </proizvod>\n";
	}

	file_put_contents( R10_FEEDS . '/' . $name, $out . "</katalog>\n" );
}

/** The served answer of a feed: a status other than 200, or 0 to serve the file again. */
function r10_status( string $name, int $status ): void {
	$file = R10_FEEDS . '/' . $name . '.status';

	if ( 0 === $status ) {
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	} else {
		file_put_contents( $file, (string) $status );
	}
}

function r10_url( string $name ): string {
	return 'https://' . R10_HOST . '/' . $name;
}

/**
 * Every queued job of the local hub (not the schedule check), waits and retries included, as a queue runner
 * that never sleeps would run them.
 *
 * @return list<array{type: string, status: string}>
 */
/**
 * What Action Scheduler's queue runner does after its batch (clear_caches()): the runtime object cache
 * goes, so one test process running thousands of actions holds no more than a real runner request.
 */
function r10_clear_caches(): void {
	if ( function_exists( 'wp_cache_flush_runtime' ) ) {
		wp_cache_flush_runtime();
	}
}

/** Runs one action and keeps its own memory peak above the memory before it (R08_STATICS). */
function r10_process( int $id, string $context ): void {
	$name = (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook();
	$base = memory_get_usage();
	memory_reset_peak_usage();
	ActionScheduler_QueueRunner::instance()->process_action( $id, $context );
	$peak = memory_get_peak_usage() - $base;
	$key  = $name . ' #' . $id;

	$GLOBALS['r10_peaks'][ $key ] = max( $GLOBALS['r10_peaks'][ $key ] ?? 0, $peak );
}

function r10_jobs( int $guard = 60 ): array {
	global $wpdb;

	$ran = array();

	while ( $guard-- > 0 ) {
		$id = (int) $wpdb->get_var( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY scheduled_date_gmt, action_id LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $id ) {
			break;
		}

		$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
		$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $id ) ) );
		r10_process( $id, 'cbc-r10' );
		$monitor->detach();
		r10_clear_caches();

		$ran[] = array(
			'type'   => substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), 8 ),
			'status' => (string) ActionScheduler::store()->get_status( (string) $id ),
		);
	}

	return $ran;
}

/** The shop's queued import steps, run until none is left. */
function r10_imports( int $guard = 0 ): int {
	$guard = $guard > 0 ? $guard : max( 300, intdiv( (int) getenv( "R08_N" ), 25 ) ); // Large measurements need more steps.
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

		r10_process( (int) $ids[0], 'cbc-r10' );
		r10_clear_caches();
		++$ran;
	}

	return $ran;
}

function r10_call( string $method, string $path, ?array $body = null ): array {
	$answer = Hub_Client::request( $method, $path, $body, 30 );

	return is_wp_error( $answer ) ? array( 'error' => $answer->get_error_message() ) : (array) $answer;
}

function r10_id( string $supplier ): int {
	return (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
}

/** @return array<string, mixed> */
function r10_catalog( string $supplier ): array {
	return (array) Db::row( 'SELECT * FROM {catalogs} WHERE connection_id = ?', array( r10_id( $supplier ) ) );
}

function r10_active( string $supplier ): int {
	return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r10_id( $supplier ) ) );
}

/**
 * Hub rows of a supplier as they stand (sku, active, price, stock, content hash), to compare.
 */
function r10_rows( string $supplier ): string {
	return md5( (string) wp_json_encode( Db::lists( 'SELECT sku, active, price, stock, content_hash FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r10_id( $supplier ) ) ) ) );
}

/**
 * The shop's products of the supplier by status, and a fingerprint of their price, stock and status.
 *
 * @return array{publish: int, draft: int, other: int, hash: string}
 */
function r10_shop( string $supplier ): array {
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

function r10_shop_text( array $shop ): string {
	return 'objavljeno ' . $shop['publish'] . ', skica ' . $shop['draft'];
}

/**
 * A connected own supplier with a saved choice: the wizard's calls, then the shop's first import.
 *
 * @param list<string>|null     $only   Category names to choose; every category when null.
 * @param array<string, string> $fields More mapped keys (e.g. a photo column => images).
 * @param array<string, mixed>  $extra  More settings (variations).
 */
function r10_connect( string $supplier, string $label, string $file, string $offers = '', ?array $only = null, array $fields = array(), array $extra = array() ): array {
	$credentials = array(
		'label' => $label,
		'mode'  => 'link',
		'url'   => r10_url( $file ),
	) + ( '' !== $offers ? array( 'offers_url' => r10_url( $offers ) ) : array() );

	$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => $credentials ) );
	r10_jobs();

	if ( isset( $saved['error'] ) ) {
		return $saved;
	}

	r10_call( 'POST', "/v1/connections/{$supplier}/keys", array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
	r10_jobs();

	$catalog    = r10_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$categories = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( is_array( $node ) && ( null === $only || in_array( (string) ( $node[2] ?? '' ), $only, true ) ) ) {
			$categories[] = (string) $node[0];
		}
	}

	$answer = r10_call(
		'POST',
		"/v1/connections/{$supplier}/settings",
		array(
			'categories' => $categories,
			'fields'     => array(
				'sifra'    => 'sku',
				'naziv'    => 'name',
				'vpc'      => 'regular_price',
				'kolicina' => 'stock_quantity',
			) + $fields,
			'intake'     => Settings::intake(),
		) + $extra
	);
	r10_jobs(); // Settings that change the catalog's shape (variations) rebuild it before the first import.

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
	r10_imports();

	return $answer;
}

/** A refresh of the supplier's catalog, as the schedule queues it; its jobs run to the end. */
function r10_refresh( string $supplier ): array {
	Catalogs::queue( r10_id( $supplier ) );

	return r10_jobs();
}

/**
 * The shop's change run of the supplier, as the quarter-hour check starts it once the price pass the
 * refresh queued (Import::offers_soon) has ended.
 */
function r10_sync( string $supplier ): bool {
	r10_imports();
	$started = Import::changes( $supplier );
	r10_imports();

	return $started;
}

/**
 * The shop's log rows of the supplier since $after (id), newest last.
 *
 * @return list<array{event: string, message: string}>
 */
function r10_log( string $supplier, int $after ): array {
	global $wpdb;

	ConnectByCode\Logs\Log::pull();

	return $wpdb->get_results( $wpdb->prepare( "SELECT event, message FROM {$wpdb->prefix}cbc_logs WHERE supplier = %s AND id > %d ORDER BY id", $supplier, $after ), ARRAY_A );
}

function r10_log_last(): int {
	global $wpdb;

	return (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}cbc_logs" );
}

/**
 * A mapping as an older version stored it (2.1.8): merged keys are kept when saved again unchanged, never
 * newly saved. Written straight into the connection's settings, as an upgraded shop has it.
 *
 * @param array<string, mixed> $fields
 */
function r10_stored_fields( string $supplier, array $fields ): void {
	$id    = r10_id( $supplier );
	$saved = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id ) ), true );
	$saved = is_array( $saved ) ? $saved : array();

	$saved['fields'] = $fields;
	Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( $saved ), $id ) );
	ConnectByCode\Hub\Catalog\Feed::forget_keeps();
}
