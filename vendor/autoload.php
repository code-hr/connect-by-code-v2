<?php
/**
 * Loads the bundled libraries (vendor/README.md), only when they are needed (Sftp, Crypto files without native sodium). Their
 * namespaces carry the plugin's prefix, so another plugin's copy of the same library never meets ours.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class ): void {
		$roots = array(
			'ConnectByCode\\Vendor\\phpseclib3\\'             => __DIR__ . '/phpseclib/',
			'ConnectByCode\\Vendor\\ParagonIE\\ConstantTime\\' => __DIR__ . '/paragonie-constant-time/',
			'ConnectByCode\\Vendor\\Defuse\\Crypto\\'          => __DIR__ . '/defuse-php-encryption/',
		);

		foreach ( $roots as $prefix => $dir ) {
			if ( str_starts_with( $class, $prefix ) ) {
				$file = $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';

				if ( is_file( $file ) ) {
					require $file;
				}

				return;
			}
		}
	}
);
