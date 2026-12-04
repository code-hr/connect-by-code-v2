<?php
/**
 * How much photo work this request may take. Shared hosting stays quiet; a larger host does more.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Images;

defined( 'ABSPATH' ) || exit;

class Pace {

	/**
	 * Parallel downloads in one pass. Image resizing stays one file at a time inside the process.
	 */
	public static function batch(): int {
		if ( self::tight() ) {
			return 2;
		}

		$memory = self::memory_limit();

		if ( $memory > 0 && $memory < 192 * MB_IN_BYTES ) {
			return 2;
		}

		if ( $memory > 0 && $memory < 384 * MB_IN_BYTES ) {
			return 4;
		}

		return self::busy() ? 4 : 8;
	}

	/**
	 * Separate PHP runs that may resize at once. One is the safe default.
	 */
	public static function runners(): int {
		if ( self::tight() || self::busy() ) {
			return 1;
		}

		$memory = self::memory_limit();

		if ( $memory > 0 && $memory < 256 * MB_IN_BYTES ) {
			return 1;
		}

		$cpus = self::owned_cpus();

		return max( 1, min( 3, $cpus ) );
	}

	/**
	 * Seconds this run may resize before it hands the site back.
	 */
	public static function budget(): int {
		return self::tight() || self::busy() ? 12 : 40;
	}

	public static function public_host(): int {
		return self::tight() ? 2 : 4;
	}

	public static function hub_host(): int {
		return 2;
	}

	/**
	 * Memory or disk is too low to keep a wide pipeline.
	 */
	public static function tight(): bool {
		$limit = self::memory_limit();
		$used  = memory_get_usage( true );

		if ( $limit > 0 && $used > (int) ( $limit * 0.72 ) ) {
			return true;
		}

		$free = self::disk_free();

		return null !== $free && $free < 512 * MB_IN_BYTES;
	}

	/**
	 * The machine is already busy, so catalog photos yield to the shop.
	 */
	public static function busy(): bool {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}

		$load = sys_getloadavg();

		if ( ! is_array( $load ) || ! isset( $load[0] ) ) {
			return false;
		}

		$owned   = self::owned_cpus();
		$visible = self::cpus();

		if ( $visible > 8 && $owned < $visible ) {
			return (float) $load[0] > $visible * 0.85;
		}

		return (float) $load[0] > max( 1, $owned ) * 1.2;
	}

	public static function memory_limit(): int {
		$ini = trim( (string) ini_get( 'memory_limit' ) );

		if ( '' === $ini || '-1' === $ini ) {
			return 0;
		}

		$unit = strtolower( substr( $ini, -1 ) );
		$n    = (int) $ini;

		return match ( $unit ) {
			'g'     => $n * GB_IN_BYTES,
			'm'     => $n * MB_IN_BYTES,
			'k'     => $n * KB_IN_BYTES,
			default => $n,
		};
	}

	/**
	 * Cores this account can use. A shared server's full processor list is not the account's quota.
	 */
	private static function owned_cpus(): int {
		$id = self::lve();

		if ( '' !== $id ) {
			$quota  = self::read_int( '/sys/fs/cgroup/cpu,cpuacct/' . $id . '/cpu.cfs_quota_us' );
			$period = self::read_int( '/sys/fs/cgroup/cpu,cpuacct/' . $id . '/cpu.cfs_period_us' );

			if ( $quota > 0 && $period > 0 ) {
				return max( 1, min( 8, (int) ceil( $quota / $period ) ) );
			}
		}

		$cpus = self::cpus();

		return $cpus > 8 ? 2 : $cpus;
	}

	private static function lve(): string {
		if ( ! is_readable( '/proc/self/cgroup' ) ) {
			return '';
		}

		foreach ( explode( "\n", (string) file_get_contents( '/proc/self/cgroup' ) ) as $line ) {
			if ( 1 === preg_match( '/(?:cpu,cpuacct|memory|pids):\/(lve\d+)/', $line, $match ) ) {
				return $match[1];
			}
		}

		return '';
	}

	private static function read_int( string $path ): int {
		if ( ! is_readable( $path ) ) {
			return 0;
		}

		return (int) trim( (string) file_get_contents( $path ) );
	}

	private static function cpus(): int {
		if ( is_readable( '/proc/cpuinfo' ) ) {
			$count = substr_count( (string) file_get_contents( '/proc/cpuinfo' ), 'processor' );

			if ( $count > 0 ) {
				return min( 32, $count );
			}
		}

		if ( function_exists( 'shell_exec' ) && ! str_contains( (string) ini_get( 'disable_functions' ), 'shell_exec' ) ) {
			$count = (int) trim( (string) @shell_exec( 'nproc 2>/dev/null' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec,WordPress.PHP.NoSilencedErrors.Discouraged -- optional host size, ignored when disabled.

			if ( $count > 0 ) {
				return min( 32, $count );
			}
		}

		return 1;
	}

	private static function disk_free(): ?int {
		$uploads = wp_upload_dir( null, false );
		$dir     = (string) ( $uploads['basedir'] ?? '' );

		if ( '' === $dir || ! function_exists( 'disk_free_space' ) ) {
			return null;
		}

		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some hosts hide the filesystem.

		return false === $free ? null : (int) $free;
	}
}
