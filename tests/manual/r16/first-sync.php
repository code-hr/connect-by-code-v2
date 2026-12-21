<?php
/**
 * 2.1.2: the first syncs after the move from the old hub with the shop's rule "Trajno obriši" switched on
 * (korak-r16-first-sync.sh), in the isolated WordPress of R10, one phase per process (each one a restart).
 * An own CSV supplier: group A P001–P008, group B P012 only. After the simulated move (First_Sync::start and
 * the SKU reconcile the move asks for) the shop drops group B (P012: excluded, permanent delete) and the
 * supplier drops P008 (missing: draft): two removals, under the old 3-product threshold.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Import;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Settings\Settings;

require __DIR__ . '/../r10/lib.php';
require __DIR__ . '/../p2/local-env.php';

cbc_p2_license( 'business' );

const FS_S = 'c00000016';

$phase = (string) ( $args[0] ?? '' );
define( 'FS_IDS', R10_DIR . '/fs-ids.json' );
r10_feeds();

/** @param list<int> $skip Row numbers the supplier no longer lists. */
function fs_feed( array $skip ): void {
	// A new file in a later second than the last download (the test host serves the file's time).
	if ( is_file( R10_FEEDS . '/fs.csv' ) ) {
		sleep( 1 );
	}

	$rows = array();

	foreach ( array_merge( range( 1, 8 ), array( 12 ) ) as $i ) {
		if ( ! in_array( $i, $skip, true ) ) {
			$rows[] = array(
				'sifra'    => sprintf( 'P%03d', $i ),
				'naziv'    => 'Proizvod ' . $i,
				'vpc'      => (string) ( 10 + $i ),
				'grupa'    => 12 === $i ? 'B' : 'A',
				'kolicina' => '5',
			);
		}
	}

	r10_csv( 'fs.csv', $rows );
}

/** @return array<string, string> SKU => post status ('' when the product is gone), by the product ids of the start. */
function fs_shop(): array {
	wp_cache_flush();
	$out = array();

	foreach ( (array) json_decode( (string) file_get_contents( FS_IDS ), true ) as $sku => $id ) {
		$post        = get_post( (int) $id );
		$out[ $sku ] = null === $post ? '' : $post->post_status;
	}

	return $out;
}

/** Every pending action of the plugin's group (Action Scheduler, as a restart or a retry would run them). */
function fs_actions(): int {
	$ran = 0;

	for ( $guard = 0; $guard < 40; $guard++ ) {
		$pending = as_get_scheduled_actions(
			array(
				'group'    => Import::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			),
			'ids'
		);

		if ( array() === $pending ) {
			break;
		}

		r10_process( (int) $pending[0], 'cbc-fs' );
		++$ran;
	}

	return $ran;
}

function fs_product( string $sku ): ?WC_Product {
	global $wpdb;

	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", FS_S, $sku ) );

	return $id > 0 ? ( wc_get_product( $id ) ?: null ) : null;
}

function fs_round(): void {
	r10_refresh( FS_S );
	r10_sync( FS_S );
}

function fs_choose( array $names ): void {
	$catalog = r10_call( 'GET', '/v1/connections/' . FS_S . '/catalog' );
	$chosen  = array();
	$removed = array();

	foreach ( (array) ( $catalog['categories'] ?? array() ) as $node ) {
		if ( in_array( (string) $node[2], $names, true ) ) {
			$chosen[] = (string) $node[0];
		} else {
			$removed[] = (string) $node[0];
		}
	}

	r10_call(
		'POST',
		'/v1/connections/' . FS_S . '/settings',
		array(
			'categories' => $chosen,
			'fields'     => array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity' ),
			'intake'     => Settings::intake(),
		)
	);
	r10_jobs();
}

$view = static fn (): string => (string) wp_json_encode( First_Sync::of( FS_S ) );

switch ( $phase ) {
	case 'setup':
		Settings::save( array( 'excluded' => Settings::DELETE, 'missing' => Settings::DRAFT, 'skip_no_image' => false, 'skip_no_stock' => false ) );
		fs_feed( array() );
		$saved = r10_connect( FS_S, 'Prva sinkronizacija', 'fs.csv' );
		$links = array();

		foreach ( array_merge( range( 1, 8 ), array( 12 ) ) as $i ) {
			$p                                  = fs_product( sprintf( 'P%03d', $i ) );
			$links[ sprintf( 'P%03d', $i ) ] = null === $p ? 0 : $p->get_id();
		}

		file_put_contents( FS_IDS, (string) wp_json_encode( $links ) );
		r10_check( ! isset( $saved['error'] ) && 9 === count( array_filter( $links ) ), 'početno stanje: 9 proizvoda dobavljača u trgovini, pravilo isključenih „Trajno obriši”', wp_json_encode( $links ) );

		// The move from the old hub ended (V1_Hub::finish()): first-sync check and SKU reconcile.
		First_Sync::start( array( FS_S ) );
		Import::note_choice( FS_S );
		// The shop drops group B, the supplier drops P008.
		fs_choose( array( 'A' ) );
		fs_feed( array( 8 ) );
		fs_round();
		echo 'INFO  P008 u katalogu: ' . wp_json_encode( ConnectByCode\Hub\Db::row( 'SELECT active, seen_at, content_changed_at FROM {catalog_products} WHERE sku = ? AND connection_id = ?', array( 'P008', r10_id( FS_S ) ) ) ) . '; uvoz ' . wp_json_encode( array_intersect_key( (array) get_option( 'cbc_import_' . FS_S ), array_flip( array( 'kind', 'status', 'reconcile', 'since', 'as_of', 'started_at', 'removed', 'updated' ) ) ) ) . '; since ' . get_option( 'cbc_since_' . FS_S ) . "\n";
		$shop  = fs_shop();
		$check = First_Sync::of( FS_S );
		r10_check( 'publish' === $shop['P012'] && 'publish' === $shop['P008'], 'prva sinkronizacija: ni trajno brisanje (P012) ni skica (P008) nisu izvršeni', wp_json_encode( $shop ) );
		r10_check( null !== $check && 1 <= $check['held'] && 1 === $check['permanent'] && ! $check['accepted'], 'trajno brisanje P012 čeka (isključena kategorija, pravilo „Trajno obriši”)', $view() );
		break;

	case 'again':
		// A restart (this process), the next syncs, retries and every pending Action Scheduler action.
		fs_round();
		fs_round();
		$ran = fs_actions();
		First_Sync::apply( FS_S ); // A stray or repeated apply action without the word.
		$shop = fs_shop();
		$check = First_Sync::of( FS_S );
		$log   = array_column( r10_log( FS_S, 0 ), 'event' );
		r10_check( 'publish' === $shop['P012'] && 'publish' === $shop['P008'], 'druga i treća sinkronizacija, ponovno pokretanje, Action Scheduler i ponovljeni apply ne zaobilaze potvrdu', $ran . ' akcija, ' . wp_json_encode( $shop ) );
		r10_check( null !== $check && 2 === $check['held'] && 1 === $check['permanent'] && ! $check['accepted'] && in_array( 'migration.error', $log, true ), 'završena sinkronizacija s 2 uklanjanja (ispod praga od 3) ne potvrđuje se sama jer je jedno trajno brisanje; zapis u logu', $view() . ' ' . wp_json_encode( $log ) );
		break;

	case 'rules':
		// The word was given under "Trajno obriši"; the rule changes before the removals go.
		First_Sync::accept( FS_S );
		Settings::save( array( 'excluded' => Settings::DRAFT ) );
		fs_actions();
		$shop = fs_shop();
		r10_check( 'publish' === $shop['P012'] && 'publish' === $shop['P008'] && ! First_Sync::of( FS_S )['accepted'], 'pravilo promijenjeno nakon potvrde: ništa se ne uklanja, potvrda se traži ponovno', wp_json_encode( $shop ) . ' ' . $view() );
		Settings::save( array( 'excluded' => Settings::DELETE ) );
		break;

	case 'confirm':
		// Before the confirmed removals go: P008 is back in the catalog, P007 leaves it after the word.
		fs_feed( array( 7 ) );
		r10_refresh( FS_S );
		First_Sync::accept( FS_S );
		r10_sync( FS_S );
		$mid = fs_shop();
		fs_actions();
		$shop  = fs_shop();
		$check = First_Sync::of( FS_S );
		r10_check( 'publish' === $mid['P007'], 'novo uklanjanje nakon potvrde (P007) ne ide pod tu potvrdu', wp_json_encode( $mid ) );
		r10_check( '' === $shop['P012'], 'potvrđeno trajno brisanje izvršeno (P012 obrisan)', wp_json_encode( $shop ) );
		r10_check( 'publish' === $shop['P008'], 'prije izvršenja ponovno provjereno: P008 je opet u katalogu i ostaje', wp_json_encode( $shop ) );
		r10_check( 'publish' === $shop['P007'] && null !== $check && 1 === $check['held'] && 0 === $check['permanent'] && ! $check['accepted'], 'P007 čeka svoju potvrdu ili sljedeću završenu sinkronizaciju', $view() );
		break;

	case 'next':
		// The next finished run: one removal, no permanent delete, under the threshold, so it goes by the rules.
		fs_round();
		fs_actions();
		$shop = fs_shop();
		r10_check( 'draft' === $shop['P007'] && null === First_Sync::of( FS_S ), 'sljedeća sinkronizacija: P007 prema pravilu (skica), nadzor završen', wp_json_encode( $shop ) . ' ' . $view() );
		fs_round();
		fs_actions();
		r10_check( $shop === fs_shop(), 'nakon nadzora sinkronizacija bez promjena ne mijenja ništa', wp_json_encode( fs_shop() ) );
		break;
}

r10_summary();
