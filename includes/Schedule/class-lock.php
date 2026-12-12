<?php
/**
 * One supplier, one job at a time. The lock is a row in wp_options (expiry:token) written and read
 * with plain SQL: INSERT IGNORE takes a free lock atomically on every MySQL/MariaDB, an UPDATE takes
 * one whose holder died (expired), beat() extends it while the job runs. Never through get_option(),
 * so a persistent object cache cannot hand out a stale lock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

defined( 'ABSPATH' ) || exit;

class Lock {

	private const PREFIX = 'cbc_lock_';

	/** Renew at most this often. */
	private const BEAT = 10;

	/** Whether acquire() took over a lock whose holder stopped renewing it. */
	public bool $expired = false;

	private string $token = '';
	private int $beaten   = 0;

	public function __construct( private string $supplier, private int $ttl = 120 ) {}

	public function acquire(): bool {
		global $wpdb;

		$token = wp_generate_password( 20, false );
		$value = ( time() + $this->ttl ) . ':' . $token;
		$name  = self::PREFIX . $this->supplier;

		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );

		$this->expired = false;
		$taken         = 1 === (int) $wpdb->rows_affected;

		if ( ! $taken ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( SUBSTRING_INDEX( option_value, ':', 1 ) AS UNSIGNED ) < %d", $value, $name, time() ) );
			$taken         = 1 === (int) $wpdb->rows_affected;
			$this->expired = $taken;
		}

		if ( $taken ) {
			$this->token  = $token;
			$this->beaten = time();
		}

		return $taken;
	}

	/**
	 * Extends the lock while the job still runs.
	 */
	public function beat( bool $now = false ): void {
		global $wpdb;

		if ( '' === $this->token || ( ! $now && time() - $this->beaten < self::BEAT ) ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s", ( time() + $this->ttl ) . ':' . $this->token, self::PREFIX . $this->supplier, '%:' . $wpdb->esc_like( $this->token ) ) );

		$this->beaten = time();
	}

	/**
	 * Frees the lock, only when it is still this job's.
	 */
	public function release(): void {
		global $wpdb;

		if ( '' !== $this->token ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", self::PREFIX . $this->supplier, '%:' . $wpdb->esc_like( $this->token ) ) );
		}

		$this->token = '';
	}

	/**
	 * When the supplier's lock expires, or 0 when nobody holds it.
	 */
	public static function until( string $supplier ): int {
		global $wpdb;

		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $supplier ) );
		$until = (int) strtok( $value, ':' );

		return $until > time() ? $until : 0;
	}

	/**
	 * Whether someone holds the lock: held (renewed in time), expired (its holder stopped without
	 * freeing it: the process ended) or free (freed, or never taken).
	 */
	public static function state( string $supplier ): string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $supplier ) );

		if ( null === $value ) {
			return 'free';
		}

		return (int) strtok( (string) $value, ':' ) > time() ? 'held' : 'expired';
	}

	public static function forget( string $supplier ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => self::PREFIX . $supplier ) );
	}
}
