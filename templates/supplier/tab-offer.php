<?php
/**
 * Tab Ponuda: čija nabavna cijena i zaliha idu na proizvod koji nudi više dobavljača (isti EAN ili
 * šifra). Pravilo po prioritetu traži plan licence s ponudama.
 *
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_offers = License::allows_offers();
$cbc_rule   = $cbc_offers ? $cbc_rules->data['winner_rule'] : 'price';
?>
<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-wizard-card">
	<?php $cbc_hidden( 'offer' ); ?>
	<div class="cdc-wizard-card__head">
		<span class="dashicons dashicons-randomize"></span>
		<div class="cdc-wizard-card__title">
			<strong><?php echo esc_html__( 'Zajednički proizvodi', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Artikl s istim EAN-om ostaje jedan proizvod. Pravilo bira čija nabavna cijena i zaliha idu na njega; ponuda bez zalihe pobjeđuje samo kad zalihe nema nitko.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="cdc-wizard-card__body">
		<fieldset class="cdc-pick">
			<label class="cdc-pick__option">
				<input type="radio" name="winner_rule" value="price" <?php checked( $cbc_rule, 'price' ); ?>>
				<span><strong><?php echo esc_html__( 'Najniža nabavna cijena', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najjeftinija; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
			</label>
			<label class="cdc-pick__option<?php echo $cbc_offers ? '' : ' is-disabled'; ?>">
				<input type="radio" name="winner_rule" value="priority" <?php checked( $cbc_rule, 'priority' ); ?> <?php disabled( ! $cbc_offers ); ?>>
				<span><strong><?php echo esc_html__( 'Prioritet dobavljača', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html( $cbc_offers ? __( 'Od ponuda na zalihi pobjeđuje dobavljač s višim prioritetom, pa niža cijena.', 'connect-by-code' ) : __( 'Dostupno u višem paketu licence.', 'connect-by-code' ) ); ?></small></span>
			</label>
		</fieldset>
		<div class="cdc-wizard-card__body-item">
			<label class="cdc-wizard-card__body-item-label" for="cbc-priority"><?php echo esc_html__( 'Prioritet ovog dobavljača (−100 do 100)', 'connect-by-code' ); ?></label>
			<input type="number" id="cbc-priority" name="priority" class="cdc-form-input" min="-100" max="100" step="1" value="<?php echo esc_attr( (string) (int) $cbc_rules->data['priority'] ); ?>" <?php disabled( ! $cbc_offers ); ?>>
		</div>
	</div>
	<div class="cdc-wizard-footer"><div class="cdc-wizard-footer__step is-active"><div class="cdc-wizard-footer__actions">
		<button type="submit" class="cdc-btn cdc-btn--primary"><span class="dashicons dashicons-saved"></span> <?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
	</div></div></div>
</form>
