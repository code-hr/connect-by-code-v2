<?php
/**
 * R17: the photo lookup index (schema 23) on an existing large shop. Runs only in the isolated WordPress of
 * korak-r17.sh. Phases (argument): seed N (N photos of the plugin as they were before 23: attachments with
 * source URL and SHA-256 meta plus the usual attachment meta, no index rows, schema 22), upgrade (the
 * request that upgrades: time of Schema::install()), run (one background run of the build), lookup,
 * check (index complete and equal to the meta).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Images\Product_Media;
use ConnectByCode\Import\Schema;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r17' );

require __DIR__ . '/../r10/lib.php';

global $wpdb;

$phase = (string) ( $args[0] ?? '' );
$meta  = static fn () => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", Product_Media::SOURCE, Product_Media::SHA ) );
$index = static fn () => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::media() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$url   = static fn ( int $n ) => 'https://img-r17.cbc-r10.invalid/p' . $n . '.jpg';

if ( 'seed' === $phase ) {
	$n     = (int) ( $args[1] ?? 200000 );
	$start = microtime( true );
	$wpdb->query( 'SET SESSION cte_max_recursion_depth = 10000000' );
	$top = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}" );
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$wpdb->posts} (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, post_type, post_mime_type)
			WITH RECURSIVE s (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < %d)
			SELECT %d + n, 1, NOW(), UTC_TIMESTAMP(), '', CONCAT('p', n), '', 'inherit', 'open', 'closed', CONCAT('p', n), '', '', NOW(), UTC_TIMESTAMP(), '', 0, CONCAT('http://cbc-sandbox.invalid/p', n, '.jpg'), 'attachment', 'image/jpeg' FROM s",
			$n,
			$top
		)
	);

	foreach ( array( '_wp_attached_file' => "CONCAT('2026/12/p', ID - %d, '.jpg')", '_wp_attachment_metadata' => "'a:0:{}'", Product_Media::SOURCE => "CONCAT('https://img-r17.cbc-r10.invalid/p', ID - %d, '.jpg')", Product_Media::SHA => 'SHA2(ID - %d, 256)', '_cbc_checked' => 'UNIX_TIMESTAMP()' ) as $key => $value ) {
		$sql = str_replace( '%d', (string) $top, $value );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, %s, {$sql} FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'attachment'", $key, $top ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	$wpdb->query( 'DELETE FROM ' . Schema::media() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	delete_option( 'cbc_media_index' );
	update_option( 'cbc_db_version', 22 );
	printf( "INFO  trgovina: %d fotografija Connecta (%d redaka mete za indeks, %d redaka postmeta ukupno), %.1f s\n", $n, $meta(), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ), microtime( true ) - $start );
	r10_check( 2 * $n <= $meta() && 0 === $index(), 'polazno stanje: shema 22, prazan indeks', $meta() . ' / ' . $index() );
}

if ( 'upgrade' === $phase ) {
	$start = microtime( true );
	Schema::install();
	$took = microtime( true ) - $start;
	$todo = get_option( 'cbc_media_index', false );
	r10_check( $took < 2 && is_array( $todo ) && 23 === (int) get_option( 'cbc_db_version' ), 'nadogradnja u zahtjevu ne gradi indeks (samo tablica i oznaka posla)', sprintf( '%.2f s', $took ) );
	Product_Media::index_soon();
	r10_check( (bool) as_has_scheduled_action( Product_Media::INDEX_HOOK, array(), 'connect-by-code' ), 'izgradnja je pozadinski posao grupe connect-by-code' );
}

if ( 'lookup' === $phase ) {
	$done  = ! is_array( get_option( 'cbc_media_index', false ) );
	$start = microtime( true );
	$found = Product_Media::locate( $url( 7 ) );
	$miss  = Product_Media::locate( $url( -1 ) );
	$ms    = 1000 * ( microtime( true ) - $start ) / 2;
	$want  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Product_Media::SOURCE, $url( 7 ) ) );
	r10_check( $found === $want && $found > 0 && 0 === $miss, 'pretraga ' . ( $done ? 'nakon izgradnje (indeks)' : 'tijekom izgradnje (postmeta kao prije)' ) . ': isti privitak', sprintf( '%.1f ms po pretrazi', $ms ) );
	echo 'LOOKUP_MS ' . round( $ms, 2 ) . "\n";
}

if ( 'run' === $phase ) {
	$start = microtime( true );
	$slow  = 0.0;
	add_filter(
		'query',
		static function ( $q ) use ( &$slow ) {
			static $t = null;

			if ( null !== $t ) {
				$slow = max( $slow, microtime( true ) - $t );
			}

			$t = str_contains( (string) $q, 'cbc_media_keys' ) && str_starts_with( (string) $q, 'INSERT IGNORE' ) ? microtime( true ) : null;

			return $q;
		}
	);
	// R17_PAUSE: 0.2 s after every batch, so a kill lands mid build and the 10 s budget of a run shows.
	if ( getenv( 'R17_PAUSE' ) ) {
		add_action(
			'updated_option',
			static function ( $option ) {
				if ( 'cbc_media_index' === $option ) {
					usleep( 200000 );
				}
			}
		);
	}

	Product_Media::reindex();
	$state = get_option( 'cbc_media_index', false );
	printf( "RUN %.2f %s %d\n", microtime( true ) - $start, is_array( $state ) ? 'nastavak' : 'gotovo', $index() );
}

if ( 'explain' === $phase ) {
	$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT attachment_id FROM ' . Schema::media() . ' WHERE kind = 1 AND hash = %s', md5( $url( 7 ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$sql = $wpdb->prepare( "EXPLAIN SELECT post_id FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ') AND meta_key = %s AND meta_value = %s ORDER BY meta_id DESC LIMIT 1', Product_Media::SOURCE, $url( 7 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	foreach ( $wpdb->get_results( $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		echo 'INFO  plan ' . wp_json_encode( $row ) . "\n";
	}
}

if ( 'state' === $phase ) {
	$todo = get_option( 'cbc_media_index', false );
	printf( "STATE %s %d\n", is_array( $todo ) ? 'nastavak' : 'gotovo', $index() );
}

if ( 'again' === $phase ) {
	// A second build over a complete index (the upgrade run again): the same rows, timed without slowing.
	$before = $index();
	Product_Media::rebuild();
	$start = microtime( true );
	Product_Media::reindex();
	$took = microtime( true ) - $start;
	r10_check( $before === $index() && false === get_option( 'cbc_media_index', false ), 'ponovljena izgradnja: isti redovi, bez duplikata', sprintf( '%d redaka, %.1f s bez usporavanja', $index(), $took ) );
}

if ( 'check' === $phase ) {
	$distinct = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM (SELECT DISTINCT meta_key, MD5(meta_value), post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND meta_value <> '') k", Product_Media::SOURCE, Product_Media::SHA ) );
	r10_check( $distinct === $index() && false === get_option( 'cbc_media_index', false ), 'indeks potpun i jednak meti (bez duplikata nakon prekida)', $index() . ' / ' . $distinct );
	r10_check( ! as_has_scheduled_action( Product_Media::INDEX_HOOK, array(), 'connect-by-code' ) || ! is_array( get_option( 'cbc_media_index', false ) ), 'nakon izgradnje nema novih poslova' );
}

echo "SUMMARY\n";
