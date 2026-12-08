<?php
/**
 * Korak 3: mapiranje polja vlastitog izvora. Prijedlog dolazi iz detekcije; predložak ovaj korak preskače.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-3" data-step="3">
	<div class="cdc-wizard-main">
		<div class="cdc-tab-head">
			<span class="dashicons dashicons-tag cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2><?php echo esc_html__( 'Mapiranje polja', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Za svako polje iz feeda odaberi što puni u trgovini. Prijedlog je složen prema nazivima polja. Obavezno: šifra, naziv, nabavna cijena i zaliha ili dostupnost.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="cdc-table">
			<table class="cdc-data-table cdc-field-table">
				<thead>
					<tr>
						<th class="cdc-field-table__source"><?php echo esc_html__( 'Polje u feedu', 'connect-by-code' ); ?></th>
						<th class="cdc-field-table__values"><?php echo esc_html__( 'Primjeri vrijednosti', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Popunjeno', 'connect-by-code' ); ?></th>
						<th class="cdc-field-table__woo"><?php echo esc_html__( 'Puni u trgovini', 'connect-by-code' ); ?></th>
					</tr>
				</thead>
				<tbody id="cbc-field-rows"></tbody>
			</table>
		</div>

		<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Pregled s ovim mapiranjem', 'connect-by-code' ); ?></h3>
		<div id="cbc-preview"></div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="back"><span class="dashicons dashicons-arrow-left-alt"></span> <?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
				<div class="cdc-wizard-footer__actions">
					<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?> <span class="dashicons dashicons-arrow-right-alt"></span></button>
					<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="preview"><span class="dashicons dashicons-update"></span> <?php echo esc_html__( 'Osvježi pregled', 'connect-by-code' ); ?></button>
				</div>
			</div>
		</div>
	</div>
</div>
