<?php
/**
 * R09 setup in the sandbox: a signed test license, two connected suppliers sharing one EAN, the shop's
 * choice and the first full import, run through the import's own queued steps.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );

// Quantities, not only a status: the stock checks need numbers. Nothing else differs from the defaults.
Settings::save(
	array(
		'stock_mode'    => 'quantity',
		'skip_no_image' => false,
		'skip_no_stock' => false,
		'out_of_stock'  => Settings::LEAVE,
	)
);

$catalogs = array(
	'microline' => array(),
	'asbis'     => array(),
);

for ( $i = 1; $i <= 20; $i++ ) {
	$catalogs['microline'][] = r09_product( sprintf( 'R09-%03d', $i ), 100.0 + $i, 10 + $i, (string) ( 2000000000000 + $i ) );
}

// The same product (EAN of R09-001) at the second supplier, dearer: microline wins.
$catalogs['asbis'][] = r09_product( 'R09-A01', 150.0, 5, '2000000000001' );

foreach ( $catalogs as $supplier => $products ) {
	Db::run( "INSERT INTO {connections} (supplier, credentials, status, check_token, checked_at, created_at, configured_at) VALUES (?, '', 'connected', 'r09r09r09r09r09r', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())", array( $supplier ) );
	$id = r09_connection( $supplier );
	Db::run( "INSERT INTO {catalogs} (connection_id, status) VALUES (?, 'ready')", array( $id ) );

	r09_catalog( $id, $products );

	// The merged keys as stored before 2.1.8, saved again unchanged; the quantity is mapped by this save,
	// so its stock is worked out as on a first mapping (Stock_Recompute).
	Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( (string) wp_json_encode( array( 'fields' => array( 'name' => 'name', 'price' => 'regular_price' ) ) ), $id ) );

	$saved = Hub_Client::request(
		'POST',
		'/v1/connections/' . $supplier . '/settings',
		array(
			'categories' => array( '11' ),
			'fields'     => array(
				'name'  => 'name',
				'price' => 'regular_price',
				'stock' => 'stock_quantity',
			),
			'intake'     => Settings::intake(),
		),
		15
	);

	r09_check( ! is_wp_error( $saved ), 'odabir ' . $supplier . ' spremljen', is_wp_error( $saved ) ? $saved->get_error_message() : '' );

	Sources::save(
		$supplier,
		array(
			'label'              => strtoupper( $supplier ),
			'logo'               => '',
			'connection'         => 'connected',
			'products'           => count( $products ),
			'categories'         => 1,
			'catalog_categories' => 2,
			'saved_at'           => time(),
			'import_quantity'    => true,
		)
	);
}

// Mapping the quantity recomputes the local catalog's stock first (Stock_Recompute), as Action Scheduler runs it.
foreach ( as_get_scheduled_actions( array( 'hook' => 'cbc_hub_stock_rules', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 50 ), 'ids' ) as $r09_job ) {
	ActionScheduler::runner()->process_action( (int) $r09_job, 'r09' );
}

foreach ( array_keys( $catalogs ) as $supplier ) {
	Import::start( $supplier );
	$steps = r09_drain();
	$state = Import::get( $supplier );

	r09_check( 'done' === ( $state['status'] ?? '' ) && Import::since( $supplier ) > 0, 'prvi uvoz ' . $supplier, 'koraka ' . $steps . ', stanje ' . ( $state['status'] ?? '-' ) . ', stvoreno ' . ( $state['created'] ?? 0 ) . ', ' . ( $state['message'] ?? '' ) );
}

$microline = r09_product_id( 'microline', 'R09-001' );
$asbis     = r09_product_id( 'asbis', 'R09-A01' );

r09_check( $microline > 0 && $microline === $asbis, 'isti EAN kod dva dobavljača je jedan proizvod', $microline . ' / ' . $asbis );
r09_summary();
