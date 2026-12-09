<?php
/**
 * The last call to each source, by what is asked (transport, address, login), so the wizard and the
 * schedule count the same calls: a supplier's min_interval holds before a profile exists, across
 * repeated tests and for the first import. The last whole download of a limited source is kept for
 * a day, encrypted, outside the public web folder: a probe within the limit reads it instead of
 * calling, also after the supplier was deleted and added again, and the first import starts from it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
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
		foreach ( (array) glob( Certs::dir( true ) . '/feed-*.bin' ) as $old ) {
			if ( filemtime( $old ) < time() - self::TTL ) {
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

	/** The kept download as a temp file, while it is fresh. */
	public static function kept( string $key ): ?Fetched {
		$file = self::file( $key );

		if ( ! is_file( $file ) || filemtime( $file ) < time() - self::TTL ) {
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
