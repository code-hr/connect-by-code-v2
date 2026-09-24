<?php
/**
 * Brand names and article counts from a downloaded catalog.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Catalog;

use ConnectByCode\Pricing\Calculator;

defined( 'ABSPATH' ) || exit;

class Brands {

	/**
	 * Case-insensitive key. The table keeps the supplier's spelling.
	 */
	public static function key( string $label ): string {
		$label = trim( $label );

		if ( '' === $label ) {
			return '';
		}

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
	}

	/**
	 * Human brand on a feed row. Microline uses the price-file name, not the catalog code.
	 *
	 * @param array<string, string> $row
	 */
	public static function from_row( string $slug, array $row ): string {
		if ( 'microline' === $slug ) {
			$name = trim( (string) ( $row['tradeMark'] ?? '' ) );
			$code = trim( (string) ( $row['tradeMarkKey'] ?? '' ) );

			if ( '' === $name || '' === $code || 0 === strcasecmp( $name, $code ) ) {
				return '';
			}

			return $name;
		}

		if ( 'asbis' === $slug ) {
			return trim( (string) ( $row['VENDOR_NAME'] ?? '' ) );
		}

		if ( 'also' === $slug ) {
			return trim( (string) ( $row['Proizvodjac'] ?? '' ) );
		}

		if ( 'msan' === $slug ) {
			return trim( (string) ( $row['Brand'] ?? '' ) );
		}

		return '';
	}

	/**
	 * Category ids that are marked for import, same rule as the feed.
	 *
	 * @param array<string, mixed> $selections
	 * @return array<string, true>
	 */
	public static function selected_ids( array $selections ): array {
		$out = array();

		foreach ( $selections as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$on = ! empty( $row['enabled'] ) || ! empty( $row['selected'] );

			if ( ! $on || (int) ( $row['term_id'] ?? 0 ) < 1 ) {
				continue;
			}

			$out[ (string) $id ] = true;
		}

		return $out;
	}

	/**
	 * Brands that appear in the given categories.
	 *
	 * @param array<string, mixed>                $meta
	 * @param array<string, true>                 $selected
	 * @param array<string, array<string, mixed>> $selections
	 * @return array<int, array{key: string, label: string, count: int, inherit: string}>
	 */
	public static function list_for( string $slug, array $meta, array $selected, array $selections = array(), float $default = 0.0 ): array {
		if ( array() === $selected ) {
			return array();
		}

		$counts  = array();
		$labels  = array();
		$sources = array();

		$add = static function ( string $label, string $cat_id ) use ( &$counts, &$labels, &$sources ): void {
			$label = trim( $label );

			if ( '' === $label ) {
				return;
			}

			$key = self::key( $label );

			if ( '' === $key ) {
				return;
			}

			if ( ! isset( $labels[ $key ] ) ) {
				$labels[ $key ]  = $label;
				$counts[ $key ]  = 0;
				$sources[ $key ] = array();
			}

			++$counts[ $key ];

			if ( '' !== $cat_id ) {
				$sources[ $key ][ $cat_id ] = true;
			}
		};

		if ( 'microline' === $slug ) {
			$names = self::microline_names( (string) ( $meta['price_file'] ?? '' ) );
			$path  = (string) ( $meta['cache_file'] ?? '' );

			if ( '' === $path || ! is_readable( $path ) ) {
				return array();
			}

			Indexer::each_map(
				$path,
				array( 'item', 'ITEM' ),
				static function ( array $row ) use ( $selected, $names, $add ): void {
					$cat = self::picked( self::microline_ids( $row ), $selected );

					if ( '' === $cat ) {
						return;
					}

					$item = Indexer::cell( $row, array( 'key', 'itemKey', 'itemkey' ) );
					$add( (string) ( $names[ $item ] ?? '' ), $cat );
				}
			);
		} elseif ( 'asbis' === $slug ) {
			$path = (string) ( $meta['cache_file'] ?? '' );

			if ( '' === $path || ! is_readable( $path ) ) {
				return array();
			}

			Indexer::each_map(
				$path,
				array( 'PRICE' ),
				static function ( array $row ) use ( $selected, $add ): void {
					$code = trim( (string) ( $row['GROUP_ID'] ?? $row['group'] ?? '' ) );
					$cat  = '' === $code ? '' : self::picked( array( 'type:' . $code ), $selected );

					if ( '' === $cat ) {
						return;
					}

					$add( (string) ( $row['VENDOR_NAME'] ?? '' ), $cat );
				}
			);
		} elseif ( 'also' === $slug ) {
			$path = (string) ( $meta['cache_file'] ?? '' );

			if ( '' === $path || ! is_readable( $path ) ) {
				return array();
			}

			Indexer::each_map(
				$path,
				array( 'viewCustomerDiscount' ),
				static function ( array $row ) use ( $selected, $add ): void {
					$cat = self::picked( self::also_ids( $row ), $selected );

					if ( '' === $cat ) {
						return;
					}

					$add( (string) ( $row['Proizvodjac'] ?? '' ), $cat );
				}
			);
		} elseif ( 'msan' === $slug ) {
			$path = (string) ( $meta['products_file'] ?? '' );
			$cats = self::msan_categories( self::msan_map_path( $meta ) );

			if ( '' === $path || ! is_readable( $path ) ) {
				return array();
			}

			Indexer::each_map(
				$path,
				array( 'Table', 'Product', 'Table1' ),
				static function ( array $row ) use ( $selected, $cats, $add ): void {
					$sku = Indexer::cell( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );
					$ids = array();

					foreach ( (array) ( $cats[ $sku ] ?? array() ) as $cat ) {
						$ids[] = 'type:' . $cat;
					}

					$code = Indexer::cell( $row, array( 'CategoryId', 'CategoryID', 'ProductTypeId' ) );

					if ( '' !== $code ) {
						$ids[] = 'type:' . $code;
					}

					$cat = self::picked( $ids, $selected );

					if ( '' === $cat ) {
						return;
					}

					$add( (string) ( $row['Brand'] ?? '' ), $cat );
				}
			);
		}

		$out = array();

		foreach ( $labels as $key => $label ) {
			$out[] = array(
				'key'     => $key,
				'label'   => $label,
				'count'   => (int) ( $counts[ $key ] ?? 0 ),
				'inherit' => self::inherit_text( array_keys( $sources[ $key ] ?? array() ), $selections, $default ),
			);
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return strcasecmp( (string) $a['label'], (string) $b['label'] );
			}
		);

		return $out;
	}

	/**
	 * @param array<string, mixed> $posted
	 * @return array<string, array{label: string, margin: float, margin_set: bool}>
	 */
	public static function from_post( array $posted ): array {
		$out = array();

		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$key   = self::key( $label );
			$raw   = isset( $row['margin'] ) && is_scalar( $row['margin'] ) ? trim( (string) $row['margin'] ) : '';

			if ( '' === $key || '' === $raw || ! is_numeric( str_replace( ',', '.', $raw ) ) ) {
				continue;
			}

			$out[ $key ] = array(
				'label'      => $label,
				'margin'     => (float) str_replace( ',', '.', $raw ),
				'margin_set' => true,
			);
		}

		return $out;
	}

	/**
	 * First selected category, in the same order the feed uses for the price.
	 *
	 * @param array<int, string>  $ids
	 * @param array<string, true> $selected
	 */
	private static function picked( array $ids, array $selected ): string {
		foreach ( $ids as $id ) {
			if ( isset( $selected[ $id ] ) ) {
				return (string) $id;
			}
		}

		return '';
	}

	/**
	 * Margin that applies while the brand field is empty.
	 *
	 * @param array<int, string>                  $cat_ids
	 * @param array<string, array<string, mixed>> $selections
	 */
	private static function inherit_text( array $cat_ids, array $selections, float $default ): string {
		$margins = array();
		$names   = array();
		$own     = false;

		foreach ( $cat_ids as $id ) {
			$sel   = is_array( $selections[ $id ] ?? null ) ? $selections[ $id ] : array();
			$value = Calculator::effective_margin( $sel, $default );
			$token = self::format_margin( $value );
			$margins[ $token ] = $value;
			$name  = trim( (string) ( $sel['label'] ?? '' ) );

			if ( '' !== $name ) {
				$names[ $name ] = true;
			}

			if ( '' !== Calculator::margin_input_value( $sel ) ) {
				$own = true;
			}
		}

		if ( count( $margins ) > 1 ) {
			return 'različito po kategoriji';
		}

		$margin = array() === $margins ? $default : (float) reset( $margins );
		$text   = self::format_margin( $margin ) . '%';

		if ( 1 === count( $names ) ) {
			return $text . ' iz kategorije ' . (string) array_key_first( $names );
		}

		if ( ! $own ) {
			return $text . ' zadana marža';
		}

		return $text . ' iz više kategorija';
	}

	private static function format_margin( float $margin ): string {
		$text = rtrim( rtrim( number_format( $margin, 2, '.', '' ), '0' ), '.' );

		return '' === $text ? '0' : $text;
	}

	/**
	 * @param array<string, string> $row
	 * @return array<int, string>
	 */
	private static function microline_ids( array $row ): array {
		$ids  = array();
		$sub  = Indexer::cell( $row, array( 'itemSubType', 'subGroup', 'subType' ) );
		$type = Indexer::cell( $row, array( 'itemTypeKey', 'group', 'itemType', 'type' ) );

		if ( '' !== $sub ) {
			$ids[] = 'sub:' . $sub;
		}

		if ( '' !== $type ) {
			$ids[] = 'type:' . $type;
		}

		return $ids;
	}

	/**
	 * @param array<string, string> $row
	 * @return array<int, string>
	 */
	private static function also_ids( array $row ): array {
		$ids = array();
		$l1  = trim( (string) ( $row['WEB_NadGrupa'] ?? $row['group'] ?? '' ) );
		$l2  = trim( (string) ( $row['WEB_Grupa'] ?? $row['subGroup'] ?? '' ) );
		$l3  = trim( (string) ( $row['WEB_Podgrupa'] ?? '' ) );

		if ( '' !== $l3 ) {
			$ids[] = 'sub:' . implode( '|', array_filter( array( $l1, $l2, $l3 ) ) );
		}

		if ( '' !== $l2 ) {
			$ids[] = 'type:' . ( ( '' !== $l1 && '' !== $l2 ) ? $l1 . '|' . $l2 : $l2 );
		}

		if ( '' !== $l1 ) {
			$ids[] = 'group:' . $l1;
		}

		return $ids;
	}

	/**
	 * @return array<string, string> item key => display name
	 */
	private static function microline_names( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		$xml = file_get_contents( $path );

		if ( ! is_string( $xml ) || ! preg_match_all( '/<item\b([^>]*)>/i', $xml, $matches ) ) {
			return $out;
		}

		foreach ( $matches[1] as $attrs ) {
			if ( ! preg_match( '/\bkey="([^"]*)"/i', (string) $attrs, $key_match ) ) {
				continue;
			}

			if ( ! preg_match( '/\btradeMark="([^"]*)"/i', (string) $attrs, $name_match ) ) {
				continue;
			}

			if ( ! preg_match( '/\btradeMarkKey="([^"]*)"/i', (string) $attrs, $code_match ) ) {
				continue;
			}

			$name = trim( (string) $name_match[1] );
			$code = trim( (string) $code_match[1] );
			$key  = trim( (string) $key_match[1] );

			if ( '' === $key || '' === $name || '' === $code || 0 === strcasecmp( $name, $code ) ) {
				continue;
			}

			$out[ $key ] = $name;
		}

		return $out;
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	private static function msan_categories( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		Indexer::each_map(
			$path,
			array( 'Table', 'Category', 'Table1', 'Product' ),
			static function ( array $row ) use ( &$out ): void {
				$sku = Indexer::cell( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );
				$cat = Indexer::cell( $row, array( 'CategoryId', 'CategoryID', 'ProductTypeId' ) );

				if ( '' === $sku || '' === $cat ) {
					return;
				}

				$out[ $sku ][] = $cat;
			}
		);

		return $out;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function msan_map_path( array $meta ): string {
		$plist = (string) ( $meta['products_file'] ?? '' );

		if ( '' !== $plist ) {
			$candidate = preg_replace( '/\.plist$/i', '.pmap', $plist );

			if ( is_string( $candidate ) && is_readable( $candidate ) ) {
				return $candidate;
			}
		}

		$cache = (string) ( $meta['cache_file'] ?? '' );

		if ( '' !== $cache ) {
			$candidate = preg_replace( '/\.[a-z0-9]+$/i', '.pmap', $cache );

			if ( is_string( $candidate ) && is_readable( $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}
}
