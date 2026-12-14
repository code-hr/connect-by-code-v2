#!/usr/bin/env bash
# Ručna provjera koraka 8.8.6 (cijene: nabavna, redovna, akcijska i preporučena; PDV prema WooCommerceu;
# valuta i tečaj; minimalna zarada; zaokruživanje; pobjednik u valuti trgovine). Ploču „Cijene” na
# tabu Ponuda, Postavke → Cijene i dio „PDV” u modalu Postavke mapiranja provjerava korisnik.
#
#  1  Pricing::quote(): bez pravila ista cijena kao prije; PDV jednom i samo kad trgovina upisuje cijene
#     s PDV-om; minimalna zarada; preporučena cijena kao gornja granica (minimum ima prednost) i kao
#     redovna cijena (naša je akcijska); zaokruživanje gore / najbliže / dolje uz završetak, donju i
#     gornju granicu; valuta bez tečaja nema cijene, s tečajem se preračunava; valuta zapisa;
#  2  Rules::hash() bez novih postavki nepromijenjen; Pricing::clean() navodi polje greške;
#  3  Normalizer: preporučena cijena s PDV-om / bez / nepoznato, valuta zapisa, nabavna s PDV-om;
#     Field_Map: dio „PDV” obrade vrijednosti (spremanje, prikaz, odbijanje);
#  4  cijeli tok na testnim dobavljačima: akcija koju postavlja plugin (i lookup onsale), uklanjanje,
#     akcija trgovine se ne dira; valuta zapisa bez tečaja se preskače; dobavljač u stranoj valuti bez
#     tečaja se ne primjenjuje, s tečajem sudjeluje u odabiru pobjednika po cijeni u valuti trgovine;
#     minimalna zarada i zaokruživanje na proizvodu; primjer izračuna iz lokalnih podataka;
#  5  predlošci: MICROLINE valuta EUR, ASBIS ključ valute (kopije uzoraka u privremenoj mapi).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-6.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-6.sh --reset    # ukloni ostatke, pa provjera
#
# Valuta trgovine (EUR) i upis cijena s PDV-om zadaju se filtrima samo u procesu provjere; opcije
# trgovine se ne mijenjaju.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

while [ $# -gt 0 ]; do
	case "$1" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $1 (dopušteno: --reset)" >&2; exit 2 ;;
	esac
	shift
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak886)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

for f in microline-price-full.xml asbis-PriceAvail.xml; do
	[ -f "$PLUGIN/tests/fixtures/$f" ] && cp "$PLUGIN/tests/fixtures/$f" "$WORK/$f"
done

cat > "$WORK/k886.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Array_Node;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Invalid_Field;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $work, $reset ] = array_pad( $args, 2, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$actual = is_array( $actual ) ? wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : ( is_bool( $actual ) ? ( $actual ? 'true' : 'false' ) : ( null === $actual ? 'null' : (string) $actual ) );
	$pass   = (string) $expected === $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$json  = static fn( $v ) => wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$links = $wpdb->prefix . 'cbc_links';
$ids   = array( 'test-k886-a', 'test-k886-b' );
$tmp   = array();

// The shop's currency and tax entry for this process only (filters, never the options).
// WooCommerce calculates taxes; the base rates of the classes are given by a filter (25 / 13 / 0); the
// plugin's markup (Postavke → Cijene) by a filter of its option. No rate, option or setting is written.
$taxed  = 'no';
$calc   = 'yes';
// The shop's own markup setting never counts: off unless a check turns it on.
$markup = array( 'tax_markup' => false );
add_filter( 'pre_option_woocommerce_currency', static fn() => 'EUR' );
add_filter( 'pre_option_woocommerce_prices_include_tax', static function () use ( &$taxed ) {
	return $taxed;
} );
add_filter( 'pre_option_woocommerce_calc_taxes', static function () use ( &$calc ) {
	return $calc;
} );
add_filter(
	'woocommerce_find_rates',
	static function ( $rates, $args ) {
		$rate = array( '' => 25, 'standard' => 25, 'reduced-rate' => 13, 'zero-rate' => 0 )[ (string) ( $args['tax_class'] ?? '' ) ] ?? null;

		return null === $rate ? array() : array( 990001 => array( 'rate' => $rate, 'label' => 'CBC test', 'shipping' => 'yes', 'compound' => 'no' ) );
	},
	10,
	2
);
add_filter( 'option_' . Settings::OPTION, static function ( $value ) use ( &$markup ) {
	return array_merge( is_array( $value ) ? $value : array(), $markup );
} );
$vat = 25.0;

$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K886-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$clean = static function () use ( $wpdb, $ids, $ours, &$tmp ): int {
	$products = $ours();
	foreach ( $products as $product ) {
		wp_delete_post( $product, true );
	}
	foreach ( $ids as $id ) {
		foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $id ) );
		}
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}
	foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'name' => 'cbc-test K886', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
		wp_delete_term( (int) $term, 'product_cat' );
	}
	array_map( 'wp_delete_file', $tmp );

	return count( $products );
};

if ( array_filter( array_map( array( Profiles::class, 'get' ), $ids ) ) || $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		echo "NEUSPJEŠNO\n";
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$raw      = static fn() => md5( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_profiles'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = array( $raw(), $real() );
$profile  = static fn( array $extra = array(), array $fields = array( 'sku' => 'code', 'cost' => 'c' ) ) => Profile::from_array( array_merge( array( 'id' => 'test-k886-mem', 'name' => 'T', 'default_margin' => 0.2, 'sources' => array( array( 'id' => 'main', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://example.com/f.xml', 'format' => 'xml', 'record' => '/items/item', 'fields' => $fields ) ) ), $extra ), array() );
$rules    = static function ( array $data = array(), array $extra = array() ) use ( $profile ): Rules {
	$r       = Rules::for( $profile( $extra ), false, false );
	$r->data = array_merge( $r->data, $data );

	return $r;
};
$q        = static fn( Rules $r, float $cost, array $item = array() ) => Pricing::quote( $cost, $r, $item + array( 'sku' => 'X' ) );
$round    = static fn( float $step, float $end, string $dir ) => array( 'step' => $step, 'end' => $end, 'dir' => $dir );

try {
	echo "== 1. Izračun cijene\n";
	$none = $rules();
	$check( 'bez pravila: trošak × (1 + marža)', '120|null', $q( $none, 100 )['regular'] . '|' . $json( $q( $none, 100 )['sale'] ) );
	$check( 'bez pravila: isto kao Pricing::price()', round( 33.33 * 1.2, 2 ), Pricing::price( 33.33, $none, array( 'sku' => 'X' ) ) );
	$taxed = 'yes';
	$t     = $q( $none, 100 );
	$check( 'cijene s PDV-om: PDV jednom (' . $vat . ' %)', round( 120 * ( 1 + $vat / 100 ), 2 ) . '|20', $t['regular'] . '|' . $t['profit'] );
	$taxed = 'no';
	$check( 'cijene bez PDV-a: bez PDV-a', '120|null', $q( $none, 100 )['regular'] . '|' . $json( $q( $none, 100 )['vat'] ) );
	$check( 'bez troška nema cijene', 'null|cost', $json( $q( $none, 0 )['regular'] ) . '|' . $q( $none, 0 )['why'] );

	$t = $q( $rules( array( 'pricing' => array( 'min_profit' => 30.0 ) ) ), 100 );
	$check( 'minimalna zarada 30 podiže cijenu', '130|true|30', $t['regular'] . '|' . $json( $t['raised'] ) . '|' . $t['profit'] );
	$t = $q( $rules( array( 'pricing' => array( 'min_profit' => 10.0 ) ) ), 100 );
	$check( 'minimalna zarada manja od marže ne mijenja', '120|false', $t['regular'] . '|' . $json( $t['raised'] ) );

	$cap = $rules( array( 'pricing' => array( 'msrp' => 'cap' ) ) );
	$check( 'preporučena kao granica: 110 ograničava', '110|true', $q( $cap, 100, array( 'msrp' => 110 ) )['regular'] . '|' . $json( $q( $cap, 100, array( 'msrp' => 110 ) )['capped'] ) );
	$check( 'preporučena kao granica: viša ne mijenja', '120', $q( $cap, 100, array( 'msrp' => 150 ) )['regular'] );
	$check( 'preporučena 0 = nema preporučene', '120', $q( $cap, 100, array( 'msrp' => 0 ) )['regular'] );
	$check( 'minimum ima prednost pred granicom', '115', $q( $rules( array( 'pricing' => array( 'msrp' => 'cap', 'min_profit' => 15.0 ) ) ), 100, array( 'msrp' => 110 ) )['regular'] );
	$check( 'isključena preporučena se ne koristi', '120|null', $q( $none, 100, array( 'msrp' => 110 ) )['regular'] . '|' . $json( $q( $none, 100, array( 'msrp' => 110 ) )['msrp'] ) );

	$reg = $rules( array( 'pricing' => array( 'msrp' => 'regular' ) ) );
	$t   = $q( $reg, 100, array( 'msrp' => 150 ) );
	$check( 'preporučena kao redovna: 150 redovna, naša 120 akcijska', '150|120', $t['regular'] . '|' . $t['sale'] );
	$t = $q( $reg, 100, array( 'msrp' => 100 ) );
	$check( 'preporučena niža od naše: nema akcije', '120|null', $t['regular'] . '|' . $json( $t['sale'] ) );
	$taxed = 'yes';
	$t     = $q( $reg, 100, array( 'msrp' => 150 ) );
	$check( 'preporučena kao redovna uz PDV: obje s PDV-om', round( 150 * ( 1 + $vat / 100 ), 2 ) . '|' . round( 120 * ( 1 + $vat / 100 ), 2 ), $t['regular'] . '|' . $t['sale'] );
	$taxed = 'no';

	$check( 'zaokruživanje gore na ,99', '120.99', $q( $rules( array( 'pricing' => array( 'round' => $round( 1, 0.99, 'up' ) ) ) ), 100 )['regular'] );
	$check( 'zaokruživanje dolje na ,99', '119.99', $q( $rules( array( 'pricing' => array( 'round' => $round( 1, 0.99, 'down' ) ) ) ), 100 )['regular'] );
	$check( 'zaokruživanje najbliže na ,99', '119.99', $q( $rules( array( 'pricing' => array( 'round' => $round( 1, 0.99, 'nearest' ) ) ) ), 100 )['regular'] );
	$check( 'zaokruživanje na 10 gore', '130', $q( $rules( array( 'pricing' => array( 'round' => $round( 10, 0, 'up' ) ) ) ), 100.5 )['regular'] );
	$check( 'zaokruživanje dolje nikad ispod minimuma', '120.99', $q( $rules( array( 'pricing' => array( 'min_profit' => 20.5, 'round' => $round( 1, 0.99, 'down' ) ) ) ), 100 )['regular'] );
	$check( 'zaokruživanje gore ne prelazi granicu preporučene', '119', $q( $rules( array( 'pricing' => array( 'msrp' => 'cap', 'round' => $round( 10, 9, 'up' ) ) ) ), 100, array( 'msrp' => 125 ) )['regular'] );
	$taxed = 'yes';
	$check( 'zaokruživanje prikazane cijene s PDV-om', ceil( 120 * ( 1 + $vat / 100 ) - 0.99 ) + 0.99, $q( $rules( array( 'pricing' => array( 'round' => $round( 1, 0.99, 'up' ) ) ) ), 100 )['regular'] );
	$taxed = 'no';

	$usd = $rules( array(), array( 'currency' => 'USD' ) );
	$t   = $q( $usd, 100 );
	$check( 'strana valuta bez tečaja: nema cijene', 'null|rate|USD', $json( $t['regular'] ) . '|' . $t['why'] . '|' . $t['currency'] );
	$usd->set_rate( 'USD', 0.9 );
	$t = $q( $usd, 100 );
	$check( 'tečaj 0,9: trošak 90, cijena 108, zarada 18', '90|108|18', $t['cost'] . '|' . $t['regular'] . '|' . $t['profit'] );
	$check( 'valuta zapisa (EUR) ima prednost pred valutom dobavljača', '120', $q( $usd, 100, array( 'currency' => 'EUR' ) )['regular'] );
	$check( 'valuta zapisa bez tečaja: nema cijene', 'rate', $q( $usd, 100, array( 'currency' => 'GBP' ) )['why'] );
	$t = $q( $rules( array( 'pricing' => array( 'msrp' => 'cap' ), 'rates' => array( 'USD' => 0.9 ) ), array( 'currency' => 'USD' ) ), 100, array( 'msrp' => 100 ) );
	$check( 'preporučena se preračunava istim tečajem (100 USD → granica 90)', '90|true', $t['regular'] . '|' . $json( $t['capped'] ) );
	$check( 'tečaj 0 se odbija (polje)', 'rates[USD]', ( static function () use ( $usd ) {
		try {
			$usd->set_rate( 'USD', 0.0, 'rates[USD]' );
		} catch ( Invalid_Field $e ) {
			return $e->field;
		}
		return '-';
	} )() );

	echo "== 2. Hash i provjera postavki\n";
	$h = $none->hash();
	$check( 'hash: Pricing::NONE isto kao bez postavki', $h, $rules( array( 'pricing' => Pricing::NONE ) )->hash() );
	$check( 'hash: valuta trgovine u profilu isto', $h, $rules( array(), array( 'currency' => 'EUR' ) )->hash() );
	$check( 'hash: minimalna zarada mijenja', 'da', $h !== $rules( array( 'pricing' => array( 'min_profit' => 1.0 ) ) )->hash() ? 'da' : 'ne' );
	$check( 'hash: tečaj mijenja', 'da', $h !== $rules( array( 'rates' => array( 'USD' => 0.9 ) ) )->hash() ? 'da' : 'ne' );
	$c = Pricing::clean( array( 'min_profit' => '5,5', 'msrp' => 'cap', 'round_step' => '1', 'round_end' => '0,99', 'round_dir' => 'down' ) );
	$check( 'clean: ispravno (zarada|preporučena|korak|završetak|smjer)', '5.5|cap|1|0.99|down', implode( '|', array( $c['min_profit'], $c['msrp'], $c['round']['step'], $c['round']['end'], $c['round']['dir'] ) ) );
	$check( 'clean: prazno = kao prije', $json( Pricing::NONE ), $json( Pricing::clean( array( 'round_step' => '0' ) ) ) );
	foreach ( array(
		'min_profit' => array( 'min_profit' => '-1', 'round_step' => '0' ),
		'msrp'       => array( 'msrp' => 'x', 'round_step' => '0' ),
		'round_step' => array( 'round_step' => '3' ),
		'round_end'  => array( 'round_step' => '1', 'round_end' => '1' ),
		'round_dir'  => array( 'round_step' => '1', 'round_dir' => 'x' ),
	) as $field => $posted ) {
		try {
			Pricing::clean( $posted );
			$got = '-';
		} catch ( Invalid_Field $e ) {
			$got = $e->field;
		}
		$check( "clean: neispravno polje {$field}", $field, $got );
	}

	echo "== 3. Normalizer i obrada vrijednosti\n";
	$read = static function ( array $fields, array $record, array $extra = array() ) use ( $profile ): array {
		$p = $profile( array(), $fields );
		$s = array_merge( $p->sources[0], $extra );
		$n = new Normalizer( $s, $p );

		return array( (array) $n->normalize( new Array_Node( $record ) ), $n );
	};
	[ $out ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'msrp' => array( 'path' => 'm', 'vat_included' => true, 'vat_rate' => 25 ) ), array( 'code' => 'A', 'c' => '10', 'm' => '125' ) );
	$check( 'preporučena s PDV-om 25 %: 125 → 100', '100', $out['msrp'] ?? '-' );
	[ $out ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'msrp' => array( 'path' => 'm', 'vat_included' => false ) ), array( 'code' => 'A', 'c' => '10', 'm' => '125' ) );
	$check( 'preporučena bez PDV-a ostaje', '125', $out['msrp'] ?? '-' );
	[ $out, $n ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'msrp' => 'm' ), array( 'code' => 'A', 'c' => '10', 'm' => '125' ) );
	$check( 'preporučena bez podatka o PDV-u se ne sprema (ne nagađa)', 'ne|true', ( isset( $out['msrp'] ) ? 'da' : 'ne' ) . '|' . $json( $n->msrp_vat_unknown ) );
	[ $out, $n ] = $read( array( 'sku' => 'code', 'cost' => array( 'path' => 'c', 'vat_included' => true ) ), array( 'code' => 'A', 'c' => '125' ) );
	$check( 'nabavna s PDV-om bez stope: ne upisuje se (stopa dobavljača se ne pretpostavlja)', 'ne|vat_rate', ( isset( $out['cost'] ) ? 'da' : 'ne' ) . '|' . array_key_first( $n->skipped['cost'] ?? array() ) );
	[ $out ] = $read( array( 'sku' => 'code', 'cost' => array( 'path' => 'c', 'vat_included' => true, 'vat_rate' => 'r' ) ), array( 'code' => 'A', 'c' => '113', 'r' => '13' ) );
	$check( 'nabavna s PDV-om, stopa iz ključa zapisa', '100', $out['cost'] ?? '-' );
	[ $out ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'currency' => 'cur' ), array( 'code' => 'A', 'c' => '1', 'cur' => ' usd ' ) );
	$check( 'valuta zapisa: troslovna oznaka', 'USD', $out['currency'] ?? '-' );
	[ $out, $n ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'currency' => 'cur' ), array( 'code' => 'A', 'c' => '1', 'cur' => 'Euro' ) );
	$check( 'valuta zapisa: neispravna se preskače', 'ne|currency', ( array_key_exists( 'currency', $out ) ? 'da' : 'ne' ) . '|' . array_key_first( $n->skipped['currency'] ?? array() ) );
	try {
		$profile( array(), array( 'sku' => 'code', 'cost' => array( 'path' => 'c', 'vat_included' => true, 'vat_rate' => 150 ) ) );
		$check( 'profil: stopa PDV-a 150 odbijena', 'da', 'ne' );
	} catch ( \Throwable $e ) {
		$check( 'profil: stopa PDV-a 150 odbijena', 'da', 'da' );
	}

	$key   = static fn( string $path, string $example = '' ) => array( 'path' => $path, 'examples' => array( $example ), 'kind' => '' );
	$found = array( 'main' => array( $key( 'code', 'A1' ), $key( 'n', 'Toner' ), $key( 'c', '12,50' ), $key( 'm', '19,99' ), $key( 'q', '3' ), $key( 'r', '25' ) ) );
	$src   = array( array( 'id' => 'main', 'role' => 'catalog', 'decimal' => 'auto', 'fields' => array( 'sku' => 'code', 'name' => 'n', 'cost' => 'c', 'msrp' => 'm', 'stock' => 'q' ) ) );
	$post  = static fn( ?array $cost = null, ?array $msrp = null ) => array( 'main' => array( 'keys' => array( 0 => array( 'key' => 'code', 'as' => 'sku' ), 1 => array( 'key' => 'n', 'as' => 'name' ), 2 => array( 'key' => 'c', 'as' => 'cost' ) + ( $cost ? array( 'value' => $cost ) : array() ), 3 => array( 'key' => 'm', 'as' => 'msrp' ) + ( $msrp ? array( 'value' => $msrp ) : array() ), 4 => array( 'key' => 'q', 'as' => 'stock' ) ) ) );
	$f     = static fn( ?array $cost = null, ?array $msrp = null ) => Field_Map::apply( $src, $found, $post( $cost, $msrp ) )[0]['fields'];
	$out   = $f( array( 'tax' => 'gross', 'vat_rate' => '25' ), array( 'tax' => 'net' ) );
	$check( 'nabavna s PDV-om i stopom', '{"path":"c","vat_included":true,"vat_rate":25}', $json( $out['cost'] ) );
	$check( 'preporučena bez PDV-a', '{"path":"m","vat_included":false}', $json( $out['msrp'] ) );
	$check( 'prikaz u modalu (round trip)', 'gross|25', ( Field_Map::value_of( 'cost', $out['cost'], 'c' )['tax'] ?? '' ) . '|' . ( Field_Map::value_of( 'cost', $out['cost'], 'c' )['vat_rate'] ?? '' ) );
	try {
		$f( array( 'tax' => 'gross', 'vat_rate' => '' ) );
		$check( 'uključuje PDV bez stope: odbijeno', 'da', 'ne' );
	} catch ( \InvalidArgumentException $e ) {
		$check( 'uključuje PDV bez stope: odbijeno', 'da', 'da' );
	}
	$out = $f( array( 'tax' => 'gross', 'vat_rate' => 'r' ) );
	$check( 'stopa iz ključa zapisa', '{"path":"c","vat_included":true,"vat_rate":"r"}', $json( $out['cost'] ) );
	$check( 'bez odabira: bez promjene', '"c"', $json( $f( array( 'tax' => '' ) )['cost'] ) );
	foreach ( array( 'stopa 150' => '150', 'nepostojeći ključ' => 'nema' ) as $what => $rate ) {
		try {
			$f( array( 'tax' => 'gross', 'vat_rate' => $rate ) );
			$check( "PDV: neispravno ({$what}) odbijeno", 'da', 'ne' );
		} catch ( \InvalidArgumentException $e ) {
			$check( "PDV: neispravno ({$what}) odbijeno", 'da', 'da' );
		}
	}

	echo "== 4. Tok na testnim dobavljačima\n";
	$custom = array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT );
	$make   = static function ( string $id, array $extra ) use ( $custom ): void {
		Profiles::save(
			array_merge(
				array(
					'id'             => $id,
					'name'           => 'CBC test K886 ' . substr( $id, -1 ),
					'default_margin' => 0.2,
					'sources'        => array(
						array(
							'id'        => 'feed',
							'transport' => 'file',
							'format'    => 'xml',
							'record'    => '/r/p',
							'decimal'   => 'dot',
							'fields'    => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => 'cat', 'msrp' => array( 'path' => 'msrp', 'vat_included' => false ), 'currency' => 'cur' ),
						),
					),
				),
				$extra
			)
		);
		Settings::save_custom( $id, true, array_merge( $custom, array( 'adopt' => 'none' ) ) );
	};
	$fetch = static function ( string $id, array $rows ) use ( &$tmp ): void {
		$xml = '';
		foreach ( $rows as $i => $r ) {
			$xml .= sprintf( '<p><sku>CBC-TEST-K886-%d</sku><name>CBC test K886 %d</name><cost>%.2f</cost><stock>5</stock><cat>cbc-test K886</cat><msrp>%s</msrp><cur>%s</cur></p>', $i, $i, $r[0], $r[1] ?? '', $r[2] ?? '' );
		}
		$file  = wp_tempnam( 'cbc-k886' );
		$tmp[] = $file;
		file_put_contents( $file, "<r>{$xml}</r>" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		foreach ( ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file ) ) as $r ) {
			if ( 'ok' !== $r['status'] ) {
				throw new RuntimeException( "dohvat {$id}: {$r['status']} {$r['message']}" );
			}
		}
	};
	$apply = static fn( string $id ): array => ( new Applier() )->run( Profiles::get( $id ) );
	$set   = static function ( string $id, array $pricing = array(), ?float $usd = null ): void {
		$r                  = Rules::for( Profiles::get( $id ) );
		$r->data['pricing'] = array_merge( Pricing::NONE, $pricing );
		if ( null !== $usd ) {
			$r->set_rate( 'USD', $usd );
		}
		$r->save();
	};
	$pid   = static fn( int $i ): int => (int) wc_get_product_id_by_sku( 'CBC-TEST-K886-' . $i );
	$meta  = static function ( int $i, string $key ) use ( $pid ): string {
		wp_cache_delete( $pid( $i ), 'post_meta' );

		return (string) get_post_meta( $pid( $i ), $key, true );
	};
	$state = static fn( int $i ): string => implode( '|', array( $meta( $i, '_regular_price' ), $meta( $i, '_sale_price' ), $meta( $i, '_price' ), $meta( $i, Offer_Writer::SALE ) ) );
	$sale  = static fn( int $i ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT onsale FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $pid( $i ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$won   = static fn( int $i ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT supplier FROM {$links} WHERE product_id = %d AND winner = 1", $pid( $i ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// A: shop currency; 2 has a recommended price, 3 a record currency without a rate.
	$make( 'test-k886-a', array() );
	$fetch( 'test-k886-a', array( 1 => array( 100 ), 2 => array( 100, '200' ), 3 => array( 100, '', 'GBP' ) ) );
	$r = $apply( 'test-k886-a' );
	$check( 'A: kreirano 2, valuta zapisa bez tečaja preskočena', '2|1', $r['created'] . '|' . ( $r['skipped']['no_rate'] ?? 0 ) );
	$check( 'A: cijena bez novih pravila (redovna|akcijska|_price|oznaka)', '120||120|', $state( 2 ) );

	$set( 'test-k886-a', array( 'msrp' => 'regular' ) );
	$apply( 'test-k886-a' );
	$check( 'preporučena kao redovna: akcija koju postavlja plugin', '200|120|120|120', $state( 2 ) );
	$check( 'lookup: na akciji', '1', $sale( 2 ) );
	$check( 'proizvod bez preporučene bez akcije', '120||120|', $state( 1 ) );
	$ex = Pricing::example( 'test-k886-a', Rules::for( Profiles::get( 'test-k886-a' ) ) );
	$check( 'primjer izračuna: proizvod s preporučenom cijenom iz lokalnih podataka', 'CBC-TEST-K886-2|200|120', ( $ex['sku'] ?? '-' ) . '|' . ( $ex['regular'] ?? '-' ) . '|' . ( $ex['sale'] ?? '-' ) );
	$check( 'drugi apply bez promjene', 0, $apply( 'test-k886-a' )['repriced'] );

	$set( 'test-k886-a' );
	$apply( 'test-k886-a' );
	$check( 'isključeno: akcija plugina uklonjena', '120||120|', $state( 2 ) );
	$check( 'lookup: nije na akciji', '0', $sale( 2 ) );

	$p = wc_get_product( $pid( 2 ) );
	$p->set_sale_price( '99' );
	$p->save();
	$set( 'test-k886-a', array( 'msrp' => 'regular' ) );
	$apply( 'test-k886-a' );
	$check( 'akcija trgovine se ne dira (redovna se mijenja)', '200|99|99|', $state( 2 ) );

	$set( 'test-k886-a', array( 'min_profit' => 30.0, 'round' => $round( 1, 0.99, 'up' ) ) );
	$apply( 'test-k886-a' );
	$check( 'minimalna zarada i zaokruživanje na proizvodu', '130.99', $meta( 1, '_regular_price' ) );
	$set( 'test-k886-a' );
	$apply( 'test-k886-a' );
	$check( 'bez pravila: opet stara cijena', '120', $meta( 1, '_regular_price' ) );

	// B: prices in USD (profile currency), 1 shared with A, 4 only at B.
	$make( 'test-k886-b', array( 'currency' => 'USD' ) );
	$fetch( 'test-k886-b', array( 1 => array( 100 ), 4 => array( 50 ) ) );
	$r = $apply( 'test-k886-b' );
	$check( 'B bez tečaja: ne primjenjuje se (razlog: tečaj)', 'da', str_contains( (string) $r['error'], 'tečaj' ) ? 'da' : 'ne: ' . $r['error'] );
	$check( 'B bez tečaja: proizvod 4 nije kreiran, pobjednik ostaje A', '0|test-k886-a|120', $pid( 4 ) . '|' . $won( 1 ) . '|' . $meta( 1, '_regular_price' ) );

	$set( 'test-k886-b', array(), 0.5 );
	$r = $apply( 'test-k886-b' );
	$check( 'B s tečajem 0,5: kreiran 4 (50 USD → 25 → 30)', '1|30', $r['created'] . '|' . $meta( 4, '_regular_price' ) );
	if ( $r['shared'] ) {
		$check( 'B s tečajem 0,5: pobjednik B (50 < 100 u valuti trgovine), cijena 60', 'test-k886-b|60', $won( 1 ) . '|' . $meta( 1, '_regular_price' ) );
		$set( 'test-k886-b', array(), 1.5 );
		$apply( 'test-k886-b' );
		$check( 'B s tečajem 1,5: pobjednik A (150 > 100), cijena 120', 'test-k886-a|120', $won( 1 ) . '|' . $meta( 1, '_regular_price' ) );
	} else {
		echo "      licenca ne dopušta dijeljenje proizvoda među dobavljačima: usporedba pobjednika preskočena\n";
	}

	echo "== 6. Porez trgovine\n";
	$calc  = 'yes';
	$taxed = 'yes';
	$t     = $q( $rules( array( 'default_margin' => 0.15 ) ), 100 );
	$check( 'primjer: nabavna 100, marža 15 %, neto 115, PDV 25 %, bruto 143,75', '115|25|143.75|15', round( $t['net'], 2 ) . '|' . $t['vat'] . '|' . $t['regular'] . '|' . $t['profit'] );
	$p1 = $pid( 1 );
	$check( 'novi proizvod: standardna stopa', '25', Pricing::vat() );
	update_post_meta( $p1, '_tax_class', 'reduced-rate' );
	$check( 'porezna klasa proizvoda (snižena 13 %)', '13|' . round( 120 * 1.13, 2 ), Pricing::vat( array( '_product' => $p1 ) ) . '|' . $q( $none, 100, array( '_product' => $p1 ) )['regular'] );
	update_post_meta( $p1, '_tax_class', 'zero-rate' );
	$check( 'nulta stopa: bez poreza', '0|120', Pricing::vat( array( '_product' => $p1 ) ) . '|' . $q( $none, 100, array( '_product' => $p1 ) )['regular'] );
	update_post_meta( $p1, '_tax_class', '' );
	update_post_meta( $p1, '_tax_status', 'none' );
	$check( 'neoporeziv proizvod: bez poreza', '0|120', Pricing::vat( array( '_product' => $p1 ) ) . '|' . $q( $none, 100, array( '_product' => $p1 ) )['regular'] );
	update_post_meta( $p1, '_tax_status', 'taxable' );
	$check( 'minimalna zarada nakon poreza i zaokruživanja (zarada ≥ 30)', 'da', $q( $rules( array( 'pricing' => array( 'min_profit' => 30.0, 'round' => $round( 10, 0, 'down' ) ) ) ), 100 )['profit'] >= 30 ? 'da' : 'ne' );
	$taxed = 'no';
	$check( 'WooCommerce bez poreza u cijeni: neto', '120|null|net', $q( $none, 100 )['regular'] . '|' . $json( $q( $none, 100 )['vat'] ) . '|' . $q( $none, 100 )['tax'] );
	$markup = array( 'tax_markup' => true, 'tax_markup_rate' => 25.0 );
	$check( 'ručno uvećanje dok WooCommerce upravlja porezima: neaktivno', '120', $q( $none, 100 )['regular'] );
	$calc = 'no';
	$check( 'porezi isključeni, uvećanje 25 %: 150, zarada bez uvećanja 20', '150|20|manual', $q( $none, 100 )['regular'] . '|' . $q( $none, 100 )['profit'] . '|' . $q( $none, 100 )['tax'] );
	$check( 'hash: uvećanje mijenja', 'da', $h !== $rules()->hash() ? 'da' : 'ne' );
	$markup = array( 'tax_markup' => false );
	$check( 'porezi isključeni bez uvećanja: neto, hash kao prije', '120|' . $h, $q( $none, 100 )['regular'] . '|' . $rules()->hash() );
	$calc = 'yes';

	$before_settings = md5( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) ) );
	try {
		Settings::save( 'prices', array( 'winner_rule' => 'price', 'round_step' => '0', 'tax_markup' => '1', 'tax_markup_rate' => '0' ) );
		$got = '-';
	} catch ( Invalid_Field $e ) {
		$got = $e->field;
	}
	$check( 'uvećanje 0 % odbijeno (polje), postavke nepromijenjene', 'tax_markup_rate|' . $before_settings, $got . '|' . md5( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Settings::OPTION ) ) ) );

	$check( 'stanje: porezne postavke cijena zapisane', $json( Pricing::tax_key() ), array_key_exists( 'tax_key', Profiles::state( 'test-k886-a' ) ) ? $json( Profiles::state( 'test-k886-a' )['tax_key'] ) : '-' );
	$check( 'nema obavijesti dok se postavke ne promijene', 'ne', in_array( 'CBC test K886 a', Pricing::tax_pending(), true ) ? 'da' : 'ne' );
	$taxed = 'yes';
	$check( 'promijenjene porezne postavke: obavijest o ponovnom izračunu', 'da', in_array( 'CBC test K886 a', Pricing::tax_pending(), true ) ? 'da' : 'ne' );
	$apply( 'test-k886-a' );
	$check( 'ponovni izračun iz nabavne (100 × 1,2 × 1,25), obavijest nestaje', '150|ne', $meta( 1, '_regular_price' ) . '|' . ( in_array( 'CBC test K886 a', Pricing::tax_pending(), true ) ? 'da' : 'ne' ) );
	$taxed = 'no';
	$apply( 'test-k886-a' );
	$check( 'natrag na neto: opet iz nabavne, ne iz prodajne', '120', $meta( 1, '_regular_price' ) );

	echo "== 7. Manje postavke\n";
	$key  = static fn( string $path, string $example = '' ) => array( 'path' => $path, 'examples' => array( $example ), 'kind' => '' );
	$fnd  = array( 'main' => array( $key( 'code', 'A1' ), $key( 'n', 'Toner' ), $key( 'c', '1' ), $key( 'q', '3' ), $key( 'tg', 'a, b' ), $key( 'b', 'HP' ) ) );
	$src7 = array( array( 'id' => 'main', 'role' => 'catalog', 'decimal' => 'auto', 'fields' => array( 'sku' => 'code', 'name' => 'n', 'cost' => 'c', 'stock' => 'q', 'tags' => 'tg', 'brand' => 'b' ) ) );
	$f7   = static fn( array $tags = array(), ?array $brand = null ) => Field_Map::apply( $src7, $fnd, array( 'main' => array( 'keys' => array( 0 => array( 'key' => 'code', 'as' => 'sku' ), 1 => array( 'key' => 'n', 'as' => 'name' ), 2 => array( 'key' => 'c', 'as' => 'cost' ), 3 => array( 'key' => 'q', 'as' => 'stock' ), 4 => array( 'key' => 'tg', 'as' => 'tag', 'value' => $tags ), 5 => array( 'key' => 'b', 'as' => 'brand' ) + ( null === $brand ? array() : array( 'value' => $brand ) ) ) ) ) )[0]['fields'];
	$check( 'razdvajač oznaka spremljen', '{"path":"tg","split":","}', $json( $f7( array( 'split' => ',' ) )['tags'] ) );
	$check( 'razdvajač oznaka u modalu', ',', Field_Map::value_of( 'tags', array( 'path' => 'tg', 'split' => ',' ), 'tg' )['split'] ?? '' );
	[ $out ] = $read( array( 'sku' => 'code', 'cost' => 'c', 'tags' => array( 'path' => 'tg', 'split' => ',' ) ), array( 'code' => 'A', 'c' => '1', 'tg' => 'gaming, RGB,bežično' ) );
	$check( 'oznake razdvojene', '["gaming","RGB","bežično"]', $json( $out['tags'] ?? array() ) );
	$taxes = Field_Map::brand_taxonomies();
	if ( count( $taxes ) > 1 ) {
		$other = (string) array_key_last( $taxes );
		$check( 'brend u drugu taksonomiju (' . $other . ')', '{"path":"b","taxonomies":["' . $other . '"]}', $json( $f7( array(), array( 'taxonomies' => array( $other ) ) )['brand'] ) );
		$check( 'samo brendovi WooCommercea: ključ bez postavki', '"b"', $json( $f7( array(), array( 'taxonomies' => array( 'product_brand' ) ) )['brand'] ) );
		foreach ( array( 'nijedna' => array(), 'nepostojeća' => array( 'cbc_nema' ) ) as $what => $list ) {
			try {
				$f7( array(), array( 'taxonomies' => $list ) );
				$check( "taksonomija brenda: {$what} odbijena", 'da', 'ne' );
			} catch ( \InvalidArgumentException $e ) {
				$check( "taksonomija brenda: {$what} odbijena", 'da', 'da' );
			}
		}
	} else {
		echo "      trgovina ima jednu taksonomiju brenda (ili licenca ne uključuje druge): odabir se ne prikazuje\n";
	}

	$draft = array( 'id' => 'test-k886-src', 'name' => 'T', 'sources' => array() );
	$built = null;
	$call  = static function ( array $posted ) use ( $draft, &$built ) {
		return cbc_test_call( static function () use ( $draft, $posted, &$built ) {
			$built = ConnectByCode\Admin\Source_Edit::build( $draft, array(), 'main', $posted );
			wp_send_json_success();
		}, array(), 0 );
	};
	$base = array( 'transport' => 'http', 'url' => 'https://k886.example.com/f.csv', 'format' => 'csv' );
	$call( $base + array( 'delimiter' => ';', 'encoding' => 'Windows-1250', 'timeout' => '30' ) );
	$src = $built[0]['sources'][0] ?? array();
	$check( 'izvor: separator, kodiranje i vrijeme čekanja spremljeni', ';|Windows-1250|30', ( $src['delimiter'] ?? '' ) . '|' . ( $src['encoding'] ?? '' ) . '|' . ( $src['timeout'] ?? '' ) );
	$form = ConnectByCode\Admin\Source_Edit::form( $built[0], array(), 'main' );
	$check( 'izvor: obrazac prikazuje postavke', ';|Windows-1250|30', $form['delimiter'] . '|' . $form['encoding'] . '|' . $form['timeout'] );
	$built = null;
	$call( $base + array( 'delimiter' => '', 'encoding' => '', 'timeout' => '' ) );
	$src = $built[0]['sources'][0] ?? array();
	$check( 'izvor: automatski = bez ključeva', 'ne|ne|ne', ( isset( $src['delimiter'] ) ? 'da' : 'ne' ) . '|' . ( isset( $src['encoding'] ) ? 'da' : 'ne' ) . '|' . ( isset( $src['timeout'] ) ? 'da' : 'ne' ) );
	foreach ( array( 'delimiter' => array( 'delimiter' => '#' ), 'encoding' => array( 'encoding' => 'KOI8-R' ), 'timeout' => array( 'timeout' => '2' ) ) as $field => $bad ) {
		$r = $call( $base + $bad );
		$check( "izvor: neispravno ({$field}) odbijeno uz polje", "400|{$field}", $r['status'] . '|' . ( $r['json']['data']['field'] ?? '-' ) );
	}
	$csv = "{$work}/w1250.csv";
	file_put_contents( $csv, iconv( 'UTF-8', 'Windows-1250', "sifra#naziv\nA1#Čokolada šećer\n" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$names = array();
	foreach ( Readers::make( 'csv' )->records( $csv, array( 'delimiter' => '#', 'encoding' => 'Windows-1250' ) ) as $node ) {
		$names[] = (string) ( $node->values( 'naziv' )[0] ?? '' );
	}
	$check( 'CSV: odabrani separator i kodiranje Windows-1250', 'Čokolada šećer', implode( ',', $names ) );

	echo "== 5. Predlošci\n";
	$tpl   = static fn( string $id ) => json_decode( (string) file_get_contents( CBC_PATH . "profiles/{$id}.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$count = static function ( string $tid, string $sid, string $file ) use ( $tpl, $work ): array {
		$data       = Profile::settle( $tpl( $tid ), array() );
		$data['id'] = "test-k886-{$tid}";
		$p          = Profile::from_array( $data, array( 'catalog_url' => 'https://k886.example.com/c', 'price_url' => 'https://k886.example.com/p' ) );
		$source     = $p->source_by_id( $sid );
		$norm       = new Normalizer( $source, $p );
		$cur        = array();
		foreach ( Readers::make( $source['format'] )->records( "{$work}/{$file}", $source ) as $node ) {
			$r = $norm->normalize( $node );
			if ( null !== $r ) {
				$c         = $r['currency'] ?? '';
				$cur[ $c ] = ( $cur[ $c ] ?? 0 ) + 1;
			}
		}

		return array( $p, $cur );
	};
	$m = $tpl( 'microline' );
	$check( 'MICROLINE: valuta profila EUR', 'EUR', $m['currency'] ?? '-' );
	if ( is_file( "{$work}/microline-price-full.xml" ) ) {
		$check( 'MICROLINE: cjenik navodi valutu EUR (kopija uzorka)', 'da', str_contains( (string) file_get_contents( "{$work}/microline-price-full.xml" ), 'currency="EUR"' ) ? 'da' : 'ne' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
	if ( is_file( "{$work}/asbis-PriceAvail.xml" ) ) {
		[ $p, $cur ] = $count( 'asbis', 'prices', 'asbis-PriceAvail.xml' );
		$check( 'ASBIS: valuta svakog zapisa cjenika iz CURRENCY_CODE', 'EUR', implode( ',', array_keys( $cur ) ) );
		$check( 'ASBIS: cijene u valuti trgovine bez tečaja', '1', Rules::for( $p )->rate( 'EUR' ) );
	}
	foreach ( array( 'asbis', 'microline', 'msan', 'also' ) as $tid ) {
		$fields = array_merge( ...array_map( static fn( $s ) => array_keys( (array) ( $s['fields'] ?? array() ) ), $tpl( $tid )['sources'] ) );
		$check( strtoupper( $tid ) . ': preporučena cijena nije mapirana (PDV nije potvrđen)', 'ne', in_array( 'msrp', $fields, true ) ? 'da' : 'ne' );
	}
} catch ( \Throwable $e ) {
	$check( 'neočekivana greška', '-', get_class( $e ) . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
} finally {
	$clean();
	echo "      uklonjeno: dobavljači test-k886-*, proizvodi CBC-TEST-K886-*, staging, veze, log\n";
	$check( 'profili pravih dobavljača nepromijenjeni', $before[0], $raw() );
	$check( 'veze pravih dobavljača nepromijenjene', $before[1], $real() );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k886.php" "$WORK" "$RESET" 2>&1)"
CODE=$?
OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
