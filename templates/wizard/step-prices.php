<?php
/**
 * Wizard — Cijene i marže.
 *
 * Supplier price rules. Category margins stay on the categories step. Brand and article
 * margins stay on their own tabs after the supplier is saved.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_pricing   = Settings::pricing();
$cbc_roundings = Calculator::roundings();
$cbc_number    = static fn ( float $value ): string => rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
$cbc_help      = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_rounding  = array(
	'' => sprintf(
		/* translators: %s: rounding chosen in Postavke */
		__( 'Kao u Postavkama (%s)', 'connect-by-code' ),
		$cbc_roundings[ $cbc_pricing['rounding'] ] ?? ''
	),
) + $cbc_roundings;
$cbc_amounts   = array(
	'margin'     => array( __( 'Zadana marža', 'connect-by-code' ), '%', __( 'Vrijedi za kategorije bez vlastite marže.', 'connect-by-code' ) ),
	'min_profit' => array( __( 'Min. zarada po proizvodu', 'connect-by-code' ), '€', __( 'Kad marža donosi manje, cijena dobiva ovaj iznos na nabavnu.', 'connect-by-code' ) ),
	'vat'        => array( __( 'PDV', 'connect-by-code' ), '%', __( 'Dodaje se na nabavnu s maržom.', 'connect-by-code' ) ),
);
?>
<div class="cdc-wizard-panel step-prices" data-step="6">
	<div class="cdc-wizard-main">
		<div class="cdc-categories">
			<div class="cdc-categories__main" id="cbc-supplier-pricing">
				<div class="cdc-tab-head">
					<span class="dashicons dashicons-money-alt cdc-tab-head__icon" aria-hidden="true"></span>
					<div>
						<h2>Cijene i marže</h2>
						<p>Zadana marža, najmanja zarada, PDV i zaokruživanje za ovog dobavljača. Prazno polje uzima vrijednost iz Postavki.</p>
					</div>
				</div>

				<div class="cdc-table">
					<table class="cdc-data-table cdc-field-table cdc-field-table--guided cdc-price-table">
						<tbody>
							<tr class="cdc-field-group">
								<td colspan="2"><?php echo esc_html__( 'Zadane postavke cijena', 'connect-by-code' ); ?></td>
							</tr>
							<?php foreach ( $cbc_amounts as $cbc_key => $cbc_field ) : ?>
							<tr>
								<td>
									<label for="cbc_supplier_<?php echo esc_attr( $cbc_key ); ?>">
										<?php echo esc_html( $cbc_field[0] ); ?>
										<?php echo $cbc_help( $cbc_field[2] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</label>
								</td>
								<td>
									<div class="cdc-suffix-input">
										<input type="number" id="cbc_supplier_<?php echo esc_attr( $cbc_key ); ?>" data-cbc-pricing="<?php echo esc_attr( $cbc_key ); ?>"
											class="cdc-form-input" min="0" step="any"
											placeholder="<?php echo esc_attr( $cbc_number( (float) $cbc_pricing[ $cbc_key ] ) ); ?>" value="">
										<span class="suffix"><?php echo esc_html( $cbc_field[1] ); ?></span>
									</div>
								</td>
							</tr>
							<?php endforeach; ?>
							<tr>
								<td>
									<label for="cbc_supplier_rounding"><?php echo esc_html__( 'Zaokruživanje cijena', 'connect-by-code' ); ?></label>
								</td>
								<td>
									<?php
									$cbc_dd_name    = 'cbc_supplier_rounding';
									$cbc_dd_id      = 'cbc_supplier_rounding';
									$cbc_dd_value   = '';
									$cbc_dd_choices = $cbc_rounding;
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step" data-footer-step="6">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
					<span class="dashicons dashicons-arrow-left-alt"></span>
					Nazad
				</button>
				<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
					Nastavi
					<span class="dashicons dashicons-arrow-right-alt"></span>
				</button>
			</div>
		</div>
	</div>

	<aside class="cdc-wizard-sidebar">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong>Sažetak</strong>
			</div>
			<dl class="cdc-summary-card__list">
				<dt>Zadana marža</dt>
				<dd data-cbc-summary="margin">—</dd>
				<dt>Min. zarada</dt>
				<dd data-cbc-summary="minProfit">—</dd>
				<dt>PDV</dt>
				<dd data-cbc-summary="vat">—</dd>
				<dt>Zaokruživanje</dt>
				<dd data-cbc-summary="rounding">—</dd>
				<dt>Kategorije s maržom</dt>
				<dd data-cbc-summary="catMargins">0</dd>
			</dl>
		</div>
		<?php
		$cbc_margin_numbered = true;
		include CBC_PATH . 'templates/wizard/partial-margin-order.php';
		?>
	</aside>
</div>
