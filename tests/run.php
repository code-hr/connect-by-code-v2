<?php
/**
 * Checks of steps 2–6, without extra dependencies:
 *
 *     wp eval-file wp-content/plugins/connect-by-code/tests/run.php
 *
 * Uses tests/fixtures/ (not in git) only to read and stage feeds; a missing fixture skips its
 * checks. Whatever reaches the shop uses the tests' own data: skus starting with CBC-TEST and EANs
 * from GS1 prefix 2. Writes only under supplier ids starting with test- and shop categories named
 * cbc-test / CBC test, removes them at the end, and checks that the real suppliers' products and
 * links are exactly as before. A thrown error ends with a summary too.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Csv;
use ConnectByCode\Reader\Json;
use ConnectByCode\Reader\Xml;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

require_once __DIR__ . '/private-dir.php';
cbc_test_private_dir();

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

// Test EANs come from GS1 prefix 2 (restricted circulation, never on a real product): base + check digit.
$cbc_ean = static function ( string $base ): string {
	$full = str_pad( $base, 13, '0', STR_PAD_LEFT );
	for ( $i = 0, $sum = 0; $i < 13; $i++ ) {
		$sum += (int) $full[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
	}

	return $base . ( ( 10 - $sum % 10 ) % 10 );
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

require_once __DIR__ . '/recent-guard.php';

// The shop's own tax entry and price markup (Postavke → Cijene) never count in these checks: for this
// process only, taxes off and no markup, unless a check sets $cbc_tax (filters, nothing is written).
$cbc_tax = array(
	'calc'    => 'no',
	'include' => 'no',
);
add_filter( 'pre_option_woocommerce_calc_taxes', static function () use ( &$cbc_tax ) {
	return $cbc_tax['calc'];
} );
add_filter( 'pre_option_woocommerce_prices_include_tax', static function () use ( &$cbc_tax ) {
	return $cbc_tax['include'];
} );
add_filter( 'option_' . ConnectByCode\Support\Settings::OPTION, static fn( $value ) => array_merge( is_array( $value ) ? $value : array(), array( 'tax_markup' => false ) ) );
add_filter(
	'woocommerce_find_rates',
	static fn( $rates, $args ) => '' === (string) ( $args['tax_class'] ?? '' ) ? array( 990001 => array( 'rate' => 25, 'label' => 'CBC test', 'shipping' => 'yes', 'compound' => 'no' ) ) : $rates,
	10,
	2
);

$cleanup = static function (): void {
	global $wpdb;

	require_once __DIR__ . '/admin-harness.php';

	foreach ( array_keys( Profiles::all() ) as $id ) {
		if ( str_starts_with( (string) $id, 'test-' ) ) {
			cbc_test_forget_calls( (string) $id );
			Profiles::delete( (string) $id );
		}
	}

	// Only products a test supplier created and no other supplier offers: never a real supplier's product.
	foreach ( $wpdb->get_col( 'SELECT product_id FROM ' . Schema::links() . " WHERE supplier LIKE 'test-%' AND owner = 1 AND product_id NOT IN ( SELECT product_id FROM " . Schema::links() . " WHERE supplier NOT LIKE 'test-%' )" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		wp_delete_post( (int) $id, true );
	}

	foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE 'CBC test %'" ) as $id ) {
		wp_delete_post( (int) $id, true );
	}

	$wpdb->query( 'DELETE FROM ' . Schema::links() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'DELETE FROM ' . Schema::feed() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'DELETE FROM ' . Schema::log() . " WHERE supplier LIKE 'test-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	// Scheduled and finished cycles of test suppliers (Action Scheduler keeps a history).
	foreach ( $wpdb->get_col( "SELECT action_id FROM {$wpdb->prefix}actionscheduler_actions WHERE hook IN ('cbc_cycle', 'cbc_withdraw') AND args LIKE '[\"test-%'" ) as $action ) {
		ActionScheduler::store()->delete_action( (int) $action );
	}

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

// What the shop's real suppliers have: the suite must leave it exactly as it found it.
$real_state = static function (): array {
	global $wpdb;

	$rows = $wpdb->get_results( 'SELECT supplier, product_id, winner, owner, cost, stock, price FROM ' . Schema::links() . " WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$count = array_count_values( array_column( $rows, 'supplier' ) );

	ksort( $count );

	return array(
		'products' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ),
		'links'    => $count,
		'hash'     => md5( serialize( $rows ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	);
};

// A fatal error (not a Throwable: memory, time) still ends with a summary and cleanup.
$cbc_done = false;
register_shutdown_function(
	static function () use ( &$cbc_done, &$cbc_passed, &$cbc_failed, $cleanup ): void {
		if ( $cbc_done ) {
			return;
		}

		$error = error_get_last();
		fwrite( STDERR, sprintf( "FATAL: testovi prekinuti%s. Prošlo %d, palo %d. Čišćenje testnih podataka...\n", $error ? ': ' . $error['message'] . ' (' . $error['file'] . ':' . $error['line'] . ')' : '', $cbc_passed, $cbc_failed ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$cleanup();
	}
);

$cleanup();

$real_before = $real_state();

try {
	WP_CLI::line( 'Decimali' );

	$dummy = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a' ) ) ) ) );
	$norm  = new Normalizer( $dummy->sources[0], $dummy );

	foreach ( array( '398,66' => 398.66, '1.234,56' => 1234.56, '1,234.56' => 1234.56, '1.234.567' => 1234567.0, '125.0' => 125.0, '€ 12,5' => 12.5, 'abc' => null ) as $in => $out ) {
		$check( $norm->decimal( (string) $in, 'cost' ) === $out, "auto {$in} → " . var_export( $out, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
	}

	$check( 1.234 === $norm->decimal( '1,234', 'cost' ) && 1 === ( $norm->ambiguous['cost']['count'] ?? 0 ), 'auto 1,234 je dvosmisleno: decimala + zapis' );

	$comma = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'decimal' => 'comma', 'fields' => array( 'sku' => 'a' ) ) ) ) );
	$check( 1234.0 === ( new Normalizer( $comma->sources[0], $comma ) )->decimal( '1.234' ), 'comma: 1.234 → 1234' );

	WP_CLI::line( 'Čisti tekst' );

	foreach (
		array(
			'USB CM 3.1Gen2 <> USB CM, 1m'                 => 'USB CM 3.1Gen2 &lt;&gt; USB CM, 1m',
			'struja <8 A, napon >5 V'                       => 'struja &lt;8 A, napon &gt;5 V',
			'<b>Adapter</b>  <script>alert(1)</script>65W' => 'Adapter 65W',
			'<scr<script>ipt>alert(1)</script>'             => '&lt;scr',
			'Kabel <!-- x --> 2 m & više'                   => 'Kabel 2 m & više',
		) as $in => $out
	) {
		$check( $out === Normalizer::plain( $in ) && $out === Normalizer::plain( Normalizer::plain( $in ) ), "čisti tekst: {$in}", Normalizer::plain( $in ) );
	}

	WP_CLI::line( 'Maskiranje tajni' );

	Log::secret( 'TajniToken99' );

	$masked = Log::mask( 'GET https://b2b.example.com/x?USERNAME=kupac&PASSWORD=Lozinka1&_auth=abc123&page=2 i https://ivo:pass1@h.hr/ i TajniToken99' );
	$check( ! str_contains( $masked, 'Lozinka1' ) && ! str_contains( $masked, 'abc123' ) && ! str_contains( $masked, 'pass1' ) && ! str_contains( $masked, 'TajniToken99' ) && str_contains( $masked, 'page=2' ), 'lozinke, tokeni i registrirane vrijednosti skriveni', $masked );

	WP_CLI::line( 'Prijelaz s V1' );

	// The V1 plugin's settings (its defaults: Settings::DEFAULTS of 0.5.23) share the option: V2 starts from its own.
	$v1_settings = array( 'role' => 'administrator', 'create_new' => true, 'product_status' => 'publish', 'skip_no_stock' => true, 'out_of_stock' => 'draft', 'missing' => 'draft', 'excluded' => 'delete', 'paused' => 'draft', 'margin' => 15.0, 'vat' => 25.0, 'ean_rule' => 'cheapest', 'catalog_every' => 43200, 'offers_every' => 7200, 'erase' => false );
	$check( Schema::v1_settings( $v1_settings ) && ! Schema::v1_settings( ConnectByCode\Support\Settings::all() ) && ! Schema::v1_settings( array() ) && ! Schema::v1_settings( false ), 'postavke V1 (marža u postotku, delete) se prepoznaju i ne čitaju; postavke V2 i prazne ne' );

	// The V1 tasks go with migrate_to_1 (V1 arguments, hooks without a V2 handler). Run inside a
	// transaction that is rolled back: the shop's own tasks and settings are never changed.
	global $wpdb;
	$v1_tasks = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook IN ('cbc_sync','cbc_restock') AND status = 'pending' AND args LIKE '%cbc-test-v1%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( 'START TRANSACTION' );
	try {
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'cbc_sync', array( 'cbc-test-v1' => 1 ), 'connect-by-code' );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'cbc_restock', array( 'supplier' => 'cbc-test-v1', 'after' => '' ), 'connect-by-code' );
		$v1_before = $v1_tasks();
		$v1_method = new ReflectionMethod( Schema::class, 'migrate_to_1' );
		$v1_method->setAccessible( true );
		$v1_method->invoke( null );
		$v1_after = $v1_tasks();
	} finally {
		$wpdb->query( 'ROLLBACK' );
		wp_cache_flush();
	}
	$check( 2 === $v1_before && 0 === $v1_after && 0 === $v1_tasks(), 'zaostali zadaci V1 (cbc_sync, cbc_restock s argumentima V1) uklanjaju se pri prijelazu; transakcija vraćena' );

	WP_CLI::line( 'Čitači' );

	$muk = $fixture( 'muk.xml' );

	if ( $muk ) {
		foreach ( ( new Xml() )->records( $muk, array( 'record' => '/podjetje/izdelki/izdelek' ) ) as $node ) {
			$check( 'BK650G2I/HR' === ( $node->values( 'izdelekID' )[0] ?? '' ), 'XML: prvi zapis, element' );
			$check( str_starts_with( $node->values( 'opis[@id=longDescription]' )[0] ?? '', 'Main Input Voltage' ), 'XML: opis[@id=longDescription], CDATA' );
			$check( 1 === count( $node->values( 'dodatneSlike/dodatnaSlika*' ) ), 'XML: numerirani elementi u listu' );
			$check( array( 'Fiscalization 2.0 Article' => array( 'G46.50.22' ) ) === $node->pairs( 'dodatneLastnosti/lastnost', '@naziv' ), 'XML: parovi lastnost[@naziv]' );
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
		$check( str_contains( $e->getMessage(), 'Neispravan' ) && str_contains( $e->getMessage(), 'XML' ), 'XML: neispravan XML baca grešku', $e->getMessage() );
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

	// JSON is read as a stream: records one by one, from a cursor on, a cut file is an error.
	$items = array();

	for ( $i = 1; $i <= 3000; $i++ ) {
		$items[] = array( 'sku' => sprintf( '%05d', $i ), 'ean' => 'BIG', 'name' => "Č\"a\\j / \u{0161} {$i}" );
	}

	$items[2999]['samo_zadnji'] = 'da';
	$raw                        = str_replace( '"BIG"', '12345678901234567890', (string) wp_json_encode( array( 'meta' => array( 'x' => array( array( 'a' => 1 ) ) ), 'data' => array( 'items' => $items ), 'after' => array( 'q' => ']' ) ), JSON_UNESCAPED_UNICODE ) );
	$stream                    = $temp( $raw );
	$json                       = new Json();
	$seen                       = array();
	$cursors                    = array();

	foreach ( $json->records( $stream, array( 'record' => 'data/items' ) ) as $cursor => $node ) {
		$seen[]    = $node->values( 'sku' )[0] . '|' . $node->values( 'ean' )[0] . '|' . $node->values( 'name' )[0] . '|' . ( $node->values( 'samo_zadnji' )[0] ?? '' );
		$cursors[] = $cursor;
	}

	$check( 'data/items' === $json->guess_record( $stream ), 'JSON: pronalazi ugniježđeni popis bez učitavanja datoteke' );
	$check( 3000 === count( $seen ) && '00001|12345678901234567890|Č"a\\j / š 1|' === $seen[0] && str_ends_with( $seen[2999], '|da' ), 'JSON: svi zapisi, vodeće nule, veliki broj kao tekst, escape, ključ samo u zadnjem', array( count( $seen ), $seen[0], end( $seen ) ) );

	$rest = array();
	foreach ( $json->records( $stream, array( 'record' => 'data/items' ), $cursors[1499] ) as $node ) {
		$rest[] = $node->values( 'sku' )[0];
	}
	$check( 1500 === count( $rest ) && '01501' === $rest[0], 'JSON: nastavak od kursora bez ponovnog čitanja početka', array( count( $rest ), $rest[0] ?? '' ) );

	$cut = $temp( substr( $raw, 0, -3 ) );

	try {
		foreach ( $json->records( $cut, array( 'record' => 'data/items' ) ) as $node ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
		$check( false, 'JSON: prekinuta datoteka baca grešku' );
	} catch ( \RuntimeException $e ) {
		$check( str_contains( $e->getMessage(), 'nepotpun JSON' ), 'JSON: prekinuta datoteka baca grešku', $e->getMessage() );
	}

	WP_CLI::line( 'Zaliha kao tekst' );

	$stock_profile = Profile::from_array( array( 'id' => 'test-x', 'sources' => array( array( 'id' => 's', 'transport' => 'file', 'fields' => array( 'sku' => 'a', 'stock' => 'q' ) ) ) ) );
	$stock_norm    = new Normalizer( $stock_profile->sources[0], $stock_profile );

	// 8.7.4: a negative without a rule is unknown (never sold), no longer 0.
	foreach ( array( '12' => 12, '>100' => 100, '&gt;50' => 50, '20+' => 20, '-1' => null, '-7' => null, '<5' => null, 'Na upit' => null, '3,0' => 3 ) as $in => $out ) {
		$res = $stock_norm->normalize( new ConnectByCode\Reader\Array_Node( array( 'a' => 'x', 'q' => (string) $in ) ) );
		$check( $out === $res['stock'] && ( null === $out ? 'unknown' === $res['stock_status'] && false === $res['in_stock'] : null === $res['stock_status'] ), "stock \"{$in}\" → " . var_export( $out, true ) . ( null === $out ? ' (nepoznato, nije na zalihi)' : '' ), $res ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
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
			'short_description' => 'opis[@id=shortDescription]',
			'brand'       => 'blagovnaZnamka',
			'cost'        => 'nabavnaCena',
			'stock'       => 'zaloga',
			'image'       => 'slikaVelika',
			'gallery'     => array( 'dodatneSlike/dodatnaSlika*' ),
			'attributes'  => array(
				'path'  => 'dodatneLastnosti/lastnost',
				'name'  => '@naziv',
				'value' => '.',
			),
		);
		$check( array_intersect_key( $suggestion, $expected ) == $expected && 'PPC' === ( $suggestion['msrp'] ?? '' ), 'MUK: prijedlog mapiranja (sl. nazivi; kratki opis, PPC kao preporučena cijena od 8.8.6)', $suggestion ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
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
		$check( 125.0 === (float) $item['cost'] && 0 === $item['stock'] && false === $item['in_stock'] && str_starts_with( (string) ( $item['image'] ?? '' ), 'https://' ) && 1 === count( $item['gallery'] ?? array() ) && '731304792062' === $item['ean'], 'normalizirani redak: cijena, zaliha, slika i galerija, EAN', $item );
		$check( array( 'Desktops' ) === ( $row( 'test-muk', '90PF0631-M009C0' )['category_path'] ?? null ) && array() === ( $item['category_path'] ?? array() ), 'MUK: kategorija u jednoj razini, artikl bez nje bez putanje', $row( 'test-muk', '90PF0631-M009C0' )['category_path'] ?? null );
		$check( ! isset( $item['msrp'] ) && '' !== ( $item['description'] ?? '' ) && isset( $item['short_description'] ), 'MUK: bez preporučene cijene; dugi i kratki opis svaki u svom polju', $item );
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

		// A local file is not a call to the supplier; a real call within min_interval is.
		$muk_profile = Profiles::get( 'test-muk' );
		\ConnectByCode\Source\Recent::mark( \ConnectByCode\Source\Recent::key( $muk_profile->sources[0], $muk_profile ), new \ConnectByCode\Source\Fetched( 'ok' ), time() );
		$skip = ( new Fetcher() )->run( $muk_profile, '', false )[0];
		$check( 'skipped' === $skip['status'], 'min_interval poštovan bez --force', $skip );
	}

	$also = $fixture( 'also-catalog.xml' );

	if ( $also ) {
		( new Fetcher() )->run( $template( 'profiles/also.json', 'test-also' ), '', true, array( 'catalog' => $also ) );
		$check( array( 'Mreža', 'Usmjerivači', 'Poslovni' ) === ( $row( 'test-also', 'ALS-00001' )['category_path'] ?? null ), 'ALSO: kategorija iz WEB_NadGrupa + WEB_Grupa + WEB_Podgrupa', $row( 'test-also', 'ALS-00001' )['category_path'] ?? null );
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
		$check( 'Acer' === ( $item['brand'] ?? '' ) && array( 'Računala', 'Serija All in One' ) === ( $item['category_path'] ?? null ) && 1108.31 === ( $item['cost'] ?? null ) && str_starts_with( (string) ( $item['image'] ?? '' ), 'http://www.microline.hr/' ), 'brend, grupa i podtip iz cjenika (dvije razine), relativna slika + bazni URL izvora (url_base)', $item );
		$kit = $row( 'test-microline', 'cen-innova-3k-2ebm#kit' );
		$check( array() !== $kit, 'kit ima vlastiti ključ (#kit)' );
		$check( $profile->creatable( $item ) && ! $profile->creatable( $kit ), 'require_sources: redak samo iz cjenika ostaje, ali se ne kreira', $kit['_sources'] ?? null );

		$late = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-microline' AND data LIKE '%\"in_stock\":true%' AND data LIKE '%\"stock\":0%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$check( 0 === $late, 'Microline: "Nije na putu" / "Po narudžbi" nikad in_stock', $late );

		// 8.7.4: the template's rule "< 0 → Nema na zalihi" makes every negative (-1 too) a quantity of 0.
		$unknown = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-microline' AND data LIKE '%\"stock\":null%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$minus   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-microline' AND data LIKE '%\"stock\":0,%' AND data LIKE '%\"stock_raw\":\"-1\"%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$check( 0 === $unknown && 118 === $minus, 'quantityAvailable -1 → 0 po pravilu predloška (118), nijedna nepoznata', array( $unknown, $minus ) );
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
		$check( 'https://e.com/x' === ( $row( 'test-asbis', 'X' )['image'] ?? null ) && ! isset( $row( 'test-asbis', 'X' )['gallery'] ) && array( 'https://e.com/1.jpg' ) === ( $item['gallery'] ?? null ), 'Image je slika proizvoda, Images galerija (svaki ključ jedno polje)' );
		$check( ! isset( $item['msrp'] ), 'ASBIS: bez preporučene cijene (nije polje mapiranja)', $item['msrp'] ?? null );
	}

	$staged_only = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::links() . " WHERE supplier IN ( 'test-muk', 'test-microline', 'test-asbis' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 0 === $staged_only, 'podaci iz fixtura samo u stagingu: ništa nije povezano sa shopom', $staged_only );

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
	$margin_rules = Rules::for( $margin_profile, false, false );

	$check( 150.0 === Pricing::price( 125.0, $margin_rules, array() ), 'bez PDV-a: 125 × 1,2 = 150' );
	$check( 11.01 === Pricing::price( 9.175, $margin_rules, array() ), 'zaokruživanje: 9,175 × 1,2 = 11,01' );
	$check( null === Pricing::price( 0.0, $margin_rules, array() ) && null === Pricing::price( null, $margin_rules, array() ), 'cost 0 ili bez cijene: nema cijene' );

	$cbc_tax = array(
		'calc'    => 'yes',
		'include' => 'yes',
	);
	$check( 187.5 === Pricing::price( 125.0, $margin_rules, array() ), 'cijene s PDV-om (osnovna stopa 25 %): 125 × 1,2 × 1,25 = 187,5', Pricing::price( 125.0, $margin_rules, array() ) );
	$cbc_tax = array(
		'calc'    => 'no',
		'include' => 'no',
	);

	$check( null === Pricing::price( 125.0, Rules::for( $dummy, false, false ), array() ), 'bez default_margin: nema cijene' );

	WP_CLI::line( 'Primjena u WooCommerce (korak 3)' );

	// Step 3 checks are about one supplier: sharing stays off even though the data is the tests' own.
	$solo = static function ( Profile $profile ): array {
		$applier          = new Applier();
		$applier->sharing = false;

		return $applier->run( $profile );
	};

	{
		// A feed in MUK's format with the tests' own skus and EANs: 30 records, the last 4 without a cost.
		global $wpdb;

		$muk_xml = '<?xml version="1.0" encoding="UTF-8"?><podjetje><izdelki>';
		for ( $n = 1; $n <= 30; $n++ ) {
			$muk_xml .= sprintf( '<izdelek><izdelekID>CBC-TEST-MUK-%1$02d</izdelekID><bar>%2$s</bar><izdelekIme>CBC test MUK %1$02d</izdelekIme><opis id="longDescription"><![CDATA[<p>Opis %1$02d</p>]]></opis><blagovnaZnamka id="1">CBC test brend</blagovnaZnamka><kategorija id="1">cbc-test MUK</kategorija><nabavnaCena>%3$s</nabavnaCena><PPC>%4$s</PPC><zaloga>%5$d</zaloga><dodatneLastnosti><lastnost naziv="Boja">Crna</lastnost><lastnost naziv="Masa">%6$d g</lastnost></dodatneLastnosti></izdelek>', $n, $cbc_ean( sprintf( '2990001000%02d', $n ) ), $n <= 26 ? sprintf( '%d.50', 10 + $n ) : '0', sprintf( '%d.00', 20 + $n ), 0 === $n % 4 ? 0 : $n, 10 * $n );
		}
		$muk_xml .= '</izdelki></podjetje>';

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
		// The supplier's own product rules (the defaults these checks count with), so the shop's global
		// rules (e.g. skip new products without stock) do not change the counts; deleted with the supplier.
		ConnectByCode\Support\Settings::save_custom( 'test-apply', true, array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ) );
		( new Fetcher() )->run( $profile, '', true, array( 'feed' => $file30 ) );

		$none = $solo( $profile );
		$check( 0 === $none['created'] && $create === ( $none['skipped']['no_margin'] ?? 0 ), "bez marže: ništa se ne kreira, {$create} preskočeno (no_margin)", $none );

		$data['default_margin'] = 0.2;
		$profile                = Profiles::save( $data );

		$first = $solo( $profile );
		$check( 26 === $create && $create === $first['created'] && 30 - $create === ( $first['skipped']['no_cost'] ?? 0 ) && $first['done'], "prvi apply: kreirano {$create}, ostali bez cijene", $first );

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

		$check( $zero( $solo( $profile ) ), 'drugi apply: 0 promjena (idempotentno)' );

		// Offer-only change: one cost in staging.
		$feed_row        = $wpdb->get_row( $wpdb->prepare( 'SELECT id, data FROM ' . Schema::feed() . " WHERE supplier = 'test-apply' AND sku = %s", $sku ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$changed         = json_decode( $feed_row['data'], true );
		$changed['cost'] = 100;
		[ $ch, $oh ]     = Staging::hashes( $changed );
		$wpdb->update( Schema::feed(), array( 'data' => Staging::encode( $changed ), 'content_hash' => $ch, 'offer_hash' => $oh ), array( 'id' => $feed_row['id'] ) );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2000-01-01 00:00:00' ), array( 'ID' => $item->get_id() ) );
		clean_post_cache( $item->get_id() );

		$offer = $solo( $profile );
		$after = wc_get_product( $item->get_id() );
		$check( 1 === $offer['offer'] && 0 === $offer['content'] + $offer['created'], 'izmjena jedne cijene: točno 1 ažuriranje', $offer );
		$check( '120' === $after->get_price() && '2000-01-01 00:00:00' === get_post_field( 'post_modified_gmt', $item->get_id() ), 'brzi put: cijena 120, bez save() (post_modified isti)' );
		$check( 120.0 === (float) $wpdb->get_var( $wpdb->prepare( "SELECT min_price FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $item->get_id() ) ), 'lookup tablica ažurirana' );
		$check( $name === $after->get_name(), 'promjena ponude ne dira sadržaj' );

		// Content change.
		$changed['name'] = $name . ' novi';
		[ $ch, $oh ]     = Staging::hashes( $changed );
		$wpdb->update( Schema::feed(), array( 'data' => Staging::encode( $changed ), 'content_hash' => $ch, 'offer_hash' => $oh ), array( 'id' => $feed_row['id'] ) );
		$content = $solo( $profile );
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
		$gone = $solo( $profile );
		$lost = '' !== $in_stock ? $product( 'test-apply', $in_stock ) : null;
		$check( count( $tail ) === $gone['gone'] && ( '' === $in_stock || ( 0 === $lost->get_stock_quantity() && 'outofstock' === $lost->get_stock_status() && 'publish' === $lost->get_status() ) ), 'nestalo iz feeda: zaliha 0, nema na zalihi, proizvod ostaje', $gone );
		$check( $zero( $solo( $profile ) ), 'nestali: drugi apply ništa ne radi' );

		( new Fetcher() )->run( $profile, '', true, array( 'feed' => $file30 ) );
		$back = $solo( $profile );
		$lost = '' !== $in_stock ? $product( 'test-apply', $in_stock ) : null;
		$check( count( $tail ) === $back['offer'] && ( '' === $in_stock || ( $lost->get_stock_quantity() > 0 && 'instock' === $lost->get_stock_status() ) ), 'povratak u feed: zaliha vraćena', $back );

		// Guard: a dropped catalog is not read (its rows stay, Staging journal); apply runs, the catalog held: nothing leaves, nothing changes.
		$links_before = count( $linked( 'test-apply' ) );
		$price_before = wc_get_product( $item->get_id() )->get_price();
		( new Fetcher() )->run( $profile, '', true, array( 'feed' => $subset( 5 ) ) );
		$blocked = $solo( $profile );
		$check( '' === $blocked['error'] && 0 === $blocked['gone'] && count( $linked( 'test-apply' ) ) === $links_before && wc_get_product( $item->get_id() )->get_price() === $price_before, 'blokiran izvor (pad 30 → 5): zadnji valjani podaci ostaju, ništa se ne povlači ni mijenja', $blocked );

		// Linking the shop's own products (Settings adopt) on SKUs only the test uses, so no real product can be touched.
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

		// "Ne mijenjaj" for this supplier, whatever the shop's global rule is.
		ConnectByCode\Support\Settings::save_custom( 'test-adopt', true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ), array( 'adopt' => 'none' ) ) );
		$off = $solo( $profile );
		$check( 1 === ( $off['skipped']['exists'] ?? 0 ) && 1 === $off['created'] && '1' === wc_get_product( $own_id )->get_regular_price(), 'povezivanje isključeno (Ne mijenjaj): postojeći se preskače i ne dira', $off );

		// The rule alone is not enough after the first import: linking waits for the shop's confirmation.
		ConnectByCode\Support\Settings::save_custom( 'test-adopt', true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ), array( 'adopt' => 'offer' ) ) );
		$wait = $solo( $profile );
		$check( 1 === ( $wait['skipped']['adopt_pending'] ?? 0 ) && '1' === wc_get_product( $own_id )->get_regular_price(), 'povezivanje uključeno bez potvrde: čeka (adopt_pending), proizvod netaknut', $wait );
		ConnectByCode\Support\Settings::adopt( 'test-adopt', 'offer' );
		$on                      = $solo( $profile );
		$own                     = wc_get_product( $own_id );
		$check( 1 === $on['linked'] && '12' === $own->get_regular_price() && 3 === $own->get_stock_quantity() && 'CBC test vlastiti proizvod' === $own->get_name(), 'povezivanje potvrđeno (cijena i zaliha): povezan, cijena 10 × 1,2, zaliha, naziv ostaje', array( $on, $own->get_regular_price() ) );
		$check( $zero( $solo( $profile ) ), 'preuzeti: drugi apply 0 promjena' );

		// Mirror on: our product gets the category, the adopted one keeps its own.
		$own_cats = wp_get_object_terms( $own_id, 'product_cat', array( 'fields' => 'ids' ) );
		$adopt_r  = Rules::for( $profile );
		$adopt_r->set_unmapped( 'mirror' );
		$adopt_r->save();

		$mirror = $solo( $profile );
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

	// Categories left out of the import: a parent covers its branch; nothing is deleted.
	$off = $rules();
	$off->set_excluded( array( $lap ) );
	$check( $off->excluded( $game ) && $off->excluded( array( 'CBC-TEST racunala', 'LAPTOPI' ) ) && ! $off->excluded( array( 'cbc-test Računala', 'Monitori' ) ) && ! $off->excluded( array() ), 'isključena kategorija: vrijedi za cijelu granu, bez razlike u slovima; bez putanje nikad' );
	$off->save();
	$stock   = static fn( string $sku ): string => ( $p = wc_get_product( (int) $cat_link( $sku )['product_id'] ) ) ? $p->get_status() . '/' . $p->get_stock_quantity() . '/' . $p->get_stock_status() : '-';
	$items[] = array( 'CBC-CAT-7', 'cbc-test Računala > Laptopi', 40 );
	( new Fetcher() )->run( $cat_profile, '', true, array( 'feed' => $cat_feed( $items ) ) );

	$r = $run();
	$check( 2 === $r['gone'] && 1 === ( $r['skipped']['excluded'] ?? 0 ) && 0 === $r['created'] && 'publish/0/outofstock' === $stock( 'CBC-CAT-1' ) && 'publish/0/outofstock' === $stock( 'CBC-CAT-2' ) && 'publish/5/instock' === $stock( 'CBC-CAT-3' ) && empty( $cat_link( 'CBC-CAT-7' ) ), 'isključeni Laptopi: Laptopi i Gaming nema na zalihi (ne brišu se), novi iz grane preskočen', $r );
	$check( 0 === $run()['gone'], 'isključeni: drugi apply 0 promjena' );

	$off = $rules();
	$off->set_excluded( array() );
	$off->save();
	$r = $run();
	$check( 1 === $r['created'] && 'publish/5/instock' === $stock( 'CBC-CAT-1' ) && 'publish/5/instock' === $stock( 'CBC-CAT-2' ), 'ponovno označeni: zaliha vraćena, novi proizvod kreiran', $r );

	// Deleted with "keep" and added again, with a deeper category path and one product less (Microline).
	$hand_product = static function ( string $title, string $owner ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $title );
		$product->set_sku( 'CBC-TEST-' . strtoupper( substr( md5( $title ), 0, 8 ) ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();

		if ( '' !== $owner ) {
			update_post_meta( $product->get_id(), '_cbc_supplier', $owner );
		}

		return $product->get_id();
	};
	$hand    = $hand_product( 'CBC test ručno dodan', '' );
	$foreign = $hand_product( 'CBC test drugog dobavljača', 'test-drugi' );
	$p4      = (int) $cat_link( 'CBC-CAT-4' )['product_id'];
	$p1      = (int) $cat_link( 'CBC-CAT-1' )['product_id'];

	Withdrawal::start( 'test-cat', 'keep' );
	for ( $i = 0; $i < 20 && isset( Withdrawal::pending()['test-cat'] ); $i++ ) {
		Withdrawal::handle( 'test-cat' );
	}
	$check( ! $cat_link( 'CBC-CAT-1' ) && 'publish' === get_post_status( $p1 ) && 'instock' === wc_get_product( $p4 )->get_stock_status(), 'obrisan uz "ostavi proizvode": veze nema, proizvodi ostaju kakvi jesu' );

	$again    = array_values( array_filter( $items, static fn( $i ) => 'CBC-CAT-4' !== $i[0] ) );
	$again[0] = array( 'CBC-CAT-1', 'cbc-test Računala > Laptopi > Ultrabook', 100 );
	$cat_profile = Profiles::save( $cat_data );
	$set         = $rules();
	$set->set_unmapped( 'mirror' );
	$set->save();
	( new Fetcher() )->run( $cat_profile, '', true, array( 'feed' => $cat_feed( $again ) ) );

	$offer       = new Applier();
	$offer->mode = 'offer';
	$r           = $offer->run( Profiles::get( 'test-cat' ), 0, false, $rules() );
	$ultra       = (int) $cat_link( 'CBC-CAT-1' )['term_id'];
	$expected    = array( $ultra, $manual_cat );
	sort( $expected );
	$check( 'Ultrabook' === get_term( $ultra )->name && $laptop === (int) get_term( $ultra )->parent && $expected === $cats( 'CBC-CAT-1' ), 'ponovno dodan: proizvod u novoj podkategoriji, ne i u nadređenoj koju je plugin stvorio; ručna kategorija ostaje', $cats( 'CBC-CAT-1' ) );
	$check( count( $again ) === $r['linked'] && count( $again ) === $r['content'] && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::feed() . " WHERE supplier = 'test-cat' AND content_hash <> content_applied" ), 'ciklus ponude: ponovno povezani dobivaju sadržaj odmah', $r ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 1 === $r['gone'] && 'publish' === get_post_status( $p4 ) && 'outofstock' === wc_get_product( $p4 )->get_stock_status(), 'proizvod dobavljača bez veze i bez retka u feedu: nema na zalihi, ne briše se, broji se u nestalo iz feeda', $r );
	$check( 'instock' === wc_get_product( $hand )->get_stock_status() && 'instock' === wc_get_product( $foreign )->get_stock_status(), 'ručno dodan proizvod i proizvod drugog dobavljača ostaju netaknuti' );
	$again_r = $offer->run( Profiles::get( 'test-cat' ), 0, false, $rules() );
	$check( 0 === $again_r['gone'] + $again_r['content'] + $again_r['categorized'], 'drugi ciklus ponude: 0 promjena', $again_r );
	wp_delete_post( $hand, true );
	wp_delete_post( $foreign, true );

	WP_CLI::line( 'Napredak (korak 8)' );

	$pv = static fn() => Progress::view( 'test-progress' );
	$check( array( 'busy' => true, 'percent' => 0, 'phase' => 'Pokrećem…' ) === $pv(), 'prije početka: Pokrećem… i neodređena traka, ne 0 %' );
	Progress::start( 'test-progress', 'offer', 2 );
	Progress::phase( 'download', 2 * MB_IN_BYTES, 0, 'katalog' );
	Progress::bytes( null, 2 * MB_IN_BYTES, MB_IN_BYTES );
	usleep( 1100000 );
	Progress::bytes( null, 2 * MB_IN_BYTES, MB_IN_BYTES );
	$check( 5 === $pv()['percent'] && str_starts_with( $pv()['phase'], 'Preuzimam katalog: ' ) && str_contains( $pv()['phase'], ' / ' ), 'preuzimanje prvog od dva izvora, pola: 5 % (težina 20 %)', $pv() );
	Progress::phase( 'download', 0, 1, 'cjenik' );
	Progress::phase( 'read', 5751 );
	usleep( 1100000 );
	Progress::step( 3200 );
	$check( 43 === $pv()['percent'] && 'Čitam zapise: ' . number_format_i18n( 3200 ) . ' / ' . number_format_i18n( 5751 ) === $pv()['phase'], 'čitanje drugog izvora: 35 % + 15 % × 3.200 / 5.751', $pv() );
	Progress::phase( 'apply', 5751 );
	usleep( 1100000 );
	Progress::step( 5751 );
	$check( 95 === $pv()['percent'] && str_starts_with( $pv()['phase'], 'Upisujem cijene i zalihe: ' ), 'upis cijena i zaliha gotov: 95 % (ostaje preračun)', $pv() );
	Progress::creating();
	Progress::step( 5751 );
	$check( str_starts_with( $pv()['phase'], 'Upisujem proizvode i cijene: ' ), 'kad se stvaraju proizvodi: Upisujem proizvode i cijene', $pv() );
	Progress::finish( 'test-progress' );
	Progress::start( 'test-progress', 'content', 1 );
	Progress::phase( 'read' );
	usleep( 1100000 );
	Progress::step( 100000 );
	$check( $pv()['percent'] < 25 && 'Čitam zapise: ' . number_format_i18n( 100000 ) === $pv()['phase'], 'bez poznatog ukupnog broja: samo brojač, traka ne dolazi do kraja faze', $pv() );
	Progress::finish( 'test-progress' );
	$check( $pv()['busy'], 'završen posao: zapis napretka obrisan' );

	WP_CLI::line( 'Uzorak pod limitom dobavljača (korak 8)' );

	$lim_data    = array( 'id' => 'test-limit', 'sources' => array( array( 'id' => 'feed', 'transport' => 'http', 'url' => 'https://example.invalid/cbc-limit.xml', 'min_interval' => 600, 'fields' => array( 'sku' => 'id' ) ) ) );
	$lim_profile = Profile::from_array( $lim_data );
	$lim_source  = $lim_profile->sources[0];
	$lim_key     = \ConnectByCode\Source\Recent::key( $lim_source, $lim_profile );
	$lim_file    = \ConnectByCode\Source\Certs::dir() . "/feed-{$lim_key}.bin";
	$lim_calls   = 0;
	$lim_guard   = static function ( $pre, $args, $url ) use ( &$lim_calls ) {
		if ( str_contains( (string) $url, 'example.invalid/cbc-limit' ) ) {
			++$lim_calls;
			return new \WP_Error( 'cbc_test', 'blocked' );
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $lim_guard, 1, 3 );
	$lim_temp = wp_tempnam( 'cbc-limit' );
	file_put_contents( $lim_temp, '<items><item><id>1</id></item></items>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	\ConnectByCode\Source\Recent::mark( $lim_key, new \ConnectByCode\Source\Fetched( 'ok', $lim_temp ), time() );
	\ConnectByCode\Source\Recent::keep( $lim_key, new \ConnectByCode\Source\Fetched( 'ok', $lim_temp ) );
	wp_delete_file( $lim_temp );
	// The kept download is already staged (fetched): a later cycle has nothing newer to read and waits.
	$lim_state = array( 'fetched' => time() );
	$lim_fetch = static function ( string $use ) use ( $lim_source, $lim_profile, $lim_state ): string {
		$f   = \ConnectByCode\Source\Sources::fetch( $lim_source, $lim_profile, $lim_state, $use );
		$out = $f->status . ( $f->age > 0 ? '+uzorak' : '' ) . ( $f->wait > 0 ? '+čeka' : '' );
		$f->cleanup();
		return $out;
	};
	$check( 'ok+uzorak+čeka/wait/ok+uzorak+čeka/0' === $lim_fetch( \ConnectByCode\Source\Sources::PROBE ) . '/' . $lim_fetch( '' ) . '/' . $lim_fetch( \ConnectByCode\Source\Sources::FIRST ) . '/' . $lim_calls, 'pod limitom: proba i prvi uvoz čitaju uzorak, ostali ciklusi čekaju, bez poziva' );
	$lim_wait = \ConnectByCode\Source\Sources::fetch( $lim_source, $lim_profile, $lim_state, '' )->error;
	$check( (bool) preg_match( '/Novi dohvat moguć je oko \d{2}:\d{2} \(za 10 min\)/', $lim_wait ), 'poruka čekanja s okvirnim vremenom novog dohvata', $lim_wait );
	$check( is_file( $lim_file ) && file_get_contents( $lim_file ) !== '<items><item><id>1</id></item></items>', 'uzorak ostaje nakon prvog uvoza, šifriran' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	touch( $lim_file, time() - 23 * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	$check( 'ok+uzorak+čeka' === $lim_fetch( \ConnectByCode\Source\Sources::PROBE ), 'uzorak star 23 h još vrijedi' );
	touch( $lim_file, time() - 25 * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
	$check( 'wait/wait/0' === $lim_fetch( \ConnectByCode\Source\Sources::PROBE ) . '/' . $lim_fetch( \ConnectByCode\Source\Sources::FIRST ) . '/' . $lim_calls, 'uzorak stariji od 24 h: proba i prvi uvoz čekaju, bez poziva' );
	cbc_test_recent_edit( static fn( array $all ): array => array_replace_recursive( $all, array( $lim_key => array( 'at' => time() - 700 ) ) ) );
	$lim_temp = wp_tempnam( 'cbc-limit' );
	file_put_contents( $lim_temp, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	\ConnectByCode\Source\Recent::keep( $lim_key, new \ConnectByCode\Source\Fetched( 'ok', $lim_temp ) );
	wp_delete_file( $lim_temp );
	$check( 'ok+uzorak/failed/1' === $lim_fetch( \ConnectByCode\Source\Sources::FIRST ) . '/' . $lim_fetch( \ConnectByCode\Source\Sources::PROBE ) . '/' . $lim_calls, 'limit istekao: prvi uvoz čita svježi uzorak, proba dohvaća novo (jedan poziv)' );
	remove_filter( 'pre_http_request', $lim_guard, 1 );
	wp_delete_file( $lim_file );
	cbc_test_recent_forget( array( $lim_key ) );

	WP_CLI::line( 'Mapiranje polja (korak 8)' );

	$fm       = \ConnectByCode\Admin\Field_Map::class;
	// As the wizard starts them: sources of optional groups that are off by default stay aside (no fixture needed).
	$fm_tpls  = array_map( array( \ConnectByCode\Profile\Profile::class, 'settle' ), \ConnectByCode\Admin\Wizard::templates() );
	$fm_files = array(
		'microline' => array( 'catalog' => 'microline-catalog.xml', 'prices' => 'microline-price-full.xml' ),
		'asbis'     => array( 'catalog' => 'asbis-itemList.xml', 'prices' => 'asbis-PriceAvail.xml' ),
		'msan'      => array( 'catalog' => 'msan-products.xml', 'prices' => 'msan-prices.xml' ),
		'muk'       => array( 'feed' => 'muk.xml' ),
		'also'      => array( 'catalog' => 'also-catalog.xml' ),
	);
	// What the component sends back when nothing was changed.
	$fm_post = static fn( array $view ) => array(
		'join' => null === $view['join'] ? '' : $view['join'],
		'keys' => array_filter( array_map( static fn( $k ) => '' === $k['as'] ? null : array( 'key' => $k['label'], 'as' => $k['as'] ), $view['keys'] ) ),
		'more' => array_map( static fn( $m ) => array( 'i' => $m['i'], 'key' => $m['label'], 'as' => $m['as'] ), $view['more'] ),
	);
	$fm_kept  = array();
	$fm_views = static function ( array $sources, array $found ) use ( $fm ): array {
		$main = Profile::main( $sources );

		return array_combine( array_column( $sources, 'id' ), array_map( static fn( $s ) => $fm::view( $s, array( 'fields' => $found[ $s['id'] ] ?? array() ), $s['id'] === $main ), $sources ) );
	};
	$fm_error = static function ( callable $call ): string {
		try {
			$call();
		} catch ( \InvalidArgumentException $e ) {
			return $e->getMessage();
		}

		return '';
	};
	$fm_index = static fn( array $view, string $label ) => array_search( $label, array_map( static fn( $k ) => $k['label'], $view['keys'] ), true );

	$fm_targets = $fm::choices();
	$fm_fields  = Profile::targets();
	$check( array( 'sku', 'ean', 'name', 'description', 'short_description', 'brand', 'category_path', 'category_label', 'tags', 'cost', 'msrp', 'currency', 'stock', 'in_stock', 'weight', 'length', 'width', 'height', 'shipping_class', 'image', 'gallery', 'images', 'attributes' ) === Profile::fields(), 'registar polja: postojeći identifikatori, redoslijed prijedloga', Profile::fields() );
	$check(
		array( 'cost', 'msrp', 'currency', 'stock', 'in_stock' ) === Profile::fields( 'part', 'offer' ) && array( 'tags', 'gallery', 'images', 'attributes' ) === Profile::fields( 'gather' ) && array( 'name', 'cost', 'stock' ) === $fm::required() && array( 'category_path', 'category_label', 'in_stock', 'images' ) === array_keys( array_filter( $fm_fields, static fn( $t ) => ! $t['choices'] ) ) && array( 'category_label', 'msrp', 'currency', 'images' ) === array_keys( array_filter( $fm_fields, static fn( $t ) => '' !== $t['note'] ) ) && array( '' ) === array_values( array_unique( array_column( $fm_fields, 'license' ) ) ),
		'registar polja: ponuda, skupljanje ponovljenih redaka, obavezna polja; kategorije (korak Kategorije i marže), dostupnost bez vlastitog izbora (preporučena cijena i valuta s izborom od 8.8.6), bez ograničenja licence'
	);
	$check( ! array_diff( array_column( $fm_fields, 'type' ), array( 'id', 'gtin', 'text', 'html', 'price', 'currency', 'quantity', 'availability', 'levels', 'tags', 'shipping', 'weight', 'dimension', 'url', 'urls', 'pairs' ) ), 'registar polja: svaki tip čita Normalizer', array_column( $fm_fields, 'type', 'label' ) );
	// Static targets apart from those the shop defines (Targets: attributes, taxonomies, ACF, meta),
	// which depend on the plugins and settings of this shop and are checked against it.
	$fm_static  = array_filter( $fm_targets, static fn( $t ) => 'core' === $t['kind'] );
	$fm_dynamic = array_diff_key( $fm_targets, $fm_static );
	$fm_shop    = array_filter( array_diff_key( Profile::targets( true ), $fm_fields ), array( Targets::class, 'allowed' ) );
	$check( ! array_diff( array_column( $fm_static, 'field' ), Profile::fields() ) && array_keys( $fm_static ) === array_merge( ...array_values( array_map( static fn( $t ) => array_keys( $t['choices'] ), $fm_fields ) ) ), 'registar ciljeva: svaki statični cilj puni normalizirano polje, vrsta core', array_column( $fm_static, 'field', 'label' ) );
	$check( array( 'cost', 'msrp', 'currency', 'stock' ) === array_keys( array_filter( $fm_static, static fn( $t ) => 'offer' === $t['write'] ) ) && array( 'tag', 'gallery', 'attribute' ) === array_keys( array_filter( $fm_static, static fn( $t ) => $t['multi'] ) ), 'registar: brzi put samo cijene, valuta i zaliha; Oznaka, Galerija i Svojstvo na više ključeva' );
	$check(
		array_keys( $fm_dynamic ) === array_keys( $fm_shop ) && ! array_filter( $fm_dynamic, static fn( $t, $id ) => ! Targets::is( $id ) || $id !== $t['field'] || strtok( $id, ':' ) !== $t['kind'] || 'content' !== $t['write'] || ! $fm_shop[ $id ]['write'], ARRAY_FILTER_USE_BOTH )
			&& ! array_diff( array_column( $fm_shop, 'type' ), array( 'text', 'html', 'number', 'url', 'email', 'choice', 'bool', 'tags' ) ),
		sprintf( 'registar ciljeva trgovine: %d dinamičkih (%s), stabilan id, samo sadržaj, s odredištem upisa', count( $fm_dynamic ), implode( ', ', array_keys( $fm_dynamic ) ) ?: 'nijedan' ),
		array_keys( $fm_dynamic )
	);

	foreach ( $fm_tpls as $fm_id => $fm_tpl ) {
		$fm_found = array();

		foreach ( $fm_tpl['sources'] as $fm_src ) {
			$fm_file = $fixture( $fm_files[ $fm_id ][ $fm_src['id'] ] ?? "{$fm_id}-{$fm_src['id']}" );

			if ( null === $fm_file ) {
				continue 2;
			}

			$fm_found[ $fm_src['id'] ] = ( new \ConnectByCode\Import\Detector() )->detect( $fm_file, $fm_src['format'], $fm_src['record'] )['fields'];
		}

		$fm_view  = $fm_views( $fm_tpl['sources'], $fm_found );
		$fm_out   = $fm::apply( $fm_tpl['sources'], $fm_found, array_map( $fm_post, $fm_view ) );
		$fm_rules = array_merge( ...array_values( array_column( $fm_view, 'rules' ) ) );
		$check( '' === $fm::dupes( array_values( $fm_view ) ) && ! $fm_rules, "predložak {$fm_id}: svako polje predloženo jednom, samo obično mapiranje (zaliha u svom bloku)", $fm_rules );
		$check( $fm_out === $fm_tpl['sources'], "predložak {$fm_id}: bez izmjena u mapiranju profil ostaje isti", array_map( static fn( $s ) => $s['fields'], $fm_out ) );

		$fm_kept[ $fm_id ] = array( $fm_view, $fm_found );
	}

	if ( isset( $fm_kept['asbis'] ) ) {
		[ $fm_view, $fm_found ] = $fm_kept['asbis'];
		$fm_post_all            = array_map( $fm_post, $fm_view );
		$fm_type                = $fm_index( $fm_view['catalog'], 'ProductType' );
		$fm_cat                 = $fm::category( $fm_tpls['asbis']['sources'][0], array( 'fields' => $fm_found['catalog'] ) );
		$check( '' === $fm_view['catalog']['keys'][ $fm_type ]['as'] && null === $fm_cat['levels'] && '' !== $fm_cat['rule'], 'ASBIS: kategorije nisu izbor mapiranja (Ne uvozi); razine s različitim razdvajačem ostaju prema predlošku', array( $fm_view['catalog']['keys'][ $fm_type ], $fm_cat ) );
		$check( $fm_tpls['asbis']['sources'][0]['fields']['category_path'] === $fm::apply( $fm_tpls['asbis']['sources'], $fm_found, $fm_post_all )[0]['fields']['category_path'], 'kategorije bez ispravka ostaju kakve jesu', null );
		$fm_post_all['catalog']['category'] = array( 'levels' => array( 'ProductCategory', 'ProductType' ), 'split' => ' / ' );
		$fm_out = $fm::apply( $fm_tpls['asbis']['sources'], $fm_found, $fm_post_all )[0]['fields']['category_path'];
		$check( array( array( 'path' => 'ProductCategory', 'split' => ' / ' ), array( 'path' => 'ProductType', 'split' => ' / ' ) ) === $fm_out, 'ispravak izvora kategorija: razine po redu i razdvajač s razmacima', $fm_out );
		$fm_i = $fm_index( $fm_view['catalog'], 'Image' );
		$fm_g = $fm_index( $fm_view['catalog'], 'Images/Image' );
		$check( 'image/gallery' === $fm_view['catalog']['keys'][ $fm_i ]['as'] . '/' . $fm_view['catalog']['keys'][ $fm_g ]['as'], 'ASBIS: Image je Slika proizvoda, Images/Image Galerija proizvoda', null );

		// A mapping saved with the first photos (one list with a fallback key): named, not a choice; saving keeps the table.
		$fm_old                       = $fm_tpls['asbis']['sources'];
		$fm_old[0]['fields']          = array_diff_key( $fm_old[0]['fields'], array_flip( array( 'image', 'gallery' ) ) ) + array( 'images' => array( 'paths' => array( 'Images/Image', 'Image' ), 'first' => true ) );
		$fm_old_view                  = $fm_views( $fm_old, $fm_found );
		$fm_old_html                  = $fm::html( array_values( $fm_old_view ) );
		$check( array( __( 'Images', 'woocommerce' ) . ' (Images/Image, Image)' ) === $fm_old_view['catalog']['rules'] && '' === $fm_old_view['catalog']['keys'][ $fm_g ]['as'] && str_contains( $fm_old_html, 'data-fieldmap-rules' ) && ! str_contains( $fm_old_html, 'keep:' ), 'stari oblik slika: naveden u upozorenju, bez posebnog izbora u izborniku', $fm_old_view['catalog']['rules'] );
		$fm_out = $fm::apply( $fm_old, $fm_found, array_map( $fm_post, $fm_old_view ) )[0]['fields'];
		$check( ! isset( $fm_out['images'] ), 'stari oblik slika: spremanjem ostaje samo ono što je odabrano u tablici', $fm_out );
		$check( 'attribute' === ( $fm_view['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'AttrList/element' ) ]['as'] ?? '' ), 'parovi naziv–vrijednost su Svojstvo', $fm_view['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'AttrList/element' ) ] ?? null );
	}

	if ( isset( $fm_kept['microline'] ) ) {
		[ $fm_view, $fm_found ] = $fm_kept['microline'];
		$fm_post_all            = array_map( $fm_post, $fm_view );
		$fm_key                 = $fm_index( $fm_view['prices'], '@key' );
		$check( $fm_key === $fm_view['prices']['join'] && ! isset( $fm_view['prices']['keep'] ), 'Microline: identifikator cjenika je ključ key (pravilo #kit nije izbor)', $fm_view['prices']['join'] );
		$fm_line = cbc_test_field_map( $fm::html( array_values( $fm_view ) ) )['prices'] ?? array();
		$check( 'key' === ( $fm_line['name'] ?? '' ) && 'Ključ ovog izvora' === ( $fm_line['label'] ?? '' ) && '' === ( $fm_line['rule'] ?? '' ), 'Microline: jedan izbornik "Ključ ovog izvora" (veza izvora) s odabranim ključem key, bez objašnjenja pravila', $fm_line );
		$check( ! array_filter( $fm_view['prices']['keys'], static fn( $k ) => 'sku' === $k['as'] ) && '' === $fm_view['prices']['keys'][ $fm_key ]['as'], 'identifikator nije mapiranje u Šifru: ključ key u cjeniku je Ne uvozi, sporedni izvor nema opciju Šifra' );
		$fm_out = $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_post_all );
		$check( $fm_tpls['microline']['sources'][1]['fields']['sku'] === $fm_out[1]['fields']['sku'], 'isti identifikator: pravilo #kit ostaje (komplet se ne spaja s artiklom istog ključa)', $fm_out[1]['fields']['sku'] );
		$fm_change                   = $fm_post_all;
		$fm_change['prices']['join'] = $fm_index( $fm_view['prices'], '@tradeMarkKey' );
		$fm_out                      = $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_change );
		$check( '@tradeMarkKey' === $fm_out[1]['fields']['sku'], 'drugi identifikator: običan ključ, bez pravila', $fm_out[1]['fields']['sku'] );

		// The name is the catalog's; the price list's name is free, and taken it is refused.
		$fm_name = $fm_index( $fm_view['prices'], 'name' );
		$fm_tname = $fm_tpls['microline']['sources'][0]['fields']['name'];
		$check( 'name' === ( $fm_tname['path'] ?? $fm_tname ) && array( array( 'source' => 'prices', 'path' => 'name' ) ) === ( $fm_tname['fallback'] ?? null ) && ! isset( $fm_tpls['microline']['sources'][1]['fields']['name'] ) && '' === $fm_view['prices']['keys'][ $fm_name ]['as'], 'Microline: Naziv proizvoda iz kataloga (naziv cjenika samo kao zamjenska vrijednost), naziv u cjeniku Ne uvozi', $fm_tname );
		$fm_change                                = $fm_post_all;
		$fm_change['prices']['keys'][ $fm_name ] = array( 'key' => 'name', 'as' => 'name' );
		$fm_err                                   = $fm_error( static fn() => $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_change ) );
		$check( '„' . __( 'Product name', 'woocommerce' ) . '” se već uvozi iz izvora katalog. Svako polje proizvoda puni se iz jednog ključa.' === $fm_err, 'Naziv proizvoda i u cjeniku: odbijeno, bez iznimke za predložak', $fm_err );
		unset( $fm_change['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'name' ) ] );
		$fm_out = $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_change );
		$check( ! isset( $fm_out[0]['fields']['name'] ) && 'name' === ( $fm_out[1]['fields']['name'] ?? '' ), 'Naziv u katalogu na Ne uvozi, pa u cjeniku: spremljeno', array( $fm_out[0]['fields']['name'] ?? '-', $fm_out[1]['fields']['name'] ?? '-' ) );

		// A saved mapping from before the rule (the name in both sources): named over the tables, refused until one goes.
		$fm_old                       = $fm_tpls['microline']['sources'];
		$fm_old[1]['fields']['name']  = 'name';
		$fm_old_view                  = $fm_views( $fm_old, $fm_found );
		$fm_dupe                      = $fm::dupes( array_values( $fm_old_view ) );
		$check( '„' . __( 'Product name', 'woocommerce' ) . '” je odabrano u više izvora (katalog, cjenik). Svako polje proizvoda puni se iz jednog izvora: u ostalima odaberi „Ne uvozi”.' === $fm_dupe && str_contains( $fm::html( array_values( $fm_old_view ) ), 'data-fieldmap-dupes>' ), 'spremljeni sukob (naziv u oba izvora): upozorenje iznad tablica', $fm_dupe );
		$check( '' !== $fm_error( static fn() => $fm::apply( $fm_old, $fm_found, array_map( $fm_post, $fm_old_view ) ) ), 'spremljeni sukob se ne sprema dok ga korisnik ne ispravi', null );

		// One key into more fields: a further row of the same key.
		$fm_change                    = $fm_post_all;
		$fm_change['catalog']['more'] = array( array( 'i' => $fm_index( $fm_view['catalog'], 'name' ), 'key' => 'name', 'as' => 'short_description' ) );
		$fm_out                       = $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_change )[0]['fields'];
		$check( 'name/name' === ( $fm_out['name']['path'] ?? $fm_out['name'] ?? '' ) . '/' . ( $fm_out['short_description']['path'] ?? $fm_out['short_description'] ?? '' ), 'isti ključ u dva različita polja (Naziv i Kratki opis)', $fm_out );

		unset( $fm_post_all['prices']['keys'][ $fm_index( $fm_view['prices'], '@sp' ) ] );
		$fm_err = $fm_error( static fn() => $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_post_all ) );
		$check( 'Za nastavak odaberi još: nabavnu cijenu.' === $fm_err, 'bez nabavne cijene ni u jednom izvoru: jedna rečenica što fali', $fm_err );
		$fm_post_all                   = array_map( $fm_post, $fm_view );
		$fm_post_all['prices']['join'] = '';
		$fm_err                        = $fm_error( static fn() => $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_post_all ) );
		$check( 'Za nastavak odaberi još: identifikator proizvoda izvora cjenik.' === $fm_err, 'sporedni izvor bez identifikatora: odbijeno', $fm_err );
		$fm_post_all = array_map( $fm_post, $fm_view );
		$fm_post_all['catalog']['keys'] = array_filter( $fm_post_all['catalog']['keys'], static fn( $k ) => 'sku' !== $k['as'] );
		$fm_post_all['prices']['keys'][0] = array( 'key' => $fm_view['prices']['keys'][0]['label'], 'as' => 'sku' );
		$fm_err = $fm_error( static fn() => $fm::apply( $fm_tpls['microline']['sources'], $fm_found, $fm_post_all ) );
		$check( 'Za nastavak odaberi još: šifru u glavnom izvoru.' === $fm_err, 'šifra samo u glavnom izvoru (Šifra u cjeniku se ne prima)', $fm_err );
	}

	if ( isset( $fm_kept['msan'] ) ) {
		[ $fm_view, $fm_found ] = $fm_kept['msan'];
		$fm_avail               = $fm_index( $fm_view['prices'], 'ProductAvailability' );
		$fm_row                 = $fm_view['prices']['keys'][ $fm_avail ];
		$fm_html                = cbc_test_field_map( $fm::html( array_values( $fm_view ) ) )['prices']['keys'] ?? array();
		$fm_shown               = current( array_filter( $fm_html, static fn( $k ) => 'ProductAvailability' === $k['label'] ) );
		$check( 'stock' === $fm_row['as'] && __( 'Quantity', 'woocommerce' ) === ( $fm_shown['text'] ?? '' ) && 'status' === $fm_view['prices']['stock']['mode'], 'MSAN: zaliha je Količina (naziv polja WooCommercea), samo status zalihe', $fm_shown );
		$fm_out = $fm::apply( $fm_tpls['msan']['sources'], $fm_found, array_map( $fm_post, $fm_view ) )[1]['fields'];
		$check( array( 'path' => 'ProductAvailability', 'mode' => 'status', 'rules' => array( array( 'op' => '=', 'value' => '0', 'status' => 'outofstock' ), array( 'op' => '=', 'value' => '1', 'status' => 'instock' ), array( 'op' => '=', 'value' => '2', 'status' => 'instock' ), array( 'op' => '=', 'value' => '3', 'status' => 'instock' ) ) ) === ( $fm_out['stock'] ?? '' ) && ! isset( $fm_out['in_stock'] ), 'MSAN: razine nisu količina; 0 nedostupno, 1–3 dostupno, status 4 nema pravilo', $fm_out );
		$check( 'description/' === $fm_view['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'MarketingDescription' ) ]['as'] . '/' . $fm_view['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'TechnicalDescription' ) ]['as'], 'opis iz jednog ključa, bez rezervnog ključa', null );
		$check( 'attribute' === $fm_view['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'PartNo' ) ]['as'], 'PartNo kao Svojstvo' );
		$check( array_search( 'ProductCode', array_column( $fm_view['catalog']['keys'], 'label' ), true ) === array_key_first( array_filter( $fm_view['catalog']['keys'], static fn( $k ) => 'sku' === $k['as'] ) ), 'šifra glavnog izvora na ključu ProductCode' );

		// "Količina" on another key: a quantity until the stock block says otherwise (8.7.4: no availability by the key's kind).
		$fm_try = static function ( string $label ) use ( $fm, $fm_view, $fm_found, $fm_post, $fm_index, $fm_tpls ) {
			$change = array_map( $fm_post, $fm_view );
			unset( $change['prices']['keys'][ $fm_index( $fm_view['prices'], 'ProductAvailability' ) ] );
			$change['prices']['keys'][ $fm_index( $fm_view['prices'], $label ) ] = array( 'key' => $label, 'as' => 'stock' );

			return $fm::apply( $fm_tpls['msan']['sources'], $fm_found, $change )[1]['fields'];
		};
		$fm_out = $fm_try( 'ProductListPrice' );
		$check( 'ProductListPrice' === ( $fm_out['stock'] ?? '' ) && ! isset( $fm_out['in_stock'] ), 'Količina: brojčani ključ puni količinu', $fm_out );
		$fm_out = $fm_try( 'ProductCode' );
		$check( 'ProductCode' === ( $fm_out['stock'] ?? null ) && ! isset( $fm_out['in_stock'] ), 'Količina: tekstualni ključ je količina dok se ne odabere status (vrijednosti uzorka bez pravila odbijaju se)', $fm_out );

		// One key per choice: a second key for the same choice is refused; images and attributes take several.
		$change = array_map( $fm_post, $fm_view );
		$change['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'ProductType' ) ] = array( 'key' => 'ProductType', 'as' => 'weight' );
		$change['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'Brand' ) ]       = array( 'key' => 'Brand', 'as' => 'length' );
		$fm_out = $fm::apply( $fm_tpls['msan']['sources'], $fm_found, $change )[0]['fields'];
		$check( 'ProductName' === $fm_out['name'] && ! isset( $fm_out['brand'] ) && $fm_tpls['msan']['sources'][0]['fields']['category_path'] === ( $fm_out['category_path'] ?? null ) && 'ProductType' === ( $fm_out['weight'] ?? '' ) && 'Brand' === ( $fm_out['length'] ?? '' ) && array( 'path' => 'PartNo', 'label' => 'PartNo' ) === $fm_out['attributes'], 'Težina i dužina su prava polja, ne svojstva; PartNo je svojstvo; kategorije s istog ključa ostaju (postavljaju se u koraku Kategorije i marže)', $fm_out );
		$change['catalog']['keys'][ $fm_index( $fm_view['catalog'], 'ProductImageUrl' ) ] = array( 'key' => 'ProductImageUrl', 'as' => 'name' );
		try {
			$fm_out = $fm::apply( $fm_tpls['msan']['sources'], $fm_found, $change )[0]['fields'];
			$fm_msg = 'spremljeno: ' . $fm_out['name'];
		} catch ( \InvalidArgumentException $e ) {
			$fm_msg = $e->getMessage();
		}
		$check( str_contains( $fm_msg, 'odabrano na dva ključa' ) && str_contains( $fm_msg, 'ProductName' ) && str_contains( $fm_msg, 'ProductImageUrl' ), 'Naziv na dva ključa istog izvora: odbijeno s porukom (ništa se ne sprema tiho)', $fm_msg );

		// The sku is a field of one value too: a second and third key for it is refused, whatever the form sent.
		$change = array_map( $fm_post, $fm_view );
		foreach ( array( 'ProductType', 'Brand' ) as $fm_k ) {
			$change['catalog']['keys'][ $fm_index( $fm_view['catalog'], $fm_k ) ] = array( 'key' => $fm_k, 'as' => 'sku' );
		}
		$fm_msg = $fm_error( static fn() => $fm::apply( $fm_tpls['msan']['sources'], $fm_found, $change ) );
		$check( str_contains( $fm_msg, 'odabrano na dva ključa' ) && str_contains( $fm_msg, '„' . __( 'SKU', 'woocommerce' ) . '”' ), 'Šifra na tri ključa glavnog izvora: odbijeno s porukom', $fm_msg );
		$fm_msg = $fm_error( static fn() => $fm::apply( $fm_tpls['msan']['sources'], $fm_found, array_map( $fm_post, $fm_view ) ) );
		$check( '' === $fm_msg, 'Šifra na Ne uvozi u drugim ključevima: isto mapiranje opet se sprema', $fm_msg );
	}

	WP_CLI::line( 'Spajanje sporednog izvora s glavnim (korak 8)' );

	$jn_xml    = static fn( callable $row, array $range ) => '<r>' . implode( '', array_map( $row, $range ) ) . '</r>';
	$jn_main   = $temp( $jn_xml( static fn( $n ) => "<p><code>CBC-TEST-J{$n}</code><ean>" . ( 2000000000000 + $n ) . "</ean><name>Proizvod {$n}</name></p>", range( 1, 40 ) ) );
	$jn_feeds  = array(
		'same'  => $jn_xml( static fn( $n ) => "<p><code>CBC-TEST-J{$n}</code><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
		'other' => $jn_xml( static fn( $n ) => "<p><grupa>Grupa</grupa><artikl>CBC-TEST-J{$n}</artikl><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
		'none'  => $jn_xml( static fn( $n ) => "<p><artikl>DRUGO-{$n}</artikl><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
		'ean'   => $jn_xml( static fn( $n ) => '<p><barkod>' . ( 2000000000000 + $n ) . "</barkod><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
		// Same name as the main sku, other values: the values decide (id is a row number).
		'trap'  => $jn_xml( static fn( $n ) => "<p><code>{$n}</code><product_code>CBC-TEST-J{$n}</product_code><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
		// Ten rows per product (one per image): a key that repeats still joins.
		'many'  => $jn_xml( static fn( $i ) => '<p><sku>CBC-TEST-J' . ( intdiv( $i, 10 ) + 1 ) . "</sku><slika>https://example.invalid/{$i}.jpg</slika></p>", range( 0, 199 ) ),
		// Only three products in common: too few to be sure.
		'few'   => $jn_xml( static fn( $n ) => '<p><artikl>' . ( $n <= 3 ? "CBC-TEST-J{$n}" : "DRUGO-{$n}" ) . "</artikl><cijena>{$n}.50</cijena></p>", range( 1, 30 ) ),
	);
	$jn_draft = static function ( string $kind, string $main = '' ) use ( $temp, $jn_main, $jn_feeds ): array {
		$files   = array( 'catalog' => '' !== $main ? $temp( $main ) : $jn_main, 'prices' => $temp( $jn_feeds[ $kind ] ?? $kind ) );
		$sources = array(
			array( 'id' => 'catalog', 'role' => 'catalog', 'transport' => 'file', 'url' => '', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name' ) ),
			array( 'id' => 'prices', 'role' => 'price_stock', 'transport' => 'file', 'url' => '', 'format' => 'xml', 'record' => '/r/p', 'fields' => array() ),
		);
		$found   = array_map( static fn( $s ) => array( 'format' => 'xml', 'fields' => ( new \ConnectByCode\Import\Detector() )->detect( $files[ $s['id'] ], 'xml', '/r/p' )['fields'] ), array_column( $sources, null, 'id' ) );

		return array( array( 'user' => 0, 'files' => $files, 'values' => array(), 'probe' => array( 'status' => 'done', 'sources' => $found ), 'profile' => array( 'id' => 'test-join', 'sources' => $sources ) ), $sources );
	};
	$jn_label = static fn( array $draft, ?array $check ) => null === ( $check['key'] ?? null ) ? 'pitanje' : $draft['probe']['sources']['prices']['fields'][ $check['key'] ]['path'];
	$jn_try   = static function ( string $kind, string $main = '' ) use ( $jn_draft ): array {
		[ $d, $s ] = $jn_draft( $kind, $main );

		return array( $d, \ConnectByCode\Admin\Probe::join( $d, $s )['prices'] ?? null );
	};

	[ $jn_d, $jn_c ] = $jn_try( 'same' );
	$check( 'code' === $jn_label( $jn_d, $jn_c ) && 'ok' === $jn_c['status'] && 30 === $jn_c['matches'], 'isto ime i iste vrijednosti: spojeno (30 zajedničkih)', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( 'other' );
	$check( 'artikl' === $jn_label( $jn_d, $jn_c ), 'drugo ime, iste vrijednosti: spojeno preko ključa artikl', $jn_c );
	$jn_view = $fm::view( $jn_draft( 'other' )[1][1], $jn_d['probe']['sources']['prices'] + array( 'join' => $jn_c['key'] ), false );
	$check( 'artikl' === $jn_view['keys'][ $jn_view['join'] ]['label'], 'pronađeni ključ je ključ spajanja u prikazu', $jn_view['join'] );
	[ $jn_d, $jn_c ] = $jn_try( 'trap' );
	$check( 'product_code' === $jn_label( $jn_d, $jn_c ) && 'ok' === $jn_c['status'], 'isto ime (code) s drugim vrijednostima (1, 2, 3…): spaja product_code, ne ime', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( 'many' );
	$check( 'sku' === $jn_label( $jn_d, $jn_c ) && 20 === $jn_c['matches'], 'više redaka po proizvodu (10 slika): ključ koji se ponavlja ipak spaja', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( 'few' );
	$jn_view = $fm::view( $jn_draft( 'few' )[1][1], $jn_d['probe']['sources']['prices'] + array( 'join' => $jn_c['key'], 'join_check' => $jn_c ), false );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ) && 'few' === $jn_c['status'] && 3 === $jn_c['matches'] && str_contains( $jn_view['note'], 'premalo' ), 'samo 3 zajednička: nije pouzdano, ručni izbor s objašnjenjem "premalo"', $jn_c );
	// Two keys nearly as good with other values: the name of the main sku never decides alone.
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => '<p><code>CBC-TEST-J' . ( $n + 1 ) . "</code><artikl>CBC-TEST-J{$n}</artikl><cijena>1</cijena></p>", range( 1, 30 ) ) );
	$jn_view         = $fm::view( $jn_draft( 'none' )[1][1], $jn_d['probe']['sources']['prices'] + array( 'join' => $jn_c['key'], 'join_check' => $jn_c ), false );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ) && 'ambiguous' === $jn_c['status'] && array( 'code', 'artikl' ) === $jn_c['paths'] && str_contains( \ConnectByCode\Admin\Probe::join_text( $jn_c ), 'podjednako' ), 'dva ključa podjednako dobra (code s istim imenom kao šifra, artikl): nejednoznačno, ručni izbor', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><artikl>CBC-TEST-J{$n}</artikl><stari>CBC-TEST-J" . ( $n < 30 ? $n : 'X' ) . '</stari><cijena>1</cijena></p>', range( 1, 30 ) ) );
	$check( 'ambiguous' === $jn_c['status'], 'drugi ključ s 29 od 30 istih: preblizu, nejednoznačno', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><artikl>CBC-TEST-J{$n}</artikl><stari>CBC-TEST-J" . ( $n < 20 ? $n : 'X' . $n ) . '</stari><cijena>1</cijena></p>', range( 1, 30 ) ) );
	$check( 'artikl' === $jn_label( $jn_d, $jn_c ) && 'ok' === $jn_c['status'], 'drugi ključ jasno slabiji (19 od 30): spaja bolji', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><artikl>CBC-TEST-J{$n}</artikl><sifra>CBC-TEST-J{$n}</sifra><cijena>1</cijena></p>", range( 1, 30 ) ) );
	$check( 'ok' === $jn_c['status'], 'dva ključa s istim vrijednostima: isto spajanje, nije nejednoznačno', $jn_c );
	// A small sample: too little to confirm on its own, which does not make the source wrong.
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><artikl>CBC-TEST-J{$n}</artikl><cijena>1</cijena></p>", range( 1, 5 ) ) );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ) && 'small' === $jn_c['status'] && 5 === $jn_c['matches'] && str_contains( \ConnectByCode\Admin\Probe::join_text( $jn_c ), 'premalen' ) && str_contains( \ConnectByCode\Admin\Probe::join_text( $jn_c ), 'ne znači da je izvor neispravan' ), 'mali uzorak (5 proizvoda, svih 5 isto): nema dovoljno podataka, ručni izbor bez tvrdnje da je izvor neispravan', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><artikl>CBC-TEST-J{$n}</artikl><cijena>1</cijena></p>", range( 1, 30 ) ), $jn_xml( static fn( $n ) => "<p><code>CBC-TEST-J{$n}</code><name>P</name></p>", range( 1, 4 ) ) );
	$check( 'small' === $jn_c['status'], 'mali glavni izvor (4 proizvoda): nema dovoljno podataka', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( 'none' );
	$jn_view         = $fm::view( $jn_draft( 'none' )[1][1], $jn_d['probe']['sources']['prices'] + array( 'join' => $jn_c['key'], 'join_check' => $jn_c ), false );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ) && 'none' === $jn_c['status'] && null === $jn_view['join'] && str_contains( $jn_view['note'], 'ne podudaraju' ), 'nema poklapanja: pitanje, "izvori se ne podudaraju"', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( 'ean' );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ), 'barkod se ne poklapa sa šiframa: pitanje', $jn_c );
	[ $jn_d, $jn_s ] = $jn_draft( 'ean' );
	$jn_s[0]['fields']['sku'] = 'ean';
	$jn_c                     = \ConnectByCode\Admin\Probe::join( $jn_d, $jn_s, true )['prices'] ?? null;
	$check( 'barkod' === $jn_label( $jn_d, $jn_c ), 'promjena ključa: šifra glavnog izvora je EAN, cjenik se spaja preko barkoda', $jn_c );

	// Leading zeros: "000123" is not "123"; the key with the same text joins, the numbers alone never do.
	$jn_zero = $jn_xml( static fn( $n ) => sprintf( '<p><code>%06d</code><name>Proizvod %d</name></p>', $n, $n ), range( 1, 40 ) );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => sprintf( '<p><broj>%d</broj><sifra>%06d</sifra><cijena>1</cijena></p>', $n, $n ), range( 1, 30 ) ), $jn_zero );
	$check( 'sifra' === $jn_label( $jn_d, $jn_c ) && 30 === $jn_c['matches'], 'vodeće nule: spaja sifra (000001…), ne broj (1…)', $jn_c );
	[ $jn_d, $jn_c ] = $jn_try( $jn_xml( static fn( $n ) => "<p><broj>{$n}</broj><cijena>1</cijena></p>", range( 1, 30 ) ), $jn_zero );
	$check( 'pitanje' === $jn_label( $jn_d, $jn_c ) && 'none' === $jn_c['status'], 'vodeće nule: brojevi bez nula se ne spajaju (ručni izbor)', $jn_c );

	// A template's own join rule (a key of the sample) is never replaced, unless the main sku changed.
	[ $jn_d, $jn_s ] = $jn_draft( 'trap' );
	$jn_s[1]['fields'] = array( 'sku' => 'code' );
	$check( array() === \ConnectByCode\Admin\Probe::join( $jn_d, $jn_s ), 'pravilo spajanja iz predloška ostaje (bez automatske promjene)' );

	// At import: when the skus of the price list stop matching the catalog, the source is blocked and its rows stay as they were (the supplier is still applied).
	$jn_profile = Profiles::save(
		array(
			'id'      => 'test-join',
			'sources' => array(
				array( 'id' => 'catalog', 'role' => 'catalog', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name' ) ),
				array( 'id' => 'prices', 'role' => 'price_stock', 'transport' => 'file', 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'artikl', 'cost' => 'cijena' ) ),
			),
		)
	);
	$jn_run     = static fn( string $kind ) => ( new Fetcher() )->run( $jn_profile, '', true, array( 'catalog' => $jn_main, 'prices' => $temp( $jn_feeds[ $kind ] ) ) );
	$jn_r       = $jn_run( 'other' );
	$check( 'ok' === $jn_r[1]['status'] && 30 === $jn_r[1]['joined'], 'uvoz: cjenik spojen s katalogom (30 od 30)', $jn_r[1] );
	$jn_r = $jn_run( 'none' );
	$check( 'failed' === $jn_r[1]['status'] && 'join_drop' === Profiles::state( 'test-join' )['sources']['prices']['blocked'] && '' === Profiles::refuse( $jn_profile ), 'spajanje se srušilo: izvor blokiran, njegovi zadnji valjani podaci ostaju', $jn_r[1] );
	$jn_r = $jn_run( 'other' );
	$check( 'ok' === $jn_r[1]['status'] && '' === Profiles::state( 'test-join' )['sources']['prices']['blocked'], 'spajanje se oporavilo: blokada skinuta', $jn_r[1] );

	WP_CLI::line( 'Prikaz ključeva, jedinice i mjere (korak 8)' );

	// A feed with an element and an attribute of one name, and units beside values (as Microline).
	$un_scan = array_map(
		static fn( $p, $e ) => array( 'path' => $p, 'examples' => array( $e ), 'kind' => 'qty' === $p ? 'int' : 'text' ),
		array( 'code', 'name', '@name', '@price', 'qty', 'mass', 'mass/@uom', 'width', 'width/@uom', 'height', 'height/@uom', 'warranty', 'warranty/@uom' ),
		array( 'CBC-TEST-MJ1', 'CBC test mjere', 'Stol B', '10', '5', '9,1', 'kg', '190', 'mm', '3', 'furlong', '2', 'year' )
	);
	$un_src  = array( 'id' => 'feed', 'role' => 'catalog', 'format' => 'xml', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'cost' => '@price', 'stock' => 'qty' ) );
	$un_view = $fm::view( $un_src, array( 'fields' => $un_scan ), true );
	$un_rows = array_column( $un_view['keys'], null, 'label' );
	$check( 'name' === $un_rows['name']['name'] && 'name (atribut)' === $un_rows['@name']['name'] && 'price' === $un_rows['@price']['name'], 'ključ bez "@"; "(atribut)" samo kad postoji element istog imena', array_column( $un_view['keys'], 'name' ) );
	$check( '9,1 kg' === $un_rows['mass']['example'] && ! isset( $un_rows['mass/@uom'] ) && ! isset( $un_rows['warranty/@uom'] ), 'jedinica je u retku roditelja ("9,1 kg"), bez vlastitog retka', $un_rows['mass']['example'] );

	$un_post                            = array( 'feed' => $fm_post( $un_view ) );
	$un_key                             = static fn( string $label ) => array_search( $label, array_map( static fn( $k ) => $k['label'], $un_view['keys'] ), true );
	$un_post['feed']['keys'][ $un_key( 'mass' ) ]     = array( 'key' => 'mass', 'as' => 'weight' );
	$un_post['feed']['keys'][ $un_key( 'width' ) ]    = array( 'key' => 'width', 'as' => 'width' );
	$un_post['feed']['keys'][ $un_key( 'height' ) ]   = array( 'key' => 'height', 'as' => 'height' );
	$un_post['feed']['keys'][ $un_key( 'warranty' ) ] = array( 'key' => 'warranty', 'as' => 'attribute' );
	$un_found  = array( 'feed' => $un_scan );
	$un_fields = $fm::apply( array( $un_src ), $un_found, $un_post )[0]['fields'];
	$check(
		array( 'path' => 'mass', 'unit' => 'mass/@uom' ) === ( $un_fields['weight'] ?? null ) && array( 'path' => 'width', 'unit' => 'width/@uom' ) === ( $un_fields['width'] ?? null ) && array( 'path' => 'warranty', 'label' => 'warranty', 'unit' => 'warranty/@uom' ) === ( $un_fields['attributes'] ?? null ),
		'težina i mjere spremaju se s jedinicom; svojstvo s jedinicom',
		$un_fields
	);

	$un_src2  = array_merge( $un_src, array( 'fields' => $un_fields ) );
	$un_view2 = $fm::view( $un_src2, array( 'fields' => $un_scan ), true );
	$un_rows2 = array_column( $un_view2['keys'], null, 'label' );
	$check( 'weight' === $un_rows2['mass']['as'] && 'attribute' === $un_rows2['warranty']['as'] && ! isset( $un_rows2['mass/@uom'] ), 'spremljene mjere se ponovno čitaju kao izbor na ključu, jedinica i dalje u retku roditelja' );
	$check( $un_fields === $fm::apply( array( $un_src2 ), $un_found, array( 'feed' => $fm_post( $un_view2 ) ) )[0]['fields'], 'spremanje bez izmjena daje ista polja' );

	// Import: decimal comma, conversion to the shop's units, an unknown unit logged and left out.
	// The shop's units for this process only (filters, the options are never written).
	$un_weight    = static fn() => 'g';
	$un_dimension = static fn() => 'cm';
	add_filter( 'pre_option_woocommerce_weight_unit', $un_weight );
	add_filter( 'pre_option_woocommerce_dimension_unit', $un_dimension );
	try {
		$un_profile = Profiles::save( array( 'id' => 'test-units', 'sources' => array( array_merge( $un_src2, array( 'transport' => 'file', 'record' => '/r/p' ) ) ) ) );
		$un_file    = $temp( '<?xml version="1.0" encoding="UTF-8"?><r><p price="10" name="Stol B"><code>CBC-TEST-MJ1</code><name>CBC test mjere</name><qty>5</qty><mass uom="kg">9,1</mass><width uom="mm">190</width><height uom="furlong">3</height><warranty uom="year">2</warranty></p></r>' );
		$un_r       = ( new Fetcher() )->run( $un_profile, '', true, array( 'feed' => $un_file ) );
		$un_data    = $row( 'test-units', 'CBC-TEST-MJ1' );
		$check( array( 9100.0, 19.0 ) === array_map( 'floatval', array( $un_data['weight'] ?? 0, $un_data['width'] ?? 0 ) ) && ! array_key_exists( 'height', $un_data ) && array( 'warranty' => '2 year' ) === ( $un_data['attributes'] ?? null ), 'uvoz: "9,1" kg → 9100 g, 190 mm → 19 cm, nepoznata jedinica preskočena, svojstvo "2 year"', $un_data );
		$un_logged = (string) $wpdb->get_var( 'SELECT GROUP_CONCAT(message) FROM ' . Schema::log() . " WHERE supplier = 'test-units' AND event = 'skipped_value'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$check( 'ok' === ( $un_r[0]['status'] ?? '' ) && str_contains( $un_logged, '3 furlong' ) && str_contains( $un_logged, 'Visina' ), 'nepoznata jedinica: upozorenje u logu, uvoz se nastavlja', array( $un_r[0]['status'] ?? '', $un_logged ) );

		$un_id      = ( new \ConnectByCode\Import\Product_Writer( $un_profile ) )->create( $un_data, 10.0 );
		$un_product = wc_get_product( $un_id );
		$check( '9100' === $un_product->get_weight() && '19' === $un_product->get_width() && '' === $un_product->get_height() && '' === $un_product->get_length() && array( 'warranty' ) === array_keys( $un_product->get_attributes() ), 'Woo: težina, širina i visina u pravim poljima, ne kao svojstva', array( $un_product->get_weight(), $un_product->get_width(), $un_product->get_height(), array_keys( $un_product->get_attributes() ) ) );
		wp_delete_post( $un_id, true );
	} finally {
		remove_filter( 'pre_option_woocommerce_weight_unit', $un_weight );
		remove_filter( 'pre_option_woocommerce_dimension_unit', $un_dimension );
	}

	WP_CLI::line( 'Više dobavljača (korak 5)' );

	$check( '0036000291452' === Normalizer::gtin( '036000291452' ) && Normalizer::gtin( '036000291452' ) === Normalizer::gtin( '0036000291452' ) && Normalizer::gtin( '036000291452' ) === Normalizer::gtin( '00036000291452' ), 'EAN: UPC-12 = EAN-13 s vodećom nulom = GTIN-14 s nulom' );
	$check( '4006381333931' === Normalizer::gtin( '400-6381-333931' ) && '0000096385074' === Normalizer::gtin( '96385074' ) && '10012345678902' === Normalizer::gtin( '10012345678902' ), 'EAN: EAN-13, EAN-8 i pravi GTIN-14' );
	$check( '' === Normalizer::gtin( 'N/A' ) . Normalizer::gtin( '0000000000000' ) . Normalizer::gtin( '12345' ) . Normalizer::gtin( '4006381333932' ) . Normalizer::gtin( '' ), 'EAN: N/A, sve nule, kriva duljina i kriva kontrolna znamenka se odbacuju' );

	$gtin = $cbc_ean;
	$e1  = $gtin( '299000000001' );
	$e2  = $gtin( '299000000002' );
	$e3  = $gtin( '299000000003' );
	$e4  = $gtin( '299000000004' );
	$upc = $gtin( '29900000005' );
	$e6  = $gtin( '299000000006' );
	$check( '' !== Normalizer::gtin( $e1 ) && '' !== Normalizer::gtin( $upc ) && Normalizer::gtin( $upc ) === Normalizer::gtin( '0' . $upc ), 'testni EAN-ovi imaju ispravnu kontrolnu znamenku', array( $e1, $upc ) );

	// The mapped sku is the only identity: the same sku at several suppliers is one product, different
	// skus are always different products, whatever their EANs (content only).
	$s5_items = array(
		'test-s1' => array(
			'A1' => array( $e1, 100, 5 ),
			'A2' => array( $e2, 100, 5 ),
			'A3' => array( $e3, 50, 5 ),
			'A4' => array( $e4, 10, 1 ),
			'A5' => array( '0' . $upc, 70, 2 ),
		),
		'test-s2' => array(
			'A1' => array( $e1, 90, 3 ),   // Same sku, same EAN.
			'A2' => array( $e2, 120, 4 ),
			'A5' => array( $e6, 60, 1 ),   // Same sku, another EAN.
			'B6' => array( $e6, 10, 1 ),
			'B7' => array( $e3, 30, 1 ),   // Another sku, the EAN of A3.
		),
		'test-s3' => array(
			'A3' => array( '', 40, 2 ),    // Same sku, no EAN.
			'C2' => array( $e3, 45, 2 ),   // Another sku, the EAN of A3.
			'A2' => array( $e2, 130, 1 ),
		),
	);
	$s5_base  = array(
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
					'ean'           => 'ean',
					'name'          => 'name',
					'cost'          => 'cost',
					'stock'         => 'stock',
					'category_path' => 'cat',
				),
			),
		),
	);
	// Fetches a supplier's items (changes applied on top) into staging.
	$s5_fetch = static function ( string $id, array $change = array(), array $extra = array() ) use ( &$s5_items, $s5_base, $temp ): void {
		foreach ( $change as $sku => $item ) {
			if ( null === $item ) {
				unset( $s5_items[ $id ][ $sku ] );
			} else {
				$s5_items[ $id ][ $sku ] = $item;
			}
		}

		$xml = '';
		foreach ( $s5_items[ $id ] as $sku => [ $ean, $cost, $stock ] ) {
			$xml .= "<p><sku>CBC-TEST-{$sku}</sku><ean>{$ean}</ean><name>CBC test S5 {$id} {$sku}</name><cost>{$cost}</cost><stock>{$stock}</stock><cat>cbc-test S5</cat></p>";
		}

		$profile = Profiles::save( array_merge( $s5_base, array( 'id' => $id ), $extra ) );
		( new Fetcher() )->run( $profile, '', true, array( 'feed' => $temp( "<r>{$xml}</r>" ) ) );
	};
	$s5_apply = static function ( string $id, ?bool $sharing = null ): array {
		$applier = new Applier();

		if ( null !== $sharing ) {
			$applier->sharing = $sharing;
		}

		return $applier->run( Profiles::get( $id ) );
	};
	$s5_pid    = static fn( string $supplier, string $sku ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT product_id FROM ' . Schema::links() . ' WHERE supplier = %s AND sku = %s', $supplier, 'CBC-TEST-' . $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$s5_winner = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GROUP_CONCAT(supplier) FROM ' . Schema::links() . ' WHERE product_id = %d AND winner = 1', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$s5_price  = static fn( int $id ): string => (string) wc_get_product( $id )->get_regular_price();
	$s5_zero   = static fn( array $r ): bool => '' === $r['error'] && 0 === $r['created'] + $r['linked'] + $r['shared'] + $r['offer'] + $r['content'] + $r['gone'] + $r['winner'] + $r['written'] + $r['repriced'];
	$s5_rules  = static function ( string $id, string $rule, int $priority ): void {
		$rules                      = Rules::for( Profiles::get( $id ) );
		$rules->data['winner_rule'] = $rule;
		$rules->data['priority']    = $priority;
		$rules->save();
	};
	$s5_ean    = static fn( int $id ): string => wc_get_product( $id )->get_global_unique_id() . '|' . get_post_meta( $id, '_cbc_ean', true );

	$s5_fetch( 'test-s1' );
	$r = $s5_apply( 'test-s1' );
	$check( 5 === $r['created'] && 0 === $r['shared'], 'prvi dobavljač: 5 kreirano', $r );

	$p1 = $s5_pid( 'test-s1', 'A1' );
	$p2 = $s5_pid( 'test-s1', 'A2' );
	$p3 = $s5_pid( 'test-s1', 'A3' );
	$p5 = $s5_pid( 'test-s1', 'A5' );

	$s5_fetch( 'test-s2' );
	$r = $s5_apply( 'test-s2' );
	$check( 3 === $r['shared'] && 2 === $r['created'] && 2 === $r['winner'], 'drugi dobavljač: 3 isti SKU povezana s postojećim, 2 nova SKU kreirana, 2 promijenjena pobjednika', $r );
	$check( $p1 === $s5_pid( 'test-s2', 'A1' ) && 'test-s2' === $s5_winner( $p1 ) && '108' === $s5_price( $p1 ) && 3 === wc_get_product( $p1 )->get_stock_quantity(), 'isti SKU i isti EAN: jedan proizvod; pobjednik po cijeni uz zalihu (90 × 1,2), njegova zaliha', array( $s5_winner( $p1 ), $s5_price( $p1 ) ) );
	$check( $p5 === $s5_pid( 'test-s2', 'A5' ) && '72' === $s5_price( $p5 ) && Normalizer::gtin( '0' . $upc ) === explode( '|', $s5_ean( $p5 ) )[0], 'isti SKU, različiti EAN: isti proizvod, EAN ostaje od owner-a', array( $s5_price( $p5 ), $s5_ean( $p5 ) ) );
	$b7 = $s5_pid( 'test-s2', 'B7' );
	$check( $b7 && $b7 !== $p3 && 'test-s2' === $s5_winner( $b7 ) && 'test-s1' === $s5_winner( $p3 ) && '60' === $s5_price( $p3 ), 'različiti SKU, isti EAN: zasebni proizvodi, svaki sa svojom ponudom', array( $b7, $p3, $s5_price( $p3 ) ) );
	$check( $e3 . '|' === $s5_ean( $p3 ) && '|' . $e3 === $s5_ean( $b7 ), 'isti EAN na drugom SKU-u: WooCommerce GTIN ostaje jedinstven (prvi proizvod), drugi ga čuva u _cbc_ean, bez zaobilaženja provjere', array( $s5_ean( $p3 ), $s5_ean( $b7 ) ) );
	$check( 'test-s1' === $s5_winner( $p2 ) && '120' === $s5_price( $p2 ), 'skuplji drugi dobavljač ne mijenja proizvod', $s5_price( $p2 ) );
	$check( 'CBC test S5 test-s1 A1' === wc_get_product( $p1 )->get_name(), 'sadržaj ostaje od owner-a' );
	$check( $s5_zero( $s5_apply( 'test-s2' ) ) && $s5_zero( $s5_apply( 'test-s1' ) ), 'drugi apply oba dobavljača: 0 promjena, bez duplikata' );

	$modified = get_post_field( 'post_modified', $p2 );
	$s5_fetch( 'test-s2', array( 'A2' => array( $e2, 125, 4 ) ) );
	$r = $s5_apply( 'test-s2' );
	$check( 1 === $r['offer'] && 0 === $r['written'] + $r['winner'] && '120' === $s5_price( $p2 ) && get_post_field( 'post_modified', $p2 ) === $modified, 'izmjena cijene gubitnika: 0 zapisa u Woo', $r );

	$modified = get_post_field( 'post_modified', $p1 );
	$s5_fetch( 'test-s2', array( 'A1' => array( $e1, 80, 3 ) ) );
	$r = $s5_apply( 'test-s2' );
	$check( 1 === $r['written'] && '96' === $s5_price( $p1 ) && get_post_field( 'post_modified', $p1 ) === $modified, 'izmjena cijene pobjednika: točno 1 zapis, post_modified isti', $r );

	$s5_fetch( 'test-s2', array( 'A2' => array( $e2, 130, 4 ) ) );
	$s5_apply( 'test-s2' );
	$s5_fetch( 'test-s2', array( 'A2' => array( $e2, 125, 4 ) ) );
	$s5_apply( 'test-s2' );
	$s5_fetch( 'test-s2', array( 'A2' => array( $e2, 130, 4 ) ) );
	$s5_apply( 'test-s2' );
	$check( 'test-s1' === $s5_winner( $p2 ), 'bez njihanja: promjene gubitnika ne mijenjaju pobjednika' );

	$s5_fetch( 'test-s1', array( 'A2' => array( $e2, 100, 0 ) ) );
	$r = $s5_apply( 'test-s1' );
	$check( 'test-s2' === $s5_winner( $p2 ) && '156' === $s5_price( $p2 ) && 4 === wc_get_product( $p2 )->get_stock_quantity(), 'promjena pobjednika: jeftiniji bez zalihe gubi od skupljeg sa zalihom', array( $r, $s5_price( $p2 ) ) );

	$s5_fetch( 'test-s2', array( 'A2' => array( $e2, 130, 0 ) ) );
	$s5_apply( 'test-s2' );
	$check( 'test-s1' === $s5_winner( $p2 ) && '120' === $s5_price( $p2 ) && 'outofstock' === wc_get_product( $p2 )->get_stock_status(), 'nitko nema zalihu: najniža cijena, proizvod nema na zalihi', $s5_price( $p2 ) );

	$s5_fetch( 'test-s1', array( 'A2' => array( $e2, 100, 5 ) ) );
	$s5_apply( 'test-s1' );
	$s5_fetch( 'test-s2', array( 'A1' => array( $e1, 100, 3 ), 'A2' => array( $e2, 130, 4 ) ) );
	$r       = $s5_apply( 'test-s2' );
	$explain = ( new ConnectByCode\Import\Offers( new ConnectByCode\Import\Offer_Writer() ) )->explain( $p1 );
	$check( 'test-s1' === $s5_winner( $p1 ) && '120' === $s5_price( $p1 ) && 'test-s1' === $explain[0]['supplier'] && str_contains( $explain[0]['_reason'], 'ranije dodan' ), 'neodlučeno (ista cijena i zaliha): ranije dodan dobavljač', array( $s5_winner( $p1 ), $explain[0]['_reason'] ?? '' ) );

	$s5_rules( 'test-s2', 'price', 5 );
	$r       = $s5_apply( 'test-s2' );
	$explain = ( new ConnectByCode\Import\Offers( new ConnectByCode\Import\Offer_Writer() ) )->explain( $p1 );
	$check( 'test-s2' === $s5_winner( $p1 ) && str_contains( $explain[0]['_reason'], 'viši prioritet' ), 'neodlučeno: viši priority pobjeđuje (promjena pravila ponovno bira)', array( $r, $explain[0]['_reason'] ?? '' ) );

	$s5_fetch( 'test-s2', array( 'A1' => array( $e1, 110, 3 ) ) );
	$s5_apply( 'test-s2' );
	$check( 'test-s1' === $s5_winner( $p1 ), 'pravilo price: niža cijena prije prioriteta' );
	$s5_rules( 'test-s1', 'priority', 0 );
	$s5_apply( 'test-s1' );
	$check( 'test-s2' === $s5_winner( $p1 ) && '132' === $s5_price( $p1 ), 'pravilo priority (owner-ovo): viši prioritet uz zalihu pobjeđuje skupljeg', $s5_price( $p1 ) );
	$s5_rules( 'test-s1', 'price', 0 );
	$s5_rules( 'test-s2', 'price', 0 );
	$s5_apply( 'test-s1' );
	$s5_fetch( 'test-s2', array( 'A1' => array( $e1, 80, 3 ) ) );
	$s5_apply( 'test-s2' );
	$check( 'test-s2' === $s5_winner( $p1 ) && '96' === $s5_price( $p1 ), 'zadana pravila vraćena: niža cijena pobjeđuje', $s5_price( $p1 ) );

	$s5_fetch( 'test-s2', array( 'A1' => null ) );
	$r = $s5_apply( 'test-s2' );
	$check( 1 === $r['gone'] && 1 === $r['winner'] && 'test-s1' === $s5_winner( $p1 ) && '120' === $s5_price( $p1 ) && 5 === wc_get_product( $p1 )->get_stock_quantity(), 'nestanak jedne ponude: drugi dobavljač s istim SKU-om preuzima', $r );
	$check( $s5_zero( $s5_apply( 'test-s2' ) ), 'nestali: drugi apply 0 promjena' );

	$s5_fetch( 'test-s2', array( 'A1' => array( $e1, 80, 3 ) ) );
	$r = $s5_apply( 'test-s2' );
	$check( 'test-s2' === $s5_winner( $p1 ) && '96' === $s5_price( $p1 ), 'povratak: ponovno pobjeđuje', $r );

	$s5_off = static function ( array $paths ): void {
		$rules = Rules::for( Profiles::get( 'test-s2' ) );
		$rules->set_excluded( $paths );
		$rules->save();
	};
	$s5_off( array( array( 'cbc-test S5' ) ) );
	$r = $s5_apply( 'test-s2' );
	$check( 'test-s1' === $s5_winner( $p1 ) && '120' === $s5_price( $p1 ) && 5 === wc_get_product( $p1 )->get_stock_quantity() && 'outofstock' === wc_get_product( $s5_pid( 'test-s2', 'B6' ) )->get_stock_status(), 'isključena kategorija kod pobjednika: prelazi na drugog dobavljača, vlastiti nema na zalihi', $r );
	$s5_off( array() );
	$r = $s5_apply( 'test-s2' );
	$check( 'test-s2' === $s5_winner( $p1 ) && '96' === $s5_price( $p1 ) && 'instock' === wc_get_product( $s5_pid( 'test-s2', 'B6' ) )->get_stock_status(), 'ponovno označena: ponovno pobjeđuje', $r );

	$state                              = Profiles::state( 'test-s2' );
	$state['sources']['feed']['blocked'] = 'test';
	Profiles::save_state( 'test-s2', $state );
	$r = $s5_apply( 'test-s2' );
	$check( '' === $r['error'] && 'test-s2' === $s5_winner( $p1 ) && '96' === $s5_price( $p1 ) && 'test-s2' === $s5_winner( $s5_pid( 'test-s2', 'B6' ) ), 'blokiran izvor: zadnje valjane ponude ostaju, pobjednik se ne mijenja zbog greške', $r );
	$state                              = Profiles::state( 'test-s2' );
	$state['sources']['feed']['blocked'] = '';
	$check( empty( $state['released'] ), 'blokiran izvor: ponude se ne otpuštaju (released)' );
	Profiles::save_state( 'test-s2', $state );
	$r = $s5_apply( 'test-s2' );
	$check( 'test-s2' === $s5_winner( $p1 ) && '96' === $s5_price( $p1 ), 'oporavak: ponovno sudjeluje i pobjeđuje', $r );

	$manual = wc_get_product( $p1 );
	$manual->set_regular_price( '999' );
	$manual->save();
	$s5_fetch( 'test-s2', array( 'A1' => null ) );
	$r = $s5_apply( 'test-s2' );
	$check( '999' === $s5_price( $p1 ) && 1 === ( $r['skipped']['manual'] ?? 0 ) && 'test-s1' === $s5_winner( $p1 ), 'ručna cijena ostaje i kad se pobjednik promijeni', $r );

	$s5_fetch( 'test-s3' );
	$r  = $s5_apply( 'test-s3', false );
	$c2 = $s5_pid( 'test-s3', 'C2' );
	$check( 2 === ( $r['skipped']['other_supplier'] ?? 0 ) && 1 === $r['created'] && 0 === $r['shared'] && 'test-s1' === $s5_winner( $p3 ) && $c2 && $c2 !== $p3, 'bez dozvole za dijeljenje: isti SKU preskočen kao other_supplier; drugi SKU s istim EAN-om je vlastiti proizvod', $r );

	$r = $s5_apply( 'test-s3' );
	$check( 2 === $r['shared'] && 0 === $r['created'], 'ranije preskočeni s istim SKU-om sami se povežu; bez novih proizvoda', $r );
	$check( $p3 === $s5_pid( 'test-s3', 'A3' ) && 'test-s3' === $s5_winner( $p3 ) && '48' === $s5_price( $p3 ) && 'CBC test S5 test-s1 A3' === wc_get_product( $p3 )->get_name(), 'SKU bez EAN-a: povezan na postojeći proizvod, pobjeđuje niža cijena, sadržaj ostaje od owner-a', $s5_price( $p3 ) );
	$logged = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::log() . " WHERE supplier LIKE 'test-s%' AND event = 'duplicate_ean'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 0 === $logged && $s5_zero( $s5_apply( 'test-s3' ) ), 'isti EAN na više SKU-ova nije upozorenje (duplicate_ean ne postoji); drugi apply 0 promjena', $logged );

	$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::feed() . " SET data = REPLACE(data, 'S5 test-s3 A3', 'S5 test-s3 A3 novo'), content_hash = %s WHERE supplier = 'test-s3' AND sku = 'CBC-TEST-A3'", md5( 'x' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$r = $s5_apply( 'test-s3' );
	$check( 0 === $r['content'] && 'CBC test S5 test-s1 A3' === wc_get_product( $p3 )->get_name(), 'promjena sadržaja ne-owner-a ne dira proizvod', $r );

	// The same sku at four suppliers, as WooCommerce compares a SKU (no case, no trailing spaces): one product.
	$s5_one = static function ( string $id, string $sku, int $cost, string $extra = '' ) use ( $s5_base, $temp ): void {
		$profile = Profiles::save( array_merge( $s5_base, array( 'id' => $id ) ) );
		( new Fetcher() )->run( $profile, '', true, array( 'feed' => $temp( "<r><p><sku>{$sku}</sku><name>CBC test S5 {$id}</name><cost>{$cost}</cost><stock>1</stock>{$extra}</p></r>" ) ) );
	};
	$s5_one( 'test-k1', 'CBC-TEST-MPN-1', 10 );
	$s5_one( 'test-k2', 'cbc-test-mpn-1 ', 12 );
	$s5_one( 'test-k3', 'CBC-TEST-MPN-1', 11 );
	$s5_one( 'test-k4', 'Cbc-Test-Mpn-1', 8 );
	$k = array_map( $s5_apply, array( 'test-k1', 'test-k2', 'test-k3', 'test-k4' ) );
	$mpn = $s5_pid( 'test-k1', 'MPN-1' );
	$check( 1 === $k[0]['created'] && 3 === $k[1]['shared'] + $k[2]['shared'] + $k[3]['shared'] && 1 === count( array_unique( $wpdb->get_col( "SELECT product_id FROM " . Schema::links() . " WHERE supplier IN ('test-k1','test-k2','test-k3','test-k4')" ) ) ) && 'test-k4' === $s5_winner( $mpn ) && 'CBC-TEST-MPN-1' === wc_get_product( $mpn )->get_sku(), 'isti SKU kod četiri dobavljača (bez EAN-a): jedan proizvod, najniža ponuda pobjeđuje, SKU owner-a', $k ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 0 === array_sum( array_map( static fn( $id ) => $s5_apply( $id )['created'], array( 'test-k1', 'test-k2', 'test-k3', 'test-k4' ) ) ), 'ponovljeni uvoz četiri dobavljača: bez duplikata' );

	// Leading zeros are part of a sku: kept as written, never the same as the sku without them.
	$s5_one( 'test-k5', 'CBC-TEST-007', 10 );
	$s5_one( 'test-k6', 'CBC-TEST-07', 10 );
	$s5_apply( 'test-k5' );
	$k6 = $s5_apply( 'test-k6' );
	$check( 1 === $k6['created'] && 'CBC-TEST-007' === wc_get_product( $s5_pid( 'test-k5', '007' ) )->get_sku() && $s5_pid( 'test-k5', '007' ) !== $s5_pid( 'test-k6', '07' ), 'SKU s vodećim nulama: sačuvan, različit od istog bez nula', $k6 );
	$s5_one( 'test-k10', '00123', 10 );
	$check( '00123' === (string) $wpdb->get_var( "SELECT sku FROM " . Schema::feed() . " WHERE supplier = 'test-k10'" ), 'brojčani SKU s vodećim nulama u stagingu ostaje tekst (00123)' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	// A record without a sku is never staged: no other identifier stands in for it.
	$s5_one( 'test-k7', '', 10, "<ean>{$e4}</ean>" );
	$check( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::feed() . " WHERE supplier = 'test-k7'" ) && 0 === $s5_apply( 'test-k7' )['created'] + $s5_apply( 'test-k7' )['shared'], 'zapis bez SKU-a: ne ulazi u staging, ne traži se preko EAN-a', null ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	// The shop's own products: only the same sku links them (the rule adopt), never the EAN.
	$shop = new WC_Product_Simple();
	$shop->set_name( 'CBC test S5 proizvod trgovine' );
	$shop->set_sku( 'CBC-TEST-SHOP-1' );
	$shop->set_global_unique_id( $gtin( '299000000007' ) );
	$shop_id = $shop->save();
	$s5_one( 'test-k8', 'CBC-TEST-SHOP-2', 10, '<ean>' . $gtin( '299000000007' ) . '</ean>' );
	$k8 = $s5_apply( 'test-k8' );
	$check( 1 === $k8['created'] && $shop_id !== $s5_pid( 'test-k8', 'SHOP-2' ) && 'CBC test S5 proizvod trgovine' === wc_get_product( $shop_id )->get_name(), 'proizvod trgovine s istim EAN-om, drugi SKU: dobavljač stvara svoj proizvod, trgovina netaknuta', $k8 );
	$s5_one( 'test-k9', 'CBC-TEST-SHOP-1', 10 );
	ConnectByCode\Support\Settings::save_custom( 'test-k9', true, array_merge( array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, ConnectByCode\Support\Settings::PRODUCT ), array( 'adopt' => 'offer' ) ) );
	$k9 = $s5_apply( 'test-k9' );
	$check( 1 === $k9['linked'] && 0 === $k9['created'] && $shop_id === $s5_pid( 'test-k9', 'SHOP-1' ) && '12' === $s5_price( $shop_id ) && 'CBC test S5 proizvod trgovine' === wc_get_product( $shop_id )->get_name(), 'povezivanje postojećeg proizvoda trgovine po istom SKU-u (Poveži cijenu i zalihu): cijena 10 × 1,2, naziv ostaje', $k9 );

	// Links an EAN joined under the old rule (Identity), on test suppliers only: the real ones stay.
	$s5_real = $real_state();
	$s5_fetch( 'test-s2', array( 'E9' => array( $e1, 50, 2 ) ) );
	$s5_apply( 'test-s2' );
	$e9 = $s5_pid( 'test-s2', 'E9' );
	$wpdb->update( Schema::links(), array( 'product_id' => $p1, 'owner' => 0 ), array( 'supplier' => 'test-s2', 'sku' => 'CBC-TEST-E9' ) );
	wp_delete_post( $e9, true );
	$s5_ofs = new ConnectByCode\Import\Offers( new ConnectByCode\Import\Offer_Writer() );
	$s5_ofs->touch( $p1 );
	$s5_ofs->settle();
	$plan = ConnectByCode\Import\Identity::plan( array( 'test-s1', 'test-s2', 'test-s3' ) );
	$check( 1 === count( $plan['detach'] ) && 'CBC-TEST-E9' === $plan['detach'][0]['sku'] && 'CBC-TEST-A1' === $plan['detach'][0]['product_sku'] && 1 === $plan['winners'] && 1 === $plan['create'] && 0 === $plan['orders'] && 'test-s2' === $s5_winner( $p1 ), 'migracija: pregled nalazi staru EAN vezu (E9 na proizvodu A1, pobjednik), ništa ne mijenja', $plan );
	$done = ConnectByCode\Import\Identity::apply( array( 'test-s1', 'test-s2', 'test-s3' ) );
	$check( array( 'detached' => 1, 'products' => 1 ) === $done && 0 === $s5_pid( 'test-s2', 'E9' ) && 'test-s1' === $s5_winner( $p1 ) && '999' === $s5_price( $p1 ) && 'CBC test S5 test-s1 A1' === wc_get_product( $p1 )->get_name(), 'migracija: veza uklonjena, proizvod A1 ponovno odlučen (pobjednik test-s1), ručna cijena i sadržaj netaknuti', array( $done, $s5_winner( $p1 ), $s5_price( $p1 ) ) );
	$r = $s5_apply( 'test-s2' );
	$check( 1 === $r['created'] && 'CBC-TEST-E9' === wc_get_product( $s5_pid( 'test-s2', 'E9' ) )->get_sku() && $p1 !== $s5_pid( 'test-s2', 'E9' ), 'nakon migracije: sljedeći ciklus stvara proizvod sa svojim SKU-om', $r );
	$check( ! ConnectByCode\Import\Identity::plan( array( 'test-s1', 'test-s2', 'test-s3' ) )['detach'] && $s5_zero( $s5_apply( 'test-s2' ) ) && array( 'detached' => 0, 'products' => 0 ) === ConnectByCode\Import\Identity::apply( array( 'test-s2' ) ), 'migracija ponovljena: ništa za promijeniti, bez duplikata' );
	$check( array_diff_key( $s5_real, array( 'products' => 1 ) ) === array_diff_key( $real_state(), array( 'products' => 1 ) ), 'migracija testnih dobavljača ne dira veze ni proizvode pravih dobavljača' );

	Profiles::save( array_merge( $s5_base, array( 'id' => 'test-k3', 'currency' => 'XXX' ) ) );
	$k3 = $s5_apply( 'test-k3' );
	$check( str_contains( $k3['error'], 'XXX' ), 'druga valuta od trgovine: apply odbijen', $k3['error'] );

	// Migration v4 on links of its own, inside a transaction that is rolled back: the shop's links stay as they are.
	foreach ( array( 'CBC-TEST-M1', 'CBC-TEST-M2' ) as $sku ) {
		$wpdb->insert( Schema::links(), array( 'supplier' => 'test-mig', 'sku' => $sku, 'product_id' => 1, 'winner' => 0 ) );
	}
	$wpdb->query( 'START TRANSACTION' );
	Schema::migrate_to_4();
	$mig = $wpdb->get_results( 'SELECT sku, winner FROM ' . Schema::links() . " WHERE supplier = 'test-mig' ORDER BY sku", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( 'ROLLBACK' );
	$check( array( '1', '1' ) === array_column( $mig, 'winner' ), 'migracija v4: svaki povezani proizvod ima pobjednika', $mig );
	$check( Schema::VERSION === (int) get_option( Schema::OPTION ) && ! $wpdb->get_var( 'SHOW COLUMNS FROM ' . Schema::links() . " LIKE 'match_key'" ), 'shema v7: veze nemaju ključ spajanja (match_key), samo SKU', null ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	WP_CLI::line( 'Raspored, lock, serije (korak 6)' );

	// Natural schedule: from the cycle's last successful download, never on shared fixed times (Scheduler::due()). No network.
	$s6_net = array_merge( $s5_base['sources'][0], array( 'transport' => 'http', 'url' => 'https://cbc-test.invalid/feed.xml', 'min_interval' => 0 ) );
	$s6_due = Profiles::save( array_merge( $s5_base, array( 'id' => 'test-due', 'sources' => array( $s6_net ) ) ) );
	$s6_key = Recent::key( $s6_due->sources[0], $s6_due );
	Scheduler::save_settings( $s6_due, array( 'enabled' => false, 'offer_interval' => 600, 'content_interval' => 86400 ) );
	$s6_set = static function ( int $fetched ) use ( $s6_net ): void {
		$state                    = Profiles::state( 'test-due' );
		$state['sources']['feed'] = array( 'fetched' => $fetched, 'mapping' => Fetcher::mapping( $s6_net ) );
		Profiles::save_state( 'test-due', $state );
		Scheduler::save_state( 'test-due', array() );
	};
	$s6_t = time() - 120;
	$s6_set( $s6_t );
	$check( $s6_t + 600 === Scheduler::due( $s6_due, 'offer' ), 'raspored: sljedeći dohvat cijena = zadnji uspješan dohvat + 10 min', Scheduler::due( $s6_due, 'offer' ) - $s6_t );
	$check( $s6_t + 86400 === Scheduler::due( $s6_due, 'content' ), 'raspored: sljedeći dohvat kataloga = isto vrijeme sutra (ne ponoć ni početak sata)', Scheduler::due( $s6_due, 'content' ) - $s6_t );
	$s6_set( time() - 5000 );
	$s6_d = Scheduler::due( $s6_due, 'offer' );
	$check( $s6_d >= time() && $s6_d <= time() + Scheduler::RECOVERY, 'raspored: nakon zastoja jedan dohvat uz jitter do 5 min, bez nadoknade propuštenih ciklusa', $s6_d - time() );
	$s6_set( 0 );
	$s6_d = Scheduler::due( $s6_due, 'offer' );
	$check( $s6_d >= time() && $s6_d <= time() + Scheduler::RECOVERY, 'raspored: izvor bez dohvata dohvaća se uz jitter do 5 min', $s6_d - time() );

	// The supplier's limits come first: min_interval after a call (a failed one too), a Retry-After.
	$s6_set( time() - 5000 );
	Recent::claim( $s6_key, 900 );
	Recent::mark( $s6_key, Fetched::failed( 'test' ), time() );
	$check( Scheduler::due( $s6_due, 'offer' ) >= time() + 899, 'raspored: neuspješan poziv troši min_interval dobavljača', Scheduler::due( $s6_due, 'offer' ) - time() );
	$s6_429        = Fetched::failed( 'HTTP 429' );
	$s6_429->after = 1800;
	Recent::mark( $s6_key, $s6_429, time() );
	$check( Recent::wait( $s6_key, 0 ) >= 1799 && Scheduler::due( $s6_due, 'offer' ) >= time() + 1799, 'Retry-After: nijedan poziv izvora prije isteka (i čarobnjak)', Recent::wait( $s6_key, 0 ) );
	$s6_429->after = 3 * DAY_IN_SECONDS;
	Recent::mark( $s6_key, $s6_429, time() - 2 * DAY_IN_SECONDS );
	Recent::claim( 'cbc-test-other', 0 ); // Rewrites the records: one older than a day whose wait runs stays.
	$s6_w = Recent::wait( $s6_key, 0 );
	$check( $s6_w >= 3 * DAY_IN_SECONDS - 2 && Scheduler::due( $s6_due, 'offer' ) >= time() + 3 * DAY_IN_SECONDS - 2, 'Retry-After dulji od 24 h poštuje se cijeli', $s6_w );
	cbc_test_recent_forget( array( 'cbc-test-other' ) );
	cbc_test_forget_calls( 'test-due' );

	// After a WP-Cron or host gap a late regular cycle moves once by a little jitter, without a call; on time it runs exactly.
	$s6_set( time() - 120 );
	Scheduler::save_settings( $s6_due, array( 'enabled' => true ) );
	Scheduler::at( 'test-due', 'offer', time() - 3600 );
	Cycle::handle( 'test-due', 'offer' );
	$s6_in    = Scheduler::pending( 'test-due', 'offer' ) - time();
	$s6_calls = cbc_test_recent_read();
	$check( $s6_in >= 1 && $s6_in <= Scheduler::RECOVERY && ! isset( $s6_calls[ $s6_key ] ), 'oporavak od zastoja: zakašnjeli posao bez poziva, pomaknut za jitter 1–300 s', array( $s6_in, $s6_calls[ $s6_key ] ?? null ) );
	$check( ! Scheduler::recover( 'test-due', 'offer' ), 'oporavak od zastoja: pomaknuti posao kreće bez novog pomaka' );
	Scheduler::at( 'test-due', 'offer', time() - 30 );
	$check( ! Scheduler::recover( 'test-due', 'offer' ), 'redovni posao na vrijeme: bez jittera' );
	Scheduler::save_settings( $s6_due, array( 'enabled' => false ) );
	cbc_test_forget_calls( 'test-due' );

	// One source of both cycles: a regular content cycle uses what the offer cycle staged (here an operator's file, no download), no call.
	$s6_file = $temp( '<r><p><sku>CBC-TEST-SR1</sku><name>CBC test SR</name><cost>10</cost><stock>5</stock></p></r>' );
	( new Fetcher() )->run( $s6_due, '', false, array( 'feed' => $s6_file ) );
	$s6_set( time() - 60 );
	Scheduler::save_settings( $s6_due, array( 'enabled' => true ) );
	$s6_shared = Cycle::step( 'test-due', 'content', Budget::unlimited() );
	$s6_calls  = cbc_test_recent_read();
	$check( 'done' === $s6_shared['status'] && ! isset( $s6_calls[ $s6_key ] ), 'zajednički izvor: ciklus sadržaja bez novog mrežnog poziva', array( $s6_shared, $s6_calls[ $s6_key ] ?? null ) );
	$check( time() - 60 === (int) Scheduler::state( 'test-due' )['content']['fetched'] && abs( Scheduler::pending( 'test-due', 'content' ) - ( time() - 60 + 86400 ) ) < 3, 'zajednički izvor: sadržaj se računa od stvarnog dohvata, sljedeći za 24 h od njega', Scheduler::state( 'test-due' )['content'] );
	Scheduler::save_settings( $s6_due, array( 'enabled' => false ) );
	cbc_test_forget_calls( 'test-due' );
	Profiles::delete( 'test-due' );

	// Lock.
	$s6_a = new Lock( 'test-lock' );
	$s6_b = new Lock( 'test-lock' );
	$check( $s6_a->acquire() && ! $s6_b->acquire(), 'lock: drugi zadatak ne dobiva zauzet lock' );
	$check( Lock::until( 'test-lock' ) > time(), 'lock: vidljiv do isteka' );
	$s6_a->release();
	$check( 0 === Lock::until( 'test-lock' ) && $s6_b->acquire(), 'lock: nakon otpuštanja slobodan' );
	$s6_b->release();
	$s6_dead = new Lock( 'test-lock', -10 );
	$s6_dead->acquire();
	$check( ! $s6_b->acquire(), 'lock: istekli lock čiji vlasnik još radi (drži sesijsku bravu baze) nitko ne preuzima' );
	$s6_dead->release();
	// What a holder whose process ended leaves: its expired row, no session lock (the server freed it with the connection).
	// The old holder itself (it can neither write, extend nor free) is checked in real processes: tests/manual/korak-8-8-2b.sh.
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'cbc_lock_test-lock', ( time() - 10 ) . ':deadholdertoken' ) );
	$check( $s6_b->acquire() && $s6_b->expired && Lock::until( 'test-lock' ) > time(), 'lock: istekli lock (TTL) preuzima drugi zadatak kad vlasnikov proces završi' );
	$s6_b->release();
	Lock::forget( 'test-lock' );

	// Adaptive batches.
	$check( Budget::FIRST_BATCH === Budget::size( 30, INF, 0, 0 ), 'serija: prva serija bez mjerenja' );
	$check( 150 === Budget::size( 30, INF, 0.1, 0 ), 'serija: pola preostalog vremena po izmjerenoj brzini' );
	$check( Budget::MIN_BATCH === Budget::size( 1, INF, 1, 0 ) && Budget::MAX_BATCH === Budget::size( 1000, INF, 0.0001, 0 ), 'serija: granice 10 i 1000' );
	$check( 50 === Budget::size( 1000, 1000000, 0.001, 10000 ), 'serija: ograničena slobodnom memorijom' );
	$check( array( 's' => 0.2, 'b' => 150.0 ) == Budget::learn( array( 's' => 0.3, 'b' => 200 ), 10, 1, 1000 ), 'serija: brzina se uči kao prosjek' );
	$s6_tiny = new Budget( 0.000001 );
	usleep( 10 );
	$check( $s6_tiny->over() && ! Budget::unlimited()->over(), 'budžet: istekao i neograničen' );

	// Backoff.
	$check( array( 300, 600, 1200, 2400, 3600 ) === array_map( static fn( $f ) => Scheduler::retry_delay( 0, $f, 3600 ), array( 1, 2, 3, 4, 5 ) ), 'backoff: 300·2^(f−1), najviše interval' );
	$check( 900 === Scheduler::retry_delay( 900, 1, 3600 ), 'backoff: nikad ispod min_interval' );

	// Retention, on this supplier's entries only.
	$wpdb->query( 'DELETE FROM ' . Schema::log() . " WHERE supplier = 'test-log'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	for ( $i = 0; $i < 12; $i++ ) {
		$wpdb->insert( Schema::log(), array( 'supplier' => 'test-log', 'level' => 'info', 'event' => 'e' . $i, 'message' => 'm', 'created' => gmdate( 'Y-m-d H:i:s', time() - ( $i < 3 ? 40 : 0 ) * DAY_IN_SECONDS - 12 + $i ) ) );
	}
	$s6_pruned = Log::prune( 30, 5, 'test-log' );
	$s6_left   = $wpdb->get_col( 'SELECT event FROM ' . Schema::log() . " WHERE supplier = 'test-log' AND event <> 'log_pruned' ORDER BY id" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$check( 7 === $s6_pruned && array( 'e7', 'e8', 'e9', 'e10', 'e11' ) === $s6_left, 'retencija: stariji od 30 dana i iznad 5 najnovijih obrisani', array( $s6_pruned, $s6_left ) );
	$s6_old = wp_tempnam( 'cbc-feed' );
	touch( $s6_old, time() - 2 * DAY_IN_SECONDS );
	$s6_new = wp_tempnam( 'cbc-feed' );
	Scheduler::sweep();
	$check( ! file_exists( $s6_old ) && file_exists( $s6_new ), 'privremene datoteke starije od 24 h obrisane, novije ostaju' );
	wp_delete_file( $s6_new );

	// Staging resumes by offset within a budget.
	$s6_xml = '';
	for ( $i = 1; $i <= 600; $i++ ) {
		$s6_xml .= "<p><sku>CBC-TEST-R{$i}</sku><name>CBC test R {$i}</name><cost>{$i}</cost><stock>1</stock></p>";
	}
	$s6_big   = $temp( "<r>{$s6_xml}</r>" );
	$s6_prof  = Profiles::save( array_merge( $s5_base, array( 'id' => 'test-resume' ) ) );
	$s6_parts = 0;
	do {
		$s6_r = ( new Fetcher() )->run( $s6_prof, '', true, array( 'feed' => $s6_big ), new Budget( 0.000001 ) )[0];
		$s6_parts += 'partial' === $s6_r['status'] ? 1 : 0;
	} while ( 'partial' === $s6_r['status'] && $s6_parts < 10 );
	$s6_state = Profiles::state( 'test-resume' );
	$check( $s6_parts >= 3 && 'ok' === $s6_r['status'] && 600 === $s6_r['records'] && 600 === $rows( 'test-resume' ), 'staging: veliki feed u više zadataka, nastavak po offsetu', array( $s6_parts, $s6_r ) );
	$check( 1 === (int) $s6_state['run'] && 1 === (int) $s6_state['good_run'] && empty( $s6_state['resume'] ), 'staging: jedan run kroz sve zadatke', $s6_state );
	$s6_state['resume']['feed'] = array( 'file' => '/nonexistent/cbc-feed', 'temporary' => true, 'offset' => 200, 'run' => 2, 'records' => 200, 'skipped' => 0, 'counts' => array(), 'lost' => Fetcher::MAX_LOST - 1 );
	Profiles::save_state( 'test-resume', $s6_state );
	$s6_r = ( new Fetcher() )->run( $s6_prof, '', true, array( 'feed' => $s6_big ) )[0];
	$check( 'failed' === $s6_r['status'] && 'file_lost' === Profiles::state( 'test-resume' )['sources']['feed']['blocked'], 'staging: datoteka izgubljena 3 puta = neuspjeh dohvata', $s6_r );

	// Cycles on a supplier of its own (file source, so no network).
	$s6_items = '';
	foreach ( array( 1, 2, 3 ) as $i ) {
		$s6_items .= "<p><sku>CBC-TEST-CY{$i}</sku><name>CBC test C {$i}</name><cost>10</cost><stock>5</stock></p>";
	}
	$s6_feed = $temp( "<r>{$s6_items}</r>" );
	$s6_src  = array_merge( $s5_base['sources'][0], array( 'path' => $s6_feed ) );
	$s6_cyc  = Profiles::save( array_merge( $s5_base, array( 'id' => 'test-cycle', 'sources' => array( $s6_src ) ) ) );
	$s6_pend = static fn( string $kind ) => Scheduler::pending( 'test-cycle', $kind );

	$check( 'skipped' === Cycle::step( 'test-cycle', 'offer', Budget::unlimited() )['status'], 'isključen raspored: ciklus preskočen' );
	Scheduler::save_settings( $s6_cyc, array( 'enabled' => true, 'offer_interval' => 3600, 'content_interval' => 86400 ) );
	$check( $s6_pend( 'offer' ) > time() && $s6_pend( 'content' ) > time(), 'uključen raspored: oba ciklusa zakazana u Action Scheduleru' );

	$s6_step = Cycle::step( 'test-cycle', 'offer', new Budget( 0.000001 ) );
	$check( 'continue' === $s6_step['status'] && '' !== Scheduler::state( 'test-cycle' )['offer']['phase'], 'ciklus se nastavlja u sljedećem zadatku (kursor spremljen)', $s6_step );
	$s6_view = Progress::view( 'test-cycle' );
	$check( ! $s6_view['busy'] && $s6_view['percent'] > 0 && $s6_view['percent'] < 100 && '' !== $s6_view['phase'], 'napredak zapisan između zadataka ciklusa', $s6_view );
	$check( 'busy' === Cycle::step( 'test-cycle', 'content', Budget::unlimited() )['status'], 'drugi ciklus čeka dok je prvi u tijeku' );
	do {
		$s6_step = Cycle::step( 'test-cycle', 'offer', Budget::unlimited() );
	} while ( 'continue' === $s6_step['status'] );
	$check( 'done' === $s6_step['status'] && 3 === $s6_step['counts']['created'], 'ciklus ponude: 3 kreirano', $s6_step );
	$check( false === get_option( 'cbc_progress_test-cycle' ), 'napredak obrisan na kraju ciklusa' );
	$s6_again = Cycle::step( 'test-cycle', 'offer', Budget::unlimited() );
	$check( 'done' === $s6_again['status'] && 0 === array_sum( $s6_again['counts'] ), 'ponovni ciklus: 0 promjena', $s6_again );

	// Offer and content apart: a new name waits for the content cycle, a new cost does not.
	file_put_contents( $s6_feed, str_replace( array( 'CBC test C 1<', '<cost>10</cost><stock>5</stock></p><p><sku>CBC-TEST-CY2' ), array( 'CBC test C 1 novo<', '<cost>20</cost><stock>5</stock></p><p><sku>CBC-TEST-CY2' ), "<r>{$s6_items}</r>" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$s6_off = Cycle::step( 'test-cycle', 'offer', Budget::unlimited() );
	$s6_p1  = wc_get_product( $s5_pid( 'test-cycle', 'CY1' ) );
	$check( 1 === $s6_off['counts']['offer'] && 0 === $s6_off['counts']['content'] && 'CBC test C 1' === $s6_p1->get_name(), 'ciklus ponude: cijena da, sadržaj ne', $s6_off );
	$s6_con = Cycle::step( 'test-cycle', 'content', Budget::unlimited() );
	$check( 'done' === $s6_con['status'] && 1 === $s6_con['counts']['content'] && 0 === $s6_con['counts']['offer'] && 'CBC test C 1 novo' === wc_get_product( $s6_p1->get_id() )->get_name(), 'ciklus sadržaja: sadržaj da, cijena ne', $s6_con );

	// Lock held elsewhere.
	$s6_hold = new Lock( 'test-cycle' );
	$s6_hold->acquire();
	$s6_busy = Cycle::step( 'test-cycle', 'offer', Budget::unlimited(), true );
	$s6_hold->release();
	$check( 'busy' === $s6_busy['status'] && $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::log() . " WHERE supplier = 'test-cycle' AND event = 'lock_busy'" ) > 0, 'zauzet lock: preskočeno i zapisano u log' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

	// Failures until the pause, then recovery.
	$s6_bad = Profiles::save( array_merge( $s5_base, array( 'id' => 'test-cycle', 'sources' => array( array_merge( $s6_src, array( 'path' => '/nonexistent/cbc-test.xml' ) ) ) ) ) );
	$s6_fail = array();
	$s6_got  = (int) Profiles::state( 'test-cycle' )['sources']['feed']['fetched'];
	for ( $i = 1; $i <= Scheduler::MAX_FAILURES; $i++ ) {
		$s6_fail[] = Cycle::step( 'test-cycle', 'offer', Budget::unlimited(), true )['status'];
		if ( 1 === $i ) {
			$s6_in = $s6_pend( 'offer' ) - time();
			$check( $s6_in >= Scheduler::RETRY - 2 && $s6_in <= Scheduler::RETRY + 60, 'prva greška: novi pokušaj za 300 s uz mali jitter (najviše 60 s)', $s6_in );
			$check( $s6_got > 0 && $s6_got === (int) Profiles::state( 'test-cycle' )['sources']['feed']['fetched'], 'neuspješan dohvat ne mijenja vrijeme zadnjeg uspješnog dohvata', array( $s6_got, Profiles::state( 'test-cycle' )['sources']['feed'] ) );
		}
	}
	$s6_cs = Scheduler::state( 'test-cycle' )['offer'];
	$check( array_fill( 0, 5, 'failed' ) === $s6_fail && 5 === $s6_cs['failures'] && $s6_cs['paused'], 'pet uzastopnih grešaka: pauza', $s6_cs );
	$check( 0 === $s6_pend( 'offer' ) && isset( Alerts::all()['test-cycle']['paused'] ), 'pauza: nema zakazanog ciklusa, upozorenje postavljeno' );
	$check( 'skipped' === Cycle::step( 'test-cycle', 'offer', Budget::unlimited() )['status'], 'pauza: zakazani ciklus se preskače' );
	Profiles::save( array_merge( $s5_base, array( 'id' => 'test-cycle', 'sources' => array( $s6_src ) ) ) );
	$s6_ok = Cycle::step( 'test-cycle', 'offer', Budget::unlimited(), true );
	$s6_cs = Scheduler::state( 'test-cycle' )['offer'];
	$check( 'done' === $s6_ok['status'] && 0 === $s6_cs['failures'] && ! $s6_cs['paused'] && ! isset( Alerts::all()['test-cycle']['paused'] ) && $s6_pend( 'offer' ) > time(), 'uspješan ručni run: brojač na 0, pauza skinuta, ciklus zakazan', array( $s6_ok, $s6_cs ) );

	// Missing configuration.
	$s6_cfg = Profiles::save( array_merge( $s5_base, array( 'id' => 'test-cycle-cfg', 'vars' => array( 'token' => array( 'secret' => true ) ), 'sources' => array( array_merge( $s6_src, array( 'path' => '{token}' ) ) ) ) ) );
	$s6_r   = Cycle::step( 'test-cycle-cfg', 'offer', Budget::unlimited(), true );
	$check( 'skipped' === $s6_r['status'] && $s6_r['retry'] && isset( Alerts::all()['test-cycle-cfg']['config'] ), 'nepotpuna konfiguracija: preskočeno s upozorenjem', $s6_r );

	// Interval never below min_interval; disabling unschedules.
	Profiles::save( array_merge( $s5_base, array( 'id' => 'test-cycle', 'sources' => array( array_merge( $s6_src, array( 'min_interval' => 7200 ) ) ) ) ) );
	$check( 7200 === Scheduler::settings( Profiles::get( 'test-cycle' ) )['offer'], 'interval nije manji od min_interval izvora' );
	Scheduler::save_settings( Profiles::get( 'test-cycle' ), array( 'enabled' => false ) );
	$check( 0 === $s6_pend( 'offer' ) + $s6_pend( 'content' ), 'isključivanje uklanja zakazane cikluse' );
	cbc_test_forget_calls( 'test-cycle' );
	Profiles::delete( 'test-cycle' );
	$check( ! isset( Alerts::all()['test-cycle'] ) && ! get_option( 'cbc_cycle_test-cycle' ), 'brisanje dobavljača briše stanje rasporeda i upozorenja' );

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

	WP_CLI::line( 'Sučelje: zaštita akcija (korak 7)' );

	require_once __DIR__ . '/admin-harness.php';

	Profiles::save( array( 'id' => 'test-ui', 'sources' => array( array( 'id' => 'feed', 'transport' => 'file', 'path' => 'x.json', 'format' => 'json', 'fields' => array( 'sku' => 'id' ) ) ) ) );

	$ui_admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
	$ui_calls = array(
		'cbc_progress' => array( array( Supplier_List::class, 'progress' ), array( 'ids' => array( 'test-ui' ) ) ),
		'cbc_run'      => array( array( Supplier_List::class, 'run' ), array( 'supplier' => 'test-ui', 'kind' => 'offer' ) ),
		'pauza'        => array( array( Supplier_List::class, 'pause' ), array( 'cbc_suppliers' => array( 'test-ui' ), 'cbc_paused' => '1' ) ),
		'brisanje'     => array( array( Supplier_List::class, 'delete' ), array( 'cbc_suppliers' => array( 'test-ui' ), 'cbc_products' => 'keep' ) ),
		'čarobnjak'    => array( array( \ConnectByCode\Admin\Wizard::class, 'start' ), array( 'template' => 'custom', 'values' => array( 'name' => 'Test UI', 'url' => 'https://example.invalid/f.json' ) ) ),
		'spremanje'    => array( array( \ConnectByCode\Admin\Wizard::class, 'save' ), array( 'token' => 'x', 'margin' => '10' ) ),
		'dobavljač'    => array( array( \ConnectByCode\Admin\Supplier_Page::class, 'save' ), array( 'cbc_supplier' => 'test-ui', 'cbc_section' => 'schedule', 'offer' => 600, 'content' => 600 ) ),
	);

	foreach ( $ui_calls as $ui_name => $ui_call ) {
		$ui_out  = cbc_test_call( $ui_call[0], $ui_call[1], 0, true )['status'];
		$ui_bare = cbc_test_call( $ui_call[0], $ui_call[1], $ui_admin )['status'];
		$check( 403 === $ui_out && 403 === $ui_bare, "{$ui_name}: odbijeno bez prijave i bez noncea", array( $ui_out, $ui_bare ) );
	}

	$check( isset( Profiles::all()['test-ui'] ) && empty( Scheduler::state( 'test-ui' )['offer']['queued'] ), 'odbijene akcije ništa ne mijenjaju' );
	$check( 400 === cbc_test_call( $ui_calls['cbc_run'][0], array( 'supplier' => 'test-ui', 'kind' => 'drop' ), $ui_admin, true )['status'], 'cbc_run: nepoznata vrsta odbijena' );
	$ui_ok = cbc_test_call( $ui_calls['cbc_progress'][0], array( 'ids' => array( 'test-ui', '../x', 'nepostoji' ) ), $ui_admin, true );
	$check( 200 === $ui_ok['status'] && array( 'test-ui' ) === array_keys( (array) ( $ui_ok['json']['data'] ?? array() ) ), 'cbc_progress: samo postojeći dobavljači', $ui_ok['json'] );
	// Only probes this call would add count: one an open wizard or an earlier run left waiting is not this test's.
	$ui_probes = static fn() => as_get_scheduled_actions( array( 'hook' => \ConnectByCode\Admin\Probe::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'ids' );
	$ui_before = $ui_probes();
	$ui_ok     = cbc_test_call( $ui_calls['čarobnjak'][0], array( 'template' => 'custom', 'values' => array( 'name' => 'Test UI', 'url' => 'file:///etc/passwd' ) ), $ui_admin, true );
	$check( 400 === $ui_ok['status'] && ! array_diff( $ui_probes(), $ui_before ), 'čarobnjak: adresa koja nije http(s) odbijena, proba nije zakazana', $ui_ok['json'] );
	wp_set_current_user( 0 );

} catch ( \Throwable $e ) {
	++$cbc_failed;
	WP_CLI::line( sprintf( '  FAIL  izuzetak, ostatak testova preskočen: %s: %s (%s:%d)', get_class( $e ), $e->getMessage(), basename( $e->getFile() ), $e->getLine() ) );
} finally {
	$cleanup();

	foreach ( $cbc_tmp as $file ) {
		wp_delete_file( $file );
	}
}

WP_CLI::line( 'Pravi dobavljači nakon testova' );
$real_after = $real_state();
$check( $real_before === $real_after, sprintf( 'broj proizvoda (%d) i veze pravih dobavljača (%s) nepromijenjeni', $real_before['products'], (string) wp_json_encode( $real_before['links'] ) ), array( $real_before, $real_after ) );

$cbc_done = true;

WP_CLI::line( '' );

if ( $cbc_failed ) {
	WP_CLI::error( "{$cbc_failed} neuspješnih, {$cbc_passed} uspješnih provjera." );
}

WP_CLI::success( "Sve provjere prošle ({$cbc_passed})." );
