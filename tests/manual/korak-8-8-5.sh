#!/usr/bin/env bash
# Ručna provjera koraka 8.8.5 (zamjenske vrijednosti i potpuni Quick Connect predlošci). Modal
# Postavke mapiranja (Zamjenske vrijednosti) provjerava korisnik u pregledniku.
#
#  1  profil: lanac prefer → vlastiti ključ → fallback razvija se po izvorima (polje~mjesto); šifra,
#     cijena, zaliha i kategorija nemaju zamjenu; isto polje u izvoru kandidata i dva lanca istog polja
#     se odbijaju; kandidat izvora isključene cjeline ili uklonjenog izvora se preskače;
#  2  Staging::fallback(): prva valjana vrijednost, nula je valjana, prazno i prazan popis nisu, bez
#     valjane polje zadržava staru vrijednost;
#  3  cijeli tok na testnom dobavljaču (HTTP lažiran, bez mreže): povezani izvor ispred kataloga,
#     zamjena iz istog izvora s vlastitom obradom, izravan drugi izvor, galerija (prvi neprazan popis),
#     slika iz višerazinske veze s pravilima obrade; nestanak vrijednosti prelazi na sljedeću, bez
#     ijedne valjane ostaje stara; neuspio izvor zadržava posljednje valjane podatke (8.8.2); promjena
#     redoslijeda je lokalna obrada bez poziva dobavljaču, bez primjene i bez promjene rasporeda;
#  4  Field_Map: lanac u modalu (prikaz i spremanje, izvor isključene cjeline ostaje, odbijanje);
#  5  predlošci ASBIS, MICROLINE, MSAN i ALSO: stvarno stvaranje novih profila (testni id, lažne adrese)
#     i čitanje kopija uzoraka u privremenoj mapi; ALSO s dodatnim podacima uključenim i isključenim i
#     naknadno uključivanje na starijem profilu (lanci se dodaju samo nepromijenjenim poljima).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-5.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-5.sh --reset    # ukloni ostatke, pa provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-8-5.sh --also MAPA # i kopije stvarnih ALSO datoteka
#
# Opcionalno --also MAPA (6): kopije stvarnih CNET i APOC datoteka (cnet-product-en.txt.zip,
# cnet-text-en.txt.zip, cnet-resource-en.txt.zip, apoc-en.txt, apoc-hr.txt) kopiraju se u privremenu
# mapu i poslužuju lažiranim HTTP-om predlošku ALSO s dodatnim podacima uključenim i isključenim.
# Katalog je sintetički (stvarne šifre CNET proizvoda), jer kopije kataloga nema; očekivanja se računaju
# neovisno, izravno iz kopija.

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

WORK="$(mktemp -d -t cbc-korak885)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

# Copies of the samples (never the originals): read only from the check's own folder.
for f in microline-catalog.xml microline-price-full.xml asbis-itemList.xml asbis-PriceAvail.xml msan-products.xml msan-prices.xml also-catalog.xml; do
	[ -f "$PLUGIN/tests/fixtures/$f" ] && cp "$PLUGIN/tests/fixtures/$f" "$WORK/$f"
done

if [ -n "$ALSO" ]; then
	mkdir "$WORK/also"
	for f in cnet-product-en.txt.zip cnet-text-en.txt.zip cnet-resource-en.txt.zip apoc-en.txt apoc-hr.txt; do
		[ -f "$ALSO/$f" ] && cp "$ALSO/$f" "$WORK/also/$f"
	done
fi

cat > "$WORK/k885.php" <<'PHP'
<?php
use ConnectByCode\Admin\Connection;
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Recent;
use ConnectByCode\Support\Alerts;

global $wpdb;

[ $work, $reset, $also_dir ] = array_pad( $args, 3, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn     = static fn( $v ) => $v ? 'da' : 'ne';
$throws = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \InvalidArgumentException | \RuntimeException $e ) {
		return $e->getMessage();
	}
	return '-';
};
$has  = static fn( string $text, string $part ) => str_contains( $text, $part ) ? 'da' : 'ne: ' . $text;
$feed = Schema::feed();
$sup  = 'test-k885';
$ids  = array( $sup, 'test-k885-old', 'test-k885-real', 'test-k885-real0' );
$host = 'k885.example.com';

$calls = array();
$serve = array();
$down  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$calls, &$serve, &$down, $host ) {
		if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K885: bez HTTP zahtjeva' );
		}
		$sid           = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$calls[ $sid ] = ( $calls[ $sid ] ?? 0 ) + 1;
		if ( isset( $down[ $sid ] ) ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (CBC test K885)' );
		}
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], (string) ( $serve[ $sid ] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

$row  = static fn( string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$feed} WHERE supplier = %s AND sku = %s", $sup, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$f    = static function ( string $sku, string $field ) use ( $row ): string {
	$data = $row( $sku );
	if ( ! array_key_exists( $field, $data ) ) {
		return '-';
	}
	$v = $data[ $field ];
	return is_array( $v ) ? implode( ',', array_map( static fn( $x ) => basename( (string) $x ), $v ) ) : ( is_string( $v ) && str_contains( $v, '://' ) ? basename( $v ) : var_export( $v, true ) );
};
$keys  = static fn( string $id ) => Profiles::get( $id ) ? array_map( static fn( $s ) => Recent::key( $s, Profiles::get( $id ) ), array_column( Profiles::get( $id )->sources, null, 'id' ) ) : array();
$clean = static function () use ( $wpdb, $keys, $ids ): void {
	foreach ( array_merge( $ids, array( 'test-k885-asbis', 'test-k885-microline', 'test-k885-msan', 'test-k885-also' ) ) as $id ) {
		foreach ( $keys( $id ) as $key ) {
			wp_delete_file( Certs::dir() . "/feed-{$key}.bin" );
		}
		if ( Profiles::get( $id ) || isset( Profiles::all()[ $id ] ) ) {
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
};

if ( array_filter( array_keys( (array) get_option( 'cbc_profiles' ) ), static fn( $id ) => str_starts_with( (string) $id, 'test-k885' ) ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen ostatak prethodnog pokretanja\n";
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$profiles = get_option( 'cbc_profiles' );
cbc_test_recent_start( "{$work}/recent.backup" );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
foreach ( array( 'woocommerce_weight_unit' => 'kg', 'woocommerce_dimension_unit' => 'cm' ) as $option => $unit ) {
	add_filter( 'pre_option_' . $option, static fn() => $unit );
}

$fetch = static function () use ( $sup ): string {
	$res = ( new Fetcher() )->run( Profiles::get( $sup ) );
	Resolver::run( Profiles::get( $sup ) );

	return implode( '/', array_column( $res, 'status', 'source' ) );
};
$tsv = static fn( array $rows ) => implode( "\n", array_map( static fn( $r ) => implode( "\t", $r ), $rows ) ) . "\n";
$src = static fn( string $sid, array $fields, array $more = array() ) => array_merge( array( 'id' => $sid, 'name' => ucfirst( $sid ), 'role' => 'catalog' === $sid ? 'catalog' : 'price_stock', 'transport' => 'http', 'url' => "https://{$host}/{$sid}", 'format' => 'csv', 'min_interval' => 0, 'fields' => $fields ), $more );
$k   = static fn( int $i ) => "CBC-TEST-K885-{$i}";
$u   = static fn( string $name ) => "https://{$host}/media/{$name}";

try {
	echo "== 1. Profil: lanac zamjenskih vrijednosti\n";
	$base = static fn( array $fields, array $more = array() ) => array( 'id' => 'test-k885-x', 'sources' => array_merge( array( $src( 'catalog', array_merge( array( 'sku' => 'sku', 'name' => 'name' ), $fields ) ) ), $more ) );
	$p    = Profile::from_array( $base( array( 'description' => array( 'path' => 'Opis', 'prefer' => array( array( 'source' => 'text', 'path' => 'Text' ) ), 'fallback' => array( array( 'path' => 'Short', 'before' => 'K: ' ) ) ) ), array( $src( 'text', array( 'sku' => 'ID' ), array( 'link' => array( 'source' => 'catalog', 'to' => 'TID' ) ) ) ) ) );
	$own  = array_map( static fn( $s ) => implode( ',', array_keys( Profile::own( $s ) ) ), array_column( $p->sources, null, 'id' ) );
	$check( 'razvoj po izvorima: katalog description~1 (Opis) i ~2 (Short s obradom), povezani izvor description~0', 'sku,name,description~1,description~2|sku,description~0|K: ', $own['catalog'] . '|' . $own['text'] . '|' . ( Profile::own( $p->sources[0] )['description~2']['before'] ?? '-' ) );
	$check( 'polje u JSON-u profila ostaje kako je spremljeno (prefer, fallback)', 'Opis/text/catalog', ( $p->sources[0]['fields']['description']['path'] ?? '-' ) . '/' . ( $p->sources[0]['fields']['description']['prefer'][0]['source'] ?? '-' ) . '/' . ( $p->sources[0]['fields']['description']['fallback'][0]['source'] ?? '-' ) );
	$plain = Profile::from_array( $base( array( 'description' => 'Opis' ) ) );
	$check( 'profil bez lanca nema razvoja (mapiranje i hash kao prije)', 'ne', $yn( isset( $plain->sources[0]['own'] ) ) );
	foreach ( array( 'sku', 'cost', 'stock', 'category_path' ) as $fixed ) {
		$fields = array( 'cost' => 'c', 'stock' => 'q' );
		$fields[ $fixed ] = array( 'path' => 'sku' === $fixed ? 'sku' : 'x', 'fallback' => array( array( 'path' => 'y' ) ) );
		$check( "{$fixed}: bez zamjenskih vrijednosti", 'da', $has( $throws( static fn() => Profile::from_array( array( 'id' => 'test-k885-x', 'sources' => array( $src( 'catalog', array_merge( array( 'sku' => 'sku', 'name' => 'n' ), $fields ) ) ) ) ) ), 'ne može imati zamjenske vrijednosti' ) );
	}
	$check( 'kandidat izvora koji profil ne čita (uklonjen) se preskače: obično mapiranje', 'Opis', Profile::own( Profile::from_array( $base( array( 'description' => array( 'path' => 'Opis', 'fallback' => array( array( 'source' => 'nema', 'path' => 'x' ) ) ) ) ) )->sources[0] )['description']['path'] ?? '-' );
	$check( 'izvor kandidata mapira isto polje i sam: odbija se', 'da', $has( $throws( static fn() => Profile::from_array( $base( array( 'description' => array( 'path' => 'Opis', 'fallback' => array( array( 'source' => 'text', 'path' => 'Text' ) ) ) ), array( $src( 'text', array( 'sku' => 'ID', 'description' => 'D' ) ) ) ) ) ), 'jedan lanac' ) );
	$check( 'kandidat bez ključa se odbija', 'da', $has( $throws( static fn() => Profile::from_array( $base( array( 'description' => array( 'path' => 'Opis', 'fallback' => array( array( 'path' => '' ) ) ) ) ) ) ), 'mora navesti ključ' ) );
	$parked = Profile::from_array(
		array(
			'id'      => 'test-k885-x',
			'groups'  => array( 'extra' => array( 'label' => 'E', 'optional' => true, 'enabled' => false, 'sources' => array( $src( 'text', array( 'sku' => 'ID' ), array( 'group' => 'extra' ) ) ) ) ),
			'sources' => array( $src( 'catalog', array( 'sku' => 'sku', 'name' => 'n', 'description' => array( 'path' => 'Opis', 'prefer' => array( array( 'source' => 'text', 'path' => 'Text' ) ) ) ) ) ),
		)
	);
	$check( 'kandidat isključene cjeline preskače se: ostaje obično mapiranje kataloga', 'Opis', ( Profile::own( $parked->sources[0] )['description']['path'] ?? '-' ) );

	echo "== 2. Staging::fallback()\n";
	$fb = static fn( array $d, string $field ) => wp_json_encode( Staging::fallback( $d )[ $field ] ?? null, JSON_UNESCAPED_UNICODE );
	$check( 'prva valjana redom (prazno i razmaci nisu valjani)', '"c"', $fb( array( 'name~0' => '', 'name~1' => '  ', 'name~2' => 'c', 'name~3' => 'd' ), 'name' ) );
	$check( 'nula i false su valjani', '0/false', $fb( array( 'weight~0' => null, 'weight~1' => 0, 'weight~2' => 5 ), 'weight' ) . '/' . $fb( array( 'x~0' => false, 'x~1' => true ), 'x' ) );
	$check( 'popis: prvi neprazan skup', '["b"]', $fb( array( 'gallery~0' => array(), 'gallery~1' => array( 'b' ), 'gallery~2' => array( 'c' ) ), 'gallery' ) );
	$check( 'bez valjane: polje zadržava staru vrijednost', '"staro"', $fb( array( 'name' => 'staro', 'name~0' => '', 'name~1' => array() ), 'name' ) );
	$check( 'redoslijed po mjestu, ne po redoslijedu ključeva u retku', '"prvi"', $fb( array( 'name~10' => 'deseti', 'name~2' => 'prvi' ), 'name' ) );

	echo "== 3. Cijeli tok (lažirani HTTP, bez mreže)\n";
	$serve['catalog'] = $tsv(
		array(
			array( 'sku', 'name', 'cost', 'qty', 'TID', 'Opis', 'Short', 'W', 'G', 'Img', 'PID' ),
			array( $k( 1 ), 'P1', '10', '1', 'T1', 'Opis 1', 'Kratki 1', '0', $u( '1-g.jpg' ), $u( '1-img.jpg' ), 'M1' ),
			array( $k( 2 ), 'P2', '10', '1', 'T2', 'Opis 2', 'Kratki 2', '', '', '', 'M2' ),
			array( $k( 3 ), 'P3', '10', '1', '', '', 'Kratki 3', 'x', '', '', '' ),
			array( $k( 4 ), 'P4', '10', '1', '', '', '', '', '', '', '' ),
		)
	);
	$serve['text']  = $tsv( array( array( 'ID', 'Text' ), array( 'T1', 'CNET 1' ), array( 'T2', '' ) ) );
	$serve['extra'] = $tsv( array( array( 'sku', 'Mass', 'Pics' ), array( $k( 1 ), '9', $u( '1-x.jpg' ) ), array( $k( 2 ), '2,5', $u( '2-x.jpg' ) ), array( $k( 3 ), '3', '' ) ) );
	$serve['map']   = $tsv( array( array( 'pid', 'rid' ), array( 'M1', 'R1' ), array( 'M2', 'R2' ) ) );
	$serve['pics']  = $tsv( array( array( 'rid', 'URI', 'Mime', 'Wd' ), array( 'R2', $u( '2-small.jpg' ), 'image/jpeg', '100' ), array( 'R2', $u( '2-doc.pdf' ), 'application/pdf', '9000' ), array( 'R2', $u( '2-big.jpg' ), 'image/jpeg', '800' ) ) );
	$largest = array(
		'filter' => array( 'when' => array( array( 'key' => 'Mime', 'op' => 'starts', 'value' => 'image/' ) ) ),
		'sort'   => array( array( 'key' => 'Wd', 'type' => 'number', 'dir' => 'desc' ) ),
		'select' => array( 'mode' => 'first' ),
	);
	$data = array(
		'id'              => $sup,
		'name'            => 'CBC test K885',
		'require_sources' => array( 'catalog' ),
		'sources'         => array(
			$src(
				'catalog',
				array(
					'sku'         => 'sku',
					'name'        => 'name',
					'cost'        => 'cost',
					'stock'       => 'qty',
					'description' => array( 'path' => 'Opis', 'prefer' => array( array( 'source' => 'text', 'path' => 'Text' ) ), 'fallback' => array( array( 'path' => 'Short', 'before' => 'K: ' ) ) ),
					'weight'      => array( 'path' => 'W', 'fallback' => array( array( 'source' => 'extra', 'path' => 'Mass', 'decimal' => 'comma' ) ) ),
					'gallery'     => array( 'path' => 'G', 'fallback' => array( array( 'source' => 'extra', 'path' => 'Pics' ) ) ),
					'image'       => array( 'path' => 'Img', 'fallback' => array( array( 'source' => 'pics', 'path' => 'URI', 'records' => $largest ) ) ),
				)
			),
			$src( 'text', array( 'sku' => 'ID' ), array( 'link' => array( 'source' => 'catalog', 'to' => 'TID' ) ) ),
			$src( 'extra', array( 'sku' => 'sku' ) ),
			$src( 'map', array( 'sku' => 'pid' ), array( 'link' => array( 'source' => 'catalog', 'to' => 'PID' ) ) ),
			$src( 'pics', array( 'sku' => 'rid' ), array( 'link' => array( 'source' => 'map', 'to' => 'rid' ) ) ),
		),
	);
	Profiles::save( $data );
	$check( 'dohvat pet izvora', 'ok/ok/ok/ok/ok', $fetch() );
	$check( 'opis: povezani izvor prvi (1), prazan tekst → katalog (2), prazni oba → zamjena s obradom (3), nijedan (4)', "'CNET 1'/'Opis 2'/'K: Kratki 3'/-", implode( '/', array_map( static fn( $i ) => $f( $k( $i ), 'description' ), range( 1, 4 ) ) ) );
	$check( 'težina: nula je valjana (1), prazno → drugi izvor s decimalnim zarezom (2), neispravno → drugi izvor (3)', '0/2.5/3', implode( '/', array_map( static fn( $i ) => $f( $k( $i ), 'weight' ), range( 1, 3 ) ) ) );
	$check( 'galerija: prvi neprazan skup (1 iz kataloga, 2 iz drugog izvora, 3 nijedan)', '1-g.jpg/2-x.jpg/-', implode( '/', array_map( static fn( $i ) => $f( $k( $i ), 'gallery' ), range( 1, 3 ) ) ) );
	$check( 'slika: katalog (1), bez nje → dvije razine veze uz pravila: najveća slika, ne PDF (2)', '1-img.jpg/2-big.jpg', $f( $k( 1 ), 'image' ) . '/' . $f( $k( 2 ), 'image' ) );
	$check( 'kandidati su u retku, a ne u hashu sadržaja', 'da', $yn( isset( $row( $k( 1 ) )['description~0'] ) && Staging::hashes( $row( $k( 1 ) ) ) === Staging::hashes( array_filter( $row( $k( 1 ) ), static fn( $kk ) => ! str_contains( $kk, '~' ), ARRAY_FILTER_USE_KEY ) ) ) );

	$down['text'] = true;
	$serve['catalog'] = str_replace( 'Opis 1', 'Opis 1 novi', $serve['catalog'] );
	$st = $fetch();
	unset( $down['text'] );
	$check( 'opisi ne rade: djelomičan ciklus, proizvod 1 zadržava posljednji valjani tekst (8.8.2)', "error/'CNET 1'", ( str_contains( $st, 'failed' ) ? 'error' : $st ) . '/' . $f( $k( 1 ), 'description' ) );

	$serve['text'] = $tsv( array( array( 'ID', 'Text' ), array( 'T1', '' ), array( 'T2', '' ) ) );
	$fetch();
	$check( 'tekst nestao: proizvod 1 prelazi na sljedeću vrijednost (katalog)', "'Opis 1 novi'", $f( $k( 1 ), 'description' ) );
	$serve['catalog'] = str_replace( array( 'Opis 2', 'Kratki 2' ), array( '', '' ), $serve['catalog'] );
	$fetch();
	$check( 'nijedna valjana vrijednost: proizvod 2 zadržava staru (prazno ne briše)', "'Opis 2'", $f( $k( 2 ), 'description' ) );

	echo "== 3b. Promjena lanca: lokalna obrada bez mreže\n";
	$recent_db = static fn() => wp_json_encode( array_intersect_key( (array) maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_recent'" ) ), array_flip( $keys( $sup ) ) ) );
	$plan      = static fn() => wp_json_encode( array( array_map( static fn( $kk ) => array_intersect_key( Scheduler::state( $sup )[ $kk ], array_flip( array( 'fetched', 'planned', 'last' ) ) ), Scheduler::KINDS ), array_map( static fn( $kk ) => Scheduler::pending( $sup, $kk ), Scheduler::KINDS ), Profiles::state( $sup )['sources']['catalog']['fetched'] ?? 0 ) );
	$applied   = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = 'applied'", $sup ) );
	$was       = array( $recent_db(), $plan(), array_sum( $calls ), $applied() );
	$changed   = $data;
	// Short before Opis: the catalog's own key last.
	$changed['sources'][0]['fields']['description'] = array( 'path' => 'Short', 'prefer' => array( array( 'source' => 'text', 'path' => 'Text' ) ), 'fallback' => array( array( 'path' => 'Opis' ) ) );
	Profiles::save( $changed );
	$stale = Fetcher::stale( Profiles::get( $sup ) );
	Cycle::refresh( $sup );
	$queued = as_has_scheduled_action( Scheduler::LOCAL, array( $sup ), Scheduler::GROUP );
	as_unschedule_all_actions( Scheduler::LOCAL, array( $sup ), Scheduler::GROUP );
	Cycle::local( $sup );
	$check( 'zastario samo katalog (opisi daju isti kandidat description~0) i zadatak lokalne obrade', 'catalog/da', implode( ',', $stale ) . '/' . $yn( $queued ) );
	$check( 'novi redoslijed: proizvod 1 sada kratki opis (bez obrade), 3 kratki opis', "'Kratki 1'/'Kratki 3'", $f( $k( 1 ), 'description' ) . '/' . $f( $k( 3 ), 'description' ) );
	$check( 'bez poziva dobavljaču, bez primjene na proizvode; cbc_recent, vrijeme dohvata i raspored isti', '0/0/da/da', ( array_sum( $calls ) - $was[2] ) . '/' . ( $applied() - $was[3] ) . '/' . $yn( $recent_db() === $was[0] ) . '/' . $yn( $plan() === $was[1] ) );

	echo "== 4. Field_Map: lanac u modalu\n";
	$by    = array_column( Profiles::all()[ $sup ]['sources'], null, 'id' );
	$found = array(
		'catalog' => array_map( static fn( $p ) => array( 'path' => $p, 'examples' => array() ), array( 'sku', 'name', 'cost', 'qty', 'TID', 'Opis', 'Short', 'W', 'G', 'Img', 'PID' ) ),
		'text'    => array( array( 'path' => 'ID', 'examples' => array() ), array( 'path' => 'Text', 'examples' => array() ) ),
		'extra'   => array( array( 'path' => 'sku', 'examples' => array() ), array( 'path' => 'Mass', 'examples' => array() ), array( 'path' => 'Pics', 'examples' => array() ) ),
	);
	$view  = Field_Map::view( $by['catalog'], array( 'fields' => $found['catalog'] ), true );
	$short = current( array_filter( $view['keys'], static fn( $r ) => 'Short' === $r['label'] ) );
	$check( 'redak ključa Short: lanac tekst → ovaj ključ → Opis', 'text:Text|self|catalog:Opis', implode( '|', array_map( static fn( $c ) => empty( $c['self'] ) ? $c['source'] . ':' . $c['path'] : 'self', (array) ( $short['chain'] ?? array() ) ) ) );
	$weight = current( array_filter( $view['keys'], static fn( $r ) => 'W' === $r['label'] ) );
	$check( 'kandidat u modalu nosi vlastitu obradu (decimalni zarez) i pravila', 'comma/{}', ( ( (array) ( $weight['chain'][1]['value'] ?? array() ) )['decimal'] ?? '-' ) . '/' . wp_json_encode( $weight['chain'][1]['records'] ?? null ) );

	$post = static function ( array $chain ) use ( $view ): array {
		$keys = array();
		foreach ( $view['keys'] as $i => $r ) {
			if ( '' !== $r['as'] ) {
				$keys[ $i ] = array( 'key' => $r['label'], 'as' => $r['as'] ) + ( 'Short' === $r['label'] ? array( 'chain' => $chain ) : array() );
			}
		}
		return array( 'catalog' => array( 'keys' => $keys ), 'text' => array( 'join' => 0 ), 'extra' => array( 'join' => 0 ) );
	};
	$sources = array( $by['catalog'], $by['text'], $by['extra'] );
	$saved   = Field_Map::apply( $sources, $found, $post( array( array( 'self' => true ), array( 'source' => 'extra', 'path' => 'Mass' ), array( 'source' => 'text', 'path' => 'Text' ) ) ) );
	$desc    = $saved[0]['fields']['description'];
	$check( 'spremanje: bez prefer, fallback Mass pa Text', 'Short/-/extra:Mass,text:Text', $desc['path'] . '/' . ( isset( $desc['prefer'] ) ? 'prefer' : '-' ) . '/' . implode( ',', array_map( static fn( $c ) => $c['source'] . ':' . $c['path'], $desc['fallback'] ) ) );
	// Its own settings from the dialog (the candidate's gear), as the browser sends them (JSON), and back.
	$last  = array( 'select' => array( 'mode' => 'last' ), 'sort' => array( array( 'key' => 'Text', 'type' => 'text', 'dir' => 'asc' ) ) );
	$sent  = json_decode( (string) wp_json_encode( array( array( 'source' => 'text', 'path' => 'Text', 'value' => array( 'before' => 'CNET: ', 'replace' => array( array( '&nbsp;', ' ' ) ) ), 'records' => $last ), array( 'self' => true ) ) ), true );
	$saved = Field_Map::apply( $sources, $found, $post( $sent ) );
	$cand  = $saved[0]['fields']['description']['prefer'][0] ?? array();
	$check( 'postavke zamjenskog ključa spremljene u kandidatu (obrada i pravila)', 'text:Text/CNET: /{"&nbsp;":" "}/last', ( $cand['source'] ?? '-' ) . ':' . ( $cand['path'] ?? '-' ) . '/' . ( $cand['before'] ?? '-' ) . '/' . wp_json_encode( $cand['replace'] ?? null ) . '/' . ( $cand['records']['select']['mode'] ?? '-' ) );
	$again = current( array_filter( Field_Map::view( $saved[0], array( 'fields' => $found['catalog'] ), true )['keys'], static fn( $r ) => 'Short' === $r['label'] ) );
	$back  = json_decode( (string) wp_json_encode( $again['chain'] ), true );
	$check( 'ponovno otvaranje: modal pokazuje iste postavke kandidata', 'CNET: /&nbsp;/last', ( $back[0]['value']['before'] ?? '-' ) . '/' . ( $back[0]['value']['replace'][0][0] ?? '-' ) . '/' . ( $back[0]['records']['select']['mode'] ?? '-' ) );
	$saved2 = Field_Map::apply( $sources, $found, $post( $back ) );
	$check( 'spremanje bez izmjena: isti JSON (bez gubitka i dupliciranja)', 'da', $yn( wp_json_encode( $saved2[0]['fields']['description'] ) === wp_json_encode( $saved[0]['fields']['description'] ) ) );
	$check( 'neispravna pravila kandidata se odbijaju (ključ koji izvor nema)', 'da', $has( $throws( static fn() => Field_Map::apply( $sources, $found, $post( array( array( 'source' => 'text', 'path' => 'Text', 'value' => array(), 'records' => array( 'sort' => array( array( 'key' => 'Nema', 'type' => 'text', 'dir' => 'asc' ) ) ) ), array( 'self' => true ) ) ) ) ), 'Pravila obrade' ) );
	$saved = Field_Map::apply( $sources, $found, $post( array( array( 'self' => true ) ) ) );
	$check( 'lanac uklonjen: obično mapiranje', '"Short"', wp_json_encode( $saved[0]['fields']['description'] ) );
	$check( 'ključ koji izvor nema se odbija', 'da', $has( $throws( static fn() => Field_Map::apply( $sources, $found, $post( array( array( 'self' => true ), array( 'source' => 'extra', 'path' => 'Nema' ) ) ) ) ), 'odaberi ključ analiziranog izvora' ) );
	$park                                 = $sources;
	$park[0]['fields']['description']     = array( 'path' => 'Short', 'prefer' => array( array( 'source' => 'skriven', 'path' => 'Text' ) ) );
	$saved                                = Field_Map::apply( $park, $found, $post( array( array( 'source' => 'skriven', 'path' => 'Text' ), array( 'self' => true ) ) ) );
	$check( 'kandidat izvora isključene cjeline (nije analiziran) ostaje kako je spremljen', 'skriven:Text', ( $saved[0]['fields']['description']['prefer'][0]['source'] ?? '-' ) . ':' . ( $saved[0]['fields']['description']['prefer'][0]['path'] ?? '-' ) );

	echo "== 4b. Pregled lanca iz lokalne kopije (isti Normalizer i pravila kao uvoz)\n";
	$tmp = "{$work}/k885-preview.xml";
	file_put_contents( $tmp, '<?xml version="1.0"?><items><item><code>A</code><opis></opis><kratki> Kratki A </kratki><slika>https://cdn.example.com/a.jpg</slika></item><item><code>A</code><slika>https://cdn.example.com/b.jpg</slika></item></items>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$draft = array(
		'profile' => array( 'id' => 'test-k885-p', 'name' => 'T', 'sources' => array( array( 'id' => 'main', 'role' => 'catalog', 'transport' => 'http', 'url' => 'https://example.com/f.xml', 'format' => 'xml', 'record' => '/items/item', 'fields' => array( 'sku' => 'code' ) ) ) ),
		'values'  => array(),
		'probe'   => array( 'status' => 'done', 'example' => array( 'pool' => array( array( 'sku' => 'A', 'main' => array(), 'found' => array() ) ) ), 'sources' => array( 'main' => array( 'format' => 'xml', 'record' => '/items/item', 'fields' => array_map( static fn( $p ) => array( 'path' => $p ), array( 'code', 'opis', 'kratki', 'slika' ) ) ) ) ),
		'files'   => array( 'main' => $tmp ),
	);
	$cp  = ConnectByCode\Admin\Probe::chain_preview(
		$draft,
		$draft['profile']['sources'],
		'description',
		array(
			array( 'source' => 'main', 'path' => 'opis', 'records' => array(), 'value' => array() ),
			array( 'source' => 'main', 'path' => 'kratki', 'records' => array(), 'value' => array( 'before' => 'K:' ) ),
		)
	);
	$check( 'opis prazan, zamjena s vlastitom obradom pobjeđuje', '1/-|K:Kratki A', $cp['won'] . '/' . implode( '|', array_map( static fn( $i ) => implode( ',', $i['values'] ) ?: '-', $cp['items'] ) ) );
	$cp  = ConnectByCode\Admin\Probe::chain_preview( $draft, $draft['profile']['sources'], 'description', array( array( 'source' => 'main', 'path' => 'opis', 'records' => array(), 'value' => array() ) ) );
	$check( 'nijedna valjana: bez pobjednika', 'null', wp_json_encode( $cp['won'] ) );
	$cp  = ConnectByCode\Admin\Probe::chain_preview( $draft, $draft['profile']['sources'], 'image', array( array( 'source' => 'main', 'path' => 'slika', 'records' => ConnectByCode\Import\Record_Rules::check( array( 'select' => array( 'mode' => 'last' ), 'sort' => array( array( 'key' => 'slika', 'type' => 'text' ) ) ) ), 'value' => array() ) ) );
	$check( 'kandidat s pravilima obrade zapisa (posljednji po tekstu)', '0/b.jpg', $cp['won'] . '/' . implode( ',', array_map( 'basename', $cp['items'][0]['values'] ) ) );
	$cp  = ConnectByCode\Admin\Probe::chain_preview( $draft, $draft['profile']['sources'], 'image', array( array( 'source' => 'main', 'path' => 'opis', 'records' => array(), 'value' => array() ), array( 'source' => 'main', 'path' => 'slika', 'records' => ConnectByCode\Import\Record_Rules::check( array( 'select' => array( 'mode' => 'first' ), 'sort' => array( array( 'key' => 'slika', 'type' => 'text', 'dir' => 'desc' ) ) ) ), 'value' => array( 'replace' => array( array( 'cdn.example.com', 'img.example.com' ) ) ) ) ) );
	$check( 'pregled: zamjenski kandidat s vlastitom obradom i pravilima (zamjena teksta, posljednji po tekstu)', '1/https://img.example.com/b.jpg', $cp['won'] . '/' . implode( ',', $cp['items'][1]['values'] ) );

	echo "== 5. Predlošci: novi profili i kopije uzoraka\n";
	$tpl    = static fn( string $id ) => json_decode( (string) file_get_contents( CBC_PATH . "profiles/{$id}.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$values = array(
		'catalog_url' => "https://{$host}/catalog",
		'price_url'   => "https://{$host}/prices",
		'cert'        => 'test-k885.p12',
		'cert_pin'    => '',
		'sftp_user'   => 'test',
		'sftp_pass'   => 'test',
	);
	$make = static function ( string $id, array $on = array() ) use ( $tpl, $values ): Profile {
		$data       = Profile::settle( $tpl( $id ), $on );
		$data['id'] = "test-k885-{$id}";

		return Profiles::save( $data, $values );
	};
	$read = static function ( Profile $p, string $sid, string $file, int $limit = 0 ) use ( $work ): array {
		$source = $p->source_by_id( $sid );
		$norm   = new Normalizer( $source, $p );
		$out    = array();
		foreach ( Readers::make( $source['format'] )->records( "{$work}/{$file}", $source ) as $node ) {
			$r = $norm->normalize( $node );
			if ( null !== $r ) {
				$out[ $r['sku'] ] = Staging::fallback( $r );
			}
			if ( $limit && count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	};

	// The dialog's chain (chain_of()) sent back as the browser does (with_chain()): the template's own JSON.
	$chain_of   = new \ReflectionMethod( Field_Map::class, 'chain_of' );
	$with_chain = new \ReflectionMethod( Field_Map::class, 'with_chain' );
	$chain_of->setAccessible( true );
	$with_chain->setAccessible( true );
	$canon = static function ( $v ) use ( &$canon ) {
		if ( ! is_array( $v ) ) {
			return $v;
		}
		$v = array_map( $canon, $v );
		if ( ! array_is_list( $v ) ) {
			ksort( $v );
		}
		return $v;
	};
	$same = array();
	$diff = array();
	foreach ( array( 'asbis', 'microline', 'msan', 'also' ) as $id ) {
		$all   = Profile::settle( $tpl( $id ), array( 'extra' => true ) )['sources'];
		$by    = array_column( $all, null, 'id' );
		$bases = array_map( static fn( $s ) => (string) ( $s['url_base'] ?? '' ), $by );
		$found = array();
		foreach ( $all as $s ) {
			foreach ( $s['fields'] as $spec ) {
				foreach ( array_merge( (array) ( $spec['prefer'] ?? array() ), (array) ( $spec['fallback'] ?? array() ) ) as $c ) {
					// Its key and the keys its rules name: what the analysis of its source lists.
					$r = (array) ( $c['records'] ?? array() );
					foreach ( array_merge( array( $c['path'] ), array_column( (array) ( $r['filter']['when'] ?? array() ), 'key' ), (array) ( $r['group']['keys'] ?? array() ), array_column( (array) ( $r['sort'] ?? array() ), 'key' ), array_column( (array) ( $r['sort'] ?? array() ), 'by' ) ) as $path ) {
						$found[ $c['source'] ?? $s['id'] ][] = array( 'path' => $path, 'examples' => array() );
					}
				}
			}
		}
		foreach ( $all as $s ) {
			foreach ( $s['fields'] as $target => $spec ) {
				if ( ! is_array( $spec ) || ! array_intersect_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) ) {
					continue;
				}
				$sent  = json_decode( (string) wp_json_encode( $chain_of->invoke( null, $target, $spec, $s['id'], $bases ) ), true );
				$built = $with_chain->invoke( null, $target, array_diff_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ), $sent, $by, $found, $s['id'], $s['id'] );
				$ok    = wp_json_encode( $canon( $built ) ) === wp_json_encode( $canon( $spec ) );
				${ $ok ? 'same' : 'diff' }[] = "{$id}.{$target}";
			}
		}
	}
	$check( 'sučelje = JSON: lanac svakog polja predložaka iz modala gradi isti JSON (s obradom i pravilima kandidata)', '7/-', count( $same ) . '/' . ( implode( ',', $diff ) ?: '-' ) );

	$mic  = $make( 'microline' );
	$cat  = $read( $mic, 'catalog', 'microline-catalog.xml' );
	$one  = $cat['acr-dq.brdex.008'] ?? array();
	$check( 'MICROLINE: težina i dimenzije iz ključa jedinice (kg, cm; decimalni zarez)', '9.1/62/19/43', ( $one['weight'] ?? '-' ) . '/' . ( $one['length'] ?? '-' ) . '/' . ( $one['width'] ?? '-' ) . '/' . ( $one['height'] ?? '-' ) );
	$low  = array_filter( $cat, static fn( $r ) => '' === ( $r['image~0'] ?? '' ) && '' !== (string) ( $r['image'] ?? '' ) );
	$check( 'MICROLINE: slika visoke rezolucije uz osnovnu adresu feeda; bez nje mala (308 proizvoda)', 'http://www.microline.hr/UploadedFilesmicpg/Images/C24A-GRPL_600.png/308', ( $one['image'] ?? '-' ) . '/' . count( $low ) );
	$check( 'MICROLINE: naziv iz kataloga, zamjena iz cjenika pripremljena', 'name~0/name~1', implode( '/', array_keys( array_intersect_key( Profile::own( $mic->source_by_id( 'catalog' ) ) + Profile::own( $mic->source_by_id( 'prices' ) ), array( 'name~0' => 1, 'name~1' => 1 ) ) ) ) );

	$asb = $make( 'asbis' );
	$check( 'ASBIS: naziv i brend s zamjenom iz cjenika (DESCRIPTION, VENDOR_NAME)', 'DESCRIPTION/VENDOR_NAME', ( Profile::own( $asb->source_by_id( 'prices' ) )['name~1']['path'] ?? '-' ) . '/' . ( Profile::own( $asb->source_by_id( 'prices' ) )['brand~1']['path'] ?? '-' ) );
	$ac = $read( $asb, 'catalog', 'asbis-itemList.xml', 200 );
	$ap = $read( $asb, 'prices', 'asbis-PriceAvail.xml', 200 );
	$check( 'ASBIS: katalog i cjenik čitaju se s lancima (naziv i brend kataloga)', 'da/da', $yn( count( array_filter( $ac, static fn( $r ) => '' !== (string) ( $r['name'] ?? '' ) && '' !== (string) ( $r['brand'] ?? '' ) ) ) === count( $ac ) ) . '/' . $yn( count( array_filter( $ap, static fn( $r ) => '' !== (string) ( $r['name~1'] ?? '' ) ) ) > 0 ) );

	$msn = $make( 'msan' );
	$mc  = $read( $msn, 'catalog', 'msan-products.xml' );
	$check( 'MSAN: opis iz MarketingDescription, prazan → TechnicalDescription', 'Marketinški opis 1./Tehnički opis 3.', ( $mc['TST-0001']['description'] ?? '-' ) . '/' . ( $mc['TST-0003']['description'] ?? '-' ) );
	$check( 'MSAN: zaliha samo status bez pravila (razine nepotvrđene), certifikat i PIN zajednički', '0/{cert}/{cert}', count( (array) ( $msn->source_by_id( 'prices' )['fields']['stock']['rules'] ?? array( 1 ) ) ) . '/' . $msn->source_by_id( 'catalog' )['cert']['file'] . '/' . $msn->source_by_id( 'prices' )['cert']['file'] );

	$also = $make( 'also' );
	$check( 'ALSO bez dodatnih podataka: jedan izvor, opis i slika iz kataloga (kandidati isključene cjeline preskočeni)', 'catalog/Opis/image', implode( ',', array_column( $also->sources, 'id' ) ) . '/' . ( Profile::own( $also->sources[0] )['description']['path'] ?? '-' ) . '/' . ( Profile::own( $also->sources[0] )['image']['path'] ?? '-' ) );
	$al = $read( $also, 'catalog', 'also-catalog.xml' );
	$check( 'ALSO katalog sam: opis i slika upisani', 'da', $yn( count( array_filter( $al, static fn( $r ) => '' !== (string) ( $r['description'] ?? '' ) ) ) === count( $al ) ) );
	$check( 'ALSO: Raspoloživo → na zalihi, Na upit → nema na zalihi (konzervativno zadano, korisnik mijenja)', 'Raspoloživo:instock,Na upit:outofstock', implode( ',', array_map( static fn( $r ) => $r['value'] . ':' . $r['status'], (array) $also->sources[0]['fields']['stock']['rules'] ) ) );
	Profiles::delete( 'test-k885-also' );
	$on   = $make( 'also', array( 'extra' => true ) );
	$own  = array_map( static fn( $s ) => implode( ',', array_keys( array_filter( Profile::own( $s ), static fn( $kk ) => str_contains( $kk, '~' ), ARRAY_FILTER_USE_KEY ) ) ), array_column( $on->sources, null, 'id' ) );
	$check( 'ALSO s dodatnim podacima: opis CNET Text pa katalog, slika katalog pa CNET Resource (pravila: slike, najveća)', 'description~1,image~0|description~0|image~1|first', $own['catalog'] . '|' . $own['cnet_text'] . '|' . $own['cnet_resource'] . '|' . ( Profile::own( $on->source_by_id( 'cnet_resource' ) )['image~1']['records']['select']['mode'] ?? '-' ) );
	$check( 'ALSO s dodatnim podacima: galerija, stabla i SCI kao u predlošku', 'URI/CategoryIDN/{sci}', ( $on->source_by_id( 'cnet_resource' )['fields']['gallery']['path'] ?? '-' ) . '/' . ( $on->source_by_id( 'apoc_hr' )['tree']['id'] ?? '-' ) . '/' . ( $on->source_by_id( 'cnet_product' )['replace']['DatasheetUrl']['<SCI>'] ?? '-' ) );

	// An older profile (from before 8.8.5: plain catalog mapping) turns the group on later.
	$old                                         = $tpl( 'also' );
	$old['id']                                   = 'test-k885-old';
	$old['sources'][0]['fields']['description']  = 'Opis';
	$old['sources'][0]['fields']['image']        = 'Kartica';
	$old['sources'][0]['fields']['stock']['rules'] = array();
	$old['sources']                              = array( $old['sources'][0] );
	$old['vars']                                 = array_intersect_key( $old['vars'], array( 'catalog_url' => 1 ) );
	unset( $old['groups'] );
	Profiles::save( $old, $values );
	$data = Connection::switch( 'also', Profiles::all()['test-k885-old'], array( 'extra' => true ) );
	$data = Connection::switch( 'also', $data, array( 'extra' => true ) );
	$cf   = $data['sources'][0]['fields'];
	$check( 'starija verzija, naknadno uključeno (dvaput): opis dobiva lanac, slika koju je korisnik promijenio ostaje, izvori bez duplikata', 'cnet_text:Text/"Kartica"/6', ( $cf['description']['prefer'][0]['source'] ?? '-' ) . ':' . ( $cf['description']['prefer'][0]['path'] ?? '-' ) . '/' . wp_json_encode( $cf['image'] ) . '/' . count( array_merge( $data['sources'], (array) ( $data['groups']['extra']['sources'] ?? array() ) ) ) );
	$check( 'spremljeni stariji profil se ne mijenja sam (samo na radnju korisnika)', '"Opis"', wp_json_encode( Profiles::all()['test-k885-old']['sources'][0]['fields']['description'] ) );
	if ( '' !== $also_dir ) {
		echo "== 6. ALSO: kopije stvarnih CNET i APOC datoteka (lažirani HTTP, bez mreže, bez uvoza)\n";
		$dir   = "{$work}/also";
		$files = array( 'cnet_product' => 'cnet-product-en.txt.zip', 'cnet_text' => 'cnet-text-en.txt.zip', 'cnet_resource' => 'cnet-resource-en.txt.zip', 'apoc_en' => 'apoc-en.txt', 'apoc_hr' => 'apoc-hr.txt' );
		if ( count( array_filter( $files, static fn( $f ) => is_readable( "{$dir}/{$f}" ) ) ) < count( $files ) ) {
			$check( 'kopije stvarnih ALSO datoteka', count( $files ), count( array_filter( $files, static fn( $f ) => is_readable( "{$dir}/{$f}" ) ) ) );
		} else {
			// Expectations straight from the copies (not through the plugin).
			$rows = static function ( string $zip, string $entry, callable $each ) use ( $dir ): void {
				$za = new \ZipArchive();
				$za->open( "{$dir}/{$zip}" );
				$za->extractTo( "{$dir}/x", array( $entry ) );
				$za->close();
				$h    = fopen( "{$dir}/x/{$entry}", 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$head = fgetcsv( $h, 0, "\t", '"', '' );
				while ( false !== ( $line = fgetcsv( $h, 0, "\t", '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
					if ( count( $line ) === count( $head ) ) {
						$each( array_combine( $head, $line ) );
					}
				}
				fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_delete_file( "{$dir}/x/{$entry}" );
			};
			$text_of = array();
			$rows( 'cnet-product-en.txt.zip', 'cnet-product-en.txt', static function ( $r ) use ( &$text_of ) {
				if ( count( $text_of ) < 300 ) {
					$text_of[ $r['ProductID'] ] = $r['MarketingTextID'];
				}
			} );
			$want  = array_flip( array_filter( $text_of ) );
			$texts = array();
			$rows( 'cnet-text-en.txt.zip', 'cnet-text-en.txt', static function ( $r ) use ( &$texts, $want ) {
				if ( isset( $want[ $r['ID'] ] ) ) {
					$texts[ $r['ID'] ] = $r['Text'];
				}
			} );
			$best = array();
			$rows( 'cnet-resource-en.txt.zip', 'cnet-resource-en.txt', static function ( $r ) use ( &$best, $text_of ) {
				if ( isset( $text_of[ $r['ProductID'] ] ) && str_starts_with( $r['MimeType'], 'image/' ) && is_numeric( $r['Width'] ) && is_numeric( $r['Height'] ) ) {
					$size = (float) $r['Width'] * (float) $r['Height'];
					$was  = $best[ $r['ProductID'] ] ?? array( -1, array() );
					$best[ $r['ProductID'] ] = $size > $was[0] ? array( $size, array( $r['URI'] => 1 ) ) : ( $size === $was[0] ? array( $size, $was[1] + array( $r['URI'] => 1 ) ) : $was );
				}
			} );

			// The catalog: the real products' codes; every second one without its own photo, status in turn.
			$xml = '<?xml version="1.0" encoding="utf-8"?><RecroKatalog>';
			$i   = 0;
			foreach ( array_keys( $text_of ) as $code ) {
				$xml .= '<viewCustomerDiscount><BrojArtikla>' . esc_html( (string) $code ) . '</BrojArtikla><Naziv>Artikl ' . $i . '</Naziv><Opis>Opis kataloga ' . $i . '</Opis><Proizvodjac>Test</Proizvodjac><WEB_NadGrupa>T</WEB_NadGrupa><WEB_Grupa>G</WEB_Grupa><WEB_Podgrupa>P</WEB_Podgrupa><NetoPrice>10.00</NetoPrice><Status>' . ( $i % 3 ? 'Raspoloživo' : 'Na upit' ) . '</Status><image>' . ( $i % 2 ? "https://cdn.example.com/also/{$i}.jpg" : '' ) . '</image></viewCustomerDiscount>';
				++$i;
			}
			// Addresses of their own (another source's retained copy of the same address is shared).
			$serve['r6-catalog'] = $xml . '</RecroKatalog>';
			foreach ( $files as $sid => $file ) {
				$serve[ "r6-{$sid}" ] = (string) file_get_contents( "{$dir}/{$file}" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
			$real_run = static function ( string $id, bool $extra ) use ( $tpl, $values, $host, $wpdb, $feed ): array {
				$data       = Profile::settle( $tpl( 'also' ), array( 'extra' => $extra ) );
				$data['id'] = $id;
				foreach ( $data['sources'] as &$s ) {
					$s = array_merge( array_diff_key( $s, array( 'auth' => 1 ) ), array( 'transport' => 'http', 'url' => "https://{$host}/r6-{$s['id']}", 'min_interval' => 0 ) );
				}
				unset( $s );
				Profiles::save( $data, $values );
				$res = ( new Fetcher() )->run( Profiles::get( $id ) );
				Resolver::run( Profiles::get( $id ) );
				$out = array();
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT sku, data FROM {$feed} WHERE supplier = %s", $id ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$out[ $r['sku'] ] = json_decode( $r['data'], true );
				}
				return array( implode( '/', array_column( $res, 'status' ) ), $out );
			};
			[ $st, $on ] = $real_run( 'test-k885-real', true );
			$codes       = array_keys( $text_of );
			$with_text   = array_filter( $codes, static fn( $c ) => '' !== trim( (string) ( $texts[ $text_of[ $c ] ] ?? '' ) ) );
			$text_ok     = count( array_filter( $codes, static fn( $c ) => ( $on[ $c ]['description'] ?? null ) === ( in_array( $c, $with_text, true ) ? trim( $texts[ $text_of[ $c ] ] ) : 'Opis kataloga ' . array_search( $c, $codes, true ) ) ) );
			$check( 'uključeno: svih 6 izvora dohvaćeno iz kopija', 'ok/ok/ok/ok/ok/ok', $st );
			$check( 'uključeno: opis CNET Text gdje postoji (' . count( $with_text ) . '), inače opis kataloga', count( $codes ), $text_ok );
			$own_img  = array_filter( $codes, static fn( $c ) => array_search( $c, $codes, true ) % 2 );
			$no_img   = array_diff( $codes, $own_img );
			$sure     = array_filter( $no_img, static fn( $c ) => 1 === count( $best[ $c ][1] ?? array() ) );
			$img_ok   = count( array_filter( $own_img, static fn( $c ) => ( $on[ $c ]['image'] ?? '' ) === 'https://cdn.example.com/also/' . array_search( $c, $codes, true ) . '.jpg' ) );
			$cnet_ok  = count( array_filter( $sure, static fn( $c ) => ( $on[ $c ]['image'] ?? '' ) === array_key_first( $best[ $c ][1] ) ) );
			$none_ok  = count( array_filter( array_diff( $no_img, array_filter( $no_img, static fn( $c ) => isset( $best[ $c ] ) ) ), static fn( $c ) => '' === (string) ( $on[ $c ]['image'] ?? '' ) ) );
			$check( 'uključeno: vlastita fotografija kataloga ostaje prva', count( $own_img ), $img_ok );
			$check( 'uključeno: bez fotografije kataloga najveća slika CNET Resource (jednoznačna)', count( $sure ), $cnet_ok );
			$check( 'uključeno: bez fotografije i bez slike u CNET-u nema fotografije', count( array_filter( $no_img, static fn( $c ) => ! isset( $best[ $c ] ) ) ), $none_ok );
			$tied = array_diff( array_filter( $no_img, static fn( $c ) => isset( $best[ $c ] ) ), $sure );
			$check( 'uključeno: više različitih slika iste najveće veličine: jedna od njih (' . count( $tied ) . ' proizvoda)', count( $tied ), count( array_filter( $tied, static fn( $c ) => isset( $best[ $c ][1][ $on[ $c ]['image'] ?? '' ] ) ) ) );
			$check( 'uključeno: galerija CNET Resource upisana', 'da', $yn( count( array_filter( $codes, static fn( $c ) => ! empty( $on[ $c ]['gallery'] ) ) ) > 0 ) );
			$status = array_count_values( array_map( static fn( $c ) => ( $on[ $c ]['in_stock'] ?? null ) ? 'da' : 'ne', $codes ) );
			$check( 'Raspoloživo → na zalihi, Na upit → nema na zalihi', ( count( $codes ) - (int) ceil( count( $codes ) / 3 ) ) . '/' . (int) ceil( count( $codes ) / 3 ), ( $status['da'] ?? 0 ) . '/' . ( $status['ne'] ?? 0 ) );

			[ $st, $off ] = $real_run( 'test-k885-real0', false );
			$check( 'isključeno: samo katalog', 'ok', $st );
			$check( 'isključeno: opis kataloga, vlastita fotografija ili nijedna (CNET se ne koristi)', count( $codes ) . '/' . count( $own_img ) . '/0', count( array_filter( $codes, static fn( $c ) => ( $off[ $c ]['description'] ?? '' ) === 'Opis kataloga ' . array_search( $c, $codes, true ) ) ) . '/' . count( array_filter( $codes, static fn( $c ) => '' !== (string) ( $off[ $c ]['image'] ?? '' ) ) ) . '/' . count( array_filter( $codes, static fn( $c ) => str_contains( (string) ( $off[ $c ]['image'] ?? '' ), '1worldsync' ) ) ) );
		}
	}
} finally {
	$clean();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	echo "      uklonjeno: dobavljači test-k885-*, staging, veze, log, zadaci, lokalne kopije\n";
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_filter( (array) $profiles, static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k885' ), ARRAY_FILTER_USE_KEY ) ) ), md5( serialize( array_filter( (array) get_option( 'cbc_profiles' ), static fn( $kk ) => ! str_starts_with( (string) $kk, 'test-k885' ), ARRAY_FILTER_USE_KEY ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'cbc_recent: zapisi ove provjere vraćeni (' . $recent_end[0] . '), zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k885.php" "$WORK" "$RESET" "$ALSO" 2>&1)"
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
