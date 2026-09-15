<?php
/**
 * Wizard — Korak 2: Povezivanje
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-2" data-step="2">
    <div class="cdc-wizard-main">
        <div class="cdc-wizard-connect-head">
            <div>
                <h2>Povežite se s Microlineom</h2>
                <p>Unesite pristupne podatke koje ste dobili od Microlinea. Ako niste sigurni koje podatke
                    koristiti, kontaktirajte svog prodajnog predstavnika.</p>
            </div>
            <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/microline.svg' ); ?>" alt="Microline"
                class="cdc-wizard-connect-logo">
        </div>

        <div class="cdc-wizard-form">

            <div class="cdc-form-row">
                <label class="cdc-form-label" for="cbc_username">
                    Korisničko ime <span class="cdc-required">*</span>
                </label>
                <input type="text" id="cbc_username" name="cbc_username" class="cdc-form-input" value="prosat_web">
            </div>

            <div class="cdc-form-row">
                <label class="cdc-form-label" for="cbc_password">
                    Lozinka <span class="cdc-required">*</span>
                </label>
                <div class="cdc-form-input-wrap">
                    <input type="password" id="cbc_password" name="cbc_password" class="cdc-form-input"
                        value="placeholder">
                    <button type="button" class="cdc-form-input-toggle" aria-label="Prikaži/sakrij lozinku">
                        <span class="dashicons dashicons-visibility"></span>
                    </button>
                </div>
            </div>

            <div class="cdc-form-row full-width">
                <label class="cdc-form-label" for="cbc_soap_endpoint">
                    SOAP endpoint <span class="cdc-required">*</span>
                </label>
                <input type="url" id="cbc_soap_endpoint" name="cbc_soap_endpoint" class="cdc-form-input"
                    value="https://www.microline.hr/WebServices/MOL.asmx">
                <p class="cdc-form-hint">Unesite puni SOAP endpoint URL koji ste dobili od Microlinea.</p>
            </div>

            <div class="cdc-form-row">
                <label class="cdc-form-label" for="cbc_p12">
                    P12 certifikat
                </label>
                <div class="cdc-form-file">
                    <span class="dashicons dashicons-media-document"></span>
                    <span>microline_prosat.p12</span>
                    <button type="button" class="cdc-form-file-remove" aria-label="Ukloni certifikat">
                        <span class="dashicons dashicons-no-alt"></span>
                    </button>
                </div>
                <p class="cdc-form-hint">Učitajte svoj P12 certifikat (ako je potreban).</p>
            </div>

            <div class="cdc-form-row">
                <label class="cdc-form-label" for="cbc_cert_pass">
                    Lozinka certifikata
                </label>
                <div class="cdc-form-input-wrap">
                    <input type="password" id="cbc_cert_pass" name="cbc_cert_pass" class="cdc-form-input"
                        value="placeholder">
                    <button type="button" class="cdc-form-input-toggle" aria-label="Prikaži/sakrij lozinku">
                        <span class="dashicons dashicons-visibility"></span>
                    </button>
                </div>
            </div>

        </div>

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="2">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Nazad
                </button>
                <button type="button" class="cdc-btn cdc-btn--ghost">
                    <span class="dashicons dashicons-admin-settings"></span>
                    Testiraj vezu
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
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
                <li>Unesite podatke za pristup (korisničko ime, lozinka, WSDL).</li>
                <li>Učitajte P12 certifikat (ako je potreban).</li>
                <li>Kliknite na "Testiraj vezu" kako bismo provjerili ispravnost podataka.</li>
                <li>Nakon uspješne provjere nastavite na sljedeći korak.</li>
            </ol>
        </div>
    </aside>

</div>