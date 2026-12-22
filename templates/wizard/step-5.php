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

$cbc_help = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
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
                        <p>Za svako polje dobavljača odaberi WooCommerce polje koje puni. Preporuke možeš promijeniti.
                            Novi proizvodi traže SKU, naziv i nabavnu cijenu.</p>
                    </div>
                </div>

                <div class="cdc-notice cdc-stock-mode" id="cbc-stock-mode" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-archive"></span>
                    <p data-cbc-stock-mode-text></p>
                    <button type="button" class="cdc-btn cdc-btn--ghost cdc-stock-mode__edit" data-stock-rules-open hidden><?php echo esc_html__( 'Uredi pravila', 'connect-by-code' ); ?></button>
                </div>

                <div class="cdc-notice" id="cbc-fields-price-way" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-info"></span>
                    <p><?php echo esc_html__( 'Konačnu cijenu određuje Prodajna cijena, bez marže i minimalne zarade. Nabavna cijena ostaje poznati podatak i ne koristi se za obračun, ni kad prodajna cijena privremeno nije dostupna.', 'connect-by-code' ); ?></p>
                </div>

                <div class="cdc-notice cdc-notice--warning" id="cbc-fields-split" role="alert" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-warning"></span>
                    <p data-cbc-fields-split-text></p>
                </div>

                <div class="cdc-notice" id="cbc-stock-recompute" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-update"></span>
                    <p data-cbc-stock-recompute-text></p>
                </div>

                <div class="cdc-notice" id="cbc-field-status" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-update"></span>
                    <p data-cbc-field-status-text></p>
                </div>

                <div class="cdc-notice cdc-notice--warning" id="cbc-field-create" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-warning"></span>
                    <p data-cbc-field-create-text></p>
                </div>

                <div class="cdc-notice cdc-notice--warning cdc-sku-review" id="cbc-sku-review" role="status" style="display:none;">
                    <span class="cdc-notice__icon dashicons dashicons-warning"></span>
                    <div class="cdc-sku-review__body">
                        <p data-cbc-sku-review-text></p>
                        <label class="cdc-checkbox cdc-sku-review__apply" hidden>
                            <input type="checkbox" id="cbc-sku-apply">
                            <span><?php echo esc_html__( 'Primijeni novi SKU i na proizvode koji su već u trgovini', 'connect-by-code' ); ?></span>
                        </label>
                    </div>
                </div>

                <div class="cdc-categories__tools">
                    <div class="cdc-search">
                        <input type="search" id="cbc-field-search" placeholder="<?php echo esc_attr__( 'Pretraži polja dobavljača...', 'connect-by-code' ); ?>" autocomplete="off">
                        <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path
                                    d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                    stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                            </svg>
                        </button>
                    </div>
                    <label class="cdc-toggle">
                        <input type="checkbox" id="cbc-field-mapped">
                        <span></span>
                        <?php echo esc_html__( 'Samo mapirana polja', 'connect-by-code' ); ?>
                    </label>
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
                    <div class="cdc-field-foot-actions">
                        <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-field-restore"><?php echo esc_html__( 'Vrati preporučeno mapiranje', 'connect-by-code' ); ?></button>
                        <button type="button" class="cdc-btn cdc-btn--ghost" id="cbc-field-extra">Dodaj još jedno polje</button>
                    </div>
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
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next" data-wizard-more hidden>
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                </button>
                <div class="cdc-wizard-footer__actions" data-wizard-last>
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
            <p class="cdc-summary-card__sub">Ovo se sprema u ovu trgovinu.</p>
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
            <p>Primjer je jedan stvarni artikl iz kataloga dobavljača. Polja koja ne preuzimaš ostaju onakva kakva su u
                tvojoj trgovini.</p>
            <div class="cdc-help-box__actions" id="cbc-catalog-preview-open-wrap" hidden>
                <button type="button" class="cdc-btn cdc-btn--ghost"
                    id="cbc-catalog-preview-open"><?php echo esc_html__( 'Pogledaj katalog', 'connect-by-code' ); ?></button>
            </div>
        </div>
    </aside>
</div>
<dialog class="cdc-confirm cdc-confirm--rules" id="cbc-stock-rules" aria-labelledby="cbc-stock-rules-title">
    <div class="cdc-confirm-box">
        <button type="button" class="cdc-confirm-close" data-stock-rules-cancel aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-archive" aria-hidden="true"></span>
            <h1 id="cbc-stock-rules-title" class="cdc-confirm-title"><?php echo esc_html__( 'Pravila statusa zalihe', 'connect-by-code' ); ?></h1>
        </div>
        <p class="cdc-confirm-text"><?php echo esc_html__( 'Pravila se provjeravaju redom: odlučuje prvo pravilo čiji su svi uvjeti ispunjeni. Nepoznata ili neispravna vrijednost ne mijenja zalihu proizvoda.', 'connect-by-code' ); ?></p>
        <div class="cdc-stock-rules__body">
            <div class="cdc-stock-rules__head" aria-hidden="true">
                <span></span>
                <span><?php echo esc_html__( 'Izvorno polje', 'connect-by-code' ); ?></span>
                <span><?php echo esc_html__( 'Operator', 'connect-by-code' ); ?></span>
                <span><?php echo esc_html__( 'Vrijednost', 'connect-by-code' ); ?></span>
                <span><?php echo esc_html__( 'Rezultat', 'connect-by-code' ); ?></span>
                <span></span>
            </div>
            <div class="cdc-stock-rules__groups" data-stock-groups></div>
            <button type="button" class="cdc-btn cdc-btn--ghost cdc-stock-rules__add" data-stock-group-add>
                <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                <?php echo esc_html__( 'Dodaj grupu pravila', 'connect-by-code' ); ?>
            </button>
            <div class="cdc-stock-rules__default">
                <span class="cdc-stock-rules__label"><?php echo esc_html__( 'Ako nijedno pravilo ne vrijedi (poznata vrijednost)', 'connect-by-code' ); ?></span>
                <div data-stock-default-box></div>
                <span class="cdc-stock-rules__unknown"><?php echo esc_html__( 'Nepoznata ili neispravna vrijednost: Bez promjene', 'connect-by-code' ); ?></span>
            </div>
            <p class="cdc-stock-rules__error" data-stock-error role="alert" hidden></p>
            <div class="cdc-stock-rules__preview">
                <div class="cdc-stock-rules__preview-head">
                    <strong><?php echo esc_html__( 'Pregled iz lokalnog kataloga', 'connect-by-code' ); ?></strong>
                    <button type="button" class="cdc-btn cdc-btn--ghost" data-stock-preview><?php echo esc_html__( 'Pregledaj rezultat', 'connect-by-code' ); ?></button>
                </div>
                <div data-stock-preview-out>
                    <p class="cdc-stock-rules__muted"><?php echo esc_html__( 'Pregled čita spremljeni katalog ove trgovine istim pravilima kao sinkronizacija. Ništa se ne sprema i ne šalje dobavljaču.', 'connect-by-code' ); ?></p>
                </div>
            </div>
        </div>
        <div class="cdc-confirm-actions">
            <button type="button" class="cdc-btn cdc-btn--ghost cdc-stock-rules__restore" data-stock-rules-restore hidden><?php echo esc_html__( 'Vrati preporučena pravila', 'connect-by-code' ); ?></button>
            <button type="button" class="cdc-btn cdc-btn--ghost" data-stock-rules-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
            <button type="button" class="cdc-btn cdc-btn--primary" data-stock-rules-apply><?php echo esc_html__( 'Primijeni', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
<dialog class="cdc-confirm cdc-confirm--price" id="cbc-price-options" aria-labelledby="cbc-price-options-title">
    <div class="cdc-confirm-box">
        <button type="button" class="cdc-confirm-close" data-price-options-cancel aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-tag" aria-hidden="true"></span>
            <h1 id="cbc-price-options-title" class="cdc-confirm-title" data-price-options-title></h1>
        </div>
        <p class="cdc-confirm-text" data-price-options-text></p>
        <div class="cdc-price-options">
            <span class="cdc-price-options__label"><?php echo esc_html__( 'Izvorna cijena', 'connect-by-code' ); ?></span>
            <div data-price-tax-box></div>
            <span class="cdc-price-options__label" data-price-rounding-label><?php echo esc_html__( 'Zaokruživanje', 'connect-by-code' ); ?></span>
            <div data-price-rounding-box></div>
        </div>
        <div class="cdc-confirm-actions">
            <button type="button" class="cdc-btn cdc-btn--ghost" data-price-options-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
            <button type="button" class="cdc-btn cdc-btn--primary" data-price-options-apply><?php echo esc_html__( 'Primijeni', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
<dialog class="cdc-confirm cdc-confirm--price" id="cbc-attribute-name" aria-labelledby="cbc-attribute-name-title">
    <div class="cdc-confirm-box">
        <button type="button" class="cdc-confirm-close" data-attribute-name-cancel aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-tag" aria-hidden="true"></span>
            <h1 id="cbc-attribute-name-title" class="cdc-confirm-title"><?php echo esc_html__( 'Naziv atributa', 'connect-by-code' ); ?></h1>
        </div>
        <p class="cdc-confirm-text" data-attribute-name-text></p>
        <div class="cdc-price-options">
            <label class="cdc-price-options__label" for="cbc-attribute-name-input"><?php echo esc_html__( 'Naziv', 'connect-by-code' ); ?></label>
            <input type="text" id="cbc-attribute-name-input" class="cdc-wizard-card__body-item-input-field" maxlength="200" data-attribute-name-input>
        </div>
        <div class="cdc-confirm-actions">
            <button type="button" class="cdc-btn cdc-btn--ghost" data-attribute-name-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
            <button type="button" class="cdc-btn cdc-btn--primary" data-attribute-name-apply><?php echo esc_html__( 'Primijeni', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
<dialog class="cdc-confirm" id="cbc-source-confirm" aria-labelledby="cbc-source-confirm-title">
    <div class="cdc-confirm-box">
        <button class="cdc-confirm-close" type="button" data-source-confirm-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
        <div class="cdc-confirm-head">
            <span class="cdc-confirm-icon dashicons dashicons-randomize" aria-hidden="true"></span>
            <h1 id="cbc-source-confirm-title" class="cdc-confirm-title"><?php echo esc_html__( 'Promijeniti izvor polja?', 'connect-by-code' ); ?></h1>
        </div>
        <p class="cdc-confirm-text"><?php echo esc_html__( 'Ova polja postoje i u katalogu i u drugom izvoru. Nakon potvrde i spremanja čitaju vrijednost iz kataloga:', 'connect-by-code' ); ?></p>
        <ul class="cdc-confirm-text cdc-source-confirm__list" data-source-confirm-list></ul>
        <div class="cdc-confirm-actions">
            <button class="cdc-btn cdc-btn--ghost" type="button" data-source-confirm-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
            <button class="cdc-btn cdc-btn--primary" type="button" data-source-confirm-apply><?php echo esc_html__( 'Potvrdi', 'connect-by-code' ); ?></button>
        </div>
    </div>
</dialog>
