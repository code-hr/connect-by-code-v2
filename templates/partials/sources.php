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
	'add'        => __( 'Novi izvor', 'connect-by-code' ),
	'edit'       => __( 'Uredi izvor', 'connect-by-code' ),
	'keep'       => __( 'Upiši samo ako mijenjaš', 'connect-by-code' ),
	'needUrl'    => __( 'Upiši valjan URL izvora (http:// ili https://).', 'connect-by-code' ),
	'needHost'   => __( 'Upiši adresu poslužitelja (npr. ftp.dobavljac.hr) i, ako treba, port.', 'connect-by-code' ),
	'needPath'   => __( 'Odaberi datoteke na poslužitelju ili upiši putanju datoteke.', 'connect-by-code' ),
	'needKey'    => __( 'Odaberi datoteku privatnog ključa.', 'connect-by-code' ),
	'needCert'   => __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ),
	'needJoin'   => __( 'Odaberi ključ po kojem se ovaj izvor spaja s glavnim.', 'connect-by-code' ),
	'needLink'   => __( 'Odaberi ključ ovog izvora i ključ povezanog izvora.', 'connect-by-code' ),
	'needFile'   => __( 'Odaberi datoteku za analizu.', 'connect-by-code' ),
	/* translators: %s: sources, comma-separated */
	'shared'     => __( 'Pristupne podatke dijeli s izvorima: %s. Prazna polja ih zadržavaju zajedničkima; novi upis vrijedi samo za ovaj izvor.', 'connect-by-code' ),
	'certRead'   => __( 'Datoteka certifikata ili ključa se ne može pročitati.', 'connect-by-code' ),
	'trustTitle' => __( 'Potvrditi ključ SFTP poslužitelja?', 'connect-by-code' ),
	/* translators: %s: key fingerprint */
	'trust'      => __( 'Poslužitelj se predstavlja otiskom %s. Potvrdi samo ako je jednak otisku koji je dao dobavljač. Nakon potvrde šalju se pristupni podaci i preuzima se datoteka; promijenjeni ključ uvijek prekida vezu.', 'connect-by-code' ),
	'trustOk'    => __( 'Potvrdi ključ', 'connect-by-code' ),
	'drop'       => __( 'Ukloniti ovaj izvor? Njegovo mapiranje se briše; ostali izvori ostaju kakvi jesu.', 'connect-by-code' ),
	'main'       => __( 'Postaviti ovaj izvor kao glavni? Glavni izvor određuje proizvode; ostali se spajaju s njim, pa se ključevi spajanja ponovno traže.', 'connect-by-code' ),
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
	<button type="button" class="btn btn--ghost btn--plus" data-source-add><?php echo esc_html__( 'Dodaj izvor', 'connect-by-code' ); ?></button>
	<fieldset class="connect sources__form" data-source-form hidden disabled>
		<h3 data-source-title></h3>
		<p class="sources__status" data-source-shared hidden></p>
		<?php
		$cbc_source_named = true;
		$cbc_source_level = 'h4';
		$cbc_source_local = true;
		include CBC_PATH . 'templates/partials/source-form.php';
		$cbc_source_local = false;
		?>
		<div class="sources__actions">
			<button type="button" class="btn btn--ghost" data-source-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary" data-source-test><?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?></button>
		</div>
	</fieldset>
</div>
