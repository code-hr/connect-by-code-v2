<?php
/**
 * P2 scenario: the same synthetic catalog and the same calls, run against the original Hub
 * (hub-side.php) and against the local hub in the shop (local-side.php). Each side passes an
 * environment: the namespace of the catalog classes, how it adds a connection, and how it calls.
 * The transcript keeps every answer; compare.php masks only times.
 *
 * @package ConnectByCode
 */

/**
 * @param array{ns: string, connect: callable(string): int, call: callable(string, string, ?array): array, sleep: callable(int): void} $env
 * @return list<array{0: string, 1: mixed}>
 */
function cbc_p2_scenario( array $env ): array {
	$ns   = $env['ns'];
	$log  = array();
	$vars = array();
	$call = static function ( string $label, string $method, string $path, ?array $body = null ) use ( &$log, $env ): array {
		$answer = $env['call']( $method, $path, $body );
		$log[]  = array( $label, $answer );

		return $answer;
	};
	$pages = static function ( string $label, string $path ) use ( $call ): array {
		$after = '';
		$all   = array();

		for ( $i = 0; $i < 50; $i++ ) {
			$page = $call( $label . ' #' . $i, 'GET', $path . ( str_contains( $path, '?' ) ? '&' : '?' ) . 'after=' . rawurlencode( $after ) );

			if ( isset( $page['error'] ) ) {
				break;
			}

			$all[] = $page;
			$after = (string) ( $page['next'] ?? '' );

			if ( '' === $after ) {
				break;
			}
		}

		return $all;
	};
	$write = static function ( int $id, array $products, array $categories ) use ( $ns ): void {
		$catalogs = $ns . 'Catalog\\Catalogs';
		$store    = $ns . 'Catalog\\Store';
		$class    = $ns . 'Catalog\\Product_Writer';

		$catalogs::writing( $id, true );

		try {
			$seen   = gmdate( 'Y-m-d H:i:s' );
			$writer = new $class( $id, $seen );

			foreach ( $products as $product ) {
				$writer->add( $product );
			}

			$writer->finish();
			$store::finish( $id, $seen, $categories );
		} finally {
			$catalogs::writing( $id, false );
		}
	};

	$asbis = $env['connect']( 'asbis' );
	$msan  = $env['connect']( 'msan' );

	$categories = array(
		array( 'id' => '10', 'parent' => '', 'name' => 'Računala' ),
		array( 'id' => '11', 'parent' => '10', 'name' => 'Prijenosnici' ),
		array( 'id' => '12', 'parent' => '10', 'name' => 'Stolna' ),
		array( 'id' => '20', 'parent' => '', 'name' => 'Periferija' ),
		array( 'id' => '21', 'parent' => '20', 'name' => 'Miševi' ),
		array( 'id' => '99', 'parent' => '77', 'name' => 'Bez roditelja' ),
	);
	$products = cbc_p2_products( 1 );

	$write( $asbis, $products, $categories );
	$write( $msan, array_slice( cbc_p2_products( 2 ), 0, 12 ), $categories );
	$env['sleep']( 2 );

	$call( 'catalog prije postavki', 'GET', '/v1/connections/asbis/catalog' );
	$call( 'site', 'GET', '/v1/site' );
	$call( 'nepovezan dobavljač', 'GET', '/v1/connections/microline/catalog' );
	$call( 'products prije postavki', 'GET', '/v1/connections/asbis/products' );
	$call( 'brands 11,21', 'POST', '/v1/connections/asbis/brands', array( 'categories' => array( '11', 21, 'x' ) ) );
	$call( 'brands sve', 'POST', '/v1/connections/asbis/brands', array() );
	$call( 'settings bez kategorija', 'POST', '/v1/connections/asbis/settings', array( 'categories' => array() ) );
	$call( 'settings isto odredište', 'POST', '/v1/connections/asbis/settings', array( 'categories' => array( '11' ), 'fields' => array( 'name' => 'name', 'description' => 'name', 'price' => 'regular_price' ) ) );
	$call( 'settings bez cijene', 'POST', '/v1/connections/asbis/settings', array( 'categories' => array( '11' ), 'fields' => array( 'name' => 'name' ) ) );
	$call( 'settings prazna kategorija', 'POST', '/v1/connections/asbis/settings', array( 'categories' => array( '10' ), 'fields' => array( 'name' => 'name', 'price' => 'regular_price' ) ) );

	$fields = array(
		'sku'               => 'sku',
		'name'              => 'name',
		'price'             => 'regular_price',
		'stock'             => 'stock',
		'ean'               => 'global_unique_id',
		'brand'             => 'brand',
		'description'       => array( 'description', 'short_description' ),
		'image'             => 'images',
		'specs'             => 'specifications',
		'weight'            => 'weight',
		'warranty'          => 'garancija',
		'retail_price'      => '',
		'nepoznato'         => 'x',
	);
	$call(
		'settings spremanje',
		'POST',
		'/v1/connections/asbis/settings',
		array(
			'categories' => array( '11', '12', '21', '99', 'none', 'nepostojeca' ),
			'woo'        => array( '11' => 501, '21' => '502', '99' => 0, 'x' => 9 ),
			'fields'     => $fields,
			'intake'     => array( 'create_new' => true, 'skip_no_stock' => true, 'import_on_request' => false ),
		)
	);
	$call( 'settings ponovno (dodano/uklonjeno)', 'POST', '/v1/connections/asbis/settings', array( 'categories' => array( '11', '21', '99', 'none' ), 'woo' => array( '11' => 501 ), 'fields' => $fields ) );
	$call( 'catalog nakon postavki', 'GET', '/v1/connections/asbis/catalog' );
	$call( 'msan postavke', 'POST', '/v1/connections/msan/settings', array( 'categories' => array( '11', '21' ), 'fields' => array( 'name' => 'name', 'price' => 'regular_price', 'image' => 'images', 'availability' => 'stock' ) ) );

	$first = $pages( 'products limit 7', '/v1/connections/asbis/products?limit=7' );
	$vars['as_of'] = (int) ( $first[0]['as_of'] ?? 0 );
	$pages( 'products fit', '/v1/connections/asbis/products?limit=9&fit=1' );
	$pages( 'products only=21,99,x', '/v1/connections/asbis/products?limit=500&only=21,99,x' );
	$pages( 'products limit 0', '/v1/connections/asbis/products?limit=0' );
	$pages( 'msan products (slike preko huba)', '/v1/connections/msan/products?limit=100' );
	$pages( 'skus limit 11', '/v1/connections/asbis/skus?limit=11' );
	$pages( 'skus anywhere', '/v1/connections/asbis/skus?anywhere=1&limit=13' );
	$pages( 'skus anywhere only', '/v1/connections/asbis/skus?anywhere=1&only=10,20,12' );
	$call( 'held prazan', 'GET', '/v1/connections/asbis/held' );

	$held = array();

	foreach ( $products as $index => $product ) {
		if ( 0 === $index % 3 ) {
			$held[] = $product['sku'];
		}
	}

	$call( 'held dodaj', 'POST', '/v1/connections/asbis/held', array( 'add' => array_merge( $held, array( '', '  ', str_repeat( 'x', 65 ), 7 ) ) ) );
	$call( 'held makni', 'POST', '/v1/connections/asbis/held', array( 'remove' => array( $held[0], 'nema' ) ) );
	$call( 'intake bez pravila', 'POST', '/v1/connections/asbis/intake', array( 'x' => 1 ) );
	$call( 'intake', 'POST', '/v1/connections/asbis/intake', array( 'create_new' => true, 'skip_no_stock' => false, 'import_on_request' => true ) );
	$pages( 'products fit nakon intake', '/v1/connections/asbis/products?limit=500&fit=1' );
	$call( 'items', 'POST', '/v1/connections/asbis/items', array( 'skus' => array( 'A-001', 'nema', 'b-010', 'C-020', ' A-003 ', 'A-001', 17 ) ) );
	$call( 'schedule krivo', 'POST', '/v1/connections/asbis/schedule', array( 'catalog_every' => 3600, 'offers_every' => 3600 ) );
	$call( 'schedule', 'POST', '/v1/connections/asbis/schedule', array( 'catalog_every' => 43200, 'offers_every' => '21600' ) );
	$call( 'changes bez since', 'GET', '/v1/connections/asbis/changes' );
	$call( 'changes bez promjena', 'GET', '/v1/connections/asbis/changes?since=' . $vars['as_of'] );
	$call( 'changes fit bez promjena', 'GET', '/v1/connections/asbis/changes?fit=1&since=' . $vars['as_of'] );

	// Second refresh: content, offers and specs change; some products leave the catalog.
	$env['sleep']( 2 );

	$next = array();

	foreach ( $products as $index => $product ) {
		if ( 0 === $index % 7 ) {
			continue;
		}

		if ( 0 === $index % 4 ) {
			$product['content']['description'] = 'Novi opis ' . $index;
		}

		if ( 0 === $index % 5 ) {
			$product['price'] = $product['price'] + 1.5;
		}

		$next[] = $product;
	}

	$write( $asbis, $next, $categories );

	$offers = $ns . 'Catalog\\Offer_Writer';
	$specs  = $ns . 'Catalog\\Spec_Writer';
	$cats   = $ns . 'Catalog\\Catalogs';

	$cats::writing( $asbis, true );
	$writer = new $offers( $asbis );

	foreach ( $next as $index => $product ) {
		if ( 0 === $index % 6 ) {
			$writer->set( $product['sku'], array( 'price' => 1.25 + $index, 'retail_price' => null, 'stock' => $index % 2, 'availability' => null, 'on_sale' => false, 'on_request' => 1 === $index % 4 ) );
		}
	}

	$writer->set( 'nema-u-katalogu', array( 'price' => 1.0, 'retail_price' => null, 'stock' => 1, 'availability' => null, 'on_sale' => false ) );
	$writer->finish();

	$spec = new $specs( $asbis );

	foreach ( $next as $index => $product ) {
		if ( 0 === $index % 2 ) {
			$spec->set( $product['sku'], array( array( 'Osnovno', 'Boja', 'Crna ' . ( $index % 3 ), true ), array( 'Priključci', 'USB', '2', false ), array( 'Stražnji', 'USB', '4', false ), array( '', 'Boja', 'Siva', false ) ) );
		}
	}

	$spec->finish();
	$cats::writing( $asbis, false );
	$env['sleep']( 1 );

	$since = $vars['as_of'];
	$pages( 'changes', '/v1/connections/asbis/changes?limit=6&since=' . $since );
	$pages( 'changes fit', '/v1/connections/asbis/changes?limit=5&fit=1&since=' . $since );
	$pages( 'changes fit new=0', '/v1/connections/asbis/changes?limit=4&fit=1&new=0&since=' . $since );
	$pages( 'changes buduće', '/v1/connections/asbis/changes?since=' . ( time() + 3600 ) );
	$call( 'items nakon promjena', 'POST', '/v1/connections/asbis/items', array( 'skus' => array_column( array_slice( $products, 0, 30 ), 'sku' ) ) );
	$call( 'catalog nakon promjena', 'GET', '/v1/connections/asbis/catalog' );
	$call( 'pauza', 'POST', '/v1/connections/asbis/pause', array( 'paused' => true ) );
	$call( 'products dok je pauziran', 'GET', '/v1/connections/asbis/products' );
	$call( 'held dok je pauziran', 'GET', '/v1/connections/asbis/held' );
	$call( 'nastavak', 'POST', '/v1/connections/asbis/pause', array( 'paused' => false ) );
	$call( 'brisanje msan', 'DELETE', '/v1/connections/msan' );
	$call( 'brisanje nepostojećeg', 'DELETE', '/v1/connections/microline' );
	$call( 'site na kraju', 'GET', '/v1/site' );
	$call( 'site/keep krivo', 'POST', '/v1/site/keep', array( 'suppliers' => array( 'microline' ) ) );
	$call( 'site/keep', 'POST', '/v1/site/keep', array( 'suppliers' => array( 'asbis' ) ) );

	return $log;
}

/**
 * Synthetic products: SKUs in mixed case, leading zeros and digits (the paging order is the collation's),
 * every stock shape, a variable parent and its variations, images on a private host.
 *
 * @return list<array<string, mixed>>
 */
function cbc_p2_products( int $seed ): array {
	$skus   = array( 'A-001', 'a-002', 'A-003', 'b-010', 'B-011', '0123', '123', '0124', 'C-020', 'c-021', 'Ž-1', 'z-2', 'D 1', 'D-1', 'E.5', 'e_6', '9', '10', '010', 'F-100' );
	$cats   = array( '11', '12', '21', '99', '', '11', '21', '12' );
	$brands = array( 'Lenovo', 'HP', 'logitech', '', 'Dell' );
	$out    = array();

	foreach ( $skus as $i => $sku ) {
		$stock  = 0 === $i % 4 ? null : ( $i % 3 ) - 1;
		$avail  = null === $stock ? $i % 3 : null;
		$host   = 2 === $seed && 0 === $i % 2 ? 'https://b2b.msan.hr/img/' : 'https://img.example.com/p/';
		$images = 0 === $i % 5 ? array() : array( $host . $i . '.jpg', $host . $i . '-2.jpg', 'ftp://x/' . $i, $host . $i . '.jpg' );

		$content = array(
			'description' => 0 === $i % 6 ? '' : '<p>Opis ' . $sku . '</p>',
			'image'       => 1 === count( $images ) ? $images[0] : $images,
			'weight'      => 0 === $i % 3 ? null : ( $i / 4 ),
			'warranty'    => 24,
		);

		if ( 8 === $i ) {
			$content['cbc_variable'] = array( array( 'name' => 'Boja', 'options' => array( 'Crna', 'Bijela', 'Crna', '' ), 'taxonomy' => 'pa_boja' ) );
		}

		if ( 9 === $i ) {
			$content['cbc_parent'] = 'C-020';
			$content['cbc_attrs']  = array( 'Boja' => 'Crna', 'x' => array( 1 ) );
		}

		$out[] = array(
			'sku'          => $sku,
			'name'         => 'Proizvod ' . $sku . ( 2 === $seed ? ' M' : '' ),
			'brand'        => $brands[ $i % 5 ],
			'category'     => $cats[ $i % 8 ],
			'ean'          => 0 === $i % 2 ? '400638133393' . ( $i % 10 ) : '',
			'price'        => 10 + $i * 1.1,
			'retail_price' => 0 === $i % 3 ? 20.5 + $i : null,
			'stock'        => $stock,
			'availability' => $avail,
			'on_sale'      => 0 === $i % 7,
			'on_request'   => 0 === $i % 5,
			'content'      => $content,
		);
	}

	return $out;
}
