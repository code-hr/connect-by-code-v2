<?php
/**
 * Detection over a sample: where the records are, which fields they have (with examples, fill rate
 * and kind of value), and a suggested mapping onto the normalized fields by Croatian, Slovenian and
 * English names. The result is plain data for WP-CLI now and the wizard later.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Reader\Readers;

defined( 'ABSPATH' ) || exit;

class Detector {

	/** Same-named elements told apart by an attribute with at most this many values become separate fields. */
	private const MAX_VARIANTS = 10;

	/**
	 * Names per field, best first. Compared lowercased without separators. Names under six letters
	 * match a whole word (unitsInStock, nabavnaCena, VENDOR_NAME); longer ones also inside a name.
	 */
	private const NAMES = array(
		'sku'           => array( 'sku', 'izdelekid', 'productcode', 'wic', 'key', 'sifra', 'itemcode', 'productid', 'articleid', 'artikl', 'partno', 'code', 'id' ),
		'ean'           => array( 'ean', 'bar', 'barcode', 'gtin', 'ean13', 'upc', 'eancode', 'crtnikod' ),
		'name'          => array( 'name', 'naziv', 'izdelekime', 'ime', 'title', 'productname', 'nazivproizvoda', 'productdescription', 'description' ),
		'description'   => array( 'longdescription', 'opis', 'description', 'marketinginfo', 'dugiopis', 'fulldescription', 'body', 'details' ),
		'brand'         => array( 'brand', 'blagovnaznamka', 'znamka', 'vendor', 'vendorname', 'trademark', 'manufacturer', 'manufacturername', 'proizvodjac', 'proizvodac', 'marka' ),
		'category_path' => array( 'kategorija', 'category', 'categoryname', 'productcategory', 'producttype', 'maincategory', 'group', 'groupname', 'grupa', 'skupina', 'vrsta', 'type' ),
		'cost'          => array( 'nabavnacena', 'nabavnacijena', 'cost', 'myprice', 'dc', 'nabavna', 'purchaseprice', 'netprice', 'dealerprice', 'vpc', 'sp', 'price', 'cijena', 'cena', 'unitprice', 'baseprice' ),
		'msrp'          => array( 'ppc', 'msrp', 'mpc', 'retailprice', 'rrp', 'preporucenacijena', 'recommendedprice', 'listprice' ),
		'stock'         => array( 'zaloga', 'zaliha', 'stock', 'kolicina', 'quantity', 'qty', 'avail', 'quantityavailable', 'stanje', 'onhand' ),
		'in_stock'      => array( 'availability', 'availabilitystatus', 'dostupnost', 'raspolozivost', 'instock', 'available' ),
		'images'        => array( 'slikavelika', 'dodatnaslika', 'image', 'images', 'slika', 'picture', 'pictureurl', 'pictureurlhighresolution', 'gallery', 'photo', 'foto', 'img', 'thumbnail' ),
		'attributes'    => array( 'lastnost', 'dodatnelastnosti', 'attributes', 'attribute', 'attrlist', 'property', 'properties', 'specs', 'specifications', 'parametri', 'svojstva' ),
	);

	/** Kinds of value each field accepts. */
	private const KINDS = array(
		'sku'           => array( 'text', 'int', 'ean' ),
		'ean'           => array( 'ean' ),
		'name'          => array( 'text' ),
		'description'   => array( 'text', 'html' ),
		'brand'         => array( 'text' ),
		'category_path' => array( 'text' ),
		'cost'          => array( 'int', 'decimal' ),
		'msrp'          => array( 'int', 'decimal' ),
		'stock'         => array( 'int' ),
		'in_stock'      => array( 'text', 'bool' ),
		'images'        => array( 'image', 'url' ),
		'attributes'    => array( 'pairs' ),
	);

	/**
	 * @param string $file   Local file.
	 * @param string $format xml, csv or json; detected when empty.
	 * @param string $record Path to the records; detected when empty.
	 * @param int    $sample Records to read.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function detect( string $file, string $format = '', string $record = '', int $sample = 200 ): array {
		$format = '' !== $format ? $format : Readers::sniff( $file );
		$reader = Readers::make( $format );
		$record = '' !== $record ? $record : $reader->guess_record( $file );
		$stats  = array();
		$read   = 0;

		foreach ( $reader->records( $file, array( 'record' => $record ) ) as $node ) {
			$this->collect( $node->leaves(), $stats );

			if ( ++$read >= $sample ) {
				break;
			}
		}

		$fields = $this->fields( $stats, $read );

		return array(
			'format'     => $format,
			'record'     => $record,
			'records'    => $read,
			'fields'     => $fields,
			'suggestion' => $this->suggest( $fields ),
		);
	}

	/**
	 * Per structural path: records that have it, most occurrences in one record, attribute values.
	 */
	private function collect( array $leaves, array &$stats ): void {
		$in_record = array();

		foreach ( $leaves as $leaf ) {
			$path = $leaf['path'];
			$s    = &$stats[ $path ];
			$s  ??= array(
				'records' => 0,
				'max'     => 0,
				'texts'   => array(),
				'attrs'   => array(),
			);

			$in_record[ $path ] = ( $in_record[ $path ] ?? 0 ) + 1;

			if ( '' !== $leaf['text'] && count( $s['texts'] ) < 400 ) {
				$s['texts'][] = $leaf['text'];
			}

			foreach ( $leaf['attrs'] as $name => $value ) {
				if ( count( $s['attrs'][ $name ] ?? array() ) < 400 ) {
					$s['attrs'][ $name ][] = array( $value, $leaf['text'] );
				}
			}

			unset( $s );
		}

		foreach ( $in_record as $path => $n ) {
			++$stats[ $path ]['records'];
			$stats[ $path ]['max'] = max( $stats[ $path ]['max'], $n );
		}
	}

	/**
	 * Turns path statistics into fields: plain, attribute, variant (opis[@id=…]), list or pairs.
	 */
	private function fields( array $stats, int $read ): array {
		$fields = array();

		foreach ( $stats as $path => $s ) {
			$fill     = $read ? (int) round( 100 * $s['records'] / $read ) : 0;
			$repeated = $s['max'] > 1;
			$variant  = false;

			foreach ( $s['attrs'] as $attr => $pairs ) {
				$names = array_unique( array_column( $pairs, 0 ) );

				if ( $repeated && count( $names ) > self::MAX_VARIANTS ) {
					// lastnost[@naziv]: the attribute holds the name of a property.
					$others = array_diff( array_keys( $s['attrs'] ), array( $attr ) );
					$value  = $s['texts'] ? '.' : ( $others ? '@' . reset( $others ) : '.' );

					$fields[] = $this->field( array( 'path' => $path, 'name' => '@' . $attr, 'value' => $value ), $fill, array_map( static fn( $p ) => $p[0] . ': ' . $p[1], array_slice( $pairs, 0, 3 ) ), 'pairs' );
					$variant  = true;
					break;
				}

				if ( $repeated && count( $names ) > 1 ) {
					// opis[@id=longDescription]: a few fixed variants.
					foreach ( $names as $name ) {
						$texts = array_column( array_filter( $pairs, static fn( $p ) => $p[0] === $name ), 1 );

						$fields[] = $this->field( "{$path}[@{$attr}={$name}]", $fill, $texts );
					}

					$variant = true;
					break;
				}
			}

			if ( $variant ) {
				continue;
			}

			if ( $s['texts'] ) {
				$fields[] = $this->field( $path, $fill, $s['texts'], '', $repeated );
			}

			foreach ( $s['attrs'] as $attr => $pairs ) {
				$fields[] = $this->field( "{$path}/@{$attr}", $fill, array_column( $pairs, 0 ) );
			}
		}

		return $fields;
	}

	/**
	 * @param string|array $spec   Path, or a pairs spec.
	 * @param int          $fill   Share of records that have it, in percent.
	 * @param string[]     $values Values seen.
	 * @param string       $kind   Forced kind.
	 * @param bool         $list   More than one value per record.
	 */
	private function field( $spec, int $fill, array $values, string $kind = '', bool $list = false ): array {
		$values = array_values( array_filter( array_map( 'strval', $values ), static fn( $v ) => '' !== $v ) );

		return array(
			'path'     => $spec,
			'fill'     => $fill,
			'list'     => $list || str_contains( is_string( $spec ) ? $spec : '', '*' ),
			'kind'     => '' !== $kind ? $kind : self::kind( $values ),
			'examples' => array_map( static fn( $v ) => mb_strimwidth( preg_replace( '/\s+/u', ' ', $v ), 0, 60, '…' ), array_slice( array_values( array_unique( $values ) ), 0, 3 ) ),
		);
	}

	/**
	 * The kind most values have: ean, int, decimal, bool, image, url, html or text.
	 */
	private static function kind( array $values ): string {
		$tally = array();

		foreach ( array_slice( $values, 0, 200 ) as $v ) {
			if ( preg_match( '/^\d{8}$|^\d{12,14}$/', $v ) ) {
				$k = 'ean';
			} elseif ( preg_match( '/^-?\d+$/', $v ) ) {
				$k = 'int';
			} elseif ( preg_match( '/^-?[\d.,]*\d[.,]\d+$/', $v ) ) {
				$k = 'decimal';
			} elseif ( in_array( strtolower( $v ), array( 'true', 'false', 'da', 'ne', 'yes', 'no' ), true ) ) {
				$k = 'bool';
			} elseif ( preg_match( '#^(https?:)?//\S+\.(jpe?g|png|gif|webp)(\?\S*)?$#i', $v ) || preg_match( '#^[\w\-./]+\.(jpe?g|png|gif|webp)$#i', $v ) ) {
				$k = 'image';
			} elseif ( preg_match( '#^https?://\S+$#i', $v ) ) {
				$k = 'url';
			} elseif ( preg_match( '/<[a-z][^>]*>/i', $v ) ) {
				$k = 'html';
			} else {
				$k = 'text';
			}

			$tally[ $k ] = ( $tally[ $k ] ?? 0 ) + 1;
		}

		if ( ! $tally ) {
			return 'text';
		}

		arsort( $tally );

		return (string) array_key_first( $tally );
	}

	/**
	 * Best field for each normalized field; images may take several. Each feed field is used once.
	 *
	 * @return array<string, mixed> Field specs, ready for a profile's "fields".
	 */
	private function suggest( array $fields ): array {
		$scores = array();

		foreach ( $fields as $i => $field ) {
			$name  = self::key( $field['path'] );
			$words = self::words( $field['path'] );

			foreach ( self::NAMES as $target => $names ) {
				if ( ! in_array( $field['kind'], self::KINDS[ $target ], true ) ) {
					continue;
				}

				$best = 0;

				foreach ( $names as $rank => $candidate ) {
					if ( $name === $candidate || in_array( $candidate, self::parts( $field['path'] ), true ) ) {
						$best = max( $best, 200 - $rank );
					} elseif ( ( strlen( $candidate ) >= 6 && str_contains( $name, $candidate ) ) || in_array( $candidate, $words, true ) ) {
						$best = max( $best, 100 - $rank + strlen( $candidate ) );
					}
				}

				if ( $best > 0 ) {
					$scores[] = array( $best + $field['fill'] / 10, $target, $i );
				}
			}
		}

		usort( $scores, static fn( $a, $b ) => $b[0] <=> $a[0] );

		$suggestion = array();
		$used       = array();

		foreach ( $scores as [ $score, $target, $i ] ) {
			if ( isset( $used[ $i ] ) || ( isset( $suggestion[ $target ] ) && 'images' !== $target ) ) {
				continue;
			}

			$path = $fields[ $i ]['path'];

			// Small thumbnails next to a large image are left out.
			if ( 'images' === $target && isset( $suggestion['images'] ) && is_string( $path ) && preg_match( '/mala|small|thumb|_s$/i', $path ) ) {
				continue;
			}

			$used[ $i ] = true;

			if ( 'images' === $target ) {
				$suggestion['images'][] = $path;
			} else {
				$suggestion[ $target ] = $path;
			}
		}

		$order = array_flip( array_keys( self::NAMES ) );

		uksort( $suggestion, static fn( $a, $b ) => $order[ $a ] <=> $order[ $b ] );

		return $suggestion;
	}

	/**
	 * Words of the last step: unitsInStock gives units, in, stock; VENDOR_NAME gives vendor, name.
	 *
	 * @param string|array $path Path or pairs spec.
	 */
	private static function words( $path ): array {
		$path  = is_array( $path ) ? $path['path'] : $path;
		$steps = explode( '/', preg_replace( '/\[[^\]]*\]/', '', $path ) );
		$last  = remove_accents( (string) end( $steps ) );

		return array_map( 'strtolower', preg_split( '/(?<=[a-z0-9])(?=[A-Z])|[^A-Za-z0-9]+/', $last, -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/**
	 * Comparable name of a field: the last step, or the variant value (longDescription).
	 *
	 * @param string|array $path Path or pairs spec.
	 */
	private static function key( $path ): string {
		$path = is_array( $path ) ? $path['path'] : $path;

		if ( preg_match( '/\[@[^=]+=([^\]]+)\]$/', $path, $m ) ) {
			return self::squash( $m[1] );
		}

		$steps = explode( '/', $path );

		return self::squash( (string) end( $steps ) );
	}

	/**
	 * @param string|array $path Path or pairs spec.
	 * @return string[] Every step of the path, squashed.
	 */
	private static function parts( $path ): array {
		$path = is_array( $path ) ? $path['path'] : $path;

		// Attribute names inside a filter (the id of opis[@id=…]) say nothing about the field.
		$path = preg_replace( '/\[@[^=\]]+=/', '/', $path );

		return array_map( array( self::class, 'squash' ), preg_split( '~[/\]]~', $path ) );
	}

	private static function squash( string $name ): string {
		return strtolower( preg_replace( '/[^a-z0-9]/i', '', remove_accents( $name ) ) );
	}
}
