<?php
/**
 * Detection over the records: where they are, which fields they have (with examples, fill rate
 * and kind of value), and a suggested mapping onto the normalized fields by Croatian, Slovenian and
 * English names. The names and the kinds of value each field accepts are in Profile::targets();
 * names under six letters match a whole word (unitsInStock, nabavnaCena, VENDOR_NAME), longer ones
 * also inside a name. Records are added one by one (add()), so a feed of any size is read once and
 * a key that first appears on the last record is still found; per key only a bounded number of
 * values is kept. The object holds plain data, so a probe may carry it from one task to the next.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Node_Interface;
use ConnectByCode\Reader\Readers;

defined( 'ABSPATH' ) || exit;

class Detector {

	/** Same-named elements told apart by an attribute with at most this many values become separate fields. */
	private const MAX_VARIANTS = 10;

	/** @var array<string, array> Per structural path (collect()). */
	public array $stats = array();

	/** Records added. */
	public int $read = 0;

	/**
	 * Reads the records of a file and detects (WP-CLI).
	 *
	 * @param string $file   Local file.
	 * @param string $format xml, csv or json; detected when empty.
	 * @param string $record Path to the records; detected when empty.
	 * @param int    $sample Records to read; 0: all.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function detect( string $file, string $format = '', string $record = '', int $sample = 0 ): array {
		[ $format, $record ] = self::layout( $file, $format, $record );

		foreach ( Readers::make( $format )->records( $file, array( 'record' => $record ) ) as $node ) {
			$this->add( $node );

			if ( $sample > 0 && $this->read >= $sample ) {
				break;
			}
		}

		return $this->result( $format, $record );
	}

	/**
	 * The format and the path to the records: as given, or found in the file.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function layout( string $file, string $format = '', string $record = '' ): array {
		$format = '' !== $format ? $format : Readers::sniff( $file );

		return array( $format, '' !== $record ? $record : Readers::make( $format )->guess_record( $file ) );
	}

	public function add( Node_Interface $node ): void {
		$this->collect( $node->leaves(), $this->stats );
		++$this->read;
	}

	/** What was found in the records added so far. */
	public function result( string $format, string $record ): array {
		$fields = $this->fields( $this->stats, $this->read );

		return array(
			'format'     => $format,
			'record'     => $record,
			'records'    => $this->read,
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
				'names'   => array(),
			);

			$in_record[ $path ] = ( $in_record[ $path ] ?? 0 ) + 1;

			if ( '' !== $leaf['text'] && count( $s['texts'] ) < 400 ) {
				$s['texts'][] = $leaf['text'];
			}

			foreach ( $leaf['attrs'] as $name => $value ) {
				if ( count( $s['attrs'][ $name ] ?? array() ) < 400 ) {
					$s['attrs'][ $name ][] = array( $value, $leaf['text'] );
				}

				// Every value of the attribute up to one past MAX_VARIANTS, with a few texts each: a
				// variant first seen on the last record is still one.
				$seen   = &$s['names'][ $name ];
				$seen ??= array();

				if ( isset( $seen[ $value ] ) || count( $seen ) <= self::MAX_VARIANTS ) {
					$seen[ $value ] ??= array();

					if ( '' !== $leaf['text'] && count( $seen[ $value ] ) < 20 ) {
						$seen[ $value ][] = $leaf['text'];
					}
				}

				unset( $seen );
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
				$names = array_map( 'strval', array_keys( $s['names'][ $attr ] ?? array() ) );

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
						$fields[] = $this->field( "{$path}[@{$attr}={$name}]", $fill, $s['names'][ $attr ][ $name ] );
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

		// property/name beside property/value, repeated alike: a set of pairs (technical specifications).
		foreach ( $stats as $path => $s ) {
			if ( $s['max'] < 2 || ! preg_match( '#^(.+)/(name|naziv|key|label|title)$#i', (string) $path, $m ) ) {
				continue;
			}

			foreach ( array( 'value', 'vrijednost', 'val' ) as $value ) {
				$other = $stats[ $m[1] . '/' . $value ] ?? null;

				if ( null !== $other && $other['max'] === $s['max'] && $other['records'] === $s['records'] ) {
					$fields   = array_values( array_filter( $fields, static fn( $f ) => ! in_array( $f['path'], array( $path, $m[1] . '/' . $value ), true ) ) );
					$fields[] = $this->field( array( 'path' => $m[1], 'name' => $m[2], 'value' => $value ), $read ? (int) round( 100 * $s['records'] / $read ) : 0, array_map( static fn( $n, $v ) => $n . ': ' . $v, array_slice( $s['texts'], 0, 3 ), array_slice( $other['texts'], 0, 3 ) ), 'pairs' );
					break;
				}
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
	 * Best field for each normalized field; a gallery may take several. Each feed field is used once.
	 *
	 * @return array<string, mixed> Field specs, ready for a profile's "fields".
	 */
	private function suggest( array $fields ): array {
		$scores = array();

		foreach ( $fields as $i => $field ) {
			$name  = self::key( $field['path'] );
			$words = self::words( $field['path'] );

			foreach ( Profile::targets() as $target => $def ) {
				$names = $def['names'];

				if ( ! $names || ! in_array( $field['kind'], $def['kinds'], true ) ) {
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
			if ( isset( $used[ $i ] ) || ( isset( $suggestion[ $target ] ) && 'gallery' !== $target ) ) {
				continue;
			}

			$path = $fields[ $i ]['path'];

			// Small thumbnails next to a large image are left out.
			if ( 'gallery' === $target && isset( $suggestion['gallery'] ) && is_string( $path ) && preg_match( '/mala|small|thumb|_s$/i', $path ) ) {
				continue;
			}

			$used[ $i ] = true;

			if ( 'gallery' === $target ) {
				$suggestion['gallery'][] = $path;
			} else {
				$suggestion[ $target ] = $path;
			}
		}

		$order = array_flip( Profile::fields() );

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
