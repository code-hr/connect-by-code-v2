<?php
/**
 * Checks of steps 2–4, without extra dependencies:
 *
 *     wp eval-file wp-content/plugins/connect-by-code/tests/run.php
 *
 * Uses tests/fixtures/ (not in git); a missing fixture skips its checks. Writes only under
 * supplier ids starting with test- and shop categories named cbc-test / CBC test, and removes
 * them at the end.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Csv;
use ConnectByCode\Reader\Json;
use ConnectByCode\Reader\Xml;
use ConnectByCode\Support\Log;

defined( 'WP_CLI' ) || exit;

$cbc_dir    = dirname( __DIR__ ) . '/';
$cbc_fx     = $cbc_dir . 'tests/fixtures/';
$cbc_passed = 0;
$cbc_failed = 0;
$cbc_tmp    = array();

$check = static function ( bool $ok, string $label, $detail = '' ) use ( &$cbc_passed, &$cbc_failed ): void {
	if ( $ok ) {
		++$cbc_passed;
		WP_CLI::line( "  ok    {$label}" );
	} else {
		++$cbc_failed;
		WP_CLI::line( "  FAIL  {$label}" . ( '' !== $detail ? ' — ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) );
	}
};

$fixture = static function ( string $name ) use ( $cbc_fx ): ?string {
	if ( is_file( $cbc_fx . $name ) ) {
		return $cbc_fx . $name;
	}

	WP_CLI::line( "  skip  {$name} nije u tests/fixtures/" );

	return null;
};

$temp = static function ( string $content ) use ( &$cbc_tmp ): string {
	$file      = wp_tempnam( 'cbc-test' );
	$cbc_tmp[] = $file;
	file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $file;
};

$template = static function ( string $path, string $id ) use ( $cbc_dir ): Profile {
	$data       = json_decode( (string) file_get_contents( $cbc_dir . $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$data['id'] = $id;

	return Profiles::save( $data );
};

$rows = static function ( string $supplier ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::feed() . ' WHERE supplier = %s', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
};

$row = static function ( string $supplier, string $sku ): array {
	global $wpdb;

	return (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM ' . Schema::feed() . ' WHERE supplier = %s AND sku = %s', $supplier, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
};

$cleanup = static function (): void {
	global $wpdb;

	foreach ( array_keys( Profiles::all() ) as $id ) {
		if ( str_starts_with( (string) $id, 'test-' ) ) {
			Profiles::delete( (string) $id );
		}
	}

	foreach ( $wpdb->get_col( 'SELECT product_id FROM ' . Schema::links() . " WHERE supplier LIKE 'test-%'" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		wp_delete_post( (int) $id, true );
	}

	foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE 'CBC test %'" ) as $id ) {
		wp_delete_post( (int) $id, true );
	}

	$wpdb->query( 'DELETE FROM ' . Schema::links() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'DELETE FROM ' . Schema::feed() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'DELETE FROM ' . Schema::log() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	// Test categories and everything under them; chosen first, as deleting a parent moves its children up.
	$terms  = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
	$doomed = array();

	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		foreach ( array_merge( array( $term->term_id ), get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) as $id ) {
			if ( preg_match( '/^cbc[- ]test /', Rules::fold( (string) get_term_field( 'name', $id, 'product_cat' ) ) ) ) {
				$doomed[] = (int) $term->term_id;
				break;
			}
		}
	}

	foreach ( $doomed as $id ) {
		wp_delete_term( $id, 'product_cat' );
	}
};

$cleanup();

WP_CLI::line( 'Decimali' );

$dummy = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a' ) ) ) ) );
$norm  = new Normalizer( $dummy->sources[0], $dummy );

foreach ( array( '398,66' => 398.66, '1.234,56' => 1234.56, '1,234.56' => 1234.56, '1.234.567' => 1234567.0, '125.0' => 125.0, '€ 12,5' => 12.5, 'abc' => null ) as $in => $out ) {
	$check( $norm->decimal( (string) $in, 'cost' ) === $out, "auto {$in} → " . var_export( $out, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
}

$check( 1.234 === $norm->decimal( '1,234', 'cost' ) && 1 === ( $norm->ambiguous['cost']['count'] ?? 0 ), 'auto 1,234 je dvosmisleno: decimala + zapis' );

$comma = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'decimal' => 'comma', 'fields' => array( 'sku' => 'a' ) ) ) ) );
$check( 1234.0 === ( new Normalizer( $comma->sources[0], $comma ) )->decimal( '1.234' ), 'comma: 1.234 → 1234' );

WP_CLI::line( 'Maskiranje tajni' );

Log::secret( 'TajniToken99' );

$masked = Log::mask( 'GET https://b2b.example.com/x?USERNAME=kupac&PASSWORD=Lozinka1&_auth=abc123&page=2 i https://ivo:pass1@h.hr/ i TajniToken99' );
$check( ! str_contains( $masked, 'Lozinka1' ) && ! str_contains( $masked, 'abc123' ) && ! str_contains( $masked, 'pass1' ) && ! str_contains( $masked, 'TajniToken99' ) && str_contains( $masked, 'page=2' ), 'lozinke, tokeni i registrirane vrijednosti skriveni', $masked );

WP_CLI::line( 'Čitači' );

$muk = $fixture( 'muk.xml' );

if ( $muk ) {
	foreach ( ( new Xml() )->records( $muk, array( 'record' => '/podjetje/izdelki/izdelek' ) ) as $node ) {
		$check( 'BK650G2I/HR' === ( $node->values( 'izdelekID' )[0] ?? '' ), 'XML: prvi zapis, element' );
		$check( str_starts_with( $node->values( 'opis[@id=longDescription]' )[0] ?? '', 'Main Input Voltage' ), 'XML: opis[@id=longDescription], CDATA' );
		$check( 1 === count( $node->values( 'dodatneSlike/dodatnaSlika*' ) ), 'XML: numerirani elementi u listu' );
		$check( array( 'Fiscalization 2.0 Article' => 'G46.50.22' ) === $node->pairs( 'dodatneLastnosti/lastnost', '@naziv' ), 'XML: parovi lastnost[@naziv]' );
		break;
	}

	$check( '/podjetje/izdelki/izdelek' === ( new Xml() )->guess_record( $muk ), 'XML: pronalazi ponavljajući element' );
}

$check( '/r/p' === ( new Xml() )->guess_record( $temp( '<r a="1"><p k="1"><x>1</x><y>2</y></p><p k="2"><x>3</x><y>4</y></p></r>' ) ), 'XML: mali dokument, zapis s atributom' );

$broken = $temp( '<r><p><x>1</x></p><p><x>2</p></r>' );

try {
	foreach ( ( new Xml() )->records( $broken, array( 'record' => '/r/p' ) ) as $node ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
	}
	$check( false, 'XML: neispravan XML baca grešku' );
} catch ( \RuntimeException $e ) {
	$check( str_contains( $e->getMessage(), 'Neispravan XML' ), 'XML: neispravan XML baca grešku s retkom', $e->getMessage() );
}

$cp1250 = $temp( iconv( 'UTF-8', 'Windows-1250', "šifra;naziv;cijena\n1;Čaj od kamilice;1,50\n2;Šalica;\"3,20\"\n" ) );

[ $delimiter, $encoding ] = Csv::sniff( $cp1250 );
$check( ';' === $delimiter && 'Windows-1250' === $encoding, 'CSV: separator ; i kodiranje Windows-1250', array( $delimiter, $encoding ) );

$names = array();
foreach ( ( new Csv() )->records( $cp1250, array() ) as $node ) {
	$names[] = $node->values( 'naziv' )[0] ?? '';
}
$check( array( 'Čaj od kamilice', 'Šalica' ) === $names, 'CSV: vrijednosti pretvorene u UTF-8', $names );

$northwind = $fixture( 'northwind.csv' );
if ( $northwind ) {
	$check( ',' === Csv::sniff( $northwind )[0], 'CSV: separator , (northwind)' );
}

$dummyjson = $fixture( 'dummyjson.json' );
if ( $dummyjson ) {
	$check( 'products' === ( new Json() )->guess_record( $dummyjson ), 'JSON: pronalazi products u objektu' );
}

$fakestore = $fixture( 'fakestore.json' );
if ( $fakestore ) {
	$check( '' === ( new Json() )->guess_record( $fakestore ), 'JSON: popis na vrhu' );
}

$big       = wp_tempnam( 'cbc-test' );
$cbc_tmp[] = $big;
$handle    = fopen( $big, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
ftruncate( $handle, Json::MAX_BYTES + 1 );
fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

try {
	foreach ( ( new Json() )->records( $big, array() ) as $node ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
	}
	$check( false, 'JSON: preko 50 MB odbijen' );
} catch ( \RuntimeException $e ) {
	$check( str_contains( $e->getMessage(), '50 MB' ), 'JSON: preko 50 MB odbijen s jasnom porukom', $e->getMessage() );
}

WP_CLI::line( 'Zaliha kao tekst' );

$stock_profile = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a', 'stock' => 'q' ) ) ) ) );
$stock_norm    = new Normalizer( $stock_profile->sources[0], $stock_profile );

foreach ( array( '12' => 12, '>100' => 100, '&gt;50' => 50, '20+' => 20, '-1' => null, '-7' => 0, '<5' => null, 'Na upit' => null, '3,0' => 3 ) as $in => $out ) {
	$res = $stock_norm->normalize( new ConnectByCode\Reader\Array_Node( array( 'a' => 'x', 'q' => (string) $in ) ) );
	$check( $out === $res['stock'], "stock \"{$in}\" → " . var_export( $out, true ), $res['stock'] ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
}

$msrp_profile = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a', 'msrp' => 'm' ) ) ) ) );
$msrp_norm    = new Normalizer( $msrp_profile->sources[0], $msrp_profile );
$msrp_row     = $msrp_norm->normalize( new ConnectByCode\Reader\Array_Node( array( 'a' => 'x', 'm' => '125' ) ) );
$check( null === $msrp_row['msrp'] && $msrp_norm->msrp_vat_unknown, 'msrp bez msrp_vat_included: ne sprema se, javlja se' );

WP_CLI::line( 'Nevaljan UTF-8 u XML-u' );

$mixed  = $temp( '<?xml version="1.0" encoding="UTF-8"?><r><p><n>Čaj ok</n></p><p><n>' . iconv( 'UTF-8', 'Windows-1250', 'Šalica' ) . '</n></p></r>' );
$xml    = new Xml();
$names  = array();
foreach ( $xml->records( $mixed, array( 'record' => '/r/p' ) ) as $node ) {
	$names[] = $node->values( 'n' )[0] ?? '';
}
$check( array( 'Čaj ok', 'Šalica' ) === $names && $xml->converted, 'neispravni dijelovi ponovno pročitani kao Windows-1250, ispravni ostaju', $names );

WP_CLI::line( 'Detekcija' );

if ( $muk ) {
	$suggestion = ( new Detector() )->detect( $muk )['suggestion'];
	$expected   = array(
		'ean'         => 'bar',
		'name'        => 'izdelekIme',
		'description' => 'opis[@id=longDescription]',
		'brand'       => 'blagovnaZnamka',
		'cost'        => 'nabavnaCena',
		'msrp'        => 'PPC',
		'stock'       => 'zaloga',
		'images'      => array( 'slikaVelika', 'dodatneSlike/dodatnaSlika*' ),
		'attributes'  => array(
			'path'  => 'dodatneLastnosti/lastnost',
			'name'  => '@naziv',
			'value' => '.',
		),
	);
	$check( array_intersect_key( $suggestion, $expected ) == $expected, 'MUK: prijedlog mapiranja (sl. nazivi)', $suggestion ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
}

if ( $northwind ) {
	$suggestion = ( new Detector() )->detect( $northwind )['suggestion'];
	$check( 'unitsInStock' === ( $suggestion['stock'] ?? '' ) && 'unitPrice' === ( $suggestion['cost'] ?? '' ), 'CSV: prijedlog zaliha/cijena', $suggestion );
}

WP_CLI::line( 'Dohvat u staging (MUK)' );

if ( $muk ) {
	$profile = $template( 'profiles/muk.json', 'test-muk' );
	$first   = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $muk ) )[0];
	$check( 'ok' === $first['status'] && 644 === $first['new'], 'prvi dohvat: 644 novih', $first );

	$again = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $muk ) )[0];
	$check( 644 === $again['unchanged'] && 0 === $again['new'] + $again['content'] + $again['offer'], 'drugi dohvat: 644 nepromijenjenih', $again );

	$item = $row( 'test-muk', 'BK650G2I/HR' );
	$check( 125.0 === (float) $item['cost'] && 0 === $item['stock'] && false === $item['in_stock'] && 2 === count( $item['images'] ) && '731304792062' === $item['ean'], 'normalizirani redak: cijena, zaliha, slike, EAN', $item );
	$check( 339.0 === (float) $item['msrp'], 'MUK msrp_vat_included false: PPC kako jest', $item['msrp'] );
	$check( ! isset( $item['_sources'] ) || array( 'feed' ) === $item['_sources'], 'redak pamti izvor (_sources)' );

	// Guard: the first 30 records only.
	$xml   = (string) file_get_contents( $muk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$parts = explode( '</izdelek>', $xml );
	$cut   = $temp( implode( '</izdelek>', array_slice( $parts, 0, 30 ) ) . '</izdelek></izdelki></podjetje>' );
	$drop  = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $cut ) )[0];
	$state = Profiles::state( 'test-muk' );
	$check( 'failed' === $drop['status'] && 'count_drop' === $state['sources']['feed']['blocked'], 'pad 644 → 30: zaustavljeno i blokirano', $drop );
	$check( 644 === $rows( 'test-muk' ), 'pad: nijedan redak nije obrisan' );

	$empty = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $temp( '<podjetje><izdelki></izdelki></podjetje>' ) ) )[0];
	$check( 'failed' === $empty['status'] && 644 === $rows( 'test-muk' ), 'prazan feed: zaustavljeno, redci ostaju', $empty );

	$back = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $muk ) )[0];
	$check( 'ok' === $back['status'] && '' === Profiles::state( 'test-muk' )['sources']['feed']['blocked'], 'oporavak feeda skida blokadu', $back );

	$skip = ( new Fetcher() )->run( Profiles::get( 'test-muk' ), '', false )[0];
	$check( 'skipped' === $skip['status'], 'min_interval poštovan bez --force', $skip );
}

WP_CLI::line( 'Spajanje dvaju izvora (Microline, ASBIS)' );

$ml_catalog = $fixture( 'microline-catalog.xml' );
$ml_prices  = $fixture( 'microline-price-full.xml' );

if ( $ml_catalog && $ml_prices ) {
	$profile = $template( 'profiles/microline.json', 'test-microline' );
	$results = ( new Fetcher() )->run(
		$profile,
		'',
		true,
		array(
			'catalog' => $ml_catalog,
			'prices'  => $ml_prices,
		)
	);
	global $wpdb;
	$check( 5755 === $results[0]['new'] && 19 === $results[1]['new'], 'katalog 5755 + 19 kitova samo u cjeniku', $results );

	$item = $row( 'test-microline', 'acr-dq.brdex.008' );
	$check( 'Acer' === ( $item['brand'] ?? '' ) && array( 'Računala' ) === ( $item['category_path'] ?? null ) && 1108.31 === ( $item['cost'] ?? null ) && str_starts_with( $item['images'][0] ?? '', 'http://www.microline.hr/' ), 'brend i grupa iz cjenika, relativna slika + bazni URL', $item );
	$kit = $row( 'test-microline', 'cen-innova-3k-2ebm#kit' );
	$check( array() !== $kit, 'kit ima vlastiti ključ (#kit)' );
	$check( $profile->creatable( $item ) && ! $profile->creatable( $kit ), 'require_sources: redak samo iz cjenika ostaje, ali se ne kreira', $kit['_sources'] ?? null );

	$late = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-microline' AND data LIKE '%\"in_stock\":true%' AND data LIKE '%\"stock\":0%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 0 === $late, 'Microline: "Nije na putu" / "Po narudžbi" nikad in_stock', $late );

	$unknown = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-microline' AND data LIKE '%\"stock\":null%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 118 === $unknown, 'quantityAvailable -1 → stock null (118)', $unknown );
}

$as_prices = $fixture( 'asbis-PriceAvail.xml' );

if ( $as_prices ) {
	// The catalog (48 MB) is measured with wp cbc fetch; here the price list joins a two-product catalog.
	$catalog = $temp( '<?xml version="1.0"?><ProductCatalog><Product><ProductCode>ZS-330RR (SUEDE)</ProductCode><Vendor>SIMAGIC</Vendor><ProductCategory>Igre</ProductCategory><ProductType>Gaming - Wheels</ProductType><ProductDescription>Rim</ProductDescription><Images><Image>https://e.com/1.jpg</Image></Images><AttrList><element Name="Boja" Value="Crna"/></AttrList></Product><Product><ProductCode>X</ProductCode><ProductDescription>X</ProductDescription><Images/><Image>https://e.com/x</Image></Product></ProductCatalog>' );
	$profile = $template( 'profiles/asbis.json', 'test-asbis' );
	( new Fetcher() )->run(
		$profile,
		'',
		true,
		array(
			'catalog' => $catalog,
			'prices'  => $as_prices,
		)
	);

	$item = $row( 'test-asbis', 'ZS-330RR (SUEDE)' );
	$check( 'Rim' === ( $item['name'] ?? '' ) && 79.0 === (float) ( $item['cost'] ?? 0 ) && '6975472779676' === ( $item['ean'] ?? '' ) && array( 'Igre', 'Gaming', 'Wheels' ) === ( $item['category_path'] ?? null ) && array( 'Boja' => 'Crna' ) === ( $item['attributes'] ?? null ), 'ProductCode ↔ WIC spojeni u jedan redak', $item );
	$check( array( 'https://e.com/x' ) === ( $row( 'test-asbis', 'X' )['images'] ?? null ), 'prazan Images → zamjenska slika Image' );
	$check( 87.92 === (float) ( $item['msrp'] ?? 0 ), 'ASBIS msrp_vat_included true: 109,90 / 1,25', $item['msrp'] ?? null );
}

WP_CLI::line( 'Javni JSON/CSV feedovi' );

foreach ( array( 'fakestore' => 20, 'dummyjson' => 194, 'yeatru' => 675, 'northwind' => 77 ) as $name => $count ) {
	$file = $fixture( 'northwind' === $name ? 'northwind.csv' : "{$name}.json" );

	if ( ! $file ) {
		continue;
	}

	$profile = $template( "tests/profiles/{$name}.json", "test-{$name}" );
	$result  = ( new Fetcher() )->run( $profile, '', true, array( 'feed' => $file ) )[0];
	$check( 'ok' === $result['status'] && $count === $result['new'], "{$name}: {$count} novih", $result );
}

$item = $row( 'test-dummyjson', 'BEA-ESS-ESS-001' );
if ( $item ) {
	$check( isset( $item['attributes']['width'] ) && true === $item['in_stock'] && 99 === $item['stock'], 'dummyjson: atributi iz objekta, in_stock iz teksta' );
}

$item = $row( 'test-yeatru', 'YCS-ACC-001' );
if ( $item ) {
	$check( array( 'Beauty & Personal Care', 'Hair Accessories' ) === $item['category_path'], 'yeatru: dvije razine kategorije iz dva polja' );
}

WP_CLI::line( 'Cijena' );

$margin_profile = Profile::from_array(
	array(
		'id'             => 'test-x',
		'default_margin' => 0.2,
		'sources'        => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a' ) ) ),
	)
);
$tax_option     = get_option( 'woocommerce_prices_include_tax' );

$margin_rules   = Rules::for( $margin_profile, false, false );

update_option( 'woocommerce_prices_include_tax', 'no' );
$check( 150.0 === Pricing::price( 125.0, $margin_rules, array() ), 'bez PDV-a: 125 × 1,2 = 150' );
$check( 11.01 === Pricing::price( 9.175, $margin_rules, array() ), 'zaokruživanje: 9,175 × 1,2 = 11,01' );
$check( null === Pricing::price( 0.0, $margin_rules, array() ) && null === Pricing::price( null, $margin_rules, array() ), 'cost 0 ili bez cijene: nema cijene' );

update_option( 'woocommerce_prices_include_tax', 'yes' );
$check( round( 125 * 1.2 * ( 1 + Pricing::vat() / 100 ), 2 ) === Pricing::price( 125.0, $margin_rules, array() ), 'cijene s PDV-om: × (1 + PDV)', Pricing::price( 125.0, $margin_rules, array() ) );
update_option( 'woocommerce_prices_include_tax', $tax_option );

$check( null === Pricing::price( 125.0, Rules::for( $dummy, false, false ), array() ), 'bez default_margin: nema cijene' );

WP_CLI::line( 'Primjena u WooCommerce (korak 3)' );

if ( $muk ) {
	// Other suppliers' products may already be in the shop: the checks look only at what test-apply
	// itself links, and measure counts before and after instead of assuming absolute numbers.
	global $wpdb;

	$muk_xml = (string) file_get_contents( $muk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$subset  = static function ( int $n ) use ( $muk_xml, $temp ): string {
		return $temp( implode( '</izdelek>', array_slice( explode( '</izdelek>', $muk_xml ), 0, $n ) ) . '</izdelek></izdelki></podjetje>' );
	};
	$product = static function ( string $supplier, string $sku ): ?WC_Product {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM ' . Schema::links() . ' WHERE supplier = %s AND sku = %s', $supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return $id ? wc_get_product( $id ) : null;
	};
	$linked  = static fn( string $supplier ): array => $wpdb->get_col( $wpdb->prepare( 'SELECT sku FROM ' . Schema::links() . ' WHERE supplier = %s', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$tag     = static fn( string $chunk, string $name ): string => preg_match( "#<{$name}>(.*?)</{$name}>#s", $chunk, $m ) ? trim( $m[1] ) : '';
	$zero    = static fn( array $r ): bool => 0 === $r['created'] + $r['linked'] + $r['offer'] + $r['content'] + $r['gone'] + $r['failed'] + $r['categorized'] + $r['repriced'] + $r['terms_created'] + ( $r['skipped']['manual'] ?? 0 );
	$file30  = $subset( 30 );
	$chunks  = array_slice( explode( '</izdelek>', $muk_xml ), 0, 30 );
	$costed  = static fn( string $chunk ): bool => (float) $tag( $chunk, 'nabavnaCena' ) > 0;
	$create  = count( array_filter( $chunks, $costed ) );

	$data       = json_decode( (string) file_get_contents( $cbc_dir . 'profiles/muk.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$data['id'] = 'test-apply';
	$profile    = Profiles::save( $data );
	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $file30 ) );

	$none = ( new Applier() )->run( $profile );
	$check( 0 === $none['created'] && $create === ( $none['skipped']['no_margin'] ?? 0 ), "bez marže: ništa se ne kreira, {$create} preskočeno (no_margin)", $none );

	$data['default_margin'] = 0.2;
	$profile                = Profiles::save( $data );

	$first  = ( new Applier() )->run( $profile );
	$shared = $first['skipped']['other_supplier'] ?? 0;
	$check( $create === $first['created'] + $shared && 30 - $create === ( $first['skipped']['no_cost'] ?? 0 ) && $first['done'], "prvi apply: kreirano + tuđi dobavljač = {$create} (tuđih {$shared}), ostali bez cijene", $first );

	$mine = $linked( 'test-apply' );
	$check( count( $mine ) === $first['created'], 'veze: točno onoliko koliko je kreirano' );

	// The first linked record with a price is the one the next checks change.
	$pick = '';
	foreach ( $chunks as $chunk ) {
		if ( in_array( $tag( $chunk, 'izdelekID' ), $mine, true ) ) {
			$pick = $chunk;
			break;
		}
	}

	$sku   = $tag( $pick, 'izdelekID' );
	$name  = $tag( $pick, 'izdelekIme' );
	$stock = (int) $tag( $pick, 'zaloga' );
	$item  = $product( 'test-apply', $sku );
	$check( $item && (string) round( (float) $tag( $pick, 'nabavnaCena' ) * 1.2, 2 ) === $item->get_regular_price() && $name === $item->get_name() && $tag( $pick, 'bar' ) === $item->get_global_unique_id() && $stock === $item->get_stock_quantity() && ( $stock > 0 ? 'instock' : 'outofstock' ) === $item->get_stock_status(), "proizvod {$sku}: cijena cost × 1,2, naziv, GTIN, zaliha", $item ? $item->get_data() : null );
	$check( $item && count( array_unique( preg_match_all( '#<lastnost naziv="([^"]+)"#', $pick, $m ) ? $m[1] : array() ) ) === count( $item->get_attributes() ), 'proizvod: atributi' );

	$check( $zero( ( new Applier() )->run( $profile ) ), 'drugi apply: 0 promjena (idempotentno)' );

	// Offer-only change: one cost in staging.
	$feed_row        = $wpdb->get_row( $wpdb->prepare( 'SELECT id, data FROM ' . Schema::feed() . " WHERE supplier = 'test-apply' AND sku = %s", $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$changed         = json_decode( $feed_row['data'], true );
	$changed['cost'] = 100;
	[ $ch, $oh ]     = Staging::hashes( $changed );
	$wpdb->update( Schema::feed(), array( 'data' => Staging::encode( $changed ), 'content_hash' => $ch, 'offer_hash' => $oh ), array( 'id' => $feed_row['id'] ) );
	$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2000-01-01 00:00:00' ), array( 'ID' => $item->get_id() ) );
	clean_post_cache( $item->get_id() );

	$offer = ( new Applier() )->run( $profile );
	$after = wc_get_product( $item->get_id() );
	$check( 1 === $offer['offer'] && 0 === $offer['content'] + $offer['created'], 'izmjena jedne cijene: točno 1 ažuriranje', $offer );
	$check( '120' === $after->get_price() && '2000-01-01 00:00:00' === get_post_field( 'post_modified_gmt', $item->get_id() ), 'brzi put: cijena 120, bez save() (post_modified isti)' );
	$check( 120.0 === (float) $wpdb->get_var( $wpdb->prepare( "SELECT min_price FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $item->get_id() ) ), 'lookup tablica ažurirana' );
	$check( $name === $after->get_name(), 'promjena ponude ne dira sadržaj' );

	// Content change.
	$changed['name'] = $name . ' novi';
	[ $ch, $oh ]     = Staging::hashes( $changed );
	$wpdb->update( Schema::feed(), array( 'data' => Staging::encode( $changed ), 'content_hash' => $ch, 'offer_hash' => $oh ), array( 'id' => $feed_row['id'] ) );
	$content = ( new Applier() )->run( $profile );
	$check( 1 === $content['content'] && 0 === $content['offer'] && $name . ' novi' === wc_get_product( $item->get_id() )->get_name() && '120' === wc_get_product( $item->get_id() )->get_price(), 'promjena sadržaja: naziv preko WC_Product, cijena ista', $content );

	// Left the feed: the last 5 of 30 (above the 50 % guard). Only what test-apply linked can go.
	$tail     = array_values( array_filter( array_map( static fn( $c ) => $tag( $c, 'izdelekID' ), array_slice( $chunks, 25, 5 ) ), static fn( $s ) => in_array( $s, $mine, true ) ) );
	$in_stock = '';
	foreach ( array_slice( $chunks, 25, 5 ) as $chunk ) {
		if ( in_array( $tag( $chunk, 'izdelekID' ), $tail, true ) && (int) $tag( $chunk, 'zaloga' ) > 0 ) {
			$in_stock = $tag( $chunk, 'izdelekID' );
		}
	}

	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $subset( 25 ) ) );
	$gone = ( new Applier() )->run( $profile );
	$lost = '' !== $in_stock ? $product( 'test-apply', $in_stock ) : null;
	$check( count( $tail ) === $gone['gone'] && ( '' === $in_stock || ( 0 === $lost->get_stock_quantity() && 'outofstock' === $lost->get_stock_status() && 'publish' === $lost->get_status() ) ), 'nestalo iz feeda: zaliha 0, nema na zalihi, proizvod ostaje', $gone );
	$check( $zero( ( new Applier() )->run( $profile ) ), 'nestali: drugi apply ništa ne radi' );

	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $file30 ) );
	$back = ( new Applier() )->run( $profile );
	$lost = '' !== $in_stock ? $product( 'test-apply', $in_stock ) : null;
	$check( count( $tail ) === $back['offer'] && ( '' === $in_stock || ( $lost->get_stock_quantity() > 0 && 'instock' === $lost->get_stock_status() ) ), 'povratak u feed: zaliha vraćena', $back );

	// Guard: a blocked source stops apply and changes nothing.
	$links_before = count( $linked( 'test-apply' ) );
	$price_before = wc_get_product( $item->get_id() )->get_price();
	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $subset( 5 ) ) );
	$blocked = ( new Applier() )->run( $profile );
	$check( '' !== $blocked['error'] && count( $linked( 'test-apply' ) ) === $links_before && wc_get_product( $item->get_id() )->get_price() === $price_before, 'blokiran izvor (pad 30 → 5): apply odbijen, ništa se ne mijenja', $blocked['error'] );

	// adopt_existing on SKUs only the test uses, so no real product can be touched.
	$own = new WC_Product_Simple();
	$own->set_name( 'CBC test vlastiti proizvod' );
	$own->set_sku( 'CBC-TEST-ADOPT-1' );
	$own->set_regular_price( '1' );
	$own_id = $own->save();

	$adopt       = $data;
	$adopt['id'] = 'test-adopt';
	$profile     = Profiles::save( $adopt );
	$pair        = $temp( '<podjetje><izdelki><izdelek><izdelekID>CBC-TEST-ADOPT-1</izdelekID><izdelekIme>CBC test adopt 1</izdelekIme><kategorija>cbc-test Adopt</kategorija><nabavnaCena>10.0</nabavnaCena><zaloga>3</zaloga></izdelek><izdelek><izdelekID>CBC-TEST-ADOPT-2</izdelekID><izdelekIme>CBC test adopt 2</izdelekIme><kategorija>cbc-test Adopt</kategorija><nabavnaCena>20.0</nabavnaCena><zaloga>1</zaloga></izdelek></izdelki></podjetje>' );
	( new Fetcher() )->run( $profile, '', true, array( 'feed' => $pair ) );

	$off = ( new Applier() )->run( $profile );
	$check( 1 === ( $off['skipped']['exists'] ?? 0 ) && 1 === $off['created'] && '1' === wc_get_product( $own_id )->get_regular_price(), 'adopt_existing isključen: postojeći se preskače i ne dira', $off );

	$adopt['adopt_existing'] = true;
	$profile                 = Profiles::save( $adopt );
	$on                      = ( new Applier() )->run( $profile );
	$own                     = wc_get_product( $own_id );
	$check( 1 === $on['linked'] && '12' === $own->get_regular_price() && 3 === $own->get_stock_quantity() && 'CBC test vlastiti proizvod' === $own->get_name(), 'adopt_existing uključen: povezan, cijena 10 × 1,2, zaliha, naziv ostaje', array( $on, $own->get_regular_price() ) );
	$check( $zero( ( new Applier() )->run( $profile ) ), 'preuzeti: drugi apply 0 promjena' );

	// Mirror on: our product gets the category, the adopted one keeps its own.
	$own_cats = wp_get_object_terms( $own_id, 'product_cat', array( 'fields' => 'ids' ) );
	$adopt_r  = Rules::for( $profile );
	$adopt_r->set_unmapped( 'mirror' );
	$adopt_r->save();

	$mirror = ( new Applier() )->run( $profile );
	$theirs = wp_get_object_terms( $product( 'test-adopt', 'CBC-TEST-ADOPT-2' )->get_id(), 'product_cat' );
	$check( 1 === $mirror['categorized'] && $own_cats === wp_get_object_terms( $own_id, 'product_cat', array( 'fields' => 'ids' ) ) && 'cbc-test Adopt' === ( $theirs[0]->name ?? '' ), 'preuzeti proizvod: kategorije netaknute; vlastiti dobiva kategoriju', $mirror );
}

WP_CLI::line( 'Kategorije i marže (korak 4)' );

$rp   = Profile::from_array( array( 'id' => 'test-rules', 'default_margin' => 0.2, 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a' ) ) ) ) );
$all  = Rules::for( $rp, true, true );
$lap  = array( 'cbc-test Računala', 'Laptopi' );
$game = array( 'cbc-test Računala', 'Laptopi', 'Gaming' );

$all->set_category( array( 'cbc-test Računala' ), array( 'margin' => 0.3 ) );
$all->set_category( $game, array( 'margin' => 0.5 ) );
$all->set_brand( 'CbcBrandA', 0.4 );
$all->set_sku( 'CBC-CAT-3', 0.1 );

$check( array( 'margin' => 0.1, 'level' => 'sku' ) === $all->margin( 'CBC-CAT-3', 'CbcBrandA', $lap ), 'prioritet: artikl > brend' );
$check( array( 'margin' => 0.4, 'level' => 'brand' ) === $all->margin( 'X', 'cbcbranda', $game ), 'prioritet: brend > kategorija (naziv brenda bez razlike u slovima)' );
$check( array( 'margin' => 0.5, 'level' => 'category' ) === $all->margin( 'X', 'B', array( 'CBC-TEST racunala', 'laptopi', 'GAMING' ) ), 'kategorija: vlastita marža djeteta, putanja bez dijakritika/velikih slova' );
$check( array( 'margin' => 0.3, 'level' => 'category' ) === $all->margin( 'X', 'B', $lap ), 'nasljeđivanje: Laptopi bez marže uzima maržu roditelja' );
$check( array( 'margin' => 0.2, 'level' => 'default' ) === $all->margin( 'X', 'B', array( 'cbc-test Mreža' ) ), 'bez pravila: default_margin' );

$plain       = Rules::for( $rp, false, false );
$plain->data = $all->data;
$brand       = Rules::for( $rp, true, false );
$brand->data = $all->data;
$check( 0.3 === $plain->margin( 'CBC-CAT-3', 'CbcBrandA', $lap )['margin'] && 0.4 === $brand->margin( 'CBC-CAT-3', 'CbcBrandA', $lap )['margin'], 'licenca: bez razina brend/artikl vrijedi kategorija; s brendom bez artikla vrijedi brend' );

$all->set_category( array( 'cbc-test Računala' ), array( 'term' => 101 ) );
$inherited = $all->category( $game );
$all->set_category( $lap, array( 'term' => 202 ) );
$check( 101 === $inherited['term'] && Rules::key( array( 'cbc-test Računala' ) ) === $inherited['term_from'] && 202 === $all->category( $game )['term'], 'preslikavanje: dijete nasljeđuje, najdulji prefiks pobjeđuje' );

$hash = $all->hash();
$all->remember_mirror( 'x', 1 );
$same = $hash === $all->hash();
$all->set_category( $game, array( 'margin' => 0.6 ) );
$check( $same && $hash !== $all->hash(), 'hash pravila: mijenja ga marža, ne memorija mirror-a' );

// Apply: a small feed with categories only the test uses.
$cat_feed = static function ( array $items ) use ( $temp ): string {
	$xml = '';

	foreach ( $items as [ $sku, $cat, $cost ] ) {
		$xml .= "<p><sku>{$sku}</sku><name>CBC test {$sku}</name><brand>CbcBrandB</brand><cat>{$cat}</cat><cost>{$cost}</cost><stock>5</stock></p>";
	}

	return $temp( "<r>{$xml}</r>" );
};
$items    = array(
	array( 'CBC-CAT-1', 'cbc-test Računala > Laptopi', 100 ),
	array( 'CBC-CAT-2', 'cbc-test Računala > Laptopi > Gaming', 200 ),
	array( 'CBC-CAT-3', 'cbc-test Računala > Monitori', 50 ),
	array( 'CBC-CAT-4', 'cbc-test Mreža', 10 ),
	array( 'CBC-CAT-5', '', 20 ),
);
$cat_data = array(
	'id'             => 'test-cat',
	'default_margin' => 0.2,
	'sources'        => array(
		array(
			'id'        => 'feed',
			'transport' => 'file',
			'format'    => 'xml',
			'record'    => '/r/p',
			'decimal'   => 'dot',
			'fields'    => array(
				'sku'           => 'sku',
				'name'          => 'name',
				'brand'         => 'brand',
				'cost'          => 'cost',
				'stock'         => 'stock',
				'category_path' => array( 'path' => 'cat', 'split' => ' > ' ),
			),
		),
	),
);

global $wpdb;

$cat_profile = Profiles::save( $cat_data );
( new Fetcher() )->run( $cat_profile, '', true, array( 'feed' => $cat_feed( $items ) ) );

$racunala = (int) wp_insert_term( 'CBC-TEST Racunala', 'product_cat' )['term_id'];
$default  = (int) get_option( 'default_product_cat' );
$rules    = static fn(): Rules => Rules::for( Profiles::get( 'test-cat' ), false, false );
$run      = static fn( bool $force = false ): array => ( new Applier() )->run( Profiles::get( 'test-cat' ), 0, $force, Rules::for( Profiles::get( 'test-cat' ), false, false ) );
$cat_link = static fn( string $sku ): array => (array) $wpdb->get_row( $wpdb->prepare( 'SELECT product_id, price, term_id, owner FROM ' . Schema::links() . " WHERE supplier = 'test-cat' AND sku = %s", $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$cats     = static function ( string $sku ) use ( $cat_link ): array {
	$ids = array_map( 'intval', wp_get_object_terms( (int) $cat_link( $sku )['product_id'], 'product_cat', array( 'fields' => 'ids' ) ) );
	sort( $ids );

	return $ids;
};
$price    = static fn( string $sku ): float => (float) get_post_meta( (int) $cat_link( $sku )['product_id'], '_regular_price', true );
$nothing  = static fn( array $r ): bool => 0 === $r['created'] + $r['offer'] + $r['categorized'] + $r['repriced'] + $r['terms_created'] + ( $r['skipped']['manual'] ?? 0 );

$r = $run();
$check( 5 === $r['created'] && 0 === $r['terms_created'] && array( $default ) === $cats( 'CBC-CAT-2' ) && 0 === (int) $cat_link( 'CBC-CAT-2' )['term_id'], 'unmapped skip (zadano): proizvodi bez kategorije plugina', $r );

$set = $rules();
$set->set_unmapped( 'mirror' );
$set->save();

$r      = $run();
$gaming = (int) $cat_link( 'CBC-CAT-2' )['term_id'];
$laptop = (int) get_term( $gaming, 'product_cat' )->parent;
$check( 4 === $r['terms_created'] && 4 === $r['categorized'] && 0 === $r['repriced'], 'mirror: 4 nove kategorije (Računala postoji), 4 proizvoda kategorizirana', $r );
$check( 'Gaming' === get_term( $gaming )->name && $racunala === (int) get_term( $laptop )->parent && array( $gaming ) === $cats( 'CBC-CAT-2' ), 'mirror: hijerarhija pod postojećom "CBC-TEST Racunala" (bez duplikata), zadana kategorija maknuta' );
$check( array( $default ) === $cats( 'CBC-CAT-5' ), 'proizvod bez putanje ostaje u zadanoj kategoriji' );
$check( $nothing( $run() ), 'mirror: drugi apply 0 promjena' );

$target = (int) wp_insert_term( 'CBC test Ciljna', 'product_cat' )['term_id'];
$set    = $rules();
$set->set_category( $lap, array( 'term' => $target ) );
$set->save();

$monitor = $cats( 'CBC-CAT-3' );
$r       = $run();
$check( 2 === $r['categorized'] && array( $target ) === $cats( 'CBC-CAT-1' ) && array( $target ) === $cats( 'CBC-CAT-2' ) && $monitor === $cats( 'CBC-CAT-3' ), 'preslikavanje Laptopi → Ciljna: Laptopi i Gaming (dijete) premješteni, ostali ne', $r );

$manual_cat = (int) wp_insert_term( 'CBC test Ručna', 'product_cat' )['term_id'];
wp_set_object_terms( (int) $cat_link( 'CBC-CAT-1' )['product_id'], array( $manual_cat ), 'product_cat', true );

$set = $rules();
$set->set_category( $lap, array( 'term' => null ) );
$set->save();

$r        = $run();
$expected = array( $laptop, $manual_cat );
sort( $expected );
$check( 2 === $r['categorized'] && $expected === $cats( 'CBC-CAT-1' ) && array( $gaming ) === $cats( 'CBC-CAT-2' ), 'ručno dodana kategorija ostaje; plugin mijenja samo svoju', $cats( 'CBC-CAT-1' ) );

// Margin of one branch: only that branch, through the fast path.
foreach ( array( 1, 2, 3, 4, 5 ) as $n ) {
	$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2000-01-01 00:00:00' ), array( 'ID' => (int) $cat_link( "CBC-CAT-{$n}" )['product_id'] ) );
	clean_post_cache( (int) $cat_link( "CBC-CAT-{$n}" )['product_id'] );
}

$set = $rules();
$set->set_category( array( 'cbc-test Računala', 'Monitori' ), array( 'margin' => 0.3 ) );
$set->save();

$r        = $run();
$modified = $wpdb->get_col( 'SELECT DISTINCT p.post_modified_gmt FROM ' . Schema::links() . " l JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.supplier = 'test-cat'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$check( 1 === $r['repriced'] && 65.0 === $price( 'CBC-CAT-3' ) && 120.0 === $price( 'CBC-CAT-1' ) && 240.0 === $price( 'CBC-CAT-2' ) && 12.0 === $price( 'CBC-CAT-4' ), 'marža Monitori 0.3: preračunat samo taj proizvod (50 → 65)', $r );
$check( array( '2000-01-01 00:00:00' ) === $modified, 'preračun bez save() (post_modified isti)', $modified );
$check( $nothing( $run() ), 'nakon preračuna: drugi apply 0 promjena' );

$set = $rules();
$set->set_default( 0.25 );
$set->save();

$r = $run();
$check( 4 === $r['repriced'] && 125.0 === $price( 'CBC-CAT-1' ) && 65.0 === $price( 'CBC-CAT-3' ) && 0.25 === $rules()->default_margin(), 'default_margin u pravilima: preračunati svi bez vlastite marže (4)', $r );

// A price changed by hand is kept, and --force overwrites it.
update_post_meta( (int) $cat_link( 'CBC-CAT-4' )['product_id'], '_regular_price', '99' );

$set = $rules();
$set->set_default( 0.3 );
$set->save();

$r = $run();
$check( 1 === ( $r['skipped']['manual'] ?? 0 ) && 3 === $r['repriced'] && 99.0 === $price( 'CBC-CAT-4' ) && 26.0 === $price( 'CBC-CAT-5' ), 'ručna cijena preskočena (manual), ostali preračunati', $r );
$check( $nothing( $run() ), 'nakon manual: drugi apply 0 promjena' );

$r = $run( true );
$check( 1 === $r['overwritten'] && 1 === $r['repriced'] && 13.0 === $price( 'CBC-CAT-4' ), '--force: ručna cijena prepisana (10 × 1,3 = 13)', $r );
$check( $nothing( $run() ), 'nakon --force: drugi apply 0 promjena' );

// A new product gets its category when it is created.
$items[] = array( 'CBC-CAT-6', 'cbc-test Mreža', 30 );
( new Fetcher() )->run( $cat_profile, '', true, array( 'feed' => $cat_feed( $items ) ) );

$r = $run();
$check( 1 === $r['created'] && 0 === $r['categorized'] && (int) $cat_link( 'CBC-CAT-4' )['term_id'] === (int) $cat_link( 'CBC-CAT-6' )['term_id'] && array( (int) $cat_link( 'CBC-CAT-6' )['term_id'] ) === $cats( 'CBC-CAT-6' ), 'novi proizvod dobiva kategoriju pri kreiranju', $r );

// Migration v3 on the test's own links.
$wpdb->query( 'UPDATE ' . Schema::links() . " SET price = NULL, owner = 0 WHERE supplier = 'test-cat'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
Schema::migrate_to_3();
$check( 39.0 === (float) $cat_link( 'CBC-CAT-6' )['price'] && 13.0 === (float) $cat_link( 'CBC-CAT-4' )['price'] && 1 === (int) $cat_link( 'CBC-CAT-1' )['owner'], 'migracija v3: price iz _regular_price, owner iz _cbc_supplier' );

WP_CLI::line( 'Greške dohvata i tajne u logu' );

$secret = Profiles::save(
	array(
		'id'      => 'test-secret',
		'vars'    => array( 'token' => array( 'secret' => true ) ),
		'sources' => array(
			array(
				'id'     => 'feed',
				'url'    => 'https://127.0.0.1/feed.xml?token={token}',
				'fields' => array( 'sku' => 'id' ),
			),
		),
	),
	array( 'token' => 'S3cr3tValue' )
);

$fail = ( new Fetcher() )->run( $secret, '', true )[0];

global $wpdb;
$logged = (string) $wpdb->get_var( 'SELECT GROUP_CONCAT(message) FROM ' . Schema::log() . " WHERE supplier = 'test-secret'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$check( 'failed' === $fail['status'] && '' !== $logged, 'lokalna adresa odbijena (SSRF) i zapisana', $fail );
$check( ! str_contains( $logged . $fail['message'], 'S3cr3tValue' ), 'token nije u logu ni u poruci', $logged );

$stored = get_option( 'cbc_profile_vars' );
$check( ! str_contains( (string) wp_json_encode( $stored ), 'S3cr3tValue' ), 'varijable spremljene šifrirano' );

$cleanup();

foreach ( $cbc_tmp as $file ) {
	wp_delete_file( $file );
}

WP_CLI::line( '' );

if ( $cbc_failed ) {
	WP_CLI::error( "{$cbc_failed} neuspješnih, {$cbc_passed} uspješnih provjera." );
}

WP_CLI::success( "Sve provjere prošle ({$cbc_passed})." );
