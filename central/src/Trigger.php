<?php
/**
 * The central trigger (R12 reference): it learns from each shop's report (beat) when the shop is next due,
 * and wakes only a shop whose due job did not start by itself. It stores operational data only and never
 * fetches a catalog, reads a product or holds a supplier credential.
 *
 * Due-aware: a shop's wake time is its reported next due time plus a grace plus a stable offset (0-59 s)
 * per installation. The grace learns from the shop: 5 minutes while unknown (a hosting cron every few
 * minutes gets there first), 60 s for a shop that needed a wake and never ran by itself, 10 minutes for one
 * whose jobs started by themselves at least three times in a row (a working cron is never doubled). A report that arrives in time moves the wake time, so a
 * shop that runs by itself is not woken. Without a report for six hours (the lease) the shop is woken once
 * anyway, so a lost report or a changed local schedule never leaves it alone.
 *
 * Every 10 seconds (bin/tick.php, started by the system cron each minute) a tick claims only due rows
 * (index on wake_at, at most BATCH, a lease so two ticks or a killed tick never wake one shop twice) and sends the wakes in parallel with short timeouts.
 * An unreachable shop backs off (5 min doubling to 6 h, then after three days it waits for its next
 * report) without holding anyone else. After the trigger itself was down, overdue shops go out in wake_at
 * order, at most BATCH per tick (300 a minute): no avalanche, and no history is replayed (a shop runs only what is due).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

final class Trigger {

	public const GRACE      = 60;
	public const FIRST      = 300;
	public const SELF_GRACE = 600;
	public const SELF_RUNS  = 3;
	public const OFFSET     = 30;
	public const LEASE      = 21600;
	public const RECHECK    = 900;
	public const CLAIM      = 120;
	public const BATCH      = 50;
	public const BEAT_RATE  = 10;
	public const GIVE_UP    = 259200;
	public const NEVER      = 4294967295;

	/** SQL statements run, for measurements. */
	public int $queries = 0;

	/**
	 * @param Store                                       $db       The trigger's table wake_sites (PDO in the reference, wpdb on connect.code.hr).
	 * @param callable(string): list<array{id: int, key: string}> $licenses Active licenses bound to a host (site host only, never a development host).
	 * @param Signer|null                                 $signer   Null: no trigger key may sign now (none set, revoked, not yet or no longer valid), so nobody is woken.
	 */
	public function __construct( private Store $db, private $licenses, private ?Signer $signer, private Guard $guard, private Transport $transport ) {
	}

	/**
	 * A shop's report. Returns [HTTP code, answer].
	 *
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	public function beat( string $raw, int $now ): array {
		$body = strlen( $raw ) <= 4096 ? json_decode( $raw, true ) : null;
		$deny = static fn( int $code, string $error ) => array( $code, array( 'ok' => false, 'error' => $error ) );

		if ( ! is_array( $body ) || ! is_string( $body['mac'] ?? null ) ) {
			return $deny( 400, 'format' );
		}

		$mac = $body['mac'];
		unset( $body['mac'] );

		$fields = array( 'v', 'install', 'host', 'path', 'route', 'plugin', 'ref', 'next', 'late', 'active_at', 'success_at', 'woken_at', 'ran', 'error', 'ts' );

		if ( array_keys( $body ) !== $fields || 1 !== $body['v'] || ! is_string( $body['install'] ) || ! preg_match( '/^[0-9a-f]{32}$/', $body['install'] )
			|| ! is_string( $body['host'] ) || ! Guard::host_ok( $body['host'] ) || ! is_string( $body['path'] ) || ! Guard::path_ok( $body['path'] )
			|| ! in_array( $body['route'], array( 'pretty', 'plain' ), true ) || ! is_string( $body['ref'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $body['ref'] )
			|| ! is_string( $body['plugin'] ) || ! preg_match( '/^[0-9A-Za-z.+-]{0,20}$/', $body['plugin'] ) || ! is_string( $body['error'] ) || ! preg_match( '/^[a-z_]{0,16}$/', $body['error'] ) ) {
			return $deny( 400, 'format' );
		}

		foreach ( array( 'next', 'late', 'active_at', 'success_at', 'woken_at', 'ran', 'ts' ) as $int ) {
			if ( ! is_int( $body[ $int ] ) || $body[ $int ] < 0 || $body[ $int ] > 4294967294 ) {
				return $deny( 400, 'format' );
			}
		}

		if ( abs( $now - $body['ts'] ) > 300 ) {
			return $deny( 400, 'time' );
		}

		$text    = "cbc-beat-v1\n" . json_encode( $body );
		$license = null;

		foreach ( ( $this->licenses )( $body['host'] ) as $candidate ) {
			if ( hash_equals( hash_hmac( 'sha256', $text, $candidate['key'] ), $mac ) ) {
				$license = $candidate;
				break;
			}
		}

		if ( null === $license ) {
			return $deny( 403, 'denied' );
		}

		$row = $this->row( $body['install'] );

		if ( null !== $row && (int) $row['beat_at'] > $now - self::BEAT_RATE ) {
			return array( 429, array( 'ok' => false, 'error' => 'rate', 'retry_after' => self::BEAT_RATE ) );
		}

		$moved = null === $row || $row['host'] !== $body['host'] || $row['path'] !== $body['path'] || $row['route'] !== $body['route'];

		if ( $moved ) {
			// New installation or a new address: proved before the first wake (verify), and it replaces any
			// older installation of this host only once proved.
			$this->run(
				'INSERT INTO wake_sites (install_id, license_id, host, path, route, plugin, ref, state, next_at, wake_at, beat_at, active_at, success_at, woken_at, late, error, created_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, \'verify\', ?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE license_id = VALUES(license_id), host = VALUES(host), path = VALUES(path), route = VALUES(route), plugin = VALUES(plugin), ref = VALUES(ref),
					state = \'verify\', next_at = VALUES(next_at), wake_at = VALUES(wake_at), beat_at = VALUES(beat_at), active_at = VALUES(active_at), success_at = VALUES(success_at),
					woken_at = VALUES(woken_at), late = VALUES(late), error = VALUES(error), fails = 0',
				array( $body['install'], $license['id'], $this->pending_host( $body['host'], $body['install'] ), $body['path'], $body['route'], $body['plugin'], $body['ref'], $body['next'], $now, $now, $body['active_at'], $body['success_at'], $body['woken_at'], $body['late'], $body['error'], $now )
			);

			return array( 200, array( 'ok' => true, 'state' => 'verify' ) );
		}

		// The shop ran its due job without a wake: its own runner works.
		$self = (int) $row['self_runs'];

		if ( (int) $row['next_at'] > 0 && (int) $row['next_at'] <= $now && (int) $row['last_wake'] < (int) $row['next_at'] && $body['active_at'] >= (int) $row['next_at'] ) {
			$self = min( 10, $self + 1 );
		}

		$state = 'active' === $row['state'] || 'unreachable' === $row['state'] ? 'active' : $row['state'];
		// An installation still to be proved is asked again at once, unless asking failed (its backoff stays).
		$wake = 'verify' === $state ? ( (int) $row['fails'] > 0 ? (int) $row['wake_at'] : $now ) : $this->wake_at( $body['install'], $body['next'], $self, (int) $row['last_wake'] > 0, $now );

		$this->run(
			'UPDATE wake_sites SET license_id = ?, plugin = ?, ref = ?, state = ?, next_at = ?, wake_at = ?, beat_at = ?, active_at = ?, success_at = ?,
				woken_at = ?, ran = ?, late = ?, error = ?, self_runs = ?, fails = IF(state = \'unreachable\', 0, fails) WHERE install_id = ?',
			array( $license['id'], $body['plugin'], $body['ref'], $state, $body['next'], $wake, $now, $body['active_at'], $body['success_at'], $body['woken_at'], min( 65535, $body['ran'] ), $body['late'], $body['error'], $self, $body['install'] )
		);

		return array( 200, array( 'ok' => true, 'state' => $state ) );
	}

	/**
	 * When to wake a shop that reported $next (0: nothing waits).
	 */
	public function wake_at( string $install, int $next, int $self, bool $woken, int $now ): int {
		if ( $next <= 0 ) {
			return $now + self::LEASE;
		}

		$grace = $self >= self::SELF_RUNS ? self::SELF_GRACE : ( $woken && 0 === $self ? self::GRACE : self::FIRST );

		return min( $now + self::LEASE, max( $next, $now ) + $grace + self::offset( $install ) );
	}

	public static function offset( string $install ): int {
		return (int) ( hexdec( substr( $install, 0, 8 ) ) % self::OFFSET );
	}

	/**
	 * One run of the trigger: claims due shops, wakes them, records what they answered.
	 *
	 * @return array{claimed: int, woken: int, failed: int, ms: int}
	 */
	public function tick( int $now ): array {
		$start = microtime( true );

		if ( null === $this->signer ) {
			// Without a key that may sign, rows stay due: the shops run on their own schedule meanwhile.
			return array( 'claimed' => 0, 'woken' => 0, 'failed' => 0, 'ms' => 0, 'key' => 'none' );
		}

		$claim = bin2hex( random_bytes( 8 ) );

		$this->run( 'UPDATE wake_sites SET claim = ?, lease_until = ? WHERE wake_at <= ? AND lease_until < ? ORDER BY wake_at LIMIT ' . self::BATCH, array( $claim, $now + self::CLAIM, $now, $now ) );

		$rows     = $this->all( 'SELECT install_id, license_id, host, path, route, ref, state, next_at, self_runs, fails, ok_at, created_at FROM wake_sites WHERE claim = ?', array( $claim ) );
		$requests = array();
		$tokens   = array();
		$stats    = array( 'claimed' => count( $rows ), 'woken' => 0, 'failed' => 0 );

		// An installation still proving its host waits as "host#id": it is called at the real host.
		$rows = array_map( fn( array $row ): array => array( 'host' => $this->real_host( $row['host'] ) ) + $row, $rows );

		foreach ( $rows as $row ) {
			$target = $this->guard->target( $row['host'], $row['path'], $row['route'] );

			if ( ! is_array( $target ) ) {
				$this->finish( $row, $claim, array( 'state' => 'off', 'error' => $target, 'wake_at' => self::NEVER ) );
				++$stats['failed'];
				continue;
			}

			$token                         = $this->signer->token( $row, 'verify' === $row['state'] ? 'verify' : 'wake', $now );
			$tokens[ $row['install_id'] ]  = $token;
			$requests[ $row['install_id'] ] = $target + array( 'body' => json_encode( $token ) );
		}

		$results = array() === $requests ? array() : $this->transport->send( $requests );

		foreach ( $rows as $row ) {
			if ( ! isset( $results[ $row['install_id'] ] ) ) {
				continue;
			}

			$done = $this->outcome( $row, $tokens[ $row['install_id'] ], $results[ $row['install_id'] ], $now );
			$this->finish( $row, $claim, $done );

			if ( isset( $done['woken'] ) ) {
				++$stats['woken'];
			} elseif ( isset( $done['fails'] ) && 0 < $done['fails'] ) {
				++$stats['failed'];
			}
		}

		$stats['ms'] = (int) round( ( microtime( true ) - $start ) * 1000 );

		return $stats;
	}

	/**
	 * What a shop's answer means for its row.
	 *
	 * @param array<string, mixed>                                             $row
	 * @param array<string, int|string>                                        $token
	 * @param array{code: int, body: string, retry: int, error: string, ms: int} $result
	 * @return array<string, int|string>
	 */
	private function outcome( array $row, array $token, array $result, int $now ): array {
		$answer = json_decode( $result['body'], true );
		$answer = is_array( $answer ) ? $answer : array();
		$id     = $row['install_id'];

		if ( 'verify' === $token['purpose'] ) {
			$key   = $this->key( (int) $row['license_id'], $row['host'] );
			$proof = null === $key ? '' : hash_hmac( 'sha256', "cbc-verify-v1\n" . $id . "\n" . $token['challenge'], $key );

			if ( 200 === $result['code'] && '' !== $proof && is_string( $answer['proof'] ?? null ) && hash_equals( $proof, $answer['proof'] ) ) {
				// Proved: this installation now owns the host; an older one of the same host goes.
				$this->run( 'DELETE FROM wake_sites WHERE host = ? AND install_id <> ?', array( $row['host'], $id ) );

				return array( 'state' => 'active', 'verified_at' => $now, 'ok_at' => $now, 'fails' => 0, 'error' => '', 'last_code' => $result['code'], 'wake_at' => $this->wake_at( $id, (int) $row['next_at'], 0, false, $now ), 'host' => $this->real_host( $row['host'] ) );
			}

			return $this->failed( $row, $result, $now, 200 === $result['code'] ? 'proof' : '' );
		}

		if ( 202 === $result['code'] && ! empty( $answer['accepted'] ) ) {
			// Accepted, not done: the shop's next report says what ran and when it is due again.
			return array( 'woken' => 1, 'last_wake' => $now, 'ok_at' => $now, 'fails' => 0, 'error' => '', 'last_code' => 202, 'self_runs' => max( 0, (int) $row['self_runs'] - 1 ), 'wake_at' => $now + self::RECHECK );
		}

		if ( 429 === $result['code'] ) {
			return array( 'last_code' => 429, 'ok_at' => $now, 'wake_at' => $now + max( 20, min( 3600, $result['retry'] ?: 60 ) ) );
		}

		if ( 503 === $result['code'] && 'off' === ( $answer['error'] ?? '' ) ) {
			return array( 'last_code' => 503, 'ok_at' => $now, 'error' => 'off', 'wake_at' => $now + self::LEASE );
		}

		if ( 403 === $result['code'] && 'denied' === ( $answer['error'] ?? '' ) ) {
			return array( 'last_code' => 403, 'ok_at' => $now, 'error' => 'denied', 'wake_at' => $now + self::LEASE );
		}

		return $this->failed( $row, $result, $now, '' );
	}

	/**
	 * @param array<string, mixed>                                             $row
	 * @param array{code: int, body: string, retry: int, error: string, ms: int} $result
	 * @return array<string, int|string>
	 */
	private function failed( array $row, array $result, int $now, string $error ): array {
		$fails = (int) $row['fails'] + 1;
		$since = max( (int) $row['ok_at'], (int) $row['created_at'] );

		if ( $now - $since > self::GIVE_UP ) {
			return array( 'fails' => $fails, 'last_code' => $result['code'], 'state' => 'unreachable', 'error' => $error ?: ( $result['error'] ?: 'http' ), 'wake_at' => self::NEVER );
		}

		return array( 'fails' => $fails, 'last_code' => $result['code'], 'error' => $error ?: ( $result['error'] ?: 'http' ), 'wake_at' => $now + min( self::LEASE, 300 * 2 ** min( 7, $fails - 1 ) ) + self::offset( $row['install_id'] ) );
	}

	/**
	 * Writes the outcome and gives the row back; only while this tick still holds it.
	 *
	 * @param array<string, mixed>      $row
	 * @param array<string, int|string> $done
	 */
	private function finish( array $row, string $claim, array $done ): void {
		unset( $done['woken'] );

		$set    = array();
		$values = array();

		foreach ( $done as $column => $value ) {
			$set[]    = $column . ' = ?';
			$values[] = $value;
		}

		// Accepted: a report the shop sent while this tick still held the row (a quick drain) says when it
		// is due next; the recheck is only for a shop that has not reported yet.
		if ( isset( $done['last_wake'], $done['wake_at'] ) ) {
			$set[ array_search( 'wake_at = ?', $set, true ) ] = 'wake_at = IF(beat_at >= ?, wake_at, ?)';
			array_splice( $values, array_search( 'wake_at', array_keys( $done ), true ), 1, array( $done['last_wake'], $done['wake_at'] ) );
		}

		$this->run( 'UPDATE wake_sites SET ' . implode( ', ', array_merge( $set, array( 'claim = NULL', 'lease_until = 0' ) ) ) . ' WHERE install_id = ? AND claim = ?', array_merge( $values, array( $row['install_id'], $claim ) ) );
	}

	/**
	 * The host column of an installation not yet proved: while another installation owns the host (UNIQUE),
	 * the new one waits as "host#<id>" and takes the host only once it proves it (verify).
	 */
	private function pending_host( string $host, string $install ): string {
		$owner = $this->row_by_host( $host );

		return null === $owner || $owner['install_id'] === $install ? $host : $host . '#' . substr( $install, 0, 8 );
	}

	private function real_host( string $host ): string {
		return explode( '#', $host )[0];
	}

	private function key( int $license, string $host ): ?string {
		foreach ( ( $this->licenses )( $this->real_host( $host ) ) as $candidate ) {
			if ( $candidate['id'] === $license ) {
				return $candidate['key'];
			}
		}

		return null;
	}

	/** @return array<string, mixed>|null */
	private function row( string $install ): ?array {
		return $this->all( 'SELECT * FROM wake_sites WHERE install_id = ?', array( $install ) )[0] ?? null;
	}

	/** @return array<string, mixed>|null */
	private function row_by_host( string $host ): ?array {
		return $this->all( 'SELECT install_id FROM wake_sites WHERE host = ?', array( $host ) )[0] ?? null;
	}

	/**
	 * @param list<mixed> $args
	 * @return list<array<string, mixed>>
	 */
	public function all( string $sql, array $args = array() ): array {
		++$this->queries;

		return $this->db->all( $sql, $args );
	}

	/** @param list<mixed> $args */
	public function run( string $sql, array $args = array() ): int {
		++$this->queries;

		return $this->db->run( $sql, $args );
	}
}
