<?php
/**
 * Help box: which margin a product gets.
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

if ( License::allows_article_margin() ) {
	$cbc_margin_order = 'Prvo vrijedi marža artikla, zatim marža brenda u kategoriji, zatim marža brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
} elseif ( License::allows_brand_margin() ) {
	$cbc_margin_order = 'Prvo vrijedi marža brenda u kategoriji, zatim marža brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
} else {
	$cbc_margin_order = 'Prvo vrijedi marža najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
}
?>
<div class="cdc-help-box">
	<div class="cdc-help-box__head">
		<span class="dashicons dashicons-chart-line"></span>
		<strong>Red marži</strong>
	</div>
	<p><?php echo esc_html( $cbc_margin_order ); ?> Siva brojka u polju pokazuje maržu koja vrijedi dok je polje prazno.</p>
</div>
