<?php
/**
 * Wizard stepper — prikazuje korake na vrhu wizard stranice.
 *
 * Starter nema marže po brendu, pa njegov čarobnjak preskače taj korak i broji dalje.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var int $cbc_wizard_step Trenutni korak (1–5)
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_wizard_step = isset( $cbc_wizard_step ) ? (int) $cbc_wizard_step : 1;

$cbc_steps = array(
	1 => 'Odabir dobavljača',
	2 => 'Povezivanje',
	3 => 'Kategorije',
	4 => 'Marža po brendu',
	5 => 'Polja',
);

if ( ! License::allows_brand_margin() ) {
	unset( $cbc_steps[4] );
}

$cbc_wizard_last = array_key_last( $cbc_steps );
$cbc_shown       = 0;
?>
<div class="cdc-wizard-steps">
	<?php
	foreach ( $cbc_steps as $cbc_num => $cbc_title ) :
		++$cbc_shown;

		if ( $cbc_num < $cbc_wizard_step ) {
			$cbc_state_class = 'is-done';
		} elseif ( $cbc_num === $cbc_wizard_step ) {
			$cbc_state_class = 'is-active';
		} else {
			$cbc_state_class = '';
		}
		?>
	<div class="cdc-wizard-step <?php echo esc_attr( $cbc_state_class ); ?>" data-step="<?php echo (int) $cbc_num; ?>">
		<div class="cdc-wizard-step__num">
			<?php echo (int) $cbc_shown; ?>
		</div>
		<div class="cdc-wizard-step__label">
			<strong><?php echo esc_html( $cbc_title ); ?></strong>
		</div>
	</div>
		<?php if ( $cbc_num !== $cbc_wizard_last ) : ?>
	<div class="cdc-wizard-step__connector"></div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
