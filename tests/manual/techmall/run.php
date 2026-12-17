<?php
/**
 * Techmall regression (korak-r15-techmall.sh), one phase per process, in the isolated WordPress only.
 *
 * The V1 state is made by this plugin in the old hub's meaning: ALSO (XML, sFTP stock/CNET, SCI) from the
 * saved copies, ~1 300 links in up to 130 categories each mapped to its own WooCommerce category, ACF
 * "Jamstvo" and "Tehničke karakteristike", YITH brand plus a manufacturer attribute, margin 5 %, minimum
 * profit 1,50 €, supplier VAT 0 % (global 25 %), stock quantities, "Poveži cijenu i zalihu" for the shop's
 * own products of the same SKU, CNET galleries as photos, permanent delete for excluded products, the
 * supplier paused. Then the local hub rows go (as on a V1 shop) and the old hub answers only through the
 * simulated GET /v1/site/export of this process (no network). No request leaves the sandbox.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Migration\V1_Hub;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

require __DIR__ . '/../r15/lib.php';

const TM_LOGIN = array( 'access' => 'login', 'customer' => '100000', 'password' => 'sandbox-tm', 'sftp_user' => 'cbc-p3', 'sftp_password' => 'Sftp-P3-tajna', 'sci' => '1234567890123456' );
const TM_TOKEN = 'v1-token-techmall-test';
const TM_HUB   = 'hub.cbc-techmall.invalid';
const TM_GONE  = 20;

$phase = (string) ( $args[0] ?? '' );
$dir   = R10_DIR . '/tm';
define( 'TM_DIR', $dir );
wp_mkdir_p( $dir );

// --- The old hub of this test: export and pause from files, per mode. ----------------------------------
r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'b2b.also.com' !== $host || '/invoke/ActDelivery_HTTP.Inbound/receiveXML_API' !== $path || 'all' !== ( $query['propertyId'] ?? '' ) ) {
			return array( 'refused', '' );
		}

		return array( 'api:catalog', R10_FEEDS . '/also-catalog.xml' );
	},
	static fn( string $host ): bool => 'cdn.cs.1worldsync.com' === $host || str_ends_with( $host, '.cnet.com' ) || str_ends_with( $host, '1worldsync.com' )
);
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $dir ) {
		if ( 1 === preg_match( '#^https://cby\.also\.com/cop/product/([^/]+)/#', $url, $m ) ) {
			r15_log( 'sci', $url );
			$body = '<html><body><table><tr class="mspec"><td class="name">Colour</td><td class="value">Black</td></tr></table></body></html>';

			return array( 'headers' => array( 'content-type' => 'text/html' ), 'body' => '1000000' === $m[1] ? '' : $body, 'response' => array( 'code' => '1000000' === $m[1] ? 404 : 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		}

		if ( TM_HUB !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $pre;
		}

		$mode = is_file( $dir . '/mode' ) ? trim( (string) file_get_contents( $dir . '/mode' ) ) : 'off';
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$auth = (string) ( $args['headers']['Authorization'] ?? '' );
		$json = static fn( int $code, array $body ): array => array( 'headers' => array(), 'body' => (string) wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );

		file_put_contents( $dir . '/hub.log', $mode . ' ' . ( $args['method'] ?? 'GET' ) . ' ' . $path . "\n", FILE_APPEND );

		if ( 'down' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		}

		if ( 'Bearer ' . TM_TOKEN !== $auth ) {
			return $json( 401, array( 'ok' => false, 'error' => 'token' ) );
		}

		$export = (array) json_decode( (string) file_get_contents( $dir . '/export.json' ), true );

		if ( str_ends_with( $path, '/pause' ) ) {
			return $json( 200, array( 'ok' => true, 'connections' => array() ) );
		}

		if ( '/v1/site/export' !== $path || 'off' === $mode ) {
			return $json( 404, array( 'ok' => false, 'error' => 'not_found' ) );
		}

		if ( 'invalid' === $mode ) {
			return $json( 200, array( 'ok' => true, 'format' => 2 ) );
		}

		if ( 'incomplete' === $mode ) {
			unset( $export['connections'][0]['settings']['fields'] );
		}

		if ( 'nocreds' === $mode ) {
			$export['connections'][0]['credentials'] = null;
		}

		if ( 'changed' === $mode ) {
			$export['connections'][0]['schedule']['catalog_every'] = 86400;
		}

		return $json( 200, $export );
	},
	9,
	3
);

/** The license comes again in each process (r15 lib): V1's token and pause stay as the shop had them. */
function tm_v1_license(): void {
	$dir = TM_DIR;

	$keep = is_file( $dir . '/license.json' ) ? (array) json_decode( (string) file_get_contents( $dir . '/license.json' ), true ) : null;

	if ( null === $keep ) {
		return;
	}

	$stored           = get_option( 'cbc_hub_site' );
	$secret           = json_decode( ConnectByCode\Support\Crypto::decrypt( (string) $stored['secret'] ), true );
	$stored['secret'] = ConnectByCode\Support\Crypto::encrypt( (string) wp_json_encode( array( 'key' => $secret['key'] ) + ( '' !== $keep['token'] ? array( 'token' => $keep['token'] ) : array() ) ) );
	$stored['paused'] = (array) $keep['paused'];
	update_option( 'cbc_hub_site', $stored, false );
}

/** Saves what the shop's license record holds now, for the next process. */
function tm_keep_license(): void {
	$dir = TM_DIR;

	file_put_contents( $dir . '/license.json', (string) wp_json_encode( array( 'token' => License::legacy_token(), 'paused' => License::paused() ) ) );
}

tm_v1_license();

function tm_mode( string $mode ): void {
	$dir = TM_DIR;

	file_put_contents( $dir . '/mode', $mode );
}

/** @return array<string, array<string, mixed>|null> Every linked product as the shop shows it. */
function tm_snapshot(): array {
	global $wpdb;

	wp_cache_flush();
	$out = array();

	foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT sku, product_id, owner, hash, offer_hash FROM ' . Schema::products() . ' WHERE supplier = %s AND product_id > 0 ORDER BY sku', 'also' ), ARRAY_A ) as $row ) { // phpcs:ignore
		$p = wc_get_product( (int) $row['product_id'] );

		$out[ $row['sku'] ] = null === $p || false === $p ? null : array(
			'id'      => $p->get_id(),
			'owner'   => (int) $row['owner'],
			'hash'    => (string) $row['hash'],
			'status'  => $p->get_status(),
			'price'   => $p->get_regular_price(),
			'stock'   => $p->get_stock_quantity(),
			'instock' => $p->get_stock_status(),
			'image'   => (int) $p->get_image_id(),
			'gallery' => array_map( 'intval', $p->get_gallery_image_ids() ),
			'name'    => $p->get_name(),
			'desc'    => md5( $p->get_description() ),
			'short'   => md5( $p->get_short_description() ),
			'jamstvo' => (string) get_post_meta( $p->get_id(), 'jamstvo', true ),
			'teh'     => md5( (string) get_post_meta( $p->get_id(), 'tehnicke_karakteristike', true ) ),
			'brand'   => wp_get_post_terms( $p->get_id(), 'yith_product_brand', array( 'fields' => 'names' ) ),
			'maker'   => wp_get_post_terms( $p->get_id(), 'pa_proizvodjac', array( 'fields' => 'names' ) ),
			'cats'    => wp_get_post_terms( $p->get_id(), 'product_cat', array( 'fields' => 'ids' ) ),
			'attrs'   => array_keys( $p->get_attributes() ),
			'only'    => ConnectByCode\Import\Product_Writer::prices_only( $p ) ? 'yes' : '',
			'locked'  => (string) get_post_meta( $p->get_id(), '_cbc_locked', true ),
		);
	}

	return $out;
}

/** @return array<string, string> Fingerprints of the shop's own settings the move must not touch. */
function tm_options(): array {
	$out = array();

	foreach ( array( 'cbc_settings', 'cbc_margins', 'cbc_sources', 'cbc_terms_map' ) as $name ) {
		$out[ $name ] = md5( (string) wp_json_encode( get_option( $name ) ) );
	}

	return $out;
}

function tm_save( string $name, $value ): void {
	$dir = TM_DIR;

	file_put_contents( $dir . '/' . $name . '.json', (string) wp_json_encode( $value ) );
}

function tm_load( string $name ) {
	$dir = TM_DIR;

	return json_decode( (string) file_get_contents( $dir . '/' . $name . '.json' ), true );
}

/** SKUs whose product differs from the V1 snapshot, but for the given fields. */
function tm_diff( array $before, array $after, array $except = array() ): array {
	$diff = array();

	foreach ( $before as $sku => $row ) {
		$now = $after[ $sku ] ?? null;

		if ( null === $row || null === $now ) {
			if ( $row !== $now ) {
				$diff[ $sku ] = 'gone';
			}

			continue;
		}

		foreach ( array_diff_key( $row, array_flip( $except ) ) as $key => $value ) {
			if ( $value !== $now[ $key ] ) {
				$diff[ $sku ] = $key;
				break;
			}
		}
	}

	return $diff;
}

function tm_connections(): int {
	return (int) Db::value( 'SELECT COUNT(*) FROM {connections}' );
}

function tm_shop_product(): array {
	$id = (int) wc_get_product_id_by_sku( 'TM-SHOP-1' );
	$p  = wc_get_product( $id );

	return $p ? array( $p->get_status(), $p->get_regular_price(), $p->get_stock_quantity(), md5( $p->get_description() ) ) : array();
}

function tm_orders(): array {
	$dir = TM_DIR;

	$out = array();

	foreach ( (array) json_decode( (string) @file_get_contents( $dir . '/order-ids.json' ), true ) as $order_id ) {
		$order = wc_get_order( (int) $order_id );

		foreach ( $order ? $order->get_items() : array() as $item ) {
			$out[] = (int) $item->get_product_id();
		}
	}

	return $out;
}

function tm_run_v1_hub( int $times = 1 ): array {
	$last = array();

	for ( $i = 0; $i < $times; $i++ ) {
		V1_Hub::run();
		$last = V1_Hub::state();
	}

	return $last;
}

/** V1_Hub's state as stored, read again. */
function tm_state(): array {
	wp_cache_delete( V1_Hub::OPTION, 'options' );
	$reset = Closure::bind( static fn() => V1_Hub::$state = null, null, V1_Hub::class );
	$reset();

	return V1_Hub::state();
}

switch ( $phase ) {
	// ---------------------------------------------------------------------------------------------------
	case 'prepare':
		$t0 = microtime( true );
		Settings::save(
			array(
				'vat'      => 25,
				'excluded' => Settings::DELETE,
				'missing'  => Settings::DRAFT,
				'prior'    => Settings::PRIOR_PRICES,
				'skip_no_image' => false,
				'skip_no_stock' => false,
				'import_on_request' => true,
				'stock_mode' => 'quantity',
			)
		);
		wc_create_attribute( array( 'name' => 'Proizvođač', 'slug' => 'proizvodjac' ) );
		register_taxonomy( 'pa_proizvodjac', 'product' );
		ConnectByCode\Import\Targets::reset();

		$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'also', 'credentials' => TM_LOGIN ) );
		r10_jobs();
		$id  = r10_id( 'also' );
		$cat = r10_catalog( 'also' );
		r10_check( ! isset( $saved['error'] ) && 'ready' === ( $cat['status'] ?? '' ), 'V1 stanje: ALSO povezan (XML, sFTP, CNET, SCI), katalog pročitan', (string) ( $saved['error'] ?? $cat['status'] ?? '' ) );

		// Up to 130 categories, about 1 300 products, each with its own WooCommerce category.
		$counts = Db::rows( 'SELECT category_id, COUNT(*) n FROM {catalog_products} WHERE connection_id = ? AND active = 1 GROUP BY category_id HAVING n BETWEEN 3 AND 25 ORDER BY category_id', array( $id ) );
		$choice = array();
		$woo    = array();
		$total  = 0;

		foreach ( $counts as $row ) {
			if ( count( $choice ) >= 130 || $total >= 1323 ) {
				break;
			}

			$choice[] = (string) $row['category_id'];
			$total   += (int) $row['n'];
			$term     = wp_insert_term( 'TM ' . count( $choice ), 'product_cat' );
			$woo[ (string) $row['category_id'] ] = (int) $term['term_id'];
		}

		// The shop's own products with an ALSO SKU before the first import: "Poveži cijenu i zalihu".
		$own = Db::column( 'SELECT sku FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND category_id IN (' . implode( ',', array_fill( 0, count( $choice ), '?' ) ) . ') ORDER BY sku LIMIT 3', array_merge( array( $id ), $choice ) );

		foreach ( $own as $sku ) {
			$p = new WC_Product_Simple();
			$p->set_name( 'Trgovina ' . $sku );
			$p->set_sku( (string) $sku );
			$p->set_description( 'Opis trgovine ' . $sku );
			$p->set_regular_price( '999' );
			$p->save();
		}

		$shop = new WC_Product_Simple();
		$shop->set_name( 'Proizvod trgovine bez dobavljača' );
		$shop->set_sku( 'TM-SHOP-1' );
		$shop->set_regular_price( '49.90' );
		$shop->set_manage_stock( true );
		$shop->set_stock_quantity( 7 );
		$shop->save();

		$view    = r10_call( 'GET', '/v1/connections/also/catalog' );
		$suggest = array();

		foreach ( (array) ( $view['fields'] ?? array() ) as $field ) {
			if ( '' !== $field['target'] && array() !== $field['target'] ) {
				$suggest[ $field['key'] ] = $field['target'];
			}
		}

		unset( $suggest['gallery'] );
		$fields = array(
			'image'             => 'images',
			'warranty'          => 'acf_jamstvo',
			'brand'             => array( 'tax_yith_product_brand', 'pa_proizvodjac' ),
			'short_description' => array( 'short_description', 'acf_tehnicke_karakteristike' ),
		) + $suggest;
		$answer = r10_call( 'POST', '/v1/connections/also/settings', array( 'categories' => $choice, 'woo' => $woo, 'fields' => $fields, 'intake' => Settings::intake() ) );
		r10_jobs();
		// The old hub's meaning of ALSO's "image" (CNET gallery, else the catalog picture), as V1 got it.
		$settings               = (array) json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $id ) ), true );
		$settings['v1_gallery'] = true;
		Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( wp_json_encode( $settings ), $id ) );
		r10_check( ! isset( $answer['error'] ) && count( $choice ) >= 100, 'V1 stanje: odabir kategorija s ručnim kategorijama trgovine i mapiranje (ACF, YITH + atribut proizvođača, Slike)', count( $choice ) . ' kategorija, ' . $total . ' artikala ' . (string) ( $answer['error'] ?? '' ) );

		Margins::save( 'also', array( 'pricing' => array( 'margin' => 5, 'min_profit' => 1.5, 'vat' => 0, 'rounding' => null ) ) );
		Sources::save( 'also', array( 'label' => 'ALSO', 'logo' => '', 'connection' => 'XML', 'products' => 0, 'categories' => count( $choice ), 'catalog_categories' => (int) $cat['categories'], 'saved_at' => time(), 'import_quantity' => true ) );
		Import::start( 'also' );
		r10_imports();
		r10_jobs();
		r10_sync( 'also' );
		r15_media();

		// The old hub had every datasheet already: details until none is due.
		for ( $i = 0; $i < 30; $i++ ) {
			$before = r15_requests()['sci'] ?? 0;
			ConnectByCode\Hub\Jobs\Catalog_Specs::soon( 'also' );
			r10_jobs();
			r10_sync( 'also' );

			if ( ( r15_requests()['sci'] ?? 0 ) === $before ) {
				break;
			}
		}

		r15_media();
		r15_info( 'SCI tehnički listovi u V1 stanju: ' . ( r15_requests()['sci'] ?? 0 ) . ' u ' . ( $i + 1 ) . ' prolaza' );

		$links = r15_links( 'also' );
		$keys  = array_keys( $links );

		// V1 0.5.24 marked a product taken over with "Poveži cijenu i zalihu" with '1'.
		foreach ( $own as $sku ) {
			if ( isset( $links[ $sku ] ) ) {
				update_post_meta( $links[ $sku ], '_cbc_prices_only', '1' );
			}
		}

		// Two locked products (V1 lock) and the order of a customer with two products.
		foreach ( array_slice( $keys, 10, 2 ) as $sku ) {
			update_post_meta( $links[ $sku ], '_cbc_locked', 'yes' );
		}

		$order = wc_create_order();

		foreach ( array_slice( $keys, 20, 2 ) as $sku ) {
			$order->add_product( wc_get_product( $links[ $sku ] ), 1 );
		}

		$order->calculate_totals();
		$order->save();
		file_put_contents( $dir . '/order-ids.json', (string) wp_json_encode( array( $order->get_id() ) ) );

		$snap   = tm_snapshot();
		$photos = array_filter( $snap, static fn( $r ) => null !== $r && count( $r['gallery'] ) > 0 );
		$only   = array_filter( $snap, static fn( $r ) => null !== $r && 'yes' === $r['only'] );
		r10_check( count( $links ) > 1000, 'V1 stanje: uvezeni proizvodi', count( $links ) . ' veza' );
		r10_check( count( $photos ) > 100, 'V1 stanje: CNET galerije kao fotografije proizvoda', count( $photos ) . ' proizvoda s galerijom' );
		r10_check( 3 === count( $only ), 'V1 stanje: proizvodi trgovine povezani samo za cijenu i zalihu (Poveži cijenu i zalihu)', (string) count( $only ) );
		$explain = Margins::explain( 'also', array(), '' );
		r10_check( 5.0 === (float) $explain['margin'] && 1.5 === (float) $explain['min_profit'] && 0.0 === (float) $explain['vat'] && 25.0 === (float) Settings::get()['vat'], 'V1 stanje: marža 5 %, minimalna zarada 1,50 €, PDV dobavljača 0 % (izričita nula), globalni PDV 25 %', wp_json_encode( $explain ) );

		// The old hub's export of this shop, as a6c273c + 030 gives it.
		$row    = Connections::by_id( $id );
		$creds  = Connections::credentials( $row );
		$form   = $creds['_form'] ?? array();
		unset( $creds['_form'], $settings['v1_gallery'] );
		$export = array(
			'ok'          => true,
			'format'      => 1,
			'exported_at' => time(),
			'site'        => array( 'host' => 'cbc-sandbox.invalid' ),
			'connections' => array(
				array(
					'supplier'        => 'also',
					'custom'          => false,
					'status'          => 'connected',
					'paused'          => 'manual',
					'configured_at'   => time() - 86400 * 90,
					'cert_expires_at' => 0,
					'credentials'     => $creds,
					'form'            => $form,
					'server_ca'       => '',
					'probe'           => null,
					'map'             => null,
					'settings'        => $settings,
					'schedule'        => array( 'catalog_every' => 43200, 'offers_every' => 7200, 'catalog_at' => time() - 3600, 'offers_at' => time() - 600 ),
					'categories'      => (object) array(),
					'calls'           => (object) array(),
					'catalog_status'  => 'ready',
					'busy'            => false,
				),
			),
		);
		file_put_contents( $dir . '/export.json', (string) wp_json_encode( $export ) );

		// A V1 shop: no local hub rows; V1's token and its pause of ALSO in the license record.
		Connections::remove( $id );
		Db::run( 'DELETE FROM {calls}' );
		delete_option( V1_Hub::OPTION );
		delete_option( First_Sync::OPTION );
		as_unschedule_all_actions( '', array(), Import::GROUP );
		file_put_contents( $dir . '/license.json', (string) wp_json_encode( array( 'token' => TM_TOKEN, 'paused' => array( 'also' => 'manual' ) ) ) );
		tm_v1_license();
		tm_mode( 'off' );

		tm_save( 'snap', $snap );
		tm_save( 'options', tm_options() );
		tm_save( 'shop', tm_shop_product() );
		tm_save( 'orders', tm_orders() );
		tm_save( 'attachments', count( r15_attachments() ) );
		r15_info( sprintf( 'V1 stanje pripremljeno za %.0f s', microtime( true ) - $t0 ) );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'upgrade':
		$mark  = r15_mark();
		$state = tm_state();
		r10_check( 'pending' === $state['status'] && Sync_Hold::active(), 'odmah nakon nadogradnje: prijenos čeka, sinkronizacija stoji', $state['status'] );
		Import::start( 'also' );
		r10_imports();
		r10_check( array() === r15_requests( $mark ) && 0 === tm_connections(), 'nijedan zahtjev dobavljaču, nijedna lokalna veza prije prijenosa', wp_json_encode( r15_requests( $mark ) ) );
		r10_check( array() === tm_diff( tm_load( 'snap' ), tm_snapshot() ), 'proizvodi, ID-evi, cijene, slike, opisi, ACF i brendovi nepromijenjeni nakon nadogradnje' );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'hub-off':
		foreach ( array( 'off' => 'export_off', 'down' => 'offline', 'invalid' => 'format', 'incomplete' => 'incomplete', 'nocreds' => 'incomplete' ) as $mode => $code ) {
			tm_mode( $mode );
			$mark  = r15_mark();
			$state = tm_run_v1_hub();
			r10_check( $code === ( $state['error'] ?? '' ) && 'pending' === $state['status'] && 0 === tm_connections() && Sync_Hold::active() && array() === r15_requests( $mark ), 'stari poslužitelj ' . $mode . ': prijenos čeka (' . $code . '), ništa nije upisano, sinkronizacija stoji', $state['status'] . ' ' . ( $state['error'] ?? '' ) );
		}

		r10_check( V1_Hub::skippable( array( 'status' => 'pending', 'error' => 'offline' ) ) && ! V1_Hub::skippable(), '„Preskoči prijenos” samo kad stari poslužitelj ne odgovara, nikad uz nepotpun izvoz' );
		r10_check( array() === tm_diff( tm_load( 'snap' ), tm_snapshot() ) && tm_load( 'options' ) === tm_options(), 'nepotpun ili neispravan izvoz: proizvodi i postavke trgovine nepromijenjeni' );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'interrupt':
		global $wpdb;

		tm_mode( 'on' );
		$wpdb->query( "CREATE TRIGGER tm_fail BEFORE INSERT ON {$wpdb->prefix}cbc_hub_connections FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm'" ); // phpcs:ignore
		$state = tm_run_v1_hub();
		$wpdb->query( 'DROP TRIGGER tm_fail' ); // phpcs:ignore
		r10_check( 'import' === ( $state['error'] ?? '' ) && 0 === tm_connections() && Sync_Hold::active(), 'prekinut upis prijenosa: transakcija poništena, nijedna veza, sinkronizacija stoji', $state['status'] . ' ' . ( $state['error'] ?? '' ) );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'transfer':
		tm_mode( 'on' );
		$export = (array) json_decode( (string) file_get_contents( $dir . '/export.json' ), true );
		$state  = tm_run_v1_hub();
		r10_check( 'imported' === $state['status'] && 1 === tm_connections(), 'ponovljeni prijenos nastavlja: veza upisana jednom, čeka mirni prozor starog poslužitelja', $state['status'] . ', veza ' . tm_connections() );
		// The hub changed something after the read: the move writes it again, still one row.
		tm_mode( 'changed' );
		$state             = tm_state();
		$state['quiet_at'] = time() - 961;
		update_option( V1_Hub::OPTION, $state, false );
		$state = tm_run_v1_hub();
		r10_check( 'imported' === $state['status'] && 1 === tm_connections() && 86400 === (int) Db::value( 'SELECT catalog_every FROM {connections}' ), 'kasna promjena na starom poslužitelju upisana bez duplikata', tm_connections() . ' veza' );
		tm_mode( 'on' );
		$export['connections'][0]['schedule']['catalog_every'] = 43200;
		$state             = tm_state();
		$state['quiet_at'] = time() - 961;
		update_option( V1_Hub::OPTION, $state, false );
		tm_run_v1_hub();
		$state             = tm_state();
		$state['quiet_at'] = time() - 961;
		update_option( V1_Hub::OPTION, $state, false );
		$state = tm_run_v1_hub();
		r10_check( 'done' === $state['status'] && ! Sync_Hold::active(), 'prijenos završen nakon mirnog prozora', $state['status'] );

		$row      = Connections::find( 'also' );
		$creds    = Connections::credentials( $row );
		$settings = (array) json_decode( (string) $row['settings'], true );
		$want     = $export['connections'][0];
		unset( $creds['_form'] );
		ksort( $creds );
		$sent = (array) $want['credentials'];
		ksort( $sent );
		r10_check( $sent === $creds, 'pristupni podaci (XML, sFTP, SCI) preneseni točno, šifrirano', count( $creds ) . ' polja' );
		r10_check( 1 === (int) $row['paused'] && 'manual' === Slots::state( 'also' ), 'dobavljač pauziran u V1 ostaje pauziran', (string) $row['paused'] );
		r10_check( array( 'v1_gallery' => true ) + $want['settings'] == $settings, 'mapiranje, kategorije, kategorije trgovine i postavke uvoza preneseni; ALSO „image” zadržava značenje starog poslužitelja (v1_gallery)', count( $settings['categories'] ) . ' kategorija, ' . count( (array) $settings['woo'] ) . ' kategorija trgovine, ' . count( $settings['fields'] ) . ' polja' );
		r10_check( 43200 === (int) $row['catalog_every'] && 7200 === (int) $row['offers_every'] && null !== $row['configured_at'], 'raspored i oznaka konfiguracije preneseni', $row['catalog_every'] . '/' . $row['offers_every'] );
		r10_check( tm_load( 'options' ) === tm_options(), 'lokalne postavke V1 (marže, minimalna zarada, PDV, pravila proizvoda, dobavljač) nepromijenjene' );
		$explain = Margins::explain( 'also', array(), '' );
		r10_check( 5.0 === (float) $explain['margin'] && 1.5 === (float) $explain['min_profit'] && 0.0 === (float) $explain['vat'], 'izričita nula PDV-a dobavljača ostaje nula', wp_json_encode( $explain ) );
		r10_check( License::is_active() && License::allows_acf() && License::allows_plugin_taxonomies() && 'business' === License::plan(), 'licenca i prava nepromijenjeni' );
		r10_check( null !== First_Sync::of( 'also' ), 'prva sinkronizacija prenesenog dobavljača je pod nadzorom uklanjanja' );
		r10_check( array() === tm_diff( tm_load( 'snap' ), tm_snapshot() ), 'nakon prijenosa: proizvodi, ID-evi, cijene, slike, opisi i specifikacije nepromijenjeni' );
		// The guard against calls while the old hub may still work: passed in the test.
		$state                = tm_state();
		$state['guard_until'] = time() - 1;
		update_option( V1_Hub::OPTION, $state, false );
		tm_keep_license();
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'again':
		$state = tm_run_v1_hub( 2 );
		r10_check( 'done' === $state['status'] && 1 === tm_connections(), 'ponovno pokretanje prijenosa nakon završetka ne mijenja ništa (bez duplikata)', $state['status'] . ', veza ' . tm_connections() );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'paused':
		$mark = r15_mark();
		Import::start( 'also' );
		r10_imports();
		r10_jobs();
		r10_check( array() === array_filter( r15_requests( $mark ), static fn( $k ) => 'api:catalog' === $k || 'sci' === $k, ARRAY_FILTER_USE_KEY ) && array() === tm_diff( tm_load( 'snap' ), tm_snapshot() ), 'pauziran dobavljač nakon prijenosa: bez zahtjeva dobavljaču, proizvodi nepromijenjeni', wp_json_encode( r15_requests( $mark ) ) );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'cnet-down':
		// The shop resumes ALSO while its sFTP does not answer and no sFTP file was ever downloaded here.
		Slots::pause( 'also', false );
		tm_keep_license();
		$mark = r15_mark();
		ConnectByCode\Hub\Catalog\Catalogs::queue( r10_id( 'also' ) );
		$jobs = r10_jobs( 5 );
		$cat  = r10_catalog( 'also' );
		Import::changes( 'also' );
		r10_imports();
		$wait = Db::value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->actionscheduler_actions} WHERE hook = 'cbc_hub_catalog_refresh' AND status = 'pending'" );
		r15_info( 'zahtjevi: ' . wp_json_encode( r15_requests( $mark ) ) . '; čeka osvježavanje kataloga: ' . $wait );
		r10_check( 'ready' !== ( $cat['status'] ?? '' ) && (int) $wait > 0 && array() === tm_diff( tm_load( 'snap' ), tm_snapshot() ), 'CNET/sFTP privremeno nedostupan bez ranije kopije: katalog čeka, fotografije, galerije i zalihe ostaju', ( $cat['status'] ?? '-' ) . ' ' . (string) ( $cat['message'] ?? '' ) );
		r15_info( 'poslovi: ' . implode( ',', array_map( static fn( $j ) => $j['type'] . '=' . $j['status'], $jobs ) ) . '; razlike ' . wp_json_encode( array_slice( tm_diff( tm_load( 'snap' ), tm_snapshot() ), 0, 5, true ) ) . '; nadzor ' . wp_json_encode( First_Sync::of( 'also' ) ) );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'first-sync':
		$snap = tm_load( 'snap' );
		$gone = array_slice( array_keys( array_filter( $snap, static fn( $r ) => null !== $r && 1 === $r['owner'] && '' === $r['locked'] ) ), 40, TM_GONE );
		tm_save( 'gone', $gone );
		// Products the supplier no longer has in its new catalog (a representative drop, above the 1 % the check lets through).
		$xml = (string) file_get_contents( R10_FEEDS . '/also-catalog.xml' );

		foreach ( $gone as $sku ) {
			$xml = (string) preg_replace( '#\s*<viewCustomerDiscount>\s*<BrojArtikla>' . preg_quote( (string) $sku, '#' ) . '</BrojArtikla>.*?</viewCustomerDiscount>#s', '', $xml, 1 );
		}

		file_put_contents( R10_FEEDS . '/also-catalog.xml', $xml );
		r15_stale( 'also' );
		Db::run( 'UPDATE {catalogs} SET status = ? WHERE connection_id = ?', array( 'queued', r10_id( 'also' ) ) );
		[ $n0, $s0, $a0 ] = r15_counts();
		$mark  = r15_mark();
		$t0    = microtime( true );
		ConnectByCode\Hub\Catalog\Catalogs::queue( r10_id( 'also' ) );
		r10_jobs( 120 );
		Import::start( 'also' );
		r10_imports();
		r10_sync( 'also' );
		r15_media();
		[ $n1, $s1, $a1 ] = r15_counts();
		$after = tm_snapshot();
		$check = First_Sync::of( 'also' );
		r15_info( 'u XML-u još ' . count( array_filter( $gone, static fn( $s ) => str_contains( $xml, '<BrojArtikla>' . $s . '</BrojArtikla>' ) ) ) . '; aktivni u katalogu ' . (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1 AND sku IN (' . implode( ',', array_fill( 0, count( $gone ), '?' ) ) . ')', array_merge( array( r10_id( 'also' ) ), $gone ) ) . '; katalog ' . wp_json_encode( Db::row( 'SELECT status, refreshed_at FROM {catalogs} WHERE connection_id = ?', array( r10_id( 'also' ) ) ) ) . '; nadzor ' . wp_json_encode( get_option( First_Sync::OPTION ) ) . '; uvoz ' . wp_json_encode( array_intersect_key( (array) get_option( 'cbc_import_also' ), array_flip( array( 'status', 'mode', 'started_at', 'finished_at' ) ) ) ) );
		r15_info( 'trgovina: ' . wp_json_encode( tm_shop_product() ) . ' prije ' . wp_json_encode( tm_load( 'shop' ) ) . '; narudžbe ' . wp_json_encode( tm_orders() ) . ' prije ' . wp_json_encode( tm_load( 'orders' ) ) );
		$diff  = tm_diff( array_diff_key( $snap, array_flip( $gone ) ), $after, array( 'hash' ) );
		r15_info( sprintf( 'prva sinkronizacija: novih proizvoda %d, spremljenih %d, novih fotografija %d, %.0f s; zahtjevi %s', $n1 - $n0, $s1 - $s0, $a1 - $a0, microtime( true ) - $t0, wp_json_encode( r15_requests( $mark ) ) ) );
		r15_info( 'razlike (najviše 5): ' . wp_json_encode( array_slice( $diff, 0, 5, true ) ) );

		foreach ( array_slice( array_keys( $diff ), 0, 3 ) as $sku ) {
			$was = $snap[ $sku ];
			$now = $after[ $sku ];
			r15_info( $sku . ': ' . wp_json_encode( array_diff_key( array_map( null, $was, $now ), array() ) === array() ? array() : array_filter( array_map( static fn( $k ) => $was[ $k ] === $now[ $k ] ? null : array( $k, $was[ $k ], $now[ $k ] ), array_keys( $was ) ) ) ) );
		}
		tm_save( 'first', array( $n1 - $n0, $s1 - $s0, $a1 - $a0 ) );
		r10_check( 'ready' === r10_catalog( 'also' )['status'], 'prva sinkronizacija: novi lokalni katalog pročitan (sFTP i CNET dostupni)' );
		r10_check( array() === $diff, 'prva sinkronizacija: isti WooCommerce ID-evi, cijene, zalihe, slike i galerije, opisi, ACF, YITH, kategorije i atributi', count( $diff ) . ' razlika' );
		r10_check( 0 === $n1 - $n0 && 0 === $a1 - $a0, 'prva sinkronizacija: nijedan novi proizvod ni duplikat, nijedna nova fotografija', sprintf( 'novih %d, fotografija %d', $n1 - $n0, $a1 - $a0 ) );
		r10_check( null !== $check && TM_GONE === $check['held'] && array() === array_filter( $gone, static fn( $s ) => null === ( $after[ $s ] ?? null ) || 'publish' !== $after[ $s ]['status'] ), 'proizvodi kojih nema u novom katalogu nisu uklonjeni: čekaju potvrdu', wp_json_encode( $check ) );
		r10_check( tm_load( 'shop' ) === tm_shop_product() && tm_load( 'orders' ) === tm_orders(), 'nepovezan proizvod trgovine i veze narudžbi nepromijenjeni' );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'accept':
		$gone = tm_load( 'gone' );
		First_Sync::accept( 'also' );
		$ids = as_get_scheduled_actions( array( 'hook' => First_Sync::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' );

		foreach ( array_slice( $ids, 0, 5 ) as $action ) {
			r10_process( (int) $action, 'cbc-r10' );
		}

		while ( array() !== ( $ids = as_get_scheduled_actions( array( 'hook' => First_Sync::HOOK, 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ) ) {
			r10_process( (int) $ids[0], 'cbc-r10' );
		}

		$after = tm_snapshot();
		$snap  = tm_load( 'snap' );
		r10_check( array() === array_filter( $gone, static fn( $s ) => 'draft' !== ( $after[ $s ]['status'] ?? '' ) ) && null === First_Sync::of( 'also' ), 'nakon potvrde: proizvodi kojih nema u katalogu prema pravilu trgovine (skica), nadzor završen', wp_json_encode( array_map( static fn( $s ) => $after[ $s ]['status'] ?? '-', $gone ) ) );
		r10_check( array() === tm_diff( array_diff_key( $snap, array_flip( $gone ) ), $after, array( 'hash' ) ), 'ostali proizvodi nepromijenjeni' );
		break;

	// ---------------------------------------------------------------------------------------------------
	case 'second-sync':
		[ $n0, $s0, $a0 ] = r15_counts();
		r15_stale( 'also' );
		ConnectByCode\Hub\Catalog\Catalogs::queue( r10_id( 'also' ) );
		r10_jobs( 120 );
		r10_sync( 'also' );
		r15_media();
		[ $n1, $s1, $a1 ] = r15_counts();
		$first = tm_load( 'first' );
		r15_info( sprintf( 'spremanja proizvoda: prva sinkronizacija %d, druga %d', $first[1], $s1 - $s0 ) );
		r10_check( 0 === $n1 - $n0 && 0 === $s1 - $s0 && 0 === $a1 - $a0, 'ponovljena sinkronizacija bez promjena: 0 novih, 0 spremanja, 0 fotografija', sprintf( '%d/%d/%d', $n1 - $n0, $s1 - $s0, $a1 - $a0 ) );
		$snap  = tm_load( 'snap' );
		$after = tm_snapshot();
		$only  = array_filter( $snap, static fn( $r ) => null !== $r && 'yes' === $r['only'] );
		r10_check( array() === tm_diff( $only, $after, array( 'hash', 'price', 'stock', 'instock' ) ), 'proizvodi „samo cijena i zaliha”: naziv, opisi, slike i kategorije trgovine ostaju', implode( ',', array_keys( $only ) ) );
		$locked = array_filter( $snap, static fn( $r ) => null !== $r && 'yes' === $r['locked'] );
		r10_check( array() === tm_diff( $locked, $after, array( 'hash' ) ), 'zaključani proizvodi nepromijenjeni', implode( ',', array_keys( $locked ) ) );
		break;
}

r10_summary();
