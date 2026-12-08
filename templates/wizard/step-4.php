<?php
/**
 * Step 4: supplier categories → shop categories, a margin per category, the default margin and the
 * rule for unmapped categories. For a template the table is folded behind "Detaljno po kategorijama".
 *
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="4" data-wizard-panel>
	<div class="wizard__main">
		<div class="wizard__box">
			<div class="wizard__card">
				<div class="wizard__card-head wizard__card-head--chart">
					<div>
						<strong><?php echo esc_html__( 'Cijene i kategorije', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu.', 'connect-by-code' ); ?></p>
					</div>
				</div>
				<div class="wizard__card-body">
					<div class="wizard__setting">
						<label for="cbc-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?> <span>*</span>
							<?php echo $cbc_hint( __( 'Vrijedi za sve kategorije bez vlastite marže. 0 znači cijenu bez marže.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?>
						</label>
						<div class="wizard__suffix">
							<input type="number" id="cbc-margin" name="margin" min="0" max="999" step="any" required data-wizard-margin>
							<span>%</span>
						</div>
					</div>
					<div class="wizard__setting">
						<label for="cbc-unmapped"><?php echo esc_html__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?></label>
						<select id="cbc-unmapped" name="unmapped" data-wizard-unmapped>
							<option value="mirror"><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
							<option value="skip"><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
						</select>
					</div>
				</div>
			</div>

			<label class="wizard__toggle" data-wizard-detail-toggle>
				<input type="checkbox" data-wizard-detail>
				<span></span>
				<?php echo esc_html__( 'Detaljno po kategorijama', 'connect-by-code' ); ?>
			</label>

			<table class="table wizard__categories" data-wizard-detail-table>
				<thead>
					<tr>
						<th class="wizard__wrap"><?php echo esc_html__( 'Kategorija dobavljača', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Artikala u uzorku', 'connect-by-code' ); ?></th>
						<th class="wizard__wrap"><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></th>
						<th class="wizard__margin"><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Prazno: marža nadređene kategorije ili zadana marža.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
					</tr>
				</thead>
				<tbody data-wizard-categories></tbody>
			</table>
		</div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary btn--next" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="wizard__tip wizard__tip--chart">
			<?php include CBC_PATH . 'templates/partials/margin-order.php'; ?>
		</div>
	</aside>
</section>
