#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.3 (završna optimizacija dohvata i analize izvora): XML, JSON i CSV od
# 300–400 MB preuzimaju se i analiziraju u cijelosti u pozadini, svaki zadatak nastavlja od kursora
# (bez ponovnog parsiranja početka), uz ograničenu memoriju; JSON se čita u dijelovima (bez granice od
# 50 MB); čitači daju iste zapise kao prethodna implementacija; prekinuto preuzimanje nastavlja se od
# zadnjeg bajta gdje je to sigurno (HTTP Range/If-Range, FTP REST), inače kreće ispočetka, nikad ne
# spaja dvije verzije i poštuje ograničenje poziva; proces koji hosting prekine nastavlja se, isti
# posao ne radi dvaput, zadaci koji se ne pokreću daju jasnu grešku; privremene datoteke se brišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-3.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-3.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog stvarnog
# dobavljača: feedove (šifre CBC-TEST-K8773-*) poslužuju lokalni `php -S` (HTTP s Range/If-Range,
# prekidi, promjena datoteke) i mali FTP poslužitelj u Pythonu (ako python3 postoji). Nacrti,
# dobavljači test-k8773-*, staging, log, zapisi poziva i zadržane kopije (u privremenoj mapi testa)
# uklanjaju se na kraju; proizvodi i veze pravih dobavljača i nacrti korisnika uspoređuju se prije i
# poslije. Treba oko 2,5 GB slobodnog prostora u privremenoj mapi i nekoliko minuta. Usporedba s
# prethodnom implementacijom čita njezine čitače iz gita (commit 05fc4e0), ako je dostupan.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0
ONLY=""

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		--only=9) ONLY=9 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset, --only=9)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak8773)"
PORT=10488
FTP_PORT=10489
STARTED=$(date +%s)
mkdir -p "$WORK/www" "$WORK/flags" "$WORK/ftp" "$WORK/old"

# The previous readers (before 8.7.7.3), for the comparison: same nodes, another namespace.
OLD=0
if git -C "$PLUGIN" cat-file -e 05fc4e0 2>/dev/null; then
	for f in xml json csv; do
		git -C "$PLUGIN" show "05fc4e0:includes/Reader/class-$f.php" | sed -e 's/^namespace ConnectByCode\\Reader;/namespace ConnectByCode\\OldReader; use ConnectByCode\\Reader\\Xml_Node; use ConnectByCode\\Reader\\Array_Node; use ConnectByCode\\Reader\\Path;/' -e 's/ implements Reader_Interface//' > "$WORK/old/$f.php"
	done
	OLD=1
fi

# HTTP: files in www/ with Content-Length, Last-Modified and ranges (206 only while If-Range matches).
# The first part of the path is a mode: cut (the first answer stops at 40 %), norange (no ranges, cut
# once), nolm (no Last-Modified, cut once), change (cut once, then another file), liar (cut once, then
# one 206 with a wrong Content-Range), slow (4 MB/s), broken (another, broken file while its flag is set).
cat > "$WORK/router.php" <<'ROUTER'
<?php
$parts = explode( '/', trim( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ), '/' ) );
$mode  = count( $parts ) > 1 ? $parts[0] : 'plain';
$name  = basename( end( $parts ) );
$range = (string) ( $_SERVER['HTTP_RANGE'] ?? '' );
$if    = (string) ( $_SERVER['HTTP_IF_RANGE'] ?? '' );
file_put_contents( __DIR__ . '/hits.log', "{$mode}/{$name}|{$range}|{$if}\n", FILE_APPEND );
set_time_limit( 0 );
while ( ob_get_level() ) {
	ob_end_flush();
}
$flag  = __DIR__ . "/flags/{$mode}-{$name}";
$first = ! is_file( $flag );
touch( $flag );
$file = __DIR__ . '/www/' . $name;
if ( ( 'change' === $mode && ! $first ) || ( 'broken' === $mode && is_file( __DIR__ . '/flags/use-broken' ) ) ) {
	$file = __DIR__ . '/www/' . ( 'change' === $mode ? 'changed-' : 'broken-' ) . $name;
}
if ( ! is_file( $file ) ) {
	http_response_code( 404 );
	exit;
}
clearstatcache();
$size = filesize( $file );
$lm   = gmdate( 'D, d M Y H:i:s', filemtime( $file ) ) . ' GMT';
$from = 0;
if ( 'norange' !== $mode && preg_match( '/^bytes=(\d+)-$/', $range, $m ) && ( '' === $if || $if === $lm ) ) {
	$from = (int) $m[1];
	http_response_code( 206 );
	if ( 'liar' === $mode && ! is_file( "{$flag}.lied" ) ) {
		touch( "{$flag}.lied" );
		header( 'Content-Range: bytes 0-' . ( $size - 1 ) . "/{$size}" );
	} else {
		header( "Content-Range: bytes {$from}-" . ( $size - 1 ) . "/{$size}" );
	}
}
header( 'Content-Type: application/octet-stream' );
'nolm' !== $mode && header( 'Last-Modified: ' . $lm );
'norange' !== $mode && header( 'Accept-Ranges: bytes' );
header( 'Content-Length: ' . ( $size - $from ) );
$stop = $first && in_array( $mode, array( 'cut', 'norange', 'nolm', 'change', 'liar' ), true ) ? (int) ( 0.4 * $size ) : $size;
$in   = fopen( $file, 'rb' );
fseek( $in, $from );
for ( $at = $from; $at < $stop && ! feof( $in ); ) {
	$piece = fread( $in, min( 'slow' === $mode ? 262144 : 1048576, $stop - $at ) );
	echo $piece;
	flush();
	$at += strlen( $piece );
	'slow' === $mode && usleep( 62500 );
}
ROUTER
: > "$WORK/hits.log"
: > "$WORK/ftphits.log"

for p in "$PORT" "$FTP_PORT"; do
	if lsof -iTCP:"$p" -sTCP:LISTEN >/dev/null 2>&1; then
		echo "FAIL  port $p je zauzet" >&2
		exit 2
	fi
done
php -S "localhost:$PORT" "$WORK/router.php" >/dev/null 2>&1 &
SERVER=$!
FTPD=""
FTP=0
if command -v python3 >/dev/null 2>&1; then
	cat > "$WORK/ftpd.py" <<'FTPD'
# Minimal FTP server: passive mode, SIZE, MDTM, REST, RETR. Folders are modes: /cut/<f> stops the
# first RETR at 40 %; /change/<f> does too, and is another file (other MDTM and content) after that.
import os, socket, socketserver, sys, threading, time
ROOT, PORT = sys.argv[1], int(sys.argv[2])
lock = threading.Lock()
seen = set()
class H(socketserver.StreamRequestHandler):
    def send(self, line): self.wfile.write((line + "\r\n").encode()); self.wfile.flush()
    def handle(self):
        self.send("220 test")
        cwd, rest, pasv = "", 0, None
        while True:
            line = self.rfile.readline().decode(errors="replace").strip()
            if not line: return
            cmd, _, arg = line.partition(" ")
            cmd = cmd.upper()
            key = lambda name: cwd + "/" + name
            def path(name):
                return os.path.join(ROOT, ("changed-" if cwd == "change" and key(name) in seen else "") + name)
            if cmd == "USER": self.send("331 pass")
            elif cmd == "PASS": self.send("230 ok")
            elif cmd == "PWD": self.send('257 "/"')
            elif cmd == "CWD": cwd = arg.strip("/"); self.send("250 ok")
            elif cmd == "TYPE": self.send("200 ok")
            elif cmd in ("EPSV", "PASV"):
                pasv = socket.socket(); pasv.bind(("127.0.0.1", 0)); pasv.listen(1)
                p = pasv.getsockname()[1]
                self.send("229 Entering Extended Passive Mode (|||%d|)" % p if cmd == "EPSV" else "227 Entering Passive Mode (127,0,0,1,%d,%d)" % (p // 256, p % 256))
            elif cmd == "SIZE":
                f = path(arg)
                self.send("213 %d" % os.path.getsize(f) if os.path.isfile(f) else "550 no")
            elif cmd == "MDTM":
                f = path(arg)
                self.send("213 " + time.strftime("%Y%m%d%H%M%S", time.gmtime(os.path.getmtime(f))) if os.path.isfile(f) else "550 no")
            elif cmd == "REST": rest = int(arg); self.send("350 ok")
            elif cmd == "RETR":
                f = path(arg)
                with lock:
                    open(os.path.join(ROOT, "..", "ftphits.log"), "a").write("%s|%d\n" % (key(arg), rest))
                    first = key(arg) not in seen
                    seen.add(key(arg))
                if not os.path.isfile(f): self.send("550 no"); continue
                self.send("150 data")
                conn, _ = pasv.accept()
                size = os.path.getsize(f)
                stop = int(size * 0.4) if first and cwd in ("cut", "change") else size
                with open(f, "rb") as h:
                    h.seek(rest); left = stop - rest
                    while left > 0:
                        b = h.read(min(1 << 20, left))
                        if not b: break
                        conn.sendall(b); left -= len(b)
                conn.close(); pasv.close(); rest = 0
                self.send("226 done" if stop == size else "426 aborted")
            elif cmd == "QUIT": self.send("221 bye"); return
            else: self.send("502 no")
class T(socketserver.ThreadingTCPServer): allow_reuse_address = True; daemon_threads = True
T(("127.0.0.1", PORT), H).serve_forever()
FTPD
	python3 "$WORK/ftpd.py" "$WORK/ftp" "$FTP_PORT" >/dev/null 2>&1 &
	FTPD=$!
	FTP=1
fi
trap 'kill $SERVER $FTPD ${PINGER:-} 2>/dev/null; wait $SERVER $FTPD ${PINGER:-} 2>/dev/null; rm -rf "$WORK"' EXIT
sleep 1

# The shop's front page answered during the run (loopback, same machine): before, then all the time.
SHOP="$(cd "$WP_ROOT" && wp option get home 2>/dev/null)/"
ping_shop() { curl -s -o /dev/null -w '%{time_total}\n' --max-time 30 "$SHOP"; }
for _ in 1 2 3 4 5 6 7 8 9 10; do ping_shop >> "$WORK/base.times"; done
( while :; do ping_shop >> "$WORK/load.times"; sleep 0.5; done ) &
PINGER=$!

# One task of a probe in its own process (as Action Scheduler runs it, so it can be killed), or one
# reader benchmark: the new reader with its cursor, or the previous one skipping what it had read.
cat > "$WORK/sub.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Reader\Readers;

require_once CBC_PATH . 'tests/private-dir.php';

if ( 'handle' === $args[0] ) {
	cbc_test_private_dir( $args[1] . '/private' );
	ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed
	set_time_limit( (int) $args[3] );
	Probe::handle( $args[2] );
	exit;
}

[ , $impl, $file, $format, $record, $slice, $old ] = $args;

if ( 'old' === $impl ) {
	require "{$old}/{$format}.php";
	$class  = 'ConnectByCode\\OldReader\\' . ucfirst( $format );
	$reader = new $class();
} else {
	$reader = Readers::make( $format );
}

$time   = microtime( true );
$tasks  = 0;
$read   = 0;
$parsed = 0;
$from   = array();
$hash   = hash_init( 'md5' );
$error  = '';

try {
	do {
		++$tasks;
		$start = microtime( true );
		$skip  = $read;
		$more  = false;

		foreach ( 'old' === $impl ? $reader->records( $file, array( 'record' => $record ) ) : $reader->records( $file, array( 'record' => $record ), $from ) as $cursor => $node ) {
			++$parsed;

			if ( 'old' === $impl && $skip-- > 0 ) {
				continue;
			}

			hash_update( $hash, serialize( $node->leaves() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

			if ( 0 === ++$read % 200 && microtime( true ) - $start >= (float) $slice ) {
				$from = $cursor;
				$more = true;
				break;
			}
		}
	} while ( $more );
} catch ( \Throwable $e ) {
	$error = $e->getMessage();
}

echo wp_json_encode( array( 'seconds' => round( microtime( true ) - $time, 1 ), 'tasks' => $tasks, 'records' => $read, 'parsed' => $parsed, 'peak' => memory_get_peak_usage(), 'hash' => hash_final( $hash ), 'error' => $error ) );
PHP

cat > "$WORK/k8773.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Budget;

global $wpdb;

[ $work, $port, $ftp_port, $reset, $ftp_on, $old_on, $wp_bin, $only ] = $args + array( 7 => '' );

require_once CBC_PATH . 'tests/admin-harness.php';
require_once CBC_PATH . 'tests/private-dir.php';
cbc_test_private_dir( "{$work}/private" );
require_once ABSPATH . 'wp-admin/includes/file.php';

// A host's usual memory limit, so the task's memory budget (Budget, 70 %) holds as on a shop.
ini_set( 'memory_limit', '256M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed

$links = $wpdb->prefix . 'cbc_links';
$base  = "http://localhost:{$port}/";
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$measure = static fn( string $what, array $m ) => printf( "      MJERENJE %s: %s\n", $what, implode( ', ', array_map( static fn( $k, $v ) => "{$k} {$v}", array_keys( $m ), $m ) ) );
$admin   = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$mb      = static fn( int $bytes ) => number_format( $bytes / MB_IN_BYTES, 1, ',', '.' ) . ' MB';
$yn      = static fn( $v ) => $v ? 'da' : 'ne';
// The server's log: mode/name|Range|If-Range per request.
$hits    = static fn( string $what ) => array_values( array_filter( array_map( static fn( $l ) => explode( '|', $l ), file( "{$work}/hits.log", FILE_IGNORE_NEW_LINES ) ?: array() ), static fn( $h ) => $h[0] === $what ) );
$real    = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ), count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
// Drafts of users that outlive the run (one that expires meanwhile is removed by WordPress, not changed).
$horizon         = time() + HOUR_IN_SECONDS;
$drafts_of_users = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT d.option_name, d.option_value FROM {$wpdb->options} d JOIN {$wpdb->options} t ON t.option_name = CONCAT( '_transient_timeout_', SUBSTRING( d.option_name, 12 ) ) WHERE d.option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND d.option_value NOT LIKE '%test-k8773%' AND CAST( t.option_value AS UNSIGNED ) > {$horizon} ORDER BY d.option_name", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$ours    = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k8773-' ) ) );
$tokens  = array();
$keys    = array();
$temps   = array();

// A custom supplier of one source as the wizard builds it (Source_Edit through Wizard::start()).
$source = static fn( string $path, array $more = array() ) => array_merge(
	array(
		'id'           => 'feed',
		'name'         => '',
		'role'         => 'catalog',
		'transport'    => 'http',
		'url'          => $base . $path,
		'auth'         => array(),
		'min_interval' => 0,
		'timeout'      => 30,
		'format'       => '',
		'record'       => '',
	),
	$more
);
$profile = static fn( string $id, array $sources ) => array( 'id' => $id, 'name' => 'CBC test K8773 ' . $id, 'vars' => array(), 'sources' => $sources );
$start   = static function ( array $data ) use ( $admin, &$tokens, &$keys ): string {
	wp_set_current_user( $admin );
	$token    = Probe::start( $data, array(), true, array( 'built' => array_column( $data['sources'], 'id' ) ) );
	$tokens[] = $token;
	$p        = Profile::from_array( array_merge( $data, array( 'sources' => array_map( static fn( $s ) => $s + array( 'fields' => array( 'sku' => '-' ) ), $data['sources'] ) ) ) );

	foreach ( $p->sources as $s ) {
		$keys[] = Recent::key( $s, $p );
	}

	return $token;
};
// Read fresh: another process (a task in its own process) may have changed it since.
$draft  = static fn( string $token ) => wp_cache_flush() ? (array) get_transient( Probe::DRAFT . $token ) : array();
$view   = static fn( string $token ) => wp_cache_flush() ? Progress::view( Probe::progress_key( $token ) ) : array();
$key_of = static function ( string $token ) use ( $draft ): string {
	$data = $draft( $token )['profile'];
	$p    = Profile::from_array( array_merge( $data, array( 'sources' => array_map( static fn( $s ) => $s + array( 'fields' => array( 'sku' => '-' ) ), $data['sources'] ) ) ) );

	return Recent::key( $p->sources[0], $p );
};
$kept = static function ( string $key ): string {
	$copy = Recent::kept( $key, 0 );
	$md5  = $copy ? md5_file( $copy->file ) : '';
	$copy && $copy->cleanup();

	return $md5;
};
// The plugin's files on disk: its temp files (downloads, parts, work) and its private folder (kept copies).
$disk = static function () use ( $work ): int {
	clearstatcache();
	$n = 0;

	foreach ( (array) glob( get_temp_dir() . 'cbc-feed*' ) as $f ) {
		$n += is_file( $f ) ? (int) filesize( $f ) : 0;
	}

	if ( is_dir( "{$work}/private" ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "{$work}/private", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			$n += $f->isFile() ? $f->getSize() : 0;
		}
	}

	return $n;
};
// Where a probe's pass is (its saved work): unit and byte offset of the cursor, or null.
$at = static function ( string $token ) use ( $draft ): ?array {
	$w = $draft( $token )['work'] ?? null;

	if ( ! $w || ! is_readable( (string) $w['file'] ) ) {
		return null;
	}

	$saved = unserialize( (string) file_get_contents( (string) $w['file'] ), array( 'allowed_classes' => array( Detector::class ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

	return array( (string) $w['unit'], (int) ( $saved['from']['offset'] ?? 0 ), (int) ( $saved['read'] ?? 0 ) );
};
// The probe's tasks one after another, as Action Scheduler runs them (a task the shop's own runner
// took meanwhile is waited for). Measures: tasks, seconds, peak memory of a task, seconds until the
// download was over, peak disk, and the bytes its passes read (from the cursors each task began and
// ended at): passes × size when nothing is read twice.
$run = static function ( string $token, int $slice = 0, int $size = 0 ) use ( $draft, $disk, $at ): array {
	$m     = array( 'tasks' => 0, 'peak' => 0, 'download' => 0.0, 'disk' => 0, 'bytes' => 0, 'units' => array(), 'first' => null );
	$time  = microtime( true );
	$hook  = 'pre_update_option_cbc_progress_' . Probe::progress_key( $token );
	$watch = static function ( $new ) use ( &$m, $time, $disk ) {
		if ( is_array( $new ) ) {
			$m['first'] ??= $new;
			$m['again']    = ! empty( $m['again'] ) || ! empty( $new['again'] );
			$m['over']     = ! empty( $m['over'] ) || ( ! empty( $new['total'] ) && $new['done'] > $new['total'] );
			$m['download'] = 'read' === ( $new['phase'] ?? '' ) && ! $m['download'] ? microtime( true ) - $time : $m['download'];
			$m['disk']     = max( $m['disk'], $disk() );
		}

		return $new;
	};

	add_filter( $hook, $watch );

	for ( $waits = 0; $m['tasks'] < 2000 && $waits < 900 && 'queued' === ( $draft( $token )['probe']['status'] ?? '' ); ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );

		if ( 'held' === Lock::state( 'probe_' . $token ) ) {
			++$waits;
			usleep( 200000 );
			continue;
		}

		$before = $at( $token );
		// A host's max_execution_time: Budget gives a task half of it.
		set_time_limit( $slice ? 2 * $slice : 0 );
		memory_reset_peak_usage();
		Probe::handle( $token );
		$m['peak'] = max( $m['peak'], memory_get_peak_usage() );
		++$m['tasks'];
		$after = $at( $token );

		if ( $size ) {
			if ( $before && $after && $before[0] === $after[0] ) {
				$m['bytes'] += $after[1] - $before[1];
			} else {
				$m['bytes'] += ( $before ? $size - $before[1] : 0 ) + ( $after ? $after[1] : 0 );
			}

			foreach ( array_filter( array( $before, $after ) ) as $s ) {
				$m['units'][ $s[0] ] = true;
			}
		}

		$m['disk'] = max( $m['disk'], $disk() );
	}

	set_time_limit( 0 );
	remove_filter( $hook, $watch );
	$m['seconds'] = round( microtime( true ) - $time, 1 );

	return $m;
};
// One task in its own PHP process (killable), as Action Scheduler starts it.
$spawn = static function ( string $token, int $limit ) use ( $work, $wp_bin ) {
	return proc_open( array( PHP_BINARY, $wp_bin, 'eval-file', "{$work}/sub.php", 'handle', $work, $token, (string) $limit, '--path=' . ABSPATH ), array( 1 => array( 'file', "{$work}/sub.out", 'a' ), 2 => array( 'file', "{$work}/sub.out", 'a' ) ), $pipes );
};
$running = static fn( $p ) => is_resource( $p ) && proc_get_status( $p )['running'];
$poll    = static fn( string $token ) => cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true );
$pending = static fn( string $token ) => count( as_get_scheduled_actions( array( 'hook' => Probe::HOOK, 'args' => array( $token ), 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) );
// A killed task, some minutes later: its lock expired, its transfer's heartbeat old.
$expire  = static function ( string $token ) use ( $wpdb, $key_of ): void {
	$wpdb->update( $wpdb->options, array( 'option_value' => '1:k8773' ), array( 'option_name' => 'cbc_lock_probe_' . $token ) );
	$recent = get_option( 'cbc_recent', array() );
	if ( isset( $recent[ $key_of( $token ) ]['busy'] ) ) {
		$recent[ $key_of( $token ) ]['busy'] = time() - 121;
		update_option( 'cbc_recent', $recent, false );
	}
};
$clean   = static function () use ( $wpdb, $ours, &$tokens, &$keys, &$temps, $admin ): void {
	wp_set_current_user( $admin );
	foreach ( $tokens as $token ) {
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		delete_option( 'cbc_progress_probe_' . $token );
		Lock::forget( 'probe_' . $token );
	}
	foreach ( $ours() as $id ) {
		cbc_test_forget_calls( $id );
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k8773-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$recent = get_option( 'cbc_recent', array() );
	update_option( 'cbc_recent', array_diff_key( is_array( $recent ) ? $recent : array(), array_flip( $keys ) ), false );
	array_map( 'wp_delete_file', $temps );
	// Drafts of an interrupted run (tokens not known any more): only ours, by their profile.
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8773%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$token = substr( $name, strlen( '_transient_' . Probe::DRAFT ) );
		$d     = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		delete_option( 'cbc_progress_probe_' . $token );
		Lock::forget( 'probe_' . $token );
	}
};

if ( $ours() || $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' AND option_value LIKE '%test-k8773%'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen ostatak prethodnog pokretanja\n";
}

$before   = $real();
$users    = $drafts_of_users();
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$disk0    = $disk();
$temp0    = (array) glob( get_temp_dir() . 'cbc-feed*' );

/*
 * A feed of $n records in a format, written as it goes. Each record: sifra, naziv, brend, kategorija,
 * cijena, kolicina, opis; the last one alone has the key posljednji, the brand ZadnjiBrend, the
 * category Zadnja kategorija and the stock value Na upit. What a full read must find is counted here,
 * while writing, independently of the plugin.
 */
$feed = static function ( string $format, string $path, int $n, int $text = 9, string $tag = '' ): array {
	$out   = fopen( $path, 'wb' );
	$cats  = array();
	$names = array();
	$words = str_repeat( 'Opis proizvoda s dovoljno teksta da feed bude velik kao stvarni katalog. ', $text );

	fwrite( $out, array( 'xml' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<katalog xmlns:x="urn:cbc-k8773"><x:zaglavlje>test</x:zaglavlje><artikli>', 'json' => '{"meta":{"izvor":"test","ukupno":' . $n . '},"podaci":{"artikli":[', 'csv' => "sifra;naziv;brend;kategorija;cijena;kolicina;opis;posljednji\n" )[ $format ] );

	for ( $i = 1; $i <= $n; $i++ ) {
		$last = $n === $i;
		$r    = array(
			'sifra'      => "CBC-TEST-K8773-{$tag}{$i}",
			'naziv'      => "CBC test K8773 {$tag}{$i} čćžšđ",
			'brend'      => $last ? 'ZadnjiBrend' : 'Brend ' . ( $i % 40 ),
			'kategorija' => $last ? 'Zadnja kategorija' : 'Kategorija ' . ( $i % 25 ),
			'cijena'     => ( 10 + $i % 90 ) . '.50',
			'kolicina'   => $last ? 'Na upit' : (string) ( $i % 7 ),
			// Every 1000th: a value over more lines, quotes and markup (CSV multiline, XML CDATA, JSON escapes).
			'opis'       => $words . $i . ( 0 === $i % 1000 ? "\nDrugi red \"navodnici\" <b>&</b>" : '' ),
		) + ( $last ? array( 'posljednji' => 'samo ovdje' ) : array() );

		$cats[ $r['kategorija'] ] = true;
		$names[ $r['brend'] ]     = true;

		if ( 'xml' === $format ) {
			$r['opis'] = '<![CDATA[' . $r['opis'] . ']]>';
			fwrite( $out, '<artikl>' . implode( '', array_map( static fn( $k, $v ) => "<{$k}>{$v}</{$k}>", array_keys( $r ), $r ) ) . '</artikl>' );
		} elseif ( 'json' === $format ) {
			fwrite( $out, ( 1 === $i ? '' : ',' ) . wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		} else {
			fputcsv( $out, array_values( $r + array( 'posljednji' => '' ) ), ';', '"', '' );
		}
	}

	fwrite( $out, array( 'xml' => '</artikli></katalog>', 'json' => ']}}', 'csv' => '' )[ $format ] );
	fclose( $out );

	return array( 'n' => $n, 'categories' => count( $cats ), 'brands' => count( $names ), 'size' => filesize( $path ), 'md5' => md5_file( $path ) );
};

$field = static fn( array $d, string $path ) => in_array( $path, array_column( (array) ( $d['probe']['sources']['feed']['fields'] ?? array() ), 'path' ), true );
$cat   = static fn( array $d, string $name ) => in_array( $name, array_map( static fn( $c ) => end( $c['path'] ), (array) ( $d['probe']['sources']['feed']['categories'] ?? array() ) ), true );
$brand = static fn( array $d, string $name ) => in_array( $name, array_map( static fn( $c ) => $c['path'][0], (array) ( $d['probe']['sources']['feed']['brands'] ?? array() ) ), true );
$value = static fn( array $d, string $key, string $v ) => (int) ( $d['probe']['sources']['feed']['values'][ $key ]['values'][ $v ] ?? $d['probe']['sources']['feed']['values'][ $key ]['special'][ $v ] ?? 0 );
$tops  = static fn( array $d, string $what ) => count( array_filter( (array) ( $d['probe']['sources']['feed'][ $what ] ?? array() ), static fn( $c ) => 1 === count( $c['path'] ) ) );
$bench = static function ( string $impl, string $file, string $format, string $record, int $slice ) use ( $work, $wp_bin ): array {
	$out = (string) shell_exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, '-d', 'memory_limit=4096M', $wp_bin, 'eval-file', "{$work}/sub.php", 'bench', $impl, $file, $format, $record, (string) $slice, "{$work}/old", '--path=' . ABSPATH ) ) ) . ' 2>/dev/null' );

	return (array) json_decode( $out, true ) + array( 'error' => 'nije pokrenuto' );
};

// FTP: a source of the test server, and the REST offsets its log has for a path.
$fp = static fn( string $path ) => Profile::from_array(
	array(
		'id'      => 'test-k8773-ftp',
		'vars'    => array( 'url' => array( 'secret' => true ), 'user' => array(), 'pass' => array( 'secret' => true ) ),
		'sources' => array( array( 'id' => 'feed', 'transport' => 'ftp', 'url' => '{url}', 'format' => 'xml', 'record' => '', 'timeout' => 10, 'auth' => array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' ), 'fields' => array( 'sku' => 'sifra' ) ) ),
	),
	array( 'url' => "ftp://localhost:{$ftp_port}/{$path}", 'user' => 'cbc', 'pass' => 'test' )
);
$rest  = static fn( string $path ) => implode( ',', array_map( static fn( $l ) => explode( '|', $l )[1], array_filter( file( "{$work}/ftphits.log", FILE_IGNORE_NEW_LINES ) ?: array(), static fn( $l ) => str_starts_with( $l, $path . '|' ) ) ) );

try {
	// Only the checks of the call limit (--only=9).
	if ( '9' === $only ) {
		goto limits;
	}

	echo "== 1. Veliki feedovi (XML, JSON, CSV): cijeli, u pozadini po zadacima, nastavak od kursora\n";
	foreach ( array( 'xml' => 9, 'json' => 9, 'csv' => 10 ) as $format => $text ) {
		$path  = "{$work}/www/big.{$format}";
		$time  = microtime( true );
		$truth = $feed( $format, $path, 400000, $text, strtoupper( $format[0] ) );
		echo '      ' . strtoupper( $format ) . ': datoteka ' . $mb( $truth['size'] ) . ', ' . $truth['n'] . ' zapisa (napravljena za ' . round( microtime( true ) - $time ) . " s)\n";
		$token = $start( $profile( "test-k8773-big-{$format}", array( $source( "plain/big.{$format}" ) ) ) );
		$m     = $run( $token, 10, $truth['size'] );
		$d     = $draft( $token );
		$fd    = $d['probe']['sources']['feed'] ?? array();
		$passes = count( $m['units'] );
		$label = strtoupper( $format );
		$check( "{$label}: veći od 50 MB i reprezentativan (300–400 MB), proba gotova bez greške", 'da/da/done', $yn( $truth['size'] > 50 * MB_IN_BYTES ) . '/' . $yn( $truth['size'] >= 300 * MB_IN_BYTES && $truth['size'] <= 400 * MB_IN_BYTES ) . '/' . $d['probe']['status'] . $d['probe']['message'] );
		$check( "{$label}: preuzeta cijela datoteka (isti md5), jednim zahtjevom", $truth['md5'] . '/1', md5_file( (string) ( $d['files']['feed'] ?? '' ) ) . '/' . count( $hits( "plain/big.{$format}" ) ) );
		$check( "{$label}: točan broj zapisa, izvor potpuno pročitan", $truth['n'] . '/da', ( $fd['records'] ?? 0 ) . '/' . $yn( ! empty( $fd['complete'] ) ) );
		$check( "{$label}: ključ, kategorija, brend i vrijednost zalihe samo u zadnjem zapisu", 'da/da/da/1', $yn( $field( $d, 'posljednji' ) ) . '/' . $yn( $cat( $d, 'Zadnja kategorija' ) ) . '/' . $yn( $brand( $d, 'ZadnjiBrend' ) ) . '/' . $value( $d, 'kolicina', 'Na upit' ) );
		$check( "{$label}: sve kategorije i svi brendovi (izbrojeni pri pisanju feeda)", $truth['categories'] . '/' . $truth['brands'], $tops( $d, 'categories' ) . '/' . $tops( $d, 'brands' ) );
		$check( "{$label}: ključ „brend” predložen kao Brend", 'brend', (string) ( $fd['suggestion']['brand'] ?? $d['profile']['sources'][0]['fields']['brand'] ?? '' ) );
		$check( "{$label}: analiza u više zadataka; nijedan bajt pročitan dvaput (prolazi × veličina)", 'da/' . ( $passes * $truth['size'] ), $yn( $m['tasks'] > 1 ) . '/' . $m['bytes'] );
		$check( "{$label}: memorija zadatka ograničena (ispod 128 MB)", 'da', $yn( $m['peak'] < 128 * MB_IN_BYTES ) );
		$check( "{$label}: cijeli feed je zadržana kopija (Recent) za prvi uvoz", $truth['md5'], $kept( $key_of( $token ) ) );
		$final = $disk() - $disk0;
		$measure(
			$label,
			array(
				'datoteka'                          => $mb( $truth['size'] ),
				'zapisa'                            => $truth['n'],
				'preuzimanje'                       => round( $m['download'], 1 ) . ' s',
				'analiza'                           => round( $m['seconds'] - $m['download'], 1 ) . ' s',
				'ukupno'                            => $m['seconds'] . ' s',
				'zadataka'                          => $m['tasks'],
				'mrežnih zahtjeva'                  => count( $hits( "plain/big.{$format}" ) ),
				'prolaza'                           => $passes,
				'ponovno parsirano'                 => $mb( $m['bytes'] - $passes * $truth['size'] ),
				'najviše memorije u zadatku'        => $mb( $m['peak'] ),
				'najviše na disku'                  => $mb( max( 0, $m['disk'] - $disk0 ) ),
				'na disku na kraju (nacrt + kopija)' => $mb( $final ),
			)
		);

		// Another stock rule: read again from the local file, by background tasks, without a call.
		$p    = $poll( $token )['json']['data'] ?? array();
		$form = cbc_test_field_map( (string) ( $p['map'] ?? '' ) );
		$post = cbc_test_field_map_post( $form, array( 'feed' => array( 'stock' => array( 'mode' => 'quantity', 'rules' => array( array( 'op' => '=', 'value' => 'Na upit', 'status' => 'onbackorder' ) ) ) ) ) );
		$time = microtime( true );
		$r    = cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => $post ), $admin, true );
		$check( "{$label}: promjena pravila zalihe: iz lokalne datoteke, bez novog zahtjeva", '200/' . $truth['n'] . '/1', $r['status'] . ( $r['json']['data']['message'] ?? '' ) . '/' . ( $r['json']['data']['sources']['feed']['records'] ?? 0 ) . '/' . count( $hits( "plain/big.{$format}" ) ) );
		$measure( "{$label} promjena pravila zalihe (ponovno čitanje iz lokalne datoteke)", array( 'trajanje' => round( microtime( true ) - $time, 1 ) . ' s' ) );

		$key   = $key_of( $token );
		$d     = $draft( $token );
		$files = array_merge( array_values( $d['files'] ), array_values( $d['sets'] ?? array() ) );
		Probe::forget( $token, $d );
		$check( "{$label}: odustajanje briše privremene datoteke nacrta; ostaje samo zadržana kopija", '0/' . $truth['md5'], count( array_filter( $files, 'file_exists' ) ) . '/' . $kept( $key ) );

		// The previous implementation, as a background task would have run it: tasks of 2 and 10 s.
		if ( '1' === $old_on ) {
			$record = Readers::make( $format )->guess_record( $path );
			$small  = $path;

			if ( 'json' === $format ) {
				// The previous JSON reader decodes the whole file and refuses one over 50 MB.
				$refused = $bench( 'old', $path, $format, $record, 10 );
				$check( 'JSON: prethodna implementacija odbija feed veći od 50 MB (nova ga čita)', 'da', $yn( '' !== (string) $refused['error'] ) );
				$small = "{$work}/www/json40.json";
				$feed( 'json', $small, 47000, 9, 'S' );
			}

			$rows = array();
			foreach ( array( 2, 10 ) as $slice ) {
				foreach ( array( 'new', 'old' ) as $impl ) {
					$b                         = $bench( $impl, $small, $format, $record, $slice );
					$rows[ "{$impl}-{$slice}" ] = $b;
					$measure( sprintf( '%s %s, zadaci od %d s (%s)', $label, 'new' === $impl ? 'nova' : 'prethodna', $slice, $mb( (int) filesize( $small ) ) ), array( 'ukupno' => ( $b['seconds'] ?? '-' ) . ' s', 'zadataka' => $b['tasks'] ?? '-', 'parsirano zapisa' => $b['parsed'] ?? '-', 'od toga ponovno' => isset( $b['parsed'] ) ? $b['parsed'] - $b['records'] : '-', 'najviše memorije' => isset( $b['peak'] ) ? $mb( (int) $b['peak'] ) : '-' ) );
				}
			}
			$check( "{$label}: nova i prethodna implementacija daju iste zapise (md5 svih vrijednosti)", $rows['old-10']['hash'] . '/' . $rows['old-10']['records'], $rows['new-2']['hash'] . '/' . $rows['new-2']['records'] );
			$check( "{$label}: nova ne parsira ništa dvaput, ni s više zadataka", '0/0', ( $rows['new-2']['parsed'] - $rows['new-2']['records'] ) . '/' . ( $rows['new-10']['parsed'] - $rows['new-10']['records'] ) );
			$check( "{$label}: više zadataka (2 s umjesto 10 s) ne produljuje ukupno vrijeme nove više od 50 %", 'da', $yn( $rows['new-2']['seconds'] <= 1.5 * $rows['new-10']['seconds'] + 1 ) );
			'json' === $format && wp_delete_file( $small );
		}

		wp_delete_file( $path );
	}

	echo "== 2. Hosting prekine zadatak (kill -9) tijekom preuzimanja i analize; istovremeni zadaci; osvježavanje\n";
	$truth = $feed( 'xml', "{$work}/www/kill.xml", 70000, 9, 'K' );
	$token = $start( $profile( 'test-k8773-kill', array( $source( 'slow/kill.xml' ) ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	// Two tasks of the same probe at once (a duplicate of Action Scheduler, a second runner).
	$one = $spawn( $token, 120 );
	$two = $spawn( $token, 120 );
	sleep( 3 );
	$check( 'dva istovremena zadatka iste probe: radi samo jedan, drugi odmah izlazi', '1', (int) $running( $one ) + (int) $running( $two ) );
	$polls = array();
	for ( $i = 0; $i < 3; $i++ ) {
		$polls[] = $poll( $token )['status'];
	}
	$pv = $view( $token );
	$check( 'osvježavanje tijekom preuzimanja: odgovor odmah, napredak stvaran, nijedan novi zadatak', '200,200,200/da/0', implode( ',', $polls ) . '/' . $yn( ( $pv['percent'] ?? 0 ) > 0 ) . '/' . $pending( $token ) );
	sleep( 2 );
	$file = (string) ( $draft( $token )['downloading']['feed'] ?? '' );
	clearstatcache();
	$have = is_file( $file ) ? (int) filesize( $file ) : 0;
	proc_terminate( $running( $one ) ? $one : $two, 9 );
	proc_close( $one );
	proc_close( $two );
	$before_view = $view( $token );
	clearstatcache();
	$have = is_file( $file ) ? (int) filesize( $file ) : 0;
	$check( 'nakon prekida: dio preuzimanja i bilješka o verziji ostaju', 'da/da', $yn( $have > 0 && $have < $truth['size'] ) . '/' . $yn( is_file( $file . '.part' ) ) );
	$poll( $token );
	$check( 'zaključavanje prekinutog zadatka još vrijedi: osvježavanje ne pokreće ništa', 'held/0', Lock::state( 'probe_' . $token ) . '/' . $pending( $token ) );
	$expire( $token );
	$poll( $token );
	$poll( $token );
	$check( 'isteklo zaključavanje: osvježavanje nastavlja probu jednim zadatkom (ne dva)', '1/1', $pending( $token ) . '/' . (int) ( $draft( $token )['probe']['revived'] ?? 0 ) );
	$m = $run( $token );
	$d = $draft( $token );
	$h = $hits( 'slow/kill.xml' );
	$check( 'nastavak preuzimanja od zadnjeg bajta (Range + If-Range), ukupno dva zahtjeva', '2/da/da', count( $h ) . '/' . $yn( isset( $h[1] ) && preg_match( '/^bytes=(\d+)-$/', $h[1][1], $r ) && (int) $r[1] >= $have ) . '/' . $yn( '' !== ( $h[1][2] ?? '' ) ) );
	$check( 'nastavljeno preuzimanje: ista datoteka (md5), točan broj zapisa', $truth['md5'] . '/' . $truth['n'], md5_file( (string) ( $d['files']['feed'] ?? '' ) ) . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) );
	$check( 'traka nastavlja od potvrđenog bajta (ne od nule, ne „ponovno preuzimanje”)', 'da/ne', $yn( (int) ( $m['first']['done'] ?? 0 ) >= (int) ( $r[1] ?? PHP_INT_MAX ) ) . '/' . $yn( ! empty( $m['first']['again'] ) ) );
	$measure( 'prekid preuzimanja', array( 'preuzeto prije prekida' => $mb( $have ), 'nastavak od' => $mb( (int) ( $r[1] ?? 0 ) ), 'napredak prije prekida' => ( $before_view['percent'] ?? 0 ) . ' %', 'nakon' => (int) floor( 100 * (int) ( $m['first']['done'] ?? 0 ) / max( 1, (int) ( $m['first']['total'] ?? 1 ) ) ) . ' %' ) );

	// The analysis: a task ends after its first checkpoint; the next one is killed in the middle.
	$truth = $feed( 'xml', "{$work}/www/kill2.xml", 400000, 9, 'L' );
	$token = $start( $profile( 'test-k8773-killx', array( $source( 'plain/kill2.xml' ) ) ) );
	for ( $i = 0; $i < 20 && ! $at( $token ) && 'queued' === $draft( $token )['probe']['status']; $i++ ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		set_time_limit( 20 );
		Probe::handle( $token );
	}
	set_time_limit( 0 );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$saved = $at( $token );
	$shown = $view( $token );
	$one   = $spawn( $token, 60 );
	usleep( 2500000 );
	proc_terminate( $one, 9 );
	proc_close( $one );
	$check( 'prekinuta analiza: spremljeni kursor ostaje cijel (zadnja točka nastavka)', 'da/' . ( $saved[1] ?? -1 ), $yn( null !== $saved ) . '/' . ( $at( $token )[1] ?? -2 ) );
	$expire( $token );
	$poll( $token );
	$m = $run( $token, 10 );
	$d = $draft( $token );
	$check( 'nastavljena analiza: točan broj zapisa, ključ i vrijednost iz zadnjeg zapisa, bez novog zahtjeva', $truth['n'] . '/da/1/1', ( $d['probe']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( $field( $d, 'posljednji' ) ) . '/' . $value( $d, 'kolicina', 'Na upit' ) . '/' . count( $hits( 'plain/kill2.xml' ) ) );
	wp_delete_file( "{$work}/www/kill2.xml" );
	$check( 'traka analize nastavlja od spremljenog broja zapisa (napredak sačuvan)', 'da', $yn( ( $m['first']['phase'] ?? '' ) !== 'read' || (int) ( $m['first']['done'] ?? 0 ) >= (int) ( $saved[2] ?? 0 ) ) );
	$measure( 'prekid analize', array( 'kursor prije prekida' => $mb( (int) ( $saved[1] ?? 0 ) ), 'zapisa prije prekida' => (int) ( $saved[2] ?? 0 ), 'napredak prikazan' => ( $shown['percent'] ?? 0 ) . ' %', 'zadataka do kraja' => $m['tasks'] ) );

	// Tasks that never start, and a host that keeps ending them: a clear error, not an endless wait.
	$token = $start( $profile( 'test-k8773-stall', array( $source( 'plain/kill.json' ) ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	as_schedule_single_action( time() - 1000, Probe::HOOK, array( $token ), Scheduler::GROUP );
	$poll( $token );
	$check( 'zadatak se ne pokreće 15 min: jasna greška (WP-Cron), bez beskonačnog čekanja', 'failed/da', $draft( $token )['probe']['status'] . '/' . $yn( str_contains( (string) $draft( $token )['probe']['message'], 'WP-Cron' ) ) );
	$token = $start( $profile( 'test-k8773-revive', array( $source( 'plain/kill.json' ) ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	for ( $i = 0; $i < 6; $i++ ) {
		$wpdb->replace( $wpdb->options, array( 'option_name' => 'cbc_lock_probe_' . $token, 'option_value' => '1:k8773', 'autoload' => 'no' ) );
		$poll( $token );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	}
	$check( 'hosting stalno prekida zadatke: nakon 5 nastavaka jasna greška', 'failed/da', $draft( $token )['probe']['status'] . '/' . $yn( str_contains( (string) $draft( $token )['probe']['message'], 'Hosting je više puta prekinuo' ) ) );
	Lock::forget( 'probe_' . $token );

	echo "== 3. Nastavak preuzimanja (HTTP): sigurno od zadnjeg bajta, inače ispočetka; nikad dvije verzije\n";
	$truth = $feed( 'xml', "{$work}/www/res.xml", 12000, 9, 'R' );
	$other = $feed( 'xml', "{$work}/www/changed-res.xml", 11000, 9, 'C' );
	touch( "{$work}/www/changed-res.xml", time() + 3600 );
	$case = static function ( string $mode, array $more = array() ) use ( $start, $profile, $source, $run, $draft, $hits ): array {
		$token = $start( $profile( "test-k8773-{$mode}", array( $source( "{$mode}/res.xml", $more ) ) ) );
		$m     = $run( $token );
		$d     = $draft( $token );

		return array( $d, $hits( "{$mode}/res.xml" ), $m, $token );
	};
	$ranged = static fn( array $h ) => implode( ',', array_map( static fn( $x ) => '' === $x[1] ? '-' : ( 0 === strpos( $x[1], 'bytes=' ) ? 'R' : '?' ), $h ) );
	[ $d, $h, $m ] = $case( 'cut' );
	$check( 'prekid, poslužitelj podržava nastavak: drugi zahtjev traži ostatak (Range) uz istu verziju (If-Range)', '-,R/da/' . $truth['md5'], $ranged( $h ) . '/' . $yn( ! empty( $h[1][2] ) ) . '/' . md5_file( (string) $d['files']['feed'] ) );
	[ $d, $h, $m ] = $case( 'norange' );
	$check( 'poslužitelj bez nastavka (vrati cijelu datoteku): ispravno preuzeto ispočetka, traka prikazuje ponovno preuzimanje (bez prekoračenja)', '-,R/' . $truth['md5'] . '/' . $truth['n'] . '/da', $ranged( $h ) . '/' . md5_file( (string) $d['files']['feed'] ) . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) . '/' . $yn( ! empty( $m['again'] ) && empty( $m['over'] ) ) );
	[ $d, $h ] = $case( 'nolm' );
	$check( 'bez oznake verzije (Last-Modified): nastavak nije siguran, preuzima se ispočetka', '-,-/' . $truth['md5'], $ranged( $h ) . '/' . md5_file( (string) $d['files']['feed'] ) );
	[ $d, $h ] = $case( 'change' );
	$check( 'datoteka se promijenila između dva dijela: cijela nova verzija, nikad spoj dviju', '-,R/' . $other['md5'] . '/' . $other['n'], $ranged( $h ) . '/' . md5_file( (string) $d['files']['feed'] ) . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) );
	[ $d, $h ] = $case( 'liar' );
	$check( 'poslužitelj vrati krivi dio (Content-Range): odbačen, zatim cijela datoteka', '-,R,-/' . $truth['md5'], $ranged( $h ) . '/' . md5_file( (string) $d['files']['feed'] ) );

	// The supplier allows one call in 10 min: after a cut the next try waits for it; no early call.
	$token = $start( $profile( 'test-k8773-limit', array( $source( 'cut/limit.xml', array( 'min_interval' => 600 ) ) ) ) );
	copy( "{$work}/www/res.xml", "{$work}/www/limit.xml" );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
	$d    = $draft( $token );
	$wait = (int) ( $d['probe']['at'] ?? 0 ) - time();
	$pv = $view( $token );
	$check( 'prekid uz ograničenje poziva: novi pokušaj tek kad dobavljač dopušta; korisnik vidi nastavak', 'da/da/da', $yn( $wait >= 590 ) . '/' . $yn( ! empty( $pv['retry'] ) ) . '/' . $yn( str_contains( (string) ( $pv['detail'] ?? '' ), 'nastavak' ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
	clearstatcache();
	$part = (string) ( $draft( $token )['downloading']['feed'] ?? '' );
	$check( 'zadatak prije isteka ograničenja: bez zahtjeva, dio preuzimanja čeka', '1/queued/da', count( $hits( 'cut/limit.xml' ) ) . '/' . $draft( $token )['probe']['status'] . '/' . $yn( is_file( $part ) && filesize( $part ) > 0 ) );
	$recent = get_option( 'cbc_recent', array() );
	unset( $recent[ $key_of( $token ) ] );
	update_option( 'cbc_recent', $recent, false );
	$run( $token );
	$h = $hits( 'cut/limit.xml' );
	$check( 'nakon isteka ograničenja: nastavak od zadnjeg bajta, ista datoteka', '-,R/' . $truth['md5'], $ranged( $h ) . '/' . md5_file( (string) ( $draft( $token )['files']['feed'] ?? '' ) ) );

	echo "== 4. Nastavak preuzimanja (FTP)\n";
	if ( '1' === $ftp_on ) {
		copy( "{$work}/www/res.xml", "{$work}/ftp/res.xml" );
		copy( "{$work}/www/changed-res.xml", "{$work}/ftp/changed-res.xml" );
		touch( "{$work}/ftp/res.xml", time() - 7200 );
		$ftp_get = static function ( string $path, string $into ) use ( $fp ) {
			$p = $fp( $path );

			return ( new Ftp() )->fetch( $p->sources[0], $p, array( 'into' => $into ) );
		};
		$into  = wp_tempnam( 'cbc-feed' );
		$temps = array_merge( $temps, array( $into, "{$into}.part" ) );
		$f1    = $ftp_get( 'cut/res.xml', $into );
		clearstatcache();
		$have = is_file( $into ) ? (int) filesize( $into ) : 0;
		$f2   = $ftp_get( 'cut/res.xml', $into );
		$check( 'FTP prekid: dio ostaje; nastavak od zadnjeg bajta (REST), ista datoteka', 'ne/da/da/0,' . $have . '/' . $truth['md5'], $yn( $f1->ok() ) . '/' . $yn( $f1->retry ) . '/' . $yn( $have > 0 ) . '/' . $rest( 'cut/res.xml' ) . '/' . ( $f2->ok() ? md5_file( $f2->file ) : $f2->error ) );
		$into  = wp_tempnam( 'cbc-feed' );
		$temps = array_merge( $temps, array( $into, "{$into}.part" ) );
		$tries = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$f       = $ftp_get( 'change/res.xml', $into );
			$tries[] = $f->ok() ? 'ok' : ( $f->retry ? 'retry' : 'fail' );
			if ( $f->ok() ) {
				break;
			}
		}
		$check( 'FTP datoteka promijenjena između dijelova: nastavak odbijen, cijela nova verzija', 'retry,retry,ok/' . $other['md5'], implode( ',', $tries ) . '/' . ( $f->ok() ? md5_file( $f->file ) : $f->error ) );
	} else {
		echo "      python3 nije dostupan: FTP poslužitelj za test se ne može pokrenuti (FTP se ne provjerava)\n";
	}

	echo "== 5. Neispravni feedovi: jasna greška; prethodna valjana kopija ostaje\n";
	foreach ( array( 'xml', 'json', 'csv' ) as $format ) {
		$truth = $feed( $format, "{$work}/www/v.{$format}", 3000, 2, 'V' );
		$body  = (string) file_get_contents( "{$work}/www/v.{$format}" );
		// Cut in the middle of a record (XML, JSON); a quote never closed in the last row (CSV).
		file_put_contents( "{$work}/www/broken-v.{$format}", 'csv' === $format ? $body . "CBC-TEST-K8773-X;\"nezatvoren navodnik;1\n" : substr( $body, 0, (int) ( strlen( $body ) * 0.7 ) ) );
		@unlink( "{$work}/flags/use-broken" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$token = $start( $profile( "test-k8773-bad-{$format}", array( $source( "broken/v.{$format}" ) ) ) );
		$run( $token );
		$good = $kept( $key_of( $token ) );
		touch( "{$work}/flags/use-broken" );
		$token = $start( $profile( "test-k8773-bad-{$format}", array( $source( "broken/v.{$format}" ) ) ) );
		$run( $token );
		$d = $draft( $token );
		$check( strtoupper( $format ) . ': neispravan feed je greška s razlogom; valjana kopija ista', 'failed/da/' . $truth['md5'], $d['probe']['status'] . '/' . $yn( '' !== (string) $d['probe']['message'] ) . '/' . ( $kept( $key_of( $token ) ) === $good ? $good : 'promijenjena' ) );
		echo '      ' . strtoupper( $format ) . ': ' . wp_strip_all_tags( (string) $d['probe']['message'] ) . "\n";
	}
	@unlink( "{$work}/flags/use-broken" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

	echo "== 6. Kursor vrijedi samo za istu datoteku\n";
	$truth = $feed( 'csv', "{$work}/www/fp.csv", 500000, 9, 'F' );
	$token = $start( $profile( 'test-k8773-fp', array( $source( 'plain/fp.csv' ) ) ) );
	for ( $i = 0; $i < 20 && ! $at( $token ) && 'queued' === $draft( $token )['probe']['status']; $i++ ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		set_time_limit( 20 );
		Probe::handle( $token );
	}
	set_time_limit( 0 );
	$saved = $at( $token );
	// The local file is replaced by another one (another version of the feed, other records).
	$other = $feed( 'csv', (string) $draft( $token )['files']['feed'], 450000, 9, 'G' );
	$m     = $run( $token );
	$d     = $draft( $token );
	wp_delete_file( "{$work}/www/fp.csv" );
	$check( 'druga datoteka pod spremljenim kursorom: čitanje ispočetka, točan broj njezinih zapisa (ne nastavak u drugoj datoteci)', 'da/' . $other['n'], $yn( null !== $saved ) . '/' . ( $d['probe']['sources']['feed']['records'] ?? 0 ) );

	echo "== 7. Sinkronizacija (Fetcher): nastavak od kursora po zadacima, za sve formate\n";
	foreach ( array( 'xml' => 'katalog/artikli/artikl', 'json' => '', 'csv' => '' ) as $format => $record ) {
		$path  = "{$work}/www/sync.{$format}";
		$truth = $feed( $format, $path, 20000, 2, 'S' );
		$id    = "test-k8773-sync-{$format}";
		$p     = Profiles::save(
			array(
				'id'      => $id,
				'name'    => 'CBC test K8773 ' . $id,
				'vars'    => array(),
				'sources' => array(
					array(
						'id'        => 'feed',
						'role'      => 'catalog',
						'transport' => 'file',
						'url'       => '',
						'format'    => $format,
						'record'    => '' !== $record ? $record : Readers::make( $format )->guess_record( $path ),
						'fields'    => array( 'sku' => 'sifra', 'name' => 'naziv', 'cost' => 'cijena', 'stock' => 'kolicina', 'category_path' => 'kategorija', 'brand' => 'brend' ),
					),
				),
			)
		);
		$tasks = 0;
		$time  = microtime( true );
		do {
			$res = ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $path ), new Budget( 0.5 ) );
			++$tasks;
		} while ( 'partial' === ( $res[0]['status'] ?? '' ) && $tasks < 500 );
		$rows = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COUNT(DISTINCT sku) d FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check( strtoupper( $format ) . ': uvoz u staging u više zadataka: svi zapisi, nijedan dvaput ni preskočen', 'da/' . $truth['n'] . '/' . $truth['n'], $yn( $tasks > 1 ) . '/' . $rows['n'] . '/' . $rows['d'] );
		$measure( strtoupper( $format ) . ' staging 20000 zapisa', array( 'zadataka' => $tasks, 'trajanje' => round( microtime( true ) - $time, 1 ) . ' s' ) );
		wp_delete_file( $path );
	}

	echo "== 8. Dnevno čišćenje privremenih datoteka\n";
	$token = $start( $profile( 'test-k8773-sweep', array( $source( 'cut/sweep.xml' ) ) ) );
	copy( "{$work}/www/res.xml", "{$work}/www/sweep.xml" );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$part   = (string) ( $draft( $token )['downloading']['feed'] ?? '' );
	$orphan = wp_tempnam( 'cbc-feed' );
	$temps[] = $orphan;
	foreach ( array( $part, "{$part}.part", $orphan ) as $f ) {
		is_file( $f ) && touch( $f, time() - 2 * DAY_IN_SECONDS );
	}
	// Only when the shop has no old temp file of its own the sweep would take as well.
	$used    = array_flip( array_merge( Probe::files(), array( $orphan ) ) );
	$foreign = array_filter( (array) glob( get_temp_dir() . 'cbc-feed*' ), static fn( $f ) => ! isset( $used[ $f ] ) && is_file( $f ) && filemtime( $f ) < time() - DAY_IN_SECONDS );
	if ( $foreign ) {
		echo '      čišćenje se ne pokreće: u privremenoj mapi su stare datoteke trgovine (' . count( $foreign ) . "), ne diraju se\n";
	} else {
		Scheduler::sweep();
		clearstatcache();
		$check( 'čišćenje briše napuštenu staru datoteku, a dio preuzimanja aktivne probe ostavlja', 'ne/da/da', $yn( is_file( $orphan ) ) . '/' . $yn( is_file( $part ) ) . '/' . $yn( is_file( "{$part}.part" ) ) );
	}
	$d = $draft( $token );
	Probe::forget( $token, $d );
	clearstatcache();
	$check( 'odustajanje od probe briše i nedovršeno preuzimanje', 'ne/ne', $yn( is_file( $part ) ) . '/' . $yn( is_file( "{$part}.part" ) ) );
	limits:
	echo "== 9. Ograničenje poziva (min_interval: 3600 s) vrijedi za svaki zahtjev, i za nastavak\n";
	is_file( "{$work}/www/kill.xml" ) || $feed( 'xml', "{$work}/www/kill.xml", 70000, 9, 'K' );
	is_file( "{$work}/www/res.xml" ) || $feed( 'xml', "{$work}/www/res.xml", 12000, 9, 'R' );
	copy( "{$work}/www/kill.xml", "{$work}/www/lim.xml" );
	$truth = array( 'md5' => md5_file( "{$work}/www/lim.xml" ) );
	$lim   = $source( 'slow/lim.xml', array( 'min_interval' => 3600 ) );
	$calls = static fn() => count( $hits( 'slow/lim.xml' ) );
	$token = $start( $profile( 'test-k8773-lim', array( $lim ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$one = $spawn( $token, 120 );
	sleep( 3 );
	// While the first call streams: Testiraj vezu again (a new draft of the same source) and a saved supplier's cycle.
	$again = $start( $profile( 'test-k8773-lim2', array( $lim ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $again ) );
	Probe::handle( $again );
	as_unschedule_all_actions( Probe::HOOK, array( $again ) );
	Profiles::save( array( 'id' => 'test-k8773-limsup', 'name' => 'CBC test K8773 limsup', 'vars' => array(), 'sources' => array( array_merge( $lim, array( 'format' => 'xml', 'record' => 'katalog/artikli/artikl', 'fields' => array( 'sku' => 'sifra', 'name' => 'naziv' ) ) ) ) ) );
	$cycle = ( new Fetcher() )->run( Profiles::get( 'test-k8773-limsup' ) );
	$check( 'tijekom preuzimanja: novi nacrt istog izvora i sinkronizacija dobavljača ne šalju zahtjev, nacrt jasno kaže kada (vrijeme poziva zabilježeno pri pokušaju)', '1/failed/da/ne', $calls() . '/' . $draft( $again )['probe']['status'] . '/' . $yn( str_contains( (string) $draft( $again )['probe']['message'], 'upravo se preuzima' ) ) . '/' . $yn( 'ok' === ( $cycle[0]['status'] ?? '' ) ) );
	// The transfer breaks off (the host ends the task) after part of the file.
	sleep( 2 );
	proc_terminate( $one, 9 );
	proc_close( $one );
	$file = (string) ( $draft( $token )['downloading']['feed'] ?? '' );
	clearstatcache();
	$have = is_file( $file ) ? (int) filesize( $file ) : 0;
	$expire( $token );
	$poll( $token );
	$once = static function () use ( $token ): void {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Probe::handle( $token );
	};
	$once();
	$d = $draft( $token );
	$check( 'nastavak prekinutog zadatka unutar ograničenja: bez Range zahtjeva, dio čeka, novi pokušaj tek kad istekne', '1/queued/da/da', $calls() . '/' . $d['probe']['status'] . '/' . $yn( $have > 0 && is_file( $file ) && filesize( $file ) === $have ) . '/' . $yn( (int) ( $d['probe']['at'] ?? 0 ) - time() >= 3500 ) );
	$poll( $token );
	$poll( $token );
	$once();
	$retry = $start( $profile( 'test-k8773-lim3', array( $lim ) ) );
	$run( $retry );
	$check( 'ponovni pokušaji, osvježavanja i ponovno povezivanje unutar ograničenja: nijedan zahtjev', '1/failed/da', $calls() . '/' . $draft( $retry )['probe']['status'] . '/' . $yn( str_contains( (string) $draft( $retry )['probe']['message'], 'najviše svakih 60 min' ) ) );
	$forced = ( new Fetcher() )->run( Profiles::get( 'test-k8773-limsup' ), '', true );
	$check( 'wp cbc fetch --force unutar ograničenja: bez zahtjeva (force ne zaobilazi min_interval)', '1/skipped', $calls() . '/' . ( $forced[0]['status'] ?? '' ) );
	$zero = $start( $profile( 'test-k8773-lim4', array( array_merge( $lim, array( 'min_interval' => 0 ) ) ) ) );
	$run( $zero );
	$check( 'novi nacrt istog izvora s drugim intervalom (0): vrijedi ograničenje zadnjeg poziva, bez zahtjeva', '1/failed/da', $calls() . '/' . $draft( $zero )['probe']['status'] . '/' . $yn( str_contains( (string) $draft( $zero )['probe']['message'], 'najviše svakih' ) ) );
	// The interval passes (the call's time set back): the rest is asked for once, for the same version.
	$recent                          = get_option( 'cbc_recent', array() );
	$recent[ $key_of( $token ) ]['at'] = time() - 3601;
	update_option( 'cbc_recent', $recent, false );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$m = $run( $token );
	$h = $hits( 'slow/lim.xml' );
	$check( 'kad ograničenje istekne: jedan Range zahtjev za ostatak uz istu verziju, ista datoteka', '2/da/' . $truth['md5'], count( $h ) . '/' . $yn( isset( $h[1] ) && preg_match( '/^bytes=(\d+)-$/', $h[1][1], $r ) && (int) $r[1] === $have && '' !== $h[1][2] ) . '/' . md5_file( (string) ( $draft( $token )['files']['feed'] ?? '' ) ) );
	$check( 'nastavak je zabilježen kao poziv: odmah zatim novi dohvat istog izvora čeka', 'da', $yn( Recent::wait( $key_of( $token ), 3600 ) >= 3500 ) );
	// A transport that refuses before any request (an address it does not take) spends no call.
	$bad   = Profile::from_array( $profile( 'test-k8773-bad', array( array_merge( $lim, array( 'transport' => 'ftp', 'url' => 'ftp://10.255.255.1/x.xml', 'fields' => array( 'sku' => 'sifra' ) ) ) ) ) );
	$keys[] = Recent::key( $bad->sources[0], $bad );
	\ConnectByCode\Source\Sources::fetch( $bad->sources[0], $bad, array() );
	$check( 'odbijeno prije zahtjeva (adresa u privatnoj mreži) ne troši poziv', '0', Recent::wait( Recent::key( $bad->sources[0], $bad ), 3600 ) );
	// A transfer longer than its interval (1 s): while it runs, nobody calls the source again.
	copy( "{$work}/www/kill.xml", "{$work}/www/busy.xml" );
	$busy  = $source( 'slow/busy.xml', array( 'min_interval' => 1 ) );
	$token = $start( $profile( 'test-k8773-busy', array( $busy ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	$one = $spawn( $token, 120 );
	sleep( 4 );
	$other = $start( $profile( 'test-k8773-busy2', array( $busy ) ) );
	as_unschedule_all_actions( Probe::HOOK, array( $other ) );
	Probe::handle( $other );
	as_unschedule_all_actions( Probe::HOOK, array( $other ) );
	Profiles::save( array( 'id' => 'test-k8773-busysup', 'name' => 'CBC test K8773 busysup', 'vars' => array(), 'sources' => array( array_merge( $busy, array( 'format' => 'xml', 'record' => 'katalog/artikli/artikl', 'fields' => array( 'sku' => 'sifra', 'name' => 'naziv' ) ) ) ) ) );
	$cycle = ( new Fetcher() )->run( Profiles::get( 'test-k8773-busysup' ), '', true );
	$check( 'preuzimanje još traje, interval (1 s) istekao: novi nacrt i sinkronizacija (i --force) ne šalju zahtjev', '1/da/da/skipped', count( $hits( 'slow/busy.xml' ) ) . '/' . $yn( $running( $one ) ) . '/' . $yn( str_contains( (string) ( $draft( $other )['probe']['message'] ?? '' ) . (string) ( $draft( $other )['errors']['feed'] ?? '' ), 'upravo se preuzima' ) ) . '/' . ( $cycle[0]['status'] ?? '' ) );
	proc_terminate( $one, 9 );
	proc_close( $one );
	$check( 'proces prijenosa nestao: izvor ostaje zauzet dok mu otkucaj ne zastari', 'da', $yn( Recent::busy( $key_of( $token ) ) ) );
	$expire( $token );
	$after = ( new Fetcher() )->run( Profiles::get( 'test-k8773-busysup' ) );
	$check( 'otkucaj zastario (2 min bez prijenosa): izvor se smije ponovno pozvati, jedan zahtjev', '2/ok', count( $hits( 'slow/busy.xml' ) ) . '/' . ( $after[0]['status'] ?? '' ) );
	if ( '1' === $ftp_on ) {
		$fsrc = array_merge( $fp( 'cut/lim.xml' )->sources[0], array( 'min_interval' => 3600 ) );
		$fpro = $fp( 'cut/lim.xml' );
		copy( "{$work}/www/res.xml", "{$work}/ftp/lim.xml" );
		$keys[] = Recent::key( $fsrc, $fpro );
		$into   = wp_tempnam( 'cbc-feed' );
		$temps  = array_merge( $temps, array( $into, "{$into}.part" ) );
		$f1     = \ConnectByCode\Source\Sources::fetch( $fsrc, $fpro, array( 'into' => $into ) );
		$f2     = \ConnectByCode\Source\Sources::fetch( $fsrc, $fpro, array( 'into' => $into ) );
		$check( 'FTP: prekid, pa odmah nastavak: čeka ograničenje, bez REST zahtjeva', 'da/wait/0', $yn( $f1->retry ) . '/' . $f2->status . '/' . $rest( 'cut/lim.xml' ) );
		$recent                                      = get_option( 'cbc_recent', array() );
		$recent[ Recent::key( $fsrc, $fpro ) ]['at'] = time() - 3601;
		update_option( 'cbc_recent', $recent, false );
		$f3 = \ConnectByCode\Source\Sources::fetch( $fsrc, $fpro, array( 'into' => $into ) );
		$check( 'FTP: kad ograničenje istekne, jedan REST zahtjev, ista datoteka', '2/' . md5_file( "{$work}/ftp/lim.xml" ), count( explode( ',', $rest( 'cut/lim.xml' ) ) ) . '/' . ( $f3->ok() ? md5_file( $f3->file ) : $f3->error ) );
	}

} finally {
	$clean();
	echo "      uklonjeno: nacrti, dobavljači test-k8773-*, staging, log, zapisi poziva, zadržane kopije testa\n";
	$check( 'nakon čišćenja nema privremenih datoteka testa', '0', count( array_diff( (array) glob( get_temp_dir() . 'cbc-feed*' ), $temp0 ) ) );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
	$check( 'nacrti korisnika nepromijenjeni', $users, $drafts_of_users() );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k8773.php" "$WORK" "$PORT" "$FTP_PORT" "$RESET" "$FTP" "$OLD" "$(command -v wp)" "$ONLY" 2>&1)"
CODE=$?
echo "$OUT"

# The shop's front page during the run, against before it.
kill $PINGER 2>/dev/null
stats() { sort -n "$1" | awk '{a[NR]=$1} END {if (NR) printf "medijan %.2f s, 95. percentil %.2f s, najviše %.2f s (%d zahtjeva)", a[int((NR+1)/2)], a[int(NR*0.95+0.5)>0?int(NR*0.95+0.5):1], a[NR], NR}'; }
echo "      MJERENJE odziv naslovnice trgovine: prije $(stats "$WORK/base.times"); tijekom testa $(stats "$WORK/load.times")"
SLOW=$(awk '$1 >= 30' "$WORK/load.times" | wc -l | tr -d ' ')
if [ "$SLOW" -eq 0 ]; then
	echo "OK    trgovina je odgovarala tijekom cijelog testa (nijedan zahtjev nije istekao): očekivano 0, dobiveno 0"
else
	echo "FAIL  trgovina je odgovarala tijekom cijelog testa (nijedan zahtjev nije istekao): očekivano 0, dobiveno $SLOW"
fi

FAILS=$(( $(grep -c '^FAIL' <<<"$OUT") + ( SLOW > 0 ? 1 : 0 ) ))
OKS=$(( $(grep -c '^OK' <<<"$OUT") + ( SLOW > 0 ? 0 : 1 ) ))
if [ "$CODE" -eq 0 ] && [ "$FAILS" -eq 0 ]; then
	echo "SVE OK: $OKS OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OKS OK, $FAILS FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
