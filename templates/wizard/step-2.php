<?php
/**
 * Wizard — Korak 2: Povezivanje
 *
 * Renders one credential block per supported supplier. Only the block matching
 * the step 1 selection is shown; the controller reads just that slug on save.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry $cbc_registry
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Credential_Renderer;

defined( 'ABSPATH' ) || exit;

$cbc_error = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
?>
<div class="cdc-wizard-panel step-2" data-step="2">
    <div class="cdc-wizard-main">

        <div class="cdc-notice cdc-notice--error" id="cbc-connection-error" role="alert"
            style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-notice cdc-notice--success" id="cbc-connection-success" role="status" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-yes"></span>
            <p data-cbc-success-text></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-wizard-connect-head">
            <div>
                <h2>Podaci za povezivanje</h2>
                <p>Unesite pristupne podatke koje ste dobili od dobavljača. Ako niste sigurni koje podatke
                    koristiti, kontaktirajte svog prodajnog predstavnika.</p>
            </div>
            <?php foreach ( $cbc_registry->all() as $cbc_supplier ) : ?>
                <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo() ); ?>"
                    alt="<?php echo esc_attr( $cbc_supplier->label() ); ?>" class="cdc-wizard-connect-logo"
                    data-supplier-logo="<?php echo esc_attr( $cbc_supplier->id() ); ?>" hidden>
            <?php endforeach; ?>
        </div>

        <?php foreach ( $cbc_registry->all() as $cbc_supplier ) : ?>
            <div class="cdc-wizard-form cdc-wizard-creds" data-supplier-fields="<?php echo esc_attr( $cbc_supplier->id() ); ?>" hidden>
                <?php Credential_Renderer::render( $cbc_supplier ); ?>
            </div>
        <?php endforeach; ?>

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="2">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Nazad
                </button>
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="test">
                    <span class="dashicons dashicons-admin-settings"></span>
                    Testiraj vezu
                </button>
                <button type="submit" class="cdc-btn cdc-btn--primary" data-wizard="save">
                    <span class="dashicons dashicons-yes"></span>
                    Spremi dobavljača
                </button>
            </div>
        </div>
    </div>

    <aside class="cdc-wizard-sidebar">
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
                <li>Unesite pristupne podatke koje ste dobili od dobavljača.</li>
                <li>Učitajte certifikat ako ga vaš dobavljač zahtijeva.</li>
                <li>Kliknite na "Testiraj vezu" kako bismo provjerili ispravnost podataka.</li>
                <li>Nakon uspješne provjere spremite dobavljača.</li>
            </ol>
        </div>
    </aside>
</div>
