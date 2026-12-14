#!/usr/bin/env bash
# Ručna provjera koraka 8.7.2 (dorada sučelja wizarda): blok „Pristupni podaci” predloška (kratki nazivi,
# tehnički detalji u pomoći, bez tajni), info oznaka starosti uzorka s dinamičkim vrijednostima,
# ikonske radnje izvora, zaglavlja izvora u mapiranju, identifikator dodatnog izvora (od 8.7.3 jedan
# izbornik; pravilo MICROLINE #kit ostaje u JSON-u), naziv samo iz kataloga, bez naprednih postavki,
# nepromijenjeni JSON nakon spremanja bez izmjena te zamjena izvora kategorija (cjenik → katalog): neispravna se odbija bez
# ikakve promjene nacrta, ispravna čita lokalne uzorke ponovno. Klijentski dio (atomsko „Primijeni”,
# upozorenje, stablo i marže koje ostaju, oznaka „Zauzeto”) provjerava tests/manual/js.sh.
#
# Nacrt čarobnjaka je testni (dobavljač test-k872-microline) i čita kopije lokalnih uzoraka
# tests/fixtures/microline-*.xml prijenosom „file”, bez ograničenja poziva: nema mreže, nema poziva
# dobavljaču, nema uvoza. Na kraju se nacrt i kopije uzoraka brišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-2.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-2.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a.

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

WORK="$(mktemp -d -t cbc-korak872)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k872.php" <<'PHP'
<?php
use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Source_Edit;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Recent;

global $wpdb;

[ $work, $reset ] = $args;

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn    = static fn( $v ) => $v ? 'da' : 'ne';
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
$fx    = CBC_PATH . 'tests/fixtures/';

add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_failed', 'CBC test K872: bez HTTP zahtjeva' ) );

// Drafts of this check: by the supplier id in their profile.
$drafts = static function () use ( $wpdb ): array {
	$out = array();
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_cbc\\_wizard\\_%'" ) as $name ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$token = substr( $name, strlen( '_transient_' . Probe::DRAFT ) );
		$draft = get_transient( Probe::DRAFT . $token );
		if ( is_array( $draft ) && 'test-k872-microline' === ( $draft['profile']['id'] ?? '' ) ) {
			$out[ $token ] = $draft;
		}
	}

	return $out;
};
$clean = static function () use ( $drafts ): int {
	foreach ( $drafts() as $token => $draft ) {
		Probe::forget( $token, $draft );
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		Progress::finish( Probe::progress_key( $token ) );
	}

	return 0;
};

if ( $drafts() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen testni nacrt prethodnog pokretanja\n";
}

foreach ( array( 'microline-catalog.xml', 'microline-price-full.xml' ) as $name ) {
	if ( ! is_file( $fx . $name ) ) {
		echo "FAIL  uzorak {$name} nije u tests/fixtures/\n";
		exit( 1 );
	}
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$recent   = wp_json_encode( get_option( 'cbc_recent' ) );
$secret   = 'K872-TAJNA-' . wp_generate_password( 8, false );
// The template as the wizard starts it: optional groups closed by default (8.9.1) are not part of it.
$template = \ConnectByCode\Profile\Profile::settle( Wizard::templates()['microline'] );
$xpath    = static function ( string $html ): DOMXPath {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
	libxml_clear_errors();

	return new DOMXPath( $doc );
};
$text = static fn( ?DOMNode $n ) => null === $n ? '' : trim( preg_replace( '/\s+/u', ' ', $n->textContent ) );

try {
	echo "== Pristupni podaci predloška (korak Izvor)\n";
	// The template as one not added yet (an id of its own), so its block is drawn.
	$cbc_templates = array( 'test-k872-microline' => $template );
	$cbc_list_url  = '#';
	ob_start();
	include CBC_PATH . 'templates/wizard/step-source.php';
	$xp   = $xpath( (string) ob_get_clean() );
	$box  = $xp->query( '//fieldset[@data-wizard-form="test-k872-microline"]' )->item( 0 );
	$q    = static fn( string $path ) => $box ? $xp->query( $path, $box ) : new ArrayIterator( array() );
	// Since 8.9.3 (rule 2n): the form of the picked template (logo, name, description, fields), the note under every form.
	$check( 'jedan blok: obrazac, naziv dobavljača, opis, polja, sigurnosna napomena', 'da/' . $template['name'] . '/da/2/da', $yn( $box && str_contains( $box->getAttribute( 'class' ), 'wizard__fields' ) ) . '/' . $text( $q( './/*[contains(@class,"wizard__form-head")]//h3' )->item( 0 ) ) . '/' . $yn( '' !== $text( $q( './/*[contains(@class,"wizard__form-head")]//p' )->item( 0 ) ) ) . '/' . $q( './/input[starts-with(@name,"values[")]' )->length . '/' . $yn( $q( './/p[contains(@class,"wizard__note")]' )->length ) );
	$labels = array_map( static fn( $l ) => trim( str_replace( '*', '', $l->textContent ) ), iterator_to_array( $q( './/div[contains(@class,"connect__field")]/label' ) ) );
	$check( 'kratki nazivi polja', 'URL kataloga/URL cijena i zaliha', implode( '/', $labels ) );
	$help = implode( ' ', array_map( static fn( $p ) => $p->textContent, iterator_to_array( $q( './/div[contains(@class,"connect__field")]/p' ) ) ) );
	$check( 'tehnički detalji u pomoći ispod polja (ItemListAndData.ashx, PriceList.ashx, customerKey, password)', 'da', $yn( str_contains( $help, 'ItemListAndData.ashx' ) && str_contains( $help, 'PriceList.ashx' ) && str_contains( $help, 'customerKey' ) && str_contains( $help, 'password' ) ) );
	$check( 'polja su tajna (password), bez vrijednosti', 'password,password/0', implode( ',', array_map( static fn( $i ) => $i->getAttribute( 'type' ), iterator_to_array( $q( './/input[starts-with(@name,"values[")]' ) ) ) ) . '/' . $q( './/input[starts-with(@name,"values[")][@value!=""]' )->length );
	$check( 'sigurnosna napomena i uz obrazac vlastitog dobavljača', 1, $xp->query( '//fieldset[@data-wizard-form="custom"]//p[contains(@class,"wizard__note")]' )->length );
	$long = array();
	foreach ( Wizard::templates() as $id => $tpl ) {
		foreach ( (array) ( $tpl['vars'] ?? array() ) as $var => $def ) {
			if ( preg_match( '/customerKey|USERNAME|PASSWORD|j_u|j_p|_auth|\.ashx|\.xml/', (string) ( $def['label'] ?? '' ) ) ) {
				$long[] = "{$id}.{$var}";
			}
		}
	}
	$check( 'svi predlošci: tehnički detalji nisu u nazivu polja', '', implode( ',', $long ) );

	echo "== Nacrt MICROLINE s lokalnim uzorcima (bez mreže i ograničenja poziva)\n";
	wp_set_current_user( $admin );
	$data              = $template;
	$data['id']        = 'test-k872-microline';
	$data['name']      = 'CBC test K872 MICROLINE';
	$files             = array();
	foreach ( $data['sources'] as &$source ) {
		$files[ $source['id'] ] = "{$work}/" . $source['id'] . '.xml';
		copy( $fx . ( 'catalog' === $source['id'] ? 'microline-catalog.xml' : 'microline-price-full.xml' ), $files[ $source['id'] ] );
		$source = array_merge( $source, array( 'transport' => 'file', 'path' => $files[ $source['id'] ], 'min_interval' => 0 ) );
	}
	unset( $source );
	$token = Probe::start( $data, array( 'catalog_url' => "https://example.invalid/ItemListAndData.ashx?customerKey={$secret}&password={$secret}", 'price_url' => "https://example.invalid/PriceList.ashx?customerKey={$secret}&password={$secret}" ), false );
	as_unschedule_all_actions( Probe::HOOK, array( $token ) );
	Probe::handle( $token );
	$poll  = cbc_test_call( array( Wizard::class, 'poll' ), array( 'token' => $token ), $admin, true );
	$probe = $poll['json']['data'] ?? array();
	$check( 'proba gotova, oba izvora pročitana', 'done/da/da', ( $probe['status'] ?? '' ) . ( $probe['message'] ?? '' ) . '/' . $yn( ( $probe['sources']['catalog']['records'] ?? 0 ) > 0 ) . '/' . $yn( ( $probe['sources']['prices']['records'] ?? 0 ) > 0 ) );
	$check( 'tajna nije u odgovoru (popis, mapiranje, izvori)', 'nema', str_contains( (string) $poll['body'], $secret ) ? 'postoji' : 'nema' );

	echo "== Popis izvora: broj zapisa s info oznakom, ikonske radnje\n";
	// The catalog as answered from its last download: 10 min old, a call allowed every hour, 50 min to wait.
	$draft = get_transient( Probe::DRAFT . $token );
	$draft['profile']['sources'][0]['min_interval']     = 3600;
	$draft['probe']['sources']['catalog']['age']         = 600;
	$draft['probe']['sources']['catalog']['wait']        = 3000;
	$xp   = $xpath( Source_Edit::list_html( $draft ) );
	$row  = static fn( string $id ) => $xp->query( '//tr[@data-source-row="' . $id . '"]' )->item( 0 );
	$tip  = (string) ( $xp->query( './/*[contains(@class,"hint--info")]', $row( 'catalog' ) )->item( 0 )?->getAttribute( 'data-tooltip' ) ?? '' );
	$want = array(
		'starost'       => 'prije ' . human_time_diff( time() - 600, time() ),
		'ograničenje'   => 'svakih ' . human_time_diff( time(), time() + 3600 ),
		'novi dohvat'   => 'za ' . human_time_diff( time(), time() + 3000 ),
		'čuvanje'       => 'čuva se ' . human_time_diff( time(), time() + Recent::TTL ),
		'prvi uvoz'     => 'prvi uvoz',
	);
	$check( 'info oznaka: starost, ograničenje, novi dohvat, čuvanje i prvi uvoz iz stvarnih vrijednosti', '', implode( ',', array_keys( array_filter( $want, static fn( $w ) => ! str_contains( $tip, $w ) ) ) ) );
	$check( 'bez velikog bloka „uzorak od prije”; broj zapisa ostaje', 'ne/da', $yn( str_contains( $text( $row( 'catalog' ) ), 'uzorak od prije' ) ) . '/' . $yn( str_contains( $text( $row( 'catalog' ) ), number_format_i18n( $draft['probe']['sources']['catalog']['records'] ) ) ) );
	$check( 'izvor bez zadržanog preuzimanja: bez info oznake', 0, $xp->query( './/*[contains(@class,"hint--info")]', $row( 'prices' ) )->length );
	$acts = static fn( string $id ) => implode( ',', array_map( static fn( $b ) => $b->getAttribute( 'data-source-action' ) . ':' . $b->getAttribute( 'aria-label' ) . ( str_contains( $b->getAttribute( 'class' ), 'btn--icon' ) && $b->getAttribute( 'data-tooltip' ) === $b->getAttribute( 'aria-label' ) ? '' : ':bez ikone' ), iterator_to_array( $xp->query( './/*[contains(@class,"table__actions")]/button', $row( $id ) ) ) ) );
	$check( 'glavni izvor: samo Uredi izvor (ikona s opisom)', 'edit:Uredi izvor', $acts( 'catalog' ) );
	$check( 'dodatni izvor: Uredi izvor, Postavi kao glavni izvor, Ukloni izvor (ikone s opisom)', 'edit:Uredi izvor,main:Postavi kao glavni izvor,drop:Ukloni izvor', $acts( 'prices' ) );

	echo "== Mapiranje MICROLINE: zaglavlja, identifikator, naziv iz jednog izvora, bez naprednih postavki\n";
	$html = (string) ( $probe['map'] ?? '' );
	$xp   = $xpath( $html );
	// Since 8.9.4 the sources are in the closed advanced settings, each with its role, format and record count.
	$sec  = static fn( string $id ) => $xp->query( '//details[@data-fieldmap-source="' . $id . '"]' )->item( 0 );
	$head = static function ( string $id ) use ( $xp, $sec, $text, $yn ): string {
		$meta = $text( $xp->query( './summary/*[contains(@class,"fieldmap__meta")]', $sec( $id ) )->item( 0 ) );

		return $text( $xp->query( './summary/h3', $sec( $id ) )->item( 0 ) ) . '|' . implode( ' · ', array_slice( explode( ' · ', $meta ), 0, 2 ) ) . '|' . $yn( str_contains( $meta, 'zapis' ) );
	};
	$check( 'zaglavlje izvora: naziv, uloga · format, broj zapisa', 'katalog|Glavni izvor · XML|da/cjenik|Dodatni izvor · XML|da', $head( 'catalog' ) . '/' . $head( 'prices' ) );
	$join = $xp->query( './/*[@data-fieldmap-join]', $sec( 'prices' ) )->item( 0 );
	$pick = $xp->query( './/select[@data-fieldmap-join-select]/option[@selected]', $join )->item( 0 );
	// Since 8.7.7.9 the identifier is the key of the link component (link to the main SKU by default).
	$check( 'dodatni izvor: „Ključ ovog izvora” s ključevima izvora, odabran key; bez „Uredi vezu” i objašnjenja', 'Ključ ovog izvora/key/0/ne', $text( $xp->query( './/label[.//select[@data-link-key]]/span', $join )->item( 0 ) ) . '/' . $text( $pick ) . '/' . $xp->query( './/*[@data-fieldmap-join-change or @data-fieldmap-joined or @data-fieldmap-join-rule]', $sec( 'prices' ) )->length . '/' . $yn( str_contains( $html, 'prema predlošku' ) || str_contains( $html, 'Uredi vezu' ) ) );
	$check( 'naziv samo iz kataloga (cjenik: Ne uvozi), bez upozorenja o sukobu ni pravilima', 'name/ne/da/0', ( cbc_test_field_map( $html )['catalog']['keys'][ cbc_test_field_map( $html )['catalog']['by']['name'] ]['as'] ?? '-' ) . '/' . $yn( (bool) ( cbc_test_field_map( $html )['prices']['keys'][ cbc_test_field_map( $html )['prices']['by']['name'] ?? -1 ]['as'] ?? '' ) ) . '/' . $yn( (bool) $xp->query( '//*[@data-fieldmap-dupes][@hidden]' )->length ) . '/' . $xp->query( '//*[@data-fieldmap-rules]' )->length );
	$check( 'izvori u jednim zatvorenim naprednim postavkama (8.9.4); bez stavki ni napomena ispod izbornika', '1/0/0', $xp->query( '//details[@data-fieldmap-advanced]' )->length . '/' . $xp->query( '//details[@data-fieldmap-advanced][@open]' )->length . '/' . $xp->query( '//*[@data-fieldmap-extra or @data-fieldmap-shared]' )->length );

	$map     = cbc_test_field_map( $html );
	$found   = array_map( static fn( $s ) => $s['fields'], $draft['probe']['sources'] );
	$sources = $draft['profile']['sources'];
	$same    = Field_Map::apply( $sources, $found, json_decode( cbc_test_field_map_post( $map ), true ) );
	$check( 'spremanje bez izmjena (kroz HTML obrasca): isti JSON izvora i otisak', md5( (string) wp_json_encode( array_column( $sources, 'fields', 'id' ) ) ), md5( (string) wp_json_encode( array_column( $same, 'fields', 'id' ) ) ) );

	echo "== Izvor kategorija: jedan izvor, zamjena cjenik → katalog\n";
	$cats = array_column( $probe['category'] ?? array(), null, 'id' );
	$check( 'predložak: kategorije iz cjenika (@group, @subType), katalog bez njih; ključevi type i subType u katalogu', '@group,@subType/0/da', implode( ',', $cats['prices']['levels'] ?? array() ) . '/' . count( $cats['catalog']['levels'] ?? array( 1 ) ) . '/' . $yn( isset( $cats['catalog']['keys']['type'], $cats['catalog']['keys']['subType'] ) ) );
	$state   = static fn() => md5( serialize( get_transient( Probe::DRAFT . $token ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$preview = static fn( array $change ) => cbc_test_call( array( Wizard::class, 'preview' ), array( 'token' => $token, 'mapping' => cbc_test_field_map_post( $map, $change ) ), $admin, true );
	// The first levels read, as the samples have them: the price list's group names, the catalog's type codes.
	$roots   = static fn( array $r, string $id ) => array_values( array_unique( array_map( static fn( $c ) => (string) $c['path'][0], $r['json']['data']['sources'][ $id ]['categories'] ?? array() ) ) );
	$groups  = preg_match_all( '/ group="([^"]*)"/', (string) file_get_contents( $files['prices'] ), $m ) ? array_unique( array_map( 'html_entity_decode', $m[1] ) ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$types   = preg_match_all( '#<type><!\[CDATA\[(.*?)\]\]></type>#', (string) file_get_contents( $files['catalog'] ), $m ) ? array_unique( $m[1] ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$from    = static fn( array $roots, array $values ) => $roots && ! array_diff( $roots, $values ) ? 'da' : 'ne: ' . implode( ',', array_slice( array_diff( $roots, $values ), 0, 3 ) );
	$base    = $preview( array() );
	$check( 'bez ispravka: kategorije iz cjenika (njegove grupe), katalog bez njih', '200/da/0', $base['status'] . '/' . $from( $roots( $base, 'prices' ), $groups ) . '/' . count( $roots( $base, 'catalog' ) ) );
	$was = $state();
	$bad = $preview( array( 'catalog' => array( 'category' => array( 'levels' => array( 'type', 'subType' ), 'split' => '' ) ) ) );
	$check( 'drugi izvor uz postojeći (dva izvora kategorija): odbijeno s porukom s nazivom izvora', '400/da', $bad['status'] . '/' . $yn( str_contains( (string) ( $bad['json']['data']['message'] ?? '' ), 'iz izvora katalog' ) ) );
	$check( 'odbijeno: nacrt (mapiranje, uzorci, kategorije) potpuno nepromijenjen', $was, $state() );
	$swap  = array( 'catalog' => array( 'category' => array( 'levels' => array( 'type', 'subType' ), 'split' => '' ) ), 'prices' => array( 'category' => array( 'levels' => array(), 'split' => '' ) ) );
	$ok    = $preview( $swap );
	$check( 'zamjena: kategorije iz kataloga (njegove šifre type), cjenik bez kategorija', '200/da/0', $ok['status'] . '/' . $from( $roots( $ok, 'catalog' ), $types ) . '/' . count( $roots( $ok, 'prices' ) ) );
	$saved = Probe::load( $token )['probe']['sources'];
	$check( 'zadnje uspješno čitanje zapamćeno za spremanje (kategorije kataloga)', 'da/0', $yn( count( $saved['catalog']['categories'] ?? array() ) > 0 ) . '/' . count( $saved['prices']['categories'] ?? array() ) );
	$out = array_column( Field_Map::apply( $sources, $found, json_decode( cbc_test_field_map_post( $map, $swap ), true ) ), 'fields', 'id' );
	$check( 'zamjena u JSON-u: katalog [type, subType], cjenik bez kategorija; pravilo #kit ostaje, naziv samo iz kataloga', '["type","subType"]/-/' . wp_json_encode( $template['sources'][1]['fields']['sku'] ) . '/name/-', wp_json_encode( $out['catalog']['category_path'] ?? null ) . '/' . ( isset( $out['prices']['category_path'] ) ? 'da' : '-' ) . '/' . wp_json_encode( $out['prices']['sku'] ?? null ) . '/' . ( $out['catalog']['name']['path'] ?? $out['catalog']['name'] ?? '-' ) . '/' . ( $out['prices']['name'] ?? '-' ) );
	$back = $preview( array() );
	$check( 'povratak na predložak (bez ispravka): opet kategorije iz cjenika', '200/da/0', $back['status'] . '/' . $from( $roots( $back, 'prices' ), $groups ) . '/' . count( $roots( $back, 'catalog' ) ) );
	$check( 'ponovna čitanja bez poziva dobavljaču (zadnji pozivi nepromijenjeni)', 'isti', wp_json_encode( get_option( 'cbc_recent' ) ) === $recent ? 'isti' : 'promijenjen' );
} finally {
	$clean();
	echo "      uklonjeno: testni nacrt test-k872-microline i kopije uzoraka\n";
	$check( 'testni nacrt uklonjen', 0, count( $drafts() ) );
	clearstatcache();
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

exit( $fails ? 1 : 0 );
PHP

wp --path="$WP_ROOT" eval-file "$WORK/k872.php" "$WORK" "$RESET" 2>&1 | tee "$WORK/out.txt"
CODE=${PIPESTATUS[0]}
OK=$(grep -c '^OK' "$WORK/out.txt")
FAIL=$(grep -c '^FAIL' "$WORK/out.txt")
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ] && [ "$OK" -gt 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
