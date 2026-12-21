<?php
/**
 * 2.1.7 phase D, after r217/unified.php in the same isolated WordPress (korak-r217a.sh): the stock rules
 * editor's data and its read-only preview.
 * - the catalog view gives the editor its fields, the supplier's recommended rules and the recompute state,
 *   through the shop's whitelist (Suppliers\Catalog::get()) too; the menu has both new destinations and the
 *   old "Zaliha" under its own name;
 * - the preview reads the stored catalog with the same Stock_Rules engine as the sync and changes nothing
 *   (settings, stock_at, rows, offers, rewrites, queued jobs);
 * - a preview cut short by its time budget says so; more than 300 distinct values say so;
 * - quantity against status: contradictions counted; expected changes of linked products;
 * - MICROLINE -1 is on order by the recommendation (the raw price list value, not the prepared column);
 * - status saved without rules while paused: the recommended rules, recomputed locally.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Api\Catalog as Api;
use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Targets;
use ConnectByCode\Suppliers\Catalog as Shop_Catalog;

require dirname( __DIR__ ) . '/r15/lib.php';
require __DIR__ . '/lib-stock.php';

r15_route(
	static function ( string $host, string $path, array $query ): array {
		return array( 'refused', '' );
	},
	static fn(): bool => false
);

$id = r10_id( 'microline' );

if ( $id <= 0 || null === Connections::find( 'microline' )['configured_at'] ) {
	r10_check( false, 'r217/editor.php traži stanje nakon r217/unified.php' );
	r10_summary();
	return;
}

$real        = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
$base        = array_merge( r15_restock_fields( (array) $real['fields'] ), array( 'image' => '', 'specs' => '' ) );
$recommended = Stock_Rules::recommended( 'microline' );
$chosen      = (array) ( json_decode( (string) Connections::find( 'microline' )['settings'], true )['categories'] ?? array() );

/** What the preview must not change. */
function r217d_snapshot( int $id ): array {
	global $wpdb;

	$conn = Connections::find( 'microline' );

	return array(
		'settings' => (string) $conn['settings'],
		'stock_at' => $conn['stock_at'],
		'rows'     => (string) Db::value( "SELECT SUM(CRC32(CONCAT_WS('|', sku, IFNULL(stock_state, 'n'), IFNULL(offer_hash, ''), IFNULL(offer_fields, ''), content_hash))) FROM {catalog_products} WHERE connection_id = ?", array( $id ) ),
		'cats'     => (string) Db::value( 'SELECT SUM(CRC32(CONCAT_WS(\'|\', category_id, available, requested))) FROM {catalog_categories} WHERE connection_id = ?', array( $id ) ),
		'options'  => array( get_option( 'cbc_rewrite_microline' ), get_option( 'cbc_rewrite_offers_microline' ), get_option( 'cbc_config_rev' ) ),
		'jobs'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status = 'pending'" ),
	);
}

/** Every active row by the same engine, for the totals the preview must give. */
function r217d_expect( int $id, array $config ): array {
	$out = array_fill_keys( array( 'instock', 'outofstock', 'onbackorder', 'keep' ), 0 );

	foreach ( Db::rows( 'SELECT sku, stock, availability, offer_fields, content FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( $id ) ) as $row ) {
		$offer   = json_decode( (string) ( $row['offer_fields'] ?? '' ), true );
		$content = json_decode( (string) $row['content'], true );
		$state   = Stock_Rules::state( $config, $row, is_array( $offer ) ? $offer : null, is_array( $content ) ? $content : array() );
		++$out[ array( 1 => 'instock', 0 => 'outofstock', 2 => 'onbackorder' )[ $state ] ?? 'keep' ];
	}

	return $out;
}

// --- 1. The editor's data. ---
$view   = r10_call( 'GET', '/v1/connections/microline/catalog' );
$shop   = Shop_Catalog::get( 'microline' );
$shop   = is_wp_error( $shop ) ? array() : $shop;
$keys   = array_column( (array) ( $view['stock']['fields'] ?? array() ), 'key' );
$menu   = array_column( Targets::menu(), 1, 0 );
$micro  = wp_json_encode( $recommended );
r10_check(
	is_array( $recommended ) && str_contains( $micro, '"onbackorder"' ) && str_contains( $micro, '"-1"' )
	&& Stock_Rules::clean( $recommended, array( 'stock' => array( r217_raw_key(), 'stock' ) ) ) === Stock_Rules::clean( (array) ( $view['stock']['recommended'] ?? array() ), array( 'stock' => array( r217_raw_key(), 'stock' ) ) )
	&& in_array( 'stock', $keys, true ) && array_key_exists( 'paused', (array) $view['stock'] ) && null === $view['stock']['recompute']
	&& is_array( $shop['stock']['recommended'] ?? null ) && array_key_exists( 'stock_rules', (array) ( $shop['settings'] ?? array() ) )
	&& null === Stock_Rules::recommended( 'custom-x' ),
	'podaci uređivača: polja, preporučena pravila MICROLINE (−1 po narudžbi), stanje preračuna; prolaze i kroz popis dopuštenih ključeva trgovine',
	wp_json_encode( array( count( $keys ), $view['stock']['recompute'] ?? 'x', isset( $shop['stock'] ) ) )
);
r10_check(
	isset( $menu['stock_quantity'], $menu['stock_status'] ) && ! isset( $menu['stock'] ) && 'Količina zalihe' === $menu['stock_quantity'] && 'Status zalihe' === $menu['stock_status'],
	'izbornik: samo Količina zalihe i Status zalihe; „Zaliha (dosadašnje ponašanje)” uklonjena',
	wp_json_encode( array( $menu['stock'] ?? null, $menu['stock_quantity'] ?? null, $menu['stock_status'] ?? null ) )
);

// --- 2. Read-only preview with the recommendation, -1 on order. ---
$minus = (string) Db::value( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND stock > 0 ORDER BY sku LIMIT 1', array( $id ) );
r217_put_stock( $id, $minus, -1 );
$status          = $base;
$status['stock'] = 'stock_status';
$before          = r217d_snapshot( $id );
$preview         = Api::stock_preview( 'microline', $status, $recommended, array() );
$after           = r217d_snapshot( $id );
$config          = Stock_Rules::from(
	array(
		'fields'      => $status,
		'stock_rules' => Stock_Rules::clean( $recommended, array( 'stock' => array( r217_raw_key(), 'stock' ) ) ),
	)
);
$expect          = r217d_expect( $id, $config );
$list            = array_column( (array) ( $preview['values']['stock']['list'] ?? array() ), 2, 0 );
r10_check(
	$before === $after && $preview['complete'] && $preview['scanned'] === $preview['total'] && $preview['total'] > 0
	&& $expect === $preview['totals'] && array_sum( $preview['totals'] ) === $preview['scanned']
	&& 'onbackorder' === ( $list['-1'] ?? '' ) && ( ! $preview['values']['stock']['limited'] || Api::PREVIEW_VALUES === count( $list ) ) && $preview['changes']['linked'] > 0,
	'pregled: isti Stock_Rules kao sinkronizacija (zbrojevi = pravila nad svim retcima), −1 po narudžbi, povezani proizvodi; ništa se ne mijenja',
	wp_json_encode( array( $before === $after, $preview['complete'], $preview['scanned'], $preview['total'], $preview['values']['stock']['limited'] ?? null, $preview['totals'], $list['-1'] ?? null, $preview['changes']['linked'] ) )
);

// --- 3. Cut short by time; more than 300 distinct values. ---
$short   = Api::stock_preview( 'microline', $status, $recommended, array(), 0.0 );
$price   = array(
	'groups'  => array(
		array(
			'result' => 'instock',
			'when'   => array( array( 'field' => 'price', 'op' => '>', 'value' => '0' ) ),
		),
	),
	'default' => 'outofstock',
);
$priced          = $base;
$priced['price'] = 'stock_status';
$wide            = Api::stock_preview( 'microline', $priced, $price, array() );
r10_check(
	! $short['complete'] && $short['scanned'] < $short['total'] && array_sum( $short['totals'] ) === $short['scanned']
	&& true === $wide['values']['price']['limited'] && Api::PREVIEW_VALUES === count( $wide['values']['price']['list'] ),
	'ograničenja su označena: djelomičan pregled (vrijeme) i više od 300 vrijednosti',
	wp_json_encode( array( $short['scanned'], $short['total'], count( $wide['values']['price']['list'] ?? array() ) ) )
);

// --- 4. Quantity against status: contradictions; an invalid rule is refused. ---
$both          = $base;
$both['stock'] = 'stock_quantity';
$both['price'] = 'stock_status';
$against       = Api::stock_preview( 'microline', $both, $price, array() );
$refused       = '';

try {
	$nope = array(
		'groups'  => array(
			array(
				'result' => 'instock',
				'when'   => array( array( 'field' => 'nope', 'op' => '>', 'value' => '1' ) ),
			),
		),
		'default' => 'keep',
	);
	Api::stock_preview( 'microline', $status, $nope, array() );
} catch ( ConnectByCode\Hub\Http_Error $error ) {
	$refused = $error->getMessage();
}

r10_check(
	$against['contradictions']['count'] > 0 && array() !== $against['contradictions']['examples'] && isset( $against['values']['stock'] ) && '' !== $refused,
	'količina i status: proturječja izbrojena (komadi odlučuju); pravilo s nepostojećim poljem se odbija',
	wp_json_encode( array( $against['contradictions']['count'], $refused ) )
);

// --- 5. Status saved without rules while paused: the recommendation, recomputed locally. ---
Db::run( 'UPDATE {connections} SET paused = 1 WHERE id = ?', array( $id ) );
r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $chosen, 'woo' => array(), 'fields' => $base ) );
$answer = r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => $chosen, 'woo' => array(), 'fields' => $status ) );
$conn   = Connections::find( 'microline' );
$saved  = (array) json_decode( (string) $conn['settings'], true );
$view   = r10_call( 'GET', '/v1/connections/microline/catalog' );
r10_jobs();
$state  = (string) Db::value( 'SELECT stock_state FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, $minus ) );
Db::run( 'UPDATE {connections} SET paused = 0 WHERE id = ?', array( $id ) );
r10_check(
	! isset( $answer['error'] ) && Stock_Rules::clean( $recommended, array( 'stock' => array( r217_raw_key(), 'stock' ) ) ) === $saved['stock_rules']
	&& null !== $conn['stock_at'] && true === ( $view['stock']['recompute']['paused'] ?? null ) && true === $view['stock']['paused']
	&& '2' === $state && null === Connections::find( 'microline' )['stock_at'],
	'spremanje dok je pauziran: preporučena pravila, lokalni preračun (stanje vidljivo), −1 po narudžbi',
	wp_json_encode( array( $answer['error'] ?? null, $view['stock']['recompute'] ?? null, $state ) )
);

r10_summary();
