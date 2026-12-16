<?php
/**
 * R15: the only way a test photo of a real supplier is downloaded. Plain PHP CLI, no WordPress.
 *
 *   php r15-fetch-photos.php status                    budgets and files of every supplier
 *   php r15-fetch-photos.php approve <supplier> <n>    the owner approved n more requests (adds to the budget)
 *   php r15-fetch-photos.php fetch <supplier> <list>   downloads the addresses of <list> not kept yet
 *
 * Data: R15_DATA (default /Users/Robert/Local Sites/cbc-release/test-data/r15, private, outside Git and the
 * plugin ZIP): ledger.json and photos/<supplier>/<md5(host + path)>.<ext> (the name r15/lib.php serves).
 * Every attempt counts against the approved budget before it is sent, also a failed one; nothing is retried
 * automatically; a redirect is followed only with R15_FOLLOW=1, at most 3 hops, each hop a spent attempt of its
 * own, HTTPS on port 443 to a public address without a login (the chain is kept in the ledger); otherwise a
 * 3xx is a spent, failed attempt; 429, 503 or a refused
 * connection stops the run. A kept address is never asked for again. The ledger survives every run.
 *
 * @package ConnectByCode
 */

const R15_HOSTS = array(
	'asbis'     => array( 'www.it4profit.com' => '/catalogimg/', 'content.it4profit.com' => '/pimg/' ),
	'microline' => array( 'www.microline.hr' => '/UploadedFilesmicpg/Images/' ),
	// MSAN photos and the specification list need the partner certificate: only tests/manual/r15/msan-live.php
	// sends them, under these budgets; here they are only approved and listed.
	'msan'       => array(),
	'msan_specs' => array(),
);
const R15_MAX_BYTES = 10485760;
const R15_PAUSE_US  = 1000000;
const R15_HOPS      = 3;
define( 'R15_FOLLOW', '1' === getenv( 'R15_FOLLOW' ) );

$root   = rtrim( (string) ( getenv( 'R15_DATA' ) ?: '/Users/Robert/Local Sites/cbc-release/test-data/r15' ), '/' );
$ledger = $root . '/ledger.json';
$cmd    = $argv[1] ?? 'status';
$sup    = $argv[2] ?? '';

if ( ! is_dir( $root ) && ! mkdir( $root, 0700, true ) ) {
	fwrite( STDERR, "FAIL  mapa $root\n" );
	exit( 1 );
}

/** Runs $work on the ledger under an exclusive lock and saves what it returns. */
function r15_ledger( string $file, callable $work ) {
	$handle = fopen( $file, 'c+' );
	flock( $handle, LOCK_EX );
	$data = json_decode( (string) stream_get_contents( $handle ), true ) ?: array();
	[ $data, $out ] = $work( $data );
	ftruncate( $handle, 0 );
	rewind( $handle );
	fwrite( $handle, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	fflush( $handle );
	flock( $handle, LOCK_UN );
	fclose( $handle );

	return $out;
}

function r15_name( string $url ): string {
	$path = (string) parse_url( $url, PHP_URL_PATH );
	$ext  = preg_match( '/\.(jpe?g|png|gif|webp)$/i', $path, $m ) ? strtolower( $m[1] ) : 'img';

	return md5( (string) parse_url( $url, PHP_URL_HOST ) . $path ) . '.' . $ext;
}

function r15_public( string $host ): string {
	$ip = gethostbyname( $host );

	return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? $ip : '';
}

/** The next address of a redirect: HTTPS on 443, no login, every address of the host public; '' otherwise. */
function r15_next( string $from, string $location ): string {
	if ( '' === $location || strlen( $location ) > 2048 || preg_match( '/[\s\\\\\x00-\x1f]/', $location ) ) {
		return '';
	}

	if ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) ) {
		$base     = parse_url( $from );
		$location = str_starts_with( $location, '/' ) ? 'https://' . $base['host'] . $location : preg_replace( '#[^/]*$#', '', 'https://' . $base['host'] . ( $base['path'] ?? '/' ) ) . $location;
	}

	$p = parse_url( preg_replace( '/#.*$/', '', $location ) );

	if ( 'https' !== strtolower( (string) ( $p['scheme'] ?? '' ) ) || isset( $p['user'] ) || isset( $p['pass'] ) || ! in_array( $p['port'] ?? 443, array( 443 ), true ) || empty( $p['host'] ) ) {
		return '';
	}

	$ips = (array) gethostbynamel( $p['host'] );

	foreach ( (array) dns_get_record( $p['host'], DNS_AAAA ) as $r ) {
		$ips[] = (string) ( $r['ipv6'] ?? '' );
	}

	$ips = array_filter( $ips );

	foreach ( $ips as $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}
	}

	return array() === $ips ? '' : preg_replace( '/#.*$/', '', $location );
}

if ( 'status' === $cmd ) {
	$data = r15_ledger( $ledger, static fn( $d ) => array( $d, $d ) );

	foreach ( $data as $name => $row ) {
		printf( "%s: odobreno %d, potrošeno %d, preostalo %d, spremljeno %d%s\n", $name, $row['approved'] ?? 0, $row['used'] ?? 0, max( 0, ( $row['approved'] ?? 0 ) - ( $row['used'] ?? 0 ) ), count( $row['files'] ?? array() ), empty( $row['stopped'] ) ? '' : ', zaustavljeno: ' . $row['stopped'] );
	}

	exit( 0 );
}

if ( ! isset( R15_HOSTS[ $sup ] ) ) {
	fwrite( STDERR, "FAIL  dobavljač\n" );
	exit( 1 );
}

if ( 'approve' === $cmd ) {
	$n = (int) ( $argv[3] ?? 0 );
	r15_ledger(
		$ledger,
		static function ( $d ) use ( $sup, $n ) {
			$d[ $sup ]['approved']   = ( $d[ $sup ]['approved'] ?? 0 ) + max( 0, $n );
			$d[ $sup ]['approvals'][] = array( 'n' => $n, 'at' => gmdate( 'c' ) );

			return array( $d, null );
		}
	);
	echo "OK    $sup: odobreno još $n\n";
	exit( 0 );
}

if ( 'fetch' !== $cmd || ! is_file( (string) ( $argv[3] ?? '' ) ) || array() === R15_HOSTS[ $sup ] ) {
	fwrite( STDERR, "FAIL  naredba\n" );
	exit( 1 );
}

$dir  = $root . '/photos/' . $sup;
$urls = array_values( array_unique( array_filter( array_map( 'trim', (array) file( $argv[3] ) ) ) ) );
@mkdir( $dir, 0700, true ); // phpcs:ignore
$ok   = 0;
$fail = 0;
$skip = 0;

foreach ( $urls as $url ) {
	$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
	$path = (string) parse_url( $url, PHP_URL_PATH );
	$file = $dir . '/' . r15_name( $url );

	if ( is_file( $file ) ) {
		++$skip;
		continue;
	}

	if ( 'https' !== parse_url( $url, PHP_URL_SCHEME ) || ! isset( R15_HOSTS[ $sup ][ $host ] ) || ! str_starts_with( $path, R15_HOSTS[ $sup ][ $host ] ) || null !== parse_url( $url, PHP_URL_QUERY ) ) {
		echo "FAIL  adresa izvan dopuštenih fotografija: $host$path\n";
		++$fail;
		continue;
	}

	$origin = $url;
	$hop    = 0;

	while ( true ) {
		// The attempt is spent before it is sent; an exhausted or stopped budget sends nothing.
		$spent = r15_ledger(
			$ledger,
			static function ( $d ) use ( $sup, $url, $origin ) {
				$row = $d[ $sup ] ?? array();

				if ( ! empty( $row['stopped'] ) || ( $row['used'] ?? 0 ) >= ( $row['approved'] ?? 0 ) || isset( $row['files'][ $origin ] ) ) {
					return array( $d, false );
				}

				$d[ $sup ]['used'] = ( $row['used'] ?? 0 ) + 1;

				return array( $d, true );
			}
		);

		if ( ! $spent ) {
			echo "STOP  odobreni zahtjevi su potrošeni ili je preuzimanje zaustavljeno\n";
			break 2;
		}

		$retry   = '';
		$where   = '';
		$ip      = r15_public( $host );
		$part    = $file . '.part';
		$out     = fopen( $part, 'wb' );
		$started = microtime( true );
		$curl    = curl_init( $url );
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_FILE             => $out,
				CURLOPT_FOLLOWLOCATION   => false,
				CURLOPT_PROTOCOLS        => CURLPROTO_HTTPS,
				CURLOPT_TIMEOUT          => 30,
				CURLOPT_CONNECTTIMEOUT   => 10,
				CURLOPT_USERAGENT        => 'Connect by CODE test',
				CURLOPT_RESOLVE          => '' === $ip ? array() : array( "$host:443:$ip" ),
				CURLOPT_NOPROGRESS       => false,
				CURLOPT_PROGRESSFUNCTION => static fn( $c, $total, $now ) => $now > R15_MAX_BYTES ? 1 : 0,
				CURLOPT_HEADERFUNCTION   => static function ( $c, $line ) use ( &$retry, &$where ) {
					if ( preg_match( '/^retry-after:\s*(\S+)/i', $line, $m ) ) {
						$retry = $m[1];
					}

					if ( preg_match( '/^location:\s*(\S+)/i', $line, $m ) ) {
						$where = $m[1];
					}

					return strlen( $line );
				},
			)
		);
		$done   = '' !== $ip && curl_exec( $curl );
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		$error  = '' === $ip ? 'adresa nije javna' : curl_error( $curl );
		curl_close( $curl );
		fclose( $out );
		$seconds = microtime( true ) - $started;
		$image   = 200 === $status && $done ? @getimagesize( $part ) : false; // phpcs:ignore
		$bytes   = is_file( $part ) ? filesize( $part ) : 0;

		$next = R15_FOLLOW && in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ? r15_next( $url, $where ) : '';

		if ( false !== $image ) {
			rename( $part, $file );
			++$ok;
		} else {
			@unlink( $part ); // phpcs:ignore
			$fail += '' === $next ? 1 : 0;
		}

		$stop = in_array( $status, array( 429, 503 ), true ) || ( 0 === $status && '' !== $error ) ? sprintf( '%d %s %s', $status, $error, $retry ) : '';
		r15_ledger(
			$ledger,
			static function ( $d ) use ( $sup, $url, $origin, $status, $bytes, $seconds, $image, $file, $stop, $where ) {
				$d[ $sup ]['attempts'][] = array( 'url' => $url, 'status' => $status, 'bytes' => $bytes, 'seconds' => round( $seconds, 3 ), 'at' => gmdate( 'c' ) ) + ( '' !== $where ? array( 'location' => $where ) : array() ) + ( $url !== $origin ? array( 'from' => $origin ) : array() );

				if ( false !== $image ) {
					$d[ $sup ]['files'][ $origin ] = array( 'final' => $url, 'file' => basename( $file ), 'bytes' => $bytes, 'sha256' => hash_file( 'sha256', $file ), 'size' => $image[0] . 'x' . $image[1], 'type' => $image['mime'] );
				}

				if ( '' !== $stop ) {
					$d[ $sup ]['stopped'] = $stop;
				}

				return array( $d, null );
			}
		);

		printf( "%s  %d %s %d B %.2f s %s\n", false !== $image ? 'OK  ' : ( '' !== $next ? '3XX ' : 'FAIL' ), $status, $host . (string) parse_url( $url, PHP_URL_PATH ), $bytes, $seconds, false !== $image ? $image['mime'] . ' ' . $image[0] . 'x' . $image[1] : $error );

		if ( '' !== $stop ) {
			echo "STOP  dobavljač ograničava zahtjeve ($stop)\n";
			break 2;
		}

		if ( '' !== $next ) {
			printf( "      → %s\n", $next );
		} elseif ( R15_FOLLOW && '' !== $where ) {
			echo "FAIL  preusmjeravanje na nedopuštenu adresu se ne prati\n";
		}

		if ( '' === $next || ++$hop > R15_HOPS ) {
			$fail += '' !== $next ? 1 : 0;
			break;
		}

		$url  = $next;
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		usleep( R15_PAUSE_US );
	}

	usleep( R15_PAUSE_US );
}

echo "UKUPNO preuzeto=$ok neuspjelo=$fail već_spremljeno=$skip\n";
exit( 0 === $fail ? 0 : 1 );
