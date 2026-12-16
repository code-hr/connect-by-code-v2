<?php
/**
 * R15 MICROLINE, plugin deactivated: the imported photos stay native WordPress attachments the shop shows.
 *
 * @package ConnectByCode
 */

$ok    = 0;
$fail  = 0;
$check = static function ( bool $pass, string $what, string $detail = '' ) use ( &$ok, &$fail ): void {
	$pass ? ++$ok : ++$fail;
	echo ( $pass ? 'OK    ' : 'FAIL  ' ) . $what . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
};

$thumbs = (array) get_option( 'r15_thumbs', array() );
$shown  = 0;

foreach ( $thumbs as $product => $thumb ) {
	$p   = wc_get_product( (int) $product );
	$src = wp_get_attachment_image_src( (int) $thumb, 'full' );
	$html  = $p ? $p->get_image() : '';
	preg_match( '/src="([^"]+)"/', $html, $m );
	$base  = preg_replace( '/\.\w+$/', '', basename( (string) get_attached_file( (int) $thumb ) ) );
	$ok1   = $p && (int) $p->get_image_id() === (int) $thumb && is_array( $src ) && is_file( (string) get_attached_file( (int) $thumb ) ) && str_contains( basename( (string) ( $m[1] ?? '' ) ), $base );
	$shown += $ok1 ? 1 : 0;
	if ( ! $ok1 || basename( (string) ( $m[1] ?? '' ) ) !== basename( (string) $src[0] ) ) {
		echo 'INFO  ' . $product . ': prikaz ' . basename( (string) ( $m[1] ?? '-' ) ) . ', original ' . basename( (string) ( $src[0] ?? '-' ) ) . ' ' . ( $src[1] ?? '' ) . 'x' . ( $src[2] ?? '' ) . "\n";
	}
}

$galleries = (array) get_option( 'r15_galleries', array() );
$kept      = 0;

foreach ( $galleries as $product => $ids ) {
	$p     = wc_get_product( (int) $product );
	$kept += ( $p && array_map( 'intval', $p->get_gallery_image_ids() ) === array_map( 'intval', (array) $ids ) && count( array_filter( (array) $ids, static fn( $a ) => is_file( (string) get_attached_file( (int) $a ) ) ) ) === count( (array) $ids ) ) ? 1 : 0;
}

if ( array() !== $galleries ) {
	$check( count( $galleries ) === $kept, 'galerije ostaju bez plugina (isti ID-evi, datoteke postoje)', $kept . ' / ' . count( $galleries ) );
}

$check( ! is_plugin_active( 'connect-by-code/connect-by-code.php' ), 'plugin isključen' );
$check( count( $thumbs ) > 0 && count( $thumbs ) === $shown, 'fotografije ostaju vidljive bez plugina (WooCommerce prikaz, datoteka postoji)', $shown . ' / ' . count( $thumbs ) );
$extra = array_filter( glob( wp_upload_dir()['basedir'] . '/*/*/*' ), static fn( $f ) => preg_match( '/-\d+x\d+\.\w+$/', $f ) && ! str_contains( $f, 'woocommerce-placeholder' ) );
echo 'INFO  nakon isključivanja dodatnih veličina u uploads: ' . count( $extra ) . "\n";
echo "SUMMARY ok=$ok fail=$fail\n";
