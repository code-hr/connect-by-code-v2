<?php
/**
 * 2.1.8 phase C: joining the records of an own supplier's sources, in the isolated WordPress of
 * korak-r217a.sh (R217_ONLY_JOINS). One supplier with six sources joined by differently named keys (codes
 * with leading zeros, a decoy without them, a category id that must not win); a source that joins two ways
 * (no key chosen until the shop picks one); five photos and three specifications per product from rows of
 * their sources; values that disagree (not written, the shop keeps its own); one source checked again alone
 * and a changed address downloading only that source; a source and the main catalog lost and back.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Api\Connections as Connection_Api;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Import\Import;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

require dirname( __DIR__ ) . '/r15/lib.php';

r10_feeds();

$GLOBALS['r219_sent'] = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$GLOBALS['r219_sent'][] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		return $pre;
	},
	5,
	3
);

$r219_rules                  = (array) get_option( 'cbc_settings', array() );
$r219_rules['skip_no_image'] = false;
$r219_rules['skip_no_stock'] = false;
update_option( 'cbc_settings', $r219_rules );
Settings::reread();

const R219 = 'c0000219a';

$code     = static fn ( int $i ): string => sprintf( '%06d', 100 + $i );
$count    = static fn ( string $file ): int => count( array_keys( $GLOBALS['r219_sent'], $file, true ) );
$counts   = static fn (): array => array_map( $count, array( 'j-k.csv', 'j-c.csv', 'j-z.csv', 'j-f.csv', 'j-s.csv', 'j-x.csv', 'j-a.csv', 'j-z2.csv' ) );
$creds    = static fn (): array => Connections::credentials( (array) Connections::find( R219 ) );
$probe    = static fn (): array => (array) json_decode( (string) ( Connections::credentials( (array) Connections::find( R219 ) )['probe'] ?? '' ), true );
$settings = static fn (): array => (array) json_decode( (string) Connections::find( R219 )['settings'], true );
$row      = static fn ( string $sku ): array => (array) Db::row( 'SELECT * FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( R219 ), $sku ) );
$content  = static fn ( string $sku ): array => (array) json_decode( (string) ( Db::value( 'SELECT content FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( R219 ), $sku ) ) ?? '' ), true );
$skus     = static fn (): array => array_map( 'strval', array_column( Db::lists( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? ORDER BY sku', array( r10_id( R219 ) ) ), 0 ) );
$products = static function (): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_origin' AND meta_value LIKE %s", $wpdb->esc_like( R219 . '|' ) . '%' ) );
};
$product  = static function ( string $sku ) {
	wp_cache_flush();

	return wc_get_product( r15_links( R219 )[ $sku ] ?? 0 );
};
$resend   = static function ( callable $change ) use ( $creds ): array {
	$list = array();

	foreach ( Custom_Sources::view( $creds(), array() ) as $view ) {
		$list[] = $change( array_intersect_key( $view, array_flip( array( 'id', 'name', 'mode', 'url', 'url_kept', 'auth', 'same', 'every', 'join_main', 'join_own' ) ) ) );
	}

	$answer = r10_call( 'POST', '/v1/connections', array( 'supplier' => R219, 'credentials' => array( 'label' => 'R219', 'mode' => 'link', 'sources' => (string) wp_json_encode( $list ) ) ) );
	r10_jobs();

	return $answer;
};

$catalog = static function () use ( $code ): void {
	r10_csv( 'j-k.csv', ( static function () use ( $code ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'ProductCode' => $code( $i ),
				'Naziv'       => 'Artikl ' . $i,
				'Grupa'       => 'Odabrano',
				'CategoryID'  => (string) ( 1 + $i % 3 ),
			);
		}
	} )() );
};
$prices  = static function ( int $add = 0, bool $clash = false ) use ( $code ): void {
	r10_csv( 'j-c.csv', ( static function () use ( $code, $add, $clash ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'ID'        => (string) $i,
				'ArticleID' => $code( $i ),
				'Cijena'    => number_format( 100 + $i + $add, 2, '.', '' ),
			);
		}

		// The same number without its leading zeros is another code.
		yield array(
			'ID'        => '99',
			'ArticleID' => '101',
			'Cijena'    => '9999.00',
		);

		if ( $clash ) {
			yield array(
				'ID'        => '98',
				'ArticleID' => $code( 2 ),
				'Cijena'    => '777.00',
			);
		}
	} )() );
};
$stock   = static function ( string $file = 'j-z.csv', int $add = 0 ) use ( $code ): void {
	r10_csv( $file, ( static function () use ( $code, $add ) {
		for ( $i = 1; $i <= 20; $i++ ) {
			yield array(
				'SKU'    => $code( $i ),
				'Zaliha' => (string) ( 10 + $i + $add ),
			);
		}
	} )() );
};
$catalog();
$prices();
$stock();
r10_csv( 'j-f.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 20; $i++ ) {
		for ( $n = 1; $n <= ( 1 === $i ? 5 : 1 ); $n++ ) {
			yield array(
				'ProductID' => $code( $i ),
				'Url'       => 'https://' . R10_HOST . '/foto/' . $code( $i ) . '-' . $n . '.jpg',
			);
		}
	}
} )() );
r10_csv( 'j-s.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 20; $i++ ) {
		foreach ( array( 'Boja' => 'Crna', 'Masa' => $i . ' kg', 'Jamstvo' => '24 mj' ) as $name => $value ) {
			yield array(
				'ItemCode' => $code( $i ),
				'Name'     => $name,
				'Value'    => $value,
			);
		}
	}
} )() );
r10_csv( 'j-x.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'Ref'  => $code( $i ),
			'Opis' => 'Opis ' . $i,
			'Boja' => 'plava',
		);
	}
} )() );
r10_csv( 'j-a.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'Code'  => $code( $i ),
			'Ident' => $code( $i ),
			'Masa'  => (string) $i,
		);
	}
} )() );

// --- 1. Six sources, each joined by its own key. ---
$answer = r10_call(
	'POST',
	'/v1/connections',
	array(
		'supplier'    => R219,
		'credentials' => array(
			'label'   => 'R219',
			'mode'    => 'link',
			'sources' => (string) wp_json_encode(
				array(
					array( 'name' => 'Katalog', 'mode' => 'link', 'auth' => 'none', 'url' => r10_url( 'j-k.csv' ) ),
					array( 'name' => 'Cijene', 'same' => '#0', 'url' => r10_url( 'j-c.csv' ), 'every' => 'offers' ),
					array( 'name' => 'Zalihe', 'same' => '#0', 'url' => r10_url( 'j-z.csv' ), 'every' => 'offers' ),
					array( 'name' => 'Fotografije', 'same' => '#0', 'url' => r10_url( 'j-f.csv' ), 'every' => 'catalog' ),
					array( 'name' => 'Specifikacije', 'same' => '#0', 'url' => r10_url( 'j-s.csv' ), 'every' => 'catalog' ),
					array( 'name' => 'Dodatno', 'same' => '#0', 'url' => r10_url( 'j-x.csv' ), 'every' => 'catalog' ),
					array( 'name' => 'Dvojbeni', 'same' => '#0', 'url' => r10_url( 'j-a.csv' ), 'every' => 'catalog' ),
				)
			),
		),
	)
);
r10_jobs();
[ , $cid, $zid, $fid, $sid, $xid, $aid ] = array_column( Custom_Sources::of( $creds() ), 'id' );
$state = $probe();
r10_check(
	! isset( $answer['error'] ) && 'connected' === (string) Connections::find( R219 )['status']
	&& array( 'catalog' => 'productcode', 'offers' => 'articleid' ) === ( $state['joins'][ $cid ] ?? null )
	&& array( 'catalog' => 'productcode', 'offers' => 'sku' ) === ( $state['joins'][ $zid ] ?? null )
	&& array( 'catalog' => 'productcode', 'offers' => 'productid' ) === ( $state['joins'][ $fid ] ?? null )
	&& array( 'catalog' => 'productcode', 'offers' => 'itemcode' ) === ( $state['joins'][ $sid ] ?? null )
	&& array( 'catalog' => 'productcode', 'offers' => 'ref' ) === ( $state['joins'][ $xid ] ?? null ),
	'različiti ključevi: ProductCode = ArticleID / SKU / ProductID / ItemCode / Ref (prema vrijednostima, ne CategoryID ni ID)',
	wp_json_encode( array( $answer['error'] ?? null, $state['joins'] ?? null ) )
);
$amb = (array) ( $state['sources'][ $aid ] ?? array() );
r10_check(
	! empty( $amb['read'] ) && empty( $amb['joined'] ) && ! empty( $amb['ambiguous'] ) && count( (array) ( $amb['options'] ?? array() ) ) >= 2 && ! isset( $state['joins'][ $aid ] ) && in_array( $aid, Gaps::unread_of( r10_id( R219 ) ), true ),
	'izvor koji se povezuje na dva načina (Code, Ident): bez automatskog ključa, prijedlozi prikazani, polja nepoznata',
	wp_json_encode( array( $amb, Gaps::unread_of( r10_id( R219 ) ) ) )
);
r10_check( 'ProductCode' === (string) ( $state['sources']['katalog']['keys']['productcode'] ?? '' ) && 'ArticleID' === (string) ( $state['sources'][ $cid ]['keys']['articleid'] ?? '' ), 'ključevi izvora pod izvornim nazivima (za odabir u sučelju)', wp_json_encode( array( $state['sources']['katalog']['keys'] ?? null ) ) );
r10_check( 20 === count( $skus() ) && 0 === $products(), 'priprema: 20 redaka (privremene šifre do prvog spremanja), nijedan proizvod', wp_json_encode( array( array_slice( $skus(), 0, 2 ), $products() ) ) );

// The shop picks the keys of the ambiguous source: the catalog is built again from the files.
$sent   = $counts();
$answer = $resend(
	static function ( array $source ) use ( $aid ): array {
		if ( $aid === $source['id'] ) {
			$source['join_main'] = 'ProductCode';
			$source['join_own']  = 'Code';
		}

		return $source;
	}
);
$amb = (array) ( $probe()['sources'][ $aid ] ?? array() );
r10_check(
	! isset( $answer['error'] ) && $sent === $counts() && ! in_array( $aid, Gaps::unread_of( r10_id( R219 ) ), true ) && in_array( '1', array_map( static fn ( $json ): string => (string) ( ( json_decode( (string) $json, true ) ?: array() )[ Source_Fields::id( $aid, 'Masa' ) ] ?? '' ), array_column( Db::lists( 'SELECT content FROM {catalog_products} WHERE connection_id = ?', array( r10_id( R219 ) ) ), 0 ) ), true ) && ! empty( $amb['joined'] ),
	'odabrani ključevi: izvor povezan, katalog složen iz spremljenih datoteka (bez zahtjeva dobavljaču)',
	wp_json_encode( array( $answer['error'] ?? null, array_map( static fn ( int $a, int $b ): int => $a - $b, $counts(), $sent ), Gaps::unread_of( r10_id( R219 ) ), $amb ) )
);

// --- 2. Save, import: one price and stock row each, photos and specifications from several rows. ---
r10_call( 'POST', '/v1/connections/' . R219 . '/keys', array( 'category' => 'grupa' ) );
r10_jobs();
$fields = array(
	'productcode'                      => 'sku',
	'naziv'                            => 'name',
	Source_Fields::id( $cid, 'Cijena' ) => 'regular_price',
	Source_Fields::id( $zid, 'Zaliha' ) => 'stock_quantity',
	Source_Fields::id( $fid, 'Url' )    => 'gallery',
	Source_Fields::id( $sid, 'Value' )  => 'specifications',
	Source_Fields::id( $xid, 'Opis' )   => 'description',
	Source_Fields::id( $xid, 'Boja' )   => 'tags',
);
$categories = array();

foreach ( (array) ( r10_call( 'GET', '/v1/connections/' . R219 . '/catalog' )['categories'] ?? array() ) as $node ) {
	if ( is_array( $node ) && 'Odabrano' === (string) ( $node[2] ?? '' ) ) {
		$categories[] = (string) $node[0];
	}
}

$answer = r10_call( 'POST', '/v1/connections/' . R219 . '/settings', array( 'categories' => $categories, 'fields' => $fields, 'intake' => Settings::intake() ) );
r10_jobs();
Sources::save( R219, array( 'label' => R219, 'logo' => '', 'connection' => 'connected', 'products' => 0, 'categories' => count( $categories ), 'catalog_categories' => count( $categories ), 'saved_at' => time(), 'import_quantity' => true ) );
Import::start( R219 );
r10_imports();
$links = r15_links( R219 );
$first = $product( $code( 1 ) );
r10_check( ! isset( $answer['error'] ) && 20 === count( $links ) && 20 === $products() && array_map( $code, range( 1, 20 ) ) === $skus(), 'uvoz: 20 proizvoda, šifre s vodećim nulama, bez duplikata', wp_json_encode( array( $answer['error'] ?? null, count( $links ), $products() ) ) );
r10_check( $first && 101.0 === (float) $row( $code( 1 ) )['price'] && 11 === (int) $first->get_stock_quantity() && str_contains( (string) $first->get_description(), 'Opis 1' ), 'jedan redak cijene i zalihe: cijena 101 (ne 9999 iz šifre bez nula), zaliha 11, opis', wp_json_encode( array( $row( $code( 1 ) )['price'] ?? null, $first ? $first->get_stock_quantity() : null ) ) );

Feed::forget_keeps();
$item    = Feed::items( r10_id( R219 ), $settings(), array( $code( 1 ) ) )[0] ?? array();
$photos  = array_map( static fn ( array $entry ): string => basename( (string) ( $entry['url'] ?? '' ) ), (array) ( $item['images'] ?? array() ) );
$specs   = json_decode( (string) ( $row( $code( 1 ) )['specs'] ?? '' ), true );
$names   = is_array( $specs ) ? array_map( static fn ( $pair ): string => (string) ( $pair[1] ?? '' ), $specs ) : array();
r10_check( array( '000101-1.jpg', '000101-2.jpg', '000101-3.jpg', '000101-4.jpg', '000101-5.jpg' ) === $photos, 'pet redaka fotografija istog ProductID-a: svih pet u galeriji, redom', wp_json_encode( $photos ) );
r10_check( 5 === count( array_filter( (array) ( $item['images'] ?? array() ), static fn ( array $entry ): bool => ! empty( $entry['gallery'] ) ) ), 'samo „Galerija proizvoda”: svih pet su galerija, nijedna nije glavna fotografija', wp_json_encode( $item['images'] ?? null ) );
$both  = $settings();
$both['fields'][ Source_Fields::id( $fid, 'Url' ) ] = array( 'image', 'gallery' );
$item2 = Feed::items( r10_id( R219 ), $both, array( $code( 1 ) ) )[0] ?? array();
$main  = array_values( array_filter( (array) ( $item2['images'] ?? array() ), static fn ( array $entry ): bool => empty( $entry['gallery'] ) ) );
$gal   = array_values( array_filter( (array) ( $item2['images'] ?? array() ), static fn ( array $entry ): bool => ! empty( $entry['gallery'] ) ) );
r10_check( 1 === count( $main ) && '000101-1.jpg' === basename( (string) $main[0]['url'] ) && 4 === count( $gal ), '„Slika proizvoda” + „Galerija proizvoda” istog polja: samo prva je glavna, ostale četiri galerija (bez ponavljanja glavne)', wp_json_encode( $item2['images'] ?? null ) );
$cat_of = Closure::bind(
	static function ( array $row, string $sku ): string {
		$was            = self::$building;
		self::$building = r10_id( R219 );
		$tree           = array();
		$out            = self::category( $row, array( 'category' => 'grupa' ), $tree, $sku );
		self::$building = $was;

		return $out;
	},
	null,
	Custom_Catalog::class
);
$kept   = (string) Db::value( 'SELECT category_id FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( r10_id( R219 ), $code( 1 ) ) );
r10_check( ConnectByCode\Hub\Catalog\Store::SPLIT_CATEGORY === $cat_of( array( 'grupa' => array( 'A', 'B' ) ), 'NOVI-1' ) && $kept === $cat_of( array( 'grupa' => array( 'A', 'B' ) ), $code( 1 ) ) && '' !== $kept, 'kategorija u sukobu: novi proizvod dobiva oznaku izvan svakog odabira (filtar kategorija se ne zaobilazi), postojeći zadržava svoju', wp_json_encode( array( $cat_of( array( 'grupa' => array( 'A', 'B' ) ), 'NOVI-1' ), $kept ) ) );
r10_check( array( 'Boja', 'Masa', 'Jamstvo' ) === $names, 'tri retka specifikacija: tri specifikacije (naziv i vrijednost iz svakog retka)', wp_json_encode( $specs ) );

// --- 3. Values that disagree: the price of one product in two rows, the description in two rows. ---
$before = $product( $code( 2 ) );
$was    = array( (string) $before->get_regular_price(), (string) $before->get_description() );
$prices( 0, true );
r10_csv( 'j-x.csv', ( static function () use ( $code ) {
	for ( $i = 1; $i <= 20; $i++ ) {
		yield array(
			'Ref'  => $code( $i ),
			'Opis' => 'Opis ' . $i,
			'Boja' => 'plava',
		);
	}

	yield array(
		'Ref'  => $code( 2 ),
		'Opis' => 'Drugi opis',
		'Boja' => 'crvena',
	);
} )() );
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
$after = $product( $code( 2 ) );
$many  = (array) ( $content( $code( 2 ) )['cbc_many'] ?? array() );
$tags  = wp_get_post_terms( $after->get_id(), 'product_tag', array( 'fields' => 'names' ) );
sort( $tags );
r10_check(
	null === $row( $code( 2 ) )['price'] && $was[0] === (string) $after->get_regular_price() && in_array( Source_Fields::id( $cid, 'Cijena' ), $many, true ),
	'dvije različite cijene za isti proizvod: nijedna se ne upisuje, trgovina zadržava svoju',
	wp_json_encode( array( $row( $code( 2 ) )['price'] ?? 'x', $was[0], $after->get_regular_price(), $many ) )
);
r10_check( $was[1] === (string) $after->get_description() && array( 'crvena', 'plava' ) === $tags, 'dva opisa: opis ostaje dosadašnji; oznake (više vrijednosti) primaju oba', wp_json_encode( array( $after->get_description(), $tags ) ) );
$split = (array) get_option( Custom_Catalog::SPLIT . r10_id( R219 ), array() );
$shown = r10_call( 'GET', '/v1/connections/' . R219 . '/catalog' )['split']['fields'] ?? array();
r10_check( 1 === (int) ( $split[ Source_Fields::id( $xid, 'Opis' ) ] ?? 0 ) && in_array( Source_Fields::id( $cid, 'Cijena' ), array_column( (array) $shown, 'key' ), true ), 'kartica Polja dobiva popis polja s proturječnim vrijednostima (za obavijest)', wp_json_encode( array( $split, $shown ) ) );
$prices();
$other = $product( $code( 3 ) );
r10_check( 103.0 === (float) $row( $code( 3 ) )['price'] && $links === r15_links( R219 ), 'ostali proizvodi: cijene normalno, isti proizvodi', wp_json_encode( array( $row( $code( 3 ) )['price'] ?? null ) ) );

// --- 4. One source checked again alone; a new address of one source downloads only it. ---
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
$stock( 'j-z.csv', 5 );
$sent  = $counts();
$shop  = r10_shop( R219 );
Connection_Api::check_source( R219, $zid );
$asked = (array) ( $probe()['sources'][ $zid ] ?? array() );
r10_jobs();
$delta = array_map( static fn ( int $a, int $b ): int => $a - $b, $counts(), $sent );
$state = (array) ( $probe()['sources'][ $zid ] ?? array() );
r10_check( ! empty( $asked['checking'] ) && array( 0, 0, 1, 0, 0, 0, 0, 0 ) === $delta && empty( $state['checking'] ) && 20 === (int) ( $state['count'] ?? 0 ) && ! empty( $state['joined'] ), 'provjera jednog izvora: preuzeta samo Zalihe, stanje izvora osvježeno', wp_json_encode( array( $asked, $delta, $state ) ) );
r10_check( $shop === r10_shop( R219 ) && 16 === (int) $content( $code( 1 ) )[ Source_Fields::id( $zid, 'Zaliha' ) ], 'provjera sama ne mijenja proizvode u WooCommerceu; katalog ima nove podatke', wp_json_encode( array( $content( $code( 1 ) )[ Source_Fields::id( $zid, 'Zaliha' ) ] ?? null ) ) );
r10_sync( R219 );
r10_check( 16 === (int) $product( $code( 1 ) )->get_stock_quantity(), 'redovna sinkronizacija zatim upisuje novu zalihu', (string) $product( $code( 1 ) )->get_stock_quantity() );

$stock( 'j-z2.csv', 7 );
$sent   = $counts();
$token  = (string) Connections::find( R219 )['check_token'];
$answer = $resend(
	static function ( array $source ) use ( $zid ): array {
		if ( $zid === $source['id'] ) {
			$source['url'] = r10_url( 'j-z2.csv' );
		}

		return $source;
	}
);
$delta  = array_map( static fn ( int $a, int $b ): int => $a - $b, $counts(), $sent );
r10_check( ! isset( $answer['error'] ) && array( 0, 0, 0, 0, 0, 0, 0, 1 ) === $delta && $token === (string) Connections::find( R219 )['check_token'] && 'connected' === (string) Connections::find( R219 )['status'] && 18 === (int) $content( $code( 1 ) )[ Source_Fields::id( $zid, 'Zaliha' ) ], 'nova adresa jednog izvora: preuzet samo taj izvor, ostali ponovno korišteni, veza ostaje povezana', wp_json_encode( array( $answer['error'] ?? null, $delta ) ) );

// --- 5. A source lost and back; the main catalog lost. ---
r10_sync( R219 );
$kept = (int) $product( $code( 1 ) )->get_stock_quantity();
$stock( 'j-z2.csv', 30 );
r10_status( 'j-z2.csv', 500 );
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
$lost = Gaps::unread_of( r10_id( R219 ) );
r10_check( in_array( $zid, $lost, true ) && $kept === (int) $product( $code( 1 ) )->get_stock_quantity() && 101.0 === (float) $row( $code( 1 ) )['price'], 'nedostupne Zalihe: zaliha ostaje zadnja poznata (nije 0), cijene iz drugog izvora rade', wp_json_encode( array( $lost, $kept, $product( $code( 1 ) )->get_stock_quantity() ) ) );
$sent = $counts();
Custom_Catalog::reuse( r10_id( R219 ) );
r10_refresh( R219 );
r10_sync( R219 );
r10_check( $sent === $counts() && in_array( $zid, Gaps::unread_of( r10_id( R219 ) ), true ) && $kept === (int) $product( $code( 1 ) )->get_stock_quantity() && ! isset( $content( $code( 1 ) )[ Source_Fields::id( $zid, 'Zaliha' ) ] ), 'lokalno slaganje bez datoteke izvora: bez zahtjeva, zaliha i dalje nepoznata (ne 0, ne prazna)', wp_json_encode( array( array_map( static fn ( int $a, int $b ): int => $a - $b, $counts(), $sent ), $product( $code( 1 ) )->get_stock_quantity() ) ) );
r10_status( 'j-z2.csv', 0 );
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
r10_check( ! in_array( $zid, Gaps::unread_of( r10_id( R219 ) ), true ) && 41 === (int) $product( $code( 1 ) )->get_stock_quantity(), 'izvor ponovno dostupan: nova zaliha upisana', (string) $product( $code( 1 ) )->get_stock_quantity() );

$active = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r10_id( R219 ) ) );
$shop   = r10_shop( R219 );
r10_status( 'j-k.csv', 500 );
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
r10_check( 20 === $active && 20 === (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1', array( r10_id( R219 ) ) ) && $shop === r10_shop( R219 ) && $links === r15_links( R219 ), 'nedostupan glavni katalog: nijedan proizvod nije nestao, trgovina nepromijenjena', wp_json_encode( r10_shop( R219 ) ) );
r10_status( 'j-k.csv', 0 );
r15_stale( R219 );
r10_refresh( R219 );
r10_sync( R219 );
r10_check( $links === r15_links( R219 ) && 20 === $products() && array_map( $code, range( 1, 20 ) ) === $skus(), 'identitet: isti proizvodi i šifre kroz sve promjene izvora i ključeva', wp_json_encode( array( count( r15_links( R219 ) ), $products() ) ) );

r10_summary();
