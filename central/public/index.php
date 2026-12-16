<?php
/**
 * Test front of the reference trigger: only POST /wp-json/cbc/v1/wake/beat (on connect.code.hr the same
 * handler sits behind a REST route of the site). Anything else is 404.
 *
 * @package ConnectByCode
 */

require dirname( __DIR__ ) . '/src/bootstrap.php';

$path = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );

header( 'Content-Type: application/json' );
header( 'Cache-Control: no-store' );

if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || '/wp-json/cbc/v1/wake/beat' !== $path ) {
	http_response_code( 404 );
	echo '{"ok":false,"error":"route"}';
	return;
}

[ $code, $answer ] = ConnectByCode\Central\trigger()->beat( (string) file_get_contents( 'php://input' ), time() );

http_response_code( $code );
echo json_encode( $answer );
