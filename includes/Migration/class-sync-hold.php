<?php
/**
 * Whether every sync of the shop waits: V1 0.5.24's local stop before the move (its button pressed in V1),
 * or the move from the old hub still under way (V1_Hub). Read by imports, offers, withdrawals, the
 * photo queue and the store-product pass; nothing in 2.1.0 sets the V1 flag, the move clears it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

defined( 'ABSPATH' ) || exit;

class Sync_Hold {

	public const OPTION = 'cbc_v2_hold';

	/** Who paused each supplier before V1's stop: supplier => manual | plan. */
	public const PRIOR = 'cbc_v2_hold_prior';

	public static function active(): bool {
		return '1' === (string) get_option( self::OPTION, '' ) || V1_Hub::holding();
	}

	/**
	 * @return array<string, string> Supplier => manual | plan, as it was before the migration stop.
	 */
	public static function prior(): array {
		$prior = get_option( self::PRIOR, array() );

		return is_array( $prior ) ? array_map( 'strval', $prior ) : array();
	}
}
