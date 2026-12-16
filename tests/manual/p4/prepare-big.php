<?php
/**
 * Large P4 fixtures (synthetic or copies of the ASBIS fixture with changed codes), in FIX:
 *
 *  asbis-big/ProductList.xml.zip, asbis-big/PriceAvail.xml  the ASBIS fixture repeated K times, every code with
 *      the suffix -K<n>: a catalog in ASBIS's own format of about BIGMB megabytes
 *  feeds/eq.{csv,json,xml}   own supplier, EQ products with a specification text (same rows in each format)
 *  feeds/var.csv             own supplier with variations: five rows per parent code, colour as attribute
 *  feeds/big.json, feeds/bigc.csv   own supplier of about BIGMB megabytes each
 *  feeds/near.csv            own supplier of about NEAR bytes (below the 2 000 000 000 limit; 0: none)
 *
 *   php prepare-big.php FIXTURES FIX EQ BIGMB NEAR
 */

[ , $fixtures, $out, $eq, $bigmb, $near ] = $argv + array( '', '', '', '150000', '350', '0' );

$eq    = max( 1000, (int) $eq );
$bytes = max( 1, (int) $bigmb ) * 1000000;
$near  = (int) $near;

@mkdir( "{$out}/asbis-big", 0700, true );
@mkdir( "{$out}/feeds", 0700, true );

// ASBIS: head, records, tail; records repeated with suffixed codes.
$copy = static function ( string $from, string $to, string $record, string $code, int $times ): void {
	$data  = (string) file_get_contents( $from );
	$first = strpos( $data, '<' . $record . '>' );
	$last  = strrpos( $data, '</' . $record . '>' ) + strlen( '</' . $record . '>' );
	$body  = substr( $data, $first, $last - $first );
	$h     = fopen( $to, 'wb' );

	fwrite( $h, substr( $data, 0, $first ) );

	for ( $k = 1; $k <= $times; $k++ ) {
		fwrite( $h, (string) preg_replace( '#<' . $code . '>([^<]*)</' . $code . '>#', '<' . $code . '>$1-K' . $k . '</' . $code . '>', $body ) );
	}

	fwrite( $h, substr( $data, $last ) );
	fclose( $h );
};

$times = max( 1, (int) round( $bytes / filesize( "{$fixtures}/asbis-itemList.xml" ) ) );
$copy( "{$fixtures}/asbis-itemList.xml", "{$out}/asbis-big/ProductList.xml", 'Product', 'ProductCode', $times );
$copy( "{$fixtures}/asbis-PriceAvail.xml", "{$out}/asbis-big/PriceAvail.xml", 'PRICE', 'WIC', $times );

$zip = new ZipArchive();
$zip->open( "{$out}/asbis-big/ProductList.xml.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFile( "{$out}/asbis-big/ProductList.xml", 'ProductList.xml' );
$zip->close();
unlink( "{$out}/asbis-big/ProductList.xml" );

// Own supplier rows: the same values in every format.
$row = static function ( int $i, int $pad = 0 ): array {
	$sku = 0 === $i % 97 ? sprintf( '0%07d', $i ) : sprintf( 'Q-%07d', $i );

	return array(
		'sifra'         => $sku,
		'naziv'         => 'Artikl ' . $i . ' "' . str_repeat( 'ž', $i % 5 ) . '"',
		'vpc'           => number_format( 5 + ( $i % 900 ) / 7, 2, '.', '' ),
		'kolicina'      => (string) ( $i % 9 ),
		'grupa'         => 'Grupa ' . ( $i % 60 ) . ' > Pod ' . ( $i % 7 ),
		'proizvodjac'   => 'Brend ' . ( $i % 25 ),
		'opis'          => 'Opis <b>' . $i . '</b>; ' . str_repeat( 'tekst & znak ', 3 + $i % 4 ) . str_repeat( 'x', $pad ),
		'specifikacije' => 'Boja: ' . ( $i % 6 ) . "\nMasa: " . ( $i % 13 ) . ' kg',
	);
};

$csv = static function ( string $file, int $count, int $pad ) use ( $row ): void {
	$h = fopen( $file, 'wb' );
	fputcsv( $h, array_keys( $row( 1 ) ), ',', '"', '\\' );

	for ( $i = 1; $i <= $count; $i++ ) {
		fputcsv( $h, $row( $i, $pad ), ',', '"', '\\' );
	}

	fclose( $h );
};

$json = static function ( string $file, int $count, int $pad ) use ( $row ): void {
	$h = fopen( $file, 'wb' );
	fwrite( $h, "{\"meta\": {\"items\": [1, 2]}, \"products\": [\n" );

	for ( $i = 1; $i <= $count; $i++ ) {
		fwrite( $h, ( $i > 1 ? ",\n" : '' ) . json_encode( $row( $i, $pad ), JSON_UNESCAPED_UNICODE ) );
	}

	fwrite( $h, "\n]}\n" );
	fclose( $h );
};

$xml = static function ( string $file, int $count ) use ( $row ): void {
	$h = fopen( $file, 'wb' );
	fwrite( $h, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- <proizvod> -->\n<katalog xmlns:x=\"urn:x\"><popis>\n" );

	for ( $i = 1; $i <= $count; $i++ ) {
		$out = '<proizvod>';

		foreach ( $row( $i ) as $key => $value ) {
			$out .= 'opis' === $key ? "<{$key}><![CDATA[{$value}]]></{$key}>" : "<{$key}>" . htmlspecialchars( $value, ENT_XML1 ) . "</{$key}>";
		}

		fwrite( $h, $out . "</proizvod>\n" );
	}

	fwrite( $h, "</popis></katalog>\n" );
	fclose( $h );
};

$csv( "{$out}/feeds/eq.csv", $eq, 0 );
$json( "{$out}/feeds/eq.json", $eq, 0 );
$xml( "{$out}/feeds/eq.xml", $eq );

// Variations: five rows per parent, every row its own code and colour.
$h = fopen( "{$out}/feeds/var.csv", 'wb' );
fputcsv( $h, array( 'sifra', 'roditelj', 'naziv', 'vpc', 'kolicina', 'grupa', 'boja' ), ',', '"', '\\' );

for ( $i = 1; $i <= intdiv( $eq, 3 ); $i++ ) {
	fputcsv( $h, array( sprintf( 'V-%07d', $i ), sprintf( 'R-%06d', intdiv( $i, 5 ) ), 'Majica ' . intdiv( $i, 5 ), number_format( 9 + $i % 50, 2, '.', '' ), (string) ( $i % 4 ), 'Odjeća', 'Boja ' . ( $i % 5 ) ), ',', '"', '\\' );
}

fclose( $h );

// Large own suppliers: about 1.7 kB a product.
$big = (int) ceil( $bytes / 1750 );
$json( "{$out}/feeds/big.json", $big, 1400 );
$csv( "{$out}/feeds/bigc.csv", $big, 1450 );

if ( $near > 0 ) {
	$csv( "{$out}/feeds/near.csv", (int) floor( $near / 1700 ), 1430 );
}

echo wp_json( array( 'asbis_times' => $times, 'big' => $big ) );

function wp_json( array $value ): string {
	return json_encode( $value ) . "\n";
}
