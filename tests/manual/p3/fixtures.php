<?php
/**
 * Router of the P3 fixture server (php -S 127.0.0.1:PORT fixtures.php, only on the loopback). Both the
 * original Hub and the local hub reach the suppliers here: https://HOST/path?query arrives as
 * /HOST/path?query (korak-2-1-p3.sh rewrites the address before the call), own feeds as /feeds/NAME.
 *
 * CBC_P3_FIX names the directory with the prepared files. Every request is appended to calls.log there,
 * so the test can count the calls each side made.
 */

$dir  = (string) getenv( 'CBC_P3_FIX' );
$path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
parse_str( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY ), $query );

file_put_contents( $dir . '/calls.log', $_SERVER['REQUEST_METHOD'] . ' ' . $path . "\n", FILE_APPEND | LOCK_EX );

$send = static function ( int $status, string $file = '', string $type = 'application/xml', string $body = '' ) use ( $dir ): bool {
	http_response_code( $status );
	header( 'Content-Type: ' . $type );

	if ( '' !== $file ) {
		header( 'Content-Length: ' . filesize( $dir . '/' . $file ) );

		if ( 'HEAD' !== $_SERVER['REQUEST_METHOD'] ) {
			// Streamed, never buffered whole (P4 serves a 2.1 GB sparse file).
			while ( ob_get_level() > 0 ) {
				ob_end_flush();
			}

			readfile( $dir . '/' . $file );
		}
	} else {
		echo $body;
	}

	return true;
};

$wrong = static fn ( array $values ): bool => array() !== array_filter( $values, static fn ( $v ): bool => is_string( $v ) && str_contains( $v, 'krivo' ) );

// ASBIS: services.it4profit.com/product/hr/709/FILE?USERNAME=&PASSWORD=
if ( str_starts_with( $path, '/services.it4profit.com/product/' ) ) {
	if ( $wrong( $query ) ) {
		return $send( 401, '', 'text/plain', 'Unauthorized' );
	}

	return match ( basename( $path ) ) {
		'ProductList.xml.zip' => $send( 200, 'asbis/ProductList.xml.zip', 'application/zip' ),
		'PriceAvail.xml'      => $send( 200, 'asbis/PriceAvail.xml' ),
		default               => $send( 404 ),
	};
}

// MICROLINE: www.microline.hr/Microline.Screen.Report_Microline.Screen.Report.NAME.ashx?customerKey=&password=
if ( str_starts_with( $path, '/www.microline.hr/' ) && preg_match( '/Report\.([A-Za-z]+)\.ashx$/', $path, $report ) ) {
	if ( $wrong( $query ) ) {
		return $send( 200, '', 'application/xml', '<?xml version="1.0"?><result>Pogrešna lozinka za korisnika.</result>' );
	}

	return match ( $report[1] ) {
		'ItemListAndData' => $send( 200, 'microline/catalog.xml' ),
		'PriceList'       => $send( 200, 'microline/prices.xml' ),
		// The login probe and every third product: no such item; the others carry properties.
		'ItemData'        => 'cbc-provjera-prijave' === ( $query['itemKey'] ?? '' ) || 0 === crc32( (string) ( $query['itemKey'] ?? '' ) ) % 3
			? $send( 200, '', 'application/xml', '<?xml version="1.0"?><items><warning>Artikl ' . htmlspecialchars( (string) ( $query['itemKey'] ?? '' ) ) . ' nije pronađen.</warning></items>' )
			: $send( 200, '', 'application/xml', '<?xml version="1.0"?><items><item key="' . htmlspecialchars( (string) $query['itemKey'] ) . '"><properties><property><name>Boja</name><value>Crna</value></property><property><name>Masa</name><value>' . ( crc32( (string) $query['itemKey'] ) % 9 + 1 ) . ' kg</value></property><property><name>Prazno</name><value></value></property></properties></item></items>' ),
		default           => $send( 404 ),
	};
}

// ALSO XML: b2b.also.com/invoke/ActDelivery_HTTP.Inbound/receiveXML_API?j_u=&j_p=&propertyId=
if ( '/b2b.also.com/invoke/ActDelivery_HTTP.Inbound/receiveXML_API' === $path ) {
	if ( $wrong( $query ) ) {
		return $send( 200, '', 'application/xml', '<?xml version="1.0"?><error>Login error</error>' );
	}

	if ( 'all' === ( $query['propertyId'] ?? '' ) ) {
		return $send( 200, 'also/catalog.xml' );
	}

	return $send( 200, '', 'application/xml', '<?xml version="1.0"?><error>No products for property ' . htmlspecialchars( (string) ( $query['propertyId'] ?? '' ) ) . '</error>' );
}

// ALSO datasheets with the SCI number: cby.also.com/cop/product/PRODUCT/SCI/datasheet.do
if ( preg_match( '#^/cby\.also\.com/cop/product/([^/]+)/([^/]+)/datasheet\.do$#', $path, $sheet ) ) {
	if ( str_contains( $sheet[2], 'krivo' ) ) {
		return $send( 403, '', 'text/html', 'Forbidden' );
	}

	if ( '1000000' === $sheet[1] || 0 === crc32( $sheet[1] ) % 3 ) {
		return $send( 404, '', 'text/html', 'Not found' );
	}

	$rows = '<tr class="mspec sectionHead"><td>Product Properties</td></tr>'
		. '<tr class="mspec"><td class="name">Product Description</td><td class="value">Proizvod ' . htmlspecialchars( $sheet[1] ) . '</td></tr>'
		. '<tr class="mspec"><td class="name">Colour</td><td class="value">Black<br>Grey</td></tr>'
		. '<tr class="mspec"><td class="name">Weight</td><td class="value">' . ( crc32( $sheet[1] ) % 7 + 1 ) . ' kg</td></tr>';

	return $send( 200, '', 'text/html; charset=utf-8', '<html><body><table>' . $rows . '</table></body></html>' );
}

// MSAN: b2b.msan.hr/B2BService/HTTP/Product/PAGE.aspx and images b2b.msan.hr/slike/NAME
if ( str_starts_with( $path, '/b2b.msan.hr/B2BService/HTTP/Product/' ) ) {
	$page = basename( $path, '.aspx' );

	return is_file( "{$dir}/msan/{$page}.xml" ) ? $send( 200, "msan/{$page}.xml" ) : $send( 404 );
}

if ( str_starts_with( $path, '/b2b.msan.hr/slike/' ) ) {
	return match ( basename( $path ) ) {
		'nije-slika.jpg' => $send( 200, '', 'text/html', '<html>not an image</html>' ),
		'nema.jpg'       => $send( 404 ),
		default          => $send( 200, 'image.jpg', 'image/jpeg' ),
	};
}

// Own feeds of the custom supplier: localhost:PORT/feeds/NAME (Basic auth "cbc:tajna" where asked).
if ( str_starts_with( $path, '/feeds/' ) ) {
	$name = basename( $path );

	if ( str_starts_with( $name, 'auth-' ) && 'cbc:tajna' !== ( $_SERVER['PHP_AUTH_USER'] ?? '' ) . ':' . ( $_SERVER['PHP_AUTH_PW'] ?? '' ) ) {
		return $send( 401, '', 'text/plain', 'Unauthorized' );
	}

	$file = 'feeds/' . preg_replace( '/^auth-/', '', $name );
	$type = match ( pathinfo( $name, PATHINFO_EXTENSION ) ) {
		'csv'  => 'text/csv',
		'json' => 'application/json',
		default => 'application/xml',
	};

	return is_file( "{$dir}/{$file}" ) ? $send( 200, $file, $type ) : $send( 404 );
}

return $send( 404, '', 'text/plain', 'unknown fixture ' . $path );
