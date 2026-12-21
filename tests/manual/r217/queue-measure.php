<?php
/**
 * 2.1.7 photo queue read: the old order (ORDER BY images LIKE …, images_at over every due row) against the
 * new rank reads (index images_due), on 10 000, 50 000 and 150 000 simulated link rows of the isolated
 * WordPress of korak-r217a.sh (R217_ONLY_MEASURE). Rows only, no products: what is measured is the queue's
 * query, the rank update of the schema 28 upgrade and the progress card's check. Prints medians.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;

require dirname( __DIR__ ) . '/r15/lib.php';

global $wpdb;

const R217_M = 'm0000217';

$table = Schema::products();

/** Median ms of $runs calls. */
function r217_ms( callable $work, int $runs = 15 ): float {
	$times = array();

	for ( $i = 0; $i < $runs; $i++ ) {
		$t0 = hrtime( true );
		$work();
		$times[] = ( hrtime( true ) - $t0 ) / 1e6;
	}

	sort( $times );

	return round( $times[ intdiv( $runs, 2 ) ], 2 );
}

/**
 * Rows like a big shop's: 40 % with a photo request (half due now), of those 5 % new products waiting for
 * their main photo, 25 % other main photos, the rest galleries and retries; a JSON request of ~350 bytes.
 */
function r217_fill( string $table, int $from, int $to ): void {
	global $wpdb;

	mt_srand( $from );
	$now = time();

	for ( $start = $from; $start < $to; $start += 1000 ) {
		$values = array();

		for ( $i = $start; $i < min( $to, $start + 1000 ); $i++ ) {
			$has    = mt_rand( 1, 100 ) <= 40;
			$kind   = mt_rand( 1, 100 );
			$stage  = $kind <= 30 ? 'featured' : 'gallery';
			$hidden = $kind <= 5 ? Product_Writer::PHOTO : '';
			$urls   = array();

			for ( $u = 0; $u < 3; $u++ ) {
				$urls[] = array( 'url' => 'https://img.example.invalid/' . $i . '_' . $u . '_' . str_repeat( 'x', 40 ) . '.jpg', 'hub' => false, 'tries' => 0 );
			}

			$images   = $has ? wp_json_encode( array( 'stage' => $stage, 'queued' => $now, 'ids' => array(), 'entries' => $urls ) ) : null;
			$at       = $has ? ( mt_rand( 0, 1 ) ? $now - mt_rand( 1, 86400 ) : $now + mt_rand( 60, 604800 ) ) : null;
			$values[] = $wpdb->prepare( '(%s, %s, %d, %s, NOW(), %s, ' . ( null === $at ? 'NULL' : (int) $at ) . ')', R217_M, sprintf( 'M%07d', $i ), 1000000 + $i, $hidden, $images ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$wpdb->query( "INSERT INTO {$table} (supplier, sku, product_id, hidden, synced_at, images, images_at) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}

$have = 0;

foreach ( array( 10000, 50000, 150000 ) as $n ) {
	r217_fill( $table, $have, $n );
	$have = $n;

	$t0 = hrtime( true );
	$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . Media_Queue::rank_sql() . ' WHERE images IS NOT NULL AND %d = %d', 1, 1 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the schema 28 upgrade's update.
	$upgrade = round( ( hrtime( true ) - $t0 ) / 1e6 );
	$wpdb->query( "ANALYZE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	$now  = time();
	$old  = $wpdb->prepare( "SELECT supplier, sku, product_id, images FROM {$table} WHERE images_at IS NOT NULL AND images_at <= %d AND product_id > 0 ORDER BY images LIKE '%%\"stage\":\"featured\"%%' DESC, images_at DESC LIMIT 40", $now ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$rank = static function () use ( $wpdb, $table, $now ): int {
		$got = 0;

		foreach ( array( 0, 1, 2 ) as $r ) {
			$need = 40 - $got;

			if ( $need < 1 ) {
				break;
			}

			$got += count( (array) $wpdb->get_results( $wpdb->prepare( "SELECT supplier, sku, product_id, images FROM {$table} WHERE images_rank = %d AND images_at <= %d AND product_id > 0 ORDER BY images_at LIMIT %d", $r, $now, $need ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		return $got;
	};
	$due  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE images_at <= %d", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$zero = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE images_rank = 0 AND images_at <= %d", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	$ms_old  = r217_ms( static fn() => $wpdb->get_results( $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$ms_new  = r217_ms( $rank );
	$ms_pub  = r217_ms( static fn() => Media_Queue::publishing() );
	$plan    = $wpdb->get_row( 'EXPLAIN ' . $old, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$plan_n  = $wpdb->get_row( $wpdb->prepare( "EXPLAIN SELECT supplier, sku FROM {$table} WHERE images_rank = %d AND images_at <= %d AND product_id > 0 ORDER BY images_at LIMIT 40", 0, $now ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	r10_check(
		$ms_new <= $ms_old,
		sprintf( 'red fotografija %s redaka: novi upit po rangu nije sporiji od starog', number_format( $n, 0, ',', '.' ) ),
		sprintf(
			'%d dospjelih, %d čeka objavu; stari %s ms (%s, %s), novi 3 čitanja %s ms (%s, %s), publishing() %s ms, nadogradnja ranga %d ms',
			$due,
			$zero,
			$ms_old,
			(string) ( $plan['key'] ?? '-' ),
			(string) ( $plan['Extra'] ?? '' ),
			$ms_new,
			(string) ( $plan_n['key'] ?? '-' ),
			(string) ( $plan_n['Extra'] ?? '' ),
			$ms_pub,
			$upgrade
		)
	);
}

$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier = %s", R217_M ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

r10_summary();
