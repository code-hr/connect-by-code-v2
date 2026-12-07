<?php
/**
 * Wizard — Korak 1: Odabir dobavljača.
 *
 * A supplier that is already in the shop opens on its own page instead.
 *
 * @var list<array<string, mixed>> $cbc_suppliers
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

$cbc_added = Sources::all();
?>
<div class="cdc-wizard-panel step-1 is-active" data-step="1">

    <div class="cdc-notice cdc-notice--warning" id="cbc-supplier-notice" role="alert" style="display:none;">
        <span class="cdc-notice__icon dashicons dashicons-warning"></span>
        <p>Odaberi dobavljača prije nastavka.</p>
        <button type="button" class="cdc-notice__close" aria-label="Zatvori">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
    </div>

    <div class="cdc-wizard-panel__head">
        <div>
            <h2>Poveži dobavljača</h2>
            <p>Univerzalno povezivanje je glavni način. Predlošci ispod pripremaju izvore i prijavu za ASBIS, Microline, MSAN i ALSO. Svi izvori jednog dobavljača zauzimaju jedno mjesto licence.</p>
        </div>
        <div class="cdc-search">
            <input type="search" placeholder="Pretraži dobavljače..." aria-label="Pretraži dobavljače"
                data-supplier-search>
            <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path
                        d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                        stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                </svg>
            </button>
        </div>
    </div>

    <div class="cdc-custom-connect">
        <h3 class="cdc-wizard-section-title">Univerzalno povezivanje</h3>

        <label class="cdc-custom-connect-label">
            <input type="radio" name="cbc_supplier" value="custom">
            <div class="cdc-custom-connect-label__inner">
                <div class="cdc-custom-connect__icon dashicons dashicons-admin-settings"></div>
                <div class="cdc-custom-connect-label__content">
                    <strong>Univerzalno povezivanje</strong>
                    <p>Vlastiti katalog i dodatni izvori, jedan dobavljač</p>
                    <p class="cdc-custom-connect-label__sub">JSON, XML, CSV ili zip, preko HTTPS, certifikata ili FTP-a. Prvi izvor je katalog, ostale dodaješ prema potrebi.</p>
                </div>
                <div class="cdc-custom-connect-label__formats">
                    <span class="cdc-format-tag">XML</span>
                    <span class="cdc-format-tag">JSON</span>
                    <span class="cdc-format-tag">CSV</span>
                    <span class="cdc-format-tag">HTTPS</span>
                    <span class="cdc-format-tag">FTP / SFTP</span>
                </div>
            </div>
        </label>
        <input type="hidden" id="cbc-custom-id" value="">
    </div>

    <div class="cdc-supplier">
        <h3 class="cdc-wizard-section-title">Predlošci za brzo povezivanje</h3>

        <div class="cdc-supplier-grid">
            <?php
            foreach ( $cbc_suppliers as $cbc_supplier ) :
                $cbc_is_added = isset( $cbc_added[ $cbc_supplier['id'] ] );
                $cbc_card     = $cbc_is_added ? ' is-added' : ( $cbc_supplier['ready'] ? '' : ' is-disabled' );
                ?>
            <label class="cdc-supplier-card<?php echo esc_attr( $cbc_card ); ?>"
                data-supplier-card="<?php echo esc_attr( strtolower( $cbc_supplier['label'] ) ); ?>">
                <input type="radio" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier['id'] ); ?>"
                    <?php disabled( $cbc_is_added || ! $cbc_supplier['ready'] ); ?>>
                <div class="cdc-supplier-card__inner">
                    <div class="cdc-supplier-card__logo">
                        <?php if ( '' !== $cbc_supplier['logo'] ) : ?>
                        <img src="<?php echo esc_url( Sources::logo_url( (string) $cbc_supplier['logo'] ) ); ?>"
                            alt="<?php echo esc_attr( $cbc_supplier['label'] ); ?>">
                        <?php endif; ?>
                    </div>
                    <strong class="cdc-supplier-card__name"><?php echo esc_html( $cbc_supplier['label'] ); ?></strong>
                    <span class="cdc-supplier-card__type">
                        <?php if ( $cbc_is_added ) : ?>
                        Već je u trgovini · <a
                            href="<?php echo esc_url( Supplier_Page::url( $cbc_supplier['id'] ) ); ?>">Otvori</a>
                        <?php elseif ( $cbc_supplier['ready'] ) : ?>
                        Predložak za brzo povezivanje
                        <?php else : ?>
                        <span class="cdc-soon-badge">Uskoro</span>
                        <?php endif; ?>
                    </span>
                    <?php if ( $cbc_supplier['features'] ) : ?>
                    <ul class="cdc-supplier-card__features">
                        <?php foreach ( $cbc_supplier['features'] as $cbc_feature ) : ?>
                        <li><span class="dashicons <?php echo esc_attr( $cbc_feature['icon'] ); ?>"></span>
                            <?php echo esc_html( $cbc_feature['text'] ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </label>
            <?php endforeach; ?>
        </div>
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