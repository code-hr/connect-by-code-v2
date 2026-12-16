<?php
/**
 * Starts this version over an installation of V2 2.0 (the pilot shop) without losing anything.
 *
 * V2 2.0 kept its settings under V1's name (cbc_settings, another meaning) and V1's own aside
 * (cbc_settings_v1). Once, before anything reads the settings, V1's come back and V2's are kept
 * in KEPT; V2's queued jobs (some share a hook name with V1's, with other arguments) leave the
 * queue and are listed there too. V2's tables, profiles and other options stay untouched until
 * the move is confirmed; V1's tables were never dropped by V2.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Import\Import;

defined( 'ABSPATH' ) || exit;

class V2_State {

	/** What V2 2.0 left here: its settings and its queued jobs. */
	public const KEPT = 'cbc_v2_kept';

	/** V2 2.0's schema version: present only where V2 2.0 ran. */
	private const V2_SCHEMA = 'cbc_schema_version';

	/** V2 2.0's jobs (cbc_restock and cbc_withdraw are V1's names too, with other arguments). */
	private const HOOKS = array( 'cbc_cycle', 'cbc_local', 'cbc_probe', 'cbc_sweep', 'cbc_images', 'cbc_restock', 'cbc_withdraw' );

	public static function keep(): void {
		if ( false === get_option( self::V2_SCHEMA ) || false !== get_option( self::KEPT ) ) {
			return;
		}

		$v1 = get_option( 'cbc_settings_v1' );

		add_option(
			self::KEPT,
			array(
				'at'       => time(),
				'schema'   => (int) get_option( self::V2_SCHEMA ),
				'settings' => get_option( 'cbc_settings' ),
				'jobs'     => null,
			),
			'',
			false
		);

		if ( is_array( $v1 ) ) {
			update_option( 'cbc_settings', $v1 );
		} else {
			delete_option( 'cbc_settings' );
		}
	}

	/**
	 * Takes V2 2.0's jobs off the queue once, before the plugin queues its own.
	 */
	public static function boot(): void {
		add_action( 'action_scheduler_init', array( self::class, 'unqueue' ), 0 );
	}

	public static function unqueue(): void {
		$kept = get_option( self::KEPT );

		if ( ! is_array( $kept ) || null !== $kept['jobs'] ) {
			return;
		}

		$jobs = array();

		foreach ( self::HOOKS as $hook ) {
			$query = array(
				'hook'     => $hook,
				'group'    => Import::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			);

			foreach ( as_get_scheduled_actions( $query ) as $id => $action ) {
				$date   = $action->get_schedule()->get_date();
				$jobs[] = array(
					'hook' => $hook,
					'args' => $action->get_args(),
					'at'   => $date ? $date->getTimestamp() : 0,
				);

				\ActionScheduler::store()->cancel_action( (int) $id );
			}
		}

		$kept['jobs'] = $jobs;

		update_option( self::KEPT, $kept, false );
	}
}
