<?php
/**
 * Wizard — Korak 3: Mapiranje kategorija
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

$cbc_plugin       = Plugin_Settings::get();
$cbc_w_margin     = '';
$cbc_w_min        = '';
$cbc_w_vat        = '';
$cbc_w_rounding   = 'inherit';
$cbc_w_rounds     = Calculator::rounding_labels_for_supplier();
$cbc_w_prefix     = Wizard_Controller::sanitize_sku_prefix( (string) ( $cbc_plugin['sku_prefix'] ?? '' ) );
$cbc_ph_margin    = (string) (float) $cbc_plugin['margin'];
$cbc_ph_min       = (string) (float) $cbc_plugin['min_profit'];
$cbc_ph_vat       = (string) (float) $cbc_plugin['vat_rate'];
$cbc_ph_round     = Calculator::sanitize_rounding( (string) $cbc_plugin['rounding'] );
?>
<div class="cdc-wizard-panel step-3" data-step="3">

    <div class="cdc-wizard-main">

        <div class="cdc-categories">
            <div class="cdc-categories__main">
                <div class="cdc-tab-head">
                    <span class="dashicons dashicons-category cdc-tab-head__icon" aria-hidden="true"></span>
                    <div>
                        <h2>Odaberite kategorije proizvoda</h2>
                        <p data-cbc-cat-intro>Odaberite kategorije iz kataloga dobavljača koje želite uvesti u svoj webshop.</p>
                    </div>
                </div>

                <div class="cdc-categories__tools">
                    <div class="cdc-search">
                        <input type="search" id="cbc-cat-search" placeholder="Pretraži kategorije...">
                        <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path
                                    d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                    stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                            </svg>
                        </button>
                    </div>
                    <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-cat-refresh">
                        <span class="dashicons dashicons-update"></span>
                        Osvježi kategorije
                    </button>
                </div>

                <div class="cdc-table">
                    <table class="cdc-data-table cdc-category-table">
                        <thead>
                            <tr>
                                <th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-cat-check-all"></th>
                                <th class="cdc-data-table__name" data-cbc-cat-col>Kategorija</th>
                                <th class="cdc-data-table__products">Proizvoda</th>
                                <th class="cdc-data-table__type">WooCommerce kategorija</th>
                                <th class="cdc-data-table__mapping">Marža <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="Prazno: zadana marža dobavljača, ili iz postavki dodatka. 0: cijena bez marže." aria-label="Prazno: zadana marža dobavljača, ili iz postavki dodatka. 0: cijena bez marže."></button></th>
                                <th class="cdc-data-table__status">Status</th>
                            </tr>
                        </thead>
                        <tbody id="cbc-category-rows">
                        </tbody>
                    </table>
                </div>

                <div class="cdc-categories__foot">
                    <span class="cdc-categories__count" id="cbc-cat-count">Odabrano 0 od 0 kategorija</span>
                </div>
            </div>
        </div>

        <div class="cdc-wizard-bottom-grid">

            <div class="cdc-wizard-card">
                <div class="cdc-wizard-card__head">
                    <span class="dashicons dashicons-tag"></span>
                    <div class="cdc-wizard-card__title">
                        <strong>Osnovne postavke cijena</strong>
                        <p>Postavite osnovnu maržu i pravila za izračun cijena. Prazna polja koriste postavke dodatka.</p>
                    </div>
                </div>

                <div class="cdc-wizard-card__body">
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_margin">
                            Zadana marža <button type="button" class="help dashicons dashicons-editor-help"
                                data-tooltip="Prazno koristi postavke dodatka. Upis ostaje samo za ovog dobavljača." aria-label="Prazno koristi postavke dodatka."></button>
                        </label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_margin" name="cbc_margin"
                                class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_margin ); ?>" value="<?php echo esc_attr( $cbc_w_margin ); ?>">
                            <span class="suffix">%</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_min_profit">Min. zarada po
                            proizvodu</label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_min_profit" name="cbc_min_profit"
                                class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_min ); ?>" value="<?php echo esc_attr( $cbc_w_min ); ?>">
                            <span class="suffix">€</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_vat_rate">PDV</label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_vat_rate" name="cbc_vat_rate"
                                class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="<?php echo esc_attr( $cbc_ph_vat ); ?>" value="<?php echo esc_attr( $cbc_w_vat ); ?>">
                            <span class="suffix">%</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_rounding">Zaokruživanje cijena</label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_rounding" name="cbc_rounding" value="<?php echo esc_attr( $cbc_w_rounding ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_w_rounds[ $cbc_w_rounding ] ?? $cbc_w_rounds['inherit'] ); ?></span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                    stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_w_rounds as $cbc_rk => $cbc_rt ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_w_rounding === $cbc_rk ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_rk ); ?>"
                                    aria-selected="<?php echo $cbc_w_rounding === $cbc_rk ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_rt ); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_sku_prefix">SKU prefiks</label>
                        <input type="text" id="cbc_sku_prefix" name="cbc_sku_prefix"
                            class="cdc-wizard-card__body-item-input-field" maxlength="32" placeholder="npr. ML-"
                            value="<?php echo esc_attr( $cbc_w_prefix ); ?>">
                    </div>
                </div>
            </div>

        </div>

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="3">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Natrag
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                </button>
            </div>
        </div>
    </div>

    <aside class="cdc-wizard-sidebar">

        <div class="cdc-summary-card">
            <div class="cdc-summary-card__head">
                <span class="dashicons dashicons-media-document"></span>
                <strong>Sažetak</strong>
            </div>
            <p class="cdc-summary-card__sub">Provjerite odabrane postavke prije spremanja.</p>
            <dl class="cdc-summary-card__list">
                <dt>Dobavljač</dt>
                <dd data-cbc-summary="label">—</dd>
                <dt>Tip povezivanja</dt>
                <dd data-cbc-summary="connection">—</dd>
                <dt>Odabrane kategorije</dt>
                <dd data-cbc-summary="cats">0 od 0</dd>
                <dt>Zadana marža</dt>
                <dd data-cbc-summary="margin">—</dd>
                <dt>PDV</dt>
                <dd data-cbc-summary="vat">—</dd>
                <dt>SKU prefiks</dt>
                <dd data-cbc-summary="sku-prefix">—</dd>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>Što dalje?</strong>
            </div>
            <p>Nakon spremanja možete dodatno urediti mapiranje polja, pravila cijena i ostale napredne
                postavke.</p>
        </div>

    </aside>

</div>
