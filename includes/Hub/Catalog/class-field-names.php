<?php
/**
 * Recognizes an own supplier's fields by their names in Croatian, English and Slovenian (snake_case,
 * camelCase, any case, with or without diacritics) and suggests a WooCommerce target only where the name
 * and a sample value agree. Never a guess between two fields, never over a saved mapping: the caller asks
 * only while the connection has none. The fields keep their source names; only the target is suggested.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Suppliers\Custom_File;

defined( 'ABSPATH' ) || exit;

class Field_Names {

	/**
	 * Target => names, as words without diacritics. A name of the second list is generic (price, cijena):
	 * it is suggested only when no field has a specific name of the same target.
	 *
	 * @var array<string, array{0: list<string>, 1: list<string>}>
	 */
	private const NAMES = array(
		'sku'               => array( array( 'sku', 'sifra', 'sifra artikla', 'sifra proizvoda', 'sifra izdelka', 'product code', 'item code', 'article number', 'koda', 'koda izdelka' ), array() ),
		'name'              => array( array( 'name', 'naziv', 'title', 'product name', 'naziv artikla', 'naziv proizvoda', 'izdelek ime', 'ime izdelka', 'ime artikla' ), array( 'ime' ) ),
		'regular_price'     => array( array( 'nabavna cijena', 'nabavna cena', 'nabavna', 'purchase price', 'cost price', 'cost', 'vpc', 'veleprodajna cijena', 'veleprodajna cena', 'dealer price', 'wholesale price' ), array( 'price', 'cijena', 'cena' ) ),
		'stock_quantity'    => array( array( 'stock', 'zaliha', 'zaloga', 'quantity', 'qty', 'kolicina', 'kolicina na zalihi', 'stock quantity', 'available quantity', 'na zalihi', 'stanje zalihe' ), array() ),
		'global_unique_id'  => array( array( 'ean', 'gtin', 'barcode', 'bar code', 'bar', 'ean code', 'ean kod', 'barkod', 'crtni kod', 'crtna koda', 'upc' ), array() ),
		'brand'             => array( array( 'brand', 'brend', 'manufacturer', 'proizvodjac', 'proizvodac', 'proizvajalec', 'vendor', 'marka', 'znamka', 'blagovna znamka' ), array() ),
		'description'       => array( array( 'description', 'opis', 'long description', 'dugi opis', 'opis proizvoda', 'opis artikla', 'opis izdelka', 'dolgi opis' ), array() ),
		'short_description' => array( array( 'short description', 'kratki opis', 'kratek opis', 'summary' ), array() ),
		'image'             => array( array( 'image', 'slika', 'picture', 'photo', 'foto', 'main image', 'glavna slika', 'velika slika', 'slika velika', 'large image', 'image large', 'image url', 'picture url' ), array() ),
		'gallery'           => array( array( 'images', 'slike', 'gallery', 'galerija', 'dodatne slike', 'additional images', 'more images', 'other images', 'fotografije', 'pictures', 'photos', 'dodatne fotografije' ), array() ),
		'weight'            => array( array( 'weight', 'tezina', 'teza', 'masa', 'gross weight', 'bruto tezina', 'bruto teza' ), array() ),
		'length'            => array( array( 'length', 'duljina', 'dolzina' ), array() ),
		'width'             => array( array( 'width', 'sirina' ), array() ),
		'height'            => array( array( 'height', 'visina', 'visina proizvoda' ), array() ),
	);

	/** Words a field name may carry besides its name without changing what it is ("image_url", "naziv_hr"). */
	private const NEUTRAL = array( 'url', 'link', 'hr', 'en', 'si', 'sl', 'eur' );

	/** Words that make a name something else: a retail price, a small picture, a delivery time. */
	private const OTHER = array( 'mpc', 'ppc', 'msrp', 'retail', 'maloprodajna', 'priporocena', 'preporucena', 'mala', 'small', 'thumb', 'thumbnail', 'mini', 'icon', 'ikona', 'dobava', 'delivery', 'rok', 'id' );

	/** Targets one product takes from one field; a gallery takes several. */
	private const MANY = array( 'gallery' );

	/**
	 * A field name as words: the last path step, camelCase and snake_case split, lower case, no diacritics.
	 *
	 * @return list<string> Empty for an attribute (@id) or a name without letters.
	 */
	public static function words( string $name ): array {
		$step = (string) substr( (string) strrchr( '/' . $name, '/' ), 1 );

		if ( '' === $step || str_starts_with( $step, '@' ) || str_contains( $step, '[' ) ) {
			return array();
		}

		$step = (string) preg_replace( array( '/([\p{Ll}0-9])(\p{Lu})/u', '/(\p{L})([0-9])/u', '/([0-9])(\p{L})/u' ), '$1 $2', $step );
		$step = strtolower( remove_accents( $step ) );

		return array_values( array_filter( preg_split( '/[^a-z0-9]+/', $step ) ?: array(), 'strlen' ) );
	}

	/**
	 * The target a name means and how sure: 3 the name itself, 2 the name with neutral words, 1 a generic
	 * name; [ '', 0 ] for none.
	 *
	 * @param list<string> $words
	 * @return array{0: string, 1: int}
	 */
	public static function meaning( array $words ): array {
		if ( array() === $words || array() !== array_intersect( $words, self::OTHER ) || ctype_digit( (string) end( $words ) ) ) {
			return array( '', 0 );
		}

		$compact = implode( '', $words );
		$own     = array_values( array_diff( $words, self::NEUTRAL ) );
		$best    = array( '', 0 );

		foreach ( self::NAMES as $target => [ $specific, $generic ] ) {
			foreach ( array( 3 => $specific, 1 => $generic ) as $score => $names ) {
				foreach ( $names as $name ) {
					$parts = explode( ' ', $name );
					$hit   = implode( '', $parts ) === $compact ? $score : ( $parts === $own && $own !== $words ? min( $score, 2 ) : 0 );

					if ( $hit > $best[1] ) {
						$best = array( $target, $hit );
					}
				}
			}
		}

		return $best;
	}

	/**
	 * Whether a sample value fits a target: a number for prices and measures, a whole number for stock, a
	 * valid GTIN, picture addresses, text for names. No sample, no suggestion.
	 */
	public static function fits( string $target, string $sample ): bool {
		$sample = trim( $sample );

		if ( '' === $sample ) {
			return false;
		}

		switch ( $target ) {
			case 'regular_price':
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				return null !== Custom_File::money( $sample );
			case 'stock_quantity':
				return 1 === preg_match( '/^[-+]?\d+(?:[.,]0+)?$/', $sample );
			case 'global_unique_id':
				return ctype_digit( $sample ) && Gtin::valid( $sample );
			case 'image':
			case 'gallery':
				return array() !== Images::urls( $sample ) || 1 === preg_match( '#^[\w./%-]+\.(?:jpe?g|png|gif|webp)(?:\?\S*)?$#i', $sample );
			case 'name':
			case 'description':
			case 'short_description':
			case 'brand':
				return 1 === preg_match( '/\p{L}/u', $sample ) && ! preg_match( '#^https?://#i', $sample );
		}

		return true;
	}

	/**
	 * Suggested targets for a mapping table without a saved mapping. The keys the merchant chose in the
	 * keys step come first (šifra, naziv, cijena, brend; zaliha when its sample is a whole number); then a
	 * field whose name and sample agree, each single target once and only when one field is the clear best.
	 * A list of pictures is the main photo and the gallery unless another field is the main photo.
	 *
	 * @param list<array{key: string, label: string, link?: bool, sample?: string, target?: mixed}> $fields
	 * @param array<string, string>                                                                  $roles Role (sku, name, price, brand, stock) => key.
	 * @return list<array<string, mixed>> The fields with 'target' set.
	 */
	public static function suggest( array $fields, array $roles ): array {
		$chosen = array();
		$taken  = array();
		$role   = array(
			'sku'   => 'sku',
			'name'  => 'name',
			'price' => 'regular_price',
			'brand' => 'brand',
			'stock' => 'stock_quantity',
		);
		$sample = array_column( $fields, 'sample', 'key' );

		foreach ( $role as $name => $target ) {
			$key = (string) ( $roles[ $name ] ?? '' );

			if ( '' !== $key && isset( $sample[ $key ] ) && ! isset( $chosen[ $key ] ) && ( 'stock_quantity' !== $target || self::fits( $target, (string) $sample[ $key ] ) ) ) {
				$chosen[ $key ]   = $target;
				$taken[ $target ] = true;
			}
		}

		$best = array();

		foreach ( $fields as $field ) {
			$key = (string) $field['key'];

			if ( isset( $chosen[ $key ] ) || ! empty( $field['link'] ) || in_array( $key, $roles, true ) ) {
				continue;
			}

			[ $target, $score ] = self::meaning( self::words( (string) $field['label'] ) );

			if ( '' === $target || isset( $taken[ $target ] ) || ! self::fits( $target, (string) ( $field['sample'] ?? '' ) ) ) {
				continue;
			}

			$best[ $target ][ $score ][] = $key;
		}

		foreach ( $best as $target => $scores ) {
			krsort( $scores );
			$keys = reset( $scores );

			if ( in_array( $target, self::MANY, true ) ) {
				foreach ( $keys as $key ) {
					$chosen[ $key ] = $target;
				}
			} elseif ( 1 === count( $keys ) ) {
				$chosen[ $keys[0] ] = $target; // Two fields equally named the same thing: no guess.
			}
		}

		$main = in_array( 'image', $chosen, true );

		foreach ( $fields as $i => $field ) {
			$target = $chosen[ (string) $field['key'] ] ?? '';

			if ( 'gallery' === $target && ! $main ) {
				$target = array( 'image', 'gallery' );
				$main   = true; // One list gives the main photo; the others only add to the gallery.
			}

			$fields[ $i ]['target'] = $target;
		}

		return $fields;
	}

	/**
	 * The keys step: role => key of the clear best name among the file's keys ('' when none or a tie).
	 * A stock key needs a whole number in the first record.
	 *
	 * @param list<string>          $keys
	 * @param array<string, string> $first First record: key => value.
	 * @return array{sku: string, name: string, price: string, category: string, brand: string, stock: string}
	 */
	public static function roles( array $keys, array $first ): array {
		$roles = array(
			'sku'            => 'sku',
			'name'           => 'name',
			'regular_price'  => 'price',
			'brand'          => 'brand',
			'stock_quantity' => 'stock',
		);
		$out   = array_fill_keys( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ), '' );
		$best  = array();

		foreach ( $keys as $key ) {
			[ $target, $score ] = self::meaning( self::words( (string) $key ) );

			if ( isset( $roles[ $target ] ) && ( 'stock_quantity' !== $target || self::fits( $target, (string) ( $first[ $key ] ?? '' ) ) ) ) {
				$best[ $roles[ $target ] ][ $score ][] = (string) $key;
			}

			if ( in_array( implode( '', self::words( (string) $key ) ), array( 'category', 'categories', 'kategorija', 'kategorije', 'grupa', 'skupina', 'group', 'productcategory', 'producttype' ), true ) ) {
				$best['category'][3][] = (string) $key;
			}
		}

		foreach ( $best as $role => $scores ) {
			krsort( $scores );
			$found = array_values( array_unique( reset( $scores ) ) );

			if ( 1 === count( $found ) ) {
				$out[ $role ] = $found[0];
			}
		}

		return $out;
	}
}
