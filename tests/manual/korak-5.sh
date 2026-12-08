#!/usr/bin/env bash
# Ručna provjera koraka 5 (više dobavljača, pobjednik po EAN-u/SKU-u).
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-5.sh            # provjera trenutnog shopa
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-5.sh --reset    # vrati na samo Microline, pa sve ispočetka
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim brojem; izlazni kod je 0 samo ako su sve OK.
#
# Preduvjet: Microline je uvezen (5755 proizvoda) i fixturi su u tests/fixtures/.
# Bez --reset: MUK i ASBIS se uvoze ako ih nema (--margin 0.2), inače se provjerava njihovo stanje.
# Dokazi (izmjena cijene pobjednika i gubitnika, nestanak pobjednika) mijenjaju staging jednog
# proizvoda; na kraju se staging vraća ponovnim dohvatom iz fixtura, pa shop ostaje kakav je bio.
# --reset briše MUK i ASBIS (njihove proizvode, veze, staging, log i pravila), Microline vraća na
# fixture, zatim radi cijelu provjeru s uvozom MUK → ASBIS i mjeri vrijeme i memoriju ASBIS apply-a.

set -euo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
MODE="check"

for arg in "$@"; do
	case "$arg" in
		--reset) MODE="reset" ;;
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
use ConnectByCode\Import\Links;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;

global $wpdb;

$reset   = 'reset' === ( $args[0] ?? '' );
$fx      = CBC_PATH . 'tests/fixtures/';
$links   = $wpdb->prefix . 'cbc_links';
$feed    = $wpdb->prefix . 'cbc_feed';
$ok      = 0;
$fail    = 0;
$started = microtime( true );

$files = array(
	'microline' => array( 'catalog' => $fx . 'microline-catalog.xml', 'prices' => $fx . 'microline-price-full.xml' ),
	'muk'       => array( 'feed' => $fx . 'muk.xml' ),
	'asbis'     => array( 'catalog' => $fx . 'asbis-itemList.xml', 'prices' => $fx . 'asbis-PriceAvail.xml' ),
);

$check = static function ( string $label, $expected, $actual ) use ( &$ok, &$fail ): bool {
	$pass = (string) $expected === (string) $actual;
	$pass ? ++$ok : ++$fail;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );

	return $pass;
};
$info  = static fn( string $text ) => print( "      {$text}\n" );
$var   = static fn( string $sql ) => $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$apply = static fn( string $id ): array => ( new Applier() )->run( Profiles::get( $id ) );
$zero  = static fn( array $r ): int => '' !== $r['error'] ? -1 : $r['created'] + $r['linked'] + $r['shared'] + $r['offer'] + $r['content'] + $r['gone'] + $r['winner'] + $r['written'] + $r['repriced'];
$fetch = static function ( string $id ) use ( $files ): void {
	foreach ( ( new Fetcher() )->run( Profiles::get( $id ), '', true, $files[ $id ] ) as $r ) {
		if ( 'ok' !== $r['status'] ) {
			throw new RuntimeException( "dohvat {$id}/{$r['source']}: {$r['status']} {$r['message']}" );
		}
	}
};
$finish = static function () use ( &$ok, &$fail, $started ): void {
	printf( "\n%s: %d OK, %d FAIL (%.1f s)\n", $fail ? 'NEUSPJEŠNO' : 'SVE OK', $ok, $fail, microtime( true ) - $started );
	exit( $fail ? 1 : 0 );
};

foreach ( $files as $id => $paths ) {
	foreach ( $paths as $path ) {
		if ( ! is_readable( $path ) ) {
			$check( "fixture {$path}", 'postoji', 'nema' );
			$finish();
		}
	}
}

if ( $reset ) {
	echo "== Reset: samo Microline\n";
	$in     = "'muk','asbis'";
	$shared = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT product_id FROM {$links} WHERE supplier NOT IN ({$in}) AND product_id IN ( SELECT product_id FROM {$links} WHERE supplier IN ({$in}) )" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$owned  = $wpdb->get_col( "SELECT product_id FROM {$links} WHERE supplier IN ({$in}) AND owner = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	wp_defer_term_counting( true );
	foreach ( $owned as $id ) {
		wp_delete_post( (int) $id, true );
	}
	wp_defer_term_counting( false );

	foreach ( array( 'muk', 'asbis' ) as $s ) {
		Profiles::delete( $s );
		foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $t ) {
			$wpdb->delete( $wpdb->prefix . $t, array( 'supplier' => $s ) );
		}
	}

	$offers = new Offers( $writer = new Offer_Writer() );
	array_map( array( $offers, 'touch' ), $shared );
	$offers->settle();
	$written = $writer->flush();
	Links::applied( '', $written['prices'], array() );
	$info( sprintf( 'obrisano proizvoda %d, Microline proizvoda vraćeno na vlastitu ponudu %d', count( $owned ), count( $written['written'] ) ) );

	$fetch( 'microline' );
	$apply( 'microline' );
}

echo "== Preduvjet\n";
if ( ! Profiles::get( 'microline' ) || ! $check( 'Microline veze', 5755, $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = 'microline'" ) ) ) {
	$finish();
}

$expect = array(
	'muk'   => array( 'created' => 615, 'shared' => 28, 'winner' => 21, 'pair' => 'microline,muk' ),
	'asbis' => array( 'created' => 4474, 'shared' => 660, 'winner' => 477, 'pair' => 'asbis,microline' ),
);

foreach ( $expect as $id => $e ) {
	echo "== " . strtoupper( $id ) . "\n";

	if ( ! Profiles::get( $id ) ) {
		$profile = Profiles::save( json_decode( (string) file_get_contents( CBC_PATH . "profiles/{$id}.json" ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$rules   = Rules::for( $profile );
		$rules->set_default( 0.2 );
		$rules->save();
		$fetch( $id );

		$r = $apply( $id );
		$check( 'kreirano', $e['created'], $r['created'] );
		$check( 'povezano s drugim dobavljačem', $e['shared'], $r['shared'] );
		$check( 'promijenjen pobjednik', $e['winner'], $r['winner'] );
		$info( sprintf( 'trajanje apply-a %.2f s, vršna memorija %s', $r['seconds'], size_format( $r['memory'], 1 ) ) );
	} else {
		$info( 'već uvezen: provjerava se stanje u cbc_links' );
		$check( 'kreirano (owner)', $e['created'], $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = '{$id}' AND owner = 1" ) );
		$check( 'povezano s drugim dobavljačem', $e['shared'], $var( "SELECT COUNT(*) FROM {$links} WHERE supplier = '{$id}' AND owner = 0" ) );
		$check( "pobjeđuje u paru {$e['pair']}", $e['winner'], $var( "SELECT COUNT(*) FROM ( SELECT GROUP_CONCAT( supplier ORDER BY supplier ) g, MAX( IF( winner = 1, supplier, NULL ) ) w FROM {$links} GROUP BY product_id ) x WHERE g = '{$e['pair']}' AND w = '{$id}'" ) );
	}

	$check( 'drugi apply: promjena', 0, $zero( $apply( $id ) ) );
}

echo "== Ukupno\n";
$check( 'proizvoda', 10844, $var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" ) );
$check( 'proizvoda s više dobavljača', 688, $var( "SELECT COUNT(*) FROM ( SELECT product_id FROM {$links} GROUP BY product_id HAVING COUNT(*) > 1 ) x" ) );

$pairs = $wpdb->get_results( "SELECT g, w, COUNT(*) n FROM ( SELECT GROUP_CONCAT( supplier ORDER BY supplier ) g, MAX( IF( winner = 1, supplier, NULL ) ) w FROM {$links} GROUP BY product_id HAVING COUNT(*) > 1 ) x GROUP BY g, w", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$won   = array();
foreach ( $pairs as $p ) {
	$won[ $p['g'] . ' → ' . $p['w'] ] = (int) $p['n'];
}
foreach ( array( 'asbis,microline → asbis' => 477, 'asbis,microline → microline' => 182, 'microline,muk → muk' => 21, 'microline,muk → microline' => 7, 'asbis,muk → muk' => 1 ) as $pair => $n ) {
	$check( "pobjednik {$pair}", $n, $won[ $pair ] ?? 0 );
}

echo "== Dokazi (TAPO-C500, EAN 4897098685860)\n";
// Staging back to the fixtures first, so earlier manual edits do not change the proofs.
$fetch( 'asbis' );
$fetch( 'microline' );
$baseline = $zero( $apply( 'asbis' ) ) + $zero( $apply( 'microline' ) );
$info( "staging vraćen na fixture, promjena pri tome: {$baseline}" );

$id       = (int) $var( "SELECT product_id FROM {$links} WHERE supplier = 'asbis' AND sku = 'TAPO-C500'" );
$ml_sku   = (string) $var( "SELECT sku FROM {$links} WHERE supplier = 'microline' AND product_id = {$id}" );
$winner   = static fn() => (string) $var( "SELECT supplier FROM {$links} WHERE product_id = {$id} AND winner = 1" );
$price    = static function () use ( $id ): string {
	clean_post_cache( $id );

	return (string) get_post_meta( $id, '_regular_price', true );
};
$modified = static function () use ( $id ): string {
	clean_post_cache( $id );

	return (string) get_post_field( 'post_modified', $id );
};
$set_cost = static function ( string $supplier, string $sku, float $cost ) use ( $wpdb, $feed ): void {
	$row        = $wpdb->get_row( $wpdb->prepare( "SELECT id, data FROM {$feed} WHERE supplier = %s AND sku = %s", $supplier, $sku ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$data       = json_decode( $row->data, true );
	$data['cost'] = $cost;
	$wpdb->update( $feed, array( 'data' => wp_json_encode( $data ), 'offer_hash' => md5( "korak5-{$supplier}-{$cost}" ) ), array( 'id' => $row->id ) );
};

$check( 'početni pobjednik', 'asbis', $winner() );
$check( 'početna cijena', '38.06', $price() );
$before = $modified();

$set_cost( 'asbis', 'TAPO-C500', 30.0 );
$r = $apply( 'asbis' );
$check( '1) cijena pobjednika 31.72 → 30: zapisa u Woo', 1, $r['written'] );
$check( '1) cijena (30 × 1,2)', '36', $price() );
$check( '1) post_modified isti', $before, $modified() );

$set_cost( 'microline', $ml_sku, 45.0 );
$r = $apply( 'microline' );
$check( '2) cijena gubitnika 46.69 → 45: zapisa u Woo', 0, $r['written'] );
$check( '2) cijena ista', '36', $price() );
$check( '2) post_modified isti', $before, $modified() );

$wpdb->query( $wpdb->prepare( "UPDATE {$feed} SET run = run - 1 WHERE supplier = 'asbis' AND sku = %s", 'TAPO-C500' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$r = $apply( 'asbis' );
$check( '3) nestanak pobjednika: nestalo', 1, $r['gone'] );
$check( '3) promijenjen pobjednik', 1, $r['winner'] );
$check( '3) novi pobjednik', 'microline', $winner() );
$check( '3) cijena = Microline ponuda', (string) ( ( new Offers( new Offer_Writer() ) )->explain( $id )[0]['_price'] ?? '' ), $price() );

echo "== Vraćanje stagingu\n";
$fetch( 'asbis' );
$fetch( 'microline' );
$apply( 'asbis' );
$apply( 'microline' );
$check( 'pobjednik vraćen', 'asbis', $winner() );
$check( 'cijena vraćena', '38.06', $price() );
$check( 'drugi apply asbis + microline: promjena', 0, $zero( $apply( 'asbis' ) ) + $zero( $apply( 'microline' ) ) );

$finish();
PHP

if [ "$MODE" = "reset" ]; then
	wp --path="$WP_ROOT" eval-file "$PHP_FILE" reset
else
	wp --path="$WP_ROOT" eval-file "$PHP_FILE"
fi
