<?php
/**
 * Stock interpretation card — shown when a row maps to Woo stock.
 *
 * @var string                $cbc_stock_mode
 * @var string                $cbc_stock_kind
 * @var array<string, string> $cbc_stock_values
 * @var bool                  $cbc_stock_visible
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;

defined( 'ABSPATH' ) || exit;

$cbc_stock_mode    = Wizard_Controller::stock_mode( array( 'stock_mode' => $cbc_stock_mode ?? 'qty' ) );
$cbc_stock_kind    = in_array( $cbc_stock_kind ?? '', array( 'quantity', 'values' ), true ) ? $cbc_stock_kind : 'quantity';
$cbc_stock_values  = is_array( $cbc_stock_values ?? null ) ? $cbc_stock_values : array();
$cbc_stock_visible  = ! empty( $cbc_stock_visible );
$cbc_stock_saved    = ! empty( $cbc_stock_saved );
$cbc_stock_supplier = '';

if ( isset( $cbc_supplier ) && is_object( $cbc_supplier ) && method_exists( $cbc_supplier, 'id' ) ) {
	$cbc_stock_supplier = (string) $cbc_supplier->id();
}

$cbc_stock_rows    = array() !== $cbc_stock_values ? $cbc_stock_values : array( '' => 'instock' );
$cbc_stock_i       = 0;

if ( 'values' === $cbc_stock_kind && 'qty' === $cbc_stock_mode ) {
	$cbc_stock_mode = 'values';
}

if ( 'quantity' === $cbc_stock_kind && 'values' === $cbc_stock_mode ) {
	$cbc_stock_mode = 'qty';
}
?>
<div class="cdc-stock-card" id="cbc-stock-card" data-cbc-stock-kind="<?php echo esc_attr( $cbc_stock_kind ); ?>"<?php echo '' !== $cbc_stock_supplier ? ' data-cbc-supplier="' . esc_attr( $cbc_stock_supplier ) . '"' : ''; ?><?php echo $cbc_stock_saved ? ' data-cbc-stock-saved="1"' : ''; ?><?php echo $cbc_stock_visible ? '' : ' hidden'; ?>>
	<h3 class="cdc-stock-card__title">Kako tumačiti zalihu ovog dobavljača?</h3>
	<p class="cdc-stock-card__intro" id="cbc-stock-intro">Jedna odluka za cijeli katalog. Uvoz u WooCommerce kasnije koristi ovaj izbor.</p>

	<input type="hidden" name="cbc_stock_fallback" value="outofstock">
	<input type="hidden" name="cbc_stock_kind" id="cbc-stock-kind" value="<?php echo esc_attr( $cbc_stock_kind ); ?>">

	<div class="cdc-stock-card__modes" data-cbc-stock-quantity<?php echo 'quantity' === $cbc_stock_kind ? '' : ' hidden'; ?>>
		<label class="cdc-stock-card__choice">
			<input type="radio" name="cbc_stock_mode" value="qty"<?php checked( $cbc_stock_mode, 'qty' ); ?><?php disabled( $cbc_stock_kind, 'values' ); ?>>
			<span class="cdc-stock-card__choice-body">
				<strong>Upisati broj komada</strong>
				<span>Uvoz upisuje količinu. Status slijedi broj (0 = nema na zalihi).</span>
			</span>
		</label>
		<label class="cdc-stock-card__choice">
			<input type="radio" name="cbc_stock_mode" value="status"<?php checked( $cbc_stock_mode, 'status' ); ?><?php disabled( $cbc_stock_kind, 'values' ); ?>>
			<span class="cdc-stock-card__choice-body">
				<strong>Samo status</strong>
				<span>Bez količine u Woo. Veće od 0 = Na zalihi, inače Nema.</span>
			</span>
		</label>
	</div>

	<div class="cdc-stock-card__values" data-cbc-stock-values<?php echo 'values' === $cbc_stock_kind ? '' : ' hidden'; ?>>
		<input type="hidden" name="cbc_stock_mode" value="values" data-cbc-stock-values-mode<?php echo 'values' === $cbc_stock_kind ? '' : ' disabled'; ?>>
		<p class="cdc-stock-card__values-intro">Vrijednost dobavljača → status. Ako vrijednost nije u tablici: Nema na zalihi.</p>
		<table class="cdc-stock-card__table">
			<thead>
				<tr>
					<th>Vrijednost dobavljača</th>
					<th>Status</th>
					<th></th>
				</tr>
			</thead>
			<tbody id="cbc-stock-value-rows">
				<?php foreach ( $cbc_stock_rows as $cbc_stock_value => $cbc_stock_status ) : ?>
				<tr>
					<td>
						<input type="text" class="cdc-form-input" name="cbc_stock_values[<?php echo (int) $cbc_stock_i; ?>][value]"
							value="<?php echo esc_attr( (string) $cbc_stock_value ); ?>" placeholder="npr. Raspoloživo">
					</td>
					<td>
						<select class="cdc-form-select" name="cbc_stock_values[<?php echo (int) $cbc_stock_i; ?>][status]">
							<?php foreach ( Wizard_Controller::stock_statuses() as $cbc_status_slug => $cbc_status_label ) : ?>
							<option value="<?php echo esc_attr( $cbc_status_slug ); ?>"<?php selected( $cbc_stock_status, $cbc_status_slug ); ?>>
								<?php echo esc_html( $cbc_status_label ); ?>
							</option>
							<?php endforeach; ?>
						</select>
					</td>
					<td>
						<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" data-cbc-stock-remove>Ukloni</button>
					</td>
				</tr>
					<?php ++$cbc_stock_i; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" data-cbc-stock-add>Dodaj vrijednost</button>
	</div>

	<template id="cbc-stock-value-row">
		<tr>
			<td>
				<input type="text" class="cdc-form-input" name="cbc_stock_values[__i__][value]" value="" placeholder="npr. Raspoloživo">
			</td>
			<td>
				<select class="cdc-form-select" name="cbc_stock_values[__i__][status]">
					<?php foreach ( Wizard_Controller::stock_statuses() as $cbc_status_slug => $cbc_status_label ) : ?>
					<option value="<?php echo esc_attr( $cbc_status_slug ); ?>"<?php selected( $cbc_status_slug, 'instock' ); ?>>
						<?php echo esc_html( $cbc_status_label ); ?>
					</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" data-cbc-stock-remove>Ukloni</button>
			</td>
		</tr>
	</template>
</div>
