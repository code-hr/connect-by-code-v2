#!/usr/bin/env bash
# Ručna provjera koraka 8.8 (obrada vrijednosti i mjerne jedinice), samo ono što server daje; modal
# Postavke mapiranja provjerava korisnik u pregledniku. Ništa se ne sprema, ne dohvaća ni ne mijenja.
#
#  1  Normalizer: uklanjanje razmaka (SKU ostaje tekst s vodećim nulama), tekst prije i poslije,
#     zamjena, decimalni separator po polju, jedinica izvora i jedinica u vrijednosti, pretvorba u
#     jedinice trgovine, puna adresa iz osnovne adrese, neispravna vrijednost ostaje izvan zapisa;
#  2  provjera profila: neispravna obrada se odbija;
#  3  osnovna adresa fotografija: pune adrese, osnovna adresa izvora, ključ zapisa, ključ bez vrijednosti;
#  4  Field_Map: postojeća konfiguracija u modalu (ključ jedinice mass/@uom, osnovna adresa izvora iz
#     feeda kao MICROLINE), spremanje samo dijelova koje polje prima, prazna obrada je uklanja, redak bez
#     obrade čuva spremljenu, neispravno se odbija;
#  5  Probe::value_preview() iz privremene lokalne XML datoteke testa istim Normalizerom kao uvoz: jedinica
#     iz ključa, osnovna adresa iz podataka feeda i iz ključa zapisa, SKU, jasan razlog bez zapisa i bez
#     lokalne kopije.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-4.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d -t cbc-korak884)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

cat > "$WORK/k884.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Array_Node;

global $wpdb;
$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$actual = is_array( $actual ) ? wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : ( is_bool( $actual ) ? ( $actual ? 'true' : 'false' ) : (string) $actual );
	$pass   = (string) $expected === $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$raw      = static fn() => md5( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_profiles'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $raw();
// The shop's units for this check only (filters, never the options themselves).
$units    = array( 'woocommerce_weight_unit' => 'kg', 'woocommerce_dimension_unit' => 'cm' );
foreach ( $units as $option => $unit ) {
	add_filter( 'pre_option_' . $option, static fn() => $unit );
}

$profile = static fn( array $fields, array $extra = array() ) => Profile::from_array( array( 'id' => 'test-k884', 'name' => 'T', 'sources' => array( array_merge( array( 'id' => 'main', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://example.com/f.xml', 'format' => 'xml', 'record' => '/items/item', 'fields' => $fields ), $extra ) ) ), array() );
$read    = static function ( array $fields, array $record, array $extra = array() ) use ( $profile ): array {
	$p = $profile( $fields, $extra );
	$n = new Normalizer( $p->sources[0], $p );

	return array( (array) $n->normalize( new Array_Node( $record ) ), $n );
};

try {
	echo "== 1. Normalizer\n";
	[ $out ] = $read( array( 'sku' => array( 'path' => 'code', 'spaces' => 'remove' ) ), array( 'code' => " 00 123\u{00A0}45 " ) );
	$check( 'SKU bez razmaka, vodeće nule ostaju', '"0012345"', wp_json_encode( $out['sku'] ) );

	[ $out ] = $read( array( 'sku' => 'code', 'name' => array( 'path' => 'n', 'before' => 'HP ', 'after' => ' (novo)', 'replace' => array( 'Toner' => 'Tinta' ) ) ), array( 'code' => 'A', 'n' => 'Toner 305A' ) );
	$check( 'naziv: zamjena, tekst prije i poslije', 'HP Tinta 305A (novo)', $out['name'] );

	[ $out ] = $read( array( 'sku' => 'code', 'name' => array( 'path' => 'n', 'before' => 'HP ' ) ), array( 'code' => 'A', 'n' => '' ) );
	$check( 'prazna vrijednost ne dobiva tekst prije', '', $out['name'] );

	[ $out ] = $read( array( 'sku' => 'code', 'cost' => array( 'path' => 'c', 'decimal' => 'comma' ) ), array( 'code' => 'A', 'c' => '1.234,56' ), array( 'decimal' => 'dot' ) );
	$check( 'cijena: zarez polja ima prednost pred izvorom', 1234.56, $out['cost'] );

	[ $out, $n ] = $read( array( 'sku' => 'code', 'cost' => 'c' ), array( 'code' => 'A', 'c' => '1,234' ) );
	$check( 'cijena: nejasan separator se broji', 1, $n->ambiguous['cost']['count'] ?? 0 );

	[ $out, $n ] = $read( array( 'sku' => 'code', 'cost' => 'c' ), array( 'code' => 'A', 'c' => 'nema' ) );
	$check( 'cijena: neispravna ostaje izvan zapisa', 'ne', array_key_exists( 'cost', $out ) ? 'da' : 'ne' );

	[ $out ] = $read( array( 'sku' => 'code', 'weight' => array( 'path' => 'w', 'source_unit' => 'g' ) ), array( 'code' => 'A', 'w' => '450' ) );
	$check( 'težina: 450 g → kg', 0.45, $out['weight'] );

	[ $out ] = $read( array( 'sku' => 'code', 'weight' => array( 'path' => 'w', 'source_unit' => 'g' ) ), array( 'code' => 'A', 'w' => '9,1 kg' ) );
	$check( 'težina: jedinica u vrijednosti ima prednost', 9.1, $out['weight'] );

	[ $out, $n ] = $read( array( 'sku' => 'code', 'weight' => array( 'path' => 'w', 'source_unit' => 'value' ) ), array( 'code' => 'A', 'w' => '450' ) );
	$check( 'težina: bez jedinice kad se traži ostaje izvan zapisa', 'ne/no_unit', ( array_key_exists( 'weight', $out ) ? 'da' : 'ne' ) . '/' . array_key_first( $n->skipped['weight'] ?? array() ) );

	[ $out ] = $read( array( 'sku' => 'code', 'length' => array( 'path' => 'l', 'source_unit' => 'mm', 'decimal' => 'comma' ) ), array( 'code' => 'A', 'l' => '1.250,5' ) );
	$check( 'duljina: 1.250,5 mm → cm', 125.05, $out['length'] );

	[ $out ] = $read( array( 'sku' => 'code', 'image' => array( 'path' => 'i', 'prefix' => 'https://cdn.example.com/slike/' ) ), array( 'code' => 'A', 'i' => '123 a.jpg' ) );
	$check( 'slika: puna adresa iz osnovne', 'https://cdn.example.com/slike/123%20a.jpg', $out['image'] );

	[ $out ] = $read( array( 'sku' => 'code', 'image' => array( 'path' => 'i', 'prefix' => 'https://cdn.example.com/' ) ), array( 'code' => 'A', 'i' => 'https://drugi.example.com/x.jpg' ) );
	$check( 'slika: puna adresa ostaje', 'https://drugi.example.com/x.jpg', $out['image'] );

	[ $out ] = $read( array( 'sku' => 'code', 'ean' => 'e' ), array( 'code' => 'A', 'e' => '0012345678905' ) );
	$check( 'EAN ostaje tekst s vodećim nulama', '"0012345678905"', wp_json_encode( $out['ean'] ) );

	echo "== 2. Provjera profila\n";
	foreach ( array(
		'decimalni separator' => array( 'path' => 'c', 'decimal' => 'semicolon' ),
		'jedinica'            => array( 'path' => 'c', 'source_unit' => 'stone' ),
		'razmaci'             => array( 'path' => 'c', 'spaces' => 'trim' ),
		'tekst prije'         => array( 'path' => 'c', 'before' => array( 'x' ) ),
	) as $what => $spec ) {
		try {
			$profile( array( 'sku' => 'code', 'cost' => $spec ) );
			$check( "neispravno ({$what}) odbijeno", 'da', 'ne' );
		} catch ( \Throwable $e ) {
			$check( "neispravno ({$what}) odbijeno", 'da', 'da' );
		}
	}

	echo "== 3. Osnovna adresa po ključu\n";
	[ $out ] = $read( array( 'sku' => 'code', 'image' => array( 'path' => 'i', 'prefix' => '' ) ), array( 'code' => 'A', 'i' => 'a.jpg' ), array( 'url_base' => 'https://izvor.example.com/' ) );
	$check( 'slika: „pune adrese” ne koristi osnovnu adresu izvora', 'ne', array_key_exists( 'image', $out ) ? 'da' : 'ne' );
	[ $out ] = $read( array( 'sku' => 'code', 'image' => 'i' ), array( 'code' => 'A', 'i' => 'a.jpg' ), array( 'url_base' => 'https://izvor.example.com/' ) );
	$check( 'slika: bez vlastite koristi osnovnu adresu izvora', 'https://izvor.example.com/a.jpg', $out['image'] ?? '' );
	[ $out ] = $read( array( 'sku' => 'code', 'image' => array( 'path' => 'i', 'prefix' => 'b' ) ), array( 'code' => 'A', 'i' => 'a.jpg', 'b' => 'https://zapis.example.com/x/' ) );
	$check( 'slika: osnovna adresa iz ključa zapisa', 'https://zapis.example.com/x/a.jpg', $out['image'] ?? '' );
	[ $out ] = $read( array( 'sku' => 'code', 'image' => array( 'path' => 'i', 'prefix' => 'b' ) ), array( 'code' => 'A', 'i' => 'a.jpg' ) );
	$check( 'slika: ključ bez vrijednosti ne daje adresu (ne nagađa)', 'ne', array_key_exists( 'image', $out ) ? 'da' : 'ne' );

	echo "== 4. Field_Map\n";
	$key   = static fn( string $path, string $example = '' ) => array( 'path' => $path, 'examples' => array( $example ), 'kind' => '' );
	$found = array( 'main' => array( $key( 'code', '00123' ), $key( 'n', 'Toner' ), $key( 'c', '1,5' ), $key( 'q', '3' ), $key( 'mass', '450' ), $key( 'mass/@uom', 'g' ), $key( 'e', '0012345678905' ), $key( 'img', 'a.jpg' ), $key( 'imgbase', 'https://x/' ), $key( 'unit2', 'kg' ) ) );
	$src   = array( array( 'id' => 'main', 'role' => 'catalog', 'decimal' => 'auto', 'url_base' => '/items/@baseURLForPictures', 'fields' => array( 'sku' => 'code', 'name' => array( 'path' => 'n', 'after' => ' X' ), 'cost' => 'c', 'stock' => 'q', 'weight' => array( 'path' => 'mass', 'unit' => 'mass/@uom' ), 'ean' => array( 'path' => 'e', 'replace' => array( '-' => '' ) ), 'image' => 'img' ) ) );
	$view  = Field_Map::view( $src[0], array( 'fields' => $found['main'] ), true );
	$vals  = array_column( $view['keys'], 'value', 'label' );
	$check( 'tablica: bez upozorenja o pravilima izvan tablice', '[]', wp_json_encode( $view['rules'] ) );
	$check( 'modal: naziv s obradom', '{"after":" X"}', wp_json_encode( $vals['n'] ?? array() ) );
	$check( 'modal: postojeći ključ jedinice (mass/@uom) odabran', 'mass/@uom', $vals['mass']['unit_key'] ?? '-' );
	$check( 'modal: osnovna adresa izvora iz feeda (MICROLINE) prikazana', 'key|/items/@baseURLForPictures', ( $vals['img']['base_mode'] ?? '-' ) . '|' . ( $vals['img']['base'] ?? '-' ) );

	$row  = static fn( int $i, string $path, string $as, ?array $value = null ) => array( $i => array( 'key' => $path, 'as' => $as ) + ( null === $value ? array() : array( 'value' => $value ) ) );
	$post = static fn( array $over = array() ) => array( 'main' => array( 'keys' => $row( 0, 'code', 'sku', $over['sku'] ?? null ) + $row( 1, 'n', 'name', $over['name'] ?? null ) + $row( 2, 'c', 'cost', $over['cost'] ?? null ) + $row( 3, 'q', 'stock' ) + $row( 4, 'mass', 'weight', $over['weight'] ?? null ) + $row( 6, 'e', 'ean', $over['ean'] ?? null ) + $row( 7, 'img', 'image', $over['image'] ?? null ) ) );
	$f    = static fn( array $over ) => Field_Map::apply( $src, $found, $post( $over ) )[0]['fields'];
	$json = static fn( $v ) => wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

	$out = $f( array( 'name' => array( 'before' => 'HP ', 'replace' => array( array( 'Toner', 'Tinta' ), array( '', 'x' ) ), 'decimal' => 'comma', 'base_mode' => 'manual', 'base' => 'https://x.hr/' ), 'cost' => array( 'decimal' => 'comma', 'spaces' => true ), 'sku' => array( 'spaces' => true ), 'ean' => array( 'spaces' => true ) ) );
	$check( 'naziv: samo dijelovi teksta', '{"path":"n","replace":{"Toner":"Tinta"},"before":"HP "}', $json( $out['name'] ) );
	$check( 'cijena: decimalni separator', '{"path":"c","decimal":"comma"}', $json( $out['cost'] ) );
	$check( 'SKU: uklanjanje razmaka', '{"path":"code","spaces":"remove"}', $json( $out['sku'] ) );
	$check( 'EAN: bez obrade, spremljena zamjena ostaje', '{"path":"e","replace":{"-":""}}', $json( $out['ean'] ) );
	$check( 'redak bez obrade čuva ključ jedinice i osnovnu adresu izvora', '{"path":"mass","unit":"mass/@uom"}|"img"', $json( $out['weight'] ) . '|' . $json( $out['image'] ) );

	$out = $f( array( 'weight' => array( 'unit_key' => 'unit2', 'unit' => 'g' ), 'image' => array( 'base_mode' => 'key', 'base' => '/items/@baseURLForPictures' ) ) );
	$check( 'težina: drugi ključ jedinice i jedinica bez oznake', '{"path":"mass","source_unit":"g","unit":"unit2"}', $json( $out['weight'] ) );
	$check( 'slika: ista osnovna adresa kao izvor ostaje izvoru', '"img"', $json( $out['image'] ) );

	$out = $f( array( 'weight' => array( 'unit_key' => '' ), 'image' => array( 'base_mode' => 'full' ) ) );
	$check( 'težina: ključ jedinice uklonjen', '"mass"', $json( $out['weight'] ) );
	$check( 'slika: pune adrese (bez osnovne adrese izvora)', '{"path":"img","prefix":""}', $json( $out['image'] ) );

	$out = $f( array( 'image' => array( 'base_mode' => 'key', 'base' => 'imgbase' ) ) );
	$check( 'slika: osnovna adresa iz ključa zapisa', '{"path":"img","prefix":"imgbase"}', $json( $out['image'] ) );
	$out = $f( array( 'image' => array( 'base_mode' => 'manual', 'base' => 'https://cdn.example.com/' ) ) );
	$check( 'slika: upisana osnovna adresa', '{"path":"img","prefix":"https://cdn.example.com/"}', $json( $out['image'] ) );

	foreach ( array(
		'osnovna adresa'   => array( 'image' => array( 'base_mode' => 'manual', 'base' => 'ftp://x/' ) ),
		'ključ adrese'     => array( 'image' => array( 'base_mode' => 'key', 'base' => 'nema' ) ),
		'jedinica'         => array( 'weight' => array( 'unit' => 'cm' ) ),
		'ključ jedinice'   => array( 'weight' => array( 'unit_key' => 'nema' ) ),
	) as $what => $over ) {
		try {
			$f( $over );
			$check( "neispravno ({$what}) odbijeno", 'da', 'ne' );
		} catch ( \InvalidArgumentException $e ) {
			$check( "neispravno ({$what}) odbijeno", 'da', 'da' );
		}
	}

	echo "== 5. Pregled iz lokalne kopije\n";
	$tmp = trailingslashit( get_temp_dir() ) . 'cbc-k884-' . wp_generate_password( 8, false ) . '.xml';
	file_put_contents( $tmp, '<?xml version="1.0"?><items baseURLForPictures="https://cdn.example.com/p/"><item><code>00 12</code><title>Toner</title><mass uom="g">450</mass><img>a 1.jpg</img><imgbase>https://rec.example.com/</imgbase></item><item><code>B</code><title>X</title><mass>1</mass><img>b.jpg</img></item></items>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$paths = array( 'code', 'title', 'mass', 'mass/@uom', 'img', 'imgbase' );
	$draft = array(
		'profile' => array( 'id' => 'test-k884', 'name' => 'T', 'sources' => array( array( 'id' => 'main', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://example.com/f.xml', 'format' => 'xml', 'record' => '/items/item', 'url_base' => '/items/@baseURLForPictures', 'fields' => array( 'sku' => 'code' ) ) ) ),
		'values'  => array(),
		'probe'   => array( 'status' => 'done', 'example' => array( 'pool' => array( array( 'sku' => '00 12', 'main' => array(), 'found' => array() ) ) ), 'sources' => array( 'main' => array( 'format' => 'xml', 'record' => '/items/item', 'fields' => array_map( static fn( $p ) => array( 'path' => $p ), $paths ) ) ) ),
		'files'   => array( 'main' => $tmp ),
	);
	$pv    = static fn( string $target, string $path, array $value, ?array $d = null ) => Probe::value_preview( $d ?? $draft, ( $d ?? $draft )['profile']['sources'], 'main', $target, $path, $value );
	$r     = $pv( 'weight', 'mass', array( 'unit_key' => 'mass/@uom' ) );
	$check( 'težina iz ključa jedinice: izvorna i konačna', '450 (g) → ' . wc_format_localized_decimal( '0.45' ) . ' kg', $r['raw'] . ' → ' . implode( ',', $r['values'] ) );
	$check( 'težina: jedinica izvora i WooCommerce jedinica', 'Jedinica izvora: g (iz ključa mass/@uom) → WooCommerce: kg.', $r['lines'][0] ?? '' );
	$r     = $pv( 'weight', 'mass', array( 'unit_key' => '', 'unit' => 'value' ) );
	$check( 'težina: bez jedinice kad se traži upozorava', 'true/0', ( $r['warn'] ? 'true' : 'false' ) . '/' . count( $r['values'] ) );
	$r     = $pv( 'image', 'img', array( 'base_mode' => 'key', 'base' => '/items/@baseURLForPictures' ) );
	$check( 'slika: osnovna adresa iz podataka feeda (kao MICROLINE)', 'https://cdn.example.com/p/a%201.jpg', implode( ',', $r['values'] ) );
	$check( 'slika: podaci feeda ponuđeni kao ključevi', '["/items/@baseURLForPictures"]', wp_json_encode( $r['keys'], JSON_UNESCAPED_SLASHES ) );
	$r     = $pv( 'image', 'img', array( 'base_mode' => 'key', 'base' => 'imgbase' ) );
	$check( 'slika: osnovna adresa iz ključa zapisa', 'https://rec.example.com/a%201.jpg', implode( ',', $r['values'] ) );
	$r     = $pv( 'image', 'img', array( 'base_mode' => 'full' ) );
	$check( 'slika: relativna bez osnovne upozorava', 'true/0', ( $r['warn'] ? 'true' : 'false' ) . '/' . count( $r['values'] ) );
	$r     = $pv( 'sku', 'code', array( 'spaces' => true ) );
	$check( 'SKU: zapis nađen po izvornoj šifri, obrađen prikazan', '00 12 → 0012', $r['raw'] . ' → ' . implode( ',', $r['values'] ) );
	$other                                           = $draft;
	$other['probe']['example']['pool'][0]['sku']     = 'NEMA';
	$check( 'primjer bez zapisa: jasan razlog', 'da', str_contains( (string) ( static function () use ( $pv, $other ) { try { $pv( 'title', 'title', array(), $other ); return ''; } catch ( \RuntimeException $e ) { return $e->getMessage(); } } )(), 'nema zapis u ovom izvoru' ) ? 'da' : 'ne' );
	$other          = $draft;
	$other['files'] = array( 'main' => $tmp . '.nema' );
	$check( 'bez lokalne kopije: jasan razlog', 'da', str_contains( (string) ( static function () use ( $pv, $other ) { try { $pv( 'title', 'title', array(), $other ); return ''; } catch ( \RuntimeException $e ) { return $e->getMessage(); } } )(), 'nema valjanu lokalnu kopiju' ) ? 'da' : 'ne' );
	wp_delete_file( $tmp );
} catch ( \Throwable $e ) {
	$check( 'provjera bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	$check( 'profili nepromijenjeni', $before, $raw() );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k884.php" 2>&1)"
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
