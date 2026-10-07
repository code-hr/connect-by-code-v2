<?php
/**
 * Tab Marža po artiklu: a margin for one product of this supplier, over every other margin.
 * Business only. wizard.js fills the rows from the catalog answer and the search.
 *
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-articles<?php echo 'articles' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-tab="articles">
	<div class="cdc-wizard-main">
		<div class="cdc-categories">
			<div class="cdc-categories__main">
				<div class="cdc-tab-head">
					<span class="dashicons dashicons-products cdc-tab-head__icon" aria-hidden="true"></span>
					<div>
						<h2><?php echo esc_html__( 'Marža po artiklu', 'connect-by-code' ); ?></h2>
						<p><?php echo esc_html__( 'Iznimka za pojedini artikl ovog dobavljača. Pretraži šifru ili naziv, dodaj artikl i upiši mu maržu. Marža artikla vrijedi pred maržom brenda i kategorije.', 'connect-by-code' ); ?></p>
					</div>
				</div>

				<div class="cdc-categories__tools">
					<div class="cdc-search">
						<div class="cdc-dropdown" id="cbc-article-search-wrap">
							<input type="search" id="cbc-article-search" placeholder="<?php echo esc_attr__( 'Pretraži šifru ili naziv artikla...', 'connect-by-code' ); ?>" autocomplete="off" aria-controls="cbc-article-results">
							<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
								<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
									<path
										d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
										stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
								</svg>
							</button>
							<ul class="cdc-dropdown__menu" id="cbc-article-results"></ul>
						</div>
					</div>
				</div>

				<div class="cdc-table has-foot">
					<table class="cdc-data-table cdc-category-table cdc-article-table">
						<thead>
							<tr>
								<th class="cdc-data-table__name"><?php echo esc_html__( 'Artikl', 'connect-by-code' ); ?></th>
								<th class="cdc-data-table__mapping"><?php echo esc_html__( 'Marža', 'connect-by-code' ); ?> <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="<?php echo esc_attr__( 'Prazno: marža brenda ili kategorije. 0: cijena bez marže.', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Prazno: marža brenda ili kategorije. 0: cijena bez marže.', 'connect-by-code' ); ?>"></button></th>
								<th class="cbc-article-actions"><span class="screen-reader-text"><?php echo esc_html__( 'Makni', 'connect-by-code' ); ?></span></th>
							</tr>
						</thead>
						<tbody id="cbc-article-rows">
							<tr class="cdc-categories__empty-row">
								<td colspan="3"><?php echo esc_html__( 'Marže po artiklu se učitavaju s katalogom dobavljača.', 'connect-by-code' ); ?></td>
							</tr>
						</tbody>
					</table>
				</div>

				<div class="cdc-categories__foot">
					<span class="cdc-categories__count" id="cbc-article-count"></span>
				</div>
			</div>
		</div>

		<?php
		$cbc_tab_action = 'save';
		include CBC_PATH . 'templates/wizard/partial-tab-footer.php';
		?>
	</div>

	<aside class="cdc-wizard-sidebar">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong><?php echo esc_html__( 'Sažetak', 'connect-by-code' ); ?></strong>
			</div>
			<p class="cdc-summary-card__sub"><?php echo esc_html__( 'Marža artikla vrijedi samo za taj artikl.', 'connect-by-code' ); ?></p>
			<dl class="cdc-summary-card__list">
				<dt><?php echo esc_html__( 'Artikala s maržom', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="articleMargins">0</dd>
				<dt><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="margin">—</dd>
			</dl>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-products"></span>
				<strong><?php echo esc_html__( 'Iznimka za artikl', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Pretraga traži artikle ovog dobavljača koji su već u trgovini. Siva brojka pokazuje maržu koju artikl ima po brendu i kategoriji; upisana marža je zamjenjuje.', 'connect-by-code' ); ?></p>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-lightbulb"></span>
				<strong><?php echo esc_html__( 'Artikl izvan trgovine', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( 'Kad dobavljač privremeno makne artikl, njegova marža ostaje spremljena i vrijedi čim se artikl vrati.', 'connect-by-code' ); ?></p>
		</div>

		<?php include CBC_PATH . 'templates/wizard/partial-margin-order.php'; ?>
	</aside>
</div>
