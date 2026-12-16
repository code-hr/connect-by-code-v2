<?php
/**
 * korak-r18-trigger: steps on the local copy of connect.code.hr (wp eval-file, never production). Only this
 * run's license (CBC-TEST e-mail, a fresh key), its trigger rows and its log entries are written; the trigger
 * key set is copied to a private file first and put back exactly, then read back from the database.
 *
 * Environment: R18_DIR (private run folder), R18_HOST, R18_SHOP_PORT.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$r18_dir  = (string) getenv( 'R18_DIR' );
$r18_host = (string) getenv( 'R18_HOST' );
$r18_case = (string) ( $args[0] ?? '' );

/** Counts checks (eval-file runs this file inside a function: no globals). */
function r18s_count( ?bool $ok = null ): array {
	static $count = array( 0, 0 );

	if ( null !== $ok ) {
		++$count[ $ok ? 0 : 1 ];
	}

	return $count;
}

function r18s_check( bool $ok, string $label, string $detail = '' ): void {
	r18s_count( $ok );
	echo ( $ok ? 'OK    ' : 'FAIL  ' ), $label, '' !== $detail ? ' (' . $detail . ')' : '', "\n";
}

function r18s_state(): array {
	return (array) json_decode( (string) @file_get_contents( getenv( 'R18_DIR' ) . '/site.json' ), true );
}

function r18s_save( array $state ): void {
	file_put_contents( getenv( 'R18_DIR' ) . '/site.json', wp_json_encode( $state ) );
}

function r18s_raw_option(): ?string {
	global $wpdb;

	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", CBC_WAKE_KEYS ) );

	return null === $raw ? null : (string) $raw;
}

/** The trigger for this run: its signing key file and the shop's test address (local copy only). */
function r18s_trigger_env(): void {
	if ( ! defined( 'CBC_WAKE_KEY_FILE' ) ) {
		define( 'CBC_WAKE_KEY_FILE', getenv( 'R18_KEY_FILE' ) ?: getenv( 'R18_DIR' ) . '/w-signing.key' );
	}

	if ( ! defined( 'CBC_WAKE_TEST_MAP' ) ) {
		define( 'CBC_WAKE_TEST_MAP', wp_json_encode( array( getenv( 'R18_HOST' ) => '127.0.0.1:' . getenv( 'R18_SHOP_PORT' ) ) ) );
	}
}

function r18s_row(): ?array {
	global $wpdb;

	$id = (int) ( r18s_state()['license'] ?? 0 );

	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbc_wake_table() . ' WHERE license_id = %d ORDER BY beat_at DESC LIMIT 1', $id ), ARRAY_A ) ?: null;
}

global $wpdb;

switch ( $r18_case ) {
	case 'setup':
		// The key set as it is now (raw), so it goes back exactly; a run that finds a backup of a dead run refuses.
		if ( file_exists( $r18_dir . '/site-backup.json' ) ) {
			r18s_check( false, 'stranica: kopija ključeva već postoji' );
			break;
		}

		file_put_contents( $r18_dir . '/site-backup.json', wp_json_encode( array( 'raw' => r18s_raw_option() ) ) );
		$key = cbc_license_fresh_key();
		$wpdb->insert(
			cbc_license_table(),
			array(
				'license_key' => $key,
				'plan'        => 'business',
				'email'       => 'cbc-test-r18@example.invalid',
				'status'      => 'active',
				'expires_at'  => time() + 30 * DAY_IN_SECONDS,
				'created_at'  => current_time( 'mysql' ),
			)
		);
		$id = (int) $wpdb->insert_id;
		r18s_save(
			array(
				'license' => $id,
				'key'     => $key,
				'started' => current_time( 'mysql' ),
			)
		);
		r18s_check( $id > 0, 'stranica: testna licenca izdana (samo za ovo pokretanje)' );
		echo 'KEY ', $key, "\n";
		break;

	case 'keys':
		// keys CHANGE [kid] [pk-file|confirm]: the same change the admin form makes.
		$change = (string) ( $args[1] ?? '' );
		$kid    = (string) ( $args[2] ?? '' );
		$extra  = (string) ( $args[3] ?? '' );
		$result = cbc_wake_keys_change(
			$change,
			array(
				'kid'     => $kid,
				'pk'      => 'add' === $change ? trim( (string) file_get_contents( $extra ) ) : '',
				'confirm' => 'revoke' === $change ? $extra : '',
			)
		);
		r18s_check( ! is_wp_error( $result ), 'stranica: ključevi okidača ' . $change . ( '' !== $kid ? ' ' . $kid : '' ), is_wp_error( $result ) ? $result->get_error_message() : 'serial ' . $result['serial'] );
		break;

	case 'refuse':
		// refuse CHANGE kid [pk-file|confirm] EXPECT-TEXT: a change that must be refused, nothing written.
		$before = r18s_raw_option();
		$change = (string) ( $args[1] ?? '' );
		$result = cbc_wake_keys_change(
			$change,
			array(
				'kid'     => (string) ( $args[2] ?? '' ),
				'pk'      => 'add' === $change && is_file( (string) ( $args[3] ?? '' ) ) ? trim( (string) file_get_contents( (string) $args[3] ) ) : (string) ( $args[3] ?? '' ),
				'confirm' => 'revoke' === $change ? (string) ( $args[3] ?? '' ) : '',
			)
		);
		r18s_check( is_wp_error( $result ) && $before === r18s_raw_option(), 'stranica: odbijeno ' . $change . ' (' . ( $args[4] ?? '' ) . ')', is_wp_error( $result ) ? $result->get_error_message() : 'prihvaćeno' );
		break;

	case 'tick':
		// tick EXPECT: one pass of the trigger with this run's key file; EXPECT woken | none | key.
		r18s_trigger_env();
		$pass   = cbc_wake_tick( true )[0] ?? array();
		$expect = (string) ( $args[1] ?? 'woken' );
		$ok     = 'key' === $expect ? 'none' === ( $pass['key'] ?? '' ) : ( 'none' === $expect ? 0 === (int) ( $pass['woken'] ?? 0 ) : (int) ( $pass['woken'] ?? 0 ) + (int) ( $pass['claimed'] ?? 0 ) > 0 );
		r18s_check( $ok, 'stranica: prolaz okidača (' . $expect . ')', (string) wp_json_encode( $pass ) );
		break;

	case 'due':
		// The shop's row due now, its last report old enough for the next one (a test shortcut, this run's row only).
		$row = r18s_row();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . cbc_wake_table() . ' SET wake_at = %d, beat_at = beat_at - 11, lease_until = 0, claim = NULL WHERE install_id = %s', time() - 1, (string) ( $row['install_id'] ?? '' ) ) );
		break;

	case 'aged':
		$row = r18s_row();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . cbc_wake_table() . ' SET beat_at = beat_at - 11 WHERE install_id = %s', (string) ( $row['install_id'] ?? '' ) ) );
		break;

	case 'row':
		// row FIELD VALUE LABEL: the shop's trigger row has FIELD = VALUE.
		$row = r18s_row();
		r18s_check( null !== $row && (string) $row[ (string) $args[1] ] === (string) $args[2], 'stranica: ' . ( $args[3] ?? $args[1] ), null === $row ? 'nema retka' : $args[1] . '=' . $row[ (string) $args[1] ] . ', last_code=' . $row['last_code'] . ', error=' . $row['error'] );
		break;

	case 'signer':
		// signer EXPECT-KID|none: which key would sign (with the file of R18_KEY_FILE or this run's).
		r18s_trigger_env();
		$signer = cbc_wake_keys_signer( time() );
		r18s_check( ( $signer['kid'] ?? 'none' ) === (string) $args[1], 'stranica: potpisuje ' . $args[1] . ( isset( $args[2] ) ? ' (' . $args[2] . ')' : '' ), $signer['kid'] ?? 'none' );
		break;

	case 'monitor':
		// The admin list of installations: the shop's row, its trigger state and the key set it holds.
		$install = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . cbc_license_installs_table() . ' WHERE license_id = %d', (int) r18s_state()['license'] ), ARRAY_A );
		r18s_check( is_array( $install ) && (int) $install['wake_serial'] === (int) $args[1], 'stranica: izvještaj nosi verziju ključeva webshopa', 'wake_serial=' . ( $install['wake_serial'] ?? 'null' ) . ', očekivano ' . $args[1] );
		[ $label, , $bad ] = cbc_wake_site_state( r18s_row(), time() );
		r18s_check( ! $bad, 'stranica: nadzor okidača bez problema', $label );
		[ $have, $of ] = cbc_wake_serial_reach( (int) $args[1] );
		r18s_check( $have >= 1 && $of >= $have, 'stranica: doseg verzije ključeva (rotacija)', $have . ' od ' . $of );
		// What the list shows (admin only in the real page; rendered here without a login).
		ob_start();
		cbc_admin_render_installs();
		$html = (string) ob_get_clean();
		r18s_check( str_contains( $html, 'Okidač' ) && str_contains( $html, esc_html( $r18_host ) ), 'stranica: popis Instalacije prikazuje okidač' );
		ob_start();
		cbc_admin_render_wake_keys();
		$html = (string) ob_get_clean();
		r18s_check( str_contains( $html, 'Ključevi okidača' ) && ! str_contains( $html, (string) file_get_contents( $r18_dir . '/w-signing.key' ) ), 'stranica: kartica ključeva bez tajnog ključa' );
		break;

	case 'stored':
		// No product, supplier, credential, price or customer data reaches the trigger: its columns are fixed.
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . cbc_wake_table() );
		$allowed = array( 'install_id', 'license_id', 'host', 'path', 'route', 'plugin', 'ref', 'state', 'next_at', 'wake_at', 'beat_at', 'active_at', 'success_at', 'woken_at', 'ran', 'late', 'error', 'self_runs', 'fails', 'ok_at', 'last_code', 'last_wake', 'lease_until', 'claim', 'verified_at', 'created_at' );
		r18s_check( array() === array_diff( $columns, $allowed ), 'stranica: okidač čuva samo operativne podatke', implode( ',', $columns ) );
		break;

	case 'load':
		// The trigger's own cost on WordPress's database: N due rows, passes of 50, a transport that answers 202
		// at once (no network); then the rows go. Rows are this run's (host load-N.r18.cbc-sandbox.hr).
		$count = (int) ( $args[1] ?? 1000 );
		$map   = array();
		$now   = time();
		$lic   = (int) r18s_state()['license'];

		for ( $i = 0; $i < $count; $i++ ) {
			$host         = 'load-' . $i . '.r18.cbc-sandbox.hr';
			$map[ $host ] = '127.0.0.1:9';
			$wpdb->insert(
				cbc_wake_table(),
				array(
					'install_id' => md5( 'r18-load-' . $i ),
					'license_id' => $lic,
					'host'       => $host,
					'ref'        => hash( 'sha256', (string) $i ),
					'state'      => 'active',
					'next_at'    => $now - 60,
					'wake_at'    => $now - $i % 300,
					'beat_at'    => $now - 600,
					'created_at' => $now,
				)
			);
		}

		r18s_trigger_env();
		$transport = new class() extends ConnectByCode\Central\Transport {
			public function send( array $requests ): array {
				return array_map( static fn(): array => array( 'code' => 202, 'body' => '{"accepted":true}', 'retry' => 0, 'error' => '', 'ms' => 1 ), $requests );
			}
		};
		$signer    = cbc_wake_keys_signer( $now );
		$trigger   = new ConnectByCode\Central\Trigger( new Cbc_Wake_Store(), 'cbc_wake_licenses', new ConnectByCode\Central\Signer( $signer['kid'], $signer['secret'] ), new ConnectByCode\Central\Guard( null, $map ), $transport );
		$passes    = 0;
		$woken     = 0;
		$most      = 0;
		$queries   = 0;
		$start     = microtime( true );

		do {
			$before   = $trigger->queries;
			$pass     = $trigger->tick( $now );
			$queries  = max( $queries, $trigger->queries - $before );
			$most     = max( $most, $pass['ms'] );
			$woken   += $pass['woken'];
			++$passes;
		} while ( $pass['claimed'] > 0 && $passes < 1000 );

		$total = microtime( true ) - $start;
		$left  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_wake_table() . " WHERE host LIKE 'load-%%' AND wake_at <= %d", $now ) );
		$wpdb->query( 'DELETE FROM ' . cbc_wake_table() . " WHERE host LIKE 'load-%.r18.cbc-sandbox.hr'" );
		r18s_check( $count === $woken && 0 === $left, 'opterećenje (stranica): ' . $count . ' dospjelih trgovina, svaka probuđena jednom', $woken . ' buđenja, ' . ( $passes - 1 ) . ' prolaza po ' . ConnectByCode\Central\Trigger::BATCH . ', najdulji prolaz ' . $most . ' ms, najviše ' . $queries . ' SQL upita po prolazu, ukupno ' . round( $total, 2 ) . ' s' );
		break;

	case 'cleanup':
		$state = r18s_state();
		$id    = (int) ( $state['license'] ?? 0 );
		$back  = (array) json_decode( (string) @file_get_contents( $r18_dir . '/site-backup.json' ), true );

		if ( $id > 0 ) {
			$wpdb->delete( cbc_license_table(), array( 'id' => $id ) );
			$wpdb->delete( cbc_license_installs_table(), array( 'license_id' => $id ) );
			cbc_wake_forget_license( $id );
		}

		$wpdb->query( 'DELETE FROM ' . cbc_wake_table() . " WHERE host LIKE '%r18.cbc-sandbox.hr%'" );

		if ( isset( $state['started'] ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . cbc_admin_log_table() . " WHERE action LIKE 'wake\\_%%' AND admin_email = '' AND created_at >= %s", $state['started'] ) );
		}

		if ( array_key_exists( 'raw', $back ) ) {
			if ( null === $back['raw'] ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => CBC_WAKE_KEYS ) );
			} else {
				$wpdb->update( $wpdb->options, array( 'option_value' => $back['raw'] ), array( 'option_name' => CBC_WAKE_KEYS ) );
			}

			wp_cache_delete( CBC_WAKE_KEYS, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			r18s_check( r18s_raw_option() === $back['raw'], 'stranica: ključevi okidača vraćeni točno kao prije (pročitano iz baze)' );
			@unlink( $r18_dir . '/site-backup.json' );
		}

		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . cbc_license_table() . ' WHERE id = %d', $id ) ) + (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . cbc_wake_table() . " WHERE host LIKE '%r18.cbc-sandbox.hr%'" );
		r18s_check( 0 === $left, 'stranica: testna licenca i retci okidača uklonjeni' );
		break;
}

echo 'SUMMARY ', implode( ' ', r18s_count() ), "\n";
