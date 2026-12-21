<?php
/**
 * P4 steps for real resumption (korak-2-1-p4.sh): a reference refresh in one piece, then the same refresh in
 * short PHP processes with a killed one and a fatal one in between; the result must be the same row for row.
 *
 *   wp eval-file resume.php STEP SBX FIX SFTP N [ARG...]
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Db;

require __DIR__ . '/env.php';

$step = (string) ( $args[0] ?? '' );
$env  = cbc_p4_boot( array_merge( array( $step ), array_slice( $args, 1 ) ) );
$arg  = (string) ( $args[5] ?? '' );
$file = static fn ( string $name ): string => $env['sbx'] . '/' . $name;

const CBC_P4_EQ = array(
	'csv'   => 'c0000e0c1',
	'json'  => 'c0000e0c2',
	'xml'   => 'c0000e0c3',
	'var'   => 'c0000e0c4',
	'bigj'  => 'c0000e0c5',
	'bigc'  => 'c0000e0c6',
	'near'  => 'c0000e0c7',
	'asbis' => 'asbis',
);

$id = static fn ( string $key ): int => cbc_p4_id( CBC_P4_EQ[ $key ] );

/**
 * Every row of the connection's catalog that the shop reads (not the times), and its categories.
 */
$hash = static function ( int $id ): array {
	$rows = 0;
	$ctx  = hash_init( 'md5' );
	$last = '';

	do {
		$page = Db::lists(
			'SELECT sku, name, brand, category_id, ean, price, retail_price, stock, availability, on_sale, available, on_request, content_hash, offer_hash, specs_hash, active
			FROM {catalog_products} WHERE connection_id = ? AND sku > ? ORDER BY sku LIMIT 5000',
			array( $id, $last )
		);

		foreach ( $page as $row ) {
			hash_update( $ctx, json_encode( $row ) . "\n" );
			$last = (string) $row[0];
			++$rows;
		}
	} while ( 5000 === count( $page ) );

	$categories = Db::lists( 'SELECT * FROM {catalog_categories} WHERE connection_id = ? ORDER BY 2, 3', array( $id ) );

	return array(
		'rows'       => $rows,
		'products'   => hash_final( $ctx ),
		'categories' => md5( (string) json_encode( array_map( static fn ( array $row ): array => array_slice( $row, 1 ), $categories ) ) ),
	);
};

$connect = static function ( string $key, string $url, array $extra = array(), array $settings = array() ) use ( $env ): void {
	$supplier = CBC_P4_EQ[ $key ];

	cbc_p4_call( 'POST', '/v1/connections', array( 'supplier' => $supplier, 'credentials' => array( 'label' => 'P4 ' . $key, 'mode' => 'link', 'url' => $env['feeds'] . $url ) ) );
	cbc_p4_drain();

	$keys = (array) ( cbc_p4_call( 'GET', "/v1/connections/{$supplier}" )['connection']['probe']['keys'] ?? array() );
	$map  = array();

	foreach ( array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => 'proizvodjac', 'stock' => 'kolicina' ) as $field => $name ) {
		$map[ $field ] = in_array( $name, $keys, true ) ? $name : '';
	}

	cbc_p4_call( 'POST', "/v1/connections/{$supplier}/keys", $map );
	cbc_p4_drain();

	$catalog    = cbc_p4_call( 'GET', "/v1/connections/{$supplier}/catalog" );
	$categories = array_values( array_map( static fn ( array $node ): string => (string) $node[0], array_filter( (array) ( $catalog['categories'] ?? array() ), 'is_array' ) ) );
	$fields     = array_intersect_key( array( 'sifra' => 'sku', 'naziv' => 'name', 'vpc' => 'regular_price', 'kolicina' => 'stock_quantity', 'opis' => 'description', 'proizvodjac' => 'brand' ), array_flip( $keys ) ) + $extra;

	cbc_p4_call( 'POST', "/v1/connections/{$supplier}/settings", array( 'categories' => $categories, 'fields' => $fields ) + $settings );
	cbc_p4_drain();
};

/**
 * Pending jobs of one connection until none is left, in this process (the reference: no time limit).
 */
$finish = static function ( int $id ): array {
	$ran = array();

	while ( null !== ( $one = cbc_p4_one( '', $id ) ) && count( $ran ) < 400 ) {
		$ran[] = $one['type'];
	}

	return array_count_values( $ran );
};

switch ( $step ) {
	// The reference: connect (the wizard reads the whole catalog and the specifications in one go).
	case 'connect':
		$start = microtime( true );
		memory_reset_peak_usage();

		if ( 'var' === $arg ) {
			$connect( 'var', 'var.csv', array(), array( 'variations' => array( 'parent' => 'roditelj', 'attributes' => array( 'boja' => 'Boja' ) ) ) );
		} elseif ( 'asbis' === $arg ) {
			// The ASBIS catalog of about 340 MB in ASBIS's own format, downloaded and read anew.
			$asbis = $id( 'asbis' );
			$fix   = $env['sbx'] . '/fix/asbis';

			foreach ( array( 'ProductList.xml.zip', 'PriceAvail.xml' ) as $name ) {
				rename( "{$fix}/{$name}", "{$fix}/{$name}.small" );
				copy( $env['sbx'] . "/fix/asbis-big/{$name}", "{$fix}/{$name}" );
			}

			foreach ( glob( Files::own( $asbis, '*' ) ) ?: array() as $local ) {
				wp_delete_file( $local );
			}

			Db::run( 'DELETE FROM {calls} WHERE connection_id = ?', array( $asbis ) );
			Db::run( 'DELETE FROM {catalog_products} WHERE connection_id = ?', array( $asbis ) );
			Db::run( 'DELETE FROM {catalog_categories} WHERE connection_id = ?', array( $asbis ) );
			cbc_p4_call( 'POST', '/v1/connections/asbis/catalog' );
			$finish( $asbis );
		} else {
			$connect( $arg, 'eq.' . $arg, array( 'specifikacije' => 'specifications' ) );
		}

		$one = $id( $arg );
		file_put_contents( $file( 'hash-' . $arg ), wp_json_encode( $hash( $one ) ) );
		cbc_p4_check( "{$arg}: referentno osvježavanje u jednom procesu spremno", array( 'ready', true ), array( (string) cbc_p4_catalog( $one )['status'], $hash( $one )['rows'] > 0 ) );
		cbc_p4_info( sprintf( '%s referenca: %d redaka, %.1f s, vrh memorije %.1f MB (memory_limit %s)', $arg, $hash( $one )['rows'], microtime( true ) - $start, memory_get_peak_usage() / 1048576, ini_get( 'memory_limit' ) ) );
		break;

	// The same catalog again from nothing: rows and categories gone, a manual refresh queued.
	case 'reset':
		$one = $id( $arg );
		Db::run( 'DELETE FROM {catalog_products} WHERE connection_id = ?', array( $one ) );
		Db::run( 'DELETE FROM {catalog_categories} WHERE connection_id = ?', array( $one ) );
		cbc_p4_call( 'POST', '/v1/connections/' . CBC_P4_EQ[ $arg ] . '/catalog' );
		$next = cbc_p4_pending( 'catalog_refresh', $one );
		cbc_p4_check( "{$arg}: katalog prazan, ručno osvježavanje na redu", array( 0, 1 ), array( cbc_p4_products( $one )['all'], count( $next ) ) );
		file_put_contents( $file( 'action-id' ), (string) ( $next[0]['id'] ?? 0 ) );
		break;

	// One job of the connection, as one PHP request of the host.
	case 'one':
		$one = $id( $arg );
		memory_reset_peak_usage();
		$ran   = cbc_p4_one( '', $one );
		$state = cbc_p4_run_state( $one, 'catalog' ) ?? cbc_p4_run_state( $one, 'specs' );
		echo 'RAN ' . wp_json_encode( null === $ran ? null : $ran + array( 'done' => (int) ( $state['done'] ?? -1 ), 'peak' => round( memory_get_peak_usage() / 1048576, 1 ) ) ) . "\n";
		break;

	// The type of the connection's next job (empty: none).
	case 'next':
		echo 'NEXT ' . (string) ( cbc_p4_pending( '', $id( $arg ) )[0]['type'] ?? '' ) . "\n";
		break;

	// The host ends the process (SIGKILL) or the PHP time limit ends it (fatal) after the given snapshot.
	case 'kill':
	case 'fatal':
		$one  = $id( $arg );
		$kind = (string) ( $args[6] ?? 'catalog' );
		$at   = (int) ( $args[7] ?? 2 );
		add_action(
			'updated_option',
			static function ( $name, $old, $value ) use ( $one, $kind, $at, $step ): void {
				static $seen = 0;
				static $fired = false;

				if ( $fired || "cbc_hub_run_{$kind}_{$one}" !== $name || (int) ( $value['done'] ?? 0 ) <= (int) ( $old['done'] ?? 0 ) || ++$seen < $at ) {
					return;
				}

				$fired = true;
				echo "INFO  proces prekinut nakon kontrolne točke ({$value['done']} zapisa)\n";

				if ( 'kill' === $step ) {
					posix_kill( getmypid(), SIGKILL );
				}

				set_time_limit( 1 );

				for ( $i = 0; ; $i++ ) {
					$i = $i % 1000;
				}
			},
			10,
			3
		);
		cbc_p4_one( 'catalog' === $kind ? 'catalog_refresh' : 'catalog_specs', $one );
		echo "FAIL  proces nije prekinut\n";
		break;

	// Five minutes later, as Action Scheduler sees a killed action: its cleaner fails it, the job goes on.
	case 'dead':
		global $wpdb;
		foreach ( $wpdb->get_results( "SELECT action_id, args FROM {$wpdb->actionscheduler_actions} WHERE status = 'in-progress' AND hook LIKE 'cbc\\_hub\\_%'", ARRAY_A ) as $action ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( cbc_p4_ours( (string) $action['args'] ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->actionscheduler_actions} SET last_attempt_gmt = %s WHERE action_id = %d", gmdate( 'Y-m-d H:i:s', time() - 600 ), (int) $action['action_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		( new ActionScheduler_QueueCleaner( ActionScheduler::store() ) )->mark_failures( 300 );
		$next = cbc_p4_pending( '', $id( $arg ) );
		cbc_p4_check( "{$arg}: prekinut posao ide dalje istim pokušajem", array( 1, 1 ), array( count( $next ), (int) ( $next[0]['args'][1] ?? 1 ) ) );
		break;

	// The same rows as the reference, nothing left over.
	case 'compare':
		$one   = $id( $arg );
		$saved = json_decode( (string) file_get_contents( $file( 'hash-' . $arg ) ), true );
		cbc_p4_check( "{$arg}: nakon prekida i nastavka isti katalog, kategorije i specifikacije kao u jednom komadu", $saved, $hash( $one ) );
		cbc_p4_check( "{$arg}: spremno, bez poslova, kontrolnih točaka, prikovanih datoteka i privremenih tablica", array( 'ready', array(), null, null, array(), 0 ), array( (string) cbc_p4_catalog( $one )['status'], cbc_p4_pending( '', $one ), cbc_p4_run_state( $one, 'catalog' ), cbc_p4_run_state( $one, 'specs' ), glob( Files::own( $one, '.*-*' ) ) ?: array(), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_lookup} WHERE connection_id = ?', array( $one ) ) ) );
		break;

	// A large own supplier read only in short processes (no reference: the file is generated, the result known).
	case 'big':
		$key = $arg;
		$url = array( 'bigj' => 'big.json', 'bigc' => 'bigc.csv', 'near' => 'near.csv' )[ $key ];
		cbc_p4_call( 'POST', '/v1/connections', array( 'supplier' => CBC_P4_EQ[ $key ], 'credentials' => array( 'label' => 'P4 ' . $key, 'mode' => 'link', 'url' => $env['feeds'] . $url ) ) );
		$t = microtime( true );
		memory_reset_peak_usage();
		cbc_p4_drain();
		cbc_p4_info( sprintf( '%s provjera veze (cijela datoteka u jednom poslu, %.0f MB): %.1f s, vrh memorije %.1f MB', $key, filesize( $env['sbx'] . '/fix/feeds/' . $url ) / 1e6, microtime( true ) - $t, memory_get_peak_usage() / 1048576 ) );
		// The keys queue the full refresh; the shell runs it in short processes.
		cbc_p4_call( 'POST', '/v1/connections/' . CBC_P4_EQ[ $key ] . '/keys', array( 'sku' => 'sifra', 'name' => 'naziv', 'price' => 'vpc', 'category' => 'grupa', 'brand' => 'proizvodjac', 'stock' => 'kolicina' ) );
		cbc_p4_check( "{$key}: osvježavanje kataloga na redu", 1, count( cbc_p4_pending( 'catalog_refresh', $id( $key ) ) ) );
		break;

	case 'big-check':
		$one   = $id( $arg );
		$count = (int) ( $args[6] ?? 0 );
		$sum   = 0.0;

		for ( $i = 1; $i <= $count; $i++ ) {
			$sum += round( 5 + ( $i % 900 ) / 7, 2 );
		}

		cbc_p4_check(
			"{$arg}: svi proizvodi, bez duplikata, zbroj cijena i vodeće nule kao u datoteci",
			array( 'ready', $count, $count, number_format( $sum, 2, '.', '' ), 1 ),
			array( (string) cbc_p4_catalog( $one )['status'], cbc_p4_products( $one )['all'], cbc_p4_products( $one )['skus'], number_format( (float) Db::value( 'SELECT SUM(price) FROM {catalog_products} WHERE connection_id = ?', array( $one ) ), 2, '.', '' ), (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $one, '00000097' ) ) )
		);
		cbc_p4_check( "{$arg}: bez kontrolne točke i prikovanih datoteka", array( null, array() ), array( cbc_p4_run_state( $one ), glob( Files::own( $one, '.*-*' ) ) ?: array() ) );
		break;

	// Another supplier's price list while this catalog is under way: it runs at once.
	case 'other-offers':
		cbc_p4_publish( $env, 0, 4 );
		$big = cbc_p4_id( CBC_P4_BIG );
		Catalogs::queue_offers( $big );
		$t   = microtime( true );
		$ran = cbc_p4_one( 'catalog_offers', $big );
		cbc_p4_check( 'cijene drugog dobavljača dok ASBIS katalog radi: odmah izvršene i upisane', array( 'loading', 'complete', '14.00' ), array( (string) cbc_p4_catalog( $id( 'asbis' ) )['status'], $ran['status'] ?? '', cbc_p4_price( $big, 'P4-000001' ) ) );
		cbc_p4_info( sprintf( 'cijene drugog dobavljača za vrijeme kataloga: %.1f s', microtime( true ) - $t ) );
		break;

	// The fixture server serves the small ASBIS files again.
	case 'asbis-small':
		$fix = $env['sbx'] . '/fix/asbis';

		foreach ( array( 'ProductList.xml.zip', 'PriceAvail.xml' ) as $name ) {
			rename( "{$fix}/{$name}.small", "{$fix}/{$name}" );
		}
		break;
}
