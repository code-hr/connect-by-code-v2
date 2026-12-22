<?php
/**
 * 2.1.8 phase B: an own supplier's sources, in the isolated WordPress of korak-r217a.sh (R217_ONLY_SOURCES).
 * One source; four sources with their own logins (header keys seen by the test server) and schedules; a
 * rename that keeps ids, fields and mappings and asks the supplier nothing; one source unavailable (its
 * fields unknown, the others work); a connection saved before 2.1.8 moved to the list without a new check
 * or a product save; catalog rows and products without duplicates while the wizard prepares the catalog.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

// The login each request carried (only the header name and a short value of the test, never a real secret).
$GLOBALS['r218_sent'] = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$sent = array_change_key_case( (array) ( $args['headers'] ?? array() ) );

		$GLOBALS['r218_sent'][] = array( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), (string) ( $sent['x-key'] ?? '' ) );

		return $pre;
	},
	5,
	3
);

$r218_rules                  = (array) get_option( 'cbc_settings', array() );
$r218_rules['skip_no_image'] = false;
$r218_rules['skip_no_stock'] = false;
update_option( 'cbc_settings', $r218_rules );
Settings::reread();

const R218_ONE  = 'c0000218c';
const R218_FOUR = 'c0000218d';
const R218_OLD  = 'c0000218e';

$requests = static function ( string $file ): int {
	return count( array_filter( $GLOBALS['r218_sent'], static fn ( array $row ): bool => $row[0] === $file ) );
};
$keys     = static function ( string $file ): array {
	return array_values( array_unique( array_column( array_filter( $GLOBALS['r218_sent'], static fn ( array $row ): bool => $row[0] === $file ), 1 ) ) );
};
$creds    = static fn ( string $slug ): array => Connections::credentials( (array) Connections::find( $slug ) );
$probe    = static fn ( string $slug ): array => (array) json_decode( (string) ( Connections::credentials( (array) Connections::find( $slug ) )['probe'] ?? '' ), true );
$settings = static fn ( string $slug ): array => (array) json_decode( (string) Connections::find( $slug )['settings'], true );
$rows     = static fn ( string $slug ): int => (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ?', array( r10_id( $slug ) ) );
$skus     = static fn ( string $slug ): array => array_map( 'strval', array_column( Db::lists( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r10_id( $slug ) ) ), 0 ) );
$hub_price = static fn ( string $slug, string $sku ): float => (float) Db::value( 'SELECT price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( $slug ), $sku ) );
$rows_all  = static fn ( string $slug ): array => Db::lists( 'SELECT sku, active, price, stock, content_hash FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r10_id( $slug ) ) );
$products = static function ( string $slug ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_origin' AND meta_value LIKE %s", $wpdb->esc_like( $slug . '|' ) . '%' ) );
};
$connect  = static function ( string $slug, string $label, array $sources ): array {
	$saved = r10_call(
		'POST',
		'/v1/connections',
		array(
			'supplier'    => $slug,
			'credentials' => array(
				'label'   => $label,
				'mode'    => 'link',
				'sources' => (string) wp_json_encode( $sources ),
			),
		)
	);
	r10_jobs();

	return $saved;
};
// The wizard's next calls: the category key, then the save with the chosen categories and fields.
$finish   = static function ( string $slug, array $fields ) use ( $settings ): array {
	r10_call( 'POST', "/v1/connections/{$slug}/keys", array( 'category' => 'grupa' ) );
	r10_jobs();

	$catalog    = r10_call( 'GET', "/v1/connections/{$slug}/catalog" );
	$categories = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( is_array( $node ) && 'Odabrano' === (string) ( $node[2] ?? '' ) ) {
			$categories[] = (string) $node[0];
		}
	}

	$answer = r10_call( 'POST', "/v1/connections/{$slug}/settings", array( 'categories' => $categories, 'fields' => $fields, 'intake' => Settings::intake() ) );
	r10_jobs();
	Sources::save( $slug, array( 'label' => $slug, 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( $categories ), 'catalog_categories' => count( $categories ), 'saved_at' => time(), 'import_quantity' => true ) );

	return $answer;
};
// What the browser sends back for the saved sources (Custom_Sources::view(): no secret), with $change applied.
$resend   = static function ( string $slug, callable $change ) use ( $creds ): array {
	$list = array();

	foreach ( Custom_Sources::view( $creds( $slug ), array() ) as $row ) {
		$list[] = $change( array_diff_key( $row, array_flip( array( 'shown', 'secret', 'cert', 'count', 'error', 'read' ) ) ) );
	}

	$answer = r10_call(
		'POST',
		'/v1/connections',
		array(
			'supplier'    => $slug,
			'credentials' => array(
				'label'   => (string) ( $creds( $slug )['label'] ?? '' ),
				'mode'    => 'link',
				'sources' => (string) wp_json_encode( $list ),
			),
		)
	);
	r10_jobs();

	return $answer;
};
$catalog_rows = static function ( int $add = 0 ): void {
	r10_csv( 's4-k.csv', ( static function () use ( $add ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield r10_row( 'SR', $i, $add );
		}
	} )() );
};
$price_rows   = static function ( int $add = 0 ): void {
	r10_csv( 's4-c.csv', ( static function () use ( $add ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'sku'    => sprintf( 'SR-%05d', $i ),
				'cijena' => number_format( 500 + $i + $add, 2, '.', '' ),
			);
		}
	} )() );
};
$text_rows    = static function ( string $word = 'Opis' ): void {
	r10_csv( 's4-o.csv', ( static function () use ( $word ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'sifra' => sprintf( 'SR-%05d', $i ),
				'opis'  => $word . ' ' . $i,
			);
		}
	} )() );
};
$catalog_rows();
$price_rows();
$text_rows();
r10_csv( 's4-s.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'artikl' => sprintf( 'SR-%05d', $i ),
			'masa'   => (string) ( $i / 10 ),
		);
	}
} )() );

// --- 1. One source, as a list. ---
r10_csv( 's1-k.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield r10_row( 'S1', $i );
	}
} )() );
$answer = $connect( R218_ONE, 'R218 jedan izvor', array( array( 'name' => 'Katalog', 'mode' => 'link', 'auth' => 'none', 'url' => r10_url( 's1-k.csv' ) ) ) );
$state  = $probe( R218_ONE );
r10_check( ! isset( $answer['error'] ) && 'connected' === (string) Connections::find( R218_ONE )['status'] && 20 === (int) ( $state['sources']['katalog']['count'] ?? 0 ) && 20 === $rows( R218_ONE ) && 0 === $products( R218_ONE ), 'jedan izvor: povezan, 20 zapisa, katalog pripremljen bez proizvoda u WooCommerceu', wp_json_encode( array( $answer['error'] ?? null, $state['sources'] ?? null, $rows( R218_ONE ) ) ) );
$finish( R218_ONE, array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity' ) );
Import::start( R218_ONE );
r10_imports();
r10_check( 20 === count( r15_links( R218_ONE ) ) && 20 === $rows( R218_ONE ) && 20 === $products( R218_ONE ), 'jedan izvor: 20 proizvoda nakon spremanja, bez duplikata u katalogu', wp_json_encode( array( count( r15_links( R218_ONE ) ), $rows( R218_ONE ), $products( R218_ONE ) ) ) );

// --- 2. Four sources: own logins, one source with the catalog's login, two schedules. ---
$answer = $connect(
	R218_FOUR,
	'R218 četiri izvora',
	array(
		array( 'name' => 'Katalog', 'mode' => 'link', 'auth' => 'header', 'header' => 'X-Key', 'token' => 'kat', 'url' => r10_url( 's4-k.csv' ) ),
		array( 'name' => 'Cjenik', 'mode' => 'link', 'auth' => 'header', 'header' => 'X-Key', 'token' => 'cij', 'url' => r10_url( 's4-c.csv' ), 'every' => 'offers' ),
		array( 'name' => 'Opisi', 'same' => '#0', 'url' => r10_url( 's4-o.csv' ), 'every' => 'catalog' ),
		array( 'name' => 'Težine', 'mode' => 'link', 'auth' => 'header', 'header' => 'X-Key', 'token' => 'tez', 'url' => r10_url( 's4-s.csv' ), 'every' => 'catalog' ),
	)
);
$list  = Custom_Sources::of( $creds( R218_FOUR ) );
$ids   = array_column( $list, 'id' );
$state = $probe( R218_FOUR );
r10_check( ! isset( $answer['error'] ) && 4 === count( $ids ) && 'katalog' === $ids[0] && 3 === count( array_filter( array_slice( $ids, 1 ), static fn ( string $id ): bool => 1 === preg_match( '/^s[0-9a-f]{8}$/', $id ) ) ) && 4 === count( array_unique( $ids ) ), 'četiri izvora: katalog + tri izvora s trajnim id-om', wp_json_encode( array( $answer['error'] ?? null, $ids ) ) );
[ , $cid, $oid, $tid ] = $ids;
r10_check(
	array( 'kat' ) === $keys( 's4-k.csv' ) && array( 'cij' ) === $keys( 's4-c.csv' ) && array( 'kat' ) === $keys( 's4-o.csv' ) && array( 'tez' ) === $keys( 's4-s.csv' ),
	'zasebni pristupni podaci: svaki izvor svojim ključem, Opisi ključem kataloga (isti pristupni podaci)',
	wp_json_encode( array( $keys( 's4-k.csv' ), $keys( 's4-c.csv' ), $keys( 's4-o.csv' ), $keys( 's4-s.csv' ) ) )
);
r10_check(
	4 === count( array_filter( (array) ( $state['sources'] ?? array() ), static fn ( $row ): bool => ! empty( $row['read'] ) && 20 === (int) $row['count'] ) )
	&& array( 'catalog' => 'sifra', 'offers' => 'sku' ) === ( $state['joins'][ $cid ] ?? null ) && array( 'catalog' => 'sifra', 'offers' => 'artikl' ) === ( $state['joins'][ $tid ] ?? null ) && 'sifra' === ( $state['joins'][ $oid ]['offers'] ?? '' ),
	'provjera veze: svi izvori pročitani (20 zapisa), spajanje po vrijednostima i po istom nazivu',
	wp_json_encode( array( $state['sources'] ?? null, $state['joins'] ?? null ) )
);
r10_check( 20 === $rows( R218_FOUR ) && 0 === $products( R218_FOUR ), 'priprema kataloga prije spremanja: 20 redaka, nijedan proizvod u WooCommerceu', wp_json_encode( array( $rows( R218_FOUR ), $products( R218_FOUR ) ) ) );

$fields = array(
	'sifra'                              => 'sku',
	'naziv'                              => 'name',
	Source_Fields::id( $cid, 'cijena' )  => 'regular_price',
	'kolicina'                           => 'stock_quantity',
	Source_Fields::id( $oid, 'opis' )    => 'description',
);
$answer = $finish( R218_FOUR, $fields );
Import::start( R218_FOUR );
r10_imports();
$links = r15_links( R218_FOUR );
wp_cache_flush();
$first = wc_get_product( $links['SR-00001'] ?? 0 );
r10_check( ! isset( $answer['error'] ) && 20 === count( $links ) && 20 === $products( R218_FOUR ) && 20 === $rows( R218_FOUR ) && array_map( static fn ( int $i ): string => sprintf( 'SR-%05d', $i ), range( 1, 20 ) ) === $skus( R218_FOUR ), 'nakon spremanja: 20 proizvoda, katalog pod šiframa, bez duplikata', wp_json_encode( array( $answer['error'] ?? null, count( $links ), $rows( R218_FOUR ), array_slice( $skus( R218_FOUR ), 0, 2 ) ) ) );
r10_check( $first && 501.0 === $hub_price( R218_FOUR, 'SR-00001' ) && (float) $first->get_regular_price() > 501.0 && str_contains( (string) $first->get_description(), 'Opis 1' ), 'cijena iz Cjenika, opis iz Opisa (svako polje iz svog izvora)', wp_json_encode( array( $hub_price( R218_FOUR, 'SR-00001' ), $first ? $first->get_regular_price() : null, $first ? $first->get_description() : null ) ) );

$sources = array_column( ( new ConnectByCode\Hub\Suppliers\Custom_Catalog() )->sources( $creds( R218_FOUR ) ), 0 );
r10_check( array( 'Katalog', 'Cjenik', 'Opisi', 'Težine' ) === array_values( $sources ), 'kartica Polja: skupine pod nazivima izvora', wp_json_encode( $sources ) );

// Price schedule: only the source refreshed with prices is downloaded; the catalog is rebuilt from the files.
$before = array_map( $requests, array( 's4-k.csv', 's4-c.csv', 's4-o.csv', 's4-s.csv' ) );
$price_rows( 100 );
Queue::push( 'catalog_offers', array( 'connection' => r10_id( R218_FOUR ) ) );
r10_jobs();
r10_sync( R218_FOUR );
$after = array_map( $requests, array( 's4-k.csv', 's4-c.csv', 's4-o.csv', 's4-s.csv' ) );
wp_cache_flush();
$first = wc_get_product( $links['SR-00001'] );
r10_check( array( 0, 1, 0, 0 ) === array_map( static fn ( int $a, int $b ): int => $a - $b, $after, $before ) && 601.0 === $hub_price( R218_FOUR, 'SR-00001' ) && (float) $first->get_regular_price() > 601.0 && $links === r15_links( R218_FOUR ), 'raspored cijena: preuzet samo Cjenik, nova cijena u trgovini, isti proizvodi', wp_json_encode( array( $before, $after, $first->get_regular_price() ) ) );

// Catalog schedule: every source.
$before = array_map( $requests, array( 's4-k.csv', 's4-c.csv', 's4-o.csv', 's4-s.csv' ) );
r15_stale( R218_FOUR );
r10_refresh( R218_FOUR );
$after = array_map( $requests, array( 's4-k.csv', 's4-c.csv', 's4-o.csv', 's4-s.csv' ) );
r10_check( array( 1, 1, 1, 1 ) === array_map( static fn ( int $a, int $b ): int => $a - $b, $after, $before ) && 20 === $rows( R218_FOUR ), 'raspored kataloga: preuzeti svi izvori, 20 redaka', wp_json_encode( array( $before, $after ) ) );

// --- 3. Rename: ids, fields and mappings stay; nothing is asked of the supplier. ---
$sent_before = count( $GLOBALS['r218_sent'] );
$token       = (string) Connections::find( R218_FOUR )['check_token'];
$mapped      = $settings( R218_FOUR )['fields'] ?? null;
$answer      = $resend(
	R218_FOUR,
	static function ( array $row ): array {
		$row['name'] = 'Novo ' . $row['name'];

		return $row;
	}
);
$renamed = Custom_Sources::of( $creds( R218_FOUR ) );
r10_check(
	! isset( $answer['error'] ) && $ids === array_column( $renamed, 'id' ) && 'Novo Opisi' === $renamed[2]['name'] && $sent_before === count( $GLOBALS['r218_sent'] )
	&& $token === (string) Connections::find( R218_FOUR )['check_token'] && 'connected' === (string) Connections::find( R218_FOUR )['status'] && $mapped === ( $settings( R218_FOUR )['fields'] ?? null ),
	'preimenovanje: isti id-evi, mapiranje nepromijenjeno, bez nove provjere i zahtjeva dobavljaču',
	wp_json_encode( array( $answer['error'] ?? null, array_column( $renamed, 'name' ), count( $GLOBALS['r218_sent'] ) - $sent_before ) )
);
r10_check( 'cij' === Custom_Sources::flat( $creds( R218_FOUR ), $renamed[1] )['token'] && 'kat' === Custom_Sources::flat( $creds( R218_FOUR ), $renamed[2] )['token'], 'preimenovanje bez ključeva u obrascu: spremljeni ključevi ostaju uz svoj izvor', '' );

// --- 4. One source unavailable: its fields unknown (kept), the others work. ---
$text_rows( 'Novi opis' );
$price_rows( 200 );
r10_status( 's4-o.csv', 500 );
r15_stale( R218_FOUR );
r10_refresh( R218_FOUR );
r10_sync( R218_FOUR );
wp_cache_flush();
$first  = wc_get_product( $links['SR-00001'] );
$unread = Gaps::unread_of( r10_id( R218_FOUR ) );
r10_check( in_array( $oid, $unread, true ) && 701.0 === $hub_price( R218_FOUR, 'SR-00001' ) && str_contains( (string) $first->get_description(), 'Opis 1' ) && ! str_contains( (string) $first->get_description(), 'Novi' ) && $links === r15_links( R218_FOUR ), 'nedostupni Opisi: opis ostaje zadnji poznat (nije prazan), cijena iz Cjenika se upisuje', wp_json_encode( array( $unread, $first->get_regular_price(), $first->get_description() ) ) );
r10_check( str_contains( Gaps::unread_message( R218_FOUR ), 'Novo Opisi' ), 'obavijest navodi izvor njegovim nazivom', Gaps::unread_message( R218_FOUR ) );
r10_status( 's4-o.csv', 0 );
r15_stale( R218_FOUR );
r10_refresh( R218_FOUR );
r10_sync( R218_FOUR );
wp_cache_flush();
$first = wc_get_product( $links['SR-00001'] );
r10_check( array() === Gaps::unread_of( r10_id( R218_FOUR ) ) && str_contains( (string) $first->get_description(), 'Novi opis 1' ), 'izvor ponovno dostupan: pročitan, novi opis upisan', wp_json_encode( array( Gaps::unread_of( r10_id( R218_FOUR ) ), $first->get_description() ) ) );

// --- 5. A connection saved before 2.1.8 (catalog + price list): the list, without a check or a save. ---
r10_csv( 'sl-k.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield r10_row( 'SL', $i );
	}
} )() );
r10_csv( 'sl-c.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'sifra'  => sprintf( 'SL-%05d', $i ),
			'zaliha' => (string) ( 30 + $i ),
		);
	}
} )() );
r10_connect( R218_OLD, 'R218 stari', 'sl-k.csv', 'sl-c.csv', array( 'Odabrano' ) );
$cycle = static function (): void {
	r15_stale( R218_OLD );
	r10_refresh( R218_OLD );
	Queue::push( 'catalog_offers', array( 'connection' => r10_id( R218_OLD ) ) );
	r10_jobs();
	r10_sync( R218_OLD );
};
$cycle();
$old       = $creds( R218_OLD );
$legacy    = Custom_Sources::of( $old );
$rows_old  = $rows_all( R218_OLD );
$shop_old  = r10_shop( R218_OLD );
$links_old = r15_links( R218_OLD );
$set_old   = $settings( R218_OLD );
r10_check( ! isset( $old['sources'] ) && array( 'katalog', 'cjenik' ) === array_column( $legacy, 'id' ) && 'katalog' === $legacy[1]['same'] && r10_url( 'sl-c.csv' ) === $legacy[1]['url'] && 20 === count( $links_old ), 'veza prije 2.1.8: čita se kao Katalog + Cijene i zalihe (isti pristupni podaci)', wp_json_encode( array_column( $legacy, 'id' ) ) );
$sent_before = count( $GLOBALS['r218_sent'] );
$answer      = $resend( R218_OLD, static fn ( array $row ): array => $row );
$moved       = $creds( R218_OLD );
r10_check(
	! isset( $answer['error'] ) && Custom_Sources::listed( $moved ) && array( 'katalog', 'cjenik' ) === array_column( Custom_Sources::of( $moved ), 'id' ) && $sent_before === count( $GLOBALS['r218_sent'] )
	&& $set_old === $settings( R218_OLD ) && (string) ( $old['probe'] ?? '' ) === (string) ( $moved['probe'] ?? '' ) && ( $old['map'] ?? null ) === ( $moved['map'] ?? null ),
	'migracija na popis izvora: id-evi katalog/cjenik, mapiranje, ključ spajanja i postavke nepromijenjeni, bez zahtjeva',
	wp_json_encode( array( $answer['error'] ?? null, count( $GLOBALS['r218_sent'] ) - $sent_before, Custom_Sources::listed( $moved ), $set_old === $settings( R218_OLD ), (string) ( $old['probe'] ?? '' ) === (string) ( $moved['probe'] ?? '' ), ( $old['map'] ?? null ) === ( $moved['map'] ?? null ) ) )
);
$cycle();
$rows_new = $rows_all( R218_OLD );
r10_check( $rows_old === $rows_new && $shop_old === r10_shop( R218_OLD ) && $links_old === r15_links( R218_OLD ), 'nakon migracije: katalog, proizvodi, cijene i zalihe isti (osvježavanje kataloga i cijena)', wp_json_encode( array( array_slice( $rows_old, 0, 1 ), array_slice( $rows_new, 0, 1 ) ) ) );

// --- 6. A source added to a saved supplier: a new check, the same products and catalog rows. ---
r10_csv( 'sl-e.csv', ( static function () {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'sifra' => sprintf( 'SL-%05d', $i ),
			'boja'  => 'plava',
		);
	}
} )() );
$list   = Custom_Sources::view( $creds( R218_OLD ), array() );
$list[] = array( 'name' => 'Boje', 'same' => 'katalog', 'url' => r10_url( 'sl-e.csv' ) );
$answer = r10_call( 'POST', '/v1/connections', array( 'supplier' => R218_OLD, 'credentials' => array( 'label' => 'R218 stari', 'mode' => 'link', 'sources' => (string) wp_json_encode( $list ) ) ) );
r10_jobs();
r10_sync( R218_OLD );
$after = Custom_Sources::of( $creds( R218_OLD ) );
r10_check( ! isset( $answer['error'] ) && 3 === count( $after ) && 'connected' === (string) Connections::find( R218_OLD )['status'] && 20 === $rows( R218_OLD ) && $links_old === r15_links( R218_OLD ) && 20 === $products( R218_OLD ) && $set_old['fields'] === ( $settings( R218_OLD )['fields'] ?? null ), 'novi izvor uz spremljenog dobavljača: ista 20 proizvoda i redaka, mapiranje ostaje', wp_json_encode( array( $answer['error'] ?? null, count( $after ), $rows( R218_OLD ), count( r15_links( R218_OLD ) ) ) ) );

r10_summary();
