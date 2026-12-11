<?php
/**
 * The last call to each source, by what is asked (transport, address, login), so the wizard and the
 * schedule count the same calls: a supplier's min_interval holds before a profile exists, across
 * repeated tests and for the first import.
 *
 * The last valid download of each source (one file per source, encrypted, outside the public web
 * folder) is kept, so fetching and processing stay apart: a changed mapping is read again from it
 * at any time without calling the supplier (Fetcher), a probe within the limit reads it instead of
 * calling, and the first import starts from it. A cycle keeps a download only after it was staged
 * without error; the wizard's probe keeps a whole one (never one cut at the sample's limit). A file
 * whose source no supplier has any more goes after a day (deleted and added again within the day,
 * the supplier still starts from it).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Recent {

	public const TTL = DAY_IN_SECONDS;

	private const OPTION = 'cbc_recent';

	public static function key( array $source, Profile $profile ): string {
		return md5( $source['transport'] . '|' . $profile->expand( $source['url'], true ) . '|' . $profile->expand( (string) wp_json_encode( $source['auth'] ) ) );
	}

	/** Seconds until the source may be called again. */
	public static function wait( string $key, int $min_interval ): int {
		return max( 0, (int) ( self::all()[ $key ]['at'] ?? 0 ) + $min_interval - time() );
	}

	/** A call was made, whether it succeeded or not. */
	public static function mark( string $key, Fetched $fetched ): void {
		$all = array_filter( self::all(), static fn( $r ) => $r['at'] > time() - DAY_IN_SECONDS );

		$all[ $key ] = array(
			'at'       => time(),
			'etag'     => $fetched->etag,
			'modified' => $fetched->modified,
		);

		update_option( self::OPTION, $all, false );
	}

	public static function keep( string $key, Fetched $fetched ): void {
		global $wpdb;

		// The profiles as stored, not a filtered view of them: no supplier may lose its kept download.
		$stored = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_profiles' ) ) );
		$used   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $id => $data ) {
			try {
				$profile = Profile::from_array( (array) $data, Profiles::values( (string) $id ) );
			} catch ( \Throwable $e ) {
				continue;
			}

			foreach ( $profile->sources as $source ) {
				$used[ self::file( self::key( $source, $profile ) ) ] = true;
			}
		}

		foreach ( (array) glob( Certs::dir( true ) . '/feed-*.bin' ) as $old ) {
			if ( ! isset( $used[ $old ] ) && filemtime( $old ) < time() - self::TTL ) {
				wp_delete_file( $old );
			}
		}

		Crypto::encrypt_file( $fetched->file, self::file( $key ) );
		chmod( self::file( $key ), 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	}

	/** The supplier answered "not modified": the kept download is still the feed. */
	public static function touch( string $key ): void {
		if ( is_file( self::file( $key ) ) ) {
			touch( self::file( $key ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
	}

	/**
	 * The kept download as a temp file.
	 *
	 * @param int $max_age Seconds; 0: any age (the last valid download, to read a source again).
	 */
	public static function kept( string $key, int $max_age = self::TTL ): ?Fetched {
		$file = self::file( $key );

		if ( ! is_file( $file ) || ( $max_age > 0 && filemtime( $file ) < time() - $max_age ) ) {
			return null;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$temp = wp_tempnam( 'cbc-feed' );
		$last = self::all()[ $key ] ?? array();
		$age  = max( 1, time() - (int) filemtime( $file ) );
		$ok   = Crypto::decrypt_file( $file, $temp );

		if ( ! $ok ) {
			wp_delete_file( $file );
			wp_delete_file( $temp );

			return null;
		}

		$fetched      = new Fetched( Fetched::OK, $temp, true, '', (string) ( $last['etag'] ?? '' ), (string) ( $last['modified'] ?? '' ) );
		$fetched->age = $age;

		return $fetched;
	}

	private static function file( string $key ): string {
		return Certs::dir() . "/feed-{$key}.bin";
	}

	private static function all(): array {
		$all = get_option( self::OPTION, array() );

		return is_array( $all ) ? $all : array();
	}
}
