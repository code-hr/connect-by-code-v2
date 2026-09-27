<?php
/**
 * Tab Marža po brendu.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Catalog\Brands;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );
$cbc_catalog     = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_settings    = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_saved_rules = is_array( $cbc_settings['brand_margins'] ?? null ) ? $cbc_settings['brand_margins'] : array();
$cbc_choices     = is_array( $cbc_catalog['selections'] ?? null ) ? $cbc_catalog['selections'] : array();
$cbc_selected    = Brands::selected_ids( $cbc_choices );
$cbc_priced      = Plugin_Settings::supplier_settings( $cbc_settings );
$cbc_brands      = Brands::list_for(
	(string) ( $cbc_supplier_row['slug'] ?? '' ),
	$cbc_catalog,
	$cbc_selected,
	$cbc_choices,
	(float) ( $cbc_priced['margin'] ?? 0 )
);
$cbc_own = 0;

foreach ( $cbc_brands as $cbc_brand_row ) {
	$cbc_brand_key  = (string) ( $cbc_brand_row['key'] ?? '' );
	$cbc_brand_rule = is_array( $cbc_saved_rules[ $cbc_brand_key ] ?? null ) ? $cbc_saved_rules[ $cbc_brand_key ] : array();

	if ( '' !== Calculator::margin_input_value( $cbc_brand_rule ) ) {
		++$cbc_own;
	}
}

$cbc_inherit = count( $cbc_brands ) - $cbc_own;
$cbc_default = (float) ( $cbc_priced['margin'] ?? 0 );
$cbc_default = floor( $cbc_default ) === $cbc_default ? (string) (int) $cbc_default : rtrim( rtrim( number_format( $cbc_default, 2, ',', '' ), '0' ), ',' );
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-categories" id="cbc-brands-form">
	<input type="hidden" name="action" value="cbc_save_brands">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">

	<div class="cdc-categories__main">
		<?php if ( $cbc_saved ) : ?>
			<div class="cdc-notice cdc-notice--success"><p>Marže po brendu su spremljene. Vrijede na sljedećem osvježavanju cijena.</p></div>
		<?php endif; ?>
		<?php if ( '' !== $cbc_error ) : ?>
			<div class="cdc-notice cdc-notice--error"><p><?php echo esc_html( $cbc_error ); ?></p></div>
		<?php endif; ?>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-awards cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Marža po brendu</h2>
				<p>Brendovi iz kategorija označenih za uvoz. Prazno polje ostavlja maržu kategorije. 0 je cijena bez marže.</p>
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
					<?php if ( array() === $cbc_brands ) : ?>
					<tr class="cbc-brand-empty">
						<td colspan="5">Nema brendova u označenim kategorijama.</td>
					</tr>
					<?php else : ?>
						<?php foreach ( $cbc_brands as $cbc_brand ) : ?>
							<?php
							$cbc_key     = (string) $cbc_brand['key'];
							$cbc_rule    = is_array( $cbc_saved_rules[ $cbc_key ] ?? null ) ? $cbc_saved_rules[ $cbc_key ] : array();
							$cbc_value   = Calculator::margin_input_value( $cbc_rule );
							$cbc_inherit = (string) ( $cbc_brand['inherit'] ?? '' );
							$cbc_custom  = '' !== $cbc_value;
							$cbc_shown   = $cbc_custom ? 'Koristi se ' . str_replace( '.', ',', $cbc_value ) . '%' : $cbc_inherit;
							?>
						<tr data-key="<?php echo esc_attr( $cbc_key ); ?>" data-label="<?php echo esc_attr( (string) $cbc_brand['label'] ); ?>" data-inherit="<?php echo esc_attr( $cbc_inherit ); ?>"<?php echo $cbc_custom ? ' class="is-selected"' : ''; ?>>
							<td>
								<?php echo esc_html( (string) $cbc_brand['label'] ); ?>
								<input type="hidden" name="cbc_brand[<?php echo esc_attr( $cbc_key ); ?>][label]" value="<?php echo esc_attr( (string) $cbc_brand['label'] ); ?>">
							</td>
							<td class="cdc-data-table__products"><?php echo (int) $cbc_brand['count']; ?></td>
							<td class="cdc-data-table__type"><?php echo esc_html( $cbc_shown ); ?></td>
							<td class="cdc-data-table__mapping">
								<div class="cdc-form-input-group">
									<input type="number" class="cdc-form-input is-small" step="any"
										name="cbc_brand[<?php echo esc_attr( $cbc_key ); ?>][margin]"
										value="<?php echo esc_attr( $cbc_value ); ?>" placeholder="0">
									<span class="cdc-form-input-suffix">%</span>
								</div>
							</td>
							<td class="cbc-article-actions">
								<button type="button" class="cbc-article-remove" data-cbc-brand-reset data-tooltip="Obriši upisanu maržu za ovaj brend." aria-label="Obriši upisanu maržu za ovaj brend.">
									<span class="dashicons dashicons-image-rotate" aria-hidden="true"></span>
								</button>
							</td>
						</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>

		<div class="cdc-categories__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary"<?php disabled( array() === $cbc_brands ); ?>>
				Spremi marže
			</button>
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
				<dd data-cbc-brand-own><?php echo (int) $cbc_own; ?></dd>
				<dt>Nasljeđuje</dt>
				<dd data-cbc-brand-inherit><?php echo (int) $cbc_inherit; ?></dd>
				<dt>Zadana marža</dt>
				<dd><?php echo esc_html( $cbc_default ); ?>%</dd>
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
</form>
