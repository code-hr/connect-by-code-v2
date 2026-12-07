<?php
/**
 * Wizard — Završetak.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-finish" data-step="7">
	<div class="cdc-wizard-main">
		<div class="cdc-categories">
			<div class="cdc-categories__main">
				<div class="cdc-tab-head">
					<span class="dashicons dashicons-yes-alt cdc-tab-head__icon" aria-hidden="true"></span>
					<div>
						<h2>Završetak</h2>
						<p>Provjeri sažetak. Uvoz može krenuti odmah ili ostati nespreman dok ga ne pokreneš. Postavke ostaju na stranici dobavljača.</p>
					</div>
				</div>

				<div class="cdc-table">
					<table class="cdc-data-table cdc-field-table cdc-field-table--guided cdc-finish-table">
						<tbody>
							<tr class="cdc-field-group">
								<td colspan="2"><?php echo esc_html__( 'Povezivanje', 'connect-by-code' ); ?></td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Naziv dobavljača', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="label">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Broj izvora podataka', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="sources">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Status povezivanja', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="connection">—</td>
							</tr>

							<tr class="cdc-field-group">
								<td colspan="2"><?php echo esc_html__( 'Polja', 'connect-by-code' ); ?></td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Broj mapiranih polja', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="mapped">0</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Uvoz glavne fotografije', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="photos">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Uvoz galerije', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="gallery">—</td>
							</tr>

							<tr class="cdc-field-group">
								<td colspan="2"><?php echo esc_html__( 'Kategorije', 'connect-by-code' ); ?></td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Odabrane kategorije', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="cats">0</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Artikala u odabiru', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="selectionCount">0</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Dostupni artikli', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="available">0</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Nedostupni artikli', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="unavailable">0</td>
							</tr>
							<tr data-cbc-summary-row="requested" hidden>
								<td><?php echo esc_html__( 'Artikli na upit', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="requested">0</td>
							</tr>

							<tr class="cdc-field-group">
								<td colspan="2"><?php echo esc_html__( 'Cijene i marže', 'connect-by-code' ); ?></td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="margin">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Minimalna zarada', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="minProfit">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'PDV', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="vat">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Zaokruživanje', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="rounding">—</td>
							</tr>
							<tr>
								<td><?php echo esc_html__( 'Kategorije s maržom', 'connect-by-code' ); ?></td>
								<td data-cbc-summary="catMargins">0</td>
							</tr>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step" data-footer-step="7">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
					<span class="dashicons dashicons-arrow-left-alt"></span>
					Nazad
				</button>
				<div class="cdc-wizard-footer__actions">
					<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="save">
						<span class="dashicons dashicons-saved"></span>
						Završi i pokreni uvoz
					</button>
					<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="save" data-skip-import="1">
						Završi bez uvoza
					</button>
				</div>
			</div>
		</div>
	</div>

	<aside class="cdc-wizard-sidebar">
		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-controls-play"></span>
				<strong><?php echo esc_html__( 'Uvoz proizvoda', 'connect-by-code' ); ?></strong>
			</div>
			<dl class="cdc-summary-card__list">
				<dt><?php echo esc_html__( 'U odabiru', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="selectionCount">0</dd>
				<dt><?php echo esc_html__( 'Dostupno', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="available">0</dd>
				<dt><?php echo esc_html__( 'Nedostupno', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="unavailable">0</dd>
			</dl>
			<p data-cbc-summary-row="requested" hidden><?php echo esc_html__( 'Na upit:', 'connect-by-code' ); ?> <span data-cbc-summary="requested">0</span></p>
			<p><?php echo esc_html__( 'Ovo nije broj novih WooCommerce proizvoda. Pravila uvoza mogu preskočiti artikl, a isti EAN može se spojiti s postojećim proizvodom.', 'connect-by-code' ); ?></p>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-yes-alt"></span>
				<strong><?php echo esc_html__( 'Završetak povezivanja', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Završi i pokreni uvoz odmah počinje unos proizvoda iz odabira.', 'connect-by-code' ); ?></p>
			<p><?php echo esc_html__( 'Završi bez uvoza sprema konfiguraciju i ne pokreće prvi uvoz. Neće ga pokrenuti ni raspored, dok uvoz ne pokreneš sam.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</div>
