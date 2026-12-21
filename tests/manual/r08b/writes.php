<?php
/**
 * R08b writes in the sandbox: a variation keeps a newer price list against an older catalog, a variation
 * saved before its link row is linked again (same WooCommerce ID, no duplicate), a configuration saved
 * during one product's write (that product is written again), and the repricer, restock and withdrawal
 * jobs with a configuration saved during a row; the shared row guard of all jobs (also the EAN merge).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Config;
use ConnectByCode\Import\Config_Changed;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Restock;
use ConnectByCode\Import\Withdrawal;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );
r10_feeds();
Settings::save( array( 'stock_mode' => 'quantity', 'skip_no_image' => false, 'skip_no_stock' => false ) );
wp_mkdir_p( R10_FEEDS );

const R08B_W = 'c00000811';
const R08B_X = 'c00000812';

global $wpdb;

// ------------------------------------------------- variations: offer_at and a write stopped before its link

$rows = array();

for ( $g = 1; $g <= 5; $g++ ) {
	$rows[] = array( 'sifra' => "W08-{$g}", 'naziv' => "Majica {$g}", 'grupa' => 'Odjeća', 'vpc' => '20', 'kolicina' => '5', 'roditelj' => '', 'boja' => '' );

	foreach ( array( 'Crvena', 'Plava', 'Zelena' ) as $color ) {
		$rows[] = array( 'sifra' => "W08-{$g}-{$color}", 'naziv' => "Majica {$g} {$color}", 'grupa' => 'Odjeća', 'vpc' => (string) ( 20 + $g ), 'kolicina' => '3', 'roditelj' => "W08-{$g}", 'boja' => $color );
	}
}

r10_csv( 'w.csv', $rows );

// The variation W08-4-Zelena is saved, then its write stops before the link row (a dying process).
$broke = static function ( $id ): void {
	if ( 'W08-4-Zelena' === get_post_meta( $id, '_sku', true ) ) {
		throw new RuntimeException( 'R08b: write stopped after the save' );
	}
};
add_action( 'woocommerce_new_product_variation', $broke );
$answer = r10_connect( R08B_W, 'R08b varijacije', 'w.csv', '', null, array(), array( 'variations' => array( 'parent' => 'roditelj', 'attributes' => array( 'boja' => '' ) ) ) );
remove_action( 'woocommerce_new_product_variation', $broke );

$orphan = (int) wc_get_product_id_by_sku( 'W08-4-Zelena' );
$link   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = 'W08-4-Zelena'", R08B_W ) );
$all    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'W08-%'" );
r10_check( ! isset( $answer['error'] ) && $orphan > 0 && $link === $orphan && 20 === $all && R08B_W . '|W08-4-Zelena' === get_post_meta( $orphan, Product_Writer::ORIGIN, true ), 'varijacija: spremljena prije retka veze nosi izvor i isti uvoz je ponovno povezuje', "ID {$orphan}, veza {$link}, proizvoda {$all}" );

// A process that died before the link row: the row is gone, the next change links the same product again.
$wpdb->delete( $wpdb->prefix . 'cbc_products', array( 'supplier' => R08B_W, 'sku' => 'W08-4-Zelena' ) );
$rows[15]['vpc'] = '44';
r10_csv( 'w.csv', $rows );
r10_refresh( R08B_W );
r10_sync( R08B_W );
$now   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = 'W08-4-Zelena'", R08B_W ) );
$twice = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT sku FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'W08-%' GROUP BY sku HAVING COUNT(*) > 1 ) d" );
$all   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'W08-%'" );
r10_check( $now === $orphan && 0 === $twice && 20 === $all, 'varijacija: nastavak preuzima isti WooCommerce ID, bez duplikata', "ID {$now} (bio {$orphan}), proizvoda {$all}, dvostrukih {$twice}" );

// A newer price list stands on a variation; an older catalog item comes after it.
$sku    = 'W08-2-Plava';
$item   = r08b_item( R08B_W, $sku );
$writer = new Product_Writer( R08B_W );
$newer  = (int) $item['offer_at'] + 1000000;
$offer  = $writer->offer(
	array(
		'sku'      => $sku,
		'fields'   => array( 'regular_price' => '55' ),
		'stock'    => array( 'quantity' => 9, 'in_stock' => true, 'on_request' => false ),
		'offer_at' => $newer,
	)
);
$v      = r08_product( R08B_W, $sku );
$price  = null === $v ? '' : $v->get_regular_price();

$old                          = $item;
$old['fields']                = (array) $old['fields'];
$old['fields']['regular_price'] = '21';
$old['fields']['description'] = 'R08b starija stavka kataloga';
$old['stock']                 = array( 'quantity' => 1, 'in_stock' => true, 'on_request' => false );
$written                      = $writer->write( $old );
$v                            = r08_product( R08B_W, $sku );
$at                           = (int) $wpdb->get_var( $wpdb->prepare( "SELECT offer_at FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R08B_W, $sku ) );
r10_check(
	Product_Writer::UPDATED === $offer && Product_Writer::UPDATED === $written && null !== $v && $price === $v->get_regular_price() && 9 === (int) $v->get_stock_quantity() && 'R08b starija stavka kataloga' === $v->get_description() && $at === $newer,
	'varijacija: stariji katalog upisuje sadržaj, cijena, zaliha i offer_at novijeg cjenika ostaju',
	sprintf( 'cijena %s → %s, zaliha %d, opis %s, offer_at %s', $price, null === $v ? '-' : $v->get_regular_price(), null === $v ? -1 : (int) $v->get_stock_quantity(), null === $v ? '-' : $v->get_description(), $at === $newer ? 'noviji' : $at )
);

$again = $writer->offer(
	array(
		'sku'      => $sku,
		'fields'   => array( 'regular_price' => '21' ),
		'stock'    => array( 'quantity' => 1, 'in_stock' => true, 'on_request' => false ),
		'offer_at' => (int) $item['offer_at'],
	)
);
r10_check( Product_Writer::UNCHANGED === $again && $price === r08_product( R08B_W, $sku )->get_regular_price(), 'varijacija: stariji cjenik ne prepisuje noviji', $again );

// ------------------------------------------------- 2.1.4: a variation marked "samo cijene i zaliha"

$sku  = 'W08-3-Crvena';
$v    = r08_product( R08B_W, $sku );
$was  = null === $v ? array() : array( $v->get_name(), $v->get_description(), (int) $v->get_image_id(), $v->get_regular_price() );
$hash = (string) $wpdb->get_var( $wpdb->prepare( "SELECT hash FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R08B_W, $sku ) );
update_post_meta( (int) $v->get_id(), Product_Writer::PRICES_ONLY, 'yes' );
$item                          = r08b_item( R08B_W, $sku );
$item['fields']                = (array) $item['fields'];
$item['fields']['regular_price'] = '88';
$item['fields']['description'] = 'R08b novi opis koji ne smije stići';
$item['fields']['name']        = 'R08b novi naziv koji ne smije stići';
$item['stock']                 = array( 'quantity' => 7, 'in_stock' => true, 'on_request' => false );
$item['offer_at']              = (int) $item['offer_at'] + 2000000;
$writer                        = new Product_Writer( R08B_W );
$written                       = $writer->write( $item );
wp_cache_flush();
$v    = r08_product( R08B_W, $sku );
$now  = null === $v ? array() : array( $v->get_name(), $v->get_description(), (int) $v->get_image_id(), $v->get_regular_price() );
$hash2 = (string) $wpdb->get_var( $wpdb->prepare( "SELECT hash FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R08B_W, $sku ) );
r10_check(
	null !== $v && Product_Writer::UPDATED === $written && $was[0] === $now[0] && $was[1] === $now[1] && $was[2] === $now[2] && $was[3] !== $now[3] && 7 === (int) $v->get_stock_quantity() && $hash === $hash2,
	'2.1.4 varijacija „samo cijene i zaliha”: upisuje samo cijenu i zalihu; naziv, opis, slika i hash sadržaja ostaju',
	$written . ' ' . wp_json_encode( array( $was, $now, (int) ( $v ? $v->get_stock_quantity() : -1 ), $hash === $hash2 ) )
);
delete_post_meta( (int) $v->get_id(), Product_Writer::PRICES_ONLY );

// ------------------------------------------------- a setting saved during one product's write (import)

$items  = array();
$offers = array();

for ( $i = 1; $i <= 60; $i++ ) {
	$items[ $i ]  = array( 'sifra' => sprintf( 'X08-%05d', $i ), 'ean' => r08_ean( 20000 + $i ), 'slika' => '' ) + r08_item( $i );
	$offers[ $i ] = array( 'sifra' => sprintf( 'X08-%05d', $i ) ) + r08_offer( $i );
}

Margins::save( R08B_X, array( 'pricing' => array( 'margin' => 10 ) ) );
r08_files( 'x.csv', 'x-cijene.csv', $items, $offers, 60 );
$made = 0;
$cut  = static function () use ( &$made ): void {
	// Another request saves 80 % while the 20th product is being saved (after it read the margin).
	if ( 20 === ++$made ) {
		r08b_save(
			'cbc_margins',
			static function ( $all ) {
				$all[ R08B_X ]['pricing']['margin'] = 80.0;
				return $all;
			}
		);
	}
};
add_action( 'woocommerce_new_product', $cut );
$answer = r10_connect( R08B_X, 'R08b upis', 'x.csv', 'x-cijene.csv', null, array( 'opis' => 'description' ) );
remove_action( 'woocommerce_new_product', $cut );
$ratios = r08b_ratios( R08B_X );
$mid    = ( min( $ratios ) + max( $ratios ) ) / 2;
$old    = count( array_filter( $ratios, static fn ( $r ) => $r < $mid ) );
$twice  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT sku FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE 'X08-%' GROUP BY sku HAVING COUNT(*) > 1 ) d" );
r10_check( ! isset( $answer['error'] ) && 60 === count( $ratios ) && 19 === $old && 0 === $twice, 'upis: proizvod u upisu tijekom promjene ponovno je upisan s novom maržom', "sa starom maržom {$old} (prije promjene 19), dvostrukih {$twice}" );

// The admin save starts the repricer for the earlier ones.
Config::refresh();
Repricer::start();
r08b_hook( Repricer::HOOK );
$ratios = r08b_ratios( R08B_X );
$at80   = max( $ratios );
r10_check( $at80 / min( $ratios ) < 1.08 && $at80 > $mid, 'upis: nakon poslova svi proizvodi imaju najnoviju maržu', sprintf( 'omjer %.2f–%.2f', min( $ratios ), max( $ratios ) ) );

// ------------------------------------------------- repricer: a margin saved during a row

$seen = 0;
$cut  = static function () use ( &$seen ): void {
	if ( 10 === ++$seen ) {
		r08b_save(
			'cbc_margins',
			static function ( $all ) {
				$all[ R08B_X ]['pricing']['margin'] = 30.0;
				return $all;
			}
		);
	}
};
r08b_save(
	'cbc_margins',
	static function ( $all ) {
		$all[ R08B_X ]['pricing']['margin'] = 50.0;
		return $all;
	}
);
Config::refresh();
Repricer::start();
add_action( 'woocommerce_update_product', $cut );
r08b_hook( Repricer::HOOK );
remove_action( 'woocommerce_update_product', $cut );
$ratios = r08b_ratios( R08B_X );
$mid    = ( min( $ratios ) + max( $ratios ) ) / 2;
$at50   = count( array_filter( $ratios, static fn ( $r ) => $r > $mid ) );
r10_check( 9 === $at50 && 60 === count( $ratios ), 'cjenik marži: redak u upisu tijekom promjene ponovljen s novom maržom', "s prijašnjom maržom {$at50} (prije promjene 9)" );
Config::refresh();
Repricer::start();
r08b_hook( Repricer::HOOK );
$ratios = r08b_ratios( R08B_X );
r10_check( max( $ratios ) / min( $ratios ) < 1.08 && max( $ratios ) < $mid, 'cjenik marži: ponovno pokretanje (kao spremanje u administraciji) dovršava ranije', sprintf( 'omjer %.2f–%.2f', min( $ratios ), max( $ratios ) ) );

// ------------------------------------------------- restock: stock rules saved during a row

$backordered = static function (): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products c JOIN {$wpdb->postmeta} m ON m.post_id = c.product_id AND m.meta_key = '_backorders' AND m.meta_value = 'notify' WHERE c.supplier = %s", R08B_X ) );
};
// The supplier lists every product with 0 pieces, on request; the shop's "import products on request" (which
// lets them be ordered without pieces) is turned on during a row.
$r08b_rows = $wpdb->get_results( $wpdb->prepare( "SELECT sku, stock, in_stock, on_request FROM {$wpdb->prefix}cbc_products WHERE supplier = %s", R08B_X ), ARRAY_A ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cbc_products SET stock = 0, in_stock = 0, on_request = 1 WHERE supplier = %s", R08B_X ) ); // phpcs:ignore WordPress.DB
$r08b_on = static function ( bool $on ): callable {
	return static function () use ( $on ): void {
		r08b_save(
			'cbc_settings',
			static function ( $all ) use ( $on ) {
				$all['import_on_request'] = $on;
				return $all;
			}
		);
	};
};
$r08b_on( false )();
Config::refresh();
Restock::start();
$seen = 0;
$cut  = static function () use ( &$seen, $r08b_on ): void {
	if ( 10 === ++$seen ) {
		$r08b_on( true )();
	}
};
add_action( 'woocommerce_update_product', $cut );
r08b_hook( Restock::HOOK );
remove_action( 'woocommerce_update_product', $cut );
$first = $backordered();
Config::refresh();
Restock::start();
r08b_hook( Restock::HOOK );
r10_check( 51 === $first && 60 === $backordered(), 'zalihe: redak u upisu ponovljen s novim pravilom (uvoz artikala na upit), ponovno pokretanje dovršava ranije', "narudžba bez zalihe dopuštena {$first} → " . $backordered() . ' od 60' );

// Back as it was: the supplier's pieces, no products on request.
foreach ( $r08b_rows as $r08b_row ) {
	$wpdb->update( "{$wpdb->prefix}cbc_products", array( 'stock' => $r08b_row['stock'], 'in_stock' => $r08b_row['in_stock'], 'on_request' => $r08b_row['on_request'] ), array( 'supplier' => R08B_X, 'sku' => $r08b_row['sku'] ) ); // phpcs:ignore WordPress.DB
}
$r08b_on( false )();
Config::refresh();
Restock::start();
r08b_hook( Restock::HOOK );

// ------------------------------------------------- the row guard every job uses (restock, merge, withdrawal, repricer)

$calls  = 0;
$writer = null;
$result = Product_Writer::steady(
	R08B_X,
	$writer,
	static function ( Product_Writer $w ) use ( &$calls ): string {
		if ( 1 === ++$calls ) {
			r08b_save( 'cbc_settings', static fn ( $all ) => $all );
		}

		return 'gotovo';
	}
);
$moving = 0;

try {
	$writer = null;
	Product_Writer::steady(
		R08B_X,
		$writer,
		static function () use ( &$moving ): void {
			++$moving;
			r08b_save( 'cbc_settings', static fn ( $all ) => $all );
		}
	);
	$thrown = false;
} catch ( Config_Changed $e ) {
	$thrown = true;
}

r10_check( 'gotovo' === $result && 2 === $calls && $thrown && 5 === $moving, 'redak posla: promjena tijekom retka ponavlja ga s novim pisačem; stalne promjene zaustavljaju posao do sljedećeg koraka', "pokušaja {$calls}, stalne promjene {$moving}" );

// ------------------------------------------------- withdrawal: the paused rule saved during a row

Settings::save( array( 'paused' => Settings::DRAFT ) );
// 2.1.3: the paused rule is the plan's (a manual pause never withdraws).
ConnectByCode\License\License::save_paused( array( R08B_X => Slots::PLAN ) + ConnectByCode\License\License::paused() );
Withdrawal::start( R08B_X, Withdrawal::PAUSE );
$seen = 0;
$cut  = static function () use ( &$seen ): void {
	if ( 5 === ++$seen ) {
		r08b_save(
			'cbc_settings',
			static function ( $all ) {
				$all['paused'] = Settings::OUT;
				return $all;
			}
		);
	}
};
add_action( 'woocommerce_update_product', $cut );
r08b_hook( Withdrawal::HOOK );
remove_action( 'woocommerce_update_product', $cut );
$drafts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products c JOIN {$wpdb->posts} p ON p.ID = c.product_id WHERE c.supplier = %s AND p.post_status = 'draft'", R08B_X ) );
$out    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products c JOIN {$wpdb->posts} p ON p.ID = c.product_id JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_stock_status' WHERE c.supplier = %s AND p.post_status = 'publish' AND m.meta_value = 'outofstock'", R08B_X ) );
r10_check( 4 === $drafts && 56 === $out, 'pauza: redak u upisu tijekom promjene ponovljen s novim pravilom', "skica {$drafts}, nema na zalihi {$out}" );

r10_summary();
