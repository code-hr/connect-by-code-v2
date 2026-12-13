#!/usr/bin/env bash
# Ručna provjera koraka 8.8.3 (pravila obrade zapisa po mapiranju): filtriranje, grupiranje,
# sortiranje, odabir i uklanjanje duplikata, isto za sve dobavljače, formate i transporte.
#
#  1–4   operatori filtriranja (tekst, broj, prazno, popis), I/ILI, nedostajući ključ, prazna vrijednost,
#        stvarna nula, neispravan broj, vodeće nule (Record_Rules nad zapisima);
#  5–12  grupiranje po jednom i više ključeva (bez sudara), prazni ključevi (zadrži / preskoči), sortiranje
#        tekst / broj / umnožak, neispravan broj nikad ne pobjeđuje, stabilan poredak neovisan o ulazu,
#        svi načini odabira, uklanjanje duplikata, sukob jedne vrijednosti;
#  13–16 cijeli tok (dohvat → staging → povezivanje): isti ključ na više polja s različitim pravilima,
#        filtar ne uklanja zapise drugim mapiranjima ni identitetu, isti ključ grupe u različitim
#        proizvodima, neposložen ulaz, višerazinsko povezivanje (vodeće nule), profil bez pravila isti;
#  17–20 neuspio izvor zadržava prethodne podatke; promjena pravila obrađuje se lokalno, bez mreže, bez
#        promjene cbc_recent i rasporeda; prekid čitanja (nastavak u više zadataka) i oporavak nakon pada;
#  21–24 odbijanje neispravne konfiguracije (profil, mapiranje, čarobnjak); pregled bez promjene podataka.
#
# Dobavljači test-k883-* s HTTP izvorima koje glumi filtar pre_http_request u ovom procesu (nijedan
# zahtjev ne izlazi iz trgovine); proizvodi CBC-TEST-K883-*. Na kraju se sve uklanja; zapisi
# ograničenja poziva stvarnih izvora se ne pišu.
#
# Opcionalno --also MAPA: kopije stvarnih ALSO datoteka (catalog.xml i cnet-resource.zip ili
# cnet-resource-en.txt.zip); provjera ih kopira u privremenu mapu i na testnom dobavljaču primjenjuje
# primjer konfiguracije (URI → galerija: MimeType počinje s image/, grupa ImageID, Width × Height
# silazno, prvi iz svake grupe, jedinstveni URI; zasebno URI → oznake: application/pdf). Bez uvoza u
# trgovinu i bez preuzimanja slika ili PDF-ova.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-3.sh                  # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-3.sh --reset          # ukloni ostatke, pa provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-3.sh --also ~/kopije  # i stvarni podaci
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

WORK="$(mktemp -d -t cbc-korak883)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k883.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Array_Node;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;

global $wpdb;

[ $work, $reset, $also ] = array_pad( $args, 3, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$info   = static fn( string $text ) => printf( "      %s\n", $text );
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException | \RuntimeException $e ) {
		return $e->getMessage();
	}
	return '-';
};
$has   = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$feed  = Schema::feed();
$ids   = array( 'test-k883-a', 'test-k883-b', 'test-k883-n', 'test-k883-c', 'test-k883-also', 'test-k883-also0' );
[ $a, $b, $n, $c ] = $ids;

// The "supplier": k883.example.com/<file>; a file in $down is unreachable.
$calls = array();
$serve = array();
$down  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$down ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'k883.example.com', 'k883also.example.com' ), true ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K883: bez HTTP zahtjeva' );
		}
		$sid           = $host . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$calls[ $sid ] = ( $calls[ $sid ] ?? 0 ) + 1;
		if ( isset( $down[ $sid ] ) ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (CBC test K883)' );
		}
		if ( ! empty( $args['filename'] ) ) {
			is_file( (string) ( $serve[ $sid ] ?? '' ) ) ? copy( $serve[ $sid ], $args['filename'] ) : file_put_contents( $args['filename'], (string) ( $serve[ $sid ] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);
$host = 'k883.example.com';

$tokens = array();
$ours   = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K883%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$row    = static fn( string $sup, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $sup, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$stage  = static fn( string $sup ) => md5( (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT supplier, sku, data, content_hash, offer_hash FROM {$feed} WHERE supplier = %s OR supplier LIKE %s ORDER BY supplier, sku", $sup, $wpdb->esc_like( Staging::index( $sup, '' ) ) . '%' ), ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$keys   = static fn( string $sup ) => Profiles::get( $sup ) ? array_map( static fn( $s ) => Recent::key( $s, Profiles::get( $sup ) ), array_column( Profiles::get( $sup )->sources, null, 'id' ) ) : array();
// A field of a staged row as text: URL lists by file name, none as "-".
$f = static function ( string $sup, string $sku, string $field ) use ( $row ): string {
	$data = $row( $sup, $sku );
	if ( ! array_key_exists( $field, $data ) ) {
		return '-';
	}
	$value = $data[ $field ];
	$list  = array_map( static fn( $v ) => is_string( $v ) && str_contains( $v, '://' ) ? basename( $v ) : (string) $v, is_array( $value ) ? $value : array( $value ) );
	return '' === implode( '', $list ) ? '(prazno)' : implode( ',', $list );
};
$clean = static function () use ( $wpdb, $keys, $ids, &$tokens ): int {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	$posts = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K883%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $posts as $product ) {
		wp_delete_post( (int) $product, true );
	}
	foreach ( $ids as $id ) {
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
		as_unschedule_all_actions( Scheduler::LOCAL, array( $id ), Scheduler::GROUP );
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}

	return count( $posts );
};

if ( array_filter( $ids, static fn( $id ) => Profiles::get( $id ) ) || $ours() ) {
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
$real_sch = static function (): array {
	$out = array();
	foreach ( array_filter( array_keys( (array) get_option( 'cbc_profiles' ) ), static fn( $id ) => ! str_starts_with( (string) $id, 'test-' ) ) as $id ) {
		$out[ $id ] = md5( (string) wp_json_encode( array( get_option( 'cbc_cycle_' . $id ), array_map( static fn( $k ) => Scheduler::pending( $id, $k ), Scheduler::KINDS ) ) ) );
	}
	return $out;
};
$sch_was  = $real_sch();
$sch_at   = gmdate( 'Y-m-d H:i:s', time() - 1 );
cbc_test_recent_start( "{$work}/recent.backup" );
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) )[0] ?? 0 );

// The queue runs here, in this process, only when the check runs it.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

$cycle = static function ( string $sup, string $kind = 'content' ): array {
	do {
		$r = Cycle::step( $sup, $kind, Budget::unlimited(), true );
	} while ( 'continue' === $r['status'] );

	return $r;
};
$fetch = static function ( string $sup ): array {
	$res = ( new Fetcher() )->run( Profiles::get( $sup ) );
	Resolver::run( Profiles::get( $sup ) );

	return array_column( $res, 'status', 'source' );
};
$writing = static fn( string $sup, string $src ) => (int) ( Profiles::state( $sup )['sources'][ $src ]['writing'] ?? 0 );

// Rules on records (Array_Node: a CSV row or JSON object): candidates as the normalization makes them.
$cands = static function ( array $rules, array $records, string $value = 'URI' ): array {
	$out = array();
	foreach ( $records as $record ) {
		$node = new Array_Node( $record );
		if ( Record_Rules::passes( $rules, $node ) ) {
			$out[] = array_merge( array( Record_Rules::value( $node, $value ) ), array_map( static fn( $k ) => Record_Rules::value( $node, $k ), Record_Rules::keys( $rules ) ) );
		}
	}
	return $out;
};
$pick = static function ( array $rules, array $records, string $value = 'URI' ) use ( $cands ): string {
	return implode( ',', array_map( static fn( $x ) => (string) $x[0], Record_Rules::keep( Record_Rules::check( $rules ), $cands( $rules, $records, $value ) ) ) );
};

try {
	echo "== 1.–4. Filtriranje: operatori, prazno, nedostaje, nula, neispravan broj, vodeće nule, I/ILI\n";
	// Per record: missing key, empty, real zero, text, leading zeros, not a number, decimal comma.
	$recs = array( array(), array( 'v' => '' ), array( 'v' => '0' ), array( 'v' => 'Abc' ), array( 'v' => '007' ), array( 'v' => '12kg' ), array( 'v' => '4,5' ) );
	$bits = static fn( string $op, $value = null ) => implode( '', array_map( static fn( $r ) => Record_Rules::passes( Record_Rules::check( array( 'filter' => array( 'when' => array( array( 'key' => 'v', 'op' => $op, 'value' => $value ) ) ) ) ), new Array_Node( $r ) ) ? '1' : '0', $recs ) );
	$check( 'tekst (bez razlike velikih slova): jednako, različito (nedostaje: ne), sadrži, ne sadrži, počinje, završava', '0001000/0110111/0001000/0110111/0000100/0000010', implode( '/', array( $bits( 'eq', 'abc' ), $bits( 'ne', 'abc' ), $bits( 'contains', 'B' ), $bits( 'not_contains', 'b' ), $bits( 'starts', '00' ), $bits( 'ends', 'KG' ) ) ) );
	$check( 'vodeće nule: tekst 007 ≠ 7, = 007; brojčano 007 = 7', '0000000/0000100/0000100', $bits( 'eq', '7' ) . '/' . $bits( 'eq', '007' ) . '/' . $bits( 'num_eq', '7' ) );
	$check( 'brojevi: > 4, ≥ 0, < 5, ≤ 4,5, ≠ 0 (prazno, nedostaje i neispravan broj nikad), = 0 samo stvarna nula', '0000101/0010101/0010001/0010001/0000101/0010000', implode( '/', array( $bits( 'gt', '4' ), $bits( 'gte', '0' ), $bits( 'lt', '5' ), $bits( 'lte', '4.5' ), $bits( 'num_ne', '0' ), $bits( 'num_eq', '0' ) ) ) );
	$check( 'prazno (nedostaje ili prazno) / nije prazno; jedna od / nijedna od (nedostaje: ne)', '1100000/0011111/0011000/0100111', implode( '/', array( $bits( 'empty' ), $bits( 'not_empty' ), $bits( 'in', array( 'ABC', '0' ) ), $bits( 'not_in', array( 'abc', '0' ) ) ) ) );
	$two  = array( array( 'key' => 'Mime', 'op' => 'starts', 'value' => 'image/' ), array( 'key' => 'W', 'op' => 'gt', 'value' => '100' ) );
	$recs = array( array( 'Mime' => 'image/jpeg', 'W' => '50' ), array( 'Mime' => 'Image/PNG', 'W' => '500' ), array( 'Mime' => 'application/pdf', 'W' => '500' ), array( 'Mime' => 'application/pdf' ) );
	$and  = implode( '', array_map( static fn( $r ) => Record_Rules::passes( Record_Rules::check( array( 'filter' => array( 'match' => 'all', 'when' => $two ) ) ), new Array_Node( $r ) ) ? '1' : '0', $recs ) );
	$or   = implode( '', array_map( static fn( $r ) => Record_Rules::passes( Record_Rules::check( array( 'filter' => array( 'match' => 'any', 'when' => $two ) ) ), new Array_Node( $r ) ) ? '1' : '0', $recs ) );
	$check( 'I (svi uvjeti) / ILI (bilo koji)', '0100/1110', "{$and}/{$or}" );

	echo "== 5.–12. Grupiranje, sortiranje, odabir, duplikati (neovisno o redoslijedu zapisa)\n";
	$imgs = array(
		array( 'URI' => 'a1', 'Img' => '10', 'W' => '75', 'H' => '75' ),
		array( 'URI' => 'a2', 'Img' => '10', 'W' => '1024', 'H' => '768' ),
		array( 'URI' => 'a3', 'Img' => '10', 'W' => '400', 'H' => '300' ),
		array( 'URI' => 'b1', 'Img' => '11', 'W' => '200', 'H' => '200' ),
		array( 'URI' => 'b2', 'Img' => '11', 'W' => 'x', 'H' => '200' ),
		array( 'URI' => 'c1', 'Img' => '', 'W' => '500', 'H' => '500' ),
		array( 'URI' => 'd1', 'W' => '300', 'H' => '300' ),
	);
	$area = array( array( 'key' => 'W', 'type' => 'product', 'by' => 'H', 'dir' => 'desc' ) );
	$grp  = static fn( string $mode, string $empty = 'keep', int $nn = 0 ) => array( 'group' => array( 'keys' => array( 'Img' ), 'empty' => $empty ), 'sort' => $area, 'select' => array( 'mode' => $mode ) + ( $nn ? array( 'n' => $nn ) : array() ) );
	$check( 'umnožak Width × Height silazno: svi zapisi (neispravan broj zadnji)', 'a2,c1,a3,d1,b1,a1,b2', $pick( array( 'sort' => $area ), $imgs ) );
	$check( 'odabir: prvi / posljednji (najmanji valjani, ne neispravan) / prvih 3', 'a2/a1/a2,c1,a3', $pick( array( 'sort' => $area, 'select' => array( 'mode' => 'first' ) ), $imgs ) . '/' . $pick( array( 'sort' => $area, 'select' => array( 'mode' => 'last' ) ), $imgs ) . '/' . $pick( array( 'sort' => $area, 'select' => array( 'mode' => 'first_n', 'n' => 3 ) ), $imgs ) );
	$run  = Record_Rules::run( Record_Rules::check( $grp( 'group_first' ) ), $cands( $grp( 'group_first' ), $imgs ) );
	$skip = Record_Rules::run( Record_Rules::check( $grp( 'group_first', 'skip' ) ), $cands( $grp( 'group_first', 'skip' ), $imgs ) );
	$check( 'grupa po ImageID, najveća iz svake grupe; prazan ključ zadržan kao zasebna grupa (4 grupe)', 'a2,c1,d1,b1/4', $pick( $grp( 'group_first' ), $imgs ) . '/' . $run['groups'] );
	$check( 'prazan ključ grupe preskočen: 2 grupe, preskočena 2 zapisa', 'a2,b1/2/2', $pick( $grp( 'group_first', 'skip' ), $imgs ) . '/' . $skip['groups'] . '/' . $skip['skipped'] );
	$check( 'prvih 2 iz svake grupe', 'a2,c1,a3,d1,b1,b2', $pick( $grp( 'group_first_n', 'keep', 2 ), $imgs ) );
	$check( 'broj uzlazno i silazno: neispravan broj zadnji u oba smjera', 'a1,b1,d1,a3,c1,a2,b2/a2,c1,a3,d1,b1,a1,b2', $pick( array( 'sort' => array( array( 'key' => 'W', 'type' => 'number' ) ) ), $imgs ) . '/' . $pick( array( 'sort' => array( array( 'key' => 'W', 'type' => 'number', 'dir' => 'desc' ) ) ), $imgs ) );
	$check( 'više kriterija: ImageID tekst uzlazno (prazno i nedostaje zadnji), zatim Width silazno', 'a2,a3,a1,b1,b2,c1,d1', $pick( array( 'sort' => array( array( 'key' => 'Img', 'type' => 'text' ), array( 'key' => 'W', 'type' => 'number', 'dir' => 'desc' ) ) ), $imgs ) );
	$check( 'tekst bez razlike velikih slova', 'A,b,c', $pick( array( 'sort' => array( array( 'key' => 'X', 'type' => 'text' ) ) ), array( array( 'X' => 'b' ), array( 'X' => 'c' ), array( 'X' => 'A' ) ), 'X' ) );
	$ties = array( array( 'URI' => 'x2', 'W' => '5' ), array( 'URI' => 'x1', 'W' => '5' ) );
	$by_w = array( 'sort' => array( array( 'key' => 'W', 'type' => 'number' ) ), 'select' => array( 'mode' => 'first' ) );
	$check( 'jednake vrijednosti: isti odabir u oba redoslijeda ulaza', 'x1/x1', $pick( $by_w, $ties ) . '/' . $pick( $by_w, array_reverse( $ties ) ) );
	mt_srand( 883 );
	$same = array();
	$part = array();
	foreach ( range( 1, 30 ) as $i ) {
		$mix = $imgs;
		shuffle( $mix );
		$same[ $pick( $grp( 'group_first_n', 'keep', 2 ), $mix ) . '|' . $pick( array( 'sort' => $area, 'select' => array( 'mode' => 'last' ) ), $mix ) ] = 1;
		// Rows of one product in two batches or tasks: keep() of the parts gives keep() of the whole.
		$at      = $i % count( $mix );
		$rules   = Record_Rules::check( $grp( 'group_first_n', 'keep', 2 ) );
		$whole   = Record_Rules::keep( $rules, $cands( $rules, $mix ) );
		$halves  = Record_Rules::keep( $rules, array_merge( Record_Rules::keep( $rules, $cands( $rules, array_slice( $mix, 0, $at ) ) ), Record_Rules::keep( $rules, $cands( $rules, array_slice( $mix, $at ) ) ) ) );
		$part[ $yn( $whole === $halves ) ] = 1;
	}
	$check( '30 nasumičnih redoslijeda: jedan rezultat; zapisi u dvije serije daju isto kao zajedno', '1/da', count( $same ) . '/' . implode( ',', array_keys( $part ) ) );
	$pairs = array( array( 'URI' => 'p', 'A' => 'x|y', 'B' => 'z' ), array( 'URI' => 'q', 'A' => 'x', 'B' => 'y|z' ), array( 'URI' => 'r', 'A' => '["x"', 'B' => '"z"]' ) );
	$comp  = array( 'group' => array( 'keys' => array( 'A', 'B' ) ), 'sort' => array( array( 'key' => 'A', 'type' => 'text' ) ), 'select' => array( 'mode' => 'group_first' ) );
	$check( 'složeni ključ grupe bez sudara (razdjelnici i navodnici u vrijednostima)', '3', Record_Rules::run( Record_Rules::check( $comp ), $cands( $comp, $pairs ) )['groups'] );
	$dup = array( array( 'u1' ), array( 'u2' ), array( 'u1' ) );
	$check( 'popis: duplikati uklonjeni uz očuvan redoslijed; bez uklanjanja svi', 'u1,u2/u1,u2,u1', implode( ',', Record_Rules::result( array(), $dup, true )[0] ) . '/' . implode( ',', Record_Rules::result( array( 'unique' => false ), $dup, true )[0] ) );
	$one = static fn( array $kept ) => wp_json_encode( Record_Rules::result( array(), $kept, false ) );
	$check( 'jedna vrijednost: dvije različite = sukob bez vrijednosti; ista dvaput = ta; nijedna = bez sukoba', '[null,true]/["v1",false]/[null,false]', $one( array( array( 'v1' ), array( 'v2' ) ) ) . '/' . $one( array( array( 'v1' ), array( 'v1' ) ) ) . '/' . $one( array() ) );

	// Feeds of supplier A: a catalog, and resources of several records per product, unsorted.
	$catalog = static fn( string $tag = '' ) => '<?xml version="1.0" encoding="UTF-8"?><items>' . implode( '', array_map( static fn( $i, $pid ) => "<item><key>CBC-TEST-K883-{$i}</key><name>CBC test K883 {$i}{$tag}</name><cost>1{$i}.00</cost><qty>5</qty><pid>{$pid}</pid></item>", array( 1, 2, 3, 4 ), array( '00123', '00456', '0789', '' ) ) ) . '</items>';
	$tsv     = static fn( array $rows ) => implode( "\n", array_map( static fn( $r ) => implode( "\t", $r ), $rows ) ) . "\n";
	$u       = static fn( string $name ) => "https://k883.example.com/media/{$name}";
	$res_rows = array(
		array( 'CBC-TEST-K883-2', $u( '2-10-small.jpg' ), 'image/jpeg', '10', '75', '75', 'Beta' ),
		array( 'CBC-TEST-K883-1', $u( '1-10-mid.jpg' ), 'image/jpeg', '10', '400', '300', 'Acme' ),
		array( 'CBC-TEST-K883-3', $u( '3-empty-a.jpg' ), 'image/jpeg', '', '300', '300', '' ),
		array( 'CBC-TEST-K883-1', $u( '1-doc.pdf' ), 'application/pdf', '', '', '', 'Docs' ),
		array( 'CBC-TEST-K883-1', $u( '1-11-big.jpg' ), 'image/png', '11', '640', '480', 'Acme' ),
		array( 'CBC-TEST-K883-2', $u( '2-10-big.jpg' ), 'image/jpeg', '10', '800', '600', 'Beta' ),
		array( 'CBC-TEST-K883-1', $u( '1-10-big.jpg' ), 'image/jpeg', '10', '1024', '768', 'Acme' ),
		array( 'CBC-TEST-K883-3', $u( '3-empty-b.jpg' ), 'image/jpeg', '', '200', '200', '' ),
		array( 'CBC-TEST-K883-1', $u( '1-11-bad.jpg' ), 'image/png', '11', 'n/a', '480', 'Acme' ),
		array( 'CBC-TEST-K883-4', $u( '4-manual.pdf' ), 'application/pdf', '', '', '', 'Docs' ),
		array( 'CBC-TEST-K883-1', $u( '1-10-small.jpg' ), 'image/jpeg', '10', '75', '75', 'Other' ),
		array( 'CBC-TEST-K883-1', $u( '1-11-big.jpg' ), 'image/png', '12', '640', '480', 'Acme' ),
		array( 'CBC-TEST-K883-3', $u( '3-doc.pdf' ), 'APPLICATION/PDF', '', '', '', '' ),
	);
	$head = array( 'sku', 'URI', 'Mime', 'Img', 'W', 'H', 'Note' );
	$serve[ "{$host}a-catalog" ] = $catalog();
	$serve[ "{$host}a-res" ]     = $tsv( array_merge( array( $head ), $res_rows ) );

	$img_only = array( 'match' => 'all', 'when' => array( array( 'key' => 'Mime', 'op' => 'starts', 'value' => 'image/' ) ) );
	$r_gal    = array( 'filter' => $img_only, 'group' => array( 'keys' => array( 'Img' ), 'empty' => 'keep' ), 'sort' => $area, 'select' => array( 'mode' => 'group_first' ), 'unique' => true );
	$r_pdf    = array( 'filter' => array( 'match' => 'all', 'when' => array( array( 'key' => 'Mime', 'op' => 'eq', 'value' => 'application/pdf' ) ) ) );
	$r_img    = array( 'filter' => $img_only, 'sort' => $area, 'select' => array( 'mode' => 'first' ) );
	$src      = static fn( string $sid, string $format, array $fields, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'transport' => 'http', 'url' => '', 'format' => $format, 'record' => 'xml' === $format ? '/items/item' : '', 'min_interval' => 0, 'fields' => $fields ), $more );
	$cat_src  = static fn( string $p ) => $src( 'catalog', 'xml', array( 'sku' => 'key', 'name' => 'name', 'cost' => 'cost', 'stock' => 'qty' ), array( 'url' => "https://k883.example.com/{$p}-catalog" ) );
	$data_a   = array(
		'id'              => $a,
		'name'            => 'CBC test K883 A',
		'require_sources' => array( 'catalog' ),
		'sources'         => array(
			$cat_src( 'a' ),
			$src(
				'res',
				'csv',
				array(
					'sku'     => 'sku',
					'gallery' => array( 'path' => 'URI', 'records' => $r_gal ),
					'tags'    => array( 'path' => 'URI', 'records' => $r_pdf ),
					'image'   => array( 'path' => 'URI', 'records' => $r_img ),
					'brand'   => array( 'path' => 'Note', 'records' => array( 'filter' => $img_only ) ),
				),
				array( 'url' => 'https://k883.example.com/a-res' )
			),
		),
	);

	echo "== 13.–14. Cijeli tok: isti ključ na više polja, filtar ne uklanja zapise drugima, neposložen ulaz\n";
	Profiles::save( $data_a );
	$check( 'profil spremljen s pravilima (provjerena i normalizirana)', 'group_first/Img/keep', ( Profiles::all()[ $a ]['sources'][1]['fields']['gallery']['records']['select']['mode'] ?? '-' ) . '/' . implode( ',', (array) ( Profiles::all()[ $a ]['sources'][1]['fields']['gallery']['records']['group']['keys'] ?? array() ) ) . '/' . ( Profiles::all()[ $a ]['sources'][1]['fields']['gallery']['records']['group']['empty'] ?? '-' ) );
	$st = $fetch( $a );
	$check( 'dohvat: katalog i resursi', 'ok/ok', implode( '/', $st ) );
	$k = static fn( int $i ) => "CBC-TEST-K883-{$i}";
	$check( 'galerija (slike, grupa ImageID, najveća, jedinstveni URI): 1 / 2 (isti ImageID kao 1, zasebno) / 3 (prazan ImageID: svaki zaseban) / 4 (samo PDF)', '1-10-big.jpg,1-11-big.jpg/2-10-big.jpg/3-empty-a.jpg,3-empty-b.jpg/-', implode( '/', array_map( static fn( $i ) => $f( $a, $k( $i ), 'gallery' ), array( 1, 2, 3, 4 ) ) ) );
	$check( 'isti ključ URI kao oznake s filtrom PDF (bez razlike velikih slova): 1 / 2 / 3 / 4', '1-doc.pdf/-/3-doc.pdf/4-manual.pdf', implode( '/', array_map( static fn( $i ) => $f( $a, $k( $i ), 'tags' ), array( 1, 2, 3, 4 ) ) ) );
	$check( 'isti ključ URI kao slika proizvoda (jedna vrijednost: najveća slika)', '1-10-big.jpg/2-10-big.jpg/3-empty-a.jpg', implode( '/', array_map( static fn( $i ) => $f( $a, $k( $i ), 'image' ), array( 1, 2, 3 ) ) ) );
	$check( 'marka iz slika: 1 sukob (Acme i Other) bez vrijednosti, 2 Beta, 3 prazno (valjan prazan rezultat)', '-/Beta/(prazno)', implode( '/', array_map( static fn( $i ) => $f( $a, $k( $i ), 'brand' ), array( 1, 2, 3 ) ) ) );
	$check( 'filtar ne uklanja zapise drugima: proizvod 4 (samo PDF) u stagingu iz kataloga i resursa, cijena i zaliha iz kataloga', 'catalog,res/14/5', implode( ',', (array) ( $row( $a, $k( 4 ) )['_sources'] ?? array() ) ) . '/' . (float) ( $row( $a, $k( 4 ) )['cost'] ?? 0 ) . '/' . ( $row( $a, $k( 4 ) )['stock'] ?? '-' ) );
	$values = static fn( string $sup ) => md5( (string) wp_json_encode( array_map( static fn( $i ) => array_intersect_key( $row( $sup, $k( $i ) ), array_flip( array( 'gallery', 'tags', 'image', 'brand' ) ) ), array( 1, 2, 3, 4 ) ) ) );
	$was_values = $values( $a );
	$was_stage  = $stage( $a );

	echo "== 6. Obrnut i promiješan redoslijed zapisa: isti rezultat\n";
	foreach ( array( 'obrnut' => array_reverse( $res_rows ), 'promiješan' => ( static function ( $r ) {
		mt_srand( 8830 );
		shuffle( $r );
		return $r;
	} )( $res_rows ) ) as $label => $rows ) {
		$serve[ "{$host}a-res" ] = $tsv( array_merge( array( $head ), $rows ) );
		$fetch( $a );
		$check( "redoslijed {$label}: vrijednosti i staging isti", 'da/da', $yn( $values( $a ) === $was_values ) . '/' . $yn( $stage( $a ) === $was_stage ) );
	}

	echo "== 15. Višerazinsko povezivanje (katalog → tablica šifri → resursi), vodeće nule\n";
	$serve[ "{$host}b-catalog" ] = $catalog();
	$serve[ "{$host}b-map" ]     = $tsv( array( array( 'pid', 'rid', 'label' ), array( '00123', 'R1', 'Prvi' ), array( '123', 'R9', 'Krivi' ), array( '00456', 'R2', 'Drugi' ) ) );
	$serve[ "{$host}b-pics" ]    = $tsv(
		array(
			array( 'rid', 'URI', 'Img', 'W', 'H' ),
			array( 'R1', $u( 'r1-a.jpg' ), '1', '100', '100' ),
			array( 'R9', $u( 'r9-huge.jpg' ), '1', '5000', '5000' ),
			array( 'R2', $u( 'r2-b.jpg' ), '1', '', '480' ),
			array( 'R1', $u( 'r1-c.jpg' ), '2', '300', '300' ),
			array( 'R2', $u( 'r2-a.jpg' ), '1', '640', '480' ),
			array( 'R1', $u( 'r1-b.jpg' ), '1', '800', '800' ),
		)
	);
	Profiles::save(
		array(
			'id'              => $b,
			'name'            => 'CBC test K883 B',
			'require_sources' => array( 'catalog' ),
			'sources'         => array(
				$cat_src( 'b' ),
				$src( 'map', 'csv', array( 'sku' => 'pid', 'short_description' => 'label' ), array( 'url' => 'https://k883.example.com/b-map', 'link' => array( 'source' => 'catalog', 'to' => 'pid' ) ) ),
				$src( 'pics', 'csv', array( 'sku' => 'rid', 'gallery' => array( 'path' => 'URI', 'records' => array( 'group' => array( 'keys' => array( 'Img' ) ), 'sort' => $area, 'select' => array( 'mode' => 'group_first' ) ) ) ), array( 'url' => 'https://k883.example.com/b-pics', 'link' => array( 'source' => 'map', 'to' => 'rid' ) ) ),
			),
		)
	);
	$st = $fetch( $b );
	$check( 'dohvat triju izvora', 'ok/ok/ok', implode( '/', $st ) );
	$check( 'proizvod 1 (00123 → R1, ne 123 → R9): naziv iz tablice, najveća po ImageID; 2 (00456 → R2, neispravna širina ne pobjeđuje); 3 bez zapisa', 'Prvi/r1-b.jpg,r1-c.jpg/r2-a.jpg/-', $f( $b, $k( 1 ), 'short_description' ) . '/' . $f( $b, $k( 1 ), 'gallery' ) . '/' . $f( $b, $k( 2 ), 'gallery' ) . '/' . $f( $b, $k( 3 ), 'gallery' ) );

	echo "== 16. Profil bez pravila: ponašanje kao prije\n";
	$serve[ "{$host}n-catalog" ] = $catalog();
	$serve[ "{$host}n-res" ]     = $tsv( array_merge( array( $head ), $res_rows ) );
	$data_n                      = array(
		'id'              => $n,
		'name'            => 'CBC test K883 N',
		'require_sources' => array( 'catalog' ),
		'sources'         => array( $cat_src( 'n' ), $src( 'res', 'csv', array( 'sku' => 'sku', 'gallery' => 'URI' ), array( 'url' => 'https://k883.example.com/n-res' ) ) ),
	);
	Profiles::save( $data_n );
	$fetch( $n );
	$gal_n = (array) ( $row( $n, $k( 1 ) )['gallery'] ?? array() );
	$check( 'profil spremljen bez izmjene; galerija svih URI-ja proizvoda 1 (i PDF), bez zapisa pravila u stagingu', 'da/6/da/ne', $yn( Profiles::all()[ $n ]['sources'][1]['fields'] === $data_n['sources'][1]['fields'] ) . '/' . count( $gal_n ) . '/' . $yn( in_array( $u( '1-doc.pdf' ), $gal_n, true ) ) . '/' . $yn( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s AND data LIKE %s", $n, '%' . $wpdb->esc_like( '"_rec"' ) . '%' ) ) > 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	echo "== 17. Neuspio izvor resursa: prethodni valjani podaci ostaju\n";
	$r1 = $cycle( $a );
	$check( 'ciklus sadržaja (svi izvori): gotov', 'done', $r1['status'] );
	$was_values = $values( $a );
	$down       = array( "{$host}a-res" => true );
	$serve[ "{$host}a-catalog" ] = $catalog( ' novi' );
	$r1   = $cycle( $a );
	$down = array();
	$check( 'resursi ne rade: djelomično (res); galerija, oznake, slika i marka isti; novi naziv iz kataloga stigao', 'res/da/CBC test K883 1 novi', implode( ',', (array) ( $r1['partial'] ?? array() ) ) . '/' . $yn( $values( $a ) === $was_values ) . '/' . $f( $a, $k( 1 ), 'name' ) );

	echo "== 18.–19. Promjena pravila: lokalna obrada bez mreže, cbc_recent i raspored isti\n";
	$recent_db = static fn() => wp_json_encode( array_intersect_key( (array) maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_recent'" ) ), array_flip( $keys( $a ) ) ) );
	$plan      = static fn() => wp_json_encode( array( array_map( static fn( $kk ) => array_intersect_key( Scheduler::state( $a )[ $kk ], array_flip( array( 'fetched', 'planned', 'last' ) ) ), Scheduler::KINDS ), array_map( static fn( $kk ) => Scheduler::pending( $a, $kk ), Scheduler::KINDS ), Profiles::state( $a )['sources']['res']['fetched'] ?? 0 ) );
	$applied   = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'applied'", $a ) );
	$local     = static function ( array $data ) use ( $a ): bool {
		Profiles::save( $data );
		Cycle::refresh( $a );
		$queued = as_has_scheduled_action( Scheduler::LOCAL, array( $a ), Scheduler::GROUP );
		as_unschedule_all_actions( Scheduler::LOCAL, array( $a ), Scheduler::GROUP );
		Cycle::local( $a );
		return $queued;
	};
	$was = array( $recent_db(), $plan(), array_sum( $calls ), $applied() );
	$changed = $data_a;
	$changed['sources'][1]['fields']['gallery']['records']['unique']          = false;
	$changed['sources'][1]['fields']['gallery']['records']['group']['empty'] = 'skip';
	$q = $local( $changed );
	$check( 'bez duplikata isključeno i prazan ključ preskočen: zadatak lokalne obrade, nove vrijednosti', 'da/1-10-big.jpg,1-11-big.jpg,1-11-big.jpg/-', $yn( $q ) . '/' . $f( $a, $k( 1 ), 'gallery' ) . '/' . $f( $a, $k( 3 ), 'gallery' ) );
	$changed['sources'][1]['fields']['image']['records']['select'] = array( 'mode' => 'last' );
	$local( $changed );
	$check( 'slika: posljednji po površini (najmanja valjana, ne neispravna)', '1-10-small.jpg', $f( $a, $k( 1 ), 'image' ) );
	$check( 'bez poziva dobavljaču, bez primjene na proizvode; cbc_recent, vrijeme dohvata i raspored isti', '0/0/da/da', ( array_sum( $calls ) - $was[2] ) . '/' . ( $applied() - $was[3] ) . '/' . $yn( $recent_db() === $was[0] ) . '/' . $yn( $plan() === $was[1] ) );
	$local( $data_a );
	$check( 'vraćena pravila: vrijednosti kao prije', 'da', $yn( $values( $a ) === $was_values ) );

	echo "== 20. Prekid čitanja i oporavak (zapisi jednog proizvoda u više zadataka)\n";
	$c_rows = array();
	foreach ( range( 1, 600 ) as $i ) {
		$c_rows[] = array( "CBC-TEST-K883C-F{$i}", "Punilo {$i}", $u( "f{$i}-a.jpg" ), '1', '10', '10' );
		$c_rows[] = array( "CBC-TEST-K883C-F{$i}", "Punilo {$i}", $u( "f{$i}-b.jpg" ), '1', '20', '20' );
	}
	$c_rows[0]    = array( 'CBC-TEST-K883C-1', 'C 1', $u( 'c1-small.jpg' ), '1', '100', '100' );
	$c_rows[600]  = array( 'CBC-TEST-K883C-1', 'C 1', $u( 'c1-big.jpg' ), '1', '900', '900' );
	$c_rows[1199] = array( 'CBC-TEST-K883C-1', 'C 1', $u( 'c1-other.jpg' ), '2', '50', '50' );
	$c_head       = array( 'sku', 'name', 'URI', 'Img', 'W', 'H' );
	$serve[ "{$host}c-catalog" ] = $tsv( array_merge( array( $c_head ), $c_rows ) );
	Profiles::save(
		array(
			'id'      => $c,
			'name'    => 'CBC test K883 C',
			'sources' => array( $src( 'catalog', 'csv', array( 'sku' => 'sku', 'name' => 'name', 'gallery' => array( 'path' => 'URI', 'records' => array( 'group' => array( 'keys' => array( 'Img' ) ), 'sort' => $area, 'select' => array( 'mode' => 'group_first' ) ) ) ), array( 'url' => 'https://k883.example.com/c-catalog' ) ) ),
		)
	);
	$cycle( $c );
	$c_whole = $f( $c, 'CBC-TEST-K883C-1', 'gallery' );
	$c_stage = $stage( $c );
	$check( 'bez prekida: najveća iz grupe 1 (zapisi na početku, sredini i kraju datoteke) i grupa 2', 'c1-big.jpg,c1-other.jpg', $c_whole );
	$mix = $c_rows;
	mt_srand( 8831 );
	shuffle( $mix );
	$serve[ "{$host}c-catalog" ] = $tsv( array_merge( array( $c_head ), $mix ) );
	$r     = Cycle::step( $c, 'content', new Budget( 0.001 ), true );
	$steps = 1;
	$mid   = $r['status'] . '/' . $yn( $writing( $c, 'catalog' ) > 0 );
	while ( 'continue' === $r['status'] && $steps < 500 ) {
		$r = Cycle::step( $c, 'content', new Budget( 0.001 ), true );
		++$steps;
	}
	$check( 'promiješan redoslijed, čitanje u ' . $steps . ' zadataka: nastavak s oznakom upisa, rezultat i staging isti', 'continue/da/' . $c_whole . '/da', $mid . '/' . $f( $c, 'CBC-TEST-K883C-1', 'gallery' ) . '/' . $yn( $stage( $c ) === $c_stage ) );
	$c_rows[] = array( 'CBC-TEST-K883C-1', 'C 1', $u( 'c1-huge.jpg' ), '1', '2000', '2000' );
	$serve[ "{$host}c-catalog" ] = $tsv( array_merge( array( $c_head ), $c_rows ) );
	$r = Cycle::step( $c, 'content', new Budget( 0.001 ), true );
	// The process "dies" here: no task goes on with the read (the cycle's phase is gone), the half-written rows stay.
	$sc                       = Scheduler::state( $c );
	$sc['content']['phase']   = '';
	$sc['content']['sources'] = array();
	Scheduler::save_state( $c, $sc );
	$half = $writing( $c, 'catalog' ) > 0;
	Cycle::enter( Profiles::get( $c ), '' );
	$check( 'pad usred čitanja: oporavak vraća posljednji valjani staging (bez djelomičnih redova)', 'continue/da/da/0/' . $c_whole, $r['status'] . '/' . $yn( $half ) . '/' . $yn( $stage( $c ) === $c_stage ) . '/' . $writing( $c, 'catalog' ) . '/' . $f( $c, 'CBC-TEST-K883C-1', 'gallery' ) );
	$r = $cycle( $c );
	$check( 'sljedeće potpuno čitanje: nova najveća slika', 'done/c1-huge.jpg,c1-other.jpg', $r['status'] . '/' . $f( $c, 'CBC-TEST-K883C-1', 'gallery' ) );

	echo "== 21.–23. Neispravna konfiguracija se odbija; spremljeno ostaje\n";
	$saved = wp_json_encode( Profiles::all()[ $a ] );
	$bad   = static function ( callable $edit ) use ( $data_a, $throws ): string {
		$d = $data_a;
		$edit( $d );
		return $throws( static fn() => Profiles::save( $d ) );
	};
	$check( 'nepoznat dio pravila', 'da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['magic'] = 1;
	} ), 'nepoznati dijelovi' ) );
	$check( 'nepodržan operator', 'da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['filter']['when'][0]['op'] = 'regex';
	} ), 'nepodržan operator' ) );
	$check( 'brojčani uvjet bez broja', 'da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['filter']['when'][] = array( 'key' => 'W', 'op' => 'gt', 'value' => 'veliko' );
	} ), 'treba broj' ) );
	$check( 'nepodržan način odabira; odabir iz grupe bez grupiranja; prvi bez sortiranja; N izvan granica', 'da/da/da/da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['select']['mode'] = 'random';
	} ), 'nepodržan odabir' ) . '/' . $has( $bad( static function ( &$d ) {
		unset( $d['sources'][1]['fields']['gallery']['records']['group'] );
	} ), 'treba grupiranje' ) . '/' . $has( $bad( static function ( &$d ) {
		unset( $d['sources'][1]['fields']['image']['records']['sort'] );
	} ), 'kriterij sortiranja' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['select'] = array( 'mode' => 'group_first_n', 'n' => 0 );
	} ), 'cijeli broj' ) );
	$check( 'nepodržana vrsta sortiranja; duplikati na polju jedne vrijednosti', 'da/da', $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['gallery']['records']['sort'][0]['type'] = 'date';
	} ), 'vrsta sortiranja' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['sources'][1]['fields']['image']['records']['unique'] = true;
	} ), 'više vrijednosti' ) );
	$check( 'pravila na šifri i zalihi se odbijaju (identitet i zaliha bez pravila obrade)', 'da/da', $has( $bad( static function ( &$d ) {
		$d['sources'][0]['fields']['sku'] = array( 'path' => 'key', 'records' => array( 'filter' => array( 'when' => array( array( 'key' => 'name', 'op' => 'not_empty' ) ) ) ) );
	} ), 'pravila obrade' ) . '/' . $has( $bad( static function ( &$d ) {
		$d['sources'][0]['fields']['stock'] = array( 'path' => 'qty', 'records' => array( 'filter' => array( 'when' => array( array( 'key' => 'qty', 'op' => 'not_empty' ) ) ) ) );
	} ), 'pravila obrade' ) );
	$check( 'odbijeno se ne sprema ni djelomično', 'da', $yn( wp_json_encode( Profiles::all()[ $a ] ) === $saved ) );

	echo "== 24. Pregled za primjer proizvoda (lokalna kopija, bez promjene podataka)\n";
	wp_set_current_user( $admin );
	$pdata       = $data_a;
	$pdata['id'] = 'test-k883-p';
	$token       = Probe::start( $pdata, array(), true );
	$tokens[]    = $token;
	cbc_test_probe( $token );
	$dr = get_transient( Probe::DRAFT . $token );
	$check( 'proba gotova', 'done', $dr['probe']['status'] ?? '-' );
	$was  = array( $stage( $a ), array_sum( $calls ), $recent_db(), $plan() );
	$pv   = Probe::rules_preview( $dr, $dr['profile']['sources'], 'res', 'gallery', 'URI', Record_Rules::check( $r_gal ) );
	$want = array(
		$k( 1 ) => '7/6/3/3/1-10-big.jpg,1-11-big.jpg',
		$k( 2 ) => '2/2/1/1/2-10-big.jpg',
		$k( 3 ) => '3/2/2/2/3-empty-a.jpg,3-empty-b.jpg',
		$k( 4 ) => '1/0/0/0/',
	);
	$got = $pv['records'] . '/' . $pv['passed'] . '/' . $pv['groups'] . '/' . $pv['selected'] . '/' . implode( ',', array_map( 'basename', $pv['values'] ) );
	$check( 'primjer ' . $pv['sku'] . ': zapisa prije filtra / nakon / grupa / odabrano / vrijednosti', $want[ $pv['sku'] ] ?? '?', $got );
	$call = cbc_test_call( array( Wizard::class, 'rules' ), array( 'token' => $token, 'id' => 'res', 'target' => 'gallery', 'key' => 'URI', 'rules' => wp_json_encode( $r_gal ) ), $admin, true );
	$check( 'čarobnjak (cbc_wizard_rules): odgovor označen kao samo primjer proizvoda, iste vrijednosti', '200/da/' . implode( ',', $pv['values'] ), $call['status'] . '/' . $yn( str_contains( (string) ( $call['json']['data']['lines'][0] ?? '' ), 'samo zapisi tog proizvoda' ) ) . '/' . implode( ',', (array) ( $call['json']['data']['values'] ?? array() ) ) );
	$bad_call = cbc_test_call( array( Wizard::class, 'rules' ), array( 'token' => $token, 'id' => 'res', 'target' => 'gallery', 'key' => 'URI', 'rules' => wp_json_encode( array( 'filter' => array( 'when' => array( array( 'key' => 'Nema', 'op' => 'eq', 'value' => 'x' ) ) ) ) ) ), $admin, true );
	$check( 'čarobnjak: nepoznat ključ u pravilu odbijen (400)', '400/da', $bad_call['status'] . '/' . $has( (string) ( $bad_call['json']['data']['message'] ?? '' ), 'ne postoji u izvoru' ) );
	$nofile                  = $dr;
	$nofile['files']['res'] = "{$work}/nema.bin";
	$check( 'bez lokalne kopije: jasna poruka, bez dohvata', 'da', $has( $throws( static fn() => Probe::rules_preview( $nofile, $nofile['profile']['sources'], 'res', 'gallery', 'URI', Record_Rules::check( $r_gal ) ) ), 'nema valjanu lokalnu kopiju' ) );
	$check( 'pregled: staging, pozivi, cbc_recent i raspored isti', 'da/0/da/da', $yn( $stage( $a ) === $was[0] ) . '/' . ( array_sum( $calls ) - $was[1] ) . '/' . $yn( $recent_db() === $was[2] ) . '/' . $yn( $plan() === $was[3] ) );
	$poll  = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true )['json']['data'] ?? array();
	$map   = cbc_test_field_map( (string) ( $poll['map'] ?? '' ) );
	$found = array_map( static fn( $s ) => $s['fields'] ?? array(), $dr['probe']['sources'] );
	// As field-map.js: the row (a key's own or one added under it) that maps the field sends its rules.
	$apply = static function ( string $sid, string $as, array $rules ) use ( $dr, $found, $map, $throws ) {
		$post = (array) json_decode( cbc_test_field_map_post( $map ), true );
		foreach ( array( 'keys', 'more' ) as $part ) {
			foreach ( (array) ( $post[ $sid ][ $part ] ?? array() ) as $i => $one ) {
				if ( $as === ( $one['as'] ?? '' ) ) {
					$post[ $sid ][ $part ][ $i ]['rules'] = $rules;
				}
			}
		}
		$out = null;
		$msg = $throws( static function () use ( $dr, $found, $post, &$out ) {
			$out = Field_Map::apply( $dr['profile']['sources'], $found, $post );
		} );
		return '-' === $msg ? $out : $msg;
	};
	$ok = $apply( 'res', 'gallery', $r_gal );
	$check( 'mapiranje: pravila retka spremljena uz polje', 'URI/group_first', is_array( $ok ) ? ( $ok[1]['fields']['gallery']['path'] ?? '-' ) . '/' . ( $ok[1]['fields']['gallery']['records']['select']['mode'] ?? '-' ) : (string) $ok );
	$err = $apply( 'res', 'gallery', array( 'filter' => array( 'when' => array( array( 'key' => 'Nema', 'op' => 'eq', 'value' => 'x' ) ) ) ) );
	$check( 'mapiranje: nepoznat ključ odbijen s poljem i izvorom', 'da/da', $has( is_string( $err ) ? $err : '', 'Pravila obrade za „Galerija proizvoda”' ) . '/' . $has( is_string( $err ) ? $err : '', 'ne postoji u izvoru' ) );
	$err = $apply( 'catalog', 'sku', array( 'filter' => array( 'when' => array( array( 'key' => 'name', 'op' => 'not_empty' ) ) ) ) );
	$check( 'mapiranje: pravila na šifri odbijena', 'da', $has( is_string( $err ) ? $err : '', 'nema pravila obrade' ) );

	if ( '' !== $also ) {
		echo "== ALSO CNET Resource (kopije stvarnih datoteka; bez mreže, bez uvoza, bez preuzimanja slika)\n";
		$by_name = array_column( (array) ( $profiles['also']['sources'] ?? array() ), null, 'name' );
		$zip     = is_readable( "{$also}/cnet-resource.zip" ) ? "{$also}/cnet-resource.zip" : "{$also}/cnet-resource-en.txt.zip";
		if ( ! is_readable( "{$also}/catalog.xml" ) || ! is_readable( $zip ) || ! isset( $by_name['Katalog'] ) ) {
			$info( 'PRESKOČENO: nema kopija catalog.xml i cnet-resource(.zip) ili profila ALSO' );
		} else {
			copy( "{$also}/catalog.xml", "{$work}/also-catalog.xml" );
			copy( $zip, "{$work}/also-resource.zip" );
			$x  = 'test-k883-also';
			$x0 = 'test-k883-also0';

			// The reference, independent of the plugin: the copy's rows read with explode() (TSV).
			$za = new ZipArchive();
			$za->open( "{$work}/also-resource.zip" );
			$entry = $za->getNameIndex( 0 );
			$za->extractTo( "{$work}/also-x", array( $entry ) );
			$za->close();
			$h    = fopen( "{$work}/also-x/{$entry}", 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$cols = array_flip( explode( "\t", rtrim( (string) fgets( $h ), "\r\n" ) ) );
			$stat = array( 'rows' => 0, 'img' => 0, 'pdf' => 0, 'other' => 0, 'img_id' => 0, 'img_no_id' => 0, 'img_no_dim' => 0, 'pdf_no' => 0 );
			$grp_of = array(); // ProductID => ImageID (or "\0n") => [ [uri, area|null], ... ]
			$pdfs   = array();
			$lines  = array();
			$num    = static fn( string $v ) => preg_match( '/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/', trim( $v ) ) ? (float) str_replace( ',', '.', trim( $v ) ) : null;
			while ( false !== ( $line = fgets( $h ) ) ) {
				$line = rtrim( $line, "\r\n" );
				if ( '' === $line ) {
					continue;
				}
				$lines[] = $line;
				$v       = explode( "\t", $line );
				$get     = static fn( string $col ) => trim( (string) ( $v[ $cols[ $col ] ] ?? '' ) );
				++$stat['rows'];
				$mime = strtolower( $get( 'MimeType' ) );
				if ( str_starts_with( $mime, 'image/' ) ) {
					++$stat['img'];
					$id = $get( 'ImageID' );
					'' !== $id ? ++$stat['img_id'] : ++$stat['img_no_id'];
					( '' === $get( 'Width' ) || '' === $get( 'Height' ) ) && ++$stat['img_no_dim'];
					$w    = $num( $get( 'Width' ) );
					$hh   = $num( $get( 'Height' ) );
					$gkey = '' !== $id ? $id : "\0" . $stat['rows'];
					$grp_of[ mb_strtolower( $get( 'ProductID' ) ) ][ $gkey ][] = array( $get( 'URI' ), null === $w || null === $hh ? null : $w * $hh, $w, $hh );
				} elseif ( 'application/pdf' === $mime ) {
					++$stat['pdf'];
					$pdfs[ $get( 'URI' ) ] = 1;
					( '' === $get( 'ImageID' ) && '' === $get( 'Width' ) && '' === $get( 'Height' ) ) && ++$stat['pdf_no'];
				} else {
					++$stat['other'];
				}
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$groups = array_sum( array_map( 'count', $grp_of ) );
			$info( sprintf( 'datoteka: %s zapisa; slika %s, PDF %s, ostalo %s; slika s ImageID %s, bez ImageID %s, bez dimenzija %s; PDF bez ImageID i dimenzija %s', number_format( $stat['rows'], 0, ',', '.' ), number_format( $stat['img'], 0, ',', '.' ), number_format( $stat['pdf'], 0, ',', '.' ), $stat['other'], number_format( $stat['img_id'], 0, ',', '.' ), $stat['img_no_id'], $stat['img_no_dim'], number_format( $stat['pdf_no'], 0, ',', '.' ) ) );

			// Catalog skus (main source) for the counts.
			$sku_key = (string) ( is_array( $by_name['Katalog']['fields']['sku'] ) ? $by_name['Katalog']['fields']['sku']['path'] : $by_name['Katalog']['fields']['sku'] );
			$cat     = array();
			$xr      = new XMLReader();
			$xr->open( "{$work}/also-catalog.xml" );
			while ( $xr->read() ) {
				if ( XMLReader::ELEMENT === $xr->nodeType && $xr->name === $sku_key ) {
					$cat[ mb_strtolower( trim( $xr->readString() ) ) ] = 1;
				}
			}
			$xr->close();

			$spec  = array_intersect_key( $by_name['Katalog'], array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal', 'fields' ) ) );
			$fake  = static fn( string $sid, string $file, array $s ) => array_merge( $s, array( 'id' => $sid, 'name' => $sid, 'transport' => 'http', 'url' => "https://k883also.example.com/{$file}", 'min_interval' => 0, 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock' ) );
			$rgal  = array(
				'filter' => array( 'match' => 'all', 'when' => array( array( 'key' => 'MimeType', 'op' => 'starts', 'value' => 'image/' ) ) ),
				'group'  => array( 'keys' => array( 'ImageID' ), 'empty' => 'keep' ),
				'sort'   => array( array( 'key' => 'Width', 'type' => 'product', 'by' => 'Height', 'dir' => 'desc' ) ),
				'select' => array( 'mode' => 'group_first' ),
				'unique' => true,
			);
			$rpdf  = array( 'filter' => array( 'match' => 'all', 'when' => array( array( 'key' => 'MimeType', 'op' => 'eq', 'value' => 'application/pdf' ) ) ) );
			$serve['k883also.example.comcatalog'] = "{$work}/also-catalog.xml";
			$serve['k883also.example.comres']     = "{$work}/also-resource.zip";
			$serve['k883also.example.comcat0']    = "{$work}/also-catalog.xml";
			$serve['k883also.example.comres0']    = "{$work}/also-resource.zip";
			$measure = static function ( string $sup ) use ( $fetch, $wpdb, $feed ): array {
				function_exists( 'memory_reset_peak_usage' ) && memory_reset_peak_usage();
				$mem = memory_get_usage();
				$t   = microtime( true );
				$st  = $fetch( $sup );
				$sec = microtime( true ) - $t;
				$out = array( $st, $sec, ( memory_get_peak_usage() - $mem ) / 1048576 );
				$out[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(LENGTH(data)), 0) FROM {$feed} WHERE supplier = %s", $sup ) ) / 1048576; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return $out;
			};
			Profiles::save( array( 'id' => $x0, 'name' => 'CBC test K883 ALSO bez pravila', 'require_sources' => array( 'catalog' ), 'sources' => array( $fake( 'catalog', 'cat0', $spec ), $fake( 'res', 'res0', array( 'format' => 'csv', 'fields' => array( 'sku' => 'ProductID', 'gallery' => 'URI' ) ) ) ) ) );
			Profiles::save( array( 'id' => $x, 'name' => 'CBC test K883 ALSO', 'require_sources' => array( 'catalog' ), 'sources' => array( $fake( 'catalog', 'catalog', $spec ), $fake( 'res', 'res', array( 'format' => 'csv', 'fields' => array( 'sku' => 'ProductID', 'gallery' => array( 'path' => 'URI', 'records' => $rgal ), 'tags' => array( 'path' => 'URI', 'records' => $rpdf ) ) ) ) ) ) );
			$m0 = $measure( $x0 );
			$m1 = $measure( $x );
			$info( sprintf( 'bez pravila (galerija svih URI-ja): %s, %.1f s, vršna memorija +%.1f MB, staging %.1f MB', implode( '/', $m0[0] ), $m0[1], $m0[2], $m0[3] ) );
			$info( sprintf( 's pravilima (galerija + PDF):        %s, %.1f s, vršna memorija +%.1f MB, staging %.1f MB', implode( '/', $m1[0] ), $m1[1], $m1[2], $m1[3] ) );
			$check( 'ALSO: oba dohvata uspješna', 'ok/ok/ok/ok', implode( '/', $m0[0] ) . '/' . implode( '/', $m1[0] ) );

			// The plugin's galleries and PDFs per sku (all staged rows), read in batches.
			$got_gal = array();
			$got_pdf = array();
			$last    = 0;
			do {
				$batch = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data FROM {$feed} WHERE supplier = %s AND id > %d ORDER BY id LIMIT 5000", $x, $last ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $batch as $one ) {
					$last = (int) $one['id'];
					$d    = (array) json_decode( (string) $one['data'], true );
					if ( ! empty( $d['gallery'] ) ) {
						$got_gal[ mb_strtolower( $one['sku'] ) ] = (array) $d['gallery'];
					}
					if ( ! empty( $d['tags'] ) ) {
						$got_pdf[ mb_strtolower( $one['sku'] ) ] = (array) $d['tags'];
					}
				}
			} while ( $batch );

			// Per group: the largest valid area (and its URIs); a group without a valid size has none.
			$ok_groups = 0;
			$no_size   = 0;
			$unique    = array();
			$per_sku   = 0;
			$extra     = 0;
			foreach ( $grp_of as $pid => $gs ) {
				$chosen = array_flip( $got_gal[ $pid ] ?? array() );
				$best   = array();
				foreach ( $gs as $members ) {
					$areas = array_filter( array_column( $members, 1 ), static fn( $v ) => null !== $v );
					// Without a valid size no record wins on size: each of them may be the group's (its own, without ImageID).
					if ( ! $areas ) {
						++$no_size;
						$best += array_flip( array_column( $members, 0 ) );
						continue;
					}
					$max  = max( $areas );
					$tops = array_column( array_filter( $members, static fn( $m ) => $m[1] === $max ), 0 );
					$best += array_flip( $tops );
					$ok_groups += array_intersect_key( $chosen, array_flip( $tops ) ) ? 1 : 0;
				}
				foreach ( array_keys( $chosen ) as $uri ) {
					$unique[ $uri ] = 1;
					$extra         += isset( $best[ $uri ] ) ? 0 : 1;
				}
				$per_sku += count( $chosen );
			}
			$in_cat_gal = count( array_intersect_key( $got_gal, $cat ) );
			$in_cat_pdf = count( array_intersect_key( $got_pdf, $cat ) );
			$info( sprintf( 'grupa (proizvod + ImageID; slika bez ImageID je svoja grupa): %s; grupa bez valjanih dimenzija %s', number_format( $groups, 0, ',', '.' ), $no_size ) );
			$info( sprintf( 'odabrano: %s URI-ja u galerijama (%s jedinstvenih); šifri s galerijom %s, od toga u katalogu %s (katalog %s šifri); šifri s PDF-om %s, u katalogu %s', number_format( $per_sku, 0, ',', '.' ), number_format( count( $unique ), 0, ',', '.' ), number_format( count( $got_gal ), 0, ',', '.' ), number_format( $in_cat_gal, 0, ',', '.' ), number_format( count( $cat ), 0, ',', '.' ), number_format( count( $got_pdf ), 0, ',', '.' ), number_format( $in_cat_pdf, 0, ',', '.' ) ) );
			$check( 'ALSO: svaka grupa s valjanim dimenzijama ima odabranu najveću rezoluciju; nijedan odabrani URI nije manji od najvećeg u svojoj grupi', ( $groups - $no_size ) . '/0', $ok_groups . '/' . $extra );
			$check( 'ALSO: šifri s galerijom = šifri sa slikama u datoteci; po grupi točno jedan URI (osim istih URI-ja)', count( $grp_of ) . '/da', count( $got_gal ) . '/' . $yn( $per_sku <= $groups ) );
			$pdf_in_gal = 0;
			foreach ( $got_gal as $list ) {
				foreach ( $list as $uri ) {
					$pdf_in_gal += isset( $pdfs[ $uri ] ) ? 1 : 0;
				}
			}
			$img_in_pdf = 0;
			$pdf_count  = 0;
			foreach ( $got_pdf as $list ) {
				foreach ( $list as $uri ) {
					++$pdf_count;
					$img_in_pdf += isset( $pdfs[ $uri ] ) ? 0 : 1;
				}
			}
			$check( 'ALSO: zasebno mapiranje PDF-ova (oznake) ne utječe na galeriju: PDF u galeriji / slika među PDF-ovima / PDF URI-ja', '0/0/' . count( $pdfs ), $pdf_in_gal . '/' . $img_in_pdf . '/' . count( array_unique( array_merge( ...array_values( $got_pdf ) ) ) ) );

			// Examples: a product with the most sizes of one image, every size and the one chosen.
			$pid_ex = '';
			$gid_ex = '';
			$most   = 0;
			foreach ( $grp_of as $pid => $gs ) {
				foreach ( $gs as $gid => $members ) {
					if ( count( $members ) > $most && isset( $cat[ $pid ] ) ) {
						[ $most, $pid_ex, $gid_ex ] = array( count( $members ), $pid, $gid );
					}
				}
			}
			if ( '' !== $pid_ex ) {
				$chosen = array_flip( $got_gal[ $pid_ex ] ?? array() );
				$info( sprintf( 'primjer: šifra %s, ImageID %s (%d rezolucija; galerija ima %d slika):', strtoupper( $pid_ex ), $gid_ex, $most, count( $chosen ) ) );
				$ex = $grp_of[ $pid_ex ][ $gid_ex ];
				usort( $ex, static fn( $p, $q ) => ( $q[1] ?? -1 ) <=> ( $p[1] ?? -1 ) );
				foreach ( $ex as $m ) {
					$info( sprintf( '  %s × %s  %s%s', $m[2] ?? '?', $m[3] ?? '?', basename( wp_parse_url( $m[0], PHP_URL_PATH ) ?: $m[0] ), isset( $chosen[ $m[0] ] ) ? '  ← odabrano' : '' ) );
				}
			}

			// The same file, rows in another order: the same galleries and PDFs.
			ksort( $got_gal );
			ksort( $got_pdf );
			$was_gal = md5( (string) wp_json_encode( array( $got_gal, $got_pdf ) ) );
			mt_srand( 883 );
			shuffle( $lines );
			$h = fopen( "{$work}/also-shuffled.txt", 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fwrite( $h, implode( "\t", array_keys( $cols ) ) . "\n" . implode( "\n", $lines ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			unset( $lines );
			$serve['k883also.example.comres']  = "{$work}/also-shuffled.txt";
			$serve['k883also.example.comres0'] = "{$work}/also-shuffled.txt";
			$m3      = $measure( $x0 );
			$m2      = $measure( $x );
			$got_gal = array();
			$got_pdf = array();
			$last    = 0;
			do {
				$batch = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data FROM {$feed} WHERE supplier = %s AND id > %d ORDER BY id LIMIT 5000", $x, $last ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $batch as $one ) {
					$last = (int) $one['id'];
					$d    = (array) json_decode( (string) $one['data'], true );
					if ( ! empty( $d['gallery'] ) ) {
						$got_gal[ mb_strtolower( $one['sku'] ) ] = (array) $d['gallery'];
					}
					if ( ! empty( $d['tags'] ) ) {
						$got_pdf[ mb_strtolower( $one['sku'] ) ] = (array) $d['tags'];
					}
				}
			} while ( $batch );
			ksort( $got_gal );
			ksort( $got_pdf );
			$info( sprintf( 'promiješani redoslijed (zapisi proizvoda raspršeni po datoteci): bez pravila %.1f s, +%.1f MB; s pravilima %.1f s, +%.1f MB, staging %.1f MB', $m3[1], $m3[2], $m2[1], $m2[2], $m2[3] ) );
			$check( 'ALSO: promiješan redoslijed svih zapisa daje iste galerije (i redoslijed u njima) i PDF-ove', 'da', $yn( md5( (string) wp_json_encode( array( $got_gal, $got_pdf ) ) ) === $was_gal ) );
		}
	}
} finally {
	$removed    = $clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	printf( "      uklonjeno: dobavljači test-k883-*, nacrt probe, %d proizvoda, staging, veze, log, zadaci, lokalne kopije\n", $removed );
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_filter( (array) $profiles, static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k883' ), ARRAY_FILTER_USE_KEY ) ) ), md5( serialize( array_filter( (array) get_option( 'cbc_profiles' ), static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k883' ), ARRAY_FILTER_USE_KEY ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	// A real supplier's own scheduled cycle may run meanwhile (WP-Cron of the shop): then its log says so.
	$moved = array();
	foreach ( $real_sch() as $id => $plan ) {
		if ( ( $sch_was[ $id ] ?? '' ) === $plan ) {
			continue;
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND created >= %s AND event IN ('cycle_done','cycle_partial','cycle_failed','cycle_skipped','cycle_late','lock_busy')", $id, $sch_at ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$info( "raspored {$id}: promijenio ga je njegov stvarni redovni ciklus (WP-Cron trgovine) za vrijeme provjere, ne ova provjera" );
		} else {
			$moved[] = $id;
		}
	}
	$check( 'raspored pravih dobavljača: test ga nije mijenjao', '-', implode( ',', $moved ) ?: '-' );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k883.php" "$WORK" "$RESET" "$ALSO" 2>&1)"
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
