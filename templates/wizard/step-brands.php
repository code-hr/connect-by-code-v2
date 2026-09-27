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
		<div class="cdc-categories__main">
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
					<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
						<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
							<path
								d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
								stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
						</svg>
					</button>
				</div>
				<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-brand-refresh">
					<span class="dashicons dashicons-update"></span>
					Osvježi brendove
				</button>
			</div>

			<div class="cdc-data-table-wrap">
				<table class="cdc-data-table cdc-category-table">
					<thead>
						<tr>
							<th>Brend</th>
							<th class="cdc-data-table__products">Artikli</th>
							<th class="cdc-data-table__type">Nasljeđuje</th>
							<th class="cdc-data-table__mapping">Marža</th>
							<th class="cbc-article-actions"></th>
						</tr>
					</thead>
					<tbody id="cbc-brand-rows">
						<tr>
							<td colspan="5">Brendovi se učitavaju nakon odabira kategorija.</td>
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

		<aside class="cdc-categories__aside">
			<div class="cdc-summary-card">
				<div class="cdc-summary-card__head">
					<span class="dashicons dashicons-media-document"></span>
					<strong>Sažetak</strong>
				</div>
				<p class="cdc-summary-card__sub">Vlastita marža vrijedi samo za taj brend. Prazno polje nasljeđuje.</p>
				<dl class="cdc-summary-card__list">
					<dt>Vlastita marža</dt>
					<dd data-cbc-brand-own>0</dd>
					<dt>Nasljeđuje</dt>
					<dd data-cbc-brand-inherit>0</dd>
					<dt>Zadana marža</dt>
					<dd data-cbc-brand-default>—</dd>
				</dl>
			</div>

			<div class="cdc-help-box">
				<div class="cdc-help-box__head">
					<span class="dashicons dashicons-lightbulb"></span>
					<strong>Red marži</strong>
				</div>
				<p>Prvo marža artikla, zatim brenda, zatim kategorije, pa zadana. Promjena vrijedi na sljedećem osvježavanju cijena.</p>
			</div>
		</aside>
	</div>
</div>
