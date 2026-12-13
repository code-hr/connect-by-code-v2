<?php
/**
 * The last call to each source, by what is asked (transport, address, login), so the wizard and the
 * schedule count the same calls: a supplier's min_interval holds before a profile exists, across
 * repeated tests and for the first import. A call is claimed when it is attempted (claim(), taken
 * atomically), so a long transfer, a resumed one or a failed one counts from its start, and the
 * wizard, a supplier's cycle and a task never call the same source at once.
 *
 * The last valid download of each source (one file per source, encrypted, outside the public web
 * folder) is kept, so fetching and processing stay apart: a changed mapping is read again from it
 * at any time without calling the supplier (Fetcher), a probe within the limit reads it instead of
 * calling, and the first import starts from it. A cycle keeps a download only after it was staged
 * without error; the wizard's probe keeps one after reading all of it, but never in place of the
 * download of a supplier that has the same source (that one changes only with its own cycles). A file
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

	/** Seconds without a heartbeat after which a transfer counts as ended (its process is gone). */
	private const BUSY = 120;

	/** The source this process is calling now (claim()), and when its heartbeat was last written. */
	private static string $active = '';
	private static int $beaten    = 0;

	/** The real source: transport, address and access data; a local file (WP-CLI) by its path, as it has no address. */
	public static function key( array $source, Profile $profile ): string {
		return md5( $source['transport'] . '|' . $profile->expand( $source['url'], true ) . '|' . $profile->expand( (string) wp_json_encode( $source['auth'] ) ) . ( 'file' === $source['transport'] ? '|' . ( $source['path'] ?? '' ) : '' ) );
	}

	/**
	 * Seconds until the source may be called again: its last call's interval has passed (the longer
	 * of the caller's min_interval and the one that call was made with, so another draft or setting
	 * of the same source never shortens it) and no transfer of it is still running (busy()).
	 */
	public static function wait( string $key, int $min_interval ): int {
		return self::left( self::all()[ $key ] ?? array(), $min_interval );
	}

	/** A transfer of the source is running (its heartbeat is recent). */
	public static function busy( string $key ): bool {
		return (int) ( self::all()[ $key ]['busy'] ?? 0 ) > time() - self::BUSY;
	}

	/**
	 * Claims a call of the source now, for every caller at once (the wizard, a supplier's cycle, a
	 * task): the call counts from when it is attempted, and is busy until it ends (mark()). Null
	 * while the source may not be called; otherwise what was recorded before (for unclaim()).
	 */
	public static function claim( string $key, int $min_interval ): ?array {
		$before = null;

		self::change(
			static function ( array $all ) use ( $key, $min_interval, &$before ): ?array {
				if ( self::left( $all[ $key ] ?? array(), $min_interval ) > 0 ) {
					return null;
				}

				$before      = (array) ( $all[ $key ] ?? array() );
				$all[ $key ] = array(
					'at'   => time(),
					'gap'  => $min_interval,
					'busy' => time(),
				) + $before;

				return $all;
			}
		);

		self::$active = null !== $before ? $key : '';

		return $before;
	}

	/**
	 * The running transfer's heartbeat (Progress::bytes(), every transport's cURL callback): a
	 * transfer whose process ended stops beating, and its source is free again after BUSY seconds.
	 */
	public static function beat(): void {
		if ( '' === self::$active || time() - self::$beaten < self::BUSY / 4 ) {
			return;
		}

		$key          = self::$active;
		self::$beaten = time();

		self::change( static fn( array $all ): ?array => isset( $all[ $key ] ) ? array_merge( $all, array( $key => array_merge( $all[ $key ], array( 'busy' => time() ) ) ) ) : null );
	}

	/** No call went out after all (the transport refused before it): the claim goes. */
	public static function unclaim( string $key, array $before ): void {
		self::$active = '';

		self::change(
			static function ( array $all ) use ( $key, $before ): array {
				$all[ $key ] = $before;

				return array_filter( $all );
			}
		);
	}

	/**
	 * A call attempted at $at is over, whether it succeeded or not: its validators; no longer busy.
	 * A Retry-After lengthens the wait after this call for every caller.
	 */
	public static function mark( string $key, Fetched $fetched, int $at ): void {
		self::$active = '';

		self::change(
			static function ( array $all ) use ( $key, $fetched, $at ): array {
				$gap = (int) ( $all[ $key ]['gap'] ?? 0 );

				$all[ $key ] = array(
					'at'       => $at,
					'gap'      => $fetched->after ? max( $gap, time() + $fetched->after - $at ) : $gap,
					'etag'     => $fetched->etag,
					'modified' => $fetched->modified,
				);

				return $all;
			}
		);
	}

	/** Seconds left of a record's interval, or of its running transfer. */
	private static function left( array $last, int $min_interval ): int {
		$busy = (int) ( $last['busy'] ?? 0 );

		return max( 0, (int) ( $last['at'] ?? 0 ) + max( $min_interval, (int) ( $last['gap'] ?? 0 ) ) - time(), $busy > time() - self::BUSY ? $busy + self::BUSY - time() : 0 );
	}

	/**
	 * @param Fetched $fetched Its age is the copy's: a download read later keeps the time it was made.
	 *                         A file unpacked from a ZIP keeps its archive: the download all sources of the address share.
	 * @param bool    $replace Also in place of the kept download of a supplier with this source.
	 */
	public static function keep( string $key, Fetched $fetched, bool $replace = true ): void {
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

		if ( ! $replace && isset( $used[ self::file( $key ) ] ) && is_file( self::file( $key ) ) ) {
			return;
		}

		// Written aside and then put in place whole: the last valid download is never half replaced.
		$temp = self::file( $key ) . '.tmp';

		if ( Crypto::encrypt_file( ( $fetched->archive ?? $fetched )->file, $temp ) ) {
			chmod( $temp, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			touch( $temp, time() - $fetched->age ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
			rename( $temp, self::file( $key ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		} else {
			wp_delete_file( $temp );
		}
	}

	/**
	 * Another source of the same address (another file of its ZIP, say) was called after $since,
	 * and its download is the one kept: a source last read before that reads it without a call.
	 */
	public static function newer( string $key, int $since ): bool {
		$at = (int) ( self::all()[ $key ]['at'] ?? 0 );

		// A source that read a kept download dates it a second early at most (Fetched::$age is at least 1).
		return $at > $since + 1 && is_file( self::file( $key ) ) && filemtime( self::file( $key ) ) >= $at;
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

	/** Read from the database, not a cache: a long task must see the calls others made meanwhile. */
	private static function all(): array {
		global $wpdb;

		$all = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ) );

		return is_array( $all ) ? $all : array();
	}

	/**
	 * Changes the records atomically: written only if nobody wrote since they were read, otherwise
	 * read again and changed again. Records older than a day go, unless their wait still runs (a long
	 * Retry-After). $change returns the new records, or null to leave them as they are.
	 */
	private static function change( callable $change ): void {
		global $wpdb;

		for ( $try = 0; $try < 10; $try++ ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
			$all = maybe_unserialize( (string) $raw );
			$new = $change( array_filter( is_array( $all ) ? $all : array(), static fn( $r ) => max( (int) ( $r['at'] ?? 0 ) + DAY_IN_SECONDS, (int) ( $r['at'] ?? 0 ) + (int) ( $r['gap'] ?? 0 ) ) > time() ) );

			if ( null === $new ) {
				return;
			}

			$value = maybe_serialize( $new );
			$done  = null === $raw
				? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, $value ) )
				: $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION, $raw ) );

			if ( 1 === (int) $done || $value === $raw ) {
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );

				return;
			}
		}
	}
}
