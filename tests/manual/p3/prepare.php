<?php
/**
 * Prepares the P3 fixture directory from copies of the test feeds (tests/fixtures, ALSO files from --also).
 * The originals are only read. MSAN lists are synthetic, built from msan-products.xml and msan-prices.xml.
 *
 *   php prepare.php FIXTURES_DIR OUT_DIR [ALSO_DIR]
 */

[ , $fixtures, $out ] = $argv;
$also = $argv[3] ?? '';

foreach ( array( 'asbis', 'microline', 'also', 'msan', 'feeds', 'sftp' ) as $sub ) {
	@mkdir( "{$out}/{$sub}", 0700, true );
}

// ASBIS: the catalog arrives zipped, the price list as is.
$zip = new ZipArchive();
$zip->open( "{$out}/asbis/ProductList.xml.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFile( "{$fixtures}/asbis-itemList.xml", 'ProductList.xml' );
$zip->close();
copy( "{$fixtures}/asbis-PriceAvail.xml", "{$out}/asbis/PriceAvail.xml" );

copy( "{$fixtures}/microline-catalog.xml", "{$out}/microline/catalog.xml" );
copy( "{$fixtures}/microline-price-full.xml", "{$out}/microline/prices.xml" );

// ALSO: the XML catalog and, for the sFTP part, stock, APOC and the zipped CNET lists.
$catalog = '' !== $also && is_file( "{$also}/catalog.xml" ) ? "{$also}/catalog.xml" : "{$fixtures}/also-catalog.xml";
copy( $catalog, "{$out}/also/catalog.xml" );

if ( '' !== $also ) {
	foreach ( array( 'stock.txt', 'apoc-en.txt', 'apoc-hr.txt' ) as $file ) {
		is_file( "{$also}/{$file}" ) && copy( "{$also}/{$file}", "{$out}/sftp/{$file}" );
	}

	foreach ( array( 'product', 'text', 'resource' ) as $part ) {
		$name = "cnet-{$part}-en.txt";

		if ( is_file( "{$also}/{$name}.zip" ) ) {
			copy( "{$also}/{$name}.zip", "{$out}/sftp/{$name}.zip" );
		} elseif ( is_file( "{$also}/{$name}" ) ) {
			$zip = new ZipArchive();
			$zip->open( "{$out}/sftp/{$name}.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE );
			$zip->addFile( "{$also}/{$name}", $name );
			$zip->close();
		}
	}
}

// Without the real stock list the sFTP holds a small one, for the products of the catalog.
if ( ! is_file( "{$out}/sftp/stock.txt" ) ) {
	preg_match_all( '~<BrojArtikla>([^<]+)</BrojArtikla>~', (string) file_get_contents( "{$out}/also/catalog.xml" ), $m );
	$lines = array();

	foreach ( array_slice( $m[1], 0, 200 ) as $i => $sku ) {
		$lines[] = $sku . ';' . ( $i % 9 );
	}

	file_put_contents( "{$out}/sftp/stock.txt", implode( "\r\n", $lines ) . "\r\n" );
}

// MSAN: six lists in the DataSet shape (rows <Table>), from the products and prices of the fixtures.
$table = static fn ( array $rows ): string => '<?xml version="1.0" standalone="yes"?>' . "\n<NewDataSet>\n" . implode(
	'',
	array_map(
		static fn ( array $row ): string => '  <Table>' . implode( '', array_map( static fn ( $k, $v ): string => "<{$k}>" . htmlspecialchars( (string) $v, ENT_XML1 ) . "</{$k}>", array_keys( $row ), $row ) ) . "</Table>\n",
		$rows
	)
) . "</NewDataSet>\n";

$products = (string) file_get_contents( "{$fixtures}/msan-products.xml" );
preg_match_all( '~<ProductCode>([^<]+)</ProductCode>~', $products, $codes );
$codes = $codes[1];

// Images on the certificate host; one answers with HTML, one is missing.
$products = (string) preg_replace_callback(
	'~<ProductImageUrl>https://localhost/slike/([^<]+)</ProductImageUrl>~',
	static function ( array $m ) use ( $codes ): string {
		$name = $m[1];
		$name = 'TST-0002.jpg' === $name ? 'nije-slika.jpg' : ( 'TST-0003.jpg' === $name ? 'nema.jpg' : $name );

		return '<ProductImageUrl>https://b2b.msan.hr/slike/' . $name . '</ProductImageUrl>';
	},
	$products
);
file_put_contents( "{$out}/msan/GetProductsList.xml", $products );
copy( "{$fixtures}/msan-prices.xml", "{$out}/msan/GetProductsPriceList.xml" );

file_put_contents(
	"{$out}/msan/GetCategoriesList.xml",
	$table(
		array(
			array( 'CategoryID' => '10', 'ParentCategoryID' => '', 'CategoryName' => 'Računala' ),
			array( 'CategoryID' => '11', 'ParentCategoryID' => '10', 'CategoryName' => 'Prijenosnici' ),
			array( 'CategoryID' => '12', 'ParentCategoryID' => '10', 'CategoryName' => 'Monitori &amp; zasloni' ),
			array( 'CategoryID' => '20', 'ParentCategoryID' => '', 'CategoryName' => 'Mobiteli' ),
			array( 'CategoryID' => '0123', 'ParentCategoryID' => '20', 'CategoryName' => 'Dodaci' ),
			array( 'CategoryID' => '123', 'ParentCategoryID' => '20', 'CategoryName' => 'Punjači' ),
		)
	)
);

$placement = array();
$barcodes  = array();
$specs     = array();
$cats      = array( '11', '12', '0123', '123', '11' );

foreach ( $codes as $i => $code ) {
	if ( 7 !== $i ) {
		$placement[] = array( 'ProductCode' => $code, 'CategoryID' => $cats[ $i % count( $cats ) ] );
	}

	$barcodes[] = array( 'ProductCode' => $code, 'BarcodeValue' => sprintf( '20%010d', 1000 + $i ) . ( 1 === $i % 2 ? '' : ' ' ) );

	if ( 0 === $i % 4 ) {
		$barcodes[] = array( 'ProductCode' => $code, 'BarcodeValue' => sprintf( '21%010d', 1000 + $i ) );
	}

	foreach ( array( array( 2, 'Općenito', 'Boja', 'Crna' ), array( 1, 'Općenito', 'Masa', '<Values><Value>1,2 kg</Value></Values>' ), array( 3, 'Zaslon', 'Dijagonala', '<Values><Value>15,6"</Value><Value>39,6 cm</Value></Values>' ) ) as $n => $spec ) {
		if ( 5 === $i && 2 === $n ) {
			continue;
		}

		$specs[] = array( 'ProductCode' => $code, 'SpecificationItemNo' => $spec[0], 'SpecificationGroup' => $spec[1], 'SpecificationItemName' => $spec[2], 'SpecificationItemValues' => $spec[3], 'SpecificationForFilter' => 0 === $n ? 'true' : 'false' );
	}
}

file_put_contents( "{$out}/msan/GetProductsCategory.xml", $table( $placement ) );
file_put_contents( "{$out}/msan/GetProductsBarcodes.xml", $table( $barcodes ) );
file_put_contents( "{$out}/msan/GetProductsSpecification.xml", $table( $specs ) );

// A small real JPEG for the image endpoint.
$image = imagecreatetruecolor( 8, 8 );
imagejpeg( $image, "{$out}/image.jpg" );

// Own feeds: CSV and JSON as they are, an XML catalog with a separate price list (two files, also on sFTP).
copy( "{$fixtures}/northwind.csv", "{$out}/feeds/northwind.csv" );
copy( "{$fixtures}/dummyjson.json", "{$out}/feeds/dummyjson.json" );

$items  = '';
$offers = '';

for ( $i = 1; $i <= 60; $i++ ) {
	$sku     = 0 === $i % 10 ? sprintf( '0%d', $i ) : sprintf( 'XP-%03d', $i );
	$items  .= sprintf( '<artikl><sifra>%s</sifra><naziv>Artikl %d</naziv><grupa>%s</grupa><proizvodjac>%s</proizvodjac><opis>Opis &lt;b&gt;%d&lt;/b&gt;</opis><slika>https://cdn.example.com/%d.jpg</slika><ean>%s</ean></artikl>', $sku, $i, array( 'Kabeli', 'Miševi', 'Tipkovnice' )[ $i % 3 ], array( 'Logi', 'Genius' )[ $i % 2 ], $i, $i, sprintf( '29%011d', $i ) );
	$offers .= sprintf( '<cijena><sifra>%s</sifra><vpc>%s</vpc><kolicina>%d</kolicina></cijena>', $sku, number_format( 10 + $i * 1.5, 2, ',', '' ), $i % 5 );
}

file_put_contents( "{$out}/feeds/katalog.xml", '<?xml version="1.0" encoding="UTF-8"?><katalog>' . $items . '</katalog>' );
file_put_contents( "{$out}/feeds/cijene.xml", '<?xml version="1.0" encoding="UTF-8"?><cijene>' . $offers . '</cijene>' );
copy( "{$out}/feeds/katalog.xml", "{$out}/sftp/katalog.xml" );
copy( "{$out}/feeds/cijene.xml", "{$out}/sftp/cijene.xml" );

echo "ok\n";
