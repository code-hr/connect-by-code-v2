<?php
/**
 * Shared by the local P2 runs: a test license and the local hub's tables under a test prefix.
 *
 * The local hub names its tables from $wpdb->prefix when it runs (Db::table), so the test points it to
 * wp_cbctest_ tables; options, the log and Action Scheduler keep their own table names.
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Tables;
use ConnectByCode\License\License;

const CBC_P2_PREFIX = 'cbctest_';
const CBC_P2_FIRST  = 1000000;

// WP-CLI lifts memory_limit to unlimited; the local hub must work within 256 MB (a common shop limit).
ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- test limit.

/**
 * Activates a signed test license of the plan (faked license server, test key pair).
 */
function cbc_p2_license( string $plan ): void {
	$pair   = sodium_crypto_sign_keypair();
	$secret = sodium_crypto_sign_secretkey( $pair );

	define( 'CBC_LICENSE_PUBLIC_KEY', sodium_bin2base64( sodium_crypto_sign_publickey( $pair ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
	define( 'CBC_LICENSE_URL', 'https://lic.cbc-test.example' );

	$rights = array(
		'pro'      => array( 'suppliers' => 2, 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => false, 'acf' => false, 'meta' => false, 'taxonomies' => false ),
		'business' => array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true ),
	)[ $plan ];
	$host   = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
	$key    = 'CC-TEST-P200-0001';
	$body   = array( 'ok' => true, 'plan' => $plan, 'lifetime' => false, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active', 'issued_at' => time(), 'rights' => $rights );

	$body['signature_v2'] = sodium_bin2base64( sodium_crypto_sign_detached( License::text( $key, $host, $plan, $rights, false, (int) $body['expires_at'], (int) $body['issued_at'] ), $secret ), SODIUM_BASE64_VARIANT_ORIGINAL );

	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( $body ) {
			if ( 'lic.cbc-test.example' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
				return new \WP_Error( 'http_request_failed', 'CBC test P2: bez HTTP zahtjeva' );
			}

			return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		},
		10,
		3
	);

	// Alerts of the test's events would mail the shop owner.
	add_filter( 'pre_wp_mail', '__return_false' );

	// A plan change settles offers and prices in V1; nothing of that is queued by the test.
	remove_all_actions( 'cbc_plan_changed' );
	delete_option( 'cbc_hub_site' );

	if ( true !== License::connect( $key ) || ! License::is_active() ) {
		throw new \RuntimeException( 'test license' );
	}
}

/**
 * Creates (true) or drops (false) the test tables and points the local hub to them.
 */
function cbc_p2_tables( bool $create ): void {
	global $wpdb;

	static $prefix = null;

	if ( $create ) {
		$prefix         = $wpdb->prefix;
		$wpdb->prefix   = $prefix . CBC_P2_PREFIX;

		cbc_p2_drop();
		Tables::install();
		// Test connections are numbered from CBC_P2_FIRST, so their jobs never look like the shop's own.
		$wpdb->query( 'ALTER TABLE ' . Db::table( 'connections' ) . ' AUTO_INCREMENT = ' . CBC_P2_FIRST ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table, constant.

		return;
	}

	cbc_p2_drop();
	$wpdb->prefix = $prefix;

	// The local hub's check waits as one action of the shop's queue (Schedule::soon()); the test's goes too,
	// unless the shop has connections of its own (then the check is theirs as well).
	if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_connections" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $wpdb->get_col( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook = 'cbc_hub_schedule'" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ActionScheduler::store()->delete_action( (string) $id );
		}
	}
}

/**
 * Whether a job belongs to the test (a connection numbered from CBC_P2_FIRST, or none while the shop has none).
 */
function cbc_p2_ours( string $args ): bool {
	global $wpdb;

	$connection = (int) ( ( json_decode( $args, true ) ?: array() )[0]['connection'] ?? 0 );

	return $connection >= CBC_P2_FIRST || ( 0 === $connection && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->base_prefix}cbc_hub_connections" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

function cbc_p2_drop(): void {
	global $wpdb;

	if ( ! str_contains( $wpdb->prefix, CBC_P2_PREFIX ) ) {
		throw new \RuntimeException( 'not a test prefix' );
	}

	foreach ( array_merge( Tables::all(), array( $wpdb->prefix . 'cbc_logs' ) ) as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test tables.
	}
}

function cbc_p2_connect( string $supplier ): int {
	Db::run( "INSERT INTO {connections} (supplier, credentials, status, check_token, checked_at, created_at) VALUES (?, '', 'connected', 'p2p2p2p2p2p2p2p2', UTC_TIMESTAMP(), UTC_TIMESTAMP())", array( $supplier ) );
	$id = (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
	Db::run( "INSERT INTO {catalogs} (connection_id, status) VALUES (?, 'ready')", array( $id ) );

	return $id;
}
