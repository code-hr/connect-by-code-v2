<?php
/**
 * What happened to each connection, kept for the shop's log: checks, catalog refreshes, and price and
 * stock refreshes that failed or came back. The log reads them after the last id it has (Log::pull).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

class Events {

	/** Events in one read. */
	public const PAGE = 200;

	/** Days the log has to read an event. */
	private const KEEP_DAYS = 30;

	/**
	 * @param array<string, int> $data
	 */
	public static function add( int $connection, string $event, string $message = '', string $reason = '', array $data = array() ): void {
		Db::run(
			'INSERT INTO {events} (connection_id, event, reason, message, data, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
			array(
				$connection,
				$event,
				'' === $reason ? null : $reason,
				'' === $message ? null : mb_substr( $message, 0, 500 ),
				array() === $data ? null : wp_json_encode( $data ),
			)
		);
	}

	/**
	 * Events after the given id, oldest first.
	 *
	 * @return list<array{id: int, supplier: string, event: string, reason: string, message: string, data: array<string, int>, time: int}>
	 */
	public static function after( int $after ): array {
		$rows = Db::rows(
			'SELECT e.id, c.supplier, e.event, e.reason, e.message, e.data, ' . sprintf( Db::UNIX, 'e.created_at' ) . ' AS time
			FROM {events} e
			JOIN {connections} c ON c.id = e.connection_id
			WHERE e.id > ?
			ORDER BY e.id
			LIMIT ' . self::PAGE,
			array( $after )
		);

		return array_map(
			static function ( array $row ): array {
				$data = json_decode( (string) $row['data'], true );

				return array(
					'id'       => (int) $row['id'],
					'supplier' => (string) $row['supplier'],
					'event'    => (string) $row['event'],
					'reason'   => (string) $row['reason'],
					'message'  => (string) $row['message'],
					'data'     => is_array( $data ) ? array_map( 'intval', $data ) : array(),
					'time'     => (int) $row['time'],
				);
			},
			$rows
		);
	}

	/**
	 * Events the log has read (up to $read) after a day, the others after 30 days as on the hub. The newest
	 * event stays, so its id is never handed out again (MySQL before 8.0 forgets AUTO_INCREMENT on restart).
	 */
	public static function purge( int $read ): void {
		$last = (int) Db::value( 'SELECT MAX(id) FROM {events}' );

		Db::run(
			'DELETE FROM {events} WHERE id < ? AND ( ( id <= ? AND created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY ) OR created_at < UTC_TIMESTAMP() - INTERVAL ' . self::KEEP_DAYS . ' DAY )',
			array( $last, $read )
		);
	}
}
