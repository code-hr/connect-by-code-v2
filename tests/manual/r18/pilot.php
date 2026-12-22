<?php
/**
 * R18 pilot protection in the isolated WordPress of korak-r18-pilot.sh, on copies of MICROLINE files the
 * shop already downloaded (no request leaves the sandbox, credentials are made up).
 *
 * The pilot as it stands: V1's links (cbc_products) and supplier entry (cbc_sources) are kept, the local
 * connection with its categories and mapping is gone (they were only on the old hub), V1's token is gone
 * and "Zaustavi V1" left cbc_v2_hold = 1. While the hold stands nothing may create, change or remove a
 * WooCommerce product, while connecting, the catalog, categories, mapping and settings keep working.
 * After the release with the categories chosen again, the same products stay linked under the same IDs.
 * A shop product with another SKU and the same EAN is never joined to the supplier's item.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Connections as Hub_Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Import\Sync;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Migration\V1_Hub;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;

define( 'CBC_SANDBOX_STEP', 'korak-r18-pilot' );
require __DIR__ . '/../r15/lib.php';

const R18_API = '/Microline.Screen.Report_Microline.Screen.Report.';

define( 'R18_CHOICE', array( 'ad', 'ad.100', 'ad.657', '3dt', '3dt.1102', 'alat' ) );

file_put_contents( R10_FEEDS . '/probe.xml', '<?xml version="1.0" encoding="utf-8"?><warning>Artikl ne postoji.</warning>' );

r15_route(
	static function ( string $host, string $path, array $query ): array {
		if ( 'www.microline.hr' !== $host || ! str_starts_with( $path, R18_API ) ) {
			return array( 'refused', '' );
		}

		$report = substr( $path, strlen( R18_API ), -5 );

		if ( in_array( $report, array( 'ItemListAndData', 'PriceList' ), true ) ) {
			return array( 'api:' . $report, R10_FEEDS . '/microline-' . $report . '.xml' );
		}

		if ( 'ItemData' === $report && 'cbc-provjera-prijave' === ( $query['itemKey'] ?? '' ) ) {
			return array( 'api:ItemData', R10_FEEDS . '/probe.xml' );
		}

		return array( 'api:' . $report . '(artikl)', '' );
	},
	static fn(): bool => false
);

/** Every product of the shop as the database holds it: status, prices, stock, photos, categories, GTIN. */
function r18_products(): array {
	global $wpdb;

	$rows = $wpdb->get_results(
		"SELECT p.ID, p.post_status, p.post_modified_gmt,
			MAX(CASE WHEN m.meta_key = '_sku' THEN m.meta_value END) sku,
			MAX(CASE WHEN m.meta_key = '_price' THEN m.meta_value END) price,
			MAX(CASE WHEN m.meta_key = '_regular_price' THEN m.meta_value END) regular,
			MAX(CASE WHEN m.meta_key = '_stock' THEN m.meta_value END) stock,
			MAX(CASE WHEN m.meta_key = '_stock_status' THEN m.meta_value END) stock_status,
			MAX(CASE WHEN m.meta_key = '_thumbnail_id' THEN m.meta_value END) photo,
			MAX(CASE WHEN m.meta_key = '_product_image_gallery' THEN m.meta_value END) gallery,
			MAX(CASE WHEN m.meta_key = '_global_unique_id' THEN m.meta_value END) gtin,
			(SELECT GROUP_CONCAT(tt.term_id ORDER BY tt.term_id) FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'product_cat' WHERE r.object_id = p.ID) cats
		FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
		WHERE p.post_type IN ('product', 'product_variation')
		GROUP BY p.ID ORDER BY p.ID",
		ARRAY_A
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	return array_column( $rows, null, 'ID' );
}

/** V1's links: supplier, SKU, product. */
function r18_links(): array {
	global $wpdb;

	return $wpdb->get_results( 'SELECT supplier, sku, product_id FROM ' . Schema::products() . ' ORDER BY supplier, sku', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

/** The link of a product, or null. */
function r18_links_of( int $id ): ?array {
	foreach ( r18_links() as $link ) {
		if ( (int) $link['product_id'] === $id ) {
			return $link;
		}
	}

	return null;
}

/** Everything that could write products, as the shop's runners would: sync, import, changes, every queued action of the group. */
function r18_work(): array {
	global $wpdb;

	Sync::run();
	Import::start( 'microline' );
	Import::changes( 'microline' );
	$imports = r10_imports();
	$jobs    = r10_jobs();
	$other   = 0;

	for ( $guard = 0; $guard < 200; ++$guard ) {
		$id = (int) $wpdb->get_var(
			"SELECT a.action_id FROM {$wpdb->actionscheduler_actions} a JOIN {$wpdb->actionscheduler_groups} g ON g.group_id = a.group_id
			WHERE g.slug = 'connect-by-code' AND a.status = 'pending' AND a.scheduled_date_gmt <= UTC_TIMESTAMP() AND a.hook NOT IN ('cbc_sync', 'cbc_hub_schedule') ORDER BY a.action_id LIMIT 1"
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( 0 === $id ) {
			break;
		}

		r10_process( $id, 'cbc-r18' );
		r10_clear_caches();
		++$other;
	}

	Sync::run();
	wp_cache_flush();

	return array( 'imports' => $imports, 'jobs' => count( $jobs ), 'other' => $other );
}

function r18_page( string $supplier, string $tab ): string {
	global $wpdb;

	$user = (int) $wpdb->get_var( "SELECT u.ID FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE '%administrator%' ORDER BY u.ID LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	wp_set_current_user( $user );
	$_GET = array(
		'page'     => 'connect-by-code-supplier',
		'supplier' => $supplier,
		'tab'      => $tab,
	);
	ob_start();
	( new ConnectByCode\Admin\Admin() )->render();
	$page = (string) ob_get_clean();
	wp_set_current_user( 0 );
	$_GET = array();

	return $page;
}

$source = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/source.json' ), true );
$real   = (array) json_decode( (string) file_get_contents( R10_FEEDS . '/settings.json' ), true );
$keep   = array_intersect_key( $real, array_flip( array( 'woo', 'fields', 'intake' ) ) );
$creds  = array(
	'access'       => 'login',
	'customer_key' => 'R18SANDBOX',
	'password'     => 'sandbox-r18',
);
update_option( 'cbc_margins', array( 'microline' => (array) json_decode( (string) file_get_contents( R10_FEEDS . '/margins.json' ), true ) ) );

// --- 0. V1 as the pilot had it: connected, first import, links. One shop product carries another SKU and
// the EAN of an item of the choice (it must never be joined to that item). ---
r10_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => $creds ) );
r10_jobs();

if ( 'ready' !== ( r10_catalog( 'microline' )['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/microline/catalog' );
	r10_jobs();
}

$rows = r15_catalog_rows( 'microline' );
$twin = '';

foreach ( $rows as $sku => $row ) {
	$content = (array) json_decode( (string) $row['content'], true );

	if ( in_array( $row['category_id'], R18_CHOICE, true ) && (int) $row['available'] > 0 && 13 === strlen( (string) $row['ean'] ) && array() !== (array) ( $content['image'] ?? array() ) ) {
		$twin = (string) $sku;
		break;
	}
}

$own = new WC_Product_Simple();
$own->set_name( 'Proizvod trgovine (isti EAN, drugi SKU)' );
$own->set_sku( 'PILOT-OWN-1' );
$own->set_global_unique_id( (string) $rows[ $twin ]['ean'] );
$own->set_regular_price( '99.00' );
$own->set_status( 'publish' );
$own_id = $own->save();

r10_stored_fields( 'microline', (array) ( $keep['fields'] ?? array() ) ); // The shop's mapping as stored before 2.1.8.
r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => R18_CHOICE ) + $keep );
r10_jobs();
Sources::save( 'microline', array( 'categories' => count( R18_CHOICE ), 'saved_at' => time(), 'logo' => '' ) + $source );
Import::start( 'microline' );
r10_imports();
wp_cache_flush();

$links = r15_links( 'microline' );
r10_check( '' !== $twin && count( $links ) >= 10, 'polazno stanje V1: povezani proizvodi', count( $links ) . ' veza; EAN blizanac ' . $twin );
r10_check( ! isset( $links[ $twin ] ) && null === r18_links_of( $own_id ), 'proizvod trgovine s istim EAN-om i drugim SKU-om nije spojen s artiklom dobavljača (pravilo „Ostavi ih”)', 'blizanac ' . $twin );
r10_check( 0 === (int) wc_get_product_id_by_sku( $twin ), 'za artikl s istim EAN-om nije stvoren drugi proizvod', (string) wc_get_product_id_by_sku( $twin ) );
$own_before = r18_products()[ $own_id ];

// --- 1. The pilot: the local connection (categories, mapping, catalog) is gone, V1's links and supplier
// entry stay, no V1 token, Zaustavi V1's hold stands. ---
Hub_Connections::remove( r10_id( 'microline' ) );
update_option( Sync_Hold::OPTION, '1', false );
wp_cache_flush();
$before_products = r18_products();
$before_links    = r18_links();
r10_check( 0 === r10_id( 'microline' ) && count( $before_links ) === count( $links ) && Sync_Hold::active() && 'none' === V1_Hub::state()['status'], 'stanje pilota: bez lokalne veze, V1 veze i dobavljač ostaju, zaštita aktivna, prijenos „none”', count( $before_links ) . ' veza' );

// Nothing configured yet: every runner of the shop, as often as it would run.
$work = r18_work();
r10_check( r18_products() === $before_products && r18_links() === $before_links, 'zaštita, prije povezivanja: nijedan proizvod nije stvoren, promijenjen ni uklonjen', wp_json_encode( $work ) );

// --- 2. Connecting again under the same supplier id (the Povezivanje tab's call), catalog, categories. ---
$page = r18_page( 'microline', 'connection' );
r10_check( str_contains( $page, 'cbc-wizard-form' ), 'stranica dobavljača: kartica Povezivanje je dostupna (obrazac pristupnih podataka)' );
$saved = r10_call( 'POST', '/v1/connections', array( 'supplier' => 'microline', 'credentials' => $creds ) );
$asked = r15_requests();
$early = r10_jobs( 5 );
echo 'INFO  ponovno povezivanje odmah: ' . wp_json_encode( array( 'jobs' => $early, 'novi zahtjevi' => array_diff_assoc( r15_requests(), $asked ) ) ) . "\n";
Db::run( 'UPDATE {calls} SET allowed_at = 0, lease_until = 0, attempt_at = GREATEST(attempt_at, 7200) - 7200, previous_at = GREATEST(previous_at, 7200) - 7200' ); // The interval passes.
r10_jobs();

if ( 'ready' !== ( r10_catalog( 'microline' )['status'] ?? '' ) ) {
	r10_call( 'POST', '/v1/connections/microline/catalog' );
	r10_jobs();
}

$conn = Db::row( 'SELECT status FROM {connections} WHERE supplier = ?', array( 'microline' ) );
$view = r10_call( 'GET', '/v1/connections/microline/catalog' );
r10_check( ! isset( $saved['error'] ) && 'connected' === ( $conn['status'] ?? '' ), 'zaštita: ponovno povezivanje pod istom oznakom radi', wp_json_encode( $conn ) );
r10_check( 'ready' === ( $view['catalog']['status'] ?? '' ) && count( $view['categories'] ?? array() ) > 10 && (int) Db::value( 'SELECT COUNT(*) FROM {catalog_categories} WHERE connection_id = ?', array( r10_id( 'microline' ) ) ) > 10, 'zaštita: katalog i popis kategorija dostupni', ( $view['catalog']['status'] ?? '' ) . ', ' . count( $view['categories'] ?? array() ) . ' kategorija' );
r10_check( (int) Db::value( 'SELECT COUNT(*) FROM {catalog_fields} WHERE connection_id = ?', array( r10_id( 'microline' ) ) ) > 20, 'zaštita: izvorna polja za mapiranje dostupna' );

// The shop's settings save while the hold stands. Mapping alone is refused as in V1 (categories and
// mapping are saved together): the connection stays without categories until then.
$mapped = r10_call( 'POST', '/v1/connections/microline/settings', $keep );
Settings::save( array( 'excluded' => Settings::LEAVE ) );
Settings::reread();
$rules  = Settings::LEAVE === Settings::get()['excluded'];
r10_check( $rules, 'zaštita: postavke trgovine se spremaju' );
r10_check( 'Odaberi barem jednu kategoriju.' === ( $mapped['error']['message'] ?? $mapped['error'] ?? '' ) || ! isset( $mapped['error'] ), 'mapiranje bez kategorija: pravilo V1 (kategorije i mapiranje se spremaju zajedno)', wp_json_encode( $mapped['error'] ?? null ) );
Settings::save( array( 'excluded' => Settings::DELETE ) ); // Back to the default: the hold alone must protect.
Settings::reread();

$work = r18_work();
r10_check( r18_products() === $before_products && r18_links() === $before_links, 'zaštita, povezano bez kategorija (zadano „Trajno obriši”): proizvodi se ne tretiraju kao nestali ni izvan odabira, ništa se ne mijenja', wp_json_encode( $work ) );

// Categories chosen again, as on the hub: still nothing is written while the hold stands.
$chosen = r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => R18_CHOICE ) + $keep );
$work   = r18_work();
r10_check( ! isset( $chosen['error'] ), 'zaštita: kategorije i mapiranje spremljeni', wp_json_encode( $chosen['error'] ?? null ) );
r10_check( r18_products() === $before_products && r18_links() === $before_links, 'zaštita, kategorije ponovno odabrane: i dalje nijedan upis u WooCommerce', wp_json_encode( $work ) );
r10_check( array() === array_diff_key( r15_requests(), array_flip( array( 'api:ItemListAndData', 'api:PriceList', 'api:ItemData', 'api:ItemData(artikl)', 'photo-refused' ) ) ), 'zahtjevi samo prema spremljenim kopijama u testu', wp_json_encode( r15_requests() ) );

// --- 3. Release (the owner's WP-CLI): the same products, the same IDs, nothing removed or doubled. ---
delete_option( Sync_Hold::OPTION );
delete_option( Sync_Hold::PRIOR );
wp_cache_flush();
$work  = r18_work();
$after = r18_products();
$gone  = array_diff_key( $before_products, $after );
$moved = array_filter( $before_products, static fn( $p ) => isset( $after[ $p['ID'] ] ) && $after[ $p['ID'] ]['post_status'] !== $p['post_status'] );
$skus  = array_count_values( array_filter( array_column( $after, 'sku' ) ) );
r10_check( r18_links() === $before_links, 'nakon otpuštanja: sve V1 veze iste (dobavljač, SKU, ID proizvoda)', count( r18_links() ) . ' veza; ' . wp_json_encode( $work ) );
r10_check( array() === $gone && array() === $moved, 'nakon otpuštanja: nijedan proizvod uklonjen ni premješten (status)', count( $gone ) . ' uklonjeno, ' . count( $moved ) . ' promijenjen status' );
r10_check( array() === array_filter( $skus, static fn( $n ) => $n > 1 ) && count( $after ) === count( $before_products ), 'nakon otpuštanja: bez duplikata (svaki SKU jednom, isti broj proizvoda)', count( $after ) . ' / ' . count( $before_products ) );
r10_check( $after[ $own_id ] === $own_before && 0 === (int) wc_get_product_id_by_sku( $twin ), 'nakon otpuštanja: proizvod trgovine s istim EAN-om netaknut i nije spojen', 'blizanac ' . $twin );

// --- 4. Without the hold an empty category choice cannot be saved (V1 rule): no product leaves for that. ---
$sample = array_column( r18_links(), 'product_id' );
$empty  = r10_call( 'POST', '/v1/connections/microline/settings', array( 'categories' => array() ) + $keep );
r18_work();
$last = r18_products();
$hit  = count( array_filter( $sample, static fn( $id ) => ! isset( $last[ $id ] ) || 'publish' !== $last[ $id ]['post_status'] ) );
r10_check( isset( $empty['error'] ) && 0 === $hit, 'bez zaštite: prazan odabir kategorija se odbija, nijedan povezani proizvod uklonjen ni izvan objave', $hit . ' od ' . count( $sample ) );

r10_summary();
