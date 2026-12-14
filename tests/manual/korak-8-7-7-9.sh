#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7.9 (univerzalno spajanje izvora i referentni podaci): dodatni izvor
# povezuje se s glavnim ili bilo kojim drugim izvorom (ključ ovog izvora = ključ povezanog izvora), u
# lancu do Profile::MAX_DEPTH razina, bez krugova; obrada ide po ovisnostima. Povezani izvor je indeks
# (ne stvara, ne povezuje i ne povlači proizvode); 1:1, 1:n i n:1, prazni i nepovezani identifikatori,
# proturječne vrijednosti se ne upisuju; neuspjeli referentni izvor ništa ne briše; promjena veze
# obrađuje se iz lokalnih kopija bez mreže; prijedlog veze i primjer istog proizvoda kroz sve razine;
# novi uzorak zadržava testirane, nespremljene izvore; SFTP provjera ključa ista pri uređivanju i
# dodavanju; performanse na velikom izvoru.
#
# U trgovinu piše samo vlastite podatke: dobavljači test-k8779*, SKU CBC-TEST-K8779-* samo u stagingu
# (bez uvoza u WooCommerce), nacrti ove provjere. Nijedan HTTP zahtjev ne izlazi (filtar ih odbija i
# broji). Ograničenja poziva (cbc_recent): vraćaju se samo zapisi ove provjere; zapisi stvarnih izvora
# se ne pišu. Globalne postavke, uloge, pravi dobavljači i korisničke datoteke se ne diraju.
#
# Opcionalno --also MAPA: kopije stvarnih ALSO datoteka (catalog.xml, cnet-product.zip,
# cnet-text.zip, apoc-en.txt, apoc-hr.txt); provjera ih još jednom kopira u privremenu mapu i čita samo
# te kopije, na testnom dobavljaču s mapiranjem ALSO-a (samo čitanje profila). Bez mape taj dio se
# preskače.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-9.sh                  # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-9.sh --reset          # ukloni ostatke, pa provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-9.sh --also ~/kopije  # i stvarni podaci
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0
ALSO=""

while [ $# -gt 0 ]; do
	case "$1" in
		--reset) RESET=1 ;;
		--also) ALSO="$(cd "${2:?--also traži mapu}" && pwd)" || exit 2; shift ;;
		*) echo "Nepoznat argument: $1 (dopušteno: --reset, --also MAPA)" >&2; exit 2 ;;
	esac
	shift
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak8779)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k8779.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\Recent;

global $wpdb;

[ $work, $reset, $also ] = array_pad( $args, 3, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info  = static fn( string $text ) => printf( "INFO  %s\n", $text );
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$id    = 'test-k8779';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
$feed  = Schema::feed();

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$profiles = get_option( 'cbc_profiles' );
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$products = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// The call limits as they are: only this check's records go back (tests/recent-guard.php).
cbc_test_recent_start( "{$work}/recent.backup" );

// No request leaves the shop: every HTTP call is refused and counted.
$calls = 0;
add_filter(
	'pre_http_request',
	static function () use ( &$calls ) {
		++$calls;

		return new \WP_Error( 'http_request_failed', 'CBC test K8779: bez HTTP zahtjeva' );
	},
	1
);

$kept_keys = array();
$tokens    = array();
$clean     = static function () use ( $wpdb, $feed, &$kept_keys, &$tokens ): void {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	// The user's sample pointers of the test supplier (the sample and the last valid one kept meanwhile).
	foreach ( array( '', 'kept_' ) as $kind ) {
		delete_transient( 'cbc_sample_' . $kind . get_current_user_id() . '_test-k8779-s' );
	}
	foreach ( array_keys( Profiles::all() ) as $pid ) {
		if ( str_starts_with( (string) $pid, 'test-k8779' ) ) {
			while ( Staging::forget( (string) $pid, 5000 ) ) {
				continue;
			}
			Profiles::delete( (string) $pid );
		}
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k8779%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	array_map( static fn( $key ) => wp_delete_file( Certs::dir() . "/feed-{$key}.bin" ), array_unique( $kept_keys ) );
};

$write = static function ( string $name, array $rows ) use ( $work ): string {
	$path = "{$work}/{$name}";
	file_put_contents( $path, implode( "\n", array_map( static fn( $r ) => implode( ';', $r ), $rows ) ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $path;
};
$row = static function ( string $sku, string $supplier = 'test-k8779' ) use ( $wpdb, $feed ): array {
	return (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $supplier, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
};
$count = static fn( string $supplier ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s", $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}

	return '';
};
$has = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;

// Sources of the test supplier: a catalog, a source joined by the main sku and a chain of two linked sources.
$src = static fn( string $sid, array $fields, array $link = array() ) => array(
	'id'        => $sid,
	'name'      => ucfirst( $sid ),
	'transport' => 'http',
	'url'       => "https://k8779.example.com/{$sid}.csv",
	'format'    => 'csv',
	'fields'    => $fields,
) + ( $link ? array( 'link' => $link ) : array() );
$data = static fn( array $over = array() ) => array(
	'id'      => 'test-k8779',
	'name'    => 'CBC test K8779',
	'sources' => array(
		$src( 'catalog', array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ) ),
		$src( 'prices', array( 'sku' => 'sku', 'brand' => 'brand' ) ),
		$src( 'text', array( 'sku' => 'id', 'description' => 'description' ), $over['text'] ?? array( 'source' => 'catalog', 'to' => 'mt' ) ),
		$src( 'media', array( 'sku' => 'img', 'gallery' => 'url' ), $over['media'] ?? array( 'source' => 'text', 'to' => 'img' ) ),
	),
);

$p  = static fn( int $i ) => "CBC-TEST-K8779-{$i}";
$files = array(
	'catalog' => $write(
		'catalog.csv',
		array(
			array( 'sku', 'name', 'cost', 'stock', 'mt', 'mt2' ),
			array( $p( 1 ), 'P1', '10', '5', 'T1', '' ),
			array( $p( 2 ), 'P2', '20', '5', 'T2', '' ),
			array( $p( 3 ), 'P3', '30', '5', 'T2', '' ),
			array( $p( 4 ), 'P4', '40', '5', '', 'T1' ),
			array( $p( 5 ), 'P5', '50', '5', 'T9', '' ),
			array( $p( 6 ), 'P6', '60', '5', 'T6', '' ),
			array( $p( 7 ), 'P7', '70', '5', 't1', '' ),
		)
	),
	'prices'  => $write( 'prices.csv', array( array( 'sku', 'brand' ), array( $p( 1 ), 'Marka A' ), array( $p( 2 ), 'Marka B' ) ) ),
	'text'    => $write(
		'text.csv',
		array(
			array( 'id', 'description', 'img' ),
			array( 'T1', 'Opis 1', 'I1' ),
			array( 'T2', 'Opis 2', 'I2' ),
			array( 'T6', 'Opis 6a', 'I6' ),
			array( 'T6', 'Opis 6b', 'I6' ),
			array( 'T8', 'Opis 8', 'I8' ),
		)
	),
	'media'   => $write(
		'media.csv',
		array(
			array( 'img', 'url' ),
			array( 'I1', 'https://img.example.com/1a.jpg' ),
			array( 'I1', 'https://img.example.com/1b.jpg' ),
			array( 'I2', 'https://img.example.com/2.jpg' ),
			array( 'I6', 'https://img.example.com/6.jpg' ),
			array( 'I8', 'https://img.example.com/8.jpg' ),
		)
	),
);

if ( '1' === $reset ) {
	$clean();
	$info( 'uklonjeni ostaci prethodnog pokretanja (test-k8779*)' );
}

try {
	echo "== 1. Model veza (Profile): provjere i redoslijed\n";
	$profile = Profile::from_array( $data() );
	$check( 'redoslijed obrade po ovisnostima (roditelj prije djeteta)', 'catalog,prices,text,media', implode( ',', array_column( $profile->sources, 'id' ) ) );
	$check( 'roditelj bilježi ključ za povezane izvore (capture)', '{"text":"mt"}/{"media":"img"}', wp_json_encode( $profile->source_by_id( 'catalog' )['capture'] ) . '/' . wp_json_encode( $profile->source_by_id( 'text' )['capture'] ) );
	$check( 'povezani izvori nisu katalog (ne stvaraju ni ne povlače proizvode)', 'catalog,prices', implode( ',', $profile->catalog_sources() ) );
	$rev = $data();
	$rev['sources'] = array( $rev['sources'][0], $rev['sources'][3], $rev['sources'][2], $rev['sources'][1] );
	$check( 'redoslijed ne ovisi o redoslijedu dodavanja (slike dodane prije teksta idu poslije njega)', 'catalog,text,prices,media', implode( ',', array_column( Profile::from_array( $rev )->sources, 'id' ) ) );
	$direct = Profile::from_array( $data( array( 'text' => array( 'source' => 'catalog', 'to' => 'sku' ) ) ) );
	$check( 'veza na glavni izvor po njegovoj šifri = izravno spajanje po SKU-u', '[]', wp_json_encode( $direct->source_by_id( 'text' )['link'] ) );
	$check( 'krug veza odbijen', 'da', $has( $throws( static fn() => Profile::from_array( $data( array( 'text' => array( 'source' => 'media', 'to' => 'x' ) ) ) ) ), 'krug' ) );
	$check( 'veza na samog sebe odbijena', 'da', $has( $throws( static fn() => Profile::from_array( $data( array( 'text' => array( 'source' => 'text', 'to' => 'id' ) ) ) ) ), 'nije ispravan' ) );
	$check( 'veza na nepostojeći izvor odbijena', 'da', $has( $throws( static fn() => Profile::from_array( $data( array( 'text' => array( 'source' => 'nema', 'to' => 'id' ) ) ) ) ), 'nije ispravan' ) );
	$main = $data();
	$main['sources'][0]['link'] = array( 'source' => 'text', 'to' => 'id' );
	$check( 'glavni izvor se ne povezuje', 'da', $has( $throws( static fn() => Profile::from_array( $main ) ), 'glavni izvor' ) );
	$deep = array( 'id' => 'test-k8779-deep', 'sources' => array( $src( 'catalog', array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ) ) ) );
	for ( $i = 1; $i <= Profile::MAX_DEPTH + 1; $i++ ) {
		$deep['sources'][] = $src( "l{$i}", array( 'sku' => 'id' ), array( 'source' => 1 === $i ? 'catalog' : 'l' . ( $i - 1 ), 'to' => 'next' ) );
	}
	$check( 'lanac duži od ' . Profile::MAX_DEPTH . ' razina odbijen', 'da', $has( $throws( static fn() => Profile::from_array( $deep ) ), 'razina' ) );
	array_pop( $deep['sources'] );
	$check( 'lanac od ' . Profile::MAX_DEPTH . ' razina prihvaćen', '', $throws( static fn() => Profile::from_array( $deep ) ) );
	$check( 'ovisni izvori, i kroz lanac (prikaz pri promjeni ili uklanjanju)', 'text,media/media/', implode( ',', Profile::dependents( $data()['sources'], 'catalog' ) ) . '/' . implode( ',', Profile::dependents( $data()['sources'], 'text' ) ) . '/' . implode( ',', Profile::dependents( $data()['sources'], 'media' ) ) );
	$check( 'uklanjanje izvora koji drugi koriste odbijeno, s nazivima', 'da', $has( $throws( static fn() => Source_Edit::remove( $data(), 'text' ) ), 'Ovaj izvor koriste povezani izvori: Media' ) );
	$check( 'uklanjanje zadnjeg u lancu dopušteno', 'catalog,prices,text', implode( ',', array_column( Source_Edit::remove( $data(), 'media' )['sources'], 'id' ) ) );
	$check( 'Mapiranje: krug veza odbijen', 'da', $has( $throws( static fn() => Field_Map::apply( $data()['sources'], array(), array( 'text' => array( 'link' => array( 'source' => 'media', 'to' => 'url' ) ) ) ) ), 'krug' ) );

	echo "== 2. Staging i razrješavanje (bez mreže)\n";
	Profiles::save( $data() );
	$profile = Profiles::get( $id );
	$t0      = microtime( true );
	$res     = ( new Fetcher() )->run( $profile, '', false, $files );
	$check( 'svi izvori obrađeni iz datoteka', 'ok,ok,ok,ok', implode( ',', array_column( $res, 'status' ) ) );
	$done = Resolver::run( Profiles::get( $id ) );
	$check( 'razrješavanje dovršeno u jednom prolazu', 'da', $yn( $done ) );
	$check( 'proizvodi samo iz glavnog izvora (povezani izvori ne stvaraju proizvode)', 7, $count( $id ) );
	$check( 'indeks povezanog izvora: po identifikatoru jedan red (T1,T2,T6,T8 / I1,I2,I6,I8)', '4/4', $count( Staging::index( $id, 'text' ) ) . '/' . $count( Staging::index( $id, 'media' ) ) );
	$d = array_map( $row, array_combine( range( 1, 7 ), array_map( $p, range( 1, 7 ) ) ) );
	$check( 'izravno spajanje po SKU-u (brand) ostaje', 'Marka A/Marka B/-', ( $d[1]['brand'] ?? '-' ) . '/' . ( $d[2]['brand'] ?? '-' ) . '/' . ( $d[3]['brand'] ?? '-' ) );
	$check( '1:1 kroz povezani izvor (opis)', 'Opis 1', $d[1]['description'] ?? '-' );
	$check( 'n:1 (dva proizvoda dijele tekst)', 'Opis 2/Opis 2', ( $d[2]['description'] ?? '-' ) . '/' . ( $d[3]['description'] ?? '-' ) );
	$check( 'više razina + 1:n (galerija iz dva zapisa slike)', 'https://img.example.com/1a.jpg,https://img.example.com/1b.jpg', implode( ',', (array) ( $d[1]['gallery'] ?? array() ) ) );
	$check( 'prazan identifikator: bez vrijednosti', '-/-', ( $d[4]['description'] ?? '-' ) . '/' . implode( ',', (array) ( $d[4]['gallery'] ?? array( '-' ) ) ) );
	$check( 'nepovezan identifikator: bez vrijednosti', '-', $d[5]['description'] ?? '-' );
	$check( 'proturječne vrijednosti se ne biraju nasumično (opis prazan), ostalo ide', '-/https://img.example.com/6.jpg', ( $d[6]['description'] ?? '-' ) . '/' . implode( ',', (array) ( $d[6]['gallery'] ?? array() ) ) );
	$check( 'identifikator bez razlike velikih i malih slova (t1 = T1)', 'Opis 1', $d[7]['description'] ?? '-' );
	$links = Profiles::state( $id )['links'] ?? array();
	$check( 'brojevi po izvoru u stanju (povezano / bez zapisa / proturječno)', 'da', $yn( isset( $links['counts']['text'] ) ) );
	$info( 'brojevi: ' . wp_json_encode( $links['counts'] ?? array() ) );
	$check( 'bez HTTP zahtjeva', 0, $calls );

	echo "== 3. Promjena veze bez mrežnog dohvata (lokalne kopije)\n";
	$profile = Profiles::get( $id );
	foreach ( $profile->sources as $s ) {
		$copy = wp_tempnam( 'cbc-k8779' );
		copy( $files[ $s['id'] ], $copy );
		$kept_keys[] = Recent::key( $s, $profile );
		Recent::keep( Recent::key( $s, $profile ), new Fetched( Fetched::OK, $copy ) );
		wp_delete_file( $copy );
	}
	$waits = static fn() => implode( ',', array_map( static fn( $k ) => Recent::wait( $k, 600 ), $kept_keys ) );
	$before_waits = $waits();
	Profiles::save( $data( array( 'text' => array( 'source' => 'catalog', 'to' => 'mt2' ) ) ) );
	$profile = Profiles::get( $id );
	$check( 'nakon promjene veze zastarjeli su roditelj i dijete', 'catalog,text', implode( ',', Fetcher::stale( $profile ) ) );
	$res  = ( new Fetcher() )->run( $profile, '', false, array(), null, true );
	$done = Resolver::run( Profiles::get( $id ) );
	$check( 'lokalna obrada: samo zastarjeli izvori iz lokalne kopije', 'ok,skipped,ok,skipped', implode( ',', array_column( $res, 'status' ) ) );
	$check( 'nova veza vrijedi (P4 po mt2 = T1), stara je uklonjena (P1 bez opisa)', 'Opis 1/-', ( $row( $p( 4 ) )['description'] ?? '-' ) . '/' . ( $row( $p( 1 ) )['description'] ?? '-' ) );
	$check( 'slike lanca prate novu vezu', 'https://img.example.com/1a.jpg,https://img.example.com/1b.jpg/-', implode( ',', (array) ( $row( $p( 4 ) )['gallery'] ?? array() ) ) . '/' . implode( ',', (array) ( $row( $p( 1 ) )['gallery'] ?? array( '-' ) ) ) );
	$check( 'bez HTTP zahtjeva i bez potrošenog ograničenja poziva', '0/' . $before_waits, $calls . '/' . $waits() );
	$check( 'izvori bez promjene ostaju (brand i dalje)', 'Marka A', $row( $p( 1 ) )['brand'] ?? '-' );

	echo "== 4. Neuspješan referentni izvor ne briše ranije vrijednosti\n";
	Profiles::save( $data() );
	( new Fetcher() )->run( Profiles::get( $id ), '', false, $files );
	Resolver::run( Profiles::get( $id ) );
	$broken = $write( 'broken.csv', array() );
	$res    = ( new Fetcher() )->run( Profiles::get( $id ), 'text', false, array( 'text' => $broken ) );
	Resolver::run( Profiles::get( $id ) );
	$check( 'neuspjeli izvor: greška, indeks i opisi ostaju', 'failed/4/Opis 1/7', ( $res[0]['status'] ?? '-' ) . '/' . $count( Staging::index( $id, 'text' ) ) . '/' . ( $row( $p( 1 ) )['description'] ?? '-' ) . '/' . $count( $id ) );

	echo "== 5. Postojeći dobavljači bez promjene\n";
	$stale = array();
	foreach ( array_keys( (array) $profiles ) as $pid ) {
		if ( ! str_starts_with( (string) $pid, 'test-' ) ) {
			$rp = Profiles::get( (string) $pid );
			$has_link = $rp ? array_filter( $rp->sources, static fn( $s ) => (bool) $s['link'] ) : array();
			$stale[] = $pid . ':' . ( $rp ? ( $has_link ? 'veza' : 'bez veze' ) : 'ne učitava se' );
		}
	}
	$check( 'pravi profili se učitavaju', '', implode( ',', array_filter( $stale, static fn( $s ) => str_ends_with( $s, 'ne učitava se' ) ) ) );
	$info( 'pravi dobavljači: ' . implode( ', ', $stale ) );
	foreach ( glob( CBC_PATH . 'profiles/*.json' ) as $tpl ) {
		$t = json_decode( (string) file_get_contents( $tpl ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$check( 'predložak ' . basename( $tpl ) . ' se učitava i nema veza', '0', $throws( static fn() => Profile::from_array( $t ) ) ?: count( array_filter( Profile::from_array( $t )->sources, static fn( $s ) => (bool) $s['link'] ) ) );
	}

	echo "== 6. Prijedlog veze i primjer istog proizvoda (proba čarobnjaka iz lokalnih datoteka)\n";
	wp_set_current_user( $admin );
	$draft_data = $data();
	// Enough records for a suggestion (Probe::JOIN_MIN): 40 products share 30 texts (n:1), each text one picture record or two (1:n).
	$big = array(
		'catalog' => $write( 'p-catalog.csv', array_merge( array( array( 'sku', 'name', 'cost', 'stock', 'mt' ) ), array_map( static fn( $i ) => array( 'CBC-TEST-K8779-' . ( 100 + $i ), "P{$i}", '10', '5', 'TX' . ( $i % 30 ) ), range( 0, 39 ) ) ) ),
		'prices'  => $write( 'p-prices.csv', array_merge( array( array( 'sku', 'brand' ) ), array_map( static fn( $i ) => array( 'CBC-TEST-K8779-' . ( 100 + $i ), 'Marka' ), range( 0, 39 ) ) ) ),
		'text'    => $write( 'p-text.csv', array_merge( array( array( 'id', 'description', 'img' ) ), array_map( static fn( $i ) => array( "TX{$i}", "Opis {$i}", "IMG{$i}" ), range( 0, 34 ) ) ) ),
		'media'   => $write( 'p-media.csv', array_merge( array( array( 'img', 'url' ) ), array_map( static fn( $i ) => array( 'IMG' . ( $i % 30 ), "https://img.example.com/{$i}.jpg" ), range( 0, 44 ) ) ) ),
	);
	foreach ( $draft_data['sources'] as &$s ) {
		$s = array_merge( $s, array( 'transport' => 'file', 'url' => '', 'path' => $big[ $s['id'] ] ) );
		unset( $s['link'] );
	}
	unset( $s );
	$draft_data['sources'][2]['fields'] = array( 'description' => 'description' );
	$draft_data['sources'][3]['fields'] = array( 'gallery' => 'url' );
	$token    = Probe::start( $draft_data, array(), true );
	$tokens[] = $token;
	cbc_test_probe( $token );
	$dr = get_transient( Probe::DRAFT . $token );
	$lk = (array) ( $dr['probe']['linking']['checks'] ?? array() );
	$info( 'proba: ' . ( $dr['probe']['status'] ?? '-' ) . ' ' . ( $dr['probe']['message'] ?? '' ) );
	// The text's ids are as often a value of the catalog's mt as its pictures are of its img: two links fit as well, the user confirms.
	$check( 'prijedlog za tekst: najbolje catalog.mt (30 od 35), uz podjednaku drugu vezu traži potvrdu', 'ambiguous/catalog/mt/id/media', ( $lk['text']['status'] ?? '-' ) . '/' . ( $lk['text']['source'] ?? '-' ) . '/' . ( $lk['text']['to'] ?? '-' ) . '/' . ( $lk['text']['key'] ?? '-' ) . '/' . implode( ',', array_column( (array) ( $lk['text']['close'] ?? array() ), 'source' ) ) );
	$check( 'nejasan prijedlog se ne upisuje sam (tekst bez veze)', '[]', wp_json_encode( Probe::profile( $dr )->source_by_id( 'text' )['link'] ) );
	$info( 'tekst: ' . Probe::link_text( (array) ( $lk['text'] ?? array() ), array_column( $draft_data['sources'], 'name', 'id' ) ) );
	$info( 'slike: ' . Probe::link_text( (array) ( $lk['media'] ?? array() ), array_column( $draft_data['sources'], 'name', 'id' ) ) );
	$check( 'prijedlog se ne prihvaća na malom broju podudaranja bez potvrde', 'da', $yn( 'ok' !== ( $lk['media']['status'] ?? 'ok' ) || 'img' === ( $lk['media']['to'] ?? '' ) ) );
	$ex = (array) ( $dr['probe']['example']['pool'][0] ?? array() );
	$check( 'primjer bez veze: povezani izvori jasno bez zapisa', '{}/{}', wp_json_encode( $ex['found']['text'] ?? null ) . '/' . wp_json_encode( $ex['found']['media'] ?? null ) );
	// The user chooses the links (as in the component): the example follows them, one product on every level.
	foreach ( $dr['profile']['sources'] as &$s ) {
		if ( 'text' === $s['id'] ) {
			$s['fields'] = array( 'sku' => 'id' ) + $s['fields'];
			$s['link']   = array( 'source' => 'catalog', 'to' => 'mt' );
		} elseif ( 'media' === $s['id'] ) {
			$s['fields'] = array( 'sku' => 'img' ) + $s['fields'];
			$s['link']   = array( 'source' => 'text', 'to' => 'img' );
		}
	}
	unset( $s );
	unset( $dr['probe']['example'] );
	Probe::store( $token, $dr );
	Probe::queue( $token, $dr );
	cbc_test_probe( $token );
	$dr  = get_transient( Probe::DRAFT . $token );
	$ex  = (array) ( $dr['probe']['example']['pool'][0] ?? array() );
	$sku = (string) ( $ex['sku'] ?? '' );
	$n   = (int) substr( $sku, strlen( 'CBC-TEST-K8779-' ) ) - 100;
	$f   = (array) json_decode( (string) wp_json_encode( $ex['found'] ?? array() ), true );
	$info( 'primjer: ' . wp_json_encode( array( 'sku' => $sku, 'found' => $f ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$check( 'primjer istog proizvoda kroz sve razine (katalog → tekst → slike)', 'TX' . ( $n % 30 ) . '/IMG' . ( $n % 30 ), implode( ',', (array) ( $f['text']['id']['id'] ?? '-' ) ) . '/' . implode( ',', (array) ( $f['media']['img']['img'] ?? '-' ) ) );
	$check( 'primjer: popis (galerija) skuplja sve zapise istog proizvoda, kao uvoz', '2', count( (array) ( $f['media']['img']['url'] ?? array() ) ) );
	$check( 'primjer ne mijenja mapiranje (veze ostaju kako ih je korisnik odabrao)', 'catalog:mt/text:img', implode( '/', array_map( static fn( $s ) => $s['link']['source'] . ':' . $s['link']['to'], array_filter( $dr['profile']['sources'], static fn( $s ) => ! empty( $s['link'] ) ) ) ) );

	echo "== 7. Novi uzorak (Osvježi uzorak) zadržava testirane, nespremljene izvore\n";
	$local = static fn( string $sid, array $fields, string $path ) => array( 'id' => $sid, 'name' => ucfirst( $sid ), 'transport' => 'file', 'url' => '', 'path' => $path, 'format' => 'csv', 'fields' => $fields );
	$sdata = array(
		'id'      => 'test-k8779-s',
		'name'    => 'CBC test K8779 uzorak',
		'sources' => array( $local( 'catalog', array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock' ), $files['catalog'] ) ),
	);
	Profiles::save( $sdata );
	$first    = \ConnectByCode\Admin\Supplier_Page::new_sample( 'test-k8779-s', $sdata, array() );
	$tokens[] = $first;
	as_unschedule_all_actions( Probe::HOOK, array( $first ) );
	$sd = get_transient( Probe::DRAFT . $first );
	$sd['profile']['sources'][] = $local( 'text', array( 'description' => 'description' ), $files['text'] );
	$sd['pending']              = array( 'text' );
	$sd['built']                = array( 'text' );
	$sd['probe']['status']      = 'done';
	Probe::store( $first, $sd );
	$second   = \ConnectByCode\Admin\Supplier_Page::new_sample( 'test-k8779-s', Profiles::all()['test-k8779-s'], array() );
	$tokens[] = $second;
	as_unschedule_all_actions( Probe::HOOK, array( $second ) );
	$nd = get_transient( Probe::DRAFT . $second );
	// Since 8.9 "Osvježi uzorak" keeps the last valid (done) sample until the new one is done (Supplier_Page::sample_draft()).
	$check( 'novi uzorak: stari valjani nacrt čuva se dok novi ne završi, nespremljeni izvor ostaje u novom (na čekanju, testira se ponovno)', 'da/catalog,text/text/text', $yn( false !== get_transient( Probe::DRAFT . $first ) ) . '/' . implode( ',', array_column( (array) ( $nd['profile']['sources'] ?? array() ), 'id' ) ) . '/' . implode( ',', (array) ( $nd['pending'] ?? array() ) ) . '/' . implode( ',', (array) ( $nd['built'] ?? array() ) ) );
	$check( 'spremljeni profil se ne mijenja', 'catalog', implode( ',', array_column( Profiles::all()['test-k8779-s']['sources'], 'id' ) ) );

	echo "== 7a. SFTP: prijava ključem bez datoteke ključa odbija se isto pri uređivanju i dodavanju\n";
	// The sample's probe (local files) first: a source is changed only when it is done.
	for ( $i = 0; $i < 50 && in_array( get_transient( Probe::DRAFT . $second )['probe']['status'] ?? '', array( 'queued', 'running' ), true ); $i++ ) {
		Probe::handle( $second );
	}
	as_unschedule_all_actions( Probe::HOOK, array( $second ) );
	$sftp = array( 'transport' => 'sftp', 'url' => 'sftp://localhost:2/feed.csv', 'format' => 'csv', 'user' => 'cbc-k8779', 'sftp_auth' => 'key' );
	$add  = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k8779-s', 'id' => '', 'values' => $sftp ), $admin, true );
	$edit = cbc_test_call( array( Source_Edit::class, 'put' ), array( 'supplier' => 'test-k8779-s', 'id' => 'catalog', 'values' => $sftp ), $admin, true );
	$says = static fn( array $r ) => $r['status'] . '/' . ( $r['json']['data']['field'] ?? '-' ) . '/' . ( $r['json']['data']['message'] ?? '-' );
	$check( 'dodavanje: odbijeno, polje ključa označeno', '400/key/Odaberi datoteku privatnog ključa.', $says( $add ) );
	$check( 'uređivanje: ista provjera kao dodavanje', $says( $add ), $says( $edit ) );
	$check( 'odbijeni unos ne mijenja spremljeni izvor', 'file', Profiles::all()['test-k8779-s']['sources'][0]['transport'] );

	if ( '' !== $also ) {
		echo "== 8. Stvarni podaci ALSO (kopije datoteka u privremenoj mapi; bez mreže, bez uvoza)\n";
		$real_also = (array) ( $profiles['also'] ?? array() );
		$by_name   = array_column( (array) ( $real_also['sources'] ?? array() ), null, 'name' );
		$need      = array( 'catalog' => 'catalog.xml', 'product' => 'cnet-product.zip', 'text' => 'cnet-text.zip', 'apoc-en' => 'apoc-en.txt', 'apoc-hr' => 'apoc-hr.txt' );
		$copies    = array();
		foreach ( $need as $k => $name ) {
			if ( is_readable( "{$also}/{$name}" ) ) {
				copy( "{$also}/{$name}", "{$work}/also-{$name}" );
				$copies[ $k ] = "{$work}/also-{$name}";
			}
		}
		if ( ! isset( $copies['catalog'], $copies['product'], $copies['text'], $by_name['Katalog'], $by_name['Cnet product en'] ) ) {
			$info( 'PRESKOČENO: nema kopija ALSO datoteka ili profila ALSO' );
		} else {
			// The real ALSO mapping (read only), on a test supplier that reads the copies.
			$cat  = array_intersect_key( $by_name['Katalog'], array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal', 'fields' ) ) );
			$prod = array_intersect_key( $by_name['Cnet product en'], array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal', 'fields' ) ) );
			$fake = static fn( string $sid, array $spec, array $more = array() ) => array_merge( $spec, array( 'id' => $sid, 'name' => $sid, 'transport' => 'http', 'url' => "https://k8779.example.com/{$sid}", 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock' ), $more );
			$adata = array(
				'id'              => 'test-k8779-also',
				'name'            => 'CBC test K8779 ALSO',
				'require_sources' => array( 'catalog' ),
				'sources' => array(
					$fake( 'catalog', $cat ),
					$fake( 'product', $prod ),
					$fake( 'text', array( 'format' => 'csv', 'fields' => array( 'sku' => 'ID', 'short_description' => 'Text' ) ), array( 'link' => array( 'source' => 'product', 'to' => 'MarketingTextID' ) ) ),
				),
			);
			Profiles::save( $adata );
			$m0  = memory_get_peak_usage( true );
			$t   = microtime( true );
			$res = ( new Fetcher() )->run( Profiles::get( 'test-k8779-also' ), '', false, array_intersect_key( $copies, array_flip( array( 'catalog', 'product', 'text' ) ) ) );
			$t1  = microtime( true );
			$ok  = Resolver::run( Profiles::get( 'test-k8779-also' ) );
			$t2  = microtime( true );
			$info( sprintf( 'staging %s u %.1f s, razrješavanje %.1f s, vršna memorija %d MB', implode( ',', array_map( static fn( $r ) => $r['source'] . ':' . $r['status'] . ':' . $r['records'], $res ) ), $t1 - $t, $t2 - $t1, memory_get_peak_usage( true ) / 1048576 ) );
			$counts = (array) ( Profiles::state( 'test-k8779-also' )['links']['counts']['text'] ?? array() );
			// Rows of the main source become products (require_sources); rows only another source has stay in staging, as for every supplier.
			$in_cat = "supplier = 'test-k8779-also' AND JSON_CONTAINS(JSON_EXTRACT(data, '$._sources'), '\"catalog\"')";
			$cat_n  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE {$in_cat}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$with   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE {$in_cat} AND JSON_EXTRACT(data, '$.short_description') IS NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$texts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE supplier = 'test-k8779-also' AND JSON_EXTRACT(data, '$.short_description') IS NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$check( 'CNET Product → Text: svi izvori ok, razrješeno', 'ok,ok,ok/da', implode( ',', array_column( $res, 'status' ) ) . '/' . $yn( $ok ) );
			$check( 'CNET Text indeks: 7274 identifikatora', 7274, $count( Staging::index( 'test-k8779-also', 'text' ) ) );
			$info( 'redova staginga ' . $count( 'test-k8779-also' ) . ' (kao i kod pravog ALSO-a: i šifre koje ima samo CNET Product), brojevi ' . wp_json_encode( $counts ) );
			$check( 'CNET Product → Text: svaki MarketingTextID nađen, bez proturječja (9650/9650/0)', '9650/9650/0', ( $counts['named'] ?? '-' ) . '/' . ( $counts['found'] ?? '-' ) . '/' . ( $counts['conflicts'] ?? '-' ) );
			$check( 'redovi glavnog izvora (proizvodi kataloga) / s tekstom iz CNET Text', '11486/9224', $cat_n . '/' . $with );
			$check( 'tekst dobivaju samo redovi s CNET Product zapisom (indeks ne stvara redove)', 9650, $texts );
			$check( 'bez HTTP zahtjeva', 0, $calls );

			// The wizard's detection on the same copies (file sources, nothing linked yet).
			$pd = array( 'id' => 'test-k8779-also-probe', 'name' => 'CBC test K8779 ALSO proba', 'require_sources' => array( 'catalog' ), 'sources' => array() );
			foreach ( array( 'catalog' => $cat, 'product' => $prod, 'text' => array( 'format' => 'csv', 'fields' => array( 'short_description' => 'Text' ) ), 'apoc-en' => array( 'format' => 'csv', 'fields' => array() ), 'apoc-hr' => array( 'format' => 'csv', 'fields' => array() ) ) as $sid => $spec ) {
				if ( isset( $copies[ $sid ] ) ) {
					$pd['sources'][] = array_merge( $spec, array( 'id' => str_replace( '-', '_', $sid ), 'name' => $sid, 'transport' => 'file', 'url' => '', 'path' => $copies[ $sid ], 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock' ) );
				}
			}
			$t        = microtime( true );
			$token    = Probe::start( $pd, array(), true );
			$tokens[] = $token;
			cbc_test_probe( $token );
			$dr    = get_transient( Probe::DRAFT . $token );
			$lk    = (array) ( $dr['probe']['linking']['checks'] ?? array() );
			$names = array_column( $pd['sources'], 'name', 'id' );
			$info( sprintf( 'proba (%s): %.1f s, vršna memorija %d MB', $dr['probe']['status'] ?? '-', microtime( true ) - $t, memory_get_peak_usage( true ) / 1048576 ) );
			foreach ( $lk as $sid => $c ) {
				$info( "{$names[ $sid ]}: " . Probe::link_text( (array) $c, $names ) );
			}
			$check( 'prijedlog CNET Text: ID = CNET Product.MarketingTextID, siguran', 'ok/product/MarketingTextID/ID', ( $lk['text']['status'] ?? '-' ) . '/' . ( $lk['text']['source'] ?? '-' ) . '/' . ( $lk['text']['to'] ?? '-' ) . '/' . ( $lk['text']['key'] ?? '-' ) );
			$check( 'CNET Text: 9650 od 9650 MarketingTextID nađeno, ID jedinstven (više proizvoda na jedan tekst)', '9650/9650/da', ( $lk['text']['matched'] ?? '-' ) . '/' . ( $lk['text']['named'] ?? '-' ) . '/' . $yn( ! empty( $lk['text']['one'] ) ) );
			if ( isset( $lk['apoc_en'] ) ) {
				$check( 'APOC EN: nejasno (EN i HR dijele iste identifikatore), traži odabir', 'ambiguous/apoc_hr', ( $lk['apoc_en']['status'] ?? '-' ) . '/' . ( $lk['apoc_en']['source'] ?? '-' ) );
			}

			// APOC: what a generic category hierarchy would need (analysis of the copies, nothing staged).
			if ( isset( $copies['apoc-en'], $copies['apoc-hr'] ) ) {
				$tree = static function ( string $file ): array {
					$rows = array();
					$fh   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					$head = fgetcsv( $fh, 0, "\t", '"', '' );
					while ( false !== ( $r = fgetcsv( $fh, 0, "\t", '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
						$r                        = array_combine( $head, array_pad( $r, count( $head ), '' ) );
						$rows[ $r['CategoryIDN'] ] = $r;
					}
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

					return $rows;
				};
				$en     = $tree( $copies['apoc-en'] );
				$hr     = $tree( $copies['apoc-hr'] );
				$path   = static function ( array $rows, string $idn ): string {
					$out = array();
					for ( $at = $idn, $i = 0; '' !== $at && isset( $rows[ $at ] ) && $i < 10; $at = $rows[ $at ]['ParentCategoryIDN'], $i++ ) {
						'0' !== $rows[ $at ]['CategoryLevel'] && array_unshift( $out, trim( $rows[ $at ]['CategoryText'] ) );
					}

					return implode( ' > ', $out );
				};
				$same   = count( array_filter( array_keys( $en ), static fn( $k ) => isset( $hr[ $k ] ) && $hr[ $k ]['CategoryID'] === $en[ $k ]['CategoryID'] && $hr[ $k ]['ParentCategoryIDN'] === $en[ $k ]['ParentCategoryIDN'] ) );
				$paths  = array_map( static fn( $k ) => $path( $en, (string) $k ), array_keys( $en ) );
				$leaves = array_count_values( array_map( static fn( $r ) => trim( $r['CategoryText'] ), array_filter( $en, static fn( $r ) => '3' === $r['CategoryLevel'] ) ) );
				$check( 'APOC EN↔HR: isti CategoryIDN, CategoryID i roditelj u svim redovima', count( $en ) . '/' . count( $en ), $same . '/' . count( $hr ) );
				$check( 'APOC: puna putanja preko ParentCategoryIDN je jednoznačna', count( $paths ), count( array_unique( $paths ) ) );
				$info( sprintf( 'APOC: %d kategorija, listova s istim nazivom pod različitim roditeljima %d, HR bez naziva %d, HR jednak EN %d', count( $en ), count( array_filter( $leaves, static fn( $n ) => $n > 1 ) ), count( array_filter( $hr, static fn( $r ) => '' === trim( $r['CategoryText'] ) ) ), count( array_filter( array_keys( $en ), static fn( $k ) => isset( $hr[ $k ] ) && trim( $hr[ $k ]['CategoryText'] ) === trim( $en[ $k ]['CategoryText'] ) ) ) ) );
				// The catalog's category paths (WEB_NadGrupa > WEB_Grupa > WEB_Podgrupa) against the EN tree.
				$known   = array_flip( $paths );
				$catalog = array();
				$reader  = new \XMLReader();
				$reader->open( $copies['catalog'] );
				while ( $reader->read() ) {
					if ( \XMLReader::ELEMENT === $reader->nodeType && 'viewCustomerDiscount' === $reader->name ) {
						$x = simplexml_load_string( $reader->readOuterXml() );
						$catalog[ implode( ' > ', array_filter( array( trim( (string) $x->WEB_NadGrupa ), trim( (string) $x->WEB_Grupa ), trim( (string) $x->WEB_Podgrupa ) ), 'strlen' ) ) ] = true;
					}
				}
				$reader->close();
				unset( $catalog[''] );
				$check( 'APOC: svaka putanja kategorije kataloga postoji u EN stablu', count( $catalog ), count( array_intersect_key( $catalog, $known ) ) );
			}
		}
	}

	echo "== 9. Performanse: velik izvor i lanac (sintetički podaci)\n";
	$big_n = 50000;
	$bfile = static function ( string $name, array $head, callable $line, int $n ) use ( $work ): string {
		$fh = fopen( "{$work}/{$name}", 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $fh, implode( ';', $head ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		for ( $i = 0; $i < $n; $i++ ) {
			fwrite( $fh, implode( ';', $line( $i ) ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return "{$work}/{$name}";
	};
	$pf = array(
		'catalog' => $bfile( 'b-catalog.csv', array( 'sku', 'name', 'cost', 'stock', 'mt' ), static fn( $i ) => array( 'CBC-TEST-K8779-B' . $i, "B{$i}", '10', '5', 'BT' . intdiv( $i, 2 ) ), $big_n ),
		'prices'  => $bfile( 'b-prices.csv', array( 'sku', 'brand' ), static fn( $i ) => array( 'CBC-TEST-K8779-B' . $i, 'Marka' ), 1 ),
		'text'    => $bfile( 'b-text.csv', array( 'id', 'description', 'img' ), static fn( $i ) => array( "BT{$i}", "Opis {$i}", "BI{$i}" ), intdiv( $big_n, 2 ) ),
		'media'   => $bfile( 'b-media.csv', array( 'img', 'url' ), static fn( $i ) => array( 'BI' . intdiv( $i, 2 ), "https://img.example.com/b{$i}.jpg" ), $big_n ),
	);
	$bd       = $data();
	$bd['id'] = 'test-k8779-big';
	Profiles::save( $bd );
	if ( function_exists( 'memory_reset_peak_usage' ) ) {
		memory_reset_peak_usage();
	}
	$q0  = $wpdb->num_queries;
	$t   = microtime( true );
	$res = ( new Fetcher() )->run( Profiles::get( 'test-k8779-big' ), '', false, $pf );
	$t1  = microtime( true );
	$q1  = $wpdb->num_queries;
	Resolver::run( Profiles::get( 'test-k8779-big' ) );
	$t2 = microtime( true );
	$q2 = $wpdb->num_queries;
	$info( sprintf( 'staging %s (%d proizvoda, %d tekstova, %d slika) u %.1f s; razrješavanje u %.1f s, %d upita (%d serija od 500); vršna memorija %d MB', implode( ',', array_column( $res, 'status' ) ), $big_n, intdiv( $big_n, 2 ), $big_n, $t1 - $t, $t2 - $t1, $q2 - $q1, (int) ceil( $big_n / 500 ), memory_get_peak_usage( true ) / 1048576 ) );
	$b = $row( 'CBC-TEST-K8779-B' . ( $big_n - 1 ), 'test-k8779-big' );
	$check( 'velik izvor: zadnji proizvod dobiva tekst i obje slike kroz lanac', 'Opis ' . intdiv( $big_n - 1, 2 ) . '/2', ( $b['description'] ?? '-' ) . '/' . count( (array) ( $b['gallery'] ?? array() ) ) );
	$check( 'razrješavanje bez N+1 (upita po seriji najviše 10)', 'da', $yn( ( $q2 - $q1 ) <= 10 * (int) ceil( $big_n / 500 ) ) );
	$res = ( new Fetcher() )->run( Profiles::get( 'test-k8779-big' ), '', false, array(), null, true );
	$check( 'bez promjene: lokalna obrada ništa ne čita ponovno', 'skipped,skipped,skipped,skipped/da', implode( ',', array_column( $res, 'status' ) ) . '/' . $yn( Resolver::run( Profiles::get( 'test-k8779-big' ) ) ) );
} catch ( \Throwable $e ) {
	$check( 'bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	wp_set_current_user( 0 );
	$clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	echo "      uklonjeno: dobavljači test-k8779*, staging i indeksi, log, nacrti, lokalne kopije ove provjere\n";
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( (array) $profiles ) ), md5( serialize( (array) get_option( 'cbc_profiles' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'proizvodi trgovine nisu stvoreni ni obrisani', $products, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation')" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

file_put_contents( "{$work}/result", $fails ? '1' : '0' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k8779.php" "$WORK" "$RESET" "$ALSO" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ] && [ "$(cat "$WORK/result" 2>/dev/null)" = "0" ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
