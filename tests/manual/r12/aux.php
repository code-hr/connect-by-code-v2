<?php
/**
 * korak-r12 helper servers (php -S router, 127.0.0.1 only), by R12_AUX_MODE:
 *   slow      answers after 8 s (longer than the trigger's 5 s limit)
 *   redirect  answers 302 to another address (never followed)
 *   count     notes each wake's installation in R12_COUNT_LOG and accepts it
 *
 * @package ConnectByCode
 */

$mode = (string) getenv( 'R12_AUX_MODE' );
$body = (string) file_get_contents( 'php://input' );

header( 'Content-Type: application/json' );

if ( 'slow' === $mode ) {
	sleep( 8 );
	http_response_code( 202 );
	echo '{"ok":true,"accepted":true}';
	return;
}

if ( 'redirect' === $mode ) {
	header( 'Location: http://127.0.0.1:' . (int) getenv( 'R12_SHOP_PORT' ) . '/?rest_route=/cbc/v1/wake' );
	http_response_code( 302 );
	echo '{}';
	return;
}

$token = json_decode( $body, true );
file_put_contents( (string) getenv( 'R12_COUNT_LOG' ), ( is_array( $token ) ? (string) ( $token['install'] ?? '' ) : '?' ) . "\n", FILE_APPEND | LOCK_EX );
http_response_code( 202 );
echo '{"ok":true,"accepted":true,"next":0,"late":0}';
