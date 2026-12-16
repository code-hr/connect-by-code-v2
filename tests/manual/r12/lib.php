<?php
/**
 * korak-r12 helpers: checks, the reference trigger in this process, requests to the shop's wake point over
 * HTTP, and the test job. Runs only inside korak-r12.sh's isolated WordPress.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Central\Signer;
use ConnectByCode\Import\Import;
use ConnectByCode\Wake\Wake;

if ( 'r12.cbc-sandbox.hr' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! str_contains( (string) getcwd(), '/cbc-sandbox/korak-r12.' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r12.' ) ) {
	echo "FAIL  r12: samo u izoliranom WordPressu korak-r12.sh\n";
	exit( 1 );
}

require_once (string) getenv( 'R12_PLUGIN' ) . '/central/src/bootstrap.php';

define( 'R12_HOST', 'r12.cbc-sandbox.hr' );
define( 'R12_KEY', 'CC-TEST-R12-0001' );

$GLOBALS['r12_ok']   = 0;
$GLOBALS['r12_fail'] = 0;

function r12_check( bool $ok, string $label, string $detail = '' ): void {
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
	++$GLOBALS[ $ok ? 'r12_ok' : 'r12_fail' ];
}

function r12_info( string $text ): void {
	echo 'INFO  ' . $text . "\n";
}

function r12_summary(): void {
	echo 'SUMMARY ok=' . $GLOBALS['r12_ok'] . ' fail=' . $GLOBALS['r12_fail'] . "\n";
}

function r12_trigger(): ConnectByCode\Central\Trigger {
	return ConnectByCode\Central\trigger();
}

/** @return array<string, mixed>|null */
function r12_row( ?string $install = null ): ?array {
	return r12_trigger()->all( 'SELECT * FROM wake_sites WHERE install_id = ?', array( $install ?? Wake::id() ) )[0] ?? null;
}

function r12_sql( string $sql, array $args = array() ): int {
	return r12_trigger()->run( $sql, $args );
}

/** An option straight from the database (other processes write it). */
function r12_option( string $name ): string {
	global $wpdb;

	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
}

/**
 * A token of the trigger for this shop.
 *
 * @return array<string, int|string>
 */
function r12_token( string $purpose = 'wake', ?int $now = null ): array {
	$signer = new Signer( 'dev', base64_decode( (string) getenv( 'CBC_WAKE_SECRET' ) ) );

	return $signer->token( array( 'install_id' => Wake::id(), 'host' => R12_HOST, 'ref' => Wake::ref() ), $purpose, $now ?? time() );
}

/** Signs a changed token again with the trigger's key (a valid signature over wrong content). */
function r12_resign( array $token, string $kid = 'dev' ): array {
	$token['kid'] = $kid;
	$token['sig'] = base64_encode( sodium_crypto_sign_detached( Signer::text( $token ), base64_decode( (string) getenv( 'CBC_WAKE_SECRET' ) ) ) );

	return $token;
}

/**
 * POSTs to the shop's wake point, as the trigger would. Several bodies go out at the same moment.
 *
 * @param list<string> $bodies
 * @return list<array{code: int, body: array<string, mixed>, retry: int, ms: int}>
 */
function r12_post( array $bodies, string $method = 'POST' ): array {
	$multi   = curl_multi_init();
	$handles = array();

	foreach ( $bodies as $i => $body ) {
		$handle = curl_init( 'http://' . R12_HOST . ':' . getenv( 'R12_SHOP_PORT' ) . '/?rest_route=/cbc/v1/wake' );
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_POSTFIELDS     => $body,
				CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json' ),
				CURLOPT_RESOLVE        => array( R12_HOST . ':' . getenv( 'R12_SHOP_PORT' ) . ':127.0.0.1' ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER         => true,
				CURLOPT_TIMEOUT        => 20,
			)
		);
		curl_multi_add_handle( $multi, $handle );
		$handles[ $i ] = array( $handle, microtime( true ) );
	}

	$done = array();

	do {
		curl_multi_exec( $multi, $running );
		curl_multi_select( $multi, 0.05 );

		while ( false !== ( $info = curl_multi_info_read( $multi ) ) ) {
			foreach ( $handles as $i => [ $handle, $start ] ) {
				if ( $handle === $info['handle'] ) {
					$done[ $i ] = microtime( true ) - $start;
				}
			}
		}
	} while ( $running > 0 );

	$out = array();

	foreach ( $handles as $i => [ $handle ] ) {
		$raw  = (string) curl_multi_getcontent( $handle );
		$size = (int) curl_getinfo( $handle, CURLINFO_HEADER_SIZE );
		preg_match( '/^Retry-After:\s*(\d+)/mi', substr( $raw, 0, $size ), $retry );

		$out[ $i ] = array(
			'code'  => (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ),
			'body'  => (array) json_decode( substr( $raw, $size ), true ),
			'retry' => (int) ( $retry[1] ?? 0 ),
			'ms'    => (int) round( ( $done[ $i ] ?? 0 ) * 1000 ),
		);
		curl_multi_remove_handle( $multi, $handle );
	}

	curl_multi_close( $multi );
	ksort( $out );

	return array_values( $out );
}

/** Lets the shop accept a wake again at once (the 20 s limit between wakes is checked on its own). */
function r12_unrate(): void {
	delete_option( 'cbc_wake_last' );
}

/** Pending actions of the plugin's group, except the quarter-hour check, go away. */
function r12_clear(): void {
	foreach ( as_get_scheduled_actions( array( 'group' => Import::GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'ids' ) as $id ) {
		$action = ActionScheduler::store()->fetch_action( (string) $id );

		if ( 'cbc_sync' !== $action->get_hook() ) {
			ActionScheduler::store()->cancel_action( (string) $id );
		}
	}
}

function r12_job( int $at ): int {
	return (int) as_schedule_single_action( $at, 'r12_job', array(), Import::GROUP, false, 5 );
}

/** Waits up to $seconds for a condition. */
function r12_wait( callable $until, float $seconds ): bool {
	$end = microtime( true ) + $seconds;

	while ( microtime( true ) < $end ) {
		if ( $until() ) {
			return true;
		}

		usleep( 200000 );
	}

	return (bool) $until();
}

/** The trigger takes one report per installation in 10 s; tests that compress time move the last one back. */
function r12_age_beat(): void {
	r12_sql( 'UPDATE wake_sites SET beat_at = IF(beat_at > 20, beat_at - 20, 0)' );

	// And the shop's wait after such a refusal.
	wp_cache_delete( ConnectByCode\Wake\Beat::OPTION, 'options' );
	$state = get_option( ConnectByCode\Wake\Beat::OPTION );

	if ( is_array( $state ) ) {
		$state['retry_at'] = 0;
		update_option( ConnectByCode\Wake\Beat::OPTION, $state, false );
	}
}
