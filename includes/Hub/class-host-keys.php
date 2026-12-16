<?php
/**
 * SSH server keys of the shop's own SFTP suppliers, one per server (host and port), in the option V2
 * kept them in (cbc_host_keys: "host:port" → "SHA256:…"). An unknown key is never taken silently: the
 * first "Testiraj vezu" shows its fingerprint and stops before the login; the merchant compares it with
 * the one the supplier gave and runs "Testiraj vezu" again within 15 minutes, which takes exactly that
 * key. Background jobs never take a key. From then on another key always stops the connection before
 * the login goes out.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Suppliers\Supplier_Error;

defined( 'ABSPATH' ) || exit;

class Host_Keys {

	private const OPTION = 'cbc_host_keys';

	/** Fingerprints shown on a first connection: "host:port" → [fingerprint, shown at]. */
	private const SHOWN = 'cbc_host_keys_shown';

	private const CONFIRM = 900;

	/**
	 * @throws Supplier_Error When the server shows no key, or another one than before.
	 */
	public static function check( string $host, int $port, string $offered ): void {
		$server = strtolower( $host ) . ':' . $port;
		$all    = get_option( self::OPTION, array() );
		$all    = is_array( $all ) ? $all : array();
		$known  = (string) ( $all[ $server ] ?? '' );

		if ( '' === $offered ) {
			throw new Supplier_Error( 'host_key', 'SFTP poslužitelj nije dokazao svoj ključ. Veza je prekinuta.' );
		}

		if ( '' === $known ) {
			$shown = get_option( self::SHOWN, array() );
			$shown = is_array( $shown ) ? $shown : array();
			$prior = $shown[ $server ] ?? array( '', 0 );
			$check = 'connection_check' === Worker::type();

			if ( $check && hash_equals( (string) $prior[0], $offered ) && time() - (int) $prior[1] <= self::CONFIRM ) {
				$all[ $server ] = $offered;
				unset( $shown[ $server ] );
				update_option( self::OPTION, $all, false );
				update_option( self::SHOWN, $shown, false );

				return;
			}

			if ( $check ) {
				$shown[ $server ] = array( $offered, time() );
				update_option( self::SHOWN, array_slice( $shown, -20, null, true ), false );
			}

			throw new Supplier_Error( 'host_key', sprintf( 'Prvo povezivanje sa SFTP poslužiteljem %1$s: poslužitelj se predstavlja otiskom %2$s. Usporedi ga s otiskom koji ti je dao dobavljač; ako je isti, u roku od 15 min ponovno pokreni „Testiraj vezu” i otisak će biti zapamćen. Pristupni podaci nisu poslani.', $server, $offered ) );
		}

		if ( ! hash_equals( $known, $offered ) ) {
			throw new Supplier_Error( 'host_key', sprintf( 'Ključ SFTP poslužitelja se promijenio: očekivan je otisak %1$s, a poslužitelj se predstavlja otiskom %2$s. Veza je prekinuta i pristupni podaci nisu poslani.', $known, $offered ) );
		}
	}
}
