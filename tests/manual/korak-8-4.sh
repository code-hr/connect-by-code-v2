#!/usr/bin/env bash
# Ručna provjera koraka 8.4 (standardna WooCommerce polja): kratki opis, oznake proizvoda i klasa
# dostave kroz isti registar, mapiranje, normalizaciju, staging i upis; preporučena cijena se više ne
# nudi, a postojeće mapiranje je navedeno u upozorenju (od 8.7.3); nemapirana polja se ne diraju; bez
# suvišnih upisa.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-4.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-4.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog
# dobavljača: feedovi su lokalne privremene datoteke. Dobavljači su test-k84-*, šifre CBC-TEST-K84-*,
# oznake i klase dostave cbc-test-k84-*; na kraju se uklanjaju zajedno s proizvodima, vezama,
# stagingom i logom; proizvodi i veze pravih dobavljača uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak84)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k84.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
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
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k84-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};
$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k84-' ) ) );
$clean = static function () use ( $wpdb, $links, $ours ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k84-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k84-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( array( 'product_tag', 'product_shipping_class' ) as $taxonomy ) {
		// Terms of this test only: their names start with "CBC test K84".
		foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'name__like' => 'CBC test K84' ) ) as $term ) {
			wp_delete_term( $term->term_id, $taxonomy );
		}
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
$item  = static fn( string $sku, string $inner ) => "<p><code>{$sku}</code><name>CBC test K84 {$sku}</name><price>100</price><qty>3</qty>{$inner}</p>";
$names = static fn( int $id, string $taxonomy ) => implode( ',', wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names', 'orderby' => 'name' ) ) );
$count = static fn( string $taxonomy ) => count( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'name__like' => 'CBC test K84', 'fields' => 'ids' ) ) );

try {
	echo "== Kratki opis\n";
	$id = 'test-k84-opis';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'short_description' => 'kratko' ) );
	$fetch( $id, $item( 'CBC-TEST-K84-O1', '<kratko><![CDATA[<p><strong>Brzi</strong> stol</p><style>p{color:red}</style><script>alert(1)</script><a href="javascript:x()" onclick="y()">veza</a>]]></kratko>' ) );
	$r  = $apply( $id );
	$p  = wc_get_product( $pid( $id, 'CBC-TEST-K84-O1' ) );
	$sd = $p ? $p->get_short_description() : '';
	$check( 'upis u kratki opis proizvoda (set_short_description), opis ostaje prazan', '1/da/', $r['created'] . '/' . ( str_contains( $sd, '<strong>Brzi</strong> stol' ) ? 'da' : 'ne' ) . '/' . ( $p ? $p->get_description() : '-' ) );
	$check( 'siguran HTML: bez style, script, javascript: i onclick', 'ne/ne/ne/ne', implode( '/', array_map( static fn( $bad ) => str_contains( $sd, $bad ) ? 'da' : 'ne', array( 'color:red', 'alert', 'javascript', 'onclick' ) ) ) );
	$fetch( $id, $item( 'CBC-TEST-K84-O1', '<kratko><![CDATA[<p><strong>Brzi</strong> stol</p><style>p{color:red}</style><script>alert(1)</script><a href="javascript:x()" onclick="y()">veza</a>]]></kratko>' ) );
	$r = $apply( $id );
	$check( 'isti feed: nijedan upis', '0/0/0', $r['created'] . '/' . $r['offer'] . '/' . $r['content'] );
	$fetch( $id, $item( 'CBC-TEST-K84-O1', '<kratko>Novi kratki opis</kratko>' ) );
	$r = $apply( $id );
	$p = wc_get_product( $pid( $id, 'CBC-TEST-K84-O1' ) );
	$check( 'promjena kratkog opisa: samo sadržaj, ne ponuda', '1/0/Novi kratki opis', $r['content'] . '/' . $r['offer'] . '/' . ( $p ? $p->get_short_description() : '-' ) );
	$fetch( $id, $item( 'CBC-TEST-K84-O1', '' ) );
	$r = $apply( $id );
	$p = wc_get_product( $pid( $id, 'CBC-TEST-K84-O1' ) );
	$check( 'ključ nestao iz zapisa: kratki opis se prazni (kao opis)', '1/', $r['content'] . '/' . ( $p ? $p->get_short_description() : '-' ) );

	echo "== Oznake proizvoda\n";
	$old_tag = wp_insert_term( 'CBC test K84 Postojeća', 'product_tag' );
	$id      = 'test-k84-tag';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'tags' => array( 'oznaka', array( 'path' => 'popis', 'split' => ';' ), 'oznake/o' ) ) );
	$fetch(
		$id,
		$item( 'CBC-TEST-K84-T1', '<oznaka>CBC test K84 Jedna</oznaka>' )
		. $item( 'CBC-TEST-K84-T2', '<popis>CBC test K84 Postojeća; cbc test k84 jedna ;CBC test K84 Nova</popis><oznake><o>CBC test K84 Lista A</o><o>CBC test K84 Lista B</o></oznake>' )
		. $item( 'CBC-TEST-K84-T3', '<oznaka>CBC test K84 Jedna, s zarezom</oznaka><popis></popis>' )
	);
	$r  = $apply( $id );
	$t1 = $pid( $id, 'CBC-TEST-K84-T1' );
	$t2 = $pid( $id, 'CBC-TEST-K84-T2' );
	$t3 = $pid( $id, 'CBC-TEST-K84-T3' );
	$check( 'jedna oznaka', 'CBC test K84 Jedna', $names( $t1, 'product_tag' ) );
	$check( 'više oznaka: separator, lista, više ključeva; postojeća i velika/mala slova bez duplikata', 'CBC test K84 Jedna,CBC test K84 Lista A,CBC test K84 Lista B,CBC test K84 Nova,CBC test K84 Postojeća', $names( $t2, 'product_tag' ) );
	$check( 'zarez nije separator bez postavke: jedna oznaka', 'CBC test K84 Jedna, s zarezom', $names( $t3, 'product_tag' ) );
	$check( 'postojeći termin ponovno korišten, novi kreirani jednom', '6/' . ( is_array( $old_tag ) ? $old_tag['term_id'] : '-' ), $count( 'product_tag' ) . '/' . implode( ',', array_intersect( wp_get_object_terms( $t2, 'product_tag', array( 'fields' => 'ids' ) ), is_array( $old_tag ) ? array( $old_tag['term_id'] ) : array() ) ) );
	$fetch( $id, $item( 'CBC-TEST-K84-T1', '<oznaka></oznaka>' ) . $item( 'CBC-TEST-K84-T2', '<oznaka>CBC test K84 Nova</oznaka>' ) . $item( 'CBC-TEST-K84-T3', '<oznaka>!!!</oznaka>' ) );
	$r = $apply( $id );
	$check( 'prazna i neispravna vrijednost ne brišu oznake; nova lista zamjenjuje staru', 'CBC test K84 Jedna/CBC test K84 Nova/CBC test K84 Jedna, s zarezom/1', $names( $t1, 'product_tag' ) . '/' . $names( $t2, 'product_tag' ) . '/' . $names( $t3, 'product_tag' ) . '/' . $r['content'] );
	$check( 'nijedan novi termin ni duplikat; neispravna oznaka u logu', '6/da', $count( 'product_tag' ) . '/' . ( str_contains( $log( $id ), 'nije valjana oznaka, npr. !!!' ) ? 'da' : 'ne' ) );

	echo "== Klasa dostave\n";
	$mala  = wp_insert_term( 'CBC test K84 Mala pošiljka', 'product_shipping_class', array( 'slug' => 'cbc-test-k84-small-package' ) );
	$vel   = wp_insert_term( 'CBC test K84 Velika pošiljka', 'product_shipping_class', array( 'slug' => 'cbc-test-k84-large-package' ) );
	$dvoj1 = wp_insert_term( 'CBC test K84 Dvojna', 'product_shipping_class', array( 'slug' => 'cbc-test-k84-x' ) );
	$dvoj2 = wp_insert_term( 'CBC test K84 Druga', 'product_shipping_class', array( 'slug' => 'cbc-test-k84-dvojna' ) );
	$id    = 'test-k84-dostava';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'shipping_class' => array( 'path' => 'dostava', 'map' => array( 'small-package' => 'cbc-test-k84-small-package', 'large-package' => 'CBC test K84 Velika pošiljka' ) ) ) );
	$fetch( $id, $item( 'CBC-TEST-K84-D1', '<dostava>small-package</dostava>' ) . $item( 'CBC-TEST-K84-D2', '<dostava>large-package</dostava>' ) . $item( 'CBC-TEST-K84-D3', '<dostava>pallet</dostava>' ) . $item( 'CBC-TEST-K84-D4', '<dostava>CBC test K84 Dvojna</dostava>' ) );
	$r     = $apply( $id );
	$class = static fn( string $sku ) => ( $p = wc_get_product( $pid( 'test-k84-dostava', $sku ) ) ) ? (string) $p->get_shipping_class() : '-';
	$check( 'pretvorba u postojeću klasu po slugu i po nazivu', 'cbc-test-k84-small-package/cbc-test-k84-large-package', $class( 'CBC-TEST-K84-D1' ) . '/' . $class( 'CBC-TEST-K84-D2' ) );
	$check( 'nepoznata (pallet) i dvoznačna klasa: novi proizvod bez klase, nijedna klasa nije kreirana', '//4', $class( 'CBC-TEST-K84-D3' ) . '/' . $class( 'CBC-TEST-K84-D4' ) . '/' . $count( 'product_shipping_class' ) );
	$logged = $log( $id );
	$check( 'upozorenje u logu: nema takve klase, više klasa', 'da/da', ( str_contains( $logged, 'trgovina nema takvu klasu dostave, npr. pallet' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $logged, 'odgovara više klasa dostave' ) ? 'da' : 'ne' ) );
	$fetch( $id, $item( 'CBC-TEST-K84-D1', '<dostava>pallet</dostava>' ) . $item( 'CBC-TEST-K84-D2', '<dostava>large-package</dostava>' ) . $item( 'CBC-TEST-K84-D3', '<dostava>pallet</dostava>' ) . $item( 'CBC-TEST-K84-D4', '<dostava>CBC test K84 Dvojna</dostava>' ) );
	$r = $apply( $id );
	$check( 'nepoznata klasa kod postojećeg: klasa ostaje, bez upisa', 'cbc-test-k84-small-package/0', $class( 'CBC-TEST-K84-D1' ) . '/' . $r['content'] );
	$fetch( $id, $item( 'CBC-TEST-K84-D1', '<dostava>large-package</dostava>' ) . $item( 'CBC-TEST-K84-D2', '<dostava></dostava>' ) . $item( 'CBC-TEST-K84-D3', '<dostava>pallet</dostava>' ) . $item( 'CBC-TEST-K84-D4', '<dostava>CBC test K84 Dvojna</dostava>' ) );
	$r = $apply( $id );
	$check( 'promjena klase se upisuje; prazna vrijednost uklanja klasu', 'cbc-test-k84-large-package//2', $class( 'CBC-TEST-K84-D1' ) . '/' . $class( 'CBC-TEST-K84-D2' ) . '/' . $r['content'] );

	echo "== Nemapirana polja i proizvodi koje plugin ne vodi\n";
	$id = 'test-k84-bez';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
	$fetch( $id, $item( 'CBC-TEST-K84-N1', '<kratko>x</kratko><oznaka>CBC test K84 Ne</oznaka><dostava>small-package</dostava>' ) );
	$apply( $id );
	$n1 = $pid( $id, 'CBC-TEST-K84-N1' );
	$p  = wc_get_product( $n1 );
	$p->set_short_description( 'Ručni kratki opis' );
	$p->set_shipping_class_id( is_array( $vel ) ? $vel['term_id'] : 0 );
	$p->save();
	wp_set_object_terms( $n1, array( 'CBC test K84 Ručna' ), 'product_tag' );
	\ConnectByCode\Import\Staging::rewrite( $id );
	$fetch( $id, $item( 'CBC-TEST-K84-N1', '<kratko>y</kratko>' ) );
	$r = $apply( $id );
	$p = wc_get_product( $n1 );
	$check( 'nemapirano: ručni kratki opis, oznaka i klasa ostaju i kod ponovnog upisa sadržaja', '1/Ručni kratki opis/CBC test K84 Ručna/cbc-test-k84-large-package', $r['content'] . '/' . $p->get_short_description() . '/' . $names( $n1, 'product_tag' ) . '/' . $p->get_shipping_class() );
	$check( 'staging bez nemapiranih polja (isti hash kao prije 8.4)', 'nema/nema/nema', implode( '/', array_map( static fn( $f ) => $val( $row( $id, 'CBC-TEST-K84-N1' ), $f ), array( 'short_description', 'tags', 'shipping_class' ) ) ) );
	$id2 = 'test-k84-tudi';
	$save( $id2, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'short_description' => 'kratko', 'tags' => 'oznaka' ) );
	// The shop's own product stays its own whatever the shop's global rule is ("Ne mijenjaj" for this supplier).
	ConnectByCode\Support\Settings::save_custom( $id2, true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ), array( 'adopt' => 'none' ) ) );
	$own = new \WC_Product_Simple();
	$own->set_sku( 'CBC-TEST-K84-SHOP' );
	$own->set_name( 'CBC test K84 trgovina' );
	$own->set_short_description( 'Opis trgovine' );
	$own_id = $own->save();
	wp_set_object_terms( $own_id, array( 'CBC test K84 Trgovina' ), 'product_tag' );
	$fetch( $id2, $item( 'CBC-TEST-K84-SHOP', '<kratko>Dobavljač</kratko><oznaka>CBC test K84 Dobavljač</oznaka>' ) );
	$apply( $id2 );
	$own = wc_get_product( $own_id );
	$check( 'proizvod trgovine (nije kreirao plugin): kratki opis i oznake netaknuti', 'Opis trgovine/CBC test K84 Trgovina', $own->get_short_description() . '/' . $names( $own_id, 'product_tag' ) );
	wp_delete_post( $own_id, true );

	echo "== Mapiranje (čarobnjak i tab Mapiranje dijele kod)\n";
	$scan = array_map(
		static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ),
		array( 'code', 'name', 'price', 'qty', 'kratkiOpis', 'tags', 'tag2', 'shippingClass', 'mpc' ),
		array( 'A1', 'Stol', '10', '3', 'Kratko', 'a;b', 'c', 'small-package', '20' )
	);
	$src  = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'msrp' => 'mpc' ), 'msrp_vat_included' => true );
	$view = Field_Map::view( $src, array( 'fields' => $scan ), true );
	$html = Field_Map::html( array( $view ) );
	$form = cbc_test_field_map( $html );
	$by   = $form['feed']['by'];
	$k    = $form['feed']['keys'];
	$check( 'izbornik: Kratki opis, Oznaka proizvoda, Klasa dostave i Preporučena prodajna cijena (izbor od 8.8.6)', 'da/da/da/da', implode( '/', array_map( static fn( $c ) => in_array( $c, $k[ $by['code'] ]['options'], true ) ? 'da' : 'ne', array( 'short_description', 'tag', 'shipping_class', 'msrp' ) ) ) );
	$check( 'spremljena preporučena cijena: izbor u tablici, bez upozorenja (8.8.6)', 'msrp/', $k[ $by['mpc'] ]['as'] . '/' . implode( ',', $view['rules'] ) );
	$post   = json_decode( cbc_test_field_map_post( $form, array( 'feed' => array( 'kratkiOpis' => 'short_description', 'tags' => 'tag', 'tag2' => 'tag', 'shippingClass' => 'shipping_class' ) ) ), true );
	$fields = Field_Map::apply( array( $src ), array( 'feed' => $scan ), $post )[0]['fields'];
	$check( 'spremljeno u profil (samo ključevi); preporučena cijena ostaje (8.8.6)', '"kratkiOpis"/["tags","tag2"]/"shippingClass"/"mpc"', implode( '/', array_map( static fn( $f ) => wp_json_encode( $fields[ $f ] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), array( 'short_description', 'tags', 'shipping_class', 'msrp' ) ) ) );
	$again = cbc_test_field_map( Field_Map::html( array( Field_Map::view( array_merge( $src, array( 'fields' => $fields ) ), array( 'fields' => $scan ), true ) ) ) );
	$ka    = $again['feed']['keys'];
	$check( 'ponovno učitano: isti izbori', 'short_description/tag/tag/shipping_class', $ka[ $by['kratkiOpis'] ]['as'] . '/' . $ka[ $by['tags'] ]['as'] . '/' . $ka[ $by['tag2'] ]['as'] . '/' . $ka[ $by['shippingClass'] ]['as'] );
	$check( 'spremanje bez izmjena daje isti JSON', 'isto', wp_json_encode( $fields ) === wp_json_encode( Field_Map::apply( array( array_merge( $src, array( 'fields' => $fields ) ) ), array( 'feed' => $scan ), json_decode( cbc_test_field_map_post( $again ), true ) )[0]['fields'] ) ? 'isto' : 'različito' );
	$sug = ( new \ConnectByCode\Import\Detector() )->detect( $file( implode( '', array_map( static fn( $i ) => "<p><code>A{$i}</code><naziv>Stol {$i}</naziv><cijena>1{$i}</cijena><kolicina>{$i}</kolicina><kratkiOpis>Kratko {$i}</kratkiOpis><oznake>a{$i}</oznake><klasaDostave>x</klasaDostave><mpc>2{$i}</mpc></p>", range( 1, 3 ) ) ) ) )['suggestion'];
	$check( 'prijedlog po nazivu: kratki opis, oznake, klasa dostave; preporučena cijena po nazivu mpc (8.8.6, sprema se samo uz podatak o PDV-u)', 'kratkiOpis/oznake/klasaDostave/mpc', implode( '/', array_map( static fn( $f ) => is_string( $sug[ $f ] ?? null ) ? $sug[ $f ] : '-', array( 'short_description', 'tags', 'shipping_class', 'msrp' ) ) ) );

	echo "== Predlošci i cijene\n";
	foreach ( Wizard::templates() as $tid => $tpl ) {
		$views = array_map( static fn( $s ) => Field_Map::view( $s, array(), $s['id'] === Profile::main( $tpl['sources'] ) ), $tpl['sources'] );
		$out   = Field_Map::apply( $tpl['sources'], array(), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views ) ), 'msan' === $tid ? array( 'prices' => array( 'stock' => array( 'mode' => 'status', 'rules' => array( array( 'op' => '=', 'value' => '0', 'status' => 'outofstock' ), array( 'op' => '>=', 'value' => '1', 'status' => 'instock' ) ) ) ) ) : array() ), true ) );
		// MSAN's levels are a status whose rules the user gives (8.7.4): with them, the rest is the same JSON.
		$check( "predložak {$tid}: spremanje bez izmjena daje isti JSON" . ( 'msan' === $tid ? ' (osim pravila zalihe korisnika)' : '' ), 'isto', wp_json_encode( 'msan' === $tid ? array_map( static fn( $s ) => array_diff_key( $s['fields'], array_flip( array( 'stock', 'in_stock' ) ) ), $out ) : $out ) === wp_json_encode( 'msan' === $tid ? array_map( static fn( $s ) => array_diff_key( $s['fields'], array_flip( array( 'stock', 'in_stock' ) ) ), $tpl['sources'] ) : $tpl['sources'] ) ? 'isto' : 'različito' );
	}
	$id = 'test-k84-mpc';
	$save( $id, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'msrp' => 'mpc' ), array( 'msrp_vat_included' => true, 'vat_rate' => 25 ) );
	$fetch( $id, $item( 'CBC-TEST-K84-M1', '<mpc>500</mpc>' ) );
	$apply( $id );
	$m = wc_get_product( $pid( $id, 'CBC-TEST-K84-M1' ) );
	$o = wc_get_product( $pid( 'test-k84-bez', 'CBC-TEST-K84-N1' ) );
	$check( 'preporučena cijena spremljena kao prije, ali ne utječe na cijenu (ista nabavna = ista cijena, bez akcije)', '400/da/', $val( $row( $id, 'CBC-TEST-K84-M1' ), 'msrp' ) . '/' . ( $m && $o && $m->get_regular_price() === $o->get_regular_price() ? 'da' : 'ne' ) . '/' . ( $m ? $m->get_sale_price() : '-' ) );

	echo "== PDV nabavne (8.3): stopa 0, neispravna stopa\n";
	foreach ( array( 'nula' => array( 0, '125' ), 'ključ 0' => array( 'pdv', '125' ), 'neispravna' => array( 'krivo', 'nema' ) ) as $label => [ $rate, $expected ] ) {
		$vid = 'test-k84-vat-' . sanitize_title( $label );
		$save( $vid, array( 'sku' => 'code', 'name' => 'name', 'cost' => array( 'path' => 'nabavna', 'vat_included' => true, 'vat_rate' => $rate ), 'stock' => 'qty' ) );
		$fetch( $vid, $item( 'CBC-TEST-K84-V1', '<nabavna>125</nabavna><pdv>0</pdv><krivo>abc</krivo>' ) );
		$check( "stopa {$label}: nabavna", $expected, $val( $row( $vid, 'CBC-TEST-K84-V1' ), 'cost' ) );
	}
} finally {
	$removed = $clean();
	printf( "      uklonjeno: dobavljači test-k84-*, %d proizvoda, oznake i klase dostave testa\n", $removed );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k84.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
