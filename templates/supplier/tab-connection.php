<?php
/**
 * Tab Povezivanje — uređivanje spremljenih credentials.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 * @var array<string, mixed>                             $cbc_credentials
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Credential_Renderer;
use ConnectByCode\Admin\Wizard_Controller;

defined( 'ABSPATH' ) || exit;

$cbc_credentials = isset( $cbc_credentials ) && is_array( $cbc_credentials ) ? $cbc_credentials : array();
$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );

$cbc_values = $cbc_credentials;
unset( $cbc_values['cert_pem'], $cbc_values['key_pem'], $cbc_values['ca_pem'] );

if ( '' !== trim( (string) ( $cbc_credentials['cert_pem'] ?? '' ) ) ) {
	$cbc_values['p12']         = '1';
	$cbc_values['client_file'] = '1';
	$cbc_values['key_file']    = '1';
	$cbc_values['ca_file']     = '1';
}

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	enctype="multipart/form-data" id="cbc-connection-form" class="cdc-connection">

	<input type="hidden" name="action" value="cbc_save_connection">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier->id() ); ?>">
	<input type="hidden" name="cbc_supplier_id" id="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">

	<div class="cdc-connection__main">

		<div class="cdc-connection__busy" id="cbc-connection-busy" hidden>
			<div class="cdc-connection__busy-card">
				<span class="cdc-connection__spinner" aria-hidden="true"></span>
				<p class="cdc-connection__busy-status" id="cbc-connection-busy-status" aria-live="polite">Spajanje…</p>
				<div class="cdc-connection__progress">
					<div class="cdc-overview__bar" aria-hidden="true">
						<span class="cdc-overview__bar-fill" id="cbc-connection-busy-fill" style="width:0%"></span>
					</div>
					<span class="cdc-connection__pct" id="cbc-connection-busy-pct">0%</span>
				</div>
			</div>
		</div>

		<div class="cdc-notice cdc-notice--error" id="cbc-connection-error" role="alert"
			style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-notice cdc-notice--success" id="cbc-connection-success" role="status"
			style="<?php echo $cbc_saved ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-yes"></span>
			<p data-cbc-success-text><?php echo $cbc_saved ? esc_html__( 'Podaci za povezivanje su spremljeni.', 'connect-by-code' ) : ''; ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-admin-network cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Podaci za povezivanje</h2>
				<p>Unesite pristupne podatke koje ste dobili od dobavljača. Ako niste sigurni koje podatke
					koristiti, kontaktirajte svog prodajnog predstavnika.</p>
			</div>
			<img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo() ); ?>"
				alt="<?php echo esc_attr( $cbc_supplier->label() ); ?>" class="cdc-connection__logo">
		</div>

		<div class="cdc-connection__form">
			<?php Credential_Renderer::render( $cbc_supplier, $cbc_values ); ?>
		</div>

		<div class="cdc-connection__actions">
			<button type="button" class="cdc-btn cdc-btn--ghost" data-connection="test">
				<span class="dashicons dashicons-admin-settings"></span>
				Testiraj vezu
			</button>
			<button type="submit" class="cdc-btn cdc-btn--primary">
				Spremi izmjene
			</button>
		</div>
	</div>

	<aside class="cdc-connection__aside">
		<div class="cdc-help-box is-safe">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-shield"></span>
				<strong>Sigurna veza</strong>
			</div>
			<p>Svi osjetljivi podaci (lozinke, certifikati) su šifrirani i pohranjuju se samo na vašem serveru.
				Ne dijelimo vaše podatke s trećim stranama.</p>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong>Upute</strong>
			</div>
			<ol class="cdc-help-box__list">
				<li>Izmijenite pristupne podatke ako ih je dobavljač promijenio.</li>
				<li>Učitajte novi certifikat samo ako ga mijenjate — postojeći ostaje spremljen.</li>
				<li>Spremi izmjene pohranjuje podatke bez novog poziva prema dobavljaču.</li>
				<li>Testiraj vezu samo provjerava prijavu dok se podaci za povezivanje ne promijene. Ako promijeniš korisničko ime, lozinku ili certifikat, ponovno se preuzimaju kategorije i polja.</li>
			</ol>
		</div>
	</aside>
</form>
