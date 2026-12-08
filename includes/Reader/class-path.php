<?php
/**
 * The small path syntax that profiles use for every format, instead of XPath:
 *
 *   izdelekID                  child element (XML) or key (JSON, CSV column)
 *   category/name              nested
 *   @key, warranty/@uom        attribute (in JSON: key)
 *   opis[@id=longDescription]  one of several same-named elements, told apart by an attribute
 *   dodatneSlike/dodatnaSlika* numbered elements dodatnaSlika1..N, collected into a list
 *   /items/@baseURLForPictures attribute of an element above the record (XML only)
 *   .                          the current element's own text
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Path {

	/** @var array<string, array> Parsed paths, a record reads the same few paths thousands of times. */
	private static array $cache = array();

	/**
	 * @return array{steps: array<int, array{name: string, prefix: bool, attr: string, eq: string}>, attr: string}
	 */
	public static function parse( string $path ): array {
		if ( isset( self::$cache[ $path ] ) ) {
			return self::$cache[ $path ];
		}

		$parts = preg_split( '~/(?![^\[]*\])~', trim( $path, '/' ) );
		$attr  = '';
		$steps = array();

		if ( $parts && 0 === strpos( (string) end( $parts ), '@' ) ) {
			$attr = substr( (string) array_pop( $parts ), 1 );
		}

		foreach ( (array) $parts as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}

			$step = array(
				'name'   => $part,
				'prefix' => false,
				'attr'   => '',
				'eq'     => '',
			);

			if ( preg_match( '/^([^\[]+)\[@([^=\]]+)=([^\]]*)\]$/', $part, $m ) ) {
				$step['name'] = $m[1];
				$step['attr'] = $m[2];
				$step['eq']   = trim( $m[3], '"\'' );
			}

			if ( str_ends_with( $step['name'], '*' ) ) {
				$step['name']   = substr( $step['name'], 0, -1 );
				$step['prefix'] = true;
			}

			$steps[] = $step;
		}

		if ( count( self::$cache ) > 500 ) {
			self::$cache = array();
		}

		self::$cache[ $path ] = array(
			'steps' => $steps,
			'attr'  => $attr,
		);

		return self::$cache[ $path ];
	}

	/**
	 * @param array  $step A step from parse().
	 * @param string $name Element name or key.
	 */
	public static function matches( array $step, string $name ): bool {
		if ( $step['prefix'] ) {
			return 0 === strpos( $name, $step['name'] ) && ( '' === $step['name'] || ctype_digit( substr( $name, strlen( $step['name'] ) ) ) || strlen( $name ) === strlen( $step['name'] ) );
		}

		return $name === $step['name'];
	}

	/**
	 * Name used in detection for numbered siblings: dodatnaSlika12 becomes dodatnaSlika*.
	 */
	public static function generalize( string $name ): string {
		return preg_match( '/^(.*\D)\d+$/', $name, $m ) ? $m[1] . '*' : $name;
	}
}
