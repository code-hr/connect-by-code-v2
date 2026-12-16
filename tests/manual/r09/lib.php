<?php
/**
 * R09 helpers. Runs only in the isolated WordPress of korak-r09.sh (tests/lib/wp-sandbox.sh): it refuses
 * any other site, because it creates products, orders and supplier links.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Offer_Writer;
use ConnectByCode\Hub\Catalog\Product_Writer as Hub_Writer;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Db;

if ( 'cbc-sandbox.invalid' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'wp' !== DB_NAME || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r09.' ) ) {
	echo "FAIL  R09 radi samo u izoliranom WordPressu (tests/lib/wp-sandbox.sh)\n";
	exit( 1 );
}

// Nothing leaves the sandbox; the shop owner is never mailed.
add_filter( 'pre_wp_mail', '__return_false' );

const R09_CATEGORIES = array(
	array( 'id' => '10', 'parent' => '', 'name' => 'Računala' ),
	array( 'id' => '11', 'parent' => '10', 'name' => 'Prijenosnici' ),
);

$GLOBALS['r09_ok']   = 0;
$GLOBALS['r09_fail'] = 0;

function r09_check( bool $ok, string $label, string $detail = '' ): void {
	++$GLOBALS[ $ok ? 'r09_ok' : 'r09_fail' ];
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
}

function r09_summary(): void {
	echo 'SUMMARY ok=' . (int) $GLOBALS['r09_ok'] . ' fail=' . (int) $GLOBALS['r09_fail'] . "\n";
}

/**
 * A catalog product as the hub's supplier code gives it.
 *
 * @return array<string, mixed>
 */
function r09_product( string $sku, float $price, int $stock, string $ean, string $name = '' ): array {
	return array(
		'sku'          => $sku,
		'name'         => '' !== $name ? $name : 'R09 ' . $sku,
		'brand'        => 'R09',
		'category'     => '11',
		'ean'          => $ean,
		'price'        => $price,
		'retail_price' => null,
		'stock'        => $stock,
		'availability' => $stock > 0 ? 1 : 0,
		'on_sale'      => false,
		'on_request'   => false,
		'content'      => array(
			'name'  => '' !== $name ? $name : 'R09 ' . $sku,
			'price' => $price,
			'stock' => $stock,
		),
	);
}

/** A catalog refresh of the connection, as the hub's catalog job writes it ($at: µs its files were read). */
function r09_catalog( int $id, array $products, int $at = 0 ): void {
	Catalogs::writing( $id, true );

	try {
		$seen   = gmdate( 'Y-m-d H:i:s' );
		$writer = new Hub_Writer( $id, $seen );

		if ( $at > 0 ) {
			$property = new ReflectionProperty( Hub_Writer::class, 'offer_at' );
			$property->setAccessible( true );
			$property->setValue( $writer, $at );
		}

		foreach ( $products as $product ) {
			$writer->add( $product );
		}

		$writer->finish();
		Store::finish( $id, $seen, R09_CATEGORIES );
	} finally {
		Catalogs::writing( $id, false );
	}
}

/**
 * A price list, as the hub's offers job writes it ($at: µs of its data; 0 = now): under the catalog's
 * write mark, so the shop's change feed sees it.
 *
 * @param array<string, array{0: float, 1: int}> $offers sku => [price, stock]
 */
function r09_prices( int $id, array $offers, int $at = 0, bool $done = true ): int {
	Catalogs::writing( $id, true );

	try {
		return r09_offers( $id, $offers, $at );
	} finally {
		// A catalog under way keeps its mark ($done false), as the offers job leaves it.
		Catalogs::writing( $id, false, $done );
	}
}

/** @param array<string, array{0: float, 1: int}> $offers */
function r09_offers( int $id, array $offers, int $at ): int {
	$writer = new Offer_Writer( $id );

	if ( $at > 0 ) {
		$property = new ReflectionProperty( Offer_Writer::class, 'offer_at' );
		$property->setAccessible( true );
		$property->setValue( $writer, $at );
	}

	foreach ( $offers as $sku => [ $price, $stock ] ) {
		$writer->set(
			(string) $sku,
			array(
				'price'        => $price,
				'retail_price' => null,
				'stock'        => $stock,
				'availability' => $stock > 0 ? 1 : 0,
				'on_sale'      => false,
				'on_request'   => false,
			)
		);
	}

	return $writer->finish();
}

function r09_connection( string $supplier ): int {
	return (int) Db::value( 'SELECT id FROM {connections} WHERE supplier = ?', array( $supplier ) );
}

/** Product id of the supplier's SKU, from the shop's links. */
function r09_product_id( string $supplier, string $sku ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", $supplier, $sku ) );
}

/**
 * Price and stock as the database holds them now (another process may have written them).
 *
 * @return array{price: string, stock: string, status: string, post: string}
 */
function r09_state( int $product ): array {
	global $wpdb;

	$meta = static fn ( string $key ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $product, $key ) );

	return array(
		'price'  => $meta( '_regular_price' ),
		'stock'  => $meta( '_stock' ),
		'status' => $meta( '_stock_status' ),
		'post'   => (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $product ) ),
	);
}

/** The product's name in the database (the process's post cache may hold an older one). */
function r09_title( int $product ): string {
	global $wpdb;

	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d", $product ) );
}

/** WooCommerce work counters: product objects loaded, saved, and stock writes. */
function r09_count(): void {
	$GLOBALS['r09_n'] = array(
		'load'  => 0,
		'save'  => 0,
		'stock' => 0,
	);

	add_filter(
		'woocommerce_product_class',
		static function ( $class ) {
			++$GLOBALS['r09_n']['load'];

			return $class;
		}
	);
	add_action( 'woocommerce_update_product', static function () { ++$GLOBALS['r09_n']['save']; } );
	add_action( 'woocommerce_new_product', static function () { ++$GLOBALS['r09_n']['save']; } );
	add_action( 'woocommerce_product_set_stock', static function () { ++$GLOBALS['r09_n']['stock']; } );
}

/** @return array{load: int, save: int, stock: int} The counters since the last reset, and resets them. */
function r09_counted(): array {
	$counted          = $GLOBALS['r09_n'];
	$GLOBALS['r09_n'] = array_fill_keys( array_keys( $counted ), 0 );

	return $counted;
}

function r09_counts( array $n ): string {
	return 'učitano ' . $n['load'] . ', spremljeno ' . $n['save'] . ', zaliha ' . $n['stock'];
}

/**
 * The supplier's queued import steps, oldest first.
 *
 * @return list<int>
 */
function r09_pending( string $supplier = '' ): array {
	$query = array(
		'hook'     => 'cbc_import',
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 50,
		'orderby'  => 'date',
		'order'    => 'ASC',
	);

	$ids = as_get_scheduled_actions( $query, 'ids' );

	if ( '' === $supplier ) {
		return array_map( 'intval', $ids );
	}

	return array_values(
		array_filter(
			array_map( 'intval', $ids ),
			static fn ( int $id ): bool => $supplier === ( ActionScheduler::store()->fetch_action( (string) $id )->get_args()['supplier'] ?? '' )
		)
	);
}

/**
 * Runs the queued import steps (only this plugin's import hook, as the queue runner would), until none is
 * left or $max steps ran. Steps scheduled for later run at once.
 */
function r09_drain( int $max = 200 ): int {
	$ran = 0;

	while ( $ran < $max ) {
		$ids = r09_pending();

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( $ids[0], 'r09' );
		++$ran;
	}

	return $ran;
}
