<?php
/**
 * The shop refuses a supplier target that is not the operation's host.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Fetch;

defined( 'ABSPATH' ) || exit;

class Guard {

	/** @var array<string, list<string>> */
	private const HOSTS = array(
		'also.xml'         => array( 'b2b.also.com' ),
		'also.sftp'        => array( 'paco.also.com' ),
		'also.datasheet'   => array( 'cby.also.com' ),
		'msan.list'        => array( 'b2b.msan.hr' ),
		'msan.image'       => array( 'b2b.msan.hr' ),
		'asbis.file'       => array( 'services.it4profit.com' ),
		'microline.report' => array( 'www.microline.hr' ),
	);

	public static function allows( string $operation, string $host ): bool {
		$host   = strtolower( $host );
		$family = implode( '.', array_slice( explode( '.', $operation ), 0, 2 ) );

		if ( isset( self::HOSTS[ $operation ] ) || isset( self::HOSTS[ $family ] ) ) {
			return in_array( $host, self::HOSTS[ $operation ] ?? self::HOSTS[ $family ], true );
		}

		return str_starts_with( $operation, 'custom.' ) && self::public_host( $host );
	}

	public static function public_host( string $host ): bool {
		$host = strtolower( trim( $host ) );

		if ( '1' === getenv( 'CBC_FETCH_TEST' ) && defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE && in_array( $host, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.local' ) ) {
			return false;
		}

		if ( false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return 1 === preg_match( '/^[a-z0-9.-]{1,253}$/', $host );
		}

		return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}
}
