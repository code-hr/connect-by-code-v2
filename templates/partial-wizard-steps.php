<?php
/**
 * Wizard stepper — prikazuje korake na vrhu wizard stranice.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var int $cbc_wizard_step  Trenutni korak (1–5)
 * @var int $cbc_wizard_steps Koliko koraka prikazati (opcionalno, default: svi)
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_wizard_step = isset( $cbc_wizard_step ) ? (int) $cbc_wizard_step : 1;

$steps = array(
	1 => 'Odabir dobavljača',
	2 => 'Povezivanje',
	3 => 'Mapiranje kategorija',
	4 => 'Marža po brendu',
	5 => 'Mapiranje polja',
);

if ( isset( $cbc_wizard_steps ) ) {
	$steps = array_slice( $steps, 0, max( 1, (int) $cbc_wizard_steps ), true );
}
?>
<div class="cdc-wizard-steps">
	<?php foreach ( $steps as $num => $title ) :
		if ( $num < $cbc_wizard_step ) {
			$state_class = 'is-done';
		} elseif ( $num === $cbc_wizard_step ) {
			$state_class = 'is-active';
		} else {
			$state_class = '';
		}
		?>
	<div class="cdc-wizard-step <?php echo esc_attr( $state_class . ( 4 === (int) $num && ! \ConnectByCode\License\License_Service::allows_brand_margin() ? ' is-skipped' : '' ) ); ?>">
		<div class="cdc-wizard-step__num">
			<?php echo (int) $num; ?>
		</div>
		<div class="cdc-wizard-step__label">
			<strong><?php echo esc_html( $title ); ?></strong>
		</div>
	</div>
		<?php if ( $num < count( $steps ) ) : ?>
	<div class="cdc-wizard-step__connector"></div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
