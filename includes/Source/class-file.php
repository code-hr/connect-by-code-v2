<?php
/**
 * A local file, for WP-CLI only (detection and test fixtures). Never reachable from a request,
 * so a profile cannot be used to read files from the server.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class File implements Source_Interface {

	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		return self::open( $source['path'] );
	}

	/**
	 * @param string $path Absolute, or relative to the plugin folder.
	 */
	public static function open( string $path ): Fetched {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return Fetched::failed( __( 'Lokalne datoteke mogu se čitati samo iz WP-CLI-ja.', 'connect-by-code' ) );
		}

		$file = path_is_absolute( $path ) ? $path : CBC_PATH . ltrim( $path, '/' );

		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			/* translators: %s: file path */
			return Fetched::failed( sprintf( __( 'Datoteka %s ne postoji ili nije čitljiva.', 'connect-by-code' ), $path ) );
		}

		if ( 0 === filesize( $file ) ) {
			return Fetched::failed( __( 'Datoteka je prazna.', 'connect-by-code' ) );
		}

		$fetched         = new Fetched( Fetched::OK, $file );
		$fetched->called = false; // Not a call to any supplier.

		return $fetched;
	}
}
