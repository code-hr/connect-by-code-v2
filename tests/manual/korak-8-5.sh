#!/usr/bin/env bash
# Ručna provjera koraka 8.5 (prošireno dinamičko mapiranje): globalni atributi, dodatne taksonomije,
# ACF polja i dopuštena meta polja trgovine kroz isti registar, mapiranje, normalizaciju, staging i
# upis; nedostupno odredište se preskače i vraća; bez suvišnih upisa, brzi put cijena netaknut.
#
# Globalni atribut, taksonomija i meta su STVARNI (WooCommerce/WordPress API, privremeno u ovom
# pokretanju). ACF: kad je aktivan, STVARNI ACF API s izoliranim testnim grupama group_cbck85*
# (postojeće grupe se ne diraju), oznaka [STVARNI ACF]; kad nije instaliran, njegove funkcije su
# SIMULIRANE u ovom pokretanju, oznaka [SIMULIRANO]. YITH Brands (yith_product_brand) se testira
# stvarno kad je aktivan, inače se ta provjera preskače. Brend jednom: marža po brendu, WooCommerce
# brendovi i odabrane taksonomije iz postavke polja Brend.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-5.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-5.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK. Ne zove nijednog
# dobavljača: feedovi su lokalne privremene datoteke. Dobavljači su test-k85-*, šifre CBC-TEST-K85-*,
# atribut cbck85boja, taksonomija cbc_k85_serija; na kraju se uklanjaju zajedno s proizvodima, vezama,
# stagingom, logom i terminima; proizvodi i veze pravih dobavljača uspoređuju se prije i poslije.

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

WORK="$(mktemp -d -t cbc-korak85)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k85.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;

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
	$ours = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE supplier LIKE 'test-k85-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return sprintf( '%d proizvoda, %d veza, %s', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) - $ours, count( $rows ), md5( serialize( $rows ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
};

// Test taxonomy and attributes of this run (WooCommerce registers pa_ taxonomies only on init).
$serija = 'cbc_k85_serija';
$tax    = static function () use ( $serija ): void {
	register_taxonomy( $serija, 'product', array( 'hierarchical' => true, 'show_ui' => true, 'labels' => array( 'name' => 'CBC test serije', 'singular_name' => 'CBC test serija' ) ) );
};
$tax();
$attrs = array();
foreach ( array( 'cbck85boja' => 'CBC test K85 Boja', 'cbck85mat' => 'CBC test K85 Materijal' ) as $slug => $label ) {
	$attrs[ $slug ] = (int) wc_attribute_taxonomy_id_by_name( $slug );
	if ( $attrs[ $slug ] ) {
		register_taxonomy( 'pa_' . $slug, 'product', array( 'hierarchical' => false ) );
	}
}

// ACF: the real API when ACF is active (isolated groups group_cbck85*, removed at the end; the
// shop's own groups are never touched), else its functions SIMULATED in this run.
$sim = ! function_exists( 'acf_get_field_groups' );
$S   = $sim ? ' [SIMULIRANO]' : ' [STVARNI ACF]';
$GLOBALS['cbc_k85_calls'] = 0;
$acf_group = static fn( string $key, string $title, string $param, string $value, array $fields, bool $active = true ) => array(
	'key'      => 'group_cbck85' . $key,
	'title'    => $title,
	'active'   => $active,
	'location' => array( array( array( 'param' => $param, 'operator' => '==', 'value' => $value ) ) ),
	'fields'   => $fields,
);
$f = static fn( string $key, string $label, string $type, array $more = array() ) => array_merge( array( 'key' => 'field_cbck85_' . $key, 'label' => $label, 'name' => 'cbck85_' . $key, 'type' => $type ), $more );
$acf_groups = array(
	$acf_group(
		'a',
		'CBC test Tehnički',
		'post_type',
		'product',
		array(
			$f( 'text', 'Šifra modela', 'text' ),
			$f( 'area', 'Napomena za kupca', 'textarea' ),
			$f( 'num', 'Snaga', 'number' ),
			$f( 'url', 'Web', 'url' ),
			$f( 'mail', 'E-adresa', 'email' ),
			$f( 'sel', 'Veličina', 'select', array( 'choices' => array( 's' => 'Mala', 'l' => 'Velika' ) ) ),
			$f( 'radio', 'Eko', 'radio', array( 'choices' => array( 'da' => 'Eko', 'ne' => 'Nije eko' ) ) ),
			$f( 'bool', 'Istaknuto', 'true_false' ),
			$f( 'html', 'Detalji', 'wysiwyg' ),
			$f( 'note_a', 'Napomena', 'text' ),
			$f( 'multi', 'Više veličina', 'select', array( 'multiple' => 1, 'choices' => array( 'a' => 'A' ) ) ),
			$f( 'rep', 'Ponavljač', 'repeater' ),
			$f( 'flex', 'Fleksibilno', 'flexible_content' ),
			$f( 'rel', 'Veza', 'relationship' ),
			$f( 'obj', 'Objekt', 'post_object' ),
			$f( 'gal', 'Galerija', 'gallery' ),
			$f( 'img', 'Slika', 'image' ),
			$f( 'file', 'Datoteka', 'file' ),
		)
	),
	$acf_group( 'b', 'CBC test Kategorija', 'post_taxonomy', 'product_cat:cbc-test-k85-kat', array( $f( 'note_b', 'Napomena', 'text' ) ) ),
	$acf_group( 'c', 'CBC test Objave', 'post_type', 'post', array( $f( 'post', 'Objava', 'text' ) ) ),
	$acf_group( 'd', 'CBC test Isključena', 'post_type', 'product', array( $f( 'off', 'Isključeno', 'text' ) ), false ),
);

if ( $sim ) {
	$GLOBALS['cbc_k85_acf'] = array( 'off' => array(), 'written' => array(), 'groups' => array_map( static fn( $g ) => array_diff_key( $g, array( 'fields' => 1 ) ), $acf_groups ), 'fields' => array_column( $acf_groups, 'fields', 'key' ) );

	function acf_get_field_groups( $filter = array() ) {
		$acf = $GLOBALS['cbc_k85_acf'];
		$out = array();
		foreach ( $acf['groups'] as $group ) {
			if ( in_array( $group['key'], $acf['off'], true ) ) {
				continue;
			}
			if ( isset( $filter['post_id'] ) ) {
				$rule = $group['location'][0][0];
				$on   = 'post_type' === $rule['param'] ? get_post_type( $filter['post_id'] ) === $rule['value'] : has_term( explode( ':', $rule['value'] )[1], 'product_cat', $filter['post_id'] );
				if ( ! $on || empty( $group['active'] ) ) {
					continue;
				}
			}
			$out[] = $group;
		}

		return $out;
	}

	function acf_get_fields( $group ) {
		return $GLOBALS['cbc_k85_acf']['fields'][ $group['key'] ] ?? array();
	}

	function update_field( $key, $value, $post_id ) {
		$GLOBALS['cbc_k85_acf']['written'][ $post_id ][ $key ] = $value;
		++$GLOBALS['cbc_k85_calls'];

		return true;
	}
} else {
	// Every real write goes through this filter: counted, the value untouched.
	add_filter(
		'acf/update_value',
		static function ( $value ) {
			++$GLOBALS['cbc_k85_calls'];

			return $value;
		}
	);
}

$acf_left = static fn() => ! $sim && array_filter( array_map( static fn( $g ) => acf_get_field_group( $g['key'] ), $acf_groups ) );
$acf_drop = static function () use ( $sim, $acf_groups ): void {
	foreach ( $sim ? array() : $acf_groups as $g ) {
		$found = acf_get_field_group( $g['key'] );
		if ( $found && ! empty( $found['ID'] ) ) {
			acf_delete_field_group( $found['ID'] );
		}
	}
};
$acf_make = static function () use ( $sim, $acf_groups ): void {
	foreach ( $sim ? array() : $acf_groups as $g ) {
		acf_import_field_group( $g );
	}
};
// A group switched off or on again (ACF: the group's "Active"; it is gone from products meanwhile).
$acf_off  = static function ( string $key, bool $off ) use ( $sim ): void {
	if ( $sim ) {
		$GLOBALS['cbc_k85_acf']['off'] = $off ? array( $key ) : array();
		return;
	}
	$group           = acf_get_field_group( $key );
	$group['active'] = ! $off;
	acf_update_field_group( $group );
};
// The value a product has: what update_field() stored, as text; nema when it has none.
$acf   = static function ( int $id, string $key ) use ( $sim ): string {
	if ( $sim ) {
		$written = $GLOBALS['cbc_k85_acf']['written'][ $id ] ?? array();

		return array_key_exists( 'field_cbck85_' . $key, $written ) ? var_export( (string) $written[ 'field_cbck85_' . $key ], true ) : 'nema'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
	}

	return metadata_exists( 'post', $id, 'cbck85_' . $key ) ? var_export( (string) get_post_meta( $id, 'cbck85_' . $key, true ), true ) : 'nema'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
};
$calls = static fn() => $GLOBALS['cbc_k85_calls'];

$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k85-' ) ) );
$clean = static function ( bool $attributes ) use ( $wpdb, $links, $ours, $serija, &$attrs, $acf_drop ): int {
	$owned = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k85-%' AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $owned as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k85-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$acf_drop();
	foreach ( array_filter( array( $serija, 'pa_cbck85boja', 'pa_cbck85mat', 'product_cat', 'product_tag', 'product_brand', 'yith_product_brand' ), 'taxonomy_exists' ) as $taxonomy ) {
		foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'name__like' => 'CBC test K85' ) ) as $term ) {
			wp_delete_term( $term->term_id, $taxonomy );
		}
	}
	if ( $attributes ) {
		foreach ( $attrs as $slug => $id ) {
			foreach ( get_terms( array( 'taxonomy' => 'pa_' . $slug, 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
				wp_delete_term( $term, 'pa_' . $slug );
			}
			if ( $id ) {
				wc_delete_attribute( $id );
			}
			$attrs[ $slug ] = 0;
		}
	}

	return count( $owned );
};

if ( $ours() || array_filter( $attrs ) || $acf_left() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean( true ) );
}

$before = $real();

// Meta: one registered for products, others allowed through the filter (some never may be).
register_post_meta( 'product', 'k85_reg', array( 'single' => true, 'type' => 'integer', 'description' => 'CBC test registrirano' ) );
register_post_meta( 'product', '_k85_hidden', array( 'single' => true, 'type' => 'string' ) );
add_filter( 'cbc_meta_targets', static fn( $keys ) => $keys + array( 'k85_jamstvo' => 'CBC test jamstvo', '_price' => 'Cijena', 'total_sales' => 'Prodano', 'cbc_owner' => 'Vlasnik', '_sku' => 'Šifra', 'k85 loš ključ' => 'Loš' ) );

$n     = 0;
$file  = static function ( string $xml ) use ( $work, &$n ): string {
	$path = $work . '/feed-' . ( ++$n ) . '.xml';
	file_put_contents( $path, '<?xml version="1.0" encoding="UTF-8"?><r>' . $xml . '</r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$save  = static function ( string $id, array $fields ): Profile {
	$profile = Profiles::save( array( 'id' => $id, 'sources' => array( array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => $fields ) ) ) );
	$rules   = Rules::for( $profile );
	$rules->set_default( 0.2 );
	$rules->save();

	return $profile;
};
$fetch = static fn( string $id, string $xml ) => ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $file( $xml ) ) )[0] ?? array();
$apply = static fn( string $id ) => ( new Applier() )->run( Profiles::get( $id ) );
$row   = static fn( string $id, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$hash  = static fn( string $id, string $sku ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT content_hash FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$val   = static fn( array $data, string $field ) => array_key_exists( $field, $data ) ? wp_json_encode( $data[ $field ], JSON_UNESCAPED_UNICODE ) : 'nema';
$log   = static fn( string $id, string $event ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(message SEPARATOR ' | ') FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = %s", $id, $event ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$pid   = static fn( string $id, string $sku ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier = %s AND sku = %s", $id, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$names = static fn( int $id, string $taxonomy ) => implode( ',', wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names', 'orderby' => 'name' ) ) );
$count = static fn( string $taxonomy ) => count( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'fields' => 'ids' ) ) );
$has   = static fn( array $list, array $ids ) => implode( '/', array_map( static fn( $c ) => isset( $list[ $c ] ) ? 'da' : 'ne', $ids ) );

try {
	foreach ( $attrs as $slug => $id ) {
		$made = wc_create_attribute( array( 'name' => 'cbck85boja' === $slug ? 'CBC test K85 Boja' : 'CBC test K85 Materijal', 'slug' => $slug ) );
		if ( is_wp_error( $made ) ) {
			throw new \RuntimeException( $made->get_error_message() );
		}
		$attrs[ $slug ] = (int) $made;
		register_taxonomy( 'pa_' . $slug, 'product', array( 'hierarchical' => false ) );
	}
	$boja = 'attr:' . $attrs['cbck85boja'];
	$mat  = 'attr:' . $attrs['cbck85mat'];
	wp_insert_term( 'CBC test K85 Crvena', 'pa_cbck85boja' );
	wp_insert_term( 'CBC test K85 Postojeća', $serija );
	$pa = wp_insert_term( 'CBC test K85 A', $serija );
	$pb = wp_insert_term( 'CBC test K85 B', $serija );
	wp_insert_term( 'CBC test K85 Dvojna', $serija, array( 'parent' => $pa['term_id'], 'slug' => 'cbc-test-k85-dvojna-a' ) );
	wp_insert_term( 'CBC test K85 Dvojna', $serija, array( 'parent' => $pb['term_id'], 'slug' => 'cbc-test-k85-dvojna-b' ) );
	$kat = wp_insert_term( 'CBC test K85 Kat', 'product_cat', array( 'slug' => 'cbc-test-k85-kat' ) );
	$acf_make();
	Targets::reset();

	echo "== Otkrivanje (1, 5, 7, 8, 12)\n";
	$c = Field_Map::choices();
	$check( '1 globalni atributi u skupini Atributi, po id-u', 'da/da/Atributi/CBC test K85 Boja', $has( $c, array( $boja, $mat ) ) . '/' . ( $c[ $boja ]['group'] ?? '-' ) . '/' . ( $c[ $boja ]['label'] ?? '-' ) );
	$check( '5 testna taksonomija u Dodatnim taksonomijama', 'da/Dodatne taksonomije/CBC test serija', $has( $c, array( 'tax:' . $serija ) ) . '/' . ( $c[ 'tax:' . $serija ]['group'] ?? '-' ) . '/' . ( $c[ 'tax:' . $serija ]['label'] ?? '-' ) );
	$check( '7 interne taksonomije, kategorije, oznake, klase dostave, Brend i atributi nisu dodatne taksonomije', 'ne/ne/ne/ne/ne/ne/ne/ne', $has( $c, array( 'tax:product_type', 'tax:product_visibility', 'tax:product_cat', 'tax:product_tag', 'tax:product_shipping_class', 'tax:product_brand', 'tax:pos_product_visibility', 'tax:pa_cbck85boja' ) ) );
	$acf_ids = array( 'acf:field_cbck85_text', 'acf:field_cbck85_area', 'acf:field_cbck85_num', 'acf:field_cbck85_url', 'acf:field_cbck85_mail', 'acf:field_cbck85_sel', 'acf:field_cbck85_radio', 'acf:field_cbck85_bool', 'acf:field_cbck85_html' );
	$check( "8 ACF: devet podržanih vrsta u skupini ACF{$S}", implode( '/', array_fill( 0, 9, 'da' ) ) . '/ACF', $has( $c, $acf_ids ) . '/' . ( $c['acf:field_cbck85_text']['group'] ?? '-' ) );
	$check( "8 ACF: repeater, flexible, relationship, post object, galerija, slika, datoteka i višestruki select se ne nude{$S}", 'ne/ne/ne/ne/ne/ne/ne/ne', $has( $c, array( 'acf:field_cbck85_rep', 'acf:field_cbck85_flex', 'acf:field_cbck85_rel', 'acf:field_cbck85_obj', 'acf:field_cbck85_gal', 'acf:field_cbck85_img', 'acf:field_cbck85_file', 'acf:field_cbck85_multi' ) ) );
	$check( "8 ACF: grupa samo za objave i neaktivna grupa se ne nude{$S}", 'ne/ne', $has( $c, array( 'acf:field_cbck85_post', 'acf:field_cbck85_off' ) ) );
	$check( "8 ACF: ista oznaka razlikuje se po grupi{$S}", 'Napomena (CBC test Tehnički)|Napomena (CBC test Kategorija)', ( $c['acf:field_cbck85_note_a']['label'] ?? '-' ) . '|' . ( $c['acf:field_cbck85_note_b']['label'] ?? '-' ) );
	$check( '12 meta: registrirani i dopušteni ključ se nude', 'da/da/Prilagođena polja', $has( $c, array( 'meta:k85_reg', 'meta:k85_jamstvo' ) ) . '/' . ( $c['meta:k85_jamstvo']['group'] ?? '-' ) );
	$check( '12 meta: _price, _sku, total_sales, cbc_*, skriveni i neispravan ključ se nikad ne nude', 'ne/ne/ne/ne/ne/ne', $has( $c, array( 'meta:_price', 'meta:_sku', 'meta:total_sales', 'meta:cbc_owner', 'meta:_k85_hidden', 'meta:k85 loš ključ' ) ) );

	echo "== Mapiranje (čarobnjak i tab Mapiranje dijele kod)\n";
	$scan = array_map(
		static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ),
		array( 'code', 'name', 'price', 'qty', 'boja', 'serija', 'model', 'jamstvo' ),
		array( 'A1', 'Stol', '10', '3', 'Crvena, Plava', 'Postojeća', '007', '2 godine' )
	);
	$src   = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
	$html  = Field_Map::html( array( Field_Map::view( $src, array( 'fields' => $scan ), true, 'saved' ) ) );
	$form  = cbc_test_field_map( $html );
	$by    = $form['feed']['by'];
	preg_match( '#<select data-fieldmap-as.*?</select>#s', $html, $m );
	preg_match_all( '#<optgroup label="([^"]+)"#', $m[0], $g );
	$check( 'izbornik: nove skupine samo kad postoje', 'da/da/da/da', implode( '/', array_map( static fn( $x ) => in_array( $x, $g[1], true ) ? 'da' : 'ne', array( 'Atributi', 'Dodatne taksonomije', 'ACF', 'Prilagođena polja' ) ) ) );
	$post   = json_decode( cbc_test_field_map_post( $form, array( 'feed' => array( 'boja' => array( 'as' => $boja, 'split' => ',' ), 'serija' => 'tax:' . $serija, 'model' => 'acf:field_cbck85_text', 'jamstvo' => 'meta:k85_jamstvo' ) ) ), true );
	$fields = Field_Map::apply( array( $src ), array( 'feed' => $scan ), $post )[0]['fields'];
	$check( 'spremljeno po stabilnom id-u', '{"path":"boja","split":","}/"serija"/"model"/"jamstvo"', implode( '/', array_map( static fn( $x ) => wp_json_encode( $fields[ $x ] ?? null ), array( $boja, 'tax:' . $serija, 'acf:field_cbck85_text', 'meta:k85_jamstvo' ) ) ) );
	$again = cbc_test_field_map( Field_Map::html( array( Field_Map::view( array_merge( $src, array( 'fields' => $fields ) ), array( 'fields' => $scan ), true, 'saved' ) ) ) );
	$ka    = $again['feed']['keys'];
	$check( 'ponovno učitano: izbori; separator vrijednosti uz atribut (zupčanik)', "{$boja}/,/da/tax:{$serija}/acf:field_cbck85_text/meta:k85_jamstvo", $ka[ $by['boja'] ]['as'] . '/' . ( $ka[ $by['boja'] ]['opts']['split'] ?? '-' ) . '/' . ( $ka[ $by['boja'] ]['gear'] ? 'da' : 'ne' ) . '/' . $ka[ $by['serija'] ]['as'] . '/' . $ka[ $by['model'] ]['as'] . '/' . $ka[ $by['jamstvo'] ]['as'] );
	$check( 'spremanje bez izmjena daje isti JSON', 'isto', wp_json_encode( $fields ) === wp_json_encode( Field_Map::apply( array( array_merge( $src, array( 'fields' => $fields ) ) ), array( 'feed' => $scan ), json_decode( cbc_test_field_map_post( $again ), true ) )[0]['fields'] ) ? 'isto' : 'različito' );

	echo "== Upis (2, 3, 6, 9, 10, 11, 12)\n";
	$id   = 'test-k85-dyn';
	$keys = array( 'text' => 'model', 'area' => 'area', 'num' => 'snaga', 'url' => 'web', 'mail' => 'mail', 'sel' => 'vel', 'radio' => 'eko', 'bool' => 'ima', 'html' => 'html', 'note_a' => 'napa', 'note_b' => 'napb' );
	$map  = array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', $boja => array( 'path' => 'boja', 'split' => ',' ), 'tax:' . $serija => 'serija', 'meta:k85_jamstvo' => 'jamstvo', 'meta:k85_reg' => 'reg' );
	foreach ( $keys as $k => $path ) {
		$map[ 'acf:field_cbck85_' . $k ] = $path;
	}
	$save( $id, $map );
	$item  = static fn( string $sku, string $inner, string $price = '100', string $name = '' ) => "<p><code>{$sku}</code><name>CBC test K85 {$sku}{$name}</name><price>{$price}</price><qty>3</qty>{$inner}</p>";
	$p1    = '<boja>CBC test K85 Crvena, cbc test k85 crvena ,CBC test K85 Plava</boja><serija>CBC test K85 Postojeća</serija><model>007</model><area>Red 1</area><snaga>0</snaga><web>https://example.com/a</web><mail>a@example.com</mail><vel>Velika</vel><eko>da</eko><ima>da</ima><html><![CDATA[<p><b>Jako</b></p><script>x()</script>]]></html><napa>A</napa><napb>B</napb><jamstvo>2 godine</jamstvo><reg>12</reg>';
	$p2    = '<boja></boja><serija>CBC test K85 Dvojna</serija><model>M2</model><snaga>abc</snaga><mail>nije-adresa</mail><vel>Golema</vel><ima>možda</ima><napa>A2</napa><napb>B2</napb>';
	$p3    = '<boja>CBC test K85 Plava</boja><serija>CBC test K85 Nova</serija><model></model><snaga></snaga>';
	$feed  = static fn( string $one = '', string $price = '100', string $name = '' ) => $item( 'CBC-TEST-K85-1', '' === $one ? $p1 : $one, $price, $name ) . $item( 'CBC-TEST-K85-2', $p2 ) . $item( 'CBC-TEST-K85-3', $p3 );
	$fetch( $id, $feed() );
	$r  = $apply( $id );
	$i1 = $pid( $id, 'CBC-TEST-K85-1' );
	$i2 = $pid( $id, 'CBC-TEST-K85-2' );
	$i3 = $pid( $id, 'CBC-TEST-K85-3' );
	$a1 = wc_get_product( $i1 )->get_attributes()['pa_cbck85boja'] ?? null;
	$check( '2 globalni atribut: termini, taksonomijski atribut, vidljiv', '3/CBC test K85 Crvena,CBC test K85 Plava/da/da', $r['created'] . '/' . $names( $i1, 'pa_cbck85boja' ) . '/' . ( $a1 && $a1->is_taxonomy() ? 'da' : 'ne' ) . '/' . ( $a1 && $a1->get_visible() ? 'da' : 'ne' ) );
	$check( '3 postojeći termin ponovno korišten, novi jednom, bez duplikata (velika/mala slova)', '2/CBC test K85 Plava', $count( 'pa_cbck85boja' ) . '/' . $names( $i3, 'pa_cbck85boja' ) );
	$check( '2 prazna vrijednost: bez atributa', '0', count( wc_get_product( $i2 )->get_attributes() ) );
	$check( '6 taksonomija: postojeći termin; dvoznačan naziv se ne pogađa; nov naziv na vrhu', 'CBC test K85 Postojeća//CBC test K85 Nova/0', $names( $i1, $serija ) . '/' . $names( $i2, $serija ) . '/' . $names( $i3, $serija ) . '/' . ( get_term_by( 'name', 'CBC test K85 Nova', $serija )->parent ?? '-' ) );
	$check( '6 nijedan novi termin osim novog naziva; druge taksonomije netaknute', '6/', $count( $serija ) . '/' . $names( $i1, 'product_tag' ) );
	$check( "9 ACF upis: tekst, područje, broj, URL, e-adresa, select, radio, da/ne{$S}", "'007'/'Red 1'/'0'/'https://example.com/a'/'a@example.com'/'l'/'da'/'1'", implode( '/', array_map( static fn( $k ) => $acf( $i1, $k ), array( 'text', 'area', 'num', 'url', 'mail', 'sel', 'radio', 'bool' ) ) ) );
	$check( "9 ACF WYSIWYG: siguran HTML{$S}", 'da/ne', ( str_contains( $acf( $i1, 'html' ), '<b>Jako</b>' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $acf( $i1, 'html' ), 'script' ) ? 'da' : 'ne' ) );
	$check( "9 ACF lokacija: grupa kategorije se ne upisuje proizvodu izvan nje{$S}", "'A'/nema", $acf( $i1, 'note_a' ) . '/' . $acf( $i1, 'note_b' ) );
	$check( '10 vodeće nule ostaju u tekstu; 0 je broj (ne prazno); prazno ostaje prazno', '"007"/0/\'0\'/""', $val( $row( $id, 'CBC-TEST-K85-1' ), 'acf:field_cbck85_text' ) . '/' . $val( $row( $id, 'CBC-TEST-K85-1' ), 'acf:field_cbck85_num' ) . '/' . $acf( $i1, 'num' ) . '/' . $val( $row( $id, 'CBC-TEST-K85-3' ), 'acf:field_cbck85_num' ) );
	$check( '11 neispravni broj, e-adresa, izbor i da/ne nisu u stagingu', 'nema/nema/nema/nema/"M2"', implode( '/', array_map( static fn( $k ) => $val( $row( $id, 'CBC-TEST-K85-2' ), 'acf:field_cbck85_' . $k ), array( 'num', 'mail', 'sel', 'bool', 'text' ) ) ) );
	$skipped = $log( $id, 'skipped_value' );
	$check( '11 razlozi u logu', 'da/da/da/da', implode( '/', array_map( static fn( $t ) => str_contains( $skipped, $t ) ? 'da' : 'ne', array( 'abc', 'nije valjana e-adresa', 'nije jedna od vrijednosti polja', 'nije da ili ne' ) ) ) );
	$check( "11 neispravne vrijednosti se ne upisuju{$S}", "nema/nema/nema/'M2'", implode( '/', array_map( static fn( $k ) => $acf( $i2, $k ), array( 'num', 'mail', 'sel', 'text' ) ) ) );
	$check( '12 meta: dopušteni i registrirani ključ upisani', '2 godine/12', get_post_meta( $i1, 'k85_jamstvo', true ) . '/' . get_post_meta( $i1, 'k85_reg', true ) );

	echo "== Zaštićena meta (12)\n";
	$bad = 'test-k85-meta';
	$save( $bad, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'meta:_price' => 'x', 'meta:total_sales' => 'x', 'meta:cbc_owner' => 'x', 'meta:_sku' => 'x' ) );
	$fetch( $bad, $item( 'CBC-TEST-K85-M1', '<x>999</x>' ) );
	$apply( $bad );
	$m1 = wc_get_product( $pid( $bad, 'CBC-TEST-K85-M1' ) );
	$check( 'ručno upisan zabranjen ključ se ne upisuje (cijena, šifra, prodano, vlasnik)', 'ne/CBC-TEST-K85-M1/0/', ( '999' === (string) $m1->get_price() ? 'da' : 'ne' ) . '/' . $m1->get_sku() . '/' . (int) $m1->get_total_sales() . '/' . get_post_meta( $m1->get_id(), 'cbc_owner', true ) );
	$check( 'nedostupna odredišta zapisana u logu', 'da', str_contains( $log( $bad, 'target_missing' ), 'meta:_price' ) ? 'da' : 'ne' );

	echo "== Ponovljen uvoz i brzi put (15, 16)\n";
	$h1    = $hash( $id, 'CBC-TEST-K85-1' );
	$calls0 = $calls();
	$fetch( $id, $feed() );
	$r = $apply( $id );
	$check( '15 isti feed: nijedan upis, ACF se ne zove', '0/0/0/0', $r['created'] . '/' . $r['offer'] . '/' . $r['content'] . '/' . ( $calls() - $calls0 ) );
	$fetch( $id, $feed( '', '150' ) );
	$r = $apply( $id );
	$check( '16 samo cijena: brzi put (ponuda), bez sadržaja i bez ACF upisa', '1/0/0/CBC test K85 Crvena,CBC test K85 Plava', $r['offer'] . '/' . $r['content'] . '/' . ( $calls() - $calls0 ) . '/' . $names( $i1, 'pa_cbck85boja' ) );
	wp_insert_term( 'CBC test K85 Neki', 'pa_cbck85mat' );
	register_taxonomy( 'cbc_k85_druga', 'product', array( 'show_ui' => true ) );
	Targets::reset();
	$fetch( $id, $feed( '', '150' ) );
	$check( 'novo nemapirano odredište ne mijenja hash', $h1, $hash( $id, 'CBC-TEST-K85-1' ) );
	unregister_taxonomy( 'cbc_k85_druga' );

	echo "== Lokalni i nemapirani atributi (4)\n";
	$p     = wc_get_product( $i1 );
	$atts  = $p->get_attributes();
	$local = new \WC_Product_Attribute();
	$local->set_name( 'Ručno' );
	$local->set_options( array( 'Vrijednost' ) );
	$local->set_position( 5 );
	$other = new \WC_Product_Attribute();
	$other->set_id( $attrs['cbck85mat'] );
	$other->set_name( 'pa_cbck85mat' );
	$other->set_options( array( get_term_by( 'name', 'CBC test K85 Neki', 'pa_cbck85mat' )->term_id ) );
	$atts['pa_cbck85boja']->set_variation( true );
	$atts['rucno']        = $local;
	$atts['pa_cbck85mat'] = $other;
	$p->set_attributes( $atts );
	$p->save();
	$fetch( $id, $feed( str_replace( 'CBC test K85 Crvena, cbc test k85 crvena ,CBC test K85 Plava', 'CBC test K85 Zelena', $p1 ), '150' ) );
	$r    = $apply( $id );
	$atts = wc_get_product( $i1 )->get_attributes();
	$check( '4 mapirani atribut zamijenjen; lokalni i nemapirani globalni ostaju; varijacijski ostaje varijacijski', '1/CBC test K85 Zelena/Ručno/CBC test K85 Neki/da', $r['content'] . '/' . $names( $i1, 'pa_cbck85boja' ) . '/' . ( isset( $atts['rucno'] ) ? $atts['rucno']->get_name() : '-' ) . '/' . $names( $i1, 'pa_cbck85mat' ) . '/' . ( isset( $atts['pa_cbck85boja'] ) && $atts['pa_cbck85boja']->get_variation() ? 'da' : 'ne' ) );

	echo "== Nestanak i povratak odredišta (13)\n";
	wp_set_object_terms( $i2, array( (int) $kat['term_id'] ), 'product_cat', true );
	Staging::rewrite( $id );
	$apply( $id );
	$check( "ACF grupa kategorije upisuje se samo proizvodu u toj kategoriji{$S}", "'B2'/nema", $acf( $i2, 'note_b' ) . '/' . $acf( $i1, 'note_b' ) );
	$acf_off( 'group_cbck85a', true );
	unregister_taxonomy( $serija );
	unregister_taxonomy( 'pa_cbck85boja' );
	Targets::reset();
	$gone = str_replace( array( '<model>007</model>', '<serija>CBC test K85 Postojeća</serija>', 'CBC test K85 Crvena, cbc test k85 crvena ,CBC test K85 Plava', '<napa>A</napa>' ), array( '<model>008</model>', '<serija>CBC test K85 Nova</serija>', 'CBC test K85 Plava', '<napa>X</napa>' ), $p1 );
	$p2b  = str_replace( '<napa>A2</napa>', '<napa>X2</napa>', $p2 );
	$fetch( $id, $item( 'CBC-TEST-K85-1', $gone, '150', ' v2' ) . $item( 'CBC-TEST-K85-2', $p2b ) . $item( 'CBC-TEST-K85-3', $p3 ) );
	$r = $apply( $id );
	$check( "nedostupno: ostalo se sinkronizira (naziv), nedostupna polja se ne upisuju{$S}", "1/CBC test K85 CBC-TEST-K85-1 v2/'007'", $r['content'] . '/' . wc_get_product( $i1 )->get_name() . '/' . $acf( $i1, 'text' ) );
	$check( "nikad u istoimeno drugo polje: Napomena kategorije zadržava svoju vrijednost{$S}", "'B2'", $acf( $i2, 'note_b' ) );
	$check( 'mapiranje ostaje u profilu', 'da/da/da', implode( '/', array_map( static fn( $x ) => isset( Profiles::get( $id )->sources[0]['fields'][ $x ] ) ? 'da' : 'ne', array( 'acf:field_cbck85_text', 'tax:' . $serija, $boja ) ) ) );
	$missing = $log( $id, 'target_missing' );
	$check( 'upozorenje u logu jednom, s poljima', '1/da/da', substr_count( $missing, 'Mapirana polja' ) . '/' . ( str_contains( $missing, 'acf:field_cbck85_text' ) ? 'da' : 'ne' ) . '/' . ( str_contains( $missing, 'tax:' . $serija ) ? 'da' : 'ne' ) );
	$view = cbc_test_field_map( Field_Map::html( array( Field_Map::view( Profiles::get( $id )->sources[0], array( 'fields' => $scan ), true, 'saved' ) ) ) )['feed']['keys'];
	$vm   = array_values( array_filter( $view, static fn( $k ) => 'model' === $k['label'] ) )[0] ?? array();
	$check( 'tab Mapiranje: polje ostaje odabrano s napomenom da nije dostupno', 'keep:acf:field_cbck85_text/da', ( $vm['as'] ?? '-' ) . '/' . ( str_contains( $vm['text'] ?? '', 'nije dostupno' ) ? 'da' : 'ne' ) );
	$r = $apply( $id );
	$check( 'drugi prolaz bez promjene: bez upisa i bez novog upozorenja', '0/1', $r['content'] . '/' . substr_count( $log( $id, 'target_missing' ), 'Mapirana polja' ) );
	$acf_off( 'group_cbck85a', false );
	$tax();
	register_taxonomy( 'pa_cbck85boja', 'product', array( 'hierarchical' => false ) );
	Targets::reset();
	$fetch( $id, $item( 'CBC-TEST-K85-1', $gone, '150', ' v2' ) . $item( 'CBC-TEST-K85-2', $p2b ) . $item( 'CBC-TEST-K85-3', $p3 ) );
	$r = $apply( $id );
	$check( "povratak: isti feed ponovno upisuje vrijednosti koje su čekale (sva tri proizvoda){$S}", "3/'008'/CBC test K85 Nova/CBC test K85 Plava/'X2'/'B2'", $r['content'] . '/' . $acf( $i1, 'text' ) . '/' . $names( $i1, $serija ) . '/' . $names( $i1, 'pa_cbck85boja' ) . '/' . $acf( $i2, 'note_a' ) . '/' . $acf( $i2, 'note_b' ) );

	// Licence: an unlicensed target is staged but not written; when it is included again the
	// supplier's content is written again without a new fetch (the state remembers what was written).
	$state            = Profiles::state( $id );
	$state['targets'] = array( 'write' => array( 'sku' ), 'skip' => array() );
	Profiles::save_state( $id, $state );
	$calls0 = $calls();
	$r      = $apply( $id );
	$check( 'odredište ponovno uključeno (npr. licenca): sadržaj se upisuje bez novog dohvaćanja, zatim više ne', '3/da/0', $r['content'] . '/' . ( $calls() > $calls0 ? 'da' : 'ne' ) . '/' . $apply( $id )['content'] );

	echo "== YITH Brands: stvarna taksonomija yith_product_brand, kroz generičke taksonomije\n";
	$yith = 'yith_product_brand';
	$tnames = static fn( string $taxonomy ) => implode( ',', get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'name__like' => 'CBC test K85', 'fields' => 'names', 'orderby' => 'name' ) ) );
	if ( ! taxonomy_exists( $yith ) ) {
		echo "      preskočeno: YITH Brands nije aktivan (taksonomija yith_product_brand ne postoji)\n";
	} else {
		$c = Field_Map::choices();
		$check( 'YITH: otkrivena kao dodatna taksonomija, po nazivu taksonomije', 'da/Dodatne taksonomije/tax', $has( $c, array( 'tax:' . $yith ) ) . '/' . ( $c[ 'tax:' . $yith ]['group'] ?? '-' ) . '/' . ( $c[ 'tax:' . $yith ]['kind'] ?? '-' ) );
		$yscan = array_map( static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ), array( 'code', 'name', 'price', 'qty', 'marka' ), array( 'A1', 'Stol', '10', '3', 'Acme' ) );
		$ysrc  = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
		$yhtml = Field_Map::html( array( Field_Map::view( $ysrc, array( 'fields' => $yscan ), true, 'saved' ) ) );
		$check( 'YITH: u izborniku (custom dropdown iz optgroup) pod Dodatne taksonomije', 'da', preg_match( '#<optgroup label="Dodatne taksonomije">(?:(?!</optgroup>).)*value="tax:' . $yith . '"#s', $yhtml ) ? 'da' : 'ne' );
		$yform   = cbc_test_field_map( $yhtml );
		$yfields = Field_Map::apply( array( $ysrc ), array( 'feed' => $yscan ), json_decode( cbc_test_field_map_post( $yform, array( 'feed' => array( 'marka' => 'tax:' . $yith ) ) ), true ) )[0]['fields'];
		$yagain  = cbc_test_field_map( Field_Map::html( array( Field_Map::view( array_merge( $ysrc, array( 'fields' => $yfields ) ), array( 'fields' => $yscan ), true, 'saved' ) ) ) );
		$check( 'YITH: mapiranje spremljeno i ponovno učitano', '"marka"/tax:' . $yith, wp_json_encode( $yfields[ 'tax:' . $yith ] ?? null ) . '/' . $yagain['feed']['keys'][ $yagain['feed']['by']['marka'] ]['as'] );

		$ya  = wp_insert_term( 'CBC test K85 YBrand A', $yith );
		$yid = 'test-k85-yith';
		$save( $yid, $yfields );
		$yi = static fn( string $sku, string $brand ) => "<p><code>{$sku}</code><name>CBC test K85 {$sku}</name><price>100</price><qty>3</qty><marka>{$brand}</marka></p>";
		$fetch( $yid, $yi( 'CBC-TEST-K85-Y1', 'CBC test K85 YBrand A' ) . $yi( 'CBC-TEST-K85-Y2', 'CBC test K85 YBrand B' ) . $yi( 'CBC-TEST-K85-Y3', 'cbc test k85 ybrand b' ) );
		$r  = $apply( $yid );
		$y1 = $pid( $yid, 'CBC-TEST-K85-Y1' );
		$y2 = $pid( $yid, 'CBC-TEST-K85-Y2' );
		$y3 = $pid( $yid, 'CBC-TEST-K85-Y3' );
		$check( 'YITH: stvarni upis brenda na proizvod', '3/CBC test K85 YBrand A/CBC test K85 YBrand B/CBC test K85 YBrand B', $r['created'] . '/' . $names( $y1, $yith ) . '/' . $names( $y2, $yith ) . '/' . $names( $y3, $yith ) );
		$check( 'YITH: postojeći termin ponovno korišten, novi kreiran jednom (velika/mala slova)', 'da/CBC test K85 YBrand A,CBC test K85 YBrand B', ( is_array( $ya ) && in_array( $ya['term_id'], wp_get_object_terms( $y1, $yith, array( 'fields' => 'ids' ) ), true ) ? 'da' : 'ne' ) . '/' . $tnames( $yith ) );
		// Taxonomies the mapping does not name, set by hand, stay.
		wp_set_object_terms( $y1, array( 'CBC test K85 Ručna' ), 'product_tag' );
		wp_set_object_terms( $y1, array( (int) get_term_by( 'name', 'CBC test K85 Postojeća', $serija )->term_id ), $serija );
		if ( taxonomy_exists( 'product_brand' ) ) {
			wp_set_object_terms( $y1, array( 'CBC test K85 WooBrand' ), 'product_brand' );
		}
		$fetch( $yid, $yi( 'CBC-TEST-K85-Y1', 'CBC test K85 YBrand B' ) . $yi( 'CBC-TEST-K85-Y2', 'CBC test K85 YBrand B' ) . $yi( 'CBC-TEST-K85-Y3', 'cbc test k85 ybrand b' ) );
		$r = $apply( $yid );
		$check( 'YITH: promjena brenda u feedu zamjenjuje brend proizvoda', '1/CBC test K85 YBrand B/CBC test K85 YBrand A,CBC test K85 YBrand B', $r['content'] . '/' . $names( $y1, $yith ) . '/' . $tnames( $yith ) );
		$check( 'YITH: nemapirane taksonomije (oznaka, serija, WooCommerce brend) ostaju', 'CBC test K85 Ručna/CBC test K85 Postojeća/' . ( taxonomy_exists( 'product_brand' ) ? 'CBC test K85 WooBrand' : '' ), $names( $y1, 'product_tag' ) . '/' . $names( $y1, $serija ) . '/' . ( taxonomy_exists( 'product_brand' ) ? $names( $y1, 'product_brand' ) : '' ) );
	}

	echo "== Brend jednom: marža po brendu, WooCommerce brendovi i odabrane taksonomije\n";
	$wc    = taxonomy_exists( 'product_brand' );
	$bt    = array_values( array_filter( array( $yith, $serija ), 'taxonomy_exists' ) );
	$bscan = array_map( static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'text' ), array( 'code', 'name', 'price', 'qty', 'marka', 'ser2' ), array( 'A1', 'Stol', '10', '3', 'Acme', 'S1' ) );
	$bsrc  = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty' ) );
	$bmap  = static fn( array $fields ) => Field_Map::html( array( Field_Map::view( array_merge( $bsrc, array( 'fields' => $fields ) ), array( 'fields' => $bscan ), true, 'saved' ) ) );
	$brow  = static function ( string $html, string $path ): string {
		$from = strpos( $html, 'data-fieldmap-path="' . $path . '"' );
		$to   = strpos( $html, 'data-fieldmap-key=', $from + 10 );

		return substr( $html, $from, false === $to ? null : $to - $from );
	};
	$boxes = static fn( string $html ) => preg_match_all( '#<input type="checkbox" value="([^"]+)" data-fieldmap-taxonomy( checked)?#', $html, $m ) ? implode( ',', array_map( static fn( $v, $c ) => $v . ( $c ? '+' : '-' ), $m[1], $m[2] ) ) : '';
	$bsave = static fn( array $form, array $change, array $fields = array() ) => Field_Map::apply( array( array_merge( $bsrc, $fields ? array( 'fields' => $fields ) : array() ) ), array( 'feed' => $bscan ), json_decode( cbc_test_field_map_post( $form, array( 'feed' => $change ) ), true ) )[0]['fields'];

	$bform = cbc_test_field_map( $bmap( $bsrc['fields'] ) );
	$bf    = $bsave( $bform, array( 'marka' => 'brand' ) );
	$html  = $bmap( $bf );
	$bk    = cbc_test_field_map( $html )['feed']['keys'][ $bform['feed']['by']['marka'] ];
	$check( 'zadano: WooCommerce brendovi kao uključen prekidač, ostale taksonomije isključene', ( $wc ? 'product_brand+,' : '' ) . implode( ',', array_map( static fn( $t ) => $t . '-', $bt ) ) . '/' . ( $wc ? 'product_brand' : '' ), $boxes( $brow( $html, 'marka' ) ) . '/' . ( $bk['opts']['taxonomies'] ?? '-' ) );
	$check( 'zadano se ne sprema: profil bez postavke ostaje isti JSON', '"marka"/"marka"', wp_json_encode( $bf['brand'] ?? null ) . '/' . wp_json_encode( $bsave( cbc_test_field_map( $html ), array(), $bf )['brand'] ?? null ) );
	$none = $bsave( cbc_test_field_map( $html ), array( 'marka' => array( 'as' => 'brand', 'taxonomies' => $wc ? ',' : '' ) ), $bf );
	$check( 'sve isključeno: spremljeno kao prazan popis, ponovno učitano bez uključenih prekidača', ( $wc ? '{"path":"marka","taxonomies":[]}' : '"marka"' ) . '/' . ( $wc ? 'product_brand-,' : '' ) . implode( ',', array_map( static fn( $t ) => $t . '-', $bt ) ), wp_json_encode( $none['brand'] ?? null ) . '/' . $boxes( $brow( $bmap( $none ), 'marka' ) ) );
	$bpost = json_decode( cbc_test_field_map_post( $bform, array( 'feed' => array( 'marka' => array( 'as' => 'brand', 'taxonomies' => implode( ',', $bt ) . ',' . implode( ',', $bt ) . ',Loše ime!' ) ) ) ), true );
	$bf    = Field_Map::apply( array( $bsrc ), array( 'feed' => $bscan ), $bpost )[0]['fields'];
	$check( 'postavka Brenda: taksonomije spremljene po nazivu, svaka jednom, neispravno ime očišćeno', wp_json_encode( array( 'path' => 'marka', 'taxonomies' => array_merge( $bt, array( 'loeime' ) ) ) ), wp_json_encode( $bf['brand'] ?? null ) );
	$bf['brand']['taxonomies'] = array_merge( $wc ? array( 'product_brand' ) : array(), $bt );
	$bview  = $bmap( $bf );
	$bagain = cbc_test_field_map( $bview );
	$bk     = $bagain['feed']['keys'][ $bagain['feed']['by']['marka'] ];
	$check( 'ponovno učitano: Brend, prekidači uključeni za spremljene taksonomije', 'brand/' . implode( ',', $bf['brand']['taxonomies'] ) . '/' . implode( ',', array_map( static fn( $t ) => $t . '+', $bf['brand']['taxonomies'] ) ), $bk['as'] . '/' . ( $bk['opts']['taxonomies'] ?? '-' ) . '/' . $boxes( $brow( $bview, 'marka' ) ) );
	$check( 'spremanje bez izmjena daje isti JSON', 'isto', wp_json_encode( $bf ) === wp_json_encode( Field_Map::apply( array( array_merge( $bsrc, array( 'fields' => $bf ) ) ), array( 'feed' => $bscan ), json_decode( cbc_test_field_map_post( $bagain ), true ) )[0]['fields'] ) ? 'isto' : 'različito' );
	$gone_view = $bmap( array_merge( $bf, array( 'brand' => array( 'path' => 'marka', 'taxonomies' => array( 'cbc_k85_nema' ) ) ) ) );
	$check( 'spremljena taksonomija koje više nema ostaje uključena, s napomenom', 'da', str_contains( $gone_view, 'value="cbc_k85_nema" data-fieldmap-taxonomy checked' ) && str_contains( $gone_view, 'cbc_k85_nema (trenutačno nije dostupno)' ) ? 'da' : 'ne' );

	echo "== Konflikt: taksonomija u postavci Brenda i zasebno mapirana\n";
	$clash_text = 'Taksonomija „CBC test serija” uključena je u postavkama Brenda i mapirana zasebno.';
	$thrown     = '-';
	try {
		$bsave( $bform, array( 'marka' => array( 'as' => 'brand', 'taxonomies' => $serija ), 'ser2' => 'tax:' . $serija ) );
	} catch ( \InvalidArgumentException $e ) {
		$thrown = $e->getMessage();
	}
	$check( 'serverska validacija: spremanje odbijeno s jasnom porukom', 'da', str_contains( $thrown, $clash_text ) ? 'da' : 'ne' );
	$check( 'kroz sve izvore: Brend u jednom izvoru, zasebno mapiranje u drugom', 'da/', ( str_contains( Field_Map::brand_clash( array( array( 'brand' => array( 'path' => 'm', 'taxonomies' => array( $serija ) ) ), array( 'sku' => 'c', 'tax:' . $serija => 's' ) ) ), $clash_text ) ? 'da' : 'ne' ) . '/' . Field_Map::brand_clash( array( array( 'brand' => array( 'path' => 'm', 'taxonomies' => array( $serija ) ) ), array( 'sku' => 'c' ) ) ) );
	$cview = Field_Map::html(
		array(
			Field_Map::view( array_merge( $bsrc, array( 'fields' => array_merge( $bsrc['fields'], array( 'brand' => array( 'path' => 'marka', 'taxonomies' => array( $serija ) ) ) ) ) ), array( 'fields' => $bscan ), true, 'saved' ),
			Field_Map::view( array( 'id' => 'extra', 'role' => 'price', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'tax:' . $serija => 'ser2' ) ), array( 'fields' => $bscan ), false, 'saved' ),
		)
	);
	$cform = cbc_test_field_map( $cview );
	$check( 'spremljeni konflikt: poruka iznad tablica, oba mapiranja ostaju odabrana (ništa se ne briše)', 'da/brand/tax:' . $serija, ( str_contains( $cview, 'data-fieldmap-brand-clash' ) && str_contains( $cview, $clash_text ) ? 'da' : 'ne' ) . '/' . $cform['feed']['keys'][ $cform['feed']['by']['marka'] ]['as'] . '/' . $cform['extra']['keys'][ $cform['extra']['by']['ser2'] ]['as'] );
	$cid = 'test-k85-clash';
	$save( $cid, array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'brand' => array( 'path' => 'marka', 'taxonomies' => array( $serija ) ), 'tax:' . $serija => 'ser2' ) );
	$fetch( $cid, "<p><code>CBC-TEST-K85-C1</code><name>CBC test K85 C1</name><price>100</price><qty>3</qty><marka>CBC test K85 Marka K</marka><ser2>CBC test K85 Serija K</ser2></p>" );
	$apply( $cid );
	$check( 'dok se ne ispravi: taksonomiju upisuje samo zasebno mapiranje, nikad oba redom', 'CBC test K85 Serija K/ne', $names( $pid( $cid, 'CBC-TEST-K85-C1' ), $serija ) . '/' . ( get_term_by( 'name', 'CBC test K85 Marka K', $serija ) ? 'da' : 'ne' ) );

	echo "== Upis brenda prema postavci\n";
	// The brand margin needs the brand level of the licence: the test's own rules say so.
	$bid     = 'test-k85-brand';
	$bfields = array( 'sku' => 'code', 'name' => 'name', 'cost' => 'price', 'stock' => 'qty', 'brand' => 'marka' );
	$bprof   = $save( $bid, $bfields );
	$rules   = Rules::for( $bprof, true, false );
	$rules->set_default( 0.2 );
	$rules->set_brand( 'CBC test K85 Marka A', 0.5 );
	$rules->save();
	$bapply = static fn() => ( new Applier() )->run( Profiles::get( $bid ), 0, false, Rules::for( Profiles::get( $bid ), true, false ) );
	$bset   = static fn( ?array $taxes ) => Profiles::save( array( 'id' => $bid, 'sources' => array( array_merge( Profiles::get( $bid )->sources[0], array( 'fields' => array_merge( $bfields, null === $taxes ? array() : array( 'brand' => array( 'path' => 'marka', 'taxonomies' => $taxes ) ) ) ) ) ) ) );
	$bi     = static fn( string $sku, string $brand ) => "<p><code>{$sku}</code><name>CBC test K85 {$sku}</name><price>100</price><qty>3</qty><marka>{$brand}</marka></p>";
	$wcb    = static fn( int $id ) => $wc ? $names( $id, 'product_brand' ) : '';
	$others = static fn( int $id ) => implode( '/', array_map( static fn( $t ) => $names( $id, $t ), $bt ) );
	$fetch( $bid, $bi( 'CBC-TEST-K85-B1', 'CBC test K85 Marka A' ) . $bi( 'CBC-TEST-K85-B2', 'CBC test K85 Marka B' ) );
	$bapply();
	$b1 = $pid( $bid, 'CBC-TEST-K85-B1' );
	$b2 = $pid( $bid, 'CBC-TEST-K85-B2' );
	$check( 'postojeći profil bez postavke: kao dosad, samo WooCommerce brendovi', ( $wc ? 'CBC test K85 Marka A' : '' ) . '|' . implode( '/', array_fill( 0, count( $bt ), '' ) ), $wcb( $b1 ) . '|' . $others( $b1 ) );
	$bset( array_merge( $bt, array( 'cbc_k85_nema' ) ) );
	$r = $bapply();
	$check( 'WooCommerce brendovi isključeni, dodatne uključene naknadno: upis bez novog dohvaćanja, postojeći WooCommerce brend ostaje', '2|' . ( $wc ? 'CBC test K85 Marka A' : '' ) . '|' . implode( '/', array_fill( 0, count( $bt ), 'CBC test K85 Marka A' ) ), $r['content'] . '|' . $wcb( $b1 ) . '|' . $others( $b1 ) );
	$check( 'isti naziv brenda u više taksonomija: po jedan termin, bez duplikata', implode( '/', array_fill( 0, count( $bt ), 'CBC test K85 Marka A,CBC test K85 Marka B' ) ), implode( '/', array_map( static fn( $t ) => implode( ',', get_terms( array( 'taxonomy' => $t, 'hide_empty' => false, 'name__like' => 'CBC test K85 Marka', 'fields' => 'names', 'orderby' => 'name' ) ) ), $bt ) ) );
	$p1 = wc_get_product( $b1 );
	$p2 = wc_get_product( $b2 );
	$check( 'marža po brendu iz istog mapiranja (normalizirani brend): Marka A 50 %, ostali 20 %', 'brand/da', $rules->margin( 'CBC-TEST-K85-B1', (string) ( $row( $bid, 'CBC-TEST-K85-B1' )['brand'] ?? '' ), array() )['level'] . '/' . ( $p1 && $p2 && (float) $p1->get_regular_price() > (float) $p2->get_regular_price() ? 'da' : 'ne' ) );
	$check( 'nedostupna taksonomija iz postavke se preskače i javlja u logu', 'da', str_contains( $log( $bid, 'target_missing' ), 'tax:cbc_k85_nema' ) ? 'da' : 'ne' );
	$fetch( $bid, $bi( 'CBC-TEST-K85-B1', 'CBC test K85 Marka B' ) . $bi( 'CBC-TEST-K85-B2', 'CBC test K85 Marka B' ) );
	$r = $bapply();
	$check( 'promjena brenda: odabrane taksonomije se ažuriraju, isključeni WooCommerce brendovi ne', '1|' . ( $wc ? 'CBC test K85 Marka A' : '' ) . '|' . implode( '/', array_fill( 0, count( $bt ), 'CBC test K85 Marka B' ) ), $r['content'] . '|' . $wcb( $b1 ) . '|' . $others( $b1 ) );
	$bset( array( 'product_brand' ) );
	$r = $bapply();
	$check( 'WooCommerce brendovi ponovno uključeni: upisuju se bez novog dohvaćanja', '2|' . ( $wc ? 'CBC test K85 Marka B' : '' ), $r['content'] . '|' . $wcb( $b1 ) );
	$bset( array() );
	$bapply();
	$fetch( $bid, $bi( 'CBC-TEST-K85-B1', 'CBC test K85 Marka C' ) . $bi( 'CBC-TEST-K85-B2', 'CBC test K85 Marka B' ) );
	$r = $bapply();
	$check( 'sve isključeno: Brend samo za plugin (normalizirani brend), nijedna taksonomija se ne upisuje ni briše', '1|"CBC test K85 Marka C"|' . ( $wc ? 'CBC test K85 Marka B' : '' ) . '|' . implode( '/', array_fill( 0, count( $bt ), 'CBC test K85 Marka B' ) ) . '|0', $r['content'] . '|' . $val( $row( $bid, 'CBC-TEST-K85-B1' ), 'brand' ) . '|' . $wcb( $b1 ) . '|' . $others( $b1 ) . '|' . count( array_filter( array_merge( array( 'product_brand' ), $bt ), static fn( $t ) => taxonomy_exists( $t ) && get_term_by( 'name', 'CBC test K85 Marka C', $t ) ) ) );
	$fetch( $bid, $bi( 'CBC-TEST-K85-B1', 'CBC test K85 Marka C' ) . $bi( 'CBC-TEST-K85-B2', 'CBC test K85 Marka B' ) );
	$check( 'isti feed: nijedan upis', '0', $bapply()['content'] );

	echo "== Postojeća mapiranja i predlošci (14)\n";
	foreach ( Wizard::templates() as $tid => $tpl ) {
		$views = array_map( static fn( $s ) => Field_Map::view( $s, array(), $s['id'] === Profile::main( $tpl['sources'] ), 'template' ), $tpl['sources'] );
		$out   = Field_Map::apply( $tpl['sources'], array(), json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views ) ) ), true ) );
		$check( "predložak {$tid}: spremanje bez izmjena daje isti JSON", 'isto', wp_json_encode( $out ) === wp_json_encode( $tpl['sources'] ) ? 'isto' : 'različito' );
	}
} finally {
	$removed = $clean( true );
	unregister_taxonomy( $serija );
	Targets::reset();
	printf( "      uklonjeno: dobavljači test-k85-*, %d proizvoda, testni atributi, taksonomija i termini\n", $removed );
	$check( 'proizvodi i veze pravih dobavljača nepromijenjeni', $before, $real() );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k85.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
