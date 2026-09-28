<?php
/**
 * Per-article margin exceptions, keyed by the supplier SKU.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Catalog;

use ConnectByCode\Sync\Images;

defined( 'ABSPATH' ) || exit;

class Articles {

	/**
	 * @param array<string, mixed> $posted
	 * @return array<string, array{label: string, margin: float, margin_set: bool, image: string}>
	 */
	public static function from_post( array $posted ): array {
		$out = array();

		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$sku   = sanitize_text_field( (string) ( $row['sku'] ?? '' ) );
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$raw   = isset( $row['margin'] ) && is_scalar( $row['margin'] ) ? trim( (string) $row['margin'] ) : '';

			if ( '' === $sku || '' === $raw || ! is_numeric( str_replace( ',', '.', $raw ) ) ) {
				continue;
			}

			$out[ $sku ] = array(
				'label'      => '' !== $label ? $label : $sku,
				'margin'     => (float) str_replace( ',', '.', $raw ),
				'margin_set' => true,
				'image'      => esc_url_raw( (string) ( $row['image'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * Image URL for each requested supplier SKU. Stops once every SKU is found.
	 *
	 * @param array<string, mixed> $meta
	 * @param array<int, string>   $skus
	 * @return array<string, string>
	 */
	public static function images_for( string $slug, array $meta, array $skus ): array {
		$wanted = array();

		foreach ( $skus as $sku ) {
			$sku = (string) $sku;

			if ( '' !== $sku ) {
				$wanted[ $sku ] = true;
			}
		}

		if ( array() === $wanted ) {
			return array();
		}

		$path  = self::catalog_path( $slug, $meta );
		$names = self::element_names( $slug );
		$base  = 'microline' === $slug ? self::microline_base( $path ) : '';
		$out   = array();

		if ( '' === $path || array() === $names ) {
			return array();
		}

		try {
			Indexer::each_map(
				$path,
				$names,
				static function ( array $row ) use ( $slug, $base, &$wanted, &$out ): void {
					$sku = self::sku_from_row( $slug, $row );

					if ( '' === $sku || ! isset( $wanted[ $sku ] ) ) {
						return;
					}

					$urls         = Images::from_row( $row, $slug, $base );
					$out[ $sku ]  = (string) ( $urls[0] ?? '' );
					unset( $wanted[ $sku ] );

					if ( array() === $wanted ) {
						throw new \RuntimeException( 'cbc_article_search_done' );
					}
				}
			);
		} catch ( \RuntimeException $e ) {
			if ( 'cbc_article_search_done' !== $e->getMessage() ) {
				throw $e;
			}
		}

		return $out;
	}

	/**
	 * Short list of catalog rows whose SKU or name contains the query.
	 *
	 * @param array<string, mixed> $meta
	 * @return array<int, array{sku: string, label: string, image: string}>
	 */
	public static function search( string $slug, array $meta, string $query, int $limit = 12 ): array {
		$query = trim( $query );
		$limit = max( 1, min( 20, $limit ) );

		if ( strlen( $query ) < 2 ) {
			return array();
		}

		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );
		$path   = self::catalog_path( $slug, $meta );
		$names  = self::element_names( $slug );
		$base   = 'microline' === $slug ? self::microline_base( $path ) : '';

		if ( '' === $path || array() === $names ) {
			return array();
		}

		$out = array();

		try {
			Indexer::each_map(
				$path,
				$names,
				static function ( array $row ) use ( $slug, $needle, $limit, $base, &$out ): void {
					if ( count( $out ) >= $limit ) {
						throw new \RuntimeException( 'cbc_article_search_done' );
					}

					$sku   = self::sku_from_row( $slug, $row );
					$label = self::name_from_row( $slug, $row );

					if ( '' === $sku ) {
						return;
					}

					$hay = function_exists( 'mb_strtolower' )
						? mb_strtolower( $sku . ' ' . $label, 'UTF-8' )
						: strtolower( $sku . ' ' . $label );

					if ( false === strpos( $hay, $needle ) ) {
						return;
					}

					$urls = Images::from_row( $row, $slug, $base );

					$out[] = array(
						'sku'   => $sku,
						'label' => '' !== $label ? $label : $sku,
						'image' => (string) ( $urls[0] ?? '' ),
					);
				}
			);
		} catch ( \RuntimeException $e ) {
			if ( 'cbc_article_search_done' !== $e->getMessage() ) {
				throw $e;
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private static function catalog_path( string $slug, array $meta ): string {
		if ( 'msan' === $slug ) {
			$path = (string) ( $meta['products_file'] ?? '' );

			return is_readable( $path ) ? $path : '';
		}

		$path = (string) ( $meta['cache_file'] ?? '' );

		return is_readable( $path ) ? $path : '';
	}

	private static function microline_base( string $path ): string {
		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return '';
		}

		$head = (string) fread( $handle, 16384 );
		fclose( $handle );

		if ( preg_match( '/baseURLForPictures="([^"]+)"/i', $head, $match ) || preg_match( '/<baseURLForPictures>([^<]+)</i', $head, $match ) ) {
			return Images::sanitize_url( html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		return '';
	}

	/**
	 * @return array<int, string>
	 */
	private static function element_names( string $slug ): array {
		if ( 'microline' === $slug ) {
			return array( 'item', 'ITEM' );
		}

		if ( 'asbis' === $slug ) {
			return array( 'PRICE' );
		}

		if ( 'also' === $slug ) {
			return array( 'viewCustomerDiscount' );
		}

		if ( 'msan' === $slug ) {
			return array( 'Table', 'Product', 'Table1' );
		}

		return array();
	}

	/**
	 * @param array<string, string> $row
	 */
	private static function sku_from_row( string $slug, array $row ): string {
		if ( 'also' === $slug ) {
			return Indexer::cell( $row, array( 'BrojArtikla', 'ProductID' ) );
		}

		if ( 'asbis' === $slug ) {
			return Indexer::cell( $row, array( 'WIC', 'ProductCode' ) );
		}

		if ( 'microline' === $slug ) {
			return Indexer::cell( $row, array( 'key', 'itemKey', 'itemkey' ) );
		}

		return Indexer::cell( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );
	}

	/**
	 * @param array<string, string> $row
	 */
	private static function name_from_row( string $slug, array $row ): string {
		if ( 'also' === $slug ) {
			return Indexer::cell( $row, array( 'Naziv', 'Name' ) );
		}

		if ( 'asbis' === $slug ) {
			return Indexer::asbis_title(
				Indexer::cell( $row, array( 'DESCRIPTION', 'ProductDescription', 'Name' ) )
			);
		}

		if ( 'microline' === $slug ) {
			return Indexer::cell( $row, array( 'name', 'Name' ) );
		}

		return Indexer::cell( $row, array( 'ProductName', 'Name', 'ItemName' ) );
	}
}
