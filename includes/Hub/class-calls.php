<?php
/**
 * The one gate every supplier request goes through: catalogs, price lists, connection checks, item data,
 * datasheets, sFTP sessions and product photos, whoever starts them (schedule, wizard, retry, WP-CLI).
 *
 * A call is keyed by supplier, account and method (or source), never by the connection row, so removing
 * and adding a supplier again does not reset its limit. The attempt is written before the request goes
 * out, under a database lock, together with a lease: a second process asking for the same call while one
 * runs waits instead of calling twice. What comes back decides the next earliest start:
 *
 * - success: the method's own interval (from the supplier's adapter; 0 when none is confirmed);
 * - HTTP 429, 503 with Retry-After, MSAN "too many requests" / 0010, ALSO gateway busy: the wait the
 *   supplier asked for, at least the interval;
 * - a refused login or certificate: no automatic request with the same secrets again until the shop saves
 *   the connection; the interval is released, so corrected secrets can be tried at once;
 * - other failures: exponential backoff with jitter (30 s up to an hour), which also works as the breaker;
 * - nothing reached the supplier (unknown host, refused connection, local error): the attempt does not count.
 *
 * Photos are their own kind: no catalog interval and no lease, only the holds a photo host asks for.
 * Nothing here retries; the job queue does, and a wait here never uses up one of its attempts.
 *
 * Every settled call keeps what the network said on its row (last_*: cURL code, a cleaned cURL message,
 * HTTP status, the phase that failed, how long it took): never a body, header, query, path or secret.
 * fault() gives the last failed call of this process as one line for the shop's log.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Calls {

	public const DATA = 'data';

	public const MEDIA = 'media';

	/** A lease covers a running request; a live request renews it, a dead one frees it after this. */
	private const LEASE = 300;

	private const BACKOFF_BASE = 30;

	private const BACKOFF_MAX = 3600;

	/** A Retry-After longer than this is taken as this. */
	private const HOLD_MAX = 30 * DAY_IN_SECONDS;

	/** A login a supplier locked after failed attempts (Microline: about an hour). */
	private const LOCKED = 3600;

	/** Reasons that mean the supplier refused these secrets. */
	private const AUTH = array( 'rejected', 'auth', 'sftp_rejected', 'locked', 'denied', 'partner' );

	/** Reasons that mean the supplier asked for a pause. */
	private const THROTTLE = array( 'rate', 'supplier_busy' );

	/** HTTP answers of a server that is down for a while (without Retry-After). */
	private const TEMPORARY = array( 502, 503, 504 );

	/** cURL errors before any byte reached the supplier. */
	private const UNSENT = array( 6, 7 );

	/** Credential keys that change without the shop touching its secrets. */
	private const VOLATILE = array( '_form', 'probe' );

	/**
	 * Where a cURL error happened. 1 (protocol) is the address check: a host without a public address
	 * gets no protocol at all (Net::call()), so it reads as a name that did not resolve.
	 */
	private const PHASES = array(
		'dns'         => array( 1, 5, 6 ),
		'connect'     => array( 7, 45 ),
		'timeout'     => array( 28 ),
		'tls'         => array( 35, 53, 54, 59, 64, 66, 80, 90, 91, 98 ),
		'certificate' => array( 51, 58, 60, 77, 82, 83 ),
		'transfer'    => array( 16, 18, 52, 55, 56, 92 ),
	);

	/** Phases as the shop's log names them. */
	private const PHASE_NAMES = array(
		'dns'         => 'DNS',
		'connect'     => 'spajanje',
		'timeout'     => 'istek vremena',
		'tls'         => 'TLS',
		'certificate' => 'certifikat',
		'transfer'    => 'prijenos',
		'http'        => 'HTTP',
		'response'    => 'obrada odgovora',
		'local'       => 'lokalno',
	);

	/** @var array<string, mixed>|null The last call this process settled. */
	private static ?array $last = null;

	/** @var list<array<string, mixed>> Running calls, innermost last. */
	private static array $stack = array();

	/**
	 * A data call of a supplier's method. The account comes from the credentials, so a new connection row
	 * of the same account shares the limit.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, mixed>
	 */
	public static function call( string $supplier, array $credentials, string $method, int $every = 0, string $account = '' ): array {
		return array(
			'supplier' => $supplier,
			'account'  => '' !== $account ? $account : self::account( $supplier, $credentials ),
			'method'   => $method,
			'every'    => max( 0, $every ),
			'kind'     => self::DATA,
			'secret'   => self::secret( $credentials ),
		);
	}

	/**
	 * A photo download from a host: holds only, kept per host.
	 *
	 * @param array<string, string> $credentials Secrets sent with it (a client certificate), else none.
	 * @return array<string, mixed>
	 */
	public static function media( string $supplier, string $url, array $credentials = array() ): array {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return array(
			'supplier' => $supplier,
			'account'  => $host,
			'method'   => 'image:' . $host,
			'every'    => 0,
			'kind'     => self::MEDIA,
			'secret'   => array() === $credentials ? '' : self::secret( $credentials ),
		);
	}

	/**
	 * Who the supplier sees: the login name, never a secret. A certificate account is its certificate.
	 *
	 * @param array<string, string> $credentials
	 */
	public static function account( string $supplier, array $credentials ): string {
		$field = array(
			'asbis'     => 'username',
			'microline' => 'customer_key',
			'also'      => 'customer',
		)[ $supplier ] ?? '';

		if ( '' !== $field && '' !== (string) ( $credentials[ $field ] ?? '' ) ) {
			return strtolower( trim( (string) $credentials[ $field ] ) );
		}

		if ( '' !== (string) ( $credentials['cert'] ?? '' ) ) {
			return 'cert:' . hash( 'sha256', (string) $credentials['cert'] );
		}

		return '';
	}

	/**
	 * Runs one request when its call may start; the request's own result or exception comes back.
	 *
	 * @param array<string, mixed> $call From call() or media().
	 * @return mixed
	 * @throws Retry_Later    While the call has to wait (interval, supplier hold, backoff, same call running).
	 * @throws Supplier_Error When the supplier refused these secrets before and nobody changed them.
	 */
	public static function run( array $call, callable $request ) {
		$call  = self::claim( $call );
		$index = count( self::$stack );

		self::$stack[ $index ] = $call + array( 'started' => microtime( true ) );

		try {
			$result = $request();
			self::answered( self::$stack[ $index ] );

			return $result;
		} catch ( Supplier_Error $error ) {
			throw self::failed( self::$stack[ $index ], $error );
		} catch ( \Throwable $error ) {
			self::settle( self::$stack[ $index ], self::$stack[ $index ]['sent'] ? 'failed' : 'unsent' );

			throw $error;
		} finally {
			unset( self::$stack[ $index ] );
			self::$stack = array_values( self::$stack );
		}
	}

	/**
	 * Seconds until the call may start, without claiming it. 0 when it may start now.
	 *
	 * @param array<string, mixed> $call
	 */
	public static function wait( array $call ): int {
		$row = Db::row( 'SELECT * FROM {calls} WHERE call_key = ?', array( self::key( $call ) ) );

		if ( null === $row ) {
			return 0;
		}

		$now = time();

		return max( 0, self::allowed( $row, $call ) - $now, self::DATA === $call['kind'] ? (int) $row['lease_until'] - $now : 0 );
	}

	/**
	 * A wait the supplier asked for outside run(), e.g. a photo host's 429 in a parallel download.
	 *
	 * @param array<string, mixed> $call
	 */
	public static function hold( array $call, int $seconds ): void {
		$until = time() + min( self::HOLD_MAX, max( 1, $seconds ) );

		self::ensure( $call );
		Db::run( "UPDATE {calls} SET allowed_at = GREATEST(allowed_at, ?), status = 'throttled' WHERE call_key = ?", array( $until, self::key( $call ) ) );
	}

	/**
	 * An answer of a request made outside run() (parallel photo downloads): HTTP 429, or 503 with
	 * Retry-After, holds the call for the asked time, at least the first backoff step.
	 *
	 * @param array<string, mixed> $call
	 * @return bool Whether the supplier asked for a pause.
	 */
	public static function asked( array $call, int $status, string $retry_after ): bool {
		$after = self::seconds( $retry_after );

		if ( 429 !== $status && ! ( 503 === $status && $after > 0 ) ) {
			return false;
		}

		self::hold( $call, max( $after, self::backoff( 1 ) ) );

		return true;
	}

	/**
	 * Network code calls this first: a supplier request outside run() is a bug, never a silent bypass.
	 *
	 * @throws \LogicException
	 */
	public static function guard(): void {
		if ( array() === self::$stack ) {
			throw new \LogicException( 'Supplier request outside Calls::run().' );
		}
	}

	/**
	 * What the request got: an HTTP status with its Retry-After, or a cURL error with its message, and how
	 * long the request took (ms; -1 when not measured). A transfer that reached the supplier (also sFTP
	 * after the connection opened) counts as sent.
	 */
	public static function observe( int $status, int $errno = 0, string $retry_after = '', string $error = '', int $ms = -1 ): void {
		$index = count( self::$stack ) - 1;

		if ( $index < 0 ) {
			return;
		}

		self::$stack[ $index ]['status'] = $status;
		self::$stack[ $index ]['errno']  = $errno;
		self::$stack[ $index ]['error']  = 0 === $errno ? '' : self::clean( $error );
		self::$stack[ $index ]['ms']     = $ms;
		self::$stack[ $index ]['after']  = self::seconds( $retry_after );
		self::$stack[ $index ]['sent']   = self::$stack[ $index ]['sent'] || $status > 0 || ( 0 !== $errno && ! in_array( $errno, self::UNSENT, true ) );
	}

	/**
	 * A session without an HTTP status (sFTP) reached the supplier: from here on the attempt counts.
	 */
	public static function sent(): void {
		$index = count( self::$stack ) - 1;

		if ( $index >= 0 ) {
			self::$stack[ $index ]['sent'] = true;
		}
	}

	/**
	 * Keeps the running calls' leases while a long transfer is alive (Worker::alive() calls it).
	 */
	public static function beat(): void {
		$now = time();

		foreach ( self::$stack as $index => $call ) {
			if ( self::DATA === $call['kind'] && $now - (int) $call['beat'] >= 60 ) {
				self::$stack[ $index ]['beat'] = $now;
				Db::run( 'UPDATE {calls} SET lease_until = ? WHERE call_key = ? AND lease = ?', array( $now + self::LEASE, $call['key'], $call['lease'] ) );
			}
		}
	}

	/**
	 * The last call this process settled, when it failed, as one line for the shop's log: method, phase,
	 * cURL code and its cleaned message, HTTP status and duration. '' when it succeeded or none ran.
	 */
	public static function fault(): string {
		$call = self::$last;

		if ( null === $call || '' === (string) $call['phase'] ) {
			return '';
		}

		$parts = array( (string) $call['method'], 'faza: ' . ( self::PHASE_NAMES[ $call['phase'] ] ?? (string) $call['phase'] ) );

		if ( 0 !== (int) $call['errno'] ) {
			$parts[] = 'cURL ' . (int) $call['errno'] . ( '' !== (string) $call['error'] ? ' (' . $call['error'] . ')' : '' );
		}

		if ( (int) $call['status'] > 0 ) {
			$parts[] = 'HTTP ' . (int) $call['status'];
		}

		$parts[] = 'trajanje ' . number_format( (int) $call['took'] / 1000, 1, ',', '' ) . ' s';

		return 'Tehnički podaci: ' . implode( ', ', $parts ) . '.';
	}

	/**
	 * The message with the failed request's technical line (fault()), when there was one.
	 */
	public static function explained( string $message ): string {
		$fault = self::fault();

		return '' === $fault ? $message : $message . ' ' . $fault;
	}

	/**
	 * A failed job's message with when its next attempt starts: the later of the queue's retry and this
	 * gate's earliest start (next()), so the admin never promises a moment the regulator then refuses. A
	 * supplier's pause already says when.
	 */
	public static function retrying( Supplier_Error $error, int $retry ): string {
		if ( in_array( $error->reason, self::THROTTLE, true ) ) {
			return $error->getMessage();
		}

		$seconds = max( 1, $retry, self::next() );
		$at      = wp_date( 'H:i', time() + $seconds );

		return $error->getMessage() . ' ' . ( $seconds < 120
			? sprintf( 'Novi pokušaj za %d s (u %s).', $seconds, $at )
			: sprintf( 'Novi pokušaj za %d min (u %s).', (int) ceil( $seconds / 60 ), $at ) );
	}

	/**
	 * A new job starts: fault() and next() speak only of its own calls.
	 */
	public static function fresh(): void {
		self::$last = null;
	}

	/**
	 * Seconds until the last call this process settled may start again (its interval, a hold, backoff).
	 */
	public static function next(): int {
		return null === self::$last ? 0 : self::wait( self::$last );
	}

	/**
	 * A cURL message safe to keep: no address beyond scheme and host, no query, no file path (temporary
	 * certificate files), nothing that looks like a key=value secret, one line, at most 200 characters.
	 */
	public static function clean( string $message ): string {
		$message = (string) preg_replace( '/^\s*cURL error \d+:\s*/i', '', $message );
		$message = (string) preg_replace( '/\b((?:proxy-)?authorization|cookie|set-cookie)\b[^\r\n]*/i', '$1: [skriveno]', $message );
		$message = (string) preg_replace_callback(
			'#\b([a-z][a-z0-9+.-]*)://[^\s\'"<>]*#i',
			static fn ( array $m ): string => strtolower( $m[1] ) . '://' . strtolower( (string) wp_parse_url( $m[0], PHP_URL_HOST ) ),
			$message
		);
		$message = (string) preg_replace( '#(?<![\w:/.])(?:[A-Za-z]:)?[/\\\\][^\s,;\'"()]+#', '[datoteka]', $message );
		$message = (string) preg_replace( '/\?\S*/', '', $message );
		$message = (string) preg_replace( '/\b(pin|pass\w*|key|token|secret|auth\w*|user\w*)\s*[=:]\s*\S+/i', '$1=[skriveno]', $message );
		$message = trim( (string) preg_replace( '/[\x00-\x20\x7f]+/', ' ', $message ) );

		return mb_substr( $message, 0, 200 );
	}

	/**
	 * The shop saved this supplier's connection: refused secrets may be tried once more.
	 */
	public static function forgive( string $supplier ): void {
		Db::run( 'UPDATE {calls} SET auth = NULL, auth_reason = NULL, auth_message = NULL, failures = 0 WHERE supplier = ?', array( $supplier ) );
	}

	/**
	 * Calls nobody made for a month, without a refused login.
	 */
	public static function tidy(): void {
		$old = time() - 30 * DAY_IN_SECONDS;

		Db::run( 'DELETE FROM {calls} WHERE attempt_at < ? AND allowed_at < ? AND lease_until < ? AND auth IS NULL', array( $old, $old, $old ) );
	}

	/**
	 * Calls of the hub's per-connection table (until schema 14) move to their accounts.
	 */
	public static function adopt( string $legacy ): void {
		foreach ( Db::rows( 'SELECT l.endpoint, ' . sprintf( Db::UNIX, 'l.called_at' ) . ' AS at, c.* FROM ' . $legacy . ' l INNER JOIN {connections} c ON c.id = l.connection_id' ) as $row ) {
			self::seed( $row, (string) $row['endpoint'], (int) $row['at'] );
		}
	}

	/**
	 * A call the old hub made for this connection (endpoint, unix time), so its interval holds here too.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function seed( array $connection, string $endpoint, int $at ): void {
		$call = self::call( (string) $connection['supplier'], Connections::credentials( $connection ), $endpoint );

		self::ensure( $call );
		Db::run( 'UPDATE {calls} SET attempt_at = GREATEST(attempt_at, ?), connection_id = ? WHERE call_key = ?', array( $at, (int) $connection['id'], self::key( $call ) ) );
	}

	/**
	 * @param array<string, mixed> $call
	 * @return array<string, mixed> The call with its key, lease and bookkeeping.
	 * @throws Retry_Later
	 * @throws Supplier_Error
	 */
	private static function claim( array $call ): array {
		// Nothing reaches a supplier from an installation whose license is not confirmed for its domain
		// (a copy of the database on staging, an older answer before its first check).
		if ( ! License::confirm() ) {
			throw new Retry_Later( 300, 'Licenca još nije potvrđena za domenu ove trgovine. Pozivi dobavljaču čekaju potvrdu licence.' );
		}

		// While the old hub may still be at work for this shop, nothing here calls a supplier.
		$switch = \ConnectByCode\Migration\V1_Hub::wait();

		if ( $switch > 0 ) {
			throw new Retry_Later( $switch, 'Prijenos sa starog poslužitelja još traje. Pozivi dobavljaču čekaju da stari poslužitelj sigurno stane.' );
		}

		$call += array(
			'key'    => self::key( $call ),
			'lease'  => bin2hex( random_bytes( 8 ) ),
			'sent'   => false,
			'status' => 0,
			'errno'  => 0,
			'after'  => 0,
			'error'  => '',
			'ms'     => -1,
			'beat'   => time(),
		);

		$lock = 'cbc_call_' . md5( DB_NAME . Db::table( 'calls' ) . $call['key'] );

		if ( 1 !== (int) Db::value( 'SELECT GET_LOCK(?, 10)', array( $lock ) ) ) {
			throw new Retry_Later( 30, self::later( $call, 30 ) );
		}

		try {
			self::ensure( $call );

			$row = (array) Db::row( 'SELECT * FROM {calls} WHERE call_key = ?', array( $call['key'] ) );
			$now = time();

			if ( '' !== $call['secret'] && is_string( $row['auth'] ?? null ) && hash_equals( (string) $row['auth'], $call['secret'] ) ) {
				throw new Supplier_Error( (string) $row['auth_reason'], (string) $row['auth_message'] );
			}

			if ( self::DATA === $call['kind'] && (int) $row['lease_until'] > $now ) {
				$wait = min( 60, (int) $row['lease_until'] - $now );

				throw new Retry_Later( $wait, sprintf( 'Isti poziv dobavljaču je već u tijeku. Nastavljam automatski za %d s.', $wait ) );
			}

			$wait = self::allowed( $row, $call ) - $now;

			if ( $wait > 0 ) {
				// Kept on the row (the same moment allowed() gives), so the admin can say whose interval a job waits for.
				Db::run( 'UPDATE {calls} SET allowed_at = GREATEST(allowed_at, ?), connection_id = IF(? > 0, ?, connection_id) WHERE call_key = ?', array( $now + $wait, Worker::connection(), Worker::connection(), $call['key'] ) );

				throw new Retry_Later( $wait, self::later( $call, $wait ) );
			}

			Db::run(
				'UPDATE {calls} SET previous_at = attempt_at, attempt_at = ?, lease = ?, lease_until = ?, connection_id = ? WHERE call_key = ?',
				array( $now, $call['lease'], self::DATA === $call['kind'] ? $now + self::LEASE : 0, Worker::connection(), $call['key'] )
			);
		} finally {
			Db::value( 'SELECT RELEASE_LOCK(?)', array( $lock ) );
		}

		return $call;
	}

	/**
	 * Settles a request whose code returned normally. Some adapters read the HTTP status themselves after
	 * the call (an item without data, a busy server), so the observed status still decides: 429, and 503
	 * with Retry-After, hold the call as asked; 502, 503 and 504 without it are a temporary failure with
	 * the usual backoff and jitter, and so is a data call's transport error (a timeout, a broken
	 * connection) the adapter reads afterwards. The method's interval always stays the least wait.
	 *
	 * @param array<string, mixed> $call
	 */
	private static function answered( array $call ): void {
		$status = (int) $call['status'];
		$after  = (int) $call['after'];

		if ( 429 === $status || ( 503 === $status && $after > 0 ) ) {
			self::settle( $call, 'throttled', max( $after, (int) $call['every'], self::backoff( 1 ) ) );
		} elseif ( in_array( $status, self::TEMPORARY, true ) ) {
			self::settle( $call, 'failed' );
		} elseif ( self::DATA === $call['kind'] && 0 !== (int) $call['errno'] ) {
			self::settle( $call, $call['sent'] ? 'failed' : 'unsent' );
		} else {
			self::settle( $call, 'ok' );
		}
	}

	/**
	 * Settles a failed request and returns what the caller throws.
	 *
	 * @param array<string, mixed> $call
	 */
	private static function failed( array $call, Supplier_Error $error ): Supplier_Error {
		$status = (int) $call['status'];
		$after  = (int) $call['after'];

		if ( 429 === $status || ( 503 === $status && $after > 0 ) || in_array( $error->reason, self::THROTTLE, true ) ) {
			$seconds = max( $after, (int) $call['every'], self::backoff( 1 ) );

			self::settle( $call, 'throttled', $seconds );

			return in_array( $error->reason, self::THROTTLE, true )
				? $error
				: new Supplier_Error( 'rate', sprintf( 'Dobavljač traži pauzu između poziva. Novi pokušaj za %d min.', max( 1, (int) ceil( $seconds / 60 ) ) ), true );
		}

		if ( in_array( $error->reason, self::AUTH, true ) && ( 'rejected' !== $error->reason || in_array( $status, array( 0, 200, 401, 403 ), true ) ) ) {
			self::settle( $call, 'auth', 'locked' === $error->reason ? self::LOCKED : 0, $error );

			return $error;
		}

		// One photo the host does not have (404, or a redirect to an address that is not allowed): that
		// photo's problem, never a wait for every photo of the host (2.1.7). Its own request waits (the queue).
		if ( self::MEDIA === $call['kind'] && 'no_image' === $error->reason ) {
			self::settle( $call, 'absent' );

			return $error;
		}

		self::settle( $call, 'not_found' === $error->reason ? 'missing' : ( $call['sent'] ? 'failed' : 'unsent' ) );

		return $error;
	}

	/**
	 * @param array<string, mixed> $call
	 */
	private static function settle( array $call, string $outcome, int $hold = 0, ?Supplier_Error $error = null ): void {
		$now           = time();
		$call['took']  = (int) $call['ms'] >= 0 ? (int) $call['ms'] : (int) round( ( microtime( true ) - (float) ( $call['started'] ?? microtime( true ) ) ) * 1000 );
		$call['phase'] = 'ok' === $outcome && 0 === (int) $call['errno'] ? '' : self::phase( $call, $outcome ); // A photo's transport error settles as ok, and still says where.
		self::$last    = $call;

		$sets = array( 'lease = NULL', 'lease_until = 0', 'status = ?', 'last_errno = ?', 'last_http = ?', 'last_phase = ?', 'last_error = ?', 'last_ms = ?', 'last_at = ?' );
		$args = array( $outcome, min( 65535, max( 0, (int) $call['errno'] ) ), min( 65535, max( 0, (int) $call['status'] ) ), $call['phase'], (string) $call['error'], min( 4294967295, max( 0, $call['took'] ) ), $now );

		switch ( $outcome ) {
			case 'ok':
				$sets[] = 'failures = 0';
				break;

			case 'throttled':
				$sets[] = 'allowed_at = GREATEST(allowed_at, ?)';
				$args[] = $now + min( self::HOLD_MAX, $hold );
				break;

			case 'auth':
				$sets[] = 'attempt_at = previous_at, auth = ?, auth_reason = ?, auth_message = ?';
				array_push( $args, '' !== $call['secret'] ? $call['secret'] : null, $error ? $error->reason : 'rejected', $error ? mb_substr( $error->getMessage(), 0, 500 ) : '' );

				if ( $hold > 0 ) {
					$sets[] = 'allowed_at = GREATEST(allowed_at, ?)';
					$args[] = $now + $hold;
				}
				break;

			case 'unsent':
				$sets[] = 'attempt_at = previous_at';
				break;

			case 'missing':
			case 'failed':
				$failures = 1 + (int) Db::value( 'SELECT failures FROM {calls} WHERE call_key = ?', array( $call['key'] ) );

				if ( 'missing' === $outcome || ! $call['sent'] ) {
					$sets[] = 'attempt_at = previous_at';
				}

				$sets[] = 'failures = ?, allowed_at = GREATEST(allowed_at, ?)';
				array_push( $args, min( 65535, $failures ), $now + self::backoff( $failures ) );
				break;
		}

		$args[] = $call['key'];
		$args[] = $call['lease'];

		Db::run( 'UPDATE {calls} SET ' . implode( ', ', $sets ) . ' WHERE call_key = ? AND lease = ?', $args );
	}

	/**
	 * Where a call that did not succeed failed: from the cURL code, else the HTTP status, else the answer
	 * came (or nothing was sent) and the adapter refused what it read.
	 *
	 * @param array<string, mixed> $call
	 */
	private static function phase( array $call, string $outcome ): string {
		$errno = (int) $call['errno'];

		if ( 0 !== $errno ) {
			foreach ( self::PHASES as $phase => $codes ) {
				if ( in_array( $errno, $codes, true ) ) {
					return $phase;
				}
			}

			return 'transfer';
		}

		$status = (int) $call['status'];

		if ( $status > 0 && ( $status < 200 || $status >= 300 ) ) {
			return 'http';
		}

		return $status > 0 || $call['sent'] || 'unsent' !== $outcome ? 'response' : 'local';
	}

	/**
	 * Earliest start: the method's interval after the last attempt, or a later hold.
	 *
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $call
	 */
	private static function allowed( array $row, array $call ): int {
		$last = (int) $row['attempt_at'];

		return max( (int) $row['allowed_at'], $last > 0 && (int) $call['every'] > 0 ? $last + (int) $call['every'] : 0 );
	}

	/**
	 * 30 s, 60 s, 120 s … up to an hour, plus a random part as long as the step (at most 5 min), so shops
	 * that failed together come back over several hosting cron runs, not in the same minute. The wait is
	 * kept here, at the call, so it holds whoever starts the job (cron, visit, trigger).
	 */
	private static function backoff( int $failures ): int {
		$base = min( self::BACKOFF_MAX, self::BACKOFF_BASE * ( 2 ** min( 10, max( 0, $failures - 1 ) ) ) );

		return $base + wp_rand( 0, min( $base, 300 ) );
	}

	/**
	 * Retry-After as seconds: a number or an HTTP date. 0 when there is none.
	 */
	private static function seconds( string $value ): int {
		$value = trim( $value );

		if ( '' === $value ) {
			return 0;
		}

		if ( ctype_digit( $value ) ) {
			return min( self::HOLD_MAX, (int) $value );
		}

		$at = strtotime( $value );

		return false === $at ? 0 : min( self::HOLD_MAX, max( 0, $at - time() ) );
	}

	/**
	 * @param array<string, mixed> $call
	 */
	private static function ensure( array $call ): void {
		Db::run(
			'INSERT IGNORE INTO {calls} (call_key, supplier, method, kind) VALUES (?, ?, ?, ?)',
			array( self::key( $call ), (string) $call['supplier'], mb_substr( (string) $call['method'], 0, 64 ), (string) $call['kind'] )
		);
	}

	/**
	 * @param array<string, mixed> $call
	 */
	private static function key( array $call ): string {
		return hash( 'sha256', $call['kind'] . "\n" . $call['supplier'] . "\n" . $call['account'] . "\n" . $call['method'] );
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function secret( array $credentials ): string {
		$credentials = array_diff_key( $credentials, array_flip( self::VOLATILE ) );

		ksort( $credentials );

		return hash( 'sha256', (string) wp_json_encode( $credentials ) );
	}

	/**
	 * @param array<string, mixed> $call
	 */
	private static function later( array $call, int $wait ): string {
		$name = array(
			'asbis'     => 'ASBIS-a',
			'microline' => 'Microlinea',
			'msan'      => 'MSAN-a',
			'also'      => 'ALSO-a',
		)[ $call['supplier'] ] ?? 'dobavljača';

		return sprintf( 'Novi dohvat s %s kreće za %d min (u %s). Nastavljam automatski.', $name, max( 1, (int) ceil( $wait / 60 ) ), wp_date( 'H:i', time() + max( 1, $wait ) ) );
	}
}
