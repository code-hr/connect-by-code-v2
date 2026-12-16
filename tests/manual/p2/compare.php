<?php
/**
 * Compares the Hub and local transcripts step by step. Times and the site host differ by nature and are
 * masked: a time is T when set, 0 when not.
 *
 *   php compare.php HUB.json LOCAL.json
 */

[ , $hub_file, $local_file ] = $argv;

require __DIR__ . '/deliberate.php';

$hub   = json_decode( (string) file_get_contents( $hub_file ), true );
$local = json_decode( (string) file_get_contents( $local_file ), true );

if ( ! is_array( $hub ) || ! is_array( $local ) ) {
	echo "FAIL  transkript: Hub " . ( is_array( $hub ) ? 'ok' : 'nema' ) . ', lokalno ' . ( is_array( $local ) ? 'ok' : 'nema' ) . "\n";
	exit( 1 );
}

const TIMES = array( 'as_of', 'refreshed_at', 'specs_at', 'offers_at', 'catalog_at', 'next_catalog', 'next_offers', 'checked_at', 'configured_at', 'created_at', 'time' );

function mask( $value, string $key = '' ) {
	if ( in_array( $key, TIMES, true ) && is_int( $value ) ) {
		return $value > 0 ? 'T' : 0;
	}

	if ( 'host' === $key ) {
		return 'HOST';
	}

	if ( ! is_array( $value ) ) {
		return $value;
	}

	// R11 adds what a waiting refresh waits for to the schedule; the Hub had no such keys.
	if ( 'schedule' === $key ) {
		unset( $value['resume_catalog'], $value['resume_offers'], $value['waits'] );
	}

	$out = array();

	foreach ( $value as $k => $v ) {
		$out[ $k ] = mask( $v, (string) $k );
	}

	return $out;
}

function diff( $a, $b, string $path = '' ): string {
	if ( is_array( $a ) && is_array( $b ) ) {
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $k ) {
			if ( ! array_key_exists( $k, $a ) || ! array_key_exists( $k, $b ) ) {
				return $path . '/' . $k . ' (samo ' . ( array_key_exists( $k, $a ) ? 'Hub' : 'lokalno' ) . ')';
			}

			$d = diff( $a[ $k ], $b[ $k ], $path . '/' . $k );

			if ( '' !== $d ) {
				return $d;
			}
		}

		return array_keys( $a ) === array_keys( $b ) ? '' : $path . ' (redoslijed ključeva)';
	}

	return $a === $b ? '' : $path . ': Hub ' . json_encode( $a, JSON_UNESCAPED_UNICODE ) . ', lokalno ' . json_encode( $b, JSON_UNESCAPED_UNICODE );
}

$fails = 0;
$items = 0;

if ( count( $hub ) !== count( $local ) ) {
	echo 'FAIL  broj koraka: očekivano ' . count( $hub ) . ', dobiveno ' . count( $local ) . "\n";
	++$fails;
}

// The hub's /v1/site also carried its own view of the license; the plugin never read it (Slots::loose()
// takes the connections), and the license is the signed one from connect.code.hr.
$skipped = 0;
$noted   = array();

foreach ( $hub as $i => [ $label, $answer ] ) {
	$mine = $local[ $i ] ?? array( '', null );

	if ( str_starts_with( $label, 'site' ) && isset( $answer['license'] ) ) {
		unset( $answer['license'] );
		++$skipped;
	}

	[ $answer, $mine[1] ] = cbc_p2_deliberate( $answer, $mine[1], $noted, (string) $label );
	$d    = $label === $mine[0] ? diff( mask( $answer ), mask( $mine[1] ) ) : 'drugi korak: ' . $mine[0];
	$n    = count( $answer['items'] ?? $answer['skus'] ?? array() );
	$items += $n;

	if ( '' === $d ) {
		printf( "OK    Hub = lokalno: %s%s\n", $label, isset( $answer['error'] ) ? ' (' . $answer['error'][0] . ' ' . $answer['error'][1] . ')' : ( $n ? " ({$n})" : '' ) );
	} else {
		printf( "FAIL  Hub = lokalno: %s: %s\n", $label, $d );
		++$fails;
	}
}

printf( "INFO  uspoređeno koraka: %d, stavki: %d; izuzeto: license u /v1/site (%d, V1 ga ne čita), %s\n", count( $hub ), $items, $skipped, cbc_p2_deliberate_note( $noted ) );
exit( $fails ? 1 : 0 );
