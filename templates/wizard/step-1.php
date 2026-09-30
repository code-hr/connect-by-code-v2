<?php
/**
 * Wizard — Korak 1: Odabir dobavljača
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_taken_slugs = isset( $cbc_taken_slugs ) && is_array( $cbc_taken_slugs ) ? $cbc_taken_slugs : array();
?>


<div class="cdc-wizard-panel step-1 is-active" data-step="1">

    <div class="cdc-notice cdc-notice--warning" id="cbc-supplier-notice" role="alert" style="display:none;">
        <span class="cdc-notice__icon dashicons dashicons-warning"></span>
        <p>Molimo odaberite jednog dobavljača ili prilagođeno povezivanje prije nastavka.</p>
        <button type="button" class="cdc-notice__close" aria-label="Zatvori">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
    </div>

    <div class="cdc-wizard-panel__head">
        <div>
            <h2>Odaberite dobavljača</h2>
            <p>Odaberite jednog od podržanih dobavljača ili koristite prilagođeno povezivanje.</p>
        </div>
        <div class="cdc-search">
            <input type="text" placeholder="Pretraži dobavljače...">
            <button class="cdc-button">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <g id="SVGRepo_bgCarrier" stroke-width="0"></g>
                    <g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g>
                    <g id="SVGRepo_iconCarrier">
                        <path
                            d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                            stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </g>
                </svg>
            </button>
        </div>
    </div>

    <div class="cdc-supplier">
        <h3 class="cdc-wizard-section-title">Podržani dobavljači</h3>

        <div class="cdc-supplier-grid">

            <label class="cdc-supplier-card<?php echo ! empty( $cbc_taken_slugs['also'] ) ? ' is-disabled' : ''; ?>">
                <input type="radio" name="cbc_supplier" value="also"<?php disabled( ! empty( $cbc_taken_slugs['also'] ) ); ?>>
                <div class="cdc-supplier-card__inner">
                    <div class="cdc-supplier-card__logo">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/also.svg' ); ?>" alt="ALSO">
                    </div>
                    <strong class="cdc-supplier-card__name">ALSO</strong>
                    <span class="cdc-supplier-card__type"><?php echo ! empty( $cbc_taken_slugs['also'] ) ? 'Već dodan' : 'Službeni predložak'; ?></span>
                    <ul class="cdc-supplier-card__features">
                        <li><span class="dashicons dashicons-upload"></span> XML / JSON feed</li>
                        <li><span class="dashicons dashicons-tag"></span> Automatsko mapiranje</li>
                        <li><span class="dashicons dashicons-update"></span> Redovita ažuriranja</li>
                    </ul>
                </div>
            </label>

            <label class="cdc-supplier-card<?php echo ! empty( $cbc_taken_slugs['msan'] ) ? ' is-disabled' : ''; ?>">
                <input type="radio" name="cbc_supplier" value="msan"<?php disabled( ! empty( $cbc_taken_slugs['msan'] ) ); ?>>
                <div class="cdc-supplier-card__inner">
                    <div class="cdc-supplier-card__logo">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/msan.webp' ); ?>" alt="MSAN">
                    </div>
                    <strong class="cdc-supplier-card__name">MSAN</strong>
                    <span class="cdc-supplier-card__type"><?php echo ! empty( $cbc_taken_slugs['msan'] ) ? 'Već dodan' : 'Službeni predložak'; ?></span>
                    <ul class="cdc-supplier-card__features">
                        <li><span class="dashicons dashicons-lock"></span> PEM certifikat</li>
                        <li><span class="dashicons dashicons-tag"></span> Automatsko mapiranje</li>
                        <li><span class="dashicons dashicons-update"></span> Redovita ažuriranja</li>
                    </ul>
                </div>
            </label>

            <label class="cdc-supplier-card<?php echo ! empty( $cbc_taken_slugs['asbis'] ) ? ' is-disabled' : ''; ?>">
                <input type="radio" name="cbc_supplier" value="asbis"<?php disabled( ! empty( $cbc_taken_slugs['asbis'] ) ); ?>>
                <div class="cdc-supplier-card__inner">
                    <div class="cdc-supplier-card__logo">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/asbis.svg' ); ?>" alt="ASBIS">
                    </div>
                    <strong class="cdc-supplier-card__name">ASBIS</strong>
                    <span class="cdc-supplier-card__type"><?php echo ! empty( $cbc_taken_slugs['asbis'] ) ? 'Već dodan' : 'Službeni predložak'; ?></span>
                    <ul class="cdc-supplier-card__features">
                        <li><span class="dashicons dashicons-upload"></span> XML / JSON feed</li>
                        <li><span class="dashicons dashicons-tag"></span> Automatsko mapiranje</li>
                        <li><span class="dashicons dashicons-update"></span> Redovita ažuriranja</li>
                    </ul>
                </div>
            </label>

            <label class="cdc-supplier-card<?php echo ! empty( $cbc_taken_slugs['microline'] ) ? ' is-disabled' : ''; ?>">
                <input type="radio" name="cbc_supplier" value="microline"<?php disabled( ! empty( $cbc_taken_slugs['microline'] ) ); ?>>
                <div class="cdc-supplier-card__inner">
                    <div class="cdc-supplier-card__logo">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/microline.svg' ); ?>"
                            alt="Microline">
                    </div>
                    <strong class="cdc-supplier-card__name">Microline</strong>
                    <span class="cdc-supplier-card__type"><?php echo ! empty( $cbc_taken_slugs['microline'] ) ? 'Već dodan' : 'Službeni predložak'; ?></span>
                    <ul class="cdc-supplier-card__features">
                        <li><span class="dashicons dashicons-admin-network"></span> SOAP / WSDL</li>
                        <li><span class="dashicons dashicons-tag"></span> Automatsko mapiranje</li>
                        <li><span class="dashicons dashicons-update"></span> Redovita ažuriranja</li>
                    </ul>
                </div>
            </label>

        </div>
    </div>

    <div class="cdc-custom-connect">
        <h3 class="cdc-wizard-section-title">Prilagođeno povezivanje</h3>

        <label class="cdc-custom-connect-label is-disabled">
            <input type="radio" name="cbc_supplier" value="custom" disabled>
            <div class="cdc-custom-connect-label__inner">
                <div class="cdc-custom-connect__icon dashicons dashicons-admin-settings"></div>
                <div class="cdc-custom-connect-label__content">
                    <strong>Prilagođeno povezivanje <span class="cdc-soon-badge">Uskoro</span></strong>
                    <p>Koristite vlastiti izvor podataka</p>
                    <p class="cdc-custom-connect-label__sub">Povežite se s bilo kojim dobavljačem putem standardnih
                        formata i protokola.</p>
                </div>
                <div class="cdc-custom-connect-label__formats">
                    <span class="cdc-format-tag">XML</span>
                    <span class="cdc-format-tag">CSV</span>
                    <span class="cdc-format-tag">JSON</span>
                    <span class="cdc-format-tag">REST API</span>
                    <span class="cdc-format-tag">SOAP</span>
                    <span class="cdc-format-tag">FTP / SFTP</span>
                    <span class="cdc-format-tag">Custom</span>
                </div>
            </div>
        </label>
    </div>

    <div class="cdc-wizard-footer">
        <div class="cdc-wizard-footer__step is-active" data-footer-step="1">
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-suppliers' ) ); ?>"
                class="cdc-btn cdc-btn--ghost">
                Odustani
            </a>
            <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
                Nastavi
                <span class="dashicons dashicons-arrow-right-alt"></span>
            </button>
        </div>
    </div>

</div>