<?php
/**
 * R17: the load during the response measurement: the R08 first import of an own supplier (R08_N products,
 * catalog + price file, photos), then its photo queue, in this one process as Action Scheduler would run
 * it. Writes ./phase (import, photos, done) so the measuring shell knows the phase.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Settings\Settings;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r17' );

require __DIR__ . '/../r08/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
// R17_PUBLISH_AFTER_PHOTO=1 (2.1.7): "Preskoči bez fotografije" on, so every new product waits for its main
// photo and the photo queue publishes it (product lock, fresh read, one more save).
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => '1' === getenv( 'R17_PUBLISH_AFTER_PHOTO' ), 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );
r08_attribute();
r08_photos();
r08_files( 'r08.csv', 'r08-cijene.csv' );

file_put_contents( R10_DIR . '/phase', 'import' );
$start = microtime( true );
r10_connect( R08_S, 'R17 opterećenje', 'r08.csv', 'r08-cijene.csv', null, r08_fields() );
$import = microtime( true ) - $start;
file_put_contents( R10_DIR . '/phase', 'photos' );
$start = microtime( true );
r08_media();
file_put_contents( R10_DIR . '/phase', 'done' );
global $wpdb;
$published = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products l JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.supplier = %s AND p.post_status = 'publish'", R08_S ) );
r10_check( R08_N === r08_linked( R08_S ), 'opterećenje: uvoz ' . R08_N . ' proizvoda i fotografije (objavljeno ' . $published . ')', sprintf( 'uvoz %.0f s, fotografije %.0f s', $import, microtime( true ) - $start ) );
echo "SUMMARY\n";
