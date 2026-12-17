<?php
/**
 * The P3 scenario: the V1 connect flow for all five kinds of suppliers, on the original Hub and on the
 * local hub with the same fixtures. Returns the transcript: [label, answer] per step.
 *
 * Per supplier: wrong credentials, credentials → check and catalog jobs → connection, catalog, brands,
 * settings (all categories, suggested fields; the custom supplier maps its keys first) → jobs → products
 * pages, changes, items, the same credentials again. MSAN also serves its images through the hub.
 *
 * @param array{
 *   call: callable(string, string, ?array): array,
 *   image: callable(string): array,
 *   drain: callable(): array,
 *   input: array<string, array<string, mixed>>,
 *   settings?: callable(string, array): array,
 *   feeds: string
 * } $env
 */

function cbc_p3_scenario( array $env ): array {
	$log  = array();
	$call = static function ( string $label, string $method, string $path, ?array $body = null ) use ( &$log, $env ): array {
		$answer = $env['call']( $method, $path, $body );
		$log[]  = array( $label, $answer );

		return $answer;
	};
	$drain = static function ( string $label ) use ( &$log, $env ): void {
		$log[] = array( $label . ' (poslovi)', $env['drain']() );
	};
	$pages = static function ( string $label, string $path ) use ( $call ): array {
		$all   = array();
		$after = '';

		for ( $i = 1; $i <= 200; $i++ ) {
			$page  = $call( $label . ' #' . $i, 'GET', $path . ( str_contains( $path, '?' ) ? '&' : '?' ) . 'after=' . rawurlencode( $after ) );
			$all   = array_merge( $all, $page['items'] ?? array() );
			$after = (string) ( $page['next'] ?? '' );

			if ( '' === $after ) {
				break;
			}
		}

		return $all;
	};
	$ids = static function ( array $nodes ) use ( &$ids ): array {
		$out = array();

		// Store::tree() rows: [id, parent, name, products, available, …].
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && isset( $node[0] ) ) {
				$out[] = (string) $node[0];
			}
		}

		return $out;
	};
	$pick = static function ( array $keys, string $name ): string {
		foreach ( $keys as $key ) {
			if ( 0 === strcasecmp( $key, $name ) || preg_match( '~[/.@]' . preg_quote( $name, '~' ) . '$~i', $key ) ) {
				return $key;
			}
		}

		return '';
	};

	$call( 'popis dobavljača', 'GET', '/v1/suppliers' );

	foreach ( $env['input'] as $supplier => $input ) {
		$s = (string) ( $input['id'] ?? $supplier );

		if ( isset( $input['wrong'] ) ) {
			$call( "{$supplier}: krivi podaci", 'POST', '/v1/connections', array( 'supplier' => $s, 'credentials' => $input['wrong'] ) );
			$drain( "{$supplier}: krivi podaci" );
			$call( "{$supplier}: veza s krivim podacima", 'GET', "/v1/connections/{$s}" );
			$call( "{$supplier}: brisanje neuspjele veze", 'DELETE', "/v1/connections/{$s}" );
		}

		$call( "{$supplier}: povezivanje", 'POST', '/v1/connections', array( 'supplier' => $s, 'credentials' => $input['credentials'] ) );
		$drain( "{$supplier}: provjera" );
		$view = $call( "{$supplier}: veza", 'GET', "/v1/connections/{$s}" );

		// The custom supplier: the shop confirms which keys are which, then the catalog is read.
		if ( isset( $input['keys'] ) ) {
			$keys = (array) ( $view['connection']['probe']['keys'] ?? array() );
			$map  = array_map( static fn ( string $name ): string => '' === $name ? '' : $pick( $keys, $name ), $input['keys'] );

			$call( "{$supplier}: krivi ključ", 'POST', "/v1/connections/{$s}/keys", array( 'sku' => 'nema-tog-kljuca' ) + $map );
			$call( "{$supplier}: ključevi", 'POST', "/v1/connections/{$s}/keys", $map );
			$drain( "{$supplier}: katalog" );
			$call( "{$supplier}: veza nakon ključeva", 'GET', "/v1/connections/{$s}" );
		}

		$catalog = $call( "{$supplier}: katalog", 'GET', "/v1/connections/{$s}/catalog" );
		$call( "{$supplier}: brendovi", 'POST', "/v1/connections/{$s}/brands", array() );

		$categories = $ids( is_array( $catalog['categories'] ?? null ) ? $catalog['categories'] : array() );
		// Suppliers that read details per product (MICROLINE ItemData, ALSO datasheets) get a few filled categories.
		if ( isset( $input['categories'] ) ) {
			$filled     = array_values( array_filter( (array) ( $catalog['categories'] ?? array() ), static fn ( $row ): bool => is_array( $row ) && (int) ( $row[3] ?? 0 ) > 0 ) );
			$categories = array_map( static fn ( array $row ): string => (string) $row[0], array_slice( $filled, 0, (int) $input['categories'] ) );
		}
		$fields     = array();

		foreach ( (array) ( $catalog['fields'] ?? array() ) as $field ) {
			if ( array() !== (array) ( $field['target'] ?? '' ) && '' !== ( $field['target'] ?? '' ) ) {
				$fields[ $field['key'] ] = $field['target'];
			}
		}

		foreach ( (array) ( $input['fields'] ?? array() ) as $name => $target ) {
			$key = $pick( array_column( (array) ( $catalog['fields'] ?? array() ), 'key' ), $name );

			if ( '' !== $key ) {
				$fields[ $key ] = $target;
			}
		}

		// The same settings on both sides (2.1.0 suggests more targets on purpose, R15/R08b): the Hub's side
		// records what it saves, the local side saves exactly that (env settings), so what follows is comparable.
		if ( isset( $env['settings'] ) ) {
			$fields = ( $env['settings'] )( $supplier, $fields );
		}

		$call( "{$supplier}: postavke bez kategorija", 'POST', "/v1/connections/{$s}/settings", array( 'categories' => array(), 'fields' => $fields ) );
		$call( "{$supplier}: postavke", 'POST', "/v1/connections/{$s}/settings", array( 'categories' => $categories, 'fields' => $fields ) );
		// 2.1.1 (pilot-1): details per product (MICROLINE ItemData, ALSO datasheets) are read only for chosen
		// products the shop shows with this supplier's content (Product_Writer::content_skus()). The Hub read them
		// for the whole choice; the local side first gets those products in the shop (what its import does), so
		// the details are read and stored for them and compared with the Hub's below.
		if ( isset( $env['shop'], $input['categories'] ) ) {
			( $env['shop'] )( $s, $categories );
		}

		$drain( "{$supplier}: nakon postavki" );
		$after = $call( "{$supplier}: katalog nakon postavki", 'GET', "/v1/connections/{$s}/catalog" );

		$products = $pages( "{$supplier}: products", "/v1/connections/{$s}/products" );
		$call( "{$supplier}: changes", 'GET', "/v1/connections/{$s}/changes?since=" . (int) ( $after['as_of'] ?? 0 ) );
		$call( "{$supplier}: changes fit", 'GET', "/v1/connections/{$s}/changes?fit=1&since=" . ( (int) ( $after['as_of'] ?? 0 ) - 86400 ) );

		$skus   = array_column( array_slice( $products, 0, 5 ), 'sku' );
		$skus[] = '0123';
		$skus[] = '123';

		foreach ( $products as $product ) {
			if ( preg_match( '/^0\d+$/', (string) $product['sku'] ) ) {
				$skus[] = $product['sku'];
				$skus[] = ltrim( (string) $product['sku'], '0' );
				break;
			}
		}

		$call( "{$supplier}: items", 'POST', "/v1/connections/{$s}/items", array( 'skus' => $skus ) );

		if ( 'msan' === $supplier ) {
			foreach ( array( 'TST-0001' => 'TST-0001.jpg', 'TST-0002' => 'nije-slika.jpg', 'TST-0003' => 'nema.jpg', 'TST-0004' => 'TST-0001.jpg' ) as $sku => $file ) {
				$log[] = array( "msan: slika {$sku} {$file}", $env['image']( "/v1/connections/msan/image?sku={$sku}&url=" . rawurlencode( 'https://b2b.msan.hr/slike/' . $file ) ) );
			}
		}

		$call( "{$supplier}: isti podaci ponovno", 'POST', '/v1/connections', array( 'supplier' => $s, 'credentials' => $input['credentials'] ) );
		$drain( "{$supplier}: isti podaci ponovno" );
		$call( "{$supplier}: veza na kraju", 'GET', "/v1/connections/{$s}" );
	}

	$call( 'site na kraju', 'GET', '/v1/site' );

	return $log;
}
