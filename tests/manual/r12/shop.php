<?php
/**
 * korak-r12, the shop and the trigger end to end (wp eval-file shop.php <step>).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Central\Trigger;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\License\License;
use ConnectByCode\Wake\Beat;
use ConnectByCode\Wake\Wake;

require __DIR__ . '/lib.php';

$step = (string) ( $args[0] ?? '' );

switch ( $step ) {
	case 'setup':
		// A license of this run: the activation answer signed with the test key pair, as connect.code.hr would.
		add_filter(
			'pre_http_request',
			static function ( $pre, $request, $url ) {
				if ( ! str_ends_with( (string) $url, '/wp-json/cbc/v1/license/activate' ) ) {
					return $pre;
				}

				$rights = array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true );
				$body   = array( 'ok' => true, 'plan' => 'business', 'lifetime' => false, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active', 'issued_at' => time(), 'rights' => $rights );

				$body['signature_v2'] = base64_encode( sodium_crypto_sign_detached( License::text( R12_KEY, R12_HOST, 'business', $rights, false, $body['expires_at'], $body['issued_at'] ), base64_decode( (string) getenv( 'R12_LIC_SECRET' ) ) ) );

				return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
			},
			10,
			3
		);

		$connected = License::connect( R12_KEY );
		r12_check( true === $connected && License::is_active(), 'testna licenca aktivna', is_wp_error( $connected ) ? $connected->get_error_code() : '' );
		r12_sql( 'INSERT INTO licenses (license_key, site_host) VALUES (?, ?)', array( R12_KEY, R12_HOST ) );
		r12_clear();
		r12_check( Wake::enabled() && (bool) preg_match( '/^[0-9a-f]{32}$/', Wake::id() ), 'buđenje omogućeno, ID instalacije', Wake::id() );
		break;

	case 'register':
		$sent = Beat::maybe();
		$row  = r12_row();
		r12_check( $sent && null !== $row && 'verify' === $row['state'], 'prva prijava: instalacija čeka potvrdu domene', null === $row ? 'nema retka' : $row['state'] );

		$tick = r12_trigger()->tick( time() );
		$row  = r12_row();
		r12_check( 'active' === $row['state'] && (int) $row['verified_at'] > 0 && R12_HOST === $row['host'], 'potvrda domene: trgovina dokazala ključ licence (HMAC), instalacija aktivna', wp_json_encode( $tick ) );

		// A proof from someone without the key: the trigger keeps the installation unproved.
		r12_sql( "UPDATE wake_sites SET state = 'verify', wake_at = 0 WHERE install_id = ?", array( Wake::id() ) );
		r12_sql( "UPDATE licenses SET license_key = 'CC-OTHER-KEY-0001' WHERE site_host = ?", array( R12_HOST ) );
		r12_trigger()->tick( time() );
		$row = r12_row();
		r12_check( 'verify' === $row['state'] && 'proof' === $row['error'], 'dokaz s drugim ključem odbijen', $row['state'] . '/' . $row['error'] );
		r12_sql( 'UPDATE licenses SET license_key = ? WHERE site_host = ?', array( R12_KEY, R12_HOST ) );
		r12_sql( 'UPDATE wake_sites SET wake_at = 0, fails = 0 WHERE install_id = ?', array( Wake::id() ) );
		r12_unrate();
		r12_trigger()->tick( time() );
		r12_check( 'active' === r12_row()['state'], 'ponovna potvrda uspjela' );
		break;

	case 'idle':
		r12_clear();
		delete_option( Beat::OPTION );
		r12_age_beat();
		$sent = Beat::maybe();
		$row  = r12_row();
		r12_check( $sent && 0 === (int) $row['next_at'] && (int) $row['wake_at'] >= time() + Trigger::LEASE - 10, 'bez poslova: sljedeće buđenje tek nakon zakupa (6 h), kao rezerva', 'next ' . $row['next_at'] . ', za ' . ( (int) $row['wake_at'] - time() ) . ' s' );
		$tick = r12_trigger()->tick( time() );
		r12_check( 0 === $tick['claimed'], 'bez poslova: okidač ne budi trgovinu', wp_json_encode( $tick ) );
		r12_check( false === Beat::maybe(), 'nepromijenjen rok: nema nove prijave' );
		break;

	case 'wake':
		// No visitor and no cron in this shop: only the trigger can start the job.
		update_option( 'r12_sleep', '3', false );
		delete_option( 'r12_runs' );
		delete_option( 'r12_done' );
		$due = time() - 5;
		r12_job( $due );
		r12_age_beat();
		Beat::maybe();
		$row = r12_row();
		$in  = (int) $row['wake_at'] - max( $due, time() );
		r12_check( (int) $row['next_at'] === $due && $in >= Trigger::FIRST && $in < Trigger::FIRST + Trigger::OFFSET + 5, 'prijavljen dospjeli posao: buđenje 5 min nakon roka (trgovina još nepoznata) + stabilni pomak', 'za ' . $in . ' s, pomak ' . Trigger::offset( Wake::id() ) );

		// The wake comes a minute after the report: the shop's report after the job is not too close to it.
		r12_sql( 'UPDATE wake_sites SET wake_at = ? WHERE install_id = ?', array( time() - 1, Wake::id() ) );
		r12_age_beat();
		r12_unrate();
		$start = microtime( true );
		$tick  = r12_trigger()->tick( time() );
		$took  = microtime( true ) - $start;
		r12_check( 1 === $tick['woken'] && $took < 2.0, 'buđenje prihvaćeno odmah (202), bez čekanja posla od 3 s', sprintf( '%.2f s, %s', $took, wp_json_encode( $tick ) ) );
		r12_check( '' === r12_option( 'r12_done' ), 'prihvaćeno nije izvršeno: posao još radi nakon odgovora' );

		$ran = r12_wait( static fn() => '' !== r12_option( 'r12_done' ), 20 );
		r12_check( $ran && '1' === r12_option( 'r12_runs' ), 'posao stvarno izvršen nakon buđenja, jednom', 'pokretanja ' . r12_option( 'r12_runs' ) . ', početak ' . ( '' === r12_option( 'r12_ran' ) ? '-' : sprintf( '%.1f s od roka', (float) r12_option( 'r12_ran' ) - $due ) ) );

		$back = r12_wait( static fn() => (int) ( r12_row()['woken_at'] ?? 0 ) > 0 && (int) r12_row()['ran'] >= 1, 15 );
		$row  = r12_row();
		r12_check( $back && 0 === (int) $row['next_at'], 'trgovina nakon posla prijavila rezultat i novi rok', 'ran ' . $row['ran'] . ', next ' . $row['next_at'] . ', aktivnost ' . $row['active_at'] );
		r12_age_beat();
		r12_job( time() + 600 );
		Beat::maybe();
		$in = (int) r12_row()['wake_at'] - ( time() + 600 );
		r12_check( $in >= Trigger::GRACE && $in < Trigger::GRACE + Trigger::OFFSET + 5, 'trgovina koja je trebala buđenje: sljedeće 60 s nakon roka', $in . ' s' );
		r12_clear();
		update_option( 'r12_sleep', '0', false );
		break;

	case 'backlog':
		// More due work than one wake can run (time limit 5 s, three jobs of 3 s): the shop reports what is
		// left at once, and the trigger comes back for it after the grace, not after the recheck.
		update_option( 'r12_sleep', '3', false );
		update_option( 'r12_limit', '5', false );
		delete_option( 'r12_runs' );
		$due = time() - 5;
		r12_job( $due );
		r12_job( $due );
		r12_job( $due );
		r12_age_beat();
		Beat::maybe();
		r12_sql( 'UPDATE wake_sites SET wake_at = ? WHERE install_id = ?', array( time() - 1, Wake::id() ) );
		r12_age_beat();
		r12_unrate();
		$at   = time();
		$tick = r12_trigger()->tick( $at );
		$back = r12_wait( static fn() => (int) r12_row()['beat_at'] >= $at && '2' === r12_option( 'r12_runs' ), 25 );
		$row  = r12_row();
		$in   = (int) $row['wake_at'] - time();
		r12_check( 1 === $tick['woken'] && $back && (int) $row['next_at'] > 0 && (int) $row['next_at'] <= time() && $in <= Trigger::GRACE + Trigger::OFFSET + 5, 'nedovršeni posao nakon buđenja: trgovina odmah javlja preostali rok, okidač se vraća nakon praga (ne nakon 15 min)', 'pokretanja ' . r12_option( 'r12_runs' ) . ', next ' . ( (int) $row['next_at'] - $due ) . ' s od roka, buđenje za ' . $in . ' s' );

		// The trigger comes back: the rest runs.
		r12_sql( 'UPDATE wake_sites SET wake_at = ? WHERE install_id = ?', array( time() - 1, Wake::id() ) );
		r12_age_beat();
		r12_unrate();
		r12_trigger()->tick( time() );
		$ran = r12_wait( static fn() => '3' === r12_option( 'r12_runs' ), 20 );
		r12_check( $ran, 'drugo buđenje izvršava ostatak', 'pokretanja ' . r12_option( 'r12_runs' ) );
		r12_wait( static fn() => 0 === (int) r12_row()['next_at'], 15 );

		// A quick drain reports while the tick still holds the row: its time wins over the recheck.
		update_option( 'r12_sleep', '0', false );
		r12_job( time() - 5 );
		r12_job( time() + 300 );
		r12_age_beat();
		Beat::maybe();
		r12_sql( 'UPDATE wake_sites SET wake_at = ? WHERE install_id = ?', array( time() - 1, Wake::id() ) );
		r12_unrate();
		$at      = time();
		$waiting = new class() extends ConnectByCode\Central\Transport {
			public int $since = 0;
			public function send( array $requests ): array {
				$out = parent::send( $requests );
				r12_wait( fn() => (int) r12_row()['beat_at'] >= $this->since, 15 );
				return $out;
			}
		};
		$waiting->since = $at;
		r12_age_beat();
		ConnectByCode\Central\trigger( $waiting )->tick( $at );
		$row = r12_row();
		$in  = (int) $row['wake_at'] - (int) $row['next_at'];
		r12_check( (int) $row['beat_at'] >= $at && $in >= Trigger::GRACE && $in < Trigger::GRACE + Trigger::OFFSET + 5, 'prijava tijekom zakupa retka: vrijedi njezin rok (bez 15 min čekanja)', 'buđenje ' . $in . ' s nakon roka, prijava ' . ( (int) $row['beat_at'] - $at ) . ' s nakon prolaza' );
		r12_check( 202 === (int) $row['last_code'] && (int) $row['ran'] >= 1, '202 je samo prihvat: rezultat (ran) stiže prijavom trgovine', 'ran ' . $row['ran'] );
		r12_clear();
		delete_option( 'r12_limit' );
		break;

	case 'r13':
		// R13: XML entities, the first key of a merchant's own SFTP server, the license bound to its domain.
		$xml = ConnectByCode\Hub\Xml::class;
		r12_check( ! $xml::dtd( '<?xml version="1.0"?><items><item/></items>' ) && ! $xml::dtd( '<?xml version="1.0"?><!DOCTYPE items><items/>' ), 'XML bez DTD-a i s golim DOCTYPE se čita' );
		r12_check( $xml::dtd( '<!DOCTYPE a [<!ENTITY x "y">]><a>&x;</a>' ) && $xml::dtd( '<!DOCTYPE a SYSTEM "file:///etc/passwd"><a/>' ) && $xml::dtd( '<!DOCTYPE a PUBLIC "-//x" "http://x/d.dtd"><a/>' ) && $xml::dtd( mb_convert_encoding( '<!DOCTYPE a [<!ENTITY x "y">]><a/>', 'UTF-16LE' ) ), 'XML s entitetima, SYSTEM/PUBLIC DTD-om i u UTF-16 se odbija' );
		$file = tempnam( sys_get_temp_dir(), 'r13' );
		file_put_contents( $file, '<?xml version="1.0"?><!DOCTYPE l [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><l><i>&b;</i></l>' );
		$refused = '';
		try {
			$xml::count( $file, 'i' );
		} catch ( ConnectByCode\Hub\Suppliers\Supplier_Error $e ) {
			$refused = $e->reason;
		}
		unlink( $file );
		r12_check( 'format' === $refused, 'datoteka s entitetima („billion laughs”) odbijena prije čitanja', $refused );

		// SFTP: an unknown key is shown, never taken by a background job, taken by a second "Testiraj vezu".
		delete_option( 'cbc_host_keys_shown' );
		$keys  = get_option( 'cbc_host_keys', array() );
		$type  = new ReflectionProperty( ConnectByCode\Hub\Worker::class, 'type' );
		$type->setAccessible( true );
		$try   = static function ( string $as, string $offered ) use ( $type ): string {
			$type->setValue( null, $as );
			try {
				ConnectByCode\Hub\Host_Keys::check( 'sftp.r13.test', 22, $offered );
				return 'ok';
			} catch ( ConnectByCode\Hub\Suppliers\Supplier_Error $e ) {
				return $e->reason . ':' . ( str_contains( $e->getMessage(), $offered ) ? 'shown' : '' );
			} finally {
				$type->setValue( null, '' );
			}
		};
		$known = static fn() => (string) ( get_option( 'cbc_host_keys', array() )['sftp.r13.test:22'] ?? '' );
		r12_check( 'host_key:shown' === $try( '', 'SHA256:AAA' ) && '' === $known() && array() === get_option( 'cbc_host_keys_shown', array() ), 'pozadinski posao: nepoznat ključ ne prihvaća, prijava se ne šalje' );
		r12_check( 'host_key:shown' === $try( 'connection_check', 'SHA256:AAA' ) && '' === $known(), 'prvi „Testiraj vezu”: prikazan otisak, prijava se ne šalje, ništa nije zapamćeno' );
		r12_check( 'host_key:shown' === $try( 'connection_check', 'SHA256:BBB' ) && '' === $known(), 'drugi otisak pri ponovnom testu: nije prihvaćen (prikazan novi)' );
		r12_check( 'ok' === $try( 'connection_check', 'SHA256:BBB' ) && 'SHA256:BBB' === $known(), 'ponovni „Testiraj vezu” s istim otiskom: otisak zapamćen' );
		r12_check( 'host_key:shown' === $try( 'connection_check', 'SHA256:CCC' ) && 'host_key:shown' === $try( 'connection_check', 'SHA256:CCC' ) && 'SHA256:BBB' === $known(), 'promijenjeni otisak: prijava blokirana, zapamćeni ostaje' );
		update_option( 'cbc_host_keys', $keys, false );
		delete_option( 'cbc_host_keys_shown' );

		// License: an answer stored before 2.1.0 has no host; nothing reaches a supplier until the site confirms it.
		// (The license check's report reads the installation ID, which a domain change renews: kept aside.)
		$wake   = array_map( 'get_option', array_combine( $names = array( 'cbc_install_id', 'cbc_install_host', 'cbc_wake_ref', 'cbc_wake_beat' ), $names ) );
		$option = get_option( 'cbc_hub_site' );
		$legacy = $option;
		unset( $legacy['host'] );
		update_option( 'cbc_hub_site', $legacy, false );
		delete_transient( 'cbc_license_bind' );
		$sent  = 0;
		$fetch = static function () use ( &$sent ) {
			return ConnectByCode\Hub\Calls::run(
				ConnectByCode\Hub\Calls::call( 'r13', array( 'username' => 'r13' ), 'GET r13' ),
				static function () use ( &$sent ) {
					++$sent;
					return 'ok';
				}
			);
		};
		$waited = '';
		try {
			$fetch();
		} catch ( ConnectByCode\Hub\Retry_Later $e ) {
			$waited = $e->getMessage();
		}
		r12_check( ! License::bound() && '' !== $waited && 0 === $sent && License::has_license(), 'starija licenca bez domene, licencni poslužitelj ne odgovara: poziv dobavljaču čeka, licenca ostaje', $waited );

		// The site answers for this host: bound, the request goes.
		$check = static function ( $pre, $request, $url ) {
			if ( ! str_ends_with( (string) $url, '/wp-json/cbc/v1/license/check' ) ) {
				return $pre;
			}
			$rights = array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true );
			$body   = array( 'ok' => true, 'plan' => 'business', 'lifetime' => false, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active', 'issued_at' => time(), 'rights' => $rights );
			$body['signature_v2'] = base64_encode( sodium_crypto_sign_detached( License::text( R12_KEY, R12_HOST, 'business', $rights, false, $body['expires_at'], $body['issued_at'] ), base64_decode( (string) getenv( 'R12_LIC_SECRET' ) ) ) );
			return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		};
		add_filter( 'pre_http_request', $check, 10, 3 );
		delete_transient( 'cbc_license_bind' );
		$fetch();
		r12_check( License::bound() && 1 === $sent && R12_HOST === get_option( 'cbc_hub_site' )['host'], 'licencni poslužitelj potvrdio domenu: domena zapamćena, poziv prolazi', 'poziva ' . $sent );

		// A copy on another domain: refused before any request, even with the license copied.
		update_option( 'home', 'http://staging.cbc-sandbox.hr' );
		delete_transient( 'cbc_license_bind' );
		remove_filter( 'pre_http_request', $check, 10 );
		$waited = '';
		try {
			$fetch();
		} catch ( ConnectByCode\Hub\Retry_Later $e ) {
			$waited = $e->getMessage();
		}
		r12_check( License::moved() && '' !== $waited && 1 === $sent, 'kopija na drugoj domeni: poziv dobavljaču se ne šalje', $waited );
		update_option( 'home', 'http://' . R12_HOST );
		update_option( 'cbc_hub_site', $option, false );
		delete_transient( 'cbc_license_bind' );
		r12_check( License::bound() && License::is_active(), 'licenca vraćena, aktivna na svojoj domeni' );
		foreach ( $wake as $name => $value ) {
			update_option( $name, $value, false );
		}
		break;

	case 'attacks':
		r12_unrate();
		$before = (array) get_option( Wake::STATE, array() );
		$ok     = r12_token();
		$cases  = array(
			'pogrešan potpis'         => array_merge( $ok, array( 'sig' => base64_encode( random_bytes( 64 ) ) ) ),
			'izmijenjen sadržaj'      => array_merge( $ok, array( 'exp' => (int) $ok['exp'] + 60 ) ),
			'istekao token'           => r12_resign( array_merge( $ok, array( 'ts' => time() - 400, 'exp' => time() - 280 ) ) ),
			'predug vijek'            => r12_resign( array_merge( $ok, array( 'exp' => time() + 3600 ) ) ),
			'druga instalacija'       => r12_resign( array_merge( $ok, array( 'install' => str_repeat( 'a', 32 ) ) ) ),
			'druga domena'            => r12_resign( array_merge( $ok, array( 'host' => 'drugi.cbc-sandbox.hr' ) ) ),
			'pogrešna tajna (ref)'    => r12_resign( array_merge( $ok, array( 'ref' => str_repeat( '0', 64 ) ) ) ),
			'nepoznat ključ'          => r12_resign( $ok, 'nepoznat' ),
			'proizvoljna radnja'      => r12_resign( array_merge( $ok, array( 'purpose' => 'do_action' ) ) ),
			'hook u zahtjevu'         => r12_token() + array( 'hook' => 'shutdown' ),
			'potvrda bez izazova'     => r12_resign( array_merge( $ok, array( 'purpose' => 'verify', 'challenge' => '' ) ) ),
		);
		$codes = array();

		foreach ( $cases as $label => $token ) {
			$codes[ $label ] = r12_post( array( (string) wp_json_encode( $token ) ) )[0];
		}

		$codes['prevelik zahtjev'] = r12_post( array( (string) wp_json_encode( $ok + array( 'pad' => str_repeat( 'x', 3000 ) ) ) ) )[0];
		$codes['nije JSON']        = r12_post( array( 'wake=1' ) )[0];

		foreach ( $codes as $label => $answer ) {
			$expect = 'hook u zahtjevu' === $label ? 202 : 403;

			if ( 'hook u zahtjevu' === $label ) {
				// Extra fields are ignored: a valid token still only wakes; nothing else runs.
				r12_check( 202 === $answer['code'], 'nepoznato polje (hook) se ignorira, token i dalje samo budi', (string) $answer['code'] );
				continue;
			}

			// A body that is not JSON already stops at WordPress's REST server (400), before the plugin.
			$fine = 'nije JSON' === $label ? 400 === $answer['code'] : $expect === $answer['code'] && 'denied' === ( $answer['body']['error'] ?? '' );
			r12_check( $fine, 'odbijeno: ' . $label, $answer['code'] . ' ' . ( $answer['body']['error'] ?? $answer['body']['code'] ?? '' ) );
		}

		r12_unrate();
		$first  = r12_post( array( (string) wp_json_encode( $ok ) ) )[0];
		$replay = r12_post( array( (string) wp_json_encode( $ok ) ) )[0];
		r12_check( 202 === $first['code'], 'ispravan token prihvaćen', (string) $first['code'] );
		r12_check( 409 === $replay['code'] && 'replay' === ( $replay['body']['error'] ?? '' ), 'ponovljeni zahtjev (isti nonce) odbijen', (string) $replay['code'] );
		r12_check( 404 === r12_post( array( '' ), 'GET' )[0]['code'], 'GET na ruti ne postoji (samo POST)' );
		break;

	case 'rate':
		delete_option( 'r12_runs' );
		r12_job( time() - 1 );
		r12_unrate();
		$both  = r12_post( array( (string) wp_json_encode( r12_token() ), (string) wp_json_encode( r12_token() ) ) );
		$codes = array( $both[0]['code'], $both[1]['code'] );
		sort( $codes );
		r12_check( array( 202, 429 ) === $codes, 'dva istodobna buđenja: jedno prihvaćeno, drugo 429', implode( '/', $codes ) );
		$retry = 429 === $both[0]['code'] ? $both[0]['retry'] : $both[1]['retry'];
		r12_check( Wake::RATE === $retry, 'Retry-After odgovara ograničenju (20 s)', (string) $retry );
		r12_wait( static fn() => '' !== r12_option( 'r12_runs' ), 15 );
		sleep( 1 );
		r12_check( '1' === r12_option( 'r12_runs' ), 'posao izvršen jednom (bez duplikata)', r12_option( 'r12_runs' ) );
		$again = r12_post( array( (string) wp_json_encode( r12_token() ) ) )[0];
		r12_check( 429 === $again['code'], 'novo buđenje unutar 20 s: 429', (string) $again['code'] );
		break;

	case 'cron':
		// A shop whose hosting cron (or visits) runs the jobs: the trigger learns it from the reports and stays away.
		r12_clear();
		r12_sql( 'UPDATE wake_sites SET self_runs = 0, last_wake = 0 WHERE install_id = ?', array( Wake::id() ) );

		for ( $i = 1; $i <= 3; $i++ ) {
			r12_age_beat();
			r12_job( time() - 2 );
			Beat::maybe();
			r12_age_beat();
			// The hosting cron: Action Scheduler's own runner.
			ActionScheduler_QueueRunner::instance()->run( 'cron' );
			sleep( 1 );
			Beat::maybe();
		}

		$row  = r12_row();
		$tick = r12_trigger()->tick( time() );
		r12_check( 0 === $tick['claimed'] && 0 === (int) $row['last_wake'], 'cron trgovine izvršio poslove: okidač ne budi', wp_json_encode( $tick ) . ', samostalno ' . $row['self_runs'] );
		r12_check( (int) $row['self_runs'] >= Trigger::SELF_RUNS, 'okidač prepoznao samostalan rad (3 puta zaredom)', (string) $row['self_runs'] );

		r12_age_beat();
		$due = time() + 900;
		r12_job( $due );
		Beat::maybe();
		$row = r12_row();
		r12_check( (int) $row['wake_at'] - $due >= Trigger::SELF_GRACE, 'za takvu trgovinu buđenje tek 10 min nakon roka (rezerva)', ( (int) $row['wake_at'] - $due ) . ' s' );
		r12_clear();
		break;

	case 'outage-set':
		update_option( 'r12_central', 'http://localhost:' . getenv( 'R12_DEAD_PORT' ), false );
		r12_check( true, 'okidač nedostupan (sljedeći procesi zovu zatvoreni port)' );
		break;

	case 'outage':
		delete_option( Beat::OPTION );
		delete_option( 'r12_runs' );
		r12_job( time() - 1 );
		r12_age_beat();
		$start = microtime( true );
		$sent  = Beat::maybe();
		$took  = microtime( true ) - $start;
		$state = (array) get_option( Beat::OPTION );
		r12_check( ! $sent && $took < 4 && 1 === (int) $state['fails'] && (int) $state['retry_at'] >= time() + 290, 'prijava ne uspije brzo, sljedeći pokušaj za 5 min', sprintf( '%.2f s, %s', $took, wp_json_encode( $state ) ) );
		$start = microtime( true );
		Beat::maybe();
		r12_check( microtime( true ) - $start < 0.2, 'do tada bez novih pokušaja (bez čekanja)' );
		r12_check( License::is_active(), 'licenca nepromijenjena' );
		Schedule::run();
		ActionScheduler_QueueRunner::instance()->run( 'cron' );
		r12_check( '1' === r12_option( 'r12_runs' ), 'lokalni raspored i cron rade dalje bez okidača', r12_option( 'r12_runs' ) );
		break;

	case 'outage-end':
		delete_option( 'r12_central' );
		r12_check( true, 'okidač ponovno dostupan (sljedeći procesi)' );
		break;

	case 'outage-back':
		$state             = (array) get_option( Beat::OPTION );
		$state['retry_at'] = 0;
		update_option( Beat::OPTION, $state, false );
		r12_age_beat();
		$before = (int) r12_row()['beat_at'];
		r12_check( Beat::maybe() && (int) r12_row()['beat_at'] > $before, 'okidač ponovno dostupan: jedna prijava, bez nadoknade' );
		break;

	case 'interrupt':
		$id = Wake::id();
		r12_clear();
		r12_job( time() - 1 );
		// A tick that died after claiming: its claim holds the row until the lease ends.
		r12_sql( "UPDATE wake_sites SET wake_at = ?, claim = 'deaddeaddeaddead', lease_until = ? WHERE install_id = ?", array( time() - 1, time() + Trigger::CLAIM, $id ) );
		$tick = r12_trigger()->tick( time() );
		r12_check( 0 === $tick['claimed'], 'zahtjev prekinutog prolaza drži redak do isteka (bez duplikata)', wp_json_encode( $tick ) );

		r12_sql( 'UPDATE wake_sites SET lease_until = ? WHERE install_id = ?', array( time() - 1, $id ) );
		// Three shops that cannot be reached: slow (8 s), a redirect, a port nobody listens on.
		$fake = array();

		foreach ( array( 'slow', 'redirect', 'dead' ) as $name ) {
			$fake[ $name ] = substr( hash( 'sha256', $name ), 0, 32 );
			r12_sql(
				"INSERT INTO wake_sites (install_id, license_id, host, ref, state, wake_at, created_at, ok_at) VALUES (?, 1, ?, ?, 'active', ?, ?, ?)",
				array( $fake[ $name ], $name . '.cbc-sandbox.hr', str_repeat( 'b', 64 ), time() - 1, time(), time() )
			);
		}

		r12_unrate();
		$start = microtime( true );
		$tick  = r12_trigger()->tick( time() );
		$took  = microtime( true ) - $start;
		r12_check( 4 === $tick['claimed'] && 1 === $tick['woken'] && 3 === $tick['failed'], 'nakon isteka: preuzeto, trgovina probuđena, tri nedostupne odvojeno', wp_json_encode( $tick ) );
		r12_check( $took < 7.5, 'spora trgovina ne blokira ostale (paralelno, istek 5 s)', sprintf( '%.1f s', $took ) );

		foreach ( $fake as $name => $install ) {
			$row = r12_row( $install );
			$in  = (int) $row['wake_at'] - time();
			r12_check( 1 === (int) $row['fails'] && $in >= 290 && $in <= 370 && null === $row['claim'], 'nedostupna (' . $name . '): odgoda 5 min, redak otpušten', $row['error'] . ' ' . $row['last_code'] . ', za ' . $in . ' s' );
		}

		r12_check( 302 === (int) r12_row( $fake['redirect'] )['last_code'], 'preusmjeravanje se ne slijedi' );
		// Rows left by earlier steps of the full run may fall due here too: measured are the unreachable rows
		// (untouched, no new failure) and the shop just woken (never woken twice).
		$woken = (int) r12_row()['last_wake'];
		$again = r12_trigger()->tick( time() );
		$held  = array_filter( $fake, static fn( $install ) => 1 !== (int) r12_row( $install )['fails'] );
		r12_check( ! $held && 0 === $again['failed'] && (int) r12_row()['last_wake'] === $woken, 'u sljedećem prolazu nedostupne ne zauzimaju okidač, probuđena trgovina se ne budi ponovno', wp_json_encode( $again ) );

		// Three days without any answer: the trigger stops until the shop reports again.
		r12_sql( 'UPDATE wake_sites SET wake_at = ?, ok_at = ?, created_at = ? WHERE install_id = ?', array( time() - 1, time() - 4 * DAY_IN_SECONDS, time() - 4 * DAY_IN_SECONDS, $fake['dead'] ) );
		r12_trigger()->tick( time() );
		$row = r12_row( $fake['dead'] );
		r12_check( 'unreachable' === $row['state'] && Trigger::NEVER === (int) $row['wake_at'], 'nakon 3 dana bez odgovora: čeka novu prijavu trgovine', $row['state'] );
		r12_sql( 'DELETE FROM wake_sites WHERE install_id IN (?, ?, ?)', array_values( $fake ) );
		r12_clear();
		break;

	case 'clone':
		$original = Wake::id();
		$rows     = (int) r12_trigger()->all( 'SELECT COUNT(*) AS n FROM wake_sites' )[0]['n'];
		update_option( 'home', 'http://kopija.cbc-sandbox.hr' );
		$clone = Wake::id();
		r12_check( $clone !== $original, 'kopija baze na drugoj domeni dobiva novi ID instalacije' );
		r12_check( License::moved() && ! License::is_active(), 'kopija na drugoj domeni: licenca neaktivna, raspored i buđenje ne zovu dobavljače (R13)' );
		r12_age_beat();
		r12_check( ! Beat::maybe() && null === r12_row( $clone ), 'kopija nije licencna domena: okidač je ne prihvaća' );
		r12_check( R12_HOST === r12_row( $original )['host'] && $rows === (int) r12_trigger()->all( 'SELECT COUNT(*) AS n FROM wake_sites' )[0]['n'], 'izvorna instalacija i dalje vezana uz svoju domenu' );
		update_option( 'home', 'http://' . R12_HOST );
		r12_check( ! License::moved() && License::is_active(), 'na licencnoj domeni licenca ponovno aktivna' );
		$again = Wake::id();
		delete_option( Beat::OPTION );
		Beat::maybe();
		r12_check( 'verify' === r12_row( $again )['state'], 'nova instalacija na istoj domeni (reinstalacija) najprije dokazuje domenu' );
		r12_sql( 'UPDATE wake_sites SET wake_at = 0 WHERE install_id = ?', array( $again ) );
		r12_trigger()->tick( time() );
		$hosts = r12_trigger()->all( 'SELECT install_id, state FROM wake_sites WHERE host LIKE ?', array( R12_HOST . '%' ) );
		r12_check( 1 === count( $hosts ) && $again === $hosts[0]['install_id'] && 'active' === $hosts[0]['state'], 'nakon dokaza zamjenjuje staru instalaciju (jedan redak po domeni)', wp_json_encode( $hosts ) );
		break;

	case 'twin-prepare':
		for ( $i = 1; $i <= 40; $i++ ) {
			r12_sql(
				"INSERT INTO wake_sites (install_id, license_id, host, ref, state, wake_at, created_at, ok_at) VALUES (?, 1, ?, ?, 'active', ?, ?, ?)",
				array( substr( hash( 'sha256', 'c' . $i ), 0, 32 ), 'c' . $i . '.cbc-sandbox.hr', str_repeat( 'c', 64 ), time() - 1, time(), time() )
			);
		}

		r12_sql( 'UPDATE wake_sites SET wake_at = ? WHERE install_id = ?', array( time() + 3600, Wake::id() ) );
		@unlink( (string) getenv( 'R12_COUNT_LOG' ) ); // phpcs:ignore
		r12_check( true, '40 dospjelih instalacija za dva istodobna prolaza' );
		break;

	case 'twin-run':
		$at = (int) ( $args[1] ?? 0 );
		time_sleep_until( (float) $at );
		echo wp_json_encode( r12_trigger()->tick( time() ) ), "\n";
		break;

	case 'twin-check':
		$lines = array_filter( explode( "\n", (string) @file_get_contents( (string) getenv( 'R12_COUNT_LOG' ) ) ) ); // phpcs:ignore
		$left  = (int) r12_trigger()->all( "SELECT COUNT(*) AS n FROM wake_sites WHERE host LIKE 'c%' AND (claim IS NOT NULL OR last_wake = 0)" )[0]['n'];
		r12_check( 40 === count( $lines ) && 40 === count( array_unique( $lines ) ) && 0 === $left, 'dva istodobna prolaza: svaka instalacija probuđena točno jednom', count( $lines ) . ' buđenja, ' . count( array_unique( $lines ) ) . ' različitih, neobrađeno ' . $left );
		r12_sql( "DELETE FROM wake_sites WHERE host LIKE 'c%'" );
		break;
}

r12_summary();
