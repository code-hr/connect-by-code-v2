<?php
/**
 * Removes the hub token from the license option after a successful import.
 * The license key stays. Supplier passwords live in another option and are not touched.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class Keys {

	public static function drop_hub_token(): bool {
		$stored = get_option( 'cbc_hub_site', array() );

		if ( ! is_array( $stored ) || ! is_string( $stored['secret'] ?? null ) || '' === $stored['secret'] ) {
			return false;
		}

		$data = json_decode( Crypto::decrypt( $stored['secret'] ), true );

		if ( ! is_array( $data ) || ! isset( $data['token'] ) ) {
			return false;
		}

		$key = (string) ( $data['key'] ?? '' );

		if ( '' === $key ) {
			return false;
		}

		$stored['secret'] = Crypto::encrypt( (string) wp_json_encode( array( 'key' => $key ) ) );
		update_option( 'cbc_hub_site', $stored, false );

		return true;
	}
}
