<?php
/**
 * Wizard — Korak 3: Kategorije.
 *
 * The server downloads the supplier catalog after the connection check; wizard.js follows it
 * and draws the category tree here. On the supplier page this is the Kategorije tab.
 *
 * @var bool   $cbc_tabs
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_help = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
?>
<div class="cdc-wizard-panel step-3<?php echo 'categories' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-step="3" data-tab="categories">
    <div class="cdc-wizard-main">

        <div class="cdc-notice cdc-notice--success" id="cbc-catalog-success" role="status" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-yes"></span>
            <p data-cbc-success-text></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-notice cdc-notice--error" id="cbc-catalog-error" role="alert" style="display:none;">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text></p>
            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm cdc-notice__action" data-wizard="catalog-retry">
                <span class="dashicons dashicons-update"></span>
                <span data-cbc-retry-text>Pokušaj ponovo</span>
            </button>
        </div>

        <div class="cdc-categories">
            <div class="cdc-categories__main" id="cbc-categories-main">

                <div class="cdc-categories__busy" id="cbc-catalog-busy" hidden>
                    <div class="cdc-categories__busy-card">
                        <span class="cdc-categories__spinner" aria-hidden="true"></span>
                        <p class="cdc-categories__busy-status" id="cbc-catalog-status" aria-live="polite">Server priprema preuzimanje kataloga…</p>
                        <div class="cdc-categories__progress">
                            <div class="cdc-overview__bar" aria-hidden="true">
                                <span class="cdc-overview__bar-fill" id="cbc-catalog-fill" style="width:0%"></span>
                            </div>
                            <span class="cdc-categories__pct" id="cbc-catalog-pct">0%</span>
                        </div>
                        <p class="cdc-categories__busy-note" id="cbc-catalog-note" hidden></p>
                    </div>
                </div>

                <div class="cdc-tab-head">
                    <span class="dashicons dashicons-category cdc-tab-head__icon" aria-hidden="true"></span>
                    <div>
                        <h2>Odaberi kategorije</h2>
                        <p>Označi kategorije iz kataloga dobavljača koje želiš u svojoj trgovini. Nadređena kategorija označava i sve svoje podkategorije.</p>
                    </div>
                </div>

                <div class="cdc-category-source" id="cbc-category-source">
                    <div class="cdc-category-source__copy">
                        <h3>Izvor kategorija</h3>
                        <p>Connect predlaže polje iz kojeg dolaze kategorije. Možeš odabrati drugo. Postojeći odabir i marže ostaju.</p>
                    </div>
                    <div class="cdc-category-source__row">
                        <span class="cdc-category-source__label">Polje kategorije</span>
                        <div class="cdc-category-source__control">
                            <div id="cbc-category-source-field"></div>
                            <span class="cdc-field-sample" id="cbc-category-source-sample"></span>
                        </div>
                    </div>
                </div>
                <p class="cdc-field-note" id="cbc-category-source-note" hidden></p>

                <div class="cdc-categories__tools">
                    <div class="cdc-search">
                        <input type="search" id="cbc-cat-search" placeholder="Pretraži kategorije..." autocomplete="off">
                        <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path
                                    d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                    stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                            </svg>
                        </button>
                    </div>
                    <label class="cdc-toggle">
                        <input type="checkbox" id="cbc-cat-empty">
                        <span></span>
                        Prikaži prazne kategorije
                    </label>
                </div>

                <div class="cdc-table has-foot">
                    <table class="cdc-data-table cdc-category-table">
                        <thead>
                            <tr>
                                <th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-cat-check-all" aria-label="Označi sve kategorije"></th>
                                <th class="cdc-data-table__name">Kategorija dobavljača</th>
                                <th class="cdc-data-table__products">Artikala</th>
                                <th class="cdc-data-table__type">WooCommerce kategorija</th>
                                <th class="cdc-data-table__mapping">Marža <?php echo $cbc_help( 'Prazno: marža nadređene kategorije ili zadana marža dobavljača. 0: cijena bez marže.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?></th>
                            </tr>
                        </thead>
                        <tbody id="cbc-category-rows">
                            <tr class="cdc-categories__empty-row">
                                <td colspan="5">Katalog dobavljača se učitava.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="cdc-categories__foot">
                    <span class="cdc-categories__count" id="cbc-cat-count">Odabrano 0 kategorija</span>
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
            <div class="cdc-wizard-footer__step" data-footer-step="3">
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
            <p class="cdc-summary-card__sub">Brojevi se osvježavaju dok označavaš kategorije.</p>
            <dl class="cdc-summary-card__list">
                <dt>Dobavljač</dt>
                <dd data-cbc-summary="label">—</dd>
                <dt>Katalog</dt>
                <dd data-cbc-summary="catalog">—</dd>
                <dt>Preuzeto</dt>
                <dd data-cbc-summary="refreshed">—</dd>
                <dt>Odabrane kategorije</dt>
                <dd data-cbc-summary="cats">0</dd>
                <dt>Artikala u odabiru</dt>
                <dd data-cbc-summary="products">0</dd>
                <dt>Zadana marža</dt>
                <dd data-cbc-summary="margin">—</dd>
                <dt>Kategorija s maržom</dt>
                <dd data-cbc-summary="catMargins">0</dd>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>WooCommerce kategorija</strong>
            </div>
            <p>„Automatski” stvara kategoriju istog imena u WooCommerceu, ispod nadređene. Odaberi postojeću kategoriju kad je već imaš; podkategorije dobavljača tada idu ispod nje.</p>
        </div>

        <?php include CBC_PATH . 'templates/wizard/partial-margin-order.php'; ?>
    </aside>
</div>
