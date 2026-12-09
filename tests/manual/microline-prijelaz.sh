#!/usr/bin/env bash
# Prelazak Microlinea na kategorije u dvije razine (grupa → podtip): provjera stanja shopa.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/microline-prijelaz.sh           # samo čita
#   bash wp-content/plugins/connect-by-code/tests/manual/microline-prijelaz.sh --apply   # spremljeni profil: category_path ["@group","@subType"]
#   bash wp-content/plugins/connect-by-code/tests/manual/microline-prijelaz.sh --undo    # vrati category_path "@group"
#
# Pokreće se iz Local "Site shell"-a. Bez interakcije i bez ikakvog poziva prema dobavljaču; svaka
# provjera ispisuje OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.
# --apply i --undo mijenjaju samo polje category_path izvora "prices" u spremljenom profilu microline
# (pristupni podaci ostaju); proizvode i kategorije premješta tek dohvat cjenika i ciklus sadržaja.
# Ništa se ne briše.

set -uo pipefail

MODE="check"
for arg in "$@"; do
	case "$arg" in
		--apply) MODE="apply" ;;
		--undo) MODE="undo" ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --apply, --undo)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-microline)"
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;

global $wpdb;

$mode   = $args[0] ?? 'check';
$id     = 'microline';
$target = array( '@group', '@subType' );
$failed = 0;
$check  = static function ( string $label, $expected, $actual ) use ( &$failed ): void {
	$ok      = $expected === $actual;
	$failed += $ok ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $ok ? 'OK' : 'FAIL', $label, wp_json_encode( $expected, JSON_UNESCAPED_UNICODE ), wp_json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
};
$info = static fn( string $text ) => print( "      {$text}\n" );

$data = Profiles::all()[ $id ] ?? null;
if ( ! is_array( $data ) ) {
	echo "FAIL  dobavljač microline ne postoji u ovom shopu\n";
	exit( 1 );
}

$index = array_search( 'prices', array_column( $data['sources'], 'id' ), true );
if ( false === $index ) {
	echo "FAIL  profil microline nema izvor prices\n";
	exit( 1 );
}

if ( 'check' !== $mode ) {
	$before = $data['sources'][ $index ]['fields']['category_path'] ?? null;
	$data['sources'][ $index ]['fields']['category_path'] = 'apply' === $mode ? $target : '@group';
	Profiles::save( $data );
	$info( sprintf( 'category_path izvora prices: %s → %s', wp_json_encode( $before, JSON_UNESCAPED_UNICODE ), wp_json_encode( $data['sources'][ $index ]['fields']['category_path'], JSON_UNESCAPED_UNICODE ) ) );
}

echo "== Profil\n";
$check( '1. category_path cjenika (inače --apply)', $target, Profiles::all()[ $id ]['sources'][ $index ]['fields']['category_path'] ?? null );

echo "== Staging (nakon dohvata cjenika)\n";
$feed   = Schema::feed();
$levels = array();
$path   = array();
$after  = 0;
do {
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, data FROM {$feed} WHERE supplier = %s AND id > %d ORDER BY id LIMIT 2000", $id, $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $rows as $row ) {
		$after              = (int) $row['id'];
		$p                  = (array) ( json_decode( $row['data'], true )['category_path'] ?? array() );
		$path[ $row['sku'] ] = count( $p );
		$levels[ count( $p ) ] = ( $levels[ count( $p ) ] ?? 0 ) + 1;
	}
} while ( $rows );
ksort( $levels );
$info( 'redaka po broju razina kategorije: ' . wp_json_encode( $levels ) );
$check( '2. redci s grupom i podtipom postoje (inače dohvati cjenik)', true, ( $levels[2] ?? 0 ) > 0 );

$tree  = Categories::tree( $id );
$nodes = array_count_values( array_map( static fn( $n ) => count( $n['path'] ), $tree ) );
ksort( $nodes );
$info( 'stablo na kartici Kategorije i marže, čvorova po razini: ' . wp_json_encode( $nodes ) );

echo "== Ciklus sadržaja\n";
// Rows without a required source (kits only in the price list) are never imported, so they never count.
$need    = implode( '', array_map( static fn( $s ) => $wpdb->prepare( " AND JSON_CONTAINS(JSON_EXTRACT(data, '$._sources'), %s)", wp_json_encode( (string) $s ) ), (array) ( $data['require_sources'] ?? array() ) ) );
$pending = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$feed} WHERE supplier = %s AND content_hash <> content_applied", $id ) . $need ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $need is prepared.
$state   = Scheduler::state( $id );
$running = array_keys( array_filter( array( 'offer' => $state['offer']['phase'] ?? '', 'content' => $state['content']['phase'] ?? '' ) ) );
$check( '3. redaka koji čekaju ciklus sadržaja', 0, $pending );
$check( '3. ciklus u tijeku', array(), $running );

echo "== Kategorije u trgovini\n";
$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
$seen  = array();
foreach ( $terms as $term ) {
	$key          = $term->parent . '|' . Rules::fold( $term->name );
	$seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
}
$parent = array_column( array_map( static fn( $t ) => array( $t->term_id, $t->parent ), $terms ), 1, 0 );
$depth  = static function ( int $term ) use ( $parent ): int {
	for ( $d = 0; $term && $d < 20; $d++ ) {
		$term = (int) ( $parent[ $term ] ?? 0 );
	}
	return $d;
};
$check( '4. duplikati (isti naziv pod istom nadređenom)', 0, count( array_filter( $seen, static fn( $n ) => $n > 1 ) ) );

$links = $wpdb->get_results( $wpdb->prepare( 'SELECT sku, term_id FROM ' . Schema::links() . ' WHERE supplier = %s AND owner = 1 AND term_id > 0', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wrong = 0;
foreach ( $links as $link ) {
	if ( isset( $path[ $link['sku'] ] ) && $path[ $link['sku'] ] > $depth( (int) $link['term_id'] ) ) {
		++$wrong;
	}
}
$check( '4. proizvodi još u grupi umjesto u podkategoriji', 0, $wrong );

$mirrored = array_map( 'intval', Rules::for( Profiles::get( $id ) )->data['mirrored'] );
$counts   = array_column( array_map( static fn( $t ) => array( $t->term_id, $t->count ), $terms ), 1, 0 );
$info( sprintf( 'kategorije koje je plugin stvorio za Microline: %d, bez izravnih proizvoda: %d (ostaju; WooCommerce ih prikazuje s proizvodima podkategorija)', count( $mirrored ), count( array_filter( $mirrored, static fn( $t ) => 0 === (int) ( $counts[ $t ] ?? 0 ) ) ) ) );

echo $failed ? "\nNIJE GOTOVO: {$failed} FAIL\n" : "\nSVE OK: prelazak gotov, sigurno je pokrenuti prvi MSAN uvoz.\n";
exit( $failed ? 1 : 0 );
PHP

wp eval-file "$WORK/check.php" "$MODE"
