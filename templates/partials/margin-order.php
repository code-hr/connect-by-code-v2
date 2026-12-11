<?php
/**
 * Which margin a product gets: a title and one paragraph, inside the help box of the screen.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Offers;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

if ( Offers::licensed( License::allows_article_margin() ) ) {
	$cbc_margin_order = __( 'Prvo vrijedi marža artikla, zatim marža brenda u najdubljoj kategoriji s upisanom maržom, zatim marža cijelog brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.', 'connect-by-code' );
} elseif ( Offers::licensed( License::allows_brand_margin() ) ) {
	$cbc_margin_order = __( 'Prvo vrijedi marža brenda u najdubljoj kategoriji s upisanom maržom, zatim marža cijelog brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.', 'connect-by-code' );
} else {
	$cbc_margin_order = __( 'Prvo vrijedi marža najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.', 'connect-by-code' );
}
?>
<h3><?php echo esc_html__( 'Red marži', 'connect-by-code' ); ?></h3>
<p><?php echo esc_html( $cbc_margin_order . ' ' . __( 'Siva brojka u polju pokazuje maržu koja vrijedi dok je polje prazno; 0 je marža.', 'connect-by-code' ) ); ?></p>
