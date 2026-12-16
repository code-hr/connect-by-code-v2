<?php
/**
 * R08 helpers. Runs only in the isolated WordPress of korak-r08.sh (tests/lib/wp-sandbox.sh); the R10
 * helpers (feeds and photos served in-process, queued jobs run in-process) are reused as they are.
 *
 * @package ConnectByCode
 */

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r08' );

require __DIR__ . '/../r10/lib.php';

const R08_S   = 'c00000801';
const R08_IMG = 'https://img-r08.cbc-r10.invalid/';
define( 'R08_N', max( 1000, (int) getenv( 'R08_N' ) ) ); // korak-r08.sh: 1000; R17 measures 10 000 and 50 000.

$GLOBALS['r08_meter'] = array(
	'sql'   => 0,
	'loads' => 0,
	'saves' => 0,
);

$GLOBALS['r08_trace'] = array();

/** With R08_TRACE set, where the plugin loads products and which queries repeat (normalized), per phase. */
function r08_where(): string {
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
		$file = (string) ( $frame['file'] ?? '' );

		if ( str_contains( $file, '/connect-by-code/includes/' ) ) {
			return basename( $file ) . ':' . ( $frame['line'] ?? 0 );
		}
	}

	return '?';
}

add_filter(
	'query',
	static function ( $query ) {
		++$GLOBALS['r08_meter']['sql'];

		if ( getenv( 'R08_TRACE' ) ) {
			$key = substr( (string) preg_replace( array( "/'(?:[^'\\\\]|\\\\.)*'/", '/\\b\\d+\\b/', '/\\s+/' ), array( "'?'", 'N', ' ' ), $query ), 0, 140 );
			$GLOBALS['r08_trace']['sql'][ $key ] = ( $GLOBALS['r08_trace']['sql'][ $key ] ?? 0 ) + 1;
		}

		return $query;
	}
);
add_action(
	'woocommerce_product_read',
	static function () {
		++$GLOBALS['r08_meter']['loads'];

		if ( getenv( 'R08_TRACE' ) ) {
			$key = r08_where();
			$GLOBALS['r08_trace']['loads'][ $key ] = ( $GLOBALS['r08_trace']['loads'][ $key ] ?? 0 ) + 1;
		}
	}
);

foreach ( array( 'update_option', 'add_option', 'delete_option' ) as $r08_hook ) {
	add_action(
		$r08_hook,
		static function ( $name ) use ( $r08_hook ) {
			if ( getenv( 'R08_TRACE' ) ) {
				$key = $r08_hook . ' ' . preg_replace( '/\\d+/', 'N', (string) $name ) . ' @' . r08_where();
				$GLOBALS['r08_trace']['options'][ $key ] = ( $GLOBALS['r08_trace']['options'][ $key ] ?? 0 ) + 1;
			}
		}
	);
}

/** Prints and resets the trace. */
function r08_trace( string $phase ): void {
	if ( ! getenv( 'R08_TRACE' ) ) {
		return;
	}

	foreach ( array( 'loads' => 8, 'options' => 12, 'sql' => 25 ) as $kind => $top ) {
		$rows = $GLOBALS['r08_trace'][ $kind ] ?? array();
		arsort( $rows );

		foreach ( array_slice( $rows, 0, $top, true ) as $key => $n ) {
			echo "TRACE {$phase} {$kind} {$n}  {$key}\n";
		}
	}

	$GLOBALS['r08_trace'] = array();
}

foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $r08_hook ) {
	add_action(
		$r08_hook,
		static function () {
			++$GLOBALS['r08_meter']['saves'];
		}
	);
}

/** Starts a measured phase. */
function r08_start(): array {
	gc_collect_cycles();
	memory_reset_peak_usage();

	return array(
		't'    => microtime( true ),
		'base' => memory_get_usage(),
	) + $GLOBALS['r08_meter'];
}

/**
 * The phase's numbers since r08_start().
 *
 * @return array{s: float, sql: int, loads: int, saves: int, peak: float}
 */
function r08_stop( array $start ): array {
	return array(
		's'     => microtime( true ) - $start['t'],
		'sql'   => $GLOBALS['r08_meter']['sql'] - $start['sql'],
		'loads' => $GLOBALS['r08_meter']['loads'] - $start['loads'],
		'saves' => $GLOBALS['r08_meter']['saves'] - $start['saves'],
		'peak'  => ( memory_get_peak_usage() - $start['base'] ) / 1048576,
	);
}

function r08_text( array $m, int $products = 0 ): string {
	return sprintf( '%.2f s%s, SQL %d, učitavanja WC %d, spremanja WC %d, vrh memorije +%.1f MB', $m['s'], $products > 0 ? sprintf( ' (%.0f proizvoda/s)', $products / max( 0.001, $m['s'] ) ) : '', $m['sql'], $m['loads'], $m['saves'], $m['peak'] );
}

/** A valid GTIN-13 from the GS1 range 200–299 (test numbers). */
function r08_ean( int $i ): string {
	$code = sprintf( '2%011d', 80000000 + $i );
	$sum  = 0;

	foreach ( str_split( $code ) as $pos => $digit ) {
		$sum += (int) $digit * ( 0 === $pos % 2 ? 1 : 3 );
	}

	return $code . ( ( 10 - $sum % 10 ) % 10 );
}

/** Catalog row (content) of product $i; $edit changes its name and description. */
function r08_item( int $i, int $edit = 0 ): array {
	return array(
		'sifra'  => sprintf( 'R08-%05d', $i ),
		'naziv'  => 'Proizvod R08 ' . $i . ( $edit > 0 ? ' v' . $edit : '' ),
		'grupa'  => 'Grupa ' . ( $i % 25 ),
		'brend'  => 'Brend ' . ( $i % 15 ),
		'ean'    => r08_ean( $i ),
		'boja'   => array( 'Crna', 'Bijela', 'Siva', 'Plava' )[ $i % 4 ],
		'tezina' => number_format( 0.2 + ( $i % 50 ) / 10, 1, ',', '' ),
		'opis'   => '<p>Opis proizvoda ' . $i . ( $edit > 0 ? ' izmjena ' . $edit : '' ) . '. ' . str_repeat( 'Tehnički podaci i namjena proizvoda. ', 8 ) . '</p>',
		'slika'  => R08_IMG . 'p' . $i . '.jpg' . ( 0 === $i % 3 ? ', ' . R08_IMG . 'p' . $i . 'b.jpg' : '' ),
	);
}

/** Price row of product $i. */
function r08_offer( int $i, float $add = 0.0, int $stock = -1 ): array {
	return array(
		'sifra'    => sprintf( 'R08-%05d', $i ),
		'vpc'      => number_format( 20 + $i % 400 + $add, 2, '.', '' ),
		'kolicina' => (string) ( $stock >= 0 ? $stock : 3 + $i % 30 ),
	);
}

/**
 * Writes the catalog and price files; $items and $offers override single rows by number.
 *
 * @param array<int, array<string, string>> $items
 * @param array<int, array<string, string>> $offers
 */
function r08_files( string $catalog, string $prices, array $items = array(), array $offers = array(), int $count = R08_N ): void {
	r10_csv( $catalog, ( static function () use ( $items, $count ) { for ( $i = 1; $i <= $count; $i++ ) { yield $items[ $i ] ?? r08_item( $i ); } } )() );
	r10_csv( $prices, ( static function () use ( $offers, $count ) { for ( $i = 1; $i <= $count; $i++ ) { yield $offers[ $i ] ?? r08_offer( $i ); } } )() );
}

/** Small noisy JPEGs for every product (the second photo of every third product too). */
function r08_photos( int $count = R08_N ): int {
	$dir = R10_DIR . '/photos/img-r08.cbc-r10.invalid';
	wp_mkdir_p( $dir );
	mt_srand( 8 );
	$made = 0;

	for ( $i = 1; $i <= $count; $i++ ) {
		foreach ( 0 === $i % 3 ? array( '', 'b' ) : array( '' ) as $part ) {
			$image = imagecreatetruecolor( 320, 320 );

			for ( $y = 0; $y < 320; $y += 40 ) {
				for ( $x = 0; $x < 320; $x += 40 ) {
					imagefilledrectangle( $image, $x, $y, $x + 39, $y + 39, imagecolorallocate( $image, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) ) );
				}
			}

			imagejpeg( $image, "{$dir}/p{$i}{$part}.jpg", 80 );
			imagedestroy( $image );
			++$made;
		}
	}

	return $made;
}

/** The mapping the measured supplier uses (beyond sku, name, price and stock of r10_connect). */
function r08_fields(): array {
	return array(
		'opis'   => 'description',
		'brend'  => 'brand',
		'ean'    => 'global_unique_id',
		'tezina' => 'weight',
		'boja'   => 'pa_boja',
		'slika'  => 'images',
	);
}

/** The global attribute the mapping writes to. */
function r08_attribute(): void {
	if ( ! wc_attribute_taxonomy_id_by_name( 'boja' ) ) {
		wc_create_attribute( array( 'name' => 'Boja', 'slug' => 'boja' ) );
		register_taxonomy( 'pa_boja', array( 'product' ) );
	}
}

/** Number of products linked to $supplier. */
function r08_linked( string $supplier ): int {
	global $wpdb;

	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND product_id > 0", $supplier ) );
}

/** WooCommerce product of the supplier's sku, read fresh. */
function r08_product( string $supplier, string $sku ): ?WC_Product {
	global $wpdb;

	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->prefix}cbc_products WHERE supplier = %s AND sku = %s", $supplier, $sku ) );
	clean_post_cache( $id );
	wp_cache_delete( 'woocommerce_product_' . $id, 'product' );
	$product = $id ? wc_get_product( $id ) : null;

	return $product instanceof WC_Product ? $product : null;
}

/** Runs the photo queue until nothing is due. */
function r08_media( int $guard = 0 ): int {
	$guard = $guard > 0 ? $guard : max( 2000, intdiv( R08_N, 2 ) ); // 8 photos a round, 4 photos per 3 products.
	global $wpdb;

	$runs = 0;

	while ( $runs < $guard && null !== $wpdb->get_var( 'SELECT 1 FROM ' . ConnectByCode\Import\Schema::products() . ' WHERE images_at IS NOT NULL AND product_id > 0 AND images_at <= ' . time() . ' LIMIT 1' ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		ConnectByCode\Images\Media_Queue::run();
		++$runs;
	}

	return $runs;
}
