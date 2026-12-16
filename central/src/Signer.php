<?php
/**
 * Signs wake tokens with the trigger's own Ed25519 key (never the license key). The key id (kid) lets the
 * plugin trust several keys while one is replaced: a new key ships in the plugin first, then the trigger
 * signs with it, then the old id is removed (revoked) from the plugin.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

final class Signer {

	public function __construct( private string $kid, private string $secret ) {
		if ( SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			throw new \InvalidArgumentException( 'wake key' );
		}
	}

	/**
	 * A token for one installation: purpose wake or verify, valid for $life seconds, once.
	 *
	 * @param array{install_id: string, host: string, ref: string} $site
	 * @return array<string, int|string>
	 */
	public function token( array $site, string $purpose, int $now, int $life = 120 ): array {
		$token = array(
			'v'         => 1,
			'kid'       => $this->kid,
			'purpose'   => $purpose,
			'install'   => $site['install_id'],
			'host'      => $site['host'],
			'ref'       => $site['ref'],
			'ts'        => $now,
			'exp'       => $now + $life,
			'nonce'     => rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' ),
			'challenge' => 'verify' === $purpose ? rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' ) : '',
		);

		$token['sig'] = base64_encode( sodium_crypto_sign_detached( self::text( $token ), $this->secret ) );

		return $token;
	}

	/**
	 * The signed text, as the plugin builds it (Wake::text()).
	 *
	 * @param array<string, int|string> $token
	 */
	public static function text( array $token ): string {
		return implode( "\n", array( 'cbc-wake-v1', $token['kid'], $token['purpose'], $token['install'], $token['host'], $token['ref'], (string) (int) $token['ts'], (string) (int) $token['exp'], $token['nonce'], $token['challenge'] ) );
	}
}
