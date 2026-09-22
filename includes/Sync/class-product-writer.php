<?php
/**
 * Create or update a WooCommerce simple product from a JSONL row.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Plugin;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

class Product_Writer {

	/**
	 * @var array<int, string>
	 */
	private static array $sku_prefixes = array();

	/**
	 * @param array<string, mixed> $row    Supplier repository row.
	 * @param array<string, mixed> $item   JSONL item.
	 * @param string               $type   catalog|prices
	 * @return array{action: string, product_id: int}
	 */
	public static function write( array $row, array $item, string $type ): array {
		$type      = 'prices' === $type ? 'prices' : 'catalog';
		$settings  = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
		$supplier_id = (int) ( $row['id'] ?? 0 );
		$source_sku  = (string) ( $item['sku'] ?? '' );
		$woo         = is_array( $item['woo'] ?? null ) ? $item['woo'] : array();
		$images      = is_array( $item['img'] ?? null ) ? $item['img'] : array();
		$ean         = Offer_Matcher::normalize_ean( (string) ( $item['ean'] ?? '' ) );
		$images      = Images::localize(
			$images,
			sanitize_key( (string) ( $row['slug'] ?? '' ) ),
			$source_sku,
			$supplier_id
		);

		$stock = self::stock_from_item( $woo, $settings );
		$cost  = Calculator::parse_amount( $woo['regular_price'] ?? '' );
		$sell  = Calculator::selling_price(
			$cost,
			(float) ( $item['margin'] ?? $settings['margin'] ?? 0 ),
			(float) ( $settings['min_profit'] ?? 0 ),
			(float) ( $settings['vat_rate'] ?? 0 ),
			(string) ( $settings['rounding'] ?? Calculator::ROUND_NONE )
		);

		$creating   = false;
		$policy     = Plugin_Settings::import_policy();
		$oos_action = Wizard_Controller::sanitize_missing_action( (string) ( $policy['out_of_stock_action'] ?? 'leave' ) );
		$product    = self::find_product( $supplier_id, $source_sku, $ean, (string) ( $settings['sku_prefix'] ?? '' ) );
		$was_trash  = $product instanceof \WC_Product && 'trash' === $product->get_status();

		if ( $product ) {
			if ( ! $was_trash ) {
				$product = self::revive( $product );
			}
		} else {
			// Price sync only refreshes existing products — never creates new ones.
			// A prices feed contains no name or category data; creating here would
			// produce blank products with no title.
			if ( 'prices' === $type ) {
				return array( 'action' => 'skipped', 'product_id' => 0 );
			}

			if ( ! Wizard_Controller::import_flag( $policy, 'create_new', true ) ) {
				return array( 'action' => 'skipped', 'product_id' => 0 );
			}

			if ( Wizard_Controller::import_flag( $policy, 'skip_no_image', false ) && array() === $images ) {
				return array( 'action' => 'skipped', 'product_id' => 0 );
			}

			$has_stock = array_key_exists( 'stock', $woo ) && '' !== trim( (string) $woo['stock'] );
			$this_oos  = 'instock' !== $stock['status'];

			if ( Wizard_Controller::import_flag( $policy, 'skip_no_stock', false ) && $has_stock && $this_oos ) {
				return array( 'action' => 'skipped', 'product_id' => 0 );
			}

			if ( $this_oos && 'trash' === $oos_action ) {
				return array( 'action' => 'skipped', 'product_id' => 0 );
			}

			$product  = new \WC_Product_Simple();
			$creating = true;
		}

		$want_status     = Wizard_Controller::sanitize_product_status( (string) ( $policy['product_status'] ?? 'draft' ) );
		$existing_offers = $product->get_id() ? Offer_Matcher::offers( $product ) : array();
		$previous        = Offer_Matcher::offer_for( $existing_offers, $supplier_id );
		$source_cat      = (string) ( $item['source_cat'] ?? '' );

		if ( '' === $source_cat && is_array( $previous ) ) {
			$source_cat = (string) ( $previous['source_cat'] ?? '' );
		}

		$offers = Offer_Matcher::upsert(
			$existing_offers,
			array(
				'supplier_id'    => $supplier_id,
				'source_sku'     => $source_sku,
				'source_cat'     => $source_cat,
				'cost'           => $cost,
				'sell'           => $sell,
				'stock_qty'      => $stock['qty'],
				'stock_status'   => $stock['status'],
				'manage'         => ! empty( $stock['manage'] ),
				'product_status' => $want_status,
				'updated'        => current_time( 'mysql' ),
			)
		);

		if ( 'catalog' === $type ) {
			$product->update_meta_data(
				Offer_Matcher::catalog_meta_key( $supplier_id ),
				array(
					'woo'  => $woo,
					'attr' => is_array( $item['attr'] ?? null ) ? $item['attr'] : array(),
					'img'  => $images,
					'term' => (int) ( $item['term'] ?? 0 ),
					'ean'  => $ean,
				)
			);
		}

		$winner_id      = Offer_Matcher::winner_id( $offers );

		if ( $winner_id < 1 ) {
			$winner_id = $supplier_id;
		}

		$winner_offer   = Offer_Matcher::offer_for( $offers, $winner_id );
		$winner_oos     = is_array( $winner_offer ) && ! Offer_Matcher::offer_in_stock( $winner_offer );
		$prev_winner    = (int) $product->get_meta( Offer_Matcher::META_WINNER, true );
		$is_winner      = $winner_id === $supplier_id || 0 === $winner_id;
		$winner_changed = $prev_winner > 0 && $prev_winner !== $winner_id;
		$fp_price       = md5( wp_json_encode( array( $sell, $cost, $stock ) ) );
		$fp_cat         = md5( wp_json_encode( array( $item['woo'] ?? array(), $item['attr'] ?? array(), $images, (int) ( $item['term'] ?? 0 ) ) ) );
		$target_status  = self::status_for_winner( $winner_id, $offers, $want_status );

		if ( $winner_oos && 'draft' === $oos_action ) {
			$target_status = 'draft';
		}

		if ( $was_trash && $winner_oos && 'trash' === $oos_action ) {
			self::apply_winner_sku( $product, $winner_id, $offers );
			self::store_offers( $product, $offers, $winner_id, $supplier_id, $source_sku, $ean, $cost );
			$product->save();

			return array( 'action' => 'skipped', 'product_id' => (int) $product->get_id() );
		}

		if ( $was_trash ) {
			$product = self::revive( $product );
		}

		$needs_restore  = $product->get_status() !== $target_status;
		$price_same = $fp_price === (string) $product->get_meta( Offer_Matcher::META_FP_PRICE, true );
		$cat_same   = $fp_cat === (string) $product->get_meta( Offer_Matcher::META_FP_CATALOG, true );
		$skip_apply = ! $creating && ! $winner_changed && ! $needs_restore && (
			( $is_winner && $price_same && ( 'prices' === $type || $cat_same ) )
			|| ! $is_winner
		);

		if ( $skip_apply && ! ( $winner_oos && 'trash' === $oos_action ) ) {
			self::apply_winner_sku( $product, $winner_id, $offers );
			self::store_offers( $product, $offers, $winner_id, $supplier_id, $source_sku, $ean, $cost );
			$product->save();

			return array( 'action' => 'skipped', 'product_id' => (int) $product->get_id() );
		}

		self::apply_winner_content( $product, $winner_id, $offers, $type, $item, $images, $woo, $stock, $sell, $settings, $supplier_id );
		self::apply_winner_sku( $product, $winner_id, $offers );
		self::apply_status( $product, $target_status );
		self::store_offers( $product, $offers, $winner_id, $supplier_id, $source_sku, $ean, $cost );
		$product->update_meta_data( Offer_Matcher::META_FP_PRICE, $fp_price );

		if ( 'catalog' === $type ) {
			$product->update_meta_data( Offer_Matcher::META_FP_CATALOG, $fp_cat );
		}

		$action = $creating ? 'created' : 'updated';
		$product->update_meta_data( Offer_Matcher::META_ACTION, $action );

		if ( ! $creating ) {
			$product->set_date_created( time() );
		}

		$product->save();

		if ( ! $creating && $winner_oos && 'trash' === $oos_action ) {
			$product->delete();
		}

		return array(
			'action'     => $action,
			'product_id' => (int) $product->get_id(),
		);
	}

	/**
	 * Unseen SKUs use missing_action. Offers whose source category was unchecked use removed_category_action instead.
	 *
	 * @param array<int, string> $seen
	 * @return array{drafted: int, trashed: int, deleted: int, offers_removed: int}
	 */
	public static function prune( array $row, array $seen, string $action ): array {
		$supplier_id = (int) ( $row['id'] ?? 0 );
		$missing     = Wizard_Controller::sanitize_missing_action( $action );
		$settings    = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();
		$removed     = Plugin_Settings::removed_category_action( $settings );
		$stats       = array(
			'drafted'        => 0,
			'trashed'        => 0,
			'deleted'        => 0,
			'offers_removed' => 0,
		);

		if ( $supplier_id < 1 || ( 'leave' === $missing && 'leave' === $removed ) ) {
			return $stats;
		}

		$lookup = array_fill_keys( $seen, true );
		$active = Feed::active_selection_ids( $row );
		// #region agent log
		file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-product-writer.php:prune', 'message' => 'prune start', 'hypothesisId' => 'H-CAT', 'data' => [ 'supplier_id' => $supplier_id, 'seen' => count( $seen ), 'active' => array_keys( $active ), 'missing' => $missing, 'removed' => $removed ] ] ) . "\n", FILE_APPEND | LOCK_EX );
		// #endregion

		$_dbg_prune = array(
			'empty_cat' => 0,
			'dropped'   => 0,
			'scanned'   => 0,
		);

		self::each_offer_product(
			$supplier_id,
			static function ( \WC_Product $product ) use ( $supplier_id, $missing, $removed, $lookup, $active, &$stats, &$_dbg_prune ): void {
				$offers = Offer_Matcher::offers( $product );
				$offer  = Offer_Matcher::offer_for( $offers, $supplier_id );
				$source = (string) ( $offer['source_sku'] ?? $product->get_meta( Offer_Matcher::offer_meta_key( $supplier_id ), true ) );
				$cat    = (string) ( $offer['source_cat'] ?? '' );
				$dropped = '' !== $cat && ! isset( $active[ $cat ] );
				++$_dbg_prune['scanned'];
				if ( '' === $cat ) {
					++$_dbg_prune['empty_cat'];
				}
				if ( $dropped ) {
					++$_dbg_prune['dropped'];
				}

				if ( $dropped ) {
					if ( 'leave' === $removed ) {
						return;
					}

					$use = $removed;
				} elseif ( isset( $lookup[ $source ] ) || 'leave' === $missing ) {
					return;
				} else {
					$use = $missing;
				}

				$offers = Offer_Matcher::remove( $offers, $supplier_id );
				++$stats['offers_removed'];

				$product->delete_meta_data( Offer_Matcher::offer_meta_key( $supplier_id ) );
				$product->delete_meta_data( Offer_Matcher::catalog_meta_key( $supplier_id ) );

				if ( array() === $offers ) {
					if ( 'draft' === $use ) {
						$product->set_status( 'draft' );
						++$stats['drafted'];
					} elseif ( 'trash' === $use ) {
						$product->delete();
						++$stats['trashed'];

						return;
					} elseif ( 'delete' === $use ) {
						$product->delete( true );
						++$stats['deleted'];

						return;
					}
				} else {
					$winner = Offer_Matcher::winner_id( $offers );
					$next   = Offer_Matcher::offer_for( $offers, $winner );

					if ( $next ) {
						self::apply_offer_price( $product, $next );
						self::apply_catalog_snapshot( $product, self::catalog_snapshot( $product, $winner ) );
						self::apply_winner_sku( $product, $winner, $offers );
						self::apply_status( $product, self::status_for_winner( $winner, $offers, 'publish' ) );
						$product->update_meta_data( Offer_Matcher::META_WINNER, $winner );
						$product->update_meta_data( Offer_Matcher::META_SUPPLIER, $winner );
						$product->update_meta_data( Offer_Matcher::META_SOURCE_SKU, (string) $next['source_sku'] );
						$product->update_meta_data( Offer_Matcher::META_COST, (float) $next['cost'] );
					}

					$product->update_meta_data( Offer_Matcher::META_OFFERS, $offers );
				}

				$product->set_date_created( time() );
				$product->save();
			}
		);

		// #region agent log
		file_put_contents( '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/.cursor/debug-b686dd.log', json_encode( [ 'sessionId' => 'b686dd', 'timestamp' => time() * 1000, 'location' => 'class-product-writer.php:prune', 'message' => 'prune done', 'hypothesisId' => 'H-CAT', 'data' => $stats + [ 'supplier_id' => $supplier_id ] + $_dbg_prune ] ) . "\n", FILE_APPEND | LOCK_EX );
		// #endregion

		return $stats;
	}

	/**
	 * SKUs that vanished from the price feed stay as offers at qty 0, then the winner is recomputed.
	 *
	 * @param array<int, string> $seen
	 * @return array{drafted: int, trashed: int}
	 */
	public static function mark_absent_from_prices( array $row, array $seen ): array {
		$supplier_id = (int) ( $row['id'] ?? 0 );
		$stats       = array(
			'drafted' => 0,
			'trashed' => 0,
		);

		if ( $supplier_id < 1 ) {
			return $stats;
		}

		$lookup     = array_fill_keys( $seen, true );
		$active     = Feed::active_selection_ids( $row );
		$policy     = Plugin_Settings::import_policy();
		$oos_action = Wizard_Controller::sanitize_missing_action( (string) ( $policy['out_of_stock_action'] ?? 'leave' ) );
		$fallback   = Wizard_Controller::sanitize_product_status( (string) ( $policy['product_status'] ?? 'draft' ) );

		self::each_offer_product(
			$supplier_id,
			static function ( \WC_Product $product ) use ( $supplier_id, $lookup, $active, $oos_action, $fallback, &$stats ): void {
				$source = (string) $product->get_meta( Offer_Matcher::offer_meta_key( $supplier_id ), true );

				if ( '' === $source || isset( $lookup[ $source ] ) ) {
					return;
				}

				$offers = Offer_Matcher::offers( $product );
				$offer  = Offer_Matcher::offer_for( $offers, $supplier_id );

				if ( ! $offer ) {
					return;
				}

				$cat = (string) ( $offer['source_cat'] ?? '' );

				if ( '' !== $cat && ! isset( $active[ $cat ] ) ) {
					return;
				}

				if ( ! Offer_Matcher::offer_in_stock( $offer ) && 0 === (int) ( $offer['stock_qty'] ?? 0 ) && 'outofstock' === (string) ( $offer['stock_status'] ?? '' ) ) {
					return;
				}

				$offer['stock_qty']    = 0;
				$offer['stock_status'] = 'outofstock';
				$offer['updated']      = current_time( 'mysql' );
				$offers                = Offer_Matcher::upsert( $offers, $offer );
				$winner_id             = Offer_Matcher::winner_id( $offers );

				if ( $winner_id < 1 ) {
					$winner_id = $supplier_id;
				}

				$winner_offer = Offer_Matcher::offer_for( $offers, $winner_id );
				$winner_oos   = is_array( $winner_offer ) && ! Offer_Matcher::offer_in_stock( $winner_offer );
				$ean          = Offer_Matcher::normalize_ean( (string) $product->get_meta( Offer_Matcher::META_EAN, true ) );
				$cost         = (float) ( $offer['cost'] ?? 0 );

				if ( $winner_offer ) {
					self::apply_offer_price( $product, $winner_offer );
					self::apply_catalog_snapshot( $product, self::catalog_snapshot( $product, $winner_id ) );
					self::apply_winner_sku( $product, $winner_id, $offers );
				}

				$target_status = self::status_for_winner( $winner_id, $offers, $fallback );

				if ( $winner_oos && 'draft' === $oos_action ) {
					$target_status = 'draft';

					if ( $product->get_status() !== 'draft' ) {
						++$stats['drafted'];
					}
				}

				self::apply_status( $product, $target_status );
				self::store_offers( $product, $offers, $winner_id, $supplier_id, $source, $ean, $cost );
				$product->set_date_created( time() );
				$product->save();

				if ( $winner_oos && 'trash' === $oos_action ) {
					$product->delete();
					++$stats['trashed'];
				}
			}
		);

		return $stats;
	}

	/**
	 * Walk supplier offer products in ID order so deletes and meta changes cannot skip rows.
	 *
	 * @param callable(\WC_Product): void $callback
	 */
	private static function each_offer_product( int $supplier_id, callable $callback ): void {
		$last_id = 0;
		$where   = static function ( $sql ) use ( &$last_id ) {
			global $wpdb;

			if ( $last_id > 0 ) {
				$sql .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $last_id );
			}

			return $sql;
		};

		add_filter( 'posts_where', $where );

		try {
			do {
				$ids = get_posts(
					array(
						'post_type'              => 'product',
						'post_status'            => 'any',
						'fields'                 => 'ids',
						'posts_per_page'         => 100,
						'paged'                  => 1,
						'orderby'                => 'ID',
						'order'                  => 'ASC',
						'no_found_rows'          => true,
						'suppress_filters'       => false,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'meta_key'               => Offer_Matcher::offer_meta_key( $supplier_id ),
						'meta_compare'           => 'EXISTS',
					)
				);

				if ( ! is_array( $ids ) || array() === $ids ) {
					break;
				}

				foreach ( $ids as $id ) {
					$id      = (int) $id;
					$last_id = max( $last_id, $id );
					$product = wc_get_product( $id );

					if ( $product instanceof \WC_Product ) {
						$callback( $product );
					}
				}
			} while ( 100 === count( $ids ) );
		} finally {
			remove_filter( 'posts_where', $where );
		}
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( int $supplier_id, int $limit = 8, int $page = 1 ): array {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'paged'          => max( 1, $page ),
				'no_found_rows'  => true,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'meta_key'       => Offer_Matcher::offer_meta_key( $supplier_id ),
				'meta_compare'   => 'EXISTS',
			)
		);

		$out = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );

			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$out[] = array(
				'title'    => $product->get_name(),
				'sku'      => $product->get_sku(),
				'image'    => Images::featured_url( $product ),
				'action'   => (string) $product->get_meta( Offer_Matcher::META_ACTION, true ),
				'cost'     => (float) $product->get_meta( Offer_Matcher::META_COST, true ),
				'price'    => (float) $product->get_regular_price(),
				'status'   => 'ok',
				'edit_url' => get_edit_post_link( (int) $id, 'raw' ),
			);
		}

		return $out;
	}

	public static function count_for_supplier( int $supplier_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				Offer_Matcher::offer_meta_key( $supplier_id )
			)
		);
	}

	private static function find_product( int $supplier_id, string $source_sku, string $ean, string $prefix ): ?\WC_Product {
		$id = 0;

		if ( '' !== $ean ) {
			$id = Offer_Matcher::find_id_by_ean( $ean );
		}

		if ( $id < 1 ) {
			$id = Offer_Matcher::find_id_by_source( $supplier_id, $source_sku );
		}

		if ( $id < 1 && '' !== $prefix . $source_sku ) {
			$id = (int) wc_get_product_id_by_sku( $prefix . $source_sku );
		}

		if ( $id < 1 ) {
			return null;
		}

		$product = wc_get_product( $id );

		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * @param array<string, mixed> $woo
	 * @param array<string, mixed> $settings
	 * @return array{qty: int, status: string, manage: bool}
	 */
	private static function stock_from_item( array $woo, array $settings ): array {
		$raw    = trim( (string) ( $woo['stock'] ?? '' ) );
		$mode   = Wizard_Controller::stock_mode( $settings );
		$values = Wizard_Controller::stock_values( $settings );
		$allowed = Wizard_Controller::stock_statuses();
		$fallback = sanitize_key( (string) ( $settings['stock_fallback'] ?? 'outofstock' ) );
		$fallback = isset( $allowed[ $fallback ] ) ? $fallback : 'outofstock';

		if ( 'values' === $mode ) {
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
			$status = $values[ $key ] ?? $fallback;

			return array(
				'qty'    => 'instock' === $status ? 1 : 0,
				'status' => $status,
				'manage' => false,
			);
		}

		$qty = 0;

		if ( '' !== $raw && preg_match( '/^-?\d+(?:[.,]\d+)?$/', $raw ) ) {
			$qty = (int) round( (float) str_replace( ',', '.', $raw ) );
		}

		$status = $qty > 0 ? 'instock' : 'outofstock';

		if ( 'status' === $mode ) {
			return array(
				'qty'    => $qty > 0 ? 1 : 0,
				'status' => $status,
				'manage' => false,
			);
		}

		return array(
			'qty'    => max( 0, $qty ),
			'status' => $status,
			'manage' => true,
		);
	}

	/**
	 * @param array<string, mixed>             $woo
	 * @param array{qty: int, status: string, manage: bool} $stock
	 * @param array<string, mixed>             $settings
	 */
	private static function apply_price_stock( \WC_Product $product, float $sell, array $woo, array $stock, array $settings ): void {
		if ( $sell > 0 ) {
			$product->set_regular_price( (string) $sell );
		}

		$sale = Calculator::parse_amount( $woo['sale_price'] ?? '' );

		if ( $sale > 0 ) {
			$product->set_sale_price( (string) $sale );
		}

		$product->set_manage_stock( ! empty( $stock['manage'] ) );

		if ( ! empty( $stock['manage'] ) ) {
			$product->set_stock_quantity( (int) $stock['qty'] );
		}

		$product->set_stock_status( (string) $stock['status'] );
	}

	/**
	 * @param array<string, mixed> $offer
	 */
	private static function apply_offer_price( \WC_Product $product, array $offer ): void {
		$sell = (float) ( $offer['sell'] ?? 0 );

		if ( $sell > 0 ) {
			$product->set_regular_price( (string) $sell );
		}

		$qty    = (int) ( $offer['stock_qty'] ?? 0 );
		$status = (string) ( $offer['stock_status'] ?? 'outofstock' );
		$manage = array_key_exists( 'manage', $offer ) ? ! empty( $offer['manage'] ) : $qty > 0;

		$product->set_manage_stock( $manage );

		if ( $manage ) {
			$product->set_stock_quantity( $qty );
		}

		$product->set_stock_status( $status );
	}

	/**
	 * @param array<string, mixed> $item
	 * @param array<int, string>   $images
	 */
	private static function apply_catalog( \WC_Product $product, array $item, array $images ): void {
		$woo = is_array( $item['woo'] ?? null ) ? $item['woo'] : array();

		$name = trim( (string) ( $woo['name'] ?? '' ) );

		if ( '' !== $name ) {
			$product->set_name( $name );
		}

		$product->set_description( (string) ( $woo['description'] ?? '' ) );
		$product->set_short_description( (string) ( $woo['short_description'] ?? '' ) );

		$term = (int) ( $item['term'] ?? 0 );

		if ( $term > 0 ) {
			$product->set_category_ids( array( $term ) );
		}

		if ( '' !== trim( (string) ( $woo['weight'] ?? '' ) ) ) {
			$product->set_weight( (string) Calculator::parse_amount( $woo['weight'] ) );
		}

		if ( '' !== trim( (string) ( $woo['length'] ?? '' ) ) ) {
			$product->set_length( (string) Calculator::parse_amount( $woo['length'] ) );
		}

		if ( '' !== trim( (string) ( $woo['width'] ?? '' ) ) ) {
			$product->set_width( (string) Calculator::parse_amount( $woo['width'] ) );
		}

		if ( '' !== trim( (string) ( $woo['height'] ?? '' ) ) ) {
			$product->set_height( (string) Calculator::parse_amount( $woo['height'] ) );
		}

		$ean = Offer_Matcher::normalize_ean( (string) ( $item['ean'] ?? $woo['global_unique_id'] ?? '' ) );

		if ( '' !== $ean && method_exists( $product, 'set_global_unique_id' ) ) {
			$product->set_global_unique_id( $ean );
		}

		$tags = trim( (string) ( $woo['tags'] ?? '' ) );

		if ( '' !== $tags ) {
			$names = array_filter( array_map( 'trim', explode( ',', $tags ) ) );

			if ( array() !== $names ) {
				$ids = array();

				foreach ( $names as $name ) {
					$term = get_term_by( 'name', $name, 'product_tag' );

					if ( ! $term ) {
						$created = wp_insert_term( $name, 'product_tag' );
						$ids[]   = is_array( $created ) ? (int) $created['term_id'] : 0;
					} else {
						$ids[] = (int) $term->term_id;
					}
				}

				$product->set_tag_ids( array_values( array_filter( $ids ) ) );
			}
		}

		self::apply_attributes( $product, is_array( $item['attr'] ?? null ) ? $item['attr'] : array(), (string) ( $woo['brand'] ?? '' ) );

		if ( array() === $images ) {
			$product->delete_meta_data( Images::META_IMAGE );
			$product->delete_meta_data( Images::META_GALLERY );
		} else {
			$product->update_meta_data( Images::META_IMAGE, $images[0] );
			$product->update_meta_data( Images::META_GALLERY, array_values( array_slice( $images, 1 ) ) );
		}
	}

	/**
	 * @param array<string, array{value?: string, type?: string}> $attrs
	 */
	private static function apply_attributes( \WC_Product $product, array $attrs, string $brand ): void {
		if ( '' !== $brand && ! isset( $attrs['brand'] ) ) {
			$attrs['brand'] = array(
				'value' => $brand,
				'type'  => 'text',
			);
		}

		if ( array() === $attrs ) {
			return;
		}

		$built = array();

		foreach ( $attrs as $slug => $spec ) {
			$value = trim( (string) ( $spec['value'] ?? '' ) );

			if ( '' === $value ) {
				continue;
			}

			$taxonomy = str_starts_with( $slug, 'pa_' ) ? $slug : ( taxonomy_exists( 'pa_' . $slug ) ? 'pa_' . $slug : '' );
			$attr     = new \WC_Product_Attribute();

			if ( '' !== $taxonomy ) {
				$term_ids = array();

				foreach ( array_map( 'trim', explode( ',', $value ) ) as $name ) {
					if ( '' === $name ) {
						continue;
					}

					$term = get_term_by( 'name', $name, $taxonomy );

					if ( ! $term ) {
						$created = wp_insert_term( $name, $taxonomy );
						$term_ids[] = is_array( $created ) ? (int) $created['term_id'] : 0;
					} else {
						$term_ids[] = (int) $term->term_id;
					}
				}

				$attr->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
				$attr->set_name( $taxonomy );
				$attr->set_options( array_values( array_filter( $term_ids ) ) );
			} else {
				$attr->set_name( $slug );
				$attr->set_options( array( $value ) );
			}

			$attr->set_visible( true );
			$attr->set_variation( false );
			$built[ $attr->get_name() ] = $attr;
		}

		$product->set_attributes( $built );
	}

	private static function apply_winner_content( \WC_Product $product, int $winner_id, array $offers, string $type, array $item, array $images, array $woo, array $stock, float $sell, array $settings, int $supplier_id ): void {
		if ( $winner_id < 1 ) {
			return;
		}

		if ( $winner_id === $supplier_id ) {
			self::apply_price_stock( $product, $sell, $woo, $stock, $settings );

			if ( 'catalog' === $type ) {
				self::apply_catalog( $product, $item, $images );
			} else {
				self::apply_catalog_snapshot( $product, self::catalog_snapshot( $product, $winner_id ) );
			}

			return;
		}

		$offer = Offer_Matcher::offer_for( $offers, $winner_id );

		if ( $offer ) {
			self::apply_offer_price( $product, $offer );
		}

		self::apply_catalog_snapshot( $product, self::catalog_snapshot( $product, $winner_id ) );
	}

	/**
	 * @param array<string, mixed>|null $snap
	 */
	private static function apply_catalog_snapshot( \WC_Product $product, ?array $snap ): void {
		if ( ! is_array( $snap ) ) {
			return;
		}

		self::apply_catalog(
			$product,
			array(
				'woo'  => is_array( $snap['woo'] ?? null ) ? $snap['woo'] : array(),
				'attr' => is_array( $snap['attr'] ?? null ) ? $snap['attr'] : array(),
				'term' => (int) ( $snap['term'] ?? 0 ),
				'ean'  => (string) ( $snap['ean'] ?? '' ),
			),
			is_array( $snap['img'] ?? null ) ? $snap['img'] : array()
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function catalog_snapshot( \WC_Product $product, int $supplier_id ): ?array {
		$raw = $product->get_meta( Offer_Matcher::catalog_meta_key( $supplier_id ), true );

		return is_array( $raw ) ? $raw : null;
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 */
	private static function status_for_winner( int $winner_id, array $offers, string $fallback ): string {
		$offer = Offer_Matcher::offer_for( $offers, $winner_id );
		$raw   = is_array( $offer ) ? (string) ( $offer['product_status'] ?? $fallback ) : $fallback;

		return Wizard_Controller::sanitize_product_status( $raw );
	}

	private static function apply_status( \WC_Product $product, string $status ): void {
		$status = Wizard_Controller::sanitize_product_status( $status );

		if ( $product->get_status() !== $status ) {
			$product->set_status( $status );
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 */
	private static function apply_winner_sku( \WC_Product $product, int $winner_id, array $offers ): void {
		$offer = Offer_Matcher::offer_for( $offers, $winner_id );

		if ( ! $offer ) {
			return;
		}

		$source = (string) ( $offer['source_sku'] ?? '' );
		$sku    = self::sku_prefix_for_supplier( $winner_id ) . $source;

		if ( '' === $sku || $product->get_sku() === $sku ) {
			return;
		}

		$taken = (int) wc_get_product_id_by_sku( $sku );
		$id    = (int) $product->get_id();

		if ( $taken > 0 && $taken !== $id ) {
			return;
		}

		$product->set_sku( $sku );
	}

	private static function sku_prefix_for_supplier( int $supplier_id ): string {
		if ( $supplier_id < 1 ) {
			return '';
		}

		if ( isset( self::$sku_prefixes[ $supplier_id ] ) ) {
			return self::$sku_prefixes[ $supplier_id ];
		}

		$row = Plugin::instance()->repository()->get( $supplier_id );
		$prefix = '';

		if ( is_array( $row ) ) {
			$settings = Plugin_Settings::supplier_settings( is_array( $row['settings'] ?? null ) ? $row['settings'] : array() );
			$prefix   = (string) ( $settings['sku_prefix'] ?? '' );
		}

		self::$sku_prefixes[ $supplier_id ] = $prefix;

		return $prefix;
	}

	private static function revive( \WC_Product $product ): \WC_Product {
		if ( 'trash' !== $product->get_status() ) {
			return $product;
		}

		$id = (int) $product->get_id();
		wp_untrash_post( $id );
		$fresh = wc_get_product( $id );

		return $fresh instanceof \WC_Product ? $fresh : $product;
	}

	/**
	 * @param array<int, array<string, mixed>> $offers
	 */
	private static function store_offers( \WC_Product $product, array $offers, int $winner_id, int $supplier_id, string $source_sku, string $ean, float $cost ): void {
		$product->update_meta_data( Offer_Matcher::META_OFFERS, $offers );
		$product->update_meta_data( Offer_Matcher::offer_meta_key( $supplier_id ), $source_sku );

		if ( $winner_id > 0 ) {
			$product->update_meta_data( Offer_Matcher::META_WINNER, $winner_id );
		}

		$winner_offer = Offer_Matcher::offer_for( $offers, $winner_id > 0 ? $winner_id : $supplier_id );

		if ( $winner_offer ) {
			$product->update_meta_data( Offer_Matcher::META_SUPPLIER, (int) $winner_offer['supplier_id'] );
			$product->update_meta_data( Offer_Matcher::META_SOURCE_SKU, (string) $winner_offer['source_sku'] );
			$product->update_meta_data( Offer_Matcher::META_COST, (float) $winner_offer['cost'] );
		} else {
			$product->update_meta_data( Offer_Matcher::META_SUPPLIER, $supplier_id );
			$product->update_meta_data( Offer_Matcher::META_SOURCE_SKU, $source_sku );
			$product->update_meta_data( Offer_Matcher::META_COST, $cost );
		}

		if ( '' !== $ean ) {
			$product->update_meta_data( Offer_Matcher::META_EAN, $ean );
		}
	}
}
