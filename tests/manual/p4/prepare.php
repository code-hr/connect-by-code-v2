<?php
/**
 * P4 fixtures (synthetic, test values only), next to the P3 ones in FIX:
 *
 *  feeds/big.vN.csv + feeds/big-cijene.vN.csv  own supplier with a catalog and a separate price file:
 *      v1  N products;  v2  every 50th gone, 200 new, prices +1;  v3, v4  price file only, prices +2, +3
 *  feeds/huge.csv, sftp/huge.csv               sparse files of 2 100 000 000 bytes (no disk used)
 *
 *   php prepare.php FIX N
 */

[ , $out, $n ] = $argv + array( '', '', '40000' );

$n = max( 1000, (int) $n );

$row = static function ( int $i ): array {
	$sku = 0 === $i % 97 ? sprintf( '0%06d', $i ) : sprintf( 'P4-%06d', $i );

	return array( $sku, 'Proizvod ' . $i . ' ' . str_repeat( 'x', $i % 40 ), 'Grupa ' . ( $i % 40 ), 'Brend ' . ( $i % 10 ), 'Opis proizvoda ' . $i . ' ' . str_repeat( 'lorem ipsum ', 8 ) );
};

$write = static function ( string $file, array $header, iterable $rows ): void {
	$h = fopen( $file, 'wb' );
	fputcsv( $h, $header, ',', '"', '\\' );

	foreach ( $rows as $cells ) {
		fputcsv( $h, $cells, ',', '"', '\\' );
	}

	fclose( $h );
};

$catalog = static function ( int $version ) use ( $n, $row ): Generator {
	$last = 1 === $version ? $n : $n + 200;

	for ( $i = 1; $i <= $last; $i++ ) {
		if ( 1 !== $version && $i <= $n && 0 === $i % 50 ) {
			continue;
		}

		yield $row( $i );
	}
};

$prices = static function ( int $version ) use ( $n, $row ): Generator {
	$last = 1 === $version ? $n : $n + 200;

	for ( $i = 1; $i <= $last; $i++ ) {
		if ( 1 !== $version && $i <= $n && 0 === $i % 50 ) {
			continue;
		}

		yield array( $row( $i )[0], number_format( 10 + ( $i % 500 ) + ( $version - 1 ), 2, '.', '' ), (string) ( $i % 7 ) );
	}
};

@mkdir( "{$out}/feeds", 0700, true );
@mkdir( "{$out}/sftp", 0700, true );

foreach ( array( 1, 2 ) as $v ) {
	$write( "{$out}/feeds/big.v{$v}.csv", array( 'sifra', 'naziv', 'grupa', 'proizvodjac', 'opis' ), $catalog( $v ) );
}

foreach ( array( 1, 2, 3, 4 ) as $v ) {
	$write( "{$out}/feeds/big-cijene.v{$v}.csv", array( 'sifra', 'vpc', 'kolicina' ), $prices( $v ) );
}

copy( "{$out}/feeds/big.v1.csv", "{$out}/feeds/big.csv" );
copy( "{$out}/feeds/big-cijene.v1.csv", "{$out}/feeds/big-cijene.csv" );

// Larger than the 2 GB limit, without taking space: a sparse file.
foreach ( array( "{$out}/feeds/huge.csv", "{$out}/sftp/huge.csv" ) as $file ) {
	$h = fopen( $file, 'wb' );
	fwrite( $h, "sifra,naziv,grupa,proizvodjac,opis\n" );
	ftruncate( $h, 2100000000 );
	fclose( $h );
}

echo 'ok';
