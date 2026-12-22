<?php
/**
 * R04e in the sandbox (korak-r04.sh): the registry of WooCommerce destinations. Run three times, each its
 * own process: "business" (every right, ACF and YITH Brands on), "pro" (no ACF, meta or taxonomy right)
 * and "off" (Business, ACF switched off). The site language is Croatian (the shop's translations).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Targets;

require __DIR__ . '/lib.php';
require __DIR__ . '/../p2/local-env.php';

$r04e_mode = (string) ( $args[0] ?? 'business' );

cbc_p2_license( 'pro' === $r04e_mode ? 'pro' : 'business' );
r04_feeds();

const R04E_A = 'c0000e401'; // Main photo and gallery from separate fields, ACF, YITH, meta.
const R04E_B = 'c0000e402'; // The old combined "Slike" (images) of one field.
const R04E_C = 'c0000e403'; // Every photo destination at once: Slika, Slike and two gallery fields.

/** Catalog rows of the R04e suppliers; $round changes names, notes and brands. */
function r04e_feed( int $round, string $prefix = 'E4', string $file = 'e4.csv' ): void {
	wp_mkdir_p( R04_FEEDS );
	$rows = array();

	for ( $i = 1; $i <= 3; $i++ ) {
		$rows[] = array_merge(
			r04_row( $prefix, $i ),
			array(
			'naziv'    => 'Proizvod ' . $prefix . ' ' . $i . ' r' . $round,
			'slika'    => "https://img.cbc-r04.invalid/main-{$i}.jpg https://img.cbc-r04.invalid/main-{$i}-b.jpg",
			'galerija' => "https://img.cbc-r04.invalid/gal-{$i}-1.jpg|https://img.cbc-r04.invalid/gal-{$i}-2.jpg|https://img.cbc-r04.invalid/main-{$i}.jpg",
			'foto'     => "https://img.cbc-r04.invalid/foto-{$i}-1.jpg https://img.cbc-r04.invalid/foto-{$i}-2.jpg",
				'galerija2' => "https://img.cbc-r04.invalid/gal-{$i}-2.jpg https://img.cbc-r04.invalid/extra-{$i}.jpg https://img.cbc-r04.invalid/foto-{$i}-2.jpg",
			'napomena' => 'Napomena ' . $i . ' r' . $round,
			'snaga'    => '12,5',
			'marka'    => 'Marka R' . $round,
			'biljeska' => 'Bilješka ' . $i . ' r' . $round,
			)
		);
	}

	r04_csv( $file, $rows );
}

/** The shop's product of a test SKU. */
function r04e_product( string $sku ): ?WC_Product {
	$product = wc_get_product( wc_get_product_id_by_sku( $sku ) );

	return $product instanceof WC_Product ? $product : null;
}

/** @return list<string> */
function r04e_terms( int $id, string $taxonomy ): array {
	return array_values( (array) wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'names' ) ) );
}

$all = Targets::all();

if ( 'business' === $r04e_mode ) {
	// --- The registry: standard destinations, translated names, groups, no internal fields. --------
	$standard = array( 'name', 'description', 'short_description', 'brand', 'tags', 'featured', 'regular_price', 'selling_price', 'sale_price', 'tax_status', 'tax_class', 'virtual', 'sku', 'global_unique_id', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount', 'sold_individually', 'weight', 'length', 'width', 'height', 'shipping_class', 'image', 'gallery', 'images', 'specifications', 'purchase_note', 'menu_order', 'reviews_allowed' );
	$missing  = array_diff( $standard, array_keys( $all ) );
	r04_check( array() === $missing, 'standardna WooCommerce odredišta su u registru', array() === $missing ? count( $standard ) . ' odredišta' : 'nedostaje ' . implode( ', ', $missing ) );

	$internal = array( 'id', 'price', 'stock', 'date_on_sale_from', 'date_on_sale_to', 'total_sales', 'average_rating', 'rating_count', 'review_count', 'product_version', 'status', 'catalog_visibility', 'manage_stock', 'categories', 'category_ids', 'slug', 'type', 'permalink', 'date_created', 'parent_id', 'downloads', 'upsell_ids', 'cross_sell_ids' );
	$present  = array_intersect( $internal, array_keys( $all ) );
	r04_check( array() === $present, 'interna, izračunata i polja koja vodi Connect nisu odredišta', implode( ', ', $present ) );

	$labels = array(
		'regular_price'  => 'Nabavna cijena',
		'selling_price'  => 'Prodajna cijena',
		'sale_price'     => 'Akcijska cijena',
		'image'          => 'Slika proizvoda',
		'gallery'        => 'Galerija proizvoda',
		'images'         => 'Slike',
		'specifications' => 'Atributi iz specifikacija',
		'weight'         => 'Težina (' . get_option( 'woocommerce_weight_unit' ) . ')',
	);
	$wrong  = array();

	foreach ( $labels as $id => $label ) {
		if ( ( $all[ $id ]['label'] ?? '' ) !== $label ) {
			$wrong[] = $id . '=' . ( $all[ $id ]['label'] ?? '-' );
		}
	}

	$raw = array_keys( array_filter( $all, static fn ( array $target, string $id ): bool => $target['label'] === $id, ARRAY_FILTER_USE_BOTH ) );
	r04_check( array() === $wrong && array() === $raw, 'prevedeni nazivi WooCommercea i nazivi Connecta (nijedan interni ključ kao naziv)', implode( '; ', array_merge( $wrong, $raw ) ) );

	$groups = array(
		'name'           => 'Polja proizvoda',
		'regular_price'  => 'Polja proizvoda',
		'selling_price'  => 'Polja proizvoda',
		'sale_price'     => 'Polja proizvoda',
		'weight'         => 'Polja proizvoda',
		'gallery'        => 'Polja proizvoda',
		'menu_order'     => 'Polja proizvoda',
		'specifications' => 'Atributi',
	);
	$wrong  = array();

	foreach ( $groups as $id => $group ) {
		if ( ( $all[ $id ]['group'] ?? '' ) !== $group ) {
			$wrong[] = $id . '=' . ( $all[ $id ]['group'] ?? '-' );
		}
	}

	r04_check( array() === $wrong, 'standardna polja WooCommercea u skupini „Polja proizvoda”, specifikacije u „Atributi”', implode( '; ', $wrong ) );
	r04_check( ! in_array( $all['brand']['label'] ?? 'brand', array( 'brand', '' ), true ), 'brend pod nazivom taksonomije WooCommercea (jednina)', (string) ( $all['brand']['label'] ?? '-' ) );

	// A suggestion is one destination or a list (a picture list: main photo and gallery, R08b).
	$suggest = array_filter( array_merge( ...array_map( static fn ( $target ): array => (array) $target, array_column( ( new ReflectionClassConstant( ConnectByCode\Hub\Catalog\Fields::class, 'ALL' ) )->getValue(), 1 ) ) ) );
	$lost    = array_diff( $suggest, array_keys( $all ) );
	r04_check( array() === $lost, 'svaki prijedlog Quick Connecta i vlastitog dobavljača je odredište registra', implode( ', ', $lost ) );

	// --- Dynamic attributes and taxonomies, ACF, meta. ------------------------------------------------
	if ( ! taxonomy_exists( 'pa_boja' ) ) {
		wc_create_attribute( array( 'name' => 'Boja', 'slug' => 'boja' ) );
		register_taxonomy( 'pa_boja', 'product', array( 'hierarchical' => false ) );
		Targets::reset();
		$all = Targets::all();
	}

	r04_check( 'attribute' === ( $all['pa_boja']['kind'] ?? '' ) && 'Atributi' === ( $all['pa_boja']['group'] ?? '' ) && '' === ( $all['pa_boja']['right'] ?? 'x' ), 'globalni atribut je odredište bez licencnog prava', (string) ( $all['pa_boja']['label'] ?? '-' ) );
	r04_check( 'taxonomies' === ( $all['tax_yith_product_brand']['right'] ?? '' ), 'YITH Brands je taksonomija uz pravo taxonomies', (string) ( $all['tax_yith_product_brand']['label'] ?? '-' ) );
	r04_check( in_array( $all['tax_yith_product_brand']['group'] ?? '', array( 'YITH WooCommerce Brands Add-On', 'YITH WooCommerce Brands Add-On Premium', 'YITH WooCommerce Brands' ), true ), 'YITH Brands u skupini s nazivom dodatka iz zaglavlja', (string) ( $all['tax_yith_product_brand']['group'] ?? '-' ) );

	if ( ! taxonomy_exists( 'cbc_r04_extra' ) ) {
		register_taxonomy( 'cbc_r04_extra', 'product', array( 'public' => true, 'label' => 'R04 dodatna' ) );
		Targets::reset();
		$all = Targets::all();
	}

	r04_check( 'Taksonomije' === ( $all['tax_cbc_r04_extra']['group'] ?? '' ), 'neprepoznata taksonomija drugog dodatka u skupini „Taksonomije”', (string) ( $all['tax_cbc_r04_extra']['group'] ?? '-' ) );
	r04_check( ! isset( $all['tax_cbc_hidden_tax'], $all['tax_product_cat'], $all['tax_product_visibility'], $all['tax_product_brand'] ) && array() === preg_grep( '/^tax_pa_/', array_keys( $all ) ), 'skrivene, vlastite i taksonomije koje vodi Connect nisu taksonomije odredišta' );

	$acf = array_keys( array_filter( $all, static fn ( array $target ): bool => 'acf' === $target['kind'] ) );
	sort( $acf );
	r04_check( array( 'acf_cbc_color', 'acf_cbc_note', 'acf_cbc_power' ) === $acf && in_array( $all['acf_cbc_note']['group'] ?? '', array( 'Advanced Custom Fields', 'Advanced Custom Fields PRO', 'ACF' ), true ), 'ACF: polja jedne vrijednosti u skupini s nazivom dodatka ACF, ne grupe polja (bez galerije i višestrukog odabira)', implode( ', ', $acf ) . ' / ' . ( $all['acf_cbc_note']['group'] ?? '-' ) );

	$meta = array_keys( array_filter( $all, static fn ( array $target ): bool => 'meta' === $target['kind'] ) );
	sort( $meta );
	r04_check( array( 'meta_cbc_test_count', 'meta_cbc_test_note' ) === $meta && 'Bilješka testa' === ( $all['meta_cbc_test_note']['label'] ?? '' ), 'registrirana meta: samo javna jedna skalarna vrijednost (bez zaštićenih, popisa i objekata)', implode( ', ', $meta ) );
	r04_check( 'Prilagođena polja' === ( $all['meta_cbc_test_note']['group'] ?? '' ), 'registrirana meta u skupini „Prilagođena polja”', (string) ( $all['meta_cbc_test_note']['group'] ?? '-' ) );

	// Each group's items together, in the menu the wizard and the Polja page get.
	$seen  = array();
	$last  = null;
	$split = array();

	foreach ( Targets::menu() as $row ) {
		if ( $row[3] !== $last ) {
			if ( isset( $seen[ $row[3] ] ) ) {
				$split[] = $row[3];
			}

			$seen[ $row[3] ] = true;
			$last            = $row[3];
		}
	}

	r04_check( array() === $split, 'stavke iste skupine su zajedno', implode( ', ', array_keys( $seen ) ) );

	// --- Server validation and the rule of several fields. --------------------------------------------
	r04_check( Targets::multiple( 'images' ) && Targets::multiple( 'gallery' ) && ! Targets::multiple( 'image' ) && ! Targets::multiple( 'name' ), 'više polja smije samo u Slike i Galerija proizvoda' );
	r04_check( ! Targets::accepts( 'price', array( 'price' ) ) && ! Targets::accepts( 'total_sales', array() ) && ! Targets::accepts( 'acf_gone', array() ) && Targets::accepts( 'acf_gone', array( 'acf_gone' ) ) && ! Targets::accepts( '_cbc_x', array( '_cbc_x' ) ), 'server prima samo odredišta registra; nedostupno samo ako je već bilo spremljeno' );

	// --- One build, mapping speed. --------------------------------------------------------------------
	Targets::reset();
	$builds = Targets::$builds;
	$start  = microtime( true );
	Targets::menu();

	for ( $i = 0; $i < 2000; $i++ ) {
		Targets::accepts( 0 === $i % 2 ? 'name' : 'acf_gone', array() );
		Targets::get( 'weight' );
	}

	$ms = ( microtime( true ) - $start ) * 1000;
	r04_check( 1 === Targets::$builds - $builds, 'registar se gradi jednom po zahtjevu (izbornik i 4000 provjera redaka)', 'izgradnji ' . ( Targets::$builds - $builds ) . ', ' . round( $ms, 1 ) . ' ms' );
	r04_check( $ms < 500, 'izgradnja i mapiranje unutar 0,5 s', round( $ms, 1 ) . ' ms' );

	// --- Direct writes through the registry (CRUD setters, official APIs). ----------------------------
	wp_insert_term( 'Teško', 'product_shipping_class', array( 'slug' => 'tesko' ) );
	$product = new WC_Product_Simple();
	$product->set_name( 'R04e izravno' );
	$product->set_sku( 'CBC-TEST-R04E-1' );
	$product->set_tax_status( 'taxable' );
	$product->set_weight( '2' );
	$product->set_manage_stock( true ); // Connect manages stock when it imports quantities; backorders need it.
	$product->set_stock_quantity( 3 );
	$product->set_low_stock_amount( 4 );
	$product->save();

	Targets::props(
		$product,
		array(
			'tax_status'        => 'shipping',
			'tax_class'         => 'reduced-rate',
			'backorders'        => 'notify',
			'shipping_class'    => 'tesko',
			'featured'          => 'da',
			'reviews_allowed'   => 'ne',
			'menu_order'        => '-3',
			'low_stock_amount'  => '-1',
			'weight'            => '1,5 kg',
			'purchase_note'     => '<script>x()</script><b>Hvala</b>',
			'virtual'           => 'yes',
			'sold_individually' => '1',
			'global_unique_id'  => '2000000000008',
			'pa_boja'           => 'Crvena',
			'meta_cbc_test_note' => 'Bilješka',
			'meta_cbc_test_count' => '7,5',
			'price'             => '1',
			'total_sales'       => '99',
		)
	);
	$product->save();
	Targets::after(
		$product,
		array(
			'acf_cbc_note'           => 'ACF napomena',
			'acf_cbc_power'          => '12,5',
			'acf_cbc_color'          => 'Plava',
			'tax_yith_product_brand' => 'Acme',
			'tags'                   => 'prva, druga',
			'brand'                  => 'Marka WC',
		)
	);

	$id      = $product->get_id();
	$product = wc_get_product( $id );
	$attrs   = $product->get_attributes();
	$checks  = array(
		'tax_status'       => 'shipping' === $product->get_tax_status(),
		'tax_class'        => 'reduced-rate' === $product->get_tax_class(),
		'backorders'       => 'notify' === $product->get_backorders(),
		'shipping_class'   => (int) get_term_by( 'slug', 'tesko', 'product_shipping_class' )->term_id === $product->get_shipping_class_id(),
		'featured'         => true === $product->get_featured(),
		'reviews_allowed'  => false === $product->get_reviews_allowed(),
		'menu_order'       => -3 === $product->get_menu_order(),
		'low_stock_amount' => 4 === (int) $product->get_low_stock_amount(),
		'weight'           => '1.5' === (string) $product->get_weight(),
		'purchase_note'    => '<b>Hvala</b>' === trim( $product->get_purchase_note() ),
		'virtual'          => true === $product->get_virtual(),
		'sold_individually' => true === $product->get_sold_individually(),
		'global_unique_id' => '2000000000008' === $product->get_global_unique_id(),
		'pa_boja'          => isset( $attrs['pa_boja'] ) && array( 'Crvena' ) === wc_get_product_terms( $id, 'pa_boja', array( 'fields' => 'names' ) ),
		'meta'             => 'Bilješka' === get_post_meta( $id, 'cbc_test_note', true ) && '' === get_post_meta( $id, 'cbc_test_count', true ),
		'acf'              => 'ACF napomena' === get_post_meta( $id, 'cbc_note', true ) && '12.5' === (string) get_post_meta( $id, 'cbc_power', true ) && 'blue' === get_post_meta( $id, 'cbc_color', true ),
		'yith'             => array( 'Acme' ) === r04e_terms( $id, 'yith_product_brand' ),
		'tags'             => array( 'druga', 'prva' ) === r04e_terms( $id, 'product_tag' ),
		'brand'            => array( 'Marka WC' ) === r04e_terms( $id, 'product_brand' ),
		'price'            => '' === $product->get_price() && 0 === (int) $product->get_total_sales(),
	);
	r04_check( ! in_array( false, $checks, true ), 'upis kroz CRUD i službene API-je (izbor po vrijednosti i nazivu, brojevi, da/ne, klasa dostave, atribut, meta, ACF, taksonomije)', implode( ', ', array_keys( $checks, false, true ) ) );

	Targets::props( $product, array( 'tax_status' => 'xyz', 'backorders' => 'možda', 'shipping_class' => 'nepostojeća', 'weight' => 'teško', 'menu_order' => '1,5', 'featured' => 'možda', 'global_unique_id' => 'abc', 'tax_class' => 'standard' ) );
	Targets::after( $product, array( 'acf_cbc_color' => 'Zelena', 'acf_cbc_power' => 'puno' ) );
	$product->save();
	$product = wc_get_product( $id );
	$kept    = 'shipping' === $product->get_tax_status() && 'notify' === $product->get_backorders() && $product->get_shipping_class_id() > 0 && '1.5' === (string) $product->get_weight() && -3 === $product->get_menu_order() && true === $product->get_featured() && '' === $product->get_tax_class() && 'blue' === get_post_meta( $id, 'cbc_color', true ) && '12.5' === (string) get_post_meta( $id, 'cbc_power', true ) && '2000000000008' === $product->get_global_unique_id();
	r04_check( $kept, 'neispravna vrijednost se ne upisuje (nikad 0 ni prazno); „standard” je standardna porezna klasa', 'gtin ' . $product->get_global_unique_id() );
	r04_check( ! term_exists( 'nepostojeća', 'product_shipping_class' ), 'klasa dostave se nikad ne stvara iz feeda' );

	Targets::props( $product, array( 'weight' => '', 'global_unique_id' => '' ) );
	$product->save();
	$product = wc_get_product( $id );
	r04_check( '' === (string) $product->get_weight() && '' === $product->get_global_unique_id(), 'prazna težina i prazan GTIN prazne polje, kao u V1' );

	// --- Through the import: main photo, gallery, old combined Slike, margins, extensions. ------------
	r04e_feed( 1 );
	r04e_feed( 1, 'E5', 'e5.csv' );
	$extra = array(
		'slika'    => 'image',
		'galerija' => 'gallery',
		'napomena' => 'acf_cbc_note',
		'snaga'    => 'acf_cbc_power',
		'marka'    => 'tax_yith_product_brand',
		'biljeska' => 'meta_cbc_test_note',
	);
	$a     = r04_connect( R04E_A, 'R04e A', 'e4.csv', '', null, $extra );
	$b     = r04_connect( R04E_B, 'R04e B', 'e5.csv', '', null, array( 'foto' => 'images' ) );
	r04_check( empty( $a['error'] ) && empty( $b['error'] ), 'dobavljači R04e povezani', (string) ( $a['error'] ?? $b['error'] ?? '' ) );

	$sku   = 'E4-00001';
	$items = (array) ( r04_call( 'POST', '/v1/connections/' . R04E_A . '/items', array( 'skus' => array( $sku ) ) )['items'] ?? array() );
	$got   = array_map( static fn ( array $entry ): string => basename( $entry['url'] ) . ( empty( $entry['gallery'] ) ? '' : '+g' ), (array) ( $items[0]['images'] ?? array() ) );
	r04_check( array( 'main-1.jpg', 'gal-1-1.jpg+g', 'gal-1-2.jpg+g' ) === $got, 'Slika proizvoda = prva adresa svog polja, Galerija proizvoda iz drugog polja (bez glavne)', implode( ' ', $got ) );

	$items = (array) ( r04_call( 'POST', '/v1/connections/' . R04E_B . '/items', array( 'skus' => array( 'E5-00001' ) ) )['items'] ?? array() );
	$got   = array_map( static fn ( array $entry ): string => basename( $entry['url'] ) . ( empty( $entry['gallery'] ) ? '' : '+g' ), (array) ( $items[0]['images'] ?? array() ) );
	r04_check( array( 'foto-1-1.jpg', 'foto-1-2.jpg' ) === $got, 'postojeće Slike: prva je glavna, ostale galerija (kao prije)', implode( ' ', $got ) );

	$product = r04e_product( $sku );
	$id      = $product ? $product->get_id() : 0;
	r04_check( null !== $product && (float) $product->get_regular_price() > 11.0, 'Nabavna cijena ide kroz marže (cijena trgovine veća od nabavne 11,00)', $product ? $product->get_regular_price() : 'nema proizvoda' );
	r04_check( $id > 0 && 'Napomena 1 r1' === get_post_meta( $id, 'cbc_note', true ) && '12.5' === (string) get_post_meta( $id, 'cbc_power', true ) && array( 'Marka R1' ) === r04e_terms( $id, 'yith_product_brand' ) && 'Bilješka 1 r1' === get_post_meta( $id, 'cbc_test_note', true ), 'uvoz upisuje ACF, YITH Brands i registriranu metu uz prava licence' );

	// --- R04f: several gallery fields, old and new photo destinations together. ------------------------
	r04e_feed( 1, 'E6', 'e6.csv' );
	$c = r04_connect( R04E_C, 'R04e C', 'e6.csv', '', null, array( 'slika' => 'image', 'foto' => 'images', 'galerija' => 'gallery', 'galerija2' => 'gallery' ) );
	$photos = static fn (): array => array_map( static fn ( array $entry ): string => basename( $entry['url'] ) . ( empty( $entry['gallery'] ) ? '' : '+g' ), (array) ( ( r04_call( 'POST', '/v1/connections/' . R04E_C . '/items', array( 'skus' => array( 'E6-00001' ) ) )['items'][0]['images'] ) ?? array() ) );
	$got    = $photos();
	r04_check( empty( $c['error'] ) && array( 'main-1.jpg', 'foto-1-1.jpg', 'foto-1-2.jpg', 'gal-1-1.jpg+g', 'gal-1-2.jpg+g', 'extra-1.jpg+g' ) === $got && $photos() === $got, 'Slika + Slike + dvije galerije: glavna iz Slike proizvoda, jedna galerija redom mapiranja, bez duplikata, uvijek isti redoslijed', implode( ' ', $got ) . ( empty( $c['error'] ) ? '' : ' ' . $c['error'] ) );

	// The main photo: kept while the feed gives one; only "gallery only" retires our own (R10), never the shop's.
	$attachment = static function ( string $name, bool $ours ): int {
		$id = (int) wp_insert_attachment( array( 'post_title' => $name, 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );

		if ( $ours ) {
			update_post_meta( $id, ConnectByCode\Images\Product_Media::SOURCE, 'https://img.cbc-r04.invalid/' . $name );
		}

		return $id;
	};
	$photo   = new WC_Product_Simple();
	$photo->set_name( 'R04f fotografija' );
	$main    = $attachment( 'stara-glavna.jpg', true );
	$photo->set_image_id( $main );
	$photo->save();
	$entries = array( array( 'url' => 'https://img.cbc-r04.invalid/nova.jpg', 'hub' => false ), array( 'url' => 'https://img.cbc-r04.invalid/g.jpg', 'hub' => false, 'gallery' => true ) );
	$queued  = json_decode( (string) ConnectByCode\Images\Product_Media::queue( $photo, $entries ), true );
	r04_check( $main === $photo->get_image_id() && 'featured' === ( $queued['stage'] ?? '' ), 'glavna fotografija ostaje dok nova nije preuzeta (Slika proizvoda uz galeriju)' );
	ConnectByCode\Images\Product_Media::queue( $photo, array_slice( $entries, 1 ) );
	r04_check( 0 === $photo->get_image_id(), 'samo galerija za proizvod bez glavne u feedu: naša prijašnja glavna se povlači (pravilo R10)' );
	$photo->set_image_id( $attachment( 'trgovine.jpg', false ) );
	$photo->save();
	r04_check( null === ConnectByCode\Images\Product_Media::queue( $photo, array_slice( $entries, 1 ) ) && $photo->get_image_id() > 0, 'glavna fotografija trgovine se nikad ne dira' );

	// SKU: the identity comes from the connection's key, the "SKU" destination is never a write.
	$probe = new WC_Product_Simple();
	$probe->set_sku( 'CBC-TEST-R04F-SKU' );
	Targets::props( $probe, array( 'sku' => 'DRUGI-SKU' ) );
	$linked = r04e_product( 'E6-00002' );
	r04_check( 'CBC-TEST-R04F-SKU' === $probe->get_sku() && 'identity' === ( $all['sku']['type'] ?? '' ) && null !== $linked, 'SKU odredište nije upis: identitet daje ključ povezivanja (proizvod E6-00002 povezan po šifri)' );

	// Categories, stock and price by the shop's rules, not by the mapping.
	global $wpdb;
	$link     = $wpdb->get_row( $wpdb->prepare( "SELECT cost, category_path, brand FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", R04E_A, 'E4-00001' ) );
	$product  = r04e_product( 'E4-00001' );
	$expected = ConnectByCode\Pricing\Calculator::price( (float) $link->cost, ConnectByCode\Pricing\Margins::pricing( R04E_A, ConnectByCode\Pricing\Margins::decode_path( (string) $link->category_path ), (string) $link->brand, 'E4-00001' ) );
	r04_check( abs( (float) $product->get_regular_price() - $expected ) < 0.001, 'cijena po maržama trgovine (Calculator, Margins)', $product->get_regular_price() . ' / ' . $expected );
	r04_check( 1 === count( $product->get_category_ids() ) && 'instock' === $product->get_stock_status() && ( ! $product->get_manage_stock() || 6 === (int) $product->get_stock_quantity() ), 'kategorija iz odabira kategorija, zaliha po pravilima zalihe', implode( ',', $product->get_category_ids() ) . ' / ' . $product->get_stock_status() . ' / ' . var_export( $product->get_stock_quantity(), true ) );

	r04_check( ! r04_remap( R04E_A, array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity', 'napomena' => 'name' ) ) && 'name' === ( r04_call( 'GET', '/v1/connections/' . R04E_A . '/catalog' )['settings']['fields']['naziv'] ?? '' ), 'isto odredište iz dva polja se odbija, spremljeno ostaje' );
} elseif ( 'pro' === $r04e_mode ) {
	$extensions = array_keys( array_filter( $all, static fn ( array $target ): bool => in_array( $target['kind'], array( 'acf', 'taxonomy', 'meta' ), true ) ) );
	r04_check( array() === $extensions && isset( $all['pa_boja'], $all['regular_price'], $all['brand'] ), 'bez prava (Pro): nema ACF, meta ni taksonomija drugih dodataka; globalni atributi i brend WooCommercea ostaju', implode( ', ', $extensions ) );

	$saved = array_merge( ...array_map( static fn ( $target ): array => array_map( 'strval', (array) $target ), array_values( (array) ( r04_call( 'GET', '/v1/connections/' . R04E_A . '/catalog' )['settings']['fields'] ?? array() ) ) ) );
	r04_check( Targets::accepts( 'acf_cbc_note', $saved ) && Targets::accepts( 'tax_yith_product_brand', $saved ) && ! Targets::accepts( 'acf_cbc_color', $saved ), 'spremljeno mapiranje bez prava ostaje spremljeno; novo se ne prima' );

	$product = r04e_product( 'E4-00001' );
	$id      = $product ? $product->get_id() : 0;
	Targets::props( $product, array( 'meta_cbc_test_note' => 'bez prava' ) );
	$product->save();
	Targets::after( $product, array( 'acf_cbc_note' => 'bez prava', 'tax_yith_product_brand' => 'Bez prava' ) );
	r04_check( 'Napomena 1 r1' === get_post_meta( $id, 'cbc_note', true ) && 'Bilješka 1 r1' === get_post_meta( $id, 'cbc_test_note', true ) && array( 'Marka R1' ) === r04e_terms( $id, 'yith_product_brand' ), 'bez prava se ništa ne upisuje (lokalni administrator ne zaobilazi licencu)' );
} else {
	r04_check( ! isset( $all['acf_cbc_note'] ) && isset( $all['tax_yith_product_brand'], $all['meta_cbc_test_note'] ), 'isključen ACF: njegova odredišta nisu ponuđena, ostala ostaju' );

	$saved = (array) ( r04_call( 'GET', '/v1/connections/' . R04E_A . '/catalog' )['settings']['fields'] ?? array() );
	r04_check( 'acf_cbc_note' === ( $saved['napomena'] ?? '' ) && Targets::accepts( 'acf_cbc_note', array( 'acf_cbc_note' ) ), 'mapiranje na ACF ostaje spremljeno i prolazi provjeru spremanja' );

	r04e_feed( 2 );
	r04_refresh( R04E_A );
	r04_sync( R04E_A );
	wp_cache_flush(); // The import's writes, not this process's cached copies.
	$product = r04e_product( 'E4-00001' );
	$id      = $product ? $product->get_id() : 0;
	r04_check( $id > 0 && 'Proizvod E4 1 r2' === $product->get_name() && 'Napomena 1 r1' === get_post_meta( $id, 'cbc_note', true ) && 'Bilješka 1 r2' === get_post_meta( $id, 'cbc_test_note', true ) && array( 'Marka R2' ) === r04e_terms( $id, 'yith_product_brand' ), 'sinkronizacija bez ACF-a: ostala polja se upisuju, ACF se sigurno preskače', $product ? $product->get_name() . ' / ' . get_post_meta( $id, 'cbc_note', true ) : 'nema proizvoda' );
}

r04_summary();
