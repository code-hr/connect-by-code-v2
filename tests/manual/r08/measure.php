<?php
/**
 * R08 measurement: a real WooCommerce import of an own supplier with 1000 products (catalog + separate
 * price file, description, brand, GTIN, weight, global attribute, 1–2 photos each), then the photo queue,
 * a sync without changes, with 1 % and 10 % changed products, and the time from a new price list to the
 * WooCommerce write. Prints time, products/s, SQL queries, WooCommerce loads and saves, peak memory.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => false, 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );
r08_attribute();

$photos = r08_photos();
r08_files( 'r08.csv', 'r08-cijene.csv' );

if ( getenv( 'R08_STATICS' ) ) {
	add_action(
		'woocommerce_new_product',
		static function () {
			static $n = 0;

			if ( 0 === ++$n % 500 ) {
				$callbacks = 0;

				foreach ( $GLOBALS['wp_filter'] as $hook ) {
					foreach ( $hook->callbacks as $list ) {
						$callbacks += count( $list );
					}
				}

				$cache = $GLOBALS['wp_object_cache'];
				$prop  = new ReflectionProperty( $cache, 'cache' );
				$prop->setAccessible( true );
				$groups = array_map( 'count', (array) $prop->getValue( $cache ) );
				arsort( $groups );
				printf( "INFO  nakon %d: memorija %.1f MB, povratnih poziva %d, predmemorija %s\n", $n, memory_get_usage() / 1048576, $callbacks, wp_json_encode( array_slice( $groups, 0, 4, true ) ) );
			}
		}
	);
}

// 1. First import.
$m      = r08_start();
$answer = r10_connect( R08_S, 'R08 mjerenje', 'r08.csv', 'r08-cijene.csv', null, r08_fields() );
$first  = r08_stop( $m );
r08_trace( 'prvi' );
$p      = r08_product( R08_S, 'R08-00042' );
r10_check( ! isset( $answer['error'] ) && R08_N === r08_linked( R08_S ) && $p && '42' !== $p->get_regular_price() && 'Brend 12' === implode( '', wp_get_object_terms( $p->get_id(), 'product_brand', array( 'fields' => 'names' ) ) ), 'mjerenje: prvi uvoz ' . R08_N . ' proizvoda', r08_text( $first, R08_N ) );

// R08_STATICS=1: the highest memory peaks of single actions during the import.
if ( getenv( 'R08_STATICS' ) ) {
	$peaks = $GLOBALS['r10_peaks'] ?? array();
	arsort( $peaks );

	foreach ( array_slice( $peaks, 0, 10, true ) as $name => $bytes ) {
		echo 'INFO  vrh akcije ' . round( $bytes / 1048576, 1 ) . ' MB ' . $name . "\n";
	}
}

// 2. Photos.
$m    = r08_start();
$runs = r08_media();
$pm   = r08_stop( $m );
r08_trace( 'foto' );
$done = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = '_cbc_source_url' AND meta_value LIKE %s", R08_IMG . '%' ) );
r10_check( $photos === $done, 'mjerenje: fotografije (' . $photos . ' originala)', sprintf( '%s, %d privitaka, %d prolaza reda, %.0f ms po fotografiji', r08_text( $pm ), $done, $runs, 1000 * $pm['s'] / max( 1, $done ) ) );

// 3. Sync without changes (same files, catalog refreshed and the shop's change run).
$m = r08_start();
r10_refresh( R08_S );
r10_sync( R08_S );
$same = r08_stop( $m );
r10_check( 0 === $same['saves'], 'mjerenje: sinkronizacija bez promjena', r08_text( $same ) );

// 4. 1 % and 10 % changed products: half a new price, half new content.
foreach ( array( 1 => intdiv( R08_N, 100 ), 2 => intdiv( R08_N, 10 ) ) as $round => $changed ) {
	$items  = array();
	$offers = array();

	for ( $k = 0; $k < $changed; $k++ ) {
		$i = 7 + $k * intdiv( R08_N, $changed );

		if ( 0 === $k % 2 ) {
			$offers[ $i ] = r08_offer( $i, $round );
		} else {
			$items[ $i ] = r08_item( $i, $round );
		}
	}

	r08_files( 'r08.csv', 'r08-cijene.csv', $items, $offers );
	$m = r08_start();
	r10_refresh( R08_S );
	r10_sync( R08_S );
	$c = r08_stop( $m );
	r08_trace( 'promjena' . $round );
	r10_check( $c['saves'] >= $changed / 2 && $c['saves'] <= $changed * 2, 'mjerenje: sinkronizacija s ' . ( 1 === $round ? '1' : '10' ) . ' % promijenjenih (' . $changed . ')', r08_text( $c ) );
	r08_media();
}

// 5. New price list: from the hub's price job to the WooCommerce write.
r08_files( 'r08.csv', 'r08-cijene.csv', array(), array( 500 => r08_offer( 500, 77 ) ) );
$m = r08_start();
Catalogs::queue_offers( r10_id( R08_S ) );
r10_jobs();
r10_imports();
$lat = r08_stop( $m );
$p   = r08_product( R08_S, 'R08-00500' );
$was = (float) $p?->get_regular_price();
r10_check( null !== $p, 'mjerenje: od novog cjenika do upisa u WooCommerce', r08_text( $lat ) . sprintf( ', cijena %.2f', $was ) );

file_put_contents( R10_DIR . '/r08-measure.json', wp_json_encode( compact( 'first', 'pm', 'same', 'lat' ) ) );
r10_summary();
