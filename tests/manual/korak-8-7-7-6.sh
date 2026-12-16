#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.6 (prenosivi SFTP): SFTP radi u čistom PHP-u (phpseclib, vendor/), bez
# SFTP-a u PHP cURL-u, programa, shella i ekstenzija. Prijava lozinkom ili privatnim ključem (sa
# zaporkom), provjera ključa poslužitelja prije slanja pristupnih podataka (nepoznat ključ se nudi na
# potvrdu, promijenjen uvijek prekida vezu), streaming velike datoteke, prekid i nastavak (samo za istu
# verziju datoteke), sigurnosna ograničenja, min_interval i cijeli put izvora (Fetcher, čarobnjak,
# potvrda ključa u sučelju).
#
# Dvije vrste provjera:
#   - SIMULIRANO: bez mreže (otisci, čitanje ključeva, SSRF, oblik adrese);
#   - INTEGRACIJA: stvarni SSH/SFTP protokol prema izoliranom lokalnom poslužitelju (asyncssh, samo
#     127.0.0.1, vlastiti testni ključevi i korisnik, ne sistemski račun). Nije stvarni dobavljač.
# Za integraciju treba Python s paketima asyncssh i bcrypt (CBC_SFTP_PYTHON, inače python3); bez njega se taj dio
# preskače (SKIP) i izlazni kod nije 0.
#
# U trgovinu piše samo vlastite podatke: dobavljač test-k8776, SKU CBC-TEST-K8776-*, nacrti čarobnjaka
# ove provjere. Ograničenja poziva (cbc_recent): stanje se prije prve izmjene zapiše u datoteku, a na
# kraju (i kad provjera padne) vraćaju se samo zapisi ove provjere; zapisi stvarnih izvora se ne pišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-6.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-6.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK i ništa nije preskočeno.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak8776)"
STARTED=$(date +%s)
PIDS=()
cleanup() {
	for pid in "${PIDS[@]:-}"; do [ -n "$pid" ] && kill "$pid" 2>/dev/null; done
	rm -rf "$WORK"
}
trap cleanup EXIT

PY="${CBC_SFTP_PYTHON:-python3}"
SERVER=0

# ---------------------------------------------------------------- the test SFTP server
cat > "$WORK/server.py" <<'PY'
"""Isolated SFTP server for the plugin's tests: 127.0.0.1 only, its own keys and user, a jailed folder.
keys <dir>: writes host keys A and B, client keys and their fingerprints (keys.json).
serve <port> <hostkey> <root> <log> <dir>: serves until killed; logs connect, auth and the first read
of every open file (JSON lines). <root>/.cut "name offset" drops the connection once that file is read
at or past offset (once); stall.bin never answers a read."""
import asyncio, json, os, sys
import asyncssh

USER, PASSWORD, PHRASE = 'cbc-k8776', 'Sftp-K8776-tajna', 'Kljuc-K8776-zaporka'


def keys(d):
    out = {}
    for name in ('host_a', 'host_b'):
        k = asyncssh.generate_private_key('ssh-ed25519')
        k.write_private_key(f'{d}/{name}')
        out[name] = k.get_fingerprint('sha256')
    c = asyncssh.generate_private_key('ssh-ed25519')
    open(f'{d}/client_ed25519', 'wb').write(c.export_private_key('openssh', passphrase=PHRASE, cipher_name='aes256-ctr', rounds=16))  # as ssh-keygen writes it
    r = asyncssh.generate_private_key('ssh-rsa', key_size=2048)
    open(f'{d}/client_rsa.pem', 'wb').write(r.export_private_key('pkcs1-pem'))
    o = asyncssh.generate_private_key('ssh-ed25519')
    open(f'{d}/other_ed25519', 'wb').write(o.export_private_key('openssh'))
    open(f'{d}/authorized', 'wb').write(c.export_public_key() + r.export_public_key())
    json.dump(out, open(f'{d}/keys.json', 'w'))


def serve(port, hostkey, root, log, d):
    allowed = asyncssh.read_authorized_keys(f'{d}/authorized')

    def note(**e):
        with open(log, 'a') as f:
            f.write(json.dumps(dict(e, port=port)) + '\n')

    class Server(asyncssh.SSHServer):
        def connection_made(self, conn):
            note(event='connect')

        def begin_auth(self, username):
            return True

        def password_auth_supported(self):
            return True

        def validate_password(self, username, password):
            note(event='auth', method='password', ok=username == USER and password == PASSWORD)
            return username == USER and password == PASSWORD

        def public_key_auth_supported(self):
            return True

        def validate_public_key(self, username, key):
            ok = username == USER and allowed.validate(key, '127.0.0.1', '127.0.0.1') is not None
            note(event='auth', method='publickey', ok=ok)
            return ok

    class Files(asyncssh.SFTPServer):
        def __init__(self, chan):
            super().__init__(chan, chroot=root)
            self.seen = set()

        async def read(self, file_obj, offset, size):
            name = os.path.basename(os.fsdecode(file_obj.name))
            if id(file_obj) not in self.seen:
                self.seen.add(id(file_obj))
                note(event='read', file=name, offset=offset)
            cut = os.path.join(root, '.cut')
            if os.path.exists(cut):
                what, at = open(cut).read().split()
                if what == name and offset >= int(at):
                    os.remove(cut)
                    note(event='cut', file=name, offset=offset)
                    self.channel.get_connection().abort()
                    await asyncio.sleep(1)
            if name == 'stall.bin':
                await asyncio.sleep(120)
            return super().read(file_obj, offset, size)

    async def main():
        await asyncssh.listen('127.0.0.1', int(port), server_host_keys=[hostkey], server_factory=Server, sftp_factory=Files, allow_scp=False)
        open(log + f'.ready{port}', 'w').write('1')
        await asyncio.Future()

    asyncio.run(main())


if sys.argv[1] == 'keys':
    keys(sys.argv[2])
else:
    serve(*sys.argv[2:])
PY

free_port() { "$PY" -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }

if "$PY" -c 'import asyncssh, bcrypt' 2>/dev/null; then
	mkdir -p "$WORK/keys" "$WORK/root/out"
	"$PY" -W ignore "$WORK/server.py" keys "$WORK/keys" 2>/dev/null
	# Files of the server: a feed, a large and a cut file, one over the size limit (sparse), one that stalls.
	"$PY" - "$WORK/root/out" <<'PY'
import os, sys
d = sys.argv[1]
with open(f'{d}/feed.csv', 'w') as f:
    f.write('sku;name;cost;stock\n')
    for i in range(1, 501):
        f.write(f'CBC-TEST-K8776-{i:04d};Proizvod {i};{10 + i % 90}.50;{i % 7}\n')
import shutil
shutil.copy(f'{d}/feed.csv', f'{d}/shop.csv')
for name, mb in (('big.bin', 128), ('cut.bin', 32)):
    with open(f'{d}/{name}', 'wb') as f:
        for _ in range(mb):
            f.write(os.urandom(1 << 20))
with open(f'{d}/huge.bin', 'wb') as f:
    f.truncate((1 << 30) + 1)
open(f'{d}/stall.bin', 'wb').write(b'x' * 4096)
PY
	PORT_A=$(free_port)
	PORT_B=$(free_port)
	"$PY" -W ignore "$WORK/server.py" serve "$PORT_A" "$WORK/keys/host_a" "$WORK/root" "$WORK/server.log" "$WORK/keys" 2>>"$WORK/server.err" &
	PIDS+=($!)
	"$PY" -W ignore "$WORK/server.py" serve "$PORT_B" "$WORK/keys/host_b" "$WORK/root" "$WORK/server.log" "$WORK/keys" 2>>"$WORK/server.err" &
	PIDS+=($!)
	for _ in $(seq 1 50); do [ -f "$WORK/server.log.ready$PORT_A" ] && [ -f "$WORK/server.log.ready$PORT_B" ] && break; sleep 0.2; done
	[ -f "$WORK/server.log.ready$PORT_A" ] && [ -f "$WORK/server.log.ready$PORT_B" ] && SERVER=1
fi

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\Host_Keys;
use ConnectByCode\Source\Http;
use ConnectByCode\Source\Recent;
use ConnectByCode\Source\Sftp;
use ConnectByCode\Source\Sources;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Crypto;

global $wpdb;

$work   = getenv( 'CBC_WORK' );
$reset  = getenv( 'CBC_RESET' );
$server = '1' === getenv( 'CBC_SERVER' );
$port_a = (int) getenv( 'CBC_PORT_A' );
$port_b = (int) getenv( 'CBC_PORT_B' );
$log    = getenv( 'CBC_PHP_LOG' );
$lines  = is_file( $log ) ? count( file( $log ) ) : 0;
$ok     = 0;
$fail   = 0;
$skips  = 0;
$check  = static function ( string $what, $expected, $got ) use ( &$ok, &$fail ): void {
	$pass = (string) $expected === (string) $got;
	$pass ? ++$ok : ++$fail;
	printf( "%s  %s: očekivano %s, dobiveno %s\n", $pass ? 'OK  ' : 'FAIL', $what, $expected, $got );
};
$skip   = static function ( string $what ) use ( &$skips ): void {
	++$skips;
	echo "SKIP  {$what}\n";
};
$has    = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : $text;
$id     = 'test-k8776';
$admin  = (int) ( get_users( array( 'capability' => 'manage_options', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
$last   = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$fresh  = static function (): void {
	wp_cache_flush();
};

// The call limits (cbc_recent): the records as they are, to a file; at the end only this check's go back (tests/recent-guard.php).
require_once CBC_PATH . 'tests/recent-guard.php';
wp_cache_flush();
cbc_test_recent_start( "{$work}/recent.backup" );
$recent_end = array( 0, 'nije vraćeno' );
// SFTP fingerprints (cbc_host_keys) and their warnings: noted, back after (tests/recent-guard.php).
cbc_test_host_keys_start( "{$work}/host-keys.backup" );
$host_keys_end = 'nije vraćeno';
$restore = static function () use ( $work, &$recent_end, &$host_keys_end ): void {
	wp_cache_flush();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$host_keys_end = cbc_test_host_keys_end( "{$work}/host-keys.backup" );
};

$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K8776-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$drafts = array();
$clean = static function () use ( $wpdb, $id, $ours, &$drafts ): void {
	foreach ( $ours() as $product ) {
		wp_delete_post( $product, true );
	}
	if ( Profiles::get( $id ) ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	Rules::delete( $id );
	Alerts::forget( $id );
	Scheduler::forget( $id );
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%k8776%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$drafts[] = substr( $name, strlen( '_transient_cbc_wizard_' ) );
	}
	foreach ( array_unique( $drafts ) as $token ) {
		$draft = get_transient( 'cbc_wizard_' . $token );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		if ( is_array( $draft ) ) {
			Probe::forget( $token, $draft );
		}
	}
};

if ( Profiles::get( $id ) || $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
}

// The server's log: events of one port since a mark.
$events = static function ( int $port, int $from = 0 ) use ( $work ): array {
	$all = is_file( "{$work}/server.log" ) ? file( "{$work}/server.log", FILE_IGNORE_NEW_LINES ) : array();

	return array_values( array_filter( array_map( static fn( $l ) => json_decode( $l, true ), array_slice( $all, $from ) ), static fn( $e ) => (string) $e['port'] === (string) $port ) );
};
$mark  = static fn() => is_file( "{$work}/server.log" ) ? count( file( "{$work}/server.log" ) ) : 0;
$kinds = static fn( array $events ) => implode( ',', array_map( static fn( $e ) => $e['event'] . ( isset( $e['method'] ) ? ':' . $e['method'] . ( $e['ok'] ? '+' : '-' ) : '' ), $events ) ) ?: '-';

// A profile of one SFTP source; values: the variables (user, pass, key, key_pass).
$profile = static function ( string $path, array $auth, string $host_key = '', int $port = 0, int $min = 0, string $host = 'localhost' ) use ( $port_a ): Profile {
	$vars = array(
		'url'      => array( 'secret' => true ),
		'user'     => array(),
		'pass'     => array( 'secret' => true ),
		'key'      => array( 'secret' => true ),
		'key_pass' => array( 'secret' => true ),
	);
	$spec = 'key' === ( $auth['type'] ?? '' ) ? array( 'type' => 'key', 'user' => '{user}', 'key' => '{key}', 'pass' => '{key_pass}' ) : array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' );

	return Profile::from_array(
		array(
			'id'      => 'test-k8776-p',
			'name'    => 'CBC test K8776',
			'vars'    => $vars,
			'sources' => array(
				array( 'id' => 'feed', 'transport' => 'sftp', 'url' => '{url}', 'auth' => $spec, 'host_key' => $host_key, 'timeout' => 5, 'min_interval' => $min, 'format' => 'csv', 'fields' => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ) ),
			),
		),
		array( 'url' => 'sftp://' . $host . ':' . ( $port ?: $port_a ) . $path ) + $auth
	);
};
$get = static function ( Profile $p, array $state = array() ): Fetched {
	return ( new Sftp() )->fetch( $p->sources[0], $p, $state );
};

try {
	echo "== 1. Bez SFTP-a u PHP cURL-u (prenosivost)\n";
	$curl = in_array( 'sftp', (array) ( curl_version()['protocols'] ?? array() ), true );
	echo '      cURL ovog PHP-a ' . ( $curl ? 'ima' : 'nema' ) . " SFTP; plugin ga ne koristi\n";
	$code = (string) file_get_contents( WP_PLUGIN_DIR . '/connect-by-code/includes/Source/class-sftp.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$check( 'SFTP transport bez cURL-a, shella i exec-a', '0', (string) preg_match_all( '/\b(curl_|exec\(|shell_exec|proc_open|system\(|passthru)/', $code ) );
	$check( 'SFTP izvor ide kroz transport Sftp', Sftp::class, get_class( Sources::make( 'sftp' ) ) );
	require_once CBC_PATH . 'vendor/autoload.php';
	$check( 'phpseclib s prefiksom plugina (nema sukoba s tuđom kopijom)', 'da/ne', ( class_exists( 'ConnectByCode\\Vendor\\phpseclib3\\Net\\SFTP' ) ? 'da' : 'ne' ) . '/' . ( class_exists( 'phpseclib3\\Net\\SFTP', false ) ? 'da' : 'ne' ) );

	echo "== 2. SIMULIRANO: otisci, ključevi, adrese (bez mreže)\n";
	$fp = 'SHA256:' . str_repeat( 'Ab1+', 10 ) . 'Ab1';
	$check( 'otisak se upisuje sa ili bez SHA256:, s razmacima i znakom =', "{$fp}/{$fp}/{$fp}/", Sftp::expected( $fp ) . '/' . Sftp::expected( ' ' . substr( $fp, 7 ) . '= ' ) . '/' . Sftp::expected( 'sha256:' . substr( $fp, 7 ) ) . '/' . Sftp::expected( 'MD5:aa:bb' ) );
	$bad = static function ( callable $f ): string {
		try {
			$f();
			return 'prihvaćeno';
		} catch ( \InvalidArgumentException $e ) {
			return 'odbijeno';
		}
	};
	try {
		Profile::from_array( array( 'id' => 'x', 'sources' => array( array( 'id' => 'f', 'transport' => 'sftp', 'url' => 'sftp://a.example/x', 'host_key' => 'nije-otisak', 'fields' => array( 'sku' => 's' ) ) ) ) );
		$check( 'profil s neispravnim otiskom', 'odbijen', 'prihvaćen' );
	} catch ( \InvalidArgumentException $e ) {
		$check( 'profil s neispravnim otiskom', 'odbijen', 'odbijen' );
	}
	$r = ( new Sftp() )->fetch( array( 'url' => 'sftp://10.20.30.40/izvoz/x.csv', 'auth' => array(), 'host_key' => '', 'timeout' => 5 ), Profile::from_array( array( 'id' => 'x', 'sources' => array( array( 'id' => 'f', 'transport' => 'sftp', 'url' => 'sftp://10.20.30.40/x', 'fields' => array( 'sku' => 's' ) ) ) ) ), array() );
	$check( 'adresa u privatnoj mreži (SSRF): odbijeno prije spajanja, ne troši poziv', 'failed/ne/da', $r->status . '/' . ( $r->called ? 'da' : 'ne' ) . '/' . $has( $r->error, 'privatnoj mreži' ) );
	$r = ( new Sftp() )->fetch( array( 'url' => 'sftp://localhost/', 'auth' => array(), 'host_key' => '', 'timeout' => 5 ), Profile::from_array( array( 'id' => 'x', 'sources' => array( array( 'id' => 'f', 'transport' => 'sftp', 'url' => 'sftp://localhost/', 'fields' => array( 'sku' => 's' ) ) ) ) ), array() );
	$check( 'adresa bez putanje do datoteke', 'failed/ne', $r->status . '/' . ( $r->called ? 'da' : 'ne' ) );

	if ( ! $server ) {
		$skip( 'INTEGRACIJA (lokalni SFTP poslužitelj): treba Python s asyncssh i bcrypt (CBC_SFTP_PYTHON)' );
	} else {
		$keys  = json_decode( (string) file_get_contents( "{$work}/keys/keys.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$ed    = (string) file_get_contents( "{$work}/keys/client_ed25519" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$rsa   = (string) file_get_contents( "{$work}/keys/client_rsa.pem" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$other = (string) file_get_contents( "{$work}/keys/other_ed25519" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$pw    = array( 'user' => 'cbc-k8776', 'pass' => 'Sftp-K8776-tajna' );
		$md5   = static fn( string $f ) => md5_file( "{$work}/root/out/{$f}" );

		$check( 'čitanje ključeva: ed25519 sa zaporkom, RSA PEM, kriva zaporka, smeće', 'prihvaćeno/prihvaćeno/odbijeno/odbijeno', $bad( static fn() => Sftp::key( $ed, 'Kljuc-K8776-zaporka' ) ) . '/' . $bad( static fn() => Sftp::key( $rsa, '' ) ) . '/' . $bad( static fn() => Sftp::key( $ed, 'kriva' ) ) . '/' . $bad( static fn() => Sftp::key( 'nije ključ', '' ) ) );

		echo "== 3. INTEGRACIJA: identitet poslužitelja i prijava (lokalni SFTP poslužitelj)\n";
		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', $pw ) );
		$check( 'nepoznat ključ: ponuđen otisak poslužitelja, pristupni podaci nisu poslani, poziv nije potrošen', "failed/ne/{$keys['host_a']}/connect", $r->status . '/' . ( $r->called ? 'da' : 'ne' ) . '/' . $r->host_key . '/' . $kinds( $events( $port_a, $m ) ) );
		$check( 'poruka nepoznatog ključa navodi otisak', 'da', $has( $r->error, "otiskom {$keys['host_a']}" ) );

		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', $pw, $keys['host_a'] ) );
		$check( 'potvrđen ključ + lozinka: datoteka preuzeta u cijelosti, vrijeme datoteke', 'ok/' . $md5( 'feed.csv' ) . '/' . filemtime( "{$work}/root/out/feed.csv" ), $r->status . $r->error . '/' . ( $r->ok() ? md5_file( $r->file ) : '-' ) . '/' . $r->modified );
		$check( 'na poslužitelju: spajanje, prijava lozinkom, jedno čitanje od početka', 'connect,auth:password+,read@0', implode( ',', array_map( static fn( $e ) => $e['event'] . ( isset( $e['method'] ) ? ':' . $e['method'] . ( $e['ok'] ? '+' : '-' ) : '' ) . ( 'read' === $e['event'] ? '@' . $e['offset'] : '' ), $events( $port_a, $m ) ) ) );
		$r->cleanup();

		$r = $get( $profile( '/out/feed.csv', array( 'user' => 'cbc-k8776', 'pass' => 'kriva-lozinka' ), $keys['host_a'] ) );
		$check( 'kriva lozinka: jasna greška, poziv potrošen', 'failed/da/da', $r->status . '/' . ( $r->called ? 'da' : 'ne' ) . '/' . $has( $r->error, 'Prijava nije uspjela' ) );

		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', array( 'type' => 'key', 'user' => 'cbc-k8776', 'key' => $ed, 'key_pass' => 'Kljuc-K8776-zaporka' ), $keys['host_a'] ) );
		$check( 'privatni ključ (ed25519, OpenSSH, sa zaporkom)', 'ok/auth:publickey+', $r->status . $r->error . '/' . ( in_array( 'auth:publickey+', explode( ',', $kinds( $events( $port_a, $m ) ) ), true ) ? 'auth:publickey+' : $kinds( $events( $port_a, $m ) ) ) );
		$r->cleanup();
		$r = $get( $profile( '/out/feed.csv', array( 'type' => 'key', 'user' => 'cbc-k8776', 'key' => $rsa, 'key_pass' => '' ), $keys['host_a'] ) );
		$check( 'privatni ključ (RSA, PEM, bez zaporke)', 'ok', $r->status . $r->error );
		$r->cleanup();
		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', array( 'type' => 'key', 'user' => 'cbc-k8776', 'key' => $ed, 'key_pass' => 'kriva' ), $keys['host_a'] ) );
		$check( 'kriva zaporka ključa: odbijeno prije spajanja, poziv nije potrošen', 'failed/ne/-', $r->status . '/' . ( $r->called ? 'da' : 'ne' ) . '/' . $kinds( $events( $port_a, $m ) ) );
		$r = $get( $profile( '/out/feed.csv', array( 'type' => 'key', 'user' => 'cbc-k8776', 'key' => $other, 'key_pass' => '' ), $keys['host_a'] ) );
		$check( 'ključ koji poslužitelj ne poznaje: prijava odbijena', 'failed/da', $r->status . '/' . $has( $r->error, 'Prijava nije uspjela' ) );

		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', $pw, $keys['host_a'], $port_b ) );
		$check( 'promijenjen ključ poslužitelja: veza prekinuta prije prijave, otisak se ne nudi na prihvat', "failed/ne/connect/da/-", $r->status . '/' . ( $r->called ? 'da' : 'ne' ) . '/' . $kinds( $events( $port_b, $m ) ) . '/' . $has( $r->error, "očekivan je otisak {$keys['host_a']}, a poslužitelj se predstavlja otiskom {$keys['host_b']}" ) . '/' . ( '' === $r->host_key ? '-' : $r->host_key ) );

		echo "== 4. INTEGRACIJA: preuzimanje (streaming, prekid i nastavak, ograničenja)\n";
		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', $pw, $keys['host_a'] ), array( 'modified' => (string) filemtime( "{$work}/root/out/feed.csv" ) ) );
		$check( 'datoteka nije novija od zadnjeg dohvata: not_modified, bez čitanja', 'not_modified/connect,auth:password+', $r->status . '/' . $kinds( $events( $port_a, $m ) ) );

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$before = memory_get_usage();
		$t      = microtime( true );
		$r      = $get( $profile( '/out/big.bin', $pw, $keys['host_a'] ) );
		$peak   = ( memory_get_peak_usage() - $before ) >> 20;
		$check( 'velika datoteka (128 MB) u cijelosti', 'ok/' . $md5( 'big.bin' ), $r->status . $r->error . '/' . ( $r->ok() ? md5_file( $r->file ) : '-' ) );
		$check( 'streaming: dodatna memorija ispod 16 MB', 'da', $peak < 16 ? 'da' : "{$peak} MB" );
		printf( "      128 MB za %.1f s\n", microtime( true ) - $t );
		$r->cleanup();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$into = wp_tempnam( 'cbc-feed' );
		file_put_contents( "{$work}/root/.cut", 'cut.bin 8388608' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$p = $profile( '/out/cut.bin', $pw, $keys['host_a'] );
		$r = $get( $p, array( 'into' => $into ) );
		clearstatcache();
		$have = is_file( $into ) ? (int) filesize( $into ) : 0;
		$check( 'prekinut prijenos: greška za ponovni pokušaj, preuzeti dio i zapis o datoteci ostaju', 'failed/da/da/da', $r->status . '/' . ( $r->retry ? 'da' : 'ne' ) . '/' . ( $have >= 8388608 ? 'da' : $have ) . '/' . ( is_file( $into . '.part' ) ? 'da' : 'ne' ) );
		$m = $mark();
		$r = $get( $p, array( 'into' => $into ) );
		$reads = array_values( array_filter( $events( $port_a, $m ), static fn( $e ) => 'read' === $e['event'] ) );
		$check( 'nastavak iste verzije: čita od zadnjeg bajta, cijela datoteka ispravna', "ok/{$have}/" . $md5( 'cut.bin' ), $r->status . $r->error . '/' . ( $reads[0]['offset'] ?? '-' ) . '/' . ( $r->ok() ? md5_file( $r->file ) : '-' ) );
		$r->cleanup();

		$into = wp_tempnam( 'cbc-feed' );
		file_put_contents( "{$work}/root/.cut", 'cut.bin 4194304' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$r = $get( $p, array( 'into' => $into ) );
		$fh = fopen( "{$work}/root/out/cut.bin", 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $fh, str_repeat( 'n', 1000 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		touch( "{$work}/root/out/cut.bin", time() + 5 );
		$m = $mark();
		$r = $get( $p, array( 'into' => $into ) );
		$reads = array_values( array_filter( $events( $port_a, $m ), static fn( $e ) => 'read' === $e['event'] ) );
		$check( 'datoteka promijenjena prije nastavka: dvije verzije se ne spajaju, nova cijela od početka', 'ok/0/' . $md5( 'cut.bin' ), $r->status . $r->error . '/' . ( $reads[0]['offset'] ?? '-' ) . '/' . ( $r->ok() ? md5_file( $r->file ) : '-' ) );
		$r->cleanup();

		$m = $mark();
		$r = $get( $profile( '/out/huge.bin', $pw, $keys['host_a'] ) );
		$check( 'datoteka iznad 1 GB: odbijena prije preuzimanja', 'failed/da/-', $r->status . '/' . $has( $r->error, 'sigurnosnog ograničenja' ) . '/' . ( implode( ',', array_column( array_filter( $events( $port_a, $m ), static fn( $e ) => 'read' === $e['event'] ), 'file' ) ) ?: '-' ) );

		$t = microtime( true );
		$r = $get( $profile( '/out/stall.bin', $pw, $keys['host_a'] ) );
		$check( 'poslužitelj prestane slati: greška nakon vremena izvora (5 s), ponovni pokušaj', 'failed/da/da', $r->status . '/' . ( $r->retry ? 'da' : 'ne' ) . '/' . ( microtime( true ) - $t < 30 ? 'da' : round( microtime( true ) - $t ) . ' s' ) );
		$r = $get( $profile( '/out/nema.csv', $pw, $keys['host_a'] ) );
		$check( 'datoteka ne postoji', 'failed/da', $r->status . '/' . $has( $r->error, 'ne postoji' ) );

		echo "== 5. INTEGRACIJA: ograničenje poziva (Sources::fetch, cbc_recent vraćen na kraju)\n";
		$p = $profile( '/out/feed.csv', array( 'user' => 'cbc-k8776', 'pass' => 'Sftp-K8776-tajna' ), '', 0, 600 );
		$m = $mark();
		$a = Sources::fetch( $p->sources[0], $p, array() );
		$q = $profile( '/out/feed.csv', array( 'user' => 'cbc-k8776', 'pass' => 'Sftp-K8776-tajna' ), $keys['host_a'], 0, 600 );
		$b = Sources::fetch( $q->sources[0], $q, array() );
		$c = Sources::fetch( $q->sources[0], $q, array() );
		$check( 'nepoznat ključ ne troši poziv; potvrđen odmah dohvaća; drugi poziv čeka min_interval bez spajanja', 'failed/ok/wait/2', $a->status . '/' . $b->status . '/' . $c->status . '/' . count( array_filter( $events( $port_a, $m ), static fn( $e ) => 'connect' === $e['event'] ) ) );
		$b->cleanup();

		echo "== 6. INTEGRACIJA: univerzalni sustav izvora (Fetcher, čarobnjak, potvrda ključa)\n";
		Profiles::save(
			array(
				'id'      => $id,
				'name'    => 'CBC test K8776',
				'vars'    => array( 'url' => array( 'secret' => true ), 'user' => array(), 'pass' => array( 'secret' => true ) ),
				'sources' => array( array( 'id' => 'feed', 'transport' => 'sftp', 'url' => '{url}', 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'host_key' => $keys['host_a'], 'format' => 'csv', 'fields' => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ) ) ),
			),
			array( 'url' => "sftp://localhost:{$port_a}/out/shop.csv" ) + $pw
		);
		$res = ( new Fetcher() )->run( Profiles::get( $id ) )[0];
		$check( 'Fetcher: SFTP izvor u staging kao i svaki drugi', 'ok/500', $res['status'] . '/' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		require_once CBC_PATH . 'tests/admin-harness.php';
		wp_set_current_user( $admin );
		$posted = array(
			'name'      => 'CBC test K8776 nacrt',
			'transport' => 'sftp',
			'url'       => "sftp://localhost:{$port_a}/out/feed.csv",
			'format'    => 'csv',
			'user'      => 'cbc-k8776',
			'key'       => base64_encode( $ed ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'key_pass'  => 'kriva',
		);
		$r = cbc_test_call( array( \ConnectByCode\Admin\Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => $posted ), $admin, true );
		$check( 'čarobnjak (vlastiti dobavljač): krivu zaporku ključa odbija s razlogom', '400/da', $r['status'] . '/' . $has( (string) ( $r['json']['data']['message'] ?? '' ), 'Privatni ključ nije moguće pročitati' ) );
		$posted['key_pass'] = 'Kljuc-K8776-zaporka';
		$r     = cbc_test_call( array( \ConnectByCode\Admin\Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => $posted ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		$drafts[] = $token;
		$check( 'čarobnjak (vlastiti dobavljač): ispravan ključ prihvaćen, nacrt stvoren', '200', $r['status'] . ( '' === $token ? ' ' . (string) ( $r['json']['data']['message'] ?? '' ) : '' ) );
		if ( '' === $token ) {
			throw new \RuntimeException( 'nacrt nije stvoren' );
		}
		$m     = $mark();
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'prvi test: ključ poslužitelja čeka potvrdu, pristupni podaci nisu poslani', "failed/{$keys['host_a']}/connect", ( $draft['probe']['status'] ?? '-' ) . '/' . ( $draft['host_keys']['feed'] ?? '-' ) . '/' . $kinds( $events( $port_a, $m ) ) );
		$check( 'ključ i zaporka spremljeni šifrirano (ne u nacrtu kao tekst)', 'key/ne', ( $draft['profile']['sources'][0]['auth']['type'] ?? '-' ) . '/' . ( str_contains( (string) wp_json_encode( $draft ), 'OPENSSH' ) || str_contains( (string) wp_json_encode( $draft ), 'Kljuc-K8776' ) ? 'da' : 'ne' ) );
		$html = Source_Edit::list_html( $draft );
		$check( 'popis izvora nudi „Potvrdi ključ” s otiskom', 'da', str_contains( $html, 'data-source-action="trust"' ) && str_contains( $html, esc_attr( $keys['host_a'] ) ) ? 'da' : 'ne' );
		$m = $mark();
		$r = cbc_test_call( array( Source_Edit::class, 'trust' ), array( 'token' => $token, 'id' => 'feed' ), $admin, true );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'potvrda ključa: otisak vrijedi za poslužitelj i port, prijava ključem, svih 500 zapisa', "200/done/{$keys['host_a']}/500/da", $r['status'] . '/' . ( $draft['probe']['status'] ?? '-' ) . '/' . ( Host_Keys::confirmed()[ "localhost:{$port_a}" ] ?? '-' ) . '/' . ( $draft['probe']['sources']['feed']['records'] ?? '-' ) . '/' . ( in_array( 'auth:publickey+', explode( ',', $kinds( $events( $port_a, $m ) ) ), true ) ? 'da' : 'ne' ) );
		$r = cbc_test_call( array( Source_Edit::class, 'trust' ), array( 'token' => $token, 'id' => 'feed' ), $admin, true );
		$check( 'bez ponuđenog ključa nema potvrde', '400', $r['status'] );
		$m = $mark();
		$r = $get( $profile( '/out/feed.csv', $pw ) );
		$check( 'drugi izvor istog poslužitelja bez vlastitog otiska: potvrđeni otisak vrijedi, prijava bez nove potvrde', 'ok/connect,auth:password+', $r->status . $r->error . '/' . implode( ',', array_slice( explode( ',', $kinds( $events( $port_a, $m ) ) ), 0, 2 ) ) );
		$r->cleanup();
		$r = $get( $profile( '/out/feed.csv', $pw, '', $port_b ) );
		$check( 'drugi port istog poslužitelja: otisak se ne dijeli, ključ se nudi na potvrdu', "failed/{$keys['host_b']}", $r->status . '/' . $r->host_key );

		// Source form: another server never keeps the last one's fingerprint; a typed one must be valid.
		$data = $draft['profile'];
		$vals = array_map( array( Crypto::class, 'decrypt' ), $draft['values'] );
		[ $same ]  = Source_Edit::build( $data, $vals, 'feed', array( 'transport' => 'sftp', 'url' => '', 'format' => 'csv', 'user' => 'cbc-k8776' ) );
		[ $moved, $mvals ] = Source_Edit::build( $data, $vals, 'feed', array( 'transport' => 'sftp', 'url' => "sftp://127.0.0.1:{$port_a}/out/feed.csv", 'format' => 'csv', 'user' => 'cbc-k8776' ) );
		$check( 'uređivanje izvora: isti poslužitelj zadržava otisak, drugi ga nema; ključ ostaje', "{$keys['host_a']}/-/key", ( Source_Edit::form( $same, $vals, 'feed' )['host_key'] ?: '-' ) . '/' . ( Source_Edit::form( $moved, $mvals, 'feed' )['host_key'] ?: '-' ) . '/' . ( $same['sources'][0]['auth']['type'] ?? '-' ) );
		$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'token' => $token, 'id' => 'feed', 'values' => array( 'transport' => 'sftp', 'url' => '', 'format' => 'csv', 'user' => 'cbc-k8776', 'host_key' => 'SHA256:prekratko' ) ), $admin, true );
		$check( 'upisan neispravan otisak: odbijen s razlogom', '400/da', $r['status'] . '/' . $has( (string) ( $r['json']['data']['message'] ?? '' ), 'Otisak ključa poslužitelja nije ispravan' ) );
		[ $pass ] = Source_Edit::build( $data, $vals, 'feed', array( 'transport' => 'sftp', 'url' => '', 'format' => 'csv', 'user' => 'cbc-k8776', 'pass' => 'nova' ) );
		$check( 'upisana lozinka mijenja prijavu ključem u prijavu lozinkom', 'basic', $pass['sources'][0]['auth']['type'] ?? '-' );
	}
} finally {
	$clean();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_log WHERE id > %d AND supplier = '' AND event = 'settings' AND context LIKE %s", $last, '%host_key%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$restore();
	echo "      uklonjeno: dobavljač {$id}, nacrti, zapisi loga ove provjere; vraćeni samo zapisi ograničenja poziva ove provjere\n";
}

$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
$check( 'cbc_host_keys i upozorenja host_key vraćeni kako su bili (iz baze)', 'ok', $host_keys_end );
$check( 'PHP log bez novih zapisa', (string) $lines, (string) ( is_file( $log ) ? count( file( $log ) ) : 0 ) );

file_put_contents( "{$work}/result", "{$ok} {$fail} {$skips}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

cd "$WP_ROOT" || exit 2
CBC_RESET=$RESET CBC_WORK="$WORK" CBC_SERVER=$SERVER CBC_PORT_A="${PORT_A:-0}" CBC_PORT_B="${PORT_B:-0}" CBC_PHP_LOG="$(cd "$WP_ROOT/../.." && pwd)/logs/php/error.log" wp eval-file "$WORK/check.php"
read -r OK FAIL SKIPS < "$WORK/result" 2>/dev/null || { echo "FAIL  provjera se nije izvršila do kraja"; exit 1; }

if [ "$FAIL" -eq 0 ] && [ "$SKIPS" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO ili NEPOTPUNO: $OK OK, $FAIL FAIL, $SKIPS preskočeno ($(( $(date +%s) - STARTED )) s)"
exit 1
