<?php
/**
 * PSR-4-like autoloader for ConnectByCode classes.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode;

defined( 'ABSPATH' ) || exit;

class Autoloader {

	private const PREFIX = 'ConnectByCode\\';

	/**
	 * Register the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'load' ) );
	}

	/**
	 * Load a class file if it belongs to this plugin.
	 *
	 * Maps ConnectByCode\Support\Crypto         -> includes/Support/class-crypto.php
	 *      ConnectByCode\Source\Source_Interface -> includes/Source/interface-source.php
	 *
	 * @param string $class Fully-qualified class name.
	 */
	public static function load( string $class ): void {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}

		$relative   = substr( $class, strlen( self::PREFIX ) );
		$parts      = explode( '\\', $relative );
		$class_name = array_pop( $parts );

		if ( str_ends_with( $class_name, '_Interface' ) ) {
			$base = substr( $class_name, 0, -10 );
			$file = 'interface-' . str_replace( '_', '-', strtolower( $base ) ) . '.php';
		} else {
			$file = 'class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';
		}

		$directory = CBC_PATH . 'includes/';

		if ( ! empty( $parts ) ) {
			$directory .= implode( '/', $parts ) . '/';
		}

		$path = $directory . $file;

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
