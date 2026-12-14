#!/usr/bin/env bash
# Ručna provjera koraka 8.8.2 (neovisnost ciklusa i izvora): neuspjeh jednog izvora ne zaustavlja
# ostale izvore ni primjenu njihovih podataka; neuspjelo čitanje ne mijenja staging (dnevnik i
# vraćanje), posljednji valjani podaci ostaju; dok izvor koji određuje proizvode ne radi, ne stvara
# se i ne povlači ništa, a postojeći povezani proizvodi i dalje dobivaju cijene, zalihe i sadržaj;
# pobjednik se ne mijenja zbog greške; djelomičan ciklus, ponovni pokušaj s backoffom samo za
# neuspjele izvore, jedno upozorenje s objašnjenjem; licenca i dalje blokira primjenu.
#
# Dobavljači test-k882-a (osam HTTP izvora: katalog, cijene, zalihe, opisi, slike, tekst, napomene,
# EN i HR stablo kategorija) i test-k882-b (isti SKU); "dobavljača" glumi filtar pre_http_request
# u ovom procesu (nijedan zahtjev ne izlazi iz trgovine) i broji pozive po izvoru. Proizvodi su
# izolirani (SKU CBC-TEST-K882-*). Na kraju se dobavljači, proizvodi, kategorije, staging, veze, log,
# zadaci i lokalne kopije uklanjaju; zapisi ograničenja poziva stvarnih izvora se ne pišu.
#
# Opcionalno --also MAPA: kopije stvarnih ALSO datoteka (catalog.xml, cnet-product.zip,
# cnet-text.zip, apoc-en.txt, apoc-hr.txt); provjera ih još jednom kopira u privremenu mapu i na
# testnom dobavljaču sa stvarnim mapiranjem ALSO-a glumi nedostupnost SFTP izvora (samo staging i
# povezivanje, bez uvoza u trgovinu: stvarni SKU-ovi se ne stvaraju).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2.sh                  # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2.sh --reset          # ukloni ostatke, pa provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-2.sh --also ~/kopije  # i stvarni podaci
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

WORK="$(mktemp -d -t cbc-korak882)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k882.php" <<'PHP'
<?php
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Faults;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Format;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;

global $wpdb;

[ $work, $reset, $also ] = array_pad( $args, 3, '' );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info  = static fn( string $text ) => printf( "      %s\n", $text );
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$a     = 'test-k882-a';
$b     = 'test-k882-b';
$feed  = Schema::feed();

// The "supplier": k882.example.com/<source>; a source in $down is unreachable (or answers $code_of).
$calls   = array();
$serve   = array();
$down    = array();
$code_of = array();
$retry   = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$down, &$code_of, &$retry ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'k882.example.com', 'k882also.example.com' ), true ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K882: bez HTTP zahtjeva' );
		}
		$sid           = $host . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$calls[ $sid ] = ( $calls[ $sid ] ?? 0 ) + 1;
		if ( isset( $down[ $sid ] ) ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (CBC test K882)' );
		}
		$code = $code_of[ $sid ] ?? 200;
		if ( 200 === $code && ! empty( $args['filename'] ) ) {
			is_file( (string) ( $serve[ $sid ] ?? '' ) ) ? copy( $serve[ $sid ], $args['filename'] ) : file_put_contents( $args['filename'], (string) ( $serve[ $sid ] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => isset( $retry[ $sid ] ) ? array( 'retry-after' => (string) $retry[ $sid ] ) : array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => 'X' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);
$host = 'k882.example.com';

$sku   = static fn( int $i ) => "CBC-TEST-K882-{$i}";
$pid   = static fn( int $i ) => (int) wc_get_product_id_by_sku( $sku( $i ) );
$prod  = static function ( int $i ) use ( $pid ): ?WC_Product {
	clean_post_cache( $pid( $i ) );
	return $pid( $i ) ? wc_get_product( $pid( $i ) ) : null;
};
$ours  = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K882-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$row   = static fn( string $sup, int $i ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $sup, $sku( $i ) ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$winner = static fn( int $i ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT supplier FROM {$wpdb->prefix}cbc_links WHERE product_id = %d AND winner = 1", $pid( $i ) ) );
$stage_md5 = static fn( string $sup ) => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT sku, data, content_hash, offer_hash FROM {$feed} WHERE supplier = %s OR supplier LIKE %s ORDER BY supplier, sku", $sup, $wpdb->esc_like( Staging::index( $sup, '' ) ) . '%' ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys  = static fn( string $sup ) => Profiles::get( $sup ) ? array_map( static fn( $s ) => Recent::key( $s, Profiles::get( $sup ) ), array_column( Profiles::get( $sup )->sources, null, 'id' ) ) : array();
$clean = static function () use ( $wpdb, $keys, $a, $b ): int {
	$ids = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K882-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $ids as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( array( $a, $b, 'test-k882-also' ) as $id ) {
		foreach ( $keys( $id ) as $key ) {
			wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
		}
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		while ( Staging::forget( $id, 5000 ) ) {
			continue;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_feed WHERE supplier LIKE %s", $wpdb->esc_like( Staging::index( $id, '' ) ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( array( 'cbc_links', 'cbc_log' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}
	foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'search' => 'K882', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
		wp_delete_term( (int) $term, 'product_cat' );
	}

	return count( $ids );
};

if ( Profiles::get( $a ) || Profiles::get( $b ) || Profiles::get( 'test-k882-also' ) || $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	printf( "      reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)\n", $clean() );
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$profiles = get_option( 'cbc_profiles' );
$real_sch = static fn() => md5( (string) wp_json_encode( array_map( static fn( $id ) => array( get_option( 'cbc_cycle_' . $id ), array_map( static fn( $k ) => Scheduler::pending( $id, $k ), Scheduler::KINDS ) ), array_filter( array_keys( (array) get_option( 'cbc_profiles' ) ), static fn( $id ) => ! str_starts_with( (string) $id, 'test-' ) ) ) ) );
$sch_was  = $real_sch();
require_once CBC_PATH . 'tests/recent-guard.php';
cbc_test_recent_start( "{$work}/recent.backup" );

// The queue runs here, in this process, only when the check runs it.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

$cycle = static function ( string $sup, string $kind, bool $manual = true ): array {
	do {
		$r = Cycle::step( $sup, $kind, Budget::unlimited(), $manual );
	} while ( 'continue' === $r['status'] );

	return $r;
};
$state = static fn( string $sup, string $src ) => (array) ( Profiles::state( $sup )['sources'][ $src ] ?? array() );

// Feeds.
$items    = array( 1, 2, 3, 4, 5 );
$names    = array();
$tid      = array( 1 => 'T1', 2 => 'T2', 3 => 'T3', 4 => 'T4', 5 => 'T5' );
$grp      = array( 1 => array( 'Computers', 'Laptops' ), 2 => array( 'Computers', 'Laptops' ), 3 => array( 'Computers', 'Desktops' ), 4 => array( 'Audio', 'Speakers' ), 5 => array( 'Audio', 'Speakers' ) );
$catalog  = static function ( array $list ) use ( &$names, &$tid, $grp, $sku ): string {
	$out = '';
	foreach ( $list as $i ) {
		$out .= sprintf( '<item><key>%s</key><name>%s</name><grp>%s</grp><sub>%s</sub><tid>%s</tid></item>', $sku( $i ), $names[ $i ] ?? "CBC test K882 {$i}", $grp[ $i ][0], $grp[ $i ][1], $tid[ $i ] );
	}
	return '<?xml version="1.0" encoding="UTF-8"?><items>' . $out . '</items>';
};
$list     = static fn( array $values, string $attr ) => '<?xml version="1.0" encoding="UTF-8"?><list>' . implode( '', array_map( static fn( $i, $v ) => sprintf( '<item key="%s" %s="%s"/>', "CBC-TEST-K882-{$i}", $attr, $v ), array_keys( $values ), $values ) ) . '</list>';
$texts    = static fn( array $t ) => '<?xml version="1.0" encoding="UTF-8"?><texts>' . implode( '', array_map( static fn( $id, $v ) => "<t><id>{$id}</id><body>{$v[0]}</body><nid>{$v[1]}</nid></t>", array_keys( $t ), $t ) ) . '</texts>';
$notes    = static fn( array $n ) => '<?xml version="1.0" encoding="UTF-8"?><notes>' . implode( '', array_map( static fn( $id, $v ) => "<n><id>{$id}</id><brand>{$v}</brand></n>", array_keys( $n ), $n ) ) . '</notes>';
$cats     = static fn( array $c ) => '<?xml version="1.0" encoding="UTF-8"?><cats>' . implode( '', array_map( static fn( $c ) => "<c><id>{$c[0]}</id><parent>{$c[1]}</parent><name>{$c[2]}</name></c>", $c ) ) . '</cats>';
$en_rows  = array( array( '1', '', 'Computers' ), array( '11', '1', 'Laptops' ), array( '12', '1', 'Desktops' ), array( '2', '', 'Audio' ), array( '21', '2', 'Speakers' ) );
$hr_rows  = array( array( '1', '', 'K882 Računala' ), array( '11', '1', 'K882 Prijenosna' ), array( '12', '1', 'K882 Stolna' ), array( '2', '', 'K882 Zvuk' ), array( '21', '2', 'K882 Zvučnici' ) );
$cost     = array( 1 => '10.00', 2 => '20.00', 3 => '30.00', 4 => '40.00' );
$stock    = array( 1 => '5', 2 => '5', 3 => '5', 4 => '5', 5 => '5' );
$text_set = array( 'T1' => array( 'Tekst 1', 'N1' ), 'T2' => array( 'Tekst 2', 'N2' ), 'T3' => array( 'Tekst 3', 'N3' ), 'T4' => array( 'Tekst 4', 'N4' ), 'T5' => array( 'Tekst 5', 'N5' ) );
$put      = static function () use ( &$serve, $host, $catalog, $list, $texts, $notes, $cats, $items, $en_rows, $hr_rows, &$cost, &$stock, &$text_set ): void {
	$serve[ "{$host}catalog" ] = $catalog( $items );
	$serve[ "{$host}prices" ]  = $list( $cost, 'sp' );
	$serve[ "{$host}stock" ]   = $list( $stock, 'q' );
	$serve[ "{$host}desc" ]    = $list( array( 1 => 'Kratki 1', 2 => 'Kratki 2', 3 => 'Kratki 3', 4 => 'Kratki 4', 5 => 'Kratki 5' ), 'd' );
	$serve[ "{$host}photos" ]  = $list( array( 1 => 'https://k882.example.com/1.jpg', 2 => 'https://k882.example.com/2.jpg', 3 => 'https://k882.example.com/3.jpg', 4 => 'https://k882.example.com/4.jpg', 5 => 'https://k882.example.com/5.jpg' ), 'img' );
	$serve[ "{$host}text" ]    = $texts( $text_set );
	$serve[ "{$host}notes" ]   = $notes( array( 'N1' => 'K882 Alfa', 'N2' => 'K882 Beta', 'N3' => 'K882 Gama', 'N4' => 'K882 Delta', 'N5' => 'K882 Eta' ) );
	$serve[ "{$host}en" ]      = $cats( $en_rows );
	$serve[ "{$host}hr" ]      = $cats( $hr_rows );
};
$put();

$src  = static fn( string $sid, string $record, array $fields, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'transport' => 'http', 'url' => "https://k882.example.com/{$sid}", 'format' => 'xml', 'record' => $record, 'min_interval' => 0, 'fields' => $fields ), $more );
$tree = array( 'id' => 'id', 'parent' => 'parent', 'name' => 'name', 'root' => 'empty', 'drop' => false );
$data = array(
	'id'              => $a,
	'name'            => 'CBC test K882 A',
	'require_sources' => array( 'catalog' ),
	'sources'         => array(
		$src( 'catalog', '/items/item', array( 'sku' => 'key', 'name' => 'name', 'category_path' => array( 'grp', 'sub' ) ) ),
		$src( 'prices', '/list/item', array( 'sku' => '@key', 'cost' => '@sp' ) ),
		$src( 'stock', '/list/item', array( 'sku' => '@key', 'stock' => '@q' ) ),
		$src( 'desc', '/list/item', array( 'sku' => '@key', 'short_description' => '@d' ) ),
		$src( 'photos', '/list/item', array( 'sku' => '@key', 'image' => '@img' ) ),
		$src( 'text', '/texts/t', array( 'sku' => 'id', 'description' => 'body' ), array( 'link' => array( 'source' => 'catalog', 'to' => 'tid' ) ) ),
		$src( 'notes', '/notes/n', array( 'sku' => 'id', 'brand' => 'brand' ), array( 'link' => array( 'source' => 'text', 'to' => 'nid' ) ) ),
		$src( 'en', '/cats/c', array( 'sku' => '#path' ), array( 'tree' => $tree, 'link' => array( 'source' => 'catalog', 'to' => array( 'grp', 'sub' ) ) ) ),
		$src( 'hr', '/cats/c', array( 'sku' => 'id' ), array( 'tree' => $tree + array( 'label' => true ), 'link' => array( 'source' => 'en', 'to' => 'id' ) ) ),
	),
);

try {
	echo "== 1. Svi izvori dostupni: postojeće ponašanje\n";
	Profiles::save( $data );
	$rules = Rules::for( Profiles::get( $a ) );
	$rules->set_default( 0.2 );
	$rules->save();
	$r1 = $cycle( $a, 'content' );
	$r2 = $cycle( $a, 'offer' );
	$check( 'ciklusi sadržaja i ponude: gotovi, bez djelomičnih', 'done/done/-', $r1['status'] . '/' . $r2['status'] . '/' . ( implode( ',', array_merge( (array) ( $r1['partial'] ?? array() ), (array) ( $r2['partial'] ?? array() ) ) ) ?: '-' ) );
	$check( 'proizvodi 1–4 (5 nema cijenu); opis, tekst, marka (preko dvije razine), HR naziv kategorije', '4/Kratki 1/Tekst 1/K882 Alfa/K882 Računala > K882 Prijenosna', $ours() . '/' . ( $row( $a, 1 )['short_description'] ?? '-' ) . '/' . ( $row( $a, 1 )['description'] ?? '-' ) . '/' . ( $row( $a, 1 )['brand'] ?? '-' ) . '/' . implode( ' > ', (array) ( $row( $a, 1 )['category_label'] ?? array() ) ) );
	$check( 'cijena proizvoda 1 = 10 × 1,2; zaliha 5; bez upozorenja o izvorima', '12/5/ne', (float) $prod( 1 )->get_regular_price() . '/' . $prod( 1 )->get_stock_quantity() . '/' . $yn( isset( Alerts::all()[ $a ]['blocked'] ) ) );
	$cats_rules = Rules::for( Profiles::get( $a ) )->hash();
	$terms      = count( get_terms( array( 'taxonomy' => 'product_cat', 'search' => 'K882', 'hide_empty' => false, 'fields' => 'ids' ) ) );
	$desc1      = $prod( 1 )->get_short_description();

	echo "== 2. Nedostupan izvor opisa: cijene i zalihe se ažuriraju\n";
	$down     = array( "{$host}desc" => true );
	$cost[2]  = '22.00';
	$stock[3] = '7';
	$names[3] = 'CBC test K882 3 novi naziv';
	$put();
	$r1 = $cycle( $a, 'content' );
	$r2 = $cycle( $a, 'offer' );
	$check( 'sadržaj: djelomično (desc), ponuda: gotovo', 'done/desc/done/-', $r1['status'] . '/' . implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . $r2['status'] . '/' . ( implode( ',', (array) ( $r2['partial'] ?? array() ) ) ?: '-' ) );
	$check( 'cijena 2 = 26,4; zaliha 3 = 7; novi naziv 3 upisan; kratki opis 1 ostaje', '26.4/7/CBC test K882 3 novi naziv/' . $desc1, (float) $prod( 2 )->get_regular_price() . '/' . $prod( 3 )->get_stock_quantity() . '/' . $prod( 3 )->get_name() . '/' . $prod( 1 )->get_short_description() );
	$check( 'staging: kratki opis iz posljednjeg valjanog dohvata ostaje', 'Kratki 1', $row( $a, 1 )['short_description'] ?? '-' );
	$alert = (string) ( Alerts::all()[ $a ]['blocked']['message'] ?? '' );
	$check( 'jedno upozorenje: izvor, što nije osvježeno, posljednji valjani podaci, ostali rade', 'da/da/da/da', $yn( str_contains( $alert, '„Desc”' ) ) . '/' . $yn( str_contains( $alert, 'Nisu osvježeni:' ) ) . '/' . $yn( str_contains( $alert, 'Zadržani su posljednji valjani podaci' ) ) . '/' . $yn( str_contains( $alert, 'Ostali izvori obrađuju se normalno' ) ) );
	$check( 'kratki status izvora (tab Povezivanje) s vremenom zadržanih podataka', 'da/da', $yn( str_starts_with( Faults::short( Profiles::get( $a ), 'desc' ), 'Nedostupan od' ) ) . '/' . $yn( (int) ( $state( $a, 'desc' )['fetched'] ?? 0 ) > 0 && str_contains( Faults::short( Profiles::get( $a ), 'desc' ), '(' . Format::when( (int) $state( $a, 'desc' )['fetched'] ) . ')' ) ) );
	$sched = Scheduler::state( $a );
	$sched['offer']['manual'] = array( 'at' => time(), 'status' => 'done', 'message' => '', 'counts' => array( 'created' => 0, 'offer' => 3, 'content' => 0, 'failed' => 2 ) );
	Scheduler::save_state( $a, $sched );
	$shown = Supplier_List::result_alert( $a );
	$check( 'rezultat s nezapisanim proizvodima nije uspjeh (upozorenje, broj)', 'warning/da', ( $shown[0] ?? '-' ) . '/' . $yn( str_contains( (string) ( $shown[1] ?? '' ), '2 proizvoda nije zapisano' ) ) );
	$check( 'stanje ciklusa: djelomično, izvor zapisan; zadnji uspješan dohvat izvora ostaje', 'desc/da', implode( ',', (array) ( Scheduler::state( $a )['content']['partial']['sources'] ?? array() ) ) . '/' . $yn( (int) ( $state( $a, 'desc' )['fetched'] ?? 0 ) > 0 ) );

	echo "== 3. Nedostupan izvor fotografija: postojeći sadržaj ostaje\n";
	$down = array( "{$host}photos" => true );
	$r1   = $cycle( $a, 'content' );
	$check( 'djelomično (photos); slika i kratki opis u stagingu ostaju', 'photos/https://k882.example.com/1.jpg/Kratki 1', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . ( $row( $a, 1 )['image'] ?? '-' ) . '/' . ( $row( $a, 1 )['short_description'] ?? '-' ) );
	$check( 'oporavak opisa skinuo njegovu blokadu', '-', $state( $a, 'desc' )['blocked'] ?: '-' );

	echo "== 4. Nedostupan referentni izvor (tekst): neovisni izvori nastavljaju\n";
	$down     = array( "{$host}text" => true );
	$names[4] = 'CBC test K882 4 novi naziv';
	$put();
	$r1 = $cycle( $a, 'content' );
	$check( 'djelomično (text); tekst i marka (izvor ispod teksta) ostaju; novi naziv 4 upisan', 'text/Tekst 1/K882 Alfa/CBC test K882 4 novi naziv', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . ( $row( $a, 1 )['description'] ?? '-' ) . '/' . ( $row( $a, 1 )['brand'] ?? '-' ) . '/' . $prod( 4 )->get_name() );
	[ $fields_t, $through_t ] = Faults::affected( Profiles::get( $a ), 'text' );
	$check( 'ovisnosti teksta: njegova polja i izvor ispod njega', 'Notes', implode( ',', $through_t ) );

	echo "== 5. Nedostupan izvor prijevoda kategorija: kategorije i marže ostaju\n";
	$down = array( "{$host}hr" => true );
	$r1   = $cycle( $a, 'content' );
	$check( 'djelomično (hr); HR nazivi ostaju; pravila kategorija i marže isti; bez novih kategorija', 'hr/K882 Računala > K882 Prijenosna/da/' . $terms, implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . implode( ' > ', (array) ( $row( $a, 1 )['category_label'] ?? array() ) ) . '/' . $yn( Rules::for( Profiles::get( $a ) )->hash() === $cats_rules ) . '/' . count( get_terms( array( 'taxonomy' => 'product_cat', 'search' => 'K882', 'hide_empty' => false, 'fields' => 'ids' ) ) ) );

	echo "== 6.–7. Nedostupan glavni katalog: nema stvaranja ni povlačenja; valjan cjenik ažurira postojeće\n";
	$down    = array( "{$host}catalog" => true );
	$cost[5] = '50.00';
	$cost[1] = '11.00';
	$put();
	$r1 = $cycle( $a, 'content' );
	$check( 'sadržaj: djelomično (catalog); dobavljač zadržan (held)', 'catalog/catalog', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . implode( ',', Faults::held( Profiles::get( $a ) ) ) );
	$r2 = $cycle( $a, 'offer' );
	$check( 'ponuda: proizvod 5 nije stvoren (identitet ne radi); cijena 1 = 13,2; svi ostaju objavljeni i na zalihi', 'done/4/13.2/4', $r2['status'] . '/' . $ours() . '/' . (float) $prod( 1 )->get_regular_price() . '/' . count( array_filter( array( 1, 2, 3, 4 ), static fn( $i ) => 'publish' === get_post_status( $pid( $i ) ) && $prod( $i )->is_in_stock() ) ) );
	$check( 'upozorenje kaže da se ne stvara i ne uklanja', 'da', $yn( str_contains( (string) ( Alerts::all()[ $a ]['blocked']['message'] ?? '' ), 'ne stvaraju se novi proizvodi' ) ) );

	echo "== 14. Nepotpun katalog ne povlači proizvode i ne mijenja staging\n";
	$down                      = array();
	$was                       = $stage_md5( $a );
	$names[2]                  = 'CBC test K882 2 iz prekinutog feeda';
	$serve[ "{$host}catalog" ] = substr( $catalog( $items ), 0, -40 ); // Items 1–4 read (2 with a new name), then the XML breaks.
	$r1                        = $cycle( $a, 'content' );
	$check( 'prekinut XML: katalog blokiran (read_failed), staging isti (vraćen), naziv 2 nepromijenjen', 'read_failed/da/CBC test K882 2', $state( $a, 'catalog' )['blocked'] . '/' . $yn( $stage_md5( $a ) === $was ) . '/' . $prod( 2 )->get_name() );
	$serve[ "{$host}catalog" ] = $catalog( array( 1 ) );
	$r1                        = $cycle( $a, 'content' );
	$check( 'pad broja zapisa (5 → 1): blokiran (count_drop), staging isti, 4 proizvoda objavljena i na zalihi', 'count_drop/da/4', $state( $a, 'catalog' )['blocked'] . '/' . $yn( $stage_md5( $a ) === $was ) . '/' . count( array_filter( array( 1, 2, 3, 4 ), static fn( $i ) => 'publish' === get_post_status( $pid( $i ) ) && $prod( $i )->is_in_stock() ) ) );
	unset( $names[2] );

	echo "== 16. Oporavak: normalan rad se vraća\n";
	$put();
	$r1 = $cycle( $a, 'content' );
	$r2 = $cycle( $a, 'offer' );
	$check( 'oba ciklusa gotova bez djelomičnih; proizvod 5 stvoren; bez upozorenja; nije zadržan', 'done/done/5/ne/-', $r1['status'] . '/' . $r2['status'] . '/' . $ours() . '/' . $yn( isset( Alerts::all()[ $a ]['blocked'] ) ) . '/' . ( implode( ',', Faults::held( Profiles::get( $a ) ) ) ?: '-' ) );
	$check( 'stanje ciklusa bez djelomičnog zapisa', '-', implode( ',', (array) ( Scheduler::state( $a )['content']['partial']['sources'] ?? array() ) ) ?: '-' );

	echo "== 8. Nedostupan izvor cijena uz valjane zalihe\n";
	$down     = array( "{$host}prices" => true );
	$cost[1]  = '99.00';
	$stock[1] = '9';
	$put();
	$r2 = $cycle( $a, 'offer' );
	$check( 'djelomično (prices); cijena 1 ostaje 13,2 (ne 0); zaliha 1 = 9', 'prices/13.2/9', implode( ',', (array) ( $r2['partial'] ?? array() ) ) . '/' . (float) $prod( 1 )->get_regular_price() . '/' . $prod( 1 )->get_stock_quantity() );

	echo "== 9. Nedostupan izvor zaliha uz valjane cijene\n";
	$down     = array( "{$host}stock" => true );
	$stock[1] = '0';
	$put();
	$r2 = $cycle( $a, 'offer' );
	$check( 'djelomično (stock); cijena 1 = 118,8; zaliha 1 ostaje 9 (ne 0, ne nepoznata)', 'stock/118.8/9/da', implode( ',', (array) ( $r2['partial'] ?? array() ) ) . '/' . (float) $prod( 1 )->get_regular_price() . '/' . $prod( 1 )->get_stock_quantity() . '/' . $yn( $prod( 1 )->is_in_stock() ) );
	$down     = array();
	$stock[1] = '9';
	$cost[1]  = '11.00';
	$put();
	$cycle( $a, 'offer' );

	echo "== 10. Neuspješan izvor bez prethodnih valjanih podataka\n";
	$with                       = Profiles::all()[ $a ];
	$with['sources'][]          = $src( 'extra', '/list/item', array( 'sku' => '@key', 'weight' => '@w' ) );
	Profiles::save( $with );
	$down                       = array( "{$host}extra" => true );
	$r1                         = $cycle( $a, 'content' );
	$check( 'djelomično (extra); kratki status kaže da nema valjanih podataka; težina se ne upisuje; proizvodi isti', 'extra/da/-/5', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . $yn( str_contains( Faults::short( Profiles::get( $a ), 'extra' ), 'još nema valjanih podataka' ) ) . '/' . ( $prod( 1 )->get_weight() ?: '-' ) . '/' . $ours() );
	Profiles::save( $data );
	$down = array();
	$cycle( $a, 'content' );

	echo "== 11.–12. Višerazinske ovisnosti; promijenjen referentni ključ uz nedostupan povezani izvor\n";
	$down     = array( "{$host}text" => true );
	$tid[2]   = 'T1';
	$tid[3]   = 'T99';
	$put();
	$r1 = $cycle( $a, 'content' );
	$check( 'tekst ne radi: 2 → T1 dobiva tekst i marku zapisa T1; 3 → T99 (nema ga) nema stari tekst ni marku', 'text/Tekst 1/K882 Alfa/-/-', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . ( $row( $a, 2 )['description'] ?? '-' ) . '/' . ( $row( $a, 2 )['brand'] ?? '-' ) . '/' . ( $row( $a, 3 )['description'] ?? '-' ) . '/' . ( $row( $a, 3 )['brand'] ?? '-' ) );
	$check( 'proizvod 1 (isti ključ) i dalje ima tekst i marku iz posljednjeg valjanog teksta', 'Tekst 1/K882 Alfa', ( $row( $a, 1 )['description'] ?? '-' ) . '/' . ( $row( $a, 1 )['brand'] ?? '-' ) );
	$down   = array();
	$tid[2] = 'T2';
	$tid[3] = 'T3';
	$put();
	$cycle( $a, 'content' );

	echo "== 13. Isti SKU kod dva dobavljača, neuspjeh jednog\n";
	$serve[ "{$host}b" ] = '<?xml version="1.0" encoding="UTF-8"?><items><item><key>CBC-TEST-K882-1</key><name>CBC test K882 1 B</name><sp>15.00</sp><q>3</q></item></items>';
	Profiles::save( array( 'id' => $b, 'name' => 'CBC test K882 B', 'sources' => array( $src( 'catalog', '/items/item', array( 'sku' => 'key', 'name' => 'name', 'cost' => 'sp', 'stock' => 'q' ), array( 'url' => 'https://k882.example.com/b' ) ) ) ) );
	$rb = Rules::for( Profiles::get( $b ) );
	$rb->set_default( 0.2 );
	$rb->save();
	$cycle( $b, 'offer' );
	$check( 'proizvod 1: jedan proizvod, pobjednik A (11 < 15)', '5/' . $a, $ours() . '/' . $winner( 1 ) );
	$down    = array( "{$host}prices" => true );
	$cost[1] = '1.00';
	$put();
	$cycle( $a, 'offer' );
	$check( 'cijene A ne rade: pobjednik ostaje A s posljednjom valjanom cijenom', $a . '/13.2', $winner( 1 ) . '/' . (float) $prod( 1 )->get_regular_price() );
	$serve[ "{$host}b" ] = str_replace( '15.00', '9.00', $serve[ "{$host}b" ] );
	$cycle( $b, 'offer' );
	$check( 'zdrava ponuda B (9 < 11) sudjeluje i pobjeđuje po postojećem pravilu', $b, $winner( 1 ) );

	echo "== 17.–19. Ponovni pokušaj: Retry-After, samo neuspjeli izvor, bez duplikata zadataka\n";
	Scheduler::save_settings( Profiles::get( $a ), array( 'enabled' => true ) );
	$down                       = array();
	$code_of[ "{$host}prices" ] = 503;
	$retry[ "{$host}prices" ]   = 1800;
	$cycle( $a, 'offer' );
	$next = Scheduler::pending( $a, 'offer' );
	$check( 'djelomično; sljedeći pokušaj ne prije Retry-After (30 min)', 'prices/da', implode( ',', (array) ( Scheduler::state( $a )['offer']['partial']['sources'] ?? array() ) ) . '/' . $yn( $next >= time() + 1700 ) );
	$before_calls = $calls;
	$r2           = $cycle( $a, 'offer' );
	$check( 'odmah ponovno (ručno): cijene se ne zovu dok traje Retry-After; ciklus i dalje djelomičan', '0/prices', ( ( $calls[ "{$host}prices" ] ?? 0 ) - ( $before_calls[ "{$host}prices" ] ?? 0 ) ) . '/' . implode( ',', (array) ( $r2['partial'] ?? array() ) ) );
	unset( $code_of[ "{$host}prices" ], $retry[ "{$host}prices" ] );
	cbc_test_recent_edit(
		static function ( array $all ) use ( $keys, $a ): array {
			$k = $keys( $a )['prices'];
			$all[ $k ]['at']  = time() - 7200;
			$all[ $k ]['gap'] = 0;
			unset( $all[ $k ]['busy'] );
			return $all;
		}
	);
	$before_calls = $calls;
	$r2           = $cycle( $a, 'offer', false );
	$check( 'redovni ponovni pokušaj: poziva se samo neuspjeli izvor (cijene 1, zalihe 0); ciklus gotov', '1/0/done', ( ( $calls[ "{$host}prices" ] ?? 0 ) - ( $before_calls[ "{$host}prices" ] ?? 0 ) ) . '/' . ( ( $calls[ "{$host}stock" ] ?? 0 ) - ( $before_calls[ "{$host}stock" ] ?? 0 ) ) . '/' . $r2['status'] );
	$pending = static fn( string $kind ) => count( as_get_scheduled_actions( array( 'hook' => Scheduler::HOOK, 'args' => array( $a, $kind ), 'status' => 'pending', 'per_page' => 20 ), 'ids' ) );
	$check( 'po jedan zakazan zadatak ciklusa (bez duplikata)', '1/1', $pending( 'offer' ) . '/' . $pending( 'content' ) );

	echo "== 20. Lokalna obrada ne mijenja cbc_recent ni raspored\n";
	$recent_db = static fn() => wp_json_encode( array_intersect_key( (array) maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_recent'" ) ), array_flip( $keys( $a ) ) ) );
	$plan      = static fn() => wp_json_encode( array( array_map( static fn( $k ) => array_intersect_key( Scheduler::state( $a )[ $k ], array_flip( array( 'fetched', 'planned', 'last' ) ) ), Scheduler::KINDS ), array_map( static fn( $k ) => Scheduler::pending( $a, $k ), Scheduler::KINDS ) ) );
	$was       = array( $recent_db(), $plan(), array_sum( $calls ) );
	$changed   = Profiles::all()[ $a ];
	$changed['sources'][3]['fields']['short_description'] = '@d';
	$changed['sources'][3]['decimal']                     = 'dot';
	Profiles::save( $changed );
	Cycle::refresh( $a );
	as_unschedule_all_actions( Scheduler::LOCAL, array( $a ), Scheduler::GROUP );
	Cycle::local( $a );
	$check( 'bez poziva; cbc_recent i raspored isti', 'da/da/da', $yn( array_sum( $calls ) === $was[2] ) . '/' . $yn( $recent_db() === $was[0] ) . '/' . $yn( $plan() === $was[1] ) );

	echo "== 15. Valjan potpuni katalog i stvarni nestanak proizvoda: postojeća pravila\n";
	$serve[ "{$host}catalog" ] = $catalog( array( 1, 2, 3, 5 ) );
	$cycle( $a, 'content' );
	$cycle( $a, 'offer' );
	$check( 'proizvod 4 nestao iz valjanog kataloga: nije na zalihi (ništa se ne briše)', 'ne/publish', $yn( $prod( 4 )->is_in_stock() ) . '/' . get_post_status( $pid( 4 ) ) );

	echo "== 21. Neuspjela licencna provjera i dalje blokira primjenu\n";
	$lic = array( 'plan' => 'starter', 'suppliers' => 1, 'ean' => false, 'offers' => false, 'status' => 'active', 'expires_at' => 0 );
	$secret = \ConnectByCode\Support\Crypto::encrypt( (string) wp_json_encode( array( 'token' => 'cbc-test-k882', 'key' => 'CBC-TEST-K882' ) ) );
	$filter = static fn() => array( 'secret' => $secret, 'host' => 'cbc-test-k882.local', 'license' => $lic, 'activated_at' => time(), 'checked_at' => time() );
	add_filter( 'pre_option_cbc_hub_site', $filter );
	$cost[2] = '77.00';
	$put();
	$was_price = (float) $prod( 2 )->get_regular_price();
	$r2        = $cycle( $a, 'offer' );
	remove_filter( 'pre_option_cbc_hub_site', $filter );
	$check( 'izvan plana licence: ciklus se ne izvršava (skipped), cijena 2 nepromijenjena', 'skipped/' . $was_price, $r2['status'] . '/' . (float) $prod( 2 )->get_regular_price() );

	if ( '' !== $also ) {
		echo "== ALSO (kopije stvarnih datoteka; bez mreže, bez uvoza): nedostupni SFTP izvori, valjan XML katalog\n";
		$by_name = array_column( (array) ( $profiles['also']['sources'] ?? array() ), null, 'name' );
		$copies  = array();
		foreach ( array( 'catalog' => 'catalog.xml', 'product' => 'cnet-product.zip', 'text' => 'cnet-text.zip', 'en' => 'apoc-en.txt', 'hr' => 'apoc-hr.txt' ) as $k => $name ) {
			if ( is_readable( "{$also}/{$name}" ) ) {
				copy( "{$also}/{$name}", "{$work}/also-{$name}" );
				$copies[ $k ] = "{$work}/also-{$name}";
			}
		}
		if ( 5 !== count( $copies ) || ! isset( $by_name['Katalog'], $by_name['Cnet product en'] ) ) {
			$info( 'PRESKOČENO: nema kopija ALSO datoteka ili profila ALSO' );
		} else {
			$x     = 'test-k882-also';
			$spec  = static fn( string $name ) => array_intersect_key( $by_name[ $name ], array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal', 'fields' ) ) );
			$atree = array( 'id' => 'CategoryIDN', 'parent' => 'ParentCategoryIDN', 'name' => 'CategoryText', 'root' => 'empty', 'drop' => true );
			$fake  = static fn( string $sid, array $s, array $more = array() ) => array_merge( $s, array( 'id' => $sid, 'name' => $sid, 'transport' => 'http', 'url' => "https://k882also.example.com/{$sid}", 'min_interval' => 0, 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock' ), $more );
			Profiles::save(
				array(
					'id'              => $x,
					'name'            => 'CBC test K882 ALSO',
					'require_sources' => array( 'catalog' ),
					'sources'         => array(
						$fake( 'catalog', $spec( 'Katalog' ) ),
						$fake( 'product', $spec( 'Cnet product en' ) ),
						$fake( 'text', array( 'format' => 'csv', 'fields' => array( 'sku' => 'ID', 'short_description' => 'Text' ) ), array( 'link' => array( 'source' => 'product', 'to' => 'MarketingTextID' ) ) ),
						$fake( 'en', array( 'format' => 'csv', 'fields' => array( 'sku' => '#path' ) ), array( 'tree' => $atree, 'link' => array( 'source' => 'catalog', 'to' => array( 'WEB_NadGrupa', 'WEB_Grupa', 'WEB_Podgrupa' ) ) ) ),
						$fake( 'hr', array( 'format' => 'csv', 'fields' => array( 'sku' => 'CategoryIDN' ) ), array( 'tree' => $atree + array( 'label' => true ), 'link' => array( 'source' => 'en', 'to' => 'CategoryIDN' ) ) ),
					),
				)
			);
			foreach ( $copies as $k => $file ) {
				$serve[ "k882also.example.com{$k}" ] = $file;
			}
			$count  = static fn( string $where ) => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$feed} WHERE supplier = '{$x}' AND {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$t      = microtime( true );
			$res    = ( new Fetcher() )->run( Profiles::get( $x ) );
			Resolver::run( Profiles::get( $x ) );
			$info( sprintf( 'prvi dohvat: %s u %.1f s', implode( ',', array_map( static fn( $r ) => $r['source'] . ':' . $r['status'], $res ) ), microtime( true ) - $t ) );
			// Rows of the main catalog (products); staging also has rows only CNET Product has (no product of the catalog).
			$in_cat = "JSON_CONTAINS(JSON_EXTRACT(data, '$._sources'), '\"catalog\"')";
			$tally  = static fn() => array( $count( $in_cat ), $count( "{$in_cat} AND JSON_EXTRACT(data, '$._resolved.text.short_description') IS NOT NULL" ), $count( "{$in_cat} AND JSON_EXTRACT(data, '$.description') IS NOT NULL" ), $count( "{$in_cat} AND JSON_EXTRACT(data, '$.category_label') IS NOT NULL" ), $count( '1' ), $count( "JSON_EXTRACT(data, '$.description') IS NOT NULL" ) );
			$base   = $tally();
			$info( sprintf( 'jedinstvenih SKU-ova glavnog kataloga %d; od njih kratki opis razriješen iz CNET Texta (Product → Text) %d, opis iz samog kataloga %d, s HR nazivima kategorija %d; redova staginga ukupno %d, s opisom %d (i šifre samo iz CNET Producta, bez proizvoda u katalogu)', ...$base ) );
			$idx    = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT supplier, sku, data FROM {$feed} WHERE supplier LIKE %s ORDER BY supplier, sku", $wpdb->esc_like( Staging::index( $x, '' ) ) . '%' ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$idx0   = $idx();
			// A new catalog: the first 100 products cost 1.11 more; the SFTP sources are unreachable.
			$xml    = (string) file_get_contents( $copies['catalog'] );
			$skufld = (string) ( is_array( $spec( 'Katalog' )['fields']['sku'] ) ? $spec( 'Katalog' )['fields']['sku']['path'] : $spec( 'Katalog' )['fields']['sku'] );
			$costf  = $spec( 'Katalog' )['fields']['cost'] ?? '';
			$costf  = (string) ( is_array( $costf ) ? ( $costf['path'] ?? '' ) : $costf );
			$first  = (array) $wpdb->get_col( "SELECT sku FROM {$feed} WHERE supplier = '{$x}' AND JSON_EXTRACT(data, '$.cost') IS NOT NULL ORDER BY id LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$costs0 = array();
			foreach ( $first as $s ) {
				$costs0[ $s ] = (float) ( json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $x, $s ) ), true )['cost'] ?? 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$changed_n = 0;
			if ( '' !== $costf ) {
				$doc = new DOMDocument();
				$doc->loadXML( $xml, LIBXML_PARSEHUGE );
				foreach ( $doc->getElementsByTagName( $skufld ) as $node ) {
					if ( isset( $costs0[ trim( $node->textContent ) ] ) ) {
						foreach ( $node->parentNode->childNodes as $sib ) {
							if ( $sib->nodeName === $costf ) {
								$sib->textContent = number_format( (float) str_replace( ',', '.', $sib->textContent ) + 1.11, 2, '.', '' );
								++$changed_n;
							}
						}
					}
				}
				file_put_contents( "{$work}/also-catalog-new.xml", $doc->saveXML() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$serve['k882also.example.comcatalog'] = "{$work}/also-catalog-new.xml";
			}
			$down = array( 'k882also.example.comproduct' => true, 'k882also.example.comtext' => true, 'k882also.example.comen' => true, 'k882also.example.comhr' => true );
			$t    = microtime( true );
			$res  = ( new Fetcher() )->run( Profiles::get( $x ) );
			Resolver::run( Profiles::get( $x ) );
			$info( sprintf( 'drugi dohvat (SFTP izvori nedostupni): %s u %.1f s', implode( ',', array_map( static fn( $r ) => $r['source'] . ':' . $r['status'], $res ) ), microtime( true ) - $t ) );
			$up = 0;
			foreach ( $costs0 as $s => $c0 ) {
				$c1  = (float) ( json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $x, $s ) ), true )['cost'] ?? 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$up += abs( $c1 - $c0 - 1.11 ) < 0.005 ? 1 : 0;
			}
			$check( 'katalog: nabavne cijene promijenjenih proizvoda osvježene (od 100)', count( $costs0 ), $up );
			$check( 'CNET Product, CNET Text, APOC EN i HR: neuspjeli, katalog ok', 'ok/failed/failed/failed/failed', implode( '/', array_column( $res, 'status' ) ) );
			$check( 'indeksi neuspjelih izvora isti (posljednji valjani)', 'da', $yn( $idx() === $idx0 ) );
			$check( 'SKU-ova kataloga / tekst iz CNET Texta / opis kataloga / HR nazivi / redova staginga isto kao prije', implode( '/', array_slice( $base, 0, 5 ) ), implode( '/', array_slice( $tally(), 0, 5 ) ) );
			$check( 'katalog nije zadržan (identitet radi): cijene i zalihe se smiju primijeniti', '-', implode( ',', Faults::held( Profiles::get( $x ) ) ) ?: '-' );
			$info( 'upozorenje: ' . mb_substr( (string) ( Alerts::all()[ $x ]['blocked']['message'] ?? '' ), 0, 400 ) );
			$down = array();
		}
	}
} finally {
	$removed = $clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	printf( "      uklonjeno: dobavljači test-k882-*, %d proizvoda, kategorije, staging, veze, log, zadaci, lokalne kopije\n", $removed );
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_filter( (array) $profiles, static fn( $k ) => ! str_starts_with( (string) $k, 'test-k882' ), ARRAY_FILTER_USE_KEY ) ) ), md5( serialize( array_filter( (array) get_option( 'cbc_profiles' ), static fn( $k ) => ! str_starts_with( (string) $k, 'test-k882' ), ARRAY_FILTER_USE_KEY ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'raspored pravih dobavljača nepromijenjen', $sch_was, $real_sch() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp --require="$PLUGIN/tests/shop-neutral.php" eval-file "$WORK/k882.php" "$WORK" "$RESET" "$ALSO" 2>&1)"
CODE=$?
OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
