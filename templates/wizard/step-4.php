<?php
/**
 * Korak 4: kategorije dobavljača → kategorije trgovine, marža po kategoriji, zadana marža i pravilo
 * za nepreslikane kategorije. Kod predloška je tablica skrivena iza "Detaljno po kategorijama".
 *
 * @var callable $cbc_help
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-pricing" data-step="4">
	<div class="cdc-wizard-main">
		<div class="cdc-categories__main">
			<div class="cdc-wizard-card">
				<div class="cdc-wizard-card__head">
					<span class="dashicons dashicons-chart-line"></span>
					<div class="cdc-wizard-card__title">
						<strong><?php echo esc_html__( 'Cijene i kategorije', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu.', 'connect-by-code' ); ?></p>
					</div>
				</div>
				<div class="cdc-wizard-card__body">
					<div class="cdc-wizard-card__body-item">
						<label class="cdc-wizard-card__body-item-label" for="cbc-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?> <span class="cdc-required">*</span>
							<?php echo $cbc_help( __( 'Vrijedi za sve kategorije bez vlastite marže. 0 znači cijenu bez marže.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
						</label>
						<div class="cdc-suffix-input">
							<input type="number" id="cbc-margin" name="margin" class="cdc-wizard-card__body-item-input-field" min="0" max="999" step="any" required>
							<span class="suffix">%</span>
						</div>
					</div>
					<div class="cdc-wizard-card__body-item">
						<label class="cdc-wizard-card__body-item-label" for="cbc-unmapped"><?php echo esc_html__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?></label>
						<select class="cdc-form-select cdc-form-input" id="cbc-unmapped" name="unmapped">
							<option value="mirror"><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
							<option value="skip"><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
						</select>
					</div>
				</div>
			</div>

			<label class="cdc-toggle" id="cbc-cat-detail-toggle">
				<input type="checkbox" id="cbc-cat-detail">
				<span></span>
				<?php echo esc_html__( 'Detaljno po kategorijama', 'connect-by-code' ); ?>
			</label>

			<div class="cdc-table" id="cbc-cat-detail-table">
				<table class="cdc-data-table cdc-category-table">
					<thead>
						<tr>
							<th class="cdc-data-table__name"><?php echo esc_html__( 'Kategorija dobavljača', 'connect-by-code' ); ?></th>
							<th class="cdc-data-table__products"><?php echo esc_html__( 'Artikala u uzorku', 'connect-by-code' ); ?></th>
							<th class="cdc-data-table__type"><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></th>
							<th class="cdc-data-table__mapping"><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_help( __( 'Prazno: marža nadređene kategorije ili zadana marža.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?></th>
						</tr>
					</thead>
					<tbody id="cbc-category-rows"></tbody>
				</table>
			</div>
		</div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="back"><span class="dashicons dashicons-arrow-left-alt"></span> <?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?> <span class="dashicons dashicons-arrow-right-alt"></span></button>
			</div>
		</div>
	</div>

	<aside class="cdc-wizard-sidebar">
		<?php include CBC_PATH . 'templates/wizard/partial-margin-order.php'; ?>
	</aside>
</div>
