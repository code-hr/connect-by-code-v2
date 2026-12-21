<?php
/**
 * R04 helpers. Runs only in the isolated WordPress of korak-r04.sh (tests/lib/wp-sandbox.sh), from its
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
use ConnectByCode\Suppliers\Catalog;
use ConnectByCode\Suppliers\Sources;

if ( 'cbc-sandbox.invalid' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! str_contains( (string) getcwd(), '/cbc-sandbox/korak-r04.' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r04.' ) ) {
	echo "FAIL  R04 radi samo u izoliranom WordPressu (tests/lib/wp-sandbox.sh)\n";
	exit( 1 );
}

const R04_HOST = 'feeds.cbc-r04.invalid';

define( 'R04_DIR', (string) getcwd() );
define( 'R04_FEEDS', R04_DIR . '/feeds' );

add_filter( 'pre_wp_mail', '__return_false' );

/** Answers every HTTP request of this process: feeds from ./feeds, anything else refused. */
function r04_feeds(): void {
	remove_all_filters( 'pre_http_request' );
	add_filter( 'pre_http_request', 'r04_answer', 10, 3 );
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
function r04_answer( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	$name = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	$sent = array_change_key_case( (array) ( $args['headers'] ?? array() ) );

	file_put_contents( R04_DIR . '/requests.log', wp_json_encode( array( 'url' => $url, 'match' => (string) ( $sent['if-none-match'] ?? '' ) ) ) . "\n", FILE_APPEND );

	if ( 'www.microline.hr' === $host && str_ends_with( $name, 'Report.ItemData.ashx' ) ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$item = R04_FEEDS . '/microline-ItemData.xml'; // The attached test answer (no item key inside, as Microline's).

		// R04g: ItemData that dies with the process (.kill), times out (.timeout), is slow (.delay, seconds)
		// or has no data for the first N items asked (.warnfirst N; .seen counts them).
		if ( is_file( $item . '.kill' ) ) {
			unlink( $item . '.kill' );
			posix_kill( getmypid(), 9 );
		}

		if ( is_file( $item . '.timeout' ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 40001 milliseconds with 0 bytes received' );
		}

		if ( is_file( $item . '.delay' ) ) {
			sleep( (int) file_get_contents( $item . '.delay' ) );
		}

		if ( is_file( $item . '.warnfirst' ) && 'cbc-provjera-prijave' !== ( $query['itemKey'] ?? '' ) ) {
			$seen = 1 + ( is_file( $item . '.seen' ) ? (int) file_get_contents( $item . '.seen' ) : 0 );
			file_put_contents( $item . '.seen', (string) $seen );
		}

		if ( isset( $seen ) && $seen <= (int) file_get_contents( $item . '.warnfirst' ) ) {
			return array( 'headers' => array(), 'body' => '<?xml version="1.0"?><items><warning>Artikl nije pronađen.</warning></items>', 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}

		// A test that makes Microline fail (r04_status()) gets that status for every item.
		if ( is_file( $item . '.status' ) ) {
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => (int) file_get_contents( $item . '.status' ), 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}

		// The login check asks for an item that does not exist, as Microline answers it; so does every
		// item until a test puts the answer in place.
		return array(
			'headers'  => array(),
			'body'     => 'cbc-provjera-prijave' !== ( $query['itemKey'] ?? '' ) && is_file( $item ) ? (string) file_get_contents( $item ) : '<?xml version="1.0"?><items><warning>Artikl nije pronađen.</warning></items>',
			'response' => array( 'code' => 200, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	if ( 'www.microline.hr' === $host && 1 === preg_match( '/Report\.([A-Za-z]+)\.ashx$/', $name, $report ) ) {
		$file = R04_FEEDS . '/microline-' . $report[1] . '.xml'; // Local copies of the fixtures, never the supplier.
	} elseif ( R04_HOST === $host ) {
		$file = R04_FEEDS . '/' . $name;
	} elseif ( str_ends_with( $host, '.cbc-r04.invalid' ) ) {
		$file = R04_DIR . '/photos/' . $host . '/' . $name;
	} else {
		return new WP_Error( 'http_request_failed', 'R04: bez HTTP zahtjeva izvan testa' );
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
r04_feeds();

$GLOBALS['r04_ok']   = 0;
$GLOBALS['r04_fail'] = 0;

function r04_check( bool $ok, string $label, string $detail = '' ): void {
	++$GLOBALS[ $ok ? 'r04_ok' : 'r04_fail' ];
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
}

function r04_summary(): void {
	echo 'SUMMARY ok=' . (int) $GLOBALS['r04_ok'] . ' fail=' . (int) $GLOBALS['r04_fail'] . "\n";
}

/** Product row of the test feeds: sifra, naziv, grupa, vpc, kolicina. */
function r04_row( string $prefix, int $i, float $add = 0.0 ): array {
	return array(
		'sifra'    => sprintf( '%s-%05d', $prefix, $i ),
		'naziv'    => 'Proizvod ' . $prefix . ' ' . $i,
		'grupa'    => $i <= 20 ? 'Odabrano' : 'Grupa ' . ( $i % 1500 ),
		'vpc'      => number_format( 10 + $i % 300 + $add, 2, '.', '' ),
		'kolicina' => (string) ( 5 + $i % 40 ),
	);
}

/** @param iterable<array<string, string>> $rows */
function r04_csv( string $name, iterable $rows ): void {
	$handle = fopen( R04_FEEDS . '/' . $name, 'wb' );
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
function r04_json( string $name, array $rows ): void {
	file_put_contents( R04_FEEDS . '/' . $name, (string) wp_json_encode( array( 'products' => $rows ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
}

/** @param list<array<string, string>> $rows */
function r04_xml( string $name, array $rows ): void {
	$out = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<katalog>\n";

	foreach ( $rows as $row ) {
		$out .= "  <proizvod>\n";

		foreach ( $row as $key => $value ) {
			$out .= '    <' . $key . '>' . htmlspecialchars( $value, ENT_XML1 ) . '</' . $key . ">\n";
		}

		$out .= "  </proizvod>\n";
	}

	file_put_contents( R04_FEEDS . '/' . $name, $out . "</katalog>\n" );
}

/** The served answer of a feed: a status other than 200, or 0 to serve the file again. */
function r04_status( string $name, int $status ): void {
	$file = R04_FEEDS . '/' . $name . '.status';

	if ( 0 === $status ) {
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	} else {
		file_put_contents( $file, (string) $status );
	}
}

function r04_url( string $name ): string {
	return 'https://' . R04_HOST . '/' . $name;
}

/**
 * Every queued job of the local hub (not the schedule check), waits and retries included, as a queue runner
 * that never sleeps would run them.
 *
 * @return list<array{type: string, status: string}>
 */
function r04_jobs( int $guard = 60 ): array {
	global $wpdb;

	$ran = array();

	while ( $guard-- > 0 ) {
		$id = (int) $wpdb->get_var( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY scheduled_date_gmt, action_id LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $id ) {
			break;
		}

		$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
		$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $id ) ) );
		ActionScheduler_QueueRunner::instance()->process_action( $id, 'cbc-r04' );
		$monitor->detach();

		$ran[] = array(
			'type'   => substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), 8 ),
			'status' => (string) ActionScheduler::store()->get_status( (string) $id ),
		);
	}

	return $ran;
}

/** The shop's queued import steps, run until none is left. */
function r04_imports( int $guard = 300 ): int {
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

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r04' );
		++$ran;
	}

	return $ran;
}

function r04_call( string $method, string $path, ?array $body = null ): array {
	$answer = Hub_Client::request( $method, $path, $body, 30 );

	return is_wp_error( $answer ) ? array( 'error' => $answer->get_error_message() ) : (array) $answer;
}

function r04_id( string $supplier ): int {
	return (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
}

/** @return array<string, mixed> */
function r04_catalog( string $supplier ): array {
	return (array) Db::row( 'SELECT * FROM {catalogs} WHERE connection_id = ?', array( r04_id( $supplier ) ) );
}

function r04_active( string $supplier ): int {
	return (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r04_id( $supplier ) ) );
}

/**
 * Hub rows of a supplier as they stand (sku, active, price, stock, content hash), to compare.
 */
function r04_rows( string $supplier ): string {
	return md5( (string) wp_json_encode( Db::lists( 'SELECT sku, active, price, stock, content_hash FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r04_id( $supplier ) ) ) ) );
}

/**
 * The shop's products of the supplier by status, and a fingerprint of their price, stock and status.
 *
 * @return array{publish: int, draft: int, other: int, hash: string}
 */
function r04_shop( string $supplier ): array {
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

function r04_shop_text( array $shop ): string {
	return 'objavljeno ' . $shop['publish'] . ', skica ' . $shop['draft'];
}

/**
 * A connected own supplier with a saved choice: the wizard's calls, then the shop's first import.
 *
 * @param list<string>|null     $only   Category names to choose; every category when null.
 * @param array<string, string> $fields More mapped keys (e.g. a photo column => images).
 * @param array<string, mixed>  $extra  More settings (variations).
 */
function r04_connect( string $supplier, string $label, string $file, string $offers = '', ?array $only = null, array $fields = array(), array $extra = array(), ?array $keys = null, ?array $base = null ): array {
	$credentials = array(
		'label' => $label,
		'mode'  => 'link',
		'url'   => r04_url( $file ),
	) + ( '' !== $offers ? array( 'offers_url' => r04_url( $offers ) ) : array() );

	$saved = r04_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => $credentials ) );
	r04_jobs();

	if ( isset( $saved['error'] ) ) {
		return $saved;
	}

	r04_call( 'POST', "/v1/connections/{$supplier}/keys", $keys ?? array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) );
	r04_jobs();

	$catalog    = r04_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$categories = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( is_array( $node ) && ( null === $only || in_array( (string) ( $node[2] ?? '' ), $only, true ) ) ) {
			$categories[] = (string) $node[0];
		}
	}

	$answer = r04_call(
		'POST',
		"/v1/connections/{$supplier}/settings",
		array(
			'categories' => $categories,
			'fields'     => ( $base ?? array(
				'sifra'    => 'sku',
				'naziv'    => 'name',
				'vpc'      => 'regular_price',
				'kolicina' => 'stock_quantity',
			) ) + $fields,
			'intake'     => Settings::intake(),
		) + $extra
	);
	r04_jobs(); // Settings that change the catalog's shape (variations) rebuild it before the first import.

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
	r04_imports();

	return $answer;
}

/** A refresh of the supplier's catalog, as the schedule queues it; its jobs run to the end. */
function r04_refresh( string $supplier ): array {
	Catalogs::queue( r04_id( $supplier ) );

	return r04_jobs();
}

/**
 * The shop's change run of the supplier, as the quarter-hour check starts it once the price pass the
 * refresh queued (Import::offers_soon) has ended.
 */
function r04_sync( string $supplier ): bool {
	r04_imports();
	$started = Import::changes( $supplier );
	r04_imports();

	return $started;
}

/**
 * The shop's log rows of the supplier since $after (id), newest last.
 *
 * @return list<array{event: string, message: string}>
 */
function r04_log( string $supplier, int $after ): array {
	global $wpdb;

	ConnectByCode\Logs\Log::pull();

	return $wpdb->get_results( $wpdb->prepare( "SELECT event, message FROM {$wpdb->prefix}cbc_logs WHERE supplier = %s AND id > %d ORDER BY id", $supplier, $after ), ARRAY_A );
}

function r04_log_last(): int {
	global $wpdb;

	return (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$wpdb->prefix}cbc_logs" );
}

/**
 * The V1 wizard's save of a mapping (Wizard::save without the request): the hub's settings, then a
 * background rewrite only when the content mapping changed.
 *
 * @param array<string, mixed> $fields
 */
function r04_remap( string $supplier, array $fields ): bool {
	$current  = (array) ( r04_call( 'GET', "/v1/connections/{$supplier}/catalog" )['settings'] ?? array() );
	$settings = array(
		'categories' => array_map( 'strval', (array) ( $current['categories'] ?? array() ) ),
		'woo'        => array(),
		'fields'     => $fields,
	);
	$saved    = Catalog::save( $supplier, $settings );

	if ( is_wp_error( $saved ) ) {
		echo 'INFO  ' . $saved->get_error_message() . "\n";

		return false;
	}

	$remap = Import::content_mapping_changed( $supplier, $settings['fields'], $settings['woo'], array() );

	if ( $remap ) {
		Import::request_rewrite( $supplier );
	}

	Import::remember_content_fingerprint( $supplier, $settings['fields'], $settings['woo'], array() );

	return $remap;
}
