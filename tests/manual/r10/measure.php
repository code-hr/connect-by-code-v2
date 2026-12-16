<?php
/**
 * R10 measurement on a small representative group: 100 products with three photos each (300 different
 * JPEGs, 1200 × 1200, as a supplier serves them), first pass and an unchanged re-sync. Prints the time,
 * requests, attachments, peak memory of the photo queue and the disk it took against the source bytes.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;

require __DIR__ . '/lib.php';

const R10_M   = 'c00000013';
const R10_MIM = 'https://img-m.cbc-r10.invalid/';

global $wpdb;

$dir = R10_DIR . '/photos/img-m.cbc-r10.invalid';
wp_mkdir_p( $dir );
$rows   = array();
$source = 0;
mt_srand( 13 );

for ( $i = 1; $i <= 100; $i++ ) {
	$urls = array();

	foreach ( array( 'a', 'b', 'c' ) as $part ) {
		$image = imagecreatetruecolor( 1200, 1200 );

		for ( $y = 0; $y < 1200; $y += 24 ) {
			for ( $x = 0; $x < 1200; $x += 24 ) {
				imagefilledrectangle( $image, $x, $y, $x + 23, $y + 23, imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
			}
		}

		imagejpeg( $image, "{$dir}/m{$i}{$part}.jpg", 85 );
		imagedestroy( $image );
		$source += filesize( "{$dir}/m{$i}{$part}.jpg" );
		$urls[]  = R10_MIM . "m{$i}{$part}.jpg";
	}

	$rows[] = array(
		'sifra'    => sprintf( 'M%03d', $i ),
		'naziv'    => 'Mjerenje ' . $i,
		'grupa'    => 'Foto',
		'vpc'      => '12',
		'kolicina' => '6',
		'slika'    => implode( ', ', $urls ),
	);
}

r10_csv( 'm.csv', $rows );

$upload = static function (): int {
	$bytes = 0;

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( wp_upload_dir()['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $item ) {
		$bytes += $item->getSize();
	}

	return $bytes;
};
$requests = static fn (): int => count( (array) file( R10_DIR . '/requests.log' ) );
$queued   = static fn (): bool => null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Schema::products() . ' WHERE supplier = %s AND images_at IS NOT NULL LIMIT 1', R10_M ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$linked   = static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", Product_Media::SOURCE, $wpdb->esc_like( R10_MIM ) . '%' ) );

$t0    = microtime( true );
$saved = r10_connect( R10_M, 'R10 mjerenje', 'm.csv', '', null, array( 'slika' => 'images' ) );
$tin   = microtime( true ) - $t0;

$disk = $upload();
$mark = $requests();
memory_reset_peak_usage();
$base = memory_get_usage();
$runs = 0;
$t1   = microtime( true );

while ( $runs < 100 && $queued() ) {
	Media_Queue::run();
	++$runs;
}

$took  = microtime( true ) - $t1;
$peak  = memory_get_peak_usage() - $base;
$asked = $requests() - $mark;
$added = $upload() - $disk;
$made  = $linked();

r10_check( ! isset( $saved['error'] ) && ! $queued() && 300 === $made && 300 === $asked, 'mjerenje: 100 proizvoda × 3 fotografije, prvi prolaz', sprintf( 'uvoz proizvoda %.1f s; fotografije %.1f s (%.0f ms po fotografiji), %d prolaza reda, %d zahtjeva, %d privitaka, vrh memorije reda +%.1f MB, disk +%.1f MB za %.1f MB izvora', $tin, $took, 1000 * $took / max( 1, $made ), $runs, $asked, $made, $peak / 1048576, $added / 1048576, $source / 1048576 ) );

// The same catalog again, with a changed price: products are rewritten, no photo is asked.
foreach ( $rows as &$row ) {
	$row['vpc'] = '13';
}
unset( $row );
r10_csv( 'm.csv', $rows );
$mark = $requests();
$t2   = microtime( true );
r10_refresh( R10_M );
r10_sync( R10_M );

while ( $queued() ) {
	Media_Queue::run();
}

r10_check( $requests() - $mark === 1 && 300 === $linked(), 'mjerenje: nepromijenjene fotografije uz novu cijenu, bez zahtjeva za fotografije', sprintf( '%.1f s, %d zahtjev (katalog)', microtime( true ) - $t2, $requests() - $mark ) );
r10_summary();
