#!/usr/bin/env bash
# Ručna provjera koraka 8.9.3 (čarobnjak: Quick Connect obrasci i vlastiti dobavljač), samo ono što
# server daje; izgled provjerava korisnik u pregledniku.
#
#  1  koraci: Povezivanje, Mapiranje, Kategorije i marže, (Marže po brendu), Sažetak i uvoz; napredak i
#     izvori su dio Povezivanja (nema zasebnog koraka u nizu);
#  2  odabir: svaki predložak i „Vlastiti dobavljač”, jedan primarni gumb „Testiraj vezu” (uz „Dodaj izvore” u otvorenom pregledu poslužitelja);
#  3  obrasci: ASBIS i MICROLINE dvije adrese; MSAN dvije adrese (zadane) i certifikat i PIN; ALSO
#     adresa i toggle (isključen) s poslužiteljem 75 % i portom 25 %, korisnikom i lozinkom, SCI-jem;
#  4  vlastiti dobavljač: naziv, logotip, načini povezivanja URL, FTP, FTPS, SFTP, certifikat, napredno zatvoreno;
#  5  slanje: toggle isključen ne traži SFTP podatke, uključen traži korisnika i lozinku (lažni HTTP, bez SFTP-a);
#  6  vlastiti dobavljač s više izvora prije testa: URL + FTPS + izvori s istom prijavom (same, bez kopije
#     pristupnih podataka) + više datoteka jedne veze; greška dodatnog izvora navodi izvor i polje.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-9-3.sh

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
WORK="$(mktemp -d -t cbc-korak893)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

cat > "$WORK/k893.php" <<'PHP'
<?php
use ConnectByCode\Admin\Probe;
use ConnectByCode\Admin\Wizard;

[ $work ] = array_pad( $args, 1, '' );

require_once CBC_PATH . 'tests/admin-harness.php';

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn = static fn( $v ) => $v ? 'da' : 'ne';

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
cbc_test_recent_start( "{$work}/recent.backup" );
$isolated = cbc_test_isolate_suppliers();
$admin    = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) )[0] ?? 0 );
$tokens   = array();
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 'k893.example.com' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K893: bez HTTP zahtjeva' );
		}
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], '<?xml version="1.0"?><RecroKatalog><viewCustomerDiscount><BrojArtikla>CBC-TEST-K893-1</BrojArtikla><Naziv>K893</Naziv><NetoPrice>1.00</NetoPrice><Status>Raspoloživo</Status></viewCustomerDiscount></RecroKatalog>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
	},
	10,
	3
);

try {
	wp_set_current_user( $admin );
	set_current_screen( 'admin_page_connect-by-code-new' );
	ob_start();
	Wizard::render();
	$html = (string) ob_get_clean();
	$doc  = new \DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	$xp   = new \DOMXPath( $doc );
	$q    = static fn( string $path, $ctx = null ) => $ctx ? $xp->query( $path, $ctx ) : $xp->query( $path );
	$text = static fn( $nodes ) => implode( ',', array_map( static fn( $n ) => trim( $n->textContent ), iterator_to_array( $nodes ) ) );

	echo "== 1. Koraci\n";
	$check( 'niz koraka bez zasebnog tehničkog koraka', 'Povezivanje,Mapiranje polja,Kategorije i marže,' . ( isset( Wizard::steps()['brands'] ) ? 'Marže po brendu,' : '' ) . 'Sažetak i uvoz', $text( $q( '//li[@data-wizard-step]/strong' ) ) );

	echo "== 2. Odabir\n";
	$quick = array_keys( array_filter( Wizard::templates(), static fn( $t ) => $t['quick'] ?? true ) );
	$picks = array_map( static fn( $n ) => $n->getAttribute( 'value' ), iterator_to_array( $q( '//div[contains(@class,"wizard__picker")]//input[@name="template"]' ) ) );
	$check( 'Quick Connect predlošci (bez MUK) i vlastiti dobavljač', 'also,asbis,microline,msan,custom', implode( ',', $picks ) );
	$check( 'jedan primarni gumb „Testiraj vezu” (uz „Dodaj izvore” u otvorenom pregledu poslužitelja)', '1/Testiraj vezu', $q( '//section[@data-step="source"]//button[contains(@class,"btn--primary") and not(@data-source-browse-add)]' )->length . '/' . $text( $q( '//button[@data-wizard="start"]' ) ) );

	echo "== 3. Quick Connect obrasci\n";
	$fields = static function ( string $id ) use ( $q ): array {
		$out = array();
		foreach ( $q( '//fieldset[@data-wizard-form="' . $id . '"]//input[starts-with(@name,"values[")]' ) as $in ) {
			preg_match( '/wizard__span-(\d)/', $q( 'ancestor::div[contains(@class,"connect__field")][1]', $in )->item( 0 )->getAttribute( 'class' ), $m );
			$out[ substr( $in->getAttribute( 'name' ), 7, -1 ) ] = ( $m[1] ?? '?' ) . ':' . $in->getAttribute( 'type' ) . ( $in->hasAttribute( 'required' ) ? '*' : '' );
		}
		return $out;
	};
	$flat = static fn( array $f ) => implode( ' ', array_map( static fn( $k, $v ) => "{$k}={$v}", array_keys( $f ), $f ) );
	$check( 'ASBIS', 'catalog_url=4:password* price_url=4:password*', $flat( $fields( 'asbis' ) ) );
	$check( 'MICROLINE', 'catalog_url=4:password* price_url=4:password*', $flat( $fields( 'microline' ) ) );
	$check( 'MSAN', 'catalog_url=4:text* price_url=4:text* cert=4:file* cert_pin=2:password', $flat( $fields( 'msan' ) ) );
	$msan = $q( '//fieldset[@data-wizard-form="msan"]//input[@name="values[catalog_url]"]' )->item( 0 );
	$check( 'MSAN: zadana adresa upisana i promjenjiva', 'https://b2b.msan.hr/B2BService/HTTP/Product/GetProductsList.aspx', $msan ? $msan->getAttribute( 'value' ) : '-' );
	$check( 'ALSO', 'catalog_url=4:password* sftp_host=3:text* sftp_port=1:text* sftp_user=2:text* sftp_pass=2:password* sci=4:password', $flat( $fields( 'also' ) ) );
	$toggle = $q( '//fieldset[@data-wizard-form="also"]//input[@data-wizard-group-toggle]' )->item( 0 );
	$body   = $q( '//fieldset[@data-wizard-form="also"]//fieldset[@data-wizard-group-body]' )->item( 0 );
	$check( 'ALSO: toggle „Poveži dodatne podatke proizvoda” isključen, polja skrivena i ne šalju se; zadani poslužitelj i port', 'Poveži dodatne podatke proizvoda/ne/da/paco.also.com:22', ( $toggle ? trim( $toggle->parentNode->textContent ) : '-' ) . '/' . $yn( $toggle && $toggle->hasAttribute( 'checked' ) ) . '/' . $yn( $body && $body->hasAttribute( 'disabled' ) && $body->hasAttribute( 'hidden' ) ) . '/' . $q( '//input[@name="values[sftp_host]"]' )->item( 0 )->getAttribute( 'value' ) . ':' . $q( '//input[@name="values[sftp_port]"]' )->item( 0 )->getAttribute( 'value' ) );
	$check( 'svaki obrazac: logotip, opis, napomena o sigurnosti', 'da', $yn( array_reduce( $quick, static fn( $ok, $id ) => $ok && 1 === $q( '//fieldset[@data-wizard-form="' . $id . '"]//*[contains(@class,"wizard__form-logo")]' )->length && '' !== trim( $text( $q( '//fieldset[@data-wizard-form="' . $id . '"]//*[contains(@class,"wizard__form-head")]//p' ) ) ) && 1 === $q( '//fieldset[@data-wizard-form="' . $id . '"]//p[contains(@class,"wizard__note")]' )->length, true ) ) );

	echo "== 4. Vlastiti dobavljač\n";
	$custom = $q( '//fieldset[@data-wizard-form="custom"]' )->item( 0 );
	$check( 'naziv, logotip, načini povezivanja, napredno zatvoreno, napomena', 'da/da/http,ftp,ftps,sftp,cert/ne/1', $yn( $q( './/input[@name="values[name]"]', $custom )->length ) . '/' . $yn( $q( './/*[contains(@class,"logo")]', $custom )->length ) . '/' . implode( ',', array_map( static fn( $b ) => $b->getAttribute( 'data-source-mode' ), iterator_to_array( $q( './/div[@data-wizard-source="feed"]//button[@data-source-mode]', $custom ) ) ) ) . '/' . $yn( $q( './/details[@open]', $custom )->length ) . '/' . $q( './/p[contains(@class,"wizard__note")]', $custom )->length );
	$check( 'FTPS: prijenos ftp i veza ftps', 'ftp/ftps', ( $q( './/button[@data-source-mode="ftps"]', $custom )->item( 0 ) )->getAttribute( 'data-transport' ) . '/' . ( $q( './/button[@data-source-mode="ftps"]', $custom )->item( 0 ) )->getAttribute( 'data-tls' ) );

	echo "== 5. Slanje obrasca ALSO\n";
	$start = static function ( array $post ) use ( $admin, &$tokens ): array {
		$r = cbc_test_call( array( Wizard::class, 'start' ), $post + array( 'template' => 'also' ), $admin, true );
		isset( $r['json']['data']['token'] ) || ( $r['json']['data'] = (array) ( $r['json']['data'] ?? array() ) );
		isset( $r['json']['data']['token'] ) && ( $tokens[] = $r['json']['data']['token'] );
		return $r;
	};
	$off = $start( array( 'values' => array( 'catalog_url' => 'https://k893.example.com/c.xml' ), 'groups' => array( 'extra' => '0' ) ) );
	$on  = $start( array( 'values' => array( 'catalog_url' => 'https://k893.example.com/c.xml', 'sftp_host' => 'paco.also.com', 'sftp_port' => '22' ), 'groups' => array( 'extra' => '1' ) ) );
	$dr  = (array) get_transient( Probe::DRAFT . ( $tokens[0] ?? '' ) );
	$check( 'toggle isključen: prihvaćeno, samo katalog; uključen bez korisnika i lozinke: odbijeno', '200/catalog/400', $off['status'] . '/' . implode( ',', array_column( (array) ( $dr['profile']['sources'] ?? array() ), 'id' ) ) . '/' . $on['status'] );

	echo "== 6. Vlastiti dobavljač: više izvora prije testa\n";
	$check( 'obrazac: Dodaj izvor i predložak dodatnog izvora (naziv, uklanjanje)', '1/1/1', $q( './/button[@data-wizard-source-add]', $custom )->length . '/' . $q( './/template[@data-wizard-source-template]//input[@name="more[name]"]', $custom )->length . '/' . $q( './/template[@data-wizard-source-template]//button[@data-wizard-source-drop]', $custom )->length );
	$custom_start = static function ( array $more ) use ( $start ): array {
		return $start( array( 'template' => 'custom', 'values' => array( 'name' => 'test-k893', 'transport' => 'http', 'url' => 'https://k893.example.com/a.xml' ), 'more' => wp_json_encode( $more ) ) );
	};
	$ok  = $custom_start(
		array(
			array( 'key' => 'more2', 'values' => array( 'name' => 'Cjenik', 'transport' => 'ftp', 'url' => 'ftps://k893.example.com:2121', 'path' => '/izvoz/cjenik.csv', 'user' => 'kupac', 'pass' => 'K893-tajna' ) ),
			array( 'key' => 'more3', 'values' => array( 'name' => 'Zaliha', 'transport' => 'ftp', 'same' => 'more2', 'path' => '/izvoz/zaliha.csv' ) ),
			array( 'key' => 'more4', 'values' => array( 'transport' => 'ftp', 'same' => 'more2' ), 'paths' => array( '/a/x.csv', '/a/y.csv' ) ),
		)
	);
	$dr  = (array) get_transient( Probe::DRAFT . ( $ok['json']['data']['token'] ?? '' ) );
	$src = array_values( (array) ( $dr['profile']['sources'] ?? array() ) );
	$ftp = array_slice( $src, 1 );
	$check( 'prihvaćeno: glavni URL, FTPS i tri izvora s istom prijavom (dvije datoteke jedne veze)', '200/5/http,ftp,ftp,ftp,ftp/feed/Cjenik,Zaliha,X,Y', $ok['status'] . '/' . count( $src ) . '/' . implode( ',', array_column( $src, 'transport' ) ) . '/' . ( $src[0]['id'] ?? '-' ) . '/' . implode( ',', array_map( static fn( $s ) => $s['name'] ?? '-', $ftp ) ) );
	$check( 'ista prijava: jedan skup pristupnih podataka (iste varijable, lozinka jednom)', '1/1', count( array_unique( array_map( static fn( $s ) => wp_json_encode( $s['auth'] ?? null ), $ftp ) ) ) . '/' . count( array_filter( array_keys( (array) ( $dr['profile']['vars'] ?? array() ) ), static fn( $v ) => str_contains( $v, 'pass' ) ) ) );
	$plain = array_map( static fn( $v ) => (string) \ConnectByCode\Support\Crypto::decrypt( (string) $v ), (array) ( $dr['values'] ?? array() ) );
	$check( 'putanje datoteka u adresama izvora (isti poslužitelj)', 'cjenik.csv,zaliha.csv,x.csv,y.csv/1', implode( ',', array_map( static fn( $s ) => basename( (string) wp_parse_url( (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => $plain[ $m[1] ] ?? '', (string) $s['url'] ), PHP_URL_PATH ) ), $ftp ) ) . '/' . count( array_unique( array_map( static fn( $s ) => wp_parse_url( (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => $plain[ $m[1] ] ?? '', (string) $s['url'] ), PHP_URL_HOST ), $ftp ) ) ) );
	$bad = $custom_start( array( array( 'key' => 'more2', 'values' => array( 'transport' => 'ftp', 'same' => 'more9', 'path' => '/x.csv' ) ) ) );
	$url = $custom_start( array( array( 'key' => 'more2', 'values' => array( 'transport' => 'http', 'url' => 'ftp://k893.example.com/x.xml' ) ) ) );
	$check( 'greška dodatnog izvora: izvor i polje navedeni (nepostojeća prijava, adresa druge vrste)', '400/more2/same/400/more2/url', $bad['status'] . '/' . ( $bad['json']['data']['within'] ?? '-' ) . '/' . ( $bad['json']['data']['field'] ?? '-' ) . '/' . $url['status'] . '/' . ( $url['json']['data']['within'] ?? '-' ) . '/' . ( $url['json']['data']['field'] ?? '-' ) );

	echo "== Osvježi uzorak (tab Mapiranje): zadnji valjani uzorak ostaje dok novi ne uspije\n";
	$sid    = 'test-k893-kept';
	$uid    = get_current_user_id();
	$draft  = static fn( string $status ) => array( 'user' => $uid, 'supplier' => $sid, 'files' => array(), 'probe' => array( 'status' => $status ) );
	$pair   = static function ( string $then ) use ( $sid, $uid, $draft, &$tokens ) {
		$a        = 'k893kepta' . wp_generate_password( 6, false );
		$b        = 'k893keptb' . wp_generate_password( 6, false );
		$tokens[] = $a;
		$tokens[] = $b;
		Probe::store( $a, $draft( 'done' ) );
		Probe::store( $b, $draft( $then ) );
		set_transient( 'cbc_sample_' . $uid . '_' . $sid, $b, HOUR_IN_SECONDS );
		set_transient( 'cbc_sample_kept_' . $uid . '_' . $sid, $a, HOUR_IN_SECONDS );
		[ $token ] = \ConnectByCode\Admin\Supplier_Page::sample_draft( $sid );
		$out       = ( $token === $a ? 'stari' : ( $token === $b ? 'novi' : '-' ) ) . '/' . ( Probe::load( $a ) ? 'da' : 'ne' ) . '/' . ( Probe::load( $b ) ? 'da' : 'ne' ) . '/' . ( get_transient( 'cbc_sample_kept_' . $uid . '_' . $sid ) ? 'da' : 'ne' );
		delete_transient( 'cbc_sample_' . $uid . '_' . $sid );
		return $out;
	};
	$check( 'novi uzorak u tijeku: koristi se on, zadnji valjani se čuva (uzorak/stari/novi/čuvan)', 'novi/da/da/da', $pair( 'running' ) );
	delete_transient( 'cbc_sample_kept_' . $uid . '_' . $sid );
	$check( 'novi uzorak nije uspio: vraća se zadnji valjani, neuspjeli se briše', 'stari/da/ne/ne', $pair( 'failed' ) );
	$check( 'novi uzorak uspio: koristi se novi, stari se briše', 'novi/ne/da/ne', $pair( 'done' ) );

	echo "== Statistika zalihe izvora prema pravilima (Stock::outcome)\n";
	$tally = array();
	foreach ( array( '5', '0', '12', '0', '-1', 'Na upit', '' ) as $v ) {
		\ConnectByCode\Import\Stock::tally( $tally, array( array( 'path' => 'q', 'text' => $v, 'attrs' => array() ) ) );
	}
	$sum   = \ConnectByCode\Import\Stock::summary( $tally['q'], 8 );
	$spec  = static fn( string $mode, array $rules ) => \ConnectByCode\Import\Stock::spec( array( 'path' => 'q', 'mode' => $mode, 'rules' => $rules ) );
	$show  = static fn( array $o ) => implode( ',', array( $o['records'], $o['instock'], $o['outofstock'], $o['onbackorder'], $o['unknown'] ) ) . '/' . ( $o['exact'] ? 'točno' : 'netočno' );
	$check( 'količina uz pravilo < 0 → na narudžbu: ukupno, na zalihi, nema, na narudžbu, nepoznato (tekst, prazno, bez ključa)', '8,2,2,1,3/točno', $show( \ConnectByCode\Import\Stock::outcome( $spec( 'quantity', array( array( 'op' => '<', 'value' => '0', 'status' => 'onbackorder' ) ) ), $sum ) ) );
	$check( 'samo status bez pravila: sve nepoznato', '8,0,0,0,8/točno', $show( \ConnectByCode\Import\Stock::outcome( $spec( 'status', array() ), $sum ) ) );
	$big = array( 'records' => 1000, 'empty' => 0, 'missing' => 0, 'numbers' => 1000, 'min' => 0, 'max' => 900, 'negative' => 0, 'zero' => 100, 'positive' => 900, 'values' => array( '0' => 100, '7' => 3 ), 'special' => array(), 'more' => true );
	$check( 'više vrijednosti nego popis: brojevi 0 i iznad 0 i dalje točno', '1000,900,100,0,0/točno', $show( \ConnectByCode\Import\Stock::outcome( $spec( 'quantity', array() ), $big ) ) );
	$check( 'pravilo s granicom iznad 0 uz nepotpun popis: nije točno (ne nagađa se)', 'netočno', \ConnectByCode\Import\Stock::outcome( $spec( 'quantity', array( array( 'op' => '>', 'value' => '5', 'status' => 'instock' ) ) ), $big )['exact'] ? 'točno' : 'netočno' );
	$check( 'starija analiza bez brojača uz nepotpun popis: nije točno', 'netočno', \ConnectByCode\Import\Stock::outcome( $spec( 'quantity', array() ), array_diff_key( $big, array( 'zero' => 1, 'positive' => 1 ) ) )['exact'] ? 'točno' : 'netočno' );
} catch ( \Throwable $e ) {
	$check( 'provjera bez iznimke', '-', get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	foreach ( $tokens as $token ) {
		as_unschedule_all_actions( Probe::HOOK, array( $token ) );
		$d = get_transient( Probe::DRAFT . $token );
		is_array( $d ) && Probe::forget( $token, $d );
	}
	$isolated();
	$recent_end = cbc_test_recent_end( "{$work}/recent.backup" );
	$check( 'cbc_recent: zapisi stvarnih izvora nisu pisani', 'ok', $recent_end[1] );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k893.php" "$WORK" 2>&1)"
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
