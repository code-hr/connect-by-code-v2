<?php
/**
 * What the V1 wizard posts for each supplier in the P3 scenario (the same on both sides). Test values only:
 * the fixture server accepts any login without "krivo", the sFTP server only its own test user.
 *
 * @param array{fix: int, sftp: int, p12: string, pin: string} $at
 */

function cbc_p3_inputs( array $at ): array {
	$feeds = 'http://localhost:' . $at['fix'] . '/feeds/';
	$sftp  = $at['sftp'] > 0;

	$inputs = array(
		'asbis'     => array(
			'wrong'       => array( 'access' => 'login', 'username' => 'cbc-test', 'password' => 'krivo' ),
			'credentials' => array( 'access' => 'link', 'link' => 'https://services.it4profit.com/product/hr/709/PriceAvail.xml?USERNAME=cbc-test&PASSWORD=Test-P3' ),
		),
		'microline' => array(
			'wrong'       => array( 'access' => 'login', 'customer_key' => 'CBC-P3', 'password' => 'krivo' ),
			'credentials' => array( 'access' => 'login', 'customer_key' => 'CBC-P3', 'password' => 'Test-P3' ),
			'categories'  => 4,
		),
		'msan'      => array(
			'wrong'       => array( 'cert_mode' => 'p12', 'p12' => $at['p12'], 'passphrase' => 'krivo' ),
			'credentials' => array( 'cert_mode' => 'p12', 'p12' => $at['p12'], 'passphrase' => $at['pin'] ),
		),
		'also'      => array(
			'wrong'       => array( 'access' => 'login', 'customer' => '10000', 'password' => 'krivo' ),
			'credentials' => array(
				'access'        => 'link',
				'link'          => 'https://b2b.also.com/invoke/ActDelivery_HTTP.Inbound/receiveXML_API?o_ver=xmlhr&j_u=10000&j_p=Test-P3&propertyId=all',
				'sftp_user'     => $sftp ? 'cbc-p3' : '',
				'sftp_password' => $sftp ? 'Sftp-P3-tajna' : '',
				'sci'           => '55555',
			),
			'categories'  => 3,
		),
		'custom csv' => array(
			'id'          => 'c0000c5c1',
			'wrong'       => array( 'label' => 'Northwind', 'mode' => 'link', 'url' => $feeds . 'nema.csv' ),
			'credentials' => array( 'label' => 'Northwind', 'mode' => 'link', 'url' => $feeds . 'northwind.csv' ),
			'keys'        => array( 'sku' => 'productID', 'name' => 'productName', 'price' => 'unitPrice', 'category' => 'categoryID', 'brand' => '', 'stock' => 'unitsInStock' ),
			'fields'      => array( 'productID' => 'sku', 'productName' => 'name', 'unitPrice' => 'regular_price', 'unitsInStock' => 'stock', 'quantityPerUnit' => 'short_description' ),
		),
		'custom json' => array(
			'id'          => 'c0000150a',
			'credentials' => array( 'label' => 'Dummy JSON', 'mode' => 'link', 'url' => $feeds . 'dummyjson.json' ),
			'keys'        => array( 'sku' => 'sku', 'name' => 'title', 'price' => 'price', 'category' => 'category', 'brand' => 'brand', 'stock' => 'stock' ),
			'fields'      => array( 'sku' => 'sku', 'title' => 'name', 'price' => 'regular_price', 'stock' => 'stock', 'description' => 'description', 'images' => 'images', 'brand' => 'brand' ),
		),
		'custom xml' => array(
			'id'          => 'c00000a11',
			'credentials' => array( 'label' => 'XML dva izvora', 'mode' => 'link', 'url' => $feeds . 'katalog.xml', 'offers_url' => $feeds . 'cijene.xml' ),
			'keys'        => array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => 'proizvodjac', 'stock' => 'kolicina' ),
			'fields'      => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock', 'opis' => 'description', 'slika' => 'images', 'ean' => 'global_unique_id', 'proizvodjac' => 'brand' ),
		),
	);

	if ( $sftp ) {
		$inputs['custom sftp'] = array(
			'id'          => 'c00005f70',
			'wrong'       => array( 'label' => 'SFTP', 'mode' => 'ftp', 'host' => 'localhost', 'port' => (string) $at['sftp'], 'user' => 'cbc-p3', 'password' => 'krivo', 'catalog_path' => '/katalog.xml' ),
			'credentials' => array( 'label' => 'SFTP', 'mode' => 'ftp', 'host' => 'localhost', 'port' => (string) $at['sftp'], 'user' => 'cbc-p3', 'password' => 'Sftp-P3-tajna', 'catalog_path' => '/katalog.xml', 'offers_path' => '/cijene.xml' ),
			'keys'        => array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => '', 'stock' => 'kolicina' ),
			'fields'      => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock' ),
		);
	}

	return $inputs;
}
