<?php
/**
 * Koraci čarobnjaka na vrhu stranice; wizard.js postavlja is-active, is-done i is-skipped.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_steps = array(
	1 => __( 'Izvor', 'connect-by-code' ),
	2 => __( 'Test i uzorak', 'connect-by-code' ),
	3 => __( 'Mapiranje polja', 'connect-by-code' ),
	4 => __( 'Kategorije i marže', 'connect-by-code' ),
	5 => __( 'Sažetak i uvoz', 'connect-by-code' ),
);
?>
<div class="cdc-wizard-steps">
	<?php foreach ( $cbc_steps as $cbc_num => $cbc_title ) : ?>
	<div class="cdc-wizard-step<?php echo 1 === $cbc_num ? ' is-active' : ''; ?>" data-step="<?php echo (int) $cbc_num; ?>">
		<div class="cdc-wizard-step__num"><?php echo (int) $cbc_num; ?></div>
		<div class="cdc-wizard-step__label"><strong><?php echo esc_html( $cbc_title ); ?></strong></div>
	</div>
		<?php if ( 5 !== $cbc_num ) : ?>
	<div class="cdc-wizard-step__connector"></div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
