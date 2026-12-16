<?php
/**
 * Tests and the call limits (cbc_recent): a check changes only its own records, never a real
 * supplier's. A record is changed atomically and alone (cbc_test_recent_edit()), from what is in the
 * database now, never by writing back an old copy of all records (a real cycle may have written one
 * meanwhile). cbc_test_recent_start() notes, in a file outside the process, the records as they were
 * and which wizard drafts existed; cbc_test_recent_end() returns only the records that are not a real
 * source's (a saved supplier other than test-*, or a draft that existed before the check) to how they
 * were: added ones go, changed ones get their old value back. A real source's record is never written.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

/** The records as they are in the database (no cache: other processes write them). */
function cbc_test_recent_read(): array {
	global $wpdb;

	$all = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_recent' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	return is_array( $all ) ? $all : array();
}

/**
 * Changes the records atomically: $change gets the current records and returns them changed; written
 * only if nobody wrote since they were read, otherwise read and changed again (like Recent::change()).
 */
function cbc_test_recent_edit( callable $change ): void {
	global $wpdb;

	for ( $try = 0; $try < 20; $try++ ) {
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cbc_recent' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$all = maybe_unserialize( (string) $raw );
		$new = maybe_serialize( $change( is_array( $all ) ? $all : array() ) );

		if ( $new === $raw ) {
			break;
		}

		$done = null === $raw
			? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('cbc_recent', %s, 'no')", $new ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'cbc_recent' AND option_value = %s", $new, $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( 1 === (int) $done ) {
			break;
		}
	}

	wp_cache_delete( 'cbc_recent', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/** Takes these records away (a check's own), leaving every other one as it is now. */
function cbc_test_recent_forget( array $keys ): void {
	cbc_test_recent_edit( static fn( array $all ): array => array_diff_key( $all, array_flip( $keys ) ) );
}

/** Wizard drafts in the database now, by option name. */
function cbc_test_recent_drafts(): array {
	global $wpdb;

	return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . \ConnectByCode\Admin\Probe::DRAFT ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/** Before the check changes anything: the records and the drafts as they are, to $file. */
function cbc_test_recent_start( string $file ): void {
	file_put_contents( $file, wp_json_encode( array( 'records' => cbc_test_recent_read(), 'drafts' => cbc_test_recent_drafts() ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
}

/** The records of real sources: saved suppliers other than test-*, and drafts that existed before the check. */
function cbc_test_recent_real( array $drafts ): array {
	$keys = array();

	foreach ( array_keys( \ConnectByCode\Profile\Profiles::all() ) as $id ) {
		$profile = str_starts_with( (string) $id, 'test-' ) ? null : \ConnectByCode\Profile\Profiles::get( (string) $id );
		if ( $profile ) {
			foreach ( $profile->sources as $source ) {
				$keys[] = \ConnectByCode\Source\Recent::key( $source, $profile );
			}
		}
	}

	foreach ( array_intersect( $drafts, cbc_test_recent_drafts() ) as $name ) {
		$draft = get_transient( substr( $name, strlen( '_transient_' ) ) ); // Any user's draft, not only the current one's (Probe::load()).
		$draft = is_array( $draft ) ? $draft : null;

		try {
			$profile = $draft ? \ConnectByCode\Admin\Probe::profile( $draft ) : null;
		} catch ( \Throwable $e ) {
			$profile = null;
		}

		foreach ( $profile ? $profile->sources : array() as $source ) {
			$keys[] = \ConnectByCode\Source\Recent::key( $source, $profile );
		}
	}

	return array_unique( $keys );
}

/**
 * After the check (also when it failed): every record that is not a real source's gets its value
 * from before the check, or goes if it had none (or is older than a day); a real source's record is
 * not written. Returns [ records returned, 'ok' or which test records still differ, read again ].
 */
function cbc_test_recent_end( string $file ): array {
	$start = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$was   = (array) ( $start['records'] ?? array() );
	$real  = array_flip( cbc_test_recent_real( (array) ( $start['drafts'] ?? array() ) ) );
	$back  = 0;

	cbc_test_recent_edit(
		static function ( array $all ) use ( $was, $real, &$back ): array {
			$back = 0;

			foreach ( array_keys( $all + $was ) as $key ) {
				if ( isset( $real[ $key ] ) || ( $all[ $key ] ?? null ) === ( $was[ $key ] ?? null ) ) {
					continue;
				}

				++$back;

				// A record older than a day goes as the plugin drops it (Recent::change()), unless its wait still runs.
				$at = (int) ( $was[ $key ]['at'] ?? 0 );
				if ( isset( $was[ $key ] ) && max( $at + DAY_IN_SECONDS, $at + (int) ( $was[ $key ]['gap'] ?? 0 ) ) > time() ) {
					$all[ $key ] = $was[ $key ];
				} else {
					unset( $all[ $key ] );
				}
			}

			return $all;
		}
	);

	$now  = cbc_test_recent_read();
	$diff = array();

	foreach ( array_keys( $now ) as $key ) {
		// A real source's record may move on its own (a real cycle); a test record must be as before or gone.
		if ( ! isset( $real[ $key ] ) && isset( $now[ $key ] ) && $now[ $key ] !== ( $was[ $key ] ?? null ) ) {
			$diff[] = substr( (string) $key, 0, 8 );
		}
	}

	return array( $back, $diff ? 'razlikuje se: ' . implode( ',', $diff ) : 'ok' );
}

/*
 * SFTP fingerprints (cbc_host_keys, Host_Keys) and their warnings (Alerts, code host_key): a check
 * that confirms a test server's key or settles profiles notes both as they were, in a file outside
 * the process, and puts them back after (also when it failed), read again from the database.
 */

function cbc_test_host_keys_read(): array {
	global $wpdb;

	$out = array();

	foreach ( array( 'cbc_host_keys', 'cbc_alerts' ) as $name ) {
		$value        = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out[ $name ] = is_array( $value ) ? $value : null;
	}

	$out['alerts'] = array_filter( array_map( static fn( $codes ) => $codes['host_key'] ?? null, (array) $out['cbc_alerts'] ) );
	unset( $out['cbc_alerts'] );

	return $out;
}

/** Notes them; a check's own servers (local, *.invalid) start unknown, no key left from an earlier run; real ones stay. */
function cbc_test_host_keys_start( string $file ): void {
	$was = cbc_test_host_keys_read();

	file_put_contents( $file, wp_json_encode( $was ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	$own = static fn( string $server ): bool => (bool) preg_match( '/^(localhost|127\.0\.0\.1|[a-z0-9.-]+\.invalid):\d+$/', $server );
	update_option( 'cbc_host_keys', array_filter( (array) $was['cbc_host_keys'], static fn( $server ) => ! $own( (string) $server ), ARRAY_FILTER_USE_KEY ), false );
	wp_cache_delete( 'cbc_host_keys', 'options' );
}

/** Back as they were; 'ok' or what still differs. */
function cbc_test_host_keys_end( string $file ): string {
	$was = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	wp_cache_delete( 'cbc_host_keys', 'options' );
	wp_cache_delete( 'cbc_alerts', 'options' );
	wp_cache_delete( 'alloptions', 'options' );

	if ( null === $was['cbc_host_keys'] ) {
		delete_option( 'cbc_host_keys' );
	} else {
		update_option( 'cbc_host_keys', $was['cbc_host_keys'], false );
	}

	$now = cbc_test_host_keys_read();

	foreach ( array_keys( (array) $now['alerts'] + (array) $was['alerts'] ) as $supplier ) {
		if ( isset( $was['alerts'][ $supplier ] ) ) {
			\ConnectByCode\Support\Alerts::set( (string) $supplier, 'host_key', (string) $was['alerts'][ $supplier ]['message'] );
		} else {
			\ConnectByCode\Support\Alerts::clear( (string) $supplier, 'host_key' );
		}
	}

	wp_cache_delete( 'cbc_host_keys', 'options' );
	wp_cache_delete( 'cbc_alerts', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$now = cbc_test_host_keys_read();

	return wp_json_encode( array( $now['cbc_host_keys'], array_map( static fn( $a ) => $a['message'], (array) $now['alerts'] ) ) ) === wp_json_encode( array( $was['cbc_host_keys'], array_map( static fn( $a ) => $a['message'], (array) $was['alerts'] ) ) ) ? 'ok' : 'razlikuje se';
}
