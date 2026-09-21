<?php
/**
 * Tab Cijene i pravila — marža, min. zarada, PDV, zaokruživanje.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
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

$cbc_label    = $cbc_supplier->label();
$cbc_raw      = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_settings = Plugin_Settings::supplier_settings( $cbc_raw );
$cbc_plugin   = Plugin_Settings::get();
$cbc_catalog  = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_fields   = is_array( $cbc_catalog['sample_fields'] ?? null ) ? $cbc_catalog['sample_fields'] : array();
$cbc_map      = is_array( $cbc_settings['field_map'] ?? null ) ? $cbc_settings['field_map'] : array();
$cbc_sample   = Calculator::sample_cost( $cbc_map, $cbc_fields );
$cbc_fields_url = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_supplier_id . '&tab=fields' );

$cbc_margin     = Plugin_Settings::supplier_pricing_input( $cbc_raw, 'margin' );
$cbc_min_profit = Plugin_Settings::supplier_pricing_input( $cbc_raw, 'min_profit' );
$cbc_vat        = Plugin_Settings::supplier_pricing_input( $cbc_raw, 'vat_rate' );
$cbc_rounding   = Plugin_Settings::supplier_pricing_overridden( $cbc_raw, 'rounding' )
	? Calculator::sanitize_rounding( (string) ( $cbc_raw['rounding'] ?? '' ) )
	: 'inherit';
$cbc_round_labels = Calculator::rounding_labels_for_supplier();
$cbc_round_label  = $cbc_round_labels[ $cbc_rounding ] ?? $cbc_round_labels['inherit'];
$cbc_ph_margin    = (string) (float) $cbc_plugin['margin'];
$cbc_ph_min       = (string) (float) $cbc_plugin['min_profit'];
$cbc_ph_vat       = (string) (float) $cbc_plugin['vat_rate'];
$cbc_ph_round     = Calculator::sanitize_rounding( (string) $cbc_plugin['rounding'] );
$cbc_chevron      = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	id="cbc-pricing-form" class="cdc-pricing"
	data-sample-cost="<?php echo esc_attr( (string) $cbc_sample['amount'] ); ?>"
	data-sample-key="<?php echo esc_attr( $cbc_sample['key'] ); ?>"
	data-plugin-margin="<?php echo esc_attr( $cbc_ph_margin ); ?>"
	data-plugin-min-profit="<?php echo esc_attr( $cbc_ph_min ); ?>"
	data-plugin-vat="<?php echo esc_attr( $cbc_ph_vat ); ?>"
	data-plugin-rounding="<?php echo esc_attr( $cbc_ph_round ); ?>">

	<input type="hidden" name="action" value="cbc_save_pricing">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">

	<div class="cdc-pricing__main">

		<div class="cdc-notice cdc-notice--error" id="cbc-pricing-error" role="alert"
			style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-notice cdc-notice--success" id="cbc-pricing-success" role="status"
			style="<?php echo $cbc_saved ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-yes"></span>
			<p data-cbc-success-text>
				<?php echo $cbc_saved ? esc_html__( 'Pravila cijena su spremljena.', 'connect-by-code' ) : ''; ?>
			</p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-money-alt cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Cijene i pravila</h2>
				<p>Iz nabavne cijene <?php echo esc_html( $cbc_label ); ?> kataloga računa se Woo cijena: marža, PDV i zaokruživanje.</p>
			</div>
		</div>

		<div class="cdc-wizard-card">
			<div class="cdc-wizard-card__body">
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_margin">
						Zadana marža <button type="button" class="help dashicons dashicons-editor-help"
							data-tooltip="Prazno koristi postavke dodatka. Upisana vrijednost vrijedi samo za ovog dobavljača. Prazna marža na kategoriji koristi ovu zadanu; 0% na kategoriji isključuje maržu."
							aria-label="Prazno koristi postavke dodatka. Upisana vrijednost vrijedi samo za ovog dobavljača."></button>
					</label>
					<div class="cdc-suffix-input">
						<input type="number" id="cbc_margin" name="cbc_margin"
							class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_margin ); ?>"
							value="<?php echo esc_attr( $cbc_margin ); ?>">
						<span class="suffix">%</span>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_min_profit">Min. zarada po proizvodu</label>
					<div class="cdc-suffix-input">
						<input type="number" id="cbc_min_profit" name="cbc_min_profit"
							class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_min ); ?>"
							value="<?php echo esc_attr( $cbc_min_profit ); ?>">
						<span class="suffix">€</span>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_vat_rate">PDV</label>
					<div class="cdc-suffix-input">
						<input type="number" id="cbc_vat_rate" name="cbc_vat_rate"
							class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_vat ); ?>"
							value="<?php echo esc_attr( $cbc_vat ); ?>">
						<span class="suffix">%</span>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_rounding">Zaokruživanje cijena</label>
					<div class="cdc-dropdown">
						<input type="hidden" id="cbc_rounding" name="cbc_rounding" value="<?php echo esc_attr( $cbc_rounding ); ?>">
						<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
							aria-expanded="false">
							<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_round_label ); ?></span>
							<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<ul class="cdc-dropdown__menu" role="listbox">
							<?php foreach ( $cbc_round_labels as $cbc_round_key => $cbc_round_text ) : ?>
							<li class="cdc-dropdown__option<?php echo $cbc_rounding === $cbc_round_key ? ' is-selected' : ''; ?>"
								role="option" data-value="<?php echo esc_attr( $cbc_round_key ); ?>"
								aria-selected="<?php echo $cbc_rounding === $cbc_round_key ? 'true' : 'false'; ?>">
								<?php echo esc_html( $cbc_round_text ); ?>
							</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<div class="cdc-notice cdc-notice--info">
						<span class="dashicons dashicons-info"></span>
						<p>Prazna polja koriste postavke dodatka. Prazna marža na kategoriji koristi zadanu ovog dobavljača (ili dodatka). 0% na kategoriji znači cijenu bez marže. WooCommerce porezi se ne diraju — PDV ulazi u cijenu proizvoda.</p>
					</div>
				</div>
			</div>
		</div>

		<div class="cdc-pricing__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary">
				Spremi pravila
			</button>
		</div>
	</div>

	<aside class="cdc-pricing__aside">
		<div class="cdc-summary-card cdc-pricing-preview">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-calculator"></span>
				<strong>Pregled izračuna</strong>
			</div>
			<p class="cdc-summary-card__sub">Konačna Woo cijena iz uzorka nabavne, s ovim pravilima.</p>

			<p class="cdc-pricing-preview__empty" id="cbc-pricing-empty"<?php echo '' !== $cbc_sample['key'] ? ' hidden' : ''; ?>>
				Mapirajte nabavnu cijenu na tabu
				<a href="<?php echo esc_url( $cbc_fields_url ); ?>">Polja</a>
				(Woo polje Cijena) da biste vidjeli izračun.
			</p>

			<dl class="cdc-pricing-preview__list" id="cbc-pricing-preview"<?php echo '' === $cbc_sample['key'] ? ' hidden' : ''; ?>>
				<dt>Nabavna <span data-cbc-preview="source"><?php echo '' !== $cbc_sample['key'] ? esc_html( $cbc_sample['key'] ) : ''; ?></span></dt>
				<dd data-cbc-preview="cost">—</dd>
				<dt data-cbc-preview="margin-label">Marža</dt>
				<dd data-cbc-preview="margin">—</dd>
				<dt data-cbc-preview="min-label" hidden>Min. zarada</dt>
				<dd data-cbc-preview="min" hidden>—</dd>
				<dt>Neto</dt>
				<dd data-cbc-preview="net">—</dd>
				<dt data-cbc-preview="vat-label" hidden>PDV</dt>
				<dd data-cbc-preview="vat" hidden>—</dd>
				<dt data-cbc-preview="round-label" hidden>Zaokruživanje</dt>
				<dd data-cbc-preview="round" hidden>—</dd>
			</dl>
			<div class="cdc-pricing-preview__total" id="cbc-pricing-total"<?php echo '' === $cbc_sample['key'] ? ' hidden' : ''; ?>>
				<span>Woo cijena</span>
				<strong data-cbc-preview="price">—</strong>
			</div>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-lightbulb"></span>
				<strong>Kako se računa?</strong>
			</div>
			<p>Nabavna + marža (ili min. zarada ako je veća), zatim PDV ako je upisan, zatim zaokruživanje. Ta brojka ide u WooCommerce kao regularna cijena.</p>
		</div>
	</aside>
</form>
