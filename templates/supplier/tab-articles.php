<?php
/**
 * Tab Marža po artiklu.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Catalog\Articles;
use ConnectByCode\Pricing\Calculator;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );
$cbc_settings    = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_rules       = is_array( $cbc_settings['article_margins'] ?? null ) ? $cbc_settings['article_margins'] : array();
$cbc_catalog     = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_missing     = array();

foreach ( $cbc_rules as $cbc_sku => $cbc_rule ) {
	$cbc_rule = is_array( $cbc_rule ) ? $cbc_rule : array();

	if ( '' === (string) ( $cbc_rule['image'] ?? '' ) ) {
		$cbc_missing[] = (string) $cbc_sku;
	}
}

$cbc_images = array() === $cbc_missing
	? array()
	: Articles::images_for( (string) ( $cbc_supplier_row['slug'] ?? '' ), $cbc_catalog, $cbc_missing );
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-categories" id="cbc-articles-form">
	<input type="hidden" name="action" value="cbc_save_articles">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">

	<div class="cdc-categories__main">
		<?php if ( $cbc_saved ) : ?>
			<div class="cdc-notice cdc-notice--success"><p>Marže po artiklu su spremljene. Vrijede na sljedećem osvježavanju cijena.</p></div>
		<?php endif; ?>
		<?php if ( '' !== $cbc_error ) : ?>
			<div class="cdc-notice cdc-notice--error"><p><?php echo esc_html( $cbc_error ); ?></p></div>
		<?php endif; ?>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-products cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Marža po artiklu</h2>
				<p>Iznimka za jedan artikl. Prazno polje ostavlja maržu brenda ili kategorije. 0 je cijena bez marže.</p>
			</div>
		</div>

		<div class="cdc-categories__tools">
			<div class="cdc-search">
				<div class="cdc-dropdown" id="cbc-article-search-wrap">
					<input type="search" id="cbc-article-search" placeholder="Pretraži šifru ili naziv..." autocomplete="off">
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

		<div class="cdc-data-table-wrap">
			<table class="cdc-data-table cdc-category-table">
				<thead>
					<tr>
						<th>Artikl</th>
						<th class="cdc-data-table__mapping">Marža</th>
						<th class="cbc-article-actions"></th>
					</tr>
				</thead>
				<tbody id="cbc-article-rows">
					<?php if ( array() === $cbc_rules ) : ?>
					<tr class="cbc-article-empty">
						<td colspan="3">Nema marži po artiklu. Pretraži šifru ili naziv da dodaš prvi artikl.</td>
					</tr>
					<?php else : ?>
						<?php $cbc_index = 0; ?>
						<?php foreach ( $cbc_rules as $cbc_sku => $cbc_rule ) : ?>
							<?php
							$cbc_sku   = (string) $cbc_sku;
							$cbc_rule  = is_array( $cbc_rule ) ? $cbc_rule : array();
							$cbc_label = (string) ( $cbc_rule['label'] ?? $cbc_sku );
							$cbc_image = (string) ( $cbc_rule['image'] ?? '' );
							$cbc_image = '' !== $cbc_image ? $cbc_image : (string) ( $cbc_images[ $cbc_sku ] ?? '' );
							$cbc_value = Calculator::margin_input_value( $cbc_rule );
							$cbc_i     = $cbc_index;
							++$cbc_index;
							?>
						<tr data-sku="<?php echo esc_attr( $cbc_sku ); ?>">
							<td class="cbc-article-product">
								<span class="cbc-article-hit">
									<?php if ( '' !== $cbc_image ) : ?>
										<img src="<?php echo esc_url( $cbc_image ); ?>" alt="">
									<?php else : ?>
										<span class="cbc-article-hit__photo"></span>
									<?php endif; ?>
									<span class="cbc-article-hit__text">
										<strong><?php echo esc_html( $cbc_label ); ?></strong>
										<span><?php echo esc_html( $cbc_sku ); ?></span>
									</span>
								</span>
								<input type="hidden" name="cbc_article[<?php echo (int) $cbc_i; ?>][sku]" value="<?php echo esc_attr( $cbc_sku ); ?>">
								<input type="hidden" name="cbc_article[<?php echo (int) $cbc_i; ?>][label]" value="<?php echo esc_attr( $cbc_label ); ?>">
								<input type="hidden" name="cbc_article[<?php echo (int) $cbc_i; ?>][image]" value="<?php echo esc_attr( $cbc_image ); ?>">
							</td>
							<td class="cdc-data-table__mapping">
								<div class="cdc-form-input-group">
									<input type="number" class="cdc-form-input is-small" step="any"
										name="cbc_article[<?php echo (int) $cbc_i; ?>][margin]"
										value="<?php echo esc_attr( $cbc_value ); ?>" placeholder="0">
									<span class="cdc-form-input-suffix">%</span>
								</div>
							</td>
							<td class="cbc-article-actions">
								<button type="button" class="cbc-article-remove" data-cbc-article-remove data-tooltip="Ukloni artikl iz tablice." aria-label="Ukloni artikl iz tablice.">
									<span class="dashicons dashicons-trash" aria-hidden="true"></span>
								</button>
							</td>
						</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>

		<div class="cdc-categories__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary">Spremi marže</button>
		</div>
	</div>

	<aside class="cdc-categories__aside">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong>Sažetak</strong>
			</div>
			<p class="cdc-summary-card__sub">Iznimka vrijedi samo za taj artikl.</p>
			<dl class="cdc-summary-card__list">
				<dt>Iznimke</dt>
				<dd data-cbc-article-count><?php echo count( $cbc_rules ); ?></dd>
			</dl>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-lightbulb"></span>
				<strong>Red marži</strong>
			</div>
			<p>Prazno polje vraća maržu brenda ili kategorije. 0 je cijena bez marže. Promjena vrijedi na sljedećem osvježavanju cijena.</p>
		</div>
	</aside>
</form>
