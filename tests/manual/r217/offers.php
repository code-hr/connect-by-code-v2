<?php
/**
 * 2.1.7 final: offers without confirmed stock, in the isolated WordPress of korak-r217a.sh. Stock not mapped
 * or not known is no stock knowledge for every supplier: such an offer never wins over confirmed stock, and
 * it neither hides nor publishes a product the shop has.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Schema;
use ConnectByCode\Settings\Settings;

require dirname( __DIR__ ) . '/r15/lib.php';
global $wpdb;

r10_feeds();

$r217_rules                  = (array) get_option( 'cbc_settings', array() );
$r217_rules['skip_no_image'] = false;
$r217_rules['skip_no_stock'] = false;
$r217_rules['ean_rule']      = Offers::CHEAPEST;
update_option( 'cbc_settings', $r217_rules );
Settings::reread();

const R217_U = 'c0000217a'; // Stock not mapped.
const R217_Q = 'r217-q';    // Pieces mapped (Količina zalihe); a connection row with its mapping only.

// --- 1. The rule alone: unknown (NULL) is never confirmed stock, for any supplier. ---
$offer = static fn( string $supplier, ?int $in, ?int $pieces, float $cost, int $request = 0 ): object => (object) array( 'supplier' => $supplier, 'sku' => 'S-' . $supplier, 'in_stock' => $in, 'stock' => $pieces, 'cost' => $cost, 'on_request' => $request, 'winner' => 0 );
$pick  = static fn( array $offers, string $rule ): string => (string) Offers::pick( $offers, $rule )->supplier;
$cheap = Offers::CHEAPEST;
r10_check(
	'q' === $pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 1, 4, 50 ) ), $cheap )
	&& 'q' === $pick( array( $offer( 'msan', null, null, 10 ), $offer( 'q', 1, null, 50 ) ), $cheap )
	&& 'q' === $pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 1, 4, 5 ) ), Offers::DEAREST )
	&& 'q' === $pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 1, 2, 50 ) ), Offers::MOST_STOCK )
	&& 'q' === $pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 0, 0, 50, 1 ) ), $cheap )
	&& ! Offers::in_stock( $offer( 'msan', null, null, 1 ) ) && ! Offers::in_stock( $offer( 'u', null, null, 1 ) ),
	'nemapirana i nepoznata zaliha nikad ne pobjeđuje potvrđenu zalihu (najjeftinija, najskuplja, najveća zaliha, na upit), ni MSAN',
	$pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 1, 4, 50 ) ), $cheap )
);
r10_check(
	'u' === $pick( array( $offer( 'u', null, null, 10 ), $offer( 'q', 0, 0, 50 ) ), $cheap ) && 'q' === $pick( array( $offer( 'u', null, null, 60 ), $offer( 'q', 0, 0, 50 ) ), $cheap ),
	'bez ijedne potvrđene zalihe odlučuje cijena (nepoznato i potvrđeno „nema” su jednaki)'
);

// --- 2. A product of two suppliers in the shop: U without stock mapping, Q with confirmed pieces. ---
r10_csv( 'u.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield r10_row( 'OF', $i );
	}
} )() );
r10_connect( R217_U, 'R217 bez zalihe', 'u.csv', '', array( 'Odabrano' ) );
$stored = (array) json_decode( (string) ConnectByCode\Hub\Connections::find( R217_U )['settings'], true );
r10_call( 'POST', '/v1/connections/' . R217_U . '/settings', array( 'categories' => (array) $stored['categories'], 'fields' => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => '' ), 'intake' => Settings::intake() ) );
Feed::forget_keeps();
r10_jobs();
Db::run( "INSERT INTO {connections} (supplier, credentials, status, settings, created_at) VALUES (?, '', 'failed', ?, UTC_TIMESTAMP())", array( R217_Q, (string) wp_json_encode( array( 'fields' => array( 'kolicina' => 'stock_quantity' ) ) ) ) );
Feed::forget_keeps();

$links = r15_links( R217_U );
$id    = (int) $links['OF-00001'];
$wpdb->update( Schema::products(), array( 'in_stock' => null, 'stock' => null, 'on_request' => null, 'cost' => 10, 'winner' => 1, 'owner' => 1 ), array( 'supplier' => R217_U, 'sku' => 'OF-00001' ) ); // phpcs:ignore WordPress.DB
$wpdb->insert( Schema::products(), array( 'supplier' => R217_Q, 'sku' => 'Q-00001', 'product_id' => $id, 'cost' => 50, 'stock' => 4, 'in_stock' => 1, 'on_request' => 0, 'owner' => 0, 'winner' => 0, 'hidden' => '', 'hidden_status' => '' ) ); // phpcs:ignore WordPress.DB

$state = static function () use ( $id, $wpdb ): array {
	clean_post_cache( $id );
	wp_cache_flush();
	$p = wc_get_product( $id );

	return array(
		(string) $wpdb->get_var( $wpdb->prepare( 'SELECT supplier FROM ' . Schema::products() . ' WHERE product_id = %d AND winner = 1', $id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$p->get_status(),
		$p->get_stock_status(),
		$p->get_manage_stock() ? $p->get_stock_quantity() : null,
	);
};
$settle = static function () use ( $id ): void {
	( new Product_Writer( R217_U ) )->settle( $id );
};

// Q has 4 pieces, dearer; U says nothing about stock: Q wins, its pieces are written.
$settle();
$s = $state();
r10_check( R217_Q === $s[0] && 'publish' === $s[1] && 'instock' === $s[2] && 4 === $s[3], 'više ponuda: potvrđena količina (4, skuplja) pobjeđuje ponudu bez mapirane zalihe; komadi upisani', wp_json_encode( $s ) );

// Q confirms none: price decides, U wins, and U writes no stock: the product keeps what it has, stays published.
$wpdb->update( Schema::products(), array( 'in_stock' => 0, 'stock' => 0 ), array( 'supplier' => R217_Q, 'sku' => 'Q-00001' ) ); // phpcs:ignore WordPress.DB
$p = wc_get_product( $id );
$p->set_stock_quantity( 4 );
$p->save();
$settle();
$s = $state();
r10_check( R217_U === $s[0] && 'publish' === $s[1] && 4 === $s[3], 'bez potvrđene zalihe pobjeđuje cijena; pobjednik bez mapirane zalihe ne upisuje zalihu i ne skriva objavljeni proizvod', wp_json_encode( $s ) );

// Hidden earlier for no stock, U still wins without stock knowledge: it stays hidden (not published by it).
wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::SOLD_OUT, 'hidden_status' => 'publish' ), array( 'supplier' => R217_U, 'sku' => 'OF-00001' ) ); // phpcs:ignore WordPress.DB
$wpdb->update( Schema::products(), array( 'hidden' => Product_Writer::SOLD_OUT, 'hidden_status' => 'publish' ), array( 'supplier' => R217_Q, 'sku' => 'Q-00001' ) ); // phpcs:ignore WordPress.DB
$settle();
$s = $state();
r10_check( R217_U === $s[0] && 'draft' === $s[1], 'skriven zbog zalihe ostaje skriven dok pobjednik nema mapiranu zalihu (nedostatak mapiranja ne objavljuje)', wp_json_encode( $s ) );

// Q confirms 3 pieces again: Q wins over U (cheaper, no stock mapping) and the product is published again.
$wpdb->update( Schema::products(), array( 'in_stock' => 1, 'stock' => 3 ), array( 'supplier' => R217_Q, 'sku' => 'Q-00001' ) ); // phpcs:ignore WordPress.DB
$settle();
$s = $state();
r10_check( R217_Q === $s[0] && 'publish' === $s[1] && 'instock' === $s[2] && 3 === $s[3], 'potvrđena zaliha se vraća: pobjeđuje i ponovno objavljuje proizvod (3 kom)', wp_json_encode( $s ) );

// A status supplier without a known state (the stock destinations, NULL on the link) is the same as not mapped.
$wpdb->update( Schema::products(), array( 'in_stock' => null, 'stock' => null ), array( 'supplier' => R217_Q, 'sku' => 'Q-00001' ) ); // phpcs:ignore WordPress.DB
$wpdb->update( Schema::products(), array( 'cost' => 60 ), array( 'supplier' => R217_U, 'sku' => 'OF-00001' ) ); // phpcs:ignore WordPress.DB
$settle();
$s = $state();
r10_check( R217_Q === $s[0] && 'publish' === $s[1] && 3 === $s[3], 'obje ponude bez poznate zalihe: odlučuje cijena; proizvod zadržava objavu i količinu (3)', wp_json_encode( $s ) );

$wpdb->delete( Schema::products(), array( 'supplier' => R217_Q ) ); // phpcs:ignore WordPress.DB
Db::run( 'DELETE FROM {connections} WHERE supplier = ?', array( R217_Q ) );
Feed::forget_keeps();

r10_summary();
