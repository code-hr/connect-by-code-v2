<?php
/**
 * Sources of a supplier for sources.js: the connecting screen while a probe runs
 * (partials/connecting.php), then the list (partials/source-list.php), "Dodaj izvor" and the source form, which also edits a source of the list. The wizard's step 2 (its draft, by token)
 * and the supplier's tab Povezivanje (its sample, by supplier; the list shows what is not saved yet).
 *
 * @var string $cbc_source_form  Prefix of the form fields' ids.
 * @var string $cbc_source_field Name of the form fields' array.
 * @var string $cbc_sources_for  Supplier id on the supplier page, '' in the wizard.
 * @var string $cbc_sources_list The list's HTML to start with.
 * @var string $cbc_sources_token The draft's token, when its probe is still running.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_sources_for   = $cbc_sources_for ?? '';
$cbc_sources_list  = $cbc_sources_list ?? '';
$cbc_sources_token = $cbc_sources_token ?? '';
$cbc_sources_text  = array(
	'add'      => __( 'Novi izvor', 'connect-by-code' ),
	'edit'     => __( 'Uredi izvor', 'connect-by-code' ),
	'keep'     => __( 'Upiši samo ako mijenjaš', 'connect-by-code' ),
	'needUrl'  => __( 'Upiši valjanu adresu izvora za odabranu vrstu.', 'connect-by-code' ),
	'needKey'  => __( 'Odaberi ključ po kojem se ovaj izvor spaja s glavnim.', 'connect-by-code' ),
	/* translators: %s: sources, comma-separated */
	'shared'   => __( 'Pristupne podatke dijeli s izvorima: %s. Prazna polja ih zadržavaju zajedničkima; novi upis vrijedi samo za ovaj izvor.', 'connect-by-code' ),
	'certRead' => __( 'Datoteka certifikata se ne može pročitati.', 'connect-by-code' ),
	'drop'     => __( 'Ukloniti ovaj izvor? Njegovo mapiranje se briše; ostali izvori ostaju kakvi jesu.', 'connect-by-code' ),
	'main'     => __( 'Postaviti ovaj izvor kao glavni? Glavni izvor određuje proizvode; ostali se spajaju s njim, pa se ključevi spajanja ponovno traže.', 'connect-by-code' ),
);
?>
<div class="sources" data-sources data-supplier="<?php echo esc_attr( $cbc_sources_for ); ?>" data-token="<?php echo esc_attr( $cbc_sources_token ); ?>">
	<script type="application/json" data-sources-text><?php echo wp_json_encode( $cbc_sources_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<?php include CBC_PATH . 'templates/partials/connecting.php'; ?>
	<div data-sources-list><?php echo $cbc_sources_list; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in partials/source-list.php. ?></div>
	<div class="alert alert--error" role="alert" data-sources-error hidden>
		<span class="alert__icon" aria-hidden="true"></span>
		<p></p>
	</div>
	<button type="button" class="btn btn--ghost" data-source-add><?php echo esc_html__( 'Dodaj izvor', 'connect-by-code' ); ?></button>
	<fieldset class="sources__form" data-source-form hidden disabled>
		<h3 data-source-title></h3>
		<p class="sources__status" data-source-shared hidden></p>
		<?php
		$cbc_source_named = true;
		$cbc_source_block = 'sources';
		include CBC_PATH . 'templates/partials/source-form.php';
		?>
		<div class="sources__actions">
			<button type="button" class="btn btn--ghost" data-source-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary" data-source-test><?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?></button>
		</div>
	</fieldset>
</div>
