<?php
/**
 * Wizard stepper — prikazuje korake na vrhu wizard stranice.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var int $cbc_wizard_step  Trenutni korak (1, 2 ili 3)
 * @var int $cbc_wizard_steps Koliko koraka prikazati (opcionalno, default: svi)
 * @var string $cbc_wizard_step2_label  Podnaslov koraka 2 (opcionalno, default: "Unesite podatke za povezivanje")
 * @var string $cbc_wizard_step3_label  Podnaslov koraka 3 (opcionalno, default: "Kategorije, mapiranja i sinkronizacija")
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_wizard_step        = isset( $cbc_wizard_step )        ? (int) $cbc_wizard_step        : 1;
$cbc_wizard_step2_label = isset( $cbc_wizard_step2_label ) ? (string) $cbc_wizard_step2_label : 'Unesite podatke za povezivanje';
$cbc_wizard_step3_label = isset( $cbc_wizard_step3_label ) ? (string) $cbc_wizard_step3_label : 'Kategorije, mapiranja i sinkronizacija';
$cbc_wizard_step4_label = isset( $cbc_wizard_step4_label ) ? (string) $cbc_wizard_step4_label : 'Postotak po brendu, ako se razlikuje od kategorije';
$cbc_wizard_step5_label = isset( $cbc_wizard_step5_label ) ? (string) $cbc_wizard_step5_label : 'Povežite polja s WooCommerceom';

$steps = array(
	1 => array( 'title' => 'Odabir dobavljača',  'sub' => 'Odaberite dobavljača i tip povezivanja' ),
	2 => array( 'title' => 'Povezivanje',         'sub' => $cbc_wizard_step2_label ),
	3 => array( 'title' => 'Mapiranje kategorija',         'sub' => $cbc_wizard_step3_label ),
	4 => array( 'title' => 'Marža po brendu',  'sub' => $cbc_wizard_step4_label ),
	5 => array( 'title' => 'Mapiranje polja',  'sub' => $cbc_wizard_step5_label ),
);

if ( isset( $cbc_wizard_steps ) ) {
	$steps = array_slice( $steps, 0, max( 1, (int) $cbc_wizard_steps ), true );
}
?>
<div class="cdc-wizard-steps">
    <?php foreach ( $steps as $num => $step ) :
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
            <strong><?php echo esc_html( $step['title'] ); ?></strong>
            <span><?php echo esc_html( $step['sub'] ); ?></span>
        </div>
    </div>
    <?php if ( $num < count( $steps ) ) : ?>
    <div class="cdc-wizard-step__connector"></div>
    <?php endif; ?>
    <?php endforeach; ?>
</div>