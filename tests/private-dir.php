<?php
/**
 * Gives a test its own private folder (certificates, kept downloads) in place of the shop's, so the
 * shop's own files are out of reach by construction. Certs::dir() reads CBC_PRIVATE_DIR on every
 * call, so defining it before the first use in a PHP process is enough. Used by tests/run.php and
 * tests/manual/korak-6.sh, korak-7.sh, korak-8.sh.
 *
 *     $shop = cbc_test_private_dir( "{$work}/private" ); // '' when no folder is given: a temp one
 *     …
 *     cbc_test_private_state( $shop ) === $before;        // the shop's folder is as it was
 *
 * @package ConnectByCode
 */

use ConnectByCode\Source\Certs;

defined( 'WP_CLI' ) || exit;

if ( ! function_exists( 'cbc_test_private_dir' ) ) {
	/**
	 * @param string $dir Test folder; '' makes a temp one, removed when the process ends.
	 * @return string The shop's own private folder.
	 */
	function cbc_test_private_dir( string $dir = '' ): string {
		static $shop = null;

		if ( null !== $shop ) {
			return $shop;
		}

		if ( defined( 'CBC_PRIVATE_DIR' ) ) {
			// Set in wp-config: that is the shop's own folder, and a test cannot move away from it.
			WP_CLI::error( 'CBC_PRIVATE_DIR je postavljen u wp-config.php: test ne može koristiti zasebnu privatnu mapu.' );
		}

		$shop = Certs::dir();
		$temp = '' === $dir;
		$dir  = $temp ? get_temp_dir() . 'cbc-test-private-' . wp_generate_password( 8, false ) : $dir;

		define( 'CBC_PRIVATE_DIR', $dir );
		wp_mkdir_p( $dir );
		chmod( $dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		if ( $temp ) {
			register_shutdown_function(
				static function () use ( $dir ): void {
					array_map( 'wp_delete_file', (array) glob( $dir . '/{,.}[!.]*', GLOB_BRACE ) );
					@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			);
		}

		return $shop;
	}

	/** Names, sizes and times of the files in a folder, as one hash. */
	function cbc_test_private_state( string $dir ): string {
		$files = array();

		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			$files[] = basename( $file ) . ':' . filesize( $file ) . ':' . filemtime( $file );
		}

		sort( $files );

		return md5( implode( "\n", $files ) );
	}
}
