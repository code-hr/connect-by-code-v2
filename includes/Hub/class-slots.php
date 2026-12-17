<?php
/**
 * License slots: which of the shop's suppliers work on its plan, as the hub decided them.
 *
 * A connection holds a slot once it is set up or while its check has not failed. The holders the shop did
 * not pause all work while the plan has room for them. When they outnumber the plan, after a downgrade,
 * all of them wait paused by the plan until the shop picks the ones that work, or a bigger plan has room.
 * The plan's number comes from the signed license (Slots::limit(), 0 = no limit).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Suppliers\Slots as Shop_Slots;

defined( 'ABSPATH' ) || exit;

class Slots {

	public const MANUAL = 'manual';

	public const PLAN = 'plan';

	/** @var array<int, true>|null Active connection ids for one request. */
	private static ?array $active = null;

	/**
	 * @param array<string, mixed> $connection
	 */
	public static function holds( array $connection ): bool {
		return null !== ( $connection['configured_at'] ?? null ) || Connections::FAILED !== (string) $connection['status'];
	}

	/**
	 * '' when the connection works, otherwise who paused it.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function paused( array $connection ): string {
		if ( (int) ( $connection['paused'] ?? 0 ) ) {
			return self::MANUAL;
		}

		if ( ! self::holds( $connection ) ) {
			return '';
		}

		return isset( self::active()[ (int) $connection['id'] ] ) ? '' : self::PLAN;
	}

	/**
	 * Whether the connection calls its supplier and keeps its local catalog: a working one, and one the
	 * shop paused while the plan has room for it next to the others. A pause stops writes to the shop,
	 * never the preparation of the supplier's data (2.1.3); a plan pause stops both.
	 *
	 * @param array<string, mixed> $connection
	 */
	public static function prepares( array $connection ): bool {
		$state = self::paused( $connection );

		if ( self::MANUAL !== $state ) {
			return '' === $state;
		}

		$limit = Shop_Slots::limit();

		return $limit < 1 || count( array_filter( Db::rows( 'SELECT * FROM {connections}' ), array( self::class, 'holds' ) ) ) <= $limit;
	}

	/**
	 * Whether this supplier may take or keep a slot: a new connection, new credentials or a resume.
	 */
	public static function room( string $supplier ): bool {
		$limit = Shop_Slots::limit();

		if ( $limit < 1 ) {
			return true;
		}

		$others = 0;

		foreach ( self::candidates() as $connection ) {
			if ( (string) $connection['supplier'] === $supplier ) {
				if ( isset( self::active()[ (int) $connection['id'] ] ) ) {
					return true;
				}

				continue;
			}

			++$others;
		}

		return $others < $limit;
	}

	/**
	 * @return array<int, true>
	 */
	public static function active(): array {
		if ( null === self::$active ) {
			$limit = Shop_Slots::limit();
			$ids   = array_map( static fn ( array $connection ): int => (int) $connection['id'], self::candidates() );

			self::$active = $limit > 0 && count( $ids ) > $limit ? array() : array_fill_keys( $ids, true );
		}

		return self::$active;
	}

	/**
	 * After a change to connections or the plan, within the same request.
	 */
	public static function forget(): void {
		self::$active = null;
	}

	/**
	 * Holders the shop did not pause.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function candidates(): array {
		return array_values( array_filter( Db::rows( 'SELECT * FROM {connections} WHERE paused = 0 ORDER BY id' ), array( self::class, 'holds' ) ) );
	}
}
