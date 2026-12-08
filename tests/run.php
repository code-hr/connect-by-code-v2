<?php
/**
 * Step 2 checks, without extra dependencies:
 *
 *     wp eval-file wp-content/plugins/connect-by-code/tests/run.php
 *
 * Uses tests/fixtures/ (not in git); a missing fixture skips its checks. Writes only under
 * supplier ids starting with test- and removes them at the end.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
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

	$wpdb->query( 'DELETE FROM ' . Schema::feed() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'DELETE FROM ' . Schema::log() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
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
	$catalog = $temp( '<?xml version="1.0"?><ProductCatalog><Product><ProductCode>ZS-330RR (SUEDE)</ProductCode><Vendor>SIMAGIC</Vendor><ProductType>Gaming - Wheels</ProductType><ProductDescription>Rim</ProductDescription><Images><Image>https://e.com/1.jpg</Image></Images><AttrList><element Name="Boja" Value="Crna"/></AttrList></Product><Product><ProductCode>X</ProductCode><ProductDescription>X</ProductDescription><Images/><Image>https://e.com/x</Image></Product></ProductCatalog>' );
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
	$check( 'Rim' === ( $item['name'] ?? '' ) && 79.0 === (float) ( $item['cost'] ?? 0 ) && '6975472779676' === ( $item['ean'] ?? '' ) && array( 'Gaming', 'Wheels' ) === ( $item['category_path'] ?? null ) && array( 'Boja' => 'Crna' ) === ( $item['attributes'] ?? null ), 'ProductCode ↔ WIC spojeni u jedan redak', $item );
	$check( array( 'https://e.com/x' ) === ( $row( 'test-asbis', 'X' )['images'] ?? null ), 'prazan Images → zamjenska slika Image' );
	$check( ! array_key_exists( 'msrp', $item ) || null === $item['msrp'], 'ASBIS msrp_vat_included null: msrp se ne sprema', $item['msrp'] ?? null );

	$logged = (string) $wpdb->get_var( 'SELECT GROUP_CONCAT(event) FROM ' . Schema::log() . " WHERE supplier = 'test-asbis'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( str_contains( $logged, 'msrp_vat_unknown' ), 'nepoznat PDV u msrp zapisan u log', $logged );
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
