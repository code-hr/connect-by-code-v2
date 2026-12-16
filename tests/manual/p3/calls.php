<?php
/**
 * Compares the supplier requests of both sides (the fixture server's request logs), allowing only what 2.1.0
 * changed on purpose:
 *
 *  - R03a: the MSAN check keeps its GetCategoriesList answer for the connection, so the first catalog refresh
 *    does not ask again (the Hub asked twice in a row);
 *  - ALSO datasheets (SCI): for the chosen products the same set (the order may differ, R04d). Before the shop
 *    chose categories both read the same number of sample products (Also_Catalog::wanted(): SAMPLE_ITEMS, longest
 *    content first); which ones differs, since 2.1.0 keeps every source column in a row's content (R15). A sample
 *    that is also chosen later is not read again within a week (both sides), so the local side reads no more
 *    samples than the Hub.
 *
 * Everything else must be the same requests in the same order.
 *
 *   php calls.php HUB.log LOCAL.log LOCAL.json
 */

[ , $hub_file, $local_file, $transcript ] = $argv;

$hub   = file( $hub_file, FILE_IGNORE_NEW_LINES ) ?: array();
$local = file( $local_file, FILE_IGNORE_NEW_LINES ) ?: array();

// The ALSO products the shop chose (every products page of the local transcript).
$chosen = array();

foreach ( (array) json_decode( (string) file_get_contents( $transcript ), true ) as [ $label, $answer ] ) {
	if ( str_starts_with( (string) $label, 'also: products' ) ) {
		foreach ( (array) ( $answer['items'] ?? array() ) as $item ) {
			$chosen[ (string) $item['sku'] ] = true;
		}
	}
}

$noted = array( 'categories' => 0 );

$shape = static function ( array $lines, string $side ) use ( &$noted ): array {
	$out    = array();
	$sheets = array();

	foreach ( $lines as $i => $line ) {
		if ( 'hub' === $side && str_ends_with( $line, '/GetCategoriesList.aspx' ) && ( $lines[ $i - 1 ] ?? '' ) === $line ) {
			++$noted['categories'];
			continue;
		}

		if ( preg_match( '#^GET /cby\.also\.com/cop/product/([^/]+)/[^/]+/datasheet\.do$#', $line, $m ) ) {
			$sheets[] = $m[1];

			// All datasheets stand together where the first was, as one set.
			if ( ! in_array( 'DATASHEETS', $out, true ) ) {
				$out[] = 'DATASHEETS';
			}
			continue;
		}

		$out[] = $line;
	}

	return array( $out, array_unique( $sheets ) );
};

[ $hub_lines, $hub_sheets ]     = $shape( $hub, 'hub' );
[ $local_lines, $local_sheets ] = $shape( $local, 'local' );

// Datasheets only one side read: samples outside the choice, never more on the local side.
$hub_only   = array_values( array_diff( $hub_sheets, $local_sheets ) );
$local_only = array_values( array_diff( $local_sheets, $hub_sheets ) );
$outside    = array() === array_filter( array_merge( $hub_only, $local_only ), static fn ( string $sku ): bool => isset( $chosen[ $sku ] ) );
$same    = $hub_lines === $local_lines && $outside && count( $local_only ) <= count( $hub_only );

printf(
	"%s  pozivi prema dobavljačima (popis zahtjeva poslužitelju fixturea; MSAN kategorije jednom %d, R03a; ALSO podatkovni listovi oboje %d kao skup, uzorci prije odabira, Hub %s / lokalno %s, R15): očekivano isto, dobiveno %s\n",
	$same ? 'OK  ' : 'FAIL',
	$noted['categories'],
	count( array_intersect( $hub_sheets, $local_sheets ) ),
	implode( ',', $hub_only ) ?: '-',
	implode( ',', $local_only ) ?: '-',
	$same ? 'isto' : 'drugačije: ' . implode( ' ', array_slice( array_merge( array_diff( $hub_lines, $local_lines ), array( '|' ), array_diff( $local_lines, $hub_lines ) ), 0, 12 ) )
);
exit( $same ? 0 : 1 );
