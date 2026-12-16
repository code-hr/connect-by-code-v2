<?php
/**
 * Test only (CBC_SODIUM_DISABLED, R17): with every sodium_* function disabled the extension still counts as
 * loaded, and sodium_compat would call the "native" function, which is then itself (endless recursion).
 * Loads WordPress's sodium_compat first and makes it use its own PHP code, as on a host without the extension.
 * Never loaded by the plugin.
 */

$cbc_root = getenv( 'CBC_WP_ROOT' );

// Without CBC_WP_ROOT: WP-CLI's --path, else the current folder (php -S in the WordPress root), so the same
// copy of sodium_compat is loaded that WordPress itself loads later (require_once of one file).
if ( ! is_string( $cbc_root ) || '' === $cbc_root ) {
	$cbc_root = (string) getcwd();
	foreach ( (array) ( $_SERVER['argv'] ?? array() ) as $cbc_arg ) {
		if ( is_string( $cbc_arg ) && str_starts_with( $cbc_arg, '--path=' ) ) {
			$cbc_root = substr( $cbc_arg, 7 );
		}
	}

	// Plain php outside WordPress (a test's key generation): the WordPress this plugin lives in.
	if ( ! is_file( $cbc_root . '/wp-includes/sodium_compat/autoload.php' ) ) {
		$cbc_root = dirname( __DIR__, 4 );
	}
}

if ( is_string( $cbc_root ) && is_file( $cbc_root . '/wp-includes/sodium_compat/autoload.php' ) ) {
	require_once $cbc_root . '/wp-includes/sodium_compat/autoload.php';
	ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;
}
