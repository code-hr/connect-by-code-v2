<?php
/**
 * Local timing of the current product and photo path. Mock images only.
 *
 * @package ConnectByCode
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$root = dirname( __DIR__, 4 );
require $root . '/wp-load.php';

if ( ! function_exists( 'wc_get_product' ) ) {
	fwrite( STDERR, "WooCommerce is not loaded.\n" );
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use ConnectByCode\Images\Product_Media;

$prefix = 'cbcbench-' . gmdate( 'YmdHis' );
$made   = array();

function bench_jpeg( string $path, int $width, int $height ): void {
	$image = imagecreatetruecolor( $width, $height );
	$color = imagecolorallocate( $image, 40, 90, 160 );
	imagefilledrectangle( $image, 0, 0, $width, $height, $color );
	imagejpeg( $image, $path, 82 );
	imagedestroy( $image );
}

function bench_ms( float $start ): int {
	return (int) round( ( microtime( true ) - $start ) * 1000 );
}

$sizes = wp_get_registered_image_subsizes();
echo 'php_mem=' . ini_get( 'memory_limit' ) . ' sizes=' . count( $sizes ) . ' editor=';
$editors = apply_filters( 'wp_image_editors', array( 'WP_Image_Editor_Imagick', 'WP_Image_Editor_GD' ) );
echo ( is_array( $editors ) ? implode( ',', $editors ) : '' ) . PHP_EOL;
echo 'imagick=' . ( extension_loaded( 'imagick' ) ? '1' : '0' ) . ' gd=' . ( extension_loaded( 'gd' ) ? '1' : '0' ) . PHP_EOL;

$dir = wp_tempnam( 'cbcbench' );
unlink( $dir );
mkdir( $dir, 0700 );
$samples = array(
	'small'  => array( 640, 480 ),
	'medium' => array( 1600, 1200 ),
	'large'  => array( 2400, 1800 ),
);

$product = new WC_Product_Simple();
$product->set_name( 'CBC bench' );
$product->set_sku( $prefix . '-host' );
$product->set_status( 'draft' );
$product->set_regular_price( '10' );
$host_id = $product->save();
$product = wc_get_product( $host_id );

echo 'product_create_ms=' . 'see_batch' . PHP_EOL;

$batch_started = microtime( true );
$batch_ids     = array();

for ( $i = 0; $i < 25; $i++ ) {
	$one = new WC_Product_Simple();
	$one->set_name( 'CBC bench ' . $i );
	$one->set_sku( $prefix . '-' . $i );
	$one->set_status( 'draft' );
	$one->set_regular_price( '12.50' );
	$one->set_manage_stock( true );
	$one->set_stock_quantity( 3 );
	$batch_ids[] = $one->save();
}

echo 'products=25 create_ms=' . bench_ms( $batch_started ) . ' each_ms=' . (int) round( bench_ms( $batch_started ) / 25 ) . PHP_EOL;

foreach ( $samples as $name => $geometry ) {
	$path = $dir . '/' . $name . '.jpg';
	$draw = microtime( true );
	bench_jpeg( $path, $geometry[0], $geometry[1] );
	$bytes = filesize( $path );
	$times = array();
	$files = array();
	$disk  = array();

	for ( $n = 0; $n < 3; $n++ ) {
		$copy = $dir . '/' . $name . '-' . $n . '.jpg';
		copy( $path, $copy );
		$start = microtime( true );
		$id    = Product_Media::attach( $product, $prefix . '-' . $name . '-' . $n, 'https://bench.local/' . $name . '-' . $n . '.jpg', $copy );
		$times[] = bench_ms( $start );
		$made[]  = $id;
		$meta    = wp_get_attachment_metadata( $id );
		$count   = is_array( $meta ) && isset( $meta['sizes'] ) ? count( $meta['sizes'] ) : 0;
		$files[] = $count;
		$sum     = $bytes;

		if ( is_array( $meta ) && isset( $meta['file'] ) ) {
			$base = dirname( get_attached_file( $id ) );

			foreach ( (array) $meta['sizes'] as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) && is_file( $base . '/' . $size['file'] ) ) {
					$sum += filesize( $base . '/' . $size['file'] );
				}
			}
		}

		$disk[] = $sum;
	}

	echo $name . ' src=' . $bytes . ' attach_ms=' . implode( ',', $times ) . ' subsizes=' . implode( ',', $files ) . ' disk=' . implode( ',', $disk ) . PHP_EOL;
}

$again = microtime( true );
$known = Product_Media::locate( 'https://bench.local/small-0.jpg' );
echo 'locate_ms=' . bench_ms( $again ) . ' id=' . $known . PHP_EOL;

foreach ( array_merge( $batch_ids, array( $host_id ), $made ) as $id ) {
	if ( $id > 0 ) {
		$post = get_post( $id );

		if ( $post instanceof WP_Post && 'attachment' === $post->post_type ) {
			wp_delete_attachment( $id, true );
		} else {
			wp_delete_post( $id, true );
		}
	}
}

foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
	unlink( $file );
}

rmdir( $dir );
echo "cleaned\n";
