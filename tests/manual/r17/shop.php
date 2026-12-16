<?php
/**
 * R17: the isolated shop for the response measurement (korak-r17.sh): a block theme, WooCommerce pages,
 * cash on delivery, one virtual product for the checkout and a known admin password. Prints the product
 * id and the password for the measuring shell (sandbox only, random per run).
 *
 * @package ConnectByCode
 */

defined( 'CBC_SANDBOX_STEP' ) || define( 'CBC_SANDBOX_STEP', 'korak-r17' );

require __DIR__ . '/../r10/lib.php';
require __DIR__ . '/../p2/local-env.php';

// An active (test) license, as on a working shop: without one the plugin's pages lead to the License page.
cbc_p2_license( 'business' );

switch_theme( 'twentytwentyfour' );
// The switch is finished here, as WordPress does on the next load, without WooCommerce queueing thumbnails of
// every attachment (A leaves 200 000: its queue alone exceeds 256 MB; not the plugin's, and not measured).
update_option( 'theme_switched', false );
WC_Install::create_pages();
update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Pouzeće', 'enable_for_virtual' => 'yes' ) );
update_option( 'woocommerce_enable_guest_checkout', 'yes' );
delete_transient( '_wc_activation_redirect' );

$product = new WC_Product_Simple();
$product->set_name( 'R17 kupovina' );
$product->set_regular_price( '10' );
$product->set_virtual( true );
$product->set_status( 'publish' );
$id = $product->save();

$password = wp_generate_password( 20, false );
wp_set_password( $password, (int) get_user_by( 'login', 'cbc-sandbox' )->ID );

r10_check( $id > 0 && 'twentytwentyfour' === get_stylesheet() && wc_get_page_id( 'checkout' ) > 0, 'trgovina za mjerenje: tema, stranice, pouzeće, proizvod', (string) $id );
echo "PRODUCT {$id}\nPASSWORD {$password}\nSUMMARY\n";
