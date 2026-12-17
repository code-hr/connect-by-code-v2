<?php
/**
 * Prices for one supplier: empty fields keep the values from Postavke. wizard.js fills and reads them.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_pricing   = Settings::pricing();
// A saved supplier shows its own values at once, also while its catalog is not read (a pause, a first
// download): never the Postavke values as if they were its own. wizard.js sets the same ones on load.
$cbc_own       = isset( $cbc_supplier_id ) && '' !== (string) $cbc_supplier_id ? Margins::get( (string) $cbc_supplier_id )['pricing'] : array();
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
<div class="cdc-wizard-card" id="cbc-supplier-pricing">
	<div class="cdc-wizard-card__head">
		<span class="dashicons dashicons-chart-line"></span>
		<div class="cdc-wizard-card__title">
			<strong><?php echo esc_html__( 'Cijene za ovog dobavljača', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Prazno polje uzima vrijednost iz Postavki. Upisana vrijednost vrijedi samo za ovog dobavljača.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="cdc-wizard-card__body">
		<?php foreach ( $cbc_amounts as $cbc_key => $cbc_field ) : ?>
		<div class="cdc-wizard-card__body-item">
			<label class="cdc-wizard-card__body-item-label" for="cbc_supplier_<?php echo esc_attr( $cbc_key ); ?>">
				<?php echo esc_html( $cbc_field[0] ); ?>
				<?php echo $cbc_help( $cbc_field[2] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
			</label>
			<div class="cdc-suffix-input">
				<input type="number" id="cbc_supplier_<?php echo esc_attr( $cbc_key ); ?>" data-cbc-pricing="<?php echo esc_attr( $cbc_key ); ?>"
					class="cdc-wizard-card__body-item-input-field" min="0" step="any"
					placeholder="<?php echo esc_attr( $cbc_number( (float) $cbc_pricing[ $cbc_key ] ) ); ?>" value="<?php echo esc_attr( null === ( $cbc_own[ $cbc_key ] ?? null ) ? '' : $cbc_number( (float) $cbc_own[ $cbc_key ] ) ); ?>">
				<span class="suffix"><?php echo esc_html( $cbc_field[1] ); ?></span>
			</div>
		</div>
		<?php endforeach; ?>
		<div class="cdc-wizard-card__body-item">
			<label class="cdc-wizard-card__body-item-label" for="cbc_supplier_rounding"><?php echo esc_html__( 'Zaokruživanje cijena', 'connect-by-code' ); ?></label>
			<?php
			$cbc_dd_name    = 'cbc_supplier_rounding';
			$cbc_dd_id      = 'cbc_supplier_rounding';
			$cbc_dd_value   = (string) ( $cbc_own['rounding'] ?? '' );
			$cbc_dd_choices = $cbc_rounding;
			include CBC_PATH . 'templates/partial-dropdown.php';
			?>
		</div>
	</div>
</div>
