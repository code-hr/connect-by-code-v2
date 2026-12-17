<?php
/**
 * Runs the P3 scenario on the local hub inside the shop: its own tables (prefix wp_cbctest_), a test
 * license (faked HTTP, test key pair), supplier addresses rewritten to the fixture server on 127.0.0.1 and
 * the ALSO sFTP to the local test server. Jobs run here through Action Scheduler; while the test runs a
 * held claim keeps the shop's other queue runners away (the claim and its placeholder go at the end).
 *
 * Catalog files go to the test's own private folder (CBC_PRIVATE_DIR), never to the shop's.
 *
 *   wp eval-file local-side.php OUT.json INPUTS.json FIXPORT SFTP_KEY_LINE PRIVATE_DIR HUB_SETTINGS.json
 *
 * HUB_SETTINGS.json: the fields the Hub's side saved per supplier; the local side saves the same.
 */

use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Schema;

require __DIR__ . '/scenario.php';
require dirname( __DIR__ ) . '/p2/local-env.php';
require __DIR__ . '/local-net.php';

[ $out, $inputs, $fix ] = $args;

cbc_p3_private( (string) $args[4] );

if ( '' !== (string) ( $args[3] ?? '' ) ) {
	define( 'CBC_ALSO_SFTP', $args[3] );
}

cbc_p2_license( 'business' );
cbc_p3_net( (int) $fix );
$hold = cbc_p3_hold();
cbc_p2_tables( true );
$shop_posts = array();

try {
	$env = array(
		'input' => json_decode( (string) file_get_contents( $inputs ), true ),
		'call'  => static function ( string $method, string $path, ?array $body ): array {
			$answer = Hub_Client::request( $method, $path, $body );

			return is_wp_error( $answer ) ? array( 'error' => array( (int) ( $answer->get_error_data()['status'] ?? 0 ), $answer->get_error_code(), $answer->get_error_message() ) ) : $answer;
		},
		'image' => static function ( string $path ): array {
			$file   = wp_tempnam( 'cbc-p3' );
			$answer = Hub_Client::download_many( array( array( $path, $file ) ), 30, 0 )[0];
			$result = true === $answer ? array( 'ok', md5_file( $file ) ) : array( 'error' => array( (int) ( $answer->get_error_data()['status'] ?? 0 ), $answer->get_error_code(), $answer->get_error_message() ) );

			is_file( $file ) && unlink( $file );

			return $result;
		},
		'drain' => 'cbc_p3_drain',
		'settings' => static function ( string $supplier, array $fields ) use ( $args ): array {
			$hub = json_decode( (string) file_get_contents( (string) ( $args[5] ?? '' ) ), true );

			if ( ! is_array( $hub ) || ! isset( $hub[ $supplier ] ) ) {
				throw new RuntimeException( 'P3: nema postavki Huba za ' . $supplier );
			}

			return (array) $hub[ $supplier ];
		},
		// The chosen products as the shop's own, with this supplier's content (owner, not locked, not prices
		// only), in the isolated WordPress: a product post and a link row in the test's copy of cbc_products.
		'shop'     => static function ( string $supplier, array $categories ) use ( &$shop_posts ): void {
			global $wpdb;

			$links = Schema::products();
			$wpdb->query( "CREATE TABLE IF NOT EXISTS {$links} LIKE {$wpdb->base_prefix}cbc_products" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test table.

			[ $where, $params ] = Store::selection( (int) Connections::find( $supplier )['id'], $categories );

			foreach ( Db::column( "SELECT sku FROM {catalog_products} WHERE {$where}", $params ) as $sku ) {
				$post = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'P3 ' . $sku ) );
				$shop_posts[] = $post;
				$wpdb->insert( $links, array( 'supplier' => $supplier, 'sku' => (string) $sku, 'product_id' => $post, 'owner' => 1 ) );
			}
		},
	);

	file_put_contents( $out, wp_json_encode( cbc_p3_scenario( $env ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
} finally {
	global $wpdb;

	foreach ( $shop_posts as $post ) {
		wp_delete_post( (int) $post, true );
	}

	$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::products() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the test's own copy (test prefix).
	cbc_p3_remove_jobs();
	cbc_p2_tables( false );
	cbc_p3_release( $hold );
}
