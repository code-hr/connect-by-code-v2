<?php
/**
 * Runs the P2 scenario on the local hub inside the shop, on its own tables (prefix wp_cbctest_), with a
 * test license (faked HTTP, test key pair). Writes the transcript as JSON to args[0]. The caller
 * restores the license option and the log; the test tables are dropped here.
 *
 *   wp eval-file local-side.php OUT.json
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Hub\Tables;

require __DIR__ . '/scenario.php';
require __DIR__ . '/local-env.php';

cbc_p2_license( 'business' );
cbc_p2_tables( true );

try {
	$env = array(
		'ns'      => 'ConnectByCode\\Hub\\',
		'sleep'   => static fn ( int $s ) => sleep( $s ),
		'connect' => 'cbc_p2_connect',
		'call'    => static function ( string $method, string $path, ?array $body ): array {
			$answer = Hub_Client::request( $method, $path, $body );

			if ( ! is_wp_error( $answer ) ) {
				return $answer;
			}

			return array( 'error' => array( (int) ( $answer->get_error_data()['status'] ?? 0 ), $answer->get_error_code(), $answer->get_error_message() ) );
		},
	);

	file_put_contents( $args[0], wp_json_encode( cbc_p2_scenario( $env ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
} finally {
	cbc_p2_tables( false );
}
