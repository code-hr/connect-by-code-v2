#!/usr/bin/env bash
# Ručna provjera koraka 8.7.4 (univerzalno mapiranje zaliha): analiza stvarnih vrijednosti ključa iz
# lokalnih uzoraka, način „Brojčana količina” i „Samo status zalihe” s pravilima (operatori, posebne
# vrijednosti, sukobi), nepoznate vrijednosti (nikad dostupne, zapisane u log), spremanje (pravila
# iz bloka zalihe, vrijednosti uzorka bez pravila odbijene, stari oblik traži potvrdu), upis u
# WooCommerce (praćenje zalihe, status, rezervacije proizvoda, prag „nema na zalihi”, lookup tablica,
# vidljivost), promjena načina bez dohvata (iz spremljenih vrijednosti), hashevi bez suvišnih upisa,
# više dobavljača (pobjednik prema stvarnoj dostupnosti), „Dostupno”, predlošci iz lokalnih uzoraka
# (MICROLINE, MSAN, ASBIS, MUK, ALSO), #kit i nacrti korisnika netaknuti.
#
# Dobavljači su test-k874-* i čitaju lokalne datoteke prijenosom „file”: nema mreže ni poziva
# dobavljaču. Proizvodi su izolirani (SKU CBC-TEST-K874-*, EAN iz GS1 raspona 200–299). Globalne
# postavke trgovine se ne mijenjaju (prag zalihe samo filtrom za vrijeme jedne provjere). Na kraju se
# testni dobavljači, njihovi proizvodi, staging, veze, log i zadaci uklanjaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-4.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-4.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak874)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k874.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Restock;

global $wpdb;

[ $work, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';
// The product rules as their defaults in this process (the shop may skip new products without stock); nothing is written.
add_filter( 'option_cbc_settings', static fn( $value ) => array_merge( is_array( $value ) ? $value : array(), ConnectByCode\Support\Settings::PRODUCT ) );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$fx    = CBC_PATH . 'tests/fixtures/';
$links = $wpdb->prefix . 'cbc_links';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test K874: bez HTTP zahtjeva' ) );

$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, in_stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k874-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k874-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k874-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		as_unschedule_all_actions( Restock::HOOK, array( $id ) );
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k874-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$left = get_option( 'cbc_restock', array() );
	if ( is_array( $left ) && array_filter( array_keys( $left ), static fn( $k ) => str_starts_with( (string) $k, 'test-k874-' ) ) ) {
		update_option( 'cbc_restock', array_filter( $left, static fn( $k ) => ! str_starts_with( (string) $k, 'test-k874-' ), ARRAY_FILTER_USE_KEY ), false );
	}

	return count( $owned );
};

if ( $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

foreach ( array( 'microline-catalog.xml', 'microline-price-full.xml', 'asbis-PriceAvail.xml', 'muk.xml', 'also-catalog.xml', 'msan-prices.xml', 'msan-products.xml' ) as $name ) {
	if ( ! is_file( $fx . $name ) ) {
		echo "FAIL  uzorak {$name} nije u tests/fixtures/\n";
		exit( 1 );
	}
}

// Every wizard draft (the user's too): read only, compared at the end.
$drafts   = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' ORDER BY option_name", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$was      = $drafts();
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$profiles = md5( implode( '', array_map( 'md5_file', glob( CBC_PATH . 'profiles/*.json' ) ) ) );
$before   = $real();
$notify   = get_option( 'woocommerce_notify_no_stock_amount' );

$n    = 0;
$file = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$ean  = static function ( string $base ): string {
	$full = str_pad( $base, 13, '0', STR_PAD_LEFT );
	for ( $i = 0, $sum = 0; $i < 13; $i++ ) {
		$sum += (int) $full[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
	}

	return $base . ( ( 10 - $sum % 10 ) % 10 );
};
$save  = static function ( string $id, $stock, array $extra = array() ): Profile {
	$profile = Profiles::save( array_merge( array( 'id' => $id, 'name' => 'CBC test ' . $id, 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'ean' => 'ean', 'cost' => 'price', 'stock' => $stock ) ) ) ), $extra ) );
	$rules   = Rules::for( $profile );
	$rules->set_default( 0.2 );
	$rules->save();

	return $profile;
};
$item  = static fn( string $sku, ?string $q, string $price = '10', string $code = '' ) => "<p><code>{$sku}</code><name>CBC test K874 {$sku}</name>" . ( '' !== $code ? "<ean>{$code}</ean>" : '' ) . "<price>{$price}</price>" . ( null === $q ? '' : '<q>' . esc_html( $q ) . '</q>' ) . '</p>';
$fetch = static fn( string $id, string $xml ) => ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $xml ) ) )[0] ?? array();
$apply = static fn( string $id ) => ( new Applier() )->run( Profiles::get( $id ) );
$row   = static fn( string $id, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$st    = static fn( array $r ) => ( null === ( $r['stock'] ?? null ) ? '-' : $r['stock'] ) . ':' . ( empty( $r['in_stock'] ) ? 0 : 1 ) . ':' . ( $r['stock_status'] ?? '-' );
$pid   = static fn( string $id, string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$woo   = static function ( int $product ) use ( $wpdb ): string {
	clean_post_cache( $product );
	$p      = wc_get_product( $product );
	$lookup = $wpdb->get_row( $wpdb->prepare( "SELECT stock_quantity, stock_status FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $product ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return $p ? implode( '/', array( $p->get_manage_stock() ? 'yes' : 'no', (string) get_post_meta( $product, '_stock', true ), $p->get_stock_status(), null === ( $lookup['stock_quantity'] ?? null ) ? 'NULL' : (int) $lookup['stock_quantity'], $lookup['stock_status'] ?? '-' ) ) : '-';
};
$hidden = static fn( int $product ) => has_term( 'outofstock', 'product_visibility', $product ) ? 'skriven' : 'vidljiv';
$logged = static fn( string $id, string $event ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(message SEPARATOR ' | ') FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = %s", $id, $event ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// The templates as the wizard starts them: optional groups closed by default (8.9.1) are not part of them.
$tpl   = array_map( array( \ConnectByCode\Profile\Profile::class, 'settle' ), Wizard::templates() );
$scan  = static function ( string $tid, string $sid, string $name ) use ( $tpl, $fx ): array {
	$source  = current( array_filter( $tpl[ $tid ]['sources'], static fn( $s ) => $s['id'] === $sid ) );
	$source  = array_merge( array_diff_key( $source, array( 'cert' => 1 ) ), array( 'transport' => 'file', 'url' => '', 'path' => $fx . $name ) );
	$profile = Profile::from_array( array( 'id' => 'test-k874-scan', 'sources' => array( $source ) ) );

	return Probe::scan( $fx . $name, $profile, $profile->sources[0] );
};
$sum   = static fn( array $v ) => implode( '/', array( $v['records'], $v['numbers'], $v['min'] ?? '-', $v['max'] ?? '-', $v['negative'], $v['empty'] + $v['missing'] ) );

try {
	echo "== 1. Analiza vrijednosti iz lokalnih uzoraka (bez dohvata)\n";
	$ml = $scan( 'microline', 'prices', 'microline-price-full.xml' );
	$q  = $ml['values']['@quantityAvailable'] ?? array();
	$check( 'MICROLINE @quantityAvailable: zapisa/brojeva/min/max/negativnih/praznih', '5774/5774/-127983/2275/371/0', $sum( $q ) );
	$check( 'MICROLINE: posebne vrijednosti (nisu količina): različitih, -1 (118)', '64/118', count( $q['special'] ) . '/' . ( $q['special']['-1'] ?? 0 ) );
	$a = $ml['values']['@availability'] ?? array();
	$check( 'MICROLINE @availability: tekst, 296 različitih vrijednosti s brojem zapisa, bez brojeva', '296/0/ne', count( $a['values'] ) . '/' . $a['numbers'] . '/' . $yn( $a['more'] ) );
	$check( 'MICROLINE: uz posebne vrijednosti nema prijedloga (pravila dodaje korisnik, ništa se ne pretpostavlja)', '', implode( ',', array_map( static fn( $r ) => $r['op'] . $r['value'] . ':' . $r['status'], Stock::suggest( $q ) ) ) );
	$as = $scan( 'asbis', 'prices', 'asbis-PriceAvail.xml' )['values']['AVAIL'] ?? array();
	$check( 'ASBIS AVAIL: samo brojevi 0–488, bez posebnih vrijednosti', '5134/5134/0/488/0/0/0', $sum( $as ) . '/' . count( $as['special'] ) );
	$mu = $scan( 'muk', 'feed', 'muk.xml' )['values']['zaloga'] ?? array();
	$check( 'MUK zaloga: samo brojevi 0–500', '644/644/0/500/0/0/0', $sum( $mu ) . '/' . count( $mu['special'] ) );
	// The ALSO sample is synthetic in the real feed's structure (Status text, no quantity: CLAUDE.md 2k).
	$al = $scan( 'also', 'catalog', 'also-catalog.xml' )['values']['Status'] ?? array();
	$check( 'ALSO Status: samo tekst (Raspoloživo, Na upit; po učestalosti), bez brojčane količine', '30/0/Raspoloživo,Na upit', $al['records'] . '/' . $al['numbers'] . '/' . implode( ',', array_keys( $al['values'] ) ) );
	$ms = $scan( 'msan', 'prices', 'msan-prices.xml' )['values']['ProductAvailability'] ?? array();
	ksort( $ms['values'] );
	$check( 'MSAN ProductAvailability: razine 0–4 s brojem zapisa; prijedlog za status bez pretpostavljenog statusa', '0,1,2,3,4/' . array_sum( $ms['values'] ) . '/0', implode( ',', array_keys( $ms['values'] ) ) . '/' . $ms['records'] . '/' . count( array_filter( array_column( Stock::suggest( $ms ), 'status' ) ) ) );
	$view = Field_Map::view( current( array_filter( $tpl['msan']['sources'], static fn( $s ) => 'prices' === $s['id'] ) ), array( 'values' => array( 'ProductAvailability' => $ms ), 'fields' => ( new Detector() )->detect( $fx . 'msan-prices.xml' )['fields'] ), false );
	$html = cbc_test_field_map( Field_Map::html( array( $view ) ) );
	$check( 'blok zalihe: samo status, pravila predloška 0 i 1–3 (4 nije pravilo), cijeli izvor (bez oznake „dio feeda”)', 'status/4/ne', ( $html['prices']['stock']['mode'] ?? '' ) . '/' . count( $html['prices']['stock']['rules'] ?? array() ) . '/' . $yn( str_contains( $html['prices']['values']['ProductAvailability']['text'] ?? '', 'samo dio feeda' ) ) );

	echo "== 2. Brojčana količina (posebne vrijednosti, nepoznato)\n";
	$qid   = 'test-k874-q';
	$rules = array( array( 'op' => '<', 'value' => '0', 'status' => 'outofstock' ), array( 'op' => '=', 'value' => 'Na upit', 'status' => 'onbackorder' ), array( 'op' => '=', 'value' => '999', 'status' => 'instock' ) );
	$save( $qid, array( 'path' => 'q', 'mode' => 'quantity', 'rules' => $rules ) );
	$qs   = array( 'Q1' => '7', 'Q2' => '0', 'Q3' => '-1', 'Q4' => '-5', 'Q5' => '>100', 'Q6' => 'Na upit', 'Q7' => '999', 'Q8' => 'Uskoro', 'Q9' => '', 'Q10' => null );
	$feed = static fn( array $over = array() ) => implode( '', array_map( static fn( $sku, $q ) => $item( "CBC-TEST-K874-{$sku}", $q ), array_keys( array_merge( $qs, $over ) ), array_merge( $qs, $over ) ) );
	$fetch( $qid, $feed() );
	$check( 'količina 7 / 0 / -1 i -5 po pravilu „< 0” (0) / ">100" (100)', '7:1:-|0:0:-|0:0:-|0:0:-|100:1:-', implode( '|', array_map( static fn( $s ) => $st( $row( $qid, "CBC-TEST-K874-{$s}" ) ), array( 'Q1', 'Q2', 'Q3', 'Q4', 'Q5' ) ) ) );
	$check( 'posebne vrijednosti bez izmišljene količine: „Na upit” po narudžbi, 999 na zalihi', '-:0:onbackorder|-:1:instock', $st( $row( $qid, 'CBC-TEST-K874-Q6' ) ) . '|' . $st( $row( $qid, 'CBC-TEST-K874-Q7' ) ) );
	$check( 'nova vrijednost, prazno i bez ključa: nepoznato, nikad dostupno', '-:0:unknown|-:0:unknown|-:0:unknown', implode( '|', array_map( static fn( $s ) => $st( $row( $qid, "CBC-TEST-K874-{$s}" ) ), array( 'Q8', 'Q9', 'Q10' ) ) ) );
	$lg = $logged( $qid, 'unknown_stock' );
	$check( 'log: nepoznate vrijednosti po razlogu (nova vrijednost, prazno, bez ključa) s primjerom', 'da/da/da/da', $yn( str_contains( $lg, 'vrijednost bez pravila, npr. Uskoro' ) ) . '/' . $yn( str_contains( $lg, 'prazna vrijednost' ) ) . '/' . $yn( str_contains( $lg, 'zapis nema ključ' ) ) . '/' . $yn( str_contains( $lg, 'nisu dostupni za kupnju' ) ) );
	$check( 'vrijednost dobavljača sačuvana za ponovni izračun (-1, prazno = null)', '-1/null', ( $row( $qid, 'CBC-TEST-K874-Q3' )['stock_raw'] ?? '-' ) . '/' . ( array_key_exists( 'stock_raw', $row( $qid, 'CBC-TEST-K874-Q9' ) ) ? wp_json_encode( $row( $qid, 'CBC-TEST-K874-Q9' )['stock_raw'] ) : 'nema' ) );

	echo "== 3. Samo status zalihe\n";
	$sid    = 'test-k874-s';
	$srules = array( array( 'op' => '=', 'value' => 'Da', 'status' => 'instock' ), array( 'op' => '=', 'value' => 'Ne', 'status' => 'outofstock' ), array( 'op' => '=', 'value' => 'Po narudžbi', 'status' => 'onbackorder' ), array( 'op' => '>', 'value' => '0', 'status' => 'instock' ) );
	$save( $sid, array( 'path' => 'q', 'mode' => 'status', 'rules' => $srules ) );
	$ss    = array( 'S1' => 'Da', 'S2' => 'ne', 'S3' => 'Po  narudžbi', 'S4' => '3', 'S5' => 'Novo', 'S6' => '-2' );
	$sfeed = static fn( array $over = array() ) => implode( '', array_map( static fn( $sku, $q ) => $item( "CBC-TEST-K874-{$sku}", $q ), array_keys( array_merge( $ss, $over ) ), array_merge( $ss, $over ) ) );
	$fetch( $sid, $sfeed() );
	$check( 'status po pravilima (velika/mala slova i razmaci ne smetaju), broj nije količina', '-:1:instock|-:0:outofstock|-:0:onbackorder|-:1:instock', implode( '|', array_map( static fn( $s ) => $st( $row( $sid, "CBC-TEST-K874-{$s}" ) ), array( 'S1', 'S2', 'S3', 'S4' ) ) ) );
	$check( 'tekst i broj bez pravila: nepoznato (-2 nije „< 0”: takvog pravila nema)', '-:0:unknown|-:0:unknown', $st( $row( $sid, 'CBC-TEST-K874-S5' ) ) . '|' . $st( $row( $sid, 'CBC-TEST-K874-S6' ) ) );

	echo "== 4. Operatori i sukobi\n";
	$err = static function ( array $rules ): string {
		try {
			return count( Stock::check( $rules )['warnings'] ) ? 'upozorenje' : 'ok';
		} catch ( \InvalidArgumentException $e ) {
			return 'sukob';
		}
	};
	$r = static fn( string $op, string $v, string $s ) => array( 'op' => $op, 'value' => $v, 'status' => $s );
	$check( 'isti broj drukčije napisan (1 i 1,0) s dva statusa: sukob', 'sukob', $err( array( $r( '=', '1', 'instock' ), $r( '=', '1,0', 'outofstock' ) ) ) );
	$check( 'rasponi koji se preklapaju (> 0 i >= 5) s dva statusa: sukob', 'sukob', $err( array( $r( '>', '0', 'instock' ), $r( '>=', '5', 'outofstock' ) ) ) );
	$check( 'rasponi koji se dodiruju (< 0 i >= 0): bez sukoba', 'ok', $err( array( $r( '<', '0', 'outofstock' ), $r( '>=', '0', 'instock' ) ) ) );
	$check( 'isti status na preklopu: samo upozorenje', 'upozorenje', $err( array( $r( '>', '0', 'instock' ), $r( '>=', '5', 'instock' ) ) ) );
	$check( '„!= Da” i „= Ne” s dva statusa: sukob; „!= Da” i „= da”: bez sukoba', 'sukob/ok', $err( array( $r( '!=', 'Da', 'outofstock' ), $r( '=', 'Ne', 'instock' ) ) ) . '/' . $err( array( $r( '!=', 'Da', 'outofstock' ), $r( '=', 'da', 'instock' ) ) ) );
	$check( '„>” s tekstom, prazno s „!=”, bez statusa: odbijeno', 'sukob/sukob/sukob', $err( array( $r( '>', 'abc', 'instock' ) ) ) . '/' . $err( array( $r( '!=', '', 'instock' ) ) ) . '/' . $err( array( $r( '=', '1', '' ) ) ) );
	$prof = Profiles::all()[ $sid ];
	$tab  = cbc_test_field_map( Field_Map::html( Supplier_Page::mapping( Profiles::get( $sid ) )[0] ) );
	$bad  = cbc_test_field_map_post( $tab, array( 'feed' => array( 'stock' => array( 'mode' => 'status', 'rules' => array( $r( '>', '0', 'instock' ), $r( '>=', '5', 'outofstock' ) ) ) ) ) );
	$res  = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $sid, 'cbc_section' => 'mapping', 'mapping' => $bad ), $admin, true );
	$why  = (string) get_transient( 'cbc_supplier_error_' . $admin );
	$check( 'tab Mapiranje: sukob odbijen s porukom, ostaje prethodno valjano stanje', 'odbijeno/da/isto', ( preg_match( '#cbc_saved=(saved|rewrite)#', (string) $res['redirect'] ) ? 'spremljeno' : 'odbijeno' ) . '/' . $yn( str_contains( $why, '>= 5' ) ) . '/' . ( Profiles::all()[ $sid ] === $prof ? 'isto' : 'različito' ) );

	echo "== 5. Spremanje (uzorak, stari oblik, pravila)\n";
	$keys  = array( array( 'path' => 'code', 'examples' => array( 'A1' ), 'kind' => 'text' ), array( 'path' => 'title', 'examples' => array( 'Miš' ), 'kind' => 'text' ), array( 'path' => 'price', 'examples' => array( '9' ), 'kind' => 'int' ), array( 'path' => 'q', 'examples' => array( '-1' ), 'kind' => 'int' ) );
	$src   = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'title', 'cost' => 'price', 'stock' => 'q' ) );
	$vals  = array( 'q' => Stock::summary( array( 'records' => 4, 'empty' => 0, 'numbers' => 4, 'min' => -1.0, 'max' => 5.0, 'negative' => 2, 'values' => array( '5' => 2, '-1' => 2 ), 'special' => array( '-1' => 2 ), 'more' => false ), 4 ) );
	$form  = cbc_test_field_map( Field_Map::html( array( Field_Map::view( $src, array( 'fields' => $keys, 'values' => $vals ), true ) ) ) );
	$try   = static function ( array $stock ) use ( $src, $keys, $vals, $form ) {
		try {
			return Field_Map::apply( array( $src ), array( 'feed' => $keys ), json_decode( cbc_test_field_map_post( $form, array( 'feed' => array( 'stock' => $stock ) ) ), true ), array( 'feed' => $vals ) )[0]['fields']['stock'];
		} catch ( \InvalidArgumentException $e ) {
			return $e->getMessage();
		}
	};
	$open = $try( array( 'mode' => 'quantity', 'rules' => array() ) );
	$check( 'brojčana bez pravila za -1 iz uzorka: odbijeno s vrijednošću i brojem zapisa', 'da', $yn( is_string( $open ) && str_contains( $open, 'nemaju pravilo: -1 (2)' ) ) );
	$check( 's pravilom „< 0”: spremljeno kao {path, mode, rules}', '{"path":"q","mode":"quantity","rules":[{"op":"<","value":"0","status":"outofstock"}]}', wp_json_encode( $try( array( 'mode' => 'quantity', 'rules' => array( $r( '<', '0', 'outofstock' ) ) ) ) ) );
	$check( 'samo status bez pravila: odbijeno', 'da', $yn( str_contains( (string) wp_json_encode( $try( array( 'mode' => 'status', 'rules' => array() ) ) ), 'Samo status zalihe' ) ) );
	$check( 'brojčana bez pravila, uzorak bez posebnih vrijednosti: samo ključ (JSON predložaka)', '"q"', wp_json_encode( Field_Map::apply( array( $src ), array( 'feed' => $keys ), json_decode( cbc_test_field_map_post( $form, array( 'feed' => array( 'stock' => array( 'mode' => 'quantity', 'rules' => array() ) ) ) ), true ) )[0]['fields']['stock'] ) );
	$legacy = array_merge( $src, array( 'fields' => array( 'sku' => 'code', 'name' => 'title', 'cost' => 'price', 'stock' => array( 'path' => 'q', 'map' => array( '0' => 0, '1' => 5, '*' => null ) ) ) ) );
	$lv     = Field_Map::view( $legacy, array( 'fields' => $keys, 'values' => $vals ), true );
	$lform  = cbc_test_field_map( Field_Map::html( array( $lv ) ) );
	$check( 'stari oblik (mapa razina): Količina na istom ključu, upozorenje s pravilom, status s prijedlogom bez statusa, ne među „pravilima mapiranja”', 'stock/da/status/2//0', ( $lform['feed']['keys'][ $lform['feed']['by']['q'] ]['as'] ?? '' ) . '/' . $yn( str_contains( $lform['feed']['old'], '"map"' ) ) . '/' . $lform['feed']['stock']['mode'] . '/' . count( $lform['feed']['stock']['rules'] ) . '/' . implode( '', array_column( $lform['feed']['stock']['rules'], 'status' ) ) . '/' . count( $lv['rules'] ) );
	$check( 'stari oblik bez bloka zalihe (stari klijent): ostaje kakav je, ne pretvara se tiho', wp_json_encode( $legacy['fields']['stock'] ), wp_json_encode( Field_Map::apply( array( $legacy ), array( 'feed' => $keys ), array( 'feed' => array_diff_key( json_decode( cbc_test_field_map_post( $lform ), true )['feed'], array( 'stock' => 1 ) ) ) )[0]['fields']['stock'] ) );

	echo "== 6. Upis u WooCommerce (izolirani proizvodi)\n";
	$r1 = $apply( $qid );
	$p  = static fn( string $sku ) => $pid( $qid, "CBC-TEST-K874-{$sku}" );
	$check( 'brojčana: prati zalihu, količina i status kao WooCommerce (lookup isto)', 'yes/7/instock/7/instock|yes/0/outofstock/0/outofstock|yes/0/outofstock/0/outofstock', $woo( $p( 'Q1' ) ) . '|' . $woo( $p( 'Q2' ) ) . '|' . $woo( $p( 'Q3' ) ) );
	$check( 'posebne vrijednosti: bez praćenja i bez količine (lookup NULL), status pravila', 'no//onbackorder/NULL/onbackorder|no//instock/NULL/instock', $woo( $p( 'Q6' ) ) . '|' . $woo( $p( 'Q7' ) ) );
	$check( 'nepoznato: nema na zalihi, ne može se kupiti; vidljivost kao WooCommerce (skriven samo outofstock)', 'no//outofstock/NULL/outofstock/ne/skriven/vidljiv', $woo( $p( 'Q8' ) ) . '/' . $yn( wc_get_product( $p( 'Q8' ) )->is_in_stock() ) . '/' . $hidden( $p( 'Q8' ) ) . '/' . $hidden( $p( 'Q6' ) ) );
	$check( 'izričito „po narudžbi”: WooCommerce ga vodi kao narudžbu unaprijed i dopušta kupnju bilo koje količine', 'da/da/da/da', $yn( wc_get_product( $p( 'Q6' ) )->is_on_backorder() ) . '/' . $yn( wc_get_product( $p( 'Q6' ) )->is_in_stock() ) . '/' . $yn( wc_get_product( $p( 'Q6' ) )->is_purchasable() ) . '/' . $yn( wc_get_product( $p( 'Q6' ) )->has_enough_stock( 50 ) ) );
	$back = wc_get_product( $p( 'Q2' ) );
	$back->set_backorders( 'notify' );
	$back->save();
	$fetch( $qid, $feed( array( 'Q2' => '3' ) ) );
	$apply( $qid );
	$fetch( $qid, $feed( array( 'Q2' => '0' ) ) );
	$apply( $qid );
	$check( 'proizvod s dopuštenim narudžbama (postavka proizvoda): 0 je „po narudžbi”, postavka ostaje', 'yes/0/onbackorder/0/onbackorder/notify', $woo( $p( 'Q2' ) ) . '/' . wc_get_product( $p( 'Q2' ) )->get_backorders() );
	$fetch( $qid, $feed( array( 'Q2' => 'Uskoro' ) ) );
	$apply( $qid );
	$q2 = wc_get_product( $p( 'Q2' ) );
	$check( 'nepoznato na proizvodu koji je dopuštao narudžbe unaprijed: nema na zalihi, ne može se kupiti, postavka proizvoda ostaje', 'no//outofstock/NULL/outofstock/ne/ne/notify', $woo( $p( 'Q2' ) ) . '/' . $yn( $q2->is_in_stock() ) . '/' . $yn( $q2->is_on_backorder() ) . '/' . $q2->get_backorders() );
	$limit = static fn() => 5;
	add_filter( 'pre_option_woocommerce_notify_no_stock_amount', $limit );
	$fetch( $qid, $feed( array( 'Q1' => '3' ) ) );
	$apply( $qid );
	remove_filter( 'pre_option_woocommerce_notify_no_stock_amount', $limit );
	$check( 'prag trgovine „nema na zalihi” (5, samo filtrom): 3 komada nije na zalihi', 'yes/3/outofstock/3/outofstock', $woo( $p( 'Q1' ) ) );
	$check( 'globalna postavka praga nepromijenjena', wp_json_encode( $notify ), wp_json_encode( get_option( 'woocommerce_notify_no_stock_amount' ) ) );
	$fetch( $qid, $feed() );
	$apply( $qid );
	$fetch( $qid, $feed() );
	$again = $apply( $qid );
	$check( 'isti feed ponovno: nijedan upis (hash)', '0/0/0', $again['created'] . '/' . $again['offer'] . '/' . $again['content'] );
	$fetch( $qid, $feed( array( 'Q3' => '-2' ) ) );
	$same = $apply( $qid );
	$check( 'druga vrijednost dobavljača istog značenja (-1 → -2): obrađena, proizvod bez promjene', '1/yes/0/outofstock/0/outofstock', $same['offer'] . '/' . $woo( $p( 'Q3' ) ) );
	$apply( $sid );
	$s = static fn( string $sku ) => $pid( $sid, "CBC-TEST-K874-{$sku}" );
	$check( 'samo status: bez praćenja zalihe i bez količine', 'no//instock/NULL/instock|no//onbackorder/NULL/onbackorder|no//instock/NULL/instock|no//outofstock/NULL/outofstock', $woo( $s( 'S1' ) ) . '|' . $woo( $s( 'S3' ) ) . '|' . $woo( $s( 'S4' ) ) . '|' . $woo( $s( 'S5' ) ) );

	echo "== 7. Promjena načina i pravila (bez dohvata)\n";
	$etag   = Profiles::state( $sid );
	$tab    = cbc_test_field_map( Field_Map::html( Supplier_Page::mapping( Profiles::get( $sid ) )[0] ) );
	$new    = array_merge( array_slice( $srules, 0, 3 ), array( $r( '>', '0', 'onbackorder' ), $r( '=', 'Novo', 'instock' ) ) );
	$res    = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $sid, 'cbc_section' => 'mapping', 'mapping' => cbc_test_field_map_post( $tab, array( 'feed' => array( 'stock' => array( 'mode' => 'status', 'rules' => $new ) ) ) ) ), $admin, true );
	$check( 'samo pravila istog ključa: spremljeno bez ponovnog dohvata (saved), zadatak ponovnog izračuna', 'saved/da/isto', ( preg_match( '#cbc_saved=(\w+)#', (string) $res['redirect'], $m ) ? $m[1] : 'odbijeno' ) . '/' . $yn( as_has_scheduled_action( Restock::HOOK, array( $sid ) ) ) . '/' . ( Profiles::state( $sid ) === $etag ? 'isto' : 'različito' ) );
	Restock::handle( $sid );
	$check( 'ponovni izračun iz spremljenih vrijednosti: 3 po narudžbi, Novo na zalihi; log', '-:0:onbackorder|-:1:instock|da', $st( $row( $sid, 'CBC-TEST-K874-S4' ) ) . '|' . $st( $row( $sid, 'CBC-TEST-K874-S5' ) ) . '|' . $yn( str_contains( $logged( $sid, 'restocked' ), 'promijenjenih zapisa 2' ) ) );
	$re = $apply( $sid );
	$check( 'sljedeći prolaz upisuje promjenu (cijena/zaliha 2, sadržaj 0)', '2/0/no//onbackorder/NULL/onbackorder', $re['offer'] . '/' . $re['content'] . '/' . $woo( $s( 'S4' ) ) );
	$tab = cbc_test_field_map( Field_Map::html( Supplier_Page::mapping( Profiles::get( $qid ) )[0] ) );
	$res = cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $qid, 'cbc_section' => 'mapping', 'mapping' => cbc_test_field_map_post( $tab, array( 'feed' => array( 'stock' => array( 'mode' => 'status', 'rules' => array( $r( '>', '0', 'instock' ), $r( '<=', '0', 'outofstock' ), $r( '=', 'Na upit', 'onbackorder' ), $r( '=', 'Uskoro', 'outofstock' ), $r( '=', '', 'outofstock' ) ) ) ) ) ) ), $admin, true );
	Restock::handle( $qid );
	$apply( $qid );
	$check( 'količina → samo status: prestaje praćenje, stara količina obrisana (i u lookupu)', 'saved/no//instock/NULL/instock', ( preg_match( '#cbc_saved=(\w+)#', (string) $res['redirect'], $m ) ? $m[1] : 'odbijeno' ) . '/' . $woo( $p( 'Q1' ) ) );
	$check( 'pravilo za prazno preračunava i prazne zapise i zapise bez ključa (bez dohvata)', '-:0:outofstock|-:0:outofstock', $st( $row( $qid, 'CBC-TEST-K874-Q9' ) ) . '|' . $st( $row( $qid, 'CBC-TEST-K874-Q10' ) ) );

	echo "== 8. Više dobavljača\n";
	$code = $ean( '200874000001' );
	$save( 'test-k874-a', array( 'path' => 'q', 'mode' => 'status', 'rules' => array( $r( '=', 'Da', 'instock' ), $r( '=', 'Po narudžbi', 'onbackorder' ), $r( '=', 'Ne', 'outofstock' ) ) ) );
	$save( 'test-k874-b', 'q' );
	$both = static function ( string $a, string $b ) use ( $fetch, $apply, $item, $code ): void {
		$fetch( 'test-k874-a', $item( 'CBC-TEST-K874-MA', $a, '100', $code ) );
		$fetch( 'test-k874-b', $item( 'CBC-TEST-K874-MA', $b, '50', '' ) );
		$apply( 'test-k874-a' );
		$apply( 'test-k874-b' );
	};
	$winner = static fn( int $product ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT supplier FROM {$links} WHERE product_id = %d AND winner = 1", $product ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$both( 'Da', '0' );
	$mp = $pid( 'test-k874-a', 'CBC-TEST-K874-MA' );
	$check( 'jedan proizvod (isti SKU, drugi bez EAN-a); skuplji „na zalihi” (status) pobjeđuje jeftiniji bez zalihe; bez izmišljene količine', 'da/test-k874-a/no//instock/NULL/instock', $yn( $mp && $mp === $pid( 'test-k874-b', 'CBC-TEST-K874-MA' ) ) . '/' . $winner( $mp ) . '/' . $woo( $mp ) );
	$both( 'Da', '4' );
	$check( 'jeftiniji s količinom pobjeđuje: proizvod prelazi na količinu (prati zalihu)', 'test-k874-b/yes/4/instock/4/instock', $winner( $mp ) . '/' . $woo( $mp ) );
	$both( 'Po narudžbi', '0' );
	$check( 'nitko nema zalihu: „po narudžbi” ispred „nema”, proizvod bez količine po narudžbi', 'test-k874-a/no//onbackorder/NULL/onbackorder', $winner( $mp ) . '/' . $woo( $mp ) );
	$check( 'razlog pobjede u ponudama', 'da', $yn( in_array( 'jedina po narudžbi (nitko nema zalihu)', array_column( ( new \ConnectByCode\Import\Offers( new \ConnectByCode\Import\Offer_Writer() ) )->explain( $mp ), '_reason' ), true ) ) );

	echo "== 9. „Dostupno” (kategorije i brendovi)\n";
	$check( 'na zalihi (status) dostupno; po narudžbi i nepoznato nisu; količina > 0 jest', 'da/ne/ne/da', implode( '/', array_map( static fn( $d ) => $yn( Categories::available( $d ) ), array( $row( $sid, 'CBC-TEST-K874-S1' ), $row( $sid, 'CBC-TEST-K874-S3' ), $row( $qid, 'CBC-TEST-K874-Q8' ), array_merge( $row( 'test-k874-b', 'CBC-TEST-K874-MA' ), array( 'stock' => 4, 'in_stock' => true ) ) ) ) ) );

	echo "== 10. Predlošci iz lokalnih uzoraka (staging, bez uvoza)\n";
	$files = array( 'catalog' => $fx . 'microline-catalog.xml', 'prices' => $fx . 'microline-price-full.xml' );
	Profiles::save( array( 'id' => 'test-k874-ml', 'name' => 'CBC test K874 MICROLINE', 'sources' => array_map( static fn( $s ) => array_merge( $s, array( 'transport' => 'file', 'url' => '', 'path' => $files[ $s['id'] ], 'min_interval' => 0 ) ), $tpl['microline']['sources'] ) ) );
	( new Fetcher() )->run( Profiles::get( 'test-k874-ml' ), '', true, $files );
	$count = static fn( string $like ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k874-ml' AND data LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'MICROLINE (pravilo „< 0 → nema”): na zalihi 3506, količina 0 (0 i negativne) 2268, nepoznato 0, -1 kao 0: 118', '3506/2268/0/118', $count( '%"in_stock":true%' ) . '/' . $count( '%"stock":0,%' ) . '/' . $count( '%"unknown"%' ) . '/' . $count( '%"stock":0,%"stock_raw":"-1"%' ) );
	$check( 'MICROLINE #kit: 19 kompleta, svaki s cijenom i zalihom', '19', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k874-ml' AND sku LIKE '%#kit' AND data LIKE '%\"cost\":%' AND data LIKE '%\"stock_raw\":%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$mfiles = array( 'catalog' => $fx . 'msan-products.xml', 'prices' => $fx . 'msan-prices.xml' );
	Profiles::save( array( 'id' => 'test-k874-msan', 'name' => 'CBC test K874 MSAN', 'sources' => array_map( static fn( $s ) => array_merge( array_diff_key( $s, array( 'cert' => 1 ) ), array( 'transport' => 'file', 'url' => '', 'path' => $mfiles[ $s['id'] ], 'min_interval' => 0 ) ), $tpl['msan']['sources'] ) ) );
	( new Fetcher() )->run( Profiles::get( 'test-k874-msan' ), '', true, $mfiles );
	$check( 'MSAN predložak: 0 nedostupno, 1–3 dostupno (18), status 4 nepoznat (7) i u logu', '7/18/da', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k874-msan' AND data LIKE '%\"stock_status\":\"unknown\"%'" ) . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = 'test-k874-msan' AND data LIKE '%\"in_stock\":true%'" ) . '/' . $yn( str_contains( $logged( 'test-k874-msan', 'unknown_stock' ), 'broj bez pravila' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'ASBIS, MUK: obična količina bez otvorenih vrijednosti u uzorku', '0/0', count( Stock::open( Stock::spec( 'AVAIL' ), $as ) ) . '/' . count( Stock::open( Stock::spec( 'zaloga' ), $mu ) ) );
	// Since 8.8.5 the template has a rule for both statuses of the real catalog (conservative default).
	$check( 'ALSO predložak (pravilo za Raspoloživo i Na upit): nijedna vrijednost ne čeka pravilo', '0', count( Stock::open( Stock::spec( $tpl['also']['sources'][0]['fields']['stock'] ), $al ) ) );
	$check( 'MICROLINE predložak bez otvorenih vrijednosti; obična količina bi ostavila 64', '0/64', count( Stock::open( Stock::spec( $tpl['microline']['sources'][1]['fields']['stock'] ), $q ) ) . '/' . count( Stock::open( Stock::spec( '@quantityAvailable' ), $q ) ) );

	echo "== 11. Uzorak nastao prije 8.7.7.1 (pročitan djelomično): ponovna analiza iz lokalnih datoteka, bez dohvata\n";
	$ml_src = array_map( static fn( $s ) => array_merge( $s, array( 'transport' => 'file', 'url' => '', 'path' => $files[ $s['id'] ] ) ), $tpl['microline']['sources'] );
	$kept   = array();
	$found  = array();
	foreach ( $files as $sid2 => $from ) {
		$kept[ $sid2 ] = $work . '/old-' . $sid2 . '.xml';
		copy( $from, $kept[ $sid2 ] );
		$found[ $sid2 ] = array_intersect_key( ( new Detector() )->detect( $kept[ $sid2 ], '', '', 200 ), array_flip( array( 'format', 'record', 'fields' ) ) ) + array( 'records' => 200, 'cut' => false, 'categories' => array(), 'brands' => array() );
	}
	$old   = array( 'user' => $admin, 'custom' => false, 'built' => array(), 'values' => array(), 'files' => $kept, 'profile' => array( 'id' => 'test-k874-old', 'name' => 'CBC test K874 star', 'sources' => $ml_src ), 'probe' => array( 'status' => 'done', 'message' => '', 'sources' => $found ) );
	$token = 'test-k874-old';
	// The records of a file counted on their own (XMLReader, elements on the records' path), not by the probe.
	$count_rows = static function ( string $file ): int {
		$path   = explode( '/', trim( Detector::layout( $file )[1], '/' ) );
		$reader = \XMLReader::open( $file );
		$stack  = array();
		$n      = 0;
		while ( $reader->read() ) {
			if ( \XMLReader::ELEMENT === $reader->nodeType ) {
				$stack = array_slice( $stack, 0, $reader->depth );
				$stack[] = $reader->localName;
				$n      += $stack === $path ? 1 : 0;
			}
		}
		return $n;
	};
	set_transient( 'cbc_wizard_' . $token, $old, HOUR_IN_SECONDS );
	$http       = 0;
	$count_http = static function ( $pre ) use ( &$http ) {
		++$http;
		return $pre;
	};
	add_filter( 'pre_http_request', $count_http, 1 );
	try {
		Probe::scans( $old );
		$part = 'prihvaćen';
	} catch ( \RuntimeException $e ) {
		$part = 410 === $e->getCode() && str_contains( $e->getMessage(), 'samo djelomično' ) ? 'odbijen' : $e->getMessage();
	}
	$check( 'djelomično pročitan uzorak nikad se ne uzima kao cijeli izvor', 'odbijen', $part );
	$poll = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
	$check( 'otvaranje nacrta pokreće ponovnu analizu (bez mapiranja dok ne završi)', 'queued/', ( $poll['status'] ?? '' ) . '/' . ( $poll['map'] ?? '' ) );
	cbc_test_probe( $token );
	$new = (array) get_transient( 'cbc_wizard_' . $token );
	$qa  = $new['probe']['sources']['prices']['values']['@quantityAvailable'] ?? array( 'special' => array() );
	$check( 'ponovna analiza iz lokalnih datoteka: točan broj zapisa, cijela analiza zalihe (64 posebne, -1 118)', 'done/' . $count_rows( $files['catalog'] ) . '/5774/64/118', $new['probe']['status'] . '/' . ( $new['probe']['sources']['catalog']['records'] ?? 0 ) . '/' . ( $new['probe']['sources']['prices']['records'] ?? 0 ) . '/' . count( $qa['special'] ) . '/' . ( $qa['special']['-1'] ?? 0 ) );
	remove_filter( 'pre_http_request', $count_http, 1 );
	$check( 'bez poziva dobavljaču, oba izvora potpuna', '0/da/da', $http . '/' . $yn( ! empty( $new['probe']['sources']['catalog']['complete'] ) ) . '/' . $yn( ! empty( $new['probe']['sources']['prices']['complete'] ) ) );
	Probe::forget( $token, $new );

	echo "== 12. Licence: oba načina na svim paketima\n";
	$check( 'Količina nije zaključana nijednim paketom (nema novog ograničenja)', 'ne', $yn( isset( Field_Map::locked()['stock'] ) ) );
} finally {
	$removed = $clean();
	printf( "      uklonjeno: dobavljači test-k874-*, %d proizvoda, staging, veze, log, zadaci\n", $removed );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
	$check( 'nacrti čarobnjaka (i korisnikov) nepromijenjeni', $was, $drafts() );
	$check( 'JSON predložaka u profiles/ nepromijenjen', $profiles, md5( implode( '', array_map( 'md5_file', glob( CBC_PATH . 'profiles/*.json' ) ) ) ) );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k874.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
