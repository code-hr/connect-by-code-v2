<?php
/**
 * EAN-8, UPC-A, EAN-13 and GTIN-14 with a correct check digit.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

class Gtin {

	public static function valid( string $code ): bool {
		if ( ! preg_match( '/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $code ) || '' === trim( $code, '0' ) ) {
			return false;
		}

		$digits = array_reverse( str_split( $code ) );
		$sum    = 0;

		foreach ( array_slice( $digits, 1 ) as $i => $digit ) {
			$sum += (int) $digit * ( 0 === $i % 2 ? 3 : 1 );
		}

		return ( 10 - $sum % 10 ) % 10 === (int) $digits[0];
	}

	/**
	 * The first valid code, EAN-13 before the other lengths.
	 *
	 * @param list<string> $codes
	 */
	public static function best( array $codes ): string {
		$valid = array_values( array_filter( array_map( 'trim', $codes ), array( self::class, 'valid' ) ) );

		usort( $valid, static fn ( string $a, string $b ): int => (int) ( 13 !== strlen( $a ) ) <=> (int) ( 13 !== strlen( $b ) ) );

		return $valid[0] ?? '';
	}
}
