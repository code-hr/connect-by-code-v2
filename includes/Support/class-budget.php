<?php
/**
 * How much one task may do: a time budget (half of max_execution_time, 10–60 s; unlimited in
 * WP-CLI when asked) and a memory budget (70 % of memory_limit). Batch sizes follow the measured
 * time and memory per row, so a slow host gets smaller batches and no task runs past its budget.
 * Every check also renews the supplier's lock, if one is held, and stops a job that lost it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Schedule\Lock;

defined( 'ABSPATH' ) || exit;

class Budget {

	public const MIN_BATCH   = 10;
	public const MAX_BATCH   = 1000;
	public const FIRST_BATCH = 50;

	/** Share of memory_limit a task may use. */
	private const MEMORY_SHARE = 0.7;

	/** The lock this task holds; renewed on every check. */
	public ?Lock $lock = null;

	public float $seconds;
	private float $started;
	private int $limit;

	/**
	 * @param float $seconds Time budget; 0 derives it from max_execution_time, INF is unlimited.
	 */
	public function __construct( float $seconds = 0 ) {
		$this->started = microtime( true );
		$this->seconds = $seconds > 0 ? $seconds : self::slice();
		$this->limit   = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
	}

	public static function unlimited(): self {
		return new self( INF );
	}

	/**
	 * One task's time: half of max_execution_time (60 s when there is none), between 10 and 60 s.
	 */
	public static function slice(): float {
		$max = (int) ini_get( 'max_execution_time' );

		return (float) max( 10, min( 60, 0.5 * ( $max > 0 ? $max : 60 ) ) );
	}

	public function over(): bool {
		// Renews the lock; a job that lost it stops (Lock_Lost).
		if ( null !== $this->lock ) {
			Lock::check();
		}

		return microtime( true ) - $this->started >= $this->seconds || ( $this->limit > 0 && memory_get_usage( true ) > $this->limit * self::MEMORY_SHARE );
	}

	public function elapsed(): float {
		return microtime( true ) - $this->started;
	}

	/**
	 * Rows for the next batch from what a row took so far.
	 *
	 * @param array|null $rate {s: seconds per row, b: bytes per row}, or null before the first batch.
	 */
	public function batch( ?array $rate ): int {
		$free = $this->limit > 0 ? $this->limit * self::MEMORY_SHARE - memory_get_usage( true ) : INF;

		return self::size( $this->seconds - $this->elapsed(), $free, (float) ( $rate['s'] ?? 0 ), (float) ( $rate['b'] ?? 0 ) );
	}

	/**
	 * Half of the remaining time and half of the free memory, at the measured cost per row.
	 */
	public static function size( float $remaining, float $free, float $per_row, float $bytes ): int {
		if ( $per_row <= 0 ) {
			return self::FIRST_BATCH;
		}

		$rows = is_finite( $remaining ) ? $remaining * 0.5 / $per_row : self::MAX_BATCH;

		if ( $bytes > 0 && is_finite( $free ) ) {
			$rows = min( $rows, max( 0, $free ) * 0.5 / $bytes );
		}

		return (int) max( self::MIN_BATCH, min( self::MAX_BATCH, floor( $rows ) ) );
	}

	/**
	 * The rate after a batch: an even mix of the old one and this batch.
	 */
	public static function learn( ?array $rate, int $rows, float $seconds, int $bytes ): ?array {
		if ( $rows < 1 ) {
			return $rate;
		}

		$now = array(
			's' => $seconds / $rows,
			'b' => max( 0, $bytes ) / $rows,
		);

		return $rate ? array(
			's' => ( $rate['s'] + $now['s'] ) / 2,
			'b' => ( $rate['b'] + $now['b'] ) / 2,
		) : $now;
	}
}
