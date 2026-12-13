#!/usr/bin/env bash
# Ručna provjera koraka 8.8.7 (dodatni podaci proizvoda i univerzalne tehničke specifikacije). Modal
# Postavke mapiranja (Svojstva) i napredne postavke izvora (Dohvat po proizvodu) provjerava korisnik.
#
#  1  predložak MICROLINE: cjelina „Dodatni podaci o proizvodima” (uključena / isključena), izvor po
#     proizvodu (ItemData.ashx uz parametre kataloga, itemKey={sku}, extraInfo=true, URL-kodirano),
#     svojstva description/property name/value u atribute; ciklus cijena ga ne uključuje;
#  2  svojstva: ponovljeni naziv i više vrijednosti, HTML u vrijednosti, prazno, isključeno, globalni
#     atribut; odredišta atributi / opis / oboje; Field_Map (modal) i Profile odbijaju neispravno;
#     detekcija element/name + element/value (XML i JSON);
#  3  cijeli tok na testnom dobavljaču (lažirani HTTP, bez mreže): identitet je tražena šifra (odgovor
#     ima drugu šifru), neuspio odgovor ne stvara podatke, lokalni atributi (više opcija), globalni
#     atribut (samo postojeći, pojmovi), tablica u opisu jednom i nakon ponovljene sinkronizacije,
#     mapirani opis ostaje, ručni atribut trgovine ostaje, ponovni ciklus bez novih poziva, Retry-After
#     zaustavlja i drži sve pozivatelje;
#  4  statistika zalihe (Stock::outcome()) na kopiji MICROLINE cjenika: točan broj prema pravilima.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-7.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-7.sh --reset    # ukloni ostatke, pa provjera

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

WORK="$(mktemp -d -t cbc-korak887)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

# Copies of the samples (never the originals): read only from the check's own folder.
for f in microline-price-full.xml; do
	[ -f "$PLUGIN/tests/fixtures/$f" ] && cp "$PLUGIN/tests/fixtures/$f" "$WORK/$f"
done

cat > "$WORK/k887.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Import\Stock;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Per_Item;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $work, $reset ] = array_pad( $args, 2, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException | \RuntimeException $e ) {
		return $e->getMessage();
	}
	return '-';
};
$has  = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$sup  = 'test-k887';
$ids  = array( $sup, 'test-k887-ml', 'test-k887-ml0', 'test-k887-lim' );
$host = 'k887.example.com';
$slug = 'cbck887boja';

// Synthetic answers of one product (ItemData-like): its own key differs from the sku asked for.
$answer = static fn( string $color, string $own = '' ) => '<?xml version="1.0" encoding="UTF-8"?><itemData><item>' . ( '' === $own ? '' : '<sku>' . $own . '</sku>' ) . '<key>DRUGA-OZNAKA</key><description>'
	. '<property><name>Boja</name><value>' . $color . '</value></property>'
	. '<property><name>Težina</name><value>1 kg</value></property>'
	. '<property><name>Težina</name><value>2 kg</value></property>'
	. '<property><name>Zvuk &amp; &lt;b&gt;buka&lt;/b&gt;</name><value>&lt;b&gt;Brzo&lt;/b&gt; &amp; tiho</value></property>'
	. '<property><name>Prazno</name><value></value></property>'
	. '<property><name>Interno</name><value>skriveno</value></property>'
	. '</description></item></itemData>';

$calls = array();
$serve = array();
$codes = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$codes, $host ) {
		if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K887: bez HTTP zahtjeva' );
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$sku     = (string) ( $q['itemKey'] ?? '' );
		$calls[] = $url;
		$code    = $codes[ $sku ] ?? 200;
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], 200 === $code ? (string) ( $serve[ $sku ] ?? '' ) : 'greška' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => 429 === $code ? array( 'retry-after' => '600' ) : array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => 'X' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K887-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$tmp   = array();
$clean = static function () use ( $wpdb, $ids, $ours, &$tmp, $slug ): void {
	foreach ( $ours() as $product ) {
		wp_delete_post( $product, true );
	}
	foreach ( $ids as $id ) {
		foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $id ) );
		}
		if ( Profiles::get( $id ) || isset( Profiles::all()[ $id ] ) ) {
			Profiles::delete( $id );
		}
		Per_Item::forget( $id );
		as_unschedule_all_actions( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}
	$attr = wc_attribute_taxonomy_id_by_name( $slug );
	if ( $attr ) {
		foreach ( get_terms( array( 'taxonomy' => 'pa_' . $slug, 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
			wp_delete_term( (int) $term, 'pa_' . $slug );
		}
		wc_delete_attribute( $attr );
	}
	$cat = get_term_by( 'slug', 'cbc-test-k887', 'product_cat' );
	if ( $cat ) {
		wp_delete_term( $cat->term_id, 'product_cat' );
	}
	array_map( 'wp_delete_file', $tmp );
};

if ( array_filter( array_keys( (array) get_option( 'cbc_profiles' ) ), static fn( $id ) => str_starts_with( (string) $id, 'test-k887' ) ) || $ours() || wc_attribute_taxonomy_id_by_name( $slug ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen ostatak prethodnog pokretanja\n";
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$profiles = get_option( 'cbc_profiles' );
cbc_test_recent_start( "{$work}/recent.backup" );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

$k    = static fn( int $i ) => "CBC-TEST-K887-{$i}";
$row  = static fn( string $source, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $sup, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$json = static fn( $v ) => wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

try {
	$made = wc_create_attribute( array( 'name' => 'CBC test K887 Boja', 'slug' => $slug ) );
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( $made->get_error_message() );
	}
	register_taxonomy( 'pa_' . $slug, 'product', array( 'hierarchical' => false ) );
	Targets::reset();
	$boja = 'attr:' . (int) $made;

	echo "== 1. Predložak MICROLINE\n";
	$tpl    = json_decode( (string) file_get_contents( CBC_PATH . 'profiles/microline.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$values = array(
		'catalog_url' => "https://{$host}/api/ItemListAndData.ashx?customerKey=K%20E%26Y&password=p%2Fw",
		'price_url'   => "https://{$host}/api/PriceList.ashx?customerKey=K%20E%26Y&password=p%2Fw",
	);
	$on      = Profile::settle( $tpl, array( 'items' => true ) );
	$on['id'] = 'test-k887-ml';
	$ml      = Profiles::save( $on, $values );
	$off     = Profile::settle( $tpl, array() );
	$off['id'] = 'test-k887-ml0';
	$ml0     = Profiles::save( $off, $values );
	$items   = $ml->source_by_id( 'items' );
	$check( 'isključeno (zadano): bez izvora po proizvodu', 'catalog,prices', implode( ',', array_column( $ml0->sources, 'id' ) ) );
	$check( 'uključeno: izvor po proizvodu, ItemData.ashx, itemKey={sku}, extraInfo=true, bez kompleta (#kit)', 'items|ItemData.ashx|{sku}|true|#kit', implode( '|', array( $items['id'] ?? '-', $items['per_item']['file'] ?? '-', $items['per_item']['query']['itemKey'] ?? '-', $items['per_item']['query']['extraInfo'] ?? '-', implode( ',', $items['per_item']['except'] ?? array() ) ) ) );
	$check( 'svaki zahtjev je poziv: interval izvora 1 h (politika MICROLINE nije potvrđena)', '3600', $items['min_interval'] );
	$check( 'zapis i identitet su tražena šifra (spojeni odgovori)', '/cbc-items/cbc-item|@cbc_sku', $items['record'] . '|' . $items['fields']['sku'] );
	$check( 'svojstva description/property name/value u atribute proizvoda', 'description/property|name|value|attributes', implode( '|', array( $items['fields']['attributes']['path'], $items['fields']['attributes']['name'], $items['fields']['attributes']['value'], Normalizer::outputs( $items['fields']['attributes'] )[0] ) ) );
	$url = Per_Item::url( $items, $ml, 'AB 1/2&x' );
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	$check( 'adresa: ista prijava kao katalog, ItemData.ashx, šifra URL-kodirana', "/api/ItemData.ashx|K E&Y|p/w|AB 1/2&x|true|da", wp_parse_url( $url, PHP_URL_PATH ) . '|' . $q['customerKey'] . '|' . $q['password'] . '|' . $q['itemKey'] . '|' . $q['extraInfo'] . '|' . $yn( str_contains( $url, 'itemKey=AB%201%2F2%26x' ) ) );
	$check( 'ciklus cijena i zaliha ne uključuje izvor po proizvodu; ciklus sadržaja da', 'prices|catalog,items', implode( ',', array_column( Scheduler::sources( $ml, 'offer' ), 'id' ) ) . '|' . implode( ',', array_column( Scheduler::sources( $ml, 'content' ), 'id' ) ) );
	$check( 'izvor po proizvodu samo preko HTTP(S)/certifikata', 'da', $has( $throws( static fn() => Profile::from_array( array( 'id' => 'test-k887-x', 'sources' => array( array( 'id' => 'a', 'transport' => 'ftp', 'url' => 'ftp://x/a', 'per_item' => array( 'query' => array( 'k' => '{sku}' ) ), 'fields' => array() ) ) ) ) ), 'samo preko HTTP' ) );
	$check( 'parametri bez {sku} se odbijaju', 'da', $has( $throws( static fn() => Profile::from_array( array( 'id' => 'test-k887-x', 'sources' => array( array( 'id' => 'a', 'url' => 'https://x/a', 'per_item' => array( 'query' => array( 'k' => 'v' ) ), 'fields' => array() ) ) ) ) ), '{sku}' ) );

	echo "== 2. Svojstva (Normalizer, Field_Map, detekcija)\n";
	$xml = "{$work}/one.xml";
	file_put_contents( $xml, '<r><p><sku>S1</sku>' . preg_replace( '/^<\?xml[^>]+>/', '', str_replace( array( '<itemData><item>', '</item></itemData>' ), '', $answer( 'Crna' ) ) ) . '</p></r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$norm = static function ( array $attrs ) use ( $xml ): array {
		$src = array( 'id' => 'a', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'sku', 'attributes' => $attrs ) );
		$p   = Profile::from_array( array( 'id' => 'test-k887-x', 'sources' => array( $src ) ) );
		$n   = new Normalizer( $p->sources[0], $p );
		foreach ( Readers::make( 'xml' )->records( $xml, $p->sources[0] ) as $node ) {
			return array( $n->normalize( $node ), $n->mapped() );
		}
		return array( array(), array() );
	};
	$spec = array( 'path' => 'description/property', 'name' => 'name', 'value' => 'value' );
	[ $r, $m ] = $norm( $spec );
	$check( 'atributi: ponovljeni naziv → više vrijednosti, oznake iz naziva uklonjene, vrijednost do upisa netaknuta, prazno izostavljeno', '{"Boja":"Crna","Težina":["1 kg","2 kg"],"Zvuk & buka":"<b>Brzo</b> & tiho","Interno":"skriveno"}', $json( $r['attributes'] ?? null ) );
	$check( 'zadano: samo atributi (bez tablice u opisu)', 'attributes|-', implode( ',', array_diff( $m, array( 'sku' ) ) ) . '|' . ( isset( $r['specs'] ) ? 'da' : '-' ) );
	[ $r, $m ] = $norm( $spec + array( 'to' => 'description', 'skip' => array( 'Interno' ) ) );
	$check( 'opis: tablica bez isključenog, atributi se ne pišu', 'specs|Boja,Težina,Zvuk & buka|-', implode( ',', array_diff( $m, array( 'sku' ) ) ) . '|' . implode( ',', array_keys( $r['specs'] ?? array() ) ) . '|' . ( isset( $r['attributes'] ) ? 'da' : '-' ) );
	[ $r, $m ] = $norm( $spec + array( 'to' => 'both', 'global' => array( 'Boja' => $boja ) ) );
	$check( 'oboje + globalni atribut: Boja samo u globalnom atributu (pojmovi)', "attributes,specs,{$boja}|[\"Crna\"]|ne|ne", implode( ',', array_diff( $m, array( 'sku' ) ) ) . '|' . $json( $r[ $boja ] ?? null ) . '|' . $yn( isset( $r['attributes']['Boja'] ) ) . '|' . $yn( isset( $r['specs']['Boja'] ) ) );
	$check( 'Profile: nepoznato odredište se odbija', 'da', $has( $throws( static fn() => $norm( $spec + array( 'to' => 'x' ) ) ), 'postavke svojstava' ) );
	$check( 'Profile: globalni atribut koji je i zasebno mapiran se odbija', 'da', $has( $throws( static fn() => Profile::from_array( array( 'id' => 'test-k887-x', 'sources' => array( array( 'id' => 'a', 'transport' => 'file', 'format' => 'xml', 'fields' => array( 'sku' => 'sku', $boja => 'boja', 'attributes' => $spec + array( 'global' => array( 'Boja' => $boja ) ) ) ) ) ) ) ), 'postavke svojstava' ) );
	$table = Product_Writer::with_specs( 'Opis.', array( 'A & <i>B</i>' => '<script>x</script>1 < 2', 'B' => array( 'x', 'y' ), 'C' => '' ) );
	$check( 'tablica: nazivi i vrijednosti escapani, više vrijednosti spojeno, prazno izostavljeno, jednom i nakon ponovnog upisa', '1|1|da|da|ne', substr_count( $table, '<table' ) . '|' . substr_count( Product_Writer::with_specs( $table, array( 'A & <i>B</i>' => '1', 'B' => array( 'x', 'y' ) ) ), '<table' ) . '|' . $yn( str_contains( $table, '<th>A &amp; B</th>' ) && ! str_contains( $table, '<script' ) ) . '|' . $yn( str_contains( $table, '<td>x, y</td>' ) ) . '|' . $yn( str_contains( $table, '<th>C' ) ) );
	$check( 'bez svojstava tablica se uklanja, ostali opis ostaje', 'Opis.', Product_Writer::with_specs( $table, array() ) );

	$keys = array( array( 'path' => $spec, 'label' => 'description/property' ) );
	$got  = Field_Map::processed( 'attributes', 'description/property', array( 'to' => 'both', 'skip' => array( 'Interno', ' ' ), 'global' => array( array( 'Boja', $boja ) ) ), $keys, '' );
	$check( 'modal: postavke svojstava spremaju se uz par ključeva', "description/property|name|both|Interno|{$boja}", implode( '|', array( $got['path'] ?? '-', $got['name'] ?? '-', $got['to'] ?? '-', implode( ',', $got['skip'] ?? array() ), $got['global']['Boja'] ?? '-' ) ) );
	$check( 'modal: prikaz istih postavki (value_of)', '{"to":"both","skip":["Interno"],"global":[["Boja","' . $boja . '"]]}', $json( Field_Map::value_of( 'attributes', $got, $spec ) ) );
	$check( 'modal: zadano odredište se ne sprema (isti JSON kao prije)', $json( $spec ), $json( Field_Map::processed( 'attributes', 'description/property', array( 'to' => 'attributes' ), $keys, '' ) ) );
	$check( 'modal: globalni atribut koji trgovina nema se odbija (plugin ga ne stvara)', 'da', $has( $throws( static fn() => Field_Map::processed( 'attributes', 'description/property', array( 'global' => array( array( 'Boja', 'attr:999999' ) ) ), $keys, '' ) ), 'postojeći globalni atribut' ) );

	// A pairs key taken whole into a text field: the same properties, a table in HTML, "name: value" in text.
	$whole = static function ( array $fields ) use ( $xml ): array {
		$src = array( 'id' => 'a', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'sku' ) + $fields );
		$p   = Profile::from_array( array( 'id' => 'test-k887-x', 'sources' => array( $src ) ) );
		$n   = new Normalizer( $p->sources[0], $p );
		foreach ( Readers::make( 'xml' )->records( $xml, $p->sources[0] ) as $node ) {
			return $n->normalize( $node );
		}
		return array();
	};
	$r = $whole( array( 'description' => $spec, 'short_description' => $spec + array( 'skip' => array( 'Interno' ) ) ) );
	$check( 'skup svojstava izravno u Opis i Kratki opis: tablica (bez oznaka cbc:specs), isključeno izostavljeno, bez atributa', '1|da|ne|1|ne|-', implode( '|', array( substr_count( $r['description'] ?? '', '<table class="cbc-specs">' ), $yn( str_contains( $r['description'] ?? '', '<th>Boja</th><td>Crna</td>' ) ), $yn( str_contains( $r['description'] ?? '', 'cbc:specs' ) ), substr_count( $r['short_description'] ?? '', '<table' ), $yn( str_contains( $r['short_description'] ?? '', 'Interno' ) ), isset( $r['attributes'] ) ? 'da' : '-' ) ) );
	$check( 'opis iz skupa svojstava ostaje isti nakon upisa (with_specs)', $r['description'] ?? '', Product_Writer::with_specs( (string) ( $r['description'] ?? '' ), array() ) );
	$check( 'odredišta za skup svojstava: svojstva, opis, kratki opis da; šifra, cijena, količina, naziv ne', 'da,da,da|ne,ne,ne,ne', implode( ',', array_map( static fn( $c ) => $yn( Field_Map::takes_pairs( $c ) ), array( 'attribute', 'description', 'short_description' ) ) ) . '|' . implode( ',', array_map( static fn( $c ) => $yn( Field_Map::takes_pairs( $c ) ), array( 'sku', 'cost', 'stock', 'name' ) ) ) );
	$src  = array( 'id' => 'a', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'sku', 'name' => 'sku', 'cost' => 'c', 'stock' => 'q', 'attributes' => $spec ) );
	$fm   = static fn( array $s ) => cbc_test_field_map( Field_Map::html( array( Field_Map::view( $s, array(), true ) ) ) );
	$map  = $fm( $src );
	$out  = Field_Map::apply( array( $src ), array(), json_decode( cbc_test_field_map_post( $map, array( 'a' => array( 'description/property' => 'description', 'more' => array( array( 'key' => 'description/property', 'as' => 'attribute' ) ) ) ) ), true ) );
	$back = $fm( $out[0] );
	$check( 'mapiranje: isti skup svojstava u Opis i (Dodaj mapiranje) u Svojstva proizvoda, spremljeno i ponovno prikazano', $json( $spec ) . '|' . $json( $spec ) . '|description|name,attribute', $json( $out[0]['fields']['description'] ?? null ) . '|' . $json( $out[0]['fields']['attributes'] ?? null ) . '|' . ( $back['a']['keys'][ $back['a']['by']['description/property'] ]['as'] ?? '-' ) . '|' . implode( ',', array_column( $back['a']['more'] ?? array(), 'as' ) ) );
	$check( 'mapiranje: skup svojstava na cijenu ili količinu se ne sprema (ostaje njihov ključ)', '"c"|"q"', implode( '|', array_map( static fn( $as ) => (string) wp_json_encode( Field_Map::apply( array( $src ), array(), json_decode( cbc_test_field_map_post( $map, array( 'a' => array( 'description/property' => $as ) ) ), true ) )[0]['fields'][ $as ] ?? null, JSON_UNESCAPED_SLASHES ), array( 'cost', 'stock' ) ) ) );
	$check( 'izbornik retka skupa svojstava nema šifru, cijenu ni količinu', 'ne', $yn( (bool) array_intersect( array( 'sku', 'cost', 'stock' ), $map['a']['keys'][ $map['a']['by']['description/property'] ]['options'] ?? array( 'sku' ) ) ) );

	$detect = static function ( string $file, string $format, string $record ): string {
		$d = new Detector();
		foreach ( Readers::make( $format )->records( $file, array( 'format' => $format, 'record' => $record ) ) as $node ) {
			$d->add( $node );
		}
		$pairs = array_filter( $d->result( $format, $record )['fields'], static fn( $f ) => is_array( $f['path'] ) );
		return implode( ',', array_map( static fn( $f ) => $f['path']['path'] . '/' . $f['path']['name'] . '=' . $f['path']['value'], $pairs ) );
	};
	$valid = new \ReflectionMethod( Per_Item::class, 'valid' );
	$valid->setAccessible( true );
	$ans   = static function ( string $body ) use ( $work ): string {
		file_put_contents( "{$work}/ans.xml", $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return "{$work}/ans.xml";
	};
	$check( 'odgovor s drugom šifrom se odbija, s istom (bez razlike velikih slova i razmaka na kraju) ili bez šifre prihvaća', 'ne|da|da', implode( '|', array_map( $yn, array(
		$valid->invoke( null, $ans( '<r><item><key>DRUGI</key><name>x</name></item></r>' ), 'xml', 'ab-1', 'key' ),
		$valid->invoke( null, $ans( '<r><item><key>AB-1 </key><name>x</name></item></r>' ), 'xml', 'ab-1', 'key' ),
		$valid->invoke( null, $ans( '<r><item><name>x</name></item></r>' ), 'xml', 'ab-1', 'key' ),
	) ) ) );
	$check( 'detekcija (XML): description/property name + value je skup svojstava', 'description/property/name=value', $detect( $xml, 'xml', '/r/p' ) );
	$jfile = "{$work}/one.json";
	file_put_contents( $jfile, wp_json_encode( array( 'items' => array( array( 'sku' => 'J1', 'specs' => array( array( 'naziv' => 'Boja', 'vrijednost' => 'Plava' ), array( 'naziv' => 'Masa', 'vrijednost' => '3 kg' ) ) ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$check( 'detekcija (JSON): specs naziv + vrijednost', 'specs/naziv=vrijednost', $detect( $jfile, 'json', 'items' ) );

	echo "== 3. Tok na testnom dobavljaču (lažirani HTTP)\n";
	$custom = array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT );
	$data   = array(
		'id'             => $sup,
		'name'           => 'CBC test K887',
		'default_margin' => 0.2,
		'sources'        => array(
			array(
				'id'        => 'feed',
				'transport' => 'file',
				'format'    => 'xml',
				'record'    => '/r/p',
				'decimal'   => 'dot',
				'fields'    => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => 'cat', 'description' => 'opis' ),
			),
			array(
				'id'           => 'items',
				'role'         => 'price_stock',
				'transport'    => 'http',
				'url'          => "https://{$host}/api/PriceList.ashx?customerKey=k&password=p",
				'format'       => 'xml',
				'min_interval' => 0,
				'per_item'     => array( 'file' => 'ItemData.ashx', 'query' => array( 'itemKey' => '{sku}', 'extraInfo' => 'true' ), 'batch' => 10, 'pause' => 0 ),
				'fields'       => array( 'attributes' => $spec + array( 'to' => 'both', 'skip' => array( 'Interno' ), 'global' => array( 'Boja' => $boja ) ) ),
			),
		),
	);
	Profiles::save( $data );
	Settings::save_custom( $sup, true, array_merge( $custom, array( 'adopt' => 'none' ) ) );
	$feedxml = static function ( array $opis ) use ( &$tmp, $k ): string {
		$xml = '';
		foreach ( $opis as $i => $text ) {
			$xml .= sprintf( '<p><sku>%s</sku><name>CBC test K887 %d</name><cost>10</cost><stock>5</stock><cat>cbc-test K887</cat><opis>%s</opis></p>', $k( $i ), $i, $text );
		}
		$file  = wp_tempnam( 'cbc-k887' );
		$tmp[] = $file;
		file_put_contents( $file, "<r>{$xml}</r>" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $file;
	};
	$status = static fn( array $res ) => implode( '/', array_column( $res, 'status', 'source' ) );
	$apply  = static fn() => ( new Applier() )->run( Profiles::get( $sup ) );
	$pid    = static fn( int $i ) => (int) wc_get_product_id_by_sku( $k( $i ) );
	$prod   = static function ( int $i ) use ( $pid ): \WC_Product {
		wp_cache_flush();
		return wc_get_product( $pid( $i ) );
	};

	$res = ( new Fetcher() )->run( Profiles::get( $sup ), '', true, array( 'feed' => $feedxml( array( 1 => 'Opis 1', 2 => 'Opis 2', 3 => 'Opis 3' ) ) ) );
	$check( 'prije povezanih proizvoda: izvor po proizvodu bez poziva, preskočen (nije greška)', 'ok/skipped/0', $status( $res ) . '/' . count( $calls ) );
	$apply();
	$serve = array( $k( 1 ) => $answer( 'Crna', $k( 1 ) ), $k( 2 ) => $answer( 'Bijela' ), $k( 3 ) => $answer( 'Zelena', $k( 1 ) ) );
	$res   = ( new Fetcher() )->run( Profiles::get( $sup ), 'items' );
	$asked = array_map( static function ( $u ) { parse_str( (string) wp_parse_url( $u, PHP_URL_QUERY ), $q ); return wp_parse_url( $u, PHP_URL_PATH ) . '?' . $q['itemKey']; }, $calls );
	$check( 'ciklus sadržaja: tri povezana proizvoda, po jedan poziv, ItemData.ashx', "ok|/api/ItemData.ashx?{$k(1)},/api/ItemData.ashx?{$k(2)},/api/ItemData.ashx?{$k(3)}", $status( $res ) . '|' . implode( ',', $asked ) );
	$r1 = $row( 'items', $k( 1 ) );
	$check( 'odgovor iste šifre (1) i bez šifre (2) prihvaćen; odgovor šifre drugog proizvoda (3) odbijen, bez podataka', 'Crna|Bijela|ne', ( $r1[ $boja ][0] ?? '-' ) . '|' . ( $row( 'items', $k( 2 ) )[ $boja ][0] ?? '-' ) . '|' . $yn( isset( $row( 'items', $k( 3 ) )[ $boja ] ) ) );
	$p1 = $prod( 1 );
	wp_set_object_terms( $p1->get_id(), array(), 'pa_' . $slug );
	$apply();
	$p1    = $prod( 1 );
	$attrs = $p1->get_attributes();
	$local = array_map( static fn( $a ) => $a->get_name() . '=' . implode( '|', $a->get_options() ), array_filter( $attrs, static fn( $a ) => ! $a->is_taxonomy() ) );
	$check( 'lokalni atributi: više vrijednosti kao opcije, HTML kao tekst, bez praznog i isključenog', 'Težina=1 kg|2 kg,Zvuk & buka=Brzo & tiho', implode( ',', $local ) );
	$check( 'globalni atribut: pojam Crna (postojeći atribut, ne stvara se novi)', 'Crna|1', implode( ',', wp_get_object_terms( $p1->get_id(), 'pa_' . $slug, array( 'fields' => 'names' ) ) ) . '|' . count( array_filter( $attrs, static fn( $a ) => $a->is_taxonomy() ) ) );
	$desc = $p1->get_description();
	$check( 'opis: mapirani opis + tablica jednom, bez isključenog i globalnog', 'da|1|da|ne|ne', $yn( str_starts_with( $desc, 'Opis 1' ) ) . '|' . substr_count( $desc, '<table' ) . '|' . $yn( str_contains( $desc, '<th>Težina</th><td>1 kg, 2 kg</td>' ) ) . '|' . $yn( str_contains( $desc, 'Interno' ) ) . '|' . $yn( str_contains( $desc, '<th>Boja' ) ) );

	// The merchant's own attribute and a new description from the feed: the next sync keeps the one, one table.
	$manual = new \WC_Product_Attribute();
	$manual->set_name( 'Ručno' );
	$manual->set_options( array( 'trgovina' ) );
	$manual->set_visible( true );
	$p1->set_attributes( array_merge( $p1->get_attributes(), array( 'rucno' => $manual ) ) );
	$p1->save();
	$was = count( $calls );
	$res = ( new Fetcher() )->run( Profiles::get( $sup ), '', true, array( 'feed' => $feedxml( array( 1 => 'Opis 1 novi', 2 => 'Opis 2', 3 => 'Opis 3' ) ) ) );
	$res = array_merge( $res, ( new Fetcher() )->run( Profiles::get( $sup ), 'items' ) );
	$apply();
	$p1   = $prod( 1 );
	$desc = $p1->get_description();
	$check( 'ponovni ciklus: bez novih poziva (podaci svježi), izvor nepromijenjen', '0|ok/not_modified', ( count( $calls ) - $was ) . '|' . $status( $res ) );
	$check( 'ponovljena sinkronizacija: novi mapirani opis, tablica i dalje jednom', 'da|1', $yn( str_starts_with( $desc, 'Opis 1 novi' ) ) . '|' . substr_count( $desc, '<table' ) );
	$check( 'ručni atribut trgovine ostaje', 'trgovina', implode( '|', isset( $p1->get_attributes()['rucno'] ) ? $p1->get_attributes()['rucno']->get_options() : array() ) );

	// Properties no longer to the description: the table goes, the description stays.
	$data['sources'][1]['fields']['attributes']['to'] = 'attributes';
	Profiles::save( $data );
	( new Fetcher() )->run( Profiles::get( $sup ), 'items', false, array(), null, true );
	$p2 = $prod( 2 );
	( new Fetcher() )->run( Profiles::get( $sup ), '', true, array( 'feed' => $feedxml( array( 1 => 'Opis 1 novi', 2 => 'Opis 2 b', 3 => 'Opis 3' ) ) ) );
	$apply();
	$check( 'odredište samo atributi: tablica uklonjena iz opisa, opis ostaje; lokalna obrada bez poziva', 'Opis 2 b|0', $prod( 2 )->get_description() . '|' . ( count( $calls ) - $was ) );

	// Retry-After: product 4 linked, the supplier asks for a pause; every caller waits.
	( new Fetcher() )->run( Profiles::get( $sup ), '', true, array( 'feed' => $feedxml( array( 1 => 'Opis 1 novi', 2 => 'Opis 2 b', 3 => 'Opis 3', 4 => 'Opis 4' ) ) ) );
	$apply();
	$codes[ $k( 4 ) ] = 429;
	$was = count( $calls );
	$res = ( new Fetcher() )->run( Profiles::get( $sup ), 'items' );
	$after = count( $calls );
	$res2 = ( new Fetcher() )->run( Profiles::get( $sup ), 'items' );
	$check( 'Retry-After: jedan poziv (4 je na redu), zaustavljanje; sljedeći ciklus bez poziva (vrijedi za sve pozivatelje)', '1|0', ( $after - $was ) . '|' . ( count( $calls ) - $after ) );
	$check( 'poruka zadržavanja', 'da', $has( (string) ( end( $res2 )['message'] ?? '' ), 'ograničenje poziva' ) );
	$check( 'proizvodi s podacima zadržavaju ih (neuspjeh ne briše)', 'Crna', $row( 'items', $k( 1 ) )[ $boja ][0] ?? '-' );

	// Every request is a call: with an interval of an hour one run asks one product, and the run ends at once (no wait held).
	$lim                                 = $data;
	$lim['id']                           = 'test-k887-lim';
	$lim['sources'][1]['url']            = "https://{$host}/lim/PriceList.ashx";
	$lim['sources'][1]['min_interval']   = 3600;
	Profiles::save( $lim );
	foreach ( array( 1, 2, 3 ) as $i ) {
		$wpdb->insert( $wpdb->prefix . 'cbc_links', array( 'supplier' => 'test-k887-lim', 'sku' => $k( $i ) ) );
	}
	$was   = count( $calls );
	$start = microtime( true );
	$run   = Per_Item::fetch( Profiles::get( 'test-k887-lim' )->source_by_id( 'items' ), Profiles::get( 'test-k887-lim' ), new \ConnectByCode\Support\Budget( 20 ) );
	$check( 'interval izvora 1 h: jedan zahtjev u ciklusu, ostali čekaju sljedeći (bez čekanja u zadatku)', '1|1|da', ( count( $calls ) - $was ) . '|' . $run['asked'] . '|' . $yn( microtime( true ) - $start < 5 ) );
	$run = Per_Item::fetch( Profiles::get( 'test-k887-lim' )->source_by_id( 'items' ), Profiles::get( 'test-k887-lim' ), new \ConnectByCode\Support\Budget( 20 ) );
	$check( 'sljedeći ciklus unutar intervala: bez zahtjeva, poruka o čekanju', '0|da', ( count( $calls ) - $was - 1 ) . '|' . $has( $run['error'], 'ograničenje poziva' ) );

	echo "== 4. Statistika zalihe (kopija MICROLINE cjenika)\n";
	$src   = array( 'format' => 'xml', 'record' => '/priceList/item', 'decimal' => 'auto', 'encoding' => 'auto' );
	$tally = array();
	$n     = 0;
	foreach ( Readers::make( 'xml' )->records( "{$work}/microline-price-full.xml", $src ) as $node ) {
		Stock::tally( $tally, $node->leaves() );
		++$n;
	}
	$spec_s = Stock::spec( array( 'path' => '@quantityAvailable', 'mode' => 'quantity', 'rules' => array( array( 'op' => '<', 'value' => '0', 'status' => 'outofstock' ) ) ) );
	$counts = array( 'instock' => 0, 'outofstock' => 0 );
	foreach ( Readers::make( 'xml' )->records( "{$work}/microline-price-full.xml", $src ) as $node ) {
		$read = Stock::read( $spec_s, $node->values( '@quantityAvailable' )[0] ?? null, 'auto' );
		++$counts[ '' === $read['status'] ? ( $read['stock'] > 0 ? 'instock' : 'outofstock' ) : $read['status'] ];
	}
	$out = Stock::outcome( $spec_s, Stock::summary( $tally['@quantityAvailable'], $n ) );
	$check( 'točan broj prema pravilima (i negativne izvan popisa vrijednosti)', "da|{$counts['instock']}|{$counts['outofstock']}", $yn( $out['exact'] ) . '|' . $out['instock'] . '|' . $out['outofstock'] );
	$spec_x = Stock::spec( array( 'path' => '@quantityAvailable', 'mode' => 'quantity', 'rules' => array( array( 'op' => '<', 'value' => '-5', 'status' => 'outofstock' ) ) ) );
	$check( 'pravilo koje razdvaja negativne brojeve izvan popisa: ne nagađa se', 'ne', $yn( Stock::outcome( $spec_x, Stock::summary( $tally['@quantityAvailable'], $n ) )['exact'] || ! Stock::summary( $tally['@quantityAvailable'], $n )['more'] ) );
} finally {
	$clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	unregister_taxonomy( 'pa_' . $slug );
	echo "      uklonjeno: dobavljači test-k887-*, proizvodi CBC-TEST-K887-*, testni atribut, staging, veze, log, lokalni odgovori\n";
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_filter( (array) $profiles, static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k887' ), ARRAY_FILTER_USE_KEY ) ) ), md5( serialize( array_filter( (array) get_option( 'cbc_profiles' ), static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k887' ), ARRAY_FILTER_USE_KEY ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k887.php" "$WORK" "$RESET" 2>&1)"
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
