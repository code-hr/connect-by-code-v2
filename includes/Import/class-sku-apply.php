<?php
/**
 * A confirmed new SKU field (2.1.7): only the SKU of the supplier's products already in the shop changes,
 * in background steps. Photos, texts, names, categories and every other field stay as they are.
 *
 * Each product is checked again when it is written: a SKU another product holds (now, not only in the
 * review) stays where it is, with a log entry. Locked products and variations are left alone. The job
 * stops when the shop maps SKU from another field again, waits while the supplier is paused.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Logs\Log;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Suppliers\Custom;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

class Sku_Apply {

	public const HOOK = 'cbc_sku_apply';

	private const BUDGET = 10;

	private const BATCH = 100;

	private const BUSY = 30;

	/** Seconds between looks while the supplier is paused. */
	private const PAUSED = 900;

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	public static function start( string $supplier ): void {
		as_unschedule_all_actions( self::HOOK, array( 'supplier' => $supplier, 'after' => '' ), Import::GROUP );
		self::schedule( $supplier, '', 0 );
	}

	/**
	 * One step. Action Scheduler passes the args positionally.
	 *
	 * @param mixed $supplier
	 * @param mixed $after Last SKU done.
	 */
	public static function run( $supplier, $after ): void {
		$supplier = sanitize_key( (string) $supplier );
		$after    = (string) $after;

		if ( Sync_Hold::active() ) {
			return;
		}

		if ( ! Slots::active( $supplier ) ) {
			self::schedule( $supplier, $after, self::PAUSED );
			return;
		}

		$connection = Connections::find( $supplier );
		$settings   = null === $connection ? null : json_decode( (string) ( $connection['settings'] ?? '' ), true );

		// Confirmed for the field SKU comes from now; another field means the confirmation is gone.
		if ( ! is_array( $settings ) || '' === (string) ( $settings['sku_apply'] ?? '' ) || (string) $settings['sku_apply'] !== Feed::sku_key( $settings ) ) {
			return;
		}

		if ( ! Import::lock( $supplier ) ) {
			self::schedule( $supplier, $after, self::BUSY );
			return;
		}

		global $wpdb;

		$deadline = microtime( true ) + self::BUDGET;
		$custom   = Custom::is( $supplier );
		$table    = Schema::products();
		$more     = true;

		try {
			while ( $more && microtime( true ) < $deadline ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id FROM {$table} WHERE supplier = %s AND product_id > 0 AND sku > %s ORDER BY sku LIMIT %d", $supplier, $after, self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				$more = count( $rows ) === self::BATCH;

				if ( array() === $rows ) {
					break;
				}

				$hub = array();

				foreach ( Db::rows(
					'SELECT sku, name, brand, ean, price, retail_price, content FROM {catalog_products} WHERE connection_id = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $rows ), '?' ) ) . ')',
					array_merge( array( (int) $connection['id'] ), array_map( static fn ( $row ): string => (string) $row->sku, $rows ) )
				) as $row ) {
					$hub[ (string) $row['sku'] ] = $row;
				}

				foreach ( $rows as $row ) {
					$after = (string) $row->sku;

					if ( isset( $hub[ $after ] ) ) {
						$content = json_decode( (string) $hub[ $after ]['content'], true );

						self::apply( $supplier, (int) $row->product_id, Feed::woo_sku( $hub[ $after ], is_array( $content ) ? $content : array(), $settings, $custom ) );
					}

					if ( microtime( true ) >= $deadline ) {
						$more = true;
						break;
					}
				}

				if ( wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		} finally {
			Import::unlock( $supplier );
		}

		if ( $more ) {
			self::schedule( $supplier, $after, 0 );
		}
	}

	/**
	 * The SKU alone, after the collision check of this moment.
	 */
	private static function apply( string $supplier, int $id, string $sku ): void {
		$product = wc_get_product( $id );

		if ( ! $product instanceof \WC_Product || '' === $sku || $product->is_type( 'variation' ) || Product_Writer::is_locked( $product ) ) {
			return;
		}

		$current = (string) $product->get_sku( 'edit' );

		if ( $current === $sku ) {
			return;
		}

		$holder = (int) wc_get_product_id_by_sku( $sku );

		if ( $holder > 0 && $holder !== $id ) {
			self::refused( $supplier, $current, $sku );
			return;
		}

		try {
			$product->set_sku( $sku );
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			self::refused( $supplier, $current, $sku );
		}
	}

	private static function refused( string $supplier, string $current, string $sku ): void {
		/* translators: 1: current SKU, 2: new SKU */
		Log::add( 'import.sku', $supplier, sprintf( __( 'SKU „%1$s” nije promijenjen u „%2$s”: drugi proizvod ga već ima.', 'connect-by-code' ), $current, $sku ) );
	}

	private static function schedule( string $supplier, string $after, int $delay ): void {
		$args = array(
			'supplier' => $supplier,
			'after'    => $after,
		);

		if ( 0 === $delay ) {
			as_enqueue_async_action( self::HOOK, $args, Import::GROUP );
			return;
		}

		as_schedule_single_action( time() + $delay, self::HOOK, $args, Import::GROUP );
	}
}
