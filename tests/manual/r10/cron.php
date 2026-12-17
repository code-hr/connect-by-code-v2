<?php
/**
 * R10 photo queue outside wp-admin (pilot 16. 12. 2026.: 21 failed cbc_media runs, "Call to undefined function
 * wp_tempnam()", from WP-Cron and the wake route). Modes, each its own process:
 *
 *   prepare (WP-CLI): 4 products with 2 photos each queued; one photo answers 404 (gone), one 500 (failed).
 *   crash   (plain PHP, as WP-Cron): the queue's run breaks off with a PHP error before any download.
 *   cron    (plain PHP, as WP-Cron): wp-admin helpers are not loaded; Action Scheduler's WP-Cron runner
 *           takes the run the crash left, photos arrive, the problem closes.
 *   again   (plain PHP): another run downloads nothing and adds no attachment.
 *   recover (plain PHP): photos given up wait their backoff alone (500: 6 h, a day…; 404: 30 days), the old
 *           photo shows until the new one is placed, nothing is attached twice.
 *   revive  (WP-CLI): a photo 2.1.0 gave up on (row no longer waiting) returns to the queue after the upgrade.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;
use ConnectByCode\Logs\Alerts;

$cron_mode = (string) ( $args[0] ?? $GLOBALS['r10_cron_mode'] ?? '' );
$cron_wpa  = function_exists( 'wp_tempnam' ); // Before anything of the test runs.

require __DIR__ . '/lib.php';

const R10_C   = 'c00000013';
const R10_CIM = 'https://img-c.cbc-r10.invalid/';

$photos = static function (): array {
	global $wpdb;

	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS url, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s GROUP BY meta_value", Product_Media::SOURCE, $wpdb->esc_like( R10_CIM ) . '%' ) );

	return array_combine( array_column( $rows, 'url' ), array_map( 'intval', array_column( $rows, 'n' ) ) );
};

$asked = static function (): int {
	return count( array_filter( (array) file( R10_DIR . '/requests.log', FILE_IGNORE_NEW_LINES ), static fn ( $line ) => str_contains( (string) $line, 'img-c.cbc-r10' ) ) );
};

$queued = static function (): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND images_at IS NOT NULL', R10_C ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
};

$waiting = static function (): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . " WHERE supplier = %s AND images_at IS NOT NULL AND images NOT LIKE '%%\"stage\":\"retry\"%%'", R10_C ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
};

$row = static function ( int $i ): array {
	global $wpdb;

	$found = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', R10_C, sprintf( 'C%03d', $i ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	return (array) $found + array( 'state' => json_decode( (string) ( $found['images'] ?? '' ), true ) );
};

// Time passes for the photos of product $i that wait: they are due now.
$pass = static function ( int $i ) use ( $row ): void {
	global $wpdb;

	$state = $row( $i )['state'];

	foreach ( $state['entries'] as $n => $entry ) {
		$state['entries'][ $n ]['after'] = time() - 1;
	}

	$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET images = %s, images_at = %d WHERE supplier = %s AND sku = %s', wp_json_encode( $state ), time() - 1, R10_C, sprintf( 'C%03d', $i ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cbc_hub_calls SET allowed_at = 0, lease_until = 0 WHERE method = %s", 'image:img-c.cbc-r10.invalid' ) );
};

$product = static function ( int $i ): WC_Product {
	global $wpdb;

	return wc_get_product( (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R10_C, sprintf( 'C%03d', $i ) ) ) );
};

$actions = static function ( string $status ): int {
	return count( as_get_scheduled_actions( array( 'hook' => Media_Queue::HOOK, 'status' => $status, 'per_page' => 100 ), 'ids' ) );
};

$problem = static function (): ?array {
	wp_cache_delete( 'cbc_problems', 'options' );

	foreach ( Alerts::problems() as $open ) {
		if ( 'images' === $open['part'] ) {
			return $open;
		}
	}

	return null;
};

$wp_cron = static function (): void {
	// What WP-Cron runs for Action Scheduler (ActionScheduler_QueueRunner::run( 'WP Cron' )).
	do_action( 'action_scheduler_run_queue', 'WP Cron' );
};

if ( 'prepare' === $cron_mode ) {
	require_once __DIR__ . '/../p2/local-env.php';
	cbc_p2_license( 'business' );
	r10_feeds();
	ConnectByCode\Settings\Settings::save(
		array(
			'stock_mode'    => 'quantity',
			'skip_no_image' => false,
			'skip_no_stock' => false,
		)
	);
	wp_mkdir_p( R10_DIR . '/photos/img-c.cbc-r10.invalid' );
	$rows = array();

	for ( $i = 1; $i <= 5; $i++ ) {
		foreach ( array( 'a', 'b' ) as $n => $part ) {
			$image = imagecreatetruecolor( 320, 240 );
			imagefilledrectangle( $image, 0, 0, 319, 239, imagecolorallocate( $image, 40 * $i, 90 + 60 * $n, 11 * $i ) );
			imagestring( $image, 5, 20, 20, "C{$i}{$part}", imagecolorallocate( $image, 255, 255, 255 ) );
			imagejpeg( $image, R10_DIR . "/photos/img-c.cbc-r10.invalid/c{$i}{$part}.jpg", 85 );
			imagedestroy( $image );
		}

		$rows[] = array(
			'sifra'    => sprintf( 'C%03d', $i ),
			'naziv'    => 'Cron ' . $i,
			'grupa'    => 'Foto',
			'vpc'      => '15',
			'kolicina' => '4',
			'slika'    => R10_CIM . "c{$i}a.jpg, " . R10_CIM . "c{$i}b.jpg",
		);
	}

	// C003: the gallery photo does not exist at the host; C004: its host fails.
	unlink( R10_DIR . '/photos/img-c.cbc-r10.invalid/c3b.jpg' );
	file_put_contents( R10_DIR . '/photos/img-c.cbc-r10.invalid/c4b.jpg.status', '500' );
	file_put_contents( R10_DIR . '/photos/img-c.cbc-r10.invalid/c5a.jpg.status', '500' ); // C005: its main photo fails.

	r10_csv( 'c.csv', $rows );
	$saved = r10_connect( R10_C, 'R10 cron', 'c.csv', '', null, array( 'slika' => 'images' ) );
	r10_check( ! isset( $saved['error'] ) && 5 === $queued() && array() === $photos(), 'cron: 5 proizvoda uvezena, fotografije čekaju u redu', $queued() . ' u redu' . ( isset( $saved['error'] ) ? ', ' . $saved['error'] : '' ) );
	r10_summary();
}

if ( 'crash' === $cron_mode ) {
	r10_check( ! $cron_wpa && ! function_exists( 'wp_tempnam' ), 'cron: proces bez wp-admin/includes/file.php (kao WP-Cron)', '' );
	$before = $asked();

	// The pilot's error came before any download, as this one does.
	add_filter(
		'sanitize_file_name',
		static function ( $name ) {
			if ( str_starts_with( (string) $name, 'cbc-img-' ) ) {
				throw new Error( 'Call to undefined function ConnectByCode\\Images\\wp_tempnam()' );
			}

			return $name;
		}
	);

	if ( 0 === $actions( 'pending' ) ) {
		as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	}

	$wp_cron();

	$open    = $problem();
	$pending = as_get_scheduled_actions( array( 'hook' => Media_Queue::HOOK, 'status' => 'pending', 'per_page' => 10 ), 'objects' );
	$at      = array() === $pending ? 0 : (int) reset( $pending )->get_schedule()->get_date()->getTimestamp();

	r10_check( $actions( 'failed' ) >= 1, 'cron: prekinuto izvršavanje ostaje neuspjelo u Action Scheduleru', $actions( 'failed' ) . ' neuspjelih' );
	r10_check( 5 === $queued() && array() === $photos() && $before === $asked(), 'cron: redci i dalje čekaju, ništa preuzeto ni priloženo', $queued() . ' u redu' );
	r10_check( null !== $open && str_contains( $open['message'], 'wp_tempnam' ) && ! str_contains( $open['message'], '/' ), 'cron: problem „Fotografije se ne preuzimaju” na Pregledu, uz tehnički podatak bez putanje', null === $open ? 'nema' : $open['message'] );
	r10_check( 1 === count( $pending ) && $at >= time() + 240, 'cron: jedan sljedeći pokušaj za 5 min, ne na svakom zahtjevu', count( $pending ) . ' čeka, za ' . ( $at - time() ) . ' s' );

	do_action( 'action_scheduler_init' ); // Media_Queue::poke() of the next request.
	r10_check( 1 === $actions( 'pending' ), 'cron: sljedeći zahtjev ne dodaje još jedno izvršavanje', $actions( 'pending' ) . ' čeka' );
	r10_summary();
}

if ( 'cron' === $cron_mode ) {
	global $wpdb;

	r10_check( ! $cron_wpa, 'cron: proces bez wp-admin/includes (kao WP-Cron)', '' );

	// The five minutes pass.
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", gmdate( 'Y-m-d H:i:s', time() - 5 ), gmdate( 'Y-m-d H:i:s', time() - 5 ), Media_Queue::HOOK ) );

	$guard = 12;

	do {
		$wp_cron();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET images_at = %d WHERE supplier = %s AND images_at IS NOT NULL', time() - 1, R10_C ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- retries of the bad photos come at once.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", gmdate( 'Y-m-d H:i:s', time() - 5 ), gmdate( 'Y-m-d H:i:s', time() - 5 ), Media_Queue::HOOK ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cbc_hub_calls SET allowed_at = 0, lease_until = 0 WHERE method = %s", 'image:img-c.cbc-r10.invalid' ) ); // The host's backoff after the 500 passes.
	} while ( --$guard > 0 && $waiting() > 0 );

	$got     = $photos();
	$failed  = $actions( 'failed' );
	$full    = 0;

	for ( $i = 1; $i <= 2; $i++ ) {
		$full += $product( $i )->get_image_id() > 0 && 1 === count( $product( $i )->get_gallery_image_ids() ) && '' === (string) $product( $i )->get_meta( Media_Queue::LOST ) ? 1 : 0;
	}

	$c3 = $product( 3 );
	$c4 = $product( 4 );

	r10_check( 7 === count( $got ) && array() === array_filter( $got, static fn ( $n ) => 1 !== $n ), 'cron: dostupne fotografije priložene točno jednom', count( $got ) . ' URL-ova' );
	r10_check( 2 === $full, 'cron: C001 i C002 imaju glavnu fotografiju i galeriju', $full . '/2' );
	r10_check( null === $problem(), 'cron: uspješno izvršavanje zatvara problem fotografija', '' );
	r10_check( 1 === $failed, 'cron: neuspjela povijest ostaje, nova izvršavanja ne padaju', $failed . ' neuspjelih' );
	$c3r = $row( 3 );
	$c4r = $row( 4 );
	$c5r = $row( 5 );
	$in  = static fn ( array $r, int $from, int $to ): bool => (int) ( $r['state']['entries'][0]['after'] ?? 0 ) >= time() + $from && (int) ( $r['state']['entries'][0]['after'] ?? 0 ) <= time() + $to; // The loop above moved images_at.
	r10_check( 3 === $queued() && 0 === $waiting(), 'cron: nakon 3 pokušaja odustale fotografije čekaju oporavak (C003, C004, C005)', $queued() . ' u redu, ' . $waiting() . ' odmah' );
	r10_check( 'retry' === ( $c3r['state']['stage'] ?? '' ) && $in( $c3r, 30 * DAY_IN_SECONDS - 120, 30 * DAY_IN_SECONDS ) && ! empty( $c3r['state']['entries'][0]['gone'] ), 'cron: C003 404 → sljedeći upit tek za 30 dana', ( (int) ( $c3r['state']['entries'][0]['after'] ?? 0 ) - time() ) . ' s' );
	r10_check( 'retry' === ( $c4r['state']['stage'] ?? '' ) && $in( $c4r, 6 * HOUR_IN_SECONDS - 120, 6 * HOUR_IN_SECONDS ), 'cron: C004 500 → sljedeći pokušaj za 6 h', ( (int) ( $c4r['state']['entries'][0]['after'] ?? 0 ) - time() ) . ' s' );
	r10_check( 1 === count( $c5r['state']['entries'] ?? array() ) && ! empty( $c5r['state']['entries'][0]['main'] ) && 0 === (int) $product( 5 )->get_image_id() && 1 === count( $product( 5 )->get_gallery_image_ids() ), 'cron: C005 glavna (500) čeka oporavak, galerija je priložena', $product( 5 )->get_image_id() . ' ' . wp_json_encode( $product( 5 )->get_gallery_image_ids() ) );
	r10_check( $c3->get_image_id() > 0 && 0 === count( $c3->get_gallery_image_ids() ) && str_starts_with( (string) $c3->get_meta( Media_Queue::LOST ), 'gone:' ), 'cron: C003 404 → zapis „gone” (fotografija ne postoji kod dobavljača)', (string) $c3->get_meta( Media_Queue::LOST ) );
	r10_check( $c4->get_image_id() > 0 && str_starts_with( (string) $c4->get_meta( Media_Queue::LOST ), 'failed:' ), 'cron: C004 500 → zapis „failed” (privremena greška)', (string) $c4->get_meta( Media_Queue::LOST ) );

	$log = $wpdb->get_col( "SELECT event FROM {$wpdb->prefix}cbc_logs WHERE event LIKE 'images.%' ORDER BY id" );
	r10_check( array( 'images.error', 'images.ok' ) === $log, 'cron: log ima jedan zapis greške i jedan oporavka', implode( ', ', $log ) );
	r10_summary();
}

if ( 'again' === $cron_mode ) {
	global $wpdb;

	$before = $asked();
	$have   = $photos();
	$ids    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );

	as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	$wp_cron();

	r10_check( $before === $asked() && $have === $photos() && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ) === $ids, 'cron: novo izvršavanje ništa ne preuzima ni ne dodaje', ( $asked() - $before ) . ' zahtjeva' );

	$size = wp_get_attachment_metadata( (int) array_key_first( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", Product_Media::SOURCE, $wpdb->esc_like( R10_CIM ) . '%' ) ) ?: array( 0 ) ) );
	$meta = wp_get_attachment_metadata( (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Product_Media::SOURCE, R10_CIM . 'c1a.jpg' ) ) );
	r10_check( is_array( $meta ) && array() === $meta['sizes'] && isset( $meta['image_meta'] ) && 320 === (int) $meta['width'], 'cron: original bez dodatnih veličina, metapodaci slike pročitani', is_array( $meta ) ? count( $meta['sizes'] ) . ' veličina' : 'nema' );
	r10_summary();
}

if ( 'recover' === $cron_mode ) {
	global $wpdb;

	$files = R10_DIR . '/photos/img-c.cbc-r10.invalid/';

	// Nothing waits yet: a run asks nothing.
	$before = $asked();
	as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	$wp_cron();
	r10_check( $before === $asked(), 'oporavak: prije roka nijedan upit', ( $asked() - $before ) . ' upita' );

	// C005 shows a photo it had before (here C001's gallery photo); C004's host works again, C005's still fails.
	$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Product_Media::SOURCE, R10_CIM . 'c1b.jpg' ) );
	$c5  = $product( 5 );
	$c5->set_image_id( $old );
	$c5->save();
	unlink( $files . 'c4b.jpg.status' );

	// Six hours pass.
	$pass( 4 );
	$pass( 5 );
	$before = $asked();
	as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	$wp_cron();

	$c4  = $product( 4 );
	$c5r = $row( 5 );
	r10_check( 2 === $asked() - $before, 'oporavak: nakon 6 h jedan upit za C004 i jedan za C005, C003 (404) se ne traži', ( $asked() - $before ) . ' upita' );
	r10_check( 1 === count( $c4->get_gallery_image_ids() ) && '' === (string) $c4->get_meta( Media_Queue::LOST ) && null === $row( 4 )['images'], 'oporavak: C004 galerija priložena, oznaka uklonjena, redak gotov', (string) $c4->get_meta( Media_Queue::LOST ) );
	r10_check( $old === (int) $product( 5 )->get_image_id() && 1 === (int) ( $c5r['state']['entries'][0]['round'] ?? 0 ) && (int) $c5r['images_at'] >= time() + DAY_IN_SECONDS - 120 && (int) $c5r['images_at'] <= time() + DAY_IN_SECONDS + 5, 'oporavak: C005 i dalje 500 → stara fotografija ostaje, sljedeći pokušaj za 1 dan', $product( 5 )->get_image_id() . '/' . $old . ' ' . (string) $c5r['images'] );

	// A day passes and the host answers.
	unlink( $files . 'c5a.jpg.status' );
	$pass( 5 );
	$before = $asked();
	as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	$wp_cron();

	$c5  = $product( 5 );
	$new = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Product_Media::SOURCE, R10_CIM . 'c5a.jpg' ) );
	r10_check( 1 === $asked() - $before && $new > 0 && $new === (int) $c5->get_image_id() && '' === (string) $c5->get_meta( Media_Queue::LOST ) && null === $row( 5 )['images'], 'oporavak: C005 nova glavna fotografija zamjenjuje staru tek nakon preuzimanja', ( $asked() - $before ) . ' upita, ' . $c5->get_image_id() . ' / ' . $new );
	r10_check( null !== get_post( $old ) && in_array( $old, array_map( 'intval', $product( 1 )->get_gallery_image_ids() ), true ), 'oporavak: stara fotografija koju koristi drugi proizvod ostaje', (string) $old );

	// Thirty days pass for C003: asked once, still missing, next in 30 days.
	$pass( 3 );
	$before = $asked();
	as_enqueue_async_action( Media_Queue::HOOK, array(), 'connect-by-code' );
	$wp_cron();
	$c3r = $row( 3 );
	r10_check( 1 === $asked() - $before && (int) $c3r['images_at'] >= time() + 30 * DAY_IN_SECONDS - 120 && str_starts_with( (string) $product( 3 )->get_meta( Media_Queue::LOST ), 'gone:' ) && $product( 3 )->get_image_id() > 0, 'oporavak: C003 nakon 30 dana jedan upit, i dalje 404, sljedeći za 30 dana, glavna ostaje', ( $asked() - $before ) . ' upita' );

	$got = $photos();
	r10_check( 9 === count( $got ) && array() === array_filter( $got, static fn ( $n ) => 1 !== $n ), 'oporavak: svaka fotografija priložena točno jednom', count( $got ) . ' URL-ova' );
	r10_summary();
}

if ( 'revive' === $cron_mode ) {
	global $wpdb;

	require_once __DIR__ . '/../p2/local-env.php';
	cbc_p2_license( 'business' );
	r10_feeds();

	// As 2.1.0 left a photo it gave up on: the row waits no more, the product carries the reason.
	$image = imagecreatetruecolor( 320, 240 );
	imagefilledrectangle( $image, 0, 0, 319, 239, imagecolorallocate( $image, 200, 30, 90 ) );
	imagejpeg( $image, R10_DIR . '/photos/img-c.cbc-r10.invalid/c3b.jpg', 85 ); // The host has it now.
	imagedestroy( $image );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::products() . ' SET images = NULL, images_at = NULL WHERE supplier = %s AND sku = %s', R10_C, 'C003' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$c1 = $row( 1 )['hash'];

	Media_Queue::revive();
	r10_check( '' === $row( 3 )['hash'] && $c1 === $row( 1 )['hash'] && ConnectByCode\Import\Import::needs_rewrite( R10_C ), 'nadogradnja: samo proizvod s odustalom fotografijom se ponovno upisuje', 'C003 ' . $row( 3 )['hash'] . ', C001 ' . $row( 1 )['hash'] );

	r10_sync( R10_C );
	$c3r = $row( 3 );
	r10_check( null !== $c3r['images'] && 'retry' !== ( $c3r['state']['stage'] ?? '' ) && (int) $c3r['images_at'] <= time(), 'nadogradnja: C003 je ponovno u redu fotografija', (string) $c3r['images'] );
	r10_check( 1 === $waiting(), 'nadogradnja: ostali proizvodi ne čekaju fotografije', $waiting() . ' čeka' );

	$guard = 6;

	do {
		Media_Queue::run();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cbc_hub_calls SET allowed_at = 0, lease_until = 0 WHERE method = %s", 'image:img-c.cbc-r10.invalid' ) );
	} while ( --$guard > 0 && $waiting() > 0 );

	$c3 = $product( 3 );
	r10_check( 1 === count( $c3->get_gallery_image_ids() ) && '' === (string) $c3->get_meta( Media_Queue::LOST ) && $c3->get_image_id() > 0, 'nadogradnja: C003 galerija priložena, oznaka uklonjena, glavna ostaje', (string) $c3->get_meta( Media_Queue::LOST ) );
	r10_summary();
}
