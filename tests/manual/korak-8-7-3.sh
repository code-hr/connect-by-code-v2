#!/usr/bin/env bash
# Ručna provjera koraka 8.7.3 (konačno pojednostavljenje mapiranja): jednostavna tablica bez naprednih
# postavki i tehničkog teksta, isti mehanizam za predloške i vlastite dobavljače, strogo jedinstvena
# polja jedne vrijednosti kroz cijelog dobavljača (isti ključ smije u više polja), identifikator
# dodatnog izvora (jedan izbornik, nije mapiranje šifre, vodeće nule), MICROLINE iz lokalnih uzoraka
# (naziv iz kataloga, #kit, relativne slike, spajanje) u stagingu, spremanje i ponovno učitavanje,
# nacrti korisnika netaknuti. Pomak do obrasca predloška i klijentski dio provjerava tests/manual/js.sh.
#
# Dobavljači su test-k873-* i čitaju lokalne datoteke prijenosom „file”: nema mreže, nema poziva
# dobavljaču, nema uvoza u trgovinu (samo staging testnih dobavljača). MICROLINE čita
# tests/fixtures/microline-*.xml. Na kraju se dobavljači, staging i log uklanjaju.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-3.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-3.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak873)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k873.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;

global $wpdb;

[ $work, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn( $v ) => $v ? 'da' : 'ne';
$fx = CBC_PATH . 'tests/fixtures/';

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test K873: bez HTTP zahtjeva' ) );

$ours  = static fn() => array_values( array_filter( array_keys( Profiles::all() ), static fn( $id ) => str_starts_with( $id, 'test-k873-' ) ) );
$clean = static function () use ( $wpdb, $ours ): void {
	foreach ( $ours() as $id ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_feed', 'cbc_log', 'cbc_links' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier LIKE 'test-k873-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
};

if ( $ours() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjeni testni dobavljači prethodnog pokretanja\n";
}

foreach ( array( 'microline-catalog.xml', 'microline-price-full.xml' ) as $name ) {
	if ( ! is_file( $fx . $name ) ) {
		echo "FAIL  uzorak {$name} nije u tests/fixtures/\n";
		exit( 1 );
	}
}

// Every wizard draft (the user's too): read only, compared at the end.
$drafts   = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%' ORDER BY option_name", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$was      = $drafts();
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$profiles = md5( implode( '', array_map( 'md5_file', glob( CBC_PATH . 'profiles/*.json' ) ) ) );

$views = static fn( array $sources, array $found = array() ) => array_map( static fn( $s ) => Field_Map::view( $s, array( 'fields' => $found[ $s['id'] ] ?? array() ), $s['id'] === Profile::main( $sources ) ), $sources );
$apply = static function ( array $sources, array $found, array $change = array() ) use ( $views ) {
	try {
		return Field_Map::apply( $sources, $found, json_decode( cbc_test_field_map_post( cbc_test_field_map( Field_Map::html( $views( $sources, $found ) ) ), $change ), true ) );
	} catch ( \InvalidArgumentException $e ) {
		return $e->getMessage();
	}
};
$stock = static fn( array $sources ) => array_map( static fn( $s ) => array_diff_key( $s['fields'], array_flip( array( 'stock', 'in_stock' ) ) ), $sources );
$row   = static fn( string $id, string $sku ) => (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku = %s", $id, $sku ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

try {
	echo "== Jednostavna tablica: napredne postavke zatvorene, bez tehničkog teksta (svi predlošci)\n";
	$choices = Field_Map::choices();
	foreach ( Wizard::templates() as $tid => $tpl ) {
		// As the wizard starts it: optional groups as the template says (Profile::settle()).
		$tpl = Profile::settle( $tpl );
		$v    = $views( $tpl['sources'] );
		$html = Field_Map::html( $v );
		// The rows' menus only (data-fieldmap-as): the modal's menus list source keys and their own choices.
		preg_match_all( '#<select data-fieldmap-as[^>]*>(.*?)</select>#s', $html, $menus );
		preg_match_all( '#<option value="([^"]+)"[^>]*>([^<]*)</option>#', implode( '', $menus[1] ), $m, PREG_SET_ORDER );
		$dirty = array_filter( $m, static fn( $o ) => isset( $choices[ $o[1] ] ) && html_entity_decode( $o[2] ) !== $choices[ $o[1] ]['label'] );
		// Since 8.9.4 sources, links and trees are in Napredne postavke and the gear opens Postavke mapiranja (8.8.3): closed, never open by themselves.
		$extra = array_filter( array( 'data-fieldmap-extra', 'data-fieldmap-opt', 'fieldmap__note', 'prema predlošku', 'Uredi vezu' ), static fn( $s ) => str_contains( $html, $s ) );
		$extra = array_merge( $extra, preg_match( '#<details[^>]*\sopen#', $html ) ? array( 'otvoreno' ) : array() );
		$rules = array_merge( ...array_column( $v, 'rules' ) );
		$check( "{$tid}: napredne postavke zatvorene, bez napomena i „prema predlošku”; nazivi izbora kao u registru; bez sukoba", '-/0/', ( implode( ',', $extra ) ?: '-' ) . '/' . count( $dirty ) . '/' . Field_Map::dupes( $v ) );
		$out = $apply( $tpl['sources'], array() );
		if ( 'msan' === $tid ) {
			$check( 'msan: bez pravila izvan tablice; status 0 i 1–3, spremanje bez izmjena daje isti JSON', '0/isto', count( $rules ) . '/' . ( is_array( $out ) && wp_json_encode( $out ) === wp_json_encode( $tpl['sources'] ) ? 'isto' : ( is_string( $out ) ? $out : 'različito' ) ) );
			continue;
		}
		$check( "{$tid}: bez pravila izvan tablice, spremanje bez izmjena daje isti JSON", '0/isto', count( $rules ) . '/' . ( is_array( $out ) && wp_json_encode( $out ) === wp_json_encode( $tpl['sources'] ) ? 'isto' : 'različito' ) );
	}

	echo "== MICROLINE iz lokalnih uzoraka: mapiranje, identifikator, #kit\n";
	$ml    = Profile::settle( Wizard::templates()['microline'] );
	$files = array( 'catalog' => $fx . 'microline-catalog.xml', 'prices' => $fx . 'microline-price-full.xml' );
	$found = array();
	foreach ( $ml['sources'] as $s ) {
		$found[ $s['id'] ] = ( new Detector() )->detect( $files[ $s['id'] ], $s['format'], $s['record'] )['fields'];
	}
	$v    = $views( $ml['sources'], $found );
	$form = cbc_test_field_map( Field_Map::html( $v ) );
	$as   = static fn( string $id, string $label ) => $form[ $id ]['keys'][ $form[ $id ]['by'][ $label ] ?? -1 ]['as'] ?? '-';
	$check( 'naziv iz kataloga, u cjeniku „Ne uvozi”; bez sukoba i pravila', 'name//0', $as( 'catalog', 'name' ) . '/' . $as( 'prices', 'name' ) . '/' . Field_Map::dupes( $v ) . count( array_merge( ...array_column( $v, 'rules' ) ) ) );
	$check( 'identifikator cjenika: odabran key (iz predloška), nije mapiranje šifre (ključ „Ne uvozi”, bez opcije Šifra)', '@key//ne', ( $v[1]['keys'][ $v[1]['join'] ]['label'] ?? '-' ) . '/' . $as( 'prices', '@key' ) . '/' . $yn( in_array( 'sku', $form['prices']['keys'][0]['options'] ?? array(), true ) ) );
	$out = $apply( $ml['sources'], $found );
	$check( 'spremanje bez izmjena: isti JSON (#kit na identifikatoru, kategorije cjenika uz „Ne uvozi”)', 'isto/' . wp_json_encode( $ml['sources'][1]['fields']['sku'] ) . '/@group,@subType', ( is_array( $out ) && $out === $ml['sources'] ? 'isto' : 'različito' ) . '/' . wp_json_encode( is_array( $out ) ? $out[1]['fields']['sku'] : null ) . '/' . implode( ',', is_array( $out ) ? (array) $out[1]['fields']['category_path'] : array() ) );
	$other = $apply( $ml['sources'], $found, array( 'prices' => array( 'join' => (string) $form['prices']['by']['@tradeMarkKey'] ) ) );
	$check( 'drugi identifikator: samo taj ključ (pravilo #kit pripada ključu key)', '"@tradeMarkKey"', wp_json_encode( is_array( $other ) ? $other[1]['fields']['sku'] : $other ) );

	echo "== Strogo jedinstvena polja kroz dobavljača\n";
	$twice = $apply( $ml['sources'], $found, array( 'prices' => array( 'name' => 'name' ) ) );
	$check( 'naziv i u cjeniku: odbijeno, poruka s izvorom kataloga', 'odbijeno/da', ( is_string( $twice ) ? 'odbijeno' : 'prihvaćeno' ) . '/' . $yn( is_string( $twice ) && str_contains( $twice, Field_Map::view( $ml['sources'][0], array(), true )['label'] ) ) );
	$same = $apply( $ml['sources'], $found, array( 'catalog' => array( 'more' => array( array( 'key' => 'name', 'as' => 'short_description' ) ) ) ) );
	$check( 'isti ključ u dva polja (naziv i kratki opis): prihvaćeno', 'name/name', is_array( $same ) ? ( $same[0]['fields']['name']['path'] ?? $same[0]['fields']['name'] ) . '/' . $same[0]['fields']['short_description'] : $same );
	$single = $apply( $ml['sources'], $found, array( 'catalog' => array( 'gtin' => 'stock' ) ) );
	$check( 'Količina u katalogu i u cjeniku: odbijeno (zaliha je jedno polje)', 'odbijeno', is_string( $single ) ? 'odbijeno' : 'prihvaćeno' );
	$multi = $apply( $ml['sources'], $found, array( 'catalog' => array( 'pictureURL' => 'gallery' ), 'prices' => array( '@itemTypeKey' => 'gallery' ) ) );
	$check( 'Galerija iz dva izvora (popis): prihvaćeno', 'pictureURL/@itemTypeKey', is_array( $multi ) ? ( $multi[0]['fields']['gallery'] ?? '-' ) . '/' . ( $multi[1]['fields']['gallery'] ?? '-' ) : $multi );

	echo "== MICROLINE u stagingu (lokalni uzorci, bez uvoza)\n";
	$id      = 'test-k873-microline';
	$sources = array_map( static fn( $s ) => array_merge( $s, array( 'transport' => 'file', 'url' => '', 'path' => $files[ $s['id'] ], 'min_interval' => 0 ) ), $ml['sources'] );
	Profiles::save( array( 'id' => $id, 'name' => 'CBC test K873 MICROLINE', 'sources' => $sources ) );
	$res = ( new Fetcher() )->run( Profiles::get( $id ), '', true, $files );
	$check( 'oba izvora pročitana', 'ok/ok', implode( '/', array_column( $res, 'status' ) ) );
	$kits  = $wpdb->get_col( $wpdb->prepare( "SELECT sku FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND sku LIKE %s", $id, '%#kit' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'kompleti s #kit (19 u uzorku cjenika): zaseban zapis, ne artikl istog ključa', '19/19', count( $kits ) . '/' . count( array_filter( $kits, static fn( $k ) => isset( $row( $id, $k )['cost'] ) ) ) );
	$both = (string) $wpdb->get_var( $wpdb->prepare( "SELECT sku FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND data LIKE %s AND data LIKE %s AND sku NOT LIKE %s LIMIT 1", $id, '%"name":%', '%"cost":%', '%#kit' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$r    = $row( $id, $both );
	$check( 'spojeni artikl: naziv iz kataloga, nabavna i zaliha iz cjenika, slika s apsolutnom adresom (osnova iz feeda)', 'da/da/da/da', $yn( '' !== (string) ( $r['name'] ?? '' ) ) . '/' . $yn( is_numeric( $r['cost'] ?? null ) ) . '/' . $yn( array_key_exists( 'stock', $r ) ) . '/' . $yn( (bool) preg_match( '#^https?://[^/]+/.+#', (string) ( $r['image'] ?? '' ) ) ) );
	$neg = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_feed WHERE supplier = %s AND data LIKE %s", $id, '%"stock":-%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$check( 'nepoznata količina (-1) se nikad ne upisuje kao količina', 0, $neg );

	echo "== Identifikator s vodećim nulama (sintetički izvori)\n";
	$id = 'test-k873-zero';
	file_put_contents( "{$work}/c.xml", '<r><p><code>00123</code><name>CBC test K873 A</name><qty>4</qty></p><p><code>123</code><name>CBC test K873 B</name><qty>2</qty></p></r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	file_put_contents( "{$work}/p.xml", '<r><s><id>00123</id><vpc>9.5</vpc></s><s><id>123</id><vpc>7</vpc></s></r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$zs    = array(
		array( 'id' => 'feed', 'role' => 'catalog', 'transport' => 'file', 'path' => "{$work}/c.xml", 'format' => 'xml', 'record' => '/r/p', 'fields' => array( 'sku' => 'code', 'name' => 'name', 'stock' => 'qty' ) ),
		array( 'id' => 'cjenik', 'role' => 'price_stock', 'transport' => 'file', 'path' => "{$work}/p.xml", 'format' => 'xml', 'record' => '/r/s', 'fields' => array() ),
	);
	$zf    = array( 'feed' => ( new Detector() )->detect( "{$work}/c.xml", 'xml', '/r/p' )['fields'], 'cjenik' => ( new Detector() )->detect( "{$work}/p.xml", 'xml', '/r/s' )['fields'] );
	$zform = cbc_test_field_map( Field_Map::html( $views( $zs, $zf ) ) );
	$none  = $apply( $zs, $zf, array( 'cjenik' => array( 'vpc' => 'cost' ) ) );
	$check( 'bez identifikatora: spremanje odbijeno s izvorom u poruci', 'da', $yn( is_string( $none ) && str_contains( $none, 'identifikator proizvoda izvora' ) ) );
	$zout = $apply( $zs, $zf, array( 'cjenik' => array( 'vpc' => 'cost', 'join' => (string) $zform['cjenik']['by']['id'] ) ) );
	$check( 'odabran identifikator id: spremljen kao ključ spajanja izvora', '"id"/"vpc"', is_array( $zout ) ? wp_json_encode( $zout[1]['fields']['sku'] ) . '/' . wp_json_encode( $zout[1]['fields']['cost'] ) : $zout );
	Profiles::save( array( 'id' => $id, 'sources' => is_array( $zout ) ? $zout : $zs ) );
	( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => "{$work}/c.xml", 'cjenik' => "{$work}/p.xml" ) );
	$a = $row( $id, '00123' );
	$b = $row( $id, '123' );
	$check( 'vodeće nule ostaju: 00123 i 123 su dva proizvoda, svaki sa svojom cijenom', 'CBC test K873 A/9.5/CBC test K873 B/7', ( $a['name'] ?? '-' ) . '/' . ( $a['cost'] ?? '-' ) . '/' . ( $b['name'] ?? '-' ) . '/' . ( $b['cost'] ?? '-' ) );

	echo "== Spremanje i ponovno učitavanje\n";
	$saved = Profiles::all()['test-k873-zero']['sources'];
	$again = cbc_test_field_map( Field_Map::html( $views( $saved, $zf ) ) );
	$check( 'ponovno učitano: isti izbori i identifikator; spremanje bez izmjena isti JSON', 'cost/id/isto', $again['cjenik']['keys'][ $again['cjenik']['by']['vpc'] ]['as'] . '/' . ( $views( $saved, $zf )[1]['keys'][ $views( $saved, $zf )[1]['join'] ]['label'] ?? '-' ) . '/' . ( $apply( $saved, $zf ) === $saved ? 'isto' : 'različito' ) );
} finally {
	$clean();
	echo "      uklonjeno: dobavljači test-k873-*, njihov staging i log\n";
	$check( 'nacrti čarobnjaka (i korisnikov) nepromijenjeni', $was, $drafts() );
	$check( 'JSON predložaka u profiles/ nepromijenjen', $profiles, md5( implode( '', array_map( 'md5_file', glob( CBC_PATH . 'profiles/*.json' ) ) ) ) );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k873.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
