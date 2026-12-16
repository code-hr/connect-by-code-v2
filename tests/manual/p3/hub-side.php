<?php
/**
 * Runs the P3 scenario on a throwaway copy of the original Hub (korak-2-1-p3.sh: own MySQL on a socket,
 * the API on 127.0.0.1, Net and the ALSO sFTP address patched to the local test servers). The jobs run
 * here with the Hub's own worker. Writes the transcript as JSON to argv[3].
 *
 *   php hub-side.php HUB_ROOT PORT OUT.json INPUTS.json
 */

[ , $root, $port, $out, $inputs ] = $argv;

if ( ! is_file( $root . '/bootstrap.php' ) || ! str_contains( $root, '/cbc-sandbox/korak-2-1-p3.' ) ) {
	fwrite( STDERR, "FAIL hub copy\n" );
	exit( 1 );
}

require $root . '/bootstrap.php';
require __DIR__ . '/scenario.php';

$token = str_repeat( 'cd', 32 );

Hub\Db::run(
	'INSERT INTO sites (host, url, token_hash, license_key, plan, suppliers, ean, offers, extended, expires_at, license_status, license_checked_at, plugin_version)
	VALUES (?, ?, ?, ?, ?, 0, 1, 1, 1, 0, ?, UTC_TIMESTAMP(), ?)',
	array( 'shop-p3.test', 'https://shop-p3.test/', hash( 'sha256', $token ), Hub\Crypto::encrypt( 'LICENSE-P3' ), 'business', 'active', '0.5.24' )
);

$request = static function ( string $method, string $path, ?array $body ) use ( $port, $token ): array {
	$curl = curl_init( 'http://127.0.0.1:' . $port . $path );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => array( 'Authorization: Bearer ' . $token, 'Content-Type: application/json' ),
			CURLOPT_POSTFIELDS     => null === $body ? null : json_encode( $body ),
			CURLOPT_TIMEOUT        => 600,
		)
	);
	$raw = (string) curl_exec( $curl );

	return array( (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ), $raw, (string) curl_getinfo( $curl, CURLINFO_CONTENT_TYPE ) );
};

// As Hub_Client::failure() made a refused call for the shop.
$failure = static function ( int $status, string $raw ): array {
	$data    = json_decode( $raw, true );
	$message = is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '';

	return array(
		'error' => array(
			$status,
			is_array( $data ) && '' !== (string) ( $data['error'] ?? '' ) ? (string) $data['error'] : 'hub_status',
			'' !== $message ? $message : sprintf( 'Server je vratio grešku %d.', $status ),
		),
	);
};

$env = array(
	'input' => json_decode( (string) file_get_contents( $inputs ), true ),
	'call'  => static function ( string $method, string $path, ?array $body ) use ( $request, $failure ): array {
		[ $status, $raw ] = $request( $method, $path, $body );
		$data             = json_decode( $raw, true );

		return $status >= 200 && $status < 300 && is_array( $data ) ? $data : $failure( $status, $raw );
	},
	'image' => static function ( string $path ) use ( $request, $failure ): array {
		[ $status, $raw ] = $request( 'GET', $path, null );

		return 200 === $status ? array( 'ok', md5( $raw ) ) : $failure( $status, $raw );
	},
	'drain' => static function (): array {
		$rounds = array();
		$before = array_column( Hub\Db::run( "SELECT id FROM jobs WHERE status = 'failed'" )->fetchAll( PDO::FETCH_ASSOC ), 'id' );

		// Waits of a job (Retry_Later, retry after an error) are skipped: every round runs what is queued.
		for ( $i = 0; $i < 8; $i++ ) {
			$queued = array_map( static fn ( array $r ): string => (string) $r['type'], Hub\Db::run( "SELECT type FROM jobs WHERE status = 'queued' ORDER BY id" )->fetchAll( PDO::FETCH_ASSOC ) );

			if ( array() === $queued ) {
				break;
			}

			Hub\Db::run( "UPDATE jobs SET run_after = UTC_TIMESTAMP() WHERE status = 'queued'" );
			( new Hub\Worker() )->run( true );
			$rounds[] = $queued;
		}

		$failed = array();

		foreach ( Hub\Db::run( "SELECT id, type FROM jobs WHERE status = 'failed' ORDER BY id" )->fetchAll( PDO::FETCH_ASSOC ) as $row ) {
			if ( ! in_array( $row['id'], $before, false ) ) {
				$failed[] = (string) $row['type'];
			}
		}

		return array( 'rounds' => $rounds, 'failed' => $failed );
	},
);

// What the Hub's side saves as settings, per supplier: the local side saves exactly the same (OUT.settings.json).
$chosen          = array();
$env['settings'] = static function ( string $supplier, array $fields ) use ( &$chosen ): array {
	$chosen[ $supplier ] = $fields;

	return $fields;
};

file_put_contents( $out, json_encode( cbc_p3_scenario( $env ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
file_put_contents( $out . '.settings.json', json_encode( $chosen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
