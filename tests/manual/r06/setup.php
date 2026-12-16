<?php
/**
 * R06 setup in the sandbox: a signed test license, quantities as stock, and four own suppliers connected
 * as the wizard does it:
 *   A  CSV, 30 000 products; the shop chooses only the category "Odabrano" (20 products)
 *   B  CSV catalog + separate CSV price file, 20 products
 *   C  XML, 20 products
 *   D  JSON, 20 products
 * F is a first connection whose very first catalog is empty.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Settings\Settings;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

// The license API is answered by the test key pair (cbc_p2_license); afterwards only the feeds answer.
cbc_p2_license( 'business' );
r06_feeds();

Settings::save(
	array(
		'stock_mode'    => 'quantity',
		'skip_no_image' => false,
		'skip_no_stock' => false,
	)
);

wp_mkdir_p( R06_FEEDS );

$rows = static function ( string $prefix, int $n, float $add = 0.0 ): Generator {
	for ( $i = 1; $i <= $n; $i++ ) {
		yield r06_row( $prefix, $i, $add );
	}
};

r06_csv( 'a.csv', $rows( 'A', 30000 ) );
r06_csv( 'b.csv', ( static function () use ( $rows ): Generator {
	foreach ( $rows( 'B', 20 ) as $row ) {
		unset( $row['vpc'], $row['kolicina'] );
		yield $row;
	}
} )() );
r06_csv( 'b-cijene.csv', ( static function () use ( $rows ): Generator {
	foreach ( $rows( 'B', 20 ) as $row ) {
		yield array(
			'sifra'    => $row['sifra'],
			'vpc'      => $row['vpc'],
			'kolicina' => $row['kolicina'],
		);
	}
} )() );
r06_xml( 'c.xml', iterator_to_array( $rows( 'C', 20 ), false ) );
r06_json( 'd.json', iterator_to_array( $rows( 'D', 20 ), false ) );
file_put_contents( R06_FEEDS . '/f.csv', "sifra,naziv,grupa,vpc,kolicina\n" );

$start = microtime( true );
$a     = r06_connect( R06_A, 'R06 A', 'a.csv', '', array( 'Odabrano' ) );
r06_check( ! isset( $a['error'] ) && 30000 === r06_active( R06_A ) && 20 === r06_shop( R06_A )['publish'], 'A: prvi uvoz bez prethodnog kataloga (30 000 u katalogu, 20 odabrano)', r06_active( R06_A ) . ' / ' . r06_shop_text( r06_shop( R06_A ) ) . ', ' . round( microtime( true ) - $start, 1 ) . ' s' . ( isset( $a['error'] ) ? ', ' . $a['error'] : '' ) );

foreach ( array( R06_B => array( 'R06 B', 'b.csv', 'b-cijene.csv' ), R06_C => array( 'R06 C', 'c.xml', '' ), R06_D => array( 'R06 D', 'd.json', '' ) ) as $supplier => [ $label, $file, $offers ] ) {
	$answer = r06_connect( $supplier, $label, $file, $offers );
	r06_check( ! isset( $answer['error'] ) && 20 === r06_active( $supplier ) && 20 === r06_shop( $supplier )['publish'], $label . ': povezan i uvezen', r06_active( $supplier ) . ' / ' . r06_shop_text( r06_shop( $supplier ) ) . ( isset( $answer['error'] ) ? ', ' . $answer['error'] : '' ) );
}

$b = ConnectByCode\Hub\Db::row( 'SELECT price, stock FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r06_id( R06_B ), 'B-00001' ) );
r06_check( null !== $b && 11.0 === (float) $b['price'] && 6 === (int) $b['stock'], 'B: cijena i zaliha iz zasebne datoteke cijena', wp_json_encode( $b ) );

// F: the very first catalog has no product. Nothing is created, and the connection says why.
$f = r06_call( 'POST', '/v1/connections', array( 'supplier' => R06_F, 'credentials' => array( 'label' => 'R06 F', 'mode' => 'link', 'url' => r06_url( 'f.csv' ) ) ) );
r06_jobs();
$view = r06_call( 'GET', '/v1/connections/' . R06_F );
r06_check( 0 === r06_active( R06_F ), 'F: prazan prvi katalog ne stvara ništa', wp_json_encode( array( $f['error'] ?? '', $view['connection']['status'] ?? '', $view['connection']['message'] ?? $view['connection']['check']['message'] ?? '' ) ) );

r06_summary();
