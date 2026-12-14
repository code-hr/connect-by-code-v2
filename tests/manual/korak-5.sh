#!/usr/bin/env bash
# Ručna provjera koraka 5 (više dobavljača, pobjednik među ponudama istog SKU-a) na izoliranim podacima.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-5.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-5.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim brojem; izlazni kod je 0 samo ako su sve OK.
#
# Tri testna dobavljača (test-k5-a, -b, -c) dobivaju generirane feedove (600 šifri CBC-TEST-K5-*),
# koji se preklapaju u parovima i u trojkama. Mapirani SKU je jedini identitet proizvoda: isti SKU kod
# više dobavljača je jedan proizvod, a EAN se namjerno razlikuje (A svoj, B drugi iz GS1 raspona
# 200–299, C bez EAN-a), pa spajanje ne smije ovisiti o njemu. Očekivani brojevi
# (kreirano, povezano, promjene pobjednika, pobjednik po skupini, cijena i zaliha svakog proizvoda)
# računaju se neovisno iz tih podataka po pravilu: na zalihi prije, zatim niža nabavna, zatim ranije
# dodan dobavljač. Ne ovisi o pravim dobavljačima, njihovim vezama ni odabranim kategorijama; na kraju
# se sve testno briše, a veze i proizvodi pravih dobavljača provjeravaju se nepromijenjeni.

set -euo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

PHP_FILE="$(mktemp -t cbc-korak5).php"
trap 'rm -f "$PHP_FILE"' EXIT

cat > "$PHP_FILE" <<'PHP'
<?php
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

global $wpdb;

$reset   = '1' === ( $args[0] ?? '' );
$links   = $wpdb->prefix . 'cbc_links';
$ok      = 0;
$fail    = 0;
$started = microtime( true );
$ids     = array( 'test-k5-a', 'test-k5-b', 'test-k5-c' );
$tmp     = array();

$check = static function ( string $label, $expected, $actual ) use ( &$ok, &$fail ): bool {
	$pass = (string) $expected === (string) $actual;
	$pass ? ++$ok : ++$fail;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
$info   = static fn( string $text ) => print( "      {$text}\n" );
$finish = static function () use ( &$ok, &$fail, $started ): void {
	printf( "\n%s: %d OK, %d FAIL (%.1f s)\n", $fail ? 'NEUSPJEŠNO' : 'SVE OK', $ok, $fail, microtime( true ) - $started );
	exit( $fail ? 1 : 0 );
};
$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K5-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$clean = static function () use ( $wpdb, $ids, $ours, &$tmp ): int {
	$products = $ours();
	foreach ( $products as $product ) {
		wp_delete_post( $product, true );
	}
	foreach ( $ids as $id ) {
		foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $id ) );
		}
		if ( Profiles::get( $id ) ) {
			Profiles::delete( $id );
		}
		Rules::delete( $id );
		Alerts::forget( $id );
		Scheduler::forget( $id );
		delete_option( 'cbc_state_' . $id );
	}
	foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'name' => 'cbc-test K5', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term ) {
		wp_delete_term( (int) $term, 'product_cat' );
	}
	array_map( 'wp_delete_file', $tmp );

	return count( $products );
};

if ( array_filter( array_map( array( Profiles::class, 'get' ), $ids ) ) || $ours() ) {
	if ( ! $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		$finish();
	}
	$info( sprintf( 'reset: uklonjen ostatak prethodnog pokretanja (%d proizvoda)', $clean() ) );
}

$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$links} WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$count    = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status <> 'auto-draft'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();
$products = $count();

// The data: sku index ranges per supplier (pairs and triples overlap), costs and stock from a fixed seed;
// each supplier its own EAN for the same sku (or none), which must not matter.
$gtin = static function ( int $i ): string {
	$base = '2985' . str_pad( (string) $i, 8, '0', STR_PAD_LEFT );
	for ( $k = 0, $sum = 0; $k < 12; $k++ ) {
		$sum += (int) $base[ $k ] * ( 0 === $k % 2 ? 1 : 3 );
	}

	return $base . ( ( 10 - $sum % 10 ) % 10 );
};
$ranges = array(
	'test-k5-a' => array( array( 0, 399 ) ),
	'test-k5-b' => array( array( 300, 499 ) ),
	'test-k5-c' => array( array( 100, 349 ), array( 500, 599 ) ),
);
mt_srand( 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand
$items = array();
foreach ( $ranges as $id => $list ) {
	foreach ( $list as [ $from, $to ] ) {
		for ( $i = $from; $i <= $to; $i++ ) {
			// Equal costs now and then, so "earlier supplier" decides too.
			$items[ $id ][ $i ] = array( 'cost' => 0 === $i % 25 ? 100.0 : mt_rand( 1000, 20000 ) / 100, 'stock' => mt_rand( 0, 4 ) ? mt_rand( 1, 9 ) : 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
		}
	}
}
$feed = static function ( string $id ) use ( &$items, &$tmp, $gtin ): string {
	$xml = '';
	foreach ( $items[ $id ] as $i => $item ) {
		$ean  = array( 'test-k5-a' => $gtin( $i ), 'test-k5-b' => $gtin( 1000 + $i ), 'test-k5-c' => '' )[ $id ];
		$xml .= sprintf( '<p><sku>CBC-TEST-K5-%d</sku><ean>%s</ean><name>CBC test K5 %s %d</name><cost>%.2f</cost><stock>%d</stock><cat>cbc-test K5</cat></p>', $i, $ean, $id, $i, $item['cost'], $item['stock'] );
	}
	$file  = wp_tempnam( 'cbc-k5' );
	$tmp[] = $file;
	file_put_contents( $file, "<r>{$xml}</r>" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $file;
};
$fetch = static function ( string $id ) use ( $feed ): void {
	foreach ( ( new Fetcher() )->run( Profiles::get( $id ), '', true, array( 'feed' => $feed( $id ) ) ) as $r ) {
		if ( 'ok' !== $r['status'] ) {
			throw new RuntimeException( "dohvat {$id}: {$r['status']} {$r['message']}" );
		}
	}
};
$apply = static fn( string $id ): array => ( new Applier() )->run( Profiles::get( $id ) );
$zero  = static fn( array $r ): int => '' !== $r['error'] ? -1 : $r['created'] + $r['linked'] + $r['shared'] + $r['offer'] + $r['content'] + $r['gone'] + $r['winner'] + $r['written'] + $r['repriced'];

// Independent winner: in stock first, then the lower cost, then the supplier added earlier.
$best = static function ( int $i, array $present ) use ( &$items ): ?string {
	$won = null;
	foreach ( $present as $id ) {
		$o = $items[ $id ][ $i ] ?? null;
		if ( ! $o ) {
			continue;
		}
		if ( null === $won ) {
			$won = $id;
			continue;
		}
		$w = $items[ $won ][ $i ];
		if ( array( $o['stock'] > 0 ? 0 : 1, $o['cost'] ) < array( $w['stock'] > 0 ? 0 : 1, $w['cost'] ) ) {
			$won = $id;
		}
	}

	return $won;
};
$product = static fn( int $i ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k5-%%' AND sku = %s LIMIT 1", 'CBC-TEST-K5-' . $i ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$winner  = static fn( int $pid ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT( supplier ) FROM {$links} WHERE product_id = %d AND winner = 1", $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$state   = static function ( int $pid ): array {
	clean_post_cache( $pid );
	wp_cache_delete( $pid, 'post_meta' );
	$p = wc_get_product( $pid );

	return array( $p->get_regular_price(), (int) $p->get_stock_quantity(), $p->get_stock_status() );
};
$expect_state = static function ( string $id, int $i ) use ( &$items ): array {
	$o = $items[ $id ][ $i ];

	return array( (string) round( $o['cost'] * 1.2, 2 ), $o['stock'], $o['stock'] > 0 ? 'instock' : 'outofstock' );
};

try {
	$present = array();
	$all     = array();
	$custom  = array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT );

	foreach ( $ids as $id ) {
		echo '== ' . strtoupper( $id ) . "\n";
		$profile = Profiles::save(
			array(
				'id'             => $id,
				'name'           => 'CBC test K5 ' . substr( $id, -1 ),
				'default_margin' => 0.2,
				'sources'        => array(
					array(
						'id'        => 'feed',
						'transport' => 'file',
						'format'    => 'xml',
						'record'    => '/r/p',
						'decimal'   => 'dot',
						'fields'    => array( 'sku' => 'sku', 'ean' => 'ean', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => 'cat' ),
					),
				),
			)
		);
		// The shop's own product rules may be anything: this supplier creates, keeps and does not adopt.
		Settings::save_custom( $id, true, array_merge( $custom, array( 'adopt' => 'none' ) ) );
		$fetch( $id );

		$mine    = array_keys( $items[ $id ] );
		$shared  = array_values( array_intersect( $mine, $all ) );
		$changed = 0;
		foreach ( $shared as $i ) {
			$changed += $best( $i, $present ) !== $best( $i, array_merge( $present, array( $id ) ) ) ? 1 : 0;
		}

		$r = $apply( $id );
		$check( 'kreirano', count( $mine ) - count( $shared ), $r['created'] );
		$check( 'povezano s postojećim proizvodom (isti SKU, drugi ili bez EAN-a)', count( $shared ), $r['shared'] );
		$check( 'promijenjen pobjednik', $changed, $r['winner'] );
		$info( sprintf( 'apply: %d zapisa, %.2f s, vršna memorija %s', count( $mine ), $r['seconds'], size_format( $r['memory'], 1 ) ) );
		$check( 'drugi apply: promjena', 0, $zero( $apply( $id ) ) );

		$present[] = $id;
		$all       = array_values( array_unique( array_merge( $all, $mine ) ) );
	}

	echo "== Ukupno\n";
	$check( 'proizvoda (jedan po SKU-u)', count( $all ), count( $ours() ) );
	$multi = array_filter( $all, static fn( $i ) => count( array_filter( $ids, static fn( $id ) => isset( $items[ $id ][ $i ] ) ) ) > 1 );
	$check( 'proizvoda s više dobavljača', count( $multi ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT product_id FROM {$links} WHERE supplier LIKE 'test-k5-%' GROUP BY product_id HAVING COUNT(*) > 1 ) x" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	$want = array();
	$bad  = array( 'pobjednik' => 0, 'cijena i zaliha' => 0 );
	foreach ( $all as $i ) {
		$group = implode( ',', array_filter( $ids, static fn( $id ) => isset( $items[ $id ][ $i ] ) ) );
		$won   = $best( $i, $ids );
		if ( str_contains( $group, ',' ) ) {
			$want[ "{$group} → {$won}" ] = ( $want[ "{$group} → {$won}" ] ?? 0 ) + 1;
		}
		$pid                       = $product( $i );
		$bad['pobjednik']       += $winner( $pid ) === $won ? 0 : 1;
		$bad['cijena i zaliha'] += $state( $pid ) === $expect_state( $won, $i ) ? 0 : 1;
	}
	ksort( $want );
	$got = array();
	foreach ( $wpdb->get_results( "SELECT g, w, COUNT(*) n FROM ( SELECT GROUP_CONCAT( supplier ORDER BY supplier ) g, MAX( IF( winner = 1, supplier, NULL ) ) w FROM {$links} WHERE supplier LIKE 'test-k5-%' GROUP BY product_id HAVING COUNT(*) > 1 ) x GROUP BY g, w", ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$got[ "{$row['g']} → {$row['w']}" ] = (int) $row['n'];
	}
	ksort( $got );
	$check( 'pobjednik po skupini dobavljača', wp_json_encode( $want ), wp_json_encode( $got ) );
	foreach ( $bad as $what => $n ) {
		$check( "{$what} svih proizvoda prema pobjedniku (neslaganja)", 0, $n );
	}

	echo "== Dokazi na proizvodu sva tri dobavljača\n";
	// A triple whose winner has stock and a runner-up with stock, so each step has one clear answer.
	$i = null;
	foreach ( range( 300, 349 ) as $k ) {
		$w    = $best( $k, $ids );
		$rest = array_values( array_diff( $ids, array( $w ) ) );
		$next = $best( $k, $rest );
		if ( $items[ $w ][ $k ]['stock'] > 0 && $items[ $next ][ $k ]['stock'] > 0 && $items[ $next ][ $k ]['cost'] - $items[ $w ][ $k ]['cost'] > 2 ) {
			$i = $k;
			break;
		}
	}
	$pid    = $product( $i );
	$w      = $best( $i, $ids );
	$loser  = $best( $i, array_values( array_diff( $ids, array( $w ) ) ) );
	$keep   = $items;
	$before_mod = get_post_field( 'post_modified', $pid );
	$info( "SKU CBC-TEST-K5-{$i}: pobjednik {$w}, sljedeći {$loser}" );

	$items[ $w ][ $i ]['cost'] = round( $items[ $w ][ $i ]['cost'] - 1, 2 );
	$fetch( $w );
	$r = $apply( $w );
	$check( '1) niža cijena pobjednika: zapisa u Woo', 1, $r['written'] );
	$check( '1) cijena = nova nabavna × 1,2', wp_json_encode( $expect_state( $w, $i ) ), wp_json_encode( $state( $pid ) ) );
	clean_post_cache( $pid );
	$check( '1) post_modified isti (samo cijena)', $before_mod, get_post_field( 'post_modified', $pid ) );

	$items[ $loser ][ $i ]['cost'] = round( $items[ $loser ][ $i ]['cost'] + 5, 2 );
	$fetch( $loser );
	$r = $apply( $loser );
	$check( '2) viša cijena gubitnika: zapisa u Woo, promjena pobjednika', '0/0', $r['written'] . '/' . $r['winner'] );
	$check( '2) proizvod isti', wp_json_encode( $expect_state( $w, $i ) ), wp_json_encode( $state( $pid ) ) );

	unset( $items[ $w ][ $i ] );
	$fetch( $w );
	$r   = $apply( $w );
	$now = $best( $i, $ids );
	$check( '3) nestanak pobjednika: nestalo, promijenjen pobjednik', '1/1', $r['gone'] . '/' . $r['winner'] );
	$check( '3) novi pobjednik', $now, $winner( $pid ) );
	$check( '3) cijena i zaliha novog pobjednika', wp_json_encode( $expect_state( $now, $i ) ), wp_json_encode( $state( $pid ) ) );
	$check( '3) objašnjenje odluke (Offers::explain) prvo navodi pobjednika', $now, ( new Offers( new Offer_Writer() ) )->explain( $pid )[0]['supplier'] ?? '-' );

	echo "== Vraćanje podataka\n";
	$items = $keep;
	foreach ( array( $w, $loser ) as $id ) {
		$fetch( $id );
		$apply( $id );
	}
	$check( 'pobjednik vraćen', $w, $winner( $pid ) );
	$check( 'cijena i zaliha vraćene', wp_json_encode( $expect_state( $w, $i ) ), wp_json_encode( $state( $pid ) ) );
	$check( 'drugi apply svih: promjena', 0, array_sum( array_map( static fn( $id ) => $zero( $apply( $id ) ), $ids ) ) );
} catch ( \Throwable $e ) {
	$check( 'bez iznimke', '-', $e->getMessage() );
} finally {
	echo "== Čišćenje\n";
	$clean();
	$check( 'testni proizvodi i dobavljači uklonjeni', '0/0', count( $ours() ) . '/' . count( array_filter( array_map( array( Profiles::class, 'get' ), $ids ) ) ) );
	$check( 'broj proizvoda kao prije', $products, $count() );
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

$finish();
PHP

wp --path="$WP_ROOT" --require="$PLUGIN/tests/shop-neutral.php" eval-file "$PHP_FILE" "$RESET"
