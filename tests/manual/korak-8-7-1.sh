#!/usr/bin/env bash
# Ručna provjera koraka 8.7.1 (jednostavniji wizard i mapiranje): napredak povezivanja bez „0 B”,
# stvarni WooCommerce nazivi na hrvatskom i engleskom bez trajne promjene jezika, stabilni
# identifikatori, interna odredišta izvan izbornika, isti ključ u više odredišta (dodatni red),
# jedinstvena odredišta kroz izvore, ispravak izvora kategorija, istoimene kategorije s različitim
# roditeljima, wizard s 5 ili 6 koraka i zaseban tab Marže po brendu. Ostalo iz točke 20 pokrivaju
# postojeće skripte (korak-7, 8-3, 8-5, 8-6, js.sh) i tests/run.php.
#
# Licenca se postavlja filtrom pre_option_cbc_hub_site samo u ovom procesu (kao u korak-8-6.sh);
# svaki HTTP zahtjev presreće pre_http_request. Feedovi su lokalne privremene datoteke.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-1.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-1.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a. Dobavljači su test-k871-*, šifre CBC-TEST-K871-*, termini
# „CBC test K871 …”; na kraju se uklanjaju zajedno s proizvodima, vezama, stagingom i logom;
# proizvodi i veze pravih dobavljača uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak871)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k871.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Support\Crypto;

global $wpdb;

[ $work, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';

$links = $wpdb->prefix . 'cbc_links';
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k871-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};

// The licence of this process only: never stored, never asked of the server.
$had_option = false !== get_option( 'cbc_hub_site' );
$lic        = null;
$secret     = Crypto::encrypt( (string) wp_json_encode( array( 'token' => 'cbc-test-k871', 'key' => 'CBC-TEST-K871' ) ) );
add_filter(
	'pre_option_cbc_hub_site',
	static function ( $pre ) use ( &$lic, $secret ) {
		return null === $lic ? $pre : array( 'secret' => $secret, 'host' => 'cbc-test-k871.local', 'license' => $lic, 'activated_at' => time(), 'checked_at' => time() );
	}
);
add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test K871: bez HTTP zahtjeva' ) );
$use = static function ( ?string $plan ) use ( &$lic ): void {
	$plans = array(
		'starter'  => array( 'plan' => 'starter', 'suppliers' => 10, 'ean' => false, 'offers' => false ),
		'pro'      => array( 'plan' => 'pro', 'suppliers' => 10, 'ean' => true, 'offers' => true ),
		'business' => array( 'plan' => 'business', 'suppliers' => 10, 'ean' => true, 'offers' => true ),
	);
	$lic   = null === $plan ? null : $plans[ $plan ] + array( 'status' => 'active', 'expires_at' => 0 );
	Targets::reset();
};

$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k871-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k871-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k871-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	// Children before parents.
	$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'name__like' => 'CBC test K871' ) );
	usort( $terms, static fn( $a, $b ) => $b->parent <=> $a->parent );
	foreach ( $terms as $term ) {
		wp_delete_term( $term->term_id, 'product_cat' );
	}
	Progress::finish( 'probe_k871' );

	return count( $owned );
};

if ( $ours() || get_option( 'cbc_progress_probe_k871' ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$before = $real();
$locale = get_locale();
$wplang = (string) get_option( 'WPLANG' );
$ulang  = $admin ? (string) get_user_meta( $admin, 'locale', true ) : '';
$n      = 0;
$file   = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$row    = static fn( string $id, string $sku ) => json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ), true ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$pid    = static fn( string $id, string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$scan   = static fn( array $keys ) => array_map( static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ), array_keys( $keys ), array_values( $keys ) );
$keys   = array( 'code' => 'K1', 'name' => 'Stol', 'price' => '10', 'qty' => '3', 'marka' => 'Acme', 'grupa' => 'Namještaj', 'podgrupa' => 'Stolovi' );
$src    = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'brand' => 'marka', 'category_path' => array( 'grupa', 'podgrupa' ) ) );
$map    = static fn( array $sources, array $scans ) => cbc_test_field_map( Field_Map::html( array_map( static fn( $s ) => Field_Map::view( $s, array( 'fields' => $scans[ $s['id'] ] ), $s['id'] === Profile::main( $sources ) ), $sources ) ) );
$post   = static fn( array $sources, array $scans, array $change ) => Field_Map::apply( $sources, $scans, json_decode( cbc_test_field_map_post( $map( $sources, $scans ), $change ), true ) );
$refuse = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}

	return '-';
};
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;

try {
	echo "== Napredak povezivanja (Progress, kao Probe: bez stvarnog dohvaćanja)\n";
	$key = 'probe_k871';
	$check( 'prije prve faze', 'Uspostavljanje veze…', Progress::view( $key )['phase'] );
	Progress::start( $key, 'probe', 2 );
	Progress::phase( 'download', 0, 0, 'Katalog K871', 'catalog' );
	$v = Progress::view( $key );
	// The probe's view says which source (index; Probe::view() lists them all) and what of it (step).
	$check( 'preuzimanje prvog izvora: naziv iz konfiguracije, redni broj izvora, bez „0 B” i postotka', 'Preuzimanje izvora Katalog K871…/0/download//0', $v['phase'] . '/' . $v['source'] . '/' . $v['step'] . '/' . $v['detail'] . '/' . $v['percent'] );
	Progress::bytes( null, 0, 0 );
	$check( 'preuzimanje bez ijednog bajta (server još priprema): bez „0 B”', 'ne', $yn( str_contains( Progress::view( $key )['phase'], ' B' ) ) );
	Progress::phase( 'read' );
	$check( 'analiza istog izvora', 'Analiza izvora Katalog K871…/0/read', Progress::view( $key )['phase'] . '/' . Progress::view( $key )['source'] . '/' . Progress::view( $key )['step'] );
	Progress::phase( 'download', 0, 1, '', 'price_stock' );
	$check( 'drugi izvor bez naziva, uloga cjenik', 'Preuzimanje cjenika…/1/download', Progress::view( $key )['phase'] . '/' . Progress::view( $key )['source'] . '/' . Progress::view( $key )['step'] );
	Progress::phase( 'join' );
	$check( 'spajanje izvora', 'Spajanje izvora…/join/da', Progress::view( $key )['phase'] . '/' . Progress::view( $key )['step'] . '/' . $yn( Progress::view( $key )['busy'] ) );
	Progress::finish( $key );
	$check( 'napredak obrisan po završetku', 'ne', $yn( false !== get_option( 'cbc_progress_' . $key ) ) );

	echo "== WooCommerce nazivi po jeziku (switch_to_locale, jezik shopa se ne mijenja)\n";
	$ids = array();
	foreach ( array( 'hr', 'en_US' ) as $lang ) {
		switch_to_locale( $lang );
		Targets::reset();
		$c = Field_Map::choices();
		$check( "{$lang}: SKU, GTIN, Količina/Quantity, naziv, kratki opis, težina, slika, galerija iz prijevoda WooCommercea", 'da', $yn( __( 'SKU', 'woocommerce' ) === $c['sku']['label'] && __( 'GTIN, UPC, EAN, or ISBN', 'woocommerce' ) === $c['ean']['label'] && __( 'Quantity', 'woocommerce' ) === $c['stock']['label'] && __( 'Product name', 'woocommerce' ) === $c['name']['label'] && __( 'Product short description', 'woocommerce' ) === $c['short_description']['label'] && __( 'Weight', 'woocommerce' ) === $c['weight']['label'] && __( 'Product image', 'woocommerce' ) === $c['image']['label'] && __( 'Product gallery', 'woocommerce' ) === $c['gallery']['label'] ) );
		$check( "{$lang}: brend i oznake po registriranim nazivima taksonomija", 'da', $yn( ( taxonomy_exists( 'product_brand' ) ? get_taxonomy( 'product_brand' )->labels->singular_name : __( 'Brand', 'woocommerce' ) ) === $c['brand']['label'] && ( taxonomy_exists( 'product_tag' ) ? get_taxonomy( 'product_tag' )->labels->name : __( 'Tags', 'woocommerce' ) ) === $c['tag']['label'] ) );
		$labels[ $lang ] = $c['stock']['label'];
		$ids[ $lang ]    = array_keys( $c );
		restore_previous_locale();
	}
	Targets::reset();
	$check( 'isti identifikatori odredišta na oba jezika', 'da', $yn( $ids['hr'] === $ids['en_US'] ) );
	$check( 'hrvatski prijevod WooCommercea učitan: Količina ≠ Quantity (ili prijevod nije instaliran)', 'da', $yn( $labels['hr'] !== $labels['en_US'] || ! is_file( WP_LANG_DIR . '/plugins/woocommerce-hr.mo' ) ) );
	$check( 'jezik shopa i administratora nepromijenjen', "{$locale}/{$wplang}/{$ulang}", get_locale() . '/' . get_option( 'WPLANG' ) . '/' . ( $admin ? get_user_meta( $admin, 'locale', true ) : '' ) );
	$check( 'interna odredišta nisu u izborniku: kategorija, zamjenski opis, razine kategorija', 'ne/ne/ne', $yn( isset( Field_Map::choices()['category_path'] ) ) . '/' . $yn( (bool) array_filter( array_keys( Field_Map::choices() ), static fn( $id ) => str_contains( $id, 'fallback' ) ) ) . '/' . $yn( (bool) array_filter( array_keys( Field_Map::choices() ), static fn( $id ) => (bool) preg_match( '/^cat\d|category_\d|level/', $id ) ) ) );
	$check( 'nabavna cijena ostaje podatak ponude (ne WooCommerceova prodajna cijena)', 'Nabavna cijena/offer', Field_Map::choices()['cost']['label'] . '/' . Field_Map::choices()['cost']['write'] );

	echo "== Isti ključ u više odredišta (dodatni red)\n";
	$use( 'business' );
	$scans = array( 'feed' => $scan( $keys ) );
	$out   = $post( array( $src ), $scans, array( 'feed' => array( 'more' => array( array( 'key' => 'name', 'as' => 'short_description' ) ) ) ) )[0];
	$check( 'naziv i kratki opis iz istog ključa', 'name/name', ( $out['fields']['name'] ?? '' ) . '/' . ( $out['fields']['short_description'] ?? '' ) );
	$view = $map( array( $out ), $scans )['feed'];
	$check( 'ponovno učitan: dodatni red s ključem, primjerom i odredištem; gumb za dodavanje', 'name/short_description/da', ( $view['more'][0]['label'] ?? '' ) . '/' . ( $view['more'][0]['as'] ?? '' ) . '/' . $yn( $view['add'] ) );
	$check( 'spremanje bez izmjena: isti JSON', 'isto', wp_json_encode( $out ) === wp_json_encode( $post( array( $out ), $scans, array() )[0] ) ? 'isto' : 'različito' );
	$msg = $refuse( static fn() => $post( array( $src ), $scans, array( 'feed' => array( 'more' => array( array( 'key' => 'marka', 'as' => 'name' ) ) ) ) ) );
	$check( 'jedinstveno odredište na drugom ključu istog izvora (dodatni red): odbijeno s porukom', 'da', $yn( str_contains( $msg, 'odabrano na dva ključa' ) && str_contains( $msg, 'marka' ) ) );
	$msg = $refuse( static fn() => $post( array( $src ), $scans, array( 'feed' => array( 'marka' => 'name' ) ) ) );
	$check( 'jedinstveno odredište na dva ključa istog izvora (osnovni retci): odbijeno s porukom', 'da', $yn( str_contains( $msg, 'odabrano na dva ključa' ) ) );
	$lists = $post( array( $src ), $scans, array( 'feed' => array( 'grupa' => 'tag', 'more' => array( array( 'key' => 'marka', 'as' => 'tag' ) ) ) ) )[0]['fields'];
	$check( 'popis (oznake) iz dva ključa istog izvora ostaje dopušten (redom ključeva)', '["marka","grupa"]', wp_json_encode( $lists['tags'] ?? null ) );

	$id = 'test-k871-multi';
	Profiles::save( array( 'id' => $id, 'sources' => array( array_merge( $out, array( 'transport' => 'file', 'record' => '/r/p' ) ) ) ) );
	$item = static fn( string $sku, string $a, string $b, string $name = 'Stol' ) => "<p><code>{$sku}</code><name>CBC test K871 {$name}</name><price>10</price><qty>3</qty><marka>Acme</marka><grupa>CBC test K871 {$a}</grupa><podgrupa>CBC test K871 {$b}</podgrupa></p>";
	( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $item( 'CBC-TEST-K871-1', 'A', 'Kabeli' ) . $item( 'CBC-TEST-K871-2', 'B', 'Kabeli', 'Kabel' ) ) ) );
	$r1 = $row( $id, 'CBC-TEST-K871-1' );
	$check( 'normalizirano: isti ključ u nazivu i kratkom opisu', 'CBC test K871 Stol/CBC test K871 Stol', ( $r1['name'] ?? '' ) . '/' . ( $r1['short_description'] ?? '' ) );

	echo "== Istoimene kategorije s različitim roditeljima\n";
	$rules = Rules::for( Profiles::get( $id ) );
	$rules->set_default( 0.2 );
	$rules->set_unmapped( 'mirror' );
	$rules->set_category( array( 'CBC test K871 A', 'CBC test K871 Kabeli' ), array( 'margin' => 0.1 ) );
	$rules->set_category( array( 'CBC test K871 B', 'CBC test K871 Kabeli' ), array( 'margin' => 0.3 ) );
	$rules->save();
	$rules = Rules::for( Profiles::get( $id ) );
	$check( 'zasebne marže po putanji', '0.1/0.3', $rules->margin( '', '', array( 'CBC test K871 A', 'CBC test K871 Kabeli' ) )['margin'] . '/' . $rules->margin( '', '', array( 'CBC test K871 B', 'CBC test K871 Kabeli' ) )['margin'] );
	( new Applier() )->run( Profiles::get( $id ) );
	$t1 = wp_get_object_terms( $pid( $id, 'CBC-TEST-K871-1' ), 'product_cat' );
	$t2 = wp_get_object_terms( $pid( $id, 'CBC-TEST-K871-2' ), 'product_cat' );
	$parent = static fn( $terms ) => $terms ? get_term( $terms[0]->parent )->name ?? '' : '';
	$check( 'preslikane kategorije: isti naziv, različiti termini pod različitim roditeljima', 'CBC test K871 Kabeli/CBC test K871 Kabeli/različiti/CBC test K871 A/CBC test K871 B', ( $t1[0]->name ?? '' ) . '/' . ( $t2[0]->name ?? '' ) . '/' . ( ( $t1[0]->term_id ?? 0 ) !== ( $t2[0]->term_id ?? 0 ) ? 'različiti' : 'isti' ) . '/' . $parent( $t1 ) . '/' . $parent( $t2 ) );

	echo "== Izvor kategorija (neobavezna korekcija)\n";
	$c = Field_Map::category( $src, array( 'fields' => $scans['feed'] ) );
	$check( 'automatski prepoznate razine', 'grupa,podgrupa', implode( ',', $c['levels'] ?? array() ) );
	$fixed = $post( array( $src ), $scans, array( 'feed' => array( 'category' => array( 'levels' => array( 'podgrupa' ), 'split' => '' ) ) ) )[0];
	$check( 'korekcija na jednu razinu', '"podgrupa"', wp_json_encode( $fixed['fields']['category_path'] ?? null ) );
	$fixed = $post( array( $src ), $scans, array( 'feed' => array( 'category' => array( 'levels' => array( 'grupa', 'podgrupa', 'marka' ), 'split' => '/' ) ) ) )[0];
	$check( 'tri razine s razdjelnikom (bez ograničenja dubine)', 3, count( $fixed['fields']['category_path'] ?? array() ) );
	$check( 'bez korekcije: postojeća putanja ostaje', wp_json_encode( $src['fields']['category_path'] ), wp_json_encode( $post( array( $src ), $scans, array() )[0]['fields']['category_path'] ?? null ) );
	$check( 'nepoznat ključ odbijen', 'da', $yn( '-' !== $refuse( static fn() => $post( array( $src ), $scans, array( 'feed' => array( 'category' => array( 'levels' => array( 'nema' ), 'split' => '' ) ) ) ) ) ) );

	echo "== Jedinstvena odredišta kroz izvore\n";
	$prices = array( 'id' => 'cijene', 'role' => 'price_stock', 'format' => 'xml', 'join' => 'sku', 'fields' => array( 'sku' => 'sifra' ) );
	$two    = array( $src, $prices );
	$scans2 = $scans + array( 'cijene' => $scan( array( 'sifra' => 'K1', 'vpc' => '9', 'naziv' => 'Stol', 'oznaka' => 'Novo' ) ) );
	$msg    = $refuse( static fn() => $post( $two, $scans2, array( 'cijene' => array( 'naziv' => 'name' ) ) ) );
	$check( 'naziv u drugom izvoru odbijen na serveru s razlogom (naziv izvora, ne id)', 'da', $yn( '-' !== $msg && str_contains( $msg, 'iz izvora katalog' ) ) );
	$both = $post( $two, $scans2, array( 'cijene' => array( 'oznaka' => 'tag' ) ) );
	$check( 'popis (oznake) smije iz više izvora', '"oznaka"', wp_json_encode( $both[1]['fields']['tags'] ?? null ) );

	echo "== Koraci wizarda i tab Marže po brendu po licenci\n";
	$use( 'starter' );
	$check( 'Starter: 5 koraka bez marži po brendu; bez taba', 'source,connect,mapping,categories,summary/ne', implode( ',', array_keys( Wizard::steps() ) ) . '/' . $yn( isset( Supplier_Page::tabs()['brands'] ) ) );
	$form = static fn( string $section, array $p ) => cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => $section ) + $p, $admin, true );
	$k    = static fn( string ...$levels ) => Rules::key( $levels );
	$rows = static fn( array $margins ) => array( 'brands' => wp_json_encode( array_map( static fn( $key, $m ) => array( 'key' => $key, 'margin' => $m ), array_keys( $margins ), $margins ) ) );
	$check( 'Starter: spremanje taba brendova odbijeno', 400, $form( 'brands', $rows( array( $k( 'Acme' ) => '50' ) ) )['status'] );
	$use( 'business' );
	$check( 'Business: 6 koraka s maržama po brendu; tab postoji', 'source,connect,mapping,categories,brands,summary/da', implode( ',', array_keys( Wizard::steps() ) ) . '/' . $yn( isset( Supplier_Page::tabs()['brands'] ) ) );

	echo "== Marže po brendu: cijeli brend, brend u kategoriji i potkategoriji, nasljeđivanje, 0 %\n";
	$A    = 'CBC test K871 A';
	$B    = 'CBC test K871 B';
	$bit  = static fn( string $sku, string $brand, string $a, string $b ) => "<p><code>{$sku}</code><name>CBC test K871 {$sku}</name><price>10</price><qty>3</qty><marka>{$brand}</marka><grupa>CBC test K871 {$a}</grupa><podgrupa>CBC test K871 {$b}</podgrupa></p>";
	$feed = $file( $bit( 'CBC-TEST-K871-1', 'Acme', 'A', 'Kabeli' ) . $bit( 'CBC-TEST-K871-2', 'ACME', 'B', 'Kabeli' ) . $bit( 'CBC-TEST-K871-3', 'Acme', 'A', 'Stolovi' ) . $bit( 'CBC-TEST-K871-4', 'Beta', 'A', 'Kabeli' ) . $bit( 'CBC-TEST-K871-5', 'Acme', 'C', 'Ostalo' ) );
	( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $feed ) );
	$tree = Categories::brands( $id, Rules::for( Profiles::get( $id ) ) );
	$check( 'stablo brendova iz staginga: brend (dvije pisanja = jedan), kategorije i potkategorije pod njim', 'Acme:4/Beta:1/' . $k( 'Acme', $A, 'Kabeli' ) . ':1', 'Acme:' . ( $tree[ $k( 'Acme' ) ]['count'] ?? 0 ) . '/Beta:' . ( $tree[ $k( 'Beta' ) ]['count'] ?? 0 ) . '/' . ( isset( $tree[ $k( 'Acme', $A, 'CBC test K871 Kabeli' ) ] ) ? $k( 'Acme', $A, 'Kabeli' ) : '-' ) . ':' . ( $tree[ $k( 'Acme', $A, 'CBC test K871 Kabeli' ) ]['count'] ?? 0 ) );
	$r = $form( 'brands', $rows( array( $k( 'Acme' ) => '15', $k( 'Acme', $A ) => '8', $k( 'Acme', $A, 'CBC test K871 Kabeli' ) => '6', $k( 'Acme', $B, 'CBC test K871 Kabeli' ) => '0', $k( 'Beta' ) => '', 'nepostojeci' => '40' ) ) );
	$rules = Rules::for( Profiles::get( $id ) );
	$m     = static fn( Rules $rules, string $sku, string $brand, string $a, string $b ) => implode( ':', $rules->margin( $sku, $brand, array( "CBC test K871 {$a}", "CBC test K871 {$b}" ) ) );
	$check( 'tab sprema stablo (nepoznat redak i prazni se ne spremaju)', '302/acme', $r['status'] . '/' . implode( ',', array_keys( $rules->data['brands'] ) ) );
	$check( 'brend u potkategoriji', '0.06:brand_category', $m( $rules, 'CBC-TEST-K871-1', 'Acme', 'A', 'Kabeli' ) );
	$check( 'brend u kategoriji: potkategorija bez pravila nasljeđuje pravilo brenda nadređene', '0.08:brand_category', $m( $rules, 'CBC-TEST-K871-3', 'Acme', 'A', 'Stolovi' ) );
	$check( 'istoimena kategorija pod drugim roditeljem: vlastito pravilo, eksplicitnih 0 %', '0:brand_category', $m( $rules, 'CBC-TEST-K871-2', 'ACME', 'B', 'Kabeli' ) );
	$check( 'brend bez pravila za kategoriju: marža cijelog brenda', '0.15:brand', $m( $rules, 'CBC-TEST-K871-5', 'Acme', 'C', 'Ostalo' ) );
	$check( 'brend bez marže: marža kategorije', '0.1:category', $m( $rules, 'CBC-TEST-K871-4', 'Beta', 'A', 'Kabeli' ) );

	$vat   = 'yes' === get_option( 'woocommerce_prices_include_tax' ) ? 1 + Pricing::vat() / 100 : 1;
	$price = static fn( string $sku ) => (string) wc_get_product( $pid( $id, $sku ) )->get_regular_price();
	$want  = static fn( float $margin ) => (string) round( 10 * ( 1 + $margin ) * $vat, 2 );
	$prices = static fn() => implode( '/', array_map( $price, array( 'CBC-TEST-K871-1', 'CBC-TEST-K871-2', 'CBC-TEST-K871-3', 'CBC-TEST-K871-4', 'CBC-TEST-K871-5' ) ) );
	( new Applier() )->run( Profiles::get( $id ) );
	$check( 'cijene po pravilima (Pricing, ista formula i PDV)', implode( '/', array_map( $want, array( 0.06, 0, 0.08, 0.1, 0.15 ) ) ), $prices() );
	$calls = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(run) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$hash  = Rules::for( Profiles::get( $id ) )->hash();
	$form( 'brands', $rows( array( $k( 'Acme', $A, 'CBC test K871 Kabeli' ) => '' ) ) );
	$check( 'promjena marže mijenja otisak pravila (ponovni izračun)', 'da', $yn( $hash !== Rules::for( Profiles::get( $id ) )->hash() ) );
	( new Applier() )->run( Profiles::get( $id ) );
	$check( 'obrisana marža potkategorije: nasljeđuje kategoriju brenda; nova cijena bez novog dohvaćanja', $want( 0.08 ) . '/' . $calls, $price( 'CBC-TEST-K871-1' ) . '/' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(run) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s", $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'ostali retci istog spremanja nepromijenjeni (spremaju se samo poslani)', '0.15/0.08/0', implode( '/', array( Rules::for( Profiles::get( $id ) )->data['brands']['acme']['margin'], ...array_values( array_column( Rules::for( Profiles::get( $id ) )->data['brands']['acme']['categories'], 'margin' ) ) ) ) );

	echo "== Prioritet i očuvanje pravila\n";
	$r     = $form( 'categories', array( 'margin' => '20', 'unmapped' => 'mirror', 'categories' => '[]', 'skus' => array( 'name' => array( 'CBC-TEST-K871-1' ), 'margin' => array( '50' ) ) ) );
	$saved = Rules::for( Profiles::get( $id ) );
	$check( 'tab Kategorije i marže sprema artikle; marže brendova (i u kategorijama) i kategorija ostaju', '302/0.15/2/0.1', $r['status'] . '/' . ( $saved->data['brands']['acme']['margin'] ?? '-' ) . '/' . count( $saved->data['brands']['acme']['categories'] ?? array() ) . '/' . $saved->category( array( $A, 'CBC test K871 Kabeli' ) )['margin'] );
	$check( 'marža artikla ispred brenda u kategoriji', '0.5:sku', $m( $saved, 'CBC-TEST-K871-1', 'Acme', 'A', 'Kabeli' ) );
	$form( 'brands', $rows( array( $k( 'Acme' ) => '16' ) ) );
	$saved = Rules::for( Profiles::get( $id ) );
	$check( 'tab Marže po brendu ne dira artikle, kategorije ni zadanu maržu', '0.5/0.1/0.2/0.16', ( $saved->data['skus']['CBC-TEST-K871-1'] ?? '-' ) . '/' . $saved->category( array( $A, 'CBC test K871 Kabeli' ) )['margin'] . '/' . $saved->default_margin() . '/' . $saved->data['brands']['acme']['margin'] );
	ob_start();
	$_GET = array( 'supplier' => $id, 'tab' => 'brands' );
	wp_set_current_user( $admin );
	Supplier_Page::render();
	$html = (string) ob_get_clean();
	$_GET = array();
	$data = preg_match( '#<script type="application/json" data-cattree-data>(.*?)</script>#s', $html, $mm ) ? json_decode( $mm[1], true ) : array();
	$shown = array_column( $data['nodes'] ?? array(), 'margin', 'key' );
	$check( 'tab nakon spremanja: stablo brendova s maržama (prazno = nasljeđuje)', 'brands/16/8//0/', ( $data['kind'] ?? '' ) . '/' . ( $shown[ $k( 'Acme' ) ] ?? '-' ) . '/' . ( $shown[ $k( 'Acme', $A ) ] ?? '-' ) . '/' . ( $shown[ $k( 'Acme', $A, 'CBC test K871 Kabeli' ) ] ?? '-' ) . '/' . ( $shown[ $k( 'Acme', $B, 'CBC test K871 Kabeli' ) ] ?? '-' ) . '/' . ( $shown[ $k( 'Beta' ) ] ?? '-' ) );

	echo "== Licenca: smanjenje i povećanje paketa\n";
	$use( 'starter' );
	$rules = Rules::for( Profiles::get( $id ) );
	$check( 'Starter: pravila brendova ostaju spremljena, ne primjenjuju se (artikl ni brend)', 'da/0.1:category/0.2:default', $yn( isset( $rules->data['brands']['acme']['categories'] ) ) . '/' . $m( $rules, 'CBC-TEST-K871-1', 'Acme', 'A', 'Kabeli' ) . '/' . $m( $rules, 'CBC-TEST-K871-5', 'Acme', 'C', 'Ostalo' ) );
	( new Applier() )->run( Profiles::get( $id ) );
	$check( 'Starter: cijene ponovno izračunate bez marži brenda', $want( 0.1 ) . '/' . $want( 0.2 ), $price( 'CBC-TEST-K871-1' ) . '/' . $price( 'CBC-TEST-K871-5' ) );
	$use( 'pro' );
	$rules = Rules::for( Profiles::get( $id ) );
	$check( 'Pro: brend i brend u kategoriji aktivni, artikl nije', '0.08:brand_category/0.16:brand', $m( $rules, 'CBC-TEST-K871-1', 'Acme', 'A', 'Kabeli' ) . '/' . $m( $rules, 'CBC-TEST-K871-5', 'Acme', 'C', 'Ostalo' ) );
	$use( 'business' );
	( new Applier() )->run( Profiles::get( $id ) );
	$check( 'Business ponovno: pravila opet vrijede, cijene bez novog dohvaćanja', $want( 0.5 ) . '/' . $want( 0.16 ), $price( 'CBC-TEST-K871-1' ) . '/' . $price( 'CBC-TEST-K871-5' ) );
} finally {
	$use( null );
	$removed = $clean();
	Targets::reset();
	printf( "      uklonjeno: dobavljači test-k871-*, %d proizvoda, testne kategorije\n", $removed );
	$check( 'lokalna licenca nije spremljena (opcija kao prije)', $had_option ? 'da' : 'ne', false !== get_option( 'cbc_hub_site' ) ? 'da' : 'ne' );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k871.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
