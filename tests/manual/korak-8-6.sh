#!/usr/bin/env bash
# Ručna provjera koraka 8.6 (licencna ograničenja): matrica paketa Starter, Pro, Business i
# proširenog mapiranja (admin), istekla licenca i rad bez licence; prikaz (izbornik, prekidači
# Brenda), serversko odbijanje, upis, očuvanje mapiranja pri smanjenju paketa i ponovni upis pri
# povećanju; broj dobavljača, marže po brendu i artiklu, EAN i pravilo pobjednika.
#
# LOKALNA LICENCNA KONTROLA: licenca se postavlja filtrom pre_option_cbc_hub_site samo u ovom
# procesu (u bazu se ne upisuje), a svaki HTTP zahtjev presreće pre_http_request (licencni server
# se nikad ne zove). Razvojni način (Offers::dev(): bez aktivne licence, izvan produkcije, u git
# kopiji s tests/run.php) otvara sve; distribucija nema tests/ (.gitattributes export-ignore), pa se
# njezino ponašanje provjerava tako da se tests/run.php privremeno preimenuje (vraća se uvijek,
# i --reset vraća ostatak prekinutog pokretanja). Stvarni licencni server i potpis ostaju za 1b.
# ACF i YITH se koriste stvarno kad su aktivni; taksonomija cbc_k86_serija je uvijek testna.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-6.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-6.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog
# dobavljača: feedovi su lokalne privremene datoteke. Dobavljači su test-k86-*, šifre CBC-TEST-K86-*,
# ACF grupa group_cbck86, termini „CBC test K86 …”; na kraju se uklanjaju zajedno s proizvodima,
# vezama, stagingom i logom; proizvodi i veze pravih dobavljača uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak86)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k86.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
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
$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k86-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};

// The licence of this process only: never stored, never asked of the server.
$had_option = false !== get_option( 'cbc_hub_site' );
$lic        = null;
$secret     = Crypto::encrypt( (string) wp_json_encode( array( 'token' => 'cbc-test-k86', 'key' => 'CBC-TEST-K86' ) ) );
$reads      = 0;
$http       = 0;
add_filter(
	'pre_option_cbc_hub_site',
	static function ( $pre ) use ( &$lic, &$reads, $secret ) {
		++$reads;

		return null === $lic ? $pre : array( 'secret' => $secret, 'host' => 'cbc-test-k86.local', 'license' => $lic, 'activated_at' => time(), 'checked_at' => time() );
	}
);
add_filter(
	'pre_http_request',
	static function () use ( &$http ) {
		++$http;

		return new \WP_Error( 'http_request_failed', 'CBC test K86: licencni server se ne zove' );
	}
);
$plans = array(
	'starter'    => array( 'plan' => 'starter', 'suppliers' => 1, 'ean' => false, 'offers' => false ),
	'pro'        => array( 'plan' => 'pro', 'suppliers' => 2, 'ean' => true, 'offers' => true ),
	'business'   => array( 'plan' => 'business', 'suppliers' => 4, 'ean' => true, 'offers' => true ),
	'starter+ex' => array( 'plan' => 'starter', 'suppliers' => 1, 'ean' => false, 'offers' => false, 'extended' => true ),
	// Starter features with room for every test supplier (supplier_cap), so a feature check is never a supplier-limit refusal.
	'starter10'  => array( 'plan' => 'starter', 'suppliers' => 10, 'ean' => false, 'offers' => false ),
);
$use = static function ( ?string $plan, string $status = 'active' ) use ( &$lic, $plans ): void {
	$lic = null === $plan ? null : $plans[ $plan ] + array( 'status' => $status, 'expires_at' => 0 );
	Targets::reset();
};

// Test taxonomy (always) and a real ACF group when ACF is active.
$serija = 'cbc_k86_serija';
register_taxonomy( $serija, 'product', array( 'hierarchical' => true, 'show_ui' => true, 'labels' => array( 'name' => 'CBC test serije K86', 'singular_name' => 'CBC test serija K86' ) ) );
$yith = taxonomy_exists( 'yith_product_brand' ) ? 'yith_product_brand' : '';
$acf  = function_exists( 'acf_import_field_group' );
$akey = 'group_cbck86';

// Meta keys through the existing filter: one of our own, ACF's value key (bypass attempt) and its protected reference key.
add_filter( 'cbc_meta_targets', static fn( $keys ) => $keys + array( 'k86_meta' => 'CBC test K86 meta', 'k86_acf_text' => 'CBC test K86 ACF kao meta', '_k86_acf_text' => 'CBC test K86 zaštićeni' ) );
$meta_id   = 'meta:k86_meta';
$acfmeta   = 'meta:k86_acf_text';
$dist      = CBC_PATH . 'tests/run.php';
$dist_away = CBC_PATH . 'tests/run.php.k86';
if ( is_file( $dist_away ) && '1' === $reset ) {
	rename( $dist_away, $dist );
}

$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k86-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours, $serija, $acf, $akey ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k86-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k86-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( array_filter( array( $serija, 'product_brand', 'yith_product_brand' ), 'taxonomy_exists' ) as $taxonomy ) {
		foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'name__like' => 'CBC test K86' ) ) as $term ) {
			wp_delete_term( $term->term_id, $taxonomy );
		}
	}
	$group = $acf ? acf_get_field_group( $akey ) : null;
	if ( $group && ! empty( $group['ID'] ) ) {
		acf_delete_field_group( $group['ID'] );
	}

	return count( $owned );
};

if ( $ours() || ( $acf && acf_get_field_group( $akey ) ) || is_file( $dist_away ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$before = $real();
$n      = 0;
$file   = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$save   = static function ( string $id, array $fields ): Profile {
	$profile = Profiles::save( array( 'id' => $id, 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => $fields ) ) ) );
	$rules   = Rules::for( $profile, true, true );
	$rules->set_default( 0.2 );
	$rules->save();

	return $profile;
};
$fetch  = static fn( string $id, string $xml ) => ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $xml ) ) )[0] ?? array();
$apply  = static fn( string $id ) => ( new Applier() )->run( Profiles::get( $id ) );
$pid    = static fn( string $id, string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$names  = static fn( int $id, string $taxonomy ) => implode( ',', wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names', 'orderby' => 'name' ) ) );
$log    = static fn( string $id, string $event ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(message SEPARATOR ' | ') FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = %s", $id, $event ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$item   = static fn( string $sku, string $inner, string $price = '100' ) => "<p><code>{$sku}</code><name>CBC test K86 {$sku}</name><price>{$price}</price><qty>3</qty>{$inner}</p>";
$scan   = array_map( static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ), array( 'code', 'name', 'price', 'qty', 'serija', 'marka', 'jamstvo', 'oznaka' ), array( 'A1', 'Stol', '10', '3', 'S1', 'Acme', '2', 'M1' ) );
$src    = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
$post   = static fn( array $fields, array $change ) => Field_Map::apply( array( array_merge( $src, array( 'fields' => $fields ) ) ), array( 'feed' => $scan ), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( array( Field_Map::view( array_merge( $src, array( 'fields' => $fields ) ), array( 'fields' => $scan ), true, 'saved' ) ) ) ), array( 'feed' => $change ) ), true ) )[0]['fields'];
$refuse = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}

	return '-';
};

try {
	if ( $acf ) {
		acf_import_field_group( array( 'key' => $akey, 'title' => 'CBC test K86', 'active' => true, 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ) ) ), 'fields' => array( array( 'key' => 'field_cbck86_text', 'label' => 'CBC test K86 jamstvo', 'name' => 'k86_acf_text', 'type' => 'text' ) ) ) );
	}
	$acf_id = 'acf:field_cbck86_text';
	$tax_id = 'tax:' . $serija;
	$S      = $acf ? '' : ' [ACF nije aktivan: samo taksonomije]';

	echo "== Matrica paketa (izvor: hub cbc_license_plans i cjenik; License čita lokalno stanje)\n";
	$expect = array(
		'starter'    => 'starter/1/ne/ne/ne/ne/ne/ne/ne',
		'pro'        => 'pro/2/da/ne/da/da/ne/ne/ne',
		'business'   => 'business/4/da/da/da/da/da/da/da',
		'starter+ex' => 'starter/1/ne/ne/ne/ne/da/da/da',
	);
	foreach ( $expect as $plan => $row ) {
		$use( $plan );
		$check( "{$plan}: plan, dobavljači, marža brenda, marža artikla, EAN, pravilo pobjednika, prošireno, ACF, taksonomije", $row, implode( '/', array( License::plan(), License::suppliers_limit(), $yn( License::allows_brand_margin() ), $yn( License::allows_article_margin() ), $yn( License::allows_ean() ), $yn( License::allows_offers() ), $yn( License::allows_extended_targets() ), $yn( License::allows_acf() ), $yn( License::allows_plugin_taxonomies() ) ) ) );
	}

	echo "== Prikaz: izbornik, zaključane opcije, prekidači Brenda\n";
	foreach ( array( 'starter' => false, 'pro' => false, 'business' => true, 'starter+ex' => true ) as $plan => $ext ) {
		$use( $plan );
		$c    = Field_Map::choices();
		$lock = Field_Map::locked();
		$html = Field_Map::html( array( Field_Map::view( $src, array( 'fields' => $scan ), true, 'saved' ) ) );
		$want = $ext ? 'da/' . ( $acf ? 'da' : '-' ) . '/ne/ne' : 'ne/' . ( $acf ? 'ne' : '-' ) . '/da/da';
		$check( "{$plan}: dodatna taksonomija i ACF ponuđeni / zaključani u izborniku s razlogom", $want, $yn( isset( $c[ $tax_id ] ) ) . '/' . ( $acf ? $yn( isset( $c[ $acf_id ] ) ) : '-' ) . '/' . $yn( isset( $lock[ $tax_id ] ) ) . '/' . $yn( (bool) preg_match( '#<option value="' . preg_quote( $tax_id, '#' ) . '" disabled data-fieldmap-locked>[^<]*viši paket licence#', $html ) ) );
		$check( "{$plan}: prekidač taksonomije u postavkama Brenda", $ext ? 'otključan' : 'zaključan', preg_match( '#value="' . $serija . '" data-fieldmap-taxonomy data-fieldmap-locked disabled#', $html ) ? 'zaključan' : ( str_contains( $html, 'value="' . $serija . '" data-fieldmap-taxonomy>' ) || str_contains( $html, 'value="' . $serija . '" data-fieldmap-taxonomy checked=' ) ? 'otključan' : '?' ) );
		$check( "{$plan}: standardna polja, globalni atributi, lokalna svojstva i WooCommerce brendovi bez ograničenja; zaključani su samo tax/acf/meta", 'da/da/da/da', $yn( isset( $c['name'], $c['brand'], $c['attribute'], $c['tag'], $c['cost'], $c['stock'], $c['ean'] ) ) . '/' . $yn( ! array_filter( array_keys( $c ), static fn( $id ) => str_starts_with( $id, 'attr:' ) && isset( $lock[ $id ] ) ) && ! array_filter( array_keys( $lock ), static fn( $id ) => str_starts_with( $id, 'attr:' ) ) ) . '/' . $yn( str_contains( $html, 'value="product_brand" data-fieldmap-taxonomy checked=' ) || ! taxonomy_exists( 'product_brand' ) ) . '/' . $yn( ! array_filter( array_keys( $lock ), static fn( $id ) => ! preg_match( '/^(tax|acf|meta):/', $id ) ) ) );
		$check( "{$plan}: prilagođeno meta polje i ACF-ovo meta polje ponuđeni / zaključani; zaštićeni ključ nikad", $ext ? 'da/da/ne/ne/ne' : 'ne/ne/da/da/ne', $yn( isset( $c[ $meta_id ] ) ) . '/' . $yn( isset( $c[ $acfmeta ] ) ) . '/' . $yn( isset( $lock[ $meta_id ] ) ) . '/' . $yn( isset( $lock[ $acfmeta ] ) ) . '/' . $yn( isset( $c['meta:_k86_acf_text'] ) || isset( $lock['meta:_k86_acf_text'] ) ) );
	}
	if ( $yith ) {
		$use( 'starter' );
		$check( 'stvarni YITH na Starteru: zaključan i kao odredište i kao taksonomija Brenda', 'da/ne', $yn( isset( Field_Map::locked()[ 'tax:' . $yith ] ) ) . '/' . $yn( isset( Field_Map::choices()[ 'tax:' . $yith ] ) ) );
	}

	echo "== Serversko odbijanje (POST, izmijenjen JS)\n";
	$use( 'starter' );
	$check( 'Starter: poslano dinamičko odredište taksonomije odbijeno', 'da', $yn( str_contains( $refuse( static fn() => $post( $src['fields'], array( 'serija' => $tax_id ) ) ), 'nije uključeno u licencu' ) ) );
	if ( $acf ) {
		$check( 'Starter: poslano ACF polje odbijeno', 'da', $yn( str_contains( $refuse( static fn() => $post( $src['fields'], array( 'jamstvo' => $acf_id ) ) ), 'nije uključeno u licencu' ) ) );
	}
	$check( 'Starter: poslano meta polje i ACF-ovo interno meta polje odbijeni', 'da/da', $yn( str_contains( $refuse( static fn() => $post( $src['fields'], array( 'oznaka' => $meta_id ) ) ), 'nije uključeno u licencu' ) ) . '/' . $yn( str_contains( $refuse( static fn() => $post( $src['fields'], array( 'jamstvo' => $acfmeta ) ) ), 'nije uključeno u licencu' ) ) );
	$check( 'Starter: poslan zaštićeni meta ključ nije ponuđen ni spremljen', 'ne', $yn( isset( ( function () use ( $refuse, $post, $src ) {
		$out = array();
		$refuse( static function () use ( &$out, $post, $src ) {
			$out = $post( $src['fields'], array( 'jamstvo' => 'meta:_k86_acf_text' ) );
		} );

		return $out;
	} )()['meta:_k86_acf_text'] ) ) );
	$check( 'Starter: nova taksonomija u postavkama Brenda odbijena, WooCommerce brendovi dopušteni', 'da/-', $yn( str_contains( $refuse( static fn() => $post( $src['fields'], array( 'marka' => array( 'as' => 'brand', 'taxonomies' => $serija ) ) ) ), 'nije uključeno u licencu' ) ) . '/' . $refuse( static fn() => $post( $src['fields'], array( 'marka' => array( 'as' => 'brand', 'taxonomies' => 'product_brand' ) ) ) ) );
	$use( 'business' );
	$full = $post( $src['fields'], array_merge( array( 'serija' => $tax_id, 'oznaka' => $meta_id, 'marka' => array( 'as' => 'brand', 'taxonomies' => 'product_brand' ) ), $acf ? array( 'jamstvo' => $acf_id ) : array() ) );
	$check( 'Business: isto se sprema (taksonomija, meta, ACF)', '"serija"/"oznaka"/' . ( $acf ? '"jamstvo"' : 'null' ), wp_json_encode( $full[ $tax_id ] ?? null ) . '/' . wp_json_encode( $full[ $meta_id ] ?? null ) . '/' . wp_json_encode( $full[ $acf_id ] ?? null ) );
	$use( 'starter+ex' );
	$check( 'Starter s proširenim mapiranjem: meta polje se sprema', '"oznaka"', wp_json_encode( $post( $src['fields'], array( 'oznaka' => $meta_id ) )[ $meta_id ] ?? null ) );

	echo "== Smanjenje paketa: mapiranje ostaje, upis staje, podaci ostaju\n";
	$id     = 'test-k86-ext';
	$fields = array_merge( $src['fields'], array( $tax_id => 'serija', $meta_id => 'oznaka', 'brand' => array( 'path' => 'marka', 'taxonomies' => array( 'product_brand', 'cbc_k86_nema' ) ) ), $acf ? array( $acf_id => 'jamstvo' ) : array() );
	$fields['brand']['taxonomies'] = array( 'product_brand' );
	$save( $id, $fields );
	$x1 = static fn( string $ser, string $jam, string $price = '100' ) => $item( 'CBC-TEST-K86-X1', "<serija>CBC test K86 {$ser}</serija><marka>CBC test K86 Marka</marka><jamstvo>{$jam}</jamstvo><oznaka>M{$jam}</oznaka>", $price );
	$fetch( $id, $x1( 'A', '1' ) );
	$apply( $id );
	$p1    = $pid( $id, 'CBC-TEST-K86-X1' );
	$acfv  = static fn() => ( $acf ? (string) get_post_meta( $p1, 'k86_acf_text', true ) : '-' ) . '/' . (string) get_post_meta( $p1, 'k86_meta', true );
	$check( 'Business: upisano u taksonomiju, ACF i meta', 'CBC test K86 A/' . ( $acf ? '1' : '-' ) . '/M1', $names( $p1, $serija ) . '/' . $acfv() );
	$use( 'starter' );
	$view = cbc_test_field_map( Field_Map::html( array( Field_Map::view( array_merge( $src, array( 'fields' => $fields ) ), array( 'fields' => $scan ), true, 'saved' ) ) ) )['feed'];
	$ks   = $view['keys'][ $view['by']['serija'] ];
	$check( 'Starter: spremljeno mapiranje ostaje odabrano s razlogom', 'keep:' . $tax_id . '/da', $ks['as'] . '/' . $yn( str_contains( $ks['text'], 'nije uključeno u licencu' ) ) );
	$km = $view['keys'][ $view['by']['oznaka'] ];
	$check( 'Starter: spremljeno meta mapiranje ostaje odabrano s razlogom', 'keep:' . $meta_id . '/da', $km['as'] . '/' . $yn( str_contains( $km['text'], 'nije uključeno u licencu' ) ) );
	$check( 'Starter: spremanje bez izmjena čuva cijelo mapiranje (isti JSON)', 'isto', wp_json_encode( $fields ) === wp_json_encode( $post( $fields, array() ) ) ? 'isto' : 'različito' );
	$fetch( $id, $x1( 'B', '2' ) );
	$r = $apply( $id );
	$check( 'Starter: sinkronizacija radi, zaključana polja (taksonomija, ACF, meta) se ne upisuju, postojeće vrijednosti ostaju', '1/CBC test K86 A/' . ( $acf ? '1' : '-' ) . '/M1', $r['content'] . '/' . $names( $p1, $serija ) . '/' . $acfv() );
	$check( 'Starter: razlog u logu dobavljača (taksonomija, meta)', 'da/da', $yn( str_contains( $log( $id, 'target_missing' ), $tax_id ) ) . '/' . $yn( str_contains( $log( $id, 'target_missing' ), $meta_id ) ) );
	$check( 'Starter: brzi put cijena i zaliha nepromijenjen', '1/0', ( function () use ( $fetch, $apply, $id, $x1 ) {
		$fetch( $id, $x1( 'B', '2', '150' ) );
		$r = $apply( $id );

		return $r['offer'] . '/' . $r['content'];
	} )() );

	echo "== Povećanje paketa: ponovni upis bez novog dohvaćanja\n";
	$use( 'business' );
	$r = $apply( $id );
	$check( 'Business ponovno: sadržaj se ponovno upisuje, vrijednosti iz feeda dolaze', '1/CBC test K86 B/' . ( $acf ? '2' : '-' ) . '/M2', $r['content'] . '/' . $names( $p1, $serija ) . '/' . $acfv() );
	$check( 'drugi prolaz: bez upisa', '0', $apply( $id )['content'] );
	$use( 'starter+ex' );
	$check( 'Starter s proširenim mapiranjem (admin): ista prava kao Business za odredišta', 'da/' . ( $acf ? 'da' : '-' ) . '/da', $yn( isset( Field_Map::choices()[ $tax_id ] ) ) . '/' . ( $acf ? $yn( isset( Field_Map::choices()[ $acf_id ] ) ) : '-' ) . '/' . $yn( isset( Field_Map::choices()[ $meta_id ] ) ) );
	$fetch( $id, $x1( 'E', '5' ) );
	$apply( $id );
	$check( 'Starter s proširenim mapiranjem: upis u taksonomiju, ACF i meta', 'CBC test K86 E/' . ( $acf ? '5' : '-' ) . '/M5', $names( $p1, $serija ) . '/' . $acfv() );

	echo "== Uvezen JSON na Starteru: ACF-ovo interno meta polje se ne upisuje\n";
	$use( 'starter10' );
	$imp = 'test-k86-imp';
	$save( $imp, array_merge( $src['fields'], array( $acfmeta => 'jamstvo', $meta_id => 'oznaka' ) ) );
	$fetch( $imp, $item( 'CBC-TEST-K86-I1', '<jamstvo>9</jamstvo><oznaka>M9</oznaka>' ) );
	$apply( $imp );
	$i1 = $pid( $imp, 'CBC-TEST-K86-I1' );
	$check( 'Starter: proizvod nastaje, ACF-ovo meta polje i meta polje prazni', 'da//', $yn( $i1 > 0 ) . '/' . (string) get_post_meta( $i1, 'k86_acf_text', true ) . '/' . (string) get_post_meta( $i1, 'k86_meta', true ) );
	$use( 'business' );
	$apply( $imp );
	$check( 'Business: isti dobavljač upisuje bez novog dohvaćanja', '9/M9', (string) get_post_meta( $i1, 'k86_acf_text', true ) . '/' . (string) get_post_meta( $i1, 'k86_meta', true ) );
	Profiles::delete( $imp );

	if ( $yith ) {
		echo "== Stvarni YITH u postavkama Brenda: smanjenje i povećanje paketa\n";
		$use( 'business' );
		$yid     = 'test-k86-yith';
		$yfields = array_merge( $src['fields'], array( 'brand' => array( 'path' => 'marka', 'taxonomies' => array( $yith ) ) ) );
		$save( $yid, $yfields );
		$ym = static fn( string $brand ) => $item( 'CBC-TEST-K86-Y1', "<marka>CBC test K86 {$brand}</marka>" );
		$fetch( $yid, $ym( 'YA' ) );
		$apply( $yid );
		$y1 = $pid( $yid, 'CBC-TEST-K86-Y1' );
		$check( 'Business: brend u YITH taksonomiji preko postavke Brenda', 'CBC test K86 YA', $names( $y1, $yith ) );
		$use( 'starter10' );
		$yhtml = Field_Map::html( array( Field_Map::view( array_merge( $src, array( 'fields' => $yfields ) ), array( 'fields' => $scan ), true, 'saved' ) ) );
		$check( 'Starter: spremljeni YITH prekidač ostaje uključen (da se može isključiti) s razlogom; isti JSON', 'da/da/isto', $yn( (bool) preg_match( '#value="' . $yith . '" data-fieldmap-taxonomy checked=\'checked\' data-fieldmap-locked>#', $yhtml ) ) . '/' . $yn( str_contains( $yhtml, 'nije uključeno u licencu; ne upisuje se' ) ) . '/' . ( wp_json_encode( $yfields ) === wp_json_encode( $post( $yfields, array() ) ) ? 'isto' : 'različito' ) );
		$fetch( $yid, $ym( 'YB' ) );
		$apply( $yid );
		$check( 'Starter: YITH se ne upisuje, postojeći brend proizvoda ostaje', 'CBC test K86 YA', $names( $y1, $yith ) );
		$use( 'business' );
		$apply( $yid );
		$check( 'Business ponovno: YITH dobiva brend bez novog dohvaćanja', 'CBC test K86 YB', $names( $y1, $yith ) );
	}

	echo "== Broj dobavljača\n";
	$use( 'business' );
	$s2 = Profiles::save( array( 'id' => 'test-k86-s2', 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => $src['fields'] ), array( 'id' => 'cijene', 'role' => 'price_stock', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'stock' => 'qty' ) ) ) ) );
	$s2r = Rules::for( $s2, true, true );
	$s2r->set_default( 0.2 );
	$s2r->save();
	$all  = array_keys( Profiles::all() );
	$check( 'dobavljač s dva izvora računa se kao jedan', '2/1', count( $s2->sources ) . '/' . count( array_filter( $all, static fn( $p ) => 'test-k86-s2' === $p ) ) );
	$pos1 = array_search( $id, $all, true );
	$pos2 = array_search( 'test-k86-s2', $all, true );
	foreach ( array( 'starter' => 1, 'pro' => 2, 'business' => 4 ) as $plan => $limit ) {
		$use( $plan );
		$check( "{$plan}: dobavljači po redoslijedu dodavanja unutar ograničenja ({$limit}); dodavanje novog", $yn( $pos1 < $limit ) . '/' . $yn( $pos2 < $limit ) . '/' . $yn( count( $all ) < $limit ), $yn( '' === Profiles::licensed( Profiles::get( $id ) ) ) . '/' . $yn( '' === Profiles::licensed( Profiles::get( 'test-k86-s2' ) ) ) . '/' . $yn( '' === Profiles::can_add() ) );
	}
	$use( 'business' );
	$save( $id, $fields );
	$check( 'redoslijed je stabilan: ponovno spremanje ne pomiče dobavljača', implode( ',', $all ), implode( ',', array_keys( Profiles::all() ) ) );
	$plans['cap'] = array( 'plan' => 'starter', 'suppliers' => count( $all ) + 1, 'ean' => false, 'offers' => false );
	$plans['zero'] = array( 'plan' => 'starter', 'suppliers' => 0, 'ean' => false, 'offers' => false );
	$plans['none'] = array( 'plan' => 'starter', 'ean' => false, 'offers' => false );
	$use2 = static function ( string $plan ) use ( &$lic, &$plans ): void {
		$lic = $plans[ $plan ] + array( 'status' => 'active', 'expires_at' => 0 );
		Targets::reset();
	};
	$use2( 'cap' );
	$check( 'Starter s povećanim limitom (supplier_cap, hub šalje broj): svi aktivni, dodavanje dopušteno', count( $all ) + 1 . '/da/da/da', License::suppliers_limit() . '/' . $yn( '' === Profiles::licensed( Profiles::get( $id ) ) ) . '/' . $yn( '' === Profiles::licensed( Profiles::get( 'test-k86-s2' ) ) ) . '/' . $yn( '' === Profiles::can_add() ) );
	foreach ( array( 'zero' => 'suppliers = 0', 'none' => 'bez suppliers' ) as $plan => $label ) {
		$use2( $plan );
		$check( "aktivna licenca, {$label}: limit 0 znači nijedan (ne neograničeno)", '0/ne/ne', License::suppliers_limit() . '/' . $yn( '' === Profiles::licensed( Profiles::get( $id ) ) ) . '/' . $yn( '' === Profiles::can_add() ) );
	}
	$use( 'starter' );
	$s2feed = $file( $item( 'CBC-TEST-K86-S1', '' ) );
	( new Fetcher() )->run( Profiles::get( 'test-k86-s2' ), '', true, array( 'feed' => $s2feed, 'cijene' => $s2feed ) );
	$r     = $apply( 'test-k86-s2' );
	$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" );
	$check( 'Starter: dobavljač izvan ograničenja se ne primjenjuje (s razlogom); ništa se ne briše', ( $pos2 < 1 ? '' : 'Plan licence dopušta 1 dobavljača; ovaj je izvan ograničenja.' ) . '/' . $count, $r['error'] . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) );
	$check( 'Starter: dobavljač izvan ograničenja zadržava profil i mapiranje', 'da/' . wp_json_encode( $src['fields'] ), $yn( null !== Profiles::get( 'test-k86-s2' ) ) . '/' . wp_json_encode( Profiles::all()['test-k86-s2']['sources'][0]['fields'] ?? null ) );
	$use2( 'cap' );
	$r = $apply( 'test-k86-s2' );
	$check( 'povećan limit: isti dobavljač ponovno radi bez novog dohvaćanja', '/da', ( $r['error'] ?? '' ) . '/' . $yn( $pid( 'test-k86-s2', 'CBC-TEST-K86-S1' ) > 0 ) );

	echo "== Marže, EAN i pravilo pobjednika\n";
	$prof  = Profiles::get( $id );
	$saved = Rules::for( $prof, true, true );
	$saved->set_brand( 'CBC test K86 Marka', 0.5 );
	$saved->set_sku( 'CBC-TEST-K86-X1', 0.7 );
	$saved->save();
	foreach ( array( 'starter' => 'category/ne/ne', 'pro' => 'brand/da/da', 'business' => 'sku/da/da' ) as $plan => $want ) {
		$use( $plan );
		$rules = Rules::for( $prof );
		$m     = $rules->margin( 'CBC-TEST-K86-X1', 'CBC test K86 Marka', array() );
		$offer = new Offers( new Offer_Writer(), $rules );
		$check( "{$plan}: vrijedi marža, EAN dijeljenje, odabir pravila pobjednika", str_replace( 'category', 'default', $want ), $m['level'] . '/' . $yn( $offer->sharing ) . '/' . $yn( Offers::licensed( License::allows_offers() ) ) );
	}
	$check( 'spremljene marže brenda i artikla ostaju u pravilima na svakom paketu', 'da/da', $yn( (bool) Rules::for( $prof )->data['brands'] ) . '/' . $yn( (bool) Rules::for( $prof )->data['skus'] ) );

	echo "== Gotovi predlošci: ista pravila\n";
	$use( 'starter' );
	foreach ( Wizard::templates() as $tid => $tpl ) {
		$views = array_map( static fn( $s ) => Field_Map::view( $s, array(), $s['id'] === Profile::main( $tpl['sources'] ), 'template' ), $tpl['sources'] );
		$out   = Field_Map::apply( $tpl['sources'], array(), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views ) ) ), true ) );
		$check( "Starter, predložak {$tid}: bez izmjena isti JSON, bez proširenih odredišta", 'isto/0', ( wp_json_encode( $out ) === wp_json_encode( $tpl['sources'] ) ? 'isto' : 'različito' ) . '/' . count( array_filter( array_merge( ...array_map( static fn( $s ) => array_keys( $s['fields'] ), $tpl['sources'] ) ), static fn( $f ) => isset( Field_Map::locked()[ $f ] ) ) ) );
	}

	echo "== Istek, nedostupnost servera, bez licence\n";
	$use( 'business', 'expired' );
	$check( 'istekla licenca: nije aktivna, plan prazan, ograničenje 0', 'ne/da//0', $yn( License::is_active() ) . '/' . $yn( License::is_expired() ) . '/' . License::plan() . '/' . License::suppliers_limit() );
	$check( 'istekla licenca u razvojnoj kopiji (' . wp_get_environment_type() . ', tests/run.php): razvojni način', $yn( 'production' !== wp_get_environment_type() ), $yn( Offers::dev() ) );
	$use( 'business' );
	$before_refresh = License::plan();
	License::refresh( true );
	$check( 'licencni server nedostupan (presretnuto): zadnji odgovor ostaje, mapiranje i proizvodi ostaju', 'business/CBC test K86 E', License::plan() . '/' . $names( $p1, $serija ) );
	$use( null );
	$check( 'bez licence u razvojnoj kopiji: razvojni način otvara proširena odredišta', $yn( 'production' !== wp_get_environment_type() ), $yn( isset( Field_Map::choices()[ $tax_id ] ) ) );

	echo "== Distribucija (bez tests/): WP_ENVIRONMENT_TYPE sam ništa ne otključava\n";
	$check( 'tests/ je izvan distribucijskog ZIP-a (.gitattributes export-ignore)', 'da', $yn( (bool) preg_match( '/^tests export-ignore$/m', (string) file_get_contents( CBC_PATH . '.gitattributes' ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	rename( $dist, $dist_away );
	try {
		foreach ( array( null => 'bez licence', 'expired' => 'istekla licenca' ) as $state => $label ) {
			'' === (string) $state ? $use( null ) : $use( 'business', 'expired' );
			$rp = Rules::for( $prof );
			$check( "distribucija, {$label}, okruženje " . wp_get_environment_type() . ': dev način, dobavljač, dodavanje, marža brenda/artikla, EAN, pobjednik, taksonomija/meta', 'ne/ne/ne/ne/ne/ne/ne/ne/ne', implode( '/', array_map( $yn, array( Offers::dev(), '' === Profiles::licensed( Profiles::get( $id ) ), '' === Profiles::can_add(), $rp->brand_level, $rp->article_level, ( new Offers( new Offer_Writer(), $rp ) )->sharing, Offers::licensed( License::allows_offers() ), isset( Field_Map::choices()[ $tax_id ] ), isset( Field_Map::choices()[ $meta_id ] ) ) ) ) );
		}
		$r = $apply( $id );
		$check( 'distribucija bez licence: primjena odbijena s razlogom', 'Licenca nije aktivna.', $r['error'] ?? '' );
		$use( 'starter' );
		$check( 'distribucija, Starter: ista ograničenja kao u razvojnoj kopiji s licencom', 'ne/da/ne/ne', implode( '/', array_map( $yn, array( Offers::dev(), '' === Profiles::licensed( Profiles::get( $id ) ), Rules::for( $prof )->brand_level, isset( Field_Map::choices()[ $meta_id ] ) ) ) ) );
		$use( 'business' );
		$check( 'distribucija, Business: sve uključeno', 'da/da/da/da', implode( '/', array_map( $yn, array( Rules::for( $prof )->article_level, Offers::licensed( License::allows_ean() ), isset( Field_Map::choices()[ $tax_id ] ), isset( Field_Map::choices()[ $meta_id ] ) ) ) ) );
	} finally {
		rename( $dist_away, $dist );
	}

	echo "== Performanse\n";
	$use( 'business' );
	$reads0 = $reads;
	$fetch( $id, $x1( 'C', '3' ) );
	$apply( $id );
	$one = $reads - $reads0;
	$fetch( $id, $x1( 'C', '3' ) . implode( '', array_map( static fn( $i ) => $item( 'CBC-TEST-K86-P' . $i, "<serija>CBC test K86 C</serija><marka>CBC test K86 Marka</marka><jamstvo>{$i}</jamstvo>" ), range( 1, 8 ) ) ) );
	$reads0 = $reads;
	$apply( $id );
	$nine = $reads - $reads0;
	$check( 'čitanje licence ne raste s brojem proizvoda (1 vs 9 proizvoda)', 'da', $yn( $nine <= $one + 2 ) . ( $nine > $one + 2 ? " ({$one} vs {$nine})" : '' ) );
	$check( 'nijedan HTTP zahtjev u cijelom testu (osim presretnutog osvježavanja)', '1', $http );
} finally {
	$use( null );
	$removed = $clean();
	unregister_taxonomy( $serija );
	Targets::reset();
	printf( "      uklonjeno: dobavljači test-k86-*, %d proizvoda, testna ACF grupa i termini\n", $removed );
	if ( is_file( $dist_away ) ) {
		rename( $dist_away, $dist );
	}
	$check( 'tests/run.php vraćen', 'da', $yn( is_file( $dist ) ) );
	$check( 'lokalna licenca nije spremljena (opcija kao prije)', $had_option ? 'da' : 'ne', false !== get_option( 'cbc_hub_site' ) ? 'da' : 'ne' );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k86.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
