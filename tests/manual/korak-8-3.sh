#!/usr/bin/env bash
# Ručna provjera koraka 8.3 (normalizacija po vrsti polja, jedinice i PDV nabavne cijene), uz
# jednostavno mapiranje iz 8.7.3: decimalni zarez i točka, vodeće nule, nula i neispravni brojevi,
# težina i mjere u jedinicama trgovine, jedinica u vrijednosti i u zasebnom ključu, nepoznata
# jedinica, PDV nabavne (u JSON-u profila), pravila zalihe, mapiranje samo ključevima (bez naprednih
# postavki), isti obrazac u čarobnjaku i na tabu Mapiranje, predlošci i bez suvišnih upisa.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-3.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-3.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog
# dobavljača: feedovi su lokalne privremene datoteke. Dobavljači su test-k83-*, šifre CBC-TEST-K83-*;
# na kraju se uklanjaju zajedno s proizvodima, vezama, stagingom i logom. Jedinice trgovine
# privremeno su kg i cm i vraćaju se; proizvodi i veze pravih dobavljača uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak83)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k83.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;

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
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$real  = static function () use ( $wpdb, $links ): string {
	$rows = $wpdb->get_results( "SELECT supplier, product_id, winner, owner, cost, stock, price FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k83-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k83-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k83-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k83-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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

$before = $real();
$units  = array( get_option( 'woocommerce_weight_unit' ), get_option( 'woocommerce_dimension_unit' ) );
update_option( 'woocommerce_weight_unit', 'kg' );
update_option( 'woocommerce_dimension_unit', 'cm' );

$n     = 0;
$file  = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$save  = static function ( string $id, array $fields, array $extra = array() ): Profile {
	$profile = Profiles::save( array( 'id' => $id, 'sources' => array( array_merge( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => $fields ), $extra ) ) ) );
	$rules   = Rules::for( $profile );
	$rules->set_default( 0.2 );
	$rules->save();

	return $profile;
};
$fetch = static fn( string $id, string $xml ) => ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $xml ) ) )[0] ?? array();
$apply = static fn( string $id ) => ( new Applier() )->run( Profiles::get( $id ) );
$row   = static fn( string $id, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$val   = static fn( array $data, string $field ) => array_key_exists( $field, $data ) ? ( null === $data[ $field ] ? 'null' : (string) $data[ $field ] ) : 'nema';
$log   = static fn( string $id ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(message SEPARATOR ' | ') FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'skipped_value'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$pid   = static fn( string $id, string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$item  = static fn( string $sku, string $inner ) => "<p><code>{$sku}</code><name>CBC test K83 {$sku}</name>{$inner}</p>";

try {
	echo "== 1–8. Brojevi, šifre i jedinice (staging)\n";
	$id = 'test-k83-norm';
	$save(
		$id,
		array(
			'sku'    => 'code',
			'ean'    => 'ean',
			'name'   => 'name',
			'cost'   => 'price',
			'stock'  => 'qty',
			'weight' => array( 'path' => 'mass', 'unit' => 'mass/@uom' ),
			'length' => 'len',
			'width'  => array( 'path' => 'w', 'source_unit' => 'mm' ),
			'height' => array( 'path' => 'h', 'source_unit' => 'value' ),
		)
	);
	$r = $fetch(
		$id,
		$item( '00123', '<ean>0036000291452</ean><price>12.50</price><qty>0</qty><mass uom="g">9100</mass><len>19,5</len><w>450</w><h>450 mm</h>' )
		. $item( 'K-2', '<price>12,50</price><qty>7</qty><mass>9,1 kg</mass><len>450 mm</len><w>19,5 cm</w><h>45</h>' )
		. $item( 'K-3', '<price>1.234,56</price><mass uom="dag">91</mass><len>3 furlong</len><w></w>' )
		. $item( 'K-4', '<price>N/A</price><qty></qty><mass>5</mass><w>abc</w><h>9,1 kg</h>' )
		. $item( 'K-5', '<price>0</price><qty>0,0</qty>' )
	);
	$d = array_map( static fn( $sku ) => $row( $id, $sku ), array( '00123', 'K-2', 'K-3', 'K-4', 'K-5' ) );
	$check( 'uvoz se ne prekida zbog neispravnih vrijednosti', 'ok/5', ( $r['status'] ?? '' ) . '/' . count( array_filter( $d ) ) );
	$check( '1. decimalna točka, zarez i tisućice: 12.50, 12,50, 1.234,56', '12.5/12.5/1234.56', $val( $d[0], 'cost' ) . '/' . $val( $d[1], 'cost' ) . '/' . $val( $d[2], 'cost' ) );
	$check( '2. vodeće nule: šifra 00123 i EAN 0036000291452 ostaju tekst', '00123/0036000291452', $val( $d[0], 'sku' ) . '/' . $val( $d[0], 'ean' ) );
	$check( '3. prava nula: cijena 0, zaliha 0 i 0,0', '0/0/0', $val( $d[4], 'cost' ) . '/' . $val( $d[0], 'stock' ) . '/' . $val( $d[4], 'stock' ) );
	$check( '4. neispravno se ne upisuje (N/A, abc); prazno i nedostaje su prazni', 'nema/nema/null/null/null', $val( $d[3], 'cost' ) . '/' . $val( $d[3], 'width' ) . '/' . $val( $d[2], 'width' ) . '/' . $val( $d[2], 'height' ) . '/' . $val( $d[4], 'weight' ) );
	$check( '5. pretvorba u kg/cm: 9100 g, 91 dag, 450 mm (fiksna jedinica), 19,5 (kao u trgovini)', '9.1/0.91/45/19.5', $val( $d[0], 'weight' ) . '/' . $val( $d[2], 'weight' ) . '/' . $val( $d[0], 'width' ) . '/' . $val( $d[0], 'length' ) );
	$check( '6. jedinica u vrijednosti: 9,1 kg, 450 mm, 19,5 cm (i kad je zadana druga)', '9.1/45/19.5/45', $val( $d[1], 'weight' ) . '/' . $val( $d[1], 'length' ) . '/' . $val( $d[1], 'width' ) . '/' . $val( $d[0], 'height' ) );
	$check( '7. jedinica iz zasebnog ključa (mass/@uom = g, dag)', '9.1/0.91', $val( $d[0], 'weight' ) . '/' . $val( $d[2], 'weight' ) );
	$check( '8. nepoznata (furlong, kg uz mjeru) i očekivana a nedostaje: polje preskočeno', 'nema/nema/nema/nema', $val( $d[2], 'length' ) . '/' . $val( $d[3], 'height' ) . '/' . $val( $d[1], 'height' ) . '/' . $val( $d[3], 'weight' ) );
	$logged = $log( $id );
	$check( '8. kratko upozorenje u logu po polju i razlogu', 'Dužina: nepoznata jedinica/Visina: nema jedinice/Težina: nema jedinice/Širina: nije broj/Nabavna cijena: nije broj', implode( '/', array_map( static fn( $p ) => preg_match( '/polje ' . preg_quote( $p[0], '/' ) . ': \d+ vrijednosti nisu upisane \(' . preg_quote( $p[1], '/' ) . '/u', $logged ) ? $p[0] . ': ' . $p[1] : '-', array( array( 'Dužina', 'nepoznata jedinica' ), array( 'Visina', 'nema jedinice' ), array( 'Težina', 'nema jedinice' ), array( 'Širina', 'nije broj' ), array( 'Nabavna cijena', 'nije broj' ) ) ) ) );

	echo "== 10. PDV u nabavnoj cijeni\n";
	$vat = array(
		'bez PDV-a'             => array( 'price', '125' ),
		's PDV-om 25'           => array( array( 'path' => 'price', 'vat_included' => true, 'vat_rate' => 25 ), '100' ),
		's PDV-om iz ključa 13' => array( array( 'path' => 'price', 'vat_included' => true, 'vat_rate' => 'pdv' ), '110.6195' ),
		// Since 8.8.6 the supplier's VAT is never assumed (not the shop's either): no rate, no cost.
		's PDV-om bez stope'    => array( array( 'path' => 'price', 'vat_included' => true ), 'nema' ),
	);
	$k = 0;
	foreach ( $vat as $label => [ $spec, $expected ] ) {
		$vid = 'test-k83-vat' . ( ++$k );
		$save( $vid, array( 'sku' => 'code', 'name' => 'name', 'cost' => $spec, 'stock' => 'qty' ) );
		$fetch( $vid, $item( 'CBC-TEST-K83-V1', '<price>125</price><pdv>13</pdv><qty>1</qty>' ) . $item( 'CBC-TEST-K83-V2', '<price>125</price><qty>1</qty>' ) );
		$check( "nabavna {$label}", $expected, $val( $row( $vid, 'CBC-TEST-K83-V1' ), 'cost' ) );
	}
	$check( 'stopa iz ključa koji nedostaje: cijena se ne upisuje, upozorenje', 'nema/da', $val( $row( 'test-k83-vat3', 'CBC-TEST-K83-V2' ), 'cost' ) . '/' . ( str_contains( $log( 'test-k83-vat3' ), 'nema stope PDV-a' ) ? 'da' : 'ne' ) );
	$save( 'test-k83-msrp', array( 'sku' => 'code', 'name' => 'name', 'cost' => array( 'path' => 'price', 'vat_included' => true, 'vat_rate' => 25 ), 'msrp' => 'mpc', 'stock' => 'qty' ), array( 'msrp_vat_included' => true, 'vat_rate' => 25 ) );
	$fetch( 'test-k83-msrp', $item( 'CBC-TEST-K83-V1', '<price>125</price><mpc>250</mpc><qty>1</qty>' ) );
	$check( 'PDV se uklanja jednom; preporučena cijena uz stopu izvora (250 s PDV-om 25 → 200)', '100/200', $val( $row( 'test-k83-msrp', 'CBC-TEST-K83-V1' ), 'cost' ) . '/' . $val( $row( 'test-k83-msrp', 'CBC-TEST-K83-V1' ), 'msrp' ) );

	echo "== 11. Zaliha (postojeća pravila)\n";
	$id = 'test-k83-stock';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
	$fetch( $id, implode( '', array_map( static fn( $q, $i ) => $item( "S-{$i}", "<price>1</price><qty>{$q}</qty>" ), array( '>100', '100+', '-1', 'Na upit', '3,7', '-5', '12' ), array_keys( array_fill( 0, 7, 0 ) ) ) ) );
	// 8.7.4: a negative without a rule is unknown (never sold), no longer 0.
	$check( '>100, 100+, -1, Na upit, 3,7, -5, 12 (negativna bez pravila nepoznata)', '100/100/null/null/3/null/12', implode( '/', array_map( static fn( $i ) => $val( $row( $id, "S-{$i}" ), 'stock' ), range( 0, 6 ) ) ) );

	echo "== 12. Jednostavno mapiranje: spremanje i ponovno učitavanje\n";
	$scan = array_map(
		static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ),
		array( 'code', 'alt', 'name', 'brand', 'price', 'pdv', 'avail', 'mass', 'len', 'img', 'img2' ),
		array( 'A1', 'B1', 'Stol', 'acme', '125', '25', 'Da', '9,1', '450 mm', '1.jpg', '2.jpg' )
	);
	$src   = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price' ) );
	$found = array( 'feed' => $scan );
	$view  = Field_Map::view( $src, array( 'fields' => $scan ), true );
	$html  = cbc_test_field_map( Field_Map::html( array( $view ) ) );
	$pick  = array( 'avail' => 'stock', 'brand' => 'brand', 'mass' => 'weight', 'len' => 'length', 'img' => 'gallery', 'img2' => 'gallery' );
	$avail  = array( 'path' => 'avail', 'mode' => 'status', 'rules' => array( array( 'op' => '=', 'value' => 'Da', 'status' => 'instock' ) ) );
	$fields = Field_Map::apply( array( $src ), $found, json_decode( cbc_test_field_map_post( $html, array( 'feed' => $pick + array( 'stock' => array_diff_key( $avail, array( 'path' => 1 ) ) ) ) ), true ) )[0]['fields'];
	$expect = array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => $avail, 'brand' => 'brand', 'weight' => 'mass', 'length' => 'len', 'gallery' => array( 'img', 'img2' ) );
	ksort( $fields );
	ksort( $expect );
	$check( 'izbor u tablici daje samo ključeve u JSON-u profila (dostupnost iz teksta: status s pravilom zalihe, galerija s dva ključa)', wp_json_encode( $expect ), wp_json_encode( $fields ) );
	$saved = array_merge( $src, array( 'fields' => $fields ) );
	$again = Field_Map::view( $saved, array( 'fields' => $scan ), true );
	$html  = cbc_test_field_map( Field_Map::html( array( $again ) ) );
	$check( 'ponovno učitano: isti izbori', 'sku/name/cost/stock/brand/weight/length/gallery+gallery', implode( '/', array_map( static fn( $l ) => $html['feed']['keys'][ $html['feed']['by'][ $l ] ]['as'], array( 'code', 'name', 'price', 'avail', 'brand', 'mass', 'len' ) ) ) . '/' . $html['feed']['keys'][ $html['feed']['by']['img'] ]['as'] . '+' . ( $again['more'][0]['as'] ?? $html['feed']['keys'][ $html['feed']['by']['img2'] ]['as'] ) );
	$check( 'spremanje bez izmjena (kroz HTML obrasca) daje isti JSON', 'isto', wp_json_encode( $fields ) === wp_json_encode( Field_Map::apply( array( $saved ), $found, json_decode( cbc_test_field_map_post( $html ), true ) )[0]['fields'] ) ? 'isto' : 'različito' );
	$raw = Field_Map::html( array( $again ) );
	$check( 'napredne postavke zatvorene (8.9.4), zupčanik samo otvara Postavke mapiranja (8.8.3); bez zamjenskih ključeva i napomena u tablici; tri stupca', 'ne/ne/ne/3', implode( '/', array_map( static fn( $s ) => str_contains( $raw, $s ) ? 'da' : 'ne', array( 'fallback', 'prema predlošku' ) ) ) . '/' . ( preg_match( '#<details[^>]*\sopen#', $raw ) ? 'da' : 'ne' ) . '/' . $html['feed']['keys'][ $html['feed']['by']['code'] ]['cells'] );
	$bad = static function ( array $change ) use ( $saved, $found, $html ): string {
		try {
			Field_Map::apply( array( $saved ), $found, json_decode( cbc_test_field_map_post( $html, array( 'feed' => $change ) ), true ) );
			return 'prihvaćeno';
		} catch ( \InvalidArgumentException $e ) {
			return 'odbijeno';
		}
	};
	$check( 'polje jedne vrijednosti na dva ključa odbijeno; isti ključ u dva polja i galerija na više ključeva prihvaćeni', 'odbijeno/prihvaćeno/prihvaćeno', $bad( array( 'alt' => 'name' ) ) . '/' . $bad( array( 'more' => array( array( 'key' => 'name', 'as' => 'description' ) ) ) ) . '/' . $bad( array( 'alt' => 'gallery' ) ) );
	$rich  = array_merge( $src, array( 'fields' => array( 'sku' => array( 'paths' => array( 'code', 'alt' ), 'template' => 'K83-{value}' ), 'name' => 'name', 'cost' => array( 'path' => 'price', 'vat_included' => true, 'vat_rate' => 'pdv' ), 'brand' => array( 'path' => 'brand', 'map' => array( 'acme' => 'ACME' ) ) ) ) );
	$rview = Field_Map::view( $rich, array( 'fields' => $scan ), true );
	$rhtml = Field_Map::html( array( $rview ) );
	$rout  = Field_Map::apply( array( $rich ), $found, json_decode( cbc_test_field_map_post( cbc_test_field_map( $rhtml ), array( 'feed' => array( 'avail' => 'stock' ) ) ), true ) )[0]['fields'];
	// 8.7.4: saving no longer drops a rule (identity, cost VAT, a value map) while its key keeps the field; another key does not take it.
	$check( 'spremljena pravila izvan jednostavnog mapiranja (šifra iz dva ključa, zamjena vrijednosti; PDV nabavne je od 8.8.6 dio Postavki mapiranja): navedena u upozorenju, u tablici polje; ostaju dok je odabran isti ključ', '2/da/{"sku":{"paths":["code","alt"],"template":"K83-{value}"},"name":"name","cost":{"path":"price","vat_included":true,"vat_rate":"pdv"},"brand":{"path":"brand","map":{"acme":"ACME"}},"stock":"avail"}', count( $rview['rules'] ) . '/' . ( str_contains( $rhtml, 'data-fieldmap-rules' ) ? 'da' : 'ne' ) . '/' . wp_json_encode( $rout ) );
	$rout  = Field_Map::apply( array( $rich ), $found, json_decode( cbc_test_field_map_post( cbc_test_field_map( $rhtml ), array( 'feed' => array( 'price' => '', 'pdv' => 'cost', 'brand' => '', 'avail' => 'stock' ) ) ), true ) )[0]['fields'];
	$check( 'pravilo ne prelazi na drugi ključ; Ne uvozi ga uklanja', 'pdv/nema', wp_json_encode( $rout['cost'] ?? null, JSON_UNESCAPED_SLASHES ) === '"pdv"' ? 'pdv/' . ( isset( $rout['brand'] ) ? 'ima' : 'nema' ) : wp_json_encode( $rout ) );

	$id = 'test-k83-rules';
	Profiles::save( array( 'id' => $id, 'sources' => array( array_merge( $saved, array( 'transport' => 'file', 'record' => '/r/p' ) ) ) ) );
	$fetch( $id, '<p><code>A1</code><name>Stol</name><brand>acme</brand><price>125</price><avail>Da</avail><mass>9,1</mass><len>450 mm</len><img>https://x.example.invalid/1.jpg</img><img2>https://x.example.invalid/2.jpg</img2></p><p><code>A3</code><name>Klupa</name><price>10</price><avail>n/a</avail></p>' );
	$a = $row( $id, 'A1' );
	$c = $row( $id, 'A3' );
	$check( 'uvoz s jednostavnim mapiranjem: šifra, naziv, brend, nabavna, dostupnost, težina, dužina (jedinica u vrijednosti), galerija', 'A1/Stol/acme/125/1/9.1/45/2', implode( '/', array( $val( $a, 'sku' ), $val( $a, 'name' ), $val( $a, 'brand' ), $val( $a, 'cost' ), $val( $a, 'in_stock' ), $val( $a, 'weight' ), $val( $a, 'length' ), count( (array) ( $a['gallery'] ?? array() ) ) ) ) );
	$check( 'vrijednost bez pravila (n/a): nepoznata, nije dostupna, ne postaje količina', '/null/unknown', $val( $c, 'in_stock' ) . '/' . $val( $c, 'stock' ) . '/' . $val( $c, 'stock_status' ) );

	echo "== 13. Čarobnjak i tab Mapiranje\n";
	$id = 'test-k83-ui';
	Profiles::save( array( 'id' => $id, 'sources' => array( array_merge( $saved, array( 'transport' => 'file', 'url' => $work . '/x.xml', 'record' => '/r/p' ) ) ) ) );
	wp_set_current_user( $admin );
	$tab    = Field_Map::html( Supplier_Page::mapping( Profiles::get( $id ) )[0] );
	$wizard = Field_Map::html( Wizard::views( array( 'probe' => array( 'status' => '' ) ), Profiles::all()[ $id ]['sources'] ) );
	$check( 'isti obrazac (isti HTML) u čarobnjaku i na tabu Mapiranje', 'isto', md5( $tab ) === md5( $wizard ) ? 'isto' : 'različito' );
	$change = cbc_test_field_map_post( cbc_test_field_map( $tab ), array( 'feed' => array( 'len' => '' ) ) );
	cbc_test_call( array( Supplier_Page::class, 'save' ), array( 'cbc_supplier' => $id, 'cbc_section' => 'mapping', 'mapping' => $change ), $admin, true );
	$from_tab    = Profiles::all()[ $id ]['sources'][0]['fields'];
	$from_wizard = Field_Map::apply( array( $saved ), array(), json_decode( $change, true ) )[0]['fields'];
	$check( 'ista izmjena (dužina: Ne uvozi) daje isti profil u oba', 'isto/nema', ( wp_json_encode( $from_tab ) === wp_json_encode( $from_wizard ) ? 'isto' : 'različito' ) . '/' . ( isset( $from_tab['length'] ) ? 'ima' : 'nema' ) );

	echo "== 14. Predlošci (bez uzorka, kao tab Mapiranje prije dohvata)\n";
	foreach ( Wizard::templates() as $tid => $tpl ) {
		$views = array_map( static fn( $s ) => Field_Map::view( $s, array(), $s['id'] === Profile::main( $tpl['sources'] ) ), $tpl['sources'] );
		$rules = array_merge( ...array_column( $views, 'rules' ) );
		try {
			$out = Field_Map::apply( $tpl['sources'], array(), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views ) ) ), true ) );
		} catch ( \InvalidArgumentException $e ) {
			$out = $e->getMessage();
		}
		if ( 'msan' === $tid ) {
			// The optional specs source stays off. Stock rules are the template's: 0 out, 1–3 in, 4 unnamed.
			$settled = Profile::settle( $tpl );
			$views   = array_map( static fn( $s ) => Field_Map::view( $s, array(), $s['id'] === Profile::main( $settled['sources'] ) ), $settled['sources'] );
			$rules   = array_merge( ...array_column( $views, 'rules' ) );
			try {
				$out = Field_Map::apply( $settled['sources'], array(), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views ) ) ), true ) );
			} catch ( \InvalidArgumentException $e ) {
				$out = $e->getMessage();
			}
			$check( 'predložak msan: bez pravila izvan tablice; status 0 i 1–3, spremanje bez izmjena daje isti JSON', '0/isto', count( $rules ) . '/' . ( is_array( $out ) && wp_json_encode( $out ) === wp_json_encode( $settled['sources'] ) ? 'isto' : ( is_string( $out ) ? $out : 'različito' ) ) );
			continue;
		}
		$check( "predložak {$tid}: bez pravila, spremanje bez izmjena daje isti JSON", '0/isto', count( $rules ) . '/' . ( wp_json_encode( $out ) === wp_json_encode( $tpl['sources'] ) ? 'isto' : 'različito' ) );
	}

	echo "== 9, 15. Woo: prethodna vrijednost i bez suvišnih upisa\n";
	$id = 'test-k83-woo';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'weight' => array( 'path' => 'mass', 'unit' => 'mass/@uom' ), 'width' => 'w' ) );
	$feed = static fn( string $mass, string $w, string $extra = '' ) => $item( 'CBC-TEST-K83-W1', "<price>10</price><qty>3</qty><mass uom=\"g\">{$mass}</mass><w>{$w}</w>" ) . $extra;
	$fetch( $id, $feed( '9100', '20' ) );
	$r1 = $apply( $id );
	$p  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W1' ) );
	$check( 'novi proizvod: težina 9,1 kg, širina 20 cm', '1/9.1/20', $r1['created'] . '/' . ( $p ? $p->get_weight() . '/' . $p->get_width() : '-' ) );
	$fetch( $id, $feed( '9100', '20' ) );
	$r2 = $apply( $id );
	$check( '15. isti feed: nijedan upis', '0/0/0', $r2['created'] . '/' . $r2['offer'] . '/' . $r2['content'] );
	$fetch( $id, $feed( 'abc', '20', $item( 'CBC-TEST-K83-W2', '<price>10</price><qty>3</qty><mass uom="furlong">3</mass><w>20</w>' ) ) );
	$r3 = $apply( $id );
	$p  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W1' ) );
	$q  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W2' ) );
	$check( '9. neispravna težina: postojeći zadržava 9,1, bez upisa sadržaja; novi bez težine', '9.1/0/1/', ( $p ? $p->get_weight() : '-' ) . '/' . $r3['content'] . '/' . $r3['created'] . '/' . ( $q ? $q->get_weight() : '-' ) );
	$fetch( $id, $feed( '9500', '20', $item( 'CBC-TEST-K83-W2', '<price>10</price><qty>3</qty><mass uom="g">500</mass><w>20</w>' ) ) );
	$r4 = $apply( $id );
	$p  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W1' ) );
	$q  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W2' ) );
	$check( 'kasnija ispravna vrijednost se upisuje (9,5 kg i 0,5 kg)', '9.5/0.5/2', ( $p ? $p->get_weight() : '-' ) . '/' . ( $q ? $q->get_weight() : '-' ) . '/' . $r4['content'] );
	$fetch( $id, $feed( '9500', '' ) );
	$r5 = $apply( $id );
	$p  = wc_get_product( $pid( $id, 'CBC-TEST-K83-W1' ) );
	$check( 'prazna širina u feedu prazni polje (nije neispravna)', '/1', ( $p ? $p->get_width() : '-' ) . '/' . $r5['content'] );
} finally {
	update_option( 'woocommerce_weight_unit', $units[0] );
	update_option( 'woocommerce_dimension_unit', $units[1] );
	$removed = $clean();
	printf( "      uklonjeno: dobavljači test-k83-*, %d proizvoda; jedinice trgovine vraćene (%s, %s)\n", $removed, get_option( 'woocommerce_weight_unit' ), get_option( 'woocommerce_dimension_unit' ) );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k83.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
