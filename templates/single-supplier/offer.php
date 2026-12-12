<?php
/**
 * Tab Ponuda: whose cost and stock go on a product that several suppliers offer (the same SKU).
 * The priority rule needs a license plan with offers.
 *
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Offers;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_offers = Offers::licensed( License::allows_offers() );
$cbc_rule   = $cbc_offers ? $cbc_rules->data['winner_rule'] : 'price';
?>
<form class="panel panel--randomize" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
	<?php $cbc_hidden( 'offer' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Zajednički proizvodi', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Isti SKU (šifra proizvoda) kod više dobavljača je jedan proizvod; različiti SKU-ovi su uvijek zasebni proizvodi, i s istim EAN-om. Pravilo bira čija nabavna cijena i zaliha idu na njega; ponuda bez zalihe pobjeđuje samo kad zalihe nema nitko.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<fieldset class="pick">
			<label class="pick__option">
				<input type="radio" name="winner_rule" value="price" <?php checked( $cbc_rule, 'price' ); ?>>
				<span><strong><?php echo esc_html__( 'Najniža nabavna cijena', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najjeftinija; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
			</label>
			<label class="pick__option<?php echo $cbc_offers ? '' : ' is-disabled'; ?>">
				<input type="radio" name="winner_rule" value="priority" <?php checked( $cbc_rule, 'priority' ); ?> <?php disabled( ! $cbc_offers ); ?>>
				<span><strong><?php echo esc_html__( 'Prioritet dobavljača', 'connect-by-code' ); ?></strong>
				<small><?php echo esc_html( $cbc_offers ? __( 'Od ponuda na zalihi pobjeđuje dobavljač s višim prioritetom, pa niža cijena.', 'connect-by-code' ) : __( 'Dostupno u višem paketu licence.', 'connect-by-code' ) ); ?></small></span>
			</label>
		</fieldset>
		<div class="panel__row">
			<label for="cbc-priority"><?php echo esc_html__( 'Prioritet ovog dobavljača (−100 do 100)', 'connect-by-code' ); ?></label>
			<input type="number" id="cbc-priority" name="priority" min="-100" max="100" step="1" value="<?php echo esc_attr( (string) (int) $cbc_rules->data['priority'] ); ?>" <?php disabled( ! $cbc_offers ); ?>>
		</div>
	</div>
	<div class="supplier__foot">
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
	</div>
</form>
