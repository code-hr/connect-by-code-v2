<?php
/**
 * R17 C: the plugin without native sodium (korak-r17.sh C). Phases: native (with the extension: a value and a
 * 20 MB file encrypted natively), compat (every sodium_* function disabled, tests/lib/nosodium-php.sh: reads the
 * native ones, encrypts its own, activates a signed test license, refuses a forged signature), back (native
 * again: reads what compat wrote). Only the sandbox's own options and files.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Suppliers\Certificate;
use ConnectByCode\License\License;
use ConnectByCode\Support\Crypto;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r17' );

require __DIR__ . '/../r10/lib.php';
require __DIR__ . '/../p2/local-env.php';

$phase  = (string) ( $args[0] ?? '' );
$native = ( new ReflectionMethod( Crypto::class, 'native' ) )->invoke( null );
$inner  = function_exists( 'sodium_crypto_sign_verify_detached' ) && ( new ReflectionFunction( 'sodium_crypto_sign_verify_detached' ) )->isInternal();
$dir    = R10_DIR;

/** A 20 MB file of random bytes; returns its sha256. */
$make = static function ( string $file ): string {
	$h = fopen( $file, 'wb' );
	for ( $i = 0; $i < 20; $i++ ) {
		fwrite( $h, random_bytes( 1048576 ) );
	}
	fclose( $h );

	return hash_file( 'sha256', $file );
};

/** Decrypts $from and compares with the plain file's sha256 in $sha. */
$read = static function ( string $from, string $sha ) use ( $dir ): array {
	$start = microtime( true );
	$ok    = Crypto::decrypt_file( $from, $dir . '/out.bin' ) && hash_file( 'sha256', $dir . '/out.bin' ) === $sha;
	@unlink( $dir . '/out.bin' );

	return array( $ok, sprintf( '%.1f s', microtime( true ) - $start ) );
};

if ( 'native' === $phase ) {
	r10_check( $inner && $native, 'nativni sodium u ovom procesu (usporedba)' );
	file_put_contents( $dir . '/native.txt', Crypto::encrypt( 'vrijednost-nativno' ) );
	file_put_contents( $dir . '/native.sha', $make( $dir . '/native.bin' ) );
	r10_check( Crypto::encrypt_file( $dir . '/native.bin', $dir . '/native.enc' ), 'nativno: šifrirana datoteka 20 MB' );
	unlink( $dir . '/native.bin' );
}

if ( 'compat' === $phase ) {
	$real = ! extension_loaded( 'sodium' );
	r10_check(
		! $inner && ! $native && ( $real || ParagonIE_Sodium_Compat::$disableFallbackForUnitTests ),
		$real ? 'PHP stvarno bez ekstenzije sodium (' . PHP_VERSION . '): funkcije su sodium_compat iz WordPressa, Crypto bez nativnog puta' : 'aproksimacija: funkcije sodium_* isključene, sodium_compat u PHP-u, Crypto bez nativnog puta'
	);
	echo $real ? "INFO  PHP bez ekstenzije sodium: " . PHP_BINARY . "\n" : '';
	r10_check( 'vrijednost-nativno' === Crypto::decrypt( (string) file_get_contents( $dir . '/native.txt' ) ), 'bez sodiuma: čita vrijednost šifriranu nativno (pristupni podaci, licenca)' );
	list( $ok, $took ) = $read( $dir . '/native.enc', (string) file_get_contents( $dir . '/native.sha' ) );
	r10_check( $ok, 'bez sodiuma: čita datoteku 20 MB šifriranu nativno', $took );

	file_put_contents( $dir . '/compat.txt', Crypto::encrypt( 'vrijednost-compat' ) );
	file_put_contents( $dir . '/compat.sha', $make( $dir . '/compat.bin' ) );
	$start = microtime( true );
	$ok    = Crypto::encrypt_file( $dir . '/compat.bin', $dir . '/compat.enc' );
	r10_check( $ok, 'bez sodiuma: šifrira datoteku 20 MB (defuse)', sprintf( '%.1f s', microtime( true ) - $start ) );
	unlink( $dir . '/compat.bin' );
	list( $ok, $took ) = $read( $dir . '/compat.enc', (string) file_get_contents( $dir . '/compat.sha' ) );
	r10_check( $ok, 'bez sodiuma: čita vlastitu šifriranu datoteku', $took );
	$bad = $dir . '/bad.enc';
	copy( $dir . '/compat.enc', $bad );
	$h = fopen( $bad, 'r+b' );
	fseek( $h, 4096 );
	fwrite( $h, 'X' );
	fclose( $h );
	r10_check( ! Crypto::decrypt_file( $bad, $dir . '/out.bin' ) && ! file_exists( $dir . '/out.bin' ), 'bez sodiuma: izmijenjena datoteka se odbija, ništa se ne piše' );
	unlink( $bad );

	// A client certificate as the shop uploads it (.p12 with a password) and the connection that keeps it:
	// the credentials are stored encrypted (Connections::save()) and read back for the supplier call.
	// Its own minimal OpenSSL configuration: a PHP build may have no openssl.cnf (the test's OpenSSL 1.1.1).
	$cnf = array( 'config' => $dir . '/r17-openssl.cnf' );
	file_put_contents( $cnf['config'], "[req]\ndistinguished_name = dn\n[dn]\n" );
	$key  = openssl_pkey_new( $cnf + array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	$x509 = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'cbc-r17-client' ), $key, $cnf ), null, $key, 30, $cnf );
	unlink( $cnf['config'] );
	openssl_pkcs12_export( $x509, $p12, $key, 'r17-pin' );
	$cert = Certificate::from_p12( $p12, 'r17-pin' );
	Connections::save( 'r17cert', $cert + array( 'url' => 'https://cert.cbc-r10.invalid/feed' ), Certificate::expires_at( $cert['cert'] ) );
	$row  = Connections::find( 'r17cert' );
	$back = null === $row ? array() : Connections::credentials( $row );
	r10_check( null !== $row && false === strpos( (string) $row['credentials'], 'PRIVATE KEY' ) && $cert['key'] === ( $back['key'] ?? '' ) && $cert['cert'] === ( $back['cert'] ?? '' ), 'bez sodiuma: certifikat (.p12) spremljen šifrirano s vezom i pročitan' );
	$files = Certificate::write( $back );
	r10_check( is_file( $files['key'] ) && openssl_x509_check_private_key( (string) file_get_contents( $files['cert'] ), (string) file_get_contents( $files['key'] ) ), 'bez sodiuma: certifikat i ključ za poziv (privremene datoteke) odgovaraju' );
	Certificate::delete( $files );
	null === $row || Connections::remove( (int) $row['id'] );

	// The real activation path: a signed answer, verified with Ed25519 through sodium_compat.
	$start = microtime( true );
	cbc_p2_license( 'business' );
	r10_check( License::is_active() && null === License::suppliers_limit(), 'bez sodiuma: aktivacija potpisanom licencom (Ed25519 provjera, prava Business)', sprintf( '%.2f s', microtime( true ) - $start ) );
	$secret = new ReflectionMethod( License::class, 'secret' );
	$secret->setAccessible( true ); // PHP 8.0 (from 8.1 it does nothing).
	r10_check( 'CC-TEST-P200-0001' === $secret->invoke( null, 'key' ), 'bez sodiuma: ključ licence spremljen šifrirano i pročitan' );

	$verified = new ReflectionMethod( License::class, 'verified' );
	$verified->setAccessible( true );
	$host     = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$rights   = array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true );
	$body     = array( 'plan' => 'business', 'lifetime' => false, 'expires_at' => time() + DAY_IN_SECONDS, 'issued_at' => time(), 'rights' => $rights );
	$other    = sodium_crypto_sign_keypair();
	$body['signature_v2'] = sodium_bin2base64( sodium_crypto_sign_detached( License::text( 'CC-TEST-P200-0001', $host, 'business', $rights, false, (int) $body['expires_at'], (int) $body['issued_at'] ), sodium_crypto_sign_secretkey( $other ) ), SODIUM_BASE64_VARIANT_ORIGINAL );
	r10_check( false === $verified->invoke( null, 'CC-TEST-P200-0001', $body ), 'bez sodiuma: potpis drugim ključem se odbija' );
	$body['signature_v2'] = base64_encode( str_repeat( "\0", 64 ) );
	r10_check( false === $verified->invoke( null, 'CC-TEST-P200-0001', $body ), 'bez sodiuma: neispravan potpis se odbija' );
}

if ( 'back' === $phase ) {
	r10_check( $inner && $native, 'ponovno nativni sodium' );
	r10_check( 'vrijednost-compat' === Crypto::decrypt( (string) file_get_contents( $dir . '/compat.txt' ) ), 'nativno: čita vrijednost šifriranu bez sodiuma' );
	list( $ok, $took ) = $read( $dir . '/compat.enc', (string) file_get_contents( $dir . '/compat.sha' ) );
	r10_check( $ok, 'nativno: čita datoteku šifriranu bez sodiuma', $took );
	foreach ( array( 'native.txt', 'native.sha', 'native.enc', 'compat.txt', 'compat.sha', 'compat.enc' ) as $file ) {
		@unlink( $dir . '/' . $file );
	}
}

echo "SUMMARY\n";
