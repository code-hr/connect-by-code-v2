<?php
/**
 * WP-CLI: schedule status, the supplier log, schedule settings and a manual cycle.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class Schedule_Command {

	public static function register(): void {
		$command = new self();

		foreach ( array( 'status', 'log', 'schedule', 'run' ) as $name ) {
			WP_CLI::add_command( 'cbc ' . $name, array( $command, $name ) );
		}
	}

	/**
	 * Shows the schedule, the last cycles, failures, locks and open warnings.
	 *
	 * ## OPTIONS
	 *
	 * [<supplier>]
	 * : Profile id; every supplier when left out.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc status
	 *
	 * @param array $args Positional arguments.
	 */
	public function status( array $args ): void {
		$ids  = isset( $args[0] ) ? array( Command::profile( $args[0] )->id ) : array_keys( Profiles::all() );
		$rows = array();
		$time = static fn( int $t ) => $t > 0 ? wp_date( 'Y-m-d H:i', $t ) : '—';

		foreach ( $ids as $id ) {
			$profile = Profiles::get( $id );

			if ( ! $profile ) {
				continue;
			}

			$settings = Scheduler::settings( $profile );
			$state    = Scheduler::state( $id );

			foreach ( Scheduler::KINDS as $kind ) {
				$cycle  = $state[ $kind ];
				$rows[] = array(
					'dobavljač'  => $id,
					'ciklus'     => $kind,
					'raspored'   => $cycle['paused'] ? 'pauziran' : ( $settings['enabled'] ? 'uključen' : 'isključen' ),
					'interval'   => self::duration( $settings[ $kind ] ),
					'sljedeći'   => $time( Scheduler::pending( $id, $kind ) ),
					'zadnji'     => $time( (int) ( $cycle['fetched'] ?: $cycle['last'] ) ),
					'u tijeku'   => '' !== $cycle['phase'] ? $cycle['phase'] : '',
					'greške'     => $cycle['failures'],
					'lock do'    => $time( Lock::until( $id ) ),
				);
			}
		}

		if ( ! $rows ) {
			WP_CLI::line( __( 'Nema dobavljača.', 'connect-by-code' ) );
			return;
		}

		Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );

		foreach ( array_intersect_key( Alerts::all(), array_flip( $ids ) ) as $id => $alerts ) {
			foreach ( $alerts as $code => $alert ) {
				WP_CLI::warning( sprintf( '%s [%s, od %s]: %s', $id, $code, $time( (int) $alert['since'] ), $alert['message'] ) );
			}
		}
	}

	/**
	 * Shows a supplier's latest log entries.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--level=<level>]
	 * : Only info, warning or error.
	 *
	 * [--limit=<n>]
	 * : Entries to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function log( array $args, array $assoc_args ): void {
		global $wpdb;

		$table = Schema::log();
		$level = (string) ( $assoc_args['level'] ?? '' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT created, level, event, message FROM {$table} WHERE supplier = %s AND ( %s = '' OR level = %s ) ORDER BY id DESC LIMIT %d", $args[0], $level, $level, max( 1, (int) $assoc_args['limit'] ) ), ARRAY_A );

		if ( ! $rows ) {
			WP_CLI::line( __( 'Nema zapisa.', 'connect-by-code' ) );
			return;
		}

		Utils\format_items( 'table', $rows, array( 'created', 'level', 'event', 'message' ) );
	}

	/**
	 * Turns the background schedule on or off, or sets its intervals.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * <action>
	 * : enable, disable or set.
	 *
	 * [--offer=<interval>]
	 * : Price and stock cycle, e.g. 30m, 1h.
	 *
	 * [--content=<interval>]
	 * : Content cycle, e.g. 24h.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc schedule muk enable
	 *     wp cbc schedule muk set --offer=2h --content=24h
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function schedule( array $args, array $assoc_args ): void {
		$profile = Command::profile( $args[0] );
		$changes = array();

		if ( ! in_array( $args[1] ?? '', array( 'enable', 'disable', 'set' ), true ) ) {
			WP_CLI::error( __( 'Radnja mora biti enable, disable ili set.', 'connect-by-code' ) );
		}

		if ( 'set' !== $args[1] ) {
			$changes['enabled'] = 'enable' === $args[1];
		}

		foreach ( Scheduler::KINDS as $kind ) {
			if ( isset( $assoc_args[ $kind ] ) ) {
				$seconds = self::seconds( (string) $assoc_args[ $kind ] );
				$minimum = max( 60, Scheduler::minimum( $profile, $kind ) );

				if ( $seconds < $minimum ) {
					/* translators: 1: cycle kind, 2: interval */
					WP_CLI::warning( sprintf( __( 'Interval %1$s podignut je na %2$s (min_interval izvora).', 'connect-by-code' ), $kind, self::duration( $minimum ) ) );
				}

				$changes[ $kind . '_interval' ] = max( $seconds, $minimum );
			}
		}

		Scheduler::save_settings( $profile, $changes );

		$this->status( array( $profile->id ) );
	}

	/**
	 * Runs one cycle now: fetch, then apply, under the supplier's lock.
	 *
	 * A successful run resets the failure count and lifts a pause.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--kind=<kind>]
	 * : offer (price, stock, new products) or content.
	 * ---
	 * default: offer
	 * ---
	 *
	 * [--queue]
	 * : Do not run here: queue the cycle for Action Scheduler.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function run( array $args, array $assoc_args ): void {
		$profile = Command::profile( $args[0] );
		$kind    = (string) $assoc_args['kind'];

		if ( ! in_array( $kind, Scheduler::KINDS, true ) ) {
			WP_CLI::error( __( '--kind mora biti offer ili content.', 'connect-by-code' ) );
		}

		if ( isset( $assoc_args['queue'] ) ) {
			as_enqueue_async_action( Scheduler::HOOK, array( $profile->id, $kind ), Scheduler::GROUP );
			WP_CLI::success( __( 'Ciklus je u redu čekanja Action Schedulera.', 'connect-by-code' ) );
			return;
		}

		do {
			$result = Cycle::step( $profile->id, $kind, Budget::unlimited(), true );
		} while ( 'continue' === $result['status'] );

		foreach ( $result['counts'] as $key => $count ) {
			WP_CLI::line( sprintf( '%s: %d', $key, $count ) );
		}

		if ( 'done' === $result['status'] && ! empty( $result['partial'] ) ) {
			WP_CLI::warning( __( 'Ciklus je djelomično gotov.', 'connect-by-code' ) . ' ' . $result['message'] );
		} elseif ( 'done' === $result['status'] && ! empty( $result['counts']['failed'] ) ) {
			WP_CLI::warning( $result['message'] );
		} elseif ( 'done' === $result['status'] ) {
			WP_CLI::success( __( 'Ciklus je gotov.', 'connect-by-code' ) );
		} elseif ( 'busy' === $result['status'] || 'skipped' === $result['status'] ) {
			WP_CLI::warning( $result['message'] );
		} else {
			WP_CLI::error( $result['message'] );
		}
	}

	/**
	 * Seconds from 90, 90s, 30m, 2h or 1d.
	 */
	public static function seconds( string $value ): int {
		if ( ! preg_match( '/^(\d+)\s*([smhd]?)$/i', trim( $value ), $m ) ) {
			WP_CLI::error( __( 'Interval mora biti broj sa s, m, h ili d (npr. 1h).', 'connect-by-code' ) );
		}

		return (int) $m[1] * array( '' => 1, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400 )[ strtolower( $m[2] ) ];
	}

	public static function duration( int $seconds ): string {
		foreach ( array( 'd' => 86400, 'h' => 3600, 'm' => 60 ) as $unit => $size ) {
			if ( $seconds >= $size && 0 === $seconds % $size ) {
				return ( $seconds / $size ) . $unit;
			}
		}

		return $seconds . 's';
	}
}
