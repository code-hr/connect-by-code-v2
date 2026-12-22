<?php
/**
 * The shop's supplier connections on the local hub: the result of the last check, the shop's catalog
 * choice, the schedule and the pause.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Suppliers\Also;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Connections {

	public const CHECKING = 'checking';

	public const CONNECTED = 'connected';

	public const FAILED = 'failed';

	/** Failures of a set-up connection that heal() checks again: the supplier or the network, not the shop. */
	private const TEMPORARY = array( 'supplier_busy', 'supplier_offline', 'unexpected', 'rate', 'disk_full', 'server_error' );

	/** Where the technical line of a message starts (Calls::fault()). */
	private const DETAIL = 'Tehnički podaci:';

	/** Tables holding rows of a connection. */
	private const OWNED = array( 'catalogs', 'catalog_categories', 'catalog_products', 'connection_held', 'events', 'catalog_lookup', 'catalog_codes', 'catalog_fields' );

	/**
	 * Stores new credentials and queues a check. The previous result stays visible until the check
	 * finishes; a check token keeps an older check from overwriting a newer one.
	 *
	 * @param array<string, string> $credentials Working secrets the supplier calls use.
	 * @param array<string, string> $form        What the shop typed, to show in the form again.
	 * @return array<string, mixed>
	 */
	public static function save( string $supplier, array $credentials, int $expires_at, array $form = array() ): array {
		$check = bin2hex( random_bytes( 8 ) );

		if ( array() !== $form ) {
			$credentials['_form'] = $form;
		}

		$encrypted = Crypto::encrypt( (string) wp_json_encode( $credentials, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$existing  = self::find( $supplier );

		if ( null === $existing ) {
			Db::run(
				"INSERT INTO {connections} (supplier, credentials, cert_expires_at, status, check_token, created_at)
				VALUES (?, ?, ?, 'checking', ?, UTC_TIMESTAMP())",
				array( $supplier, $encrypted, $expires_at, $check )
			);
		} else {
			Db::run(
				"UPDATE {connections}
				SET credentials = ?, cert_expires_at = ?, status = 'checking', error = NULL, message = NULL, progress = 0, check_token = ?, checked_at = NULL
				WHERE id = ?",
				array( $encrypted, $expires_at, $check, (int) $existing['id'] )
			);
		}

		$connection = (array) self::find( $supplier );

		Slots::forget();
		Calls::forgive( $supplier );
		Events::add( (int) $connection['id'], 'connection.check', 'Provjera veze je pokrenuta.' );

		Queue::push(
			'connection_check',
			array(
				'connection' => (int) $connection['id'],
				'check'      => $check,
			)
		);

		return $connection;
	}

	/**
	 * A failed check runs again with the stored credentials, never configured connections only. Unlike
	 * save() nothing is forgiven: the call regulator and a refused login hold as before.
	 */
	public static function retry( string $supplier ): bool {
		$check = bin2hex( random_bytes( 8 ) );

		if ( 1 !== Db::run(
			"UPDATE {connections} SET status = 'checking', error = NULL, message = NULL, progress = 0, check_token = ?, checked_at = NULL
			WHERE supplier = ? AND status = 'failed' AND configured_at IS NULL",
			array( $check, $supplier )
		) ) {
			return false;
		}

		Slots::forget();
		Queue::push(
			'connection_check',
			array(
				'connection' => (int) ( self::find( $supplier )['id'] ?? 0 ),
				'check'      => $check,
			)
		);

		return true;
	}

	/**
	 * Checks the stored credentials again, e.g. a connection moved from the old hub. Nothing is forgiven:
	 * the call regulator and a refused login hold as before. Mapping, choice and settings stay.
	 */
	public static function recheck( int $id ): void {
		$check = bin2hex( random_bytes( 8 ) );

		Db::run(
			"UPDATE {connections} SET status = 'checking', error = NULL, message = NULL, progress = 0, check_token = ?, checked_at = NULL WHERE id = ?",
			array( $check, $id )
		);

		Slots::forget();
		Events::add( $id, 'connection.check', 'Provjera veze je pokrenuta.' );
		Queue::push(
			'connection_check',
			array(
				'connection' => $id,
				'check'      => $check,
			)
		);
	}

	/**
	 * Connections no job would ever change (2.1.3): a check without its job (moved from the old hub, or its
	 * job was lost) gets one, and a set-up connection whose check failed for a temporary reason is checked
	 * again an hour later, within the call regulator. Answers that need the shop (a refused login, a wrong
	 * file, a host key) stay until the shop acts. Runs with every schedule check; safe to repeat.
	 */
	public static function heal(): void {
		// 2.1.2 took ALSO's SCI 403 for a refused number: it locked the SCI call and failed the whole
		// connection. The lock goes (the regulator's times stay) and the connection is checked again.
		Db::run( "UPDATE {calls} SET auth = NULL, auth_reason = NULL, auth_message = NULL WHERE auth_reason = 'sci_rejected'" );

		// 2.1.4 took MSAN's cURL 56 (the connection closed after a whole answer, see Msan::curl()) for a
		// refused certificate: it locked the certificate and failed the connection. The lock goes (the
		// regulator's times stay) and a connection failed so is checked again, until a new answer settles the
		// call. A real refusal comes as a TLS alert or HTTP 401/403 and is locked again; a pause stays.
		Db::run( "UPDATE {calls} SET auth = NULL, auth_reason = NULL, auth_message = NULL WHERE supplier = 'msan' AND status = 'auth' AND last_errno = ?", array( CURLE_RECV_ERROR ) );
		$msan = null !== Db::value( "SELECT 1 FROM {calls} WHERE supplier = 'msan' AND status = 'auth' AND last_errno = ? LIMIT 1", array( CURLE_RECV_ERROR ) );

		$rows = Db::rows( "SELECT *, " . sprintf( Db::UNIX, 'checked_at' ) . " AS checked FROM {connections} WHERE status IN ('checking', 'failed')" );

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			if ( ! Slots::prepares( $row ) ) {
				continue;
			}

			if ( self::FAILED === (string) $row['status'] ) {
				if ( 'sci_rejected' === (string) $row['error'] || ( $msan && 'msan' === (string) $row['supplier'] && 'rejected' === (string) $row['error'] ) || ( null !== $row['configured_at'] && self::temporary( $row ) && (int) $row['checked'] < time() - HOUR_IN_SECONDS ) ) {
					self::recheck( $id );
				}

				continue;
			}

			$job = array(
				'connection' => $id,
				'check'      => (string) $row['check_token'],
			);

			if ( '' === $job['check'] ) {
				self::recheck( $id );
			} elseif ( ! Queue::pending( 'connection_check', $job ) && ! Queue::running( 'connection_check', $job ) ) {
				Events::add( $id, 'connection.check', 'Provjera veze je pokrenuta.' );
				Queue::push( 'connection_check', $job );
			}
		}
	}

	/**
	 * Whether a failed check failed for the supplier or the network (heal() tries it again), not for the shop.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function temporary( array $connection ): bool {
		return in_array( (string) ( $connection['error'] ?? '' ), self::TEMPORARY, true );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function find( string $supplier ): ?array {
		return Db::row( 'SELECT * FROM {connections} WHERE supplier = ?', array( $supplier ) );
	}

	/**
	 * Whether an own supplier's saved source travels unencrypted (HTTP whose server has no HTTPS, or anonymous
	 * FTP). A login goes over plain HTTP only with the source's consent (Custom_File::http_save()).
	 */
	public static function plain( string $supplier ): bool {
		$connection = Custom::is( $supplier ) ? self::find( $supplier ) : null;

		return null !== $connection && Custom_File::plain( self::credentials( $connection ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function by_id( int $id ): ?array {
		return Db::row( 'SELECT * FROM {connections} WHERE id = ?', array( $id ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		return Db::rows( 'SELECT * FROM {connections} ORDER BY id' );
	}

	/**
	 * The shop's pause: its catalog keeps being prepared (Slots::prepares()), only the shop stops writing
	 * it into WooCommerce. A connection the plan has no room for stops its jobs.
	 */
	public static function pause( int $id, bool $paused ): void {
		Db::run( 'UPDATE {connections} SET paused = ? WHERE id = ?', array( (int) $paused, $id ) );
		Slots::forget();

		$row = self::by_id( $id );

		if ( $paused && null !== $row && ! Slots::prepares( $row ) ) {
			Queue::stop_connection( $id );
		}

		Schedule::soon();
	}

	/**
	 * The suppliers the shop picks to work after a downgrade, none up to the plan's slots. The other holders
	 * pause until the shop resumes them.
	 *
	 * @param list<int> $ids
	 */
	public static function keep( array $ids ): void {
		foreach ( self::all() as $connection ) {
			if ( Slots::holds( $connection ) ) {
				Db::run( 'UPDATE {connections} SET paused = ? WHERE id = ?', array( (int) ! in_array( (int) $connection['id'], $ids, true ), (int) $connection['id'] ) );
			}
		}

		Slots::forget();
		Schedule::soon();
	}

	/**
	 * The connection with its catalog, events and calls.
	 */
	public static function remove( int $id ): void {
		Queue::stop_connection( $id );

		Db::transaction(
			static function () use ( $id ): void {
				foreach ( self::OWNED as $table ) {
					Db::run( 'DELETE FROM {' . $table . '} WHERE connection_id = ?', array( $id ) );
				}

				Db::run( 'DELETE FROM {connections} WHERE id = ?', array( $id ) );
			}
		);

		// The refresh state first: ending it touches the connection's folder, which then goes as a whole.
		Catalog\Run::forget( $id );
		Files::remove( $id );
		Slots::forget();
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	private static function decoded( array $connection ): array {
		$credentials = json_decode( Crypto::decrypt( (string) $connection['credentials'] ), true );

		return is_array( $credentials ) ? $credentials : array();
	}

	/**
	 * Adds keys to the stored credentials without a new check, e.g. the shop's column choice.
	 *
	 * @param array<string, string> $patch
	 */
	public static function merge_credentials( int $id, array $patch ): void {
		$row = self::by_id( $id );

		if ( null === $row ) {
			return;
		}

		$credentials = array_merge( self::credentials( $row ), $patch );

		Db::run(
			'UPDATE {connections} SET credentials = ? WHERE id = ?',
			array( Crypto::encrypt( (string) wp_json_encode( $credentials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), $id )
		);
	}

	/**
	 * The working credentials, without the shop's form.
	 *
	 * @param array<string, mixed> $connection
	 * @return array<string, string>
	 */
	public static function credentials( array $connection ): array {
		$credentials = self::decoded( $connection );
		unset( $credentials['_form'] );
		$out = array();

		foreach ( $credentials as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ (string) $key ] = (string) $value;
			}
		}

		return $out;
	}

	/**
	 * Keeps what the shop typed when the credentials stay the same.
	 *
	 * @param array<string, mixed>  $connection
	 * @param array<string, string> $form
	 */
	public static function remember_form( array $connection, array $form ): void {
		$decoded          = self::decoded( $connection );
		$decoded['_form'] = $form;

		Db::run(
			'UPDATE {connections} SET credentials = ? WHERE id = ?',
			array(
				Crypto::encrypt( (string) wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
				(int) $connection['id'],
			)
		);
	}

	/**
	 * What the shop typed last, to show in the form again. Secrets of certificates never leave.
	 *
	 * @param array<string, mixed> $connection
	 * @return array<string, string>
	 */
	public static function form( array $connection ): array {
		$decoded = self::decoded( $connection );
		$out     = array();

		if ( is_array( $decoded['_form'] ?? null ) ) {
			foreach ( $decoded['_form'] as $key => $value ) {
				if ( is_scalar( $value ) && self::showable( (string) $value ) ) {
					$out[ (string) $key ] = (string) $value;
				}
			}
		}

		if ( array() !== $out ) {
			return $out;
		}

		foreach ( self::legacy_form( (string) ( $connection['supplier'] ?? '' ), self::credentials( $connection ) ) as $key => $value ) {
			if ( self::showable( $value ) ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * A form for credentials stored before the hub kept forms.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, string>
	 */
	private static function legacy_form( string $supplier, array $credentials ): array {
		if ( 'microline' === $supplier && '' !== ( $credentials['customer_key'] ?? '' ) && '' !== ( $credentials['password'] ?? '' ) ) {
			return array(
				'access' => 'link',
				'link'   => 'https://www.microline.hr/Microline.Screen.Report_Microline.Screen.Report.ItemListAndData.ashx?' . http_build_query(
					array(
						'customerKey' => $credentials['customer_key'],
						'password'    => $credentials['password'],
					)
				),
			);
		}

		if ( 'msan' === $supplier && '' !== ( $credentials['cert'] ?? '' ) ) {
			return array(
				'cert_mode' => 'p12',
				'file_p12'  => 'Certifikat je spremljen',
			);
		}

		$out = array();

		foreach ( $credentials as $key => $value ) {
			if ( ! in_array( $key, array( 'cert', 'key', 'ca' ), true ) && self::showable( $value ) ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	private static function showable( string $value ): bool {
		return '' !== $value && strlen( $value ) <= 2000 && ! str_contains( $value, 'BEGIN ' );
	}

	/**
	 * Whether these are exactly the stored credentials.
	 *
	 * @param array<string, mixed>  $connection
	 * @param array<string, string> $credentials
	 */
	public static function same( array $connection, array $credentials ): bool {
		$stored = self::pack( self::credentials( $connection ) );
		$given  = self::pack( $credentials );

		return strlen( $stored ) === strlen( $given ) && hash_equals( $stored, $given );
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private static function pack( array $credentials ): string {
		ksort( $credentials );
		$pairs = array();

		foreach ( $credentials as $key => $value ) {
			$pairs[] = (string) $key . "\0" . (string) $value;
		}

		return implode( "\n", $pairs );
	}

	/**
	 * Records a finished check without touching the credentials or queueing another one.
	 */
	public static function finish( int $id, string $status, string $error, string $message ): void {
		Db::run(
			'UPDATE {connections} SET status = ?, error = ?, message = ?, checked_at = UTC_TIMESTAMP() WHERE id = ?',
			array( $status, $error, mb_substr( $message, 0, 500 ), $id )
		);
	}

	/**
	 * Percent and sentence while a check is still running. A finished check is left alone.
	 */
	public static function progress( int $id, int $pct, string $message ): void {
		Db::run(
			'UPDATE {connections} SET progress = ?, message = ? WHERE id = ? AND status = ?',
			array( max( 0, min( 99, $pct ) ), mb_substr( $message, 0, 500 ), $id, self::CHECKING )
		);
	}

	public static function mark( int $id, string $check, string $status, ?string $error = null, ?string $message = null ): bool {
		return Db::run(
			'UPDATE {connections} SET status = ?, error = ?, message = ?, checked_at = UTC_TIMESTAMP() WHERE id = ? AND check_token = ?',
			array( $status, $error, null === $message ? null : mb_substr( $message, 0, 500 ), $id, $check )
		) > 0;
	}

	/**
	 * Every connection as the plugin sees it, each with its slot.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function views(): array {
		return array_map(
			static fn ( array $connection ): array => self::view( $connection, Slots::paused( $connection ) ),
			self::all()
		);
	}

	/**
	 * Connection as the plugin sees it. Credentials stay inside the hub.
	 *
	 * @param array<string, mixed> $connection
	 * @param string               $paused Slots::paused(): '', manual or plan.
	 * @return array<string, mixed>
	 */
	public static function view( array $connection, string $paused = '' ): array {
		$view = array(
			'supplier'        => (string) $connection['supplier'],
			'status'          => (string) $connection['status'],
			'paused'          => $paused,
			'error'           => (string) ( $connection['error'] ?? '' ),
			'message'         => (string) ( $connection['message'] ?? '' ),
			'progress'        => max( 0, min( 100, (int) ( $connection['progress'] ?? 0 ) ) ),
			'cert_expires_at' => (int) $connection['cert_expires_at'],
			'checked_at'      => null === $connection['checked_at'] ? 0 : (int) strtotime( $connection['checked_at'] . ' UTC' ),
			'configured_at'   => null === ( $connection['configured_at'] ?? null ) ? 0 : (int) strtotime( $connection['configured_at'] . ' UTC' ),
			'created_at'      => empty( $connection['created_at'] ) ? 0 : (int) strtotime( (string) $connection['created_at'] . ' UTC' ),
			'retry_at'        => self::retry_at( $connection ),
			'waiting_until'   => self::waiting_until( $connection ),
			'detail'          => '',
		);

		// The technical line (Calls::fault()) goes apart from the message: shown under details, easy to copy.
		$at = strpos( $view['message'], self::DETAIL );

		if ( false !== $at ) {
			$view['detail']  = trim( substr( $view['message'], $at ) );
			$view['message'] = trim( substr( $view['message'], 0, $at ) );
		}

		if ( Custom::is( (string) $connection['supplier'] ) ) {
			$credentials = self::credentials( $connection );
			$probe       = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
			$map         = json_decode( (string) ( $credentials['map'] ?? '' ), true );

			if ( is_array( $probe ) && self::CONNECTED === $view['status'] && ! self::has_preview( $probe ) ) {
				$probe['preview'] = Custom_File::preview( Store::source( (int) $connection['id'] ) );
			}

			if ( is_array( $probe ) && self::CONNECTED === $view['status'] && '' === trim( (string) ( $probe['source'] ?? '' ) ) ) {
				$path = Files::path( (int) $connection['id'], Custom_File::CATALOG );

				if ( is_file( $path ) ) {
					$outline = Custom_File::outline( $path );
					$source  = $outline['source'];

					foreach ( Custom_Sources::extra( $credentials ) as $extra ) {
						$file = Files::path( (int) $connection['id'], Custom_Sources::file( $extra['id'] ) );

						if ( is_file( $file ) ) {
							$source = Custom_File::join_source( $source, Custom_File::outline( $file )['source'] );
						}
					}

					$probe['source'] = $source;

					if ( ! isset( $probe['nests'] ) || ! is_array( $probe['nests'] ) ) {
						$probe['nests'] = $outline['nests'];
					}
				}
			}

			$view['label']   = (string) ( $credentials['label'] ?? '' );
			$view['sources'] = Custom_Sources::view( $credentials, is_array( $probe ) ? $probe : array() );
			$view['mapped'] = is_array( $map ) && '' !== (string) ( $map['sku'] ?? '' );
			$view['probe']  = is_array( $probe ) ? $probe : null;
			$view['map']    = is_array( $map ) ? $map : null;
		}

		return $view;
	}

	/**
	 * @param array<string, mixed> $probe
	 */
	private static function has_preview( array $probe ): bool {
		if ( ! is_array( $probe['preview'] ?? null ) ) {
			return false;
		}

		foreach ( $probe['preview'] as $item ) {
			if ( is_array( $item ) && '' !== trim( (string) ( $item['key'] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * When ALSO still holds the XML gateway shut, unix time it opens. Otherwise 0.
	 *
	 * @param array<string, mixed> $connection
	 */
	/**
	 * While a check waits for its next attempt (the supplier's interval, a retry after a failure) and that
	 * is more than half a minute away: when it starts. 0 while it runs or is about to.
	 *
	 * @param array<string, mixed> $connection
	 */
	private static function waiting_until( array $connection ): int {
		if ( self::CHECKING !== (string) $connection['status'] || ! function_exists( 'as_next_scheduled_action' ) ) {
			return 0;
		}

		$payload = array(
			'connection' => (int) $connection['id'],
			'check'      => (string) $connection['check_token'],
		);

		if ( Queue::running( 'connection_check', $payload ) ) {
			return 0;
		}

		$at = Queue::waiting( 'connection_check', $payload );

		return $at > time() + 30 ? $at : 0;
	}

	private static function retry_at( array $connection ): int {
		if ( 'also' !== ( $connection['supplier'] ?? '' ) ) {
			return 0;
		}

		$id = (int) $connection['id'];

		if ( Catalogs::reusable( $id ) || Catalogs::busy( $id ) ) {
			return 0;
		}

		$wait = Calls::wait( Also::catalog_call( self::credentials( $connection ) ) );

		return $wait > 0 ? time() + $wait : 0;
	}
}
