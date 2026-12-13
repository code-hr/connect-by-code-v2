<?php
/**
 * An own supplier's logo (Logo, sources.js): a tile of the size of a field that picks an image
 * (PNG, JPG or WebP; the preview at once, never stretched or cut), and a button that removes it.
 * In the wizard the uploaded image's id goes with the new supplier (values[logo]); on the tab
 * Povezivanje (with the supplier) every change is stored at once and fetches nothing.
 *
 * @var string $cbc_logo_supplier The supplier on the tab Povezivanje, '' in the wizard.
 * @var string $cbc_logo_name     Its name, for the image's text.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Logo;
use ConnectByCode\Admin\Supplier_List;

defined( 'ABSPATH' ) || exit;

$cbc_logo_url  = '' !== $cbc_logo_supplier ? Supplier_List::logo( $cbc_logo_supplier ) : '';
$cbc_logo_text = array(
	'add'     => __( 'Dodaj logotip', 'connect-by-code' ),
	'replace' => __( 'Zamijeni logotip', 'connect-by-code' ),
	/* translators: %s: largest size, e.g. 2 MB */
	'invalid' => sprintf( __( 'Logotip mora biti slika PNG, JPG ili WebP, najviše %s.', 'connect-by-code' ), size_format( Logo::MAX_BYTES ) ),
	'saved'   => __( 'Logotip je spremljen.', 'connect-by-code' ),
	'removed' => __( 'Logotip je uklonjen. Slika ostaje u medijateci.', 'connect-by-code' ),
);
?>
<div class="logo" data-logo data-supplier="<?php echo esc_attr( $cbc_logo_supplier ); ?>" data-max="<?php echo (int) Logo::MAX_BYTES; ?>">
	<script type="application/json" data-logo-text><?php echo wp_json_encode( $cbc_logo_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<span class="logo__label" id="<?php echo esc_attr( 'cbc-logo-' . ( '' !== $cbc_logo_supplier ? $cbc_logo_supplier : 'new' ) ); ?>"><?php echo esc_html__( 'Logotip', 'connect-by-code' ); ?></span>
	<div class="logo__row">
		<label class="logo__tile<?php echo '' !== $cbc_logo_url ? ' is-set' : ''; ?>" data-tooltip="<?php echo esc_attr( '' !== $cbc_logo_url ? $cbc_logo_text['replace'] : $cbc_logo_text['add'] ); ?>" data-logo-tile>
			<input type="file" accept="image/png,image/jpeg,image/webp" aria-labelledby="<?php echo esc_attr( 'cbc-logo-' . ( '' !== $cbc_logo_supplier ? $cbc_logo_supplier : 'new' ) ); ?>" data-logo-file>
			<img src="<?php echo esc_url( $cbc_logo_url ); ?>" alt="<?php echo esc_attr( $cbc_logo_name ); ?>" data-logo-image<?php echo '' === $cbc_logo_url ? ' hidden' : ''; ?>>
			<span data-logo-empty<?php echo '' !== $cbc_logo_url ? ' hidden' : ''; ?>><?php echo esc_html__( 'Dodaj', 'connect-by-code' ); ?></span>
		</label>
		<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni logotip', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni logotip', 'connect-by-code' ); ?>" data-logo-remove<?php echo '' === $cbc_logo_url ? ' hidden' : ''; ?>></button>
	</div>
	<?php if ( '' === $cbc_logo_supplier ) : ?>
	<input type="hidden" name="values[logo]" value="" data-logo-id>
	<?php endif; ?>
	<div class="alert alert--error" role="alert" data-logo-alert hidden>
		<span class="alert__icon" aria-hidden="true"></span>
		<p></p>
	</div>
</div>
