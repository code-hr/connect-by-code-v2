<?php
/**
 * Wizard — Korak 5: Mapiranje polja
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- ===================================================================
     KORAK 5 — Mapiranje polja
     =================================================================== -->
<div class="cdc-wizard-panel step-4" data-step="5">

    <div class="cdc-fields">
    <div class="cdc-fields__main">

        <div class="cdc-tab-head">
            <span class="dashicons dashicons-tag cdc-tab-head__icon" aria-hidden="true"></span>
            <div>
                <h2>Mapiranje polja</h2>
                <p data-cbc-field-intro>Povežite polja iz kataloga dobavljača s poljima u vašem WooCommerce webshopu. Obavezno mapirajte Naziv, Cijenu, EAN / GTIN i Zalihu (označeno *). Šifra (SKU) se postavlja automatski.</p>
            </div>
        </div>

        <div class="cdc-fields__tools">
            <div class="cdc-search">
                <input type="search" id="cbc-field-search" placeholder="Pretraži polja...">
                <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path
                            d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                            stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </button>
            </div>

            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-field-refresh">
                <span class="dashicons dashicons-update"></span>
                Osvježi polja
            </button>
        </div>

        <div class="cdc-table">
            <table class="cdc-data-table cdc-field-table">
                <thead>
                    <tr>
                        <th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-field-check-all"></th>
                        <th class="cdc-field-table__source">Polje dobavljača</th>
                        <th class="cdc-field-table__values">Primjer vrijednosti</th>
                        <th class="cdc-field-table__woo">WooCommerce polje</th>
                        <th class="cdc-field-table__maptype">Tip mapiranja</th>
                    </tr>
                </thead>
                <tbody id="cbc-field-rows"></tbody>
            </table>
        </div>

        <div class="cdc-fields__foot">
            <span class="cdc-fields__count" id="cbc-field-count">Odabrano 0 od 0 polja</span>
        </div>
        <p class="cdc-fields__spec" id="cbc-spec-hint" hidden>Tema ih prikazuje na stranici proizvoda. Nisu filteri i nisu varijacije.</p>

        <?php
        $cbc_stock_mode    = 'qty';
        $cbc_stock_kind    = 'quantity';
        $cbc_stock_values  = array();
        $cbc_stock_visible = false;
        include CBC_PATH . 'templates/partial-stock-card.php';
        ?>

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="5">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Natrag
                </button>
                <div class="cdc-wizard-footer__actions">
                    <button type="submit" class="cdc-btn cdc-btn--primary" name="cbc_after_save" value="sync" data-wizard="save-sync">
                        <span class="dashicons dashicons-update"></span>
                        <?php echo esc_html__( 'Završi i pokreni sinkronizaciju', 'connect-by-code' ); ?>
                    </button>
                    <button type="submit" class="cdc-btn cdc-btn--ghost" name="cbc_after_save" value="later" data-wizard="save">
                        <?php echo esc_html__( 'Preskoči sinkronizaciju', 'connect-by-code' ); ?>
                    </button>
                </div>
            </div>
        </div>

    </div><!-- /cdc-fields__main -->

    <aside class="cdc-fields__aside">

        <div class="cdc-xml-viewer">
            <div class="cdc-xml-viewer__head">
                <div class="cdc-xml-viewer__tabs">
                    <button type="button" class="cdc-xml-viewer__tab is-active" data-xml-tab="xml">XML</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="json">JSON</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="example">Primjer proizvoda</button>
                </div>
                <button type="button" class="cdc-xml-viewer__copy" data-xml-copy title="Kopiraj u međuspremnik">
                    <span class="dashicons dashicons-clipboard"></span>
                    Kopiraj
                </button>
            </div>

            <div class="cdc-xml-viewer__body is-active" data-xml-panel="xml">
                <div class="cdc-xml-tree" id="cbc-xml-tree">
                    <p class="cdc-xml-viewer__empty">Pripremite katalog da biste vidjeli uzorak proizvoda.</p>
                </div>
            </div>

            <div class="cdc-xml-viewer__body" data-xml-panel="json">
                <pre class="cdc-xml-json" id="cbc-xml-json"></pre>
            </div>

            <div class="cdc-xml-viewer__body" data-xml-panel="example">
                <div class="cdc-xml-example">
                    <p class="cdc-xml-example__intro">Mapirana polja iz uzorka proizvoda ovog dobavljača:</p>
                    <dl class="cdc-xml-example__list" id="cbc-field-example">
                        <dt class="is-empty"></dt>
                        <dd class="is-empty">Nema mapiranih polja.</dd>
                    </dl>
                </div>
            </div>

        </div><!-- /cdc-xml-viewer -->

    </aside>
    </div><!-- /cdc-fields -->

</div><!-- /cdc-wizard-panel.step-4 -->