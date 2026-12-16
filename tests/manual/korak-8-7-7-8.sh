#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.8 (pregled i odabir datoteka na FTP, FTPS i SFTP poslužitelju): korisnik
# upiše poslužitelj i pristupne podatke (bez putanje), „Poveži se” prikazuje mape i datoteke samo za
# čitanje (Browse, cbc_source_browse), odabrane datoteke postaju izvori (jedan po datoteci) sa
# zajedničkim pristupnim podacima, a ručno upisana putanja radi i bez pregleda.
#
# Vrste provjera (u ispisu odvojene):
#   - SIMULACIJA: bez mreže; čišćenje putanja, adresa odabrane datoteke, naziv izvora, čitanje MLSD i
#     LIST redaka (Unix i Windows), što se smije odabrati, i JavaScript pregledača u jsdomu (stvarni
#     HTML iz PHP-a, lažni AJAX; jsdom iz ~/.cache/cbc-jsdom kao u js.sh, bez njega taj dio se preskače);
#   - INTEGRACIJA: stvarni protokoli prema izoliranim lokalnim poslužiteljima na localhost (Python:
#     pyftpdlib za FTP, FTP bez MLSD-a i FTPS s testnim CA-om (pyOpenSSL), asyncssh za SFTP;
#     CBC_SFTP_PYTHON, inače python3). Poslužitelji bilježe svako spajanje i naredbu, pa se broje
#     veze, popisi i preuzimanja. Bez paketa se taj dio preskače (rezultat je tada nepotpun).
#
# U trgovinu piše samo vlastite podatke: dobavljači test-k8778-*, SKU CBC-TEST-K8778-*, samo staging
# proba (bez uvoza u WooCommerce), nacrti čarobnjaka ove provjere. Ograničenja poziva (cbc_recent):
# na kraju (i kad provjera padne) vraćaju se samo zapisi ove provjere, potvrđeno čitanjem iz baze;
# zapisi stvarnih izvora se ne pišu. Predmemorija pregleda koju provjera stvori briše se na kraju.
# Globalne postavke, uloge, pravi dobavljači i korisničke datoteke se ne diraju; stvarni dobavljači
# se ne pozivaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-8.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-8.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK i ništa nije preskočeno.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
JSDOM_DIR="${XDG_CACHE_HOME:-$HOME/.cache}/cbc-jsdom"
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

WORK="$(mktemp -d -t cbc-korak8778)"
STARTED=$(date +%s)
PIDS=()
cleanup() {
	for pid in "${PIDS[@]:-}"; do [ -n "$pid" ] && kill "$pid" 2>/dev/null; done
	chmod -R u+rwx "$WORK" 2>/dev/null
	rm -rf "$WORK"
}
trap cleanup EXIT

PY="${CBC_SFTP_PYTHON:-python3}"
SERVER=0
FTPS=0

# ---------------------------------------------------------------- isolated servers
cat > "$WORK/servers.py" <<'PY'
"""Test tooling only (not a plugin dependency). Isolated FTP, FTP without MLSD, FTPS and SFTP servers over one folder tree, for browsing tests.

Every connection and command is logged to log.txt (one line each), so the test counts connections,
listings and downloads. Writes, deletes and renames are refused by the servers' permissions too.
"""
import asyncio, os, sys, threading, zipfile

work = sys.argv[1]
root = os.path.join(work, 'root')
log = open(os.path.join(work, 'log.txt'), 'a', buffering=1)
note = lambda *a: log.write(' '.join(str(x) for x in a) + '\n')


def tree():
    def put(rel, data):
        p = os.path.join(root, rel)
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(p, 'w' if isinstance(data, str) else 'wb') as f:
            f.write(data)

    rows = lambda pre: ''.join(f'CBC-TEST-K8778-{i:04d};Proizvod {i};{10 + i}.50;{i % 5}\n' for i in range(1, 31))
    put('feeds/catalog.xml', '<?xml version="1.0"?><items>' + ''.join(f'<item><sku>CBC-TEST-K8778-{i:04d}</sku><name>Proizvod {i}</name><cost>{10 + i}.50</cost><stock>{i % 5}</stock></item>' for i in range(1, 31)) + '</items>')
    put('feeds/prices.csv', 'sku;cost;stock\n' + ''.join(f'CBC-TEST-K8778-{i:04d};{20 + i}.00;{i % 3}\n' for i in range(1, 31)))
    put('feeds/stock.json', '{"items":[' + ','.join(f'{{"sku":"CBC-TEST-K8778-{i:04d}","qty":{i % 4}}}' for i in range(1, 31)) + ']}')
    put('feeds/sub/texts.txt', 'sku\tname\n' + ''.join(f'CBC-TEST-K8778-{i:04d}\tTekst {i}\n' for i in range(1, 31)))
    with zipfile.ZipFile(os.path.join(root, 'feeds/product-en.txt.zip'), 'w', zipfile.ZIP_DEFLATED) as z:
        z.writestr('product-en.txt', 'sku\tname\n' + ''.join(f'CBC-TEST-K8778-{i:04d}\tProduct {i}\n' for i in range(1, 31)))
    put('feeds/manual.pdf', b'%PDF-1.4 not a feed')
    put('feeds/export.dat', 'sku;cost\nCBC-TEST-K8778-0001;1.00\n')
    put('feeds/ž čudno ime.csv', 'sku;cost\nCBC-TEST-K8778-0001;1.00\n')
    os.makedirs(os.path.join(root, 'empty'), exist_ok=True)
    for i in range(3000):
        put(f'big/file-{i:04d}.csv', 'sku;cost\n')
    put('locked/hidden.csv', 'sku;cost\nCBC-TEST-K8778-0001;1.00\n')
    if not os.path.lexists(os.path.join(root, 'feeds/latest.xml')):
        os.symlink('catalog.xml', os.path.join(root, 'feeds/latest.xml'))


tree()
port = {k: int(v) for k, v in (a.split('=') for a in sys.argv[2:])}

# ---------------------------------------------------------------- FTP, FTP without MLSD, FTPS
from pyftpdlib.authorizers import DummyAuthorizer
from pyftpdlib.handlers import FTPHandler
try:
    from pyftpdlib.handlers import TLS_FTPHandler
except ImportError:
    TLS_FTPHandler = None
from pyftpdlib.servers import FTPServer
from pyftpdlib.ioloop import IOLoop
import logging
logging.disable(logging.CRITICAL)


def authorizer():
    a = DummyAuthorizer()
    a.add_user('cbc', 'Ftp-K8778-tajna', root, perm='elr')
    a.add_user('cbc2', 'Ftp-K8778-druga', root, perm='elr')
    return a


def handler(base, name):
    class H(base):
        def on_connect(self):
            note(name, 'connect')

        def on_login(self, user):
            note(name, 'login', user)

        def on_login_failed(self, user, pw):
            note(name, 'login-failed', user)

        def pre_process_command(self, line, cmd, arg):
            if cmd in ('MLSD', 'LIST', 'NLST', 'RETR', 'STOR', 'DELE', 'RNFR', 'MKD', 'RMD', 'SITE'):
                note(name, cmd, arg)
            return super().pre_process_command(line, cmd, arg)
    H.authorizer = authorizer()
    H.passive_ports = range(port['pasv'], port['pasv'] + 50)
    return H


def ftp(h, p):
    s = FTPServer(('127.0.0.1', p), h, ioloop=IOLoop())
    threading.Thread(target=s.serve_forever, daemon=True).start()


plain = handler(FTPHandler, 'ftp')
ftp(plain, port['ftp'])

old = handler(FTPHandler, 'ftpold')
old.proto_cmds = {k: v for k, v in FTPHandler.proto_cmds.items() if k not in ('MLSD', 'MLST')}
ftp(old, port['ftpold'])

if TLS_FTPHandler and os.path.exists(os.path.join(work, 'server.pem')):
    tls = handler(TLS_FTPHandler, 'ftps')
    tls.certfile = os.path.join(work, 'server.pem')
    tls.tls_control_required = True
    tls.tls_data_required = True
    ftp(tls, port['ftps'])

# ---------------------------------------------------------------- SFTP
import asyncssh


class Server(asyncssh.SSHServer):
    def connection_made(self, conn):
        note('sftp', 'connect')

    def begin_auth(self, user):
        return True

    def password_auth_supported(self):
        return True

    def validate_password(self, user, pw):
        ok = (user, pw) in (('cbc', 'Ftp-K8778-tajna'), ('cbc2', 'Ftp-K8778-druga'))
        note('sftp', 'login' if ok else 'login-failed', user)
        return ok


class Files(asyncssh.SFTPServer):
    def __init__(self, chan):
        super().__init__(chan, chroot=root.encode())

    async def scandir(self, path):
        note('sftp', 'LIST', os.fsdecode(path))
        async for name in super().scandir(path):
            yield name

    def open(self, path, flags, attrs):
        write = flags & (asyncssh.FXF_WRITE | asyncssh.FXF_APPEND | asyncssh.FXF_CREAT | asyncssh.FXF_TRUNC)
        note('sftp', 'WRITE' if write else 'RETR', os.fsdecode(path))
        if write:
            raise asyncssh.SFTPPermissionDenied('read-only')
        return super().open(path, flags, attrs)

    def remove(self, path):
        raise asyncssh.SFTPPermissionDenied('read-only')

    def rename(self, a, b):
        raise asyncssh.SFTPPermissionDenied('read-only')

    def mkdir(self, path, attrs):
        raise asyncssh.SFTPPermissionDenied('read-only')


async def sftp():
    key = os.path.join(work, 'host_a')
    await asyncssh.create_server(Server, '127.0.0.1', port['sftp'], server_host_keys=[key], sftp_factory=Files, allow_scp=False)
    with open(os.path.join(work, 'ready'), 'w') as f:
        f.write('ftps' if TLS_FTPHandler and os.path.exists(os.path.join(work, 'server.pem')) else 'noftps')
    await asyncio.Future()

asyncio.run(sftp())
PY

cat > "$WORK/keys.py" <<'PY'
"""Two SFTP host keys (the server uses a; b stands for a changed server key) and their fingerprints."""
import os, sys
import asyncssh

for n in 'ab':
    key = asyncssh.generate_private_key('ssh-ed25519')
    key.write_private_key(os.path.join(sys.argv[1], 'host_' + n))
    with open(os.path.join(sys.argv[1], 'host_' + n + '.fp'), 'w') as f:
        f.write(key.get_fingerprint('sha256'))
PY

free_port() { "$PY" -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }

if "$PY" -c 'import asyncssh, pyftpdlib' 2>/dev/null; then
	"$PY" -I -W ignore "$WORK/keys.py" "$WORK" 2>>"$WORK/server.err"
	# FTPS: a test CA and a server certificate for localhost signed by it (the plugin trusts it only in this check).
	if command -v openssl >/dev/null 2>&1 && "$PY" -c 'import OpenSSL' 2>/dev/null; then
		(
			cd "$WORK" &&
			openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=CBC K8778 Test CA" -keyout ca.key -out ca.pem &&
			openssl req -newkey rsa:2048 -nodes -subj "/CN=localhost" -keyout srv.key -out srv.csr &&
			printf "subjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\n" > ext.cnf &&
			openssl x509 -req -in srv.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 1 -extfile ext.cnf -out srv.crt &&
			cat srv.crt srv.key > server.pem
		) >/dev/null 2>&1
	fi
	FTP_PORT=$(free_port); FTPOLD_PORT=$(free_port); FTPS_PORT=$(free_port); SFTP_PORT=$(free_port); PASV_PORT=$(( 40000 + RANDOM % 20000 ))
	"$PY" -I -W ignore "$WORK/servers.py" "$WORK" ftp=$FTP_PORT ftpold=$FTPOLD_PORT ftps=$FTPS_PORT sftp=$SFTP_PORT pasv=$PASV_PORT 2>>"$WORK/server.err" &
	PIDS+=($!)
	disown "$!" 2>/dev/null
	for _ in $(seq 1 100); do [ -f "$WORK/ready" ] && break; sleep 0.2; done
	if [ -f "$WORK/ready" ]; then
		SERVER=1
		[ "$(cat "$WORK/ready")" = "ftps" ] && FTPS=1
		# A folder that may not be listed, while a file in it whose name is known may still be downloaded.
		chmod 0311 "$WORK/root/locked"
	fi
fi


cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Browse;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Source\Http;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Crypto;

global $wpdb;

$work   = getenv( 'CBC_WORK' );
$server = '1' === getenv( 'CBC_SERVER' );
$ftps   = '1' === getenv( 'CBC_FTPS' );
[ $ftp, $ftpold, $ftps_port, $sftp ] = array_map( 'intval', explode( ',', (string) getenv( 'CBC_PORTS' ) ) );
$log    = (string) getenv( 'CBC_PHP_LOG' );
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
$has    = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : ( '' !== $text ? $text : '-' );
$admin  = (int) ( get_users( array( 'capability' => 'manage_options', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
$temps  = static fn() => count( (array) glob( get_temp_dir() . 'cbc-feed*' ) );
$fp_a   = trim( (string) @file_get_contents( "{$work}/host_a.fp" ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
$fp_b   = trim( (string) @file_get_contents( "{$work}/host_b.fp" ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
$pass   = 'Ftp-K8778-tajna';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once CBC_PATH . 'tests/admin-harness.php';

// The server's log: one line per connection and command ("sftp connect", "ftp MLSD /feeds").
$seen  = static fn( string $prefix ) => count( array_filter( is_file( "{$work}/log.txt" ) ? file( "{$work}/log.txt", FILE_IGNORE_NEW_LINES ) : array(), static fn( $l ) => str_starts_with( $l, $prefix ) ) );
$names = static fn( array $r ) => implode( ',', array_column( (array) ( $r['json']['data']['entries'] ?? array() ), 'name' ) );
$err   = static fn( array $r ) => (string) ( $r['json']['data']['message'] ?? '' );
$entry = static function ( array $r, string $name ): array {
	foreach ( (array) ( $r['json']['data']['entries'] ?? array() ) as $e ) {
		if ( $e['name'] === $name ) {
			return $e;
		}
	}
	return array();
};
$flags = static fn( array $e ) => $e ? ( $e['type'] . '/' . ( $e['pick'] ? 'bira' : 'ne' ) . '/' . ( $e['data'] ? 'podaci' : '-' ) ) : 'nema';
$wait  = static fn() => sleep( 3 ); // longer than Browse's pause between two connections to one server and user

// The call limits (cbc_recent): the records as they are, to a file; at the end only this check's go back (tests/recent-guard.php).
require_once CBC_PATH . 'tests/recent-guard.php';
wp_cache_flush();
$recent = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_recent' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
cbc_test_recent_start( "{$work}/recent.backup" );
$recent_end = array( 0, 'nije vraćeno' );
// SFTP fingerprints (cbc_host_keys) and their warnings: noted, back after (tests/recent-guard.php).
cbc_test_host_keys_start( "{$work}/host-keys.backup" );
$host_keys_end = 'nije vraćeno';

// Browsing caches and pauses there were before: only the ones this check makes are removed.
$browse_options = static fn() => $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_browse\\_%' OR option_name LIKE '\\_transient\\_timeout\\_cbc\\_browse\\_%' OR option_name LIKE 'cbc\\_browse\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$browse_before  = $browse_options();
$kept_file      = static fn( string $key ) => Certs::dir() . "/feed-{$key}.bin";
$keys           = array();

$clean = static function () use ( $wpdb, &$keys, $kept_file, $browse_options, $browse_before, $admin ): void {
	$drafts = array();
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8778%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$drafts[] = substr( $name, strlen( '_transient_cbc_wizard_' ) );
	}
	foreach ( array_unique( array_filter( $drafts ) ) as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$draft = get_transient( 'cbc_wizard_' . $token );
		if ( is_array( $draft ) ) {
			try {
				$p = Probe::profile( $draft );
				foreach ( $p->sources as $s ) {
					$keys[] = Recent::key( $s, $p );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
			Probe::forget( $token, $draft );
		}
	}
	foreach ( array_keys( Profiles::all() ) as $id ) {
		if ( str_starts_with( (string) $id, 'test-k8778' ) ) {
			$p = Profiles::get( (string) $id );
			foreach ( $p ? $p->sources : array() as $s ) {
				$keys[] = Recent::key( $s, $p );
			}
			delete_transient( 'cbc_sample_' . $admin . '_' . $id );
			Profiles::delete( (string) $id );
		}
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE %s", 'test-k8778%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	array_map( static fn( $key ) => wp_delete_file( $kept_file( $key ) ), array_unique( $keys ) );
	foreach ( array_diff( $browse_options(), $browse_before ) as $name ) {
		delete_option( $name );
	}
	wp_cache_flush();
};
$restore = static function () use ( $work, &$recent_end, &$host_keys_end ): void {
	wp_cache_flush();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$host_keys_end = cbc_test_host_keys_end( "{$work}/host-keys.backup" );
};

if ( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( (string) $id, 'test-k8778' ) ) ) {
	if ( '1' !== getenv( 'CBC_RESET' ) ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
}

$browse = static fn( array $post ) => cbc_test_call( array( Source_Edit::class, 'browse' ), $post, $admin, true );
$ftp_v  = static fn( int $port, string $user = 'cbc', string $pw = 'Ftp-K8778-tajna', string $scheme = 'ftp' ) => array( 'transport' => 'ftp', 'url' => "{$scheme}://localhost:{$port}", 'user' => $user, 'pass' => $pw );
$sftp_v = static fn( string $fp = '', string $user = 'cbc', string $pw = 'Ftp-K8778-tajna' ) => array( 'transport' => 'sftp', 'url' => "sftp://localhost:{$sftp}", 'user' => $user, 'pass' => $pw, 'host_key' => $fp );
$secret = static fn( array $r ) => str_contains( (string) $r['body'], 'Ftp-K8778' ) || str_contains( (string) $r['body'], 'localhost' ) ? 'ima' : 'nema';

try {
	echo "== 1. SIMULACIJA: putanje, adrese, nazivi, retci popisa, što se smije odabrati (bez mreže)\n";
	$check( 'putanja bez . i .. i dvostrukih kosih crta', '/a/b/c', Browse::path( '/a/./b//c/' ) );
	$check( 'putanja ne izlazi iznad korijena', '/', Browse::path( '/a/../../..' ) );
	$check( 'pokušaj izlaska (../../etc/passwd) ostaje ispod korijena poslužitelja', '/etc/passwd', Browse::path( '../../etc/passwd' ) );
	$check( 'kontrolni znak u putanji odbijen', 'odbijeno', ( static function () {
		try {
			Browse::path( "/feeds\x00/x" );
			return 'prihvaćeno';
		} catch ( \RuntimeException $e ) {
			return 'odbijeno';
		}
	} )() );
	$check( 'adresa odabrane datoteke: poslužitelj i port iz spremljene adrese, putanja kodirana', 'sftp://sftp.primjer.hr:2222/feeds/%C5%BE%20%C4%8Dudno%20ime.csv', Browse::url( 'sftp://sftp.primjer.hr:2222/stara/x.xml', '/feeds/./ž čudno ime.csv' ) );
	$check( 'mapa nije datoteka izvora', 'odbijeno', ( static function () {
		try {
			Browse::url( 'ftp://ftp.primjer.hr', '/' );
			return 'prihvaćeno';
		} catch ( \RuntimeException $e ) {
			return 'odbijeno';
		}
	} )() );
	$check( 'prijedlog naziva izvora iz datoteke', 'Cnet product en/Cjenik 2026/Katalog', Browse::name( '/x/cnet-product-en.txt.zip' ) . '/' . Browse::name( 'cjenik_2026.csv' ) . '/' . Browse::name( '/katalog.XML' ) );

	$call = static function ( string $class, string $method, ...$args ) {
		$m = new \ReflectionMethod( $class, $method );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	};
	$row  = static fn( ?array $e ) => $e ? $e['name'] . '|' . $e['type'] . '|' . ( $e['size'] ?? '-' ) . '|' . ( $e['mtime'] ? gmdate( 'Y-m-d H:i', $e['mtime'] ) : '-' ) : 'null';
	$check( 'MLSD: datoteka s veličinom i UTC vremenom', 'katalog 1.xml|file|1234|2026-12-01 10:15', $row( $call( Ftp::class, 'mlsd', 'type=file;size=1234;modify=20261201101500; katalog 1.xml' ) ) );
	$check( 'MLSD: mapa; trenutna i nadređena mapa se ne prikazuju', 'izvoz|dir|-|-/null', $row( $call( Ftp::class, 'mlsd', 'type=dir;perm=el; izvoz' ) ) . '/' . $row( $call( Ftp::class, 'mlsd', 'type=cdir; .' ) ) );
	$check( 'MLSD: simbolička poveznica', 'zadnji.xml|link', implode( '|', array_slice( explode( '|', $row( $call( Ftp::class, 'mlsd', 'type=OS.unix=slink:/x/y;size=10; zadnji.xml' ) ) ), 0, 2 ) ) );
	$check( 'LIST (Unix): datoteka, mapa, poveznica bez cilja', 'cjenik.csv|file|5120/arhiva|dir|-/zadnji.xml|link|11', implode( '/', array_map( static fn( $l ) => implode( '|', array_slice( explode( '|', $row( $call( Ftp::class, 'list_line', $l ) ) ), 0, 3 ) ), array( '-rw-r--r--   1 ftp  ftp      5120 Dec 01 10:15 cjenik.csv', 'drwxr-xr-x   2 ftp  ftp      4096 Jan 05  2025 arhiva', 'lrwxrwxrwx   1 ftp  ftp        11 Dec 01 10:15 zadnji.xml -> cjenik.csv' ) ) ) );
	$check( 'LIST (Windows/IIS): mapa i datoteka s vremenom', 'Izvoz|dir|-|2026-12-01 10:15/katalog.xml|file|2048|2026-12-01 22:05', $row( $call( Ftp::class, 'list_line', '12-01-26  10:15AM       <DIR>          Izvoz' ) ) . '/' . $row( $call( Ftp::class, 'list_line', '12-01-26  10:05PM                 2048 katalog.xml' ) ) );
	$shape = $call(
		Browse::class,
		'shape',
		array(
			array( 'name' => 'upute.pdf', 'type' => 'file', 'size' => 10, 'mtime' => null ),
			array( 'name' => 'izvoz.dat', 'type' => 'file', 'size' => 10, 'mtime' => null ),
			array( 'name' => 'katalog.txt.zip', 'type' => 'file', 'size' => 10, 'mtime' => null ),
			array( 'name' => 'zadnji.xml', 'type' => 'link', 'size' => 10, 'mtime' => null ),
			array( 'name' => 'golem.xml', 'type' => 'file', 'size' => Http::MAX_BYTES + 1, 'mtime' => null ),
			array( 'name' => "lo\xE8e.csv", 'type' => 'file', 'size' => 10, 'mtime' => null ),
			array( 'name' => 'zz-mapa', 'type' => 'dir', 'size' => null, 'mtime' => null ),
			array( 'name' => "zlo\nime", 'type' => 'file', 'size' => 1, 'mtime' => null ),
		)
	);
	$check( 'redoslijed: mape prve, zatim po nazivu; ime s kontrolnim znakom se ne prikazuje', 'zz-mapa,golem.xml,izvoz.dat,katalog.txt.zip,lo?e.csv,upute.pdf,zadnji.xml', implode( ',', array_column( $shape, 'name' ) ) );
	$check( 'odabir: podatkovne datoteke označene; nepoznati nastavak se može odabrati; PDF, poveznica, preko 1 GB i ime izvan UTF-8 ne', 'golem.xml:ne:podaci,izvoz.dat:bira:-,katalog.txt.zip:bira:podaci,lo?e.csv:ne:podaci,upute.pdf:ne:-,zadnji.xml:ne:-', implode( ',', array_map( static fn( $e ) => $e['name'] . ':' . ( $e['pick'] ? 'bira' : 'ne' ) . ':' . ( $e['data'] ? 'podaci' : '-' ), array_slice( $shape, 1 ) ) ) );
	$check( 'razlog uz datoteku koja se ne može odabrati', 'da/da', $has( $shape[5]['why'], 'ne čita ovu vrstu' ) . '/' . $has( $shape[6]['why'], 'ne slijedi' ) );

	if ( ! $server ) {
		$skip( 'INTEGRACIJA (FTP, FTPS, SFTP): lokalni poslužitelji nisu pokrenuti (treba Python s asyncssh i pyftpdlib)' );
	} else {
		echo "== 2. INTEGRACIJA FTP (pyftpdlib, MLSD): povezivanje bez putanje, mape, predmemorija, ograničenja\n";
		$c0 = $seen( 'ftp connect' );
		$r  = $browse( array( 'values' => $ftp_v( $ftp ) ) );
		$check( 'povezivanje bez putanje (čarobnjak, bez nacrta): korijen poslužitelja', '200/' . '/' . '/big,empty,feeds,locked', $r['status'] . '/' . ( $r['json']['data']['dir'] ?? $err( $r ) ) . '/' . $names( $r ) );
		$check( 'jedna veza, jedan MLSD, ništa preuzeto', '1/1/0', ( $seen( 'ftp connect' ) - $c0 ) . '/' . $seen( 'ftp MLSD' ) . '/' . $seen( 'ftp RETR' ) );
		$check( 'odgovor bez lozinke i adrese poslužitelja', 'nema', $secret( $r ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/feeds' ) );
		$check( 'podmapa: mapa sub prva, datoteke po nazivu', 'sub,catalog.xml,export.dat,latest.xml,manual.pdf,prices.csv,product-en.txt.zip,stock.json,ž čudno ime.csv', $names( $r ) );
		$check( 'oznake: XML i ZIP podatkovni, .dat se može odabrati, PDF ne', 'file/bira/podaci,file/bira/podaci,file/bira/-,file/ne/-', implode( ',', array_map( static fn( $n ) => $flags( $entry( $r, $n ) ), array( 'catalog.xml', 'product-en.txt.zip', 'export.dat', 'manual.pdf' ) ) ) );
		$check( 'veličina i vrijeme izmjene iz MLSD-a', 'da/da', ( $entry( $r, 'prices.csv' )['size'] > 0 ? 'da' : 'ne' ) . '/' . ( abs( (int) $entry( $r, 'prices.csv' )['mtime'] - time() ) < DAY_IN_SECONDS ? 'da' : 'ne' ) );
		$c1 = $seen( 'ftp connect' );
		$r  = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/feeds/sub/..' ) );
		$check( 'nadređena mapa (/feeds/sub/..) iz kratke predmemorije, bez nove veze', '200//feeds/0', $r['status'] . '/' . ( $r['json']['data']['dir'] ?? $err( $r ) ) . '/' . ( $seen( 'ftp connect' ) - $c1 ) );
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/feeds', 'refresh' => 1 ) );
		$check( 'Osvježi odmah nakon poziva: pričekaj, bez nove veze', '400/da/0', $r['status'] . '/' . $has( $err( $r ), 'upravo bio pozvan' ) . '/' . ( $seen( 'ftp connect' ) - $c1 ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/feeds', 'refresh' => 1 ) );
		$check( 'Osvježi nakon stanke: nova veza', '200/1', $r['status'] . '/' . ( $seen( 'ftp connect' ) - $c1 ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/empty' ) );
		$check( 'prazna mapa', '200/0', $r['status'] . '/' . count( (array) ( $r['json']['data']['entries'] ?? array( 'x' ) ) ) );
		$wait();
		$c1 = $seen( 'ftp MLSD' );
		$t  = microtime( true );
		$r  = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/big' ) );
		$check( 'velika mapa (3000 datoteka): jedan popis, sve stavke', '200/3000/1', $r['status'] . '/' . count( (array) ( $r['json']['data']['entries'] ?? array() ) ) . '/' . ( $seen( 'ftp MLSD' ) - $c1 ) );
		printf( "      velika mapa: %.2f s, odgovor %s\n", microtime( true ) - $t, size_format( strlen( (string) $r['body'] ), 1 ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/locked' ) );
		$check( 'mapa bez dopuštenja za popis: jasna poruka, upute za ručnu putanju', '400/da', $r['status'] . '/' . $has( $err( $r ), 'upiši je u adresu izvora' ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => '/../../../etc' ) );
		$check( 'pokušaj izlaska iz korijena: putanja /etc unutar računa, ne postoji', '400/da', $r['status'] . '/' . $has( $err( $r ), 'ne postoji' ) );
		$r = $browse( array( 'values' => $ftp_v( $ftp ), 'dir' => "/feeds\x01" ) );
		$check( 'putanja s kontrolnim znakom odbijena prije veze', '400/da', $r['status'] . '/' . $has( $err( $r ), 'Putanja nije ispravna' ) );
		$r = $browse( array( 'values' => array( 'transport' => 'http', 'url' => 'https://primjer.hr/' ) ) );
		$check( 'pregled samo za FTP, FTPS i SFTP', '400', $r['status'] );

		echo "== 3. INTEGRACIJA FTP bez MLSD-a (stariji poslužitelj: LIST na istoj vezi)\n";
		$c0 = $seen( 'ftpold connect' );
		$r  = $browse( array( 'values' => $ftp_v( $ftpold ), 'dir' => '/feeds' ) );
		$check( 'popis iz LIST-a nakon odbijenog MLSD-a, jedna veza', '200/9/1/1/1', $r['status'] . '/' . count( (array) ( $r['json']['data']['entries'] ?? array() ) ) . '/' . ( $seen( 'ftpold connect' ) - $c0 ) . '/' . $seen( 'ftpold MLSD' ) . '/' . $seen( 'ftpold LIST' ) );
		$check( 'poveznica iz LIST-a prikazana, ne može se odabrati', 'link/ne/-', $flags( $entry( $r, 'latest.xml' ) ) );

		echo "== 4. INTEGRACIJA FTP: neuspjela prijava i zaštita od čestih pokušaja\n";
		$c0 = $seen( 'ftp connect' );
		$r  = $browse( array( 'values' => $ftp_v( $ftp, 'cbc2', 'kriva-lozinka' ) ) );
		$check( 'kriva lozinka: jasna poruka', '400/da', $r['status'] . '/' . $has( $err( $r ), 'Prijava nije uspjela' ) );
		$wait();
		$r = $browse( array( 'values' => $ftp_v( $ftp, 'cbc2', 'Ftp-K8778-druga' ) ) );
		$check( 'novi pokušaj istog korisnika čeka (i s drugom lozinkom), bez nove veze', '400/da/1', $r['status'] . '/' . $has( $err( $r ), 'Ponovno pokušaj za' ) . '/' . ( $seen( 'ftp connect' ) - $c0 ) );
		$check( 'čekanje nakon neuspjele prijave dulje je od stanke', 'da', preg_match( '/za (\d+) s/', $err( $r ), $m ) && (int) $m[1] > 3 ? 'da' : $err( $r ) );

		echo "== 5. INTEGRACIJA FTPS (TLS, provjera certifikata)\n";
		if ( ! $ftps ) {
			$skip( 'FTPS: nema pyOpenSSL ili openssl za testni poslužitelj' );
		} else {
			$c0 = $seen( 'ftps login' );
			$r  = $browse( array( 'values' => $ftp_v( $ftps_port, 'cbc', $pass, 'ftps' ) ) );
			$check( 'certifikat koji nije od pouzdanog CA odbijen, prijava nije poslana', '400/da/0', $r['status'] . '/' . $has( $err( $r ), 'TLS certifikat' ) . '/' . ( $seen( 'ftps login' ) - $c0 ) );
			$wait();
			$ca = static fn() => "{$work}/ca.pem";
			add_filter( 'cbc_ca_bundle', $ca );
			$r = $browse( array( 'values' => $ftp_v( $ftps_port, 'cbc', $pass, 'ftps' ), 'dir' => '/feeds' ) );
			remove_filter( 'cbc_ca_bundle', $ca );
			$check( 'uz testni CA: FTPS popis preko šifrirane veze', '200/9/1', $r['status'] . '/' . count( (array) ( $r['json']['data']['entries'] ?? array() ) ) . '/' . ( $seen( 'ftps login' ) - $c0 ) );
		}

		echo "== 6. INTEGRACIJA SFTP (asyncssh): ključ poslužitelja prije prijave, mape, poveznice\n";
		$c0 = $seen( 'sftp connect' );
		$l0 = $seen( 'sftp login' );
		$r  = $browse( array( 'values' => $sftp_v() ) );
		$check( 'nepoznat ključ: otisak na potvrdu, pristupni podaci nisu poslani', "200/{$fp_a}/1/0", $r['status'] . '/' . ( $r['json']['data']['host_key'] ?? $err( $r ) ) . '/' . ( $seen( 'sftp connect' ) - $c0 ) . '/' . ( $seen( 'sftp login' ) - $l0 ) );
		$wait();
		$r = $browse( array( 'values' => $sftp_v( $fp_b ) ) );
		$check( 'promijenjen ključ: veza prekinuta, prijava nije poslana', '400/da/0', $r['status'] . '/' . $has( $err( $r ), 'se promijenio' ) . '/' . ( $seen( 'sftp login' ) - $l0 ) );
		$wait();
		$r = $browse( array( 'values' => $sftp_v( $fp_a ) ) );
		$check( 'potvrđen ključ: početna mapa korisnika', '200///big,empty,feeds,locked/1', $r['status'] . '/' . ( $r['json']['data']['dir'] ?? $err( $r ) ) . '/' . $names( $r ) . '/' . ( $seen( 'sftp login' ) - $l0 ) );
		$check( 'odgovor bez lozinke i adrese poslužitelja', 'nema', $secret( $r ) );
		$wait();
		$r = $browse( array( 'values' => $sftp_v( $fp_a ), 'dir' => '/feeds' ) );
		$check( 'podmapa: poveznica latest.xml prikazana i ne slijedi se', '9/link/ne/-', count( (array) ( $r['json']['data']['entries'] ?? array() ) ) . '/' . $flags( $entry( $r, 'latest.xml' ) ) );
		$wait();
		$r = $browse( array( 'values' => $sftp_v( $fp_a ), 'dir' => '/locked' ) );
		$check( 'mapa bez dopuštenja za popis', '400/da', $r['status'] . '/' . $has( $err( $r ), 'ne dopušta pregled' ) );
		$wait();
		$r = $browse( array( 'values' => $sftp_v( $fp_a ), 'dir' => '/big' ) );
		$check( 'velika mapa (3000 datoteka)', '200/3000', $r['status'] . '/' . count( (array) ( $r['json']['data']['entries'] ?? array() ) ) );
		$r = $browse( array( 'values' => $sftp_v( $fp_a, 'cbc2', 'kriva-lozinka' ) ) );
		$check( 'SFTP kriva lozinka: jasna poruka', '400/da', $r['status'] . '/' . $has( $err( $r ), 'Prijava nije uspjela' ) );
		$check( 'pregled ne piše i ne mijenja ništa na poslužiteljima', '0', $seen( 'ftp STOR' ) + $seen( 'ftp DELE' ) + $seen( 'ftp RNFR' ) + $seen( 'ftp MKD' ) + $seen( 'sftp WRITE' ) );
		$check( 'pregled ne preuzima datoteke', '0/0', $seen( 'ftp RETR' ) . '/' . $seen( 'sftp RETR' ) );
		wp_cache_flush();
		$check( 'pregled ne troši ograničenje poziva (cbc_recent nepromijenjen)', md5( (string) $recent ), md5( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_recent' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		echo "== 7. INTEGRACIJA: čarobnjak, vlastiti dobavljač, više odabranih datoteka (SFTP)\n";
		$ls0   = $seen( 'sftp LIST' );
		$paths = array( '/feeds/catalog.xml', '/feeds/prices.csv', '/feeds/stock.json', '/feeds/sub/texts.txt', '/feeds/product-en.txt.zip' );
		$r     = cbc_test_call( array( Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8778-wiz', 'format' => '' ) + $sftp_v( $fp_a ), 'paths' => $paths ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		$draft = Probe::load( $token );
		$src   = (array) ( $draft['profile']['sources'] ?? array() );
		$vals  = array_map( array( Crypto::class, 'decrypt' ), (array) ( $draft['values'] ?? array() ) );
		$check( 'pet datoteka: pet izvora, prvi glavni', '200/5/catalog,price_stock,price_stock,price_stock,price_stock', $r['status'] . ( 200 !== $r['status'] ? ' ' . $err( $r ) : '' ) . '/' . count( $src ) . '/' . implode( ',', array_column( $src, 'role' ) ) );
		$check( 'prijedlozi naziva', 'Catalog,Prices,Stock,Texts,Product en', implode( ',', array_map( static fn( $s ) => (string) ( $s['name'] ?? '' ), $src ) ) );
		$check( 'stvarne putanje u adresama izvora', 'catalog.xml,prices.csv,stock.json,sub/texts.txt,product-en.txt.zip', implode( ',', array_map( static fn( $s ) => preg_replace( '#^sftp://localhost:\d+/feeds/#', '', (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => $vals[ $m[1] ] ?? '', $s['url'] ) ), $src ) ) );
		$auths = array_unique( array_map( static fn( $s ) => wp_json_encode( $s['auth'] ?? null ), $src ) );
		$check( 'zajednički pristupni podaci: iste varijable, lozinka spremljena jednom, jedan otisak poslužitelja', '1/1/' . $fp_a, count( $auths ) . '/' . count( array_keys( $vals, $pass, true ) ) . '/' . ( \ConnectByCode\Source\Host_Keys::confirmed()[ "localhost:{$sftp}" ] ?? '-' ) );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$found = (array) ( $draft['probe']['sources'] ?? array() );
		$check( 'proba: svi izvori preuzeti i analizirani u cijelosti', 'done/30,30,30,30,30', ( $draft['probe']['status'] ?? '-' ) . ( 'done' !== ( $draft['probe']['status'] ?? '' ) ? ' ' . ( $draft['probe']['message'] ?? '' ) : '' ) . '/' . implode( ',', array_map( static fn( $s ) => $found[ $s['id'] ]['records'] ?? '-', $src ) ) );
		$check( 'format i sažimanje prepoznati pri analizi (XML, CSV, JSON, TXT, ZIP s TXT)', 'xml,csv,json,csv,csv/ZIP:' . $src[4]['id'], implode( ',', array_map( static fn( $s ) => $found[ $s['id'] ]['format'] ?? '-', $src ) ) . '/ZIP:' . implode( ',', array_keys( (array) ( $draft['archives'] ?? array() ) ) ) );
		$check( 'svaka datoteka preuzeta jednom, bez popisa mapa', '5/0', ( $seen( 'sftp RETR' ) ) . '/' . ( $seen( 'sftp LIST' ) - $ls0 ) );
		$r = cbc_test_call( array( Source_Edit::class, 'main_source' ), array( 'token' => $token, 'id' => $src[1]['id'] ), $admin, true );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'korisnik bira glavni izvor (Prices), bez novog preuzimanja', '200/' . $src[1]['id'] . '/5', $r['status'] . '/' . Profile::main( $draft['profile']['sources'] ) . '/' . $seen( 'sftp RETR' ) );
		$check( 'nema automatskog uvoza proizvoda', '0', (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_links WHERE supplier LIKE %s", 'test-k8778%' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( 'prikaz izvora (HTML) bez lozinke', 'nema', str_contains( Source_Edit::list_html( $draft ), $pass ) ? 'ima' : 'nema' );

		echo "== 8. INTEGRACIJA: postojeći dobavljač, dodavanje izvora s pristupnim podacima glavnog izvora (SFTP)\n";
		$fields = array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' );
		Profiles::save(
			array(
				'id'      => 'test-k8778-sup',
				'name'    => 'CBC test K8778',
				'vars'    => array( 'k_url' => array( 'secret' => true ), 'k_user' => array(), 'k_pass' => array( 'secret' => true ) ),
				'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'sftp', 'url' => '{k_url}', 'auth' => array( 'type' => 'basic', 'user' => '{k_user}', 'pass' => '{k_pass}' ), 'host_key' => $fp_a, 'format' => 'xml', 'record' => '', 'fields' => $fields, 'timeout' => 10, 'min_interval' => 600 ) ),
			),
			array( 'k_url' => "sftp://localhost:{$sftp}/feeds/catalog.xml", 'k_user' => 'cbc', 'k_pass' => $pass )
		);
		$saved = static fn() => md5( wp_json_encode( array( Profiles::all()['test-k8778-sup'] ?? null, Profiles::values( 'test-k8778-sup' ) ) ) );
		$before = $saved();
		$wait();
		$l0 = $seen( 'sftp login' );
		$r  = $browse( array( 'supplier' => 'test-k8778-sup', 'id' => '', 'values' => array( 'transport' => 'sftp', 'url' => '', 'same' => 'feed', 'host_key' => '' ), 'dir' => '', 'refresh' => 1 ) );
		$check( 'pregled sa spremljenim pristupnim podacima glavnog izvora (ništa ne upisano): mapa izvora', '200//feeds/1', $r['status'] . '/' . ( $r['json']['data']['dir'] ?? $err( $r ) ) . '/' . ( $seen( 'sftp login' ) - $l0 ) );
		$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k8778-sup', 'id' => '', 'values' => array( 'transport' => 'sftp', 'url' => '', 'same' => 'feed', 'host_key' => '', 'format' => '' ), 'paths' => array( '/feeds/prices.csv', '/feeds/stock.json' ) ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		cbc_test_probe( $token );
		[ , $draft ] = Supplier_Page::sample_draft( 'test-k8778-sup' );
		$pending     = (array) ( $draft['pending'] ?? array() );
		$all         = array_column( (array) ( $draft['profile']['sources'] ?? array() ), null, 'id' );
		$check( 'dva nova izvora čekaju spremanje; spremljeni dobavljač nepromijenjen', '200/2/isti', $r['status'] . ( 200 !== $r['status'] ? ' ' . $err( $r ) : '' ) . '/' . count( $pending ) . '/' . ( $before === $saved() ? 'isti' : 'promijenjen' ) );
		$check( 'glavni izvor i njegovo mapiranje ostaju', 'feed/isto', Profile::main( array_values( $all ) ) . '/' . ( ( $all['feed']['fields'] ?? null ) === $fields ? 'isto' : 'promijenjeno' ) );
		$check( 'novi izvori koriste varijable glavnog (ne kopiju), ograničenje poziva preuzeto', '{k_user}/{k_pass}/600/600', implode( '/', array( $all[ $pending[0] ]['auth']['user'] ?? '-', $all[ $pending[1] ]['auth']['pass'] ?? '-', $all[ $pending[0] ]['min_interval'] ?? '-', $all[ $pending[1] ]['min_interval'] ?? '-' ) ) );
		$check( 'proba novih izvora gotova', 'done/30/30', ( $draft['probe']['status'] ?? '-' ) . ( 'done' !== ( $draft['probe']['status'] ?? '' ) ? ' ' . ( $draft['probe']['message'] ?? '' ) : '' ) . '/' . ( $draft['probe']['sources'][ $pending[0] ]['records'] ?? '-' ) . '/' . ( $draft['probe']['sources'][ $pending[1] ]['records'] ?? '-' ) );
		$form = Source_Edit::form( $draft['profile'], array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ), $pending[0] );
		$check( 'obrazac izvora kaže s kojim izvorima dijeli pristupne podatke', 'da', $has( strtolower( (string) $form['shared'] ), 'katalog' ) );
		$r = cbc_test_call( array( Source_Edit::class, 'commit' ), array( 'supplier' => 'test-k8778-sup', 'id' => $pending[0], 'key' => '' ), $admin, true );
		$data = Profiles::all()['test-k8778-sup'];
		$check( 'spremljen jedan novi izvor: glavni isti, varijable pristupa se ne dupliciraju', 'feed/2/k_pass,k_url,k_user,' . $pending[0] . '_url', ( ! empty( $r['json']['data']['redirect'] ) ? Profile::main( Profiles::all()['test-k8778-sup']['sources'] ) : $err( $r ) ) . '/' . count( $data['sources'] ) . '/' . implode( ',', ( static function ( $v ) {
			$k = array_keys( $v );
			sort( $k );
			return $k;
		} )( (array) $data['vars'] ) ) );
		$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k8778-sup', 'id' => $pending[0], 'values' => array( 'transport' => 'sftp', 'url' => '', 'same' => 'feed', 'host_key' => '', 'format' => '' ), 'paths' => array( '/feeds/a.csv', '/feeds/b.csv' ) ), $admin, true );
		$check( 'uređeni izvor prima samo jednu datoteku', '400', $r['status'] );
		$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k8778-sup', 'id' => '', 'values' => array( 'transport' => 'sftp', 'url' => '', 'same' => 'nema-izvora', 'host_key' => '', 'format' => '' ), 'paths' => array( '/feeds/prices.csv' ) ), $admin, true );
		$check( 'nepostojeći izvor pristupnih podataka: odbijeno, ništa ne mijenja', '400/isti', $r['status'] . '/' . ( md5( wp_json_encode( array( Profiles::all()['test-k8778-sup'], Profiles::values( 'test-k8778-sup' ) ) ) ) === md5( wp_json_encode( array( $data, Profiles::values( 'test-k8778-sup' ) ) ) ) ? 'isti' : 'promijenjen' ) );
		$wait();
		$keep = $saved();
		$r    = $browse( array( 'supplier' => 'test-k8778-sup', 'id' => 'feed', 'values' => array( 'transport' => 'sftp', 'url' => '', 'user' => 'cbc', 'pass' => 'kriva-lozinka', 'host_key' => '' ) ) );
		$check( 'pregled s krivom lozinkom pod Uredi: greška, spremljena konfiguracija netaknuta', '400/isti', $r['status'] . '/' . ( $keep === $saved() ? 'isti' : 'promijenjen' ) );
		try {
			$rest = Source_Edit::remove( $data, $pending[0], false );
		} catch ( \InvalidArgumentException $e ) {
			$rest = array( 'vars' => array( $e->getMessage() => 1 ) );
		}
		$check( 'uklanjanje izvora koji dijeli pristupne podatke ne uklanja ih ostalima', 'k_pass,k_url,k_user', implode( ',', ( static function ( $v ) {
			$k = array_keys( $v );
			sort( $k );
			return $k;
		} )( (array) $rest['vars'] ) ) );
		$check( 'stanje dohvata dobavljača nepromijenjeno pregledom (zadnji dohvat, raspored)', '0', count( array_filter( array_column( (array) Profiles::state( 'test-k8778-sup' )['sources'], 'fetched' ) ) ) );

		echo "== 9. INTEGRACIJA: ručna putanja kad poslužitelj ne dopušta pregled mape\n";
		$r     = cbc_test_call( array( Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => array( 'name' => 'test-k8778-manual', 'format' => '', 'url' => "ftp://localhost:{$ftp}/locked/hidden.csv" ) + $ftp_v( $ftp ) ), $admin, true );
		$token = (string) ( $r['json']['data']['token'] ?? '' );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'datoteka u mapi bez popisa preuzeta po upisanoj putanji', '200/done/1', $r['status'] . '/' . ( $draft['probe']['status'] ?? '-' ) . ( 'done' !== ( $draft['probe']['status'] ?? '' ) ? ' ' . ( $draft['probe']['message'] ?? '' ) : '' ) . '/' . ( $draft['probe']['sources']['feed']['records'] ?? '-' ) );
	}

	echo "== 10. Sučelje (HTML obrasca izvora)\n";
	ob_start();
	$cbc_source_form  = 'cbc-k8778';
	$cbc_source_field = 'values';
	$cbc_source_named = true;
	include CBC_PATH . 'templates/partials/source-form.php';
	$html = (string) ob_get_clean();
	$check( 'obrazac ima Pristupne podatke (izbor izvora), Poveži se i pregled mapa (FTP i SFTP)', '1/1/1/1', substr_count( $html, 'data-source-same' ) . '/' . preg_match_all( '/data-source-browse[ >]/', $html ) . '/' . substr_count( $html, 'data-source-browser' ) . '/' . substr_count( $html, 'data-source-show="ftp sftp" data-source-browser' ) );
	$check( 'tekstovi pregledača su valjan JSON', 'da', preg_match( '#<script type="application/json" data-source-browse-text>(.*?)</script>#s', $html, $m ) && is_array( json_decode( $m[1], true ) ) ? 'da' : 'ne' );
	$check( 'bez nativnog izbornika bez komponente (svaki select ima data-cbc-dropdown)', substr_count( $html, '<select' ), substr_count( $html, 'data-cbc-dropdown' ) );
	file_put_contents( "{$work}/form.html", $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
} finally {
	$clean();
	$restore();
	echo "      uklonjeno: dobavljači test-k8778-*, staging, nacrti, zadržane kopije i predmemorija pregleda ove provjere; vraćeni samo zapisi ograničenja poziva ove provjere\n";
}

$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
$check( 'cbc_host_keys i upozorenja host_key vraćeni kako su bili (iz baze)', 'ok', $host_keys_end );
$check( 'predmemorija i stanke pregleda ove provjere uklonjene', implode( ',', $browse_before ), implode( ',', $browse_options() ) );
$check( 'PHP log bez novih zapisa', (string) $lines, (string) ( is_file( $log ) ? count( file( $log ) ) : 0 ) );

file_put_contents( "{$work}/result", "{$ok} {$fail} {$skips}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

cat > "$WORK/js.cjs" <<'NODE'
// The browser of the source form (sources.js) in jsdom: the form's HTML from PHP, answers of a fake AJAX.
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { JSDOM, VirtualConsole } = require( path.join( process.env.JSDOM_DIR, 'node_modules/jsdom' ) );

const PLUGIN = process.env.CBC_PLUGIN;
const WORK = process.env.CBC_WORK;
let ok = 0;
let fail = 0;

function check( label, expected, actual ) {
	const pass = String( expected ) === String( actual );

	pass ? ok++ : fail++;
	console.log( ( pass ? 'OK  ' : 'FAIL' ) + '  ' + label + ': očekivano ' + expected + ', dobiveno ' + actual );
}

const files = Array.from( { length: 450 }, ( _, i ) => ( { name: 'f-' + String( i ).padStart( 3, '0' ) + '.csv', type: 'file', size: 2048, mtime: 1765530000, data: true, pick: true, open: false, why: '' } ) );
const folders = {
	'/': { dir: '/', more: false, entries: [
		{ name: 'feeds', type: 'dir', size: null, mtime: null, data: false, pick: false, open: true, why: '' },
		{ name: 'a.csv', type: 'file', size: 10, mtime: 1765530000, data: true, pick: true, open: false, why: '' },
	] },
	'/feeds': { dir: '/feeds', more: false, entries: [
		{ name: 'b.xml', type: 'file', size: 5 * 1024 * 1024, mtime: 1765530000, data: true, pick: true, open: false, why: '' },
		{ name: 'upute.pdf', type: 'file', size: 10, mtime: null, data: false, pick: false, open: false, why: 'Plugin ne čita ovu vrstu datoteke.' },
		{ name: 'zadnji.xml', type: 'link', size: null, mtime: null, data: false, pick: false, open: false, why: 'Simbolička poveznica se ne slijedi.' },
	].concat( files ) },
};

( async () => {
	const vc = new VirtualConsole();
	const errors = [];

	vc.on( 'jsdomError', ( e ) => errors.push( e.message ) );

	const form = fs.readFileSync( path.join( WORK, 'form.html' ), 'utf8' );
	const dom = new JSDOM( '<!DOCTYPE html><html><body><div class="wrap cbc" data-cbc-root><fieldset data-scope>' + form + '</fieldset></div></body></html>', { runScripts: 'outside-only', url: 'http://shop.local/wp-admin/admin.php', virtualConsole: vc, pretendToBeVisual: true } );
	const w = dom.window;
	const d = w.document;
	const calls = [];
	const confirms = [];

	w.cbcAdmin = { ajax: 'http://shop.local/wp-admin/admin-ajax.php', nonce: 'nonce', error: 'Zahtjev nije uspio.' };
	w.cbcConfirm = { open: ( o ) => ( confirms.push( o.message ), o.onConfirm() ) };
	w.scrollTo = () => {};
	w.matchMedia = () => ( { matches: false } );
	w.fetch = ( url, options ) => {
		const body = Object.fromEntries( new w.URLSearchParams( String( options.body ) ) );

		calls.push( body );

		const data = 'cbc_source_browse' !== body.action ? undefined : ( '' === body[ 'values[host_key]' ] ? { host_key: 'SHA256:testniotisak' } : folders[ body.dir || '/' ] );

		return Promise.resolve( { json: () => Promise.resolve( data ? { success: true, data: data } : { success: false, data: { message: 'nepoznato' } } ) } );
	};
	[ 'admin.js', 'sources.js' ].forEach( ( file ) => w.eval( fs.readFileSync( path.join( PLUGIN, 'assets/js', file ), 'utf8' ) ) );

	const settle = async ( ms ) => {
		await new Promise( ( resolve ) => setTimeout( resolve, ms || 0 ) );
		for ( let i = 0; i < 20; i++ ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		}
	};
	const q = ( s ) => d.querySelector( s );
	const qa = ( s ) => [ ...d.querySelectorAll( s ) ];
	const fire = ( node, type ) => node.dispatchEvent( new w.Event( type, { bubbles: true } ) );
	const scope = q( '[data-scope]' );
	const added = [];
	const browser = w.cbcSourceForm.browser( scope, { where: () => ( {} ), id: () => '', single: () => false, add: ( paths ) => added.push( paths.join( ',' ) ) } );
	const field = ( key ) => q( '[data-source-field="' + key + '"]' );
	const names = () => qa( '[data-source-browse-rows] tr th' ).map( ( th ) => th.querySelector( '.browse__name > :first-child' ).textContent );

	w.cbcAdmin.selects( scope );
	w.cbcSourceForm.bind( scope );
	field( 'transport' ).value = 'sftp';
	fire( field( 'transport' ), 'change' );
	w.cbcSourceForm.fields( scope );
	check( 'SFTP: Poveži se vidljiv, izbor pristupnih podataka skriven bez drugih izvora', 'da/da', ( ! q( '[data-source-browser]' ).hidden ? 'da' : 'ne' ) + '/' + ( q( '[data-source-access]' ).hidden ? 'da' : 'ne' ) );
	const part = ( key ) => q( '[data-source-part="' + key + '"]' );
	part( 'host' ).value = 'sftp.primjer.hr';
	field( 'user' ).value = 'korisnik';
	field( 'pass' ).value = 'tajna';

	q( '[data-source-browse]' ).click();
	await settle();
	check( 'nepoznat ključ: potvrda u dijalogu plugina, otisak upisan u obrazac', '1/SHA256:testniotisak', confirms.length + '/' + field( 'host_key' ).value );
	await settle( 2300 );
	check( 'nakon potvrde ponovno povezivanje i korijen: mapa prva', '2/feeds,a.csv//', calls.length + '/' + names().join( ',' ) + '/' + q( '[data-source-browse-path]' ).textContent );
	check( 'zahtjev bez adrese u odgovoru; lozinka se šalje samo poslužitelju plugina', 'tajna', calls[ 1 ][ 'values[pass]' ] );
	check( 'adresa poslužitelja iz polja Poslužitelj, bez putanje i bez polja dijelova', 'sftp://sftp.primjer.hr/ne/ne', calls[ 1 ][ 'values[url]' ] + '/' + ( 'values[path]' in calls[ 1 ] ? 'da' : 'ne' ) + '/' + ( 'values[host]' in calls[ 1 ] ? 'da' : 'ne' ) );

	q( '[data-source-browse-pick][value="/a.csv"]' ).click();
	q( '[data-source-browse-open="feeds"]' ).click();
	await settle();
	check( 'podmapa: prvih 200 redaka i Prikaži još (velika mapa)', '3/200/da', calls.length + '/' + qa( '[data-source-browse-rows] tr' ).length + '/' + ( q( '[data-source-browse-more]' ).hidden ? 'ne' : 'da' ) );
	check( 'PDF i poveznica se ne mogu odabrati, razlog u napomeni', 'da/da/2', ( q( '[data-source-browse-pick][value="/feeds/upute.pdf"]' ).disabled ? 'da' : 'ne' ) + '/' + ( q( '[data-source-browse-pick][value="/feeds/zadnji.xml"]' ).disabled ? 'da' : 'ne' ) + '/' + qa( '[data-source-browse-rows] .hint' ).length );
	check( 'oznaka podatkovne datoteke i veličina', 'XML/5 MB', q( '[data-source-browse-rows] tr .sample__tag' ).textContent + '/' + qa( '[data-source-browse-rows] tr' )[ 0 ].children[ 2 ].textContent );
	q( '[data-source-browse-more]' ).click();
	check( 'Prikaži još: sljedećih 200', '400', qa( '[data-source-browse-rows] tr' ).length );
	const search = q( '[data-source-browse-search]' );
	search.value = 'b.x';
	fire( search, 'input' );
	check( 'pretraga u mapi', 'b.xml', names().join( ',' ) );
	q( '[data-source-browse-pick][value="/feeds/b.xml"]' ).click();
	check( 'odabir kroz više mapa: broj i gumb', 'Odabrano: 2/Dodaj izvore (2)/ne', q( '[data-source-browse-count]' ).textContent + '/' + q( '[data-source-browse-add]' ).textContent + '/' + ( q( '[data-source-browse-add]' ).disabled ? 'da' : 'ne' ) );
	q( '[data-source-browse-up]' ).click();
	await settle();
	check( 'natrag u nadređenu mapu bez novog zahtjeva; odabir ostaje', '3/da//', calls.length + '/' + ( q( '[data-source-browse-pick][value="/a.csv"]' ).checked ? 'da' : 'ne' ) + '/' + q( '[data-source-browse-path]' ).textContent );
	check( 'natrag je onemogućen u korijenu', 'da', q( '[data-source-browse-up]' ).disabled ? 'da' : 'ne' );
	q( '[data-source-browse-refresh]' ).click();
	await settle();
	check( 'Osvježi: novi zahtjev za istu mapu', '4/1', calls.length + '/' + calls[ 3 ].refresh );
	q( '[data-source-browse-add]' ).click();
	check( 'Dodaj izvore predaje sve odabrane putanje', '/a.csv,/feeds/b.xml', added.join( '|' ) );
	check( 'browser.paths()', '/a.csv,/feeds/b.xml', browser.paths().join( ',' ) );

	w.cbcSourceForm.access( scope, [ { id: 'feed', label: 'Katalog', transport: 'sftp' }, { id: 'web', label: 'Web', transport: 'http' } ], '', 'feed' );
	const sent = await w.cbcSourceForm.values( scope, '' );
	check( 'pristupni podaci glavnog izvora: izbor vidljiv, samo izvori iste vrste, lozinka se ne traži ni šalje', 'da/2/feed/ne/ne', ( q( '[data-source-access]' ).hidden ? 'ne' : 'da' ) + '/' + field( 'same' ).options.length + '/' + sent.same + '/' + ( 'pass' in sent ? 'da' : 'ne' ) + '/' + ( field( 'pass' ).closest( '[data-source-show]' ).hidden ? 'ne' : 'da' ) );
	fire( field( 'same' ), 'change' );
	check( 'promjena izbora pristupnih podataka poništava pregled i odabir', 'da/0', ( q( '[data-source-browse-panel]' ).hidden ? 'da' : 'ne' ) + '/' + browser.paths().length );

	// Only the fields of the transport and sign-in are shown and sent; the address is made of the server, port, connection and path.
	const values = () => w.cbcSourceForm.values( scope, '' );
	const shown = ( key ) => ( ( field( key ) || part( key ) ).closest( '[hidden]' ) ? 'ne' : 'da' );
	field( 'same' ).value = '';
	fire( field( 'same' ), 'change' );
	field( 'transport' ).value = 'ftp';
	fire( field( 'transport' ), 'change' );
	part( 'host' ).value = 'ftp.primjer.hr';
	part( 'port' ).value = '2121';
	part( 'tls' ).value = 'ftps';
	fire( part( 'tls' ), 'change' );
	part( 'manual' ).checked = true;
	fire( part( 'manual' ), 'change' );
	part( 'path' ).value = '/izvoz/katalog.xml';
	let out = await values();
	check( 'FTPS: adresa iz poslužitelja, porta i veze, putanja zasebno; dijelovi se ne šalju', 'ftps://ftp.primjer.hr:2121//izvoz/katalog.xml/ne/ne', out.url + '/' + out.path + '/' + ( 'host' in out || 'port' in out ? 'da' : 'ne' ) + '/' + ( 'tls' in out ? 'da' : 'ne' ) );
	check( 'FTP: poslužitelj, port, veza, korisnik i lozinka vidljivi; URL, ključ, certifikat i otisak skriveni', 'da/da/da/da/ne/ne/ne/ne', [ 'host', 'tls', 'user', 'pass', 'url', 'key', 'cert', 'host_key' ].map( shown ).join( '/' ) );
	part( 'manual' ).checked = false;
	fire( part( 'manual' ), 'change' );
	out = await values();
	check( 'bez „Znam točnu putanju” putanja se ne prikazuje ni šalje', 'ne/ne', shown( 'path' ) + '/' + ( 'path' in out ? 'da' : 'ne' ) );

	part( 'host' ).value = 'sftp://ana@sftp.primjer.hr:2222/feeds/c.csv';
	fire( part( 'host' ), 'change' );
	check( 'zalijepljena cijela adresa: vrsta, poslužitelj, port, korisnik i putanja', 'sftp/sftp.primjer.hr/2222/ana/da//feeds/c.csv', [ field( 'transport' ).value, part( 'host' ).value, part( 'port' ).value, field( 'user' ).value, part( 'manual' ).checked ? 'da' : 'ne', part( 'path' ).value ].join( '/' ) );
	part( 'sftp_auth' ).value = 'key';
	fire( part( 'sftp_auth' ), 'change' );
	out = await values();
	check( 'SFTP s ključem: ključ i zaporka ključa, bez lozinke; otisak u naprednim postavkama', 'da/da/ne/ne/da', [ shown( 'key' ), shown( 'key_pass' ), shown( 'pass' ), 'pass' in out ? 'da' : 'ne', field( 'host_key' ).closest( '[data-source-advanced]' ) ? 'da' : 'ne' ].join( '/' ) );
	part( 'sftp_auth' ).value = 'pass';
	fire( part( 'sftp_auth' ), 'change' );
	check( 'povratak na lozinku: lozinka vidljiva, upisana vrijednost ostaje', 'da/tajna', shown( 'pass' ) + '/' + field( 'pass' ).value );

	scope.dataset.sourceServer = w.cbcSourceForm.server( scope );
	out = await values();
	check( 'uređivanje bez promjene poslužitelja: adresa se ne šalje (spremljena ostaje), putanja da', 'ne//feeds/c.csv', ( 'url' in out ? 'da' : 'ne' ) + '/' + out.path );
	part( 'port' ).value = '2223';
	out = await values();
	check( 'promijenjen port: šalje se nova adresa poslužitelja', 'sftp://sftp.primjer.hr:2223', out.url );
	delete scope.dataset.sourceServer;

	field( 'transport' ).value = 'http';
	fire( field( 'transport' ), 'change' );
	field( 'url' ).value = 'https://primjer.hr/feed.xml';
	out = await values();
	check( 'URL bez prijave: korisnik i lozinka skriveni i ne šalju se', 'ne/ne/https://primjer.hr/feed.xml', shown( 'user' ) + '/' + ( 'user' in out ? 'da' : 'ne' ) + '/' + out.url );
	part( 'http_auth' ).value = 'pass';
	fire( part( 'http_auth' ), 'change' );
	out = await values();
	check( 'URL s korisničkim imenom i lozinkom: oba se šalju', 'ana/tajna', out.user + '/' + out.pass );
	field( 'format' ).value = 'csv';
	fire( field( 'format' ), 'change' );
	check( 'CSV: putanja do zapisa skrivena; XML: vidljiva', 'ne', shown( 'record' ) );
	field( 'format' ).value = 'xml';
	fire( field( 'format' ), 'change' );
	check( 'XML: putanja do zapisa vidljiva', 'da', shown( 'record' ) );
	const lack = w.cbcSourceForm.lacks( scope, { needUrl: 'url', needHost: 'host', needPath: 'path', needKey: 'key', needCert: 'cert' }, false, null );
	field( 'url' ).value = 'ftp://pogresna.vrsta/x.xml';
	const wrong = w.cbcSourceForm.lacks( scope, { needUrl: 'url', needHost: 'host', needPath: 'path', needKey: 'key', needCert: 'cert' }, false, null );
	w.cbcSourceForm.mark( scope, wrong[ 0 ] );
	check( 'provjera prije slanja: ispravan URL prolazi, pogrešan označava polje', 'null/url/true', String( lack ) + '/' + wrong[ 0 ] + '/' + field( 'url' ).getAttribute( 'aria-invalid' ) );
	field( 'transport' ).value = 'sftp';
	fire( field( 'transport' ), 'change' );
	field( 'host_key' ).closest( 'details' ).open = false;
	w.cbcSourceForm.mark( scope, 'host_key' );
	check( 'polje s greškom u naprednim postavkama otvara ih', 'da/true', ( field( 'host_key' ).closest( 'details' ).open ? 'da' : 'ne' ) + '/' + field( 'host_key' ).getAttribute( 'aria-invalid' ) );
	check( 'JS bez grešaka', '0', errors.length + ( errors.length ? ' ' + errors[ 0 ] : '' ) );

	fs.writeFileSync( path.join( WORK, 'js-result' ), ok + ' ' + fail + '\n' );
} )();
NODE

cd "$WP_ROOT" || exit 2
echo "Vrste provjera: SIMULACIJA (bez mreže, jsdom) i INTEGRACIJA (stvarni FTP, FTPS i SFTP prema lokalnim poslužiteljima)."
CBC_RESET=$RESET CBC_WORK="$WORK" CBC_SERVER=$SERVER CBC_FTPS=$FTPS CBC_PORTS="${FTP_PORT:-0},${FTPOLD_PORT:-0},${FTPS_PORT:-0},${SFTP_PORT:-0}" CBC_PHP_LOG="$(cd "$WP_ROOT/../.." && pwd)/logs/php/error.log" wp eval-file "$WORK/check.php"
read -r OK FAIL SKIPS < "$WORK/result" 2>/dev/null || { echo "FAIL  provjera se nije izvršila do kraja"; exit 1; }

echo "== 11. SIMULACIJA: JavaScript pregledača (jsdom, stvarni HTML obrasca iz PHP-a, lažni AJAX)"
if command -v node >/dev/null 2>&1 && [ -d "$JSDOM_DIR/node_modules/jsdom" ] && [ -f "$WORK/form.html" ]; then
	JSDOM_DIR="$JSDOM_DIR" CBC_PLUGIN="$PLUGIN" CBC_WORK="$WORK" node "$WORK/js.cjs"
	read -r JOK JFAIL < "$WORK/js-result" 2>/dev/null || { JOK=0; JFAIL=1; echo "FAIL  jsdom provjera se nije izvršila do kraja"; }
	OK=$(( OK + JOK )); FAIL=$(( FAIL + JFAIL ))
else
	echo "SKIP  jsdom nije instaliran u $JSDOM_DIR (instalira ga tests/manual/js.sh pri prvom pokretanju)"
	SKIPS=$(( SKIPS + 1 ))
fi

if [ "$FAIL" -eq 0 ] && [ "$SKIPS" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO ili NEPOTPUNO: $OK OK, $FAIL FAIL, $SKIPS preskočeno ($(( $(date +%s) - STARTED )) s)"
exit 1
