<?php
/**
 * 2.1.8 phase D: price destinations, in the isolated WordPress of korak-r217a.sh (R217_ONLY_PRICES). One own
 * supplier: Katalog (ProductCode, Naziv, Grupa, Nabavna) and Cijene (SKU, MPC, Akcija; price pass). The
 * purchase price with margins as before; the supplier's selling price as it is; VAT of the source price
 * with WooCommerce taxes off and on (two tax classes); a sale price written, ended, invalid, not below the
 * regular price; the shop's own sale and a sale the shop changed kept; the price source unavailable; an
 * invalid selling price; a new product without a selling price; saved mappings without price destinations.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Price_Way;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

$r22_rules                  = (array) get_option( 'cbc_settings', array() );
$r22_rules['skip_no_image'] = false;
$r22_rules['skip_no_stock'] = false;
update_option( 'cbc_settings', $r22_rules );
Settings::reread();

const R22 = 'c0000222b';

$code    = static fn ( int $i ): string => sprintf( 'P%03d', $i );
$creds   = static fn (): array => Connections::credentials( (array) Connections::find( R22 ) );
$row     = static fn ( string $sku ): array => (array) Db::row( 'SELECT * FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( R22 ), $sku ) );
$link    = static function ( string $sku ): array {
	global $wpdb;

	return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT cost, retail, sale, offer_hash FROM ' . Schema::products() . ' WHERE supplier = %s AND sku = %s', R22, $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
};
$product = static function ( string $sku ) {
	wp_cache_flush();

	return wc_get_product( r15_links( R22 )[ $sku ] ?? 0 );
};
$prices  = static fn ( string $sku ): array => ( static function ( $p ): array {
	return $p ? array( (string) $p->get_regular_price( 'edit' ), (string) $p->get_sale_price( 'edit' ), (string) $p->get_meta( Price_Way::APPLIED, true ) ) : array( 'none' );
} )( $product( $sku ) );
$reprice = static function (): void {
	Price_Way::forget();
	Repricer::start();

	for ( $guard = 0; $guard < 50; $guard++ ) {
		$ids = as_get_scheduled_actions( array( 'hook' => Repricer::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		r10_process( (int) $ids[0], 'cbc-r10' );
		r10_clear_caches();
	}
};
$offers  = static function (): void {
	Price_Way::forget();
	Queue::push( 'catalog_offers', array( 'connection' => r10_id( R22 ) ) );
	r15_stale( R22 );
	r10_jobs();
	r10_sync( R22 );
};

/** Catalog rows; $extra adds products 21 and 22 (new). */
$catalog = static function ( bool $extra = false ) use ( $code ): void {
	r10_csv( 'p-k.csv', ( static function () use ( $code, $extra ) {
		for ( $i = 1; $i <= ( $extra ? 22 : 20 ); $i++ ) {
			yield array(
				'ProductCode' => $code( $i ),
				'Naziv'       => 'Artikl ' . $i,
				'Grupa'       => 'Odabrano',
				'Nabavna'     => number_format( 50 + $i, 2, '.', '' ),
			);
		}
	} )() );
};
/** Price rows: MPC and Akcija per product, changed by $change( $i, $row ). */
$cjenik  = static function ( ?callable $change = null, bool $extra = false ) use ( $code ): void {
	r10_csv( 'p-c.csv', ( static function () use ( $code, $change, $extra ) {
		for ( $i = 1; $i <= ( $extra ? 22 : 20 ); $i++ ) {
			$one = array(
				'SKU'    => $code( $i ),
				'MPC'    => number_format( 100 + $i, 2, '.', '' ),
				'Akcija' => '',
			);

			yield null === $change ? $one : $change( $i, $one );
		}
	} )() );
};
$catalog();
$cjenik();

// --- 1. Purchase price with margins, as before: no selling or sale price mapped. ---
$answer = r10_call(
	'POST',
	'/v1/connections',
	array(
		'supplier'    => R22,
		'credentials' => array(
			'label'   => 'R22',
			'mode'    => 'link',
			'sources' => (string) wp_json_encode(
				array(
					array( 'name' => 'Katalog', 'mode' => 'link', 'auth' => 'none', 'url' => r10_url( 'p-k.csv' ) ),
					array( 'name' => 'Cijene', 'same' => '#0', 'url' => r10_url( 'p-c.csv' ), 'every' => 'offers' ),
				)
			),
		),
	)
);
r10_jobs();
$cid = (string) ( array_column( Custom_Sources::of( $creds() ), 'id' )[1] ?? '' );
r10_call( 'POST', '/v1/connections/' . R22 . '/keys', array( 'category' => 'grupa' ) );
r10_jobs();
$categories = array();

foreach ( (array) ( r10_call( 'GET', '/v1/connections/' . R22 . '/catalog' )['categories'] ?? array() ) as $node ) {
	if ( is_array( $node ) && 'Odabrano' === (string) ( $node[2] ?? '' ) ) {
		$categories[] = (string) $node[0];
	}
}

$mpc    = Source_Fields::id( $cid, 'MPC' );
$akcija = Source_Fields::id( $cid, 'Akcija' );
$base   = array( 'productcode' => 'sku', 'naziv' => 'name', 'nabavna' => 'regular_price' );
$save   = static fn ( array $fields, ?array $options = null ): array => r10_call( 'POST', '/v1/connections/' . R22 . '/settings', array( 'categories' => $categories, 'fields' => $fields, 'intake' => Settings::intake() ) + ( null === $options ? array() : array( 'price_options' => $options ) ) );
$answer = $save( $base );
r10_jobs();
Sources::save( R22, array( 'label' => R22, 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( $categories ), 'catalog_categories' => count( $categories ), 'saved_at' => time() ) );
Import::start( R22 );
r10_imports();
$links  = r15_links( R22 );
$expect = wc_format_decimal( Calculator::price( 51.0, Margins::pricing( R22, array(), '', $code( 1 ) ) ) );
$nulls  = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND retail IS NULL AND sale IS NULL', R22 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$offer1 = (string) ( $link( $code( 1 ) )['offer_hash'] ?? '' );
r10_check( ! isset( $answer['error'] ) && 20 === count( $links ) && array( $expect, '', '' ) === $prices( $code( 1 ) ), 'nabavna cijena: marža, minimalna zarada, PDV i zaokruživanje kao prije (Calculator::price)', wp_json_encode( array( $answer['error'] ?? null, count( $links ), $expect, $prices( $code( 1 ) ) ) ) );
r10_check( 20 === $nulls && false === Price_Way::of( R22 )['direct'], 'bez Prodajne i Akcijske cijene: retail i sale prazni (hash ponude kao prije), način nabavne cijene', (string) $nulls );

// The shop's own sale on product 3, set before the sale price is mapped.
$p3 = $product( $code( 3 ) );
$p3->set_sale_price( '50' );
$p3->save();

// --- 2. Selling price as it is; sale price. Taxes off, source prices include VAT, no rounding. ---
$cjenik(
	static function ( int $i, array $one ): array {
		$one['Akcija'] = array( 1 => '149.99', 3 => '90.00', 4 => '95.00', 5 => 'abc', 6 => '500.00', 8 => '80.00' )[ $i ] ?? '';
		$one['MPC']    = array( 1 => '199.99', 7 => 'n/a' )[ $i ] ?? $one['MPC'];

		return $one;
	}
);
$was7   = $prices( $code( 7 ) )[0];
$answer = $save( $base + array( $mpc => 'selling_price', $akcija => 'sale_price' ) );
r10_jobs();
Import::request_rewrite( R22 );
$offers();
$hub1 = $row( $code( 1 ) );
r10_check( ! isset( $answer['error'] ) && true === Price_Way::of( R22 )['direct'] && array( '199.99', '149.99', '149.99' ) === $prices( $code( 1 ) ), 'prodajna cijena 199,99 bez marže; akcijska 149,99 upisana i označena kao Connectova', wp_json_encode( array( $answer['error'] ?? null, $prices( $code( 1 ) ), $hub1['offer_fields'] ?? null ) ) );
r10_check( '199.9900' === (string) ( $link( $code( 1 ) )['retail'] ?? '' ) && '149.9900' === (string) ( $link( $code( 1 ) )['sale'] ?? '' ) && 51.0 === (float) ( $link( $code( 1 ) )['cost'] ?? 0 ) && $offer1 !== (string) $link( $code( 1 ) )['offer_hash'], 'retka veze: nabavna, prodajna i akcijska čuvaju se zasebno', wp_json_encode( $link( $code( 1 ) ) ) );
r10_check( array( '102', '', '' ) === $prices( $code( 2 ) ), 'prazna akcija (bez akcije): ništa se ne upisuje', wp_json_encode( $prices( $code( 2 ) ) ) );
r10_check( array( '103', '50', '' ) === $prices( $code( 3 ) ), 'ručna akcija trgovine (50) ostaje, akcija dobavljača (90) je ne zamjenjuje', wp_json_encode( $prices( $code( 3 ) ) ) );
r10_check( array( '105', '', '' ) === $prices( $code( 5 ) ) && array_key_exists( 'sale', $link( $code( 5 ) ) ) && null === $link( $code( 5 ) )['sale'], 'neispravna akcija (abc): nepoznato, ništa se ne upisuje', wp_json_encode( array( $prices( $code( 5 ) ), $link( $code( 5 ) ) ) ) );
r10_check( array( '106', '', '' ) === $prices( $code( 6 ) ), 'akcija iznad redovne cijene (500 > 106) se ne upisuje', wp_json_encode( $prices( $code( 6 ) ) ) );
r10_check( $was7 === $prices( $code( 7 ) )[0] && '' !== $was7 && array_key_exists( 'retail', $link( $code( 7 ) ) ) && null === $link( $code( 7 ) )['retail'], 'neispravna prodajna cijena (n/a): cijena ostaje dosadašnja, ni 0 ni nabavna s maržom', wp_json_encode( array( $was7, $prices( $code( 7 ) ), $link( $code( 7 ) ) ) ) );

// --- 3. Price pass: the selling price changes, the sale ends; the shop changes Connect's sale. ---
$p4 = $product( $code( 4 ) );
$p4->set_sale_price( '93' );
$p4->save();
$cjenik(
	static function ( int $i, array $one ): array {
		$one['Akcija'] = array( 1 => '0', 3 => '90.00', 4 => '92.00', 8 => '80.00' )[ $i ] ?? '';
		$one['MPC']    = array( 1 => '189.99' )[ $i ] ?? $one['MPC'];

		return $one;
	}
);
$offers();
r10_check( array( '189.99', '', '' ) === $prices( $code( 1 ) ), 'prolaz cijena: nova prodajna cijena 189,99; akcija 0 (završena) uklanja Connectovu akciju', wp_json_encode( $prices( $code( 1 ) ) ) );
r10_check( array( '104', '93', '' ) === $prices( $code( 4 ) ), 'akcija koju je trgovina promijenila (93) ostaje trgovini, oznaka Connecta uklonjena', wp_json_encode( $prices( $code( 4 ) ) ) );
$cjenik(
	static function ( int $i, array $one ): array {
		$one['Akcija'] = array( 8 => '80.00' )[ $i ] ?? '0';

		return $one;
	}
);
$offers();
r10_check( array( '104', '93', '' ) === $prices( $code( 4 ) ) && array( '103', '50', '' ) === $prices( $code( 3 ) ), 'završena akcija dobavljača ne dira akcije trgovine (3 i 4)', wp_json_encode( array( $prices( $code( 3 ) ), $prices( $code( 4 ) ) ) ) );

// The price source unavailable: nothing changes, the sale stays.
$was8 = $prices( $code( 8 ) );
r10_status( 'p-c.csv', 500 );
$offers();
r10_check( array( '108', '80', '80' ) === $was8 && $was8 === $prices( $code( 8 ) ), 'izvor cijena nedostupan (500): cijena i Connectova akcija ostaju', wp_json_encode( array( $was8, $prices( $code( 8 ) ) ) ) );
r10_status( 'p-c.csv', 200 );

// --- 4. A new product without a valid selling price is not created; one with it is. ---
$catalog( true );
$cjenik(
	static function ( int $i, array $one ): array {
		$one['Akcija'] = 8 === $i ? '80.00' : '0';
		$one['MPC']    = 21 === $i ? '' : $one['MPC'];

		return $one;
	},
	true
);
r15_stale( R22 );
r10_refresh( R22 );
r10_sync( R22 );
$links = r15_links( R22 );
r10_check( ! isset( $links[ $code( 21 ) ] ) && isset( $links[ $code( 22 ) ] ) && array( '122', '', '' ) === $prices( $code( 22 ) ), 'novi proizvod bez prodajne cijene se ne stvara; s njom se stvara po prodajnoj cijeni (122)', wp_json_encode( array( isset( $links[ $code( 21 ) ] ), $prices( $code( 22 ) ) ) ) );

// --- 5. Source price without VAT and rounding .99; changed options reprice from the stored offers. ---
$answer = $save( $base + array( $mpc => 'selling_price', $akcija => 'sale_price' ), array( 'selling_price' => array( 'tax' => 'excl', 'rounding' => '099' ), 'sale_price' => array( 'tax' => 'excl', 'rounding' => 'none' ) ) );
r10_jobs();
$reprice();
$vat    = (float) Margins::pricing( R22, array(), '', $code( 9 ) )['vat'];
$nine   = wc_format_decimal( round( Calculator::round( 109 * ( 1 + $vat / 100 ), '099' ), 2 ) );
$eight  = wc_format_decimal( round( 80 * ( 1 + $vat / 100 ), 4 ) );
r10_check( ! isset( $answer['error'] ) && $nine === $prices( $code( 9 ) )[0] && array( wc_format_decimal( round( Calculator::round( 108 * ( 1 + $vat / 100 ), '099' ), 2 ) ), $eight, $eight ) === $prices( $code( 8 ) ), 'cijene bez PDV-a: PDV pravila cijena dodan jednom (' . $vat . ' %), zaokruživanje .99 samo prodajnoj; promjena opcija preračunava bez dobavljača', wp_json_encode( array( $answer['error'] ?? null, $nine, $prices( $code( 9 ) ), $eight, $prices( $code( 8 ) ) ) ) );

// --- 6. WooCommerce taxes on, shop prices without tax: the product's tax class decides the rate. ---
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'no' );
WC_Tax::create_tax_class( 'R22 snižena', 'r22-snizena' );
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '25.0000', 'tax_rate_name' => 'PDV', 'tax_rate_priority' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => '' ) );
WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '13.0000', 'tax_rate_name' => 'PDV 13', 'tax_rate_priority' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => 'r22-snizena' ) );
$p10 = $product( $code( 10 ) );
$p10->set_tax_class( 'r22-snizena' );
$p10->save();
$p11 = $product( $code( 11 ) );
$p11->set_tax_status( 'none' );
$p11->save();
$save( $base + array( $mpc => 'selling_price', $akcija => 'sale_price' ), array( 'selling_price' => array( 'tax' => 'incl', 'rounding' => 'none' ), 'sale_price' => array( 'tax' => 'incl', 'rounding' => 'none' ) ) );
r10_jobs();
$reprice();
r10_check(
	wc_format_decimal( round( 109 / 1.25, 4 ) ) === $prices( $code( 9 ) )[0] && wc_format_decimal( round( 110 / 1.13, 4 ) ) === $prices( $code( 10 ) )[0] && '111' === $prices( $code( 11 ) )[0] && '64' === $prices( $code( 8 ) )[1],
	'porezi uključeni, cijene bez poreza: 109 s PDV-om → 87,2 (25 %), 110 → 97,3451 (13 %, klasa proizvoda), neoporezivi 111; akcija 80 → 64',
	wp_json_encode( array( $prices( $code( 9 ) ), $prices( $code( 10 ) ), $prices( $code( 11 ) ), $prices( $code( 8 ) ) ) )
);
update_option( 'woocommerce_prices_include_tax', 'yes' );
$reprice();
r10_check( '109' === $prices( $code( 9 ) )[0] && '110' === $prices( $code( 10 ) )[0], 'cijene s porezom: cijena s PDV-om upisuje se kakva jest (bez dvostrukog PDV-a)', wp_json_encode( array( $prices( $code( 9 ) ), $prices( $code( 10 ) ) ) ) );
update_option( 'woocommerce_calc_taxes', 'no' );

// --- 7. Back to the purchase price: the saved mapping without price destinations works as before. ---
$save( $base );
r10_jobs();
$reprice();
$expect = wc_format_decimal( Calculator::price( 62.0, Margins::pricing( R22, array(), '', $code( 12 ) ) ) );
r10_check( false === Price_Way::of( R22 )['direct'] && $expect === $prices( $code( 12 ) )[0], 'mapiranje bez Prodajne cijene: ponovno nabavna s maržom (' . $expect . ')', wp_json_encode( $prices( $code( 12 ) ) ) );

// --- 8. VAT of the purchase price (2.1.8): as before until chosen; then once, by the product's tax class. ---
$pricing12 = Margins::pricing( R22, array(), '', $code( 12 ) );
$want      = static function ( float $cost, string $tax, float $rate, bool $taxes_on ) use ( $pricing12 ): string {
	$net   = Calculator::net( 'incl' === $tax ? $cost / ( 1 + $rate / 100 ) : $cost, $pricing12 );
	$gross = $net * ( 1 + $rate / 100 );
	$gross = Calculator::NONE === $pricing12['rounding'] ? $gross : Calculator::round( $gross, (string) $pricing12['rounding'] );

	return wc_format_decimal( $taxes_on ? round( $gross / ( 1 + $rate / 100 ), 4 ) : round( $gross, Calculator::NONE === $pricing12['rounding'] ? 4 : 2 ) );
};
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_prices_include_tax', 'no' );
$reprice();
$legacy = wc_format_decimal( Calculator::price( 62.0, $pricing12 ) );
r10_check( $legacy === $prices( $code( 12 ) )[0] && Price_Way::LEGACY === Price_Way::of( R22 )['regular_price']['tax'], 'nabavna bez odabira PDV-a („Kao dosad”): ista cijena kao prije i uz uključene poreze (nadogradnja ništa ne mijenja)', wp_json_encode( array( $legacy, $prices( $code( 12 ) ) ) ) );
$save( $base, array( 'regular_price' => array( 'tax' => 'excl' ) ) );
r10_jobs();
$reprice();
r10_check( $want( 62.0, 'excl', 25.0, true ) === $prices( $code( 12 ) )[0] && $want( 60.0, 'excl', 13.0, true ) === $prices( $code( 10 ) )[0], 'nabavna bez PDV-a, porezi uključeni, cijene bez poreza: marža na neto, PDV klase proizvoda samo jednom (25 % i 13 %), bez dvostrukog PDV-a', wp_json_encode( array( $want( 62.0, 'excl', 25.0, true ), $prices( $code( 12 ) ), $want( 60.0, 'excl', 13.0, true ), $prices( $code( 10 ) ) ) ) );
update_option( 'woocommerce_calc_taxes', 'no' );
$vat12 = (float) $pricing12['vat'];
$save( $base, array( 'regular_price' => array( 'tax' => 'incl' ) ) );
r10_jobs();
$reprice();
r10_check( $want( 62.0, 'incl', $vat12, false ) === $prices( $code( 12 ) )[0], 'nabavna s PDV-om, porezi isključeni: PDV izdvojen, marža na neto, PDV pravila cijena dodan jednom', wp_json_encode( array( $want( 62.0, 'incl', $vat12, false ), $prices( $code( 12 ) ) ) ) );
$save( $base, array( 'regular_price' => array( 'tax' => 'legacy' ) ) );
r10_jobs();
$reprice();

// --- 9. The winner among suppliers that price in different ways. ---
foreach ( array( 'r22-a' => array( 'nabavna' => 'regular_price' ), 'r22-c' => array( 'nabavna' => 'regular_price' ), 'r22-b' => array( 'mpc' => 'selling_price' ), 'r22-d' => array( 'mpc' => 'selling_price' ) ) as $slug => $map ) {
	Db::run( "INSERT INTO {connections} (supplier, credentials, status, settings, created_at) VALUES (?, '', 'failed', ?, UTC_TIMESTAMP())", array( $slug, (string) wp_json_encode( array( 'fields' => $map ) ) ) );
}

Price_Way::forget();
$o    = static fn( string $supplier, ?float $cost, ?float $retail, int $in = 1 ): object => (object) array( 'supplier' => $supplier, 'sku' => 'W-' . $supplier, 'cost' => $cost, 'retail' => $retail, 'sale' => null, 'stock' => null, 'in_stock' => $in, 'on_request' => 0, 'winner' => 0, 'category_path' => '', 'brand' => '' );
$won  = static fn( array $offers ): string => (string) ConnectByCode\Import\Offers::pick( $offers, ConnectByCode\Import\Offers::CHEAPEST )->supplier;
$q130 = Price_Way::quote( $o( 'r22-a', 130.0, null ), null );
r10_check( 'r22-c' === $won( array( $o( 'r22-a', 100.0, null ), $o( 'r22-c', 90.0, null ) ) ), 'pobjednik, oba nabavna: dosadašnje pravilo (niža nabavna)' );
r10_check( 'r22-d' === $won( array( $o( 'r22-b', null, 200.0 ), $o( 'r22-d', null, 150.0 ) ) ), 'pobjednik, oba izravna: niža prodajna cijena' );
r10_check( null !== $q130 && $q130 < 250.0 && 'r22-a' === $won( array( $o( 'r22-a', 130.0, null ), $o( 'r22-b', 120.0, 250.0 ) ) ) && 'r22-b' === $won( array( $o( 'r22-a', 130.0, null ), $o( 'r22-b', 120.0, $q130 - 1 ) ) ), 'pobjednik, nabavna i izravna: uspoređuju se izračunate redovne cijene (ne nabavna 120 jednoga i nabavna 130 drugoga)', wp_json_encode( $q130 ) );
r10_check( 'r22-a' === $won( array( $o( 'r22-a', 130.0, null ), $o( 'r22-b', 50.0, null ) ) ) && 'r22-b' === $won( array( $o( 'r22-a', 130.0, null, 0 ), $o( 'r22-b', 50.0, null ) ) ), 'nepoznata prodajna cijena ne pobjeđuje na cijeni (nabavna nije zamjena); potvrđena zaliha ostaje prva' );

// In the shop: the winner with an unknown selling price keeps the product's price; a known one is written.
$id12 = (int) r15_links( R22 )[ $code( 12 ) ];
$was  = $prices( $code( 12 ) )[0];
$GLOBALS['wpdb']->update( Schema::products(), array( 'in_stock' => 0 ), array( 'supplier' => R22, 'sku' => $code( 12 ) ) ); // phpcs:ignore WordPress.DB
$GLOBALS['wpdb']->insert( Schema::products(), array( 'supplier' => 'r22-b', 'sku' => 'W-12', 'product_id' => $id12, 'cost' => 10, 'retail' => null, 'stock' => 5, 'in_stock' => 1, 'on_request' => 0, 'owner' => 0, 'winner' => 0, 'hidden' => '', 'hidden_status' => '' ) ); // phpcs:ignore WordPress.DB
( new ConnectByCode\Import\Product_Writer( R22 ) )->settle( $id12 );
$winner = (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT supplier FROM ' . Schema::products() . ' WHERE product_id = %d AND winner = 1', $id12 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
r10_check( 'r22-b' === $winner && $was === $prices( $code( 12 ) )[0], 'pobjednik (zaliha) bez poznate prodajne cijene: cijena proizvoda ostaje (ni 0 ni njegova nabavna 10)', wp_json_encode( array( $winner, $was, $prices( $code( 12 ) ) ) ) );
$GLOBALS['wpdb']->update( Schema::products(), array( 'retail' => 99 ), array( 'supplier' => 'r22-b', 'sku' => 'W-12' ) ); // phpcs:ignore WordPress.DB
( new ConnectByCode\Import\Product_Writer( R22 ) )->settle( $id12 );
r10_check( '99' === $prices( $code( 12 ) )[0], 'pobjednik s valjanom prodajnom cijenom (bez nabavne): upisuje se 99 bez marže', wp_json_encode( $prices( $code( 12 ) ) ) );

r10_summary();
