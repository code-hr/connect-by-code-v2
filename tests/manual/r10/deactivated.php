<?php
/**
 * R10, with Connect deactivated: the imported photo is an ordinary attachment that WordPress and
 * WooCommerce show by themselves (file, URL, product image HTML).
 *
 * @package ConnectByCode
 */

if ( 'cbc-sandbox.invalid' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! str_contains( (string) getcwd(), '/cbc-sandbox/korak-r10.' ) ) {
	echo "FAIL  R10 radi samo u izoliranom WordPressu\n";
	exit( 1 );
}

$id      = (int) file_get_contents( getcwd() . '/main-attachment' );
$product = wc_get_products( array( 'sku' => 'P001', 'limit' => 1 ) )[0] ?? null;
$file    = (string) get_attached_file( $id );
$html    = $product instanceof WC_Product ? $product->get_image( 'woocommerce_thumbnail' ) : '';
$ok      = ! class_exists( 'ConnectByCode\Plugin', false ) && ! class_exists( 'ConnectByCode\Images\Product_Media', false ) && is_file( $file ) && (int) $product->get_image_id() === $id && str_contains( $html, (string) wp_get_attachment_url( $id ) );

echo ( $ok ? 'OK    ' : 'FAIL  ' ) . 'Connect isključen: fotografija ostaje nativni privitak i prikazuje se (' . basename( $file ) . ")\n";
echo 'SUMMARY ok=' . ( $ok ? 1 : 0 ) . ' fail=' . ( $ok ? 0 : 1 ) . "\n";
