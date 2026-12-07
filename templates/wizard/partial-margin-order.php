<?php
/**
 * Help box: which margin a product gets.
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

if ( License::allows_article_margin() ) {
	$cbc_margin_steps = array(
		__( 'Marža artikla', 'connect-by-code' ),
		__( 'Marža brenda u kategoriji', 'connect-by-code' ),
		__( 'Marža brenda', 'connect-by-code' ),
		__( 'Najdublja kategorija s upisanom maržom', 'connect-by-code' ),
		__( 'Zadana marža dobavljača', 'connect-by-code' ),
		__( 'Marža iz Postavki', 'connect-by-code' ),
	);
	$cbc_margin_order = 'Prvo vrijedi marža artikla, zatim marža brenda u kategoriji, zatim marža brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
} elseif ( License::allows_brand_margin() ) {
	$cbc_margin_steps = array(
		__( 'Marža brenda u kategoriji', 'connect-by-code' ),
		__( 'Marža brenda', 'connect-by-code' ),
		__( 'Najdublja kategorija s upisanom maržom', 'connect-by-code' ),
		__( 'Zadana marža dobavljača', 'connect-by-code' ),
		__( 'Marža iz Postavki', 'connect-by-code' ),
	);
	$cbc_margin_order = 'Prvo vrijedi marža brenda u kategoriji, zatim marža brenda, zatim najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
} else {
	$cbc_margin_steps = array(
		__( 'Najdublja kategorija s upisanom maržom', 'connect-by-code' ),
		__( 'Zadana marža dobavljača', 'connect-by-code' ),
		__( 'Marža iz Postavki', 'connect-by-code' ),
	);
	$cbc_margin_order = 'Prvo vrijedi marža najdublje kategorije s upisanom maržom, zatim zadana marža dobavljača, pa ona iz Postavki.';
}
?>
<div class="cdc-help-box">
	<div class="cdc-help-box__head">
		<span class="dashicons dashicons-chart-line"></span>
		<strong>Red marži</strong>
	</div>
	<?php if ( ! empty( $cbc_margin_numbered ) ) : ?>
	<ol class="cdc-help-box__list">
		<?php foreach ( $cbc_margin_steps as $cbc_margin_step ) : ?>
		<li><?php echo esc_html( $cbc_margin_step ); ?></li>
		<?php endforeach; ?>
	</ol>
	<p>Siva brojka u polju pokazuje maržu koja vrijedi dok je polje prazno.</p>
	<?php else : ?>
	<p><?php echo esc_html( $cbc_margin_order ); ?> Siva brojka u polju pokazuje maržu koja vrijedi dok je polje prazno.</p>
	<?php endif; ?>
</div>
<?php
$cbc_margin_numbered = false;
