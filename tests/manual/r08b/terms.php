<?php
/**
 * R08b concurrent terms. race: two processes started together find-or-create the same 150 product tags
 * (Targets::term, the path of every taxonomy destination and global attribute) and the same 150 nested
 * categories (Categories::term) at the same second. check: every name exists once, no "-2" slug.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Targets;

require __DIR__ . '/lib.php';

$mode = (string) ( $args[0] ?? '' );

if ( 'race' === $mode ) {
	time_sleep_until( (float) ( $args[1] ?? time() ) );

	$categories = new Categories( 'c00000814' );

	for ( $i = 1; $i <= 150; $i++ ) {
		Targets::term( 'R08b oznaka ' . $i, 'product_tag' );
		$categories->term( array( array( 'r08b-root', 'R08b korijen', 0 ), array( 'r08b-' . $i, 'R08b kategorija ' . $i, 0 ) ) );
	}

	echo "race done\n";
	return;
}

global $wpdb;

$double = static function ( string $taxonomy, string $like ): array {
	global $wpdb;

	return array(
		'names' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT t.name) FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE x.taxonomy = %s AND t.name LIKE %s", $taxonomy, $like ) ),
		'terms' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE x.taxonomy = %s AND t.name LIKE %s", $taxonomy, $like ) ),
		'slug2' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE x.taxonomy = %s AND t.name LIKE %s AND t.slug <> LOWER( REPLACE( t.name, ' ', '-' ) )", $taxonomy, $like ) ),
	);
};

$dups = $wpdb->get_results( "SELECT t.term_id, t.name, t.slug, x.parent, x.taxonomy FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE t.name LIKE 'R08b%' AND t.slug <> LOWER( REPLACE( t.name, ' ', '-' ) )" );
echo '' !== (string) wp_json_encode( $dups ) && array() !== $dups ? 'INFO  ' . wp_json_encode( $dups ) . "\n" : '';
$tags = $double( 'product_tag', 'R08b oznaka %' );
$cats = $double( 'product_cat', 'R08b %' );
r10_check( 150 === $tags['names'] && 150 === $tags['terms'] && 0 === $tags['slug2'], 'pojmovi: dva istodobna procesa, svaka oznaka jednom', wp_json_encode( $tags ) );
r10_check( 151 === $cats['names'] && 151 === $cats['terms'] && 0 === $cats['slug2'], 'pojmovi: dva istodobna procesa, svaka kategorija (i zajednički korijen) jednom', wp_json_encode( $cats ) );
r10_summary();
