<?php
/**
 * Local P3 checks that the Hub comparison cannot show (korak-2-1-p3.sh, section 2): the ALSO sFTP key, the
 * remembered key of an own sFTP server, a paused supplier's job, files removed with the connection, memory.
 * Own test tables, license, private folder and the held queue as in local-side.php; cbc_host_keys is
 * restored by the driver from its copy.
 *
 *   wp eval-file local-checks.php INPUTS.json FIXPORT SFTP_KEY_LINE PRIVATE_DIR FIX_DIR SFTP_LOG
 */

use ConnectByCode\Hub\Hub_Client;

require dirname( __DIR__ ) . '/p2/local-env.php';
require __DIR__ . '/local-net.php';

[ $inputs, $fix, $sftp_line, $private, $fix_dir, $sftp_log ] = $args + array( '', '', '', '', '', '' );

$inputs = json_decode( (string) file_get_contents( $inputs ), true );
$sftp   = '' !== $sftp_line;

cbc_p3_private( $private );

// ALSO's own server: the right address with another key than the one ALSO shows.
if ( $sftp ) {
	define( 'CBC_ALSO_SFTP', explode( ' ', $sftp_line )[0] . ' SHA256:' . str_repeat( 'A', 43 ) );
}

cbc_p2_license( 'business' );
cbc_p3_net( (int) $fix );
$hold = cbc_p3_hold();
cbc_p2_tables( true );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$ok = $expected === $actual;
	$fails += $ok ? 0 : 1;
	printf( "%s  %s: očekivano %s, dobiveno %s\n", $ok ? 'OK  ' : 'FAIL', $label, wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ), wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
};
$call  = static fn ( string $method, string $path, ?array $body = null ) => Hub_Client::request( $method, $path, $body );
$view  = static fn ( string $s ): array => (array) ( $call( 'GET', "/v1/connections/{$s}" )['connection'] ?? array() );
$calls = static fn (): int => is_file( "{$fix_dir}/calls.log" ) ? count( file( "{$fix_dir}/calls.log" ) ) : 0;
$auths = static fn (): int => is_file( $sftp_log ) ? substr_count( (string) file_get_contents( $sftp_log ), '"auth"' ) : 0;
$dirs  = static fn (): array => glob( rtrim( $private, '/' ) . '/catalog-*/*', GLOB_ONLYDIR ) ?: array();

try {
	// 1. 2.1.3: a manual pause stops only the shop's writes; the queued check still runs (through the regulator).
	$call( 'POST', '/v1/connections', array( 'supplier' => 'asbis', 'credentials' => $inputs['asbis']['credentials'] ) );
	$call( 'POST', '/v1/connections/asbis/pause', array( 'paused' => true ) );
	$before = $calls();
	$drain  = cbc_p3_drain();
	$check( 'pauza: provjera veze se i dalje izvršava (2.1.3)', array( true, 'connected' ), array( $calls() > $before, (string) ( $view( 'asbis' )['status'] ?? '' ) ) );
	$call( 'POST', '/v1/connections/asbis/pause', array( 'paused' => false ) );

	// 2. Connected again: the catalog files are in the private folder, the memory stays small, and the
	// files go with the connection.
	$call( 'POST', '/v1/connections', array( 'supplier' => 'asbis', 'credentials' => array( 'link' => $inputs['asbis']['credentials']['link'] . '&x=1' ) + $inputs['asbis']['credentials'] ) );
	$base = memory_get_usage();
	memory_reset_peak_usage();
	cbc_p3_drain();
	$peak = memory_get_peak_usage() - $base;
	$check( 'ASBIS povezan nakon nastavka, katalog spremljen', array( 'connected', 'ready' ), array( (string) ( $view( 'asbis' )['status'] ?? '' ), (string) ( $call( 'GET', '/v1/connections/asbis/catalog' )['catalog']['status'] ?? '' ) ) );
	printf( "INFO  ASBIS provjera i katalog (5134 proizvoda): vrh dodatne memorije %.1f MB\n", $peak / 1048576 );
	$check( 'ASBIS katalog: dodatna memorija ispod 64 MB', true, $peak < 64 * 1048576 );
	$check( 'datoteke dobavljača u privatnoj mapi testa', 1, count( $dirs() ) );
	$call( 'DELETE', '/v1/connections/asbis' );
	$check( 'brisanje veze briše datoteke dobavljača', 0, count( $dirs() ) );

	if ( ! $sftp ) {
		echo "INFO  SFTP provjere preskočene: nema Pythona s asyncssh (CBC_SFTP_PYTHON)\n";
	} else {
		// 3. ALSO: another key than ALSO's own stops before the login.
		$before = $auths();
		$call( 'POST', '/v1/connections', array( 'supplier' => 'also', 'credentials' => $inputs['also']['credentials'] ) );
		cbc_p3_drain();
		$also = $view( 'also' );
		$check( 'ALSO SFTP s drugim ključem: veza prekinuta, prijava nije poslana', array( 'failed', 'sftp_host_key', 0 ), array( (string) ( $also['status'] ?? '' ), (string) ( $also['error'] ?? '' ), $auths() - $before ) );
		$call( 'DELETE', '/v1/connections/also' );

		// 4. Own sFTP: the first connection notes the key; a changed key stops before the login.
		$keys   = get_option( 'cbc_host_keys', array() );
		$server = 'localhost:' . explode( ':', explode( ' ', $sftp_line )[0] )[1];
		$own    = $inputs['custom sftp'];

		$call( 'POST', '/v1/connections', array( 'supplier' => $own['id'], 'credentials' => $own['credentials'] ) );
		cbc_p3_drain();
		$noted = get_option( 'cbc_host_keys', array() );
		$check( 'vlastiti SFTP: prva veza pamti ključ poslužitelja', array( 'connected', explode( ' ', $sftp_line )[1] ), array( (string) ( $view( $own['id'] )['status'] ?? '' ), (string) ( $noted[ $server ] ?? '' ) ) );

		$noted[ $server ] = 'SHA256:' . str_repeat( 'B', 43 );
		update_option( 'cbc_host_keys', $noted, false );
		$before = $auths();
		$call( 'POST', '/v1/connections', array( 'supplier' => $own['id'], 'credentials' => array( 'label' => 'SFTP drugi' ) + $own['credentials'] ) );
		cbc_p3_drain();
		$changed = $view( $own['id'] );
		$check( 'vlastiti SFTP s promijenjenim ključem: veza prekinuta, prijava nije poslana', array( 'failed', 'host_key', 0 ), array( (string) ( $changed['status'] ?? '' ), (string) ( $changed['error'] ?? '' ), $auths() - $before ) );
		$call( 'DELETE', '/v1/connections/' . $own['id'] );
		false === $keys ? delete_option( 'cbc_host_keys' ) : update_option( 'cbc_host_keys', $keys, false );
	}
} finally {
	cbc_p3_remove_jobs();
	cbc_p2_tables( false );
	cbc_p3_release( $hold );
}

exit( $fails ? 1 : 0 );
