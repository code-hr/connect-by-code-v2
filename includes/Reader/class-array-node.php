<?php
/**
 * One JSON object or CSV row. Lists are walked through automatically, so images reaches every
 * image in a list and gallery/url every url of a list of objects. @key and key are the same.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Array_Node implements Node_Interface {

	public function __construct( private array $data ) {}

	public function values( string $path ): array {
		// A CSV column may contain a slash.
		if ( array_key_exists( $path, $this->data ) && is_scalar( $this->data[ $path ] ) ) {
			return self::clean( array( $this->data[ $path ] ) );
		}

		$parsed = Path::parse( $path );
		$steps  = $parsed['steps'];

		if ( '' !== $parsed['attr'] ) {
			$steps[] = array(
				'name'   => $parsed['attr'],
				'prefix' => false,
				'attr'   => '',
				'eq'     => '',
			);
		}

		$values = array();

		foreach ( self::select( array( $this->data ), $steps ) as $value ) {
			if ( is_array( $value ) ) {
				array_push( $values, ...self::scalars( $value ) );
			} else {
				$values[] = $value;
			}
		}

		return self::clean( $values );
	}

	public function has( string $path ): bool {
		if ( array_key_exists( $path, $this->data ) ) {
			return true;
		}

		$parsed = Path::parse( $path );
		$steps  = $parsed['steps'];

		if ( '' !== $parsed['attr'] ) {
			$steps[] = array(
				'name'   => $parsed['attr'],
				'prefix' => false,
				'attr'   => '',
				'eq'     => '',
			);
		}

		return (bool) self::select( array( $this->data ), $steps );
	}

	public function pairs( string $path, string $name, string $value = '.' ): array {
		$pairs = array();

		foreach ( self::select( array( $this->data ), Path::parse( $path )['steps'] ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$node = new self( $item );
			$key  = $node->values( $name )[0] ?? '';

			if ( '' !== $key ) {
				$pairs[ $key ] ??= array();
				array_push( $pairs[ $key ], ...$node->values( $value ) );
			}
		}

		// A plain object {"Color": "red"} is a set of pairs too.
		if ( ! $pairs ) {
			foreach ( self::select( array( $this->data ), Path::parse( $path )['steps'] ) as $item ) {
				if ( is_array( $item ) && ! array_is_list( $item ) ) {
					foreach ( $item as $key => $val ) {
						if ( is_scalar( $val ) && '' !== trim( (string) $val ) ) {
							$pairs[ (string) $key ] = array( trim( (string) $val ) );
						}
					}
				}
			}
		}

		return $pairs;
	}

	public function leaves(): array {
		$leaves = array();

		self::walk( $this->data, '', $leaves );

		return $leaves;
	}

	/**
	 * @param array $items Current values; a list is walked through.
	 * @param array $steps Parsed steps.
	 */
	private static function select( array $items, array $steps ): array {
		foreach ( $steps as $step ) {
			$next = array();

			foreach ( self::flatten( $items ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				foreach ( $item as $key => $value ) {
					if ( Path::matches( $step, (string) $key ) ) {
						array_push( $next, ...self::flatten( array( $value ) ) );
					}
				}
			}

			if ( '' !== $step['attr'] ) {
				$next = array_filter( $next, static fn( $v ) => is_array( $v ) && (string) ( $v[ $step['attr'] ] ?? '' ) === $step['eq'] );
			}

			$items = $next;
		}

		return $items;
	}

	/**
	 * Lists are opened one level; objects stay whole.
	 */
	private static function flatten( array $items ): array {
		$out = array();

		foreach ( $items as $item ) {
			if ( is_array( $item ) && array_is_list( $item ) ) {
				array_push( $out, ...$item );
			} else {
				$out[] = $item;
			}
		}

		return $out;
	}

	private static function scalars( array $value ): array {
		return array_is_list( $value ) ? array_filter( $value, 'is_scalar' ) : array();
	}

	private static function clean( array $values ): array {
		$out = array();

		foreach ( $values as $value ) {
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}

			$value = trim( (string) $value );

			if ( '' !== $value ) {
				$out[] = $value;
			}
		}

		return $out;
	}

	private static function walk( array $data, string $prefix, array &$leaves ): void {
		foreach ( $data as $key => $value ) {
			$path = array_is_list( $data ) ? rtrim( $prefix, '/' ) : $prefix . Path::generalize( (string) $key );

			if ( is_array( $value ) ) {
				self::walk( $value, array_is_list( $value ) ? $path : $path . '/', $leaves );
			} elseif ( null !== $value && '' !== $path ) {
				$leaves[] = array(
					'path'  => $path,
					'attrs' => array(),
					'text'  => is_bool( $value ) ? ( $value ? 'true' : 'false' ) : trim( (string) $value ),
				);
			}
		}
	}
}
