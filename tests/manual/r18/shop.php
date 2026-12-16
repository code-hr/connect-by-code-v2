<?php
/**
 * korak-r18-trigger: steps in the isolated V2 shop (wp eval-file in the sandbox WordPress, never the real shop).
 *
 * Environment: R18_DIR, R18_HOST, R18_SHOP_PORT, R18_PLUGIN.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Central\Signer;
use ConnectByCode\License\License;
use ConnectByCode\Wake\Beat;
use ConnectByCode\Wake\Keys;
use ConnectByCode\Wake\Wake;

defined( 'ABSPATH' ) || exit;

require_once getenv( 'R18_PLUGIN' ) . '/central/src/Signer.php';

$r18_dir  = (string) getenv( 'R18_DIR' );
$r18_case = (string) ( $args[0] ?? '' );

function r18_count( ?bool $ok = null ): array {
	static $count = array( 0, 0 );

	if ( null !== $ok ) {
		++$count[ $ok ? 0 : 1 ];
	}

	return $count;
}

function r18_check( bool $ok, string $label, string $detail = '' ): void {
	r18_count( $ok );
	echo ( $ok ? 'OK    ' : 'FAIL  ' ), $label, '' !== $detail ? ' (' . $detail . ')' : '', "\n";
}

/** POSTs a wake token to this shop's own wake point over HTTP, as the trigger does. */
function r18_post( array $token ): array {
	$host   = (string) getenv( 'R18_HOST' );
	$port   = (string) getenv( 'R18_SHOP_PORT' );
	$handle = curl_init( 'http://' . $host . ':' . $port . '/?rest_route=/cbc/v1/wake' );
	curl_setopt_array(
		$handle,
		array(
			CURLOPT_POSTFIELDS     => wp_json_encode( $token ),
			CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json' ),
			CURLOPT_RESOLVE        => array( $host . ':' . $port . ':127.0.0.1' ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 20,
		)
	);
	$body = (string) curl_exec( $handle );

	return array( (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ), (array) json_decode( $body, true ) );
}

/** A wake token for this shop signed with a test key file of this run. */
function r18_token( string $kid, string $file ): array {
	$signer = new Signer( $kid, (string) base64_decode( trim( (string) file_get_contents( $file ) ) ) );

	return $signer->token( array( 'install_id' => Wake::id(), 'host' => License::site_host(), 'ref' => Wake::ref() ), 'wake', time() );
}

/** The last license answer of the site for this shop, read straight from the site (the test's own copy). */
function r18_answer(): array {
	$response = wp_remote_post(
		'http://localhost:10044/wp-json/cbc/v1/license/check',
		array(
			'timeout' => 15,
			'body'    => array(
				'key'  => trim( (string) file_get_contents( getenv( 'R18_DIR' ) . '/license.key' ) ),
				'site' => home_url( '/' ),
			),
		)
	);

	return (array) json_decode( (string) wp_remote_retrieve_body( $response ), true );
}

switch ( $r18_case ) {
	case 'connect':
		$result = License::connect( trim( (string) file_get_contents( $r18_dir . '/license.key' ) ) );
		r18_check( true === $result && License::is_active(), 'webshop: licenca aktivirana na lokalnoj stranici', is_wp_error( $result ) ? $result->get_error_code() : '' );
		break;

	case 'plain':
		// Before any trigger key: the answer is as before (no wake_keys), the shop's wake point is off.
		$answer = r18_answer();
		$fields = array( 'ok', 'plan', 'suppliers', 'ean', 'offers', 'extended', 'rights', 'lifetime', 'expires_at', 'status', 'issued_at', 'signature', 'signature_v2' );
		r18_check( array_keys( $answer ) === $fields, 'licencni odgovor bez ključeva okidača jednak prijašnjem (ista polja, ništa novo)', implode( ',', array_keys( $answer ) ) );
		r18_check( array() === Wake::keys() && ! Wake::enabled() && 0 === Keys::serial(), 'webshop: bez ključeva okidača buđenje isključeno' );
		[ $code, $body ] = r18_post( array( 'v' => 1 ) );
		r18_check( 503 === $code && 'off' === ( $body['error'] ?? '' ), 'webshop: /wake odgovara 503 off', (string) $code );
		break;

	case 'signatures':
		// With a key set the license texts stay: v2 verifies as 2.0.x/2.1.0 build it, v1 as V1 and the hub do.
		$answer = r18_answer();
		$key    = trim( (string) file_get_contents( $r18_dir . '/license.key' ) );
		$host   = License::site_host();
		$v2     = License::text( $key, $host, (string) $answer['plan'], (array) $answer['rights'], ! empty( $answer['lifetime'] ), (int) $answer['expires_at'], (int) $answer['issued_at'] );
		$v1     = implode( "\n", array( 'v1', $key, $host, (string) $answer['plan'], (string) (int) $answer['suppliers'], ! empty( $answer['ean'] ) ? '1' : '0', ! empty( $answer['offers'] ) ? '1' : '0', (string) (int) $answer['expires_at'], (string) (int) $answer['issued_at'] ) );
		$fields = array( 'ok', 'plan', 'suppliers', 'ean', 'offers', 'extended', 'rights', 'lifetime', 'expires_at', 'status', 'issued_at', 'signature', 'signature_v2', 'wake_keys' );
		r18_check( array_keys( $answer ) === $fields, 'licencni odgovor: ista polja i samo dodatni blok wake_keys', implode( ',', array_keys( $answer ) ) );
		r18_check( License::signed( $v2, (string) $answer['signature_v2'] ), 'potpis v2 (2.0.x i 2.1.0) nepromijenjen' );
		r18_check( License::signed( $v1, (string) $answer['signature'] ), 'potpis v1 (V1 plugin i stari Hub) nepromijenjen' );
		r18_check( ! License::signed( Keys::text( $host, array( 'issued_at' => (int) $answer['issued_at'], 'serial' => 1, 'keys' => array(), 'revoked' => array() ) ), (string) $answer['signature_v2'] ), 'potpis v2 ne vrijedi kao skup ključeva (odvojene domene potpisa)' );
		file_put_contents( $r18_dir . '/block-' . (int) $answer['wake_keys']['serial'] . '.json', wp_json_encode( $answer['wake_keys'] ) );
		break;

	case 'refresh':
		$why = License::refresh( true );
		r18_check( '' === $why && License::is_active(), 'webshop: provjera licence', $why );
		break;

	case 'keys':
		// keys KIDS SERIAL: the shop trusts exactly these keys now (comma list, "-" none) and holds this serial.
		$want = '-' === ( $args[1] ?? '-' ) ? array() : explode( ',', (string) $args[1] );
		$have = array_keys( Wake::keys() );
		sort( $want );
		sort( $have );
		r18_check( $want === $have && (int) ( $args[2] ?? 0 ) === Keys::serial(), 'webshop: prihvaća ključeve ' . ( $args[1] ?? '-' ) . ' (verzija ' . ( $args[2] ?? 0 ) . ')' . ( isset( $args[3] ) ? ' ' . $args[3] : '' ), implode( ',', $have ) . ', verzija ' . Keys::serial() );
		break;

	case 'beat':
		// beat EXPECT: a report now (after a wake it always goes); 1 sent and accepted, 0 not sent.
		$start = microtime( true );
		$sent  = Beat::maybe( true );
		r18_check( (bool) (int) ( $args[1] ?? 1 ) === $sent, 'webshop: prijava okidaču ' . ( $sent ? 'poslana' : 'nije poslana' ) . ( isset( $args[2] ) ? ' (' . $args[2] . ')' : '' ), $sent ? (int) round( ( microtime( true ) - $start ) * 1000 ) . ' ms' : '' );
		break;

	case 'wake':
		// wake KID FILE CODE: a token signed by KID, sent to the shop's wake point: HTTP CODE.
		delete_option( 'cbc_wake_last' );
		[ $code, $body ] = r18_post( r18_token( (string) $args[1], (string) $args[2] ) );
		r18_check( (int) $args[3] === $code, 'webshop: buđenje ključem ' . $args[1] . ' → ' . $args[3] . ( isset( $args[4] ) ? ' (' . $args[4] . ')' : '' ), $code . ' ' . wp_json_encode( $body ) );
		break;

	case 'stale':
		// A set the site signed earlier (lower serial) offered again: refused, the kept one stays.
		$before = Keys::serial();
		$old    = (array) json_decode( (string) file_get_contents( $r18_dir . '/block-' . (int) $args[1] . '.json' ), true );
		r18_check( ! Keys::take( $old ) && Keys::serial() === $before, 'webshop: stariji potpisani skup (verzija ' . $args[1] . ') odbijen, zadržan ' . $before );
		break;

	case 'forged':
		$answer = r18_answer()['wake_keys'];
		$tamper = $answer;
		$tamper['keys'][] = array( 'kid' => 'evil', 'pk' => base64_encode( random_bytes( 32 ) ), 'nbf' => 0, 'naf' => 0 );
		r18_check( ! Keys::take( $tamper ), 'webshop: izmijenjen skup (dodan ključ) odbijen' );
		$pair  = sodium_crypto_sign_keypair();
		$other = $answer;
		$other['serial'] = $answer['serial'] + 100;
		$other['sig']    = base64_encode( sodium_crypto_sign_detached( Keys::text( License::site_host(), array( 'issued_at' => $other['issued_at'], 'serial' => $other['serial'], 'keys' => array(), 'revoked' => array() ) ), sodium_crypto_sign_secretkey( $pair ) ) );
		r18_check( ! Keys::take( $other ), 'webshop: skup potpisan drugim ključem odbijen' );
		$old              = $answer;
		$old['issued_at'] = time() - 2 * DAY_IN_SECONDS;
		r18_check( ! Keys::take( $old ), 'webshop: zastario skup (izdan prije 2 dana) odbijen' );
		r18_check( ! Keys::take( array( 'v' => 2 ) + $answer ), 'webshop: nepoznata verzija skupa zanemarena' );
		break;

	case 'host':
		// The same signed set on another host (a clone): never used there.
		$home = home_url( '/' );
		update_option( 'home', 'http://clone.cbc-sandbox.hr' );
		$keys = Keys::current();
		update_option( 'home', untrailingslashit( $home ) );
		r18_check( array() === $keys && array() !== Keys::current(), 'webshop: skup za drugu domenu (klon) se ne koristi' );
		break;

	case 'ttl':
		// Without a newer set for longer than Keys::TTL the wake is off; the license keeps working (7 days).
		$later = time() + Keys::TTL + 60;
		r18_check( array() === Keys::current( $later ) && array() !== Keys::current(), 'webshop: skup vrijedi ' . ( Keys::TTL / 3600 ) . ' h od izdavanja, zatim buđenje staje' );
		break;

	case 'outage':
		// The site does not answer: the license stays active, the kept set stays, nothing is dropped.
		update_option( 'r18_site', 'http://localhost:' . (int) $args[1] );
		$serial = Keys::serial();
		$why    = License::refresh( true );
		delete_option( 'r18_site' );
		r18_check( 'offline' === $why && License::is_active() && $serial === Keys::serial() && array() !== Wake::keys(), 'webshop: stranica nedostupna, licenca i ključevi ostaju', $why );
		break;

	case 'job':
		// job schedule|count|run: a due job of the plugin's group, how often it ran, and the shop's own runner.
		if ( 'schedule' === ( $args[1] ?? '' ) ) {
			delete_option( 'r18_runs' );
			as_schedule_single_action( time() - 5, 'r18_job', array(), 'connect-by-code' );
		} elseif ( 'run' === ( $args[1] ?? '' ) ) {
			// What a visit or the hosting's cron does: Action Scheduler's own queue runner.
			ActionScheduler_QueueRunner::instance()->run( 'r18' );
		}

		if ( isset( $args[2] ) ) {
			r18_check( (int) get_option( 'r18_runs', 0 ) === (int) $args[2], 'webshop: posao grupe connect-by-code izvršen ' . $args[2] . '×' . ( isset( $args[3] ) ? ' (' . $args[3] . ')' : '' ), (string) get_option( 'r18_runs', 0 ) );
		}
		break;

	case 'disconnect':
		License::disconnect();
		r18_check( false === get_option( Keys::OPTION ) && array() === Wake::keys(), 'webshop: uklanjanje licence briše i ključeve okidača' );
		break;
}

echo 'SUMMARY ', implode( ' ', r18_count() ), "\n";
