<?php
/**
 * R08 interruption of a first import, in two processes: kill (an own supplier with 200 products is
 * connected, its import runs and the process dies with SIGKILL right after the 90th new product, before
 * its link row) and resume (the quarter-hour check finds the stalled import and
 * finishes it). Every SKU ends with one product and one link; nothing is created twice.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;

require __DIR__ . '/lib.php';

const R08_K = 'c00000806';

$mode = (string) ( $args[0] ?? '' );

/** Products with the supplier's SKU prefix, links, and SKUs with more than one product. */
$count = static function (): array {
	global $wpdb;

	return array(
		'products' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'K08-%'" ),
		'links'    => r08_linked( R08_K ),
		'double'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT sku FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'K08-%' GROUP BY sku HAVING COUNT(*) > 1 ) d" ),
	);
};

if ( 'kill' === $mode ) {
	$items = array();

	for ( $i = 1; $i <= 200; $i++ ) {
		$items[ $i ]          = r08_item( 3000 + $i );
		$items[ $i ]['sifra'] = sprintf( 'K08-%05d', $i );
		$items[ $i ]['slika'] = '';
	}

	r10_csv( 'k.csv', array_values( $items ) );
	r10_csv( 'k-cijene.csv', array_map( static fn ( $row ) => array( 'sifra' => $row['sifra'], 'vpc' => '30', 'kolicina' => '4' ), array_values( $items ) ) );

	$made = 0;
	add_action(
		'woocommerce_new_product',
		static function () use ( &$made ): void {
			if ( 90 === ++$made ) {
				echo "killed after 90 new products\n";
				posix_kill( getmypid(), 9 );
			}
		}
	);
	$answer = r10_connect( R08_K, 'R08 prekid', 'k.csv', 'k-cijene.csv', null, array( 'opis' => 'description' ) );
	echo 'not killed ' . wp_json_encode( $answer ) . "\n";
}

if ( 'resume' === $mode ) {
	$was   = $count();
	$state = Import::get( R08_K );
	r10_check( 'running' === ( $state['status'] ?? '' ) && 90 === $was['products'] && 89 === $was['links'], 'prekid: uvoz ostao u tijeku, 90 proizvoda, zadnji bez veze', wp_json_encode( $was ) . ' ' . ( $state['status'] ?? '-' ) );

	$state['updated_at'] = time() - Import::STALLED - 5;
	update_option( 'cbc_import_' . R08_K, $state, false );
	Sync::run();
	r10_imports();
	$now   = $count();
	$state = Import::get( R08_K );
	r10_check( 'done' === ( $state['status'] ?? '' ) && 200 === $now['products'] && 200 === $now['links'] && 0 === $now['double'], 'nastavak: 200 proizvoda, 200 veza, nijedan SKU dvaput', wp_json_encode( $now ) . ' ' . ( $state['status'] ?? '-' ) );
	r10_summary();
}
