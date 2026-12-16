#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.7 (ZIP arhive): ZIP je zajednički sloj između svih transporta i
# postojećih čitača (Archive). Prepoznaje se po sadržaju; jedna podatkovna datoteka se odabire sama,
# kod više datoteka korisnik bira (i odabir se pamti); više izvora iste adrese dijeli jedno preuzimanje;
# raspakiravanje je streaming uz sigurnosne granice; neispravna arhiva nikad ne zamjenjuje zadnju
# valjanu kopiju.
#
# Vrste provjera:
#   - LOKALNO: sintetičke arhive iz ove skripte, čitane kroz Fetcher/Probe preko lokalne datoteke (WP-CLI);
#   - ALSO: tri stvarne lokalne ALSO ZIP datoteke (CBC_ALSO_DIR, zadano ~/Downloads/also-feeds); proba
#     čita samo njihovu kopiju u privremenoj mapi; dobavljač se ne poziva, ništa se ne kopira u repozitorij;
#   - INTEGRACIJA: HTTP, FTP i SFTP prema izoliranim lokalnim poslužiteljima na 127.0.0.1 (Python:
#     http.server, pyftpdlib, asyncssh; CBC_SFTP_PYTHON, inače python3). Bez paketa se taj dio preskače.
#
# U trgovinu piše samo vlastite podatke: dobavljači test-k8777-*, SKU CBC-TEST-K8777-*, samo staging
# (bez uvoza u WooCommerce), nacrti čarobnjaka ove provjere. Ograničenja poziva (cbc_recent): na kraju
# (i kad provjera padne) vraćaju se samo zapisi ove provjere, potvrđeno čitanjem iz baze; zapisi
# stvarnih izvora se ne pišu. Globalne postavke, uloge i pravi dobavljači se ne diraju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-7.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-7.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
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

WORK="$(mktemp -d -t cbc-korak8777)"
STARTED=$(date +%s)
PIDS=()
cleanup() {
	for pid in "${PIDS[@]:-}"; do [ -n "$pid" ] && kill "$pid" 2>/dev/null; done
	rm -rf "$WORK"
}
trap cleanup EXIT

PY="${CBC_SFTP_PYTHON:-python3}"
ALSO="${CBC_ALSO_DIR:-$HOME/Downloads/also-feeds}"
SERVER=0

# ---------------------------------------------------------------- synthetic archives
cat > "$WORK/gen.py" <<'PY'
"""Synthetic archives for the ZIP layer: every format, detection, several files, attacks, a large one."""
import io, os, random, struct, sys, zipfile

d = sys.argv[1]
os.makedirs(d, exist_ok=True)
row = lambda i: f'CBC-TEST-K8777-{i:05d};Proizvod {i};{10 + i % 90}.50;{i % 7}\n'
CSV = 'sku;name;cost;stock\n' + ''.join(row(i) for i in range(1, 51))
PRICE = 'sku;cost;stock\n' + ''.join(f'CBC-TEST-K8777-{i:05d};{20 + i % 50}.00;{i % 5}\n' for i in range(1, 51))
XML = '<?xml version="1.0" encoding="UTF-8"?><items>' + ''.join(f'<item><sku>CBC-TEST-K8777-{i:05d}</sku><name>Proizvod {i}</name><cost>{10 + i % 90}.50</cost><stock>{i % 7}</stock></item>' for i in range(1, 51)) + '</items>'
JSON = '{"items":[' + ','.join(f'{{"sku":"CBC-TEST-K8777-{i:05d}","name":"Proizvod {i}","cost":{10 + i % 90}.5,"stock":{i % 7}}}' for i in range(1, 51)) + ']}'


def z(name, files, method=zipfile.ZIP_DEFLATED):
    with zipfile.ZipFile(f'{d}/{name}', 'w', method) as f:
        for n, data in files:
            f.writestr(n, data)


def headers(raw):
    loc = [i for i in range(len(raw) - 4) if raw[i:i + 4] == b'PK\x03\x04']
    cen = [i for i in range(len(raw) - 4) if raw[i:i + 4] == b'PK\x01\x02']
    return loc, cen


def patch(name, out, fn):
    raw = bytearray(open(f'{d}/{name}', 'rb').read())
    fn(raw)
    open(f'{d}/{out}', 'wb').write(raw)


def declare(raw, value):
    loc, cen = headers(raw)
    for o in loc:
        raw[o + 22:o + 26] = struct.pack('<I', value)
    for o in cen:
        raw[o + 24:o + 28] = struct.pack('<I', value)


for ext, data in (('xml', XML), ('json', JSON), ('csv', CSV), ('txt', CSV.replace(';', '\t'))):
    z(f'fmt-{ext}.zip', [(f'katalog.{ext}', data)])
z('feed.xml', [('katalog.csv', CSV)])
open(f'{d}/plain.zip', 'w').write(CSV)
open(f'{d}/plain.csv', 'w').write(CSV)
z('multi.zip', [('a.csv', CSV), ('b.csv', PRICE), ('upute.pdf', b'%PDF-1.4'), ('__MACOSX/._a.csv', b'x'), ('mapa/', b''), ('.DS_Store', b'x')])
z('multi2.zip', [('a.csv', CSV), ('c.csv', PRICE)])
inner = io.BytesIO()
with zipfile.ZipFile(inner, 'w') as f:
    f.writestr('katalog.csv', CSV)
z('nested-only.zip', [('unutra.zip', inner.getvalue())])
z('nested-mixed.zip', [('unutra.zip', inner.getvalue()), ('katalog.csv', CSV)])
z('many.zip', [(f'f{i}.csv', 'a') for i in range(1001)])
for name, bad in (('trav-dots.zip', '../izvan.csv'), ('trav-abs.zip', '/etc/izvan.csv'), ('trav-win.zip', 'C:\\izvan.csv')):
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, 'w', zipfile.ZIP_DEFLATED) as f:
        f.writestr(zipfile.ZipInfo('X' * len(bad)), CSV)
    open(f'{d}/{name}', 'wb').write(buf.getvalue().replace(b'X' * len(bad), bad.encode()))
info = zipfile.ZipInfo('veza.csv')
info.create_system = 3
info.external_attr = 0o120777 << 16
z('symlink.zip', [(info, '/etc/passwd')])
z('size.zip', [('katalog.csv', 'sku;name;cost;stock\n' + ''.join(f'CBC-TEST-K8777-{i:07d};Proizvod {i} s duljim nazivom za test;{i % 997}.25;{i % 13}\n' for i in range(1, 200001)))])
patch('size.zip', 'liar-small.zip', lambda r: declare(r, 1000))
comp = zipfile.ZipFile(f'{d}/size.zip').infolist()[0].compress_size
patch('size.zip', 'liar-ratio.zip', lambda r: declare(r, comp * 1100 + 2 * 1024 * 1024))
rnd = random.Random(7)
z('three.zip', [(f'{n}.csv', bytes(rnd.getrandbits(8) for _ in range(2 * 1024 * 1024))) for n in 'abc'])
patch('three.zip', 'liar-total.zip', lambda r: declare(r, 2100 * 1024 * 1024))


def encrypt(raw):
    loc, cen = headers(raw)
    for o in loc:
        raw[o + 6] |= 1
    for o in cen:
        raw[o + 8] |= 1


patch('fmt-csv.zip', 'encrypted.zip', encrypt)
raw = open(f'{d}/size.zip', 'rb').read()
open(f'{d}/truncated.zip', 'wb').write(raw[: len(raw) // 2])


def flip(r):
    o = headers(r)[0][0]
    o += 30 + struct.unpack('<H', r[o + 26:o + 28])[0] + struct.unpack('<H', r[o + 28:o + 30])[0] + 5000
    for i in range(o, o + 64):
        r[i] ^= 0x5A


patch('size.zip', 'damaged.zip', flip)


def crc(r):
    loc, cen = headers(r)
    for o in loc:
        r[o + 14:o + 18] = struct.pack('<I', 0x12345678)
    for o in cen:
        r[o + 16:o + 20] = struct.pack('<I', 0x12345678)


patch('fmt-csv.zip', 'crc.zip', crc)
z('empty-data.zip', [('slika.jpg', b'\xff\xd8'), ('upute.pdf', b'%PDF')])
# A large compressed catalog: 2,000,000 records, written as a stream.
with zipfile.ZipFile(f'{d}/big.zip', 'w', zipfile.ZIP_DEFLATED) as f:
    with f.open('katalog.csv', 'w', force_zip64=True) as out:
        out.write(b'sku;name;cost;stock\n')
        for start in range(1, 2000001, 10000):
            out.write(''.join(f'CBC-TEST-K8777-{i:07d};Proizvod {i} s duljim nazivom;{i % 997}.25;{i % 13}\n' for i in range(start, start + 10000)).encode())
PY

# ---------------------------------------------------------------- the test servers
cat > "$WORK/servers.py" <<'PY'
"""Isolated HTTP, FTP and SFTP servers on 127.0.0.1 for the plugin's tests; logs every request for a file."""
import asyncio, json, logging, os, sys, threading
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer

root, log, hp, fp, sp, keys = sys.argv[1:7]
lock = threading.Lock()


def note(proto, path):
    with lock, open(log, 'a') as f:
        f.write(json.dumps({'proto': proto, 'path': os.path.basename(path)}) + '\n')


class Http(SimpleHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        note('http', self.path)
        super().do_GET()


http = ThreadingHTTPServer(('127.0.0.1', int(hp)), partial(Http, directory=root))
threading.Thread(target=http.serve_forever, daemon=True).start()

ftp_ok = False
try:
    from pyftpdlib.authorizers import DummyAuthorizer
    from pyftpdlib.handlers import FTPHandler
    from pyftpdlib.servers import FTPServer

    logging.getLogger('pyftpdlib').setLevel(logging.ERROR)

    class Ftp(FTPHandler):
        def ftp_RETR(self, file):
            note('ftp', file)
            return super().ftp_RETR(file)

    auth = DummyAuthorizer()
    auth.add_user('cbc-k8777', 'Ftp-K8777-tajna', root, perm='elr')
    Ftp.authorizer = auth
    Ftp.masquerade_address = None
    ftp = FTPServer(('127.0.0.1', int(fp)), Ftp)
    threading.Thread(target=ftp.serve_forever, daemon=True).start()
    ftp_ok = True
except ImportError:
    pass

import asyncssh


class Ssh(asyncssh.SSHServer):
    def begin_auth(self, username):
        return True

    def password_auth_supported(self):
        return True

    def validate_password(self, username, password):
        return username == 'cbc-k8777' and password == 'Sftp-K8777-tajna'


class Files(asyncssh.SFTPServer):
    def __init__(self, chan):
        super().__init__(chan, chroot=root)

    def open(self, path, pflags, attrs):
        note('sftp', os.fsdecode(path))
        return super().open(path, pflags, attrs)


async def main():
    key = asyncssh.generate_private_key('ssh-ed25519')
    open(f'{keys}/host.fp', 'w').write(key.get_fingerprint('sha256'))
    await asyncssh.listen('127.0.0.1', int(sp), server_host_keys=[key], server_factory=Ssh, sftp_factory=Files)
    open(f'{keys}/ready', 'w').write('ftp' if ftp_ok else 'noftp')
    await asyncio.Future()

asyncio.run(main())
PY

free_port() { "$PY" -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])'; }

mkdir -p "$WORK/zips" "$WORK/root" "$WORK/keys"
"$PY" -I "$WORK/gen.py" "$WORK/zips" || { echo "FAIL  testne arhive nisu napravljene"; exit 1; }

if "$PY" -c 'import asyncssh' 2>/dev/null; then
	HTTP_PORT=$(free_port)
	FTP_PORT=$(free_port)
	SFTP_PORT=$(free_port)
	"$PY" -W ignore "$WORK/servers.py" "$WORK/root" "$WORK/server.log" "$HTTP_PORT" "$FTP_PORT" "$SFTP_PORT" "$WORK/keys" 2>>"$WORK/server.err" &
	PIDS+=($!)
	for _ in $(seq 1 50); do [ -f "$WORK/keys/ready" ] && break; sleep 0.2; done
	[ -f "$WORK/keys/ready" ] && SERVER=1
fi

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Import\Detector;
use ConnectByCode\Source\Archive;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Recent;

global $wpdb;

$work   = getenv( 'CBC_WORK' );
$zips   = "{$work}/zips";
$root   = "{$work}/root";
$server = '1' === getenv( 'CBC_SERVER' );
$ftp_on = $server && 'ftp' === trim( (string) @file_get_contents( "{$work}/keys/ready" ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
$ports  = array_map( 'intval', explode( ',', (string) getenv( 'CBC_PORTS' ) ) );
$also   = (string) getenv( 'CBC_ALSO' );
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
$drafts = array();
$ids    = array();
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once CBC_PATH . 'tests/admin-harness.php';

// The call limits (cbc_recent): the records as they are, to a file; at the end only this check's go back (tests/recent-guard.php).
require_once CBC_PATH . 'tests/recent-guard.php';
wp_cache_flush();
cbc_test_recent_start( "{$work}/recent.backup" );
$recent_end = array( 0, 'nije vraćeno' );
// SFTP fingerprints (cbc_host_keys) and their warnings: noted, back after (tests/recent-guard.php).
cbc_test_host_keys_start( "{$work}/host-keys.backup" );
$host_keys_end = 'nije vraćeno';

// Kept downloads of the test's sources (Recent), removed with them.
$kept_file = static fn( string $key ) => Certs::dir() . "/feed-{$key}.bin";
$keys      = array();

$clean = static function () use ( $wpdb, &$drafts, &$keys, $kept_file ): void {
	foreach ( array_keys( Profiles::all() ) as $id ) {
		if ( str_starts_with( (string) $id, 'test-k8777' ) ) {
			Profiles::delete( (string) $id );
		}
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE %s", 'test-k8777%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%K8777%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$drafts[] = substr( $name, strlen( '_transient_cbc_wizard_' ) );
	}
	foreach ( array_unique( array_filter( $drafts ) ) as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$draft = get_transient( 'cbc_wizard_' . $token );
		if ( is_array( $draft ) ) {
			Probe::forget( $token, $draft );
		}
	}
	array_map( static fn( $key ) => wp_delete_file( $kept_file( $key ) ), array_unique( $keys ) );
};
$restore = static function () use ( $work, &$recent_end, &$host_keys_end ): void {
	wp_cache_flush();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$host_keys_end = cbc_test_host_keys_end( "{$work}/host-keys.backup" );
};

if ( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( (string) $id, 'test-k8777' ) ) ) {
	if ( '1' !== getenv( 'CBC_RESET' ) ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
}

$fields = array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' );
// A supplier of one or more sources (source: transport, url or path, entry…), saved; its profile.
$supplier = static function ( string $id, array $sources, array $values = array() ) use ( $fields, &$keys ): Profile {
	$all = array();
	foreach ( $sources as $n => $s ) {
		$all[] = $s + array( 'id' => 0 === $n ? 'feed' : 'cijene', 'role' => 0 === $n ? 'catalog' : 'price_stock', 'fields' => 0 === $n ? $fields : array( 'sku' => 'sku', 'cost' => 'cost', 'stock' => 'stock' ), 'timeout' => 10 );
	}
	$vars    = array_fill_keys( array_keys( $values ), array( 'secret' => true ) );
	$profile = Profiles::save( array( 'id' => $id, 'name' => 'CBC test K8777 ' . $id, 'vars' => $vars, 'sources' => $all ), $values );
	foreach ( $profile->sources as $s ) {
		$keys[] = Recent::key( $s, $profile );
	}
	return $profile;
};
$staged = static fn( string $id ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$run    = static fn( string $id ) => ( new Fetcher() )->run( Profiles::get( $id ) );
$asked  = static function ( string $proto, string $file ) use ( $work ): int {
	$all = is_file( "{$work}/server.log" ) ? file( "{$work}/server.log", FILE_IGNORE_NEW_LINES ) : array();
	return count( array_filter( array_map( static fn( $l ) => json_decode( $l, true ), $all ), static fn( $e ) => $e['proto'] === $proto && $e['path'] === $file ) );
};
// A file put in place is newer than the last one served (the server's Last-Modified has whole seconds).
$served = 0;
$serve  = static function ( string $zip, string $as ) use ( $zips, $root, &$served ): void {
	copy( "{$zips}/{$zip}", "{$root}/{$as}" );
	touch( "{$root}/{$as}", time() + ( $served += 5 ) );
};

try {
	echo "== 1. Okruženje\n";
	$check( 'PHP ima ZipArchive (ekstenzija zip)', 'da', class_exists( ZipArchive::class ) ? 'da' : 'ne' );
	echo '      libzip ' . ( defined( 'ZipArchive::LIBZIP_VERSION' ) ? ZipArchive::LIBZIP_VERSION : '?' ) . '; deflate: ' . ( ZipArchive::isCompressionMethodSupported( ZipArchive::CM_DEFLATE, false ) ? 'da' : 'ne' ) . '; slobodno na disku temp mape: ' . size_format( (float) disk_free_space( get_temp_dir() ), 1 ) . "\n";
	$before_temps = $temps();

	echo "== 2. LOKALNO: formati, prepoznavanje po sadržaju, više datoteka (Fetcher, lokalna datoteka)\n";
	foreach ( array( 'xml', 'json', 'csv', 'txt' ) as $ext ) {
		$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/fmt-{$ext}.zip" ) ) );
		$r = $run( 'test-k8777-fmt' )[0];
		$check( "ZIP s {$ext} datotekom: cijela kroz postojeći čitač u staging", 'ok/50/50', $r['status'] . ( 'ok' !== $r['status'] ? ' ' . $r['message'] : '' ) . '/' . $r['records'] . '/' . $staged( 'test-k8777-fmt' ) );
	}
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/feed.xml" ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'ZIP nazvan feed.xml prepoznat po sadržaju', 'ok/50', $r['status'] . '/' . $r['records'] );
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/plain.zip" ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'obični CSV nazvan .zip čita se kao CSV (nije arhiva)', 'ok/50', $r['status'] . '/' . $r['records'] );
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/plain.csv" ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'nekomprimirani izvor radi kao dosad', 'ok/50', $r['status'] . '/' . $r['records'] );

	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/multi.zip" ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'više datoteka bez odabira: ne bira prvu, traži odabir i navodi samo podatkovne datoteke', 'failed/da/da', $r['status'] . '/' . $has( $r['message'], '(a.csv, b.csv). Odaberi' ) . '/' . $has( $r['message'], 'a.csv' ) );
	$check( 'staging nakon neodabrane datoteke ostaje (zadnji valjani podaci)', '50', $staged( 'test-k8777-fmt' ) );
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/multi.zip", 'entry' => 'b.csv', 'fields' => array( 'sku' => 'sku', 'cost' => 'cost', 'stock' => 'stock' ) ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'odabrana datoteka b.csv (zapamćena u izvoru)', 'ok/50/b.csv', $r['status'] . '/' . $r['records'] . '/' . Profiles::get( 'test-k8777-fmt' )->sources[0]['entry'] );
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/multi2.zip", 'entry' => 'b.csv', 'fields' => array( 'sku' => 'sku', 'cost' => 'cost', 'stock' => 'stock' ) ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'odabrana datoteka više ne postoji: jasna greška s popisom, staging ostaje', 'failed/da/50', $r['status'] . '/' . $has( $r['message'], 'Datoteka „b.csv” više nije u ZIP arhivi izvora (u arhivi: a.csv, c.csv)' ) . '/' . $staged( 'test-k8777-fmt' ) );
	$supplier( 'test-k8777-fmt', array( array( 'transport' => 'file', 'path' => "{$zips}/nested-mixed.zip" ) ) );
	$r = $run( 'test-k8777-fmt' )[0];
	$check( 'arhiva u arhivi se ne nudi ni ne raspakirava; jedina podatkovna datoteka odabrana', 'ok/50', $r['status'] . '/' . $r['records'] );
	Profiles::delete( 'test-k8777-fmt' );

	echo "== 3. LOKALNO: sigurnosna ograničenja i oštećene arhive\n";
	$attack = array(
		'nested-only.zip'  => 'ugniježđene arhive se ne raspakiravaju',
		'many.zip'         => 'dopušteno je najviše 1000',
		'trav-dots.zip'    => 'nesigurnu putanju',
		'trav-abs.zip'     => 'nesigurnu putanju',
		'trav-win.zip'     => 'nesigurnu putanju',
		'symlink.zip'      => 'simboličku poveznicu',
		'encrypted.zip'    => 'šifrirana',
		'liar-total.zip'   => 'sigurnosnog ograničenja od 4 GB',
		'liar-ratio.zip'   => 'moguća ZIP bomba',
		'liar-small.zip'   => 'od veličine koju arhiva najavljuje',
		'truncated.zip'    => 'oštećena ili nepotpuna',
		'damaged.zip'      => 'Arhiva nije raspakirana',
		'crc.zip'          => 'kontrolnom zbroju',
		'empty-data.zip'   => 'nema podatkovnu datoteku',
	);
	foreach ( $attack as $zip => $words ) {
		$t = $temps();
		$r = Archive::open( File::open( "{$zips}/{$zip}" ), array( 'entry' => '' ) );
		$check( "{$zip}: odbijeno s razlogom, bez ostataka", 'failed/da/' . $t, $r->status . '/' . $has( $r->error, $words ) . '/' . $temps() );
	}
	$check( 'izvorne datoteke operatera nisu obrisane', 'da', is_file( "{$zips}/crc.zip" ) && is_file( "{$zips}/truncated.zip" ) ? 'da' : 'ne' );

	echo "== 4. LOKALNO: veliki komprimirani katalog (streaming)\n";
	if ( function_exists( 'memory_reset_peak_usage' ) ) {
		memory_reset_peak_usage();
	}
	$m0 = memory_get_usage();
	$t  = microtime( true );
	$r  = Archive::open( File::open( "{$zips}/big.zip" ), array( 'entry' => '' ) );
	$tu = microtime( true ) - $t;
	$n  = 0;
	foreach ( Readers::make( 'csv' )->records( $r->file, array( 'record' => '', 'format' => 'csv', 'encoding' => 'auto', 'delimiter' => '' ) ) as $node ) {
		++$n;
	}
	$peak = ( memory_get_peak_usage() - $m0 ) / MB_IN_BYTES;
	printf( "      %s ZIP → %s raspakirano za %.1f s; 2.000.000 zapisa pročitano za ukupno %.1f s; vrh memorije +%.1f MB\n", size_format( filesize( "{$zips}/big.zip" ), 1 ), size_format( filesize( $r->file ), 1 ), $tu, microtime( true ) - $t, $peak );
	$check( 'veliki ZIP: svi zapisi, memorija ispod 16 MB', '2000000/da', $n . '/' . ( $peak < 16 ? 'da' : round( $peak ) . ' MB' ) );
	$r->cleanup();
	$check( 'raspakirana datoteka obrisana nakon čitanja', 'ne', is_file( $r->file ) ? 'da' : 'ne' );

	echo "== 5. ALSO: stvarne lokalne ZIP datoteke kroz probu (bez poziva dobavljaču)\n";
	$want = array( 'cnet-product-en.txt.zip' => 11215, 'cnet-resource-en.txt.zip' => 253135, 'cnet-text-en.txt.zip' => 7274 );
	wp_set_current_user( $admin );
	foreach ( $want as $zip => $count ) {
		if ( ! is_readable( "{$also}/{$zip}" ) ) {
			$skip( "ALSO {$zip}: datoteka nije u {$also}" );
			continue;
		}
		// Only a copy is read: the user's own files are never handed to the plugin.
		copy( "{$also}/{$zip}", "{$work}/{$zip}" );
		$t        = microtime( true );
		$token    = Probe::start( array( 'id' => 'test-k8777-also', 'name' => 'CBC test K8777 ALSO', 'vars' => array(), 'sources' => array( array( 'id' => 'feed', 'transport' => 'file', 'path' => "{$work}/{$zip}", 'fields' => array() ) ) ), array(), true, array( 'built' => array( 'feed' ) ) );
		$drafts[] = $token;
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$found = (array) ( $draft['probe']['sources']['feed'] ?? array() );
		printf( "      %s: %s, %d ključeva, %.1f s\n", $zip, strtoupper( (string) ( $found['format'] ?? '-' ) ), count( (array) ( $found['fields'] ?? array() ) ), microtime( true ) - $t );
		$check( "ALSO {$zip}: proba (raspakiravanje + potpuna analiza)", "done/{$count}", ( $draft['probe']['status'] ?? '-' ) . ( 'done' !== ( $draft['probe']['status'] ?? '' ) ? ' ' . ( $draft['probe']['message'] ?? '' ) : '' ) . '/' . ( $found['records'] ?? '-' ) );
		Probe::forget( $token, $draft );
		$check( "ALSO {$zip}: kopija koju je proba čitala nije obrisana (plugin ne briše tuđe datoteke)", 'da', is_file( "{$work}/{$zip}" ) ? 'da' : 'ne' );
	}

	if ( ! $server ) {
		$skip( 'INTEGRACIJA HTTP/FTP/SFTP + ZIP: treba Python s asyncssh (CBC_SFTP_PYTHON)' );
	} else {
		[ $http, $ftp, $sftp ] = $ports;
		$fp = trim( (string) file_get_contents( "{$work}/keys/host.fp" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		echo "== 6. INTEGRACIJA: HTTP, FTP i SFTP + ZIP (lokalni poslužitelji)\n";
		$serve( 'fmt-csv.zip', 'katalog.zip' );
		$by = array(
			'http' => array( array( 'transport' => 'http', 'url' => '{url}' ), array( 'url' => "http://localhost:{$http}/katalog.zip" ) ),
			'ftp'  => array( array( 'transport' => 'ftp', 'url' => '{url}', 'auth' => array( 'type' => 'basic', 'user' => 'cbc-k8777', 'pass' => '{pass}' ) ), array( 'url' => "ftp://localhost:{$ftp}/katalog.zip", 'pass' => 'Ftp-K8777-tajna' ) ),
			'sftp' => array( array( 'transport' => 'sftp', 'url' => '{url}', 'host_key' => $fp, 'auth' => array( 'type' => 'basic', 'user' => 'cbc-k8777', 'pass' => '{pass}' ) ), array( 'url' => "sftp://localhost:{$sftp}/katalog.zip", 'pass' => 'Sftp-K8777-tajna' ) ),
		);
		foreach ( $by as $proto => [ $source, $values ] ) {
			if ( 'ftp' === $proto && ! $ftp_on ) {
				$skip( 'FTP + ZIP: Python paket pyftpdlib nije instaliran' );
				continue;
			}
			$profile = $supplier( "test-k8777-{$proto}", array( $source ), $values );
			$r       = $run( "test-k8777-{$proto}" )[0];
			$kept    = Recent::kept( Recent::key( $profile->sources[0], $profile ), 0 );
			$check( strtoupper( $proto ) . ' + ZIP: jedno preuzimanje, staging, zadržana kopija je sama arhiva', 'ok/50/1/da', $r['status'] . ( 'ok' !== $r['status'] ? ' ' . $r['message'] : '' ) . '/' . $staged( "test-k8777-{$proto}" ) . '/' . $asked( $proto, 'katalog.zip' ) . '/' . ( $kept && md5_file( $kept->file ) === md5_file( "{$root}/katalog.zip" ) ? 'da' : 'ne' ) );
			$kept && $kept->cleanup();
			Profiles::delete( "test-k8777-{$proto}" );
		}

		echo "== 7. INTEGRACIJA: više izvora iz istog preuzimanja (Fetcher)\n";
		$serve( 'multi.zip', 'shared.zip' );
		$supplier( 'test-k8777-shared', array( array( 'transport' => 'http', 'url' => '{url}', 'entry' => 'a.csv', 'min_interval' => 600 ), array( 'transport' => 'http', 'url' => '{url}', 'entry' => 'b.csv', 'min_interval' => 600 ) ), array( 'url' => "http://localhost:{$http}/shared.zip" ) );
		$res = $run( 'test-k8777-shared' );
		$check( 'dva izvora (a.csv i b.csv) iz jedne arhive: oba pročitana u staging, jedan mrežni zahtjev', 'ok/ok/50/50/50/1', $res[0]['status'] . '/' . $res[1]['status'] . ( 'ok' !== $res[1]['status'] ? ' ' . $res[1]['message'] : '' ) . '/' . $res[0]['records'] . '/' . $res[1]['records'] . '/' . $staged( 'test-k8777-shared' ) . '/' . $asked( 'http', 'shared.zip' ) );
		$res = $run( 'test-k8777-shared' );
		$check( 'odmah sljedeći ciklus: oba čekaju min_interval, bez zahtjeva i bez ponovnog čitanja', 'skipped/skipped/1', $res[0]['status'] . '/' . $res[1]['status'] . '/' . $asked( 'http', 'shared.zip' ) );
		$data = Profiles::all()['test-k8777-shared'];
		$data['sources'][0]['entry'] = 'b.csv';
		$data['sources'][0]['fields'] = array( 'sku' => 'sku', 'cost' => 'cost', 'stock' => 'stock', 'name' => 'sku' );
		Profiles::save( $data );
		$res = $run( 'test-k8777-shared' );
		$check( 'promjena odabrane datoteke unutar intervala: lokalno iz zadržane arhive, bez zahtjeva', 'ok/1', $res[0]['status'] . ( 'ok' !== $res[0]['status'] ? ' ' . $res[0]['message'] : '' ) . '/' . $asked( 'http', 'shared.zip' ) );

		echo "== 8. INTEGRACIJA: zadnja valjana kopija (Fetcher)\n";
		$serve( 'fmt-csv.zip', 'keep.zip' );
		$profile = $supplier( 'test-k8777-keep', array( array( 'transport' => 'http', 'url' => '{url}' ) ), array( 'url' => "http://localhost:{$http}/keep.zip" ) );
		$key     = Recent::key( $profile->sources[0], $profile );
		$run( 'test-k8777-keep' );
		$good = md5_file( "{$root}/keep.zip" );
		foreach ( array( 'truncated.zip' => 'oštećena ili nepotpuna', 'trav-dots.zip' => 'nesigurnu putanju', 'liar-small.zip' => 'od veličine koju arhiva najavljuje' ) as $bad => $words ) {
			$serve( $bad, 'keep.zip' );
			$r    = $run( 'test-k8777-keep' )[0];
			$kept = Recent::kept( $key, 0 );
			$check( "{$bad} na mjestu valjane arhive: izvor blokiran, staging i zadržana kopija ostaju", 'failed/da/50/da/da', $r['status'] . '/' . $has( $r['message'], $words ) . '/' . $staged( 'test-k8777-keep' ) . '/' . ( $kept && md5_file( $kept->file ) === $good ? 'da' : 'ne' ) . '/' . ( 'fetch_failed' === ( Profiles::state( 'test-k8777-keep' )['sources']['feed']['blocked'] ?? '' ) ? 'da' : 'ne' ) );
			$kept && $kept->cleanup();
		}

		echo "== 9. INTEGRACIJA: čarobnjak, odabir datoteke i dijeljenje preuzimanja (Probe)\n";
		$serve( 'multi.zip', 'wizard.zip' );
		wp_set_current_user( $admin );
		$token    = Probe::start( array( 'id' => 'test-k8777-wiz', 'name' => 'CBC test K8777 nacrt', 'vars' => array( 'url' => array( 'secret' => true ) ), 'sources' => array( array( 'id' => 'feed', 'transport' => 'http', 'url' => '{url}', 'min_interval' => 600, 'fields' => array() ) ) ), array( 'url' => "http://localhost:{$http}/wizard.zip" ), true, array( 'built' => array( 'feed' ) ) );
		$drafts[] = $token;
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$html  = Source_Edit::list_html( $draft );
		$check( 'proba arhive s više datoteka: traži odabir, nudi točno a.csv i b.csv', 'failed/a.csv,b.csv/da', $draft['probe']['status'] . '/' . implode( ',', (array) ( $draft['entries']['feed'] ?? array() ) ) . '/' . ( str_contains( $html, 'data-source-entry' ) && str_contains( $html, 'data-source-action="entry"' ) ? 'da' : 'ne' ) );
		$r = cbc_test_call( array( Source_Edit::class, 'entry' ), array( 'token' => $token, 'id' => 'feed', 'entry' => 'upute.pdf' ), $admin, true );
		$check( 'odabir datoteke koje nema na popisu odbijen', '400', $r['status'] );
		$r = cbc_test_call( array( Source_Edit::class, 'entry' ), array( 'token' => $token, 'id' => 'feed', 'entry' => 'a.csv' ), $admin, true );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'odabrano a.csv: analiza iz već preuzete arhive, bez novog zahtjeva', '200/done/50/a.csv/1', $r['status'] . '/' . $draft['probe']['status'] . ( 'done' !== $draft['probe']['status'] ? ' ' . $draft['probe']['message'] : '' ) . '/' . ( $draft['probe']['sources']['feed']['records'] ?? '-' ) . '/' . ( $draft['profile']['sources'][0]['entry'] ?? '-' ) . '/' . $asked( 'http', 'wizard.zip' ) );
		$r     = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'token' => $token, 'id' => '', 'values' => array( 'name' => 'Cijene', 'transport' => 'http', 'url' => "http://localhost:{$http}/wizard.zip", 'entry' => 'b.csv', 'format' => '' ) ), $admin, true );
		$added = (string) ( $r['json']['data']['id'] ?? '' );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'drugi izvor iste adrese (b.csv): iz istog preuzimanja, bez novog zahtjeva', "200/done/50/1", $r['status'] . '/' . $draft['probe']['status'] . ( 'done' !== $draft['probe']['status'] ? ' ' . $draft['probe']['message'] : '' ) . '/' . ( $draft['probe']['sources'][ $added ]['records'] ?? '-' ) . '/' . $asked( 'http', 'wizard.zip' ) );
		$check( 'popis izvora označava ZIP', 'da', str_contains( Source_Edit::list_html( $draft ), 'ZIP · CSV' ) ? 'da' : 'ne' );
		$r = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'token' => $token, 'id' => $added, 'values' => array( 'transport' => 'http', 'url' => '', 'entry' => 'a.csv', 'format' => '' ) ), $admin, true );
		cbc_test_probe( $token );
		$draft = Probe::load( $token );
		$check( 'uređivanje izvora: druga datoteka iste arhive bez novog preuzimanja', '200/done/a.csv/1', $r['status'] . '/' . $draft['probe']['status'] . '/' . ( array_column( $draft['profile']['sources'], 'entry', 'id' )[ $added ] ?? '-' ) . '/' . $asked( 'http', 'wizard.zip' ) );
		$check( 'zadržana kopija nakon probe je arhiva (prvi uvoz kreće iz nje)', 'da', ( static function () use ( $draft, $root ) {
			$p    = Probe::profile( $draft );
			$kept = Recent::kept( Recent::key( $p->sources[0], $p ), 0 );
			$same = $kept && md5_file( $kept->file ) === md5_file( "{$root}/wizard.zip" );
			$kept && $kept->cleanup();
			return $same ? 'da' : 'ne';
		} )() );
		$keys[] = Recent::key( Probe::profile( $draft )->sources[0], Probe::profile( $draft ) );
	}

	echo "== 10. Pravi dobavljači (samo čitanje)\n";
	$stale = array();
	foreach ( Profiles::all() as $id => $data ) {
		if ( ! str_starts_with( (string) $id, 'test-' ) && ( $p = Profiles::get( (string) $id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found
			$stale = array_merge( $stale, preg_filter( '/^/', "{$id}:", Fetcher::stale( $p ) ) );
		}
	}
	$check( 'polje entry bez odabira ne mijenja hash mapiranja (nije uzrok nove obrade)', Fetcher::mapping( array( 'id' => 'x', 'format' => '' ) ), Fetcher::mapping( array( 'id' => 'x', 'entry' => '', 'format' => '', 'host_key' => 'SHA256:x' ) ) );
	echo '      izvori pravih dobavljača koji će jednom lokalno ponovno obraditi zadržanu kopiju (bez poziva): ' . ( implode( ', ', $stale ) ?: 'nijedan' ) . "\n";
} finally {
	$clean();
	$restore();
	echo "      uklonjeno: dobavljači test-k8777-*, staging, nacrti, zadržane kopije testa; vraćeni samo zapisi ograničenja poziva ove provjere\n";
}

$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
$check( 'cbc_host_keys i upozorenja host_key vraćeni kako su bili (iz baze)', 'ok', $host_keys_end );
$check( 'privremene datoteke cbc-feed* nisu ostale', (string) $before_temps, (string) $temps() );
$check( 'PHP log bez novih zapisa', (string) $lines, (string) ( is_file( $log ) ? count( file( $log ) ) : 0 ) );

file_put_contents( "{$work}/result", "{$ok} {$fail} {$skips}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

cd "$WP_ROOT" || exit 2
CBC_RESET=$RESET CBC_WORK="$WORK" CBC_SERVER=$SERVER CBC_PORTS="${HTTP_PORT:-0},${FTP_PORT:-0},${SFTP_PORT:-0}" CBC_ALSO="$ALSO" CBC_PHP_LOG="$(cd "$WP_ROOT/../.." && pwd)/logs/php/error.log" wp eval-file "$WORK/check.php"
read -r OK FAIL SKIPS < "$WORK/result" 2>/dev/null || { echo "FAIL  provjera se nije izvršila do kraja"; exit 1; }

if [ "$FAIL" -eq 0 ] && [ "$SKIPS" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO ili NEPOTPUNO: $OK OK, $FAIL FAIL, $SKIPS preskočeno ($(( $(date +%s) - STARTED )) s)"
exit 1
