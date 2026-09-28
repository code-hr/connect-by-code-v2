<?php
/**
 * Stream cached supplier files into a compact JSONL of selected products.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Catalog\Brands;
use ConnectByCode\Catalog\Indexer;
use ConnectByCode\License\License_Service;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Support\Catalog_Store;

defined( 'ABSPATH' ) || exit;

class Feed {

	/**
	 * @param array<string, mixed> $row Supplier repository row.
	 * @param callable(int): void|null $on_progress Rows written so far.
	 * @return string|\WP_Error JSONL path.
	 */
	public static function prepare( array $row, string $type, ?callable $on_progress = null ) {
		$type    = 'prices' === $type ? 'prices' : 'catalog';
		$slug    = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$id      = (int) ( $row['id'] ?? 0 );
		$meta    = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
		$map     = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();
		$selections = self::enabled_selections( is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array() );

		if ( 'msan' === $slug ) {
			$selections = self::expand_msan_selections(
				$selections,
				is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array()
			);
		}

		if ( array() === $selections ) {
			// No enabled categories: catalog is prune-only, prices is a no-op empty feed.
			$path = self::jsonl_path( $id, $type );

			if ( is_wp_error( $path ) ) {
				return $path;
			}

			$handle = fopen( $path, 'wb' );

			if ( ! $handle ) {
				return new \WP_Error( 'cbc_sync_jsonl', __( 'JSONL datoteka nije stvorena.', 'connect-by-code' ) );
			}

			fclose( $handle );

			$seen = self::seen_path( $id, $type );

			if ( ! is_wp_error( $seen ) ) {
				file_put_contents( $seen, '' );
			}

			return $path;
		}

		$path = self::jsonl_path( $id, $type );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$handle = fopen( $path, 'wb' );

		if ( ! $handle ) {
			return new \WP_Error( 'cbc_sync_jsonl', __( 'JSONL datoteka nije stvorena.', 'connect-by-code' ) );
		}

		$seen = self::seen_path( $id, $type );
		$seen_h = fopen( $seen, 'wb' );

		$ctx = array(
			'slug'       => $slug,
			'type'       => $type,
			'map'        => $map,
			'settings'   => $settings,
			'selections' => $selections,
			'default_m'  => (float) ( $settings['margin'] ?? 0 ),
			'brands'     => is_array( $settings['brand_margins'] ?? null ) ? $settings['brand_margins'] : array(),
			'articles'   => is_array( $settings['article_margins'] ?? null ) ? $settings['article_margins'] : array(),
			'joins'      => array(),
			'cats'       => array(),
			'base'       => '',
		);

		if ( 'also' === $slug && 'catalog' === $type ) {
			$ctx['joins'] = self::also_cnet_index( (string) ( $meta['cnet_file'] ?? '' ) );
		}

		if ( 'asbis' === $slug && 'catalog' === $type ) {
			$ctx['joins'] = self::asbis_content_index( (string) ( $meta['content_file'] ?? '' ) );
		}

		if ( 'microline' === $slug ) {
			$ctx['joins'] = self::microline_price_index( (string) ( $meta['price_file'] ?? '' ) );
			$ctx['cats']  = self::microline_cat_index( (string) ( $meta['cache_file'] ?? '' ) );
			$ctx['base']  = self::microline_base( (string) ( $meta['cache_file'] ?? '' ) );
		}

		if ( 'msan' === $slug ) {
			$ctx['joins']  = self::msan_category_index( self::msan_map_path( $meta ) );
			$ctx['offers'] = self::msan_offer_index( $meta );
		}

		$total = 0;

		Indexer::reset_feed_problem();

		self::each_product(
			$slug,
			$meta,
			$type,
			static function ( array $product ) use ( $handle, $seen_h, $ctx, $on_progress, &$total ): void {
				$line = self::map_row( $product, $ctx );

				if ( null === $line ) {
					return;
				}

				fwrite( $handle, wp_json_encode( $line ) . "\n" );

				if ( $seen_h ) {
					fwrite( $seen_h, (string) $line['sku'] . "\n" );
				}

				++$total;

				if ( is_callable( $on_progress ) && ( 1 === $total || 0 === $total % 25 ) ) {
					$on_progress( $total );
				}
			}
		);

		fclose( $handle );

		if ( $seen_h ) {
			fclose( $seen_h );
		}

		if ( is_callable( $on_progress ) && $total > 1 && 0 !== $total % 25 ) {
			$on_progress( $total );
		}

		$fatal = Indexer::fatal_feed_problem();

		if ( '' !== $fatal ) {
			return new \WP_Error( 'cbc_sync_feed', $fatal );
		}

		if ( $total > 0 && ! $seen_h ) {
			return new \WP_Error( 'cbc_sync_seen', __( 'Popis viđenih artikala nije stvoren. Postojeći proizvodi nisu dirani.', 'connect-by-code' ) );
		}

		if ( $total < 1 ) {
			return new \WP_Error( 'cbc_sync_empty', __( 'Nema proizvoda u odabranim kategorijama.', 'connect-by-code' ) );
		}

		return $path;
	}

	/**
	 * SKUs that this catalog import will actually write. Not the whole supplier file.
	 *
	 * @param array<string, mixed> $row
	 * @return array<int, string>
	 */
	public static function selected_skus( array $row ): array {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
		$map = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();
		$selections = self::enabled_selections( is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array() );

		if ( 'msan' === $slug ) {
			$selections = self::expand_msan_selections(
				$selections,
				is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array()
			);
		}

		if ( array() === $selections ) {
			return array();
		}

		$ctx = array(
			'slug'       => $slug,
			'type'       => 'catalog',
			'map'        => $map,
			'settings'   => $settings,
			'selections' => $selections,
			'default_m'  => (float) ( $settings['margin'] ?? 0 ),
			'brands'     => is_array( $settings['brand_margins'] ?? null ) ? $settings['brand_margins'] : array(),
			'articles'   => is_array( $settings['article_margins'] ?? null ) ? $settings['article_margins'] : array(),
			'joins'      => array(),
			'cats'       => array(),
			'base'       => '',
		);

		if ( 'also' === $slug ) {
			$ctx['joins'] = self::also_cnet_index( (string) ( $meta['cnet_file'] ?? '' ) );
		}

		if ( 'microline' === $slug ) {
			$ctx['joins'] = self::microline_price_index( (string) ( $meta['price_file'] ?? '' ) );
			$ctx['cats']  = self::microline_cat_index( (string) ( $meta['cache_file'] ?? '' ) );
			$ctx['base']  = self::microline_base( (string) ( $meta['cache_file'] ?? '' ) );
		}

		if ( 'msan' === $slug ) {
			$ctx['joins']  = self::msan_category_index( self::msan_map_path( $meta ) );
			$ctx['offers'] = self::msan_offer_index( $meta );
		}

		$skus = array();

		self::each_product(
			$slug,
			$meta,
			'catalog',
			static function ( array $product ) use ( $ctx, &$skus ): void {
				$line = self::map_row( $product, $ctx );

				if ( null === $line ) {
					return;
				}

				$sku = (string) ( $line['sku'] ?? '' );

				if ( '' !== $sku ) {
					$skus[ $sku ] = $sku;
				}
			}
		);

		return array_values( $skus );
	}

	public static function jsonl_path( int $id, string $type ) {
		$dir = Catalog_Store::dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$type = 'prices' === $type ? 'prices' : 'catalog';

		return $dir . '/sync-' . max( 0, $id ) . '-' . $type . '.jsonl';
	}

	public static function seen_path( int $id, string $type ): string {
		$path = self::jsonl_path( $id, $type );

		return is_string( $path ) ? $path . '.seen' : '';
	}

	/**
	 * Rows that will be created or updated. The full selection stays in the jsonl and seen files.
	 *
	 * @return string|\WP_Error
	 */
	public static function work_path( int $id, string $type ) {
		$path = self::jsonl_path( $id, $type );

		return is_string( $path ) ? $path . '.work' : $path;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function read_batch( string $path, int $offset, int $limit ): array {
		if ( ! is_readable( $path ) || $limit < 1 ) {
			return array();
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return array();
		}

		$skip = 0;
		$rows = array();

		while ( false !== ( $line = fgets( $handle ) ) ) {
			if ( $skip < $offset ) {
				++$skip;
				continue;
			}

			$decoded = json_decode( $line, true );

			if ( is_array( $decoded ) ) {
				$rows[] = $decoded;
			}

			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		fclose( $handle );

		return $rows;
	}

	public static function line_count( string $path ): int {
		if ( ! is_readable( $path ) ) {
			return 0;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return 0;
		}

		$count = 0;

		while ( false !== fgets( $handle ) ) {
			++$count;
		}

		fclose( $handle );

		return $count;
	}

	/**
	 * @return array<int, string>
	 */
	public static function seen_skus( int $id, string $type ): array {
		$path = self::seen_path( $id, $type );

		if ( ! is_readable( $path ) ) {
			return array();
		}

		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		return is_array( $lines ) ? array_map( 'strval', $lines ) : array();
	}

	/**
	 * @param array<string, mixed> $meta
	 * @param callable(array<string, string>): void $callback
	 */
	private static function each_product( string $slug, array $meta, string $type, callable $callback ): void {
		if ( 'also' === $slug ) {
			Indexer::each_map(
				(string) ( $meta['cache_file'] ?? '' ),
				array( 'viewCustomerDiscount' ),
				$callback
			);

			return;
		}

		if ( 'asbis' === $slug ) {
			Indexer::each_map(
				(string) ( $meta['cache_file'] ?? '' ),
				array( 'PRICE' ),
				$callback
			);

			return;
		}

		if ( 'microline' === $slug ) {
			// Price XML is not well-formed (e.g. 12" in attributes). Always walk the catalog file
			// and join prices from the regex index.
			$path = (string) ( $meta['cache_file'] ?? '' );

			Indexer::each_map( $path, array( 'item', 'ITEM' ), $callback );

			return;
		}

		if ( 'msan' === $slug ) {
			$path = (string) ( $meta['products_file'] ?? '' );

			Indexer::each_map(
				$path,
				array( 'Table', 'Product', 'Table1' ),
				static function ( array $row ) use ( $callback ): void {
					$sku = Indexer::cell( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );

					if ( '' !== $sku ) {
						$callback( $row );
					}
				}
			);
		}
	}

	/**
	 * @param array<string, string> $row
	 * @param array<string, mixed>  $ctx
	 * @return array<string, mixed>|null
	 */
	private static function map_row( array $row, array $ctx ): ?array {
		$slug = (string) $ctx['slug'];
		$join = array();

		if ( 'also' === $slug ) {
			$key = Indexer::cell( $row, array( 'BrojArtikla', 'ProductID' ) );
			$join = is_array( $ctx['joins'][ $key ] ?? null ) ? $ctx['joins'][ $key ] : array();
			$row  = array_merge( $row, $join );
		} elseif ( 'asbis' === $slug ) {
			$key = Indexer::cell( $row, array( 'WIC', 'ProductCode' ) );
			$join = is_array( $ctx['joins'][ $key ] ?? null ) ? $ctx['joins'][ $key ] : array();
			$row  = array_merge( $join, $row );

			if ( ! empty( $row['SMALL_IMAGE'] ) ) {
				$large = Indexer::asbis_larger_image( (string) $row['SMALL_IMAGE'] );

				if ( '' !== $large ) {
					$row['LARGE_IMAGE'] = $large;
				}
			}

			$row['NAME'] = Indexer::asbis_title(
				Indexer::cell( $row, array( 'DESCRIPTION', 'ProductDescription' ) )
			);
		} elseif ( 'microline' === $slug ) {
			$key  = Indexer::cell( $row, array( 'key', 'itemKey', 'itemkey' ) );
			$cat  = is_array( $ctx['cats'][ $key ] ?? null ) ? $ctx['cats'][ $key ] : array();
			$join = is_array( $ctx['joins'][ $key ] ?? null ) ? $ctx['joins'][ $key ] : array();
			unset( $row['itemTypeKey'], $row['group'], $row['itemType'], $row['type'], $row['itemSubType'], $row['subGroup'], $row['subType'] );
			$row  = array_merge( $row, $join, $cat );
		}

		$sku = self::source_sku( $row, $slug );

		if ( '' === $sku ) {
			return null;
		}

		if ( 'msan' === $slug ) {
			$offer = is_array( $ctx['offers'][ $sku ] ?? null ) ? $ctx['offers'][ $sku ] : array();
			$row   = array_merge( $row, $offer );
		}

		$picked = self::pick_selection( $row, $ctx );

		if ( null === $picked ) {
			return null;
		}

		$mapped = self::mapped_values( $row, $ctx['map'] );
		$images = Images::from_row( $row, $slug, (string) $ctx['base'] );
		$ean    = Offer_Matcher::normalize_ean( (string) ( $mapped['woo']['global_unique_id'] ?? '' ) );

		if ( '' === $ean ) {
			$ean = Offer_Matcher::normalize_ean(
				Indexer::cell( $row, array( 'EAN', 'Ean', 'ean', 'Barcode', 'barcode', 'GTIN' ) )
			);
		}

		$line = array(
			'sku'        => $sku,
			'ean'        => $ean,
			'term'       => (int) $picked['term_id'],
			'source_cat' => (string) ( $picked['source_cat'] ?? '' ),
			'margin'     => self::offer_margin( $row, $picked, $ctx ),
			'woo'        => $mapped['woo'],
			'attr'       => $mapped['attr'],
			'img'        => $images,
		);

		$spec_dest = 'catalog' === (string) ( $ctx['type'] ?? '' ) ? self::spec_destination( $ctx['map'] ) : '';

		if ( '' !== $spec_dest ) {
			$specs = Indexer::pairs_from_json( (string) ( $row['_specs'] ?? '' ) );

			if ( array() === $specs ) {
				$specs = Spec_Store::read( $slug, $sku );
			}

			if ( 'specifications' === $spec_dest && array() !== $specs ) {
				$line['specs'] = $specs;
			}

			if ( 'description' === $spec_dest ) {
				$table = self::spec_table_html( $specs );
				$text  = trim( (string) ( $line['woo']['description'] ?? '' ) );

				if ( '' !== $table ) {
					$line['woo']['description'] = '' === $text ? $table : $text . "\n" . $table;
				}
			}
		}

		return $line;
	}

	/**
	 * @param array<string, string> $row
	 */
	private static function source_sku( array $row, string $slug ): string {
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
	 * Brand margin wins over the category margin. An empty brand rule keeps the category.
	 *
	 * @param array<string, string> $row
	 * @param array<string, mixed>  $picked
	 * @param array<string, mixed>  $ctx
	 */
	private static function offer_margin( array $row, array $picked, array $ctx ): float {
		$category = Calculator::effective_margin( $picked, (float) $ctx['default_m'] );
		$label    = Brands::from_row( (string) $ctx['slug'], $row );
		$brand    = $category;

		if ( '' !== $label && License_Service::allows_brand_margin() ) {
			$rules = is_array( $ctx['brands'] ?? null ) ? $ctx['brands'] : array();
			$rule  = $rules[ Brands::key( $label ) ] ?? null;

			if ( is_array( $rule ) ) {
				$brand = Calculator::effective_margin( $rule, $category );
			}
		}

		if ( ! License_Service::allows_article_margin() ) {
			return $brand;
		}

		$sku      = self::source_sku( $row, (string) $ctx['slug'] );
		$articles = is_array( $ctx['articles'] ?? null ) ? $ctx['articles'] : array();
		$article  = $articles[ $sku ] ?? null;

		if ( ! is_array( $article ) ) {
			return $brand;
		}

		return Calculator::effective_margin( $article, $brand );
	}

	/**
	 * @param array<string, string> $row
	 * @param array<string, mixed>  $ctx
	 * @return array<string, mixed>|null
	 */
	private static function pick_selection( array $row, array $ctx ): ?array {
		$slug = (string) $ctx['slug'];
		$ids  = array();

		if ( 'also' === $slug ) {
			$l1 = trim( (string) ( $row['WEB_NadGrupa'] ?? $row['group'] ?? '' ) );
			$l2 = trim( (string) ( $row['WEB_Grupa'] ?? $row['subGroup'] ?? '' ) );
			$l3 = trim( (string) ( $row['WEB_Podgrupa'] ?? '' ) );

			if ( '' !== $l3 ) {
				$ids[] = 'sub:' . implode( '|', array_filter( array( $l1, $l2, $l3 ) ) );
			}

			if ( '' !== $l2 ) {
				$ids[] = 'type:' . ( ( '' !== $l1 && '' !== $l2 ) ? $l1 . '|' . $l2 : $l2 );
			}

			if ( '' !== $l1 ) {
				$ids[] = 'group:' . $l1;
			}
		} elseif ( 'asbis' === $slug ) {
			$code = trim( (string) ( $row['GROUP_ID'] ?? $row['group'] ?? '' ) );

			if ( '' !== $code ) {
				$ids[] = 'type:' . $code;
			}
		} elseif ( 'microline' === $slug ) {
			$sub  = Indexer::cell( $row, array( 'itemSubType', 'subGroup', 'subType' ) );
			$type = Indexer::cell( $row, array( 'itemTypeKey', 'group', 'itemType', 'type' ) );

			if ( '' !== $sub ) {
				$ids[] = 'sub:' . $sub;
			}

			if ( '' !== $type ) {
				$ids[] = 'type:' . $type;
			}
		} elseif ( 'msan' === $slug ) {
			$sku = self::source_sku( $row, 'msan' );
			$cats = is_array( $ctx['joins'][ $sku ] ?? null ) ? $ctx['joins'][ $sku ] : array();

			foreach ( $cats as $cat ) {
				$ids[] = 'type:' . $cat;
			}

			$code = Indexer::cell( $row, array( 'CategoryId', 'CategoryID', 'ProductTypeId' ) );

			if ( '' !== $code ) {
				$ids[] = 'type:' . $code;
			}
		}

		$selections = $ctx['selections'];

		foreach ( $ids as $id ) {
			if ( isset( $selections[ $id ] ) ) {
				$picked               = $selections[ $id ];
				$picked['source_cat'] = (string) $id;

				return $picked;
			}
		}

		return null;
	}

	/**
	 * @param array<string, string>               $row
	 * @param array<string, array<string, mixed>> $map
	 * @return array{woo: array<string, string>, attr: array<string, array{value: string, type: string}>}
	 */
	private static function mapped_values( array $row, array $map ): array {
		$woo  = array();
		$attr = array();

		foreach ( $map as $key => $spec ) {
			if ( ! is_array( $spec ) || empty( $spec['enabled'] ) ) {
				continue;
			}

			if ( 'Specifikacije' === (string) $key ) {
				continue;
			}

			$woo_key = sanitize_key( (string) ( $spec['woo'] ?? '' ) );

			if ( in_array( $woo_key, array( 'image', 'gallery' ), true ) ) {
				continue;
			}
			$value   = trim( (string) ( $row[ (string) $key ] ?? '' ) );

			if ( '' === $woo_key ) {
				continue;
			}

			$type = sanitize_key( (string) ( $spec['type'] ?? 'text' ) );

			if ( 'variation' === $type || ! self::is_core_field( $woo_key ) ) {
				$attr[ $woo_key ] = array(
					'value' => $value,
					'type'  => 'variation' === $type ? 'variation' : 'text',
				);
				continue;
			}

			$woo[ $woo_key ] = $value;
		}

		return array(
			'woo'  => $woo,
			'attr' => $attr,
		);
	}

	/**
	 * Where an enabled Specifikacije row is written. Empty when the row is off.
	 *
	 * @param array<string, mixed> $map
	 */
	public static function spec_destination( array $map ): string {
		$row = $map['Specifikacije'] ?? null;

		if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
			return '';
		}

		$woo = sanitize_key( (string) ( $row['woo'] ?? '' ) );

		return in_array( $woo, array( 'specifications', 'description' ), true ) ? $woo : '';
	}

	/**
	 * Two-column HTML table for the product description.
	 *
	 * @param array<int, array{name?: string, value?: string}> $pairs
	 */
	public static function spec_table_html( array $pairs ): string {
		$rows = '';

		foreach ( Indexer::clean_spec_pairs( $pairs ) as $pair ) {
			$rows .= '<tr><td>' . esc_html( $pair['name'] ) . '</td><td>' . esc_html( $pair['value'] ) . '</td></tr>';
		}

		if ( '' === $rows ) {
			return '';
		}

		return '<table class="cbc-specs"><tbody>' . $rows . '</tbody></table>';
	}

	private static function is_core_field( string $slug ): bool {
		static $core = null;

		if ( null === $core ) {
			$core = array();

			foreach ( Wizard_Controller::wc_product_fields() as $field ) {
				$core[ (string) $field['slug'] ] = true;
			}
		}

		return isset( $core[ $slug ] );
	}

	/**
	 * Enabled category ids currently imported, including MSAN descendants.
	 *
	 * @param array<string, mixed> $row Supplier repository row.
	 * @return array<string, true>
	 */
	public static function active_selection_ids( array $row ): array {
		$slug       = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$meta       = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$selections = self::enabled_selections( is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array() );

		if ( 'msan' === $slug ) {
			$selections = self::expand_msan_selections(
				$selections,
				is_array( $meta['categories'] ?? null ) ? $meta['categories'] : array()
			);
		}

		$out = array();

		foreach ( array_keys( $selections ) as $id ) {
			$out[ (string) $id ] = true;
		}

		return $out;
	}

	/**
	 * Parent category picks must include products tagged with descendant IDs.
	 *
	 * @param array<string, array<string, mixed>> $selections
	 * @param array<int, array<string, mixed>>    $categories
	 * @return array<string, array<string, mixed>>
	 */
	private static function expand_msan_selections( array $selections, array $categories ): array {
		$by_parent = array();

		foreach ( $categories as $item ) {
			$id     = (string) ( $item['id'] ?? '' );
			$parent = (string) ( $item['parent'] ?? '' );

			if ( '' === $id ) {
				continue;
			}

			$by_parent[ $parent ][] = $id;
		}

		$out = $selections;

		foreach ( $selections as $id => $sel ) {
			$stack = array( (string) $id );

			while ( array() !== $stack ) {
				$cur = (string) array_pop( $stack );

				foreach ( $by_parent[ $cur ] ?? array() as $child ) {
					if ( ! isset( $out[ $child ] ) ) {
						$out[ $child ] = $sel;
					}

					$stack[] = $child;
				}
			}
		}

		return $out;
	}

	/**
	 * @param array<string, array<string, mixed>> $selections
	 * @return array<string, array<string, mixed>>
	 */
	private static function enabled_selections( array $selections ): array {
		$out = array();

		foreach ( $selections as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$enabled = ! empty( $row['enabled'] ) || ! empty( $row['selected'] );

			if ( ! $enabled || (int) ( $row['term_id'] ?? 0 ) < 1 ) {
				continue;
			}

			$out[ (string) $id ] = $row;
		}

		return $out;
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function also_cnet_index( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		Indexer::tsv_each(
			$path,
			static function ( array $row ) use ( &$out ): void {
				$id = Indexer::cell( $row, array( 'ProductID', 'ProductId' ) );

				if ( '' === $id ) {
					return;
				}

				$out[ $id ] = Indexer::also_cnet_compact( $row );
			}
		);

		return $out;
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function asbis_content_index( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		Indexer::each_product_node(
			$path,
			static function ( array $row ) use ( &$out ): void {
				$code = Indexer::cell( $row, array( 'ProductCode', 'WIC' ) );

				if ( '' === $code ) {
					return;
				}

				$out[ $code ] = $row;
			}
		);

		return $out;
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function microline_price_index( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		$xml = file_get_contents( $path );

		// Price XML often breaks after an unescaped quote in attributes (e.g. 12").
		if ( is_string( $xml ) && preg_match_all( '/<item\b([^>]*)>/i', $xml, $matches ) ) {
			foreach ( $matches[1] as $attrs ) {
				if ( ! preg_match( '/\bkey="([^"]*)"/i', (string) $attrs, $key_match ) ) {
					continue;
				}

				$key  = trim( (string) $key_match[1] );
				$pick = array();

				foreach ( array( 'freeOnStock', 'quantityAvailable', 'qty', 'quantity', 'stock', 'price', 'Price', 'netPrice', 'sp', 'tradeMark', 'tradeMarkKey' ) as $field ) {
					if ( preg_match( '/\b' . preg_quote( $field, '/' ) . '="([^"]*)"/i', (string) $attrs, $val_match ) ) {
						$val = trim( (string) $val_match[1] );

						if ( '' !== $val ) {
							$pick[ $field ] = $val;
						}
					}
				}

				if ( '' !== $key && array() !== $pick ) {
					$out[ $key ] = $pick;
				}
			}
		}

		if ( array() !== $out ) {
			return $out;
		}

		Indexer::each_map(
			$path,
			array( 'item', 'ITEM' ),
			static function ( array $row ) use ( &$out ): void {
				$key = Indexer::cell( $row, array( 'key', 'itemKey', 'itemkey' ) );

				if ( '' === $key ) {
					return;
				}

				$pick = array();

				foreach ( array( 'freeOnStock', 'quantityAvailable', 'qty', 'quantity', 'stock', 'price', 'Price', 'netPrice', 'tradeMark', 'tradeMarkKey' ) as $field ) {
					if ( '' !== trim( (string) ( $row[ $field ] ?? '' ) ) ) {
						$pick[ $field ] = trim( (string) $row[ $field ] );
					}
				}

				if ( array() !== $pick ) {
					$out[ $key ] = $pick;
				}
			}
		);

		return $out;
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function microline_cat_index( string $path ): array {
		$out = array();

		if ( '' === $path || ! is_readable( $path ) ) {
			return $out;
		}

		Indexer::each_map(
			$path,
			array( 'item', 'ITEM' ),
			static function ( array $row ) use ( &$out ): void {
				$key = Indexer::cell( $row, array( 'key', 'itemKey', 'itemkey' ) );

				if ( '' === $key ) {
					return;
				}

				$pick = array();

				foreach ( array( 'itemTypeKey', 'group', 'itemType', 'type', 'itemSubType', 'subGroup', 'subType' ) as $field ) {
					if ( '' !== trim( (string) ( $row[ $field ] ?? '' ) ) ) {
						$pick[ $field ] = trim( (string) $row[ $field ] );
					}
				}

				if ( array() !== $pick ) {
					$out[ $key ] = $pick;
				}
			}
		);

		return $out;
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	private static function msan_category_index( string $path ): array {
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
	/**
	 * @return array<string, array<string, string>>
	 */
	private static function msan_offer_index( array $meta ): array {
		$out = array();

		foreach ( array( 'price', 'ean' ) as $ext ) {
			$path = self::msan_sidecar_path( $meta, $ext );

			if ( '' === $path ) {
				continue;
			}

			Indexer::each_map(
				$path,
				array( 'Table', 'Product', 'Table1' ),
				static function ( array $row ) use ( &$out ): void {
					$code = Indexer::cell( $row, array( 'ProductCode', 'ProductId', 'ItemCode' ) );

					if ( '' === $code ) {
						return;
					}

					$have = is_array( $out[ $code ] ?? null ) ? $out[ $code ] : array();
					$out[ $code ] = array_merge( $have, $row );
				}
			);
		}

		return $out;
	}

	private static function msan_sidecar_path( array $meta, string $ext ): string {
		$plist = (string) ( $meta['products_file'] ?? '' );

		if ( '' === $plist ) {
			return '';
		}

		$candidate = preg_replace( '/\.plist$/i', '.' . sanitize_key( $ext ), $plist );

		return ( is_string( $candidate ) && is_readable( $candidate ) ) ? $candidate : '';
	}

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

		if ( preg_match( '/<baseURLForPictures>([^<]+)</i', $head, $match ) ) {
			return Images::sanitize_url( html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		if ( preg_match( '/baseURLForPictures="([^"]+)"/i', $head, $match ) ) {
			return Images::sanitize_url( html_entity_decode( trim( $match[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		return '';
	}
}
