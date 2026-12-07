<?php
/**
 * Wizard — Korak 5: Polja.
 *
 * Supplier fields with a sample value and the WooCommerce field each one fills.
 * On the supplier page this is the Polja tab.
 *
 * @var bool   $cbc_tabs
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-fields<?php echo 'fields' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-step="5"
    data-tab="fields">
    <div class="cdc-wizard-main">

        <?php if ( ! $cbc_tabs ) : ?>
        <div class="cdc-notice cdc-notice--error" id="cbc-save-error" role="alert" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>
        <?php endif; ?>

        <div class="cdc-categories">
            <div class="cdc-categories__main">
                <div class="cdc-tab-head">
                    <span class="dashicons dashicons-tag cdc-tab-head__icon" aria-hidden="true"></span>
                    <div>
                        <h2>Polja proizvoda</h2>
                        <p>Lijevo je odredište u trgovini, desno polje dobavljača. SKU, naziv i nabavna cijena moraju biti
                            odabrani prije uvoza.</p>
                    </div>
                </div>

                <div class="cdc-fields-head">
                    <div>
                        <h3>Mapiranje polja</h3>
                        <p>Prilagodi automatski predloženo mapiranje.</p>
                    </div>
                    <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-field-auto">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        Automatski mapiraj
                    </button>
                </div>

                <div class="cdc-table has-foot">
                    <table class="cdc-data-table cdc-field-table">
                        <thead>
                            <tr>
                                <th class="cdc-field-table__source">Polje dobavljača</th>
                                <th class="cdc-field-table__values">Primjer vrijednosti</th>
                                <th class="cdc-field-table__woo">WooCommerce polje</th>
                            </tr>
                        </thead>
                        <tbody id="cbc-field-rows">
                            <tr class="cdc-categories__empty-row">
                                <td colspan="3">Polja se prikazuju kad se katalog učita.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="cdc-categories__foot">
                    <span class="cdc-categories__count" id="cbc-field-count">Preuzima se 0 polja</span>
                    <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-field-extra">
                        <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                        Dodaj mapiranje
                    </button>
                </div>
            </div>
        </div>

        <?php
        if ( $cbc_tabs ) :
            $cbc_tab_action = 'save';
            include CBC_PATH . 'templates/wizard/partial-tab-footer.php';
        else :
            ?>
        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="5">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Nazad
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                </button>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <aside class="cdc-wizard-sidebar">
        <div class="cdc-summary-card">
            <div class="cdc-summary-card__head">
                <span class="dashicons dashicons-media-document"></span>
                <strong>Sažetak</strong>
            </div>
            <p class="cdc-summary-card__sub">Ovo se sprema na server Connect by CODE.</p>
            <dl class="cdc-summary-card__list">
                <dt>Dobavljač</dt>
                <dd data-cbc-summary="label">—</dd>
                <dt>Odabrane kategorije</dt>
                <dd data-cbc-summary="cats">0</dd>
                <dt>Artikala u odabiru</dt>
                <dd data-cbc-summary="selection">0</dd>
                <dt>Polja</dt>
                <dd data-cbc-summary="fields">0</dd>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>Primjer vrijednosti</strong>
            </div>
            <p>Primjeri mogu potjecati iz različitih proizvoda. Polja koja ne preuzimaš ostaju onakva kakva su u
                tvojoj trgovini.</p>
            <div class="cdc-help-box__actions" id="cbc-catalog-preview-open-wrap" hidden>
                <button type="button" class="cdc-btn cdc-btn--ghost"
                    id="cbc-catalog-preview-open"><?php echo esc_html__( 'Pogledaj katalog', 'connect-by-code' ); ?></button>
            </div>
        </div>
    </aside>
</div>