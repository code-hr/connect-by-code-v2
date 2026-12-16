<?php
/**
 * P4 teardown (steps.php teardown SBX): the test's tables, files, jobs, claims and options go; the options
 * the test license and housekeeping wrote return to the copy taken before the first step (SBX/before.json,
 * written by another process). The shell then compares the shop with the start from a new process.
 */

use ConnectByCode\Hub\Catalog\Files;

global $wpdb;

$sbx = (string) ( $args[1] ?? '' );

if ( ! str_contains( $sbx, '/cbc-sandbox/korak-2-1-p4.' ) || ! is_file( $sbx . '/before.json' ) ) {
	echo "FAIL  teardown: nema kopije stanja trgovine\n";

	return;
}

$before = json_decode( (string) file_get_contents( $sbx . '/before.json' ), true );

cbc_p3_private( $sbx . '/private' );
Files::remove_all();

$prefix        = $wpdb->prefix;
$wpdb->prefix .= CBC_P2_PREFIX;
cbc_p2_drop();
$wpdb->prefix = $prefix;

cbc_p4_release( $sbx );

// Only the test's: its hold actions, jobs of its connections (numbered from CBC_P4_FIRST) and the jobs without a
// connection that were queued after the start (the schedule check, housekeeping). The shop's own stay.
$schedule = false;

foreach ( $wpdb->get_results( "SELECT action_id, hook, args FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' OR hook LIKE 'cbc\\_p4\\_%'", ARRAY_A ) as $action ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$plain = ! str_contains( (string) $action['args'], 'connection' );

	if ( str_starts_with( (string) $action['hook'], 'cbc_p4_' ) || cbc_p4_ours( (string) $action['args'] ) || ( $plain && (int) $action['action_id'] > (int) $before['action_id'] ) ) {
		ActionScheduler::store()->delete_action( (string) $action['action_id'] );
		$schedule = $schedule || 'cbc_hub_schedule' === $action['hook'];
	}
}

foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'cbc\\_hub\\_run\\_%' OR option_name LIKE 'cbc\\_hub\\_lookup\\_%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( preg_match( '/_(\d+)(?:_[a-z-]+)?$/', $name, $m ) && (int) $m[1] >= CBC_P4_FIRST ) {
		delete_option( $name );
	}
}

// The shop's own schedule check, if the test took one the shop had queued meanwhile.
if ( $schedule && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_hub_connections" ) > 0 ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	\ConnectByCode\Hub\Schedule::soon();
}

foreach ( (array) $before['options'] as $name => $value ) {
	false === $value ? delete_option( $name ) : update_option( $name, $value, false );
}

// The test license's log lines (written before the test tables are in use); nothing else of the shop's log.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_logs WHERE id > %d AND supplier = '' AND event LIKE %s", (int) $before['log_id'], 'license.%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
delete_transient( 'cbc_license_dropped' );
delete_transient( 'cbc_hub_health' );

echo "OK    teardown: testne tablice, datoteke, poslovi i opcije uklonjeni\n";
