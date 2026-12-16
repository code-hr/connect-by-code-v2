<?php
/**
 * Runs the P2 scenario on a throwaway copy of the original Hub (korak-2-1-p2.sh starts its own MySQL on a
 * socket and the Hub on 127.0.0.1). Writes the transcript as JSON to argv[3].
 *
 *   php hub-side.php HUB_ROOT PORT OUT.json
 */

[ , $root, $port, $out ] = $argv;

if ( ! is_file( $root . '/bootstrap.php' ) || ! str_contains( $root, '/cbc-sandbox/korak-2-1-p2.' ) ) {
	fwrite( STDERR, "FAIL hub copy\n" );
	exit( 1 );
}

require $root . '/bootstrap.php';
require __DIR__ . '/scenario.php';

$token = str_repeat( 'ab', 32 );

Hub\Db::run(
	'INSERT INTO sites (host, url, token_hash, license_key, plan, suppliers, ean, offers, extended, expires_at, license_status, license_checked_at, plugin_version)
	VALUES (?, ?, ?, ?, ?, 0, 1, 1, 1, 0, ?, UTC_TIMESTAMP(), ?)',
	array( 'shop-p2.test', 'https://shop-p2.test/', hash( 'sha256', $token ), Hub\Crypto::encrypt( 'LICENSE-P2' ), 'business', 'active', '0.5.24' )
);

$site = (int) Hub\Db::value( 'SELECT id FROM sites WHERE host = ?', array( 'shop-p2.test' ) );

$env = array(
	'ns'      => 'Hub\\',
	'sleep'   => static fn ( int $s ) => sleep( $s ),
	'connect' => static function ( string $supplier ) use ( $site ): int {
		Hub\Db::run(
			"INSERT INTO connections (site_id, supplier, credentials, status, check_token, checked_at) VALUES (?, ?, '', 'connected', 'p2p2p2p2p2p2p2p2', UTC_TIMESTAMP())",
			array( $site, $supplier )
		);
		$id = (int) Hub\Db::value( 'SELECT id FROM connections WHERE site_id = ? AND supplier = ?', array( $site, $supplier ) );
		Hub\Db::run( "INSERT INTO catalogs (connection_id, status) VALUES (?, 'ready')", array( $id ) );

		return $id;
	},
	'call'    => static function ( string $method, string $path, ?array $body ) use ( $port, $token ): array {
		$curl = curl_init( 'http://127.0.0.1:' . $port . $path );
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER     => array( 'Authorization: Bearer ' . $token, 'Content-Type: application/json' ),
				CURLOPT_POSTFIELDS     => null === $body ? null : json_encode( $body ),
				CURLOPT_TIMEOUT        => 30,
			)
		);
		$raw    = (string) curl_exec( $curl );
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		$data   = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return $data;
		}

		// As Hub_Client::failure() made it for the shop.
		$message = is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '';

		return array(
			'error' => array(
				$status,
				is_array( $data ) && '' !== (string) ( $data['error'] ?? '' ) ? (string) $data['error'] : 'hub_status',
				'' !== $message ? $message : sprintf( 'Server je vratio grešku %d.', $status ),
			),
		);
	},
);

file_put_contents( $out, json_encode( cbc_p2_scenario( $env ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
