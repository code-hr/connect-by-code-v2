<?php
/**
 * R10 interruption of the photo queue, in three processes: prepare (a supplier with 12 products and 24 new
 * photos, imported, photos still queued), kill (the queue runs and the process dies with SIGKILL right after
 * its third attachment) and resume (the lock of the dead run expires, the queue goes on). No photo may be
 * downloaded twice once it is attached, none attached twice, and every product ends with its photos.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;

require __DIR__ . '/lib.php';

const R10_K   = 'c00000012';
const R10_KIM = 'https://img-k.cbc-r10.invalid/';

$mode = (string) ( $args[0] ?? '' );

/** @return array<string, int> URL => attachments linked to it. */
$linked = static function (): array {
	global $wpdb;

	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS url, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s GROUP BY meta_value", Product_Media::SOURCE, $wpdb->esc_like( R10_KIM ) . '%' ) );

	return array_combine( array_column( $rows, 'url' ), array_map( 'intval', array_column( $rows, 'n' ) ) );
};

if ( 'prepare' === $mode ) {
	wp_mkdir_p( R10_DIR . '/photos/img-k.cbc-r10.invalid' );
	$rows = array();

	for ( $i = 1; $i <= 12; $i++ ) {
		foreach ( array( 'a', 'b' ) as $n => $part ) {
			$image = imagecreatetruecolor( 400, 300 );
			imagefilledrectangle( $image, 0, 0, 399, 299, imagecolorallocate( $image, 20 * $i, 100 + 50 * $n, 7 * $i ) );
			imagestring( $image, 5, 20, 20, "K{$i}{$part}", imagecolorallocate( $image, 255, 255, 255 ) );
			imagejpeg( $image, R10_DIR . "/photos/img-k.cbc-r10.invalid/k{$i}{$part}.jpg", 85 );
			imagedestroy( $image );
		}

		$rows[] = array(
			'sifra'    => sprintf( 'K%03d', $i ),
			'naziv'    => 'Prekid ' . $i,
			'grupa'    => 'Foto',
			'vpc'      => '15',
			'kolicina' => '4',
			'slika'    => R10_KIM . "k{$i}a.jpg, " . R10_KIM . "k{$i}b.jpg",
		);
	}

	r10_csv( 'k.csv', $rows );
	$saved = r10_connect( R10_K, 'R10 prekid', 'k.csv', '', null, array( 'slika' => 'images' ) );

	global $wpdb;
	$queued = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND images_at IS NOT NULL', R10_K ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	r10_check( ! isset( $saved['error'] ) && 12 === $queued && array() === $linked(), 'prekid: 12 proizvoda uvezeno, fotografije čekaju u redu', $queued . ' u redu' );
	r10_summary();
}

if ( 'kill' === $mode ) {
	$count = 0;
	add_action(
		'add_attachment',
		static function () use ( &$count ): void {
			if ( ++$count >= 3 ) {
				echo "killed after the third attachment\n";
				posix_kill( getmypid(), 9 );
			}
		}
	);
	Media_Queue::run();
	echo "not killed\n";
}

if ( 'resume' === $mode ) {
	global $wpdb;

	$before = $linked();
	$mark   = count( (array) file( R10_DIR . '/requests.log' ) );

	Media_Queue::run(); // The dead run's lock is still fresh: nothing happens yet.
	r10_check( count( (array) file( R10_DIR . '/requests.log' ) ) === $mark, 'prekid: brava prekinutog procesa drži red dok ne istekne', '' );

	update_option( 'cbc_media_lock', time() - 6 * MINUTE_IN_SECONDS, false );
	wp_cache_delete( 'cbc_media_lock', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$guard = 50;

	while ( $guard-- > 0 && null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE supplier = %s AND images_at IS NOT NULL LIMIT 1', R10_K ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		Media_Queue::run();
	}

	$after    = $linked();
	$asked    = array_filter( array_map( static fn ( $line ) => (string) ( json_decode( $line, true )['url'] ?? '' ), array_slice( (array) file( R10_DIR . '/requests.log', FILE_IGNORE_NEW_LINES ), $mark ) ), static fn ( $url ) => str_starts_with( $url, R10_KIM ) );
	$again    = array_intersect( $asked, array_keys( $before ) );
	$complete = 0;

	for ( $i = 1; $i <= 12; $i++ ) {
		$id      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R10_K, sprintf( 'K%03d', $i ) ) );
		$product = wc_get_product( $id );
		$main    = (array) get_post_meta( (int) $product->get_image_id(), Product_Media::SOURCE, false );
		$gallery = array_map( 'intval', $product->get_gallery_image_ids() );
		$complete += in_array( R10_KIM . "k{$i}a.jpg", $main, true ) && 1 === count( $gallery ) && in_array( R10_KIM . "k{$i}b.jpg", (array) get_post_meta( $gallery[0], Product_Media::SOURCE, false ), true ) ? 1 : 0;
	}

	r10_check( count( $before ) >= 3 && count( $before ) < 24, 'prekid: proces ubijen nakon prvih privitaka', count( $before ) . ' privitaka prije nastavka' );
	r10_check( 24 === count( $after ) && array() === array_filter( $after, static fn ( $n ) => 1 !== $n ), 'prekid: svaka fotografija točno jedan privitak (bez duplikata)', count( $after ) . ' URL-ova, ' . array_sum( $after ) . ' veza' );
	r10_check( array() === $again && 24 - count( $before ) === count( $asked ), 'prekid: nastavak ne preuzima već priložene fotografije', count( $asked ) . ' zahtjeva, ponovno ' . count( $again ) );
	r10_check( 12 === $complete, 'prekid: svi proizvodi imaju glavnu fotografiju i galeriju', $complete . '/12' );
	r10_summary();
}
