<?php
/**
 * Shared by the local P3 runs: supplier addresses go to the fixture server, the local hub's jobs run in
 * this process, and the shop's own queue runners wait while the test holds a claim.
 */

/**
 * The test's own private folder for supplier files; a shop that sets CBC_PRIVATE_DIR itself is not tested.
 */
function cbc_p3_private( string $dir ): void {
	if ( defined( 'CBC_PRIVATE_DIR' ) || ! str_contains( $dir, '/cbc-sandbox/korak-2-1-p' ) ) {
		throw new RuntimeException( 'CBC_PRIVATE_DIR je već postavljen: test ne smije pisati u mapu trgovine.' );
	}

	define( 'CBC_PRIVATE_DIR', $dir );
}

/**
 * https://HOST/path?query of a supplier → http://127.0.0.1:FIX/HOST/path?query, with the same arguments
 * (streamed file, headers). Own feeds already name localhost and pass as they are.
 */
function cbc_p3_net( int $fix ): void {
	// The license is active by now; from here on nothing leaves the loopback.
	remove_all_filters( 'pre_http_request' );
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) {
			if ( false !== $pre || in_array( wp_parse_url( $url, PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
				return $pre;
			}

			return new WP_Error( 'http_request_failed', 'CBC test P3: bez HTTP zahtjeva izvan 127.0.0.1 (' . wp_parse_url( $url, PHP_URL_HOST ) . ')' );
		},
		20,
		3
	);
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( $fix ) {
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );

			if ( false !== $pre || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! in_array( $host, array( 'services.it4profit.com', 'www.microline.hr', 'b2b.also.com', 'cby.also.com', 'b2b.msan.hr' ), true ) ) {
				return $pre;
			}

			$args['reject_unsafe_urls'] = false;

			return wp_remote_request( (string) preg_replace( '#^https://#', 'http://127.0.0.1:' . $fix . '/', $url ), $args );
		},
		5,
		3
	);
}

/**
 * Every due cbc_hub_* job (not the schedule check of P4), round by round, as the Hub's worker ran its queue; waits (Retry_Later,
 * a retry after an error) are skipped between rounds.
 *
 * @return array{rounds: list<list<string>>, failed: list<string>}
 */
function cbc_p3_drain(): array {
	global $wpdb;

	$table  = $wpdb->actionscheduler_actions;
	$failed = static fn (): array => array_map( 'intval', $wpdb->get_col( "SELECT action_id FROM {$table} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'failed'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$before = $failed();
	$rounds = array();

	for ( $i = 0; $i < 8; $i++ ) {
		$queued = $wpdb->get_col( "SELECT hook FROM {$table} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY action_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( array() === $queued ) {
			break;
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook LIKE 'cbc\\_hub\\_%%' AND hook <> 'cbc_hub_schedule' AND status = 'pending'", gmdate( 'Y-m-d H:i:s' ), current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// What a job queues at once runs in the same round, as with the Hub's worker.
		for ( $guard = 0; $guard < 200; $guard++ ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT action_id FROM {$table} WHERE hook LIKE 'cbc\\_hub\\_%%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' AND scheduled_date_gmt <= %s ORDER BY action_id LIMIT 1", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( 0 === $id ) {
				break;
			}

			ActionScheduler_QueueRunner::instance()->process_action( $id, 'cbc-p3' );
			ActionScheduler::store()->get_status( $id ); // The store keeps no cache; the row is final now.
		}

		$rounds[] = array_map( static fn ( string $hook ): string => substr( $hook, strlen( 'cbc_hub_' ) ), $queued );
	}

	$new = array();

	foreach ( array_diff( $failed(), $before ) as $id ) {
		$new[] = substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), strlen( 'cbc_hub_' ) );
	}

	return array( 'rounds' => $rounds, 'failed' => $new );
}

/**
 * A claim on a placeholder action: Action Scheduler starts no other batch while one is held (one
 * concurrent batch by default), so neither WP-Cron nor the async runner of the shop runs the test's jobs.
 */
function cbc_p3_hold(): array {
	$id    = as_schedule_single_action( time() + YEAR_IN_SECONDS, 'cbc_p3_hold', array(), 'cbc-p3' );
	$claim = ActionScheduler::store()->stake_claim( 1, as_get_datetime_object( time() + 2 * YEAR_IN_SECONDS ), array( 'cbc_p3_hold' ) );

	add_filter( 'action_scheduler_queue_runner_concurrent_batches', static fn (): int => 1, 99 );

	return array( $id, $claim );
}

function cbc_p3_release( array $hold ): void {
	[ $id, $claim ] = $hold;

	ActionScheduler::store()->release_claim( $claim );
	as_unschedule_all_actions( 'cbc_p3_hold', array(), 'cbc-p3' );
	ActionScheduler::store()->delete_action( (string) $id );
}

/**
 * The test's cbc_hub_* actions and their logs; the shop had none before (the driver checks).
 */
function cbc_p3_remove_jobs(): void {
	global $wpdb;

	foreach ( $wpdb->get_results( "SELECT action_id, args FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%'", ARRAY_A ) as $action ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( cbc_p2_ours( (string) $action['args'] ) ) {
			ActionScheduler::store()->delete_action( (string) $action['action_id'] );
		}
	}
}
