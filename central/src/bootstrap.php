<?php
/**
 * Builds the reference trigger from the environment (tests and a later port to connect.code.hr).
 *   CBC_CENTRAL_SOCKET, CBC_CENTRAL_DB  MySQL of the trigger (socket only in tests)
 *   CBC_WAKE_KID, CBC_WAKE_SECRET       the trigger's own Ed25519 key (base64), never the license key
 *   CBC_CENTRAL_TEST=1 + CBC_CENTRAL_TEST_MAP (JSON host => 127.0.0.1:port): only in an isolated test
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

foreach ( array( 'Store', 'Guard', 'Signer', 'Transport', 'Trigger' ) as $class ) {
	require_once __DIR__ . '/' . $class . '.php';
}

function db(): \PDO {
	return new \PDO(
		'mysql:unix_socket=' . getenv( 'CBC_CENTRAL_SOCKET' ) . ';dbname=' . ( getenv( 'CBC_CENTRAL_DB' ) ?: 'central' ) . ';charset=ascii',
		'root',
		'',
		array( \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false )
	);
}

function trigger( ?Transport $transport = null, ?Guard $guard = null ): Trigger {
	$db   = db();
	$test = '1' === getenv( 'CBC_CENTRAL_TEST' ) ? (array) json_decode( (string) getenv( 'CBC_CENTRAL_TEST_MAP' ), true ) : array();

	// Reference license lookup; on connect.code.hr: active licenses whose bound site host is this host.
	$licenses = static function ( string $host ) use ( $db ): array {
		$statement = $db->prepare( 'SELECT id, license_key FROM licenses WHERE site_host = ? AND active = 1' );
		$statement->execute( array( $host ) );

		return array_map( static fn( array $r ): array => array( 'id' => (int) $r['id'], 'key' => (string) $r['license_key'] ), $statement->fetchAll( \PDO::FETCH_ASSOC ) );
	};

	return new Trigger(
		new Pdo_Store( $db ),
		$licenses,
		new Signer( (string) getenv( 'CBC_WAKE_KID' ), base64_decode( (string) getenv( 'CBC_WAKE_SECRET' ) ) ),
		$guard ?? new Guard( null, $test ),
		$transport ?? new Transport()
	);
}
