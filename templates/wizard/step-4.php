<?php
/**
 * Wizard — Korak 4: Marža po brendu.
 *
 * Brands from the categories chosen in step 3, each with its own margin. Every brand from those
 * categories goes into the shop. Pro and Business only: Starter skips this step and has no tab.
 *
 * @var bool   $cbc_tabs
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_brand_margin = License::allows_brand_margin();
$cbc_brand_cols   = $cbc_brand_margin ? 4 : 3;
?>
<div class="cdc-wizard-panel step-brands<?php echo 'brands' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-step="4" data-tab="brands">
    <div class="cdc-wizard-main">

        <div class="cdc-notice cdc-notice--error" id="cbc-brands-error" role="alert" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-categories">
            <div class="cdc-categories__main">
                <div class="cdc-tab-head">
                    <span class="dashicons dashicons-awards cdc-tab-head__icon" aria-hidden="true"></span>
                    <div>
                        <h2>Marža po brendu</h2>
                        <p>Brendovi iz odabranih kategorija. Upiši maržu brendu kojem želiš drugačiju cijenu; ostali zadržavaju maržu kategorije. Strelica otvara kategorije brenda, za drugačiju maržu u pojedinoj kategoriji.</p>
                    </div>
                </div>

                <div class="cdc-categories__tools">
                    <div class="cdc-search">
                        <input type="search" id="cbc-brand-search" placeholder="Pretraži brendove..." autocomplete="off">
                        <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path
                                    d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                    stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="cdc-table has-foot">
                    <table class="cdc-data-table cdc-category-table cdc-brand-table">
                        <thead>
                            <tr>
                                <th class="cdc-data-table__name">Brend</th>
                                <th class="cdc-data-table__products">Artikala</th>
                                <th class="cdc-data-table__products">Dostupno</th>
                                <?php if ( $cbc_brand_margin ) : ?>
                                <th class="cdc-data-table__mapping">Marža <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="Prazno: marža kategorije ili zadana marža dobavljača. 0: cijena bez marže." aria-label="Prazno: marža kategorije ili zadana marža dobavljača. 0: cijena bez marže."></button></th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody id="cbc-brand-rows">
                            <tr class="cdc-categories__empty-row">
                                <td colspan="<?php echo (int) $cbc_brand_cols; ?>">Brendovi se učitavaju nakon odabira kategorija.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="cdc-categories__foot">
                    <span class="cdc-categories__count" id="cbc-brand-count">0 brendova</span>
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
            <div class="cdc-wizard-footer__step" data-footer-step="4">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Nazad
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next" data-wizard-more>
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                </button>
                <div class="cdc-wizard-footer__actions" data-wizard-last hidden>
                    <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="save">
                        <span class="dashicons dashicons-saved"></span>
                        Spremi dobavljača i pokreni uvoz
                    </button>
                    <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="save" data-skip-import="1">
                        Spremi i preskoči uvoz
                    </button>
                </div>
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
            <p class="cdc-summary-card__sub">Svi brendovi iz odabranih kategorija ulaze u trgovinu.</p>
            <dl class="cdc-summary-card__list">
                <dt>Odabrane kategorije</dt>
                <dd data-cbc-summary="cats">0</dd>
                <dt>Brendova u odabiru</dt>
                <dd data-cbc-summary="brands">0</dd>
                <dt>Artikala u odabiru</dt>
                <dd data-cbc-summary="selection">0</dd>
                <?php if ( $cbc_brand_margin ) : ?>
                <dt>Brendova s maržom</dt>
                <dd data-cbc-summary="brandMargins">0</dd>
                <?php endif; ?>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-chart-line"></span>
                <strong>Marža po brendu</strong>
            </div>
            <p>Marža brenda vrijedi pred maržom kategorije, za sve artikle tog brenda kod ovog dobavljača. Prazno polje ostavlja maržu kategorije.</p>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-category"></span>
                <strong>Brend u kategoriji</strong>
            </div>
            <p>Marža upisana kod kategorije brenda vrijedi samo za taj brend u toj kategoriji i njezinim podkategorijama, npr. HP monitori 12 %, a HP laptopi 8 %. Siva brojka pokazuje maržu koja vrijedi dok je polje prazno.</p>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>Novi brendovi</strong>
            </div>
            <p>Brend koji dobavljač doda kasnije ulazi u trgovinu s maržom svoje kategorije. Vlastitu maržu mu možeš upisati kad se pojavi na popisu.</p>
        </div>
    </aside>
</div>
