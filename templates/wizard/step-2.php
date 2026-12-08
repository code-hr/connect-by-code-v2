<?php
/**
 * Korak 2: probni dohvat u pozadini (najviše 50 MB, 60 s) i uzorak: broj zapisa i prva tri proizvoda.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-2" data-step="2">
	<div class="cdc-wizard-main">
		<div class="cdc-wizard-panel__head">
			<div>
				<h2><?php echo esc_html__( 'Test i uzorak', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Probni dohvat čita najviše 50 MB i ništa ne upisuje u trgovinu.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="cdc-wizard-busy" id="cbc-probe-busy" hidden>
			<div class="cdc-wizard-busy__card">
				<span class="cdc-wizard-busy__spinner" aria-hidden="true"></span>
				<p class="cdc-wizard-busy__status" id="cbc-probe-status" aria-live="polite"></p>
			</div>
		</div>

		<div id="cbc-probe-result"></div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="back"><span class="dashicons dashicons-arrow-left-alt"></span> <?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next" disabled><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?> <span class="dashicons dashicons-arrow-right-alt"></span></button>
			</div>
		</div>
	</div>
</div>
