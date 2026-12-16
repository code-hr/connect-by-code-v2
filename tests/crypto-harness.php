<?php
/**
 * Crypto without WordPress, for tests/manual/korak-2-0-2-sodium.sh: a fixed test salt, WordPress's
 * own sodium_compat when the sodium extension is missing (as wp-includes/compat.php loads it).
 *
 *   php crypto-harness.php <wp-root> <work-dir> <step> [args]
 *
 * Steps write into or read from the work dir, so one PHP (with or without sodium) reads what another wrote.
 */

[ , $wp, $work, $step ] = $argv + array( '', '', '', '' );

define( 'ABSPATH', rtrim( $wp, '/' ) . '/' );
define( 'CBC_PATH', dirname( __DIR__ ) . '/' );

if ( ! function_exists( 'sodium_crypto_box' ) ) {
	require ABSPATH . 'wp-includes/sodium_compat/autoload.php';
}

function wp_salt( $scheme = 'auth' ) {
	return getenv( 'CBC_TEST_SALT' ) ?: 'cbc-test-salt-only-for-this-test';
}

function wp_delete_file( $file ) {
	@unlink( $file ); // phpcs:ignore -- test stub of WordPress's own.
}

require CBC_PATH . 'includes/Support/class-crypto.php';

use ConnectByCode\Support\Crypto;

$env = Crypto::native() ? 'native' : 'compat';

switch ( $step ) {
	case 'env':
		echo $env, '|', extension_loaded( 'openssl' ) ? 'openssl' : '-', '|', function_exists( 'sodium_crypto_secretbox' ) ? 'secretbox' : '-', "\n";
		break;

	case 'value-write':
		file_put_contents( "$work/value-$env.txt", Crypto::encrypt( 'lozinka ščćžđ ' . $env ) );
		echo "ok\n";
		break;

	case 'value-read':
		echo Crypto::decrypt( (string) file_get_contents( "$work/value-{$argv[4]}.txt" ) ), "\n";
		break;

	case 'file-write':
		// $argv[4]: plain file; writes <plain>.<env>.enc
		echo Crypto::encrypt_file( $argv[4], "{$argv[4]}.$env.enc" ) ? 'ok' : 'fail', "\n";
		break;

	case 'file-read':
		// $argv[4]: encrypted file; $argv[5]: out
		echo Crypto::decrypt_file( $argv[4], $argv[5] ) ? 'ok' : 'fail', "\n";
		break;

	case 'stream-write':
		// Raw secretstream through whatever sodium this PHP has (the path without OpenSSL), libsodium tags.
		$key            = hash( 'sha256', wp_salt(), true );
		[ $st, $header ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
		$out            = $header . sodium_crypto_secretstream_xchacha20poly1305_push( $st, str_repeat( 'a', 65536 ), '', 0 ) . sodium_crypto_secretstream_xchacha20poly1305_push( $st, 'kraj', '', 3 );
		file_put_contents( "$work/stream-$env.enc", $out );
		echo "ok\n";
		break;

	case 'bench':
		// $argv[4]: plain file; encrypt, decrypt, compare; seconds, MB/s and peak memory.
		$size = filesize( $argv[4] );
		$t    = microtime( true );
		$ok1  = Crypto::encrypt_file( $argv[4], "{$argv[4]}.b.enc" );
		$enc  = microtime( true ) - $t;
		$t    = microtime( true );
		$ok2  = Crypto::decrypt_file( "{$argv[4]}.b.enc", "{$argv[4]}.b.out" );
		$dec  = microtime( true ) - $t;
		$same = $ok1 && $ok2 && hash_file( 'sha256', $argv[4] ) === hash_file( 'sha256', "{$argv[4]}.b.out" );
		@unlink( "{$argv[4]}.b.enc" );
		@unlink( "{$argv[4]}.b.out" );
		printf( "%s|%d MB|šifriranje %.1f s (%.0f MB/s)|dešifriranje %.1f s (%.0f MB/s)|vrh memorije %.1f MB|%s\n", $env, $size / 1048576, $enc, $size / 1048576 / max( $enc, 0.001 ), $dec, $size / 1048576 / max( $dec, 0.001 ), memory_get_peak_usage( true ) / 1048576, $same ? 'isto' : 'RAZLIKA' );
		break;
}
