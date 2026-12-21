<?php
/**
 * Shared by the P4 steps (korak-2-1-p4.sh): the P2/P3 test environment (own wp_cbctest_ tables, signed test
 * license, supplier addresses on the fixture server, private folder of the sandbox), kept across processes:
 * the tables are made by the setup step and dropped by the teardown step only.
 *
 * The shop's own queue runners never run the test's jobs: four placeholder claims are held (V1 allows four
 * concurrent batches, Action Scheduler starts none while that many are claimed), and taken again by every
 * step, since Action Scheduler releases claims older than five minutes.
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Hub\Tables;

require dirname( __DIR__ ) . '/p2/local-env.php';
require dirname( __DIR__ ) . '/p3/local-net.php';

const CBC_P4_BIG  = 'c0000b4b4';
const CBC_P4_HUGE = 'c0000f00d';
const CBC_P4_SFTP = 'c0000f5f5';
const CBC_P4_GONE = 'c0000dead';

/**
 * @return array{sbx: string, fix: int, sftp: int, feeds: string}
 */
function cbc_p4_boot( array $args, string $plan = 'business' ): array {
	global $wpdb;

	$env = array(
		'sbx'   => (string) ( $args[1] ?? '' ),
		'fix'   => (int) ( $args[2] ?? 0 ),
		'sftp'  => (int) ( $args[3] ?? 0 ),
		'feeds' => 'http://localhost:' . (int) ( $args[2] ?? 0 ) . '/feeds/',
	);

	if ( ! str_contains( $env['sbx'], '/cbc-sandbox/korak-2-1-p4.' ) ) {
		throw new RuntimeException( 'P4: nije mapa sandboxa' );
	}

	cbc_p3_private( $env['sbx'] . '/private' );
	cbc_p2_license( $plan );
	cbc_p3_net( $env['fix'] );

	$wpdb->prefix .= CBC_P2_PREFIX;
	cbc_p4_hold( $env['sbx'] );

	return $env;
}

function cbc_p4_hold( string $sbx ): void {
	$file = $sbx . '/hold.json';

	cbc_p4_release( $sbx );

	$ids = array();

	for ( $i = 0; $i < 4; $i++ ) {
		$id    = as_schedule_single_action( time() + YEAR_IN_SECONDS, 'cbc_p4_hold', array( $i ), 'cbc-p4' );
		$claim = ActionScheduler::store()->stake_claim( 1, as_get_datetime_object( time() + 2 * YEAR_IN_SECONDS ), array( 'cbc_p4_hold' ) );
		$ids[] = array( (int) $id, (int) $claim->get_id() );
	}

	file_put_contents( $file, wp_json_encode( $ids ) );
}

function cbc_p4_release( string $sbx ): void {
	global $wpdb;

	$file = $sbx . '/hold.json';

	foreach ( (array) json_decode( is_file( $file ) ? (string) file_get_contents( $file ) : '[]', true ) as [ $id, $claim ] ) {
		try {
			ActionScheduler::store()->release_claim( new ActionScheduler_ActionClaim( (string) $claim, array() ) );
		} catch ( RuntimeException $gone ) {
			unset( $gone ); // Action Scheduler released it already (claims older than five minutes).
		}
	}

	foreach ( $wpdb->get_col( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook = 'cbc_p4_hold'" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		try {
			ActionScheduler::store()->delete_action( (string) $id );
		} catch ( InvalidArgumentException $gone ) {
			unset( $gone ); // Another step process of the test removed it at the same moment.
		}
	}

	wp_delete_file( $file );
}

/**
 * Prints OK/FAIL; the shell counts the lines.
 */
function cbc_p4_check( string $label, $expected, $actual ): bool {
	$ok = $expected === $actual;
	printf( "%s  %s: očekivano %s, dobiveno %s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ), wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ) );

	return $ok;
}

function cbc_p4_info( string $text ): void {
	echo 'INFO  ' . $text . "\n";
}

function cbc_p4_call( string $method, string $path, ?array $body = null ): array {
	$base = memory_get_usage();
	memory_reset_peak_usage();
	$start  = microtime( true );
	$answer = Hub_Client::request( $method, $path, $body );

	$GLOBALS['cbc_p4_peak'] = max( $GLOBALS['cbc_p4_peak'] ?? 0, memory_get_peak_usage() - $base );

	if ( ! empty( $GLOBALS['cbc_p4_trace'] ) ) {
		printf( "INFO  poziv %s %s: %.1f s, dodatna memorija %.1f MB\n", $method, (string) preg_replace( '#^/v1/connections/[^/]+#', '…', $path ), microtime( true ) - $start, ( memory_get_peak_usage() - $base ) / 1048576 );
	}

	if ( is_wp_error( $answer ) ) {
		printf( "FAIL  %s %s: %s %s\n", $method, $path, $answer->get_error_code(), $answer->get_error_message() );

		return array();
	}

	return (array) $answer;
}

function cbc_p4_id( string $supplier ): int {
	return (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
}

/**
 * Pending jobs of the local hub (not the schedule check), oldest due first.
 *
 * @return list<array{id: int, type: string, args: array}>
 */
function cbc_p4_pending( string $type = '', int $connection = 0 ): array {
	global $wpdb;

	$rows = $wpdb->get_results( "SELECT action_id, hook, args FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY scheduled_date_gmt, action_id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$out  = array();

	foreach ( $rows as $row ) {
		$name = substr( (string) $row['hook'], strlen( 'cbc_hub_' ) );

		$args = (array) json_decode( (string) $row['args'], true );

		$of = (int) ( $args[0]['connection'] ?? 0 );

		// Only the test's jobs (its connections are numbered from CBC_P4_FIRST); the shop's own are never run.
		if ( ( '' === $type || $type === $name ) && ( 0 === $connection || $connection === $of ) && ( 0 === $of || $of >= CBC_P4_FIRST ) ) {
			$out[] = array( 'id' => (int) $row['action_id'], 'type' => $name, 'args' => $args );
		}
	}

	return $out;
}

/**
 * Runs one pending job as Action Scheduler's runner does (with its fatal error monitor), whatever its time.
 *
 * @return array{type: string, attempt: int, seconds: float, status: string}|null
 */
function cbc_p4_one( string $type = '', int $connection = 0 ): ?array {
	$next = cbc_p4_pending( $type, $connection )[0] ?? null;

	if ( null === $next ) {
		return null;
	}

	$monitor = new ActionScheduler_FatalErrorMonitor( ActionScheduler::store() );
	$monitor->attach( new ActionScheduler_ActionClaim( '0', array( $next['id'] ) ) );

	$start = microtime( true );
	ActionScheduler_QueueRunner::instance()->process_action( $next['id'], 'cbc-p4' );
	$monitor->detach();

	return array(
		'type'    => $next['type'],
		'attempt' => (int) ( $next['args'][1] ?? 1 ),
		'seconds' => round( microtime( true ) - $start, 2 ),
		'status'  => (string) ActionScheduler::store()->get_status( (string) $next['id'] ),
	);
}

/**
 * Every pending job until none is left.
 *
 * @return list<array{type: string, attempt: int, seconds: float, status: string}>
 */
function cbc_p4_drain( int $guard = 400 ): array {
	$ran = array();

	while ( $guard-- > 0 ) {
		$base = memory_get_usage();
		memory_reset_peak_usage();
		$one = cbc_p4_one();

		if ( null === $one ) {
			break;
		}

		$ran[]                  = $one + array( 'mb' => round( ( memory_get_peak_usage() - $base ) / 1048576, 1 ) );
		$GLOBALS['cbc_p4_peak'] = max( $GLOBALS['cbc_p4_peak'] ?? 0, memory_get_peak_usage() - $base );
	}

	if ( ! empty( $GLOBALS['cbc_p4_trace'] ) ) {
		foreach ( $ran as $one ) {
			printf( "INFO  posao %s: %.1f s, dodatna memorija %.1f MB\n", $one['type'], $one['seconds'], $one['mb'] );
		}
	}

	return $ran;
}

function cbc_p4_catalog( int $id ): array {
	return (array) Db::row( 'SELECT * FROM {catalogs} WHERE connection_id = ?', array( $id ) );
}

/**
 * @return array{all: int, active: int, skus: int}
 */
function cbc_p4_products( int $id ): array {
	return array(
		'all'    => (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ?', array( $id ) ),
		'active' => (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( $id ) ),
		'skus'   => (int) Db::value( 'SELECT COUNT(DISTINCT sku) FROM {catalog_products} WHERE connection_id = ?', array( $id ) ),
	);
}

function cbc_p4_price( int $id, string $sku ): ?string {
	$price = Db::value( 'SELECT price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $sku ) );

	return null === $price ? null : number_format( (float) $price, 2, '.', '' );
}

function cbc_p4_run_state( int $id, string $kind = 'catalog' ): ?array {
	$state = get_option( 'cbc_hub_run_' . $kind . '_' . $id );

	return is_array( $state ) ? $state : null;
}

/**
 * Downloads of a fixture file, from the fixture server's request log.
 */
function cbc_p4_calls( array $env, string $name ): int {
	$log = $env['sbx'] . '/fix/calls.log';

	return is_file( $log ) ? substr_count( (string) file_get_contents( $log ), 'GET /feeds/' . $name . "\n" ) : 0;
}

/**
 * The V1 connect flow for an own supplier: credentials, check, keys, catalog, all categories and fields.
 */
function cbc_p4_connect_custom( string $supplier, array $credentials ): void {
	cbc_p4_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => $credentials ) );
	cbc_p4_drain();

	$keys = (array) ( cbc_p4_call( 'GET', "/v1/connections/{$supplier}" )['connection']['probe']['keys'] ?? array() );
	$map  = array();

	foreach ( array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => 'proizvodjac', 'stock' => 'kolicina' ) as $field => $name ) {
		$map[ $field ] = in_array( $name, $keys, true ) ? $name : '';
	}

	cbc_p4_call( 'POST', "/v1/connections/{$supplier}/keys", $map );
	cbc_p4_drain();

	cbc_p4_configure( $supplier, array_intersect_key( array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity', 'opis' => 'description', 'proizvodjac' => 'brand' ), array_flip( $keys ) ) );
}

/**
 * The wizard's settings step: every category, the suggested fields (and $extra).
 */
function cbc_p4_configure( string $supplier, array $extra = array() ): void {
	$catalog    = cbc_p4_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$categories = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( is_array( $node ) && isset( $node[0] ) ) {
			$categories[] = (string) $node[0];
		}
	}

	$fields = array();

	foreach ( (array) ( $catalog['fields'] ?? array() ) as $field ) {
		// A target may be a list (R08b: image + gallery for one field).
		if ( array() !== (array) ( $field['target'] ?? '' ) && '' !== ( $field['target'] ?? '' ) ) {
			$fields[ $field['key'] ] = $field['target'];
		}
	}

	$fields = array_merge( $fields, $extra );

	cbc_p4_call( 'POST', "/v1/connections/{$supplier}/settings", array( 'categories' => $categories, 'fields' => $fields ) );
	cbc_p4_drain();
}

/**
 * Publishes version $v of the big feed on the fixture server (catalog and price file, or only prices).
 */
function cbc_p4_publish( array $env, int $catalog, int $prices ): void {
	$feeds = $env['sbx'] . '/fix/feeds/';

	if ( $catalog > 0 ) {
		copy( "{$feeds}big.v{$catalog}.csv", "{$feeds}big.csv" );
	}

	copy( "{$feeds}big-cijene.v{$prices}.csv", "{$feeds}big-cijene.csv" );
}

function cbc_p4_drop(): void {
	cbc_p2_drop();
}

/**
 * The test's connections are numbered from CBC_P4_FIRST: their jobs, checkpoints and lookups never share a
 * number with the shop's own connections, so the teardown takes only the test's.
 */
const CBC_P4_FIRST = 1000000;

function cbc_p4_install(): void {
	global $wpdb;

	cbc_p2_drop();
	Tables::install();
	$wpdb->query( 'ALTER TABLE ' . Db::table( 'connections' ) . ' AUTO_INCREMENT = ' . CBC_P4_FIRST ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table, constant.
}

/**
 * Whether an action, checkpoint or lookup belongs to the test: a connection numbered from CBC_P4_FIRST.
 */
function cbc_p4_ours( string $args ): bool {
	return (int) ( ( json_decode( $args, true ) ?: array() )[0]['connection'] ?? 0 ) >= CBC_P4_FIRST;
}
