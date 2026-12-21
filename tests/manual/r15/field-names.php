<?php
/**
 * R15 shared field recognition of own suppliers (Hub\Catalog\Field_Names), in the isolated WordPress of
 * korak-r15-fields.sh: names in Croatian, English and Slovenian, any case and separator, with diacritics;
 * a target only where name and sample agree, no guess between two fields, never over a saved mapping.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Field_Names;
use ConnectByCode\Hub\Suppliers\Custom_File;

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require __DIR__ . '/../r10/lib.php';

$meaning = static fn( string $name ): string => Field_Names::meaning( Field_Names::words( $name ) )[0];
$cases   = array(
	'nabavnaCena'           => 'regular_price',
	'nabavna_cijena'        => 'regular_price',
	'NABAVNA CIJENA'        => 'regular_price',
	'Nabavna-Cijena'        => 'regular_price',
	'izdelekIme'            => 'name',
	'naziv_artikla'         => 'name',
	'ProductName'           => 'name',
	'opis'                  => 'description',
	'kratkiOpis'            => 'short_description',
	'slikaVelika'           => 'image',
	'image_url'             => 'image',
	'dodatneSlike'          => 'gallery',
	'Proizvođač'            => 'brand',
	'blagovnaZnamka'        => 'brand',
	'zaloga'                => 'stock_quantity',
	'Količina'              => 'stock_quantity',
	'EAN'                   => 'global_unique_id',
	'Težina'                => 'weight',
	'Širina'                => 'width',
	'katalog/izdelek/sku'   => 'sku',
	'slikaMala'             => '',
	'image_small'           => '',
	'PPC'                   => '',
	'MPC'                   => '',
	'izdelekID'             => '',
	'kategorija/@id'        => '',
	'dodatnaSlika1'         => '',
	'dobava'                => '',
	'garancija'             => '',
);
$bad = array();

foreach ( $cases as $name => $want ) {
	if ( $meaning( $name ) !== $want ) {
		$bad[] = $name . ' → ' . $meaning( $name ) . ' (očekivano ' . $want . ')';
	}
}

r10_check( array() === $bad, 'nazivi HR/EN/SL, camelCase, snake_case, velika slova, dijakritika; mala slika, MPC, ID, atributi i numerirana polja bez prijedloga', implode( '; ', $bad ) . ' ' . count( $cases ) . ' slučajeva' );

$f   = static fn( string $key, string $label, string $sample ): array => array( 'key' => $key, 'label' => $label, 'sample' => $sample, 'target' => '' );
$got = static fn( array $fields ): array => array_filter( array_column( Field_Names::suggest( $fields, array() ), 'target', 'key' ), static fn( $t ) => '' !== $t );

$s = $got( array( $f( 'zaloga', 'zaloga', 'na zalogi' ), $f( 'bar', 'bar', '123' ), $f( 'cena', 'cena', 'po dogovoru' ), $f( 'slika', 'slika', 'nema' ) ) );
r10_check( array() === $s, 'vrijednost mora potvrditi naziv (zaliha broj, ispravan EAN, cijena broj, adresa slike)', wp_json_encode( $s ) );

$s = $got( array( $f( 'image', 'image', 'https://x.hr/a.jpg' ), $f( 'slika', 'slika', 'https://x.hr/b.jpg' ), $f( 'naziv', 'naziv', 'Miš' ) ) );
r10_check( array( 'naziv' => 'name' ) === $s, 'dva jednako dobra polja za isto odredište: bez pogađanja', wp_json_encode( $s ) );

$s = $got( array( $f( 'price', 'price', '10.5' ), $f( 'nabavna_cijena', 'nabavna_cijena', '8,20' ) ) );
r10_check( array( 'nabavna_cijena' => 'regular_price' ) === $s, 'određen naziv (nabavna cijena) ima prednost pred općim (price)', wp_json_encode( $s ) );

$s = $got( array( $f( 'images', 'images', 'https://x.hr/a.jpg https://x.hr/b.jpg' ) ) );
r10_check( array( 'images' => array( 'image', 'gallery' ) ) === $s, 'samo popis slika: prva glavna, ostale galerija', wp_json_encode( $s ) );

$s = $got( array( $f( 'slikaVelika', 'slikaVelika', 'https://x.hr/a.jpg?fors3=yes' ), $f( 'dodatneSlike', 'dodatneSlike', "https://x.hr/b.jpg\n https://x.hr/c.jpg" ), $f( 'f1', 'dodatneSlike/dodatnaSlika1', 'https://x.hr/b.jpg' ) ) );
r10_check( array( 'slikaVelika' => 'image', 'dodatneSlike' => 'gallery' ) === $s, 'glavna slika i galerija iz različitih polja, numerirana polja bez prijedloga', wp_json_encode( $s ) );

$s = $got( array( $f( 'sifra', 'sifra', 'A-1' ), $f( 'sku', 'sku', 'A-1' ) ) );
r10_check( ! isset( $s['sifra'] ) && ! isset( $s['sku'] ), 'dvije šifre (sifra, sku): bez pogađanja', wp_json_encode( $s ) );

$roles = Custom_File::guess( array( 'izdelekid', 'sku', 'izdelekime', 'opis', 'nabavnacena', 'ppc', 'kategorija', 'blagovnaznamka', 'zaloga' ), array( 'zaloga' => '20' ) );
r10_check( array( 'sku' => 'sku', 'name' => 'izdelekime', 'price' => 'nabavnacena', 'category' => 'kategorija', 'brand' => 'blagovnaznamka', 'stock' => 'zaloga' ) === $roles, 'ključevi vlastitog dobavljača (slovenski nazivi)', wp_json_encode( $roles ) );

$roles = Custom_File::guess( array( 'sifra', 'naziv', 'vpc', 'grupa', 'kolicina' ), array( 'kolicina' => '3' ) );
r10_check( array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ) === $roles, 'dosadašnji hrvatski nazivi daju isti rezultat', wp_json_encode( $roles ) );

$roles = Custom_File::guess( array( 'id', 'title', 'opis', 'price', 'stock' ), array( 'stock' => 'Na zalihi' ) );
r10_check( 'title' === $roles['name'] && 'price' === $roles['price'] && 'stock' === $roles['stock'] && 'id' === $roles['sku'], 'nejasni slučajevi ostaju na dosadašnjem pravilu (zaliha s tekstom: stari popis)', wp_json_encode( $roles ) );

r10_summary();
