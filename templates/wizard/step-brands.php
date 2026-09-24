<?php
/**
 * Wizard — Korak 4: Marža po brendu
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel" data-step="4">
	<div class="cdc-categories">
		<div class="cdc-tab-head">
			<span class="dashicons dashicons-awards cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Marža po brendu</h2>
				<p>Brendovi iz kategorija označenih na prethodnom koraku. Prazno polje ostavlja maržu kategorije. 0 je cijena bez marže.</p>
			</div>
		</div>

		<div class="cdc-categories__tools">
			<div class="cdc-search">
				<input type="search" id="cbc-brand-search" placeholder="Pretraži brendove...">
			</div>
		</div>

		<div class="cdc-data-table-wrap">
			<table class="cdc-data-table cdc-category-table">
				<thead>
					<tr>
						<th>Brend</th>
						<th class="cdc-data-table__products">Artikli</th>
						<th class="cdc-data-table__type">Nasljeđuje</th>
						<th class="cdc-data-table__mapping">Marža</th>
					</tr>
				</thead>
				<tbody id="cbc-brand-rows">
					<tr>
						<td colspan="4">Brendovi se učitavaju nakon odabira kategorija.</td>
					</tr>
				</tbody>
			</table>
		</div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step" data-footer-step="4">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
					<span class="dashicons dashicons-arrow-left-alt"></span>
					Natrag
				</button>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
					Nastavi
					<span class="dashicons dashicons-arrow-right-alt"></span>
				</button>
			</div>
		</div>
	</div>
</div>
