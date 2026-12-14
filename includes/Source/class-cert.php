<?php
/**
 * HTTPS with a client certificate (MSAN): Http with the stored PKCS#12 bundle added for this one
 * request, so every check of the WordPress HTTP API stays (SSRF, redirects, size limit). The CA chain
 * stored with it is trusted next to the public set, for this request only; the server is still verified.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Alerts;

defined( 'ABSPATH' ) || exit;

class Cert implements Source_Interface {

	public function fetch( array $source, Profile $profile, array $state ): Fetched {
		$name = $profile->expand( (string) ( $source['cert']['file'] ?? '' ) );
		$pin  = $profile->expand( (string) ( $source['cert']['pin'] ?? '' ) );
		$url  = $profile->expand( $source['url'], true );

		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return Fetched::refused( __( 'Izvor s certifikatom mora imati adresu koja počinje s https://.', 'connect-by-code' ) );
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return Fetched::refused( __( 'Hosting nema PHP ekstenziju cURL, pa ne može slati klijentski certifikat.', 'connect-by-code' ) );
		}

		$file = Certs::open( $name );

		if ( '' === $file ) {
			return Fetched::refused( __( 'Certifikat nije spremljen ili se ne može dešifrirati. Ponovno ga učitaj na kartici Povezivanje.', 'connect-by-code' ) );
		}

		$ca = Certs::trust( $name, $pin );

		// A wizard probe has no supplier yet to warn about.
		if ( isset( Profiles::all()[ $profile->id ] ) ) {
			self::warn( $profile->id, Certs::expiry( $name, $pin ) );
		}

		try {
			$fetched = Http::get(
				$url,
				array(
					'timeout'   => (int) $source['timeout'],
					'headers'   => Http::extra( (array) ( $source['auth'] ?? array() ), $profile ),
					'etag'      => (string) ( $state['etag'] ?? '' ),
					'modified'  => (string) ( $state['modified'] ?? '' ),
					'cert'      => array(
						'file' => $file,
						'pass' => $pin,
					),
					'ca'        => $ca,
					'into'      => (string) ( $state['into'] ?? '' ),
				)
			);
		} finally {
			wp_delete_file( $file );
			'' !== $ca && wp_delete_file( $ca );
		}

		if ( $fetched->ok() || ! preg_match( '/cURL error (\d+)/', $fetched->error, $m ) ) {
			return $fetched;
		}

		$failed        = Fetched::failed( self::reason( (int) $m[1] ) . ' (cURL ' . $m[1] . ')' );
		$failed->retry = $fetched->retry;

		return $failed;
	}

	/** TLS failures in words; a refused handshake is most often a certificate the server does not accept. */
	private static function reason( int $errno ): string {
		switch ( $errno ) {
			case 58:
				return __( 'Certifikat se ne može učitati: PIN ne odgovara ili je datoteka oštećena.', 'connect-by-code' );
			case 60:
				return __( 'Poslužitelj dobavljača koristi CA koji javni skup ne poznaje. Ako ti je dobavljač dao ca.pem, učitaj ga zajedno s certifikatom.', 'connect-by-code' );
			case 28:
				return __( 'Poslužitelj ne odgovara (isteklo vrijeme).', 'connect-by-code' );
			case 6:
			case 7:
				return __( 'Spajanje na poslužitelj nije uspjelo (adresa ili port).', 'connect-by-code' );
			default:
				return __( 'Poslužitelj je odbio vezu s certifikatom: certifikat nije izdan za ovaj servis, istekao je ili je opozvan.', 'connect-by-code' );
		}
	}

	/** An alert a month before the certificate expires, cleared once a new one is stored. */
	private static function warn( string $supplier, int $end ): void {
		if ( $end && $end - time() < Certs::WARN ) {
			Alerts::set(
				$supplier,
				'cert_expiry',
				/* translators: %s: date */
				sprintf( __( 'Klijentski certifikat ističe %s. Zatraži novi od dobavljača i učitaj ga na kartici Povezivanje.', 'connect-by-code' ), wp_date( 'j.n.Y.', $end ) )
			);
		} else {
			Alerts::clear( $supplier, 'cert_expiry' );
		}
	}
}
