<?php
/**
 * R16: V1 → 2.1.0 on a copy of the real V1 store and of the old hub (korak-r16.sh). One phase per call:
 * wp eval-file v1.php PHASE. Secrets are never printed: credentials, keys and tokens only as equal or not.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;
use ConnectByCode\Migration\V1_Hub;

if ( ! defined( 'R16_DIR' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r16.' ) || realpath( (string) getcwd() ) !== realpath( R16_DIR ) ) {
	echo "FAIL  R16 radi samo u izoliranom WordPressu korak-r16.sh\n";
	exit( 1 );
}

global $wpdb;

$GLOBALS['r16_ok']   = 0;
$GLOBALS['r16_fail'] = 0;

function r16_check( bool $ok, string $label, string $detail = '' ): void {
	echo ( $ok ? 'OK    ' : 'FAIL  ' ) . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
	++$GLOBALS[ $ok ? 'r16_ok' : 'r16_fail' ];
}

function r16_info( string $text ): void {
	echo 'INFO  ' . $text . "\n";
}

/** Requests of the log from line $from on, by kind. */
function r16_requests( int $from = 0 ): array {
	$out = array();

	foreach ( array_slice( is_file( R16_DIR . '/requests.log' ) ? (array) file( R16_DIR . '/requests.log' ) : array(), $from ) as $line ) {
		$kind         = (string) ( json_decode( $line, true )['kind'] ?? '' );
		$out[ $kind ] = ( $out[ $kind ] ?? 0 ) + 1;
	}

	return $out;
}

function r16_mark(): int {
	return is_file( R16_DIR . '/requests.log' ) ? count( (array) file( R16_DIR . '/requests.log' ) ) : 0;
}

function r16_text( array $counts ): string {
	ksort( $counts );

	return (string) wp_json_encode( $counts );
}

/** The V1 secret's key and token, as fingerprints. */
function r16_license(): array {
	$stored = get_option( 'cbc_hub_site' );
	$data   = is_array( $stored ) ? json_decode( ConnectByCode\Support\Crypto::decrypt( (string) ( $stored['secret'] ?? '' ) ), true ) : null;

	return array(
		'key'   => is_array( $data ) && '' !== (string) ( $data['key'] ?? '' ) ? hash( 'sha256', (string) $data['key'] ) : '',
		'token' => is_array( $data ) && '' !== (string) ( $data['token'] ?? '' ) ? hash( 'sha256', (string) $data['token'] ) : '',
		'host'  => is_array( $stored ) ? (string) ( $stored['host'] ?? '' ) : '',
	);
}

/** @return array<string, string> What has to stay the same, part by part (hashes and counts). */
function r16_snapshot(): array {
	global $wpdb;

	$links = $wpdb->prefix . 'cbc_products';
	$ids   = "SELECT product_id FROM {$links} WHERE product_id > 0";
	$h     = static fn ( $rows ): string => md5( (string) wp_json_encode( $rows ) );
	$out   = array(
		'products'   => $h( $wpdb->get_results( "SELECT ID, post_type, post_status, post_parent FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') ORDER BY ID", ARRAY_N ) ),
		'variations' => (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product_variation'" ),
		'links'      => $h( $wpdb->get_results( "SELECT supplier, sku, product_id, owner, winner FROM {$links} ORDER BY supplier, sku", ARRAY_N ) ),
		'terms'      => $h( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}cbc_terms ORDER BY 1, 2", ARRAY_N ) ),
		'prices'     => $h( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$ids}) AND meta_key IN ('_price','_regular_price','_sale_price','_stock','_stock_status','_sku','_manage_stock') ORDER BY 1, 2", ARRAY_N ) ),
		'photos'     => $h( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$ids}) AND meta_key IN ('_thumbnail_id','_product_image_gallery','_cbc_image_url') ORDER BY 1, 2", ARRAY_N ) ),
		'attachments' => (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_cbc_source_url'" ),
		'locks'      => $h( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_cbc_locked','_cbc_prices_only') ORDER BY 1, 2", ARRAY_N ) ),
		'categories' => $h( $wpdb->get_results( "SELECT tr.object_id, tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' WHERE tr.object_id IN ({$ids}) ORDER BY 1, 2", ARRAY_N ) ),
		'orders'     => $h( $wpdb->get_results( "SELECT i.order_id, m.meta_key, m.meta_value FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id AND m.meta_key IN ('_product_id','_variation_id','_qty') ORDER BY 1, 2, 3", ARRAY_N ) ),
	);

	foreach ( array( 'cbc_settings', 'cbc_sources', 'cbc_margins', 'cbc_supplier_rhythm', 'cbc_plugin_settings' ) as $option ) {
		$out[ $option ] = $h( get_option( $option, null ) );
	}

	$license            = r16_license();
	$out['license_key'] = $license['key'];
	$out['license_host'] = $license['host'];

	return $out;
}

function r16_save( string $name ): void {
	file_put_contents( R16_DIR . '/snap-' . $name . '.json', wp_json_encode( r16_snapshot() ) );
}

/** Compares the stored snapshot with now; $except: parts that may differ, by design of the phase. */
function r16_same( string $name, string $label, array $except = array() ): void {
	$before = is_file( R16_DIR . '/snap-' . $name . '.json' ) ? (array) json_decode( (string) file_get_contents( R16_DIR . '/snap-' . $name . '.json' ), true ) : array();
	$now    = r16_snapshot();
	$diff   = array() === $before ? array( 'snimka ' . $name . ' ne postoji' ) : array();

	foreach ( $before as $part => $value ) {
		if ( ! in_array( $part, $except, true ) && ( $now[ $part ] ?? null ) !== $value ) {
			$diff[] = $part;
		}
	}

	r16_check( array() === $diff, $label, array() === $diff ? count( $before ) - count( $except ) . ' dijelova' : 'razlika: ' . implode( ', ', $diff ) );
}

/** The copy of the hub, read-only through the sandbox client (its own database in the same server). */
function r16_hub( string $sql ): array {
	global $wpdb;

	return (array) $wpdb->get_results( str_replace( '{hub}', 'cbc_hub', $sql ), ARRAY_A );
}

/** The Settings page as an administrator (or another role) sees it. */
function r16_settings_page( string $role = 'administrator' ): string {
	global $wpdb;

	$user = (int) $wpdb->get_var( $wpdb->prepare( "SELECT u.ID FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE %s ORDER BY u.ID LIMIT 1", '%' . $wpdb->esc_like( $role ) . '%' ) );

	if ( 0 === $user && 'administrator' !== $role ) {
		$user = wp_insert_user( array( 'user_login' => 'r16-' . $role, 'user_pass' => wp_generate_password(), 'user_email' => 'r16-' . $role . '@example.invalid', 'role' => $role ) );
		get_user_by( 'id', $user )->add_cap( ConnectByCode\Admin\Admin::CAPABILITY );
	}

	wp_set_current_user( $user );
	$_GET = array( 'page' => 'connect-by-code-settings' );
	ob_start();
	( new ConnectByCode\Admin\Admin() )->render();
	$page = (string) ob_get_clean();
	wp_set_current_user( 0 );
	$_GET = array();

	return $page;
}

function r16_state(): array {
	wp_cache_delete( V1_Hub::OPTION, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$state = new ReflectionProperty( V1_Hub::class, 'state' );
	$state->setAccessible( true ); // PHP 8.0 (from 8.1 it does nothing).
	$state->setValue( null, null );

	return V1_Hub::state();
}

/** Action Scheduler jobs of the local hub, run until none is due (the test runs them; WP-Cron is off). */
function r16_jobs( int $guard = 200 ): array {
	global $wpdb;

	$ran = array();

	while ( $guard-- > 0 ) {
		$id = (int) $wpdb->get_var( "SELECT action_id FROM {$wpdb->actionscheduler_actions} WHERE hook LIKE 'cbc\\_hub\\_%' AND hook <> 'cbc_hub_schedule' AND status = 'pending' ORDER BY priority, scheduled_date_gmt, action_id LIMIT 1" ); // phpcs:ignore

		if ( 0 === $id ) {
			break;
		}

		ActionScheduler_QueueRunner::instance()->process_action( $id, 'cbc-r16' );
		$ran[] = substr( (string) ActionScheduler::store()->fetch_action( (string) $id )->get_hook(), 8 ) . ':' . ActionScheduler::store()->get_status( (string) $id );
	}

	return $ran;
}

function r16_imports( int $guard = 400 ): int {
	$ran = 0;

	while ( $ran < $guard ) {
		$ids = as_get_scheduled_actions( array( 'hook' => 'cbc_import', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1, 'orderby' => 'date', 'order' => 'ASC' ), 'ids' );

		if ( array() === $ids ) {
			break;
		}

		ActionScheduler::runner()->process_action( (int) $ids[0], 'cbc-r16' );
		++$ran;
	}

	return $ran;
}

/** Moves the move's quiet window back, instead of waiting 16 minutes. */
function r16_rewind(): void {
	$state             = r16_state();
	$state['quiet_at']    = (int) ( $state['quiet_at'] ?? time() ) - 961;
	$state['guard_until'] = (int) ( $state['guard_until'] ?? time() ) - 961;
	update_option( V1_Hub::OPTION, $state, false );
	r16_state();
}

$phase = (string) ( $args[0] ?? '' );

switch ( $phase ) {
	case 'seed':
		if ( ! class_exists( ConnectByCode\Support\Crypto::class ) ) { // V1 is still the code: only its decryption is read.
			define( 'CBC_PATH', WP_PLUGIN_DIR . '/connect-by-code/' );
			require_once CBC_PATH . 'includes/class-autoloader.php';
			ConnectByCode\Autoloader::register();
		}

		// Before 2.1.0 ever runs (--skip-plugins=connect-by-code): an order of two linked products, and one
		// product as V1 0.4 left it (remote photo URL, no attachment), so both paths are covered.
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT c.product_id FROM {$wpdb->prefix}cbc_products c JOIN {$wpdb->posts} p ON p.ID = c.product_id AND p.post_type = 'product' AND p.post_status = 'publish' WHERE c.supplier = 'microline' ORDER BY c.product_id LIMIT 3" ) );
		$order = wc_create_order();
		$order->add_product( wc_get_product( $ids[0] ), 2 );
		$order->add_product( wc_get_product( $ids[1] ), 1 );
		$order->calculate_totals();
		$order->save();

		$legacy = $ids[2];
		$thumb  = (int) get_post_meta( $legacy, '_thumbnail_id', true );
		$url    = $thumb > 0 ? (string) get_post_meta( $thumb, '_cbc_source_url', true ) : '';
		update_post_meta( $legacy, '_cbc_image_url', '' !== $url ? $url : 'https://www.microline.hr/slike/r16-legacy.jpg' );
		delete_post_meta( $legacy, '_thumbnail_id' );
		file_put_contents( R16_DIR . '/legacy-product', (string) $legacy );

		// This store kept stock as a status only. To cover local sales the copy is put where V1 with quantities
		// would have left it: the per-supplier checkbox on, and each linked product carrying the quantity V1
		// wrote last (the link row's stock), saved through WooCommerce as V1 did.
		$sources = (array) get_option( 'cbc_sources', array() );

		foreach ( array( 'asbis', 'microline', 'also' ) as $supplier ) {
			if ( isset( $sources[ $supplier ] ) && is_array( $sources[ $supplier ] ) ) {
				$sources[ $supplier ]['import_quantity'] = true;
			}
		}

		update_option( 'cbc_sources', $sources );
		$stocked = 0;

		foreach ( $wpdb->get_results( "SELECT c.product_id, c.stock FROM {$wpdb->prefix}cbc_products c WHERE c.supplier IN ('asbis','microline','also') AND c.stock IS NOT NULL AND c.winner = 1 AND c.product_id > 0", ARRAY_A ) as $row ) {
			$product = wc_get_product( (int) $row['product_id'] );

			if ( $product instanceof WC_Product && ! $product->is_type( 'variable' ) ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( max( 0, (int) $row['stock'] ) + 3 );
				$product->save();
				++$stocked;
			}
		}

		r16_info( 'V1 s količinama: ' . $stocked . ' proizvoda (količina V1 + 3 lokalno, kao nakon povrata)' );

		// As on the hub copy: ASBIS, MICROLINE and ALSO work, the shop paused MSAN and its own supplier.
		$site           = get_option( 'cbc_hub_site' );
		$site['paused'] = array_diff_key( (array) ( $site['paused'] ?? array() ), array_flip( array( 'asbis', 'microline', 'also' ) ) );
		update_option( 'cbc_hub_site', $site, false );
		r16_info( 'V1 lokalno pauzirani: ' . wp_json_encode( $site['paused'] ) );
		file_put_contents( R16_DIR . '/order', (string) $order->get_id() );
		$links = array();

		foreach ( $wpdb->get_results( "SELECT supplier, sku, product_id FROM {$wpdb->prefix}cbc_products", ARRAY_A ) as $link ) {
			$links[ $link['supplier'] . '|' . $link['sku'] ] = (int) $link['product_id'];
		}

		file_put_contents( R16_DIR . '/links-v1.json', wp_json_encode( $links ) );
		r16_save( 'v1' );
		r16_info( 'V1: ' . count( $wpdb->get_col( "SELECT 1 FROM {$wpdb->prefix}cbc_products" ) ) . ' veza, narudžba ' . $order->get_id() . ', proizvod s udaljenom fotografijom ' . $legacy );
		break;

	case 'first-load':
		$state = r16_state();
		r16_check( 'pending' === $state['status'], 'nakon nadogradnje prijenos čeka (V1 token, bez lokalnih veza)', (string) $state['status'] );
		r16_check( ConnectByCode\Migration\Sync_Hold::active(), 'sinkronizacija stoji dok prijenos ne završi' );
		r16_check( array() === Connections::all(), 'nema lokalnih veza dobavljača prije prijenosa' );
		ConnectByCode\License\License::refresh();
		$license = r16_license();
		r16_check( ConnectByCode\License\License::is_active(), 'licenca aktivna nakon provjere (isti ključ)' );
		r16_check( '' !== $license['token'], 'V1 token za stari poslužitelj ostaje nakon provjere licence (prijenos i povratak na V1)' );
		r16_same( 'v1', 'podaci trgovine nepromijenjeni nakon nadogradnje i provjere licence' );
		break;

	case 'export-off':
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		r16_check( 'export_off' === ( $result['error'] ?? '' ), 'stari poslužitelj bez izvoza: prijenos čeka', (string) wp_json_encode( $result ) );
		r16_check( 'pending' === $state['status'] && ConnectByCode\Migration\Sync_Hold::active(), 'stanje ostaje pending, sinkronizacija stoji' );
		r16_check( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_logs WHERE event = 'migration.error'" ), 'jedan zapis u logu (migration.error)' );
		r16_check( array( 'hub:GET' => 1 ) === r16_requests( $mark ), 'samo jedan zahtjev, GET izvoza', r16_text( r16_requests( $mark ) ) );
		break;

	case 'dry':
		$mark   = r16_mark();
		$report = V1_Hub::plan();
		file_put_contents( R16_DIR . '/report.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
		r16_check( empty( $report['error'] ), 'dry-run: izvoz pročitan', (string) ( $report['error'] ?? '' ) );
		r16_check( 5 === count( (array) ( $report['suppliers'] ?? array() ) ), 'dry-run: 5 veza na starom poslužitelju', (string) count( (array) ( $report['suppliers'] ?? array() ) ) );

		foreach ( (array) ( $report['suppliers'] ?? array() ) as $supplier => $row ) {
			r16_info( sprintf( 'dry-run %s: status %s, pauza %s, tajni %d, polja obrasca %d, kategorija %d, kategorija u Woo %d, mapiranih polja %d, poziva %d', $supplier, $row['status'], '' === $row['paused'] ? '-' : $row['paused'], $row['secrets'], $row['form'], $row['categories'], $row['woo'], $row['fields'], $row['calls'] ) );
		}

		r16_info( 'dry-run veze: ' . wp_json_encode( $report['links'] ?? array() ) );
		r16_info( 'dry-run preskočeno: ' . wp_json_encode( $report['skipped'] ?? array() ) . '; napomene: ' . wp_json_encode( $report['notes'] ?? array() ) );
		r16_check( array( 'hub:GET' => 1 ) === r16_requests( $mark ), 'dry-run: jedan GET izvoza, nijedan POST ni zahtjev dobavljaču', r16_text( r16_requests( $mark ) ) );
		r16_check( 'pending' === r16_state()['status'] && array() === Connections::all(), 'dry-run ništa ne upisuje (stanje, lokalne veze)' );
		r16_same( 'v1', 'dry-run: podaci trgovine nepromijenjeni' );
		break;

	case 'lock':
		// Holds the move's lock in this process for a while, so another run sees it busy.
		$lock = new ReflectionMethod( V1_Hub::class, 'lock_name' );
		$lock->setAccessible( true );
		$name = $lock->invoke( null );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		touch( R16_DIR . '/locked' );
		sleep( 12 );
		break;

	case 'busy':
		$mark   = r16_mark();
		$result = V1_Hub::run();
		r16_check( 'busy' === ( $result['error'] ?? '' ), 'drugi istodobni prijenos odbijen (brava)', (string) wp_json_encode( $result ) );
		r16_check( array() === r16_requests( $mark ), 'odbijeni prijenos ne šalje nijedan zahtjev' );
		break;

	case 'crash-pause':
		// The process dies right after the hub answered the first pause.
		$GLOBALS['r16_pauses'] = 0;
		add_action(
			'http_api_debug',
			static function ( $response, $context, $class, $args, $url ) {
				if ( 'POST' === ( $args['method'] ?? '' ) && str_contains( (string) $url, '/pause' ) && 1 === ++$GLOBALS['r16_pauses'] ) {
					echo "INFO  proces prekinut nakon prve pauze na starom poslužitelju\n";
					exit( 0 );
				}
			},
			10,
			5
		);
		V1_Hub::run();
		break;

	case 'after-crash-pause':
		$state = r16_state();
		r16_check( 'pausing' === $state['status'] && 1 === count( (array) $state['ours'] ), 'prekid: stanje pausing, zabilježena jedna pauza', $state['status'] . ' ' . count( (array) ( $state['ours'] ?? array() ) ) );
		r16_check( array() === Connections::all(), 'prekid: ništa nije upisano lokalno' );
		r16_check( ConnectByCode\Migration\Sync_Hold::active() && V1_Hub::wait() > 0, 'prekid: sinkronizacija i pozivi dobavljaču čekaju' );
		break;

	case 'transit-orders':
		// Orders while the shop is moving (syncs wait): one piece of each of up to 20 linked products with
		// managed stock and one offer. WooCommerce takes the stock down once; the first sync must keep it.
		$rows = $wpdb->get_results(
			"SELECT c.supplier, c.sku, c.product_id, c.stock FROM {$wpdb->prefix}cbc_products c
			JOIN {$wpdb->posts} p ON p.ID = c.product_id AND p.post_type = 'product' AND p.post_status = 'publish'
			JOIN {$wpdb->postmeta} m ON m.post_id = c.product_id AND m.meta_key = '_manage_stock' AND m.meta_value = 'yes'
			JOIN {$wpdb->postmeta} q ON q.post_id = c.product_id AND q.meta_key = '_stock' AND q.meta_value > 1
			WHERE c.supplier IN ('asbis','microline','also') AND c.stock IS NOT NULL AND c.winner = 1
			AND (SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products o WHERE o.product_id = c.product_id) = 1
			ORDER BY c.supplier, c.product_id LIMIT 20",
			ARRAY_A
		);
		$order = wc_create_order();
		$want  = array();

		foreach ( $rows as $row ) {
			$product = wc_get_product( (int) $row['product_id'] );
			$want[ (int) $row['product_id'] ] = array(
				'supplier' => $row['supplier'],
				'sku'      => $row['sku'],
				'v1'       => (int) $row['stock'],
				'before'   => (int) $product->get_stock_quantity(),
			);
			$order->add_product( $product, 1 );
		}

		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		wc_maybe_reduce_stock_levels( $order->get_id() );
		wc_maybe_reduce_stock_levels( $order->get_id() );
		$once = true;

		foreach ( $want as $id => $row ) {
			wp_cache_delete( $id, 'post_meta' );
			$want[ $id ]['sold'] = (int) wc_get_product( $id )->get_stock_quantity();
			$once                = $once && $want[ $id ]['sold'] === $row['before'] - 1;
		}

		r16_check( count( $want ) >= 5, 'narudžba tijekom prijelaza: proizvodi s vođenom zalihom', count( $want ) . ' proizvoda' );
		r16_check( $once, 'narudžba tijekom prijelaza umanjuje zalihu točno jednom' );
		file_put_contents( R16_DIR . '/transit.json', wp_json_encode( $want ) );
		// The move is compared with the shop as it stands now, sales included.
		r16_save( 'v1' );
		break;

	case 'settle-wait':
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		r16_check( 'settling' === ( $result['status'] ?? '' ) && 'imported' === $state['status'], 'prije potvrde mirnog starog poslužitelja prijenos ne završava', (string) wp_json_encode( $result ) );
		r16_check( array() === r16_requests( $mark ), 'unutar zaštitnog prozora nijedan zahtjev (ni izvoz)', r16_text( r16_requests( $mark ) ) );
		r16_check( ConnectByCode\Migration\Sync_Hold::active() && V1_Hub::wait() > 0, 'sinkronizacija i pozivi dobavljaču čekaju' );
		$mark = r16_mark();
		Catalogs::queue( (int) Connections::find( 'microline' )['id'] );
		$ran = r16_jobs( 5 );
		r16_check( 0 === ( r16_requests( $mark )['supplier'] ?? 0 ) + ( r16_requests( $mark )['supplier-blocked'] ?? 0 ), 'osvježavanje prije potvrde ne šalje zahtjev dobavljaču', implode( ', ', $ran ) . ' ' . r16_text( r16_requests( $mark ) ) );
		break;

	case 'settle-change':
		// A hub job that still worked after the pause: it called the supplier after the last read.
		r16_rewind();
		$wpdb->query( "UPDATE cbc_hub.supplier_calls SET called_at = UTC_TIMESTAMP() WHERE connection_id = (SELECT id FROM cbc_hub.connections WHERE site_id = 8 AND supplier = 'microline') LIMIT 1" ); // phpcs:ignore
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		$last   = (int) Db::value( 'SELECT MAX(c.attempt_at) FROM {calls} c WHERE c.connection_id = ?', array( (int) Connections::find( 'microline' )['id'] ) );
		r16_check( 'settling' === ( $result['status'] ?? '' ) && 1 === (int) ( $state['settled'] ?? 0 ), 'kasna promjena na starom poslužitelju: preuzeta, prozor kreće ispočetka', (string) wp_json_encode( $result ) );
		r16_check( $last >= time() - 30, 'kasni poziv starog poslužitelja vrijedi lokalno (interval dobavljača)', ( time() - $last ) . ' s' );
		r16_check( V1_Hub::wait() > 0 && (int) $state['guard_until'] > time() + 900, 'pozivi dobavljaču čekaju novi zaštitni rok' );
		r16_check( array( 'hub:GET' => 1 ) === r16_requests( $mark ), 'jedan GET izvoza, bez nove pauze', r16_text( r16_requests( $mark ) ) );
		break;

	case 'settle-busy':
		// The hub reports a worker still on a paused connection (its job was marked failed, the process runs on):
		// nothing it keeps has changed yet, still the move does not finish and the window starts again.
		r16_rewind();
		$wpdb->query( "INSERT INTO cbc_hub.workers (id, host, pid, started_at, seen_at, connection_id) SELECT 'r16-worker', 'r16', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), id FROM cbc_hub.connections WHERE site_id = 8 AND supplier = 'asbis'" ); // phpcs:ignore
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		r16_check( 'settling' === ( $result['status'] ?? '' ) && 1 === (int) ( $state['busy'] ?? 0 ) && (int) $state['guard_until'] > time() + 900, 'radnik starog poslužitelja još radi (busy): prijenos ne završava, prozor ispočetka', (string) wp_json_encode( $result ) );
		r16_check( array( 'hub:GET' => 1 ) === r16_requests( $mark ), 'jedan GET izvoza', r16_text( r16_requests( $mark ) ) );
		// The worker ends (row cleared as Worker::working( 0 ) does).
		$wpdb->query( "UPDATE cbc_hub.workers SET connection_id = NULL WHERE id = 'r16-worker'" ); // phpcs:ignore
		break;

	case 'settle-done':
		r16_rewind();
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		file_put_contents( R16_DIR . '/report-run.json', wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		r16_check( 'done' === ( $result['status'] ?? '' ) && 'done' === $state['status'], 'stari poslužitelj miran cijeli prozor: prijenos završen', (string) wp_json_encode( $result['error'] ?? $result['status'] ?? '' ) );
		r16_check( array( 'hub:GET' => 1 ) === r16_requests( $mark ), 'potvrda: jedan GET izvoza', r16_text( r16_requests( $mark ) ) );
		r16_info( 'oznake zalihe: ' . wp_json_encode( $state['stock'] ?? null ) );
		break;

	case 'fail-import':
		// The second connection's row fails in the database (a trigger of the test copy): mid-transaction.
		$result = V1_Hub::run();
		r16_check( 'import' === ( $result['error'] ?? '' ), 'greška usred upisa veza vraća grešku i ostavlja korak za ponovno', (string) wp_json_encode( $result ) );
		break;

	case 'after-crash-import':
		$state = r16_state();
		r16_check( 'pausing' === $state['status'], 'prekid upisa: stanje ostaje pausing', (string) $state['status'] );
		r16_check( 0 === (int) Db::value( 'SELECT COUNT(*) FROM {connections}' ), 'prekid upisa: transakcija vraćena, nijedna djelomična veza' );
		r16_check( array() === r16_hub( "SELECT j.id FROM {hub}.jobs j WHERE j.status IN ('queued','running') AND JSON_EXTRACT(j.payload, '$.connection') IN (SELECT id FROM {hub}.connections WHERE site_id = 8)" ), 'stari poslužitelj nema poslova za ovu trgovinu' );
		break;

	case 'resume':
		$mark   = r16_mark();
		$result = V1_Hub::run();
		$state  = r16_state();
		r16_check( 'settling' === ( $result['status'] ?? '' ) && 'imported' === $state['status'] && 5 === count( Connections::all() ), 'nastavak: veze upisane, prijenos čeka potvrdu mirnog starog poslužitelja', (string) wp_json_encode( $result['error'] ?? $result['status'] ?? '' ) );
		$requests = r16_requests( $mark );
		r16_check( 0 === ( $requests['supplier'] ?? 0 ) + ( $requests['supplier-blocked'] ?? 0 ) + ( $requests['photo'] ?? 0 ) + ( $requests['photo-blocked'] ?? 0 ), 'prijenos ne šalje nijedan zahtjev dobavljaču', r16_text( $requests ) );
		r16_info( 'zahtjevi nastavka: ' . r16_text( $requests ) . '; pauzirao prijenos: ' . implode( ', ', (array) $state['ours'] ) );
		break;

	case 'done':
		$state  = r16_state();
		$export = json_decode( (string) file_get_contents( R16_DIR . '/export.json' ), true );
		$prior  = (array) json_decode( (string) file_get_contents( R16_DIR . '/prior.json' ), true );
		$rows   = Connections::all();
		r16_check( 5 === count( $rows ) && 5 === count( (array) $state['made'] ), 'lokalno 5 veza, sve upisao prijenos', count( $rows ) . '/' . count( (array) $state['made'] ) );

		foreach ( $export['connections'] as $connection ) {
			$row   = Connections::find( (string) $connection['supplier'] );
			$label = 'veza ' . $connection['supplier'];

			if ( null === $row ) {
				r16_check( false, $label . ' postoji' );
				continue;
			}

			$want = array_map( 'strval', array_filter( (array) $connection['credentials'], 'is_scalar' ) );
			$have = Connections::credentials( $row );
			$same = true;

			foreach ( $want as $key => $value ) {
				$same = $same && ( $have[ $key ] ?? null ) === $value;
			}

			$settings = json_decode( (string) $row['settings'], true );
			$paused   = 'manual' === (string) ( $prior[ $connection['supplier'] ] ?? '' ) || 'manual' === (string) ( ConnectByCode\License\License::paused()[ $connection['supplier'] ] ?? '' ) ? 1 : 0;

			r16_check( $same && count( $want ) > 0, $label . ': pristupni podaci jednaki starom poslužitelju (' . count( $want ) . ' ključeva, bez ispisa)' );
			r16_check( $settings === $connection['settings'], $label . ': mapiranje, kategorije i pravila jednaki' );
			r16_check( (array) $connection['form'] === Connections::form( $row ) || array() === (array) $connection['form'], $label . ': obrazac jednak' );
			r16_check( (int) $row['catalog_every'] === (int) $connection['schedule']['catalog_every'] && (int) $row['offers_every'] === (int) $connection['schedule']['offers_every'], $label . ': raspored jednak' );
			r16_check( $paused === (int) $row['paused'], $label . ': pauza kao prije prijenosa', $paused . '/' . $row['paused'] );
			r16_check( (int) $row['cert_expires_at'] === (int) $connection['cert_expires_at'] && (string) $row['status'] === (string) $connection['status'] && (int) strtotime( (string) $row['configured_at'] . ' UTC' ) === (int) $connection['configured_at'], $label . ': status, certifikat i konfiguracija jednaki' );
		}

		$hub = r16_hub( 'SELECT supplier, paused FROM {hub}.connections WHERE site_id = 8 ORDER BY supplier' );
		r16_check( 5 === count( array_filter( $hub, static fn ( $r ): bool => 1 === (int) $r['paused'] ) ), 'na starom poslužitelju svih 5 veza pauzirano' );
		r16_check( array() === r16_hub( "SELECT j.id FROM {hub}.jobs j WHERE j.status IN ('queued','running') AND JSON_EXTRACT(j.payload, '$.connection') IN (SELECT id FROM {hub}.connections WHERE site_id = 8)" ), 'stari poslužitelj nema čekajućih ni pokrenutih poslova za trgovinu' );
		$calls = (int) Db::value( "SELECT COUNT(*) FROM {calls} WHERE attempt_at > 0 AND kind = 'data'" );
		r16_check( $calls >= 10, 'vremena zadnjih poziva starog poslužitelja vrijede lokalno', $calls . ' poziva' );
		r16_check( ! ConnectByCode\Migration\Sync_Hold::active(), 'sinkronizacija opet radi' );
		r16_check( 0 === V1_Hub::wait() && 2 === (int) ( $state['settled'] ?? 0 ), 'pozivi dobavljaču tek nakon potvrđeno mirnog starog poslužitelja (kasna promjena i radnik)', V1_Hub::wait() . ' s' );
		$transit = (array) json_decode( (string) file_get_contents( R16_DIR . '/transit.json' ), true );
		$marked  = 0;

		foreach ( $transit as $id => $row ) {
			$marked += (string) $row['v1'] === (string) get_post_meta( (int) $id, ConnectByCode\Import\Product_Writer::STOCK_APPLIED, true ) ? 1 : 0;
		}

		r16_check( count( $transit ) === $marked, 'zadnja V1 količina dobavljača zapamćena kao oznaka zalihe', $marked . '/' . count( $transit ) . '; ' . wp_json_encode( $state['stock'] ?? null ) );
		r16_check( '' !== r16_license()['token'] && ConnectByCode\License\License::is_active(), 'licenca aktivna; V1 token čuvan za povratak' );
		r16_same( 'v1', 'proizvodi, ID-evi, veze, postavke, marže, kategorije, cijene, zalihe, fotografije, zaključavanja i narudžbe nepromijenjeni', array( 'photos' ) );

		$legacy = (int) file_get_contents( R16_DIR . '/legacy-product' );
		r16_check( '' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT hash FROM {$wpdb->prefix}cbc_products WHERE product_id = %d LIMIT 1", $legacy ) ), 'proizvod s udaljenom fotografijom čeka ponovni upis (fotografija u medijateku)' );
		r16_check( str_contains( wc_get_product( $legacy )->get_image(), (string) get_post_meta( $legacy, '_cbc_image_url', true ) ), 'udaljena fotografija i dalje vidljiva' );

		$admin = (int) $wpdb->get_var( "SELECT u.ID FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE '%administrator%' ORDER BY u.ID LIMIT 1" );
		wp_set_current_user( $admin );
		$_GET = array( 'page' => 'connect-by-code-settings' );
		ob_start();
		( new ConnectByCode\Admin\Admin() )->render();
		$page = (string) ob_get_clean();
		r16_check( str_contains( $page, 'Prijenos sa starog poslužitelja' ) && str_contains( $page, 'Preneseno dobavljača: 5' ) && ! str_contains( $page, 'Izvezi konfiguraciju' ), 'Postavke: stanje prijenosa (bez starog izvoza za V2)' );
		wp_set_current_user( 0 );
		$_GET = array();
		r16_save( 'done' );
		break;

	case 'again':
		$mark   = r16_mark();
		$before = md5( (string) wp_json_encode( Db::rows( 'SELECT id, supplier, credentials, settings, paused FROM {connections} ORDER BY id' ) ) );
		$result = V1_Hub::run();
		r16_check( 'done' === ( $result['status'] ?? '' ), 'ponovljeni prijenos: već gotov' );
		r16_check( $before === md5( (string) wp_json_encode( Db::rows( 'SELECT id, supplier, credentials, settings, paused FROM {connections} ORDER BY id' ) ) ), 'ponovljeni prijenos: bez duplikata i izmjena' );
		r16_check( array() === r16_requests( $mark ), 'ponovljeni prijenos: nijedan zahtjev' );
		r16_same( 'done', 'ponovljeni prijenos: podaci trgovine isti' );
		break;

	case 'sync':
		// After the guard (moved back here instead of waiting 16 minutes): the first local catalog of each
		// supplier from the saved copies, then the shop's change pass.
		$state                = r16_state();
		r16_check( 0 === V1_Hub::wait() && 'done' === $state['status'], 'nakon prijenosa pozivi dobavljaču smiju' );

		$custom = Connections::find( 'cda497af6' );
		$url    = (string) ( Connections::credentials( (array) $custom )['url'] ?? '' );
		file_put_contents( R16_DIR . '/custom-host', (string) wp_parse_url( $url, PHP_URL_HOST ) );
		touch( R16_DIR . '/suppliers-open' );

		$saves = 0;
		$new   = 0;
		add_action( 'woocommerce_update_product', static function () use ( &$saves ) { ++$saves; } );
		add_action( 'woocommerce_new_product', static function () use ( &$new ) { ++$new; } );
		$mark = r16_mark();

		foreach ( Connections::all() as $row ) {
			if ( (int) $row['paused'] ) {
				r16_info( 'veza ' . $row['supplier'] . ' je pauzirana kao prije prijenosa: bez osvježavanja' );
				continue;
			}

			Catalogs::queue( (int) $row['id'] );
		}

		$ran = r16_jobs();
		r16_info( 'poslovi: ' . implode( ', ', array_count_values( $ran ) ? array_map( static fn ( $k, $v ) => $k . '×' . $v, array_keys( array_count_values( $ran ) ), array_count_values( $ran ) ) : array() ) );

		foreach ( Connections::all() as $row ) {
			if ( ! (int) $row['paused'] ) {
				$catalog = (array) Catalogs::find( (int) $row['id'] );
				r16_check( 'ready' === (string) ( $catalog['status'] ?? '' ), 'prvi lokalni katalog ' . $row['supplier'], (string) ( $catalog['status'] ?? '-' ) . ' ' . (string) ( $catalog['error'] ?? '' ) );
				$n1 = r16_imports();
				$go = Import::changes( (string) $row['supplier'] );
				$n2 = r16_imports();
				$st = get_option( 'cbc_import_' . $row['supplier'] );
				r16_info( $row['supplier'] . ': uvoz prije ' . $n1 . ', pokrenut ' . ( $go ? 'da' : 'ne' ) . ', koraka ' . $n2 . ', stanje ' . ( is_array( $st ) ? $st['status'] . ' ' . ( $st['message'] ?? '' ) : '-' ) );
			}
		}

		$requests = r16_requests( $mark );
		r16_info( 'zahtjevi prve sinkronizacije: ' . r16_text( $requests ) );
		r16_check( 0 === ( $requests['hub:GET'] ?? 0 ) + ( $requests['hub:POST'] ?? 0 ), 'nakon prijenosa nijedan zahtjev starom poslužitelju' );

		$links  = $wpdb->get_results( "SELECT supplier, sku, product_id FROM {$wpdb->prefix}cbc_products", ARRAY_A );
		$before = (array) json_decode( (string) file_get_contents( R16_DIR . '/links-v1.json' ), true );
		$moved  = 0;

		foreach ( $links as $link ) {
			$key = $link['supplier'] . '|' . $link['sku'];

			if ( isset( $before[ $key ] ) && (int) $before[ $key ] !== (int) $link['product_id'] ) {
				++$moved;
			}
		}

		$lost = count( array_diff_key( $before, array_flip( array_map( static fn ( $l ) => $l['supplier'] . '|' . $l['sku'], $links ) ) ) );
		r16_check( 0 === $moved && 0 === $lost, 'prva sinkronizacija: svaka postojeća veza na istom WooCommerce ID-u', $moved . ' promijenjeno, ' . $lost . ' nestalo' );
		$order = wc_get_order( (int) file_get_contents( R16_DIR . '/order' ) );
		$items = array_map( static fn ( $item ) => $item->get_product_id(), array_values( $order->get_items() ) );
		r16_check( 2 === count( array_filter( $items, static fn ( $id ) => wc_get_product( $id ) instanceof WC_Product ) ), 'narudžba i dalje upućuje na iste proizvode' );
		r16_info( sprintf( 'prva sinkronizacija: %d novih proizvoda, %d spremanja postojećih, %d veza', $new, $saves, count( $links ) ) );

		// Sales made during the move: kept where the supplier's number did not change, replaced by its new one.
		$transit = (array) json_decode( (string) file_get_contents( R16_DIR . '/transit.json' ), true );
		$kept    = 0;
		$new_qty = 0;
		$priced  = 0;
		$wrong   = array();

		foreach ( $transit as $id => $row ) {
			$cat = Db::row( 'SELECT stock, price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( (int) Connections::find( $row['supplier'] )['id'], $row['sku'] ) );
			wp_cache_delete( (int) $id, 'post_meta' );
			$now = (int) wc_get_product( (int) $id )->get_stock_quantity();

			if ( null === $cat || null === $cat['stock'] || max( 0, (int) $cat['stock'] ) === (int) $row['v1'] ) {
				$kept    += $now === (int) $row['sold'] ? 1 : 0;
				$priced  += null !== $cat ? 1 : 0;
				$expected = (int) $row['sold'];
			} else {
				$new_qty += $now === max( 0, (int) $cat['stock'] ) ? 1 : 0;
				$expected = max( 0, (int) $cat['stock'] );
			}

			if ( $now !== $expected ) {
				$wrong[] = $id . ':' . $now . '≠' . $expected;
			}
		}

		r16_check( array() === $wrong, 'prva sinkronizacija: prodaje tijekom prijelaza ostaju, nova količina dobavljača zamjenjuje (bez dvostrukog umanjenja)', $kept . ' zadržano, ' . $new_qty . ' nova količina; ' . implode( ' ', array_slice( $wrong, 0, 5 ) ) );
		r16_check( $kept > 0, 'barem jedna prodaja uz nepromijenjenu količinu dobavljača provjerena', (string) $kept );

		$media = 0;
		while ( $media++ < 30 && $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products WHERE images IS NOT NULL" ) > 0 ) {
			ConnectByCode\Images\Media_Queue::run();
		}

		$legacy = (int) file_get_contents( R16_DIR . '/legacy-product' );
		$p      = wc_get_product( $legacy );
		r16_check( $p->get_image_id() > 0 && '' === (string) $p->get_meta( '_cbc_image_url', true ), 'udaljena V1 fotografija prenesena u medijateku (mapirana fotografija, privitak)', 'slika ' . $p->get_image_id() );
		break;

	case 'undo-wait':
		// The owner's way back (Postavke, manage_options): offered for 30 days after the move, with the date.
		$done  = r16_state();
		$until = V1_Hub::undoable( $done );
		r16_check( 'done' === $done['status'] && abs( $until - ( (int) $done['done_at'] + 30 * DAY_IN_SECONDS ) ) < 5, 'povratak na V1 ponuđen 30 dana nakon prijenosa', wp_date( 'j. n. Y.', $until ) );
		r16_check( str_contains( r16_settings_page(), 'cbc_v1_undo' ) && str_contains( r16_settings_page(), 'Vratiti na V1?' ), 'Postavke: radnja Vrati na V1 uz potvrdu (samo administrator)' );
		r16_check( 0 === V1_Hub::undoable( array( 'done_at' => time() - 31 * DAY_IN_SECONDS ) + $done ), 'povratak nakon 30 dana više nije ponuđen' );
		r16_check( ! str_contains( r16_settings_page( 'editor' ), 'cbc_v1_undo' ), 'povratak se ne nudi bez manage_options' );

		// The first sync just called suppliers: the hub must not work again before those calls are surely over.
		$mark   = r16_mark();
		$result = V1_Hub::undo();
		$state  = r16_state();
		r16_check( 'undoing' === ( $result['status'] ?? '' ) && (int) ( $result['wait'] ?? 0 ) > 0 && 0 === $result['removed'], 'povratak: prvo čeka da poslovi i pozivi 2.1.0 završe', (string) wp_json_encode( $result ) );
		r16_check( 'undoing' === $state['status'] && ConnectByCode\Migration\Sync_Hold::active() && V1_Hub::wait() > 0, 'povratak: sinkronizacija i pozivi 2.1.0 odmah stoje' );
		r16_check( array() === r16_requests( $mark ), 'povratak: stari poslužitelj se još ne pokreće (nijedan zahtjev)' );
		r16_check( 5 === count( array_filter( r16_hub( 'SELECT paused FROM {hub}.connections WHERE site_id = 8' ), static fn ( $r ): bool => 1 === (int) $r['paused'] ) ), 'povratak: stari poslužitelj i dalje pauziran' );

		// The calls are old enough now, but a job of 2.1.0 still runs.
		Db::run( 'UPDATE {calls} SET attempt_at = attempt_at - 2000 WHERE attempt_at > 0' );
		$action = as_schedule_single_action( time(), 'cbc_hub_catalog_refresh', array( 'r16' => 1 ), Import::GROUP );
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'status' => 'in-progress' ), array( 'action_id' => $action ) );
		$result = V1_Hub::undo();
		r16_check( 'undoing' === ( $result['status'] ?? '' ) && 0 === $result['removed'], 'povratak: čeka dok posao 2.1.0 još radi', (string) wp_json_encode( $result ) );
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'status' => 'complete' ), array( 'action_id' => $action ) );
		break;

	case 'undo':
		$result = V1_Hub::undo();
		$state  = r16_state();
		r16_check( 5 === $result['removed'] && array() === $result['failed'], 'povratak: lokalne veze uklonjene, stari poslužitelj odgovorio', (string) wp_json_encode( $result ) );
		r16_check( 'rolled_back' === $state['status'] && ConnectByCode\Migration\Sync_Hold::active(), 'povratak: sinkronizacija 2.1.0 stoji' );
		$hub   = r16_hub( 'SELECT supplier, paused FROM {hub}.connections WHERE site_id = 8 ORDER BY supplier' );
		$prior = (array) json_decode( (string) file_get_contents( R16_DIR . '/prior.json' ), true );
		$back  = true;

		foreach ( $hub as $row ) {
			$back = $back && ( 'manual' === ( $prior[ $row['supplier'] ] ?? '' ) ? 1 : 0 ) === (int) $row['paused'];
		}

		r16_check( $back, 'povratak: na starom poslužitelju pauze kao prije prijenosa' );
		r16_check( '' !== r16_license()['token'], 'povratak: V1 token još postoji' );
		r16_check( 0 === V1_Hub::undoable() && str_contains( r16_settings_page(), 'cbc_v1_restart' ) && ! str_contains( r16_settings_page(), 'cbc_v1_undo' ), 'nakon povratka: ponuđeno samo ponovno pokretanje prijenosa' );
		break;

	case 'v1-again':
		// V1 0.5.24 installed again over the same database (return path): its token and hub still work.
		$site = ConnectByCode\Hub\Hub_Client::request( 'GET', '/v1/site' );
		r16_check( '' !== ConnectByCode\License\License::token(), 'V1 nakon povratka čita svoj token' );
		r16_check( ! is_wp_error( $site ), 'V1 nakon povratka radi sa starim poslužiteljem', is_wp_error( $site ) ? $site->get_error_code() : '' );
		break;

	case 'pass':
		// The fallback after the hub is gone: the move starts again (owner's word) and the hub does not answer.
		V1_Hub::restart();
		add_filter( 'pre_http_request', static fn ( $pre, $args, $url ) => str_contains( (string) $url, '127.0.0.1:' . R16_HUB_PORT ) ? new WP_Error( 'http_request_failed', 'r16 hub gone' ) : $pre, 10, 3 );
		$before = r16_snapshot();
		$result = V1_Hub::run();
		$state  = r16_state();
		r16_check( 'offline' === ( $result['error'] ?? '' ) && V1_Hub::skippable(), 'stari poslužitelj ne odgovara: prijenos se smije preskočiti', (string) wp_json_encode( $result ) );
		$admin = (int) $wpdb->get_var( "SELECT u.ID FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE '%administrator%' ORDER BY u.ID LIMIT 1" );
		wp_set_current_user( $admin );
		$_GET = array( 'page' => 'connect-by-code-settings' );
		ob_start();
		( new ConnectByCode\Admin\Admin() )->render();
		$page = (string) ob_get_clean();
		wp_set_current_user( 0 );
		$_GET = array();
		r16_check( str_contains( $page, 'cbc_v1_pass' ) && str_contains( $page, 'Preskočiti prijenos?' ), 'Postavke: radnja Preskoči prijenos uz upozorenje' );
		r16_check( V1_Hub::pass() && 'skipped' === r16_state()['status'], 'prijenos preskočen' );
		r16_check( ! ConnectByCode\Migration\Sync_Hold::active() && array() === Connections::all() && V1_Hub::wait() > 900, 'preskočeno: sinkronizacija radi, nijedna veza nije izmišljena, pozivi čekaju zaštitni rok' );
		$after = r16_snapshot();
		r16_check( $before === $after, 'preskočeno: proizvodi, veze, postavke i licenca ostaju' );
		r16_check( ! V1_Hub::pass(), 'preskakanje se ne ponavlja' );
		break;

	case 'reference':
		// The test's own reference: the hub's export before the move (private sandbox file, deleted with it).
		$export = new ReflectionMethod( V1_Hub::class, 'export' );
		$export->setAccessible( true );
		$export = $export->invoke( null );
		$prior  = array();

		foreach ( is_array( $export ) ? $export['connections'] : array() as $connection ) {
			$prior[ $connection['supplier'] ] = (string) $connection['paused'];
		}

		file_put_contents( R16_DIR . '/export.json', wp_json_encode( $export ) );
		file_put_contents( R16_DIR . '/prior.json', wp_json_encode( $prior ) );
		r16_check( is_array( $export ), 'referentni izvoz starog poslužitelja pročitan' );
		r16_info( 'pauze prije prijenosa: ' . wp_json_encode( $prior ) );
		break;
}

echo 'SUMMARY ok=' . $GLOBALS['r16_ok'] . ' fail=' . $GLOBALS['r16_fail'] . "\n";
